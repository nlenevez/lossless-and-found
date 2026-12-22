<?php
declare(strict_types=1);

namespace Laf\Api;

use Laf\Audit;
use Laf\Config;
use Laf\Db;

/** System, users, scanning, and the out-of-scope features. */
final class System
{
    public const EXTENSIONS = ['formPost' => [1], 'songLyrics' => [1], 'transcodeOffset' => [1], 'apiKeyAuthentication' => [1]];

    /** Element names for the empty answers of out-of-scope reads. */
    private const EMPTY = [
        'getPodcasts' => ['podcasts', 'channel'],
        'getNewestPodcasts' => ['newestPodcasts', 'episode'],
        'getInternetRadioStations' => ['internetRadioStations', 'internetRadioStation'],
        'getVideos' => ['videos', 'video'],
        'getChatMessages' => ['chatMessages', 'chatMessage'],
        'getShares' => ['shares', 'share'],
    ];

    public static function ping(): array
    {
        return [];
    }

    public static function license(): array
    {
        return ['license' => ['valid' => true, 'email' => (string) (Lib::$user['email'] ?? '')]];
    }

    public static function extensions(): array
    {
        $out = [];
        foreach (self::EXTENSIONS as $name => $versions) {
            $out[] = ['name' => $name, 'versions' => $versions];
        }
        return ['openSubsonicExtensions' => $out];
    }

    public static function empty(Request $r, string $name): array
    {
        [$wrap, $child] = self::EMPTY[$name];
        return [$wrap => [$child => []]];
    }

    public static function refuse(): never
    {
        throw ApiError::notAuthorised('Not supported by this server');
    }

    /** Account changes need the web UI (password + TOTP); an app password never manages accounts. */
    public static function accountWrite(): never
    {
        throw ApiError::notAuthorised('Accounts are managed in the Lossless and Found web UI');
    }

    public static function user(Request $r): array
    {
        $name = $r->get('username') ?? (string) Lib::$user['username'];
        if (strcasecmp($name, (string) Lib::$user['username']) !== 0 && !Lib::admin()) {
            throw ApiError::notAuthorised();
        }
        $u = Db::one('SELECT * FROM user WHERE username = ? AND disabled_at IS NULL', [$name]);
        if (!$u) {
            throw ApiError::notFound('User not found');
        }
        return ['user' => self::userEntry($u)];
    }

    public static function users(): array
    {
        if (!Lib::admin()) {
            throw ApiError::notAuthorised();
        }
        return ['users' => ['user' => array_map([self::class, 'userEntry'], Db::all('SELECT * FROM user WHERE disabled_at IS NULL ORDER BY username'))]];
    }

    private static function userEntry(array $u): array
    {
        $self = (int) $u['id'] === Lib::$uid;
        $download = (bool) $u['can_download'] && (!$self || (Lib::$user['scope'] ?? '') === 'stream_download');
        return [
            'username' => (string) $u['username'],
            'email' => (string) ($u['email'] ?? ''),
            'scrobblingEnabled' => true,
            'maxBitRate' => (int) $u['max_bitrate'],
            'adminRole' => $u['role'] === 'admin',
            'settingsRole' => false,
            'downloadRole' => $download,
            'uploadRole' => false,
            'playlistRole' => (bool) $u['can_playlist'],
            'coverArtRole' => false,
            'commentRole' => false,
            'podcastRole' => false,
            'streamRole' => true,
            'jukeboxRole' => false,
            'shareRole' => false,
            'videoConversionRole' => false,
            'folder' => array_map('intval', array_column(Db::all("SELECT uf.music_folder_id FROM user_folder uf JOIN music_folder mf ON mf.id = uf.music_folder_id WHERE uf.user_id = ? AND mf.kind = 'main' ORDER BY uf.music_folder_id", [$u['id']]), 'music_folder_id')),
        ];
    }

    public static function scanStatus(): array
    {
        $running = (bool) Db::value("SELECT 1 FROM scan_run WHERE outcome = 'running' LIMIT 1");
        $last = Db::one("SELECT finished_at FROM scan_run WHERE outcome = 'ok' ORDER BY id DESC LIMIT 1");
        $count = (int) Db::value('SELECT COUNT(*) FROM track t JOIN folder f ON f.id = t.folder_id WHERE ' . Lib::songVisible());
        $folders = (int) Db::value('SELECT COUNT(*) FROM folder f WHERE f.present = 1 AND f.track_count > 0 AND f.music_folder_id IN (' . Lib::mfIn() . ')');
        return ['scanStatus' => [
            'scanning' => $running || is_file(Config::varDir('scan.request')),
            'count' => $count,
            'folderCount' => $folders,
            'lastScan' => Lib::date($last['finished_at'] ?? null),
        ]];
    }

    /** Never scans from php-fpm: leaves a flag for the next cron tick. */
    public static function startScan(): array
    {
        if (!Lib::admin()) {
            throw ApiError::notAuthorised();
        }
        $flag = Config::varDir('scan.request');
        if (!is_file($flag)) {
            @file_put_contents($flag, json_encode(['by' => Lib::$user['username'], 'at' => gmdate('c'), 'via' => 'api']) . "\n", LOCK_EX);
            Audit::log('scan_requested', Lib::$uid, ['via' => 'api']);
        }
        return self::scanStatus();
    }
}
