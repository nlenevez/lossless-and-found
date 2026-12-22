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
        $lib = self::ofFolder($mfId);
        if ($lib === null) {
            throw new \RuntimeException("music folder $mfId is not enabled");
        }
        $base = 'lib/' . $lib['slug'] . '/folders';
        if (count($lib['mf_ids']) === 1) {
            return $base;
        }
        $taken = [];
        foreach ($lib['mf_ids'] as $id) {
            $slug = Slug::unique(Slug::make(basename((string) Db::value('SELECT path FROM music_folder WHERE id = ?', [$id]))), $taken, false);
            $taken[$slug] = true;
            if ($id === $mfId) {
                return "$base/$slug";
            }
        }
        return $base;
    }

    /** Re-point folder URLs of additional libraries whose tree root moved (idempotent; bin/migrate.php). */
    public static function fixFolderUrls(): int
    {
        self::$all = null;
        $n = 0;
        foreach (self::all() as $lib) {
            if ($lib['kind'] !== 'extra') {
                continue;
            }
            foreach ($lib['mf_ids'] as $mfId) {
                $old = Db::value('SELECT url_path FROM folder WHERE music_folder_id = ? AND parent_id IS NULL', [$mfId]);
                $new = self::folderRoot($mfId);
                if ($old !== null && $old !== $new) {
                    // MySQL applies SET left to right: url_hash below already sees the new url_path.
                    Db::run('UPDATE folder SET url_path = CONCAT(?, SUBSTRING(url_path, ?)), url_hash = UNHEX(SHA1(url_path)) WHERE music_folder_id = ?',
                        [$new, strlen((string) $old) + 1, $mfId]);
                    $n++;
                }
                Db::run('UPDATE folder SET url_hash = UNHEX(SHA1(url_path)) WHERE music_folder_id = ? AND url_hash <> UNHEX(SHA1(url_path))', [$mfId]);
            }
        }
        return $n;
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
