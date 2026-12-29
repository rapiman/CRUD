<?php
require_once __DIR__ . '/Superadmin.php';
require_once __DIR__ . '/Campos.php';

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

    /** Archivos de ejemplo con los que se puede partir: ['veterinaria' => 'Veterinaria Patitas'] */
    public static function plantillas() {
        $salida = [];
        foreach (glob(self::PLANTILLAS . '/*.json') as $archivo) {
            $def = json_decode(file_get_contents($archivo), true);
            if (isset($def['tenant']['nombre'], $def['modulos'])) $salida[basename($archivo, '.json')] = $def['tenant']['nombre'];
        }
        return $salida;
    }

    /** $d: codigo, nombre, nombreCorto, admin (persona y password) y plantilla, o modulo y singular para partir con uno solo. Devuelve el código. */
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
        if (!$libre('SELECT 1 FROM pg_database WHERE datname = ?', $base) || !$libre("SELECT 1 FROM pg_get_keywords() WHERE catcode IN ('R', 'T') AND word = ?", $base)) {
            throw new ErrorAlta("El código $codigo no se puede usar, porque el servidor ya usa ese nombre; elegir otro");
        }
        $admin = is_array($d['admin'] ?? null) ? $d['admin'] : [];
        $persona = Superadmin::persona($admin);
        $clave = $admin['password'] ?? '';
        if ($error = Superadmin::claveNoValida($clave)) throw new ErrorAlta($error);
        $tenant = ['codigo' => $codigo, 'nombre' => Superadmin::texto($d, 'nombre', 'el nombre', 100), 'nombreCorto' => Superadmin::texto($d, 'nombreCorto', 'el nombre corto', 20), 'base' => $base];

        $plantilla = $d['plantilla'] ?? '';
        if ($plantilla !== '') {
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
            self::$clave = null;
        }
    }
}
