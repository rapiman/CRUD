<?php
/**
 * Auditoría del tenant. Solo se consulta; quien tiene el permiso "auditoria" de un módulo ve la de ese módulo, y ADMIN ve todo.
 *   GET ?modulo=citas&registro_id=5&accion=modificar&usuario=ana&desde=2026-12-01&hasta=2026-12-24&operacion_id=9&antes_de=120
 * Todos los parámetros son opcionales. "hasta" incluye ese día; "antes_de" es el último id recibido, para seguir con los anteriores.
 */
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
require_once '../config/TenantConnectionManager.php';
require_once '../config/SQLQueries.php';
require_once '../config/Sesion.php';
require_once '../config/Permisos.php';
require_once '../config/Diseno.php';
require_once '../config/Auditoria.php';

const POR_PAGINA = 50;

$responder = function ($codigo, array $cuerpo) {
    http_response_code($codigo);
    echo json_encode($cuerpo, JSON_UNESCAPED_UNICODE);
    exit;
};
$fallar = function ($codigo, $mensaje) use ($responder) { $responder($codigo, ['success' => false, 'message' => $mensaje]); };

if ($_SERVER['REQUEST_METHOD'] !== 'GET') $fallar(405, 'Método no permitido');
$tenant = $_SERVER['HTTP_X_TENANT_CODE'] ?? '';
if ($tenant === '') $fallar(400, 'Falta el código del tenant');

try {
    $tm = new TenantConnectionManager();
    $tm->initializeTenant($tenant);
    $config = $tm->getConfigConnection();
    $datos = $tm->getDataConnection();
    $tenantId = $tm->getTenantId();
    $usuario = Sesion::requerir($config, $tenantId)['usuario_id'];
    if (Auditoria::definicion($config, $tenantId) === null) $fallar(404, 'Este tenant no usa auditoría');

    $sistema = Diseno::configuracion($config, $tenantId);
    $filtro = [];
    foreach (['modulo', 'accion', 'usuario'] as $clave) {
        if (is_string($_GET[$clave] ?? null) && $_GET[$clave] !== '') $filtro[$clave] = $_GET[$clave];
    }
    foreach (['registro_id', 'operacion_id', 'antes_de'] as $clave) {
        if (!isset($_GET[$clave])) continue;
        if ($clave === 'registro_id' && isset($sistema['modulos'][$filtro['modulo'] ?? '']['llave'])) {
            $filtro['registro_llave'] = (string)$_GET[$clave];
            continue;
        }
        $filtro[$clave] = filter_var($_GET[$clave], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if (!$filtro[$clave]) $fallar(400, "El valor de $clave no es válido");
    }

    $permitidos = Auditoria::modulosPermitidos($config, $tenantId, $usuario);
    if ($permitidos !== null && (!$permitidos || (isset($filtro['modulo']) && !in_array($filtro['modulo'], $permitidos, true)))) {
        $fallar(403, 'No tiene permiso para ver esta auditoría');
    }

    $stmt = $config->prepare(SQLQueries::auditoria()['zona']);
    $stmt->execute(['tenant_id' => $tenantId]);
    $zona = new DateTimeZone($stmt->fetchColumn() ?: 'America/Santiago');
    foreach (['desde', 'hasta'] as $clave) {
        if (!isset($_GET[$clave]) || $_GET[$clave] === '') continue;
        $dia = DateTimeImmutable::createFromFormat('!Y-m-d', (string)$_GET[$clave], $zona);
        if (!$dia) $fallar(400, 'La fecha no es válida');
        $filtro[$clave] = ($clave === 'hasta' ? $dia->modify('+1 day') : $dia)->format('c');
    }

    $stmt = $datos->prepare(SQLQueries::auditoria()['listar']);
    $stmt->execute([$permitidos === null ? null : '{' . implode(',', $permitidos) . '}', json_encode((object)$filtro, JSON_UNESCAPED_UNICODE), POR_PAGINA + 1]);
    $filas = array_map(function ($f) { return json_decode($f, true); }, $stmt->fetchAll(PDO::FETCH_COLUMN));
    $hayMas = count($filas) > POR_PAGINA;
    $filas = array_slice($filas, 0, POR_PAGINA);
    foreach ($filas as &$f) {
        $deModulo = $sistema['modulos'][$f['modulo']] ?? null;
        $ocultas = Diseno::clavesOcultas($deModulo ?? []);
        if (isset($ocultas['nombre'])) $f['registro'] = null; // el título de cada fila es su nombre
        foreach (['antes', 'despues'] as $lado) $f[$lado] = $deModulo ? Diseno::visible((array)$f[$lado], $deModulo) : (array)$f[$lado];
        $f['fecha'] = (new DateTimeImmutable($f['fecha']))->setTimezone($zona)->format('d-m-Y H:i:s');
    }
    unset($f);
    $nombres = Auditoria::nombres($datos, $filas, $sistema['modulos'] ?? []);
    $responder(200, ['success' => true, 'data' => ['filas' => $filas, 'nombres' => (object)array_map(function ($n) { return (object)$n; }, $nombres), 'hayMas' => $hayMas]]);
} catch (Throwable $e) {
    error_log('api/auditoria.php: ' . $e->getMessage());
    $fallar(500, 'No se pudo consultar la auditoría');
}
