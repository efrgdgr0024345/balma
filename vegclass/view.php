<?php
$id = preg_replace('/[^a-f0-9]/', '', $_GET['id'] ?? '');
if (!$id) { http_response_code(400); echo 'Missing id'; exit; }
header('Location: index.html?project=' . $id);
exit;
