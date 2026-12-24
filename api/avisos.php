<?php
/** Campana: GET api/avisos.php devuelve los avisos abiertos del usuario; POST {"hasta": id} los marca como vistos. */
ini_set('display_errors', '0');
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

require_once '../config/TenantConnectionManager.php';
require_once '../config/Sesion.php';
require_once '../config/Avisos.php';

$responder = function ($codigo, array $cuerpo) {
    http_response_code($codigo);
    echo json_encode($cuerpo, JSON_UNESCAPED_UNICODE);
    exit;
};

$tenant = $_SERVER['HTTP_X_TENANT_CODE'] ?? '';
$metodo = $_SERVER['REQUEST_METHOD'];
if (!in_array($metodo, ['GET', 'POST'], true)) $responder(405, ['success' => false, 'message' => 'Método no permitido']);
if ($tenant === '') $responder(400, ['success' => false, 'message' => 'Falta el código del tenant']);

try {
    $tm = new TenantConnectionManager();
    $tm->initializeTenant($tenant);
    $sesion = Sesion::requerir($tm->getConfigConnection(), $tm->getTenantId());
    $avisos = new Avisos($tm->getConfigConnection(), $tm->getDataConnection(), $tm->getTenantId());
    if ($metodo === 'POST') {
        $hasta = json_decode(file_get_contents('php://input'), true)['hasta'] ?? null;
        if (!is_int($hasta) || $hasta < 0 || $hasta > 2147483647) $responder(400, ['success' => false, 'message' => 'Falta "hasta"']);
        $avisos->visto($sesion['usuario_id'], $hasta);
        $datos = [];
    } else {
        $datos = $avisos->campana($sesion['usuario_id']);
    }
} catch (Throwable $e) {
    error_log('api/avisos.php: ' . $e->getMessage());
    $responder(500, ['success' => false, 'message' => 'No se pudieron cargar los avisos']);
}
$responder(200, ['success' => true, 'data' => $datos]);
