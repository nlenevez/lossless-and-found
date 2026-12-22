<?php
declare(strict_types=1);

namespace Laf\Web;

use Laf\Audit;
use Laf\Auth\Session;
use Laf\Config;
use Laf\Db;
use Laf\Http\Response;
use Laf\Scan\Request;
use Laf\Settings;

/** Settings → Server (admins): Laf\Settings, "Scan now", and the checks of the setup page. */
final class ServerPage
{
    /** key => [label, unit or note, min, max] */
    public const NUMBERS = [
        'limits.tracks_per_hour' => ['Songs one person can play an hour', '0 means no limit', 0, 100000],
        'limits.downloads_per_hour' => ['Songs one person can download an hour', '0 means no limit', 0, 100000],
        'sessions.lifetime_days' => ['Stay logged in for', 'days since the last visit', 1, 365],
        'sessions.sensitive_recheck_minutes' => ["Ask again to confirm it's you after", 'minutes', 1, 60],
        'scan.min_top_level_ratio' => ['Stop a scan if more than this much of a library is gone', '% of its top-level folders', 1, 90],
    ];
    public const SONOS = ['flac' => 'FLAC (lossless)', 'mp3' => 'MP3 (320k)'];

    public static function show(bool $check = false): Response
    {
        return self::isAdmin() ? self::page(self::current(), check: $check) : self::refused();
    }

    public static function save(): Response
    {
        if (!self::isAdmin()) {
            return self::refused();
        }
        $form = self::current();
        if (!Session::recentTotp()) {
            return self::page($form, ["Confirm it's you first, then try again."], status: 403);
        }
        $errors = [];
        $new = [];
        foreach (Settings::DEFAULTS as $k => $_) {
            $field = self::field($k);
            if (Config::inFile($k) || !isset($_POST[$field])) {
                continue;
            }
            $form[$k] = is_array($_POST[$field]) ? array_filter($_POST[$field], 'is_string') : (string) $_POST[$field];
            $v = self::parse($k, $form[$k], $errors);
            if ($v !== null && $v != Config::get($k)) {
                $new[$k] = $v;
            }
        }
        if ($errors) {
            return self::page($form, $errors, status: 422);
        }
        if ($new) {
            $log = [];
            foreach ($new as $k => $v) {
                $log[$k] = [Config::get($k), $v];
            }
            Settings::save($new);
            Settings::useTimezone();
            $s = Session::current();
            Audit::log('server_settings', (int) $s['user_id'], ['changed' => $log]);
            if (isset($new['collection_folders'])) {
                Request::add((int) $s['user_id'], (string) $s['username'], 'settings');
            }
        }
        return self::page(self::current(), notice: !$new ? 'Nothing changed.'
            : 'Saved.' . (isset($new['collection_folders']) ? ' The next scan will sort those albums again.' : ''));
    }

    public static function scan(): Response
    {
        if (!self::isAdmin()) {
            return self::refused();
        }
        $s = Session::current();
        Request::add((int) $s['user_id'], (string) $s['username'], 'settings');
        return self::page(self::current());
    }

    /** The name of a setting's form field: PHP turns dots into underscores. */
    public static function field(string $key): string
    {
        return str_replace('.', '_', $key);
    }

    /** A sentence for the audit page. @param array<string, array{0:mixed,1:mixed}> $changed */
    public static function describe(array $changed): string
    {
        $label = ['default_look' => 'look for new people', 'timezone' => 'time zone', 'limits.tracks_per_hour' => 'songs an hour', 'limits.downloads_per_hour' => 'downloads an hour',
            'sessions.lifetime_days' => 'days logged in', 'sessions.sensitive_recheck_minutes' => 'minutes until asked again', 'scan.min_top_level_ratio' => 'how much of a library may be gone',
            'collection_folders' => 'folders with many artists', 'library_share_paths' => 'network paths', 'sonos.transcode' => 'Sonos format'];
        $text = static fn (mixed $v): string => is_array($v) ? (implode(', ', $v) ?: 'none') : (string) $v;
        $out = [];
        foreach ($changed as $k => $c) {
            if ($k === 'scan.min_top_level_ratio') {
                $c = array_map(static fn (mixed $v): string => round(100 - 100 * (float) $v) . '%', $c);
            }
            $out[] = ($label[$k] ?? $k) . ' from ' . $text($c[0] ?? '') . ' to ' . $text($c[1] ?? '');
        }
        return 'Changed ' . implode('; ', $out);
    }

    /** Null, with an error added, if it can't be used. */
    private static function parse(string $k, string|array $v, array &$errors): mixed
    {
        if (isset(self::NUMBERS[$k])) {
            [$label, , $min, $max] = self::NUMBERS[$k];
            $n = is_string($v) && preg_match('/^\d{1,6}$/D', trim($v)) ? (int) trim($v) : -1;
            if ($n < $min || $n > $max) {
                $errors[] = "$label: a whole number from $min to $max.";
                return null;
            }
            return $k === 'scan.min_top_level_ratio' ? round((100 - $n) / 100, 2) : $n;
        }
        if ($k === 'library_share_paths') {
            $out = (array) Config::get($k);   // hidden libraries aren't on the form
            foreach (self::mainLibraries() as $id => $name) {
                unset($out[$name]);
                $p = trim((string) (((array) $v)[$id] ?? ''));
                if (mb_strlen($p) > 500 || preg_match('/[\x00-\x1f]/', $p)) {
                    $errors[] = "Network path of $name: too long, or not a path.";
                } elseif ($p !== '') {
                    $out[$name] = $p;
                }
            }
            return $out;
        }
        $v = is_string($v) ? trim($v) : '';
        if ($k === 'collection_folders') {
            $names = array_values(array_unique(array_filter(array_map('trim', preg_split('/\R/', $v) ?: []), static fn (string $n): bool => $n !== '')));
            foreach ($names as $n) {
                if (str_contains($n, '/') || mb_strlen($n) > 255) {
                    $errors[] = "Folders with many artists: \u{201C}" . mb_substr($n, 0, 60) . "\u{201D} isn't the name of a top-level folder.";
                }
            }
            return $names;
        }
        $choices = match ($k) {
            'default_look' => array_keys(Page::LOOKS),
            'sonos.transcode' => array_keys(self::SONOS),
            'timezone' => \DateTimeZone::listIdentifiers(),
        };
        if (!in_array($v, $choices, true)) {
            $errors[] = 'Choose one of the values in the list.';
            return null;
        }
        return $v;
    }

    /** What the form shows now. */
    private static function current(): array
    {
        $out = [];
        foreach (Settings::DEFAULTS as $k => $_) {
            $out[$k] = Config::get($k);
        }
        $out['scan.min_top_level_ratio'] = (string) (int) round(100 - 100 * (float) $out['scan.min_top_level_ratio']);
        $out['collection_folders'] = implode("\n", (array) $out['collection_folders']);
        $paths = (array) $out['library_share_paths'];
        $out['library_share_paths'] = array_map(static fn (string $name): string => (string) ($paths[$name] ?? ''), self::mainLibraries());
        return $out;
    }

    /** @return array<int, string> only these appear in Library health, which shows the paths */
    private static function mainLibraries(): array
    {
        return array_column(Db::all("SELECT id, name FROM music_folder WHERE enabled = 1 AND kind = 'main' ORDER BY sort_order"), 'name', 'id');
    }

    private static function page(array $form, array $errors = [], ?string $notice = null, bool $check = false, int $status = 200): Response
    {
        return Page::settingsPage('settings_server', ['s' => Session::current(), 'form' => $form, 'errors' => $errors, 'notice' => $notice,
            'recent' => Session::recentTotp(), 'libraries' => self::mainLibraries(), 'checks' => $check ? SetupPage::checks() : null,
            'waiting' => Request::waiting(), 'running' => (bool) Db::value("SELECT 1 FROM scan_run WHERE outcome = 'running' LIMIT 1"),
            'last' => Db::value("SELECT finished_at FROM scan_run WHERE outcome = 'ok' AND mode <> 'dry_run' ORDER BY id DESC LIMIT 1"), 'problem' => AuditPage::scanProblem()], $status);
    }

    private static function isAdmin(): bool
    {
        return (Session::current()['role'] ?? '') === 'admin';
    }

    private static function refused(): Response
    {
        return Response::html('<h1>Admins only</h1>', 403);
    }
}
