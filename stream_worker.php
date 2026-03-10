<?php
/**
 * stream_worker.php
 * -----------------------------------------------------------------------------
 * SSE worker: streams lot, lot_address, roads, neighbors, contours_10m, done.
 *
 * Address logic (upgraded, non-breaking):
 * 1) STRICT: try address points intersecting LOT polygon (often empty in WA)
 * 2) SMART: query candidate address points near lot; choose best by:
 *    - distance to FRONTAGE segments (lot boundary within 2m of road geometry)
 *    - distance to lot boundary / centroid as tie-breakers
 *    - NEIGHBOR COMPARISON: reject candidates that score better for a neighbor lot
 *
 * Road geometry for frontage:
 * - Prefer road parcel polygons from road.php (Option A)
 * - Fallback to SLIP road lines if road.php unavailable
 *
 * Corner lots: can have multiple frontage segments automatically.
 * Battle-axe: frontage segments may be tiny; if none found at 2m, widen to 8m (scoring only).
 */

header('Content-Type: text/event-stream');
header('Cache-Control: no-cache');
header('Connection: keep-alive');
header('X-Accel-Buffering: no');
error_reporting(0);
set_time_limit(0);

$lat = (float)($_GET['lat'] ?? 0);
$lng = (float)($_GET['lng'] ?? 0);

function sendEvent($event, $data) {
    echo "event: $event\n";
    echo "data: " . json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n\n";
    @ob_flush(); @flush();
}

if ($lat === 0.0 || $lng === 0.0) {
    sendEvent('error', ['error' => 'Missing/invalid lat/lng']);
    sendEvent('done', ['status' => 'complete']);
    exit;
}

function getDistance($lat1, $lon1, $lat2, $lon2) {
    $r = 6371000;
    $dLat = deg2rad($lat2 - $lat1);
    $dLon = deg2rad($lon2 - $lon1);
    $a = sin($dLat/2)**2 + cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * sin($dLon/2)**2;
    return $r * (2 * atan2(sqrt($a), sqrt(1-$a)));
}

/**
 * Project lon/lat to local meters (equirectangular), accurate enough for <~2km.
 */
function ll_to_local_xy_m($lng, $lat, $lat0) {
    $R = 6378137.0;
    $x = deg2rad($lng) * $R * cos(deg2rad($lat0));
    $y = deg2rad($lat) * $R;
    return [$x, $y];
}

function dist_point_to_segment_m($px, $py, $ax, $ay, $bx, $by) {
    $vx = $bx - $ax; $vy = $by - $ay;
    $wx = $px - $ax; $wy = $py - $ay;
    $c1 = $wx*$vx + $wy*$vy;
    if ($c1 <= 0) return sqrt(($px-$ax)**2 + ($py-$ay)**2);
    $c2 = $vx*$vx + $vy*$vy;
    if ($c2 <= 0) return sqrt(($px-$ax)**2 + ($py-$ay)**2);
    $t = $c1 / $c2;
    if ($t >= 1) return sqrt(($px-$bx)**2 + ($py-$by)**2);
    $projx = $ax + $t*$vx;
    $projy = $ay + $t*$vy;
    return sqrt(($px-$projx)**2 + ($py-$projy)**2);
}

/**
 * Distance from point to a polyline (LineString/MultiLineString) in meters.
 * Expects GeoJSON geometry with coordinates in [lng,lat].
 */
function distancePointToLineGeomMeters($geom, $pLng, $pLat): ?float {
    if (!is_array($geom)) return null;
    $type = $geom['type'] ?? '';
    $coords = $geom['coordinates'] ?? null;
    if (!is_array($coords)) return null;

    $lat0 = $pLat;
    [$px, $py] = ll_to_local_xy_m($pLng, $pLat, $lat0);
    $minD = null;

    $scanLine = function($line) use (&$minD, $px, $py, $lat0) {
        if (!is_array($line) || count($line) < 2) return;
        for ($i=0; $i<count($line)-1; $i++) {
            $a = $line[$i]; $b = $line[$i+1];
            if (!is_array($a) || !is_array($b) || count($a) < 2 || count($b) < 2) continue;
            [$ax, $ay] = ll_to_local_xy_m((float)$a[0], (float)$a[1], $lat0);
            [$bx, $by] = ll_to_local_xy_m((float)$b[0], (float)$b[1], $lat0);
            $d = dist_point_to_segment_m($px, $py, $ax, $ay, $bx, $by);
            if ($minD === null || $d < $minD) $minD = $d;
        }
    };

    if ($type === 'LineString') {
        $scanLine($coords);
    } elseif ($type === 'MultiLineString') {
        foreach ($coords as $line) $scanLine($line);
    } else {
        return null;
    }

    return $minD;
}

/**
 * Distance from point to polygon boundary (outer rings only), in meters.
 * Works for Polygon/MultiPolygon GeoJSON geometry.
 */
function distancePointToPolygonBoundaryMeters($geom, $pLng, $pLat): ?float {
    if (!is_array($geom)) return null;
    $type = $geom['type'] ?? '';
    $coords = $geom['coordinates'] ?? null;
    if (!is_array($coords)) return null;

    $lat0 = $pLat;
    [$px, $py] = ll_to_local_xy_m($pLng, $pLat, $lat0);

    $rings = [];
    if ($type === 'Polygon') {
        $ring0 = $coords[0] ?? null;
        if (is_array($ring0)) $rings[] = $ring0;
    } elseif ($type === 'MultiPolygon') {
        foreach ($coords as $poly) {
            $ring0 = $poly[0] ?? null;
            if (is_array($ring0)) $rings[] = $ring0;
        }
    } else {
        return null;
    }

    if (!$rings) return null;

    $minD = null;
    foreach ($rings as $ring) {
        if (!is_array($ring) || count($ring) < 2) continue;

        // close ring if needed
        $first = $ring[0];
        $last  = $ring[count($ring)-1];
        if (is_array($first) && is_array($last) && count($first) >= 2 && count($last) >= 2) {
            if ((float)$first[0] !== (float)$last[0] || (float)$first[1] !== (float)$last[1]) {
                $ring[] = $first;
            }
        }

        for ($i=0; $i<count($ring)-1; $i++) {
            $a = $ring[$i]; $b = $ring[$i+1];
            if (!is_array($a) || !is_array($b) || count($a) < 2 || count($b) < 2) continue;

            [$ax, $ay] = ll_to_local_xy_m((float)$a[0], (float)$a[1], $lat0);
            [$bx, $by] = ll_to_local_xy_m((float)$b[0], (float)$b[1], $lat0);
            $d = dist_point_to_segment_m($px, $py, $ax, $ay, $bx, $by);
            if ($minD === null || $d < $minD) $minD = $d;
        }
    }

    return $minD;
}

/**
 * Get lot boundary segments from GeoJSON Polygon/MultiPolygon.
 * Returns array of segments: [ [lng1,lat1], [lng2,lat2] ] (outer ring only, best ring for MultiPolygon).
 */
function getLotBoundarySegments($geom): array {
    if (!is_array($geom)) return [];
    $type = $geom['type'] ?? '';
    $coords = $geom['coordinates'] ?? null;
    if (!is_array($coords)) return [];

    $ring = null;

    if ($type === 'Polygon') {
        $ring = $coords[0] ?? null;
    } elseif ($type === 'MultiPolygon') {
        // choose largest outer ring by point count
        $best = null; $bestN = 0;
        foreach ($coords as $poly) {
            $r0 = $poly[0] ?? null;
            if (is_array($r0) && count($r0) > $bestN) { $bestN = count($r0); $best = $r0; }
        }
        $ring = $best;
    } else {
        return [];
    }

    if (!is_array($ring) || count($ring) < 2) return [];

    // close ring
    $first = $ring[0];
    $last  = $ring[count($ring)-1];
    if (is_array($first) && is_array($last) && count($first) >= 2 && count($last) >= 2) {
        if ((float)$first[0] !== (float)$last[0] || (float)$first[1] !== (float)$last[1]) {
            $ring[] = $first;
        }
    }

    $segs = [];
    for ($i=0; $i<count($ring)-1; $i++) {
        $a = $ring[$i]; $b = $ring[$i+1];
        if (!is_array($a) || !is_array($b) || count($a) < 2 || count($b) < 2) continue;
        $segs[] = [ [ (float)$a[0], (float)$a[1] ], [ (float)$b[0], (float)$b[1] ] ];
    }
    return $segs;
}

/**
 * Distance from point to a set of lot segments (meters).
 */
function distancePointToSegmentsMeters(array $segments, $pLng, $pLat): ?float {
    if (!$segments) return null;
    $lat0 = $pLat;
    [$px, $py] = ll_to_local_xy_m($pLng, $pLat, $lat0);
    $minD = null;
    foreach ($segments as $seg) {
        if (!is_array($seg) || count($seg) !== 2) continue;
        [$a, $b] = $seg;
        if (!is_array($a) || !is_array($b) || count($a) < 2 || count($b) < 2) continue;
        [$ax, $ay] = ll_to_local_xy_m((float)$a[0], (float)$a[1], $lat0);
        [$bx, $by] = ll_to_local_xy_m((float)$b[0], (float)$b[1], $lat0);
        $d = dist_point_to_segment_m($px, $py, $ax, $ay, $bx, $by);
        if ($minD === null || $d < $minD) $minD = $d;
    }
    return $minD;
}

/**
 * Determine frontage segments:
 * Any lot boundary segment whose midpoint is within <= $tolM of road geometry.
 *
 * Road geometry sources:
 * - road parcel polygons (rings) via road.php
 * - SLIP road line geometry (LineString/MultiLineString)
 */
function computeFrontageSegments(array $lotSegments, array $roadPolyGeoms, array $roadLineGeoms, float $tolM): array {
    if (!$lotSegments) return [];
    $front = [];

    foreach ($lotSegments as $seg) {
        $a = $seg[0]; $b = $seg[1];
        $midLng = ($a[0] + $b[0]) / 2.0;
        $midLat = ($a[1] + $b[1]) / 2.0;

        $best = null;

        // Try road polygons (boundary distance)
        foreach ($roadPolyGeoms as $pg) {
            $d = distancePointToPolygonBoundaryMeters($pg, $midLng, $midLat);
            if ($d === null) continue;
            if ($best === null || $d < $best) $best = $d;
            if ($best !== null && $best <= $tolM) break;
        }

        // If no polys or not close enough, try road lines
        if ($best === null || $best > $tolM) {
            foreach ($roadLineGeoms as $lg) {
                $d = distancePointToLineGeomMeters($lg, $midLng, $midLat);
                if ($d === null) continue;
                if ($best === null || $d < $best) $best = $d;
                if ($best !== null && $best <= $tolM) break;
            }
        }

        if ($best !== null && $best <= $tolM) {
            $front[] = $seg;
        }
    }

    return $front;
}

/**
 * Rough centroid of polygon/multipolygon (outer ring average).
 * Returns [lng, lat]
 */
function geojsonRoughCentroidLngLat(array $geom): ?array {
    $type = $geom['type'] ?? '';
    $coords = $geom['coordinates'] ?? null;
    if (!is_array($coords)) return null;

    $sumX = 0.0; $sumY = 0.0; $n = 0;

    $addRing = function($ring) use (&$sumX,&$sumY,&$n) {
        if (!is_array($ring)) return;
        foreach ($ring as $pt) {
            if (!is_array($pt) || count($pt) < 2) continue;
            $sumX += (float)$pt[0];
            $sumY += (float)$pt[1];
            $n++;
        }
    };

    if ($type === 'Polygon') {
        $ring0 = $coords[0] ?? null;
        if ($ring0) $addRing($ring0);
    } elseif ($type === 'MultiPolygon') {
        $best = null; $bestN = 0;
        foreach ($coords as $poly) {
            $ring0 = $poly[0] ?? null;
            if (is_array($ring0) && count($ring0) > $bestN) { $bestN = count($ring0); $best = $ring0; }
        }
        if ($best) $addRing($best);
    } else {
        return null;
    }

    if ($n <= 0) return null;
    return [$sumX / $n, $sumY / $n];
}

function querySLIP($url, $params) {
    $params = array_merge([
        'f' => 'geojson',
        'outSR' => '4326',
        'inSR' => '4326',
        'returnGeometry' => 'true',
        'outFields' => '*',
        'spatialRel' => 'esriSpatialRelIntersects',
        'geometryPrecision' => 7,
        'resultRecordCount' => 200
    ], $params);

    $ch = curl_init(rtrim($url, '/') . "/query?" . http_build_query($params));
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 12);
    curl_setopt($ch, CURLOPT_TIMEOUT, 25);
    curl_setopt($ch, CURLOPT_FOLLOWLOCATION, true);
    curl_setopt($ch, CURLOPT_REFERER, 'https://locate.wa.gov.au/');
    curl_setopt($ch, CURLOPT_USERAGENT, 'Mozilla/5.0');
    curl_setopt($ch, CURLOPT_HTTPHEADER, ['Accept: application/json,text/plain,*/*']);
    $res = curl_exec($ch);
    curl_close($ch);
    return json_decode($res ?: 'null', true);
}

function geojsonToEsriPolygon($geom) {
    if (!is_array($geom)) return null;
    $type = $geom['type'] ?? '';
    $coords = $geom['coordinates'] ?? null;
    if (!is_array($coords)) return null;

    $rings = [];

    $closeRing = function(array $ring): array {
        if (count($ring) < 3) return $ring;
        $first = $ring[0];
        $last  = $ring[count($ring)-1];
        if (!is_array($first) || !is_array($last) || count($first) < 2 || count($last) < 2) return $ring;
        if ((float)$first[0] !== (float)$last[0] || (float)$first[1] !== (float)$last[1]) {
            $ring[] = [(float)$first[0], (float)$first[1]];
        }
        return $ring;
    };

    if ($type === 'Polygon') {
        foreach ($coords as $ring) {
            if (!is_array($ring) || count($ring) < 3) continue;
            $ring = $closeRing($ring);
            $rings[] = array_map(fn($p) => [(float)$p[0], (float)$p[1]], $ring);
        }
    } elseif ($type === 'MultiPolygon') {
        foreach ($coords as $poly) {
            if (!is_array($poly)) continue;
            foreach ($poly as $ring) {
                if (!is_array($ring) || count($ring) < 3) continue;
                $ring = $closeRing($ring);
                $rings[] = array_map(fn($p) => [(float)$p[0], (float)$p[1]], $ring);
            }
        }
    } else {
        return null;
    }

    if (!$rings) return null;

    return [
        'rings' => $rings,
        'spatialReference' => ['wkid' => 4326]
    ];
}

function pickAddressFromFeature($f) {
    $p = $f['properties'] ?? ($f['attributes'] ?? []);
    if (!is_array($p)) $p = [];

    $roadNo1  = trim((string)($p['road_number_1'] ?? ''));
    $roadNo2  = trim((string)($p['road_number_2'] ?? ''));
    $roadName = trim((string)($p['road_name'] ?? ''));
    $roadType = trim((string)($p['road_type'] ?? ''));
    $roadSuf  = trim((string)($p['road_suffix'] ?? ''));
    $locality = trim((string)($p['locality'] ?? ''));

    $number = $roadNo1;
    if ($roadNo2 !== '' && $roadNo2 !== $roadNo1) $number .= '-' . $roadNo2;

    $street = trim($roadName . ' ' . $roadType . ($roadSuf !== '' ? ' ' . $roadSuf : ''));
    $line1  = trim($number . ' ' . $street);

    return [
        'number' => $number,
        'street' => $street,
        'locality' => $locality,
        'line1' => $line1
    ];
}

/**
 * Simple inside test for Point in Polygon using ray casting (outer ring only).
 * Returns true/false; for MultiPolygon tests best outer ring only.
 */
function pointInPolygonOuterRing($geom, $pLng, $pLat): bool {
    if (!is_array($geom)) return false;
    $type = $geom['type'] ?? '';
    $coords = $geom['coordinates'] ?? null;
    if (!is_array($coords)) return false;

    $ring = null;
    if ($type === 'Polygon') {
        $ring = $coords[0] ?? null;
    } elseif ($type === 'MultiPolygon') {
        $best = null; $bestN = 0;
        foreach ($coords as $poly) {
            $r0 = $poly[0] ?? null;
            if (is_array($r0) && count($r0) > $bestN) { $bestN = count($r0); $best = $r0; }
        }
        $ring = $best;
    } else {
        return false;
    }

    if (!is_array($ring) || count($ring) < 3) return false;

    $inside = false;
    $n = count($ring);
    for ($i=0, $j=$n-1; $i<$n; $j=$i++) {
        $xi = (float)$ring[$i][0]; $yi = (float)$ring[$i][1];
        $xj = (float)$ring[$j][0]; $yj = (float)$ring[$j][1];
        $intersect = (($yi > $pLat) !== ($yj > $pLat)) &&
            ($pLng < ($xj - $xi) * ($pLat - $yi) / (($yj - $yi) ?: 1e-12) + $xi);
        if ($intersect) $inside = !$inside;
    }
    return $inside;
}

/**
 * Fetch road parcel polygons from road.php (Option A).
 * Returns array of GeoJSON Polygon geometries (coordinates [lng,lat]).
 */
function fetchRoadParcelGeometriesFromRoadPhp($lat, $lng, $radiusM = 300): array {
    $url = "https://easyai.com.au/natasha/liveapi/road.php?lat=" . urlencode($lat) . "&lng=" . urlencode($lng) . "&radius_m=" . urlencode($radiusM) . "&format=custom";

    $ch = curl_init($url);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 6);
    curl_setopt($ch, CURLOPT_TIMEOUT, 12);
    curl_setopt($ch, CURLOPT_FOLLOWLOCATION, true);
    curl_setopt($ch, CURLOPT_USERAGENT, 'Mozilla/5.0');
    curl_setopt($ch, CURLOPT_HTTPHEADER, ['Accept: application/json,text/plain,*/*']);
    $res = curl_exec($ch);
    curl_close($ch);

    $j = json_decode($res ?: 'null', true);
    if (!is_array($j) || !($j['ok'] ?? false) || !is_array($j['roads'] ?? null)) return [];

    $out = [];
    foreach ($j['roads'] as $r) {
        if (!is_array($r)) continue;
        $rings_gps = $r['rings_gps'] ?? null;
        if (!is_array($rings_gps)) continue;

        foreach ($rings_gps as $ring) {
            if (!is_array($ring) || count($ring) < 3) continue;

            // road.php rings_gps are [ [lat,lng], ... ]  -> convert to [lng,lat]
            $coords = [];
            foreach ($ring as $pt) {
                if (!is_array($pt) || count($pt) < 2) continue;
                $latp = (float)$pt[0];
                $lngp = (float)$pt[1];
                $coords[] = [$lngp, $latp];
            }
            if (count($coords) < 3) continue;

            // close
            $first = $coords[0];
            $last  = $coords[count($coords)-1];
            if ($first[0] !== $last[0] || $first[1] !== $last[1]) $coords[] = $first;

            $out[] = ['type' => 'Polygon', 'coordinates' => [$coords]];
        }
    }
    return $out;
}

/**
 * Compute a lot score for an address point using frontage + neighbor comparisons.
 * Lower score is better.
 */
function scoreAddressForLot($lotGeom, array $frontageSegs, array $allSegs, array $centroidLngLat, $pLng, $pLat): array {
    $inside = pointInPolygonOuterRing($lotGeom, $pLng, $pLat);
    $dFront = null;

    if ($frontageSegs) {
        $dFront = distancePointToSegmentsMeters($frontageSegs, $pLng, $pLat);
    }

    // fallback if no frontage segments
    $dLot = distancePointToPolygonBoundaryMeters($lotGeom, $pLng, $pLat);
    $dSeg = distancePointToSegmentsMeters($allSegs, $pLng, $pLat);
    if ($dLot === null && $dSeg !== null) $dLot = $dSeg;
    if ($dFront === null) $dFront = $dLot;

    $dCent = getDistance((float)$centroidLngLat[1], (float)$centroidLngLat[0], (float)$pLat, (float)$pLng);

    // Strong bonus if inside (rare for WA address points, but if true, it's decisive)
    $insidePenalty = $inside ? -25.0 : 0.0;

    // Score weights (tuned for WA): frontage dominates; boundary and centroid are tie-breakers
    $score = ($dFront ?? 1e9) + 0.25*($dLot ?? 1e9) + 0.05*$dCent + $insidePenalty;

    return [
        'score' => (float)$score,
        'inside' => (bool)$inside,
        'dFront' => $dFront === null ? null : (float)$dFront,
        'dLot'   => $dLot   === null ? null : (float)$dLot,
        'dCent'  => (float)$dCent,
    ];
}

// -------------------- 1) PRIMARY LOT --------------------
$LOT_LAYER = "https://public-services.slip.wa.gov.au/public/rest/services/SLIP_Public_Services/Property_and_Planning/MapServer/2";

/**
 * Resolve the primary lot for a clicked point.
 *
 * Why: for some clicks near parcel boundaries/driveways, strict point-intersects
 * can return no lot even though nearby polygons exist. We retry with a small
 * distance window and choose the most plausible lot.
 */
function resolvePrimaryLotForPoint(string $lotLayer, float $lng, float $lat): ?array {
    $attempts = [
        ['distance' => 0,  'resultRecordCount' => 1],
        ['distance' => 8,  'resultRecordCount' => 40],
        ['distance' => 25, 'resultRecordCount' => 120],
    ];

    foreach ($attempts as $a) {
        $params = [
            'geometry' => "{$lng},{$lat}",
            'geometryType' => 'esriGeometryPoint',
            'units' => 'esriSRUnit_Meter',
            'resultRecordCount' => $a['resultRecordCount'],
        ];
        if ((int)$a['distance'] > 0) $params['distance'] = $a['distance'];

        $res = querySLIP($lotLayer, $params);
        $features = $res['features'] ?? [];
        if (!is_array($features) || !$features) continue;

        // 1) Best case: clicked point is inside one of the candidates.
        foreach ($features as $f) {
            $g = $f['geometry'] ?? null;
            if (is_array($g) && pointInPolygonOuterRing($g, $lng, $lat)) {
                return $f;
            }
        }

        // 2) Fallback: choose closest lot boundary to clicked point.
        $best = null;
        $bestD = null;
        foreach ($features as $f) {
            $g = $f['geometry'] ?? null;
            if (!is_array($g)) continue;
            $d = distancePointToPolygonBoundaryMeters($g, $lng, $lat);
            if ($d === null) continue;
            if ($bestD === null || $d < $bestD) {
                $bestD = $d;
                $best = $f;
            }
        }
        if ($best) return $best;

        // 3) Last-resort: first feature returned by service.
        return $features[0] ?? null;
    }

    return null;
}

$lotFeature = resolvePrimaryLotForPoint($LOT_LAYER, $lng, $lat);
sendEvent('lot', $lotFeature ?? ['error' => 'No lot found']);

// If no lot geometry, continue to stream other layers but address will fail gracefully
$lotGeom = null;
if (is_array($lotFeature) && isset($lotFeature['geometry']) && is_array($lotFeature['geometry'])) {
    $lotGeom = $lotFeature['geometry'];
}

// -------------------- 2) ROADS (SLIP lines) --------------------
$ROADS_LAYER = "https://public-services.slip.wa.gov.au/public/rest/services/SLIP_Public_Services/Transport/MapServer/19";
$roadRes = querySLIP($ROADS_LAYER, [
    'geometry' => "$lng,$lat",
    'geometryType' => 'esriGeometryPoint',
    'distance' => 600,
    'units' => 'esriSRUnit_Meter'
]);

/**
 * Prune ONLY line geometries to radius around a center point.
 * Returns null if nothing remains.
 */
function pruneLinesByRadius($geometry, $centerLat, $centerLng, $maxDist) {
    if (!is_array($geometry)) return $geometry;
    $type = $geometry['type'] ?? '';
    $coords = $geometry['coordinates'] ?? null;
    if (!is_array($coords)) return $geometry;

    $processLine = function($line) use ($centerLat, $centerLng, $maxDist) {
        $newSegments = [];
        $current = [];
        foreach ($line as $pt) {
            if (!is_array($pt) || count($pt) < 2) continue;
            $ok = (getDistance($centerLat, $centerLng, (float)$pt[1], (float)$pt[0]) <= $maxDist);
            if ($ok) {
                $current[] = [(float)$pt[0], (float)$pt[1]];
            } else {
                if (count($current) >= 2) $newSegments[] = $current;
                $current = [];
            }
        }
        if (count($current) >= 2) $newSegments[] = $current;
        return $newSegments;
    };

    if ($type === 'LineString') {
        $res = $processLine($coords);
        if (!$res) return null;
        return ['type' => 'MultiLineString', 'coordinates' => $res];
    }

    if ($type === 'MultiLineString') {
        $all = [];
        foreach ($coords as $line) {
            if (!is_array($line)) continue;
            $segs = $processLine($line);
            if ($segs) $all = array_merge($all, $segs);
        }
        if (!$all) return null;
        return ['type' => 'MultiLineString', 'coordinates' => $all];
    }

    return $geometry;
}

$pRoads = [];
$roadLineGeoms = [];
foreach (($roadRes['features'] ?? []) as $f) {
    if (!is_array($f)) continue;
    if (isset($f['geometry']) && is_array($f['geometry'])) {
        $f['geometry'] = pruneLinesByRadius($f['geometry'], $lat, $lng, 500);
        if (!empty($f['geometry'])) $roadLineGeoms[] = $f['geometry'];
    }
    if (!empty($f['geometry'])) $pRoads[] = $f;
}
sendEvent('roads', ['count' => count($pRoads), 'features' => $pRoads]);

// -------------------- 3) NEIGHBORS (polygons) --------------------
$nRes = querySLIP($LOT_LAYER, [
    'geometry' => "$lng,$lat",
    'geometryType' => 'esriGeometryPoint',
    'distance' => 600,
    'units' => 'esriSRUnit_Meter',
    'resultRecordCount' => 3000
]);

$nKeep = [];
$neighborLots = []; // store just geometries for address scoring
foreach (($nRes['features'] ?? []) as $f) {
    if (!is_array($f)) continue;
    if (!empty($f['geometry'])) {
        $nKeep[] = $f;
        $neighborLots[] = $f['geometry'];
    }
}
sendEvent('neighbors', ['count' => count($nKeep), 'features' => $nKeep]);

// -------------------- 1b) LOT ADDRESS (STRICT THEN FRONTAGE+NEIGHBOR RANKING) --------------------
$ADDR_LAYER = "https://services.slip.wa.gov.au/public/rest/services/SLIP_Public_Services/Places_and_Addresses/MapServer/4";

$sentAddr = false;

if (is_array($lotGeom)) {
    $lotCent = geojsonRoughCentroidLngLat($lotGeom);
    if (!$lotCent) $lotCent = [$lng, $lat];

    // Precompute lot segments
    $lotSegments = getLotBoundarySegments($lotGeom);

    // Option A: road parcel polygons from road.php
    $roadPolyGeoms = fetchRoadParcelGeometriesFromRoadPhp($lat, $lng, 300);

    // Compute frontage at strict tolerance first
    $frontTolStrict = 2.0;
    $frontageSegs = computeFrontageSegments($lotSegments, $roadPolyGeoms, $roadLineGeoms, $frontTolStrict);

    // Battle-axe/awkward fallback: if no frontage at 2m, compute a wider frontage set (used only for scoring)
    $frontTolWide = 8.0;
    $frontageSegsWide = (!$frontageSegs) ? computeFrontageSegments($lotSegments, $roadPolyGeoms, $roadLineGeoms, $frontTolWide) : [];

    // STRICT polygon query (often empty in WA, but keep it)
    $esriPoly = geojsonToEsriPolygon($lotGeom);
    if ($esriPoly) {
        $addrRes = querySLIP($ADDR_LAYER, [
            'geometry' => json_encode($esriPoly, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'geometryType' => 'esriGeometryPolygon',
            'resultRecordCount' => 25
        ]);

        $af = $addrRes['features'][0] ?? null;
        if (is_array($af)) {
            $a = pickAddressFromFeature($af);
            if (($a['line1'] ?? '') !== '') {
                // Still emit as before, but add mode (non-breaking)
                sendEvent('lot_address', array_merge($a, ['mode' => 'polygon_strict']));
                $sentAddr = true;
            }
        }
    }

    // SMART fallback: candidate address points + frontage scoring + neighbor comparison
    if (!$sentAddr) {
        $fallbackDistanceM = 450;      // bigger catchment to survive battle-axe / rural
        $fallbackMax = 120;            // more candidates so ranking works well

        $addrRes2 = querySLIP($ADDR_LAYER, [
            'geometry' => $lotCent[0] . ',' . $lotCent[1],
            'geometryType' => 'esriGeometryPoint',
            'distance' => $fallbackDistanceM,
            'units' => 'esriSRUnit_Meter',
            'resultRecordCount' => $fallbackMax
        ]);

        $candidates = $addrRes2['features'] ?? [];
        if (!is_array($candidates)) $candidates = [];

        // Precompute neighbor lot scoring structures (segments/frontage)
        // NOTE: This keeps existing behavior and is fast enough for typical suburban loads.
        $neighborScoreSets = [];
        $maxNeighborsToScore = 120; // cap to avoid worst-case overload
        $countScored = 0;

        foreach ($neighborLots as $ng) {
            if ($countScored >= $maxNeighborsToScore) break;
            if (!is_array($ng)) continue;
            $ngCent = geojsonRoughCentroidLngLat($ng);
            if (!$ngCent) continue;
            $ngSegs = getLotBoundarySegments($ng);
            if (!$ngSegs) continue;

            $ngFront = computeFrontageSegments($ngSegs, $roadPolyGeoms, $roadLineGeoms, $frontTolStrict);
            $ngFrontWide = (!$ngFront) ? computeFrontageSegments($ngSegs, $roadPolyGeoms, $roadLineGeoms, $frontTolWide) : [];

            $neighborScoreSets[] = [
                'geom' => $ng,
                'cent' => $ngCent,
                'segs' => $ngSegs,
                'front' => $ngFront,
                'frontWide' => $ngFrontWide
            ];
            $countScored++;
        }

        $bestPick = null;
        $bestPickMeta = null;

        // Margin: require main lot to beat best neighbor by at least this score delta.
        // Since score is in meters-ish, 8–20 is a good range.
        $margin = 12.0;

        foreach ($candidates as $f) {
            if (!is_array($f)) continue;
            $g = $f['geometry'] ?? null;
            if (!is_array($g)) continue;
            $coords = $g['coordinates'] ?? null;
            if (!is_array($coords) || count($coords) < 2) continue;

            $pLng = (float)$coords[0];
            $pLat = (float)$coords[1];

            // Main lot score (prefer strict frontage, else wide frontage, else boundary)
            $useFront = $frontageSegs ?: ($frontageSegsWide ?: []);
            $mainScore = scoreAddressForLot($lotGeom, $useFront, $lotSegments, $lotCent, $pLng, $pLat);

            // Quick sanity: if we have any frontage at all, candidate should not be crazy far from it
            if (!empty($useFront) && isset($mainScore['dFront']) && $mainScore['dFront'] !== null && $mainScore['dFront'] > 85) {
                continue; // too far from frontage
            }

            // Compare against neighbors: if any neighbor matches significantly better, reject
            $bestNeighbor = null;
            foreach ($neighborScoreSets as $ns) {
                $ngUseFront = $ns['front'] ?: ($ns['frontWide'] ?: []);
                $s = scoreAddressForLot($ns['geom'], $ngUseFront, $ns['segs'], $ns['cent'], $pLng, $pLat);

                if ($bestNeighbor === null || $s['score'] < $bestNeighbor['score']) {
                    $bestNeighbor = $s;
                    $bestNeighbor['_dbg'] = [
                        'dFront' => $s['dFront'],
                        'dLot' => $s['dLot'],
                        'dCent' => $s['dCent']
                    ];
                }
            }

            if ($bestNeighbor !== null) {
                // If neighbor is clearly better, reject this candidate for main lot
                if (($bestNeighbor['score'] + $margin) < $mainScore['score']) {
                    continue;
                }
            }

            // Keep best scoring candidate for main lot
            if ($bestPick === null || $mainScore['score'] < $bestPickMeta['main']['score']) {
                $bestPick = $f;
                $bestPickMeta = [
                    'main' => $mainScore,
                    'bestNeighbor' => $bestNeighbor,
                    'frontageTolUsed' => $frontageSegs ? $frontTolStrict : ($frontageSegsWide ? $frontTolWide : null),
                    'frontageSegCount' => $frontageSegs ? count($frontageSegs) : ($frontageSegsWide ? count($frontageSegsWide) : 0)
                ];
            }
        }

        if ($bestPick !== null) {
            $a2 = pickAddressFromFeature($bestPick);
            if (($a2['line1'] ?? '') !== '') {
                // Emit compatible payload + extra debug fields
                sendEvent('lot_address', array_merge($a2, [
                    'mode' => 'frontage_ranked_neighbors',
                    'candidates' => count($candidates),
                    'frontage_tol_m' => $bestPickMeta['frontageTolUsed'],
                    'frontage_segments' => $bestPickMeta['frontageSegCount'],
                    'main_score' => $bestPickMeta['main']['score'],
                    'main_dFront_m' => $bestPickMeta['main']['dFront'],
                    'main_dLot_m' => $bestPickMeta['main']['dLot'],
                    'main_dCent_m' => $bestPickMeta['main']['dCent'],
                    'neighbor_best_score' => $bestPickMeta['bestNeighbor']['score'] ?? null
                ]));
                $sentAddr = true;
            }
        }
    }
}

if (!$sentAddr) {
    sendEvent('lot_address', ['error' => 'No address found (strict + frontage/neighbors)', 'mode' => 'none']);
}

// -------------------- 4) CONTOURS 10m --------------------
$CONTOUR_LAYER = "https://public-services.slip.wa.gov.au/public/rest/services/SLIP_Public_Services/Terrain/MapServer/1";
$cRes = querySLIP($CONTOUR_LAYER, [
    'geometry' => "$lng,$lat",
    'geometryType' => 'esriGeometryPoint',
    'distance' => 600,
    'units' => 'esriSRUnit_Meter'
]);

$cPru = [];
foreach (($cRes['features'] ?? []) as $f) {
    if (!is_array($f)) continue;
    if (isset($f['geometry']) && is_array($f['geometry'])) {
        $f['geometry'] = pruneLinesByRadius($f['geometry'], $lat, $lng, 500);
    }
    if (!empty($f['geometry'])) $cPru[] = $f;
}
sendEvent('contours_10m', ['count' => count($cPru), 'features' => $cPru]);

sendEvent('done', ['status' => 'complete']);
exit;
