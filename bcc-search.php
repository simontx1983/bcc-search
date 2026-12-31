<?php
/**
 * Plugin Name: Blue Collar Crypto – Search
 * Description: Live search bar for PeepSo Pages, filterable by Validators, Builders, and NFT Creators.
 * Version: 1.0.6
 * Author: Blue Collar Labs LLC
 * Text Domain: bcc-search
 * Requires at least: 5.8
 * Requires PHP: 8.1
 * GitHub Plugin URI: https://github.com/simontx1983/bcc-search
 * Primary Branch: main
 *
 * Architectural seam (see docs/pattern-registry.md → "Search"):
 *
 *   This plugin is the CANONICAL search engine — owns ranking,
 *   throttling, caching (incl. LKG + version bump), the query-quality
 *   gate, and the circuit breaker. Other plugins / the headless
 *   frontend MUST NOT call this plugin's routes directly.
 *
 *   The headless frontend talks to `GET /bcc/v1/cards/search`
 *   (`BCC\Trust\Core\REST\CardsSearchEndpoint`), which is a thin §A2
 *   view-model adapter that calls back into this plugin via
 *   `rest_do_request('/bcc/v1/search')`. That wrapper translates
 *   `category_slug` → `card_kind`, tier labels resolved server-side,
 *   and the WordPress permalink → the headless route prefix
 *   (`/v/`, `/p/`, `/c/`) so the frontend never sees ineligible
 *   identifiers.
 *
 *   Routes exposed by this plugin:
 *     GET /bcc/v1/search          — pages search. Consumed two ways: the nav
 *                                   autocomplete (GlobalSearch) via the §A2
 *                                   CardsSearchEndpoint wrapper, and the full
 *                                   results page.
 *     GET /bcc/v1/search/users    — LIVE. Member vertical; called DIRECTLY by
 *                                   the results page (useSearchUsers), raw / no envelope.
 *     GET /bcc/v1/search/groups   — LIVE. Community vertical; called DIRECTLY by
 *                                   the results page (useSearchGroups), raw / no envelope.
 *
 *   NOTE (2026-07-09, corrected from the original docstring): the earlier
 *   "these are DORMANT; when multi-vertical lands, fan out INTERNALLY from
 *   /bcc/v1/search and keep the frontend on one contract" plan did NOT ship.
 *   SearchResultsPage already calls /search/users and /search/groups directly
 *   and in parallel; only the pages route goes through the wrapper. The
 *   "MUST NOT call directly" rule above therefore holds for the pages route
 *   only. Revisit if the internal-fanout design is ever revived.
 */

if (!defined('ABSPATH')) {
    exit;
}

define('BCC_SEARCH_VERSION', '1.0.6');
define('BCC_SEARCH_PATH', plugin_dir_path(__FILE__));
define('BCC_SEARCH_URL', plugin_dir_url(__FILE__));

// ── Dependency check — bcc-core must be active ──────────────────────────────
if ( ! defined( 'BCC_CORE_VERSION' ) ) {
    add_action( 'admin_notices', function () {
        echo '<div class="notice notice-error"><p>'
           . '<strong>BCC Search:</strong> '
           . 'The <strong>BCC Core</strong> plugin must be activated first. '
           . 'Please activate BCC Core, then re-activate BCC Search.'
           . '</p></div>';
    } );
    return;
}

// ── Activation hook: create FULLTEXT index during activation, not mid-request
register_activation_hook( __FILE__, function () {
    // Defer to after autoloader is available.
    $autoloader = plugin_dir_path( __FILE__ ) . 'vendor/autoload.php';
    if ( file_exists( $autoloader ) ) {
        require_once $autoloader;
        \BCC\Search\Repositories\SearchRepository::ensureFulltextIndex();
        \BCC\Search\Repositories\SearchTermsRepository::ensureTable();
    }
} );

// ── PSR-4 autoloader ────────────────────────────────────────────────────────
$bcc_search_autoloader = BCC_SEARCH_PATH . 'vendor/autoload.php';
if ( ! file_exists( $bcc_search_autoloader ) ) {
    add_action( 'admin_notices', function () {
        echo '<div class="notice notice-error"><p>'
           . '<strong>BCC Search:</strong> '
           . 'Run <code>composer install</code> in the plugin directory to generate the autoloader.'
           . '</p></div>';
    } );
    return;
}
require_once $bcc_search_autoloader;

// ── Runtime FT-index self-healing (activation-hook skip recovery) ────────────
//
// Install paths that bypass register_activation_hook (wp-cli bulk activate,
// multisite network-activate edge cases, file-copy deployments) leave the
// FT index uninstalled. Without the FT index, searches fall through to the
// title-prefix LIKE path — correct but strictly less useful than FT scoring
// on post_content. Schedule an HOURLY retry (not daily) so the degraded
// window after a bypassed activation is short. Also run a one-shot attempt
// on admin_init for the first admin page-load after install.
add_action('init', function (): void {
    if (get_option('bcc_ft_index_v2_installed')) {
        return;
    }
    if (!wp_next_scheduled('bcc_search_ensure_ft_index')) {
        wp_schedule_event(time() + 60, 'hourly', 'bcc_search_ensure_ft_index');
    }
});
// F-50: admin_init ALSO fires on admin-ajax.php / admin-post.php BEFORE any
// authentication, so without this gate any anonymous request could start an
// ALTER TABLE on wp_posts (and retry it on every request while it kept
// failing). Only a real admin page load by an administrator may run schema
// work here; anything else waits for the hourly cron below.
$bccSearchMaySelfHeal = static function (): bool {
    return !wp_doing_ajax() && current_user_can('manage_options');
};
add_action('admin_init', function () use ($bccSearchMaySelfHeal): void {
    if (!$bccSearchMaySelfHeal()) {
        return;
    }
    if (!get_option('bcc_ft_index_v2_installed')) {
        \BCC\Search\Repositories\SearchRepository::ensureFulltextIndex();
    }
    \BCC\Search\Repositories\SearchTermsRepository::ensureTable();
});
add_action('bcc_search_ensure_ft_index', function (): void {
    if (get_option('bcc_ft_index_v2_installed')) {
        // Already installed — deschedule this self-heal cron.
        $ts = wp_next_scheduled('bcc_search_ensure_ft_index');
        if ($ts) {
            wp_unschedule_event($ts, 'bcc_search_ensure_ft_index');
        }
        return;
    }
    \BCC\Search\Repositories\SearchRepository::ensureFulltextIndex();
});

// ── Search-analytics table self-heal ────────────────────────────────────────
// Same activation-bypass recovery as the FT index. F-50: no longer on `init`
// (that ran CREATE TABLE on EVERY request, anonymous front-end included, until
// the flag was set — and on every request while it kept failing). It now runs
// on activation, on the admin-gated admin_init above, and from the daily prune
// cron below; ensureTable() also backs off for an hour after a failure.

// ── Search-analytics retention: daily prune of rows past the window ─────────
add_action('init', function (): void {
    if (!wp_next_scheduled('bcc_search_terms_prune')) {
        // Off-peak-ish, and never on the :00 boundary every install shares.
        wp_schedule_event(time() + HOUR_IN_SECONDS, 'daily', 'bcc_search_terms_prune');
    }
});
add_action('bcc_search_terms_prune', function (): void {
    // F-50: the cron path is also the analytics table's self-heal (it no
    // longer runs on every request). ensureTable() is a no-op once installed.
    \BCC\Search\Repositories\SearchTermsRepository::ensureTable();
    \BCC\Search\Repositories\SearchTermsRepository::prune();
});
add_filter('bcc_expected_cron_hooks', function (array $hooks): array {
    $hooks['bcc_search_terms_prune'] = [
        'interval'    => 'daily',
        'source'      => 'bcc-search',
        'description' => 'Search-analytics retention prune (rows older than the retention window)',
    ];
    return $hooks;
});

// ── Cache invalidation (must run on every request, not just REST) ────────────
add_action('init', [\BCC\Search\Controllers\SearchController::class, 'register_cache_hooks']);
// Groups vertical: privacy-driven cache-bust (peepso_group_privacy → secret).
add_action('init', [\BCC\Search\Controllers\GroupSearchController::class, 'register_cache_hooks']);
// Users vertical (F-430): privacy, ban, block and rename cache-bust. Before
// this, the member-search cache had no invalidation at all — only a 45s TTL.
add_action('init', [\BCC\Search\Controllers\UserSearchController::class, 'register_cache_hooks']);

// ── System-health filter contribution ────────────────────────────────────────
// Phase 3 of the post-stabilization observability initiative (2026-05-09).
// Contributes a `search` block to the unified bcc_system_health envelope
// surfacing FT-index install state + the persistent-cache prerequisite.
// Breaker state and LKG hit counts are surfaced via the cross-plugin
// `degradation_metrics.search_lkg` block (bcc-core's filter); this block
// covers the install-time / boot-time signals that aren't event-counted.
add_filter('bcc_system_health', function (array $health): array {
    $health['search'] = [
        // FT index installed → full-text scoring on post_content. False
        // means searches fall through to the title-prefix LIKE path
        // (correct but strictly less useful). Self-heal cron retries
        // hourly until install succeeds.
        'ft_index_installed' => (bool) get_option('bcc_ft_index_v2_installed'),
        // Persistent object cache is a hard prerequisite for the
        // breaker, concurrent-rebuild slot gauge, and LKG fallback.
        // Without it, scale-out search behaviour degrades to per-request
        // memory only.
        'persistent_cache'   => function_exists('wp_using_ext_object_cache')
            ? wp_using_ext_object_cache()
            : false,
    ];
    return $health;
});

// ── Cron-page filter contribution ───────────────────────────────────────────
// Operator OS v1 Phase 2: contribute the bcc-search canonical hook to the
// CronPage drift-detector. Conditional: bcc_search_ensure_ft_index self-
// deschedules once bcc_ft_index_v2_installed is set, so it should only
// appear as "expected" while the install is pending. Once installed,
// drift is the EXPECTED state.
add_filter('bcc_expected_cron_hooks', function (array $hooks): array {
    if (!get_option('bcc_ft_index_v2_installed')) {
        $hooks['bcc_search_ensure_ft_index'] = [
            'interval'    => 'hourly',
            'source'      => 'bcc-search',
            'description' => 'FT-index install self-heal (auto-retires once installed)',
        ];
    }
    return $hooks;
});

// ── Developer panel contribution (Operator OS v1 Phase 3) ───────────────────
// Surface FT-index install state on the Developer page plus a manual
// "rebuild" trigger that calls SearchRepository::ensureFulltextIndex().
// Idempotent — the repo method early-returns if the index is already
// installed (or re-creates it if a destructive uninstall ran).
add_filter('bcc_developer_panels', function (array $panels): array {
    $panels['bcc-search:index'] = [
        'title' => 'Search Index (bcc-search)',
        'sort'  => 20,
        'render' => function (): void {
            $installed = (bool) get_option('bcc_ft_index_v2_installed');
            $label     = $installed ? 'installed' : 'not installed';
            // Shared bcc-core badge (classes, palette in bcc-admin.css);
            // plain text if an older bcc-core is still deployed.
            $badge     = class_exists(\BCC\Core\Admin\AdminUi::class)
                ? \BCC\Core\Admin\AdminUi::badge($label, $installed ? \BCC\Core\Admin\AdminUi::OK : \BCC\Core\Admin\AdminUi::WARN)
                : esc_html($label);

            echo '<table class="widefat striped" style="max-width:760px;"><tbody>';
            printf(
                '<tr><th style="width:280px;">FT index v2</th><td>%s</td></tr>',
                $badge // pre-escaped above
            );
            printf(
                '<tr><th>Option flag (<code>bcc_ft_index_v2_installed</code>)</th><td><code>%s</code></td></tr>',
                esc_html((string) get_option('bcc_ft_index_v2_installed', '(unset)'))
            );
            echo '</tbody></table>';

            if (!$installed) {
                echo '<p style="color:var(--bcc-text-secondary);margin-top:8px;">'
                    . 'The <code>bcc_search_ensure_ft_index</code> hourly self-heal cron will keep retrying until the option flag is set. '
                    . 'Press Rebuild to force an immediate attempt.</p>';
            }

            echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" style="margin-top:8px;">';
            echo '<input type="hidden" name="action" value="bcc_dev_rebuild_ft_index">';
            wp_nonce_field('bcc_dev_rebuild_ft_index');
            echo '<button type="submit" class="button" '
                . 'onclick="return confirm(\'Run SearchRepository::ensureFulltextIndex() now? Idempotent — already-installed indexes are a no-op.\');">'
                . 'Rebuild FT index</button>';
            echo '</form>';
        },
    ];
    return $panels;
});

add_action('admin_post_bcc_dev_rebuild_ft_index', function (): void {
    if (!current_user_can('manage_options')) {
        wp_die(esc_html__('Unauthorized.'));
    }
    check_admin_referer('bcc_dev_rebuild_ft_index');
    // F-50: an operator's explicit Rebuild ignores the failure backoff.

    $args = ['page' => 'bcc-developer'];
    try {
        \BCC\Search\Repositories\SearchRepository::ensureFulltextIndex(true);
        $args['rebuilt'] = '1';
        \BCC\Core\Log\Logger::info('[bcc-search] FT index rebuild triggered from Developer page', [
            'operator' => get_current_user_id(),
        ]);
    } catch (\Throwable $e) {
        $args['rebuild_failed'] = $e->getMessage();
        \BCC\Core\Log\Logger::warning('[bcc-search] FT index rebuild threw', [
            'operator' => get_current_user_id(),
            'error'    => $e->getMessage(),
        ]);
    }

    wp_safe_redirect(add_query_arg($args, admin_url('admin.php')));
    exit;
});

// ── Developer panel: search analytics (top terms + zero-result terms) ────────
// Diagnostic data-inspection for relevance tuning — a developer/config
// activity, so it lives in wp-admin per the admin-split rule (an operational
// Next.js /admin view is a future graduation, not v1). Aggregate-only rows,
// no user linkage.
add_filter('bcc_developer_panels', function (array $panels): array {
    $panels['bcc-search:analytics'] = [
        'title' => 'Search Analytics (bcc-search)',
        'sort'  => 21,
        'render' => function (): void {
            $installed = (bool) get_option('bcc_search_terms_installed');
            if (!$installed) {
                echo '<p style="color:var(--bcc-text-secondary);">The search-analytics table is not installed yet '
                    . '(installs on the next front-end/admin request via the self-heal on <code>init</code>).</p>';
                return;
            }

            // F-53: retention is 30 days, so 30 days is the widest window.
            $top30  = \BCC\Search\Repositories\SearchTermsRepository::topTerms(30, 25, false);
            $zero30 = \BCC\Search\Repositories\SearchTermsRepository::topTerms(30, 25, true);
            $rising = \BCC\Search\Repositories\SearchTermsRepository::risingTerms(25);

            $render_table = static function (string $heading, array $rows, bool $zeroCol): void {
                printf('<h3 style="margin:14px 0 6px;">%s</h3>', esc_html($heading));
                if ($rows === []) {
                    echo '<p style="color:var(--bcc-text-secondary);">No rows in the window yet.</p>';
                    return;
                }
                echo '<table class="widefat striped" style="max-width:760px;"><thead><tr>'
                    . '<th>Term</th><th style="width:110px;">Vertical</th>'
                    . '<th style="width:90px;">Hits</th>'
                    . '<th style="width:120px;">' . ($zeroCol ? 'Result count' : 'Max results') . '</th>'
                    . '<th style="width:170px;">Last seen (UTC)</th></tr></thead><tbody>';
                foreach ($rows as $r) {
                    printf(
                        '<tr><td><code>%s</code></td><td>%s</td><td>%d</td><td>%d</td><td>%s</td></tr>',
                        esc_html((string) $r['term']),
                        esc_html((string) $r['vertical']),
                        (int) $r['hits'],
                        (int) $r['max_results'],
                        esc_html((string) $r['last_seen'])
                    );
                }
                echo '</tbody></table>';
            };

            $render_rising = static function (array $rows): void {
                echo '<h3 style="margin:14px 0 6px;">Rising terms (this week vs last)</h3>';
                if ($rows === []) {
                    echo '<p style="color:var(--bcc-text-secondary);">Nothing rising yet — needs at least two weeks of samples.</p>';
                    return;
                }
                echo '<table class="widefat striped" style="max-width:760px;"><thead><tr>'
                    . '<th>Term</th><th style="width:110px;">Vertical</th>'
                    . '<th style="width:110px;">This week</th>'
                    . '<th style="width:110px;">Last week</th>'
                    . '<th style="width:80px;">&Delta;</th></tr></thead><tbody>';
                foreach ($rows as $r) {
                    printf(
                        '<tr><td><code>%s</code></td><td>%s</td><td>%d</td><td>%d</td><td><strong>+%d</strong></td></tr>',
                        esc_html((string) $r['term']),
                        esc_html((string) $r['vertical']),
                        (int) $r['recent'],
                        (int) $r['prior'],
                        (int) $r['delta']
                    );
                }
                echo '</tbody></table>';
            };

            echo '<p style="color:var(--bcc-text-secondary);">Short searches for pages and communities, without who searched. '
                . 'The search page looks for members with the same words, so a member\'s name can be among them. Kept '
                . (int) \BCC\Search\Repositories\SearchTermsRepository::RETENTION_DAYS . ' days.</p>';
            $render_rising($rising);
            $render_table('Zero-result terms — last 30 days (content gaps)', $zero30, true);
            $render_table('Top terms — last 30 days', $top30, false);

            echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" style="margin-top:12px;">';
            echo '<input type="hidden" name="action" value="bcc_dev_prune_search_terms">';
            wp_nonce_field('bcc_dev_prune_search_terms');
            echo '<button type="submit" class="button" '
                . 'onclick="return confirm(\'Prune search-analytics rows past the retention window now?\');">'
                . 'Prune old rows now</button>';
            echo '</form>';
        },
    ];
    return $panels;
});

add_action('admin_post_bcc_dev_prune_search_terms', function (): void {
    if (!current_user_can('manage_options')) {
        wp_die(esc_html__('Unauthorized.'));
    }
    check_admin_referer('bcc_dev_prune_search_terms');

    $deleted = \BCC\Search\Repositories\SearchTermsRepository::prune();
    \BCC\Core\Log\Logger::info('[bcc-search] search-analytics prune triggered from Developer page', [
        'operator' => get_current_user_id(),
        'deleted'  => $deleted,
    ]);
    wp_safe_redirect(add_query_arg(
        ['page' => 'bcc-developer', 'pruned' => (string) $deleted],
        admin_url('admin.php')
    ));
    exit;
});

// ── REST route registration ─────────────────────────────────────────────────
add_action('rest_api_init', function () {
    (new \BCC\Search\Controllers\SearchController())->register_routes();
    // Users vertical — isolated controller, cache group, and throttle
    // bucket. No shared state with the projects controller so adding it
    // here cannot degrade the existing endpoint.
    (new \BCC\Search\Controllers\UserSearchController())->register_routes();
    // Groups vertical — same isolation pattern as Users.
    (new \BCC\Search\Controllers\GroupSearchController())->register_routes();
});

