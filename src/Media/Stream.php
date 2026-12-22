<?php
declare(strict_types=1);

namespace Laf\Media;

use Laf\Config;
use Laf\Db;
use Laf\Http\Response;

/**
 * Audio delivery, shared by the Subsonic API (/rest/stream, /rest/download) and
 * the web UI (/stream/<id>).
 *
 * - Originals: X-Accel-Redirect to /_media/<music folder>/<path>; nginx sends the
 *   bytes and handles Range. PHP never reads the file.
 * - Transcodes: ffmpeg through proc_open with an argument array (no shell),
 *   streamed to the client after the response headers are sent.
 */
final class Stream
{
    public const MAX_TRANSCODES_PER_USER = 3;

    /** Target formats: content type, default and allowed bitrates (kbps). */
    public const FORMATS = [
        'mp3'  => ['type' => 'audio/mpeg', 'default' => 320, 'min' => 32, 'max' => 320],
        'opus' => ['type' => 'audio/ogg',  'default' => 192, 'min' => 32, 'max' => 256],
        'aac'  => ['type' => 'audio/aac',  'default' => 256, 'min' => 64, 'max' => 320],
        // Lossless, 16-bit, at most 48 kHz: what Sonos S1 players can decode.
        'flac' => ['type' => 'audio/flac', 'default' => 0, 'min' => 0, 'max' => 0],
    ];

    /** Sonos S1 plays these as-is when 16-bit (or lossy), at most 48 kHz and at most stereo. */
    private const SONOS_PASSTHROUGH = ['flac', 'mp3', 'm4a', 'mp4', 'aac', 'wav'];
    private const MP3_RATES = [32, 40, 48, 56, 64, 80, 96, 112, 128, 160, 192, 224, 256, 320];

    /** Sent as-is unless the client asks for a format or a lower bitrate. */
    private const PASSTHROUGH = ['flac', 'mp3', 'm4a', 'mp4', 'aac', 'wav', 'ogg', 'oga', 'opus'];

    /**
     * A present track the user may play (user_folder), with what serve() needs.
     * Never returns paths to callers outside src/Media other than inside this row.
     * Additional ('extra') libraries are web-only: the Subsonic API ($web false) never sees them.
     */
    public static function track(int $id, array $user, bool $web = false): ?array
    {
        return Db::one('SELECT t.id, t.folder_id, t.filename, t.size, t.mtime, t.suffix, t.content_type, t.codec, t.duration_s, t.bitrate_kbps, t.sample_rate, t.bit_depth, t.channels,
                               f.path AS folder_path, mf.name AS mf_name, mf.path AS mf_path
                        FROM track t JOIN folder f ON f.id = t.folder_id JOIN music_folder mf ON mf.id = f.music_folder_id
                        JOIN user_folder uf ON uf.music_folder_id = mf.id AND uf.user_id = ?
                        WHERE t.id = ? AND t.present = 1 AND f.present = 1 AND mf.enabled = 1' . ($web ? '' : " AND mf.kind = 'main'"), [(int) $user['id'], $id]);
    }

    /** Would this track be transcoded for this client with no format/bitrate asked? @return ?string target suffix */
    public static function transcodedSuffix(array $track, string $client = 'api'): ?string
    {
        if ($client === 'sonos') {
            return self::sonosPlayable($track) ? null : self::sonosTarget();
        }
        return self::playable($track, $client) ? null : ($client === 'web' ? 'opus' : 'mp3');
    }

    /**
     * Decide original vs transcode.
     * @return array{mode: string, format: ?string, bitrate: int, offset: int, kind: string}
     */
    public static function plan(array $track, array $user, array $opts): array
    {
        $format = strtolower(trim((string) ($opts['format'] ?? '')));
        $client = (string) ($opts['client'] ?? 'api');
        $offset = max(0, (int) ($opts['timeOffset'] ?? 0));
        $caps = array_filter([(int) ($opts['maxBitRate'] ?? 0), (int) ($user['max_bitrate'] ?? 0)], static fn (int $b) => $b > 0);
        $max = $caps ? min($caps) : 0;
        $suffix = strtolower((string) $track['suffix']);
        $srcRate = (int) ($track['bitrate_kbps'] ?? 0);

        if (!empty($opts['download']) || $format === 'raw') {
            if (empty($opts['canDownload'])) {
                throw MediaException::notAuthorised('Downloads are not enabled for this account');
            }
            return ['mode' => 'original', 'format' => null, 'bitrate' => 0, 'offset' => 0, 'kind' => 'download'];
        }
        // 'flac' (16-bit, ≤48 kHz) exists for Sonos only: not a format Subsonic clients may ask for.
        $target = isset(self::FORMATS[$format]) && $format !== 'flac' ? $format : null;
        $overCap = $max > 0 && ($srcRate === 0 || $srcRate > $max);
        if ($target !== null) {
            $same = $target === $suffix || ($target === 'opus' && $suffix === 'opus');
            if ($same && !$overCap && $offset === 0) {
                $target = null;
            }
        } elseif ($client === 'sonos') {
            $target = self::sonosPlayable($track) ? null : self::sonosTarget();
        } elseif (!self::playable($track, $client)) {
            $target = $client === 'web' ? 'opus' : 'mp3';
        } elseif ($overCap || $offset > 0) {
            // A lower bitrate, or a start offset (OpenSubsonic transcodeOffset), needs ffmpeg.
            $target = 'mp3';
        }
        if ($target === null) {
            return ['mode' => 'original', 'format' => null, 'bitrate' => 0, 'offset' => 0, 'kind' => 'stream'];
        }
        $f = self::FORMATS[$target];
        $br = $max > 0 ? min($max, $f['default']) : $f['default'];
        $br = max($f['min'], min($f['max'], $br));
        if ($target === 'flac') {
            $br = 0;
        } elseif ($target === 'mp3') {
            $snap = 32;
            foreach (self::MP3_RATES as $r) {
                if ($r <= $br) {
                    $snap = $r;
                }
            }
            $br = $snap;
        }
        return ['mode' => 'transcode', 'format' => $target, 'bitrate' => $br, 'offset' => $offset, 'kind' => 'stream'];
    }

    /**
     * Serve a track.
     *
     * @param array $track row from Stream::track()
     * @param array $user  user row (id, username, can_download, max_bitrate, daily_*_cap_mb)
     * @param array $opts  format ('raw'|'mp3'|'opus'|'aac'|null), maxBitRate (kbps, 0 = none),
     *                     timeOffset (s), download (bool), canDownload (bool: the caller's
     *                     decision, e.g. can_download AND app-password scope),
     *                     estimateContentLength (bool), client ('api'|'web'), range (raw
     *                     Range header; defaults to the request's)
     * @throws MediaException not found, not authorised (downloads, caps), busy (ffmpeg slots)
     */
    public static function serve(array $track, array $user, array $opts = []): Response
    {
        $plan = self::plan($track, $user, $opts);
        $file = self::resolve($track);

        if ($plan['mode'] === 'original') {
            Usage::charge($user, (int) $track['id'], (int) $track['size'], $plan['kind']);
            $uri = rtrim((string) Config::get('accel.media_prefix', '/_media/'), '/') . '/' . rawurlencode((string) $track['mf_name']) . '/'
                . implode('/', array_map('rawurlencode', explode('/', $file['rel'])));
            $extra = [];
            if ($plan['kind'] === 'download') {
                $extra['Content-Disposition'] = "attachment; filename*=UTF-8''" . rawurlencode((string) $track['filename']);
            }
            return Response::accel($uri, (string) $track['content_type'] ?: 'application/octet-stream', $extra);
        }
        return self::transcode($track, $user, $plan, $file['abs'], $opts);
    }

    /**
     * What a Sonos S1 player can decode itself (support.sonos.com "Supported audio formats"):
     * MP3, AAC, ALAC, FLAC, WAV; lossless at most 16-bit; at most 48 kHz. Ogg is always
     * transcoded: Lib song entries carry no codec, and metadata must match what getMediaURI serves.
     * Keys: suffix, sample_rate, bit_depth, channels (Stream::track() rows; Sonos\Catalog maps
     * Lib song entries onto the same keys).
     */
    public static function sonosPlayable(array $track): bool
    {
        $suffix = strtolower((string) ($track['suffix'] ?? ''));
        if (!in_array($suffix, self::SONOS_PASSTHROUGH, true)) {
            return false;
        }
        $rate = (int) ($track['sample_rate'] ?? 0);
        $bits = (int) ($track['bit_depth'] ?? 0);
        $ch = (int) ($track['channels'] ?? 2);
        return ($rate === 0 || $rate <= 48000) && $bits <= 16 && $ch <= 2;
    }

    /** Sonos transcode target: config sonos.transcode, 'flac' (default) or 'mp3'. */
    public static function sonosTarget(): string
    {
        return Config::get('sonos.transcode', 'flac') === 'mp3' ? 'mp3' : 'flac';
    }

    private static function playable(array $track, string $client): bool
    {
        $suffix = strtolower((string) $track['suffix']);
        if (!in_array($suffix, self::PASSTHROUGH, true)) {
            return false;   // dff/dsf (DSD), dts, ...
        }
        // Browsers other than Safari can't decode ALAC; Subsonic clients on iOS can.
        return !($client === 'web' && strtolower((string) ($track['codec'] ?? '')) === 'alac');
    }

    /** realpath() confinement to the music folder root. @return array{abs: string, rel: string} */
    private static function resolve(array $track): array
    {
        $key = 'ts:rp:' . $track['id'] . ':' . $track['size'] . ':' . ($track['mtime'] ?? 0);
        $apcu = function_exists('apcu_fetch') && apcu_enabled();
        if ($apcu && is_array($hit = apcu_fetch($key))) {
            return $hit;
        }
        $root = realpath((string) $track['mf_path']);
        $rel = ((string) $track['folder_path'] !== '' ? $track['folder_path'] . '/' : '') . $track['filename'];
        $abs = $root === false ? false : realpath($root . '/' . $rel);
        if ($root === false || $abs === false || !str_starts_with($abs, $root . '/') || !is_file($abs)) {
            error_log('laf media: track ' . $track['id'] . ' not found or outside its root');
            throw MediaException::notFound('File not available');
        }
        $out = ['abs' => $abs, 'rel' => substr($abs, strlen($root) + 1)];
        if ($apcu) {
            apcu_store($key, $out, 600);
        }
        return $out;
    }

    private static function transcode(array $track, array $user, array $plan, string $abs, array $opts): Response
    {
        $fmt = self::FORMATS[$plan['format']];
        $bps = $plan['bitrate'] * 125;   // bytes per second
        $offset = $plan['offset'];
        $estimate = max(0, (int) $track['duration_s'] - $offset) * $bps;

        // Clients that need a length (estimateContentLength) get one, and Range on top of
        // it maps to a time offset, which is what lets AVPlayer-style clients seek.
        $status = 200;
        $headers = ['Content-Type' => $fmt['type'], 'X-Accel-Buffering' => 'no', 'Accept-Ranges' => 'none'];
        $length = null;
        if (!empty($opts['estimateContentLength']) && $estimate > 0) {
            $headers['Accept-Ranges'] = 'bytes';
            $start = 0;
            $end = $estimate - 1;
            $range = (string) ($opts['range'] ?? $_SERVER['HTTP_RANGE'] ?? '');
            if (preg_match('/^bytes=(\d+)-(\d*)$/', trim($range), $m)) {
                $start = (int) $m[1];
                $end = $m[2] === '' ? $estimate - 1 : min((int) $m[2], $estimate - 1);
                if ($start >= $estimate || $end < $start) {
                    return new Response('', 416, ['Content-Range' => "bytes */$estimate"]);
                }
                $status = 206;
                $headers['Content-Range'] = "bytes $start-$end/$estimate";
                $offset += intdiv($start, $bps);
            }
            $length = $end - $start + 1;
            $headers['Content-Length'] = (string) $length;
        }
        // Charge the ORIGINAL size: the transcode estimate can be ~0 (offset past the end),
        // which used to make the original free afterwards.
        Usage::charge($user, (int) $track['id'], (int) $track['size'], 'stream');

        $args = [(string) Config::get('ffmpeg', 'ffmpeg'), '-hide_banner', '-nostdin', '-loglevel', 'error'];
        if ($offset > 0) {
            array_push($args, '-ss', (string) $offset);
        }
        array_push($args, ...Ffmpeg::SAFE_INPUT, ...['-i', $abs, '-map', '0:a:0', '-vn', '-map_metadata', '-1']);
        // Surround to stereo. DTS always: DTS-in-WAV files can be indexed as 2 channels.
        if ((int) ($track['channels'] ?? 2) > 2 || strtolower((string) $track['suffix']) === 'dts') {
            array_push($args, '-ac', '2');
        }
        $srcHz = (int) ($track['sample_rate'] ?? 0);
        $hiRate = $srcHz === 0 || $srcHz > 48000;
        $rate = $hiRate ? ['-ar', '44100'] : [];
        // FLAC for Sonos: 16-bit, and 88.2/176.4 kHz down to 44.1, 96/192 kHz down to 48.
        $flacRate = $srcHz > 48000 ? ['-ar', $srcHz % 44100 === 0 ? '44100' : '48000'] : ($srcHz === 0 ? ['-ar', '44100'] : []);
        $args = array_merge($args, match ($plan['format']) {
            'mp3'  => ['-c:a', 'libmp3lame', '-b:a', $plan['bitrate'] . 'k', ...$rate, '-write_xing', '0', '-f', 'mp3'],
            'opus' => ['-c:a', 'libopus', '-b:a', $plan['bitrate'] . 'k', '-ar', '48000', '-f', 'ogg'],
            'aac'  => ['-c:a', 'aac', '-b:a', $plan['bitrate'] . 'k', ...$rate, '-f', 'adts'],
            'flac' => ['-c:a', 'flac', '-sample_fmt', 's16', ...$flacRate, '-f', 'flac'],
        });
        $args[] = 'pipe:1';

        $lock = self::slot((int) $user['id']);
        $err = fopen('php://stderr', 'w');
        $proc = proc_open($args, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => $err ?: ['pipe', 'w']], $pipes);
        if (!is_resource($proc)) {
            flock($lock, LOCK_UN);
            fclose($lock);
            throw new MediaException('Transcoder failed to start', MediaException::GENERIC, 500);
        }
        fclose($pipes[0]);

        // Headers go out with the Response; the body follows once it has been sent.
        register_shutdown_function(static function () use ($proc, $pipes, $lock, $length): void {
            ignore_user_abort(true);
            set_time_limit(0);
            while (ob_get_level() > 0) {
                ob_end_flush();
            }
            $sent = 0;
            $out = $pipes[1];
            while (!feof($out)) {
                $chunk = fread($out, 65536);
                if ($chunk === false || $chunk === '') {
                    continue;
                }
                if ($length !== null && $sent + strlen($chunk) > $length) {
                    $chunk = substr($chunk, 0, $length - $sent);
                }
                echo $chunk;
                flush();
                $sent += strlen($chunk);
                if (connection_aborted() || ($length !== null && $sent >= $length)) {
                    break;
                }
            }
            // An estimated length must be honoured, or the client waits for bytes that never come.
            while ($length !== null && $sent < $length && !connection_aborted()) {
                $n = min(65536, $length - $sent);
                echo str_repeat("\0", $n);
                flush();
                $sent += $n;
            }
            fclose($out);
            proc_terminate($proc, 15);
            proc_close($proc);
            flock($lock, LOCK_UN);
            fclose($lock);
        });
        return new Response('', $status, $headers);
    }

    /** One of MAX_TRANSCODES_PER_USER lock files; held for the life of the ffmpeg process. @return resource */
    private static function slot(int $uid)
    {
        $dir = Config::varDir('transcode');
        if (!is_dir($dir)) {
            @mkdir($dir, 0750, true);
        }
        for ($i = 0; $i < self::MAX_TRANSCODES_PER_USER; $i++) {
            $fh = @fopen("$dir/u$uid-$i.lock", 'c');
            if ($fh !== false && flock($fh, LOCK_EX | LOCK_NB)) {
                return $fh;
            }
            if ($fh !== false) {
                fclose($fh);
            }
        }
        throw MediaException::busy('Too many transcodes running for this user');
    }
}
