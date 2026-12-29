<?php
/**
 * Revisa lo que se va a guardar según el tipo y las reglas de cada campo (validations: min, max, minLength, maxLength, pattern).
 * Lo usa config/CrudGenerico.php, así vale para el formulario, el calendario, la importación y cualquier otra vía.
 * Un registro que ya tenía un dato malo se puede seguir editando: solo se revisa lo que cambia.
 */
class Validar {
    const CORREO = '/^[^\s@]+@[^\s@]+\.[^\s@]+$/';
    const UBICACION = '/^(-?\d{1,2}(?:\.\d+)?),\s*(-?\d{1,3}(?:\.\d+)?)$/';

    /** Formatos que ofrece el diseñador (js/disenador.js tiene los mismos). Se escriben para que valgan igual aquí y en el atributo pattern del navegador. */
    const FORMATOS = ['^[0-9]+$' => 'solo números', '^[A-Za-zÁÉÍÓÚÜÑáéíóúüñ ]+$' => 'solo letras', '^[A-Za-z0-9]+$' => 'solo letras sin tilde y números, sin espacios'];

    /** $campos: columnasFormulario. Devuelve [nombre => mensaje] de los que no sirven. Lo vacío no se revisa aquí. */
    public static function errores(array $campos, array $datos) {
        $errores = [];
        foreach ($campos as $c) {
            $v = $datos[$c['name']] ?? null;
            if ($v === null || $v === '' || is_array($v) || in_array($c['type'], ['checkbox', 'solo_lectura', 'password'], true)) continue;
            if ($e = self::campo($c, is_bool($v) ? ($v ? 'true' : 'false') : trim((string)$v))) $errores[$c['name']] = "{$c['label']}: $e";
        }
        return $errores;
    }

    private static function campo(array $c, $v) {
        $corto = '"' . (mb_strlen($v) > 60 ? mb_substr($v, 0, 60) . '...' : $v) . '"';
        switch ($c['type']) {
            case 'number':
                if (!preg_match('/^-?(\d+(\.\d*)?|\.\d+)([eE][-+]?\d{1,2})?$/', $v)) return "$corto no es un número";
                return self::rango($v, $c['validations'] ?? []) ?? self::decimales($v, $c['validations'] ?? []);
            case 'file': // lo que entrega api/upload.php
                return preg_match('~^(https?://|uploads/)[^\s"\'<>\\\\]+$~', $v) && strpos($v, '..') === false ? null : 'la imagen no es válida';
            case 'email':
                if (!preg_match(self::CORREO, $v)) return "$corto no es un correo válido";
                break;
            case 'date':
            case 'datetime':
                if (!preg_match('/^(\d{4})-(\d\d)-(\d\d)(?:[T ](\d\d):(\d\d)(?::(\d\d)(?:\.\d+)?)?)?$/', $v, $p) || !checkdate((int)$p[2], (int)$p[3], (int)$p[1])
                    || ($p[4] ?? 0) > 23 || ($p[5] ?? 0) > 59 || ($p[6] ?? 0) > 59) return "$corto no es una fecha válida";
                return null;
            case 'time':
                return preg_match('/^([01]?\d|2[0-3]):[0-5]\d(:[0-5]\d(\.\d+)?)?$/', $v) ? null : "$corto no es una hora válida";
            case 'ubicacion':
                return preg_match(self::UBICACION, $v, $m) && abs((float)$m[1]) <= 90 && abs((float)$m[2]) <= 180 ? null : "$corto debe ser latitud y longitud, por ejemplo -33.4489,-70.6693";
            case 'select':
                if (isset($c['options']['modulo'])) return ctype_digit($v) || !empty($c['options']['llave']) ? null : "$corto no es una opción de la lista";
                foreach ($c['options'] ?? [] as $o) if ((string)$o['value'] === $v && empty($o['inactiva'])) return null;
                return "$corto no está entre las opciones";
        }
        return self::texto($v, $c['validations'] ?? []);
    }

    /** Límites de un número, o null si cumple. */
    public static function rango($v, array $reglas) {
        if (isset($reglas['min']) && (float)$v < (float)$reglas['min']) return "$v es menor que {$reglas['min']}";
        if (isset($reglas['max']) && (float)$v > (float)$reglas['max']) return "$v es mayor que {$reglas['max']}";
        return null;
    }

    /** Más decimales de los que lleva el campo, o null si cumple. */
    public static function decimales($v, array $reglas) {
        if (!isset($reglas['decimales']) || abs(round((float)$v, $reglas['decimales']) - (float)$v) <= abs((float)$v) * 1e-14) return null;
        return $reglas['decimales'] ? "admite hasta {$reglas['decimales']} " . ($reglas['decimales'] === 1 ? 'decimal' : 'decimales') : 'no lleva decimales';
    }

    /** Largo y formato de un texto, o null si cumple. */
    public static function texto($v, array $reglas) {
        $largo = mb_strlen($v, 'UTF-8');
        if (isset($reglas['minLength']) && $largo < $reglas['minLength']) return "debe tener al menos {$reglas['minLength']} caracteres";
        if (isset($reglas['maxLength']) && $largo > $reglas['maxLength']) return "no puede pasar de {$reglas['maxLength']} caracteres";
        if (isset($reglas['pattern']) && !preg_match('~' . str_replace('~', '\~', $reglas['pattern']) . '~u', $v)) return "\"$v\" " . (isset(self::FORMATOS[$reglas['pattern']]) ? 'debe tener ' . self::FORMATOS[$reglas['pattern']] : 'no tiene el formato esperado');
        return null;
    }

    /** Si dos valores son el mismo dato, aunque uno venga del formulario y otro de la base. */
    public static function igual($a, $b) {
        $canon = function ($v) {
            if (is_bool($v)) return $v ? 'true' : 'false';
            $v = trim((string)$v);
            if (is_numeric($v)) return (string)(float)$v;
            return preg_match('/^(\d{4}-\d\d-\d\d)[T ](\d\d:\d\d)/', $v, $m) ? "$m[1] $m[2]" : $v;
        };
        return $canon($a) === $canon($b);
    }
}
