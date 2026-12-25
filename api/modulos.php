<?php
/**
 * Módulos del tenant (config/Modulos.php). Solo para super administradores y en bases propias.
 *   GET                                                               módulos y grupos del menú
 *   GET    ?usos=servicios                                            lo que impide eliminarlo
 *   POST   {nombre, singular, genero, icono, grupo | grupoNuevo}      crea uno, sin campos
 *   PATCH  {codigo, visible}                                          lo muestra en el menú o lo oculta
 *   DELETE ?codigo=servicios                                          lo borra con su tabla, si está vacío y nada lo usa
 * Lo que cambia algo responde el menú, y al crear también el módulo.
 */
ini_set('display_errors', '0');
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
require_once '../config/TenantConnectionManager.php';
require_once '../config/Permisos.php';
require_once '../config/Auditoria.php';
require_once '../config/Deshacer.php';

$responder = function ($estado, array $cuerpo) {
    http_response_code($estado);
    echo json_encode($cuerpo, JSON_UNESCAPED_UNICODE);
    exit;
};
$fallar = function ($estado, $mensaje) use ($responder) { $responder($estado, ['success' => false, 'message' => $mensaje]); };

$tenant = $_SERVER['HTTP_X_TENANT_CODE'] ?? '';
$metodo = $_SERVER['REQUEST_METHOD'];
if (!in_array($metodo, ['GET', 'POST', 'PATCH', 'DELETE'], true)) $fallar(405, 'Método no permitido');
if ($tenant === '') $fallar(400, 'Falta el código del tenant');

try {
    $tm = new TenantConnectionManager();
    $tm->initializeTenant($tenant);
    $db = $tm->getConfigConnection();
    $tenantId = $tm->getTenantId();
    $usuario = Sesion::requerir($db, $tenantId)['usuario_id'];
    if (!(new Permisos())->esSuperAdmin($usuario, $tenantId)) $fallar(403, 'Solo un administrador puede crear y eliminar módulos');
    $sistema = Diseno::sinDiseno($db, $tenantId);
    if (!Campos::permitido($sistema)) $fallar(403, 'La base de datos de este tenant es de otro sistema: sus módulos no se cambian desde aquí');
    $datos = $tm->getDataConnection();

    $entrada = in_array($metodo, ['GET', 'DELETE'], true) ? $_GET : json_decode(file_get_contents('php://input'), true);
    if (!is_array($entrada)) $fallar(400, 'Datos no válidos');
    $modulos = new Modulos($db, $datos, $tenantId, $sistema);
    if ($metodo === 'GET' && !isset($entrada['usos'])) $responder(200, ['success' => true, 'data' => ['modulos' => $modulos->listar(), 'grupos' => $modulos->grupos()]]);

    if ($metodo !== 'GET') {
        $db->beginTransaction();
        $datos->beginTransaction();
        Diseno::bloquear($db, $tenantId);
        $sistema = Diseno::sinDiseno($db, $tenantId); // lo que haya cambiado mientras se esperaba
        $modulos = new Modulos($db, $datos, $tenantId, $sistema);
    }
    $actual = null;
    if ($metodo !== 'POST') {
        $codigo = $entrada[$metodo === 'GET' ? 'usos' : 'codigo'] ?? null;
        $actual = array_column($modulos->listar(), null, 'codigo')[is_string($codigo) ? $codigo : ''] ?? null;
        if (!$actual || !isset($sistema['modulos'][$codigo])) $fallar(404, 'Ese módulo ya no existe');
    }
    if ($metodo === 'GET') $responder(200, ['success' => true, 'data' => ['usos' => $modulos->usos($codigo)]]);

    $describir = function (array $m) {
        return ['Nombre' => $m['nombre'], 'Un registro' => ($m['genero'] === 'F' ? 'una ' : 'un ') . $m['singular'], 'Ícono' => $m['icono'], 'Grupo' => $m['grupo'], 'Menú' => $m['visible'] === false ? 'oculto' : 'visible'];
    };
    if ($metodo === 'POST') {
        $codigo = $modulos->crear($entrada);
        $datos->commit(); // si después fallara la configuración, sobra una tabla que no se ve; al revés, faltaría una que se pide
        $db->commit();
    } elseif ($metodo === 'PATCH') {
        if (isset($entrada['nombre'])) $modulos->cambiar($actual, $entrada);
        elseif (in_array($entrada['paso'] ?? null, [-1, 1], true) && $actual['visible'] !== null) $modulos->mover($actual, $entrada['paso']);
        elseif (is_bool($entrada['visible'] ?? null) && $actual['visible'] !== null) $modulos->mostrar($codigo, $entrada['visible']);
        else $fallar(400, 'Datos no válidos');
        $datos->commit(); // sin cambios, pero la auditoría se anota después
        $db->commit();
    } else {
        $modulos->eliminar($codigo);
        $db->commit(); // aquí al revés, por lo mismo
        $datos->commit();
    }
    $sistema = Diseno::sinDiseno($db, $tenantId);
    $nuevo = $sistema['modulos'][$codigo] ?? null;
    list($accion, $antes, $despues) = $metodo === 'POST' ? ['crear', [], ['Módulo' => $nuevo['plural']]]
        : ($metodo === 'DELETE' ? ['eliminar', ['Módulo' => $actual['nombre']], []] : ['modificar', $describir($actual), $describir(array_column((new Modulos($db, $datos, $tenantId, $sistema))->listar(), null, 'codigo')[$codigo])]);
    if ($metodo === 'PATCH') list($antes, $despues) = [array_diff_assoc($antes, $despues), array_diff_assoc($despues, $antes)];
    if ($antes !== $despues) {
        Auditoria::registrar($db, $datos, $tenantId, $usuario, ['accion' => $accion, 'modulo' => 'diseno', 'registro' => ($nuevo['plural'] ?? $actual['nombre']) . ', módulo',
            'antes' => $antes, 'despues' => $despues]);
    }
    $responder($metodo === 'POST' ? 201 : 200, ['success' => true, 'data' => ['codigo' => $codigo, 'menu' => $sistema['estructuraMenu']]
        + ($metodo === 'POST' ? ['modulo' => Diseno::paraNavegador($nuevo)] : ($nuevo ? ['presentacion' => array_intersect_key($nuevo, array_flip(['plural', 'singular', 'genero', 'icono']))] : []))]);
} catch (InvalidArgumentException $e) {
    $fallar(400, $e->getMessage());
} catch (Throwable $e) {
    error_log('api/modulos.php: ' . $e->getMessage());
    if ($e->getCode() === '55P03') $fallar(409, 'El módulo está ocupado en este momento. No se cambió nada; hay que intentarlo de nuevo');
    if ($e->getCode() === '2BP01') $fallar(409, 'Otro objeto de la base de datos usa este módulo. No se cambió nada; se puede ocultar');
    $fallar(500, 'No se pudo completar la operación con el módulo');
}
