<?php
declare(strict_types=1);

namespace Laf\Web;

use Laf\Audit;
use Laf\Auth\Session;
use Laf\Config;
use Laf\Db;
use Laf\Http\Response;
use Laf\Http\View;

/**
 * Settings → Library health: what needs fixing in the files, grouped by
 * folder, filterable by check, with the NAS path to go and fix it.
 */
final class HealthPage
{
    public const PER_PAGE = 50;

    /** check_name => [url slug, label, what to do]. Order = display order. */
    public const CHECKS = [
        'empty_folder'            => ['empty-folders', 'Empty folders', 'Delete the folder'],
        'extra_artwork'           => ['extra-artwork', 'Extra artwork', 'Keep only the front cover'],
        'album_folder_name'       => ['album-folder-names', 'Album folder names', 'Rename to "Album (YYYY) [FORMAT]"'],
        'track_file_name'         => ['track-file-names', 'Track file names', 'Rename to "NN - Artist - Title.ext"'],
        'track_numbering'         => ['track-numbering', 'Track numbering', '2 digits single-disc, 3 multi-disc'],
        'file_artist_vs_tag'      => ['filename-artist-vs-tag', 'Filename artist ≠ tag', 'Fix the filename or the tag'],
        'file_title_vs_tag'       => ['filename-title-vs-tag', 'Filename title ≠ tag', 'Fix the filename or the tag'],
        'file_disc_vs_tag'        => ['filename-disc-vs-tag', 'Filename disc ≠ tag', 'Fix the filename or the disc tag'],
        'track_no_filename_vs_tag'=> ['filename-number-vs-tag', 'Filename number ≠ tag', 'Fix the filename or the track tag'],
        'artist_folder_vs_tag'    => ['artist-folder-vs-tag', 'Artist folder ≠ tag', 'Fix the folder or the album-artist tag'],
        'album_folder_vs_tag'     => ['album-folder-vs-tag', 'Album folder ≠ tag', 'Fix the folder or the album tag'],
        'year_folder_vs_tag'      => ['year-folder-vs-tag', 'Year folder ≠ tag', 'Fix the folder or the date tag'],
        'format_folder_vs_files'  => ['format-vs-files', '[FORMAT] ≠ files', 'Fix the folder name'],
        'mixed_album_artist'      => ['mixed-album-artist', 'Mixed album artists', 'Make the album-artist tag consistent'],
        'duplicate_track_no'      => ['duplicate-track-numbers', 'Duplicate track numbers', 'Fix the track tags'],
        'missing_tags'            => ['missing-tags', 'Missing tags', 'Add title/artist/album/track'],
        'missing_art'             => ['missing-art', 'No cover art', 'Add cover.jpg'],
        'unreadable'              => ['unreadable', 'Unreadable files', 'Re-rip or replace'],
        'audio_outside_album'     => ['audio-outside-album', 'Audio outside an album', 'Move into an album folder'],
        'possible_collection'     => ['possible-collections', 'Possible collection folders', 'Add to collection_folders, or ignore'],
    ];

    public static function slugToCheck(?string $slug): ?string
    {
        foreach (self::CHECKS as $check => [$s]) {
            if ($s === $slug) {
                return $check;
            }
        }
        return null;
    }

    public static function show(?string $slug, int $page, bool $showIgnored): Response
    {
        if (!self::isAdmin()) {
            return Response::html('<h1>Admins only</h1>', 403);
        }
        $check = self::slugToCheck($slug);
        if ($slug !== null && $check === null) {
            return Response::notFound();
        }
        $counts = [];
        foreach (Db::all('SELECT check_name, SUM(ignored = 0) open, SUM(ignored = 1) ign FROM health_issue GROUP BY check_name') as $r) {
            $counts[$r['check_name']] = ['open' => (int) $r['open'], 'ignored' => (int) $r['ign']];
        }
        $where = 'f.present = 1 AND ' . ($showIgnored ? 'h.ignored = 1' : 'h.ignored = 0') . ($check ? ' AND h.check_name = ?' : '');
        $args = $check ? [$check] : [];
        $totalFolders = (int) Db::value("SELECT COUNT(DISTINCT h.folder_id) FROM health_issue h JOIN folder f ON f.id = h.folder_id WHERE $where", $args);
        $pages = max(1, (int) ceil($totalFolders / self::PER_PAGE));
        $page = min(max(1, $page), $pages);
        // Page over folders (sorted by path), then fetch their issues.
        $folderIds = array_column(Db::all("SELECT h.folder_id, MIN(f.path) p FROM health_issue h JOIN folder f ON f.id = h.folder_id WHERE $where GROUP BY h.folder_id ORDER BY p LIMIT " . self::PER_PAGE . ' OFFSET ' . (($page - 1) * self::PER_PAGE), $args), 'folder_id');
        $groups = [];
        if ($folderIds) {
            $in = implode(',', array_fill(0, count($folderIds), '?'));
            $rows = Db::all("SELECT h.id, h.folder_id, h.check_name, h.path_value, h.tag_value, h.ignored, h.first_seen, t.filename, f.path, f.url_path, f.music_folder_id
                             FROM health_issue h JOIN folder f ON f.id = h.folder_id LEFT JOIN track t ON t.id = h.track_id
                             WHERE $where AND h.folder_id IN ($in) ORDER BY f.path, t.sort_key, h.check_name", array_merge($args, $folderIds));
            foreach ($rows as $r) {
                $groups[(int) $r['folder_id']]['folder'] ??= $r;
                $groups[(int) $r['folder_id']]['issues'][] = $r;
            }
            uasort($groups, static fn ($a, $b) => strcmp($a['folder']['path'], $b['folder']['path']));
        }
        $lastScan = Db::one("SELECT finished_at, outcome FROM scan_run WHERE outcome <> 'running' ORDER BY id DESC LIMIT 1");
        return \Laf\Web\Page::settingsPage('settings_health', [
            's' => Session::current(), 'check' => $check, 'slug' => $slug, 'page' => $page, 'pages' => $pages,
            'counts' => $counts, 'groups' => $groups, 'totalFolders' => $totalFolders, 'showIgnored' => $showIgnored,
            'lastScan' => $lastScan,
        ]);
    }

    public static function setIgnored(int $issueId, bool $ignored): Response
    {
        if (!self::isAdmin()) {
            return Response::html('<h1>Admins only</h1>', 403);
        }
        Db::run('UPDATE health_issue SET ignored = ? WHERE id = ?', [$ignored ? 1 : 0, $issueId]);
        Audit::log($ignored ? 'health_ignored' : 'health_unignored', (int) Session::current()['user_id'], ['issue' => $issueId]);
        $back = (string) ($_POST['back'] ?? '/settings/health');
        return Response::redirect(str_starts_with($back, '/settings/health') ? $back : '/settings/health');
    }

    public static function csv(): Response
    {
        if (!self::isAdmin()) {
            return Response::html('<h1>Admins only</h1>', 403);
        }
        $out = fopen('php://temp', 'w+');
        fwrite($out, "\xEF\xBB\xBF");   // UTF-8 BOM: Excel otherwise mangles non-ASCII names
        // 'command': a suggested PowerShell fix where it is mechanical (HealthFix); review before running.
        fputcsv($out, ['issue', 'what to do', 'folder', 'nas_path', 'file', 'found (path)', 'found (tags)', 'first_seen_utc', 'command', 'command note'], escape: '');
        $fix = new HealthFix();
        foreach (Db::all('SELECT h.check_name, h.path_value, h.tag_value, h.first_seen, h.folder_id, t.filename, t.artist, t.title, t.track_no, t.disc_no,
                                 f.path, f.name, f.music_folder_id, p.name AS parent_name
                          FROM health_issue h JOIN folder f ON f.id = h.folder_id LEFT JOIN folder p ON p.id = f.parent_id LEFT JOIN track t ON t.id = h.track_id
                          WHERE h.ignored = 0 AND f.present = 1 ORDER BY h.check_name, f.path, t.sort_key') as $r) {
            [, $label, $todo] = self::CHECKS[$r['check_name']] ?? [null, $r['check_name'], ''];
            $nas = self::nasPath((int) $r['music_folder_id'], (string) $r['path']);
            [$cmd, $note] = $fix->suggest($r, $nas);
            // The command must stay exact, so it can be pasted; every other cell is only read.
            $row = array_map(self::cell(...), [$label, $todo, $r['path'], $nas, $r['filename'] ?? '', $r['path_value'] ?? '', $r['tag_value'] ?? '', $r['first_seen']]);
            fputcsv($out, [...$row, $cmd, self::cell($note)], escape: '');
        }
        rewind($out);
        return new Response((string) stream_get_contents($out), 200, [
            'Content-Type' => 'text/csv; charset=utf-8',
            'Content-Disposition' => 'attachment; filename="laf-health-' . gmdate('Ymd') . '.csv"',
        ]);
    }

    /** Names and tags come from files: a spreadsheet would run one starting with = + - or @ as a formula. */
    private static function cell(?string $v): string
    {
        return preg_match('/^[=+\-@\t\r]/', (string) $v) ? "'$v" : (string) $v;
    }

    /** Where to fix it: config 'library_share_paths' maps a music folder to its NAS path. */
    public static function nasPath(int $musicFolderId, string $relPath): string
    {
        static $names = null;
        $names ??= array_column(Db::all('SELECT id, name FROM music_folder'), 'name', 'id');
        $base = (string) (Config::get('library_share_paths', [])[$names[$musicFolderId] ?? ''] ?? '');
        if ($base === '') {
            return $relPath;
        }
        $sep = str_contains($base, '\\') ? '\\' : '/';
        return rtrim($base, '\\/') . ($relPath === '' ? '' : $sep . str_replace('/', $sep, $relPath));
    }

    private static function isAdmin(): bool
    {
        return (Session::current()['role'] ?? '') === 'admin';
    }
}
