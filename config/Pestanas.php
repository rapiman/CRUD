<?php
require_once __DIR__ . '/Modulos.php';

/**
 * Agregar y quitar pestañas del registro, y pasar campos de una a otra, desde el diseñador (api/diseno.php). Valen para todos los roles.
 * Se guardan en la ficha del módulo (cfg_sistema, sistema.fichas). El nombre que ve cada quien, el orden, si se muestran y sus columnas
 * son parte del diseño (config/Diseno.php). Se llama con una transacción abierta.
 */
class Pestanas {
    private $config;
    private $tenantId;
    private $codigo;
    private $sistema;
    private $fichas;

    /** $sistema: la configuración sin diseño (Diseno::sinDiseno). */
    public function __construct(PDO $config, $tenantId, $codigo, array $sistema) {
        if (!isset($sistema['sistema']['fichas'])) throw new InvalidArgumentException('Este tenant no usa pestañas');
        $this->config = $config;
        $this->tenantId = $tenantId;
        $this->codigo = $codigo;
        $this->sistema = $sistema;
        $this->fichas = json_decode($sistema['sistema']['fichas'], true) ?: [];
    }

    /** $p: nombre y, si muestra registros de otro módulo, otro (su código) y por (el campo suyo que apunta a este). Devuelve la clave. */
    public function agregar(array $p) {
        $nombre = $this->nombreLibre($p['nombre'] ?? null);
        if (!isset($p['otro'])) {
            $this->poner(['nombre' => $nombre, 'campos' => []]);
            return $nombre;
        }
        $campos = is_string($p['otro']) ? array_column($this->sistema['modulos'][$p['otro']]['columnasFormulario'] ?? [], null, 'name') : [];
        $por = $campos[is_string($p['por'] ?? null) ? $p['por'] : ''] ?? null;
        if (!$por || $por['type'] !== 'select' || ($por['options']['modulo'] ?? null) !== $this->codigo) throw new InvalidArgumentException('Ese módulo no tiene una lista que apunte a este');
        foreach ($this->propias() as $x) {
            if (($x['modulo'] ?? null) === $p['otro'] && $x['por'] === $p['por']) throw new InvalidArgumentException("Ya está en la pestaña {$x['nombre']}");
        }
        $this->poner(['nombre' => $nombre, 'modulo' => $p['otro'], 'por' => $p['por'], 'columna' => Diseno::columnaDe($por)]);
        return $nombre;
    }

    /**
     * Crea un módulo que depende de este, con el campo que lo enlaza ya puesto y obligatorio, y lo agrega como pestaña.
     * $m: nombre, singular, genero e icono, como en Modulos::crear. Queda en el mismo grupo del menú. Devuelve [clave de la pestaña, código].
     */
    public function crearDependiente(PDO $datos, array $m) {
        $nombre = $this->nombreLibre($m['nombre'] ?? null);
        $modulos = new Modulos($this->config, $datos, $this->tenantId, $this->sistema);
        $stmt = $this->config->prepare(SQLQueries::modulos_del_menu()['grupo_de']);
        $stmt->execute(['tenant_id' => $this->tenantId, 'codigo' => $this->codigo]);
        $grupo = $stmt->fetchColumn() ?: ($modulos->grupos()[0]['codigo'] ?? null);
        $codigo = $modulos->crear(['grupo' => $grupo, 'grupoNuevo' => null] + $m);

        $this->sistema = Diseno::sinDiseno($this->config, $this->tenantId);
        $por = (new Campos($this->config, $datos, $this->tenantId, $codigo, $this->sistema))->agregar(['nombre' => $this->sistema['modulos'][$this->codigo]['singular'],
            'tipo' => 'select', 'relacion' => $this->codigo, 'enListado' => true]);
        $disenos = Diseno::guardados($this->config, $this->tenantId);
        $disenos[$codigo] = ['version' => 1, 'todos' => ['campos' => [$por => ['estado' => 'obligatorio']]]];
        Diseno::escribir($this->config, $this->tenantId, $disenos);

        $this->sistema = Diseno::sinDiseno($this->config, $this->tenantId);
        return [$this->agregar(['nombre' => $nombre, 'otro' => $codigo, 'por' => $por]), $codigo];
    }

    /** Sus campos vuelven a Registro; los registros del otro módulo no se tocan. */
    public function quitar($clave) {
        $quedan = array_values(array_filter($this->propias(), function ($p) use ($clave) { return $p['nombre'] !== $clave; }));
        $quitada = array_column($this->propias(), null, 'nombre')[is_string($clave) ? $clave : ''] ?? null;
        if (!$quitada || !empty($quitada['archivos'])) throw new InvalidArgumentException('Esa pestaña no se puede quitar, pero se puede ocultar');
        $this->fichas[$this->codigo]['pestanas'] = $quedan;
        $this->guardar();
        $disenos = Diseno::guardados($this->config, $this->tenantId);
        if (isset($disenos[$this->codigo])) {
            $disenos[$this->codigo] = Diseno::sinPestana($disenos[$this->codigo], $clave);
            Diseno::escribir($this->config, $this->tenantId, $disenos);
        }
    }

    /** Pasa un campo a otra pestaña que tenga campos, o a Registro. */
    public function mover($campo, $clave) {
        if (!in_array($campo, array_column($this->sistema['modulos'][$this->codigo]['columnasFormulario'], 'name'), true)) throw new InvalidArgumentException('Ese campo ya no existe. Hay que abrir el diseño de nuevo');
        $esta = $clave === 'Registro';
        $pestanas = $this->propias();
        foreach ($pestanas as &$p) {
            if (!isset($p['campos'])) continue;
            $p['campos'] = array_values(array_diff($p['campos'], [$campo]));
            if ($p['nombre'] === $clave) {
                $p['campos'][] = $campo;
                $esta = true;
            }
        }
        unset($p);
        if (!$esta) throw new InvalidArgumentException('Esa pestaña no lleva campos');
        $this->fichas[$this->codigo]['pestanas'] = $pestanas;
        $this->guardar();
    }

    private function propias() { return $this->fichas[$this->codigo]['pestanas'] ?? []; }

    private function poner(array $p) {
        $this->fichas[$this->codigo]['pestanas'] = array_merge($this->propias(), [$p]);
        $this->guardar();
    }

    private function nombreLibre($texto) {
        $nombre = Diseno::nombreValido($texto, 'El nombre de la pestaña');
        if (!preg_match('/\pL/u', $nombre)) throw new InvalidArgumentException('El nombre de la pestaña debe tener alguna letra');
        $usados = ['Listado', 'Registro', 'Estados', 'Historial'];
        foreach (Diseno::pantalla($this->sistema['modulos'][$this->codigo], Diseno::guardados($this->config, $this->tenantId)[$this->codigo] ?? [], null)['pestanas'] as $p) array_push($usados, $p['clave'], $p['nombre']);
        if (in_array(mb_strtolower($nombre), array_map('mb_strtolower', $usados), true)) throw new InvalidArgumentException("Ya hay una pestaña que se llama $nombre");
        return $nombre;
    }

    private function guardar() {
        $this->config->prepare(SQLQueries::campos()['guardar_fichas'])->execute(['tenant_id' => $this->tenantId, 'valor' => json_encode((object)$this->fichas, JSON_UNESCAPED_UNICODE)]);
    }
}
