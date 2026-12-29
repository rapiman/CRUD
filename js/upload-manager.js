/**
 * UploadManager - Gestión de subida de archivos
 * Maneja la subida de imágenes y archivos al servidor
 */
class UploadManager {
    constructor() {
        this.uploadUrl = null;
        this.maxSize = 5120; // KB por defecto
        this.allowedTypes = ['image/jpeg', 'image/png', 'image/gif', 'image/webp'];
        
        this.init();
    }

    init() {
        // Obtener configuración del endpoint upload
        const apiConfig = window.CONFIGURACION_SISTEMA?.api?.upload;
        if (apiConfig) {
            this.uploadUrl = apiConfig.url || 'api/upload.php';
            console.log('📤 UploadManager inicializado:', this.uploadUrl);
        } else {
            console.warn('⚠️ No hay configuración de API upload');
            this.uploadUrl = 'api/upload.php'; // Fallback
        }
    }

    /**
     * Maneja la subida de un archivo
     * @param {HTMLInputElement} input - Input file que disparó el evento
     * @param {Object} campo - Configuración del campo desde la BD
     * @returns {Promise<Object>} - Resultado de la subida
     */
    async handleFileUpload(input, campo) {
		console.log('🎯 handleFileUpload llamado para:', campo.name); // ← AGREGAR
		
		const file = input.files[0];
		if (!file) {
			console.log('⚠️ No hay archivo seleccionado');
			return null;
		}

		console.log('📁 Archivo seleccionado:', file.name, 'Tamaño:', file.size); // ← AGREGAR

		try {
			// Validar archivo
			const validacion = this.validarArchivo(file, campo);
			console.log('✅ Validación:', validacion); // ← AGREGAR
			
			if (!validacion.valido) {
				throw new Error(validacion.mensaje);
			}

			// Mostrar preview si está configurado
			if (campo.validaciones?.preview && file.type.startsWith('image/')) {
				console.log('🖼️ Mostrando preview...'); // ← AGREGAR
				this.mostrarPreview(file, campo.name);
			}

			console.log('📤 Iniciando subida...'); // ← AGREGAR
			
			// Subir archivo
			const resultado = await this.subirArchivo(file, campo.campo || campo.name, campo.modulo);
			
			console.log('✅ Resultado subida:', resultado); // ← AGREGAR
			
			// Guardar ruta en campo oculto
			const pathInput = document.getElementById(`${campo.name}_path`);
			if (pathInput && resultado.path) {
				pathInput.value = resultado.path;
				console.log(`✅ Ruta guardada en ${campo.name}_path:`, resultado.path); // ← AGREGAR
			} else {
				console.warn('⚠️ No se encontró el campo oculto o no hay path en resultado');
			}

			mostrarNotificacion('Archivo subido correctamente', 'success');
			return resultado;

		} catch (error) {
			console.error('❌ Error en handleFileUpload:', error); // ← AGREGAR
			mostrarNotificacion('Error al subir archivo: ' + panelInicio.escapar(error.message), 'error');
			input.value = ''; // Limpiar input
			this.limpiarPreview(campo.name);
			throw error;
		}
	}

    /**
     * Valida un archivo antes de subirlo
     */
    validarArchivo(file, campo) {
        const validaciones = campo.validaciones || {};
        const maxSize = validaciones.maxSize || this.maxSize;
        const accept = validaciones.accept || 'image/*';

        // Validar tamaño
        if (file.size > maxSize * 1024) {
            return {
                valido: false,
                mensaje: `El archivo excede el tamaño máximo permitido (${this.formatearTamaño(maxSize * 1024)})`
            };
        }

        // Validar tipo
        if (accept === 'image/*' && !file.type.startsWith('image/')) {
            return {
                valido: false,
                mensaje: 'Solo se permiten archivos de imagen'
            };
        }

        if (accept !== 'image/*' && !this.validarTipoMime(file.type, accept)) {
            return {
                valido: false,
                mensaje: `Tipo de archivo no permitido. Solo se permite: ${accept}`
            };
        }

        return { valido: true };
    }

    /**
     * Valida tipo MIME contra patrón accept
     */
    validarTipoMime(tipoArchivo, accept) {
        const tipos = accept.split(',').map(t => t.trim());
        return tipos.some(tipo => {
            if (tipo === tipoArchivo) return true;
            if (tipo.endsWith('/*')) {
                const categoria = tipo.split('/')[0];
                return tipoArchivo.startsWith(categoria + '/');
            }
            return false;
        });
    }

    /**
     * Sube el archivo al servidor
     */
    async subirArchivo(file, fieldName, modulo = window.modalManager.currentModulo) {
        const formData = new FormData();
        formData.append('file', file);
        formData.append('field', fieldName);
        formData.append('module', modulo);

        // 2026-12-21: subir archivos exige la sesión (sin Content-Type: lo pone FormData)
        const response = await fetch(this.uploadUrl, {
            method: 'POST',
            headers: auth.headersSesion(),
            body: formData
        });

        if (response.status === 401) {
            auth.manejarSesionInvalida();
            throw new Error('Sesión vencida');
        }

        if (!response.ok) {
            throw new Error(`Error HTTP: ${response.status}`);
        }

        const result = await response.json();

        if (!result.success) {
            throw new Error(result.message || 'Error al subir archivo');
        }

        return result;
    }

    /**
     * Muestra preview de imagen
     */
    mostrarPreview(file, fieldName) {
        const preview = document.getElementById(`${fieldName}_preview`);
        if (!preview) return;

        const reader = new FileReader();
        reader.onload = (e) => {
            preview.innerHTML = `
                <div class="mt-2">
                    <img src="${e.target.result}" 
                         class="img-thumbnail" 
                         style="max-width: 200px; max-height: 200px; object-fit: cover;">
                    <button type="button" 
                            class="btn btn-sm btn-danger ms-2" 
                            onclick="uploadManager.eliminarArchivo('${fieldName}')">
                        <i class="bi bi-trash"></i>
                    </button>
                </div>
            `;
        };
        reader.readAsDataURL(file);
    }

    /**
     * Limpia el preview
     */
    limpiarPreview(fieldName) {
        const preview = document.getElementById(`${fieldName}_preview`);
        if (preview) {
            preview.innerHTML = '';
        }
    }

    /**
     * Elimina archivo (limpia input y preview)
     */
    eliminarArchivo(fieldName) {
        const input = document.getElementById(fieldName);
        const pathInput = document.getElementById(`${fieldName}_path`);
        
        if (input) input.value = '';
        if (pathInput) pathInput.value = '';
        
        this.limpiarPreview(fieldName);
        mostrarNotificacion('Archivo eliminado', 'info');
    }

    /**
     * Formatea tamaño de archivo para mostrar
     */
    formatearTamaño(bytes) {
        if (bytes === 0) return '0 Bytes';
        const k = 1024;
        const sizes = ['Bytes', 'KB', 'MB', 'GB'];
        const i = Math.floor(Math.log(bytes) / Math.log(k));
        return Math.round(bytes / Math.pow(k, i) * 100) / 100 + ' ' + sizes[i];
    }

    /**
     * Obtiene la URL completa de un archivo
     */
    obtenerUrlArchivo(path) {
        if (!path) return null;
        if (path.startsWith('http://') || path.startsWith('https://')) {
            return path;
        }
        const baseUrl = window.location.origin + window.location.pathname.replace(/\/[^\/]*$/, '/');
        return baseUrl + path;
    }
}

// ✅ INICIALIZACIÓN INMEDIATA (no esperar DOMContentLoaded)
(function() {
    console.log('🚀 Inicializando UploadManager...');
    window.uploadManager = new UploadManager();
    console.log('✅ UploadManager inicializado y disponible globalmente');
    console.log('📤 uploadManager:', window.uploadManager);
})();