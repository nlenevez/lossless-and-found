<?php
declare(strict_types=1);

namespace Laf\Web;

use Laf\Db;
use Laf\Http\Response;
use Laf\Http\View;
use Laf\Media\MediaException;
use Laf\Media\Stream;

/** Public share-link pages: /share/<token>, its streams and covers. No session involved. */
final class SharePage
{
    /** The share page must not leak its token (Referer) or be indexed. */
    private const HEADERS = ['Referrer-Policy' => 'no-referrer', 'X-Robots-Tag' => 'noindex, nofollow'];

    public static function show(string $token): Response
    {
        $r = Shares::resolve($token);
        if (isset($r['expired'])) {
            return self::message('This link has expired.', 410);
        }
        $rows = $r ? Shares::tracks($r['share'], (int) $r['owner']['id']) : [];
        if (!$r || !$rows) {
            return self::message('This link isn’t valid.', 404);
        }
        Shares::visited((int) $r['share']['id']);
        $base = '/share/' . $token;
        $covers = array_values(array_unique(array_filter(array_column($rows, 'sha1'))));
        $tracks = array_map(static fn ($t) => [
            'title' => (string) $t['title'], 'artist' => (string) ($t['artist'] ?? ''), 'album' => (string) ($t['album'] ?? ''),
            'duration' => (int) $t['duration_s'], 'src' => "$base/stream/" . (int) $t['id'],
            'cover' => $t['sha1'] ? "$base/cover/{$t['sha1']}/300" : null,
        ], $rows);
        $html = View::fetch('share', [
            'title' => (string) $r['share']['title'], 'kind' => (string) $r['share']['kind'], 'tracks' => $tracks,
            'cover' => $covers ? "$base/cover/{$covers[0]}/600" : null,
        ]);
        return new Response($html, 200, ['Content-Type' => 'text/html; charset=utf-8'] + self::HEADERS);
    }

    public static function stream(string $token, string $id): Response
    {
        $r = Shares::resolve($token);
        if (!$r || isset($r['expired']) || !ctype_digit($id)) {
            return Response::notFound();
        }
        $owner = $r['owner'];
        if (!in_array((int) $id, array_map('intval', array_column(Shares::tracks($r['share'], (int) $owner['id']), 'id')), true)) {
            return Response::notFound();
        }
        $track = Stream::track((int) $id, $owner, true);
        if (!$track) {
            return Response::notFound();
        }
        try {
            // As the owner: their caps and per-hour limits apply to everyone using the link.
            return Stream::serve($track, $owner, ['client' => 'web', 'canDownload' => false, 'estimateContentLength' => true]);
        } catch (MediaException $e) {
            return Response::html('<h1>Not available right now</h1>', $e->httpStatus ?? 403);
        }
    }

    public static function cover(string $token, string $sha, string $size): Response
    {
        $r = Shares::resolve($token);
        if (!$r || isset($r['expired']) || !preg_match('/^[0-9a-f]{40}$/', $sha) || !ctype_digit($size)) {
            return Response::notFound();
        }
        if (!in_array($sha, array_column(Shares::tracks($r['share'], (int) $r['owner']['id']), 'sha1'), true)) {
            return Response::notFound();
        }
        $id = Db::value('SELECT id FROM cover WHERE sha1 = ?', [$sha]);
        try {
            return $id ? \Laf\Media\Cover::serve((int) $id, (int) $size) : Response::notFound();
        } catch (MediaException) {
            return Response::notFound();
        }
    }

    private static function message(string $text, int $status): Response
    {
        return new Response(View::fetch('share', ['title' => $text, 'kind' => '', 'tracks' => [], 'cover' => null]), $status,
            ['Content-Type' => 'text/html; charset=utf-8'] + self::HEADERS);
    }
}
