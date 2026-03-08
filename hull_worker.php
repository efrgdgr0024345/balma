<?php
/**
 * HULL WORKER v20.0 - CONTROL-POINT GEOREF (Leaflet-safe)
 *
 * INPUT JSON:
 * {
 *   "maskDataUrl": "data:image/png;base64,...",
 *   "cssW": 900,
 *   "cssH": 700,
 *   "dpr": 2,
 *   "corners": {
 *     "nw": {"lat":..., "lng":...},
 *     "ne": {"lat":..., "lng":...},
 *     "sw": {"lat":..., "lng":...}
 *   }
 * }
 *
 * OUTPUT: GeoJSON FeatureCollection
 */
header('Content-Type: application/json');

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

// --- Decode PNG ---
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

$w = imagesx($img); // bitmap pixels
$h = imagesy($img);

// --- WebMercator helpers (EPSG:3857) ---
function merc_from_latlng(float $lat, float $lng): array {
    $R = 6378137.0;
    $x = $R * deg2rad($lng);
    // clamp lat to mercator max
    $lat = max(min($lat, 85.05112878), -85.05112878);
    $y = $R * log(tan(M_PI/4 + deg2rad($lat)/2));
    return [$x, $y];
}
function latlng_from_merc(float $x, float $y): array {
    $R = 6378137.0;
    $lng = rad2deg($x / $R);
    $lat = rad2deg(2 * atan(exp($y / $R)) - M_PI/2);
    return [$lat, $lng];
}

// Control points (CSS pixel space)
$nw = $corners['nw']; $ne = $corners['ne']; $sw = $corners['sw'];

$nwLat = (float)$nw['lat']; $nwLng = (float)$nw['lng'];
$neLat = (float)$ne['lat']; $neLng = (float)$ne['lng'];
$swLat = (float)$sw['lat']; $swLng = (float)$sw['lng'];

[$mx0, $my0] = merc_from_latlng($nwLat, $nwLng); // p(0,0)
[$mx1, $my1] = merc_from_latlng($neLat, $neLng); // p(cssW,0)
[$mx2, $my2] = merc_from_latlng($swLat, $swLng); // p(0,cssH)

// Basis vectors in mercator meters per CSS pixel
$vx_x = ($mx1 - $mx0) / $cssW;
$vx_y = ($my1 - $my0) / $cssW;
$vy_x = ($mx2 - $mx0) / $cssH;
$vy_y = ($my2 - $my0) / $cssH;

// Veg pixel test: your mask is red with alpha, so check alpha + red threshold.
function isVeg($img, int $x, int $y, int $w, int $h): bool {
    if ($x < 0 || $y < 0 || $x >= $w || $y >= $h) return false;
    $rgba = imagecolorat($img, $x, $y);
    $r = ($rgba >> 16) & 0xFF;
    $a = ($rgba & 0x7F000000) >> 24; // GD alpha is 0..127 (0 opaque)
    // Convert GD alpha to 0..255-ish opacity
    $opacity = (int)round((127 - $a) * 255 / 127);
    return ($opacity > 10 && $r > 200);
}

// Trace boundary (your existing approach), but make step configurable.
$scanStep = 2; // you can change to 1 for more accuracy (slower)
$visited = array_fill(0, $h, array_fill(0, $w, false));

function traceBoundary($img, int $startX, int $startY, int $w, int $h, array &$visited): array {
    $boundary = [];
    $currX = $startX; $currY = $startY;
    $prevX = $startX - 1; $prevY = $startY;

    $dirs = [[-1,-1], [0,-1], [1,-1], [1,0], [1,1], [0,1], [-1,1], [-1,0]];
    $limit = 6000;

    do {
        $boundary[] = ['x' => $currX, 'y' => $currY];
        $visited[$currY][$currX] = true;

        $entryIdx = 0;
        for ($i = 0; $i < 8; $i++) {
            if ($currX + $dirs[$i][0] === $prevX && $currY + $dirs[$i][1] === $prevY) {
                $entryIdx = $i; break;
            }
        }

        $foundNext = false;
        for ($i = 1; $i <= 8; $i++) {
            $idx = ($entryIdx + $i) % 8;
            $nx = $currX + $dirs[$idx][0];
            $ny = $currY + $dirs[$idx][1];

            if (isVeg($img, $nx, $ny, $w, $h)) {
                $prevX = $currX; $prevY = $currY;
                $currX = $nx; $currY = $ny;
                $foundNext = true;
                break;
            }
        }

        $limit--;
    } while (($currX !== $startX || $currY !== $startY) && $foundNext && $limit > 0);

    return $boundary;
}

// Convert bitmap pixel -> Geo (via CSS px -> merc affine)
function bitmapPxToLngLat(int $xBmp, int $yBmp, float $dpr, float $mx0, float $my0, float $vx_x, float $vx_y, float $vy_x, float $vy_y): array {
    // Use pixel centers to reduce half-pixel drift
    $xCss = (($xBmp + 0.5) / $dpr);
    $yCss = (($yBmp + 0.5) / $dpr);

    $mx = $mx0 + $xCss * $vx_x + $yCss * $vy_x;
    $my = $my0 + $xCss * $vx_y + $yCss * $vy_y;

    [$lat, $lng] = latlng_from_merc($mx, $my);
    return [$lng, $lat]; // GeoJSON order
}

$features = [];

for ($y = 0; $y < $h; $y += $scanStep) {
    for ($x = 0; $x < $w; $x += $scanStep) {
        if (!$visited[$y][$x] && isVeg($img, $x, $y, $w, $h)) {
            $boundary = traceBoundary($img, $x, $y, $w, $h, $visited);

            // Noise filter
            if (count($boundary) > 25) {
                $coords = [];
                foreach ($boundary as $pt) {
                    $coords[] = bitmapPxToLngLat(
                        (int)$pt['x'], (int)$pt['y'],
                        $dpr,
                        $mx0, $my0,
                        $vx_x, $vx_y,
                        $vy_x, $vy_y
                    );
                }
                // Close ring
                if ($coords) $coords[] = $coords[0];

                $features[] = [
                    'type' => 'Feature',
                    'properties' => [
                        'src' => 'vegmask',
                        'points' => count($boundary),
                        'scanStep' => $scanStep
                    ],
                    'geometry' => [
                        'type' => 'Polygon',
                        'coordinates' => [$coords],
                    ]
                ];
            }
        }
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
        'basis' => [
            'vx' => [$vx_x, $vx_y],
            'vy' => [$vy_x, $vy_y],
            'originMerc' => [$mx0, $my0],
        ]
    ]
]);
