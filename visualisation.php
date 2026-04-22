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

define('DEFAULT_PAGE_SIZE', 100);
define('WARMUP_CACHE_FILE', __DIR__ . DIRECTORY_SEPARATOR . 'cache' . DIRECTORY_SEPARATOR . 'warmup_cache.json');
define('VISUAL_SCHEMA_CACHE_TTL', 600);

function get_warmup_tables_cache() {
    $key = 'project_warmup_' . md5(DB_NAME);

    if (function_exists('apcu_fetch')) {
        $ok = false;
        $cached = apcu_fetch($key, $ok);
        if ($ok && is_array($cached) && is_array($cached['tables'] ?? null)) {
            return $cached['tables'];
        }
    }

    if (!is_file(WARMUP_CACHE_FILE)) {
        return null;
    }

    $json = @file_get_contents(WARMUP_CACHE_FILE);
    if ($json === false || $json === '') {
        return null;
    }

    $cached = json_decode($json, true);
    if (!is_array($cached) || !is_array($cached['tables'] ?? null)) {
        return null;
    }

    return $cached['tables'];
}

function get_cached_table_columns($conn, $table_name) {
    $key = 'visual_table_columns_' . md5(DB_NAME . '|' . $table_name);

    if (function_exists('apcu_fetch')) {
        $ok = false;
        $cached = apcu_fetch($key, $ok);
        if ($ok && is_array($cached) && count($cached) > 0) {
            return $cached;
        }
    }

    $columns_result = $conn->query("SHOW COLUMNS FROM `$table_name`");
    $headers = [];
    if ($columns_result) {
        while ($row = $columns_result->fetch_assoc()) {
            $headers[] = $row['Field'];
        }
    }

    if (function_exists('apcu_store') && count($headers) > 0) {
        apcu_store($key, $headers, VISUAL_SCHEMA_CACHE_TTL);
    }

    return $headers;
}

function get_preferred_search_columns($headers) {
    $preferred = [];
    foreach ($headers as $header) {
        $h = strtolower((string)$header);
        if ($h === 'id' || $h === 'created_at') {
            continue;
        }
        if ($h === 'matricule' || preg_match('/nom|name|prenom|postnom|lastname|firstname/', $h)) {
            $preferred[] = $header;
        }
    }
    return array_values(array_unique($preferred));
}

[$conn, $db_error] = db_connect();

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['ajax'])) {
    header('Content-Type: application/json');

    if (!$conn) {
        echo json_encode(['success' => false, 'message' => $db_error]);
        exit;
    }

    if ($_POST['ajax'] === 'get_tables') {
        $cached_tables = get_warmup_tables_cache();
        if (is_array($cached_tables) && count($cached_tables) > 0) {
            echo json_encode(['success' => true, 'tables' => $cached_tables, 'cached' => true]);
            exit;
        }

        $sql = "SELECT TABLE_NAME, TABLE_ROWS
            FROM information_schema.TABLES
            WHERE TABLE_SCHEMA = ?
            ORDER BY TABLE_NAME ASC";
        $stmt = $conn->prepare($sql);
        $tables = [];
        if ($stmt) {
            $stmt->bind_param('s', $schema_name);
            $schema_name = DB_NAME;
            $stmt->execute();
            $result = $stmt->get_result();
            while ($row = $result->fetch_assoc()) {
                $tables[] = [
                    'name' => $row['TABLE_NAME'],
                    'rows' => (int) ($row['TABLE_ROWS'] ?? 0)
                ];
            }
            $stmt->close();
        }
        echo json_encode(['success' => true, 'tables' => $tables]);
        exit;
    }

    if ($_POST['ajax'] === 'get_table_data') {
        $table_name = preg_replace('/[^a-zA-Z0-9_]/', '', $_POST['table_name'] ?? '');
        $page = max(1, (int) ($_POST['page'] ?? 1));
        $search = trim((string) ($_POST['query'] ?? ''));
        $page_size = DEFAULT_PAGE_SIZE;
        $offset = ($page - 1) * $page_size;

        if ($table_name === '') {
            echo json_encode(['success' => false, 'message' => 'Nom de table invalide']);
            exit;
        }

        $headers = get_cached_table_columns($conn, $table_name);

        if (count($headers) === 0) {
            echo json_encode(['success' => false, 'message' => 'Aucune colonne disponible']);
            exit;
        }

        $searchable_headers = array_values(array_filter($headers, function ($header) {
            return $header !== 'id' && $header !== 'created_at';
        }));

        if (stripos($table_name, 'epm') === 0) {
            $epm_preferred = get_preferred_search_columns($headers);
            if (count($epm_preferred) > 0) {
                $searchable_headers = $epm_preferred;
            }
        }

        $where_sql = '';
        $params = [];
        $types = '';
        if ($search !== '' && count($searchable_headers) > 0) {
            $like = '%' . $search . '%';
            $parts = [];
            foreach ($searchable_headers as $header) {
                $parts[] = "`$header` LIKE ?";
                $params[] = $like;
                $types .= 's';
            }
            $where_sql = ' WHERE ' . implode(' OR ', $parts);
        }

        $count_sql = "SELECT COUNT(*) AS total FROM `$table_name`" . $where_sql;
        $count_stmt = $conn->prepare($count_sql);
        $total = 0;
        if ($count_stmt) {
            if ($types !== '') {
                $count_stmt->bind_param($types, ...$params);
            }
            $count_stmt->execute();
            $count_result = $count_stmt->get_result();
            $count_row = $count_result ? $count_result->fetch_assoc() : ['total' => 0];
            $total = (int) ($count_row['total'] ?? 0);
            $count_stmt->close();
        }

        $data_sql = "SELECT * FROM `$table_name`" . $where_sql . " LIMIT $page_size OFFSET $offset";
        $data = [];
        $data_stmt = $conn->prepare($data_sql);
        if ($data_stmt) {
            if ($types !== '') {
                $data_stmt->bind_param($types, ...$params);
            }
            $data_stmt->execute();
            $data_result = $data_stmt->get_result();
            while ($row = $data_result->fetch_assoc()) {
                $data[] = $row;
            }
            $data_stmt->close();
        }

        echo json_encode([
            'success' => true,
            'headers' => $headers,
            'data' => $data,
            'page' => $page,
            'pageSize' => $page_size,
            'total' => $total,
            'pages' => max(1, (int) ceil($total / $page_size))
        ]);
        exit;
    }

    if ($_POST['ajax'] === 'get_suggestions') {
        $table_name = preg_replace('/[^a-zA-Z0-9_]/', '', $_POST['table_name'] ?? '');
        $query = trim((string) ($_POST['query'] ?? ''));

        if ($table_name === '' || $query === '') {
            echo json_encode(['success' => true, 'suggestions' => []]);
            exit;
        }

        $headers = array_values(array_filter(get_cached_table_columns($conn, $table_name), function ($header) {
            return $header !== 'id' && $header !== 'created_at';
        }));

        if (stripos($table_name, 'epm') === 0) {
            $epm_preferred = get_preferred_search_columns($headers);
            if (count($epm_preferred) > 0) {
                $headers = $epm_preferred;
            }
        }

        $suggestions = [];
        $seen = [];
        $like = '%' . $query . '%';
        foreach ($headers as $header) {
            if (count($suggestions) >= 10) {
                break;
            }

            $sql = "SELECT DISTINCT `$header` AS suggestion FROM `$table_name` WHERE `$header` LIKE ? AND `$header` IS NOT NULL AND `$header` <> '' LIMIT 10";
            $stmt = $conn->prepare($sql);
            if (!$stmt) {
                continue;
            }
            $stmt->bind_param('s', $like);
            $stmt->execute();
            $result = $stmt->get_result();
            while ($row = $result->fetch_assoc()) {
                $value = (string) ($row['suggestion'] ?? '');
                if ($value !== '' && !isset($seen[$value])) {
                    $seen[$value] = true;
                    $suggestions[] = $value;
                    if (count($suggestions) >= 10) {
                        break 2;
                    }
                }
            }
            $stmt->close();
        }

        echo json_encode(['success' => true, 'suggestions' => $suggestions]);
        exit;
    }

    if ($_POST['ajax'] === 'rename_table') {
        $old_name = preg_replace('/[^a-zA-Z0-9_]/', '', (string)($_POST['old_name'] ?? ''));
        $new_name = preg_replace('/[^a-zA-Z0-9_]/', '', (string)($_POST['new_name'] ?? ''));

        if ($old_name === '' || $new_name === '') {
            echo json_encode(['success' => false, 'message' => 'Nom de table invalide.']);
            exit;
        }
        if (strlen($new_name) > 64) {
            echo json_encode(['success' => false, 'message' => 'Le nouveau nom de table est trop long (max 64).']);
            exit;
        }
        if (!preg_match('/^[a-zA-Z0-9_]+$/', $new_name)) {
            echo json_encode(['success' => false, 'message' => 'Le nom de table ne peut contenir que lettres, chiffres et underscore.']);
            exit;
        }
        if (strcasecmp($old_name, $new_name) === 0) {
            echo json_encode(['success' => false, 'message' => 'Le nouveau nom est identique au nom actuel.']);
            exit;
        }

        $exists_old = false;
        $exists_new = false;
        $exists_sql = "SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ? LIMIT 1";
        $stmt_old = $conn->prepare($exists_sql);
        if ($stmt_old) {
            $schema_name = DB_NAME;
            $stmt_old->bind_param('ss', $schema_name, $old_name);
            $stmt_old->execute();
            $res_old = $stmt_old->get_result();
            $exists_old = (bool)($res_old && $res_old->fetch_assoc());
            $stmt_old->close();
        }
        $stmt_new = $conn->prepare($exists_sql);
        if ($stmt_new) {
            $schema_name = DB_NAME;
            $stmt_new->bind_param('ss', $schema_name, $new_name);
            $stmt_new->execute();
            $res_new = $stmt_new->get_result();
            $exists_new = (bool)($res_new && $res_new->fetch_assoc());
            $stmt_new->close();
        }

        if (!$exists_old) {
            echo json_encode(['success' => false, 'message' => 'Table source introuvable.']);
            exit;
        }
        if ($exists_new) {
            echo json_encode(['success' => false, 'message' => 'Une table avec ce nom existe deja.']);
            exit;
        }

        $sql = 'RENAME TABLE ' . quote_ident($old_name) . ' TO ' . quote_ident($new_name);
        if (!$conn->query($sql)) {
            echo json_encode(['success' => false, 'message' => 'Echec du renommage: ' . $conn->error]);
            exit;
        }

        if (function_exists('apcu_delete')) {
            apcu_delete('visual_table_columns_' . md5(DB_NAME . '|' . $old_name));
            apcu_delete('visual_table_columns_' . md5(DB_NAME . '|' . $new_name));
            apcu_delete('project_warmup_' . md5(DB_NAME));
        }
        if (is_file(WARMUP_CACHE_FILE)) {
            @unlink(WARMUP_CACHE_FILE);
        }

        echo json_encode(['success' => true, 'old_name' => $old_name, 'new_name' => $new_name]);
        exit;
    }

    echo json_encode(['success' => false, 'message' => 'Action AJAX inconnue']);
    exit;
}
?>
<?php render_html_head(
    'Visualisation | Croisement Audit',
    "        .info-box        { cursor:pointer; transition:transform .15s,box-shadow .15s; border:1px solid rgba(47,60,31,.12); }\n" .
    "        .info-box:hover  { transform:translateY(-3px); box-shadow:0 6px 20px rgba(0,0,0,.18); }\n" .
    "        .info-box-text   { white-space:nowrap; overflow:hidden; text-overflow:ellipsis; }\n" .
    "        .suggestion-list { position:absolute; top:100%; left:0; right:0; background:#fff; border:1px solid #ced4da; border-top:0; border-radius:0 0 .375rem .375rem; max-height:220px; overflow-y:auto; z-index:999; display:none; }\n" .
    "        .suggestion-list.open { display:block; }\n" .
    "        .suggestion-item { padding:.45rem .75rem; cursor:pointer; border-bottom:1px solid #f0f0f0; font-size:.875rem; }\n" .
    "        .suggestion-item:hover { background:#f0f8ff; }\n" .
    "        #dataTable td    { max-width:260px; overflow:hidden; text-overflow:ellipsis; white-space:nowrap; }\n" .
    "        #dataTable td:hover { white-space:normal; word-break:break-word; }"
); ?>

    <!-- Navbar -->
    <nav class="main-header navbar navbar-expand navbar-white navbar-light border-bottom-0">
        <ul class="navbar-nav">
            <li class="nav-item"><a class="nav-link" data-widget="pushmenu" href="#" role="button"><i class="fas fa-bars"></i></a></li>
            <li class="nav-item d-none d-sm-inline-block"><span class="nav-link font-weight-bold">Visualisation des données</span></li>
        </ul>
        <ul class="navbar-nav ml-auto">
            <li class="nav-item"><span class="nav-link text-muted small"><i class="far fa-calendar-alt mr-1"></i><?php echo date('d/m/Y'); ?></span></li>
        </ul>
    </nav>

    <?php render_sidebar('visualisation'); ?>

    <!-- Content Wrapper -->
    <div class="content-wrapper">
        <div class="content-header">
            <div class="container-fluid">
                <div class="row mb-2">
                    <div class="col-sm-6"><h1 class="m-0">Visualisation des données</h1></div>
                    <div class="col-sm-6">
                        <ol class="breadcrumb float-sm-right">
                            <li class="breadcrumb-item"><a href="index.php">Accueil</a></li>
                            <li class="breadcrumb-item active">Visualisation</li>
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

                <!-- Tables list -->
                <div id="tablesView">
                    <div class="card card-primary card-outline">
                        <div class="card-header">
                            <h3 class="card-title"><i class="fas fa-database mr-2"></i>Tables disponibles</h3>
                            <div class="card-tools">
                                <div class="input-group input-group-sm" style="width:220px;">
                                    <input id="tableFilter" type="text" class="form-control" placeholder="Filtrer les tables…">
                                    <div class="input-group-append"><span class="input-group-text"><i class="fas fa-search"></i></span></div>
                                </div>
                            </div>
                        </div>
                        <div class="card-body">
                            <div id="tablesLoading" class="text-center p-4">
                                <div class="spinner-border text-primary" role="status"></div>
                                <div class="mt-2 text-muted">Chargement des tables…</div>
                            </div>
                            <div id="cards" class="row"></div>
                            <div id="emptyTables" class="text-center text-muted p-4 d-none">
                                <i class="fas fa-inbox fa-2x mb-2 d-block"></i>Aucune table trouvée.
                            </div>
                        </div>
                    </div>
                </div>

                <!-- Data view -->
                <div id="dataView" class="d-none">
                    <div class="card card-secondary card-outline">
                        <div class="card-header">
                            <h3 class="card-title" id="activeTableLabel"><i class="fas fa-table mr-2"></i>Table</h3>
                            <div class="card-tools d-flex align-items-center" style="gap:.5rem;">
                                <button id="renameTableBtn" class="btn btn-sm btn-warning"><i class="fas fa-i-cursor mr-1"></i>Renommer table</button>
                                <div class="input-group input-group-sm mr-2" style="width:290px;position:relative;">
                                    <input id="searchInput" type="text" class="form-control" placeholder="Rechercher (matricule ou nom)…">
                                    <div class="input-group-append"><span class="input-group-text"><i class="fas fa-search"></i></span></div>
                                    <div id="suggestions" class="suggestion-list"></div>
                                </div>
                                <button id="backBtn" class="btn btn-sm btn-default"><i class="fas fa-arrow-left mr-1"></i>Retour</button>
                            </div>
                        </div>
                        <div class="card-body p-0">
                            <div id="dataLoading" class="text-center p-4 d-none">
                                <div class="spinner-border text-secondary" role="status"></div>
                                <div class="mt-2 text-muted">Chargement…</div>
                            </div>
                            <div id="tableContainer" class="table-responsive">
                                <table id="dataTable" class="table table-bordered table-hover table-sm mb-0">
                                    <thead id="thead" class="thead-dark"></thead>
                                    <tbody id="tbody"></tbody>
                                </table>
                            </div>
                        </div>
                        <div class="card-footer clearfix">
                            <div class="float-left text-muted small" id="tableMeta">0 résultat(s)</div>
                            <div class="float-right d-flex align-items-center" style="gap:.5rem;">
                                <span id="pageInfo" class="text-muted small mr-2">Page 1 / 1</span>
                                <ul class="pagination pagination-sm mb-0">
                                    <li class="page-item" id="prevLi"><button id="prevBtn" class="page-link"><i class="fas fa-chevron-left"></i></button></li>
                                    <li class="page-item" id="nextLi"><button id="nextBtn" class="page-link"><i class="fas fa-chevron-right"></i></button></li>
                                </ul>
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
    const cards           = document.getElementById('cards');
    const emptyTables     = document.getElementById('emptyTables');
    const tablesLoading   = document.getElementById('tablesLoading');
    const tablesView      = document.getElementById('tablesView');
    const dataView        = document.getElementById('dataView');
    const dataLoading     = document.getElementById('dataLoading');
    const tableContainer  = document.getElementById('tableContainer');
    const backBtn         = document.getElementById('backBtn');
    const thead           = document.getElementById('thead');
    const tbody           = document.getElementById('tbody');
    const searchInput     = document.getElementById('searchInput');
    const suggestions     = document.getElementById('suggestions');
    const pageInfo        = document.getElementById('pageInfo');
    const tableMeta       = document.getElementById('tableMeta');
    const activeTableLabel = document.getElementById('activeTableLabel');
    const prevBtn         = document.getElementById('prevBtn');
    const nextBtn         = document.getElementById('nextBtn');
    const prevLi          = document.getElementById('prevLi');
    const nextLi          = document.getElementById('nextLi');
    const tableFilter     = document.getElementById('tableFilter');
    const renameTableBtn  = document.getElementById('renameTableBtn');

    let currentTableName = '', currentPage = 1, totalPages = 1, currentQuery = '';
    let tableDataCtrl = null, suggestCtrl = null;

    const escHtml = s => String(s===null||s===undefined?'':s).replace(/[&<>"']/g,
        c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#039;'})[c]);

    function debounce(fn, ms) { let t; return (...a) => { clearTimeout(t); t = setTimeout(() => fn(...a), ms); }; }

    const COLORS = ['bg-info','bg-success','bg-warning','bg-danger','bg-primary','bg-secondary'];
    function tableColor(name) {
        let h = 0; for (let i = 0; i < name.length; i++) h = (h*31 + name.charCodeAt(i)) & 0xFFFF;
        return COLORS[h % COLORS.length];
    }

    async function postJson(payload, signal) {
        const fd = new FormData();
        Object.entries(payload).forEach(([k,v]) => fd.append(k,v));
        return (await fetch(window.location.href, {method:'POST', body:fd, signal})).json();
    }

    async function loadTables() {
        tablesLoading.classList.remove('d-none');
        try {
            const result = await postJson({ajax:'get_tables'});
            tablesLoading.classList.add('d-none');
            cards.innerHTML = '';
            if (!result.success || !result.tables || !result.tables.length) {
                emptyTables.classList.remove('d-none'); return;
            }
            emptyTables.classList.add('d-none');
            const frag = document.createDocumentFragment();
            result.tables.forEach(t => {
                const col = document.createElement('div');
                col.className = 'col-lg-3 col-md-4 col-sm-6 col-12 table-card-col';
                col.setAttribute('data-name', t.name.toLowerCase());
                col.innerHTML = '<div class="info-box">'
                    + '<span class="info-box-icon ' + tableColor(t.name) + ' elevation-1"><i class="fas fa-table"></i></span>'
                    + '<div class="info-box-content">'
                    + '<span class="info-box-text" title="' + escHtml(t.name) + '">' + escHtml(t.name) + '</span>'
                    + '<span class="info-box-number">' + Number(t.rows).toLocaleString('fr-FR') + '</span>'
                    + '<div class="progress"><div class="progress-bar" style="width:0%"></div></div>'
                    + '<span class="progress-description text-primary small">Cliquer pour ouvrir</span>'
                    + '</div></div>';
                col.querySelector('.info-box').addEventListener('click', () => openTable(t.name, 1, ''));
                frag.appendChild(col);
            });
            cards.appendChild(frag);
        } catch(e) { tablesLoading.classList.add('d-none'); }
    }

    tableFilter.addEventListener('input', debounce(e => {
        const q = e.target.value.toLowerCase();
        document.querySelectorAll('.table-card-col').forEach(c =>
            c.classList.toggle('d-none', !c.getAttribute('data-name').includes(q)));
    }, 150));

    function renderTable(headers, rows) {
        const htr = document.createElement('tr');
        headers.forEach(h => { const th = document.createElement('th'); th.textContent = h; htr.appendChild(th); });
        thead.innerHTML = ''; thead.appendChild(htr);
        const frag = document.createDocumentFragment();
        rows.forEach(row => {
            const tr = document.createElement('tr');
            headers.forEach(h => {
                const td = document.createElement('td');
                const val = row[h] ?? ''; td.textContent = val; td.title = val;
                tr.appendChild(td);
            });
            frag.appendChild(tr);
        });
        tbody.innerHTML = ''; tbody.appendChild(frag);
    }

    async function openTable(tableName, page, query) {
        if (tableDataCtrl) tableDataCtrl.abort();
        tableDataCtrl = new AbortController();
        dataLoading.classList.remove('d-none'); tableContainer.classList.add('d-none');
        try {
            const result = await postJson(
                {ajax:'get_table_data', table_name:tableName, page, query},
                tableDataCtrl.signal
            );
            if (!result.success) return;
            currentTableName = tableName; currentPage = result.page||1; totalPages = result.pages||1; currentQuery = query;
            renderTable(result.headers||[], result.data||[]);
            searchInput.value = query; suggestions.classList.remove('open');
            tableMeta.textContent = (result.total||0).toLocaleString('fr-FR') + ' résultat(s)';
            activeTableLabel.innerHTML = '<i class="fas fa-table mr-2"></i>' + escHtml(tableName);
            pageInfo.textContent = 'Page ' + currentPage + ' / ' + totalPages;
            prevLi.classList.toggle('disabled', currentPage <= 1);
            nextLi.classList.toggle('disabled', currentPage >= totalPages);
            tablesView.classList.add('d-none'); dataView.classList.remove('d-none');
        } catch(e) { if (e.name === 'AbortError') return; }
        finally { dataLoading.classList.add('d-none'); tableContainer.classList.remove('d-none'); }
    }

    async function updateSuggestions(query) {
        if (!currentTableName || query.length < 2) { suggestions.classList.remove('open'); suggestions.innerHTML = ''; return; }
        if (suggestCtrl) suggestCtrl.abort();
        suggestCtrl = new AbortController();
        try {
            const result = await postJson({ajax:'get_suggestions', table_name:currentTableName, query}, suggestCtrl.signal);
            const items = result.success ? (result.suggestions||[]) : [];
            const frag  = document.createDocumentFragment();
            items.forEach(v => {
                const d = document.createElement('div'); d.className='suggestion-item'; d.textContent=v;
                d.addEventListener('click', () => { searchInput.value=v; openTable(currentTableName,1,v); suggestions.classList.remove('open'); });
                frag.appendChild(d);
            });
            suggestions.innerHTML = ''; suggestions.appendChild(frag);
            suggestions.classList.toggle('open', items.length > 0);
        } catch(e) { if (e.name !== 'AbortError') suggestions.classList.remove('open'); }
    }

    searchInput.addEventListener('input', debounce(async e => {
        const q = e.target.value.trim();
        if (currentTableName) await openTable(currentTableName, 1, q);
        if (!q) { suggestions.classList.remove('open'); suggestions.innerHTML=''; return; }
        await updateSuggestions(q);
    }, 260));

    prevBtn.addEventListener('click', () => { if (currentTableName && currentPage > 1) openTable(currentTableName, currentPage-1, currentQuery); });
    nextBtn.addEventListener('click', () => { if (currentTableName && currentPage < totalPages) openTable(currentTableName, currentPage+1, currentQuery); });
    backBtn.addEventListener('click', () => {
        dataView.classList.add('d-none'); tablesView.classList.remove('d-none');
        currentTableName=''; currentQuery=''; suggestions.classList.remove('open');
    });

    renameTableBtn.addEventListener('click', async () => {
        if (!currentTableName) return;
        const proposed = window.prompt('Nouveau nom pour la table "' + currentTableName + '" :', currentTableName);
        if (proposed === null) return;
        const newName = proposed.trim();
        if (!newName || newName === currentTableName) return;
        if (!/^[a-zA-Z0-9_]+$/.test(newName)) {
            alert('Nom invalide. Utilisez uniquement lettres, chiffres et underscore.');
            return;
        }

        try {
            const result = await postJson({ajax:'rename_table', old_name: currentTableName, new_name: newName});
            if (!result.success) {
                alert(result.message || 'Renommage impossible.');
                return;
            }
            await loadTables();
            await openTable(result.new_name || newName, 1, '');
        } catch (e) {
            alert('Erreur reseau pendant le renommage.');
        }
    });
    document.addEventListener('click', e => {
        if (!suggestions.contains(e.target) && e.target !== searchInput) suggestions.classList.remove('open');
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

    loadTables();
</script>
<?php render_page_footer(); ?>
