<?php
/**
 * Affiche les balises <script> CDN partagées (jQuery + Bootstrap + AdminLTE).
 * Appeler AVANT les scripts inline spécifiques à la page.
 */
function render_scripts_cdn(): void {
?>
<!-- jQuery + Bootstrap 4 + AdminLTE -->
<script src="https://cdn.jsdelivr.net/npm/jquery@3.7.1/dist/jquery.min.js"></script>
<script src="https://cdn.jsdelivr.net/npm/bootstrap@4.6.2/dist/js/bootstrap.bundle.min.js"></script>
<script src="https://cdn.jsdelivr.net/npm/admin-lte@3.2.0/dist/js/adminlte.min.js"></script>
<?php
}

/**
 * Ferme la page : pageLoader dismiss + </body></html>.
 * Appeler en toute dernière position dans la sortie HTML.
 */
function render_page_footer(): void {
?>
<script>
(function() {
    function finishPageLoadTransition() {
        document.body.classList.remove('page-loading');
        document.body.classList.add('page-ready');
        var loader = document.getElementById('pageLoader');
        if (loader) {
            setTimeout(function() { loader.classList.add('is-hidden'); }, 120);
        }
    }
    document.addEventListener('DOMContentLoaded', finishPageLoadTransition);
    window.addEventListener('pageshow', finishPageLoadTransition);
})();
</script>
</body>
</html>
<?php
}
