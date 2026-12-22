<?php
declare(strict_types=1);

// Make an invented music library for screenshots, demos and tests: made-up artists, albums
// and titles, generated covers, and audio that is a few quiet notes followed by silence, so
// four-minute songs stay small. Nothing here is anybody's music or artwork.
//
//   docker run --rm -e HOME=/tmp -u "$(id -u):$(id -g)" -v "$PWD:/app" -w /app \
//     laf-dev-php:8.5 php dev/make-demo-library.php [output folder]
//
// Needs ffmpeg and Imagick (the dev image has both). Default output: dev/library/demo, holding
//   Music/  main library: Artist/Album (YYYY) [FORMAT]/NN - Artist - Title.ext
//   Demos/  additional library: loose files and two folders, found by their tags
// each with its .laf-library marker (demo-music, demo-demos). The output folder is
// replaced. The same input always gives the same library, except for the dates of the files,
// which are spread over the last few months so that "Recently added" looks real.
//
// A few albums are untidy on purpose, for the Library health page: see 'fault' below.

$out = rtrim($argv[1] ?? __DIR__ . '/library/demo', '/');
const FONT = __DIR__ . '/../public/assets/fonts/bricolage-grotesque.woff2';
const JOBS = 8;

// [artist, album, year, format, genre, cover style, palette, titles, options]
$albums = [
    ['Tin Lantern Parade', 'Lights on the Causeway', 2014, 'FLAC', 'Indie folk', 'hills', 'dusk', ['Causeway', 'Paper Weather', 'Mrs Abernathy Waves', 'A Kettle for the Road', 'Slow Bicycle', 'Eleven Lamps', 'Tide Table', 'Home by the Long Way']],
    ['Tin Lantern Parade', 'Borrowed Umbrellas', 2017, 'FLAC', 'Indie folk', 'rings', 'moss', ['Borrowed Umbrellas', 'Puddle Season', 'The Ferryman’s Dog', 'Good Boots', 'Marmalade Sky', 'Left at the Post Office', 'Drying Out']],
    ['Tin Lantern Parade', 'The Winter Allotment', 2023, 'FLAC', 'Indie folk', 'sun', 'frost', ['Frost Fair', 'Broad Beans', 'Shed Radio', 'Twine', 'Neighbour’s Robin', 'The Winter Allotment', 'First Snowdrop']],
    ['Wexcombe', 'Nightbus Atlas', 2021, 'FLAC', 'Electronic', 'skyline', 'neon', ['Depot', 'Route 9', 'Upper Deck', 'Sodium Orange', 'Request Stop', 'Ring Road Aurora', 'Last Seat at the Back', 'Terminus']],
    ['Wexcombe', 'Soft Machinery', 2024, 'FLAC', 'Electronic', 'truchet', 'candy', ['Warm-up Cycle', 'Soft Machinery', 'Flywheel', 'Idle Hands', 'Governor', 'Oil and Honey', 'Cool Down'], ['hires' => true]],
    ['The Paper Ferries', 'Origami Harbour', 2009, 'MP3', 'Indie pop', 'boats', 'sea', ['Fold Along the Line', 'Origami Harbour', 'Paper Captain', 'Rain Is the Enemy', 'Stationery', 'Little Flags', 'We Float, Mostly']],
    ['The Paper Ferries', 'Second-hand Compass', 2012, 'FLAC', 'Indie pop', 'shapes', 'poster', ['Second-hand Compass', 'North-ish', 'Map Reading for Two', 'The Island of Lost Gloves', 'Tuesday Regatta', 'Lighthouse Keeping', 'Dry Dock']],
    ['Ottoline Marsh', 'Letters to a Lighthouse', 1998, 'FLAC', 'Folk', 'moon', 'sea', ['Dear Keeper', 'Salt on the Envelope', 'Gulls for Company', 'The Lamp Room', 'Storm Postage', 'Yours, As Ever']],
    ['Ottoline Marsh', 'A Field Guide to Leaving', 2004, 'FLAC', 'Folk', 'hills', 'moss', ['Gate, Stile, Gate', 'Hedge School', 'A Field Guide to Leaving', 'Larkrise Halt', 'Blackberry Fingers', 'Dusk and a Bit', 'Boots by the Door']],
    ['Kestrel & Fenn', 'Hover', 1973, 'FLAC', 'Progressive rock', 'sun', 'retro', ['Hover, Part One', 'The Clockmaker’s Glider', 'Thermal', 'Hover, Part Two']],
    ['Kestrel & Fenn', 'The Orrery', 1975, 'FLAC', 'Progressive rock', 'rings', 'retro', ['Overture for Brass Planets', 'The Smallest Moon', 'Escapement', 'Perihelion Tea Party', 'Winding Down the Stars']],
    ['Low Tide Telegraph', 'Mudlark', 1994, 'FLAC', 'Rock', 'waves', 'rust', ['Mudlark', 'Clay Pipe', 'Bottle, No Message', 'Jetsam Love Song', 'Estuary Engine', 'The River Gives It Back', 'Low Water']],
    ['Low Tide Telegraph', 'Signals from the Groyne', 1997, 'FLAC', 'Rock', 'stripes', 'poster', ['Dot Dash', 'Signals from the Groyne', 'Buoy Number Four', 'Shingle', 'Wet Matches', 'Harbourmaster', 'Over and Out']],
    ['Marrowbone Quay', 'Cold Hands, Warm Brass', 1962, 'FLAC', 'Jazz', 'shapes', 'jazz', ['Six Flights Up', 'Cold Hands, Warm Brass', 'Waltz for a Warehouse', 'The Foreman’s Hat', 'Quayside Blues', 'Lamplighter']],
    ['Marrowbone Quay', 'After the Last Tram', 1964, 'FLAC', 'Jazz', 'stripes', 'jazz', ['Depot Stomp', 'After the Last Tram', 'Ten to Two', 'Wet Cobbles', 'Conductor’s Farewell']],
    ['Slow Comet Club', 'Every Seventy-Six Years', 2019, 'FLAC', 'Dream pop', 'moon', 'neon', ['Ice and Dust', 'Apparition', 'Tail Lights', 'Every Seventy-Six Years', 'Backyard Astronomers', 'Sleeping Bag Galaxy', 'See You Next Time']],
    ['Slow Comet Club', 'Telescope Weather', 2025, 'FLAC', 'Dream pop', 'gradient', 'candy', ['Clear Until Midnight', 'Telescope Weather', 'Thermos', 'Dark Adapted', 'Constellation of the Teapot', 'Dew Point', 'Pack Up the Tripod']],
    ['Dunmarrow', 'Peat', 2016, 'FLAC', 'Metal', 'type', 'ember', ['Bog Oak', 'Peat', 'The Weight of Rain', 'Cairn', 'Black Water Rising', 'Hearth']],
    ['Velvet Abacus', 'Count Me In', 1979, 'FLAC', 'Disco', 'truchet', 'retro', ['Count Me In', 'Carry the One', 'Long Division (Of the Heart)', 'Sum Kind of Night', 'Remainder', 'Mirrorball Arithmetic']],
    ['Velvet Abacus', 'Compound Interest', 1981, 'MP3', 'Disco', 'rings', 'candy', ['Compound Interest', 'Double Entry', 'Petty Cash', 'Saturday Is Fully Accrued', 'Balance Brought Forward']],
    ['Harbour Street Ensemble', 'Six Pieces for a Small Room', 2011, 'FLAC', 'Classical', 'gradient', 'stone', ['I. The Door', 'II. The Window', 'III. A Chair, Moved', 'IV. Dust in Sunlight', 'V. The Neighbours', 'VI. The Door Again'], ['hires' => true]],
    ['Juniper Voss', 'Half a Suitcase', 2018, 'FLAC', 'Singer-songwriter', 'shapes', 'dusk', ['Half a Suitcase', 'Platform Two', 'Your Good Jumper', 'Motel Kettle', 'Postcards I Kept', 'The Unpacking']],
    ['Polly Quill', 'Ink Weather', 2020, 'FLAC', 'Pop', 'waves', 'candy', ['Blot', 'Ink Weather', 'Cursive', 'Margin Notes', 'Strike That', 'Fair Copy', 'Signed, P.']],
    ['The Quiet Engines', 'Municipal', 2006, 'FLAC', 'Post-rock', 'skyline', 'stone', ['Reservoir', 'Pumping Station No. 3', 'Municipal', 'Substation Hum', 'The Clerk of Works', 'Overnight Maintenance']],
    ['Nine Acre Radio', 'Barn Frequencies', 2002, 'FLAC', 'Country', 'sun', 'rust', ['Barn Frequencies', 'Hay Fever Waltz', 'Gate’s Been Left Again', 'AM Only', 'Tractor Moon', 'Static and Swallows', 'Sign-off']],
    ['Satellite Orchard', 'Windfall', 2022, 'M4A', 'Ambient', 'scatter', 'moss', ['Blossom Uplink', 'Windfall', 'Grafting', 'Signal in the Branches', 'Cider Orbit']],
    ['Copper Heron', 'Stand Very Still', 2015, 'FLAC', 'Instrumental', 'moon', 'ember', ['Shallows', 'Stand Very Still', 'One Leg', 'Minnow', 'Patience, Patience', 'Strike']],
    ['Moss Cathedral', 'Green Nave', 2013, 'FLAC', 'Ambient', 'type', 'moss', ['Porch', 'Green Nave', 'Lichen Window', 'Choir of Ferns', 'Rain in the Font']],
    ['40 Paper Boats', 'Ditch to Sea', 2010, 'MP3', 'Punk', 'boats', 'poster', ['Go!', 'Ditch to Sea', 'Drainpipe Disaster', 'Soggy', 'We Sank the Bathtub', 'Culvert', 'Every Boat for Itself']],
    ['Oskar Lindqvane', 'Études for Tired Hands', 1987, 'FLAC', 'Classical', 'stripes', 'stone', ['Étude No. 1: Unbuttoning', 'Étude No. 2: Washing Up', 'Étude No. 3: Threading a Needle', 'Étude No. 4: Turning Pages', 'Étude No. 5: Folded']],
    // Two discs in their own folders, with one cover above them.
    ['Lantern Hill Choir', 'Carols for a Leap Year', 2008, 'FLAC', 'Choral', 'scatter', 'frost', ['The Extra Day', 'Lanterns, Lanterns', 'Snow on the Signal Box', 'Three Ships and a Tugboat', '|', 'Bells Without Hurry', 'The Baker’s Carol', 'Leap'], ['discs' => true]],
    // Untidy on purpose.
    ['Ivy Larkspur', 'Unlabelled Tapes', 1991, 'FLAC', 'Folk', null, 'dusk', ['Tape Hiss and Honeysuckle', 'Side Two', 'Mother’s Piano'], ['fault' => 'untagged']],
    ['Radio Pelican', 'Big Beak Energy', 2005, 'MP3', 'Ska', 'type', 'sea', ['Big Beak Energy', 'Pouch Full of Fish', 'Pier Pressure', 'Flap'], ['fault' => 'names']],
];
// A collection folder (config: collection_folders): albums by many artists.
$sampler = ['Compilations', 'Small Hours Sampler', 2021, 'FLAC', 'Various', 'gradient', 'neon',
    [['Wexcombe', 'Upper Deck (Night Mix)'], ['Polly Quill', 'Cursive (Demo)'], ['Slow Comet Club', 'Tail Lights (Live)'], ['Moss Cathedral', 'Porch, Slowly'], ['Juniper Voss', 'Motel Kettle (Acoustic)'], ['Copper Heron', 'Minnow, Twice']]];

// The additional library. [path, artist, album, track, title, tagged?]
$demos = [
    ['wexcombe - depot (rough).mp3', 'Wexcombe', 'Nightbus Atlas demos', 1, 'Depot (Rough)', true],
    ['wexcombe - route 9 (rough).mp3', 'Wexcombe', 'Nightbus Atlas demos', 2, 'Route 9 (Rough)', true],
    ['wexcombe - ring road idea.mp3', 'Wexcombe', 'Nightbus Atlas demos', 3, 'Ring Road Idea', true],
    ['Polly Quill - Ink Weather piano sketch.mp3', 'Polly Quill', 'Kitchen piano', 1, 'Ink Weather (Piano Sketch)', true],
    ['Polly Quill - Blot voice memo.mp3', 'Polly Quill', 'Kitchen piano', 2, 'Blot (Voice Memo)', true],
    ['Juniper Voss - Platform Two whistled.mp3', 'Juniper Voss', '', 0, '', false],
    ['Rehearsal room, March/01 Tin Lantern Parade - Twine, take 3.mp3', 'Tin Lantern Parade', 'Rehearsal room, March', 1, 'Twine (Take 3)', true],
    ['Rehearsal room, March/02 Tin Lantern Parade - Shed Radio, take 1.mp3', 'Tin Lantern Parade', 'Rehearsal room, March', 2, 'Shed Radio (Take 1)', true],
    ['Rehearsal room, March/03 Tin Lantern Parade - Frost Fair, take 7.mp3', 'Tin Lantern Parade', 'Rehearsal room, March', 3, 'Frost Fair (Take 7)', true],
    ['Phone recordings/Nine Acre Radio - Tractor Moon in the kitchen.mp3', 'Nine Acre Radio', 'Phone recordings', 1, 'Tractor Moon (Kitchen)', true],
    ['Phone recordings/Nine Acre Radio - unnamed waltz.mp3', 'Nine Acre Radio', 'Phone recordings', 2, 'Unnamed Waltz', true],
];

// Background first, then darkest to lightest accents, then the lettering.
const PALETTES = [
    'dusk'   => ['#2b2140', '#5b3a6b', '#c4576b', '#f0935b', '#f9d49a', '#fff3df'],
    'moss'   => ['#20342b', '#3b5d42', '#6f8f4e', '#a9b85c', '#e0d79a', '#fbf7e4'],
    'frost'  => ['#dfe9ee', '#a9c4d2', '#6c97b0', '#35617e', '#c7574b', '#17303f'],
    'neon'   => ['#14122b', '#2f2a6b', '#5b3fd1', '#e0489b', '#ffb14a', '#fdf3ff'],
    'candy'  => ['#fbe3e4', '#f3a7b5', '#ea6d8b', '#5a68c9', '#ffc94d', '#2c2450'],
    'sea'    => ['#0f3c4c', '#17677a', '#3aa0a4', '#9ad3c1', '#f4c95d', '#f7f4e6'],
    'poster' => ['#f3e9d2', '#e4572e', '#17809a', '#f3a712', '#29335c', '#29335c'],
    'retro'  => ['#40231c', '#8c3b1f', '#d9702b', '#eeb04c', '#f3dfae', '#fdf2d5'],
    'rust'   => ['#ead9c0', '#c98f5a', '#a3512b', '#5e3023', '#2f5d62', '#33201a'],
    'jazz'   => ['#143a5a', '#1f6f9f', '#e8a93a', '#d5502f', '#efe2c6', '#f7efdc'],
    'ember'  => ['#17120f', '#3c1f17', '#8a2f1a', '#d9591e', '#f3a53f', '#f7e7d0'],
    'stone'  => ['#e6e2da', '#c6bfb2', '#948c80', '#5c5a57', '#b5533c', '#2b2a29'],
];

/** One cover: a background, one motif, and the lettering. Seeded by name, so it never changes. */
function cover(string $file, string $artist, string $album, string $style, string $palette): void
{
    mt_srand(crc32("$artist/$album"));
    [$bg, $c1, $c2, $c3, $c4, $ink] = PALETTES[$palette];
    $cs = [$c1, $c2, $c3, $c4];
    $n = 1000;
    $im = new Imagick();
    $im->newImage($n, $n, $bg);
    $d = new ImagickDraw();
    $d->setStrokeAntialias(true);
    $fill = static function (string $c, float $a = 1) use ($d): void { $d->setStrokeOpacity(0); $d->setStrokeWidth(0); $d->setFillColor($c); $d->setFillOpacity($a); };
    $line = static function (string $c, float $w) use ($d): void { $d->setFillOpacity(0); $d->setStrokeColor($c); $d->setStrokeOpacity(1); $d->setStrokeWidth($w); };
    $wave = static function (float $y, float $amp, float $len, float $ph) use ($n): array {
        $p = [];
        for ($x = -20; $x <= $n + 20; $x += 10) {
            $p[] = ['x' => $x, 'y' => $y + $amp * sin($x / $len + $ph) + $amp * .4 * sin($x / $len * 2.3 + $ph * 2)];
        }
        return $p;
    };
    switch ($style) {
        case 'hills':
            $fill($c4); $x = mt_rand(250, 750); $d->circle($x, 300, $x + 110, 300);
            foreach ([$c3, $c2, $c1, $bg] as $i => $c) {
                $fill($c);
                $d->polygon([...$wave(430 + $i * 125, 60 - $i * 6, 120 + mt_rand(0, 90), mt_rand(0, 60) / 10), ['x' => $n + 20, 'y' => $n + 20], ['x' => -20, 'y' => $n + 20]]);
            }
            break;
        case 'sun':
            foreach ([430, 340, 250, 160] as $i => $r) { $fill($cs[$i]); $d->circle(500, 560, 500 + $r, 560); }
            $fill($bg); $d->rectangle(0, 640, $n, $n);
            for ($i = 0; $i < 7; $i++) { $fill($cs[$i % 4]); $d->rectangle(120 + $i * 36, 665 + $i * 26, 880 - $i * 36, 674 + $i * 26); }
            break;
        case 'rings':
            $x = mt_rand(0, 1) ? 280 : 720;
            for ($i = 0; $i < 12; $i++) { $line($cs[$i % 4], 26); $d->ellipse($x, 560, 60 + $i * 62, 60 + $i * 62, 0, 360); }
            $fill($c4); $d->circle($x, 560, $x + 34, 560);
            $fill($bg); $d->rectangle(0, 0, $n, 230);
            break;
        case 'truchet':
            for ($y = 0; $y < 5; $y++) { for ($x = 0; $x < 5; $x++) {
                $k = mt_rand(0, 3); $s = 200; $a = $x * $s; $b = $y * $s;
                $fill($cs[mt_rand(0, 3)], mt_rand(0, 3) ? 1 : 0); $d->rectangle($a, $b, $a + $s, $b + $s);
                [$cx, $cy, $f] = [[$a, $b, 0], [$a + $s, $b, 90], [$a + $s, $b + $s, 180], [$a, $b + $s, 270]][$k];
                $pts = [['x' => $cx, 'y' => $cy]];
                for ($t = 0; $t <= 90; $t += 5) { $pts[] = ['x' => $cx + $s * cos(deg2rad($f + $t)), 'y' => $cy + $s * sin(deg2rad($f + $t))]; }
                $fill([$bg, ...$cs][mt_rand(0, 4)]); $d->polygon($pts);
            } }
            $fill($bg); $d->rectangle(0, 0, $n, 200);
            break;
        case 'stripes':
            for ($i = -4; $i < 14; $i++) {
                $fill($cs[abs($i * 7 + mt_rand(0, 1)) % 4]); $x = $i * 120; $w = mt_rand(28, 96);
                $d->polygon([['x' => $x, 'y' => $n], ['x' => $x + $w, 'y' => $n], ['x' => $x + $w + 420, 'y' => 310], ['x' => $x + 420, 'y' => 310]]);
            }
            break;
        case 'waves':
            for ($i = 0; $i < 16; $i++) { $line($cs[$i % 4], 15); $d->polyline($wave(330 + $i * 44, 16 + $i * 3, 110, $i * .35)); }
            break;
        case 'moon':
            $fill($c4); $x = mt_rand(380, 620); $d->circle($x, 460, $x + 180, 460);
            $fill($bg); $d->circle($x + 80, 420, $x + 240, 420);
            for ($i = 0; $i < 60; $i++) { $fill($ink, mt_rand(3, 9) / 10); $a = mt_rand(20, 980); $b = mt_rand(20, 640); $d->circle($a, $b, $a + mt_rand(1, 4), $b); }
            for ($i = 0; $i < 9; $i++) { $fill($cs[$i % 3], .9); $w = mt_rand(120, 420); $d->rectangle($x - $w, 720 + $i * 30, $x + mt_rand(120, 420), 732 + $i * 30); }
            break;
        case 'scatter':
            for ($i = 0; $i < 70; $i++) { $fill($cs[mt_rand(0, 3)], .85); $a = mt_rand(0, $n); $b = mt_rand(260, $n); $d->circle($a, $b, $a + mt_rand(8, 58), $b); }
            break;
        case 'shapes':
            $fill($c1); $d->rectangle(0, 300, 420, $n); $fill($c2); $d->circle(640, 560, 640, 830);
            $fill($c3); $d->polygon([['x' => 180, 'y' => $n], ['x' => 520, 'y' => 420], ['x' => 860, 'y' => $n]]);
            $fill($c4); $d->rectangle(mt_rand(60, 300), 380, 640, 430); $fill($bg); $d->circle(520, 740, 520, 800);
            break;
        case 'skyline':
            foreach ([[$c1, 420, 330], [$c2, 560, 200]] as [$c, $top, $var]) {
                for ($x = -20; $x < $n;) {
                    $w = mt_rand(70, 150); $y = $top + mt_rand(0, $var); $fill($c); $d->rectangle($x, $y, $x + $w, $n);
                    for ($b = $y + 24; $b < $n - 20; $b += 38) { for ($a = $x + 14; $a < $x + $w - 20; $a += 30) { if (mt_rand(0, 9) < 4) { $fill($c4, .9); $d->rectangle($a, $b, $a + 12, $b + 16); } } }
                    $x += $w + mt_rand(0, 14);
                }
            }
            break;
        case 'boats':
            for ($i = 0; $i < 5; $i++) { $fill($cs[$i % 3], .95); $d->polygon([...$wave(560 + $i * 85, 20, 70, $i * 1.7), ['x' => $n + 20, 'y' => $n + 20], ['x' => -20, 'y' => $n + 20]]);
                $x = 130 + ($i * 330) % 760; $y = 625 + $i * 85; $s = 42 + $i * 9; $fill($i % 2 ? $c4 : '#ffffff');
                $d->polygon([['x' => $x - 2 * $s, 'y' => $y - $s], ['x' => $x + 2 * $s, 'y' => $y - $s], ['x' => $x + $s, 'y' => $y], ['x' => $x - $s, 'y' => $y]]);
                $d->polygon([['x' => $x - $s * .8, 'y' => $y - $s], ['x' => $x, 'y' => $y - 2.3 * $s], ['x' => $x + $s * .8, 'y' => $y - $s]]); }
            break;
        case 'gradient':
            $g = new Imagick(); $g->newPseudoImage($n, $n, "gradient:$c2-$c3"); $im->compositeImage($g, Imagick::COMPOSITE_OVER, 0, 0);
            for ($i = 0; $i < 6; $i++) { $fill($cs[$i % 4], .35); $a = mt_rand(100, 900); $b = mt_rand(350, 950); $d->circle($a, $b, $a + mt_rand(120, 330), $b); }
            $ink = $palette === 'candy' ? '#ffffff' : $ink;
            break;
        case 'type':
            $im->drawImage($d); $d->clear(); $d->setFont(FONT); $d->setFontSize(560); $d->setFillColor($c2); $d->setStrokeColor($c2); $d->setStrokeWidth(22);
            $im->annotateImage($d, -40, 860, -8, mb_strtoupper(mb_substr($album, 0, 4)));
            break;
    }
    $im->drawImage($d);
    // Lettering, top left, wrapped to fit.
    $t = new ImagickDraw();
    $t->setFont(FONT); $t->setFillColor($ink); $t->setStrokeColor($ink); $t->setTextAntialias(true);
    $t->setFontSize(78); $t->setStrokeWidth(3);
    $lines = [''];
    foreach (explode(' ', $album) as $w) {
        $try = trim(end($lines) . " $w");
        if (end($lines) !== '' && $im->queryFontMetrics($t, $try)['textWidth'] > 860) { $lines[] = $w; } else { $lines[count($lines) - 1] = $try; }
    }
    foreach ($lines as $i => $l) { $im->annotateImage($t, 64, 120 + $i * 80, 0, $l); }
    $t->setFontSize(40); $t->setStrokeWidth(1);
    $im->annotateImage($t, 66, 120 + count($lines) * 80 - 14, 0, $artist);
    $im->setImageFormat('jpeg'); $im->setImageCompressionQuality(88); $im->stripImage();
    $im->writeImage($file);
}

/** @var list<list<string>> ffmpeg commands, run JOBS at a time at the end */
$queue = [];
$dates = [];   // file => mtime, set once everything exists

/** Queue one song: a short run of notes from a five-note scale, then silence to its full length. */
function song(string $file, array $tags, ?string $picture, bool $hires): void
{
    global $queue;
    mt_srand(crc32(basename($file)));
    $len = mt_rand(118, 372);
    $scale = [0, 2, 4, 7, 9, 12, 14, 16];
    $root = 196 * 2 ** (mt_rand(0, 7) / 12);
    $e = [];
    for ($i = 0; $i < 16; $i++) {
        $f = round($root * 2 ** ($scale[mt_rand(0, 7)] / 12), 2);
        $at = $i * .45;
        $e[] = "between(t,$at," . ($at + 1.6) . ")*exp(-3*(t-$at))*sin(2*PI*$f*(t-$at))";
    }
    $rate = $hires ? 96000 : 44100;
    $cmd = ['ffmpeg', '-hide_banner', '-loglevel', 'error', '-nostdin', '-y', '-f', 'lavfi', '-i',
        "aevalsrc=exprs='0.16*(" . implode('+', $e) . ")':s=$rate:d=9"];
    if ($picture !== null) { array_push($cmd, '-i', $picture, '-map', '0:a', '-map', '1:v', '-c:v', 'copy', '-disposition:v', 'attached_pic'); }
    array_push($cmd, '-af', "apad=whole_dur=$len,aformat=channel_layouts=stereo");
    $ext = pathinfo($file, PATHINFO_EXTENSION);
    array_push($cmd, ...match ($ext) {
        'flac' => $hires ? ['-c:a', 'flac', '-sample_fmt', 's32', '-bits_per_raw_sample', '24'] : ['-c:a', 'flac', '-sample_fmt', 's16'],
        'mp3' => ['-c:a', 'libmp3lame', '-q:a', '5'],
        'm4a' => ['-c:a', 'aac', '-b:a', '128k'],
    });
    foreach ($tags as $k => $v) { array_push($cmd, '-metadata', "$k=$v"); }
    $queue[] = [...$cmd, $file];
}

exec('rm -rf ' . escapeshellarg($out));
mkdir("$out/Music", 0755, true);
mkdir("$out/Demos", 0755, true);
file_put_contents("$out/Music/.laf-library", "demo-music\n");
file_put_contents("$out/Demos/.laf-library", "demo-demos\n");

mt_srand(7);
$days = range(2, 2 + count($albums) * 4, 4);
shuffle($days);
foreach ([...$albums, $sampler] as $n => $a) {
    [$artist, $album, $year, $fmt, $genre, $style, $palette, $titles] = $a;
    $opt = $a[8] ?? [];
    $fault = $opt['fault'] ?? '';
    $dir = "$out/Music/$artist/$album ($year)" . ($fault === 'names' ? '' : " [$fmt]");
    mkdir($dir, 0755, true);
    if ($style !== null) { cover("$dir/cover.jpg", $artist === 'Compilations' ? 'Various artists' : $artist, $album, $style, $palette); }
    if ($fault === 'names') { cover("$dir/back.jpg", $artist, "$album (back)", 'stripes', $palette); }
    $when = time() - ($days[$n] ?? 9) * 86400 - $n * 700;
    $ext = strtolower($fmt);
    $disc = empty($opt['discs']) ? 0 : 1;
    $no = 0;
    foreach ($titles as $t) {
        if ($t === '|') { $disc++; $no = 0; continue; }
        $no++;
        [$who, $title] = is_array($t) ? $t : [$artist, $t];
        $d = $disc ? "$dir/CD$disc" : $dir;
        @mkdir($d, 0755, true);
        $name = $fault === 'names' && $no > 2 ? "$no $title" : sprintf('%02d - %s - %s', $no, $who, $title);
        $tags = ['title' => $title, 'artist' => $who, 'album_artist' => is_array($t) ? 'Various Artists' : $artist, 'album' => $album, 'date' => (string) $year, 'genre' => $genre, 'track' => (string) $no];
        if ($disc) { $tags['disc'] = (string) $disc; }
        if (is_array($t)) { $tags['compilation'] = '1'; }
        if ($fault === 'untagged' && $no > 1) { unset($tags['album'], $tags['track']); }
        $file = "$d/" . str_replace(['/', ':'], ['-', ' -'], $name) . ".$ext";
        song($file, $tags, null, !empty($opt['hires']));
        $dates[$file] = $when + $no;
    }
    // One artist picture, for the round portrait beside an artist's name.
    if (!is_file("$out/Music/$artist/artist.jpg") && $style !== null && $n % 2 === 0 && $artist !== 'Compilations') {
        $p = new Imagick("$dir/cover.jpg"); $p->cropImage(560, 560, 220, 400); $p->setImagePage(0, 0, 0, 0); $p->writeImage("$out/Music/$artist/artist.jpg");
    }
}
$art = [];
foreach (['Nightbus Atlas demos' => ['skyline', 'dusk'], 'Kitchen piano' => ['waves', 'candy'], 'Rehearsal room, March' => ['waves', 'rust'], 'Phone recordings' => ['sun', 'moss']] as $album => [$style, $palette]) {
    $art[$album] = "$out/Demos/.art" . count($art) . '.jpg';
    cover($art[$album], array_column($demos, 1, 2)[$album], $album, $style, $palette);
}
foreach ($demos as $n => [$path, $artist, $album, $no, $title, $tagged]) {
    @mkdir(dirname("$out/Demos/$path"), 0755, true);
    song("$out/Demos/$path", $tagged ? ['title' => $title, 'artist' => $artist, 'album' => $album, 'track' => (string) $no, 'date' => '2024'] : [], $no === 1 ? $art[$album] : null, false);
    $dates["$out/Demos/$path"] = time() - (3 + $n * 5) * 86400;
}

$running = [];
$failed = 0;
while ($queue || $running) {
    while ($queue && count($running) < JOBS) {
        $running[] = proc_open(array_shift($queue), [], $pipes);
    }
    foreach ($running as $k => $p) {
        $s = proc_get_status($p);
        if (!$s['running']) { $failed += $s['exitcode'] === 0 ? 0 : 1; proc_close($p); unset($running[$k]); }
    }
    usleep(5000);
}
array_map('unlink', $art);
foreach ($dates as $file => $when) { touch($file, $when); }
printf("%d songs, %d albums and an additional library in %s%s\n", count($dates), count($albums) + 1, $out, $failed ? ", $failed FAILED" : '');
exit($failed ? 1 : 0);
