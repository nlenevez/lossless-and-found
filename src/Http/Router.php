<?php
declare(strict_types=1);

namespace Laf\Http;

/**
 * Path-only routing. Patterns use {name} for one segment and {name*} for the
 * rest of the path (e.g. folder slug paths of any depth).
 */
final class Router
{
    /** @var list<array{string,string,string,callable}> */
    private array $routes = [];

    public function get(string $pattern, callable $handler): void
    {
        $this->add('GET', $pattern, $handler);
    }

    public function post(string $pattern, callable $handler): void
    {
        $this->add('POST', $pattern, $handler);
    }

    public function add(string $method, string $pattern, callable $handler): void
    {
        $regex = preg_replace_callback('/\{(\w+)(\*?)\}/', static function (array $m): string {
            return $m[2] === '*' ? "(?P<{$m[1]}>.+)" : "(?P<{$m[1]}>[^/]+)";
        }, rtrim($pattern, '/') ?: '/');
        $this->routes[] = [$method, $pattern, '#^' . $regex . '/?$#u', $handler];
    }

    /** @return array{callable, array<string,string>}|null */
    public function match(string $method, string $path): ?array
    {
        $path = '/' . trim($path, '/');
        foreach ($this->routes as [$m, , $regex, $handler]) {
            if ($m !== $method && !($method === 'HEAD' && $m === 'GET')) {
                continue;
            }
            if (preg_match($regex, $path, $mm)) {
                $params = [];
                foreach ($mm as $k => $v) {
                    if (is_string($k)) {
                        $params[$k] = rawurldecode($v);
                    }
                }
                return [$handler, $params];
            }
        }
        return null;
    }
}
