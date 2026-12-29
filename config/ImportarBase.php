<?php
require_once __DIR__ . '/ConfigDb.php';
require_once __DIR__ . '/Archivos.php';

/**
 * Carga un respaldo de PostgreSQL en una base nueva, para crear un tenant con ella. El archivo llega por partes, y lo carga
 * herramientas/importar_base.php en segundo plano, porque puede tardar varios minutos.
 *
 * Un respaldo puede traer instrucciones de cualquier tipo. Por eso cada base es de un usuario de PostgreSQL propio, sin privilegios, que se llama como
 * ella (importada_...). Con ese usuario se carga, y después trabaja el tenant: sus triggers y funciones nunca corren con el del sistema.
 * Lo que no llega a ser un tenant se elimina al día siguiente (limpiar).
 *
 * El usuario y su base se llaman siempre igual, también cuando pasan a ser de un tenant, y todos son del grupo crud_importadas.
 * Con esto al principio de pg_hba.conf, PostgreSQL les deja entrar solo a su base:
 *   local  all       +crud_importadas                reject
 *   host   sameuser  +crud_importadas  127.0.0.1/32  scram-sha-256
 *   host   sameuser  +crud_importadas  ::1/128       scram-sha-256
 *   host   all       +crud_importadas  all           reject
 * Si la aplicación se conecta desde otra dirección, va una línea sameuser más con ella, antes de la última.
 */
class ImportarBase {
    const CARPETA = Archivos::CARPETA . '/importar';
    const MAXIMO_MB = 200;
    const DESCOMPRIMIDO_MB = 4096;
    const PARTE = 4194304;
    const GRUPO = 'crud_importadas';
    const NOMBRE = '/^importada_[0-9a-f]{12}$/D';

    private $db;

    public function __construct(PDO $db) { $this->db = $db; }

    // ---- El archivo

    /** Devuelve el nombre de la base, con el que se piden los demás pasos. */
    public function empezar($archivo, $bytes) {
        if (!is_string($archivo) || !is_int($bytes) || $bytes < 1) throw new InvalidArgumentException('Falta el archivo');
        if ($bytes > self::MAXIMO_MB * 1048576) throw new InvalidArgumentException('El archivo pesa más de ' . self::MAXIMO_MB . ' MB');
        if (!is_dir(self::CARPETA) && !mkdir(self::CARPETA, 0700) && !is_dir(self::CARPETA)) throw new Exception('No se pudo crear ' . self::CARPETA);
        $this->limpiar();
        $base = 'importada_' . bin2hex(random_bytes(6));
        touch(self::ruta($base));
        chmod(self::ruta($base), 0600);
        self::anotar($base, ['estado' => 'subiendo', 'bytes' => $bytes]);
        return $base;
    }

    /** $desde: dónde parte este trozo. Si ya había llegado, no se repite. */
    public function subir($base, $desde, $trozo) {
        $e = self::leer($base);
        if ($e['estado'] !== 'subiendo') throw new InvalidArgumentException('Ese archivo ya se subió');
        $f = fopen(self::ruta($base), 'r+');
        flock($f, LOCK_EX);
        $hay = fstat($f)['size'];
        if ($desde + strlen($trozo) > $hay) {
            if ($desde !== $hay || $desde + strlen($trozo) > $e['bytes']) throw new InvalidArgumentException('El archivo llegó incompleto; hay que subirlo de nuevo');
            fseek($f, $desde);
            if (fwrite($f, $trozo) !== strlen($trozo)) throw new Exception('No se pudo escribir el archivo');
        }
        fclose($f);
    }

    /** Deja la carga andando. */
    public function cargar($base) {
        $e = self::leer($base);
        if ($e['estado'] !== 'subiendo') return;
        if (filesize(self::ruta($base)) !== $e['bytes']) throw new InvalidArgumentException('El archivo llegó incompleto; hay que subirlo de nuevo');
        self::anotar($base, ['estado' => 'cargando', 'desde' => time()]);
        exec('setsid nohup ' . escapeshellarg(PHP_BINDIR . '/php') . ' ' . escapeshellarg(realpath(__DIR__ . '/../herramientas/importar_base.php')) . ' ' . escapeshellarg($base) . ' > /dev/null 2>&1 &');
    }

    /** ['estado' => subiendo, cargando, lista o error, 'mensaje' => ...] */
    public static function estado($base) {
        $e = self::leer($base);
        if ($e['estado'] === 'cargando' && time() - $e['desde'] > 15) {
            $f = fopen(self::ruta($base), 'r'); // la tiene tomada mientras carga
            if ($f && flock($f, LOCK_EX | LOCK_NB) && self::leer($base)['estado'] === 'cargando') $e = ['estado' => 'error', 'mensaje' => 'La carga se interrumpió; hay que subir el archivo de nuevo'];
        }
        return array_intersect_key($e, ['estado' => 1, 'mensaje' => 1]);
    }

    private static function ruta($base, $tipo = 'archivo') {
        if (!is_string($base) || !preg_match(self::NOMBRE, $base)) throw new InvalidArgumentException('Esa importación no existe');
        return self::CARPETA . "/$base.$tipo";
    }

    private static function leer($base) {
        $e = @file_get_contents(self::ruta($base, 'json'));
        if ($e === false) throw new InvalidArgumentException('Esa importación ya no existe; hay que subir el archivo de nuevo');
        return json_decode($e, true);
    }

    private static function anotar($base, array $e) {
        $ruta = self::ruta($base, 'json');
        file_put_contents("$ruta.nuevo", json_encode($e, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE));
        rename("$ruta.nuevo", $ruta);
    }

    // ---- La base

    /** [usuario, contraseña] de la base. La contraseña es nueva cada vez, así no hay que guardarla antes de que exista el tenant. */
    public function usuario($base) {
        self::ruta($base);
        $clave = bin2hex(random_bytes(24));
        $this->db->exec("ALTER ROLE $base PASSWORD '$clave'");
        return [$base, $clave];
    }

    /** Para leer sus tablas o crear el tenant: solo una que terminó de cargarse. */
    public function usuarioDeLista($base) {
        if (self::leer($base)['estado'] !== 'lista') throw new InvalidArgumentException('Esa importación no ha terminado');
        return $this->usuario($base);
    }

    /** La base y su usuario cambian de nombre juntos. */
    public static function renombrar(PDO $db, $desde, $hacia) {
        $db->beginTransaction();
        $db->exec("ALTER DATABASE $desde RENAME TO $hacia");
        $db->exec("ALTER ROLE $desde RENAME TO $hacia");
        $db->commit();
    }

    /** Ya es de un tenant: deja de ser una importación. */
    public static function entregar($base) { @unlink(self::ruta($base, 'json')); }

    /** Lo hace herramientas/importar_base.php. */
    public function correr($base) {
        $archivo = self::ruta($base);
        $f = fopen($archivo, 'r');
        if (!$f || !flock($f, LOCK_EX | LOCK_NB) || self::leer($base)['estado'] !== 'cargando') return;
        try {
            if (!$this->db->query("SELECT 1 FROM pg_roles WHERE rolname = '" . self::GRUPO . "'")->fetchColumn()) $this->db->exec('CREATE ROLE ' . self::GRUPO . ' NOLOGIN');
            $this->db->exec("CREATE ROLE $base LOGIN NOSUPERUSER NOCREATEDB NOCREATEROLE NOREPLICATION NOBYPASSRLS CONNECTION LIMIT 30 IN ROLE " . self::GRUPO);
            $this->db->exec("CREATE DATABASE $base OWNER $base TEMPLATE template0 ENCODING 'UTF8'");
            $this->db->exec("REVOKE ALL ON DATABASE $base FROM PUBLIC");
            $nueva = new PDO(sprintf('pgsql:host=%s;port=%s;dbname=%s', DB_HOST, DB_PORT, $base), DB_USER, DB_PASS, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
            $nueva->exec("ALTER SCHEMA public OWNER TO $base"); // todavía está vacía
            $nueva = null;
            $this->restaurar($base, $archivo);
            $nueva = new PDO(sprintf('pgsql:host=%s;port=%s;dbname=%s', DB_HOST, DB_PORT, $base), ...$this->usuario($base));
            if (!$nueva->query("SELECT 1 FROM pg_tables WHERE schemaname NOT IN ('pg_catalog', 'information_schema') LIMIT 1")->fetchColumn()) throw new InvalidArgumentException('El respaldo no trae ninguna tabla');
            $nueva = null;
            self::anotar($base, ['estado' => 'lista']);
        } catch (Throwable $e) {
            error_log("Importar $base: " . $e->getMessage());
            $this->borrarBase($base);
            self::anotar($base, ['estado' => 'error', 'mensaje' => $e instanceof InvalidArgumentException ? $e->getMessage() : 'No se pudo cargar el respaldo. El detalle quedó en el registro del servidor']);
        } finally {
            @unlink($archivo);
            @unlink("$archivo.sql");
        }
    }

    private function restaurar($base, $archivo) {
        $inicio = file_get_contents($archivo, false, null, 0, 1024);
        if (strncmp($inicio, "\x1f\x8b", 2) === 0) {
            self::ejecutar('gzip -t ' . escapeshellarg($archivo), '', null, 'El archivo comprimido está dañado o incompleto');
            self::descomprimir($archivo, "$archivo.sql");
            rename("$archivo.sql", $archivo);
            $inicio = file_get_contents($archivo, false, null, 0, 1024);
        }
        if (strncmp($inicio, "PK\x03\x04", 4) === 0) throw new InvalidArgumentException('Es un ZIP: hay que descomprimirlo y subir el respaldo que trae');
        if (preg_match('/^(-- |\/\*!?.*)(MySQL|MariaDB)/m', $inicio)) throw new InvalidArgumentException('Es un respaldo de MySQL, y por ahora solo se importan los de PostgreSQL');
        list($usuario, $clave) = $this->usuario($base);
        $conexion = ' --no-password -h ' . escapeshellarg(DB_HOST) . ' -p ' . escapeshellarg(DB_PORT) . " -U $usuario -d $base";
        if (strncmp($inicio, 'PGDMP', 5) === 0 || substr($inicio, 257, 5) === 'ustar') {
            $lista = self::ejecutar('pg_restore -l ' . escapeshellarg($archivo), $clave, null);
            // Lo que solo puede hacer un administrador del servidor, y no son datos
            $lista = preg_replace('/^\d+; \d+ \d+ (SCHEMA - public|COMMENT - (EXTENSION|SCHEMA public)|EVENT TRIGGER|PUBLICATION|SUBSCRIPTION)\b.*\n/m', '', $lista);
            file_put_contents("$archivo.sql", $lista);
            self::ejecutar("pg_restore$conexion --no-owner --no-privileges --exit-on-error --single-transaction -L " . escapeshellarg("$archivo.sql") . ' ' . escapeshellarg($archivo), $clave, null);
        } else {
            if (strpos($inicio, "\0") !== false) throw new InvalidArgumentException('El archivo no es un respaldo de PostgreSQL');
            if (strpos($inicio, '-- PostgreSQL database') !== false && strpos(file_get_contents($archivo, false, null, max(0, filesize($archivo) - 1024)), 'dump complete') === false) throw new InvalidArgumentException('El respaldo está incompleto: le falta el final');
            // \restrict impide que el archivo dé órdenes a psql, como \! o \copy, que correrían en el servidor
            $orden = "psql$conexion -X -q -v ON_ERROR_STOP=1 --single-transaction";
            self::ejecutar($orden, $clave, function ($entra) use ($archivo) {
                fwrite($entra, '\restrict ' . bin2hex(random_bytes(20)) . "\n");
                foreach (self::lineas($archivo) as $linea) if (@fwrite($entra, $linea) === false) return; // psql ya terminó, con un error
            });
        }
    }

    /** Las líneas de un respaldo en SQL, sin las que cambian de dueño, dan permisos o eligen otra base. No toca los datos de los COPY. */
    private static function lineas($archivo) {
        $f = fopen($archivo, 'r');
        $datos = false;
        $corta = true; // la línea anterior terminó: las muy largas llegan por trozos
        while (($linea = fgets($f, 1048576)) !== false) {
            $parte = $corta;
            $corta = substr($linea, -1) === "\n";
            if (!$parte) {
                yield $linea;
                continue;
            }
            $limpia = rtrim($linea, "\r\n");
            if ($datos) $datos = $limpia !== '\.';
            elseif (preg_match('/^COPY .* FROM stdin;$/i', $limpia)) $datos = true;
            elseif (preg_match('/^(\\\\(un)?restrict \w+|\\\\connect .*|(CREATE|ALTER|DROP) DATABASE .*;|ALTER .* OWNER TO [^;]+;|(GRANT|REVOKE) .*;|ALTER DEFAULT PRIVILEGES .*;|COMMENT ON (EXTENSION|SCHEMA public) .*;|CREATE SCHEMA public;|SET transaction_timeout .*;)$/i', $limpia)) $linea = "\n"; // igual cuenta como línea en los errores
            yield $linea;
        }
        fclose($f);
    }

    private static function descomprimir($desde, $hacia) {
        $a = gzopen($desde, 'rb');
        $b = fopen($hacia, 'w');
        chmod($hacia, 0600);
        for ($total = 0; !gzeof($a);) {
            $trozo = gzread($a, 1048576);
            if ($trozo === false) throw new Exception('No se pudo descomprimir');
            if (($total += strlen($trozo)) > self::DESCOMPRIMIDO_MB * 1048576) throw new InvalidArgumentException('El respaldo descomprimido pesa más de ' . self::DESCOMPRIMIDO_MB / 1024 . ' GB');
            if (fwrite($b, $trozo) !== strlen($trozo)) throw new Exception('No se pudo descomprimir');
        }
        gzclose($a);
        fclose($b);
    }

    /** Devuelve lo que escribió el programa. $escribir recibe su entrada. $mensaje: el de un error, si no es de PostgreSQL. */
    private static function ejecutar($orden, $clave, $escribir, $mensaje = null) {
        $salida = tmpfile();
        $errores = tmpfile();
        $proceso = proc_open('exec timeout 3600 ' . $orden, [$escribir ? ['pipe', 'r'] : ['file', '/dev/null', 'r'], $salida, $errores], $tubos, null,
            ['PGPASSWORD' => $clave, 'PGOPTIONS' => '-c statement_timeout=0', 'PATH' => '/usr/local/bin:/usr/bin:/bin', 'LC_ALL' => 'C.UTF-8']);
        if (!is_resource($proceso)) throw new Exception('No se pudo iniciar la carga');
        if ($escribir) {
            $escribir($tubos[0]);
            fclose($tubos[0]);
        }
        $codigo = proc_close($proceso);
        // Por su nombre: el programa movió la posición de estos archivos, y PHP no lo sabe
        $leer = function ($f) { return file_get_contents(stream_get_meta_data($f)['uri']); };
        if ($codigo !== 0) throw new InvalidArgumentException($mensaje ?? self::explicar($codigo, $leer($errores)));
        return $leer($salida);
    }

    private static function explicar($codigo, $errores) {
        if ($codigo === 124) return 'La carga pasó de una hora y se detuvo';
        if (preg_match('/permission denied to create extension "([^"]+)"|extension "([^"]+)" is not available|could not open extension control file ".*\/([^"\/]+)\.control"/', $errores, $x)) return 'El respaldo usa la extensión ' . end($x) . ', que hay que instalar aparte en el servidor';
        if (strpos($errores, 'unsupported version') !== false) return 'El respaldo es de un PostgreSQL más nuevo que el de este servidor. Sirve si se saca en SQL (pg_dump sin -Fc)';
        if (strpos($errores, 'backslash commands are restricted') !== false) return 'El archivo trae órdenes para psql, que no se permiten';
        $linea = preg_match('/^.*?\b(ERROR|error|FATAL):\s*(.+)$/m', $errores, $x) ? trim($x[2]) : 'sin detalle';
        return 'El respaldo no se pudo cargar. PostgreSQL respondió: ' . mb_strimwidth($linea, 0, 300, '...', 'UTF-8');
    }

    private function borrarBase($base) {
        self::ruta($base);
        $this->db->exec("DROP DATABASE IF EXISTS $base WITH (FORCE)");
        $this->db->exec("DROP ROLE IF EXISTS $base");
    }

    /** Las de hace más de un día que no llegaron a ser un tenant. */
    private function limpiar() {
        foreach (glob(self::CARPETA . '/importada_*.json') as $ruta) {
            $base = basename($ruta, '.json');
            if (filemtime($ruta) > time() - 86400 || !preg_match(self::NOMBRE, $base)) continue;
            $this->borrarBase($base);
            @unlink(self::ruta($base));
            @unlink(self::ruta($base) . '.sql');
            unlink($ruta);
        }
    }
}
