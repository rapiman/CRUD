<?php
/**
 * Tokens para que una IA use el sistema por api/v1.php. Solo para super administradores, con su propia sesión, y si el tenant tiene sistema.api.
 *   GET                        tokens y roles que se pueden elegir
 *   POST   {nombre, rol, dias} crea uno. El token se entrega solo en esta respuesta; en la base queda su SHA-256
 *   DELETE ?id=5               lo anula al momento
 * Cada token tiene su identidad en usuarios, sin clave: la auditoría y los estados con aprobación lo tratan como a otra persona.
 */
ini_set('display_errors', '0');
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
require_once '../config/TenantConnectionManager.php';
require_once '../config/Permisos.php';
require_once '../config/Auditoria.php';

const DIAS = [30, 90, 180, 365];

$responder = function ($codigo, array $cuerpo) {
    http_response_code($codigo);
    echo json_encode($cuerpo, JSON_UNESCAPED_UNICODE);
    exit;
};
$fallar = function ($codigo, $mensaje) use ($responder) { $responder($codigo, ['success' => false, 'message' => $mensaje]); };

$tenant = $_SERVER['HTTP_X_TENANT_CODE'] ?? '';
$metodo = $_SERVER['REQUEST_METHOD'];
if (!in_array($metodo, ['GET', 'POST', 'DELETE'], true)) $fallar(405, 'Método no permitido');
if ($tenant === '') $fallar(400, 'Falta el código del tenant');

try {
    $tm = new TenantConnectionManager();
    $tm->initializeTenant($tenant);
    $db = $tm->getConfigConnection();
    $tenantId = $tm->getTenantId();
    $sesion = Sesion::requerir($db, $tenantId);
    if (!(new Permisos())->esSuperAdmin($sesion['usuario_id'], $tenantId)) $fallar(403, 'Solo un administrador puede crear y anular tokens');
    $q = SQLQueries::api_tokens();
    $ejecutar = function ($consulta, array $valores = []) use ($db, $q, $tenantId) {
        $stmt = $db->prepare($q[$consulta]);
        $stmt->execute($valores + ['tenant_id' => $tenantId]);
        return $stmt;
    };
    if (!$ejecutar('activa')->fetchColumn()) $fallar(404, 'Este tenant no usa la API para IA');
    $auditar = function ($accion, $id, $nombre, array $antes, array $despues) use ($db, $tm, $tenantId, $sesion) {
        Auditoria::registrar($db, $tm->getDataConnection(), $tenantId, $sesion['usuario_id'], ['accion' => $accion, 'modulo' => 'acceso_ia',
            'registro_id' => $id, 'registro' => $nombre, 'antes' => $antes, 'despues' => $despues]);
    };
    $fecha = function ($f) { return $f === null ? null : (new DateTimeImmutable($f))->format('c'); };

    if ($metodo === 'GET') {
        $tokens = array_map(function ($t) use ($fecha) {
            foreach (['creado', 'expira', 'anulado', 'ultimo_uso'] as $c) $t[$c] = $fecha($t[$c]);
            return ['id' => (int)$t['id'], 'vencido' => (bool)$t['vencido']] + $t;
        }, $ejecutar('listar')->fetchAll(PDO::FETCH_ASSOC));
        $stmt = $db->prepare(SQLQueries::roles()['listar']);
        $stmt->execute(['tenant_id' => $tenantId]);
        $responder(200, ['success' => true, 'data' => ['tokens' => $tokens, 'dias' => DIAS, 'roles' => array_map(function ($r) {
            return ['id' => (int)$r['id'], 'nombre' => $r['nombre'], 'es_super_admin' => (bool)$r['es_super_admin']];
        }, $stmt->fetchAll(PDO::FETCH_ASSOC))]]);
    }

    $entrada = $metodo === 'DELETE' ? $_GET : json_decode(file_get_contents('php://input'), true);
    if (!is_array($entrada)) $fallar(400, 'Datos no válidos');
    $entero = function ($v) { return filter_var($v, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 2147483647]]); };

    if ($metodo === 'DELETE') {
        $id = $entero($entrada['id'] ?? null);
        $db->beginTransaction();
        $ejecutar('bloquear');
        $token = $id ? $ejecutar('obtener', ['id' => $id])->fetch(PDO::FETCH_ASSOC) : null;
        if (!$token) $fallar(404, 'Ese token no existe');
        if ($token['anulado'] !== null) $fallar(409, 'Ese token ya estaba anulado');
        $ejecutar('anular', ['id' => $id, 'anulado_por' => $sesion['username']]);
        // La misma identidad puede tener otro token vigente, creado cuando este ya había vencido
        if (!$ejecutar('identidad', ['nombre' => $token['nombre']])->fetch(PDO::FETCH_ASSOC)['vigente']) $ejecutar('desactivar', ['usuario_id' => $token['usuario_id']]);
        $db->commit();
        $auditar('eliminar', $id, $token['nombre'], ['Nombre' => $token['nombre'], 'Rol' => $token['rol']], []);
        $responder(200, ['success' => true]);
    }

    $nombre = trim(is_string($entrada['nombre'] ?? null) ? $entrada['nombre'] : '');
    if (!preg_match('/^[\p{L}\p{N}][\p{L}\p{N} ._-]{0,49}$/u', $nombre)) $fallar(400, 'El nombre lleva entre 1 y 50 letras, números, espacios, puntos o guiones');
    $dias = $entrada['dias'] ?? 90;
    if (!in_array($dias, DIAS, true)) $fallar(400, 'El plazo no es válido');
    $rolId = $entero($entrada['rol'] ?? null);
    $rol = $rolId ? $ejecutar('rol', ['id' => $rolId])->fetchColumn() : false;
    if ($rol === false) $fallar(400, 'Falta elegir el rol');

    $db->beginTransaction();
    $ejecutar('bloquear');
    $previa = $ejecutar('identidad', ['nombre' => $nombre])->fetch(PDO::FETCH_ASSOC);
    if ($previa && !$previa['de_token']) $fallar(409, 'Ya hay un usuario con ese nombre; elegir otro');
    if ($previa && $previa['vigente']) $fallar(409, 'Ya hay un token vigente con ese nombre. Primero hay que anularlo, o elegir otro');
    $usuarioId = $ejecutar($previa ? 'reusar_identidad' : 'crear_identidad', ['nombre' => $nombre, 'rol_id' => $rolId] + ($previa ? ['id' => $previa['id']] : []))->fetchColumn();
    $token = 'crud_' . Sesion::nuevoToken();
    $nuevo = $ejecutar('crear', ['usuario_id' => $usuarioId, 'token_hash' => Sesion::hash($token), 'creado_por' => $sesion['username'], 'dias' => $dias])->fetch(PDO::FETCH_ASSOC);
    $db->commit();
    $auditar('crear', (int)$nuevo['id'], $nombre, [], ['Nombre' => $nombre, 'Rol' => $rol, 'Vence' => substr($nuevo['expira'], 0, 10)]);
    $responder(201, ['success' => true, 'data' => ['id' => (int)$nuevo['id'], 'nombre' => $nombre, 'rol' => $rol, 'expira' => $fecha($nuevo['expira']), 'token' => $token]]);
} catch (Throwable $e) {
    error_log('api/tokens.php: ' . $e->getMessage());
    $fallar(500, 'No se pudieron procesar los tokens');
}
