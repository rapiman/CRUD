<?php
/**
 * Fórmula de un campo calculado: números, + - * / y paréntesis, con otros campos entre corchetes, como "[precio] * [cantidad] * 1,19".
 * La base calcula y guarda el resultado en una columna GENERATED, así vale para cualquier vía por la que cambie el registro.
 * js/generador-html.js (calcularFormula) la calcula igual mientras se escribe: lo vacío cuenta como 0, y sin ningún dato, o al dividir por 0, queda vacío.
 */
class Formula {
    const DECIMALES = 6;

    private $piezas;
    private $campos;
    private $usados = [];

    /** $campos: [nombre => etiqueta] de los que se pueden usar. En la fórmula se escriben con cualquiera de los dos. Lanza InvalidArgumentException. */
    public function __construct($texto, array $campos) {
        $texto = is_string($texto) ? trim($texto) : '';
        if ($texto === '') throw new InvalidArgumentException('Falta la fórmula');
        if (mb_strlen($texto) > 500) throw new InvalidArgumentException('La fórmula admite hasta 500 caracteres');
        $this->campos = $campos;
        for ($i = 0, $this->piezas = []; $i < strlen($texto); $i += strlen($m[0])) {
            if (!preg_match('/\G(?:\s+|\[[^\[\]]*\]|\d+(?:[.,]\d+)?|[-+*\/()])/u', $texto, $m, 0, $i)) {
                throw new InvalidArgumentException('La fórmula no se entiende desde "' . mb_substr(substr($texto, $i), 0, 20) . '". Lleva números, + - * / y paréntesis, y los campos entre corchetes');
            }
            if (trim($m[0]) !== '') $this->piezas[] = $m[0][0] === '[' ? '[' . $this->campo(trim(substr($m[0], 1, -1))) . ']' : str_replace(',', '.', $m[0]);
        }
    }

    private function campo($nombre) {
        if (!isset($this->campos[$nombre])) {
            $iguales = array_keys(array_map('mb_strtolower', $this->campos), mb_strtolower($nombre), true);
            if (!$iguales) throw new InvalidArgumentException("La fórmula usa \"$nombre\", que no es un campo de número de aquí");
            if (count($iguales) > 1) throw new InvalidArgumentException("Hay más de un campo que se llama \"$nombre\"");
            $nombre = (string)$iguales[0];
        }
        if (!in_array($nombre, $this->usados, true)) $this->usados[] = $nombre;
        return $nombre;
    }

    /** Como se guarda, con el nombre de cada campo en la base. */
    public function texto() { return implode(' ', $this->piezas); }

    /** Expresión para la columna. Solo lleva nombres de $campos y números ya revisados. */
    public function sql() {
        if (!$this->usados) throw new InvalidArgumentException('La fórmula debe usar al menos un campo');
        $i = 0;
        $sql = $this->suma($i);
        if (isset($this->piezas[$i])) throw new InvalidArgumentException('La fórmula no se entiende desde "' . $this->legible($this->piezas[$i]) . '"');
        $todos = implode(', ', array_map(function ($c) { return "\"$c\"::numeric"; }, $this->usados));
        return "CASE WHEN COALESCE($todos) IS NULL THEN NULL ELSE round($sql, " . self::DECIMALES . ') END';
    }

    private function legible($pieza) { return $pieza[0] === '[' ? $this->campos[substr($pieza, 1, -1)] : $pieza; }

    private function suma(&$i) {
        $sql = $this->producto($i);
        while (in_array($this->piezas[$i] ?? null, ['+', '-'], true)) $sql = "($sql " . $this->piezas[$i++] . ' ' . $this->producto($i) . ')';
        return $sql;
    }

    private function producto(&$i) {
        $sql = $this->factor($i);
        while (in_array($this->piezas[$i] ?? null, ['*', '/'], true)) {
            $por = $this->piezas[$i++] === '*';
            $otro = $this->factor($i);
            $sql = $por ? "($sql * $otro)" : "($sql / NULLIF($otro, 0))";
        }
        return $sql;
    }

    private function factor(&$i) {
        $p = $this->piezas[$i++] ?? null;
        if ($p === null) throw new InvalidArgumentException('La fórmula está incompleta');
        if ($p === '-') return '(- ' . $this->factor($i) . ')';
        if ($p === '(') {
            $sql = $this->suma($i);
            if (($this->piezas[$i++] ?? null) !== ')') throw new InvalidArgumentException('Falta cerrar un paréntesis en la fórmula');
            return $sql;
        }
        if ($p[0] === '[') return 'COALESCE("' . substr($p, 1, -1) . '"::numeric, 0)';
        if (!is_numeric($p)) throw new InvalidArgumentException("La fórmula no se entiende en \"$p\"");
        return "$p::numeric";
    }
}
