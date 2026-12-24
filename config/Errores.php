<?php
/** Mensajes de error para el navegador: los de la base no salen tal cual, porque muestran tablas, consultas y servidores. */
class Errores {
    const CONOCIDOS = [
        '23505' => 'Ya existe un registro con esos datos',
        '23503' => 'El registro está relacionado con otros datos',
        '23502' => 'Falta un dato obligatorio',
        '23514' => 'Un dato no está permitido',
        '22001' => 'Un dato supera el largo permitido',
    ];

    public static function mensaje(Throwable $e) {
        if ($e instanceof Exception && !$e instanceof PDOException) return $e->getMessage(); // lo escribió la aplicación
        // RAISE EXCEPTION de un SP: es un mensaje para el usuario
        if ($e->getCode() === 'P0001' && preg_match('/ERROR:\s+(.+?)(?:\n|$)/', $e->getMessage(), $m)) return $m[1];
        error_log('Error interno: ' . $e->getMessage());
        if ($e->getCode() === '23502' && preg_match('/column "(\w+)"/', $e->getMessage(), $m)) return self::CONOCIDOS['23502'] . ': ' . str_replace('_', ' ', $m[1]);
        return self::CONOCIDOS[$e->getCode()] ?? 'Error interno. El detalle quedó en el registro del servidor';
    }
}
