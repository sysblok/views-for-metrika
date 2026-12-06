<?php

namespace ViewsForMetrika;

defined('ABSPATH') || exit;

/**
 * Plugin settings, one option. Empty values fall back to defaults that follow the
 * site and the chosen counter: the host is the site's, the start date is the
 * counter's creation date, the post types are all public ones.
 */
final class Settings {
    const OPTION = 'views_for_metrika_settings';
    const GROUP  = 'views_for_metrika';

    const DEFAULTS = array(
        'client_id'       => '',
        'counter'         => 0,
        'counter_name'    => '',
        'counter_created' => '', // Y-m-d
        'host'            => '',
        'start_date'      => '', // Y-m-d
        'post_types'      => null, // null: all public types
    );

    public static function all(): array {
        $saved = get_option(self::OPTION, array());
        return array_merge(self::DEFAULTS, is_array($saved) ? $saved : array());
    }

    public static function get(string $key) {
        return self::all()[$key];
    }

    public static function counter(): int {
        return (int) self::get('counter');
    }

    /** The URLDomain filter; '' for none */
    public static function host(): string {
        $host = (string) self::get('host');
        return '' !== $host ? $host : self::site_host();
    }

    public static function site_host(): string {
        return strtolower((string) wp_parse_url(self::site_url(), PHP_URL_HOST));
    }

    /**
     * The site's address as its database stores it ('home'), read past a WP_HOME
     * constant: some wp-configs set WP_HOME from the request's Host, so home_url()
     * changes with the host a request came in on (a proxy's, an internal one).
     * A copy moved to another address rewrites this value.
     */
    public static function site_url(): string {
        $priority = has_filter('option_home', '_config_wp_home');
        if (false !== $priority) remove_filter('option_home', '_config_wp_home', $priority);
        $home = (string) get_option('home');
        if (false !== $priority) add_filter('option_home', '_config_wp_home', $priority);
        return '' !== $home ? $home : home_url();
    }

    public static function start_date(): string {
        $date = (string) self::get('start_date');
        if ('' !== $date) return $date;
        $created = (string) self::get('counter_created');
        return '' !== $created ? $created : '2012-01-01';
    }

    /** Public post types with an admin list; attachments have no permalink of their own */
    public static function available_post_types(): array {
        $types = get_post_types(array('public' => true, 'show_ui' => true), 'objects');
        unset($types['attachment']);
        return $types;
    }

    public static function post_types(): array {
        $available = array_keys(self::available_post_types());
        $chosen = self::get('post_types');
        return is_array($chosen) ? array_values(array_intersect($chosen, $available)) : $available;
    }

    /** A host as Metrika shows it in URLDomain: no scheme, port or path */
    public static function sanitize_host(string $value): string {
        $value = strtolower(trim($value));
        $value = preg_replace('#^[a-z]+://#', '', $value);
        $value = preg_replace('#[/:?\#].*$#', '', $value);
        return preg_match('/^[a-z0-9.-]*$/', $value) ? $value : '';
    }

    public static function sanitize_date(string $value): string {
        $value = trim($value);
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) return '';
        [$y, $m, $d] = array_map('intval', explode('-', $value));
        return checkdate($m, $d, $y) ? $value : '';
    }

    public static function sanitize_client_id(string $value): string {
        $value = strtolower(trim($value));
        return preg_match('/^[0-9a-f]{32}$/', $value) ? $value : '';
    }

    public static function register(): void {
        register_setting(self::GROUP, self::OPTION, array(
            'type'              => 'array',
            'sanitize_callback' => array(self::class, 'sanitize'),
            'default'           => self::DEFAULTS,
            'show_in_rest'      => false,
        ));
    }

    /**
     * The settings form. A changed counter, host or start date changes every total,
     * so the sync's "under half of the last total" check starts over.
     */
    public static function sanitize($input): array {
        $old = self::all();
        $input = is_array($input) ? wp_unslash($input) : array();
        $new = $old;

        if (isset($input['client_id'])) {
            $client_id = self::sanitize_client_id((string) $input['client_id']);
            if ('' === $client_id && '' !== trim((string) $input['client_id'])) {
                add_settings_error(self::OPTION, 'client_id', __('The client ID is 32 hexadecimal characters. It was not changed.', 'views-for-metrika'));
                $client_id = $old['client_id'];
            }
            $new['client_id'] = $client_id;
        }

        if (isset($input['counter'])) {
            $counter = absint($input['counter']);
            if ($counter !== (int) $old['counter']) {
                $info = Admin::counter_info($counter);
                $new['counter'] = $info ? $counter : 0;
                $new['counter_name'] = $info['name'] ?? '';
                $new['counter_created'] = $info['created'] ?? '';
            }
        }

        if (isset($input['host'])) {
            $new['host'] = self::sanitize_host((string) $input['host']);
            if ($new['host'] === self::site_host()) $new['host'] = '';
        }

        if (isset($input['start_date'])) {
            $new['start_date'] = self::sanitize_date((string) $input['start_date']);
            if ($new['start_date'] === $new['counter_created']) $new['start_date'] = '';
        }

        if (isset($input['post_types_sent'])) {
            $chosen = array_map('sanitize_key', (array) ($input['post_types'] ?? array()));
            $available = array_keys(self::available_post_types());
            $chosen = array_values(array_intersect($chosen, $available));
            $new['post_types'] = $chosen === $available ? null : $chosen;
        }

        foreach (array('counter', 'host', 'start_date') as $key) {
            if ($new[$key] !== $old[$key]) {
                Sync::forget_baseline();
                break;
            }
        }
        return $new;
    }
}
