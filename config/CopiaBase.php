<?php
/** Copia una base de este servidor a otra que ya está creada y vacía, con pg_dump y pg_restore. La original solo se lee. */
class CopiaBase {
    public static function copiar($desde, $hacia, $conDatos) {
        $conexion = '-h ' . escapeshellarg(DB_HOST) . ' -p ' . escapeshellarg(DB_PORT) . ' -U ' . escapeshellarg(DB_USER) . ' --no-password';
        // Todo o nada: si una parte falla, pipefail lo informa y quien llama elimina la base nueva
        $orden = "set -o pipefail; pg_dump $conexion --format=custom --no-owner --no-privileges" . ($conDatos ? '' : ' --schema-only') . ' -d ' . escapeshellarg($desde)
            . " | pg_restore $conexion --no-owner --no-privileges --exit-on-error --single-transaction -d " . escapeshellarg($hacia);
        $proceso = proc_open(['bash', '-c', $orden], [['file', '/dev/null', 'r'], ['file', '/dev/null', 'w'], ['pipe', 'w']], $tubos, null, ['PGPASSWORD' => DB_PASS, 'PATH' => '/usr/local/bin:/usr/bin:/bin', 'LC_ALL' => 'C.UTF-8']);
        if (!is_resource($proceso)) throw new Exception('No se pudo iniciar la copia');
        $errores = stream_get_contents($tubos[2]);
        fclose($tubos[2]);
        if (proc_close($proceso) !== 0) throw new Exception("No se pudo copiar $desde: " . substr($errores, 0, 2000));
    }
}
