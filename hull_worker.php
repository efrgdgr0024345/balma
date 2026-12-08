<?php
/**
 * HULL WORKER v21 - same GeoJSON as v20, without the full-map PHP grid.
 *
 * A real map snapshot is millions of pixels. The old 2D visited array
 * used more memory than the host allows, and retracing the same patch
 * ran until the process was killed. The response was then empty, which
 * the page reported as "Unexpected end of JSON input".
 *
 * This version shrinks the mask to a safe size, marks each patch once,
 * and always returns JSON.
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
    echo json_encode(['error' => 'Invalid JSON']);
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

$img = @imagecreatefromstring($bin);
if (!$img) {
    echo json_encode(['error' => 'Could not create image from PNG']);
    exit;
}

$w = imagesx($img);
$h = imagesy($img);

$maxEdge = 720;
if ($w > $maxEdge || $h > $maxEdge) {
    $scale = $maxEdge / max($w, $h);
    $nw = max(1, (int)round($w * $scale));
    $nh = max(1, (int)round($h * $scale));
    $scaled = function_exists('imagescale')
        ? imagescale($img, $nw, $nh, IMG_NEAREST_NEIGHBOUR)
        : null;
    if ($scaled) {
        imagedestroy($img);
        $img = $scaled;
        $dpr = $dpr * (imagesx($img) / $w);
        $w = imagesx($img);
        $h = imagesy($img);
    }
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
    $rgba = imagecolorat($img, $x, $y);
    $r = ($rgba >> 16) & 0xFF;
    $a = ($rgba & 0x7F000000) >> 24;
    $opacity = (int)round((127 - $a) * 255 / 127);
    return ($opacity > 10 && $r > 200);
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
    } while (($currX !== $startX || $currY !== $startY) && $foundNext && $limit > 0);

    return $boundary;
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

imagedestroy($img);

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
