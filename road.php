<?php
declare(strict_types=1);

/**
 * planwa_roads_geojson_api.php
 *
 * PURPOSE
 * - Single-file PHP JSON API.
 * - Input: GPS coords (lat,lng) via URL + radius meters.
 * - Output: JSON where each feature is a ROAD, with polygon rings converted to GPS (lat,lng).
 *
 * EXAMPLES
 * - /planwa_roads_geojson_api.php?lat=-31.9505&lng=115.8605&r=300
 * - /planwa_roads_geojson_api.php?lat=-31.9&lng=115.8&r=500&format=geojson
 *
 * NOTES
 * - Uses PlanWA ArcGIS MapServer layer 11 (as per your original).
 * - Converts ESRI polygon rings from EPSG:3857 -> WGS84 (EPSG:4326).
 * - Server-side filters to road-ish features (same logic you had).
 */

const PLANWA_LAYER_QUERY_URL =
    'https://espatial.dplh.wa.gov.au/Geocortex/Essentials/GCX4150/REST/sites/PlanWA_B/map/mapservices/4/rest/services/x/MapServer/11/query';

const WKID_WEB_MERCATOR = 102100; // EPSG:3857
const EARTH_RADIUS_M = 6378137.0;

// -------------------- Helpers --------------------

function json_out(int $status, array $payload): void {
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
    echo json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    exit;
}

function http_get_json(string $url, int $timeoutSec = 25): array {
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_CONNECTTIMEOUT => $timeoutSec,
        CURLOPT_TIMEOUT        => $timeoutSec,
        CURLOPT_ENCODING       => 'gzip,deflate',
        CURLOPT_HTTPHEADER     => [
            'Accept: application/json',
            'User-Agent: planwa_roads_geojson_api/1.0',
        ],
    ]);
    $raw  = curl_exec($ch);
    $err  = curl_error($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if ($raw === false) {
        throw new RuntimeException("HTTP request failed: {$err}");
    }
    if ($code < 200 || $code >= 300) {
        throw new RuntimeException("HTTP {$code} from PlanWA. Body: " . substr($raw, 0, 800));
    }

    $json = json_decode($raw, true);
    if (!is_array($json)) {
        throw new RuntimeException("Invalid JSON from PlanWA. Body: " . substr($raw, 0, 800));
    }
    return $json;
}

/**
 * WGS84 -> WebMercator
 */
function wgs84_to_mercator(float $lat, float $lng): array {
    // clamp latitude to WebMercator limits
    $maxLat = 85.05112878;
    if ($lat > $maxLat) $lat = $maxLat;
    if ($lat < -$maxLat) $lat = -$maxLat;

    $x = EARTH_RADIUS_M * deg2rad($lng);
    $y = EARTH_RADIUS_M * log(tan(M_PI / 4 + deg2rad($lat) / 2));
    return [$x, $y];
}

/**
 * WebMercator -> WGS84
 */
function mercator_to_wgs84(float $x, float $y): array {
    $lng = rad2deg($x / EARTH_RADIUS_M);
    $lat = rad2deg(2 * atan(exp($y / EARTH_RADIUS_M)) - M_PI / 2);
    return [$lat, $lng];
}

/**
 * Build an ArcGIS envelope geometry in EPSG:3857
 */
function build_envelope_geometry_3857(float $x, float $y, float $radiusMeters): array {
    return [
        'xmin' => $x - $radiusMeters,
        'ymin' => $y - $radiusMeters,
        'xmax' => $x + $radiusMeters,
        'ymax' => $y + $radiusMeters,
        'spatialReference' => [
            'wkid' => WKID_WEB_MERCATOR,
            'latestWkid' => 3857,
        ],
    ];
}

function is_road_feature(array $attributes): bool {
    $landType = strtoupper((string)($attributes['LAND_TYPE'] ?? ''));
    if ($landType === 'ROAD') return true;

    $usageCode = (string)($attributes['USAGE_CODE'] ?? '');
    $usageDesc = strtoupper((string)($attributes['USAGE_DESCRIPTION'] ?? ''));
    $pi        = strtoupper((string)($attributes['PI'] ?? ''));
    $piParcel  = strtoupper((string)($attributes['PI_PARCEL'] ?? ''));
    $piType    = (int)($attributes['PI_TYPE'] ?? 0);

    if ($usageCode === '13') return true;
    if ($usageDesc !== '' && str_contains($usageDesc, 'ROAD')) return true;
    if (($pi !== '' && str_contains($pi, 'ROAD')) || ($piParcel !== '' && str_contains($piParcel, 'ROAD'))) return true;
    if ($piType === 3) return true;

    return false;
}

/**
 * Query PlanWA and return ONLY road features (raw ESRI features, EPSG:3857 rings).
 */
function planwa_query_roads_only_3857(float $x3857, float $y3857, float $radiusMeters, int $pageSize = 2000): array {
    $geom = build_envelope_geometry_3857($x3857, $y3857, $radiusMeters);

    $allRoads = [];
    $offset = 0;

    while (true) {
        $params = [
            'f' => 'json',
            'returnGeometry' => 'true',
            'spatialRel' => 'esriSpatialRelIntersects',
            'geometry' => json_encode($geom, JSON_UNESCAPED_SLASHES),
            'geometryType' => 'esriGeometryEnvelope',
            'inSR' => (string)WKID_WEB_MERCATOR,
            'outFields' => '*',
            'outSR' => (string)WKID_WEB_MERCATOR,
            'resultOffset' => (string)$offset,
            'resultRecordCount' => (string)$pageSize,
        ];

        $url = PLANWA_LAYER_QUERY_URL . '?' . http_build_query($params);
        $json = http_get_json($url);

        if (!empty($json['error'])) {
            $msg = (string)($json['error']['message'] ?? 'Unknown error');
            throw new RuntimeException("ArcGIS error: {$msg}");
        }

        $features = $json['features'] ?? [];
        if (!is_array($features) || count($features) === 0) {
            break;
        }

        foreach ($features as $f) {
            if (!is_array($f)) continue;
            $attr = $f['attributes'] ?? [];
            if (is_array($attr) && is_road_feature($attr)) {
                $allRoads[] = $f;
            }
        }

        $exceeded = (bool)($json['exceededTransferLimit'] ?? false);
        if (!$exceeded && count($features) < $pageSize) {
            break;
        }

        $offset += count($features);
        if ($offset > 200000) {
            throw new RuntimeException("Pagination safety stop (offset > 200000).");
        }
    }

    return $allRoads;
}

/**
 * Convert ESRI polygon rings (EPSG:3857) to GPS rings (WGS84).
 * Output format (for each ring): [[lat,lng],[lat,lng],...]
 */
function rings_3857_to_gps(array $rings): array {
    $out = [];
    foreach ($rings as $ring) {
        if (!is_array($ring)) continue;
        $gpsRing = [];
        foreach ($ring as $pt) {
            if (!is_array($pt) || count($pt) < 2) continue;
            $x = (float)$pt[0];
            $y = (float)$pt[1];
            [$lat, $lng] = mercator_to_wgs84($x, $y);
            $gpsRing[] = [$lat, $lng];
        }
        if (count($gpsRing) >= 3) {
            $out[] = $gpsRing;
        }
    }
    return $out;
}

/**
 * Convert to "custom" JSON format you described:
 * - type: "road"
 * - edges: rings in GPS coords
 */
function to_custom_roads_payload(array $roads3857): array {
    $features = [];
    foreach ($roads3857 as $f) {
        if (!is_array($f)) continue;
        $attrs = is_array($f['attributes'] ?? null) ? $f['attributes'] : [];
        $rings = $f['geometry']['rings'] ?? null;
        if (!is_array($rings)) continue;

        $gpsRings = rings_3857_to_gps($rings);
        if (!$gpsRings) continue;

        $features[] = [
            'kind' => 'road',
            'id' => $attrs['OBJECTID'] ?? ($attrs['FID'] ?? null),
            'properties' => [
                'LAND_TYPE' => $attrs['LAND_TYPE'] ?? null,
                'USAGE_CODE' => $attrs['USAGE_CODE'] ?? null,
                'USAGE_DESCRIPTION' => $attrs['USAGE_DESCRIPTION'] ?? null,
                'LOCALITY' => $attrs['LOCALITY'] ?? null,
                'LGA_NAMES' => $attrs['LGA_NAMES'] ?? null,
                'LAND_AREA' => $attrs['LAND_AREA'] ?? ($attrs['CALC_AREA'] ?? null),
                'PI' => $attrs['PI'] ?? null,
                'PI_PARCEL' => $attrs['PI_PARCEL'] ?? null,
                'PI_TYPE' => $attrs['PI_TYPE'] ?? null,
            ],
            'rings_gps' => $gpsRings,
        ];
    }

    return $features;
}

/**
 * Convert to proper GeoJSON FeatureCollection (Polygon / MultiPolygon) in WGS84.
 * GeoJSON coordinates must be [lng, lat]
 */
function to_geojson_featurecollection(array $roads3857): array {
    $features = [];

    foreach ($roads3857 as $f) {
        if (!is_array($f)) continue;
        $attrs = is_array($f['attributes'] ?? null) ? $f['attributes'] : [];
        $rings = $f['geometry']['rings'] ?? null;
        if (!is_array($rings)) continue;

        // Each ESRI "rings" is a Polygon with possible holes.
        // We'll emit as a GeoJSON Polygon: [ [ [lng,lat]... ], [hole]... ]
        $geojsonRings = [];
        foreach ($rings as $ring) {
            if (!is_array($ring)) continue;
            $coords = [];
            foreach ($ring as $pt) {
                if (!is_array($pt) || count($pt) < 2) continue;
                [$lat, $lng] = mercator_to_wgs84((float)$pt[0], (float)$pt[1]);
                $coords[] = [$lng, $lat]; // GeoJSON order
            }
            if (count($coords) >= 3) $geojsonRings[] = $coords;
        }
        if (!$geojsonRings) continue;

        $features[] = [
            'type' => 'Feature',
            'properties' => array_merge(['kind' => 'road'], $attrs),
            'geometry' => [
                'type' => 'Polygon',
                'coordinates' => $geojsonRings,
            ],
        ];
    }

    return [
        'type' => 'FeatureCollection',
        'features' => $features,
    ];
}

// -------------------- Request handling --------------------

$lat = isset($_GET['lat']) ? (float)$_GET['lat'] : null;
$lng = isset($_GET['lng']) ? (float)$_GET['lng'] : null;
$r   = isset($_GET['r']) ? (float)$_GET['r'] : 300.0;

// Optional: allow x/y in 3857 too
$x3857 = isset($_GET['x']) ? (float)$_GET['x'] : null;
$y3857 = isset($_GET['y']) ? (float)$_GET['y'] : null;

$format = strtolower((string)($_GET['format'] ?? 'custom')); // "custom" | "geojson"

if (!is_finite($r) || $r <= 0 || $r > 5000) {
    json_out(400, ['ok' => false, 'error' => 'Invalid radius. Use r between 1 and 5000 (meters).']);
}

$haveLatLng = is_float($lat) && is_float($lng) && is_finite($lat) && is_finite($lng);
$haveXY     = is_float($x3857) && is_float($y3857) && is_finite($x3857) && is_finite($y3857);

if (!$haveLatLng && !$haveXY) {
    json_out(400, [
        'ok' => false,
        'error' => 'Missing coordinates. Provide lat & lng (WGS84) OR x & y (EPSG:3857).',
        'examples' => [
            '?lat=-31.9505&lng=115.8605&r=300',
            '?x=12886356.964872636&y=-3735917.415522018&r=300',
            '?lat=-31.9505&lng=115.8605&r=300&format=geojson',
        ],
    ]);
}

if ($haveLatLng) {
    if ($lat < -90 || $lat > 90 || $lng < -180 || $lng > 180) {
        json_out(400, ['ok' => false, 'error' => 'Invalid lat/lng ranges.']);
    }
    [$x3857, $y3857] = wgs84_to_mercator($lat, $lng);
} else {
    // derive lat/lng for reporting
    [$lat, $lng] = mercator_to_wgs84((float)$x3857, (float)$y3857);
}

try {
    $roads3857 = planwa_query_roads_only_3857((float)$x3857, (float)$y3857, $r);

    if ($format === 'geojson') {
        $geo = to_geojson_featurecollection($roads3857);
        json_out(200, [
            'ok' => true,
            'input' => [
                'lat' => $lat,
                'lng' => $lng,
                'radius_m' => $r,
                'format' => 'geojson',
            ],
            'counts' => [
                'roads' => count($geo['features']),
            ],
            'geojson' => $geo,
        ]);
    }

    // default: your requested custom JSON with GPS rings
    $features = to_custom_roads_payload($roads3857);

    json_out(200, [
        'ok' => true,
        'input' => [
            'lat' => $lat,
            'lng' => $lng,
            'radius_m' => $r,
            'format' => 'custom',
        ],
        'counts' => [
            'roads' => count($features),
        ],
        'roads' => $features,
    ]);

} catch (Throwable $e) {
    json_out(500, ['ok' => false, 'error' => $e->getMessage()]);
}
