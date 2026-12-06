<?php

namespace ViewsForMetrika;

defined('ABSPATH') || exit;

/** The sortable «Views» column in the admin lists of the chosen post types */
final class Column {
    const NAME = 'views_for_metrika';

    public static function register(): void {
        add_action('load-edit.php', array(self::class, 'load'));
    }

    public static function load(): void {
        $type = get_current_screen()->post_type ?? '';
        if (!$type || !in_array($type, Settings::post_types(), true)) return;

        add_filter("manage_{$type}_posts_columns", array(self::class, 'add'));
        add_action("manage_{$type}_posts_custom_column", array(self::class, 'render'), 10, 2);
        add_filter("manage_edit-{$type}_sortable_columns", array(self::class, 'sortable'));
        add_filter('posts_clauses', array(self::class, 'sort'), 10, 2);
        add_action('admin_head', array(self::class, 'style'));
    }

    public static function add(array $columns): array {
        $columns[self::NAME] = __('Views', 'views-for-metrika');
        return $columns;
    }

    public static function sortable(array $columns): array {
        $columns[self::NAME] = array(self::NAME, true); // descending first
        return $columns;
    }

    public static function render(string $column, int $post_id): void {
        if (self::NAME !== $column) return;

        $value = get_post_meta($post_id, Sync::META_KEY, true);
        echo '' === $value ? '&mdash;' : esc_html(number_format_i18n((int) $value));

        if ('publish' === get_post_status($post_id) && Settings::counter()) {
            $path = wp_make_link_relative(get_permalink($post_id));
            printf(
                '<br><a href="%s" target="_blank" rel="noopener noreferrer">%s</a>',
                esc_url(self::report_url($path)),
                esc_html__('Metrika', 'views-for-metrika')
            );
        }
    }

    /**
     * Metrika's «Popular» report for one address over the last month (the number in
     * the column is all time; the link is for the recent trend). Metrika's web UI
     * reads a URLPath filter as a full URL, so the filter is the full URL (checked
     * in the UI on 06.12.2026).
     */
    public static function report_url(string $path): string {
        $scheme = (string) (wp_parse_url(Settings::site_url(), PHP_URL_SCHEME) ?: 'https');
        return 'https://metrika.yandex.ru/stat/popular?' . http_build_query(array(
            'id'     => Settings::counter(),
            'period' => 'month',
            'filter' => '(ym:pv:URL==' . Api::quote($scheme . '://' . Settings::host() . $path) . ')',
        ));
    }

    /**
     * Own LEFT JOIN on the one key: with a meta_query (EXISTS OR NOT EXISTS)
     * WordPress joins entries without the key to any other meta row and sorts them
     * by its value. Entries without a value (drafts, published since the last sync)
     * go last both ways.
     */
    public static function sort(array $clauses, \WP_Query $query): array {
        global $wpdb;
        if (!$query->is_main_query() || self::NAME !== $query->get('orderby')) return $clauses;

        $order = 'ASC' === strtoupper((string) $query->get('order')) ? 'ASC' : 'DESC';
        $clauses['join'] .= $wpdb->prepare(
            " LEFT JOIN $wpdb->postmeta AS vfm_views ON vfm_views.post_id = $wpdb->posts.ID AND vfm_views.meta_key = %s",
            Sync::META_KEY
        );
        $clauses['orderby'] = "vfm_views.meta_id IS NULL, CAST(vfm_views.meta_value AS UNSIGNED) $order, $wpdb->posts.post_date DESC";
        return $clauses;
    }

    public static function style(): void {
        echo '<style>.fixed .column-' . esc_attr(self::NAME) . '{width:7em}</style>';
    }
}
