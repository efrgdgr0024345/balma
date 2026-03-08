<?php
/**
 * save_report.php
 * Server-side report generation - saves all audit data to projects folder
 */

// Enable error reporting for debugging
error_reporting(E_ALL);
ini_set('display_errors', 0); // Don't display errors to client
ini_set('log_errors', 1);
ini_set('error_log', __DIR__ . '/php_errors.log');

header('Content-Type: application/json');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: POST');
header('Access-Control-Allow-Headers: Content-Type');

// Handle preflight
if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(200);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['ok' => false, 'error' => 'Method not allowed']);
    exit;
}

// Get JSON payload
$input = file_get_contents('php://input');
$data = json_decode($input, true);

if (!$data) {
    http_response_code(400);
    echo json_encode(['ok' => false, 'error' => 'Invalid JSON']);
    exit;
}

// Validate required fields
if (!isset($data['projectName']) || !isset($data['manifest'])) {
    http_response_code(400);
    echo json_encode(['ok' => false, 'error' => 'Missing required fields']);
    exit;
}

try {
    // Create safe project name
    $projectName = preg_replace('/[^a-zA-Z0-9_-]/', '_', $data['projectName']);
    $projectName = substr($projectName, 0, 50);
    $timestamp = date('Y-m-d_H-i-s');
    $folderName = $projectName . '_' . $timestamp;
    
    // Create project directory structure
    $baseDir = __DIR__ . '/projects';
    $projectDir = $baseDir . '/' . $folderName;
    $photosDir = $projectDir . '/photos';
    
    if (!file_exists($baseDir)) {
        mkdir($baseDir, 0755, true);
    }
    
    if (!file_exists($projectDir)) {
        mkdir($projectDir, 0755, true);
    }
    
    if (!file_exists($photosDir)) {
        mkdir($photosDir, 0755, true);
    }
    
    // 1. Save project manifest JSON
    $manifestPath = $projectDir . '/project_manifest.json';
    $manifestJson = json_encode($data['manifest'], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
    file_put_contents($manifestPath, $manifestJson);
    
    // 2. Save photo metadata JSON
    if (isset($data['photoMetadata'])) {
        $photoPath = $projectDir . '/photo_metadata.json';
        $photoJson = json_encode($data['photoMetadata'], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
        file_put_contents($photoPath, $photoJson);
    }
    
    // 3. Save README
    if (isset($data['readme'])) {
        $readmePath = $projectDir . '/README.md';
        file_put_contents($readmePath, $data['readme']);
    }
    
    // 4. Save map screenshot (base64 encoded PNG)
    if (isset($data['mapScreenshot']) && !empty($data['mapScreenshot'])) {
        $screenshotPath = $projectDir . '/map_screenshot.png';
        
        // Remove data URL prefix if present
        $imageData = $data['mapScreenshot'];
        if (strpos($imageData, 'data:image/png;base64,') === 0) {
            $imageData = substr($imageData, strlen('data:image/png;base64,'));
        }
        
        $imageData = base64_decode($imageData);
        if ($imageData !== false) {
            file_put_contents($screenshotPath, $imageData);
        }
    }
    
    // 5. Create a project index file for easy access
    $indexPath = $projectDir . '/index.html';
    $indexHtml = generateProjectIndex($data['manifest'], $folderName);
    file_put_contents($indexPath, $indexHtml);
    
    // 6. Generate the interactive map report
    try {
        require_once __DIR__ . '/generate_map_report.php';
        $mapReportPath = $projectDir . '/map_report.html';
        $mapReportHtml = generateMapReport($data['manifest'], $folderName);
        file_put_contents($mapReportPath, $mapReportHtml);
    } catch (Exception $e) {
        error_log("Map report generation failed: " . $e->getMessage());
        // Continue without map report - don't fail the entire save
    }
    
    // Success response
    $responseFiles = [
        'manifest' => 'project_manifest.json',
        'photos' => 'photo_metadata.json',
        'readme' => 'README.md',
        'screenshot' => 'map_screenshot.png',
        'index' => 'index.html'
    ];
    
    // Add map report to response if it was created
    if (file_exists($projectDir . '/map_report.html')) {
        $responseFiles['mapReport'] = 'map_report.html';
    }
    
    echo json_encode([
        'ok' => true,
        'message' => 'Report saved successfully',
        'projectDir' => $folderName,
        'files' => $responseFiles,
        'path' => './projects/' . $folderName,
        'mapReportUrl' => file_exists($projectDir . '/map_report.html') 
            ? './projects/' . $folderName . '/map_report.html'
            : null
    ]);
    
} catch (Exception $e) {
    http_response_code(500);
    echo json_encode([
        'ok' => false,
        'error' => 'Server error: ' . $e->getMessage()
    ]);
}

/**
 * Generate a simple HTML index page for the project
 */
function generateProjectIndex($manifest, $folderName) {
    $address = htmlspecialchars($manifest['address'] ?? 'Unknown Address');
    $coords = $manifest['coordinates'] ?? ['lat' => 0, 'lng' => 0];
    $generatedAt = date('F j, Y g:i A', strtotime($manifest['generatedAt'] ?? 'now'));
    
    $vegPlots = $manifest['vegetation']['totalPlots'] ?? 0;
    $photos = $manifest['photos']['displayedPhotos'] ?? 0;
    
    $html = <<<HTML
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>BAL Audit Report - {$address}</title>
    <style>
        body {
            font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, Arial, sans-serif;
            max-width: 1200px;
            margin: 0 auto;
            padding: 20px;
            background: #f5f5f5;
            color: #333;
        }
        .header {
            background: #1d4ed8;
            color: white;
            padding: 30px;
            border-radius: 8px;
            margin-bottom: 20px;
        }
        .header h1 {
            margin: 0 0 10px 0;
        }
        .card {
            background: white;
            border-radius: 8px;
            padding: 20px;
            margin-bottom: 20px;
            box-shadow: 0 2px 4px rgba(0,0,0,0.1);
        }
        .stats {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(200px, 1fr));
            gap: 15px;
            margin: 20px 0;
        }
        .stat {
            background: #f0f9ff;
            padding: 15px;
            border-radius: 6px;
            border-left: 4px solid #1d4ed8;
        }
        .stat-label {
            font-size: 12px;
            color: #666;
            text-transform: uppercase;
            margin-bottom: 5px;
        }
        .stat-value {
            font-size: 24px;
            font-weight: bold;
            color: #1d4ed8;
        }
        .files {
            list-style: none;
            padding: 0;
        }
        .files li {
            padding: 10px;
            background: #f9fafb;
            margin-bottom: 8px;
            border-radius: 4px;
            display: flex;
            justify-content: space-between;
            align-items: center;
        }
        .files a {
            color: #1d4ed8;
            text-decoration: none;
            font-weight: 500;
        }
        .files a:hover {
            text-decoration: underline;
        }
        img {
            max-width: 100%;
            border-radius: 4px;
            margin-top: 10px;
        }
    </style>
</head>
<body>
    <div class="header">
        <h1>🏡 BAL Audit Report</h1>
        <p style="margin: 0; opacity: 0.9;">{$address}</p>
        <p style="margin: 5px 0 0 0; font-size: 14px; opacity: 0.8;">Generated: {$generatedAt}</p>
    </div>

    <div class="card">
        <h2>📊 Project Statistics</h2>
        <div class="stats">
            <div class="stat">
                <div class="stat-label">Vegetation Plots</div>
                <div class="stat-value">{$vegPlots}</div>
            </div>
            <div class="stat">
                <div class="stat-label">Photos Captured</div>
                <div class="stat-value">{$photos}</div>
            </div>
            <div class="stat">
                <div class="stat-label">Coordinates</div>
                <div class="stat-value" style="font-size: 16px;">{$coords['lat']}, {$coords['lng']}</div>
            </div>
        </div>
    </div>

    <div class="card">
        <h2>🗺️ Interactive Map Report</h2>
        <p style="margin: 10px 0;">View the full assessment with an interactive map showing all vegetation plots, photos, and site details.</p>
        <a href="map_report.html" target="_blank" style="display: inline-block; background: #1d4ed8; color: white; padding: 12px 24px; border-radius: 8px; text-decoration: none; font-weight: 600; margin-top: 10px;">
            Open Live Map Report →
        </a>
    </div>

    <div class="card">
        <h2>📁 Project Files</h2>
        <ul class="files">
            <li>
                <span>🗺️ <a href="map_report.html" target="_blank">map_report.html</a></span>
                <span style="color: #666; font-size: 14px;">Interactive map assessment</span>
            </li>
            <li>
                <span>📄 <a href="project_manifest.json" download>project_manifest.json</a></span>
                <span style="color: #666; font-size: 14px;">Complete project data</span>
            </li>
            <li>
                <span>📷 <a href="photo_metadata.json" download>photo_metadata.json</a></span>
                <span style="color: #666; font-size: 14px;">Photo metadata</span>
            </li>
            <li>
                <span>📝 <a href="README.md" download>README.md</a></span>
                <span style="color: #666; font-size: 14px;">Project documentation</span>
            </li>
            <li>
                <span>🗺️ <a href="map_screenshot.png" download>map_screenshot.png</a></span>
                <span style="color: #666; font-size: 14px;">Map view</span>
            </li>
        </ul>
    </div>

    <div class="card">
        <h2>🗺️ Map Screenshot</h2>
        <img src="map_screenshot.png" alt="Map Screenshot">
    </div>

    <div style="text-align: center; padding: 20px; color: #666; font-size: 14px;">
        Generated by GIS Pro - Precision Risk Audit v19.10
    </div>
</body>
</html>
HTML;
    
    return $html;
}
?>
