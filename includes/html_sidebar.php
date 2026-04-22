<?php
/**
 * Affiche la sidebar AdminLTE partagée de l'application.
 *
 * @param string $active  Slug de la page active :
 *   'index' | 'visualisation' | 'statistiques' | 'inspect' | 'phase' | 'exportation' | 'fraude'
 */
function render_sidebar(string $active): void {
    $nav = [
        'index'             => ['index.php',              'fa-file-upload',    'Accueil / Import'],
        'visualisation'     => ['visualisation.php',       'fa-table',          'Visualisation'],
        'epm_visualisation' => ['epm_visualisation.php',   'fa-id-card-alt',    'Visualisation EPM'],
        'statistiques'      => ['statistiques_epm.php',    'fa-chart-bar',      'Statistiques EPM'],
        'inspect'         => ['inspect_mil.php',        'fa-user-check',     'Inspect Mil'],
        'phase'           => ['phase_mil.php',          'fa-route',          'Module Phase'],
        'exportation'     => ['exportation.php',        'fa-file-export',    'Exportation'],
        'fraude'          => ['fraude.php',              'fa-user-secret',    'Module Fraude'],
        'compare_bloques' => ['bloques_compare.php',    'fa-exchange-alt',   'Comparaison Bloqués'],
    ];
?>
    <!-- Sidebar -->
    <aside class="main-sidebar sidebar-dark-primary elevation-4">
        <a href="index.php" class="brand-link">
            <img src="img/logo-fardc.png" alt="Logo FARDC" class="brand-image img-circle elevation-3" style="width:33px;height:33px;object-fit:cover;background:#fff;padding:2px;margin-left:8px;">
            <span class="brand-text font-weight-bold ml-2">Croisement Audit</span>
        </a>
        <div class="sidebar">
            <nav class="mt-2">
                <ul class="nav nav-pills nav-sidebar flex-column" data-widget="treeview" role="menu" data-accordion="false">
<?php foreach ($nav as $slug => [$href, $icon, $label]): ?>
                    <li class="nav-item"><a href="<?= htmlspecialchars($href, ENT_QUOTES, 'UTF-8') ?>" class="nav-link<?= $slug === $active ? ' active' : '' ?>"><i class="nav-icon fas <?= htmlspecialchars($icon, ENT_QUOTES, 'UTF-8') ?>"></i><p><?= htmlspecialchars($label, ENT_QUOTES, 'UTF-8') ?></p></a></li>
<?php endforeach; ?>
                </ul>
            </nav>
        </div>
    </aside>
<?php
}
