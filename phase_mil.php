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
define('PHASE_CACHE_TTL', 300);
define('PHASE_CACHE_FILE', __DIR__ . DIRECTORY_SEPARATOR . 'cache' . DIRECTORY_SEPARATOR . 'phase_mil_cache.json');
define('PHASE_CACHE_MAX_FILE_BYTES', 20971520);
define('PHASE_MAX_MATRICULE_ROWS', 4000);
define('PHASE_DEFAULT_PAGE_SIZE', 50);
define('PHASE_LOGIC_VERSION', '2026-04-15-v5-epm-bank');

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

function ensure_cache_dir() {
    $dir = dirname(PHASE_CACHE_FILE);
    if (!is_dir($dir)) {
        @mkdir($dir, 0777, true);
    }
}

function load_phase_cache($allow_stale = false) {
    $cache_key = 'phase_mil_cache_' . md5(DB_NAME);

    if (function_exists('apcu_fetch')) {
        $ok = false;
        $cached = apcu_fetch($cache_key, $ok);
        if ($ok && is_array($cached) && isset($cached['created_at'])) {
            $fresh = (time() - (int)$cached['created_at']) <= PHASE_CACHE_TTL;
            if ($allow_stale || $fresh) {
                return $cached;
            }
        }
    }

    if (!is_file(PHASE_CACHE_FILE)) {
        return null;
    }

    $file_size = @filesize(PHASE_CACHE_FILE);
    if ($file_size !== false && $file_size > PHASE_CACHE_MAX_FILE_BYTES) {
        return null;
    }

    $json = @file_get_contents(PHASE_CACHE_FILE);
    if ($json === false || $json === '') {
        return null;
    }

    $cached = json_decode($json, true);
    if (!is_array($cached) || !isset($cached['created_at'])) {
        return null;
    }

    $fresh = (time() - (int)$cached['created_at']) <= PHASE_CACHE_TTL;
    if (!$allow_stale && !$fresh) {
        return null;
    }

    if (function_exists('apcu_store')) {
        apcu_store($cache_key, $cached, PHASE_CACHE_TTL);
    }

    return $cached;
}

function save_phase_cache($payload) {
    if (function_exists('apcu_store')) {
        apcu_store('phase_mil_cache_' . md5(DB_NAME), $payload, PHASE_CACHE_TTL);
    }

    ensure_cache_dir();
    $json = json_encode($payload, JSON_UNESCAPED_UNICODE);
    if ($json !== false) {
        @file_put_contents(PHASE_CACHE_FILE, $json, LOCK_EX);
    }
}

function get_phase_tables($conn) {
    $sql = "SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = ? AND LOWER(TABLE_NAME) LIKE 'phase%' ORDER BY TABLE_NAME";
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
    foreach ($columns as $col) {
        if (strcasecmp((string)$col, 'matricule') === 0) {
            return $col;
        }
    }
    return null;
}

function detect_name_column($columns) {
    $priority = ['nom_mil', 'nom_prenom', 'nom_complet', 'noms', 'nom', 'name', 'full_name'];
    foreach ($priority as $candidate) {
        foreach ($columns as $col) {
            if (strcasecmp((string)$col, $candidate) === 0) {
                return $col;
            }
        }
    }

    foreach ($columns as $col) {
        $name = (string)$col;
        if ($name !== '' && preg_match('/nom|name/i', $name) && !preg_match('/banq|bank/i', $name)) {
            return $col;
        }
    }

    return null;
}

function detect_bank_column($columns) {
    $priority = ['intitule_banque', 'nom_banque', 'banque', 'bank_name', 'bank'];
    foreach ($priority as $candidate) {
        foreach ($columns as $col) {
            if (strcasecmp((string)$col, $candidate) === 0) {
                return $col;
            }
        }
    }
    foreach ($columns as $col) {
        if ((string)$col !== '' && preg_match('/banq|bank/i', (string)$col)) {
            return $col;
        }
    }
    return null;
}

function get_searchable_columns($columns) {
    $out = [];
    foreach ($columns as $col) {
        if (strcasecmp((string)$col, 'matricule') !== 0 && strcasecmp((string)$col, 'id') !== 0 && strcasecmp((string)$col, 'created_at') !== 0) {
            $out[] = $col;
        }
    }
    return $out;
}

function build_phase_cache_key($conn) {
    $sql = "SELECT TABLE_NAME, IFNULL(UNIX_TIMESTAMP(UPDATE_TIME), 0) AS ut, IFNULL(TABLE_ROWS, 0) AS tr FROM information_schema.TABLES WHERE TABLE_SCHEMA = ? AND LOWER(TABLE_NAME) LIKE 'phase%' ORDER BY TABLE_NAME";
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

    /* Inclure le timestamp de la derniere table EPM pour invalider le cache si l'EPM change */
    $epm_ut = 0;
    $epm_sql = "SELECT IFNULL(UNIX_TIMESTAMP(UPDATE_TIME), 0) AS ut
                FROM information_schema.TABLES
                WHERE TABLE_SCHEMA = ? AND LOWER(TABLE_NAME) LIKE 'epm%'
                ORDER BY UPDATE_TIME DESC LIMIT 1";
    $estmt = $conn->prepare($epm_sql);
    if ($estmt) {
        $estmt->bind_param('s', $schema);
        $estmt->execute();
        $eres = $estmt->get_result();
        if ($erow = $eres->fetch_assoc()) {
            $epm_ut = (int)$erow['ut'];
        }
        $estmt->close();
    }

    return sha1(implode(';', $parts) . '|epm:' . $epm_ut . '|' . PHASE_LOGIC_VERSION);
}

/**
 * Retourne le nom de la table EPM la plus recente (dernier mois).
 */
function get_latest_epm_table($conn): ?string {
    $sql = "SELECT TABLE_NAME FROM information_schema.TABLES
            WHERE TABLE_SCHEMA = ? AND LOWER(TABLE_NAME) LIKE 'epm%'
            ORDER BY TABLE_NAME";
    $stmt = $conn->prepare($sql);
    if (!$stmt) return null;
    $schema = DB_NAME;
    $stmt->bind_param('s', $schema);
    $stmt->execute();
    $result = $stmt->get_result();
    $tables = [];
    while ($row = $result->fetch_assoc()) {
        $name = (string)$row['TABLE_NAME'];
        $mi   = detect_month_from_table($name);
        $tables[] = ['name' => $name, 'mi' => $mi];
    }
    $stmt->close();
    if (empty($tables)) return null;
    usort($tables, static function ($a, $b) {
        $ay = (int)($a['mi']['year']  ?? 0); $am = (int)($a['mi']['month'] ?? 0);
        $by = (int)($b['mi']['year']  ?? 0); $bm = (int)($b['mi']['month'] ?? 0);
        if ($ay !== $by) return $ay - $by;
        return $am - $bm;
    });
    return end($tables)['name'] ?: null;
}

/**
 * Enrichit les lignes $rows avec la banque trouvee dans la derniere table EPM.
 * Ecrase banque_actuelle si le matricule est present dans l'EPM.
 */
function enrich_rows_with_epm_bank($conn, array &$rows): void {
    if (empty($rows)) return;
    $epm_table = get_latest_epm_table($conn);
    if (!$epm_table) return;
    $cols     = get_table_columns($conn, $epm_table);
    $mat_col  = detect_matricule_column($cols);
    $bank_col = detect_bank_column($cols);
    if (!$mat_col || !$bank_col) return;
    $matricules = array_values(array_unique(array_column($rows, 'matricule')));
    if (empty($matricules)) return;
    /* Batch par 500 pour ne pas saturer le prepare */
    $bank_map = [];
    foreach (array_chunk($matricules, 500) as $chunk) {
        $ph  = implode(',', array_fill(0, count($chunk), '?'));
        $sql = 'SELECT TRIM(CAST(' . quote_ident($mat_col)  . ' AS CHAR)) AS mat,'
             . ' MAX(NULLIF(TRIM(CAST(' . quote_ident($bank_col) . ' AS CHAR)), "")) AS banque'
             . ' FROM '   . quote_ident($epm_table)
             . ' WHERE TRIM(CAST(' . quote_ident($mat_col) . ' AS CHAR)) IN (' . $ph . ')'
             . ' GROUP BY TRIM(CAST(' . quote_ident($mat_col) . ' AS CHAR))';
        $stmt = $conn->prepare($sql);
        if (!$stmt) continue;
        $types = str_repeat('s', count($chunk));
        $stmt->bind_param($types, ...$chunk);
        $stmt->execute();
        $res = $stmt->get_result();
        while ($r = $res->fetch_assoc()) {
            $m = trim((string)($r['mat'] ?? ''));
            if ($m !== '') $bank_map[$m] = trim((string)($r['banque'] ?? ''));
        }
        $stmt->close();
    }
    foreach ($rows as &$row) {
        $m = (string)($row['matricule'] ?? '');
        if (isset($bank_map[$m])) {
            $row['banque_actuelle']  = $bank_map[$m];
            $row['banque_epm_label'] = $epm_table;
        }
    }
    unset($row);
}

function is_target_indicator($indicator, $target_patterns) {
    return in_array((string)$indicator, array_values($target_patterns), true);
}

function build_phase_stats_from_db($conn) {
    $phase_tables = get_phase_tables($conn);
    $stats = [];

    foreach ($phase_tables as $table_name) {
        $all_columns = get_table_columns($conn, $table_name);
        $stats[] = [
            'table' => $table_name,
            'month_info' => detect_month_from_table($table_name),
            'matricule_column' => detect_matricule_column($all_columns),
            'name_column' => detect_name_column($all_columns),
            'bank_column' => detect_bank_column($all_columns),
            'columns' => get_searchable_columns($all_columns)
        ];
    }

    usort($stats, static function($a, $b) {
        $ay = $a['month_info']['year'] ?? 0;
        $am = $a['month_info']['month'] ?? 0;
        $by = $b['month_info']['year'] ?? 0;
        $bm = $b['month_info']['month'] ?? 0;
        return ($ay * 100 + $am) <=> ($by * 100 + $bm);
    });

    return [$stats, $phase_tables];
}

function build_phase_matrix($conn, $stats, $target_patterns, $MONTH_LABELS_FR, $max_rows = PHASE_MAX_MATRICULE_ROWS) {
    $period_labels = [];
    $matrix = [];

    foreach ($stats as $table_stat) {
        $table_name = $table_stat['table'];
        $search_columns = $table_stat['columns'] ?? [];
        $matricule_col = $table_stat['matricule_column'] ?? null;
        $name_col = $table_stat['name_column'] ?? null;
        $bank_col = $table_stat['bank_column'] ?? null;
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
        if ($name_col) {
            $select_parts[] = 'MAX(NULLIF(TRIM(CAST(' . quote_ident($name_col) . ' AS CHAR)), "")) AS mil_name';
        }
        if ($bank_col) {
            $select_parts[] = 'MAX(NULLIF(TRIM(CAST(' . quote_ident($bank_col) . ' AS CHAR)), "")) AS banque';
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
        $result = $stmt->get_result();

        while ($row = $result->fetch_assoc()) {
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
                    'banques_timeline' => [],
                    'mil_name' => ''
                ];
            }

            $indicator = 'AUTRE';
            foreach (array_values($target_patterns) as $idx => $pattern) {
                if (!empty($row['p' . $idx])) {
                    $indicator = $pattern;
                    break;
                }
            }

            $matrix[$matricule]['timeline'][$period_label] = $indicator;
            $banque_val = $bank_col ? trim((string)($row['banque'] ?? '')) : '';
            $matrix[$matricule]['banques_timeline'][$period_label] = $banque_val;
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
        $observed = [];
        foreach ($period_labels as $pl) {
            $value = $data['timeline'][$pl] ?? '-';
            $timeline[$pl] = $value;
            if ($value !== '-') {
                $observed[] = ['period' => $pl, 'indicator' => $value];
            }
        }

        if (count($observed) === 0) {
            continue;
        }

        $initial = $observed[0]['indicator'];
        $current = $observed[count($observed) - 1]['indicator'];
        $first_unblock_period = null;
        for ($i = 1; $i < count($observed); $i++) {
            $prev = $observed[$i - 1]['indicator'];
            $now = $observed[$i]['indicator'];
            if (is_target_indicator($prev, $target_patterns) && !is_target_indicator($now, $target_patterns)) {
                $first_unblock_period = $observed[$i]['period'];
                break;
            }
        }

        $is_initial_blocked = is_target_indicator($initial, $target_patterns);
        $is_current_blocked = is_target_indicator($current, $target_patterns);
        $status = $is_current_blocked ? 'demeure_bloque' : 'debloque';

        $last_p = $observed[count($observed) - 1]['period'];
        $rows[] = [
            'matricule' => $matricule,
            'mil_name' => (string)($data['mil_name'] ?? ''),
            'indicator_initial' => $initial,
            'indicator_current' => $current,
            'initial_blocked' => $is_initial_blocked,
            'current_blocked' => $is_current_blocked,
            'status' => $status,
            'first_unblock_period' => $first_unblock_period,
            'last_period' => $last_p,
            'banque_actuelle' => ($data['banques_timeline'][$last_p] ?? ''),
            'banques' => $data['banques_timeline'] ?? [],
            'timeline' => $timeline
        ];
    }

    usort($rows, static function($a, $b) {
        if (($a['current_blocked'] ?? false) !== ($b['current_blocked'] ?? false)) {
            return ($a['current_blocked'] ?? false) ? -1 : 1;
        }
        return strnatcasecmp((string)$a['matricule'], (string)$b['matricule']);
    });

    return [
        'period_labels' => $period_labels,
        'rows' => $rows,
        'row_count' => count($rows)
    ];
}

$cache_used = false;
[$conn, $db_error] = db_connect();
$phase_tables = [];
$stats = [];
$background_refresh_needed = false;
$is_warmup_request = (($_GET['warmup'] ?? '0') === '1');

if ($_SERVER['REQUEST_METHOD'] === 'POST' && in_array(($_POST['action'] ?? ''), ['phase_mil_stats'], true)) {
    header('Content-Type: application/json');

    if (!$conn) {
        echo json_encode(['success' => false, 'message' => $db_error ?: 'Connexion BD indisponible.', 'rows' => []], JSON_UNESCAPED_UNICODE);
        exit;
    }

    $page = max(1, (int)($_POST['page'] ?? 1));
    $page_size = (int)($_POST['page_size'] ?? PHASE_DEFAULT_PAGE_SIZE);
    if ($page_size < 10) $page_size = 10;
    if ($page_size > 200) $page_size = 200;

    $phase_cache_key = build_phase_cache_key($conn);
    $cached = load_phase_cache(false);

    if (!$cached || ($cached['cache_key'] ?? '') !== $phase_cache_key || !is_array($cached['stats'] ?? null)) {
        list($fresh_stats, $fresh_phase_tables) = build_phase_stats_from_db($conn);
        $cached = [
            'created_at' => time(),
            'cache_key' => $phase_cache_key,
            'stats' => $fresh_stats,
            'phase_tables' => $fresh_phase_tables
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
        $matrix = build_phase_matrix($conn, $stats_source, $TARGET_PATTERNS, $MONTH_LABELS_FR);
        enrich_rows_with_epm_bank($conn, $matrix['rows']);
        $cached['matrix'] = $matrix;
    }

    $cached['cache_key'] = $phase_cache_key;
    $cached['created_at'] = time();
    save_phase_cache($cached);

    $all_rows = $matrix['rows'] ?? [];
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
    $phase_cache_key = build_phase_cache_key($conn);
    $cached = $force_refresh ? null : load_phase_cache(false);

    if (!$cached && !$force_refresh && !$is_warmup_request) {
        $cached = load_phase_cache(true);
        if ($cached) {
            $background_refresh_needed = true;
        }
    }

    if ($cached && ($cached['cache_key'] ?? '') === $phase_cache_key) {
        $stats = $cached['stats'] ?? [];
        $phase_tables = $cached['phase_tables'] ?? [];
        if (!is_array($cached['matrix'] ?? null) || !is_array($cached['matrix']['rows'] ?? null) || !is_array($cached['matrix']['period_labels'] ?? null)) {
            $cached['matrix'] = build_phase_matrix($conn, $stats, $TARGET_PATTERNS, $MONTH_LABELS_FR);
            enrich_rows_with_epm_bank($conn, $cached['matrix']['rows']);
            $cached['created_at'] = time();
            save_phase_cache($cached);
        }
        $cache_used = true;
    } else {
        list($stats, $phase_tables) = build_phase_stats_from_db($conn);
        $matrix = build_phase_matrix($conn, $stats, $TARGET_PATTERNS, $MONTH_LABELS_FR);
        enrich_rows_with_epm_bank($conn, $matrix['rows']);
        save_phase_cache([
            'created_at' => time(),
            'cache_key' => $phase_cache_key,
            'stats' => $stats,
            'phase_tables' => $phase_tables,
            'matrix' => $matrix
        ]);
    }
}

if ($is_warmup_request) {
    http_response_code(204);
    exit;
}
?>
<?php render_html_head('Module PHASE | Croisement Audit'); ?>

    <nav class="main-header navbar navbar-expand navbar-white navbar-light border-bottom-0">
        <ul class="navbar-nav">
            <li class="nav-item"><a class="nav-link" data-widget="pushmenu" href="#" role="button"><i class="fas fa-bars"></i></a></li>
            <li class="nav-item d-none d-sm-inline-block"><span class="nav-link font-weight-bold">Module PHASE</span></li>
        </ul>
        <ul class="navbar-nav ml-auto">
            <li class="nav-item"><span class="nav-link text-muted small"><i class="far fa-calendar-alt mr-1"></i><?php echo date('d/m/Y'); ?></span></li>
        </ul>
    </nav>

    <?php render_sidebar('phase'); ?>

    <div class="content-wrapper">
        <div class="content-header">
            <div class="container-fluid">
                <div class="row mb-2">
                    <div class="col-sm-8">
                        <h1 class="m-0">Suivi MIL - tables PHASE</h1>
                        <small class="text-muted">Statut de blocage actuel pour tous les matricules presents dans les tables PHASE</small>
                    </div>
                    <div class="col-sm-4">
                        <ol class="breadcrumb float-sm-right">
                            <li class="breadcrumb-item"><a href="index.php">Accueil</a></li>
                            <li class="breadcrumb-item active">Module PHASE</li>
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

                <?php if (count($phase_tables) === 0): ?>
                <div class="callout callout-warning">
                    <i class="fas fa-exclamation-circle mr-1"></i>Aucune table PHASE detectee (nom attendu : <code>phase...</code>).
                </div>
                <?php endif; ?>

                <div class="card card-outline card-secondary">
                    <div class="card-header">
                        <h3 class="card-title"><i class="fas fa-route mr-2"></i>Statut MIL sur PHASE</h3>
                        <div class="card-tools"><span class="badge badge-light">Tous les matricules avec statut bloque ou debloque</span></div>
                    </div>
                    <div class="card-body">
                        <div id="phaseStatus" class="small text-muted mb-2">Chargement automatique des donnees PHASE...</div>
                        <div class="table-responsive">
                            <table class="table table-sm table-bordered table-striped mb-0">
                                <thead id="phaseHead"></thead>
                                <tbody id="phaseTbody">
                                    <tr><td colspan="6" class="text-muted text-center">Aucun resultat pour le moment.</td></tr>
                                </tbody>
                            </table>
                        </div>
                        <div class="d-flex justify-content-between align-items-center mt-2">
                            <button class="btn btn-outline-secondary btn-sm" id="prevPhaseBtn" type="button">
                                <i class="fas fa-chevron-left mr-1"></i>Precedent
                            </button>
                            <span id="phasePageInfo" class="small text-muted">Page 0 / 0</span>
                            <button class="btn btn-outline-secondary btn-sm" id="nextPhaseBtn" type="button">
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
    const phaseHead = document.getElementById('phaseHead');
    const phaseTbody = document.getElementById('phaseTbody');
    const phaseStatus = document.getElementById('phaseStatus');
    const prevPhaseBtn = document.getElementById('prevPhaseBtn');
    const nextPhaseBtn = document.getElementById('nextPhaseBtn');
    const phasePageInfo = document.getElementById('phasePageInfo');
    let ctrl = null;
    let currentPage = 1;
    let totalPages = 1;
    const pageSize = 50;

    function escHtml(s) {
        return String(s === null || s === undefined ? '' : s).replace(/[&<>"']/g, function(c) {
            return {'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#039;'}[c];
        });
    }

    function renderHead(periodLabels) {
        const base = [
            '<th>Matricule</th>',
            '<th>Statut actuel</th>',
            '<th>Indicateur initial</th>',
            '<th>Indicateur actuel</th>',
            '<th>Premier mois debloque</th>',
            '<th>Dernier mois observe</th>'
        ];
        const periods = (periodLabels || []).map(function(p) {
            return '<th>' + escHtml(p) + '</th>';
        });
        phaseHead.innerHTML = '<tr>' + base.concat(periods).join('') + '</tr>';
    }

    function renderRows(rows, periodLabels) {
        phaseTbody.innerHTML = '';
        if (!Array.isArray(rows) || rows.length === 0) {
            const colspan = 5 + (periodLabels || []).length;
            phaseTbody.innerHTML = '<tr><td colspan="' + colspan + '" class="text-muted text-center">Aucune donnee correspondant au filtre metier.</td></tr>';
            return;
        }

        const frag = document.createDocumentFragment();
        rows.forEach(function(row) {
            const tr = document.createElement('tr');
            const blocked = row.status === 'demeure_bloque';
            const banqueActuelle = row.banque_actuelle ? escHtml(row.banque_actuelle) : '';
            const bankHint = banqueActuelle ? '<br><small class="text-muted"><i class="fas fa-university mr-1"></i>' + banqueActuelle + '</small>' : '';
            const cols = [
                '<td><strong>' + escHtml(row.matricule || '') + '</strong>' + (row.mil_name ? '<br><small class="text-muted">' + escHtml(row.mil_name) + '</small>' : '') + '</td>',
                '<td><span class="badge ' + (blocked ? 'badge-danger' : 'badge-success') + '">' + (blocked ? 'Demeure bloqué' : 'Debloqué') + '</span>' + bankHint + '</td>',
                '<td>' + escHtml(row.indicator_initial || '-') + '</td>',
                '<td><span class="badge ' + (blocked ? 'badge-danger' : 'badge-success') + '">' + escHtml(!blocked && row.indicator_current === 'AUTRE' ? 'Paye' : (row.indicator_current || '-')) + '</span>' + bankHint + '</td>',
                '<td>' + escHtml(row.first_unblock_period || '-') + '</td>',
                '<td>' + escHtml(row.last_period || '-') + '</td>'
            ];

            (periodLabels || []).forEach(function(p) {
                const value = (row.timeline && row.timeline[p]) ? row.timeline[p] : '-';
                const banque = (row.banques && row.banques[p]) ? row.banques[p] : '';
                let cls = 'small';
                let display;
                if (value !== '-' && value !== 'AUTRE') {
                    cls += ' text-danger font-weight-bold';
                    display = escHtml(value);
                } else if (value === 'AUTRE') {
                    cls += ' text-success';
                    display = 'Paye' + (banque ? '<br><small class="text-muted">' + escHtml(banque) + '</small>' : '');
                } else {
                    display = escHtml(value);
                }
                cols.push('<td class="' + cls + '">' + display + '</td>');
            });

            tr.innerHTML = cols.join('');
            frag.appendChild(tr);
        });
        phaseTbody.appendChild(frag);
    }

    async function loadPage(page) {
        if (ctrl) ctrl.abort();
        ctrl = new AbortController();

        phaseStatus.className = 'small text-muted mb-2';
        phaseStatus.textContent = 'Chargement des donnees PHASE...';

        try {
            const fd = new FormData();
            fd.append('action', 'phase_mil_stats');
            fd.append('page', String(page || 1));
            fd.append('page_size', String(pageSize));
            const res = await fetch('phase_mil.php', { method: 'POST', body: fd, signal: ctrl.signal });
            const json = await res.json();

            if (!json.success) {
                phaseStatus.className = 'small text-danger mb-2';
                phaseStatus.textContent = json.message || 'Erreur module PHASE.';
                renderHead([]);
                renderRows([], []);
                return;
            }

            currentPage = Number(json.page || 1);
            totalPages = Number(json.pages || 1);
            const periodLabels = json.period_labels || [];

            renderHead(periodLabels);
            renderRows(json.rows || [], periodLabels);

            prevPhaseBtn.disabled = currentPage <= 1;
            nextPhaseBtn.disabled = currentPage >= totalPages;
            phasePageInfo.textContent = 'Page ' + currentPage + ' / ' + totalPages;

            const dt = json.cached_at ? new Date(json.cached_at * 1000) : null;
            phaseStatus.className = 'small text-success mb-2';
            const epmLabel = (json.rows && json.rows.length > 0 && json.rows[0].banque_epm_label)
                ? ' | Banque EPM: ' + json.rows[0].banque_epm_label
                : '';
            phaseStatus.textContent = 'Resultats: ' + (json.rows || []).length + ' / ' + (json.total || 0)
                + (dt ? ' (cache: ' + dt.toLocaleString('fr-FR') + ')' : '') + epmLabel;
        } catch (e) {
            if (e && e.name === 'AbortError') return;
            phaseStatus.className = 'small text-danger mb-2';
            phaseStatus.textContent = 'Erreur reseau.';
            renderHead([]);
            renderRows([], []);
        }
    }

    prevPhaseBtn.addEventListener('click', function() {
        if (currentPage > 1) loadPage(currentPage - 1);
    });
    nextPhaseBtn.addEventListener('click', function() {
        if (currentPage < totalPages) loadPage(currentPage + 1);
    });

    loadPage(1);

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
    const refreshPhaseCache = function() {
        fetch('phase_mil.php?force=1&warmup=1', {
            method: 'GET',
            cache: 'no-store',
            keepalive: true
        }).catch(function() {});
    };
    if ('requestIdleCallback' in window) requestIdleCallback(refreshPhaseCache, {timeout: 1500});
    else setTimeout(refreshPhaseCache, 260);
    <?php endif; ?>
})();
</script>
<?php render_page_footer(); ?>
