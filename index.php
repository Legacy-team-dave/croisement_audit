<?php
if (extension_loaded('zlib') && !ob_get_level()) {
    ob_start('ob_gzhandler');
}

require_once __DIR__ . '/includes/config.php';
require_once __DIR__ . '/includes/db.php';
require_once __DIR__ . '/includes/html_head.php';
require_once __DIR__ . '/includes/html_sidebar.php';
require_once __DIR__ . '/includes/html_scripts.php';

[$conn, $db_error] = db_connect();
$success_message = '';
$error_message = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && in_array($_POST['action'] ?? '', ['import_data', 'import_chunk'], true)) {
    header('Content-Type: application/json');

    if (!$conn) {
        echo json_encode(['success' => false, 'message' => $db_error]);
        exit;
    }

    if (($_POST['action'] ?? '') === 'import_chunk') {
        $table_name = sanitize_table_name($_POST['table_name'] ?? 'imported_data');
        $headers = json_decode($_POST['headers_json'] ?? '[]', true);
        $rows = json_decode($_POST['rows_json'] ?? '[]', true);
        $reset_table = ($_POST['reset_table'] ?? '0') === '1';

        if (!is_array($headers) || count($headers) === 0) {
            echo json_encode(['success' => false, 'message' => 'Colonnes invalides']);
            exit;
        }

        if (!is_array($rows)) {
            echo json_encode(['success' => false, 'message' => 'Donnees invalides']);
            exit;
        }

        $result = import_chunk_data($conn, $table_name, $headers, $rows, $reset_table);
        echo json_encode($result);
        exit;
    }

    $data_json = $_POST['data_json'] ?? '[]';
    $table_name = sanitize_table_name($_POST['table_name'] ?? 'imported_data');
    $data = json_decode($data_json, true);

    $result = import_excel_data($conn, $data, $table_name);
    echo json_encode($result);
    exit;
}

function sanitize_table_name($table_name) {
    $table_name = preg_replace('/[^a-zA-Z0-9_]/', '_', trim((string) $table_name));
    $table_name = substr($table_name, 0, 60);
    if ($table_name === '') {
        $table_name = 'imported_data';
    }
    if (is_numeric(substr($table_name, 0, 1))) {
        $table_name = 't_' . $table_name;
    }
    return $table_name;
}

function normalize_headers($headers) {
    $headers = array_map(function ($h, $idx) {
        $name = strtolower(trim((string) $h));
        $name = preg_replace('/[^a-zA-Z0-9_]/', '_', $name);
        if ($name === '') {
            $name = 'col_' . ($idx + 1);
        }
        return $name;
    }, $headers, array_keys($headers));

    $used_headers = [];
    foreach ($headers as $index => $header) {
        $candidate = $header;
        $suffix = 1;
        while (isset($used_headers[$candidate])) {
            $candidate = $header . '_' . $suffix;
            $suffix++;
        }
        $used_headers[$candidate] = true;
        $headers[$index] = $candidate;
    }

    return $headers;
}

function create_import_table($conn, $table_name, $headers, $replace_table = false) {
    if (function_exists('apcu_delete')) {
        apcu_delete('visual_table_columns_' . md5(DB_NAME . '|' . $table_name));
    }

    if ($replace_table) {
        if (!$conn->query("DROP TABLE IF EXISTS `$table_name`")) {
            throw new Exception('Erreur suppression table: ' . $conn->error);
        }
    }

    $columns = [];
    foreach ($headers as $header) {
        $columns[] = "`$header` LONGTEXT NULL";
    }

    $create_table = "CREATE TABLE IF NOT EXISTS `$table_name` (
        `id` INT AUTO_INCREMENT PRIMARY KEY,
        " . implode(',', $columns) . ",
        `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP
    ) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci";

    if (!$conn->query($create_table)) {
        throw new Exception('Erreur creation table: ' . $conn->error);
    }
}

function insert_rows_chunk($conn, $table_name, $headers, $rows) {
    if (count($rows) === 0) {
        return ['inserted' => 0, 'failed' => 0];
    }

    $inserted = 0;
    $failed = 0;
    $placeholders = implode(', ', array_fill(0, count($headers), '?'));
    $columns_str = '`' . implode('`, `', $headers) . '`';
    $stmt = $conn->prepare("INSERT INTO `$table_name` ($columns_str) VALUES ($placeholders)");

    if (!$stmt) {
        throw new Exception('Erreur preparation insertion: ' . $conn->error);
    }

    foreach ($rows as $row) {
        while (count($row) < count($headers)) {
            $row[] = null;
        }
        $row = array_slice($row, 0, count($headers));
        $types = str_repeat('s', count($headers));
        $stmt->bind_param($types, ...$row);

        if ($stmt->execute()) {
            $inserted++;
        } else {
            $failed++;
        }
    }

    $stmt->close();
    return ['inserted' => $inserted, 'failed' => $failed];
}

function import_chunk_data($conn, $table_name, $headers, $rows, $reset_table) {
    try {
        $normalized_headers = normalize_headers($headers);
        $conn->begin_transaction();
        create_import_table($conn, $table_name, $normalized_headers, $reset_table);
        $stats = insert_rows_chunk($conn, $table_name, $normalized_headers, $rows);
        $conn->commit();

        return [
            'success' => true,
            'table' => $table_name,
            'inserted' => $stats['inserted'],
            'failed' => $stats['failed']
        ];
    } catch (Exception $e) {
        try {
            $conn->rollback();
        } catch (Throwable $rollback_error) {
        }

        return ['success' => false, 'message' => $e->getMessage()];
    }
}

function import_excel_data($conn, $data, $table_name) {
    if (empty($data) || count($data) < 2) {
        return ['success' => false, 'message' => 'Aucune donnee a importer'];
    }

    try {
        $conn->begin_transaction();

        $headers = array_shift($data);
        $headers = normalize_headers($headers);

        if (count($headers) === 0) {
            return ['success' => false, 'message' => 'Colonnes invalides'];
        }

        create_import_table($conn, $table_name, $headers, true);
        $stats = insert_rows_chunk($conn, $table_name, $headers, $data);
        $conn->commit();

        return [
            'success' => true,
            'message' => $stats['inserted'] . ' lignes importees avec succes' . ($stats['failed'] > 0 ? ' (' . $stats['failed'] . ' echecs)' : ''),
            'table' => $table_name
        ];
    } catch (Exception $e) {
        if ($conn->errno === 0 || $conn->errno >= 0) {
            try {
                $conn->rollback();
            } catch (Throwable $rollback_error) {
            }
        }
        return ['success' => false, 'message' => $e->getMessage()];
    }
}
?>
<?php render_html_head(
    'Import Excel | Croisement Audit',
    "        .drop-zone { border:2px dashed var(--ops-khaki); border-radius:.4rem; padding:2.5rem 1rem; text-align:center; cursor:pointer; background:#f1f5e7; transition:background .2s; }\n" .
    "        .drop-zone.drag-over, .drop-zone:hover { background:#d1e9ff; }\n" .
    "        .check-grid { display:grid; grid-template-columns:repeat(auto-fill,minmax(190px,1fr)); gap:.5rem; margin:.75rem 0; }\n" .
    "        .check-item { border:1px solid #dee2e6; border-radius:.375rem; padding:.45rem .75rem; display:flex; gap:.5rem; align-items:center; background:#f8f9fa; font-size:.875rem; cursor:default; }\n" .
    "        .check-item input { margin:0; cursor:pointer; }",
    ['xlsx' => true]
); ?>

    <!-- Navbar -->
    <nav class="main-header navbar navbar-expand navbar-white navbar-light border-bottom-0">
        <ul class="navbar-nav">
            <li class="nav-item"><a class="nav-link" data-widget="pushmenu" href="#" role="button"><i class="fas fa-bars"></i></a></li>
            <li class="nav-item d-none d-sm-inline-block"><span class="nav-link font-weight-bold">Import de fichier</span></li>
        </ul>
        <ul class="navbar-nav ml-auto">
            <li class="nav-item"><span class="nav-link text-muted small"><i class="far fa-calendar-alt mr-1"></i><?php echo date('d/m/Y'); ?></span></li>
        </ul>
    </nav>

    <?php render_sidebar('index'); ?>

    <!-- Content Wrapper -->
    <div class="content-wrapper">
        <div class="content-header">
            <div class="container-fluid">
                <div class="row mb-2">
                    <div class="col-sm-6"><h1 class="m-0">Import de fichier Excel / CSV</h1></div>
                    <div class="col-sm-6"><ol class="breadcrumb float-sm-right"><li class="breadcrumb-item active">Accueil</li></ol></div>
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

                <div class="row">
                    <!-- Import card -->
                    <div class="col-lg-8 col-12">
                        <div class="card card-primary card-outline">
                            <div class="card-header">
                                <h3 class="card-title"><i class="fas fa-file-upload mr-2"></i>Sélectionner un fichier</h3>
                            </div>
                            <div class="card-body">
                                <label class="drop-zone w-100 mb-3" id="fileBox" for="excelFile">
                                    <i class="fas fa-cloud-upload-alt fa-2x text-primary d-block mb-2"></i>
                                    Cliquez ou glissez votre fichier ici (.xlsx, .xls, .csv, .ods)
                                </label>
                                <input id="excelFile" type="file" accept=".xlsx,.xls,.csv,.ods" class="d-none">

                                <div class="form-row">
                                    <div class="col-md-7">
                                        <div class="form-group">
                                            <label for="tableName"><i class="fas fa-tag mr-1"></i>Nom de la table</label>
                                            <input id="tableName" type="text" class="form-control" placeholder="ex: clients_2026">
                                        </div>
                                    </div>
                                    <div class="col-md-5">
                                        <div class="form-group">
                                            <label><i class="fas fa-info-circle mr-1"></i>État</label>
                                            <div id="status" class="form-control-plaintext text-muted">Aucun fichier chargé</div>
                                        </div>
                                    </div>
                                </div>

                                <div class="mb-3">
                                    <button class="btn btn-primary mr-2"  id="loadBtn"   type="button"><i class="fas fa-folder-open mr-1"></i>Charger</button>
                                    <button class="btn btn-default mr-2"  id="resetBtn"  type="button"><i class="fas fa-redo mr-1"></i>Réinitialiser</button>
                                    <button class="btn btn-success"       id="importBtn" type="button"><i class="fas fa-database mr-1"></i>Importer dans la BD</button>
                                </div>

                                <!-- Progress -->
                                <div id="progressPanel" class="d-none">
                                    <div class="d-flex justify-content-between align-items-center mb-1">
                                        <span class="font-weight-bold text-dark" id="progressTitle">Traitement</span>
                                        <span class="text-muted" id="progressPercent">0%</span>
                                    </div>
                                    <div class="progress mb-1" style="height:20px;">
                                        <div id="progressBar" class="progress-bar progress-bar-striped progress-bar-animated bg-primary"
                                             role="progressbar" style="width:0%;transition:width .25s ease;"></div>
                                    </div>
                                    <small class="text-muted" id="progressStatus">En attente…</small>
                                </div>
                            </div>
                        </div>
                    </div>

                    <!-- Info boxes -->
                    <div class="col-lg-4 col-12">
                        <div class="info-box shadow-sm">
                            <span class="info-box-icon bg-info elevation-1"><i class="fas fa-file-excel"></i></span>
                            <div class="info-box-content">
                                <span class="info-box-text">Formats supportés</span>
                                <span class="info-box-number" style="font-size:1rem;">.xlsx .xls .csv .ods</span>
                            </div>
                        </div>
                        <div class="info-box shadow-sm">
                            <span class="info-box-icon bg-success elevation-1"><i class="fas fa-bolt"></i></span>
                            <div class="info-box-content">
                                <span class="info-box-text">Import par lots</span>
                                <span class="info-box-number">250 lignes / lot</span>
                            </div>
                        </div>
                        <div class="info-box shadow-sm">
                            <span class="info-box-icon bg-warning elevation-1"><i class="fas fa-compress-arrows-alt"></i></span>
                            <div class="info-box-content">
                                <span class="info-box-text">Compression GZIP</span>
                                <span class="info-box-number">Activée</span>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- Preview section -->
                <div id="preview" class="row d-none">
                    <div class="col-12">
                        <div class="card card-secondary card-outline">
                            <div class="card-header">
                                <h3 class="card-title"><i class="fas fa-eye mr-2"></i>Aperçu et sélection des colonnes</h3>
                                <div class="card-tools"><button type="button" class="btn btn-tool" data-card-widget="collapse"><i class="fas fa-minus"></i></button></div>
                            </div>
                            <div class="card-body">
                                <p class="text-muted mb-2">Cochez les colonnes à inclure dans l'import :</p>
                                <div id="columns" class="check-grid mb-3"></div>
                                <div class="table-responsive">
                                    <table class="table table-bordered table-sm table-striped table-hover mb-0">
                                        <thead id="thead" class="thead-dark"></thead>
                                        <tbody id="tbody"></tbody>
                                    </table>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>

            </div>
        </section>
    </div><!-- /.content-wrapper -->

    <footer class="main-footer">
        <strong>&copy; <?php echo date('Y'); ?> Croisement Audit.</strong>
        <div class="float-right d-none d-sm-inline-block"><b>v</b> 2.0</div>
    </footer>
</div><!-- /wrapper -->

<?php render_scripts_cdn(); ?>
<script>
    const fileInput       = document.getElementById('excelFile');
    const fileBox         = document.getElementById('fileBox');
    const loadBtn         = document.getElementById('loadBtn');
    const resetBtn        = document.getElementById('resetBtn');
    const importBtn       = document.getElementById('importBtn');
    const preview         = document.getElementById('preview');
    const columns         = document.getElementById('columns');
    const thead           = document.getElementById('thead');
    const tbody           = document.getElementById('tbody');
    const statusText      = document.getElementById('status');
    const tableNameInput  = document.getElementById('tableName');
    const progressPanel   = document.getElementById('progressPanel');
    const progressBar     = document.getElementById('progressBar');
    const progressPercent = document.getElementById('progressPercent');
    const progressStatus  = document.getElementById('progressStatus');
    const progressTitle   = document.getElementById('progressTitle');

    let headers = [], rows = [], selectedColumns = [], currentFileName = '';
    const CHUNK_SIZE = 250;

    const escHtml = s => String(s).replace(/[&<>"']/g,
        c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#039;'})[c]);
    const safeTableName = n => {
        let v = n.replace(/\.[^/.]+$/, '').replace(/[^a-zA-Z0-9_]/g, '_').slice(0, 60) || 'imported_data';
        return /^\d/.test(v) ? 't_' + v : v;
    };
    const setDisabled = d => [loadBtn, resetBtn, importBtn, fileInput].forEach(el => el.disabled = d);

    function updateProgress(pct, msg, title) {
        const p = Math.max(0, Math.min(100, pct));
        progressPanel.classList.remove('d-none');
        if (title) progressTitle.textContent = title;
        progressBar.style.width     = p + '%';
        progressPercent.textContent = Math.round(p) + '%';
        progressStatus.textContent  = msg;
    }
    function resetProgress() {
        progressPanel.classList.add('d-none');
        progressBar.style.width = '0%'; progressPercent.textContent = '0%';
        progressStatus.textContent = 'En attente'; progressTitle.textContent = 'Traitement';
    }
    function updateFileLabel() {
        if (fileInput.files.length) {
            fileBox.innerHTML = '<i class="fas fa-file-excel fa-2x text-success d-block mb-2"></i>' + escHtml(fileInput.files[0].name);
            statusText.textContent = 'Prêt à charger';
        } else {
            fileBox.innerHTML = '<i class="fas fa-cloud-upload-alt fa-2x text-primary d-block mb-2"></i>Cliquez ou glissez votre fichier ici (.xlsx, .xls, .csv, .ods)';
            statusText.textContent = 'Aucun fichier chargé';
        }
    }

    function renderPreview() {
        const htr = document.createElement('tr');
        headers.forEach(h => { const th = document.createElement('th'); th.textContent = h; htr.appendChild(th); });
        thead.innerHTML = ''; thead.appendChild(htr);
        const tbFrag = document.createDocumentFragment();
        rows.slice(0, 10).forEach(r => {
            const row = document.createElement('tr');
            headers.forEach((_, i) => { const td = document.createElement('td'); td.textContent = r[i] ?? ''; row.appendChild(td); });
            tbFrag.appendChild(row);
        });
        tbody.innerHTML = ''; tbody.appendChild(tbFrag);
        const colFrag = document.createDocumentFragment();
        selectedColumns = headers.map((_, i) => i);
        headers.forEach((h, i) => {
            const lbl = document.createElement('label'); lbl.className = 'check-item';
            const cb  = document.createElement('input'); cb.type = 'checkbox'; cb.checked = true; cb.value = i;
            cb.addEventListener('change', () => {
                selectedColumns = Array.from(columns.querySelectorAll('input:checked')).map(el => +el.value);
            });
            const sp = document.createElement('span'); sp.textContent = h;
            lbl.append(cb, sp); colFrag.appendChild(lbl);
        });
        columns.innerHTML = ''; columns.appendChild(colFrag);
        preview.classList.remove('d-none');
        statusText.textContent = rows.length + ' lignes détectées (10 affichées)';
    }

    function parseCSV(file, shouldPreview) {
        return new Promise((res, rej) => {
            const r = new FileReader();
            r.onprogress = e => e.lengthComputable && updateProgress((e.loaded/e.total)*35, 'Lecture CSV…', 'Lecture');
            r.onload = e => {
                const matrix = String(e.target.result||'').trim().split('\n').map(l => l.split(',').map(c => c.trim().replace(/^"|"$/g,'')));
                if (matrix.length < 2) return rej(new Error('Fichier trop petit.'));
                headers = matrix[0].map(v => String(v||'')); rows = matrix.slice(1).filter(r => r.some(c => String(c||'').trim()));
                updateProgress(45, 'CSV analysé.', 'Lecture'); if (shouldPreview) renderPreview(); res();
            };
            r.onerror = () => rej(new Error('Erreur de lecture CSV.')); r.readAsText(file);
        });
    }
    function parseExcel(file, shouldPreview) {
        return new Promise((res, rej) => {
            const r = new FileReader();
            r.onprogress = e => e.lengthComputable && updateProgress((e.loaded/e.total)*35, 'Lecture Excel…', 'Lecture');
            r.onload = e => {
                const wb = XLSX.read(new Uint8Array(e.target.result), {type:'array'});
                const matrix = XLSX.utils.sheet_to_json(wb.Sheets[wb.SheetNames[0]], {header:1, defval:''});
                if (!matrix || matrix.length < 2) return rej(new Error('Fichier trop petit.'));
                headers = matrix[0].map(v => String(v||'')); rows = matrix.slice(1).filter(r => r.some(c => String(c||'').trim()));
                updateProgress(45, 'Classeur analysé.', 'Lecture'); if (shouldPreview) renderPreview(); res();
            };
            r.onerror = () => rej(new Error('Erreur de lecture Excel.')); r.readAsArrayBuffer(file);
        });
    }
    async function ensureFileLoaded(shouldPreview) {
        if (headers.length && rows.length) return;
        if (!fileInput.files.length) throw new Error('Sélectionnez un fichier.');
        const file = fileInput.files[0];
        currentFileName = safeTableName(file.name);
        if (!tableNameInput.value.trim()) tableNameInput.value = currentFileName;
        const n = file.name.toLowerCase();
        if (n.endsWith('.csv')) await parseCSV(file, shouldPreview);
        else if (n.match(/\.(xlsx|xls|ods)$/)) await parseExcel(file, shouldPreview);
        else throw new Error('Format non supporté.');
    }

    async function sendChunk(tableName, selHeaders, chunkRows, reset) {
        const fd = new FormData();
        fd.append('action','import_chunk'); fd.append('table_name',tableName);
        fd.append('headers_json',JSON.stringify(selHeaders)); fd.append('rows_json',JSON.stringify(chunkRows));
        fd.append('reset_table', reset ? '1' : '0');
        return (await fetch(window.location.href, {method:'POST',body:fd})).json();
    }
    async function importDirectly() {
        await ensureFileLoaded(true);
        if (!selectedColumns.length) throw new Error('Sélectionnez au moins une colonne.');
        const tableName  = safeTableName(tableNameInput.value || currentFileName || 'imported_data');
        const selHeaders = selectedColumns.map(i => headers[i]);
        const selRows    = rows.map(r => selectedColumns.map(i => r[i] ?? ''));
        if (!selRows.length) throw new Error('Aucune ligne à importer.');
        let imported = 0, failed = 0;
        const total = Math.ceil(selRows.length / CHUNK_SIZE);
        for (let i = 0; i < total; i++) {
            updateProgress(45 + (i/total)*55, 'Lot ' + (i+1) + ' / ' + total + '…', 'Importation');
            const result = await sendChunk(tableName, selHeaders, selRows.slice(i*CHUNK_SIZE, (i+1)*CHUNK_SIZE), i===0);
            if (!result.success) throw new Error(result.message || "Erreur d'importation.");
            imported += result.inserted||0; failed += result.failed||0;
        }
        updateProgress(100, 'Import terminé — ' + imported + ' lignes insérées.', 'Importation');
        statusText.textContent = imported + ' lignes importées' + (failed > 0 ? ' (' + failed + ' échecs)' : '');
        setTimeout(() => { window.location.href = 'visualisation.php'; }, 700);
    }

    loadBtn.addEventListener('click', async () => {
        try   { setDisabled(true); await ensureFileLoaded(true); updateProgress(100, 'Prêt pour importation.', 'Lecture'); }
        catch (e) { alert(e.message); resetProgress(); } finally { setDisabled(false); }
    });
    importBtn.addEventListener('click', async () => {
        try   { setDisabled(true); await importDirectly(); }
        catch (e) { alert(e.message); resetProgress(); setDisabled(false); }
    });
    resetBtn.addEventListener('click', () => {
        fileInput.value=''; headers=[]; rows=[]; selectedColumns=[]; currentFileName='';
        tableNameInput.value=''; columns.innerHTML=''; thead.innerHTML=''; tbody.innerHTML='';
        preview.classList.add('d-none'); resetProgress(); updateFileLabel();
    });
    fileInput.addEventListener('change', updateFileLabel);
    fileBox.addEventListener('dragover',  e => { e.preventDefault(); fileBox.classList.add('drag-over'); });
    fileBox.addEventListener('dragleave', () => fileBox.classList.remove('drag-over'));
    fileBox.addEventListener('drop', e => {
        e.preventDefault(); fileBox.classList.remove('drag-over');
        fileInput.files = e.dataTransfer.files; updateFileLabel();
    });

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
</script>
<?php render_page_footer(); ?>
