<?php
require_once __DIR__ . '/ConfigDb.php';
require_once __DIR__ . '/TenantConnectionManager.php';
require_once __DIR__ . '/Permisos.php';
require_once __DIR__ . '/Auditoria.php';

/**
 * Cuenta que administra los tenants y sus usuarios ADMIN (api/superadmin.php). No pertenece a ningún tenant: su sesión no sirve en el resto
 * del sistema, y las sesiones de los tenants no sirven aquí. No ve registros, no diseña pantallas ni toca usuarios con otro rol.
 */
class Superadmin {
    const NOMBRE = '/^[\p{L}\p{N}][\p{L}\p{N}._-]{2,49}$/Du';
    const DIAS = [30, 90, 180, 365]; // plazos de un token
    const INTENTOS = 0; // tenant con que se cuentan sus intentos de ingreso; los reales parten en 1

    private $db;
    private $cuenta = null;
    private $token = null; // nombre y vencimiento del token de la API con que se entró

    public function __construct(PDO $db) {
        $this->db = $db;
    }

    private function consultar($consulta, array $valores = []) {
        $stmt = $this->db->prepare(SQLQueries::superadmin()[$consulta]);
        $stmt->execute($valores);
        return $stmt;
    }

    /** '' si sirve, o el motivo si no. */
    public static function claveNoValida($clave) {
        if (!is_string($clave) || mb_strlen($clave) < 8) return 'La contraseña debe tener al menos 8 caracteres';
        return strlen($clave) > 72 ? 'La contraseña es demasiado larga (máximo 72 caracteres)' : '';
    }

    // ---- Su cuenta y su sesión

    /** Devuelve true si la creó, o false si ya estaba y se le cambió la clave. */
    public function guardarCuenta($nombre, $clave) {
        $hash = password_hash($clave, PASSWORD_DEFAULT);
        $id = $this->consultar('por_nombre', ['username' => $nombre])->fetch(PDO::FETCH_ASSOC)['id'] ?? null;
        if (!$id) return (bool)$this->consultar('crear', ['username' => $nombre, 'hash' => $hash]);
        $this->ponerClave($id, $hash, '');
        return false;
    }

    public function existe($nombre) {
        return (bool)$this->consultar('por_nombre', ['username' => $nombre])->fetchColumn();
    }

    /** Devuelve el token, o los segundos que faltan para volver a intentar, o null si los datos no son correctos. */
    public function ingresar($nombre, $clave) {
        $intento = ['tenant_id' => self::INTENTOS, 'username' => $nombre, 'ip' => Sesion::ip()];
        $stmt = $this->db->prepare(SQLQueries::auth()['intento']);
        $stmt->execute($intento);
        if ($espera = (int)$stmt->fetchColumn()) return $espera;
        $cuenta = $this->consultar('por_nombre', ['username' => $nombre])->fetch(PDO::FETCH_ASSOC);
        $correcta = $cuenta ? password_verify($clave, $cuenta['password_hash']) : !password_hash('nadie', PASSWORD_DEFAULT); // demora lo mismo si la cuenta no existe
        if (!$cuenta || !$cuenta['activo'] || !$correcta) return null;
        $this->db->prepare(SQLQueries::auth()['intento_correcto'])->execute($intento);
        $token = Sesion::nuevoToken();
        $this->consultar('abrir', ['hash' => Sesion::hash($token), 'id' => $cuenta['id'], 'ip' => Sesion::ip()]);
        $this->cuenta = $cuenta;
        $this->anotar('ingresar');
        return $token;
    }

    /** Reconoce al superadmin de la petición. false si no hay sesión. */
    public function reconocer() {
        $token = $this->tokenDeSesion();
        $this->cuenta = $token === '' ? null : ($this->consultar('validar', ['hash' => Sesion::hash($token)])->fetch(PDO::FETCH_ASSOC) ?: null);
        return $this->cuenta !== null;
    }

    /** Lo mismo con un token de la API (api/superadmin-v1.php). Una sesión no sirve ahí, ni un token en la pantalla. */
    public function reconocerToken($autorizacion) {
        if (!preg_match('/^Bearer +(super_[a-f0-9]{64})$/iD', trim((string)$autorizacion), $m)) return false;
        $fila = $this->consultar('token_validar', ['hash' => Sesion::hash($m[1]), 'ip' => Sesion::ip()])->fetch(PDO::FETCH_ASSOC);
        if (!$fila) return false;
        $this->token = ['nombre' => $fila['token'], 'vence' => self::fecha($fila['expira'])];
        $this->cuenta = $fila;
        return true;
    }

    public function token() {
        return $this->token;
    }

    private function tokenDeSesion() {
        $token = $_SERVER['HTTP_X_SUPERADMIN_TOKEN'] ?? '';
        return preg_match('/^[a-f0-9]{64}$/D', $token) ? $token : '';
    }

    public function nombre() {
        return $this->cuenta['username'];
    }

    public function salir() {
        $this->consultar('cerrar', ['hash' => Sesion::hash($this->tokenDeSesion())]);
    }

    public function cambiarClave($actual, $nueva) {
        if (!is_string($actual) || !password_verify($actual, $this->cuenta['password_hash'])) throw new InvalidArgumentException('La contraseña actual no es correcta');
        if ($error = self::claveNoValida($nueva)) throw new InvalidArgumentException($error);
        $this->ponerClave($this->cuenta['id'], password_hash($nueva, PASSWORD_DEFAULT), Sesion::hash($this->tokenDeSesion()));
        $this->anotar('cambiar_clave');
    }

    /** Quien hubiera entrado con la anterior queda fuera: se cierran sus otras sesiones y se anulan sus tokens de la API. */
    private function ponerClave($id, $hash, $sesion) {
        $this->db->beginTransaction();
        $this->consultar('cambiar_clave', ['id' => $id, 'hash' => $hash]);
        $this->consultar('cerrar_todas', ['id' => $id, 'excepto' => $sesion]);
        $this->consultar('tokens_anular', ['id' => $id]);
        $this->db->commit();
    }

    // ---- Tokens de su API. Se crean y anulan solo con la sesión de la pantalla

    private static function fecha($f) {
        return $f === null ? null : (new DateTimeImmutable($f))->format('c');
    }

    public function tokens() {
        return array_map(function ($t) {
            foreach (['creado', 'expira', 'anulado', 'ultimo_uso'] as $c) $t[$c] = self::fecha($t[$c]);
            return ['id' => (int)$t['id'], 'vencido' => (bool)$t['vencido']] + $t;
        }, $this->consultar('tokens', ['id' => $this->cuenta['id']])->fetchAll(PDO::FETCH_ASSOC));
    }

    /** El token se entrega solo aquí; en la base queda su SHA-256. */
    public function crearToken(array $d) {
        $nombre = self::texto($d, 'nombre', 'el nombre', 50);
        if (!in_array($d['dias'] ?? null, self::DIAS, true)) throw new InvalidArgumentException('El plazo no es válido');
        $token = 'super_' . Sesion::nuevoToken();
        $this->db->beginTransaction();
        try {
            $expira = $this->consultar('token_crear', ['id' => $this->cuenta['id'], 'nombre' => $nombre, 'hash' => Sesion::hash($token), 'dias' => $d['dias']])->fetchColumn();
        } catch (PDOException $e) {
            $this->db->rollBack();
            if ($e->getCode() !== '23505') throw $e;
            throw new InvalidArgumentException('Ya hay un token con ese nombre. Primero hay que anularlo, o elegir otro');
        }
        $this->anotar('crear_token', null, ['nombre' => $nombre, 'dias' => $d['dias']]);
        $this->db->commit();
        return ['nombre' => $nombre, 'expira' => self::fecha($expira), 'token' => $token];
    }

    public function anularToken($id) {
        $nombre = is_int($id) ? $this->consultar('token_anular', ['token' => $id, 'id' => $this->cuenta['id']])->fetchColumn() : false;
        if ($nombre === false) throw new InvalidArgumentException('Ese token no existe, o ya estaba anulado');
        $this->anotar('anular_token', null, ['nombre' => $nombre]);
    }

    // ---- Tenants

    /** Todos, cada uno con sus usuarios ADMIN. */
    public function tenants() {
        $admins = [];
        foreach ($this->consultar('admins')->fetchAll(PDO::FETCH_ASSOC) as $u) {
            $admins[$u['tenant_id']][] = ['id' => (int)$u['id'], 'activo' => (bool)$u['activo']] + array_diff_key($u, ['tenant_id' => 1]);
        }
        return array_map(function ($t) use ($admins) {
            return ['codigo' => $t['codigo'], 'nombre' => $t['nombre'], 'nombreCorto' => $t['nombre_corto'], 'base' => $t['base'],
                'activo' => $t['activo'] === 'true', 'admins' => $admins[$t['id']] ?? []];
        }, $this->consultar('tenants')->fetchAll(PDO::FETCH_ASSOC));
    }

    private function tenant($codigo) {
        $t = is_string($codigo) ? $this->consultar('tenant', ['codigo' => $codigo])->fetch(PDO::FETCH_ASSOC) : null;
        if (!$t) throw new InvalidArgumentException('Ese tenant no existe');
        return $t;
    }

    public function guardarTenant(array $d) {
        $t = $this->tenant($d['tenant'] ?? null);
        $nombre = self::texto($d, 'nombre', 'el nombre', 100);
        $corto = self::texto($d, 'nombreCorto', 'el nombre corto', 20);
        $activo = $d['activo'] ?? null;
        if (!is_bool($activo)) throw new InvalidArgumentException('Falta decir si está activo');
        $this->db->beginTransaction();
        foreach (['tenant.nombre' => $nombre, 'branding.nombre' => $nombre, 'branding.nombreCorto' => $corto, 'tenant.activo' => $activo ? 'true' : 'false'] as $clave => $valor) {
            $this->consultar('poner_clave', ['tenant_id' => $t['id'], 'clave' => $clave, 'valor' => $valor]);
        }
        $this->anotar('modificar_tenant', $t['codigo'], ['antes' => ['nombre' => $t['nombre'], 'nombreCorto' => $t['nombre_corto'], 'activo' => $t['activo'] === 'true'],
            'despues' => ['nombre' => $nombre, 'nombreCorto' => $corto, 'activo' => $activo]]);
        $this->db->commit();
    }

    // ---- Usuarios ADMIN de un tenant

    /** Crea uno, o cambia el de "id". La contraseña es obligatoria solo al crear. */
    public function guardarAdmin(array $d) {
        $t = $this->tenant($d['tenant'] ?? null);
        $datos = self::persona($d);
        $clave = $d['password'] ?? '';
        $activo = $d['activo'] ?? true;
        if (!is_bool($activo)) throw new InvalidArgumentException('Falta decir si está activo');
        if (($clave !== '' || !isset($d['id'])) && ($error = self::claveNoValida($clave))) throw new InvalidArgumentException($error);

        $antes = null;
        if (isset($d['id'])) {
            $antes = is_int($d['id']) ? $this->consultar('admin', ['id' => $d['id'], 'tenant_id' => $t['id']])->fetch(PDO::FETCH_ASSOC) : null;
            if (!$antes) throw new InvalidArgumentException('Ese usuario ADMIN no existe');
            if ($clave !== '' && !$activo) throw new InvalidArgumentException('Para cambiarle la contraseña hay que activarlo');
        }
        $rol = $antes['rol_id'] ?? $this->consultar('rol_admin', ['tenant_id' => $t['id']])->fetchColumn();
        if (!$rol) throw new InvalidArgumentException('Ese tenant no tiene el rol ADMIN');

        $q = SQLQueries::usuarios();
        $fila = $datos + ['tenant_id' => $t['id'], 'rol_id' => $rol, 'activo' => $activo ? 'true' : 'false'];
        $this->db->beginTransaction();
        try {
            if ($antes) {
                $id = $d['id'];
                $this->db->prepare($q['actualizar'])->execute($fila + ['id' => $id]);
                if ($clave !== '') $this->db->prepare(SQLQueries::auth()['cambiar_password'])->execute(['id' => $id, 'tenant_id' => $t['id'], 'password_hash' => password_hash($clave, PASSWORD_DEFAULT)]);
                if ($clave !== '' || !$activo) Sesion::cerrarOtras($this->db, $id, $t['id']);
            } else {
                $stmt = $this->db->prepare($q['crear']);
                $stmt->execute($fila + ['password_hash' => password_hash($clave, PASSWORD_DEFAULT)]);
                $id = (int)$stmt->fetchColumn();
            }
        } catch (PDOException $e) {
            $this->db->rollBack();
            if ($e->getCode() !== '23505') throw $e;
            throw new InvalidArgumentException('Ya existe en ese tenant un usuario con ese ' . (strpos($e->getMessage(), 'email') !== false ? 'correo' : 'nombre de usuario'));
        }
        $despues = $datos + ['activo' => $activo, 'rol' => $antes['rol'] ?? 'ADMIN'];
        $evento = ['antes' => Auditoria::datosUsuario($antes ?: null), 'despues' => $despues + ($clave !== '' && $antes ? ['password' => 'modificada'] : [])];
        $this->anotar($antes ? 'modificar_admin' : 'crear_admin', $t['codigo'], $evento);
        $this->db->commit();
        $this->auditarEnTenant($t['codigo'], $evento + ['accion' => $antes ? 'modificar' : 'crear', 'modulo' => 'usuarios', 'registro_id' => $id, 'registro' => $datos['username']]);
        return $id;
    }

    /** Datos de una persona, revisados. También los usa el alta de un tenant. */
    public static function persona(array $d) {
        $usuario = self::texto($d, 'username', 'el usuario', 50);
        if (!preg_match('/^[\p{L}\p{N}][\p{L}\p{N}._@-]*$/Du', $usuario)) throw new InvalidArgumentException('El usuario lleva letras, números, puntos o guiones, sin espacios');
        $correo = self::texto($d, 'email', 'el correo', 100);
        if (!filter_var($correo, FILTER_VALIDATE_EMAIL)) throw new InvalidArgumentException('El correo no es válido');
        $telefono = trim(is_string($d['telefono'] ?? null) ? $d['telefono'] : '');
        if (mb_strlen($telefono) > 20) throw new InvalidArgumentException('El teléfono es demasiado largo');
        return ['username' => $usuario, 'nombre' => self::texto($d, 'nombre', 'el nombre', 100), 'apellido' => self::texto($d, 'apellido', 'el apellido', 100),
            'email' => $correo, 'telefono' => $telefono === '' ? null : $telefono];
    }

    public static function texto(array $d, $campo, $cual, $largo) {
        $valor = trim(is_string($d[$campo] ?? null) ? $d[$campo] : '');
        if ($valor === '') throw new InvalidArgumentException("Falta $cual");
        if (mb_strlen($valor) > $largo) throw new InvalidArgumentException("Es demasiado largo $cual (máximo $largo caracteres)");
        return $valor;
    }

    // ---- Registro

    public function anotar($accion, $tenant = null, array $detalle = []) {
        if ($this->token) $detalle['token'] = $this->token['nombre'];
        $this->consultar('anotar', ['superadmin' => $this->nombre(), 'accion' => $accion, 'tenant' => $tenant,
            'detalle' => $detalle ? json_encode($detalle, JSON_UNESCAPED_UNICODE) : null, 'ip' => Sesion::ip()]);
    }

    /** Para que los ADMIN del tenant vean en su auditoría lo que se hizo desde aquí. Un tenant inactivo no abre: queda solo en el registro. */
    private function auditarEnTenant($codigo, array $evento) {
        try {
            $tm = new TenantConnectionManager();
            $tm->initializeTenant($codigo);
            if (Auditoria::definicion($this->db, $tm->getTenantId()) === null) return;
            $datos = $tm->getDataConnection();
            $datos->prepare(SQLQueries::auditoria()['contexto'])->execute([json_encode(['usuario' => $this->nombre(), 'rol' => 'SUPERADMIN', 'origen' => $this->token ? 'API' : 'pantalla', 'ip' => Sesion::ip()], JSON_UNESCAPED_UNICODE)]);
            Auditoria::anotar($datos, $evento);
        } catch (Throwable $e) {
            error_log('Auditoría del superadmin: ' . $e->getMessage());
        }
    }
}
