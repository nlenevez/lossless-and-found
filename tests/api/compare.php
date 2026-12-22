<?php
declare(strict_types=1);

// Compare response SHAPES (element/attribute names, nesting, JSON types), not values,
// between the Subsonic 6.1 reference captures and a Lossless and Found capture.
//
//   php tests/api/capture.php http://127.0.0.1:18180 <user> <app-password-file> /tmp/ts-capture
//   php tests/api/compare.php tests/api/reference /tmp/ts-capture
//
// "missing" = in Subsonic, not in Lossless and Found (what clients may rely on).
// "extra"   = Lossless and Found only (OpenSubsonic fields etc.; informational).
// Exit 1 if anything is missing or a JSON type differs, unless it's listed in ACCEPTED.

[$_, $refDir, $tsDir] = array_pad($argv, 3, null);
if (!$refDir || !$tsDir) {
    fwrite(STDERR, "usage: php tests/api/compare.php <reference-dir> <laf-dir>\n");
    exit(2);
}

// Deliberate differences.
const ACCEPTED = [
    // Subsonic advertises an mp3 transcode for every FLAC; Lossless and Found only for formats it really transcodes.
    '@transcodedContentType', '@transcodedSuffix',
    // Last.fm / fanart.tv artist images (not fetched).
    '@artistImageUrl',
    // Licence fields and avatars that don't exist here.
    'license@trialExpires', 'user@avatarLastChanged',
    // Data, not shape: the dev fixtures carry no disc-number tags.
    'child@discNumber', 'child[].discNumber',
];

function accepted(string $path): bool
{
    foreach (ACCEPTED as $a) {
        if (str_ends_with($path, $a)) {
            return true;
        }
    }
    return false;
}

function xmlShape(string $file): array
{
    $doc = new DOMDocument();
    if (!@$doc->load($file)) {
        return ['(unparseable XML)' => 1];
    }
    $out = [];
    $walk = static function (DOMElement $e, string $path) use (&$walk, &$out): void {
        $out[$path] = 1;
        foreach ($e->attributes as $a) {
            $out["$path@{$a->name}"] = 1;
        }
        foreach ($e->childNodes as $c) {
            if ($c instanceof DOMElement) {
                $walk($c, "$path/{$c->localName}");
            }
        }
    };
    $walk($doc->documentElement, $doc->documentElement->localName);
    return $out;
}

function jsonShape(string $file): array
{
    $j = json_decode((string) file_get_contents($file), true);
    $out = [];
    $walk = static function (mixed $v, string $path) use (&$walk, &$out): void {
        if (is_array($v) && array_is_list($v) && $v !== []) {
            $out[$path] = 'array';
            foreach ($v as $c) {
                $walk($c, $path . "[]");
            }
        } elseif (is_array($v)) {
            $out[$path] = 'object';   // Subsonic writes empty elements as [], Lossless and Found as {}; both "object"
            foreach ($v as $k => $c) {
                $walk($c, "$path.$k");
            }
        } else {
            $out[$path] = get_debug_type($v) === 'int' || get_debug_type($v) === 'float' ? 'number' : get_debug_type($v);
        }
    };
    $walk($j, '');
    return $out;
}

$bad = 0;
foreach (glob("$refDir/*.xml") ?: [] as $refFile) {
    $name = basename($refFile, '.xml');
    $tsFile = "$tsDir/$name.xml";
    if (!is_file($tsFile)) {
        echo "$name: no Lossless and Found capture\n";
        $bad++;
        continue;
    }
    $r = xmlShape($refFile);
    $t = xmlShape($tsFile);
    $missing = array_keys(array_diff_key($r, $t));
    $extra = array_keys(array_diff_key($t, $r));
    $rj = jsonShape("$refDir/$name.json");
    $tj = jsonShape("$tsDir/$name.json");
    $types = [];
    foreach (array_intersect_key($rj, $tj) as $p => $type) {
        if ($tj[$p] !== $type) {
            $types[] = "$p ($type vs {$tj[$p]})";
        }
    }
    $jsonMissing = array_keys(array_diff_key($rj, $tj));

    $hard = array_filter($missing, static fn ($p) => !accepted($p));
    $hardJ = array_filter($jsonMissing, static fn ($p) => !accepted(str_replace(['[]', '.'], ['', '@'], $p)) && !accepted($p));
    $status = $hard || $types || $hardJ ? 'DIFF' : 'ok';
    echo str_pad($name, 28) . " $status";
    echo $missing ? '  xml missing: ' . implode(' ', $missing) : '';
    echo $hardJ ? '  json missing: ' . implode(' ', $hardJ) : '';
    echo $types ? '  json types: ' . implode(' ', $types) : '';
    echo $extra ? '  (extra: ' . count($extra) . ')' : '';
    echo "\n";
    if ($status !== 'ok') {
        $bad++;
    }
}
exit($bad ? 1 : 0);
