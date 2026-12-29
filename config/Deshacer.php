<?php
require_once __DIR__ . '/Pestanas.php';

/**
 * Deshacer el último cambio que el diseñador aplicó al momento en un módulo: campos, tipos y pestañas (api/diseno.php).
 * Se guarda uno por módulo en cfg_deshacer, con cómo estaba la configuración y, si cambió una columna, su definición y sus datos.
 * Los cambios de las columnas de una tabla de filas se guardan como el último cambio del módulo que la tiene.
 * Se deshace solo si no se pierde nada: si después alguien escribió en ese campo, se informa y todo queda igual.
 * Lo que se guardó del diseño después del cambio se mantiene. Se llama con una transacción abierta, igual que config/Campos.php.
 */
class Deshacer {
    const MAXIMO = 20000; // registros de los que se guarda el dato anterior; con más, ese cambio no se puede deshacer

    private $config;
    private $tenantId;
    private $codigo;
    private $padre;
    private $conLlave = false;

    /** $padre: si $codigo son las filas de un campo, el módulo que lo tiene. */
    public function __construct(PDO $config, $tenantId, $codigo, $padre = null) {
        $this->config = $config;
        $this->tenantId = $tenantId;
        $this->codigo = $codigo;
        $this->padre = $padre;
    }

    /** ['id', 'descripcion', 'usuario'] del último cambio, o null. */
    public function ultimo() {
        if (!filter_var($this->config->query(SQLQueries::deshacer()['existe'])->fetchColumn(), FILTER_VALIDATE_BOOLEAN)) return null;
        return $this->consultar('ultimo')->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    /** El módulo cuya tabla cambió: el mismo, o el de las filas de uno de sus campos. */
    public function deQuien($id) {
        $datos = $this->ultimo() ? $this->consultar('datos', ['id' => (string)$id])->fetchColumn() : false;
        return ($datos ? json_decode($datos, true)['filas'] ?? null : null) ?? $this->codigo;
    }

    public function olvidar() {
        if ($this->ultimo()) $this->consultar('olvidar');
    }

    /** Cómo está todo antes de un cambio. $clave: el campo que va a cambiar, si ya existe. */
    public function foto(array $sistema, ?PDO $datos = null, $clave = null) {
        $this->conLlave = isset($sistema['modulos'][$this->codigo]['llave']);
        $foto = ['formulario' => $this->consultar('formulario')->fetchColumn(), 'listado' => $this->consultar('listado')->fetchColumn(),
            'orden' => $this->consultar('orden')->fetchColumn(), 'ficha' => $this->ficha($sistema), 'diseno' => Diseno::guardados($this->config, $this->tenantId)[$this->codigo] ?? null];
        if (is_string($clave) && in_array($clave, array_column($sistema['modulos'][$this->codigo]['columnasFormulario'] ?? [], 'name'), true)
            && $columna = $this->enDatos($datos, 'columna', $clave)->fetch(PDO::FETCH_ASSOC)) { // una lista de filas no tiene columna
            $foto['clave'] = $clave;
            $foto['columna'] = $columna;
            $foto['restricciones'] = $this->enDatos($datos, 'restricciones', $clave)->fetchAll(PDO::FETCH_ASSOC);
            $foto['antes'] = $this->conLlave ? null : $this->valores($datos, $clave);
        }
        return $foto;
    }

    /** $sistema es la configuración después del cambio y $clave, cómo se llama ahora el campo o la pestaña. */
    public function guardar($usuarioId, $accion, $descripcion, array $foto, array $sistema, ?PDO $datos, $clave, array $mas = []) {
        $this->config->exec(SQLQueries::deshacer()['tabla']);
        $this->consultar('olvidar');
        if ($this->conLlave) return; // sin un id numerado no hay cómo saber qué dato tenía cada registro
        if ($this->padre !== null) $mas['filas'] = $this->codigo;
        $d = ['accion' => $accion, 'ahora' => $clave, 'fichaDespues' => $this->ficha($sistema), 'version' => Diseno::guardados($this->config, $this->tenantId)[$this->codigo]['version'] ?? 0] + $mas + $foto;
        if (in_array($accion, ['tipo', 'a_lista', 'codigo'], true)) {
            $d['despues'] = $this->valores($datos, $accion === 'codigo' ? 'codigo' : $clave);
            if ($d['despues'] === null || ($accion !== 'codigo' && $foto['antes'] === null)) return;
        }
        $this->consultar('guardar', ['usuario_id' => $usuarioId, 'descripcion' => $descripcion, 'datos' => json_encode($d, JSON_UNESCAPED_UNICODE)]);
    }

    /** Vuelve atrás el cambio $id. Devuelve ['descripcion', 'clave' (campo), 'pestana', 'quitado' (módulo), 'aviso']. */
    public function ejecutar(PDO $datos, $id, array $sistema) {
        $ultimo = $this->ultimo();
        if (!$ultimo || $ultimo['id'] !== $id) throw new InvalidArgumentException('Ese cambio ya no se puede deshacer porque hubo otro después. Hay que abrir el diseño de nuevo');
        $d = json_decode($this->consultar('datos', ['id' => $id])->fetchColumn(), true);
        $campos = new Campos($this->config, $datos, $this->tenantId, $this->codigo, $sistema, $this->padre);
        $salida = ['descripcion' => $ultimo['descripcion']];
        if (!empty($d['lista'])) $salida['aviso'] = "La lista {$sistema['modulos'][$d['lista']]['plural']} queda en el menú; si no hace falta, se elimina en Módulos";
        switch ($d['accion']) {
            case 'agregar':
                $campos->eliminar($d['ahora']);
                break;
            case 'pestana_agregar':
            case 'pestana_crear':
                (new Pestanas($this->config, $this->tenantId, $this->codigo, $sistema))->quitar($d['ahora']);
                $salida['pestana'] = null;
                if (isset($d['modulo'])) {
                    (new Modulos($this->config, $datos, $this->tenantId, Diseno::sinDiseno($this->config, $this->tenantId)))->eliminar($d['modulo']);
                    $salida['quitado'] = $d['modulo'];
                }
                break;
            case 'pestana_quitar':
            case 'pestana_mover':
                $this->reponer($d, $sistema);
                if ($d['accion'] === 'pestana_quitar') $salida['pestana'] = $d['pestana'];
                else $salida['clave'] = $d['ahora'];
                break;
            case 'eliminar':
                $this->crearColumna($datos, $d);
                $this->reponer($d, $sistema);
                $salida['clave'] = $d['clave'];
                break;
            case 'formula':
                $datos->exec("ALTER TABLE \"{$this->codigo}\" DROP COLUMN \"{$d['clave']}\"");
                $this->crearColumna($datos, $d);
                $this->reponer($d, $sistema);
                $salida['clave'] = $d['clave'];
                break;
            case 'tipo':
            case 'a_lista':
                $this->volverColumna($datos, $d);
                if ($d['accion'] === 'a_lista') {
                    $f = array_column($sistema['modulos'][$this->codigo]['columnasFormulario'], null, 'name')[$d['ahora']];
                    $campos->renombrar($d['ahora'], $d['clave'], Diseno::columnaDe($f), $d['clave']);
                    $d['version'] = ($d['version'] ?? 0) + 1; // renombrar() ya dejó el diseño y la ficha con el nombre de antes
                    $d['fichaDespues'] = $this->ficha(Diseno::sinDiseno($this->config, $this->tenantId));
                }
                $this->reponer($d, $sistema);
                $salida['clave'] = $d['clave'];
                break;
            case 'encabezado':
                $this->reponer($d, $sistema);
                $salida['pestana'] = 'Registro';
                break;
            case 'columna':
                $this->reponer($d, $sistema);
                $salida['clave'] = $d['clave'];
                break;
            case 'reglas':
                if (isset($campos->unicos()[$d['clave']]) !== $d['unico']) $campos->hacerUnico($d['clave'], $campos->nombre($d['clave']), $d['unico']);
                $this->reponer($d, $sistema);
                $salida['clave'] = $d['clave'];
                break;
            case 'codigo':
                if (!empty($d['creo'])) $this->sinCambios($datos, 'codigo', $d['despues'], 'Código');
                $campos->sinCodigo();
                if (!empty($d['creo'])) {
                    $datos->exec("ALTER TABLE \"{$this->codigo}\" DROP COLUMN codigo");
                    $this->reponer($d, $sistema);
                }
                break;
            case 'sin_codigo':
                $campos->conCodigo(false);
        }
        $this->consultar('olvidar');
        return $salida;
    }

    // ----------------------------------------------------------------

    private function ficha(array $sistema) { return (json_decode($sistema['sistema']['fichas'] ?? '', true) ?: [])[$this->codigo] ?? null; }

    /** [id => dato como texto], sin los vacíos. null si son demasiados. */
    private function valores(PDO $datos, $clave) {
        if ((int)$datos->query("SELECT count(\"$clave\") FROM \"{$this->codigo}\"")->fetchColumn() > self::MAXIMO) return null;
        return $datos->query("SELECT id, \"$clave\"::text FROM \"{$this->codigo}\" WHERE \"$clave\" IS NOT NULL ORDER BY id")->fetchAll(PDO::FETCH_KEY_PAIR);
    }

    private function sinCambios(PDO $datos, $clave, array $despues, $nombre) {
        $n = count(array_filter($this->valores($datos, $clave) ?? [null], function ($v, $id) use ($despues) { return $v === null || !array_key_exists($id, $despues) || (string)$despues[$id] !== (string)$v; }, ARRAY_FILTER_USE_BOTH));
        // También cuenta un dato que después se dejó en blanco
        $ids = implode(',', array_map('intval', array_keys($despues))) ?: '0';
        $n += (int)$datos->query("SELECT count(*) FROM \"{$this->codigo}\" WHERE \"$clave\" IS NULL AND id IN ($ids)")->fetchColumn();
        if ($n) throw new InvalidArgumentException("No se puede deshacer porque después se escribieron datos en $nombre, en " . ($n === 1 ? 'un registro' : "$n registros"));
    }

    /** La columna que se eliminó, que no tenía datos. */
    private function crearColumna(PDO $datos, array $d) {
        $c = $d['columna'];
        if ($this->enDatos($datos, 'columna', $d['clave'])->fetch()) throw new InvalidArgumentException('No se puede deshacer porque ya hay otro campo con ese nombre');
        $exige = filter_var($c['exige'], FILTER_VALIDATE_BOOLEAN);
        if ($exige && $c['defecto'] === null && $datos->query("SELECT 1 FROM \"{$this->codigo}\" LIMIT 1")->fetchColumn()) throw new InvalidArgumentException('No se puede deshacer porque el campo es obligatorio y ya hay registros sin él');
        if (filter_var($c['generada'] ?? false, FILTER_VALIDATE_BOOLEAN)) { // un campo calculado
            $datos->exec("ALTER TABLE \"{$this->codigo}\" ADD COLUMN \"{$d['clave']}\" {$c['tipo']} GENERATED ALWAYS AS ({$c['defecto']}) STORED");
            return;
        }
        $datos->exec("ALTER TABLE \"{$this->codigo}\" ADD COLUMN \"{$d['clave']}\" {$c['tipo']}" . ($c['defecto'] !== null ? " DEFAULT {$c['defecto']}" : '') . ($exige ? ' NOT NULL' : ''));
        foreach ($d['restricciones'] as $r) $datos->exec("ALTER TABLE \"{$this->codigo}\" ADD CONSTRAINT \"{$r['conname']}\" {$r['definicion']}");
    }

    /** La columna con el tipo, el nombre y los datos que tenía. */
    private function volverColumna(PDO $datos, array $d) {
        $c = $d['columna'];
        $nombre = array_column(json_decode($d['formulario'], true), 'label', 'nombre')[$d['clave']];
        $this->sinCambios($datos, $d['ahora'], $d['despues'], $nombre);
        $exige = filter_var($c['exige'], FILTER_VALIDATE_BOOLEAN);
        $ids = implode(',', array_map('intval', array_keys($d['antes']))) ?: '0';
        if ($exige && $datos->query("SELECT 1 FROM \"{$this->codigo}\" WHERE id NOT IN ($ids) LIMIT 1")->fetchColumn()) throw new InvalidArgumentException("No se puede deshacer porque $nombre era obligatorio y hay registros nuevos sin ese dato");
        $tabla = "ALTER TABLE \"{$this->codigo}\"";
        if ($d['accion'] === 'a_lista') {
            foreach ($this->enDatos($datos, 'restricciones', $d['ahora'])->fetchAll(PDO::FETCH_ASSOC) as $r) if ($r['contype'] === 'f') $datos->exec("$tabla DROP CONSTRAINT \"{$r['conname']}\"");
            $datos->exec("$tabla RENAME COLUMN \"{$d['ahora']}\" TO \"{$d['clave']}\"");
        }
        $columna = "ALTER COLUMN \"{$d['clave']}\"";
        $antes = $datos->quote(json_encode((object)$d['antes'], JSON_UNESCAPED_UNICODE));
        $datos->exec("$tabla $columna DROP DEFAULT, $columna DROP NOT NULL, $columna TYPE {$c['tipo']} USING (CAST($antes AS jsonb)->>(id::text))::{$c['tipo']}");
        if ($c['defecto'] !== null) $datos->exec("$tabla $columna SET DEFAULT {$c['defecto']}");
        if ($exige) $datos->exec("$tabla $columna SET NOT NULL");
    }

    /** Campos, columnas y pestañas como estaban. El diseño también, salvo que se haya guardado después: en ese caso se queda el nuevo. */
    private function reponer(array $d, array $sistema) {
        $ahora = $this->ficha(Diseno::sinDiseno($this->config, $this->tenantId));
        if ($ahora != $d['fichaDespues']) throw new InvalidArgumentException('No se puede deshacer porque las pestañas del módulo cambiaron después');
        foreach (['formulario', 'listado'] as $x) {
            $this->consultar("quitar_$x");
            $this->config->prepare(SQLQueries::deshacer()["poner_$x"])->execute(['filas' => $d[$x]]);
        }
        $this->consultar('poner_orden', ['orden' => $d['orden']]);
        if ($ahora != $d['ficha']) {
            $fichas = json_decode(Diseno::sinDiseno($this->config, $this->tenantId)['sistema']['fichas'], true) ?: [];
            if ($d['ficha'] === null) unset($fichas[$this->codigo]);
            else $fichas[$this->codigo] = $d['ficha'];
            $this->config->prepare(SQLQueries::campos()['guardar_fichas'])->execute(['tenant_id' => $this->tenantId, 'valor' => json_encode((object)$fichas, JSON_UNESCAPED_UNICODE)]);
        }
        $disenos = Diseno::guardados($this->config, $this->tenantId);
        $version = $disenos[$this->codigo]['version'] ?? 0;
        if ($version !== $d['version'] || ($disenos[$this->codigo] ?? null) === $d['diseno']) return;
        $disenos[$this->codigo] = ['version' => $version + 1] + ($d['diseno'] ?? []);
        Diseno::escribir($this->config, $this->tenantId, $disenos);
    }

    private function enDatos(PDO $datos, $consulta, $clave) {
        $stmt = $datos->prepare(SQLQueries::deshacer()[$consulta]);
        $stmt->execute(['tabla' => $this->codigo, 'campo' => $clave]);
        return $stmt;
    }

    private function consultar($consulta, array $valores = []) {
        $stmt = $this->config->prepare(SQLQueries::deshacer()[$consulta]);
        $delPadre = in_array($consulta, ['ultimo', 'datos', 'olvidar', 'guardar'], true) ? $this->padre : null;
        $stmt->execute(['tenant_id' => $this->tenantId, 'codigo' => $delPadre ?? $this->codigo] + $valores);
        return $stmt;
    }
}
