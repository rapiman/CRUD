<?php
require_once __DIR__ . '/Diseno.php';
require_once __DIR__ . '/Validar.php';
require_once __DIR__ . '/Importar.php';

/**
 * CRUD de los módulos que usan los SP genéricos (herramientas/sql/sp_crud.sql).
 * cfg_modulos.sp indica cómo trabaja cada módulo:
 *   NULL                                consultas escritas en SQLQueries.php
 *   {}                                  todo con los SP genéricos
 *   {"crear": "sp_ventas_registrar"}    esa acción con un SP propio y el resto con los genéricos
 * Si la tabla no se identifica con un id numerado, el módulo trae "llave" con sus columnas (cfg_sistema, clave sistema.llaves)
 * y se usan los SP de sp_crud_llave.sql; el id de cada registro es un texto. Una llave vacía es una tabla que solo se consulta.
 */
class CrudGenerico {
    private $db;
    private $modulo;
    private $modulos;
    private $propios;
    private $llave; // null si tiene un id numerado; si no, sus columnas como arreglo de PostgreSQL

    public function __construct(PDO $db, $modulo, array $modulos, array $propios) {
        $this->db = $db;
        $this->modulo = $modulo;
        $this->modulos = $modulos;
        $this->propios = $propios;
        $llave = $modulos[$modulo]['llave'] ?? null;
        $this->llave = $llave === null ? null : '{' . implode(',', array_map(function ($c) { return '"' . addcslashes($c, '"\\') . '"'; }, $llave)) . '}';
        foreach ($propios as $sp) {
            if (!preg_match('/^[a-z_][a-z0-9_]*$/', $sp)) {
                throw new Exception("Nombre de SP inválido en {$modulo}: {$sp}");
            }
        }
    }

    /** Sin los campos que el diseño dejó no disponibles para la persona. */
    public function listar() {
        $filas = isset($this->propios['listar'])
            ? $this->filas("SELECT to_jsonb(x) FROM {$this->propios['listar']}() x", [])
            : ($this->llave === null ? $this->filas('SELECT sp_crud_listar(?, ?::jsonb)', [$this->modulo, $this->referencias()])
                : $this->filas('SELECT sp_crud_llave_listar(?, ?::text[], ?::jsonb)', [$this->modulo, $this->llave, $this->referencias()]));
        return array_map(function ($f) { return Diseno::visible($f, $this->modulos[$this->modulo] ?? []); }, $filas);
    }

    public function obtener($id) {
        $registro = $this->leer($id);
        return $registro ? Diseno::visible($registro, $this->modulos[$this->modulo] ?? []) : null;
    }

    private function leer($id) {
        $filas = isset($this->propios['obtener'])
            ? $this->filas("SELECT to_jsonb(x) FROM {$this->propios['obtener']}(?) x", [$id])
            : ($this->llave === null ? $this->filas('SELECT sp_crud_obtener(?, ?, ?::jsonb)', [$this->modulo, $id, $this->referencias()])
                : $this->filas('SELECT sp_crud_llave_listar(?, ?::text[], ?::jsonb, ?)', [$this->modulo, $this->llave, $this->referencias(), (string)$id]));
        return $filas[0] ?? null;
    }

    /** Crea (id null) o actualiza. Devuelve el id, o null si el registro no existe. */
    public function guardar($id, array $datos) {
        $propio = $this->propios[$id === null ? 'crear' : 'actualizar'] ?? null;
        $datos = $this->completarDiseno($id, $this->camposPermitidos($this->modulo, $datos, $id !== null), $propio !== null);
        $this->validar($id, $datos);
        $datos = json_encode((object)$datos, JSON_UNESCAPED_UNICODE);
        try {
            return $propio
                ? $this->valor("SELECT {$propio}(?, ?::jsonb)", [$id, $datos])
                : ($this->llave === null ? $this->valor('SELECT sp_crud_guardar(?, ?, ?::jsonb)', [$this->modulo, $id, $datos])
                    : $this->valor('SELECT sp_crud_llave_guardar(?, ?::text[], ?, ?::jsonb)', [$this->modulo, $this->llave, $id, $datos]));
        } catch (PDOException $e) {
            $etiquetas = array_column($this->modulos[$this->modulo]['columnasFormulario'] ?? [], 'label', 'name');
            if ($e->getCode() === '23505' && preg_match('/"' . $this->modulo . '_([a-z0-9_]+)_key"/', $e->getMessage(), $m) && isset($etiquetas[$m[1]])) throw new InvalidArgumentException("{$etiquetas[$m[1]]}: ya lo tiene otro registro");
            if ($e->getCode() === '23505' && $this->llave !== null) throw new InvalidArgumentException('Ya existe un registro con esos datos');
            throw $e;
        }
    }

    /** Lanza InvalidArgumentException con todo lo que no cumple. Al modificar, lo que ya estaba guardado así no se reclama. */
    private function validar($id, array $datos) {
        $campos = $this->modulos[$this->modulo]['columnasFormulario'] ?? [];
        $errores = Validar::errores($campos, $datos);
        if ($errores && $id !== null && $registro = $this->leer($id)) {
            foreach (array_keys($errores) as $nombre) if (Validar::igual($datos[$nombre], $registro[$nombre] ?? null)) unset($errores[$nombre]);
        }
        foreach ($campos as $c) {
            if ($c['type'] !== 'relation-1n' || empty($datos[$c['name']])) continue;
            $hijo = $c['options']['moduloHijo'];
            $antes = null;
            foreach ($datos[$c['name']] as $i => $fila) {
                $malos = Validar::errores($this->modulos[$hijo]['columnasFormulario'] ?? [], (array)$fila);
                foreach ($this->modulos[$hijo]['columnasFormulario'] ?? [] as $columna) {
                    if (!empty($columna['required']) && $columna['type'] !== 'checkbox' && (((array)$fila)[$columna['name']] ?? '') === '') $malos[$columna['name']] = "falta {$columna['label']}";
                }
                foreach ($malos as $nombre => $e) {
                    // Las filas se guardan todas de nuevo
                    if ($antes === null) $antes = $id === null ? [] : $this->filas("SELECT to_jsonb(t) FROM \"$hijo\" t WHERE \"{$this->modulo}_id\" = ?", [$id]);
                    foreach ($antes as $a) if (Validar::igual(((array)$fila)[$nombre] ?? null, $a[$nombre] ?? null)) continue 2;
                    $errores[] = "{$c['label']}, fila " . ($i + 1) . ", $e";
                }
            }
        }
        if ($errores) throw new InvalidArgumentException(implode('. ', $errores));
    }

    /** Si esa acción usa un SP propio en vez del genérico. */
    public function tienePropio($accion) {
        return isset($this->propios[$accion]);
    }

    public function eliminar($id) {
        return isset($this->propios['eliminar'])
            ? $this->valor("SELECT {$this->propios['eliminar']}(?)", [$id])
            : ($this->llave === null ? $this->valor('SELECT sp_crud_eliminar(?, ?)', [$this->modulo, $id])
                : $this->valor('SELECT sp_crud_llave_eliminar(?, ?::text[], ?)', [$this->modulo, $this->llave, $id]));
    }

    /** Lo que la persona no puede escribir por el diseño: al crear toma el valor por defecto, y un SP propio recibe el que ya tiene. */
    private function completarDiseno($id, array $datos, $conPropio) {
        $modulo = $this->modulos[$this->modulo] ?? [];
        if (empty($modulo['disenado'])) return $datos;
        $registro = $id !== null && $conPropio ? $this->leer($id) : null;
        foreach (array_merge($modulo['columnasFormulario'], $modulo['noDisponibles'] ?? []) as $c) {
            $nombre = $c['name'];
            if (in_array($c['type'], [null, 'solo_lectura', 'relation-1n', 'relation-mm'], true)) {
                $vacio = ($datos[$nombre] ?? []) === [];
            } elseif (Diseno::seEscribe($c, $id === null)) {
                $vacio = ($datos[$nombre] ?? null) === null;
            } else {
                if ($id === null && !empty($c['sinValor'])) {
                    throw new InvalidArgumentException("Falta \"{$c['label']}\", que no está en la pantalla de su rol. Un administrador debe revisar el diseño");
                }
                if ($id === null && (string)($c['default'] ?? '') !== '') $datos[$nombre] = $c['default'];
                elseif ($registro && $c['type'] !== 'file' && array_key_exists($nombre, $registro)) $datos[$nombre] = $registro[$nombre];
                continue;
            }
            // Al modificar puede venir solo una parte, por ejemplo la fecha que se movió en el calendario
            if (!empty($c['exigido']) && $vacio && ($id === null || array_key_exists($nombre, $datos))) throw new InvalidArgumentException("Falta \"{$c['label']}\"");
        }
        return $datos;
    }

    /** Solo pasan los campos del formulario configurado; lo demás que mande el navegador se ignora. */
    private function camposPermitidos($modulo, array $datos, $esEdicion) {
        $salida = [];
        foreach ($this->modulos[$modulo]['columnasFormulario'] ?? [] as $c) {
            $nombre = $c['name'];
            if ($c['type'] === 'solo_lectura' || !array_key_exists($nombre, $datos) || !Diseno::seEscribe($c, !$esEdicion)) continue;
            if ($esEdicion && in_array($nombre, Importar::SOLO_AL_CREAR[$modulo] ?? [], true)) continue;
            $valor = $datos[$nombre];
            $quitar = $c['type'] === 'file' && $valor === ''; // la imagen que se quitó en el formulario
            if ($c['type'] === 'relation-1n') {
                if (!is_array($valor)) continue;
                $hijo = $c['options']['moduloHijo'];
                $valor = array_map(function ($fila) use ($hijo) {
                    return (object)$this->camposPermitidos($hijo, (array)$fila, false);
                }, array_values($valor));
            } elseif ($c['type'] === 'relation-mm') {
                if (!is_array($valor)) continue;
                $valor = array_values(array_unique(array_map('intval', $valor)));
            } elseif (is_array($valor)) {
                continue;
            } elseif ($valor === '') {
                $valor = null;
            }
            // Sin archivo nuevo el formulario envía null: se conserva el anterior
            if ($c['type'] === 'file' && $valor === null && $esEdicion && !$quitar) continue;
            $salida[$nombre] = $valor;
        }
        return $salida;
    }

    /** Nombres de otros módulos que acompañan a cada fila: dueno_id trae además dueno_nombre. */
    private function referencias() {
        $ref = [];
        foreach ($this->modulos[$this->modulo]['columnasFormulario'] ?? [] as $c) {
            if (empty($c['options']['modulo'])) continue;
            $mostrar = $c['options']['campoNombre'] ?? 'nombre';
            $varios = $c['type'] === 'relation-mm';
            $clave = $c['options']['campoId'] ?? 'id';
            $ref[] = ($clave === 'id' ? [] : ['clave' => $clave]) + ['campo' => $c['name'], 'tabla' => $c['options']['modulo'], 'mostrar' => $c['options']['mostrar'] ?? $mostrar, 'varios' => $varios,
                'como' => $varios ? $c['name'] : preg_replace('/_id$/', '', $c['name']) . '_' . $mostrar];
        }
        return json_encode($ref);
    }

    private function ejecutar($sql, array $valores) {
        $stmt = $this->db->prepare($sql);
        $stmt->execute($valores);
        return $stmt;
    }

    private function filas($sql, array $valores) {
        $filas = array_filter($this->ejecutar($sql, $valores)->fetchAll(PDO::FETCH_COLUMN), 'is_string');
        return array_map(function ($f) { return json_decode($f, true); }, array_values($filas));
    }

    private function valor($sql, array $valores) {
        return $this->ejecutar($sql, $valores)->fetchColumn();
    }
}
