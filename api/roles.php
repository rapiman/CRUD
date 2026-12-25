<?php
/**
 * Roles del tenant y lo que puede hacer cada uno. Solo para super administradores: con otro permiso, un rol podría ampliarse a sí mismo.
 *   GET                                                 módulos, acciones y roles con sus permisos y personas activas
 *   POST   {nombre, permisos}                           crea un rol
 *   PUT    {id, nombre, permisos: {citas: ["ver"]}}     deja esos permisos; un módulo que no viene queda sin ninguno
 *   DELETE ?id=14                                       lo desactiva; se rechaza si alguna persona activa lo tiene
 * Los roles de super administrador no se cambian ni se eliminan: siempre pueden todo.
 */
ini_set('display_errors', '0');
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
require_once '../config/TenantConnectionManager.php';
require_once '../config/Permisos.php';
require_once '../config/Auditoria.php';
require_once '../config/Importar.php';
require_once '../config/Estados.php';
require_once '../config/Diseno.php';

$responder = function ($codigo, array $cuerpo) {
    http_response_code($codigo);
    echo json_encode($cuerpo, JSON_UNESCAPED_UNICODE);
    exit;
};
$fallar = function ($codigo, $mensaje) use ($responder) { $responder($codigo, ['success' => false, 'message' => $mensaje]); };

$tenant = $_SERVER['HTTP_X_TENANT_CODE'] ?? '';
$metodo = $_SERVER['REQUEST_METHOD'];
if (!in_array($metodo, ['GET', 'POST', 'PUT', 'DELETE'], true)) $fallar(405, 'Método no permitido');
if ($tenant === '') $fallar(400, 'Falta el código del tenant');

try {
    $tm = new TenantConnectionManager();
    $tm->initializeTenant($tenant);
    $db = $tm->getConfigConnection();
    $tenantId = $tm->getTenantId();
    $usuario = Sesion::requerir($db, $tenantId)['usuario_id'];
    if (!(new Permisos())->esSuperAdmin($usuario, $tenantId)) $fallar(403, 'Solo un administrador puede ver y cambiar los roles');

    $q = SQLQueries::roles();
    $ejecutar = function ($consulta, array $valores = []) use ($db, $q, $tenantId) {
        $stmt = $db->prepare($q[$consulta]);
        $stmt->execute(['tenant_id' => $tenantId] + $valores);
        return $stmt;
    };
    // Cada cambio de estado de un módulo es una acción más: [modulo => [codigo => nombre]]
    $cambios = array_map(function ($e) { return array_column($e['cambios'], 'nombre', 'codigo'); }, Estados::definiciones($db, $tenantId));
    // [modulo => [acciones]], en el orden de Permisos::ACCIONES
    $permisosDe = function ($rolId) use ($ejecutar, $cambios) {
        $permisos = [];
        foreach ($ejecutar('permisos', ['id' => $rolId])->fetchAll(PDO::FETCH_ASSOC) as $p) $permisos[$p['modulo']][] = $p['accion'];
        foreach ($permisos as $modulo => $a) $permisos[$modulo] = array_values(array_intersect(array_merge(Permisos::ACCIONES, array_keys($cambios[$modulo] ?? [])), $a));
        return $permisos;
    };
    $auditar = function ($accion, $id, $nombre, array $antes, array $despues) use ($db, $tm, $tenantId, $usuario) {
        Auditoria::registrar($db, $tm->getDataConnection(), $tenantId, $usuario, ['accion' => $accion, 'modulo' => 'roles',
            'registro_id' => $id, 'registro' => $nombre, 'antes' => $antes, 'despues' => $despues]);
    };

    $modulos = $ejecutar('modulos')->fetchAll(PDO::FETCH_ASSOC);
    $hayAuditoria = Auditoria::definicion($db, $tenantId) !== null;
    $stmt = $db->prepare(SQLQueries::configuracion_sistema()['obtener_completa']);
    $stmt->execute(['tenant_id' => $tenantId]);
    $definidos = json_decode((string)$stmt->fetchColumn(), true)['modulos'] ?? [];
    foreach ($modulos as &$m) {
        // Los usuarios no tienen filtros guardados, y no todos los módulos se pueden importar
        $importa = $m['codigo'] !== 'usuarios' && Importar::campos($m['codigo'], $definidos);
        $m['acciones'] = array_values(array_diff(Permisos::ACCIONES, $m['codigo'] === 'usuarios' ? ['compartir', 'avanzado'] : [], $importa ? [] : ['importar'], $hayAuditoria ? [] : ['auditoria']));
        $m['cambios'] = (object)($cambios[$m['codigo']] ?? []);
        $m['acciones'] = array_merge($m['acciones'], array_keys($cambios[$m['codigo']] ?? []));
    }
    unset($m);

    if ($metodo === 'GET') {
        $roles = array_map(function ($r) use ($ejecutar, $permisosDe) {
            return ['id' => (int)$r['id'], 'codigo' => $r['codigo'], 'nombre' => $r['nombre'], 'es_super_admin' => (bool)$r['es_super_admin'],
                'personas' => $ejecutar('personas', ['id' => $r['id']])->fetchAll(PDO::FETCH_COLUMN),
                'permisos' => (object)$permisosDe($r['id'])];
        }, $ejecutar('listar')->fetchAll(PDO::FETCH_ASSOC));
        $responder(200, ['success' => true, 'data' => ['modulos' => $modulos, 'roles' => $roles]]);
    }

    $entrada = $metodo === 'DELETE' ? $_GET : json_decode(file_get_contents('php://input'), true);
    if (!is_array($entrada)) $fallar(400, 'Datos no válidos');
    if ($metodo !== 'DELETE') {
        $nombre = trim(is_string($entrada['nombre'] ?? null) ? $entrada['nombre'] : '');
        if ($nombre === '' || mb_strlen($nombre) > 50) $fallar(400, 'El nombre debe tener entre 1 y 50 caracteres');
    }

    $db->beginTransaction();
    $ejecutar('bloquear'); // dos altas o dos cambios a la vez van uno después del otro
    $rol = null;
    if ($metodo !== 'POST') {
        $id = filter_var($entrada['id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 2147483647]]);
        $rol = $id ? $ejecutar('obtener', ['id' => $id])->fetch(PDO::FETCH_ASSOC) : null;
        if (!$rol) $fallar(404, 'Ese rol ya no existe');
        if ($rol['es_super_admin']) $fallar(400, 'El rol de administrador siempre puede todo y no se puede cambiar');
        $antes = $permisosDe($id);
    }
    if ($metodo !== 'DELETE' && $ejecutar('nombre_usado', ['nombre' => $nombre, 'id' => $rol['id'] ?? 0])->fetchColumn()) {
        $fallar(409, 'Ya existe un rol con ese nombre');
    }
    // Lo que se anota: el nombre y, por módulo, sus acciones como texto
    $resumen = function ($nombre, array $permisos) {
        return ['nombre' => $nombre] + array_map(function ($a) { return implode(', ', $a); }, array_filter($permisos));
    };

    if ($metodo === 'DELETE') {
        $personas = $ejecutar('personas', ['id' => $id])->fetchAll(PDO::FETCH_COLUMN);
        if ($personas) $fallar(409, 'Tienen este rol: ' . implode(', ', $personas) . '. Primero hay que darles otro en Usuarios');
        $ejecutar('quitar_todos', ['id' => $id]);
        $ejecutar('desactivar', ['id' => $id]);
        Diseno::quitarRol($db, $tenantId, $id);
        $db->commit();
        $auditar('eliminar', $id, $rol['nombre'], $resumen($rol['nombre'], $antes), []);
        $responder(200, ['success' => true]);
    }

    $pedidos = $entrada['permisos'] ?? null;
    if (!is_array($pedidos)) $fallar(400, 'Faltan los permisos');
    $posibles = array_column($modulos, 'acciones', 'codigo');
    foreach ($pedidos as $modulo => $acciones) {
        if (!isset($posibles[$modulo]) || !is_array($acciones) || $acciones !== array_filter($acciones, 'is_string') || array_diff($acciones, $posibles[$modulo])) {
            $fallar(400, "Hay permisos no válidos en '$modulo'");
        }
    }

    if ($metodo === 'POST') {
        $codigo = strtr(mb_strtoupper($nombre, 'UTF-8'), ['Á' => 'A', 'É' => 'E', 'Í' => 'I', 'Ó' => 'O', 'Ú' => 'U', 'Ü' => 'U', 'Ñ' => 'N']);
        $codigo = trim(preg_replace('/[^A-Z0-9]+/', '_', $codigo), '_');
        if (!preg_match('/^[A-Z]/', $codigo)) $codigo = rtrim('ROL_' . $codigo, '_');
        $previo = $ejecutar('por_codigo', ['codigo' => $codigo])->fetch(PDO::FETCH_ASSOC);
        if ($previo && $previo['activo']) $fallar(409, "Ya existe un rol con el código $codigo; elegir otro nombre");
        // Uno eliminado con el mismo código vuelve a usarse, sin los permisos que tenía
        $id = (int)($previo ? $ejecutar('reactivar', ['id' => $previo['id'], 'nombre' => $nombre]) : $ejecutar('crear', ['codigo' => $codigo, 'nombre' => $nombre]))->fetchColumn();
        $antes = [];
    }
    // Solo se toca lo que la pantalla muestra; el resto de los permisos del rol queda como estaba
    foreach ($posibles as $modulo => $acciones) {
        foreach ($acciones as $accion) {
            $tiene = in_array($accion, $antes[$modulo] ?? [], true);
            $debe = in_array($accion, $pedidos[$modulo] ?? [], true);
            if ($tiene !== $debe) $ejecutar($debe ? 'dar' : 'quitar', ['id' => $id, 'modulo' => $modulo, 'accion' => $accion]);
        }
    }
    if ($rol && $nombre !== $rol['nombre']) $ejecutar('renombrar', ['id' => $id, 'nombre' => $nombre]);
    $despues = $permisosDe($id);
    $db->commit();
    if ($rol) {
        // En los dos lados los mismos módulos: así se ve también el que quedó sin permisos
        $vacios = array_fill_keys(array_keys(array_filter($antes) + array_filter($despues)), '');
        $auditar('modificar', $id, $nombre, $resumen($rol['nombre'], $antes) + $vacios, $resumen($nombre, $despues) + $vacios);
    } else {
        $auditar('crear', $id, $nombre, [], $resumen($nombre, $despues));
    }
    $responder($rol ? 200 : 201, ['success' => true, 'data' => ['id' => $id]]);
} catch (Throwable $e) {
    error_log('api/roles.php: ' . $e->getMessage());
    $fallar(500, 'No se pudieron procesar los roles');
}
