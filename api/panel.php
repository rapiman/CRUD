<?php
/** Panel de inicio: GET api/panel.php[?periodo=ultimos_7|ultimos_30|ultimos_365] */
ini_set('display_errors', '0');
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

require_once '../config/TenantConnectionManager.php';
require_once '../config/SQLQueries.php';
require_once '../config/Sesion.php';
require_once '../config/Panel.php';

$responder = function ($codigo, array $cuerpo) {
    http_response_code($codigo);
    echo json_encode($cuerpo, JSON_UNESCAPED_UNICODE);
    exit;
};

$tenant = $_SERVER['HTTP_X_TENANT_CODE'] ?? '';
if ($_SERVER['REQUEST_METHOD'] !== 'GET') $responder(405, ['success' => false, 'message' => 'Método no permitido']);
if ($tenant === '') $responder(400, ['success' => false, 'message' => 'Falta el código del tenant']);

try {
    $tm = new TenantConnectionManager();
    $tm->initializeTenant($tenant);
    $sesion = Sesion::requerir($tm->getConfigConnection(), $tm->getTenantId());
    $panel = new Panel($tm->getConfigConnection(), $tm->getDataConnection(), $tm->getTenantId(), $sesion['usuario_id']);
    $datos = $panel->calcular($_GET['periodo'] ?? null);
} catch (Throwable $e) {
    error_log('api/panel.php: ' . $e->getMessage());
    $responder(500, ['success' => false, 'message' => 'No se pudo cargar el panel']);
}
$responder(200, ['success' => true, 'data' => $datos]);
