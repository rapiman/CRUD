<?php
/**
 * Avisa por correo los errores internos del CRUD que quedaron en el registro de Apache desde la revisión anterior, juntos y sin repetir.
 * En el servidor lo ejecuta crud-errores.timer cada hora, como root (herramientas/systemd). Si no hay errores nuevos no envía nada.
 *   php herramientas/errores.php --ver     los muestra, sin enviar ni marcarlos como vistos
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
require_once __DIR__ . '/../config/Correo.php';

$registro = getenv('CRUD_REGISTRO') ?: '/var/log/apache2/error.log';
$marca = getenv('CRUD_MARCA') ?: '/var/lib/crud-errores.json';
$raiz = realpath(__DIR__ . '/..');
$ver = in_array('--ver', $argv, true);

$antes = is_file($marca) ? json_decode(file_get_contents($marca), true) : null;
$ahora = ['archivo' => fileinode($registro), 'hasta' => filesize($registro)];
$tramos = [];
if ($antes === null) {
    if (!$ver) file_put_contents($marca, json_encode($ahora)); // la primera vez parte desde aquí
    $tramos = $ver ? [[$registro, 0]] : [];
} elseif ($antes['archivo'] === $ahora['archivo'] && $antes['hasta'] <= $ahora['hasta']) {
    $tramos = [[$registro, $antes['hasta']]];
} else { // empezó otro archivo: falta el final del anterior
    foreach (["$registro.1"] as $anterior) if (is_file($anterior) && fileinode($anterior) === $antes['archivo']) $tramos[] = [$anterior, $antes['hasta']];
    $tramos[] = [$registro, 0];
}

$errores = [];
foreach ($tramos as list($archivo, $desde)) {
    $f = fopen($archivo, 'r');
    fseek($f, $desde);
    while (($linea = fgets($f)) !== false) {
        // Lo que falló por dentro. Lo que se le explicó a la persona, como un dato repetido, no es un error del sistema
        $grave = preg_match('/\] PHP (Fatal|Parse) error:/', $linea) && strpos($linea, "$raiz/") !== false;
        $interno = strpos($linea, '] Error interno: ') !== false && strpos($linea, " en $raiz/") !== false && !preg_match('/SQLSTATE\[(23\d{3}|22001|P0001)\]/', $linea);
        if (!$grave && !$interno) continue;
        $texto = trim(preg_replace(['/^(\[[^\]]*\] )+/', '/, referer: .*$/', '/\\\\n(DETAIL|CONTEXT|LINE|HINT):.*$/'], '', $linea));
        $clave = preg_replace('/\d+/', '#', $texto);
        preg_match('/^\[\w+ (\w+ \d+ [\d:]{8})/', $linea, $hora);
        $errores[$clave] = ['texto' => mb_strimwidth($texto, 0, 400, '...', 'UTF-8'), 'veces' => ($errores[$clave]['veces'] ?? 0) + 1, 'hora' => $hora[1] ?? ''];
    }
    fclose($f);
}
$lineas = array_map(function ($e) { return "{$e['veces']} " . ($e['veces'] === 1 ? 'vez' : 'veces') . ", la última {$e['hora']}\n{$e['texto']}\n"; }, array_slice($errores, 0, 20));
if ($ver) {
    echo $lineas ? implode("\n", $lineas) : "sin errores\n";
    exit;
}
if ($lineas) {
    $mas = count($errores) - count($lineas);
    $error = Correo::enviar(defined('RESPALDO_CORREO') ? RESPALDO_CORREO : '', 'Errores en el CRUD', implode("\n", $lineas) . ($mas > 0 ? "\nY $mas más.\n" : '') . "\nEl detalle está en $registro\n", 'CRUD');
    if ($error !== '') {
        fwrite(STDERR, "No se pudo avisar por correo: $error\n");
        exit(1); // la marca no avanza: se intenta de nuevo en la próxima
    }
    echo count($errores) . " errores avisados\n";
}
file_put_contents($marca, json_encode($ahora));
