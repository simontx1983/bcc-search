<?php

declare(strict_types=1);

namespace BCC\Search\Tests\Unit;

use BCC\Core\Security\Throttle;
use BCC\Search\Controllers\SearchController;
use BCC\Search\DTO\PageCandidateDTO;
use BCC\Search\DTO\PageHydratedDTO;
use BCC\Search\Repositories\SearchRepository;
use BCC\Search\Tests\Stubs\FakeScoreReadService;
use BCC\Search\Tests\Stubs\FakeValidatorChainRead;
use BCC\Search\Tests\Stubs\TestCacheStore;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/** `GET /search?group=name`: one result per name, with that name's pages inside. */
#[CoversClass(SearchController::class)]
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class GroupedSearchTest extends TestCase
{
    private const GROUP_FIELDS = ['page_name', 'page_count', 'page_count_is_minimum', 'pages'];

    protected function setUp(): void
    {
        parent::setUp();
        require_once __DIR__ . '/../Stubs/search-controller-env-stub.php';
        TestCacheStore::reset();
        FakeScoreReadService::reset();
        FakeValidatorChainRead::reset();
        SearchRepository::reset();
        Throttle::$allow = true;
        SearchRepository::$categories = [];
    }

    private static function seed(int $id, string $title, ?string $type = 'validator'): void
    {
        SearchRepository::$candidates[]   = new PageCandidateDTO($id, $title);
        SearchRepository::$pagesById[$id] = new PageHydratedDTO($id, $title, 'page-' . $id, null, null, null, $type);
    }

    /** @return array<string, mixed> */
    private static function score(float $ranking, bool $claimVerified = false): array
    {
        return [
            'total_score' => 42.0, 'reputation_tier' => 'trusted', 'ranking_score' => $ranking, 'endorsement_count' => 3,
            'is_verified' => false, 'is_claim_verified' => $claimVerified, 'follower_count' => 7,
        ];
    }

    /** @param array<string, string> $params */
    private static function search(array $params): \WP_REST_Response
    {
        return (new SearchController())->handle_search(new \WP_REST_Request($params + ['type' => '']));
    }

    /** @return list<array<string, mixed>> */
    private static function grouped(string $q): array
    {
        $response = self::search(['q' => $q, 'group' => 'name']);
        self::assertSame(200, $response->get_status());

        return $response->get_data()['results'];
    }

    public function testManyPagesWithOneNameLeaveRoomForOtherNames(): void
    {
        for ($id = 1; $id <= 30; $id++) {
            self::seed($id, 'Acme');
        }
        for ($id = 101; $id <= 115; $id++) {
            self::seed($id, 'Acme Node ' . $id);
        }

        $flat = array_column(self::search(['q' => 'acme'])->get_data()['results'], 'page_name');
        self::assertSame(array_fill(0, 12, 'Acme'), $flat, 'without grouping one name takes every place');

        $names = array_column(self::grouped('acme'), 'page_name');
        self::assertCount(12, $names);
        self::assertSame($names, array_unique($names));
        self::assertSame('Acme', $names[0]);
    }

    public function testAGroupSaysHowManyAndClaimsNothingElse(): void
    {
        self::seed(1, 'Acme');
        self::seed(2, "ACME ", 'builder');
        self::seed(3, 'Acme Tools');
        FakeScoreReadService::$scoresById = [1 => self::score(70.0, true), 2 => self::score(5.0), 3 => self::score(5.0)];

        [$group, $single] = self::grouped('acme');

        self::assertSame(self::GROUP_FIELDS, array_keys($group));
        self::assertSame('Acme', $group['page_name']);
        self::assertSame(2, $group['page_count']);
        self::assertFalse($group['page_count_is_minimum']);
        self::assertSame([1, 2], array_column($group['pages'], 'page_id'));
        // Each page keeps its own check mark, and its own kind's link.
        self::assertSame([true, false], array_column($group['pages'], 'is_claim_verified'));
        self::assertSame(['/v/page-1', '/p/page-2'], array_column($group['pages'], 'page_url'));

        self::assertSame(3, $single['page_id'], 'one page with a name is the row it always was');
        self::assertArrayNotHasKey('pages', $single);
    }

    public function testThePagesInsideCarryTheirOwnChainFromOneRead(): void
    {
        require_once __DIR__ . '/../Stubs/validator-chain-contract-stub.php';
        self::seed(1, 'Acme');
        self::seed(2, 'Acme');
        self::seed(3, 'Acme Tools');
        FakeValidatorChainRead::$names = [1 => 'Cosmos Hub', 2 => 'Osmosis', 3 => 'Juno'];

        [$group, $single] = self::grouped('acme');

        self::assertSame(['Cosmos Hub', 'Osmosis'], array_column($group['pages'], 'chain_name'));
        self::assertSame('Juno', $single['chain_name']);
        self::assertCount(1, FakeValidatorChainRead::$calls);
        self::assertCount(1, SearchRepository::$hydrateCalls);
    }

    public function testVerifiedPagesComeFirstAndALookAlikeDoesNotLiftTheName(): void
    {
        self::seed(1, 'Acme');
        self::seed(2, 'Acme');
        self::seed(3, 'Acme Tools');
        // 1 is a look-alike with the best score of all. 3 ranks above the verified page.
        FakeScoreReadService::$scoresById = [1 => self::score(80.0), 2 => self::score(1.0, true), 3 => self::score(60.0)];

        [$first, $second] = self::grouped('acme');

        self::assertSame(3, $first['page_id']);
        self::assertSame([2, 1], array_column($second['pages'], 'page_id'));
    }

    public function testAPageNoLongerListedIsNotCounted(): void
    {
        self::seed(1, 'Acme');
        self::seed(2, 'Acme');
        self::seed(3, 'Acme');
        self::seed(4, 'Acme Tools');
        self::seed(5, 'Acme Tools');
        unset(SearchRepository::$pagesById[2], SearchRepository::$pagesById[4]);

        [$group, $single] = self::grouped('acme');

        self::assertSame(2, $group['page_count']);
        self::assertSame([1, 3], array_column($group['pages'], 'page_id'));
        self::assertSame(5, $single['page_id'], 'one page left is a normal row');
        self::assertArrayNotHasKey('pages', $single);
    }

    public function testTheCountIsRightWhenNotAllPagesAreSent(): void
    {
        for ($id = 1; $id <= 70; $id++) {
            self::seed($id, 'Acme');
        }

        [$group] = self::grouped('acme');

        self::assertSame(70, $group['page_count']);
        self::assertFalse($group['page_count_is_minimum']);
        self::assertCount(50, $group['pages']);
        self::assertSame('acme', SearchRepository::$lastSearchArgs[0]);
    }

    public function testAFullCandidateListMakesTheCountAMinimum(): void
    {
        for ($id = 1; $id <= 501; $id++) {
            self::seed($id, 'Acme');
        }

        [$group] = self::grouped('acme');

        self::assertSame(500, $group['page_count']);
        self::assertTrue($group['page_count_is_minimum']);
    }

    public function testNoAnswerAsksForMoreThanAHundredPages(): void
    {
        for ($id = 1; $id <= 400; $id++) {
            self::seed($id, 'Acme ' . ($id % 20));
        }

        self::grouped('acme');

        self::assertCount(100, FakeScoreReadService::$lastRequestedIds ?? []);
        self::assertLessThanOrEqual(100, count(SearchRepository::$hydrateCalls[0]));
    }

    public function testAGroupAlwaysHasAtLeastTwoPagesInside(): void
    {
        // The searched name is big enough to take every place that is left.
        for ($id = 1; $id <= 100; $id++) {
            self::seed($id, 'Acme');
        }
        for ($id = 101; $id <= 169; $id++) {
            self::seed($id, 'Acme ' . (10 + $id % 23));
        }

        $rows = self::grouped('acme');

        self::assertCount(12, $rows);
        foreach ($rows as $row) {
            self::assertGreaterThanOrEqual(2, count($row['pages']), $row['page_name']);
        }
    }

    public function testPagesWhoseNameIsEmptyAreNotOneName(): void
    {
        self::seed(1, "\u{200B}");
        self::seed(2, "\u{200B}");

        self::assertSame([1, 2], array_column(self::grouped('acme'), 'page_id'));
    }

    public function testTheTwoFormsNeverShareACachedAnswer(): void
    {
        self::seed(1, 'Acme');
        self::seed(2, 'Acme');

        self::assertSame([1, 2], array_column(self::search(['q' => 'acme'])->get_data()['results'], 'page_id'));
        self::assertSame(self::GROUP_FIELDS, array_keys(self::grouped('acme')[0]));

        // Both are warm now, and each still answers in its own form.
        Throttle::$allow = false;
        self::assertSame([1, 2], array_column(self::search(['q' => 'acme'])->get_data()['results'], 'page_id'));
        self::assertSame(self::GROUP_FIELDS, array_keys(self::grouped('acme')[0]));
    }

    public function testAnyOtherGroupIsABadRequestAlsoWhenTheAnswerIsWarm(): void
    {
        self::seed(1, 'Acme');
        self::search(['q' => 'acme']);

        $response = self::search(['q' => 'acme', 'group' => 'chain']);

        self::assertSame(400, $response->get_status());
        self::assertSame('bcc_invalid_request', $response->get_data()['code']);
    }

    public function testAFailedScoreReadIsStillAnErrorAndNotAnUnrankedList(): void
    {
        self::seed(1, 'Acme');
        self::seed(2, 'Acme');
        FakeScoreReadService::$throw = true;

        self::assertSame(503, self::search(['q' => 'acme', 'group' => 'name'])->get_status());
    }
}
