<?php
declare(strict_types=1);

// Run by start.sh: the parts of nginx's config that depend on ours, and the library markers.
use Laf\Config;

require '/app/vendor/autoload.php';

$media = '';
$add = static function (string $url, string $path) use (&$media): void {
    if (preg_match('/["\\\\$\n]/', $url . $path)) {
        fwrite(STDERR, "$path: its name or path has a character nginx can't take\n");
        exit(1);
    }
    $media .= "location \"$url/\" { internal; alias \"" . rtrim($path, '/') . "/\"; }\n";
};
// Docker won't start without the folder, so the marker only needs to exist. The scan still
// stops if a library that had music is suddenly empty.
$mark = static function (array $r): void {
    $marker = (string) ($r['marker'] ?? '');
    if (str_starts_with($marker, '/data/markers/') && !is_file($marker)) {
        @mkdir('/data/markers');
        file_put_contents($marker, $r['library_id'] . "\n");
    }
};
foreach (Laf\LibraryAdmin::roots() as $path => $r) {
    $add("/_files$path", $path);
    $mark($r);
    echo "music in $path\n";
}
foreach ((array) Config::get('music_folders', []) as $name => $mf) {   // only if /data/config.php has them
    foreach (array_values((array) ($mf['paths'] ?? $mf['path'])) as $i => $path) {
        $add('/_media/' . ($i === 0 ? $name : $name . '-' . ($i + 1)), $path);
    }
    $mark($mf);
}
file_put_contents('/etc/nginx/laf-media.conf', $media);

$proxies = '';
foreach ((array) Config::get('trusted_proxies', []) as $p) {
    if (!preg_match('~^[0-9a-fA-F.:]+(/\d{1,3})?$~D', (string) $p)) {
        fwrite(STDERR, "LAF_TRUSTED_PROXIES: '$p' is not an address or range\n");
        exit(1);
    }
    $proxies .= "set_real_ip_from $p;\n";
}
file_put_contents('/etc/nginx/laf-proxies.conf', $proxies === '' ? '' : $proxies . "real_ip_header X-Forwarded-For;\nreal_ip_recursive on;\n");
