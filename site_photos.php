<?php
/**
 * Site photo library. Separate from Street View.
 * Stores each picture with GPS location and compass direction.
 * Uses SQLite when the host has it, otherwise a JSON file in data/site_photos.
 */
header('X-Content-Type-Options: nosniff');

const SITE_PHOTO_MAX_BYTES = 12582912;

function site_photo_fail(int $code, string $message): void
{
    http_response_code($code);
    header('Content-Type: application/json');
    echo json_encode(['ok' => false, 'error' => $message]);
    exit;
}

function site_photo_dir(): string
{
    $dir = __DIR__ . '/data/site_photos';
    if (!is_dir($dir) && !mkdir($dir, 0755, true) && !is_dir($dir)) {
        site_photo_fail(500, 'Could not create the photo folder.');
    }
    $ht = __DIR__ . '/data/.htaccess';
    if (!is_file($ht)) {
        @file_put_contents($ht, "<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\nDeny from all\n</IfModule>\n");
    }
    return $dir;
}

function site_photo_id(string $id): string
{
    $id = strtolower(trim($id));
    if (!preg_match('/^[a-f0-9]{16}$/', $id)) {
        site_photo_fail(400, 'Unknown photo.');
    }
    return $id;
}

function site_photo_num($value): ?float
{
    if ($value === null || $value === '') return null;
    if (!is_numeric($value)) return null;
    $n = (float) $value;
    return is_finite($n) ? $n : null;
}

function site_photo_rational($value): ?float
{
    if (is_int($value) || is_float($value)) return (float) $value;
    if (is_string($value) && is_numeric($value)) return (float) $value;
    if (is_string($value) && strpos($value, '/') !== false) {
        [$a, $b] = explode('/', $value, 2);
        if (!is_numeric($a) || !is_numeric($b) || (float) $b == 0.0) return null;
        return (float) $a / (float) $b;
    }
    if (is_array($value) && isset($value[0], $value[1]) && is_numeric($value[0]) && is_numeric($value[1]) && (float) $value[1] != 0.0) {
        return (float) $value[0] / (float) $value[1];
    }
    return null;
}

function site_photo_coord($parts, string $ref): ?float
{
    if (!is_array($parts) || count($parts) < 3) return null;
    $d = site_photo_rational($parts[0]);
    $m = site_photo_rational($parts[1]);
    $s = site_photo_rational($parts[2]);
    if ($d === null || $m === null || $s === null) return null;
    $dec = $d + ($m / 60) + ($s / 3600);
    if ($ref === 'S' || $ref === 'W') $dec *= -1;
    return $dec;
}

function site_photo_read_exif(string $path): array
{
    $out = ['lat' => null, 'lng' => null, 'heading' => null];
    if (!function_exists('exif_read_data')) return $out;
    $exif = @exif_read_data($path, 'GPS', true);
    if (!is_array($exif)) return $out;
    $gps = $exif['GPS'] ?? $exif;
    if (!empty($gps['GPSLatitude']) && !empty($gps['GPSLongitude'])) {
        $lat = site_photo_coord($gps['GPSLatitude'], (string) ($gps['GPSLatitudeRef'] ?? 'N'));
        $lng = site_photo_coord($gps['GPSLongitude'], (string) ($gps['GPSLongitudeRef'] ?? 'E'));
        if ($lat !== null && $lng !== null && $lat >= -90 && $lat <= 90 && $lng >= -180 && $lng <= 180) {
            $out['lat'] = $lat;
            $out['lng'] = $lng;
        }
    }
    if (isset($gps['GPSImgDirection'])) {
        $heading = site_photo_rational($gps['GPSImgDirection']);
        if ($heading !== null) $out['heading'] = fmod(($heading + 360), 360);
    }
    return $out;
}

function site_photo_pdo(): ?PDO
{
    static $pdo = false;
    if ($pdo !== false) return $pdo;
    $pdo = null;
    if (!class_exists('PDO') || !in_array('sqlite', PDO::getAvailableDrivers(), true)) return null;
    try {
        $pdo = new PDO('sqlite:' . site_photo_dir() . '/photos.sqlite');
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->exec('CREATE TABLE IF NOT EXISTS site_photos (
            id TEXT PRIMARY KEY,
            lat REAL NOT NULL,
            lng REAL NOT NULL,
            heading REAL,
            gps_from_exif INTEGER NOT NULL,
            heading_from_exif INTEGER NOT NULL,
            note TEXT,
            mime TEXT NOT NULL,
            ext TEXT NOT NULL,
            original_name TEXT,
            created_at TEXT NOT NULL,
            updated_at TEXT NOT NULL
        )');
    } catch (Throwable $e) {
        $pdo = null;
    }
    return $pdo;
}

function site_photo_json_path(): string
{
    return site_photo_dir() . '/index.json';
}

function site_photo_json_all(): array
{
    $path = site_photo_json_path();
    if (!is_file($path)) return [];
    $data = json_decode((string) file_get_contents($path), true);
    return is_array($data) ? $data : [];
}

function site_photo_json_write(array $rows): void
{
    $path = site_photo_json_path();
    $tmp = $path . '.tmp';
    $json = json_encode(array_values($rows), JSON_UNESCAPED_SLASHES);
    if ($json === false || file_put_contents($tmp, $json, LOCK_EX) === false) {
        site_photo_fail(500, 'Could not save the photo record.');
    }
    if (!rename($tmp, $path)) {
        @unlink($tmp);
        site_photo_fail(500, 'Could not save the photo record.');
    }
}

function site_photo_row_out(array $row): array
{
    return [
        'id' => $row['id'],
        'lat' => (float) $row['lat'],
        'lng' => (float) $row['lng'],
        'heading' => $row['heading'] === null || $row['heading'] === '' ? null : (float) $row['heading'],
        'gpsFromExif' => !empty($row['gps_from_exif']),
        'headingFromExif' => !empty($row['heading_from_exif']),
        'note' => (string) ($row['note'] ?? ''),
        'originalName' => (string) ($row['original_name'] ?? ''),
        'createdAt' => (string) ($row['created_at'] ?? ''),
        'updatedAt' => (string) ($row['updated_at'] ?? ''),
        'url' => 'site_photos.php?file=' . rawurlencode($row['id']),
    ];
}

function site_photo_get(string $id): ?array
{
    $pdo = site_photo_pdo();
    if ($pdo) {
        $st = $pdo->prepare('SELECT * FROM site_photos WHERE id = ?');
        $st->execute([$id]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    }
    foreach (site_photo_json_all() as $row) {
        if (($row['id'] ?? '') === $id) return $row;
    }
    return null;
}

function site_photo_insert(array $row): void
{
    $pdo = site_photo_pdo();
    if ($pdo) {
        $st = $pdo->prepare('INSERT INTO site_photos
            (id, lat, lng, heading, gps_from_exif, heading_from_exif, note, mime, ext, original_name, created_at, updated_at)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
        $st->execute([
            $row['id'], $row['lat'], $row['lng'], $row['heading'],
            $row['gps_from_exif'], $row['heading_from_exif'], $row['note'],
            $row['mime'], $row['ext'], $row['original_name'], $row['created_at'], $row['updated_at'],
        ]);
        return;
    }
    $rows = site_photo_json_all();
    $rows[] = $row;
    site_photo_json_write($rows);
}

function site_photo_save_row(array $row): void
{
    $pdo = site_photo_pdo();
    if ($pdo) {
        $st = $pdo->prepare('UPDATE site_photos SET lat=?, lng=?, heading=?, note=?, updated_at=? WHERE id=?');
        $st->execute([$row['lat'], $row['lng'], $row['heading'], $row['note'], $row['updated_at'], $row['id']]);
        return;
    }
    $rows = site_photo_json_all();
    foreach ($rows as $i => $old) {
        if (($old['id'] ?? '') === $row['id']) $rows[$i] = $row;
    }
    site_photo_json_write($rows);
}

function site_photo_remove(string $id): void
{
    $pdo = site_photo_pdo();
    if ($pdo) {
        $st = $pdo->prepare('DELETE FROM site_photos WHERE id = ?');
        $st->execute([$id]);
        return;
    }
    $rows = array_values(array_filter(site_photo_json_all(), function ($row) use ($id) {
        return ($row['id'] ?? '') !== $id;
    }));
    site_photo_json_write($rows);
}

function site_photo_list(float $south, float $north, float $west, float $east): array
{
    $pdo = site_photo_pdo();
    if ($pdo) {
        $st = $pdo->prepare('SELECT * FROM site_photos WHERE lat BETWEEN ? AND ? AND lng BETWEEN ? AND ? ORDER BY created_at DESC LIMIT 400');
        $st->execute([min($south, $north), max($south, $north), min($west, $east), max($west, $east)]);
        return $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }
    $out = [];
    foreach (site_photo_json_all() as $row) {
        $lat = (float) ($row['lat'] ?? 999);
        $lng = (float) ($row['lng'] ?? 999);
        if ($lat >= min($south, $north) && $lat <= max($south, $north) && $lng >= min($west, $east) && $lng <= max($west, $east)) {
            $out[] = $row;
        }
    }
    return array_slice($out, 0, 400);
}

function site_photo_file(array $row): string
{
    $ext = preg_replace('/[^a-z0-9]/', '', (string) ($row['ext'] ?? ''));
    return site_photo_dir() . '/' . $row['id'] . '.' . $ext;
}

if (isset($_GET['file'])) {
    $id = site_photo_id((string) $_GET['file']);
    $row = site_photo_get($id);
    $path = $row ? site_photo_file($row) : '';
    if (!$row || !is_file($path)) {
        http_response_code(404);
        header('Content-Type: text/plain');
        echo 'Photo not found';
        exit;
    }
    header('Content-Type: ' . $row['mime']);
    header('Content-Length: ' . filesize($path));
    header('Cache-Control: public, max-age=86400');
    readfile($path);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    $south = site_photo_num($_GET['south'] ?? null);
    $north = site_photo_num($_GET['north'] ?? null);
    $west = site_photo_num($_GET['west'] ?? null);
    $east = site_photo_num($_GET['east'] ?? null);
    if ($south === null || $north === null || $west === null || $east === null) {
        site_photo_fail(400, 'Map bounds are required.');
    }
    header('Content-Type: application/json');
    $rows = array_map('site_photo_row_out', site_photo_list($south, $north, $west, $east));
    echo json_encode([
        'ok' => true,
        'store' => site_photo_pdo() ? 'sqlite' : 'json',
        'photos' => $rows,
    ]);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    site_photo_fail(405, 'Method not allowed');
}

$json = [];
$raw = file_get_contents('php://input');
if ($raw && empty($_FILES)) {
    $decoded = json_decode($raw, true);
    if (is_array($decoded)) $json = $decoded;
}
$action = (string) ($_POST['action'] ?? $json['action'] ?? 'upload');

if ($action === 'update' || $action === 'delete') {
    $id = site_photo_id((string) ($json['id'] ?? $_POST['id'] ?? ''));
    $row = site_photo_get($id);
    if (!$row) site_photo_fail(404, 'Photo not found.');
    if ($action === 'delete') {
        $path = site_photo_file($row);
        if (is_file($path)) @unlink($path);
        site_photo_remove($id);
        header('Content-Type: application/json');
        echo json_encode(['ok' => true, 'deleted' => $id]);
        exit;
    }
    $lat = site_photo_num($json['lat'] ?? null);
    $lng = site_photo_num($json['lng'] ?? null);
    if ($lat === null || $lng === null || $lat < -90 || $lat > 90 || $lng < -180 || $lng > 180) {
        site_photo_fail(400, 'A valid location is required.');
    }
    $heading = site_photo_num($json['heading'] ?? null);
    if ($heading !== null) $heading = fmod(($heading + 360), 360);
    $note = trim((string) ($json['note'] ?? $row['note'] ?? ''));
    if (strlen($note) > 240) $note = substr($note, 0, 240);
    $row['lat'] = $lat;
    $row['lng'] = $lng;
    $row['heading'] = $heading;
    $row['note'] = $note;
    $row['updated_at'] = date('c');
    site_photo_save_row($row);
    header('Content-Type: application/json');
    echo json_encode(['ok' => true, 'photo' => site_photo_row_out($row)]);
    exit;
}

if ($action !== 'upload') site_photo_fail(400, 'Unknown action.');
if (empty($_FILES['photo']) || !is_array($_FILES['photo'])) site_photo_fail(400, 'Choose a photo.');
$file = $_FILES['photo'];
if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) site_photo_fail(400, 'The photo did not upload.');
if (($file['size'] ?? 0) > SITE_PHOTO_MAX_BYTES) site_photo_fail(400, 'Photo is larger than 12 MB.');
$tmp = (string) ($file['tmp_name'] ?? '');
if ($tmp === '' || !is_uploaded_file($tmp)) site_photo_fail(400, 'The photo did not upload.');

$info = @getimagesize($tmp);
$mime = is_array($info) ? (string) ($info['mime'] ?? '') : '';
$exts = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'];
if (!isset($exts[$mime])) {
    site_photo_fail(415, 'Use a JPEG, PNG, or WebP photo. iPhone HEIC pictures need to be saved as JPEG.');
}

$exif = $mime === 'image/jpeg' ? site_photo_read_exif($tmp) : ['lat' => null, 'lng' => null, 'heading' => null];
$lat = $exif['lat'];
$lng = $exif['lng'];
$heading = $exif['heading'];
$gpsFromExif = $lat !== null && $lng !== null;
$headingFromExif = $heading !== null;
if (!$gpsFromExif) {
    $lat = site_photo_num($_POST['lat'] ?? null);
    $lng = site_photo_num($_POST['lng'] ?? null);
    if ($lat === null || $lng === null || $lat < -90 || $lat > 90 || $lng < -180 || $lng > 180) {
        site_photo_fail(400, 'This photo has no GPS. Move the map to the right place and add it again.');
    }
}

$note = trim((string) ($_POST['note'] ?? ''));
if (strlen($note) > 240) $note = substr($note, 0, 240);
$id = bin2hex(random_bytes(8));
$ext = $exts[$mime];
$dest = site_photo_dir() . '/' . $id . '.' . $ext;
if (!move_uploaded_file($tmp, $dest)) site_photo_fail(500, 'Could not store the photo.');
@chmod($dest, 0644);

$now = date('c');
$original = basename((string) ($file['name'] ?? 'photo'));
$original = preg_replace('/[^A-Za-z0-9._ -]/', '', $original);
$original = substr($original, 0, 120);
$row = [
    'id' => $id,
    'lat' => $lat,
    'lng' => $lng,
    'heading' => $heading,
    'gps_from_exif' => $gpsFromExif ? 1 : 0,
    'heading_from_exif' => $headingFromExif ? 1 : 0,
    'note' => $note,
    'mime' => $mime,
    'ext' => $ext,
    'original_name' => $original,
    'created_at' => $now,
    'updated_at' => $now,
];
try {
    site_photo_insert($row);
} catch (Throwable $e) {
    @unlink($dest);
    site_photo_fail(500, 'Could not save the photo record.');
}
header('Content-Type: application/json');
echo json_encode(['ok' => true, 'photo' => site_photo_row_out($row)]);
