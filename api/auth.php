<?php
ini_set('display_errors', '0');
header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, X-Tenant-Code, X-Session-Token');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');

include_once '../config/TenantConnectionManager.php';
include_once '../config/SQLQueries.php';
include_once '../config/Sesion.php';
include_once '../config/Auditoria.php';
include_once '../config/Superadmin.php';

class AuthAPI {
    const LARGO_MINIMO_PASSWORD = 8;

    private $db;           // Solo necesitamos la BD de configuración
    private $tenantManager;
    private $tenantCode;
    private $tenantId;

    public function __construct($tenantCode) {
        $this->tenantCode = $tenantCode;
        
        // Inicializar conexión multi-tenant
        $this->tenantManager = new TenantConnectionManager();
        $this->tenantManager->initializeTenant($tenantCode);
        
        // Usar solo BD de configuración (usuarios están ahí ahora)
        $this->db = $this->tenantManager->getConfigConnection();
        $this->tenantId = $this->tenantManager->getTenantId();
    }

    public function handleRequest() {
        if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
            http_response_code(200);
            exit;
        }

        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            $this->sendResponse(405, 'Método no permitido');
            return;
        }

        $input = file_get_contents("php://input");
        $data = json_decode($input, true);

        if (!$data || !isset($data['action'])) {
            $this->sendResponse(400, 'Solicitud inválida');
            return;
        }

        switch ($data['action']) {
            case 'login':
                $this->login($data);
                break;
            case 'logout':
                $this->logout();
                break;
            case 'verificar':
                $this->verificarSesion();
                break;
            case 'cambiar_password':
                $this->cambiarPassword($data);
                break;
            case 'solicitar_recuperacion':
                $this->solicitarRecuperacion($data);
                break;
            case 'validar_recuperacion':
                $this->validarRecuperacion($data);
                break;
            case 'restablecer_password':
                $this->restablecerPassword($data);
                break;
            default:
                $this->sendResponse(400, 'Acción no válida');
        }
    }

    private function auditar($usuarioId, array $evento) {
        Auditoria::registrar($this->db, $this->tenantManager->getDataConnection(), $this->tenantId, $usuarioId, $evento);
    }

    /** La contraseña no se guarda, solo que cambió. */
    private function auditarClave($usuarioId, $username, $motivo) {
        $this->auditar($usuarioId, ['accion' => 'modificar', 'modulo' => 'usuarios', 'registro_id' => $usuarioId, 'registro' => $username,
            'despues' => ['password' => 'modificada'], 'detalle' => ['motivo' => $motivo]]);
    }

    private function login($data) {
        if (!is_string($data['username'] ?? null) || !is_string($data['password'] ?? null)) {
            $this->sendResponse(400, 'Usuario y contraseña requeridos');
            return;
        }

        try {
            $queries = SqlQueries::auth();
            // Se cuenta antes de revisar la clave, para que varios intentos a la vez no pasen el límite
            $intento = ['tenant_id' => $this->tenantId, 'username' => (string)$data['username'], 'ip' => Sesion::ip()];
            $stmt = $this->db->prepare($queries['intento']);
            $stmt->execute($intento);
            $espera = (int)$stmt->fetchColumn();
            if ($espera > 0) {
                header("Retry-After: $espera");
                $minutos = (int)ceil($espera / 60);
                $this->sendResponse(429, 'Demasiados intentos. Espere ' . $minutos . ($minutos === 1 ? ' minuto' : ' minutos') . ' o recupere su contraseña.');
                return;
            }

            // Obtener usuario completo con rol y permisos (TODO en una consulta)
            $stmt = $this->db->prepare($queries['login']);
            $stmt->execute([
                'username' => $data['username'],
                'tenant_id' => $this->tenantId
            ]);

            $usuario = $stmt->fetch(PDO::FETCH_ASSOC);

            if (!$usuario) {
                // El superadmin ingresa por la misma pantalla. Su sesión es otra y no sirve en el tenant
                $super = new Superadmin($this->db);
                if ($super->existe(trim($data['username']))) {
                    $r = $super->ingresar(trim($data['username']), $data['password']);
                    if (is_string($r)) {
                        $this->db->prepare($queries['intento_correcto'])->execute($intento);
                        $this->sendResponse(200, 'Login exitoso', ['superadmin' => $r]);
                    } elseif (is_int($r)) {
                        header("Retry-After: $r");
                        $this->sendResponse(429, 'Demasiados intentos. Hay que esperar ' . (int)ceil($r / 60) . ' min');
                    } else {
                        $this->sendResponse(401, 'Usuario o contraseña incorrectos');
                    }
                    return;
                }
                password_hash('nadie', PASSWORD_DEFAULT); // demora lo mismo que con un usuario que existe
                $this->sendResponse(401, 'Usuario o contraseña incorrectos');
                return;
            }

            // Verificar contraseña
            if (!password_verify($data['password'], $usuario['password_hash'])) {
                $this->auditar($usuario['id'], ['accion' => 'acceso_fallido', 'detalle' => ['motivo' => 'Contraseña incorrecta']]);
                $this->sendResponse(401, 'Usuario o contraseña incorrectos');
                return;
            }

            // Verificar que el usuario esté activo
            if (!$usuario['activo']) {
                $this->auditar($usuario['id'], ['accion' => 'acceso_fallido', 'detalle' => ['motivo' => 'Usuario inactivo']]);
                $this->sendResponse(403, 'Usuario inactivo. Contacte al administrador');
                return;
            }

            $this->db->prepare($queries['intento_correcto'])->execute($intento);
            $usuario = $this->paraElNavegador($usuario);
            
            // Agregar información del tenant
            $usuario['tenant_code'] = $this->tenantCode;

            // 2026-12-21: sesión real en el servidor. El token se entrega una sola vez.
            $recordar = !empty($data['recordar']);
            $token = Sesion::crear($this->db, $usuario['id'], $this->tenantId, $recordar);
            $this->auditar($usuario['id'], ['accion' => 'iniciar_sesion', 'detalle' => ['navegador' => substr($_SERVER['HTTP_USER_AGENT'] ?? '', 0, 255)]]);
            
            error_log(sprintf(
                "Login exitoso - Tenant: %s (ID: %d), Usuario: %s, Rol: %s, Recordar: %s",
                $this->tenantCode,
                $this->tenantId,
                $usuario['username'],
                $usuario['rol_nombre'],
                $recordar ? 'Sí' : 'No'
            ));
            
            $this->sendResponse(200, 'Login exitoso', [
                'usuario' => $usuario,
                'token' => $token
            ]);

        } catch (PDOException $e) {
            error_log("Error en login: " . $e->getMessage());
            $this->sendResponse(500, 'Error en el servidor');
        }
    }

    /** Sin la contraseña y con los permisos como lista. */
    private function paraElNavegador(array $usuario) {
        unset($usuario['password_hash']);
        $usuario['permisos'] = json_decode((string)$usuario['permisos'], true) ?: [];
        $usuario['es_super_admin'] = filter_var($usuario['es_super_admin'], FILTER_VALIDATE_BOOLEAN);
        return $usuario;
    }

    private function logout() {
        try {
            Sesion::cerrar($this->db);
            $this->sendResponse(200, 'Sesión cerrada');
        } catch (PDOException $e) {
            error_log("Error en logout: " . $e->getMessage());
            $this->sendResponse(500, 'Error en el servidor');
        }
    }

    // La sesión sale del token, no de un id que mande el navegador.
    private function verificarSesion() {
        try {
            $sesion = Sesion::validar($this->db, $this->tenantId);
            if (!$sesion) {
                $this->sendResponse(401, 'Sesión inválida');
                return;
            }

            $queries = SqlQueries::auth();
            $stmt = $this->db->prepare($queries['login']); // con su rol y permisos de ahora, que pudieron cambiar
            $stmt->execute([
                'username' => $sesion['username'],
                'tenant_id' => $this->tenantId
            ]);
            $usuario = $stmt->fetch(PDO::FETCH_ASSOC);

            if (!$usuario) {
                $this->sendResponse(401, 'Sesión inválida');
                return;
            }

            $this->sendResponse(200, 'Sesión válida', [
                'usuario' => $this->paraElNavegador($usuario)
            ]);

        } catch (PDOException $e) {
            error_log("Error al verificar sesión: " . $e->getMessage());
            $this->sendResponse(500, 'Error en el servidor');
        }
    }

    // 2026-12-21: exige sesión y la contraseña actual. Cierra las demás sesiones.
    private function cambiarPassword($data) {
        $sesion = Sesion::requerir($this->db, $this->tenantId);

        $actual = (string)($data['password_actual'] ?? '');
        $nueva = (string)($data['password_nueva'] ?? '');
        if ($actual === '' || $nueva === '') {
            $this->sendResponse(400, 'Contraseña actual y nueva requeridas');
            return;
        }
        if ($error = $this->validarPasswordNueva($nueva)) {
            $this->sendResponse(400, $error);
            return;
        }

        try {
            $queries = SqlQueries::auth();
            $stmt = $this->db->prepare($queries['password_hash']);
            $stmt->execute(['id' => $sesion['usuario_id'], 'tenant_id' => $this->tenantId]);
            $hashActual = $stmt->fetchColumn();

            if (!$hashActual || !password_verify($actual, $hashActual)) {
                $this->sendResponse(403, 'Contraseña actual incorrecta');
                return;
            }

            $stmt = $this->db->prepare($queries['cambiar_password']);
            $stmt->execute([
                'id' => $sesion['usuario_id'],
                'tenant_id' => $this->tenantId,
                'password_hash' => password_hash($nueva, PASSWORD_DEFAULT)
            ]);
            $result = $stmt->fetch(PDO::FETCH_ASSOC);

            if ($result && $result['success']) {
                Sesion::cerrarOtras($this->db, $sesion['usuario_id'], $this->tenantId, $sesion['token_hash']);
                $this->auditarClave($sesion['usuario_id'], $sesion['username'], 'Desde su sesión');
                $this->sendResponse(200, 'Contraseña actualizada correctamente');
            } else {
                $this->sendResponse(404, 'Usuario no encontrado o inactivo');
            }

        } catch (PDOException $e) {
            error_log("Error al cambiar contraseña: " . $e->getMessage());
            $this->sendResponse(500, 'Error en el servidor');
        }
    }

    // 2026-12-21: "olvidé mi contraseña". Responde SIEMPRE lo mismo, exista o no el
    // usuario, para no revelar quién está registrado.
    private function solicitarRecuperacion($data) {
        $identificador = trim((string)($data['identificador'] ?? ''));
        $respuestaNeutra = 'Si el usuario existe y tiene un correo registrado, '
            . 'le enviamos un enlace para crear una contraseña nueva. Revise su correo (también la carpeta de spam).';

        if ($identificador === '' || strlen($identificador) > 100) {
            $this->sendResponse(400, 'Ingrese su usuario o correo');
            return;
        }

        try {
            require_once '../config/Correo.php';

            $token = Sesion::nuevoToken();
            $queries = SqlQueries::auth();
            $stmt = $this->db->prepare($queries['reset_solicitar']);
            $stmt->execute([
                'tenant_id' => $this->tenantId,
                'identificador' => $identificador,
                'token_hash' => Sesion::hash($token),
                'ip' => Sesion::ip()
            ]);
            $destino = $stmt->fetch(PDO::FETCH_ASSOC);

            // Se responde antes de enviar el correo, para que la demora tampoco diga si el usuario existe
            $this->responderYSeguir(200, $respuestaNeutra);

            if ($destino) {
                $enlace = Correo::urlApp() . '?tenant=' . rawurlencode($this->tenantCode)
                    . '#restablecer=' . $token;
                $texto = "Hola {$destino['nombre']}:\n\n"
                    . "Recibimos una solicitud para crear una contraseña nueva para el usuario "
                    . "\"{$destino['username']}\".\n\n"
                    . "Para hacerlo, abra este enlace (vence en 30 minutos y sirve una sola vez):\n\n"
                    . "$enlace\n\n"
                    . "Si no la pidió usted, ignore este correo: su contraseña actual sigue igual.\n";
                $error = Correo::enviar($destino['email'], 'Crear una contraseña nueva', $texto);
                if ($error !== '') {
                    error_log("Recuperación de contraseña: no se envió el correo a usuario {$destino['usuario_id']}: $error");
                }
            }

        } catch (PDOException $e) {
            error_log("Error en solicitar_recuperacion: " . $e->getMessage());
            $this->sendResponse(500, 'Error en el servidor');
        }
    }

    // ¿El enlace del correo sigue sirviendo? Para mostrar o no el formulario.
    private function validarRecuperacion($data) {
        $token = (string)($data['token'] ?? '');
        if (!preg_match('/^[a-f0-9]{64}$/', $token)) {
            $this->sendResponse(400, 'El enlace no es válido');
            return;
        }
        try {
            $queries = SqlQueries::auth();
            $stmt = $this->db->prepare($queries['reset_validar']);
            $stmt->execute(['token_hash' => Sesion::hash($token), 'tenant_id' => $this->tenantId]);
            $fila = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$fila) {
                $this->sendResponse(410, 'El enlace venció o ya fue usado. Solicite uno nuevo.');
                return;
            }
            $this->sendResponse(200, 'Enlace válido', ['username' => $fila['username']]);
        } catch (PDOException $e) {
            error_log("Error en validar_recuperacion: " . $e->getMessage());
            $this->sendResponse(500, 'Error en el servidor');
        }
    }

    // Usa el enlace: contraseña nueva, enlace marcado como usado y todas las sesiones cerradas.
    private function restablecerPassword($data) {
        $token = (string)($data['token'] ?? '');
        $nueva = (string)($data['password_nueva'] ?? '');
        if (!preg_match('/^[a-f0-9]{64}$/', $token)) {
            $this->sendResponse(400, 'El enlace no es válido');
            return;
        }
        if ($error = $this->validarPasswordNueva($nueva)) {
            $this->sendResponse(400, $error);
            return;
        }
        try {
            $queries = SqlQueries::auth();
            $stmt = $this->db->prepare($queries['reset_validar']);
            $stmt->execute(['token_hash' => Sesion::hash($token), 'tenant_id' => $this->tenantId]);
            $dueno = $stmt->fetch(PDO::FETCH_ASSOC); // después de usarlo ya no se sabe de quién era
            $stmt = $this->db->prepare($queries['reset_usar']);
            $stmt->execute([
                'token_hash' => Sesion::hash($token),
                'tenant_id' => $this->tenantId,
                'password_hash' => password_hash($nueva, PASSWORD_DEFAULT)
            ]);
            $ok = filter_var($stmt->fetchColumn(), FILTER_VALIDATE_BOOLEAN);
            if (!$ok) {
                $this->sendResponse(410, 'El enlace venció o ya fue usado. Solicite uno nuevo.');
                return;
            }
            if ($dueno) $this->auditarClave($dueno['usuario_id'], $dueno['username'], 'Con el enlace del correo');
            $this->sendResponse(200, 'Contraseña actualizada. Ya puede iniciar sesión.');
        } catch (PDOException $e) {
            error_log("Error en restablecer_password: " . $e->getMessage());
            $this->sendResponse(500, 'Error en el servidor');
        }
    }

    /** '' si sirve, o el motivo si no. */
    private function validarPasswordNueva($password) {
        if (mb_strlen($password) < self::LARGO_MINIMO_PASSWORD) {
            return 'La contraseña debe tener al menos ' . self::LARGO_MINIMO_PASSWORD . ' caracteres';
        }
        if (strlen($password) > 72) {
            return 'La contraseña es demasiado larga (máximo 72 caracteres)';
        }
        return '';
    }

    /** Entrega la respuesta completa y deja que el programa continúe. */
    private function responderYSeguir($code, $message) {
        ignore_user_abort(true);
        if (function_exists('apache_setenv')) apache_setenv('no-gzip', '1'); // comprimida no llegaría hasta el final
        ob_start();
        $this->sendResponse($code, $message);
        header('Connection: close');
        header('Content-Length: ' . ob_get_length());
        while (ob_get_level() > 0) ob_end_flush();
        flush();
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

// Manejo de errores global
if ($_SERVER['REQUEST_METHOD'] == 'OPTIONS') {
    http_response_code(200);
    exit;
}

try {
    // Obtener tenant desde header o query param
    $tenant_code = $_SERVER['HTTP_X_TENANT_CODE'] ?? $_GET['tenant'] ?? 'DEMO';
    
    $auth = new AuthAPI($tenant_code);
    $auth->handleRequest();
    
} catch (Throwable $e) {
    error_log("Error fatal en auth.php: " . $e->getMessage());
    http_response_code(500);
    echo json_encode([
        'success' => false,
        'message' => 'Error de conexión',
        'timestamp' => date('c')
    ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
}
?>
