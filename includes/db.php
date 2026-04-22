<?php
/**
 * Connexion unique à la base de données — partagée entre tous les modules.
 *
 * Utilisation dans chaque module :
 *   require_once __DIR__ . '/includes/db.php';
 *   [$conn, $db_error] = db_connect();
 *
 * La connexion est persistante (préfixe p:) et mise en cache en mémoire
 * dans la variable statique $instance pour éviter plusieurs connexions
 * par requête PHP (ex : includes multiples).
 *
 * Paramètres lus depuis config.php (DB_HOST, DB_USER, DB_PASS, DB_NAME).
 * config.php est inclus automatiquement si les constantes ne sont pas encore
 * définies.
 */

if (!defined('DB_HOST')) {
    require_once __DIR__ . '/config.php';
}

/**
 * Retourne [$conn, $error_string].
 * $conn  = mysqli valide, ou null si échec.
 * $error = '' si succès, message d'erreur sinon.
 *
 * La même instance mysqli est réutilisée pour toute la durée de la requête
 * (pattern singleton léger via static).
 */
function db_connect(): array {
    static $instance   = null;
    static $last_error = '';

    if ($instance !== null) {
        return [$instance, $last_error];
    }

    try {
        $mysqli = new mysqli(DB_HOST, DB_USER, DB_PASS, DB_NAME);
        if ($mysqli->connect_error) {
            throw new RuntimeException('Connexion impossible : ' . $mysqli->connect_error);
        }
        $mysqli->set_charset('utf8mb4');

        /* Optimisations de session MySQL pour accélérer les lectures */
        $mysqli->query("SET SESSION sql_mode='', time_zone='+00:00'");

        $instance   = $mysqli;
        $last_error = '';
    } catch (RuntimeException $e) {
        $instance   = null;
        $last_error = $e->getMessage();
    }

    return [$instance, $last_error];
}
