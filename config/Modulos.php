<?php
require_once __DIR__ . '/Campos.php';

/**
 * Crear, ocultar y eliminar módulos desde la pantalla Módulos (api/modulos.php). Solo en bases propias, igual que config/Campos.php.
 *   - Uno nuevo es una tabla con id y fechas, sin campos: se agregan desde su diseño. Lo ve solo ADMIN hasta que se dan permisos en Roles.
 *   - Se elimina solo si no tiene registros y nada lo usa; si no, se informa dónde se usa y queda la opción de ocultarlo del menú.
 *   - Oculto sale del menú de todos, pero sus registros, sus permisos y las listas de otros módulos siguen igual.
 * Los métodos que cambian algo se llaman con una transacción abierta en las dos bases.
 */
class Modulos {
    private $config;
    private $datos;
    private $tenantId;
    private $sistema;

    /** $sistema: la configuración sin diseño (Diseno::sinDiseno). */
    public function __construct(PDO $config, PDO $datos, $tenantId, array $sistema) {
        $this->config = $config;
        $this->datos = $datos;
        $this->tenantId = $tenantId;
        $this->sistema = $sistema;
    }

    /** Los que se pueden diseñar, con su lugar en el menú. "visible" es null si no está en el menú. */
    public function listar() {
        $propios = $this->consultar($this->config, 'diseno', 'modulos')->fetchAll(PDO::FETCH_COLUMN);
        $salida = [];
        foreach ($this->consultar($this->config, 'modulos_del_menu', 'listar')->fetchAll(PDO::FETCH_ASSOC) as $m) {
            if (!in_array($m['codigo'], $propios, true)) continue;
            $m['visible'] = $m['visible'] === null ? null : filter_var($m['visible'], FILTER_VALIDATE_BOOLEAN);
            $salida[] = $m;
        }
        return $salida;
    }

    public function grupos() {
        return $this->consultar($this->config, 'modulos_del_menu', 'grupos')->fetchAll(PDO::FETCH_ASSOC);
    }

    /** $m: nombre, singular, genero (M o F), icono y grupo (código) o grupoNuevo (nombre). Devuelve el código. */
    public function crear(array $m) {
        list($nombre, $singular, $icono) = self::presentacion($m);
        $grupo = $this->grupo($m);
        $codigo = Campos::codigoLibre($this->config, $this->datos, $this->tenantId, $this->sistema, $nombre);

        $this->datos->exec("CREATE TABLE \"$codigo\" (id serial PRIMARY KEY,
            created_at timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP, updated_at timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP)");
        if (($this->sistema['sistema']['auditoria'] ?? '') === 'true') {
            $this->datos->prepare('SELECT sp_auditoria_activar(?, ?)')->execute([$codigo, $codigo]);
        }
        $deEste = ['codigo' => $codigo];
        $this->consultar($this->config, 'campos', 'crear_modulo', $deEste + ['nombre' => $nombre, 'singular' => $singular, 'genero' => ($m['genero'] ?? '') === 'F' ? 'F' : 'M',
            'icono' => $icono, 'tab' => str_replace('_', '-', $codigo), 'tabla' => 'tabla' . str_replace('_', '', ucwords($codigo, '_'))]);
        $this->consultar($this->config, 'campos', 'botones', $deEste);
        $this->consultar($this->config, 'campos', 'columna_fija', $deEste + ['field' => 'id', 'title' => 'ID', 'ancho' => 80, 'orden' => 1, 'ordenable' => 'true']);
        $this->consultar($this->config, 'campos', 'columna_fija', $deEste + ['field' => 'operate', 'title' => 'Acciones', 'ancho' => 120, 'orden' => 2, 'ordenable' => 'false']);
        $this->consultar($this->config, 'campos', 'al_menu', $deEste + ['grupo' => $grupo]);
        return $codigo;
    }

    private static function presentacion(array $m) {
        $nombre = Diseno::nombreValido($m['nombre'] ?? null, 'El nombre');
        $singular = Diseno::nombreValido($m['singular'] ?? null, 'El nombre de un registro');
        $icono = $m['icono'] ?? null;
        if (!is_string($icono) || !preg_match('/^bi bi-[a-z0-9-]{1,40}$/D', $icono)) throw new InvalidArgumentException('El ícono no es válido');
        return [$nombre, $singular, $icono];
    }

    /** Cambia cómo se presenta: nombre, singular, género, ícono y, si está en el menú, su grupo. La tabla y el código no cambian. */
    public function cambiar(array $actual, array $m) {
        list($nombre, $singular, $icono) = self::presentacion($m);
        foreach ($this->sistema['modulos'] as $otro => $x) {
            if ($otro !== $actual['codigo'] && mb_strtolower($x['plural']) === mb_strtolower($nombre)) throw new InvalidArgumentException("Ya existe el módulo {$x['plural']}");
        }
        $deEste = ['codigo' => $actual['codigo']];
        $this->consultar($this->config, 'modulos_del_menu', 'cambiar', $deEste + ['nombre' => $nombre, 'singular' => $singular, 'genero' => ($m['genero'] ?? '') === 'F' ? 'F' : 'M', 'icono' => $icono]);
        if ($actual['visible'] === null) return;
        $grupo = $this->grupo($m);
        if ($grupo !== $actual['grupo_codigo']) $this->consultar($this->config, 'modulos_del_menu', 'a_grupo', $deEste + ['grupo' => $grupo]);
    }

    /** Un lugar antes (-1) o después (1) en su grupo del menú, entre los que muestra la pantalla Módulos. */
    public function mover(array $actual, $paso) {
        $suyos = array_values(array_column(array_filter($this->listar(), function ($m) use ($actual) { return $m['visible'] !== null && $m['grupo_codigo'] === $actual['grupo_codigo']; }), 'codigo'));
        $vecino = $suyos[array_search($actual['codigo'], $suyos, true) + $paso] ?? null;
        if ($vecino === null) throw new InvalidArgumentException('Ya está en ese extremo de su grupo');
        $filas = $this->consultar($this->config, 'modulos_del_menu', 'del_grupo', ['codigo' => $actual['codigo']])->fetchAll(PDO::FETCH_ASSOC);
        $codigos = array_column($filas, 'codigo');
        $este = array_splice($filas, array_search($actual['codigo'], $codigos, true), 1);
        array_splice($filas, array_search($vecino, array_column($filas, 'codigo'), true) + ($paso > 0 ? 1 : 0), 0, $este);
        foreach ($filas as $i => $f) $this->consultar($this->config, 'modulos_del_menu', 'ordenar', ['id' => $f['id'], 'orden' => $i + 1]);
    }

    private function grupo(array $m) {
        $grupos = array_column($this->grupos(), 'nombre', 'codigo');
        if (!isset($m['grupoNuevo'])) {
            if (!is_string($m['grupo'] ?? null) || !isset($grupos[$m['grupo']])) throw new InvalidArgumentException('Falta elegir el grupo del menú');
            return $m['grupo'];
        }
        $nombre = Diseno::nombreValido($m['grupoNuevo'], 'El nombre del grupo');
        foreach ($grupos as $codigo => $g) if (mb_strtolower($g) === mb_strtolower($nombre)) return $codigo;
        return $this->consultar($this->config, 'modulos_del_menu', 'crear_grupo', ['nombre' => $nombre])->fetchColumn();
    }

    public function mostrar($codigo, $visible) {
        $this->consultar($this->config, 'modulos_del_menu', 'mostrar', ['codigo' => $codigo, 'visible' => $visible ? 'true' : 'false']);
    }

    /** Lo que impide eliminar el módulo, en frases para la persona. Vacío si nada lo impide. */
    public function usos($codigo) {
        $usos = [];
        $n = (int)$this->datos->query("SELECT count(*) FROM \"$codigo\"")->fetchColumn();
        if ($n) $usos[] = $n === 1 ? 'Tiene un registro' : "Tiene $n registros";
        if ($this->consultar($this->config, 'modulos_del_menu', 'filas', ['codigo' => $codigo])->fetchColumn()) $usos[] = 'Tiene tablas de filas o campos para marcar varias opciones, que se eliminan antes en su diseño, u otro módulo marca los suyos';
        if (json_decode((string)$this->consultar($this->config, 'diseno', 'modulos')->fetchAll(PDO::FETCH_KEY_PAIR)[$codigo], true)) $usos[] = 'Tiene procedimientos propios en la base de datos';

        foreach ($this->sistema['modulos'] as $otro => $m) {
            if ($otro === $codigo) continue;
            foreach ($m['columnasFormulario'] ?? [] as $c) {
                if (($c['options']['modulo'] ?? null) === $codigo) $usos[] = "El campo {$c['label']} de {$m['plural']}";
            }
        }
        if (isset($this->definicion('estados')[$codigo])) $usos[] = 'Los estados con aprobación';
        if (isset($this->definicion('calendarios')[$codigo])) $usos[] = 'El calendario';
        foreach ($this->definicion('fichas') as $otro => $ficha) {
            foreach ($ficha['pestanas'] ?? [] as $p) {
                if (($p['modulo'] ?? null) === $codigo && $otro !== $codigo) $usos[] = "La pestaña {$p['nombre']} de " . ($this->sistema['modulos'][$otro]['plural'] ?? $otro);
            }
        }
        $panel = json_decode((string)$this->consultar($this->config, 'panel', 'definicion')->fetchColumn(), true) ?: [];
        foreach (array_merge($panel['indicadores'] ?? [], $panel['graficos'] ?? [], isset($panel['mapa']) ? [$panel['mapa']] : []) as $b) {
            if (in_array($codigo, [$b['modulo'], $b['tabla'] ?? null], true)) $usos[] = "{$b['titulo']}, en el panel de inicio";
        }
        $avisos = json_decode((string)$this->consultar($this->config, 'avisos', 'definicion')->fetchColumn(), true) ?: [];
        foreach ($avisos['lista'] ?? [] as $a) {
            $modulos = array_merge([$a['modulo']], array_column($a['campos'] ?? [], 'tabla'), array_column($a['para']['cliente']['ruta'] ?? [], 1));
            if (in_array($codigo, $modulos, true)) $usos[] = "El aviso {$a['titulo']}";
        }
        $n = count($this->consultar($this->config, 'campos', 'filtros', ['codigo' => $codigo])->fetchAll());
        if ($n) $usos[] = $n === 1 ? 'Un filtro guardado' : "$n filtros guardados";
        $stmt = $this->datos->prepare(SQLQueries::modulos_del_menu()['funciones']);
        $stmt->execute(['tabla' => $codigo]);
        foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $funcion) $usos[] = "El procedimiento $funcion de la base de datos";
        return array_values(array_unique($usos));
    }

    /** Borra la tabla y todo lo que la configuración dice del módulo. Lanza InvalidArgumentException si algo lo usa. */
    public function eliminar($codigo) {
        (new Campos($this->config, $this->datos, $this->tenantId, $codigo, $this->sistema))->reservar(); // nadie agrega un registro mientras se revisa
        if ($usos = $this->usos($codigo)) throw new InvalidArgumentException("{$this->sistema['modulos'][$codigo]['plural']} está en uso: " . implode('; ', $usos));
        $this->datos->exec("DROP TABLE \"$codigo\"");
        foreach (['quitar_menu', 'quitar_permisos', 'quitar'] as $q) $this->consultar($this->config, 'modulos_del_menu', $q, ['codigo' => $codigo]);
        $fichas = $this->definicion('fichas');
        if (isset($fichas[$codigo])) {
            unset($fichas[$codigo]);
            $this->consultar($this->config, 'campos', 'guardar_fichas', ['valor' => json_encode((object)$fichas, JSON_UNESCAPED_UNICODE)]);
        }
        (new Deshacer($this->config, $this->tenantId, $codigo))->olvidar();
        $codigos = $this->definicion('codigos');
        if (in_array($codigo, $codigos, true)) $this->consultar($this->config, 'campos', 'guardar_codigos', ['valor' => json_encode(array_values(array_diff($codigos, [$codigo])))]);
        $disenos = Diseno::guardados($this->config, $this->tenantId);
        if (isset($disenos[$codigo])) {
            unset($disenos[$codigo]);
            Diseno::escribir($this->config, $this->tenantId, $disenos);
        }
    }

    /** Definición por módulo guardada en cfg_sistema: estados, calendarios o fichas. */
    private function definicion($cual) {
        return json_decode($this->sistema['sistema'][$cual] ?? '', true) ?: [];
    }

    private function consultar(PDO $db, $grupo, $consulta, array $valores = []) {
        $stmt = $db->prepare(SQLQueries::$grupo()[$consulta]);
        $stmt->execute(['tenant_id' => $this->tenantId] + $valores);
        return $stmt;
    }
}
