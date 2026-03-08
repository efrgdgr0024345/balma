<?php
/**
 * load_project.php - Simple and robust project loader
 */

header('Content-Type: application/json');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET');
header('Access-Control-Allow-Headers: Content-Type');

// Get project name
if (!isset($_GET['name']) || empty($_GET['name'])) {
    http_response_code(400);
    die(json_encode(['ok' => false, 'error' => 'Project name required']));
}

$projectName = $_GET['name'];

// Validate format
if (!preg_match('/^[a-zA-Z0-9_-]+$/', $projectName)) {
    http_response_code(400);
    die(json_encode(['ok' => false, 'error' => 'Invalid project name']));
}

// Check project exists
$projectsDir = __DIR__ . '/projects';
$projectDir = $projectsDir . '/' . $projectName;

if (!is_dir($projectDir)) {
    http_response_code(404);
    die(json_encode(['ok' => false, 'error' => 'Project not found: ' . $projectName]));
}

// Check manifest exists
$manifestPath = $projectDir . '/project_manifest.json';
if (!file_exists($manifestPath)) {
    http_response_code(404);
    die(json_encode(['ok' => false, 'error' => 'Manifest not found']));
}

// Read manifest
$content = @file_get_contents($manifestPath);
if ($content === false) {
    http_response_code(500);
    die(json_encode(['ok' => false, 'error' => 'Cannot read manifest']));
}

// Parse JSON
$manifest = @json_decode($content, true);
if ($manifest === null) {
    http_response_code(500);
    die(json_encode(['ok' => false, 'error' => 'Invalid JSON: ' . json_last_error_msg()]));
}

// Success
echo json_encode([
    'ok' => true,
    'manifest' => $manifest,
    'projectName' => $projectName
]);
?>
