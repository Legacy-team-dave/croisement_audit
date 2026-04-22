<?php
/**
 * Fonctions PHP utilitaires partagées entre tous les modules.
 * Safe à inclure plusieurs fois grâce aux guards if(!function_exists).
 */

if (!function_exists('quote_ident')) {
    function quote_ident($name) {
        return '`' . str_replace('`', '``', (string)$name) . '`';
    }
}

if (!function_exists('sanitize_ident')) {
    function sanitize_ident($name) {
        $v = preg_replace('/[^a-zA-Z0-9_]/', '', (string)$name);
        return $v === '' ? '' : $v;
    }
}
