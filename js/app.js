// app.js - Cliente API y Gestor de Tablas

// ============================================================================
// cfg: CONFIGURACIÓN HARDCODEADA (fallback si no viene de BD)
// TODO: Mover estos valores a cfg_sistema en la base de datos
// ============================================================================
const TABLAS_CONFIG_DEFAULT = {
    pageSize: 10,                    // Tamaño de página por defecto
    pageList: [10, 25, 50, 100],     // Opciones de tamaño de página
    search: true,                    // Habilitar búsqueda
    showColumns: true,               // Mostrar selector de columnas
    showRefresh: true,               // Mostrar botón refrescar
    sortName: 'id',                  // Campo de ordenamiento por defecto
    sortOrder: 'desc',               // Orden por defecto (asc/desc)
    pagination: true,                // Habilitar paginación
    sidePagination: 'server',        // Tipo de paginación (server/client)
    locale: 'es-ES',                 // Idioma de las tablas
    clases: {
        tabla: 'table table-hover',  // Clases CSS para la tabla
        cabecera: 'table-dark',      // Clases CSS para la cabecera
        botonAccion: 'btn btn-sm'    // Clases CSS para botones de acción
    }
};

const API_CONFIG_DEFAULT = {
    timeout: 30000,                  // Timeout de peticiones en ms
    retries: 3,                      // Número de reintentos
    baseUrl: 'api/crud.php'        // URL base de la API
};
// ============================================================================

// Los usuarios viven en configuraciones_db y tienen su propia API; el resto usa crud.php.
function rutaApiModulo(modulo, urlBase = API_CONFIG_DEFAULT.baseUrl) {
    if (modulo === 'usuarios') return { url: 'api/usuarios.php', params: {} };
    if (modulo === 'perfil_usuario') return { url: 'api/usuarios.php', params: { perfil: 'true' } };
    return { url: urlBase, params: {} };
}

class ApiClient {
    constructor() {
        // Usar configuración del endpoint router
        const apiConfig = window.CONFIGURACION_SISTEMA?.api?.router;
        this.baseUrl = apiConfig?.url || 'api/crud.php';
        this.timeout = apiConfig?.timeout || 30000;
        this.retries = apiConfig?.retries || 3;
        this.sessionKey = 'mm_session';
		this.headers = {
            'Content-Type': 'application/json'
        };
        
        console.log('📡 ApiClient inicializado:', {
            url: this.baseUrl,
            timeout: this.timeout,
            retries: this.retries,
        });
    }
    
    async request(params = {}, method = 'GET', data = null, renovada = false) {
        // 2026-12-21: la identidad va en el token de sesión (X-Session-Token);
        // el servidor ya no acepta un usuario_id del navegador.
        const ruta = rutaApiModulo(params.module, this.baseUrl);
        const queryString = new URLSearchParams({ ...params, ...ruta.params }).toString();
        const url = `${ruta.url}${queryString ? '?' + queryString : ''}`;
        
        const options = {
            method: method,
            headers: auth.headersSesion({
                'Content-Type': 'application/json',
                'Accept': 'application/json'
            }),
            signal: AbortSignal.timeout(this.timeout),
        };

        if (data && (method === 'POST' || method === 'PUT' || method === 'PATCH')) {
            options.body = JSON.stringify(data);
        }

        try {
            const response = await fetch(url, options);
            if (response.status === 401) {
                // Con la clave escrita de nuevo se sigue donde se estaba
                if (!renovada && await auth.manejarSesionInvalida()) return this.request(params, method, data, true);
                throw new Error('Sesión vencida');
            }
            const result = await response.json();
            
            if (!response.ok) {
                throw Object.assign(new Error(result.message || 'Error en la solicitud'), { respuesta: result });
            }

            return result;
        } catch (error) {
            console.error('API Error:', error);
            if (error.name === 'TimeoutError') throw Object.assign(new Error('El servidor no respondió a tiempo. Probar de nuevo'), { incierto: true });
            if (error instanceof TypeError) throw Object.assign(new Error('No hay conexión con el servidor. Probar de nuevo'), { incierto: true });
            throw error;
        }
    }
    async listar(modulo, page = 1, limit = 10) {
        return this.request({
            module: modulo,
            page: page,
            limit: limit
        });
    }

    /**
     * Guarda un formulario: crea (id null) o actualiza. "estado" es del formulario y dura lo que esté abierto: { version } con que se abrió el registro, y lo que se anota aquí.
     * Si otra persona lo cambió, o un intento anterior sí se guardó, pregunta. Devuelve el id, o null si se prefirió no guardar.
     */
    async guardar(modulo, id, data, estado) {
        // Así un segundo intento de crear no deja el registro repetido
        estado.envio ??= Array.from(crypto.getRandomValues(new Uint8Array(16)), b => b.toString(16).padStart(2, '0')).join('');
        for (;;) {
            try {
                if (!id) return (await this.request({ module: modulo, envio: estado.envio }, 'POST', data)).id;
                await this.request({ module: modulo, id, ...(estado.version && { version: estado.version }) }, 'PUT', data);
                return id;
            } catch (error) {
                const { error: motivo, version, id: guardado } = error.respuesta || {};
                estado.incierto ||= error.incierto;
                if (motivo === 'REGISTRO_CAMBIADO') {
                    if (!await window.sistemaNotificaciones.confirmacion(estado.incierto
                        ? 'Este registro cambió mientras estaba abierto. Puede ser por el intento anterior, que no alcanzó a responder, o por otra persona. ¿Guardar de todas formas?'
                        : 'Otra persona cambió este registro mientras estaba abierto. ¿Guardar de todas formas y reemplazar sus cambios?')) return null;
                    estado.version = version;
                } else if (motivo === 'YA_GUARDADO') {
                    if (!await window.sistemaNotificaciones.confirmacion(`El intento anterior sí se guardó, con el número ${panelInicio.escapar(guardado)}. ¿Guardar en ese registro lo que se cambió después?`)) return null;
                    id = guardado;
                } else throw error;
            }
        }
    }

    async crear(modulo, data) {
        return this.request({ module: modulo }, 'POST', data);
    }

    async actualizar(modulo, id, data) {
        return this.request({ 
            module: modulo, 
            id: id 
        }, 'PUT', data);
    }

    async eliminar(modulo, id) {
        return this.request({ 
            module: modulo, 
            id: id 
        }, 'DELETE');
    }
}

class TableManager {
    constructor(apiClient) {
        this.api = apiClient;
        this.tables = {};
        this.currentActiveTable = null;
        
        console.log('✅ TableManager inicializado, tables:', this.tables);
        
        this.manejarCambioPestana = this.manejarCambioPestana.bind(this);
        this.generarTableId = this.generarTableId.bind(this);
        this.intentarInicializarTabla = this.intentarInicializarTabla.bind(this);
    }

	// parametros: consulta fija de una pestaña de la ficha, que no usa los filtros del listado
	inicializarTabla(tableId, modulo, columns, parametros = null) {
		console.log(`🔄 Inicializando tabla ${tableId} para módulo ${modulo}`);
		
		try {
			if (typeof $.fn.bootstrapTable === 'undefined') {
				throw new Error('Bootstrap Table no está disponible');
			}

			// Sin acciones permitidas para el rol, la columna Acciones quedaría vacía
			const conAcciones = window.configManager.getAccionesModulo(modulo).length > 0;
			const columnsConFormatters = this.aplicarFormateadores(columns.filter(c => c.field !== 'operate' || conAcciones), modulo);
			
			this.tables[tableId] = {
				modulo: modulo,
				columns: columnsConFormatters,
				dataLoaded: false
			};

			const tableElement = $(`#${tableId}`);
			
			// ⭐ VERIFICAR SI EXISTE EL ELEMENTO
			if (!tableElement.length) {
				console.error(`❌ Elemento ${tableId} NO encontrado en DOM`);
				return;
			}
			
			console.log(`✅ Elemento ${tableId} encontrado:`, tableElement.length);
			
			if (tableElement.data('bootstrap.table')) {
				console.log(`⚠️ Bootstrap Table ya existe en ${tableId}, destruyendo...`);
				tableElement.bootstrapTable('destroy');
			}
			
			// ⭐ APLICAR EDICIÓN INLINE SI ESTÁ CONFIGURADA EN BD
			let columnasFinales = columnsConFormatters;

			if (window.inlineEditor && window.inlineEditor.moduloTieneEdicionInline(modulo)) {
				columnasFinales = columnsConFormatters.map(col => 
					window.inlineEditor.configurarColumnaEditable(col, modulo)
				);
				console.log(`✏️ Edición inline habilitada para ${modulo}`);
			}

			const tableConfig = {
				url: rutaApiModulo(modulo).url,
				method: 'GET',
				ajax: function(params) {
					// 2026-12-21: sesión por token (X-Session-Token) en vez de usuario_id
					params.data.tenant = window.TENANT_CODE;
					params.headers = { ...(params.headers || {}), ...auth.headersSesion() };
					const errorOriginal = params.error;
					params.error = function(xhr, ...resto) {
						if (xhr && xhr.status === 401) {
							auth.manejarSesionInvalida().then(ok => { if (ok && tableElement.data('bootstrap.table')) tableElement.bootstrapTable('refresh'); });
						}
						if (typeof errorOriginal === 'function') {
							errorOriginal.call(this, xhr, ...resto);
						}
					};
					return $.ajax(params);
				},
				sidePagination: 'server',
				pagination: true,
				pageSize: 10,
				pageList: [10, 25, 50, 100],
				search: true,
				showColumns: true,
				showRefresh: true,
				icons: { clearSearch: 'bi-x-lg' },
				sortable: true,
				escape: true, // los datos se muestran como texto, nunca como HTML
				queryParams: function(params) {
					console.log(`📤 Query params para ${tableId}:`, params);
					
					const queryParams = {
						module: modulo,
						limit: params.limit,
						offset: params.offset,
						page: Math.floor(params.offset / params.limit) + 1,
						search: params.search || '',
						sort: params.sort || 'id',
						order: params.order || 'asc',
						...(parametros || { ...window.filtroPanel?.parametros, ...window.filtros?.parametro(modulo) })
					};
					
					console.log(`📤 Query params enviados para ${modulo}:`, queryParams);
					window.tableManager.tables[tableId].consulta = queryParams; // la usa exportarExcel
					return queryParams;
				},
				responseHandler: function(res) {
					console.log(`📊 Respuesta recibida para ${tableId}:`, res);
					if (res && res.success) {
						return {
							total: res.total || 0,
							rows: res.data || [],
							module: modulo
						};
					}
					console.warn(`⚠️ Respuesta sin éxito para ${tableId}:`, res);
					return { total: 0, rows: [] };
				},
				onLoadSuccess: (data) => {
					console.log(`✅ Datos cargados para tabla: ${tableId}`, data);
					if (!this.tables[tableId]) return; // se abrió otro módulo antes de que llegaran los datos
					this.tables[tableId].dataLoaded = true;
					// Se eliminó lo único que quedaba en la última página: se muestra la que ahora es la última
					const $lista = $(`#${tableId}`), { totalRows, pageSize } = $lista.bootstrapTable('getOptions');
					if (totalRows > 0 && this.tables[tableId].consulta?.offset >= totalRows) $lista.bootstrapTable('selectPage', Math.ceil(totalRows / pageSize));
					setTimeout(() => {
						this.inicializarTooltips();
					}, 100);
				},
				onLoadError: (status, jqXHR) => {
					console.error(`❌ Error cargando tabla ${tableId}:`, status, jqXHR);
					if (!parametros && window.ficha) window.ficha.porElegir = null;
					if (window.mostrarNotificacion) {
						// cfg: Mostrar mensaje detallado del servidor si existe
						let mensajeError = `Error cargando datos para ${modulo}`;
						try {
							if (jqXHR && jqXHR.responseJSON && jqXHR.responseJSON.message) {
								mensajeError = jqXHR.responseJSON.message;
							} else if (jqXHR && jqXHR.responseText) {
								const respuesta = JSON.parse(jqXHR.responseText);
								if (respuesta.message) {
									mensajeError = respuesta.message;
								}
							}
						} catch (e) {
							console.warn('No se pudo parsear mensaje de error:', e);
						}
						window.mostrarNotificacion(mensajeError, 'error');
					}
				},
				onClickRow: (fila) => { if (!parametros) window.ficha?.elegir(modulo, fila.id); },
				onPostBody: () => {
					if (!parametros) window.ficha?.alCargarListado();
					if (window.inlineEditor && window.inlineEditor.moduloTieneEdicionInline(modulo)) {
						window.inlineEditor.aplicarEdicionInline(tableId, modulo);
					}
					console.log(`✅ Tabla ${tableId} renderizada correctamente`);
				}
			};

			// Columnas y orden, según el filtro con que se abre
			this.tables[tableId].columns = columnasFinales;
			Object.assign(tableConfig, parametros ? { columns: columnasFinales } : window.filtros.vistaTabla(modulo, columnasFinales));

			console.log(`🎯 Aplicando configuración a ${tableId}...`);
			tableElement.bootstrapTable(tableConfig);
			console.log(`✅ Bootstrap Table aplicado a ${tableId}`);
			
			// ⭐ VERIFICAR QUE SE APLICÓ CORRECTAMENTE
			if (tableElement.data('bootstrap.table')) {
				console.log(`✅ Bootstrap Table confirmado en ${tableId}`);
			} else {
				console.error(`❌ Bootstrap Table NO se aplicó a ${tableId}`);
			}

		} catch (error) {
			console.error(`❌ Error crítico inicializando tabla ${tableId}:`, error);
			throw error;
		}
	}

    inicializarTooltips() {
        if (typeof bootstrap !== 'undefined' && bootstrap.Tooltip) {
            const tooltipTriggerList = [].slice.call(document.querySelectorAll('[data-bs-toggle="tooltip"]'));
            const tooltipList = tooltipTriggerList.map(function (tooltipTriggerEl) {
                return new bootstrap.Tooltip(tooltipTriggerEl);
            });
            console.log(`✅ ${tooltipList.length} tooltips inicializados`);
        }
    }

    aplicarFormateadores(columns, modulo) {
        return columns.map(column => {
            const col = { ...column };
            
            const campo = window.configManager?.getCamposConfig(modulo).find(c => c.name === col.field);
            
            if (campo?.validations?.formato || campo?.validations?.decimales !== undefined) {
                col.formatter = (value) => formatoNumero(campo, value) ?? '';
            } else if (col.field === window.estados?.definicion(modulo)?.campo) {
                col.formatter = (value) => window.estados.celda(modulo, value);
            } else if (col.field === 'descripcion') {
                col.formatter = (value) => this.descripcionFormatter(value);
            } else if (col.field === 'created_at') {
                col.formatter = (value) => this.fechaFormatter(value);
            } else if (col.field.includes('precio')) {
                col.formatter = (value) => this.precioFormatter(value);
            } else if (col.field === 'activo' || col.field === 'activa' || col.field === 'es_activo') {
                col.formatter = (value) => this.activoFormatter(value);
            } else if (col.field === 'operate') {
                col.formatter = (value, row) => this.operateFormatter(row, modulo);
            } else if (col.field === 'tiene_iva') {
                col.formatter = (value) => this.ivaFormatter(value);
            } else if (col.field === 'rol') {
                col.formatter = (value) => this.rolFormatter(value);
            } else if (col.field === 'es_principal') {
                col.formatter = (value) => this.principalFormatter(value);
            } else if (col.field === 'modulo') {
                col.formatter = (value) => this.moduloFormatter(value);
            } else if (col.field === 'requiere_cliente' || col.field === 'requiere_referencia') {
                col.formatter = (value) => this.booleanoFormatter(value);
            } else if (col.field === 'formula') {
                col.formatter = (value) => this.formulaFormatter(value);
            } else if (col.field === 'categorias') {
                col.formatter = (value) => this.listaFormatter(value);
			} else if (col.field === 'icono' || col.field === 'imagen') {
				col.formatter = window.formatearCeldaImagen;
            } else {
                // Sin formato propio: se usa el tipo del campo en el formulario
                const tipo = campo?.type;
                if (tipo === 'file') {
                    col.formatter = window.formatearCeldaImagen;
                } else if (tipo === 'checkbox') {
                    col.formatter = (value) => this.booleanoFormatter(value);
                } else if (tipo === 'date' || tipo === 'datetime' || tipo === 'datetime-local') {
                    col.formatter = (value) => this.fechaCampoFormatter(value);
                } else if (tipo === 'ubicacion') {
                    col.formatter = (value) => value ? '<i class="bi bi-geo-alt-fill text-primary" title="Con ubicación"></i>' : '';
                }
            }
            
            return col;
        });
    }

    cargarTabla(tableId) {
        if (!this.tables[tableId]) {
            console.warn(`Tabla ${tableId} no encontrada`);
            return;
        }

        const tableElement = $(`#${tableId}`);
        if (tableElement.length && tableElement.bootstrapTable) {
            console.log(`Cargando datos para tabla: ${tableId}`);
            tableElement.bootstrapTable('refresh');
            this.currentActiveTable = tableId;
        }
    }

    refrescarTablaActual() {
        window.ficha?.refrescar();
        if (window.calendario?.refrescar()) return;
        if (this.currentActiveTable) {
            this.cargarTabla(this.currentActiveTable);
        }
    }

    // En el método manejarCambioPestana, reemplazar:
	manejarCambioPestana(tabId) {
		console.log(`🔄 Cambiando a pestaña: ${tabId}`);
		
		if (!window.configManager) {
			console.error('❌ ConfigManager no disponible');
			return;
		}
		
		const modulo = window.configManager.getModuloPorTabId(tabId);
		const tableId = window.configManager.getTableIdPorModulo(modulo);
		
		console.log(`📋 Módulo: ${modulo}, TableID: ${tableId}`);
		
		if (this.tables[tableId]) {
			console.log(`✅ Cargando tabla existente: ${tableId}`);
			this.cargarTabla(tableId);
		} else {
			console.log(`🔄 Inicializando tabla bajo demanda: ${tableId}`);
			this.intentarInicializarTabla(modulo, tableId);
		}
	}

	// En generarTableId, ahora es muy simple:
	generarTableId(modulo) {
		return window.configManager.getTableIdPorModulo(modulo);
	}

    intentarInicializarTabla(modulo, tableId) {
        console.log(`Intentando inicializar tabla faltante: ${tableId} para módulo: ${modulo}`);
        
        const tableElement = document.getElementById(tableId);
        if (!tableElement) {
            console.error(`Elemento DOM no encontrado: ${tableId}`);
            this.mostrarErrorTabla(modulo, tableId);
            return false;
        }
        
        let columnasConfig;
        
        if (window.configManager) {
            columnasConfig = window.configManager.getColumnasConfig(modulo);
        } else if (window.columnasConfig && window.columnasConfig[modulo]) {
            columnasConfig = window.columnasConfig[modulo];
        } else {
            console.error(`No se encontró configuración de columnas para: ${modulo}`);
            return false;
        }
        
        if (!columnasConfig || columnasConfig.length === 0) {
            console.error(`Configuración de columnas vacía para: ${modulo}`);
            return false;
        }
        
        try {
            console.log(`Inicializando tabla: ${tableId} con ${columnasConfig.length} columnas`);
            this.inicializarTabla(tableId, modulo, columnasConfig);
            
            setTimeout(() => {
                this.cargarTabla(tableId);
            }, 100);
            
            return true;
        } catch (error) {
            console.error(`Error inicializando tabla ${tableId}:`, error);
            return false;
        }
    }

    mostrarErrorTabla(modulo, tableId) {
		const container = document.querySelector(`#${tableId.replace('tabla', '').toLowerCase()}`);
		if (container) {
			container.innerHTML = `
				<div class="alert alert-warning" role="alert">
					<h6><i class="bi bi-exclamation-triangle"></i> Tabla no disponible</h6>
					<p>No se pudo cargar la tabla para el módulo <strong>${modulo}</strong>.</p>
					<small>ID esperado: <code>${tableId}</code></small>
					<br>
					<button class="btn btn-sm btn-outline-primary mt-2" onclick="location.reload()">
						<i class="bi bi-arrow-clockwise"></i> Recargar página
					</button>
				</div>
			`;
		}
	}

    // FORMATEADORES
    descripcionFormatter(value) {
        if (!value) return '<span class="text-muted">N/A</span>';
        const texto = value.length > 50 ? value.substring(0, 50) + '...' : value;
        return `<span title="${value}">${texto}</span>`;
    }

    fechaFormatter(value) {
        if (!value) return '<span class="text-muted">N/A</span>';
        try {
            const fecha = new Date(value);
            // cfg: Mostrar fecha con hora y minutos
            return fecha.toLocaleDateString('es-CL') + ' ' + 
                   fecha.toLocaleTimeString('es-CL', { hour: '2-digit', minute: '2-digit' });
        } catch (e) {
            return '<span class="text-muted">Fecha inválida</span>';
        }
    }

    // 2027-01-05[ 10:30:00] => 05-01-2027[ 10:30], sin pasar por Date para no correr el día
    fechaCampoFormatter(value) {
        const partes = /^(\d{4})-(\d{2})-(\d{2})(?:[ T](\d{2}:\d{2}))?/.exec(value || '');
        if (!partes) return value || '';
        return `${partes[3]}-${partes[2]}-${partes[1]}${partes[4] ? ' ' + partes[4] : ''}`;
    }

    precioFormatter(value) {
        if (value === null || value === undefined) return '<span class="text-muted">N/A</span>';
        return `<span class="text-end">$ ${Number(value).toLocaleString('es-CL')}</span>`;
    }

    activoFormatter(value) {
        return value ? 
            '<span class="badge bg-success">Activo</span>' : 
            '<span class="badge bg-danger">Inactivo</span>';
    }

   operateFormatter(row, modulo) {
		const acciones = window.configManager ? 
			window.configManager.getAccionesModulo(modulo, row) : 
			[
				{ id: 'editar', nombre: 'Editar', icono: 'bi bi-pencil-square', clase: 'btn-warning' },
				{ id: 'eliminar', nombre: 'Eliminar', icono: 'bi bi-trash3', clase: 'btn-danger' }
			];
		
		let botonesHTML = '<div class="btn-group btn-group-sm" role="group">';
		
		acciones.forEach(accion => {
			const claseBtn = accion.clase || 'btn-secondary';
			
			botonesHTML += `
				<button type="button" 
						class="btn ${claseBtn}" 
						onclick="ejecutarAccion('${modulo}', '${accion.id}', ${panelInicio.escapar(JSON.stringify(row.id))}, ${accion.confirmacion || false})" 
						title="${accion.nombre}"
						data-bs-toggle="tooltip">
					<i class="${accion.icono}"></i>
				</button>
			`;
		});
		
		botonesHTML += '</div>';
		return botonesHTML;
	}

   
    rolFormatter(value) {
        const colores = {
            'ADMIN': 'danger',
            'CAJERO': 'primary',
            'BODEGUERO': 'success',
            'SUPERVISOR': 'warning'
        };
        
        const color = colores[value] || 'secondary';
        return `<span class="badge bg-${color}">${value}</span>`;
    }

    ivaFormatter(value) {
		return value ? 
			'<span class="badge bg-info"><i class="bi bi-check"></i> Sí</span>' : 
			'<span class="badge bg-secondary"><i class="bi bi-x"></i> No</span>';
	}

	principalFormatter(value) {
		return value ? 
			'<span class="badge bg-primary"><i class="bi bi-star-fill"></i> Principal</span>' : 
			'<span class="badge bg-secondary">Secundaria</span>';
	}

	booleanoFormatter(value) {
		return value ? 
			'<span class="badge bg-success"><i class="bi bi-check"></i></span>' : 
			'<span class="badge bg-secondary"><i class="bi bi-x"></i></span>';
	}

    moduloFormatter(value) {
        const colores = {
            'VENTA': 'primary',
            'TURNO': 'success',
            'PAGO': 'info',
            'TRASLADO': 'warning'
        };
        
        const color = colores[value] || 'secondary';
        return `<span class="badge bg-${color}">${value}</span>`;
    }

    

    formulaFormatter(value) {
        if (!value) return '<span class="text-muted">N/A</span>';
        const texto = value.length > 50 ? value.substring(0, 50) + '...' : value;
        return `<code class="text-sm" title="${value}">${texto}</code>`;
    }

    listaFormatter(value) {
        if (!value) return '<span class="text-muted">Sin categorías</span>';
        return value.split(', ').map(item => 
            `<span class="badge bg-light text-dark me-1">${item}</span>`
        ).join('');
    }
    
    capitalize(str) {
        return str.split('_').map(word => 
            word.charAt(0).toUpperCase() + word.slice(1)
        ).join('');
    }
}

function verificarInicializacionTablas() {
    console.log('🔍 Verificando inicialización de tablas...');
    
    if (!window.tableManager) {
        console.error('❌ TableManager no disponible');
        return false;
    }
    
    const tablas = Object.keys(window.tableManager.tables);
    console.log('📊 Tablas inicializadas:', tablas);
    
    if (typeof $.fn.bootstrapTable === 'undefined') {
        console.error('❌ Bootstrap Table no está cargado');
        return false;
    }
    
    console.log('✅ Bootstrap Table disponible');
    return true;
}

function mostrarNotificacion(mensaje, tipo = 'info') {
    console.log(`📢 Notificación [${tipo}]: ${mensaje}`);
    
    if (window.sistemaNotificaciones) {
        switch (tipo) {
            case 'success':
                window.sistemaNotificaciones.exito(mensaje);
                break;
            case 'error':
                window.sistemaNotificaciones.error(mensaje);
                break;
            case 'warning':
                window.sistemaNotificaciones.advertencia(mensaje);
                break;
            default:
                window.sistemaNotificaciones.info(mensaje);
        }
    } else if (window.mostrarNotificacionPersonalizada) {
        window.mostrarNotificacionPersonalizada(mensaje, tipo);
    } else {
        console.log(`[${tipo.toUpperCase()}] ${mensaje}`);
        mostrarNotificacionFallback(mensaje, tipo);
    }
}

function mostrarNotificacionFallback(mensaje, tipo = 'info') {
    const colores = {
        success: '#28a745',
        error: '#dc3545', 
        warning: '#ffc107',
        info: '#17a2b8'
    };
    
    const iconos = {
        success: '✅',
        error: '❌',
        warning: '⚠️', 
        info: 'ℹ️'
    };
    
    const notificacion = document.createElement('div');
    notificacion.style.cssText = `
        position: fixed;
        top: 20px;
        right: 20px;
        background: ${colores[tipo] || '#17a2b8'};
        color: white;
        padding: 15px 20px;
        border-radius: 8px;
        box-shadow: 0 4px 12px rgba(0,0,0,0.15);
        z-index: 9999;
        max-width: 400px;
        font-family: system-ui, -apple-system, sans-serif;
        font-size: 14px;
        display: flex;
        align-items: center;
        gap: 10px;
        animation: slideInRight 0.3s ease-out;
    `;
    
    notificacion.innerHTML = `
        <span style="font-size: 16px;">${iconos[tipo] || 'ℹ️'}</span>
        <span>${mensaje}</span>
    `;
    
    document.body.appendChild(notificacion);
    
    setTimeout(() => {
        notificacion.style.animation = 'slideOutRight 0.3s ease-in';
        setTimeout(() => {
            if (notificacion.parentNode) {
                notificacion.parentNode.removeChild(notificacion);
            }
        }, 300);
    }, 5000);
    
    if (!document.querySelector('#notificacion-styles')) {
        const styles = document.createElement('style');
        styles.id = 'notificacion-styles';
        styles.textContent = `
            @keyframes slideInRight {
                from { transform: translateX(100%); opacity: 0; }
                to { transform: translateX(0); opacity: 1; }
            }
            @keyframes slideOutRight {
                from { transform: translateX(0); opacity: 1; }
                to { transform: translateX(100%); opacity: 0; }
            }
        `;
        document.head.appendChild(styles);
    }
}

console.log('Creando instancias globales...');
window.api = new ApiClient();
window.tableManager = new TableManager(window.api);

let api = window.api;
let tableManager = window.tableManager;

console.log('API disponible:', !!window.api);
console.log('TableManager disponible:', !!window.tableManager);

function capitalize(str) {
    return str.split('_').map(word => 
        word.charAt(0).toUpperCase() + word.slice(1)
    ).join('');
}

function manejarCambioPestana(pestanaId) {
    console.log('🌍 Función global manejarCambioPestana llamada con:', pestanaId);
    
    if (window.tableManager) {
        console.log('✅ TableManager disponible, llamando método...');
        window.tableManager.manejarCambioPestana(pestanaId);
    } else {
        console.error('❌ TableManager no disponible en función global');
        
        if (window.api && !window.tableManager) {
            console.log('🔄 Recreando TableManager...');
            window.tableManager = new TableManager(window.api);
        }
    }
}

// ==== AGREGAR ESTA FUNCIÓN EN app.js ====
// Colócala después de las clases y antes de inicializarSistema

// Función para cargar el primer módulo automáticamente
function cargarPrimerModulo() {
    console.log('🎯 Cargando primer módulo automáticamente...');
    
    if (!window.configManager || !window.tableManager) {
        console.error('❌ ConfigManager o TableManager no disponibles');
        setTimeout(cargarPrimerModulo, 500); // Reintentar después de 500ms
        return;
    }
    
    // Solo los que el rol puede ver
    const permitidos = auth.obtenerModulosPermitidos();
    const modulos = window.configManager.getModulosConfigurados().filter(m => permitidos.includes(m));
    if (modulos.length === 0) {
        const contenido = document.getElementById('contenido-modulo');
        if (contenido) contenido.innerHTML = '<div class="alert alert-info m-3">Su rol todavía no tiene módulos asignados.</div>';
        return;
    }
    
    // cfg: Obtener módulo inicial desde configuración o usar el primero disponible
    let primerModulo = window.CONFIGURACION_SISTEMA?.sistema?.moduloInicial;
    
    // Validar que el módulo configurado exista
    if (!primerModulo || !modulos.includes(primerModulo)) {
        if (primerModulo) {
            console.warn(`⚠️ Módulo inicial configurado '${primerModulo}' no encontrado, usando primero disponible`);
        }
        primerModulo = modulos[0];
    }
    
    if (window.panelInicio?.disponible()) {
        cargarModuloMenu('panel');
        return;
    }
    
    console.log(`📂 Cargando primer módulo: ${primerModulo}`);
    
    // Verificar si estamos usando la estructura con sidebar
    const contenidoModulo = document.getElementById('contenido-modulo');
    const sidebarItems = document.querySelectorAll('.list-group-item[data-modulo]');
    
    if (contenidoModulo && sidebarItems.length > 0) {
        console.log('✅ Estructura con sidebar detectada');
        // Estructura con sidebar - usar cargarModuloMenu
        if (typeof cargarModuloMenu === 'function') {
            // Activar el primer item del menú
            const primerItem = document.querySelector('.list-group-item[data-modulo]');
            if (primerItem) {
                primerItem.classList.add('active');
            }
            cargarModuloMenu(primerModulo);
        } else {
            console.error('❌ cargarModuloMenu no está disponible');
            // Fallback: simular click en el primer item
            const primerItem = document.querySelector('.list-group-item[data-modulo]');
            if (primerItem) {
                primerItem.click();
            }
        }
    } else {
        console.log('ℹ️ Estructura con pestañas detectada');
        // Estructura con pestañas - activar primera pestaña
        const tabId = window.configManager ? 
            window.configManager.convertirModuloATabId(primerModulo) : 
            primerModulo;
            
        console.log(`🎯 Activando pestaña: ${tabId}`);
        
        const tabElement = document.getElementById(`${tabId}-tab`);
        if (tabElement) {
            tabElement.click();
        } else {
            console.error(`❌ No se encontró la pestaña: ${tabId}-tab`);
            // Buscar cualquier pestaña disponible
            const primeraTab = document.querySelector('.nav-link');
            if (primeraTab) {
                primeraTab.click();
            }
        }
    }
}

// Hacer la función disponible globalmente
window.cargarPrimerModulo = cargarPrimerModulo;


function inicializarSistema() {
    console.log('🚀 Inicializando sistema con verificación mejorada...');
    
    if (!window.api) {
        console.error('❌ API no disponible, recreando...');
        window.api = new ApiClient();
    }
    
    if (!window.tableManager) {
        console.error('❌ TableManager no disponible, recreando...');
        window.tableManager = new TableManager(window.api);
    }
    
    console.log('✅ Instancias verificadas:', {
        api: !!window.api,
        tableManager: !!window.tableManager,
        tables: window.tableManager ? window.tableManager.tables : 'no tableManager'
    });
    
    let modulosConfig;
    
    if (window.configManager) {
        console.log('✅ Usando ConfigManager con nueva estructura');
        const modulos = window.configManager.getModulosConfigurados();
        modulosConfig = {};
        
        modulos.forEach(modulo => {
            const columnas = window.configManager.getColumnasConfig(modulo);
            if (columnas && columnas.length > 0) {
                modulosConfig[modulo] = columnas;
            }
        });
    } else if (typeof columnasConfig !== 'undefined') {
        console.log('✅ Usando estructura anterior (columnasConfig)');
        modulosConfig = columnasConfig;
    } else {
        console.error('❌ No se encontró configuración de columnas');
        mostrarNotificacion('Error de configuración: No se encontró configuración de columnas', 'error');
        return;
    }

    console.log('📋 Inicializando tablas para módulos:', Object.keys(modulosConfig));

    Object.keys(modulosConfig).forEach(modulo => {
        const tableId = window.tableManager.generarTableId(modulo);
        const tableElement = document.getElementById(tableId);
        
        console.log(`🔍 Verificando tabla: ${tableId} para módulo: ${modulo}`);
        
        if (tableElement) {
            console.log(`✅ Inicializando tabla: ${tableId}`);
            try {
                window.tableManager.inicializarTabla(tableId, modulo, modulosConfig[modulo]);
                console.log(`✅ Tabla ${tableId} inicializada correctamente`);
            } catch (error) {
                console.error(`❌ Error inicializando tabla ${tableId}:`, error);
            }
        } else {
            console.warn(`⚠️ Elemento DOM no encontrado: ${tableId}`);
        }
    });

    setTimeout(() => {
        console.log('📊 Resumen final de tablas:', {
            configuradas: Object.keys(modulosConfig).length,
            inicializadas: Object.keys(window.tableManager.tables).length,
            tablas: window.tableManager.tables
        });
        
        if (Object.keys(window.tableManager.tables).length > 0) {
            mostrarNotificacion('Sistema inicializado correctamente', 'success');
        } else {
            mostrarNotificacion('No se pudieron inicializar las tablas', 'warning');
        }
    }, 1000);
}

function inicializarSistema() {
    console.log('🚀 Inicializando sistema con verificación mejorada...');
    
    if (!window.api) {
        console.error('❌ API no disponible, recreando...');
        window.api = new ApiClient();
    }
    
    if (!window.tableManager) {
        console.error('❌ TableManager no disponible, recreando...');
        window.tableManager = new TableManager(window.api);
    }
    
    console.log('✅ Instancias verificadas:', {
        api: !!window.api,
        tableManager: !!window.tableManager,
        tables: window.tableManager ? window.tableManager.tables : 'no tableManager'
    });
    
    let modulosConfig;
    
    if (window.configManager) {
        console.log('✅ Usando ConfigManager con nueva estructura');
        const modulos = window.configManager.getModulosConfigurados();
        modulosConfig = {};
        
        modulos.forEach(modulo => {
            const columnas = window.configManager.getColumnasConfig(modulo);
            if (columnas && columnas.length > 0) {
                modulosConfig[modulo] = columnas;
            }
        });
    } else if (typeof columnasConfig !== 'undefined') {
        console.log('✅ Usando estructura anterior (columnasConfig)');
        modulosConfig = columnasConfig;
    } else {
        console.error('❌ No se encontró configuración de columnas');
        mostrarNotificacion('Error de configuración: No se encontró configuración de columnas', 'error');
        return;
    }

    console.log('📋 Módulos configurados para inicialización:', Object.keys(modulosConfig));

    // SOLO inicializar tablas si los elementos DOM existen
    let tablasInicializadas = 0;
    
    Object.keys(modulosConfig).forEach(modulo => {
        const tableId = window.tableManager.generarTableId(modulo);
        const tableElement = document.getElementById(tableId);
        
        console.log(`🔍 Verificando tabla: ${tableId} para módulo: ${modulo}`);
        
        if (tableElement) {
            console.log(`✅ Inicializando tabla: ${tableId}`);
            try {
                window.tableManager.inicializarTabla(tableId, modulo, modulosConfig[modulo]);
                console.log(`✅ Tabla ${tableId} inicializada correctamente`);
                tablasInicializadas++;
            } catch (error) {
                console.error(`❌ Error inicializando tabla ${tableId}:`, error);
            }
        } else {
            console.log(`⏳ Tabla ${tableId} no encontrada en DOM (se inicializará cuando se necesite)`);
        }
    });

    setTimeout(() => {
        console.log('📊 Resumen final de tablas:', {
            configuradas: Object.keys(modulosConfig).length,
            inicializadas: tablasInicializadas,
            tablas: Object.keys(window.tableManager.tables)
        });
        
        if (tablasInicializadas > 0) {
            mostrarNotificacion(`Sistema inicializado - ${tablasInicializadas} tablas listas`, 'success');
        } else {
            console.log('ℹ️ No se inicializaron tablas aún - se inicializarán bajo demanda');
        }
    }, 1000);
}

function recargarTabla(tableId) {
    if (window.tableManager) {
        window.tableManager.cargarTabla(tableId);
        mostrarNotificacion('Tabla actualizada', 'success');
    }
}

function configurarBusquedaGlobal() {
    const busquedaGlobal = document.getElementById('busquedaGlobal');
    if (busquedaGlobal) {
        busquedaGlobal.addEventListener('input', function(e) {
            const termino = e.target.value.toLowerCase();
            console.log('Búsqueda global:', termino);
        });
    }
}

function actualizarContadores() {
    if (window.tableManager) {
        Object.keys(window.tableManager.tables).forEach(tableId => {
            const contador = document.getElementById(`contador-${tableId}`);
            if (contador) {
                contador.textContent = 'Cargando...';
            }
        });
    }
}

function inicializarEstructuraMejorada() {
    configurarBusquedaGlobal();
    actualizarContadores();
    
    console.log('✅ Estructura mejorada inicializada');
}

setTimeout(inicializarEstructuraMejorada, 2000);

function cargarPrimeraTabla() {
    if (!window.tableManager || !window.tableManager.tables) {
        console.error('❌ TableManager no disponible para cargar primera tabla');
        return;
    }
    
    const primerModulo = Object.keys(CONFIGURACION_SISTEMA.modulos)[0];
    if (primerModulo) {
        const tabId = window.configManager ? 
            window.configManager.convertirModuloATabId(primerModulo) : 
            primerModulo;
            
        console.log(`🎯 Cargando primer módulo automáticamente: ${primerModulo}`);
        cargarModulo(primerModulo, tabId);
    }
}
// filtro: { titulo, parametros } cuando el listado se abre desde el panel de inicio
function cargarModuloMenu(modulo, filtro = null) {
    if (window.disenador?.salir(() => cargarModuloMenu(modulo, filtro))) return; // primero: puede haber un registro abierto debajo
    if (window.ficha?.salir(() => cargarModuloMenu(modulo, filtro))) return;
    if (window.roles?.salir(() => cargarModuloMenu(modulo, filtro))) return;
    console.log(`📂 Cargando módulo: ${modulo}`);
    
    window.filtroPanel = filtro;
    const pedido = cargarModuloMenu.pedido = (cargarModuloMenu.pedido || 0) + 1;
    window.panelInicio?.cerrar();
    window.calendario?.cerrar();
    window.ficha?.entrar(modulo);
    if (modulo === 'panel') {
        window.panelInicio.abrir();
        return;
    }
    if (modulo === 'roles') {
        window.roles.abrir();
        return;
    }
    if (modulo === 'modulos') {
        window.modulos.abrir();
        return;
    }
    if (modulo === 'acceso_ia') {
        window.accesoIA.abrir();
        return;
    }
    
    if (!window.configManager || !window.tableManager) {
        console.error('❌ ConfigManager o TableManager no disponibles');
        setTimeout(() => cargarModuloMenu(modulo), 500);
        return;
    }
    
    const moduloConfig = CONFIGURACION_SISTEMA.modulos[modulo];
    if (!moduloConfig) {
        console.error(`❌ Configuración no encontrada para módulo: ${modulo}`);
        return;
    }
    
    // cfg: Actualizar clase active en TODOS los menús (sidebar y navbar móvil)
    document.querySelectorAll('[data-modulo]').forEach(item => {
        item.classList.remove('active');
    });
    
    // Marcar como activo el módulo seleccionado en todos los menús
    document.querySelectorAll(`[data-modulo="${modulo}"]`).forEach(item => {
        item.classList.add('active');
    });
    
    const contenido = document.getElementById('contenido-modulo');
    if (!contenido) {
        console.error('❌ No se encontró el contenedor de contenido');
        return;
    }
    
    const tableId = window.tableManager.generarTableId(modulo);
    
    // ⭐ DESTRUIR Y LIMPIAR SIEMPRE
    const $tablaAnterior = $(`#${tableId}`);
    if ($tablaAnterior.length && $tablaAnterior.data('bootstrap.table')) {
        console.log(`🗑️ Destruyendo tabla anterior: ${tableId}`);
        $tablaAnterior.bootstrapTable('destroy');
    }
    
    if (window.tableManager.tables[tableId]) {
        console.log(`🧹 Limpiando registro: ${tableId}`);
        delete window.tableManager.tables[tableId];
    }
    
    // Generar HTML
    contenido.innerHTML = window.generadorHTML.generarContenidoModuloHTML(modulo, moduloConfig, tableId);
    
    // Inicializar tabla. Los filtros se piden durante la misma espera, para que el listado salga ya filtrado
    const filtrosListos = window.filtros?.preparar(modulo, !!filtro);
    setTimeout(async () => {
        await filtrosListos;
        if (pedido !== cargarModuloMenu.pedido) return; // mientras tanto se abrió otro módulo
        try {
            const columnasConfig = window.configManager.getColumnasConfig(modulo);
            
            if (!columnasConfig || columnasConfig.length === 0) {
                console.error(`❌ No hay configuración de columnas para: ${modulo}`);
                return;
            }
            
            const tableElement = document.getElementById(tableId);
            if (!tableElement) {
                console.error(`❌ No se pudo crear la tabla: ${tableId}`);
                return;
            }
            
            // ⭐ SIEMPRE INICIALIZAR (sin condicionales)
            console.log(`🔄 Inicializando tabla: ${tableId}`);
            window.tableManager.inicializarTabla(tableId, modulo, columnasConfig);
            
            // ⭐ ESTABLECER LA TABLA ACTIVA PARA QUE EL REFRESH FUNCIONE
            window.tableManager.currentActiveTable = tableId;
			console.log(`🎯 Tabla activa establecida: ${tableId}`);
			window.filtros?.montar(modulo);
			
			// ⭐ NO LLAMAR A cargarTabla - Bootstrap Table carga automáticamente
			console.log(`✅ Módulo ${modulo} cargado - tabla inicializada`);
            
        } catch (error) {
            console.error(`❌ Error cargando módulo ${modulo}:`, error);
        }
    }, 250);
}

// Hacer la función disponible globalmente
window.cargarModuloMenu = cargarModuloMenu;

document.addEventListener('DOMContentLoaded', function() {
    const menuToggle = document.getElementById('menu-toggle');
    if (menuToggle) {
        menuToggle.addEventListener('click', function() {
            const sidebar = document.getElementById('sidebar-wrapper');
            sidebar.classList.toggle('toggled');
        });
    }
});

function toggleSidebar() {
    const sidebar = document.getElementById('sidebar-wrapper');
    if (sidebar) {
        sidebar.classList.toggle('active');
    }
}

// Función para filtrar tabla en tiempo real
function filtrarTabla(tableId, searchTerm) {
    const table = $(`#${tableId}`);
    if (table.length && table.bootstrapTable) {
        // Aplicar filtro usando Bootstrap Table
        table.bootstrapTable('filterBy', {}, {
            'filterAlgorithm': function(row, filters) {
                if (!searchTerm || searchTerm.trim() === '') {
                    return true;
                }
                
                const searchLower = searchTerm.toLowerCase();
                
                // Buscar en todos los campos de la fila
                for (let field in row) {
                    if (row[field] && row[field].toString().toLowerCase().includes(searchLower)) {
                        return true;
                    }
                }
                return false;
            }
        });
    }
}

// Descarga el listado en Excel: las columnas visibles y todos los registros de la búsqueda y el filtro activos
async function exportarExcel(modulo, boton) {
    const tableId = window.tableManager.generarTableId(modulo);
    const tabla = $(`#${tableId}`);
    const { limit, offset, page, ...consulta } = window.tableManager.tables[tableId]?.consulta || {};
    const columnas = tabla.bootstrapTable('getVisibleColumns').map(c => c.field).filter(c => c !== 'operate');
    if (!columnas.length) {
        mostrarNotificacion('No hay columnas visibles para exportar', 'warning');
        return;
    }
    if (!tabla.bootstrapTable('getOptions').totalRows) {
        mostrarNotificacion('No hay registros para exportar', 'warning');
        return;
    }

    boton.disabled = true;
    try {
        const parametros = new URLSearchParams({ ...consulta, module: modulo, exportar: 'xlsx', columnas: columnas.join(',') });
        const response = await fetch(`${rutaApiModulo(modulo).url}?${parametros}`, { headers: auth.headersSesion() });
        if (response.status === 401) {
            auth.manejarSesionInvalida();
            return;
        }
        if (!response.ok || !(response.headers.get('Content-Type') || '').includes('spreadsheetml')) {
            const error = await response.json().catch(() => ({}));
            throw new Error(error.message || 'No se pudo exportar el listado');
        }
        const hoy = new Date();
        const fecha = [hoy.getFullYear(), hoy.getMonth() + 1, hoy.getDate()].map(n => String(n).padStart(2, '0')).join('-');
        const enlace = document.createElement('a');
        enlace.href = URL.createObjectURL(await response.blob());
        enlace.download = `${window.configManager.getNombrePlural(modulo).replace(/[\\/:*?"<>|]/g, ' ')} ${fecha}.xlsx`;
        document.body.appendChild(enlace);
        enlace.click();
        enlace.remove();
        setTimeout(() => URL.revokeObjectURL(enlace.href), 60000);
    } catch (error) {
        console.error('Error al exportar:', error);
        mostrarNotificacion(panelInicio.escapar(error.message), 'error');
    } finally {
        boton.disabled = false;
    }
}

// Función para imprimir tabla
function imprimirTabla(tableId) {
    mostrarNotificacion('Preparando impresión...', 'info');
    
    // Implementar lógica de impresión
    setTimeout(() => {
        window.print();
    }, 500);
}

// Actualizar contador de registros
function actualizarContador(tableId, total, activos = 0) {
    const contadorElement = document.getElementById(`contador-${tableId}`);
    const activosElement = document.getElementById(`activos-${tableId}`);
    
    if (contadorElement) {
        // Animación de contador
        animateNumber(contadorElement, 0, total, 1000);
    }
    
    if (activosElement) {
        animateNumber(activosElement, 0, activos, 1200);
    }
}

// Función para animar números
function animateNumber(element, start, end, duration) {
    const startTime = performance.now();
    const difference = end - start;
    
    function step(currentTime) {
        const elapsedTime = currentTime - startTime;
        const progress = Math.min(elapsedTime / duration, 1);
        
        // Función de easing
        const easedProgress = 1 - Math.pow(1 - progress, 3);
        const currentNumber = Math.floor(start + (difference * easedProgress));
        
        element.textContent = currentNumber.toLocaleString();
        
        if (progress < 1) {
            requestAnimationFrame(step);
        }
    }
    
    requestAnimationFrame(step);
}

// Inicializar tooltips
function inicializarTooltips() {
    const tooltipTriggerList = [].slice.call(document.querySelectorAll('[data-bs-toggle="tooltip"]'));
    const tooltipList = tooltipTriggerList.map(function (tooltipTriggerEl) {
        return new bootstrap.Tooltip(tooltipTriggerEl);
    });
}

// Ejecutar al cargar
document.addEventListener('DOMContentLoaded', function() {
    inicializarTooltips();
    
    // Inicializar búsqueda en tiempo real para todos los campos de búsqueda
    document.querySelectorAll('[id^="search-tabla"]').forEach(searchInput => {
        let timeoutId;
        searchInput.addEventListener('input', function() {
            clearTimeout(timeoutId);
            timeoutId = setTimeout(() => {
                const tableId = this.id.replace('search-', '');
                filtrarTabla(tableId, this.value);
            }, 300);
        });
    });
});

// Función para generar botones personalizados de Bootstrap Table
window.buttons = {
    btnNuevo: {
        text: 'Nuevo',
        icon: 'bi bi-plus-circle',
        event: function () {
            // Buscar el toolbar que tiene el data-modulo
			const table = this.$el;
			let modulo = table.attr('data-modulo')
            
            console.log('Módulo detectado:', modulo);
            
            if (!modulo) {
                console.error('No se pudo detectar el módulo');
                return;
            }
            
            // Abrir modal
            if (typeof abrirModal === 'function') {
                console.log('Abriendo modal para:', modulo);
                abrirModal(modulo);
            } else {
                console.error('Función abrirModal no disponible');
            }
        },
        attributes: {
            title: 'Crear nuevo registro',
            'data-bs-toggle': 'tooltip'
        }
    }
};


// Función unificada para ejecutar acciones
async function ejecutarAccion(modulo, accion, id, requiereConfirmacion = false) {
    console.log(`Ejecutando acción: ${accion} en ${modulo} #${id}`);
    
    // Manejo de confirmación
    if (requiereConfirmacion) {
        const nombreModulo = window.configManager ? 
            window.configManager.getNombreModulo(modulo) : modulo;
        
        const mensajes = {
            'eliminar': `¿Está seguro de eliminar este ${nombreModulo.toLowerCase()}?`,
            'anular': `¿Está seguro de anular esta ${nombreModulo.toLowerCase()}?`,
            'cerrar': `¿Está seguro de cerrar este ${nombreModulo.toLowerCase()}?`
        };
        
        const mensaje = mensajes[accion] || `¿Está seguro de realizar esta acción?`;
        
         const confirmar = await window.sistemaNotificaciones.confirmacion(
            mensaje 
        );
        
        if (!confirmar) {
            return;
        }
    }
    
    // Ejecutar acción según el tipo
    switch(accion) {
        case 'editar':
            editar(modulo, id);
            break;
        case 'eliminar':
            eliminar(modulo, id);
            break;
        case 'ver':
            verDetalle(modulo, id);
            break;
        case 'imprimir':
            imprimir(modulo, id);
            break;
        case 'anular':
            anular(modulo, id);
            break;
        case 'cerrar':
            cerrarTurno(modulo, id);
            break;
        default:
            console.warn(`Acción '${accion}' no está implementada`);
            mostrarNotificacion(`Acción ${accion} no implementada`, 'info');
    }
}


function imprimir(modulo, id) {
    console.log(`Imprimir: ${modulo} #${id}`);
    mostrarNotificacion(`Imprimir ${modulo} #${id} - Por implementar`, 'info');
}

async function anular(modulo, id) {
    console.log(`Anular: ${modulo} #${id}`);
    try {
        // Aquí harías la llamada al API para anular
        mostrarNotificacion(`${modulo} #${id} anulado correctamente`, 'success');
        window.tableManager.refrescarTablaActual();
    } catch (error) {
        mostrarNotificacion(`Error al anular: ${panelInicio.escapar(error.message)}`, 'error');
    }
}

async function cerrarTurno(modulo, id) {
    console.log(`Cerrar turno: ${modulo} #${id}`);
    try {
        // Aquí harías la llamada al API para cerrar turno
        mostrarNotificacion(`Turno #${id} cerrado correctamente`, 'success');
        window.tableManager.refrescarTablaActual();
    } catch (error) {
        mostrarNotificacion(`Error al cerrar turno: ${panelInicio.escapar(error.message)}`, 'error');
    }
}

// Hacer función disponible globalmente
window.ejecutarAccion = ejecutarAccion;

console.log('Botones registrados:', Object.keys(window.buttons));

// ==========================================
// FORMATEADORES DE IMAGEN (agregar al final del archivo)
// ==========================================

/**
 * Formateador para mostrar imágenes en celdas de tabla
 */
window.formatearCeldaImagen = function(value, row, index, field) {
    if (!value || value === 'null' || value === '') {
        return '<span class="text-muted">-</span>';
    }
    
    value = window.generadorHTML.escaparHTML(value);
    return `<img src="${value}" 
                 class="img-thumbnail" 
                 style="max-width: 50px; max-height: 50px; object-fit: cover; cursor: pointer;"
                 onclick="verImagenCompleta(this.getAttribute('src'))"
                 title="Click para ver en grande">`;
};

/**
 * Función para ver imagen en grande en un modal
 */
window.verImagenCompleta = function(url) {
    const modal = `
        <div class="modal fade" id="modalImagen" tabindex="-1">
            <div class="modal-dialog modal-dialog-centered modal-lg">
                <div class="modal-content">
                    <div class="modal-header">
                        <h5 class="modal-title">Vista de imagen</h5>
                        <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                    </div>
                    <div class="modal-body text-center">
                        <img src="${window.generadorHTML.escaparHTML(url)}" class="img-fluid" style="max-height: 70vh;">
                    </div>
                </div>
            </div>
        </div>
    `;
    
    // Eliminar modal anterior si existe
    const oldModal = document.getElementById('modalImagen');
    if (oldModal) oldModal.remove();
    
    // Agregar y mostrar nuevo modal
    document.body.insertAdjacentHTML('beforeend', modal);
    const modalElement = new bootstrap.Modal(document.getElementById('modalImagen'));
    modalElement.show();
    
    // Limpiar al cerrar
    document.getElementById('modalImagen').addEventListener('hidden.bs.modal', function() {
        this.remove();
    });
};