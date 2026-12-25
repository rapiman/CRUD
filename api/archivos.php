<?php
/**
 * Archivos adjuntos a un registro (config/Archivos.php). Siempre con ?modulo=mascotas&registro_id=5
 *   GET            lista; con &id=9 entrega el contenido de ese archivo   permiso "ver" del módulo
 *   POST archivo   agrega uno                                             permiso "editar"
 *   DELETE &id=9   elimina uno                                            permiso "eliminar", o "editar" si lo subió la misma persona
 * En un estado bloqueado (config/Estados.php) se pueden agregar, pero no eliminar.
 */
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
require_once '../config/TenantConnectionManager.php';
require_once '../config/SQLQueries.php';
require_once '../config/Sesion.php';
require_once '../config/Permisos.php';
require_once '../config/Auditoria.php';
require_once '../config/Archivos.php';
require_once '../config/Estados.php';

$responder = function ($codigo, array $cuerpo) {
    http_response_code($codigo);
    echo json_encode($cuerpo, JSON_UNESCAPED_UNICODE);
    exit;
};
$fallar = function ($codigo, $mensaje) use ($responder) { $responder($codigo, ['success' => false, 'message' => $mensaje]); };

$metodo = $_SERVER['REQUEST_METHOD'];
if (!in_array($metodo, ['GET', 'POST', 'DELETE'], true)) $fallar(405, 'Método no permitido');
$tenant = $_SERVER['HTTP_X_TENANT_CODE'] ?? '';
if ($tenant === '') $fallar(400, 'Falta el código del tenant');

try {
    $tm = new TenantConnectionManager();
    $tm->initializeTenant($tenant);
    $config = $tm->getConfigConnection();
    $datos = $tm->getDataConnection();
    $tenantId = $tm->getTenantId();

    $modulo = is_string($_GET['modulo'] ?? null) ? $_GET['modulo'] : '';
    $sesion = Permisos::exigir($config, $tenantId, $modulo, $metodo === 'POST' ? 'editar' : 'ver');
    if (!Archivos::disponible($config, $tenantId, $modulo)) $fallar(404, 'Este módulo no usa archivos');

    $entero = function ($clave) { return filter_var($_GET[$clave] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]); };
    $registroId = $entero('registro_id');
    if (!$registroId) $fallar(400, 'Falta el registro');
    $archivos = new Archivos($datos, $tenantId);
    $registro = $archivos->registro($modulo, $registroId);
    if ($registro === null) $fallar(404, 'El registro ya no existe');

    $permisos = new Permisos();
    $puede = function ($accion) use ($permisos, $sesion, $modulo, $tenantId) {
        return $permisos->verificarPermiso($sesion['usuario_id'], $modulo, $accion, $tenantId);
    };
    $estados = Estados::definiciones($config, $tenantId)[$modulo] ?? null;
    $bloqueado = $estados && in_array(Estados::actual($datos, $modulo, $estados, $registroId), $estados['bloqueados'], true);
    $puedeEliminar = function (array $a, $elimina, $edita) use ($sesion, $bloqueado) {
        if ($bloqueado) return false;
        return $elimina || ($edita && (int)$a['usuario_id'] === $sesion['usuario_id']);
    };
    $anotar = function ($lado, $nombre) use ($config, $datos, $tenantId, $sesion, $modulo, $registroId, $registro) {
        Auditoria::registrar($config, $datos, $tenantId, $sesion['usuario_id'], ['accion' => 'modificar', 'modulo' => $modulo,
            'registro_id' => $registroId, 'registro' => $registro === '' ? null : $registro, $lado => ['archivos' => $nombre]]);
    };

    $archivo = null;
    if ($metodo === 'DELETE' || isset($_GET['id'])) {
        $archivo = $entero('id') ? $archivos->obtener($modulo, $registroId, $entero('id')) : null;
        if (!$archivo) $fallar(404, 'El archivo ya no existe');
    }

    if ($metodo === 'POST') {
        if (!isset($_FILES['archivo']) || is_array($_FILES['archivo']['name'])) $fallar(400, 'No llegó ningún archivo');
        try {
            $nombre = $archivos->agregar($modulo, $registroId, $_FILES['archivo'], $sesion);
        } catch (InvalidArgumentException $e) {
            $fallar(400, $e->getMessage());
        }
        $anotar('despues', $nombre);
        $archivos->limpiar();
        $responder(200, ['success' => true]);
    }

    if ($metodo === 'DELETE') {
        if ($bloqueado) $fallar(409, 'En el estado actual del registro no se pueden eliminar sus archivos');
        if (!$puedeEliminar($archivo, $puede('eliminar'), $puede('editar'))) $fallar(403, 'No tiene permiso para eliminar este archivo');
        $archivos->eliminar($archivo['id']);
        $anotar('antes', $archivo['nombre']);
        $archivos->limpiar();
        $responder(200, ['success' => true]);
    }

    if ($archivo) {
        $ruta = $archivos->ruta($archivo);
        if (!is_readable($ruta)) {
            error_log("api/archivos.php: falta $ruta");
            $fallar(404, 'El contenido del archivo no está en el servidor');
        }
        header('Content-Type: ' . $archivo['tipo']);
        header('X-Content-Type-Options: nosniff');
        header("Content-Disposition: attachment; filename*=UTF-8''" . rawurlencode($archivo['nombre']));
        header('Content-Length: ' . filesize($ruta));
        readfile($ruta);
        exit;
    }

    list($elimina, $edita) = [$puede('eliminar'), $puede('editar')];
    $responder(200, ['success' => true, 'data' => array_map(function ($a) use ($puedeEliminar, $elimina, $edita) {
        return ['id' => $a['id'], 'nombre' => $a['nombre'], 'tipo' => $a['tipo'], 'tamano' => (int)$a['tamano'],
            'usuario' => $a['usuario'], 'creado' => $a['creado'], 'puedeEliminar' => $puedeEliminar($a, $elimina, $edita)];
    }, $archivos->listar($modulo, $registroId))]);
} catch (Throwable $e) {
    error_log('api/archivos.php: ' . $e->getMessage());
    $fallar(500, 'No se pudo completar la operación con los archivos');
}
