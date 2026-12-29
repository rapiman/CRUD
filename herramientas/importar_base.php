<?php
/** Carga en su base un respaldo que ya se subió desde la pantalla del superadmin. Lo ejecuta config/ImportarBase.php: php importar_base.php importada_... */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
require_once __DIR__ . '/../config/ImportarBase.php';
ini_set('memory_limit', '256M');
ini_set('error_log', 'syslog'); // corre sin consola: lo que falle queda en el registro del sistema
(new ImportarBase(ConfigDb::conectar()))->correr($argv[1] ?? '');
