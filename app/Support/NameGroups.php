<?php

namespace BCC\Search\Support;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * One row per name: which pages of which names a grouped search looks at,
 * and how the ranked pages become rows.
 *
 * Pure. The caller supplies the name keys (one key = one name), so this class
 * has no opinion on when two names are the same.
 */
final class NameGroups
{
    /**
     * The pages to rank: every name gets its first two pages (a group shows at
     * least two), then the name that is exactly the search term fills up to its
     * share, then all take turns.
     *
     * @param array<array-key, non-empty-list<int>> $idsByName name key => page ids, both best first
     * @param string $exactName the search term's own name key
     * @return list<int> at most $maxPages ids of at most $maxNames names
     */
    public static function pick(array $idsByName, string $exactName, int $maxNames, int $maxPages, int $exactShare): array
    {
        $groups = array_slice($idsByName, 0, $maxNames, true);
        $picked = [];
        for ($turn = 0; $groups !== [] && count($picked) < $maxPages; $turn++) {
            if ($turn === 2 && isset($groups[$exactName])) {
                $picked = array_merge($picked, array_slice($groups[$exactName], 2, $exactShare - 2));
                unset($groups[$exactName]);
            }
            foreach ($groups as $key => $ids) {
                if (isset($ids[$turn])) {
                    $picked[] = $ids[$turn];
                } else {
                    unset($groups[$key]);
                }
            }
        }

        return array_slice($picked, 0, $maxPages);
    }

    /**
     * The first $maxNames names among ranked pages, each with its own pages in
     * rank order. A name stands where its best page stands.
     *
     * @param list<int> $rankedIds best first
     * @param array<int, string> $nameById
     * @return array<array-key, non-empty-list<int>> name key => page ids
     */
    public static function rows(array $rankedIds, array $nameById, int $maxNames): array
    {
        $rows = [];
        foreach ($rankedIds as $id) {
            $rows[$nameById[$id]][] = $id;
        }

        return array_slice($rows, 0, $maxNames, true);
    }
}
