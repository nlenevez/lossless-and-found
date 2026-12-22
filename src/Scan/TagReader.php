<?php
declare(strict_types=1);

namespace Laf\Scan;

use Laf\Media\Ffmpeg;

/**
 * Reads every tag from an audio file with getID3 and normalises the common
 * ones into track columns. All raw tags also go into tags_json so nothing is
 * lost. Never writes to the file.
 */
final class TagReader
{
    private \getID3 $id3;

    public function __construct()
    {
        $this->id3 = new \getID3();
        $this->id3->option_save_attachments = true;   // keep embedded pictures in memory (for covers)
        $this->id3->option_md5_data = false;
        $this->id3->encoding = 'UTF-8';
    }

    /** codec, channels, sample_rate, bitrate_kbps, duration_s of the first audio stream, or null. */
    private static function ffprobe(string $path): ?array
    {
        $ffmpeg = (string) \Laf\Config::get('ffmpeg', 'ffmpeg');
        $bin = str_contains($ffmpeg, '/') ? dirname($ffmpeg) . '/ffprobe' : 'ffprobe';
        $p = @proc_open([$bin, '-v', 'error', ...Ffmpeg::SAFE_INPUT, '-select_streams', 'a:0', '-show_entries',
            'stream=codec_name,channels,sample_rate,bit_rate:format=duration', '-of', 'json', $path],
            [1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
        if (!is_resource($p)) {
            return null;
        }
        $out = stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        proc_close($p);
        $j = json_decode((string) $out, true);
        $s = $j['streams'][0] ?? null;
        if (!is_array($s)) {
            return null;
        }
        $r = ['codec' => self::str((string) ($s['codec_name'] ?? 'dts'), 30)];
        if (!empty($s['channels'])) {
            $r['channels'] = min(255, (int) $s['channels']);
        }
        if (!empty($s['sample_rate'])) {
            $r['sample_rate'] = (int) $s['sample_rate'];
        }
        if (!empty($s['bit_rate'])) {
            $r['bitrate_kbps'] = (int) round((int) $s['bit_rate'] / 1000);
        }
        if (!empty($j['format']['duration'])) {
            $r['duration_s'] = (int) round((float) $j['format']['duration']);
        } elseif (($d = self::copyDuration($ffmpeg, $path)) !== null) {
            $r['duration_s'] = $d;
        }
        return $r;
    }

    /**
     * Length by reading every packet without decoding (~2 s for a 250 MB file). For raw
     * DTS-HD MA, which has no header length, so ffprobe reports none.
     */
    private static function copyDuration(string $ffmpeg, string $path): ?int
    {
        $p = @proc_open([$ffmpeg, '-hide_banner', '-nostdin', ...Ffmpeg::SAFE_INPUT, '-i', $path, '-map', '0:a:0', '-c', 'copy', '-f', 'null', '-'],
            [1 => ['file', '/dev/null', 'w'], 2 => ['pipe', 'w']], $pipes);
        if (!is_resource($p)) {
            return null;
        }
        $err = stream_get_contents($pipes[2]);
        fclose($pipes[2]);
        proc_close($p);
        if (!preg_match_all('/time=(\d+):(\d+):(\d+(?:\.\d+)?)/', (string) $err, $m, PREG_SET_ORDER)) {
            return null;
        }
        $t = end($m);
        $s = (int) round((int) $t[1] * 3600 + (int) $t[2] * 60 + (float) $t[3]);
        return $s > 0 ? $s : null;
    }

    /**
     * @return array{cols:array<string,mixed>, raw:array, picture:?string, error:?string}
     */
    public function read(string $path): array
    {
        // One bad file must not fail the scan: getID3 can throw on odd headers (a DTS rip
        // made it add a string bitrate). Index it untagged, with the error.
        try {
            $info = $this->id3->analyze($path);
            \getid3_lib::CopyTagsToComments($info);
        } catch (\Throwable $e) {
            $info = ['error' => ['getID3: ' . $e->getMessage()]];
        }
        $c = $info['comments'] ?? [];
        $error = isset($info['error']) ? implode('; ', (array) $info['error']) : null;

        $first = static function (array $keys) use ($c): ?string {
            foreach ($keys as $k) {
                if (!empty($c[$k])) {
                    $v = is_array($c[$k]) ? reset($c[$k]) : $c[$k];
                    $v = trim(self::utf8((string) $v));
                    if ($v !== '') {
                        return $v;
                    }
                }
            }
            return null;
        };
        [$trackNo, $trackTotal] = self::numPair($first(['track_number', 'tracknumber', 'track']), $first(['totaltracks', 'tracktotal']));
        [$discNo, $discTotal] = self::numPair($first(['discnumber', 'part_of_a_set', 'disc_number', 'disc']), $first(['totaldiscs', 'disctotal']));

        $audio = $info['audio'] ?? [];
        $cols = [
            'codec'         => self::str($audio['dataformat'] ?? $info['fileformat'] ?? null, 30),
            'title'         => $first(['title']),
            'artist'        => $first(['artist']),
            'album_artist'  => $first(['albumartist', 'album_artist', 'band', 'album artist']),
            'album'         => $first(['album']),
            'track_no'      => $trackNo,
            'track_total'   => $trackTotal,
            'disc_no'       => $discNo,
            'disc_total'    => $discTotal,
            'year'          => self::year($first(['year', 'date', 'recording_time', 'creation_date'])),
            'original_year' => self::year($first(['originaldate', 'original_year', 'original_release_time', 'originalyear'])),
            'genre'         => self::str($first(['genre']), 100),
            'composer'      => $first(['composer']),
            'conductor'     => self::str($first(['conductor']), 255),
            'label'         => self::str($first(['label', 'publisher', 'organization']), 255),
            'catalog_no'    => self::str($first(['catalognumber', 'catalog_number']), 100),
            'isrc'          => self::str($first(['isrc']), 20),
            'barcode'       => self::str($first(['barcode', 'upc']), 30),
            'compilation'   => in_array(strtolower((string) $first(['compilation', 'part_of_a_compilation'])), ['1', 'true', 'yes'], true) ? 1 : 0,
            'mb_track_id'   => self::uuid($first(['musicbrainz_trackid', 'musicbrainz_releasetrackid', 'musicbrainz track id'])),
            'mb_album_id'   => self::uuid($first(['musicbrainz_albumid', 'musicbrainz album id'])),
            'mb_artist_id'  => self::uuid($first(['musicbrainz_artistid', 'musicbrainz artist id'])),
            'rg_track_gain' => self::gain($first(['replaygain_track_gain'])),
            'rg_track_peak' => self::num($first(['replaygain_track_peak'])),
            'rg_album_gain' => self::gain($first(['replaygain_album_gain'])),
            'rg_album_peak' => self::num($first(['replaygain_album_peak'])),
            'artist_sort'   => $first(['artistsort', 'artist_sort', 'sort_artist']),
            'album_sort'    => $first(['albumsort', 'album_sort', 'sort_album']),
            'title_sort'    => $first(['titlesort', 'title_sort', 'sort_title']),
            'comment'       => $first(['comment', 'description']),
            'lyrics'        => $first(['unsynchronised_lyric', 'unsyncedlyrics', 'lyrics']),
            'duration_s'    => (int) round((float) ($info['playtime_seconds'] ?? 0)),
            'bitrate_kbps'  => isset($audio['bitrate']) ? (int) round($audio['bitrate'] / 1000) : (isset($info['bitrate']) ? (int) round($info['bitrate'] / 1000) : null),
            'sample_rate'   => isset($audio['sample_rate']) ? (int) $audio['sample_rate'] : null,
            'bit_depth'     => isset($audio['bits_per_sample']) ? min(255, (int) $audio['bits_per_sample']) : null,
            'channels'      => isset($audio['channels']) ? min(255, (int) $audio['channels']) : null,
        ];
        // DTS (raw, or DTS-in-WAV "DTS-CD" rips): getID3 reports these as 2-channel WAV or
        // 5 channels, and gets DTS-WAV durations wrong (125 s for a 143 s track), so ffprobe
        // supplies the stream facts. The files carry no tags; names come from NameGuess.
        if (strtolower(pathinfo($path, PATHINFO_EXTENSION)) === 'dts' && ($p = self::ffprobe($path)) !== null) {
            $cols = array_merge($cols, $p);
        }

        // Embedded picture: keep the largest, front cover preferred.
        $picture = null;
        foreach ((array) ($c['picture'] ?? []) as $pic) {
            if (!empty($pic['data']) && ($picture === null || stripos((string) ($pic['picturetype'] ?? ''), 'front') !== false)) {
                $picture = (string) $pic['data'];
            }
        }
        $cols['has_embedded_art'] = $picture !== null ? 1 : 0;

        // Raw tags, minus binary pictures.
        $raw = $c;
        unset($raw['picture']);
        array_walk_recursive($raw, static function (&$v): void {
            if (is_string($v) && !mb_check_encoding($v, 'UTF-8')) {
                $v = mb_convert_encoding($v, 'UTF-8', 'ISO-8859-1');
            }
        });

        return ['cols' => $cols, 'raw' => $raw, 'picture' => $picture, 'error' => $error];
    }

    /** "3/12" or "3" plus optional total → [3, 12]. */
    private static function numPair(?string $v, ?string $total): array
    {
        $n = $t = null;
        if ($v !== null && preg_match('/^\s*(\d+)\s*(?:\/\s*(\d+))?/', $v, $m)) {
            $n = (int) $m[1];
            $t = isset($m[2]) ? (int) $m[2] : null;
        }
        if ($t === null && $total !== null && ctype_digit(trim($total))) {
            $t = (int) $total;
        }
        return [$n !== null ? min($n, 65535) : null, $t !== null ? min($t, 65535) : null];
    }

    private static function year(?string $v): ?int
    {
        return ($v !== null && preg_match('/\b(1[89]\d\d|20\d\d)\b/', $v, $m)) ? (int) $m[1] : null;
    }

    private static function gain(?string $v): ?float
    {
        return ($v !== null && preg_match('/-?\d+(\.\d+)?/', $v, $m)) ? round((float) $m[0], 2) : null;
    }

    private static function num(?string $v): ?float
    {
        return ($v !== null && is_numeric(trim($v))) ? round((float) $v, 6) : null;
    }

    private static function uuid(?string $v): ?string
    {
        return ($v !== null && preg_match('/^[0-9a-f-]{36}$/i', trim($v))) ? strtolower(trim($v)) : null;
    }

    private static function str(?string $v, int $max): ?string
    {
        return $v === null ? null : mb_substr(self::utf8($v), 0, $max);
    }

    /**
     * Valid UTF-8 for MySQL, whatever an old tag holds: raw UTF-16 with a byte-order mark
     * (seen in old MP3s), else Windows-1252 if it isn't UTF-8.
     */
    public static function utf8(string $v): string
    {
        if (str_starts_with($v, "\xFF\xFE") || str_starts_with($v, "\xFE\xFF")) {
            $v = (string) mb_convert_encoding(substr($v, 2), 'UTF-8', str_starts_with($v, "\xFF\xFE") ? 'UTF-16LE' : 'UTF-16BE');
        } elseif (!mb_check_encoding($v, 'UTF-8')) {
            $v = (string) mb_convert_encoding($v, 'UTF-8', 'Windows-1252');
        }
        return str_replace("\0", '', $v);
    }
}
