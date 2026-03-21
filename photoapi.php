<?php
/**
 * photoapi.php
 *
 * SEARCH: photoapi.php?lat=-31.9523&lng=115.8613
 * IMAGE:  photoapi.php?ref=PANO_ID&heading=90
 */

// --- CONFIGURATION ---
define('GOOGLE_API_KEY', 'AIzaSyBtOrhIJ0XTJ4KdUXSkeTrFy6sIIWbPqV4');
define('SCAN_RADIUS', 250); // Meters
define('GRID_STEP', 40);    // Meters between search points (lower = more thorough but slower)

// Performance tuning
define('MAX_CONCURRENT_REQUESTS', 12); // parallel metadata requests
define('HTTP_TIMEOUT', 6);             // seconds
define('CACHE_TTL', 86400 * 7);        // 7 days
define('CACHE_DIR', __DIR__ . '/photoapi_cache');

header('Access-Control-Allow-Origin: *');

// --- ROUTING ---
if (isset($_GET['ref']) && isset($_GET['heading'])) {
    serveStreetViewImage($_GET['ref'], $_GET['heading']);
}
elseif (isset($_GET['lat']) && isset($_GET['lng'])) {
    searchArea($_GET['lat'], $_GET['lng']);
}
else {
    header('Content-Type: application/json');
    echo json_encode(["error" => "Provide lat/lng to search, or ref/heading for image."]);
    exit;
}

/**
 * Performs a grid scan around the coordinate to find all unique Pano IDs
 * Keeps SAME output format:
 * {
 *   "status":"OK",
 *   "count":N,
 *   "results":[...]
 * }
 */
function searchArea($lat, $lng) {
    header('Content-Type: application/json');
    set_time_limit(60);

    ensureCacheDir();

    $lat = floatval($lat);
    $lng = floatval($lng);

    $foundPanos = [];
    $uniqueIds = [];

    // 1. Generate Grid Points
    $points = [];
    for ($i = -SCAN_RADIUS; $i <= SCAN_RADIUS; $i += GRID_STEP) {
        for ($j = -SCAN_RADIUS; $j <= SCAN_RADIUS; $j += GRID_STEP) {
            if (sqrt($i * $i + $j * $j) <= SCAN_RADIUS) {
                $searchLat = $lat + ($i / 111320);
                $searchLng = $lng + ($j / (111320 * max(cos(deg2rad($lat)), 0.000001)));

                $points[] = [
                    'lat' => round($searchLat, 7),
                    'lng' => round($searchLng, 7),
                ];
            }
        }
    }

    // 2. Remove duplicate points just in case
    $dedup = [];
    $uniquePoints = [];
    foreach ($points as $pt) {
        $k = $pt['lat'] . ',' . $pt['lng'];
        if (!isset($dedup[$k])) {
            $dedup[$k] = true;
            $uniquePoints[] = $pt;
        }
    }

    // 3. Fetch metadata in parallel (with cache)
    $responses = fetchMetadataBatch($uniquePoints);

    // 4. Process results
    foreach ($responses as $data) {
        if (!is_array($data)) {
            continue;
        }

        if (($data['status'] ?? '') === 'OK' && !empty($data['pano_id'])) {
            $panoId = $data['pano_id'];

            if (!isset($uniqueIds[$panoId])) {
                $uniqueIds[$panoId] = true;
                $foundPanos[] = [
                    "reference" => $panoId,
                    "lat" => $data['location']['lat'] ?? null,
                    "lng" => $data['location']['lng'] ?? null,
                    "date" => $data['date'] ?? 'Unknown'
                ];
            }
        }
    }

    echo json_encode([
        "status" => "OK",
        "count" => count($foundPanos),
        "results" => array_values($foundPanos)
    ]);
    exit;
}

/**
 * Fetches the JPG from Google and streams it
 * Keeps SAME request pattern and direct image output
 */
function serveStreetViewImage($panoId, $heading) {
    $panoId = urlencode((string)$panoId);
    $heading = intval($heading);

    $url = "https://maps.googleapis.com/maps/api/streetview?size=640x480&pano={$panoId}&heading={$heading}&fov=90&pitch=0&key=" . GOOGLE_API_KEY;

    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_CONNECTTIMEOUT => 4,
        CURLOPT_TIMEOUT => HTTP_TIMEOUT,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
        CURLOPT_USERAGENT => 'photoapi/1.0',
        CURLOPT_HEADER => true,
    ]);

    $resp = curl_exec($ch);

    if ($resp === false) {
        curl_close($ch);
        header("HTTP/1.1 404 Not Found");
        exit;
    }

    $statusCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $headerSize = curl_getinfo($ch, CURLINFO_HEADER_SIZE);
    $contentType = curl_getinfo($ch, CURLINFO_CONTENT_TYPE);

    $headers = substr($resp, 0, $headerSize);
    $body = substr($resp, $headerSize);

    curl_close($ch);

    if ($statusCode >= 200 && $statusCode < 300 && stripos((string)$contentType, 'image/') !== false) {
        header("Content-Type: image/jpeg");
        header("Cache-Control: public, max-age=86400");
        echo $body;
        exit;
    }

    // If Google returned JSON/error instead of an image, keep old behavior: 404
    header("HTTP/1.1 404 Not Found");
    exit;
}

/**
 * Parallel metadata fetch with cache
 */
function fetchMetadataBatch(array $points): array {
    $results = [];
    $queue = [];

    // Load from cache first
    foreach ($points as $idx => $pt) {
        $cacheKey = cacheKeyForPoint($pt['lat'], $pt['lng']);
        $cached = cacheGet($cacheKey);
        if ($cached !== null) {
            $results[$idx] = $cached;
        } else {
            $queue[$idx] = $pt;
        }
    }

    if (!$queue) {
        ksort($results);
        return array_values($results);
    }

    $queueIndexes = array_keys($queue);
    $queueCount = count($queueIndexes);
    $offset = 0;

    while ($offset < $queueCount) {
        $batchIndexes = array_slice($queueIndexes, $offset, MAX_CONCURRENT_REQUESTS, true);
        $offset += count($batchIndexes);

        $mh = curl_multi_init();
        $handles = [];

        foreach ($batchIndexes as $idx) {
            $pt = $queue[$idx];
            $url = "https://maps.googleapis.com/maps/api/streetview/metadata?location={$pt['lat']},{$pt['lng']}&key=" . GOOGLE_API_KEY;

            $ch = curl_init($url);
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_FOLLOWLOCATION => true,
                CURLOPT_CONNECTTIMEOUT => 3,
                CURLOPT_TIMEOUT => HTTP_TIMEOUT,
                CURLOPT_SSL_VERIFYPEER => true,
                CURLOPT_SSL_VERIFYHOST => 2,
                CURLOPT_USERAGENT => 'photoapi/1.0',
            ]);

            curl_multi_add_handle($mh, $ch);
            $handles[(int)$ch] = ['handle' => $ch, 'idx' => $idx, 'pt' => $pt];
        }

        $running = null;
        do {
            $mrc = curl_multi_exec($mh, $running);
            if ($running) {
                curl_multi_select($mh, 1.0);
            }
        } while ($running && $mrc == CURLM_OK);

        foreach ($handles as $meta) {
            $ch = $meta['handle'];
            $idx = $meta['idx'];
            $pt = $meta['pt'];

            $resp = curl_multi_getcontent($ch);
            $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);

            $data = null;
            if ($resp !== false && $httpCode >= 200 && $httpCode < 300) {
                $decoded = json_decode($resp, true);
                if (is_array($decoded)) {
                    $data = $decoded;
                    cacheSet(cacheKeyForPoint($pt['lat'], $pt['lng']), $decoded);
                }
            }

            $results[$idx] = $data;

            curl_multi_remove_handle($mh, $ch);
            curl_close($ch);
        }

        curl_multi_close($mh);
    }

    ksort($results);
    return array_values($results);
}

/**
 * Cache helpers
 */
function ensureCacheDir(): void {
    if (!is_dir(CACHE_DIR)) {
        @mkdir(CACHE_DIR, 0775, true);
    }
}

function cacheKeyForPoint($lat, $lng): string {
    return sha1($lat . ',' . $lng);
}

function cacheFilePath(string $key): string {
    return CACHE_DIR . '/' . $key . '.json';
}

function cacheGet(string $key): ?array {
    $file = cacheFilePath($key);
    if (!is_file($file)) {
        return null;
    }

    if ((time() - @filemtime($file)) > CACHE_TTL) {
        @unlink($file);
        return null;
    }

    $raw = @file_get_contents($file);
    if ($raw === false) {
        return null;
    }

    $data = json_decode($raw, true);
    return is_array($data) ? $data : null;
}

function cacheSet(string $key, array $data): void {
    $file = cacheFilePath($key);
    @file_put_contents($file, json_encode($data), LOCK_EX);
}
