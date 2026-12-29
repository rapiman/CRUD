<?php
ini_set('display_errors', '0');
ini_set('display_startup_errors', '0');
error_reporting(E_ALL);

// cfg: Headers HTTP básicos
header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, POST, PUT, DELETE, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Authorization, X-Tenant-Code, X-Session-Token');

// cfg: Headers anti-caché (CRÍTICO para multi-tenant - evita caché de Apache)
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Cache-Control: post-check=0, pre-check=0', false);
header('Pragma: no-cache');
header('Expires: 0');

include_once '../config/TenantConnectionManager.php';
include_once '../config/SQLQueries.php';
include_once '../config/Permisos.php';
include_once '../config/Auditoria.php';
include_once '../config/Sesion.php';
include_once '../config/ExportarExcel.php';

// cfg: Obtener tenant desde header o query param (sin fallback)
$tenant_code = $_SERVER['HTTP_X_TENANT_CODE'] ?? $_GET['tenant'] ?? null;

// cfg: Validar que se haya especificado un tenant
if (!$tenant_code) {
    http_response_code(400);
    echo json_encode([
        'success' => false,
        'error' => 'TENANT_REQUERIDO',
        'message' => 'Falta el código del tenant',
        'detalle' => 'Esta API requiere que especifiques qué tenant (organización) estás consultando.',
        'solucion' => [
            'Agrega el parámetro en la URL: ?tenant=CODIGO',
            'O incluye el header: X-Tenant-Code: CODIGO',
            'Ejemplos válidos:',
            '  • /api/usuarios.php?tenant=DEMO',
            '  • /api/usuarios.php?id=5&tenant=DEMO',
            '  • /api/usuarios.php?perfil=true&tenant=DEMO'
        ],
        'timestamp' => date('c')
    ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
    exit;
}

// Usuario de la sesión. 2026-12-21: sale del token de sesión (X-Session-Token),
// ya no del usuario_id que mandaba el navegador.
function obtenerUsuarioActual($configDb, $tenant_id) {
    $sesion = Sesion::validar($configDb, $tenant_id);
    return $sesion ? ['id' => $sesion['usuario_id']] : null;
}

// Función para verificar permisos
function verificarPermisoUsuario($accion, $configDb, $tenant_id) {
    $usuario = obtenerUsuarioActual($configDb, $tenant_id);
    if (!$usuario) {
        Sesion::responderNoAutenticado();
    }
    
    $permisos = new Permisos($configDb, $tenant_id);
    
    if (!$permisos->verificarPermiso($usuario['id'], 'usuarios', $accion, $tenant_id)) {
        http_response_code(403);
        echo json_encode([
            'success' => false,
            'message' => 'No tiene permisos para realizar esta acción',
            'detalle' => [
                'modulo' => 'usuarios',
                'accion' => $accion,
                'requerido' => "usuarios.{$accion}"
            ],
            'timestamp' => date('c')
        ]);
        exit;
    }
}

class UsuariosAPI {
    private $configDb;      // configuraciones_db (usuarios están aquí)
    private $tenantManager;
    private $tenant_id;
    private $method;
    private $id;
    private $action;

    public function __construct($tenantManager) {
        $this->tenantManager = $tenantManager;
        $this->configDb = $tenantManager->getConfigConnection();
        $this->tenant_id = $tenantManager->getTenantId();
        
        $this->method = $_SERVER['REQUEST_METHOD'];
        $this->id = isset($_GET['id']) ? (int)$_GET['id'] : null;
        $this->action = $_GET['action'] ?? null;
    }

    /** Roles activos del tenant (cfg_roles no tiene procedimiento para listarlos). */
    private function rolesDelTenant() {
        $stmt = $this->configDb->prepare(SQLQueries::usuarios()['roles']);
        $stmt->execute(['tenant_id' => $this->tenant_id]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /** Usuarios del tenant, con el código del rol además de su id y nombre. */
    private function listarUsuarios() {
        $codigos = array_column($this->rolesDelTenant(), 'codigo', 'id');
        $stmt = $this->configDb->prepare(SQLQueries::usuarios()['listar']);
        $stmt->execute(['tenant_id' => $this->tenant_id]);
        return array_map(function($u) use ($codigos) {
            $u['rol'] = $codigos[$u['rol_id']] ?? null;
            return $u;
        }, $stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    private function buscarUsuario($id) {
        foreach ($this->listarUsuarios() as $u) {
            if ((int)$u['id'] === (int)$id) return $u;
        }
        return null;
    }

    /** Los usuarios están en configuraciones_db, donde no llega el trigger de la auditoría del tenant. */
    private function auditar($accion, $id, $antes) {
        $despues = $accion === 'eliminar' ? null : $this->buscarUsuario($id);
        Auditoria::registrar($this->configDb, $this->tenantManager->getDataConnection(), $this->tenant_id,
            obtenerUsuarioActual($this->configDb, $this->tenant_id)['id'], ['accion' => $accion, 'modulo' => 'usuarios',
                'registro_id' => $id, 'registro' => ($despues ?? $antes)['username'] ?? null,
                'antes' => Auditoria::datosUsuario($antes), 'despues' => Auditoria::datosUsuario($despues)]);
    }

    private function sesionEsSuperAdmin() {
        $actual = obtenerUsuarioActual($this->configDb, $this->tenant_id);
        return $actual && (new Permisos())->esSuperAdmin($actual['id'], $this->tenant_id);
    }

    /**
     * Deja solo lo que reciben los procedimientos. El rol puede venir como
     * rol_id o como código (rol). Devuelve null si ya respondió con un error.
     */
    private function datosUsuario($data) {
        $rol = null;
        foreach ($this->rolesDelTenant() as $candidato) {
            if ((isset($data['rol_id']) && (int)$candidato['id'] === (int)$data['rol_id'])
                || (!isset($data['rol_id']) && isset($data['rol']) && $candidato['codigo'] === $data['rol'])) {
                $rol = $candidato;
                break;
            }
        }
        if (!$rol) {
            $this->sendResponse(400, 'Debe elegir un rol válido');
            return null;
        }
        // Sin esto, quien administra usuarios podría darse acceso total
        if ($rol['es_super_admin'] && !$this->sesionEsSuperAdmin()) {
            $this->sendResponse(403, 'Solo un super administrador puede asignar ese rol');
            return null;
        }
        $limpio = ['tenant_id' => $this->tenant_id, 'rol_id' => (int)$rol['id']];
        foreach (['username', 'nombre', 'apellido', 'email', 'telefono'] as $campo) {
            $limpio[$campo] = is_scalar($data[$campo] ?? null) ? trim((string)$data[$campo]) : null;
        }
        foreach (['username', 'nombre', 'apellido'] as $campo) {
            if ($limpio[$campo] === null || $limpio[$campo] === '') {
                $this->sendResponse(400, "El campo {$campo} es requerido");
                return null;
            }
        }
        $limpio['activo'] = filter_var($data['activo'] ?? true, FILTER_VALIDATE_BOOLEAN);
        return $limpio;
    }

    /** Responde y devuelve false si la sesión no puede modificar a ese usuario. */
    private function puedeModificar($quitaAcceso) {
        $usuario = $this->buscarUsuario($this->id);
        if (!$usuario) {
            $this->sendResponse(404, 'Usuario no encontrado');
            return false;
        }
        $actual = obtenerUsuarioActual($this->configDb, $this->tenant_id);
        if ($quitaAcceso && (int)$actual['id'] === (int)$this->id) {
            $this->sendResponse(400, 'No puede desactivar su propio usuario');
            return false;
        }
        $superAdmins = array_column(array_filter($this->rolesDelTenant(), function($r) { return $r['es_super_admin']; }), 'id');
        if (in_array($usuario['rol_id'], $superAdmins) && !$this->sesionEsSuperAdmin()) {
            $this->sendResponse(403, 'Solo un super administrador puede modificar a otro');
            return false;
        }
        return true;
    }

    private function responderErrorGuardado($accion, PDOException $e) {
        error_log("Error al {$accion} usuario: " . $e->getMessage());
        if ($e->getCode() === '23505') {
            $campo = strpos($e->getMessage(), 'email') !== false ? 'correo' : 'nombre de usuario';
            $this->sendResponse(409, "Ya existe un usuario con ese {$campo}");
            return;
        }
        $this->sendResponse(500, "Error al {$accion} usuario: " . Errores::mensaje($e));
    }

    public function handleRequest() {
        // Manejar OPTIONS (CORS preflight)
        if ($this->method === 'OPTIONS') {
            $this->sendResponse(200, 'OK');
            return;
        }
        
        try {
            switch ($this->method) {
                case 'GET':
                    $this->handleGet();
                    break;
                case 'POST':
                    $this->handlePost();
                    break;
                case 'PUT':
                    $this->handlePut();
                    break;
                case 'DELETE':
                    $this->handleDelete();
                    break;
                default:
                    $this->sendResponse(405, 'Método no permitido');
            }
        } catch (Throwable $e) {
            error_log("Error en UsuariosAPI: " . $e->getMessage());
            $this->sendResponse(500, 'Error: ' . Errores::mensaje($e));
        }
    }

    private function handleGet() {
        // cfg: Determinar si es perfil o usuarios
        $esPerfil = isset($_GET['perfil']) || $this->action === 'perfil';
        
        if (isset($_GET['roles'])) {
            // GET /usuarios?roles=true → Roles para el formulario de usuarios
            verificarPermisoUsuario('ver', $this->configDb, $this->tenant_id);
            $esSuperAdmin = $this->sesionEsSuperAdmin();
            $this->sendResponse(200, 'Roles obtenidos', [
                'data' => array_values(array_filter($this->rolesDelTenant(), function($rol) use ($esSuperAdmin) {
                    return $esSuperAdmin || !$rol['es_super_admin'];
                }))
            ]);
        } elseif ($esPerfil) {
            // GET /usuarios?perfil=true → Mi perfil
            $this->handleGetPerfil();
        } elseif ($this->id) {
            // GET /usuarios?id=5 → Usuario específico
            verificarPermisoUsuario('ver', $this->configDb, $this->tenant_id);
            $this->handleGetUsuario();
        } else {
            // GET /usuarios → Listar todos
            verificarPermisoUsuario('ver', $this->configDb, $this->tenant_id);
            $this->handleGetUsuarios();
        }
    }

    private function handleGetUsuarios() {
        try {
            $data = $this->listarUsuarios();

            // cfg: Paginación y filtrado (igual que router.php)
            $page = isset($_GET['page']) ? (int)$_GET['page'] : 1;
            $limit = max(1, (int)($_GET['limit'] ?? 10));
            $offset = isset($_GET['offset']) ? (int)$_GET['offset'] : 0;
            $search = isset($_GET['search']) ? trim($_GET['search']) : '';
            $sort = isset($_GET['sort']) ? $_GET['sort'] : 'id';
            $order = isset($_GET['order']) ? strtoupper($_GET['order']) : 'ASC';
            
            if (!empty($search)) {
                $data = array_filter($data, function($item) use ($search) {
                    foreach ($item as $value) {
                        if (is_string($value) && stripos($value, $search) !== false) {
                            return true;
                        }
                    }
                    return false;
                });
                $data = array_values($data);
            }
            
            if (!empty($sort) && count($data) > 0) {
                usort($data, function($a, $b) use ($sort, $order) {
                    if (!isset($a[$sort]) || !isset($b[$sort])) return 0;
                    
                    $valueA = $a[$sort];
                    $valueB = $b[$sort];
                    
                    if ($valueA === null && $valueB === null) return 0;
                    if ($valueA === null) return ($order === 'ASC') ? 1 : -1;
                    if ($valueB === null) return ($order === 'ASC') ? -1 : 1;
                    
                    if (is_numeric($valueA) && is_numeric($valueB)) {
                        $comparison = $valueA <=> $valueB;
                    } else {
                        $comparison = strcasecmp($valueA, $valueB);
                    }
                    
                    return ($order === 'DESC') ? -$comparison : $comparison;
                });
            }
            
            if (isset($_GET['exportar'])) {
                verificarPermisoUsuario('exportar', $this->configDb, $this->tenant_id);
                $stmt = $this->configDb->prepare(SQLQueries::configuracion_sistema()['obtener_completa']);
                $stmt->execute(['tenant_id' => $this->tenant_id]);
                $config = json_decode((string)$stmt->fetchColumn(), true);
                if (!ExportarExcel::enviar($config['modulos']['usuarios'] ?? [], $data, $_GET['columnas'] ?? null)) {
                    $this->sendResponse(400, 'No hay columnas para exportar');
                }
                return;
            }

            $total = count($data);
            if ($offset > 0) {
                $page = floor($offset / $limit) + 1;
            }
            
            $paginated_data = array_slice($data, $offset, $limit);

            $this->sendResponse(200, 'Usuarios obtenidos', [
                'data' => $paginated_data,
                'total' => $total,
                'page' => $page,
                'limit' => $limit,
                'totalPages' => ceil($total / $limit)
            ]);
            
        } catch (PDOException $e) {
            error_log("Error obteniendo usuarios: " . $e->getMessage());
            $this->sendResponse(500, 'Error al obtener usuarios: ' . Errores::mensaje($e));
        }
    }

    private function handleGetUsuario() {
        try {
            $data = $this->buscarUsuario($this->id);
            
            if ($data) {
                $this->sendResponse(200, 'Usuario obtenido', [
                    'data' => $data
                ]);
            } else {
                $this->sendResponse(404, 'Usuario no encontrado');
            }
            
        } catch (PDOException $e) {
            error_log("Error obteniendo usuario: " . $e->getMessage());
            $this->sendResponse(500, 'Error al obtener usuario: ' . Errores::mensaje($e));
        }
    }

    private function handleGetPerfil() {
        try {
            $usuario = obtenerUsuarioActual($this->configDb, $this->tenant_id);
            if (!$usuario) {
                $this->sendResponse(401, 'No autenticado');
                return;
            }
            
            $data = $this->buscarUsuario($usuario['id']);
            
            if ($data) {
                $this->sendResponse(200, 'Perfil obtenido', [
                    'data' => $data
                ]);
            } else {
                $this->sendResponse(404, 'Perfil no encontrado');
            }
            
        } catch (PDOException $e) {
            error_log("Error obteniendo perfil: " . $e->getMessage());
            $this->sendResponse(500, 'Error al obtener perfil: ' . Errores::mensaje($e));
        }
    }

    private function handlePost() {
        verificarPermisoUsuario('crear', $this->configDb, $this->tenant_id);
        
        $input = file_get_contents("php://input");
        $data = json_decode($input, true);
        
        if (!$data) {
            $this->sendResponse(400, 'Datos JSON inválidos');
            return;
        }

        try {
            if (empty($data['password'])) {
                $this->sendResponse(400, 'La contraseña es requerida');
                return;
            }
            if (!is_string($data['password']) || mb_strlen($data['password']) < 8 || strlen($data['password']) > 72) {
                $this->sendResponse(400, 'La contraseña debe tener entre 8 y 72 caracteres');
                return;
            }
            $limpio = $this->datosUsuario($data);
            if (!$limpio) return;
            $limpio['password_hash'] = password_hash($data['password'], PASSWORD_DEFAULT);

            $stmt = $this->configDb->prepare(SQLQueries::usuarios()['crear']);
            $this->bindParams($stmt, $limpio);
            $stmt->execute();

            $result = $stmt->fetch(PDO::FETCH_ASSOC);
            $id_creado = $result['id'] ?? null;
            if ($id_creado) $this->auditar('crear', $id_creado, null);
            
            $this->sendResponse(201, 'Usuario creado exitosamente', [
                'id' => $id_creado
            ]);
            
        } catch (PDOException $e) {
            $this->responderErrorGuardado('crear', $e);
        }
    }

    private function handlePut() {
        if (!$this->id) {
            $this->sendResponse(400, 'ID requerido para actualización');
            return;
        }

        $input = file_get_contents("php://input");
        $data = json_decode($input, true);
        
        if (!$data) {
            $this->sendResponse(400, 'Datos JSON inválidos');
            return;
        }
        
        // cfg: Determinar si es perfil o usuario normal
        $esPerfil = isset($_GET['perfil']) || $this->action === 'perfil';
        
        if ($esPerfil) {
            $this->handlePutPerfil($data);
        } else {
            verificarPermisoUsuario('editar', $this->configDb, $this->tenant_id);
            $this->handlePutUsuario($data);
        }
    }

    private function handlePutUsuario($data) {
        try {
            $limpio = $this->datosUsuario($data);
            if (!$limpio || !$this->puedeModificar(!$limpio['activo'])) return;
            $limpio['id'] = $this->id;
            $antes = $this->buscarUsuario($this->id);
            // Un administrador que se quitara el rol podría dejar al tenant sin ninguno
            if ((int)$antes['rol_id'] !== $limpio['rol_id'] && (int)obtenerUsuarioActual($this->configDb, $this->tenant_id)['id'] === $this->id) {
                $this->sendResponse(400, 'No puede cambiar su propio rol');
                return;
            }
            
            // Con el correo se recupera la contraseña: el propio se cambia donde se pide
            if ((int)obtenerUsuarioActual($this->configDb, $this->tenant_id)['id'] === $this->id && trim((string)$limpio['email']) !== trim((string)$antes['email'])) {
                $this->sendResponse(400, 'Su propio correo se cambia en Mi Perfil, con su contraseña');
                return;
            }
            
            $stmt = $this->configDb->prepare(SQLQueries::usuarios()['actualizar']);
            $this->bindParams($stmt, $limpio);
            $stmt->execute();
            $result = $stmt->fetchColumn();
            
            if ($result) {
                if (!$limpio['activo']) Sesion::cerrarOtras($this->configDb, $this->id, $this->tenant_id); // si se reactiva, entra de nuevo
                $this->auditar('modificar', $this->id, $antes);
                $this->sendResponse(200, 'Usuario actualizado exitosamente');
            } else {
                $this->sendResponse(404, 'Usuario no actualizado');
            }
            
        } catch (PDOException $e) {
            $this->responderErrorGuardado('actualizar', $e);
        }
    }

    private function handlePutPerfil($data) {
        try {
            // cfg: LÓGICA COMPLEJA DE PERFIL_USUARIO (movida desde router.php)
            $usuario = obtenerUsuarioActual($this->configDb, $this->tenant_id);
            if (!$usuario) {
                $this->sendResponse(401, 'No autenticado');
                return;
            }
            
            // El nombre de usuario no se cambia desde el perfil
            $antes = $this->buscarUsuario($usuario['id']);
            $limpio = ['id' => $usuario['id'], 'tenant_id' => $this->tenant_id, 'username' => $antes['username']];
            foreach (['nombre', 'apellido', 'email', 'telefono'] as $campo) {
                $limpio[$campo] = is_scalar($data[$campo] ?? null) ? (string)$data[$campo] : null;
            }
            
            // Con el correo se recupera la contraseña: quien use una sesión abierta no puede cambiarlo sin saberla
            if (trim((string)$limpio['email']) !== trim((string)$antes['email']) && !$this->confirmaClave($antes, $data['password_actual'] ?? null)) return;
            
            $queries = SQLQueries::perfil_usuario();
            
            if (!isset($queries['actualizar'])) {
                $this->sendResponse(400, 'Método actualizar perfil no implementado');
                return;
            }
            
            $query = $queries['actualizar'];
            $stmt = $this->configDb->prepare($query);
            
            $this->bindParams($stmt, $limpio);
            $result = $stmt->execute();
            
            if ($result) {
                $this->auditar('modificar', $usuario['id'], $antes);
                $this->sendResponse(200, 'Perfil actualizado exitosamente');
            } else {
                $this->sendResponse(404, 'Perfil no actualizado');
            }
            
        } catch (PDOException $e) {
            $this->responderErrorGuardado('actualizar', $e);
        }
    }

    /** Responde y devuelve false si no es la contraseña de ese usuario. Los intentos se cuentan junto con los del ingreso. */
    private function confirmaClave($usuario, $clave) {
        if (!is_string($clave) || $clave === '') {
            $this->sendResponse(400, 'Para cambiar el correo hay que escribir la contraseña actual');
            return false;
        }
        $auth = SQLQueries::auth();
        $intento = ['tenant_id' => $this->tenant_id, 'username' => $usuario['username'], 'ip' => Sesion::ip()];
        $stmt = $this->configDb->prepare($auth['intento']);
        $stmt->execute($intento);
        if ($espera = (int)$stmt->fetchColumn()) {
            $this->sendResponse(429, 'Demasiados intentos. Intente de nuevo en ' . ceil($espera / 60) . ' minutos');
            return false;
        }
        $stmt = $this->configDb->prepare($auth['password_hash']);
        $stmt->execute(['id' => $usuario['id'], 'tenant_id' => $this->tenant_id]);
        if (!password_verify($clave, (string)$stmt->fetchColumn())) {
            $this->sendResponse(403, 'La contraseña actual no es correcta');
            return false;
        }
        $this->configDb->prepare($auth['intento_correcto'])->execute($intento);
        return true;
    }

    private function handleDelete() {
        verificarPermisoUsuario('eliminar', $this->configDb, $this->tenant_id);
        
        if (!$this->id) {
            $this->sendResponse(400, 'ID requerido para eliminación');
            return;
        }

        try {
            if (!$this->puedeModificar(true)) return;
            $antes = $this->buscarUsuario($this->id);
            
            $stmt = $this->configDb->prepare(SQLQueries::usuarios()['eliminar']);
            $stmt->execute(['id' => $this->id, 'tenant_id' => $this->tenant_id]);
            
            if ($stmt->fetchColumn()) {
                Sesion::cerrarOtras($this->configDb, $this->id, $this->tenant_id);
                $this->auditar('eliminar', $this->id, $antes);
                $this->sendResponse(200, 'Usuario eliminado exitosamente');
            } else {
                $this->sendResponse(404, 'Usuario no encontrado para eliminar');
            }
            
        } catch (PDOException $e) {
            error_log("Error eliminando usuario: " . $e->getMessage());
            $this->sendResponse(500, 'Error al eliminar usuario: ' . Errores::mensaje($e));
        }
    }

    private function bindParams($stmt, $data) {
        foreach ($data as $key => $value) {
            $param = ':' . $key;
            if ($value === null || $value === '') {
                $stmt->bindValue($param, null, PDO::PARAM_NULL);
            } elseif (is_bool($value)) {
                $stmt->bindValue($param, $value, PDO::PARAM_BOOL);
            } elseif (is_int($value)) {
                $stmt->bindValue($param, $value, PDO::PARAM_INT);
            } else {
                $stmt->bindValue($param, $value);
            }
        }
    }

    private function sendResponse($code, $message, $data = []) {
        http_response_code($code);
        
        $response = [
            'success' => $code >= 200 && $code < 300,
            'message' => $message,
            'timestamp' => date('c')
        ];

        if (!empty($data)) {
            $response = array_merge($response, $data);
        }

        echo json_encode($response, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
    }
}

// cfg: Manejo de la petición
try {
    $tenantManager = new TenantConnectionManager();
    $tenantManager->initializeTenant($tenant_code);
    
    $api = new UsuariosAPI($tenantManager);
    $api->handleRequest();
    
} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode([
        'success' => false,
        'message' => 'Error fatal: ' . Errores::mensaje($e),
        'tenant_code' => $tenant_code ?? null,
        'timestamp' => date('c')
    ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
}
?>
