<?php
require_once __DIR__ . '/SQLQueries.php';
require_once __DIR__ . '/Diseno.php';

/**
 * Diseño en los módulos que trabajan con sus propios SP (cfg_modulos.sp NULL, consultas escritas en SQLQueries.php).
 * Esos SP no cambian: esperan todos los datos del formulario, así que aquí se completan los que la persona no puede escribir.
 */
class ConConsultas {
    public static function de($modulo) {
        $codigo = str_replace('-', '_', $modulo);
        return method_exists('SQLQueries', $codigo) ? SQLQueries::$codigo() : [];
    }

    /** Un registro como lo entregan sus SP, o null. */
    public static function leer(PDO $db, $modulo, $id) {
        $consultas = self::de($modulo);
        if (isset($consultas['obtener'])) {
            $stmt = $db->prepare($consultas['obtener']);
            $stmt->execute(['id' => $id]);
            return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
        }
        foreach (isset($consultas['listar']) ? $db->query($consultas['listar'])->fetchAll(PDO::FETCH_ASSOC) : [] as $fila) {
            if ((int)$fila['id'] === (int)$id) return $fila;
        }
        return null;
    }

    /** Campos que se guardan al modificar y sus SP no entregan: sin escribirlos en la pantalla se perderían. */
    public static function sinLeer(PDO $db, $modulo) {
        $consultas = self::de($modulo);
        if (!isset($consultas['actualizar'])) return [];
        $stmt = $db->prepare($consultas['obtener'] ?? $consultas['listar']);
        $stmt->execute(isset($consultas['obtener']) ? ['id' => 0] : []);
        for ($i = 0, $trae = []; $i < $stmt->columnCount(); $i++) $trae[] = $stmt->getColumnMeta($i)['name'];
        return array_values(array_diff(self::parametros($consultas['actualizar']), $trae));
    }

    private static function parametros($consulta) {
        preg_match_all('/(?<!:):([a-z_][a-z0-9_]*)/i', $consulta, $m);
        return $m[1];
    }

    /**
     * Los datos que recibe $consulta según el diseño de $modulo: lo que la persona no puede escribir queda como estaba, o con su valor por defecto
     * al crear ($id null). Lanza InvalidArgumentException si falta uno obligatorio.
     */
    public static function completar(PDO $db, $codigo, array $modulo, $consulta, $id, array $datos) {
        if (empty($modulo['disenado'])) return $datos;
        $espera = self::parametros($consulta);
        $registro = null;
        foreach (array_merge($modulo['columnasFormulario'], $modulo['noDisponibles'] ?? []) as $c) {
            $nombre = $c['name'];
            if ($c['type'] === null) continue;
            $enTabla = in_array($c['type'], ['relation-1n', 'relation-mm'], true);
            if (Diseno::seEscribe($c, $id === null)) {
                $vacio = $enTabla ? ($datos[$nombre] ?? []) === [] : ($datos[$nombre] ?? '') === '';
                if ($vacio && !empty($c['exigido']) && ($id === null || $c['type'] !== 'file')) throw new InvalidArgumentException("Falta \"{$c['label']}\"");
                continue;
            }
            unset($datos[$nombre]); // en las de otra tabla, lo que no viene no se toca
            if ($id === null && !empty($c['sinValor'])) {
                throw new InvalidArgumentException("Falta \"{$c['label']}\", que no está en la pantalla de su rol. Un administrador debe revisar el diseño");
            }
            if ($enTabla || !in_array($nombre, $espera, true)) continue;
            if ($id === null) {
                $valor = $c['default'] ?? null;
                $datos[$nombre] = $c['type'] === 'checkbox' ? filter_var($valor, FILTER_VALIDATE_BOOLEAN) : $valor;
            } elseif ($c['type'] === 'file') {
                $datos[$nombre] = null; // igual que el formulario: null conserva el archivo
            } else {
                if ($registro === null) $registro = self::leer($db, $codigo, $id) ?? [];
                if ($registro && !array_key_exists($nombre, $registro)) throw new InvalidArgumentException("No se puede guardar: el sistema no entrega el valor actual de \"{$c['label']}\". Un administrador debe revisar el diseño");
                $datos[$nombre] = $registro[$nombre] ?? null;
            }
        }
        return $datos;
    }
}
