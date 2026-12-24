<?php
header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, X-Tenant-Code, X-Session-Token');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(200);
    exit;
}

include_once '../config/TenantConnectionManager.php';
include_once '../config/SQLQueries.php';
include_once '../config/Permisos.php';

$tenant_code = $_SERVER['HTTP_X_TENANT_CODE'] ?? $_GET['tenant'] ?? 'DEMO';

try {
    // 2026-12-22: exige sesión y permiso, y consulta la base del tenant
    $tenantManager = new TenantConnectionManager();
    $tenantManager->initializeTenant($tenant_code);
    Permisos::exigir($tenantManager->getConfigConnection(), $tenantManager->getTenantId(), 'productos', 'ver');
    $db = $tenantManager->getDataConnection();
    
    $producto_id = isset($_GET['producto_id']) ? (int)$_GET['producto_id'] : 0;
    
    if ($producto_id <= 0) {
        echo json_encode([
            'success' => false,
            'message' => 'producto_id requerido'
        ]);
        exit;
    }
    
    // cfg: Usar stored procedure en lugar de query directo
    $queries = SQLQueries::codigos_barras();
    $stmt = $db->prepare($queries['listar']);
    $stmt->bindParam(':producto_id', $producto_id, PDO::PARAM_INT);
    $stmt->execute();
    
    $codigos = $stmt->fetchAll(PDO::FETCH_ASSOC);
    
    echo json_encode([
        'success' => true,
        'data' => $codigos,
        'total' => count($codigos)
    ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
    
} catch (Exception $e) {
    echo json_encode([
        'success' => false,
        'message' => 'Error: ' . Errores::mensaje($e)
    ]);
}
?>
