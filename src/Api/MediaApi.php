<?php
declare(strict_types=1);

namespace Laf\Api;

use Laf\Config;
use Laf\Crypto;
use Laf\Db;
use Laf\Http\Response;
use Laf\Media\Cover;
use Laf\Media\Stream;

/** stream, download, getCoverArt, lyrics. Bytes come from src/Media. */
final class MediaApi
{
    private static function canDownload(): bool
    {
        return (bool) (Lib::$user['can_download'] ?? false) && (Lib::$user['scope'] ?? '') === 'stream_download';
    }

    private static function track(Request $r): array
    {
        $id = Lib::parseNum($r->require('id'));
        $t = $id !== null ? Stream::track($id, Lib::$user) : null;
        if (!$t) {
            throw ApiError::notFound('Song not found');
        }
        return $t;
    }

    public static function stream(Request $r): Response
    {
        return Stream::serve(self::track($r), Lib::$user, [
            'format' => $r->get('format'),
            'maxBitRate' => $r->int('maxBitRate', 0, 0),
            'timeOffset' => $r->int('timeOffset', 0, 0),
            'estimateContentLength' => $r->bool('estimateContentLength'),
            'canDownload' => self::canDownload(),
            'client' => 'api',
        ]);
    }

    /** Off by default: error 50 unless the user and app password allow it. */
    public static function download(Request $r): Response
    {
        if (!self::canDownload()) {
            throw ApiError::notAuthorised('Downloads are not enabled for this account');
        }
        return Stream::serve(self::track($r), Lib::$user, ['download' => true, 'canDownload' => true, 'client' => 'api']);
    }

    public static function hls(): never
    {
        throw new ApiError(ApiError::GENERIC, 'HLS is not supported; use stream');
    }

    public static function notFound(): never
    {
        throw ApiError::notFound();
    }

    /** Cover id for any id form a client may send. */
    private static function coverFor(string $raw): ?int
    {
        $raw = trim($raw);
        $v = static fn (mixed $x) => $x === null || $x === false ? null : (int) $x;
        if (preg_match('/^c(\d{1,10})$/', $raw, $m)) {
            return (int) $m[1];
        }
        if (($d = Lib::parseDir($raw)) !== null) {
            $f = Lib::folder($d);
            return $f ? $v($f['cover_id'] ?? $f['artist_image_id']) : null;
        }
        if (preg_match('/^al-(\d{1,10})$/', $raw, $m)) {
            return $v(Lib::albumRows('a.id = ?', [(int) $m[1]])[0]['cover_id'] ?? null);
        }
        if (preg_match('/^ar-(\d{1,10})$/', $raw, $m)) {
            return $v(Lib::artistRows('ar.id = ?', [(int) $m[1]])[0]['image_cover_id'] ?? null);
        }
        if (preg_match('/^pl-(\d{1,10})$/', $raw, $m)) {
            $p = Db::one('SELECT owner_id, visibility FROM playlist WHERE id = ?', [(int) $m[1]]);
            if (!$p || ((int) $p['owner_id'] !== Lib::$uid && $p['visibility'] !== 'shared')) {
                return null;
            }
            return $v(Db::value('SELECT f.cover_id FROM playlist_track pt JOIN track t ON t.id = pt.track_id JOIN folder f ON f.id = t.folder_id
                                 WHERE pt.playlist_id = ? AND f.cover_id IS NOT NULL ORDER BY pt.position LIMIT 1', [(int) $m[1]]));
        }
        if (($n = Lib::parseNum($raw)) !== null) {
            $song = Lib::songsByIds([$n])[0] ?? null;   // some clients send the song id
            return $song && $song['coverArt'] ? (int) substr($song['coverArt'], 1) : null;
        }
        return null;
    }

    public static function coverArt(Request $r): Response
    {
        $size = $r->has('size') ? $r->int('size', 0, 0, 5000) : null;
        return Cover::serve(self::coverFor($r->require('id')), $size ?: null, Lib::$user);
    }

    /** Image URL for get*Info: signed, so clients can fetch it without credentials. */
    public static function signedCoverUrl(int $coverId, int $size): string
    {
        $sig = Crypto::sign('cover', ['cover' => $coverId], 30 * 86400);
        return rtrim((string) Config::get('base_url', ''), '/') . "/rest/getCoverArt.view?id=c$coverId&size=$size&sig=" . rawurlencode($sig);
    }

    public static function signedCover(Request $r): Response
    {
        $c = Crypto::verify('cover', (string) $r->get('sig'));
        if (!$c || !preg_match('/^c(\d{1,10})$/', (string) $r->get('id'), $m) || (int) ($c['cover'] ?? 0) !== (int) $m[1]) {
            throw ApiError::notAuthorised('Bad or expired image link');
        }
        $size = $r->int('size', 0, 0, 5000);
        return Cover::serve((int) $m[1], $size ?: null);
    }

    // --- Lyrics ------------------------------------------------------------

    /** @return list<array{0: ?int, 1: string}> (ms or null, text) per line */
    private static function parseLyrics(string $text): array
    {
        $lines = [];
        $synced = false;
        foreach (preg_split('/\r\n|\r|\n/', $text) ?: [] as $line) {
            if (preg_match('/^\[(ar|ti|al|by|offset|length|re|ve):.*\]$/i', trim($line))) {
                continue;
            }
            if (preg_match_all('/\[(\d{1,3}):(\d{2})(?:[.:](\d{1,3}))?\]/', $line, $m, PREG_SET_ORDER)) {
                $synced = true;
                $body = trim((string) preg_replace('/\[\d{1,3}:\d{2}(?:[.:]\d{1,3})?\]/', '', $line));
                foreach ($m as $t) {
                    $frac = $t[3] ?? '';
                    $ms = ((int) $t[1] * 60 + (int) $t[2]) * 1000 + ($frac === '' ? 0 : (int) str_pad(substr($frac, 0, 3), 3, '0'));
                    $lines[] = [$ms, $body];
                }
            } else {
                $lines[] = [null, rtrim($line)];
            }
        }
        if ($synced) {
            $lines = array_values(array_filter($lines, static fn ($l) => $l[0] !== null));
            usort($lines, static fn ($a, $b) => $a[0] <=> $b[0]);
        }
        return $lines;
    }

    public static function lyrics(Request $r): array
    {
        $artist = trim((string) $r->get('artist', ''));
        $title = trim((string) $r->get('title', ''));
        if ($title === '') {
            return ['lyrics' => []];
        }
        $where = 't.title = ? AND t.lyrics IS NOT NULL AND t.lyrics <> \'\'';
        $params = [$title];
        if ($artist !== '') {
            $where .= ' AND (t.artist = ? OR t.album_artist = ?)';
            array_push($params, $artist, $artist);
        }
        $row = Db::one('SELECT t.artist, t.title, t.lyrics FROM track t JOIN folder f ON f.id = t.folder_id WHERE ' . Lib::songVisible() . " AND $where LIMIT 1", $params);
        if (!$row) {
            return ['lyrics' => []];
        }
        $text = implode("\n", array_column(self::parseLyrics((string) $row['lyrics']), 1));
        return ['lyrics' => ['artist' => $row['artist'], 'title' => $row['title'], '#text' => $text]];
    }

    /** OpenSubsonic songLyrics. */
    public static function lyricsBySongId(Request $r): array
    {
        $id = Lib::parseNum($r->require('id'));
        $row = $id !== null ? Db::one('SELECT t.artist, t.title, t.lyrics FROM track t JOIN folder f ON f.id = t.folder_id WHERE ' . Lib::songVisible() . ' AND t.id = ?', [$id]) : null;
        if (!$row) {
            throw ApiError::notFound('Song not found');
        }
        $list = [];
        if ((string) $row['lyrics'] !== '') {
            $lines = self::parseLyrics((string) $row['lyrics']);
            $synced = $lines !== [] && $lines[0][0] !== null;
            $list[] = [
                'displayArtist' => $row['artist'],
                'displayTitle' => $row['title'],
                'lang' => 'xxx',
                'synced' => $synced,
                'offset' => 0,
                'line' => array_map(static fn ($l) => $synced ? ['start' => $l[0], '#text' => $l[1]] : ['#text' => $l[1]], $lines),
            ];
        }
        return ['lyricsList' => ['structuredLyrics' => $list]];
    }
}
