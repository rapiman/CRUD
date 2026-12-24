<?php
require_once __DIR__ . '/SQLQueries.php';

/**
 * Archivos adjuntos a un registro: exámenes, fotos, documentos. Se activan con una pestaña "archivos" en la ficha del módulo.
 * Los datos van en sis_archivos, en la base del tenant (herramientas/sql/sp_archivos.sql). El contenido va en CARPETA, fuera
 * de lo que publica el servidor web, y solo se entrega por api/archivos.php, que revisa la sesión y los permisos.
 */
class Archivos {
    const CARPETA = '/var/lib/crud-archivos'; // de www-data, con permisos 750
    const MAXIMO_MB = 10;
    const DIAS_ELIMINADO = 30; // tiempo que el contenido de un archivo eliminado sigue en el disco

    // Extensión => tipo con que se entrega y tipos que puede reconocer el servidor al revisar el contenido
    const TIPOS = [
        'pdf' => ['application/pdf'],
        'jpg' => ['image/jpeg'],
        'jpeg' => ['image/jpeg'],
        'png' => ['image/png'],
        'webp' => ['image/webp'],
        'docx' => ['application/vnd.openxmlformats-officedocument.wordprocessingml.document', 'application/zip', 'application/octet-stream'],
        'xlsx' => ['application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'application/zip', 'application/octet-stream']
    ];

    private $datos;
    private $carpeta;

    public function __construct(PDO $datos, $tenantId) {
        $this->datos = $datos;
        $this->carpeta = self::CARPETA . '/' . (int)$tenantId;
    }

    /** El módulo tiene la pestaña en su ficha. */
    public static function disponible(PDO $config, $tenantId, $modulo) {
        $stmt = $config->prepare(SQLQueries::archivos()['fichas']);
        $stmt->execute(['tenant_id' => $tenantId]);
        $fichas = json_decode((string)$stmt->fetchColumn(), true) ?: [];
        return in_array(true, array_column($fichas[$modulo]['pestanas'] ?? [], 'archivos'), true);
    }

    /** Nombre del registro ('' si no tiene), o null si no existe. $modulo debe venir de disponible(). */
    public function registro($modulo, $id) {
        $stmt = $this->datos->prepare(sprintf("SELECT COALESCE(to_jsonb(t)->>'nombre', '') FROM \"%s\" t WHERE id = ?", str_replace('"', '""', $modulo)));
        $stmt->execute([$id]);
        $nombre = $stmt->fetchColumn();
        return $nombre === false ? null : $nombre;
    }

    public function listar($modulo, $registroId) {
        $stmt = $this->datos->prepare(SQLQueries::archivos()['listar']);
        $stmt->execute([$modulo, $registroId]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public function obtener($modulo, $registroId, $id) {
        $stmt = $this->datos->prepare(SQLQueries::archivos()['obtener']);
        $stmt->execute([$modulo, $registroId, $id]);
        return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    public function ruta(array $archivo) {
        return $this->carpeta . '/' . $archivo['codigo'];
    }

    /** Guarda un archivo recién subido y devuelve su nombre. Lanza InvalidArgumentException con el motivo si no se acepta. */
    public function agregar($modulo, $registroId, array $subido, array $sesion) {
        if (in_array($subido['error'], [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true) || $subido['size'] > self::MAXIMO_MB * 1048576) {
            throw new InvalidArgumentException('supera los ' . self::MAXIMO_MB . ' MB');
        }
        if ($subido['error'] !== UPLOAD_ERR_OK) throw new InvalidArgumentException('no llegó completo, hay que intentar de nuevo');
        if ($subido['size'] === 0) throw new InvalidArgumentException('está vacío');

        // Sin carpetas ni caracteres de control, que llegarían al encabezado de la descarga
        $nombre = trim(preg_replace('/[\p{C}\/\\\\]+/u', ' ', mb_scrub((string)$subido['name'], 'UTF-8')));
        $extension = strtolower(pathinfo($nombre, PATHINFO_EXTENSION));
        $tipos = self::TIPOS[$extension] ?? null;
        if (!$tipos || !in_array((new finfo(FILEINFO_MIME_TYPE))->file($subido['tmp_name']), $tipos, true)) {
            throw new InvalidArgumentException('no es un archivo permitido. Se aceptan PDF, JPG, PNG, WebP, Word (docx) y Excel (xlsx)');
        }
        $nombre = mb_substr(pathinfo($nombre, PATHINFO_FILENAME), 0, 150) . '.' . $extension;

        if (!is_dir($this->carpeta) && !@mkdir($this->carpeta, 0750) && !is_dir($this->carpeta)) {
            throw new RuntimeException("no se puede escribir en {$this->carpeta}");
        }
        $codigo = bin2hex(random_bytes(16));
        $ruta = $this->ruta(['codigo' => $codigo]);
        if (!move_uploaded_file($subido['tmp_name'], $ruta)) throw new RuntimeException("no se pudo guardar $ruta");
        try {
            $this->datos->prepare(SQLQueries::archivos()['agregar'])->execute(
                [$modulo, $registroId, $nombre, $tipos[0], $subido['size'], $codigo, $sesion['usuario_id'], $sesion['username']]);
        } catch (Throwable $e) {
            unlink($ruta);
            throw $e;
        }
        return $nombre;
    }

    public function eliminar($id) {
        $this->datos->prepare(SQLQueries::archivos()['eliminar'])->execute([$id]);
    }

    /** Borra del disco lo eliminado hace más de DIAS_ELIMINADO. Primero el contenido: si falla, se reintenta otra vez. */
    public function limpiar() {
        $stmt = $this->datos->prepare(SQLQueries::archivos()['vencidos']);
        $stmt->execute([self::DIAS_ELIMINADO]);
        $borrar = $this->datos->prepare(SQLQueries::archivos()['borrar']);
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $a) {
            $ruta = $this->ruta($a);
            if (!file_exists($ruta) || @unlink($ruta)) $borrar->execute([$a['id']]);
        }
    }
}
