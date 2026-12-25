<?php
/**
 * Filtros de los listados. Un filtro es una lista de condiciones [campo, operador, valor] que deben cumplirse todas.
 * Los campos son las columnas configuradas del listado, así que no se puede filtrar por algo que no se muestra.
 * La condición avanzada es ['', 'sql', texto] y se interpreta en ExpresionFiltro; se suma a las demás.
 * Se aplican sobre las filas ya listadas: sirven igual para los módulos con SP genéricos y con SP propios.
 */
require_once __DIR__ . '/Panel.php';
require_once __DIR__ . '/ExpresionFiltro.php';

class Filtros {
    const MAXIMO = 20; // condiciones por filtro
    const OPERADORES = [
        'texto' => ['contiene', 'no_contiene', '=', 'vacio', 'no_vacio'],
        'numero' => ['<=', '>=', '=', '<>', 'entre', 'vacio', 'no_vacio'],
        'fecha' => ['periodo', '=', '>=', '<=', 'entre', 'vacio', 'no_vacio'],
        'lista' => ['en', 'no_en', 'vacio', 'no_vacio'],
        'si_no' => ['='],
    ];

    /** Campos por los que se puede filtrar: [columna => [campo, etiqueta, tipo, opciones, clave]]. */
    public static function campos(PDO $datos, $codigo, array $modulo) {
        $stmt = $datos->prepare(SQLQueries::filtros()['tipos']);
        $stmt->execute(['tabla' => $codigo]);
        $deLaBase = $stmt->fetchAll(PDO::FETCH_KEY_PAIR);
        $formulario = array_column($modulo['columnasFormulario'] ?? [], null, 'name');
        $campos = [];
        foreach ($modulo['columnasTablas'] ?? [] as $columna) {
            $campo = $columna['field'];
            $f = $formulario[$campo] ?? null;
            $tipoForm = $f['type'] ?? null;
            if ($campo === 'operate' || $campo === 'id' || in_array($tipoForm, ['file', 'password', 'ubicacion'], true)) continue;
            $def = ['campo' => $campo, 'etiqueta' => $columna['title'] ?? $campo, 'tipo' => self::tipo($tipoForm, $deLaBase[$campo] ?? '')];
            $opciones = $f['options'] ?? null;
            if (in_array($tipoForm, ['select', 'solo_lectura'], true) && is_array($opciones) && isset($opciones[0]['value'])) {
                $def['tipo'] = 'lista';
                $def['opciones'] = array_map(function ($o) { return ['valor' => (string)$o['value'], 'texto' => (string)$o['text']]; }, $opciones);
            }
            // dueno_nombre muestra lo elegido en dueno_id: se ofrece como lista y se compara por el id
            foreach ($formulario as $nombre => $c) {
                if ($c['type'] !== 'select' || empty($c['options']['modulo']) || !preg_match('/_id$/', $nombre)) continue;
                if ($campo === substr($nombre, 0, -2) . ($c['options']['campoNombre'] ?? 'nombre') || $campo === $nombre) {
                    $def['tipo'] = 'lista';
                    $def['clave'] = $nombre;
                }
            }
            $campos[$campo] = $def;
        }
        return $campos;
    }

    private static function tipo($formulario, $base) {
        if ($formulario === 'checkbox' || $base === 'boolean') return 'si_no';
        if (in_array($formulario, ['date', 'datetime', 'datetime-local'], true) || $base === 'date' || strpos($base, 'timestamp') === 0) return 'fecha';
        if ($formulario === 'number' || in_array($base, ['integer', 'bigint', 'smallint', 'numeric', 'real', 'double precision'], true)) return 'numero';
        return 'texto';
    }

    /** Devuelve las condiciones revisadas. Lanza InvalidArgumentException si alguna no sirve. */
    public static function revisar($condiciones, array $campos) {
        if (!is_array($condiciones) || $condiciones !== array_values($condiciones) || count($condiciones) > self::MAXIMO) {
            throw new InvalidArgumentException('El filtro no es válido');
        }
        return array_map(function ($c) use ($campos) {
            if (!is_array($c) || !is_string($c[0] ?? null) || !is_string($c[1] ?? null)) {
                throw new InvalidArgumentException('El filtro no es válido');
            }
            list($campo, $op) = $c;
            if ($campo === '' && $op === 'sql') {
                new ExpresionFiltro($c[2] ?? null, $campos);
                return ['', 'sql', trim($c[2])];
            }
            $def = $campos[$campo] ?? null;
            if (!$def) throw new InvalidArgumentException("El filtro usa el campo '$campo', que no está en este listado");
            if (!in_array($op, self::OPERADORES[$def['tipo']], true)) {
                throw new InvalidArgumentException("La condición no corresponde a {$def['etiqueta']}");
            }
            if ($op === 'vacio' || $op === 'no_vacio') return [$campo, $op];
            $valor = $c[2] ?? null;
            if (!self::valorValido($def['tipo'], $op, $valor)) {
                throw new InvalidArgumentException("Falta un valor válido para {$def['etiqueta']}");
            }
            return [$campo, $op, $valor];
        }, $condiciones);
    }

    /** Columnas visibles y orden que guarda un filtro. Lanza InvalidArgumentException si algo no está en el listado. */
    public static function revisarVista($vista, array $modulo) {
        $columnas = is_array($vista) ? ($vista['columnas'] ?? []) : null;
        if (!is_array($columnas) || $columnas !== array_values(array_filter($columnas, 'is_string')) || count($columnas) !== count(array_unique($columnas))) {
            throw new InvalidArgumentException('Las columnas elegidas no son válidas');
        }
        $orden = $vista['orden'] ?? null;
        if ($orden !== null && (!is_array($orden) || !is_string($orden[0] ?? null) || !in_array($orden[1] ?? null, ['asc', 'desc'], true))) {
            throw new InvalidArgumentException('El orden elegido no es válido');
        }
        $limpia = array_filter(['columnas' => $columnas, 'orden' => $orden ? [$orden[0], $orden[1]] : null]);
        if ($limpia !== self::vistaVigente($limpia, $modulo)) {
            throw new InvalidArgumentException('Una de las columnas elegidas no está en este listado');
        }
        return $limpia;
    }

    /** Lo que sigue sirviendo de una vista guardada, si el listado cambió de columnas. */
    public static function vistaVigente(array $vista, array $modulo) {
        $todas = array_diff(array_column($modulo['columnasTablas'] ?? [], 'field'), ['operate']);
        $columnas = array_values(array_intersect($vista['columnas'] ?? [], $todas));
        $orden = in_array($vista['orden'][0] ?? null, $todas, true) ? $vista['orden'] : null;
        return array_filter(['columnas' => $columnas, 'orden' => $orden]);
    }

    private static function valorValido($tipo, $op, $v) {
        if ($op === 'periodo') return in_array($v, Panel::PERIODOS, true);
        if ($tipo === 'lista') {
            return is_array($v) && $v && count($v) <= 500 && $v === array_values($v) && $v === array_filter($v, 'is_string');
        }
        if ($op === 'entre') {
            return is_array($v) && count($v) === 2 && isset($v[0], $v[1])
                && self::valorValido($tipo, '=', $v[0]) && self::valorValido($tipo, '=', $v[1]) && $v[0] <= $v[1];
        }
        switch ($tipo) {
            case 'numero': return is_int($v) || is_float($v);
            case 'si_no': return is_bool($v);
            case 'fecha': return is_string($v) && preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $v, $p) && checkdate((int)$p[2], (int)$p[3], (int)$p[1]);
        }
        return is_string($v) && trim($v) !== '' && mb_strlen($v) <= 200;
    }

    public static function aplicar(array $filas, array $condiciones, array $campos) {
        if (!$condiciones || !$filas) return $filas;
        $pruebas = $expresiones = [];
        foreach ($condiciones as $c) {
            if ($c[1] === 'sql') {
                $expresiones[] = new ExpresionFiltro($c[2], $campos);
                continue;
            }
            $def = $campos[$c[0]];
            $op = $c[1];
            $valor = $c[2] ?? null;
            if ($op === 'periodo') {
                $hoy = new DateTimeImmutable('today', new DateTimeZone('America/Santiago'));
                $valor = array_map(function ($d) { return $d->format('Y-m-d'); }, Panel::fechas($valor, $hoy));
                $op = 'entre';
            }
            $pruebas[] = [self::clave($filas, $def), $def['tipo'], $op, $valor];
        }
        return array_values(array_filter($filas, function ($fila) use ($pruebas, $expresiones) {
            foreach ($pruebas as $p) {
                if (!self::cumple($fila[$p[0]] ?? null, $p[1], $p[2], $p[3])) return false;
            }
            foreach ($expresiones as $e) {
                if (!$e->cumple($fila)) return false;
            }
            return true;
        }));
    }

    /**
     * La condición avanzada requiere el permiso "avanzado". Sin él se puede usar la de un filtro guardado que la persona ve,
     * pero no escribir otra.
     */
    public static function permitido(array $condiciones, PDO $config, array $quien, $puedeAvanzado) {
        if ($puedeAvanzado) return true;
        $stmt = $config->prepare(SQLQueries::filtros()['usa_expresion']);
        foreach ($condiciones as $c) {
            if ($c[1] !== 'sql') continue;
            $stmt->execute($quien + ['condicion' => json_encode([$c], JSON_UNESCAPED_UNICODE)]);
            if (!$stmt->fetchColumn()) return false;
        }
        return true;
    }

    /** Lo que se puede elegir en un campo de tipo lista: sus opciones y los demás valores presentes en el listado. */
    public static function valores(array $filas, array $def) {
        $clave = self::clave($filas, $def);
        $valores = [];
        foreach ($filas as $f) {
            if (($f[$clave] ?? '') !== '') $valores[(string)$f[$clave]] = (string)($f[$def['campo']] ?? $f[$clave]);
        }
        natcasesort($valores);
        $valores = array_column($def['opciones'] ?? [], 'texto', 'valor') + $valores;
        return array_map(function ($v, $t) { return ['valor' => (string)$v, 'texto' => $t]; }, array_keys($valores), $valores);
    }

    /** Hay listados con SP propio que traen el nombre y no el id. */
    private static function clave(array $filas, array $def) {
        return isset($def['clave']) && $filas && array_key_exists($def['clave'], $filas[0]) ? $def['clave'] : $def['campo'];
    }

    private static function cumple($v, $tipo, $op, $valor) {
        if ($tipo === 'si_no') return (filter_var($v, FILTER_VALIDATE_BOOLEAN) || $v === 't') === $valor;
        $vacio = $v === null || $v === '' || $v === [];
        if ($op === 'vacio') return $vacio;
        if ($op === 'no_vacio') return !$vacio;
        // Un registro sin dato cumple solo las condiciones que excluyen
        if ($vacio) return in_array($op, ['<>', 'no_contiene', 'no_en'], true);
        if ($tipo === 'lista') return in_array((string)$v, $valor, true) === ($op === 'en');
        if ($tipo === 'texto') {
            $v = is_array($v) ? json_encode($v, JSON_UNESCAPED_UNICODE) : (string)$v;
            if ($op === '=') return self::plano($v) === self::plano($valor);
            return (mb_strpos(self::plano($v), self::plano($valor)) !== false) === ($op === 'contiene');
        }
        if ($tipo === 'fecha') $v = substr((string)$v, 0, 10);
        else $v = (float)$v;
        switch ($op) {
            case '=': return $v == $valor;
            case '<>': return $v != $valor;
            case '<=': return $v <= $valor;
            case '>=': return $v >= $valor;
            case 'entre': return $v >= $valor[0] && $v <= $valor[1];
        }
        return false;
    }

    /** Sin mayúsculas ni tildes, para que "cirugia" encuentre "Cirugía". */
    public static function plano($t) {
        return strtr(mb_strtolower(trim($t), 'UTF-8'), ['á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u', 'ü' => 'u']);
    }
}
