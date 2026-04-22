<?php
if (extension_loaded('zlib') && !ob_get_level()) {
    ob_start('ob_gzhandler');
}

set_time_limit(0);

require_once __DIR__ . '/includes/config.php';
require_once __DIR__ . '/includes/db.php';
require_once __DIR__ . '/includes/helpers.php';
require_once __DIR__ . '/includes/html_head.php';
require_once __DIR__ . '/includes/html_sidebar.php';
require_once __DIR__ . '/includes/html_scripts.php';

define('EPM_VIS_PAGE_SIZE',   200);
define('EPM_VIS_EXPORT_LIMIT', 100000);
define('EPM_VIS_CACHE_TTL',   300);
define('EPM_VIS_CACHE_FILE',  __DIR__ . DIRECTORY_SEPARATOR . 'cache' . DIRECTORY_SEPARATOR . 'epm_vis_cache.json');

/* ── Cache ─────────────────────────────────────────────────────────────── */

function epmvis_load_cache(): array {
    if (!is_file(EPM_VIS_CACHE_FILE)) return [];
    $j = @file_get_contents(EPM_VIS_CACHE_FILE);
    if ($j === false || $j === '') return [];
    $a = json_decode($j, true);
    return is_array($a) ? $a : [];
}

function epmvis_save_cache(array $c): void {
    $dir = dirname(EPM_VIS_CACHE_FILE);
    if (!is_dir($dir)) @mkdir($dir, 0777, true);
    $j = json_encode($c, JSON_UNESCAPED_UNICODE);
    if ($j !== false) @file_put_contents(EPM_VIS_CACHE_FILE, $j, LOCK_EX);
}

/* ── Détection colonnes cibles ─────────────────────────────────────────── */

function epmvis_get_columns($conn, string $table): array {
    $sql  = "SELECT COLUMN_NAME FROM information_schema.COLUMNS
             WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ? ORDER BY ORDINAL_POSITION";
    $stmt = $conn->prepare($sql);
    if (!$stmt) return [];
    $schema = DB_NAME;
    $stmt->bind_param('ss', $schema, $table);
    $stmt->execute();
    $res  = $stmt->get_result();
    $cols = [];
    while ($row = $res->fetch_assoc()) $cols[] = (string)$row['COLUMN_NAME'];
    $stmt->close();
    return $cols;
}

function epmvis_detect_col(array $cols, array $candidates, string $pattern = ''): ?string {
    foreach ($candidates as $c) {
        foreach ($cols as $col) {
            if (strcasecmp(trim($col), $c) === 0) return $col;
        }
    }
    if ($pattern !== '') {
        foreach ($cols as $col) {
            if (preg_match($pattern, $col)) return $col;
        }
    }
    return null;
}

/**
 * Retourne les 6 colonnes cibles détectées dans la table.
 * [matricule, nom, nom_ben, intitule_banque, unite_affectation, grade]
 */
function epmvis_detect_target_cols(array $cols): array {
    $matricule = epmvis_detect_col($cols,
        ['matricule'],
        '/matricule/i'
    );
    $nom = epmvis_detect_col($cols,
        ['nom_mil', 'nom_prenom', 'nom_complet', 'noms', 'nom', 'name', 'full_name'],
        '/^nom(?!.*ben|.*banq)/i'
    );
    $nom_ben = epmvis_detect_col($cols,
        ['ben', 'beneficiaire', 'nom_beneficiaire', 'benef', 'ben_name', 'beneficiary', 'nom_ben'],
        '/ben|benef/i'
    );
    $banque = epmvis_detect_col($cols,
        ['intitule_banque', 'nom_banque', 'banque', 'bank_name', 'bank'],
        '/banq|bank/i'
    );
    $affectation = epmvis_detect_col($cols,
        ['intitule_unite_affectation', 'intitule unite affectation',
         'unite_affectation', 'unite affectation', 'affectation_unite'],
        '/affectation/i'
    );
    $grade = epmvis_detect_col($cols,
        ['grade', 'rang', 'grade_mil', 'intitule_grade', 'lib_grade'],
        '/grade|rang/i'
    );
    return compact('matricule', 'nom', 'nom_ben', 'banque', 'affectation', 'grade');
}

/* ── Update TS ─────────────────────────────────────────────────────────── */

function epmvis_update_ts($conn, string $table): int {
    $sql  = "SELECT IFNULL(UNIX_TIMESTAMP(UPDATE_TIME), 0) AS ut
             FROM information_schema.TABLES WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ? LIMIT 1";
    $stmt = $conn->prepare($sql);
    if (!$stmt) return 0;
    $s = DB_NAME;
    $stmt->bind_param('ss', $s, $table);
    $stmt->execute();
    $res = $stmt->get_result();
    $row = $res ? $res->fetch_assoc() : null;
    $stmt->close();
    return (int)($row['ut'] ?? 0);
}

/* ── Stats d'une table ─────────────────────────────────────────────────── */

function epmvis_get_stats($conn, string $table, array $target): array {
    $table = sanitize_ident($table);
    if ($table === '' || !$target['matricule']) return ['success' => false, 'message' => 'Structure invalide.'];

    $ck    = DB_NAME . '|evis_stats|' . $table;
    $cache = epmvis_load_cache();
    $uts   = epmvis_update_ts($conn, $table);
    if (isset($cache[$ck]) && is_array($cache[$ck])) {
        $e = $cache[$ck];
        if ((time() - (int)($e['ts'] ?? 0)) <= EPM_VIS_CACHE_TTL && (int)($e['uts'] ?? -1) === $uts) {
            return $e['data'];
        }
    }

    $mat  = quote_ident($target['matricule']);
    $aff  = $target['affectation'] ? quote_ident($target['affectation']) : null;
    $bank = $target['banque']      ? quote_ident($target['banque'])      : null;
    $grd  = $target['grade']       ? quote_ident($target['grade'])       : null;
    $tbl  = quote_ident($table);

    /* Total militaires uniques */
    $r    = $conn->query("SELECT COUNT(DISTINCT TRIM(CAST($mat AS CHAR))) AS c FROM $tbl WHERE $mat IS NOT NULL AND TRIM(CAST($mat AS CHAR)) <> ''");
    $total = (int)(($r ? $r->fetch_assoc() : [])['c'] ?? 0);

    /* Stats par Intitule Unite Affectation */
    $stats_aff = [];
    if ($aff) {
        $sql = "SELECT TRIM(CAST($aff AS CHAR)) AS val, COUNT(DISTINCT TRIM(CAST($mat AS CHAR))) AS n
                FROM $tbl
                WHERE $mat IS NOT NULL AND TRIM(CAST($mat AS CHAR)) <> ''
                AND $aff IS NOT NULL AND TRIM(CAST($aff AS CHAR)) <> ''
                GROUP BY TRIM(CAST($aff AS CHAR)) ORDER BY n DESC LIMIT 100";
        $res = $conn->query($sql);
        if ($res) while ($row = $res->fetch_assoc()) $stats_aff[] = ['val' => $row['val'], 'n' => (int)$row['n']];
    }

    /* Stats par Banque */
    $stats_bank = [];
    if ($bank) {
        $sql = "SELECT TRIM(CAST($bank AS CHAR)) AS val, COUNT(DISTINCT TRIM(CAST($mat AS CHAR))) AS n
                FROM $tbl
                WHERE $mat IS NOT NULL AND TRIM(CAST($mat AS CHAR)) <> ''
                AND $bank IS NOT NULL AND TRIM(CAST($bank AS CHAR)) <> ''
                GROUP BY TRIM(CAST($bank AS CHAR)) ORDER BY n DESC LIMIT 50";
        $res = $conn->query($sql);
        if ($res) while ($row = $res->fetch_assoc()) $stats_bank[] = ['val' => $row['val'], 'n' => (int)$row['n']];
    }

    /* Stats par Grade */
    $stats_grade = [];
    if ($grd) {
        $sql = "SELECT TRIM(CAST($grd AS CHAR)) AS val, COUNT(DISTINCT TRIM(CAST($mat AS CHAR))) AS n
                FROM $tbl
                WHERE $mat IS NOT NULL AND TRIM(CAST($mat AS CHAR)) <> ''
                AND $grd IS NOT NULL AND TRIM(CAST($grd AS CHAR)) <> ''
                GROUP BY TRIM(CAST($grd AS CHAR)) ORDER BY n DESC LIMIT 50";
        $res = $conn->query($sql);
        if ($res) while ($row = $res->fetch_assoc()) $stats_grade[] = ['val' => $row['val'], 'n' => (int)$row['n']];
    }

    $data = [
        'success'     => true,
        'total'       => $total,
        'stats_aff'   => $stats_aff,
        'stats_bank'  => $stats_bank,
        'stats_grade' => $stats_grade,
        'cols'        => $target,
    ];

    $cache[$ck] = ['ts' => time(), 'uts' => $uts, 'data' => $data];
    epmvis_save_cache($cache);
    return $data;
}

/* ── Données paginées ──────────────────────────────────────────────────── */

function epmvis_get_data($conn, string $table, array $target, int $page, string $search, string $filter_aff, string $filter_bank, string $filter_grade): array {
    $table = sanitize_ident($table);
    if ($table === '' || !$target['matricule']) return ['success' => false, 'message' => 'Structure invalide.'];

    $tbl     = quote_ident($table);
    $mat     = quote_ident($target['matricule']);
    $cols_q  = [$mat . ' AS matricule'];
    if ($target['nom'])         $cols_q[] = 'NULLIF(TRIM(CAST(' . quote_ident($target['nom'])         . ' AS CHAR)), "") AS nom';
    if ($target['nom_ben'])     $cols_q[] = 'NULLIF(TRIM(CAST(' . quote_ident($target['nom_ben'])     . ' AS CHAR)), "") AS nom_ben';
    if ($target['banque'])      $cols_q[] = 'NULLIF(TRIM(CAST(' . quote_ident($target['banque'])      . ' AS CHAR)), "") AS banque';
    if ($target['affectation']) $cols_q[] = 'NULLIF(TRIM(CAST(' . quote_ident($target['affectation']) . ' AS CHAR)), "") AS affectation';
    if ($target['grade'])       $cols_q[] = 'NULLIF(TRIM(CAST(' . quote_ident($target['grade'])       . ' AS CHAR)), "") AS grade';

    $where  = ["$mat IS NOT NULL", "TRIM(CAST($mat AS CHAR)) <> ''"];
    $params = [];
    $types  = '';

    if ($search !== '') {
        $sub  = [];
        $like = '%' . $search . '%';
        if ($target['matricule']) { $sub[] = 'TRIM(CAST(' . quote_ident($target['matricule']) . ' AS CHAR)) LIKE ?'; $params[] = $like; $types .= 's'; }
        if ($target['nom'])       { $sub[] = 'TRIM(CAST(' . quote_ident($target['nom'])       . ' AS CHAR)) LIKE ?'; $params[] = $like; $types .= 's'; }
        if ($target['nom_ben'])   { $sub[] = 'TRIM(CAST(' . quote_ident($target['nom_ben'])   . ' AS CHAR)) LIKE ?'; $params[] = $like; $types .= 's'; }
        if ($sub) $where[] = '(' . implode(' OR ', $sub) . ')';
    }
    if ($filter_aff !== '' && $target['affectation']) {
        $where[] = 'TRIM(CAST(' . quote_ident($target['affectation']) . ' AS CHAR)) = ?';
        $params[] = $filter_aff; $types .= 's';
    }
    if ($filter_bank !== '' && $target['banque']) {
        $where[] = 'TRIM(CAST(' . quote_ident($target['banque']) . ' AS CHAR)) = ?';
        $params[] = $filter_bank; $types .= 's';
    }
    if ($filter_grade !== '' && $target['grade']) {
        $where[] = 'TRIM(CAST(' . quote_ident($target['grade']) . ' AS CHAR)) = ?';
        $params[] = $filter_grade; $types .= 's';
    }

    $where_sql = ' WHERE ' . implode(' AND ', $where);
    $offset    = max(0, ($page - 1)) * EPM_VIS_PAGE_SIZE;

    /* Count */
    $cnt_sql = "SELECT COUNT(*) AS c FROM $tbl $where_sql";
    $cnt_st  = $conn->prepare($cnt_sql);
    $total   = 0;
    if ($cnt_st) {
        if ($types !== '') $cnt_st->bind_param($types, ...$params);
        $cnt_st->execute();
        $cr = $cnt_st->get_result();
        $total = (int)(($cr ? $cr->fetch_assoc() : [])['c'] ?? 0);
        $cnt_st->close();
    }

    /* Data */
    $data_sql = 'SELECT ' . implode(', ', $cols_q) . " FROM $tbl $where_sql ORDER BY $mat LIMIT " . EPM_VIS_PAGE_SIZE . " OFFSET $offset";
    $data_st  = $conn->prepare($data_sql);
    $rows     = [];
    if ($data_st) {
        if ($types !== '') $data_st->bind_param($types, ...$params);
        $data_st->execute();
        $dr = $data_st->get_result();
        while ($row = $dr->fetch_assoc()) $rows[] = $row;
        $data_st->close();
    }

    return [
        'success'  => true,
        'total'    => $total,
        'page'     => $page,
        'pages'    => max(1, (int)ceil($total / EPM_VIS_PAGE_SIZE)),
        'pageSize' => EPM_VIS_PAGE_SIZE,
        'rows'     => $rows,
        'cols'     => $target,
    ];
}

/* ── Export complet ────────────────────────────────────────────────────── */

function epmvis_export($conn, string $table, array $target, string $search, string $filter_aff, string $filter_bank, string $filter_grade): array {
    $table = sanitize_ident($table);
    if ($table === '' || !$target['matricule']) return ['success' => false, 'message' => 'Structure invalide.'];

    $tbl    = quote_ident($table);
    $mat    = quote_ident($target['matricule']);
    $cols_q = [$mat . ' AS matricule'];
    if ($target['nom'])         $cols_q[] = 'NULLIF(TRIM(CAST(' . quote_ident($target['nom'])         . ' AS CHAR)), "") AS nom';
    if ($target['nom_ben'])     $cols_q[] = 'NULLIF(TRIM(CAST(' . quote_ident($target['nom_ben'])     . ' AS CHAR)), "") AS nom_ben';
    if ($target['banque'])      $cols_q[] = 'NULLIF(TRIM(CAST(' . quote_ident($target['banque'])      . ' AS CHAR)), "") AS banque';
    if ($target['affectation']) $cols_q[] = 'NULLIF(TRIM(CAST(' . quote_ident($target['affectation']) . ' AS CHAR)), "") AS affectation';
    if ($target['grade'])       $cols_q[] = 'NULLIF(TRIM(CAST(' . quote_ident($target['grade'])       . ' AS CHAR)), "") AS grade';

    $where  = ["$mat IS NOT NULL", "TRIM(CAST($mat AS CHAR)) <> ''"];
    $params = []; $types = '';

    if ($search !== '') {
        $sub = []; $like = '%' . $search . '%';
        if ($target['matricule']) { $sub[] = 'TRIM(CAST(' . quote_ident($target['matricule']) . ' AS CHAR)) LIKE ?'; $params[] = $like; $types .= 's'; }
        if ($target['nom'])       { $sub[] = 'TRIM(CAST(' . quote_ident($target['nom'])       . ' AS CHAR)) LIKE ?'; $params[] = $like; $types .= 's'; }
        if ($target['nom_ben'])   { $sub[] = 'TRIM(CAST(' . quote_ident($target['nom_ben'])   . ' AS CHAR)) LIKE ?'; $params[] = $like; $types .= 's'; }
        if ($sub) $where[] = '(' . implode(' OR ', $sub) . ')';
    }
    if ($filter_aff !== '' && $target['affectation'])  { $where[] = 'TRIM(CAST(' . quote_ident($target['affectation']) . ' AS CHAR)) = ?'; $params[] = $filter_aff;   $types .= 's'; }
    if ($filter_bank !== '' && $target['banque'])       { $where[] = 'TRIM(CAST(' . quote_ident($target['banque'])      . ' AS CHAR)) = ?'; $params[] = $filter_bank;  $types .= 's'; }
    if ($filter_grade !== '' && $target['grade'])       { $where[] = 'TRIM(CAST(' . quote_ident($target['grade'])       . ' AS CHAR)) = ?'; $params[] = $filter_grade; $types .= 's'; }

    $where_sql = ' WHERE ' . implode(' AND ', $where);
    $sql       = 'SELECT ' . implode(', ', $cols_q) . " FROM $tbl $where_sql ORDER BY $mat LIMIT " . EPM_VIS_EXPORT_LIMIT;
    $stmt      = $conn->prepare($sql);
    $rows      = [];
    if ($stmt) {
        if ($types !== '') $stmt->bind_param($types, ...$params);
        $stmt->execute();
        $res = $stmt->get_result();
        while ($row = $res->fetch_assoc()) $rows[] = $row;
        $stmt->close();
    }
    return ['success' => true, 'rows' => $rows, 'cols' => $target];
}

/* ── Historique d'un matricule à travers tous les EPM ──────────────────── */

/**
 * Transforme le nom d'une table EPM en libellé "Mois Année".
 */
function epmvis_month_label(string $table): string {
    static $FR = [1=>'Janvier',2=>'Fevrier',3=>'Mars',4=>'Avril',5=>'Mai',6=>'Juin',
                  7=>'Juillet',8=>'Aout',9=>'Septembre',10=>'Octobre',11=>'Novembre',12=>'Decembre'];
    static $MAP = [
        'septembre'=>9,'october'=>10,'november'=>11,'december'=>12,
        'february'=>2,'janvier'=>1,'fevrier'=>2,'juillet'=>7,
        'decembre'=>12,'novembre'=>11,'january'=>1,'march'=>3,
        'august'=>8,'octobre'=>10,'april'=>4,'aout'=>8,
        'juin'=>6,'mars'=>3,'july'=>7,'june'=>6,'mai'=>5,
        'may'=>5,'jan'=>1,'feb'=>2,'mar'=>3,'apr'=>4,
        'jun'=>6,'jul'=>7,'aug'=>8,'sep'=>9,'oct'=>10,
        'nov'=>11,'dec'=>12,'avr'=>4,'fev'=>2,'juil'=>7,
    ];
    $s = strtolower($table);
    if (preg_match('/_(\d{4})_(\d{1,2})(?:_|$)/', $s, $m)) {
        $mo = (int)$m[2]; if ($mo >= 1 && $mo <= 12) return ($FR[$mo] ?? 'M'.$mo) . ' ' . $m[1];
    }
    if (preg_match('/_(\d{1,2})_(\d{4})(?:_|$)/', $s, $m)) {
        $mo = (int)$m[1]; if ($mo >= 1 && $mo <= 12) return ($FR[$mo] ?? 'M'.$mo) . ' ' . $m[2];
    }
    $keys = array_keys($MAP); usort($keys, static fn($a,$b) => strlen($b)-strlen($a));
    foreach ($keys as $k) {
        if (strpos($s, $k) !== false) {
            $yr = ''; if (preg_match('/(\d{4})/', $s, $ym)) $yr = ' '.$ym[1];
            return ($FR[$MAP[$k]] ?? 'M'.$MAP[$k]) . $yr;
        }
    }
    return $table;
}

/**
 * Retourne les données d'un matricule dans TOUS les EPM disponibles.
 * Résultat trié chronologiquement par nom de table.
 */
function epmvis_get_person_history($conn, string $matricule): array {
    $matricule = trim($matricule);
    if ($matricule === '') return ['success' => false, 'message' => 'Matricule vide.'];

    /* Toutes les tables EPM */
    $sql  = "SELECT TABLE_NAME FROM information_schema.TABLES
             WHERE TABLE_SCHEMA = ? AND LOWER(TABLE_NAME) LIKE 'epm%'
             ORDER BY TABLE_NAME";
    $stmt = $conn->prepare($sql);
    if (!$stmt) return ['success' => false, 'message' => 'Erreur DB.'];
    $sch  = DB_NAME;
    $stmt->bind_param('s', $sch);
    $stmt->execute();
    $res  = $stmt->get_result();
    $raw_tables = [];
    while ($r = $res->fetch_assoc()) $raw_tables[] = (string)$r['TABLE_NAME'];
    $stmt->close();

    /* Tri chronologique via le label mois */
    $MONTH_ORDER = [
        'Janvier'=>1,'Fevrier'=>2,'Mars'=>3,'Avril'=>4,'Mai'=>5,'Juin'=>6,
        'Juillet'=>7,'Aout'=>8,'Septembre'=>9,'Octobre'=>10,'Novembre'=>11,'Decembre'=>12,
    ];
    usort($raw_tables, static function($a, $b) use ($MONTH_ORDER) {
        $la = epmvis_month_label($a); $lb = epmvis_month_label($b);
        $ya = 0; $ma = 0; $yb = 0; $mb = 0;
        if (preg_match('/^(\w+)\s+(\d{4})$/', $la, $m)) { $ma = $MONTH_ORDER[$m[1]] ?? 0; $ya = (int)$m[2]; }
        if (preg_match('/^(\w+)\s+(\d{4})$/', $lb, $m)) { $mb = $MONTH_ORDER[$m[1]] ?? 0; $yb = (int)$m[2]; }
        if ($ya !== $yb) return $ya - $yb;
        if ($ma !== $mb) return $ma - $mb;
        return strcmp($a, $b);
    });

    /* Cache local columns par table pour éviter N requêtes info_schema */
    $cols_cache = [];

    $entries = [];
    foreach ($raw_tables as $table) {
        $tsafe  = sanitize_ident($table);
        if (!isset($cols_cache[$tsafe])) {
            $cols_cache[$tsafe] = epmvis_get_columns($conn, $tsafe);
        }
        $cols   = $cols_cache[$tsafe];
        $target = epmvis_detect_target_cols($cols);
        if (!$target['matricule']) continue;

        $tbl    = quote_ident($tsafe);
        $mat    = quote_ident($target['matricule']);
        $cq     = ['TRIM(CAST(' . $mat . ' AS CHAR)) AS matricule'];
        if ($target['nom'])         $cq[] = 'NULLIF(TRIM(CAST(' . quote_ident($target['nom'])         . ' AS CHAR)), "") AS nom';
        if ($target['nom_ben'])     $cq[] = 'NULLIF(TRIM(CAST(' . quote_ident($target['nom_ben'])     . ' AS CHAR)), "") AS nom_ben';
        if ($target['banque'])      $cq[] = 'NULLIF(TRIM(CAST(' . quote_ident($target['banque'])      . ' AS CHAR)), "") AS banque';
        if ($target['affectation']) $cq[] = 'NULLIF(TRIM(CAST(' . quote_ident($target['affectation']) . ' AS CHAR)), "") AS affectation';
        if ($target['grade'])       $cq[] = 'NULLIF(TRIM(CAST(' . quote_ident($target['grade'])       . ' AS CHAR)), "") AS grade';

        $sql  = 'SELECT ' . implode(', ', $cq) . " FROM $tbl WHERE TRIM(CAST($mat AS CHAR)) = ? LIMIT 1";
        $s2   = $conn->prepare($sql);
        if (!$s2) continue;
        $s2->bind_param('s', $matricule);
        $s2->execute();
        $row = $s2->get_result()->fetch_assoc();
        $s2->close();
        if ($row) {
            $row['_table'] = $table;
            $row['_label'] = epmvis_month_label($table);
            $entries[] = $row;
        }
    }

    return ['success' => true, 'matricule' => $matricule, 'entries' => $entries];
}

/* ── Connexion ─────────────────────────────────────────────────────────── */

[$conn, $db_error] = db_connect();

/* ── AJAX ──────────────────────────────────────────────────────────────── */

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['ajax'])) {
    header('Content-Type: application/json; charset=utf-8');
    if (!$conn) { echo json_encode(['success' => false, 'message' => $db_error], JSON_UNESCAPED_UNICODE); exit; }

    $action = (string)($_POST['ajax'] ?? '');

    if ($action === 'get_tables') {
        /* Retourne uniquement name + rows (pas de détection de colonnes ici — trop lent) */
        $sql  = "SELECT TABLE_NAME, IFNULL(TABLE_ROWS,0) AS tr
                 FROM information_schema.TABLES
                 WHERE TABLE_SCHEMA = ? AND LOWER(TABLE_NAME) LIKE 'epm%'
                 ORDER BY TABLE_NAME";
        $stmt = $conn->prepare($sql);
        $tables = [];
        if ($stmt) {
            $s = DB_NAME; $stmt->bind_param('s', $s); $stmt->execute();
            $res = $stmt->get_result();
            while ($row = $res->fetch_assoc()) {
                $tables[] = ['name' => (string)$row['TABLE_NAME'], 'rows' => (int)$row['tr']];
            }
            $stmt->close();
        }
        echo json_encode(['success' => true, 'tables' => $tables], JSON_UNESCAPED_UNICODE);
        exit;
    }

    if ($action === 'get_stats') {
        $table = sanitize_ident($_POST['table'] ?? '');
        $cols  = epmvis_get_columns($conn, $table);
        $tgt   = epmvis_detect_target_cols($cols);
        echo json_encode(epmvis_get_stats($conn, $table, $tgt), JSON_UNESCAPED_UNICODE);
        exit;
    }

    if ($action === 'get_data') {
        $table       = sanitize_ident($_POST['table'] ?? '');
        $page        = max(1, (int)($_POST['page'] ?? 1));
        $search      = trim((string)($_POST['search'] ?? ''));
        $filter_aff  = trim((string)($_POST['filter_aff']  ?? ''));
        $filter_bank = trim((string)($_POST['filter_bank'] ?? ''));
        $filter_grade= trim((string)($_POST['filter_grade']?? ''));
        $cols        = epmvis_get_columns($conn, $table);
        $tgt         = epmvis_detect_target_cols($cols);
        echo json_encode(epmvis_get_data($conn, $table, $tgt, $page, $search, $filter_aff, $filter_bank, $filter_grade), JSON_UNESCAPED_UNICODE);
        exit;
    }

    if ($action === 'export') {
        $table       = sanitize_ident($_POST['table'] ?? '');
        $search      = trim((string)($_POST['search'] ?? ''));
        $filter_aff  = trim((string)($_POST['filter_aff']  ?? ''));
        $filter_bank = trim((string)($_POST['filter_bank'] ?? ''));
        $filter_grade= trim((string)($_POST['filter_grade']?? ''));
        $cols        = epmvis_get_columns($conn, $table);
        $tgt         = epmvis_detect_target_cols($cols);
        echo json_encode(epmvis_export($conn, $table, $tgt, $search, $filter_aff, $filter_bank, $filter_grade), JSON_UNESCAPED_UNICODE);
        exit;
    }

    if ($action === 'get_person_history') {
        $matricule = trim((string)($_POST['matricule'] ?? ''));
        echo json_encode(epmvis_get_person_history($conn, $matricule), JSON_UNESCAPED_UNICODE);
        exit;
    }

    echo json_encode(['success' => false, 'message' => 'Action inconnue.'], JSON_UNESCAPED_UNICODE);
    exit;
}

?>
<?php render_html_head(
    'Visualisation EPM | Croisement Audit',
    "        .hero{border:1px solid rgba(47,60,31,.25);background:linear-gradient(120deg,rgba(47,60,31,.92),rgba(108,122,58,.9));color:#fff;border-radius:.55rem;overflow:hidden;position:relative;}\n" .
    "        .hero:after{content:'';position:absolute;right:0;top:0;bottom:0;width:170px;background:url('img/Drapeau_drc.png') center/cover no-repeat;opacity:.2;}\n" .
    "        #epmTable td,#epmTable th{white-space:nowrap;font-size:.82rem;}\n" .
    "        #epmTable td{max-width:220px;overflow:hidden;text-overflow:ellipsis;}\n" .
    "        #epmTable td:hover{white-space:normal;word-break:break-word;max-width:none;}\n" .
    "        .stat-bar-wrap{background:#e9ecef;border-radius:3px;height:8px;min-width:60px;display:inline-block;vertical-align:middle;overflow:hidden;}\n" .
    "        .stat-bar{height:8px;border-radius:3px;background:#3490dc;}\n" .
    "        .stat-table td,.stat-table th{font-size:.8rem;padding:.25rem .5rem;}\n" .
    "        .filter-badge{cursor:pointer;}\n" .
    "        .table-card-loader{position:absolute;top:0;left:0;right:0;bottom:0;background:rgba(255,255,255,.7);display:flex;align-items:center;justify-content:center;z-index:10;border-radius:.375rem;}\n" .
    "        #tableCardWrap{position:relative;}\n" .
    "        #epmTbody tr{cursor:pointer;}\n" .
    "        #epmTbody tr:hover td{background-color:rgba(52,144,220,.09)!important;}"
); ?>
    <nav class="main-header navbar navbar-expand navbar-white navbar-light border-bottom-0">
        <ul class="navbar-nav">
            <li class="nav-item"><a class="nav-link" data-widget="pushmenu" href="#" role="button"><i class="fas fa-bars"></i></a></li>
            <li class="nav-item d-none d-sm-inline-block"><span class="nav-link font-weight-bold">Visualisation EPM</span></li>
        </ul>
        <ul class="navbar-nav ml-auto">
            <li class="nav-item"><span class="nav-link text-muted small"><i class="far fa-calendar-alt mr-1"></i><?php echo date('d/m/Y'); ?></span></li>
        </ul>
    </nav>

    <?php render_sidebar('epm_visualisation'); ?>

    <div class="content-wrapper">
        <div class="content-header">
            <div class="container-fluid">
                <div class="row mb-2">
                    <div class="col-sm-7">
                        <h1 class="m-0">Visualisation des tables EPM</h1>
                        <small class="text-muted">Matricule · Nom · BEN · Banque · Unite Affectation · Grade</small>
                    </div>
                    <div class="col-sm-5">
                        <ol class="breadcrumb float-sm-right">
                            <li class="breadcrumb-item"><a href="index.php">Accueil</a></li>
                            <li class="breadcrumb-item active">Visualisation EPM</li>
                        </ol>
                    </div>
                </div>
            </div>
        </div>

        <section class="content">
            <div class="container-fluid">
                <?php if (!empty($db_error)): ?>
                <div class="alert alert-danger"><i class="fas fa-exclamation-triangle mr-1"></i><?php echo htmlspecialchars($db_error, ENT_QUOTES, 'UTF-8'); ?></div>
                <?php endif; ?>

                <div class="hero p-3 mb-3">
                    <h4 class="mb-1">Consultation par table EPM</h4>
                    <div class="small" style="max-width:720px;opacity:.92;">
                        Selectionnez une table EPM pour visualiser ses militaires avec les rubriques cle
                        (Matricule, Nom, BEN, Banque, Unite Affectation, Grade), consulter les statistiques
                        et exporter en CSV.
                    </div>
                </div>

                <!-- Sélecteur de table -->
                <div class="card card-outline card-primary">
                    <div class="card-header">
                        <h3 class="card-title"><i class="fas fa-database mr-2"></i>Selectionner une table EPM</h3>
                    </div>
                    <div class="card-body">
                        <div class="row align-items-end">
                            <div class="col-md-5 mb-2">
                                <label class="font-weight-bold text-muted small text-uppercase">Table EPM</label>
                                <select id="tableSelect" class="form-control">
                                    <option value="">-- Chargement... --</option>
                                </select>
                            </div>
                            <div class="col-md-7 mb-2 d-flex align-items-end flex-wrap" style="gap:.4rem;">
                                <button id="loadBtn" class="btn btn-primary" disabled>
                                    <i class="fas fa-eye mr-1"></i>Charger
                                </button>
                                <button id="exportBtn" class="btn btn-success" disabled>
                                    <i class="fas fa-file-csv mr-1"></i>Exporter CSV
                                </button>
                                <button id="exportStatsBtn" class="btn btn-info" disabled>
                                    <i class="fas fa-chart-bar mr-1"></i>Exporter Stats
                                </button>
                                <button id="clearFiltersBtn" class="btn btn-outline-secondary" style="display:none;">
                                    <i class="fas fa-times mr-1"></i>Effacer filtres
                                </button>
                            </div>
                        </div>
                        <div id="statusBar" class="small text-muted mt-1">En attente de selection.</div>
                    </div>
                </div>

                <!-- KPIs -->
                <div class="row" id="kpiRow" style="display:none!important;">
                    <div class="col-xl-3 col-md-6">
                        <div class="small-box bg-info">
                            <div class="inner"><h3 id="kpiTotal">0</h3><p>Militaires (total)</p></div>
                            <div class="icon"><i class="fas fa-id-card"></i></div>
                        </div>
                    </div>
                    <div class="col-xl-3 col-md-6">
                        <div class="small-box bg-teal">
                            <div class="inner"><h3 id="kpiAff">0</h3><p>Unites Affectation</p></div>
                            <div class="icon"><i class="fas fa-building"></i></div>
                        </div>
                    </div>
                    <div class="col-xl-3 col-md-6">
                        <div class="small-box bg-warning">
                            <div class="inner"><h3 id="kpiBank">0</h3><p>Banques distinctes</p></div>
                            <div class="icon"><i class="fas fa-university"></i></div>
                        </div>
                    </div>
                    <div class="col-xl-3 col-md-6">
                        <div class="small-box bg-secondary">
                            <div class="inner"><h3 id="kpiGrade">0</h3><p>Grades distincts</p></div>
                            <div class="icon"><i class="fas fa-medal"></i></div>
                        </div>
                    </div>
                </div>

                <!-- Recherche + Filtres actifs -->
                <div id="searchRow" class="card card-outline card-secondary" style="display:none;">
                    <div class="card-body py-2">
                        <div class="d-flex align-items-center flex-wrap" style="gap:.5rem;">
                            <div class="input-group" style="max-width:300px;">
                                <input type="search" id="searchInput" class="form-control form-control-sm" placeholder="Rechercher matricule / nom...">
                                <div class="input-group-append">
                                    <button class="btn btn-sm btn-outline-secondary" id="searchBtn"><i class="fas fa-search"></i></button>
                                </div>
                            </div>
                            <div id="activeFilters" class="d-flex flex-wrap" style="gap:.35rem;"></div>
                        </div>
                    </div>
                </div>

                <!-- Stats par rubriques -->
                <div id="statsSection" style="display:none;">
                    <div class="row">
                        <!-- Unite Affectation -->
                        <div class="col-lg-4 col-md-6">
                            <div class="card card-outline card-primary">
                                <div class="card-header py-2">
                                    <h3 class="card-title small font-weight-bold"><i class="fas fa-building mr-1"></i>Unite Affectation</h3>
                                    <div class="card-tools">
                                        <button type="button" class="btn btn-tool" data-card-widget="collapse"><i class="fas fa-minus"></i></button>
                                    </div>
                                </div>
                                <div class="card-body p-0" style="max-height:280px;overflow-y:auto;">
                                    <table class="table table-sm mb-0 stat-table" id="statAffTable">
                                        <thead class="thead-light"><tr><th>Unite</th><th>N</th><th style="width:80px;">Bar</th></tr></thead>
                                        <tbody id="statAffBody"></tbody>
                                    </table>
                                </div>
                            </div>
                        </div>
                        <!-- Banque -->
                        <div class="col-lg-4 col-md-6">
                            <div class="card card-outline card-warning">
                                <div class="card-header py-2">
                                    <h3 class="card-title small font-weight-bold"><i class="fas fa-university mr-1"></i>Banque</h3>
                                    <div class="card-tools">
                                        <button type="button" class="btn btn-tool" data-card-widget="collapse"><i class="fas fa-minus"></i></button>
                                    </div>
                                </div>
                                <div class="card-body p-0" style="max-height:280px;overflow-y:auto;">
                                    <table class="table table-sm mb-0 stat-table" id="statBankTable">
                                        <thead class="thead-light"><tr><th>Banque</th><th>N</th><th style="width:80px;">Bar</th></tr></thead>
                                        <tbody id="statBankBody"></tbody>
                                    </table>
                                </div>
                            </div>
                        </div>
                        <!-- Grade -->
                        <div class="col-lg-4 col-md-6">
                            <div class="card card-outline card-secondary">
                                <div class="card-header py-2">
                                    <h3 class="card-title small font-weight-bold"><i class="fas fa-medal mr-1"></i>Grade</h3>
                                    <div class="card-tools">
                                        <button type="button" class="btn btn-tool" data-card-widget="collapse"><i class="fas fa-minus"></i></button>
                                    </div>
                                </div>
                                <div class="card-body p-0" style="max-height:280px;overflow-y:auto;">
                                    <table class="table table-sm mb-0 stat-table" id="statGradeTable">
                                        <thead class="thead-light"><tr><th>Grade</th><th>N</th><th style="width:80px;">Bar</th></tr></thead>
                                        <tbody id="statGradeBody"></tbody>
                                    </table>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- Tableau de données -->
                <div id="tableCardWrap" style="display:none;">
                    <div class="card card-outline card-secondary mb-0">
                        <div class="card-header py-2 d-flex align-items-center justify-content-between">
                            <h3 class="card-title small font-weight-bold mb-0"><i class="fas fa-table mr-1"></i>Donnees <span id="tableTitle" class="text-muted"></span></h3>
                            <span class="small text-muted" id="paginationInfo"></span>
                        </div>
                        <div class="card-body p-0">
                            <div class="table-responsive">
                                <table class="table table-sm table-bordered table-striped mb-0" id="epmTable">
                                    <thead class="thead-light" id="epmThead">
                                        <tr>
                                            <th>#</th>
                                            <th>Matricule</th>
                                            <th>Nom / Prenom</th>
                                            <th>Nom BEN</th>
                                            <th>Banque</th>
                                            <th>Unite Affectation</th>
                                            <th>Grade</th>
                                        </tr>
                                    </thead>
                                    <tbody id="epmTbody">
                                        <tr><td colspan="7" class="text-center text-muted py-4">Selectionnez une table et cliquez sur Charger.</td></tr>
                                    </tbody>
                                </table>
                            </div>
                        </div>
                        <div class="card-footer py-2 d-flex align-items-center justify-content-between flex-wrap" style="gap:.4rem;">
                            <div id="paginationBtns" class="d-flex align-items-center" style="gap:.3rem;"></div>
                            <div class="small text-muted" id="pageInfo"></div>
                        </div>
                    </div>
                    <div class="table-card-loader" id="tableLoader" style="display:none;">
                        <div class="text-center"><i class="fas fa-spinner fa-spin fa-2x text-primary"></i><div class="small mt-1">Chargement...</div></div>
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

<!-- ── Modal : Historique d'un matricule dans tous les EPM ──────────────── -->
<div class="modal fade" id="personModal" tabindex="-1" role="dialog" aria-labelledby="personModalLabel" aria-hidden="true">
    <div class="modal-dialog modal-xl modal-dialog-scrollable" role="document">
        <div class="modal-content">
            <div class="modal-header" style="background:linear-gradient(120deg,rgba(47,60,31,.92),rgba(108,122,58,.9));color:#fff;">
                <h5 class="modal-title" id="personModalLabel">
                    <i class="fas fa-id-card mr-2"></i><span id="modalPersonTitle">Historique</span>
                </h5>
                <button type="button" class="close text-white" data-dismiss="modal" aria-label="Fermer"><span aria-hidden="true">&times;</span></button>
            </div>
            <div class="modal-body p-0" id="personModalBody">
                <div class="text-center py-5 text-muted"><i class="fas fa-spinner fa-spin fa-2x"></i><div class="mt-2">Chargement...</div></div>
            </div>
            <div class="modal-footer py-2">
                <span id="modalPresenceCount" class="text-muted small mr-auto"></span>
                <button type="button" class="btn btn-success btn-sm" id="modalExportBtn" style="display:none;">
                    <i class="fas fa-file-csv mr-1"></i>Exporter CSV
                </button>
                <button type="button" class="btn btn-secondary btn-sm" data-dismiss="modal">Fermer</button>
            </div>
        </div>
    </div>
</div>

<?php render_scripts_cdn(); ?>
<script>
(function () {
    'use strict';

    const esc = s => String(s == null ? '' : s).replace(/[&<>"']/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#039;'})[c]);
    const fmt = n => Number(n || 0).toLocaleString('fr-FR');

    /* ── DOM refs ── */
    const tableSelect    = document.getElementById('tableSelect');
    const loadBtn        = document.getElementById('loadBtn');
    const exportBtn      = document.getElementById('exportBtn');
    const exportStatsBtn = document.getElementById('exportStatsBtn');
    const clearFiltersBtn= document.getElementById('clearFiltersBtn');
    const statusBar      = document.getElementById('statusBar');
    const kpiRow         = document.getElementById('kpiRow');
    const kpiTotal       = document.getElementById('kpiTotal');
    const kpiAff         = document.getElementById('kpiAff');
    const kpiBank        = document.getElementById('kpiBank');
    const kpiGrade       = document.getElementById('kpiGrade');
    const searchRow      = document.getElementById('searchRow');
    const searchInput    = document.getElementById('searchInput');
    const searchBtn      = document.getElementById('searchBtn');
    const activeFilters  = document.getElementById('activeFilters');
    const statsSection   = document.getElementById('statsSection');
    const tableCardWrap  = document.getElementById('tableCardWrap');
    const tableLoader    = document.getElementById('tableLoader');
    const tableTitle     = document.getElementById('tableTitle');
    const epmTbody       = document.getElementById('epmTbody');
    const paginationBtns = document.getElementById('paginationBtns');
    const paginationInfo = document.getElementById('paginationInfo');
    const pageInfo       = document.getElementById('pageInfo');
    const statAffBody    = document.getElementById('statAffBody');
    const statBankBody   = document.getElementById('statBankBody');
    const statGradeBody  = document.getElementById('statGradeBody');

    /* ── State ── */
    let currentTable  = '';
    let currentCols   = {};
    let currentPage   = 1;
    let totalPages    = 1;
    let totalRows     = 0;
    let searchQuery   = '';
    let filterAff     = '';
    let filterBank    = '';
    let filterGrade   = '';
    let lastStats     = null;

    /* ── HTTP helper ── */
    async function postJson(payload, ms, externalSignal) {
        const ctrl  = new AbortController();
        const timer = setTimeout(() => ctrl.abort(), ms || 120000);
        /* Propagate external abort (e.g. loadAllCtrl) */
        let extHandler = null;
        if (externalSignal) {
            if (externalSignal.aborted) { clearTimeout(timer); const e = new DOMException('Aborted', 'AbortError'); throw e; }
            extHandler = () => ctrl.abort();
            externalSignal.addEventListener('abort', extHandler, { once: true });
        }
        try {
            const fd = new FormData();
            Object.entries(payload).forEach(([k, v]) => fd.append(k, v));
            const res = await fetch('epm_visualisation.php', { method:'POST', body:fd, signal:ctrl.signal, cache:'no-store' });
            clearTimeout(timer);
            if (!res.ok) throw new Error('HTTP ' + res.status);
            return await res.json();
        } catch (e) {
            clearTimeout(timer);
            throw e;
        } finally {
            if (externalSignal && extHandler) externalSignal.removeEventListener('abort', extHandler);
        }
    }

    function setStatus(msg, level) {
        statusBar.className = 'small text-' + (level || 'muted') + ' mt-1';
        statusBar.textContent = msg;
    }

    /* ── Load tables ── */
    async function loadTables() {
        setStatus('Chargement des tables EPM...', 'muted');
        try {
            const json = await postJson({ ajax:'get_tables' }, 30000);
            if (!json.success) { setStatus(json.message || 'Erreur.', 'danger'); return; }
            tableSelect.innerHTML = '<option value="">-- Choisir une table EPM --</option>';
            (json.tables || []).forEach(t => {
                const opt = new Option(t.name + (t.rows ? ' (' + fmt(t.rows) + ' lignes)' : ''), t.name);
                tableSelect.appendChild(opt);
            });
            loadBtn.disabled = false;
            setStatus((json.tables || []).length + ' table(s) EPM disponible(s).', 'success');
        } catch (e) {
            if (e.name !== 'AbortError') setStatus('Erreur chargement tables : ' + e.message, 'danger');
        }
    }

    /* ── Load stats + data ── */
    let loadAllCtrl = null;

    async function loadAll(resetPage) {
        if (!currentTable) return;
        /* Annuler la requête précédente si elle est encore en cours */
        if (loadAllCtrl) loadAllCtrl.abort();
        loadAllCtrl = new AbortController();
        const sig = loadAllCtrl.signal;

        if (resetPage) currentPage = 1;
        setStatus('Chargement...', 'warning');
        tableLoader.style.display = 'flex';
        try {
            const [statsJson, dataJson] = await Promise.all([
                postJson({ ajax:'get_stats', table: currentTable }, 120000, sig),
                postJson({ ajax:'get_data',  table: currentTable, page: currentPage,
                           search: searchQuery, filter_aff: filterAff, filter_bank: filterBank, filter_grade: filterGrade }, 120000, sig),
            ]);

            if (sig.aborted) return;

            if (statsJson.success) {
                lastStats = statsJson;
                kpiTotal.textContent = fmt(statsJson.total);
                kpiAff.textContent   = fmt((statsJson.stats_aff || []).length);
                kpiBank.textContent  = fmt((statsJson.stats_bank || []).length);
                kpiGrade.textContent = fmt((statsJson.stats_grade || []).length);
                renderStats(statsJson);
                kpiRow.style.removeProperty('display');
                statsSection.style.display = '';
            }

            if (dataJson.success) {
                currentCols  = dataJson.cols || {};
                totalPages   = dataJson.pages || 1;
                totalRows    = dataJson.total || 0;
                currentPage  = dataJson.page  || 1;
                renderTable(dataJson.rows || []);
                renderPagination();
                tableCardWrap.style.display = '';
                searchRow.style.display     = '';
                tableTitle.textContent      = '— ' + currentTable;
                const filteredLabel = (filterAff || filterBank || filterGrade || searchQuery) ? ' (filtre actif)' : '';
                setStatus('Table chargee : ' + fmt(totalRows) + ' ligne(s)' + filteredLabel + '.', 'success');
                exportBtn.disabled      = false;
                exportStatsBtn.disabled = false;
            }
            updateFilterBadges();
        } catch (e) {
            if (e.name === 'AbortError') {
                /* Requête annulée car une nouvelle a démarré — silencieux */
                return;
            }
            setStatus('Erreur : ' + e.message, 'danger');
        } finally {
            tableLoader.style.display = 'none';
        }
    }

    /* ── Render table ── */
    function renderTable(rows) {
        if (!rows.length) {
            epmTbody.innerHTML = '<tr><td colspan="7" class="text-center text-muted py-4">Aucun enregistrement.</td></tr>';
            return;
        }
        const offset = (currentPage - 1) * 200;
        epmTbody.innerHTML = rows.map((r, i) =>
            '<tr data-matricule="' + esc(r.matricule || '') + '" title="Cliquer pour voir l\'historique dans tous les EPM">' +
            '<td class="text-muted">' + (offset + i + 1) + '</td>' +
            '<td><code>' + esc(r.matricule || '') + '</code></td>' +
            '<td>' + esc(r.nom || '') + '</td>' +
            '<td>' + esc(r.nom_ben || '') + '</td>' +
            '<td>' + esc(r.banque || '') + '</td>' +
            '<td title="' + esc(r.affectation || '') + '">' + esc(r.affectation || '') + '</td>' +
            '<td>' + esc(r.grade || '') + '</td>' +
            '</tr>'
        ).join('');
    }

    /* ── Render stats ── */
    function renderStats(s) {
        const maxAff  = Math.max(1, ...(s.stats_aff  || []).map(x => x.n));
        const maxBank = Math.max(1, ...(s.stats_bank || []).map(x => x.n));
        const maxGrd  = Math.max(1, ...(s.stats_grade|| []).map(x => x.n));

        const buildBody = (items, maxN, type) => items.map(row => {
            const pct  = Math.round((row.n / maxN) * 100);
            const link = '<span class="filter-badge badge badge-light border" title="Filtrer: ' + esc(row.val) + '" data-type="' + type + '" data-val="' + esc(row.val) + '" style="cursor:pointer;">' + esc(row.val) + '</span>';
            return '<tr>' +
                '<td>' + link + '</td>' +
                '<td class="font-weight-bold">' + fmt(row.n) + '</td>' +
                '<td><div class="stat-bar-wrap"><div class="stat-bar" style="width:' + pct + '%;"></div></div></td>' +
                '</tr>';
        }).join('');

        statAffBody.innerHTML  = buildBody(s.stats_aff   || [], maxAff,  'aff');
        statBankBody.innerHTML = buildBody(s.stats_bank  || [], maxBank, 'bank');
        statGradeBody.innerHTML= buildBody(s.stats_grade || [], maxGrd,  'grade');
    }

    /* ── Click on stat badge → filter ── */
    document.addEventListener('click', function (e) {
        const badge = e.target.closest('.filter-badge[data-type]');
        if (!badge) return;
        const type = badge.dataset.type;
        const val  = badge.dataset.val;
        if (type === 'aff')   filterAff   = (filterAff   === val) ? '' : val;
        if (type === 'bank')  filterBank  = (filterBank  === val) ? '' : val;
        if (type === 'grade') filterGrade = (filterGrade === val) ? '' : val;
        loadAll(true);
    });

    /* ── Filter badges display ── */
    function updateFilterBadges() {
        const parts = [];
        if (filterAff)   parts.push({ label: 'Affectation: ' + filterAff,  type:'aff'   });
        if (filterBank)  parts.push({ label: 'Banque: '      + filterBank,  type:'bank'  });
        if (filterGrade) parts.push({ label: 'Grade: '       + filterGrade, type:'grade' });
        if (searchQuery) parts.push({ label: 'Recherche: '   + searchQuery, type:'q'     });

        activeFilters.innerHTML = parts.map(p =>
            '<span class="badge badge-primary py-1 px-2" style="font-size:.78rem;">' +
            esc(p.label) +
            ' <span class="ml-1" style="cursor:pointer;" data-rm="' + p.type + '">&times;</span></span>'
        ).join('');

        clearFiltersBtn.style.display = parts.length > 0 ? '' : 'none';
    }

    activeFilters.addEventListener('click', function (e) {
        const rm = e.target.dataset.rm;
        if (!rm) return;
        if (rm === 'aff')   filterAff   = '';
        if (rm === 'bank')  filterBank  = '';
        if (rm === 'grade') filterGrade = '';
        if (rm === 'q')     { searchQuery = ''; searchInput.value = ''; }
        loadAll(true);
    });

    clearFiltersBtn.addEventListener('click', function () {
        filterAff = ''; filterBank = ''; filterGrade = ''; searchQuery = '';
        searchInput.value = '';
        loadAll(true);
    });

    /* ── Pagination ── */
    function renderPagination() {
        paginationInfo.textContent = 'Page ' + currentPage + ' / ' + totalPages + ' — ' + fmt(totalRows) + ' ligne(s)';
        pageInfo.textContent       = 'Page ' + currentPage + ' / ' + totalPages;

        const btns = [];
        const addBtn = (label, page, disabled, active) => {
            const cls = 'btn btn-sm ' + (active ? 'btn-primary' : 'btn-outline-secondary') + (disabled ? ' disabled' : '');
            btns.push('<button class="' + cls + '" data-page="' + page + '">' + label + '</button>');
        };

        addBtn('«', 1, currentPage === 1);
        addBtn('‹', currentPage - 1, currentPage === 1);

        const start = Math.max(1, currentPage - 2);
        const end   = Math.min(totalPages, currentPage + 2);
        for (let p = start; p <= end; p++) addBtn(p, p, false, p === currentPage);

        addBtn('›', currentPage + 1, currentPage >= totalPages);
        addBtn('»', totalPages, currentPage >= totalPages);

        paginationBtns.innerHTML = btns.join('');
    }

    paginationBtns.addEventListener('click', function (e) {
        const btn = e.target.closest('button[data-page]');
        if (!btn || btn.classList.contains('disabled')) return;
        const p = parseInt(btn.dataset.page, 10);
        if (p < 1 || p > totalPages || p === currentPage) return;
        currentPage = p;
        loadAll(false);
    });

    /* ── Search ── */
    function doSearch() {
        searchQuery = searchInput.value.trim();
        loadAll(true);
    }
    searchBtn.addEventListener('click', doSearch);
    searchInput.addEventListener('keydown', e => { if (e.key === 'Enter') doSearch(); });
    let searchTimer = null;
    searchInput.addEventListener('input', function () {
        clearTimeout(searchTimer);
        searchTimer = setTimeout(doSearch, 400);
    });

    /* ── Load button ── */
    loadBtn.addEventListener('click', function () {
        const sel = tableSelect.value;
        if (!sel) { setStatus('Selectionnez une table.', 'warning'); return; }
        currentTable  = sel;
        filterAff     = ''; filterBank = ''; filterGrade = ''; searchQuery = '';
        searchInput.value = '';
        loadAll(true);
    });

    tableSelect.addEventListener('change', function () {
        exportBtn.disabled = true;
        exportStatsBtn.disabled = true;
    });

    /* ── Export data CSV ── */
    exportBtn.addEventListener('click', async function () {
        if (!currentTable) return;
        setStatus('Export en cours...', 'warning');
        exportBtn.disabled = true;
        exportBtn.innerHTML = '<i class="fas fa-spinner fa-spin mr-1"></i>Export...';
        try {
            const json = await postJson({
                ajax:'export', table: currentTable,
                search: searchQuery, filter_aff: filterAff, filter_bank: filterBank, filter_grade: filterGrade
            }, 120000);
            if (!json.success) { setStatus(json.message || 'Erreur export.', 'danger'); return; }

            const headers = ['matricule', 'nom', 'nom_ben', 'banque', 'affectation', 'grade'];
            const labels  = ['Matricule', 'Nom/Prenom', 'Nom BEN', 'Banque', 'Unite Affectation', 'Grade'];
            const ec      = v => '"' + String(v == null ? '' : v).replace(/"/g, '""') + '"';
            const lines   = [labels.map(ec).join(';')];
            (json.rows || []).forEach(r => {
                lines.push(headers.map(h => ec(r[h] || '')).join(';'));
            });
            const csv  = '\uFEFF' + lines.join('\r\n');
            const ts   = new Date().toISOString().slice(0,19).replace(/[:T]/g,'-');
            const name = 'epm_' + currentTable + '_' + ts + '.csv';
            dlBlob(csv, name);
            setStatus('Export termine : ' + fmt((json.rows || []).length) + ' ligne(s).', 'success');
        } catch (e) {
            setStatus('Erreur export : ' + e.message, 'danger');
        } finally {
            exportBtn.disabled  = false;
            exportBtn.innerHTML = '<i class="fas fa-file-csv mr-1"></i>Exporter CSV';
        }
    });

    /* ── Export stats CSV ── */
    exportStatsBtn.addEventListener('click', function () {
        if (!lastStats) return;
        const ec = v => '"' + String(v == null ? '' : v).replace(/"/g, '""') + '"';
        const lines = [['rubrique', 'valeur', 'nombre'].map(ec).join(';')];
        (lastStats.stats_aff   || []).forEach(r => lines.push([ec('Unite Affectation'), ec(r.val), ec(r.n)].join(';')));
        (lastStats.stats_bank  || []).forEach(r => lines.push([ec('Banque'),            ec(r.val), ec(r.n)].join(';')));
        (lastStats.stats_grade || []).forEach(r => lines.push([ec('Grade'),             ec(r.val), ec(r.n)].join(';')));
        const csv  = '\uFEFF' + lines.join('\r\n');
        const ts   = new Date().toISOString().slice(0,19).replace(/[:T]/g,'-');
        dlBlob(csv, 'epm_stats_' + currentTable + '_' + ts + '.csv');
    });

    function dlBlob(csv, filename) {
        const blob = new Blob([csv], { type:'text/csv;charset=utf-8;' });
        const a    = document.createElement('a');
        a.href     = URL.createObjectURL(blob);
        a.download = filename;
        document.body.appendChild(a); a.click(); document.body.removeChild(a);
        URL.revokeObjectURL(a.href);
    }

    /* ── Row click → modal historique ─────────────────────────────────── */

    let modalHistoryData = null;

    const personModal       = document.getElementById('personModal');
    const personModalBody   = document.getElementById('personModalBody');
    const modalPersonTitle  = document.getElementById('modalPersonTitle');
    const modalPresenceCount= document.getElementById('modalPresenceCount');
    const modalExportBtn    = document.getElementById('modalExportBtn');

    epmTbody.addEventListener('click', async function (e) {
        const tr = e.target.closest('tr[data-matricule]');
        if (!tr) return;
        const mat = tr.dataset.matricule;
        if (!mat) return;

        modalPersonTitle.textContent  = 'Chargement...';
        modalPresenceCount.textContent = '';
        modalExportBtn.style.display  = 'none';
        modalHistoryData = null;
        personModalBody.innerHTML =
            '<div class="text-center py-5 text-muted">' +
            '<i class="fas fa-spinner fa-spin fa-2x"></i>' +
            '<div class="mt-2">Recherche du matricule <strong>' + esc(mat) + '</strong> dans tous les EPM...</div></div>';

        $(personModal).modal('show');

        try {
            const json = await postJson({ ajax: 'get_person_history', matricule: mat }, 300000);
            if (!json.success) {
                personModalBody.innerHTML = '<div class="alert alert-danger m-3">' + esc(json.message || 'Erreur.') + '</div>';
                return;
            }
            modalHistoryData = json;
            renderModalContent(json);
        } catch (err) {
            personModalBody.innerHTML = '<div class="alert alert-danger m-3">Erreur réseau : ' + esc(err.message) + '</div>';
        }
    });

    function renderModalContent(json) {
        const entries = json.entries || [];
        const mat     = json.matricule || '';

        /* Résumé identitaire : nom + grade depuis la première entrée qui les a */
        const withNom   = entries.find(e => e.nom)   || {};
        const withGrade = entries.find(e => e.grade) || {};
        const nom   = withNom.nom     || '';
        const grade = withGrade.grade || '';

        modalPersonTitle.innerHTML =
            '<i class="fas fa-id-card mr-2"></i>Matricule <strong>' + esc(mat) + '</strong>' +
            (nom   ? ' &mdash; ' + esc(nom) : '') +
            (grade ? ' <span class="badge badge-light border ml-1">' + esc(grade) + '</span>' : '');

        if (!entries.length) {
            personModalBody.innerHTML =
                '<div class="alert alert-warning m-3">' +
                '<i class="fas fa-search mr-1"></i>Ce matricule n\'a pas ete trouve dans les tables EPM disponibles.</div>';
            modalPresenceCount.textContent = 'Absent de tous les EPM.';
            return;
        }

        modalPresenceCount.textContent = 'Present dans ' + entries.length + ' table(s) EPM.';
        modalExportBtn.style.display   = '';

        const BLOCKED_PATTERNS = /MIL_BLOQUES_IG|MIL_INACTIFS|BLOQUES_EMG/i;

        const tableRows = entries.map(function (e) {
            const aff = e.affectation || '';
            const isBlocked = aff !== '' && BLOCKED_PATTERNS.test(aff);
            const rowCls = isBlocked ? ' class="table-danger"' : '';
            const affBadge = isBlocked
                ? '<span class="badge badge-danger" title="' + esc(aff) + '">' + esc(aff) + '</span>'
                : esc(aff || '-');
            return '<tr' + rowCls + '>' +
                '<td class="font-weight-bold text-dark">' + esc(e._label || e._table || '') + '</td>' +
                '<td>' + esc(e.nom    || '-') + '</td>' +
                '<td>' + esc(e.nom_ben|| '-') + '</td>' +
                '<td><i class="fas fa-university text-muted mr-1"></i>' + esc(e.banque || '-') + '</td>' +
                '<td>' + affBadge + '</td>' +
                '<td>' + esc(e.grade  || '-') + '</td>' +
                '</tr>';
        }).join('');

        personModalBody.innerHTML =
            '<div class="table-responsive">' +
            '<table class="table table-sm table-bordered table-hover mb-0">' +
            '<thead class="thead-dark"><tr>' +
            '<th>Mois / Table</th><th>Nom</th><th>Nom BEN</th>' +
            '<th>Banque</th><th>Unite Affectation</th><th>Grade</th>' +
            '</tr></thead>' +
            '<tbody>' + tableRows + '</tbody>' +
            '</table></div>';
    }

    modalExportBtn.addEventListener('click', function () {
        if (!modalHistoryData) return;
        const mat     = modalHistoryData.matricule || '';
        const entries = modalHistoryData.entries   || [];
        const ec = v  => '"' + String(v == null ? '' : v).replace(/"/g, '""') + '"';
        const hdrs = ['Mois','Matricule','Nom','Nom BEN','Banque','Unite Affectation','Grade'];
        const lines = [hdrs.map(ec).join(';')];
        entries.forEach(function (e) {
            lines.push([
                ec(e._label || e._table), ec(mat),
                ec(e.nom || ''), ec(e.nom_ben || ''),
                ec(e.banque || ''), ec(e.affectation || ''), ec(e.grade || '')
            ].join(';'));
        });
        dlBlob('\uFEFF' + lines.join('\r\n'), 'historique_' + mat.replace(/[^a-zA-Z0-9_]/g,'_') + '.csv');
    });

    /* ── Init ── */
    loadTables();
})();
</script>
<?php render_page_footer(); ?>
