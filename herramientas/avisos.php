<?php
/**
 * Revisa los avisos de todos los tenants y envía los correos pendientes. En el servidor lo ejecuta crud-avisos.timer.
 *
 *   php herramientas/avisos.php                              todos los tenants, con la hora actual
 *   php herramientas/avisos.php --tenant=VETERINARIA         solo ese
 *   php herramientas/avisos.php --ahora="2026-12-22 18:00"   como si fuera esa hora de Chile (para probar)
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
require_once __DIR__ . '/../config/TenantConnectionManager.php';
require_once __DIR__ . '/../config/Avisos.php';

$opciones = getopt('', ['tenant:', 'ahora:']);
$ahora = new DateTimeImmutable($opciones['ahora'] ?? 'now', new DateTimeZone('America/Santiago'));
$config = ConfigDb::conectar();
if (!$config->query("SELECT pg_try_advisory_lock(hashtext('crud-avisos'))")->fetchColumn()) {
    echo "Ya hay otra revisión en curso\n";
    exit(0);
}
$errores = [];
foreach ($config->query(SQLQueries::avisos()['tenants'])->fetchAll(PDO::FETCH_COLUMN) as $codigo) {
    if (isset($opciones['tenant']) && $opciones['tenant'] !== $codigo) continue;
    $delTenant = [];
    try {
        $tm = new TenantConnectionManager();
        $tenant = $tm->initializeTenant($codigo);
        $avisos = new Avisos($tm->getConfigConnection(), $tm->getDataConnection(), $tm->getTenantId());
        foreach ($avisos->procesar($ahora, $tenant, $delTenant) as $linea) echo "$codigo, $linea\n";
    } catch (Throwable $e) {
        $delTenant[] = $e->getMessage();
    }
    foreach ($delTenant as $error) $errores[] = "$codigo, $error";
}
foreach ($errores as $error) fwrite(STDERR, "ERROR $error\n");
exit($errores ? 1 : 0);
