// La versión con que index.html pide este archivo vale para todos los que carga
const VERSION_SCRIPTS = new URL(document.currentScript.src).search;

class CargadorScripts {
    constructor() {
        this.scriptsConfig = {
            scripts: [
                'js/auth.js',
                'js/config-loader.js',
                'js/config-manager.js',
                'js/config-validaciones.js',
                'js/notificaciones.js',
                'js/app.js',
				'js/upload-manager.js',
                'js/validador.js',
                'js/generador-html.js',
                'js/relation-mm-selector.js',  // Selector M:M
                'js/relation-1n-editor.js',    // ⭐ NUEVO: Editor 1:N
                'js/modales.js',
				'js/inline-editor.js',
                'js/usuario.js',
                'js/panel.js',                 // Panel de inicio y campo de ubicación
                'js/avisos.js',                // Campana de avisos
                'js/filtros.js',               // Filtros de los listados
                'js/auditoria.js',             // Quién cambió qué y cuándo
                'js/leer-excel.js',            // Lectura de archivos .xlsx
                'js/importar.js',              // Importar registros desde Excel
                'js/roles.js',                 // Permisos de cada rol
                'js/modulos.js',               // Módulos del menú: crear, ocultar y eliminar
                'js/acceso-ia.js',             // Tokens para que una IA use la API
                'js/disenador.js',             // Diseño de la pantalla de cada módulo
                'js/calendario.js',            // Vista de calendario de los módulos con fecha
                'js/archivos.js',              // Archivos adjuntos a un registro
                'js/estados.js',               // Estados con aprobación de un registro
                'js/ficha.js'                  // Ficha del registro con pestañas
            ],
            timeout: 30000,
            reintentos: 3
        };
    }

    async cargarTodos() {
        try {
            console.log('🚀 Iniciando carga de scripts del sistema...');
            
            // 1. Cargar auth.js primero
            await this.cargarScript(this.scriptsConfig.scripts[0]);
            console.log('✅ Auth cargado');

            // Con el código de la empresa vacío ingresa el superadmin
            if (new URLSearchParams(window.location.search).get('tenant') === '') {
                this.ingresoSinEmpresa();
                return;
            }
            
            // 2. Cargar config-loader.js
            await this.cargarScript(this.scriptsConfig.scripts[1]);
            console.log('✅ Config-loader cargado');
            
            // 3. Esperar a que la configuración se cargue desde la API
            if (window.configLoader) {
                await window.configLoader.cargarConfiguracion();
                console.log('✅ Configuración cargada desde API');
                
                // cfg: Actualizar login con información del tenant
                this.actualizarLoginConTenant();

                // Sin sesión el servidor entrega solo lo de la pantalla de ingreso; al ingresar se recarga la página
                if (!window.CONFIGURACION_SISTEMA.tenant_info?.con_sesion) {
                    auth.limpiarSesion();
                    this.verificarSesionYCargarApp();
                    return;
                }
            }
            
            // 4. Cargar el resto de scripts secuencialmente
            for (let i = 2; i < this.scriptsConfig.scripts.length; i++) {
                await this.cargarScript(this.scriptsConfig.scripts[i]);
                console.log(`✅ ${this.scriptsConfig.scripts[i]} cargado`);
            }
            
            console.log('✅ Todos los scripts cargados correctamente');
            
            // 5. Hacer iniciarAplicacion disponible globalmente
            window.iniciarAplicacion = this.iniciarAplicacion.bind(this);
            
            // 6. Verificar sesión y cargar aplicación
            this.verificarSesionYCargarApp();
            
        } catch (error) {
            console.error('❌ Error crítico cargando scripts:', error);
            this.mostrarErrorCritico(error);
        }
    }

    cargarScript(src) {
        return new Promise((resolve, reject) => {
            const script = document.createElement('script');
            // 2026-12-21: versión en la URL para que el navegador no use scripts viejos de su caché
            script.src = src + VERSION_SCRIPTS;
            script.async = false;
            
            const timeout = setTimeout(() => {
                reject(new Error(`Timeout cargando ${src}`));
            }, this.scriptsConfig.timeout);
            
            script.onload = () => {
                clearTimeout(timeout);
                resolve();
            };
            
            script.onerror = () => {
                clearTimeout(timeout);
                reject(new Error(`Error cargando ${src}`));
            };
            
            document.body.appendChild(script);
        });
    }

    async verificarSesionYCargarApp() {
		if (typeof auth === 'undefined') {
			console.error('❌ Auth no está disponible');
			this.mostrarLogin();
			return;
		}

		// 2026-12-21: enlace del correo de recuperación (#restablecer=TOKEN)
		const hash = window.location.hash || '';
		if (hash.startsWith('#restablecer=')) {
			this.mostrarLogin();
			auth.iniciarRestablecer(hash.substring('#restablecer='.length));
			return;
		}

		const sesion = auth.obtenerSesion();
		
		if (!sesion) {
			// No hay sesión o sesión antigua fue limpiada
			console.log('📝 No hay sesión válida, mostrando login');
			this.mostrarLogin();
			return;
		}
		
		// 2026-12-21: la vigencia la decide el servidor (12 h sin uso, o 30 días con "Recordar sesión")
		const valida = await auth.verificarEnServidor();
		if (!valida) {
			console.log('⏰ El servidor no acepta la sesión guardada');
			auth.limpiarSesion();
			this.mostrarLogin();
			return;
		}
		
		// Sesión válida, cargar app
		console.log('✅ Sesión válida, cargando aplicación');
		this.mostrarApp();
	}

	// Método para mostrar login (ocultar loading y app)
	mostrarLogin() {
		document.getElementById('loading-container').classList.add('d-none');
		document.getElementById('login-container').classList.remove('d-none');
		document.getElementById('app-container').classList.add('d-none');
	}

	// Método para mostrar app (ocultar loading y login)
	mostrarApp() {
		document.getElementById('loading-container').classList.add('d-none');
		document.getElementById('login-container').classList.add('d-none');
		document.getElementById('app-container').classList.remove('d-none');
		this.iniciarAplicacion();
	}
	
	// cfg: Actualizar el login con información del tenant
	actualizarLoginConTenant() {
		if (!window.CONFIGURACION_SISTEMA) {
			console.warn('⚠️ No hay configuración del sistema para actualizar login');
			return;
		}
		
		const branding = window.CONFIGURACION_SISTEMA.branding;
		const loginContainer = document.getElementById('login-container');
		
		if (!loginContainer || !branding) return;
		
		// Actualizar título
		const titulo = loginContainer.querySelector('.login-header h3');
		if (titulo && branding.nombre) {
			titulo.textContent = branding.nombre;
		}
		
		// Actualizar subtítulo/slogan
		const subtitulo = loginContainer.querySelector('.login-header p');
		if (subtitulo && branding.slogan) {
			subtitulo.textContent = branding.slogan;
		}
		
		// Actualizar icono/logo
		const icono = loginContainer.querySelector('.login-header i');
		if (icono && branding.logo) {
			icono.className = branding.logo;
		}
		
		// cfg: Actualizar título de la página (eliminar "Cargando...")
		if (branding.nombre) {
			document.title = branding.nombre;
			console.log('📝 Título actualizado:', branding.nombre);
		} else {
			document.title = 'Sistema de Gestión';
			console.log('📝 Título genérico aplicado');
		}
		
		console.log('🏢 Login actualizado con branding del tenant:', branding.nombre);
	}

    iniciarAplicacion() {
		console.log('🎯 Iniciando aplicación...');
		
		// Verificar que todo esté cargado
		if (typeof CONFIGURACION_SISTEMA === 'undefined') {
			console.error('❌ CONFIGURACION_SISTEMA no está disponible');
			return;
		}
		
		// cfg: Actualizar título con el nombre del sistema
		if (CONFIGURACION_SISTEMA.branding?.nombre) {
			document.title = CONFIGURACION_SISTEMA.branding.nombre;
			console.log('📝 Título de app actualizado:', CONFIGURACION_SISTEMA.branding.nombre);
		}

		if (typeof GeneradorHTML === 'undefined') {
			console.error('❌ GeneradorHTML no está disponible');
			return;
		}

		 // Inicializar generador HTML
		window.generadorHTML = new GeneradorHTML();
		
		// ✅ PRIMERO: Inicializar gestor de tablas
		if (typeof TableManager !== 'undefined' && typeof ApiClient !== 'undefined') {
			window.apiClient = new ApiClient();
			window.tableManager = new TableManager(apiClient);
		}
		
		// ✅ SEGUNDO: Inline Editor - AHORA tableManager ya existe
		if (typeof InlineEditor === 'undefined') {
			console.warn('⚠️ InlineEditor no disponible, edición inline deshabilitada');
		} else {
			window.inlineEditor = new InlineEditor(window.tableManager);
			
			try {
				window.inlineEditor.cargarColumnasEditables();
				console.log('✅ InlineEditor inicializado y configuración cargada desde BD');
			} catch (error) {
				console.error('❌ Error cargando configuración inline:', error);
				window.inlineEditor = null;
			}
		}
		
		// Inyectar aplicación
		generadorHTML.inyectarAplicacionCompleta('app-container');
		
		// ✅ CARGAR PRIMER MÓDULO AUTOMÁTICAMENTE
		setTimeout(() => {
			cargarPrimerModulo();
		}, 500);
		
		console.log('✅ Aplicación iniciada correctamente');
	}

    ingresoSinEmpresa() {
        if (sessionStorage.getItem('superadmin_token')) {
            window.location.replace('superadmin.html');
            return;
        }
        window.TENANT_CODE = '';
        document.title = 'Administración de tenants';
        const lugar = document.getElementById('login-container');
        lugar.querySelector('.login-header i').className = 'bi bi-buildings';
        lugar.querySelector('.login-header h3').textContent = document.title;
        lugar.querySelector('.login-header p').textContent = '';
        lugar.querySelector('.login-remember').classList.add('d-none');
        document.getElementById('linkOlvide').outerHTML = '<a href="index.html">Ingresar a una empresa</a>';
        if (window.location.hash === '#vencio') {
            const aviso = document.getElementById('mensajeError');
            aviso.textContent = 'La sesión venció. Hay que ingresar de nuevo.';
            aviso.classList.remove('d-none');
        }
        this.mostrarLogin();
        document.getElementById('username').focus();
    }

    // Falta el tenant o no existe: se pide el código. La lista no se publica.
    pedirTenant(mensaje) {
        document.title = 'Ingresar';
        const lugar = document.getElementById('login-container');
        lugar.innerHTML = `
            <div class="login-card">
                <div class="login-header">
                    <i class="bi bi-building"></i>
                    <h3>Ingresar</h3>
                    <p></p>
                </div>
                <div class="login-body">
                    <form action="index.html">
                        <div class="login-form-group">
                            <label class="login-form-label" for="codigoTenant">Código de la empresa</label>
                            <input type="text" class="login-input" id="codigoTenant" name="tenant" maxlength="50" autocomplete="organization" aria-describedby="codigoTenantPista">
                            <div class="form-text" id="codigoTenantPista">Para administrar los tenants, dejarlo vacío.</div>
                        </div>
                        <button type="submit" class="login-btn">Continuar</button>
                    </form>
                </div>
            </div>`;
        lugar.querySelector('p').textContent = mensaje;
        lugar.classList.remove('d-none');
        lugar.querySelector('input').focus();
    }
    
    // cfg: Error simple sin carga de tenants
    mostrarErrorSimple(error, loginContainer, appContainer) {
        const errorHtml = `
            <div class="d-flex justify-content-center align-items-center vh-100">
                <div class="text-center" style="max-width: 500px;">
                    <div class="alert alert-danger" role="alert">
                        <h4 class="alert-heading">
                            <i class="bi bi-exclamation-triangle-fill me-2"></i>
                            Error crítico
                        </h4>
                        <hr>
                        <p class="mb-3">
                            <strong class="mensaje-error"></strong>
                        </p>
                        <div class="d-grid gap-2">
                            <button class="btn btn-danger" onclick="location.reload()">
                                <i class="bi bi-arrow-clockwise me-2"></i>
                                Recargar página
                            </button>
                        </div>
                    </div>
                </div>
            </div>
        `;
        
        if (loginContainer) {
            loginContainer.classList.remove('d-none');
            loginContainer.innerHTML = errorHtml;
        } else if (appContainer) {
            appContainer.classList.remove('d-none');
            appContainer.innerHTML = errorHtml;
        }
        // Como texto: el mensaje puede incluir lo que venía en la dirección
        document.querySelector('.mensaje-error').textContent = error.message;
    }

    mostrarErrorCritico(error) {
        // cfg: Actualizar título de la página cuando hay error
        document.title = 'Error de configuración';
        
        // cfg: Ocultar loading y mostrar error visible
        const loadingContainer = document.getElementById('loading-container');
        const loginContainer = document.getElementById('login-container');
        const appContainer = document.getElementById('app-container');
        
        // Ocultar loading
        if (loadingContainer) {
            loadingContainer.classList.add('d-none');
        }
        
        // cfg: Parsear error del backend si viene en formato JSON
        let errorData = null;
        try {
            // cfg: error.response ya viene como objeto desde config-loader.js
            if (error.response && typeof error.response === 'object') {
                errorData = error.response;
            }
        } catch (e) {
            // No se pudo obtener datos del error
            console.warn('⚠️ No se pudieron extraer datos del error:', e);
        }
        
        // Determinar qué tipo de error es
        const esTenantRequerido = errorData?.error === 'TENANT_REQUERIDO' ||
                                  error.message.includes('No se especificó el tenant') ||
                                  error.message.includes('Falta el código del tenant');
        
        const esTenantNoEncontrado = error.message.includes('Tenant no encontrado') ||
                                      error.message.includes('no existe en el sistema') ||
                                      error.message.includes('Configuración incorrecta');
        
        // Con otro código se puede seguir
        if (esTenantNoEncontrado) {
            this.pedirTenant('Ese código no existe. Revíselo e intente de nuevo.');
            return;
        }
        
        if (esTenantRequerido) {
            this.pedirTenant('Escriba el código para continuar.');
            return;
        }
        
        this.mostrarErrorSimple(error, loginContainer, appContainer);
    }
}

function cargarPrimerModulo() {
    if (!window.CONFIGURACION_SISTEMA || !window.CONFIGURACION_SISTEMA.modulos) {
        console.error('❌ No hay configuración de módulos disponible');
        return;
    }

    const modulos = Object.keys(window.CONFIGURACION_SISTEMA.modulos);
    
    if (modulos.length === 0) {
        console.error('❌ No hay módulos configurados');
        return;
    }

    // cfg: Obtener módulo inicial desde configuración o usar el primero disponible
    let primerModulo = window.CONFIGURACION_SISTEMA.sistema?.moduloInicial;
    
    // Validar que el módulo configurado exista
    if (!primerModulo || !modulos.includes(primerModulo)) {
        if (primerModulo) {
            console.warn(`⚠️ Módulo inicial configurado '${primerModulo}' no encontrado, usando primero disponible`);
        }
        primerModulo = modulos[0];
    }
    
    console.log(`📌 Cargando módulo inicial: ${primerModulo}`);
    
    // Encontrar el item del menú
    const menuItem = document.querySelector(`#sidebar-wrapper .list-group-item[data-modulo="${primerModulo}"]`);
    
    if (menuItem) {
        // Marcar como activo
        document.querySelectorAll('#sidebar-wrapper .list-group-item[data-modulo]').forEach(item => {
            item.classList.remove('active');
        });
        menuItem.classList.add('active');
        
        // Expandir el submenú padre si existe
        const submenuPadre = menuItem.closest('.collapse');
        if (submenuPadre) {
            submenuPadre.classList.add('show');
            const botonToggle = document.querySelector(`[data-bs-target="#${submenuPadre.id}"]`);
            if (botonToggle) {
                botonToggle.classList.remove('collapsed');
                botonToggle.setAttribute('aria-expanded', 'true');
            }
        }
    }
    
    // Cargar el módulo
    if (typeof cargarModuloMenu === 'function') {
        cargarModuloMenu(primerModulo);
    } else {
        console.error('❌ Función cargarModuloMenu no disponible');
    }
}

window.cargarPrimerModulo = cargarPrimerModulo;

// Iniciar cuando el DOM esté listo
document.addEventListener('DOMContentLoaded', async () => {
    const cargador = new CargadorScripts();
    await cargador.cargarTodos();
});