<?php
declare(strict_types=1);

namespace Laf;

/**
 * libsodium secretbox with the key in config/secret.key, and signatures with keys derived from it,
 * one per purpose, so a token made for one thing is never valid for another.
 */
final class Crypto
{
    private static ?string $key = null;

    private static function key(): string
    {
        if (self::$key === null) {
            $file = (string) Config::get('secret_key_file');
            $k = @file_get_contents($file);
            if ($k === false || strlen($k) !== SODIUM_CRYPTO_SECRETBOX_KEYBYTES) {
                throw new \RuntimeException("secret key missing or wrong length: $file (generate with bin/keygen.php)");
            }
            self::$key = $k;
        }
        return self::$key;
    }

    public static function encrypt(string $plain): string
    {
        $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        return $nonce . sodium_crypto_secretbox($plain, $nonce, self::key());
    }

    public static function decrypt(string $blob): ?string
    {
        if (strlen($blob) < SODIUM_CRYPTO_SECRETBOX_NONCEBYTES + SODIUM_CRYPTO_SECRETBOX_MACBYTES) {
            return null;
        }
        $nonce = substr($blob, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        $p = sodium_crypto_secretbox_open(substr($blob, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES), $nonce, self::key());
        return $p === false ? null : $p;
    }

    /**
     * Purposes whose tokens were signed with the encryption key itself until 2026-12-22 and may still
     * be in use: Sonos sign-ins last 5 years. The callers check what such a token is for.
     */
    private const OLD_TOKENS = ['sonos-session', 'sonos-stream', 'cover'];

    /** Keyed hash (32 bytes) for one purpose. The old name stays in it: a new one would end every Sonos sign-in. */
    public static function mac(string $purpose, string $data): string
    {
        return hash_hmac('sha256', $data, hash_hkdf('sha256', self::key(), 32, "trackstack:$purpose"), true);
    }

    /** Signed, expiring token for one purpose. */
    public static function sign(string $purpose, array $data, int $ttl): string
    {
        $data['exp'] = time() + $ttl;
        $json = json_encode($data, JSON_THROW_ON_ERROR);
        $mac = self::mac($purpose, $json);
        return sodium_bin2base64($mac . $json, SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING);
    }

    public static function verify(string $purpose, string $token): ?array
    {
        try {
            $raw = sodium_base642bin($token, SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING);
        } catch (\SodiumException) {
            return null;
        }
        if (strlen($raw) <= SODIUM_CRYPTO_AUTH_BYTES) {
            return null;
        }
        $mac = substr($raw, 0, SODIUM_CRYPTO_AUTH_BYTES);
        $json = substr($raw, SODIUM_CRYPTO_AUTH_BYTES);
        if (!hash_equals(self::mac($purpose, $json), $mac)
            && !(in_array($purpose, self::OLD_TOKENS, true) && sodium_crypto_auth_verify($mac, $json, self::key()))) {
            return null;
        }
        $data = json_decode($json, true);
        return is_array($data) && ($data['exp'] ?? 0) >= time() ? $data : null;
    }

    /** Random string from an unambiguous alphabet (no 0/O/1/l/I). */
    public static function randomString(int $len): string
    {
        $alphabet = 'abcdefghjkmnpqrstuvwxyzABCDEFGHJKMNPQRSTUVWXYZ23456789';
        $out = '';
        for ($i = 0; $i < $len; $i++) {
            $out .= $alphabet[random_int(0, strlen($alphabet) - 1)];
        }
        return $out;
    }
}
