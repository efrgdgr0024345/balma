<?php
header('Content-Type: application/json');
header('Access-Control-Allow-Origin: *');
$id = preg_replace('/[^a-f0-9]/', '', $_GET['id'] ?? '');
$file = __DIR__ . '/projects/' . $id . '.json';
if (!$id || !is_file($file)) {
    http_response_code(404);
    echo json_encode(['error' => 'not found']);
    exit;
}
readfile($file);
