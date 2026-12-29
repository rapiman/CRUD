<?php
/**
 * API REST para IA (config/ApiIA.php). La IA entra con un token que crea ADMIN en Acceso de IA y puede lo mismo que su rol.
 *   Authorization: Bearer crud_...      GET api/v1.php entrega la guía: quién es, qué puede hacer y todas las rutas
 * Aquí se revisa el token y se elige a qué entrada del sistema corresponde la ruta; esa entrada revisa los permisos y responde como siempre.
 * El token dice cuál es el tenant. Usuarios, roles y tokens no tienen ruta: así un token no puede ampliar lo que puede hacer.
 */
ini_set('display_errors', '0');
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
require_once __DIR__ . '/../config/TenantConnectionManager.php';
require_once __DIR__ . '/../config/ApiIA.php';

$responder = function ($codigo, array $cuerpo) {
    http_response_code($codigo);
    echo json_encode($cuerpo, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
};

try {
    // Apache puede no pasar este encabezado entre las variables del servidor
    $autorizacion = $_SERVER['HTTP_AUTHORIZATION'] ?? array_change_key_case(function_exists('getallheaders') ? getallheaders() : [])['authorization'] ?? '';
    $quien = ApiIA::entrar(ConfigDb::conectar(), $autorizacion);
    if (!$quien) {
        header('WWW-Authenticate: Bearer');
        $responder(401, ['success' => false, 'message' => 'Token inválido, vencido o anulado. Va en el encabezado Authorization: Bearer crud_...']);
    }
    $_SERVER['HTTP_X_TENANT_CODE'] = $quien['tenant'];
    unset($_SERVER['HTTP_X_SESSION_TOKEN']);
    $tm = new TenantConnectionManager();
    $tm->initializeTenant($quien['tenant']);
    $destino = (new ApiIA($tm, $quien))->resolver($_SERVER['REQUEST_METHOD'], $_SERVER['PATH_INFO'] ?? '', $_GET);
} catch (ErrorApiIA $e) {
    $responder($e->getCode(), ['success' => false, 'message' => $e->getMessage()]);
} catch (Throwable $e) {
    error_log('api/v1.php: ' . $e->getMessage());
    $responder(500, ['success' => false, 'message' => 'No se pudo completar la operación']);
}
if (isset($destino['datos'])) $responder(200, ['success' => true, 'data' => $destino['datos']]);

// Las entradas del sistema leen el tenant, el método y los parámetros de estas variables, y la identidad de Sesion
$_SERVER['REQUEST_METHOD'] = $destino['metodo'];
$_GET = $destino['consulta'];
$_REQUEST = [];
unset($tm, $quien);
require __DIR__ . '/' . $destino['entrada'];
