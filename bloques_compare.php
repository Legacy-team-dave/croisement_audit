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

define('BC_CACHE_TTL',  300);
define('BC_CACHE_FILE', __DIR__ . DIRECTORY_SEPARATOR . 'cache' . DIRECTORY_SEPARATOR . 'bloques_compare_cache.json');

/* ── Patterns indicateurs de blocage IG (Inspectorat General) ─────────── */
$BC_TARGET_PATTERNS = ['MIL_BLOQUES_IG', 'MIL_INACTIFS_INT_BLOQUES_IG', 'MIL_INACTIFS_BLOQUES_IG'];

/* ── Patterns blocage EMG (Etat Major General) ─────────────────────────── */
$BC_EMG_PATTERNS = ['GSON_GOMA_BLOQUES_EMG'];

$BC_MONTH_LABELS_FR = [
    1  => 'Janvier',   2  => 'Fevrier',  3  => 'Mars',
    4  => 'Avril',     5  => 'Mai',      6  => 'Juin',
    7  => 'Juillet',   8  => 'Aout',     9  => 'Septembre',
    10 => 'Octobre',   11 => 'Novembre', 12 => 'Decembre',
];

$BC_MONTH_NAME_MAP = [
    'septembre' => 9,  'october'  => 10, 'november' => 11, 'december' => 12,
    'february'  => 2,  'janvier'  => 1,  'fevrier'  => 2,  'juillet'  => 7,
    'decembre'  => 12, 'novembre' => 11, 'january'  => 1,  'march'    => 3,
    'august'    => 8,  'octobre'  => 10, 'april'    => 4,  'aout'     => 8,
    'juin'      => 6,  'mars'     => 3,  'july'     => 7,  'june'     => 6,
    'mai'       => 5,  'may'      => 5,  'jan'      => 1,  'feb'      => 2,
    'mar'       => 3,  'apr'      => 4,  'jun'      => 6,  'jul'      => 7,
    'aug'       => 8,  'sep'      => 9,  'oct'      => 10, 'nov'      => 11,
    'dec'       => 12, 'avr'      => 4,  'fev'      => 2,  'juil'     => 7,
];

/* ── Cache I/O ─────────────────────────────────────────────────────────── */

function bc_ensure_cache_dir(): void {
    $dir = dirname(BC_CACHE_FILE);
    if (!is_dir($dir)) {
        @mkdir($dir, 0777, true);
    }
}

function bc_load_cache(): array {
    if (!is_file(BC_CACHE_FILE)) {
        return [];
    }
    $json = @file_get_contents(BC_CACHE_FILE);
    if ($json === false || $json === '') {
        return [];
    }
    $arr = json_decode($json, true);
    return is_array($arr) ? $arr : [];
}

function bc_save_cache(array $cache): void {
    bc_ensure_cache_dir();
    $json = json_encode($cache, JSON_UNESCAPED_UNICODE);
    if ($json !== false) {
        @file_put_contents(BC_CACHE_FILE, $json, LOCK_EX);
    }
}

/* ── Utilitaires DB ────────────────────────────────────────────────────── */

function bc_get_table_update_ts($conn, string $table): int {
    $sql = "SELECT IFNULL(UNIX_TIMESTAMP(UPDATE_TIME), 0) AS ut
            FROM information_schema.TABLES
            WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ? LIMIT 1";
    $stmt = $conn->prepare($sql);
    if (!$stmt) {
        return 0;
    }
    $schema = DB_NAME;
    $stmt->bind_param('ss', $schema, $table);
    $stmt->execute();
    $res = $stmt->get_result();
    $row = $res ? $res->fetch_assoc() : null;
    $stmt->close();
    return (int)($row['ut'] ?? 0);
}

function bc_detect_month_from_table(string $name, array $month_name_map): ?array {
    $s = strtolower($name);

    if (preg_match('/_(\d{4})_(\d{1,2})(?:_|$)/', $s, $m)) {
        $month = (int)$m[2];
        if ($month >= 1 && $month <= 12) {
            return ['year' => (int)$m[1], 'month' => $month];
        }
    }
    if (preg_match('/_(\d{1,2})_(\d{4})(?:_|$)/', $s, $m)) {
        $month = (int)$m[1];
        if ($month >= 1 && $month <= 12) {
            return ['year' => (int)$m[2], 'month' => $month];
        }
    }
    if (preg_match('/_(\d{4})(\d{2})(?:_|$)/', $s, $m)) {
        $month = (int)$m[2];
        if ($month >= 1 && $month <= 12) {
            return ['year' => (int)$m[1], 'month' => $month];
        }
    }

    $names_sorted = array_keys($month_name_map);
    usort($names_sorted, static fn($a, $b) => strlen($b) - strlen($a));
    foreach ($names_sorted as $mn) {
        if (strpos($s, $mn) !== false) {
            $month = $month_name_map[$mn];
            $year  = null;
            if (preg_match('/(\d{4})/', $s, $ym)) {
                $year = (int)$ym[1];
            }
            return ['year' => $year, 'month' => $month];
        }
    }

    return null;
}

/* ── Chargement des tables EPM ─────────────────────────────────────────── */

function bc_get_epm_tables($conn, array $month_name_map, array $month_labels_fr): array {
    $sql = "SELECT TABLE_NAME, IFNULL(TABLE_ROWS, 0) AS tr
            FROM information_schema.TABLES
            WHERE TABLE_SCHEMA = ? AND LOWER(TABLE_NAME) LIKE 'epm%'
            ORDER BY TABLE_NAME";
    $stmt = $conn->prepare($sql);
    if (!$stmt) {
        return [];
    }
    $schema = DB_NAME;
    $stmt->bind_param('s', $schema);
    $stmt->execute();
    $res = $stmt->get_result();

    $tables = [];
    while ($row = $res->fetch_assoc()) {
        $name = (string)$row['TABLE_NAME'];
        $mi   = bc_detect_month_from_table($name, $month_name_map);
        $lbl  = $name;
        if ($mi) {
            $lbl = ($month_labels_fr[$mi['month']] ?? ('M' . $mi['month']));
            if (!empty($mi['year'])) {
                $lbl .= ' ' . $mi['year'];
            }
        }
        $tables[] = [
            'name'       => $name,
            'label'      => $lbl,
            'rows'       => (int)$row['tr'],
            'month_info' => $mi,
        ];
    }
    $stmt->close();

    /* Tri chronologique : tables avec date en tête, puis alphabétique */
    usort($tables, static function ($a, $b) {
        $ma = $a['month_info'];
        $mb = $b['month_info'];
        if ($ma && $mb) {
            $ya = (int)($ma['year'] ?? 0);
            $yb = (int)($mb['year'] ?? 0);
            if ($ya !== $yb) {
                return $ya - $yb;
            }
            return (int)$ma['month'] - (int)$mb['month'];
        }
        if ($ma) {
            return -1;
        }
        if ($mb) {
            return 1;
        }
        return strcmp($a['name'], $b['name']);
    });

    return $tables;
}

/* ── Détection des colonnes ────────────────────────────────────────────── */

function bc_get_table_columns($conn, string $table): array {
    $sql = "SELECT COLUMN_NAME
            FROM information_schema.COLUMNS
            WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ?
            ORDER BY ORDINAL_POSITION";
    $stmt = $conn->prepare($sql);
    if (!$stmt) {
        return [];
    }
    $schema = DB_NAME;
    $stmt->bind_param('ss', $schema, $table);
    $stmt->execute();
    $res  = $stmt->get_result();
    $cols = [];
    while ($row = $res->fetch_assoc()) {
        $cols[] = (string)$row['COLUMN_NAME'];
    }
    $stmt->close();
    return $cols;
}

function bc_detect_matricule_col(array $cols): ?string {
    foreach ($cols as $c) {
        if (strtolower(trim($c)) === 'matricule') {
            return $c;
        }
    }
    return null;
}

function bc_detect_name_col(array $cols): ?string {
    $priority = ['nom_mil', 'nom_prenom', 'nom_complet', 'noms', 'nom', 'name', 'full_name'];
    foreach ($priority as $candidate) {
        foreach ($cols as $c) {
            if (strcasecmp($c, $candidate) === 0) {
                return $c;
            }
        }
    }
    foreach ($cols as $c) {
        if ($c !== '' && preg_match('/nom|name/i', $c) && !preg_match('/ben|benef/i', $c)) {
            return $c;
        }
    }
    return null;
}

/**
 * Detecte la colonne "Intitule Unite Affectation" (ou equivalent).
 * C'est dans cette colonne que figurent les codes de statut bloque / paye.
 */
function bc_detect_affectation_col(array $cols): ?string {
    $exact = [
        'intitule_unite_affectation',
        'intitule unite affectation',
        'unite_affectation',
        'unite affectation',
        'affectation_unite',
        'affectation unite',
    ];
    foreach ($exact as $candidate) {
        foreach ($cols as $c) {
            if (strcasecmp(trim($c), $candidate) === 0) {
                return $c;
            }
        }
    }
    /* Correspondance partielle : toute colonne contenant "affectation" */
    foreach ($cols as $c) {
        if (preg_match('/affectation/i', $c)) {
            return $c;
        }
    }
    return null;
}

function bc_detect_bank_col(array $cols): ?string {
    $priority = ['intitule_banque', 'nom_banque', 'banque', 'bank_name', 'bank'];
    foreach ($priority as $candidate) {
        foreach ($cols as $c) {
            if (strcasecmp($c, $candidate) === 0) {
                return $c;
            }
        }
    }
    foreach ($cols as $c) {
        if ($c !== '' && preg_match('/banq|bank/i', $c)) {
            return $c;
        }
    }
    return null;
}

/* ── Extraction des bloqués d'une table ────────────────────────────────── */

/**
 * Retourne [matricule => nom] pour tous les bloqués de la table.
 * Utilise un cache JSON pour éviter de relire une table inchangée.
 */
function bc_get_blocked_set($conn, string $table, array $target_patterns, array $emg_patterns = []): array {
    $table = sanitize_ident($table);
    if ($table === '') {
        return [];
    }

    /* ── Cache ── */
    $update_ts = bc_get_table_update_ts($conn, $table);
    $cache_key = DB_NAME . '|v4|' . $table;
    $cache     = bc_load_cache();
    $entry     = $cache[$cache_key] ?? null;

    if (is_array($entry)) {
        $age     = time() - (int)($entry['created_at'] ?? 0);
        $same_ts = (int)($entry['update_ts'] ?? -1) === $update_ts;
        if ($age <= BC_CACHE_TTL && $same_ts && is_array($entry['set'] ?? null)) {
            return $entry['set'];
        }
    }

    /* ── Lecture DB ── */
    $cols    = bc_get_table_columns($conn, $table);
    $mat_col = bc_detect_matricule_col($cols);
    if (!$mat_col) {
        return [];
    }
    $name_col        = bc_detect_name_col($cols);
    $bank_col        = bc_detect_bank_col($cols);
    $affectation_col = bc_detect_affectation_col($cols);
    $mat_col_lc      = strtolower(trim($mat_col));
    $all_patterns    = array_merge(array_values($target_patterns), array_values($emg_patterns));

    /* Construction du WHERE et du CASE type_blocage :
     * - Colonne Unite Affectation trouvee : IN() exact sur les deux familles IG + EMG.
     *   Un CASE WHEN distingue le type dans le SELECT (plus rapide qu'un LIKE).
     * - Sinon : fallback LIKE sur toutes les colonnes (tables a structure atypique). */
    $where_parts    = [];
    $params         = [];
    $types          = '';
    $case_type_expr = '"" AS type_blocage';

    if ($affectation_col !== null) {
        $col_expr = 'TRIM(CAST(' . quote_ident($affectation_col) . ' AS CHAR))';
        $ph_ig    = implode(', ', array_fill(0, count($target_patterns), '?'));
        $ph_all   = implode(', ', array_fill(0, count($all_patterns),    '?'));

        if (!empty($emg_patterns)) {
            $ph_emg         = implode(', ', array_fill(0, count($emg_patterns), '?'));
            $case_type_expr = 'MAX(CASE'
                . ' WHEN ' . $col_expr . ' IN (' . $ph_ig  . ") THEN 'IG'"
                . ' WHEN ' . $col_expr . ' IN (' . $ph_emg . ") THEN 'EMG'"
                . " ELSE 'INCONNU' END) AS type_blocage";
            /* Ordre des params = ordre d'apparition dans le SQL :
             * CASE IG, CASE EMG, WHERE all */
            $params = array_merge(
                array_values($target_patterns),
                array_values($emg_patterns),
                $all_patterns
            );
        } else {
            $case_type_expr = 'MAX(CASE'
                . ' WHEN ' . $col_expr . ' IN (' . $ph_ig . ") THEN 'IG'"
                . " ELSE 'INCONNU' END) AS type_blocage";
            $params = array_merge(array_values($target_patterns), $all_patterns);
        }

        $where_parts = [$col_expr . ' IN (' . $ph_all . ')'];
        $types       = str_repeat('s', count($params));
    } else {
        /* Fallback LIKE : toutes les colonnes sauf matricule, patterns IG + EMG */
        $search_cols = array_values(array_filter(
            $cols,
            static fn($c) => strtolower(trim($c)) !== $mat_col_lc
        ));
        if (empty($search_cols)) {
            return [];
        }
        foreach ($search_cols as $col) {
            foreach ($all_patterns as $pattern) {
                $where_parts[] = 'CAST(' . quote_ident($col) . ' AS CHAR) LIKE ?';
                $params[]      = '%' . $pattern . '%';
                $types        .= 's';
            }
        }
    }

    $select = 'TRIM(CAST(' . quote_ident($mat_col) . ' AS CHAR)) AS mat';
    if ($name_col) {
        $select .= ', MAX(NULLIF(TRIM(CAST(' . quote_ident($name_col) . ' AS CHAR)), "")) AS nom';
    } else {
        $select .= ', "" AS nom';
    }
    if ($bank_col) {
        $select .= ', MAX(NULLIF(TRIM(CAST(' . quote_ident($bank_col) . ' AS CHAR)), "")) AS banque';
    } else {
        $select .= ', "" AS banque';
    }
    $select .= ', ' . $case_type_expr;

    $sql = 'SELECT ' . $select
        . ' FROM '    . quote_ident($table)
        . ' WHERE '   . quote_ident($mat_col) . ' IS NOT NULL'
        . ' AND TRIM(CAST(' . quote_ident($mat_col) . ' AS CHAR)) <> ""'
        . ' AND ('    . implode(' OR ', $where_parts) . ')'
        . ' GROUP BY TRIM(CAST(' . quote_ident($mat_col) . ' AS CHAR))';

    $stmt = $conn->prepare($sql);
    if (!$stmt) {
        return [];
    }

    if (!empty($params)) {
        $stmt->bind_param($types, ...$params);
    }
    $stmt->execute();
    $res = $stmt->get_result();

    $out = [];
    while ($row = $res->fetch_assoc()) {
        $m = trim((string)($row['mat'] ?? ''));
        if ($m === '') {
            continue;
        }
        $out[$m] = [
            'nom'          => trim((string)($row['nom']          ?? '')),
            'banque'       => trim((string)($row['banque']       ?? '')),
            'type_blocage' => trim((string)($row['type_blocage'] ?? '')),
        ];
    }
    $stmt->close();

    /* Mise en cache */
    $cache[$cache_key] = [
        'created_at' => time(),
        'update_ts'  => $update_ts,
        'set'        => $out,
    ];
    bc_save_cache($cache);

    return $out;
}

/* ── Tous les matricules d'une table (bloqués + non-bloqués) ───────────── */

/**
 * Retourne [matricule => true] pour TOUS les matricules présents dans la table,
 * indépendamment du statut. Utilisé pour détecter les absents absolus de A.
 */
function bc_get_all_matricules_set($conn, string $table): array {
    $table = sanitize_ident($table);
    if ($table === '') {
        return [];
    }

    $update_ts = bc_get_table_update_ts($conn, $table);
    $cache_key = DB_NAME . '|all|' . $table;
    $cache     = bc_load_cache();
    $entry     = $cache[$cache_key] ?? null;

    if (is_array($entry)) {
        $age     = time() - (int)($entry['created_at'] ?? 0);
        $same_ts = (int)($entry['update_ts'] ?? -1) === $update_ts;
        if ($age <= BC_CACHE_TTL && $same_ts && is_array($entry['set'] ?? null)) {
            return $entry['set'];
        }
    }

    $cols    = bc_get_table_columns($conn, $table);
    $mat_col = bc_detect_matricule_col($cols);
    if (!$mat_col) {
        return [];
    }

    $sql = 'SELECT DISTINCT TRIM(CAST(' . quote_ident($mat_col) . ' AS CHAR)) AS mat'
        . ' FROM '  . quote_ident($table)
        . ' WHERE ' . quote_ident($mat_col) . ' IS NOT NULL'
        . ' AND TRIM(CAST(' . quote_ident($mat_col) . ' AS CHAR)) <> ""';

    $res = $conn->query($sql);
    if (!$res) {
        return [];
    }

    $out = [];
    while ($row = $res->fetch_assoc()) {
        $m = trim((string)($row['mat'] ?? ''));
        if ($m !== '') {
            $out[$m] = true;
        }
    }

    $cache[$cache_key] = [
        'created_at' => time(),
        'update_ts'  => $update_ts,
        'set'        => $out,
    ];
    bc_save_cache($cache);

    return $out;
}

/* ── Banque courante d'une liste de matricules dans une table ──────────── */

/**
 * Retourne [matricule => banque] pour les matricules donnés dans la table.
 * Utilisé pour récupérer la banque de destination après déblocage (table B).
 */
function bc_get_bank_for_matricules($conn, string $table, array $matricules): array {
    $table = sanitize_ident($table);
    if ($table === '' || empty($matricules)) {
        return [];
    }

    $cols     = bc_get_table_columns($conn, $table);
    $mat_col  = bc_detect_matricule_col($cols);
    if (!$mat_col) {
        return [];
    }
    $bank_col = bc_detect_bank_col($cols);
    if (!$bank_col) {
        return [];
    }

    $ph   = implode(', ', array_fill(0, count($matricules), '?'));
    $sql  = 'SELECT TRIM(CAST(' . quote_ident($mat_col)  . ' AS CHAR)) AS mat'
          . ', MAX(NULLIF(TRIM(CAST(' . quote_ident($bank_col) . ' AS CHAR)), "")) AS banque'
          . ' FROM '   . quote_ident($table)
          . ' WHERE TRIM(CAST(' . quote_ident($mat_col) . ' AS CHAR)) IN (' . $ph . ')'
          . ' GROUP BY TRIM(CAST(' . quote_ident($mat_col) . ' AS CHAR))';

    $stmt = $conn->prepare($sql);
    if (!$stmt) {
        return [];
    }
    $types = str_repeat('s', count($matricules));
    $stmt->bind_param($types, ...array_values($matricules));
    $stmt->execute();
    $res = $stmt->get_result();

    $out = [];
    while ($row = $res->fetch_assoc()) {
        $m = trim((string)($row['mat'] ?? ''));
        if ($m !== '') {
            $out[$m] = trim((string)($row['banque'] ?? ''));
        }
    }
    $stmt->close();
    return $out;
}

/* ── Comparaison entre deux tables ─────────────────────────────────────── */

function bc_compare($conn, string $table_a, string $table_b, array $target_patterns, array $emg_patterns = []): array {
    $table_a = sanitize_ident($table_a);
    $table_b = sanitize_ident($table_b);

    if ($table_a === '' || $table_b === '') {
        return ['success' => false, 'message' => 'Nom de table invalide.'];
    }
    if ($table_a === $table_b) {
        return ['success' => false, 'message' => 'Veuillez choisir deux tables differentes.'];
    }

    $set_a  = bc_get_blocked_set($conn, $table_a, $target_patterns, $emg_patterns);
    $set_b  = bc_get_blocked_set($conn, $table_b, $target_patterns, $emg_patterns);
    $all_a  = bc_get_all_matricules_set($conn, $table_a);

    /* Opérations ensemblistes en O(n) avec array_flip */
    $keys_a = array_flip(array_keys($set_a));
    $keys_b = array_flip(array_keys($set_b));

    /* Nouvellement bloqués : bloqués dans B mais pas bloqués dans A */
    $nouveaux = [];
    foreach ($set_b as $m => $info) {
        if (!isset($keys_a[$m])) {
            $nouveaux[] = [
                'matricule'    => $m,
                'nom'          => $info['nom'],
                'banque'       => $info['banque'],
                'type_blocage' => $info['type_blocage'] ?? '',
            ];
        }
    }

    /* Absents de A : bloqués dans B mais complètement absents de A */
    $absents = [];
    foreach ($set_b as $m => $info) {
        if (!isset($all_a[$m])) {
            $absents[] = [
                'matricule'    => $m,
                'nom'          => $info['nom'],
                'banque'       => $info['banque'],
                'type_blocage' => $info['type_blocage'] ?? '',
            ];
        }
    }

    /* Débloqués : bloqués dans A mais pas bloqués dans B */
    $debloques = [];
    foreach ($set_a as $m => $info) {
        if (!isset($keys_b[$m])) {
            $debloques[] = [
                'matricule'    => $m,
                'nom'          => $info['nom'],
                'banque'       => $info['banque'],
                'type_blocage' => $info['type_blocage'] ?? '',
            ];
        }
    }

    /* Toujours bloqués : bloqués dans A et dans B */
    $toujours = [];
    foreach ($set_a as $m => $info) {
        if (isset($keys_b[$m])) {
            $nom = $info['nom'] !== '' ? $info['nom'] : ($set_b[$m]['nom'] ?? '');
            $toujours[] = [
                'matricule'    => $m,
                'nom'          => $nom,
                'banque'       => $info['banque'],
                'type_blocage' => $info['type_blocage'] ?? '',
            ];
        }
    }

    /* Tri alphabétique par matricule dans chaque catégorie */
    $sort_fn = static function ($x, $y) {
        return strnatcasecmp((string)$x['matricule'], (string)$y['matricule']);
    };
    usort($nouveaux,  $sort_fn);
    usort($absents,   $sort_fn);
    usort($debloques, $sort_fn);
    usort($toujours,  $sort_fn);

    /* Banque dans table B pour les débloqués (nouvelle banque après déblocage) */
    $debloques_mats   = array_column($debloques, 'matricule');
    $bank_b_debloques = !empty($debloques_mats)
        ? bc_get_bank_for_matricules($conn, $table_b, $debloques_mats)
        : [];
    foreach ($debloques as &$d) {
        $d['banque_b'] = $bank_b_debloques[$d['matricule']] ?? '';
    }
    unset($d);

    $cnt_a   = count($set_a);
    $cnt_b   = count($set_b);
    $ig_a    = count(array_filter($set_a, static fn($i) => $i['type_blocage'] === 'IG'));
    $emg_a   = count(array_filter($set_a, static fn($i) => $i['type_blocage'] === 'EMG'));
    $ig_b    = count(array_filter($set_b, static fn($i) => $i['type_blocage'] === 'IG'));
    $emg_b   = count(array_filter($set_b, static fn($i) => $i['type_blocage'] === 'EMG'));
    $delta   = $cnt_b - $cnt_a;
    $var_pct = $cnt_a > 0 ? round(($delta / $cnt_a) * 100, 1) : null;

    return [
        'success'       => true,
        'count_a'       => $cnt_a,
        'count_b'       => $cnt_b,
        'ig_count_a'    => $ig_a,
        'emg_count_a'   => $emg_a,
        'ig_count_b'    => $ig_b,
        'emg_count_b'   => $emg_b,
        'delta'         => $delta,
        'variation_pct' => $var_pct,
        'ig_delta'      => $ig_b - $ig_a,
        'emg_delta'     => $emg_b - $emg_a,
        'nouveaux'      => $nouveaux,
        'absents'       => $absents,
        'debloques'     => $debloques,
        'toujours'      => $toujours,
        'cache_used'    => false,
    ];
}

/* ── Résumé mensuel : nombre de bloqués par table/mois ────────────────── */

function bc_get_monthly_blocked_summary($conn, array $target_patterns, array $emg_patterns, array $month_labels_fr, array $month_name_map): array {
    $tables  = bc_get_epm_tables($conn, $month_name_map, $month_labels_fr);
    $summary = [];
    $prev_total = null;
    foreach ($tables as $t) {
        $set     = bc_get_blocked_set($conn, $t['name'], $target_patterns, $emg_patterns);
        $ig_cnt  = 0;
        $emg_cnt = 0;
        foreach ($set as $info) {
            if ($info['type_blocage'] === 'IG')      $ig_cnt++;
            elseif ($info['type_blocage'] === 'EMG') $emg_cnt++;
        }
        $total  = count($set);
        $delta  = $prev_total !== null ? $total - $prev_total : null;
        $summary[] = [
            'table'      => $t['name'],
            'label'      => $t['label'],
            'total'      => $total,
            'ig'         => $ig_cnt,
            'emg'        => $emg_cnt,
            'delta'      => $delta,
            'month_info' => $t['month_info'],
        ];
        $prev_total = $total;
    }
    return $summary;
}

/* ── Connexion DB ──────────────────────────────────────────────────────── */

[$conn, $db_error] = db_connect();

/* ── Point d'entrée AJAX ───────────────────────────────────────────────── */

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['ajax'])) {
    header('Content-Type: application/json; charset=utf-8');

    if (!$conn) {
        echo json_encode(['success' => false, 'message' => $db_error], JSON_UNESCAPED_UNICODE);
        exit;
    }

    $action = (string)($_POST['ajax'] ?? '');

    /* Liste des tables EPM */
    if ($action === 'get_tables') {
        $tables = bc_get_epm_tables($conn, $BC_MONTH_NAME_MAP, $BC_MONTH_LABELS_FR);
        echo json_encode(['success' => true, 'tables' => $tables], JSON_UNESCAPED_UNICODE);
        exit;
    }

    /* Comparaison */
    if ($action === 'compare_bloques') {
        $table_a = sanitize_ident($_POST['table_a'] ?? '');
        $table_b = sanitize_ident($_POST['table_b'] ?? '');

        if ($table_a === '' || $table_b === '') {
            echo json_encode(['success' => false, 'message' => 'Parametres manquants.'], JSON_UNESCAPED_UNICODE);
            exit;
        }

        $result = bc_compare($conn, $table_a, $table_b, $BC_TARGET_PATTERNS, $BC_EMG_PATTERNS);
        echo json_encode($result, JSON_UNESCAPED_UNICODE);
        exit;
    }

    /* Résumé mensuel */
    if ($action === 'get_monthly_summary') {
        $summary = bc_get_monthly_blocked_summary($conn, $BC_TARGET_PATTERNS, $BC_EMG_PATTERNS, $BC_MONTH_LABELS_FR, $BC_MONTH_NAME_MAP);
        echo json_encode(['success' => true, 'summary' => $summary], JSON_UNESCAPED_UNICODE);
        exit;
    }

    echo json_encode(['success' => false, 'message' => 'Action inconnue.'], JSON_UNESCAPED_UNICODE);
    exit;
}
?>
<?php render_html_head(
    'Comparaison Bloques | Croisement Audit',
    "        .hero{border:1px solid rgba(47,60,31,.25);background:linear-gradient(120deg,rgba(47,60,31,.92),rgba(108,122,58,.9));color:#fff;border-radius:.55rem;overflow:hidden;position:relative;}\n" .
    "        .hero:after{content:'';position:absolute;right:0;top:0;bottom:0;width:170px;background:url('img/Drapeau_drc.png') center/cover no-repeat;opacity:.2;}\n" .
    "        .result-table td,.result-table th{white-space:nowrap;font-size:.83rem;}\n" .
    "        .nav-tabs .nav-link.active{font-weight:600;}\n" .
    "        #filterBar{max-width:320px;}\n" .
    "        .badge-count{font-size:.9rem;vertical-align:middle;margin-left:.4rem;}
        tr.row-emg{background-color:rgba(255,193,7,.08)!important;}
        tr.row-emg td{color:#856404;}
        .kpi-var{transition:background .35s;}
        .delta-pos{color:#dc3545;font-weight:700;}
        .delta-neg{color:#28a745;font-weight:700;}
        .delta-zero{color:#6c757d;}
        .info-box-sm .info-box-icon{width:55px;line-height:55px;font-size:1.2rem;}
        .info-box-sm .info-box-content{padding:7px 10px;}
        tr.row-summary-cur{background:rgba(0,123,255,.07)!important;font-weight:600;}"
); ?>
    <nav class="main-header navbar navbar-expand navbar-white navbar-light border-bottom-0">
        <ul class="navbar-nav">
            <li class="nav-item"><a class="nav-link" data-widget="pushmenu" href="#" role="button"><i class="fas fa-bars"></i></a></li>
            <li class="nav-item d-none d-sm-inline-block"><span class="nav-link font-weight-bold">Comparaison Bloques</span></li>
        </ul>
        <ul class="navbar-nav ml-auto">
            <li class="nav-item"><span class="nav-link text-muted small"><i class="far fa-calendar-alt mr-1"></i><?php echo date('d/m/Y'); ?></span></li>
        </ul>
    </nav>

    <?php render_sidebar('compare_bloques'); ?>

    <div class="content-wrapper">
        <div class="content-header">
            <div class="container-fluid">
                <div class="row mb-2">
                    <div class="col-sm-7">
                        <h1 class="m-0">Comparaison des bloques entre deux mois</h1>
                        <small class="text-muted">Identifie les nouvellement bloques, les debloques et ceux toujours bloques</small>
                    </div>
                    <div class="col-sm-5">
                        <ol class="breadcrumb float-sm-right">
                            <li class="breadcrumb-item"><a href="index.php">Accueil</a></li>
                            <li class="breadcrumb-item active">Comparaison Bloques</li>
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
                    <h4 class="mb-1">Suivi de l'evolution des bloques</h4>
                    <div class="small" style="max-width:760px;opacity:.92;">
                        Selectionnez deux mois (Mois A = reference, Mois B = comparaison) pour identifier :
                        qui est nouvellement bloque dans B (type IG ou EMG), qui a ete debloque, qui reste bloque dans les deux,
                        et qui est present dans B mais totalement absent de A.
                        La banque de paiement et le type de blocage (IG / EMG) sont indiques pour chaque militaire.
                    </div>
                </div>

                <!-- Parametres -->
                <div class="card card-outline card-primary">
                    <div class="card-header">
                        <h3 class="card-title"><i class="fas fa-sliders-h mr-2"></i>Parametres de comparaison</h3>
                    </div>
                    <div class="card-body">
                        <div class="row">
                            <div class="col-md-4 mb-2">
                                <label class="font-weight-bold text-muted small text-uppercase">Mois A <span class="text-secondary">(reference)</span></label>
                                <select id="tableA" class="form-control">
                                    <option value="">-- Chargement... --</option>
                                </select>
                            </div>
                            <div class="col-md-4 mb-2">
                                <label class="font-weight-bold text-muted small text-uppercase">Mois B <span class="text-secondary">(comparaison)</span></label>
                                <select id="tableB" class="form-control">
                                    <option value="">-- Chargement... --</option>
                                </select>
                            </div>
                            <div class="col-md-4 mb-2 d-flex align-items-end" style="gap:.4rem;">
                                <button id="compareBtn" class="btn btn-primary flex-grow-1" disabled>
                                    <i class="fas fa-exchange-alt mr-1"></i>Comparer
                                </button>
                                <button id="exportAllBtn" class="btn btn-success" disabled title="Exporter toutes les categories en CSV">
                                    <i class="fas fa-file-csv mr-1"></i>CSV
                                </button>
                            </div>
                        </div>
                        <div id="statusBar" class="small text-muted mt-2">En attente de selection.</div>
                    </div>
                </div>

                <!-- KPIs -->
                <div class="row">
                    <div class="col-xl-2 col-md-4">
                        <div class="small-box bg-secondary">
                            <div class="inner"><h3 id="kpiA">0</h3><p>Bloques Mois A</p></div>
                            <div class="icon"><i class="fas fa-lock"></i></div>
                        </div>
                    </div>
                    <div class="col-xl-2 col-md-4">
                        <div class="small-box bg-secondary">
                            <div class="inner"><h3 id="kpiB">0</h3><p>Bloques Mois B</p></div>
                            <div class="icon"><i class="fas fa-lock"></i></div>
                        </div>
                    </div>
                    <div class="col-xl-2 col-md-4">
                        <div class="small-box kpi-var bg-secondary" id="kpiVarBox">
                            <div class="inner"><h3 id="kpiVar">&mdash;</h3><p>Variation <small id="kpiVarPct" class="font-weight-bold"></small></p></div>
                            <div class="icon"><i class="fas fa-chart-line"></i></div>
                        </div>
                    </div>
                    <div class="col-xl-2 col-md-4">
                        <div class="small-box bg-danger">
                            <div class="inner"><h3 id="kpiNew">0</h3><p>Nouvellement bloques</p></div>
                            <div class="icon"><i class="fas fa-user-lock"></i></div>
                        </div>
                    </div>
                    <div class="col-xl-2 col-md-4">
                        <div class="small-box bg-success">
                            <div class="inner"><h3 id="kpiReleased">0</h3><p>Debloques</p></div>
                            <div class="icon"><i class="fas fa-lock-open"></i></div>
                        </div>
                    </div>
                    <div class="col-xl-2 col-md-4">
                        <div class="small-box bg-info">
                            <div class="inner"><h3 id="kpiAbsent">0</h3><p>Absents de A</p></div>
                            <div class="icon"><i class="fas fa-user-slash"></i></div>
                        </div>
                    </div>
                </div>
                <!-- Detail IG / EMG -->
                <div class="row mb-3" id="kpiDetailRow" style="display:none;">
                    <div class="col-xl-3 col-md-6">
                        <div class="info-box info-box-sm shadow-sm">
                            <span class="info-box-icon bg-danger"><i class="fas fa-shield-alt"></i></span>
                            <div class="info-box-content">
                                <span class="info-box-text">Bloques IG &mdash; Mois A</span>
                                <span class="info-box-number" id="kpiIgA">0</span>
                            </div>
                        </div>
                    </div>
                    <div class="col-xl-3 col-md-6">
                        <div class="info-box info-box-sm shadow-sm">
                            <span class="info-box-icon bg-danger"><i class="fas fa-shield-alt"></i></span>
                            <div class="info-box-content">
                                <span class="info-box-text">Bloques IG &mdash; Mois B &nbsp;<span id="kpiIgDeltaBadge"></span></span>
                                <span class="info-box-number" id="kpiIgB">0</span>
                            </div>
                        </div>
                    </div>
                    <div class="col-xl-3 col-md-6">
                        <div class="info-box info-box-sm shadow-sm">
                            <span class="info-box-icon bg-warning"><i class="fas fa-star"></i></span>
                            <div class="info-box-content">
                                <span class="info-box-text">Bloques EMG &mdash; Mois A</span>
                                <span class="info-box-number" id="kpiEmgA">0</span>
                            </div>
                        </div>
                    </div>
                    <div class="col-xl-3 col-md-6">
                        <div class="info-box info-box-sm shadow-sm">
                            <span class="info-box-icon bg-warning"><i class="fas fa-star"></i></span>
                            <div class="info-box-content">
                                <span class="info-box-text">Bloques EMG &mdash; Mois B &nbsp;<span id="kpiEmgDeltaBadge"></span></span>
                                <span class="info-box-number" id="kpiEmgB">0</span>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- Resume mensuel (toutes periodes) -->
                <div class="card card-outline card-primary" id="summaryCard" style="display:none;">
                    <div class="card-header">
                        <h3 class="card-title"><i class="fas fa-chart-bar mr-2"></i>Resume mensuel &mdash; Nombre de bloques par mois</h3>
                        <div class="card-tools">
                            <button id="exportSummaryBtn" class="btn btn-sm btn-outline-success" title="Exporter le resume mensuel en CSV">
                                <i class="fas fa-file-csv mr-1"></i>Exporter resume
                            </button>
                        </div>
                    </div>
                    <div class="card-body p-0">
                        <div class="table-responsive">
                            <table class="table table-sm table-bordered table-striped mb-0" id="tblSummary">
                                <thead class="thead-dark">
                                    <tr>
                                        <th>#</th>
                                        <th>Mois / Periode</th>
                                        <th class="text-center">Total bloques</th>
                                        <th class="text-center">dont IG</th>
                                        <th class="text-center">dont EMG</th>
                                        <th class="text-center">Variation vs mois precedent</th>
                                    </tr>
                                </thead>
                                <tbody id="bodySummary">
                                    <tr><td colspan="6" class="text-center text-muted py-3"><i class="fas fa-spinner fa-spin mr-1"></i>Chargement...</td></tr>
                                </tbody>
                            </table>
                        </div>
                    </div>
                </div>

                <!-- Résultats par onglets -->
                <div class="card card-outline card-secondary" id="resultsCard" style="display:none;">
                    <div class="card-header p-0 border-bottom-0">
                        <ul class="nav nav-tabs" id="resultTabs" role="tablist">
                            <li class="nav-item">
                                <a class="nav-link active" id="tab-new-link" data-toggle="tab" href="#tab-new" role="tab">
                                    <i class="fas fa-user-plus text-danger mr-1"></i>Nouvellement bloques
                                    <span class="badge badge-danger badge-count" id="badgeNew">0</span>
                                </a>
                            </li>
                            <li class="nav-item">
                                <a class="nav-link" id="tab-rel-link" data-toggle="tab" href="#tab-rel" role="tab">
                                    <i class="fas fa-user-check text-success mr-1"></i>Debloques
                                    <span class="badge badge-success badge-count" id="badgeRel">0</span>
                                </a>
                            </li>
                            <li class="nav-item">
                                <a class="nav-link" id="tab-both-link" data-toggle="tab" href="#tab-both" role="tab">
                                    <i class="fas fa-users text-warning mr-1"></i>Toujours bloques
                                    <span class="badge badge-warning badge-count" id="badgeBoth">0</span>
                                </a>
                            </li>
                            <li class="nav-item">
                                <a class="nav-link" id="tab-abs-link" data-toggle="tab" href="#tab-abs" role="tab">
                                    <i class="fas fa-user-slash text-secondary mr-1"></i>Absents de A
                                    <span class="badge badge-secondary badge-count" id="badgeAbs">0</span>
                                </a>
                            </li>
                        </ul>
                    </div>
                    <div class="card-body p-0">
                        <!-- Barre de recherche commune aux onglets -->
                        <div class="p-2 border-bottom d-flex align-items-center flex-wrap" style="gap:.5rem;">
                            <input type="search" id="filterInput" class="form-control form-control-sm"
                                   placeholder="Filtrer par matricule ou nom..." style="max-width:260px;flex-shrink:0;">
                            <div class="btn-group btn-group-sm" role="group" id="typeFilterGroup">
                                <button type="button" class="btn btn-outline-secondary active" data-type="">Tous</button>
                                <button type="button" class="btn btn-outline-danger" data-type="IG"><i class="fas fa-shield-alt mr-1"></i>IG</button>
                                <button type="button" class="btn btn-outline-warning" data-type="EMG"><i class="fas fa-star mr-1"></i>EM</button>
                            </div>
                            <span class="text-muted small" id="filterCount"></span>
                        </div>

                        <div class="tab-content">
                            <!-- Nouvellement bloqués -->
                            <div class="tab-pane fade show active" id="tab-new" role="tabpanel">
                                <div class="table-responsive">
                                    <table class="table table-sm table-bordered table-striped mb-0 result-table" id="tblNew">
                                        <thead class="thead-light">
                                            <tr>
                                                <th>#</th>
                                                <th>Matricule</th>
                                                <th>Nom / Prenom</th>
                                                <th id="thBanqueNew">Banque</th>
                                                <th>Type</th>
                                                <th>Statut</th>
                                            </tr>
                                        </thead>
                                        <tbody id="bodyNew">
                                            <tr><td colspan="6" class="text-center text-muted py-3">Aucun resultat.</td></tr>
                                        </tbody>
                                    </table>
                                </div>
                            </div>

                            <!-- Débloqués -->
                            <div class="tab-pane fade" id="tab-rel" role="tabpanel">
                                <div class="table-responsive">
                                    <table class="table table-sm table-bordered table-striped mb-0 result-table" id="tblRel">
                                        <thead class="thead-light">
                                            <tr>
                                                <th>#</th>
                                                <th>Matricule</th>
                                                <th>Nom / Prenom</th>
                                                <th id="thBanqueRel">Banque (Mois A)</th>
                                                <th id="thBanqueRelB">Banque (Mois B)</th>
                                                <th>Type</th>
                                                <th>Statut</th>
                                            </tr>
                                        </thead>
                                        <tbody id="bodyRel">
                                            <tr><td colspan="7" class="text-center text-muted py-3">Aucun resultat.</td></tr>
                                        </tbody>
                                    </table>
                                </div>
                            </div>

                            <!-- Toujours bloqués -->
                            <div class="tab-pane fade" id="tab-both" role="tabpanel">
                                <div class="table-responsive">
                                    <table class="table table-sm table-bordered table-striped mb-0 result-table" id="tblBoth">
                                        <thead class="thead-light">
                                            <tr>
                                                <th>#</th>
                                                <th>Matricule</th>
                                                <th>Nom / Prenom</th>
                                                <th id="thBanqueBoth">Banque</th>
                                                <th>Type</th>
                                                <th>Statut</th>
                                            </tr>
                                        </thead>
                                        <tbody id="bodyBoth">
                                            <tr><td colspan="6" class="text-center text-muted py-3">Aucun resultat.</td></tr>
                                        </tbody>
                                    </table>
                                </div>
                            </div>
                            <!-- Absents de A -->
                            <div class="tab-pane fade" id="tab-abs" role="tabpanel">
                                <div class="alert alert-light border mx-2 mt-2 mb-0 py-2 px-3 small">
                                    <i class="fas fa-info-circle text-secondary mr-1"></i>
                                    Militaires bloques dans le Mois B mais <strong>totalement absents</strong> du Mois A (ni bloques ni payeurs).
                                </div>
                                <div class="table-responsive">
                                    <table class="table table-sm table-bordered table-striped mb-0 result-table" id="tblAbs">
                                        <thead class="thead-light">
                                            <tr>
                                                <th>#</th>
                                                <th>Matricule</th>
                                                <th>Nom / Prenom</th>
                                                <th id="thBanqueAbs">Banque</th>
                                                <th>Type</th>
                                                <th>Statut</th>
                                            </tr>
                                        </thead>
                                        <tbody id="bodyAbs">
                                            <tr><td colspan="6" class="text-center text-muted py-3">Aucun resultat.</td></tr>
                                        </tbody>
                                    </table>
                                </div>
                            </div>
                        </div><!-- /tab-content -->
                    </div>
                </div><!-- /card -->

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
(function () {
    'use strict';

    /* ── Utilitaires ────────────────────────────────────────────────────── */

    const esc = s =>
        String(s == null ? '' : s).replace(/[&<>"']/g, c =>
            ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#039;' })[c]);

    const fmt = n => Number(n || 0).toLocaleString('fr-FR');

    /* ── Refs DOM ───────────────────────────────────────────────────────── */

    const tableA      = document.getElementById('tableA');
    const tableB      = document.getElementById('tableB');
    const compareBtn  = document.getElementById('compareBtn');
    const exportAllBtn= document.getElementById('exportAllBtn');
    const statusBar   = document.getElementById('statusBar');
    const resultsCard = document.getElementById('resultsCard');
    const filterInput = document.getElementById('filterInput');
    const filterCount = document.getElementById('filterCount');

    const kpiA        = document.getElementById('kpiA');
    const kpiB        = document.getElementById('kpiB');
    const kpiNew      = document.getElementById('kpiNew');
    const kpiReleased = document.getElementById('kpiReleased');
    const kpiAbsent   = document.getElementById('kpiAbsent');
    const kpiVarBox   = document.getElementById('kpiVarBox');
    const kpiVar      = document.getElementById('kpiVar');
    const kpiVarPct   = document.getElementById('kpiVarPct');
    const kpiDetailRow      = document.getElementById('kpiDetailRow');
    const kpiIgA            = document.getElementById('kpiIgA');
    const kpiIgB            = document.getElementById('kpiIgB');
    const kpiEmgA           = document.getElementById('kpiEmgA');
    const kpiEmgB           = document.getElementById('kpiEmgB');
    const kpiIgDeltaBadge   = document.getElementById('kpiIgDeltaBadge');
    const kpiEmgDeltaBadge  = document.getElementById('kpiEmgDeltaBadge');
    const summaryCard  = document.getElementById('summaryCard');
    const bodySummary  = document.getElementById('bodySummary');

    const badgeNew    = document.getElementById('badgeNew');
    const badgeRel    = document.getElementById('badgeRel');
    const badgeBoth   = document.getElementById('badgeBoth');
    const badgeAbs    = document.getElementById('badgeAbs');

    const bodyNew     = document.getElementById('bodyNew');
    const bodyRel     = document.getElementById('bodyRel');
    const bodyBoth    = document.getElementById('bodyBoth');
    const bodyAbs     = document.getElementById('bodyAbs');

    /* ── État courant ───────────────────────────────────────────────────── */

    let lastResult  = { nouveaux: [], absents: [], debloques: [], toujours: [] };
    let lastSummary = [];
    let labelA = '', labelB = '';
    let activeTypeFilter = '';

    /* ── Requête POST JSON ──────────────────────────────────────────────── */

    async function postJson(payload, timeoutMs = 60000) {
        const ctrl  = new AbortController();
        const timer = setTimeout(() => ctrl.abort(), timeoutMs);
        try {
            const fd = new FormData();
            Object.entries(payload).forEach(([k, v]) => fd.append(k, v));
            const res = await fetch('bloques_compare.php', {
                method: 'POST',
                body: fd,
                signal: ctrl.signal,
                cache: 'no-store',
            });
            clearTimeout(timer);
            if (!res.ok) throw new Error('HTTP ' + res.status);
            return await res.json();
        } catch (e) {
            clearTimeout(timer);
            throw e;
        }
    }

    /* ── Chargement des tables ─────────────────────────────────────────── */

    async function loadTables() {
        setStatus('Chargement des tables EPM...', 'muted');
        try {
            const json = await postJson({ ajax: 'get_tables' }, 15000);
            if (!json.success) {
                setStatus(json.message || 'Erreur chargement tables.', 'danger');
                return;
            }
            populateSelects(json.tables || []);
            setStatus((json.tables || []).length + ' table(s) EPM disponible(s).', 'success');
            compareBtn.disabled = false;
        } catch (e) {
            setStatus('Impossible de charger les tables : ' + e.message, 'danger');
        }
    }

    function populateSelects(tables) {
        const emptyOpt = '<option value="">-- Choisir... --</option>';
        tableA.innerHTML = emptyOpt;
        tableB.innerHTML = emptyOpt;

        tables.forEach(t => {
            const label = t.label + (t.rows ? ' (' + fmt(t.rows) + ' lignes)' : '');
            const optA  = new Option(label, t.name);
            const optB  = optA.cloneNode(true);
            tableA.appendChild(optA);
            tableB.appendChild(optB);
        });

        /* Pré-sélection automatique : A = avant-dernier, B = dernier */
        if (tables.length >= 2) {
            tableA.value = tables[tables.length - 2].name;
            tableB.value = tables[tables.length - 1].name;
        } else if (tables.length === 1) {
            tableA.value = tables[0].name;
        }

        updateLabels();
    }

    function updateLabels() {
        const selA = tableA.options[tableA.selectedIndex];
        const selB = tableB.options[tableB.selectedIndex];
        labelA = selA ? selA.text : '';
        labelB = selB ? selB.text : '';
    }

    /* ── Statut ─────────────────────────────────────────────────────────── */

    function setStatus(msg, level) {
        statusBar.className = 'small text-' + level + ' mt-2';
        statusBar.textContent = msg;
    }

    /* ── Comparaison ────────────────────────────────────────────────────── */

    async function runCompare() {
        const ta = tableA.value;
        const tb = tableB.value;

        if (!ta || !tb) {
            setStatus('Veuillez selectionner les deux tables.', 'warning');
            return;
        }
        if (ta === tb) {
            setStatus('Les deux tables doivent etre differentes.', 'warning');
            return;
        }

        updateLabels();
        compareBtn.disabled   = true;
        exportAllBtn.disabled = true;
        compareBtn.innerHTML  = '<i class="fas fa-spinner fa-spin mr-1"></i>Comparaison...';
        resultsCard.style.display = 'none';
        setStatus('Analyse en cours, veuillez patienter...', 'warning');

        try {
            const json = await postJson({ ajax: 'compare_bloques', table_a: ta, table_b: tb }, 120000);

            if (!json.success) {
                setStatus(json.message || 'Erreur lors de la comparaison.', 'danger');
                return;
            }

            lastResult = {
                nouveaux:  json.nouveaux  || [],
                absents:   json.absents   || [],
                debloques: json.debloques || [],
                toujours:  json.toujours  || [],
            };

            /* Met à jour les en-têtes de la colonne Banque avec le vrai label du mois */
            document.getElementById('thBanqueNew').textContent  = 'Banque (' + labelB + ')';
            document.getElementById('thBanqueRel').textContent  = 'Banque (' + labelA + ')';
            document.getElementById('thBanqueRelB').textContent = 'Banque (' + labelB + ')';
            document.getElementById('thBanqueBoth').textContent = 'Banque (' + labelA + ')';
            document.getElementById('thBanqueAbs').textContent  = 'Banque (' + labelB + ')';

            renderAll();

            kpiA.textContent        = fmt(json.count_a);
            kpiB.textContent        = fmt(json.count_b);
            kpiNew.textContent      = fmt(lastResult.nouveaux.length);
            kpiReleased.textContent = fmt(lastResult.debloques.length);
            kpiAbsent.textContent   = fmt(lastResult.absents.length);

            /* Variation totale */
            const delta  = json.delta  || 0;
            const varPct = json.variation_pct;
            kpiVar.textContent     = (delta > 0 ? '+' : '') + fmt(delta);
            kpiVarPct.textContent  = varPct !== null ? '(' + (varPct > 0 ? '+' : '') + varPct + '%)' : '';
            kpiVarBox.className    = 'small-box kpi-var ' + (delta > 0 ? 'bg-danger' : delta < 0 ? 'bg-success' : 'bg-secondary');

            /* Détail IG / EMG */
            kpiIgA.textContent  = fmt(json.ig_count_a  || 0);
            kpiIgB.textContent  = fmt(json.ig_count_b  || 0);
            kpiEmgA.textContent = fmt(json.emg_count_a || 0);
            kpiEmgB.textContent = fmt(json.emg_count_b || 0);
            const igD  = json.ig_delta  || 0;
            const emgD = json.emg_delta || 0;
            kpiIgDeltaBadge.innerHTML  = igD  !== 0 ? '<span class="badge badge-' + (igD  > 0 ? 'danger' : 'success') + '">' + (igD  > 0 ? '+' : '') + igD  + '</span>' : '';
            kpiEmgDeltaBadge.innerHTML = emgD !== 0 ? '<span class="badge badge-' + (emgD > 0 ? 'danger' : 'success') + '">' + (emgD > 0 ? '+' : '') + emgD + '</span>' : '';
            kpiDetailRow.style.display = '';

            badgeNew.textContent  = fmt(lastResult.nouveaux.length);
            badgeRel.textContent  = fmt(lastResult.debloques.length);
            badgeBoth.textContent = fmt(lastResult.toujours.length);
            badgeAbs.textContent  = fmt(lastResult.absents.length);

            filterInput.value = '';
            filterCount.textContent = '';

            resultsCard.style.display = '';
            exportAllBtn.disabled = false;

            const cacheNote = json.cache_used ? ' (cache)' : '';
            setStatus(
                'Comparaison terminee' + cacheNote + ' — ' +
                fmt(lastResult.nouveaux.length)  + ' nouvellement bloques, ' +
                fmt(lastResult.debloques.length) + ' debloques, ' +
                fmt(lastResult.toujours.length)  + ' toujours bloques, ' +
                fmt(lastResult.absents.length)   + ' absents de A.',
                'success'
            );

        } catch (e) {
            setStatus('Echec de la requete : ' + e.message, 'danger');
        } finally {
            compareBtn.disabled  = false;
            compareBtn.innerHTML = '<i class="fas fa-exchange-alt mr-1"></i>Comparer';
        }
    }

    /* ── Rendu des tableaux ─────────────────────────────────────────────── */

    const BADGE_HTML = {
        nouveau:  '<span class="badge badge-danger">Nouveau bloque</span>',
        debloque: '<span class="badge badge-success">Debloque</span>',
        both:     '<span class="badge badge-warning">Toujours bloque</span>',
        absent:   '<span class="badge badge-secondary">Absent de A</span>',
    };

    function buildRows(data, badgeType, filter, extraBanqueKey) {
        const colspan = extraBanqueKey ? 7 : 6;
        if (!data.length) {
            return '<tr><td colspan="' + colspan + '" class="text-center text-muted py-3">Aucun enregistrement.</td></tr>';
        }
        const q       = filter ? filter.toLowerCase() : '';
        const frag    = [];
        let   visible = 0;

        data.forEach((r) => {
            const mat    = String(r.matricule     || '');
            const nom    = String(r.nom           || '');
            const banque = String(r.banque        || '');
            const type   = String(r.type_blocage  || '');
            /* Filtre par type (IG / EMG / Tous) */
            if (activeTypeFilter && type !== activeTypeFilter) return;
            if (q &&
                mat.toLowerCase().indexOf(q)    === -1 &&
                nom.toLowerCase().indexOf(q)    === -1 &&
                banque.toLowerCase().indexOf(q) === -1) {
                return;
            }
            visible++;
            const typeBadge = type === 'IG'
                ? '<span class="badge badge-danger">IG</span>'
                : type === 'EMG'
                    ? '<span class="badge badge-warning text-dark">EMG</span>'
                    : '<span class="badge badge-light border text-muted">-</span>';
            const rowClass = type === 'EMG' ? ' class="row-emg"' : '';
            const extraCell = extraBanqueKey
                ? '<td>' + esc(String(r[extraBanqueKey] || '')) + '</td>'
                : '';
            frag.push(
                '<tr' + rowClass + '>' +
                '<td class="text-muted">' + visible + '</td>' +
                '<td><code>' + esc(mat) + '</code></td>' +
                '<td>' + esc(nom) + '</td>' +
                '<td>' + esc(banque) + '</td>' +
                extraCell +
                '<td>' + typeBadge + '</td>' +
                '<td>' + BADGE_HTML[badgeType] + '</td>' +
                '</tr>'
            );
        });

        if (!visible) {
            frag.push('<tr><td colspan="' + colspan + '" class="text-center text-muted py-2">Aucun resultat pour ce filtre.</td></tr>');
        }
        return { html: frag.join(''), visible: visible };
    }

    function renderAll(filter) {
        const rN = buildRows(lastResult.nouveaux,  'nouveau',  filter);
        const rR = buildRows(lastResult.debloques, 'debloque', filter, 'banque_b');
        const rB = buildRows(lastResult.toujours,  'both',     filter);
        const rA = buildRows(lastResult.absents,   'absent',   filter);

        bodyNew.innerHTML  = typeof rN === 'object' ? rN.html : rN;
        bodyRel.innerHTML  = typeof rR === 'object' ? rR.html : rR;
        bodyBoth.innerHTML = typeof rB === 'object' ? rB.html : rB;
        bodyAbs.innerHTML  = typeof rA === 'object' ? rA.html : rA;

        if (filter && typeof rN === 'object') {
            const tot = (rN.visible || 0) + (rR.visible || 0) + (rB.visible || 0) + (rA.visible || 0);
            filterCount.textContent = tot + ' resultat(s) sur ' +
                (lastResult.nouveaux.length + lastResult.debloques.length + lastResult.toujours.length + lastResult.absents.length);
        } else {
            filterCount.textContent = '';
        }
    }

    /* ── Résumé mensuel ─────────────────────────────────────────────────── */

    async function loadMonthlySummary() {
        try {
            const json = await postJson({ ajax: 'get_monthly_summary' }, 120000);
            if (!json.success) return;
            lastSummary = json.summary || [];
            renderMonthlySummary(lastSummary);
            summaryCard.style.display = '';
        } catch (_) { /* silencieux */ }
    }

    function renderMonthlySummary(rows) {
        if (!rows.length) {
            bodySummary.innerHTML = '<tr><td colspan="6" class="text-center text-muted py-3">Aucune donnee.</td></tr>';
            return;
        }
        const selA = tableA.value;
        const selB = tableB.value;
        const frag = [];
        rows.forEach((r, i) => {
            const isCur = r.table === selA || r.table === selB;
            const rowCls = isCur ? ' class="row-summary-cur"' : '';
            let deltaHtml = '<span class="delta-zero">—</span>';
            if (r.delta !== null) {
                const d = r.delta;
                if (d > 0)      deltaHtml = '<span class="delta-pos">+' + fmt(d) + '</span>';
                else if (d < 0) deltaHtml = '<span class="delta-neg">'  + fmt(d) + '</span>';
                else            deltaHtml = '<span class="delta-zero">0</span>';
            }
            frag.push(
                '<tr' + rowCls + '>' +
                '<td class="text-muted">' + (i + 1) + '</td>' +
                '<td>' + esc(r.label) + (isCur ? ' <span class="badge badge-primary badge-sm">selection</span>' : '') + '</td>' +
                '<td class="text-center font-weight-bold">' + fmt(r.total) + '</td>' +
                '<td class="text-center"><span class="badge badge-danger">' + fmt(r.ig) + '</span></td>' +
                '<td class="text-center"><span class="badge badge-warning text-dark">' + fmt(r.emg) + '</span></td>' +
                '<td class="text-center">' + deltaHtml + '</td>' +
                '</tr>'
            );
        });
        bodySummary.innerHTML = frag.join('');
    }

    /* Rafraichir le surlignage "selection" quand on change de table */
    tableA.addEventListener('change', function () { updateLabels(); renderMonthlySummary(lastSummary); });
    tableB.addEventListener('change', function () { updateLabels(); renderMonthlySummary(lastSummary); });

    /* ── Filtre type IG/EMG ─────────────────────────────────────────────── */

    document.getElementById('typeFilterGroup').addEventListener('click', function (e) {
        const btn = e.target.closest('button[data-type]');
        if (!btn) return;
        this.querySelectorAll('button').forEach(b => b.classList.remove('active'));
        btn.classList.add('active');
        activeTypeFilter = btn.dataset.type;
        renderAll(filterInput.value.trim());
    });

    /* ── Filtre texte en temps réel ─────────────────────────────────────── */

    let filterTimer = null;
    filterInput.addEventListener('input', function () {
        clearTimeout(filterTimer);
        filterTimer = setTimeout(() => renderAll(filterInput.value.trim()), 150);
    });

    /* ── Export CSV comparaison ─────────────────────────────────────────── */

    function toCsv(rows, category) {
        const header = ['categorie', 'matricule', 'nom'];
        const lines  = rows.map(r => [
            category,
            String(r.matricule || ''),
            String(r.nom || ''),
        ]);
        const escCell = v => '"' + String(v).replace(/"/g, '""') + '"';
        return [header, ...lines].map(line => line.map(escCell).join(';')).join('\r\n');
    }

    exportAllBtn.addEventListener('click', function () {
        const sections = [
            { data: lastResult.nouveaux,  label: 'Nouvellement bloques' },
            { data: lastResult.debloques, label: 'Debloques'            },
            { data: lastResult.toujours,  label: 'Toujours bloques'     },
            { data: lastResult.absents,   label: 'Absents de A'         },
        ];

        const allRows = [];
        sections.forEach(s => {
            s.data.forEach(r => {
                allRows.push([s.label, String(r.matricule || ''), String(r.nom || ''), String(r.banque || ''), String(r.type_blocage || '')]);
            });
        });

        if (!allRows.length) {
            setStatus('Aucune donnee a exporter.', 'warning');
            return;
        }

        const header   = ['categorie', 'matricule', 'nom', 'banque', 'type_blocage'];
        const escCell  = v => '"' + String(v).replace(/"/g, '""') + '"';
        const csvLines = [header, ...allRows].map(line => line.map(escCell).join(';'));
        const csv      = '\uFEFF' + csvLines.join('\r\n');

        const ta_safe  = (tableA.value || 'A').replace(/[^a-zA-Z0-9_]/g, '');
        const tb_safe  = (tableB.value || 'B').replace(/[^a-zA-Z0-9_]/g, '');
        const ts       = new Date().toISOString().slice(0, 19).replace(/[:T]/g, '-');
        const filename = 'bloques_compare_' + ta_safe + '_vs_' + tb_safe + '_' + ts + '.csv';

        const blob = new Blob([csv], { type: 'text/csv;charset=utf-8;' });
        const link = document.createElement('a');
        link.href  = URL.createObjectURL(blob);
        link.download = filename;
        document.body.appendChild(link);
        link.click();
        document.body.removeChild(link);
        URL.revokeObjectURL(link.href);
    });

    /* ── Export CSV résumé mensuel ──────────────────────────────────────── */

    document.getElementById('exportSummaryBtn').addEventListener('click', function () {
        if (!lastSummary.length) {
            setStatus('Aucune donnee de resume a exporter.', 'warning');
            return;
        }
        const escCell  = v => '"' + String(v).replace(/"/g, '""') + '"';
        const header   = ['periode', 'table', 'total_bloques', 'ig', 'emg', 'variation'];
        const rows     = lastSummary.map(r => [
            r.label, r.table, r.total, r.ig, r.emg,
            r.delta !== null ? (r.delta > 0 ? '+' + r.delta : r.delta) : '',
        ]);
        const csv      = '\uFEFF' + [header, ...rows].map(l => l.map(escCell).join(';')).join('\r\n');
        const ts       = new Date().toISOString().slice(0, 10);
        const filename = 'resume_mensuel_bloques_' + ts + '.csv';
        const blob     = new Blob([csv], { type: 'text/csv;charset=utf-8;' });
        const link     = document.createElement('a');
        link.href      = URL.createObjectURL(blob);
        link.download  = filename;
        document.body.appendChild(link);
        link.click();
        document.body.removeChild(link);
        URL.revokeObjectURL(link.href);
    });

    /* ── Événements ─────────────────────────────────────────────────────── */

    compareBtn.addEventListener('click', runCompare);

    /* ── Initialisation ─────────────────────────────────────────────────── */

    loadTables();
    loadMonthlySummary();
})();
</script>
<?php render_page_footer(); ?>
