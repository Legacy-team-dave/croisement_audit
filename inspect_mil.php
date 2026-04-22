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
define('INSPECT_CACHE_TTL', 300);
define('INSPECT_CACHE_FILE', __DIR__ . DIRECTORY_SEPARATOR . 'cache' . DIRECTORY_SEPARATOR . 'inspect_mil_cache.json');
define('INSPECT_CACHE_MAX_FILE_BYTES', 16777216);
define('INSPECT_MAX_MATRICULE_ROWS', 2000);
define('INSPECT_DEFAULT_PAGE_SIZE', 50);
define('INSPECT_LOGIC_VERSION', '2026-04-13-v6-status-icons-and-name');

$TARGET_PATTERNS = [
    'MIL_BLOQUES_IG',
    'MIL_INACTIFS_INT_BLOQUES_IG',
    'MIL_INACTIFS_BLOQUES_IG'
];

$MONTH_LABELS_FR = [
    1  => 'Janvier',   2  => 'Fevrier',  3  => 'Mars',
    4  => 'Avril',     5  => 'Mai',      6  => 'Juin',
    7  => 'Juillet',   8  => 'Aout',     9  => 'Septembre',
    10 => 'Octobre',   11 => 'Novembre', 12 => 'Decembre'
];

$MONTH_NAME_MAP = [
    'septembre' => 9, 'october' => 10, 'november' => 11, 'december' => 12,
    'february' => 2, 'janvier' => 1, 'fevrier' => 2, 'juillet' => 7,
    'decembre' => 12, 'novembre' => 11, 'january' => 1, 'march' => 3,
    'august' => 8, 'octobre' => 10, 'april' => 4, 'aout' => 8,
    'juin' => 6, 'mars' => 3, 'july' => 7, 'june' => 6, 'mai' => 5,
    'may' => 5, 'jan' => 1, 'feb' => 2, 'mar' => 3, 'apr' => 4,
    'jun' => 6, 'jul' => 7, 'aug' => 8, 'sep' => 9, 'oct' => 10,
    'nov' => 11, 'dec' => 12, 'avr' => 4, 'fev' => 2, 'juil' => 7
];

function detect_month_from_table($name) {
    global $MONTH_NAME_MAP;
    $s = strtolower($name);
    $s = str_replace(
        ['e','e','e','e','a','a','o','u','u','i','i','c'],
        ['e','e','e','e','a','a','o','u','u','i','i','c'],
        $s
    );

    if (preg_match('/_(\d{4})_(\d{1,2})/', $s, $m)) {
        $month = (int)$m[2];
        if ($month >= 1 && $month <= 12) return ['year' => (int)$m[1], 'month' => $month];
    }
    if (preg_match('/_(\d{1,2})_(\d{4})/', $s, $m)) {
        $month = (int)$m[1];
        if ($month >= 1 && $month <= 12) return ['year' => (int)$m[2], 'month' => $month];
    }
    if (preg_match('/_(\d{4})(\d{2})(?:_|$)/', $s, $m)) {
        $month = (int)$m[2];
        if ($month >= 1 && $month <= 12) return ['year' => (int)$m[1], 'month' => $month];
    }

    $names = array_keys($MONTH_NAME_MAP);
    usort($names, static function($a, $b) { return strlen($b) - strlen($a); });
    foreach ($names as $mn) {
        if (strpos($s, $mn) !== false) {
            $month = $MONTH_NAME_MAP[$mn];
            $year = null;
            if (preg_match('/(\d{4})/', $s, $ym)) $year = (int)$ym[1];
            return ['year' => $year, 'month' => $month];
        }
    }

    return null;
}

function ensure_cache_dir() {
    $dir = dirname(INSPECT_CACHE_FILE);
    if (!is_dir($dir)) {
        @mkdir($dir, 0777, true);
    }
}

function load_inspect_cache($allow_stale = false) {
    $cache_key = 'inspect_mil_cache_' . md5(DB_NAME);

    if (function_exists('apcu_fetch')) {
        $ok = false;
        $cached = apcu_fetch($cache_key, $ok);
        if ($ok && is_array($cached) && isset($cached['created_at'])) {
            $fresh = (time() - (int)$cached['created_at']) <= INSPECT_CACHE_TTL;
            if ($allow_stale || $fresh) {
                return $cached;
            }
        }
    }

    if (!is_file(INSPECT_CACHE_FILE)) {
        return null;
    }

    $file_size = @filesize(INSPECT_CACHE_FILE);
    if ($file_size !== false && $file_size > INSPECT_CACHE_MAX_FILE_BYTES) {
        return null;
    }

    $json = @file_get_contents(INSPECT_CACHE_FILE);
    if ($json === false || $json === '') {
        return null;
    }

    $cached = json_decode($json, true);
    if (!is_array($cached) || !isset($cached['created_at'])) {
        return null;
    }

    $fresh = (time() - (int)$cached['created_at']) <= INSPECT_CACHE_TTL;
    if (!$allow_stale && !$fresh) {
        return null;
    }

    if (function_exists('apcu_store')) {
        apcu_store($cache_key, $cached, INSPECT_CACHE_TTL);
    }

    return $cached;
}

function save_inspect_cache($payload) {
    if (function_exists('apcu_store')) {
        apcu_store('inspect_mil_cache_' . md5(DB_NAME), $payload, INSPECT_CACHE_TTL);
    }

    ensure_cache_dir();
    $json = json_encode($payload, JSON_UNESCAPED_UNICODE);
    if ($json !== false) {
        @file_put_contents(INSPECT_CACHE_FILE, $json, LOCK_EX);
    }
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

function get_table_columns($conn, $table_name) {
    $sql = "SELECT COLUMN_NAME, DATA_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ? ORDER BY ORDINAL_POSITION";
    $stmt = $conn->prepare($sql);
    if (!$stmt) {
        return [];
    }

    $schema = DB_NAME;
    $stmt->bind_param('ss', $schema, $table_name);
    $stmt->execute();
    $result = $stmt->get_result();

    $rows = [];
    while ($row = $result->fetch_assoc()) {
        $rows[] = $row;
    }
    $stmt->close();

    return $rows;
}

function detect_matricule_column($columns) {
    foreach ($columns as $c) {
        $name = trim((string)($c['COLUMN_NAME'] ?? ''));
        if (strtolower($name) === 'matricule') {
            return $name;
        }
    }
    return null;
}

function detect_bank_column($columns) {
    $priority = ['intitule_banque', 'nom_banque', 'banque', 'bank_name', 'bank'];
    foreach ($priority as $candidate) {
        foreach ($columns as $c) {
            $name = trim((string)($c['COLUMN_NAME'] ?? ''));
            if (strcasecmp($name, $candidate) === 0) {
                return $name;
            }
        }
    }

    foreach ($columns as $c) {
        $name = trim((string)($c['COLUMN_NAME'] ?? ''));
        if ($name !== '' && preg_match('/banq|bank/i', $name)) {
            return $name;
        }
    }

    return null;
}

function detect_name_column($columns) {
    $priority = ['nom_mil', 'nom_prenom', 'nom_complet', 'noms', 'nom', 'name', 'full_name'];
    foreach ($priority as $candidate) {
        foreach ($columns as $c) {
            $name = trim((string)($c['COLUMN_NAME'] ?? ''));
            if (strcasecmp($name, $candidate) === 0) {
                return $name;
            }
        }
    }

    foreach ($columns as $c) {
        $name = trim((string)($c['COLUMN_NAME'] ?? ''));
        if ($name !== '' && preg_match('/nom|name/i', $name) && !preg_match('/banq|bank/i', $name)) {
            return $name;
        }
    }

    return null;
}

function get_searchable_columns_from_rows($rows) {
    $out = [];
    foreach ($rows as $r) {
        $name = (string)($r['COLUMN_NAME'] ?? '');
        if ($name === '') {
            continue;
        }
        if (strcasecmp($name, 'matricule') !== 0) {
            $out[] = $name;
        }
    }
    return $out;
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

    return sha1(implode(';', $parts) . '|' . INSPECT_LOGIC_VERSION);
}

function is_target_indicator($indicator, $target_patterns) {
    return in_array((string)$indicator, array_values($target_patterns), true);
}

function inspect_single_matricule($conn, $matricule, $stats, $target_patterns, $MONTH_LABELS_FR) {
    $periods = [];

    foreach ($stats as $table_stat) {
        $table_name = $table_stat['table'];
        $search_columns = $table_stat['columns'] ?? [];
        $matricule_col = $table_stat['matricule_column'] ?? null;
        $bank_col = $table_stat['bank_column'] ?? null;
        $name_col = $table_stat['name_column'] ?? null;

        if (!$matricule_col || count($search_columns) === 0) {
            continue;
        }

        $select_parts = ['COUNT(*) AS c'];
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
        if ($bank_col) {
            $select_parts[] = 'MAX(NULLIF(TRIM(CAST(' . quote_ident($bank_col) . ' AS CHAR)), "")) AS bank_label';
        }
        if ($name_col) {
            $select_parts[] = 'MAX(NULLIF(TRIM(CAST(' . quote_ident($name_col) . ' AS CHAR)), "")) AS mil_name';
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

        $indicator = 'PAYER';
        foreach (array_values($target_patterns) as $idx => $pattern) {
            if (!empty($row['p' . $idx])) {
                $indicator = $pattern;
                break;
            }
        }

        $periods[] = [
            'label' => build_period_label($table_stat['month_info'] ?? null, $table_name, $MONTH_LABELS_FR),
            'table' => $table_name,
            'indicator' => $indicator,
            'bank' => trim((string)($row['bank_label'] ?? '')),
            'name' => trim((string)($row['mil_name'] ?? ''))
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

    // Exclude matricules never matching any target indicator across all EPM periods.
    if (count($target_observed) === 0) {
        return null;
    }

    $initial = $target_observed[0]['indicator'];
    $latest = $periods[count($periods) - 1];
    $current = $latest['indicator'];
    $initial_bank = trim((string)($target_observed[0]['bank'] ?? ''));
    $current_bank = trim((string)($latest['bank'] ?? ''));
    $mil_name = '';
    foreach ($periods as $period) {
        $candidate_name = trim((string)($period['name'] ?? ''));
        if ($candidate_name !== '') {
            $mil_name = $candidate_name;
            break;
        }
    }
    $status = is_target_indicator($current, $target_patterns) ? 'bloque' : 'debloque';
    $change_month = null;

    for ($i = 1; $i < count($target_observed); $i++) {
        if ($target_observed[$i]['indicator'] !== $initial) {
            $status = 'debloque';
            $change_month = $target_observed[$i]['label'];
            break;
        }
    }

    return [
        'matricule' => $matricule,
        'mil_name' => $mil_name,
        'status' => $status,
        'is_last_unblocked' => ($status === 'debloque'),
        'indicator_initial' => $initial,
        'indicator_current' => $current,
        'indicator_initial_bank' => $initial_bank,
        'indicator_current_bank' => $current_bank,
        'change_month' => $change_month,
        'periods' => $periods
    ];
}

function build_mil_evolution_matrix($conn, $stats, $target_patterns, $MONTH_LABELS_FR, $max_rows = INSPECT_MAX_MATRICULE_ROWS) {
    $period_labels = [];
    $matrix = [];

    foreach ($stats as $table_stat) {
        $table_name = $table_stat['table'];
        $search_columns = $table_stat['columns'] ?? [];
        $matricule_col = $table_stat['matricule_column'] ?? null;
        $bank_col = $table_stat['bank_column'] ?? null;
        $name_col = $table_stat['name_column'] ?? null;

        if (!$matricule_col || count($search_columns) === 0) {
            continue;
        }

        $period_label = build_period_label($table_stat['month_info'] ?? null, $table_name, $MONTH_LABELS_FR);
        $period_labels[] = $period_label;

        $select_parts = [
            'TRIM(CAST(' . quote_ident($matricule_col) . ' AS CHAR)) AS matricule'
        ];
        $params = [];

        foreach (array_values($target_patterns) as $idx => $pattern) {
            $or_parts = [];
            foreach ($search_columns as $column) {
                $or_parts[] = 'CAST(' . quote_ident($column) . ' AS CHAR) LIKE ?';
                $params[] = '%' . $pattern . '%';
            }
            $where_expr = count($or_parts) > 0 ? '(' . implode(' OR ', $or_parts) . ')' : '0';
            $select_parts[] = 'MAX(CASE WHEN ' . $where_expr . ' THEN 1 ELSE 0 END) AS p' . $idx;
        }
        if ($bank_col) {
            $select_parts[] = 'MAX(NULLIF(TRIM(CAST(' . quote_ident($bank_col) . ' AS CHAR)), "")) AS bank_label';
        }
        if ($name_col) {
            $select_parts[] = 'MAX(NULLIF(TRIM(CAST(' . quote_ident($name_col) . ' AS CHAR)), "")) AS mil_name';
        }

        $sql = 'SELECT ' . implode(', ', $select_parts)
            . ' FROM ' . quote_ident($table_name)
            . ' WHERE ' . quote_ident($matricule_col) . ' IS NOT NULL'
            . ' AND TRIM(CAST(' . quote_ident($matricule_col) . ' AS CHAR)) <> ""'
            . ' GROUP BY ' . quote_ident($matricule_col);

        $stmt = $conn->prepare($sql);
        if (!$stmt) {
            continue;
        }

        if (count($params) > 0) {
            $types = str_repeat('s', count($params));
            $stmt->bind_param($types, ...$params);
        }

        $stmt->execute();
        $res = $stmt->get_result();
        while ($row = $res->fetch_assoc()) {
            $matricule = trim((string)($row['matricule'] ?? ''));
            if ($matricule === '') {
                continue;
            }

            if (!isset($matrix[$matricule])) {
                if (count($matrix) >= $max_rows) {
                    continue;
                }
                $matrix[$matricule] = [
                    'matricule' => $matricule,
                    'timeline' => [],
                    'timeline_bank' => [],
                    'mil_name' => ''
                ];
            }

            $indicator = 'PAYER';
            foreach (array_values($target_patterns) as $idx => $pattern) {
                if (!empty($row['p' . $idx])) {
                    $indicator = $pattern;
                    break;
                }
            }

            $matrix[$matricule]['timeline'][$period_label] = $indicator;
            $matrix[$matricule]['timeline_bank'][$period_label] = trim((string)($row['bank_label'] ?? ''));
            $name_value = trim((string)($row['mil_name'] ?? ''));
            if ($name_value !== '' && $matrix[$matricule]['mil_name'] === '') {
                $matrix[$matricule]['mil_name'] = $name_value;
            }
        }
        $stmt->close();
    }

    $period_labels = array_values(array_unique($period_labels));
    $rows = [];

    foreach ($matrix as $matricule => $data) {
        $timeline = [];
        $timeline_bank = [];
        $observed = [];
        foreach ($period_labels as $pl) {
            $val = $data['timeline'][$pl] ?? '-';
            $timeline[$pl] = $val;
            $bank_val = $data['timeline_bank'][$pl] ?? '';
            $timeline_bank[$pl] = $bank_val;
            if ($val !== '-') {
                $observed[] = ['period' => $pl, 'indicator' => $val, 'bank' => $bank_val];
            }
        }

        if (count($observed) === 0) {
            continue;
        }

        $target_observed = [];
        foreach ($observed as $obs) {
            if (is_target_indicator($obs['indicator'] ?? '', $target_patterns)) {
                $target_observed[] = $obs;
            }
        }

        // Matricule out of audit scope when no target indicator is present.
        if (count($target_observed) === 0) {
            continue;
        }

        $initial = $target_observed[0]['indicator'];
        $latest = $observed[count($observed) - 1];
        $current = $latest['indicator'];
        $initial_bank = trim((string)($target_observed[0]['bank'] ?? ''));
        $current_bank = trim((string)($latest['bank'] ?? ''));
        $status = is_target_indicator($current, $target_patterns) ? 'bloque' : 'debloque';
        $change_month = null;
        for ($i = 1; $i < count($target_observed); $i++) {
            if ($target_observed[$i]['indicator'] !== $initial) {
                $status = 'debloque';
                $change_month = $target_observed[$i]['period'];
                break;
            }
        }

        $rows[] = [
            'matricule' => $matricule,
            'mil_name' => (string)($data['mil_name'] ?? ''),
            'status' => $status,
            'is_last_unblocked' => ($status === 'debloque'),
            'indicator_initial' => $initial,
            'indicator_current' => $current,
            'indicator_initial_bank' => $initial_bank,
            'indicator_current_bank' => $current_bank,
            'change_month' => $change_month,
            'timeline' => $timeline,
            'timeline_bank' => $timeline_bank
        ];
    }

    usort($rows, static function($a, $b) {
        if ($a['status'] !== $b['status']) {
            return $a['status'] === 'bloque' ? -1 : 1;
        }
        return strnatcasecmp((string)$a['matricule'], (string)$b['matricule']);
    });

    return [
        'period_labels' => $period_labels,
        'rows' => $rows,
        'row_count' => count($rows)
    ];
}

function build_inspect_stats_from_db($conn) {
    $epm_tables = get_epm_tables($conn);
    $stats = [];

    foreach ($epm_tables as $table_name) {
        $column_rows = get_table_columns($conn, $table_name);
        $search_columns = get_searchable_columns_from_rows($column_rows);
        $matricule_col = detect_matricule_column($column_rows);
        $bank_col = detect_bank_column($column_rows);
        $name_col = detect_name_column($column_rows);

        $stats[] = [
            'table' => $table_name,
            'month_info' => detect_month_from_table($table_name),
            'columns' => $search_columns,
            'matricule_column' => $matricule_col,
            'bank_column' => $bank_col,
            'name_column' => $name_col
        ];
    }

    usort($stats, static function($a, $b) {
        $ay = $a['month_info']['year']  ?? 0;
        $am = $a['month_info']['month'] ?? 0;
        $by = $b['month_info']['year']  ?? 0;
        $bm = $b['month_info']['month'] ?? 0;
        return ($ay * 100 + $am) <=> ($by * 100 + $bm);
    });

    return [$stats, $epm_tables];
}

$cache_used = false;
[$conn, $db_error] = db_connect();
$stats = [];
$epm_tables = [];
$background_refresh_needed = false;
$is_warmup_request = (($_GET['warmup'] ?? '0') === '1');

if ($_SERVER['REQUEST_METHOD'] === 'POST' && in_array(($_POST['action'] ?? ''), ['inspect_mil', 'inspect_mil_stats', 'inspect_mil_suggest'], true)) {
    header('Content-Type: application/json');

    if (!$conn) {
        echo json_encode(['success' => false, 'message' => $db_error ?: 'Connexion BD indisponible.', 'rows' => []], JSON_UNESCAPED_UNICODE);
        exit;
    }

    if (($_POST['action'] ?? '') === 'inspect_mil_suggest') {
        $q = trim((string)($_POST['q'] ?? ''));
        if ($q === '' || mb_strlen($q) < 1) {
            echo json_encode(['suggestions' => []], JSON_UNESCAPED_UNICODE);
            exit;
        }
        $q_lower = mb_strtolower($q);
        $epm_cache_key = build_epm_cache_key($conn);
        $cached_s = load_inspect_cache(true);
        if (!$cached_s || ($cached_s['cache_key'] ?? '') !== $epm_cache_key || !is_array($cached_s['matrix']['rows'] ?? null)) {
            list($fs, $ft) = build_inspect_stats_from_db($conn);
            $mx = build_mil_evolution_matrix($conn, $fs, $TARGET_PATTERNS, $MONTH_LABELS_FR);
            $cached_s = ['created_at' => time(), 'cache_key' => $epm_cache_key, 'stats' => $fs, 'epm_tables' => $ft, 'matrix' => $mx];
            save_inspect_cache($cached_s);
        }
        $suggest_rows = $cached_s['matrix']['rows'] ?? [];
        $suggestions = [];
        foreach ($suggest_rows as $row) {
            if (count($suggestions) >= 10) break;
            $mat  = (string)($row['matricule'] ?? '');
            $name = (string)($row['mil_name']  ?? '');
            if ($mat !== '' && (
                strpos(mb_strtolower($mat), $q_lower) !== false ||
                ($name !== '' && strpos(mb_strtolower($name), $q_lower) !== false)
            )) {
                $suggestions[] = ['matricule' => $mat, 'mil_name' => $name];
            }
        }
        echo json_encode(['suggestions' => $suggestions], JSON_UNESCAPED_UNICODE);
        exit;
    }

    $page = max(1, (int)($_POST['page'] ?? 1));
    $page_size = (int)($_POST['page_size'] ?? INSPECT_DEFAULT_PAGE_SIZE);
    if ($page_size < 10) {
        $page_size = 10;
    }
    if ($page_size > 200) {
        $page_size = 200;
    }

    $epm_cache_key = build_epm_cache_key($conn);
    $cached = load_inspect_cache(false);

    if (!$cached || ($cached['cache_key'] ?? '') !== $epm_cache_key || !is_array($cached['stats'] ?? null)) {
        list($fresh_stats, $fresh_epm_tables) = build_inspect_stats_from_db($conn);
        $cached = [
            'created_at' => time(),
            'cache_key' => $epm_cache_key,
            'stats' => $fresh_stats,
            'epm_tables' => $fresh_epm_tables
        ];
    }

    $stats_source = $cached['stats'] ?? [];
    if (count($stats_source) === 0) {
        echo json_encode([
            'success' => true,
            'rows' => [],
            'period_labels' => [],
            'total' => 0,
            'page' => 1,
            'pages' => 1,
            'cached_at' => (int)($cached['created_at'] ?? time())
        ], JSON_UNESCAPED_UNICODE);
        exit;
    }

    $matrix = $cached['matrix'] ?? null;
    if (!is_array($matrix) || !is_array($matrix['rows'] ?? null) || !is_array($matrix['period_labels'] ?? null)) {
        $matrix = build_mil_evolution_matrix($conn, $stats_source, $TARGET_PATTERNS, $MONTH_LABELS_FR);
        $cached['matrix'] = $matrix;
    }

    $cached['cache_key'] = $epm_cache_key;
    $cached['created_at'] = time();
    save_inspect_cache($cached);

    $all_rows = $matrix['rows'] ?? [];
    $search = trim((string)($_POST['search'] ?? ''));
    if ($search !== '') {
        $search_lower = mb_strtolower($search);
        $all_rows = array_values(array_filter($all_rows, function($row) use ($search_lower) {
            $mat_lower  = mb_strtolower((string)($row['matricule'] ?? ''));
            $name_lower = mb_strtolower((string)($row['mil_name']  ?? ''));
            return strpos($mat_lower, $search_lower) !== false
                || strpos($name_lower, $search_lower) !== false;
        }));
    }
    $total = count($all_rows);
    $pages = max(1, (int)ceil($total / $page_size));
    if ($page > $pages) {
        $page = $pages;
    }
    $offset = ($page - 1) * $page_size;
    $rows = array_slice($all_rows, $offset, $page_size);

    echo json_encode([
        'success' => true,
        'rows' => $rows,
        'period_labels' => $matrix['period_labels'] ?? [],
        'total' => $total,
        'page' => $page,
        'pages' => $pages,
        'cached_at' => (int)($cached['created_at'] ?? 0)
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

if ($conn) {
    $force_refresh = (($_GET['force'] ?? '0') === '1');
    $epm_cache_key = build_epm_cache_key($conn);
    $cached = $force_refresh ? null : load_inspect_cache(false);

    if (!$cached && !$force_refresh && !$is_warmup_request) {
        $cached = load_inspect_cache(true);
        if ($cached) {
            $background_refresh_needed = true;
        }
    }

    if ($cached && ($cached['cache_key'] ?? '') === $epm_cache_key) {
        $stats = $cached['stats'] ?? [];
        $epm_tables = $cached['epm_tables'] ?? [];
        $cache_used = true;
    } else {
        list($stats, $epm_tables) = build_inspect_stats_from_db($conn);

        save_inspect_cache([
            'created_at' => time(),
            'cache_key' => $epm_cache_key,
            'stats' => $stats,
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
    'Inspect MIL | Croisement Audit',
    '        .status-col { width:60px; text-align:center; }'
); ?>

    <nav class="main-header navbar navbar-expand navbar-white navbar-light border-bottom-0">
        <ul class="navbar-nav">
            <li class="nav-item"><a class="nav-link" data-widget="pushmenu" href="#" role="button"><i class="fas fa-bars"></i></a></li>
            <li class="nav-item d-none d-sm-inline-block"><span class="nav-link font-weight-bold">Module Inspect MIL</span></li>
        </ul>
        <ul class="navbar-nav ml-auto">
            <li class="nav-item"><span class="nav-link text-muted small"><i class="far fa-calendar-alt mr-1"></i><?php echo date('d/m/Y'); ?></span></li>
        </ul>
    </nav>

    <?php render_sidebar('inspect'); ?>

    <div class="content-wrapper">
        <div class="content-header">
            <div class="container-fluid">
                <div class="row mb-2">
                    <div class="col-sm-7">
                        <h1 class="m-0">Inspect MIL par matricule</h1>
                        <small class="text-muted">Suivi des changements d'indicateur MIL dans le temps</small>
                    </div>
                    <div class="col-sm-5">
                        <ol class="breadcrumb float-sm-right">
                            <li class="breadcrumb-item"><a href="index.php">Accueil</a></li>
                            <li class="breadcrumb-item active">Inspect MIL</li>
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
                <span class="badge badge-success mb-3"><i class="fas fa-bolt mr-1"></i>Charge automatiquement depuis cache</span>
                <?php else: ?>
                <span class="badge badge-warning mb-3"><i class="fas fa-database mr-1"></i>Calcul automatique effectue</span>
                <?php endif; ?>

                <div class="card card-outline card-info">
                    <div class="card-header">
                        <h3 class="card-title"><i class="fas fa-search mr-2"></i>Module Inspect MIL</h3>
                        <div class="card-tools">
                            <span class="badge badge-light">Base matricule</span>
                        </div>
                    </div>
                    <div class="card-body">
                        <div class="mb-3" style="position:relative; max-width:460px;">
                            <div class="input-group">
                                <div class="input-group-prepend">
                                    <span class="input-group-text"><i class="fas fa-search"></i></span>
                                </div>
                                <input type="text" id="milSearchInput" class="form-control" placeholder="Rechercher par matricule ou nom..." autocomplete="off">
                                <div class="input-group-append">
                                    <button class="btn btn-outline-secondary" id="milSearchClear" type="button" title="Effacer la recherche"><i class="fas fa-times"></i></button>
                                </div>
                            </div>
                            <div id="milSuggestList" class="list-group shadow-sm" style="position:absolute;top:100%;left:0;right:0;z-index:200;display:none;max-height:250px;overflow-y:auto;border:1px solid #ced4da;border-radius:0 0 .25rem .25rem;background:#fff;"></div>
                        </div>
                        <div id="inspectStatus" class="small text-muted mb-2">Chargement automatique des statistiques d'evolution MIL...</div>
                        <div class="table-responsive">
                            <table class="table table-sm table-bordered table-striped mb-0">
                                <thead id="inspectHead"></thead>
                                <tbody id="inspectTbody">
                                    <tr><td colspan="6" class="text-muted text-center">Aucun resultat pour le moment.</td></tr>
                                </tbody>
                            </table>
                        </div>
                        <div class="d-flex justify-content-between align-items-center mt-2">
                            <button class="btn btn-outline-secondary btn-sm" id="prevInspectBtn" type="button">
                                <i class="fas fa-chevron-left mr-1"></i>Precedent
                            </button>
                            <span id="inspectPageInfo" class="small text-muted">Page 0 / 0</span>
                            <button class="btn btn-outline-secondary btn-sm" id="nextInspectBtn" type="button">
                                Suivant<i class="fas fa-chevron-right ml-1"></i>
                            </button>
                        </div>
                    </div>
                </div>

            </div>
        </section>
    </div>

    <footer class="main-footer">
        <strong>&copy; <?php echo date('Y'); ?> Croisement Audit.</strong>
        <div class="float-right d-none d-sm-inline-block"><b>v</b> 2.0</div>
    </footer>
</div>

<?php render_scripts_cdn(); ?>
<script>
(function() {
    const inspectHead = document.getElementById('inspectHead');
    const inspectTbody = document.getElementById('inspectTbody');
    const inspectStatus = document.getElementById('inspectStatus');
    const prevInspectBtn = document.getElementById('prevInspectBtn');
    const nextInspectBtn = document.getElementById('nextInspectBtn');
    const inspectPageInfo = document.getElementById('inspectPageInfo');
    let ctrl = null;
    let currentPage = 1;
    let totalPages = 1;
    const pageSize = 50;
    const milSearchInput  = document.getElementById('milSearchInput');
    const milSearchClear  = document.getElementById('milSearchClear');
    const milSuggestList  = document.getElementById('milSuggestList');
    let searchQuery  = '';
    let suggestCtrl  = null;
    let suggestTimer = null;

    function escHtml(s) {
        return String(s === null || s === undefined ? '' : s).replace(/[&<>"']/g, function(c) {
            return {'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#039;'}[c];
        });
    }

    function renderHead(periodLabels) {
        const base = [
            '<th>Matricule</th>',
            '<th class="status-col">Statut</th>',
            '<th>Indicateur MIL initial</th>',
            '<th>Indicateur MIL actuel</th>',
            '<th>Periode de changement</th>'
        ];
        const periods = (periodLabels || []).map(function(p) {
            return '<th>' + escHtml(p) + '</th>';
        });
        inspectHead.innerHTML = '<tr>' + base.concat(periods).join('') + '</tr>';
    }

    function renderRows(rows, periodLabels) {
        inspectTbody.innerHTML = '';
        if (!Array.isArray(rows) || rows.length === 0) {
            const colspan = 5 + (periodLabels || []).length;
            inspectTbody.innerHTML = '<tr><td colspan="' + colspan + '" class="text-muted text-center">Aucune donnee disponible.</td></tr>';
            return;
        }

        function renderIndicator(indicator, bank) {
            const text = escHtml(indicator || 'PAYER');
            const bankLabel = escHtml(bank || '');
            if ((indicator || 'PAYER') === 'PAYER' && bankLabel !== '') {
                return text + '<br><small class="text-muted">' + bankLabel + '</small>';
            }
            return text;
        }

        const frag = document.createDocumentFragment();
        rows.forEach(row => {
            const unblocked = !!row.is_last_unblocked;
            const tr = document.createElement('tr');
            const cols = [
                '<td><strong>' + escHtml(row.matricule || '') + '</strong>' + (row.mil_name ? '<br><small class="text-muted">' + escHtml(row.mil_name) + '</small>' : '') + '</td>',
                '<td class="status-col"><i class="fas ' + (unblocked ? 'fa-check-circle text-success' : 'fa-times-circle text-danger') + '" title="' + (unblocked ? 'Debloque au dernier mois' : 'Demeure bloque au dernier mois') + '"></i></td>',
                '<td>' + renderIndicator(row.indicator_initial || 'PAYER', row.indicator_initial_bank || '') + '</td>',
                '<td>' + renderIndicator(row.indicator_current || 'PAYER', row.indicator_current_bank || '') + '</td>',
                '<td>' + (row.change_month || '-') + '</td>'
            ];

            (periodLabels || []).forEach(function(p) {
                const value = (row.timeline && row.timeline[p]) ? row.timeline[p] : '-';
                const bank = (row.timeline_bank && row.timeline_bank[p]) ? row.timeline_bank[p] : '';
                cols.push('<td class="small">' + renderIndicator(value, bank) + '</td>');
            });

            tr.innerHTML = cols.join('');
            frag.appendChild(tr);
        });
        inspectTbody.appendChild(frag);
    }

    async function loadPage(page) {
        if (ctrl) ctrl.abort();
        ctrl = new AbortController();

        inspectStatus.className = 'small text-muted mb-2';
        inspectStatus.textContent = 'Chargement des statistiques MIL...';

        try {
            const fd = new FormData();
            fd.append('action', 'inspect_mil_stats');
            fd.append('page', String(page || 1));
            fd.append('page_size', String(pageSize));
            fd.append('search', searchQuery);
            const res = await fetch('inspect_mil.php', { method: 'POST', body: fd, signal: ctrl.signal });
            const json = await res.json();
            if (!json.success) {
                inspectStatus.className = 'small text-danger mb-2';
                inspectStatus.textContent = json.message || 'Erreur module Inspect MIL.';
                renderHead([]);
                renderRows([], []);
                return;
            }

            currentPage = Number(json.page || 1);
            totalPages = Number(json.pages || 1);
            const periodLabels = json.period_labels || [];

            renderHead(periodLabels);
            renderRows(json.rows || [], periodLabels);

            prevInspectBtn.disabled = currentPage <= 1;
            nextInspectBtn.disabled = currentPage >= totalPages;
            inspectPageInfo.textContent = 'Page ' + currentPage + ' / ' + totalPages;

            const dt = json.cached_at ? new Date(json.cached_at * 1000) : null;
            inspectStatus.className = 'small text-success mb-2';
            inspectStatus.textContent = 'Resultats: ' + (json.rows || []).length + ' / ' + (json.total || 0)
                + (searchQuery ? ' — filtre : « ' + searchQuery + ' »' : '')
                + (dt ? ' (cache: ' + dt.toLocaleString('fr-FR') + ')' : '');
        } catch (e) {
            if (e && e.name === 'AbortError') return;
            inspectStatus.className = 'small text-danger mb-2';
            inspectStatus.textContent = 'Erreur reseau.';
            renderHead([]);
            renderRows([], []);
        }
    }

    function hideSuggestions() {
        milSuggestList.style.display = 'none';
        milSuggestList.innerHTML = '';
    }

    async function loadSuggestions(q) {
        if (suggestCtrl) suggestCtrl.abort();
        suggestCtrl = new AbortController();
        const fd = new FormData();
        fd.append('action', 'inspect_mil_suggest');
        fd.append('q', q);
        try {
            const res  = await fetch('inspect_mil.php', { method: 'POST', body: fd, signal: suggestCtrl.signal });
            const json = await res.json();
            const sugg = json.suggestions || [];
            if (sugg.length === 0) { hideSuggestions(); return; }
            milSuggestList.innerHTML = sugg.map(function(s) {
                return '<a href="#" class="list-group-item list-group-item-action py-1 px-2 small suggest-item"'
                    + ' data-mat="'  + escHtml(s.matricule)  + '"'
                    + ' data-name="' + escHtml(s.mil_name || '') + '">'
                    + '<strong>' + escHtml(s.matricule) + '</strong>'
                    + (s.mil_name ? ' <span class="text-muted">' + escHtml(s.mil_name) + '</span>' : '')
                    + '</a>';
            }).join('');
            milSuggestList.style.display = 'block';
            milSuggestList.querySelectorAll('.suggest-item').forEach(function(el) {
                el.addEventListener('click', function(e) {
                    e.preventDefault();
                    milSearchInput.value = this.getAttribute('data-mat') || this.getAttribute('data-name') || '';
                    searchQuery = milSearchInput.value;
                    hideSuggestions();
                    loadPage(1);
                });
            });
        } catch (e) {
            if (e && e.name === 'AbortError') return;
        }
    }

    milSearchInput.addEventListener('input', function() {
        const q = this.value.trim();
        if (suggestTimer) clearTimeout(suggestTimer);
        if (q.length < 1) { hideSuggestions(); return; }
        suggestTimer = setTimeout(function() { loadSuggestions(q); }, 220);
    });

    milSearchInput.addEventListener('keydown', function(e) {
        if (e.key === 'Enter') {
            if (suggestTimer) clearTimeout(suggestTimer);
            searchQuery = this.value.trim();
            hideSuggestions();
            loadPage(1);
        } else if (e.key === 'Escape') {
            hideSuggestions();
        }
    });

    milSearchClear.addEventListener('click', function() {
        milSearchInput.value = '';
        searchQuery = '';
        hideSuggestions();
        loadPage(1);
    });

    document.addEventListener('click', function(e) {
        if (milSearchInput && !milSearchInput.contains(e.target) &&
            milSuggestList  && !milSuggestList.contains(e.target)) {
            hideSuggestions();
        }
    });

    prevInspectBtn.addEventListener('click', function() {
        if (currentPage > 1) loadPage(currentPage - 1);
    });
    nextInspectBtn.addEventListener('click', function() {
        if (currentPage < totalPages) loadPage(currentPage + 1);
    });

    loadPage(1);

    const warmupProject = () => {
        fetch('preload.php', {
            method:'POST',
            headers:{'Content-Type':'application/x-www-form-urlencoded'},
            body:'action=warmup',
            keepalive:true
        }).catch(() => {});
    };
    if ('requestIdleCallback' in window) requestIdleCallback(warmupProject, {timeout:1200});
    else setTimeout(warmupProject, 180);

    <?php if ($background_refresh_needed): ?>
    const refreshInspectCache = () => {
        fetch('inspect_mil.php?force=1&warmup=1', {
            method:'GET',
            cache:'no-store',
            keepalive:true
        }).catch(() => {});
    };
    if ('requestIdleCallback' in window) requestIdleCallback(refreshInspectCache, {timeout:1500});
    else setTimeout(refreshInspectCache, 260);
    <?php endif; ?>
})();
</script>
<?php render_page_footer(); ?>
