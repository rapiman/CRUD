<?php
/**
 * Condición avanzada de un filtro, con la forma de un WHERE:  stock <= 5 AND (precio > 10000 OR nombre LIKE '%perro%')
 * El texto nunca llega a la base de datos: se interpreta aquí, con esta gramática, y se evalúa sobre las filas ya listadas.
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

    /** true solo si la fila cumple; un resultado desconocido por falta de datos no cumple. */
    public function cumple(array $fila) {
        return ($this->arbol)($fila) === true;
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

    // ----- Gramática: cada parte devuelve una función que recibe la fila y responde true, false o null -----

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

    /** OR termina en el primer true y AND en el primer false; si no lo hay y alguno es null, el resultado es null. */
    private function unir(array $lados, $corta) {
        if (count($lados) === 1) return $lados[0];
        return function ($fila) use ($lados, $corta) {
            $resultado = !$corta;
            foreach ($lados as $lado) {
                $r = $lado($fila);
                if ($r === $corta) return $corta;
                if ($r === null) $resultado = null;
            }
            return $resultado;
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
        return function ($fila) use ($f) {
            $r = $f($fila);
            return $r === null ? null : !$r;
        };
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
            return function ($fila) use ($dato, $no) { return ($dato($fila) === null) !== $no; };
        }
        $signo = $this->ver('signo');
        if ($signo && in_array($signo[1], ['=', '<>', '!=', '<', '<=', '>', '>='], true)) {
            $this->i++;
            if ($def['tipo'] === 'si_no' && !in_array($signo[1], ['=', '<>', '!='], true)) $this->fallar("«{$def['campo']}» es sí o no: se compara con = TRUE o = FALSE");
            return $this->comparar($dato, $signo[1], $this->operando($def));
        }
        $no = (bool)$this->tomar('clave', 'NOT');
        if ($def['tipo'] !== 'si_no' && $this->tomar('clave', 'IN')) {
            $this->exigir('signo', '(');
            $iguales = [];
            do $iguales[] = $this->comparar($dato, '=', $this->valor($def)); while ($this->tomar('signo', ','));
            $this->exigir('signo', ')');
            $f = $this->unir($iguales, true);
        } elseif ($def['tipo'] !== 'si_no' && $this->tomar('clave', 'BETWEEN')) {
            $desde = $this->valor($def);
            $this->exigir('clave', 'AND');
            $f = $this->unir([$this->comparar($dato, '>=', $desde), $this->comparar($dato, '<=', $this->valor($def))], false);
        } elseif ($this->tomar('clave', 'LIKE') || $this->tomar('clave', 'ILIKE')) {
            if (!in_array($def['tipo'], ['texto', 'lista'], true)) $this->fallar("LIKE sirve para textos y «{$def['campo']}» no lo es");
            $p = $this->tomar('texto') ?? $this->inesperado('Se esperaba un texto entre comillas simples');
            $patron = mb_str_split(Filtros::plano($p[1]));
            $f = function ($fila) use ($dato, $patron) {
                $v = $dato($fila);
                return $v === null ? null : self::parecido(mb_str_split($v), $patron);
            };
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
        return function () use ($v) { return $v; };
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

    // ----- Evaluación -----

    private function dato(array $def) {
        $campo = $def['campo'];
        $tipo = $def['tipo'];
        return function ($fila) use ($campo, $tipo) {
            $v = $fila[$campo] ?? null;
            if ($v === null || $v === '' || $v === []) return null;
            if ($tipo === 'numero') return (float)$v;
            if ($tipo === 'si_no') return filter_var($v, FILTER_VALIDATE_BOOLEAN) || $v === 't';
            if ($tipo === 'fecha') return str_replace('T', ' ', substr((string)$v, 0, 16));
            return Filtros::plano(is_array($v) ? json_encode($v, JSON_UNESCAPED_UNICODE) : (string)$v);
        };
    }

    private function comparar($a, $signo, $b) {
        return function ($fila) use ($a, $signo, $b) {
            list($x, $y) = [$a($fila), $b($fila)];
            if ($x === null || $y === null) return null;
            if (is_string($x)) {
                // Una fecha sin hora vale por el día completo
                if (preg_match('/^\d{4}-\d{2}-\d{2}( |$)/', $x) && preg_match('/^\d{4}-\d{2}-\d{2}( \d{2}:\d{2})?$/D', $y)) {
                    $largo = min(strlen($x), strlen($y));
                    list($x, $y) = [substr($x, 0, $largo), substr($y, 0, $largo)];
                }
                $c = strcmp($x, $y);
            } else {
                $c = $x <=> $y;
            }
            switch ($signo) {
                case '=': return $c === 0;
                case '<': return $c < 0;
                case '<=': return $c <= 0;
                case '>': return $c > 0;
                case '>=': return $c >= 0;
            }
            return $c !== 0;
        };
    }

    /** LIKE sin expresiones regulares, para que un patrón con muchos % no demore. */
    private static function parecido(array $t, array $p) {
        list($i, $j, $marca, $desde) = [0, 0, -1, 0];
        while ($i < count($t)) {
            if ($j < count($p) && $p[$j] === '%') {
                $marca = $j++;
                $desde = $i;
            } elseif ($j < count($p) && ($p[$j] === '_' || $p[$j] === $t[$i])) {
                $i++;
                $j++;
            } elseif ($marca >= 0) {
                $j = $marca + 1;
                $i = ++$desde;
            } else {
                return false;
            }
        }
        while ($j < count($p) && $p[$j] === '%') $j++;
        return $j === count($p);
    }
}
