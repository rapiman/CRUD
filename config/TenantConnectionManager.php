<?php
require_once __DIR__ . '/ConfigDb.php';
require_once __DIR__ . '/Errores.php';

/**
 * TenantConnectionManager
 * Gestiona conexiones multi-tenant:
 * - configuraciones_db: Para toda la configuración (cfg_*)
 * - base del tenant: Para datos operacionales del tenant
 */
class TenantConnectionManager {
    private $configConnection; // configuraciones_db
    private $dataConnection;   // base del tenant o custom
    private $currentTenant;
    private $tenantId;
    private $tenantCode;
    
    public function __construct() {
        // Conexión fija a configuraciones_db
        $this->configConnection = ConfigDb::conectar();
    }
    
    /**
     * Inicializa el tenant desde su código
     */
    public function initializeTenant($tenant_code) {
        $this->tenantCode = $tenant_code;
        
        try {
            // 1. Obtener tenant_id
            $stmt = $this->configConnection->prepare(
                "SELECT sp_get_tenant_id(:tenant_code) as tenant_id"
            );
            $stmt->execute(['tenant_code' => $tenant_code]);
            $result = $stmt->fetch(PDO::FETCH_ASSOC);
            
            if (!$result || !$result['tenant_id']) {
                throw new Exception("Tenant no encontrado: $tenant_code");
            }
            
            $this->tenantId = (int)$result['tenant_id'];
            
        } catch (PDOException $e) {
            // cfg: El SP lanza un error si el tenant no existe
            // Capturamos el error de PostgreSQL y lo convertimos en un mensaje amigable
            $errorMsg = $e->getMessage();
            
            if (strpos($errorMsg, 'Tenant no encontrado') !== false) {
                // Extraer el código del tenant del mensaje de error si es posible
                throw new Exception(
                    "El tenant '$tenant_code' no existe en el sistema. " .
                    "Verifique que el código sea correcto."
                );
            }
            
            // Otro error de base de datos
            throw new Exception("Error al consultar tenant: " . Errores::mensaje($e));
        }
        
        // 2. Obtener configuración completa
        $stmt = $this->configConnection->prepare(
            "SELECT sp_get_tenant_config(:tenant_id) as config"
        );
        $stmt->execute(['tenant_id' => $this->tenantId]);
        $result = $stmt->fetch(PDO::FETCH_ASSOC);
        
        if (!$result || !$result['config']) {
            throw new Exception("Error al obtener configuración del tenant: $tenant_code");
        }
        
        $this->currentTenant = json_decode($result['config'], true);
        
        // 3. Validar campos requeridos
        $this->validarConfiguracion();
        
        // 4. Validar que está activo
        if ($this->currentTenant['activo'] !== 'true') {
            throw new Exception("Tenant inactivo: $tenant_code");
        }
        
        // 5. Conectar a BD de datos
        if ($this->currentTenant['tipo_aislamiento'] === 'SHARED') {
            $this->dataConnection = $this->createSharedConnection();
        } elseif ($this->currentTenant['tipo_aislamiento'] === 'DEDICATED') {
            $this->dataConnection = $this->createDedicatedConnection();
        } else {
            throw new Exception("tipo_aislamiento inválido: {$this->currentTenant['tipo_aislamiento']}");
        }
        
        return $this->currentTenant;
    }
    
    /**
     * Valida que la configuración tenga todos los campos requeridos
     */
    private function validarConfiguracion() {
        $campos_requeridos = [
            'codigo', 'nombre', 'tipo_aislamiento', 'activo',
            'data_db_host', 'data_db_port', 'data_db_name',
            'data_db_user', 'data_db_password'
        ];
        
        foreach ($campos_requeridos as $campo) {
            if (!isset($this->currentTenant[$campo]) || $this->currentTenant[$campo] === '') {
                throw new Exception("Configuración incompleta del tenant. Falta campo: $campo");
            }
        }
    }
    
    /**
     * Conexión SHARED
     */
    private function createSharedConnection() {
        $dsn = sprintf(
            "pgsql:host=%s;port=%s;dbname=%s",
            $this->currentTenant['data_db_host'],
            $this->currentTenant['data_db_port'],
            $this->currentTenant['data_db_name']
        );
        
        try {
            $conn = new PDO(
                $dsn,
                $this->currentTenant['data_db_user'],
                $this->currentTenant['data_db_password']
            );
            $conn->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
            
            return $conn;
            
        } catch (PDOException $e) {
            throw new Exception("Error conectando a BD SHARED: " . Errores::mensaje($e));
        }
    }
    
    /**
     * Conexión DEDICATED
     */
    private function createDedicatedConnection() {
        $dsn = sprintf(
            "pgsql:host=%s;port=%s;dbname=%s",
            $this->currentTenant['data_db_host'],
            $this->currentTenant['data_db_port'],
            $this->currentTenant['data_db_name']
        );
        
        try {
            $conn = new PDO(
                $dsn,
                $this->currentTenant['data_db_user'],
                $this->currentTenant['data_db_password']
            );
            $conn->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
            
            return $conn;
            
        } catch (PDOException $e) {
            throw new Exception("Error conectando a BD DEDICATED: " . Errores::mensaje($e));
        }
    }
    
    // Getters
    public function getConfigConnection() {
        return $this->configConnection;
    }
    
    public function getDataConnection() {
        return $this->dataConnection;
    }
    
    public function getTenantId() {
        return $this->tenantId;
    }
    
    public function getTenantCode() {
        return $this->tenantCode;
    }
    
    public function getTenant() {
        return $this->currentTenant;
    }
    
    public function isShared() {
        return $this->currentTenant['tipo_aislamiento'] === 'SHARED';
    }
    
    public function getDataDbName() {
        return $this->currentTenant['data_db_name'];
    }
}
?>
