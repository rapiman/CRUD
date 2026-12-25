<?php
/**
 * Estado de un registro (config/Estados.php). Siempre con ?modulo=compras&registro_id=5
 *   GET                                      estado, cambios que puede hacer la persona e historial   permiso "ver" del módulo
 *   POST {cambio, comentario, ultimo}        hace un cambio                                           permiso con el código del cambio
 * "ultimo" es el id del último movimiento que vio la persona: si después hubo otro, se rechaza.
 */
ini_set('display_errors', '0');
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
require_once '../config/TenantConnectionManager.php';
require_once '../config/Permisos.php';
require_once '../config/Auditoria.php';
require_once '../config/Estados.php';

$responder = function ($codigo, array $cuerpo) {
    http_response_code($codigo);
    echo json_encode($cuerpo, JSON_UNESCAPED_UNICODE);
    exit;
};
$fallar = function ($codigo, $mensaje) use ($responder) { $responder($codigo, ['success' => false, 'message' => $mensaje]); };

$metodo = $_SERVER['REQUEST_METHOD'];
if (!in_array($metodo, ['GET', 'POST'], true)) $fallar(405, 'Método no permitido');
$tenant = $_SERVER['HTTP_X_TENANT_CODE'] ?? '';
if ($tenant === '') $fallar(400, 'Falta el código del tenant');

try {
    $tm = new TenantConnectionManager();
    $tm->initializeTenant($tenant);
    $config = $tm->getConfigConnection();
    $datos = $tm->getDataConnection();
    $tenantId = $tm->getTenantId();

    $modulo = is_string($_GET['modulo'] ?? null) ? $_GET['modulo'] : '';
    $sesion = Permisos::exigir($config, $tenantId, $modulo, 'ver');
    $def = Estados::definiciones($config, $tenantId)[$modulo] ?? null;
    if (!$def) $fallar(404, 'Este módulo no usa estados');
    $id = filter_var($_GET['registro_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 2147483647]]);
    if (!$id) $fallar(400, 'Falta el registro');

    if ($metodo === 'POST') {
        $entrada = json_decode(file_get_contents('php://input'), true);
        $cambio = array_column($def['cambios'], null, 'codigo')[is_string($entrada['cambio'] ?? null) ? $entrada['cambio'] : ''] ?? null;
        $comentario = $entrada['comentario'] ?? '';
        $ultimo = $entrada['ultimo'] ?? null;
        if (!$cambio || !is_string($comentario) || mb_strlen($comentario, 'UTF-8') > 1000 || ($ultimo !== null && !is_int($ultimo))) $fallar(400, 'Datos no válidos');
        Permisos::exigir($config, $tenantId, $modulo, $cambio['codigo']);
        Auditoria::contexto($config, $datos, $tenantId, $sesion['usuario_id']);
        try {
            $responder(200, ['success' => true, 'data' => ['estado' => Estados::cambiar($datos, $modulo, $def, $id, $cambio, $comentario, $ultimo)]]);
        } catch (PDOException $e) {
            if ($e->getCode() === 'P0001' && preg_match('/ERROR:\s+(.+?)(?:\n|$)/', $e->getMessage(), $m)) $fallar(409, $m[1]);
            throw $e;
        }
    }

    $estado = Estados::actual($datos, $modulo, $def, $id);
    if ($estado === null) $fallar(404, 'El registro ya no existe');
    $historial = Estados::historial($datos, $modulo, $id);
    $creador = null;
    foreach ($historial as $h) if ($h['cambio'] === null) $creador = (int)$h['usuario_id'];
    $permisos = new Permisos();
    $cambios = [];
    foreach ($def['cambios'] as $c) {
        if (!in_array($estado, $c['de'], true) || !$permisos->verificarPermiso($sesion['usuario_id'], $modulo, $c['codigo'], $tenantId)) continue;
        $cambios[] = ['codigo' => $c['codigo'], 'nombre' => $c['nombre'], 'a' => $c['a'], 'comentario' => $c['comentario'],
            'impedido' => $c['otraPersona'] && $creador === $sesion['usuario_id'] ? 'Lo tiene que hacer una persona distinta de quien creó el registro' : null];
    }
    $nombres = array_column($def['cambios'], 'nombre', 'codigo');
    $responder(200, ['success' => true, 'data' => ['estado' => $estado, 'cambios' => $cambios, 'ultimo' => $historial ? (int)$historial[0]['id'] : null,
        'historial' => array_map(function ($h) use ($nombres) {
            return ['nombre' => $h['cambio'] === null ? 'Creación' : ($nombres[$h['cambio']] ?? $h['cambio']), 'de' => $h['de'], 'a' => $h['a'],
                'comentario' => $h['comentario'], 'usuario' => $h['usuario'], 'fecha' => $h['fecha']];
        }, $historial)]]);
} catch (Throwable $e) {
    error_log('api/estados.php: ' . $e->getMessage());
    $fallar(500, 'No se pudo completar la operación con el estado');
}
