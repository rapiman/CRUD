<?php
/**
 * Panel de inicio: indicadores, gráficos y mapa definidos en "panel" del JSON del tenant.
 * La definición se guarda en cfg_sistema (clave panel.definicion) y los cálculos los hacen los SP de
 * herramientas/sql/sp_panel.sql.
 *
 * Cada bloque se muestra solo a quien puede ver su módulo y los campos que usa y, si el bloque indica "roles", solo a esos roles.
 */
require_once __DIR__ . '/SQLQueries.php';
require_once __DIR__ . '/Permisos.php';
require_once __DIR__ . '/Diseno.php';

class Panel {
    const PERIODOS = ['hoy', 'semana', 'mes', 'anio', 'ultimos_7', 'ultimos_30', 'ultimos_365', 'manana', 'proximos_7'];
    const PERIODOS_GRAFICO = ['ultimos_7', 'ultimos_30', 'ultimos_365']; // los que se eligen en la pantalla

    private $config;
    private $datos;
    private $tenantId;
    private $usuarioId;
    private $definicion;
    private $rol = null;
    private $permitidos = [];
    private $noDisponibles = [];

    public function __construct(PDO $config, PDO $datos, $tenantId, $usuarioId) {
        $this->config = $config;
        $this->datos = $datos;
        $this->tenantId = $tenantId;
        $this->usuarioId = $usuarioId;
        $stmt = $config->prepare(SQLQueries::panel()['definicion']);
        $stmt->execute(['tenant_id' => $tenantId]);
        $this->definicion = json_decode((string)$stmt->fetchColumn(), true) ?: [];
    }

    /** Todo lo que puede ver el usuario, ya calculado. */
    public function calcular($periodo) {
        $periodo = $this->periodoGrafico($periodo);
        $salida = ['titulo' => $this->definicion['titulo'] ?? 'Inicio', 'periodo' => $periodo,
            'indicadores' => [], 'graficos' => [], 'mapa' => null];
        foreach (['indicadores', 'graficos'] as $tipo) {
            foreach ($this->definicion[$tipo] ?? [] as $i => $bloque) {
                if (!$this->puedeVer($bloque)) continue;
                $salida[$tipo][] = $this->bloque("$tipo.$i", $bloque, function () use ($tipo, $bloque, $periodo) {
                    $def = $this->resolver($bloque, $periodo);
                    $filas = $this->consultar('calcular', $def);
                    return $tipo === 'indicadores' ? ['valor' => $filas[0]['valor']]
                        : ['datos' => $this->completar($def, $filas), 'por' => $def['por'] ?? null,
                           'usaPeriodo' => isset($def['desde']) && empty($bloque['periodo'])];
                });
            }
        }
        $mapa = $this->definicion['mapa'] ?? null;
        if ($mapa && $this->puedeVer($mapa)) {
            $salida['mapa'] = $this->bloque('mapa', $mapa, function () use ($mapa) {
                return $this->consultar('mapa', $this->resolver($mapa)) + ['leyenda' => $mapa['leyenda'] ?? null];
            });
        }
        return $salida;
    }

    /** ids del módulo que cuenta un bloque (o uno de sus grupos), o null si no existe o el usuario no lo puede ver. */
    public function ids($id, $modulo, $periodo, $grupo) {
        list($tipo, $i) = explode('.', $id, 2) + [1 => null];
        $bloque = $tipo === 'mapa' ? ($this->definicion['mapa'] ?? null) : ($this->definicion[$tipo][$i] ?? null);
        if (!in_array($tipo, ['indicadores', 'graficos', 'mapa'], true) || !is_array($bloque)
            || $bloque['modulo'] !== $modulo || !$this->puedeVer($bloque)) {
            return null;
        }
        $def = $this->resolver($bloque, $this->periodoGrafico($periodo));
        if ($tipo === 'mapa') {
            $def['filtro'][] = [$bloque['campo'], 'vacio']; // el mapa enlaza a los que faltan por ubicar
        } elseif ($grupo !== null && isset($def['agrupar'])) {
            $def['grupo'] = $grupo === '' ? null : $grupo;
        }
        $stmt = $this->datos->prepare(SQLQueries::panel()['ids']);
        $stmt->execute([json_encode($def)]);
        return array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
    }

    private function periodoGrafico($periodo) {
        return in_array($periodo, self::PERIODOS_GRAFICO, true) ? $periodo : ($this->definicion['periodo'] ?? 'ultimos_30');
    }

    /** Un bloque con error se informa y no impide ver los demás. */
    private function bloque($id, array $bloque, callable $calculo) {
        $comun = ['id' => $id] + array_intersect_key($bloque,
            array_flip(['titulo', 'icono', 'modulo', 'tipo', 'formato', 'alerta', 'mostrar']));
        try {
            return $comun + $calculo();
        } catch (Throwable $e) {
            error_log("Panel, tenant {$this->tenantId}, $id: " . $e->getMessage());
            return $comun + ['error' => 'No se pudo calcular'];
        }
    }

    private function puedeVer(array $bloque) {
        if (isset($bloque['roles']) && !in_array($this->rol(), $bloque['roles'], true)) return false;
        $modulo = $bloque['modulo'];
        if (!isset($this->permitidos[$modulo])) {
            $this->permitidos[$modulo] = (new Permisos())->verificarPermiso($this->usuarioId, $modulo, 'ver', $this->tenantId);
        }
        if (!$this->permitidos[$modulo]) return false;
        $this->noDisponibles[$modulo] = $this->noDisponibles[$modulo] ?? Diseno::noDisponibles($this->config, $this->tenantId, $modulo, $this->usuarioId);
        return !Diseno::usa($bloque, $this->noDisponibles[$modulo]);
    }

    private function rol() {
        if ($this->rol === null) {
            $stmt = $this->config->prepare(SQLQueries::panel()['rol']);
            $stmt->execute(['usuario_id' => $this->usuarioId, 'tenant_id' => $this->tenantId]);
            $this->rol = (string)$stmt->fetchColumn();
        }
        return $this->rol;
    }

    /** Pasa el período a fechas. Los gráficos sin período propio usan el elegido en la pantalla. */
    private function resolver(array $bloque, $periodoGrafico = null) {
        $def = $bloque;
        $periodo = $bloque['periodo'] ?? (isset($bloque['tipo']) ? $periodoGrafico : null);
        if (isset($bloque['campoFecha']) && $periodo) {
            // La base puede estar en otra zona horaria, así que "hoy" se calcula aquí
            $hoy = new DateTimeImmutable('today', new DateTimeZone($this->definicion['zonaHoraria'] ?? 'America/Santiago'));
            list($desde, $hasta) = self::fechas($periodo, $hoy);
            $def['desde'] = $desde->format('Y-m-d');
            $def['hasta'] = $hasta->format('Y-m-d');
            if (($bloque['agrupar'] ?? null) === $bloque['campoFecha']) {
                $def['por'] = $desde->diff($hasta)->days > 62 ? 'month' : 'day';
            }
        }
        return $def;
    }

    /** Primer y último día de un período. */
    public static function fechas($periodo, DateTimeImmutable $hoy) {
        switch ($periodo) {
            case 'hoy': return [$hoy, $hoy];
            case 'semana': return [$hoy->modify('monday this week'), $hoy->modify('sunday this week')];
            case 'mes': return [$hoy->modify('first day of this month'), $hoy->modify('last day of this month')];
            case 'anio': return [$hoy->modify('first day of january this year'), $hoy->modify('last day of december this year')];
            case 'ultimos_7': return [$hoy->modify('-6 days'), $hoy];
            case 'ultimos_30': return [$hoy->modify('-29 days'), $hoy];
            case 'ultimos_365': return [$hoy->modify('first day of this month')->modify('-11 months'), $hoy];
            case 'manana': return [$hoy->modify('+1 day'), $hoy->modify('+1 day')];
            case 'proximos_7': return [$hoy, $hoy->modify('+6 days')];
        }
        throw new Exception("Período desconocido: $periodo");
    }

    /** Agrega con cero los días, meses u opciones sin registros, para que no parezca que faltan. */
    private function completar(array $def, array $filas) {
        if (isset($def['por'])) {
            $claves = [];
            $paso = $def['por'] === 'month' ? '+1 month' : '+1 day';
            for ($d = new DateTimeImmutable($def['desde']); $d->format('Y-m-d') <= $def['hasta']; $d = $d->modify($paso)) {
                $claves[$d->format('Y-m-d')] = $d->format('Y-m-d');
            }
        } elseif (isset($def['opciones'])) {
            $claves = $def['opciones'];
        } else {
            return $filas;
        }
        $porClave = array_column($filas, null, 'clave');
        $salida = [];
        foreach ($claves as $clave => $etiqueta) {
            $salida[] = ['clave' => (string)$clave, 'etiqueta' => $etiqueta, 'valor' => $porClave[$clave]['valor'] ?? 0];
        }
        // Valores que ya no están entre las opciones, o vacíos
        foreach ($filas as $f) {
            if (!isset($claves[$f['clave'] ?? ''])) $salida[] = $f;
        }
        return $salida;
    }

    private function consultar($sp, array $def) {
        $stmt = $this->datos->prepare(SQLQueries::panel()[$sp]);
        $stmt->execute([json_encode($def, JSON_UNESCAPED_UNICODE)]);
        return json_decode($stmt->fetchColumn(), true);
    }
}
