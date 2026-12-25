<?php
/**
 * Avisos por correo y en la campana, definidos en "avisos" del JSON del tenant.
 * La definición se guarda en cfg_sistema (clave avisos.definicion). herramientas/avisos.php la revisa cada
 * 5 minutos y api/avisos.php entrega lo que muestra la campana. Los SP están en herramientas/sql/sp_avisos.sql.
 *
 * AVISOS_CORREO, en config/mail.local.php, decide a dónde van los correos:
 *   sin definir o ''  no se envía nada; queda registrado como omitido
 *   una dirección     todos van a esa dirección (para probar)
 *   'todos'           cada uno va a su destinatario
 */
require_once __DIR__ . '/SQLQueries.php';
require_once __DIR__ . '/Permisos.php';
require_once __DIR__ . '/Panel.php';
require_once __DIR__ . '/Correo.php';
require_once __DIR__ . '/Diseno.php';

class Avisos {
    const PERIODOS = ['hoy', 'manana', 'proximos_7'];
    const MAX_LISTA = 50; // registros que se detallan en un correo

    private $config;
    private $datos;
    private $tenantId;
    private $definicion;
    private $permisos = null;

    public function __construct(PDO $config, PDO $datos, $tenantId) {
        $this->config = $config;
        $this->datos = $datos;
        $this->tenantId = $tenantId;
        $this->definicion = json_decode((string)$this->valor($config, 'definicion', ['tenant_id' => $tenantId]), true) ?: [];
    }

    public static function modoCorreo() {
        return defined('AVISOS_CORREO') ? trim((string)AVISOS_CORREO) : '';
    }

    // ----- Revisión programada -----

    /** Revisa los avisos que tocan en $ahora y envía los correos pendientes. Devuelve lo que hizo, en texto. */
    public function procesar(DateTimeImmutable $ahora, array $tenant, &$errores) {
        $ahora = $ahora->setTimezone(new DateTimeZone($this->definicion['zonaHoraria'] ?? 'America/Santiago'));
        $salida = [];
        foreach ($this->definicion['lista'] ?? [] as $a) {
            try {
                $this->datos->beginTransaction();
                $nuevos = $this->revisar($a, $ahora);
                if ($nuevos) $this->encolar($a, $nuevos, $tenant);
                $this->datos->commit();
                if ($nuevos) $salida[] = "{$a['codigo']}: " . count($nuevos) . ' nuevos';
            } catch (Throwable $e) {
                if ($this->datos->inTransaction()) $this->datos->rollBack();
                $errores[] = "{$a['codigo']}: " . $e->getMessage();
            }
        }
        foreach ($this->filas('pendientes') as $c) {
            $error = $this->enviar($c, $tenant['nombre']);
            if ($error !== '' && Correo::$detalle !== '') $error .= ': ' . Correo::$detalle;
            $estado = $this->valor($this->datos, 'resultado', [$c['id'], $error]);
            $salida[] = "correo {$c['id']} ({$c['aviso']}): $estado";
            if ($error !== '') $errores[] = "correo {$c['id']} ({$c['aviso']}): $error";
        }
        $this->valor($this->datos, 'limpiar');
        return $salida;
    }

    /** Siempre cierra lo que dejó de cumplirse; lo nuevo se anota desde "hora" y cada "cadaMinutos". */
    private function revisar(array $a, DateTimeImmutable $ahora) {
        $minuto = (int)$ahora->format('G') * 60 + (int)$ahora->format('i');
        $toca = $ahora->format('H:i') >= ($a['hora'] ?? '00:00') && intdiv($minuto, 5) * 5 % ($a['cadaMinutos'] ?? 5) === 0;
        $hoy = $ahora->setTime(0, 0);
        if (isset($a['campoFecha'])) {
            list($desde, $hasta) = Panel::fechas($a['periodo'], $hoy);
            $a['desde'] = $desde->format('Y-m-d');
            $a['hasta'] = $hasta->format('Y-m-d');
        }
        $stmt = $this->ejecutar($this->datos, 'revisar', [json_encode($a, JSON_UNESCAPED_UNICODE), $hoy->format('Y-m-d'), $toca ? 'true' : 'false']);
        return $stmt->fetchAll(PDO::FETCH_COLUMN);
    }

    /** Al personal, un correo por persona con la lista; a los clientes, uno por registro. */
    private function encolar(array $a, array $ids, array $tenant) {
        if (!empty($a['para']['roles'])) {
            $lineas = [];
            foreach (array_slice($ids, 0, self::MAX_LISTA) as $id) $lineas[] = '- ' . $this->resumen($a, $this->registro($a, $id));
            if (count($ids) > self::MAX_LISTA) $lineas[] = '- y ' . (count($ids) - self::MAX_LISTA) . ' más';
            $texto = "{$tenant['nombre']}: {$a['titulo']}\n\n" . implode("\n", $lineas)
                . "\n\nPara verlos en el sistema:\n" . Correo::urlApp() . 'index.html?tenant=' . rawurlencode($tenant['codigo']) . "\n";
            foreach ($this->personal($a) as $email) $this->agregarCorreo($a, $email, "{$a['titulo']} (" . count($ids) . ')', $texto);
        }
        if (isset($a['para']['cliente'])) {
            $cliente = $a['para']['cliente'];
            foreach ($ids as $id) {
                $fila = $this->registro($a, $id);
                $texto = preg_replace_callback('/\{(\w+)\}/', function ($m) use ($a, $fila) {
                    return $this->texto($a['campos'][$m[1]], $m[1], $fila);
                }, $cliente['mensaje']);
                $this->agregarCorreo($a, $this->correoCliente($cliente, $fila), $cliente['asunto'], $texto . "\n\n{$tenant['nombre']}\n");
            }
        }
    }

    private function agregarCorreo(array $a, $destino, $asunto, $texto) {
        $destino = trim((string)$destino);
        $modo = self::modoCorreo();
        $omitir = null;
        if ($destino === '') $omitir = 'sin correo registrado';
        elseif (!filter_var($destino, FILTER_VALIDATE_EMAIL)) $omitir = 'dirección inválida';
        elseif ($modo === '') $omitir = 'envío apagado (AVISOS_CORREO)';
        elseif ($modo === 'todos' && preg_match('/[@.](example(\.(com|net|org))?|test|invalid|localhost)$/i', $destino)) $omitir = 'dirección de ejemplo';
        $this->valor($this->datos, 'encolar', [$a['codigo'], $destino, $asunto, $texto, $omitir]);
    }

    /** Devuelve '' si se envió, o el motivo. */
    private function enviar(array $c, $remitente) {
        $modo = self::modoCorreo();
        if ($modo === '') return 'envío apagado (AVISOS_CORREO)';
        if ($modo === 'todos') return Correo::enviar($c['destino'], $c['asunto'], $c['texto'], $remitente);
        return Correo::enviar($modo, "[Prueba] {$c['asunto']}", "Correo de prueba. Destinatario real: {$c['destino']}\n\n{$c['texto']}", $remitente);
    }

    /** Correos de los usuarios activos con alguno de los roles que además pueden ver el módulo. */
    private function personal(array $a) {
        $correos = [];
        foreach ($this->ejecutar($this->config, 'usuarios', ['tenant_id' => $this->tenantId])->fetchAll(PDO::FETCH_ASSOC) as $u) {
            if ($this->puedeVer($a, $u['id'], $u['rol'])) $correos[] = $u['email'];
        }
        return array_unique($correos);
    }

    /** Sigue la ruta (por ejemplo cita, mascota, dueño) hasta el registro que tiene el correo. */
    private function correoCliente(array $cliente, array $fila) {
        foreach ($cliente['ruta'] as list($campo, $tabla)) {
            if (empty($fila[$campo])) return '';
            $fila = json_decode((string)$this->valor($this->datos, 'registro', [$tabla, '[]', $fila[$campo]]), true) ?: [];
        }
        return $fila[$cliente['campo']] ?? '';
    }

    // ----- Campana -----

    /** Avisos abiertos que le corresponden al usuario, con sus primeros registros. */
    public function campana($usuarioId) {
        $lista = array_column($this->visibles($usuarioId), null, 'codigo');
        if (!$lista) return [];
        $salida = [];
        $abiertos = array_column(json_decode($this->valor($this->datos, 'campana', [json_encode(array_keys($lista)), $usuarioId]), true), null, 'codigo');
        foreach ($lista as $codigo => $a) {
            if (!isset($abiertos[$codigo])) continue;
            $registros = [];
            foreach ($abiertos[$codigo]['ids'] as $id) {
                $fila = $this->registro($a, $id);
                if ($fila) $registros[] = ['id' => $id, 'texto' => $this->resumen($a, $fila)];
            }
            $salida[] = ['titulo' => $a['titulo'], 'icono' => $a['icono'] ?? 'bi bi-bell', 'modulo' => $a['modulo'], 'registros' => $registros]
                + $abiertos[$codigo];
        }
        return $salida;
    }

    /** Registros abiertos de un aviso, o null si no existe o el usuario no lo recibe. */
    public function ids($codigo, $modulo, $usuarioId) {
        foreach ($this->visibles($usuarioId) as $a) {
            if ($a['codigo'] === $codigo && $a['modulo'] === $modulo) {
                return $this->ejecutar($this->datos, 'ids', [$codigo])->fetchAll(PDO::FETCH_COLUMN);
            }
        }
        return null;
    }

    public function visto($usuarioId, $hasta) {
        if ($this->definicion) $this->valor($this->datos, 'visto', [$usuarioId, $hasta]);
    }

    private function visibles($usuarioId) {
        $stmt = $this->config->prepare(SQLQueries::panel()['rol']);
        $stmt->execute(['usuario_id' => $usuarioId, 'tenant_id' => $this->tenantId]);
        $rol = (string)$stmt->fetchColumn();
        return array_filter($this->definicion['lista'] ?? [], function ($a) use ($usuarioId, $rol) { return $this->puedeVer($a, $usuarioId, $rol); });
    }

    private function puedeVer(array $a, $usuarioId, $rol) {
        if (!in_array($rol, $a['para']['roles'] ?? [], true)) return false;
        $this->permisos = $this->permisos ?? new Permisos();
        return $this->permisos->verificarPermiso($usuarioId, $a['modulo'], 'ver', $this->tenantId)
            && !Diseno::usa($a, Diseno::noDisponibles($this->config, $this->tenantId, $a['modulo'], $usuarioId));
    }

    // ----- Textos -----

    /** El registro con el nombre de cada select de otro módulo en "<campo>__texto". */
    private function registro(array $a, $id) {
        $ref = [];
        foreach ($a['campos'] as $nombre => $c) {
            if (isset($c['tabla'])) $ref[] = ['campo' => $nombre, 'tabla' => $c['tabla'], 'mostrar' => $c['mostrar'], 'como' => $nombre . '__texto'];
        }
        return json_decode((string)$this->valor($this->datos, 'registro', [$a['modulo'], json_encode($ref), $id]), true) ?: [];
    }

    /** "Luna · Veterinario: Ana Soto · Fecha: 23-12-2026 10:15" */
    private function resumen(array $a, array $fila) {
        $partes = [];
        foreach ($a['mostrar'] as $i => $nombre) {
            $c = $a['campos'][$nombre];
            $partes[] = ($i ? "{$c['etiqueta']}: " : '') . $this->texto($c, $nombre, $fila);
        }
        return implode(' · ', $partes);
    }

    private function texto(array $c, $nombre, array $fila) {
        $v = $fila[isset($c['tabla']) ? $nombre . '__texto' : $nombre] ?? null;
        if ($v === null || $v === '') return 'sin dato';
        switch ($c['tipo']) {
            case 'checkbox': return $v ? 'Sí' : 'No';
            case 'date': return (new DateTimeImmutable($v))->format('d-m-Y');
            case 'datetime': return (new DateTimeImmutable($v))->format('d-m-Y H:i');
            case 'number': return number_format((float)$v, floor((float)$v) == (float)$v ? 0 : 2, ',', '.');
        }
        return trim(preg_replace('/\s+/', ' ', isset($c['opciones'][$v]) ? $c['opciones'][$v] : (string)$v));
    }

    // ----- Base de datos -----

    private function ejecutar(PDO $db, $consulta, array $parametros = []) {
        $stmt = $db->prepare(SQLQueries::avisos()[$consulta]);
        $stmt->execute($parametros);
        return $stmt;
    }

    private function valor(PDO $db, $consulta, array $parametros = []) {
        return $this->ejecutar($db, $consulta, $parametros)->fetchColumn();
    }

    private function filas($consulta) {
        return $this->ejecutar($this->datos, $consulta)->fetchAll(PDO::FETCH_ASSOC);
    }
}
