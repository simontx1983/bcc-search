<?php

declare(strict_types=1);

namespace BCC\Search\Tests\Unit;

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

/** `chain_name` on a search result: one read for the page, and an extra that never costs a result. */
#[CoversClass(SearchController::class)]
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class SearchResultChainNameTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        require_once __DIR__ . '/../Stubs/search-controller-env-stub.php';
        TestCacheStore::reset();
        FakeScoreReadService::reset();
        FakeValidatorChainRead::reset();
        SearchRepository::reset();
        SearchRepository::$categories = [];
        foreach ([1 => 'validator', 2 => 'builder', 3 => 'validator', 4 => null, 5 => 'nft', 6 => 'validator'] as $id => $type) {
            SearchRepository::$candidates[]   = new PageCandidateDTO($id, 'Acme');
            SearchRepository::$pagesById[$id] = new PageHydratedDTO($id, 'Acme', 'acme-' . $id, null, null, null, $type);
        }
        FakeValidatorChainRead::$names = [1 => 'Cosmos Hub', 2 => 'not a validator', 3 => 'Osmosis'];
    }

    private static function withContract(): void
    {
        require_once __DIR__ . '/../Stubs/validator-chain-contract-stub.php';
    }

    /** @return array<int, string|null> page id => chain_name; every row must have the key */
    private static function chains(): array
    {
        $response = (new SearchController())->handle_search(new \WP_REST_Request(['q' => 'acme', 'type' => '']));
        self::assertSame(200, $response->get_status());
        $out = [];
        foreach ($response->get_data()['results'] as $row) {
            self::assertArrayHasKey('chain_name', $row);
            $out[$row['page_id']] = $row['chain_name'];
        }
        ksort($out);

        return $out;
    }

    public function testValidatorPagesCarryTheirChainFromOneRead(): void
    {
        self::withContract();

        // 6 is a validator page whose chain isn't known: null, never a guess.
        self::assertSame([1 => 'Cosmos Hub', 2 => null, 3 => 'Osmosis', 4 => null, 5 => null, 6 => null], self::chains());
        self::assertCount(1, FakeValidatorChainRead::$calls);
        self::assertEqualsCanonicalizing([1, 3, 6], FakeValidatorChainRead::$calls[0]);
    }

    public function testACachedAnswerAsksNothing(): void
    {
        self::withContract();
        $first = self::chains();

        self::assertSame($first, self::chains());
        self::assertCount(1, FakeValidatorChainRead::$calls);
    }

    public function testResultsWithoutAValidatorPageAskNothing(): void
    {
        self::withContract();
        SearchRepository::$candidates = [new PageCandidateDTO(2, 'Acme'), new PageCandidateDTO(5, 'Acme')];

        self::assertSame([2 => null, 5 => null], self::chains());
        self::assertSame([], FakeValidatorChainRead::$calls);
    }

    public function testAReadThatThrowsCostsTheNamesAndNoResult(): void
    {
        self::withContract();
        FakeValidatorChainRead::$throw = true;

        self::assertSame(array_fill_keys([1, 2, 3, 4, 5, 6], null), self::chains());
    }

    public function testABccCoreWithoutTheContractIsAskedNothing(): void
    {
        self::assertSame(array_fill_keys([1, 2, 3, 4, 5, 6], null), self::chains());
        self::assertSame([], FakeValidatorChainRead::$calls);
    }
}
