<?php
ini_set('display_errors', '0');
ini_set('display_startup_errors', '0');
error_reporting(E_ALL);
header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, POST');
header('Access-Control-Allow-Headers: Content-Type, X-Tenant-Code, X-Session-Token');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(200);
    exit;
}

include_once '../config/TenantConnectionManager.php';
include_once '../config/SQLQueries.php';
include_once '../config/Permisos.php';

$tenant_code = $_SERVER['HTTP_X_TENANT_CODE'] ?? 'DEMO';
$method = $_SERVER['REQUEST_METHOD'];

// 2026-12-22: cada acción exige sesión (X-Session-Token) y permiso sobre su módulo
$PERMISOS_ACCION = [
    'GET' => [
        'buscar_producto' => ['productos', 'ver'],
        'metodos_pago' => ['metodos_pago', 'ver'],
        'tipos_documento' => ['tipos_documento', 'ver']
    ],
    'POST' => [
        'crear_venta' => ['ventas', 'crear']
    ]
];
$permiso = $PERMISOS_ACCION[$method][$_GET['action'] ?? ''] ?? null;
if (!$permiso) {
    http_response_code(400);
    echo json_encode(['success' => false, 'message' => 'Acción no válida'], JSON_UNESCAPED_UNICODE);
    exit;
}

try {
    $tenantManager = new TenantConnectionManager();
    $tenantManager->initializeTenant($tenant_code);
    $sesion = Permisos::exigir($tenantManager->getConfigConnection(), $tenantManager->getTenantId(), $permiso[0], $permiso[1]);
    $dataDb = $tenantManager->getDataConnection();
    
    switch($method) {
        case 'GET':
            if (isset($_GET['action'])) {
                switch($_GET['action']) {
                    case 'buscar_producto':
                        $queries = SQLQueries::pos();
                        $stmt = $dataDb->prepare($queries['buscar_producto']);
                        $stmt->execute([
                            'busqueda' => $_GET['q'] ?? '',
                            'bodega_id' => $_GET['bodega_id'] ?? 1
                        ]);
                        
                        $productos = $stmt->fetchAll(PDO::FETCH_ASSOC);
                        
                        echo json_encode([
                            'success' => true,
                            'data' => $productos
                        ]);
                        break;
                        
                    case 'metodos_pago':
                        $queries = SQLQueries::metodos_pago();
                        $stmt = $dataDb->prepare($queries['listar']);
                        $stmt->execute();
                        
                        echo json_encode([
                            'success' => true,
                            'data' => $stmt->fetchAll(PDO::FETCH_ASSOC)
                        ]);
                        break;
                        
                    case 'tipos_documento':
                        $queries = SQLQueries::tipos_documento();
                        $stmt = $dataDb->prepare($queries['listar']);
                        $stmt->execute();
                        
                        echo json_encode([
                            'success' => true,
                            'data' => $stmt->fetchAll(PDO::FETCH_ASSOC)
                        ]);
                        break;
                }
            }
            break;
            
        case 'POST':
            $data = json_decode(file_get_contents('php://input'), true);
            
            if (isset($_GET['action']) && $_GET['action'] === 'crear_venta') {
                $queries = SQLQueries::ventas();
                $stmt = $dataDb->prepare($queries['crear']);
                $stmt->execute([
                    'tipo_documento_id' => $data['tipo_documento_id'],
                    'turno_caja_id' => $data['turno_caja_id'],
                    'usuario_id' => $sesion['usuario_id'],
                    'bodega_id' => $data['bodega_id'],
                    'cliente_nombre' => $data['cliente_nombre'] ?? null,
                    'cliente_rut' => $data['cliente_rut'] ?? null,
                    'cliente_direccion' => null,
                    'observaciones' => $data['observaciones'] ?? null,
                    'detalles' => json_encode($data['detalles']),
                    'pagos' => json_encode($data['pagos'])
                ]);
                
                $result = $stmt->fetch(PDO::FETCH_ASSOC);
                
                echo json_encode([
                    'success' => true,
                    'data' => $result,
                    'message' => 'Venta creada exitosamente'
                ]);
            }
            break;
    }
    
} catch (Exception $e) {
    http_response_code(500);
    echo json_encode([
        'success' => false,
        'message' => Errores::mensaje($e)
    ]);
}
?>