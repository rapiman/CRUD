<?php
ini_set('display_errors', '0');
ini_set('display_startup_errors', '0');
error_reporting(E_ALL);

// cfg: Headers HTTP básicos
header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET');
header('Access-Control-Allow-Headers: Content-Type, X-Tenant-Code, X-Session-Token');

// cfg: Headers anti-caché (CRÍTICO para multi-tenant - evita caché de Apache)
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Cache-Control: post-check=0, pre-check=0', false);
header('Pragma: no-cache');
header('Expires: 0');

include_once '../config/TenantConnectionManager.php';
include_once '../config/SQLQueries.php';
include_once '../config/Sesion.php';
include_once '../config/Permisos.php';
include_once '../config/Diseno.php';

// cfg: Flujo normal - Requiere tenant para obtener configuración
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
            'Ejemplo válido:',
            '  • /api/configuracion.php?tenant=DEMO'
        ],
        'nota' => 'Esta página se debe acceder siempre con un tenant en la URL (ej: index.html?tenant=DEMO)',
        'timestamp' => date('c')
    ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
    exit;
}

try {
    // Inicializar tenant manager
    $tenantManager = new TenantConnectionManager();
    $tenantManager->initializeTenant($tenant_code);
    
    // Usar conexión de CONFIGURACIÓN
    $configDb = $tenantManager->getConfigConnection();
    $tenant_id = $tenantManager->getTenantId();
    
    // Obtener configuración filtrada por tenant_id
    $configuracion = Diseno::configuracion($configDb, $tenant_id);
    
    if ($configuracion) {
        $sesionActual = Sesion::validar($configDb, $tenant_id);

        // Agregar info del tenant
        $configuracion['tenant_info'] = [
            'codigo' => $tenant_code,
            'tenant_id' => $tenant_id,
            'nombre' => $tenantManager->getTenant()['nombre'],
            'con_sesion' => (bool)$sesionActual
        ];
        // Sin sesión, solo lo que muestra la pantalla de ingreso
        if (!$sesionActual) {
            unset($configuracion['tenant_info']['tenant_id']);
            $configuracion = array_intersect_key($configuracion, ['branding' => 1, 'tenant_info' => 1]);
        }
        
        // Permisos del usuario de la sesión. 2026-12-21: salen del token de sesión,
        // ya no de un usuario_id en la URL (cualquiera podía pedir los de otro).
        if ($sesionActual) {
            $usuario_id = $sesionActual['usuario_id'];
            $configuracion['modulos'] = array_map(['Diseno', 'paraNavegador'], $configuracion['modulos'] ?? []);
            $administra = (new Permisos())->esSuperAdmin($usuario_id, $tenant_id);
            $stmt = $configDb->prepare(SQLQueries::diseno()['modulos']);
            $stmt->execute(['tenant_id' => $tenant_id]);
            foreach ($stmt->fetchAll(PDO::FETCH_KEY_PAIR) as $codigo => $sp) {
                if (!isset($configuracion['modulos'][$codigo])) continue;
                if ($administra) $configuracion['modulos'][$codigo]['disenable'] = true;
                if ($sp !== '') $configuracion['modulos'][$codigo]['generico'] = true; // guarda con los SP genéricos
            }
            
            $queriesPermisos = SQLQueries::permisos();
            $stmtPermisos = $configDb->prepare($queriesPermisos['obtener_usuario']);
            $stmtPermisos->bindParam(':usuario_id', $usuario_id, PDO::PARAM_INT);
            $stmtPermisos->bindParam(':tenant_id', $tenant_id, PDO::PARAM_INT);
            $stmtPermisos->execute();
            
            $resultPermisos = $stmtPermisos->fetch(PDO::FETCH_ASSOC);
            if ($resultPermisos && $resultPermisos['permisos']) {
                $configuracion['usuario_permisos'] = json_decode($resultPermisos['permisos'], true);
            }
        }
        
        echo json_encode($configuracion, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
    } else {
        http_response_code(404);
        echo json_encode([
            'success' => false,
            'message' => 'No se encontró configuración para el tenant',
            'tenant_code' => $tenant_code,
            'timestamp' => date('c')
        ]);
    }
    
} catch (Exception $e) {
    http_response_code(500);
    echo json_encode([
        'success' => false,
        'message' => 'Error al obtener configuración: ' . Errores::mensaje($e),
        'tenant_code' => $tenant_code ?? null,
        'timestamp' => date('c')
    ]);
}
?>
