<?php
/**
 * photoapi.php
 * 
 * SEARCH: photoapi.php?lat=-31.9523&lng=115.8613
 * IMAGE:  photoapi.php?ref=PANO_ID&heading=90
 */

// --- CONFIGURATION ---
define('GOOGLE_API_KEY', 'AIzaSyBtOrhIJ0XTJ4KdUXSkeTrFy6sIIWbPqV4');
define('SCAN_RADIUS', 350); // Meters
define('GRID_STEP', 40);    // Meters between search points (lower = more thorough but slower)

header('Access-Control-Allow-Origin: *');

// --- ROUTING ---

if (isset($_GET['ref']) && isset($_GET['heading'])) {
    // Mode 1: Serve the Image
    serveStreetViewImage($_GET['ref'], $_GET['heading']);
} 
elseif (isset($_GET['lat']) && isset($_GET['lng'])) {
    // Mode 2: Search Area for all Panos
    searchArea($_GET['lat'], $_GET['lng']);
} 
else {
    header('Content-Type: application/json');
    echo json_encode(["error" => "Provide lat/lng to search, or ref/heading for image."]);
}

/**
 * Performs a grid scan around the coordinate to find all unique Pano IDs
 */
function searchArea($lat, $lng) {
    header('Content-Type: application/json');
    set_time_limit(60); // Give script time to make multiple requests

    $lat = floatval($lat);
    $lng = floatval($lng);
    
    $foundPanos = [];
    $uniqueIds = [];

    // 1. Generate Grid Points (approx meters to degrees)
    $points = [];
    $degStep = GRID_STEP / 111320; 

    for ($i = -SCAN_RADIUS; $i <= SCAN_RADIUS; $i += GRID_STEP) {
        for ($j = -SCAN_RADIUS; $j <= SCAN_RADIUS; $j += GRID_STEP) {
            // Only search within the circle radius (Pythagoras)
            if (sqrt($i*$i + $j*$j) <= SCAN_RADIUS) {
                $searchLat = $lat + ($i / 111320);
                $searchLng = $lng + ($j / (111320 * cos(deg2rad($lat))));
                $points[] = ['lat' => $searchLat, 'lng' => $searchLng];
            }
        }
    }

    // 2. Loop through points and query Google Metadata API
    // Note: In production, using curl_multi would be faster.
    foreach ($points as $pt) {
        $url = "https://maps.googleapis.com/maps/api/streetview/metadata?location={$pt['lat']},{$pt['lng']}&key=" . GOOGLE_API_KEY;
        
        $resp = file_get_contents($url);
        if ($resp) {
            $data = json_decode($resp, true);
            if ($data['status'] === 'OK') {
                $panoId = $data['pano_id'];
                
                // Only add if we haven't seen this Pano ID in this scan
                if (!isset($uniqueIds[$panoId])) {
                    $uniqueIds[$panoId] = true;
                    $foundPanos[] = [
                        "reference" => $panoId,
                        "lat" => $data['location']['lat'],
                        "lng" => $data['location']['lng'],
                        "date" => $data['date'] ?? 'Unknown'
                    ];
                }
            }
        }
    }

    echo json_encode([
        "status" => "OK",
        "count" => count($foundPanos),
        "results" => $foundPanos
    ]);
}

/**
 * Fetches the JPG from Google and streams it
 */
function serveStreetViewImage($panoId, $heading) {
    $panoId = urlencode($panoId);
    $heading = intval($heading);
    
    // Using 640x480 (standard API size)
    $url = "https://maps.googleapis.com/maps/api/streetview?size=640x480&pano=$panoId&heading=$heading&fov=90&pitch=0&key=" . GOOGLE_API_KEY;

    $img = file_get_contents($url);
    if ($img) {
        header("Content-Type: image/jpeg");
        echo $img;
    } else {
        header("HTTP/1.1 404 Not Found");
    }
}
