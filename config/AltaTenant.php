<?php
require_once __DIR__ . '/Superadmin.php';
require_once __DIR__ . '/Campos.php';
require_once __DIR__ . '/EsquemaBase.php';
require_once __DIR__ . '/ImportarBase.php';

/** Lo que falló al crear, escrito para la persona. */
class ErrorAlta extends InvalidArgumentException {}

/**
 * Crea un tenant desde la pantalla del superadmin con herramientas/crear_tenant.php, el mismo código que se usa por consola.
 * Lo que se arma aquí es una definición como la de un archivo JSON; otra forma de partir solo tiene que entregar la suya a crear().
 */
class AltaTenant {
    const PLANTILLAS = __DIR__ . '/../herramientas/ejemplos';

    public static $definicion; // las lee crear_tenant.php
    public static $clave;
    public static $usuario; // [usuario, contraseña] de PostgreSQL con que trabaja una base importada

    /** Archivos de ejemplo con los que se puede partir: ['veterinaria' => 'Veterinaria Patitas'] */
    public static function plantillas() {
        $salida = [];
        foreach (glob(self::PLANTILLAS . '/*.json') as $archivo) {
            $def = json_decode(file_get_contents($archivo), true);
            if (isset($def['tenant']['nombre'], $def['modulos'])) $salida[basename($archivo, '.json')] = $def['tenant']['nombre'];
        }
        return $salida;
    }

    /** Bases de este servidor con las que se puede crear un tenant: las que no usa otro tenant ni el sistema. */
    public static function bases(PDO $db) {
        return $db->query("SELECT datname FROM pg_database WHERE datname NOT IN ('postgres', 'template0', 'template1', " . $db->quote(DB_NAME) . ")
            AND has_database_privilege(datname, 'CONNECT') AND datname NOT LIKE 'importada\_%' AND datname NOT IN (SELECT valor FROM cfg_sistema WHERE clave = 'tenant.data_db_name') ORDER BY 1")->fetchAll(PDO::FETCH_COLUMN);
    }

    private static function conectar(PDO $db, $base, $directa = false) {
        $usuario = [DB_USER, DB_PASS];
        if (is_string($base) && preg_match(ImportarBase::NOMBRE, $base)) $usuario = self::$usuario = (new ImportarBase($db))->usuarioDeLista($base);
        elseif (!is_string($base) || !in_array($base, self::bases($db), true)) throw new ErrorAlta('Esa base de datos no existe, o ya la usa un tenant');
        $datos = new PDO(sprintf('pgsql:host=%s;port=%s;dbname=%s', DB_HOST, DB_PORT, $base), ...$usuario);
        $datos->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        // Para usarla directamente hay que poder cambiar sus tablas; para copiarla, leerlas
        $puede = $directa ? "pg_has_role(relowner, 'USAGE')" : "has_table_privilege(c.oid, 'SELECT')";
        if ($datos->query("SELECT 1 FROM pg_class c JOIN pg_namespace n ON n.oid = relnamespace WHERE relkind IN ('r', 'p') AND nspname NOT IN ('information_schema', 'pg_catalog', 'pg_toast')
            AND (NOT has_schema_privilege(n.oid, 'USAGE') OR NOT $puede) LIMIT 1")->fetchColumn()) {
            throw new ErrorAlta('El sistema no tiene permiso para ' . ($directa ? 'usar directamente' : 'leer') . ' esa base. Se le da en el servidor, con herramientas/sql/permitir_base.sql');
        }
        return $datos;
    }

    /** Lo que se muestra para elegir de una base: ['tablas' => EsquemaBase::tablas(), 'otras' => tablas en otros esquemas] */
    public static function tablas(PDO $db, $base) {
        $esquema = new EsquemaBase(self::conectar($db, $base));
        return ['tablas' => array_values($esquema->tablas()), 'otras' => $esquema->fueraDePublic()];
    }

    /** $o: base, modo (directa, copia o importada), datos (salvo en directa, si van los registros) y tablas elegidas. Devuelve lo que se agrega a la definición. */
    private static function desdeBase(PDO $db, array $o, $baseNueva) {
        $modo = $o['modo'] ?? null;
        if (!in_array($modo, ['directa', 'copia', 'importada'], true) || ($modo === 'importada') !== (bool)preg_match(ImportarBase::NOMBRE, is_string($o['base'] ?? null) ? $o['base'] : '')) throw new ErrorAlta('Falta elegir si la base se copia o se usa directamente');
        if (!is_array($o['tablas'] ?? null)) throw new ErrorAlta('Falta elegir las tablas');
        if ($modo !== 'directa' && !is_bool($o['datos'] ?? null)) throw new ErrorAlta('Falta decir si van los registros');
        $def = (new EsquemaBase(self::conectar($db, $o['base'] ?? null, $modo === 'directa')))->definicion($o['tablas']);
        return ['base' => $modo === 'directa' ? $o['base'] : $baseNueva, 'modulos' => $def['modulos'],
            'auditoria' => $modo !== 'directa' ? true : null, // anotar los cambios pondría triggers en las tablas del otro sistema
            'origen' => ['modo' => $modo, 'base' => $o['base'], 'datos' => $o['datos'] ?? true, 'soloConsulta' => $def['soloConsulta']]];
    }

    /** Crea el que pide un superadmin y lo deja en su registro. Devuelve el código. */
    public static function pedida(PDO $db, Superadmin $super, array $d) {
        $codigo = self::desdeFormulario($db, $d);
        $super->anotar('crear_tenant', $codigo, ['plantilla' => $d['plantilla'] ?? '', 'origen' => array_diff_key($d['origen'] ?? [], ['tablas' => 1]), 'admin' => $d['admin']['username']]);
        return $codigo;
    }

    /** $d: codigo, nombre, nombreCorto, admin (persona y password) y origen (ver desdeBase), plantilla, o modulo y singular para partir con uno solo. Devuelve el código. */
    public static function desdeFormulario(PDO $db, array $d) {
        $codigo = strtoupper(Superadmin::texto($d, 'codigo', 'el código', 40));
        if (!preg_match('/^[A-Z][A-Z0-9_]*$/D', $codigo)) throw new ErrorAlta('El código parte con una letra y lleva solo letras sin tilde, números y guion bajo');
        $base = strtolower($codigo);
        $libre = function ($sql, $valor) use ($db) {
            $stmt = $db->prepare($sql);
            $stmt->execute([$valor]);
            return !$stmt->fetchColumn();
        };
        if (!$libre("SELECT 1 FROM cfg_sistema WHERE clave = 'tenant.codigo' AND valor = ?", $codigo)) throw new ErrorAlta("Ya existe el tenant $codigo");
        $directa = is_array($d['origen'] ?? null) && ($d['origen']['modo'] ?? null) === 'directa'; // no crea ninguna base
        if (!$directa && (!$libre('SELECT 1 FROM pg_database WHERE datname = ?', $base) || (($d['origen']['modo'] ?? null) === 'importada' && !$libre('SELECT 1 FROM pg_roles WHERE rolname = ?', $base)) || !$libre("SELECT 1 FROM pg_get_keywords() WHERE catcode IN ('R', 'T') AND word = ?", $base))) {
            throw new ErrorAlta("El código $codigo no se puede usar, porque el servidor ya usa ese nombre; elegir otro");
        }
        $admin = is_array($d['admin'] ?? null) ? $d['admin'] : [];
        $persona = Superadmin::persona($admin);
        $clave = $admin['password'] ?? '';
        if ($error = Superadmin::claveNoValida($clave)) throw new ErrorAlta($error);
        $tenant = ['codigo' => $codigo, 'nombre' => Superadmin::texto($d, 'nombre', 'el nombre', 100), 'nombreCorto' => Superadmin::texto($d, 'nombreCorto', 'el nombre corto', 20), 'base' => $base];

        $plantilla = $d['plantilla'] ?? '';
        if (isset($d['origen'])) {
            if (!is_array($d['origen'])) throw new ErrorAlta('Datos no válidos');
            $def = self::desdeBase($db, $d['origen'], $base);
            $def['tenant'] = ['base' => $def['base']] + $tenant;
            unset($def['base']);
        } elseif ($plantilla !== '') {
            if (!is_string($plantilla) || !isset(self::plantillas()[$plantilla])) throw new ErrorAlta('Esa plantilla no existe');
            $def = json_decode(file_get_contents(self::PLANTILLAS . "/$plantilla.json"), true);
            unset($def['avisos'], $def['tenant']['slogan']); // sin correos hasta que alguien los configure
            $def['tenant'] = $tenant + $def['tenant'];
        } else {
            $plural = Diseno::nombreValido($d['modulo'] ?? null, 'El nombre del primer módulo');
            $modulo = Campos::identificador($db, $plural);
            if (in_array($modulo, Campos::PANTALLAS, true)) throw new ErrorAlta('Ese nombre de módulo lo usa el sistema; elegir otro');
            $def = ['tenant' => $tenant, 'auditoria' => true, 'modulos' => [$modulo => ['plural' => $plural, 'singular' => Diseno::nombreValido($d['singular'] ?? null, 'El nombre de un registro'),
                'campos' => [['nombre' => 'nombre', 'etiqueta' => 'Nombre', 'requerido' => true]]]]];
        }
        self::crear(['usuario' => $persona] + $def, $clave);
        if (($def['origen']['modo'] ?? '') === 'importada') ImportarBase::entregar($def['origen']['base']);
        return $codigo;
    }

    /** Crea todo o nada: si algo falla, la base nueva se elimina y la configuración queda como estaba. */
    public static function crear(array $definicion, $clave) {
        self::$definicion = $definicion;
        self::$clave = $clave;
        $argv = ['crear_tenant.php', self::PLANTILLAS . '/pantalla.json', '--aplicar']; // el archivo no existe: solo dice de qué carpeta salen los "sql"
        set_time_limit(180);
        ignore_user_abort(true);
        ob_start();
        try {
            require __DIR__ . '/../herramientas/crear_tenant.php';
        } finally {
            ob_end_clean();
            self::$clave = self::$usuario = null;
        }
    }
}
