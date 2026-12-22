<?php
declare(strict_types=1);

namespace Laf\Web;

use Laf\Auth\Session;
use Laf\Http\Response;
use Laf\Http\View;

/**
 * Library pages render into the persistent shell (top bar, left index, player bar).
 * In-app navigation fetches with "X-Partial: 1" and gets only the main pane, so the
 * player never reloads (Subsonic used frames for this). Direct loads get the full shell.
 */
final class Page
{
    /** Personal setting 'theme' => label. 'system' follows the device's light/dark setting. */
    public const THEMES = ['dark' => 'Dark', 'light' => 'Light', 'system' => 'Match my device'];

    /**
     * Personal setting 'look' => label: layout, colours and icons (public/assets/css/looks/).
     * Every look has a dark and a light version, so this is separate from 'theme'.
     */
    public const LOOKS = ['classic' => 'Classic', 'marigold' => 'Marigold', 'shelf' => 'Shelf', 'sleeve' => 'Sleeve'];

    /** data-look for <html>: the user's choice, else the site's (Settings > Server). */
    public static function look(?array $s): string
    {
        $l = $s ? (string) self::settings($s)['look'] : self::defaultLook();
        return isset(self::LOOKS[$l]) ? $l : 'classic';
    }

    private static function defaultLook(): string
    {
        return (string) \Laf\Config::get('default_look');
    }

    /**
     * The look stylesheets. All are linked, only the current look's apply (media), so
     * app.js can change the look without a reload that would stop the music.
     */
    public static function lookStyles(string $look): string
    {
        $out = '';
        $sheets = ['base' => array_values(array_diff(array_keys(self::LOOKS), ['classic']))];
        foreach ($sheets['base'] as $l) {
            $sheets[$l] = [$l];
        }
        foreach ($sheets as $file => $for) {
            $out .= '<link rel="stylesheet" href="' . \Laf\Http\e(\Laf\Http\asset("/assets/css/looks/$file.css")) . '" data-looks="' . implode(' ', $for)
                . '" media="' . (in_array($look, $for, true) ? 'all' : 'not all') . "\">\n";
        }
        return $out;
    }

    /** data-theme for <html>: the user's choice; pages without a user follow the device. */
    public static function theme(?array $s): string
    {
        $t = $s ? (string) self::settings($s)['theme'] : 'system';
        return isset(self::THEMES[$t]) ? $t : 'dark';
    }

    public static function render(string $template, array $vars, string $title, string $nav = '', int $status = 200): Response
    {
        $s = Session::current();
        $vars += ['s' => $s];
        $main = View::fetch($template, $vars);
        // Admins see a scan problem where they will notice it, not only on the audit page.
        if (($s['role'] ?? '') === 'admin' && $nav === 'home' && AuditPage::scanProblem() !== null) {
            $main = '<p class="notice" role="alert"><a href="/settings/audit/problems">Scanning has a problem</a>, so new music may be missing.</p>' . $main;
        } elseif ($nav === 'home' && ($first = SetupPage::firstScan(($s['role'] ?? '') === 'admin')) !== null) {
            $main = '<p class="notice calm" role="status">' . \Laf\Http\e($first) . ' <a href="/">Refresh</a></p>' . $main;
        }
        $fullTitle = $title === '' ? 'Lossless and Found' : "$title · Lossless and Found";
        if (($_SERVER['HTTP_X_PARTIAL'] ?? '') === '1') {
            return new Response($main, $status, [
                'Content-Type' => 'text/html; charset=utf-8',
                'X-Page-Title' => rawurlencode($fullTitle),
                'X-Page-Nav' => $nav,
                'X-Look' => self::look($s),
                'X-Theme' => self::theme($s),   // a theme change in Personal settings applies at once
                'Vary' => 'X-Partial',
            ]);
        }
        $settings = self::settings($s);
        $shell = View::fetch('layout', [
            's' => $s, 'main' => $main, 'title' => $fullTitle, 'nav' => $nav,
        ] + self::sidebarVars($s));
        return new Response($shell, $status, ['Content-Type' => 'text/html; charset=utf-8', 'Vary' => 'X-Partial']);
    }

    /**
     * Settings pages render inside the player shell like every other page, so opening
     * Settings never stops playback. The forced "choose a new
     * password" page at first login stays a standalone page, and so does an admin's two-factor setup.
     */
    public static function settingsPage(string $template, array $vars, int $status = 200): Response
    {
        $s = $vars['s'] ?? Session::current();
        if (($template === 'settings_password' && !empty($s['must_change_password']))
            || ($template === 'settings_security' && \Laf\Auth\Session::mustEnrol($s))) {
            return View::render($template, $vars, $status);
        }
        $titles = ['settings_personal' => 'Personal', 'settings_devices' => 'Devices', 'settings_password' => 'Password',
            'settings_shares' => 'Shares', 'settings_security' => 'Two-factor', 'settings_users' => 'Users', 'settings_health' => 'Library health', 'settings_audit' => 'Audit', 'settings_server' => 'Server', 'settings_libraries' => 'Libraries', 'settings_library' => 'Libraries'];
        return self::render($template, $vars + ['inShell' => true], 'Settings: ' . ($titles[$template] ?? ''), 'settings', $status);
    }

    /** Variables for templates/_sidebar.php (full pages and GET /sidebar). */
    public static function sidebarVars(array $s): array
    {
        $settings = self::settings($s);
        $uid = (int) $s['user_id'];
        $cur = Library::current($uid);
        $hasFolders = $cur !== null && $cur['kind'] === 'extra' && Library::hasFolders($cur);
        $folders = $settings['sidebar_folders'] && $hasFolders;
        return [
            'index' => $settings['sidebar_index'] ? ($folders ? Library::folderIndex($cur) : Library::index($uid)) : [],
            'sidebarFolders' => $folders, 'hasFolders' => $hasFolders,
            'libraries' => Library::libraries($uid), 'library' => $cur,
            'csrf' => \Laf\Auth\Session::csrf(),
        ];
    }

    /** Personal settings with Lossless and Found's defaults. */
    public static function settings(?array $s): array
    {
        $saved = json_decode((string) ($s['settings_json'] ?? ''), true) ?: [];
        return $saved + [
            'sidebar_index' => true,
            'default_list' => 'recently-added',
            'share_playing' => true,
            'show_bio' => false,
            'theme' => 'dark',
            'look' => self::defaultLook(),
            'sidebar_folders' => false,   // additional libraries: left index lists folders, not artists
        ];
    }
}
