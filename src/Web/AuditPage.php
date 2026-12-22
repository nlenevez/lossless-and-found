<?php
declare(strict_types=1);

namespace Laf\Web;

use Laf\Auth\Session;
use Laf\Db;
use Laf\Http\Response;

/** Settings → Audit (admins): who did what, what went wrong, and how the last scan ended. */
final class AuditPage
{
    public const PER_PAGE = 100;
    private const NO_SCAN_DAYS = 3;

    /** url slug => [label, events] */
    public const TABS = [
        'problems' => ['Problems', ['scan_alert', 'lockout', 'cap_hit', 'scrape_throttled', 'recovery_code_used', 'totp_reset', 'player_error']],
        'logins' => ['Logins', ['login', 'logout', 'login_failed', 'setup_failed', 'login_locked', 'login_refused_no_2fa', 'lockout', 'recovery_code_used', 'session_revoked', 'sonos_session', 'app_password_new_ip']],
        'accounts' => ['Accounts', ['user_created', 'user_created_by_admin', 'user_renamed', 'password_changed', 'password_reset_by_admin', 'totp_enabled', 'totp_reset',
            'recovery_codes_created', 'app_password_created', 'app_password_revoked', 'admin_libraries', 'admin_must_change_on', 'admin_must_change_off', 'admin_disabled_on',
            'admin_disabled_off', 'admin_can_download_on', 'admin_can_download_off', 'admin_can_share_on', 'admin_can_share_off']],
        'music' => ['Music', ['download', 'cap_hit', 'scrape_throttled', 'playlist_created', 'playlist_deleted', 'share_created', 'share_revoked', 'health_ignored', 'health_unignored',
            'scan_alert', 'scan_requested', 'player_error']],
        'server' => ['Server', ['server_settings', 'library_added', 'library_changed', 'library_hidden', 'library_shown']],
    ];

    /** Second copies, kept for syslog: 'login' and 'password_changed' record the same moment. */
    private const HIDDEN = ['admin_login', 'password_changed_alert'];

    private const WHY = ['password' => 'wrong password', 'totp' => 'wrong two-factor code', 'recovery_code' => 'wrong recovery code', 'api' => 'wrong app password',
        'api_key' => 'wrong API key', 'password_change' => 'wrong current password', 'totp_confirm' => 'wrong code setting up two-factor',
        'reauth_totp' => 'wrong code confirming it is them', 'reauth_password' => 'wrong password confirming it is them'];

    public static function show(?string $tab, int $page): Response
    {
        $s = Session::current();
        if (($s['role'] ?? '') !== 'admin') {
            return Response::html('<h1>Admins only</h1>', 403);
        }
        if ($tab !== null && !isset(self::TABS[$tab])) {
            return Response::notFound();
        }
        $events = $tab === null ? self::HIDDEN : self::TABS[$tab][1];
        $where = 'a.event ' . ($tab === null ? 'NOT ' : '') . 'IN (' . implode(',', array_fill(0, count($events), '?')) . ')';
        $total = (int) Db::value("SELECT COUNT(*) FROM audit a WHERE $where", $events);
        $pages = max(1, (int) ceil($total / self::PER_PAGE));
        $page = min(max(1, $page), $pages);
        $rows = Db::all("SELECT a.id, a.at, a.ip, a.event, a.detail, a.user_id, u.username FROM audit a LEFT JOIN user u ON u.id = a.user_id
                         WHERE $where ORDER BY a.id DESC LIMIT " . self::PER_PAGE . ' OFFSET ' . (($page - 1) * self::PER_PAGE), $events);
        return Page::settingsPage('settings_audit', ['s' => $s, 'tab' => 'audit', 'filter' => $tab, 'page' => $page, 'pages' => $pages, 'total' => $total,
            'rows' => self::describe($rows), 'scan' => self::lastScan(), 'problem' => self::scanProblem()]);
    }

    private static function lastScan(): ?array
    {
        return Db::one("SELECT started_at, finished_at, outcome, error, preflight_json FROM scan_run WHERE outcome <> 'running' AND mode <> 'dry_run' ORDER BY id DESC LIMIT 1");
    }

    /** What is wrong with scanning, in a sentence an admin can act on; null when all is well. */
    public static function scanProblem(): ?string
    {
        $last = self::lastScan();
        if ($last === null) {
            return null;   // a new install that hasn't scanned yet
        }
        if ($last['outcome'] !== 'ok') {
            $why = [];
            foreach (json_decode((string) $last['preflight_json'], true) ?: [] as $name => $pf) {
                foreach ($pf['checks'] ?? [] as $c) {
                    if (!$c['ok']) {
                        $why[] = "$name: {$c['detail']}";
                    }
                }
            }
            if ((string) $last['error'] !== '') {
                $why[] = (string) $last['error'];
            }
            return 'The last scan did not complete, so new music may be missing' . ($why ? '. ' . implode('. ', $why) : '') . '.';
        }
        $started = (int) strtotime((string) Db::value("SELECT MAX(started_at) FROM scan_run WHERE mode <> 'dry_run'") . ' UTC');
        return $started < time() - self::NO_SCAN_DAYS * 86400
            ? 'No scan has run since ' . date('j M', $started) . ', so new music is not showing up. Check the cron job.' : null;
    }

    /** Adds 'text' and 'bad' to each row; names are looked up in one go. */
    private static function describe(array $rows): array
    {
        $ids = ['user' => [], 'track' => [], 'playlist' => [], 'share' => [], 'app' => [], 'mf' => [], 'issue' => []];
        foreach ($rows as &$r) {
            $r['d'] = $d = json_decode((string) $r['detail'], true) ?: [];
            foreach (['user' => $d['user'] ?? null, 'track' => $d['track'] ?? null, 'share' => $d['share'] ?? null, 'issue' => $d['issue'] ?? null,
                'app' => $d['app_password'] ?? ($r['event'] === 'app_password_revoked' ? $d['id'] ?? null : null),
                'playlist' => str_starts_with($r['event'], 'playlist_') ? $d['id'] ?? null : null] as $k => $id) {
                if (is_numeric($id)) {
                    $ids[$k][] = (int) $id;
                }
            }
            if (preg_match('/ for user #(\d+) /', (string) ($d['body'] ?? ''), $m)) {
                $ids['user'][] = (int) $m[1];
            }
            array_push($ids['mf'], ...array_map('intval', (array) ($d['music_folders'] ?? [])));
        }
        unset($r);
        $n = [
            'user' => self::names('SELECT id, username AS n FROM user', $ids['user']),
            'track' => self::names("SELECT id, CONCAT_WS(' - ', artist, title) AS n FROM track", $ids['track']),
            'playlist' => self::names('SELECT id, name AS n FROM playlist', $ids['playlist']),
            'share' => self::names('SELECT id, title AS n FROM share', $ids['share']),
            'app' => self::names('SELECT id, name AS n FROM app_password', $ids['app']),
            'mf' => self::names('SELECT id, name AS n FROM music_folder', $ids['mf']),
            'issue' => self::names('SELECT h.id, f.path AS n FROM health_issue h JOIN folder f ON f.id = h.folder_id', $ids['issue'], 'h.id'),
        ];
        foreach ($rows as &$r) {
            $r['text'] = self::sentence($r['event'], $r['d'], $n);
            $r['bad'] = in_array($r['event'], self::TABS['problems'][1], true);
        }
        return $rows;
    }

    /** @return array<int, string> */
    private static function names(string $sql, array $ids, string $col = 'id'): array
    {
        return $ids ? array_column(Db::all("$sql WHERE $col IN (" . implode(',', array_unique($ids)) . ')'), 'n', 'id') : [];
    }

    private static function sentence(string $event, array $d, array $n): string
    {
        $name = static fn (string $kind, mixed $id): string => isset($n[$kind][(int) $id]) ? "\u{201C}" . $n[$kind][(int) $id] . "\u{201D}" : "#$id (deleted)";
        $user = static fn (): string => $n['user'][(int) ($d['user'] ?? 0)] ?? (is_numeric($d['user'] ?? '?') ? '#' : '') . ($d['user'] ?? '?');
        return match ($event) {
            'login' => 'Logged in' . (($d['2fa'] ?? null) === true ? ' with two-factor' : (isset($d['2fa']) ? ', still to set up two-factor' : '')),
            'logout' => 'Logged out',
            'login_failed' => "Failed login as \u{201C}" . ($d['username'] ?? '') . "\u{201D}: " . (self::WHY[$d['why'] ?? ''] ?? (string) ($d['why'] ?? '')),
            'login_locked' => "Refused login as \u{201C}" . ($d['username'] ?? '') . "\u{201D}: locked out",
            'login_refused_no_2fa' => 'Refused login: admin without two-factor',
            'session_revoked' => 'Signed out one of their devices',
            'sonos_session' => 'Signed in from the Sonos app',
            'app_password_new_ip' => 'App password ' . $name('app', $d['app_password'] ?? 0) . ' used from a new address by ' . ($d['client'] ?? 'an app'),
            'app_password_revoked' => 'Revoked app password ' . $name('app', $d['id'] ?? 0),
            'setup_failed' => 'Wrong code on the setup page',
            'user_created' => 'Account ' . ($d['username'] ?? '') . ' created (' . ($d['role'] ?? 'user') . ')',
            'user_created_by_admin' => 'Created the account of ' . $user() . ' (' . ($d['role'] ?? 'user') . ')',
            'user_renamed' => 'Account ' . ($d['from'] ?? '?') . ' renamed to ' . ($d['to'] ?? '?'),
            'password_changed' => 'Password changed',
            'password_reset_by_admin' => 'Gave ' . $user() . ' a temporary password' . (!empty($d['app_passwords_revoked']) ? ' and revoked their app passwords' : ''),
            'totp_enabled' => 'Turned on two-factor',
            'totp_reset' => 'Two-factor turned off from the server',
            'recovery_codes_created' => 'Created new recovery codes',
            'admin_libraries' => 'Set the libraries of ' . $user() . ': ' . (implode(', ', array_map(static fn ($i) => $n['mf'][(int) $i] ?? "#$i", (array) ($d['music_folders'] ?? []))) ?: 'none'),
            'admin_must_change_on' => 'Made ' . $user() . ' change their password at next login',
            'admin_must_change_off' => 'Stopped requiring ' . $user() . ' to change their password',
            'admin_disabled_on' => 'Disabled the account of ' . $user(),
            'admin_disabled_off' => 'Enabled the account of ' . $user(),
            'admin_can_download_on' => 'Allowed downloads for ' . $user(),
            'admin_can_download_off' => 'Removed downloads from ' . $user(),
            'admin_can_share_on' => 'Allowed share links for ' . $user(),
            'admin_can_share_off' => 'Removed share links from ' . $user(),
            'download' => 'Downloaded ' . $name('track', $d['track'] ?? 0),
            'playlist_created' => 'Created playlist ' . $name('playlist', $d['id'] ?? 0),
            'playlist_deleted' => 'Deleted playlist #' . ($d['id'] ?? '?'),
            'share_created' => 'Shared ' . $name('share', $d['share'] ?? 0) . (!empty($d['days']) ? " for {$d['days']} days" : ''),
            'share_revoked' => 'Revoked the share link of ' . $name('share', $d['share'] ?? 0),
            'health_ignored' => 'Ignored a health issue' . (isset($n['issue'][(int) ($d['issue'] ?? 0)]) ? ' in ' . $name('issue', $d['issue']) : ''),
            'health_unignored' => 'Stopped ignoring a health issue' . (isset($n['issue'][(int) ($d['issue'] ?? 0)]) ? ' in ' . $name('issue', $d['issue']) : ''),
            'scan_requested' => 'Asked for a scan',
            'library_added' => "Added the library \u{201C}" . ($d['name'] ?? '') . "\u{201D}: " . ($d['folder'] ?? '') . (!empty($d['everyone']) ? ', for everyone' : ''),
            'library_changed' => "Changed the library \u{201C}" . ($d['name'] ?? '') . "\u{201D}" . (isset($d['renamed']) ? ", now \u{201C}{$d['renamed']}\u{201D}" : '') . ': ' . implode(', ', (array) ($d['folders'] ?? [])),
            'library_hidden' => "Hid the library \u{201C}" . ($d['name'] ?? '') . "\u{201D}",
            'library_shown' => "Showed the library \u{201C}" . ($d['name'] ?? '') . "\u{201D} again",
            'server_settings' => ServerPage::describe((array) ($d['changed'] ?? [])),
            'player_error' => 'Player problem: ' . ($d['error'] ?? 'unknown') . (isset($d['track']) ? ' (track ' . $name('track', $d['track']) . ')' : ''),
            default => isset($d['body'])   // alerts are written as sentences already
                ? (string) preg_replace_callback('/user #(\d+)/', static fn ($m) => $n['user'][(int) $m[1]] ?? $m[0], ($event === 'scan_alert' ? ($d['subject'] ?? '') . '. ' : '') . $d['body'])
                : ucfirst(str_replace('_', ' ', $event)) . ($d ? ': ' . json_encode($d, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) : ''),
        };
    }
}
