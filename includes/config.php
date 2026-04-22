<?php
/**
 * Configuration de la base de données — partagée entre tous les modules.
 * Safe à inclure plusieurs fois grâce aux guards if(!defined).
 */
if (!defined('DB_HOST')) define('DB_HOST', 'p:localhost');
if (!defined('DB_USER')) define('DB_USER', 'root');
if (!defined('DB_PASS')) define('DB_PASS', 'ZrEu@js*YY)wEh*m');
if (!defined('DB_NAME')) define('DB_NAME', 'croisement_audit');
