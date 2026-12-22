<?php
declare(strict_types=1);

namespace Laf;

use Laf\Auth\Session;
use Laf\Auth\Totp;
use Laf\Auth\Users;
use Laf\Http\Response;
use Laf\Http\Router;
use Laf\Http\View;

/** Web front controller: routes, auth gate, security headers. */
final class App
{
    /** Paths reachable without a session. */
    private const PUBLIC = ['/login', '/login/2fa', '/setup', '/healthz'];

    public static function handle(): Response
    {
        $path = '/' . trim((string) (parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/'), '/');
        $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
        $r = new Router();
        self::routes($r);

        try {
            Settings::useTimezone();
            // Subsonic API: its own auth (app passwords / API keys / tokens), its own
            // responses. See src/Api/.
            if ($path === '/rest' || str_starts_with($path, '/rest/')) {
                return \Laf\Api\Subsonic::handle(substr($path, 6), $method);
            }
            // Sonos (SMAPI): its own auth (sessions from app passwords). See src/Sonos/.
            if (strtolower($path) === '/ws/sonos') {
                return \Laf\Sonos\Smapi::handle($method);
            }
            if (str_starts_with($path, '/sonos/')) {
                $sub = substr($path, 7);
                return match (true) {
                    $sub === 'strings.xml' => \Laf\Sonos\Smapi::strings(),
                    $sub === 'presentationMap.xml' => \Laf\Sonos\Smapi::presentationMap(),
                    str_starts_with($sub, 'stream/') => \Laf\Sonos\Smapi::stream(substr($sub, 7), $method),
                    default => Response::notFound(),
                };
            }
            // Share links: public by design (src/Web/Shares.php), no session.
            if (str_starts_with($path, '/share/') && $method === 'GET') {
                $sp = explode('/', substr($path, 7));
                return match (true) {
                    count($sp) === 1 => \Laf\Web\SharePage::show($sp[0]),
                    count($sp) === 3 && $sp[1] === 'stream' => \Laf\Web\SharePage::stream($sp[0], $sp[2]),
                    count($sp) === 4 && $sp[1] === 'cover' => \Laf\Web\SharePage::cover($sp[0], $sp[2], $sp[3]),
                    default => Response::notFound(),
                };
            }
            if (!in_array($path, self::PUBLIC, true) && !str_starts_with($path, '/assets/')) {
                $s = Session::current();
                if (!$s) {
                    if (\Laf\Web\SetupPage::needed()) {
                        return Response::redirect('/setup');
                    }
                    return Response::redirect('/login' . ($path !== '/' && $method === 'GET' ? '#' . rawurlencode($path) : ''));
                }
                if ($method === 'POST' && !Session::checkCsrf($_POST['csrf'] ?? $_SERVER['HTTP_X_CSRF_TOKEN'] ?? null)) {
                    return Response::html('<h1>Session check failed</h1><p>Reload the page and try again.</p>', 403);
                }
                // "Change password at next login": nothing else until it's done.
                if ($s['must_change_password'] && !in_array($path, ['/settings/password', '/logout'], true)) {
                    return ($_SERVER['HTTP_X_PARTIAL'] ?? '') === '1'
                        ? new Response('', 409, ['X-Redirect' => '/settings/password'])
                        : Response::redirect('/settings/password');
                }
                // Admins need two-factor. One without it can only set it up, and only soon after logging in.
                if (Session::mustEnrol($s) && !$s['must_change_password'] && $path !== '/logout') {
                    $to = null;
                    if (!Session::recentTotp()) {
                        Session::end();
                        $to = '/login';
                    } elseif (!in_array($path, ['/settings/security', '/settings/security/totp/begin', '/settings/security/totp/confirm'], true)) {
                        $to = '/settings/security';
                    }
                    if ($to !== null) {
                        return ($_SERVER['HTTP_X_PARTIAL'] ?? '') === '1' ? new Response('', 409, ['X-Redirect' => $to]) : Response::redirect($to);
                    }
                }
            }
            $m = $r->match($method, $path);
            return $m ? ($m[0])($m[1]) : Response::notFound();
        } catch (\Throwable $e) {
            error_log('laf: ' . $e);
            return Response::html('<h1>Something went wrong</h1>', 500);
        }
    }

    public static function securityHeaders(Response $res): Response
    {
        $res->headers += [
            'Content-Security-Policy' => "default-src 'self'; img-src 'self' data:; media-src 'self'; style-src 'self'; script-src 'self' 'wasm-unsafe-eval'; frame-ancestors 'none'; base-uri 'none'; form-action 'self'",
            'X-Content-Type-Options' => 'nosniff',
            'Referrer-Policy' => 'same-origin',
            'X-Frame-Options' => 'DENY',
            'Permissions-Policy' => 'camera=(), microphone=(), geolocation=()',
        ];
        if (Net::isHttps()) {
            // This host only, unless config says more: includeSubDomains would affect every other site on the domain.
            $hsts = (string) Config::get('hsts', 'max-age=31536000');
            if ($hsts !== '') {
                $res->headers['Strict-Transport-Security'] = $hsts;
            }
        }
        if (!isset($res->headers['Cache-Control'])) {
            $res->headers['Cache-Control'] = 'no-store';
        }
        return $res;
    }

    private static function routes(Router $r): void
    {
        $r->get('/healthz', static function (): Response {
            $ok = (int) Db::value('SELECT 1') === 1;
            return Response::json(['ok' => $ok], $ok ? 200 : 503);
        });

        // --- First-time setup, while there are no accounts ---------------------
        $r->get('/setup', static fn (): Response => \Laf\Web\SetupPage::show());
        $r->post('/setup', static fn (): Response => \Laf\Web\SetupPage::submit());

        // --- Login: password, then TOTP when enabled -------------------------
        $r->get('/login', static fn (): Response => Session::current() ? Response::redirect('/') : (\Laf\Web\SetupPage::needed() ? Response::redirect('/setup') : View::render('login', ['error' => null, 'username' => ''])));

        $r->post('/login', static function (): Response {
            $u = trim((string) ($_POST['username'] ?? ''));
            $p = (string) ($_POST['password'] ?? '');
            if ($u === '' || Users::lockedOut($u)) {
                if ($u !== '') {
                    Audit::log('login_locked', null, ['username' => mb_substr($u, 0, 64)]);
                }
                return View::render('login', ['error' => 'Too many attempts. Try again in 15 minutes.', 'username' => $u], 429);
            }
            $user = Users::checkPassword($u, $p);
            if (!$user) {
                Users::recordFailure($u, 'password');
                return View::render('login', ['error' => 'Wrong username or password.', 'username' => $u], 401);
            }
            if ($user['totp_enabled']) {
                $challenge = Crypto::sign('login', ['uid' => (int) $user['id'], 'ip' => Net::clientIp()], 300);
                return View::render('login_2fa', ['challenge' => $challenge, 'error' => null]);
            }
            // An admin without two-factor gets a session that can only set it up (see handle()). The
            // password they just gave counts as the check that setup asks for.
            $enrol = $user['role'] === 'admin';
            Session::start((int) $user['id'], $enrol);
            Audit::log('login', (int) $user['id'], $enrol ? ['2fa' => 'to set up'] : []);
            if ($enrol) {
                self::alertAdminLogin($user);
            }
            return Response::redirect('/');
        });

        $r->post('/login/2fa', static function (): Response {
            $c = Crypto::verify('login', (string) ($_POST['challenge'] ?? ''));
            if (!$c || ($c['ip'] ?? '') !== Net::clientIp()) {
                return View::render('login', ['error' => 'That took too long. Log in again.', 'username' => ''], 401);
            }
            $user = Db::one('SELECT * FROM user WHERE id = ? AND disabled_at IS NULL', [$c['uid']]);
            if (!$user || Users::lockedOut((string) $user['username'])) {
                return View::render('login', ['error' => 'Too many attempts. Try again in 15 minutes.', 'username' => ''], 429);
            }
            $recovery = (string) ($_POST['recovery'] ?? '');
            if (!($recovery !== '' ? Users::useRecoveryCode($user, $recovery) : Users::checkTotp($user, (string) ($_POST['code'] ?? '')))) {
                Users::recordFailure((string) $user['username'], $recovery !== '' ? 'recovery_code' : 'totp');
                return View::render('login_2fa', ['challenge' => (string) $_POST['challenge'], 'error' => "That code didn't match."], 401);
            }
            Session::start((int) $user['id'], true);
            Audit::log('login', (int) $user['id'], ['2fa' => true]);
            if ($user['role'] === 'admin') {
                self::alertAdminLogin($user);
            }
            return Response::redirect('/');
        });

        $r->post('/logout', static function (): Response {
            Audit::log('logout', (int) (Session::current()['user_id'] ?? 0) ?: null);
            Session::end();
            return Response::redirect('/login');
        });

        // --- Library (Subsonic 6.1 look) --------------------------------------
        $home = static function (?string $type, int $page): Response {
            $s = Session::current();
            $type ??= \Laf\Web\Page::settings($s)['default_list'];
            if (!isset(\Laf\Web\Pages::HOME_TABS[$type])) {
                return Response::notFound();
            }
            return \Laf\Web\Pages::home($type, max(1, $page));
        };
        $r->get('/', static fn (): Response => $home(null, 1));
        $r->get('/home/{type}', static fn (array $p): Response => $home($p['type'], 1));
        $r->get('/home/{type}/{page}', static fn (array $p): Response => ctype_digit($p['page']) ? $home($p['type'], (int) $p['page']) : Response::notFound());
        $r->get('/index', static fn (): Response => \Laf\Web\Pages::index());

        // Media: original files via nginx (Range), transcodes via ffmpeg, covers by content hash.
        $stream = static function (array $p, int $at): Response {
            $s = Session::current();
            $user = Db::one('SELECT * FROM user WHERE id = ?', [$s['user_id']]);
            $track = ctype_digit($p['id']) ? \Laf\Media\Stream::track((int) $p['id'], $user, true) : null;
            if (!$track) {
                return Response::notFound();
            }
            try {
                return \Laf\Media\Stream::serve($track, $user, ['client' => 'web', 'timeOffset' => $at, 'canDownload' => false, 'estimateContentLength' => true]);
            } catch (\Laf\Media\MediaException $e) {
                return Response::html('<h1>' . htmlspecialchars($e->getMessage()) . '</h1>', $e->httpStatus ?? 403);
            }
        };
        $r->get('/stream/{id}', static fn (array $p): Response => $stream($p, 0));
        $r->get('/stream/{id}/at/{sec}', static fn (array $p): Response => ctype_digit($p['sec']) ? $stream($p, (int) $p['sec']) : Response::notFound());
        $r->get('/cover/{sha}/{size}', static function (array $p): Response {
            if (!preg_match('/^[0-9a-f]{40}$/', $p['sha']) || !ctype_digit($p['size'])) {
                return Response::notFound();
            }
            $id = Db::value('SELECT id FROM cover WHERE sha1 = ?', [$p['sha']]);
            $user = Db::one('SELECT * FROM user WHERE id = ?', [Session::current()['user_id']]);
            return $id ? \Laf\Media\Cover::serve((int) $id, (int) $p['size'], $user, true) : Response::notFound();
        });
        // Stars (album stars live on the album's folder: same star in folder and album views).
        $r->post('/star/{kind}/{id}', static function (array $p): Response {
            $uid = (int) Session::current()['user_id'];
            if (!in_array($p['kind'], ['track', 'folder'], true) || !ctype_digit($p['id'])) {
                return Response::notFound();
            }
            $key = [$uid, $p['kind'], (int) $p['id']];
            $mine = $p['kind'] === 'track' ? \Laf\Web\Library::ownIds($uid, [$key[2]]) !== []
                : in_array((int) Db::value('SELECT music_folder_id FROM folder WHERE id = ?', [$key[2]]), \Laf\Web\Library::folders($uid), true);
            if (!$mine) {
                return Response::notFound();
            }
            if (Db::value('SELECT 1 FROM star WHERE user_id = ? AND kind = ? AND ref_id = ?', $key)) {
                Db::run('DELETE FROM star WHERE user_id = ? AND kind = ? AND ref_id = ?', $key);
                return Response::json(['starred' => false]);
            }
            Db::run('INSERT INTO star (user_id, kind, ref_id, starred_at) VALUES (?, ?, ?, ?)', array_merge($key, [Db::now()]));
            return Response::json(['starred' => true]);
        });

        // Web player reports: now playing, and a play once 50% or 4 minutes was heard.
        $r->post('/player/now-playing/{id}', static function (array $p): Response {
            $uid = (int) Session::current()['user_id'];
            if (!\Laf\Web\Library::ownIds($uid, [$p['id']])) {
                return Response::notFound();
            }
            \Laf\Media\Plays::nowPlaying($uid, (int) $p['id'], 'web');
            return Response::json(['ok' => true]);
        });
        $r->post('/player/played/{id}', static function (array $p): Response {
            $uid = (int) Session::current()['user_id'];
            if (!\Laf\Web\Library::ownIds($uid, [$p['id']])) {
                return Response::notFound();
            }
            \Laf\Media\Plays::record($uid, (int) $p['id'], 'web');
            return Response::json(['ok' => true]);
        });
        // Gapless-engine fallbacks, reported so they can be diagnosed on devices without a
        // console (iPhone: every track fell back to <audio>). Audit log, 30/user/hour.
        $r->post('/player/error', static function (): Response {
            $d = json_decode((string) file_get_contents('php://input'), true);
            if (!is_array($d)) {
                return Response::json(['ok' => false], 400);
            }
            $uid = (int) Session::current()['user_id'];
            $recent = (int) \Laf\Db::value("SELECT COUNT(*) FROM audit WHERE event = 'player_error' AND user_id = ? AND at > ?",
                [$uid, gmdate('Y-m-d H:i:s', time() - 3600)]);
            if ($recent < 30) {
                $keep = [];
                foreach (['track', 'format', 'fallback', 'error', 'webcodecs'] as $k) {
                    if (isset($d[$k]) && is_scalar($d[$k])) {
                        $keep[$k] = mb_substr((string) $d[$k], 0, 300);
                    }
                }
                $keep['ua'] = mb_substr((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 200);
                Audit::log('player_error', $uid, $keep);
            }
            return Response::json(['ok' => true]);
        });

        // --- Settings → Devices: browser sessions and app passwords ----------
        $r->get('/settings/devices', static fn (): Response => self::devices(null));

        $r->post('/settings/devices/app-password', static function (): Response {
            $s = Session::current();
            if (!Session::recentTotp()) {
                return self::devices(null, 'Confirm with your two-factor code first.');
            }
            $canDl = (bool) Db::value('SELECT can_download FROM user WHERE id = ?', [$s['user_id']]);
            $scope = ($canDl && ($_POST['scope'] ?? '') === 'stream_download') ? 'stream_download' : 'stream';
            $plain = Users::createAppPassword((int) $s['user_id'], (string) ($_POST['name'] ?? ''), $scope);
            return self::devices($plain);
        });

        $r->post('/settings/devices/app-password/{id}/revoke', static function (array $p): Response {
            Users::revokeAppPassword((int) Session::current()['user_id'], (int) $p['id']);
            return Response::redirect('/settings/devices');
        });

        $r->post('/settings/devices/session/{hex}/revoke', static function (array $p): Response {
            $s = Session::current();
            if (preg_match('/^[0-9a-f]{64}$/', $p['hex'])) {
                Db::run('UPDATE session SET revoked_at = ? WHERE id_hash = ? AND user_id = ? AND revoked_at IS NULL', [Db::now(), hex2bin($p['hex']), $s['user_id']]);
                Audit::log('session_revoked', (int) $s['user_id']);
            }
            return Response::redirect('/settings/devices');
        });

        $r->post('/settings/reauth', static function (): Response {
            $s = Session::current();
            $user = Db::one('SELECT * FROM user WHERE id = ?', [$s['user_id']]);
            if (!$user || Users::lockedOut((string) $user['username'])) {
                return self::devices(null, 'Too many attempts. Try again in 15 minutes.');
            }
            // 2FA users confirm with a code; users without 2FA with their password.
            $ok = $user['totp_enabled']
                ? Users::checkTotp($user, (string) ($_POST['code'] ?? ''))
                : Users::checkPassword((string) $user['username'], (string) ($_POST['password'] ?? '')) !== null;
            if ($ok) {
                Session::markTotp();
                return Response::redirect('/settings/' . self::reauthBack());
            }
            Users::recordFailure((string) $user['username'], $user['totp_enabled'] ? 'reauth_totp' : 'reauth_password');
            return self::devices(null, $user['totp_enabled'] ? "That code didn't match." : "That password didn't match.");
        });

        // --- Settings → Library health (admin) ------------------------------
        $r->get('/settings/health.csv', static fn (): Response => \Laf\Web\HealthPage::csv());
        $r->get('/settings/health', static fn (): Response => \Laf\Web\HealthPage::show(null, 1, false));
        $r->get('/settings/health/{rest*}', static function (array $p): Response {
            // /settings/health[/ignored][/<check-slug>][/<page>]
            $seg = array_values(array_filter(explode('/', $p['rest']), static fn ($x) => $x !== ''));
            $ignored = ($seg[0] ?? '') === 'ignored';
            if ($ignored) {
                array_shift($seg);
            }
            $page = 1;
            if ($seg && ctype_digit((string) end($seg))) {
                $page = (int) array_pop($seg);
            }
            if (count($seg) > 1) {
                return Response::notFound();
            }
            return \Laf\Web\HealthPage::show($seg[0] ?? null, $page, $ignored);
        });
        $r->post('/settings/health/issue/{id}/{action}', static fn (array $p): Response => in_array($p['action'], ['ignore', 'unignore'], true)
            ? \Laf\Web\HealthPage::setIgnored((int) $p['id'], $p['action'] === 'ignore')
            : Response::notFound());

        // --- Settings → Libraries (admin) -------------------------------------
        $r->get('/settings/libraries', static fn (): Response => \Laf\Web\LibrariesPage::show());
        $r->post('/settings/libraries', static fn (): Response => \Laf\Web\LibrariesPage::add());
        $r->get('/settings/libraries/{id}', static fn (array $p): Response => \Laf\Web\LibrariesPage::edit($p['id']));
        $r->post('/settings/libraries/{id}', static fn (array $p): Response => \Laf\Web\LibrariesPage::change($p['id']));
        $r->post('/settings/libraries/{id}/{action}', static fn (array $p): Response => in_array($p['action'], ['hide', 'show'], true)
            ? \Laf\Web\LibrariesPage::hide($p['id'], $p['action'] === 'hide') : Response::notFound());

        // --- Settings → Server (admin) ----------------------------------------
        $r->get('/settings/server', static fn (): Response => \Laf\Web\ServerPage::show());
        $r->get('/settings/server/check', static fn (): Response => \Laf\Web\ServerPage::show(true));
        $r->post('/settings/server', static fn (): Response => \Laf\Web\ServerPage::save());
        $r->post('/settings/server/scan', static fn (): Response => \Laf\Web\ServerPage::scan());

        // --- Settings → Audit (admin): /settings/audit[/<tab>][/<page>] ------
        $r->get('/settings/audit', static fn (): Response => \Laf\Web\AuditPage::show(null, 1));
        $r->get('/settings/audit/{rest*}', static fn (array $p): Response => preg_match('~^(?:([a-z]+)(?:/|$))?(\d{1,6})?$~', $p['rest'], $m)
            ? \Laf\Web\AuditPage::show(($m[1] ?? '') !== '' ? $m[1] : null, (int) ($m[2] ?? 1)) : Response::notFound());

        // --- Settings → Personal ----------------------------------------------
        // Share links: create (JSON), list and revoke (Settings > Shares).
        $r->post('/shares/new', static function (): Response {
            $b = json_decode((string) file_get_contents('php://input'), true) ?: $_POST;
            try {
                $sh = \Laf\Web\Shares::create(Session::current(), (string) ($b['kind'] ?? ''), (int) ($b['id'] ?? 0), (int) ($b['days'] ?? 30));
                return Response::json($sh);
            } catch (\InvalidArgumentException $e) {
                return Response::json(['error' => $e->getMessage()], 400);
            }
        });
        $r->get('/settings/shares', static fn (): Response => \Laf\Web\Page::settingsPage('settings_shares', ['s' => Session::current(), 'shares' => \Laf\Web\Shares::listFor(Session::current())]));
        $r->post('/settings/shares/{id}/revoke', static function (array $p): Response {
            if (ctype_digit($p['id'])) {
                \Laf\Web\Shares::revoke((int) $p['id'], Session::current());
            }
            return Response::redirect('/settings/shares');
        });

        // The left column (switcher, view toggle, index), redrawn in place by the page script.
        $r->get('/sidebar', static fn (): Response => new Response(View::fetch('_sidebar', \Laf\Web\Page::sidebarVars(Session::current())), 200,
            ['Content-Type' => 'text/html; charset=utf-8']));

        // Left index for additional libraries: artists or folders (Browse folders / artists).
        $r->post('/sidebar/{mode}', static function (array $p): Response {
            $s = Session::current();
            if (!in_array($p['mode'], ['artists', 'folders'], true)) {
                return Response::notFound();
            }
            $set = \Laf\Web\Page::settings($s);
            $set['sidebar_folders'] = $p['mode'] === 'folders';
            Session::saveSettings($set);
            return Response::json(['ok' => true]);
        });

        // Folder view sort (additional libraries), remembered per user.
        $r->post('/folder-sort/{key}', static function (array $p): Response {
            $s = Session::current();
            if (!isset(\Laf\Web\Library::FOLDER_SORTS[$p['key']])) {
                return Response::notFound();
            }
            $set = \Laf\Web\Page::settings($s);
            $set['folder_sort'] = $p['key'];
            Session::saveSettings($set);
            return Response::json(['ok' => true]);
        });

        // Library switcher: which library the index, home lists and search target.
        $r->post('/library/{id}', static function (array $p): Response {
            $s = Session::current();
            $libs = \Laf\Web\Library::libraries((int) $s['user_id']);
            if (!ctype_digit($p['id']) || !in_array((int) $p['id'], array_column($libs, 'id'), true)) {
                return Response::notFound();
            }
            $set = \Laf\Web\Page::settings($s);
            $set['library'] = (int) $p['id'];
            Session::saveSettings($set);
            // From the page script (fetch): no reload, the player keeps going. Plain form: redirect.
            return isset($_SERVER['HTTP_X_CSRF_TOKEN']) ? Response::json(['ok' => true]) : Response::redirect('/');
        });

        $r->get('/settings/personal', static fn (): Response => \Laf\Web\Page::settingsPage('settings_personal', ['s' => Session::current(), 'set' => \Laf\Web\Page::settings(Session::current()), 'saved' => false]));
        $r->post('/settings/personal', static function (): Response {
            $s = Session::current();
            $set = [
                'sidebar_index' => isset($_POST['sidebar_index']),
                'share_playing' => isset($_POST['share_playing']),
                'default_list' => array_key_exists((string) ($_POST['default_list'] ?? ''), \Laf\Web\Pages::HOME_TABS) ? (string) $_POST['default_list'] : 'recently-added',
                'theme' => array_key_exists((string) ($_POST['theme'] ?? ''), \Laf\Web\Page::THEMES) ? (string) $_POST['theme'] : 'dark',
                'look' => array_key_exists((string) ($_POST['look'] ?? ''), \Laf\Web\Page::LOOKS) ? (string) $_POST['look'] : \Laf\Web\Page::look($s),
            ] + \Laf\Web\Page::settings($s);   // keeps the library choice
            Session::saveSettings($set);
            return \Laf\Web\Page::settingsPage('settings_personal', ['s' => Session::current(), 'set' => $set, 'saved' => true]);
        });

        // --- Settings → Password (own), Users (admin) ---------------------------
        $r->get('/settings/password', static fn (): Response => \Laf\Web\Page::settingsPage('settings_password', ['s' => Session::current(), 'error' => null, 'done' => false]));
        $r->post('/settings/password', static function (): Response {
            $s = Session::current();
            $err = Users::changeOwnPassword($s, (string) ($_POST['current'] ?? ''), (string) ($_POST['new'] ?? ''), (string) ($_POST['again'] ?? ''), isset($_POST['revoke_apps']));
            if ($err === null && $s['must_change_password']) {
                return Response::redirect('/');
            }
            return \Laf\Web\Page::settingsPage('settings_password', ['s' => Session::current(), 'error' => $err, 'done' => $err === null], $err === null ? 200 : 400);
        });
        $usersPage = static function (?string $notice = null, ?array $temp = null): Response {
            $s = Session::current();
            if (($s['role'] ?? '') !== 'admin') {
                return Response::html('<h1>Admins only</h1>', 403);
            }
            return \Laf\Web\Page::settingsPage('settings_users', ['s' => $s, 'notice' => $notice, 'temp' => $temp, 'recent' => Session::recentTotp(),
                'proxy' => Net::unlistedProxy(),
                'libraries' => \Laf\Libraries::all(),
                'grants' => array_reduce(Db::all('SELECT user_id, music_folder_id FROM user_folder'), static function (array $c, array $r): array { $c[(int) $r['user_id']][] = (int) $r['music_folder_id']; return $c; }, []),
                'users' => Db::all('SELECT u.id, u.username, u.role, u.totp_enabled, u.must_change_password, u.disabled_at, u.created_at, u.can_download, u.can_share,
                                           (SELECT MAX(last_seen_at) FROM session x WHERE x.user_id = u.id) last_seen,
                                           (SELECT COUNT(*) FROM app_password a WHERE a.user_id = u.id AND a.revoked_at IS NULL) apps
                                    FROM user u ORDER BY u.username')]);
        };
        $r->get('/settings/users', static fn (): Response => $usersPage());
        $r->post('/settings/users/new', static function () use ($usersPage): Response {
            $s = Session::current();
            if (($s['role'] ?? '') !== 'admin' || !Session::recentTotp()) {
                return $usersPage("Confirm it's you first, then try again.");
            }
            try {
                $name = trim((string) ($_POST['username'] ?? ''));
                $temp = Users::adminCreate($name, (string) ($_POST['role'] ?? 'user'), (int) $s['user_id']);
                return $usersPage(null, ['user' => $name, 'password' => $temp]);
            } catch (\Throwable $e) {
                return $usersPage('Could not create the user: ' . ($e instanceof \InvalidArgumentException ? $e->getMessage() : 'that name may be taken'));
            }
        });
        $r->post('/settings/users/{id}/{action}', static function (array $p) use ($usersPage): Response {
            $s = Session::current();
            if (($s['role'] ?? '') !== 'admin' || !Session::recentTotp()) {
                return $usersPage("Confirm it's you first, then try again.");
            }
            $target = ctype_digit($p['id']) ? Db::one('SELECT id, username FROM user WHERE id = ?', [(int) $p['id']]) : null;
            if (!$target) {
                return Response::notFound();
            }
            $id = (int) $target['id'];
            $self = $id === (int) $s['user_id'];
            switch ($p['action']) {
                case 'temp-password':
                    return $usersPage(null, ['user' => $target['username'], 'password' => Users::adminTemporaryPassword($id, (int) $s['user_id'], isset($_POST['revoke_apps']))]);
                case 'force-change':
                    Users::adminSetFlag($id, 'must_change', true, (int) $s['user_id']);
                    return $usersPage("{$target['username']} must change their password at next login.");
                case 'unforce-change':
                    Users::adminSetFlag($id, 'must_change', false, (int) $s['user_id']);
                    return $usersPage("{$target['username']} no longer has to change their password.");
                case 'disable':
                    if ($self) {
                        return $usersPage("You can't disable your own account.");
                    }
                    Users::adminSetFlag($id, 'disabled', true, (int) $s['user_id']);
                    return $usersPage("{$target['username']} is disabled and signed out everywhere.");
                case 'enable':
                    Users::adminSetFlag($id, 'disabled', false, (int) $s['user_id']);
                    return $usersPage("{$target['username']} is enabled.");
                case 'libraries':
                    Users::adminSetLibraries($id, (array) ($_POST['lib'] ?? []), (int) $s['user_id']);
                    return $usersPage("Libraries for {$target['username']} saved.");
                case 'allow-share':
                case 'deny-share':
                    Users::adminSetFlag($id, 'can_share', $p['action'] === 'allow-share', (int) $s['user_id']);
                    return $usersPage($p['action'] === 'allow-share'
                        ? "{$target['username']} may create share links."
                        : "{$target['username']} can no longer create share links; their existing links stop working.");
                case 'allow-download':
                case 'deny-download':
                    Users::adminSetFlag($id, 'can_download', $p['action'] === 'allow-download', (int) $s['user_id']);
                    return $usersPage($p['action'] === 'allow-download'
                        ? "{$target['username']} may download (with a 'stream + download' app password)."
                        : "{$target['username']} can no longer download; existing download app passwords now only stream.");
            }
            return Response::notFound();
        });

        // --- Settings → Security: TOTP enrolment for users without it --------
        $r->get('/settings/security', static function (): Response {
            $s = Session::current();
            return \Laf\Web\Page::settingsPage('settings_security', ['s' => $s, 'secret' => null, 'uri' => null, 'error' => null]);
        });
        $r->post('/settings/security/totp/begin', static function (): Response {
            $s = Session::current();
            if (!Session::recentTotp()) {
                return \Laf\Web\Page::settingsPage('settings_security', ['s' => $s, 'secret' => null, 'uri' => null, 'error' => "Confirm it's you first, then try again."]);
            }
            $secret = Users::beginTotp((int) $s['user_id']);
            return \Laf\Web\Page::settingsPage('settings_security', ['s' => Session::current(), 'secret' => $secret, 'uri' => Totp::uri($secret, (string) $s['username']), 'error' => null]);
        });
        $r->post('/settings/security/totp/confirm', static function (): Response {
            $s = Session::current();
            if (Users::lockedOut((string) $s['username'])) {
                return \Laf\Web\Page::settingsPage('settings_security', ['s' => $s, 'secret' => null, 'uri' => null, 'error' => 'Too many attempts. Try again in 15 minutes.']);
            }
            if (Users::confirmTotp((int) $s['user_id'], (string) ($_POST['code'] ?? ''))) {
                Session::markTotp();
                return \Laf\Web\Page::settingsPage('settings_security', ['s' => Session::current(), 'secret' => null, 'uri' => null, 'error' => null, 'codes' => Users::newRecoveryCodes((int) $s['user_id'])]);
            }
            Users::recordFailure((string) $s['username'], 'totp_confirm');
            // Same secret again: the authenticator already has it, so only the code needs retyping.
            $secret = Session::recentTotp() ? Users::pendingTotp((int) $s['user_id']) : null;
            return \Laf\Web\Page::settingsPage('settings_security', ['s' => $s, 'secret' => $secret, 'uri' => $secret === null ? null : Totp::uri($secret, (string) $s['username']),
                'error' => $secret === null ? "That code didn't match. Start again." : "That code didn't match. Enter the newest one."]);
        });

        $r->post('/settings/security/recovery-codes', static function (): Response {
            $s = Session::current();
            if (!$s['totp_enabled'] || !Session::recentTotp()) {
                return \Laf\Web\Page::settingsPage('settings_security', ['s' => $s, 'secret' => null, 'uri' => null, 'error' => "Confirm it's you first, then try again."]);
            }
            return \Laf\Web\Page::settingsPage('settings_security', ['s' => Session::current(), 'secret' => null, 'uri' => null, 'error' => null, 'codes' => Users::newRecoveryCodes((int) $s['user_id'])]);
        });

        // --- Search, starred, playing, playlists --------------------------------
        $r->get('/search', static fn (): Response => \Laf\Web\Pages::search(''));
        $r->get('/search/{q*}', static fn (array $p): Response => \Laf\Web\Pages::search($p['q']));
        $r->get('/starred', static fn (): Response => \Laf\Web\Pages::starred());
        $r->get('/stats', static fn (): Response => \Laf\Web\Stats::show('30-days', false));
        $r->get('/stats/everyone', static fn (): Response => \Laf\Web\Stats::show('30-days', true));
        $r->get('/stats/everyone/{period}', static fn (array $p): Response => \Laf\Web\Stats::show($p['period'], true));
        $r->get('/stats/{period}', static fn (array $p): Response => \Laf\Web\Stats::show($p['period'], false));
        $r->get('/playing', static fn (): Response => \Laf\Web\Pages::playing());
        $r->get('/playing.json', static fn (): Response => Response::json(array_map(static fn ($n) => [
            'user' => $n['username'], 'client' => $n['client'], 'title' => $n['title'], 'artist' => $n['artist'], 'album' => $n['album'],
            'url' => '/' . $n['url_path'], 'cover' => $n['sha1'] ? "/cover/{$n['sha1']}/80" : null,
            'ago' => max(0, (int) round((time() - strtotime($n['started_at'] . ' UTC')) / 60)),
        ], \Laf\Web\Library::nowPlaying((int) Session::current()['user_id']))));
        $r->get('/playlists', static fn (): Response => \Laf\Web\Pages::playlists());
        $r->get('/playlists.json', static fn (): Response => Response::json(array_map(static fn ($p) => ['id' => (int) $p['id'], 'name' => $p['name'], 'mine' => (int) $p['owner_id'] === (int) Session::current()['user_id']], \Laf\Web\Playlists::visible((int) Session::current()['user_id']))));
        $r->get('/playlist/{id}', static fn (array $p): Response => ctype_digit($p['id']) ? \Laf\Web\Pages::playlist((int) $p['id']) : Response::notFound());
        $r->get('/playlist/{id}/{slug}', static fn (array $p): Response => ctype_digit($p['id']) ? \Laf\Web\Pages::playlist((int) $p['id']) : Response::notFound());

        // Playlist edits (JSON bodies from app.js). Owner or admin only; copy is open to anyone who can see it.
        $body = static fn (): array => json_decode((string) file_get_contents('php://input'), true) ?: $_POST;
        $r->post('/playlists/new', static function () use ($body): Response {
            if (!self::mayPlaylist()) {
                return Response::json(['error' => 'playlists are turned off for your account'], 403);
            }
            $b = $body();
            $id = \Laf\Web\Playlists::create((int) Session::current()['user_id'], (string) ($b['name'] ?? ''), (string) ($b['visibility'] ?? 'private'), (array) ($b['tracks'] ?? []));
            return Response::json(['id' => $id, 'url' => "/playlist/$id"]);
        });
        $r->post('/playlist/{id}/{action}', static function (array $p) use ($body): Response {
            $s = Session::current();
            $pl = ctype_digit($p['id']) ? \Laf\Web\Playlists::get((int) $p['id'], (int) $s['user_id']) : null;
            if (!$pl) {
                return Response::json(['error' => 'not found'], 404);
            }
            if (!self::mayPlaylist()) {
                return Response::json(['error' => 'playlists are turned off for your account'], 403);
            }
            $b = $body();
            $id = (int) $pl['id'];
            if ($p['action'] === 'copy') {
                $new = \Laf\Web\Playlists::create((int) $s['user_id'], 'Copy of ' . $pl['name'], 'private', \Laf\Web\Playlists::trackIds($id));
                return Response::json(['id' => $new, 'url' => "/playlist/$new"]);
            }
            if (!\Laf\Web\Playlists::canEdit($pl, $s)) {
                return Response::json(['error' => 'only the owner can change this playlist'], 403);
            }
            switch ($p['action']) {
                case 'add':
                    \Laf\Web\Playlists::addVisible($id, (int) $s['user_id'], (array) ($b['tracks'] ?? []));
                    break;
                case 'set':      // remove + reorder: the client sends the full new order
                    \Laf\Web\Playlists::setVisibleOrder($id, (int) $s['user_id'], (array) ($b['tracks'] ?? []));
                    break;
                case 'update':
                    \Laf\Web\Playlists::update($id, (string) ($b['name'] ?? $pl['name']), $b['comment'] ?? $pl['comment'], (string) ($b['visibility'] ?? $pl['visibility']));
                    break;
                case 'delete':
                    \Laf\Web\Playlists::delete($id, (int) $s['user_id']);
                    return Response::json(['ok' => true, 'url' => '/playlists']);
                default:
                    return Response::json(['error' => 'unknown action'], 404);
            }
            return Response::json(['ok' => true]);
        });

        // Play all / Shuffle on a folder that holds albums: the songs beneath it.
        $r->get('/player/folder/{id}', static function (array $p): Response {
            $max = 1000;
            $rows = \Laf\Web\Library::tracksBelow((int) $p['id'], (int) Session::current()['user_id'], $max + 1, ($_GET['shuffle'] ?? '') === '1');
            return Response::json(['tracks' => \Laf\Web\Library::playerTracksFromRows(array_slice($rows, 0, $max)), 'more' => count($rows) > $max]);
        });

        // Play queue persistence (same tables as the API's savePlayQueue: carries over to AVSub).
        $r->get('/player/queue', static function (): Response {
            $uid = (int) Session::current()['user_id'];
            $q = Db::one('SELECT current_track_id, position_ms FROM play_queue WHERE user_id = ?', [$uid]);
            $rows = \Laf\Web\Library::trackRows($uid, 'pq.user_id = ?', [$uid], 'pq.position', '', 'JOIN play_queue_track pq ON pq.track_id = t.id');
            $tracks = \Laf\Web\Library::playerTracksFromRows($rows);
            $index = 0;
            foreach ($tracks as $i => $t) {
                if ($q && $t['id'] === (int) $q['current_track_id']) {
                    $index = $i;
                    break;
                }
            }
            return Response::json(['tracks' => $tracks, 'index' => $index, 'position' => $q ? (int) $q['position_ms'] / 1000 : 0]);
        });
        $r->post('/player/queue', static function () use ($body): Response {
            $uid = (int) Session::current()['user_id'];
            $b = $body();
            $ids = array_slice(array_values(array_filter(array_map('intval', (array) ($b['tracks'] ?? [])))), 0, 5000);
            $own = array_flip(\Laf\Web\Library::ownIds($uid, $ids));
            Db::tx(static function () use ($uid, $ids, $own, $b): void {
                Db::run('DELETE FROM play_queue_track WHERE user_id = ?', [$uid]);
                foreach ($ids as $pos => $tid) {
                    if (!isset($own[$tid])) {
                        continue;
                    }
                    Db::run('INSERT INTO play_queue_track (user_id, position, track_id) SELECT ?, ?, id FROM track WHERE id = ?', [$uid, $pos, $tid]);
                }
                $cur = $ids[(int) ($b['index'] ?? 0)] ?? null;
                $cur = isset($own[$cur]) ? $cur : null;
                Db::run('INSERT INTO play_queue (user_id, current_track_id, position_ms, changed_at, changed_by) VALUES (?, ?, ?, ?, ?)
                         ON DUPLICATE KEY UPDATE current_track_id = VALUES(current_track_id), position_ms = VALUES(position_ms), changed_at = VALUES(changed_at), changed_by = VALUES(changed_by)',
                    [$uid, $cur, (int) round(((float) ($b['position'] ?? 0)) * 1000), Db::now(), 'web']);
            });
            return Response::json(['ok' => true]);
        });

        // --- Folders at their friendly URL (must stay the last route) ----------
        $r->get('/index/{letter}', static fn (array $p): Response => \Laf\Web\Pages::index($p['letter']));
        $r->get('/lib/{rest*}', static fn (array $p): Response => \Laf\Web\Pages::lib($p['rest']));
        $r->get('/{path*}', static fn (array $p): Response => \Laf\Web\Pages::folder($p['path']));
    }

    private static function mayPlaylist(): bool
    {
        return (bool) Db::value('SELECT can_playlist FROM user WHERE id = ?', [Session::current()['user_id']]);
    }

    private static function alertAdminLogin(array $user): void
    {
        \Laf\Scan\Alerts::record('Admin login', "Admin '{$user['username']}' logged in from " . Net::clientIp() . ' (' . Net::userAgent() . ').', 'admin_login');
    }

    /** The settings page that asked you to confirm it's you, and gets you back after. */
    private static function reauthBack(): string
    {
        $b = $_POST['back'] ?? $_GET['back'] ?? '';
        return in_array($b, ['users', 'security', 'server', 'libraries'], true) ? $b : 'devices';
    }

    private static function devices(?string $newPassword, ?string $error = null): Response
    {
        $s = Session::current();
        return \Laf\Web\Page::settingsPage('settings_devices', [
            's' => $s,
            'sessions' => Db::all('SELECT HEX(id_hash) hex, label, ip, created_at, last_seen_at, expires_at, id_hash = ? AS current FROM session WHERE user_id = ? AND revoked_at IS NULL AND expires_at > UTC_TIMESTAMP() ORDER BY last_seen_at DESC', [$s['id_hash'], $s['user_id']]),
            'apps' => Db::all('SELECT id, name, scope, created_at, last_used_at, last_used_ip FROM app_password WHERE user_id = ? AND revoked_at IS NULL ORDER BY created_at DESC', [$s['user_id']]),
            'newPassword' => $newPassword,
            'error' => $error,
            'recent' => Session::recentTotp(),
            'back' => self::reauthBack(),
            'canDownload' => (bool) Db::value('SELECT can_download FROM user WHERE id = ?', [$s['user_id']]),
        ]);
    }
}
