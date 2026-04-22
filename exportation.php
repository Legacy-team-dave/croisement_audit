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
define('EXPORT_PREVIEW_LIMIT', 120);

function quote_ident($name) {
    return '`' . str_replace('`', '``', (string)$name) . '`';
}

function sanitize_ident($name) {
    $v = preg_replace('/[^a-zA-Z0-9_]/', '', (string)$name);
    return $v === '' ? '' : $v;
}

function get_db_tables($conn) {
    $sql = "SELECT TABLE_NAME, TABLE_ROWS FROM information_schema.TABLES WHERE TABLE_SCHEMA = ? ORDER BY TABLE_NAME";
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
        $tables[] = [
            'name' => (string)$row['TABLE_NAME'],
            'rows' => (int)($row['TABLE_ROWS'] ?? 0)
        ];
    }
    $stmt->close();

    return $tables;
}

function get_table_columns($conn, $table_name) {
    $table_name = sanitize_ident($table_name);
    if ($table_name === '') {
        return [];
    }

    $sql = "SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ? ORDER BY ORDINAL_POSITION";
    $stmt = $conn->prepare($sql);
    if (!$stmt) {
        return [];
    }

    $schema = DB_NAME;
    $stmt->bind_param('ss', $schema, $table_name);
    $stmt->execute();
    $res = $stmt->get_result();

    $headers = [];
    while ($row = $res->fetch_assoc()) {
        $headers[] = (string)$row['COLUMN_NAME'];
    }
    $stmt->close();

    return $headers;
}

function build_filter_query($columns, $query, $column) {
    $query = trim((string)$query);
    $column = trim((string)$column);

    if ($query === '') {
        return ['sql' => '', 'params' => [], 'types' => ''];
    }

    $targets = [];
    if ($column !== '' && $column !== '__all__') {
        foreach ($columns as $col) {
            if (strcasecmp($col, $column) === 0) {
                $targets[] = $col;
                break;
            }
        }
    }

    if (count($targets) === 0) {
        foreach ($columns as $col) {
            if (strcasecmp($col, 'id') === 0 || strcasecmp($col, 'created_at') === 0) {
                continue;
            }
            $targets[] = $col;
        }
    }

    if (count($targets) === 0) {
        return ['sql' => '', 'params' => [], 'types' => ''];
    }

    $parts = [];
    $params = [];
    $types = '';
    $like = '%' . $query . '%';
    foreach ($targets as $col) {
        $parts[] = 'CAST(' . quote_ident($col) . ' AS CHAR) LIKE ?';
        $params[] = $like;
        $types .= 's';
    }

    return [
        'sql' => ' WHERE ' . implode(' OR ', $parts),
        'params' => $params,
        'types' => $types
    ];
}

[$conn, $db_error] = db_connect();

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['ajax'])) {
    header('Content-Type: application/json');

    if (!$conn) {
        echo json_encode(['success' => false, 'message' => $db_error], JSON_UNESCAPED_UNICODE);
        exit;
    }

    if (($_POST['ajax'] ?? '') === 'get_tables') {
        echo json_encode(['success' => true, 'tables' => get_db_tables($conn)], JSON_UNESCAPED_UNICODE);
        exit;
    }

    if (($_POST['ajax'] ?? '') === 'get_columns') {
        $table = sanitize_ident($_POST['table_name'] ?? '');
        if ($table === '') {
            echo json_encode(['success' => false, 'message' => 'Table invalide.'], JSON_UNESCAPED_UNICODE);
            exit;
        }
        $columns = get_table_columns($conn, $table);
        echo json_encode(['success' => true, 'columns' => $columns], JSON_UNESCAPED_UNICODE);
        exit;
    }

    if (($_POST['ajax'] ?? '') === 'preview_data') {
        $table = sanitize_ident($_POST['table_name'] ?? '');
        $query = trim((string)($_POST['query'] ?? ''));
        $column = sanitize_ident($_POST['column'] ?? '__all__');

        if ($table === '') {
            echo json_encode(['success' => false, 'message' => 'Table invalide.'], JSON_UNESCAPED_UNICODE);
            exit;
        }

        $columns = get_table_columns($conn, $table);
        if (count($columns) === 0) {
            echo json_encode(['success' => false, 'message' => 'Aucune colonne trouvee.'], JSON_UNESCAPED_UNICODE);
            exit;
        }

        $filter = build_filter_query($columns, $query, $column === '' ? '__all__' : $column);

        $count_sql = 'SELECT COUNT(*) AS total FROM ' . quote_ident($table) . $filter['sql'];
        $count_stmt = $conn->prepare($count_sql);
        $total = 0;
        if ($count_stmt) {
            if ($filter['types'] !== '') {
                $count_stmt->bind_param($filter['types'], ...$filter['params']);
            }
            $count_stmt->execute();
            $res = $count_stmt->get_result();
            $row = $res ? $res->fetch_assoc() : ['total' => 0];
            $total = (int)($row['total'] ?? 0);
            $count_stmt->close();
        }

        $sql = 'SELECT * FROM ' . quote_ident($table) . $filter['sql'] . ' LIMIT ' . EXPORT_PREVIEW_LIMIT;
        $stmt = $conn->prepare($sql);
        $rows = [];
        if ($stmt) {
            if ($filter['types'] !== '') {
                $stmt->bind_param($filter['types'], ...$filter['params']);
            }
            $stmt->execute();
            $res = $stmt->get_result();
            while ($r = $res->fetch_assoc()) {
                $rows[] = $r;
            }
            $stmt->close();
        }

        echo json_encode([
            'success' => true,
            'columns' => $columns,
            'rows' => $rows,
            'total' => $total,
            'preview_limit' => EXPORT_PREVIEW_LIMIT
        ], JSON_UNESCAPED_UNICODE);
        exit;
    }

    echo json_encode(['success' => false, 'message' => 'Action inconnue.'], JSON_UNESCAPED_UNICODE);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'GET' && (($_GET['action'] ?? '') === 'download_csv')) {
    if (!$conn) {
        http_response_code(500);
        echo 'Connexion BD indisponible.';
        exit;
    }

    $table = sanitize_ident($_GET['table_name'] ?? '');
    $query = trim((string)($_GET['query'] ?? ''));
    $column = sanitize_ident($_GET['column'] ?? '__all__');

    if ($table === '') {
        http_response_code(400);
        echo 'Nom de table invalide.';
        exit;
    }

    $columns = get_table_columns($conn, $table);
    if (count($columns) === 0) {
        http_response_code(400);
        echo 'Table vide ou introuvable.';
        exit;
    }

    $filter = build_filter_query($columns, $query, $column === '' ? '__all__' : $column);

    $sql = 'SELECT * FROM ' . quote_ident($table) . $filter['sql'];
    $stmt = $conn->prepare($sql);
    if (!$stmt) {
        http_response_code(500);
        echo 'Erreur preparation export.';
        exit;
    }

    if ($filter['types'] !== '') {
        $stmt->bind_param($filter['types'], ...$filter['params']);
    }

    $filename = $table . '_export_' . date('Ymd_His') . '.csv';
    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    header('Pragma: no-cache');
    header('Expires: 0');

    $out = fopen('php://output', 'w');
    if ($out === false) {
        http_response_code(500);
        exit;
    }

    fwrite($out, "\xEF\xBB\xBF");
    fputcsv($out, $columns, ';');

    $stmt->execute();
    $res = $stmt->get_result();
    while ($row = $res->fetch_assoc()) {
        $line = [];
        foreach ($columns as $col) {
            $line[] = isset($row[$col]) ? (string)$row[$col] : '';
        }
        fputcsv($out, $line, ';');
    }

    fclose($out);
    $stmt->close();
    exit;
}
?>
<?php render_html_head(
    'Exportation | Croisement Audit',
    "        --ops-ink: #111;\n" .
    "        #pageLoader { background: rgba(240, 238, 230, .97); }\n" .
    "        .content-wrapper { background: linear-gradient(140deg, rgba(230,223,200,.95), rgba(225,230,210,.95)), url('img/filigrane_logo_ig_fardc.png') center/420px no-repeat fixed; }\n" .
    "        .ops-hero { border: 1px solid rgba(47,60,31,.25); background: linear-gradient(120deg, rgba(47,60,31,.92), rgba(108,122,58,.9)); color: #fff; border-radius: .55rem; overflow: hidden; position: relative; }\n" .
    "        .ops-hero:after { content: ''; position: absolute; right: 0; top: 0; bottom: 0; width: 170px; background: url('img/Drapeau_drc.png') center/cover no-repeat; opacity: .2; pointer-events: none; }\n" .
    "        .ops-badge { display: inline-flex; align-items: center; gap: .35rem; padding: .2rem .5rem; border-radius: .3rem; background: rgba(202,168,90,.2); border: 1px solid rgba(202,168,90,.55); color: #f4e7be; font-size: .78rem; letter-spacing: .03em; }\n" .
    "        .ops-card { border-top: 3px solid var(--ops-khaki); box-shadow: 0 6px 18px rgba(0,0,0,.08); }\n" .
    "        .ops-panel-title { letter-spacing: .04em; text-transform: uppercase; font-size: .84rem; color: var(--ops-olive); font-weight: 700; }\n" .
    "        .preview-shell { max-height: 460px; overflow: auto; }\n" .
    "        #previewTable td, #previewTable th { white-space: nowrap; max-width: 260px; overflow: hidden; text-overflow: ellipsis; font-size: .82rem; }\n" .
    "        #previewTable td:hover { white-space: normal; word-break: break-word; }\n" .
    "        .kpi-box { border-radius: .5rem; background: #fff; border: 1px solid rgba(47,60,31,.15); padding: .65rem .75rem; }\n" .
    "        .kpi-label { font-size: .78rem; color: #566; }\n" .
    "        .kpi-value { font-size: 1.15rem; font-weight: 700; color: var(--ops-ink); }\n" .
    "        .soft-muted { color: #5a655a; }"
); ?>

    <nav class="main-header navbar navbar-expand navbar-white navbar-light border-bottom-0">
        <ul class="navbar-nav">
            <li class="nav-item"><a class="nav-link" data-widget="pushmenu" href="#" role="button"><i class="fas fa-bars"></i></a></li>
            <li class="nav-item d-none d-sm-inline-block"><span class="nav-link font-weight-bold">Module Exportation des donnees</span></li>
        </ul>
        <ul class="navbar-nav ml-auto">
            <li class="nav-item"><span class="nav-link text-muted small"><i class="far fa-calendar-alt mr-1"></i><?php echo date('d/m/Y'); ?></span></li>
        </ul>
    </nav>

    <?php render_sidebar('exportation'); ?>

    <div class="content-wrapper">
        <div class="content-header">
            <div class="container-fluid">
                <div class="row mb-2">
                    <div class="col-sm-7">
                        <h1 class="m-0">Exportation des donnees</h1>
                        <small class="soft-muted">Export CSV avec ou sans filtre, pret pour audit et traitement externe.</small>
                    </div>
                    <div class="col-sm-5">
                        <ol class="breadcrumb float-sm-right">
                            <li class="breadcrumb-item"><a href="index.php">Accueil</a></li>
                            <li class="breadcrumb-item active">Exportation</li>
                        </ol>
                    </div>
                </div>
            </div>
        </div>

        <section class="content">
            <div class="container-fluid">

                <?php if (!empty($db_error)): ?>
                <div class="alert alert-danger"><i class="fas fa-exclamation-triangle mr-1"></i><?php echo htmlspecialchars($db_error); ?></div>
                <?php endif; ?>

                <div class="ops-hero p-3 mb-3">
                    <div class="d-flex justify-content-between align-items-start" style="gap:.75rem;">
                        <div>
                            <div class="ops-badge mb-2"><i class="fas fa-shield-alt"></i> Controle Interne FARDC</div>
                            <h3 class="mb-1" style="font-weight:700;">Canal securise d'exportation operationnelle</h3>
                            <div class="small" style="opacity:.92;max-width:760px;">Selectionnez une table, appliquez un filtre si necessaire, previsualisez les lignes et lancez un export CSV propre en un clic.</div>
                        </div>
                        <img src="img/new-logo-ig-fardc.png" alt="IG FARDC" style="width:56px;height:56px;object-fit:contain;background:rgba(255,255,255,.12);border-radius:.5rem;padding:.25rem;">
                    </div>
                </div>

                <div class="card ops-card">
                    <div class="card-header d-flex align-items-center justify-content-between">
                        <h3 class="card-title"><i class="fas fa-filter mr-2"></i>Configuration d'export</h3>
                        <span id="statusBadge" class="badge badge-secondary">En attente</span>
                    </div>
                    <div class="card-body">
                        <div class="row">
                            <div class="col-lg-4 col-md-6 mb-2">
                                <label class="ops-panel-title mb-1">Table source</label>
                                <select id="tableSelect" class="form-control"></select>
                            </div>
                            <div class="col-lg-4 col-md-6 mb-2">
                                <label class="ops-panel-title mb-1">Champ de filtre</label>
                                <select id="columnSelect" class="form-control">
                                    <option value="__all__">Tous les champs</option>
                                </select>
                            </div>
                            <div class="col-lg-4 col-md-12 mb-2">
                                <label class="ops-panel-title mb-1">Mot cle (optionnel)</label>
                                <div class="input-group">
                                    <input id="queryInput" type="text" class="form-control" placeholder="Laisser vide pour export complet">
                                    <div class="input-group-append">
                                        <button class="btn btn-outline-secondary" id="clearFilterBtn" type="button"><i class="fas fa-times"></i></button>
                                    </div>
                                </div>
                            </div>
                        </div>

                        <div class="row mt-2">
                            <div class="col-md-4 mb-2"><div class="kpi-box"><div class="kpi-label">Total correspondant</div><div class="kpi-value" id="kpiTotal">0</div></div></div>
                            <div class="col-md-4 mb-2"><div class="kpi-box"><div class="kpi-label">Lignes en apercu</div><div class="kpi-value" id="kpiPreview">0</div></div></div>
                            <div class="col-md-4 mb-2"><div class="kpi-box"><div class="kpi-label">Table active</div><div class="kpi-value" id="kpiTable" style="font-size:1rem;">-</div></div></div>
                        </div>

                        <div class="d-flex flex-wrap mt-3" style="gap:.5rem;">
                            <button id="previewBtn" class="btn btn-primary"><i class="fas fa-eye mr-1"></i>Actualiser apercu</button>
                            <button id="downloadBtn" class="btn btn-success"><i class="fas fa-download mr-1"></i>Exporter CSV</button>
                            <span class="small text-muted align-self-center">Export avec encodage UTF-8 BOM, separateur ;</span>
                        </div>
                    </div>
                </div>

                <div class="card card-outline card-secondary">
                    <div class="card-header">
                        <h3 class="card-title"><i class="fas fa-table mr-2"></i>Apercu des donnees</h3>
                        <div class="card-tools"><span class="badge badge-light" id="previewInfo">Aucune previsualisation</span></div>
                    </div>
                    <div class="card-body p-0">
                        <div id="previewLoading" class="text-center p-4 d-none">
                            <div class="spinner-border text-secondary" role="status"></div>
                            <div class="mt-2 text-muted">Chargement de l'apercu...</div>
                        </div>
                        <div class="preview-shell" id="previewShell">
                            <table class="table table-sm table-bordered table-striped mb-0" id="previewTable">
                                <thead id="previewHead"></thead>
                                <tbody id="previewBody">
                                    <tr><td class="text-center text-muted">Aucune donnee chargee.</td></tr>
                                </tbody>
                            </table>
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
    const tableSelect = document.getElementById('tableSelect');
    const columnSelect = document.getElementById('columnSelect');
    const queryInput = document.getElementById('queryInput');
    const previewBtn = document.getElementById('previewBtn');
    const downloadBtn = document.getElementById('downloadBtn');
    const clearFilterBtn = document.getElementById('clearFilterBtn');
    const previewLoading = document.getElementById('previewLoading');
    const previewHead = document.getElementById('previewHead');
    const previewBody = document.getElementById('previewBody');
    const previewInfo = document.getElementById('previewInfo');
    const statusBadge = document.getElementById('statusBadge');
    const kpiTotal = document.getElementById('kpiTotal');
    const kpiPreview = document.getElementById('kpiPreview');
    const kpiTable = document.getElementById('kpiTable');

    const escHtml = s => String(s === null || s === undefined ? '' : s).replace(/[&<>"']/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#039;'})[c]);

    async function postJson(payload) {
        const fd = new FormData();
        Object.entries(payload).forEach(([k,v]) => fd.append(k, v));
        const res = await fetch('exportation.php', { method: 'POST', body: fd });
        return res.json();
    }

    function setBusy(state) {
        previewBtn.disabled = state;
        downloadBtn.disabled = state;
        previewLoading.classList.toggle('d-none', !state);
    }

    function setStatus(text, cls) {
        statusBadge.className = 'badge ' + cls;
        statusBadge.textContent = text;
    }

    async function loadTables() {
        setStatus('Chargement', 'badge-warning');
        const json = await postJson({ ajax: 'get_tables' });
        if (!json.success) {
            setStatus('Erreur', 'badge-danger');
            return;
        }

        tableSelect.innerHTML = '';
        (json.tables || []).forEach(t => {
            const o = document.createElement('option');
            o.value = t.name;
            o.textContent = t.name + ' (' + Number(t.rows || 0).toLocaleString('fr-FR') + ')';
            tableSelect.appendChild(o);
        });

        if ((json.tables || []).length > 0) {
            kpiTable.textContent = json.tables[0].name;
            await loadColumns(json.tables[0].name);
            await refreshPreview();
        }

        setStatus('Pret', 'badge-success');
    }

    async function loadColumns(tableName) {
        const json = await postJson({ ajax: 'get_columns', table_name: tableName });
        columnSelect.innerHTML = '<option value="__all__">Tous les champs</option>';
        if (!json.success) {
            return;
        }

        (json.columns || []).forEach(col => {
            const opt = document.createElement('option');
            opt.value = col;
            opt.textContent = col;
            columnSelect.appendChild(opt);
        });
    }

    function renderPreview(columns, rows) {
        previewHead.innerHTML = '';
        previewBody.innerHTML = '';

        if (!Array.isArray(columns) || columns.length === 0) {
            previewBody.innerHTML = '<tr><td class="text-center text-muted">Aucune colonne disponible.</td></tr>';
            return;
        }

        const htr = document.createElement('tr');
        columns.forEach(c => {
            const th = document.createElement('th');
            th.textContent = c;
            htr.appendChild(th);
        });
        previewHead.appendChild(htr);

        if (!Array.isArray(rows) || rows.length === 0) {
            const tr = document.createElement('tr');
            const td = document.createElement('td');
            td.colSpan = columns.length;
            td.className = 'text-center text-muted';
            td.textContent = 'Aucune ligne correspondant au filtre.';
            tr.appendChild(td);
            previewBody.appendChild(tr);
            return;
        }

        const frag = document.createDocumentFragment();
        rows.forEach(row => {
            const tr = document.createElement('tr');
            columns.forEach(c => {
                const td = document.createElement('td');
                const value = row[c] ?? '';
                td.textContent = value;
                td.title = value;
                tr.appendChild(td);
            });
            frag.appendChild(tr);
        });
        previewBody.appendChild(frag);
    }

    async function refreshPreview() {
        const tableName = tableSelect.value;
        if (!tableName) {
            return;
        }

        setBusy(true);
        setStatus('Analyse', 'badge-warning');

        try {
            const json = await postJson({
                ajax: 'preview_data',
                table_name: tableName,
                query: queryInput.value.trim(),
                column: columnSelect.value || '__all__'
            });

            if (!json.success) {
                setStatus('Erreur', 'badge-danger');
                previewInfo.textContent = json.message || 'Echec previsualisation';
                return;
            }

            renderPreview(json.columns || [], json.rows || []);
            kpiTotal.textContent = Number(json.total || 0).toLocaleString('fr-FR');
            kpiPreview.textContent = Number((json.rows || []).length).toLocaleString('fr-FR');
            kpiTable.textContent = tableName;
            previewInfo.textContent = 'Apercu: ' + Number((json.rows || []).length).toLocaleString('fr-FR') + ' / ' + Number(json.total || 0).toLocaleString('fr-FR') + ' ligne(s)';
            setStatus('Pret', 'badge-success');
        } catch (e) {
            setStatus('Erreur reseau', 'badge-danger');
            previewInfo.textContent = 'Impossible de charger les donnees.';
        } finally {
            setBusy(false);
        }
    }

    function runExport() {
        const tableName = tableSelect.value;
        if (!tableName) {
            return;
        }

        const qs = new URLSearchParams({
            action: 'download_csv',
            table_name: tableName,
            query: queryInput.value.trim(),
            column: columnSelect.value || '__all__'
        });

        window.location.href = 'exportation.php?' + qs.toString();
    }

    tableSelect.addEventListener('change', async function() {
        kpiTable.textContent = this.value || '-';
        await loadColumns(this.value || '');
        await refreshPreview();
    });

    previewBtn.addEventListener('click', refreshPreview);
    downloadBtn.addEventListener('click', runExport);
    clearFilterBtn.addEventListener('click', async function() {
        queryInput.value = '';
        columnSelect.value = '__all__';
        await refreshPreview();
    });

    queryInput.addEventListener('keydown', function(e) {
        if (e.key === 'Enter') {
            e.preventDefault();
            refreshPreview();
        }
    });

    loadTables();
})();
</script>
<?php render_page_footer(); ?>
