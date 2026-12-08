<?php
/**
 * save_project.php - Save with 8-digit random ID + versioning
 * Format: 12345678_v1, 12345678_v2, etc.
 */

header('Content-Type: application/json');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: POST');
header('Access-Control-Allow-Headers: Content-Type');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['ok' => false, 'error' => 'Method not allowed']);
    exit;
}

$input = file_get_contents('php://input');
$data = json_decode($input, true);

// DEBUG: Log what we received
error_log("=== SAVE PROJECT DEBUG ===");
error_log("Input length: " . strlen($input) . " bytes");
error_log("Input preview: " . substr($input, 0, 200));
error_log("Decoded data keys: " . (is_array($data) ? implode(', ', array_keys($data)) : 'NOT AN ARRAY'));
error_log("Has manifest: " . (isset($data['manifest']) ? 'YES' : 'NO'));

if (!$data || !isset($data['manifest'])) {
    http_response_code(400);
    echo json_encode([
        'ok' => false, 
        'error' => 'Invalid request - manifest required',
        'debug' => [
            'receivedKeys' => is_array($data) ? array_keys($data) : null,
            'inputLength' => strlen($input)
        ]
    ]);
    exit;
}

$manifest = $data['manifest'];

// Create projects directory if it doesn't exist
$projectsDir = __DIR__ . '/projects';
if (!is_dir($projectsDir)) {
    mkdir($projectsDir, 0755, true);
}

// Get coordinates for duplicate detection
$lat = isset($manifest['coordinates']['lat']) ? round($manifest['coordinates']['lat'], 5) : null;
$lng = isset($manifest['coordinates']['lng']) ? round($manifest['coordinates']['lng'], 5) : null;

// Check if this is a new project or an update to existing
$existingProjectId = null;
$nextVersion = 1;

if ($lat !== null && $lng !== null) {
    // Look for existing projects with same coordinates
    $dirs = scandir($projectsDir);
    foreach ($dirs as $dir) {
        if ($dir === '.' || $dir === '..') continue;
        
        $projectPath = $projectsDir . '/' . $dir;
        if (!is_dir($projectPath)) continue;
        
        $infoPath = $projectPath . '/project_info.json';
        if (file_exists($infoPath)) {
            $info = json_decode(file_get_contents($infoPath), true);
            if ($info && isset($info['coordinates'])) {
                $savedLat = round($info['coordinates']['lat'], 5);
                $savedLng = round($info['coordinates']['lng'], 5);
                
                // Same location (within 0.00001 degrees ~1 meter)
                if ($savedLat === $lat && $savedLng === $lng) {
                    // Extract project ID (first 8 digits)
                    if (preg_match('/^(\d{8})_v(\d+)$/', $dir, $matches)) {
                        $existingProjectId = $matches[1];
                        $currentVersion = (int)$matches[2];
                        if ($currentVersion >= $nextVersion) {
                            $nextVersion = $currentVersion + 1;
                        }
                    }
                }
            }
        }
    }
}

// Generate project folder name
if ($existingProjectId) {
    // Increment version for existing project
    $projectId = $existingProjectId;
} else {
    // Generate new 8-digit random ID
    $projectId = str_pad(mt_rand(10000000, 99999999), 8, '0', STR_PAD_LEFT);
    
    // Make sure it's unique
    $guard = 0;
    while ($guard < 20 && glob($projectsDir . '/' . $projectId . '_v*')) {
        $projectId = str_pad(mt_rand(10000000, 99999999), 8, '0', STR_PAD_LEFT);
        $guard++;
    }
}

$folderName = $projectId . '_v' . $nextVersion;
$projectDir = $projectsDir . '/' . $folderName;

// Create project directory
if (!is_dir($projectDir)) {
    mkdir($projectDir, 0755, true);
}

// Save manifest
$manifestPath = $projectDir . '/project_manifest.json';
file_put_contents($manifestPath, json_encode($manifest, JSON_PRETTY_PRINT));

// Get address for display
$address = isset($manifest['address']) && !empty($manifest['address']) ? $manifest['address'] : null;

// If no address, try to get it from the manifest
if (!$address || $address === 'Address: (waiting for lot…)' || strpos($address, 'Address:') !== false) {
    // Fall back to coordinates
    if ($lat !== null && $lng !== null) {
        $address = sprintf("%.5f, %.5f", $lat, $lng);
    } else {
        $address = 'Project ' . $projectId;
    }
}

// Save project info for quick listing
$projectInfo = array(
    'id' => $projectId,
    'name' => $folderName,
    'displayName' => $address,
    'version' => $nextVersion,
    'savedAt' => date('c'),
    'coordinates' => isset($manifest['coordinates']) ? $manifest['coordinates'] : null,
    'vegetationPlots' => isset($manifest['vegetation']['totalPlots']) ? $manifest['vegetation']['totalPlots'] : 0,
    'lotArea' => isset($manifest['lot']['area']) ? $manifest['lot']['area'] : 0
);

file_put_contents($projectDir . '/project_info.json', json_encode($projectInfo, JSON_PRETTY_PRINT));

// Success response
echo json_encode(array(
    'ok' => true,
    'message' => 'Project saved successfully',
    'projectName' => $folderName,
    'projectId' => $projectId,
    'version' => $nextVersion,
    'displayName' => $address,
    'isUpdate' => ($existingProjectId !== null),
    'projectPath' => './projects/' . $folderName
));
?>
