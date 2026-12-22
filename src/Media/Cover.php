<?php
declare(strict_types=1);

namespace Laf\Media;

use Laf\Config;
use Laf\Db;
use Laf\Http\Response;
use Laf\Scan\Covers;

/** Cover art: pre-generated sizes under var/covers, sent by nginx (/_covers/). */
final class Cover
{
    /**
     * @param ?int   $coverId cover.id (folder.cover_id, album.cover_id, artist.image_cover_id)
     * @param ?int   $size    requested edge in px; the smallest stored size >= it (80/160/300/600), else orig
     * @param ?array $user    when given, the cover must belong to a music folder the user can see
     * @throws MediaException not found
     */
    public static function serve(?int $coverId, ?int $size, ?array $user = null, bool $web = false): Response
    {
        if ($coverId === null || $coverId <= 0) {
            throw MediaException::notFound('No cover art');
        }
        $sha1 = $user === null
            ? Db::value('SELECT sha1 FROM cover WHERE id = ?', [$coverId])
            : Db::value('SELECT c.sha1 FROM cover c JOIN user_folder uf ON uf.music_folder_id = c.music_folder_id AND uf.user_id = ? JOIN music_folder mf ON mf.id = c.music_folder_id WHERE c.id = ?'
                . ($web ? '' : " AND mf.kind = 'main'"), [(int) $user['id'], $coverId]);
        if (!is_string($sha1) || !preg_match('/^[0-9a-f]{40}$/', $sha1)) {
            throw MediaException::notFound('No cover art');
        }
        $uri = rtrim((string) Config::get('accel.covers_prefix', '/_covers/'), '/') . '/' . Covers::relPath($sha1, $size);
        // The sha1 is in the stored path, so a given cover id's bytes never change.
        return Response::accel($uri, 'image/jpeg', ['Cache-Control' => 'public, max-age=31536000, immutable']);
    }
}
