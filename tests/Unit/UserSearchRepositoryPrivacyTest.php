<?php

declare(strict_types=1);

namespace BCC\Search\Tests\Unit;

use BCC\Search\Repositories\UserSearchRepository;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * A5 privacy regression — the anonymous GET /search/users repository.
 *
 * The endpoint is unauthenticated. Before this fix the repository ran a raw
 * `wp_users` LIKE filtered only by `user_status = 0`, which bypassed the
 * PeepSo/BCC privacy filter set (hidden / discovery-opted-out, banned /
 * suspended, and blocked-viewer users were all enumerable). These tests pin
 * that the repository now:
 *   1. fails CLOSED (empty) when PeepSo is not loaded — never a privacy-blind
 *      wp_users scan; and
 *   2. routes through PeepSoUserSearch, forwarding the viewer id so the
 *      viewer-scoped block filter applies (null for anonymous).
 *
 * Each method runs in its own subprocess. The "fail closed" method does NOT
 * load the PeepSoUserSearch stub, so class_exists() is genuinely false there.
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class UserSearchRepositoryPrivacyTest extends TestCase
{
    public function testFailsClosedWhenPeepSoUnavailable(): void
    {
        // No PeepSoUserSearch stub loaded in this process.
        self::assertFalse(class_exists('PeepSoUserSearch'));

        // S-048: "could not search", not "nobody matched". An empty list here
        // was cached by the controller for 45 s; the throw is its 503.
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('PeepSoUserSearch is not loaded');
        UserSearchRepository::search('alice', 20, 0);
    }

    public function testRoutesThroughPeepSoUserSearchAndForwardsViewerId(): void
    {
        require_once __DIR__ . '/../Stubs/peepso-user-search-stub.php';
        // F-472: the verified-read trait and the core meta repository,
        // in dependency order. Loaded BY PATH — bcc-core is not autoloaded
        // here — and the trait must precede anything that uses it.
        \BCC\Search\Tests\Support\CoreSibling::requireVerifiedReads();
        require_once __DIR__ . '/../Stubs/member-search-candidates-stub.php';
        \PeepSoUserSearch::reset();
        \PeepSoUserSearch::$nextResults = [7, 9];

        $u7 = new \WP_User();
        $u7->ID = 7;
        $u7->user_login = 'secret_login7';
        $u7->user_nicename = 'alice';
        $u7->display_name = 'Alice';

        $u9 = new \WP_User();
        $u9->ID = 9;
        $u9->user_login = 'secret_login9';
        $u9->user_nicename = 'bob';
        $u9->display_name = 'Barb';

        $GLOBALS['__bcc_userdata'] = [7 => $u7, 9 => $u9];
        // F-54: only accounts with a public handle are returned.
        $GLOBALS['__bcc_usermeta'] = [7 => ['bcc_handle' => 'alice'], 9 => ['bcc_handle' => 'barb']];

        $dtos = UserSearchRepository::search('a', 20, 555);

        // Viewer id forwarded so PeepSoUserSearch applies the block filter.
        self::assertNotNull(\PeepSoUserSearch::$lastCtor);
        self::assertSame(555, \PeepSoUserSearch::$lastCtor['viewerId']);
        // F-302: matching is bcc-trust's; PeepSo gets the candidates as
        // `include` and an EMPTY term, never the raw query.
        self::assertSame('', \PeepSoUserSearch::$lastCtor['needle']);
        self::assertSame([7, 9], \PeepSoUserSearch::$lastCtor['args']['include']);
        self::assertSame('a', $GLOBALS['__bcc_member_candidates_needle']);

        // Results projected in the privacy-filtered search order.
        self::assertCount(2, $dtos);
        self::assertSame(7, $dtos[0]->id);
        self::assertSame('alice', $dtos[0]->userNicename);
        self::assertSame('secret_login7', $dtos[0]->userLogin);
        self::assertSame(9, $dtos[1]->id);
        self::assertSame('bob', $dtos[1]->userNicename);
    }

    /**
     * @param array<string, string> $meta
     */
    private static function user(int $id, string $login, string $display, array $meta): void
    {
        $u = new \WP_User();
        $u->ID = $id;
        $u->user_login = $login;
        $u->user_nicename = strtolower($login);
        $u->display_name = $display;
        $GLOBALS['__bcc_userdata'][$id] = $u;
        $GLOBALS['__bcc_usermeta'][$id] = $meta;
    }

    public function testLoginOnlyMatchIsDroppedSoTheEndpointIsNoLoginOracle(): void
    {
        // F-54: PeepSo matched 'adm' on user_login; the visible fields of
        // this user ("Carol" / carol) do not contain it, so the row must drop.
        require_once __DIR__ . '/../Stubs/peepso-user-search-stub.php';
        // F-472: the verified-read trait and the core meta repository,
        // in dependency order. Loaded BY PATH — bcc-core is not autoloaded
        // here — and the trait must precede anything that uses it.
        \BCC\Search\Tests\Support\CoreSibling::requireVerifiedReads();
        require_once __DIR__ . '/../Stubs/member-search-candidates-stub.php';
        \PeepSoUserSearch::reset();
        \PeepSoUserSearch::$nextResults = [21];
        $GLOBALS['__bcc_userdata'] = [];
        self::user(21, 'admin_real', 'Carol', ['bcc_handle' => 'carol']);

        self::assertSame([], UserSearchRepository::search('adm', 20, 0));
    }

    public function testHandlelessAccountIsNotReturned(): void
    {
        // F-54: without a handle the only public identifier would be the
        // login-derived nicename.
        require_once __DIR__ . '/../Stubs/peepso-user-search-stub.php';
        // F-472: the verified-read trait and the core meta repository,
        // in dependency order. Loaded BY PATH — bcc-core is not autoloaded
        // here — and the trait must precede anything that uses it.
        \BCC\Search\Tests\Support\CoreSibling::requireVerifiedReads();
        require_once __DIR__ . '/../Stubs/member-search-candidates-stub.php';
        \PeepSoUserSearch::reset();
        \PeepSoUserSearch::$nextResults = [22];
        $GLOBALS['__bcc_userdata'] = [];
        self::user(22, 'legacy_dana', 'Dana', []);

        self::assertSame([], UserSearchRepository::search('dana', 20, 0));
    }

    public function testLoginShapedDisplayNameIsReplacedByTheHandle(): void
    {
        // F-54: a wp-admin-created account defaults display_name to the login.
        require_once __DIR__ . '/../Stubs/peepso-user-search-stub.php';
        // F-472: the verified-read trait and the core meta repository,
        // in dependency order. Loaded BY PATH — bcc-core is not autoloaded
        // here — and the trait must precede anything that uses it.
        \BCC\Search\Tests\Support\CoreSibling::requireVerifiedReads();
        require_once __DIR__ . '/../Stubs/member-search-candidates-stub.php';
        \PeepSoUserSearch::reset();
        \PeepSoUserSearch::$nextResults = [23];
        $GLOBALS['__bcc_userdata'] = [];
        self::user(23, 'eve_login', 'eve_login', ['bcc_handle' => 'eve']);

        $dtos = UserSearchRepository::search('eve', 20, 0);

        self::assertCount(1, $dtos);
        self::assertSame('eve', $dtos[0]->displayName);
    }

    public function testLoginOnlyHitsDoNotCrowdOutPublicMatches(): void
    {
        // F-54 follow-up: the first `limit` SQL hits are login-only matches
        // (dropped); the public matches behind them must still come back,
        // trimmed to the requested limit.
        require_once __DIR__ . '/../Stubs/peepso-user-search-stub.php';
        // F-472: the verified-read trait and the core meta repository,
        // in dependency order. Loaded BY PATH — bcc-core is not autoloaded
        // here — and the trait must precede anything that uses it.
        \BCC\Search\Tests\Support\CoreSibling::requireVerifiedReads();
        require_once __DIR__ . '/../Stubs/member-search-candidates-stub.php';
        \PeepSoUserSearch::reset();
        $GLOBALS['__bcc_userdata'] = [];
        $ids = [];
        for ($i = 1; $i <= 2; $i++) {                 // login-only: "adm" not public
            self::user($i, 'admin' . $i, 'Zed' . $i, ['bcc_handle' => 'zed' . $i]);
            $ids[] = $i;
        }
        for ($i = 11; $i <= 14; $i++) {               // public: display name has "adm"
            self::user($i, 'u' . $i, 'Adm User ' . $i, ['bcc_handle' => 'h' . $i]);
            $ids[] = $i;
        }
        \PeepSoUserSearch::$nextResults = $ids;

        $dtos = UserSearchRepository::search('adm', 2, 0);

        self::assertSame(6, \PeepSoUserSearch::$lastCtor['args']['number'] ?? null, 'must over-fetch 3x the limit');
        self::assertSame([11, 12], array_map(static fn ($d) => $d->id, $dtos));
    }

    public function testAnonymousViewerPassesNullToWrapper(): void
    {
        require_once __DIR__ . '/../Stubs/peepso-user-search-stub.php';
        // F-472: the verified-read trait and the core meta repository,
        // in dependency order. Loaded BY PATH — bcc-core is not autoloaded
        // here — and the trait must precede anything that uses it.
        \BCC\Search\Tests\Support\CoreSibling::requireVerifiedReads();
        require_once __DIR__ . '/../Stubs/member-search-candidates-stub.php';
        \PeepSoUserSearch::reset();
        // One candidate, so the privacy-filtered pass runs (with none,
        // PeepSo is never called — F-302).
        \PeepSoUserSearch::$nextResults = [1];

        UserSearchRepository::search('a', 20, 0);

        self::assertNotNull(\PeepSoUserSearch::$lastCtor);
        self::assertNull(\PeepSoUserSearch::$lastCtor['viewerId']);
    }
    // ── F-28: "Hide my real name" ───────────────────────────────────────

    public function testAHiddenRealNameIsNotSearchableAndShowsAsHandle(): void
    {
        require_once __DIR__ . '/../Stubs/peepso-user-search-stub.php';
        // F-472: the verified-read trait and the core meta repository,
        // in dependency order. Loaded BY PATH — bcc-core is not autoloaded
        // here — and the trait must precede anything that uses it.
        \BCC\Search\Tests\Support\CoreSibling::requireVerifiedReads();
        require_once __DIR__ . '/../Stubs/member-search-candidates-stub.php';
        \PeepSoUserSearch::reset();
        \PeepSoUserSearch::$nextResults = [7];
        self::user(7, 'secret_login7', 'Alice Smith', ['bcc_handle' => 'quietfox', 'bcc_privacy_real_name_hidden' => '1', 'first_name' => 'Alice', 'last_name' => 'Smith']);

        // A search by the real name must not find the member (it would
        // link the name to @quietfox).
        self::assertSame([], UserSearchRepository::search('alice', 20, 555));

        // Found by handle, shown as @handle.
        \PeepSoUserSearch::$nextResults = [7];
        $dtos = UserSearchRepository::search('quiet', 20, 555);
        self::assertCount(1, $dtos);
        self::assertSame('@quietfox', $dtos[0]->displayName);
    }

    public function testTheMemberStillFindsAndSeesTheirOwnName(): void
    {
        require_once __DIR__ . '/../Stubs/peepso-user-search-stub.php';
        // F-472: the verified-read trait and the core meta repository,
        // in dependency order. Loaded BY PATH — bcc-core is not autoloaded
        // here — and the trait must precede anything that uses it.
        \BCC\Search\Tests\Support\CoreSibling::requireVerifiedReads();
        require_once __DIR__ . '/../Stubs/member-search-candidates-stub.php';
        \PeepSoUserSearch::reset();
        \PeepSoUserSearch::$nextResults = [7];
        self::user(7, 'secret_login7', 'Alice Smith', ['bcc_handle' => 'quietfox', 'bcc_privacy_real_name_hidden' => '1']);

        $dtos = UserSearchRepository::search('alice', 20, 7);
        self::assertCount(1, $dtos);
        self::assertSame('Alice Smith', $dtos[0]->displayName);
    }

    public function testAFalseFlagLeavesTheNameSearchable(): void
    {
        require_once __DIR__ . '/../Stubs/peepso-user-search-stub.php';
        // F-472: the verified-read trait and the core meta repository,
        // in dependency order. Loaded BY PATH — bcc-core is not autoloaded
        // here — and the trait must precede anything that uses it.
        \BCC\Search\Tests\Support\CoreSibling::requireVerifiedReads();
        require_once __DIR__ . '/../Stubs/member-search-candidates-stub.php';
        \PeepSoUserSearch::reset();
        \PeepSoUserSearch::$nextResults = [8];
        self::user(8, 'secret_login8', 'Bob Jones', ['bcc_handle' => 'bobj', 'bcc_privacy_real_name_hidden' => '0']);

        $dtos = UserSearchRepository::search('jones', 20, 555);
        self::assertCount(1, $dtos);
        self::assertSame('Bob Jones', $dtos[0]->displayName);
    }
}
