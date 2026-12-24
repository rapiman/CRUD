<?php
/**
 * API Endpoint para Inventarios y Productos
 * Maneja las operaciones CRUD usando stored procedures
 */

ini_set('display_errors', '0');
ini_set('display_startup_errors', '0');
error_reporting(E_ALL);
header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, POST, PUT, DELETE, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, X-Tenant-Code, X-Session-Token');

// Manejar preflight OPTIONS
if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(200);
    exit;
}

include_once '../config/TenantConnectionManager.php';
include_once '../config/SQLQueries.php';
include_once '../config/Permisos.php';

$tenant_code = $_SERVER['HTTP_X_TENANT_CODE'] ?? 'DEMO';
$method = $_SERVER['REQUEST_METHOD'];
$action = $_GET['action'] ?? '';

try {
    $tenantManager = new TenantConnectionManager();
    $tenantManager->initializeTenant($tenant_code);

    // 2026-12-22: exige sesión (X-Session-Token) y permiso sobre productos. El inventario
    // no es un módulo con permisos propios: cambiar stock cuenta como editar productos.
    $accionesPermiso = ['GET' => 'ver', 'POST' => 'crear', 'PUT' => 'editar', 'DELETE' => 'eliminar'];
    $accionPermiso = $accionesPermiso[$method] ?? 'ver';
    if ($method === 'POST' && strpos($action, 'inventario_') === 0) {
        $accionPermiso = 'editar';
    }
    Permisos::exigir($tenantManager->getConfigConnection(), $tenantManager->getTenantId(), 'productos', $accionPermiso);

    $dataDb = $tenantManager->getDataConnection();
    
    // Determinar si es acción de productos o inventario
    if (strpos($action, 'productos_') === 0) {
        handleProductos($dataDb, $method, $action);
    } elseif (strpos($action, 'inventario_') === 0) {
        handleInventario($dataDb, $method, $action);
    } else {
        sendResponse(400, 'Acción no válida. Use prefijo productos_ o inventario_');
    }
    
} catch (Exception $e) {
    $errorInfo = processError($e);
    sendResponse(500, $errorInfo['error_message'], [
        'error_code' => $errorInfo['error_code'],
        'error_title' => $errorInfo['error_title'],
        'error_suggestion' => $errorInfo['error_suggestion']
    ]);
}

/**
 * Procesar mensajes de error y convertirlos en respuestas estructuradas
 */
function processError($e) {
    $errorMessage = $e->getMessage();
    // Errores de productos
    if (stripos($errorMessage, 'YA_EXISTE_SKU:') !== false) {
        preg_match('/"([^"]+)"/', $errorMessage, $matches);
        $sku = $matches[1] ?? '';
        preg_match_all('/"([^"]+)"/', $errorMessage, $allMatches);
        $producto = $allMatches[1][1] ?? '';
        
        return [
            'error_code' => 'SKU_DUPLICADO',
            'error_title' => 'Producto ya existe',
            'error_message' => $producto ? 
                "El SKU \"$sku\" ya está registrado para \"$producto\"" :
                "El SKU \"$sku\" ya existe en el sistema",
            'error_suggestion' => 'Use un SKU diferente o busque el producto existente'
        ];
    }
    
    if (stripos($errorMessage, 'YA_EXISTE_CODIGO:') !== false) {
        preg_match('/"([^"]+)"/', $errorMessage, $matches);
        $codigo = $matches[1] ?? '';
        preg_match_all('/"([^"]+)"/', $errorMessage, $allMatches);
        $producto = $allMatches[1][1] ?? '';
        
        return [
            'error_code' => 'CODIGO_DUPLICADO',
            'error_title' => 'Código ya registrado',
            'error_message' => $producto ?
                "El código \"$codigo\" ya pertenece a \"$producto\"" :
                "El código \"$codigo\" ya está registrado",
            'error_suggestion' => 'Este código ya existe. ¿Desea buscar el producto?'
        ];
    }
    
    if (stripos($errorMessage, 'BODEGA_INVALIDA:') !== false) {
        return [
            'error_code' => 'BODEGA_INVALIDA',
            'error_title' => 'Bodega no válida',
            'error_message' => 'La bodega seleccionada no existe o está inactiva',
            'error_suggestion' => 'Verifique la configuración de bodegas'
        ];
    }
    
    if (stripos($errorMessage, 'PRECIO_INVALIDO:') !== false) {
        return [
            'error_code' => 'PRECIO_INVALIDO',
            'error_title' => 'Precio no válido',
            'error_message' => 'El precio de venta no puede ser menor al de compra',
            'error_suggestion' => 'Revise los precios ingresados'
        ];
    }
    
    // Errores de inventario
    if (stripos($errorMessage, 'PRODUCTO_NO_ENCONTRADO') !== false) {
        return [
            'error_code' => 'PRODUCTO_NO_ENCONTRADO',
            'error_title' => 'Producto no encontrado',
            'error_message' => 'El producto especificado no existe',
            'error_suggestion' => 'Verifique el ID del producto'
        ];
    }
    
    if (stripos($errorMessage, 'STOCK_NEGATIVO') !== false) {
        return [
            'error_code' => 'STOCK_NEGATIVO',
            'error_title' => 'Stock inválido',
            'error_message' => 'El stock no puede ser negativo',
            'error_suggestion' => 'Ingrese un valor de stock válido'
        ];
    }
    
    // Error genérico
    return [
        'error_code' => 'ERROR_GENERICO',
        'error_title' => 'Error al guardar',
        'error_message' => mb_substr(Errores::mensaje($e), 0, 200),
        'error_suggestion' => 'Verifique los datos e intente nuevamente'
    ];
}

// ==========================================
// PRODUCTOS
// ==========================================

function handleProductos($db, $method, $action) {
    $queries = SQLQueries::productos();
    $actionName = str_replace('productos_', '', $action);
    
    try {
        switch($method) {
            case 'GET':
                handleProductosGet($db, $queries, $actionName);
                break;
                
            case 'POST':
                handleProductosPost($db, $queries, $actionName);
                break;
                
            case 'PUT':
                handleProductosPut($db, $queries, $actionName);
                break;
                
            case 'DELETE':
                handleProductosDelete($db, $queries, $actionName);
                break;
                
            default:
                sendResponse(405, 'Método no permitido');
        }
    } catch (PDOException $e) {
        error_log("Error en productos: " . $e->getMessage());
        $errorInfo = processError($e);
        sendResponse(500, $errorInfo['error_message'], [
            'error_code' => $errorInfo['error_code'],
            'error_title' => $errorInfo['error_title'],
            'error_suggestion' => $errorInfo['error_suggestion']
        ]);
    }
}

function handleProductosGet($db, $queries, $action) {
    switch($action) {
        case 'listar':
            $stmt = $db->prepare($queries['listar']);
            $stmt->execute();
            $data = $stmt->fetchAll(PDO::FETCH_ASSOC);
            sendResponse(200, 'Productos obtenidos', ['data' => $data]);
            break;
            
        case 'buscar':
            if (!isset($_GET['query'])) {
                sendResponse(400, 'Parámetro query es requerido');
                return;
            }
            
            $bodega_id = isset($_GET['bodega_id']) ? (int)$_GET['bodega_id'] : 1;
            
            $stmt = $db->prepare($queries['buscar']);
            $stmt->execute([
                'query' => $_GET['query'],
                'bodega_id' => $bodega_id
            ]);
            $data = $stmt->fetchAll(PDO::FETCH_ASSOC);
            sendResponse(200, 'Búsqueda completada', ['data' => $data]);
            break;
            
        case 'obtener':
            if (!isset($_GET['id'])) {
                sendResponse(400, 'ID es requerido');
                return;
            }
            
            $stmt = $db->prepare($queries['obtener']);
            $stmt->execute(['id' => (int)$_GET['id']]);
            $data = $stmt->fetch(PDO::FETCH_ASSOC);
            
            if ($data) {
                sendResponse(200, 'Producto encontrado', ['data' => $data]);
            } else {
                sendResponse(404, 'Producto no encontrado');
            }
            break;
            
        default:
            sendResponse(400, 'Acción no válida: ' . $action);
    }
}

function handleProductosPost($db, $queries, $action) {
    $input = json_decode(file_get_contents('php://input'), true);
    
    if (!$input) {
        sendResponse(400, 'Datos JSON inválidos');
        return;
    }
    
    switch($action) {
        case 'crear_completo':
            // Validar campos requeridos
            if (!isset($input['sku']) || !isset($input['nombre']) || !isset($input['precio_venta'])) {
                sendResponse(400, 'sku, nombre y precio_venta son requeridos');
                return;
            }
            
            // Completar parámetros faltantes con valores por defecto
            $params = [
                'sku' => $input['sku'],
                'nombre' => $input['nombre'],
                'descripcion' => $input['descripcion'] ?? '',
                'precio_compra' => $input['precio_compra'] ?? 0,
                'precio_venta' => $input['precio_venta'],
                'unidad_medida' => $input['unidad_medida'] ?? 'UNIDAD',
                'tiene_iva' => $input['tiene_iva'] ?? true,
                'activo' => $input['activo'] ?? true,
                'icono' => $input['icono'] ?? '',
                'imagen' => $input['imagen'] ?? '',
                
                // Código de barras
                'codigo_barra' => $input['codigo_barra'] ?? '',
                'tipo_codigo' => $input['tipo_codigo'] ?? 'UNITARIO',
                'cantidad_unidades' => $input['cantidad_unidades'] ?? 1,
                'es_principal' => $input['es_principal'] ?? true,
                
                // Inventario
                'stock_inicial' => $input['stock_inicial'] ?? 0,
                'bodega_id' => $input['bodega_id'] ?? 1,
                'stock_minimo' => $input['stock_minimo'] ?? 5,
                'stock_maximo' => $input['stock_maximo'] ?? 0,
                'ubicacion' => $input['ubicacion'] ?? ''
            ];
            
            $stmt = $db->prepare($queries['crear_completo']);
            $stmt->execute($params);
            
            $result = $stmt->fetch(PDO::FETCH_ASSOC);
            
            if ($result) {
                sendResponse(201, 'Producto creado exitosamente', $result);
            } else {
                sendResponse(500, 'Error al crear producto');
            }
            break;
            
        case 'crear':
            if (!isset($input['sku']) || !isset($input['nombre']) || !isset($input['precio_venta'])) {
                sendResponse(400, 'sku, nombre y precio_venta son requeridos');
                return;
            }
            
            $stmt = $db->prepare($queries['crear']);
            $stmt->execute([
                'sku' => $input['sku'],
                'nombre' => $input['nombre'],
                'descripcion' => $input['descripcion'] ?? '',
                'precio_compra' => $input['precio_compra'] ?? 0,
                'precio_venta' => $input['precio_venta'],
                'unidad_medida' => $input['unidad_medida'] ?? 'UNIDAD',
                'tiene_iva' => $input['tiene_iva'] ?? true,
                'activo' => $input['activo'] ?? true,
                'icono' => $input['icono'] ?? '',
                'imagen' => $input['imagen'] ?? ''
            ]);
            
            $result = $stmt->fetch(PDO::FETCH_ASSOC);
            
            if ($result) {
                sendResponse(201, 'Producto creado', ['id' => $result['id']]);
            } else {
                sendResponse(500, 'Error al crear producto');
            }
            break;
            
        default:
            sendResponse(400, 'Acción no válida: ' . $action);
    }
}

function handleProductosPut($db, $queries, $action) {
    $input = json_decode(file_get_contents('php://input'), true);
    
    if (!$input) {
        sendResponse(400, 'Datos JSON inválidos');
        return;
    }
    
    if (!isset($_GET['id'])) {
        sendResponse(400, 'ID es requerido');
        return;
    }
    
    $input['id'] = (int)$_GET['id'];
    
    $stmt = $db->prepare($queries['actualizar']);
    $stmt->execute($input);
    
    sendResponse(200, 'Producto actualizado exitosamente');
}

function handleProductosDelete($db, $queries, $action) {
    if (!isset($_GET['id'])) {
        sendResponse(400, 'ID es requerido');
        return;
    }
    
    $stmt = $db->prepare($queries['eliminar']);
    $stmt->execute(['id' => (int)$_GET['id']]);
    
    sendResponse(200, 'Producto eliminado exitosamente');
}

// ==========================================
// INVENTARIO
// ==========================================

function handleInventario($db, $method, $action) {
    $queries = SQLQueries::inventario();
    $actionName = str_replace('inventario_', '', $action);
    
    try {
        switch($method) {
            case 'GET':
                handleInventarioGet($db, $queries, $actionName);
                break;
                
            case 'POST':
                handleInventarioPost($db, $queries, $actionName);
                break;
                
            case 'PUT':
                handleInventarioPut($db, $queries, $actionName);
                break;
                
            default:
                sendResponse(405, 'Método no permitido');
        }
    } catch (PDOException $e) {
        error_log("Error en inventario: " . $e->getMessage());
        $errorInfo = processError($e);
        sendResponse(500, $errorInfo['error_message'], [
            'error_code' => $errorInfo['error_code'],
            'error_title' => $errorInfo['error_title'],
            'error_suggestion' => $errorInfo['error_suggestion']
        ]);
    }
}

function handleInventarioGet($db, $queries, $action) {
    switch($action) {
        case 'listar':
            $stmt = $db->prepare($queries['listar']);
            $stmt->execute();
            $data = $stmt->fetchAll(PDO::FETCH_ASSOC);
            sendResponse(200, 'Inventario obtenido', ['data' => $data]);
            break;
            
        case 'obtener':
            if (!isset($_GET['producto_id']) || !isset($_GET['bodega_id'])) {
                sendResponse(400, 'producto_id y bodega_id son requeridos');
                return;
            }
            
            $stmt = $db->prepare($queries['obtener']);
            $stmt->execute([
                'producto_id' => (int)$_GET['producto_id'],
                'bodega_id' => (int)$_GET['bodega_id']
            ]);
            $data = $stmt->fetch(PDO::FETCH_ASSOC);
            
            if ($data) {
                sendResponse(200, 'Inventario encontrado', ['data' => $data]);
            } else {
                sendResponse(404, 'Inventario no encontrado');
            }
            break;
            
        case 'obtener_por_producto':
            if (!isset($_GET['producto_id'])) {
                sendResponse(400, 'producto_id es requerido');
                return;
            }
            
            $stmt = $db->prepare($queries['obtener_por_producto']);
            $stmt->execute(['producto_id' => (int)$_GET['producto_id']]);
            $data = $stmt->fetchAll(PDO::FETCH_ASSOC);
            sendResponse(200, 'Inventario obtenido', ['data' => $data]);
            break;
            
        case 'productos_bajo_stock':
            $bodega_id = isset($_GET['bodega_id']) ? (int)$_GET['bodega_id'] : null;
            
            $stmt = $db->prepare($queries['productos_bajo_stock']);
            $stmt->execute(['bodega_id' => $bodega_id]);
            $data = $stmt->fetchAll(PDO::FETCH_ASSOC);
            sendResponse(200, 'Productos bajo stock obtenidos', ['data' => $data]);
            break;
            
        default:
            sendResponse(400, 'Acción no válida: ' . $action);
    }
}

function handleInventarioPost($db, $queries, $action) {
    $input = json_decode(file_get_contents('php://input'), true);
    
    if (!$input) {
        sendResponse(400, 'Datos JSON inválidos');
        return;
    }
    
    switch($action) {
        case 'crear_o_actualizar':
            if (!isset($input['producto_id']) || !isset($input['bodega_id']) || !isset($input['stock_actual'])) {
                sendResponse(400, 'producto_id, bodega_id y stock_actual son requeridos');
                return;
            }
            
            $stmt = $db->prepare($queries['crear_o_actualizar']);
            $stmt->execute([
                'producto_id' => (int)$input['producto_id'],
                'bodega_id' => (int)$input['bodega_id'],
                'stock_actual' => (int)$input['stock_actual'],
                'stock_minimo' => isset($input['stock_minimo']) ? (int)$input['stock_minimo'] : 5,
                'stock_maximo' => isset($input['stock_maximo']) ? (int)$input['stock_maximo'] : null,
                'ubicacion' => $input['ubicacion'] ?? null
            ]);
            
            $result = $stmt->fetch(PDO::FETCH_ASSOC);
            
            if ($result) {
                $accion = $result['accion'] ?? 'guardado';
                sendResponse(201, 'Inventario ' . strtolower($accion), [
                    'data' => [
                        'id' => $result['id'],
                        'accion' => $accion
                    ]
                ]);
            } else {
                sendResponse(500, 'Error al crear/actualizar inventario');
            }
            break;
            
        default:
            sendResponse(400, 'Acción no válida: ' . $action);
    }
}

function handleInventarioPut($db, $queries, $action) {
    $input = json_decode(file_get_contents('php://input'), true);
    
    if (!$input) {
        sendResponse(400, 'Datos JSON inválidos');
        return;
    }
    
    switch($action) {
        case 'actualizar_stock':
            if (!isset($_GET['id'])) {
                sendResponse(400, 'id es requerido como parámetro en la URL');
                return;
            }
            
            if (!isset($input['stock_actual'])) {
                sendResponse(400, 'stock_actual es requerido en el body');
                return;
            }
            
            $stmt = $db->prepare($queries['actualizar_stock']);
            $stmt->execute([
                'id' => (int)$_GET['id'],
                'stock_actual' => (int)$input['stock_actual'],
                'motivo' => $input['motivo'] ?? 'AJUSTE_MANUAL'
            ]);
            
            $result = $stmt->fetch(PDO::FETCH_ASSOC);
            
            if ($result && $result['success']) {
                sendResponse(200, 'Stock actualizado exitosamente', ['success' => true]);
            } else {
                sendResponse(404, 'Inventario no encontrado o no actualizado');
            }
            break;
            
        default:
            sendResponse(400, 'Acción no válida: ' . $action);
    }
}

// ==========================================
// HELPER
// ==========================================

function sendResponse($code, $message, $data = []) {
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
    exit;
}
?>
