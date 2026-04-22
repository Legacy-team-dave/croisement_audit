<?php
/**
 * Module Fraude Expert - Croisement Audit
 * Détections : paires 1 chiffre, similarité MIL/BEN, même nom MIL et même bénéficiaire, même bénéficiaire seul, groupes suspects.
 * Pagination par curseur – KPI mis à jour en direct – Lots de 1000
 */

ini_set('display_errors', 0);
ini_set('log_errors', 1);
ini_set('error_log', __DIR__ . '/cache/php_errors.log');
ini_set('memory_limit', '2048M');
ini_set('max_execution_time', 0);
set_time_limit(0);

if (ob_get_level()) ob_end_clean();
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['ajax']) && $_POST['ajax'] === 'analyze_stream') {
    // Pas de compression pour le streaming
} else {
    if (extension_loaded('zlib')) ob_start('ob_gzhandler');
    else ob_start();
}

require_once __DIR__ . '/includes/config.php';
require_once __DIR__ . '/includes/db.php';
require_once __DIR__ . '/includes/helpers.php';
require_once __DIR__ . '/includes/html_head.php';
require_once __DIR__ . '/includes/html_sidebar.php';
require_once __DIR__ . '/includes/html_scripts.php';

// Constantes
define('FRAUD_CACHE_TTL', 600);
define('FRAUD_CACHE_FILE', __DIR__ . '/cache/fraude_cache.json');
define('FRAUD_TABLES_CACHE_TTL', 600);
define('FRAUD_MAX_PAIRS', 5000);
define('FRAUD_MAX_NAMES', 5000);
define('FRAUD_MAX_SAME_MIL', 5000);
define('FRAUD_MAX_SAME_BEN', 5000);
define('FRAUD_BATCH_SIZE', 1000);
define('FRAUD_DEBUG_LOG', __DIR__ . '/cache/fraude_debug.log');

// Colonnes ciblées
define('COL_MATRICULE', 'matricule');
define('COL_MIL_NOM', 'nom_postnom');
define('COL_BEN_NOM', 'nom_postnom_bene');
define('COL_BANQUE', 'sigle_banque');

// Poids des critères
define('SCORE_MATRICULE_1_DIGIT', 40);
define('SCORE_NAME_SIMILARITY',   60);
define('SCORE_SAME_MILITARY_NAME', 100);
define('SCORE_SAME_BENEF_NAME',    100);

// Log debug
function fraud_log($msg) {
    file_put_contents(FRAUD_DEBUG_LOG, date('[Y-m-d H:i:s] ') . $msg . "\n", FILE_APPEND);
}

// Cache
function ensure_cache_dir() {
    $dir = dirname(FRAUD_CACHE_FILE);
    if (!is_dir($dir)) @mkdir($dir, 0777, true);
}
function load_fraud_cache() {
    if (!is_file(FRAUD_CACHE_FILE)) return [];
    $json = @file_get_contents(FRAUD_CACHE_FILE);
    if (!$json) return [];
    $arr = json_decode($json, true);
    return is_array($arr) ? $arr : [];
}
function save_fraud_cache($cache) {
    ensure_cache_dir();
    $json = json_encode($cache, JSON_UNESCAPED_UNICODE);
    if ($json !== false) @file_put_contents(FRAUD_CACHE_FILE, $json, LOCK_EX);
}

// Tables EPM
function get_epm_tables($conn) {
    $cacheFile = __DIR__ . '/cache/fraud_tables_cache.json';
    $cacheTtl  = FRAUD_TABLES_CACHE_TTL;
    if (isset($_GET['refresh'])) @unlink($cacheFile);
    if (is_file($cacheFile)) {
        $raw = @file_get_contents($cacheFile);
        if ($raw) {
            $entry = @json_decode($raw, true);
            if ($entry && isset($entry['ts'], $entry['tables']) && time() - $entry['ts'] <= $cacheTtl) {
                return $entry['tables'];
            }
        }
    }
    $tables = [];
    $res = $conn->query("SHOW TABLES FROM `" . DB_NAME . "` LIKE 'epm%'");
    if ($res) {
        while ($row = $res->fetch_row()) $tables[] = ['name' => $row[0], 'rows' => 0];
        $res->close();
    }
    if (empty($tables)) {
        $sql = "SELECT TABLE_NAME, IFNULL(TABLE_ROWS,0) AS tr FROM information_schema.TABLES WHERE TABLE_SCHEMA = ? AND LOWER(TABLE_NAME) LIKE 'epm%'";
        $stmt = $conn->prepare($sql);
        if ($stmt) {
            $schema = DB_NAME;
            $stmt->bind_param('s', $schema);
            $stmt->execute();
            $res = $stmt->get_result();
            while ($row = $res->fetch_assoc()) $tables[] = ['name' => $row['TABLE_NAME'], 'rows' => (int)($row['tr']??0)];
            $stmt->close();
        }
    }
    ensure_cache_dir();
    @file_put_contents($cacheFile, json_encode(['ts' => time(), 'tables' => $tables]));
    return $tables;
}

// Vérification colonnes
function check_required_columns($conn, $table) {
    $cols = [];
    $res = $conn->query("SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = '" . DB_NAME . "' AND TABLE_NAME = '$table'");
    while ($row = $res->fetch_assoc()) $cols[] = strtolower($row['COLUMN_NAME']);
    $required = [COL_MATRICULE, COL_MIL_NOM, COL_BEN_NOM];
    foreach ($required as $col) {
        if (!in_array(strtolower($col), $cols)) return false;
    }
    return true;
}

// Normalisation
function normalize($s) {
    $s = trim((string)$s);
    if ($s === '') return '';
    $s = iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $s);
    $s = strtoupper($s);
    $s = preg_replace('/[^A-Z0-9 ]+/', ' ', $s);
    return preg_replace('/\s+/', ' ', trim($s));
}

/**
 * Calcule toutes les statistiques à partir du tableau $records
 */
function compute_all_stats($records, $fullDetails = false) {
    $pairs = [];
    $nameMatches = [];
    $sameMilPairs = [];
    $sameBenPairs = [];
    $clusters = [];

    // 1. Paires à 1 chiffre (bucketing)
    $byLen = [];
    foreach (array_keys($records) as $m) {
        if (!ctype_digit((string)$m)) continue;
        $len = strlen((string)$m);
        $byLen[$len][] = (string)$m;
    }
    foreach ($byLen as $len => $mats) {
        $buckets = [];
        foreach ($mats as $mat) {
            for ($i = 0; $i < $len; $i++) {
                $pattern = substr($mat, 0, $i) . '*' . substr($mat, $i + 1);
                $buckets[$pattern][] = $mat;
            }
        }
        $seen = [];
        foreach ($buckets as $bucket) {
            $cnt = count($bucket);
            if ($cnt < 2) continue;
            for ($i = 0; $i < $cnt; $i++) {
                for ($j = $i+1; $j < $cnt; $j++) {
                    $a = $bucket[$i];
                    $b = $bucket[$j];
                    if ($a > $b) { $tmp = $a; $a = $b; $b = $tmp; }
                    $key = $a . '|' . $b;
                    if (isset($seen[$key])) continue;
                    $seen[$key] = true;

                    $recA = $records[$a];
                    $recB = $records[$b];
                    $bonus = 0;
                    if ($recA['mil_norm'] && $recA['mil_norm'] === $recB['mil_norm']) $bonus += 20;
                    if ($recA['ben_norm'] && $recA['ben_norm'] === $recB['ben_norm']) $bonus += 20;
                    $score = min(100, SCORE_MATRICULE_1_DIGIT + $bonus);

                    $pairs[] = [
                        'mat_a'   => $a,
                        'mat_b'   => $b,
                        'mil_a'   => $recA['mil_raw'],
                        'mil_b'   => $recB['mil_raw'],
                        'ben_a'   => $recA['ben_raw'],
                        'ben_b'   => $recB['ben_raw'],
                        'banque_a'=> $recA['banque'],
                        'banque_b'=> $recB['banque'],
                        'score'   => $score
                    ];
                    if (count($pairs) >= FRAUD_MAX_PAIRS) break 4;
                }
            }
        }
    }

    // 2. Similarité MIL / BEN
    foreach ($records as $rec) {
        $mil = $rec['mil_norm'];
        $ben = $rec['ben_norm'];
        if ($mil === '' || $ben === '') continue;
        $base = 0;
        if ($mil === $ben) $base = 100;
        elseif (strpos($mil, $ben) !== false || strpos($ben, $mil) !== false) $base = 80;
        else continue;
        $score = min(100, SCORE_NAME_SIMILARITY + ($base/100)*20);
        $nameMatches[] = [
            'matricule' => $rec['mat'],
            'mil_nom'   => $rec['mil_raw'],
            'ben_nom'   => $rec['ben_raw'],
            'banque'    => $rec['banque'],
            'score'     => $score
        ];
        if (count($nameMatches) >= FRAUD_MAX_NAMES) break;
    }

    // 3. Même nom militaire ET même bénéficiaire (matricules différents)
    // On regroupe d'abord par couple (mil_norm, ben_norm)
    $byMilBen = [];
    foreach ($records as $mat => $rec) {
        $milNorm = $rec['mil_norm'];
        $benNorm = $rec['ben_norm'];
        if ($milNorm === '' || $benNorm === '') continue;
        $key = $milNorm . '|' . $benNorm;
        $byMilBen[$key][] = $mat;
    }
    foreach ($byMilBen as $key => $mats) {
        $cnt = count($mats);
        if ($cnt < 2) continue;
        for ($i = 0; $i < $cnt; $i++) {
            for ($j = $i+1; $j < $cnt; $j++) {
                $a = $mats[$i];
                $b = $mats[$j];
                if ($a === $b) continue;
                if ($a > $b) { $tmp = $a; $a = $b; $b = $tmp; }
                $recA = $records[$a];
                $recB = $records[$b];
                $sameMilPairs[] = [
                    'mat_a'   => $a,
                    'mat_b'   => $b,
                    'mil_a'   => $recA['mil_raw'],
                    'mil_b'   => $recB['mil_raw'],
                    'ben_a'   => $recA['ben_raw'],
                    'ben_b'   => $recB['ben_raw'],
                    'banque_a'=> $recA['banque'],
                    'banque_b'=> $recB['banque'],
                    'score'   => SCORE_SAME_MILITARY_NAME
                ];
                if (count($sameMilPairs) >= FRAUD_MAX_SAME_MIL) break 3;
            }
        }
    }

    // 4. Même bénéficiaire (matricules avec noms militaires différents)
    $byBen = [];
    foreach ($records as $mat => $rec) {
        $benNorm = $rec['ben_norm'];
        if ($benNorm === '') continue;
        $byBen[$benNorm][] = $mat;
    }
    foreach ($byBen as $benNorm => $mats) {
        $cnt = count($mats);
        if ($cnt < 2) continue;
        // Vérifier qu'il y a au moins deux noms militaires différents
        $mils = [];
        foreach ($mats as $m) {
            $mils[$records[$m]['mil_norm']] = true;
        }
        if (count($mils) < 2) continue;
        for ($i = 0; $i < $cnt; $i++) {
            for ($j = $i+1; $j < $cnt; $j++) {
                $a = $mats[$i];
                $b = $mats[$j];
                if ($a === $b) continue;
                $recA = $records[$a];
                $recB = $records[$b];
                // On n'ajoute que si les noms militaires sont différents
                if ($recA['mil_norm'] === $recB['mil_norm']) continue;
                if ($a > $b) { $tmp = $a; $a = $b; $b = $tmp; }
                $sameBenPairs[] = [
                    'mat_a'   => $a,
                    'mat_b'   => $b,
                    'mil_a'   => $recA['mil_raw'],
                    'mil_b'   => $recB['mil_raw'],
                    'ben_a'   => $recA['ben_raw'],
                    'ben_b'   => $recB['ben_raw'],
                    'banque_a'=> $recA['banque'],
                    'banque_b'=> $recB['banque'],
                    'score'   => SCORE_SAME_BENEF_NAME
                ];
                if (count($sameBenPairs) >= FRAUD_MAX_SAME_BEN) break 3;
            }
        }
    }

    // 5. Groupes suspects (clusters) basés sur les paires à 1 chiffre
    $graph = [];
    foreach ($pairs as $p) {
        $graph[$p['mat_a']][$p['mat_b']] = true;
        $graph[$p['mat_b']][$p['mat_a']] = true;
    }
    $visited = [];
    foreach ($graph as $start => $neighbors) {
        if (isset($visited[$start])) continue;
        $stack = [$start];
        $comp = [];
        while ($stack) {
            $node = array_pop($stack);
            if (isset($visited[$node])) continue;
            $visited[$node] = true;
            $comp[] = $node;
            foreach ($graph[$node] as $neighbor => $_) {
                if (!isset($visited[$neighbor])) $stack[] = $neighbor;
            }
        }
        if (count($comp) >= 2) $clusters[] = ['matricules' => $comp, 'size' => count($comp)];
    }

    return [
        'scanned'       => count($records),
        'pairs'         => count($pairs),
        'names'         => count($nameMatches),
        'same_mil'      => count($sameMilPairs),
        'same_ben'      => count($sameBenPairs),
        'clusters'      => count($clusters),
        'pairs_data'    => $fullDetails ? $pairs : [],
        'names_data'    => $fullDetails ? $nameMatches : [],
        'same_mil_data' => $fullDetails ? $sameMilPairs : [],
        'same_ben_data' => $fullDetails ? $sameBenPairs : [],
        'clusters_data' => $fullDetails ? $clusters : []
    ];
}

// Analyse experte avec pagination par curseur
function expert_fraud_analysis($conn, $table_name, $progressCallback = null) {
    $table = sanitize_ident($table_name);
    if (!$table) return ['success' => false, 'message' => 'Table invalide'];

    if (!check_required_columns($conn, $table)) {
        return ['success' => false, 'message' => 'Colonnes "matricule", "nom_postnom" et "nom_postnom_bene" requises.'];
    }

    $hasBanque = false;
    $resCol = $conn->query("SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = '" . DB_NAME . "' AND TABLE_NAME = '$table' AND LOWER(COLUMN_NAME) = '" . COL_BANQUE . "'");
    if ($resCol && $resCol->num_rows > 0) $hasBanque = true;

    // Compter le total
    $countSql = "SELECT COUNT(*) AS total FROM $table WHERE " . COL_MATRICULE . " IS NOT NULL AND TRIM(CAST(" . COL_MATRICULE . " AS CHAR)) <> ''";
    $countRes = $conn->query($countSql);
    $totalRows = 0;
    if ($countRes) {
        $row = $countRes->fetch_assoc();
        $totalRows = (int)$row['total'];
        $countRes->close();
    }
    fraud_log("Début analyse table $table - total matricules: $totalRows");

    $records = [];
    $lastMat = '';
    $batchSize = FRAUD_BATCH_SIZE;
    $memoryPeak = 0;
    $iteration = 0;

    while (true) {
        $sql = "SELECT TRIM(CAST(" . COL_MATRICULE . " AS CHAR)) AS mat,
                       TRIM(CAST(" . COL_MIL_NOM . " AS CHAR)) AS mil_nom,
                       TRIM(CAST(" . COL_BEN_NOM . " AS CHAR)) AS ben_nom";
        if ($hasBanque) $sql .= ", TRIM(CAST(" . COL_BANQUE . " AS CHAR)) AS banque";
        else $sql .= ", '' AS banque";
        $sql .= " FROM $table
                  WHERE " . COL_MATRICULE . " IS NOT NULL AND TRIM(CAST(" . COL_MATRICULE . " AS CHAR)) <> ''";
        if ($lastMat !== '') {
            $sql .= " AND " . COL_MATRICULE . " > '" . $conn->real_escape_string($lastMat) . "'";
        }
        $sql .= " ORDER BY " . COL_MATRICULE . " ASC LIMIT $batchSize";

        $res = $conn->query($sql);
        if (!$res) {
            fraud_log("Erreur SQL: " . $conn->error);
            return ['success' => false, 'message' => 'Erreur SQL: ' . $conn->error];
        }

        $batchCount = 0;
        $newLastMat = $lastMat;
        while ($row = $res->fetch_assoc()) {
            $batchCount++;
            $m = $row['mat'];
            $records[$m] = [
                'mat'      => $m,
                'mil_raw'  => $row['mil_nom'],
                'ben_raw'  => $row['ben_nom'],
                'banque'   => $row['banque'] ?? '',
                'mil_norm' => normalize($row['mil_nom']),
                'ben_norm' => normalize($row['ben_nom']),
            ];
            $newLastMat = $m;
        }
        $res->close();

        if ($batchCount == 0) break;

        $lastMat = $newLastMat;
        $current = count($records);
        $memoryUsage = memory_get_usage(true) / 1024 / 1024;
        if ($memoryUsage > $memoryPeak) $memoryPeak = $memoryUsage;
        fraud_log("Lot $iteration : $batchCount lignes, curseur = $lastMat. Total mémoire: $current, mémoire: {$memoryUsage} Mo");

        // Calcul partiel
        $stats = compute_all_stats($records, false);

        if ($progressCallback) {
            call_user_func($progressCallback, $current, $totalRows, $stats);
        }

        $iteration++;
        if ($memoryUsage > 500) {
            fraud_log("ALERTE MEMOIRE > 500 Mo");
        }
    }

    fraud_log("Lecture terminée. Total: $current. Mémoire max: $memoryPeak Mo. Calcul final...");
    $finalStats = compute_all_stats($records, true);
    fraud_log("Calcul final OK. Paires: {$finalStats['pairs']}, Similarités: {$finalStats['names']}, Même MIL+BEN: {$finalStats['same_mil']}, Même BEN: {$finalStats['same_ben']}");

    return [
        'success' => true,
        'table'   => $table,
        'has_banque' => $hasBanque,
        'summary' => [
            'scanned'  => $finalStats['scanned'],
            'total_available' => $totalRows,
            'pairs'    => $finalStats['pairs'],
            'names'    => $finalStats['names'],
            'same_mil' => $finalStats['same_mil'],
            'same_ben' => $finalStats['same_ben'],
            'clusters' => $finalStats['clusters'],
        ],
        'pairs'         => $finalStats['pairs_data'],
        'name_matches'  => $finalStats['names_data'],
        'same_mil_pairs'=> $finalStats['same_mil_data'],
        'same_ben_pairs'=> $finalStats['same_ben_data'],
        'clusters'      => $finalStats['clusters_data'],
        'warning'       => null
    ];
}

// Envoi JSON
function send_json($data) {
    ob_clean();
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
    exit;
}

// Streaming progression + résultat final
function stream_analysis_response($conn, $table) {
    while (ob_get_level()) ob_end_clean();
    header('Content-Type: application/x-ndjson; charset=utf-8');
    header('Cache-Control: no-cache');
    header('X-Accel-Buffering: no');

    $progressCallback = function($current, $max, $stats) {
        $data = [
            'type' => 'progress',
            'current' => $current,
            'max' => $max,
            'percent' => $max > 0 ? round(($current / $max) * 100, 1) : 0,
            'stats' => [
                'scanned'  => $stats['scanned'],
                'pairs'    => $stats['pairs'],
                'names'    => $stats['names'],
                'same_mil' => $stats['same_mil'],
                'same_ben' => $stats['same_ben'],
                'clusters' => $stats['clusters']
            ]
        ];
        echo json_encode($data, JSON_UNESCAPED_UNICODE) . "\n";
        flush();
    };

    $result = expert_fraud_analysis($conn, $table, $progressCallback);
    echo json_encode(['type' => 'result', 'data' => $result], JSON_UNESCAPED_UNICODE) . "\n";
    flush();
    exit;
}

[$conn, $db_error] = db_connect();

set_error_handler(function($severity, $message, $file, $line) {
    throw new ErrorException($message, 0, $severity, $file, $line);
});
register_shutdown_function(function() {
    $error = error_get_last();
    if ($error && in_array($error['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR])) {
        ob_clean();
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['success' => false, 'message' => 'Erreur PHP: ' . $error['message']]);
        exit;
    }
});

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['ajax'])) {
    try {
        if (!$conn) send_json(['success' => false, 'message' => $db_error]);
        $action = $_POST['ajax'] ?? '';

        if ($action === 'get_tables') {
            $tables = get_epm_tables($conn);
            send_json(['success' => true, 'tables' => $tables, 'count' => count($tables)]);
        }

        if ($action === 'analyze_stream') {
            $table = sanitize_ident($_POST['table'] ?? '');
            if (!$table) throw new Exception('Table manquante');
            stream_analysis_response($conn, $table);
        }

        if ($action === 'analyze') {
            $table = sanitize_ident($_POST['table'] ?? '');
            if (!$table) throw new Exception('Table manquante');
            $cacheKey = "fraud_fast_" . DB_NAME . "_$table";
            $cache = load_fraud_cache();
            if (isset($cache[$cacheKey]) && time() - $cache[$cacheKey]['ts'] < FRAUD_CACHE_TTL) {
                send_json($cache[$cacheKey]['data']);
            }
            $result = expert_fraud_analysis($conn, $table);
            if ($result['success']) {
                $cache[$cacheKey] = ['ts' => time(), 'data' => $result];
                save_fraud_cache($cache);
            }
            send_json($result);
        }

        send_json(['success' => false, 'message' => 'Action inconnue']);
    } catch (Throwable $e) {
        send_json(['success' => false, 'message' => 'Exception: ' . $e->getMessage()]);
    }
}

// --- PARTIE HTML (6 cartes avec icônes, 5 onglets) ---
render_html_head('Module Fraude Expert | Croisement Audit',
    ".hero { border: 1px solid rgba(47,60,31,.25); background: linear-gradient(120deg, rgba(47,60,31,.92), rgba(108,122,58,.9)); color: #fff; border-radius: .55rem; }
    .score-high { background-color: #f8d7da; } .score-medium { background-color: #fff3cd; } .score-low { background-color: #d4edda; }
    .progress-wrapper { margin: 15px 0; }
    .kpi-card .icon { font-size: 2.5rem; opacity: 0.4; }");
?>
<nav class="main-header navbar navbar-expand navbar-white navbar-light border-bottom-0">
    <ul class="navbar-nav">
        <li class="nav-item"><a class="nav-link" data-widget="pushmenu" href="#"><i class="fas fa-bars"></i></a></li>
        <li class="nav-item"><span class="nav-link font-weight-bold">Module Fraude Expert</span></li>
    </ul>
    <ul class="navbar-nav ml-auto">
        <li class="nav-item"><span class="nav-link text-muted small"><i
                    class="far fa-calendar-alt mr-1"></i><?= date('d/m/Y') ?></span></li>
    </ul>
</nav>
<?php render_sidebar('fraude'); ?>
<div class="content-wrapper">
    <div class="content-header">
        <div class="container-fluid">
            <div class="row mb-2">
                <div class="col-sm-7">
                    <h1 class="m-0">Détection experte de fraudes</h1><small>Matricules proches & similarités
                        nom/postnom</small>
                </div>
                <div class="col-sm-5">
                    <ol class="breadcrumb float-sm-right">
                        <li class="breadcrumb-item"><a href="index.php">Accueil</a></li>
                        <li class="breadcrumb-item active">Fraude</li>
                    </ol>
                </div>
            </div>
        </div>
    </div>
    <section class="content">
        <div class="container-fluid">
            <?php if (!empty($db_error)): ?><div class="alert alert-danger"><?= htmlspecialchars($db_error) ?></div>
            <?php endif; ?>
            <div class="hero p-3 mb-3">
                <h4 class="mb-1">Analyse rapide (matricule, nom_postnom, nom_postnom_bene, sigle_banque)</h4>
            </div>
            <div class="card card-outline card-primary">
                <div class="card-header">
                    <h3 class="card-title"><i class="fas fa-sliders-h mr-2"></i>Paramètres</h3>
                </div>
                <div class="card-body">
                    <div class="row">
                        <div class="col-md-6"><label>Table EPM</label><select id="tableSelect"
                                class="form-control"></select></div>
                        <div class="col-md-6 d-flex align-items-end" style="gap:.5rem;">
                            <button id="runBtn" class="btn btn-danger flex-grow-1"><i
                                    class="fas fa-chart-bar mr-1"></i>Lancer l'analyse</button>
                            <button id="exportBtn" class="btn btn-success" disabled><i class="fas fa-file-csv"></i>
                                Exporter</button>
                        </div>
                    </div>
                    <div id="statusMsg" class="small text-muted mt-2">En attente...</div>
                    <div id="progressContainer" class="progress-wrapper" style="display: none;">
                        <div class="d-flex justify-content-between">
                            <span id="progressLabel">Lecture des matricules...</span>
                            <span id="progressCount">0 / 0</span>
                        </div>
                        <div class="progress">
                            <div id="progressBar" class="progress-bar progress-bar-striped progress-bar-animated"
                                role="progressbar" style="width: 0%"></div>
                        </div>
                    </div>
                </div>
            </div>
            <!-- 6 cartes KPI sur deux lignes (responsive) -->
            <div class="row">
                <div class="col-lg-2 col-md-4 col-sm-6 mb-3">
                    <div class="small-box bg-info">
                        <div class="inner">
                            <h3 id="kpiScanned">0</h3>
                            <p>Matricules scannés</p>
                        </div>
                        <div class="icon"><i class="fas fa-database"></i></div>
                    </div>
                </div>
                <div class="col-lg-2 col-md-4 col-sm-6 mb-3">
                    <div class="small-box bg-warning">
                        <div class="inner">
                            <h3 id="kpiPairs">0</h3>
                            <p>Paires 1 chiffre</p>
                        </div>
                        <div class="icon"><i class="fas fa-code-branch"></i></div>
                    </div>
                </div>
                <div class="col-lg-2 col-md-4 col-sm-6 mb-3">
                    <div class="small-box bg-primary">
                        <div class="inner">
                            <h3 id="kpiNames">0</h3>
                            <p>Similarités MIL/BEN</p>
                        </div>
                        <div class="icon"><i class="fas fa-user-check"></i></div>
                    </div>
                </div>
                <div class="col-lg-2 col-md-4 col-sm-6 mb-3">
                    <div class="small-box bg-success">
                        <div class="inner">
                            <h3 id="kpiSameMil">0</h3>
                            <p>Même nom MIL & BEN</p>
                        </div>
                        <div class="icon"><i class="fas fa-id-card"></i></div>
                    </div>
                </div>
                <div class="col-lg-2 col-md-4 col-sm-6 mb-3">
                    <div class="small-box bg-secondary">
                        <div class="inner">
                            <h3 id="kpiSameBen">0</h3>
                            <p>Même bénéficiaire</p>
                        </div>
                        <div class="icon"><i class="fas fa-user-friends"></i></div>
                    </div>
                </div>
                <div class="col-lg-2 col-md-4 col-sm-6 mb-3">
                    <div class="small-box bg-danger">
                        <div class="inner">
                            <h3 id="kpiGroups">0</h3>
                            <p>Groupes suspects</p>
                        </div>
                        <div class="icon"><i class="fas fa-users"></i></div>
                    </div>
                </div>
            </div>
            <div class="row mb-2">
                <div class="col-md-4">
                    <div class="input-group input-group-sm"><span class="input-group-text">Score min</span><input
                            type="number" id="minScoreFilter" class="form-control" min="0" max="100" value="0" step="5">
                    </div>
                </div>
                <div class="col-md-4"><input type="text" id="searchFilter" class="form-control form-control-sm"
                        placeholder="Rechercher matricule..."></div>
            </div>
            <!-- 5 onglets -->
            <ul class="nav nav-tabs">
                <li class="nav-item"><a class="nav-link active" data-toggle="tab" href="#pairs">Paires <span
                            class="badge badge-warning" id="badgePairs">0</span></a></li>
                <li class="nav-item"><a class="nav-link" data-toggle="tab" href="#names">Similarités <span
                            class="badge badge-primary" id="badgeNames">0</span></a></li>
                <li class="nav-item"><a class="nav-link" data-toggle="tab" href="#samemil">Même nom MIL & BEN <span
                            class="badge badge-success" id="badgeSameMil">0</span></a></li>
                <li class="nav-item"><a class="nav-link" data-toggle="tab" href="#sameben">Même bénéficiaire <span
                            class="badge badge-secondary" id="badgeSameBen">0</span></a></li>
                <li class="nav-item"><a class="nav-link" data-toggle="tab" href="#clusters">Groupes suspects <span
                            class="badge badge-danger" id="badgeClusters">0</span></a></li>
            </ul>
            <div class="tab-content card card-outline card-secondary border-top-0">
                <div class="tab-pane fade show active" id="pairs">
                    <div class="table-responsive">
                        <table class="table table-sm table-bordered table-hover">
                            <thead>
                                <tr>
                                    <th>Matricule A</th>
                                    <th>Matricule B</th>
                                    <th>Nom MIL A</th>
                                    <th>Nom MIL B</th>
                                    <th>BEN A</th>
                                    <th>BEN B</th>
                                    <th>Banque A</th>
                                    <th>Banque B</th>
                                    <th>Score</th>
                                </tr>
                            </thead>
                            <tbody id="pairsBody"></tbody>
                        </table>
                    </div>
                </div>
                <div class="tab-pane fade" id="names">
                    <div class="table-responsive">
                        <table class="table table-sm table-bordered">
                            <thead>
                                <tr>
                                    <th>Matricule</th>
                                    <th>Nom MIL</th>
                                    <th>Nom BEN</th>
                                    <th>Banque</th>
                                    <th>Score</th>
                                </tr>
                            </thead>
                            <tbody id="namesBody"></tbody>
                        </table>
                    </div>
                </div>
                <div class="tab-pane fade" id="samemil">
                    <div class="table-responsive">
                        <table class="table table-sm table-bordered">
                            <thead>
                                <tr>
                                    <th>Matricule A</th>
                                    <th>Matricule B</th>
                                    <th>Nom MIL A</th>
                                    <th>Nom MIL B</th>
                                    <th>BEN A</th>
                                    <th>BEN B</th>
                                    <th>Banque A</th>
                                    <th>Banque B</th>
                                    <th>Score</th>
                                </tr>
                            </thead>
                            <tbody id="sameMilBody"></tbody>
                        </table>
                    </div>
                </div>
                <div class="tab-pane fade" id="sameben">
                    <div class="table-responsive">
                        <table class="table table-sm table-bordered">
                            <thead>
                                <tr>
                                    <th>Matricule A</th>
                                    <th>Matricule B</th>
                                    <th>Nom MIL A</th>
                                    <th>Nom MIL B</th>
                                    <th>BEN A</th>
                                    <th>BEN B</th>
                                    <th>Banque A</th>
                                    <th>Banque B</th>
                                    <th>Score</th>
                                </tr>
                            </thead>
                            <tbody id="sameBenBody"></tbody>
                        </table>
                    </div>
                </div>
                <div class="tab-pane fade" id="clusters">
                    <div class="p-3">
                        <div id="clustersList" class="row"></div>
                    </div>
                </div>
            </div>
        </div>
    </section>
</div>
<footer class="main-footer"><strong>&copy; <?= date('Y') ?> Croisement Audit.</strong></footer>
</div>
<?php render_scripts_cdn(); ?>
<script>
document.addEventListener('DOMContentLoaded', function() {
    const tableSelect = document.getElementById('tableSelect');
    const runBtn = document.getElementById('runBtn');
    const exportBtn = document.getElementById('exportBtn');
    const statusMsg = document.getElementById('statusMsg');
    const progressContainer = document.getElementById('progressContainer');
    const progressLabel = document.getElementById('progressLabel');
    const progressCount = document.getElementById('progressCount');
    const progressBar = document.getElementById('progressBar');

    const kpiScanned = document.getElementById('kpiScanned');
    const kpiPairs = document.getElementById('kpiPairs');
    const kpiNames = document.getElementById('kpiNames');
    const kpiSameMil = document.getElementById('kpiSameMil');
    const kpiSameBen = document.getElementById('kpiSameBen');
    const kpiGroups = document.getElementById('kpiGroups');
    const badgePairs = document.getElementById('badgePairs');
    const badgeNames = document.getElementById('badgeNames');
    const badgeSameMil = document.getElementById('badgeSameMil');
    const badgeSameBen = document.getElementById('badgeSameBen');
    const badgeClusters = document.getElementById('badgeClusters');
    const pairsBody = document.getElementById('pairsBody');
    const namesBody = document.getElementById('namesBody');
    const sameMilBody = document.getElementById('sameMilBody');
    const sameBenBody = document.getElementById('sameBenBody');
    const clustersList = document.getElementById('clustersList');
    const minScoreFilter = document.getElementById('minScoreFilter');
    const searchFilter = document.getElementById('searchFilter');

    let currentData = {
        pairs: [],
        names: [],
        sameMil: [],
        sameBen: [],
        clusters: [],
        hasBanque: false
    };
    const fmt = n => Number(n || 0).toLocaleString('fr-FR');
    const esc = s => String(s || '').replace(/[&<>]/g, c => ({
        '&': '&amp;',
        '<': '&lt;',
        '>': '&gt;'
    })[c]);

    function getScoreClass(s) {
        return s >= 70 ? 'score-high' : s >= 40 ? 'score-medium' : 'score-low';
    }

    async function loadTables() {
        try {
            const fd = new FormData();
            fd.append('ajax', 'get_tables');
            const res = await fetch('fraude.php', {
                method: 'POST',
                body: fd
            });
            const json = await res.json();
            if (!json.success) throw new Error(json.message);
            tableSelect.innerHTML = '';
            json.tables.forEach(t => tableSelect.appendChild(new Option(t.name + ' (' + fmt(t.rows) + ')', t
                .name)));
            statusMsg.textContent = `${json.tables.length} table(s) EPM chargées.`;
        } catch (e) {
            statusMsg.innerHTML = `<span class="text-danger">Erreur: ${esc(e.message)}</span>`;
        }
    }

    async function runAnalysis() {
        const table = tableSelect.value;
        if (!table) {
            statusMsg.innerHTML = '<span class="text-warning">Veuillez sélectionner une table.</span>';
            return;
        }
        runBtn.disabled = true;
        exportBtn.disabled = true;
        statusMsg.innerHTML =
            '<span class="text-info"><i class="fas fa-spinner fa-spin"></i> Démarrage de l\'analyse...</span>';
        progressContainer.style.display = 'block';
        progressBar.style.width = '0%';
        progressCount.textContent = '0 / ?';
        progressLabel.textContent = 'Comptage des matricules...';

        currentData = {
            pairs: [],
            names: [],
            sameMil: [],
            sameBen: [],
            clusters: [],
            hasBanque: false
        };
        renderAll();

        try {
            const fd = new FormData();
            fd.append('ajax', 'analyze_stream');
            fd.append('table', table);

            const response = await fetch('fraude.php', {
                method: 'POST',
                body: fd
            });
            if (!response.ok) throw new Error('Erreur réseau');

            const reader = response.body.getReader();
            const decoder = new TextDecoder();
            let buffer = '';

            while (true) {
                const {
                    done,
                    value
                } = await reader.read();
                if (done) break;
                buffer += decoder.decode(value, {
                    stream: true
                });
                const lines = buffer.split('\n');
                buffer = lines.pop();
                for (const line of lines) {
                    if (line.trim() === '') continue;
                    try {
                        const msg = JSON.parse(line);
                        if (msg.type === 'progress') {
                            const current = msg.current;
                            const max = msg.max;
                            const percent = msg.percent;
                            progressBar.style.width = percent + '%';
                            progressCount.textContent = `${fmt(current)} / ${fmt(max)}`;
                            const lotNum = Math.ceil(current / 1000);
                            progressLabel.textContent =
                                `Lecture lot ${lotNum} - ${fmt(current)} matricules chargés`;
                            statusMsg.innerHTML =
                                `<span class="text-info">Progression : ${fmt(current)} / ${fmt(max)} (${percent}%)</span>`;

                            if (msg.stats) {
                                kpiScanned.textContent = fmt(msg.stats.scanned);
                                kpiPairs.textContent = fmt(msg.stats.pairs);
                                kpiNames.textContent = fmt(msg.stats.names);
                                kpiSameMil.textContent = fmt(msg.stats.same_mil);
                                kpiSameBen.textContent = fmt(msg.stats.same_ben);
                                kpiGroups.textContent = fmt(msg.stats.clusters);
                                badgePairs.textContent = msg.stats.pairs;
                                badgeNames.textContent = msg.stats.names;
                                badgeSameMil.textContent = msg.stats.same_mil;
                                badgeSameBen.textContent = msg.stats.same_ben;
                                badgeClusters.textContent = msg.stats.clusters;
                            }
                        } else if (msg.type === 'result') {
                            const json = msg.data;
                            if (!json.success) throw new Error(json.message);
                            currentData = {
                                pairs: json.pairs || [],
                                names: json.name_matches || [],
                                sameMil: json.same_mil_pairs || [],
                                sameBen: json.same_ben_pairs || [],
                                clusters: json.clusters || [],
                                hasBanque: json.has_banque || false
                            };
                            updateUI(json.summary);
                            renderAll();
                            let msgText =
                                `<span class="text-success">Analyse terminée. ${fmt(json.summary.scanned)} matricules scannés (total : ${fmt(json.summary.total_available)}).</span>`;
                            if (json.warning) msgText +=
                                `<br><span class="text-warning">${esc(json.warning)}</span>`;
                            statusMsg.innerHTML = msgText;
                            exportBtn.disabled = false;
                            progressContainer.style.display = 'none';
                        }
                    } catch (e) {
                        console.warn('Ligne JSON invalide:', line, e);
                    }
                }
            }
        } catch (e) {
            statusMsg.innerHTML = `<span class="text-danger">Erreur: ${esc(e.message)}</span>`;
            progressContainer.style.display = 'none';
        } finally {
            runBtn.disabled = false;
        }
    }

    function updateUI(s) {
        kpiScanned.textContent = fmt(s.scanned);
        kpiPairs.textContent = fmt(s.pairs);
        kpiNames.textContent = fmt(s.names);
        kpiSameMil.textContent = fmt(s.same_mil);
        kpiSameBen.textContent = fmt(s.same_ben);
        kpiGroups.textContent = fmt(s.clusters);
        badgePairs.textContent = s.pairs;
        badgeNames.textContent = s.names;
        badgeSameMil.textContent = s.same_mil;
        badgeSameBen.textContent = s.same_ben;
        badgeClusters.textContent = s.clusters;
    }

    function filterItems(items, type) {
        const minScore = parseInt(minScoreFilter.value) || 0;
        const search = searchFilter.value.trim().toLowerCase();
        return items.filter(item => {
            if (type === 'pair' || type === 'samemil' || type === 'sameben') {
                if (item.score < minScore) return false;
                if (search && !(String(item.mat_a).toLowerCase().includes(search) || String(item.mat_b)
                        .toLowerCase().includes(search))) return false;
            } else if (type === 'name') {
                if (item.score < minScore) return false;
                if (search && !String(item.matricule).toLowerCase().includes(search)) return false;
            } else if (type === 'cluster') {
                if (search && !item.matricules.some(m => String(m).toLowerCase().includes(search)))
                    return false;
            }
            return true;
        });
    }

    function renderPairs() {
        const filtered = filterItems(currentData.pairs, 'pair');
        if (!filtered.length) {
            let colspan = currentData.hasBanque ? 9 : 7;
            pairsBody.innerHTML =
                `<tr><td colspan="${colspan}" class="text-center text-muted">Aucune paire.</td></tr>`;
            return;
        }
        pairsBody.innerHTML = filtered.map(p => {
            let row = `<tr class="${getScoreClass(p.score)}">
                <td><code>${esc(p.mat_a)}</code></td><td><code>${esc(p.mat_b)}</code></td>
                <td>${esc(p.mil_a)}</td><td>${esc(p.mil_b)}</td>
                <td>${esc(p.ben_a)}</td><td>${esc(p.ben_b)}</td>`;
            if (currentData.hasBanque) row += `<td>${esc(p.banque_a)}</td><td>${esc(p.banque_b)}</td>`;
            row += `<td><strong>${p.score}</strong></td></tr>`;
            return row;
        }).join('');
    }

    function renderNames() {
        const filtered = filterItems(currentData.names, 'name');
        if (!filtered.length) {
            let colspan = currentData.hasBanque ? 5 : 4;
            namesBody.innerHTML =
                `<tr><td colspan="${colspan}" class="text-center text-muted">Aucune similarité.</td></tr>`;
            return;
        }
        namesBody.innerHTML = filtered.map(n => {
            let row = `<tr class="${getScoreClass(n.score)}">
                <td><code>${esc(n.matricule)}</code></td>
                <td>${esc(n.mil_nom)}</td><td>${esc(n.ben_nom)}</td>`;
            if (currentData.hasBanque) row += `<td>${esc(n.banque)}</td>`;
            row += `<td><strong>${n.score}</strong></td></tr>`;
            return row;
        }).join('');
    }

    function renderSameMil() {
        const filtered = filterItems(currentData.sameMil, 'samemil');
        if (!filtered.length) {
            let colspan = currentData.hasBanque ? 9 : 7;
            sameMilBody.innerHTML =
                `<tr><td colspan="${colspan}" class="text-center text-muted">Aucune paire avec même nom MIL et même bénéficiaire.</td></tr>`;
            return;
        }
        sameMilBody.innerHTML = filtered.map(p => {
            let row = `<tr class="${getScoreClass(p.score)}">
                <td><code>${esc(p.mat_a)}</code></td><td><code>${esc(p.mat_b)}</code></td>
                <td>${esc(p.mil_a)}</td><td>${esc(p.mil_b)}</td>
                <td>${esc(p.ben_a)}</td><td>${esc(p.ben_b)}</td>`;
            if (currentData.hasBanque) row += `<td>${esc(p.banque_a)}</td><td>${esc(p.banque_b)}</td>`;
            row += `<td><strong>${p.score}</strong></td></tr>`;
            return row;
        }).join('');
    }

    function renderSameBen() {
        const filtered = filterItems(currentData.sameBen, 'sameben');
        if (!filtered.length) {
            let colspan = currentData.hasBanque ? 9 : 7;
            sameBenBody.innerHTML =
                `<tr><td colspan="${colspan}" class="text-center text-muted">Aucune paire avec même bénéficiaire (militaires différents).</td></tr>`;
            return;
        }
        sameBenBody.innerHTML = filtered.map(p => {
            let row = `<tr class="${getScoreClass(p.score)}">
                <td><code>${esc(p.mat_a)}</code></td><td><code>${esc(p.mat_b)}</code></td>
                <td>${esc(p.mil_a)}</td><td>${esc(p.mil_b)}</td>
                <td>${esc(p.ben_a)}</td><td>${esc(p.ben_b)}</td>`;
            if (currentData.hasBanque) row += `<td>${esc(p.banque_a)}</td><td>${esc(p.banque_b)}</td>`;
            row += `<td><strong>${p.score}</strong></td></tr>`;
            return row;
        }).join('');
    }

    function renderClusters() {
        const filtered = filterItems(currentData.clusters, 'cluster');
        if (!filtered.length) {
            clustersList.innerHTML = '<div class="col-12 text-muted">Aucun groupe suspect.</div>';
            return;
        }
        clustersList.innerHTML = filtered.map(c =>
            `<div class="col-md-6 col-lg-4 mb-3"><div class="card"><div class="card-header bg-light py-2"><strong>Groupe (${c.size})</strong></div><div class="card-body py-2">${c.matricules.map(m => `<code class="mr-2">${esc(m)}</code>`).join('')}</div></div></div>`
            ).join('');
    }

    function renderAll() {
        renderPairs();
        renderNames();
        renderSameMil();
        renderSameBen();
        renderClusters();
    }

    function exportCSV() {
        let csv = "Type;Matricule A;Matricule B;Nom MIL A;Nom MIL B;BEN A;BEN B";
        if (currentData.hasBanque) csv += ";Banque A;Banque B";
        csv += ";Score\n";

        currentData.pairs.forEach(p => {
            csv +=
                `"Paire";"${p.mat_a}";"${p.mat_b}";"${p.mil_a}";"${p.mil_b}";"${p.ben_a}";"${p.ben_b}"`;
            if (currentData.hasBanque) csv += `;"${p.banque_a}";"${p.banque_b}"`;
            csv += `;${p.score}\n`;
        });

        csv += "\nType;Matricule;Nom MIL;Nom BEN";
        if (currentData.hasBanque) csv += ";Banque";
        csv += ";Score\n";
        currentData.names.forEach(n => {
            csv += `"Similarité";"${n.matricule}";"${n.mil_nom}";"${n.ben_nom}"`;
            if (currentData.hasBanque) csv += `;"${n.banque}"`;
            csv += `;${n.score}\n`;
        });

        csv += "\nType;Matricule A;Matricule B;Nom MIL A;Nom MIL B;BEN A;BEN B";
        if (currentData.hasBanque) csv += ";Banque A;Banque B";
        csv += ";Score\n";
        currentData.sameMil.forEach(p => {
            csv +=
                `"Même MIL & BEN";"${p.mat_a}";"${p.mat_b}";"${p.mil_a}";"${p.mil_b}";"${p.ben_a}";"${p.ben_b}"`;
            if (currentData.hasBanque) csv += `;"${p.banque_a}";"${p.banque_b}"`;
            csv += `;${p.score}\n`;
        });

        csv += "\nType;Matricule A;Matricule B;Nom MIL A;Nom MIL B;BEN A;BEN B";
        if (currentData.hasBanque) csv += ";Banque A;Banque B";
        csv += ";Score\n";
        currentData.sameBen.forEach(p => {
            csv +=
                `"Même BEN";"${p.mat_a}";"${p.mat_b}";"${p.mil_a}";"${p.mil_b}";"${p.ben_a}";"${p.ben_b}"`;
            if (currentData.hasBanque) csv += `;"${p.banque_a}";"${p.banque_b}"`;
            csv += `;${p.score}\n`;
        });

        const blob = new Blob(["\uFEFF" + csv], {
            type: 'text/csv;charset=utf-8;'
        });
        const a = document.createElement('a');
        a.href = URL.createObjectURL(blob);
        a.download = `fraude_${tableSelect.value}_${new Date().toISOString().slice(0,10)}.csv`;
        a.click();
    }

    runBtn.addEventListener('click', runAnalysis);
    exportBtn.addEventListener('click', exportCSV);
    minScoreFilter.addEventListener('input', renderAll);
    searchFilter.addEventListener('input', renderAll);
    loadTables();
});
</script>
<?php render_page_footer(); ?>