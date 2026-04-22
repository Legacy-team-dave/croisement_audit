<?php
if (extension_loaded('zlib') && !ob_get_level()) {
    ob_start('ob_gzhandler');
}

header('Content-Type: application/json');

require_once __DIR__ . '/includes/config.php';
require_once __DIR__ . '/includes/db.php';
define('WARMUP_TTL', 180);
define('WARMUP_FILE', __DIR__ . DIRECTORY_SEPARATOR . 'cache' . DIRECTORY_SEPARATOR . 'warmup_cache.json');

function fire_and_forget_local_get($relative_path) {
    $host_header = $_SERVER['HTTP_HOST'] ?? '127.0.0.1';
    $host = preg_replace('/:\d+$/', '', $host_header);
    $https_enabled = !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off' && strtolower((string)$_SERVER['HTTPS']) !== 'off';
    $transport = $https_enabled ? 'ssl://' : '';
    $default_port = $https_enabled ? 443 : 80;
    $port = (int)($_SERVER['SERVER_PORT'] ?? $default_port);
    $base_dir = trim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '/')), '/');
    $path = '/' . ($base_dir !== '' ? $base_dir . '/' : '') . ltrim($relative_path, '/');

    $errno = 0;
    $errstr = '';
    $socket = @fsockopen($transport . $host, $port, $errno, $errstr, 0.35);
    if (!$socket) {
        return false;
    }

    stream_set_timeout($socket, 0, 200000);
    $request = "GET " . $path . " HTTP/1.1\r\n"
        . "Host: " . $host_header . "\r\n"
        . "Connection: Close\r\n\r\n";
    @fwrite($socket, $request);
    @fclose($socket);

    return true;
}

function ensure_cache_dir() {
    $dir = dirname(WARMUP_FILE);
    if (!is_dir($dir)) {
        @mkdir($dir, 0777, true);
    }
}

function warmup_load() {
    $key = 'project_warmup_' . md5(DB_NAME);

    if (function_exists('apcu_fetch')) {
        $ok = false;
        $cached = apcu_fetch($key, $ok);
        if ($ok && is_array($cached) && isset($cached['created_at'])) {
            return $cached;
        }
    }

    if (!is_file(WARMUP_FILE)) {
        return null;
    }

    $json = @file_get_contents(WARMUP_FILE);
    if ($json === false || $json === '') {
        return null;
    }

    $cached = json_decode($json, true);
    if (!is_array($cached) || !isset($cached['created_at'])) {
        return null;
    }

    return $cached;
}

function warmup_store($payload) {
    $key = 'project_warmup_' . md5(DB_NAME);
    if (function_exists('apcu_store')) {
        apcu_store($key, $payload, WARMUP_TTL);
    }

    ensure_cache_dir();
    $json = json_encode($payload, JSON_UNESCAPED_UNICODE);
    if ($json !== false) {
        @file_put_contents(WARMUP_FILE, $json, LOCK_EX);
    }
}

$action = $_POST['action'] ?? $_GET['action'] ?? '';
if ($action !== 'warmup') {
    echo json_encode(['success' => false, 'message' => 'Invalid action']);
    exit;
}

try {
    $previous_payload = warmup_load();
    $is_recent_warmup = is_array($previous_payload) && ((time() - (int)($previous_payload['created_at'] ?? 0)) <= WARMUP_TTL);

    [$conn, $conn_error] = db_connect();
    if (!$conn) {
        throw new Exception('DB connect error: ' . $conn_error);
    }

    $tables = [];
    $epm_tables = [];

    $sql = "SELECT TABLE_NAME, TABLE_ROWS FROM information_schema.TABLES WHERE TABLE_SCHEMA = ? ORDER BY TABLE_NAME ASC";
    $stmt = $conn->prepare($sql);
    if ($stmt) {
        $schema = DB_NAME;
        $stmt->bind_param('s', $schema);
        $stmt->execute();
        $res = $stmt->get_result();
        while ($row = $res->fetch_assoc()) {
            $name = (string)($row['TABLE_NAME'] ?? '');
            $item = [
                'name' => $name,
                'rows' => (int)($row['TABLE_ROWS'] ?? 0)
            ];
            $tables[] = $item;
            if (stripos($name, 'epm') === 0) {
                $epm_tables[] = $name;
            }
        }
        $stmt->close();
    }

    $warm_results = [];
    if (!$is_recent_warmup) {
        $warm_targets = [
            'statistiques_epm.php?warmup=1',
            'inspect_mil.php?warmup=1',
            'phase_mil.php?warmup=1'
        ];
        foreach ($warm_targets as $target) {
            $warm_results[$target] = fire_and_forget_local_get($target);
        }
    } else {
        $warm_results = (array)($previous_payload['warmup_targets'] ?? []);
    }

    $payload = [
        'created_at' => time(),
        'tables' => $tables,
        'epm_tables' => $epm_tables,
        'warmup_targets' => $warm_results
    ];

    warmup_store($payload);

    echo json_encode([
        'success' => true,
        'cached_at' => $payload['created_at'],
        'table_count' => count($tables),
        'epm_count' => count($epm_tables),
        'warmup_targets' => $warm_results
    ], JSON_UNESCAPED_UNICODE);
} catch (Exception $e) {
    echo json_encode(['success' => false, 'message' => $e->getMessage()], JSON_UNESCAPED_UNICODE);
}
