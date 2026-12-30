<?php
/**
 * Descarga de un listado como .xlsx, sin librerías: el archivo es un ZIP con unos pocos XML.
 * Salen solo las columnas configuradas para el listado; "columnas" en la petición elige cuáles y en qué orden.
 */
class ExportarExcel {
    const TIPO = 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet';
    const ZONA = 'America/Santiago';
    // Posición de cada formato en styles.xml
    const E_TITULO = 1, E_FECHA = 2, E_FECHA_HORA = 3, E_MILES = 4, E_MILES_DECIMAL = 5, E_TEXTO = 6, E_HORA = 7, E_DECIMALES = 8; // 1, 3 y 4 decimales

    /** Envía el archivo. Devuelve false, sin enviar nada, si no queda ninguna columna. $filas: un arreglo, o una función que cada vez las entrega desde la primera. */
    public static function enviar(array $modulo, $filas, $pedidas) {
        if (is_array($filas)) $filas = function () use ($filas) { return $filas; };
        $columnas = self::columnas($modulo, $filas, $pedidas);
        if (!$columnas) return false;
        self::descargar(self::archivo($modulo['plural'] ?? 'Listado', $columnas, $filas));
        return true;
    }

    public static function descargar($archivo) {
        header('Content-Type: ' . self::TIPO);
        header('Content-Disposition: attachment; filename="listado.xlsx"');
        header('Content-Length: ' . strlen($archivo));
        header('Cache-Control: no-store');
        echo $archivo;
    }

    private static function columnas(array $modulo, callable $filas, $pedidas) {
        $titulos = array_column($modulo['columnasTablas'] ?? [], 'title', 'field');
        unset($titulos['operate']);
        $campos = $pedidas === null ? array_keys($titulos) : array_unique(explode(',', $pedidas));
        $tipos = array_column($modulo['columnasFormulario'] ?? [], 'type', 'name');
        $reglas = array_column($modulo['columnasFormulario'] ?? [], 'validations', 'name');
        $columnas = [];
        foreach ($campos as $campo) {
            if (!isset($titulos[$campo])) continue;
            $columnas[] = ['campo' => $campo, 'titulo' => $titulos[$campo],
                'tipo' => self::tipo($campo, $tipos[$campo] ?? null, $filas), 'formato' => array_intersect_key((array)($reglas[$campo] ?? []), ['formato' => 1, 'decimales' => 1])];
        }
        return $columnas;
    }

    /** Las mismas reglas que aplicarFormateadores() en app.js. */
    private static function tipo($campo, $formulario, callable $filas) {
        if (in_array($campo, ['activo', 'activa', 'es_activo'], true)) return 'estado';
        if ($formulario === 'checkbox' || in_array($campo, ['tiene_iva', 'es_principal', 'requiere_cliente', 'requiere_referencia'], true)) return 'si_no';
        if ($campo === 'created_at' || in_array($formulario, ['date', 'datetime', 'datetime-local'], true)) return 'fecha';
        if (strpos($campo, 'precio') !== false) return 'precio';
        if ($formulario === 'number') return 'numero';
        if ($formulario !== null && $formulario !== 'solo_lectura') return 'texto';

        // Columna que no está en el formulario: se decide por sus valores, todos juntos
        $tipo = null;
        foreach ($filas() as $fila) {
            $v = $fila[$campo] ?? null;
            if ($v === null || $v === '') continue;
            if (!is_string($v)) $este = 'numero'; // los sí/no se reconocen al escribir la celda
            elseif (preg_match('/^-?(0|[1-9]\d{0,14})(\.\d+)?$/', $v)) $este = 'numero';
            elseif (preg_match('/^\d{4}-\d{2}-\d{2}([ T]\d{2}:\d{2}.*)?$/', $v)) $este = 'fecha';
            else return 'texto';
            if ($tipo !== null && $tipo !== $este) return 'texto';
            $tipo = $este;
        }
        return $tipo ?? 'texto';
    }

    /** [contenido XML, atributos, ancho en caracteres] de una celda, o null si va vacía. */
    private static function celda($v, $tipo, array $formato = []) {
        if ($v === null || $v === '' || $v === []) return null;
        if (is_array($v)) $v = json_encode($v, JSON_UNESCAPED_UNICODE);
        if ($tipo === 'estado' || $tipo === 'si_no' || is_bool($v)) {
            $si = filter_var($v, FILTER_VALIDATE_BOOLEAN) || $v === 't';
            return self::texto($tipo === 'estado' ? ($si ? 'Activo' : 'Inactivo') : ($si ? 'Sí' : 'No'));
        }
        if ($tipo === 'fecha') {
            return self::fecha((string)$v) ?? self::texto($v);
        }
        // Excel guarda 15 cifras: un número más largo, como el de una tarjeta, se dañaría
        $esNumero = is_int($v) || is_float($v) || ($tipo !== 'texto' && is_numeric($v));
        if ($esNumero && strlen(preg_replace('/\D/', '', explode('.', (string)$v)[0])) <= 15) {
            $estilo = $tipo !== 'precio' && !isset($formato['formato']) ? 0 : ((float)$v == floor((float)$v) ? self::E_MILES : self::E_MILES_DECIMAL);
            if (isset($formato['decimales'])) $estilo = [self::E_MILES, self::E_DECIMALES, self::E_MILES_DECIMAL, self::E_DECIMALES + 1, self::E_DECIMALES + 2][$formato['decimales']];
            return ['<v>' . (is_string($v) ? trim($v) : json_encode($v)) . '</v>', " s=\"$estilo\"", strlen((string)$v) + 3];
        }
        return self::texto($v);
    }

    private static function fecha($v) {
        if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})(?:[ T](\d{2}):(\d{2})(?::(\d{2})(?:\.\d+)?)?(Z|[+-]\d{2}(?::?\d{2})?)?)?$/', $v, $p)
            || !checkdate((int)$p[2], (int)$p[3], (int)$p[1])) {
            return null;
        }
        if (!empty($p[7])) { // con zona horaria: se pasa a la hora local, como en la pantalla
            $local = (new DateTimeImmutable($v))->setTimezone(new DateTimeZone(self::ZONA));
            $p = array_merge([''], explode(' ', $local->format('Y m d H i s')));
        }
        $dias = gmmktime((int)($p[4] ?? 0), (int)($p[5] ?? 0), (int)($p[6] ?? 0), (int)$p[2], (int)$p[3], (int)$p[1]) / 86400 + 25569;
        if ($dias < 61) return null; // Excel no representa bien las fechas anteriores a marzo de 1900
        $conHora = isset($p[4]) && $p[4] !== '';
        return ['<v>' . json_encode(round($dias, 8)) . '</v>', ' s="' . ($conHora ? self::E_FECHA_HORA : self::E_FECHA) . '"', $conHora ? 17 : 12];
    }

    public static function texto($v, $estilo = 0) {
        // Como texto y no como fórmula: un valor que empieza con "=" no se ejecuta
        $v = mb_substr(mb_scrub((string)$v, 'UTF-8'), 0, 32767, 'UTF-8');
        return ['<is><t xml:space="preserve">' . self::xml($v) . '</t></is>', " t=\"inlineStr\" s=\"$estilo\"", mb_strlen($v, 'UTF-8') + 2];
    }

    public static function xml($v) {
        return htmlspecialchars(preg_replace('/[^\x{9}\x{A}\x{D}\x{20}-\x{D7FF}\x{E000}-\x{FFFD}\x{10000}-\x{10FFFF}]/u', '', $v), ENT_QUOTES | ENT_XML1, 'UTF-8');
    }

    public static function letra($i) {
        for ($s = '', $i++; $i > 0; $i = intdiv($i - 1, 26)) $s = chr(65 + ($i - 1) % 26) . $s;
        return $s;
    }

    private static function archivo($nombre, array $columnas, callable $filas) {
        $anchos = array_fill(0, count($columnas), 8);
        $cuerpo = tmpfile(); // un listado largo no cabe en la memoria
        $agregar = function ($n, array $celdas) use ($cuerpo, &$anchos) {
            $xml = "<row r=\"$n\">";
            foreach ($celdas as $i => $c) {
                if ($c === null) continue;
                $anchos[$i] = max($anchos[$i], min($c[2], 60));
                $xml .= '<c r="' . self::letra($i) . $n . '"' . $c[1] . '>' . $c[0] . '</c>';
            }
            fwrite($cuerpo, $xml . '</row>');
        };
        $agregar(1, array_map(function ($c) { return self::texto($c['titulo'], self::E_TITULO); }, $columnas));
        $n = 1;
        foreach ($filas() as $fila) {
            $agregar(++$n, array_map(function ($c) use ($fila) { return self::celda($fila[$c['campo']] ?? null, $c['tipo'], $c['formato']); }, $columnas));
        }

        $cols = '';
        foreach ($anchos as $i => $ancho) {
            $cols .= '<col min="' . ($i + 1) . '" max="' . ($i + 1) . "\" width=\"$ancho\" customWidth=\"1\"/>";
        }
        $rango = 'A1:' . self::letra(count($columnas) - 1) . $n;
        return self::libro([$nombre => ["<sheetViews><sheetView workbookViewId=\"0\"><pane ySplit=\"1\" topLeftCell=\"A2\" activePane=\"bottomLeft\" state=\"frozen\"/></sheetView></sheetViews>"
            . "<cols>$cols</cols><sheetData>", $cuerpo, "</sheetData><autoFilter ref=\"$rango\"/>"]]);
    }

    /** Arma el .xlsx. $hojas: [nombre => contenido de worksheet, un texto o sus partes: textos y archivos abiertos]; solo la primera queda a la vista. */
    public static function libro(array $hojas) {
        $xml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n";
        $main = 'xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"';
        $rel = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships';
        $paquete = 'http://schemas.openxmlformats.org/package/2006';
        $hoja = 'application/vnd.openxmlformats-officedocument.spreadsheetml';
        $tipos = $enLibro = $relaciones = '';
        $archivos = [];
        $n = 0;
        foreach ($hojas as $nombre => $contenido) {
            $n++;
            $nombre = trim(mb_substr(preg_replace('~[\[\]:*?/\\\\]~u', ' ', $nombre), 0, 31, 'UTF-8'), " '") ?: 'Listado';
            $tipos .= "<Override PartName=\"/xl/worksheets/sheet$n.xml\" ContentType=\"$hoja.worksheet+xml\"/>";
            $enLibro .= '<sheet name="' . self::xml($nombre) . "\" sheetId=\"$n\"" . ($n > 1 ? ' state="hidden"' : '') . " r:id=\"rId$n\"/>";
            $relaciones .= "<Relationship Id=\"rId$n\" Type=\"$rel/worksheet\" Target=\"worksheets/sheet$n.xml\"/>";
            $archivos["xl/worksheets/sheet$n.xml"] = array_merge(["$xml<worksheet $main>"], (array)$contenido, ['</worksheet>']);
        }
        $n++;

        return self::zip([
            '[Content_Types].xml' => "$xml<Types xmlns=\"$paquete/content-types\">"
                . '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/>'
                . "<Override PartName=\"/xl/workbook.xml\" ContentType=\"$hoja.sheet.main+xml\"/>$tipos"
                . "<Override PartName=\"/xl/styles.xml\" ContentType=\"$hoja.styles+xml\"/></Types>",
            '_rels/.rels' => "$xml<Relationships xmlns=\"$paquete/relationships\"><Relationship Id=\"rId1\" Type=\"$rel/officeDocument\" Target=\"xl/workbook.xml\"/></Relationships>",
            'xl/workbook.xml' => "$xml<workbook $main xmlns:r=\"$rel\"><sheets>$enLibro</sheets></workbook>",
            'xl/_rels/workbook.xml.rels' => "$xml<Relationships xmlns=\"$paquete/relationships\">$relaciones"
                . "<Relationship Id=\"rId$n\" Type=\"$rel/styles\" Target=\"styles.xml\"/></Relationships>",
            'xl/styles.xml' => "$xml<styleSheet $main><numFmts count=\"5\"><numFmt numFmtId=\"164\" formatCode=\"dd\\-mm\\-yyyy\"/><numFmt numFmtId=\"165\" formatCode=\"dd\\-mm\\-yyyy\\ hh:mm\"/><numFmt numFmtId=\"166\" formatCode=\"#,##0.0\"/><numFmt numFmtId=\"167\" formatCode=\"#,##0.000\"/><numFmt numFmtId=\"168\" formatCode=\"#,##0.0000\"/></numFmts>"
                . '<fonts count="2"><font><sz val="11"/><name val="Calibri"/></font><font><b/><sz val="11"/><name val="Calibri"/></font></fonts>'
                . '<fills count="2"><fill><patternFill patternType="none"/></fill><fill><patternFill patternType="gray125"/></fill></fills>'
                . '<borders count="1"><border><left/><right/><top/><bottom/><diagonal/></border></borders>'
                . '<cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs><cellXfs count="11">'
                . '<xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/><xf numFmtId="0" fontId="1" fillId="0" borderId="0" xfId="0" applyFont="1"/>'
                . implode('', array_map(function ($f) { return "<xf numFmtId=\"$f\" fontId=\"0\" fillId=\"0\" borderId=\"0\" xfId=\"0\" applyNumberFormat=\"1\"/>"; }, [164, 165, 3, 4, 49, 20, 166, 167, 168]))
                . '</cellXfs><cellStyles count="1"><cellStyle name="Normal" xfId="0" builtinId="0"/></cellStyles></styleSheet>',
        ] + $archivos);
    }

    /** No necesita la extensión zip de PHP: el formato se arma aquí con zlib. */
    private static function zip(array $archivos) {
        $datos = '';
        $indice = '';
        $fecha = ((int)date('Y') - 1980) << 25 | (int)date('n') << 21 | (int)date('j') << 16 | (int)date('G') << 11 | (int)date('i') << 5;
        foreach ($archivos as $nombre => $contenido) {
            $zlib = deflate_init(ZLIB_ENCODING_RAW, ['level' => 6]);
            $crc = hash_init('crc32b');
            $comprimido = '';
            $largo = 0;
            $agregar = function ($texto) use ($zlib, $crc, &$comprimido, &$largo) {
                hash_update($crc, $texto);
                $largo += strlen($texto);
                $comprimido .= deflate_add($zlib, $texto, ZLIB_NO_FLUSH);
            };
            foreach ((array)$contenido as $parte) {
                if (is_string($parte)) $agregar($parte);
                else for (rewind($parte); !feof($parte);) $agregar((string)fread($parte, 1 << 18));
            }
            $comprimido .= deflate_add($zlib, '', ZLIB_FINISH);
            $comun = pack('vvvVVVVvv', 20, 0x0800, 8, $fecha, hexdec(hash_final($crc)), strlen($comprimido), $largo, strlen($nombre), 0);
            $indice .= pack('Vv', 0x02014b50, 20) . $comun . pack('vvvVV', 0, 0, 0, 0, strlen($datos)) . $nombre;
            $datos .= pack('V', 0x04034b50) . $comun . $nombre . $comprimido;
        }
        $n = count($archivos);
        return $datos . $indice . pack('VvvvvVVv', 0x06054b50, 0, 0, $n, $n, strlen($indice), strlen($datos), 0);
    }
}
