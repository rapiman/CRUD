// config-loader.js - Cargador de configuración con soporte multi-tenant

class TenantDetector {
    /**
     * Detecta el tenant desde múltiples fuentes (prioridad descendente):
     * 1. Parámetro GET ?tenant=CODIGO
     * 2. Subdominio (miempresa.tuapp.com)
     * 3. Si no encuentra ninguno, lanza error
     * 
     * cfg: NO usa localStorage ni sessionStorage - solo window.TENANT_CODE
     * Esto asegura aislamiento completo entre pestañas
     */
    static detectar() {
        // 1. Intentar desde parámetro GET (máxima prioridad)
        const urlParams = new URLSearchParams(window.location.search);
        const paramTenant = urlParams.get('tenant');
        
        if (paramTenant) {
            const tenant = paramTenant.toUpperCase();
            console.log('🔍 Tenant detectado:', tenant);
            return tenant;
        }
        
        // 2. Intentar desde subdominio
        const hostname = window.location.hostname;
        
        // localhost o IP → No hay tenant, lanzar error
        if (hostname === 'localhost' || /^\d+\.\d+\.\d+\.\d+$/.test(hostname)) {
            console.error('❌ No se especificó tenant en la URL');
            throw new Error('No se especificó el tenant. Agregue ?tenant=CODIGO a la URL');
        }
        
        // Extraer subdominio (ej: miempresa.tuapp.com → MIEMPRESA)
        const parts = hostname.split('.');
        if (parts.length >= 3) {
            const subdominio = parts[0].toUpperCase();
            console.log('🔍 Tenant (subdominio):', subdominio);
            return subdominio;
        }
        
        // 3. No se pudo detectar tenant
        console.error('❌ No se pudo detectar tenant');
        throw new Error('No se especificó el tenant. Agregue ?tenant=CODIGO a la URL');
    }
    
    /**
     * Limpia el tenant (ya no hace nada porque no usamos storage)
     */
    static limpiar() {
        // No-op: ya no usamos storage
    }
    
    /**
     * Cambia el tenant manualmente
     */
    static cambiar(tenantCode) {
        const tenant = tenantCode.toUpperCase();
        console.log('🔄 Cambiando a tenant:', tenant);
        
        // Recargar la página con el nuevo tenant
        const url = new URL(window.location);
        url.searchParams.set('tenant', tenant);
        window.location = url.toString();
    }
}

class ConfigLoader {
    constructor() {
        this.configUrl = 'api/configuracion.php';
        this.config = null;
        this.loaded = false;
        this.tenantCode = null;
    }

    async cargarConfiguracion(tenantCode = null) {
        // Si no se proporciona tenant, detectarlo
        this.tenantCode = tenantCode || TenantDetector.detectar();
        
        console.log('📡 Cargando configuración:', this.tenantCode);
        
        window.TENANT_CODE = this.tenantCode; // la sesión guardada se busca por tenant
        // cfg: Headers anti-caché (solución al problema de caché de Apache)
        const headers = auth.headersSesion({
            'Cache-Control': 'no-cache',
            'Pragma': 'no-cache'
        });
        
        try {
            // cfg: URL con timestamp para evitar caché del navegador
            const urlConTimestamp = `${this.configUrl}?_t=${Date.now()}`;
            
            const response = await fetch(urlConTimestamp, { 
                headers,
                cache: 'no-store' // cfg: Evitar caché del navegador
            });
            
            // cfg: Si el servidor devuelve un error, intentar parsear el JSON
            if (!response.ok) {
                let errorData = null;
                try {
                    errorData = await response.json();
                } catch (e) {
                    // No es JSON, usar mensaje genérico
                }
                
                // Crear error con los datos del backend si están disponibles
                const error = new Error(
                    errorData?.message || `HTTP error! status: ${response.status}`
                );
                error.response = errorData; // Adjuntar datos completos del backend
                error.status = response.status;
                throw error;
            }
            
            this.config = await response.json();
            this.loaded = true;
            
            // cfg: VALIDACIÓN CRÍTICA - Detectar si el servidor devuelve tenant incorrecto
            if (this.config.tenant_info && this.config.tenant_info.codigo !== this.tenantCode) {
                console.error('🚨 ERROR CRÍTICO: MISMATCH DE TENANT 🚨');
                console.error('  Solicitado:', this.tenantCode);
                console.error('  Recibido:', this.config.tenant_info.codigo);
                console.error('  Tenant ID:', this.config.tenant_info.tenant_id);
                console.error('  TAB_ID:', window.TAB_ID);
                console.error('🚨🚨🚨🚨🚨🚨🚨🚨🚨🚨🚨🚨🚨🚨🚨🚨🚨🚨🚨🚨');
                
                // Lanzar error para que no se use configuración incorrecta
                throw new Error(`Configuración incorrecta: esperaba ${this.tenantCode}, recibió ${this.config.tenant_info.codigo}`);
            }
            
            // Hacer disponible globalmente
            window.CONFIGURACION_SISTEMA = this.config;
            window.TENANT_CODE = this.tenantCode;
            
            // Log de información del tenant
            if (this.config.tenant_info) {
                console.log('🏢 Tenant:', this.config.tenant_info.nombre);
            }
            
            console.log('✅ Configuración cargada correctamente');
            
            // Disparar evento personalizado
            const evento = new CustomEvent('configuracionCargada', {
                detail: { 
                    config: this.config,
                    tenantCode: this.tenantCode
                }
            });
            document.dispatchEvent(evento);
            
            return this.config;
            
        } catch (error) {
            console.error('❌ Error cargando configuración:', error);
            
            // cfg: El error se propaga a inicializador.js que mostrará la pantalla de error
            throw error;
        }
    }

    getConfig() {
        return this.config;
    }

    isLoaded() {
        return this.loaded;
    }
    
    getTenantCode() {
        return this.tenantCode;
    }
}

// Crear instancias globales
window.TenantDetector = TenantDetector;
window.configLoader = new ConfigLoader();

// cfg: Identificador único de pestaña (útil para debugging multi-tenant)
window.TAB_ID = 'TAB_' + Math.random().toString(36).substr(2, 9);

// Helper para hacer requests con tenant
window.apiRequest = function(url, options = {}) {
    // cfg: Validar que el tenant esté definido
    if (!window.TENANT_CODE) {
        throw new Error('No se ha especificado el tenant. Agregue ?tenant=CODIGO a la URL');
    }
    
    options.headers = {
        ...options.headers,
        'X-Tenant-Code': window.TENANT_CODE
    };
    return fetch(url, options);
};

console.log('✅ ConfigLoader multi-tenant inicializado');
