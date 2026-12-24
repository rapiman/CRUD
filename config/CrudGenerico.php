<?php
/**
 * CRUD de los módulos que usan los SP genéricos (herramientas/sql/sp_crud.sql).
 * cfg_modulos.sp indica cómo trabaja cada módulo:
 *   NULL                                consultas escritas en SQLQueries.php
 *   {}                                  todo con los SP genéricos
 *   {"crear": "sp_ventas_registrar"}    esa acción con un SP propio y el resto con los genéricos
 */
class CrudGenerico {
    private $db;
    private $modulo;
    private $modulos;
    private $propios;

    public function __construct(PDO $db, $modulo, array $modulos, array $propios) {
        $this->db = $db;
        $this->modulo = $modulo;
        $this->modulos = $modulos;
        $this->propios = $propios;
        foreach ($propios as $sp) {
            if (!preg_match('/^[a-z_][a-z0-9_]*$/', $sp)) {
                throw new Exception("Nombre de SP inválido en {$modulo}: {$sp}");
            }
        }
    }

    public function listar() {
        return isset($this->propios['listar'])
            ? $this->filas("SELECT to_jsonb(x) FROM {$this->propios['listar']}() x", [])
            : $this->filas('SELECT sp_crud_listar(?, ?::jsonb)', [$this->modulo, $this->referencias()]);
    }

    public function obtener($id) {
        $filas = isset($this->propios['obtener'])
            ? $this->filas("SELECT to_jsonb(x) FROM {$this->propios['obtener']}(?) x", [$id])
            : $this->filas('SELECT sp_crud_obtener(?, ?, ?::jsonb)', [$this->modulo, $id, $this->referencias()]);
        return $filas[0] ?? null;
    }

    /** Crea (id null) o actualiza. Devuelve el id, o null si el registro no existe. */
    public function guardar($id, array $datos) {
        $datos = json_encode((object)$this->camposPermitidos($this->modulo, $datos, $id !== null), JSON_UNESCAPED_UNICODE);
        $propio = $this->propios[$id === null ? 'crear' : 'actualizar'] ?? null;
        return $propio
            ? $this->valor("SELECT {$propio}(?, ?::jsonb)", [$id, $datos])
            : $this->valor('SELECT sp_crud_guardar(?, ?, ?::jsonb)', [$this->modulo, $id, $datos]);
    }

    /** Si esa acción usa un SP propio en vez del genérico. */
    public function tienePropio($accion) {
        return isset($this->propios[$accion]);
    }

    public function eliminar($id) {
        return isset($this->propios['eliminar'])
            ? $this->valor("SELECT {$this->propios['eliminar']}(?)", [$id])
            : $this->valor('SELECT sp_crud_eliminar(?, ?)', [$this->modulo, $id]);
    }

    /** Solo pasan los campos del formulario configurado; lo demás que mande el navegador se ignora. */
    private function camposPermitidos($modulo, array $datos, $esEdicion) {
        $salida = [];
        foreach ($this->modulos[$modulo]['columnasFormulario'] ?? [] as $c) {
            $nombre = $c['name'];
            if ($c['type'] === 'solo_lectura' || !array_key_exists($nombre, $datos)) continue;
            $valor = $datos[$nombre];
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
            if ($c['type'] === 'file' && $valor === null && $esEdicion) continue;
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
            $ref[] = ['campo' => $c['name'], 'tabla' => $c['options']['modulo'], 'mostrar' => $mostrar, 'varios' => $varios,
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
