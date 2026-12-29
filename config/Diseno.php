<?php
require_once __DIR__ . '/SQLQueries.php';
require_once __DIR__ . '/Sesion.php';

/**
 * Diseño de las pantallas: lo que un administrador cambia en el formulario y el listado de un módulo, para todos o para un rol.
 * La configuración del módulo no se toca. Aquí se guardan solo las diferencias, en cfg_sistema (diseno.pantallas), y se aplican al cargarla:
 *   {"ventas": {"version": 3, "nombres": {"dueno_id": "Cliente"}, "nombresPestanas": {"Registro": "Datos"}, "todos": D, "roles": {"14": D}}}
 *   D = {"campos": {"fecha": {"estado": "lectura", "ancho": 2, "fila": false}}, "ordenCampos": [], "columnas": {"total": false}, "ordenColumnas": [],
 *        "pestanas": {"Archivos": false}, "ordenPestanas": [], "columnasPestanas": {"Citas": ["fecha", "motivo"]}}
 * Una pestaña se reconoce por el nombre que tiene en la configuración. Ocultar una con campos oculta esos campos.
 * El de un rol va sobre el de todos. Los nombres son los mismos para todos los roles.
 *
 * Todo lo que lee módulos usa configuracion(), así el formulario, el listado, el Excel, los filtros y la importación quedan iguales.
 * En columnasFormulario deja estas marcas:
 *   oculto        no va en el formulario; sigue ahí porque su columna y sus filtros lo necesitan
 *   bloqueado     se muestra y no se cambia; con pedirAlCrear se llena solo al crear
 *   exigido       obligatorio por el diseño, no por la base
 *   sinValor      la base lo exige y no está en la pantalla: no se puede crear
 * En pestanas deja las del registro, en su orden: [{clave, nombre, visible, campos, modulo, columnas}]. En las de otro módulo,
 * columnas son las que se ven solo ahí, o null si son las de ese módulo. Listado no está, porque siempre va primero.
 * Los campos no disponibles salen de la configuración y quedan en noDisponibles, que no se envía al navegador.
 */
class Diseno {
    const ESTADOS = ['obligatorio', 'opcional', 'lectura', 'oculto', 'no_disponible'];
    const EN_LISTADO = ['text', 'email', 'tel', 'textarea', 'number', 'checkbox', 'date', 'time', 'datetime', 'select', 'solo_lectura', 'ubicacion', 'relation-mm', 'file'];
    const NOMBRE_MAXIMO = 60;
    const CON_CODIGO = 'codigo_nombre'; // columna que arma la base (config/Campos.php)

    // ---------------------------------------------------------------- Leer y aplicar

    /** Configuración del tenant con el diseño que le corresponde a la persona de la sesión, o null si no existe. */
    public static function configuracion(PDO $config, $tenantId) {
        $sistema = self::sinDiseno($config, $tenantId);
        $sesion = Sesion::validar($config, $tenantId);
        $disenos = $sesion && isset($sistema['modulos']) ? self::guardados($config, $tenantId) : [];
        if ($disenos) {
            $rol = self::rol($config, $tenantId, $sesion['usuario_id']);
            foreach ($disenos as $codigo => $d) {
                if (isset($sistema['modulos'][$codigo])) $sistema['modulos'][$codigo] = self::aplicar($sistema['modulos'][$codigo], $d, $rol);
            }
        }
        return $sistema;
    }

    public static function sinDiseno(PDO $config, $tenantId) {
        $stmt = $config->prepare(SQLQueries::configuracion_sistema()['obtener_completa']);
        $stmt->execute(['tenant_id' => $tenantId]);
        $sistema = json_decode((string)$stmt->fetchColumn(), true);
        foreach (json_decode($sistema['sistema']['llaves'] ?? '', true) ?: [] as $codigo => $llave) {
            if (!isset($sistema['modulos'][$codigo])) continue;
            $sistema['modulos'][$codigo]['llave'] = $llave;
            foreach ($sistema['modulos'][$codigo]['columnasFormulario'] ?? [] as $i => $c) { // se escribe al crear y después no cambia
                if (in_array($c['name'] === 'id_valor' ? 'id' : $c['name'], $llave, true)) $sistema['modulos'][$codigo]['columnasFormulario'][$i] = ['bloqueado' => true, 'pedirAlCrear' => true] + $c;
            }
        }
        if (!isset($sistema['sistema']['fichas'], $sistema['modulos'])) return $sistema;
        $fichas = json_decode($sistema['sistema']['fichas'], true) ?: [];
        $estados = json_decode($sistema['sistema']['estados'] ?? '', true) ?: [];
        $conCodigo = json_decode($sistema['sistema']['codigos'] ?? '', true) ?: [];
        foreach ($sistema['modulos'] as $codigo => &$m) {
            // Los registros de esos módulos se ven como "código - nombre". La clave que los acompaña en cada fila no cambia
            foreach ($conCodigo ? $m['columnasFormulario'] ?? [] : [] as $i => $c) {
                if (in_array($c['options']['modulo'] ?? null, $conCodigo, true)) $m['columnasFormulario'][$i]['options']['mostrar'] = self::CON_CODIGO;
            }
            $m['pestanas'] = self::pestanas($m, $fichas[$codigo]['pestanas'] ?? [], isset($estados[$codigo]), ($sistema['sistema']['auditoria'] ?? '') === 'true');
        }
        unset($m);
        return $sistema;
    }

    /** Las pestañas del registro como las arma js/ficha.js: Registro con los campos que no están en otra, las de su ficha y las del sistema. */
    private static function pestanas(array $modulo, array $propias, $conEstados, $conHistorial) {
        $aparte = array_merge([], ...array_map(function ($p) { return $p['campos'] ?? []; }, $propias));
        $lista = [['nombre' => 'Registro', 'campos' => array_values(array_diff(array_column($modulo['columnasFormulario'] ?? [], 'name'), $aparte))]];
        $lista = array_merge($lista, $propias, $conEstados ? [['nombre' => 'Estados']] : [], $conHistorial ? [['nombre' => 'Historial']] : []);
        return array_map(function ($p) {
            return ['clave' => $p['nombre'], 'nombre' => $p['nombre'], 'visible' => true, 'campos' => $p['campos'] ?? null, 'modulo' => $p['modulo'] ?? null, 'columnas' => null];
        }, $lista);
    }

    /** Agrega a cada pestaña de otro módulo las columnas que puede mostrar, para diseñarla: "posibles" => [{campo, nombre}]. */
    public static function conPosibles($codigo, array $sistema) {
        $modulo = $sistema['modulos'][$codigo];
        $propias = array_column((json_decode($sistema['sistema']['fichas'] ?? '', true) ?: [])[$codigo]['pestanas'] ?? [], null, 'nombre');
        foreach ($modulo['pestanas'] ?? [] as $i => $p) {
            if (!isset($p['modulo'], $sistema['modulos'][$p['modulo']])) continue;
            $o = self::original($sistema['modulos'][$p['modulo']]);
            $modulo['pestanas'][$i]['posibles'] = [];
            foreach ($o['columnas'] as $campo => $c) {
                if ($c['de'] !== $propias[$p['clave']]['por']) $modulo['pestanas'][$i]['posibles'][] = ['campo' => (string)$campo, 'nombre' => $o['campos'][$c['de']]['nombre']];
            }
        }
        return $modulo;
    }

    public static function guardados(PDO $config, $tenantId) {
        $stmt = $config->prepare(SQLQueries::diseno()['obtener']);
        $stmt->execute(['tenant_id' => $tenantId]);
        return json_decode((string)$stmt->fetchColumn(), true) ?: [];
    }

    public static function escribir(PDO $config, $tenantId, array $disenos) {
        $config->prepare(SQLQueries::diseno()['guardar'])->execute(['tenant_id' => $tenantId, 'valor' => json_encode((object)$disenos, JSON_UNESCAPED_UNICODE)]);
    }

    /** Dentro de una transacción: dos cambios a la vez van uno después del otro. */
    public static function bloquear(PDO $config, $tenantId) {
        $config->prepare(SQLQueries::diseno()['bloquear'])->execute(['tenant_id' => $tenantId]);
    }

    /** Un rol que se elimina y se vuelve a crear parte sin diseño propio. */
    public static function quitarRol(PDO $config, $tenantId, $rolId) {
        self::bloquear($config, $tenantId);
        $disenos = self::guardados($config, $tenantId);
        $antes = $disenos;
        foreach ($disenos as &$d) unset($d['roles'][$rolId]);
        unset($d);
        if ($disenos !== $antes) self::escribir($config, $tenantId, $disenos);
    }

    private static function rol(PDO $config, $tenantId, $usuarioId) {
        $stmt = $config->prepare(SQLQueries::usuarios()['rol_id']);
        $stmt->execute(['usuario_id' => $usuarioId, 'tenant_id' => $tenantId]);
        return (int)$stmt->fetchColumn();
    }

    /** Campos del módulo que la persona no puede ver de ninguna forma. */
    public static function noDisponibles(PDO $config, $tenantId, $modulo, $usuarioId) {
        $d = self::guardados($config, $tenantId)[$modulo] ?? null;
        if (!$d) return [];
        $delRol = $d['roles'][self::rol($config, $tenantId, $usuarioId)]['campos'] ?? [];
        $campos = [];
        foreach ($delRol + ($d['todos']['campos'] ?? []) as $clave => $_) {
            if (($delRol[$clave]['estado'] ?? $d['todos']['campos'][$clave]['estado'] ?? null) === 'no_disponible') $campos[] = $clave;
        }
        return $campos;
    }

    /** Un bloque del panel o un aviso usa alguno de esos campos. */
    public static function usa(array $bloque, array $campos) {
        if (!$campos) return false;
        $usados = [$bloque['campoFecha'] ?? null, $bloque['campo'] ?? null, $bloque['hijos'] ?? null];
        // Con hijos, lo que se suma y agrupa es de las filas hijas
        if (!isset($bloque['hijos'])) array_push($usados, $bloque['sumar'] ?? null, $bloque['promediar'] ?? null, $bloque['agrupar'] ?? null);
        // En el mapa es un campo; con "tabla", es el de otro módulo
        if (is_string($bloque['mostrar'] ?? null) && !isset($bloque['tabla'])) $usados[] = $bloque['mostrar'];
        if (is_array($bloque['mostrar'] ?? null)) $usados = array_merge($usados, $bloque['mostrar']);
        foreach (['filtro', 'destacar'] as $clave) {
            $condiciones = $bloque[$clave] ?? [];
            foreach (is_array($condiciones[0] ?? null) ? $condiciones : [$condiciones] as $c) $usados[] = $c[0] ?? null;
        }
        return (bool)array_intersect($campos, array_filter($usados, 'is_string'));
    }

    /** Claves que se quitan de cada fila: el campo y, si es de otro módulo, el nombre que lo acompaña. */
    public static function clavesOcultas(array $modulo) {
        $claves = [];
        foreach ($modulo['noDisponibles'] ?? [] as $c) array_push($claves, $c['name'], self::columnaDe($c));
        return array_flip($claves);
    }

    /** Columnas que parecen una clave: no se envían al navegador si no son un campo del módulo. */
    const SECRETOS = '/(password|passwd|contrasena|secret|(^|_)token(_|$)|(^|_)hash(_|$)|(^|_)pin$)/';

    /** Una fila sin las claves que tenga su tabla y sin los campos no disponibles para la persona. */
    public static function visible(array $fila, array $modulo) {
        $propias = array_flip(array_merge(array_column($modulo['columnasFormulario'] ?? [], 'name'), array_column($modulo['columnasTablas'] ?? [], 'field')));
        return array_filter(array_diff_key($fila, self::clavesOcultas($modulo)), function ($c) use ($propias) { return isset($propias[$c]) || !preg_match(self::SECRETOS, $c); }, ARRAY_FILTER_USE_KEY);
    }

    /** Si la persona puede escribir en ese campo; $creando porque algunos se llenan solo al crear. */
    public static function seEscribe(array $campo, $creando) {
        return empty($campo['oculto']) && (empty($campo['bloqueado']) || ($creando && !empty($campo['pedirAlCrear'])));
    }

    /** Lo que recibe el navegador. */
    public static function paraNavegador(array $modulo) {
        unset($modulo['noDisponibles']);
        return $modulo;
    }

    /** $rol: id, o null para ver el diseño de todos. */
    public static function aplicar(array $modulo, array $d, $rol) {
        if (empty($d['nombres']) && empty($d['nombresPestanas']) && empty($d['todos']) && empty($d['roles'][$rol ?? ''])) return $modulo;
        $pantalla = self::pantalla($modulo, $d, $rol);
        foreach (self::enPestanaOculta($pantalla) as $clave) {
            if ($pantalla['campos'][$clave]['estado'] !== 'no_disponible') $pantalla['campos'][$clave]['estado'] = 'oculto';
        }
        $formulario = array_column($modulo['columnasFormulario'] ?? [], null, 'name');
        $columnas = array_column($modulo['columnasTablas'] ?? [], null, 'field');
        $campos = $no = [];
        foreach ($pantalla['campos'] as $clave => $p) {
            $estado = $p['estado'];
            if ($p['soloListado']) {
                if ($estado === 'no_disponible') $no[] = ['name' => $clave, 'type' => null];
                continue;
            }
            $c = $formulario[$clave];
            $sinValor = self::exigeValor($c);
            $c['label'] = $p['nombre'];
            $c['anchoColumnas'] = $p['ancho'];
            $c['filaNueva'] = $p['fila'];
            if ($estado === 'obligatorio' && empty($c['required'])) {
                $c['required'] = $c['exigido'] = true;
            } elseif ($estado === 'lectura' && $c['type'] !== 'solo_lectura') {
                $c['bloqueado'] = true;
                if ($sinValor) $c['pedirAlCrear'] = true;
                else $c['required'] = false;
            } elseif ($estado === 'oculto' || $estado === 'no_disponible') {
                $c['oculto'] = true;
                $c['required'] = false;
                if ($sinValor) $c['sinValor'] = true;
            }
            if ($estado === 'no_disponible') $no[] = $c;
            else $campos[] = $c;
        }
        $lista = [];
        foreach ($pantalla['columnas'] as $campo => $p) {
            $origen = $pantalla['campos'][$p['de']];
            if (!$p['visible'] || $origen['estado'] === 'no_disponible') continue;
            $columna = $columnas[$campo] ?? ['field' => $campo, 'title' => $origen['nombre'], 'sortable' => true, 'width' => null,
                'align' => $origen['tipo'] === 'number' ? 'right' : 'left', 'editableInline' => false, 'tipoEditor' => null, 'validacionInline' => null];
            if (isset($d['nombres'][$p['de']])) $columna['title'] = $origen['nombre'];
            if (in_array($origen['estado'], ['lectura', 'oculto'], true)) $columna['editableInline'] = false;
            $lista[] = $columna;
        }
        if (isset($columnas['operate'])) $lista[] = $columnas['operate'];
        return ['columnasFormulario' => $campos, 'columnasTablas' => $lista, 'pestanas' => array_values($pantalla['pestanas']), 'disenado' => true] + ($no ? ['noDisponibles' => $no] : []) + $modulo;
    }

    /** Campos del formulario que están en una pestaña oculta. */
    private static function enPestanaOculta(array $pantalla) {
        $claves = [];
        foreach ($pantalla['pestanas'] as $p) {
            if (!$p['visible']) $claves = array_merge($claves, array_intersect($p['campos'] ?? [], array_keys($pantalla['campos'])));
        }
        return $claves;
    }

    // ---------------------------------------------------------------- Pantalla completa y diferencias

    /** Pantalla como la dejó la configuración: ['campos' => [clave => ...], 'columnas' => [columna => ...]], en su orden. También 'pestanas' => [clave => ...]. */
    public static function original(array $modulo) {
        $campos = $columnas = $columnaDe = [];
        foreach ($modulo['columnasFormulario'] ?? [] as $c) {
            $columnaDe[$c['name']] = self::columnaDe($c);
            $campos[$c['name']] = ['clave' => $c['name'], 'nombre' => $c['label'], 'tipo' => $c['type'],
                'estado' => $c['type'] === 'solo_lectura' ? 'lectura' : (!empty($c['required']) ? 'obligatorio' : 'opcional'),
                'ancho' => (int)$c['anchoColumnas'], 'fila' => (bool)$c['filaNueva'], 'soloListado' => false];
        }
        foreach ($modulo['columnasTablas'] ?? [] as $t) {
            $campo = $t['field'];
            if ($campo === 'operate') continue;
            $clave = isset($campos[$campo]) ? $campo : (array_search($campo, $columnaDe, true) ?: $campo);
            $campos += [$clave => ['clave' => $clave, 'nombre' => $t['title'], 'tipo' => null, 'estado' => 'opcional', 'ancho' => 1, 'fila' => false, 'soloListado' => true]];
            $columnas[$campo] = ['campo' => $campo, 'de' => $clave, 'visible' => true];
        }
        foreach ($campos as $clave => $p) {
            if (in_array($p['tipo'], self::EN_LISTADO, true) && !in_array($clave, array_column($columnas, 'de'), true)) {
                $columnas[$columnaDe[$clave]] = ['campo' => $columnaDe[$clave], 'de' => $clave, 'visible' => false];
            }
        }
        return ['campos' => $campos, 'columnas' => $columnas, 'pestanas' => array_column($modulo['pestanas'] ?? [], null, 'clave')];
    }

    /** La original, con los nombres, el diseño de todos y el del rol puestos encima. */
    public static function pantalla(array $modulo, array $d, $rol) {
        $original = self::original($modulo);
        $p = $original;
        foreach ($d['nombres'] ?? [] as $clave => $nombre) {
            if (isset($p['campos'][$clave])) $p['campos'][$clave]['nombre'] = $nombre;
        }
        foreach ($d['nombresPestanas'] ?? [] as $clave => $nombre) {
            if (isset($p['pestanas'][$clave])) $p['pestanas'][$clave]['nombre'] = $nombre;
        }
        foreach ([$d['todos'] ?? [], $rol === null ? [] : ($d['roles'][$rol] ?? [])] as $cambios) {
            foreach ($cambios['campos'] ?? [] as $clave => $c) {
                if (isset($p['campos'][$clave])) $p['campos'][$clave] = array_intersect_key($c, ['estado' => 1, 'ancho' => 1, 'fila' => 1]) + $p['campos'][$clave];
            }
            foreach ($cambios['columnas'] ?? [] as $campo => $visible) {
                if (isset($p['columnas'][$campo])) $p['columnas'][$campo]['visible'] = $visible;
            }
            foreach ($cambios['pestanas'] ?? [] as $clave => $visible) {
                if (isset($p['pestanas'][$clave])) $p['pestanas'][$clave]['visible'] = $visible;
            }
            foreach ($cambios['columnasPestanas'] ?? [] as $clave => $columnas) {
                if (isset($p['pestanas'][$clave])) $p['pestanas'][$clave]['columnas'] = $columnas;
            }
            $p['campos'] = self::ordenar($p['campos'], $cambios['ordenCampos'] ?? []);
            $p['columnas'] = self::ordenar($p['columnas'], $cambios['ordenColumnas'] ?? []);
            $p['pestanas'] = self::ordenar($p['pestanas'], $cambios['ordenPestanas'] ?? []);
        }
        foreach ($p['pestanas'] as &$x) { // un campo que se eliminó del otro módulo
            if (isset($x['columnas'], $x['posibles'])) $x['columnas'] = array_values(array_intersect($x['columnas'], array_column($x['posibles'], 'campo'))) ?: null;
        }
        unset($x);
        // Si después la base pasó a exigir un campo, no puede quedar opcional
        foreach ($p['campos'] as $clave => &$c) {
            if ($c['estado'] === 'opcional' && $original['campos'][$clave]['estado'] !== 'opcional') $c['estado'] = $original['campos'][$clave]['estado'];
        }
        unset($c);
        return $p;
    }

    /** Lo que no está en $orden, por ejemplo un campo agregado después, queda a continuación del que tenía antes. */
    private static function ordenar(array $porClave, array $orden) {
        if (!$orden) return $porClave;
        $claves = array_values(array_filter($orden, function ($k) use ($porClave) { return isset($porClave[$k]); }));
        $anterior = null;
        foreach (array_keys($porClave) as $k) {
            if (!in_array($k, $claves, true)) array_splice($claves, $anterior === null ? 0 : array_search($anterior, $claves, true) + 1, 0, [$k]);
            $anterior = $k;
        }
        return array_replace(array_flip($claves), $porClave);
    }

    /** Diseño del módulo con $nueva como pantalla de $rol, o de todos si es null. */
    public static function con(array $modulo, array $d, $rol, array $nueva) {
        $original = self::original($modulo);
        foreach ($nueva['campos'] as $clave => $c) {
            unset($d['nombres'][$clave]);
            if ($c['nombre'] !== $original['campos'][$clave]['nombre']) $d['nombres'][$clave] = $c['nombre'];
        }
        foreach ($nueva['pestanas'] as $clave => $c) {
            unset($d['nombresPestanas'][$clave]);
            if ($c['nombre'] !== $original['pestanas'][$clave]['nombre']) $d['nombresPestanas'][$clave] = $c['nombre'];
        }
        $base = $rol === null ? $original : self::pantalla($modulo, ['todos' => $d['todos'] ?? []], null);
        $cambios = [];
        foreach ($nueva['campos'] as $clave => $c) {
            foreach (['estado', 'ancho', 'fila'] as $k) {
                if ($c[$k] !== $base['campos'][$clave][$k]) $cambios['campos'][$clave][$k] = $c[$k];
            }
        }
        foreach ($nueva['columnas'] as $campo => $c) {
            if ($c['visible'] !== $base['columnas'][$campo]['visible']) $cambios['columnas'][$campo] = $c['visible'];
        }
        foreach ($nueva['pestanas'] as $clave => $c) {
            if ($c['visible'] !== $base['pestanas'][$clave]['visible']) $cambios['pestanas'][$clave] = $c['visible'];
            if ($c['columnas'] !== $base['pestanas'][$clave]['columnas']) $cambios['columnasPestanas'][$clave] = $c['columnas'];
        }
        foreach (['campos' => 'ordenCampos', 'columnas' => 'ordenColumnas', 'pestanas' => 'ordenPestanas'] as $parte => $clave) {
            if (array_keys($nueva[$parte]) !== array_keys($base[$parte])) $cambios[$clave] = array_keys($nueva[$parte]);
        }
        if ($rol === null) $d['todos'] = $cambios;
        elseif ($cambios) $d['roles'][$rol] = $cambios;
        else unset($d['roles'][$rol]);
        return $d;
    }

    // ---------------------------------------------------------------- Revisar

    /**
     * Estados que no se pueden elegir y por qué: [clave => [estado => motivo]].
     * $contexto: crea (quien usa el diseño puede crear registros), propio (el módulo guarda con un SP propio),
     *   estado y fecha (campos de los estados y del calendario), nombres [campo => módulo que lo muestra] y sinLeer (config/ConConsultas.php).
     */
    public static function impedidos(array $modulo, array $contexto) {
        $salida = [];
        $formulario = array_column($modulo['columnasFormulario'] ?? [], null, 'name');
        foreach (self::original($modulo)['campos'] as $clave => $p) {
            $no = [];
            $c = $formulario[$clave] ?? null;
            if ($p['soloListado']) {
                $no = array_fill_keys(['obligatorio', 'lectura', 'oculto'], 'No está en el formulario');
                if ($clave === 'id') $no['no_disponible'] = 'El sistema lo necesita para abrir el registro';
            } elseif ($c['type'] === 'solo_lectura') {
                $no = array_fill_keys(['obligatorio', 'opcional'], 'Este campo se llena solo');
            } elseif (!empty($c['required'])) {
                $no['opcional'] = 'Es obligatorio en la base de datos';
                if ($contexto['crea'] && self::exigeValor($c)) {
                    $no['oculto'] = $no['no_disponible'] = 'Es obligatorio y no tiene un valor por defecto: sin él no se podría crear un registro';
                }
            }
            if ($contexto['propio'] && in_array($p['tipo'], ['relation-1n', 'relation-mm'], true)) {
                $no += array_fill_keys(['lectura', 'oculto', 'no_disponible'], 'El guardado de este módulo necesita la lista completa');
            }
            if (in_array($clave, $contexto['sinLeer'] ?? [], true)) $no += array_fill_keys(['lectura', 'oculto', 'no_disponible'], 'El sistema no entrega el valor que tiene guardado: al modificar un registro se perdería');
            if ($clave === $contexto['estado']) $no += ['no_disponible' => 'Los botones para cambiar el estado lo necesitan'];
            if ($clave === $contexto['fecha']) $no += ['no_disponible' => 'El calendario lo necesita'];
            if (isset($contexto['nombres'][$clave])) $no += ['no_disponible' => "Es el nombre que se muestra en {$contexto['nombres'][$clave]}"];
            if ($no) $salida[$clave] = $no;
        }
        return $salida;
    }

    /** Pestañas que no se pueden ocultar y por qué, según lo que devolvió impedidos(). */
    public static function pestanasImpedidas(array $modulo, array $impedidos) {
        $salida = [];
        $original = self::original($modulo);
        foreach ($original['pestanas'] as $clave => $p) {
            foreach ($p['campos'] ?? [] as $campo) {
                if (isset($impedidos[$campo]['oculto'])) $salida[$clave] = $salida[$clave] ?? "{$original['campos'][$campo]['nombre']}: {$impedidos[$campo]['oculto']}";
            }
        }
        return $salida;
    }

    /** Pantalla que mandó el navegador, revisada. Lanza InvalidArgumentException con el motivo. */
    public static function revisar($entrada, array $modulo, array $impedidos) {
        $original = self::original($modulo);
        $nueva = ['campos' => [], 'columnas' => [], 'pestanas' => []];
        foreach (['campos' => 'clave', 'columnas' => 'campo', 'pestanas' => 'clave'] as $parte => $llave) {
            $lista = $entrada[$parte] ?? null;
            $claves = is_array($lista) ? array_map(function ($x) use ($llave) { return is_array($x) && is_string($x[$llave] ?? null) ? $x[$llave] : ''; }, $lista) : [];
            if (count($claves) !== count($original[$parte]) || array_diff(array_keys($original[$parte]), $claves)) {
                throw new InvalidArgumentException('Los campos del módulo cambiaron. Hay que abrir el diseño de nuevo');
            }
            foreach (array_values($lista) as $i => $x) $nueva[$parte][$claves[$i]] = $x;
        }
        foreach ($nueva['campos'] as $clave => &$c) {
            $o = $original['campos'][$clave];
            $nombre = self::nombreValido($c['nombre'] ?? null, "El nombre de \"{$o['nombre']}\"");
            $estado = $c['estado'] ?? null;
            if (!in_array($estado, self::ESTADOS, true) || !in_array($c['ancho'] ?? null, [1, 2, 3, 4], true) || !is_bool($c['fila'] ?? null)) {
                throw new InvalidArgumentException("Los datos de \"$nombre\" no son válidos");
            }
            if (isset($impedidos[$clave][$estado])) throw new InvalidArgumentException("$nombre: {$impedidos[$clave][$estado]}");
            $c = ['nombre' => $nombre, 'estado' => $estado, 'ancho' => $c['ancho'], 'fila' => $c['fila']] + $o;
        }
        unset($c);
        $visibles = 0;
        foreach ($nueva['columnas'] as $campo => &$c) {
            if (!is_bool($c['visible'] ?? null)) throw new InvalidArgumentException('Las columnas del listado no son válidas');
            $c = ['visible' => $c['visible']] + $original['columnas'][$campo];
            if ($c['visible'] && $nueva['campos'][$c['de']]['estado'] !== 'no_disponible') $visibles++;
        }
        unset($c);
        if (!$visibles) throw new InvalidArgumentException('Debe quedar al menos una columna en el listado');
        $impedidas = self::pestanasImpedidas($modulo, $impedidos);
        $nombres = ['listado'];
        foreach ($nueva['pestanas'] as $clave => &$p) {
            $nombre = self::nombreValido($p['nombre'] ?? null, "El nombre de la pestaña \"$clave\"");
            if (!is_bool($p['visible'] ?? null)) throw new InvalidArgumentException("Los datos de la pestaña \"$nombre\" no son válidos");
            if (!$p['visible'] && isset($impedidas[$clave])) throw new InvalidArgumentException("La pestaña $nombre no se puede ocultar. {$impedidas[$clave]}");
            if (in_array(mb_strtolower($nombre), $nombres, true)) throw new InvalidArgumentException("Hay dos pestañas que se llaman $nombre");
            $nombres[] = mb_strtolower($nombre);
            $columnas = $p['columnas'] ?? null;
            if ($columnas !== null && (!is_array($columnas) || !$columnas || array_filter($columnas, 'is_string') !== $columnas || count(array_unique($columnas)) !== count($columnas)
                || array_diff($columnas, array_column($original['pestanas'][$clave]['posibles'] ?? [], 'campo')))) {
                throw new InvalidArgumentException("Las columnas de la pestaña \"$nombre\" no son válidas. Debe quedar al menos una");
            }
            $p = ['nombre' => $nombre, 'visible' => $p['visible'], 'columnas' => $columnas === null ? null : array_values($columnas)] + $original['pestanas'][$clave];
        }
        unset($p);
        $ocultos = self::enPestanaOculta($nueva);
        $enFormulario = array_filter($nueva['campos'], function ($c) use ($ocultos) { return !$c['soloListado'] && !in_array($c['clave'], $ocultos, true) && !in_array($c['estado'], ['oculto', 'no_disponible'], true); });
        if (!$enFormulario && array_filter($original['campos'], function ($c) { return !$c['soloListado']; })) {
            throw new InvalidArgumentException('Debe quedar al menos un campo en el formulario');
        }
        return $nueva;
    }

    /** Nombre de un campo escrito por la persona, sin espacios de más. */
    public static function nombreValido($texto, $cual) {
        $nombre = is_string($texto) ? trim(preg_replace('/\s+/u', ' ', $texto)) : '';
        if ($nombre === '' || mb_strlen($nombre) > self::NOMBRE_MAXIMO || preg_match('/[<>"]/', $nombre)) {
            throw new InvalidArgumentException("$cual debe tener entre 1 y " . self::NOMBRE_MAXIMO . ' caracteres, sin < > ni comillas');
        }
        return $nombre;
    }

    /** Diseño de un módulo sin lo que decía de un campo que se elimina. */
    public static function sinCampo(array $d, $clave, $columna) {
        unset($d['nombres'][$clave]);
        $limpiar = function (array $cambios) use ($clave, $columna) {
            unset($cambios['campos'][$clave], $cambios['columnas'][$columna]);
            foreach (['ordenCampos' => $clave, 'ordenColumnas' => $columna] as $k => $x) {
                if (isset($cambios[$k])) $cambios[$k] = array_values(array_diff($cambios[$k], [$x]));
            }
            return array_filter($cambios);
        };
        if (isset($d['todos'])) $d['todos'] = $limpiar($d['todos']);
        if (isset($d['roles'])) $d['roles'] = array_filter(array_map($limpiar, $d['roles']));
        $d['version'] = ($d['version'] ?? 0) + 1;
        return $d;
    }

    /** Diseño de un módulo en el que un campo pasa a llamarse de otra forma en la base. */
    public static function renombrar(array $d, $clave, $nueva, $columna, $columnaNueva) {
        $cambiar = function (array $x, $a, $b) { return array_combine(array_map(function ($k) use ($a, $b) { return (string)$k === $a ? $b : $k; }, array_keys($x)), $x); };
        $enLista = function (array $x, $a, $b) { return array_map(function ($k) use ($a, $b) { return $k === $a ? $b : $k; }, $x); };
        if (isset($d['nombres'])) $d['nombres'] = $cambiar($d['nombres'], $clave, $nueva);
        $uno = function (array $c) use ($cambiar, $enLista, $clave, $nueva, $columna, $columnaNueva) {
            if (isset($c['campos'])) $c['campos'] = $cambiar($c['campos'], $clave, $nueva);
            if (isset($c['columnas'])) $c['columnas'] = $cambiar($c['columnas'], $columna, $columnaNueva);
            if (isset($c['ordenCampos'])) $c['ordenCampos'] = $enLista($c['ordenCampos'], $clave, $nueva);
            if (isset($c['ordenColumnas'])) $c['ordenColumnas'] = $enLista($c['ordenColumnas'], $columna, $columnaNueva);
            return $c;
        };
        if (isset($d['todos'])) $d['todos'] = $uno($d['todos']);
        if (isset($d['roles'])) $d['roles'] = array_map($uno, $d['roles']);
        $d['version'] = ($d['version'] ?? 0) + 1;
        return $d;
    }

    /** En el diseño de otro módulo, la columna de una pestaña que muestra a este. $pestanas: las claves de esas pestañas. */
    public static function renombrarEnPestanas(array $d, array $pestanas, $columna, $columnaNueva) {
        $antes = $d;
        $uno = function (array $c) use ($pestanas, $columna, $columnaNueva) {
            foreach ($pestanas as $p) {
                if (isset($c['columnasPestanas'][$p])) $c['columnasPestanas'][$p] = array_map(function ($x) use ($columna, $columnaNueva) { return $x === $columna ? $columnaNueva : $x; }, $c['columnasPestanas'][$p]);
            }
            return $c;
        };
        if (isset($d['todos'])) $d['todos'] = $uno($d['todos']);
        if (isset($d['roles'])) $d['roles'] = array_map($uno, $d['roles']);
        if ($d !== $antes) $d['version'] = ($d['version'] ?? 0) + 1;
        return $d;
    }

    /** Diseño de un módulo sin lo que decía de una pestaña que se quita. */
    public static function sinPestana(array $d, $clave) {
        unset($d['nombresPestanas'][$clave]);
        $limpiar = function (array $cambios) use ($clave) {
            unset($cambios['pestanas'][$clave], $cambios['columnasPestanas'][$clave]);
            if (isset($cambios['ordenPestanas'])) $cambios['ordenPestanas'] = array_values(array_diff($cambios['ordenPestanas'], [$clave]));
            return array_filter($cambios);
        };
        if (isset($d['todos'])) $d['todos'] = $limpiar($d['todos']);
        if (isset($d['roles'])) $d['roles'] = array_filter(array_map($limpiar, $d['roles']));
        $d['version'] = ($d['version'] ?? 0) + 1;
        return $d;
    }

    /** Diferencias entre dos pantallas, en texto, para la auditoría: [[campo => antes], [campo => después]]. */
    public static function resumen(array $antes, array $despues) {
        $describir = function (array $p) {
            $textos = [];
            $columnas = array_column($p['columnas'], 'visible', 'de');
            foreach ($p['campos'] as $clave => $c) {
                $partes = $c['soloListado'] ? ($c['estado'] === 'no_disponible' ? ['no disponible'] : []) : [str_replace('_', ' ', $c['estado'])];
                if (!$c['soloListado']) $partes[] = $c['ancho'] === 1 ? 'ancho completo' : "{$c['ancho']} por fila";
                if ($c['fila']) $partes[] = 'empieza fila';
                if (isset($columnas[$clave])) $partes[] = $columnas[$clave] ? 'en el listado' : 'fuera del listado';
                $textos[$clave] = "\"{$c['nombre']}\", " . implode(', ', $partes);
            }
            foreach ($p['pestanas'] as $clave => $x) $textos["Pestaña $clave"] = "\"{$x['nombre']}\", " . ($x['visible'] ? 'visible' : 'oculta') . (isset($x['columnas']) ? ', columnas: ' . implode(', ', $x['columnas']) : '');
            $textos['Orden de las pestañas'] = implode(', ', array_column($p['pestanas'], 'nombre'));
            $nombres = function (array $claves) use ($p) { return implode(', ', array_map(function ($k) use ($p) { return $p['campos'][$k]['nombre']; }, $claves)); };
            return $textos + ['Orden del formulario' => $nombres(array_keys(array_filter($p['campos'], function ($c) { return !$c['soloListado']; }))),
                'Orden del listado' => $nombres(array_column($p['columnas'], 'de'))];
        };
        list($a, $b) = [$describir($antes), $describir($despues)];
        return [array_diff_assoc($a, $b), array_diff_assoc($b, $a)];
    }

    // ----------------------------------------------------------------

    /** La base lo exige y nada lo llena si no está en la pantalla. */
    private static function exigeValor(array $c) {
        return !empty($c['required']) && $c['type'] !== 'checkbox' && (string)($c['default'] ?? '') === '';
    }

    /** Columna del listado que muestra un campo: dueno_id se ve como dueno_nombre. */
    public static function columnaDe(array $c) {
        return $c['type'] === 'select' && !empty($c['options']['modulo'])
            ? preg_replace('/_id$/', '', $c['name']) . '_' . ($c['options']['campoNombre'] ?? 'nombre') : $c['name'];
    }
}
