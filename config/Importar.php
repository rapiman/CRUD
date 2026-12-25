<?php
require_once __DIR__ . '/ExportarExcel.php';
require_once __DIR__ . '/Diseno.php';
require_once __DIR__ . '/Validar.php';

/**
 * Importación desde Excel: una fila sin ID crea un registro y una con ID actualiza ese registro. El navegador lee el archivo (js/leer-excel.js) y manda títulos y filas;
 * aquí se emparejan las columnas, se convierte cada valor y se guarda con el mismo código del formulario.
 * Al actualizar cambian solo las columnas del archivo, y una celda vacía no cambia nada.
 * Revisar y guardar hacen lo mismo dentro de una transacción: al revisar se deshace, así también se prueban los SP y
 * las reglas de la base. Se guarda exactamente lo que se revisó (firma) o nada.
 */
class Importar {
    const MAXIMO = 2000;
    const TIPOS = ['text', 'email', 'tel', 'textarea', 'number', 'checkbox', 'date', 'time', 'datetime', 'select', 'ubicacion', 'relation-mm'];

    // js/modales.js (debeExcluirCampo) no envía estos campos al editar
    const SOLO_AL_CREAR = ['productos' => ['stock_actual', 'stock_minimo'], 'tipos_documento' => ['correlativo_actual']];

    private $codigo;
    private $modulo;
    private $campos;
    private $listas; // campo => [id => nombre], o null si la persona no puede ver ese módulo
    private $nombres; // código de módulo => nombre en plural, para los mensajes

    private $tambien;

    /** $listas: [campo => [id => nombre]] de los campos que apuntan a otro módulo. $tambien: [campo => [id => [otros textos que valen]]]. */
    public function __construct($codigo, array $modulo, array $campos, array $listas, array $nombres, array $tambien = []) {
        $this->tambien = $tambien;
        $this->codigo = $codigo;
        $this->modulo = $modulo;
        $this->campos = $campos;
        $this->listas = $listas;
        $this->nombres = $nombres;
    }

    /** Campos que se pueden importar, o null si el módulo exige algo que no cabe en una fila o sus filas son de otro registro. js/importar.js repite esta regla. */
    public static function campos($codigo, array $modulos) {
        $modulo = $modulos[$codigo] ?? [];
        if (empty($modulo['tieneFormulario'])) return null;
        foreach ($modulos as $otro) {
            foreach ($otro['columnasFormulario'] ?? [] as $c) {
                if ($c['type'] === 'relation-1n' && ($c['options']['moduloHijo'] ?? null) === $codigo) return null;
            }
        }
        $campos = [];
        foreach ($modulo['columnasFormulario'] ?? [] as $c) {
            if ($c['type'] === 'solo_lectura' || $c['name'] === 'id' || !Diseno::seEscribe($c, true)) continue; // la columna ID elige el registro
            $sirve = in_array($c['type'], self::TIPOS, true) && (!in_array($c['type'], ['select', 'relation-mm'], true) || !empty($c['options']));
            if ($sirve) $campos[$c['name']] = $c;
            elseif (!empty($c['required'])) return null;
        }
        return $campos ?: null;
    }

    // ---------------------------------------------------------------- Revisar y guardar

    /**
     * $entrada: titulos, filas [[número en Excel, [valores]]], omitir [números] y firma, la de la revisión, para guardar.
     * $existentes: el listado actual del módulo. $acciones, según lo que puede hacer la persona:
     *   crear(datos), actualizar(id, cambios, registro) y completar(registro, campos), que agrega lo que no trae el listado.
     * $antesDeGuardar(creados, actualizados) se llama dentro de la transacción; sin él, solo se revisa.
     */
    public function ejecutar(PDO $db, array $entrada, array $existentes, array $acciones, callable $antesDeGuardar = null) {
        list($columnas, $columnaId, $ignoradas) = $this->emparejar($entrada['titulos']);
        $omitir = array_flip($entrada['omitir'] ?? []);
        $registros = array_column($existentes, null, 'id');
        $conocidas = $usados = [];
        foreach ($existentes as $fila) {
            $clave = $this->clave($fila, true);
            if ($clave !== null) $conocidas[$clave] = 0;
        }
        $resultado = ['nuevos' => [], 'cambios' => [], 'sin_cambios' => 0, 'errores' => [], 'repetidas' => [], 'ignoradas' => $ignoradas, 'guardado' => false];

        $db->beginTransaction();
        try {
            foreach ($entrada['filas'] as list($numero, $valores)) {
                if (isset($omitir[$numero])) continue;
                $celdas = [];
                foreach ($columnas as $i => $nombre) $celdas[$nombre] = is_string($valores[$i] ?? null) ? trim($valores[$i]) : $valores[$i] ?? null;
                $id = $columnaId === null ? null : ($valores[$columnaId] ?? null);
                $clave = null;
                $db->exec('SAVEPOINT fila');
                try {
                    if ($id === null || $id === '') {
                        if (empty($acciones['crear'])) throw new InvalidArgumentException('Falta el ID: no tiene permiso para crear registros');
                        $datos = $this->datosNuevos($celdas);
                        $clave = $this->clave($datos, false);
                        if (isset($conocidas[$clave])) {
                            $resultado['repetidas'][] = ['fila' => $numero, 'igual_a' => $conocidas[$clave]]; // 0: a un registro que ya existe
                            continue;
                        }
                        $acciones['crear']($datos);
                        $anotar = function () use (&$resultado, $numero, $datos) {
                            $resultado['nuevos'][] = ['fila' => $numero, 'registro' => $this->nombreDe($datos)];
                        };
                    } else {
                        if (empty($acciones['actualizar'])) throw new InvalidArgumentException('Tiene ID, pero no se pueden actualizar registros de este módulo con sus permisos');
                        $id = filter_var($id, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
                        if (!$id) throw new InvalidArgumentException('El ID debe ser un número; vacío crea un registro nuevo');
                        if (isset($usados[$id])) throw new InvalidArgumentException("El ID $id ya está en la fila {$usados[$id]}");
                        $usados[$id] = $numero;
                        if (!isset($registros[$id])) throw new InvalidArgumentException("No existe el registro con ID $id");
                        $registro = $acciones['completar']($registros[$id], array_keys($celdas));
                        list($cambios, $detalle) = $this->cambios($registro, $celdas);
                        if (!$cambios) {
                            $resultado['sin_cambios']++;
                            continue;
                        }
                        $acciones['actualizar']($id, $cambios, $registro);
                        $anotar = function () use (&$resultado, $numero, $id, $registro, $detalle) {
                            $resultado['cambios'][] = ['fila' => $numero, 'id' => $id, 'registro' => $this->nombreDe($registro), 'campos' => $detalle];
                        };
                    }
                    $db->exec('SET CONSTRAINTS ALL IMMEDIATE');
                    $db->exec('RELEASE SAVEPOINT fila');
                    $anotar();
                    if ($clave !== null) $conocidas[$clave] = $numero;
                } catch (PDOException $e) {
                    $db->exec('ROLLBACK TO SAVEPOINT fila');
                    $resultado['errores'][] = ['fila' => $numero, 'problemas' => [$this->errorDeBase($e)]];
                } catch (InvalidArgumentException $e) {
                    $db->exec('ROLLBACK TO SAVEPOINT fila');
                    $resultado['errores'][] = ['fila' => $numero, 'problemas' => explode("\n", $e->getMessage())];
                }
            }
            // Lo que se va a guardar, con sus valores anteriores: si alguien cambió algo desde la revisión, la firma es otra
            $resultado['firma'] = sha1(json_encode([$resultado['nuevos'], $resultado['cambios']], JSON_INVALID_UTF8_SUBSTITUTE));
            $hay = $resultado['nuevos'] || $resultado['cambios'];
            if ($antesDeGuardar && $hay && !$resultado['errores'] && $resultado['firma'] === ($entrada['firma'] ?? null)) {
                $antesDeGuardar(count($resultado['nuevos']), count($resultado['cambios']));
                $db->commit();
                $resultado['guardado'] = true;
            } else {
                $db->rollBack();
            }
        } catch (Throwable $e) {
            if ($db->inTransaction()) $db->rollBack();
            throw $e;
        }
        return $resultado;
    }

    private function errorDeBase(PDOException $e) {
        $detalle = $e->getMessage();
        // Un RAISE EXCEPTION de un procedimiento es un aviso para la persona
        if ($e->getCode() === 'P0001' && preg_match('/ERROR:\s+(.+?)(?:\n|$)/', $detalle, $m)) return $m[1];
        $campo = preg_match('/Key \(([a-z0-9_]+)\)=/', $detalle, $m) || preg_match('/column "([a-z0-9_]+)"/', $detalle, $m)
            ? ($this->campos[$m[1]]['label'] ?? null) : null;
        switch ($e->getCode()) {
            case '23505': return $campo ? "Ya existe otro registro con ese valor en $campo" : 'Ya existe otro registro con esos datos';
            case '23502': return $campo ? "Falta $campo" : 'Falta un dato obligatorio';
            case '22001': return 'Un texto es más largo de lo permitido';
            case '22003': return 'Un número es demasiado grande';
            case '23514': return 'Un valor no está permitido';
        }
        error_log('Importar: ' . $detalle);
        return 'No se pudo guardar esta fila';
    }

    // ---------------------------------------------------------------- Columnas

    /** Devuelve [posición => campo], la posición del ID y los títulos que no se usan. Se aceptan los de la plantilla y los del Excel exportado. */
    private function emparejar(array $titulos) {
        $delListado = array_column($this->modulo['columnasTablas'] ?? [], 'title', 'field');
        $campoDe = [];
        foreach ($this->campos as $nombre => $c) {
            $mostrada = preg_replace('/_id$/', '', $nombre) . '_' . ($c['options']['campoNombre'] ?? 'nombre');
            foreach ([$c['label'], $nombre, $delListado[$nombre] ?? null, $delListado[$mostrada] ?? null] as $titulo) {
                if ($titulo !== null) $campoDe[self::normal($titulo)] = $campoDe[self::normal($titulo)] ?? $nombre;
            }
        }
        $deId = ['id', self::normal($delListado['id'] ?? 'id')];
        $columnas = $ignoradas = [];
        $columnaId = null;
        foreach ($titulos as $i => $titulo) {
            $titulo = is_scalar($titulo) ? trim((string)$titulo) : '';
            if ($titulo === '') continue;
            $nombre = $campoDe[self::normal($titulo)] ?? null;
            if ($nombre === null && $columnaId === null && in_array(self::normal($titulo), $deId, true)) {
                $columnaId = $i;
            } elseif ($nombre === null) {
                $ignoradas[] = $titulo;
            } elseif (in_array($nombre, $columnas, true)) {
                throw new InvalidArgumentException("La columna \"$titulo\" está más de una vez");
            } else {
                $columnas[$i] = $nombre;
            }
        }
        if (!$columnas) {
            throw new InvalidArgumentException('No se reconoció ninguna columna. Los títulos deben ir en la primera fila, como en la plantilla');
        }
        $faltan = array_filter($this->campos, function ($c) use ($columnas) {
            return !empty($c['required']) && !in_array($c['name'], $columnas, true) && self::defecto($c) === null;
        });
        if ($faltan && $columnaId === null) { // con ID, el archivo puede traer solo lo que cambia
            throw new InvalidArgumentException((count($faltan) > 1 ? 'Faltan las columnas: ' : 'Falta la columna: ') . implode(', ', array_column($faltan, 'label')));
        }
        return [$columnas, $columnaId, $ignoradas];
    }

    private static function normal($texto) {
        $texto = strtr(mb_strtolower((string)$texto, 'UTF-8'), ['á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u', 'ü' => 'u', 'ñ' => 'n']);
        return trim(preg_replace('/\s+/u', ' ', rtrim($texto, " *\t")));
    }

    private static function defecto(array $c) {
        if ($c['type'] === 'checkbox') return in_array($c['default'] ?? null, ['true', '1', true], true);
        return ($c['default'] ?? '') === '' ? null : $c['default'];
    }

    // ---------------------------------------------------------------- Valores

    /** Datos de un registro nuevo. Los campos sin columna o vacíos toman el valor inicial del formulario. */
    private function datosNuevos(array $celdas) {
        $datos = $errores = [];
        foreach ($this->modulo['columnasFormulario'] as $c) {
            $nombre = $c['name'];
            // Los SP escritos a mano esperan todos los campos del formulario
            if (!isset($this->campos[$nombre])) {
                if (!in_array($c['type'], ['solo_lectura', 'relation-1n', 'relation-mm'], true)) $datos[$nombre] = null;
                continue;
            }
            $v = $celdas[$nombre] ?? null;
            try {
                if ($v === null || $v === '') {
                    $v = self::defecto($c);
                    if ($v === null && !empty($c['required'])) throw new InvalidArgumentException('falta');
                    $datos[$nombre] = $v === null && $c['type'] === 'relation-mm' ? [] : $v;
                } else {
                    $datos[$nombre] = $this->valor($c, $v);
                }
            } catch (InvalidArgumentException $e) {
                $errores[] = "{$c['label']}: {$e->getMessage()}";
            }
        }
        if ($errores) throw new InvalidArgumentException(implode("\n", $errores));
        return $datos;
    }

    /** Lo que cambia en un registro: [campo => valor nuevo] y, para mostrarlo, [[campo, antes, después]]. */
    private function cambios(array $registro, array $celdas) {
        $cambios = $detalle = $errores = [];
        foreach ($celdas as $nombre => $v) {
            if ($v === null || $v === '') continue;
            $c = $this->campos[$nombre];
            $actual = $registro[$nombre] ?? null;
            try {
                // El Excel exportado trae el nombre: si es el que ya tiene, sigue igual aunque haya otro registro con ese nombre o la opción ya no se ofrezca
                if ($c['type'] === 'select' && self::normal($v) === self::normal($this->mostrado($c, $actual))) continue;
                $nuevo = $this->valor($c, $v);
                if ($this->canon($c, $nuevo) === $this->canon($c, $actual)) continue;
                if (!empty($c['bloqueado']) || in_array($nombre, self::SOLO_AL_CREAR[$this->codigo] ?? [], true)) throw new InvalidArgumentException('no se puede cambiar en un registro que ya existe');
                $cambios[$nombre] = $nuevo;
                $detalle[] = [$c['label'], $this->mostrado($c, $actual), $this->mostrado($c, $nuevo)];
            } catch (InvalidArgumentException $e) {
                $errores[] = "{$c['label']}: {$e->getMessage()}";
            }
        }
        if ($errores) throw new InvalidArgumentException(implode("\n", $errores));
        return [$cambios, $detalle];
    }

    /** Todos los campos que espera un SP de actualización escrito a mano, con los cambios puestos sobre lo que ya tiene. */
    public function datosCompletos(array $registro, array $cambios) {
        $datos = [];
        foreach ($this->modulo['columnasFormulario'] as $c) {
            $nombre = $c['name'];
            if (in_array($c['type'], ['solo_lectura', 'relation-1n'], true) || in_array($nombre, self::SOLO_AL_CREAR[$this->codigo] ?? [], true)) continue;
            if (array_key_exists($nombre, $cambios)) $datos[$nombre] = $cambios[$nombre];
            elseif ($c['type'] === 'relation-mm') continue; // si no viene, no se toca
            elseif ($c['type'] === 'file') $datos[$nombre] = null; // igual que el formulario: null conserva el archivo
            elseif (array_key_exists($nombre, $registro)) $datos[$nombre] = $registro[$nombre];
            else throw new InvalidArgumentException("No se puede actualizar desde Excel: el sistema no entrega el valor actual de {$c['label']}");
        }
        return $datos;
    }

    private function nombreDe(array $datos) {
        foreach ($this->campos as $nombre => $c) {
            if ($c['type'] !== 'checkbox' && $c['type'] !== 'relation-mm' && ($datos[$nombre] ?? '') !== '') return $this->mostrado($c, $datos[$nombre]);
        }
        return '';
    }

    /** Un valor guardado, como lo ve la persona. */
    private function mostrado(array $c, $v) {
        if ($v === null || $v === '' || $v === []) return '';
        if ($c['type'] === 'checkbox') return $this->canon($c, $v) === '1' ? 'Sí' : 'No';
        if (isset($c['options']['modulo'])) {
            return implode(', ', array_map(function ($id) use ($c) { return (string)($this->listas[$c['name']][$id] ?? "#$id"); }, (array)$v));
        }
        if ($c['type'] === 'select') return (string)(array_column($c['options'], 'text', 'value')[$v] ?? $v);
        if ($c['type'] === 'number') return $this->canon($c, $v);
        if (in_array($c['type'], ['date', 'datetime'], true)) return preg_replace('/^(\d{4})-(\d\d)-(\d\d)/', '$3-$2-$1', $this->canon($c, $v));
        return $c['type'] === 'time' ? $this->canon($c, $v) : (string)$v;
    }

    private function valor(array $c, $v) {
        if (!is_scalar($v)) throw new InvalidArgumentException('valor no válido');
        if (is_string($v) && preg_match('~^#(N/A|REF!|VALUE!|DIV/0!|NAME\?|NUM!|NULL!)$~', $v)) {
            throw new InvalidArgumentException("la celda tiene un error de Excel ($v)");
        }
        $texto = is_bool($v) ? ($v ? 'Sí' : 'No') : trim(is_string($v) ? $v : json_encode($v));
        switch ($c['type']) {
            case 'number':
                return self::numero($texto, is_string($v), $c['validations'] ?? []);
            case 'checkbox':
                if (in_array(self::normal($texto), ['si', 's', 'x', '1', 'true', 'verdadero', 'activo', 'activa'], true)) return true;
                if (in_array(self::normal($texto), ['no', 'n', '0', 'false', 'falso', 'inactivo', 'inactiva'], true)) return false;
                throw new InvalidArgumentException("\"$texto\" debe ser Sí o No");
            case 'date':
            case 'datetime':
            case 'time':
                return self::fecha($texto, $c['type']);
            case 'select':
                return $this->opcion($c, $texto);
            case 'relation-mm':
                $partes = array_filter(array_map('trim', preg_split('/[,;\n]/', $texto)), 'strlen');
                return array_values(array_unique(array_map(function ($p) use ($c) { return $this->opcion($c, $p); }, $partes)));
            case 'ubicacion':
                if (!preg_match(Validar::UBICACION, $texto, $m) || abs((float)$m[1]) > 90 || abs((float)$m[2]) > 180) {
                    throw new InvalidArgumentException("\"$texto\" debe ser latitud y longitud, por ejemplo -33.4489,-70.6693");
                }
                return "{$m[1]},{$m[2]}";
            case 'email':
                if (!preg_match(Validar::CORREO, $texto)) throw new InvalidArgumentException("\"$texto\" no es un correo válido");
        }
        if ($error = Validar::texto($texto, $c['validations'] ?? [])) throw new InvalidArgumentException($error);
        return $texto;
    }

    /** Un número escrito como texto se lee como en Chile: 1.500 es mil quinientos y 1,5 es uno y medio. */
    private static function numero($texto, $escrito, array $reglas) {
        $n = str_replace(['$', ' ', "\u{a0}"], '', $texto);
        if ($escrito && preg_match('/^-?\d{1,3}(\.\d{3})+(,\d+)?$/', $n)) $n = strtr($n, ['.' => '', ',' => '.']);
        elseif (preg_match('/^-?\d+,\d+$/', $n)) $n = str_replace(',', '.', $n);
        if (!is_numeric($n)) throw new InvalidArgumentException("\"$texto\" no es un número");
        if (isset($reglas['min']) && (float)$n < (float)$reglas['min']) throw new InvalidArgumentException("$texto es menor que {$reglas['min']}");
        if (isset($reglas['max']) && (float)$n > (float)$reglas['max']) throw new InvalidArgumentException("$texto es mayor que {$reglas['max']}");
        return $n;
    }

    /** Acepta 2026-12-24, 24-12-2026 y 24/12/2026, con hora o sin ella, y el número con que Excel guarda una fecha. */
    private static function fecha($texto, $tipo) {
        $ejemplo = ['date' => '24-12-2026', 'datetime' => '24-12-2026 15:30', 'time' => '15:30'][$tipo];
        $error = new InvalidArgumentException("\"$texto\" no es una " . ($tipo === 'time' ? 'hora' : 'fecha') . " válida; por ejemplo $ejemplo");
        if (is_numeric($texto) && (float)$texto >= 0 && (float)$texto < 2958466) {
            $texto = gmdate('Y-m-d H:i:s', (int)round(((float)$texto - 25569) * 86400));
        }
        if (!preg_match('~^(?:(?:(\d{4})-(\d{1,2})-(\d{1,2})|(\d{1,2})[-/.](\d{1,2})[-/.](\d{4}))(?:[ T]+|$))?(?:(\d{1,2}):(\d{2})(?::(\d{2}))?)?$~', $texto, $p, PREG_UNMATCHED_AS_NULL)) throw $error;
        $hora = isset($p[7]) ? sprintf('%02d:%02d:%02d', $p[7], $p[8], $p[9] ?? 0) : null;
        if ($hora !== null && ($p[7] > 23 || $p[8] > 59 || ($p[9] ?? 0) > 59)) throw $error;
        if ($tipo === 'time') {
            if ($hora === null) throw $error;
            return $hora;
        }
        list($ano, $mes, $dia) = isset($p[1]) ? [$p[1], $p[2], $p[3]] : [$p[6] ?? 0, $p[5] ?? 0, $p[4] ?? 0];
        if (!checkdate((int)$mes, (int)$dia, (int)$ano) || $ano < 1900) throw $error;
        $fecha = sprintf('%04d-%02d-%02d', $ano, $mes, $dia);
        return $tipo === 'date' ? $fecha : $fecha . ' ' . ($hora ?? '00:00:00');
    }

    /** Opciones de una lista fija, sin las que solo conservan los registros que ya las tenían (config/Campos.php). */
    private static function ofrecidas(array $c) {
        return array_filter($c['options'] ?? [], function ($o) { return empty($o['inactiva']); });
    }

    /** Valor de una lista a partir de su texto. Entre registros con el mismo nombre se elige con su número: "Ana Pérez (#12)". */
    private function opcion(array $c, $texto) {
        if (!isset($c['options']['modulo'])) {
            foreach (self::ofrecidas($c) as $o) {
                if (in_array(self::normal($texto), [self::normal($o['text']), self::normal($o['value'])], true)) return $o['value'];
            }
            throw new InvalidArgumentException("\"$texto\" no está entre las opciones: " . implode(', ', array_column(self::ofrecidas($c), 'text')));
        }
        $lista = $this->listas[$c['name']] ?? null;
        $donde = $this->nombres[$c['options']['modulo']] ?? $c['options']['modulo'];
        if ($lista === null) throw new InvalidArgumentException("no tiene permiso para ver $donde");
        if (preg_match('/#(\d{1,9})\)?$/', $texto, $m)) {
            if (isset($lista[(int)$m[1]])) return (int)$m[1];
            throw new InvalidArgumentException("no existe el número {$m[1]} en $donde");
        }
        if (!isset($this->indices[$c['name']])) {
            $this->indices[$c['name']] = [];
            foreach ($lista as $id => $nombre) $this->indices[$c['name']][self::normal($nombre)][] = $id;
        }
        $ids = $this->indices[$c['name']][self::normal($texto)] ?? [];
        if (!$ids && isset($this->tambien[$c['name']])) {
            foreach ($this->tambien[$c['name']] as $id => $textos) if (isset($lista[$id]) && in_array(self::normal($texto), array_map([self::class, 'normal'], array_filter($textos, function ($t) { return (string)$t !== ''; })), true)) $ids[] = $id;
        }
        if (count($ids) === 1) return $ids[0];
        if (!$ids) throw new InvalidArgumentException("\"$texto\" no existe en $donde");
        throw new InvalidArgumentException("hay " . count($ids) . " \"$texto\" en $donde; escribir "
            . implode(' o ', array_map(function ($id) use ($texto) { return "\"$texto (#$id)\""; }, array_slice($ids, 0, 5))));
    }
    private $indices = [];

    // ---------------------------------------------------------------- Repetidas

    /** Texto que es igual en dos registros con los mismos datos; null si el listado no trae algún campo para comparar. */
    private function clave(array $fila, $delListado) {
        $clave = [];
        foreach ($this->campos as $nombre => $c) {
            if ($c['type'] === 'relation-mm') {
                if ($delListado && !array_key_exists($nombre, $fila)) return null;
                // El listado trae los nombres separados por coma
                $v = $delListado ? array_map('trim', explode(',', (string)$fila[$nombre]))
                    : array_map(function ($id) use ($nombre) { return $this->listas[$nombre][$id] ?? ''; }, $fila[$nombre]);
                $v = array_filter(array_map([self::class, 'normal'], $v), 'strlen');
                sort($v);
                $clave[] = implode(',', $v);
                continue;
            }
            if ($delListado && !array_key_exists($nombre, $fila)) return null;
            $clave[] = $this->canon($c, $fila[$nombre] ?? null);
        }
        return json_encode($clave, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    }

    /** Texto igual para valores iguales, vengan del archivo o de la base. En las relaciones, los números de los registros. */
    private function canon(array $c, $v) {
        if ($c['type'] === 'checkbox') return $v === 't' || filter_var($v, FILTER_VALIDATE_BOOLEAN) ? '1' : '0';
        if ($c['type'] === 'relation-mm') {
            $ids = array_map('intval', (array)$v);
            sort($ids);
            return implode(',', $ids);
        }
        if ($v === null || $v === '') return '';
        switch ($c['type']) {
            case 'number': return json_encode((float)$v);
            case 'date': return substr($v, 0, 10);
            case 'datetime': return substr(str_replace('T', ' ', $v), 0, 16);
            case 'time': return substr($v, 0, 5);
        }
        return trim((string)$v);
    }

    // ---------------------------------------------------------------- Plantilla

    /** Envía un .xlsx con los títulos, el formato de cada columna y sus listas desplegables. */
    public function enviarPlantilla($conId) {
        $celdas = $cols = $reglas = '';
        $enListas = [];
        $i = 0;
        $campos = ($conId ? ['id' => ['name' => 'id', 'label' => 'ID', 'type' => 'number', 'id' => true]] : []) + $this->campos;
        foreach ($campos as $nombre => $c) {
            $letra = ExportarExcel::letra($i++);
            $titulo = $c['label'] . (!empty($c['required']) ? ' *' : '');
            list($xml, $atributos, $ancho) = ExportarExcel::texto($titulo, ExportarExcel::E_TITULO);
            $celdas .= "<c r=\"{$letra}1\"$atributos>$xml</c>";
            $estilo = ['date' => ExportarExcel::E_FECHA, 'datetime' => ExportarExcel::E_FECHA_HORA, 'time' => ExportarExcel::E_HORA,
                'number' => 0, 'checkbox' => 0][$c['type']] ?? ExportarExcel::E_TEXTO;
            $cols .= "<col min=\"$i\" max=\"$i\" width=\"" . max($ancho + 2, 16) . "\" style=\"$estilo\" customWidth=\"1\"/>";

            $opciones = $c['type'] === 'checkbox' ? ['Sí', 'No'] : (isset($c['options']['modulo']) ? $this->textos($this->listas[$nombre] ?? []) : array_column(self::ofrecidas($c), 'text'));
            $lista = '';
            if ($opciones) {
                $enListas[] = array_merge([$c['label']], $opciones);
                $columna = ExportarExcel::letra(count($enListas) - 1);
                $lista = "<formula1>_listas!\${$columna}\$2:\${$columna}\$" . (count($opciones) + 1) . '</formula1>';
            }
            $varios = $c['type'] === 'relation-mm';
            $reglas .= '<dataValidation' . ($lista ? ' type="list"' : '') . ' allowBlank="1" showInputMessage="1"'
                . ($lista && !$varios ? ' showErrorMessage="1" errorTitle="Valor no válido" error="Elegir un valor de la lista"' : '')
                . ' promptTitle="' . ExportarExcel::xml(mb_substr($c['label'], 0, 32, 'UTF-8')) . '" prompt="' . ExportarExcel::xml(mb_substr($this->ayuda($c), 0, 250, 'UTF-8'))
                . "\" sqref=\"{$letra}2:{$letra}" . (self::MAXIMO + 1) . "\">$lista</dataValidation>";
        }
        $hojas = [$this->modulo['plural'] => '<sheetViews><sheetView workbookViewId="0"><pane ySplit="1" topLeftCell="A2" activePane="bottomLeft" state="frozen"/></sheetView></sheetViews>'
            . "<cols>$cols</cols><sheetData><row r=\"1\">$celdas</row></sheetData><dataValidations count=\"$i\">$reglas</dataValidations>"];
        if ($enListas) {
            $filas = '';
            for ($n = 0; $n < max(array_map('count', $enListas)); $n++) {
                $filas .= '<row r="' . ($n + 1) . '">';
                foreach ($enListas as $j => $lista) {
                    if (!isset($lista[$n])) continue;
                    list($xml, $atributos) = ExportarExcel::texto($lista[$n]);
                    $filas .= '<c r="' . ExportarExcel::letra($j) . ($n + 1) . "\"$atributos>$xml</c>";
                }
                $filas .= '</row>';
            }
            $hojas['_listas'] = "<sheetData>$filas</sheetData>";
        }
        ExportarExcel::descargar(ExportarExcel::libro($hojas));
    }

    /** Textos de una lista; los nombres repetidos llevan su número. */
    private function textos(array $lista) {
        $veces = array_count_values(array_map([self::class, 'normal'], $lista));
        $textos = [];
        foreach ($lista as $id => $nombre) $textos[] = $veces[self::normal($nombre)] > 1 ? "$nombre (#$id)" : (string)$nombre;
        return $textos;
    }

    private function ayuda(array $c) {
        if (!empty($c['id'])) return 'Vacío: crea un registro nuevo. Con el ID de un registro: lo actualiza, y las celdas vacías no cambian nada.';
        $partes = [!empty($c['required']) && self::defecto($c) === null ? 'Obligatorio.' : 'Opcional.'];
        $tipo = ['date' => 'Fecha, por ejemplo 24-12-2026.', 'datetime' => 'Fecha y hora, por ejemplo 24-12-2026 15:30.', 'time' => 'Hora, por ejemplo 15:30.',
            'number' => 'Número.', 'ubicacion' => 'Latitud y longitud, por ejemplo -33.4489,-70.6693.', 'relation-mm' => 'Uno o varios de la lista, separados por coma.'][$c['type']] ?? null;
        if ($tipo) $partes[] = $tipo;
        if (isset($c['validations']['min'])) $partes[] = "Mínimo {$c['validations']['min']}.";
        if (isset($c['validations']['max'])) $partes[] = "Máximo {$c['validations']['max']}.";
        $defecto = self::defecto($c);
        if ($defecto !== null && $c['type'] !== 'relation-mm') {
            $partes[] = 'Si queda vacío: ' . (is_bool($defecto) ? ($defecto ? 'Sí' : 'No') : (array_column($c['options'] ?? [], 'text', 'value')[$defecto] ?? $defecto)) . '.';
        }
        return implode(' ', $partes);
    }
}
