<?php

declare(strict_types=1);

namespace BCC\Search\Tests\Unit;

use BCC\Search\Repositories\GroupSearchRepository;
use BCC\Search\Repositories\SearchRepository;
use BCC\Search\Repositories\UserSearchRepository;
use BCC\Search\Support\SearchReads;
use BCC\Search\Tests\Support\CoreSibling;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * A failed statement is reported by our own line, and what somebody typed is
 * in no line: not in WordPress's (it is off for that statement) and not in
 * the database's sentence (cut at its first quotation mark).
 *
 * The $wpdb double fails the way the real one does, see
 * tests/Stubs/wpdb-failed-statement.php; the first test proves that it writes
 * the statement when nobody switches that off.
 */
#[CoversClass(SearchReads::class)]
#[CoversClass(SearchRepository::class)]
#[CoversClass(GroupSearchRepository::class)]
#[CoversClass(UserSearchRepository::class)]
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class FailedReadKeepsTypedWordsOutTest extends TestCase
{
    private const TYPED = 'zebrafinch';

    private \BccSecretPageSearchFakeWpdb $wpdb;

    private string $logFile = '';
    private string $prevLog = '';

    protected function setUp(): void
    {
        parent::setUp();
        require_once dirname(__DIR__) . '/Stubs/secret-page-search-stubs.php';
        CoreSibling::require('src/Repositories/ProbesReads.php');
        CoreSibling::require('src/Repositories/PeepSoPagePrivacy.php');
        CoreSibling::require('src/Repositories/PeepSoGroupPrivacy.php');

        $this->wpdb      = new \BccSecretPageSearchFakeWpdb();
        $GLOBALS['wpdb'] = $this->wpdb;

        $this->logFile = (string) tempnam(sys_get_temp_dir(), 'bcc-read-log');
        $this->prevLog = (string) ini_get('error_log');
        ini_set('error_log', $this->logFile);
    }

    protected function tearDown(): void
    {
        ini_set('error_log', $this->prevLog);
        @unlink($this->logFile);
        parent::tearDown();
    }

    private function logged(): string
    {
        return (string) file_get_contents($this->logFile);
    }

    /** Neither the word nor any part of a statement. */
    private static function assertSaysNothingTyped(string $text): void
    {
        self::assertStringNotContainsStringIgnoringCase(self::TYPED, $text);
        self::assertStringNotContainsString('SELECT', $text);
        self::assertStringNotContainsString('WordPress database error', $text);
    }

    public function testTheDoubleWritesTheStatementWhenNobodySwitchesItOff(): void
    {
        $this->wpdb->failsOn = 'SELECT';

        self::assertFalse($this->wpdb->query("SELECT '" . self::TYPED . "'"));

        self::assertStringContainsString('WordPress database error', $this->logged());
        self::assertStringContainsString(self::TYPED, $this->logged());
    }

    /** @return iterable<string, array{string, string}> what is read, and what the exception starts with */
    public static function reads(): iterable
    {
        yield 'pages by title'        => ['title', 'searchCandidates title-prefix query failed'];
        yield 'communities'           => ['groups', 'GroupSearchRepository::search query failed'];
        yield 'pages by id'           => ['hydrate', 'hydratePages page query failed'];
        yield 'newest pages'          => ['fallback', 'getFallbackPageIds query failed'];
        yield 'page categories'       => ['categories', 'getCategories query failed'];
        yield 'names of members'      => ['members', 'UserSearchRepository::publicIdentities users'];
        yield 'PeepSo category table' => ['table', 'peepsoCategoryTable discovery query failed'];
    }

    #[DataProvider('reads')]
    public function testAFailedReadIsRaisedWithoutTheStatement(string $read, string $starts): void
    {
        $this->wpdb->failsOn = $read === 'table' ? 'SHOW TABLES' : 'SELECT';

        try {
            match ($read) {
                'title', 'table' => SearchRepository::searchCandidates(self::TYPED, '', 10),
                'groups'         => GroupSearchRepository::search(self::TYPED, 10),
                'hydrate'        => SearchRepository::hydratePages([7]),
                'fallback'       => SearchRepository::getFallbackPageIds(10),
                'categories'     => SearchRepository::getCategories(),
                'members'        => (new \ReflectionMethod(UserSearchRepository::class, 'publicIdentities'))->invoke(null, [7]),
            };
            self::fail('a failed read must be raised');
        } catch (\RuntimeException $e) {
            // The controllers write this message to our own log.
            self::assertStringStartsWith($starts, $e->getMessage());
            self::assertStringContainsString('You have an error in your SQL syntax', $e->getMessage());
            self::assertSaysNothingTyped($e->getMessage());
        }

        self::assertSame('', $this->logged(), 'WordPress wrote the statement');
        self::assertSaysNothingTyped($this->wpdb->last_error);
        self::assertFalse($this->wpdb->suppress_errors, 'the setting must be restored');
    }

    public function testAFailedFullTextReadIsLoggedWithoutTheStatementAndFallsBack(): void
    {
        $GLOBALS['__bcc_options']['bcc_ft_index_v2_installed'] = 1;
        $this->wpdb->failsOn = 'MATCH(';

        self::assertSame([], SearchRepository::searchCandidates(self::TYPED, '', 10));

        self::assertStringContainsString('FULLTEXT read could not be trusted', $this->logged());
        self::assertStringContainsString('You have an error in your SQL syntax', $this->logged());
        self::assertSaysNothingTyped($this->logged());
        self::assertStringNotContainsString('MATCH(', (string) end($this->wpdb->sent), 'the title search did not run');
        self::assertFalse($this->wpdb->suppress_errors);
    }

    /** @return iterable<string, array{string, string}> the database's sentence, and what is kept of it */
    public static function sentences(): iterable
    {
        yield 'lost connection' => ['MySQL server has gone away', 'MySQL server has gone away'];
        yield 'time limit'      => [
            'Query execution was interrupted (max_statement_time exceeded)',
            'Query execution was interrupted (max_statement_time exceeded)',
        ];
        yield 'quoted'          => ["Unknown column 'zebrafinch' in 'WHERE'", 'Unknown column ...'];
        yield 'double quotes'   => ['syntax error near "zebrafinch"', 'syntax error near ...'];
        yield 'backquotes'      => ['No such index `zebrafinch`', 'No such index ...'];
        yield 'apostrophe in it' => ["near 'zebrafinch's nest' at line 1", 'near ...'];
        yield "Can't, whole"    => [
            "Can't find FULLTEXT index matching the column list",
            "Can't find FULLTEXT index matching the column list",
        ];
        yield "Can't, quoted"   => ["Can't find 'zebrafinch's nest'", "Can't find ..."];
        yield "n't in the quote" => ["Table 'didn't zebrafinch' doesn't exist", 'Table ...'];
        yield 'a quoted t'      => ["Unknown column 't' in 'zebrafinch'", 'Unknown column ...'];
        yield 'quote after an n' => ["Unknown column'zebrafinch'", 'Unknown column...'];
        yield 'and a t'         => ["Unknown column'tzebrafinch'", 'Unknown column...'];
        yield 'starts quoted'   => ["'zebrafinch' is not allowed", '...'];
    }

    #[DataProvider('sentences')]
    public function testTheDatabasesSentenceIsKeptUpToItsFirstQuotationMark(string $sentence, string $kept): void
    {
        $this->wpdb->failsOn   = 'SELECT';
        $this->wpdb->failsWith = $sentence;

        self::assertNull(SearchReads::rowsOrNull('SELECT 1'));
        self::assertSame($kept, $this->wpdb->last_error);

        try {
            SearchReads::rowsOrThrow('SELECT 1', 'test read');
            self::fail('a failed read must be raised');
        } catch (\RuntimeException $e) {
            self::assertSame("test read: the read could not be trusted ({$kept})", $e->getMessage());
        }
    }

    public function testTheSettingIsPutBackToWhatItWas(): void
    {
        $this->wpdb->suppress_errors = true;
        SearchReads::rowsOrNull('SELECT 1');
        self::assertTrue($this->wpdb->suppress_errors, 'somebody else had switched it off');

        $this->wpdb->suppress_errors = false;
        SearchReads::rowsOrNull('SELECT 1');
        self::assertFalse($this->wpdb->suppress_errors);

        $this->wpdb->failsOn = 'SELECT';
        $this->wpdb->throws  = new \LogicException('a filter threw');
        try {
            SearchReads::rowsOrNull('SELECT 1');
            self::fail('the exception must come through');
        } catch (\LogicException) {
            self::assertFalse($this->wpdb->suppress_errors, 'an exception left it off');
        }
    }

    public function testAnErrorFromAnEarlierStatementIsNotReportedAsThisOnes(): void
    {
        $this->wpdb->last_error = 'an older failure';

        self::assertSame('bail', SearchReads::quietly(static fn (): string => 'bail'));

        self::assertSame('', $this->wpdb->last_error);
    }
}
