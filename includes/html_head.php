<?php
/**
 * Affiche le <head> HTML, l'ouverture de <body>, le pageLoader et <div class="wrapper">.
 *
 * Optimisations de performance incluses :
 *  - preconnect + dns-prefetch pour tous les CDN
 *  - preload de l'image du loader (affichage immédiat)
 *  - CSS non bloquant via technique preload/onload (le pageLoader évite le FOUC)
 *
 * @param string $title      Contenu du <title> (sera htmlspecialchars-échappé)
 * @param string $extra_css  CSS additionnel injecté dans le bloc <style> partagé
 * @param array  $opts       Options :
 *                             'xlsx' => true  — charge xlsx.full.min.js avec defer (index.php)
 */
function render_html_head(string $title, string $extra_css = '', array $opts = []): void {
    $has_xlsx = !empty($opts['xlsx']);
?><!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta http-equiv="x-dns-prefetch-control" content="on">
    <title><?= htmlspecialchars($title, ENT_QUOTES, 'UTF-8') ?></title>
    <!-- Prefetch / Preconnect CDN -->
    <link rel="preconnect" href="https://cdn.jsdelivr.net">
    <link rel="preconnect" href="https://cdnjs.cloudflare.com">
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link rel="dns-prefetch" href="https://cdn.jsdelivr.net">
    <link rel="dns-prefetch" href="https://cdnjs.cloudflare.com">
    <link rel="dns-prefetch" href="https://fonts.googleapis.com">
    <link rel="dns-prefetch" href="https://fonts.gstatic.com">
    <!-- Précharge des scripts critiques pour réduire le délai d'initialisation UI -->
    <link rel="preload" as="script" href="https://cdn.jsdelivr.net/npm/jquery@3.7.1/dist/jquery.min.js">
    <link rel="preload" as="script" href="https://cdn.jsdelivr.net/npm/bootstrap@4.6.2/dist/js/bootstrap.bundle.min.js">
    <link rel="preload" as="script" href="https://cdn.jsdelivr.net/npm/admin-lte@3.2.0/dist/js/adminlte.min.js">
    <!-- Icônes -->
    <link rel="icon" type="image/x-icon" href="img/Icone_app.ico">
    <link rel="apple-touch-icon" href="img/logo-fardc.png">
    <!-- Précharge le logo du loader pour un affichage immédiat -->
    <link rel="preload" as="image" href="img/logo-fardc.png">
    <!-- CSS non bloquant — le overlay pageLoader masque le contenu jusqu'au DOMContentLoaded (pas de FOUC) -->
    <link rel="preload" as="style" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.1/css/all.min.css" onload="this.onload=null;this.rel='stylesheet'" crossorigin="anonymous" referrerpolicy="no-referrer">
    <noscript><link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.1/css/all.min.css" crossorigin="anonymous" referrerpolicy="no-referrer"></noscript>
    <link rel="preload" as="style" href="https://cdn.jsdelivr.net/npm/admin-lte@3.2.0/dist/css/adminlte.min.css" onload="this.onload=null;this.rel='stylesheet'">
    <noscript><link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/admin-lte@3.2.0/dist/css/adminlte.min.css"></noscript>
    <link rel="preload" as="style" href="https://fonts.googleapis.com/css?family=Source+Sans+Pro:300,400,400i,700&display=swap" onload="this.onload=null;this.rel='stylesheet'">
    <noscript><link rel="stylesheet" href="https://fonts.googleapis.com/css?family=Source+Sans+Pro:300,400,400i,700&display=swap"></noscript>
<?php if ($has_xlsx): ?>
    <link rel="preload" as="script" href="https://cdnjs.cloudflare.com/ajax/libs/xlsx/0.18.5/xlsx.full.min.js">
    <script defer src="https://cdnjs.cloudflare.com/ajax/libs/xlsx/0.18.5/xlsx.full.min.js"></script>
<?php endif; ?>
    <style>
        /* ── pageLoader ───────────────────────────────────────────────── */
        body.page-loading .wrapper { opacity:0; }
        body.page-ready  .wrapper  { opacity:1; transition:opacity .18s ease-out; }
        #pageLoader { position:fixed; inset:0; z-index:1060; display:flex; align-items:center; justify-content:center; background:rgba(255,255,255,.96); transition:opacity .2s ease-out, visibility .2s ease-out; }
        #pageLoader.is-hidden { opacity:0; visibility:hidden; pointer-events:none; }
        .page-loader-brand { width:115px; height:115px; object-fit:contain; animation:pulseLogo .7s ease-in-out infinite alternate; }
        @keyframes pulseLogo { from { transform:scale(.96); } to { transform:scale(1); } }
        /* ── Thème FARDC ─────────────────────────────────────────────── */
        :root { --ops-khaki:#6c7a3a; --ops-olive:#2f3c1f; --ops-gold:#caa85a; --ops-sand:#e6dfc8; }
        .main-header.navbar { background:linear-gradient(90deg, rgba(255,255,255,.95), rgba(230,223,200,.95)); }
        .content-wrapper {
            background:
                linear-gradient(140deg, rgba(230,223,200,.93), rgba(225,230,210,.92)),
                url('img/filigrane_logo_ig_fardc.png') center/380px no-repeat fixed;
        }
        .content-header h1 { color:var(--ops-olive); font-weight:700; letter-spacing:.02em; }
        .card { border-radius:.5rem; border-top:3px solid rgba(108,122,58,.5); box-shadow:0 6px 18px rgba(0,0,0,.08); }
        .nav-sidebar .nav-link.active { background-color:rgba(202,168,90,.28) !important; color:#fff !important; }
<?php if ($extra_css !== '') echo $extra_css; ?>
    </style>
</head>
<body class="hold-transition sidebar-mini layout-fixed page-loading">
<div id="pageLoader" aria-hidden="true"><img src="img/logo-fardc.png" alt="Chargement" class="page-loader-brand"></div>
<div class="wrapper">
<?php
}
