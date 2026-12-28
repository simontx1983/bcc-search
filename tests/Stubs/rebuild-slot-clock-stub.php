<?php

/**
 * SearchController on the clock of the cache stand-in, with a limit the test
 * sets. Load it after litespeed-object-cache-stubs.php and before
 * search-controller-env-stub.php, in a separate process.
 */

declare(strict_types=1);

namespace BCC\Search\Controllers {
    function time(): int
    {
        return \LiteSpeedLikeCache::$now;
    }

    /** $GLOBALS['__slot_add']: the cache answers this for a slot and stores nothing. */
    function wp_cache_add(string $key, mixed $value, string $group = '', int $ttl = 0): bool
    {
        if (isset($GLOBALS['__slot_add']) && str_starts_with($key, SearchController::REBUILD_SLOT_KEY_PREFIX)) {
            return $GLOBALS['__slot_add'];
        }

        return \wp_cache_add($key, $value, $group, $ttl);
    }
}

namespace {
    function apply_filters(string $hook, mixed $value, mixed ...$args): mixed
    {
        return $hook === 'bcc_search_max_concurrent_rebuilds' ? ($GLOBALS['__max_rebuilds'] ?? $value) : $value;
    }
}
