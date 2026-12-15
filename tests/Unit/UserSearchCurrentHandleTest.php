<?php

declare(strict_types=1);

namespace BCC\Search\Tests\Unit;

use BCC\Search\Repositories\UserSearchRepository;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * F-302: global search could not find a member by their CURRENT handle, and
 * (review) its PeepSo term pass let an anonymous caller confirm logins and
 * hidden real names.
 *
 * PeepSo's own search matches user_login and first/last name, never the BCC
 * @handle. The login is u_<the handle a member signed up with> and never
 * changes. So the repository no longer hands the query to PeepSo at all:
 * MATCHING is bcc-trust's MemberSearchCandidates (display name or current
 * @handle, never the login), and the candidates go through PeepSoUserSearch
 * as `include` with an EMPTY term, so the privacy filter set still decides
 * who is visible. Without bcc-trust there is no matcher and nothing is
 * returned.
 *
 * Each method runs in its own process; the matcher double
 * (member-search-candidates-stub.php) is loaded only where bcc-trust is
 * modelled as active.
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class UserSearchCurrentHandleTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        require_once __DIR__ . '/../Stubs/peepso-user-search-stub.php';
        // F-472: the verified-read trait and the core meta repository,
        // in dependency order. Loaded BY PATH — bcc-core is not autoloaded
        // here — and the trait must precede anything that uses it.
        \BCC\Search\Tests\Support\CoreSibling::requireVerifiedReads();
        \PeepSoUserSearch::reset();
        $GLOBALS['__bcc_userdata'] = [];
        $GLOBALS['__bcc_usermeta'] = [];
        // Member 7 signed up as alice (login u_alice) and renamed to bob.
        $u = new \WP_User();
        $u->ID = 7;
        $u->user_login = 'u_alice';
        $u->user_nicename = 'u_alice';
        $u->display_name = 'Robert';
        $GLOBALS['__bcc_userdata'][7] = $u;
        $GLOBALS['__bcc_usermeta'][7] = ['bcc_handle' => 'bob'];
    }

    /** bcc-trust active; its matcher answers $ids. */
    private static function matcherReturns(array $ids): void
    {
        require_once __DIR__ . '/../Stubs/member-search-candidates-stub.php';
        $GLOBALS['__bcc_member_candidates'] = $ids;
    }

    public function testARenamedMemberIsFoundByTheirCurrentHandle(): void
    {
        self::matcherReturns([7]);

        $dtos = UserSearchRepository::search('bob', 20, 0);

        self::assertCount(1, $dtos);
        self::assertSame(7, $dtos[0]->id);
        self::assertSame('bob', $dtos[0]->handle);
        self::assertSame('bob', $GLOBALS['__bcc_member_candidates_needle']);
    }

    public function testTheCandidatesGoThroughThePrivacyFilterWithAnEmptyTerm(): void
    {
        self::matcherReturns([7]);

        UserSearchRepository::search('bob', 20, 555);

        self::assertCount(1, \PeepSoUserSearch::$calls, 'one privacy-filtered pass, no term pass');
        $scoped = \PeepSoUserSearch::$calls[0];
        self::assertSame('', $scoped['needle']);
        self::assertSame([7], $scoped['args']['include']);
        self::assertSame(555, $scoped['viewerId'], 'the viewer\'s block filter applies');
    }

    public function testTheRawQueryNeverReachesPeepSo(): void
    {
        // A login probe. The real matcher never matches a login, so it
        // answers nothing — and PeepSo, which WOULD match u_alice, is never
        // asked with that string.
        self::matcherReturns([]);
        \PeepSoUserSearch::$nextResults = [7];

        self::assertSame([], UserSearchRepository::search('u_alice', 20, 0));
        foreach (\PeepSoUserSearch::$calls as $call) {
            self::assertNotSame('u_alice', $call['needle']);
        }
    }

    public function testAHiddenRealNameReturnsNothing(): void
    {
        // Member 8 hides the real name "Margaret". The matcher matches a
        // hidden real name by handle only, so "marg" finds nobody — and
        // PeepSo's first/last-name search is never asked.
        $u = new \WP_User();
        $u->ID = 8;
        $u->user_login = 'u_mags';
        $u->user_nicename = 'u_mags';
        $u->display_name = 'Margaret';
        $GLOBALS['__bcc_userdata'][8] = $u;
        $GLOBALS['__bcc_usermeta'][8] = ['bcc_handle' => 'mags', 'first_name' => 'Margaret', 'bcc_privacy_real_name_hidden' => '1'];
        self::matcherReturns([]);
        \PeepSoUserSearch::$nextResults = [8];

        self::assertSame([], UserSearchRepository::search('marg', 20, 0));
        self::assertSame([], \PeepSoUserSearch::$calls, 'no candidates, so no PeepSo call at all');
    }

    public function testAnOldLoginShapedDisplayNameAndAFirstNameDoNotFindTheRenamedMember(): void
    {
        // alice renamed to bob, but display_name still holds the login
        // u_alice and first_name is Alice. The matcher can surface her
        // through that display_name; what the result SHOWS is "bob", so
        // "alice" must not keep her (not even through the first name).
        $GLOBALS['__bcc_userdata'][7]->display_name = 'u_alice';
        $GLOBALS['__bcc_usermeta'][7] = ['bcc_handle' => 'bob', 'first_name' => 'Alice', 'last_name' => 'Smith'];
        self::matcherReturns([7]);

        self::assertSame([], UserSearchRepository::search('alice', 20, 0));
        self::assertSame([], UserSearchRepository::search('smith', 20, 0));
        self::assertCount(1, UserSearchRepository::search('bob', 20, 0), 'control: the shown handle still matches');
    }

    public function testACandidateThePrivacyFilterHidesIsNotReturned(): void
    {
        \PeepSoUserSearch::$visible = [];   // e.g. hidden from listings
        self::matcherReturns([7]);

        self::assertSame([], UserSearchRepository::search('bob', 20, 0));
    }

    public function testWithoutBccTrustNothingIsReturnedAndPeepSoIsNotAsked(): void
    {
        \PeepSoUserSearch::$nextResults = [7];

        self::assertFalse(class_exists('\\BCC\\Trust\\Core\\Support\\MemberSearchCandidates', false));

        // S-048: nothing is returned because the search could not run, and
        // it says so (thrown, so the route's uncached 503) instead of
        // answering an empty list that reads as "nobody matched".
        try {
            UserSearchRepository::search('bob', 20, 0);
            self::fail('a missing matcher must not answer an empty list');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('not loaded', $e->getMessage());
        }
        self::assertSame([], \PeepSoUserSearch::$calls);
    }

    // ── S-049: the filter uses the matcher's own needle rules ──────────

    public function testALeadingAtSignDoesNotDropTheMemberTheMatcherFound(): void
    {
        self::matcherReturns([7]);

        $dtos = UserSearchRepository::search('@bob', 20, 0);

        self::assertCount(1, $dtos);
        self::assertSame('bob', $dtos[0]->handle);
        self::assertSame('@bob', $GLOBALS['__bcc_member_candidates_needle'], 'the matcher gets the query as typed and strips it itself');
    }

    public function testTheAtSignRuleStillDropsARowThatDoesNotMatch(): void
    {
        self::matcherReturns([7]);

        self::assertSame([], UserSearchRepository::search('@carol', 20, 0), 'the filter is still a privacy backstop');
    }

    public function testAQueryOfOnlyAtSignsAsksNothing(): void
    {
        self::matcherReturns([7]);

        self::assertSame([], UserSearchRepository::search('@', 20, 0));
        self::assertSame([], UserSearchRepository::search('@@', 20, 0));
        self::assertArrayNotHasKey('__bcc_member_candidates_needle', $GLOBALS, 'the matcher was never asked');
        self::assertSame([], \PeepSoUserSearch::$calls);
    }

    private static function accentedMember(): void
    {
        $GLOBALS['__bcc_userdata'][7]->display_name = 'José Ruiz';
        $GLOBALS['__bcc_usermeta'][7] = ['bcc_handle' => 'jr7'];
        self::matcherReturns([7]);
    }

    public function testAnAccentedNameIsFoundByItsPlainSpellingAndTheOtherWayRound(): void
    {
        // A stand-in for WordPress's remove_accents(), which a request always
        // has: the fold uses it first. The intl path has its own test below.
        if (!function_exists('remove_accents')) {
            eval('function remove_accents(string $s): string { return strtr($s, ["é" => "e", "É" => "E", "á" => "a", "ñ" => "n"]); }');
        }
        self::accentedMember();

        self::assertCount(1, UserSearchRepository::search('jose', 20, 0), 'jose finds José');
        self::assertCount(1, UserSearchRepository::search('JOSÉ', 20, 0), 'the accent in the query folds too');
        self::assertCount(1, UserSearchRepository::search('@jose', 20, 0));
        self::assertSame([], UserSearchRepository::search('jorge', 20, 0), 'control: a different name is still dropped');
    }

    public function testTheAccentFoldWorksWithIntlAloneToo(): void
    {
        if (!class_exists('\\Normalizer')) {
            self::markTestSkipped('intl is not loaded in this PHP');
        }
        self::assertFalse(function_exists('remove_accents'));
        self::accentedMember();

        self::assertCount(1, UserSearchRepository::search('jose', 20, 0));
        self::assertSame([], UserSearchRepository::search('jorge', 20, 0));
    }

    public function testWithNeitherFoldAvailableTheOldBehaviourHolds(): void
    {
        if (function_exists('remove_accents') || class_exists('\\Normalizer')) {
            self::markTestSkipped('a fold is available here');
        }
        self::accentedMember();

        // Documented limit: without WordPress's helper or intl, matching is
        // case-insensitive but not accent-insensitive, as before.
        self::assertSame([], UserSearchRepository::search('jose', 20, 0));
        self::assertCount(1, UserSearchRepository::search('JOSÉ', 20, 0));
    }
}
