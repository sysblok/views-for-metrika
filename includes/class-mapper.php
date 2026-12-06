<?php

namespace ViewsForMetrika;

defined('ABSPATH') || exit;

/**
 * URL path → entry. A path maps by the entry's current permalink; failing that
 * (the entry moved, e.g. to another category) by its last segment when exactly one
 * published non-hierarchical entry has that slug; failing that, through the
 * views_for_metrika_path_to_post_id filter for site-specific rules.
 *
 * Hierarchical types (pages) aren't matched by slug: a path /postcards/about/
 * isn't the page /about/.
 */
final class Mapper {
    const BATCH_SIZE = 50; // permalinks are built in batches; 200 raised the peak by ~18 MB

    /** Decoded, lower case (as WordPress slugs), query dropped, slashes on both ends */
    public static function normalize(string $path): string {
        $path = (string) strtok($path, '?#');
        $path = '/' . trim(rawurldecode($path), '/');
        return self::lower('/' === $path ? $path : $path . '/');
    }

    /** mbstring isn't required by WordPress; without it only ASCII is lowered */
    public static function lower(string $s): string {
        return function_exists('mb_strtolower') ? mb_strtolower($s, 'UTF-8') : strtolower($s);
    }

    /**
     * Published entries of the given types: ['ids' => [...], 'paths' => [path => id],
     * 'slugs' => [slug => id], unique slugs only].
     */
    public static function entries(array $post_types): array {
        if (!$post_types) return array('ids' => array(), 'paths' => array(), 'slugs' => array());

        $ids = array_map('intval', get_posts(array(
            'post_type'        => $post_types,
            'post_status'      => 'publish',
            'posts_per_page'   => -1,
            'fields'           => 'ids',
            'no_found_rows'    => true,
            'orderby'          => 'ID',
            'order'            => 'ASC',
            'suppress_filters' => true,
        )));

        $paths = array();
        $slugs = array();
        foreach (array_chunk($ids, self::BATCH_SIZE) as $batch) {
            _prime_post_caches($batch, true, true);
            $parent_ids = array_filter(array_map(fn($id) => get_post($id)->post_parent, $batch));
            if ($parent_ids) {
                _prime_post_caches(array_unique($parent_ids), false, false);
            }
            foreach ($batch as $id) {
                $post = get_post($id);
                $paths[self::normalize(wp_make_link_relative(get_permalink($post)))] = $id;
                if (!is_post_type_hierarchical($post->post_type)) {
                    $slug = self::lower(rawurldecode($post->post_name));
                    $slugs[$slug] = isset($slugs[$slug]) ? 0 : $id; // 0: not unique
                }
            }
            // The object cache doesn't keep every entry at once
            foreach ($batch as $id) {
                clean_post_cache($id);
            }
        }
        return array('ids' => $ids, 'paths' => $paths, 'slugs' => array_filter($slugs));
    }

    /**
     * Sums views per entry.
     *
     * @param array         $rows     [path => views]
     * @param array         $paths    normalized path => entry ID
     * @param array         $slugs    slug => entry ID, unique slugs only
     * @param callable|null $fallback fn(string $path): int, for paths that didn't map
     */
    public static function aggregate(array $rows, array $paths, array $slugs, ?callable $fallback = null): array {
        $views = array();
        $total = 0;
        $unmapped = 0;
        foreach ($rows as $path => $count) {
            $total += $count;
            $path = self::normalize((string) $path);
            $id = $paths[$path] ?? ($slugs[self::last_segment($path)] ?? 0);
            if (!$id && $fallback) {
                $id = (int) $fallback($path);
            }
            if ($id) {
                $views[$id] = ($views[$id] ?? 0) + $count;
            } else {
                $unmapped += $count;
            }
        }
        return array('views' => $views, 'total' => $total, 'unmapped' => $unmapped);
    }

    public static function last_segment(string $path): string {
        $trimmed = trim($path, '/');
        $pos = strrpos($trimmed, '/');
        return false === $pos ? $trimmed : substr($trimmed, $pos + 1);
    }

    /** The filter for paths the built-in rules don't map; only published entries of the chosen types count */
    public static function filter_fallback(array $ids): callable {
        if (!has_filter('views_for_metrika_path_to_post_id')) {
            return fn($path) => 0;
        }
        $published = array_flip($ids);
        return function ($path) use ($published) {
            /**
             * Maps a URL path the plugin couldn't match to an entry.
             *
             * @param int    $post_id 0
             * @param string $path    Normalized path: decoded, lower case, slashes on both ends.
             */
            $id = (int) apply_filters('views_for_metrika_path_to_post_id', 0, $path);
            return isset($published[$id]) ? $id : 0;
        };
    }

    /**
     * One path on the dashboard, by the same rules without the whole map: the
     * permalink, a unique slug, the filter. Only published entries of the chosen types.
     */
    public static function post_id_for_path(string $path, array $post_types): int {
        global $wpdb;
        $path = self::normalize($path);
        $ok = fn($id) => $id && 'publish' === get_post_status($id) && in_array(get_post_type($id), $post_types, true);

        $id = url_to_postid(home_url($path));
        if ($ok($id) && self::normalize(wp_make_link_relative(get_permalink($id))) === $path) return $id;

        $slug = self::last_segment($path);
        $flat = array_values(array_filter($post_types, fn($type) => !is_post_type_hierarchical($type)));
        if ('' !== $slug && $flat) {
            $placeholders = implode(', ', array_fill(0, count($flat), '%s'));
            // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- $placeholders is a list of %s
            $found = $wpdb->get_col($wpdb->prepare(
                "SELECT ID FROM $wpdb->posts WHERE post_name = %s AND post_status = 'publish' AND post_type IN ($placeholders) LIMIT 2",
                // Non-ASCII slugs are stored percent-encoded in lower case
                array_merge(array(strtolower(rawurlencode($slug))), $flat)
            ));
            if (1 === count($found)) return (int) $found[0];
        }

        $id = (int) apply_filters('views_for_metrika_path_to_post_id', 0, $path);
        return $ok($id) ? $id : 0;
    }
}
