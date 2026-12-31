<?php

namespace BCC\Search\Repositories;

use BCC\Search\Support\SearchReads;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Search-terms analytics store — aggregate, privacy-conscious.
 *
 * Records ONE row per (normalized term, vertical, UTC day) with a running
 * hit count and the last-observed result count. There is deliberately NO
 * per-event row, NO user id, NO IP, NO timestamp-per-search: a search term
 * is never linked to who searched it. This is what makes "top searches"
 * and "zero-result terms" reports readable without turning the query log
 * into PII (the codebase keeps query text out of logs for exactly that
 * reason; this store is the aggregate exception, not a log). Only
 * short, ordinary words are stored: {@see self::NEVER_RECORDED}.
 *
 * The term is already `mb_strtolower(trim(...))`-normalized by the caller
 * (the same normalization the cache fingerprints use); junk / low-entropy
 * queries never reach the record sites (QueryQualityGate short-circuits
 * upstream), so the table only ever holds real, searchable terms.
 *
 * Recording happens on the REBUILD path only (never a cache hit), so this
 * is a *sampled* popularity signal — roughly one sample per (term, vertical)
 * per cache-TTL window under load — which is the right trade-off for keeping
 * the hot path free (same reasoning as the LKG/breaker machinery).
 *
 * @package BCC\Search\Repositories
 */
final class SearchTermsRepository
{
    private const TABLE_SUFFIX     = 'bcc_search_terms';
    private const INSTALLED_OPTION = 'bcc_search_terms_installed';
    private const INSTALL_LOCK     = 'bcc_search_terms_install';

    /** F-50: after a failed install, wait an hour before the next attempt. */
    public const INSTALL_BACKOFF_TRANSIENT = 'bcc_search_terms_install_backoff';

    /** Terms are truncated to this width (matches the column). */
    public const TERM_MAXLEN = 100;

    /**
     * Rows older than this many days are pruned (F-53: was 120). Raw search
     * text is kept only as long as the Developer panel needs it: its widest
     * table is 30 days, and "Rising" needs 2 x RISING_WINDOW_DAYS (14).
     */
    public const RETENTION_DAYS = 30;

    /**
     * F-53: verticals that are NEVER recorded. A users-vertical term is the
     * name of the PERSON being searched for: third-party personal data with
     * no content-gap value, so it is refused here at the store, not just
     * at the one caller.
     */
    private const UNRECORDED_VERTICALS = ['users'];

    /**
     * Texts that are never recorded, whoever searched. The statistics keep
     * short, ordinary words: no wallet or validator address, no wallet name,
     * no email address, no full phone number and no long text. A text is
     * refused when it CONTAINS one. {@see self::isNeverRecorded()} is the
     * only reader.
     *
     * When unsure, a text is refused: one missing term costs a statistic.
     *
     * @var list<string>
     */
    private const NEVER_RECORDED = [
        // Six words or more, whatever stands between them. A number on its
        // own is not a word.
        '/(?:\p{L}[\p{L}\p{M}\p{N}\'\x{2019}]*+[^\p{L}]++){5}\p{L}/u',
        // An address: 32 letters and digits in one piece, or 25 with a digit
        // among them (the short formats). No chain list to keep up to date.
        '/[a-z0-9]{32}/i',
        '/(?=[a-z]*[0-9])[a-z0-9]{25}/i',
        // The start of an address: a chain's prefix, a 1 and eight of the
        // characters such addresses use; or 0x and four.
        '/[a-z]{2}1(?=[0-9]*[a-z])[02-9ac-hj-np-z]{8}/i',
        '/(?<![a-z0-9])0x[0-9a-f]{4}/i',
        // An address shortened in the middle points at the wallet as well as
        // a whole one. The ends that show often have no digit.
        '/[a-z0-9]{3}\p{Z}*(?:[\x{2026}\x{22EF}]|\.{2,}|\*{2,})\p{Z}*[a-z0-9]{2}/iu',
        // A wallet name.
        '/[^\s.]\.(?:eth|sol|near|testnet|tg|osmo|stars|inj)(?![\p{L}\p{N}])/iu',
        // An email address, also one that is still being typed. "@name" with
        // nothing before it is a handle.
        '/[^\s@\x{FF20}][@\x{FF20}]|\S\s+[@\x{FF20}]\s*[^\s@\x{FF20}]+\.[^\s@\x{FF20}]{2}/u',
        // A phone number: 8 digits or more after a plus sign, 10 or more
        // without one (a card or account number too). A date or two years in
        // a row have 8.
        '/\+(?:[\p{Z}\p{Cf}()\[\]._\/\x{B7}\x{2022}\p{Pd}]*\p{Nd}){8}/u',
        '/(?<![\p{L}\p{N}])\p{Nd}(?:[\p{Z}\p{Cf}()\[\]._\/\x{B7}\x{2022}\p{Pd}]*\p{Nd}){9}/u',
    ];

    /** Prune batch size + per-tick iteration cap (mirrors bcc_core_rl_cleanup). */
    private const PRUNE_BATCH      = 1000;
    private const PRUNE_MAX_ITERS  = 10;

    /** "Rising" comparison window (recent vs the immediately prior window). */
    private const RISING_WINDOW_DAYS = 7;
    /** Floor on recent hits so week-over-week noise (1→2) can't surface. */
    private const RISING_MIN_HITS    = 3;

    /** Request-scoped memo so a hot path can't re-probe the install each call. */
    private static bool $installChecked = false;

    private static function table(): string
    {
        global $wpdb;
        return $wpdb->prefix . self::TABLE_SUFFIX;
    }

    /**
     * Create the analytics table if absent. Mirrors the FT-index self-heal
     * idiom: option-guarded, advisory-locked against a thundering herd, and
     * the installed flag is set ONLY after the table is confirmed present —
     * a failed dbDelta leaves the flag unset so the next call retries rather
     * than silently marking the store "ready" over a missing table.
     */
    public static function ensureTable(): void
    {
        if (self::$installChecked) {
            return;
        }
        self::$installChecked = true;

        if (get_option(self::INSTALLED_OPTION)) {
            return;
        }
        if (get_transient(self::INSTALL_BACKOFF_TRANSIENT)) {
            return;
        }

        global $wpdb;

        $locked = (int) $wpdb->get_var(
            $wpdb->prepare("SELECT GET_LOCK(%s, 0)", self::INSTALL_LOCK)
        );
        if ($locked !== 1) {
            return;
        }

        try {
            $table   = self::table();
            $charset = $wpdb->get_charset_collate();

            // Aggregate grain is (norm_term, vertical, day) — the UNIQUE key
            // is what the record() UPSERT collides on. No user/ip/event column.
            $sql = "CREATE TABLE {$table} (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                norm_term VARCHAR(100) NOT NULL,
                vertical VARCHAR(16) NOT NULL,
                day DATE NOT NULL,
                result_count INT NOT NULL DEFAULT 0,
                hits INT NOT NULL DEFAULT 0,
                updated_at DATETIME NOT NULL,
                PRIMARY KEY (id),
                UNIQUE KEY uq_term_vertical_day (norm_term, vertical, day),
                KEY day_idx (day),
                KEY vertical_day_hits (vertical, day, hits)
            ) {$charset};";

            require_once ABSPATH . 'wp-admin/includes/upgrade.php';
            dbDelta($sql);

            $exists = $wpdb->get_var(
                $wpdb->prepare("SHOW TABLES LIKE %s", $table)
            );
            if ($exists === $table) {
                update_option(self::INSTALLED_OPTION, 1, false);
                delete_transient(self::INSTALL_BACKOFF_TRANSIENT);
            } else {
                // F-50: back off — one failed CREATE per hour, not per request.
                set_transient(self::INSTALL_BACKOFF_TRANSIENT, 1, HOUR_IN_SECONDS);
                if (class_exists('\\BCC\\Core\\Log\\Logger')) {
                    \BCC\Core\Log\Logger::error(
                        '[bcc-search] search-terms table install failed — leaving flag unset; retrying in an hour',
                        ['error' => (string) $wpdb->last_error]
                    );
                }
            }
        } finally {
            $wpdb->get_var(
                $wpdb->prepare("SELECT RELEASE_LOCK(%s)", self::INSTALL_LOCK)
            );
        }
    }

    /**
     * Record one search sample. Idempotent-per-day via the UNIQUE key: the
     * first search of a (term, vertical) today inserts, every later one bumps
     * `hits` and refreshes the last-seen `result_count`.
     *
     * Callers pass the ALREADY-normalized term (`mb_strtolower(trim($q))`).
     * Empty terms (e.g. trending, which has no query) are ignored, and so is
     * everything NEVER_RECORDED names. Never throws — analytics must not be
     * able to break a search.
     */
    public static function record(string $vertical, string $normTerm, int $resultCount): void
    {
        if (in_array($vertical, self::UNRECORDED_VERTICALS, true)) {
            return;
        }

        // Analytics can NEVER break a search — the whole body is swallow-and-log.
        try {
            $normTerm = trim($normTerm);
            if ($normTerm === '' || $vertical === '') {
                return;
            }
            // Before the cut to TERM_MAXLEN, which could take a text apart.
            if (self::isNeverRecorded($normTerm)) {
                return;
            }
            if (!get_option(self::INSTALLED_OPTION)) {
                return; // Table not installed yet; drop the sample silently.
            }

            $normTerm = mb_substr($normTerm, 0, self::TERM_MAXLEN);

            global $wpdb;
            $table = self::table();

            // gmdate = UTC, consistent with the rest of BCC's day/clock handling.
            $sql   = (string) $wpdb->prepare(
                "INSERT INTO {$table} (norm_term, vertical, day, result_count, hits, updated_at)
                 VALUES (%s, %s, %s, %d, 1, %s)
                 ON DUPLICATE KEY UPDATE
                    hits = hits + 1,
                    result_count = VALUES(result_count),
                    updated_at = VALUES(updated_at)",
                $normTerm,
                $vertical,
                gmdate('Y-m-d'),
                max(0, $resultCount),
                gmdate('Y-m-d H:i:s')
            );

            // The statement holds the term, so WordPress must not log it;
            // the line below reports the failure without it.
            if (SearchReads::quietly(static fn () => $wpdb->query($sql)) === false) {
                throw new \RuntimeException('the sample was not written: ' . $wpdb->last_error);
            }
        } catch (\Throwable $e) {
            if (class_exists('\\BCC\\Core\\Log\\Logger')) {
                \BCC\Core\Log\Logger::warning('[bcc-search] search-terms record failed', [
                    'error' => $e->getMessage(),
                ]);
            }
        }
    }

    /** Does the text contain anything NEVER_RECORDED names? */
    private static function isNeverRecorded(string $term): bool
    {
        foreach (self::NEVER_RECORDED as $pattern) {
            // 0 = read and not found. false = the text could not be read
            // (broken UTF-8), and what cannot be read is not kept.
            if (preg_match($pattern, $term) !== 0) {
                return true;
            }
        }

        return false;
    }

    /**
     * Top terms over the last $days, summed across days. When $zeroOnly is
     * true, restrict to terms whose MAX observed result_count is 0 (the
     * content-gap / "nothing found" signal).
     *
     * @return list<array{term: string, vertical: string, hits: int, max_results: int, last_seen: string}>
     */
    public static function topTerms(int $days, int $limit, bool $zeroOnly = false): array
    {
        if (!get_option(self::INSTALLED_OPTION)) {
            return [];
        }
        $days  = max(1, min(365, $days));
        $limit = max(1, min(200, $limit));

        global $wpdb;
        $table = self::table();

        $having = $zeroOnly ? 'HAVING MAX(result_count) = 0' : '';

        /** @var list<array<string, string|null>>|null $rows */
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT norm_term, vertical,
                    SUM(hits)            AS hits,
                    MAX(result_count)    AS max_results,
                    MAX(updated_at)      AS last_seen
               FROM {$table}
              WHERE day >= %s
                AND vertical <> 'users'
              GROUP BY norm_term, vertical
              {$having}
              ORDER BY SUM(hits) DESC, MAX(updated_at) DESC
              LIMIT %d",
            gmdate('Y-m-d', time() - ($days * DAY_IN_SECONDS)),
            $limit
        ), ARRAY_A);

        if (!is_array($rows)) {
            return [];
        }

        $out = [];
        foreach ($rows as $r) {
            $out[] = [
                'term'        => (string) ($r['norm_term'] ?? ''),
                'vertical'    => (string) ($r['vertical'] ?? ''),
                'hits'        => (int) ($r['hits'] ?? 0),
                'max_results' => (int) ($r['max_results'] ?? 0),
                'last_seen'   => (string) ($r['last_seen'] ?? ''),
            ];
        }
        return $out;
    }

    /**
     * Rising terms — biggest week-over-week increase in hits.
     *
     * Compares the most recent RISING_WINDOW_DAYS against the window
     * immediately before it and ranks by the absolute delta, so a genuine
     * spike (2 → 90) and a brand-new term (0 → 30) both surface while a
     * perennial term with only week-over-week jitter (400 → 410) sinks.
     * Floored at RISING_MIN_HITS recent hits so a 1 → 2 blip can't rank.
     * The columns (recent / prior / delta) let an operator see WHY a term
     * is here rather than trusting an opaque score.
     *
     * @return list<array{term: string, vertical: string, recent: int, prior: int, delta: int}>
     */
    public static function risingTerms(int $limit = 25): array
    {
        if (!get_option(self::INSTALLED_OPTION)) {
            return [];
        }
        $limit = max(1, min(200, $limit));

        global $wpdb;
        $table = self::table();

        $recentStart = gmdate('Y-m-d', time() - (self::RISING_WINDOW_DAYS * DAY_IN_SECONDS));
        $priorStart  = gmdate('Y-m-d', time() - (2 * self::RISING_WINDOW_DAYS * DAY_IN_SECONDS));

        /** @var list<array<string, string|null>>|null $rows */
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT norm_term, vertical,
                    SUM(CASE WHEN day >= %s THEN hits ELSE 0 END)                       AS recent,
                    SUM(CASE WHEN day >= %s AND day < %s THEN hits ELSE 0 END)           AS prior
               FROM {$table}
              WHERE day >= %s
                AND vertical <> 'users'
              GROUP BY norm_term, vertical
             HAVING recent >= %d AND recent > prior
              ORDER BY (recent - prior) DESC, recent DESC
              LIMIT %d",
            $recentStart,
            $priorStart,
            $recentStart,
            $priorStart,
            self::RISING_MIN_HITS,
            $limit
        ), ARRAY_A);

        if (!is_array($rows)) {
            return [];
        }

        $out = [];
        foreach ($rows as $r) {
            $recent = (int) ($r['recent'] ?? 0);
            $prior  = (int) ($r['prior'] ?? 0);
            $out[] = [
                'term'     => (string) ($r['norm_term'] ?? ''),
                'vertical' => (string) ($r['vertical'] ?? ''),
                'recent'   => $recent,
                'prior'    => $prior,
                'delta'    => $recent - $prior,
            ];
        }
        return $out;
    }

    /**
     * Delete rows older than RETENTION_DAYS in bounded batches (1000/iter,
     * capped at PRUNE_MAX_ITERS per call) so a large backlog can't table-lock.
     * Returns the number of rows deleted this call.
     */
    public static function prune(): int
    {
        if (!get_option(self::INSTALLED_OPTION)) {
            return 0;
        }

        global $wpdb;
        $table  = self::table();
        $cutoff = gmdate('Y-m-d', time() - (self::RETENTION_DAYS * DAY_IN_SECONDS));

        // F-53: people-search ('users') rows recorded before that vertical was
        // switched off are removed on the next run, not left to age out over
        // 30 days. Bounded; a no-op once they are gone. Fixed literal, no input.
        $total = (int) $wpdb->query("DELETE FROM {$table} WHERE vertical = 'users' LIMIT 10000");
        for ($i = 0; $i < self::PRUNE_MAX_ITERS; $i++) {
            $deleted = (int) $wpdb->query($wpdb->prepare(
                "DELETE FROM {$table} WHERE day < %s LIMIT %d",
                $cutoff,
                self::PRUNE_BATCH
            ));
            $total += $deleted;
            if ($deleted < self::PRUNE_BATCH) {
                break;
            }
        }
        return $total;
    }

    /**
     * Drop the table + install flag. NOT the uninstall path — uninstall.php
     * runs without the autoloader and drops the table inline (F-53).
     */
    public static function dropTable(): void
    {
        global $wpdb;
        $table = self::table();
        $wpdb->query("DROP TABLE IF EXISTS {$table}");
        delete_option(self::INSTALLED_OPTION);
    }
}
