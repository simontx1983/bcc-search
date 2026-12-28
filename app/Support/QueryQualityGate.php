<?php

namespace BCC\Search\Support;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Query quality gate — shared junk / low-entropy filter.
 *
 * Extracted so the verticals share their rejection rules.
 * SearchController's Phase-1 private copy was consolidated into this
 * class (2026-07-19) — this is the single source of truth; do not
 * reintroduce per-controller gates. Note the controllers also enforce
 * their own 2..100 length window at the call site (contract §4), so the
 * length check here is belt-and-braces for direct callers.
 *
 * Rejection rules, for every search:
 *   - length < 2 or > 100 chars
 *   - no alphanumeric character (pure punctuation/symbol spam)
 *
 * And for the searches that look through texts (pages, communities):
 *   - all characters identical (aaaa, 1111, -----)
 *   - every whitespace-separated token is a stopword
 *
 * The member search looks for a NAME, and a name can be any word: "Will",
 * "JJ". It asks isSearchableName(), without the last two rules.
 *
 * Stateless. Safe to call on every request; no object allocation.
 */
final class QueryQualityGate
{
    /**
     * Minimum stopword set (superset of InnoDB FT defaults).
     *
     * Hash-indexed for O(1) containment checks. Kept internal so rules
     * can evolve without touching callers.
     *
     * @return array<string,bool>
     */
    private static function stopwordSet(): array
    {
        static $set = null;
        if ($set !== null) {
            return $set;
        }
        $words = [
            'a','about','an','and','are','as','at','be','but','by','com','de',
            'en','for','from','how','i','in','is','it','la','of','on','or',
            'so','that','the','this','to','was','we','what','when','where',
            'who','will','with','und','www',
        ];
        $set = array_fill_keys($words, true);
        return $set;
    }

    /**
     * True iff $q can be part of a member's name or @handle.
     */
    public static function isSearchableName(string $q): bool
    {
        $q   = trim($q);
        $len = mb_strlen($q);
        if ($len < 2 || $len > 100) {
            return false;
        }

        // No alphanumeric at all: "----", "****", punctuation-only.
        return preg_match('/[\p{L}\p{N}]/u', $q) === 1;
    }

    /**
     * True iff $q is worth looking for in texts.
     */
    public static function isSearchable(string $q): bool
    {
        if (!self::isSearchableName($q)) {
            return false;
        }
        $q   = trim($q);
        $len = mb_strlen($q);

        // All one character (aaaa, 1111, .....).
        $first = mb_substr($q, 0, 1);
        if ($first !== '' && mb_str_split($q) === array_fill(0, $len, $first)) {
            return false;
        }

        // Stopword-only: every whitespace-separated token is a known stopword.
        $lowered = mb_strtolower($q);
        $tokens  = preg_split('/\s+/u', $lowered, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        if ($tokens !== []) {
            $stopwords = self::stopwordSet();
            $allStop = true;
            foreach ($tokens as $t) {
                if (!isset($stopwords[$t])) {
                    $allStop = false;
                    break;
                }
            }
            if ($allStop) {
                return false;
            }
        }

        return true;
    }
}
