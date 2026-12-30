<?php
require_once __DIR__ . '/SQLQueries.php';
require_once __DIR__ . '/TenantConnectionManager.php';
require_once __DIR__ . '/Sesion.php';

class Permisos {
    const ACCIONES = ['ver', 'crear', 'editar', 'eliminar', 'exportar', 'importar', 'compartir', 'avanzado', 'auditoria']; // compartir y avanzado son de los filtros

    const CAMBIAN = ['crear', 'editar', 'eliminar', 'importar'];

    private static $conexion; // la misma para toda la petición
    private $configConnection;

    public function __construct() {
        // Conexión a la base de configuración (configuraciones_db)
        $this->configConnection = self::$conexion ??= ConfigDb::conectar();
    }

    /**
     * Exige sesión válida (si no, 401) y permiso sobre el módulo (si no, 403).
     * Devuelve la sesión: la identidad sale de ahí, nunca de lo que mande el cliente.
     */
    public static function exigir(PDO $configDb, $tenant_id, $modulo, $accion) {
        $sesion = Sesion::requerir($configDb, $tenant_id);
        $permisos = new Permisos();
        if (!$permisos->verificarPermiso($sesion['usuario_id'], $modulo, $accion, $tenant_id)) {
            http_response_code(403);
            echo json_encode([
                'success' => false,
                'message' => 'No tiene permisos para realizar esta acción',
                'detalle' => ['modulo' => $modulo, 'accion' => $accion],
                'timestamp' => date('c')
            ], JSON_UNESCAPED_UNICODE);
            exit;
        }
        return $sesion;
    }

    /**
     * Verifica si un usuario tiene permiso para realizar una acción en un módulo
     */
    public function verificarPermiso($usuario_id, $modulo, $accion, $tenant_id) {
        try {
            if (in_array($accion, self::CAMBIAN, true) && $this->soloConsulta($modulo, $tenant_id)) return false;

            // 1️⃣ Obtener rol_id del usuario (usando el SP sp_get_usuario_rol)
            $qUsuarios = SQLQueries::usuarios();
            $stmt = $this->configConnection->prepare($qUsuarios['rol_id']);
            $stmt->execute([
                'usuario_id' => $usuario_id,
                'tenant_id'  => $tenant_id
            ]);
            $rol_id = $stmt->fetchColumn();

            if (!$rol_id) {
                return false; // sin rol asignado o usuario inactivo
            }

            // 2️⃣ Verificar permiso usando el SP sp_verificar_permiso
            $qPermisos = SQLQueries::permisos();
            $stmt = $this->configConnection->prepare($qPermisos['verificar']);
            $stmt->execute([
                'rol_id'    => $rol_id,
                'tenant_id' => $tenant_id,
                'modulo'    => $modulo,
                'accion'    => $accion
            ]);

            $result = $stmt->fetch(PDO::FETCH_ASSOC);
            return $result && ($result['tiene_permiso'] === true || $result['tiene_permiso'] === 't');

        } catch (PDOException $e) {
            error_log("Error verificando permiso: " . $e->getMessage());
            return false;
        }
    }

    /** Módulos que nadie puede cambiar desde aquí, tampoco un super administrador: cfg_sistema, clave sistema.soloConsulta, ["sales"]. js/auth.js hace lo mismo. */
    private function soloConsulta($modulo, $tenant_id) {
        $stmt = $this->configConnection->prepare(SQLQueries::permisos()['solo_consulta']);
        $stmt->execute(['tenant_id' => $tenant_id]);
        return in_array(str_replace('-', '_', (string)$modulo), json_decode((string)$stmt->fetchColumn(), true) ?: [], true);
    }

    /**
     * Obtiene todos los permisos de un usuario
     */
    public function obtenerPermisosUsuario($usuario_id, $tenant_id) {
        try {
            $qPermisos = SQLQueries::permisos();
            $stmt = $this->configConnection->prepare($qPermisos['obtener_usuario']);
            $stmt->execute([
                'usuario_id' => $usuario_id,
                'tenant_id'  => $tenant_id
            ]);
            $result = $stmt->fetch(PDO::FETCH_ASSOC);
            return json_decode($result['permisos'], true);

        } catch (PDOException $e) {
            error_log("Error obteniendo permisos: " . $e->getMessage());
            return null;
        }
    }

    /**
     * Verifica si el usuario es super admin
     * cfg: Ahora usa SP en lugar de query directo
     */
    public function esSuperAdmin($usuario_id, $tenant_id) {
        try {
            $qPermisos = SQLQueries::permisos();
            $stmt = $this->configConnection->prepare($qPermisos['verificar_super_admin']);
            $stmt->execute([
                'usuario_id' => $usuario_id,
                'tenant_id'  => $tenant_id
            ]);
            
            $result = $stmt->fetch(PDO::FETCH_ASSOC);
            return $result && ($result['es_super_admin'] === true || $result['es_super_admin'] === 't');

        } catch (PDOException $e) {
            error_log("Error verificando super admin: " . $e->getMessage());
            return false;
        }
    }
}
?>
