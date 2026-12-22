<?php
declare(strict_types=1);

namespace Laf\Api;

/**
 * Subsonic request parameters from the query string and, for POST (OpenSubsonic
 * formPost), the form body. Parsed by hand because Subsonic repeats keys
 * (id=1&id=2), which $_GET collapses.
 */
final class Request
{
    /** @var array<string, list<string>> */
    private array $p = [];

    public function __construct(?string $query = null, ?string $body = null)
    {
        $query ??= (string) ($_SERVER['QUERY_STRING'] ?? '');
        if ($body === null && ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST'
            && str_starts_with(strtolower((string) ($_SERVER['CONTENT_TYPE'] ?? '')), 'application/x-www-form-urlencoded')) {
            $body = (string) file_get_contents('php://input', false, null, 0, 1 << 20);
        }
        foreach ([$query, (string) $body] as $src) {
            foreach (explode('&', $src) as $pair) {
                if ($pair === '' || count($this->p) > 2000) {
                    continue;
                }
                [$k, $v] = array_pad(explode('=', $pair, 2), 2, '');
                $this->p[urldecode($k)][] = urldecode($v);
            }
        }
    }

    public function get(string $k, ?string $default = null): ?string
    {
        return $this->p[$k][0] ?? $default;
    }

    public function has(string $k): bool
    {
        return isset($this->p[$k]);
    }

    /** @return list<string> */
    public function all(string $k): array
    {
        return array_values(array_filter($this->p[$k] ?? [], static fn ($v) => $v !== ''));
    }

    public function require(string $k): string
    {
        $v = $this->get($k);
        if ($v === null || $v === '') {
            throw new ApiError(ApiError::MISSING, "Required parameter is missing: $k");
        }
        return $v;
    }

    public function int(string $k, int $default = 0, ?int $min = null, ?int $max = null): int
    {
        $v = $this->get($k);
        $n = $v !== null && preg_match('/^-?\d{1,18}$/', trim($v)) ? (int) trim($v) : $default;
        if ($min !== null) {
            $n = max($min, $n);
        }
        return $max !== null ? min($max, $n) : $n;
    }

    public function bool(string $k, bool $default = false): bool
    {
        $v = $this->get($k);
        return $v === null ? $default : in_array(strtolower($v), ['true', '1', 'yes'], true);
    }

    public function format(): string
    {
        $f = strtolower((string) $this->get('f', 'xml'));
        return in_array($f, ['json', 'jsonp'], true) ? $f : 'xml';
    }
}
