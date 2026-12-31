<?php

declare(strict_types=1);

namespace BCC\Search\Tests\Unit;

use BCC\Search\Controllers\GroupSearchController;
use BCC\Search\Controllers\UserSearchController;
use BCC\Search\Tests\Stubs\UserSearchGenStore;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * S-047 / S-048 / S-050a on the member and group search routes.
 *
 * - S-050a: a cache hit is answered before the rate limiter is asked (the
 *   contract says cached read paths never answer 429); a miss, and a query
 *   refused by the quality gate, still spend the budget.
 * - A member is searched for by any name of two letters or more; the
 *   community search keeps the rules for texts.
 * - S-047: the member-search cache entry does not depend on `limit`, so one
 *   expensive pass serves every `limit`, each request taking its own prefix.
 * - S-048: a member search that could not run (PeepSo or the matcher not
 *   loaded) answers the route's 503 and writes no cache entry.
 *
 * Behavioural, through the real handle() against the recording shims in
 * user-search-generation-stub.php. One process per test: the stub defines
 * global functions.
 */
#[CoversClass(UserSearchController::class)]
#[CoversClass(GroupSearchController::class)]
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class UserGroupSearchCacheFirstTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        require_once dirname(__DIR__) . '/Stubs/user-search-generation-stub.php';
        UserSearchGenStore::reset();
    }

    private function searchUsers(string $q = 'alice', ?int $limit = null): \WP_REST_Response
    {
        $params = ['q' => $q];
        if ($limit !== null) {
            $params['limit'] = $limit;
        }
        return (new UserSearchController())->handle(new \WP_REST_Request($params));
    }

    private function searchGroups(string $q = 'builders', ?int $limit = null): \WP_REST_Response
    {
        $params = ['q' => $q];
        if ($limit !== null) {
            $params['limit'] = $limit;
        }
        return (new GroupSearchController())->handle(new \WP_REST_Request($params));
    }

    /** @return array{results: list<array<string, mixed>>, meta: array<string, mixed>} */
    private static function body(\WP_REST_Response $r): array
    {
        $data = $r->get_data();
        self::assertIsArray($data);
        self::assertIsArray($data['results']);
        self::assertIsArray($data['meta']);
        return $data;
    }

    // ── S-050a: a hit does not spend the budget ────────────────────────

    public function testAWarmMemberSearchHitIsServedWhileTheLimiterDeniesEverything(): void
    {
        self::assertSame(200, $this->searchUsers()->get_status());

        UserSearchGenStore::$throttleAllow = false;
        $hit = $this->searchUsers();

        self::assertSame(200, $hit->get_status(), 'a warm hit must not answer 429');
        self::assertCount(1, UserSearchGenStore::$serviceCalls, 'the hit did no work');
    }

    public function testAColdMemberSearchStillAnswers429WhenTheLimiterDenies(): void
    {
        $this->searchUsers('alice');
        UserSearchGenStore::$throttleAllow = false;

        $cold = $this->searchUsers('barbara');

        self::assertSame(429, $cold->get_status());
        self::assertCount(1, UserSearchGenStore::$serviceCalls, 'a refused request does no work');
    }

    public function testAMemberSearchQueryTheGateRefusesStillSpendsTheBudget(): void
    {
        UserSearchGenStore::$throttleAllow = false;

        self::assertSame(429, $this->searchUsers('x')->get_status());
    }

    public function testAMemberIsSearchedForByAnyNameACommunityStaysWithItsRules(): void
    {
        foreach (['Will', 'JJ', 'de la', '丽丽'] as $name) {
            self::assertCount(1, self::body($this->searchUsers($name))['results'], $name);
            self::assertSame([], self::body($this->searchGroups($name))['results'], $name);
        }
        self::assertSame(['Will', 'JJ', 'de la', '丽丽'], array_column(UserSearchGenStore::$serviceCalls, 0));
        self::assertSame([], UserSearchGenStore::$groupCalls);

        self::assertSame([], self::body($this->searchUsers('--'))['results']);
        self::assertCount(4, UserSearchGenStore::$serviceCalls, 'signs only: no work');
    }

    public function testADifferentViewerDoesNotGetAnotherViewersHitFreeOfTheBudget(): void
    {
        $this->searchUsers();                              // viewer 0 warms its own entry
        UserSearchGenStore::$throttleAllow = false;
        UserSearchGenStore::$viewerId      = 77;

        self::assertSame(429, $this->searchUsers()->get_status(), 'a signed-in viewer has its own, cold entry');
    }

    public function testAWarmGroupSearchHitIsServedWhileTheLimiterDeniesEverything(): void
    {
        self::assertSame(200, $this->searchGroups()->get_status());

        UserSearchGenStore::$throttleAllow = false;
        $hit = $this->searchGroups();

        self::assertSame(200, $hit->get_status());
        self::assertCount(1, UserSearchGenStore::$groupCalls);
    }

    public function testAColdGroupSearchAndAGateRefusedQueryStillAnswer429(): void
    {
        $this->searchGroups('builders');
        UserSearchGenStore::$throttleAllow = false;

        self::assertSame(429, $this->searchGroups('another')->get_status());
        self::assertSame(429, $this->searchGroups('x')->get_status());
        self::assertCount(1, UserSearchGenStore::$groupCalls);
    }

    // ── S-047: one entry for every limit ───────────────────────────────

    public function testEveryLimitIsServedFromOneEntryAndOneUnderlyingSearch(): void
    {
        UserSearchGenStore::$serviceResultCount = 30;

        $five   = self::body($this->searchUsers('alice', 5));
        $twenty = self::body($this->searchUsers('alice', 20));
        $max    = self::body($this->searchUsers('alice', 50));
        $dflt   = self::body($this->searchUsers('alice'));

        self::assertCount(1, UserSearchGenStore::$serviceCalls, 'each limit used to be its own cold pass');
        self::assertSame(50, UserSearchGenStore::$serviceCalls[0][1], 'the one pass is at the maximum');
        self::assertCount(5, $five['results']);
        self::assertSame(5, $five['meta']['count']);
        self::assertCount(20, $twenty['results']);
        self::assertSame(20, $twenty['meta']['count']);
        self::assertCount(30, $max['results']);
        self::assertSame(30, $max['meta']['count']);
        self::assertCount(20, $dflt['results'], 'the default limit is still 20');
        self::assertSame('alice', $five['meta']['query']);
    }

    public function testASmallerLimitIsAPrefixOfTheLargerAnswer(): void
    {
        UserSearchGenStore::$serviceResultCount = 30;

        $five = self::body($this->searchUsers('alice', 5));
        $ten  = self::body($this->searchUsers('alice', 10));

        self::assertSame($five['results'], array_slice($ten['results'], 0, 5));
    }

    public function testAnOutOfRangeLimitIsStillClamped(): void
    {
        UserSearchGenStore::$serviceResultCount = 80;

        self::assertCount(50, self::body($this->searchUsers('alice', 500))['results']);
        self::assertCount(20, self::body($this->searchUsers('alice', 0))['results'], 'zero is the default, not unlimited');
    }

    public function testADifferentViewerNeverSharesAnEntry(): void
    {
        $this->searchUsers('alice', 20);
        UserSearchGenStore::$viewerId = 77;
        $this->searchUsers('alice', 20);

        self::assertSame([0, 77], array_column(UserSearchGenStore::$serviceCalls, 2));
    }

    // ── S-048: a search that could not run is a 503, never cached ──────

    public function testASearchThatCouldNotRunIsA503AndWritesNoCacheEntry(): void
    {
        UserSearchGenStore::$serviceThrows = 'UserSearchRepository::search: PeepSoUserSearch is not loaded';

        $r = $this->searchUsers();

        self::assertSame(503, $r->get_status());
        $data = $r->get_data();
        self::assertIsArray($data);
        self::assertSame('bcc_upstream_unavailable', $data['code']);
        self::assertSame('5', $r->get_headers()['Retry-After'] ?? null);
        self::assertSame([], array_filter(
            UserSearchGenStore::$setKeys,
            static fn (string $k): bool => str_starts_with($k, 'user_search_')
        ));

        // Anti-vacuity: once it can run again, the next request is a real answer.
        UserSearchGenStore::$serviceThrows = null;
        self::assertSame(200, $this->searchUsers()->get_status());
    }

    // WordPress no longer writes a failed read to its own log: these lines are the only report of it.

    public function testAFailedMemberReadIsReportedOnceWithoutTheTypedWords(): void
    {
        require_once dirname(__DIR__) . '/Stubs/recording-logger-stub.php';
        UserSearchGenStore::$serviceThrows = 'UserSearchRepository::publicIdentities users';

        self::assertSame(503, $this->searchUsers('zebrafinch')->get_status());

        self::assertSame([[
            'error',
            '[bcc-search] user search failed',
            ['error' => 'UserSearchRepository::publicIdentities users'],
        ]], \BCC\Core\Log\Logger::$lines);
    }

    public function testAFailedCommunityReadIsReportedOnceWithoutTheTypedWords(): void
    {
        require_once dirname(__DIR__) . '/Stubs/recording-logger-stub.php';
        UserSearchGenStore::$groupsThrow = 'GroupSearchRepository::search query failed';

        self::assertSame(503, $this->searchGroups('zebrafinch')->get_status());

        self::assertSame([[
            'error',
            '[bcc-search] group search failed',
            ['error' => 'GroupSearchRepository::search query failed'],
        ]], \BCC\Core\Log\Logger::$lines);
    }
}
