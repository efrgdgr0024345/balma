<?php
header('Content-Type: application/json');
header('Access-Control-Allow-Origin: *');
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['error' => 'POST only']);
    exit;
}
$raw = file_get_contents('php://input');
$data = json_decode($raw, true);
if (!$data) {
    http_response_code(400);
    echo json_encode(['error' => 'Invalid JSON']);
    exit;
}
$dir = __DIR__ . '/projects';
if (!is_dir($dir)) mkdir($dir, 0755, true);
$id = bin2hex(random_bytes(4));
$file = $dir . '/' . $id . '.json';
$record = [
    'id' => $id,
    'created' => date('c'),
    'samples' => $data['samples'] ?? [],
    'catalogue' => $data['catalogue'] ?? [],
    'notes' => $data['notes'] ?? ''
];
if (file_put_contents($file, json_encode($record, JSON_PRETTY_PRINT)) === false) {
    http_response_code(500);
    echo json_encode(['error' => 'Could not save']);
    exit;
}
echo json_encode(['id' => $id, 'url' => 'view.php?id=' . $id]);
