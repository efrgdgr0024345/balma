<?php
declare(strict_types=1);

/**
 * frontage_api.php — SLIP Frontage Polygon + Geocoder Candidate API
 *
 * PURPOSE
 *   Turn the debug page into a clean JSON API endpoint.
 *
 * ENDPOINT
 *   GET /frontage_api.php
 *
 * BEHAVIOUR
 *   - If lat/lng are missing: returns a JSON help payload describing usage.
 *   - If lat/lng present: returns JSON with:
 *       * polygon hits (frontage/address polygons layer 4)
 *       * nearby polygons (context)
 *       * geocoder candidates (ESRIWAGeocoder findAddressCandidates)
 *       * "best" chosen result (polygon_hit preferred, else geocoder)
 *
 * REQUIRED QUERY PARAMS
 *   lat (float)   -90..90
 *   lng (float)  -180..180
 *
 * OPTIONAL QUERY PARAMS
 *   polyTol (int)   0..50      default 2     (meters, tolerance for "hit")
 *   polyR   (int)   1..5000    default 250   (meters, nearby context radius)
 *   geoDist (int)   5..2000    default 200   (meters, geocoder search radius)
 *   geoMax  (int)   1..25      default 10    (max geocoder candidates)
 *   debug   (0|1)   default 0  (include debug log)
 *
 * EXAMPLES
 *   /frontage_api.php?lat=-31.786404&lng=115.995077
 *   /frontage_api.php?lat=-31.786404&lng=115.995077&polyTol=5&polyR=500&geoDist=250&geoMax=15&debug=1
 *
 * NOTES
 *   - ESRIWAGeocoder (SLIP) does NOT support reverseGeocode, so we use findAddressCandidates.
 *   - "Polygon hit" uses MapServer/4 query with spatialRel=Intersects and distance tolerance.
 */

// Keep API responses JSON-only in production; route PHP notices/warnings to logs.
error_reporting(E_ALL & ~E_DEPRECATED & ~E_USER_DEPRECATED);
ini_set('display_errors', '0');

/* ===================== UTIL ===================== */

function json_out(int $status, array $payload): void {
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
    header('Access-Control-Allow-Origin: *');
    header('Access-Control-Allow-Methods: GET, OPTIONS');
    header('Access-Control-Allow-Headers: Content-Type, Accept, Origin, User-Agent');
    echo json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'OPTIONS') {
    // CORS preflight
    json_out(200, ['ok' => true]);
}

function fget(string $k, $default = null) {
    return $_GET[$k] ?? $default;
}

function clamp_int($v, int $min, int $max, int $default): int {
    if ($v === null || $v === '' || !is_numeric($v)) return $default;
    $i = (int)$v;
    return max($min, min($max, $i));
}

function clamp_float($v, float $min, float $max, float $default): float {
    if ($v === null || $v === '' || !is_numeric($v)) return $default;
    $f = (float)$v;
    return max($min, min($max, $f));
}

function curl_json(string $url, array &$debug, int $timeout = 25): array {
    $debug[] = "REQUEST: {$url}";

    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => $timeout,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_USERAGENT => 'Mozilla/5.0 (FrontageAPI)',
        CURLOPT_HTTPHEADER => ['Accept: application/json'],
        CURLOPT_REFERER => 'https://locate.wa.gov.au/',
        CURLOPT_ENCODING => 'gzip,deflate',
    ]);

    $res  = curl_exec($ch);
    $http = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err  = curl_error($ch);
    curl_close($ch);

    $debug[] = "HTTP: {$http}  BYTES: " . strlen((string)$res);
    if ($err) $debug[] = "CURL_ERR: {$err}";

    $json = json_decode($res ?: '', true);
    if (!is_array($json)) {
        $debug[] = "JSON DECODE FAILED";
        return [];
    }
    if (isset($json['error']) && is_array($json['error'])) {
        $debug[] = "ARCGIS_ERROR: " . (string)($json['error']['message'] ?? 'Unknown error');
    }
    return $json;
}

function querySLIPLayerGeoJSON(string $layerUrl, array $params, array &$debug): array {
    $params = array_merge([
        'f' => 'geojson',
        'outSR' => '4326',
        'inSR' => '4326',
        'returnGeometry' => 'true',
        'outFields' => '*',
        'geometryPrecision' => 7,
        'resultRecordCount' => 1000,
        'spatialRel' => 'esriSpatialRelIntersects',
        'where' => '1=1',
    ], $params);

    $url  = rtrim($layerUrl, '/') . "/query?" . http_build_query($params);
    $json = curl_json($url, $debug);

    if (!isset($json['type'], $json['features']) || !is_array($json['features'])) {
        return ['type' => 'FeatureCollection', 'features' => []];
    }
    return $json;
}

function slipFindAddressCandidates(float $lat, float $lng, int $distanceM, int $maxLocations, array &$debug): array {
    $distanceM    = max(5, min(2000, $distanceM));
    $maxLocations = max(1, min(25, $maxLocations));

    $base = "https://services.slip.wa.gov.au/public/rest/services/Geocoder/ESRIWAGeocoder/GeocodeServer/findAddressCandidates";
    $url  = $base . "?" . http_build_query([
        'f' => 'json',
        'location' => "{$lng},{$lat}",
        'distance' => $distanceM,
        'maxLocations' => $maxLocations,
        'outSR' => 4326,
        'outFields' => '*',
    ]);

    return curl_json($url, $debug);
}

function slipFindAddressCandidatesByQuery(string $query, int $maxLocations, array &$debug): array {
    $query = trim($query);
    if ($query === '') {
        return [];
    }

    $maxLocations = max(1, min(25, $maxLocations));
    $base = "https://services.slip.wa.gov.au/public/rest/services/Geocoder/ESRIWAGeocoder/GeocodeServer/findAddressCandidates";
    $url  = $base . "?" . http_build_query([
        'f' => 'json',
        'SingleLine' => $query,
        'maxLocations' => $maxLocations,
        'outSR' => 4326,
        'outFields' => '*',
    ]);

    return curl_json($url, $debug);
}

function formatFrontageAddress(array $props): string {
    $lot  = trim((string)($props['lot_number'] ?? ''));
    $n1   = trim((string)($props['road_number_1'] ?? ''));
    $n2   = trim((string)($props['road_number_2'] ?? ''));
    $road = trim((string)($props['road_name'] ?? ''));
    $type = trim((string)($props['road_type'] ?? ''));
    $suf  = trim((string)($props['road_suffix'] ?? ''));
    $loc  = trim((string)($props['locality'] ?? ''));

    $num = '';
    if ($n1 !== '') $num = $n1 . ($n2 !== '' ? "-{$n2}" : '');

    $street = trim(implode(' ', array_filter([$num, $road, $type, $suf])));
    if ($street === '') return '';

    if ($lot !== '') $street = "LOT {$lot} {$street}";
    if ($loc !== '') $street .= ", {$loc}";

    return $street;
}

function extractFrontageAddressParts(array $props): array {
    $lot      = trim((string)($props['lot_number'] ?? ''));
    $n1       = trim((string)($props['road_number_1'] ?? ''));
    $n2       = trim((string)($props['road_number_2'] ?? ''));
    $road     = trim((string)($props['road_name'] ?? ''));
    $type     = trim((string)($props['road_type'] ?? ''));
    $suffix   = trim((string)($props['road_suffix'] ?? ''));
    $locality = trim((string)($props['locality'] ?? ''));
    $state    = trim((string)($props['state'] ?? ''));
    $postcode = trim((string)($props['postcode'] ?? ''));

    $houseNo = '';
    if ($n1 !== '') $houseNo = $n1 . ($n2 !== '' ? "-{$n2}" : '');

    return [
        'lot_no' => $lot,
        'street_no' => $houseNo,
        'street_name' => trim(implode(' ', array_filter([$road, $type, $suffix]))),
        'suburb' => $locality,
        'state' => $state,
        'postcode' => $postcode,
    ];
}

function formatCandidateAddress(array $cand): string {
    if (!empty($cand['address']) && is_string($cand['address'])) return trim($cand['address']);
    $a = $cand['attributes'] ?? null;
    if (is_array($a)) {
        foreach (['LongLabel', 'Match_addr', 'ShortLabel'] as $k) {
            if (!empty($a[$k]) && is_string($a[$k])) return trim($a[$k]);
        }
    }
    return '';
}

function centroidFast(array $geom): ?array {
    $type   = $geom['type'] ?? '';
    $coords = $geom['coordinates'] ?? null;
    if (!is_array($coords)) return null;

    if ($type === 'Point' && isset($coords[0], $coords[1])) {
        return ['lat' => (float)$coords[1], 'lng' => (float)$coords[0]];
    }

    // Fast centroid-ish: average first ring vertices (good enough for ranking)
    $sumLat = 0.0; $sumLng = 0.0; $n = 0;

    if ($type === 'Polygon' && isset($coords[0]) && is_array($coords[0])) {
        foreach ($coords[0] as $pt) {
            if (is_array($pt) && isset($pt[0], $pt[1])) {
                $sumLng += (float)$pt[0]; $sumLat += (float)$pt[1]; $n++;
            }
        }
    } elseif ($type === 'MultiPolygon' && isset($coords[0][0]) && is_array($coords[0][0])) {
        foreach ($coords[0][0] as $pt) {
            if (is_array($pt) && isset($pt[0], $pt[1])) {
                $sumLng += (float)$pt[0]; $sumLat += (float)$pt[1]; $n++;
            }
        }
    } else {
        return null;
    }

    if ($n <= 0) return null;
    return ['lat' => $sumLat / $n, 'lng' => $sumLng / $n];
}

function dist_m_approx(float $lat1, float $lng1, float $lat2, float $lng2): float {
    $mPerDegLat = 111320.0;
    $mPerDegLng = cos(deg2rad(($lat1 + $lat2) * 0.5)) * 111320.0;
    $dx = ($lng2 - $lng1) * $mPerDegLng;
    $dy = ($lat2 - $lat1) * $mPerDegLat;
    return sqrt($dx * $dx + $dy * $dy);
}

/* ===================== HELP (NO GPS) ===================== */

function help_payload(): array {
    $self = basename($_SERVER['SCRIPT_NAME'] ?? 'frontage_api.php');

    return [
        'ok' => true,
        'help' => [
            'name' => 'SLIP Frontage / Address API',
            'endpoint' => $self,
            'method' => 'GET',
            'requires' => ['lat', 'lng'],
            'params' => [
                'lat' => 'float (-90..90) REQUIRED',
                'lng' => 'float (-180..180) REQUIRED',
                'polyTol' => 'int meters (0..50) default 2 (tolerance for polygon hit)',
                'polyR' => 'int meters (1..5000) default 250 (nearby context radius)',
                'geoDist' => 'int meters (5..2000) default 200 (geocoder search radius)',
                'geoMax' => 'int (1..25) default 10 (max geocoder candidates)',
                'debug' => '0|1 default 0 (include server debug log)',
            ],
            'example_urls' => [
                "{$self}?lat=-31.786404&lng=115.995077",
                "{$self}?lat=-31.786404&lng=115.995077&polyTol=5&polyR=500&geoDist=250&geoMax=15&debug=1",
            ],
            'returns' => [
                'best' => 'best overall result (polygon_hit preferred else geocoder)',
                'polygon_hits' => 'ranked hit polygons, best + items',
                'polygon_nearby' => 'GeoJSON FeatureCollection of nearby polygons for context',
                'geocoder' => 'ranked geocoder candidates, best + items',
            ],
            'data_sources' => [
                'Frontage/address polygons' => 'SLIP_Public_Services/Places_and_Addresses/MapServer/4 (GeoJSON query)',
                'Geocoder candidates' => 'Geocoder/ESRIWAGeocoder/GeocodeServer/findAddressCandidates',
            ],
        ],
    ];
}

/* ===================== API HANDLER ===================== */

$action = strtolower(trim((string)fget('action', '')));
if ($action === 'geocode') {
    $debug = [];
    $query = trim((string)fget('q', fget('singleLine', '')));
    if ($query === '') {
        json_out(400, ['ok' => false, 'error' => 'Missing geocode query (q)']);
    }

    $geoMax = clamp_int(fget('maxLocations', fget('geoMax')), 1, 25, 5);
    $geoRaw = slipFindAddressCandidatesByQuery($query, $geoMax, $debug);
    $geoCands = $geoRaw['candidates'] ?? [];
    if (!is_array($geoCands)) $geoCands = [];

    json_out(200, [
        'ok' => true,
        'query' => $query,
        'count' => count($geoCands),
        'candidates' => $geoCands,
    ]);
}

$latRaw = fget('lat', null);
$lngRaw = fget('lng', null);

// If missing GPS data, return help text as JSON
if ($latRaw === null || $lngRaw === null || $latRaw === '' || $lngRaw === '') {
    json_out(200, help_payload());
}

$debug = [];

$lat = clamp_float($latRaw, -90, 90, 0);
$lng = clamp_float($lngRaw, -180, 180, 0);
if ($lat === 0.0 && $lng === 0.0) {
    json_out(400, [
        'ok' => false,
        'error' => 'Missing/invalid lat/lng',
        'hint' => 'Call without lat/lng to get help payload.',
    ]);
}

$polyTol   = clamp_int(fget('polyTol'), 0, 50, 2);
$polyR     = clamp_int(fget('polyR'), 1, 5000, 250);
$geoDist   = clamp_int(fget('geoDist'), 5, 2000, 200);
$geoMax    = clamp_int(fget('geoMax'), 1, 25, 10);
$wantDebug = (string)fget('debug', '0') === '1';

$ADDR_LAYER = "https://services.slip.wa.gov.au/public/rest/services/SLIP_Public_Services/Places_and_Addresses/MapServer/4";

// A) “Containing/intersecting” (with tolerance) – primary
$hitFC = querySLIPLayerGeoJSON($ADDR_LAYER, [
    'geometry'     => "{$lng},{$lat}",
    'geometryType' => 'esriGeometryPoint',
    'distance'     => $polyTol,
    'units'        => 'esriSRUnit_Meter',
], $debug);

// B) “Nearby context” (radius)
$nearFC = querySLIPLayerGeoJSON($ADDR_LAYER, [
    'geometry'     => "{$lng},{$lat}",
    'geometryType' => 'esriGeometryPoint',
    'distance'     => $polyR,
    'units'        => 'esriSRUnit_Meter',
], $debug);

// Rank hit features by centroid distance
$rankedHits = [];
foreach (($hitFC['features'] ?? []) as $f) {
    if (!is_array($f)) continue;
    $g = $f['geometry'] ?? null;
    $p = $f['properties'] ?? [];
    if (!is_array($g) || !is_array($p)) continue;

    $c = centroidFast($g);
    if (!$c) continue;

    $d = dist_m_approx($lat, $lng, (float)$c['lat'], (float)$c['lng']);
    $rankedHits[] = [
        'distance_m'   => $d,
        'centroid'     => $c,
        'address_text' => formatFrontageAddress($p),
        'properties'   => $p,
        'geometry'     => $g,
    ];
}
usort($rankedHits, fn($a, $b) => $a['distance_m'] <=> $b['distance_m']);
$bestPoly = $rankedHits[0] ?? null;

// Geocoder candidates
$geoRaw   = slipFindAddressCandidates($lat, $lng, $geoDist, $geoMax, $debug);
$geoCands = $geoRaw['candidates'] ?? [];
if (!is_array($geoCands)) $geoCands = [];

// Normalize candidates
$normGeo = [];
foreach ($geoCands as $c) {
    if (!is_array($c)) continue;
    $loc = $c['location'] ?? null;
    if (!is_array($loc) || !isset($loc['x'], $loc['y'])) continue;

    $addr = formatCandidateAddress($c);
    $normGeo[] = [
        'score'      => (float)($c['score'] ?? 0),
        'address'    => $addr,
        'location'   => ['lng' => (float)$loc['x'], 'lat' => (float)$loc['y']],
        'attributes' => $c['attributes'] ?? new stdClass(),
    ];
}

// Best geocoder = highest score
$bestGeo = null;
if ($normGeo) {
    usort($normGeo, fn($a, $b) => $b['score'] <=> $a['score']);
    $bestGeo = $normGeo[0];
}

// Rescue fallback for sparse areas / strict input params.
// If both channels are empty, widen search once so UI can still progress.
$rescueMode = null;
if (!$bestPoly && !$bestGeo) {
    $rescuePolyR = max($polyR, 600);
    $rescueFC = querySLIPLayerGeoJSON($ADDR_LAYER, [
        'geometry'     => "{$lng},{$lat}",
        'geometryType' => 'esriGeometryPoint',
        'distance'     => $rescuePolyR,
        'units'        => 'esriSRUnit_Meter',
        'resultRecordCount' => 1500,
    ], $debug);

    $rescueHits = [];
    foreach (($rescueFC['features'] ?? []) as $f) {
        if (!is_array($f)) continue;
        $g = $f['geometry'] ?? null;
        $pr = $f['properties'] ?? [];
        if (!is_array($g) || !is_array($pr)) continue;
        $c = centroidFast($g);
        if (!$c) continue;
        $rescueHits[] = [
            'distance_m'   => dist_m_approx($lat, $lng, (float)$c['lat'], (float)$c['lng']),
            'centroid'     => $c,
            'address_text' => formatFrontageAddress($pr),
            'properties'   => $pr,
            'geometry'     => $g,
        ];
    }
    usort($rescueHits, fn($a, $b) => $a['distance_m'] <=> $b['distance_m']);
    if ($rescueHits) {
        $bestPoly = $rescueHits[0];
        $rankedHits = $rescueHits;
        $rescueMode = 'polygon_nearby_fallback';
    }

    if (!$bestPoly) {
        $rescueGeo = slipFindAddressCandidates($lat, $lng, max($geoDist, 600), max($geoMax, 20), $debug);
        $rescueCands = $rescueGeo['candidates'] ?? [];
        if (!is_array($rescueCands)) $rescueCands = [];

        $rescueNorm = [];
        foreach ($rescueCands as $c) {
            if (!is_array($c)) continue;
            $loc = $c['location'] ?? null;
            if (!is_array($loc) || !isset($loc['x'], $loc['y'])) continue;
            $rescueNorm[] = [
                'score'      => (float)($c['score'] ?? 0),
                'address'    => formatCandidateAddress($c),
                'location'   => ['lng' => (float)$loc['x'], 'lat' => (float)$loc['y']],
                'attributes' => $c['attributes'] ?? new stdClass(),
            ];
        }
        if ($rescueNorm) {
            usort($rescueNorm, fn($a, $b) => $b['score'] <=> $a['score']);
            $normGeo = $rescueNorm;
            $bestGeo = $rescueNorm[0];
            $rescueMode = 'geocoder_wide_fallback';
        }
    }
}

// Best overall decision
$bestOverall = $bestPoly ? [
    'source'  => 'polygon_hit',
    'address' => ($bestPoly['address_text'] ?: '(polygon hit but no address fields)'),
    'address_parts' => extractFrontageAddressParts($bestPoly['properties'] ?? []),
    'meta'    => array_filter(['distance_m' => $bestPoly['distance_m'], 'mode' => $rescueMode]),
] : ($bestGeo ? [
    'source'  => 'geocoder',
    'address' => ($bestGeo['address'] ?: '(geocoder candidate but empty address)'),
    'address_parts' => new stdClass(),
    'meta'    => array_filter(['score' => $bestGeo['score'], 'mode' => $rescueMode]),
] : [
    'source'  => 'none',
    'address' => 'No match',
    'address_parts' => new stdClass(),
    'meta'    => new stdClass(),
]);

$payload = [
    'ok' => true,
    'query' => [
        'lat' => $lat,
        'lng' => $lng,
        'polyTol_m' => $polyTol,
        'polyR_m' => $polyR,
        'geoDist_m' => $geoDist,
        'geoMax' => $geoMax,
    ],
    'best' => $bestOverall,
    'polygon_hits' => [
        'count' => count($rankedHits),
        'best'  => $bestPoly ?: new stdClass(),
        'items' => array_slice($rankedHits, 0, 50),
    ],
    'polygon_nearby' => $nearFC,
    'geocoder' => [
        'count' => count($normGeo),
        'best'  => $bestGeo ?: new stdClass(),
        'items' => array_slice($normGeo, 0, 50),
    ],
];

if ($wantDebug) $payload['debug'] = $debug;

json_out(200, $payload);
