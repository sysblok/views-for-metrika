<?php

namespace ViewsForMetrika;

defined('ABSPATH') || exit;

/**
 * Hourly WP-Cron: all pageviews per URL path since the start date, summed per
 * entry into post meta. Any error keeps the stored numbers.
 */
final class Sync {
    const META_KEY      = '_views_for_metrika';
    const STATUS_OPTION = 'views_for_metrika_status';
    const LOCK_OPTION   = 'views_for_metrika_lock';
    const CRON_HOOK     = 'views_for_metrika_sync';
    const LOCK_TTL      = 900; // a crashed run leaves the lock for 15 minutes
    const MIN_INTERVAL  = 600; // WP-Cron firing twice in a row does nothing the second time

    public static function register(): void {
        add_action('init', array(self::class, 'schedule'));
        add_action(self::CRON_HOOK, array(self::class, 'cron'));
    }

    public static function schedule(): void {
        if (!wp_next_scheduled(self::CRON_HOOK)) {
            wp_schedule_event(time() + MINUTE_IN_SECONDS, 'hourly', self::CRON_HOOK);
        }
    }

    public static function unschedule(): void {
        wp_clear_scheduled_hook(self::CRON_HOOK);
    }

    public static function cron(): void {
        self::run(false);
    }

    public static function status(): array {
        $status = get_option(self::STATUS_OPTION, array());
        return is_array($status) ? $status : array();
    }

    /** Settings changed what's counted: the next total isn't compared with the last */
    public static function forget_baseline(): void {
        $status = self::status();
        if (isset($status['pageviews'])) {
            unset($status['pageviews']);
            update_option(self::STATUS_OPTION, $status, false);
        }
    }

    public static function clear_token_error(): void {
        $status = self::status();
        if (!empty($status['token_error'])) {
            $status['token_error'] = false;
            update_option(self::STATUS_OPTION, $status, false);
        }
    }

    /**
     * One run. $force skips the minimum interval («Refresh now»). Returns the
     * status, with 'busy' when another run holds the lock.
     */
    public static function run(bool $force): array {
        $status = self::status();
        if (!$force && !empty($status['attempt']) && time() - $status['attempt'] < self::MIN_INTERVAL) {
            return $status;
        }

        // A copy at another address: no Metrika calls, the numbers stay as copied
        $state = Auth::state();
        if ('other_site' === $state) {
            return array_merge($status, array('skipped' => 'other_site'));
        }

        if (!self::lock()) {
            return array_merge($status, array('busy' => true));
        }

        $started = microtime(true);
        $status['attempt'] = time();
        unset($status['skipped']);
        if (function_exists('set_time_limit')) {
            @set_time_limit(Api::TIMEOUT * 2); // phpcs:ignore WordPress.PHP.NoSilencedErrors
        }

        try {
            $result = self::fetch_rows($state);
            if (!isset($result['error'])) {
                $result = self::check_total($result, $status['pageviews'] ?? 0);
            }

            if (isset($result['error'])) {
                $status['error'] = $result['error'];
                $status['token_error'] = in_array($result['code'] ?? 0, array(401, 403), true) || 'expired' === $state;
            } else {
                $types = Settings::post_types();
                $entries = Mapper::entries($types);
                $agg = Mapper::aggregate($result['rows'], $entries['paths'], $entries['slugs'], Mapper::filter_fallback($entries['ids']));
                $changed = self::write($agg['views'], $entries['ids']);

                $status = array_merge($status, array(
                    'success'     => time(),
                    'entries'     => count($entries['ids']),
                    'viewed'      => count($agg['views']),
                    'changed'     => $changed,
                    'pageviews'   => $agg['total'],
                    'unmapped'    => $agg['unmapped'],
                    'paths'       => count($result['rows']),
                    'memory'      => memory_get_peak_usage(true),
                    'duration'    => round(microtime(true) - $started, 1),
                    'error'       => '',
                    'token_error' => false,
                ));
            }
            update_option(self::STATUS_OPTION, $status, false);
        } finally {
            self::unlock();
        }
        return $status;
    }

    private static function fetch_rows(string $state): array {
        if ('connected' !== $state) {
            $messages = array(
                'none'       => __('Not connected to Yandex Metrika', 'views-for-metrika'),
                'unreadable' => __('The stored token cannot be decrypted here (the wp-config salts changed?). Reconnect.', 'views-for-metrika'),
                'expired'    => __('The Yandex token has expired. Reconnect.', 'views-for-metrika'),
            );
            return array('error' => $messages[$state] ?? $state, 'code' => -1);
        }
        if (!Settings::counter()) {
            return array('error' => __('No Metrika counter is chosen', 'views-for-metrika'), 'code' => -1);
        }
        return Api::table((string) Auth::token(), self::params());
    }

    /** The all-time pageviews report, also used by the dashboard */
    public static function params(string $date1 = ''): array {
        $params = array(
            'ids'        => Settings::counter(),
            'metrics'    => 'ym:pv:pageviews',
            'dimensions' => 'ym:pv:URLPath',
            'date1'      => '' !== $date1 ? $date1 : Settings::start_date(),
            'date2'      => 'today', // in the counter's time zone
            'accuracy'   => 'full',
        );
        $host = Settings::host();
        if ('' !== $host) {
            $params['filters'] = 'ym:pv:URLDomain==' . Api::quote($host);
        }
        return $params;
    }

    /**
     * An empty answer, or one under half of the last total, is a Metrika or filter
     * glitch rather than lost views: writing it would zero every entry.
     */
    public static function check_total(array $result, int $last): array {
        $total = array_sum($result['rows']);
        if (!$total || $total < $last / 2) {
            return array(
                /* translators: 1: pageviews now, 2: pageviews last time */
                'error' => sprintf(__('Metrika returned %1$d pageviews (%2$d last time); the numbers were not changed', 'views-for-metrika'), $total, $last),
                'code'  => -1,
            );
        }
        return $result;
    }

    /**
     * As core's WP_Upgrader::create_lock(): INSERT IGNORE of an option row is atomic.
     * Only writes: a persistent database cache (W3TC) can answer repeated SELECTs,
     * GET_LOCK included, from memory, so a read can't tell whether a run holds the lock.
     */
    private static function lock(): bool {
        global $wpdb;
        $insert = $wpdb->prepare(
            "INSERT IGNORE INTO $wpdb->options (option_name, option_value, autoload) VALUES (%s, %s, 'off')",
            self::LOCK_OPTION,
            time()
        );
        if ($wpdb->query($insert)) return true; // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- prepared above

        $stale = $wpdb->query($wpdb->prepare(
            "DELETE FROM $wpdb->options WHERE option_name = %s AND CAST(option_value AS UNSIGNED) < %d",
            self::LOCK_OPTION,
            time() - self::LOCK_TTL
        ));
        return $stale && $wpdb->query($insert); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
    }

    private static function unlock(): void {
        global $wpdb;
        $wpdb->query($wpdb->prepare("DELETE FROM $wpdb->options WHERE option_name = %s", self::LOCK_OPTION));
    }

    /**
     * Every published entry gets a value (0 without views), so sorting keeps them
     * all. Only changed values are written; returns how many. Entries no longer
     * counted (unpublished, trashed, a post type switched off) lose their value, so
     * they show «—» and sort last, as drafts do.
     *
     * Straight SQL: update_post_meta() first loads all meta of the entry into the
     * object cache, +30 MB over ~1 700 entries in a real site. The key is ours only,
     * so no meta hooks are needed; the entry's meta cache is dropped instead.
     */
    private static function write(array $views, array $ids): int {
        global $wpdb;
        $stored = $wpdb->get_results($wpdb->prepare(
            "SELECT post_id, meta_id, meta_value FROM $wpdb->postmeta WHERE meta_key = %s",
            self::META_KEY
        ), OBJECT_K);

        $changed = 0;
        foreach ($ids as $id) {
            $value = (string) ($views[$id] ?? 0);
            if (isset($stored[$id])) {
                $old = $stored[$id];
                unset($stored[$id]);
                if ($old->meta_value === $value) continue;
                $ok = $wpdb->update($wpdb->postmeta, array('meta_value' => $value), array('meta_id' => $old->meta_id));
            } else {
                $ok = $wpdb->insert($wpdb->postmeta, array('post_id' => $id, 'meta_key' => self::META_KEY, 'meta_value' => $value));
            }
            wp_cache_delete($id, 'post_meta');
            if (false !== $ok) $changed++;
        }
        // What's left in $stored belongs to entries no longer counted
        foreach (array_chunk(array_keys($stored), 500) as $chunk) {
            $meta_ids = implode(',', array_map(fn($id) => (int) $stored[$id]->meta_id, $chunk));
            $changed += (int) $wpdb->query("DELETE FROM $wpdb->postmeta WHERE meta_id IN ($meta_ids)"); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- integers
            foreach ($chunk as $id) wp_cache_delete($id, 'post_meta');
        }
        if ($changed) {
            wp_cache_set_posts_last_changed(); // sorted lists aren't served from the query cache
        }
        return $changed;
    }
}
