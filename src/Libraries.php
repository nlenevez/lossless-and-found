<?php
declare(strict_types=1);

namespace Laf;

/**
 * Libraries as users see them: a music folder on its own, or several grouped by
 * music_folder.library (one library over several paths, e.g. Misc = MP3 + "MP3 #4").
 * A group's first folder is its primary: its id is the library id (switcher, personal
 * setting, lib_artist/lib_album rows), its slug the /lib/<slug> URL.
 */
final class Libraries
{
    private static ?array $all = null;

    /** @return list<array{id:int, name:string, slug:string, kind:string, mf_ids:list<int>}> enabled, in config order */
    public static function all(): array
    {
        if (self::$all !== null) {
            return self::$all;
        }
        $groups = [];
        foreach (Db::all('SELECT id, name, slug, kind, library FROM music_folder WHERE enabled = 1 ORDER BY sort_order, id') as $r) {
            $key = (string) ($r['library'] ?? $r['name']);
            if (!isset($groups[$key])) {
                $groups[$key] = ['id' => (int) $r['id'], 'name' => $key, 'slug' => (string) $r['slug'], 'kind' => (string) $r['kind'], 'mf_ids' => []];
            }
            $groups[$key]['mf_ids'][] = (int) $r['id'];
        }
        return self::$all = array_values($groups);
    }

    /** Libraries a user may use: access is granted per library (all its folders). */
    public static function forUser(int $userId): array
    {
        $granted = array_flip(array_map('intval', array_column(Db::all('SELECT music_folder_id FROM user_folder WHERE user_id = ?', [$userId]), 'music_folder_id')));
        return array_values(array_filter(self::all(), static fn ($l) => isset($granted[$l['id']])));
    }

    /** The library a music folder belongs to. */
    public static function ofFolder(int $mfId): ?array
    {
        foreach (self::all() as $l) {
            if (in_array($mfId, $l['mf_ids'], true)) {
                return $l;
            }
        }
        return null;
    }

    /**
     * URL of an additional library's folder tree root for one of its music folders:
     * lib/<library>/folders, or lib/<library>/folders/<path name> when the library spans
     * several paths (Misc: …/folders/mp3, …/folders/mp3-4).
     */
    public static function folderRoot(int $mfId): string
    {
        return self::folderRoots()[$mfId] ?? throw new \RuntimeException("music folder $mfId is not in an additional library");
    }

    /** folderRoot() of every folder of the additional libraries. Hidden ones have addresses too, away from the visible. @return array<int, string> */
    private static function folderRoots(): array
    {
        $groups = [];
        foreach (Db::all("SELECT id, name, slug, path, library, enabled FROM music_folder WHERE kind = 'extra' ORDER BY sort_order, id") as $r) {
            $groups[$r['enabled'] . mb_strtolower((string) ($r['library'] ?? $r['name']))][] = $r;
        }
        $out = [];
        foreach ($groups as $g) {
            $base = "lib/{$g[0]['slug']}/folders";
            $taken = [];
            foreach ($g as $r) {
                $slug = Slug::unique(Slug::make(basename((string) $r['path'])), $taken, false);
                $taken[$slug] = true;
                $out[(int) $r['id']] = count($g) === 1 ? $base : "$base/$slug";
            }
        }
        return $out;
    }

    /**
     * Put right the folder addresses of additional libraries after one was changed (idempotent;
     * also run by bin/migrate.php). Returns how many music folders had wrong ones.
     */
    public static function fixFolderUrls(): int
    {
        self::$all = null;
        $wrong = [];
        $n = 0;
        foreach (self::folderRoots() as $mfId => $root) {
            $url = [];
            $before = count($wrong);
            $kids = [];
            foreach (Db::all('SELECT id, parent_id, slug, url_path FROM folder WHERE music_folder_id = ?', [$mfId]) as $f) {
                $kids[(int) $f['parent_id']][] = $f;
            }
            for ($todo = [0]; $todo;) {
                $parent = array_pop($todo);
                foreach ($kids[$parent] ?? [] as $f) {
                    $id = (int) $f['id'];
                    $url[$id] = $parent === 0 ? $root : "{$url[$parent]}/{$f['slug']}";
                    if ($url[$id] !== $f['url_path']) {
                        $wrong[$id] = $url[$id];
                    }
                    $todo[] = $id;
                }
            }
            $n += count($wrong) > $before ? 1 : 0;
        }
        if ($wrong) {
            // First out of each other's way, as two folders may be trading addresses.
            $fix = static function () use ($wrong): void {
                foreach (array_chunk(array_keys($wrong), 1000) as $ids) {
                    Db::run("UPDATE folder SET url_hash = UNHEX(SHA1(CONCAT('moving:', id))) WHERE id IN (" . implode(',', $ids) . ')');
                }
                foreach ($wrong as $id => $u) {
                    Db::run('UPDATE folder SET url_path = ?, url_hash = ? WHERE id = ?', [$u, sha1($u, true), $id]);
                }
            };
            Db::pdo()->inTransaction() ? $fix() : Db::tx($fix);
        }
        return $n;
    }

    /** A folder taken out of a library that is still in use is a hidden library of its own. */
    public static function detachRemoved(): void
    {
        foreach (array_column(Db::all('SELECT DISTINCT library FROM music_folder WHERE enabled = 1 AND library IS NOT NULL'), 'library') as $l) {
            Db::run('UPDATE music_folder SET library = NULL WHERE enabled = 0 AND library = ?', [$l]);
        }
    }

    /** Every music folder id of the given libraries (by library id). */
    public static function expand(array $libraryIds): array
    {
        $want = array_flip(array_map('intval', $libraryIds));
        $out = [];
        foreach (self::all() as $l) {
            if (isset($want[$l['id']])) {
                array_push($out, ...$l['mf_ids']);
            }
        }
        return $out;
    }
}
