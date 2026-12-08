<?php
/**
 * BALMA site loader.
 *
 * 1. Upload this file into the same folder as index.html.
 * 2. In the hosting file manager, create an empty file named loader.enable
 *    next to this one (the name must be exact, not loader.enable.txt).
 * 3. Open loader.php in a browser, set a PIN, make a backup, then update.
 * 4. Delete loader.php and loader.enable from the server when you are finished.
 *
 * The PIN and backup zip are stored outside the website folder when the
 * host allows it. Saved projects are not replaced by the GitHub update.
 */
declare(strict_types=1);

const LOADER_VERSION = '1';
const LOADER_REPO = 'efrgdgr0024345/balma';
const LOADER_BRANCH = 'main';
const LOADER_MAX_FILE = 30000000;
const LOADER_LOCK_SECONDS = 900;
const LOADER_MAX_FAILS = 8;

ini_set('display_errors', '0');
error_reporting(E_ALL);

function loader_h($value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
}

function loader_fail(string $message, array $lines = []): void
{
    loader_redirect([
        'kind' => 'bad',
        'title' => $message,
        'lines' => $lines,
    ]);
}

function loader_ok(string $message, array $lines = []): void
{
    loader_redirect([
        'kind' => 'ok',
        'title' => $message,
        'lines' => $lines,
    ]);
}

function loader_redirect(array $flash): void
{
    $_SESSION['flash'] = $flash;
    header('Location: loader.php', true, 303);
    header('Cache-Control: no-store');
    exit;
}

function loader_try_dir(string $dir): bool
{
    if (is_dir($dir)) {
        return is_writable($dir);
    }
    $old = error_reporting(0);
    $ok = mkdir($dir, 0700, true);
    error_reporting($old);
    return $ok && is_dir($dir) && is_writable($dir);
}

function loader_private_dir(): string
{
    $outside = dirname(__DIR__) . '/balma-private';
    if (loader_try_dir($outside)) {
        return $outside;
    }
    return __DIR__;
}

function loader_backup_dir(): string
{
    $outside = dirname(__DIR__) . '/balma-backups';
    if (loader_try_dir($outside)) {
        return $outside;
    }
    $inside = __DIR__ . '/backups';
    if (!is_dir($inside)) {
        mkdir($inside, 0700, true);
    }
    $rules = "<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n"
        . "<IfModule !mod_authz_core.c>\nDeny from all\n</IfModule>\n";
    $ht = $inside . '/.htaccess';
    if (!is_file($ht)) {
        @file_put_contents($ht, $rules);
    }
    return $inside;
}

function loader_pin_path(): string
{
    return loader_private_dir() . '/loader_pin.php';
}

function loader_pin_outside(): bool
{
    return strpos(loader_pin_path(), __DIR__ . '/') !== 0 && loader_pin_path() !== __DIR__ . '/loader_pin.php';
}

function loader_load_pin(): ?array
{
    $path = loader_pin_path();
    if (!is_file($path)) {
        return null;
    }
    $data = include $path;
    return is_array($data) ? $data : null;
}

function loader_save_pin(array $state): void
{
    $path = loader_pin_path();
    $tmp = $path . '.tmp';
    $php = "<?php\nreturn " . var_export($state, true) . ";\n";
    if (file_put_contents($tmp, $php, LOCK_EX) === false) {
        throw new RuntimeException('Could not store the PIN file.');
    }
    if (!rename($tmp, $path)) {
        @unlink($tmp);
        throw new RuntimeException('Could not store the PIN file.');
    }
    @chmod($path, 0600);
}

function loader_session(): void
{
    $secure = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
    $path = str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '/'));
    $path = rtrim($path, '/');
    if ($path === '') {
        $path = '/';
    }
    session_name('BALMALOADER');
    session_set_cookie_params([
        'lifetime' => 0,
        'path' => $path,
        'secure' => $secure,
        'httponly' => true,
        'samesite' => 'Strict',
    ]);
    session_start();
    if (empty($_SESSION['csrf'])) {
        $_SESSION['csrf'] = bin2hex(random_bytes(16));
    }
    $seen = (int) ($_SESSION['seen'] ?? 0);
    if ($seen > 0 && (time() - $seen) > 1800) {
        $_SESSION = ['csrf' => bin2hex(random_bytes(16))];
    }
    $_SESSION['seen'] = time();
}

function loader_csrf_ok(): bool
{
    $sent = $_POST['csrf'] ?? '';
    $real = $_SESSION['csrf'] ?? '';
    return is_string($sent) && is_string($real) && $real !== '' && hash_equals($real, $sent);
}

function loader_authed(): bool
{
    return !empty($_SESSION['auth']);
}

function loader_require_auth(): void
{
    if (!loader_authed()) {
        loader_fail('Enter your PIN first.');
    }
}

function loader_lock_left(?array $state): int
{
    if (!$state) {
        return 0;
    }
    return max(0, (int) ($state['locked_until'] ?? 0) - time());
}

function loader_bytes(int $bytes): string
{
    if ($bytes < 1024) {
        return $bytes . ' B';
    }
    if ($bytes < 1048576) {
        return round($bytes / 1024, 1) . ' KB';
    }
    return round($bytes / 1048576, 1) . ' MB';
}

function loader_skip_backup(string $rel, bool $includeProjects): bool
{
    $rel = ltrim(str_replace('\\', '/', $rel), '/');
    $top = explode('/', $rel)[0];
    $base = basename($rel);
    if ($top === 'backups' || $top === 'photoapi_cache') {
        return true;
    }
    if (!$includeProjects && $top === 'projects') {
        return true;
    }
    if (preg_match('/\.(partial|tmp)$/', $base)) {
        return true;
    }
    if (strpos($base, 'github-download-') === 0) {
        return true;
    }
    return false;
}

function loader_protected(string $rel): bool
{
    $rel = ltrim(str_replace('\\', '/', $rel), '/');
    $top = explode('/', $rel)[0];
    $blocked = [
        'projects',
        'backups',
        'photoapi_cache',
        'loader_pin.php',
        'loader.enable',
        '.loader_pin.json',
    ];
    return in_array($top, $blocked, true) || in_array($rel, $blocked, true);
}

function loader_junk(string $rel): bool
{
    $base = basename(str_replace('\\', '/', $rel));
    if ($base === 'error_log' || $base === 'php_errors.log') {
        return true;
    }
    return (bool) preg_match('/\.backup\d*$/', $base);
}

function loader_safe_name(string $name): bool
{
    $name = str_replace('\\', '/', $name);
    if ($name === '' || strpos($name, "\0") !== false) {
        return false;
    }
    if ($name[0] === '/') {
        return false;
    }
    return !preg_match('#(^|/)\.\.(/|$)#', $name);
}

function loader_inside(string $root, string $path): bool
{
    $root = rtrim(str_replace('\\', '/', $root), '/');
    $path = rtrim(str_replace('\\', '/', $path), '/');
    return $path === $root || strpos($path, $root . '/') === 0;
}

function loader_dest(string $rel): ?string
{
    if (!loader_safe_name($rel)) {
        return null;
    }
    $root = realpath(__DIR__);
    if ($root === false) {
        return null;
    }
    $dest = $root . '/' . ltrim(str_replace('\\', '/', $rel), '/');
    $parent = dirname($dest);
    if (!is_dir($parent) && !mkdir($parent, 0755, true) && !is_dir($parent)) {
        return null;
    }
    $realParent = realpath($parent);
    if ($realParent === false || !loader_inside($root, $realParent)) {
        return null;
    }
    return $dest;
}

function loader_backup(bool $includeProjects): string
{
    if (!class_exists('ZipArchive')) {
        throw new RuntimeException('This host does not have ZipArchive. Ask the host to enable php-zip.');
    }
    $dir = loader_backup_dir();
    $free = @disk_free_space($dir);
    if ($free !== false && $free < 50 * 1024 * 1024) {
        throw new RuntimeException('Not enough free disk space to make a backup (need at least 50 MB).');
    }
    $name = 'balma-backup-' . date('Ymd-His') . '.zip';
    $final = $dir . '/' . $name;
    if (is_file($final)) {
        $name = 'balma-backup-' . date('Ymd-His') . '-' . bin2hex(random_bytes(2)) . '.zip';
        $final = $dir . '/' . $name;
    }
    $partial = $final . '.partial';
    $zip = new ZipArchive();
    if ($zip->open($partial, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
        throw new RuntimeException('Could not create the backup zip.');
    }
    $count = 0;
    $skipped = 0;
    $root = realpath(__DIR__);
    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS)
    );
    foreach ($iterator as $file) {
        if (!$file->isFile() || $file->isLink()) {
            continue;
        }
        $full = $file->getPathname();
        $rel = ltrim(substr(str_replace('\\', '/', $full), strlen(str_replace('\\', '/', $root))), '/');
        if ($rel === '' || loader_skip_backup($rel, $includeProjects)) {
            $skipped++;
            continue;
        }
        if (!$zip->addFile($full, $rel)) {
            $skipped++;
            continue;
        }
        $count++;
    }
    $info = "BALMA backup\nCreated: " . date('c') . "\nFiles: {$count}\nSource: {$root}\n";
    $zip->addFromString('BACKUP_INFO.txt', $info);
    $zip->close();
    if ($count < 1 || !rename($partial, $final)) {
        @unlink($partial);
        throw new RuntimeException('Backup failed before any files were stored.');
    }
    @chmod($final, 0600);
    $where = loader_inside(realpath(__DIR__) ?: __DIR__, realpath($dir) ?: $dir)
        ? 'inside the site folder (downloads blocked with .htaccess where the server allows it)'
        : 'outside the website folder';
    return 'Saved ' . $name . ' (' . loader_bytes((int) filesize($final)) . ', ' . $count . ' files, ' . $where . ').';
}

function loader_curl(string $url, $outHandle, array $headers): array
{
    if (!function_exists('curl_init')) {
        throw new RuntimeException('This host does not have cURL, so GitHub cannot be reached.');
    }
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_MAXREDIRS => 3,
        CURLOPT_TIMEOUT => 120,
        CURLOPT_USERAGENT => 'balma-loader/' . LOADER_VERSION,
        CURLOPT_HTTPHEADER => $headers,
        CURLOPT_FILE => $outHandle,
    ]);
    $ok = curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $final = (string) curl_getinfo($ch, CURLINFO_EFFECTIVE_URL);
    $err = curl_error($ch);
    curl_close($ch);
    $host = (string) parse_url($final, PHP_URL_HOST);
    $allowed = ['github.com', 'codeload.github.com', 'api.github.com'];
    if (!$ok || !in_array($host, $allowed, true)) {
        throw new RuntimeException('Could not reach GitHub' . ($err !== '' ? ' (' . $err . ')' : '.'));
    }
    return ['code' => $code, 'url' => $final];
}

function loader_github_commit(): array
{
    $tmp = fopen('php://temp', 'w+b');
    try {
        $res = loader_curl(
            'https://api.github.com/repos/' . LOADER_REPO . '/commits/' . LOADER_BRANCH,
            $tmp,
            ['Accept: application/vnd.github+json']
        );
        rewind($tmp);
        $raw = stream_get_contents($tmp);
    } finally {
        fclose($tmp);
    }
    if ($res['code'] !== 200) {
        throw new RuntimeException('GitHub commit lookup returned HTTP ' . $res['code'] . '.');
    }
    $json = json_decode($raw, true);
    if (!is_array($json) || empty($json['sha'])) {
        throw new RuntimeException('GitHub did not return a commit.');
    }
    $message = (string) ($json['commit']['message'] ?? '');
    $message = preg_replace("/\s+/", ' ', trim($message));
    return [
        'sha' => substr((string) $json['sha'], 0, 7),
        'full' => (string) $json['sha'],
        'message' => substr($message, 0, 180),
        'date' => (string) ($json['commit']['author']['date'] ?? ''),
    ];
}

function loader_download_zip(): string
{
    $base = loader_backup_dir();
    $tmp = $base . '/github-download-' . bin2hex(random_bytes(4)) . '.zip';
    $fh = fopen($tmp, 'w+b');
    if ($fh === false) {
        throw new RuntimeException('Could not store the GitHub download.');
    }
    try {
        $url = 'https://github.com/' . LOADER_REPO . '/archive/refs/heads/' . LOADER_BRANCH . '.zip';
        $res = loader_curl($url, $fh, ['Accept: application/octet-stream']);
        fclose($fh);
        $fh = null;
        $magic = file_get_contents($tmp, false, null, 0, 2);
        if (($res['code'] ?? 0) !== 200 || $magic !== 'PK') {
            throw new RuntimeException('GitHub did not return a zip of ' . LOADER_BRANCH . '.');
        }
        return $tmp;
    } catch (Throwable $e) {
        if (is_resource($fh)) {
            fclose($fh);
        }
        @unlink($tmp);
        throw $e;
    }
}

function loader_zip_plan(string $zipPath): array
{
    $zip = new ZipArchive();
    if ($zip->open($zipPath) !== true) {
        throw new RuntimeException('Could not read the GitHub zip.');
    }
    $names = [];
    for ($i = 0; $i < $zip->numFiles; $i++) {
        $stat = $zip->statIndex($i);
        $name = str_replace('\\', '/', (string) ($stat['name'] ?? ''));
        if (!loader_safe_name($name)) {
            $zip->close();
            throw new RuntimeException('The GitHub zip contained an unsafe path.');
        }
        $names[] = $name;
    }
    $top = null;
    foreach ($names as $name) {
        $trim = trim($name, '/');
        if ($trim === '') {
            continue;
        }
        $part = explode('/', $trim)[0];
        if ($top === null) {
            $top = $part;
        } elseif ($top !== $part) {
            $top = '';
            break;
        }
    }
    $prefix = ($top !== null && $top !== '') ? $top . '/' : '';
    $files = [];
    for ($i = 0; $i < $zip->numFiles; $i++) {
        $stat = $zip->statIndex($i);
        $name = str_replace('\\', '/', (string) $stat['name']);
        if (substr($name, -1) === '/') {
            continue;
        }
        $rel = $prefix !== '' && strpos($name, $prefix) === 0 ? substr($name, strlen($prefix)) : $name;
        $rel = ltrim($rel, '/');
        if ($rel === '' || !loader_safe_name($rel)) {
            continue;
        }
        $files[] = [
            'rel' => $rel,
            'index' => $i,
            'size' => (int) ($stat['size'] ?? 0),
        ];
    }
    return ['zip' => $zip, 'files' => $files];
}

function loader_sync(bool $apply, bool $includeJunk, bool $deleteExtra): array
{
    if (!class_exists('ZipArchive')) {
        throw new RuntimeException('This host does not have ZipArchive. Ask the host to enable php-zip.');
    }
    set_time_limit(180);
    $zipPath = loader_download_zip();
    $opened = null;
    try {
        $plan = loader_zip_plan($zipPath);
        $opened = $plan['zip'];
        $lines = [];
        $changed = 0;
        $added = 0;
        $same = 0;
        $skipped = 0;
        $written = [];
        foreach ($plan['files'] as $file) {
            $rel = $file['rel'];
            if (loader_protected($rel) || (!$includeJunk && loader_junk($rel))) {
                $skipped++;
                continue;
            }
            if ($file['size'] > LOADER_MAX_FILE) {
                $skipped++;
                $lines[] = 'Skipped (too large): ' . $rel;
                continue;
            }
            $dest = loader_dest($rel);
            if ($dest === null) {
                throw new RuntimeException('Unsafe path from GitHub: ' . $rel);
            }
            $exists = is_file($dest);
            $remote = $opened->getFromIndex($file['index']);
            if ($remote === false) {
                throw new RuntimeException('Could not read ' . $rel . ' from the GitHub zip.');
            }
            $localHash = $exists ? @md5_file($dest) : '';
            $remoteHash = md5($remote);
            if ($exists && is_string($localHash) && hash_equals($localHash, $remoteHash)) {
                $same++;
                continue;
            }
            $label = ($exists ? 'Update ' : 'Add ') . $rel;
            if (count($lines) < 40) {
                $lines[] = $label;
            }
            if ($exists) {
                $changed++;
            } else {
                $added++;
            }
            if ($apply) {
                $tmp = $dest . '.loader-tmp';
                if (file_put_contents($tmp, $remote) === false) {
                    throw new RuntimeException('Stopped. Could not write ' . $rel . '. Restore the backup if the site looks wrong.');
                }
                if (!rename($tmp, $dest)) {
                    @unlink($tmp);
                    throw new RuntimeException('Stopped. Could not replace ' . $rel . '. Restore the backup if the site looks wrong.');
                }
                @chmod($dest, 0644);
            }
            $written[] = $rel;
        }
        $removed = 0;
        if ($deleteExtra) {
            $keep = [];
            foreach ($plan['files'] as $file) {
                $keep[$file['rel']] = true;
            }
            $keep['loader.php'] = true;
            $root = realpath(__DIR__);
            $iterator = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS)
            );
            $doomed = [];
            foreach ($iterator as $file) {
                if (!$file->isFile() || $file->isLink()) {
                    continue;
                }
                $full = str_replace('\\', '/', $file->getPathname());
                $rel = ltrim(substr($full, strlen(str_replace('\\', '/', $root))), '/');
                if ($rel === '' || isset($keep[$rel]) || loader_protected($rel)) {
                    continue;
                }
                $doomed[] = $rel;
            }
            foreach ($doomed as $rel) {
                if (count($lines) < 40) {
                    $lines[] = ($apply ? 'Remove ' : 'Would remove ') . $rel;
                }
                $removed++;
                if ($apply) {
                    $dest = loader_dest($rel);
                    if ($dest !== null && is_file($dest)) {
                        @unlink($dest);
                    }
                }
            }
        }
        $more = ($changed + $added + $removed) - count($lines);
        if ($more > 0) {
            $lines[] = '… and ' . $more . ' more';
        }
        $verb = $apply ? 'Updated' : 'Preview';
        $title = $verb . ': ' . $added . ' added, ' . $changed . ' changed, ' . $same . ' already the same, '
            . $skipped . ' left untouched' . ($removed ? ', ' . $removed . ' removed' : '') . '.';
        return ['title' => $title, 'lines' => $lines];
    } finally {
        if ($opened instanceof ZipArchive) {
            $opened->close();
        }
        @unlink($zipPath);
    }
}

function loader_list_backups(): array
{
    $dir = loader_backup_dir();
    if (!is_dir($dir)) {
        return [];
    }
    $rows = [];
    foreach (scandir($dir) as $name) {
        if (!preg_match('/^balma-backup-\d{8}-\d{6}(-[a-f0-9]+)?\.zip$/', $name)) {
            continue;
        }
        $full = $dir . '/' . $name;
        $rows[] = [
            'name' => $name,
            'size' => (int) @filesize($full),
            'mtime' => (int) @filemtime($full),
        ];
    }
    usort($rows, function ($a, $b) {
        return $b['mtime'] <=> $a['mtime'];
    });
    return $rows;
}

function loader_backup_path(string $name): ?string
{
    if (!preg_match('/^balma-backup-\d{8}-\d{6}(-[a-f0-9]+)?\.zip$/', $name)) {
        return null;
    }
    $full = loader_backup_dir() . '/' . $name;
    return is_file($full) ? $full : null;
}

function loader_handle_download(): void
{
    if (!loader_authed()) {
        http_response_code(403);
        echo 'Enter your PIN first.';
        exit;
    }
    $name = (string) ($_GET['download'] ?? '');
    $full = loader_backup_path($name);
    if ($full === null) {
        http_response_code(404);
        echo 'Backup not found.';
        exit;
    }
    header('Content-Type: application/zip');
    header('Content-Disposition: attachment; filename="' . $name . '"');
    header('Content-Length: ' . (string) filesize($full));
    header('Cache-Control: no-store');
    readfile($full);
    exit;
}

function loader_handle_post(?array $pin): void
{
    if (!loader_csrf_ok()) {
        loader_fail('The form expired. Reload the page and try again.');
    }
    $action = (string) ($_POST['action'] ?? '');
    try {
        if ($action === 'setpin') {
            if ($pin !== null) {
                loader_fail('A PIN is already set.');
            }
            if (!is_file(__DIR__ . '/loader.enable')) {
                loader_fail('Create the loader.enable file first.');
            }
            $a = trim((string) ($_POST['pin'] ?? ''));
            $b = trim((string) ($_POST['pin2'] ?? ''));
            if (!preg_match('/^\d{6,12}$/', $a)) {
                loader_fail('Use a PIN of 6 to 12 digits.');
            }
            if (!hash_equals($a, $b)) {
                loader_fail('The two PIN entries did not match.');
            }
            loader_save_pin([
                'hash' => password_hash($a, PASSWORD_DEFAULT),
                'fails' => 0,
                'locked_until' => 0,
                'created' => date('c'),
            ]);
            @unlink(__DIR__ . '/loader.enable');
            session_regenerate_id(true);
            $_SESSION['auth'] = true;
            $_SESSION['csrf'] = bin2hex(random_bytes(16));
            loader_ok('PIN saved. Make a backup before you update.');
        }
        if ($action === 'login') {
            if ($pin === null) {
                loader_fail('Set a PIN first.');
            }
            $left = loader_lock_left($pin);
            if ($left > 0) {
                loader_fail('Too many tries. Wait ' . (int) ceil($left / 60) . ' minutes.');
            }
            $given = trim((string) ($_POST['pin'] ?? ''));
            if (!password_verify($given, (string) ($pin['hash'] ?? ''))) {
                $pin['fails'] = (int) ($pin['fails'] ?? 0) + 1;
                if ($pin['fails'] >= LOADER_MAX_FAILS) {
                    $pin['fails'] = 0;
                    $pin['locked_until'] = time() + LOADER_LOCK_SECONDS;
                }
                loader_save_pin($pin);
                loader_fail('Wrong PIN.');
            }
            $pin['fails'] = 0;
            $pin['locked_until'] = 0;
            loader_save_pin($pin);
            session_regenerate_id(true);
            $_SESSION['auth'] = true;
            $_SESSION['csrf'] = bin2hex(random_bytes(16));
            loader_ok('PIN accepted.');
        }
        if ($action === 'logout') {
            $_SESSION = [];
            loader_redirect(['kind' => 'ok', 'title' => 'Signed out.', 'lines' => []]);
        }
        loader_require_auth();
        if ($action === 'backup') {
            set_time_limit(300);
            $msg = loader_backup(!empty($_POST['include_projects']));
            loader_ok($msg);
        }
        if ($action === 'delete_backup') {
            $full = loader_backup_path((string) ($_POST['name'] ?? ''));
            if ($full === null || !@unlink($full)) {
                loader_fail('Could not delete that backup.');
            }
            loader_ok('Backup deleted.');
        }
        if ($action === 'update') {
            $mode = (string) ($_POST['mode'] ?? 'preview');
            $apply = $mode === 'apply';
            if ($apply && empty($_POST['confirm'])) {
                loader_fail('Tick the confirmation box before updating.');
            }
            $result = loader_sync($apply, !empty($_POST['include_junk']), !empty($_POST['delete_extra']));
            loader_redirect([
                'kind' => 'ok',
                'title' => $result['title'],
                'lines' => $result['lines'],
            ]);
        }
        loader_fail('Unknown action.');
    } catch (Throwable $e) {
        loader_fail($e->getMessage());
    }
}

function loader_field(string $csrf): string
{
    return '<input type="hidden" name="csrf" value="' . loader_h($csrf) . '">';
}

function loader_page(string $title, string $body): void
{
    header('Content-Type: text/html; charset=utf-8');
    header('X-Frame-Options: DENY');
    header('X-Content-Type-Options: nosniff');
    header('Referrer-Policy: no-referrer');
    header('Cache-Control: no-store');
    header('X-Robots-Tag: noindex, nofollow');
    echo '<!doctype html><html lang="en"><head><meta charset="utf-8">';
    echo '<meta name="viewport" content="width=device-width, initial-scale=1">';
    echo '<meta name="robots" content="noindex, nofollow">';
    echo '<title>' . loader_h($title) . '</title><style>';
    echo 'body{margin:0;background:#10161c;color:#e7eef4;font:16px/1.45 system-ui,sans-serif}';
    echo 'main{max-width:740px;margin:0 auto;padding:28px 16px 64px}';
    echo 'h1{font-size:22px;margin:0 0 4px}h2{font-size:16px;margin:0 0 8px}';
    echo 'a{color:#8fd0ff}.card{background:#1b242e;border:1px solid #31404e;border-radius:12px;padding:16px;margin:14px 0}';
    echo 'button{background:#3dd68c;color:#062116;border:0;border-radius:8px;padding:10px 14px;font-weight:700;cursor:pointer}';
    echo 'button.secondary{background:#243240;color:#e7eef4}button.danger{background:#c4524e;color:#fff}';
    echo 'input[type=password],input[type=text]{width:100%;box-sizing:border-box;padding:10px;border-radius:8px;border:1px solid #3d5162;background:#0e141a;color:#fff}';
    echo 'label.stack{display:block;margin:10px 0 4px;color:#9eb0c0;font-size:13px}';
    echo '.muted{color:#9eb0c0;font-size:14px}.ok{color:#8dffb8}.bad{color:#ff9b98}';
    echo 'ul{margin:8px 0 0;padding-left:18px;max-height:260px;overflow:auto;font-family:ui-monospace,monospace;font-size:12px}';
    echo '.row{display:flex;gap:8px;flex-wrap:wrap;align-items:center;margin-top:10px}';
    echo '</style></head><body><main><h1>' . loader_h($title) . '</h1>';
    echo $body;
    echo '<p class="muted">Loader v' . loader_h(LOADER_VERSION) . ' · ' . loader_h(LOADER_REPO) . ' · branch ' . loader_h(LOADER_BRANCH) . '</p>';
    echo '</main></body></html>';
}

function loader_flash_html(): string
{
    if (empty($_SESSION['flash']) || !is_array($_SESSION['flash'])) {
        return '';
    }
    $flash = $_SESSION['flash'];
    unset($_SESSION['flash']);
    $kind = ($flash['kind'] ?? '') === 'bad' ? 'bad' : 'ok';
    $html = '<div class="card"><strong class="' . $kind . '">' . loader_h($flash['title'] ?? '') . '</strong>';
    $lines = $flash['lines'] ?? [];
    if (is_array($lines) && $lines) {
        $html .= '<ul>';
        foreach ($lines as $line) {
            $html .= '<li>' . loader_h($line) . '</li>';
        }
        $html .= '</ul>';
    }
    return $html . '</div>';
}

function loader_render(?array $pin): void
{
    $csrf = loader_h($_SESSION['csrf'] ?? '');
    $flash = loader_flash_html();
    if ($pin === null && !is_file(__DIR__ . '/loader.enable')) {
        loader_page('Site loader', $flash . '<div class="card"><p>This page is not active yet.</p><ol>'
            . '<li>In your hosting file manager, in this same folder, create an empty file named <b>loader.enable</b>.</li>'
            . '<li>Refresh this page and choose a PIN.</li>'
            . '<li>Make a backup zip, then update the site from GitHub.</li>'
            . '</ol><p class="muted">The file name must be exactly loader.enable. Delete loader.php when you are finished. Anyone who opens this page before you set a PIN cannot set one unless that file exists.</p></div>');
        return;
    }
    if ($pin === null) {
        $body = $flash . '<div class="card"><h2>Set a PIN</h2>'
            . '<p class="muted">Use 6 to 12 digits. You will need it every time you open this page. After this, loader.enable is removed.</p>'
            . '<form method="post">' . loader_field($csrf)
            . '<input type="hidden" name="action" value="setpin">'
            . '<label class="stack">PIN</label><input type="password" name="pin" inputmode="numeric" autocomplete="new-password" required>'
            . '<label class="stack">PIN again</label><input type="password" name="pin2" inputmode="numeric" autocomplete="new-password" required>'
            . '<div class="row"><button type="submit">Save PIN</button></div></form></div>';
        loader_page('Set a PIN', $body);
        return;
    }
    if (!loader_authed()) {
        $left = loader_lock_left($pin);
        $note = $left > 0 ? '<p class="bad">Too many tries. Wait ' . (int) ceil($left / 60) . ' minutes.</p>' : '';
        $body = $flash . '<div class="card"><h2>Enter PIN</h2>' . $note
            . '<form method="post">' . loader_field($csrf)
            . '<input type="hidden" name="action" value="login">'
            . '<label class="stack">PIN</label><input type="password" name="pin" inputmode="numeric" autocomplete="current-password" required>'
            . '<div class="row"><button type="submit">Continue</button></div></form></div>';
        loader_page('Site loader', $body);
        return;
    }

    $commit = '';
    try {
        if (empty($_SESSION['gh']) || (int) ($_SESSION['gh']['at'] ?? 0) < time() - 60) {
            $c = loader_github_commit();
            $c['at'] = time();
            $_SESSION['gh'] = $c;
        }
        $c = $_SESSION['gh'];
        $commit = '<p>GitHub <b>' . loader_h(LOADER_BRANCH) . '</b> is <b>' . loader_h($c['sha']) . '</b>'
            . ($c['message'] !== '' ? ' — ' . loader_h($c['message']) : '') . '</p>';
    } catch (Throwable $e) {
        $commit = '<p class="bad">' . loader_h($e->getMessage()) . '</p>';
    }

    $pinWhere = loader_pin_outside() ? 'PIN file is outside the website folder.' : 'PIN file is inside the site folder as loader_pin.php (this host blocked a folder outside the site).';
    $backupWhere = loader_inside(realpath(__DIR__) ?: __DIR__, realpath(loader_backup_dir()) ?: loader_backup_dir())
        ? 'Backups are inside the site, in a folder named backups.'
        : 'Backups are outside the website folder.';

    $rows = '';
    foreach (loader_list_backups() as $row) {
        $rows .= '<div class="row"><a href="loader.php?download=' . rawurlencode($row['name']) . '">' . loader_h($row['name']) . '</a>'
            . '<span class="muted">' . loader_h(loader_bytes($row['size'])) . '</span>'
            . '<form method="post" style="margin:0">' . loader_field($csrf)
            . '<input type="hidden" name="action" value="delete_backup">'
            . '<input type="hidden" name="name" value="' . loader_h($row['name']) . '">'
            . '<button class="danger" type="submit">Delete</button></form></div>';
    }
    if ($rows === '') {
        $rows = '<p class="muted">No backups yet.</p>';
    }

    $body = $flash
        . '<div class="card"><h2>Status</h2>' . $commit
        . '<p class="muted">' . loader_h($pinWhere) . ' ' . loader_h($backupWhere) . '</p>'
        . '<p class="muted">Zip support: ' . (class_exists('ZipArchive') ? 'yes' : 'no')
        . ' · cURL: ' . (function_exists('curl_init') ? 'yes' : 'no') . '</p>'
        . '<form method="post">' . loader_field($csrf) . '<input type="hidden" name="action" value="logout">'
        . '<button class="secondary" type="submit">Sign out</button></form></div>'
        . '<div class="card"><h2>1. Back up this project</h2>'
        . '<p class="muted">Makes a zip of the current site. The backups folder and photo cache are left out. Do this before an update.</p>'
        . '<form method="post">' . loader_field($csrf) . '<input type="hidden" name="action" value="backup">'
        . '<label><input type="checkbox" name="include_projects" value="1" checked> Include saved projects</label>'
        . '<div class="row"><button type="submit">Make backup zip</button></div></form>'
        . $rows . '</div>'
        . '<div class="card"><h2>2. Update from GitHub</h2>'
        . '<p class="muted">Replaces site files with <b>' . loader_h(LOADER_REPO) . '</b> on branch ' . loader_h(LOADER_BRANCH)
        . '. Saved projects, backups, the PIN, and the photo cache are not touched. Log files and *.backup copies on GitHub are skipped unless you tick the box.</p>'
        . '<p class="bad">The GitHub project still contains a Google key inside photoapi.php. Updating will copy that file back onto the server. Rotate the key and remove it from GitHub when you can.</p>'
        . '<form method="post">' . loader_field($csrf) . '<input type="hidden" name="action" value="update">'
        . '<label><input type="checkbox" name="include_junk" value="1"> Also copy error logs and *.backup files from GitHub</label><br>'
        . '<label><input type="checkbox" name="delete_extra" value="1"> Remove server files that are not on GitHub</label><br>'
        . '<label><input type="checkbox" name="confirm" value="1"> I have a backup and want GitHub to replace the site files</label>'
        . '<div class="row"><button class="secondary" name="mode" value="preview" type="submit">Preview</button>'
        . '<button name="mode" value="apply" type="submit" onclick="return confirm(\'Replace site files with the GitHub version?\');">Update site</button></div>'
        . '</form></div>'
        . '<p class="muted">When you are finished, delete loader.php from the server. If you leave it on GitHub, a later update will put it back.</p>';
    loader_page('Site loader', $body);
}

loader_session();
if (isset($_GET['download'])) {
    loader_handle_download();
}
$pinState = loader_load_pin();
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    loader_handle_post($pinState);
}
loader_render($pinState);
