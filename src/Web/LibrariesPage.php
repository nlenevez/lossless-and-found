<?php
declare(strict_types=1);

namespace Laf\Web;

use Laf\Auth\Session;
use Laf\Http\Response;
use Laf\LibraryAdmin;
use Laf\Scan\Request;

/** Settings → Libraries (admins). */
final class LibrariesPage
{
    public static function show(?string $error = null, ?string $notice = null, array $new = [], int $status = 200): Response
    {
        return self::isAdmin() ? self::page('settings_libraries', ['error' => $error, 'notice' => $notice, 'new' => $new + ['name' => '', 'kind' => 'extra', 'folder' => '', 'everyone' => false]], $status) : self::refused();
    }

    public static function edit(string $id, ?string $error = null, array $typed = [], int $status = 200): Response
    {
        if (!self::isAdmin()) {
            return self::refused();
        }
        $lib = LibraryAdmin::fixed() ? null : (LibraryAdmin::all()[(int) $id] ?? null);
        return $lib === null ? Response::notFound() : self::page('settings_library', ['lib' => $lib, 'error' => $error, 'typed' => $typed + ['name' => $lib['name'], 'folders' => $lib['folders'], 'more' => '']], $status);
    }

    public static function add(): Response
    {
        $new = ['name' => self::text('name'), 'kind' => self::text('kind') === 'main' ? 'main' : 'extra', 'folder' => self::text('folder'), 'everyone' => isset($_POST['everyone'])];
        return self::try(static function (int $by) use ($new): string {
            LibraryAdmin::add($new['name'], $new['kind'], $new['folder'], $new['everyone'], $by);
            return "\u{201C}" . trim($new['name']) . "\u{201D} is added. Its songs appear after the next scan, which starts within a minute.";
        }, static fn (string $e): Response => self::show($e, null, $new, 422), true);
    }

    public static function change(string $id): Response
    {
        $folders = array_filter((array) ($_POST['folder'] ?? []), 'is_string');
        $typed = ['name' => self::text('name'), 'more' => self::text('more'), 'folders' => $folders];
        return self::try(static function (int $by) use ($id, $typed): string {
            LibraryAdmin::change((int) $id, $typed['name'], $typed['folders'], $typed['more'], $by);
            return "\u{201C}" . trim($typed['name']) . "\u{201D} is saved.";
        }, static fn (string $e): Response => self::edit($id, $e, $typed, 422), true);
    }

    public static function hide(string $id, bool $hidden): Response
    {
        return self::try(static function (int $by) use ($id, $hidden): string {
            LibraryAdmin::setHidden((int) $id, $hidden, $by);
            return $hidden ? 'Hidden. Its playlists, stars and play counts are kept.' : 'It is back.';
        }, static fn (string $e): Response => self::show($e, status: 422), !$hidden);
    }

    /** Runs a change for an admin who has just confirmed it's them. */
    private static function try(callable $do, callable $failed, bool $scan): Response
    {
        if (!self::isAdmin()) {
            return self::refused();
        }
        if (!Session::recentTotp()) {
            return self::show("Confirm it's you first, then try again.", status: 403);
        }
        $s = Session::current();
        try {
            $notice = $do((int) $s['user_id']);
        } catch (\InvalidArgumentException $e) {
            return $failed($e->getMessage());
        } catch (\PDOException $e) {   // rolled back
            error_log('laf: library not changed: ' . $e->getMessage());
            return $failed('That could not be saved, and nothing was changed. The reason is in the PHP log.');
        }
        if ($scan) {
            Request::add((int) $s['user_id'], (string) $s['username'], 'settings');
        }
        return self::show(null, $notice);
    }

    private static function page(string $template, array $vars, int $status): Response
    {
        $fixed = LibraryAdmin::fixed();
        $recent = Session::recentTotp();
        return Page::settingsPage($template, $vars + ['s' => Session::current(), 'libraries' => LibraryAdmin::all(), 'fixed' => $fixed, 'recent' => $recent,
            'roots' => array_keys(LibraryAdmin::roots()), 'suggestions' => !$fixed && $recent ? LibraryAdmin::suggestions() : []], $status);
    }

    private static function text(string $field): string
    {
        return is_string($_POST[$field] ?? null) ? $_POST[$field] : '';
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
