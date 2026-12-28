<?php

declare(strict_types=1);

namespace BCC\Search\Tests\Unit;

use BCC\Core\DB\AdvisoryLock;
use BCC\Core\Security\Throttle;
use BCC\Search\Controllers\SearchController;
use BCC\Search\Repositories\SearchRepository;
use BCC\Search\Tests\Stubs\FakeScoreReadService;
use BCC\Search\Tests\Stubs\TestCacheStore;
use LiteSpeedLikeCache as Cache;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * The limit on searches that rebuild at the same time, and the breaker that
 * counts starts, on an object cache that counts the way LiteSpeed Cache does.
 */
#[CoversClass(SearchController::class)]
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class SearchRebuildSlotTest extends TestCase
{
    private const START = 1_800_000_000;
    private const LIMIT = SearchController::MAX_CONCURRENT_REBUILDS;

    /** @var array<int, mixed> request => the slot it holds; a request has its own statics */
    private array $held = [];

    protected function setUp(): void
    {
        parent::setUp();
        require_once __DIR__ . '/../Stubs/litespeed-object-cache-stubs.php';
        require_once __DIR__ . '/../Stubs/rebuild-slot-clock-stub.php';
        require_once __DIR__ . '/../Stubs/search-controller-env-stub.php';
        Cache::reset(self::START);
        TestCacheStore::reset();
        FakeScoreReadService::reset();
        SearchRepository::reset();
        \BCC\Core\ServiceLocator::$inspectRealResult = 'real';
        Throttle::$allow       = true;
        AdvisoryLock::$acquire = true;
        Cache::newRequest();
        wp_cache_set('bcc_search_cache_version', 1, 'bcc_search');
    }

    /** @return int|null the request that got a slot */
    private function start(): ?int
    {
        $request = Cache::newRequest();
        $got     = (new \ReflectionMethod(SearchController::class, 'reserveRebuildSlot'))->invoke(null);
        $this->held[$request] = $this->heldSlot()->getValue();

        return $got ? $request : null;
    }

    private function finish(int $request): void
    {
        Cache::resume($request);
        $this->heldSlot()->setValue(null, $this->held[$request]);
        (new \ReflectionMethod(SearchController::class, 'releaseRebuildSlot'))->invoke(null);
    }

    private function heldSlot(): \ReflectionProperty
    {
        return new \ReflectionProperty(SearchController::class, 'heldRebuildSlot');
    }

    /** @return list<int> the requests that got a slot, of $tries */
    private function startMany(int $tries): array
    {
        return array_values(array_filter(array_map(fn (): ?int => $this->start(), range(1, $tries))));
    }

    private function search(string $q): \WP_REST_Response
    {
        Cache::newRequest();
        SearchRepository::$categories = [];

        return (new SearchController())->handle_search(new \WP_REST_Request(['q' => $q, 'type' => '']));
    }

    private function trending(): \WP_REST_Response
    {
        Cache::newRequest();

        return (new SearchController())->handle_search(new \WP_REST_Request(['trending' => '1']));
    }

    /** @return array<string, array{int|null, int}> */
    public static function limits(): array
    {
        return ['the default' => [null, self::LIMIT], 'raised' => [35, 35], 'one' => [1, 1], 'a bad value' => [0, 1]];
    }

    #[DataProvider('limits')]
    public function testAsManyRequestsAsTheLimitGetASlot(?int $filter, int $limit): void
    {
        $GLOBALS['__max_rebuilds'] = $filter;

        self::assertCount($limit, $this->startMany($limit), 'every slot is found, wherever the search starts');
        self::assertNull($this->start());
    }

    public function testAFinishedRequestFreesItsOwnSlotOnly(): void
    {
        $running = $this->startMany(self::LIMIT);
        $this->finish($running[4]);

        self::assertCount(1, $this->startMany(3));
    }

    /** Requests that overlap in any way leave no slot behind. */
    public function testOverlappingRequestsUseUpNoSlot(): void
    {
        mt_srand(7);
        $running = [];
        for ($i = 0; $i < 600; $i++) {
            if ($running !== [] && mt_rand(0, 1) === 1) {
                $this->finish(array_splice($running, mt_rand(0, count($running) - 1), 1)[0]);
            } elseif (count($running) < self::LIMIT) {
                $running[] = $got = $this->start();
                self::assertNotNull($got, 'fewer than the limit are running');
            }
            Cache::$now += mt_rand(0, 1);
        }
        array_map($this->finish(...), $running);

        self::assertCount(self::LIMIT, $this->startMany(self::LIMIT + 5));
    }

    /** A killed worker never frees its slot. Other searches in between don't keep it alive. */
    public function testTheSlotsOfKilledWorkersFreeThemselves(): void
    {
        $this->startMany(self::LIMIT - 1);
        for ($s = 0; $s < 9; $s++) {
            Cache::$now += 10;
            if ($s < 8) {
                $this->finish((int) $this->start());
            }
        }

        self::assertCount(self::LIMIT, $this->startMany(self::LIMIT + 5));
    }

    /** A worker that outlives its slot leaves the next holder's alone. */
    public function testASlotTakenOverIsNotFreedByItsEarlierHolder(): void
    {
        $GLOBALS['__max_rebuilds'] = 1;
        $slow = (int) $this->start();
        Cache::$now += SearchController::REBUILD_SLOT_TTL;
        self::assertNotNull($this->start());

        $this->finish($slow);

        self::assertNull($this->start());
    }

    public function testARequestThatGotNoSlotFreesNone(): void
    {
        $this->startMany(self::LIMIT);
        Cache::newRequest();
        self::assertNull($this->start());
        $this->finish((int) array_key_last($this->held));

        self::assertNull($this->start());
    }

    /** Through the endpoint: a search frees its slot, and with all slots taken it answers 503. */
    public function testASearchFreesItsSlotAndIsRefusedWhenAllAreTaken(): void
    {
        $GLOBALS['__max_rebuilds'] = 1;
        self::assertSame(200, $this->search('atom')->get_status());
        self::assertSame(200, $this->search('osmosis')->get_status());

        self::assertNotNull($this->start());
        self::assertSame(503, $this->search('juno')->get_status());
    }

    /** The trending list takes and frees a slot the same way. */
    public function testTheTrendingListFreesItsSlotAndIsRefusedWhenAllAreTaken(): void
    {
        $GLOBALS['__max_rebuilds'] = 1;
        self::assertSame(200, $this->trending()->get_status());
        self::assertNotNull($this->start());

        TestCacheStore::$loggedIn = true; // an answer of its own, not cached yet
        self::assertSame(503, $this->trending()->get_status());
    }

    /** Many people typing at once: none is refused up to the breaker's threshold, and then it does trip. */
    public function testTheBreakerLeavesRoomForManyPeopleTyping(): void
    {
        $refused = [];
        for ($i = 0; $i <= SearchController::BREAKER_REBUILD_THRESHOLD; $i++) {
            if ($this->search('name' . $i)->get_status() !== 200) {
                $refused[] = $i;
            }
        }

        self::assertGreaterThanOrEqual(400, SearchController::BREAKER_REBUILD_THRESHOLD);
        self::assertSame([], $refused);
        self::assertSame(503, $this->search('one more')->get_status(), 'a real flood still trips it');
        Cache::$now += SearchController::BREAKER_TRIP_TTL;
        self::assertSame(200, $this->search('later')->get_status());
    }

    /** How many rebuilds run at once stays limited while the breaker is nowhere near tripping. */
    public function testTheLimitAtOnceHoldsWithoutTheBreaker(): void
    {
        self::assertSame(20, self::LIMIT);
        $running = $this->startMany(self::LIMIT);

        self::assertCount(self::LIMIT, $running);
        self::assertSame(503, $this->search('atom')->get_status());
        Cache::newRequest();
        self::assertFalse(wp_cache_get(SearchController::BREAKER_TRIPPED_KEY, 'bcc_search'), 'the breaker did not trip');

        $this->finish($running[0]);
        self::assertSame(200, $this->search('atom')->get_status());
    }

    /** @return array<string, array{bool}> */
    public static function cachesThatHoldNoSlot(): array
    {
        return ['add says yes to everyone' => [true], 'add is always refused' => [false]];
    }

    /** Without a slot to hold there is no limit, and no search is turned away. */
    #[DataProvider('cachesThatHoldNoSlot')]
    public function testACacheThatHoldsNoSlotTurnsNoSearchAway(bool $answer): void
    {
        $GLOBALS['__slot_add'] = $answer;
        $running = $this->startMany(self::LIMIT * 2);

        self::assertCount(self::LIMIT * 2, $running);
        array_map($this->finish(...), $running);
        self::assertSame(200, $this->search('atom')->get_status());
    }
}
