<?php
ini_set('display_errors', '0');
ini_set('display_startup_errors', '0');
error_reporting(E_ALL);
header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, POST, PUT, DELETE, OPTIONS, PATCH');
header('Access-Control-Allow-Headers: Content-Type, Authorization, X-Tenant-Code, X-Session-Token');

include_once '../config/TenantConnectionManager.php';
include_once '../config/SQLQueries.php';
include_once '../config/CrudGenerico.php';
include_once '../config/ConConsultas.php';
include_once '../config/Permisos.php';
include_once '../config/Sesion.php';
include_once '../config/Panel.php';
include_once '../config/Avisos.php';
include_once '../config/ExportarExcel.php';
include_once '../config/Filtros.php';
include_once '../config/Auditoria.php';
include_once '../config/Importar.php';
Errores::alDetenerse();

// Mapeo de métodos HTTP a acciones de permisos
$MAPEO_ACCIONES = [
    'GET' => 'ver',
    'POST' => 'crear',
    'PUT' => 'editar',
    'DELETE' => 'eliminar',
    'PATCH' => 'editar'
];

// cfg: Obtener tenant desde header o query param (sin fallback)
$tenant_code = $_SERVER['HTTP_X_TENANT_CODE'] ?? $_GET['tenant'] ?? null;

// cfg: Validar que se haya especificado un tenant
if (!$tenant_code) {
    http_response_code(400);
    echo json_encode([
        'success' => false,
        'error' => 'TENANT_REQUERIDO',
        'message' => 'Falta el código del tenant',
        'detalle' => 'Esta API requiere que especifiques qué tenant (organización) estás consultando.',
        'solucion' => [
            'Agrega el parámetro en la URL: ?tenant=CODIGO',
            'O incluye el header: X-Tenant-Code: CODIGO',
            'Ejemplos válidos:',
            '  • /api/crud.php?module=products&tenant=DEMO',
            '  • /api/crud.php?module=productos&tenant=DEMO'
        ],
        'timestamp' => date('c')
    ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
    exit;
}

// Usuario de la sesión. 2026-12-21: sale del token de sesión (X-Session-Token),
// ya no del usuario_id que mandaba el navegador.
function obtenerUsuarioActual($configDb, $tenant_id) {
    $sesion = Sesion::validar($configDb, $tenant_id);
    return $sesion ? ['id' => $sesion['usuario_id']] : null;
}

// Función para verificar permisos antes de ejecutar acción
function verificarPermisoAccion($metodo, $modulo, $configDb, $tenant_id) {
    global $MAPEO_ACCIONES;
    
    $usuario = obtenerUsuarioActual($configDb, $tenant_id);
    if (!$usuario) {
        Sesion::responderNoAutenticado();
    }
    
    $accion = $MAPEO_ACCIONES[$metodo] ?? 'ver';
    $permisos = new Permisos($configDb, $tenant_id);
    
    if (!$permisos->verificarPermiso($usuario['id'], $modulo, $accion, $tenant_id)) {
        http_response_code(403);
        echo json_encode([
            'success' => false,
            'message' => 'No tiene permisos para realizar esta acción',
            'detalle' => [
                'modulo' => $modulo,
                'accion' => $accion,
                'requerido' => "{$modulo}.{$accion}"
            ],
            'timestamp' => date('c')
        ]);
        exit;
    }
}

class ApiRouter {
    private $configDb;      // configuraciones_db
    private $dataDb;        // base del tenant
    private $tenantManager;
    private $tenant_id;
    private $queries;
    private $module;
    private $method;
    private $id;
    private $validModules;
    private $moduloConfig;
    private $generico = null;  // módulos que usan los SP genéricos (cfg_modulos.sp)

    public function __construct($tenantManager) {
        $this->tenantManager = $tenantManager;
        $this->configDb = $tenantManager->getConfigConnection();
        $this->dataDb = $tenantManager->getDataConnection();
        $this->tenant_id = $tenantManager->getTenantId();
        
        $this->queries = new SQLQueries();
        $this->module = isset($_GET['module']) ? $_GET['module'] : '';
        $this->method = $_SERVER['REQUEST_METHOD'];
        $this->id = isset($_GET['id']) ? (int)$_GET['id'] : null;
        
        $this->loadValidModules();
        $this->loadModuloConfig();
        // Sin un id numerado, el registro se nombra con el texto que entrega su listado (config/CrudGenerico.php)
        if ($this->conLlave($this->module)) $this->id = is_string($_GET['id'] ?? null) && $_GET['id'] !== '' ? $_GET['id'] : null;
    }

    private function conLlave($modulo) {
        return isset($this->moduloConfig[$modulo]['llave']);
    }

    private function loadValidModules() {
        // Cargar módulos desde configuraciones_db
        $config = Diseno::configuracion($this->configDb, $this->tenant_id);
        if (!$config) {
            throw new Exception('Error crítico: No se pudo cargar la configuración del sistema');
        }
        
        if (!isset($config['modulos']) || !is_array($config['modulos'])) {
            throw new Exception('Error crítico: Configuración de módulos inválida');
        }
        
        $this->validModules = array_keys($config['modulos']);
        $this->moduloConfig = $config['modulos'];
        
        if (empty($this->validModules)) {
            throw new Exception('Error crítico: No hay módulos configurados');
        }
    }

    private function loadModuloConfig() {
        if (empty($this->module) || !isset($this->moduloConfig[$this->module])) {
            return;
        }

        $moduleKey = str_replace('-', '_', $this->module);
        $queries = SQLQueries::modulos_config();
        
        $stmt = $this->configDb->prepare($queries['obtener_por_codigo']);
        $stmt->bindParam(':codigo', $moduleKey);
        $stmt->bindParam(':tenant_id', $this->tenant_id, PDO::PARAM_INT);
        $stmt->execute();
        $modulo = $stmt->fetch(PDO::FETCH_ASSOC);
        
        if ($modulo) {
            $queriesRelaciones = SQLQueries::modulo_relaciones_mm();
            $stmt = $this->configDb->prepare($queriesRelaciones['listar_por_modulo']);
            $stmt->bindParam(':modulo_id', $modulo['id'], PDO::PARAM_INT);
            $stmt->execute();
            $this->moduloConfig[$this->module]['relaciones_mm'] = $stmt->fetchAll(PDO::FETCH_ASSOC);

            $stmt = $this->configDb->prepare($queries['sp']);
            $stmt->execute(['modulo_id' => $modulo['id']]);
            $sp = $stmt->fetchColumn();
            if ($sp) {
                $this->generico = new CrudGenerico($this->dataDb, $moduleKey, $this->moduloConfig, json_decode($sp, true));
            }
        }
    }
    
    private function handleInlineUpdate() {
        if ($this->method !== 'PATCH') {
            $this->sendResponse(405, 'Método no permitido');
            return;
        }
        
        $input = json_decode(file_get_contents('php://input'), true);
        
        if (!isset($input['field']) || !isset($input['value'])) {
            $this->sendResponse(400, 'Campo y valor requeridos');
            return;
        }
        
        $field = $input['field'];
        $value = $input['value'];
        $isNumeric = $input['isNumeric'];
        
        $definido = array_column($this->moduloConfig[$this->module]['columnasFormulario'] ?? [], null, 'name')[$field] ?? null;
        $ajeno = isset(Diseno::clavesOcultas($this->moduloConfig[$this->module])[$field]) || ($definido && !Diseno::seEscribe($definido, false));
        if ($ajeno || $this->conLlave($this->module) || !$this->esEditableInline($this->module, $field)) {
            $this->sendResponse(403, "Campo '$field' no es editable inline");
            return;
        }
        
        try {
            $this->dataDb->beginTransaction();
            if (array_key_exists('previo', $input)) {
                $registro = $this->filaPropia(true);
                if ($registro && array_key_exists($field, $registro) && !Validar::igual($registro[$field], $input['previo'])) {
                    $this->dataDb->rollBack();
                    $this->sendResponse(409, 'Otra persona cambió ese dato mientras tanto. No se guardó nada', ['error' => 'REGISTRO_CAMBIADO']);
                    return;
                }
            }
            $queries = SQLQueries::inline_update();
            $stmt = $this->dataDb->prepare($queries['ejecutar']);
            
            $stmt->bindParam(':tabla', $this->module);
            $stmt->bindParam(':id', $this->id, PDO::PARAM_INT);
				$stmt->bindParam(':campo', $field);
            if (!$isNumeric)
				$stmt->bindParam(':valor', $value);
			else
				$stmt->bindParam(':valor', $value, PDO::PARAM_INT);
			
            
            
            $stmt->execute();
            $result = $stmt->fetch(PDO::FETCH_ASSOC);
            $this->dataDb->commit();
            if (isset($result['success'])) {
                $this->sendResponse(200, 'Campo actualizado correctamente', [
                    'field' => $field,
                    'value' => $value
                ]);
            } else {
                $this->sendResponse(404, 'Registro no encontrado, no se actualizó');
            }
            
        } catch (PDOException $e) {
            if ($this->dataDb->inTransaction()) $this->dataDb->rollBack();
            error_log("Error inline update: " . $e->getMessage());
            $this->responderErrorGuardado('Error actualizando campo: ', $e);
        }
    }

    private function esEditableInline($modulo, $campo) {
        try {
            $queries = SQLQueries::campos_editables();
            $stmt = $this->configDb->prepare($queries['validar_campo']);
            
            $moduleKey = str_replace('-', '_', $modulo);
            
            $stmt->bindValue(':tenant_id', $this->tenant_id, PDO::PARAM_INT);
            $stmt->bindParam(':modulo', $moduleKey);
            $stmt->bindParam(':campo', $campo);
            $stmt->execute();
            
            $result = $stmt->fetch(PDO::FETCH_ASSOC);
            return $result && $result['es_editable'];
            
        } catch (PDOException $e) {
            error_log("ERROR validando: " . $e->getMessage());
            return false;
        }
    }

    public function handleRequest() {
        if (empty($this->module)) {
            $this->sendResponse(400, 'Parámetro "module" requerido. Módulos disponibles: ' . implode(', ', $this->validModules));
            return;
        }
        
        // cfg: Rechazar usuarios y perfil_usuario (ahora están en api/usuarios.php)
        if ($this->module === 'usuarios' || $this->module === 'perfil_usuario') {
            $this->sendResponse(400, 'El módulo de usuarios ahora está en api/usuarios.php. Use ese endpoint en su lugar.');
            return;
        }
        
        if (!in_array($this->module, $this->validModules)) {
            $this->sendResponse(400, 'Módulo no válido. Módulos disponibles: ' . implode(', ', $this->validModules));
            return;
        }
        
        // VALIDAR PERMISOS (excepto OPTIONS)
        // Importar valida los suyos en handleImportar: el archivo puede crear, actualizar o ambas cosas
        $importa = isset($_GET['importar']) && ($this->method === 'POST' || ($this->method === 'GET' && $_GET['importar'] === 'plantilla'));
        if ($this->method !== 'OPTIONS' && !$importa) {
            verificarPermisoAccion($this->method, $this->module, $this->configDb, $this->tenant_id);
        }
        
        try {
            if (in_array($this->method, ['POST', 'PUT', 'PATCH', 'DELETE'], true)) {
                Auditoria::contexto($this->configDb, $this->dataDb, $this->tenant_id, obtenerUsuarioActual($this->configDb, $this->tenant_id)['id'] ?? null);
            }
            switch ($this->method) {
                case 'GET':
                    $this->handleGet();
                    break;
                case 'POST':
                    $this->handlePost();
                    break;
                case 'PUT':
                    $this->handlePut();
                    break;
                case 'DELETE':
                    $this->handleDelete();
                    break;
                case 'PATCH':
                    $this->handleInlineUpdate();
                    break;
                case 'OPTIONS':
                    $this->sendResponse(200, 'OK');
                    break;
                default:
                    $this->sendResponse(405, 'Método no permitido');
            }
        } catch (Throwable $e) {
            $this->sendResponse(500, 'Error: ' . Errores::mensaje($e));
        }
    }

    private function handleGet() {
        if (($_GET['importar'] ?? '') === 'plantilla') {
            $this->handleImportar();
            return;
        }
        if (isset($_GET['relation_1n']) && isset($_GET['parent_id'])) {
            $this->handleGetRelation1N();
            return;
        }
        if (isset($_GET['relation_mm']) && isset($_GET['parent_id'])) {
            $this->handleGetRelationMM();
            return;
        }
        
        // cfg: Soporte para obtener un registro específico por ID
        if (isset($_GET['action']) && $_GET['action'] === 'obtener' && isset($_GET['id'])) {
            $this->handleGetById();
            return;
        }
        
        $moduleKey = str_replace('-', '_', $this->module);
        $queriesModule = $this->getQueriesForModule($moduleKey);
        
        if (!$this->generico && (!$queriesModule || !isset($queriesModule['listar']))) {
            $this->sendResponse(400, 'Método listar no implementado para: ' . $this->module);
            return;
        }
        
        try {
            $listado = $this->generico ? $this->generico->listado() : $this->listadoConConsulta($queriesModule['listar']);

            // Listado abierto desde el panel de inicio o la campana: solo los registros de ese bloque o aviso
            if (isset($_GET['panel']) || isset($_GET['aviso'])) {
                $sesion = Sesion::requerir($this->configDb, $this->tenant_id);
                if (isset($_GET['aviso'])) {
                    $avisos = new Avisos($this->configDb, $this->dataDb, $this->tenant_id);
                    $ids = $avisos->ids((string)$_GET['aviso'], $moduleKey, $sesion['usuario_id']);
                } else {
                    $panel = new Panel($this->configDb, $this->dataDb, $this->tenant_id, $sesion['usuario_id']);
                    $ids = $panel->ids((string)$_GET['panel'], $moduleKey, $_GET['periodo'] ?? null, $_GET['grupo'] ?? null);
                }
                if ($ids === null) {
                    $this->sendResponse(403, 'Ese listado no está disponible');
                    return;
                }
                $listado->conIds($ids);
            }

            // Pestaña de la ficha: solo los registros que apuntan a otro, por ejemplo las citas de una mascota
            if (isset($_GET['relacion'])) {
                $campo = (string)$_GET['relacion'];
                $referencias = array_filter($this->moduloConfig[$this->module]['columnasFormulario'] ?? [], function ($c) use ($campo) {
                    return $c['name'] === $campo && $c['type'] === 'select' && !empty($c['options']['modulo']);
                });
                $deTexto = $referencias && $this->conLlave(reset($referencias)['options']['modulo']);
                $padre = $deTexto ? (is_string($_GET['relacion_id'] ?? null) ? $_GET['relacion_id'] : '') : filter_var($_GET['relacion_id'] ?? null, FILTER_VALIDATE_INT);
                if (!$referencias || ($deTexto ? $padre === '' : !$padre)) {
                    $this->sendResponse(400, 'Relación no válida');
                    return;
                }
                if ($listado->tiene($campo)) $listado->donde("{$listado->texto($campo)} = {$listado->valor((string)$padre)}");
                else $listado->ninguna();
            }

            // Vista de calendario: solo los registros de los días que se muestran ("hasta" no se incluye)
            if (isset($_GET['campoFecha'], $_GET['desde'], $_GET['hasta'])) {
                $campo = (string)$_GET['campoFecha'];
                if ($listado->tiene($campo)) {
                    $dia = "left({$listado->texto($campo)}, 10) COLLATE \"C\"";
                    $listado->donde("$dia >= {$listado->valor((string)$_GET['desde'])} AND $dia < {$listado->valor((string)$_GET['hasta'])}");
                } else $listado->ninguna();
            }

            // Filtros elegidos en la pantalla; "valores" pide lo que se puede elegir en un campo de tipo lista
            if (isset($_GET['filtro']) || isset($_GET['valores'])) {
                $campos = Filtros::campos($this->dataDb, $moduleKey, $this->moduloConfig[$this->module]);
                if (isset($_GET['valores'])) {
                    $campo = $campos[(string)$_GET['valores']] ?? null;
                    if (!$campo) $this->sendResponse(400, 'Ese campo no está en el listado');
                    else $this->sendResponse(200, 'Valores del campo', ['data' => Filtros::valores($listado, $campo)]);
                    return;
                }
                try {
                    $condiciones = Filtros::revisar(json_decode((string)$_GET['filtro'], true), $campos);
                    if (in_array('sql', array_column($condiciones, 1), true)) {
                        $usuario = Sesion::requerir($this->configDb, $this->tenant_id)['usuario_id'];
                        $avanzado = (new Permisos())->verificarPermiso($usuario, $this->module, 'avanzado', $this->tenant_id);
                        $quien = ['tenant_id' => $this->tenant_id, 'modulo' => $moduleKey, 'usuario_id' => $usuario];
                        if (!Filtros::permitido($condiciones, $this->configDb, $quien, $avanzado)) {
                            $this->sendResponse(403, 'No tiene permiso para escribir condiciones avanzadas');
                            return;
                        }
                    }
                    Filtros::aplicar($listado, $condiciones, $campos);
                } catch (InvalidArgumentException $e) {
                    $this->sendResponse(400, $e->getMessage());
                    return;
                }
            }

            $page = isset($_GET['page']) ? (int)$_GET['page'] : 1;
            $limit = max(1, (int)($_GET['limit'] ?? 10));
            $offset = isset($_GET['offset']) ? (int)$_GET['offset'] : 0;
            $search = isset($_GET['search']) ? trim($_GET['search']) : '';
            if ($search !== '') $listado->buscar($search);
            $listado->ordenar((string)($_GET['sort'] ?? 'id'), strtoupper((string)($_GET['order'] ?? '')) === 'DESC');

            // Mismo listado que en pantalla, con su búsqueda, filtro y orden, pero completo
            if (isset($_GET['exportar'])) {
                $sesion = Permisos::exigir($this->configDb, $this->tenant_id, $this->module, 'exportar');
                Auditoria::registrar($this->configDb, $this->dataDb, $this->tenant_id, $sesion['usuario_id'], ['accion' => 'exportar', 'modulo' => $moduleKey,
                    'detalle' => ['filas' => $listado->total(), 'busqueda' => $search, 'filtrado' => isset($_GET['filtro']) || isset($_GET['panel']) || isset($_GET['aviso'])]]);
                set_time_limit(120);
                if (!ExportarExcel::enviar($this->moduloConfig[$this->module], function () use ($listado) { return $listado->filas(); }, $_GET['columnas'] ?? null)) {
                    $this->sendResponse(400, 'No hay columnas para exportar');
                }
                return;
            }

            $total = $listado->total();
            if ($offset > 0) {
                $page = floor($offset / $limit) + 1;
            }

            $this->sendResponse(200, 'Datos obtenidos', [
                'data' => $this->completarUsuarios($listado->pagina($offset, $limit)),
                'total' => $total,
                'page' => $page,
                'limit' => $limit,
                'totalPages' => ceil($total / $limit)
            ]);
            
        } catch (PDOException $e) {
            error_log("Error en handleGet: " . $e->getMessage());
            $this->sendResponse(500, 'Error al obtener datos: ' . Errores::mensaje($e));
        }
    }

    // cfg: Método para obtener un registro específico por ID
    private function handleGetById() {
        $moduleKey = str_replace('-', '_', $this->module);
        $queriesModule = $this->getQueriesForModule($moduleKey);
        
        try {
            $version = ['version' => $this->version()]; // antes de leer: un cambio en el medio se nota al guardar
            // Verificar si existe el método 'obtener' en las queries del módulo
            if ($this->generico) {
                $data = $this->generico->obtener($this->id);
                if ($data) {
                    $this->sendResponse(200, 'Registro obtenido', ['data' => $data] + $version);
                } else {
                    $this->sendResponse(404, 'Registro no encontrado');
                }
            } elseif ($queriesModule && isset($queriesModule['obtener'])) {
                $query = $queriesModule['obtener'];
                
                $stmt = $this->dataDb->prepare($query);
                $stmt->bindParam(':id', $this->id, PDO::PARAM_INT);
                $stmt->execute();
                $data = $stmt->fetch(PDO::FETCH_ASSOC);
                
                if ($data) {
                    $data = $this->sinOcultos([$data])[0];
                    $this->sendResponse(200, 'Registro obtenido', [
                        'data' => $data
                    ] + $version);
                } else {
                    $this->sendResponse(404, 'Registro no encontrado');
                }
            } else {
                // Fallback: usar listar y filtrar por ID
                if (!$queriesModule || !isset($queriesModule['listar'])) {
                    $this->sendResponse(400, 'Método obtener no implementado para: ' . $this->module);
                    return;
                }
                
                $query = $queriesModule['listar'];
                
                $stmt = $this->dataDb->prepare($query);
                $stmt->execute();
                $allData = $this->sinOcultos($this->completarUsuarios($stmt->fetchAll(PDO::FETCH_ASSOC)));
                
                // Buscar el registro por ID
                $data = null;
                foreach ($allData as $row) {
                    if (isset($row['id']) && $row['id'] == $this->id) {
                        $data = $row;
                        break;
                    }
                }
                
                if ($data) {
                    $this->sendResponse(200, 'Registro obtenido', [
                        'data' => $data
                    ] + $version);
                } else {
                    $this->sendResponse(404, 'Registro no encontrado');
                }
            }
            
        } catch (PDOException $e) {
            error_log("Error en handleGetById: " . $e->getMessage());
            $this->sendResponse(500, 'Error al obtener registro: ' . Errores::mensaje($e));
        }
    }

    /** El de un módulo con su consulta en SQLQueries.php. */
    private function listadoConConsulta($consulta) {
        $listado = Listado::deConsulta($this->dataDb, $consulta, false);
        $columnas = array_column($this->moduloConfig[$this->module]['columnasTablas'] ?? [], 'field');
        if (in_array('usuario_nombre', $columnas, true) && $listado->tiene('usuario_id')) $listado->traducir('usuario_nombre', 'usuario_id', $this->nombresUsuarios());
        return $listado->visibles(function ($f) { return $this->sinOcultos([$f])[0]; });
    }

    private function nombresUsuarios() {
        $stmt = $this->configDb->prepare(SQLQueries::usuarios()['nombres']);
        $stmt->execute(['tenant_id' => $this->tenant_id]);
        return $stmt->fetchAll(PDO::FETCH_KEY_PAIR);
    }

    /** Los usuarios están en configuraciones_db: usuario_nombre se completa aquí y no en el SP. */
    private function completarUsuarios(array $filas) {
        $columnas = array_column($this->moduloConfig[$this->module]['columnasTablas'] ?? [], 'field');
        if (!$filas || !in_array('usuario_nombre', $columnas, true) || !array_key_exists('usuario_id', $filas[0])) {
            return $filas;
        }
        $nombres = $this->nombresUsuarios();
        foreach ($filas as &$fila) {
            $fila['usuario_nombre'] = $nombres[$fila['usuario_id']] ?? null;
        }
        return $filas;
    }

    /** El registro tal como está en su tabla, o null. Con $bloquear nadie más lo cambia hasta terminar la transacción. */
    private function filaPropia($bloquear = false) {
        $tabla = str_replace('-', '_', $this->module);
        if ($this->conLlave($this->module)) {
            if ($bloquear) $this->dataDb->prepare('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))')->execute(["$tabla/{$this->id}"]);
            return $this->generico->obtener($this->id);
        }
        $stmt = $this->dataDb->prepare("SELECT 1 FROM pg_class c JOIN pg_attribute a ON a.attrelid = c.oid WHERE c.oid = to_regclass(quote_ident(?)) AND relkind IN ('r', 'p') AND attname = 'id' AND NOT attisdropped");
        $stmt->execute([$tabla]);
        if (!$stmt->fetchColumn()) return null;
        $stmt = $this->dataDb->prepare("SELECT to_jsonb(t) FROM \"$tabla\" t WHERE id = ?" . ($bloquear ? ' FOR UPDATE' : ''));
        $stmt->execute([$this->id]);
        $fila = $stmt->fetchColumn();
        return $fila ? json_decode($fila, true) : null;
    }

    /** Resume lo que muestra el formulario del registro, con sus filas: si cambia, otra persona lo guardó. Null si el módulo no permite saberlo. */
    private function version($bloquear = false) {
        $registro = $this->filaPropia($bloquear);
        if (!$registro) return null;
        $partes = [];
        foreach ($this->moduloConfig[$this->module]['columnasFormulario'] ?? [] as $c) {
            $nombre = $c['name'];
            if ($c['type'] === 'relation-mm') {
                $partes[$nombre] = $this->relacionadosMM($nombre, $this->id);
            } elseif ($c['type'] === 'relation-1n') {
                $stmt = $this->configDb->prepare(SQLQueries::relaciones_1n()['obtener_config']);
                $stmt->execute(['tenant_id' => $this->tenant_id, 'modulo_padre' => $this->module, 'campo_formulario' => $nombre]);
                if (!$r = $stmt->fetch(PDO::FETCH_ASSOC)) continue;
                // Las filas se guardan todas de nuevo, así que su id cambia aunque digan lo mismo
                $stmt = $this->dataDb->prepare("SELECT to_jsonb(t) - '{id,created_at,updated_at}'::text[] FROM {$r['tabla_hija']} t WHERE {$r['campo_fk']} = ? ORDER BY {$r['order_by']}");
                $stmt->execute([$this->id]);
                $partes[$nombre] = $stmt->fetchAll(PDO::FETCH_COLUMN);
            } elseif (array_key_exists($nombre, $registro)) {
                $partes[$nombre] = $registro[$nombre];
            }
        }
        return md5(json_encode($partes));
    }

    /** Dentro de la transacción: true si otra persona guardó el registro desde que se abrió, y ya se respondió. Quien no manda la versión, como la API, no se revisa. */
    private function cambiado() {
        $abierta = $_GET['version'] ?? '';
        if (!is_string($abierta) || $abierta === '') return false;
        $actual = $this->version(true);
        if ($actual === null || $actual === $abierta) return false;
        $this->dataDb->rollBack();
        $this->sendResponse(409, 'Otra persona cambió este registro mientras estaba abierto. No se guardó nada', ['error' => 'REGISTRO_CAMBIADO', 'version' => $actual]);
        return true;
    }

    /** Dentro de la transacción: true si este formulario ya se guardó en un intento anterior, y ya se respondió (herramientas/sql/sis_envios.sql). */
    private function repetido(array $datos) {
        $clave = $_GET['envio'] ?? '';
        if (!is_string($clave) || !preg_match('/^[a-f0-9]{32}$/D', $clave) || !$this->dataDb->query("SELECT to_regclass('sis_envios')")->fetchColumn()) return false;
        $this->dataDb->exec("DELETE FROM sis_envios WHERE creado < now() - interval '2 days'");
        $stmt = $this->dataDb->prepare('INSERT INTO sis_envios (clave, modulo, contenido) VALUES (?, ?, ?) ON CONFLICT DO NOTHING');
        $stmt->execute([$clave, $this->module, md5(json_encode($datos))]); // si el otro intento va en camino, espera a que termine
        if ($stmt->rowCount()) return false;
        $stmt = $this->dataDb->prepare('SELECT registro, contenido = ? AS igual FROM sis_envios WHERE clave = ? AND modulo = ?');
        $stmt->execute([md5(json_encode($datos)), $clave, $this->module]);
        $antes = $stmt->fetch(PDO::FETCH_ASSOC);
        $this->dataDb->rollBack();
        if (!$antes) $this->sendResponse(400, 'Envío no válido');
        elseif ($antes['igual']) $this->sendResponse(201, ucfirst($this->module) . ' creado exitosamente', ['id' => $this->conLlave($this->module) ? $antes['registro'] : (int)$antes['registro']]);
        else $this->sendResponse(409, "El intento anterior sí se guardó, con el número {$antes['registro']}", ['error' => 'YA_GUARDADO', 'id' => $antes['registro']]);
        return true;
    }

    private function anotarEnvio($id) {
        if (!preg_match('/^[a-f0-9]{32}$/D', is_string($_GET['envio'] ?? null) ? $_GET['envio'] : '') || !$this->dataDb->query("SELECT to_regclass('sis_envios')")->fetchColumn()) return;
        $this->dataDb->prepare('UPDATE sis_envios SET registro = ? WHERE clave = ?')->execute([$id, $_GET['envio']]);
    }

    /** Crea o actualiza con los SP genéricos; el registro y sus relaciones se guardan juntos o no se guarda nada. */
    private function guardarGenerico(array $data) {
        try {
            $this->dataDb->beginTransaction();
            if ($this->method === 'PUT' ? $this->cambiado() : $this->repetido($data)) return;
            $id = $this->generico->guardar($this->method === 'PUT' ? $this->id : null, $data);
            if ($this->method === 'POST') $this->anotarEnvio($id);
            $this->dataDb->commit();
            if ($this->method === 'POST') {
                $this->sendResponse(201, ucfirst($this->module) . ' creado exitosamente', ['id' => $id]);
            } elseif ($id || $id === '0') {
                $this->sendResponse(200, ucfirst($this->module) . ' actualizado exitosamente');
            } else {
                $this->sendResponse(404, 'Registro no actualizado');
            }
        } catch (PDOException $e) {
            if ($this->dataDb->inTransaction()) {
                $this->dataDb->rollBack();
            }
            error_log("Error al guardar: " . $e->getMessage());
            $this->responderErrorGuardado('Error al guardar: ', $e);
        } catch (InvalidArgumentException $e) {
            $this->dataDb->rollBack();
            $this->sendResponse(400, $e->getMessage());
        }
    }

    private function getQueriesForModule($moduleKey) {
        if ($this->generico) {
            return null;
        }
        if (method_exists($this->queries, $moduleKey)) {
            return call_user_func([$this->queries, $moduleKey]);
        }
        return null;
    }

    private function handlePost() {
        if (isset($_GET['importar'])) {
            $this->handleImportar();
            return;
        }
        $input = file_get_contents("php://input");
        $data = json_decode($input, true);
        
        if (!$data) {
            $this->sendResponse(400, 'Datos JSON inválidos');
            return;
        }
        if ($this->generico) {
            $this->guardarGenerico($data);
            return;
        }

        $moduleKey = str_replace('-', '_', $this->module);
        $queriesModule = $this->getQueriesForModule($moduleKey);
        
        $action = isset($_GET['action']) ? $_GET['action'] : 'crear';
        // El POST ya exigió 'crear'; las otras acciones del módulo exigen además su propio permiso
        if (!in_array($action, ['crear', 'crear_completo'], true)) {
            Permisos::exigir($this->configDb, $this->tenant_id, $this->module, $action === 'eliminar' ? 'eliminar' : 'editar');
        }
        
        if (!$queriesModule || !isset($queriesModule[$action])) {
            $this->sendResponse(400, 'Método ' . $action . ' no implementado para: ' . $this->module);
            return;
        }
        
        $query = $queriesModule[$action];
        
        try {
            // El registro y sus relaciones se guardan juntos o no se guarda nada
            $this->dataDb->beginTransaction();
            if ($this->repetido($data)) return;
            $id_creado = $this->crearConConsulta($query, $data);
            $this->anotarEnvio($id_creado);
            $this->dataDb->commit();
            $this->sendResponse(201, ucfirst($this->module) . ' creado exitosamente', [
                'id' => $id_creado
            ]);
            
        } catch (PDOException $e) {
            if ($this->dataDb->inTransaction()) {
                $this->dataDb->rollBack();
            }
            error_log("Error de creación: " . $e->getMessage());
            $this->responderErrorGuardado('Error al crear registro: ', $e);
        } catch (InvalidArgumentException $e) {
            $this->dataDb->rollBack();
            $this->sendResponse(400, $e->getMessage());
        }
    }

    /** Crea con la consulta del módulo en SQLQueries.php, junto con sus relaciones. La transacción la abre quien llama. */
    private function crearConConsulta($query, array $data) {
        $data = ConConsultas::completar($this->dataDb, $this->module, $this->moduloConfig[$this->module], $query, null, $data);
        $relacionesMM = [];
        $relaciones1N = [];
        $camposMM = [];
        
        if (isset($this->moduloConfig[$this->module]['relaciones_mm'])) {
            foreach ($this->moduloConfig[$this->module]['relaciones_mm'] as $relacion) {
                $campo = $relacion['campo_formulario'];
                $camposMM[] = $campo;
                if (isset($data[$campo])) {
                    $relacionesMM[] = [
                        'config' => $relacion,
                        'valores' => $data[$campo]
                    ];
                    unset($data[$campo]);
                }
            }
        }
        
        $keys = array_keys($data);
        foreach ($keys as $key) {
            if (isset($data[$key]) && 
                is_array($data[$key]) && 
                !in_array($key, $camposMM)) {
                
                if (!empty($data[$key])) {
                    $relaciones1N[$key] = $data[$key];
                }
                unset($data[$key]);
            }
        }

        $stmt = $this->dataDb->prepare($query);
        $this->bindParams($stmt, $data);
        $stmt->execute();

        $result = $stmt->fetch(PDO::FETCH_ASSOC);
        
        // Retornar el ID creado
        $id_creado = $result['id'] ?? null;
        
        if ($id_creado && !empty($relacionesMM)) {
            foreach ($relacionesMM as $relacion) {
                $this->procesarRelacionMuchosAMuchos(
                    $id_creado,
                    $relacion['config'],
                    $relacion['valores']
                );
            }
        }
        
        if ($id_creado && !empty($relaciones1N)) {
            $this->procesarRelaciones1N($id_creado, $relaciones1N);
        }
        return $id_creado;
    }

    /** Actualiza con la consulta del módulo. Las filas hijas no se tocan. La transacción la abre quien llama. */
    private function actualizarConConsulta($query, $id, array $data) {
        $data = ConConsultas::completar($this->dataDb, $this->module, $this->moduloConfig[$this->module], $query, $id, $data);
        $relaciones = [];
        foreach ($this->moduloConfig[$this->module]['relaciones_mm'] ?? [] as $relacion) {
            $campo = $relacion['campo_formulario'];
            if (isset($data[$campo])) $relaciones[] = [$relacion, $data[$campo]];
            unset($data[$campo]);
        }
        $stmt = $this->dataDb->prepare($query);
        $this->bindParams($stmt, ['id' => $id] + $data);
        $stmt->execute();
        if (empty($stmt->fetch(PDO::FETCH_ASSOC)['success'])) return false;
        foreach ($relaciones as list($relacion, $ids)) $this->procesarRelacionMuchosAMuchos($id, $relacion, $ids);
        return true;
    }

    /** Importar desde Excel: GET importar=plantilla la descarga; POST importar=revisar prueba el archivo sin guardar e importar=guardar lo guarda. Exige ver e importar, y crear o editar según cada fila. */
    private function handleImportar() {
        Permisos::exigir($this->configDb, $this->tenant_id, $this->module, 'ver');
        $sesion = Permisos::exigir($this->configDb, $this->tenant_id, $this->module, 'importar');
        $modulo = $this->moduloConfig[$this->module];
        $moduleKey = str_replace('-', '_', $this->module);
        $campos = Importar::campos($this->module, $this->moduloConfig);
        $consultas = $this->getQueriesForModule($moduleKey) ?? [];
        if (!$campos || (!$this->generico && !isset($consultas['crear']))) {
            $this->sendResponse(400, 'Este módulo no se puede importar desde Excel');
            return;
        }

        // Los nombres de otros módulos se usan solo si la persona puede verlos, como en el formulario
        $listas = $nombres = $tambien = [];
        $permisos = new Permisos();
        foreach ($campos as $nombre => $c) {
            $otro = $c['options']['modulo'] ?? null;
            if (!$otro) continue;
            $nombres[$otro] = $this->moduloConfig[$otro]['plural'] ?? $otro;
            $listas[$nombre] = null;
            if (!$permisos->verificarPermiso($sesion['usuario_id'], $otro, 'ver', $this->tenant_id)) continue;
            $porNombre = $c['options']['campoNombre'] ?? 'nombre';
            $mostrar = $c['options']['mostrar'] ?? $porNombre;
            $clave = $c['options']['campoId'] ?? 'id';
            $listas[$nombre] = [];
            foreach ($this->filasDe($otro) as $f) {
                if (array_key_exists($mostrar, $f) && isset($f[$clave])) $listas[$nombre][$f[$clave]] = $f[$mostrar];
                // Los que se ven como "código - nombre" también se reconocen por cualquiera de los dos
                if ($mostrar !== $porNombre) $tambien[$nombre][$f['id']] = [$f['codigo'] ?? null, $f[$porNombre] ?? null];
            }
        }
        $importar = new Importar($moduleKey, $modulo, $campos, $listas, $nombres, $tambien);
        $puede = function ($accion) use ($permisos, $sesion) { return $permisos->verificarPermiso($sesion['usuario_id'], $this->module, $accion, $this->tenant_id); };
        $actualiza = $puede('editar') && !$this->conLlave($this->module) && ($this->generico || isset($consultas['actualizar']));
        $crea = $puede('crear');
        if (!$crea && !$actualiza) {
            $this->sendResponse(403, 'Para importar hace falta permiso para crear o editar');
            return;
        }
        if ($this->method === 'GET') {
            $importar->enviarPlantilla($actualiza);
            return;
        }

        $entrada = json_decode(file_get_contents('php://input'), true);
        $filas = $entrada['filas'] ?? null;
        $validas = is_array($entrada['titulos'] ?? null) && is_array($filas) && is_array($entrada['omitir'] ?? [])
            && !array_filter($filas, function ($f) { return !is_array($f) || !is_int($f[0] ?? null) || !is_array($f[1] ?? null); })
            && !array_filter($entrada['omitir'] ?? [], function ($n) { return !is_int($n); });
        if (!$validas || !$filas) {
            $this->sendResponse(400, $validas ? 'El archivo no tiene filas con datos' : 'Datos no válidos');
            return;
        }
        if (count($filas) > Importar::MAXIMO) {
            $this->sendResponse(400, 'El archivo tiene ' . count($filas) . ' filas y el máximo es ' . Importar::MAXIMO . '. Hay que dividirlo');
            return;
        }
        set_time_limit(120);
        $acciones = [
            'crear' => !$crea ? null : function (array $datos) use ($consultas) {
                return $this->generico ? $this->generico->guardar(null, $datos) : $this->crearConConsulta($consultas['crear'], $datos);
            },
            'actualizar' => !$actualiza ? null : function ($id, array $cambios, array $registro) use ($consultas, $importar) {
                // El SP genérico cambia solo lo que recibe; uno escrito a mano espera el formulario completo
                $listo = $this->generico && !$this->generico->tienePropio('actualizar') ? $this->generico->guardar($id, $cambios)
                    : ($this->generico ? $this->generico->guardar($id, $importar->datosCompletos($registro, $cambios))
                        : $this->actualizarConConsulta($consultas['actualizar'], $id, $importar->datosCompletos($registro, $cambios)));
                if (!$listo) throw new InvalidArgumentException('No se pudo actualizar este registro');
            },
            'completar' => function (array $registro, array $columnas) use ($consultas, $campos) {
                if (isset($consultas['obtener']) && array_diff(array_keys($campos), array_keys($registro))) {
                    $stmt = $this->dataDb->prepare($consultas['obtener']);
                    $stmt->execute(['id' => $registro['id']]);
                    $registro += $stmt->fetch(PDO::FETCH_ASSOC) ?: [];
                }
                // El listado trae los nombres de una relación, no sus números
                foreach ($columnas as $nombre) {
                    if ($campos[$nombre]['type'] === 'relation-mm') $registro[$nombre] = $this->relacionadosMM($nombre, $registro['id']) ?? [];
                }
                return $registro;
            }
        ];
        $audita = Auditoria::contexto($this->configDb, $this->dataDb, $this->tenant_id, $sesion['usuario_id'], 'importación de Excel') !== null;
        $alGuardar = function ($creados, $actualizados) use ($audita, $moduleKey, $entrada) {
            if (!$audita) return;
            $archivo = is_string($entrada['archivo'] ?? null) ? mb_substr($entrada['archivo'], 0, 200, 'UTF-8') : '';
            Auditoria::anotar($this->dataDb, ['accion' => 'importar', 'modulo' => $moduleKey, 'detalle' => ['creados' => $creados, 'actualizados' => $actualizados, 'archivo' => $archivo]]);
        };
        $guardar = $_GET['importar'] === 'guardar';
        try {
            $resultado = $importar->ejecutar($this->dataDb, $entrada, $this->listarModulo($this->module), $acciones, $guardar ? $alGuardar : null);
        } catch (InvalidArgumentException $e) {
            $this->sendResponse(400, $e->getMessage());
            return;
        }
        if ($guardar && !$resultado['guardado']) {
            $this->sendResponse(409, 'Los datos cambiaron desde la revisión y no se guardó nada', ['data' => $resultado]);
        } else {
            $this->sendResponse(200, $guardar ? 'Importación guardada' : 'Archivo revisado', ['data' => $resultado]);
        }
    }

    private function listarModulo($modulo) {
        $filas = $this->filasDe($modulo);
        return is_array($filas) ? $filas : iterator_to_array($filas, false);
    }

    /** Filas del listado de cualquier módulo del tenant, para recorrerlas sin tenerlas todas juntas. */
    private function filasDe($modulo) {
        $codigo = str_replace('-', '_', $modulo);
        $stmt = $this->configDb->prepare(SQLQueries::modulos_config()['obtener_por_codigo']);
        $stmt->execute(['codigo' => $codigo, 'tenant_id' => $this->tenant_id]);
        $id = $stmt->fetch(PDO::FETCH_ASSOC)['id'] ?? null;
        $stmt = $this->configDb->prepare(SQLQueries::modulos_config()['sp']);
        $stmt->execute(['modulo_id' => $id]);
        $sp = $stmt->fetchColumn();
        if ($sp) return (new CrudGenerico($this->dataDb, $codigo, $this->moduloConfig, json_decode($sp, true)))->listado()->filas();
        $consulta = method_exists($this->queries, $codigo) ? call_user_func([$this->queries, $codigo])['listar'] ?? null : null;
        return $consulta ? $this->sinOcultos($this->dataDb->query($consulta)->fetchAll(PDO::FETCH_ASSOC), $modulo) : [];
    }

    private function procesarRelacionMuchosAMuchos($id_principal, $config, $valores_relacionados) {
        if (empty($valores_relacionados)) {
            $valores_relacionados = [];
        }
        
        $valores = is_array($valores_relacionados) ? $valores_relacionados : explode(',', $valores_relacionados);
        $ids_array = array_filter(array_map('intval', $valores));
        
        try {
            $queries = SqlQueries::relaciones_mm();
            $stmt = $this->dataDb->prepare($queries['procesar']);
            
            $pg_array = '{' . implode(',', $ids_array) . '}';
            
            $stmt->bindParam(':tabla_intermedia', $config['tabla_intermedia']);
            $stmt->bindParam(':columna_principal', $config['columna_principal']);
            $stmt->bindParam(':columna_relacionada', $config['columna_relacionada']);
            $stmt->bindParam(':id_principal', $id_principal, PDO::PARAM_INT);
            $stmt->bindParam(':ids_relacionados', $pg_array);
            
            $stmt->execute();
            $result = $stmt->fetch(PDO::FETCH_ASSOC);
            
            return $result && $result['success'];
            
        } catch (PDOException $e) {
            error_log("Error procesando relación MM: " . $e->getMessage());
            throw $e;
        }
    }
    
    /** Ids del otro módulo asociados a un registro en una relación muchos a muchos; null si esa relación no existe. */
    private function relacionadosMM($campo, $id) {
        foreach ($this->moduloConfig[$this->module]['relaciones_mm'] ?? [] as $r) {
            if ($r['campo_formulario'] !== $campo) continue;
            // Tabla y columnas salen de cfg_modulo_relaciones_mm, no de la petición
            $stmt = $this->dataDb->prepare("SELECT {$r['columna_relacionada']} FROM {$r['tabla_intermedia']} WHERE {$r['columna_principal']} = :id ORDER BY 1");
            $stmt->bindValue(':id', $id, PDO::PARAM_INT);
            $stmt->execute();
            return $stmt->fetchAll(PDO::FETCH_COLUMN);
        }
        return null;
    }

    private function handleGetRelationMM() {
        try {
            $ids = $this->noDisponible($_GET['relation_mm']) ? null : $this->relacionadosMM($_GET['relation_mm'], (int)$_GET['parent_id']);
            if ($ids === null) {
                $this->sendResponse(404, "No hay configuración de relación muchos a muchos para {$this->module}.{$_GET['relation_mm']}");
                return;
            }
            $this->sendResponse(200, 'Relacionados obtenidos', ['data' => $ids]);
        } catch (PDOException $e) {
            error_log("Error obteniendo relación MM: " . $e->getMessage());
            $this->sendResponse(500, 'Error: ' . Errores::mensaje($e));
        }
    }

    /** Filas sin los campos que el diseño dejó no disponibles para la persona. */
    private function sinOcultos(array $filas, $modulo = null) {
        $ocultas = Diseno::clavesOcultas($this->moduloConfig[$modulo ?? $this->module] ?? []);
        return $ocultas ? array_map(function ($f) use ($ocultas) { return array_diff_key($f, $ocultas); }, $filas) : $filas;
    }

    /** El diseño del módulo no deja ver ese campo a la persona. */
    private function noDisponible($campo) {
        return isset(Diseno::clavesOcultas($this->moduloConfig[$this->module])[$campo]);
    }

    private function procesarRelaciones1N($id_principal, $relaciones) {
        foreach ($relaciones as $campo => $items) {
            try {
                $queries = SQLQueries::relaciones_1n();
                $stmt = $this->configDb->prepare($queries['obtener_config']);
                $stmt->bindValue(':tenant_id', $this->tenant_id, PDO::PARAM_INT);
                $stmt->bindParam(':modulo_padre', $this->module);
                $stmt->bindParam(':campo_formulario', $campo);
                $stmt->execute();
                
                $config = $stmt->fetch(PDO::FETCH_ASSOC);
                
                if (!$config) {
                    continue;
                }
                
                $moduleKey = str_replace('-', '_', $this->module);
                $sp_name = "sp_{$moduleKey}_guardar_{$campo}";
                
                $query_check = "
                    SELECT EXISTS (
                        SELECT 1 FROM pg_proc 
                        WHERE proname = :sp_name
                    )
                ";
                $stmt_check = $this->dataDb->prepare($query_check);
                $stmt_check->bindParam(':sp_name', $sp_name);
                $stmt_check->execute();
                $sp_exists = $stmt_check->fetchColumn();
                
                if ($sp_exists) {
                    $this->guardarRelacion1NConSP($id_principal, $campo, $items, $sp_name);
                } else {
                    $this->guardarRelacion1NGenerico($id_principal, $config, $items);
                }
                
            } catch (PDOException $e) {
                error_log("Error procesando relación 1:N {$campo}: " . $e->getMessage());
                throw $e;
            }
        }
    }
    
    private function handleGetRelation1N() {
        $campo = $_GET['relation_1n'];
        $parentId = (int)$_GET['parent_id'];
        
        if (!$parentId || !$campo) {
            $this->sendResponse(400, 'Parámetros relation_1n y parent_id requeridos');
            return;
        }
        if ($this->noDisponible($campo)) {
            $this->sendResponse(404, 'Esa lista no está disponible');
            return;
        }
        
        try {
            $queries = SQLQueries::relaciones_1n();
            $stmt = $this->configDb->prepare($queries['obtener_config']);
            $stmt->bindValue(':tenant_id', $this->tenant_id, PDO::PARAM_INT);
            $stmt->bindParam(':modulo_padre', $this->module);
            $stmt->bindParam(':campo_formulario', $campo);
            $stmt->execute();
            
            $config = $stmt->fetch(PDO::FETCH_ASSOC);
            
            if (!$config) {
                $this->sendResponse(404, "No hay configuración de relación 1:N para {$this->module}.{$campo}");
                return;
            }
            
            $camposArray = $config['campos_seleccion'];
            
            if (is_string($camposArray)) {
                $camposArray = trim($camposArray, '{}');
                $camposSelect = $camposArray;
            } else {
                $camposSelect = '*';
            }
            
            $query = "
                SELECT {$camposSelect}
                FROM {$config['tabla_hija']}
                WHERE {$config['campo_fk']} = :parent_id
                AND activo = true
                ORDER BY {$config['order_by']}
            ";
            
            $stmt = $this->dataDb->prepare($query);
            $stmt->bindParam(':parent_id', $parentId, PDO::PARAM_INT);
            $stmt->execute();
            
            $items = $stmt->fetchAll(PDO::FETCH_ASSOC);
            
            $this->sendResponse(200, 'Items obtenidos', [
                'data' => $items,
                'total' => count($items)
            ]);
            
        } catch (PDOException $e) {
            error_log("Error obteniendo relación 1:N: " . $e->getMessage());
            $this->sendResponse(500, 'Error: ' . Errores::mensaje($e));
        }
    }

    private function guardarRelacion1NConSP($parent_id, $campo, $items, $sp_name) {
        try {
            // cfg: Normalizar datos antes de enviar al SP (convertir booleanos a integers)
            $items = $this->normalizarDatosRelacion($items);
            $items_json = json_encode($items);
            
            $query = "SELECT {$sp_name}(:parent_id, :items::json)";
            $stmt = $this->dataDb->prepare($query);
            $stmt->bindParam(':parent_id', $parent_id, PDO::PARAM_INT);
            $stmt->bindParam(':items', $items_json);
            $stmt->execute();
            
            return true;
            
        } catch (PDOException $e) {
            error_log("Error en SP {$sp_name}: " . $e->getMessage());
            throw $e;
        }
    }
    
    private function guardarRelacion1NGenerico($parent_id, $config, $items) {
        try {
            $query_delete = "
                DELETE FROM {$config['tabla_hija']}
                WHERE {$config['campo_fk']} = :parent_id
            ";
            $stmt = $this->dataDb->prepare($query_delete);
            $stmt->bindParam(':parent_id', $parent_id, PDO::PARAM_INT);
            $stmt->execute();
            
            if (empty($items)) {
                return true;
            }
            
            // cfg: Normalizar datos (convertir booleanos a integers)
            $items = $this->normalizarDatosRelacion($items);
            
            foreach ($items as $item) {
                $item[$config['campo_fk']] = $parent_id;
                $item['activo'] = 1;  // cfg: Usar 1 en lugar de true para smallint
                
                $campos = array_keys($item);
                if (preg_grep('/^[a-z_][a-z0-9_]*$/iD', $campos, PREG_GREP_INVERT)) {
                    throw new Exception('Campo no válido');
                }
                $placeholders = array_map(function($c) { return ":$c"; }, $campos);
                
                $query_insert = "
                    INSERT INTO {$config['tabla_hija']} 
                    (" . implode(', ', $campos) . ")
                    VALUES (" . implode(', ', $placeholders) . ")
                ";
                
                $stmt = $this->dataDb->prepare($query_insert);
                $this->bindParams($stmt, $item);
                $stmt->execute();
            }
            
            return true;
            
        } catch (PDOException $e) {
            error_log("Error guardando relación 1:N genérica: " . $e->getMessage());
            throw $e;
        }
    }

    private function handlePut() {
        if (!$this->id && $this->id !== '0') {
            $this->sendResponse(400, 'ID requerido para actualización');
            return;
        }

        $input = file_get_contents("php://input");
        $data = json_decode($input, true);
        
        if (!$data) {
            $this->sendResponse(400, 'Datos JSON inválidos');
            return;
        }
        if ($this->generico) {
            $this->guardarGenerico($data);
            return;
        }
        
        $data['id'] = $this->id;

        $moduleKey = str_replace('-', '_', $this->module);
        $queriesModule = $this->getQueriesForModule($moduleKey);
        
        if (!$queriesModule || !isset($queriesModule['actualizar'])) {
            $this->sendResponse(400, 'Método actualizar no implementado');
            return;
        }
        
        $query = $queriesModule['actualizar'];
        
        try {
            // El registro y sus relaciones se guardan juntos o no se guarda nada
            $this->dataDb->beginTransaction();
            if ($this->cambiado()) return;
            $data = ConConsultas::completar($this->dataDb, $this->module, $this->moduloConfig[$this->module], $query, $this->id, $data);
            $relacionesMM = [];
            $relaciones1N = [];
            $camposMM = [];
            
            if (isset($this->moduloConfig[$this->module]['relaciones_mm'])) {
                foreach ($this->moduloConfig[$this->module]['relaciones_mm'] as $relacion) {
                    $campo = $relacion['campo_formulario'];
                    $camposMM[] = $campo;
                    if (isset($data[$campo])) {
                        $relacionesMM[] = [
                            'config' => $relacion,
                            'valores' => $data[$campo]
                        ];
                        unset($data[$campo]);
                    }
                }
            }
            
            $keys = array_keys($data);
            foreach ($keys as $key) {
                if (isset($data[$key]) && 
                    is_array($data[$key]) && 
                    !in_array($key, $camposMM)) {
                    
                    // Vacío también cuenta: significa que se quitaron todas las filas
                    $relaciones1N[$key] = $data[$key];
                    unset($data[$key]);
                }
            }

            $stmt = $this->dataDb->prepare($query);
            $this->bindParams($stmt, $data);
            $stmt->execute();
            
            // cfg: Los SP retornan un resultado (success), no afectan execute directamente
            $result = $stmt->fetch(PDO::FETCH_ASSOC);
            $success = ($result && isset($result['success']) && $result['success']) || $stmt->rowCount() > 0;
            
            if ($success && !empty($relacionesMM)) {
                foreach ($relacionesMM as $relacion) {
                    $this->procesarRelacionMuchosAMuchos(
                        $this->id,
                        $relacion['config'],
                        $relacion['valores']
                    );
                }
            }
            
            if ($success && !empty($relaciones1N)) {
                $this->procesarRelaciones1N($this->id, $relaciones1N);
            }
            
            $this->dataDb->commit();
            if ($success) {
                $this->sendResponse(200, ucfirst($this->module) . ' actualizado exitosamente');
            } else {
                $this->sendResponse(404, 'Registro no actualizado');
            }
            
        } catch (PDOException $e) {
            if ($this->dataDb->inTransaction()) {
                $this->dataDb->rollBack();
            }
            error_log("Error de actualización: " . $e->getMessage());
            $this->responderErrorGuardado('Error al actualizar: ', $e);
        } catch (InvalidArgumentException $e) {
            $this->dataDb->rollBack();
            $this->sendResponse(400, $e->getMessage());
        }
    }

    private function handleDelete() {
        if (!$this->id && $this->id !== '0') {
            $this->sendResponse(400, 'ID requerido para eliminación');
            return;
        }

        $moduleKey = str_replace('-', '_', $this->module);
        $queriesModule = $this->getQueriesForModule($moduleKey);
        
        if (!$this->generico && (!$queriesModule || !isset($queriesModule['eliminar']))) {
            $this->sendResponse(400, 'Método eliminar no implementado para: ' . $this->module);
            return;
        }
        
        try {
            if ($this->generico) {
                $eliminado = $this->generico->eliminar($this->id);
                $this->sendResponse($eliminado ? 200 : 404, $eliminado ? ucfirst($this->module) . ' eliminado exitosamente' : 'Registro no encontrado para eliminar');
                return;
            }
            $stmt = $this->dataDb->prepare($queriesModule['eliminar']);
            $stmt->bindParam(':id', $this->id, PDO::PARAM_INT);
            $stmt->execute();
            
            // cfg: Los SP retornan un resultado (success), no afectan rowCount
            $result = $stmt->fetch(PDO::FETCH_ASSOC);
            
            if ($result && isset($result['success']) && $result['success']) {
                $this->sendResponse(200, ucfirst($this->module) . ' eliminado exitosamente');
            } elseif ($stmt->rowCount() > 0) {
                // Fallback para queries DELETE directas
                $this->sendResponse(200, ucfirst($this->module) . ' eliminado exitosamente');
            } else {
                $this->sendResponse(404, 'Registro no encontrado para eliminar');
            }
            
        } catch (PDOException $e) {
            error_log("Error de eliminación: " . $e->getMessage());
            $this->responderErrorGuardado('Error al eliminar: ', $e);
        }
    }

    /** Un RAISE EXCEPTION de un procedimiento es un aviso para la persona: se muestra solo su texto. */
    private function responderErrorGuardado($prefijo, PDOException $e) {
        if ($e->getCode() === 'P0001' && preg_match('/ERROR:\s+(.+?)(?:\n|$)/', $e->getMessage(), $m)) {
            $this->sendResponse(409, $m[1]);
            return;
        }
        $this->sendResponse(500, $prefijo . Errores::mensaje($e));
    }

    private function bindParams($stmt, $data) {
        foreach ($data as $key => $value) {
            $param = ':' . $key;
            if ($value === null || $value === '') {
                $stmt->bindValue($param, null, PDO::PARAM_NULL);
            } elseif (is_bool($value)) {
                // cfg: Convertir booleanos a enteros para compatibilidad con smallint en PostgreSQL
                $stmt->bindValue($param, $value ? 1 : 0, PDO::PARAM_INT);
            } elseif (is_int($value)) {
                $stmt->bindValue($param, $value, PDO::PARAM_INT);
            } else {
                $stmt->bindValue($param, $value);
            }
        }
    }
    
    // cfg: Normalizar datos para relaciones 1:N (convertir booleanos a integers)
    private function normalizarDatosRelacion($items) {
        return array_map(function($item) {
            foreach ($item as $key => $value) {
                // Convertir booleanos JavaScript (true/false) a integers (1/0)
                if (is_bool($value)) {
                    $item[$key] = $value ? 1 : 0;
                }
                // Convertir strings "true"/"false" a integers
                elseif ($value === 'true' || $value === 'false') {
                    $item[$key] = ($value === 'true') ? 1 : 0;
                }
            }
            return $item;
        }, $items);
    }

    private function sendResponse($code, $message, $data = []) {
        http_response_code($code);
        
        $response = [
            'success' => $code >= 200 && $code < 300,
            'message' => $message,
            'timestamp' => date('c')
        ];

        if (!empty($data)) {
            $response = array_merge($response, $data);
        }

        echo json_encode($response, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
    }
}

if ($_SERVER['REQUEST_METHOD'] == 'OPTIONS') {
    http_response_code(200);
    exit;
}

try {
    $tenantManager = new TenantConnectionManager();
    $tenantManager->initializeTenant($tenant_code);
    
    $router = new ApiRouter($tenantManager);
    $router->handleRequest();
    
} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode([
        'success' => false,
        'message' => 'Error fatal: ' . Errores::mensaje($e),
        'tenant_code' => $tenant_code ?? null,
        'timestamp' => date('c')
    ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
}
?>
