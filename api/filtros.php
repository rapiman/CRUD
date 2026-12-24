<?php
/**
 * Filtros guardados de un listado.
 *   GET    ?modulo=productos                                   campos, filtros visibles y el inicial del usuario
 *   POST   {modulo, nombre, condiciones, vista, compartido, inicial}  crea; vista: {columnas: [...], orden: [columna, asc|desc]}
 *   PUT    {modulo, id, nombre, condiciones, vista, compartido, inicial}
 *   PATCH  {modulo, id, inicial}                               lo usa, o deja de usarlo, al entrar al módulo
 *   DELETE ?modulo=productos&id=3
 * Cada persona ve los suyos y los compartidos. Compartir, y cambiar los compartidos, requiere el permiso "compartir";
 * escribir una condición avanzada, el permiso "avanzado".
 */
ini_set('display_errors', '0');
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

require_once '../config/TenantConnectionManager.php';
require_once '../config/Permisos.php';
require_once '../config/Filtros.php';

$responder = function ($codigo, array $cuerpo) {
    http_response_code($codigo);
    echo json_encode($cuerpo, JSON_UNESCAPED_UNICODE);
    exit;
};
$fallar = function ($codigo, $mensaje) use ($responder) { $responder($codigo, ['success' => false, 'message' => $mensaje]); };

$tenant = $_SERVER['HTTP_X_TENANT_CODE'] ?? '';
$metodo = $_SERVER['REQUEST_METHOD'];
if (!in_array($metodo, ['GET', 'POST', 'PUT', 'PATCH', 'DELETE'], true)) $fallar(405, 'Método no permitido');
if ($tenant === '') $fallar(400, 'Falta el código del tenant');
$entrada = in_array($metodo, ['GET', 'DELETE'], true) ? $_GET : json_decode(file_get_contents('php://input'), true);
$modulo = is_array($entrada) ? ($entrada['modulo'] ?? null) : null;
if (!is_string($modulo) || in_array($modulo, ['usuarios', 'perfil_usuario'], true)) $fallar(400, 'Falta el módulo');

try {
    $tm = new TenantConnectionManager();
    $tm->initializeTenant($tenant);
    $db = $tm->getConfigConnection();
    $tenantId = $tm->getTenantId();
    $usuario = Permisos::exigir($db, $tenantId, $modulo, 'ver')['usuario_id'];
    $q = SQLQueries::filtros();
    $ejecutar = function ($consulta, array $valores) use ($db, $q) {
        $stmt = $db->prepare($q[$consulta]);
        foreach ($valores as $k => $v) {
            $stmt->bindValue($k, $v, is_bool($v) ? PDO::PARAM_BOOL : (is_int($v) ? PDO::PARAM_INT : PDO::PARAM_STR));
        }
        $stmt->execute();
        return $stmt;
    };

    $stmt = $db->prepare(SQLQueries::configuracion_sistema()['obtener_completa']);
    $stmt->execute(['tenant_id' => $tenantId]);
    $config = json_decode((string)$stmt->fetchColumn(), true)['modulos'][$modulo] ?? null;
    if (!$config) $fallar(400, 'Módulo no válido');
    $codigo = str_replace('-', '_', $modulo);
    $campos = Filtros::campos($tm->getDataConnection(), $codigo, $config);
    $puedeCompartir = (new Permisos())->verificarPermiso($usuario, $modulo, 'compartir', $tenantId);
    $puedeAvanzado = (new Permisos())->verificarPermiso($usuario, $modulo, 'avanzado', $tenantId);
    $base = ['tenant_id' => $tenantId, 'modulo' => $codigo, 'usuario_id' => $usuario];

    if ($metodo === 'GET') {
        $filtros = array_map(function ($f) use ($campos, $config, $puedeCompartir) {
            $condiciones = json_decode($f['condiciones'], true);
            // Si el módulo dejó de tener un campo, se ofrecen las condiciones que siguen sirviendo
            $sirven = array_values(array_filter($condiciones, function ($c) use ($campos) {
                try { return (bool)Filtros::revisar([$c], $campos); } catch (InvalidArgumentException $e) { return false; }
            }));
            return ['id' => (int)$f['id'], 'nombre' => $f['nombre'], 'condiciones' => $sirven, 'incompleto' => count($sirven) < count($condiciones),
                'vista' => (object)Filtros::vistaVigente(json_decode($f['vista'], true), $config),
                'compartido' => $f['compartido'], 'mio' => $f['mio'], 'editable' => $f['compartido'] ? $puedeCompartir : $f['mio'], 'inicial' => $f['inicial']];
        }, $ejecutar('listar', $base)->fetchAll(PDO::FETCH_ASSOC));
        $responder(200, ['success' => true, 'data' => ['campos' => array_values($campos), 'filtros' => $filtros, 'compartir' => $puedeCompartir, 'avanzado' => $puedeAvanzado]]);
    }

    if (in_array($metodo, ['POST', 'PUT'], true)) {
        $condiciones = Filtros::revisar($entrada['condiciones'] ?? null, $campos);
        $vista = Filtros::revisarVista($entrada['vista'] ?? [], $config);
        if (!$condiciones && !$vista) $fallar(400, 'El filtro necesita al menos una condición, o elegir columnas u orden');
        if (!Filtros::permitido($condiciones, $db, $base, $puedeAvanzado)) $fallar(403, 'No tiene permiso para escribir condiciones avanzadas');
    }

    $id = filter_var($entrada['id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 2147483647]]);
    if ($metodo !== 'POST') {
        $actual = $id ? $ejecutar('obtener', $base + ['id' => $id])->fetch(PDO::FETCH_ASSOC) : null;
        if (!$actual) $fallar(404, 'Ese filtro ya no existe');
        $editable = $actual['compartido'] ? $puedeCompartir : $actual['mio'];
        if ($metodo !== 'PATCH' && !$editable) $fallar(403, 'No tiene permiso para cambiar este filtro');
    }
    if ($metodo === 'DELETE') {
        $ejecutar('eliminar', ['id' => $id]);
        $responder(200, ['success' => true]);
    }
    $db->beginTransaction();
    if ($metodo !== 'PATCH') {
        $nombre = trim(is_string($entrada['nombre'] ?? null) ? $entrada['nombre'] : '');
        $compartido = ($entrada['compartido'] ?? false) === true;
        if ($nombre === '' || mb_strlen($nombre) > 60) $fallar(400, 'El nombre debe tener entre 1 y 60 caracteres');
        if ($compartido && !$puedeCompartir) $fallar(403, 'No tiene permiso para compartir filtros');
        $datos = ['nombre' => $nombre, 'condiciones' => json_encode($condiciones, JSON_UNESCAPED_UNICODE),
            'vista' => json_encode((object)$vista), 'compartido' => $compartido];
        // Al dejar de compartirlo vuelve a ser personal de quien lo creó
        $id = (int)$ejecutar($metodo === 'POST' ? 'crear' : 'actualizar', $metodo === 'POST' ? $base + $datos : $datos + ['id' => $id, 'usuario_id' => $usuario])->fetchColumn();
    }
    if (isset($entrada['inicial'])) {
        $clave = ['usuario_id' => $usuario, 'modulo' => $codigo, 'id' => $id];
        $ejecutar($entrada['inicial'] === true ? 'poner_inicial' : 'quitar_inicial', $clave);
    }
    $db->commit();
    $responder(200, ['success' => true, 'data' => ['id' => $id]]);
} catch (InvalidArgumentException $e) {
    $fallar(400, $e->getMessage());
} catch (Throwable $e) {
    error_log('api/filtros.php: ' . $e->getMessage());
    $fallar(500, 'No se pudieron procesar los filtros');
}
