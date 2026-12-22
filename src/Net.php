<?php
declare(strict_types=1);

namespace Laf;

final class Net
{
    /**
     * The visitor's address: the machine connecting to us, or behind a proxy listed in
     * 'trusted_proxies' the address that proxy reports in X-Forwarded-For.
     */
    public static function clientIp(): string
    {
        if (PHP_SAPI === 'cli') {
            return 'cli';
        }
        return self::resolveClient((string) ($_SERVER['REMOTE_ADDR'] ?? ''), (string) ($_SERVER['HTTP_X_FORWARDED_FOR'] ?? ''),
            array_map('strval', (array) Config::get('trusted_proxies', [])));
    }

    /**
     * Each proxy appends the address it saw, and anyone can send the header, so it is read from
     * the right and only for as long as the machine that wrote each entry is a trusted proxy.
     * @param list<string> $trusted addresses or CIDR ranges
     */
    public static function resolveClient(string $remote, string $forwardedFor, array $trusted): string
    {
        $ip = self::normalise($remote) ?? $remote;
        $hops = $forwardedFor === '' ? [] : explode(',', $forwardedFor);
        while ($hops && self::inRanges($ip, $trusted)) {
            $next = self::normalise(array_pop($hops));
            if ($next === null) {
                break;   // not an address: keep the proxy that sent it
            }
            $ip = $next;
        }
        return $ip;
    }

    /** The address of a proxy nobody listed in 'trusted_proxies', or null. For the admin's warning. */
    public static function unlistedProxy(): ?string
    {
        $ip = self::clientIp();
        return ($_SERVER['HTTP_X_FORWARDED_FOR'] ?? '') !== '' && $ip === self::normalise((string) ($_SERVER['REMOTE_ADDR'] ?? ''))
            && filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false
            && !self::inRanges($ip, array_map('strval', (array) Config::get('trusted_proxies', []))) ? $ip : null;
    }

    /** One spelling per address: no port or brackets, IPv4-mapped IPv6 as IPv4. Null if it isn't one. */
    private static function normalise(string $ip): ?string
    {
        $ip = trim($ip);
        if (preg_match('/^\[(.+)\](:\d+)?$/', $ip, $m) || preg_match('/^([\d.]+):\d+$/', $ip, $m)) {
            $ip = $m[1];
        }
        $bin = @inet_pton($ip);
        if ($bin === false) {
            return null;
        }
        if (strlen($bin) === 16 && str_starts_with($bin, str_repeat("\0", 10) . "\xff\xff")) {
            $bin = substr($bin, 12);
        }
        return inet_ntop($bin) ?: null;
    }

    /** @param list<string> $ranges */
    private static function inRanges(string $ip, array $ranges): bool
    {
        $bin = @inet_pton($ip);
        foreach ($bin === false ? [] : $ranges as $range) {
            [$net, $bits] = explode('/', trim($range), 2) + [1 => null];
            $net = @inet_pton($net);
            if ($net === false || strlen($net) !== strlen($bin)) {
                continue;
            }
            $max = strlen($net) * 8;
            if ($bits !== null && (!ctype_digit($bits) || (int) $bits > $max)) {
                continue;   // a mistyped range trusts nobody
            }
            $bits = $bits === null ? $max : (int) $bits;
            $bytes = intdiv($bits, 8);
            $mask = 0xff00 >> ($bits % 8) & 0xff;
            if (substr($bin, 0, $bytes) === substr($net, 0, $bytes)
                && ($bits % 8 === 0 || (ord($bin[$bytes]) & $mask) === (ord($net[$bytes]) & $mask))) {
                return true;
            }
        }
        return false;
    }

    /** Lockout key: the IPv4 address, or the IPv6 /64 (one site/host can rotate within it). */
    public static function clientNet(): string
    {
        return self::net(self::clientIp());
    }

    public static function net(string $ip): string
    {
        if (str_contains($ip, ':') && ($bin = @inet_pton($ip)) !== false) {
            return inet_ntop(substr($bin, 0, 8) . str_repeat("\0", 8)) . '/64';
        }
        return $ip;
    }

    public static function userAgent(): string
    {
        return mb_substr((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 255);
    }

    public static function isHttps(): bool
    {
        return str_starts_with((string) Config::get('base_url', ''), 'https://');
    }
}
