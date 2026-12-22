<?php
declare(strict_types=1);

namespace Laf\Web;

use Laf\Audit;
use Laf\Auth\Session;
use Laf\Auth\Users;
use Laf\Config;
use Laf\Crypto;
use Laf\Db;
use Laf\Http\Response;
use Laf\Http\View;
use Laf\Net;
use Laf\Scan\Preflight;
use Laf\Scan\Request;

/**
 * First-time setup: checks the server and makes the first admin. Only while there are no accounts,
 * and only with the setup code, which takes access to the server to read (bin/setup-code.php), so
 * whoever finds a new install first can't claim it.
 */
final class SetupPage
{
    public static function needed(): bool
    {
        return Db::value('SELECT 1 FROM user LIMIT 1') === null;
    }

    /** Worked out from secret.key, so there is nothing to store: 60 bits, like 7K2M-Q9XD-4HTB. */
    public static function code(): string
    {
        $abc = '23456789ABCDEFGHJKLMNPQRSTUVWXYZ';
        $code = '';
        foreach (str_split(substr(Crypto::mac('setup', 'code'), 0, 12)) as $b) {
            $code .= $abc[ord($b) & 31];
        }
        return implode('-', str_split($code, 4));
    }

    public static function show(): Response
    {
        return self::needed() ? self::askCode(self::text($_GET, 'code')) : Response::redirect('/login');
    }

    public static function submit(): Response
    {
        if (!self::needed()) {
            return Response::redirect('/login');
        }
        $plain = static fn (string $c): string => preg_replace('/[^A-Z0-9]/', '', strtoupper($c));
        if (!hash_equals($plain(self::code()), $plain(self::text($_POST, 'code')))) {
            Audit::log('setup_failed');
            return self::askCode('', "That isn't the setup code.", 401);
        }
        $username = trim(self::text($_POST, 'username'));
        if (!isset($_POST['username'])) {
            return self::form($username);
        }
        $password = self::text($_POST, 'password');
        if (self::insecure()) {
            return self::form($username, null, 409);   // the check on the page says what to do
        }
        if ($password !== self::text($_POST, 'again')) {
            return self::form($username, 'The passwords differ.', 422);
        }
        // One at a time, so that two people submitting at once can't both become the first admin.
        if ((int) Db::value("SELECT GET_LOCK('laf-setup', 10)") !== 1) {
            return self::form($username, 'Try again.', 503);
        }
        try {
            if (!self::needed()) {
                return Response::redirect('/login');
            }
            $id = Users::create($username, $password, 'admin');
            Db::run('INSERT IGNORE INTO user_folder (user_id, music_folder_id) SELECT ?, id FROM music_folder', [$id]);   // additional libraries too
        } catch (\InvalidArgumentException $e) {
            return self::form($username, ucfirst($e->getMessage()) . '.', 422);
        } finally {
            Db::value("SELECT RELEASE_LOCK('laf-setup')");
        }
        if (!Db::value('SELECT 1 FROM scan_run LIMIT 1')) {
            Request::add($id, $username, 'setup');
        }
        Session::start($id, true);
        Audit::log('login', $id, ['2fa' => 'to set up']);
        return Response::redirect('/settings/security');   // an admin can do nothing else until it's on
    }

    private static function text(array $from, string $field): string
    {
        return is_string($from[$field] ?? null) ? $from[$field] : '';
    }

    /** How far the first scan has got, or null once one has finished. */
    public static function firstScan(bool $admin): ?string
    {
        if (Db::value("SELECT 1 FROM scan_run WHERE outcome = 'ok' LIMIT 1")) {
            return null;
        }
        if (!$admin) {
            return 'Music is still being added.';
        }
        $songs = (int) Db::value('SELECT COUNT(*) FROM track');
        return $songs === 0 && !Db::value('SELECT 1 FROM scan_run LIMIT 1')
            ? 'Your music will be read by the first scan. It should start within a minute.'
            : 'Reading your music for the first time: ' . number_format($songs) . ($songs === 1 ? ' song' : ' songs') . ' so far.';
    }

    private static function askCode(string $code, ?string $error = null, int $status = 200): Response
    {
        return View::render('setup', ['step' => 'code', 'code' => $code, 'error' => $error], $status);
    }

    private static function form(string $username, ?string $error = null, int $status = 200): Response
    {
        return View::render('setup', ['step' => 'account', 'code' => self::code(), 'username' => $username, 'error' => $error,
            'checks' => self::checks(), 'blocked' => self::insecure()], $status);
    }

    /** Opened over http while base_url says https: the browser would refuse the login cookie. */
    private static function insecure(): bool
    {
        return Net::isHttps() && str_starts_with((string) ($_SERVER['HTTP_ORIGIN'] ?? ''), 'http://');
    }

    /** @return list<array{ok:bool, what:string, detail:string}> */
    public static function checks(): array
    {
        $out = [];
        $add = static function (bool $ok, string $what, string $detail) use (&$out): void {
            $out[] = compact('ok', 'what', 'detail');
        };
        $folders = Db::all('SELECT * FROM music_folder WHERE enabled = 1 ORDER BY sort_order');
        if (!$folders) {
            $add(false, 'Music', "No libraries yet. Add yours in Settings > Libraries once you have an account.");
        }
        foreach ($folders as $mf) {
            $r = Preflight::check($mf);
            $bad = array_values(array_filter($r['checks'], static fn (array $c): bool => !$c['ok']))[0] ?? null;
            $n = $r['top_count'];
            $what = $mf['name'] . ' library';
            if ($bad !== null) {
                $add(false, $what, ucfirst($bad['detail']) . '.');
            } elseif ($n === 0) {
                $add(false, $what, "{$mf['path']} is empty.");
            } else {
                $unit = $mf['kind'] === 'extra' ? ['item', 'items'] : ['artist folder', 'artist folders'];
                $add(true, $what, number_format($n) . ' ' . $unit[$n === 1 ? 0 : 1] . " in {$mf['path']}");
            }
        }

        $ffmpeg = (string) Config::get('ffmpeg');
        $p = @proc_open([$ffmpeg, '-version'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);   // not /dev/null: open_basedir forbids it
        $line = $p ? (string) fgets($pipes[1]) : '';
        if ($p) {
            array_map('fclose', $pipes);
            proc_close($p);
        }
        $ok = preg_match('/^ffmpeg version (\S+)/', $line, $m) === 1;
        $add($ok, 'ffmpeg', $ok ? $m[1] : "Can't run $ffmpeg, so some songs won't play. Check 'ffmpeg' in config.php.");

        $missing = array_diff(['JPEG', 'PNG'], class_exists(\Imagick::class) ? \Imagick::queryFormats() : []);
        $add(!$missing, 'Cover art', $missing ? "ImageMagick can't read " . implode(' or ', $missing) . ', so covers will be missing.' : 'ImageMagick reads JPEG and PNG');

        $var = Config::varDir();
        $add(is_writable($var), 'Storage', is_writable($var) ? "$var can be written to" : "$var can't be written to, so covers and scans will fail.");

        $base = (string) Config::get('base_url');
        $here = strtolower((string) ($_SERVER['HTTP_HOST'] ?? ''));
        $host = strtolower((string) parse_url($base, PHP_URL_HOST) . (($port = parse_url($base, PHP_URL_PORT)) ? ":$port" : ''));
        if (self::insecure()) {
            $add(false, 'Address', "This page was opened with http, but the server is set to $base, so logging in can't work. Open it at $base/setup or change base_url in config.php (LAF_URL in .env with Docker).");
        } elseif ($here !== $host) {
            $add(false, 'Address', "You are at $here, but the server is set to $base. Links it makes will use $base.");
        } else {
            $add(true, 'Address', $base);
        }
        if (($proxy = Net::unlistedProxy()) !== null) {
            $add(false, 'Proxy', "Add your proxy's address, $proxy, to the trusted proxies. Until then every visitor looks the same, and one person's wrong passwords lock everyone out.");
        }
        return $out;
    }
}
