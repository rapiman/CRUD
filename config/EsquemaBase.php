<?php
require_once __DIR__ . '/Campos.php';

/**
 * Lee las tablas de una base PostgreSQL y propone un módulo por cada una, para crear un tenant desde ella (config/AltaTenant.php).
 * Solo consulta el catálogo: no lee registros ni cambia nada. tablas() es la lista para elegir y definicion() entrega los "modulos" de crear_tenant.php.
 * Estado de cada tabla:
 *   completo   se puede ver, crear, editar y eliminar
 *   consulta   solo se puede ver (sistema.soloConsulta): no tiene llave, o exige un dato que el formulario no sabe pedir
 *   no         no se puede usar
 * "llave" es null si la tabla tiene un id que se numera solo. Si no, son las columnas que identifican a cada registro
 * (herramientas/sql/sp_crud_llave.sql), y una lista vacía si no hay cómo distinguirlos.
 */
class EsquemaBase {
    const NOMBRE = '/^[a-z][a-z0-9_]{0,39}$/D';
    const DEL_SISTEMA = '/^(sis_|cfg_)/';
    const PARA_MOSTRAR = ['nombre', 'name', 'titulo', 'title', 'razon_social', 'descripcion', 'description', 'glosa', 'codigo', 'code', 'username', 'email', 'numero'];
    const MAX_PESTANAS = 6;

    private $db;
    private $reservadas;
    private $tablas;

    public function __construct(PDO $db) {
        $this->db = $db;
        $this->reservadas = $this->columna("SELECT word FROM pg_get_keywords() WHERE catcode IN ('R', 'T')");
    }

    /** Lista para elegir: [tabla => tabla, plural, singular, genero, registros (aproximado, null si no se sabe), estado, motivo, llave, campos, omitidos, apuntaA] */
    public function tablas() {
        return array_map(function ($t) {
            $apunta = array_values(array_unique(array_filter(array_column($t['campos'], 'apunta'), function ($d) use ($t) { return $d !== $t['tabla']; })));
            return array_diff_key($t, ['campos' => 1]) + ['campos' => count($t['campos']), 'apuntaA' => $apunta];
        }, $this->leer());
    }

    /** Tablas de otros esquemas, que no se ofrecen. */
    public function fueraDePublic() {
        return (int)$this->columna("SELECT count(*) FROM pg_class c JOIN pg_namespace n ON n.oid = c.relnamespace
            WHERE c.relkind IN ('r', 'p') AND NOT c.relispartition AND n.nspname NOT LIKE 'pg\\_%' AND n.nspname NOT IN ('public', 'information_schema')")[0];
    }

    /**
     * $elegidas: tablas de la lista. Devuelve ['modulos' => ..., 'soloConsulta' => [códigos]].
     */
    public function definicion(array $elegidas) {
        $todas = $this->leer();
        foreach ($elegidas as $tabla) {
            if (!is_string($tabla) || !isset($todas[$tabla])) throw new InvalidArgumentException('Una de las tablas elegidas no existe');
            if ($todas[$tabla]['estado'] === 'no') throw new InvalidArgumentException("La tabla $tabla no se puede usar: {$todas[$tabla]['motivo']}");
        }
        if (!$elegidas) throw new InvalidArgumentException('Falta elegir al menos una tabla');
        $modulos = $soloConsulta = [];
        foreach (array_intersect_key($todas, array_flip($elegidas)) as $tabla => $t) {
            if ($t['estado'] === 'consulta') $soloConsulta[] = $tabla;
            $campos = [];
            foreach ($t['campos'] as $c) {
                $destino = $c['apunta'];
                unset($c['apunta']);
                // Sin el otro módulo, o sin un texto que mostrar de él, queda el valor
                if ($destino !== null && in_array($destino, $elegidas, true) && $todas[$destino]['mostrar'] !== null) {
                    $c = ['nombre' => $c['nombre'], 'tipo' => 'select', 'modulo' => $destino, 'mostrar' => $todas[$destino]['mostrar']]
                        + ($todas[$destino]['llave'] === null ? [] : ['clave' => $todas[$destino]['llave'][0]]) + $c;
                }
                $campos[] = $c;
            }
            $modulos[$tabla] = ['singular' => $t['singular'], 'plural' => $t['plural'], 'genero' => $t['genero'], 'campos' => $campos] + ($t['llave'] === null ? [] : ['llave' => $t['llave']]);
        }
        foreach ($modulos as $tabla => $m) {
            foreach ($m['campos'] as $c) {
                $padre = $c['modulo'] ?? null;
                if ($padre === null || $padre === $tabla || !($c['formulario'] ?? true) || count($modulos[$padre]['ficha']['pestanas'] ?? []) >= self::MAX_PESTANAS) continue;
                $usadas = array_column($modulos[$padre]['ficha']['pestanas'] ?? [], 'nombre');
                $nombre = in_array($m['plural'], array_merge($usadas, ['Listado', 'Registro', 'Estados', 'Historial']), true) ? "{$m['plural']} ({$c['etiqueta']})" : $m['plural'];
                if (!in_array($nombre, $usadas, true)) $modulos[$padre]['ficha']['pestanas'][] = ['nombre' => $nombre, 'modulo' => $tabla, 'por' => $c['nombre']];
            }
        }
        return ['modulos' => $modulos, 'soloConsulta' => $soloConsulta];
    }

    // ---------------------------------------------------------------- Lectura

    private function leer() {
        if ($this->tablas !== null) return $this->tablas;
        $llaves = $this->llaves();
        $unicoId = array_flip($this->columna("SELECT DISTINCT c.relname FROM pg_index i JOIN pg_class c ON c.oid = i.indrelid JOIN pg_attribute a ON a.attrelid = c.oid AND a.attnum = i.indkey[0]
            WHERE i.indisunique AND i.indnkeyatts = 1 AND i.indpred IS NULL AND a.attname = 'id' AND c.relnamespace = 'public'::regnamespace"));
        $enlaces = $this->agrupar("SELECT c.relname AS tabla, a.attname AS columna, d.relname AS destino, b.attname AS destino_columna, d.relnamespace = 'public'::regnamespace AS aqui
            FROM pg_constraint k JOIN pg_class c ON c.oid = k.conrelid JOIN pg_class d ON d.oid = k.confrelid
            JOIN pg_attribute a ON a.attrelid = c.oid AND a.attnum = k.conkey[1] JOIN pg_attribute b ON b.attrelid = d.oid AND b.attnum = k.confkey[1]
            WHERE k.contype = 'f' AND cardinality(k.conkey) = 1 AND c.relnamespace = 'public'::regnamespace ORDER BY k.conname");
        $opciones = $this->opcionesDeCheck();
        $enums = [];
        foreach ($this->agrupar('SELECT enumtypid::regtype::text AS tabla, enumlabel AS valor FROM pg_enum ORDER BY enumtypid, enumsortorder') as $tipo => $v) $enums[$tipo] = array_column($v, 'valor');
        $columnas = $this->agrupar("SELECT c.relname AS tabla, a.attname AS columna, t.typtype AS clase, CASE WHEN t.typtype = 'd' THEN t.typbasetype ELSE a.atttypid END::regtype::text AS tipo,
                CASE WHEN a.atttypid IN ('varchar'::regtype, 'bpchar'::regtype) AND a.atttypmod > 4 THEN a.atttypmod - 4 END AS largo,
                a.attnotnull AS exigida, a.atthasdef OR a.attidentity <> '' AS con_valor, a.attgenerated <> '' OR a.attidentity = 'a' AS calculada
            FROM pg_attribute a JOIN pg_class c ON c.oid = a.attrelid JOIN pg_type t ON t.oid = a.atttypid
            WHERE a.attnum > 0 AND NOT a.attisdropped AND c.relkind IN ('r', 'p') AND NOT c.relispartition AND c.relnamespace = 'public'::regnamespace ORDER BY c.relname, a.attnum");
        $registros = $this->db->query("SELECT relname, CASE WHEN reltuples >= 0 THEN reltuples::bigint END FROM pg_class WHERE relkind IN ('r', 'p') AND NOT relispartition AND relnamespace = 'public'::regnamespace")->fetchAll(PDO::FETCH_KEY_PAIR);

        $this->tablas = [];
        foreach ($columnas as $tabla => $cols) {
            if (preg_match(self::DEL_SISTEMA, $tabla)) continue;
            $this->tablas[$tabla] = $this->tabla($tabla, $cols, $llaves[$tabla] ?? [], isset($unicoId[$tabla]), array_column($enlaces[$tabla] ?? [], null, 'columna'), $opciones[$tabla] ?? [], $enums)
                + ['registros' => isset($registros[$tabla]) ? (int)$registros[$tabla] : null];
        }
        // Se enlaza solo con la columna que identifica a los registros de otra tabla que se pueda usar
        foreach ($this->tablas as &$t) {
            foreach ($t['campos'] as &$c) {
                if ($c['apunta'] === null) continue;
                list($destino, $columna) = $c['apunta'];
                $otra = $this->tablas[$destino] ?? null;
                $c['apunta'] = $otra && $otra['estado'] !== 'no' && ($otra['llave'] ?? ['id']) === [$columna] ? $destino : null;
            }
            unset($c);
        }
        unset($t);
        return $this->tablas;
    }

    private function tabla($tabla, array $columnas, array $llaves, $idUnico, array $enlaces, array $checks, array $enums) {
        $campos = $omitidos = $obligatorios = [];
        $id = array_column($columnas, null, 'columna')['id'] ?? null;
        $llave = $id && $idUnico && $id['con_valor'] && in_array($id['tipo'], ['smallint', 'integer', 'bigint'], true) ? null : self::elegirLlave($llaves);
        foreach ($columnas as $c) {
            $nombre = $c['columna'];
            if ($nombre === 'id') {
                if ($llave === null) continue;
                // En cada fila "id" nombra al registro: el valor de la columna va aparte
                $campo = $this->campo(['columna' => 'id_valor'] + $c, null, $checks['id'] ?? null, $enums);
                if ($campo !== null) $campos[] = ['etiqueta' => 'ID'] + ($c['con_valor'] ? ['requerido' => false, 'formulario' => false] : []) + $campo;
                elseif ($c['exigida'] && !$c['con_valor']) $obligatorios[] = $nombre;
                continue;
            }
            if (in_array($nombre, ['created_at', 'updated_at'], true)) {
                if ($c['exigida'] && !$c['con_valor']) $obligatorios[] = $nombre;
                continue;
            }
            $campo = null;
            if (!preg_match(self::NOMBRE, $nombre) || in_array($nombre, $this->reservadas, true)) $motivo = 'su nombre no se admite';
            elseif (in_array($nombre, Campos::EXCLUIDOS[$tabla] ?? [], true)) $motivo = 'el sistema usa ese nombre para otra cosa';
            elseif (preg_match(Diseno::SECRETOS, $nombre)) $motivo = 'parece una clave';
            else {
                $motivo = "es de tipo {$c['tipo']}";
                $campo = $this->campo($c, $enlaces[$nombre] ?? null, $checks[$nombre] ?? null, $enums);
            }
            if ($campo === null) {
                $omitidos[] = ['campo' => $nombre, 'motivo' => $motivo];
                if ($c['exigida'] && !$c['con_valor']) $obligatorios[] = $nombre;
                continue;
            }
            // La base le pone su valor, y no cambia
            if (in_array($nombre, $llave ?? [], true) && $c['con_valor'] && in_array($c['tipo'], ['smallint', 'integer', 'bigint', 'uuid'], true)) $campo = ['requerido' => false, 'formulario' => false] + $campo;
            $campos[] = $campo;
        }
        list($plural, $singular, $genero) = self::nombres($tabla);
        $estado = 'completo';
        $motivo = null;
        if (!preg_match(self::NOMBRE, $tabla) || in_array($tabla, $this->reservadas, true) || in_array($tabla, Campos::PANTALLAS, true)) {
            $estado = 'no';
            $motivo = 'el nombre de la tabla no se admite, o lo usa el sistema';
        } elseif (!$campos) {
            $estado = 'no';
            $motivo = 'no tiene campos que se puedan mostrar';
        } elseif ($llave === []) {
            $estado = 'consulta';
            $motivo = 'no tiene una llave que distinga a cada registro';
        } elseif ($obligatorios) {
            $estado = 'consulta';
            $motivo = 'exige ' . implode(', ', $obligatorios) . ', que el formulario no puede pedir';
        }
        return ['tabla' => $tabla, 'plural' => $plural, 'singular' => $singular, 'genero' => $genero, 'estado' => $estado, 'motivo' => $motivo, 'llave' => $llave,
            'mostrar' => self::paraMostrar(array_filter($campos, function ($c) { return $c['nombre'] !== 'id_valor'; })), 'obligatorios' => $obligatorios, 'omitidos' => $omitidos, 'campos' => $campos];
    }

    /** Las columnas que no se pueden repetir ni quedar vacías, de cada tabla: [tabla => [[columnas], ...]], primero la llave primaria y después las de menos columnas. */
    private function llaves() {
        $salida = [];
        foreach ($this->agrupar("SELECT c.relname AS tabla, i.indexrelid AS indice, a.attname AS columna, a.attnotnull AS exigida
            FROM pg_index i JOIN pg_class c ON c.oid = i.indrelid CROSS JOIN LATERAL unnest(i.indkey::smallint[]) WITH ORDINALITY x(n, orden) JOIN pg_attribute a ON a.attrelid = c.oid AND a.attnum = x.n
            WHERE i.indisunique AND i.indisvalid AND i.indpred IS NULL AND i.indexprs IS NULL AND x.orden <= i.indnkeyatts AND c.relnamespace = 'public'::regnamespace
            ORDER BY i.indisprimary DESC, i.indnkeyatts, i.indexrelid, x.orden") as $tabla => $columnas) {
            $indices = [];
            foreach ($columnas as $c) {
                $indices[$c['indice']]['columnas'][] = $c['columna'];
                if (!$c['exigida']) $indices[$c['indice']]['vacia'] = true;
            }
            $salida[$tabla] = array_column(array_filter($indices, function ($i) { return empty($i['vacia']); }), 'columnas');
        }
        return $salida;
    }

    /** La primera que no muestra una clave, porque el valor de la llave va en la dirección de cada registro. */
    private static function elegirLlave(array $llaves) {
        foreach ($llaves as $columnas) if (!preg_grep(Diseno::SECRETOS, $columnas)) return $columnas;
        return [];
    }

    /** El campo como en el JSON de crear_tenant.php, más "apunta" (la tabla y columna enlazadas, o null). null si no hay cómo mostrarlo. */
    private function campo(array $c, $enlace, $check, array $enums) {
        $nombre = $c['columna'];
        $largo = $c['largo'];
        $opciones = $c['clase'] === 'e' ? $enums[$c['tipo']] ?? [] : $check;
        $reglas = [];
        switch ($c['tipo']) {
            case 'boolean':
                $tipo = 'checkbox';
                break;
            case 'smallint': case 'integer': case 'bigint':
                $reglas = ['step' => 1];
                // sigue
            case 'numeric': case 'real': case 'double precision':
                $tipo = 'number';
                break;
            case 'date':
                $tipo = 'date';
                break;
            case 'time without time zone':
                $tipo = 'time';
                break;
            case 'timestamp without time zone': case 'timestamp with time zone':
                $tipo = 'datetime';
                break;
            case 'character varying': case 'character': case 'text': case 'citext':
                if ($largo !== null && $largo <= 255) $reglas = ['maxLength' => $largo];
                if (preg_match('/(^|_)(email|correo|mail)$/', $nombre)) $tipo = 'email';
                elseif (preg_match('/(^|_)(telefono|celular|fono|phone)$/', $nombre)) $tipo = 'tel';
                // Un texto sin límite suele ser corto si por su nombre identifica al registro
                elseif ($largo === null ? !in_array($nombre, array_diff(self::PARA_MOSTRAR, ['descripcion', 'description', 'glosa']), true) : $largo > 255) $tipo = 'textarea';
                else $tipo = 'text';
                break;
            case 'uuid':
                $tipo = 'text';
                break;
            default:
                if ($c['clase'] !== 'e') return null;
                $tipo = 'text';
        }
        if ($opciones && $tipo !== 'number' && $tipo !== 'checkbox') {
            $tipo = 'select';
            $reglas = ['opciones' => $opciones];
        }
        $requerido = $c['exigida'] && !$c['con_valor'] && $tipo !== 'checkbox' && !$c['calculada'];
        $campo = ['nombre' => $nombre, 'etiqueta' => self::etiqueta($nombre), 'tipo' => $tipo, 'requerido' => $requerido] + $reglas;
        if ($c['calculada']) $campo['formulario'] = false;
        $enlazado = $enlace !== null && $enlace['aqui'] && in_array($tipo, ['number', 'text', 'textarea', 'email', 'tel'], true) && !$c['calculada'] && preg_match(self::NOMBRE, $enlace['destino_columna']);
        return $campo + ['apunta' => $enlazado ? [$enlace['destino'], $enlace['destino_columna']] : null];
    }

    /** Los textos de un CHECK del tipo estado IN ('a', 'b'): [tabla => [columna => [valores]]] */
    private function opcionesDeCheck() {
        $salida = [];
        $sql = "SELECT c.relname AS tabla, a.attname AS columna, pg_get_constraintdef(k.oid) AS regla FROM pg_constraint k JOIN pg_class c ON c.oid = k.conrelid
            JOIN pg_attribute a ON a.attrelid = c.oid AND a.attnum = k.conkey[1] WHERE k.contype = 'c' AND cardinality(k.conkey) = 1 AND c.relnamespace = 'public'::regnamespace";
        foreach ($this->db->query($sql)->fetchAll(PDO::FETCH_ASSOC) as $r) {
            // Solo si la regla completa es la lista: con otras condiciones, las opciones podrían no ser esas
            if (!preg_match('/^CHECK \(+"?\w+"?\)?(?:::[a-z ]+)?\)? = ANY \(+ARRAY\[(.+?)\]\)?(?:::[a-z \[\]]+)?\)+$/s', $r['regla'], $m)) continue;
            preg_match_all("/'((?:[^']|'')*)'::/", $m[1], $x);
            $valores = array_map(function ($v) { return str_replace("''", "'", $v); }, $x[1]);
            if ($valores && max(array_map('mb_strlen', $valores)) <= 100) $salida[$r['tabla']][$r['columna']] = $valores;
        }
        return $salida;
    }

    // ---------------------------------------------------------------- Nombres

    private static function etiqueta($nombre) {
        return ucfirst(trim(str_replace('_', ' ', preg_replace('/_id$/', '', $nombre))));
    }

    /** Propuesta para la persona, que la puede cambiar: [plural, singular, género] */
    private static function nombres($tabla) {
        $plural = self::etiqueta($tabla);
        $palabras = explode(' ', $plural);
        $n = count($palabras) - 1;
        if (strlen($palabras[$n]) > 3) $palabras[$n] = preg_match('/[^aeiou]es$/', $palabras[$n]) && !preg_match('/(bre|tre|cle|lle|que|che|gre|te|je|de|ge|ve)s$/', $palabras[$n]) ? substr($palabras[$n], 0, -2) : preg_replace('/([aeiou])s$/', '$1', $palabras[$n]);
        return [$plural, ucfirst(implode(' ', $palabras)), preg_match('/(a|cion|dad)$/', $palabras[$n]) ? 'F' : 'M'];
    }

    /** El campo que representa al registro en las listas de otros módulos, o null. */
    private static function paraMostrar(array $campos) {
        $textos = array_column(array_filter($campos, function ($c) { return in_array($c['tipo'], ['text', 'email', 'tel', 'textarea'], true); }), null, 'nombre');
        foreach (self::PARA_MOSTRAR as $nombre) if (isset($textos[$nombre])) return $nombre;
        foreach ($textos as $nombre => $c) if (preg_match('/^(nombre|name|titulo)_|_(nombre|name)$/', $nombre)) return $nombre;
        foreach ($textos as $nombre => $c) if ($c['tipo'] === 'text') return $nombre;
        return null;
    }

    private function agrupar($sql) {
        $salida = [];
        foreach ($this->db->query($sql)->fetchAll(PDO::FETCH_ASSOC) as $f) $salida[$f['tabla']][] = $f;
        return $salida;
    }

    private function columna($sql) {
        return $this->db->query($sql)->fetchAll(PDO::FETCH_COLUMN);
    }
}
