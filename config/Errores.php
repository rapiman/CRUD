<?php
/** Mensajes de error para el navegador: los de la base no salen tal cual, porque muestran tablas, consultas y servidores. */
class Errores {
    const CONOCIDOS = [
        '23505' => 'Ya existe un registro con esos datos',
        '23503' => 'El registro está relacionado con otros datos',
        '23502' => 'Falta un dato obligatorio',
        '23514' => 'Un dato no está permitido',
        '22001' => 'Un dato supera el largo permitido',
        '55P03' => 'Otra persona está guardando esos datos en este momento. No se guardó nada; probar de nuevo en unos segundos',
        '57014' => 'Tardó demasiado y se detuvo. Probar de nuevo',
        '40P01' => 'Otra persona guardó al mismo tiempo. No se guardó nada; probar de nuevo',
    ];

    public static function mensaje(Throwable $e) {
        if ($e instanceof Exception && !$e instanceof PDOException) return $e->getMessage(); // lo escribió la aplicación
        // RAISE EXCEPTION de un SP: es un mensaje para el usuario
        if ($e->getCode() === 'P0001' && preg_match('/ERROR:\s+(.+?)(?:\n|$)/', $e->getMessage(), $m)) return $m[1];
        error_log('Error interno: ' . $e->getMessage() . ' en ' . $e->getFile() . ':' . $e->getLine());
        if ($e->getCode() === '23502' && preg_match('/column "(\w+)"/', $e->getMessage(), $m)) return self::CONOCIDOS['23502'] . ': ' . str_replace('_', ' ', $m[1]);
        if ($e instanceof PDOException && ($e->getCode() === 7 || strpos((string)$e->getCode(), '08') === 0)) return 'La base de datos no responde. Probar de nuevo en unos minutos';
        return self::CONOCIDOS[$e->getCode()] ?? 'Error interno. El detalle quedó en el registro del servidor';
    }

    /** Un error que PHP no deja capturar, como quedarse sin memoria, también responde algo que la pantalla pueda mostrar. */
    public static function alDetenerse() {
        register_shutdown_function(function () {
            $error = error_get_last();
            if (!$error || !in_array($error['type'], [E_ERROR, E_CORE_ERROR, E_COMPILE_ERROR], true)) return;
            ini_set('memory_limit', '-1'); // si se acabó la memoria, tampoco queda para responder
            while (ob_get_level()) ob_end_clean();
            if (!headers_sent()) {
                http_response_code(500);
                header('Content-Type: application/json; charset=utf-8');
            }
            echo json_encode(['success' => false, 'message' => strpos($error['message'], 'memory size') !== false
                ? 'Son demasiados datos para una sola consulta. Con un filtro se pide solo una parte' : 'Error interno. El detalle quedó en el registro del servidor'], JSON_UNESCAPED_UNICODE);
        });
    }
}
