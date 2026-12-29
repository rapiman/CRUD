// generador-html.js - Generador dinámico totalmente configurable

// ============================================================================
// cfg: CONFIGURACIÓN HARDCODEADA (fallback si no viene de BD)
// TODO: Mover estos valores a cfg_sistema en la base de datos
// ============================================================================
const GENERADOR_CONFIG_DEFAULT = {
    modal: {
        animacion: 'fade',
        tamanio: 'modal-lg',
        backdrop: 'true',
        keyboard: 'true',
        centrado: 'true',
        'configuracion.mostrarIconoTitulo': 'true',
        'botones.cancelar.icono': 'bi-x-circle',
        'botones.cancelar.texto': 'Cancelar',
        'botones.guardar.icono': 'bi-check-circle',
        'botones.guardar.texto': 'Guardar'
    },
    tablas: {
        'configuracionGlobal.pagination': 'true',
        'configuracionGlobal.search': 'true',
        'configuracionGlobal.showRefresh': 'true',
        'configuracionGlobal.showColumns': 'true',
        'configuracionGlobal.sortName': 'id',
        'configuracionGlobal.sortOrder': 'desc',
        'configuracionGlobal.pageSize': '10',
        'configuracionGlobal.pageList': '10,25,50,100',
        'clases.tabla': 'table table-hover',
        'clases.cabecera': 'table-dark'
    },
    ui: {
        'layout.footer.mostrar': 'true',
        'layout.footer.fijo': 'false'
    },
    sistema: {
        nombre: 'Sistema',
        version: '1.0.0'
    }
};
// ============================================================================

// Formatos que ofrece el diseñador para un texto. Los revisa también config/Validar.php
const FORMATOS_CAMPO = {
    '^[0-9]+$': 'Solo números',
    '^[A-Za-zÁÉÍÓÚÜÑáéíóúüñ ]+$': 'Solo letras',
    '^[A-Za-z0-9]+$': 'Solo letras sin tilde y números, sin espacios'
};

/** Un número como lo pide su campo: formato "dinero" y decimales. null si el campo no pide nada, y se ve como está escrito. */
function formatoNumero(campo, valor) {
    const { formato, decimales } = campo?.validations || {};
    if ((!formato && decimales === undefined) || valor === null || valor === undefined || valor === '' || isNaN(valor)) return null;
    const n = Number(valor), texto = Math.abs(n).toLocaleString('es-CL', { useGrouping: true, minimumFractionDigits: decimales ?? 0, maximumFractionDigits: decimales ?? 6 });
    return `${n < 0 && /[1-9]/.test(texto) ? '-' : ''}${formato === 'dinero' ? '$ ' : ''}${texto}`;
}

/** La misma cuenta que hace la base (config/Formula.php). "valor" entrega el dato de un campo. null si no hay resultado. */
function calcularFormula(formula, valor) {
    const piezas = formula.split(' '), usados = piezas.filter(p => p[0] === '[').map(p => valor(p.slice(1, -1)));
    const vacio = v => v === null || v === undefined || v === '' || isNaN(v);
    if (usados.every(vacio)) return null;
    let i = 0;
    const factor = () => {
        const p = piezas[i++];
        if (p === '-') { const x = factor(); return x === null ? null : -x; }
        if (p === '(') { const x = suma(); i++; return x; }
        if (p[0] !== '[') return Number(p);
        const v = valor(p.slice(1, -1));
        return vacio(v) ? 0 : Number(v);
    };
    const producto = () => {
        let x = factor();
        while (['*', '/'].includes(piezas[i])) {
            const por = piezas[i++] === '*', y = factor();
            x = x === null || y === null || (!por && y === 0) ? null : por ? x * y : x / y;
        }
        return x;
    };
    const suma = () => {
        let x = producto();
        while (['+', '-'].includes(piezas[i])) {
            const mas = piezas[i++] === '+', y = producto();
            x = x === null || y === null ? null : mas ? x + y : x - y;
        }
        return x;
    };
    const total = suma();
    return total === null ? null : Number(total.toFixed(6));
}

/** Los campos calculados siguen lo que se va escribiendo. Los de una fila miran solo esa fila. */
function recalcular(lugar) {
    const grupo = e => e.closest('[id$="-form-fields"]') || e.closest('form');
    lugar?.querySelectorAll('[data-formula]').forEach(e => {
        if (grupo(e) !== lugar) return;
        const campo = JSON.parse(e.dataset.formula), entradas = [...lugar.querySelectorAll('input[name]')].filter(x => grupo(x) === lugar);
        const v = calcularFormula(campo.formula, n => { const x = entradas.find(x => x.name === n); return x ? x.value : campo.datos[n]; });
        e.textContent = formatoNumero(campo, v) ?? v ?? '-';
    });
}
document.addEventListener('input', e => recalcular(e.target.closest?.('[id$="-form-fields"]') || e.target.closest?.('form')));

class GeneradorHTML {
    constructor() {
        this.config = null;
        this.inicializar();
    }

    inicializar() {
        if (typeof CONFIGURACION_SISTEMA !== 'undefined') {
            this.config = CONFIGURACION_SISTEMA;
            console.log('✅ GeneradorHTML inicializado con configuración completa');
        } else {
            console.error('❌ CONFIGURACION_SISTEMA no encontrada');
        }
    }

    // ===== GENERADORES DE ESTRUCTURA PRINCIPAL =====
	generarNavbar() {
		const branding = this.config.branding;
		const navegacion = this.config.navegacion;
		
		// Filtrar items por tipo desde el array plano
		const menuPrincipal = navegacion.items ? 
			navegacion.items.filter(item => item.tipo === 'principal') : [];

		return `
			<nav class="navbar navbar-expand-lg navbar-light bg-white fixed-top shadow-sm border-bottom">
				<div class="container-fluid">
					<!-- Brand -->
					<a class="navbar-brand fw-bold d-flex align-items-center" href="#">
						<i class="${branding.logo} me-2"></i>
						<span class="d-none d-sm-inline">${branding.nombre}</span>
						<span class="d-inline d-sm-none">${branding.nombreCorto || 'MM'}</span>
					</a>
					
					${window.avisos?.html() || ''}

					<!-- Botón hamburguesa para móvil -->
					<button class="navbar-toggler" type="button" data-bs-toggle="collapse" 
							data-bs-target="#navbarContent" aria-controls="navbarContent" 
							aria-expanded="false" aria-label="Toggle navigation"
							onclick="toggleNavbarOverlay()">
						<span class="navbar-toggler-icon"></span>
					</button>
					
					<!-- Contenido colapsable del navbar -->
					<div class="collapse navbar-collapse" id="navbarContent">
						<!-- Menú de navegación principal -->
						<ul class="navbar-nav me-auto mb-2 mb-lg-0">
							${menuPrincipal.map(item => `
								<li class="nav-item">
									<a class="nav-link" href="${item.url}"
									   onclick="cerrarNavbarMovil()">
										<i class="${item.icono} me-1"></i>
										${item.nombre}
									</a>
								</li>
							`).join('')}
						</ul>
						
						<!-- Divider -->
						<hr class="d-lg-none my-2">
						
						<!-- cfg: Menú de módulos (SOLO en móvil dentro del navbar) -->
						<!-- Usa la misma estructura de grupos que el sidebar -->
						<div class="d-lg-none mb-3" id="menu-movil">
							${this.generarMenuLateralParaNavbar()}
						</div>
						
						<!-- Divider -->
						<hr class="d-lg-none my-2">
						
						<!-- Menú de usuario -->
						${this.generarMenuUsuarioResponsive()}
					</div>
				</div>
			</nav>
		`;
	}
	
	// Roles, Módulos, Acceso de IA y Auditoría, si la persona puede verlas. Van en el grupo de Usuarios; sin ese grupo, al final del menú
	itemsAdministracion(clase, grupo = null) {
		const conUsuarios = (this.config.estructuraMenu || []).find(g => g.submenus.includes('usuarios') && this.config.modulos.usuarios && auth?.obtenerModulosPermitidos()?.includes('usuarios'));
		if (conUsuarios?.id !== grupo?.id) return '';
		return (window.roles?.itemMenu(clase, grupo?.id) || '') + (window.modulos?.itemMenu(clase, grupo?.id) || '') + (window.accesoIA?.itemMenu(clase, grupo?.id) || '') + (window.auditoria?.itemMenu(clase) || '');
	}

	// cfg: Generar menú lateral para el navbar (móvil) - MISMA ESTRUCTURA QUE SIDEBAR
	generarMenuLateralParaNavbar() {
		const estructuraMenu = this.config.estructuraMenu || [];
		const modulosPermitidos = auth?.obtenerModulosPermitidos() || [];
		let menuHTML = window.panelInicio?.itemMenu('nav-link ps-3') || '';
		
		estructuraMenu.forEach((grupo) => {
			// Filtrar submenús según permisos
			const submenusPermitidos = grupo.submenus.filter(moduloId => 
				modulosPermitidos.includes(moduloId)
			);
			
			// Solo mostrar grupo si tiene submenús permitidos
			if (submenusPermitidos.length === 0) return;
			
			// cfg: Header del grupo en móvil
			menuHTML += `
				<div class="navbar-nav-group">
					<h6 class="text-muted mb-1 mt-2 px-3 d-flex align-items-center">
						<i class="${grupo.icono} me-2"></i>
						${grupo.nombre}
					</h6>
					<ul class="navbar-nav">
			`;
			
			// Items del submenú - SOLO LOS PERMITIDOS
			submenusPermitidos.forEach((moduloId) => {
				const moduloConfig = this.config.modulos[moduloId];
				
				if (!moduloConfig) {
					console.warn(`⚠️ No se encontró configuración para: ${moduloId}`);
					return;
				}
				
				menuHTML += `
					<li class="nav-item">
						<a href="#" 
						   class="nav-link ps-4" 
						   data-modulo="${moduloId}"
						   data-grupo="${grupo.id}"
						   onclick="cargarModuloMenu('${moduloId}'); 
									document.getElementById('navbarContent').classList.remove('show');
									return false;">
							<i class="${moduloConfig.icono || 'bi bi-box'} me-2"></i>
							${moduloConfig.plural}
						</a>
					</li>
				`;
			});
			
			menuHTML += `<li class="nav-item">${this.itemsAdministracion('nav-link ps-4', grupo)}</li>
					</ul>
				</div>
			`;
		});
		menuHTML += this.itemsAdministracion('nav-link ps-3');
		
		return menuHTML;
	}
		
	generarMenuModulosNavbar() {
		if (!this.config || !this.config.modulos) {
			return '';
		}

		const modulos = Object.keys(this.config.modulos);
		let menuHTML = '';
		
		modulos.forEach((modulo) => {
			const moduloConfig = this.config.modulos[modulo];
			const tabId = this.convertirModuloATabId(modulo);
			
			menuHTML += `
				<li class="nav-item">
					<a class="nav-link text-white" href="#" 
					   onclick="cargarModuloDesdeNavbar('${modulo}'); cerrarNavbarMovil(); return false;">
						<i class="${moduloConfig.icono || 'bi bi-box'} me-1"></i>
						${moduloConfig.plural}
					</a>
				</li>
			`;
		});

		return menuHTML;
	}

	generarMenuUsuarioResponsive() {
		const navegacion = this.config.navegacion;
		
		// Filtrar items por tipo desde el array plano
		const menuUsuario = navegacion.items ? 
			navegacion.items.filter(item => item.tipo === 'usuario') : [];
		
		// Obtener usuario de la sesión actual
		const usuario = this.obtenerUsuarioSesion();
		
		// Si no hay usuario en sesión, usar valores por defecto
		if (!usuario) {
			return `
				<ul class="navbar-nav">
					<li class="nav-item">
						<a class="nav-link" href="login.html">
							<i class="bi bi-box-arrow-in-right"></i>
							Iniciar Sesión
						</a>
					</li>
				</ul>
			`;
		}
		
		// Formatear el rol para mostrar
		const rolTexto = this.formatearRol(usuario.rol);

		return `
			<ul class="navbar-nav">
				<!-- Menú de usuario en escritorio -->
				<li class="nav-item dropdown d-none d-lg-block">
					<a class="nav-link dropdown-toggle d-flex align-items-center py-2" href="#" 
					   role="button" data-bs-toggle="dropdown" aria-expanded="false">
						<i class="${usuario.avatar || 'bi bi-person-circle'} me-2 fs-5"></i>
						<div class="d-flex flex-column align-items-start">
							<span class="fw-semibold nombre-usuario">${this.escaparHTML(usuario.nombre)}</span>
							<small class="text-muted" style="font-size: 0.75rem; line-height: 1;">${this.escaparHTML(rolTexto)}</small>
						</div>
					</a>
					<ul class="dropdown-menu dropdown-menu-end">
						${menuUsuario.map(item => {
							if (item.separador) {
								return '<li><hr class="dropdown-divider"></li>';
							}
							return `
								<li>
									<a class="dropdown-item ${item.clase || ''}" 
									   href="${item.url || '#'}" 
									   ${item.accion ? `onclick="${item.accion.endsWith(')') ? item.accion : item.accion + '()'}; return false;"` : ''}>
										<i class="${item.icono} me-2"></i>
										${item.nombre}
									</a>
								</li>
							`;
						}).join('')}
					</ul>
				</li>
				
				<!-- Menú de usuario en móvil (expandido) -->
				<li class="nav-item d-lg-none">
					<div class="px-3 py-2 border-top mt-2">
						<div class="d-flex align-items-center mb-3">
							<i class="${usuario.avatar || 'bi bi-person-circle'} me-2 fs-3"></i>
							<div class="d-flex flex-column">
								<strong class="nombre-usuario">${this.escaparHTML(usuario.nombre)}</strong>
								<small class="text-muted">${this.escaparHTML(rolTexto)}</small>
							</div>
						</div>
						${menuUsuario.map(item => {
							if (item.separador) {
								return '<hr class="my-2">';
							}
							return `
								<a class="d-block py-2 text-decoration-none ${item.clase || ''}" 
								   href="${item.url || '#'}"
								   ${item.accion ? `onclick="${item.accion.endsWith(')') ? item.accion : item.accion + '()'}; cerrarNavbarMovil(); return false;"` : 'onclick="cerrarNavbarMovil()"'}>
									<i class="${item.icono} me-2"></i>
									${item.nombre}
								</a>
							`;
						}).join('')}
					</div>
				</li>
			</ul>
		`;
	}

	// Obtener usuario de la sesión actual
	obtenerUsuarioSesion() {
		try {
			// cfg: Usar session key dinámica por tenant (igual que auth.js)
			const tenantCode = window.TENANT_CODE || window.TenantDetector?.detectar() || 'DEMO';
			const sessionKey = `mm_session_${tenantCode}`;
			
			const sesion = localStorage.getItem(sessionKey) || sessionStorage.getItem(sessionKey);
			if (sesion) {
				const datos = JSON.parse(sesion);
				// Construir nombre completo
				const nombreCompleto = `${datos.nombre || ''} ${datos.apellido || ''}`.trim() || datos.username;
				
				console.log('👤 Usuario de sesión:', datos); // Para debugging
				
				return {
					nombre: nombreCompleto,
					username: datos.username,
					rol: datos.rol_nombre || datos.rol,
					avatar: 'bi bi-person-circle'
				};
			}
		} catch (error) {
			console.warn('Error obteniendo usuario de sesión:', error);
		}
		return null;
	}

	// Formatear rol para mostrar
	formatearRol(rol) {
		if (!rol) return 'Usuario';
		
		const roles = {
			'ADMIN': 'Administrador',
			'SUPERVISOR': 'Supervisor',
			'CAJERO': 'Cajero',
			'BODEGUERO': 'Bodeguero'
		};
		
		return roles[rol] || rol;
	}

	// En generarAplicacionCompleta, actualizar el onclick del sidebar
	generarAplicacionCompleta() {
		return `
			${this.generarNavbar()}
			
			<div class="d-flex" id="wrapper">
				<!-- Sidebar -->
				<div class="bg-white border-end d-none d-lg-block" id="sidebar-wrapper">
					<div class="list-group list-group-flush">
						${this.generarMenuLateral()}
					</div>
				</div>
				
				<!-- Contenido principal -->
				<div id="page-content-wrapper" class="w-100">
					<div class="container-fluid p-3">
						<div id="notificaciones" class="fixed-notifications"></div>
						<div id="contenido-modulo">
							<div class="text-center py-5">
								<i class="bi bi-speedometer2 display-1 text-primary mb-3"></i>
								<h3>Bienvenido al Sistema</h3>
								<p class="text-muted">Selecciona un módulo del menú para comenzar</p>
							</div>
						</div>
					</div>
				</div>
			</div>
			
			${this.generarFooter()}
		`;
	}

    // Generar título principal configurable
    generarTituloPrincipal() {
        const branding = this.config.branding;
        const textos = this.config.textos.titulos;

        return `
			<div class="row mb-4">
				<div class="col-12">
					<h1 class="display-6">
						<i class="bi bi-speedometer2 text-primary"></i>
						${textos.panelAdmin}
					</h1>
					<p class="lead text-muted">${branding.slogan}</p>
				</div>
			</div>
		`;
    }

    // Generar todas las pestañas usando configuración
    // En generarPestanas, mejorar para usar configuración:
	generarPestanas() {
		if (!this.config || !this.config.modulos) {
			console.error('❌ No hay configuración de módulos disponible');
			return '';
		}

		// USAR ORDEN CONFIGURADO SI EXISTE
		let modulos;
		if (this.config.mapeos && this.config.mapeos.ordenPestanas) {
			modulos = this.config.mapeos.ordenPestanas;
		} else {
			modulos = Object.keys(this.config.modulos);
		}

		let pestanasHTML = '';
		
		modulos.forEach((modulo, index) => {
			const moduloConfig = this.config.modulos[modulo];
			if (!moduloConfig) {
				console.warn(`⚠️ Configuración no encontrada para módulo: ${modulo}`);
				return;
			}
			
			// cfg: NO asignar active automáticamente - se maneja dinámicamente
			const tabId = this.convertirModuloATabId(modulo);
			
			pestanasHTML += `
				<li class="nav-item" role="presentation">
					<button class="nav-link" 
							id="${tabId}-tab" 
							data-bs-toggle="tab" 
							data-bs-target="#${tabId}" 
							type="button" 
							role="tab" 
							aria-controls="${tabId}" 
							aria-selected="false"
							onclick="window.manejarCambioPestana('${tabId}')">
						<i class="${moduloConfig.icono || 'bi bi-box'}"></i>
						${moduloConfig.plural}
					</button>
				</li>
			`;
		});

		return pestanasHTML;
	}

    // Generar contenido de todas las pestañas usando configuración
    // En la clase GeneradorHTML, reemplaza el método generarContenidoPestanas
	// En la clase GeneradorHTML, reemplaza el método generarContenidoPestanas
	generarContenidoPestanas() {
		if (!this.config || !this.config.modulos) {
			return '';
		}

		const modulos = Object.keys(this.config.modulos);
		const textos = this.config.textos;
		let contenidoHTML = '';
		
		modulos.forEach((modulo, index) => {
			const moduloConfig = this.config.modulos[modulo];
			// cfg: NO asignar active automáticamente - se maneja dinámicamente
			const tabId = this.convertirModuloATabId(modulo);
			const tableId = `tabla${this.capitalize(modulo)}`;
			
			contenidoHTML += `
				<div class="tab-pane fade" 
					 id="${tabId}" 
					 role="tabpanel" 
					 aria-labelledby="${tabId}-tab">
					
					<!-- Estadísticas compactas (opcional) -->
					<div class="row g-3 mb-3">
						<div class="col-lg-3 col-md-4 col-sm-6">
							<div class="stat-card-mini">
								<div class="stat-content">
									<div class="stat-number" id="contador-${tableId}">0</div>
									<div class="stat-label">Total</div>
								</div>
								<div class="stat-icon">
									<i class="bi bi-database"></i>
								</div>
							</div>
						</div>
						<div class="col-lg-3 col-md-4 col-sm-6">
							<div class="stat-card-mini stat-card-success">
								<div class="stat-content">
									<div class="stat-number" id="activos-${tableId}">0</div>
									<div class="stat-label">Activos</div>
								</div>
								<div class="stat-icon">
									<i class="bi bi-check-circle"></i>
								</div>
							</div>
						</div>
					</div>

					<!-- Tabla con Custom Toolbar -->
					<div class="table-container-integrated">
						<div class="table-responsive">
							${this.generarTablaConToolbar(tableId, modulo, moduloConfig)}
						</div>
					</div>
				</div>
			`;
		});

		return contenidoHTML;
	}
 
	// cfg: Generar tabla con header y toolbar en una sola línea
	generarTablaConToolbar(tableId, modulo, moduloConfig) {
		const tablaConfig = this.config.tablas || GENERADOR_CONFIG_DEFAULT.tablas;
		
		const pagination = tablaConfig['configuracionGlobal.pagination'] === 'true';
		const showColumns = tablaConfig['configuracionGlobal.showColumns'] === 'true';
		const sortName = tablaConfig['configuracionGlobal.sortName'] || 'id';
		const sortOrder = tablaConfig['configuracionGlobal.sortOrder'] || 'desc';
		const pageSize = tablaConfig['configuracionGlobal.pageSize'] || '10';
		const pageList = tablaConfig['configuracionGlobal.pageList'] || '10,25,50,100';
		
		return `
			<!-- cfg: Header unificado: título izquierda, controles derecha -->
			<div id="toolbar-${tableId}" class="module-toolbar">
				<div class="module-toolbar-info">
					<i class="${moduloConfig.icono || 'bi bi-box'} module-toolbar-icon"></i>
					<div class="module-toolbar-text">
						<span class="module-toolbar-title">${moduloConfig.plural}</span>
						${moduloConfig.descripcion && moduloConfig.descripcion !== moduloConfig.plural ? `<span class="module-toolbar-desc">${moduloConfig.descripcion}</span>` : ''}
					</div>
				</div>
				${window.calendario?.selector(modulo) || ''}
				${moduloConfig.tieneFormulario && auth.tienePermiso(modulo, 'crear') ? `
				<button type="button" class="btn btn-primary btn-sm" onclick="abrirModal('${modulo}')" aria-label="${String(moduloConfig.genero).toUpperCase().startsWith('F') ? 'Nueva' : 'Nuevo'}">
					<i class="bi bi-plus-lg"></i><span class="ms-1">${String(moduloConfig.genero).toUpperCase().startsWith('F') ? 'Nueva' : 'Nuevo'}</span>
				</button>
				` : ''}
				${auth.tienePermiso(modulo, 'exportar') ? `
				<button type="button" class="btn btn-outline-success btn-sm" onclick="exportarExcel('${modulo}', this)" title="Descargar este listado en Excel" aria-label="Descargar este listado en Excel">
					<i class="bi bi-file-earmark-excel"></i><span class="ms-1">Excel</span>
				</button>
				` : ''}
				${window.importar?.boton(modulo) || ''}
				${window.auditoria?.boton(modulo) || ''}
				${window.disenador?.boton(modulo) || ''}
			</div>
			
			<table id="${tableId}" 
				   class="${tablaConfig['clases.tabla'] || 'table table-hover'}"
				   data-toggle="table"
				   data-toolbar="#toolbar-${tableId}"
				   data-modulo="${modulo}"
				   data-pagination="${pagination}"
				   data-search="true"
				   data-show-search-clear-button="true"
				   data-show-refresh="true"
				   data-show-columns="${showColumns}"
				   data-sort-name="${sortName}"
				   data-sort-order="${sortOrder}"
				   data-page-size="${pageSize}"
				   data-page-list="[${pageList}]">
				<thead class="${tablaConfig['clases.cabecera'] || 'table-dark'}">
					<tr></tr>
				</thead>
				<tbody></tbody>
			</table>
		`;
	}

    // Generar modal usando configuración
    generarModal() {
		// cfg: Usar fallback si no hay configuración de modal
		const modal = this.config.modal || GENERADOR_CONFIG_DEFAULT.modal;
		const textos = this.config.textos || { botones: { cerrar: 'Cerrar' } };

		return `
			<div class="modal ${modal.animacion}" id="modalGenerico" tabindex="-1" 
				 aria-labelledby="modalGenericoTitle" aria-hidden="true"
				 data-bs-backdrop="${modal.backdrop}"
				 data-bs-keyboard="${modal.keyboard}">
				<div class="modal-dialog ${modal.tamaño} ${modal.centrado === 'true' ? 'modal-dialog-centered' : ''}">
					<div class="modal-content">
						<div class="modal-header bg-primary text-white">
							<h5 class="modal-title" id="modalGenericoTitle">
								${modal['configuracion.mostrarIconoTitulo'] === 'true' ? '<i class="bi bi-pencil-square me-2"></i>' : ''}
								<span class="modal-title-text">Título del Modal</span>
							</h5>
							<button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="${textos.botones.cerrar}"></button>
						</div>
						<div class="modal-body" id="modalGenericoBody">
							<!-- Contenido del formulario se genera dinámicamente -->
						</div>
						<div class="modal-footer">
							<button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">
								<i class="${modal['botones.cancelar.icono'] || 'bi-x-circle'} me-1"></i>
								${modal['botones.cancelar.texto'] || 'Cancelar'}
							</button>
							<button type="button" class="btn btn-primary" id="modalGenericoGuardar">
								<i class="${modal['botones.guardar.icono'] || 'bi-check-circle'} me-1"></i>
								<span class="btn-text">${modal['botones.guardar.texto'] || 'Guardar'}</span>
							</button>
						</div>
					</div>
				</div>
			</div>
		`;
	}

    // Generar footer usando configuración
	// Generar footer usando configuración
	generarFooter() {
		// cfg: Usar fallback si no hay configuración de UI
		const ui = this.config.ui || GENERADOR_CONFIG_DEFAULT.ui;
		const sistema = this.config.sistema || GENERADOR_CONFIG_DEFAULT.sistema;

		// ⭐ USAR CLAVES PLANAS CON CORCHETES
		if (ui['layout.footer.mostrar'] !== 'true') return '';

		return `
			<footer class="${ui['layout.footer.fijo'] === 'true' ? 'fixed-bottom' : ''} bg-light mt-5 py-3 border-top">
				<div class="container-fluid">
					<div class="row">
						<div class="col-md-6">
							<p class="text-muted mb-0">
								<i class="bi bi-c-circle"></i>
								${sistema.nombre}
							</p>
						</div>
						<div class="col-md-6 text-end">
							<p class="text-muted mb-0">
								<i class="bi bi-code-slash"></i>
								v${sistema.version}
							</p>
						</div>
					</div>
				</div>
			</footer>
		`;
	}

    // ===== MÉTODOS DE UTILIDAD =====

	// Convertir módulo a tabId
	// En GeneradorHTML, reemplazar:
	convertirModuloATabId(modulo) {
		return window.configManager.getTabIdPorModulo(modulo);
	}

    // Capitalizar nombre de módulo
    capitalize(str) {
        return str.split('_').map(word => 
            word.charAt(0).toUpperCase() + word.slice(1)
        ).join('');
    }
	
	// Generar pestañas para sidebar vertical
	generarPestanasVerticales() {
		if (!this.config || !this.config.modulos) {
			return '';
		}

		const modulos = Object.keys(this.config.modulos);
		let pestanasHTML = '';
		
		modulos.forEach((modulo, index) => {
			const moduloConfig = this.config.modulos[modulo];
			// cfg: NO asignar active automáticamente - se maneja dinámicamente
			const tabId = this.convertirModuloATabId(modulo);
			
			pestanasHTML += `
				<button class="nav-link text-start d-flex align-items-center py-3 px-3" 
						id="${tabId}-tab-vertical" 
						data-bs-toggle="pill" 
						data-bs-target="#${tabId}" 
						type="button" 
						role="tab" 
						aria-controls="${tabId}" 
						aria-selected="false"
						onclick="manejarCambioPestana('${tabId}')">
					<i class="${moduloConfig.icono || 'bi bi-box'} me-3 fs-5"></i>
					<div class="d-flex flex-column">
						<span class="fw-semibold">${moduloConfig.plural}</span>
						<small class="text-muted">${moduloConfig.descripcion || 'Gestión del módulo'}</small>
					</div>
				</button>
			`;
		});

		return pestanasHTML;
	}

	generarAplicacionCompleta() {
		return `
			${this.generarNavbar()}
			
			<!-- Contenedor principal con sidebar -->
			<div class="d-flex" id="wrapper">
				<!-- Sidebar -->
				<div class="bg-white border-end" id="sidebar-wrapper">
					<div class="list-group list-group-flush">
						${this.generarMenuLateral()}
					</div>
				</div>
				
				<!-- Contenido principal -->
				<div id="page-content-wrapper">
					<div class="container-fluid p-3">
						<!-- Área de notificaciones -->
						<div id="notificaciones" class="fixed-notifications"></div>
						
						<!-- Contenido dinámico del módulo SIN HEADER -->
						<div id="contenido-modulo">
							<!-- El contenido se carga dinámicamente aquí -->
						</div>
					</div>
				</div>
			</div>
			
			${this.generarFooter()}
		`;
	}
	
	// Generar HTML de error crítico
	generarErrorCriticoHTML(error, scriptsExitosos, scriptsFallidos) {
		return `
			<div class="container mt-5">
				<div class="alert alert-danger" role="alert">
					<h4 class="alert-heading">Error Crítico</h4>
					<p>No se pudo cargar la aplicación completamente.</p>
					<hr>
					<p class="mb-0">
						<strong>Error:</strong> ${error.message}<br>
						<strong>Scripts cargados:</strong> ${scriptsExitosos.join(', ')}<br>
						<strong>Scripts fallidos:</strong> ${scriptsFallidos.map(f => f.src).join(', ')}
					</p>
					<button class="btn btn-outline-danger mt-3" onclick="location.reload()">
						<i class="bi bi-arrow-clockwise"></i> Recargar Página
					</button>
				</div>
			</div>
		`;
	}
	// Generar HTML de notificaciones
	generarNotificacionHTML(notificacion) {
		const textos = CONFIGURACION_SISTEMA?.textos?.botones || { cerrar: 'Cerrar' };
		
		return `
			<div id="notificacion-${notificacion.id}" 
				 class="alert ${notificacion.clase} alert-dismissible fade show mb-2" 
				 role="alert"
				 data-tipo="${notificacion.tipo}">
				
				<div class="d-flex align-items-start">
					<div class="me-2">
						<i class="bi ${notificacion.icono}"></i>
					</div>
					
					<div class="flex-grow-1">
						${notificacion.titulo ? `<strong>${notificacion.titulo}:</strong> ` : ''}
						<span class="notificacion-mensaje">${notificacion.mensaje}</span>
						
						${this.config.notificaciones?.mostrarTimestamp ? `
							<small class="d-block text-muted mt-1">
								${notificacion.timestamp.toLocaleTimeString()}
							</small>
						` : ''}
					</div>
					
					<button type="button" 
							class="btn-close" 
							data-bs-dismiss="alert" 
							aria-label="${textos.cerrar}"
							onclick="sistemaNotificaciones.cerrar('${notificacion.id}')">
					</button>
				</div>
			</div>
		`;
	}

	// Generar HTML de confirmación
	generarConfirmacionHTML(notificacionId, mensaje) {
		const textos = CONFIGURACION_SISTEMA?.textos?.botones || {};
		
		return `
			<div id="notificacion-${notificacionId}" 
				 class="alert alert-warning alert-dismissible fade show mb-2" 
				 role="alert">
				
				<div class="d-flex align-items-center">
					<i class="bi bi-question-circle me-2"></i>
					<span class="flex-grow-1">${mensaje}</span>
					
					<div class="btn-group ms-2" role="group">
						<button type="button" 
								class="btn btn-sm btn-success" 
								onclick="sistemaNotificaciones.confirmar('${notificacionId}', true)">
							<i class="bi bi-check"></i>
							${textos.si || 'Sí'}
						</button>
						<button type="button" 
								class="btn btn-sm btn-secondary" 
								onclick="sistemaNotificaciones.confirmar('${notificacionId}', false)">
							<i class="bi bi-x"></i>
							${textos.no || 'No'}
						</button>
					</div>
				</div>
			</div>
		`;
	}

	// Generar HTML de formulario para modal con soporte multicolumna
	generarFormularioHTML(camposConfig, datos = null) {
		let html = '<form id="formModal"><div class="row g-3">';
		
		camposConfig.forEach((campo, index) => {
			// Determinar si necesita nueva fila
			if (campo.filaNueva && index > 0) {
				html += '</div><div class="row g-3">';
			}
			
			// Convertir anchoColumnas a clase Bootstrap
			// 1 -> col-12, 2 -> col-6, 3 -> col-4, 4 -> col-3
			const anchoColumnas = campo.anchoColumnas || 1;
			const anchoBootstrap = 12 / anchoColumnas;
			const claseCol = `col-${anchoBootstrap}`;
			
			html += `<div class="${claseCol}">`;
			html += this.generarCampoFormularioHTML(campo, datos);
			html += '</div>';
		});
		
		html += '</div></form>';
		return html;
	}

	escaparHTML(valor) {
		return String(valor ?? '').replace(/[&<>"']/g, c => `&#${c.charCodeAt(0)};`);
	}

	/** Resultado de un campo calculado. Lleva los datos que no están en el formulario, por si la fórmula los usa. */
	celdaCalculada(campo, datos) {
		const { formula } = campo.options, usa = [...formula.matchAll(/\[([^\]]+)\]/g)].map(m => m[1]);
		const guardado = { formula, validations: campo.validations || {}, datos: Object.fromEntries(usa.map(n => [n, datos?.[n] ?? null])) };
		const v = calcularFormula(formula, n => guardado.datos[n]);
		return `<div class="form-control-plaintext" data-formula="${this.escaparHTML(JSON.stringify(guardado))}">${this.escaparHTML(formatoNumero(campo, v) ?? v ?? '-')}</div>`;
	}

	// Generar HTML de campo individual del formulario
	generarCampoFormularioHTML(campo, datos = null) {
		const valor = datos ? datos[campo.name] : (campo.default ?? '');
		const reglas = campo.validations || {};
		
		// Solo lectura por el diseño: el texto lo prepara ModalManager.fijarBloqueados
		if (campo.fijo !== undefined) return campo.fijo;
		
		if (campo.options?.formula) return `<label class="form-label">${this.escaparHTML(campo.label)}</label>${this.celdaCalculada(campo, datos)}`;
		
		// NUEVO: Si el campo es tipo "solo_lectura"
		if (campo.type === 'solo_lectura') {
			let valorMostrar = valor || '<span class="text-muted">-</span>';
			
			// Si es un campo especial, formatear de manera especial
			if (campo.name === 'rol_nombre' && valor) {
				// Mostrar el rol con un badge
				valorMostrar = `<span class="badge bg-primary">${valor}</span>`;
			}
			
			return `
				<label class="form-label">${campo.label}</label>
				<div class="form-control-plaintext">
					${valorMostrar}
				</div>
			`;
		}
		
		const requiredAttr = campo.required ? 'required' : '';
		const readonlyAttr = campo.readonly ? 'readonly' : '';
		const requiredClass = campo.required ? 'required' : '';
		
		// No usar mb-3 aquí, el spacing lo maneja el row con g-3
		let html = '';
		if (campo.type !== 'relation-mm' && campo.type !== 'relation-1n') {
			html += `<label for="${campo.name}" class="form-label ${requiredClass}">${campo.label}</label>`;
		}
		
		switch (campo.type) {
			case 'text':
			case 'email':
			case 'tel':
			case 'password':
			case 'number':
				html += `<input type="${campo.type}" class="form-control" id="${campo.name}" name="${campo.name}" 
						 value="${this.escaparHTML(valor)}" ${requiredAttr} ${readonlyAttr}
						 placeholder="${this.escaparHTML(campo.placeholder || '')}" ${reglas.pattern && FORMATOS_CAMPO[reglas.pattern] ? `title="Debe tener ${FORMATOS_CAMPO[reglas.pattern].toLowerCase()}"` : ''}
						 ${['min', 'max', 'step', 'minLength', 'maxLength', 'pattern'].map(r => reglas[r] !== undefined ? `${r.toLowerCase()}="${this.escaparHTML(reglas[r])}"` : '').join(' ')}>`;
				break;
				
			case 'date':
			case 'time':
			case 'datetime': {
				// La base entrega "2026-12-22 15:30:00"; el control pide "2026-12-22T15:30"
				const formato = {
					date: { tipo: 'date', valor: String(valor ?? '').slice(0, 10) },
					time: { tipo: 'time', valor: String(valor ?? '').slice(0, 5) },
					datetime: { tipo: 'datetime-local', valor: String(valor ?? '').replace(' ', 'T').slice(0, 16) }
				}[campo.type];
				html += `<input type="${formato.tipo}" class="form-control" id="${campo.name}" name="${campo.name}"
						 value="${this.escaparHTML(formato.valor)}" ${requiredAttr} ${readonlyAttr}>`;
				break;
			}
				
			case 'ubicacion':
				html += `<div class="input-group">
						<input type="text" class="form-control" id="${campo.name}" name="${campo.name}" value="${this.escaparHTML(valor)}"
							 pattern="-?[0-9]{1,2}(\\.[0-9]+)?,-?[0-9]{1,3}(\\.[0-9]+)?" title="Latitud y longitud, por ejemplo -33.4489,-70.6693"
							 placeholder="Latitud,longitud" ${requiredAttr} ${readonlyAttr}>
						<button type="button" class="btn btn-outline-primary" onclick="panelInicio.elegirUbicacion(this)">
							<i class="bi bi-geo-alt me-1"></i>Marcar en el mapa
						</button>
					</div>
					<div class="campo-ubicacion-mapa d-none"></div>`;
				break;
				
			case 'textarea':
				html += `<textarea class="form-control" id="${campo.name}" name="${campo.name}" 
						 rows="4" ${requiredAttr} ${readonlyAttr} placeholder="${this.escaparHTML(campo.placeholder || '')}"
						 ${['minLength', 'maxLength'].map(r => reglas[r] !== undefined ? `${r.toLowerCase()}="${this.escaparHTML(reglas[r])}"` : '').join(' ')}>${this.escaparHTML(valor)}</textarea>`;
				break;
				
			case 'select':
				html += `<select class="form-select" id="${campo.name}" name="${campo.name}" ${requiredAttr} ${readonlyAttr}>`;
				html += `<option value="">Seleccione...</option>`;
				(campo.options || []).forEach(opt => {
					const selected = valor == opt.value ? 'selected' : '';
					if (opt.inactiva && !selected) return; // ya no se ofrece; la conserva el registro que la tenía
					html += `<option value="${this.escaparHTML(opt.value)}" ${selected}>${this.escaparHTML(opt.text)}</option>`;
				});
				// Un dato guardado que no está entre las opciones se conserva: sin esto, guardar el registro lo borraría
				if (datos && (valor ?? '') !== '' && !(campo.options || []).some(opt => valor == opt.value)) html += `<option value="${this.escaparHTML(valor)}" selected>${this.escaparHTML(valor)}</option>`;
				html += `</select>`;
				break;
				
			case 'select-multiple':
				html += `<select class="form-select" id="${campo.name}" name="${campo.name}" multiple ${requiredAttr}>`;
				(campo.options || []).forEach(opt => {
					const selected = datos && datos.categorias && datos.categorias.includes(opt.text) ? 'selected' : '';
					html += `<option value="${opt.value}" ${selected}>${opt.text}</option>`;
				});
				html += `</select>`;
				html += `<div class="form-text">Mantén presionada la tecla Ctrl para seleccionar múltiples opciones</div>`;
				break;
				
			case 'checkbox':
				const checked = datos ? (valor ? 'checked' : '') : (['true', '1', true].includes(campo.default) ? 'checked' : '');
				html += `<div class="form-check">`;
				html += `<input class="form-check-input" type="checkbox" id="${campo.name}" name="${campo.name}" ${checked}>`;
				html += `<label class="form-check-label" for="${campo.name}">${campo.label}</label>`;
				html += `</div>`;
				break;
				
			case 'file':
				const validaciones = reglas;
				const conImagen = !!(datos && datos[campo.name] && datos[campo.name] !== 'null');
				
				// ⭐ Si hay datos (modo edición) y hay una imagen, mostrarla
				let previewHTML = '';
				if (conImagen) {
					const imagenUrl = this.escaparHTML(datos[campo.name]);
					previewHTML = `
						<div class="mt-2 mb-2">
							<label class="form-label text-muted small">Imagen actual:</label>
							<div>
								<img src="${imagenUrl}" class="img-thumbnail" style="max-width: 150px; max-height: 150px; object-fit: cover;">
							</div>
							${campo.quitable ? `<label class="mt-1"><input type="checkbox" class="form-check-input" id="${campo.name}_quitar"> Quitar la imagen</label>` : ''}
						</div>
					`;
				}
				
				html += `
					${previewHTML}
					<input 
						type="file" 
						class="form-control" 
						id="${campo.name}" 
						name="${campo.name}"
						accept="${validaciones.accept || 'image/*'}"
						${conImagen ? '' : requiredAttr}
					>
					<small class="form-text text-muted">
						${datos && datos[campo.name] ? 'Selecciona una nueva imagen para reemplazar la actual' : 'Selecciona una imagen'}
					</small>
					${validaciones.maxSize ? `<small class="form-text text-muted d-block">Tamaño máximo: ${validaciones.maxSize}KB</small>` : ''}
					<div id="${campo.name}_preview" class="mt-2"></div>
					<input type="hidden" id="${campo.name}_path" name="${campo.name}_path">
				`;
				break;
				
			case 'relation-mm':
				const containerId = `relation-mm-${campo.name}`;
				html += `<div id="${containerId}"></div>`;
				html += `<input type="hidden" id="${campo.name}" name="${campo.name}">`;
				break;
				
			case 'relation-1n':
				const container1nId = `relation-1n-${campo.name}`;
				html += `<div id="${container1nId}"></div>`;
				html += `<input type="hidden" id="${campo.name}" name="${campo.name}">`;
				break;
		}
		
		if (campo.placeholder && campo.type !== 'checkbox') {
			html += `<div class="form-text">${this.escaparHTML(campo.placeholder)}</div>`;
		}
		
		// No cerrar div aquí, lo maneja generarFormularioHTML
		return html;
	}

	// Generar HTML de tabla Bootstrap
	generarTablaBootstrapHTML(tableId, modulo, moduloConfig) {
		// cfg: Usar fallback si no hay configuración de tablas
		const tablaConfig = this.config.tablas || GENERADOR_CONFIG_DEFAULT.tablas;
		const descripcion = moduloConfig.descripcion || `Gestión de ${moduloConfig.plural.toLowerCase()}`;
		
		// ⭐ USAR CLAVES PLANAS CON CORCHETES
		const pagination = tablaConfig['configuracionGlobal.pagination'] === 'true';
		const search = tablaConfig['configuracionGlobal.search'] === 'true';
		const showRefresh = tablaConfig['configuracionGlobal.showRefresh'] === 'true';
		const showColumns = tablaConfig['configuracionGlobal.showColumns'] === 'true';
		const sortName = tablaConfig['configuracionGlobal.sortName'] || 'id';
		const sortOrder = tablaConfig['configuracionGlobal.sortOrder'] || 'desc';
		const pageSize = tablaConfig['configuracionGlobal.pageSize'] || '10';
		const pageList = tablaConfig['configuracionGlobal.pageList'] || '10,25,50,100';
		
		return `
			<table id="${tableId}" 
				   class="${tablaConfig['clases.tabla'] || 'table table-hover'}"
				   data-toggle="table"
				   data-pagination="${pagination}"
				   data-search="${search}"
				   data-show-refresh="${showRefresh}"
				   data-show-columns="${showColumns}"
				   data-sort-name="${sortName}"
				   data-sort-order="${sortOrder}"
				   data-page-size="${pageSize}"
				   data-page-list="[${pageList}]">
				<thead class="${tablaConfig['clases.cabecera'] || 'table-dark'}">
					<tr>
						<!-- Las columnas se generan dinámicamente desde la configuración -->
					</tr>
				</thead>
				<tbody>
					<!-- Los datos se cargan dinámicamente vía AJAX -->
				</tbody>
			</table>
			<small class="text-muted">
				<i class="bi bi-info-circle"></i>
				${descripcion}
			</small>
		`;
	}

	// Generar HTML de contenido de módulo
	generarContenidoModuloHTML(modulo, moduloConfig, tableId) {
		return `
			<div class="card shadow-sm">
				<div class="card-body p-0">
					${this.generarTablaConToolbar(tableId, modulo, moduloConfig)}
				</div>
			</div>
		`;
	}

	// Generar menú lateral
	// En generarMenuLateral, cambia el onclick:
	// Generar botones de acción filtrados por permisos
	generarBotonesAccion(modulo, registro) {
		const acciones = this.config.modulos[modulo]?.acciones || [];
		
		// Mapeo de acciones a permisos
		const mapeoPermisos = {
			'editar': 'editar',
			'eliminar': 'eliminar',
			'ver': 'ver',
			'detalle': 'ver'
		};
		
		let botonesHTML = '<div class="btn-group btn-group-sm" role="group">';
		
		acciones.forEach(accion => {
			const permisoRequerido = mapeoPermisos[accion.id] || 'ver';
			
			// Verificar si tiene permiso para esta acción
			if (auth && !auth.tienePermiso(modulo, permisoRequerido)) {
				return; // Skip esta acción
			}
			
			botonesHTML += `
				<button type="button" class="btn ${accion.clase}" 
						onclick="ejecutarAccion('${modulo}', '${accion.id}', ${panelInicio.escapar(JSON.stringify(registro.id))})"
						title="${accion.nombre}">
					<i class="${accion.icono}"></i>
				</button>
			`;
		});
		
		botonesHTML += '</div>';
		return botonesHTML;
	}
	
	// Generar menú lateral con submenús colapsables - FILTRADO POR PERMISOS
	generarMenuLateral() {
	const estructuraMenu = this.config.estructuraMenu || [];
	const modulosPermitidos = auth?.obtenerModulosPermitidos() || [];
	let menuHTML = window.panelInicio?.itemMenu('list-group-item list-group-item-action border-0') || '';
	
	estructuraMenu.forEach((grupo, grupoIndex) => {
	// Filtrar submenús según permisos
	const submenusPermitidos = grupo.submenus.filter(moduloId => 
	 modulosPermitidos.includes(moduloId)
	);
	
	// Solo mostrar grupo si tiene submenús permitidos
	if (submenusPermitidos.length === 0) return;
	
	const collapseId = `submenu-${grupo.id}`;
	const isFirstGroup = grupoIndex === 0;
	
	// cfg: Header del grupo - icono y texto alineados, chevron a la derecha
	menuHTML += `
		<button class="list-group-item list-group-item-action border-0 menu-grupo-header ${isFirstGroup ? '' : 'collapsed'}"
				type="button"
				onclick="toggleSubmenu('${collapseId}', this)"
				aria-expanded="${isFirstGroup}"
				aria-controls="${collapseId}">
			<i class="${grupo.icono} menu-grupo-icono"></i>
			<span class="menu-grupo-texto">${grupo.nombre}</span>
			<i class="bi bi-chevron-down menu-grupo-chevron"></i>
		</button>
	`;
	
	// Submenú
	menuHTML += `
	<div class="submenu-collapse ${isFirstGroup ? 'show' : ''}" 
	 id="${collapseId}">
	`;
	
	// Items del submenú - SOLO LOS PERMITIDOS
	submenusPermitidos.forEach((moduloId, itemIndex) => {
	const moduloConfig = this.config.modulos[moduloId];
	
	if (!moduloConfig) {
	console.warn(`⚠️ No se encontró configuración para: ${moduloId}`);
	return;
	}
	
	// cfg: NO asignar active automáticamente - se maneja dinámicamente al hacer clic
	
	menuHTML += `
	<a href="#"
	  class="list-group-item list-group-item-action ps-5 border-0"
	  data-modulo="${moduloId}"
	   data-grupo="${grupo.id}"
	    onclick="cerrarOtrosMenus('${grupo.id}'); 
	      cargarModuloMenu('${moduloId}'); 
	      if(window.innerWidth < 992) { 
	       document.getElementById('sidebar-wrapper').classList.remove('show'); 
	       } 
	       return false;">
	    <i class="${moduloConfig.icono} me-2"></i>
	     <span>${moduloConfig.plural}</span>
				</a>
			`;
		});
		
		menuHTML += this.itemsAdministracion('list-group-item list-group-item-action ps-5 border-0', grupo) + '</div>';
	});
	menuHTML += this.itemsAdministracion('list-group-item list-group-item-action border-0');
	
	return menuHTML;
	}

	// Generar menú vertical de módulos
	generarMenuVertical() {
		if (!this.config || !this.config.modulos) {
			return '';
		}

		const modulos = Object.keys(this.config.modulos);
		let menuHTML = '';
		
		modulos.forEach((modulo, index) => {
			const moduloConfig = this.config.modulos[modulo];
			// cfg: NO asignar active automáticamente - se maneja dinámicamente
			const tabId = this.convertirModuloATabId(modulo);
			
			menuHTML += `
				<a href="#" class="list-group-item list-group-item-action d-flex align-items-center" 
				   onclick="cargarModulo('${modulo}', '${tabId}')"
				   data-modulo="${modulo}"
				   data-tabid="${tabId}">
					<i class="${moduloConfig.icono || 'bi bi-box'} me-3 text-primary"></i>
					<div class="flex-grow-1">
						<div class="fw-semibold">${moduloConfig.plural}</div>
						<small class="text-muted">${moduloConfig.descripcion || 'Gestión del módulo'}</small>
					</div>
				</a>
			`;
		});

		return menuHTML;
	}

    // Inyectar aplicación completa en el contenedor principal
    inyectarAplicacionCompleta(containerId = 'app-container') {
		const container = document.getElementById(containerId);
		
		if (!container) {
			console.error(`❌ No se encontró el contenedor principal: ${containerId}`);
			return false;
		}

		try {
			// Actualizar título de la página
			document.title = this.config.branding.nombre;
			
			// Generar aplicación completa
			container.innerHTML = this.generarAplicacionCompleta();
			
			// ✅ INYECTAR MODAL SI NO EXISTE
			this.inyectarModalSiNoExiste();
			
			// Aplicar estilos dinámicos
			this.aplicarEstilosDinamicos();
			
			console.log('✅ Aplicación completa inyectada correctamente');
			
			// Disparar evento personalizado
			setTimeout(() => {
				const modulos = Object.keys(this.config.modulos);
				const evento = new CustomEvent('estructuraHTMLGenerada', {
					detail: { 
						modulos: modulos,
						generador: this,
						estructura: 'mejorada'
					}
				});
				document.dispatchEvent(evento);
			}, 100);
			
			return true;
		} catch (error) {
			console.error('❌ Error inyectando aplicación completa:', error);
			return false;
		}
	}
    // Actualizar método de inyección principal para usar aplicación completa
    inyectarEnDOM(containerId = 'contenedor-dinamico') {
        // Si es el contenedor principal, generar aplicación completa
        if (containerId === 'app-container') {
            return this.inyectarAplicacionCompleta(containerId);
        }
        
        // Si no, usar el método original para pestañas y tablas
        const container = document.getElementById(containerId);
        
        if (!container) {
            console.error(`❌ No se encontró el contenedor: ${containerId}`);
            return false;
        }

        try {
            container.innerHTML = this.generarEstructuraCompleta();
            
            this.inyectarModalSiNoExiste();
            this.aplicarEstilosDinamicos();
            
            console.log('✅ Estructura HTML inyectada correctamente');
            
            setTimeout(() => {
                const evento = new CustomEvent('estructuraHTMLGenerada', {
                    detail: { 
                        modulos: Object.keys(this.config.modulos),
                        generador: this 
                    }
                });
                document.dispatchEvent(evento);
            }, 50);
            
            return true;
        } catch (error) {
            console.error('❌ Error inyectando estructura:', error);
            return false;
        }
    }

    // Inyectar modal si no existe
    inyectarModalSiNoExiste() {
        if (!document.getElementById('modalGenerico')) {
            document.body.insertAdjacentHTML('beforeend', this.generarModal());
            console.log('✅ Modal genérico inyectado');
        }
    }

    // Aplicar estilos dinámicos desde configuración
	aplicarEstilosDinamicos() {
		const branding = this.config.branding;
		const style = document.createElement('style');
		
		// ⭐ USAR NOTACIÓN DE CORCHETES PARA CLAVES PLANAS
		style.textContent = `
			:root {
				--color-primario: ${branding['colores.primario'] || '#667eea'};
				--color-secundario: ${branding['colores.secundario'] || '#6c757d'};
				--color-exito: ${branding['colores.exito'] || '#10b981'};
				--color-peligro: ${branding['colores.peligro'] || '#ef4444'};
				--color-advertencia: ${branding['colores.advertencia'] || '#f59e0b'};
				--color-info: ${branding['colores.info'] || '#06b6d4'};
			}
		`;
		
		document.head.appendChild(style);
		console.log('✅ Estilos dinámicos aplicados');
	}

    // ===== MÉTODOS DE VALIDACIÓN =====

    // Validar configuración completa
    validarConfiguracion() {
        const errores = [];
        
        // Validar secciones principales
        const seccionesRequeridas = ['sistema', 'branding', 'modulos', 'textos', 'ui'];
        seccionesRequeridas.forEach(seccion => {
            if (!this.config[seccion]) {
                errores.push(`Falta sección: ${seccion}`);
            }
        });

        // Validar módulos
        Object.keys(this.config.modulos).forEach(modulo => {
            const moduloConfig = this.config.modulos[modulo];
            
            if (!moduloConfig.singular) errores.push(`${modulo}: falta 'singular'`);
            if (!moduloConfig.plural) errores.push(`${modulo}: falta 'plural'`);
            if (!moduloConfig.columnasTablas || !Array.isArray(moduloConfig.columnasTablas)) {
                errores.push(`${modulo}: 'columnasTablas' inválida`);
            }
        });

        if (errores.length > 0) {
            console.warn('⚠️ Errores de validación:', errores);
            return false;
        }
        
        console.log('✅ Configuración completamente válida');
        return true;
    }
		
		// Inyectar modal si no existe en el DOM
	inyectarModalSiNoExiste() {
		if (!document.getElementById('modalGenerico')) {
			const modalHTML = this.generarModal();
			document.body.insertAdjacentHTML('beforeend', modalHTML);
			console.log('✅ Modal genérico inyectado en el DOM');
		} else {
			console.log('ℹ️ Modal genérico ya existe en el DOM');
		}
	}
	
	// ========================================
	// MÉTODOS PARA RELATION M:M SELECTOR
	// ========================================

	generarRelationMMSelector(containerId, config) {
		return `
			<div class="relation-mm-selector">
				<!-- Lista de items seleccionados -->
				<div class="selected-items-container mb-3">
					<label class="form-label">
						${config.titulo || config.nombrePlural} <span class="badge bg-primary ms-2" id="${containerId}-count">0</span>
					</label>
					<div class="selected-items" id="${containerId}-selected">
						<div class="text-muted fst-italic">
							Sin ${config.nombrePlural.toLowerCase()} todavía
						</div>
					</div>
				</div>
				
				<!-- Botón para abrir selector -->
				<button type="button" class="btn btn-outline-primary btn-sm" id="${containerId}-add-btn">
					<i class="bi bi-plus-circle me-1"></i>
					Agregar ${config.nombreSingular}
				</button>
			</div>
			
			<!-- Modal de búsqueda -->
			<div class="modal fade" id="${containerId}-modal" tabindex="-1">
				<div class="modal-dialog modal-lg modal-dialog-scrollable">
					<div class="modal-content">
						<div class="modal-header">
							<h5 class="modal-title">
								<i class="bi bi-search me-2"></i>
								Seleccionar ${config.nombrePlural}
							</h5>
							<button type="button" class="btn-close" data-bs-dismiss="modal"></button>
						</div>
						<div class="modal-body">
							<!-- Barra de herramientas -->
							<div class="toolbar-relation-mm mb-3">
								<div class="row g-2">
									<div class="col-md-8">
										<!-- Buscador -->
										<div class="input-group">
											<span class="input-group-text">
												<i class="bi bi-search"></i>
											</span>
											<input type="text" 
												   class="form-control" 
												   id="${containerId}-search"
												   placeholder="Buscar ${config.nombrePlural.toLowerCase()}...">
										</div>
									</div>
									<div class="col-md-4">
										<!-- Checkbox seleccionar todos en página -->
										<div class="form-check mt-2">
											<input class="form-check-input" 
												   type="checkbox" 
												   id="${containerId}-select-all">
											<label class="form-check-label" for="${containerId}-select-all">
												Seleccionar todos en página
											</label>
										</div>
									</div>
								</div>
							</div>
							
							<!-- Loading -->
							<div id="${containerId}-loading" class="text-center py-4 d-none">
								<div class="spinner-border text-primary" role="status">
									<span class="visually-hidden">Cargando...</span>
								</div>
							</div>
							
							<!-- Lista de resultados -->
							<div id="${containerId}-results" class="results-list"></div>
							
							<!-- Sin resultados -->
							<div id="${containerId}-no-results" class="alert alert-info d-none">
								<i class="bi bi-info-circle me-2"></i>
								No se encontraron resultados para tu búsqueda
							</div>
							
							<!-- Paginación -->
							<div id="${containerId}-pagination" class="mt-3"></div>
						</div>
						<div class="modal-footer">
							<span class="text-muted me-auto" id="${containerId}-selection-count">
								<i class="bi bi-check-circle me-1"></i>
								<span id="${containerId}-modal-count">0</span> seleccionados
							</span>
							<button type="button" class="btn btn-secondary" data-bs-dismiss="modal">
								Cerrar
							</button>
						</div>
					</div>
				</div>
			</div>
		`;
	}

	generarItemsSeleccionados(selectedItems, config, containerId) {
		if (selectedItems.size === 0) {
			return `
				<div class="text-muted fst-italic">
					Sin ${config.nombrePlural.toLowerCase()} todavía
				</div>
			`;
		}
		
		const itemsHTML = Array.from(selectedItems.values()).map(item => `
			<span class="badge bg-primary me-2 mb-2 px-3 py-2 position-relative" 
				  style="font-size: 0.9rem;"
				  title="${this.escaparHTML(item[config.campoNombre])}">
				<i class="bi bi-tag-fill me-1"></i>
				${this.escaparHTML(item[config.campoNombre])}
				<button type="button" 
						class="btn-close btn-close-white ms-2 position-absolute top-0 end-0 mt-1 me-1" 
						style="font-size: 0.6rem;"
						data-remove-id="${item[config.campoId]}"
						title="Eliminar">
				</button>
			</span>
		`).join('');
		
		return itemsHTML;
	}

	generarResultadosRelationMM(items, selectedItems, config, containerId) {
		return items.map(item => {
			const isSelected = selectedItems.has(item[config.campoId]);
			
			return `
				<div class="result-item ${isSelected ? 'selected' : ''}" 
					 data-item-id="${item[config.campoId]}">
					<div class="d-flex align-items-start gap-3">
						<!-- Checkbox -->
						<div class="form-check mt-1">
							<input class="form-check-input" 
								   type="checkbox" 
								   ${isSelected ? 'checked' : ''}
								   data-checkbox-id="${item[config.campoId]}"
								   id="check-${containerId}-${item[config.campoId]}">
						</div>
						
						<!-- Contenido -->
						<div class="flex-grow-1">
							<div class="d-flex justify-content-between align-items-start">
								<div>
									<strong>${this.escaparHTML(item[config.campoNombre])}</strong>
									${item.descripcion ? 
										`<br><small class="text-muted">${this.escaparHTML(item.descripcion)}</small>` : 
										''
									}
									${item.codigo ? 
										`<br><span class="badge bg-light text-dark">${this.escaparHTML(item.codigo)}</span>` : 
										''
									}
								</div>
								<div>
									${isSelected ? 
										'<span class="badge bg-success"><i class="bi bi-check-lg"></i> Ya está</span>' :
										`<button type="button" class="btn btn-sm btn-outline-primary" 
												 data-select-id="${item[config.campoId]}">
											<i class="bi bi-plus-lg"></i> Seleccionar
										</button>`
									}
								</div>
							</div>
						</div>
					</div>
				</div>
			`;
		}).join('');
	}

	generarPaginacionRelationMM(currentPage, totalPages, containerId) {
		if (totalPages <= 1) return '';
		
		let paginationHTML = '<nav><ul class="pagination pagination-sm justify-content-center mb-0">';
		
		// Botón anterior
		paginationHTML += `
			<li class="page-item ${currentPage === 1 ? 'disabled' : ''}">
				<a class="page-link" href="#" data-page="prev">
					<i class="bi bi-chevron-left"></i>
				</a>
			</li>
		`;
		
		// Números de página
		const maxVisible = 5;
		let startPage = Math.max(1, currentPage - Math.floor(maxVisible / 2));
		let endPage = Math.min(totalPages, startPage + maxVisible - 1);
		
		if (endPage - startPage + 1 < maxVisible) {
			startPage = Math.max(1, endPage - maxVisible + 1);
		}
		
		// Primera página y ellipsis
		if (startPage > 1) {
			paginationHTML += `
				<li class="page-item">
					<a class="page-link" href="#" data-page="1">1</a>
				</li>
			`;
			if (startPage > 2) {
				paginationHTML += `
					<li class="page-item disabled">
						<span class="page-link">...</span>
					</li>
				`;
			}
		}
		
		// Páginas visibles
		for (let i = startPage; i <= endPage; i++) {
			paginationHTML += `
				<li class="page-item ${i === currentPage ? 'active' : ''}">
					<a class="page-link" href="#" data-page="${i}">${i}</a>
				</li>
			`;
		}
		
		// Ellipsis y última página
		if (endPage < totalPages) {
			if (endPage < totalPages - 1) {
				paginationHTML += `
					<li class="page-item disabled">
						<span class="page-link">...</span>
					</li>
				`;
			}
			paginationHTML += `
				<li class="page-item">
					<a class="page-link" href="#" data-page="${totalPages}">${totalPages}</a>
				</li>
			`;
		}
		
		// Botón siguiente
		paginationHTML += `
			<li class="page-item ${currentPage === totalPages ? 'disabled' : ''}">
				<a class="page-link" href="#" data-page="next">
					<i class="bi bi-chevron-right"></i>
				</a>
			</li>
		`;
		
		paginationHTML += '</ul></nav>';
		
		// Info de páginas
		paginationHTML += `
			<div class="text-center mt-2">
				<small class="text-muted">
					Página ${currentPage} de ${totalPages}
				</small>
			</div>
		`;
		
		return paginationHTML;
	}
}

// Función de utilidad para inicializar automáticamente
function inicializarGeneradorHTML() {
    // Esperar a que la configuración esté disponible
    if (typeof CONFIGURACION_SISTEMA === 'undefined') {
        console.log('⏳ Esperando CONFIGURACION_SISTEMA...');
        setTimeout(inicializarGeneradorHTML, 100);
        return;
    }

    const generador = new GeneradorHTML();
    
    // Hacer disponible globalmente
    window.generadorHTML = generador;
    
    // Validar antes de generar
    if (!generador.validarConfiguracion()) {
        console.error('❌ No se puede generar HTML debido a errores de validación');
        return;
    }

    console.log('✅ GeneradorHTML inicializado correctamente');
    return generador;
}

// INICIALIZACIÓN INMEDIATA (no esperar DOMContentLoaded)
console.log('🏗️ GeneradorHTML cargado, inicializando inmediatamente...');

// Inicialización inmediata con retry
function intentarInicializar() {
    try {
        if (typeof CONFIGURACION_SISTEMA !== 'undefined') {
            const generador = new GeneradorHTML();
            window.generadorHTML = generador;
            console.log('✅ GeneradorHTML inicializado y disponible globalmente');
            return true;
        } else {
            return false;
        }
    } catch (error) {
        console.error('❌ Error inicializando GeneradorHTML:', error);
        return false;
    }
}

// Intentar inicializar inmediatamente
if (!intentarInicializar()) {
    // Si falla, reintentar cada 50ms hasta 5 segundos máximo
    let intentos = 0;
    const maxIntentos = 100;
    const intervalo = setInterval(() => {
        intentos++;
        if (intentarInicializar() || intentos >= maxIntentos) {
            clearInterval(intervalo);
            if (intentos >= maxIntentos) {
                console.error('❌ GeneradorHTML no pudo inicializarse después de múltiples intentos');
            }
        }
    }, 50);
}

// Exportar para uso manual si es necesario
if (typeof window !== 'undefined') {
    window.GeneradorHTML = GeneradorHTML;
    window.inicializarGeneradorHTML = inicializarGeneradorHTML;
}


// ===== FUNCIONES DE NAVEGACIÓN CORREGIDAS =====

// Función para cargar módulo desde navbar
function cargarModuloDesdeNavbar(modulo) {
    console.log(`Cargando módulo desde navbar: ${modulo}`);
    cargarModulo(modulo, window.configManager.getTabIdPorModulo(modulo));
}

// Función para cargar módulo desde sidebar
function cargarModuloDesdeSidebar(modulo) {
    console.log(`Cargando módulo desde sidebar: ${modulo}`);
    cargarModulo(modulo, window.configManager.getTabIdPorModulo(modulo));
    cerrarSidebarEnMovil();
}

// Función universal para cargar módulos
function cargarModulo(modulo, tabId) {
    console.log(`Cargando módulo: ${modulo}, tabId: ${tabId}`);
    
    const contenidoModulo = document.getElementById('contenido-modulo');
    const moduloConfig = CONFIGURACION_SISTEMA.modulos[modulo];
    
    if (contenidoModulo && moduloConfig) {
        const tableId = `tabla${modulo.charAt(0).toUpperCase() + modulo.slice(1)}`;
        
        contenidoModulo.innerHTML = `
            <div class="card shadow-sm">
                <div class="card-header bg-white">
                    <h4 class="mb-0">
                        <i class="${moduloConfig.icono || 'bi bi-box'} me-2 text-primary"></i>
                        ${moduloConfig.plural}
                    </h4>
                    <p class="text-muted mb-0">${moduloConfig.descripcion || ''}</p>
                </div>
                <div class="card-body p-0">
                    ${window.generadorHTML.generarTablaConToolbar(tableId, modulo, moduloConfig)}
                </div>
            </div>
        `;
        
        // Inicializar la tabla
        setTimeout(() => {
            if (window.inicializarTabla) {
                window.inicializarTabla(tableId, modulo);
            }
        }, 100);
    }
}

// Cerrar navbar en móvil después de seleccionar
function cerrarNavbarMovil() {
    if (window.innerWidth < 992) {
        const navbarCollapse = document.getElementById('navbarMainContent');
        if (navbarCollapse && navbarCollapse.classList.contains('show')) {
            const bsCollapse = new bootstrap.Collapse(navbarCollapse, {
                toggle: false
            });
            bsCollapse.hide();
        }
    }
}

// Cerrar sidebar en móvil
function cerrarSidebarEnMovil() {
    if (window.innerWidth < 992) {
        const sidebar = document.getElementById('sidebar-wrapper');
        if (sidebar) {
            sidebar.classList.remove('show');
            removeOverlay();
        }
    }
}

// Actualizar los event listeners del menú lateral
function actualizarMenuLateral() {
    const menuItems = document.querySelectorAll('#sidebar-wrapper .list-group-item[data-modulo]');
    menuItems.forEach(item => {
        const modulo = item.getAttribute('data-modulo');
        item.onclick = function(e) {
            e.preventDefault();
            
            // Remover active de todos
            menuItems.forEach(i => i.classList.remove('active'));
            // Agregar active al clickeado
            this.classList.add('active');
            
            cargarModuloMenu(modulo);
            
            if(window.innerWidth < 992) { 
                document.getElementById('sidebar-wrapper').classList.remove('show'); 
            }
        };
    });
}

// Toggle overlay del navbar
function toggleNavbarOverlay() {
    setTimeout(() => {
        const navbarCollapse = document.getElementById('navbarContent');
        if (navbarCollapse && navbarCollapse.classList.contains('show')) {
            document.body.classList.add('navbar-open');
        } else {
            document.body.classList.remove('navbar-open');
        }
    }, 50);
}

// Cerrar navbar en móvil
function cerrarNavbarMovil() {
    if (window.innerWidth < 992) {
        const navbarCollapse = document.getElementById('navbarContent');
        if (navbarCollapse && navbarCollapse.classList.contains('show')) {
            const bsCollapse = bootstrap.Collapse.getInstance(navbarCollapse);
            if (bsCollapse) {
                bsCollapse.hide();
            }
        }
        document.body.classList.remove('navbar-open');
    }
}

// Listener para cerrar con el overlay
document.addEventListener('click', function(e) {
    if (window.innerWidth < 992 && document.body.classList.contains('navbar-open')) {
        const navbarCollapse = document.getElementById('navbarContent');
        const navbar = document.querySelector('.navbar');
        
        if (!navbar.contains(e.target)) {
            cerrarNavbarMovil();
        }
    }
});

// Listener para el colapso de Bootstrap
document.addEventListener('DOMContentLoaded', function() {
    const navbarCollapse = document.getElementById('navbarContent');
    if (navbarCollapse) {
        navbarCollapse.addEventListener('hidden.bs.collapse', function() {
            document.body.classList.remove('navbar-open');
        });
    }
});

// Configurar iconos de Bootstrap Table para usar Bootstrap Icons
$.extend($.fn.bootstrapTable.defaults, {
    icons: {
        paginationSwitchDown: 'bi-caret-down-square',
        paginationSwitchUp: 'bi-caret-up-square',
        refresh: 'bi-arrow-clockwise',
        toggleOff: 'bi-toggle-off',
        toggleOn: 'bi-toggle-on',
        columns: 'bi-list-ul',
        fullscreen: 'bi-arrows-fullscreen',
        detailOpen: 'bi-plus',
        detailClose: 'bi-dash'
    },
    iconSize: undefined,
    buttonsClass: 'primary',
    iconsPrefix: 'bi'
});

// Función para manejar el toggle de submenús
function toggleSubmenu(targetId, button) {
    const target = document.getElementById(targetId);
    
    // Solo toggle el menú actual, sin cerrar los otros
    target.classList.toggle('show');
    button.classList.toggle('collapsed');
    const isExpanded = target.classList.contains('show');
    button.setAttribute('aria-expanded', isExpanded);
}

// Hacer disponible globalmente
window.toggleSubmenu = toggleSubmenu;

// Función para cerrar otros menús al seleccionar un item
function cerrarOtrosMenus(grupoActual) {
    const allSubmenus = document.querySelectorAll('.submenu-collapse');
    const allButtons = document.querySelectorAll('.list-group-item[onclick*="toggleSubmenu"]');
    
    allSubmenus.forEach(submenu => {
        // Cerrar todos los menús excepto el del grupo actual
        if (submenu.id !== `submenu-${grupoActual}`) {
            submenu.classList.remove('show');
        }
    });
    
    allButtons.forEach(btn => {
        const btnId = btn.getAttribute('aria-controls');
        if (btnId !== `submenu-${grupoActual}`) {
            btn.classList.add('collapsed');
            btn.setAttribute('aria-expanded', 'false');
        }
    });
}


window.cerrarOtrosMenus = cerrarOtrosMenus;