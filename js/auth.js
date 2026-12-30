// js/auth.js - Sistema de autenticación
// 2026-12-21: sesión real en el servidor. El login devuelve un token que se envía en
// el header X-Session-Token; el servidor ya no confía en un usuario_id del navegador.
// Incluye "olvidé mi contraseña" y el formulario del enlace que llega por correo.
class Auth {
    constructor() {
        // Usar configuración del endpoint auth
        const apiConfig = window.CONFIGURACION_SISTEMA?.api?.auth;
        this.apiUrl = apiConfig?.url || 'api/auth.php';
        this.timeout = apiConfig?.timeout || 30000;
        this.retries = apiConfig?.retries || 3;
        this.largoMinimoPassword = 8;
        
        // cfg: Session key dinámica por tenant para permitir múltiples pestañas
        this.baseSessionKey = 'mm_session';
        
		this.headers = {
            'Content-Type': 'application/json'
        };
        
        this.init();
    }
    
    // cfg: Obtener session key específica para el tenant actual
    getSessionKey() {
        // cfg: Usar solo window.TENANT_CODE (debe estar siempre definido)
        const tenantCode = window.TENANT_CODE;
        return `${this.baseSessionKey}_${tenantCode}`;
    }

    init() {
        const loginForm = document.getElementById('loginForm');
        if (loginForm) {
            loginForm.addEventListener('submit', (e) => this.handleLogin(e));
        }
        const recuperarForm = document.getElementById('recuperarForm');
        if (recuperarForm) {
            recuperarForm.addEventListener('submit', (e) => this.handleSolicitarRecuperacion(e));
        }
        const restablecerForm = document.getElementById('restablecerForm');
        if (restablecerForm) {
            restablecerForm.addEventListener('submit', (e) => this.handleRestablecer(e));
        }
        document.getElementById('linkOlvide')?.addEventListener('click', (e) => {
            e.preventDefault();
            this.mostrarVistaLogin('recuperar');
        });
        // Enlace de recuperación abierto sobre una pestaña que ya tenía la app cargada
        window.addEventListener('hashchange', () => {
            const hash = window.location.hash || '';
            if (hash.startsWith('#restablecer=')) {
                document.getElementById('loading-container')?.classList.add('d-none');
                document.getElementById('app-container')?.classList.add('d-none');
                document.getElementById('login-container')?.classList.remove('d-none');
                this.iniciarRestablecer(hash.substring('#restablecer='.length));
            }
        });
        document.querySelectorAll('[data-volver-login]').forEach((el) => {
            el.addEventListener('click', (e) => {
                e.preventDefault();
                this.mostrarVistaLogin('login');
            });
        });
    }

    // Headers para llamar a la API con la sesión actual
    headersSesion(extra = {}) {
        const headers = { ...extra, 'X-Tenant-Code': window.TENANT_CODE };
        const sesion = this.obtenerSesion(), token = sesion?.token;
        if (token) {
            this.ultima = { id: sesion.id, username: sesion.username, recordar: !!localStorage.getItem(this.getSessionKey()) };
            headers['X-Session-Token'] = token;
        }
        return headers;
    }

    // POST a api/auth.php
    async llamar(action, datos = {}) {
        const response = await fetch(this.apiUrl, {
            method: 'POST',
            headers: this.headersSesion({ 'Content-Type': 'application/json' }),
            body: JSON.stringify({ action, ...datos })
        });
        let result = {};
        try {
            result = await response.json();
        } catch (e) {
            result = { success: false, message: 'Respuesta inválida del servidor' };
        }
        result.status = response.status;
        return result;
    }

    async handleLogin(e) {
        e.preventDefault();
        
        const btnLogin = document.getElementById('btnLogin');
        const mensajeError = document.getElementById('mensajeError');
        const username = document.getElementById('username').value;
        const password = document.getElementById('password').value;
        const recordar = document.getElementById('recordar').checked;

        // cfg: VALIDAR QUE EXISTE TENANT ANTES DE CONTINUAR. Vacío (?tenant=) es el ingreso del superadmin, que no pertenece a ninguno
        const sinEmpresa = window.TENANT_CODE === '';
        if (!window.TENANT_CODE && !sinEmpresa) {
            mensajeError.innerHTML = `
                <strong>Error de configuración</strong><br>
                No se ha especificado el tenant. Agregue <code>?tenant=CODIGO</code> a la URL
            `;
            mensajeError.classList.remove('d-none');
            return;
        }

        btnLogin.disabled = true;
        btnLogin.innerHTML = '<span class="spinner-border spinner-border-sm"></span> Iniciando...';
        mensajeError.classList.add('d-none');

        try {
            const result = sinEmpresa ? await this.ingresarSuperadmin(username, password) : await this.llamar('login', { username, password, recordar });

            if (result.superadmin) {
                sessionStorage.setItem('superadmin_token', result.superadmin);
                window.location.href = 'superadmin.html';
            } else if (result.success && result.token) {
                this.guardarSesion(result.usuario, recordar, result.token);
				
                // Con la sesión, el servidor entrega la configuración completa
                window.location.reload();
            } else {
                mensajeError.textContent = result.message || 'Usuario o contraseña incorrectos';
                mensajeError.classList.remove('d-none');
            }
        } catch (error) {
            console.error('Error en login:', error);
            mensajeError.textContent = 'Error de conexión. Intente nuevamente.';
            mensajeError.classList.remove('d-none');
        } finally {
            btnLogin.disabled = false;
            btnLogin.innerHTML = '<i class="bi bi-box-arrow-in-right"></i> Iniciar Sesión';
        }
    }

    async ingresarSuperadmin(username, password) {
        const respuesta = await fetch('api/superadmin.php', { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify({ accion: 'ingresar', username, password }) });
        const { message, data } = await respuesta.json();
        return { message, superadmin: data?.token };
    }

    guardarSesion(usuario, recordar, token) {
        // Asegurar que permisos siempre sea un array
        let permisos = [];
        if (usuario.permisos) {
            if (Array.isArray(usuario.permisos)) {
                permisos = usuario.permisos;
            } else if (typeof usuario.permisos === 'string') {
                try {
                    permisos = JSON.parse(usuario.permisos);
                } catch (e) {
                    console.error('❌ Error parseando permisos:', e);
                    permisos = [];
                }
            }
        }
        
        // cfg: Usar solo window.TENANT_CODE (debe estar siempre definido)
        const tenantActual = window.TENANT_CODE;
        
        const sesion = {
            id: usuario.id,
            username: usuario.username,
            nombre: usuario.nombre,
            apellido: usuario.apellido,
            email: usuario.email,
            telefono: usuario.telefono,
            rol_id: usuario.rol_id,
            rol_codigo: usuario.rol_codigo,
            rol_nombre: usuario.rol_nombre,
            es_super_admin: usuario.es_super_admin,
            permisos: permisos,
            tenant_code: tenantActual,
            token: token,
            timestamp: new Date().getTime()
        };
        
        if (recordar) {
            localStorage.setItem(this.getSessionKey(), JSON.stringify(sesion));
        } else {
            sessionStorage.setItem(this.getSessionKey(), JSON.stringify(sesion));
        }
    }

    obtenerSesion() {
        // cfg: Usar session key específica del tenant
        const sessionKey = this.getSessionKey();
        const sesionLocal = localStorage.getItem(sessionKey);
        const sesionSession = sessionStorage.getItem(sessionKey);
        
        const sesionStr = sesionLocal || sesionSession;
        
        if (!sesionStr) return null;
        
        try {
            const sesion = JSON.parse(sesionStr);
            
            // Sesiones guardadas antes del token del servidor ya no sirven
            const camposRequeridos = ['id', 'username', 'rol_id', 'rol_codigo', 'rol_nombre', 'es_super_admin', 'permisos', 'token'];
            const faltanCampos = camposRequeridos.filter(campo => !(campo in sesion));
            
            if (faltanCampos.length > 0) {
                console.warn('⚠️ Sesión antigua detectada, faltan campos:', faltanCampos);
                this.limpiarSesion();
                
                if (typeof window.sistemaNotificaciones !== 'undefined') {
                    setTimeout(() => {
                        window.sistemaNotificaciones.mostrar(
                            'Por favor, inicia sesión nuevamente',
                            'info',
                            5000
                        );
                    }, 500);
                }
                
                return null;
            }
            
            return sesion;
        } catch {
            return null;
        }
    }

    // Actualiza datos del usuario en la sesión guardada (perfil), sin tocar el token
    actualizarDatosSesion(cambios) {
        const sesion = this.obtenerSesion();
        if (!sesion) return;
        const nueva = { ...sesion, ...cambios, token: sesion.token };
        const key = this.getSessionKey();
        if (localStorage.getItem(key)) {
            localStorage.setItem(key, JSON.stringify(nueva));
        } else {
            sessionStorage.setItem(key, JSON.stringify(nueva));
        }
    }

    // ¿El servidor sigue aceptando la sesión guardada?
    async verificarEnServidor() {
        if (!this.obtenerSesion()) return false;
        try {
            const result = await this.llamar('verificar');
            if (result.status === 401 || result.status === 403) return false;
            // El rol, sus permisos o los datos del perfil pudieron cambiar desde que inició sesión
            if (result.success && result.usuario) {
                const { nombre, apellido, email, telefono, rol_id, rol_codigo, rol_nombre, es_super_admin, permisos } = result.usuario;
                this.actualizarDatosSesion({ nombre, apellido, email, telefono, rol_id, rol_codigo, rol_nombre, es_super_admin, permisos });
            }
            // Ante un error de red no se cierra la sesión: la próxima llamada a la API lo resolverá
            return result.success || result.status >= 500 || !result.status;
        } catch (e) {
            return true;
        }
    }

    // La API respondió 401: la sesión venció o fue cerrada en otro lado. Pide la clave ahí mismo, sin perder lo que esté escrito.
    // Varias llamadas a la vez comparten la pregunta. Entrega true si se puede seguir.
    manejarSesionInvalida() {
        return this.renovando ??= this.renovarSesion().finally(() => { this.renovando = null; });
    }

    async renovarSesion() {
        const abierta = this.ultima && !document.getElementById('app-container')?.classList.contains('d-none');
        // Pudo renovarse mientras esta llamada iba en camino, o en otra ventana
        if (abierta && this.obtenerSesion()?.id === this.ultima.id && (await this.llamar('verificar').catch(() => null))?.success) return true;
        if (abierta && await this.pedirClave()) return true;
        this.limpiarSesion();
        window.location.reload();
        return false;
    }

    pedirClave() {
        const { username, recordar } = this.ultima;
        const ventana = document.createElement('dialog');
        ventana.className = 'sesion-vencida';
        ventana.setAttribute('aria-labelledby', 'sesion-vencida-titulo');
        ventana.innerHTML = `<form>
                <h5 id="sesion-vencida-titulo">La sesión venció</h5>
                <p>Lo que está escrito en la pantalla sigue ahí. Para continuar, escribir la contraseña de <strong></strong>.</p>
                <input type="text" name="username" autocomplete="username" hidden>
                <input type="password" name="password" class="form-control" autocomplete="current-password" aria-label="Contraseña" required autofocus>
                <div class="text-danger mt-2" role="alert"></div>
                <div class="d-flex justify-content-end gap-2 mt-3">
                    <button type="button" class="btn btn-outline-secondary">Salir</button>
                    <button type="submit" class="btn btn-primary">Continuar</button>
                </div>
            </form>`;
        ventana.querySelector('strong').textContent = ventana.querySelector('[name=username]').value = username;
        const [clave, aviso, salir, continuar] = ['[name=password]', '[role=alert]', '[type=button]', '[type=submit]'].map(s => ventana.querySelector(s));
        document.body.append(ventana);
        ventana.showModal();
        return new Promise(resolve => {
            const cerrar = ok => { ventana.remove(); resolve(ok); };
            ventana.addEventListener('cancel', e => e.preventDefault()); // con Escape se perdería lo escrito
            salir.onclick = () => cerrar(false);
            ventana.querySelector('form').onsubmit = async e => {
                e.preventDefault();
                continuar.disabled = true;
                aviso.textContent = '';
                try {
                    const r = await this.llamar('login', { username, password: clave.value, recordar });
                    if (r.success && r.token) {
                        this.guardarSesion(r.usuario, recordar, r.token);
                        return cerrar(true);
                    }
                    aviso.textContent = r.message || 'Contraseña incorrecta';
                } catch (error) {
                    aviso.textContent = 'No hay conexión con el servidor. Probar de nuevo';
                }
                continuar.disabled = false;
                clave.select();
            };
        });
    }
    
    // cfg: Método centralizado para limpiar sesión del tenant actual
    limpiarSesion() {
        const sessionKey = this.getSessionKey();
        localStorage.removeItem(sessionKey);
        sessionStorage.removeItem(sessionKey);
    }

    async cerrarSesion() {
        try {
            await this.llamar('logout');
        } catch (e) {
            console.warn('No se pudo avisar el cierre de sesión al servidor', e);
        }
        this.limpiarSesion();
        
        // Recargar página para mostrar login (sin el #restablecer si lo hubiera)
        window.location.hash = '';
        window.location.reload();
    }

    obtenerUsuario() {
        return this.obtenerSesion();
    }
    
    tienePermiso(modulo, accion) {
        const sesion = this.obtenerSesion();
        if (!sesion) return false;
        
        // Módulos solo para consulta, para todos (config/Permisos.php hace lo mismo)
        const soloConsulta = JSON.parse(window.CONFIGURACION_SISTEMA?.sistema?.soloConsulta || '[]');
        if (soloConsulta.includes(modulo) && ['crear', 'editar', 'eliminar', 'importar'].includes(accion)) return false;
        
        // Super admin tiene todos los permisos
        if (sesion.es_super_admin) return true;
        
        // Validar que permisos existe y es un array
        if (!sesion.permisos || !Array.isArray(sesion.permisos)) {
            return false;
        }
        
        // Verificar en array de permisos
        return sesion.permisos.some(p => 
            p.modulo === modulo && p.accion === accion
        );
    }

    obtenerModulosPermitidos() {
        const sesion = this.obtenerSesion();
        if (!sesion) return [];
        
        // Super admin ve todos
        if (sesion.es_super_admin) {
            return Object.keys(window.CONFIGURACION_SISTEMA?.modulos || {});
        }
        
        // Validar que permisos existe y es un array
        if (!sesion.permisos || !Array.isArray(sesion.permisos)) {
            console.warn('⚠️ Usuario sin permisos definidos');
            return [];
        }
        
        // Obtener módulos únicos donde tiene al menos permiso de 'ver'
        return [...new Set(
            sesion.permisos
                .filter(p => p.accion === 'ver')
                .map(p => p.modulo)
        )];
    }

    // ============================================
    // RECUPERAR CONTRASEÑA (2026-12-21)
    // ============================================

    // vista: 'login' | 'recuperar' | 'restablecer'
    mostrarVistaLogin(vista) {
        const vistas = {
            login: document.getElementById('vistaLogin'),
            recuperar: document.getElementById('vistaRecuperar'),
            restablecer: document.getElementById('vistaRestablecer')
        };
        Object.entries(vistas).forEach(([nombre, el]) => {
            if (el) el.classList.toggle('d-none', nombre !== vista);
        });
        if (vista === 'login' && window.location.hash.startsWith('#restablecer=')) {
            // Sacar el token de la barra de direcciones al volver al login
            history.replaceState(null, '', window.location.pathname + window.location.search);
        }
        const foco = { login: 'username', recuperar: 'recuperarIdentificador', restablecer: 'restablecerPassword' }[vista];
        setTimeout(() => document.getElementById(foco)?.focus(), 50);
    }

    mostrarMensaje(id, texto, tipo) {
        const el = document.getElementById(id);
        if (!el) return;
        el.textContent = texto;
        el.className = tipo === 'ok' ? 'login-ok' : 'login-error';
        el.classList.toggle('d-none', !texto);
    }

    async handleSolicitarRecuperacion(e) {
        e.preventDefault();
        const btn = document.getElementById('btnRecuperar');
        const identificador = document.getElementById('recuperarIdentificador').value.trim();
        this.mostrarMensaje('mensajeRecuperar', '', 'ok');

        if (!identificador) {
            this.mostrarMensaje('mensajeRecuperar', 'Ingrese su usuario o correo', 'error');
            return;
        }

        btn.disabled = true;
        btn.innerHTML = '<span class="spinner-border spinner-border-sm"></span> Enviando...';
        try {
            const result = await this.llamar('solicitar_recuperacion', { identificador });
            if (result.success) {
                this.mostrarMensaje('mensajeRecuperar', result.message, 'ok');
                document.getElementById('recuperarIdentificador').value = '';
            } else {
                this.mostrarMensaje('mensajeRecuperar', result.message || 'No se pudo procesar la solicitud', 'error');
            }
        } catch (error) {
            this.mostrarMensaje('mensajeRecuperar', 'Error de conexión. Intente nuevamente.', 'error');
        } finally {
            btn.disabled = false;
            btn.innerHTML = '<i class="bi bi-envelope"></i> Enviar enlace';
        }
    }

    // Llamado al cargar la página con #restablecer=TOKEN
    async iniciarRestablecer(token) {
        this.tokenRestablecer = token;
        this.mostrarVistaLogin('restablecer');
        const form = document.getElementById('restablecerForm');
        form.classList.add('d-none');
        this.mostrarMensaje('mensajeRestablecer', 'Verificando el enlace...', 'ok');

        try {
            const result = await this.llamar('validar_recuperacion', { token });
            if (result.success) {
                this.mostrarMensaje('mensajeRestablecer', '', 'ok');
                const usuario = document.getElementById('restablecerUsuario');
                if (usuario) usuario.textContent = result.username || '';
                form.classList.remove('d-none');
                document.getElementById('restablecerPassword')?.focus();
            } else {
                this.mostrarMensaje('mensajeRestablecer', result.message || 'El enlace no es válido', 'error');
            }
        } catch (error) {
            this.mostrarMensaje('mensajeRestablecer', 'Error de conexión. Intente nuevamente.', 'error');
        }
    }

    async handleRestablecer(e) {
        e.preventDefault();
        const btn = document.getElementById('btnRestablecer');
        const nueva = document.getElementById('restablecerPassword').value;
        const confirmar = document.getElementById('restablecerConfirmar').value;
        this.mostrarMensaje('mensajeRestablecer', '', 'ok');

        if (nueva.length < this.largoMinimoPassword) {
            this.mostrarMensaje('mensajeRestablecer', `La contraseña debe tener al menos ${this.largoMinimoPassword} caracteres`, 'error');
            return;
        }
        if (nueva !== confirmar) {
            this.mostrarMensaje('mensajeRestablecer', 'Las contraseñas no coinciden', 'error');
            return;
        }

        btn.disabled = true;
        btn.innerHTML = '<span class="spinner-border spinner-border-sm"></span> Guardando...';
        try {
            const result = await this.llamar('restablecer_password', {
                token: this.tokenRestablecer,
                password_nueva: nueva
            });
            if (result.success) {
                document.getElementById('restablecerForm').reset();
                document.getElementById('restablecerForm').classList.add('d-none');
                this.mostrarMensaje('mensajeRestablecer', result.message, 'ok');
                history.replaceState(null, '', window.location.pathname + window.location.search);
                this.tokenRestablecer = null;
            } else {
                this.mostrarMensaje('mensajeRestablecer', result.message || 'No se pudo cambiar la contraseña', 'error');
            }
        } catch (error) {
            this.mostrarMensaje('mensajeRestablecer', 'Error de conexión. Intente nuevamente.', 'error');
        } finally {
            btn.disabled = false;
            btn.innerHTML = '<i class="bi bi-check-circle"></i> Guardar contraseña';
        }
    }
}

// Instanciar auth globalmente
const auth = new Auth();

// Función global para cerrar sesión
async function logout() {
    const confirmar = await window.sistemaNotificaciones.confirmacion(
        '¿Está seguro que desea cerrar sesión?'
    );
    
    if (confirmar) {
        auth.cerrarSesion();
    }
}
