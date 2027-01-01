<?php

declare(strict_types=1);

namespace BCC\Search\Tests\Unit;

use BCC\Core\DB\AdvisoryLock;
use BCC\Core\Security\Throttle;
use BCC\Search\Controllers\SearchController;
use BCC\Search\DTO\PageCandidateDTO;
use BCC\Search\DTO\PageHydratedDTO;
use BCC\Search\Repositories\SearchRepository;
use BCC\Search\Tests\Stubs\FakeScoreReadService;
use BCC\Search\Tests\Stubs\TestCacheStore;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * Behavioural pins for SearchController::handle_search().
 *
 * ## What this pins
 *
 *   1. Empty-result short-circuits (unknown `type`, q outside 2..100,
 *      junk-gate rejection) return `{results: [], categories: []}` —
 *      the contract v1.46 shape — while a *legitimately* empty search
 *      keeps the full category list.
 *   2. The §J anti-impersonation guarantee: a claim-verified page always
 *      outranks an unverified same-normalised-name lookalike, however
 *      high the lookalike's trust/text score — and the demotion is
 *      demote-only (different-name pages are never boosted or clamped).
 *   3. The PRERANK_TOP_K enrichment cutoff and LIMIT winner cap.
 *
 * ## Isolation strategy
 *
 * Each test runs in its own subprocess. setUp() loads
 * tests/Stubs/search-controller-env-stub.php, which defines fakes at the
 * production FQNs for every collaborator (Throttle, ServiceLocator,
 * AdvisoryLock, SearchRepository, PeepSo, WP_REST_*, wp_cache_* et al.)
 * before requiring the REAL controller — same subprocess-fake-at-FQN
 * pattern as UserSearchServiceTest. QueryQualityGate is the real class.
 *
 * The stub environment fixes wp_using_ext_object_cache() === false and
 * AdvisoryLock winners, so the circuit breaker, rebuild-slot gauge, LKG
 * serving and stale-while-revalidate loser paths are deliberately NOT
 * exercised here — they need a real object cache (see stub header).
 */
#[CoversClass(SearchController::class)]
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class SearchControllerHandleSearchTest extends TestCase
{
    private const CATEGORIES = [
        ['slug' => 'defi', 'name' => 'DeFi'],
        ['slug' => 'validators', 'name' => 'Validators'],
    ];

    private const EMPTY_SHORT_CIRCUIT = ['results' => [], 'categories' => []];

    protected function setUp(): void
    {
        parent::setUp();
        require_once __DIR__ . '/../Stubs/search-controller-env-stub.php';
        TestCacheStore::reset();
        FakeScoreReadService::reset();
        \BCC\Core\ServiceLocator::$inspectRealResult = 'real';
        SearchRepository::reset();
        Throttle::$allow     = true;
        AdvisoryLock::$acquire = true;
        SearchRepository::$categories = self::CATEGORIES;
    }

    private function dispatch(string $q, string $type = '', ?string $kind = null): \WP_REST_Response
    {
        $params = ['q' => $q, 'type' => $type];
        if ($kind !== null) {
            $params['kind'] = $kind;
        }
        return (new SearchController())->handle_search(new \WP_REST_Request($params));
    }

    /**
     * Seed one page into both the candidate pool and the hydration map.
     */
    private function seedPage(int $id, string $title, ?string $pageType = null): void
    {
        SearchRepository::$candidates[]   = new PageCandidateDTO($id, $title);
        SearchRepository::$pagesById[$id] = new PageHydratedDTO(
            id:           $id,
            title:        $title,
            slug:         'page-' . $id,
            categoryName: null,
            categorySlug: null,
            avatarHash:   null,
            pageType:     $pageType,
        );
    }

    /** @return array<int, string> page_id => page_url */
    private static function urlByPageId(\WP_REST_Response $response): array
    {
        $data = $response->get_data();
        self::assertIsArray($data);
        $out = [];
        foreach ($data['results'] as $row) {
            $out[(int) $row['page_id']] = $row['page_url'];
        }
        return $out;
    }

    /**
     * Full enriched-score row as the trust engine's read model emits it.
     *
     * @return array<string, mixed>
     */
    private static function score(float $ranking, bool $claimVerified): array
    {
        return [
            'total_score'       => 42.0,
            'reputation_tier'   => 'steady',
            'ranking_score'     => $ranking,
            'endorsement_count' => 3,
            'is_verified'       => $claimVerified,
            'is_claim_verified' => $claimVerified,
            'follower_count'    => 7,
        ];
    }

    /** @return list<int> */
    private static function resultPageIds(\WP_REST_Response $response): array
    {
        $data = $response->get_data();
        self::assertIsArray($data);
        self::assertArrayHasKey('results', $data);
        self::assertIsArray($data['results']);
        return array_column($data['results'], 'page_id');
    }

    /** @return array<string, mixed> */
    private function cacheEntriesWithPrefix(string $prefix): array
    {
        $out = [];
        foreach (TestCacheStore::groupEntries('bcc_search') as $key => $value) {
            if (str_starts_with($key, $prefix)) {
                $out[$key] = $value;
            }
        }
        return $out;
    }

    // ── Guards ahead of the short-circuits ─────────────────────────────

    public function testRateLimitedRequestIsRejectedBeforeAnyRepositoryWork(): void
    {
        Throttle::$allow = false;

        $response = $this->dispatch('bitcoin');

        self::assertSame(429, $response->get_status());
        $data = $response->get_data();
        self::assertIsArray($data);
        self::assertSame('bcc_rate_limited', $data['code']);
        self::assertFalse(SearchRepository::$searchCalled);
    }

    // ── A cached read never spends the rate-limit budget (contract §1.4.4) ──

    public function testAWarmCacheHitIsServedWhileTheLimiterDeniesEverything(): void
    {
        $this->seedPage(1, 'Acme');
        $warm = $this->dispatch('acme');
        self::assertSame(200, $warm->get_status());
        self::assertSame([1], self::resultPageIds($warm));

        Throttle::$allow                = false;
        SearchRepository::$searchCalled = false;

        $hit = $this->dispatch('acme');

        self::assertSame(200, $hit->get_status(), 'a warm hit must not answer 429');
        self::assertSame([1], self::resultPageIds($hit));
        self::assertFalse(SearchRepository::$searchCalled, 'a hit does no repository work');
    }

    public function testAColdRequestStillAnswers429WhenTheLimiterDenies(): void
    {
        $this->seedPage(1, 'Acme');
        $this->dispatch('acme');                     // warms "acme" only

        Throttle::$allow = false;

        $cold = $this->dispatch('zzzbeta');          // a different, cold query

        self::assertSame(429, $cold->get_status());
        self::assertFalse(SearchRepository::$searchCalled === true && SearchRepository::$lastSearchArgs[0] === 'zzzbeta');
    }

    public function testACachedAnswerIsNotSharedAcrossKinds(): void
    {
        $this->seedPage(1, 'Acme', 'validator');
        $this->dispatch('acme');                     // warms the unfiltered key only

        Throttle::$allow = false;

        // The kind-filtered answer is a different cache key: a miss, so it
        // spends the budget and is refused.
        self::assertSame(429, $this->dispatch('acme', '', 'validator')->get_status());
    }

    public function testAStaleEntryIsNotAHitSoItStillSpendsTheBudget(): void
    {
        $this->seedPage(1, 'Acme');
        $this->dispatch('acme');
        $this->ageSearchEntries();

        Throttle::$allow = false;

        self::assertSame(429, $this->dispatch('acme')->get_status());
    }

    public function testAnInvalidKindIsStillThrottledBeforeItsAnswer(): void
    {
        $this->seedPage(1, 'Acme');
        $this->dispatch('acme');

        Throttle::$allow = false;

        // Unknown kind never matches a cache key; it is a bad request that
        // spends the caller's budget (429 first), as before.
        self::assertSame(429, $this->dispatch('acme', '', 'member')->get_status());
    }

    public function testAWarmTrendingHitIsServedWhileTheLimiterDeniesEverything(): void
    {
        SearchRepository::$fallbackIds = [1, 2];
        $this->seedPage(1, 'Alpha');
        $this->seedPage(2, 'Beta');
        $warm = (new SearchController())->handle_search(new \WP_REST_Request(['trending' => '1']));
        self::assertSame(200, $warm->get_status());

        Throttle::$allow = false;
        $hit = (new SearchController())->handle_search(new \WP_REST_Request(['trending' => '1']));

        self::assertSame(200, $hit->get_status());
        self::assertSame(self::resultPageIds($warm), self::resultPageIds($hit));
    }

    // ── The login bucket of the key is what keeps a member's answer from a visitor ──

    /** @return array<string, array{0: bool}> primed-as-logged-in => ... */
    public static function loginBuckets(): array
    {
        return [
            'primed logged out, asked logged in' => [false],
            'primed logged in, asked logged out' => [true],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('loginBuckets')]
    public function testASearchAnswerPrimedForOneLoginStateIsNotAHitForTheOther(bool $primedLoggedIn): void
    {
        TestCacheStore::$loggedIn = $primedLoggedIn;
        $this->seedPage(1, 'Acme');
        self::assertSame(200, $this->dispatch('acme')->get_status());

        // Same query, opposite login state, nothing but the limiter denying:
        // a hit would answer 200 from the other audience's entry. It must be
        // a cold request, which the limiter refuses.
        TestCacheStore::$loggedIn = !$primedLoggedIn;
        Throttle::$allow          = false;
        SearchRepository::$searchCalled = false;

        self::assertSame(429, $this->dispatch('acme')->get_status());
        self::assertFalse(SearchRepository::$searchCalled);

        // Anti-vacuity: the primed audience itself still gets its own hit.
        TestCacheStore::$loggedIn = $primedLoggedIn;
        self::assertSame(200, $this->dispatch('acme')->get_status());
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('loginBuckets')]
    public function testATrendingAnswerPrimedForOneLoginStateIsNotAHitForTheOther(bool $primedLoggedIn): void
    {
        SearchRepository::$fallbackIds = [1];
        $this->seedPage(1, 'Alpha');
        TestCacheStore::$loggedIn = $primedLoggedIn;
        $controller = new SearchController();
        self::assertSame(200, $controller->handle_search(new \WP_REST_Request(['trending' => '1']))->get_status());

        TestCacheStore::$loggedIn = !$primedLoggedIn;
        Throttle::$allow          = false;
        self::assertSame(429, $controller->handle_search(new \WP_REST_Request(['trending' => '1']))->get_status());

        TestCacheStore::$loggedIn = $primedLoggedIn;
        self::assertSame(200, $controller->handle_search(new \WP_REST_Request(['trending' => '1']))->get_status());
    }

    public function testAColdTrendingRequestStillAnswers429WhenTheLimiterDenies(): void
    {
        Throttle::$allow = false;

        $cold = (new SearchController())->handle_search(new \WP_REST_Request(['trending' => '1']));

        self::assertSame(429, $cold->get_status());
    }

    // ── A failed rebuild serves the stale entry in hand (S-046) ────────

    /**
     * Age every search/trending answer wrapper so it reads as stale, and
     * mark its body so a test can tell it from the LKG mirror.
     */
    private function ageSearchEntries(): void
    {
        foreach (TestCacheStore::$cache['bcc_search'] ?? [] as $key => $value) {
            if (is_array($value) && isset($value['expires_at'], $value['data'])) {
                TestCacheStore::$cache['bcc_search'][$key]['expires_at'] = time() - 10;
                TestCacheStore::$cache['bcc_search'][$key]['data']       = ['results' => [['page_id' => 777]], 'categories' => []];
            }
        }
    }

    public function testAFailedCandidateQueryServesTheStaleEntryBeforeLkg(): void
    {
        $this->seedPage(1, 'Acme');
        $this->dispatch('acme');                     // writes the wrapper AND the LKG mirror
        $this->ageSearchEntries();
        SearchRepository::$searchThrows = true;

        $response = $this->dispatch('acme');

        self::assertSame(200, $response->get_status());
        self::assertSame([777], self::resultPageIds($response), 'the stale entry in hand, not the LKG mirror');
        $data = $response->get_data();
        self::assertIsArray($data);
        self::assertArrayNotHasKey('stale', $data);
    }

    public function testAFailedHydrateServesTheStaleEntryBeforeLkg(): void
    {
        $this->seedPage(1, 'Acme');
        $this->dispatch('acme');
        $this->ageSearchEntries();
        SearchRepository::$hydrateThrows = true;

        self::assertSame([777], self::resultPageIds($this->dispatch('acme')));
    }

    public function testAFailedRebuildWithNoStaleEntryStillFallsBackToLkgThenA503(): void
    {
        $this->seedPage(1, 'Acme');
        $this->dispatch('acme');
        // Drop the wrapper but keep the LKG mirror: nothing stale in hand.
        foreach (array_keys($this->cacheEntriesWithPrefix('search_')) as $key) {
            if (!str_starts_with($key, 'search_lkg_')) {
                unset(TestCacheStore::$cache['bcc_search'][$key]);
            }
        }
        SearchRepository::$searchThrows = true;

        $lkg = $this->dispatch('acme');
        self::assertSame(200, $lkg->get_status());
        $data = $lkg->get_data();
        self::assertIsArray($data);
        self::assertTrue($data['stale']);

        // No LKG either: a 503 whose message does not claim a rate limit.
        TestCacheStore::$cache['bcc_search'] = [];
        $down = $this->dispatch('acme');
        self::assertSame(503, $down->get_status());
        $body = $down->get_data();
        self::assertIsArray($body);
        self::assertSame('bcc_upstream_unavailable', $body['code']);
        self::assertStringNotContainsString('rate-limited', (string) $body['message']);
    }

    /**
     * WordPress no longer writes a failed search read to its own log, so the
     * controller's line is the only report of it.
     */
    public function testEveryFailedReadIsReportedOnceWithoutTheTypedWords(): void
    {
        require_once dirname(__DIR__) . '/Stubs/recording-logger-stub.php';
        $this->seedPage(1, 'Zebrafinch');
        SearchRepository::$fallbackIds = [1];
        $trending = static fn () => (new SearchController())->handle_search(new \WP_REST_Request(['trending' => '1']));
        $search   = fn () => $this->dispatch('zebrafinch');

        foreach ([
            ['categoriesThrow', $search, 'getCategories failed', 'stub: getCategories failure'],
            ['searchThrows', $search, 'searchCandidates failed', 'stub: searchCandidates failure'],
            ['hydrateThrows', $search, 'hydratePages failed', 'stub: hydratePages failure'],
            ['categoriesThrow', $trending, 'trending getCategories failed', 'stub: getCategories failure'],
            ['fallbackThrows', $trending, 'trending fallback query failed', 'stub: fallback failure'],
            ['hydrateThrows', $trending, 'trending hydratePages failed', 'stub: hydratePages failure'],
        ] as [$fault, $request, $line, $reason]) {
            \BCC\Core\Log\Logger::$lines = [];
            SearchRepository::${$fault}   = true;

            self::assertSame(503, $request()->get_status(), $line);

            SearchRepository::${$fault} = false;
            self::assertSame(
                [['error', '[bcc-search] ' . $line, ['error' => $reason]]],
                \BCC\Core\Log\Logger::$lines
            );
        }
    }

    public function testAFailedTrendingRebuildServesTheStaleEntry(): void
    {
        SearchRepository::$fallbackIds = [1];
        $this->seedPage(1, 'Alpha');
        $controller = new SearchController();
        $controller->handle_search(new \WP_REST_Request(['trending' => '1']));
        $this->ageSearchEntries();
        SearchRepository::$hydrateThrows = true;

        $response = $controller->handle_search(new \WP_REST_Request(['trending' => '1']));

        self::assertSame(200, $response->get_status());
        self::assertSame([777], self::resultPageIds($response));
    }

    // ── Empty-result short-circuits (contract v1.46 shape) ─────────────

    public function testUnknownTypeShortCircuitsWithEmptyCategories(): void
    {
        $response = $this->dispatch('bitcoin', 'not-a-real-category');

        self::assertSame(200, $response->get_status());
        self::assertSame(self::EMPTY_SHORT_CIRCUIT, $response->get_data());
        self::assertFalse(SearchRepository::$searchCalled);
    }

    public function testQueryLengthOutsideTwoToHundredShortCircuits(): void
    {
        foreach (['a', str_repeat('ab', 51)] as $q) { // 1 char, 102 chars
            $response = $this->dispatch($q);
            self::assertSame(200, $response->get_status());
            self::assertSame(self::EMPTY_SHORT_CIRCUIT, $response->get_data(), "q={$q}");
        }
        self::assertFalse(SearchRepository::$searchCalled);
    }

    public function testJunkQueryShortCircuitsAndIsServedFromJunkCacheOnRepeat(): void
    {
        $response = $this->dispatch('aaaa'); // all-one-char → real QueryQualityGate rejects

        self::assertSame(200, $response->get_status());
        self::assertSame(self::EMPTY_SHORT_CIRCUIT, $response->get_data());
        self::assertFalse(SearchRepository::$searchCalled);

        // Cached under a dedicated junk key (never the version-scoped or
        // LKG keys — junk must not survive into the good-data mirror).
        $junk = $this->cacheEntriesWithPrefix('search_junk_');
        self::assertCount(1, $junk);
        self::assertSame(self::EMPTY_SHORT_CIRCUIT, reset($junk));
        self::assertSame([], $this->cacheEntriesWithPrefix('search_lkg_'));

        // Poison the cached entry: a repeat of the same junk query must be
        // served straight from the junk cache (sentinel comes back) and
        // still never reach the repository.
        $key      = array_key_first($junk);
        $sentinel = ['results' => ['sentinel'], 'categories' => []];
        TestCacheStore::$cache['bcc_search'][$key] = $sentinel;

        self::assertSame($sentinel, $this->dispatch('aaaa')->get_data());
        self::assertFalse(SearchRepository::$searchCalled);
    }

    public function testLegitimatelyEmptySearchKeepsFullCategoryList(): void
    {
        // 'ab' passes every gate (length 2, not junk); repository finds
        // nothing. Unlike the short-circuits above, the full category
        // list must survive — the frontend renders category chips on
        // real (even empty) searches.
        $response = $this->dispatch('ab');

        self::assertSame(200, $response->get_status());
        self::assertSame(
            ['results' => [], 'categories' => self::CATEGORIES],
            $response->get_data()
        );
        self::assertSame(['ab', '', 50, ''], SearchRepository::$lastSearchArgs);

        // Version-scoped cache is written (suppresses re-query stampede)…
        self::assertNotEmpty($this->cacheEntriesWithPrefix('search_'));
        // …but an empty result is never promoted to LKG on a
        // non-persistent cache (isEmptyResultVerifiedStable short-circuits).
        self::assertSame([], $this->cacheEntriesWithPrefix('search_lkg_'));
        self::assertSame([], $this->cacheEntriesWithPrefix('search_junk_'));
    }

    // ── Ranking blend / result shape ───────────────────────────────────

    public function testTextRelevanceOrdersResultsWhenTrustEngineHasNoScores(): void
    {
        $this->seedPage(20, 'acme');            // exact match
        $this->seedPage(10, 'Acme Corp');       // prefix match
        $this->seedPage(30, 'Best acme tools'); // substring match

        $response = $this->dispatch('acme');

        self::assertSame([20, 10, 30], self::resultPageIds($response));
        // 4-char query → 80-candidate cap wired through to the repository.
        self::assertSame(['acme', '', 80, ''], SearchRepository::$lastSearchArgs);

        // Row shape is the /cards-aligned contract; scoreless pages emit
        // null/false/0 trust fields, not fabricated values.
        $data = $response->get_data();
        self::assertIsArray($data);
        $row = $data['results'][0];
        self::assertSame(
            [
                'page_id', 'page_name', 'handle', 'page_url', 'avatar_url',
                'trust_score', 'tier', 'endorsements', 'verified',
                'is_claim_verified', 'followers', 'category', 'category_slug', 'chain_name',
            ],
            array_keys($row)
        );
        self::assertSame(20, $row['page_id']);
        self::assertSame('acme', $row['page_name']);
        self::assertSame('page-20', $row['handle']);
        // Untyped seed page → 'builder' default → in-app /p/ route.
        self::assertSame('/p/page-20', $row['page_url']);
        self::assertNull($row['trust_score']);
        self::assertFalse($row['verified']);

        // A BOUND trust engine with no rows for these pages (brand-new pages
        // not yet in the read model) is healthy, not degraded (F-24 review):
        // no tag, LKG mirror written as normal.
        self::assertArrayNotHasKey('system_degraded', $data);
        self::assertNotEmpty($this->cacheEntriesWithPrefix('search_lkg_'));
    }

    public function testSameNamePagesKeepTheirDistinctPublicHandles(): void
    {
        $this->seedPage(11, 'Node', 'validator');
        $this->seedPage(12, 'Node', 'validator');
        SearchRepository::$pagesById[11] = new PageHydratedDTO(11, 'Node', 'node-cosmos', null, null, null, 'validator');
        SearchRepository::$pagesById[12] = new PageHydratedDTO(12, 'Node', 'node-osmosis', null, null, null, 'validator');

        $data = $this->dispatch('node')->get_data();
        self::assertIsArray($data);
        $handles = array_column($data['results'], 'handle', 'page_id');
        self::assertSame('node-cosmos', $handles[11]);
        self::assertSame('node-osmosis', $handles[12]);
    }

    public function testUnboundTrustEngineIsServedDegradedAndNotMirroredToLkg(): void
    {
        // F-24: the NullObject score service (bcc-trust not bound) does not
        // throw — it just returns nothing.
        \BCC\Core\ServiceLocator::$inspectRealResult = 'null';
        $this->seedPage(20, 'acme');

        $data = $this->dispatch('acme')->get_data();

        self::assertIsArray($data);
        self::assertSame([20], array_column($data['results'], 'page_id'));
        self::assertTrue($data['system_degraded'] ?? false);
        self::assertSame([], $this->cacheEntriesWithPrefix('search_lkg_'));
    }

    public function testHealthyTrustEnrichmentIsMirroredToLkgAndNotTagged(): void
    {
        // Control for the two cases above: with real scores the result is a
        // normal one — no degraded tag, LKG mirror written as before.
        $this->seedPage(20, 'acme');
        FakeScoreReadService::$scoresById = [20 => self::score(60.0, false)];

        $data = $this->dispatch('acme')->get_data();

        self::assertIsArray($data);
        self::assertArrayNotHasKey('system_degraded', $data);
        self::assertNotEmpty($this->cacheEntriesWithPrefix('search_lkg_'));
    }

    // ── page_url is the relative Next.js card route (v1.46) ────────────

    public function testPageUrlIsRelativeCardRouteResolvedFromPageType(): void
    {
        // Every peepso-page carries a _bcc_page_type; the response must
        // link to the in-app route (/v//p//c/{slug}), never a WP-origin
        // permalink that would navigate the user off the headless app.
        $this->seedPage(20, 'zeda', 'validator');
        $this->seedPage(21, 'zedb', 'builder');
        $this->seedPage(22, 'zedc', 'nft');

        $urls = self::urlByPageId($this->dispatch('zed'));

        self::assertSame('/v/page-20', $urls[20]);
        self::assertSame('/p/page-21', $urls[21]);
        self::assertSame('/c/page-22', $urls[22]);
    }

    public function testMissingPageTypeDefaultsToBuilderRouteNotOffAppPermalink(): void
    {
        // A page with EMPTY/missing `_bcc_page_type` must still get an
        // in-app route — it defaults to 'builder' → /p/, mirroring
        // bcc-trust's `?: 'builder'` convention. Falling to the WP
        // permalink here would re-open the off-app-navigation bug for
        // any legacy / externally-minted untyped page.
        $this->seedPage(30, 'zeta', null);

        $urls = self::urlByPageId($this->dispatch('zet'));

        self::assertSame('/p/page-30', $urls[30]);
    }

    public function testSetButUnmappedTypeKeepsPermalinkFallback(): void
    {
        // Only a type that is SET but outside the card taxonomy (none in
        // the current catalogue) keeps the defensive permalink — it has
        // no valid /v//p//c/ route to compose.
        $this->seedPage(31, 'zetb', 'dao');

        $urls = self::urlByPageId($this->dispatch('zet'));

        self::assertSame('https://site.test/pages/page-31/', $urls[31]);
    }

    // ── §J anti-impersonation demotion ─────────────────────────────────

    public function testClaimVerifiedPageOutranksSameNameLookalikeWithHigherTrust(): void
    {
        // Impostor: same normalised name ('ACME' → 'acme'), near-max
        // trust ranking. Canonical: claim-verified but far lower score.
        // Without the demotion clamp the impostor wins on the blend.
        $this->seedPage(1, 'ACME');
        $this->seedPage(2, 'Acme');
        FakeScoreReadService::$scoresById = [
            1 => self::score(79.0, false),
            2 => self::score(10.0, true),
        ];

        self::assertSame([2, 1], self::resultPageIds($this->dispatch('acme')));
    }

    /**
     * The trust engine says apart from the claim whether its mark may be
     * shown. Without that answer the claim decides, as before.
     */
    public function testAWithheldMarkIsNotShownAndThePageKeepsItsPlace(): void
    {
        $this->seedPage(1, 'ACME');
        $this->seedPage(2, 'Acme');
        $this->seedPage(3, 'Acme Tools');
        $marks = function (?bool $shown): array {
            TestCacheStore::reset();
            $claimed = self::score(10.0, true) + ($shown === null ? [] : ['claim_mark_shown' => $shown]);
            FakeScoreReadService::$scoresById = [1 => self::score(79.0, false), 2 => $claimed, 3 => self::score(1.0, false)];
            $data = $this->dispatch('acme')->get_data();
            self::assertIsArray($data);

            return array_column($data['results'], 'is_claim_verified', 'page_id');
        };

        // assertSame on the map also pins the order: the claimed page first,
        // the look-alike with far more trust below it.
        self::assertSame([2 => true, 1 => false, 3 => false], $marks(null), 'no answer');
        self::assertSame([2 => true, 1 => false, 3 => false], $marks(true));
        self::assertSame([2 => false, 1 => false, 3 => false], $marks(false));
    }

    /**
     * F-54: each impostor spelling must land in the canonical page's
     * same-name bucket.
     *
     * @return array<string, array{string, string, string}>
     */
    public static function impostorSpellings(): array
    {
        $cases = [
            'multibyte case' => ["\u{00C9}LITE", "\u{00E9}lite", "\u{00E9}lite"],
            'zero-width'     => ["Ac\u{200B}me", 'Acme', 'acme'],
            'soft hyphen'    => ["Ac\u{00AD}me", 'Acme', 'acme'],
            'nbsp'           => ["Acme\u{00A0}Labs", 'Acme Labs', 'acme'],
            'html entity'    => ['Acme &amp; Co', 'Acme & Co', 'acme'],
        ];
        if (class_exists('\Normalizer')) {
            $cases['fullwidth (NFKC)'] = ["\u{FF21}\u{FF43}\u{FF4D}\u{FF45}", 'Acme', 'acme'];
        }
        return $cases;
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('impostorSpellings')]
    public function testImpostorSpellingVariantsAreStillDemoted(string $impostor, string $canonical, string $q): void
    {
        $this->seedPage(1, $impostor);
        $this->seedPage(2, $canonical);
        FakeScoreReadService::$scoresById = [
            1 => self::score(79.0, false),
            2 => self::score(10.0, true),
        ];

        self::assertSame([2, 1], self::resultPageIds($this->dispatch($q)));
    }

    public function testDemotionAppliesOnlyToSameNormalisedName(): void
    {
        // Demote-only guarantee: a strong unverified page with a
        // DIFFERENT name is not clamped below an unrelated verified
        // page (i.e. there is no global verified-first boost).
        $this->seedPage(5, 'Zenith'); // unverified, prefix match, strong trust
        $this->seedPage(6, 'Acme');   // claim-verified, no text match, weak trust
        FakeScoreReadService::$scoresById = [
            5 => self::score(80.0, false),
            6 => self::score(5.0, true),
        ];

        self::assertSame([5, 6], self::resultPageIds($this->dispatch('ze')));
    }

    // ── PRERANK_TOP_K / LIMIT ──────────────────────────────────────────

    public function testEnrichmentIsCappedAtPrerankTopKAndWinnersAtLimit(): void
    {
        // 30 candidates, all prefix matches whose text score strictly
        // decreases with id (longer title → smaller length bonus), so
        // the pre-rank order is exactly 1..30.
        for ($i = 1; $i <= 30; $i++) {
            $this->seedPage($i, 'acmes' . str_repeat('x', $i));
        }

        $response = $this->dispatch('acmes');

        // 5-char query → widest candidate cap.
        self::assertSame(['acmes', '', 100, ''], SearchRepository::$lastSearchArgs);
        // Only the top PRERANK_TOP_K (24) candidates reach trust
        // enrichment — the whole point of the pre-rank phase.
        self::assertSame(range(1, 24), FakeScoreReadService::$lastRequestedIds);
        // And only LIMIT (12) winners are hydrated into the response.
        self::assertSame(range(1, 12), self::resultPageIds($response));
    }

    // ── Enrichment failure is fail-closed, never text-only ─────────────

    public function testTrustEngineFailureYields503AndPoisonsNoCache(): void
    {
        // Trust engine installed but throwing: a silent text-only ranking
        // would be a trust-manipulation surface, and caching the failure
        // would pin it. With no stale entry and no LKG, the only honest
        // answer is a retryable 503 — and the cache must stay empty.
        $this->seedPage(1, 'Acme');
        FakeScoreReadService::$throw = true;

        $response = $this->dispatch('acme');

        self::assertSame(503, $response->get_status());
        $data = $response->get_data();
        self::assertIsArray($data);
        self::assertSame('bcc_internal', $data['code']);
        self::assertSame([], $this->cacheEntriesWithPrefix('search_'));
    }

    // ── Trending: enrichment failure is fail-closed, same as search ────

    public function testTrendingEnrichFailureYields503AndPoisonsNoCache(): void
    {
        // Regression for the trending path silently proceeding on a
        // throwing trust engine: a score-less/mis-ordered ranking must
        // never be hydrated, returned, or written to the trending cache
        // (it would poison LKG for an hour). With no stale/LKG entry the
        // honest answer is a retryable 503.
        SearchRepository::$fallbackIds = [1, 2, 3];
        $this->seedPage(1, 'Alpha');
        $this->seedPage(2, 'Beta');
        $this->seedPage(3, 'Gamma');
        FakeScoreReadService::$throw = true;

        $response = (new SearchController())->handle_search(
            new \WP_REST_Request(['trending' => '1'])
        );

        self::assertSame(503, $response->get_status());
        $data = $response->get_data();
        self::assertIsArray($data);
        self::assertSame('bcc_internal', $data['code']);
        // No trending entry written — the degraded response returns before
        // cacheTrendingResult, so LKG is never poisoned with bad data.
        self::assertSame([], $this->cacheEntriesWithPrefix('trending_'));
    }

    // ── Page kind, ?kind= (F-589) ───────────────────────────────────────

    /** @return array<string, array{0: string}> */
    public static function notAPageKind(): array
    {
        return [
            // /cards kinds that are not pages
            'member'        => ['member'],
            'community'     => ['community'],
            // the stored page types, which are not the wire vocabulary
            'builder'       => ['builder'],
            'nft'           => ['nft'],
            // PeepSo category slugs (that is what `type` takes)
            'category slug' => ['vaildators'],
            'plural'        => ['validators'],
            'unknown'       => ['dao'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('notAPageKind')]
    public function testAKindThatIsNotAPageKindIsA400BeforeAnyWork(string $kind): void
    {
        $response = $this->dispatch('bitcoin', '', $kind);

        self::assertSame(400, $response->get_status());
        self::assertSame(
            [
                'code'    => 'bcc_invalid_request',
                'message' => 'kind must be validator, project, or creator.',
                'data'    => ['status' => 400],
            ],
            $response->get_data()
        );
        self::assertFalse(SearchRepository::$searchCalled);
        self::assertSame([], $this->cacheEntriesWithPrefix('search_'));
    }

    public function testAnUnknownKindIsA400InTrendingModeToo(): void
    {
        SearchRepository::$fallbackIds = [1];
        $this->seedPage(1, 'Alpha');

        $response = (new SearchController())->handle_search(
            new \WP_REST_Request(['trending' => '1', 'kind' => 'member'])
        );

        self::assertSame(400, $response->get_status());
        self::assertSame([], $this->cacheEntriesWithPrefix('trending_'));
    }

    public function testTheRateLimitStillComesFirst(): void
    {
        Throttle::$allow = false;

        self::assertSame(429, $this->dispatch('bitcoin', '', 'member')->get_status());
    }

    /** @return array<string, array{0: string, 1: string}> */
    public static function kindToPageType(): array
    {
        return [
            'validator' => ['validator', 'validator'],
            'project'   => ['project', 'builder'],
            'creator'   => ['creator', 'nft'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('kindToPageType')]
    public function testEachKindSearchesItsStoredPageType(string $kind, string $pageType): void
    {
        $this->dispatch('acme', '', $kind);

        self::assertSame(['acme', '', 80, $pageType], SearchRepository::$lastSearchArgs);
    }

    public function testNoKindSearchesEveryPageType(): void
    {
        $this->dispatch('acme');

        self::assertSame(['acme', '', 80, ''], SearchRepository::$lastSearchArgs);
    }

    /**
     * ⭐ THE INVARIANT: `kind=X` returns exactly the pages whose `page_url`
     * carries X's card route. Read off the SAME response builder, so the
     * filter and the link can never disagree about a page: an untyped page
     * is a project and links to `/p/`, a typed-but-unmapped one is in no
     * kind (it has no card route).
     */
    public function testAKindReturnsExactlyThePagesThatLinkToItsCardRoute(): void
    {
        $this->seedPage(1, 'zeda', 'validator');
        $this->seedPage(2, 'zedb', 'builder');
        $this->seedPage(3, 'zedc', 'nft');
        $this->seedPage(4, 'zedd', null);
        $this->seedPage(5, 'zede', '');
        $this->seedPage(6, 'zedf', 'dao');
        $this->seedPage(7, 'zedg', 'validator');

        $all = self::urlByPageId($this->dispatch('zed'));
        self::assertCount(7, $all, 'the unfiltered search sees every seeded page');

        $prefixByKind = ['validator' => '/v/', 'project' => '/p/', 'creator' => '/c/'];
        $listed       = [];
        foreach ($prefixByKind as $kind => $prefix) {
            $expected = array_keys(array_filter(
                $all,
                static fn (string $url): bool => str_starts_with($url, $prefix)
            ));
            sort($expected);

            $got = array_keys(self::urlByPageId($this->dispatch('zed', '', $kind)));
            sort($got);

            self::assertSame($expected, $got, "kind={$kind}");
            self::assertNotSame([], $got, "kind={$kind} matched nothing, so this proves nothing");
            $listed = array_merge($listed, $got);
        }

        // Each page in at most one kind; the unmapped one in none.
        sort($listed);
        self::assertSame([1, 2, 3, 4, 5, 7], $listed);
    }

    public function testAKindFilteredAnswerIsCachedApartFromTheUnfilteredOne(): void
    {
        $this->seedPage(1, 'zeda', 'validator');
        $this->seedPage(2, 'zedb', 'builder');
        FakeScoreReadService::$scoresById = [
            1 => self::score(60.0, false),
            2 => self::score(60.0, false),
        ];

        self::assertSame([1, 2], self::resultPageIds($this->dispatch('zed')));

        SearchRepository::$searchCalled = false;
        self::assertSame([1], self::resultPageIds($this->dispatch('zed', '', 'validator')));
        self::assertTrue(SearchRepository::$searchCalled, 'the filtered answer came from the unfiltered cache entry');

        // The unfiltered fingerprint is the one already in production
        // caches (kind is appended only when set), so a deploy does not
        // orphan every warm entry and LKG mirror.
        $lkgKeys = array_keys($this->cacheEntriesWithPrefix('search_lkg_'));
        self::assertCount(2, $lkgKeys);
        $suffixes = array_map(static fn (string $k): string => substr($k, -32), $lkgKeys);
        sort($suffixes);
        $want = [md5('zed||out'), md5('zed||out|kind:validator')];
        sort($want);
        self::assertSame($want, $suffixes);
    }

    public function testAKindComposesWithACategory(): void
    {
        $this->dispatch('acme', 'validators', 'creator');

        self::assertSame(['acme', 'validators', 80, 'nft'], SearchRepository::$lastSearchArgs);
    }
}
