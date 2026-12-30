<?php
/**
 * El listado de un módulo, resuelto en la base: búsqueda, filtros, orden y página se escriben en una sola consulta y PHP recibe solo las filas que se muestran.
 * Sirve para las tablas de los SP genéricos (CrudGenerico::listado) y para lo que entrega un SP propio o una consulta de SQLQueries.php.
 * Cada columna tiene una expresión SQL; las que la persona no puede ver no existen aquí, así que tampoco se puede buscar, ordenar ni filtrar por ellas.
 * Los valores van siempre como parámetros, y los nombres salen de la configuración o de la base, nunca de la petición.
 */
class Listado {
    const NUMEROS = ['int2', 'int4', 'int8', 'numeric', 'float4', 'float8'];
    const FECHAS = ['date', 'timestamp', 'timestamptz', 'time', 'timetz'];
    const TROZO = 1000; // filas que se leen juntas al recorrerlo entero

    private $db;
    private $desde;
    private $salida;
    private $enJson;
    private $columnas = []; // nombre => [expresión, tipo de PostgreSQL]
    private $propio; // orden en que se entrega si no se pide otro
    private $orden;
    private $alEntregar;
    private $donde = [];
    private $valores = [];

    private function __construct(PDO $db, $desde) {
        $this->db = $db;
        $this->desde = $desde;
        $consulta = $db->query("SELECT t.* FROM $desde LIMIT 0");
        for ($i = 0; $i < $consulta->columnCount(); $i++) {
            $c = $consulta->getColumnMeta($i);
            $this->columnas[$c['name']] = ['t.' . self::nombre($c['name']), $c['native_type']];
        }
    }

    /** Una tabla. $llave: sus columnas si no tiene un id numerado (sql/sp_crud_llave.sql). $referencias: los nombres de otros módulos que acompañan a cada fila. */
    public static function deTabla(PDO $db, $tabla, $llave, array $referencias) {
        $l = new self($db, self::nombre($tabla) . ' t');
        $textos = function (array $ref) use ($db, $tabla) {
            $stmt = $db->prepare('SELECT sp_crud_textos(?, ?::jsonb)');
            $stmt->execute([$tabla, json_encode($ref)]);
            return $stmt->fetchColumn();
        };
        $l->enJson = true;
        $l->salida = 'to_jsonb(t)' . (isset($l->columnas['id']) && $llave !== null ? " || jsonb_build_object('id_valor', t.id)" : '') . $textos($referencias);
        $l->propio = ['t.id'];
        if ($llave !== null) {
            $columnas = array_map(function ($c) { return 't.' . self::nombre($c); }, $llave);
            $id = $llave ? 'sp_llave_texto(to_jsonb(t), ARRAY[' . implode(', ', array_map([$db, 'quote'], $llave)) . '])' : 't.tableoid::text || t.ctid::text';
            if (isset($l->columnas['id'])) $l->columnas['id_valor'] = $l->columnas['id'];
            $l->columnas['id'] = ["($id)", 'text'];
            $l->salida .= " || jsonb_build_object('id', $id)";
            $l->propio = $columnas ?: ['t.ctid'];
        }
        foreach ($referencias as $r) $l->columnas[$r['como']] = ["(('{}'::jsonb" . $textos([$r]) . ') ->> ' . $db->quote($r['como']) . ')', 'text'];
        return $l;
    }

    /** Lo que entrega una consulta, en su mismo orden. $enJson: cada fila sale como la de los SP genéricos, con sus números y fechas en JSON. */
    public static function deConsulta(PDO $db, $consulta, $enJson) {
        $l = new self($db, "(SELECT x.*, row_number() OVER () AS orden_propio FROM ($consulta) x) t");
        unset($l->columnas['orden_propio']);
        $l->enJson = $enJson;
        $l->salida = $enJson ? "to_jsonb(t) - 'orden_propio'" : 't.*';
        $l->propio = ['t.orden_propio'];
        return $l;
    }

    /** Deja solo las columnas que entrega $cuales, que recibe y devuelve [nombre => ...]; se aplica también a cada fila. */
    public function visibles(callable $cuales) {
        $this->columnas = array_intersect_key($this->columnas, $cuales($this->columnas));
        $this->alEntregar = $cuales;
        return $this;
    }

    /** Los nombres que están en otra base: $columna muestra el de $mapa que corresponde a $de. */
    public function traducir($columna, $de, array $mapa) {
        if (isset($this->columnas[$de])) $this->columnas[$columna] = ['(' . $this->valor(json_encode((object)$mapa), 'jsonb') . " ->> {$this->columnas[$de][0]}::text)", 'text'];
    }

    private static function nombre($n) { return '"' . str_replace('"', '""', $n) . '"'; }

    // ----- Partes de una condición -----

    public function tiene($columna) { return isset($this->columnas[$columna]); }

    public function valor($v, $tipo = 'text') {
        $clave = ':v' . count($this->valores) . '_';
        $this->valores[$clave] = str_replace("\0", '', mb_scrub((string)$v, 'UTF-8')); // PostgreSQL rechaza un texto con otros caracteres
        return "CAST($clave AS $tipo)";
    }

    private function es($columna, array $tipos) { return in_array($this->columnas[$columna][1], $tipos, true); }

    private function compuesta($columna) { return $this->es($columna, ['json', 'jsonb']) || $this->columnas[$columna][1][0] === '_'; }

    public function vacio($columna) {
        return "COALESCE({$this->columnas[$columna][0]}::text, '') " . ($this->compuesta($columna) ? "IN ('', '[]', '{}')" : "= ''");
    }

    /** Como se escribe el dato: 1000.00 es 1000 */
    public function texto($columna) {
        $x = $this->columnas[$columna][0];
        if ($this->es($columna, ['numeric', 'float4', 'float8'])) return "trim_scale($x::numeric)::text";
        return $this->es($columna, ['bool']) ? "CASE WHEN $x THEN '1' WHEN NOT $x THEN '' END" : "$x::text";
    }

    public function numero($columna) {
        $x = $this->columnas[$columna][0];
        return $this->es($columna, self::NUMEROS) ? "$x::numeric" : "COALESCE(substring($x::text from '^\\s*([-+]{0,1}\\d+(?:\\.\\d+){0,1})')::numeric, 0)";
    }

    public function siNo($columna) {
        $x = $this->columnas[$columna][0];
        return $this->es($columna, ['bool']) ? $x : "(lower(NULLIF($x::text, '')) IN ('1', 'true', 'on', 'yes', 't'))";
    }

    /** Sin mayúsculas ni tildes, igual que Filtros::plano() */
    public static function plano($sql) {
        return "btrim(translate(lower($sql), 'ÁÉÍÓÚÜÑáéíóúü', 'aeiouuñaeiouu'), E' \\t\\n\\r')";
    }

    // ----- Qué filas -----

    public function donde($condicion) { $this->donde[] = "($condicion)"; }

    public function ninguna() { $this->donde('FALSE'); }

    public function conIds(array $ids) {
        $entero = $this->es('id', ['int2', 'int4', 'int8']);
        $this->donde($this->columnas['id'][0] . ($entero ? '' : '::text') . ' IN (SELECT jsonb_array_elements_text(' . $this->valor(json_encode(array_map('strval', array_values($ids))), 'jsonb') . ')' . ($entero ? '::bigint' : '') . ')');
    }

    /** Las filas en que alguna columna contiene el texto. Los números se revisan solo donde el listado los entrega como tales. */
    public function buscar($texto) {
        $partes = [];
        foreach ($this->columnas as $c => $def) {
            if ($this->compuesta($c) || $this->es($c, ['bool']) || (!$this->enJson && $this->es($c, ['int2', 'int4', 'int8', 'float4', 'float8']))) continue;
            $partes[] = $this->enJson && $this->es($c, ['timestamp', 'timestamptz']) ? "to_jsonb({$def[0]}) #>> '{}'" : $def[0] . '::text';
        }
        if (!$partes) return $this->ninguna();
        $this->donde('position(lower(' . $this->valor($texto) . ') in lower(concat_ws(chr(1), ' . implode(', ', $partes) . '))) > 0');
    }

    /** Las celdas vacías quedan al final en orden ascendente y al principio en descendente. Una columna de texto con números se ordena por su valor. */
    public function ordenar($columna, $descendente) {
        $hacia = $descendente ? ' DESC NULLS FIRST' : ' ASC NULLS LAST';
        if (!isset($this->columnas[$columna])) return;
        list($x, $tipo) = $this->columnas[$columna];
        if ($columna === 'id' && $tipo === 'text' && $this->propio !== ['t.orden_propio']) $claves = $this->propio;
        elseif (in_array($tipo, self::NUMEROS, true) || in_array($tipo, self::FECHAS, true) || $tipo === 'bool') $claves = [$x];
        else {
            $x = "NULLIF($x::text, '')";
            $claves = ["CASE WHEN $x ~ '^-{0,1}\\d{1,30}(\\.\\d{1,30}){0,1}$' THEN $x::numeric END", "lower($x)"];
        }
        $this->orden = array_map(function ($c) use ($hacia) { return $c . $hacia; }, $claves);
    }

    // ----- Resultado -----

    private function consulta($que, $final = '') {
        return "SELECT $que FROM {$this->desde}" . ($this->donde ? ' WHERE ' . implode(' AND ', $this->donde) : '') . $final;
    }

    private function ordenado() { return ' ORDER BY ' . implode(', ', array_unique(array_merge($this->orden ?? [], $this->propio))); }

    /** Con sus valores puestos: solo los que usa esa consulta. */
    private function preparar($sql, array $opciones = []) {
        $stmt = $this->db->prepare($sql, $opciones);
        $stmt->execute(array_filter($this->valores, function ($clave) use ($sql) { return strpos($sql, $clave) !== false; }, ARRAY_FILTER_USE_KEY));
        return $stmt;
    }

    private function entregar(array $fila) {
        if ($this->enJson) $fila = json_decode($fila['f'], true);
        else unset($fila['orden_propio']);
        return $this->alEntregar ? ($this->alEntregar)($fila) : $fila;
    }

    private function que() { return $this->enJson ? "{$this->salida} AS f" : $this->salida; }

    public function total() { return (int)$this->preparar($this->consulta('count(*)'))->fetchColumn(); }

    public function pagina($desde, $cuantas) {
        $sql = $this->consulta($this->que(), $this->ordenado() . ' LIMIT ' . (int)$cuantas . ' OFFSET ' . max(0, (int)$desde));
        return array_map([$this, 'entregar'], $this->preparar($sql)->fetchAll(PDO::FETCH_ASSOC));
    }

    /** Todas las filas, de a poco, para no tenerlas juntas en la memoria. */
    public function filas() {
        static $n = 0;
        $cursor = 'listado_' . ++$n;
        $abre = !$this->db->inTransaction();
        if ($abre) $this->db->beginTransaction();
        try {
            // DECLARE no admite parámetros: PDO los escribe entre comillas
            $this->preparar("DECLARE $cursor NO SCROLL CURSOR FOR " . $this->consulta($this->que(), $this->ordenado()), [PDO::ATTR_EMULATE_PREPARES => true]);
            do {
                $trozo = $this->db->query('FETCH ' . self::TROZO . " FROM $cursor")->fetchAll(PDO::FETCH_ASSOC);
                foreach ($trozo as $fila) yield $this->entregar($fila);
            } while (count($trozo) === self::TROZO);
        } finally {
            if ($abre && $this->db->inTransaction()) $this->db->rollBack(); // solo se leyó; cierra también el cursor
        }
    }

    /** [valor => texto] distintos y no vacíos de una columna, con lo que muestra otra. */
    public function distintos($columna, $muestra) {
        list($valor, $texto) = [$this->texto($columna), $this->texto($muestra)];
        return $this->preparar($this->consulta("$valor AS valor, COALESCE(max($texto), $valor) AS texto", ($this->donde ? ' AND ' : ' WHERE ') . "NULLIF($valor, '') IS NOT NULL GROUP BY 1 ORDER BY 1"))->fetchAll(PDO::FETCH_KEY_PAIR);
    }
}
