<?php
error_reporting(E_ALL);
ini_set('display_errors', '0');

header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, X-Tenant-Code, X-Session-Token');

require_once __DIR__ . '/../config/TenantConnectionManager.php';
require_once __DIR__ . '/../config/Sesion.php';
require_once __DIR__ . '/../config/Permisos.php';

class UploadAPI {
    private $uploadDir = '../uploads/productos/';
    private $allowedTypes = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/gif' => 'gif', 'image/webp' => 'webp'];
    private $maxSize = 5242880; // 5MB
    
    public function __construct() {
        // Crear directorio si no existe
        if (!file_exists($this->uploadDir)) {
            mkdir($this->uploadDir, 0755, true);
        }
    }
    
    public function handleRequest() {
        if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
            http_response_code(200);
            exit;
        }
        
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            $this->sendResponse(405, 'Método no permitido');
            return;
        }

        // 2026-12-21: subir archivos exige una sesión válida del tenant
        $tenantCode = $_SERVER['HTTP_X_TENANT_CODE'] ?? $_GET['tenant'] ?? null;
        if (!$tenantCode) {
            $this->sendResponse(400, 'Falta el código del tenant');
            return;
        }
        try {
            $tenantManager = new TenantConnectionManager();
            $tenantManager->initializeTenant($tenantCode);
        } catch (Exception $e) {
            $this->sendResponse(400, 'Tenant no válido');
            return;
        }
        $sesion = Sesion::requerir($tenantManager->getConfigConnection(), $tenantManager->getTenantId());
        $fieldName = $_POST['field'] ?? '';
        if (!$this->puedeSubir($tenantManager, $sesion['usuario_id'], $_POST['module'] ?? '', $fieldName)) {
            $this->sendResponse(403, 'No tiene permisos para subir archivos en este módulo');
            return;
        }
        
        if (!isset($_FILES['file'])) {
            $this->sendResponse(400, 'No se recibió ningún archivo');
            return;
        }
        
        $file = $_FILES['file'];
        
        // Validaciones
        if ($file['error'] !== UPLOAD_ERR_OK) {
            $this->sendResponse(400, 'Error al subir archivo: ' . $this->getUploadError($file['error']));
            return;
        }
        
        if ($file['size'] > $this->maxSize) {
            $this->sendResponse(400, 'El archivo excede el tamaño máximo permitido (5MB)');
            return;
        }
        
        // El tipo y la extensión salen del contenido, no de lo que declare el navegador
        $extension = $this->allowedTypes[@getimagesize($file['tmp_name'])['mime'] ?? ''] ?? null;
        if (!$extension) {
            $this->sendResponse(400, 'Tipo de archivo no permitido. Solo se permiten imágenes');
            return;
        }
        
        // Generar nombre único
        $filename = uniqid('prod_' . $fieldName . '_') . '.' . $extension;
        $filepath = $this->uploadDir . $filename;
        
        // Mover archivo
        if (move_uploaded_file($file['tmp_name'], $filepath)) {
            $this->sendResponse(200, 'Archivo subido exitosamente', [
                'filename' => $filename,
                'path' => 'uploads/productos/' . $filename,
                'url' => $this->getBaseUrl() . 'uploads/productos/' . $filename,
                'field' => $fieldName
            ]);
        } else {
            $this->sendResponse(500, 'Error al guardar el archivo');
        }
    }
    
    /** El campo debe ser de tipo archivo en ese módulo, y el rol poder crear o editar sus registros. */
    private function puedeSubir($tenantManager, $usuarioId, $modulo, $campo) {
        $tenantId = $tenantManager->getTenantId();
        $stmt = $tenantManager->getConfigConnection()->prepare(SQLQueries::configuracion_sistema()['obtener_completa']);
        $stmt->execute(['tenant_id' => $tenantId]);
        $config = json_decode((string)$stmt->fetchColumn(), true);
        foreach ($config['modulos'][$modulo]['columnasFormulario'] ?? [] as $c) {
            if ($c['name'] === $campo && $c['type'] === 'file') {
                $permisos = new Permisos();
                return $permisos->verificarPermiso($usuarioId, $modulo, 'crear', $tenantId)
                    || $permisos->verificarPermiso($usuarioId, $modulo, 'editar', $tenantId);
            }
        }
        return false;
    }
    
    private function getUploadError($code) {
        $errors = [
            UPLOAD_ERR_INI_SIZE => 'El archivo excede el tamaño máximo permitido',
            UPLOAD_ERR_FORM_SIZE => 'El archivo excede el tamaño máximo del formulario',
            UPLOAD_ERR_PARTIAL => 'El archivo se subió parcialmente',
            UPLOAD_ERR_NO_FILE => 'No se subió ningún archivo',
            UPLOAD_ERR_NO_TMP_DIR => 'Falta la carpeta temporal',
            UPLOAD_ERR_CANT_WRITE => 'Error al escribir el archivo en disco',
            UPLOAD_ERR_EXTENSION => 'Una extensión PHP detuvo la subida'
        ];
        return $errors[$code] ?? 'Error desconocido';
    }
    
    private function getBaseUrl() {
        $protocol = isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] === 'on' ? 'https' : 'http';
        $host = $_SERVER['HTTP_HOST'];
        $path = dirname(dirname($_SERVER['SCRIPT_NAME']));
        return $protocol . '://' . $host . $path . '/';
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

try {
    $upload = new UploadAPI();
    $upload->handleRequest();
} catch (Exception $e) {
    http_response_code(500);
    echo json_encode([
        'success' => false,
        'message' => 'Error: ' . Errores::mensaje($e),
        'timestamp' => date('c')
    ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
}
?>