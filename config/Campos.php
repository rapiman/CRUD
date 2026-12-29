<?php
require_once __DIR__ . '/Diseno.php';
require_once __DIR__ . '/Validar.php';
require_once __DIR__ . '/Formula.php';

/**
 * Agregar, eliminar y cambiar el tipo de los campos de un módulo desde su diseño (api/diseno.php).
 * A diferencia del diseño, esto cambia la tabla del módulo. Por eso solo se permite si el tenant tiene sistema.basePropia = true,
 * que herramientas/crear_tenant.php deja en las bases que crea, o si el módulo usa los SP genéricos (cfg_modulos.sp). En lo demás no se cambia nada.
 *   - Se elimina solo un campo sin datos y que nada usa; si no, se informa dónde se usa y queda la opción de ocultarlo.
 *   - Una opción de una lista que está en uso deja de ofrecerse, pero los registros que la tienen la conservan.
 *   - Se cambia el tipo, o se pasa a lista de otro módulo, solo si todos los datos se pueden convertir; si no, se informa cuáles no y todo queda igual.
 *   - Un módulo puede tener un código, para que en las listas de los demás se vea como "código - nombre".
 * Una lista siempre toma los registros de otro módulo. Si no existe, se crea aquí como un módulo simple con código y descripción.
 * Un campo para marcar varios registros de otro módulo, o una tabla de filas propia, se guarda en otra tabla: {módulo}_{campo}, como en crear_tenant.php.
 * Las columnas de una tabla de filas son los campos de esa tabla: se cambian con esta misma clase, indicando el módulo del que son.
 * Un campo calculado (tipo "calculado") queda como solo_lectura con su fórmula en options, y la base lo calcula (config/Formula.php).
 * Los métodos se llaman con una transacción abierta en las dos bases.
 */
class Campos {
    // tipo del formulario => tipo de la columna
    const TIPOS = [
        'text' => 'varchar(255)', 'email' => 'varchar(255)', 'tel' => 'varchar(50)',
        'textarea' => 'text', 'number' => 'numeric', 'checkbox' => 'boolean',
        'date' => 'date', 'time' => 'time', 'datetime' => 'timestamp',
        'select' => 'varchar(100)', 'file' => 'varchar(500)',
        'ubicacion' => 'varchar(50)', // "latitud,longitud"
    ];
    const EN_FILAS = ['text', 'textarea', 'number', 'date', 'time', 'checkbox', 'select', 'email', 'tel']; // los que sabe mostrar js/relation-1n-editor.js
    const EN_TABLA = ['varios' => 'relation-mm', 'filas' => 'relation-1n'];
    // js/modales.js (debeExcluirCampo) no envía estos campos al editar
    const EXCLUIDOS = ['productos' => ['stock_actual', 'stock_minimo'], 'tipos_documento' => ['correlativo_actual']];
    const LARGOS = ['text' => 255, 'email' => 255, 'tel' => 50, 'select' => 100, 'ubicacion' => 50];
    const TEXTOS = ['text', 'textarea', 'email', 'tel', 'select'];
    // El sistema usa estos nombres o les da un formato propio en el listado (js/app.js)
    const RESERVADOS = ['id', 'created_at', 'updated_at', 'operate', 'activo', 'activa', 'es_activo', 'tiene_iva', 'rol', 'es_principal',
        'modulo', 'requiere_cliente', 'requiere_referencia', 'formula', 'categorias', 'icono', 'imagen'];

    // Códigos que js/app.js (cargarModuloMenu) y la auditoría usan para otra cosa
    const PANTALLAS = ['usuarios', 'perfil_usuario', 'roles', 'panel', 'modulos', 'diseno', 'acceso_ia'];

    private $config;
    private $datos;
    private $tenantId;
    private $codigo;
    private $sistema;
    private $modulo;
    private $padre;

    /** $sistema: la configuración sin diseño (Diseno::sinDiseno). $codigo debe existir en ella. $padre: si $codigo son las filas de un campo, el módulo que lo tiene. */
    public function __construct(PDO $config, PDO $datos, $tenantId, $codigo, array $sistema, $padre = null) {
        $this->config = $config;
        $this->datos = $datos;
        $this->tenantId = $tenantId;
        $this->codigo = $codigo;
        $this->sistema = $sistema;
        $this->modulo = $sistema['modulos'][$codigo];
        foreach (['columnasFormulario', 'columnasTablas'] as $x) $this->modulo[$x] = ($this->modulo[$x] ?? null) ?: [];
        $this->padre = $padre;
    }

    /** $sp: cfg_modulos.sp del módulo, vacío si guarda con sus propias consultas. Sin él, si se pueden crear módulos. */
    public static function permitido(array $sistema, $sp = '') {
        $propia = $sistema['sistema']['basePropia'] ?? '';
        return $propia === 'true' || ($propia !== 'false' && (string)$sp !== ''); // 'false' lo pone crear_tenant.php en la base de otro sistema
    }

    /** Con una llave que no es un id numerado (sistema.llaves), "id_valor" es la columna id. */
    private function esLlave($clave) {
        return isset($this->modulo['llave']) && ($clave === 'id_valor' || in_array($clave, $this->modulo['llave'], true));
    }

    private function exigirNumerado() {
        if (isset($this->modulo['llave'])) throw new InvalidArgumentException('Este módulo no lo admite, porque su tabla no se identifica con un ID numerado');
    }

    /** Si otro proceso tiene ocupada la tabla, se avisa en vez de dejar a todos esperando. */
    public function reservar() {
        $this->datos->exec("SET LOCAL lock_timeout = '5s'");
        $this->datos->exec("LOCK TABLE \"{$this->codigo}\" IN ACCESS EXCLUSIVE MODE");
    }

    // ---------------------------------------------------------------- Agregar

    /** $campo: nombre, tipo, enListado y, si es una lista, relacion (código del otro módulo) o lista (nombre y filas de la que se crea). "pestana" es opcional. Devuelve la clave creada. */
    public function agregar(array $campo) {
        $etiqueta = Diseno::nombreValido($campo['nombre'] ?? null, 'El nombre');
        $tipo = $campo['tipo'] ?? null;
        if (is_string($tipo) && isset(self::EN_TABLA[$tipo]) && $this->padre === null) return $this->agregarTabla($tipo, $etiqueta, $campo);
        if ($tipo === 'calculado') return $this->agregarCalculado($etiqueta, $campo);
        if ($this->padre !== null && !in_array($tipo, self::EN_FILAS, true)) throw new InvalidArgumentException('Una columna no puede ser de ese tipo');
        $relacion = $opciones = null;
        if ($tipo === 'select') {
            list($relacion, $opciones) = $this->destino($campo);
        } elseif (!is_string($tipo) || !isset(self::TIPOS[$tipo])) {
            throw new InvalidArgumentException('El tipo del campo no es válido');
        }

        $clave = $this->claveLibre($etiqueta, $tipo, $relacion !== null ? $opciones['campoNombre'] : null);
        $columna = $relacion !== null ? "integer REFERENCES \"$relacion\"(id)" : self::TIPOS[$tipo] . ($tipo === 'checkbox' ? ' NOT NULL DEFAULT false' : '');
        $this->datos->exec("ALTER TABLE \"{$this->codigo}\" ADD COLUMN \"$clave\" $columna");

        $this->anotarCampo($campo, $clave, $etiqueta, $tipo, $opciones, self::validaciones($tipo));
        return $clave;
    }

    /** Lo que la configuración dice de un campo nuevo que ya tiene su columna. */
    private function anotarCampo(array $campo, $clave, $etiqueta, $tipo, $opciones, $validaciones) {
        $comun = ['tenant_id' => $this->tenantId, 'codigo' => $this->codigo];
        $this->consultar($this->config, 'campos', 'agregar_formulario', $comun + ['nombre' => $clave, 'label' => $etiqueta, 'tipo' => $tipo,
            'opciones' => $opciones === null ? null : json_encode($opciones, JSON_UNESCAPED_UNICODE), 'validaciones' => $validaciones, 'ancho' => $tipo === 'textarea' ? 1 : 2]);
        if (($campo['enListado'] ?? false) === true) {
            $this->consultar($this->config, 'campos', 'correr_acciones', $comun);
            $this->consultar($this->config, 'campos', 'agregar_columna', $comun + ['title' => $etiqueta, 'align' => self::alineacion(isset($opciones['formula']) ? 'number' : $tipo),
                'field' => Diseno::columnaDe(['name' => $clave, 'type' => $tipo, 'options' => $opciones])]);
        }
        $this->aPestana($campo['pestana'] ?? null, $clave);
    }

    // ---------------------------------------------------------------- Campo calculado

    /** Los campos de número que puede usar una fórmula: [nombre => etiqueta]. Otro calculado no, porque la base no lo permite. */
    private function numeros() {
        return array_column(array_filter($this->modulo['columnasFormulario'], function ($c) { return $c['type'] === 'number'; }), 'label', 'name');
    }

    private function agregarCalculado($etiqueta, array $campo) {
        $formula = new Formula($campo['formula'] ?? null, $this->numeros());
        $sql = $formula->sql();
        $clave = $this->claveLibre($etiqueta, 'number', null);
        $this->datos->exec("ALTER TABLE \"{$this->codigo}\" ADD COLUMN \"$clave\" numeric GENERATED ALWAYS AS ($sql) STORED");
        $this->anotarCampo($campo, $clave, $etiqueta, 'solo_lectura', ['formula' => $formula->texto()], json_encode((object)self::formato($campo)));
        return $clave;
    }

    /** Cambia la fórmula o el formato de un campo calculado. Devuelve cómo era. */
    public function cambiarFormula($clave, array $r) {
        $campo = $this->campo($clave);
        if (!isset($campo['options']['formula'])) throw new InvalidArgumentException("{$campo['label']} no es un campo calculado");
        $formula = new Formula($r['formula'] ?? null, $this->numeros());
        $sql = $formula->sql();
        if ($formula->texto() !== $campo['options']['formula']) {
            $tabla = "ALTER TABLE \"{$this->codigo}\"";
            $this->datos->exec("$tabla DROP COLUMN \"$clave\"");
            $this->datos->exec("$tabla ADD COLUMN \"$clave\" numeric GENERATED ALWAYS AS ($sql) STORED");
        }
        $this->consultar($this->config, 'campos', 'formula', ['tenant_id' => $this->tenantId, 'codigo' => $this->codigo, 'nombre' => $clave,
            'opciones' => json_encode(['formula' => $formula->texto()], JSON_UNESCAPED_UNICODE), 'validaciones' => json_encode((object)self::formato($r))]);
        return $campo;
    }

    /** Cómo se muestra un número: formato "dinero" y cuántos decimales. Lo que viene vacío queda como está escrito. */
    private static function formato(array $r) {
        $salida = [];
        if (($r['formato'] ?? '') !== '') {
            if ($r['formato'] !== 'dinero') throw new InvalidArgumentException('El formato no es válido');
            $salida['formato'] = 'dinero';
        }
        if (($r['decimales'] ?? '') !== '') {
            if (!in_array((string)$r['decimales'], ['0', '1', '2', '3', '4'], true)) throw new InvalidArgumentException('Los decimales van de 0 a 4');
            $salida['decimales'] = (int)$r['decimales'];
        }
        return $salida;
    }

    private function aPestana($pestana, $clave) {
        if (!is_string($pestana)) return;
        $this->cambiarFicha(function (array $p) use ($pestana, $clave) {
            if (isset($p['campos']) && $p['nombre'] === $pestana) $p['campos'][] = $clave;
            return $p;
        });
    }

    /**
     * Un campo que se guarda en su propia tabla. "varios": relacion o lista, igual que una lista, pero se marcan los que se quiera.
     * "filas": singular (cómo se llama una fila) y columnas (sus nombres; parten como texto). Devuelve la clave creada.
     */
    private function agregarTabla($tipo, $etiqueta, array $campo) {
        $this->exigirNumerado();
        $comun = ['tenant_id' => $this->tenantId, 'codigo' => $this->codigo];
        $propios = json_decode((string)($this->consultar($this->config, 'diseno', 'modulos', ['tenant_id' => $this->tenantId])->fetchAll(PDO::FETCH_KEY_PAIR)[$this->codigo] ?? ''), true) ?: [];
        if (isset($propios['crear']) || isset($propios['actualizar'])) throw new InvalidArgumentException('Este módulo se guarda con un procedimiento propio de la base de datos, que no conoce esta clase de campo');
        $varios = $tipo === 'varios';
        $clave = $this->claveLibre($etiqueta, $tipo, null);
        $tabla = "{$this->codigo}_$clave";
        $fk = "{$this->codigo}_id";
        $padre = "\"$fk\" integer NOT NULL REFERENCES \"{$this->codigo}\"(id) ON DELETE CASCADE";
        if ($varios) {
            list($relacion, $opciones) = $this->destino($campo);
            $plural = isset($campo['lista']) ? Diseno::nombreValido($campo['lista']['nombre'], 'El nombre de la lista') : $this->sistema['modulos'][$relacion]['plural'];
            $opciones += ['nombreSingular' => $this->sistema['modulos'][$relacion]['singular'] ?? $plural, 'nombrePlural' => $plural];
            $this->datos->exec("CREATE TABLE \"$tabla\" ($padre, relacionado_id integer NOT NULL REFERENCES \"$relacion\"(id), PRIMARY KEY (\"$fk\", relacionado_id))");
            $this->consultar($this->config, 'campos', 'relacion_mm', $comun + ['nombre' => $clave, 'tabla' => $tabla, 'fk' => $fk, 'relacion' => $relacion, 'label' => $etiqueta]);
        } else {
            $singular = Diseno::nombreValido($campo['singular'] ?? null, 'Cómo se llama una fila');
            $columnas = array_values(array_filter(array_map(function ($c) { return is_string($c) ? trim($c) : ''; }, is_array($campo['columnas'] ?? null) ? $campo['columnas'] : []), 'strlen'));
            if (!$columnas || count($columnas) > 20) throw new InvalidArgumentException('La tabla necesita entre 1 y 20 columnas');
            if (count(array_unique(array_map('mb_strtolower', $columnas))) < count($columnas)) throw new InvalidArgumentException('Hay columnas con el mismo nombre');
            $opciones = ['tabla' => $tabla, 'campoFK' => $fk, 'moduloHijo' => $tabla];
            $this->datos->exec("CREATE TABLE \"$tabla\" (id serial PRIMARY KEY, $padre, activo boolean NOT NULL DEFAULT true)");
            $this->datos->exec("CREATE INDEX ON \"$tabla\" (\"$fk\")");
            $this->consultar($this->config, 'campos', 'crear_modulo', ['tenant_id' => $this->tenantId, 'codigo' => $tabla, 'nombre' => $etiqueta, 'singular' => $singular, 'genero' => 'M', 'icono' => 'bi bi-table',
                'tab' => str_replace('_', '-', $tabla), 'tabla' => 'tabla' . str_replace('_', '', ucwords($tabla, '_'))]);
            $this->consultar($this->config, 'campos', 'relacion_1n', $comun + ['nombre' => $clave, 'tabla' => $tabla, 'fk' => $fk]);
            $filas = new self($this->config, $this->datos, $this->tenantId, $tabla, Diseno::sinDiseno($this->config, $this->tenantId), $this->codigo);
            foreach ($columnas as $c) $filas->agregar(['nombre' => $c, 'tipo' => 'text']);
            $filas->alinearFilas();
        }
        if (($this->sistema['sistema']['auditoria'] ?? '') === 'true') $this->datos->prepare('SELECT sp_auditoria_activar(?, ?, ?)')->execute([$tabla, $this->codigo, $clave]);
        if ($estados = $this->definicion('estados')[$this->codigo] ?? null) { // un registro bloqueado tampoco cambia aquí
            $def = $this->datos->quote(json_encode(array_diff_key($estados, ['cambios' => 1]), JSON_UNESCAPED_UNICODE));
            $this->datos->exec("CREATE TRIGGER sis_estados BEFORE INSERT OR UPDATE OR DELETE ON \"$tabla\" FOR EACH ROW EXECUTE FUNCTION sis_estados_revisar_hijas('{$this->codigo}', $def, '$fk')");
        }
        $this->consultar($this->config, 'campos', 'agregar_formulario', $comun + ['nombre' => $clave, 'label' => $etiqueta, 'tipo' => self::EN_TABLA[$tipo], 'opciones' => json_encode($opciones, JSON_UNESCAPED_UNICODE), 'validaciones' => null, 'ancho' => 1]);
        if ($varios && ($campo['enListado'] ?? false) === true) {
            $this->consultar($this->config, 'campos', 'correr_acciones', $comun);
            $this->consultar($this->config, 'campos', 'agregar_columna', $comun + ['title' => $etiqueta, 'align' => 'left', 'field' => $clave]);
        }
        $this->aPestana($campo['pestana'] ?? null, $clave);
        return $clave;
    }

    // ---------------------------------------------------------------- Columnas de una tabla de filas

    /** Al leer las filas se piden solo estas columnas. Se llama después de cada cambio. */
    public function alinearFilas() {
        $campos = Diseno::sinDiseno($this->config, $this->tenantId)['modulos'][$this->codigo]['columnasFormulario'] ?? [];
        $this->consultar($this->config, 'campos', 'columnas_1n', ['tenant_id' => $this->tenantId, 'codigo' => $this->codigo, 'campos' => '{' . implode(',', array_merge(['id'], array_column($campos, 'name'))) . '}']);
    }

    /** $r: nombre y obligatorio, o paso (-1 o 1) para cambiarla de lugar. Las filas que ya están no se tocan. Devuelve cuántas no tienen ese dato, si queda obligatoria. */
    public function columna($clave, array $r) {
        $campo = $this->campo($clave);
        $comun = ['tenant_id' => $this->tenantId, 'codigo' => $this->codigo];
        if (isset($r['paso'])) {
            $orden = array_column($this->modulo['columnasFormulario'], 'name');
            $i = array_search($clave, $orden, true);
            $j = $i + ($r['paso'] === -1 ? -1 : 1);
            if (!isset($orden[$j])) throw new InvalidArgumentException('La columna ya está en ese extremo');
            list($orden[$i], $orden[$j]) = [$orden[$j], $orden[$i]];
            foreach ($orden as $n => $nombre) $this->consultar($this->config, 'campos', 'ordenar_formulario', $comun + ['nombre' => $nombre, 'orden' => $n + 1]);
            return 0;
        }
        $etiqueta = Diseno::nombreValido($r['nombre'] ?? null, 'El nombre');
        foreach ($this->modulo['columnasFormulario'] as $c) if ($c['name'] !== $clave && mb_strtolower($c['label']) === mb_strtolower($etiqueta)) throw new InvalidArgumentException('Ya hay una columna con ese nombre');
        $calculado = isset($campo['options']['formula']);
        $obligatorio = ($r['obligatorio'] ?? null) === true && $campo['type'] !== 'checkbox' && !$calculado;
        if (!$obligatorio && $campo['type'] !== 'checkbox' && !$calculado) $this->datos->exec("ALTER TABLE \"{$this->codigo}\" ALTER COLUMN \"$clave\" DROP NOT NULL");
        $this->consultar($this->config, 'campos', 'cambiar_columna_fila', $comun + ['nombre' => $clave, 'label' => $etiqueta, 'requerido' => $obligatorio ? 'true' : 'false']);
        return $obligatorio ? (int)$this->datos->query("SELECT count(*) FROM \"{$this->codigo}\" WHERE COALESCE(\"$clave\"::text, '') = ''")->fetchColumn() : 0;
    }

    /** Campo por el que se reconoce un registro de otro módulo. */
    private function nombreDe($modulo) {
        if (in_array('nombre', $this->columnasDe($modulo), true)) return 'nombre'; // en una lista creada aquí es "código - descripción"
        $campos = array_column($this->sistema['modulos'][$modulo]['columnasFormulario'], 'type', 'name');
        foreach (['text', 'email', 'tel', 'date', 'datetime', 'number'] as $tipo) {
            $nombre = array_search($tipo, $campos, true);
            if ($nombre !== false) return $nombre;
        }
        throw new InvalidArgumentException('Ese módulo no tiene un campo de texto, fecha o número para reconocer sus registros');
    }

    /** Nombre de la columna a partir del que escribió la persona: "Fecha de alta" => fecha_de_alta */
    private function claveLibre($etiqueta, $tipo, $mostrar) {
        $base = self::identificador($this->config, $etiqueta);
        if ($tipo !== 'number') $base = str_replace('precio', 'valor', $base); // el listado muestra como dinero lo que se llame precio

        $usados = array_merge($this->columnasDe($this->codigo), self::EXCLUIDOS[$this->codigo] ?? [],
            array_column($this->modulo['columnasFormulario'], 'name'), array_column($this->modulo['columnasTablas'], 'field'));
        foreach ($this->modulo['columnasFormulario'] as $c) $usados[] = Diseno::columnaDe($c);
        for ($n = 1; ; $n++) {
            $intento = $n === 1 ? $base : "{$base}_$n";
            $clave = $mostrar === null ? $intento : "{$intento}_id";
            if (!in_array($clave, $usados, true) && ($mostrar === null || !in_array("{$intento}_$mostrar", $usados, true))
                && !$this->columnasDe("{$this->codigo}_$clave")) return $clave; // ese nombre es el de una lista de filas del módulo
        }
    }

    public static function identificador(PDO $config, $etiqueta) {
        $base = strtr(mb_strtolower($etiqueta, 'UTF-8'), ['á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u', 'ü' => 'u', 'ñ' => 'n']);
        $base = trim(preg_replace('/[^a-z0-9]+/', '_', $base), '_');
        if (!preg_match('/^[a-z]/', $base)) $base = rtrim("campo_$base", '_');
        $base = rtrim(substr($base, 0, 30), '_');
        $reservadas = $config->query("SELECT word FROM pg_get_keywords() WHERE catcode IN ('R', 'T')")->fetchAll(PDO::FETCH_COLUMN);
        return in_array($base, array_merge(self::RESERVADOS, $reservadas), true) ? "campo_$base" : $base;
    }

    /** Nombre de tabla y código para un módulo nuevo, a partir del que escribió la persona. Se rechaza si ya hay un módulo que se llama igual. */
    public static function codigoLibre(PDO $config, PDO $datos, $tenantId, array $sistema, $nombre) {
        foreach ($sistema['modulos'] as $m) {
            if (mb_strtolower($m['plural']) === mb_strtolower($nombre)) throw new InvalidArgumentException("Ya existe el módulo {$m['plural']}");
        }
        $base = self::identificador($config, $nombre);
        $existe = $datos->prepare('SELECT to_regclass(?) IS NOT NULL');
        $usado = $config->prepare(SQLQueries::campos()['modulo_existe']);
        for ($n = 1; ; $n++) {
            $codigo = $n === 1 ? $base : "{$base}_$n";
            $existe->execute(["public.$codigo"]);
            $usado->execute(['tenant_id' => $tenantId, 'codigo' => $codigo]);
            if (!filter_var($existe->fetchColumn(), FILTER_VALIDATE_BOOLEAN) && !in_array($codigo, self::PANTALLAS, true) && !$usado->fetchColumn()) return $codigo;
        }
    }

    /**
     * Lista nueva: un módulo con código y descripción, en el grupo Listas del menú. $lista: nombre, y filas [[código, descripción], ...].
     * Pueden verla los roles que ven este módulo, para que les cargue; crear y editar se dan en la pantalla Roles. Devuelve el código del módulo.
     */
    private function crearLista(array $lista) {
        $nombre = Diseno::nombreValido($lista['nombre'] ?? null, 'El nombre de la lista');
        $filas = is_array($lista['filas'] ?? null) ? array_values($lista['filas']) : [];
        if (count($filas) > 500) throw new InvalidArgumentException('Se pueden escribir hasta 500 filas. El resto se puede importar desde Excel');
        $vistos = [];
        foreach ($filas as $i => $f) {
            $c = is_string($f[0] ?? null) ? trim($f[0]) : '';
            $d = is_string($f[1] ?? null) ? trim($f[1]) : '';
            if ($c === '' || $d === '' || mb_strlen($c) > 50 || mb_strlen($d) > 255) throw new InvalidArgumentException('Fila ' . ($i + 1) . ' de la lista: lleva un código de hasta 50 caracteres y una descripción de hasta 255');
            if (isset($vistos[$c])) throw new InvalidArgumentException("El código $c está repetido en la lista");
            $vistos[$c] = true;
            $filas[$i] = [$c, $d];
        }

        $codigo = self::codigoLibre($this->config, $this->datos, $this->tenantId, $this->sistema, $nombre);
        $this->datos->exec("CREATE TABLE \"$codigo\" (id serial PRIMARY KEY, codigo varchar(50) NOT NULL UNIQUE, descripcion varchar(255) NOT NULL,
            nombre text GENERATED ALWAYS AS (codigo || ' - ' || descripcion) STORED,
            created_at timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP, updated_at timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP)");
        $poner = $this->datos->prepare("INSERT INTO \"$codigo\" (codigo, descripcion) VALUES (?, ?)");
        foreach ($filas as $f) $poner->execute($f);
        if (($this->sistema['sistema']['auditoria'] ?? '') === 'true') {
            $this->datos->prepare('SELECT sp_auditoria_activar(?, ?)')->execute([$codigo, $codigo]);
        }

        $comun = ['tenant_id' => $this->tenantId, 'codigo' => $codigo];
        $this->consultar($this->config, 'campos', 'crear_modulo', $comun + ['nombre' => $nombre, 'singular' => $nombre, 'genero' => 'M', 'icono' => 'bi bi-list-ul', 'tab' => str_replace('_', '-', $codigo), 'tabla' => 'tabla' . str_replace('_', '', ucwords($codigo, '_'))]);
        $this->consultar($this->config, 'campos', 'botones', $comun);
        $this->consultar($this->config, 'campos', 'columna_fija', $comun + ['field' => 'id', 'title' => 'ID', 'ancho' => 80, 'orden' => 1, 'ordenable' => 'true']);
        foreach (['codigo' => 'Código', 'descripcion' => 'Descripción'] as $campo => $etiqueta) {
            $this->consultar($this->config, 'campos', 'agregar_formulario', $comun + ['nombre' => $campo, 'label' => $etiqueta, 'tipo' => 'text', 'opciones' => null, 'validaciones' => null, 'ancho' => 2]);
            $this->consultar($this->config, 'campos', 'agregar_columna', $comun + ['title' => $etiqueta, 'align' => 'left', 'field' => $campo]);
        }
        $this->consultar($this->config, 'campos', 'exigir', $comun);
        $this->consultar($this->config, 'campos', 'columna_fija', $comun + ['field' => 'operate', 'title' => 'Acciones', 'ancho' => 120, 'orden' => 4, 'ordenable' => 'false']);
        $this->consultar($this->config, 'campos', 'grupo_listas', ['tenant_id' => $this->tenantId]);
        $this->consultar($this->config, 'campos', 'al_menu', $comun + ['grupo' => 'grupo_listas']);
        $this->consultar($this->config, 'campos', 'permiso_ver', ['tenant_id' => $this->tenantId, 'codigo' => $codigo, 'origen' => $this->padre ?? $this->codigo]);
        return $codigo;
    }

    private function columnasDe($tabla) {
        return $this->consultar($this->datos, 'filtros', 'tipos', ['tabla' => $tabla])->fetchAll(PDO::FETCH_COLUMN);
    }

    /** Textos escritos por la persona. Los que ya estaban conservan su valor guardado. */
    private function opciones($textos, array $actuales) {
        $valores = array_column($actuales, 'value', 'text');
        $salida = [];
        foreach (is_array($textos) ? $textos : [] as $t) {
            $t = is_string($t) ? trim(preg_replace('/\s+/u', ' ', $t)) : '';
            if ($t === '') continue;
            if (mb_strlen($t) > self::LARGOS['select'] || preg_match('/[<>"]/', $t)) throw new InvalidArgumentException('Cada opción admite hasta 100 caracteres, sin < > ni comillas');
            $salida[$t] = ['value' => (string)($valores[$t] ?? $t), 'text' => $t];
        }
        if (!$salida || count($salida) > 200) throw new InvalidArgumentException('La lista necesita entre 1 y 200 opciones');
        return array_values($salida);
    }

    /** Opciones que se quitan de la lista pero que algún registro tiene: se conservan sin ofrecerlas, y así ese registro no pierde su dato. */
    private function retiradas($clave, array $opciones, array $antes) {
        $textos = array_column($antes, 'text', 'value');
        $salida = [];
        foreach ($this->datos->query("SELECT DISTINCT \"$clave\" FROM \"{$this->codigo}\" WHERE \"$clave\" <> '' ORDER BY 1")->fetchAll(PDO::FETCH_COLUMN) as $v) {
            if (!in_array($v, array_column($opciones, 'value'), true)) $salida[] = ['value' => $v, 'text' => (string)($textos[$v] ?? $v), 'inactiva' => true];
        }
        return $salida;
    }

    private static function validaciones($tipo) {
        return $tipo === 'number' ? '{"step":"any"}' : null;
    }

    private static function alineacion($tipo) {
        return $tipo === 'number' ? 'right' : 'left';
    }

    // ---------------------------------------------------------------- Dónde se usa

    /**
     * Lo que impide eliminar un campo, o cambiar su tipo si $porTipo, en frases para la persona. Vacío si nada lo impide.
     * Al cambiar el tipo no importan los datos, que se revisan al convertir, ni lo que solo muestra el campo como texto.
     * Con $porTipo = 'lista' el campo además cambia de nombre en la base, así que importa quién lo muestra.
     */
    public function usos($clave, $porTipo = false) {
        $campo = $this->campo($clave, !$porTipo);
        $aparte = in_array($campo['type'], self::EN_TABLA, true);
        $columna = Diseno::columnaDe($campo);
        $es = function ($x) use ($clave, $columna) { return $x === $clave || $x === $columna; };
        $usos = [];
        if ($this->esLlave($clave)) return ['Identifica a cada registro'];
        foreach ($this->sistema['modulos'] as $m) foreach ($m['columnasFormulario'] ?? [] as $c) if (($c['options']['modulo'] ?? null) === $this->codigo && ($c['options']['campoId'] ?? 'id') === $clave) $usos[] = "Lo usa {$c['label']} de {$m['plural']}";

        if (!$porTipo && isset($campo['options']['formula'])) $n = 0; // sus datos salen de otros campos
        elseif (!$porTipo) {
            $con = $campo['type'] === 'checkbox' ? "\"$clave\"" : "\"$clave\"::text <> ''";
            $n = (int)$this->datos->query($aparte ? "SELECT count(DISTINCT \"{$this->codigo}_id\") FROM \"{$this->codigo}_$clave\"" : "SELECT count(*) FROM \"{$this->codigo}\" WHERE $con")->fetchColumn();
            if ($n && $this->padre !== null) $usos[] = $n === 1 ? 'Una fila tiene datos en esta columna' : "$n filas tienen datos en esta columna";
            elseif ($n) $usos[] = $n === 1 ? 'Un registro tiene datos en este campo' : "$n registros tienen datos en este campo";
        }
        if (!$porTipo) {
            if (count($this->modulo['columnasFormulario']) < 2) $usos[] = $this->padre === null ? 'Es el único campo del formulario' : 'Es la única columna de la tabla';
            if ($this->padre === null && !array_filter($this->modulo['columnasTablas'], function ($c) use ($es) { return $c['field'] !== 'operate' && !$es($c['field']); })) $usos[] = 'Es la única columna del listado';
        }

        $etiquetas = array_column($this->modulo['columnasFormulario'], 'label', 'name');
        foreach ($this->consultar($this->datos, 'campos', 'calculadas', ['tabla' => $this->codigo, 'campo' => $clave])->fetchAll(PDO::FETCH_COLUMN) as $x) {
            if ($x !== $clave) $usos[] = isset($etiquetas[$x]) && $x !== 'nombre' ? "La fórmula de {$etiquetas[$x]}" : 'El código y nombre con que estos registros se ven en otros módulos';
        }
        $estados = $this->definicion('estados')[$this->codigo] ?? [];
        if ($es($estados['campo'] ?? null)) $usos[] = 'Los estados con aprobación';
        $calendario = $this->definicion('calendarios')[$this->codigo] ?? [];
        if (array_filter(array_merge([$calendario['fecha'] ?? null, $calendario['color'] ?? null], $calendario['titulo'] ?? []), $es)) $usos[] = 'El calendario';
        foreach ($this->definicion('fichas') as $codigo => $ficha) {
            if (!$porTipo && $codigo === $this->codigo && array_filter(array_merge([$ficha['titulo'] ?? null], $ficha['resumen'] ?? []), $es)) $usos[] = 'El encabezado del registro';
            foreach ($ficha['pestanas'] ?? [] as $p) {
                if (($p['modulo'] ?? null) === $this->codigo && $p['por'] === $clave) $usos[] = "La pestaña {$p['nombre']} de " . ($this->sistema['modulos'][$codigo]['plural'] ?? $codigo);
            }
        }
        if (!$porTipo || $porTipo === 'lista') {
            foreach ($this->sistema['modulos'] as $codigo => $m) {
                foreach ($m['columnasFormulario'] ?? [] as $c) {
                    if (($c['options']['modulo'] ?? null) === $this->codigo && ($c['options']['campoNombre'] ?? 'nombre') === $clave) $usos[] = "Es el nombre que se muestra en {$m['plural']}";
                }
            }
        }

        $panel = json_decode((string)$this->consultar($this->config, 'panel', 'definicion', ['tenant_id' => $this->tenantId])->fetchColumn(), true) ?: [];
        foreach (array_merge($panel['indicadores'] ?? [], $panel['graficos'] ?? [], isset($panel['mapa']) ? [$panel['mapa']] : []) as $b) {
            $deFilas = $this->padre !== null && $b['modulo'] === $this->padre && isset($b['hijos']) && "{$this->padre}_{$b['hijos']}" === $this->codigo && in_array($clave, [$b['sumar'] ?? null, $b['promediar'] ?? null, $b['agrupar'] ?? null], true);
            if ($deFilas || ($b['modulo'] === $this->codigo && Diseno::usa($b, [$clave])) || $this->muestra($b, $clave)) $usos[] = "{$b['titulo']}, en el panel de inicio";
        }
        $avisos = json_decode((string)$this->consultar($this->config, 'avisos', 'definicion', ['tenant_id' => $this->tenantId])->fetchColumn(), true) ?: [];
        foreach ($avisos['lista'] ?? [] as $a) {
            if ($this->usaAviso($a, $clave)) $usos[] = "El aviso {$a['titulo']}";
        }

        $personales = 0;
        foreach ($this->consultar($this->config, 'campos', 'filtros', ['tenant_id' => $this->tenantId, 'codigo' => $this->codigo])->fetchAll(PDO::FETCH_ASSOC) as $f) {
            $vista = json_decode($f['vista'], true);
            $usa = !$porTipo && array_filter(array_merge($vista['columnas'] ?? [], [$vista['orden'][0] ?? null]), $es);
            foreach (json_decode($f['condiciones'], true) as $c) {
                $usa = $usa || $es($c[0]) || ($c[1] === 'sql' && preg_match('/\b(' . preg_quote($clave, '/') . '|' . preg_quote($columna, '/') . ')\b/i', $c[2]));
            }
            if (!$usa) continue;
            if (filter_var($f['compartido'], FILTER_VALIDATE_BOOLEAN)) $usos[] = "El filtro compartido {$f['nombre']}";
            else $personales++;
        }
        if ($personales) $usos[] = $personales === 1 ? 'Un filtro personal guardado' : "$personales filtros personales guardados";

        $stmt = $this->consultar($this->datos, 'campos', 'funciones', ['tabla' => $this->codigo, 'campo' => $clave]);
        $funciones = $stmt->fetchAll(PDO::FETCH_COLUMN);
        if ($aparte) $funciones = array_merge($funciones, $this->consultar($this->datos, 'modulos_del_menu', 'funciones', ['tabla' => "{$this->codigo}_$clave"])->fetchAll(PDO::FETCH_COLUMN));
        foreach ($funciones as $funcion) $usos[] = "El procedimiento $funcion de la base de datos";
        return array_values(array_unique($usos));
    }

    /** Un gráfico agrupado por otro módulo, o un aviso, muestra este campo como nombre. */
    private function muestra(array $x, $clave) {
        return ($x['tabla'] ?? null) === $this->codigo && ($x['mostrar'] ?? 'nombre') === $clave;
    }

    private function usaAviso(array $a, $clave) {
        if ($a['modulo'] === $this->codigo && (Diseno::usa($a, [$clave]) || isset($a['campos'][$clave]))) return true;
        foreach ($a['campos'] ?? [] as $c) if ($this->muestra($c, $clave)) return true;
        if (empty($a['para']['cliente'])) return false;
        $modulo = $a['modulo'];
        foreach ($a['para']['cliente']['ruta'] as list($paso, $destino)) {
            if ($modulo === $this->codigo && $paso === $clave) return true;
            $modulo = $destino;
        }
        return $modulo === $this->codigo && $a['para']['cliente']['campo'] === $clave;
    }

    /** Definición por módulo guardada en cfg_sistema: estados, calendarios o fichas. */
    private function definicion($cual) {
        return json_decode($this->sistema['sistema'][$cual] ?? '', true) ?: [];
    }

    private function campo($clave, $conTabla = false) {
        $campo = array_column($this->modulo['columnasFormulario'], null, 'name')[is_string($clave) ? $clave : ''] ?? null;
        if (!$campo) throw new InvalidArgumentException('Ese campo ya no existe. Hay que abrir el diseño de nuevo');
        if (!$conTabla && in_array($campo['type'], self::EN_TABLA, true)) throw new InvalidArgumentException("{$campo['label']} se guarda en otra tabla, así que no se puede cambiar de tipo ni llevar reglas");
        return $campo;
    }

    // ---------------------------------------------------------------- Eliminar

    /** Borra la columna y lo que la configuración dice de ella. Lanza InvalidArgumentException si algo la usa. Devuelve cómo era. */
    public function eliminar($clave) {
        $campo = $this->campo($clave, true);
        if ($usos = $this->usos($clave)) throw new InvalidArgumentException("{$campo['label']} está en uso: " . implode('; ', $usos));
        $columna = Diseno::columnaDe($campo);
        $comun = ['tenant_id' => $this->tenantId, 'codigo' => $this->codigo];
        if (in_array($campo['type'], self::EN_TABLA, true)) {
            $this->datos->exec("DROP TABLE \"{$this->codigo}_$clave\"");
            $this->consultar($this->config, 'campos', $campo['type'] === 'relation-1n' ? 'quitar_1n' : 'quitar_mm', $comun + ['nombre' => $clave]);
            if ($campo['type'] === 'relation-1n') $this->consultar($this->config, 'modulos_del_menu', 'quitar', ['tenant_id' => $this->tenantId, 'codigo' => $campo['options']['moduloHijo']]);
        } else {
            $this->datos->exec("ALTER TABLE \"{$this->codigo}\" DROP COLUMN \"$clave\"");
        }
        $this->consultar($this->config, 'campos', 'eliminar_formulario', $comun + ['nombre' => $clave]);
        $this->consultar($this->config, 'campos', 'eliminar_columna', $comun + ['field' => $columna]);
        $this->cambiarFicha(function (array $p) use ($clave) {
            if (!in_array($clave, $p['campos'] ?? [], true)) return $p;
            $p['campos'] = array_values(array_diff($p['campos'], [$clave]));
            return $p['campos'] ? $p : null;
        });
        $disenos = Diseno::guardados($this->config, $this->tenantId);
        if (isset($disenos[$this->codigo])) {
            $disenos[$this->codigo] = Diseno::sinCampo($disenos[$this->codigo], $clave, $columna);
            Diseno::escribir($this->config, $this->tenantId, $disenos);
        }
        return $campo;
    }

    /** $cambio recibe cada pestaña del módulo y la devuelve cambiada, o null para quitarla. */
    private function cambiarFicha(callable $cambio) {
        $fichas = $this->definicion('fichas');
        if (!isset($fichas[$this->codigo]['pestanas'])) return;
        $antes = $fichas;
        $fichas[$this->codigo]['pestanas'] = array_values(array_filter(array_map($cambio, $fichas[$this->codigo]['pestanas'])));
        if ($fichas !== $antes) $this->consultar($this->config, 'campos', 'guardar_fichas', ['tenant_id' => $this->tenantId, 'valor' => json_encode((object)$fichas, JSON_UNESCAPED_UNICODE)]);
    }

    // ---------------------------------------------------------------- Cambiar el tipo

    /** También sirve para cambiar las opciones de una lista que las tiene escritas en el campo (las del JSON de crear_tenant.php). Devuelve cómo era el campo. */
    public function cambiarTipo($clave, $tipo, $textos) {
        $campo = $this->campo($clave);
        $actual = $campo['type'];
        if (!is_string($tipo) || !isset(self::TIPOS[$tipo]) || $tipo === 'file' || ($tipo === 'select' && $actual !== 'select') || ($this->padre !== null && !in_array($tipo, self::EN_FILAS, true))) throw new InvalidArgumentException('El tipo del campo no es válido');
        if (!isset(self::TIPOS[$actual]) || $actual === 'file' || !empty($campo['options']['modulo'])) throw new InvalidArgumentException("El tipo de {$campo['label']} no se puede cambiar");
        if ($tipo !== $actual && $usos = $this->usos($clave, true)) throw new InvalidArgumentException("El tipo de {$campo['label']} no se puede cambiar porque lo usa: " . implode('; ', $usos));
        $opciones = $activas = $tipo === 'select' ? $this->opciones($textos, $campo['options']) : null;
        if ($opciones !== null) $opciones = array_merge($opciones, $this->retiradas($clave, $opciones, $campo['options']));

        $this->convertir($clave, $actual, $tipo, $opciones, $campo['label']);

        $defecto = (string)($campo['default'] ?? '');
        $sirve = $activas !== null ? in_array($defecto, array_column($activas, 'value'), true) : $actual === $tipo || (in_array($actual, ['text', 'textarea'], true) && in_array($tipo, ['text', 'textarea'], true));
        $comun = ['tenant_id' => $this->tenantId, 'codigo' => $this->codigo];
        $this->consultar($this->config, 'campos', 'cambiar_formulario', $comun + ['nombre' => $clave, 'tipo' => $tipo, 'defecto' => $defecto !== '' && $sirve ? $defecto : null,
            'opciones' => $opciones === null ? null : json_encode($opciones, JSON_UNESCAPED_UNICODE), 'validaciones' => self::validaciones($tipo)]);
        $this->consultar($this->config, 'campos', 'cambiar_columna', $comun + ['field' => $clave, 'align' => self::alineacion($tipo)]);
        return $campo;
    }

    // ---------------------------------------------------------------- Reglas y encabezado

    public function nombre($clave) { return $this->campo($clave)['label']; }

    /** Campos que no se pueden repetir: [clave => nombre de la restricción]. */
    public function unicos() {
        return $this->consultar($this->datos, 'campos', 'unicos', ['tabla' => $this->codigo])->fetchAll(PDO::FETCH_KEY_PAIR);
    }

    /**
     * $r: ayuda, defecto, unico y, según el tipo, min y max, o minLength, maxLength y pattern. Lo que viene vacío queda sin regla.
     * Los registros que ya no cumplen no se tocan. Devuelve cuántos son.
     */
    public function reglas($clave, array $r) {
        $campo = $this->campo($clave);
        $tipo = $campo['type'];
        $nombre = $campo['label'];
        if (!isset(self::TIPOS[$tipo]) || $tipo === 'file') throw new InvalidArgumentException("$nombre no admite reglas");
        $texto = $tipo !== 'select' && in_array($tipo, self::TEXTOS, true);
        $reglas = array_diff_key((array)($campo['validations'] ?? []), array_flip(['min', 'max', 'minLength', 'maxLength', 'pattern', 'formato', 'decimales']));
        foreach ($tipo === 'number' ? ['min', 'max'] : ($texto ? ['minLength', 'maxLength'] : []) as $k) {
            $v = $r[$k] ?? null;
            if ($v === null || $v === '') continue;
            if (!is_numeric($v) || abs($v) > 1e15 || ($texto && ((int)$v != $v || $v < 1 || $v > (self::LARGOS[$tipo] ?? 10000)))) {
                throw new InvalidArgumentException($texto ? "El largo de $nombre va de 1 a " . (self::LARGOS[$tipo] ?? 10000) . ' caracteres' : 'El mínimo y el máximo deben ser números');
            }
            $reglas[$k] = $v + 0;
        }
        list($desde, $hasta) = $texto ? ['minLength', 'maxLength'] : ['min', 'max'];
        if (isset($reglas[$desde], $reglas[$hasta]) && $reglas[$desde] > $reglas[$hasta]) throw new InvalidArgumentException('El mínimo no puede ser mayor que el máximo');
        if (in_array($tipo, ['text', 'tel'], true) && ($r['pattern'] ?? '') !== '') {
            if (!is_string($r['pattern']) || (!isset(Validar::FORMATOS[$r['pattern']]) && $r['pattern'] !== ($campo['validations']['pattern'] ?? null))) throw new InvalidArgumentException('El formato no es válido');
            $reglas['pattern'] = $r['pattern'];
        }
        if ($tipo === 'number') {
            $formato = self::formato($r);
            $reglas = $formato + $reglas;
            if (isset($formato['decimales'])) $reglas['step'] = $formato['decimales'] ? round(pow(10, -$formato['decimales']), 4) : 1;
            elseif (isset($campo['validations']['decimales'])) $reglas['step'] = 'any';
            foreach (['min' => 'El mínimo', 'max' => 'El máximo'] as $k => $cual) if (isset($reglas[$k]) && $e = Validar::decimales($reglas[$k], $reglas)) throw new InvalidArgumentException("$cual $e");
        }
        $nuevo = ['validations' => $reglas] + $campo;

        $ayuda = is_string($r['ayuda'] ?? null) ? trim(preg_replace('/\s+/u', ' ', $r['ayuda'])) : '';
        if (mb_strlen($ayuda) > 200) throw new InvalidArgumentException('La ayuda admite hasta 200 caracteres');
        $defecto = (string)($campo['default'] ?? '');
        if (isset($r['defecto']) && is_string($r['defecto']) && !in_array($tipo, ['date', 'datetime', 'time', 'ubicacion'], true) && empty($campo['options']['modulo'])) {
            $defecto = trim($r['defecto']);
            if ($tipo === 'checkbox' && !in_array($defecto, ['true', 'false', ''], true)) throw new InvalidArgumentException('El valor inicial no es válido');
        }
        if ($defecto !== '' && $e = Validar::errores([$nuevo], [$clave => $defecto])) throw new InvalidArgumentException('El valor inicial no cumple las reglas. ' . $e[$clave]);

        $unicos = $this->unicos();
        $unico = $this->padre !== null ? isset($unicos[$clave]) : ($r['unico'] ?? isset($unicos[$clave])) === true;
        if ($unico !== isset($unicos[$clave])) $this->hacerUnico($clave, $nombre, $unico, $tipo, $defecto);

        $this->consultar($this->config, 'campos', 'reglas', ['tenant_id' => $this->tenantId, 'codigo' => $this->codigo, 'nombre' => $clave, 'ayuda' => $ayuda === '' ? null : $ayuda,
            'defecto' => $defecto === '' ? null : $defecto, 'validaciones' => $reglas ? json_encode($reglas, JSON_UNESCAPED_UNICODE) : null]);
        $malos = 0;
        if (in_array($tipo, ['date', 'datetime', 'time', 'checkbox', 'select'], true)) return $malos;
        foreach ($this->datos->query("SELECT \"$clave\"::text AS v, count(*) AS n FROM \"{$this->codigo}\" WHERE \"$clave\" IS NOT NULL GROUP BY 1")->fetchAll(PDO::FETCH_ASSOC) as $f) {
            if (Validar::errores([$nuevo], [$clave => $f['v']])) $malos += $f['n'];
        }
        return $malos;
    }

    public function hacerUnico($clave, $nombre, $unico, $tipo = null, $defecto = '') {
        $tabla = "ALTER TABLE \"{$this->codigo}\"";
        if (!$unico) {
            if ($this->consultar($this->datos, 'campos', 'calculadas', ['tabla' => $this->codigo, 'campo' => $clave])->fetchColumn() && $clave === 'codigo') throw new InvalidArgumentException("$nombre identifica a los registros en otros módulos, así que no se puede repetir");
            $this->datos->exec("$tabla DROP CONSTRAINT \"{$this->unicos()[$clave]}\"");
            return;
        }
        if ($tipo === 'checkbox') throw new InvalidArgumentException("$nombre solo puede ser Sí o No, así que tiene que poder repetirse");
        if ($defecto !== '') throw new InvalidArgumentException("$nombre no puede tener un valor inicial si no se puede repetir");
        $repetidos = $this->datos->query("SELECT COALESCE(NULLIF(left(\"$clave\"::text, 40), ''), '(en blanco)') FROM \"{$this->codigo}\" WHERE \"$clave\" IS NOT NULL GROUP BY \"$clave\" HAVING count(*) > 1 ORDER BY 1")->fetchAll(PDO::FETCH_COLUMN);
        if ($repetidos) throw new InvalidArgumentException("No se cambió nada. $nombre tiene datos repetidos: " . implode(', ', array_slice($repetidos, 0, 5)) . (count($repetidos) > 5 ? ' y ' . (count($repetidos) - 5) . ' más' : ''));
        $this->datos->exec("$tabla ADD CONSTRAINT \"{$this->codigo}_{$clave}_key\" UNIQUE (\"$clave\")"); // con ese nombre se reconoce el campo en el aviso
    }

    /** Con qué se presenta un registro abierto: un campo de título y, debajo, otros que lo resumen. */
    public function encabezado($titulo, $resumen) {
        $campos = array_column($this->modulo['columnasFormulario'], null, 'name');
        $sirve = function ($x) use ($campos) { return is_string($x) && isset($campos[$x]) && in_array($campos[$x]['type'], self::ENCABEZADO, true); };
        if (!is_array($resumen) || !$sirve($titulo) || count(array_filter($resumen, $sirve)) !== count($resumen)) throw new InvalidArgumentException('Los campos del encabezado no son válidos');
        $resumen = array_values(array_diff(array_unique($resumen), [$titulo]));
        if (count($resumen) > 6) throw new InvalidArgumentException('Debajo del título caben hasta 6 campos');
        $columna = function ($x) use ($campos) { return Diseno::columnaDe($campos[$x]); };
        $fichas = $this->definicion('fichas');
        $fichas[$this->codigo] = ['titulo' => $columna($titulo), 'resumen' => array_map($columna, $resumen)] + ($fichas[$this->codigo] ?? []);
        $this->consultar($this->config, 'campos', 'guardar_fichas', ['tenant_id' => $this->tenantId, 'valor' => json_encode((object)$fichas, JSON_UNESCAPED_UNICODE)]);
    }

    // ---------------------------------------------------------------- Pasar a lista de otro módulo

    const ENCABEZADO = ['text', 'email', 'tel', 'number', 'date', 'datetime', 'time', 'select'];
    const A_LISTA = ['text', 'textarea', 'email', 'tel', 'number', 'select'];

    /** Los datos distintos que tiene un campo, para proponer las filas de una lista nueva. */
    public function valores($clave) {
        $campo = $this->convertible($clave);
        $textos = [];
        foreach ($this->distintos($clave) as $v) $textos[self::comparar($this->textoDe($campo, $v))] = trim(preg_replace('/\s+/u', ' ', $this->textoDe($campo, $v)));
        if (count($textos) > 500) throw new InvalidArgumentException('Tiene más de 500 datos distintos, así que no conviene como lista');
        sort($textos);
        return $textos;
    }

    /**
     * Cada dato se reemplaza por el registro del otro módulo que tiene ese nombre, código o descripción, sin importar las mayúsculas.
     * $destino: relacion (código del otro módulo) o lista (nombre y filas de la que se crea). La columna y el campo pasan a llamarse
     * como las demás relaciones, terminados en _id. Devuelve [cómo era el campo, su clave nueva].
     */
    public function aLista($clave, array $destino) {
        $campo = $this->convertible($clave);
        if (isset($this->unicos()[$clave])) throw new InvalidArgumentException("{$campo['label']} no se puede repetir. Hay que quitar esa regla antes de pasarlo a lista");
        if ($usos = $this->usos($clave, 'lista')) throw new InvalidArgumentException("{$campo['label']} no puede pasar a lista porque lo usa: " . implode('; ', $usos));
        list($relacion, $opciones) = $this->destino($destino);
        $mostrar = $opciones['campoNombre'];
        $nueva = $this->claveLibre($clave, 'select', $mostrar);

        $columnas = array_values(array_unique(array_merge([$mostrar], array_intersect(['codigo', 'descripcion'], $this->columnasDe($relacion)))));
        $registros = [];
        foreach ($this->datos->query('SELECT id, ' . implode(', ', array_map(function ($c) { return "\"$c\"::text"; }, $columnas)) . " FROM \"$relacion\"")->fetchAll(PDO::FETCH_ASSOC) as $r) {
            foreach ($columnas as $c) if (trim((string)$r[$c]) !== '') $registros[self::comparar($r[$c])][(int)$r['id']] = true;
        }
        $mapa = $faltan = $dudosos = [];
        $distintos = $this->distintos($clave);
        foreach ($distintos as $v) {
            $texto = $this->textoDe($campo, $v);
            $ids = array_keys($registros[self::comparar($texto)] ?? []);
            if (count($ids) === 1) $mapa[$v] = $ids[0];
            elseif ($ids) $dudosos[] = $texto;
            else $faltan[] = $texto;
        }
        if ($faltan || $dudosos) {
            $lista = isset($destino['lista']) ? 'la lista nueva' : $this->sistema['modulos'][$relacion]['plural'];
            $ejemplos = function (array $x) { return implode(', ', array_map(function ($t) { return '"' . (mb_strlen($t) > 40 ? mb_substr($t, 0, 40) . '...' : $t) . '"'; }, array_slice($x, 0, 10))) . (count($x) > 10 ? ' y ' . (count($x) - 10) . ' más' : ''); };
            throw new InvalidArgumentException("No se cambió nada. {$campo['label']} tiene datos que " . implode(', y otros que ', array_filter([
                $faltan ? "no están en $lista: " . $ejemplos($faltan) : null, $dudosos ? "en $lista corresponden a más de un registro: " . $ejemplos($dudosos) : null])));
        }
        $de = $this->consultar($this->datos, 'deshacer', 'columna', ['tabla' => $this->codigo, 'campo' => $clave])->fetch(PDO::FETCH_ASSOC);
        if (filter_var($de['exige'], FILTER_VALIDATE_BOOLEAN) && $n = (int)$this->datos->query("SELECT count(*) FROM \"{$this->codigo}\" WHERE btrim(\"$clave\"::text) = ''")->fetchColumn()) {
            throw new InvalidArgumentException("No se cambió nada. {$campo['label']} es obligatorio y está en blanco en " . ($n === 1 ? 'un registro' : "$n registros"));
        }

        // Con ALTER no se tocan los registros: ni su fecha de cambio ni su historial
        $tabla = "ALTER TABLE \"{$this->codigo}\"";
        $this->datos->exec("$tabla ALTER COLUMN \"$clave\" DROP DEFAULT, ALTER COLUMN \"$clave\" TYPE integer USING (CAST(" . $this->datos->quote(json_encode((object)$mapa, JSON_UNESCAPED_UNICODE)) . " AS jsonb)->>(\"$clave\"::text))::integer");
        $this->datos->exec("$tabla RENAME COLUMN \"$clave\" TO \"$nueva\"");
        $this->datos->exec("$tabla ADD FOREIGN KEY (\"$nueva\") REFERENCES \"$relacion\"(id)");

        $defecto = array_keys($registros[self::comparar($this->textoDe($campo, (string)($campo['default'] ?? '')))] ?? []);
        $comun = ['tenant_id' => $this->tenantId, 'codigo' => $this->codigo];
        $this->consultar($this->config, 'campos', 'a_lista', $comun + ['nombre' => $clave, 'nueva' => $nueva, 'defecto' => count($defecto) === 1 ? $defecto[0] : null, 'opciones' => json_encode($opciones, JSON_UNESCAPED_UNICODE)]);
        $columna = Diseno::columnaDe(['name' => $nueva, 'type' => 'select', 'options' => $opciones]);
        $this->consultar($this->config, 'campos', 'renombrar_columna', $comun + ['field' => $clave, 'nueva' => $columna]);
        $this->renombrar($clave, $nueva, $clave, $columna);
        return [$campo, $nueva];
    }

    private function convertible($clave) {
        $campo = $this->campo($clave);
        if (!in_array($campo['type'], self::A_LISTA, true) || !empty($campo['options']['modulo'])) throw new InvalidArgumentException("{$campo['label']} no puede pasar a lista");
        return $campo;
    }

    private function distintos($clave) {
        return $this->datos->query("SELECT DISTINCT \"$clave\"::text FROM \"{$this->codigo}\" WHERE btrim(\"$clave\"::text) <> '' ORDER BY 1")->fetchAll(PDO::FETCH_COLUMN);
    }

    /** Lo que ve la persona: en una lista escrita, el texto de la opción. */
    private function textoDe(array $campo, $v) {
        return $campo['type'] === 'select' ? (string)(array_column($campo['options'], 'text', 'value')[$v] ?? $v) : (string)$v;
    }

    private static function comparar($texto) { return mb_strtolower(trim(preg_replace('/\s+/u', ' ', (string)$texto)), 'UTF-8'); }

    /** Módulo de donde salen las opciones, que se crea si viene "lista". Devuelve [código, opciones del campo]. */
    private function destino(array $campo) {
        $relacion = is_array($campo['lista'] ?? null) ? $this->crearLista($campo['lista']) : (is_string($campo['relacion'] ?? null) ? $campo['relacion'] : '');
        $disponibles = $this->consultar($this->config, 'diseno', 'modulos', ['tenant_id' => $this->tenantId])->fetchAll(PDO::FETCH_COLUMN);
        if (!in_array($relacion, $disponibles, true)) throw new InvalidArgumentException('El módulo elegido no existe');
        if (isset($this->sistema['modulos'][$relacion]['llave'])) throw new InvalidArgumentException('Ese módulo no se puede elegir, porque su tabla no se identifica con un ID numerado');
        return [$relacion, ['modulo' => $relacion, 'campoId' => 'id', 'campoNombre' => $this->nombreDe($relacion)]];
    }

    /** Pone el nombre nuevo de un campo y de su columna del listado en todo lo que los nombra. Las condiciones de los filtros no, porque usos() las rechaza antes. */
    public function renombrar($clave, $nueva, $columna, $columnaNueva) {
        $comun = ['tenant_id' => $this->tenantId, 'codigo' => $this->codigo];
        $cambia = function ($x) use ($clave, $columna, $columnaNueva) { return $x === $clave || $x === $columna ? $columnaNueva : $x; }; // donde se muestra el dato
        $this->consultar($this->config, 'campos', 'renombrar_orden', $comun + ['field' => $columna, 'nueva' => $columnaNueva]);
        $fichas = $this->definicion('fichas');
        if (isset($fichas[$this->codigo])) {
            $f = $antes = $fichas[$this->codigo];
            if (isset($f['titulo'])) $f['titulo'] = $cambia($f['titulo']);
            if (isset($f['resumen'])) $f['resumen'] = array_map($cambia, $f['resumen']);
            foreach ($f['pestanas'] ?? [] as $i => $p) if (isset($p['campos'])) $f['pestanas'][$i]['campos'] = array_map(function ($x) use ($clave, $nueva) { return $x === $clave ? $nueva : $x; }, $p['campos']);
            $fichas[$this->codigo] = $f;
            if ($f !== $antes) $this->consultar($this->config, 'campos', 'guardar_fichas', ['tenant_id' => $this->tenantId, 'valor' => json_encode((object)$fichas, JSON_UNESCAPED_UNICODE)]);
        }
        $disenos = $previos = Diseno::guardados($this->config, $this->tenantId);
        foreach ($disenos as $codigo => $d) {
            if ($codigo === $this->codigo) $d = Diseno::renombrar($d, $clave, $nueva, $columna, $columnaNueva);
            $pestanas = array_column(array_filter($fichas[$codigo]['pestanas'] ?? [], function ($p) { return ($p['modulo'] ?? null) === $this->codigo; }), 'nombre');
            $disenos[$codigo] = $pestanas ? Diseno::renombrarEnPestanas($d, $pestanas, $columna, $columnaNueva) : $d;
        }
        if ($disenos !== $previos) Diseno::escribir($this->config, $this->tenantId, $disenos);
        foreach ($this->consultar($this->config, 'campos', 'filtros', $comun)->fetchAll(PDO::FETCH_ASSOC) as $f) {
            $vista = $antes = json_decode($f['vista'], true);
            if (isset($vista['columnas'])) $vista['columnas'] = array_map($cambia, $vista['columnas']);
            if (isset($vista['orden'][0])) $vista['orden'][0] = $cambia($vista['orden'][0]);
            if ($vista !== $antes) $this->consultar($this->config, 'campos', 'guardar_vista', ['tenant_id' => $this->tenantId, 'id' => $f['id'], 'vista' => json_encode($vista, JSON_UNESCAPED_UNICODE)]);
        }
    }

    // ---------------------------------------------------------------- Código y nombre

    /** Cómo se ven los registros de este módulo en los demás: null si no se puede elegir, o ['activo' => bool, 'campo' => si ya tiene un código]. */
    public function estadoCodigo() {
        $columnas = $this->columnasDe($this->codigo);
        $campos = array_column($this->modulo['columnasFormulario'], 'type', 'name');
        try {
            $nombre = $this->nombreDe($this->codigo);
        } catch (InvalidArgumentException $e) {
            return null;
        }
        // En una lista creada aquí el nombre ya trae el código
        if (!isset($campos[$nombre]) || $nombre === 'codigo' || !in_array($campos[$nombre], self::TEXTOS, true)) return null;
        if (in_array('codigo', $columnas, true) && !in_array($campos['codigo'] ?? null, self::TEXTOS, true)) return null;
        return ['activo' => in_array(Diseno::CON_CODIGO, $columnas, true), 'campo' => in_array('codigo', $columnas, true)];
    }

    /** Si el módulo no tiene un campo código, se agrega. Con $numerar, los registros que ya hay reciben su número: 001, 002. Devuelve si lo agregó. */
    public function conCodigo($numerar) {
        $this->exigirNumerado();
        $estado = $this->estadoCodigo();
        if (!$estado || $estado['activo']) throw new InvalidArgumentException($estado ? 'Estos registros ya se ven con su código' : 'Este módulo no puede usar un código');
        $this->sinFiltrosAMano();
        $tabla = "ALTER TABLE \"{$this->codigo}\"";
        $comun = ['tenant_id' => $this->tenantId, 'codigo' => $this->codigo];
        if (!$estado['campo']) {
            $clave = $this->agregar(['nombre' => 'Código', 'tipo' => 'text', 'enListado' => true]);
            if ($clave !== 'codigo') throw new InvalidArgumentException('El nombre codigo ya se usa para otra cosa en este módulo');
            $valor = $numerar ? 'lpad(id::text, greatest(3, length(id::text)), \'0\')' : 'codigo';
            $this->datos->exec("$tabla ALTER COLUMN codigo TYPE varchar(50) USING $valor, ADD UNIQUE (codigo)");
            $this->consultar($this->config, 'campos', 'codigo_primero', $comun + ['nombre' => 'codigo']);
            $this->consultar($this->config, 'campos', 'columna_primero', $comun + ['field' => 'codigo']);
        }
        $nombre = '"' . $this->nombreDe($this->codigo) . '"';
        $this->datos->exec("$tabla ADD COLUMN " . Diseno::CON_CODIGO . " text GENERATED ALWAYS AS (CASE WHEN btrim(codigo) <> '' THEN codigo || ' - ' || COALESCE($nombre, '') ELSE $nombre END) STORED");
        $this->guardarCodigos(array_merge($this->definicion('codigos'), [$this->codigo]));
        return !$estado['campo'];
    }

    /** Vuelven a verse solo por su nombre. El campo código queda como uno más. */
    public function sinCodigo() {
        if (!($this->estadoCodigo()['activo'] ?? false)) throw new InvalidArgumentException('Estos registros ya se ven solo por su nombre');
        $this->sinFiltrosAMano();
        $this->datos->exec("ALTER TABLE \"{$this->codigo}\" DROP COLUMN " . Diseno::CON_CODIGO);
        $this->guardarCodigos(array_values(array_diff($this->definicion('codigos'), [$this->codigo])));
    }

    private function guardarCodigos(array $lista) {
        $this->consultar($this->config, 'campos', 'guardar_codigos', ['tenant_id' => $this->tenantId, 'valor' => json_encode(array_values(array_unique($lista)))]);
    }

    /** Un filtro escrito a mano compara el texto que se ve, así que dejaría de encontrar a los registros. Los demás comparan por el número. */
    private function sinFiltrosAMano() {
        $usos = [];
        foreach ($this->sistema['modulos'] as $codigo => $m) {
            $columnas = [];
            foreach ($m['columnasFormulario'] ?? [] as $c) if (($c['options']['modulo'] ?? null) === $this->codigo) $columnas[] = preg_quote($c['type'] === 'select' ? Diseno::columnaDe($c) : $c['name'], '/');
            if (!$columnas) continue;
            foreach ($this->consultar($this->config, 'campos', 'filtros', ['tenant_id' => $this->tenantId, 'codigo' => $codigo])->fetchAll(PDO::FETCH_ASSOC) as $f) {
                foreach (json_decode($f['condiciones'], true) as $c) if ($c[1] === 'sql' && preg_match('/\b(' . implode('|', $columnas) . ')\b/i', $c[2])) $usos[] = "{$f['nombre']}, de {$m['plural']}";
            }
        }
        if ($usos) throw new InvalidArgumentException('Hay filtros escritos a mano que comparan el nombre como se ve ahora: ' . implode('; ', array_unique($usos)) . '. Hay que cambiarlos antes');
    }

    // ----------------------------------------------------------------

    /** Cambia la columna si todos sus datos se pueden convertir; si no, dice cuáles no. */
    private function convertir($clave, $actual, $tipo, $opciones, $etiqueta) {
        $this->datos->exec(self::CONVERTIR);
        $aTexto = in_array($tipo, self::TEXTOS, true);
        $texto = "\"$clave\"::text";
        if ($aTexto && $actual === 'checkbox') $texto = "CASE WHEN \"$clave\" THEN 'Sí' ELSE 'No' END";
        elseif ($aTexto && $actual === 'date') $texto = "to_char(\"$clave\", 'DD-MM-YYYY')";
        elseif ($aTexto && $actual === 'datetime') $texto = "to_char(\"$clave\", 'DD-MM-YYYY HH24:MI:SS')";
        $deTexto = in_array($actual, self::TEXTOS, true) ? 'true' : 'false';
        $convertido = "pg_temp.crud_convertir($texto, '$tipo', $deTexto)";
        $mal = "$convertido IS NULL" . (isset(self::LARGOS[$tipo]) ? " OR length($convertido) > " . self::LARGOS[$tipo] : '');
        $valores = [];
        if ($opciones !== null) {
            $mal .= " OR NOT ($convertido = ANY (SELECT jsonb_array_elements_text(CAST(:valores AS jsonb))))";
            $valores['valores'] = json_encode(array_column($opciones, 'value'), JSON_UNESCAPED_UNICODE);
        }
        $stmt = $this->datos->prepare("SELECT v, count(*) AS n, sum(count(*)) OVER () AS total, count(*) OVER () AS distintos
            FROM (SELECT $texto AS v FROM \"{$this->codigo}\" WHERE btrim($texto) <> '' AND ($mal)) x GROUP BY v ORDER BY 2 DESC, 1 LIMIT 5");
        $stmt->execute($valores);
        if ($malos = $stmt->fetchAll(PDO::FETCH_ASSOC)) {
            $ejemplos = implode(', ', array_map(function ($f) { return '"' . (mb_strlen($f['v']) > 40 ? mb_substr($f['v'], 0, 40) . '...' : $f['v']) . '"'; }, $malos));
            $total = (int)$malos[0]['total'];
            throw new InvalidArgumentException("No se cambió nada. $etiqueta tiene " . ($total === 1 ? 'un dato que no se puede convertir' : "$total datos que no se pueden convertir")
                . ($opciones !== null ? ' porque no está entre las opciones' : '') . ": $ejemplos" . ((int)$malos[0]['distintos'] > 5 ? ' y otros' : ''));
        }
        $columna = "ALTER COLUMN \"$clave\"";
        $destino = self::TIPOS[$tipo];
        if ($tipo === 'checkbox') $convertido = "COALESCE($convertido, 'false')";
        $this->datos->exec("ALTER TABLE \"{$this->codigo}\" $columna DROP DEFAULT" . ($actual === 'checkbox' ? ", $columna DROP NOT NULL" : '')
            . ", $columna TYPE $destino USING ($convertido)::$destino");
        if ($tipo === 'checkbox') $this->datos->exec("ALTER TABLE \"{$this->codigo}\" $columna SET DEFAULT false, $columna SET NOT NULL");
    }

    /**
     * El dato escrito como lo espera el tipo nuevo, o NULL si no se puede sin adivinar. Un texto como 1.500 puede ser mil quinientos o uno y medio,
     * y 007 perdería los ceros, así que no pasan a número. Una fecha con hora no pasa a fecha.
     */
    const CONVERTIR = <<<'SQL'
CREATE OR REPLACE FUNCTION pg_temp.crud_convertir(v text, tipo text, de_texto boolean) RETURNS text LANGUAGE plpgsql AS $f$
DECLARE
  p text[];
BEGIN
  v := btrim(v);
  IF v IS NULL OR v = '' THEN RETURN NULL; END IF;
  CASE tipo
    WHEN 'number' THEN
      IF v IN ('true', 'false') AND NOT de_texto THEN RETURN CASE v WHEN 'true' THEN '1' ELSE '0' END; END IF;
      IF v !~ '^-?\d+(\.\d+)?$' OR (de_texto AND (v ~ '^-?\d{1,3}\.\d{3}$' OR v ~ '^-?0\d')) THEN RETURN NULL; END IF;
      RETURN v::numeric::text;
    WHEN 'checkbox' THEN
      RETURN CASE WHEN lower(v) IN ('sí', 'si', 'true', '1') THEN 'true' WHEN lower(v) IN ('no', 'false', '0') THEN 'false' END;
    WHEN 'date', 'datetime' THEN
      p := regexp_match(v, '^(\d{1,2})[-/](\d{1,2})[-/](\d{4})(?:[ T](\d{1,2}:\d{2}(?::\d{2})?))?$');
      IF p IS NOT NULL THEN v := make_date(p[3]::int, p[2]::int, p[1]::int)::text || COALESCE(' ' || p[4], ''); END IF;
      IF v !~ '^\d{4}-\d{2}-\d{2}([ T]\d{1,2}:\d{2}(:\d{2}(\.\d+)?)?)?$' THEN RETURN NULL; END IF;
      IF tipo = 'datetime' THEN RETURN v::timestamp::text; END IF;
      RETURN CASE WHEN v::timestamp = date_trunc('day', v::timestamp) THEN v::timestamp::date::text END;
    WHEN 'time' THEN
      RETURN CASE WHEN v ~ '^\d{1,2}:\d{2}(:\d{2}(\.\d+)?)?$' THEN v::time::text END;
    WHEN 'email' THEN
      RETURN CASE WHEN v ~ '^[^@\s]+@[^@\s]+\.[^@\s]+$' THEN v END;
    WHEN 'ubicacion' THEN
      RETURN CASE WHEN v ~ '^-?\d{1,2}(\.\d+)?,-?\d{1,3}(\.\d+)?$' THEN v END;
    ELSE RETURN v;
  END CASE;
EXCEPTION WHEN others THEN
  RETURN NULL;
END;
$f$;
SQL;

    private function consultar(PDO $db, $grupo, $consulta, array $valores) {
        $stmt = $db->prepare(SQLQueries::$grupo()[$consulta]);
        $stmt->execute($valores);
        return $stmt;
    }
}
