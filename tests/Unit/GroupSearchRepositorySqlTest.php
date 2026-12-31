<?php

declare(strict_types=1);

namespace BCC\Search\Tests\Unit;

use BCC\Search\DTO\GroupDTO;
use BCC\Search\Repositories\GroupSearchRepository;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * Regression tests for the group-search privacy boundary + projection.
 *
 * ## Why this exists
 *
 * /search/groups is a public discovery surface. The 2026-07-06 audit fix
 * (commit eeb233c) added a clause that excludes PeepSo SECRET groups
 * (peepso_group_privacy = 2) from results while keeping CLOSED groups
 * findable by name — the same browse semantics as bcc-core's
 * listBrowsableGroupIds(). Because that exclusion lives in raw SQL, we
 * cover it with a hand-rolled $wpdb double (no MySQL): the fake captures
 * the prepared template + bound args so we can assert the exclusion is
 * actually there. Dropping it would silently turn group search into
 * "show every secret group."
 *
 * ⚠ F-429 CHANGED WHAT "actually there" MEANS. This file used to assert the
 * exclusion by looking for `pm_priv.meta_value IS NULL` and a bound `2`.
 * That form was the defect: it listed a group whenever ANY of its privacy
 * rows was not 2 — so a group carrying both a '0' row and a '2' row was
 * findable — and the LEFT JOIN returned such a group once per row. The
 * exclusion is now bcc-core's PeepSoGroupPrivacy::notSecretSql(), a
 * correlated NOT EXISTS with no join and no bound sentinel, so the old
 * assertions had to be replaced rather than kept alongside: they would now
 * fail on correct code, which is the worst kind of test.
 *
 * These remain SOURCE-SHAPE assertions — a fake $wpdb cannot run SQL. The
 * behaviour they stand for (two-row group hidden, no duplicate rows) is
 * proven against a real SQL engine in the F-429 PR.
 */
#[CoversClass(GroupSearchRepository::class)]
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class GroupSearchRepositorySqlTest extends TestCase
{
    private object $wpdb;
    private mixed $prevWpdb = null;
    private bool $hadWpdb = false;

    protected function setUp(): void
    {
        parent::setUp();
        // F-429: the privacy rule now lives in bcc-core. Loaded from the
        // checkout beside this plugin, exactly as the pages twin does
        // (SearchRepositoryPrivacySqlTest) — which is also why this class
        // runs in separate processes: a required file would otherwise leak
        // into the rest of the unit run.
        //
        // ⚠⚠ THE TRAIT FIRST, and in this order. PeepSoGroupPrivacy gained
        // `use ProbesReads` in bcc-core F-460, so requiring the class on its
        // own fatals with `Trait "BCC\Core\Repositories\ProbesReads" not
        // found`. It is a cross-repo break that surfaces HERE rather than in
        // bcc-core, because bcc-core's own autoloader resolves the trait
        // while this harness requires files by path. The pages twin already
        // does exactly this; the groups twin was left behind.
        \BCC\Search\Tests\Support\CoreSibling::require('src/Repositories/ProbesReads.php');
        \BCC\Search\Tests\Support\CoreSibling::require('src/Repositories/PeepSoGroupPrivacy.php');
        // Topic Halls (F-597): a Hall row's kind is a follow-up read through
        // bcc-core's PostMetaRepository (its trait bundle, in order).
        \BCC\Search\Tests\Support\CoreSibling::requireVerifiedReads();

        $this->hadWpdb  = array_key_exists('wpdb', $GLOBALS);
        $this->prevWpdb = $GLOBALS['wpdb'] ?? null;
        $this->wpdb     = $this->makeFakeWpdb();
        $GLOBALS['wpdb'] = $this->wpdb;
    }

    protected function tearDown(): void
    {
        if ($this->hadWpdb) {
            $GLOBALS['wpdb'] = $this->prevWpdb;
        } else {
            unset($GLOBALS['wpdb']);
        }
        parent::tearDown();
    }

    private function makeFakeWpdb(): object
    {
        require_once dirname(__DIR__) . '/Stubs/wpdb-failed-statement.php';

        return new class {
            use \BccWpdbFailedStatement;

            public string $posts      = 'wp_posts';
            public string $postmeta   = 'wp_postmeta';
            public string $last_error = '';
            public ?string $lastQuery = null;
            /** @var list<mixed> */
            public array $lastArgs = [];
            /** @var list<array<string,mixed>> */
            public array $rows = [];

            /**
             * Topic Halls: the post-meta rows the Hall-kind follow-up read
             * (PostMetaRepository::valuesOrUnknown) gets; the search query
             * gets $rows. Told apart by the search's own title match.
             *
             * @var list<array<string,mixed>>
             */
            public array $metaRows = [];

            /** @var list<string> every follow-up meta query, prepared */
            public array $metaQueries = [];

            /** Topic Halls: make the follow-up read fail, as a driver error does. */
            public bool $metaFails = false;

            /** @var mixed rows of the last query, as OBJECTS like the real wpdb */
            public $last_result = [];

            public function esc_like(string $text): string
            {
                return addcslashes($text, '_%\\');
            }

            public function prepare(string $query, mixed ...$args): string
            {
                // The tests assert on the SEARCH query; a Hall-kind follow-up
                // read is recorded apart so it never masks it.
                if (!str_contains($query, 'post_title')) {
                    $this->metaQueries[] = $query;
                    return $query;
                }
                $this->lastQuery = $query;
                $this->lastArgs  = $args;
                // GroupSearchRepository only feeds the return value straight
                // into get_results(), so returning the template is enough.
                return $query;
            }

            /**
             * @return list<array<string,mixed>>
             */
            public function get_results(string $query, string $output): array
            {
                return str_contains($query, 'post_title') ? $this->rows : $this->metaRows;
            }

            /**
             * The real entry point, which ProbesReads calls explicitly
             * (F-472).
             *
             * ⚠ `last_result` holds OBJECTS, as wpdb does — the assoc
             * shape is produced by `get_object_vars()` on the way out, so a
             * double storing arrays would hand the assoc path
             * arrays-of-arrays and pass for the wrong reason.
             *
             * ⚠ Deliberately does NOT touch `lastQuery`: `prepare()` sets
             * it and the tests assert on that, so recording here as well
             * would only risk masking a path that skipped prepare.
             *
             * @return int|false
             */
            public function query(string $query)
            {
                if ($this->metaFails && !str_contains($query, 'post_title')) {
                    $this->last_error  = 'simulated meta read failure';
                    $this->last_result = [];
                    return false;
                }
                $this->last_error  = '';
                $this->last_result = array_map(
                    static fn (array $row): object => (object) $row,
                    str_contains($query, 'post_title') ? $this->rows : $this->metaRows
                );

                return count($this->last_result);
            }
        };
    }

    public function testQueryExcludesSecretGroupsWithTheSharedRule(): void
    {
        $this->wpdb->rows = [];

        GroupSearchRepository::search('dev', 20);

        $sql = (string) $this->wpdb->lastQuery;

        // The shared NOT EXISTS, correlated on the group id. Each part is
        // load-bearing: without the meta_key the predicate would match any
        // meta row, and without `= 2` it would hide every group that has a
        // privacy row at all.
        self::assertStringContainsString('NOT EXISTS (', $sql);
        self::assertStringContainsString("bcc_group_priv.post_id = p.ID", $sql);
        self::assertStringContainsString("meta_key = 'peepso_group_privacy'", $sql);
        self::assertStringContainsString('= 2', $sql);

        self::assertContains('_bcc_group_kind', $this->wpdb->lastArgs);
        self::assertContains('peepso-group', $this->wpdb->lastArgs);
        self::assertContains('publish', $this->wpdb->lastArgs);
    }

    /**
     * ⭐ The superseded form must not come back — and the join matters on its
     * own, not just the comparison. A future edit that re-added the join and
     * kept `NOT EXISTS` would stop leaking but would still fan out, and
     * `LIMIT` is applied before the hydration loop collapses by ID, so the
     * page would silently come back short.
     */
    public function testTheSupersededPrivacyFormIsGone(): void
    {
        $this->wpdb->rows = [];

        GroupSearchRepository::search('dev', 20);

        $sql = (string) $this->wpdb->lastQuery;

        self::assertStringNotContainsString('pm_priv', $sql, 'the privacy join is back');
        self::assertStringNotContainsString('IS NULL', $sql);
        self::assertStringNotContainsString('<> %d', $sql);
        // The sentinel and the meta key are inside the shared fragment now,
        // so neither is a bound argument. Either reappearing here means the
        // inline copy has been reinstated.
        self::assertNotContains(2, $this->wpdb->lastArgs);
        self::assertNotContains('peepso_group_privacy', $this->wpdb->lastArgs);
    }

    public function testSubstringMatchWithPrefixFirstRankingAndKindJoin(): void
    {
        $this->wpdb->rows = [];

        GroupSearchRepository::search('dev', 20);

        $sql = (string) $this->wpdb->lastQuery;

        // v1.70: substring WHERE + prefix-first ORDER BY (two separate
        // LIKE bindings) — prefix-only matching made "hall" unable to
        // find "Cosmos Hall".
        self::assertStringContainsString('AND p.post_title LIKE %s', $sql);
        self::assertStringContainsString(
            'ORDER BY (p.post_title LIKE %s) DESC, p.post_title ASC',
            $sql,
        );
        self::assertContains('%dev%', $this->wpdb->lastArgs, 'substring pattern must be bound');
        self::assertContains('dev%', $this->wpdb->lastArgs, 'prefix pattern must be bound for ranking');

        // v1.70: kind arrives batched through the third LEFT JOIN — the
        // service must never fall back to per-row get_post_meta.
        self::assertStringContainsString('pm_kind.meta_value AS group_kind_raw', $sql);
    }

    public function testEscLikeNeutralizesWildcardsBeforeWrapping(): void
    {
        $this->wpdb->rows = [];

        GroupSearchRepository::search('50%_x', 20);

        // addcslashes('50%_x', '_%\\') === '50\%\_x' — a literal % or _
        // in the query must match itself, never widen the scan.
        self::assertContains('%50\\%\\_x%', $this->wpdb->lastArgs);
        self::assertContains('50\\%\\_x%', $this->wpdb->lastArgs);
    }

    public function testLimitIsClampedToMax(): void
    {
        $this->wpdb->rows = [];

        GroupSearchRepository::search('dev', 999);

        self::assertContains(50, $this->wpdb->lastArgs, 'limit must clamp to MAX_LIMIT (50)');
    }

    public function testBlankQueryShortCircuitsWithoutHittingDb(): void
    {
        $dtos = GroupSearchRepository::search('   ', 20);

        self::assertSame([], $dtos);
        self::assertNull($this->wpdb->lastQuery, 'blank query must never reach the DB');
    }

    /** @return list<array<string, mixed>> three Halls and one holder group */
    private static function hallRows(): array
    {
        $row = static fn (int $id, string $kind): array => [
            'ID' => $id, 'post_title' => "Group {$id}", 'post_name' => "group-{$id}",
            'post_excerpt' => '', 'avatar_hash' => '', 'group_kind_raw' => $kind,
        ];

        return [$row(11, 'hall'), $row(12, 'hall'), $row(13, 'hall'), $row(14, 'holders')];
    }

    /**
     * Topic Halls (F-597): each Hall row's kind comes from one follow-up read
     * of its chain tag and topic, by bcc-trust's rule: a chain tag naming a
     * chain (a positive id) → chain; else a non-empty topic → topic; else
     * null. A group that is not a Hall gets no kind and no read.
     */
    public function testAHallRowsKindComesFromItsChainTagOrTopic(): void
    {
        $this->wpdb->rows     = self::hallRows();
        $this->wpdb->metaRows = [
            ['post_id' => 11, 'meta_key' => '_bcc_chain_tag', 'meta_value' => '7'],
            ['post_id' => 11, 'meta_key' => '_bcc_hall_topic', 'meta_value' => 'defi'],   // a chain tag wins
            ['post_id' => 12, 'meta_key' => '_bcc_chain_tag', 'meta_value' => '0'],       // names no chain
            ['post_id' => 12, 'meta_key' => '_bcc_hall_topic', 'meta_value' => 'defi'],
            ['post_id' => 13, 'meta_key' => '_bcc_hall_topic', 'meta_value' => ''],        // an empty topic
        ];

        $dtos = GroupSearchRepository::search('group', 20);

        self::assertSame(['chain', 'topic', null, null], array_map(static fn (GroupDTO $d): ?string => $d->hallKind, $dtos));
        self::assertCount(1, $this->wpdb->metaQueries, 'one follow-up read for the page');
        self::assertStringContainsString('post_title LIKE', (string) $this->wpdb->lastQuery, 'the search query is still the one recorded');
    }

    public function testNoHallMeansNoFollowUpRead(): void
    {
        $this->wpdb->rows = [self::hallRows()[3]];

        $dtos = GroupSearchRepository::search('group', 20);

        self::assertNull($dtos[0]->hallKind);
        self::assertSame([], $this->wpdb->metaQueries);
    }

    /** ⭐ An untrusted follow-up read leaves every Hall's kind null (the neutral label), never a guess. */
    public function testAnUntrustedFollowUpReadLeavesEveryHallKindNull(): void
    {
        $this->wpdb->rows      = self::hallRows();
        $this->wpdb->metaRows  = [['post_id' => 11, 'meta_key' => '_bcc_chain_tag', 'meta_value' => '7']];
        $this->wpdb->metaFails = true;

        $dtos = GroupSearchRepository::search('group', 20);

        self::assertCount(4, $dtos, 'the results still come back');
        self::assertSame([null, null, null, null], array_map(static fn (GroupDTO $d): ?string => $d->hallKind, $dtos));
    }

    public function testProjectsRowsIntoDtosWithClampedDescription(): void
    {
        $this->wpdb->rows = [
            [
                'ID'             => 5,
                'post_title'     => 'Alpha Crew',
                'post_name'      => 'alpha-crew',
                'post_excerpt'   => str_repeat('x', 200),
                'avatar_hash'    => 'abc123',
                'group_kind_raw' => 'hall',
            ],
            [
                'ID'             => 6,
                'post_title'     => 'Beta Crew',
                'post_name'      => 'beta-crew',
                'post_excerpt'   => '',
                'avatar_hash'    => '',
                'group_kind_raw' => '',
            ],
            [
                // No group_kind_raw key at all (meta row absent).
                'ID'           => 7,
                'post_title'   => 'Gamma Crew',
                'post_name'    => 'gamma-crew',
                'post_excerpt' => '',
                'avatar_hash'  => '',
            ],
        ];

        $dtos = GroupSearchRepository::search('a', 20);

        self::assertCount(3, $dtos);
        self::assertInstanceOf(GroupDTO::class, $dtos[0]);
        self::assertSame(5, $dtos[0]->id);
        self::assertSame('Alpha Crew', $dtos[0]->name);
        self::assertSame('alpha-crew', $dtos[0]->slug);
        self::assertSame('abc123', $dtos[0]->avatarHash);
        self::assertSame('hall', $dtos[0]->kindRaw);

        // 160-char clamp: 157 kept + ellipsis = 158 chars.
        self::assertNotNull($dtos[0]->description);
        self::assertSame(158, mb_strlen($dtos[0]->description));
        self::assertStringEndsWith('…', $dtos[0]->description);

        // Empty excerpt → null description; empty avatar hash → null;
        // empty or absent kind meta → null kindRaw.
        self::assertNull($dtos[1]->description);
        self::assertNull($dtos[1]->avatarHash);
        self::assertNull($dtos[1]->kindRaw);
        self::assertNull($dtos[2]->kindRaw);
    }

    public function testDuplicateJoinFanoutRowsCollapseToOneDto(): void
    {
        // Postmeta LEFT-JOIN fan-out: a group with two rows of any
        // joined meta key produces N result rows for one ID — the
        // hydration loop must collapse them (first row wins) so
        // duplicate DTOs never become duplicate React keys downstream.
        $this->wpdb->rows = [
            [
                'ID'             => 5,
                'post_title'     => 'Alpha Crew',
                'post_name'      => 'alpha-crew',
                'post_excerpt'   => '',
                'avatar_hash'    => 'hash-a',
                'group_kind_raw' => 'hall',
            ],
            [
                'ID'             => 5,
                'post_title'     => 'Alpha Crew',
                'post_name'      => 'alpha-crew',
                'post_excerpt'   => '',
                'avatar_hash'    => 'hash-b',
                'group_kind_raw' => 'hall',
            ],
            [
                'ID'             => 6,
                'post_title'     => 'Beta Crew',
                'post_name'      => 'beta-crew',
                'post_excerpt'   => '',
                'avatar_hash'    => '',
                'group_kind_raw' => '',
            ],
        ];

        $dtos = GroupSearchRepository::search('a', 20);

        self::assertCount(2, $dtos);
        self::assertSame(5, $dtos[0]->id);
        self::assertSame('hash-a', $dtos[0]->avatarHash, 'first row wins');
        self::assertSame('hall', $dtos[0]->kindRaw);
        self::assertSame(6, $dtos[1]->id);
    }

    public function testThrowsOnRowMissingId(): void
    {
        $this->wpdb->rows = [
            ['post_title' => 'No ID', 'post_name' => 'no-id', 'post_excerpt' => ''],
        ];

        $this->expectException(\LogicException::class);
        GroupSearchRepository::search('n', 20);
    }
}
