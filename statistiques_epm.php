<?php
if (extension_loaded('zlib') && !ob_get_level()) {
    ob_start('ob_gzhandler');
}

require_once __DIR__ . '/includes/config.php';
require_once __DIR__ . '/includes/db.php';
require_once __DIR__ . '/includes/helpers.php';
require_once __DIR__ . '/includes/html_head.php';
require_once __DIR__ . '/includes/html_sidebar.php';
require_once __DIR__ . '/includes/html_scripts.php';
define('STATS_CACHE_TTL', 300);
define('STATS_CACHE_FILE', __DIR__ . DIRECTORY_SEPARATOR . 'cache' . DIRECTORY_SEPARATOR . 'epm_stats_cache.json');
define('STATS_CACHE_MAX_FILE_BYTES', 33554432);
define('STATS_LOGIC_VERSION', '2026-04-13-v3-target-indicators-only');

$TARGET_PATTERNS = [
    'MIL_BLOQUES_IG',
    'MIL_INACTIFS_INT_BLOQUES_IG',
    'MIL_INACTIFS_BLOQUES_IG'
];

$MONTH_LABELS_FR = [
    1  => 'Janvier',   2  => 'Février',  3  => 'Mars',
    4  => 'Avril',     5  => 'Mai',       6  => 'Juin',
    7  => 'Juillet',   8  => 'Août',      9  => 'Septembre',
    10 => 'Octobre',   11 => 'Novembre',  12 => 'Décembre'
];

// Map of (accent-stripped) French & English month names → month number.
// Sorted longest-first so "novembre" matches before "nov", etc.
$MONTH_NAME_MAP = [
    'septembre' => 9, 'october'  => 10, 'november' => 11, 'december' => 12,
    'february'  => 2, 'janvier'  => 1,  'fevrier'  => 2,  'fevrier'  => 2,
    'juillet'   => 7, 'november' => 11, 'decembre' => 12, 'novembre' => 11,
    'january'   => 1, 'march'    => 3,  'august'   => 8,  'octobre'  => 10,
    'april'     => 4, 'aout'     => 8,  'juin'     => 6,  'mars'     => 3,
    'july'      => 7, 'june'     => 6,  'mai'      => 5,  'may'      => 5,
    'jan'       => 1, 'feb'      => 2,  'mar'      => 3,  'apr'      => 4,
    'jun'       => 6, 'jul'      => 7,  'aug'      => 8,  'sep'      => 9,
    'oct'       => 10,'nov'      => 11, 'dec'      => 12, 'avr'      => 4,
    'fev'       => 2, 'juil'     => 7
];

/**
 * Detect year and month from an EPM table name.
 * Handles patterns like: epm_decembre_2025, epm_2025_12, epm_12_2025, epm_202512
 * Returns ['year'=>int|null, 'month'=>int] or null if not detected.
 */
function detect_month_from_table($name) {
    global $MONTH_NAME_MAP;
    $s = strtolower($name);
    // Normalize accented chars: é→e, û→u, etc.
    $s = str_replace(
        ['é','è','ê','ë','à','â','ô','û','ù','î','ï','ç'],
        ['e','e','e','e','a','a','o','u','u','i','i','c'],
        $s
    );

    // Pattern 1: _YYYY_MM  (e.g. epm_2025_12)
    if (preg_match('/_(\d{4})_(\d{1,2})/', $s, $m)) {
        $month = (int)$m[2];
        if ($month >= 1 && $month <= 12) return ['year' => (int)$m[1], 'month' => $month];
    }
    // Pattern 2: _MM_YYYY  (e.g. epm_12_2025)
    if (preg_match('/_(\d{1,2})_(\d{4})/', $s, $m)) {
        $month = (int)$m[1];
        if ($month >= 1 && $month <= 12) return ['year' => (int)$m[2], 'month' => $month];
    }
    // Pattern 3: _YYYYMM   (e.g. epm_202512)
    if (preg_match('/_(\d{4})(\d{2})(?:_|$)/', $s, $m)) {
        $month = (int)$m[2];
        if ($month >= 1 && $month <= 12) return ['year' => (int)$m[1], 'month' => $month];
    }
    // Pattern 4: French/English month name anywhere in the name
    $names = array_keys($MONTH_NAME_MAP);
    usort($names, static function($a, $b) { return strlen($b) - strlen($a); });
    foreach ($names as $mn) {
        if (strpos($s, $mn) !== false) {
            $month = $MONTH_NAME_MAP[$mn];
            $year  = null;
            if (preg_match('/(\d{4})/', $s, $ym)) $year = (int)$ym[1];
            return ['year' => $year, 'month' => $month];
        }
    }
    return null;
}

[$conn, $db_error] = db_connect();
$stats = [];
$global_totals = array_fill_keys($TARGET_PATTERNS, 0);
$epm_tables = [];
$inspect_index = [];
$cache_used = false;
$background_refresh_needed = false;
$is_warmup_request = (($_GET['warmup'] ?? '0') === '1');

// ── AJAX: rename table ────────────────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && in_array(($_POST['action'] ?? ''), ['inspect_matricule', 'inspect_mil'], true)) {
    header('Content-Type: application/json');

    if (!$conn) {
        echo json_encode([
            'success' => false,
            'message' => $db_error ?: 'Connexion BD indisponible.',
            'rows' => []
        ], JSON_UNESCAPED_UNICODE);
        exit;
    }

    $q = trim((string)($_POST['q'] ?? ''));
    if ($q === '') {
        echo json_encode([
            'success' => true,
            'rows' => [],
            'cache_used' => true
        ], JSON_UNESCAPED_UNICODE);
        exit;
    }

    $cached = load_stats_cache(true);
    $stats_source = $cached['stats'] ?? [];
    if (!$cached || !is_array($stats_source) || count($stats_source) === 0) {
        echo json_encode([
            'success' => false,
            'message' => 'Aucune base statistique disponible. Lancez d\'abord l\'analyse.',
            'rows' => []
        ], JSON_UNESCAPED_UNICODE);
        exit;
    }

    $rows = [];
    $single = inspect_single_matricule($conn, $q, $stats_source, $TARGET_PATTERNS, $MONTH_LABELS_FR);
    if ($single) {
        $rows[] = $single;
    }

    echo json_encode([
        'success' => true,
        'rows' => $rows,
        'cached_at' => (int)($cached['created_at'] ?? 0),
        'cache_used' => true
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

// ── AJAX: rename table ────────────────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'rename_table') {
    header('Content-Type: application/json');
    if (!$conn) {
        echo json_encode(['success' => false, 'message' => $db_error]);
        exit;
    }

    $old_name = trim($_POST['old_name'] ?? '');
    $new_name = trim($_POST['new_name'] ?? '');

    // Validate names: alphanumeric + underscore only, reasonable length
    if (!preg_match('/^[a-zA-Z_][a-zA-Z0-9_]{0,63}$/', $old_name) ||
        !preg_match('/^[a-zA-Z_][a-zA-Z0-9_]{0,63}$/', $new_name)) {
        echo json_encode(['success' => false, 'message' => 'Nom invalide (alphanumériques et _ uniquement).']);
        exit;
    }

    // Verify the old table actually exists in our schema
    $chk = $conn->prepare(
        "SELECT COUNT(*) AS c FROM information_schema.TABLES WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ?"
    );
    $schema_chk = DB_NAME;
    $chk->bind_param('ss', $schema_chk, $old_name);
    $chk->execute();
    $chk_row = $chk->get_result()->fetch_assoc();
    $chk->close();

    if ((int)($chk_row['c'] ?? 0) === 0) {
        echo json_encode(['success' => false, 'message' => 'Table source introuvable.']);
        exit;
    }

    // Check destination name is not already taken
    $chk2 = $conn->prepare(
        "SELECT COUNT(*) AS c FROM information_schema.TABLES WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ?"
    );
    $chk2->bind_param('ss', $schema_chk, $new_name);
    $chk2->execute();
    $chk2_row = $chk2->get_result()->fetch_assoc();
    $chk2->close();

    if ((int)($chk2_row['c'] ?? 0) > 0) {
        echo json_encode(['success' => false, 'message' => 'Une table avec ce nom existe déjà.']);
        exit;
    }

    // DDL: RENAME TABLE (identifiers cannot be parameterized — use quote_ident for safety)
    $sql = 'RENAME TABLE `' . str_replace('`', '``', $old_name) . '` TO `' . str_replace('`', '``', $new_name) . '`';
    if ($conn->query($sql)) {
        echo json_encode(['success' => true, 'message' => 'Table renommée avec succès.']);
    } else {
        echo json_encode(['success' => false, 'message' => 'Erreur MySQL: ' . $conn->error]);
    }
    exit;
}
// ─────────────────────────────────────────────────────────────────────────────

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'get_table_breakdown') {
    header('Content-Type: application/json');

    if (!$conn) {
        echo json_encode(['success' => false, 'message' => $db_error ?: 'Connexion BD indisponible.'], JSON_UNESCAPED_UNICODE);
        exit;
    }

    $table_name = trim((string)($_POST['table_name'] ?? ''));
    if ($table_name === '' || !preg_match('/^[a-zA-Z0-9_]+$/', $table_name)) {
        echo json_encode(['success' => false, 'message' => 'Nom de table invalide.'], JSON_UNESCAPED_UNICODE);
        exit;
    }

    $cached = load_stats_cache(true);
    $stats_source = is_array($cached['stats'] ?? null) ? $cached['stats'] : [];
    $table_stat = null;
    foreach ($stats_source as $ts) {
        if (isset($ts['table']) && (string)$ts['table'] === $table_name) {
            $table_stat = $ts;
            break;
        }
    }

    if (!$table_stat) {
        echo json_encode(['success' => false, 'message' => 'Table introuvable dans le cache.'], JSON_UNESCAPED_UNICODE);
        exit;
    }

    echo json_encode([
        'success' => true,
        'table' => $table_name,
        'column_breakdown' => $table_stat['column_breakdown'] ?? []
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

function is_target_indicator($indicator, $target_patterns) {
    return in_array((string)$indicator, array_values($target_patterns), true);
}

function ensure_cache_dir() {
    $dir = dirname(STATS_CACHE_FILE);
    if (!is_dir($dir)) {
        @mkdir($dir, 0777, true);
    }
}

function load_stats_cache($allow_stale = false) {
    $cache_key = 'epm_stats_cache_' . md5(DB_NAME);

    if (function_exists('apcu_fetch')) {
        $ok = false;
        $cached = apcu_fetch($cache_key, $ok);
        if ($ok && is_array($cached) && isset($cached['created_at'])) {
            $fresh = (time() - (int)$cached['created_at']) <= STATS_CACHE_TTL;
            if ($allow_stale || $fresh) {
                return $cached;
            }
        }
    }

    if (!is_file(STATS_CACHE_FILE)) {
        return null;
    }

    $file_size = @filesize(STATS_CACHE_FILE);
    if ($file_size !== false && $file_size > STATS_CACHE_MAX_FILE_BYTES) {
        return null;
    }

    $json = @file_get_contents(STATS_CACHE_FILE);
    if ($json === false || $json === '') {
        return null;
    }

    $cached = json_decode($json, true);
    if (!is_array($cached) || !isset($cached['created_at'])) {
        return null;
    }

    $fresh = (time() - (int)$cached['created_at']) <= STATS_CACHE_TTL;
    if (!$allow_stale && !$fresh) {
        return null;
    }

    if (function_exists('apcu_store')) {
        apcu_store($cache_key, $cached, STATS_CACHE_TTL);
    }

    return $cached;
}

function save_stats_cache($payload) {
    if (function_exists('apcu_store')) {
        apcu_store('epm_stats_cache_' . md5(DB_NAME), $payload, STATS_CACHE_TTL);
    }

    // Avoid huge JSON encoding for file cache.
    $file_payload = $payload;
    unset($file_payload['inspect_index']);

    ensure_cache_dir();
    $json = json_encode($file_payload, JSON_UNESCAPED_UNICODE);
    if ($json !== false) {
        @file_put_contents(STATS_CACHE_FILE, $json, LOCK_EX);
    }
}

function build_epm_cache_key($conn) {
    $sql = "SELECT TABLE_NAME, IFNULL(UNIX_TIMESTAMP(UPDATE_TIME), 0) AS ut, IFNULL(TABLE_ROWS, 0) AS tr FROM information_schema.TABLES WHERE TABLE_SCHEMA = ? AND LOWER(TABLE_NAME) LIKE 'epm%' ORDER BY TABLE_NAME";
    $stmt = $conn->prepare($sql);
    if (!$stmt) {
        return '';
    }

    $schema = DB_NAME;
    $stmt->bind_param('s', $schema);
    $stmt->execute();
    $result = $stmt->get_result();

    $parts = [];
    while ($row = $result->fetch_assoc()) {
        $parts[] = $row['TABLE_NAME'] . '|' . (int)$row['ut'] . '|' . (int)$row['tr'];
    }
    $stmt->close();

    return sha1(implode(';', $parts) . '|' . STATS_LOGIC_VERSION);
}

function get_table_columns($conn, $table_name) {
    $sql = "SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ? ORDER BY ORDINAL_POSITION";
    $stmt = $conn->prepare($sql);
    if (!$stmt) {
        return [];
    }

    $schema = DB_NAME;
    $stmt->bind_param('ss', $schema, $table_name);
    $stmt->execute();
    $result = $stmt->get_result();

    $cols = [];
    while ($row = $result->fetch_assoc()) {
        $cols[] = $row['COLUMN_NAME'];
    }
    $stmt->close();

    return $cols;
}

function detect_matricule_column($columns) {
    if (count($columns) === 0) {
        return null;
    }

    foreach ($columns as $col) {
        if (strcasecmp($col, 'matricule') === 0) {
            return $col;
        }
    }

    return null;
}

function build_period_label($month_info, $table_name, $MONTH_LABELS_FR) {
    if (!$month_info) {
        return $table_name;
    }

    $lbl = ($MONTH_LABELS_FR[$month_info['month']] ?? ('M' . $month_info['month']));
    if (!empty($month_info['year'])) {
        $lbl .= ' ' . $month_info['year'];
    }

    return $lbl;
}

function extract_matricule_indicators_for_table($conn, $table_name, $matricule_col, $search_columns, $target_patterns) {
    if (!$matricule_col) {
        return [];
    }

    $select_parts = [
        'TRIM(CAST(' . quote_ident($matricule_col) . ' AS CHAR)) AS matricule'
    ];

    $params = [];
    foreach ($target_patterns as $idx => $pattern) {
        $or_parts = [];
        foreach ($search_columns as $column) {
            $or_parts[] = 'CAST(' . quote_ident($column) . ' AS CHAR) LIKE ?';
            $params[] = '%' . $pattern . '%';
        }
        $where_expr = count($or_parts) > 0 ? '(' . implode(' OR ', $or_parts) . ')' : '0';
        $select_parts[] = 'MAX(CASE WHEN ' . $where_expr . ' THEN 1 ELSE 0 END) AS p' . $idx;
    }

    $sql = 'SELECT ' . implode(', ', $select_parts)
        . ' FROM ' . quote_ident($table_name)
        . ' WHERE ' . quote_ident($matricule_col) . ' IS NOT NULL'
        . ' AND TRIM(CAST(' . quote_ident($matricule_col) . ' AS CHAR)) <> ""'
        . ' GROUP BY ' . quote_ident($matricule_col);

    $stmt = $conn->prepare($sql);
    if (!$stmt) {
        return [];
    }

    if (count($params) > 0) {
        $types = str_repeat('s', count($params));
        $stmt->bind_param($types, ...$params);
    }

    $stmt->execute();
    $result = $stmt->get_result();

    $rows = [];
    while ($row = $result->fetch_assoc()) {
        $matricule = trim((string)($row['matricule'] ?? ''));
        if ($matricule === '') {
            continue;
        }

        $indicator = 'AUCUN';
        foreach (array_values($target_patterns) as $idx => $pattern) {
            if (!empty($row['p' . $idx])) {
                $indicator = $pattern;
                break;
            }
        }

        $rows[$matricule] = $indicator;
    }

    $stmt->close();
    return $rows;
}

function inspect_single_matricule($conn, $matricule, $stats, $target_patterns, $MONTH_LABELS_FR) {
    $periods = [];

    foreach ($stats as $table_stat) {
        $table_name = $table_stat['table'];
        $search_columns = $table_stat['columns'] ?? [];
        $matricule_col = $table_stat['matricule_column'] ?? null;

        if (!$matricule_col || count($search_columns) === 0) {
            continue;
        }

        $select_parts = [
            'COUNT(*) AS c'
        ];
        $params = [$matricule];
        foreach (array_values($target_patterns) as $idx => $pattern) {
            $or_parts = [];
            foreach ($search_columns as $column) {
                $or_parts[] = 'CAST(' . quote_ident($column) . ' AS CHAR) LIKE ?';
                $params[] = '%' . $pattern . '%';
            }
            $where_expr = count($or_parts) > 0 ? '(' . implode(' OR ', $or_parts) . ')' : '0';
            $select_parts[] = 'MAX(CASE WHEN ' . $where_expr . ' THEN 1 ELSE 0 END) AS p' . $idx;
        }

        $sql = 'SELECT ' . implode(', ', $select_parts)
            . ' FROM ' . quote_ident($table_name)
            . ' WHERE TRIM(CAST(' . quote_ident($matricule_col) . ' AS CHAR)) = ?';

        $stmt = $conn->prepare($sql);
        if (!$stmt) {
            continue;
        }

        $types = str_repeat('s', count($params));
        $stmt->bind_param($types, ...$params);
        $stmt->execute();
        $res = $stmt->get_result();
        $row = $res ? $res->fetch_assoc() : null;
        $stmt->close();

        if (!$row || (int)($row['c'] ?? 0) === 0) {
            continue;
        }

        $indicator = 'AUCUN';
        foreach (array_values($target_patterns) as $idx => $pattern) {
            if (!empty($row['p' . $idx])) {
                $indicator = $pattern;
                break;
            }
        }

        $periods[] = [
            'label' => build_period_label($table_stat['month_info'] ?? null, $table_name, $MONTH_LABELS_FR),
            'table' => $table_name,
            'indicator' => $indicator
        ];
    }

    if (count($periods) === 0) {
        return null;
    }

    $target_observed = [];
    foreach ($periods as $period) {
        if (is_target_indicator($period['indicator'] ?? '', $target_patterns)) {
            $target_observed[] = $period;
        }
    }

    // Exclude matricules with no target indicator across all periods.
    if (count($target_observed) === 0) {
        return null;
    }

    $initial = $target_observed[0]['indicator'];
    $current = $target_observed[count($target_observed) - 1]['indicator'];
    $status = 'stable';
    $change_month = null;
    $change_table = null;

    for ($i = 1; $i < count($target_observed); $i++) {
        if ($target_observed[$i]['indicator'] !== $initial) {
            $status = 'debloque';
            $change_month = $target_observed[$i]['label'];
            $change_table = $target_observed[$i]['table'];
            break;
        }
    }

    return [
        'matricule' => $matricule,
        'status' => $status,
        'indicator_initial' => $initial,
        'indicator_current' => $current,
        'change_month' => $change_month,
        'change_table' => $change_table,
        'periods' => $periods
    ];
}

function get_epm_tables($conn) {
    $sql = "SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = ? AND LOWER(TABLE_NAME) LIKE 'epm%' ORDER BY TABLE_NAME";
    $stmt = $conn->prepare($sql);
    if (!$stmt) {
        return [];
    }

    $schema = DB_NAME;
    $stmt->bind_param('s', $schema);
    $stmt->execute();
    $result = $stmt->get_result();

    $tables = [];
    while ($row = $result->fetch_assoc()) {
        $tables[] = $row['TABLE_NAME'];
    }
    $stmt->close();

    return $tables;
}

function get_searchable_columns($conn, $table_name) {
    $sql = "SELECT COLUMN_NAME, DATA_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ? ORDER BY ORDINAL_POSITION";
    $stmt = $conn->prepare($sql);
    if (!$stmt) {
        return [];
    }

    $schema = DB_NAME;
    $stmt->bind_param('ss', $schema, $table_name);
    $stmt->execute();
    $result = $stmt->get_result();

    $columns = [];
    while ($row = $result->fetch_assoc()) {
        $column = $row['COLUMN_NAME'];
        if (strcasecmp($column, 'matricule') !== 0
            && strcasecmp($column, 'id') !== 0
            && strcasecmp($column, 'created_at') !== 0) {
            $columns[] = $column;
        }
    }
    $stmt->close();

    return $columns;
}

function get_table_row_count($conn, $table_name) {
    $sql = 'SELECT COUNT(*) AS c FROM ' . quote_ident($table_name);
    $result = $conn->query($sql);
    if (!$result) {
        return 0;
    }
    $row = $result->fetch_assoc();
    return (int) ($row['c'] ?? 0);
}

function count_pattern_in_table($conn, $table_name, $columns, $pattern) {
    if (count($columns) === 0) {
        return 0;
    }

    $parts = [];
    foreach ($columns as $column) {
        $parts[] = 'CAST(' . quote_ident($column) . ' AS CHAR) LIKE ?';
    }

    $sql = 'SELECT COUNT(*) AS c FROM ' . quote_ident($table_name) . ' WHERE ' . implode(' OR ', $parts);
    $stmt = $conn->prepare($sql);
    if (!$stmt) {
        return 0;
    }

    $types = str_repeat('s', count($columns));
    $value = '%' . $pattern . '%';
    $params = array_fill(0, count($columns), $value);

    $stmt->bind_param($types, ...$params);
    $stmt->execute();
    $result = $stmt->get_result();
    $row = $result ? $result->fetch_assoc() : ['c' => 0];
    $stmt->close();

    return (int) ($row['c'] ?? 0);
}

function count_pattern_by_column($conn, $table_name, $column, $pattern) {
    $sql = 'SELECT COUNT(*) AS c FROM ' . quote_ident($table_name) . ' WHERE CAST(' . quote_ident($column) . ' AS CHAR) LIKE ?';
    $stmt = $conn->prepare($sql);
    if (!$stmt) {
        return 0;
    }

    $value = '%' . $pattern . '%';
    $stmt->bind_param('s', $value);
    $stmt->execute();
    $result = $stmt->get_result();
    $row = $result ? $result->fetch_assoc() : ['c' => 0];
    $stmt->close();

    return (int) ($row['c'] ?? 0);
}

if ($conn) {
    $force_refresh = (($_GET['force'] ?? '0') === '1');
    $epm_cache_key = build_epm_cache_key($conn);
    $cached = $force_refresh ? null : load_stats_cache(false);

    if (!$cached && !$force_refresh && !$is_warmup_request) {
        $cached = load_stats_cache(true);
        if ($cached) {
            $background_refresh_needed = true;
        }
    }

    if ($cached && ($cached['cache_key'] ?? '') === $epm_cache_key) {
        $stats = $cached['stats'] ?? [];
        $global_totals = $cached['global_totals'] ?? $global_totals;
        $epm_tables = $cached['epm_tables'] ?? [];
        $inspect_index = [];
        $cache_used = true;
    } else {
        $epm_tables = get_epm_tables($conn);

        foreach ($epm_tables as $table_name) {
            $columns = get_searchable_columns($conn, $table_name);
            $all_columns = get_table_columns($conn, $table_name);
            $matricule_col = detect_matricule_column($all_columns);
            $table_total_rows = get_table_row_count($conn, $table_name);

            $table_stats = [
                'table'       => $table_name,
                'month_info'  => detect_month_from_table($table_name),
                'total_rows'  => $table_total_rows,
                'columns'     => $columns,
                'matricule_column' => $matricule_col,
                'pattern_totals'   => array_fill_keys($TARGET_PATTERNS, 0),
                'column_breakdown' => []
            ];

            foreach ($TARGET_PATTERNS as $pattern) {
                $count = count_pattern_in_table($conn, $table_name, $columns, $pattern);
                $table_stats['pattern_totals'][$pattern] = $count;
                $global_totals[$pattern] += $count;
            }

            foreach ($columns as $column) {
                $table_stats['column_breakdown'][$column] = [];
                foreach ($TARGET_PATTERNS as $pattern) {
                    $table_stats['column_breakdown'][$column][$pattern] = count_pattern_by_column($conn, $table_name, $column, $pattern);
                }
            }

            $stats[] = $table_stats;
        }

        // Sort tables chronologically by detected year + month
        usort($stats, static function($a, $b) {
            $ay = $a['month_info']['year']  ?? 0;
            $am = $a['month_info']['month'] ?? 0;
            $by = $b['month_info']['year']  ?? 0;
            $bm = $b['month_info']['month'] ?? 0;
            return ($ay * 100 + $am) <=> ($by * 100 + $bm);
        });

        // ── Build per-pattern comparative bar chart data (current vs previous month) ─
        $bar_chart_data = [];
        foreach ($TARGET_PATTERNS as $p) {
            $bar_labels   = [];
            $bar_current  = [];
            $bar_previous = [];
            foreach ($stats as $i => $ts) {
                $mi = $ts['month_info'];
                if ($mi) {
                    $lbl = ($MONTH_LABELS_FR[$mi['month']] ?? ('M'.$mi['month']));
                    if ($mi['year']) $lbl .= ' ' . $mi['year'];
                } else {
                    $lbl = $ts['table'];
                }
                $bar_labels[]   = $lbl;
                $bar_current[]  = (int)($ts['pattern_totals'][$p] ?? 0);
                $bar_previous[] = $i > 0 ? (int)($stats[$i - 1]['pattern_totals'][$p] ?? 0) : 0;
            }
            $bar_chart_data[$p] = [
                'labels'   => $bar_labels,
                'current'  => $bar_current,
                'previous' => $bar_previous
            ];
        }
        $bar_chart_json = json_encode($bar_chart_data, JSON_UNESCAPED_UNICODE);
        // ─────────────────────────────────────────────────────────────────────────

        save_stats_cache([
            'created_at' => time(),
            'cache_key' => $epm_cache_key,
            'stats' => $stats,
            'global_totals' => $global_totals,
            'epm_tables' => $epm_tables
        ]);
    }
}

if ($is_warmup_request) {
    http_response_code(204);
    exit;
}
?>
<?php render_html_head(
    'Statistiques EPM | Croisement Audit',
    "        .month-badge          { display:inline-block; padding:.15rem .6rem; border-radius:.25rem; font-size:.8rem; font-weight:700; }\n" .
    "        .month-badge.detected { background:#0f766e; color:#fff; }\n" .
    "        .month-badge.unknown  { background:#6b7280; color:#fff; }"
); ?>

    <!-- Navbar -->
    <nav class="main-header navbar navbar-expand navbar-white navbar-light border-bottom-0">
        <ul class="navbar-nav">
            <li class="nav-item"><a class="nav-link" data-widget="pushmenu" href="#" role="button"><i class="fas fa-bars"></i></a></li>
            <li class="nav-item d-none d-sm-inline-block"><span class="nav-link font-weight-bold">Statistiques EPM</span></li>
        </ul>
        <ul class="navbar-nav ml-auto">
            <li class="nav-item"><span class="nav-link text-muted small"><i class="far fa-calendar-alt mr-1"></i><?php echo date('d/m/Y'); ?></span></li>
        </ul>
    </nav>

    <?php render_sidebar('statistiques'); ?>
    </aside>

    <!-- Content Wrapper -->
    <div class="content-wrapper">
        <div class="content-header">
            <div class="container-fluid">
                <div class="row mb-2">
                    <div class="col-sm-7">
                        <h1 class="m-0">Statistiques EPM</h1>
                        <small class="text-muted">Tables <code>epm%</code> — MIL_BLOQUES_IG · MIL_INACTIFS_INT_BLOQUES_IG · MIL_INACTIFS_BLOQUES_IG</small>
                    </div>
                    <div class="col-sm-5">
                        <ol class="breadcrumb float-sm-right">
                            <li class="breadcrumb-item"><a href="index.php">Accueil</a></li>
                            <li class="breadcrumb-item active">Stats EPM</li>
                        </ol>
                    </div>
                </div>
            </div>
        </div>

        <section class="content">
            <div class="container-fluid">

                <?php if (!empty($db_error)): ?>
                <div class="alert alert-danger alert-dismissible fade show">
                    <button type="button" class="close" data-dismiss="alert">&times;</button>
                    <i class="icon fas fa-exclamation-triangle mr-1"></i><?php echo htmlspecialchars($db_error); ?>
                </div>
                <?php endif; ?>

                <?php if ($cache_used): ?>
                <span class="badge badge-success mb-3"><i class="fas fa-bolt mr-1"></i>Chargé automatiquement depuis cache</span>
                <?php else: ?>
                <span class="badge badge-warning mb-3"><i class="fas fa-database mr-1"></i>Calcul automatique effectué</span>
                <?php endif; ?>

                <?php if (count($epm_tables) === 0): ?>
                <div class="callout callout-warning">
                    <i class="fas fa-exclamation-circle mr-1"></i>Aucune table EPM détectée (nom attendu : <code>epm…</code>).
                </div>
                <?php else: ?>

                <!-- Global info-boxes -->
                <?php
                $INFO_BOX = [
                    'MIL_BLOQUES_IG'              => ['bg-danger',  'fa-ban'],
                    'MIL_INACTIFS_INT_BLOQUES_IG' => ['bg-warning', 'fa-pause-circle'],
                    'MIL_INACTIFS_BLOQUES_IG'     => ['bg-info',    'fa-times-circle'],
                ];
                ?>
                <div class="row">
                    <?php foreach ($global_totals as $pattern => $value):
                        [$bgcls, $icon] = $INFO_BOX[$pattern] ?? ['bg-secondary','fa-chart-bar']; ?>
                    <div class="col-md-4 col-sm-6 col-12">
                        <div class="info-box shadow">
                            <span class="info-box-icon <?php echo $bgcls; ?> elevation-1"><i class="fas <?php echo $icon; ?>"></i></span>
                            <div class="info-box-content">
                                <span class="info-box-text" style="font-size:.78rem;" title="<?php echo htmlspecialchars($pattern); ?>"><?php echo htmlspecialchars($pattern); ?></span>
                                <span class="info-box-number"><?php echo number_format((int)$value,0,',',' '); ?></span>
                                <div class="progress"><div class="progress-bar <?php echo $bgcls; ?>" style="width:100%"></div></div>
                                <span class="progress-description">lignes (total)</span>
                            </div>
                        </div>
                    </div>
                    <?php endforeach; ?>
                </div>

                <!-- Build chart JSON -->
                <?php
                $CHART_COLORS = [
                    'MIL_BLOQUES_IG'              => '#ef4444',
                    'MIL_INACTIFS_INT_BLOQUES_IG' => '#f59e0b',
                    'MIL_INACTIFS_BLOQUES_IG'     => '#3b82f6',
                ];
                $lc_labels = []; $lc_data = array_fill_keys($TARGET_PATTERNS, []);
                foreach ($stats as $ts) {
                    $mi  = $ts['month_info'];
                    $lbl = $mi ? (($MONTH_LABELS_FR[$mi['month']] ?? ('M'.$mi['month'])) . ($mi['year'] ? ' '.$mi['year'] : '')) : $ts['table'];
                    $lc_labels[] = $lbl;
                    foreach ($TARGET_PATTERNS as $p) {
                        $lc_data[$p][] = (int)($ts['pattern_totals'][$p] ?? 0);
                    }
                }
                $lc_datasets = [];
                foreach ($TARGET_PATTERNS as $p) {
                    $col = $CHART_COLORS[$p] ?? '#6b7280';
                    $lc_datasets[] = ['label'=>$p,'data'=>$lc_data[$p],'borderColor'=>$col,'backgroundColor'=>$col.'33','pointRadius'=>5,'pointHoverRadius'=>7,'tension'=>0.35,'fill'=>false];
                }
                $chart_json_inline = json_encode(['labels'=>$lc_labels,'datasets'=>$lc_datasets], JSON_UNESCAPED_UNICODE);

                $bar_data_inline = [];
                foreach ($TARGET_PATTERNS as $p) {
                    $bl = $bc = $bp = [];
                    foreach ($stats as $i => $ts) {
                        $mi  = $ts['month_info'];
                        $lbl = $mi ? (($MONTH_LABELS_FR[$mi['month']] ?? ('M'.$mi['month'])) . ($mi['year'] ? ' '.$mi['year'] : '')) : $ts['table'];
                        $bl[] = $lbl;
                        $bc[] = (int)($ts['pattern_totals'][$p] ?? 0);
                        $bp[] = $i > 0 ? (int)($stats[$i-1]['pattern_totals'][$p] ?? 0) : 0;
                    }
                    $bar_data_inline[$p] = ['labels'=>$bl,'current'=>$bc,'previous'=>$bp];
                }
                $bar_json_inline = json_encode($bar_data_inline, JSON_UNESCAPED_UNICODE);
                ?>

                <!-- Line chart -->
                <div class="card card-outline card-primary">
                    <div class="card-header">
                        <h3 class="card-title"><i class="fas fa-chart-line mr-2"></i>Évolution mensuelle des indicateurs</h3>
                        <div class="card-tools"><button type="button" class="btn btn-tool" data-card-widget="collapse"><i class="fas fa-minus"></i></button></div>
                    </div>
                    <div class="card-body"><div id="evolutionChart" style="height:360px;"></div></div>
                </div>

                <!-- Bar charts -->
                <div class="row">
                    <?php
                    $bar_colors = ['#ef4444','#f59e0b','#3b82f6'];
                    foreach ($TARGET_PATTERNS as $pidx => $p):
                        $bcol = $bar_colors[$pidx] ?? '#6b7280';
                    ?>
                    <div class="col-md-4 col-12">
                        <div class="card card-outline" style="border-top-color:<?php echo $bcol; ?>;">
                            <div class="card-header">
                                <h3 class="card-title" style="font-size:.83rem;word-break:break-all;"><?php echo htmlspecialchars($p); ?></h3>
                                <div class="card-tools">
                                    <small class="text-muted mr-1">vs mois précédent</small>
                                    <button type="button" class="btn btn-tool" data-card-widget="collapse"><i class="fas fa-minus"></i></button>
                                </div>
                            </div>
                            <div class="card-body"><div id="barChart<?php echo $pidx; ?>" style="height:240px;"></div></div>
                        </div>
                    </div>
                    <?php endforeach; ?>
                </div>

                <div class="callout callout-info">
                    <h5><i class="fas fa-user-check mr-1"></i>Module Inspect MIL</h5>
                    <p class="mb-2">Le suivi des matricules MIL est disponible sur une page dédiée.</p>
                    <a href="inspect_mil.php" class="btn btn-info btn-sm">
                        <i class="fas fa-external-link-alt mr-1"></i>Ouvrir la page Inspect MIL
                    </a>
                    <a href="phase_mil.php" class="btn btn-secondary btn-sm ml-1">
                        <i class="fas fa-route mr-1"></i>Ouvrir le module PHASE
                    </a>
                </div>

                <!-- Per-table breakdown -->
                <?php foreach ($stats as $table_stat):
                    $mi = $table_stat['month_info']; $month_lbl = null;
                    if ($mi) {
                        $month_lbl = ($MONTH_LABELS_FR[$mi['month']] ?? ('Mois '.$mi['month']));
                        if ($mi['year']) $month_lbl .= ' '.$mi['year'];
                    }
                    $safe_id = preg_replace('/[^a-zA-Z0-9]/', '_', $table_stat['table']);
                ?>
                <div class="card card-secondary card-outline collapsed-card">
                    <div class="card-header">
                        <h3 class="card-title">
                            <i class="fas fa-table mr-2"></i><?php echo htmlspecialchars($table_stat['table']); ?>
                            &nbsp;
                            <?php if ($mi): ?>
                            <span class="month-badge detected"><?php echo htmlspecialchars($month_lbl); ?></span>
                            <?php else: ?>
                            <span class="month-badge unknown">Mois non détecté</span>
                            <?php endif; ?>
                        </h3>
                        <div class="card-tools">
                            <span class="badge badge-secondary mr-2"><?php echo number_format((int)$table_stat['total_rows'],0,',',' '); ?> lignes</span>
                            <button class="btn btn-warning btn-xs mr-1"
                                onclick="openRenameModal('<?php echo htmlspecialchars(addslashes($table_stat['table']), ENT_QUOTES); ?>')"
                                title="Renommer cette table">
                                <i class="fas fa-edit"></i> Renommer
                            </button>
                            <button type="button" class="btn btn-tool" data-card-widget="collapse"><i class="fas fa-plus"></i></button>
                        </div>
                    </div>
                    <div class="card-body p-0">
                        <div class="table-responsive">
                            <table class="table table-bordered table-sm mb-0">
                                <thead class="thead-dark">
                                    <tr>
                                        <th>Indicateur</th>
                                        <?php foreach ($TARGET_PATTERNS as $pattern): ?>
                                        <th style="font-size:.78rem;"><?php echo htmlspecialchars($pattern); ?></th>
                                        <?php endforeach; ?>
                                    </tr>
                                </thead>
                                <tbody>
                                    <tr>
                                        <td class="text-muted small">Lignes contenant le motif</td>
                                        <?php foreach ($TARGET_PATTERNS as $pattern): ?>
                                        <td class="font-weight-bold"><?php echo number_format((int)$table_stat['pattern_totals'][$pattern],0,',',' '); ?></td>
                                        <?php endforeach; ?>
                                    </tr>
                                </tbody>
                            </table>
                        </div>
                        <div class="p-2">
                            <button class="btn btn-xs btn-outline-secondary" type="button"
                                data-toggle="collapse" data-target="#colDetail_<?php echo $safe_id; ?>" aria-expanded="false"
                                onclick="loadColumnBreakdown('<?php echo htmlspecialchars(addslashes($table_stat['table']), ENT_QUOTES); ?>', '<?php echo $safe_id; ?>')">
                                <i class="fas fa-columns mr-1"></i>Détail par colonne
                            </button>
                        </div>
                        <div class="collapse" id="colDetail_<?php echo $safe_id; ?>">
                            <div class="p-3 text-muted small" id="colDetailContent_<?php echo $safe_id; ?>">
                                Cliquez pour charger le détail par colonne.
                            </div>
                        </div>
                    </div>
                </div>
                <?php endforeach; ?>

                <?php endif; ?>

            </div>
        </section>
    </div><!-- /.content-wrapper -->

    <footer class="main-footer">
        <strong>&copy; <?php echo date('Y'); ?> Croisement Audit.</strong>
        <div class="float-right d-none d-sm-inline-block"><b>v</b> 2.0</div>
    </footer>
</div><!-- /wrapper -->

<!-- Bootstrap 4 Rename Modal -->
<div class="modal fade" id="renameModal" tabindex="-1" role="dialog" aria-labelledby="renameModalLabel" aria-hidden="true">
    <div class="modal-dialog" role="document">
        <div class="modal-content">
            <div class="modal-header bg-dark text-white">
                <h5 class="modal-title" id="renameModalLabel"><i class="fas fa-edit mr-2"></i>Renommer la table</h5>
                <button type="button" class="close text-white" data-dismiss="modal" aria-label="Fermer">&times;</button>
            </div>
            <div class="modal-body">
                <div class="form-group">
                    <label>Nom actuel</label>
                    <input type="text" id="renameOldInput" class="form-control" readonly>
                </div>
                <div class="form-group">
                    <label for="renameNewInput">Nouveau nom</label>
                    <input type="text" id="renameNewInput" class="form-control" placeholder="ex: epm_janvier_2026" maxlength="64">
                </div>
                <div id="renameMsg" class="d-none"></div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-default" data-dismiss="modal">Annuler</button>
                <button type="button" class="btn btn-primary" id="renameBtnConfirm" onclick="submitRename()">
                    <i class="fas fa-save mr-1"></i>Renommer
                </button>
            </div>
        </div>
    </div>
</div>

<?php render_scripts_cdn(); ?>
<script src="https://cdn.jsdelivr.net/npm/echarts@5.5.1/dist/echarts.min.js"></script>

<?php if (count($epm_tables) > 0): ?>
<script>
document.addEventListener('DOMContentLoaded', function() {

    const chartInstances = [];

    function formatNumberFR(value) {
        return Number(value || 0).toLocaleString('fr-FR');
    }

    function registerChart(instance) {
        if (instance) chartInstances.push(instance);
    }

    // Line chart (ECharts)
    const lineEl = document.getElementById('evolutionChart');
    const lineData = <?php echo $chart_json_inline; ?>;
    if (lineEl && lineData.labels.length) {
        const lineChart = echarts.init(lineEl, null, { renderer: 'canvas' });
        const lineSeries = lineData.datasets.map(ds => ({
            name: ds.label,
            type: 'line',
            smooth: true,
            showSymbol: true,
            symbolSize: 7,
            data: ds.data,
            lineStyle: { width: 2.5, color: ds.borderColor },
            itemStyle: { color: ds.borderColor },
            progressive: 500,
            progressiveThreshold: 1000,
            emphasis: { focus: 'series' }
        }));

        lineChart.setOption({
            animationDuration: 350,
            grid: { left: 56, right: 24, top: 56, bottom: 44 },
            tooltip: {
                trigger: 'axis',
                axisPointer: { type: 'line' },
                formatter: function(params) {
                    if (!params || !params.length) return '';
                    let out = params[0].axisValue + '<br>';
                    params.forEach(p => {
                        out += p.marker + ' ' + p.seriesName + ': ' + formatNumberFR(p.value) + ' lignes<br>';
                    });
                    return out;
                }
            },
            legend: { top: 10 },
            xAxis: {
                type: 'category',
                data: lineData.labels,
                axisLabel: { interval: 0, hideOverlap: true }
            },
            yAxis: {
                type: 'value',
                min: 0,
                axisLabel: { formatter: value => formatNumberFR(value) }
            },
            series: lineSeries
        }, { lazyUpdate: true });
        registerChart(lineChart);
    }

    // Bar charts (ECharts)
    const barData   = <?php echo $bar_json_inline; ?>;
    const patterns  = <?php echo json_encode(array_values($TARGET_PATTERNS)); ?>;
    const barColors = ['#ef4444','#f59e0b','#3b82f6'];
    const initBarCharts = function() {
        patterns.forEach(function(p, idx) {
            const d = barData[p], el = document.getElementById('barChart' + idx);
            if (!el || !d || !d.labels.length) return;
            const col = barColors[idx] || '#666';
            const barChart = echarts.init(el, null, { renderer: 'canvas' });

            barChart.setOption({
            animationDuration: 300,
            grid: { left: 48, right: 12, top: 34, bottom: 44 },
            tooltip: {
                trigger: 'axis',
                axisPointer: { type: 'shadow' },
                formatter: function(params) {
                    if (!params || params.length < 2) return '';
                    const prev = Number(params[0].value || 0);
                    const curr = Number(params[1].value || 0);
                    const diff = curr - prev;
                    const sign = diff >= 0 ? '+' : '';
                    const pct = prev > 0 ? ' (' + sign + Math.round((diff * 100) / prev) + '%)' : '';
                    return params[0].axisValue + '<br>' +
                        params[0].marker + ' Mois précédent: ' + formatNumberFR(prev) + '<br>' +
                        params[1].marker + ' Ce mois: ' + formatNumberFR(curr) + '<br>' +
                        'Variation: ' + sign + formatNumberFR(diff) + pct;
                }
            },
            legend: { bottom: 4, itemHeight: 9, textStyle: { fontSize: 10 } },
            xAxis: {
                type: 'category',
                data: d.labels,
                axisLabel: { interval: 0, hideOverlap: true }
            },
            yAxis: {
                type: 'value',
                min: 0,
                axisLabel: { formatter: value => formatNumberFR(value) }
            },
            series: [
                {
                    name: 'Mois précédent',
                    type: 'bar',
                    data: d.previous,
                    itemStyle: { color: col + '88' },
                    barGap: '20%',
                    progressive: 500,
                    progressiveThreshold: 1000
                },
                {
                    name: 'Ce mois',
                    type: 'bar',
                    data: d.current,
                    itemStyle: { color: col },
                    progressive: 500,
                    progressiveThreshold: 1000
                }
            ]
            }, { lazyUpdate: true });
            registerChart(barChart);
        });
    };
    if ('requestIdleCallback' in window) requestIdleCallback(initBarCharts, { timeout: 800 });
    else setTimeout(initBarCharts, 120);

    let resizeTimer = null;
    window.addEventListener('resize', function() {
        if (resizeTimer) clearTimeout(resizeTimer);
        resizeTimer = setTimeout(function() {
            chartInstances.forEach(function(instance) { instance.resize(); });
        }, 120);
    });

    const warmupProject = function() {
        fetch('preload.php', {
            method: 'POST',
            headers: {'Content-Type': 'application/x-www-form-urlencoded'},
            body: 'action=warmup',
            keepalive: true
        }).catch(function() {});
    };
    if ('requestIdleCallback' in window) requestIdleCallback(warmupProject, {timeout: 1200});
    else setTimeout(warmupProject, 180);

    <?php if ($background_refresh_needed): ?>
    const refreshStatsCache = function() {
        fetch('statistiques_epm.php?force=1&warmup=1', {
            method: 'GET',
            cache: 'no-store',
            keepalive: true
        }).catch(function() {});
    };
    if ('requestIdleCallback' in window) requestIdleCallback(refreshStatsCache, {timeout: 1500});
    else setTimeout(refreshStatsCache, 260);
    <?php endif; ?>

});

// Rename modal (Bootstrap 4 / jQuery)
function openRenameModal(tableName) {
    document.getElementById('renameOldInput').value = tableName;
    document.getElementById('renameNewInput').value = tableName;
    const msg = document.getElementById('renameMsg');
    msg.className = 'd-none'; msg.textContent = '';
    document.getElementById('renameBtnConfirm').disabled = false;
    $('#renameModal').modal('show');
    setTimeout(() => document.getElementById('renameNewInput').focus(), 300);
}

function loadColumnBreakdown(tableName, safeId) {
    const container = document.getElementById('colDetailContent_' + safeId);
    if (!container || container.getAttribute('data-loaded') === '1') {
        return;
    }

    const escHtml = function(s) {
        return String(s === null || s === undefined ? '' : s).replace(/[&<>"']/g, function(c) {
            return {'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#039;'}[c];
        });
    };

    container.innerHTML = '<i class="fas fa-spinner fa-spin mr-1"></i>Chargement du détail...';

    const fd = new FormData();
    fd.append('action', 'get_table_breakdown');
    fd.append('table_name', tableName);

    fetch('statistiques_epm.php', { method: 'POST', body: fd })
        .then(function(res) { return res.json(); })
        .then(function(json) {
            if (!json.success) {
                container.innerHTML = '<div class="alert alert-danger mb-0">' + escHtml(json.message || 'Erreur de chargement.') + '</div>';
                return;
            }

            const patterns = ['MIL_BLOQUES_IG', 'MIL_INACTIFS_INT_BLOQUES_IG', 'MIL_INACTIFS_BLOQUES_IG'];
            const rows = json.column_breakdown || {};
            const keys = Object.keys(rows);

            if (keys.length === 0) {
                container.innerHTML = '<div class="text-muted small">Aucun détail de colonne disponible.</div>';
                container.setAttribute('data-loaded', '1');
                return;
            }

            const thead = '<thead><tr><th>Colonne</th>' + patterns.map(function(p) {
                return '<th style="font-size:.78rem;">' + escHtml(p) + '</th>';
            }).join('') + '</tr></thead>';

            let tbody = '<tbody>';
            keys.forEach(function(col) {
                const counts = rows[col] || {};
                tbody += '<tr><td><code>' + escHtml(col) + '</code></td>' + patterns.map(function(p) {
                    return '<td>' + Number(counts[p] || 0).toLocaleString('fr-FR') + '</td>';
                }).join('') + '</tr>';
            });
            tbody += '</tbody>';

            container.innerHTML = '<div class="table-responsive"><table class="table table-sm table-bordered table-striped mb-0">' + thead + tbody + '</table></div>';
            container.setAttribute('data-loaded', '1');
        })
        .catch(function() {
            container.innerHTML = '<div class="alert alert-danger mb-0">Erreur réseau lors du chargement.</div>';
        });
}

async function submitRename() {
    const oldName = document.getElementById('renameOldInput').value.trim();
    const newName = document.getElementById('renameNewInput').value.trim();
    const msg = document.getElementById('renameMsg');
    const btn = document.getElementById('renameBtnConfirm');
    if (!newName) { msg.className='alert alert-warning'; msg.textContent='Veuillez saisir un nouveau nom.'; return; }
    if (!/^[a-zA-Z_][a-zA-Z0-9_]{0,63}$/.test(newName)) {
        msg.className='alert alert-warning'; msg.textContent='Nom invalide : alphanumériques et _ uniquement.'; return;
    }
    btn.disabled=true; msg.className='text-muted small'; msg.textContent='Traitement…';
    try {
        const fd = new FormData();
        fd.append('action','rename_table'); fd.append('old_name',oldName); fd.append('new_name',newName);
        const json = await (await fetch('statistiques_epm.php', {method:'POST',body:fd})).json();
        if (json.success) {
            msg.className='alert alert-success'; msg.textContent=json.message;
            setTimeout(() => { $('#renameModal').modal('hide'); location.href='statistiques_epm.php'; }, 1200);
        } else { msg.className='alert alert-danger'; msg.textContent=json.message; btn.disabled=false; }
    } catch(e) { msg.className='alert alert-danger'; msg.textContent='Erreur réseau.'; btn.disabled=false; }
}
</script>
<?php endif; ?>
<?php render_page_footer(); ?>
