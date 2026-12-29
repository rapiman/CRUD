<?php
/**
 * Sesión real en el servidor (2026-12-21).
 *
 * El login genera un token aleatorio de 32 bytes (64 hex). El navegador lo manda en
 * el header X-Session-Token; en la base (tabla sesiones de configuraciones_db) solo
 * se guarda su SHA-256. La identidad del usuario sale SIEMPRE de aquí, nunca de un
 * usuario_id que mande el navegador.
 */
require_once __DIR__ . '/SQLQueries.php';

class Sesion {
    /** @var array|null sesión ya validada en esta petición */
    private static $actual = null;
    private static $validada = false;
    private static $deToken = false;

    public static function nuevoToken() {
        return bin2hex(random_bytes(32));
    }

    public static function hash($token) {
        return hash('sha256', $token);
    }

    /** Token de la petición, o null si no viene o no tiene la forma esperada. */
    public static function tokenDeLaPeticion() {
        $token = $_SERVER['HTTP_X_SESSION_TOKEN'] ?? '';
        return preg_match('/^[a-f0-9]{64}$/', $token) ? $token : null;
    }

    public static function ip() {
        return substr($_SERVER['REMOTE_ADDR'] ?? '', 0, 64);
    }

    /** Crea una sesión y devuelve el token en claro (solo se entrega una vez). */
    public static function crear(PDO $configDb, $usuarioId, $tenantId, $recordar) {
        $token = self::nuevoToken();
        $q = SQLQueries::sesiones();
        $stmt = $configDb->prepare($q['crear']);
        $stmt->bindValue(':usuario_id', (int)$usuarioId, PDO::PARAM_INT);
        $stmt->bindValue(':tenant_id', (int)$tenantId, PDO::PARAM_INT);
        $stmt->bindValue(':token_hash', self::hash($token));
        $stmt->bindValue(':recordar', (bool)$recordar, PDO::PARAM_BOOL);
        $stmt->bindValue(':ip', self::ip());
        $stmt->bindValue(':user_agent', substr($_SERVER['HTTP_USER_AGENT'] ?? '', 0, 255));
        $stmt->execute();
        return $token;
    }

    /**
     * Identidad de una petición de la API para IA (api/v1.php), que ya revisó el token. Desde aquí el resto del sistema la trata como la
     * de una persona con ese rol. Las demás entradas no la usan: ahí un token de la API no vale.
     */
    public static function usarToken($usuarioId, $username) {
        self::$actual = ['usuario_id' => (int)$usuarioId, 'username' => $username, 'token_hash' => null];
        self::$validada = self::$deToken = true;
    }

    public static function esDeToken() {
        return self::$deToken;
    }

    /**
     * Valida el token de la petición para el tenant. Devuelve
     * ['usuario_id' => int, 'username' => string, 'token_hash' => string] o null.
     */
    public static function validar(PDO $configDb, $tenantId) {
        if (self::$validada) {
            return self::$actual;
        }
        self::$validada = true;
        $token = self::tokenDeLaPeticion();
        if (!$token) {
            return self::$actual = null;
        }
        $q = SQLQueries::sesiones();
        $stmt = $configDb->prepare($q['validar']);
        $stmt->execute(['token_hash' => self::hash($token), 'tenant_id' => (int)$tenantId]);
        $fila = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$fila) {
            return self::$actual = null;
        }
        return self::$actual = [
            'usuario_id' => (int)$fila['usuario_id'],
            'username' => $fila['username'],
            'token_hash' => self::hash($token),
        ];
    }

    /** Como validar(), pero si no hay sesión responde 401 y termina. */
    public static function requerir(PDO $configDb, $tenantId) {
        $sesion = self::validar($configDb, $tenantId);
        if (!$sesion) {
            self::responderNoAutenticado();
        }
        return $sesion;
    }

    public static function responderNoAutenticado() {
        http_response_code(401);
        echo json_encode([
            'success' => false,
            'error' => 'SESION_INVALIDA',
            'message' => 'Sesión inválida o vencida. Inicie sesión nuevamente.',
            'timestamp' => date('c')
        ], JSON_UNESCAPED_UNICODE);
        exit;
    }

    /** Cierra la sesión de la petición (logout). */
    public static function cerrar(PDO $configDb) {
        $token = self::tokenDeLaPeticion();
        if (!$token) {
            return false;
        }
        $q = SQLQueries::sesiones();
        $stmt = $configDb->prepare($q['cerrar']);
        $stmt->execute(['token_hash' => self::hash($token)]);
        return (bool)$stmt->fetchColumn();
    }

    /** Cierra las demás sesiones del usuario (tras cambiar la contraseña). */
    public static function cerrarOtras(PDO $configDb, $usuarioId, $tenantId, $exceptoHash = null) {
        $q = SQLQueries::sesiones();
        $stmt = $configDb->prepare($q['cerrar_usuario']);
        $stmt->bindValue(':usuario_id', (int)$usuarioId, PDO::PARAM_INT);
        $stmt->bindValue(':tenant_id', (int)$tenantId, PDO::PARAM_INT);
        $stmt->bindValue(':excepto_hash', $exceptoHash, $exceptoHash === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
        $stmt->execute();
        return (int)$stmt->fetchColumn();
    }
}
