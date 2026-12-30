<?php
/**
 * Crea la cuenta de un superadmin o, si ya existe, le cambia la clave, cierra sus sesiones y anula sus tokens de la API. Con ella se ingresa por la pantalla de siempre, en la dirección de cualquier tenant o con el código de la empresa vacío.
 *   php herramientas/superadmin.php nombre
 * La clave se pide por teclado (o en la variable CLAVE_SUPERADMIN). Antes hay que cargar herramientas/sql/superadmin.sql en configuraciones_db.
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
require_once __DIR__ . '/../config/Superadmin.php';

$nombre = $argv[1] ?? '';
if (count($argv) !== 2 || !preg_match(Superadmin::NOMBRE, $nombre)) {
    fwrite(STDERR, "Uso: php superadmin.php nombre   (de 3 a 50 letras, números, puntos o guiones)\n");
    exit(2);
}
$clave = getenv('CLAVE_SUPERADMIN');
if ($clave === false) {
    fwrite(STDERR, 'Clave (no se muestra): ');
    shell_exec('stty -echo 2>/dev/null');
    $clave = rtrim((string)fgets(STDIN), "\r\n");
    shell_exec('stty echo 2>/dev/null');
    fwrite(STDERR, "\n");
}
if ($error = Superadmin::claveNoValida($clave)) {
    fwrite(STDERR, "$error\n");
    exit(1);
}
echo (new Superadmin(ConfigDb::conectar()))->guardarCuenta($nombre, $clave) ? "Cuenta $nombre creada\n" : "Clave de $nombre cambiada\n";
