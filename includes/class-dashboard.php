<?php

namespace ViewsForMetrika;

defined('ABSPATH') || exit;

/**
 * Metrika views (the plugin's own menu): the most viewed pages (every path Metrika saw) and
 * search-engine phrases, for all time, 30 days and 7 days. Live from Metrika, each
 * report cached for an hour.
 */
final class Dashboard {
    const PAGE       = 'views-for-metrika-dashboard';
    const PER_PAGE   = 100;
    const PHRASES    = 50;
    const CACHE_TTL  = HOUR_IN_SECONDS;
    const ERROR_TTL  = 5 * MINUTE_IN_SECONDS;
    const TRANSIENT  = 'views_for_metrika_report_';
    const REFRESH    = 'views_for_metrika_refresh_report';

    /** The page's hook suffix (its screen ID) */
    public static string $hook = '';

    public static function register(): void {
        add_action('admin_menu', array(self::class, 'menu'));
        add_action('admin_post_' . self::REFRESH, array(self::class, 'refresh'));
    }

    /** Its own top-level menu: the dashboard is the main page, settings a submenu (Admin) */
    public static function menu(): void {
        self::$hook = (string) add_menu_page(
            __('Metrika views', 'views-for-metrika'),
            __('Metrika views', 'views-for-metrika'),
            self::capability(),
            self::PAGE,
            array(self::class, 'render'),
            'dashicons-chart-bar',
            3 // under Dashboard
        );
        add_submenu_page(self::PAGE, __('Metrika views', 'views-for-metrika'), __('Overview', 'views-for-metrika'), self::capability(), self::PAGE, array(self::class, 'render'));
    }

    public static function url(array $args = array()): string {
        return add_query_arg(array('page' => self::PAGE) + $args, admin_url('admin.php'));
    }

    /**
     * Editors and administrators by default: the reports are site-wide, and a
     * refresh makes live Metrika calls that count against the API limits.
     */
    public static function capability(): string {
        return (string) apply_filters('views_for_metrika_dashboard_capability', 'edit_others_posts');
    }

    /** period => [label, date1] */
    public static function periods(): array {
        return array(
            'week'  => array(__('Last 7 days', 'views-for-metrika'), '6daysAgo'),
            'month' => array(__('Last 30 days', 'views-for-metrika'), '29daysAgo'),
            'all'   => array(__('All time', 'views-for-metrika'), Settings::start_date()),
        );
    }

    private static function period(): string {
        $period = sanitize_key($_GET['period'] ?? 'week'); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- a view switch
        return isset(self::periods()[$period]) ? $period : 'week';
    }

    public static function pages_params(string $period): array {
        return Sync::params(self::periods()[$period][1]);
    }

    public static function phrases_params(string $period): array {
        $params = array(
            'ids'        => Settings::counter(),
            'metrics'    => 'ym:s:visits',
            'dimensions' => 'ym:s:searchPhrase',
            'date1'      => self::periods()[$period][1],
            'date2'      => 'today',
            'sort'       => '-ym:s:visits',
        );
        $host = Settings::host();
        if ('' !== $host) {
            $params['filters'] = 'ym:s:startURLDomain==' . Api::quote($host);
        }
        return $params;
    }

    private static function cache_key(string $kind, array $params): string {
        return self::TRANSIENT . $kind . '_' . md5(wp_json_encode($params));
    }

    /**
     * A report from the cache or Metrika: ['rows', 'sampled', 'at'] or ['error', 'at'].
     * All-time paths are ~1 MB as JSON; stored compressed, as a persistent object
     * cache (memcached) refuses items over 1 MB.
     */
    public static function report(string $kind, string $period): array {
        $params = 'pages' === $kind ? self::pages_params($period) : self::phrases_params($period);
        $key = self::cache_key($kind, $params);
        $cached = get_transient($key);
        if (is_string($cached)) {
            $data = json_decode((string) gzuncompress((string) base64_decode($cached)), true);
            if (is_array($data)) return $data;
        }

        // Expired: no call; the notice already asks to reconnect
        $token = 'connected' === Auth::state() ? Auth::token() : null;
        if (null === $token) return array('error' => __('Not connected', 'views-for-metrika'), 'at' => time());

        $result = 'pages' === $kind
            ? Api::table($token, $params)
            : Api::table_or_sampled($token, $params, self::PHRASES, self::PHRASES);
        if (isset($result['error'])) {
            $data = array('error' => $result['error'], 'at' => time());
        } else {
            $rows = $result['rows'];
            arsort($rows);
            if ('phrases' === $kind) $rows = array_slice($rows, 0, self::PHRASES, true);
            $data = array('rows' => $rows, 'sampled' => $result['sampled'], 'at' => time());
        }
        set_transient($key, base64_encode(gzcompress(wp_json_encode($data))), isset($data['error']) ? self::ERROR_TTL : self::CACHE_TTL);
        return $data;
    }

    /** Every cached report (stored in the options table; an object cache drops them within the hour) */
    public static function forget_reports(): void {
        global $wpdb;
        $names = $wpdb->get_col($wpdb->prepare(
            "SELECT option_name FROM $wpdb->options WHERE option_name LIKE %s",
            $wpdb->esc_like('_transient_' . self::TRANSIENT) . '%'
        ));
        foreach ($names as $name) {
            delete_transient(substr($name, strlen('_transient_')));
        }
    }

    public static function refresh(): void {
        if (!current_user_can(self::capability())) wp_die(esc_html__('Sorry, you are not allowed to do that.', 'views-for-metrika'), 403);
        check_admin_referer(self::REFRESH);
        $period = self::period();
        delete_transient(self::cache_key('pages', self::pages_params($period)));
        delete_transient(self::cache_key('phrases', self::phrases_params($period)));
        wp_safe_redirect(self::url(array('period' => $period)));
        exit;
    }

    public static function render(): void {
        $period = self::period();
        $base = self::url();
        echo '<div class="wrap"><h1>' . esc_html__('Metrika views', 'views-for-metrika') . '</h1>';

        if ('connected' !== Auth::state() || !Settings::counter()) {
            echo '<div class="notice notice-warning inline"><p>' . esc_html__('The plugin is not connected to a Metrika counter on this site.', 'views-for-metrika');
            if (current_user_can('manage_options')) {
                echo ' <a href="' . esc_url(Admin::url()) . '">' . esc_html__('Settings', 'views-for-metrika') . '</a>';
            }
            echo '</p></div></div>';
            return;
        }

        echo '<nav class="nav-tab-wrapper">';
        foreach (self::periods() as $key => [$label]) {
            printf(
                '<a href="%s" class="nav-tab%s">%s</a>',
                esc_url(add_query_arg('period', $key, $base)),
                $key === $period ? ' nav-tab-active' : '',
                esc_html($label)
            );
        }
        echo '</nav>';

        $pages = self::report('pages', $period);
        $phrases = self::report('phrases', $period);

        $refresh = wp_nonce_url(add_query_arg(array('action' => self::REFRESH, 'period' => $period), admin_url('admin-post.php')), self::REFRESH);
        printf(
            '<p>%s <a href="%s">%s</a></p>',
            /* translators: 1: date and time, 2: start date */
            esc_html(sprintf(__('Data as of %1$s, counted since %2$s for all time.', 'views-for-metrika'), wp_date('Y-m-d H:i', $pages['at']), Settings::start_date())),
            esc_url($refresh),
            esc_html__('Refresh', 'views-for-metrika')
        );

        echo '<div class="vfm-dashboard" style="display:flex;flex-wrap:wrap;gap:24px;align-items:flex-start">';
        echo '<section style="flex:2 1 520px;min-width:0">';
        self::render_pages($pages, $period, $base);
        echo '</section><section style="flex:1 1 300px;min-width:0">';
        self::render_phrases($phrases);
        echo '</section></div></div>';
    }

    private static function render_pages(array $report, string $period, string $base): void {
        echo '<h2>' . esc_html__('Most viewed pages', 'views-for-metrika') . '</h2>';
        if (isset($report['error'])) {
            echo '<div class="notice notice-error inline"><p>' . esc_html($report['error']) . '</p></div>';
            return;
        }
        $rows = $report['rows'];
        $total_rows = count($rows);
        $pages = max(1, (int) ceil($total_rows / self::PER_PAGE));
        $paged = min($pages, max(1, absint($_GET['paged'] ?? 1))); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
        $offset = ($paged - 1) * self::PER_PAGE;

        printf(
            '<p>%s</p>',
            /* translators: 1: number of pageviews, 2: number of paths */
            esc_html(sprintf(__('%1$s pageviews on %2$s paths.', 'views-for-metrika'), number_format_i18n(array_sum($rows)), number_format_i18n($total_rows)))
        );

        $types = Settings::post_types();
        echo '<table class="widefat striped"><thead><tr><th style="width:3.5em">#</th><th>' . esc_html__('Page', 'views-for-metrika')
            . '</th><th style="width:7em;text-align:right">' . esc_html__('Views', 'views-for-metrika') . '</th></tr></thead><tbody>';
        $i = $offset;
        foreach (array_slice($rows, $offset, self::PER_PAGE, true) as $path => $views) {
            $path = (string) $path;
            $id = Mapper::post_id_for_path($path, $types);
            echo '<tr><td>' . esc_html(number_format_i18n(++$i)) . '</td><td style="overflow-wrap:anywhere">';
            if ($id) {
                $title = get_the_title($id) ?: __('(no title)', 'views-for-metrika');
                $edit = get_edit_post_link($id);
                echo $edit ? '<a href="' . esc_url($edit) . '"><strong>' . esc_html($title) . '</strong></a>' : '<strong>' . esc_html($title) . '</strong>';
                echo '<br>';
            }
            echo '<a href="' . esc_url(home_url($path)) . '" target="_blank" rel="noopener noreferrer"><code style="word-break:break-all">' . esc_html(rawurldecode($path)) . '</code></a></td>';
            echo '<td style="text-align:right">' . esc_html(number_format_i18n($views)) . '</td></tr>';
        }
        echo '</tbody></table>';

        if ($pages > 1) {
            echo '<div class="tablenav"><div class="tablenav-pages">' . paginate_links(array( // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- core markup
                'base'    => add_query_arg(array('period' => $period, 'paged' => '%#%'), $base),
                'format'  => '',
                'current' => $paged,
                'total'   => $pages,
            )) . '</div></div>';
        }
    }

    private static function render_phrases(array $report): void {
        echo '<h2>' . esc_html__('Search phrases', 'views-for-metrika') . '</h2>';
        if (isset($report['error'])) {
            echo '<div class="notice notice-error inline"><p>' . esc_html($report['error']) . '</p></div>';
            return;
        }
        echo '<p class="description">' . esc_html__('Phrases search engines passed on, by visits. Most engines hide them, so the list is short.', 'views-for-metrika');
        if (!empty($report['sampled'])) {
            echo ' ' . esc_html__('Metrika sampled this report.', 'views-for-metrika');
        }
        echo '</p>';
        if (!$report['rows']) {
            echo '<p>' . esc_html__('No phrases for this period.', 'views-for-metrika') . '</p>';
            return;
        }
        echo '<table class="widefat striped"><thead><tr><th>' . esc_html__('Phrase', 'views-for-metrika')
            . '</th><th style="width:6em;text-align:right">' . esc_html__('Visits', 'views-for-metrika') . '</th></tr></thead><tbody>';
        foreach ($report['rows'] as $phrase => $visits) {
            echo '<tr><td style="word-break:break-word">' . esc_html((string) $phrase) . '</td><td style="text-align:right">' . esc_html(number_format_i18n($visits)) . '</td></tr>';
        }
        echo '</tbody></table>';
    }
}
