<?php
/**
 * debug_projects.php - Debug endpoint to see what's on disk
 */

header('Content-Type: application/json');
header('Access-Control-Allow-Origin: *');

$projectsDir = __DIR__ . '/projects';

$response = array(
    'projectsDir' => $projectsDir,
    'exists' => is_dir($projectsDir),
    'readable' => is_readable($projectsDir),
    'writable' => is_writable($projectsDir),
    'projects' => array()
);

if (is_dir($projectsDir)) {
    $dirs = scandir($projectsDir);
    foreach ($dirs as $dir) {
        if ($dir === '.' || $dir === '..') continue;
        
        $projectPath = $projectsDir . '/' . $dir;
        if (is_dir($projectPath)) {
            $projectInfo = array(
                'name' => $dir,
                'path' => $projectPath,
                'files' => array()
            );
            
            $files = scandir($projectPath);
            foreach ($files as $file) {
                if ($file === '.' || $file === '..') continue;
                $filePath = $projectPath . '/' . $file;
                $projectInfo['files'][] = array(
                    'name' => $file,
                    'size' => filesize($filePath),
                    'readable' => is_readable($filePath)
                );
            }
            
            $response['projects'][] = $projectInfo;
        }
    }
}

echo json_encode($response, JSON_PRETTY_PRINT);
?>
