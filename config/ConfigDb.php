<?php
/**
 * Conexión a configuraciones_db (2026-12-22).
 * Las credenciales salen de config/db.local.php, que NO va al repo
 * (ver db.local.php.example).
 */
if (file_exists(__DIR__ . '/db.local.php')) {
    require_once __DIR__ . '/db.local.php';
}

final class ConfigDb {
    public static function conectar() {
        if (!defined('DB_PASS')) {
            throw new Exception('Falta config/db.local.php');
        }
        $db = new PDO(
            sprintf('pgsql:host=%s;port=%s;dbname=%s', DB_HOST, DB_PORT, DB_NAME),
            DB_USER,
            DB_PASS
        );
        $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        return $db;
    }
}
