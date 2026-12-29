<?php
/**
 * Administración de los tenants y de sus usuarios ADMIN, para superadmin.html. Usa su propia sesión (X-Superadmin-Token), no la de un tenant.
 *   GET                     los tenants con sus ADMIN, y las plantillas para crear otro
 *   POST {accion, ...}      ingresar, salir, cambiar_clave, crear_tenant, guardar_tenant, guardar_admin
 */
ini_set('display_errors', '0');
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
require_once '../config/AltaTenant.php';

$responder = function ($codigo, array $cuerpo) {
    http_response_code($codigo);
    echo json_encode($cuerpo, JSON_UNESCAPED_UNICODE);
    exit;
};
$fallar = function ($codigo, $mensaje) use ($responder) { $responder($codigo, ['success' => false, 'message' => $mensaje]); };

$metodo = $_SERVER['REQUEST_METHOD'];
if (!in_array($metodo, ['GET', 'POST'], true)) $fallar(405, 'Método no permitido');
$d = $metodo === 'POST' ? json_decode(file_get_contents('php://input'), true) : ['accion' => 'ver'];
if (!is_array($d) || !is_string($d['accion'] ?? null)) $fallar(400, 'Datos no válidos');

try {
    $db = ConfigDb::conectar();
    $super = new Superadmin($db);
    if ($d['accion'] === 'ingresar') {
        if (!is_string($d['username'] ?? null) || !is_string($d['password'] ?? null)) $fallar(400, 'Faltan el usuario o la contraseña');
        $r = $super->ingresar(trim($d['username']), $d['password']);
        if ($r === null) $fallar(401, 'Usuario o contraseña incorrectos');
        if (is_int($r)) {
            header("Retry-After: $r");
            $fallar(429, 'Demasiados intentos. Hay que esperar ' . (int)ceil($r / 60) . ' min');
        }
        $responder(200, ['success' => true, 'data' => ['token' => $r]]);
    }
    if (!$super->reconocer()) $fallar(401, 'La sesión venció');

    switch ($d['accion']) {
        case 'ver':
            $responder(200, ['success' => true, 'data' => ['yo' => $super->nombre(), 'tenants' => $super->tenants(), 'plantillas' => (object)AltaTenant::plantillas()]]);
        case 'salir':
            $super->salir();
            break;
        case 'cambiar_clave':
            $super->cambiarClave($d['actual'] ?? null, $d['nueva'] ?? null);
            break;
        case 'crear_tenant':
            $codigo = AltaTenant::desdeFormulario($db, $d);
            $super->anotar('crear_tenant', $codigo, ['plantilla' => $d['plantilla'] ?? '', 'admin' => $d['admin']['username']]);
            $responder(201, ['success' => true, 'data' => ['codigo' => $codigo]]);
        case 'guardar_tenant':
            $super->guardarTenant($d);
            break;
        case 'guardar_admin':
            $responder(200, ['success' => true, 'data' => ['id' => $super->guardarAdmin($d)]]);
        default:
            $fallar(400, 'Esa acción no existe');
    }
    $responder(200, ['success' => true]);
} catch (InvalidArgumentException $e) {
    $fallar(400, $e->getMessage());
} catch (Throwable $e) {
    error_log('api/superadmin.php: ' . $e->getMessage());
    $fallar(500, 'No se pudo completar. El detalle quedó en el registro del servidor');
}
