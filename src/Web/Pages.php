<?php
declare(strict_types=1);

namespace Laf\Web;

use Laf\Auth\Session;
use Laf\Http\Response;

/** Library page controllers (home lists, Index, folders). */
final class Pages
{
    public const PER_PAGE = 40;

    /** URL slug => label, in Subsonic's tab order. */
    public const HOME_TABS = [
        'random' => 'Random',
        'recently-added' => 'Recently added',
        'starred' => 'Starred',
        'most-played' => 'Most played',
        'recently-played' => 'Recently played',
        'a-z' => 'A–Z',
        'by-artist' => 'By artist',
    ];

    public static function home(string $type, int $page): Response
    {
        $uid = (int) Session::current()['user_id'];
        $albums = Library::albumList($type, $uid, self::PER_PAGE + 1, ($page - 1) * self::PER_PAGE);
        $more = count($albums) > self::PER_PAGE;
        $cur = Library::current($uid);
        return Page::render('page_home', [
            // Additional libraries: a Browse tab to the plain song list (folder view), e.g. a flat one.
            'browseUrl' => $cur !== null && $cur['kind'] === 'extra' ? '/lib/' . $cur['slug'] . '/folders' : null,
            'type' => $type, 'page' => $page, 'more' => $more && $type !== 'random',
            'albums' => array_slice($albums, 0, self::PER_PAGE),
        ], 'Home', 'home');
    }

    public static function index(?string $letter = null): Response
    {
        $idx = Library::index((int) Session::current()['user_id']);
        if ($letter !== null) {
            $letter = strtoupper($letter) === 'NUM' ? '#' : strtoupper($letter);
            if (!isset($idx[$letter])) {
                return Response::notFound();
            }
        }
        $cur = Library::current((int) Session::current()['user_id']);
        $extra = $cur !== null && $cur['kind'] === 'extra' ? ['libName' => $cur['name'], 'libSlug' => Library::hasFolders($cur) ? $cur['slug'] : null] : [];
        return Page::render('page_index', ['idx' => $idx, 'letter' => $letter] + $extra, 'Index', 'index');
    }

    /** A folder page; $lib set for an additional library's folder view (/lib/<lib>/folders/...). */
    /** The user's folder-view sort (personal setting 'folder_sort'). */
    public static function folderSort(): string
    {
        $v = (string) (Page::settings(Session::current())['folder_sort'] ?? 'file');
        return isset(Library::FOLDER_SORTS[$v]) ? $v : 'file';
    }

    public const FOLDER_PAGE = 200;   // songs per page in big folders

    public static function folder(string $path, ?array $lib = null, int $page = 1): Response
    {
        $uid = (int) Session::current()['user_id'];
        $path = trim($path, '/');
        $hit = Library::folderByUrl($path, $uid);
        if (isset($hit['redirect'])) {
            return Response::redirect($hit['redirect'], 301);
        }
        if (!isset($hit['folder'])) {
            return Response::notFound();
        }
        $f = $hit['folder'];
        // /lib/<lib>/folders/... shows only that library's folders; main URLs only main folders.
        $owner = \Laf\Libraries::ofFolder((int) $f['music_folder_id']);
        if ($lib !== null ? ($owner['id'] ?? null) !== $lib['id'] : ($owner['kind'] ?? 'main') === 'extra') {
            return Response::notFound();
        }
        // Breadcrumb roots and the root folder's display name.
        $multi = $lib !== null && count($lib['mf_ids']) > 1;
        $rootName = $lib === null ? 'Music' : ($multi ? basename((string) \Laf\Db::value('SELECT path FROM music_folder WHERE id = ?', [$f['music_folder_id']])) : $lib['name']);
        $head = $lib === null ? [['Music', '/index']] : [[$lib['name'], '/lib/' . $lib['slug']], ['Folders', '/lib/' . $lib['slug'] . '/folders']];
        $total = $lib !== null ? (int) \Laf\Db::value('SELECT COUNT(*) FROM track WHERE folder_id = ? AND present = 1', [$f['id']]) : 0;
        if ($lib !== null && $page > 1 && ($page - 1) * self::FOLDER_PAGE >= $total) {
            return Response::notFound();
        }
        $tracks = $lib !== null
            ? Library::tracks((int) $f['id'], $uid, $sort = self::folderSort(), self::FOLDER_PAGE, ($page - 1) * self::FOLDER_PAGE)
            : Library::tracks((int) $f['id'], $uid);
        $album = $tracks ? Library::album((int) $f['id']) : null;
        $sha = Library::coverSha($f['cover_id'] === null ? null : (int) $f['cover_id']);
        $crumbs = Library::crumbs($f);
        $parent = $crumbs ? end($crumbs) : null;
        return Page::render('page_folder', [
            'f' => $f, 'crumbs' => $crumbs, 'crumbHead' => $head, 'pageNo' => $page, 'pageTotal' => $total, 'perPage' => self::FOLDER_PAGE, 'folderSort' => $lib !== null ? ($sort ?? 'file') : null, 'rootName' => $rootName, 'extraLib' => $lib, 'children' => Library::children((int) $f['id']), 'tracks' => $tracks,
            'album' => $album, 'sha' => $sha,
            'folderStarred' => (bool) \Laf\Db::value("SELECT 1 FROM star WHERE user_id = ? AND kind = 'folder' AND ref_id = ?", [$uid, $f['id']]),
            'artistSha' => $f['artist_image_id'] ? Library::coverSha((int) $f['artist_image_id']) : ($parent && $parent['id'] ? Library::coverSha((int) (\Laf\Db::value('SELECT artist_image_id FROM folder WHERE id = ?', [$parent['id']]) ?? 0)) : null),
            'plays' => $tracks ? Library::folderPlays((int) $f['id'], $uid) : null,
            'player' => Library::playerTracks($tracks, $sha, $f),
            'canShare' => Shares::canShare(Session::current()),
            'siblings' => ($tracks && $parent && $parent['parent_id'] !== null) ? array_values(array_filter(Library::children((int) $parent['id']), static fn ($c) => (int) $c['id'] !== (int) $f['id'])) : [],
        ], $f['parent_id'] === null ? $rootName : (string) $f['name'], $lib === null ? 'folder' : 'index');
    }

    /**
     * Additional libraries, browsed by tags: /lib/<lib> (artists), /lib/<lib>/<artist>,
     * /lib/<lib>/<artist>/<album>.
     */
    public static function lib(string $rest): Response
    {
        $uid = (int) Session::current()['user_id'];
        $parts = explode('/', trim($rest, '/'));
        $lib = Library::extraBySlug($uid, $parts[0] ?? '');
        if ($lib !== null && ($parts[1] ?? null) === 'folders') {
            // Folder view: the library's real folders, like a file system.
            if (count($parts) === 2 && count($lib['mf_ids']) > 1) {
                $roots = \Laf\Db::all('SELECT f.id, f.url_path, f.cover_id, cv.sha1, m.path FROM folder f JOIN music_folder m ON m.id = f.music_folder_id LEFT JOIN cover cv ON cv.id = f.cover_id
                                                WHERE f.parent_id IS NULL AND f.music_folder_id IN (' . implode(',', $lib['mf_ids']) . ') AND f.present = 1 ORDER BY m.sort_order');
                return Page::render('page_lib_roots', ['lib' => $lib, 'roots' => $roots], $lib['name'] . ' folders', 'index');
            }
            // Big flat folders (thousands of files) are paged: …/folders/<path>/~2 (slugs never contain ~).
            $page = 1;
            if (preg_match('#^(.*?)/~(\d{1,5})$#', trim($rest, '/'), $m)) {
                [$rest, $page] = [$m[1], max(1, (int) $m[2])];
            }
            return self::folder('lib/' . trim($rest, '/'), $lib, $page);
        }
        if ($lib === null || count($parts) > 3) {
            return Response::notFound();
        }
        if (count($parts) === 1) {
            return Page::render('page_index', ['idx' => Library::index($uid, $lib), 'letter' => null, 'libName' => $lib['name'], 'libSlug' => Library::hasFolders($lib) ? $lib['slug'] : null], $lib['name'], 'index');
        }
        $artist = Library::libArtist($lib['id'], $parts[1]);
        if ($artist === null) {
            return Response::notFound();
        }
        $albums = Library::libAlbums((int) $artist['id']);
        if (count($parts) === 2) {
            return Page::render('page_lib_artist', ['lib' => $lib, 'artist' => $artist, 'albums' => $albums], (string) $artist['name'], 'index');
        }
        $album = Library::libAlbum($lib['id'], (int) $artist['id'], $parts[2]);
        if ($album === null) {
            return Response::notFound();
        }
        $rows = Library::libTracks((int) $album['id'], $uid, $lib['mf_ids']);
        return Page::render('page_lib_album', [
            'lib' => $lib, 'artist' => $artist, 'album' => $album, 'rows' => $rows,
            'multiDisc' => count(array_unique(array_filter(array_column($rows, 'disc_no')))) > 1,
            'others' => array_values(array_filter($albums, static fn ($a) => (int) $a['id'] !== (int) $album['id'])),
            'canShare' => Shares::canShare(Session::current()),
            'player' => Library::playerTracksFromRows($rows),
        ], (string) $album['name'], 'index');
    }

    public static function search(string $q): Response
    {
        $uid = (int) Session::current()['user_id'];
        $q = trim(mb_substr($q, 0, 200));
        $r = $q === '' ? ['folders' => [], 'albums' => [], 'songs' => []] : Library::search($q, $uid);
        return Page::render('page_search', $r + ['q' => $q, 'player' => Library::playerTracksFromRows($r['songs'])], "Search: $q", '');
    }

    public static function starred(): Response
    {
        $uid = (int) Session::current()['user_id'];
        $r = Library::starred($uid);
        return Page::render('page_starred', $r + ['player' => Library::playerTracksFromRows($r['songs'])], 'Starred', 'starred');
    }

    public static function playing(): Response
    {
        return Page::render('page_playing', ['rows' => Library::nowPlaying((int) Session::current()['user_id'])], 'Playing', 'playing');
    }

    public static function playlists(): Response
    {
        return Page::render('page_playlists', ['lists' => Playlists::visible((int) Session::current()['user_id'])], 'Playlists', 'playlists');
    }

    public static function playlist(int $id): Response
    {
        $s = Session::current();
        $p = Playlists::get($id, (int) $s['user_id']);
        if (!$p) {
            return Response::notFound();
        }
        $rows = Playlists::tracks($id, (int) $s['user_id']);
        return Page::render('page_playlist', ['p' => $p, 'rows' => $rows, 'canEdit' => Playlists::canEdit($p, $s), 'canShare' => Shares::canShare($s),
            'player' => Library::playerTracksFromRows($rows)], (string) $p['name'], 'playlists');
    }
}
