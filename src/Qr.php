<?php
declare(strict_types=1);

namespace Laf;

/**
 * QR codes for two-factor setup, made here so the secret never leaves the server.
 * Byte mode, error correction M, versions 1-10 (up to 213 bytes): ISO/IEC 18004.
 */
final class Qr
{
    /** version => [error correction bytes per block, data bytes of each block] */
    private const BLOCKS = [
        1 => [10, [16]], 2 => [16, [28]], 3 => [26, [44]], 4 => [18, [32, 32]], 5 => [24, [43, 43]],
        6 => [16, [27, 27, 27, 27]], 7 => [18, [31, 31, 31, 31]], 8 => [22, [38, 38, 39, 39]],
        9 => [22, [36, 36, 36, 37, 37]], 10 => [26, [43, 43, 43, 43, 44]],
    ];
    private const ALIGN = [1 => [], 2 => [6, 18], 3 => [6, 22], 4 => [6, 26], 5 => [6, 30], 6 => [6, 34],
        7 => [6, 22, 38], 8 => [6, 24, 42], 9 => [6, 26, 46], 10 => [6, 28, 50]];

    /** @var list<list<?int>> */
    private array $m;
    private int $n;

    private function __construct(private int $version)
    {
        $this->n = 17 + 4 * $version;
        $this->m = array_fill(0, $this->n, array_fill(0, $this->n, null));
    }

    /** Black on white with the quiet zone scanners need, whatever the page's colours. */
    public static function svg(string $text): string
    {
        $m = self::matrix($text);
        $path = '';
        foreach ($m as $y => $row) {
            foreach ($row as $x => $dark) {
                $path .= $dark ? 'M' . ($x + 4) . ' ' . ($y + 4) . 'h1v1h-1z' : '';
            }
        }
        $size = count($m) + 8;
        return "<svg class=\"qr\" viewBox=\"0 0 $size $size\" role=\"img\" aria-label=\"QR code\" shape-rendering=\"crispEdges\">"
            . "<path fill=\"#fff\" d=\"M0 0h{$size}v{$size}H0z\"/><path fill=\"#000\" d=\"$path\"/></svg>";
    }

    /** For a terminal: two rows per line, colours set so it scans on dark and light backgrounds. */
    public static function terminal(string $text): string
    {
        $m = self::matrix($text);
        $n = count($m);
        $out = '';
        for ($y = -2; $y < $n + 2; $y += 2) {
            $out .= "\e[30;107m";
            for ($x = -2; $x < $n + 2; $x++) {
                $out .= [' ', '▄', '▀', '█'][2 * ($m[$y][$x] ?? 0) + ($m[$y + 1][$x] ?? 0)];
            }
            $out .= "\e[0m\n";
        }
        return $out;
    }

    /** @return list<list<int>> 1 = dark */
    public static function matrix(string $text): array
    {
        $len = strlen($text);
        foreach (self::BLOCKS as $version => [$ecLen, $sizes]) {
            $lenBits = $version < 10 ? 8 : 16;
            if (4 + $lenBits + 8 * $len <= 8 * array_sum($sizes)) {
                $qr = new self($version);
                $qr->functionPatterns();
                $qr->place(self::codewords($text, $lenBits, $ecLen, $sizes));
                return $qr->bestMask();
            }
        }
        throw new \LengthException('too long for a QR code');
    }

    /** @param list<int> $sizes @return list<int> data and error correction bytes, interleaved */
    private static function codewords(string $text, int $lenBits, int $ecLen, array $sizes): array
    {
        $bits = '0100' . str_pad(decbin(strlen($text)), $lenBits, '0', STR_PAD_LEFT);
        foreach (str_split($text) as $c) {
            $bits .= str_pad(decbin(ord($c)), 8, '0', STR_PAD_LEFT);
        }
        $total = array_sum($sizes);
        $bits .= str_repeat('0', min(4, 8 * $total - strlen($bits)));
        $bits .= str_repeat('0', -strlen($bits) & 7);
        $data = array_map('bindec', str_split($bits, 8));
        for ($i = 0; count($data) < $total; $i++) {
            $data[] = $i % 2 ? 0x11 : 0xEC;
        }
        $blocks = $ec = [];
        foreach ($sizes as $size) {
            $blocks[] = $b = array_splice($data, 0, $size);
            $ec[] = self::reedSolomon($b, $ecLen);
        }
        $out = [];
        foreach ([[$blocks, max($sizes)], [$ec, $ecLen]] as [$set, $max]) {
            for ($i = 0; $i < $max; $i++) {
                foreach ($set as $b) {
                    if (isset($b[$i])) {
                        $out[] = $b[$i];
                    }
                }
            }
        }
        return $out;
    }

    private static function mul(int $a, int $b): int
    {
        for ($r = 0; $b; $b >>= 1) {
            $r ^= $b & 1 ? $a : 0;
            $a = $a << 1 ^ ($a & 0x80 ? 0x11D : 0);
        }
        return $r;
    }

    /** @param list<int> $data @return list<int> */
    private static function reedSolomon(array $data, int $ecLen): array
    {
        $gen = [1];
        for ($i = 0, $root = 1; $i < $ecLen; $i++, $root = self::mul($root, 2)) {
            $next = [...$gen, 0];
            foreach ($gen as $j => $g) {
                $next[$j + 1] ^= self::mul($g, $root);
            }
            $gen = $next;
        }
        $rem = array_fill(0, $ecLen, 0);
        foreach ($data as $d) {
            $f = $d ^ array_shift($rem);
            $rem[] = 0;
            for ($i = 0; $i < $ecLen; $i++) {
                $rem[$i] ^= self::mul($gen[$i + 1], $f);
            }
        }
        return $rem;
    }

    private function functionPatterns(): void
    {
        $n = $this->n;
        foreach ([[0, 0], [0, $n - 7], [$n - 7, 0]] as [$oy, $ox]) {   // finders and their white borders
            for ($y = -1; $y <= 7; $y++) {
                for ($x = -1; $x <= 7; $x++) {
                    if (isset($this->m[$oy + $y]) && $ox + $x >= 0 && $ox + $x < $n) {
                        $d = max(abs($y - 3), abs($x - 3));
                        $this->m[$oy + $y][$ox + $x] = $d === 2 || $d === 4 ? 0 : 1;
                    }
                }
            }
        }
        foreach (self::ALIGN[$this->version] as $cy) {
            foreach (self::ALIGN[$this->version] as $cx) {
                if (($cy === 6 && ($cx === 6 || $cx === $n - 7)) || ($cx === 6 && $cy === $n - 7)) {
                    continue;   // a finder is there
                }
                for ($y = -2; $y <= 2; $y++) {
                    for ($x = -2; $x <= 2; $x++) {
                        $this->m[$cy + $y][$cx + $x] = max(abs($y), abs($x)) === 1 ? 0 : 1;
                    }
                }
            }
        }
        for ($i = 8; $i < $n - 8; $i++) {   // timing
            $this->m[6][$i] = $this->m[$i][6] = ($i + 1) % 2;
        }
        if ($this->version >= 7) {
            $r = $this->version;
            for ($i = 0; $i < 12; $i++) {
                $r = $r << 1 ^ ($r >> 11) * 0x1F25;
            }
            $v = $this->version << 12 | $r;
            for ($i = 0; $i < 18; $i++) {
                $this->m[intdiv($i, 3)][$n - 11 + $i % 3] = $this->m[$n - 11 + $i % 3][intdiv($i, 3)] = $v >> $i & 1;
            }
        }
        self::format($this->m, 0);   // reserves the space; bestMask() writes the real value
    }

    /** @param list<list<?int>> $m */
    private static function format(array &$m, int $mask): void
    {
        $n = count($m);
        $r = $mask;   // error correction M is 00
        for ($i = 0; $i < 10; $i++) {
            $r = $r << 1 ^ ($r >> 9) * 0x537;
        }
        $f = ($mask << 10 | $r) ^ 0x5412;
        for ($i = 0; $i < 15; $i++) {
            $b = $f >> $i & 1;
            // Around the top-left finder, then split between the other two.
            $m[$i < 6 ? $i : ($i < 8 ? $i + 1 : 8)][$i < 8 ? 8 : ($i === 8 ? 7 : 14 - $i)] = $b;
            if ($i < 8) {
                $m[8][$n - 1 - $i] = $b;
            } else {
                $m[$n - 15 + $i][8] = $b;
            }
        }
        $m[$n - 8][8] = 1;
    }

    /** @var list<array{int, int}> cells holding data, the only ones masked */
    private array $cells = [];

    /** @param list<int> $words */
    private function place(array $words): void
    {
        $i = 0;
        for ($right = $this->n - 1, $up = true; $right > 0; $right -= 2, $up = !$up) {
            if ($right === 6) {
                $right = 5;
            }
            for ($k = 0; $k < $this->n; $k++) {
                $y = $up ? $this->n - 1 - $k : $k;
                foreach ([$right, $right - 1] as $x) {
                    if ($this->m[$y][$x] === null) {
                        $this->m[$y][$x] = ($words[$i >> 3] ?? 0) >> (7 - ($i & 7)) & 1;
                        $this->cells[] = [$y, $x];
                        $i++;
                    }
                }
            }
        }
    }

    /** @return list<list<int>> */
    private function bestMask(): array
    {
        $best = [];
        $low = PHP_INT_MAX;
        for ($mask = 0; $mask < 8; $mask++) {
            $m = $this->m;
            foreach ($this->cells as [$y, $x]) {
                $m[$y][$x] ^= (int) match ($mask) {
                    0 => ($y + $x) % 2 === 0,
                    1 => $y % 2 === 0,
                    2 => $x % 3 === 0,
                    3 => ($y + $x) % 3 === 0,
                    4 => (intdiv($y, 2) + intdiv($x, 3)) % 2 === 0,
                    5 => $y * $x % 2 + $y * $x % 3 === 0,
                    6 => ($y * $x % 2 + $y * $x % 3) % 2 === 0,
                    7 => (($y + $x) % 2 + $y * $x % 3) % 2 === 0,
                };
            }
            self::format($m, $mask);
            $score = self::penalty($m);
            if ($score < $low) {
                [$best, $low] = [$m, $score];
            }
        }
        return $best;
    }

    /** How hard a matrix is to scan: runs, blocks, finder lookalikes, imbalance. */
    private static function penalty(array $m): int
    {
        $n = count($m);
        $p = 0;
        $dark = 0;
        $lines = array_map('implode', $m);
        for ($x = 0; $x < $n; $x++) {
            $lines[] = implode('', array_column($m, $x));
        }
        foreach ($lines as $l) {
            preg_match_all('/0{5,}|1{5,}/', $l, $runs);
            foreach ($runs[0] as $r) {
                $p += strlen($r) - 2;
            }
            $p += 40 * preg_match_all('/(?=10111010000|00001011101)/', $l);
        }
        for ($y = 0; $y < $n; $y++) {
            $dark += array_sum($m[$y]);
            for ($x = 0; $y < $n - 1 && $x < $n - 1; $x++) {
                $p += in_array($m[$y][$x] + $m[$y][$x + 1] + $m[$y + 1][$x] + $m[$y + 1][$x + 1], [0, 4], true) ? 3 : 0;
            }
        }
        return $p + 10 * (int) floor(abs($dark * 100 / ($n * $n) - 50) / 5);
    }
}
