<?php

declare(strict_types=1);

namespace BCC\Search\Tests\Unit;

use BCC\Search\Repositories\SearchTermsRepository;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * SQL + guard behaviour for the search-analytics store.
 *
 * Pins the load-bearing shapes: the aggregate UPSERT records the
 * NORMALIZED+truncated term (never raw), zero-result restriction adds the
 * MAX(result_count)=0 HAVING, the prune bounds by the retention window +
 * a batch LIMIT, and every write is a no-op when the table isn't installed
 * (so analytics can never break a search). Uses the subprocess env stub —
 * option/dbDelta fakes + a query-recording $wpdb double, no MySQL.
 */
#[CoversClass(SearchTermsRepository::class)]
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class SearchTermsRepositorySqlTest extends TestCase
{
    private object $wpdb;

    protected function setUp(): void
    {
        parent::setUp();
        require_once __DIR__ . '/../Stubs/search-terms-env-stub.php';
        // record() writes through SearchReads, which uses this bcc-core trait.
        \BCC\Search\Tests\Support\CoreSibling::require('src/Repositories/ProbesReads.php');
        $GLOBALS['__bcc_terms_opts']    = ['bcc_search_terms_installed' => 1];
        $GLOBALS['__bcc_terms_dbdelta'] = [];
        $this->wpdb      = new \SearchTermsFakeWpdb();
        $GLOBALS['wpdb'] = $this->wpdb;
    }

    /** @return array{sql: string, args: list<mixed>} */
    private function lastPrepared(): array
    {
        $all = $this->wpdb->prepared;
        self::assertNotEmpty($all, 'expected a prepared query');
        return $all[count($all) - 1];
    }

    public function testRecordUpsertsTheNormalizedTruncatedTerm(): void
    {
        SearchTermsRepository::record('projects', 'cosmos validator', 7);

        $p = $this->lastPrepared();
        self::assertStringContainsString('ON DUPLICATE KEY UPDATE', $p['sql']);
        self::assertStringContainsString('hits = hits + 1', $p['sql']);
        // Term + vertical + count are bound args, not interpolated.
        self::assertContains('cosmos validator', $p['args']);
        self::assertContains('projects', $p['args']);
        self::assertContains(7, $p['args']);
    }

    public function testRecordTruncatesAnOverlongTermToTheColumnWidth(): void
    {
        // Five words, so it is recorded, and longer than the column.
        $long = trim(str_repeat(str_repeat('a', 24) . ' ', 5));
        SearchTermsRepository::record('projects', $long, 0);

        $p = $this->lastPrepared();
        $termArg = $p['args'][0];
        self::assertIsString($termArg);
        self::assertSame(SearchTermsRepository::TERM_MAXLEN, mb_strlen($termArg));
    }

    public function testUsersVerticalIsNeverRecorded(): void
    {
        // F-53: a people-search term is the name of the person searched for.
        SearchTermsRepository::record('users', 'alice smith', 4);
        self::assertSame([], $this->wpdb->prepared, 'users vertical must not write');
    }

    /** @return iterable<string, array{string}> */
    public static function neverRecorded(): iterable
    {
        yield 'Solana address'             => ['7v91N7iZ9mNicL8WfG6cgSCKyRXydQjLh6UYBWwm6y1Q'];
        yield 'Solana address, lower case' => ['7v91n7iz9mnicl8wfg6cgsckyrxydqjlh6uybwwm6y1q'];
        yield 'Cosmos account'             => ['cosmos1qypqxpq9qcrsszg2pvxq6rs0zqg3yyc5lzv7xu'];
        yield 'Cosmos validator'           => ['cosmosvaloper1qypqxpq9qcrsszg2pvxq6rs0zqg3yyc5z5tpwx'];
        yield 'Cronos POS validator'       => ['crocncl1qypqxpq9qcrsszg2pvxq6rs0zqg3yyc5z5tpwx'];
        yield 'THORChain node'             => ['thor1qypqxpq9qcrsszg2pvxq6rs0zqg3yyc5z5tpwx'];
        yield 'Polkadot address'           => ['15oF4uVJwmo4TdGW7VfQxNLavjCXviqxT9S1MgbjMNHr6Sp5'];
        yield 'EVM address'                => ['0x00000000000000000000000000000000deadbeef'];
        yield 'EVM address without 0x'     => ['00000000000000000000000000000000deadbeef'];
        yield 'NEAR account of 64 hex'     => [str_repeat('98793cd91a3f870f', 4)];
        yield 'short address format'       => ['1boatslrhtkngkdxeeobr76b5'];
        yield 'address without a digit'    => [str_repeat('abcdefgh', 4)];
        yield 'address inside a sentence'  => ['who runs cosmos1qypqxpq9qcrsszg2pvxq6rs0zqg3yyc5lzv7xu please'];
        yield 'start of a hex address'     => ['0xdead'];
        yield 'shortened, one character'   => ['0x0000…beef'];
        yield 'shortened with dots'        => ['thor1qyp...5tpw'];
        yield 'shortened Solana address'   => ['7v91…6y1q'];
        yield 'shortened, no digit, 4...4' => ['hxkq...wmyt'];
        yield 'shortened, no digit, 6...4' => ['HxkQbz...WmYt'];
        yield 'shortened, no digit, 8…4'   => ['cosmosva…xwpq'];
        yield 'shortened, no digit, 6…6'   => ['HxkQbz…RvWmYt'];
        yield 'shortened, two dots'        => ['hxkq..wmyt'];
        yield 'shortened, four dots'       => ['7v91....6y1q'];
        yield 'shortened, spaces'          => ['7v91 ... 6y1q'];
        yield 'shortened, thin spaces'     => ["hxkq\u{2009}…\u{2009}wmyt"];
        yield 'shortened, in a sentence'   => ['who is hxkq...wmyt on solana'];
        yield 'shortened, two at the end'  => ['cosmos1qypq…xu'];
        yield 'shortened, middle dots'     => ['hxkq⋯wmyt'];
        yield 'shortened, stars'           => ['hxkq***wmyt'];
        yield 'start of an address'        => ['cosmos1qypqxpq9qcrsszg2p'];
        yield 'eight letters of it'        => ['cosmos1qypqxpq9'];
        yield 'words around three dots'    => ['wait...what'];
        yield 'name .eth'                  => ['somebody.eth'];
        yield 'name .sol, capitals'        => ['Somebody.SOL'];
        yield 'name .osmo'                 => ['somebody.osmo'];
        yield 'name .stars'                => ['somebody.stars'];
        yield 'name .inj'                  => ['somebody.inj'];
        yield 'NEAR test account'          => ['somebody.testnet'];
        yield 'NEAR account .tg'           => ['somebody.tg'];
        yield 'NEAR pool'                  => ['some-pool.poolv1.near'];
        yield 'name inside a sentence'     => ['is somebody.eth here'];
        yield 'email'                      => ['some.body+x@example.org'];
        yield 'email inside a sentence'    => ['write to somebody@example.org now'];
        yield 'email, other letters'       => ['jürgen@bücher.example'];
        yield 'email, being typed'         => ['somebody@gmail'];
        yield 'email, first letters'       => ['somebody@gmail.c'];
        yield 'email, up to the sign'      => ['somebody@'];
        yield 'email, space before'        => ['somebody @example.org'];
        yield 'email, spaces around'       => ['somebody @ example.org'];
        yield 'email, wide sign'           => ['somebody＠example.org'];
        yield 'phone, plus sign'           => ['+1 (202) 555-0143'];
        yield 'phone, nine digits'         => ['+298 20 12 34'];
        yield 'phone, nine, thin spaces'   => ["+298\u{2009}20\u{2009}12\u{2009}34"];
        yield 'phone, eight digits'        => ['+500 12345'];
        yield 'phone, plus, invisible'     => ["+500\u{200B}12345"];
        yield 'phone, slash'               => ['0170/1234567'];
        yield 'phone, no plus sign'        => ['202-555-0143'];
        yield 'phone, one piece'           => ['2025550143'];
        yield 'phone, dots'                => ['01.23.45.67.89'];
        yield 'phone inside a sentence'    => ['call 202 555 0143 today'];
        yield 'phone, thin spaces'         => ["+1\u{2009}202\u{2009}555\u{2009}0143"];
        yield 'phone, thin, no plus sign'  => ["202\u{2009}555\u{2009}0143"];
        yield 'phone, underscores'         => ['202_555_0143'];
        yield 'phone, middle dots'         => ['202·555·0143'];
        yield 'phone, bullets'             => ['202•555•0143'];
        yield 'phone, square brackets'     => ['[202] 555 0143'];
        yield 'phone, invisible sign'      => ["202\u{200B}555\u{200B}0143"];
        yield 'phone with an extension'    => ['202-555-0143x12'];
        yield 'number of 16 digits'        => ['4111 1111 1111 1111'];
        yield 'number of 18 digits'        => ['175928847299117063'];
        yield 'six words'                  => ['how to stake with a validator'];
        yield 'twelve words'               => [implode(' ', array_fill(0, 12, 'word'))];
        yield 'twenty-four words'          => [implode(' ', array_fill(0, 24, 'word'))];
        yield 'six words, line breaks'     => ["one\ntwo\r\nthree\nfour\nfive\nsix"];
        yield 'six words, tabs'            => ["one\ttwo\tthree\tfour\tfive\tsix"];
        yield 'six words, commas'          => ['one,two,three,four,five,six'];
        yield 'six words, numbered'        => ['1. one 2. two 3. three 4. four 5. five 6. six'];
        yield 'six words, numbers close'   => ['1one 2two 3three 4four 5five 6six'];
        yield 'six words, hyphens'         => ['blue-collar-crypto-validators-of-the-world-2026'];
        yield 'six words, other letters'   => ['как выбрать валидатора в сети космос'];
        yield 'text that is not UTF-8'     => ["cosmos \xC3"];
    }

    #[DataProvider('neverRecorded')]
    public function testATextThatIsNotAFewOrdinaryWordsIsNeverRecorded(string $term): void
    {
        SearchTermsRepository::record('projects', $term, 1);
        SearchTermsRepository::record('groups', $term, 0);

        self::assertSame([], $this->wpdb->prepared, 'nothing may be written');
        self::assertSame([], $this->wpdb->queries, 'nothing may be written');
    }

    public function testAnAddressBehindALongTextIsFoundBeforeTheCut(): void
    {
        $term = str_repeat(str_repeat('a', 24) . ' ', 4) . 'cosmos1qypqxpq9qcrsszg2pvxq6rs0zqg3yyc5lzv7xu';
        SearchTermsRepository::record('projects', $term, 0);

        self::assertSame([], $this->wpdb->prepared);
    }

    public function testWordsAreCountedBeforeTheCut(): void
    {
        $five = trim(str_repeat(str_repeat('a', 24) . ' ', 5));
        SearchTermsRepository::record('projects', $five . ' word', 0);

        self::assertSame([], $this->wpdb->prepared);
    }

    /** @return iterable<string, array{string}> */
    public static function ordinaryTexts(): iterable
    {
        yield 'one word'            => ['cosmos'];
        yield 'two words'           => ['cosmos validator'];
        yield 'long word'           => ['internationalization'];
        yield 'very long name'      => ['proofofstakevalidatorsunited'];
        yield 'long name, a digit'  => ['validators4everybody'];
        yield 'five words'          => ['how to stake with cosmos'];
        yield 'five, numbered'      => ['1. one 2. two 3. three 4. four 5. five'];
        yield 'five, apostrophes'   => ["what's cosmos' best validator\u{2019}s name"];
        yield 'five, and a year'    => ['best cosmos validators of the 2026'];
        yield 'words with hyphens'  => ['blue-collar-crypto-validators-2026'];
        yield 'handle'              => ['@somebody'];
        yield 'handle, a sentence'  => ['ask @somebody'];
        yield 'two handles'         => ['thanks @somebody @another'];
        yield 'web address'         => ['somebody.com'];
        yield 'name with a dot'     => ['p2p.org'];
        yield 'word near'           => ['near'];
        yield 'near in a sentence'  => ['validators near me'];
        yield 'ends like a name'    => ['solana.solutions'];
        yield 'dots at the end'     => ['what is staking...'];
        yield 'dots, short word'    => ['we...what'];
        yield 'dots, one letter'    => ['what...a'];
        yield 'date'                => ['2026-12-30'];
        yield 'two years'           => ['2026 2027'];
        yield 'plus, seven digits'  => ['+100 2026'];
        yield 'date and a year'     => ['2026-12-30, 2025'];
        yield 'small number'        => ['0x'];
        yield 'version'             => ['v1.18.22'];
        yield 'nft number'          => ['bad kids #9999'];
        yield 'other letters'       => ['валидатор'];
        yield 'number ends a name'  => ['node1234567890'];
        yield 'one size by another' => ['100x1000'];
    }

    #[DataProvider('ordinaryTexts')]
    public function testAnOrdinaryTextIsRecordedAsItIs(string $term): void
    {
        SearchTermsRepository::record('projects', $term, 3);

        self::assertSame($term, $this->lastPrepared()['args'][0]);
    }

    public function testAFailedWriteIsReportedWithoutTheTermAndBreaksNothing(): void
    {
        require_once dirname(__DIR__) . '/Stubs/recording-logger-stub.php';
        $this->wpdb->failsOn   = 'INSERT';
        $this->wpdb->failsWith = "Data too long for column 'zebrafinch'";
        $logFile = (string) tempnam(sys_get_temp_dir(), 'bcc-terms-log');
        $prevLog = (string) ini_get('error_log');
        ini_set('error_log', $logFile);

        try {
            SearchTermsRepository::record('projects', 'zebrafinch', 3);
        } finally {
            ini_set('error_log', $prevLog);
        }
        $wordPress = (string) file_get_contents($logFile);
        @unlink($logFile);

        self::assertCount(1, $this->wpdb->queries, 'the write was tried');
        self::assertSame('', $wordPress, 'WordPress wrote the statement');
        self::assertSame([[
            'warning',
            '[bcc-search] search-terms record failed',
            ['error' => 'the sample was not written: Data too long for column ...'],
        ]], \BCC\Core\Log\Logger::$lines);
        self::assertFalse($this->wpdb->suppress_errors);
    }

    public function testRecordSkipsEmptyTerm(): void
    {
        SearchTermsRepository::record('trending', '   ', 3);
        self::assertSame([], $this->wpdb->prepared, 'empty term must not write');
    }

    public function testRecordIsNoOpWhenTableNotInstalled(): void
    {
        $GLOBALS['__bcc_terms_opts'] = []; // installed flag absent
        SearchTermsRepository::record('projects', 'cosmos', 5);
        self::assertSame([], $this->wpdb->prepared, 'must not write before install');
    }

    public function testTopTermsZeroOnlyRestrictsToNoResultTerms(): void
    {
        SearchTermsRepository::topTerms(30, 25, true);

        $p = $this->lastPrepared();
        self::assertStringContainsString('HAVING MAX(result_count) = 0', $p['sql']);
        self::assertStringContainsString('GROUP BY norm_term, vertical', $p['sql']);
    }

    public function testTopTermsWithoutZeroOnlyOmitsTheHaving(): void
    {
        SearchTermsRepository::topTerms(30, 25, false);

        $p = $this->lastPrepared();
        self::assertStringNotContainsString('HAVING', $p['sql']);
        self::assertStringContainsString('ORDER BY SUM(hits) DESC', $p['sql']);
    }

    public function testRisingTermsComparesRecentVsPriorWindowAndFiltersNoise(): void
    {
        SearchTermsRepository::risingTerms(25);

        $p = $this->lastPrepared();
        // Two windowed sums (recent vs prior) drive the delta.
        self::assertStringContainsString('CASE WHEN day >= %s THEN hits', $p['sql']);
        self::assertStringContainsString('AND day < %s THEN hits', $p['sql']);
        // Only genuine risers: a recent-hits floor AND recent > prior.
        self::assertStringContainsString('HAVING recent >= %d AND recent > prior', $p['sql']);
        // Ranked by the week-over-week increase.
        self::assertStringContainsString('ORDER BY (recent - prior) DESC', $p['sql']);
    }

    public function testRisingTermsIsNoOpWhenTableNotInstalled(): void
    {
        $GLOBALS['__bcc_terms_opts'] = [];
        self::assertSame([], SearchTermsRepository::risingTerms(25));
        self::assertSame([], $this->wpdb->prepared);
    }

    public function testPruneBoundsByRetentionWindowAndBatchLimit(): void
    {
        SearchTermsRepository::prune();

        $p = $this->lastPrepared();
        self::assertStringContainsString('DELETE FROM', $p['sql']);
        self::assertStringContainsString('WHERE day < %s', $p['sql']);
        self::assertStringContainsString('LIMIT %d', $p['sql']);
        // The batch size is a bound arg (bounded delete, no table lock).
        self::assertContains(1000, $p['args']);
    }

    public function testPrunePurgesPreviouslyRecordedPeopleSearches(): void
    {
        // F-53: 'users' rows recorded before the vertical was switched off are
        // removed on the next run, not left to age out over 30 days.
        SearchTermsRepository::prune();

        self::assertContains(
            "DELETE FROM wp_bcc_search_terms WHERE vertical = 'users' LIMIT 10000",
            $this->wpdb->queries
        );
    }

    public function testPanelReadsExcludeThePeopleSearchVertical(): void
    {
        SearchTermsRepository::topTerms(30, 25, false);
        self::assertStringContainsString("AND vertical <> 'users'", $this->lastPrepared()['sql']);

        SearchTermsRepository::risingTerms(25);
        self::assertStringContainsString("AND vertical <> 'users'", $this->lastPrepared()['sql']);
    }
}
