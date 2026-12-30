<?php
/**
 * Condición avanzada de un filtro, con la forma de un WHERE:  stock <= 5 AND (precio > 10000 OR nombre LIKE '%perro%')
 * El texto nunca llega a la base de datos: se interpreta aquí, con esta gramática, y se arma otra condición con las columnas del listado y los valores como parámetros.
 *
 *   expresion  = conjuncion { OR conjuncion }          conjuncion = negacion { AND negacion }
 *   negacion   = NOT negacion | "(" expresion ")" | comparacion
 *   comparacion = campo_si_no
 *              | campo ( = | <> | != | < | <= | > | >= ) ( valor | campo del mismo tipo )
 *              | campo [NOT] IN ( valor, ... ) | campo [NOT] BETWEEN valor AND valor
 *              | campo [NOT] LIKE 'texto' | campo IS [NOT] NULL
 *   valor      = número | 'texto' | 'AAAA-MM-DD' | 'AAAA-MM-DD HH:MM' | TRUE | FALSE | HOY [ + | - días ]
 *
 * Como en SQL, comparar con un dato vacío no es ni verdadero ni falso (null). Los textos no distinguen mayúsculas ni tildes.
 */
class ExpresionFiltro {
    const LARGO = 1000;
    const PROFUNDIDAD = 20;
    const PALABRAS = ['AND', 'OR', 'NOT', 'IN', 'LIKE', 'ILIKE', 'BETWEEN', 'IS', 'NULL', 'TRUE', 'FALSE', 'HOY', 'CURRENT_DATE'];

    private $campos;
    private $partes = [];
    private $i = 0;
    private $nivel = 0;
    private $arbol;

    /** Lanza InvalidArgumentException, con un mensaje para mostrar, si el texto no cumple la gramática. */
    public function __construct($texto, array $campos) {
        $this->campos = $campos;
        if (!is_string($texto) || trim($texto) === '') $this->fallar('Falta escribir la condición');
        if (!mb_check_encoding($texto, 'UTF-8') || mb_strlen($texto) > self::LARGO) $this->fallar('La condición admite hasta ' . self::LARGO . ' caracteres');
        $this->separar($texto);
        $this->arbol = $this->expresion();
        if ($this->ver()) $this->inesperado();
    }

    /** La condición para la consulta del listado. */
    public function sql(Listado $listado) {
        return ($this->arbol)($listado);
    }

    private function fallar($mensaje) {
        throw new InvalidArgumentException($mensaje);
    }

    // ----- Lectura -----

    private function separar($texto) {
        $patron = "/\G(?:\s+|(?<numero>-?\d{1,15}(?:\.\d{1,10})?(?![\w.]))|'(?<texto>(?:[^']|'')*+)'|(?<palabra>[A-Za-z_]\w{0,99})|(?<signo><=|>=|<>|!=|[=<>(),+-]))/u";
        for ($p = 0; $p < strlen($texto); $p += strlen($m[0])) {
            if (!preg_match($patron, $texto, $m, PREG_UNMATCHED_AS_NULL, $p)) {
                $c = mb_substr(substr($texto, $p), 0, 1);
                $this->fallar($c === "'" ? 'Falta cerrar una comilla simple'
                    : ($c === '"' ? "Los textos van entre comillas simples: 'texto'" : "No se admite «{$c}» en la condición"));
            }
            foreach (['numero', 'texto', 'palabra', 'signo'] as $tipo) {
                if ($m[$tipo] === null) continue;
                $v = $m[$tipo];
                if ($tipo === 'texto') $v = str_replace("''", "'", $v);
                if ($tipo === 'palabra' && in_array(strtoupper($v), self::PALABRAS, true)) list($tipo, $v) = ['clave', strtoupper($v)];
                $this->partes[] = [$tipo, $v];
            }
        }
    }

    private function ver($tipo = null, $valor = null) {
        $p = $this->partes[$this->i] ?? null;
        return $p && ($tipo === null || $p[0] === $tipo) && ($valor === null || $p[1] === $valor) ? $p : null;
    }

    private function tomar($tipo, $valor = null) {
        $p = $this->ver($tipo, $valor);
        if ($p) $this->i++;
        return $p;
    }

    private function exigir($tipo, $valor) {
        if (!$this->tomar($tipo, $valor)) $this->inesperado("Se esperaba «{$valor}»");
    }

    private function inesperado($mensaje = null) {
        $p = $this->ver();
        $this->fallar(($mensaje ?? 'La condición no se entiende') . ($p ? " en «{$p[1]}»" : ' al final'));
    }

    // ----- Gramática: cada parte devuelve una función que recibe el listado y entrega su SQL -----

    private function expresion() {
        if (++$this->nivel > self::PROFUNDIDAD) $this->fallar('La condición tiene demasiados paréntesis');
        $lados = [$this->conjuncion()];
        while ($this->tomar('clave', 'OR')) $lados[] = $this->conjuncion();
        $this->nivel--;
        return $this->unir($lados, true);
    }

    private function conjuncion() {
        $lados = [$this->negacion()];
        while ($this->tomar('clave', 'AND')) $lados[] = $this->negacion();
        return $this->unir($lados, false);
    }

    private function unir(array $lados, $o) {
        if (count($lados) === 1) return $lados[0];
        return function ($l) use ($lados, $o) {
            return '(' . implode($o ? ' OR ' : ' AND ', array_map(function ($lado) use ($l) { return $lado($l); }, $lados)) . ')';
        };
    }

    private function negacion() {
        $veces = 0;
        while ($this->tomar('clave', 'NOT')) $veces++;
        if ($this->tomar('signo', '(')) {
            $f = $this->expresion();
            $this->exigir('signo', ')');
        } else {
            $f = $this->comparacion();
        }
        return $veces % 2 ? $this->negar($f) : $f;
    }

    private function negar($f) {
        return function ($l) use ($f) { return "(NOT {$f($l)})"; };
    }

    private function campo() {
        $p = $this->ver('palabra');
        if (!$p) $this->inesperado('Se esperaba un campo');
        $def = $this->campos[strtolower($p[1])] ?? null;
        if (!$def) $this->fallar("«{$p[1]}» no es un campo de este listado");
        $this->i++;
        return $def;
    }

    private function comparacion() {
        $def = $this->campo();
        $dato = $this->dato($def);
        if ($this->tomar('clave', 'IS')) {
            $no = (bool)$this->tomar('clave', 'NOT');
            $this->exigir('clave', 'NULL');
            return function ($l) use ($dato, $no) { return "({$dato($l)} IS " . ($no ? 'NOT ' : '') . 'NULL)'; };
        }
        $signo = $this->ver('signo');
        if ($signo && in_array($signo[1], ['=', '<>', '!=', '<', '<=', '>', '>='], true)) {
            $this->i++;
            if ($def['tipo'] === 'si_no' && !in_array($signo[1], ['=', '<>', '!='], true)) $this->fallar("«{$def['campo']}» es sí o no: se compara con = TRUE o = FALSE");
            return $this->comparar($def, $dato, $signo[1], $this->operando($def));
        }
        $no = (bool)$this->tomar('clave', 'NOT');
        if ($def['tipo'] !== 'si_no' && $this->tomar('clave', 'IN')) {
            $this->exigir('signo', '(');
            $iguales = [];
            do $iguales[] = $this->comparar($def, $dato, '=', $this->valor($def)); while ($this->tomar('signo', ','));
            $this->exigir('signo', ')');
            $f = $this->unir($iguales, true);
        } elseif ($def['tipo'] !== 'si_no' && $this->tomar('clave', 'BETWEEN')) {
            $desde = $this->valor($def);
            $this->exigir('clave', 'AND');
            $f = $this->unir([$this->comparar($def, $dato, '>=', $desde), $this->comparar($def, $dato, '<=', $this->valor($def))], false);
        } elseif ($this->tomar('clave', 'LIKE') || $this->tomar('clave', 'ILIKE')) {
            if (!in_array($def['tipo'], ['texto', 'lista'], true)) $this->fallar("LIKE sirve para textos y «{$def['campo']}» no lo es");
            $p = $this->tomar('texto') ?? $this->inesperado('Se esperaba un texto entre comillas simples');
            $patron = Filtros::plano($p[1]);
            $f = function ($l) use ($dato, $patron) { return "({$dato($l)} LIKE {$l->valor($patron)} ESCAPE '')"; };
        } elseif (!$no && $def['tipo'] === 'si_no') {
            return $dato;
        } else {
            $this->inesperado("Falta la comparación de «{$def['campo']}»");
        }
        return $no ? $this->negar($f) : $f;
    }

    /** Lo que va a la derecha de la comparación: un valor u otro campo del mismo tipo. */
    private function operando(array $def) {
        if (!$this->ver('palabra')) return $this->valor($def);
        $otro = $this->campo();
        $texto = ['texto', 'lista'];
        if ($otro['tipo'] !== $def['tipo'] && !(in_array($otro['tipo'], $texto, true) && in_array($def['tipo'], $texto, true))) {
            $this->fallar("«{$def['campo']}» y «{$otro['campo']}» no se pueden comparar entre sí");
        }
        return $this->dato($otro);
    }

    private function valor(array $def) {
        $v = null;
        switch ($def['tipo']) {
            case 'numero':
                if ($p = $this->tomar('numero')) $v = (float)$p[1];
                $ayuda = 'un número';
                break;
            case 'si_no':
                if ($p = $this->tomar('clave', 'TRUE') ?? $this->tomar('clave', 'FALSE')) $v = $p[1] === 'TRUE';
                $ayuda = 'TRUE o FALSE';
                break;
            case 'fecha':
                $ayuda = "una fecha, como '2026-12-31' o HOY";
                if ($this->tomar('clave', 'HOY') || $this->tomar('clave', 'CURRENT_DATE')) {
                    $v = (new DateTimeImmutable('today', new DateTimeZone('America/Santiago')))->modify($this->dias() . ' days')->format('Y-m-d');
                } elseif (($p = $this->ver('texto')) && preg_match('/^(\d{4})-(\d{2})-(\d{2})(?:[ T]([01]\d|2[0-3]):[0-5]\d)?$/D', $p[1], $m) && checkdate((int)$m[2], (int)$m[3], (int)$m[1])) {
                    $this->i++;
                    $v = str_replace('T', ' ', $p[1]);
                }
                break;
            default:
                if ($p = $this->tomar('texto')) $v = Filtros::plano($p[1]);
                $ayuda = 'un texto entre comillas simples';
        }
        if ($v === null) $this->inesperado("«{$def['campo']}» se compara con {$ayuda}; revisar");
        return function ($l) use ($v) { return is_bool($v) ? ($v ? 'TRUE' : 'FALSE') : $l->valor((string)$v, is_float($v) ? 'numeric' : 'text'); };
    }

    /** Lo que sigue a HOY: "+ 7", "- 7", o "-7", que se lee como un número. */
    private function dias() {
        if (($p = $this->ver('numero')) && $p[1][0] === '-') {
            $signo = '';
        } elseif ($p = $this->tomar('signo', '+') ?? $this->tomar('signo', '-')) {
            $signo = $p[1];
        } else {
            return '+0';
        }
        $n = $this->tomar('numero');
        if (!$n || !preg_match('/^-?\d{1,5}$/D', $n[1]) || ($signo !== '' && $n[1][0] === '-')) $this->inesperado('Después de HOY va una cantidad de días');
        return $signo . $n[1];
    }

    // ----- SQL -----

    /** El dato de la columna, o NULL si está vacío. */
    private function dato(array $def) {
        return function ($l) use ($def) {
            $campo = $def['campo'];
            if (!$l->tiene($campo)) return 'NULL';
            if ($def['tipo'] === 'si_no') return $l->siNo($campo);
            $valor = $def['tipo'] === 'numero' ? $l->numero($campo) : ($def['tipo'] === 'fecha' ? "replace(left({$l->texto($campo)}, 16), 'T', ' ')" : Listado::plano($l->texto($campo)));
            return "(CASE WHEN NOT ({$l->vacio($campo)}) THEN $valor END)";
        };
    }

    private function comparar(array $def, $a, $signo, $b) {
        return function ($l) use ($def, $a, $signo, $b) {
            list($x, $y) = [$a($l), $b($l)];
            if ($def['tipo'] === 'fecha') { // una fecha sin hora vale por el día completo
                $largo = "LEAST(length($x), length($y))";
                list($x, $y) = ["left($x, $largo)", "left($y, $largo)"];
            }
            if ($signo === '!=') $signo = '<>';
            return in_array($def['tipo'], ['numero', 'si_no'], true) ? "($x $signo $y)" : "($x COLLATE \"C\" $signo $y)";
        };
    }
}
