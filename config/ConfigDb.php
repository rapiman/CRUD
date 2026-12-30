<?php
/**
 * Conexión a PostgreSQL (2026-12-22).
 * Las credenciales salen de config/db.local.php, que NO va al repo
 * (ver db.local.php.example).
 */
if (file_exists(__DIR__ . '/db.local.php')) {
    require_once __DIR__ . '/db.local.php';
}

final class ConfigDb {
    /** Menos que los 30 segundos que espera la pantalla: lo que no alcanza a hacerse no se guarda después, cuando ya se avisó que falló. */
    const LIMITES = ' -c statement_timeout=25s -c lock_timeout=8s -c idle_in_transaction_session_timeout=60s';

    /** A configuraciones_db */
    public static function conectar() {
        if (!defined('DB_PASS')) {
            throw new Exception('Falta config/db.local.php');
        }
        return self::abrir(DB_NAME);
    }

    /** A cualquier base, con hora de Chile. Los límites de espera son para las páginas: no van en la consola ni en el superadmin, que copia bases enteras. */
    public static function abrir($base, $usuario = DB_USER, $clave = DB_PASS, $host = DB_HOST, $puerto = DB_PORT) {
        $opciones = '-c timezone=America/Santiago' . (PHP_SAPI === 'cli' || defined('SIN_LIMITE_DE_ESPERA') ? '' : self::LIMITES);
        $cifrado = in_array($host, ['127.0.0.1', '::1', 'localhost'], true) ? ';sslmode=disable' : ''; // dentro del mismo servidor no pasa por la red, y así demora la mitad
        return new PDO("pgsql:host=$host;port=$puerto;dbname=$base;options='$opciones'$cifrado", $usuario, $clave,
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_TIMEOUT => 5]);
    }
}
