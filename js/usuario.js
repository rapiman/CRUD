// js/usuario.js - Sistema completo de gestión de usuario

// ============================================
// VER PERFIL
// ============================================
function abrirPerfil() {
    if (window.disenador?.salir(abrirPerfil)) return;
    if (window.ficha?.salir(abrirPerfil)) return;
    window.ficha?.entrar(null);
    const usuario = auth.obtenerUsuario();
    if (!usuario) {
        mostrarNotificacion('No hay sesión activa', 'error');
        return;
    }
    
    const badgeRol = usuario.es_super_admin 
        ? '<span class="badge bg-danger fs-6">⭐ ' + panelInicio.escapar(usuario.rol_nombre) + '</span>'
        : '<span class="badge bg-primary fs-6">' + panelInicio.escapar(usuario.rol_nombre) + '</span>';
    
    const contenido = document.getElementById('contenido-modulo');
    if (!contenido) return;
    
    contenido.innerHTML = `
        <div class="container-fluid">
            <div class="row">
                <div class="col-12">
                    <div class="card">
                        <div class="card-header bg-primary text-white">
                            <h4 class="mb-0">
                                <i class="bi bi-person-circle me-2"></i>
                                Mi Perfil
                            </h4>
                        </div>
                        <div class="card-body">
                            <div class="row">
                                <div class="col-md-6">
                                    <div class="mb-3">
                                        <label class="form-label fw-bold">
                                            <i class="bi bi-person-badge me-2"></i>Usuario
                                        </label>
                                        <p class="form-control-plaintext">${panelInicio.escapar(usuario.username)}</p>
                                    </div>
                                    <div class="mb-3">
                                        <label class="form-label fw-bold">
                                            <i class="bi bi-person me-2"></i>Nombre Completo
                                        </label>
                                        <p class="form-control-plaintext">${panelInicio.escapar(`${usuario.nombre} ${usuario.apellido}`)}</p>
                                    </div>
                                    <div class="mb-3">
                                        <label class="form-label fw-bold">
                                            <i class="bi bi-envelope me-2"></i>Email
                                        </label>
                                        <p class="form-control-plaintext">${panelInicio.escapar(usuario.email || 'No especificado')}</p>
                                    </div>
                                </div>
                                <div class="col-md-6">
                                    <div class="mb-3">
                                        <label class="form-label fw-bold">
                                            <i class="bi bi-shield-check me-2"></i>Rol
                                        </label>
                                        <p class="form-control-plaintext">
                                            ${badgeRol}
                                        </p>
                                    </div>
                                    <div class="mb-3">
                                        <label class="form-label fw-bold">
                                            <i class="bi bi-hash me-2"></i>ID de Usuario
                                        </label>
                                        <p class="form-control-plaintext">${usuario.id}</p>
                                    </div>
                                    <div class="mb-3">
                                        <label class="form-label fw-bold">
                                            <i class="bi bi-telephone me-2"></i>Teléfono
                                        </label>
                                        <p class="form-control-plaintext">${panelInicio.escapar(usuario.telefono || 'No especificado')}</p>
                                    </div>
                                    <div class="mb-3">
                                        <label class="form-label fw-bold">
                                            <i class="bi bi-key me-2"></i>Permisos
                                        </label>
                                        <p class="form-control-plaintext">
                                            ${usuario.es_super_admin 
                                                ? '<span class="badge bg-warning text-dark">Acceso Total</span>'
                                                : `<span class="badge bg-info">${usuario.permisos.length} permisos asignados</span>`
                                            }
                                        </p>
                                    </div>
                                </div>
                            </div>
                            <hr>
                            <div class="d-flex gap-2">
                                <button class="btn btn-primary" onclick="editarPerfil()">
                                    <i class="bi bi-pencil-square me-2"></i>
                                    Editar Perfil
                                </button>
                                <button class="btn btn-warning" onclick="cambiarPassword()">
                                    <i class="bi bi-key me-2"></i>
                                    Cambiar Contraseña
                                </button>
                                <button class="btn btn-info" onclick="verPermisosDetalle()">
                                    <i class="bi bi-shield-lock me-2"></i>
                                    Ver Mis Permisos
                                </button>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    `;
}

// ============================================
// EDITAR PERFIL
// ============================================
function editarPerfil() {
    const usuario = auth.obtenerUsuario();
    if (!usuario) {
        mostrarNotificacion('No hay sesión activa', 'error');
        return;
    }

    if (window.modalManager && typeof window.modalManager.abrirModalEditar === 'function') {
        window.modalManager.abrirModalEditar('perfil_usuario', usuario.id);
        return;
    }

    if (typeof editar === 'function') {
        editar('perfil_usuario', usuario.id);
        return;
    }

    mostrarNotificacion('No se pudo abrir el formulario de perfil', 'error');
}

// ============================================
// CAMBIAR CONTRASEÑA
// ============================================
function cambiarPassword() {
    const modal = crearModalCambiarPassword();
    document.body.insertAdjacentHTML('beforeend', modal);
    
    const modalElement = new bootstrap.Modal(document.getElementById('modalCambiarPassword'));
    modalElement.show();
    
    document.getElementById('modalCambiarPassword').addEventListener('hidden.bs.modal', function() {
        this.remove();
    });
    
    document.getElementById('formCambiarPassword').addEventListener('submit', async function(e) {
        e.preventDefault();
        await guardarNuevaPassword();
    });
}

function crearModalCambiarPassword() {
    return `
        <div class="modal fade" id="modalCambiarPassword" tabindex="-1">
            <div class="modal-dialog">
                <div class="modal-content">
                    <div class="modal-header bg-warning text-dark">
                        <h5 class="modal-title">
                            <i class="bi bi-key me-2"></i>
                            Cambiar Contraseña
                        </h5>
                        <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                    </div>
                    <div class="modal-body">
                        <form id="formCambiarPassword">
                            <div class="mb-3">
                                <label class="form-label fw-bold required">Contraseña Actual</label>
                                <div class="input-group">
                                    <input type="password" class="form-control" id="password_actual" required>
                                    <button class="btn btn-outline-secondary" type="button" onclick="togglePassword('password_actual')">
                                        <i class="bi bi-eye"></i>
                                    </button>
                                </div>
                            </div>
                            <div class="mb-3">
                                <label class="form-label fw-bold required">Nueva Contraseña</label>
                                <div class="input-group">
                                    <input type="password" class="form-control" id="password_nueva" required minlength="8" maxlength="72" autocomplete="new-password">
                                    <button class="btn btn-outline-secondary" type="button" onclick="togglePassword('password_nueva')">
                                        <i class="bi bi-eye"></i>
                                    </button>
                                </div>
                                <small class="text-muted">Mínimo 8 caracteres. Se cerrarán sus otras sesiones abiertas.</small>
                            </div>
                            <div class="mb-3">
                                <label class="form-label fw-bold required">Confirmar Nueva Contraseña</label>
                                <div class="input-group">
                                    <input type="password" class="form-control" id="password_confirmar" required minlength="8" maxlength="72" autocomplete="new-password">
                                    <button class="btn btn-outline-secondary" type="button" onclick="togglePassword('password_confirmar')">
                                        <i class="bi bi-eye"></i>
                                    </button>
                                </div>
                            </div>
                            <div id="password_error" class="alert alert-danger d-none"></div>
                        </form>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">
                            <i class="bi bi-x-circle me-2"></i>Cancelar
                        </button>
                        <button type="submit" form="formCambiarPassword" class="btn btn-warning" id="btnCambiarPassword">
                            <i class="bi bi-check-circle me-2"></i>Cambiar Contraseña
                        </button>
                    </div>
                </div>
            </div>
        </div>
    `;
}

async function guardarNuevaPassword() {
    const usuario = auth.obtenerUsuario();
    const btnCambiar = document.getElementById('btnCambiarPassword');
    const errorDiv = document.getElementById('password_error');
    
    const passwordActual = document.getElementById('password_actual').value;
    const passwordNueva = document.getElementById('password_nueva').value;
    const passwordConfirmar = document.getElementById('password_confirmar').value;

    errorDiv.classList.add('d-none');

    // Validaciones
    if (passwordNueva.length < 8) {
        errorDiv.textContent = 'La contraseña debe tener al menos 8 caracteres';
        errorDiv.classList.remove('d-none');
        return;
    }

    if (passwordNueva !== passwordConfirmar) {
        errorDiv.textContent = 'Las contraseñas no coinciden';
        errorDiv.classList.remove('d-none');
        return;
    }

    btnCambiar.disabled = true;
    btnCambiar.innerHTML = '<span class="spinner-border spinner-border-sm me-2"></span>Cambiando...';

    try {
        // 2026-12-21: el servidor verifica la contraseña actual y toma el usuario de la sesión
        const cambiarResult = await auth.llamar('cambiar_password', {
            password_actual: passwordActual,
            password_nueva: passwordNueva
        });

        if (cambiarResult.status === 401) {
            auth.manejarSesionInvalida();
            return;
        }

        if (cambiarResult.success) {
            mostrarNotificacion('Contraseña cambiada correctamente', 'success');
            bootstrap.Modal.getInstance(document.getElementById('modalCambiarPassword')).hide();
        } else {
            errorDiv.textContent = cambiarResult.message || 'Error al cambiar contraseña';
            errorDiv.classList.remove('d-none');
        }
    } catch (error) {
        console.error('Error:', error);
        errorDiv.textContent = 'Error de conexión';
        errorDiv.classList.remove('d-none');
    } finally {
        btnCambiar.disabled = false;
        btnCambiar.innerHTML = '<i class="bi bi-check-circle me-2"></i>Cambiar Contraseña';
    }
}

// ============================================
// CONFIGURACIÓN
// ============================================
function abrirConfiguracion() {
    if (window.disenador?.salir(abrirConfiguracion)) return;
    if (window.ficha?.salir(abrirConfiguracion)) return;
    window.ficha?.entrar(null);
    const configuracion = obtenerConfiguracionLocal();
    
    const contenido = document.getElementById('contenido-modulo');
    if (!contenido) return;
    
    contenido.innerHTML = `
        <div class="container-fluid">
            <div class="row">
                <div class="col-12">
                    <div class="card">
                        <div class="card-header bg-primary text-white">
                            <h4 class="mb-0">
                                <i class="bi bi-gear-fill me-2"></i>
                                Configuración del Usuario
                            </h4>
                        </div>
                        <div class="card-body">
                            <h5 class="mb-3">
                                <i class="bi bi-palette me-2"></i>
                                Apariencia
                            </h5>
                            <div class="row">
                                <div class="col-md-6">
                                    <div class="mb-3">
                                        <label class="form-label fw-bold">Tema</label>
                                        <select class="form-select" id="config_tema">
                                            <option value="claro" ${configuracion.tema === 'claro' ? 'selected' : ''}>
                                                <i class="bi bi-sun"></i> Claro
                                            </option>
                                            <option value="oscuro" ${configuracion.tema === 'oscuro' ? 'selected' : ''}>
                                                <i class="bi bi-moon"></i> Oscuro
                                            </option>
                                            <option value="auto" ${configuracion.tema === 'auto' ? 'selected' : ''}>
                                                <i class="bi bi-circle-half"></i> Automático
                                            </option>
                                        </select>
                                    </div>
                                </div>
                                <div class="col-md-6">
                                    <div class="mb-3">
                                        <label class="form-label fw-bold">Tamaño de Fuente</label>
                                        <select class="form-select" id="config_fuente">
                                            <option value="pequeña" ${configuracion.fuente === 'pequeña' ? 'selected' : ''}>Pequeña</option>
                                            <option value="normal" ${configuracion.fuente === 'normal' ? 'selected' : ''}>Normal</option>
                                            <option value="grande" ${configuracion.fuente === 'grande' ? 'selected' : ''}>Grande</option>
                                        </select>
                                    </div>
                                </div>
                            </div>
                            
                            <hr>
                            
                            <h5 class="mb-3">
                                <i class="bi bi-globe me-2"></i>
                                Regional
                            </h5>
                            <div class="row">
                                <div class="col-md-6">
                                    <div class="mb-3">
                                        <label class="form-label fw-bold">Idioma</label>
                                        <select class="form-select" id="config_idioma">
                                            <option value="es" ${configuracion.idioma === 'es' ? 'selected' : ''}>Español</option>
                                            <option value="en" ${configuracion.idioma === 'en' ? 'selected' : ''}>English</option>
                                        </select>
                                    </div>
                                </div>
                                <div class="col-md-6">
                                    <div class="mb-3">
                                        <label class="form-label fw-bold">Zona Horaria</label>
                                        <select class="form-select" id="config_zona">
                                            <option value="America/Santiago" ${configuracion.zona === 'America/Santiago' ? 'selected' : ''}>Santiago (Chile)</option>
                                            <option value="America/Buenos_Aires">Buenos Aires (Argentina)</option>
                                            <option value="America/Bogota">Bogotá (Colombia)</option>
                                        </select>
                                    </div>
                                </div>
                            </div>
                            
                            <hr>
                            
                            <h5 class="mb-3">
                                <i class="bi bi-bell me-2"></i>
                                Notificaciones
                            </h5>
                            <div class="form-check form-switch mb-2">
                                <input class="form-check-input" type="checkbox" id="config_notificaciones" 
                                       ${configuracion.notificaciones ? 'checked' : ''}>
                                <label class="form-check-label" for="config_notificaciones">
                                    Activar notificaciones del sistema
                                </label>
                            </div>
                            <div class="form-check form-switch mb-2">
                                <input class="form-check-input" type="checkbox" id="config_sonido" 
                                       ${configuracion.sonido ? 'checked' : ''}>
                                <label class="form-check-label" for="config_sonido">
                                    Reproducir sonido en notificaciones
                                </label>
                            </div>
                            
                            <hr>
                            
                            <h5 class="mb-3">
                                <i class="bi bi-table me-2"></i>
                                Tablas
                            </h5>
                            <div class="row">
                                <div class="col-md-6">
                                    <div class="mb-3">
                                        <label class="form-label fw-bold">Registros por página</label>
                                        <select class="form-select" id="config_registros">
                                            <option value="10" ${configuracion.registrosPorPagina === 10 ? 'selected' : ''}>10</option>
                                            <option value="25" ${configuracion.registrosPorPagina === 25 ? 'selected' : ''}>25</option>
                                            <option value="50" ${configuracion.registrosPorPagina === 50 ? 'selected' : ''}>50</option>
                                            <option value="100" ${configuracion.registrosPorPagina === 100 ? 'selected' : ''}>100</option>
                                        </select>
                                    </div>
                                </div>
                            </div>
                            
                            <hr>
                            
                            <div class="d-flex gap-2">
                                <button class="btn btn-success" onclick="guardarConfiguracion()">
                                    <i class="bi bi-save me-2"></i>
                                    Guardar Cambios
                                </button>
                                <button class="btn btn-outline-secondary" onclick="restaurarConfiguracion()">
                                    <i class="bi bi-arrow-counterclockwise me-2"></i>
                                    Restaurar Valores por Defecto
                                </button>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    `;
}

function obtenerConfiguracionLocal() {
    const configStr = localStorage.getItem('user_config');
    if (configStr) {
        try {
            return JSON.parse(configStr);
        } catch {
            return getConfiguracionDefecto();
        }
    }
    return getConfiguracionDefecto();
}

function getConfiguracionDefecto() {
    return {
        tema: 'claro',
        fuente: 'normal',
        idioma: 'es',
        zona: 'America/Santiago',
        notificaciones: true,
        sonido: false,
        registrosPorPagina: 10
    };
}

function guardarConfiguracion() {
    const config = {
        tema: document.getElementById('config_tema').value,
        fuente: document.getElementById('config_fuente').value,
        idioma: document.getElementById('config_idioma').value,
        zona: document.getElementById('config_zona').value,
        notificaciones: document.getElementById('config_notificaciones').checked,
        sonido: document.getElementById('config_sonido').checked,
        registrosPorPagina: parseInt(document.getElementById('config_registros').value)
    };

    localStorage.setItem('user_config', JSON.stringify(config));
    
    // Aplicar configuración
    aplicarConfiguracion(config);
    
    mostrarNotificacion('Configuración guardada correctamente', 'success');
}

function aplicarConfiguracion(config) {
    // Aplicar tema
    if (config.tema === 'oscuro') {
        document.body.classList.add('tema-oscuro');
    } else {
        document.body.classList.remove('tema-oscuro');
    }
    
    // Aplicar tamaño de fuente
    document.documentElement.style.fontSize = config.fuente === 'pequeña' ? '14px' : 
                                               config.fuente === 'grande' ? '18px' : '16px';
}

async function restaurarConfiguracion() {
    const confirmar = await window.sistemaNotificaciones.confirmacion(
        '¿Está seguro de restaurar la configuración por defecto?'
    );
    
    if (confirmar) {
        localStorage.removeItem('user_config');
        mostrarNotificacion('Configuración restaurada', 'success');
        setTimeout(() => abrirConfiguracion(), 500);
    }
}

// ============================================
// UTILIDADES
// ============================================
function togglePassword(inputId) {
    const input = document.getElementById(inputId);
    const button = input.nextElementSibling;
    const icon = button.querySelector('i');
    
    if (input.type === 'password') {
        input.type = 'text';
        icon.classList.remove('bi-eye');
        icon.classList.add('bi-eye-slash');
    } else {
        input.type = 'password';
        icon.classList.remove('bi-eye-slash');
        icon.classList.add('bi-eye');
    }
}

function validarEmail(email) {
    const regex = /^[^\s@]+@[^\s@]+\.[^\s@]+$/;
    return regex.test(email);
}

// ============================================
// VER PERMISOS DETALLADOS
// ============================================
function verPermisosDetalle() {
    const usuario = auth.obtenerUsuario();
    if (!usuario) {
        mostrarNotificacion('No hay sesión activa', 'error');
        return;
    }

    const modal = crearModalPermisosDetalle(usuario);
    document.body.insertAdjacentHTML('beforeend', modal);
    
    const modalElement = new bootstrap.Modal(document.getElementById('modalPermisosDetalle'));
    modalElement.show();
    
    // Evento para limpiar modal al cerrar
    document.getElementById('modalPermisosDetalle').addEventListener('hidden.bs.modal', function() {
        this.remove();
    });
}

function crearModalPermisosDetalle(usuario) {
    let contenidoPermisos = '';
    
    if (usuario.es_super_admin) {
        // Super Admin - Acceso Total
        contenidoPermisos = `
            <div class="alert alert-warning d-flex align-items-center mb-4">
                <i class="bi bi-shield-fill-exclamation fs-1 me-3"></i>
                <div>
                    <h5 class="alert-heading mb-1">Acceso Total de Super Administrador</h5>
                    <p class="mb-0">Como Super Administrador, tienes acceso completo a todos los módulos y funcionalidades del sistema sin restricciones.</p>
                </div>
            </div>
        `;
    } else {
        // Usuario normal - Permisos específicos
        if (!usuario.permisos || usuario.permisos.length === 0) {
            contenidoPermisos = `
                <div class="alert alert-info">
                    <i class="bi bi-info-circle me-2"></i>
                    No tienes permisos asignados actualmente. Contacta con un administrador.
                </div>
            `;
        } else {
            // Agrupar permisos por módulo
            const permisosPorModulo = {};
            usuario.permisos.forEach(permiso => {
                if (!permisosPorModulo[permiso.modulo]) {
                    permisosPorModulo[permiso.modulo] = [];
                }
                permisosPorModulo[permiso.modulo].push(permiso.accion);
            });

            // Generar HTML para cada módulo
            contenidoPermisos = '<div class="row">';
            Object.entries(permisosPorModulo).sort().forEach(([modulo, acciones]) => {
                const moduloConfig = window.CONFIGURACION_SISTEMA?.modulos?.[modulo] || {};
                const nombreModulo = moduloConfig.plural || modulo;
                const iconoModulo = moduloConfig.icono || 'bi-square';
                
                contenidoPermisos += `
                    <div class="col-md-6 mb-3">
                        <div class="card h-100">
                            <div class="card-body">
                                <h6 class="card-title mb-3">
                                    <i class="${iconoModulo} me-2"></i>
                                    ${panelInicio.escapar(nombreModulo)}
                                </h6>
                                <div class="d-flex flex-wrap gap-1">
                                    ${acciones.sort().map(accion => {
                                        const claseBadge = obtenerClaseBadgeAccion(accion);
                                        const iconoAccion = obtenerIconoAccion(accion);
                                        return `
                                            <span class="badge ${claseBadge}">
                                                <i class="${iconoAccion} me-1"></i>
                                                ${capitalizarPrimeraLetra(accion)}
                                            </span>
                                        `;
                                    }).join('')}
                                </div>
                            </div>
                        </div>
                    </div>
                `;
            });
            contenidoPermisos += '</div>';
        }
    }

    return `
        <div class="modal fade" id="modalPermisosDetalle" tabindex="-1">
            <div class="modal-dialog modal-xl modal-dialog-scrollable">
                <div class="modal-content">
                    <div class="modal-header bg-info text-white">
                        <h5 class="modal-title">
                            <i class="bi bi-shield-lock me-2"></i>
                            Mis Permisos Detallados
                        </h5>
                        <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
                    </div>
                    <div class="modal-body">
                        <div class="mb-3">
                            <h6>
                                <i class="bi bi-person-badge me-2"></i>
                                Usuario: <span class="text-primary">${panelInicio.escapar(`${usuario.nombre} ${usuario.apellido}`)}</span>
                            </h6>
                            <h6>
                                <i class="bi bi-shield-check me-2"></i>
                                Rol: <span class="badge ${usuario.es_super_admin ? 'bg-danger' : 'bg-primary'}">
                                    ${panelInicio.escapar(usuario.rol_nombre)}
                                </span>
                            </h6>
                        </div>
                        <hr>
                        ${contenidoPermisos}
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">
                            <i class="bi bi-x-circle me-2"></i>Cerrar
                        </button>
                    </div>
                </div>
            </div>
        </div>
    `;
}

function obtenerClaseBadgeAccion(accion) {
    const mapaClases = {
        'ver': 'bg-primary',
        'crear': 'bg-success',
        'editar': 'bg-warning text-dark',
        'eliminar': 'bg-danger',
        'exportar': 'bg-info',
        'compartir': 'bg-info',
        'avanzado': 'bg-info',
        'auditoria': 'bg-info',
        'importar': 'bg-secondary'
    };
    return mapaClases[accion.toLowerCase()] || 'bg-secondary';
}

function obtenerIconoAccion(accion) {
    const mapaIconos = {
        'ver': 'bi-eye',
        'crear': 'bi-plus-circle',
        'editar': 'bi-pencil',
        'eliminar': 'bi-trash',
        'exportar': 'bi-download',
        'compartir': 'bi-people',
        'avanzado': 'bi-code',
        'auditoria': 'bi-clock-history',
        'importar': 'bi-upload'
    };
    return mapaIconos[accion.toLowerCase()] || 'bi-check-circle';
}

function capitalizarPrimeraLetra(texto) {
    return texto.charAt(0).toUpperCase() + texto.slice(1).toLowerCase();
}

function actualizarNavbar() {
    const navbar = document.querySelector('.navbar');
    if (navbar && typeof generadorHTML !== 'undefined') {
        const nuevoNavbar = generadorHTML.generarNavbar();
        navbar.outerHTML = nuevoNavbar;
    }
}

// ============================================
// HACER DISPONIBLES GLOBALMENTE
// ============================================
window.abrirPerfil = abrirPerfil;
window.abrirConfiguracion = abrirConfiguracion;
window.editarPerfil = editarPerfil;
window.cambiarPassword = cambiarPassword;
window.verPermisosDetalle = verPermisosDetalle;
window.guardarConfiguracion = guardarConfiguracion;
window.restaurarConfiguracion = restaurarConfiguracion;
window.togglePassword = togglePassword;
window.guardarNuevaPassword = guardarNuevaPassword;

// Aplicar configuración al cargar
document.addEventListener('DOMContentLoaded', () => {
    const config = obtenerConfiguracionLocal();
    aplicarConfiguracion(config);
});