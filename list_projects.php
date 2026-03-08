<?php
/**
 * list_projects.php - List all saved projects (new format)
 */

header('Content-Type: application/json');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET');

$projectsDir = __DIR__ . '/projects';

if (!is_dir($projectsDir)) {
    echo json_encode(array('ok' => true, 'projects' => array()));
    exit;
}

$projects = array();
$dirs = scandir($projectsDir);

foreach ($dirs as $dir) {
    if ($dir === '.' || $dir === '..') continue;
    
    $projectPath = $projectsDir . '/' . $dir;
    if (!is_dir($projectPath)) continue;
    
    $infoPath = $projectPath . '/project_info.json';
    if (file_exists($infoPath)) {
        $info = json_decode(file_get_contents($infoPath), true);
        if ($info) {
            $projects[] = $info;
        }
    } else {
        // Legacy project without project_info.json
        $manifestPath = $projectPath . '/project_manifest.json';
        if (file_exists($manifestPath)) {
            $manifest = json_decode(file_get_contents($manifestPath), true);
            if ($manifest) {
                // Create info from manifest
                $info = array(
                    'id' => $dir,
                    'name' => $dir,
                    'displayName' => isset($manifest['address']) ? $manifest['address'] : $dir,
                    'version' => 1,
                    'savedAt' => date('c', filemtime($manifestPath)),
                    'coordinates' => isset($manifest['coordinates']) ? $manifest['coordinates'] : null,
                    'vegetationPlots' => isset($manifest['vegetation']['totalPlots']) ? $manifest['vegetation']['totalPlots'] : 0,
                    'lotArea' => isset($manifest['lot']['area']) ? $manifest['lot']['area'] : 0
                );
                $projects[] = $info;
            }
        }
    }
}

// Sort by saved date (newest first)
usort($projects, function($a, $b) {
    return strcmp($b['savedAt'], $a['savedAt']);
});

echo json_encode(array(
    'ok' => true,
    'projects' => $projects
));
?>
