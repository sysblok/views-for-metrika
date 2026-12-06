<?php

namespace ViewsForMetrika;

defined('ABSPATH') || exit;

/**
 * Metrika views → Settings: the connection, the counter and what is counted,
 * the sync status with «Refresh now», and the admin notices.
 */
final class Admin {
    const PAGE               = 'views-for-metrika';
    const CAPABILITY         = 'manage_options';
    const COUNTERS_TRANSIENT = 'views_for_metrika_counters';
    const MESSAGE_TRANSIENT  = 'views_for_metrika_message_';
    const ACTION_AUTHORIZE   = 'views_for_metrika_authorize';
    const ACTION_CONNECT     = 'views_for_metrika_connect';
    const ACTION_DISCONNECT  = 'views_for_metrika_disconnect';
    const ACTION_SYNC        = 'views_for_metrika_sync_now';

    public static function register(): void {
        add_action('admin_init', array(Settings::class, 'register'));
        add_action('admin_menu', array(self::class, 'menu'), 11); // after the dashboard's top-level menu
        add_action('admin_notices', array(self::class, 'notices'));
        add_filter('plugin_action_links_' . plugin_basename(FILE), array(self::class, 'action_links'));
        foreach (array(self::ACTION_AUTHORIZE, self::ACTION_CONNECT, self::ACTION_DISCONNECT, self::ACTION_SYNC) as $action) {
            add_action('admin_post_' . $action, array(self::class, str_replace('views_for_metrika_', 'handle_', $action)));
        }
    }

    public static function url(array $args = array()): string {
        return add_query_arg(array('page' => self::PAGE) + $args, admin_url('admin.php'));
    }

    /** Under the plugin's own menu (Dashboard::menu) */
    public static function menu(): void {
        add_submenu_page(
            Dashboard::PAGE,
            __('Views for Metrika', 'views-for-metrika'),
            __('Settings', 'views-for-metrika'),
            self::CAPABILITY,
            self::PAGE,
            array(self::class, 'render')
        );
    }

    public static function action_links(array $links): array {
        array_unshift($links, '<a href="' . esc_url(self::url()) . '">' . esc_html__('Settings', 'views-for-metrika') . '</a>');
        return $links;
    }

    // -------------------------------------------------------------------------
    // Counters
    // -------------------------------------------------------------------------

    /** The connected account's counters, cached for an hour; [] when not connected here */
    public static function counters(bool $fresh = false): array {
        $token = Auth::token();
        if (null === $token) return array();
        $cached = $fresh ? false : get_transient(self::COUNTERS_TRANSIENT);
        if (is_array($cached)) return $cached;
        $result = Api::counters($token);
        if (isset($result['error'])) return array('error' => $result['error']);
        set_transient(self::COUNTERS_TRANSIENT, $result['counters'], HOUR_IN_SECONDS);
        return $result['counters'];
    }

    /** One counter of the connected account, or null */
    public static function counter_info(int $id): ?array {
        if (!$id) return null;
        $counters = self::counters();
        return isset($counters[$id]) && is_array($counters[$id]) ? $counters[$id] : null;
    }

    // -------------------------------------------------------------------------
    // Actions (admin-post.php): capability and nonce first
    // -------------------------------------------------------------------------

    private static function guard(string $action): void {
        if (!current_user_can(self::CAPABILITY)) {
            wp_die(esc_html__('Sorry, you are not allowed to do that.', 'views-for-metrika'), 403);
        }
        check_admin_referer($action);
    }

    /** A one-time message for this user on the next page load */
    private static function back(string $type, string $text): void {
        set_transient(self::MESSAGE_TRANSIENT . get_current_user_id(), array($type, $text), MINUTE_IN_SECONDS);
        wp_safe_redirect(self::url());
        exit;
    }

    /** A fresh PKCE verifier for this user, then Yandex's consent page */
    public static function handle_authorize(): void {
        self::guard(self::ACTION_AUTHORIZE);
        $client_id = Settings::get('client_id');
        if (!$client_id) self::back('error', __('Enter and save the client ID of your Yandex app first.', 'views-for-metrika'));

        $verifier = Auth::new_verifier();
        set_transient(Auth::pkce_key(get_current_user_id()), $verifier, Auth::PKCE_TTL);
        add_filter('allowed_redirect_hosts', fn($hosts) => array_merge($hosts, array('oauth.yandex.ru')));
        wp_safe_redirect(Auth::authorize_url($client_id, $verifier));
        exit;
    }

    /**
     * The code from Yandex's page, or a ready token. The two come from separate
     * forms; if both arrive anyway, the code wins: a browser may autofill a saved
     * password into a password field, and that must never be sent as a token.
     */
    public static function handle_connect(): void {
        self::guard(self::ACTION_CONNECT);
        $code  = sanitize_text_field(wp_unslash($_POST['code'] ?? ''));
        $token = sanitize_text_field(wp_unslash($_POST['token'] ?? ''));

        if ('' === $code && '' !== $token) {
            $check = Api::counters($token);
            if (isset($check['error'])) self::back('error', $check['error']);
            Auth::save($token, 0, 'token');
        } elseif ('' !== $code) {
            $key = Auth::pkce_key(get_current_user_id());
            $verifier = get_transient($key);
            if (!is_string($verifier)) {
                self::back('error', __('The sign-in expired. Click «Get a code» again.', 'views-for-metrika'));
            }
            $result = Auth::exchange($code, $verifier, Settings::get('client_id'));
            if (isset($result['error'])) self::back('error', $result['error']);
            delete_transient($key);
            Auth::save($result['token'], $result['expires_in'], 'code');
        } else {
            self::back('error', __('Paste the code from Yandex.', 'views-for-metrika'));
        }

        $counters = self::counters(true);
        if (isset($counters['error'])) self::back('warning', $counters['error']);
        // An account with one counter: it's picked without asking
        if (!Settings::counter() && 1 === count($counters)) {
            $id = (int) array_key_first($counters);
            $info = $counters[$id];
            // Direct, not through the form's sanitize callback: the values are the API's
            remove_filter('sanitize_option_' . Settings::OPTION, array(Settings::class, 'sanitize'));
            update_option(Settings::OPTION, array(
                'counter'         => $id,
                'counter_name'    => $info['name'],
                'counter_created' => $info['created'],
            ) + Settings::all());
        }
        self::back('success', __('Connected to Yandex Metrika.', 'views-for-metrika'));
    }

    public static function handle_disconnect(): void {
        self::guard(self::ACTION_DISCONNECT);
        Auth::disconnect();
        self::back('success', __('Disconnected. The stored views stay; revoke the app\'s access in your Yandex ID settings if you no longer need it.', 'views-for-metrika'));
    }

    public static function handle_sync_now(): void {
        self::guard(self::ACTION_SYNC);
        $status = Sync::run(true);
        if (!empty($status['skipped'])) {
            self::back('error', self::other_site_text());
        }
        if (!empty($status['busy'])) {
            self::back('warning', __('A sync is already running. Check again in a minute.', 'views-for-metrika'));
        }
        if (!empty($status['error'])) {
            self::back('error', $status['error']);
        }
        /* translators: 1: seconds, 2: number of entries */
        self::back('success', sprintf(__('Done in %1$s s: %2$d entries changed.', 'views-for-metrika'), $status['duration'], $status['changed']));
    }

    // -------------------------------------------------------------------------
    // Notices
    // -------------------------------------------------------------------------

    private static function other_site_text(): string {
        return sprintf(
            /* translators: 1: the address the plugin was connected on, 2: this site's address */
            __('Views for Metrika was connected on %1$s. This copy at %2$s doesn\'t call Metrika and keeps the copied numbers. Connect it here to use it.', 'views-for-metrika'),
            Auth::record()['site'] ?? '?',
            Auth::site()
        );
    }

    /** The connection problem for admins, or '' */
    public static function problem(): string {
        $state = Auth::state();
        if ('other_site' === $state) return self::other_site_text();
        if ('unreadable' === $state) return __('Views for Metrika can\'t decrypt its token (the wp-config salts changed?). Reconnect.', 'views-for-metrika');
        if ('expired' === $state) return __('The Yandex token of Views for Metrika has expired; the views are not updated. Reconnect.', 'views-for-metrika');
        if ('connected' !== $state) return '';
        if (!empty(Sync::status()['token_error'])) {
            return __('Yandex Metrika rejected the token of Views for Metrika; the views are not updated. Reconnect.', 'views-for-metrika');
        }
        return '';
    }

    public static function notices(): void {
        if (!current_user_can(self::CAPABILITY)) return;
        // Where it matters, not on every admin screen; the settings page shows it itself
        $screen = get_current_screen();
        if (!$screen || !(in_array($screen->base, array('dashboard', 'plugins', 'edit'), true) || ('' !== Dashboard::$hook && Dashboard::$hook === $screen->id))) {
            return;
        }
        $problem = self::problem();
        if ('' === $problem) return;
        printf(
            '<div class="notice notice-warning"><p>%s <a href="%s">%s</a></p></div>',
            esc_html($problem),
            esc_url(self::url()),
            esc_html__('Settings', 'views-for-metrika')
        );
    }

    // -------------------------------------------------------------------------
    // Page
    // -------------------------------------------------------------------------

    public static function render(): void {
        if (!current_user_can(self::CAPABILITY)) return;
        $settings = Settings::all();
        $state = Auth::state();
        $record = Auth::record();

        echo '<div class="wrap"><h1>' . esc_html__('Views for Metrika', 'views-for-metrika') . '</h1>';

        $message = get_transient(self::MESSAGE_TRANSIENT . get_current_user_id());
        if (is_array($message)) {
            delete_transient(self::MESSAGE_TRANSIENT . get_current_user_id());
            printf('<div class="notice notice-%s is-dismissible"><p>%s</p></div>', esc_attr($message[0]), esc_html($message[1]));
        }
        settings_errors(Settings::OPTION);
        $problem = self::problem();
        if ('' !== $problem) {
            echo '<div class="notice notice-warning inline"><p>' . esc_html($problem) . '</p></div>';
        }

        // 1. Connection
        echo '<h2>' . esc_html__('1. Connect to Yandex Metrika', 'views-for-metrika') . '</h2>';
        self::render_connection($settings, $state, $record);

        // 2. Counter and what is counted
        echo '<h2>' . esc_html__('2. Counter', 'views-for-metrika') . '</h2>';
        echo '<form method="post" action="options.php" id="vfm-settings">';
        settings_fields(Settings::GROUP);
        self::render_settings($settings, $state);
        submit_button();
        echo '</form>';

        // 3. Status
        echo '<h2>' . esc_html__('3. Status', 'views-for-metrika') . '</h2>';
        self::render_status();
        echo '</div>';
    }

    private static function render_connection(array $settings, string $state, array $record): void {
        $connected = in_array($state, array('connected', 'expired'), true);
        echo '<table class="form-table" role="presentation"><tbody>';

        if ($connected) {
            echo '<tr><th scope="row">' . esc_html__('Connection', 'views-for-metrika') . '</th><td>';
            printf(
                /* translators: 1: date, 2: site address */
                esc_html__('Connected on %1$s for %2$s.', 'views-for-metrika'),
                esc_html(wp_date('Y-m-d', (int) ($record['connected'] ?? 0))),
                '<code>' . esc_html((string) ($record['site'] ?? '')) . '</code>'
            );
            echo ' ';
            $left = Auth::expires_in();
            if (null === $left) {
                echo esc_html__('Expiry unknown (a pasted token).', 'views-for-metrika');
            } else {
                /* translators: %s: date */
                echo esc_html(sprintf(__('The token expires on %s. Reconnecting earlier gives the same token; reconnect after it expires.', 'views-for-metrika'), wp_date('Y-m-d', time() + $left)));
            }
            echo '</td></tr>';
        }

        // The app's client ID goes with the settings form, so it's posted to options.php
        echo '<tr><th scope="row"><label for="vfm-client-id">' . esc_html__('Yandex app client ID', 'views-for-metrika') . '</label></th><td>';
        printf(
            '<input id="vfm-client-id" form="vfm-settings" type="text" class="regular-text code" name="%s[client_id]" value="%s" autocomplete="off" pattern="[0-9a-fA-F]{32}">',
            esc_attr(Settings::OPTION),
            esc_attr($settings['client_id'])
        );
        echo '<p class="description">';
        printf(
            /* translators: 1: link to oauth.yandex.ru, 2: the redirect URI */
            esc_html__('Create an app at %1$s: "For API access", permission «Yandex.Metrica: read» (metrika:read), Redirect URI %2$s. Copy its ClientID here and save with the button below. No client secret is needed.', 'views-for-metrika'),
            '<a href="https://oauth.yandex.ru/client/new" target="_blank" rel="noopener noreferrer">oauth.yandex.ru</a>',
            '<code>' . esc_html(Auth::REDIRECT_URI) . '</code>'
        );
        echo '</p></td></tr>';

        if ($settings['client_id']) {
            echo '<tr><th scope="row">' . esc_html($connected ? __('Reconnect', 'views-for-metrika') : __('Connect', 'views-for-metrika')) . '</th><td>';
            echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" target="_blank" style="margin-bottom:8px">';
            wp_nonce_field(self::ACTION_AUTHORIZE);
            echo '<input type="hidden" name="action" value="' . esc_attr(self::ACTION_AUTHORIZE) . '">';
            submit_button(__('Get a code', 'views-for-metrika'), 'secondary', 'submit', false);
            echo ' <span class="description">' . esc_html__('Opens Yandex in a new tab. Sign in with the account that can read the counter, allow access, and copy the code it shows.', 'views-for-metrika') . '</span>';
            echo '</form>';

            echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
            wp_nonce_field(self::ACTION_CONNECT);
            echo '<input type="hidden" name="action" value="' . esc_attr(self::ACTION_CONNECT) . '">';
            echo '<label for="vfm-code" class="screen-reader-text">' . esc_html__('Code from Yandex', 'views-for-metrika') . '</label>';
            echo '<input id="vfm-code" type="text" name="code" class="regular-text code" autocomplete="off" placeholder="' . esc_attr__('Code from Yandex', 'views-for-metrika') . '"> ';
            submit_button(__('Connect', 'views-for-metrika'), 'primary', 'submit', false);
            echo '</form>';

            // Its own form: a password field a browser autofills is never posted with the code
            echo '<details style="margin-top:8px"><summary>' . esc_html__('Or paste a token', 'views-for-metrika') . '</summary>';
            echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '"><p>';
            wp_nonce_field(self::ACTION_CONNECT);
            echo '<input type="hidden" name="action" value="' . esc_attr(self::ACTION_CONNECT) . '">';
            echo '<label for="vfm-token" class="screen-reader-text">' . esc_html__('OAuth token', 'views-for-metrika') . '</label>';
            echo '<input id="vfm-token" type="password" name="token" value="" class="regular-text code" autocomplete="new-password" placeholder="' . esc_attr__('OAuth token with metrika:read', 'views-for-metrika') . '"> ';
            submit_button(__('Connect', 'views-for-metrika'), 'secondary', 'submit', false);
            echo '</p><p class="description">' . esc_html__('A token you got yourself; the plugin can\'t tell when it expires.', 'views-for-metrika') . '</p></form></details>';
            echo '</td></tr>';
        }

        if ('none' !== $state) {
            echo '<tr><th scope="row">' . esc_html__('Disconnect', 'views-for-metrika') . '</th><td>';
            echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
            wp_nonce_field(self::ACTION_DISCONNECT);
            echo '<input type="hidden" name="action" value="' . esc_attr(self::ACTION_DISCONNECT) . '">';
            submit_button(__('Disconnect', 'views-for-metrika'), 'delete', 'submit', false);
            echo '</form></td></tr>';
        }
        echo '</tbody></table>';
    }

    private static function render_settings(array $settings, string $state): void {
        echo '<table class="form-table" role="presentation"><tbody>';

        // Counter
        echo '<tr><th scope="row"><label for="vfm-counter">' . esc_html__('Counter', 'views-for-metrika') . '</label></th><td>';
        $counters = 'connected' === $state ? self::counters() : array();
        if (isset($counters['error'])) {
            echo '<p class="notice notice-error inline">' . esc_html($counters['error']) . '</p>';
            $counters = array();
        }
        if ($counters) {
            printf('<select id="vfm-counter" name="%s[counter]">', esc_attr(Settings::OPTION));
            echo '<option value="0">' . esc_html__('— choose —', 'views-for-metrika') . '</option>';
            foreach ($counters as $id => $c) {
                printf(
                    '<option value="%d"%s>%s</option>',
                    (int) $id,
                    selected((int) $settings['counter'], (int) $id, false),
                    esc_html(sprintf('%s — %s (%d)', $c['name'], $c['site'], $id))
                );
            }
            echo '</select>';
        } elseif ($settings['counter']) {
            echo esc_html(sprintf('%s (%d)', $settings['counter_name'], $settings['counter']));
        } else {
            echo esc_html__('Connect first.', 'views-for-metrika');
        }
        echo '</td></tr>';

        // Host
        echo '<tr><th scope="row"><label for="vfm-host">' . esc_html__('Host', 'views-for-metrika') . '</label></th><td>';
        printf(
            '<input id="vfm-host" type="text" class="regular-text code" name="%s[host]" value="%s" placeholder="%s">',
            esc_attr(Settings::OPTION),
            esc_attr($settings['host']),
            esc_attr(Settings::site_host())
        );
        echo '<p class="description">' . esc_html__('Only pageviews on this host are counted (Metrika\'s URLDomain); empty means this site\'s host.', 'views-for-metrika') . '</p></td></tr>';

        // Start date
        echo '<tr><th scope="row"><label for="vfm-start">' . esc_html__('Count since', 'views-for-metrika') . '</label></th><td>';
        printf(
            '<input id="vfm-start" type="date" name="%s[start_date]" value="%s" placeholder="%s">',
            esc_attr(Settings::OPTION),
            esc_attr($settings['start_date']),
            esc_attr($settings['counter_created'])
        );
        if ($settings['counter_created']) {
            /* translators: %s: date */
            $hint = sprintf(__('Empty: since the counter was created (%s).', 'views-for-metrika'), $settings['counter_created']);
        } else {
            $hint = __('Empty: since the counter was created.', 'views-for-metrika');
        }
        echo '<p class="description">' . esc_html($hint) . '</p></td></tr>';

        // Post types
        echo '<tr><th scope="row">' . esc_html__('Post types', 'views-for-metrika') . '</th><td><fieldset>';
        printf('<input type="hidden" name="%s[post_types_sent]" value="1">', esc_attr(Settings::OPTION));
        $chosen = Settings::post_types();
        foreach (Settings::available_post_types() as $name => $type) {
            printf(
                '<label style="display:block"><input type="checkbox" name="%s[post_types][]" value="%s"%s> %s</label>',
                esc_attr(Settings::OPTION),
                esc_attr($name),
                checked(in_array($name, $chosen, true), true, false),
                esc_html($type->labels->name)
            );
        }
        echo '<p class="description">' . esc_html__('The «Views» column and the counted entries.', 'views-for-metrika') . '</p>';
        echo '</fieldset></td></tr></tbody></table>';
    }

    private static function render_status(): void {
        $status = Sync::status();
        $next = wp_next_scheduled(Sync::CRON_HOOK);
        $rows = array(
            __('Last sync', 'views-for-metrika') => !empty($status['success']) ? wp_date('Y-m-d H:i', $status['success']) : __('never', 'views-for-metrika'),
        );
        if (!empty($status['error'])) {
            /* translators: %s: date and time */
            $rows[sprintf(__('Error of the last attempt (%s)', 'views-for-metrika'), wp_date('Y-m-d H:i', $status['attempt']))] = $status['error'];
        }
        if (!empty($status['success'])) {
            $rows[__('Entries / with views / changed', 'views-for-metrika')] = sprintf('%d / %d / %d', $status['entries'], $status['viewed'], $status['changed']);
            $rows[__('Pageviews / not on entries', 'views-for-metrika')] = sprintf(
                '%s / %s (%s%%)',
                number_format_i18n($status['pageviews'] ?? 0),
                number_format_i18n($status['unmapped']),
                number_format_i18n(!empty($status['pageviews']) ? 100 * $status['unmapped'] / $status['pageviews'] : 0, 1)
            );
            $rows[__('Time / memory', 'views-for-metrika')] = sprintf('%s s / %d MB', $status['duration'], $status['memory'] / MB_IN_BYTES);
        }
        $rows[__('Next sync', 'views-for-metrika')] = $next ? wp_date('Y-m-d H:i', $next) : '—';

        echo '<table class="widefat striped" style="max-width:720px"><tbody>';
        foreach ($rows as $label => $value) {
            echo '<tr><td style="width:40%">' . esc_html($label) . '</td><td>' . esc_html((string) $value) . '</td></tr>';
        }
        echo '</tbody></table>';
        echo '<p class="description">' . esc_html__('«Not on entries»: pageviews of paths that are not a counted entry, such as the home page, archives and deleted entries.', 'views-for-metrika') . '</p>';

        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
        wp_nonce_field(self::ACTION_SYNC);
        echo '<input type="hidden" name="action" value="' . esc_attr(self::ACTION_SYNC) . '">';
        submit_button(__('Refresh now', 'views-for-metrika'), 'secondary', 'submit', false);
        echo '</form>';
    }
}
