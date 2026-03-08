<?php
declare(strict_types=1);
header('Content-Type: application/json');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(204);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['ok' => false, 'error' => 'Method not allowed']);
    exit;
}

$input = file_get_contents('php://input');
$data = json_decode($input, true);

if (!$data || !isset($data['manifest'])) {
    http_response_code(400);
    echo json_encode(['ok' => false, 'error' => 'No manifest data provided']);
    exit;
}

$manifest = $data['manifest'];
$projectFolderName = $data['projectFolderName'] ?? null;  // Get the actual folder name
$address = $manifest['address'] ?? 'Unknown Address';

// Use the ACTUAL project folder name (with timestamp) that was created by save_project.php
if (!$projectFolderName) {
    // Fallback: try to use projectName from manifest
    $projectFolderName = $manifest['projectName'] ?? 'BAL_Report_' . date('YmdHis');
}

// Use the project folder that already exists
$projectsDir = __DIR__ . '/projects';
$projectFolder = $projectsDir . '/' . $projectFolderName;

// Check if project folder exists
if (!is_dir($projectFolder)) {
    http_response_code(400);
    echo json_encode([
        'ok' => false, 
        'error' => 'Project folder not found: ' . $projectFolderName,
        'hint' => 'This should not happen - the project was just saved!'
    ]);
    exit;
}

// Save BAL report in the SAME folder as the working map_report.html
$filename = 'bal_report.html';
$filepath = $projectFolder . '/' . $filename;

// Generate the BAL report HTML
$html = generateBalReport($manifest, $address);

// Save the file
if (file_put_contents($filepath, $html) === false) {
    http_response_code(500);
    echo json_encode([
        'ok' => false, 
        'error' => 'Failed to save report'
    ]);
    exit;
}

// Return URL to the BAL report in the project folder (same place as map_report.html)
$url = 'projects/' . $projectFolderName . '/' . $filename;
$fullUrl = 'https://easyai.com.au/natasha/liveapi/projects/' . $projectFolderName . '/' . $filename;

echo json_encode([
    'ok' => true,
    'url' => $url,
    'fullUrl' => $fullUrl,
    'filename' => $filename,
    'projectName' => $projectFolderName,
    'message' => 'BAL report saved in project folder'
]);

function generateBalReport($manifest, $address) {
    // Use the working template
    $templatePath = __DIR__ . '/bal_template_with_map.php';
    
    if (!file_exists($templatePath)) {
        throw new Exception('BAL template file not found');
    }
    
    // Load and return the template
    // The template loads project_manifest.json from same folder, so no need to embed data
    ob_start();
    include $templatePath;
    return ob_get_clean();
}
