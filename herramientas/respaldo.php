<?php
/**
 * Respaldo del CRUD: configuraciones_db, la base de cada tenant, los archivos de los registros, las subidas y la configuración local.
 * En el servidor lo ejecuta crud-respaldo.timer todos los días, como root (herramientas/systemd). Cada uno queda en CARPETA/2026-12-30_0230 y
 * se conservan los últimos CONSERVAR; los antiguos se borran solo si el nuevo quedó completo.
 *
 *   php herramientas/respaldo.php                  respalda y comprueba que cada copia se pueda leer entera
 *   php herramientas/respaldo.php --avisar         correo con lo último que registró; lo llama systemd si el respaldo falla
 *
 * Restaurar una base, en una nueva y vacía:  createdb -T template0 NUEVA && pg_restore --no-owner --role=crud -d NUEVA --exit-on-error BASE.dump
 *   y después, como superusuario, herramientas/sql/permitir_base.sql con modo=usar.
 * Restaurar los archivos:                    tar xzf archivos.tgz -C /      (trae las rutas completas)
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
require_once __DIR__ . '/../config/ConfigDb.php';
require_once __DIR__ . '/../config/Correo.php';
require_once __DIR__ . '/../config/Archivos.php';

const CONSERVAR = 14;
$carpeta = getenv('CRUD_RESPALDO') ?: '/var/backups/crud';
$raiz = realpath(__DIR__ . '/..');

/** Corre un comando de bash y devuelve lo que falló, o ''. */
function correr($comando) {
    exec('bash -c ' . escapeshellarg("set -o pipefail; $comando") . ' 2>&1', $salida, $codigo);
    return $codigo === 0 ? '' : (trim(implode("\n", $salida)) ?: "código $codigo");
}

if (in_array('--avisar', $argv, true)) {
    $para = defined('RESPALDO_CORREO') ? RESPALDO_CORREO : '';
    $registro = (string)shell_exec('journalctl -u crud-respaldo.service -n 25 --no-pager -o cat 2>&1');
    $error = Correo::enviar($para, 'Falló el respaldo del CRUD', "El respaldo de hoy no quedó completo. Los anteriores siguen en $carpeta.\n\n$registro\nPara repetirlo: systemctl start crud-respaldo", 'CRUD');
    if ($error !== '') fwrite(STDERR, "No se pudo avisar por correo: $error\n");
    exit($error === '' ? 0 : 1);
}

umask(0077); // trae datos y claves: solo para root
$destino = "$carpeta/" . (new DateTimeImmutable('now', new DateTimeZone('America/Santiago')))->format('Y-m-d_Hi');
$parcial = "$destino.incompleto";
$errores = [];
if (!is_dir($parcial) && !mkdir($parcial, 0700, true)) {
    fwrite(STDERR, "ERROR no se pudo crear $parcial\n");
    exit(1);
}

$bases = ConfigDb::conectar()->query("SELECT DISTINCT valor FROM cfg_sistema WHERE clave = 'tenant.data_db_name' ORDER BY 1")->fetchAll(PDO::FETCH_COLUMN);
foreach (array_unique(array_merge($bases, [DB_NAME])) as $base) {
    $archivo = "$parcial/$base.dump";
    // Como postgres, que ve todas las tablas; y se lee entero para saber que sirve
    $error = correr('cd /tmp && runuser -u postgres -- pg_dump --format=custom --lock-wait-timeout=60s ' . escapeshellarg($base) . ' > ' . escapeshellarg($archivo)
        . ' && pg_restore -f /dev/null ' . escapeshellarg($archivo));
    if ($error !== '') $errores[] = "base $base: $error";
    else echo "base $base: " . round(filesize($archivo) / 1024) . " KB\n";
}

$rutas = array_filter([Archivos::CARPETA, "$raiz/uploads", "$raiz/config/db.local.php", "$raiz/config/mail.local.php"], 'file_exists');
$archivo = "$parcial/archivos.tgz";
// Una importación a medias no es parte de los datos. tar sale con 1 si un archivo cambió mientras lo leía: la copia sirve igual
$error = correr('tar czf ' . escapeshellarg($archivo) . ' --exclude=' . escapeshellarg(ltrim(Archivos::CARPETA, '/') . '/importar') . ' -C / '
    . implode(' ', array_map(function ($r) { return escapeshellarg(ltrim($r, '/')); }, $rutas)) . '; [ $? -le 1 ] && tar tzf ' . escapeshellarg($archivo) . ' > /dev/null');
if ($error !== '') $errores[] = "archivos: $error";
else echo 'archivos: ' . round(filesize($archivo) / 1024) . " KB\n";

if ($errores) {
    foreach ($errores as $error) fwrite(STDERR, "ERROR $error\n");
    exit(1);
}
if (!rename($parcial, $destino)) exit(1);
$todos = glob("$carpeta/20??-??-??_????", GLOB_ONLYDIR);
sort($todos);
foreach (array_merge(array_slice($todos, 0, -CONSERVAR), glob("$carpeta/20??-??-??_????.incompleto", GLOB_ONLYDIR)) as $viejo) {
    correr('rm -rf -- ' . escapeshellarg($viejo));
}
echo "respaldo en $destino\n";
