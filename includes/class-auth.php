<?php

namespace ViewsForMetrika;

defined('ABSPATH') || exit;

/**
 * The Yandex OAuth token. The owner's own Yandex app, no client secret: the code
 * flow with PKCE, the code shown on Yandex's verification_code page and pasted
 * here. A refresh would need the app's secret and renews nothing, and neither
 * does a new authorization before expiry (tested 06.12.2026: the same access
 * token, the same expiry to the second). So there is no refresh: when the token
 * expires or Metrika rejects it, a notice asks admins to reconnect.
 *
 * The token is bound to the site address (the database's 'home'): at any other
 * address (a database copy on a dev site) token() returns null, so nothing there
 * calls Yandex.
 */
final class Auth {
    const OPTION        = 'views_for_metrika_token';
    const AUTHORIZE_URL = 'https://oauth.yandex.ru/authorize';
    const TOKEN_URL     = 'https://oauth.yandex.ru/token';
    const REDIRECT_URI  = 'https://oauth.yandex.ru/verification_code';
    const PKCE_TTL      = 15 * MINUTE_IN_SECONDS;

    /** The site's identity for the binding: its stored home URL without the scheme */
    public static function site(): string {
        return self::site_of(Settings::site_url());
    }

    public static function site_of(string $url): string {
        return strtolower(untrailingslashit(preg_replace('#^https?://#i', '', $url)));
    }

    /** The stored record: ['blob', 'site', 'expires' (0: unknown), 'connected', 'method'] */
    public static function record(): array {
        $record = get_option(self::OPTION, array());
        return is_array($record) ? $record : array();
    }

    /** none | other_site | unreadable | expired | connected */
    public static function state(): string {
        $record = self::record();
        if (empty($record['blob'])) return 'none';
        if (($record['site'] ?? '') !== self::site()) return 'other_site';
        if (null === self::decrypt($record)) return 'unreadable';
        if (!empty($record['expires']) && $record['expires'] <= time()) return 'expired';
        return 'connected';
    }

    /** The access token, only on the site it was connected on */
    public static function token(): ?string {
        $record = self::record();
        if (empty($record['blob']) || ($record['site'] ?? '') !== self::site()) return null;
        return self::decrypt($record);
    }

    private static function decrypt(array $record): ?string {
        return Crypto::decrypt((string) $record['blob'], Crypto::key((string) $record['site'], Crypto::salt()));
    }

    public static function save(string $token, int $expires_in, string $method): void {
        $site = self::site();
        update_option(self::OPTION, array(
            'blob'      => Crypto::encrypt($token, Crypto::key($site, Crypto::salt())),
            'site'      => $site,
            'expires'   => $expires_in > 0 ? time() + $expires_in : 0,
            'connected' => time(),
            'method'    => $method,
        ), false);
        Sync::clear_token_error();
    }

    public static function disconnect(): void {
        delete_option(self::OPTION);
        delete_transient(Admin::COUNTERS_TRANSIENT);
        Dashboard::forget_reports();
    }

    // -------------------------------------------------------------------------
    // PKCE (RFC 7636, S256)
    // -------------------------------------------------------------------------

    public static function new_verifier(): string {
        return rtrim(strtr(base64_encode(random_bytes(48)), '+/', '-_'), '=');
    }

    public static function challenge(string $verifier): string {
        return rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');
    }

    public static function authorize_url(string $client_id, string $verifier): string {
        return self::AUTHORIZE_URL . '?' . http_build_query(array(
            'response_type'         => 'code',
            'client_id'             => $client_id,
            'redirect_uri'          => self::REDIRECT_URI,
            'code_challenge'        => self::challenge($verifier),
            'code_challenge_method' => 'S256',
            'force_confirm'         => 'yes',
        ));
    }

    /** The verifier lives per user until the code comes back */
    public static function pkce_key(int $user_id): string {
        return 'views_for_metrika_pkce_' . $user_id;
    }

    /** Code → token. ['token', 'expires_in'] or ['error'] */
    public static function exchange(string $code, string $verifier, string $client_id): array {
        $response = wp_remote_post(self::TOKEN_URL, array(
            'timeout' => 30,
            'body'    => array(
                'grant_type'    => 'authorization_code',
                'code'          => $code,
                'client_id'     => $client_id,
                'code_verifier' => $verifier,
            ),
        ));
        if (is_wp_error($response)) {
            /* translators: %s: the network error */
            return array('error' => sprintf(__('Yandex OAuth is unreachable: %s', 'views-for-metrika'), $response->get_error_message()));
        }
        $body = json_decode(wp_remote_retrieve_body($response), true);
        if (200 !== (int) wp_remote_retrieve_response_code($response) || empty($body['access_token'])) {
            $message = is_array($body) ? trim(($body['error'] ?? '') . ': ' . ($body['error_description'] ?? ''), ': ') : '';
            /* translators: %s: Yandex's error */
            return array('error' => sprintf(__('Yandex did not issue a token: %s', 'views-for-metrika'), $message ?: wp_remote_retrieve_response_code($response)));
        }
        return array('token' => (string) $body['access_token'], 'expires_in' => (int) ($body['expires_in'] ?? 0));
    }

    /** Seconds left, null when unknown (a pasted token) */
    public static function expires_in(): ?int {
        $expires = (int) (self::record()['expires'] ?? 0);
        return $expires ? $expires - time() : null;
    }
}
