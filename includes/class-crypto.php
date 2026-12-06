<?php

namespace ViewsForMetrika;

defined('ABSPATH') || exit;

/**
 * The token at rest. The key comes from the salts and the site address, so a copy
 * running with other salts or at another address can't decrypt it. A database
 * dump alone can't either, as long as the salts are defined in wp-config: without
 * them WordPress generates salts and keeps them in the database.
 */
final class Crypto {
    public static function key(string $site, string $salt): string {
        return hash_hmac('sha256', 'views-for-metrika|' . $site, $salt, true);
    }

    public static function salt(): string {
        return wp_salt('auth') . wp_salt('secure_auth');
    }

    public static function encrypt(string $plain, string $key): string {
        $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        return base64_encode($nonce . sodium_crypto_secretbox($plain, $nonce, $key));
    }

    /** null when the key doesn't fit or the value is damaged */
    public static function decrypt(string $blob, string $key): ?string {
        $raw = base64_decode($blob, true);
        if (false === $raw || strlen($raw) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES) return null;
        try {
            $plain = sodium_crypto_secretbox_open(
                substr($raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES),
                substr($raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES),
                $key
            );
        } catch (\SodiumException $e) {
            return null;
        }
        return false === $plain ? null : $plain;
    }
}
