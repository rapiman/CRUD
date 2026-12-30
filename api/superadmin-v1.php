<?php
/**
 * API REST del superadmin (config/ApiSuperadmin.php): administra los tenants y sus usuarios ADMIN con un token que se crea en superadmin.html, Acceso por API.
 *   Authorization: Bearer super_...      GET api/superadmin-v1.php entrega la guía con todas las rutas
 * Ese token no sirve en api/v1.php ni dentro de un tenant, y los de un tenant no sirven aquí.
 */
ini_set('display_errors', '0');
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
const SIN_LIMITE_DE_ESPERA = true; // crear un tenant copia bases enteras
require_once __DIR__ . '/../config/ApiSuperadmin.php';

$responder = function ($codigo, array $cuerpo) {
    http_response_code($codigo);
    echo json_encode($cuerpo, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
};

try {
    $db = ConfigDb::conectar();
    $super = new Superadmin($db);
    // Apache puede no pasar este encabezado entre las variables del servidor
    if (!$super->reconocerToken($_SERVER['HTTP_AUTHORIZATION'] ?? array_change_key_case(function_exists('getallheaders') ? getallheaders() : [])['authorization'] ?? '')) {
        header('WWW-Authenticate: Bearer');
        $responder(401, ['success' => false, 'message' => 'Token inválido, vencido o anulado. Va en el encabezado Authorization: Bearer super_...']);
    }
    list($codigo, $datos) = (new ApiSuperadmin($db, $super))->responder($_SERVER['REQUEST_METHOD'], $_SERVER['PATH_INFO'] ?? '', $_GET);
    $responder($codigo, ['success' => true, 'data' => $datos]);
} catch (InvalidArgumentException $e) {
    $responder(400, ['success' => false, 'message' => $e->getMessage()]);
} catch (ErrorApiSuperadmin $e) {
    $responder($e->getCode(), ['success' => false, 'message' => $e->getMessage()]);
} catch (Throwable $e) {
    error_log('api/superadmin-v1.php: ' . $e->getMessage());
    $responder(500, ['success' => false, 'message' => 'No se pudo completar. El detalle quedó en el registro del servidor']);
}
