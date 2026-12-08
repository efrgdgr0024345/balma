<?php
/**
 * HULL WORKER v21 - same GeoJSON as v20, without the full-map PHP grid.
 *
 * A real map snapshot is millions of pixels. The old 2D visited array
 * used more memory than the host allows, and retracing the same patch
 * ran until the process was killed. The response was then empty, which
 * the page reported as "Unexpected end of JSON input".
 *
 * This version does not use PHP's GD library. The live server does not
 * have imagecreatefromstring(), which returned HTTP 500. The mask PNG is
 * decoded in plain PHP, shrunk to a safe size, and each patch is traced once.
 */
header('Content-Type: application/json');
@ini_set('memory_limit', '256M');
@set_time_limit(60);

register_shutdown_function(function () {
    $e = error_get_last();
    if (!$e) return;
    $fatal = [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR];
    if (!in_array($e['type'], $fatal, true)) return;
    if (!headers_sent()) header('Content-Type: application/json');
    echo json_encode(['error' => 'PHP fatal: ' . $e['message']]);
});

$raw = file_get_contents('php://input');
$data = json_decode($raw, true);

if (!is_array($data)) {
    echo json_encode(['error' => 'Invalid JSON', 'build' => '23']);
    exit;
}

$maskDataUrl = $data['maskDataUrl'] ?? null;
$cssW = (float)($data['cssW'] ?? 0);
$cssH = (float)($data['cssH'] ?? 0);
$dpr  = (float)($data['dpr'] ?? 1);
$corners = $data['corners'] ?? null;

if (!$maskDataUrl || $cssW <= 0 || $cssH <= 0 || $dpr <= 0 || !is_array($corners)) {
    echo json_encode(['error' => 'Missing maskDataUrl/cssW/cssH/dpr/corners']);
    exit;
}

if (!isset($corners['nw'], $corners['ne'], $corners['sw'])) {
    echo json_encode(['error' => 'Missing corners nw/ne/sw']);
    exit;
}

$pngB64 = preg_replace('#^data:image/\w+;base64,#i', '', $maskDataUrl);
$bin = base64_decode($pngB64, true);
if ($bin === false) {
    echo json_encode(['error' => 'Base64 decode failed']);
    exit;
}

try {
    [$img, $w, $h] = pngToRgba($bin);
} catch (Throwable $e) {
    echo json_encode(['error' => $e->getMessage()]);
    exit;
}

$maxEdge = 1000;
if ($w > $maxEdge || $h > $maxEdge) {
    $scale = $maxEdge / max($w, $h);
    $nwPx = max(1, (int)round($w * $scale));
    $nhPx = max(1, (int)round($h * $scale));
    $small = str_repeat("\0", $nwPx * $nhPx * 4);
    for ($yy = 0; $yy < $nhPx; $yy++) {
        $sy = min($h - 1, intdiv($yy * $h, $nhPx));
        for ($xx = 0; $xx < $nwPx; $xx++) {
            $sx = min($w - 1, intdiv($xx * $w, $nwPx));
            $si = ($sy * $w + $sx) * 4;
            $di = ($yy * $nwPx + $xx) * 4;
            $small[$di] = $img[$si];
            $small[$di + 1] = $img[$si + 1];
            $small[$di + 2] = $img[$si + 2];
            $small[$di + 3] = $img[$si + 3];
        }
    }
    $dpr = $dpr * ($nwPx / $w);
    $img = $small;
    $w = $nwPx;
    $h = $nhPx;
}

function paeth(int $a, int $b, int $c): int {
    $p = $a + $b - $c;
    $pa = abs($p - $a);
    $pb = abs($p - $b);
    $pc = abs($p - $c);
    if ($pa <= $pb && $pa <= $pc) return $a;
    if ($pb <= $pc) return $b;
    return $c;
}

function pngToRgba(string $bin): array {
    if (substr($bin, 0, 8) !== "\x89PNG\r\n\x1a\n") {
        throw new RuntimeException('Mask is not a PNG');
    }
    $pos = 8;
    $len = strlen($bin);
    $width = $height = $bit = $color = $interlace = null;
    $idat = '';
    while ($pos + 8 <= $len) {
        $chunkLen = unpack('N', substr($bin, $pos, 4))[1];
        $type = substr($bin, $pos + 4, 4);
        $data = substr($bin, $pos + 8, $chunkLen);
        $pos += 12 + $chunkLen;
        if ($type === 'IHDR') {
            $ih = unpack('Nwidth/Nheight/Cbit/Ccolor/Ccomp/Cfilter/Cinterlace', $data);
            $width = $ih['width'];
            $height = $ih['height'];
            $bit = $ih['bit'];
            $color = $ih['color'];
            $interlace = $ih['interlace'];
        } elseif ($type === 'IDAT') {
            $idat .= $data;
        } elseif ($type === 'IEND') {
            break;
        }
    }
    if (!$width || !$height) throw new RuntimeException('PNG header missing');
    if ($interlace !== 0) throw new RuntimeException('Interlaced PNG is not supported');
    if ($bit !== 8) throw new RuntimeException('Only 8-bit PNG masks are supported');
    $channels = [0 => 1, 2 => 3, 4 => 2, 6 => 4][$color] ?? null;
    if ($channels === null) throw new RuntimeException('PNG color type is not supported');

    $raw = function_exists('zlib_decode') ? zlib_decode($idat) : false;
    if ($raw === false) $raw = @gzuncompress($idat);
    if ($raw === false) throw new RuntimeException('Could not inflate PNG');

    $stride = $width * $channels;
    $expected = $height * ($stride + 1);
    if (strlen($raw) < $expected) throw new RuntimeException('PNG data is short');

    $rgba = str_repeat("\0", $width * $height * 4);
    $prev = str_repeat("\0", $stride);
    $i = 0;
    for ($y = 0; $y < $height; $y++) {
        $filter = ord($raw[$i]);
        $i++;
        $row = '';
        for ($x = 0; $x < $stride; $x++) {
            $byte = ord($raw[$i + $x]);
            $left = $x >= $channels ? ord($row[$x - $channels]) : 0;
            $up = ord($prev[$x]);
            $ul = $x >= $channels ? ord($prev[$x - $channels]) : 0;
            if ($filter === 0) $val = $byte;
            elseif ($filter === 1) $val = ($byte + $left) & 255;
            elseif ($filter === 2) $val = ($byte + $up) & 255;
            elseif ($filter === 3) $val = ($byte + intdiv($left + $up, 2)) & 255;
            elseif ($filter === 4) $val = ($byte + paeth($left, $up, $ul)) & 255;
            else throw new RuntimeException('Bad PNG filter');
            $row .= chr($val);
        }
        $i += $stride;
        $prev = $row;
        $dst = $y * $width * 4;
        if ($channels === 4) {
            for ($b = 0; $b < $stride; $b++) $rgba[$dst + $b] = $row[$b];
        } elseif ($channels === 3) {
            for ($px = 0; $px < $width; $px++) {
                $s = $px * 3;
                $d = $dst + $px * 4;
                $rgba[$d] = $row[$s];
                $rgba[$d + 1] = $row[$s + 1];
                $rgba[$d + 2] = $row[$s + 2];
                $rgba[$d + 3] = "\xff";
            }
        } elseif ($channels === 2) {
            for ($px = 0; $px < $width; $px++) {
                $g = $row[$px * 2];
                $d = $dst + $px * 4;
                $rgba[$d] = $g;
                $rgba[$d + 1] = $g;
                $rgba[$d + 2] = $g;
                $rgba[$d + 3] = $row[$px * 2 + 1];
            }
        } else {
            for ($px = 0; $px < $width; $px++) {
                $g = $row[$px];
                $d = $dst + $px * 4;
                $rgba[$d] = $g;
                $rgba[$d + 1] = $g;
                $rgba[$d + 2] = $g;
                $rgba[$d + 3] = "\xff";
            }
        }
    }
    return [$rgba, $width, $height];
}

function merc_from_latlng(float $lat, float $lng): array {
    $R = 6378137.0;
    $x = $R * deg2rad($lng);
    $lat = max(min($lat, 85.05112878), -85.05112878);
    $y = $R * log(tan(M_PI / 4 + deg2rad($lat) / 2));
    return [$x, $y];
}

function latlng_from_merc(float $x, float $y): array {
    $R = 6378137.0;
    $lng = rad2deg($x / $R);
    $lat = rad2deg(2 * atan(exp($y / $R)) - M_PI / 2);
    return [$lat, $lng];
}

function isVeg($img, int $x, int $y, int $w, int $h): bool {
    if ($x < 0 || $y < 0 || $x >= $w || $y >= $h) return false;
    $i = ($y * $w + $x) * 4;
    return (ord($img[$i + 3]) > 10 && ord($img[$i]) > 200);
}

function bitmapPxToLngLat(int $xBmp, int $yBmp, float $dpr, float $mx0, float $my0, float $vx_x, float $vx_y, float $vy_x, float $vy_y): array {
    $xCss = (($xBmp + 0.5) / $dpr);
    $yCss = (($yBmp + 0.5) / $dpr);
    $mx = $mx0 + $xCss * $vx_x + $yCss * $vy_x;
    $my = $my0 + $xCss * $vx_y + $yCss * $vy_y;
    [$lat, $lng] = latlng_from_merc($mx, $my);
    return [$lng, $lat];
}

function traceBoundary($img, int $startX, int $startY, int $w, int $h): array {
    $boundary = [];
    $currX = $startX;
    $currY = $startY;
    $prevX = $startX - 1;
    $prevY = $startY;
    $dirs = [[-1, -1], [0, -1], [1, -1], [1, 0], [1, 1], [0, 1], [-1, 1], [-1, 0]];
    $limit = 25000;
    $closed = false;

    do {
        $boundary[] = ['x' => $currX, 'y' => $currY];
        $entryIdx = 0;
        for ($i = 0; $i < 8; $i++) {
            if ($currX + $dirs[$i][0] === $prevX && $currY + $dirs[$i][1] === $prevY) {
                $entryIdx = $i;
                break;
            }
        }
        $foundNext = false;
        for ($i = 1; $i <= 8; $i++) {
            $idx = ($entryIdx + $i) % 8;
            $nx = $currX + $dirs[$idx][0];
            $ny = $currY + $dirs[$idx][1];
            if (isVeg($img, $nx, $ny, $w, $h)) {
                $prevX = $currX;
                $prevY = $currY;
                $currX = $nx;
                $currY = $ny;
                $foundNext = true;
                break;
            }
        }
        $limit--;
        if ($foundNext && $currX === $startX && $currY === $startY) {
            $closed = true;
            break;
        }
    } while ($foundNext && $limit > 0);

    return [$boundary, $closed];
}

function convexHull(array $pts): array {
    $uniq = [];
    foreach ($pts as $p) $uniq[$p['x'] . ',' . $p['y']] = $p;
    $pts = array_values($uniq);
    usort($pts, function ($a, $b) {
        if ($a['x'] === $b['x']) return $a['y'] <=> $b['y'];
        return $a['x'] <=> $b['x'];
    });
    $n = count($pts);
    if ($n < 3) return $pts;
    $cross = function ($o, $a, $b) {
        return ($a['x'] - $o['x']) * ($b['y'] - $o['y']) - ($a['y'] - $o['y']) * ($b['x'] - $o['x']);
    };
    $lower = [];
    foreach ($pts as $p) {
        while (count($lower) >= 2 && $cross($lower[count($lower) - 2], $lower[count($lower) - 1], $p) <= 0) array_pop($lower);
        $lower[] = $p;
    }
    $upper = [];
    for ($i = $n - 1; $i >= 0; $i--) {
        $p = $pts[$i];
        while (count($upper) >= 2 && $cross($upper[count($upper) - 2], $upper[count($upper) - 1], $p) <= 0) array_pop($upper);
        $upper[] = $p;
    }
    array_pop($lower);
    array_pop($upper);
    return array_merge($lower, $upper);
}

$nw = $corners['nw'];
$ne = $corners['ne'];
$sw = $corners['sw'];
[$mx0, $my0] = merc_from_latlng((float)$nw['lat'], (float)$nw['lng']);
[$mx1, $my1] = merc_from_latlng((float)$ne['lat'], (float)$ne['lng']);
[$mx2, $my2] = merc_from_latlng((float)$sw['lat'], (float)$sw['lng']);

$vx_x = ($mx1 - $mx0) / $cssW;
$vx_y = ($my1 - $my0) / $cssW;
$vy_x = ($mx2 - $mx0) / $cssH;
$vy_y = ($my2 - $my0) / $cssH;

$dirs = [[-1, -1], [0, -1], [1, -1], [1, 0], [1, 1], [0, 1], [-1, 1], [-1, 0]];
$visited = str_repeat("\0", $w * $h);
$features = [];

for ($y = 0; $y < $h; $y++) {
    $row = $y * $w;
    for ($x = 0; $x < $w; $x++) {
        $start = $row + $x;
        if ($visited[$start] === "\1") continue;
        if (!isVeg($img, $x, $y, $w, $h)) {
            $visited[$start] = "\1";
            continue;
        }

        $qx = [$x];
        $qy = [$y];
        $qh = 0;
        $visited[$start] = "\1";
        while ($qh < count($qx)) {
            $cx = $qx[$qh];
            $cy = $qy[$qh];
            $qh++;
            for ($n = 0; $n < 8; $n++) {
                $nx = $cx + $dirs[$n][0];
                $ny = $cy + $dirs[$n][1];
                if ($nx < 0 || $ny < 0 || $nx >= $w || $ny >= $h) continue;
                $ni = $ny * $w + $nx;
                if ($visited[$ni] === "\1") continue;
                if (!isVeg($img, $nx, $ny, $w, $h)) continue;
                $visited[$ni] = "\1";
                $qx[] = $nx;
                $qy[] = $ny;
            }
        }

        $boundary = traceBoundary($img, $x, $y, $w, $h);
        $closed = false;
        if (is_array($boundary) && array_key_exists(1, $boundary) && is_bool($boundary[1])) {
            $closed = $boundary[1];
            $boundary = $boundary[0];
        }
        if (!$closed) {
            $samples = [];
            $step = max(1, intdiv(count($qx), 400));
            for ($pi = 0; $pi < count($qx); $pi += $step) {
                $samples[] = ['x' => $qx[$pi], 'y' => $qy[$pi]];
            }
            $boundary = convexHull($samples);
        }
        if (count($boundary) <= 8) continue;

        $coords = [];
        foreach ($boundary as $pt) {
            $coords[] = bitmapPxToLngLat(
                (int)$pt['x'],
                (int)$pt['y'],
                $dpr,
                $mx0,
                $my0,
                $vx_x,
                $vx_y,
                $vy_x,
                $vy_y
            );
        }
        if ($coords) $coords[] = $coords[0];

        $features[] = [
            'type' => 'Feature',
            'properties' => [
                'src' => 'vegmask',
                'points' => count($boundary),
            ],
            'geometry' => [
                'type' => 'Polygon',
                'coordinates' => [$coords],
            ],
        ];
    }
}

echo json_encode([
    'type' => 'FeatureCollection',
    'features' => $features,
    'meta' => [
        'bitmapW' => $w,
        'bitmapH' => $h,
        'cssW' => $cssW,
        'cssH' => $cssH,
        'dpr' => $dpr,
    ],
]);
