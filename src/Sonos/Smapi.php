<?php
declare(strict_types=1);

namespace Laf\Sonos;

use Laf\Api\ApiError;
use Laf\Api\Auth;
use Laf\Api\Lib;
use Laf\Audit;
use Laf\Crypto;
use Laf\Http\Response;
use Laf\Media\MediaException;
use Laf\Media\Plays;
use Laf\Media\Stream;

/**
 * Sonos Music API (SMAPI 1.1, SOAP) for Sonos S1 players, registered by hand on a player's
 * http://<player>:1400/customsd.htm page. Authentication policy "Session ID":
 * the Sonos app sends a username and one of the user's APP PASSWORDS to getSessionId; the
 * session id it gets back is a signed token naming that user and app password, checked on
 * every call, so revoking the app password signs the Sonos household out.
 *
 *   POST /ws/sonos                  SOAP endpoint
 *   GET  /sonos/strings.xml         strings table
 *   GET  /sonos/presentationMap.xml search categories
 *   GET  /sonos/stream/{id}.{ext}   signed stream URLs from getMediaURI (players fetch these)
 */
final class Smapi
{
    private const NS = 'http://www.sonos.com/Services/1.1';
    private const SESSION_TTL_S = 5 * 365 * 86400;
    private const MAX_BODY = 262144;
    private const CLIENT = 'sonos';
    private const POLL_S = 300;

    /** Operations that need no session. */
    private const NO_AUTH = ['getSessionId'];

    public static function handle(string $httpMethod): Response
    {
        if ($httpMethod !== 'POST') {
            return new Response("Lossless and Found Sonos endpoint (SMAPI). See the Sonos S1 page in the wiki.\n", 405, ['Content-Type' => 'text/plain; charset=utf-8', 'Allow' => 'POST']);
        }
        $body = (string) file_get_contents('php://input', false, null, 0, self::MAX_BODY + 1);
        try {
            [$op, $args, $sessionId] = self::parse($body);
        } catch (\InvalidArgumentException $e) {
            return self::fault('Client', $e->getMessage());
        }
        try {
            if (\Laf\Config::get('sonos.debug', false)) {
                error_log('laf sonos op=' . $op . ' id=' . mb_substr((string) ($args['id'] ?? ''), 0, 80) . ' term=' . mb_substr((string) ($args['term'] ?? ''), 0, 40));
            }
            if (!in_array($op, self::NO_AUTH, true)) {
                $user = self::session($sessionId);
                if ($user === null) {
                    return self::fault('Client.SessionIdInvalid', 'Session expired or revoked; sign in again in the Sonos app');
                }
                Lib::init($user);
            }
            return match ($op) {
                'getSessionId' => self::getSessionId($args),
                'getLastUpdate' => self::ok($op, ['catalog' => ($u = Catalog::lastUpdate())['catalog'], 'favorites' => $u['favorites'], 'pollInterval' => self::POLL_S]),
                'getMetadata' => self::getMetadata($args),
                'getMediaMetadata' => self::okXml($op, self::trackXml(Catalog::mediaMetadata((string) ($args['id'] ?? '')), false)),
                'getMediaURI' => self::ok($op, Catalog::mediaUri((string) ($args['id'] ?? ''))),
                'search' => self::search($args),
                // Reporting calls: accept and ignore (plays are recorded when the stream starts).
                'reportPlaySeconds', 'reportPlayStatus', 'setPlayedSeconds', 'reportAccountAction' => self::okXml($op, ''),
                default => self::fault('Client.UnsupportedOperation', 'Not supported: ' . mb_substr($op, 0, 60)),
            };
        } catch (ApiError $e) {
            return self::fault($e->subsonicCode === ApiError::NOT_FOUND ? 'Client.ItemNotFound' : 'Server.ServiceUnknownError', $e->getMessage());
        } catch (\Throwable $e) {
            error_log('laf sonos ' . $op . ': ' . $e);
            return self::fault('Server.ServiceUnknownError', 'Internal error');
        }
    }

    /**
     * @return array{0: string, 1: array<string, string>, 2: ?string} operation, arguments, session id
     * @throws \InvalidArgumentException
     */
    public static function parse(string $body): array
    {
        if ($body === '' || strlen($body) > self::MAX_BODY) {
            throw new \InvalidArgumentException('Empty or oversized request');
        }
        // UTF-8 only, as every Sonos sends: in another encoding the DTD check below would miss its words.
        if (!str_starts_with(ltrim(preg_replace('/^\xEF\xBB\xBF/', '', $body) ?? '', " \t\r\n"), '<') || str_contains($body, "\0") || !mb_check_encoding($body, 'UTF-8')
            || (preg_match('/<\?xml[^>]*\bencoding\s*=\s*["\']([^"\']*)/i', $body, $m) && !in_array(strtolower($m[1]), ['utf-8', 'us-ascii'], true))) {
            throw new \InvalidArgumentException('Only UTF-8 is accepted');
        }
        // No DTDs at all: rules out entity expansion and external entities whatever libxml does.
        if (stripos($body, '<!DOCTYPE') !== false || stripos($body, '<!ENTITY') !== false) {
            throw new \InvalidArgumentException('DTDs are not allowed');
        }
        $doc = new \DOMDocument();
        $prev = libxml_use_internal_errors(true);
        $ok = $doc->loadXML($body, LIBXML_NONET | LIBXML_NOBLANKS);
        libxml_clear_errors();
        libxml_use_internal_errors($prev);
        if (!$ok) {
            throw new \InvalidArgumentException('Malformed XML');
        }
        if ($doc->doctype !== null) {
            throw new \InvalidArgumentException('DTDs are not allowed');
        }
        $bodyEl = self::firstChild($doc->documentElement, 'Body');
        $opEl = $bodyEl ? self::firstChild($bodyEl) : null;
        if (!$opEl) {
            throw new \InvalidArgumentException('No SOAP body');
        }
        $args = [];
        foreach ($opEl->childNodes as $n) {
            if ($n instanceof \DOMElement && !isset($args[$n->localName])) {
                $args[$n->localName] = mb_substr(trim($n->textContent), 0, 1000);
            }
        }
        $sid = null;
        $header = self::firstChild($doc->documentElement, 'Header');
        if ($header) {
            foreach ($header->getElementsByTagNameNS('*', 'sessionId') as $n) {
                $sid = trim($n->textContent) ?: null;
                break;
            }
        }
        return [(string) $opEl->localName, $args, $sid];
    }

    private static function firstChild(\DOMElement $el, ?string $localName = null): ?\DOMElement
    {
        foreach ($el->childNodes as $n) {
            if ($n instanceof \DOMElement && ($localName === null || $n->localName === $localName)) {
                return $n;
            }
        }
        return null;
    }

    /** @return ?array user row (+ scope, client, app_password_id) for a valid session */
    public static function session(?string $sessionId): ?array
    {
        $c = $sessionId !== null ? Crypto::verify('sonos-session', $sessionId) : null;
        if (!$c || ($c['p'] ?? '') !== 'sonos-session' || !isset($c['u'], $c['ap'])) {
            return null;
        }
        return Auth::byAppPasswordId((int) $c['u'], (int) $c['ap'], self::CLIENT);
    }

    private static function getSessionId(array $args): Response
    {
        $user = Auth::checkAppPassword((string) ($args['username'] ?? ''), (string) ($args['password'] ?? ''), self::CLIENT);
        if ($user === null) {
            return self::fault('Client.LoginInvalid', 'Wrong username or app password (use an app password from Lossless and Found Settings, not the account password)');
        }
        Audit::log('sonos_session', (int) $user['id'], ['app_password' => $user['app_password_id']]);
        return self::ok('getSessionId', Crypto::sign('sonos-session', ['p' => 'sonos-session', 'u' => (int) $user['id'], 'ap' => $user['app_password_id']], self::SESSION_TTL_S));
    }

    private static function page(array $args): array
    {
        $index = max(0, (int) ($args['index'] ?? 0));
        $count = (int) ($args['count'] ?? 100);
        return [$index, $count < 1 ? 100 : min($count, 200)];
    }

    private static function getMetadata(array $args): Response
    {
        [$index, $count] = self::page($args);
        $recursive = in_array(strtolower((string) ($args['recursive'] ?? '')), ['true', '1'], true);
        $res = Catalog::metadata((string) ($args['id'] ?? 'root'), $index, $count, $recursive);
        return self::okXml('getMetadata', self::listXml($index, $res['items'], $res['total']));
    }

    private static function search(array $args): Response
    {
        [$index, $count] = self::page($args);
        [$items, $more] = Catalog::search((string) ($args['id'] ?? ''), (string) ($args['term'] ?? ''), $index, $count);
        return self::okXml('search', self::listXml($index, $items, $index + count($items) + ($more ? $count : 0)));
    }

    // --- Streams -------------------------------------------------------------

    /** GET /sonos/stream/{id}.{ext}?s=… — the player's request for a getMediaURI URL. */
    public static function stream(string $file, string $httpMethod): Response
    {
        if ($httpMethod !== 'GET' && $httpMethod !== 'HEAD') {
            return new Response('', 405, ['Allow' => 'GET, HEAD']);
        }
        $c = Crypto::verify('sonos-stream', (string) ($_GET['s'] ?? ''));
        if (!preg_match('/^(\d{1,10})\.[a-z0-9]{1,5}$/', $file, $m) || !$c || ($c['p'] ?? '') !== 'sonos-stream' || (int) ($c['st'] ?? 0) !== (int) $m[1]) {
            return new Response("Bad or expired link\n", 403, ['Content-Type' => 'text/plain']);
        }
        $user = Auth::byAppPasswordId((int) ($c['u'] ?? 0), (int) ($c['ap'] ?? 0), self::CLIENT);
        $track = $user ? Stream::track((int) $m[1], $user) : null;
        if (!$track) {
            return new Response("Not found\n", 404, ['Content-Type' => 'text/plain']);
        }
        $target = Stream::transcodedSuffix($track, self::CLIENT);
        if ($httpMethod === 'HEAD' && $target !== null) {
            // Don't start ffmpeg (and take a transcode slot) for a HEAD.
            return new Response('', 200, ['Content-Type' => Stream::FORMATS[$target]['type'], 'Accept-Ranges' => 'none']);
        }
        try {
            $res = Stream::serve($track, $user, ['client' => self::CLIENT, 'canDownload' => false, 'estimateContentLength' => $target === 'mp3']);
        } catch (MediaException $e) {
            return new Response($e->getMessage() . "\n", $e->httpStatus, ['Content-Type' => 'text/plain']);
        }
        // A play starts with a request from byte 0 (seeks come back with a later Range).
        $range = (string) ($_SERVER['HTTP_RANGE'] ?? '');
        if ($httpMethod === 'GET' && ($range === '' || preg_match('/^bytes=0-/', $range))) {
            Plays::record((int) $user['id'], (int) $track['id'], self::CLIENT);
        }
        return $res;
    }

    // --- Static resources ----------------------------------------------------

    public static function strings(): Response
    {
        $s = ['FoldersSearch' => 'Folders'];
        $x = '<?xml version="1.0" encoding="utf-8"?>' . "\n" . '<stringtables xmlns="http://sonos.com/sonosapi"><stringtable rev="1" xml:lang="en-US">';
        foreach ($s as $k => $v) {
            $x .= '<string stringId="' . $k . '">' . htmlspecialchars($v, ENT_XML1) . '</string>';
        }
        return new Response($x . "</stringtable></stringtables>\n", 200, ['Content-Type' => 'text/xml; charset=utf-8', 'Cache-Control' => 'public, max-age=3600']);
    }

    public static function presentationMap(): Response
    {
        $x = '<?xml version="1.0" encoding="utf-8"?>' . "\n"
            . '<Presentation><PresentationMap type="Search"><Match><SearchCategories>'
            . '<Category id="artists" mappedId="artists"/><Category id="albums" mappedId="albums"/><Category id="tracks" mappedId="tracks"/>'
            . '<CustomCategory mappedId="folders" stringId="FoldersSearch"/>'
            . '</SearchCategories></Match></PresentationMap></Presentation>' . "\n";
        return new Response($x, 200, ['Content-Type' => 'text/xml; charset=utf-8', 'Cache-Control' => 'public, max-age=3600']);
    }

    // --- XML -----------------------------------------------------------------

    private static function e(mixed $v): string
    {
        return htmlspecialchars((string) $v, ENT_XML1 | ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    private static function el(string $name, mixed $v): string
    {
        if ($v === null || $v === '') {
            return '';
        }
        if (is_bool($v)) {
            $v = $v ? 'true' : 'false';
        }
        return "<$name>" . self::e($v) . "</$name>";
    }

    private static function listXml(int $index, array $items, int $total): string
    {
        $x = self::el('index', $index) . self::el('count', count($items)) . self::el('total', max($total, $index + count($items)));
        // Collections before tracks: the schema's choice allows either, the app reads both.
        foreach ($items as $it) {
            if ($it['kind'] === 'collection') {
                $x .= self::collectionXml($it);
            }
        }
        foreach ($items as $it) {
            if ($it['kind'] === 'track') {
                $x .= self::trackXml($it);
            }
        }
        return $x;
    }

    private static function collectionXml(array $c): string
    {
        return '<mediaCollection>' . self::el('id', $c['id']) . self::el('itemType', $c['itemType']) . self::el('title', $c['title'])
            . self::el('artist', $c['artist']) . self::el('canPlay', $c['canPlay']) . self::el('canEnumerate', $c['canEnumerate'])
            . self::el('albumArtURI', $c['albumArtURI']) . '</mediaCollection>';
    }

    /** Element order follows the SMAPI 1.1 WSDL (mediaMetadata, trackMetadata sequences). */
    public static function trackXml(array $t, bool $wrap = true): string
    {
        $x = self::el('id', $t['id']) . self::el('itemType', 'track') . self::el('title', $t['title']) . self::el('mimeType', $t['mimeType'])
            . '<trackMetadata>' . self::el('artist', $t['artist']) . self::el('album', $t['album']) . self::el('genre', $t['genre'])
            . self::el('duration', $t['duration']) . self::el('albumArtURI', $t['albumArtURI']) . self::el('trackNumber', $t['trackNumber'])
            . self::el('canPlay', true) . self::el('canSkip', true) . '</trackMetadata>';
        return $wrap ? "<mediaMetadata>$x</mediaMetadata>" : $x;
    }

    private static function envelope(string $inner, int $status = 200): Response
    {
        $x = '<?xml version="1.0" encoding="utf-8"?>' . "\n"
            . '<soap:Envelope xmlns:soap="http://schemas.xmlsoap.org/soap/envelope/"><soap:Body>' . $inner . '</soap:Body></soap:Envelope>' . "\n";
        return new Response($x, $status, ['Content-Type' => 'text/xml; charset=utf-8']);
    }

    /** @param string|array<string, scalar> $result text result, or simple child elements */
    private static function ok(string $op, string|array $result): Response
    {
        $inner = is_array($result) ? implode('', array_map(static fn ($k, $v) => self::el((string) $k, $v), array_keys($result), $result)) : self::e($result);
        return self::okXml($op, $inner);
    }

    private static function okXml(string $op, string $innerXml): Response
    {
        return self::envelope('<' . $op . 'Response xmlns="' . self::NS . '"><' . $op . 'Result>' . $innerXml . '</' . $op . 'Result></' . $op . 'Response>');
    }

    private static function fault(string $code, string $message): Response
    {
        return self::envelope('<soap:Fault><faultcode>' . self::e($code) . '</faultcode><faultstring>' . self::e($message) . '</faultstring></soap:Fault>', 500);
    }
}
