<?php
declare(strict_types=1);

namespace Laf\Api;

use Laf\Http\Response;

/**
 * Subsonic response encoding, XML / JSON / JSONP, from one PHP structure:
 *  - scalar value      → attribute (bool → "true"/"false" in XML); null is left out
 *  - assoc array       → one child element
 *  - list of arrays    → repeated child elements (JSON array); an empty list is left out
 *  - list of scalars   → repeated text elements (<folder>0</folder>; JSON array)
 *  - '#text'           → element text (JSON "value")
 *  - '=name' => string → a text child element <name>string</name> (JSON "name": "string")
 */
final class Output
{
    public const VERSION = '1.16.1';
    public const NS = 'http://subsonic.org/restapi';

    public static function ok(array $payload, Request $req): Response
    {
        foreach ($payload as $k => $v) {
            if ($v === []) {
                $payload[$k] = new \stdClass();   // an empty element, e.g. <lyrics/> / "lyrics": {}
            }
        }
        return self::encode(['status' => 'ok'] + self::head() + $payload, $req);
    }

    public static function error(int $code, string $message, Request $req, int $http = 200): Response
    {
        $r = self::encode(['status' => 'failed'] + self::head() + ['error' => ['code' => $code, 'message' => $message]], $req);
        $r->status = $http;
        return $r;
    }

    private static function head(): array
    {
        return ['version' => self::VERSION, 'type' => 'laf', 'serverVersion' => \Laf\Version::get(), 'openSubsonic' => true];
    }

    private static function encode(array $root, Request $req): Response
    {
        $f = $req->format();
        if ($f === 'json' || $f === 'jsonp') {
            $json = json_encode(['subsonic-response' => self::json($root)], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PRESERVE_ZERO_FRACTION);
            $cb = (string) $req->get('callback', '');
            if ($f === 'jsonp' && preg_match('/^[A-Za-z_$][\w$.]{0,63}$/', $cb)) {
                return new Response("$cb($json);", 200, ['Content-Type' => 'application/javascript; charset=utf-8']);
            }
            return new Response((string) $json, 200, ['Content-Type' => 'application/json; charset=utf-8']);
        }
        $x = '<?xml version="1.0" encoding="UTF-8"?>' . "\n" . self::xml('subsonic-response', ['xmlns' => self::NS] + $root);
        return new Response($x, 200, ['Content-Type' => 'text/xml; charset=utf-8']);
    }

    private static function json(array $node): array|\stdClass
    {
        $out = [];
        foreach ($node as $k => $v) {
            if ($v === null) {
                continue;
            }
            if (!is_array($v)) {
                $out[$k === '#text' ? 'value' : ltrim((string) $k, '=')] = $v;
            } elseif (array_is_list($v)) {
                if ($v === []) {
                    continue;
                }
                $out[$k] = array_map(static fn ($c) => is_array($c) ? self::json($c) : $c, $v);
            } else {
                $out[$k] = self::json($v);
            }
        }
        return $out === [] ? new \stdClass() : $out;
    }

    private static function xml(string $name, array $node): string
    {
        $attrs = '';
        $children = '';
        $text = '';
        foreach ($node as $k => $v) {
            if ($v === null) {
                continue;
            }
            if ($v instanceof \stdClass) {
                $children .= "<$k/>";
            } elseif ($k === '#text') {
                $text = self::esc((string) $v);
            } elseif (is_string($k) && str_starts_with($k, '=')) {
                $n = substr($k, 1);
                $children .= "<$n>" . self::esc((string) $v) . "</$n>";
            } elseif (!is_array($v)) {
                $attrs .= ' ' . $k . '="' . self::esc(is_bool($v) ? ($v ? 'true' : 'false') : (string) $v) . '"';
            } elseif (array_is_list($v)) {
                foreach ($v as $c) {
                    $children .= is_array($c) ? self::xml($k, $c) : "<$k>" . self::esc(is_bool($c) ? ($c ? 'true' : 'false') : (string) $c) . "</$k>";
                }
            } else {
                $children .= self::xml($k, $v);
            }
        }
        return $children === '' && $text === '' ? "<$name$attrs/>" : "<$name$attrs>$text$children</$name>";
    }

    private static function esc(string $s): string
    {
        $s = mb_scrub($s, 'UTF-8');
        $s = preg_replace('/[^\x{9}\x{A}\x{D}\x{20}-\x{D7FF}\x{E000}-\x{FFFD}\x{10000}-\x{10FFFF}]/u', '', $s) ?? '';
        return htmlspecialchars($s, ENT_XML1 | ENT_QUOTES, 'UTF-8');
    }
}
