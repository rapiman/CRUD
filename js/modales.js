// modales.js - Sistema de modales totalmente configurable

class ModalManager {
    // La ficha (js/ficha.js) usa otra instancia, con su propio lugar en la página y un prefijo para no repetir ids
    constructor(apiClient, tableManager, cuerpo = '#modalGenericoBody', prefijo = '') {
		this.api = apiClient;
		this.tableManager = tableManager;
		this.cuerpo = cuerpo;
		this.prefijo = prefijo;
		this.currentModulo = null;
		this.currentId = null;
		this.modalElement = null;
		this.relationSelectors = {}; // Para relaciones M:M
		this.relation1NEditors = {}; // Para relaciones 1:N
		
		console.log('✅ GestorModales inicializado');
	}

    // Obtener configuración de campos usando la nueva estructura
    // cfg: Retorna COPIA PROFUNDA para evitar caché de opciones
    getCamposConfig(modulo) {
        let configOriginal;
        
        if (window.configManager) {
            configOriginal = window.configManager.getCamposConfig(modulo);
        } else if (window.ConfigUtil) {
            // Fallback usando ConfigUtil
            configOriginal = window.ConfigUtil.getCamposFormulario(modulo);
        } else {
            console.error('❌ No hay ConfigManager ni ConfigUtil disponible');
            return [];
        }
        
        // cfg: Hacer copia profunda para que cada modal tenga opciones frescas
        if (configOriginal && configOriginal.length > 0) {
            return JSON.parse(JSON.stringify(configOriginal));
        }
        
        return [];
    }

    // Obtener nombre legible del módulo
    // En getNombreModulo, eliminar el fallback hardcodeado:
	getNombreModulo(modulo) {
		if (window.configManager) {
			return window.configManager.getNombreModulo(modulo);
		} else if (window.ConfigUtil) {
			return window.ConfigUtil.getNombreSingular(modulo);
		} else {
			// ELIMINAR FALLBACK HARCODEADO - lanzar error
			throw new Error(`ConfigManager no disponible para obtener nombre del módulo: ${modulo}`);
		}
	}

    // Obtener título de formulario
    getTituloFormulario(modulo, esEdicion = false, id = null) {
        if (window.configManager) {
            return window.configManager.getTituloFormulario(modulo, esEdicion, id);
        } else if (window.ConfigUtil) {
            return window.ConfigUtil.getTituloFormulario(modulo, esEdicion, id);
        } else {
            const nombre = this.getNombreModulo(modulo);
            if (esEdicion) {
                return `Editar ${nombre}${id ? ` #${id}` : ''}`;
            } else {
                return `Nuevo ${nombre}`;
            }
        }
    }
	
	// Conectar eventos de upload para campos tipo file
	conectarEventosFile() {
		const camposConfig = this.getCamposConfig(this.currentModulo);
		
		camposConfig.forEach(campo => {
			if (campo.type === 'file') {
				console.log(`🔌 Conectando evento change para: ${campo.name}`);
				const fileInput = document.getElementById(this.prefijo + campo.name);
				
				if (fileInput) {
					// Remover listener anterior si existe
					const newInput = fileInput.cloneNode(true);
					fileInput.parentNode.replaceChild(newInput, fileInput);
					
					// Conectar nuevo listener
					newInput.addEventListener('change', async (e) => {
						console.log(`🎬 Evento change disparado para: ${campo.name}`);
						
						if (!window.uploadManager) {
							console.error('❌ uploadManager no disponible');
							mostrarNotificacion('Sistema de subida no disponible', 'error');
							return;
						}
						
						try {
							await window.uploadManager.handleFileUpload(e.target, { ...campo, name: this.prefijo + campo.name, campo: campo.name, modulo: this.currentModulo });
						} catch (error) {
							console.error('❌ Error subiendo archivo:', error);
						}
					});
					
					console.log(`✅ Evento conectado para: ${campo.name}`);
				} else {
					console.warn(`⚠️ Input file no encontrado: ${campo.name}`);
				}
			}
		});
	}

    // Abrir modal para crear nuevo registro
    async abrirModalCrear(modulo) {
        this.currentModulo = modulo;
        this.currentId = null;
        this.estado = {};
        
        console.log('🆕 Abriendo modal crear para módulo:', modulo);
        
        try {
            const titulo = this.getTituloFormulario(modulo, false);
            const camposConfig = this.getCamposConfig(modulo);
            
            if (!camposConfig || camposConfig.length === 0) {
                throw new Error(`No hay configuración de campos para el módulo: ${modulo}`);
            }
            
            console.log('📋 Campos config encontrados:', camposConfig.length, 'campos');
            
            await this.cargarDatosDependientes(modulo, camposConfig);
            const formularioHTML = this.generarFormulario(await this.fijarBloqueados(modulo, camposConfig, null, null));
            
            this.mostrarModal(titulo, formularioHTML);
            this.configurarEventosGuardar();
			
			setTimeout(() => {
				this.inicializarRelacionesMM(modulo, null);
				this.inicializarRelaciones1N(modulo, null);
			}, 200);
            
        } catch (error) {
            console.error('❌ Error abriendo modal crear:', error);
            mostrarNotificacion('Error al abrir formulario: ' + panelInicio.escapar(error.message), 'error');
        }
    }

    // Abrir modal para editar registro existente
    // En modales.js - método abrirModalEditar (alrededor de línea 190)
	async abrirModalEditar(modulo, id) {
		this.currentModulo = modulo;
		this.currentId = id;
		this.estado = {};
		
		console.log('✏️ Abriendo modal editar para módulo:', modulo, 'ID:', id);
		
		try {
			let registro;
			let titulo;
			
			// Caso especial para perfil_usuario - mínimos cambios
			if (modulo === 'perfil_usuario') {
				// 1. Usar datos del usuario actual en lugar de buscar
				registro = auth.obtenerUsuario();
				if (!registro) {
					throw new Error('No hay sesión activa');
				}
				// 2. Usar el ID del usuario actual
				this.currentId = registro.id;
				// 3. Título personalizado
				titulo = 'Editar Mi Perfil';
			} else {
				// cfg: Usar método obtener directo por ID en lugar de listar todos
				try {
					const respuesta = await this.api.request({
						module: modulo,
						id: id,
						action: 'obtener'
					});
					
					if (respuesta.success && respuesta.data) {
						registro = respuesta.data;
						this.estado.version = respuesta.version;
						console.log('✅ Registro obtenido directamente por ID');
					}
				} catch (e) {
					console.log('⚠️ Método obtener falló, usando fallback...', e.message);
				}
				
				// Fallback: buscar en listado si obtener falló
				if (!registro) {
					console.log('🔄 Usando fallback: listar y buscar...');
					const respuesta = await this.api.listar(modulo, 1, 10000);
					registro = respuesta.data.find(item => item.id == id);
				}
				
				if (!registro) {
					throw new Error('Registro no encontrado');
				}
				
				titulo = this.getTituloFormulario(modulo, true, id);
			}
			
			// El resto del código es EXACTAMENTE IGUAL
			const camposConfig = this.getCamposConfig(modulo);
			
			if (!camposConfig || camposConfig.length === 0) {
				throw new Error(`No hay configuración de campos para el módulo: ${modulo}`);
			}
			
			await this.cargarDatosDependientes(modulo, camposConfig);
			const formularioHTML = this.generarFormulario(await this.fijarBloqueados(modulo, camposConfig, registro, id), registro);
			
			this.mostrarModal(titulo, formularioHTML);
			this.configurarEventosGuardar();
			if (modulo === 'perfil_usuario') this.pedirClaveConCorreo(registro.email);
			
			setTimeout(() => {
				this.inicializarRelacionesMM(modulo, registro);
				this.inicializarRelaciones1N(modulo, registro);
			}, 200);
			
		} catch (error) {
			console.error('❌ Error al cargar datos para edición:', error);
			mostrarNotificacion('Error al cargar datos del registro: ' + panelInicio.escapar(error.message), 'error');
		}
	}
	
	// Abrir modal para ver detalles (solo lectura)
	async abrirModalVerDetalle(modulo, id) {
		this.currentModulo = modulo;
		this.currentId = id;
		
		console.log('👁️ Abriendo modal ver detalle para módulo:', modulo, 'ID:', id);
		
		try {
			// cfg: Usar método obtener directo por ID en lugar de listar todos
			let registro;
			
			try {
				// Intentar obtener directamente por ID
				const respuesta = await this.api.request({
					module: modulo,
					id: id,
					action: 'obtener'
				});
				
				if (respuesta.success && respuesta.data) {
					registro = respuesta.data;
					console.log('✅ Registro obtenido directamente por ID');
				}
			} catch (e) {
				console.log('⚠️ Método obtener falló, usando fallback...', e.message);
			}
			
			// Fallback: buscar en listado si obtener falló
			if (!registro) {
				console.log('🔄 Usando fallback: listar y buscar...');
				const respuesta = await this.api.listar(modulo, 1, 10000);
				registro = respuesta.data.find(item => item.id == id);
			}
			
			if (!registro) {
				throw new Error('Registro no encontrado');
			}
			
			const nombreModulo = this.getNombreModulo(modulo);
			const titulo = `Detalle de ${nombreModulo} ${window.configManager.nombreId(modulo, id)}`;
			const camposConfig = this.camposDetalle(modulo).filter(c => !c.oculto);
			
			if (!camposConfig || camposConfig.length === 0) {
				throw new Error(`No hay configuración de campos para el módulo: ${modulo}`);
			}
			
			await this.cargarDatosDependientes(modulo, camposConfig);
			
			for (const campo of camposConfig.filter(c => c.type === 'relation-1n')) {
				registro[campo.name] = await this.filasHijasDetalle(modulo, campo, id);
			}
			for (const campo of camposConfig.filter(c => c.type === 'relation-mm')) {
				registro[campo.name] = await this.itemsRelacionadosMM(modulo, campo, id);
			}
			
			// Generar HTML de solo lectura
			const detalleHTML = this.generarVistaDetalle(camposConfig, registro);
			
			// Mostrar modal sin botón guardar
			this.mostrarModalDetalle(titulo, detalleHTML);
			
		} catch (error) {
			console.error('❌ Error al cargar detalles:', error);
			mostrarNotificacion('Error al cargar detalles: ' + panelInicio.escapar(error.message), 'error');
		}
	}

	/** El diseño no deja cambiar este campo. Algunos se llenan solo al crear. */
	bloqueado(campo, id) { return !!campo.bloqueado && (!!id || !campo.pedirAlCrear); }

	/** Campos del formulario. Los que el diseño dejó de solo lectura llevan en "fijo" lo que se muestra en vez del control. */
	async fijarBloqueados(modulo, campos, registro, id) {
		const detalle = { ...registro };
		for (const c of campos.filter(c => this.bloqueado(c, id))) {
			if (!id) detalle[c.name] = c.type.startsWith('relation-') ? [] : c.type === 'checkbox' ? ['true', '1', true].includes(c.default) : c.default;
			else if (c.type === 'relation-1n') detalle[c.name] = await this.filasHijasDetalle(modulo, c, id);
			else if (c.type === 'relation-mm') detalle[c.name] = await this.itemsRelacionadosMM(modulo, c, id);
			const molde = document.createElement('template');
			molde.innerHTML = this.generarVistaDetalle([c], detalle);
			c.fijo = molde.content.querySelector('.col-md-6')?.innerHTML ?? '';
		}
		return campos.filter(c => c.fijo || !this.debeExcluirCampo(c.name, modulo, id));
	}

	// Campos que se muestran de un registro. Los módulos sin formulario usan las columnas de su lista
	camposDetalle(modulo) {
		const campos = this.getCamposConfig(modulo);
		return campos.length ? campos : (window.CONFIGURACION_SISTEMA.modulos[modulo]?.columnasTablas || [])
			.filter(c => c.field !== 'operate')
			.map(c => ({ name: c.field, label: c.title, type: c.field.startsWith('fecha') ? 'datetime' : 'text' }));
	}

	// Textos de las filas hijas para el detalle, por ejemplo "Vacuna: Antirrábica, Aplicada: 10-05-2024"
	async filasHijasDetalle(modulo, campo, id) {
		const respuesta = await this.api.request({ module: modulo, relation_1n: campo.name, parent_id: id });
		const moduloHijo = campo.options?.moduloHijo;
		const camposHijo = [];
		for (const c of this.getCamposConfig(moduloHijo) || []) {
			camposHijo.push(c.type === 'select' ? { ...c, options: await this.obtenerOpcionesSelect(moduloHijo, c) } : c);
		}
		return (respuesta.data || []).map(fila => camposHijo
			.filter(c => fila[c.name] !== null && fila[c.name] !== undefined && fila[c.name] !== '')
			.map(c => `${c.label}: ${this.textoDetalle(c, fila[c.name])}`).join(', '));
	}

	// Valor de un campo como texto simple (sin HTML)
	textoDetalle(campo, valor) {
		if (campo.type === 'checkbox') return valor ? 'Sí' : 'No';
		if (campo.type === 'select') {
			const opcion = (Array.isArray(campo.options) ? campo.options : []).find(opt => opt.value == valor);
			return opcion ? opcion.text : valor;
		}
		if (['date', 'datetime', 'datetime-local'].includes(campo.type)) return this.tableManager.fechaCampoFormatter(valor);
		return formatoNumero(campo, valor) ?? valor;
	}

	// Generar HTML para vista de detalle (solo lectura)
	generarVistaDetalle(camposConfig, datos) {
		const texto = v => window.generadorHTML.escaparHTML(v); // los datos nunca se interpretan como HTML
		let html = '<div class="row g-3">';
		
		camposConfig.forEach(campo => {
			const valor = datos[campo.name];
			
			// Saltar campos que no queremos mostrar en detalle
			if (['created_at', 'updated_at', 'password'].includes(campo.name)) {
				return;
			}
			
			html += '<div class="col-md-6">';
			html += `<label class="form-label fw-bold text-muted small">${campo.label}</label>`;
			
			// Formatear según tipo de campo
			if (campo.type === 'checkbox') {
				const valorTexto = valor ? 
					'<span class="badge bg-success"><i class="bi bi-check-circle"></i> Sí</span>' : 
					'<span class="badge bg-secondary"><i class="bi bi-x-circle"></i> No</span>';
				html += `<div class="form-control-plaintext">${valorTexto}</div>`;
				
			} else if (campo.type === 'file') {
				// Mostrar imagen grande si existe
				if (valor && valor !== 'null' && valor !== '') {
					const imagen = texto(valor);
					html += `
						<div class="mt-2">
							<img src="${imagen}" 
								 class="img-thumbnail d-block" 
								 style="max-width: 100%; max-height: 300px; object-fit: contain; cursor: pointer;"
								 onclick="verImagenCompleta(this.getAttribute('src'))"
								 title="Click para ver en grande">
						</div>
					`;
				} else {
					html += '<div class="form-control-plaintext text-muted">Sin imagen</div>';
				}
				
			} else if (campo.type === 'select-multiple') {
				// Mostrar lista de valores seleccionados
				const valores = datos.categorias || datos[campo.name] || '';
				html += `<div class="form-control-plaintext">${texto(valores) || '<span class="text-muted">Ninguno</span>'}</div>`;
				
			} else if (campo.type === 'select') {
				html += `<div class="form-control-plaintext">${texto(this.textoDetalle(campo, valor)) || '<span class="text-muted">-</span>'}</div>`;
				
			} else if (campo.type === 'relation-1n') {
				const filas = (valor || []).map(fila => `<li>${texto(fila)}</li>`).join('');
				html += filas ? `<ul class="mb-0 ps-3">${filas}</ul>` : '<div class="form-control-plaintext text-muted">Ninguno</div>';
				
			} else if (campo.type === 'textarea') {
				html += `<div class="form-control-plaintext" style="white-space: pre-wrap;">${texto(valor) || '<span class="text-muted">Sin descripción</span>'}</div>`;
				
			} else if (campo.name.includes('precio') && formatoNumero(campo, valor) === null) {
				// Formatear precios
				const precioFormateado = valor ? `$ ${Number(valor).toLocaleString('es-CL')}` : '$0';
				html += `<div class="form-control-plaintext fw-bold">${precioFormateado}</div>`;
				
			} else if (campo.type === 'relation-mm') {
				const nombres = (valor || []).map(item => texto(item[campo.options?.mostrar || campo.options?.campoNombre || 'nombre'])).join(', ');
				html += `<div class="form-control-plaintext">${nombres || '<span class="text-muted">Ninguno</span>'}</div>`;

			} else {
				// Campo de texto normal
				html += `<div class="form-control-plaintext">${texto(this.textoDetalle(campo, valor)) || '<span class="text-muted">-</span>'}</div>`;
			}
			
			html += '</div>';
		});
		
		html += '</div>';
		return html;
	}

	// Mostrar modal de detalle (sin botón guardar)
	mostrarModalDetalle(titulo, contenido) {
		console.log('👁️ Mostrando modal detalle:', titulo);
		
		// Actualizar contenido
		document.getElementById('modalGenericoTitle').querySelector('.modal-title-text').textContent = titulo;
		document.getElementById('modalGenericoBody').innerHTML = contenido;
		
		// cfg: Ocultar botón guardar con validación
		const botonGuardar = document.getElementById('modalGenericoGuardar');
		if (botonGuardar) {
			botonGuardar.style.display = 'none';
		}
		
		// Cambiar texto del botón cerrar
		const footer = document.querySelector('#modalGenerico .modal-footer');
		footer.innerHTML = `
			<button type="button" class="btn btn-secondary" data-bs-dismiss="modal">
				<i class="bi bi-x-circle me-1"></i>
				Cerrar
			</button>
		`;
		
		// Mostrar modal
		const modalElement = document.getElementById('modalGenerico');
		this.modalElement = new bootstrap.Modal(modalElement);
		this.modalElement.show();
		
		console.log('✅ Modal detalle mostrado');
	}

    // Opciones de un select: lista fija [{value,text}] o las filas de otro módulo
    // {"modulo":"bodegas","campoId":"id","campoNombre":"nombre"}.
    async obtenerOpcionesSelect(modulo, campo) {
        if (modulo === 'usuarios' && (campo.name === 'rol' || campo.name === 'rol_id')) {
            const respuesta = await this.api.request({ module: 'usuarios', roles: 'true' });
            return respuesta.data.map(rol => ({
                value: campo.name === 'rol' ? rol.codigo : rol.id,
                text: rol.nombre
            }));
        }
        
        const config = typeof campo.options === 'string' ? JSON.parse(campo.options) : campo.options;
        if (Array.isArray(config)) return config;
        if (!config || !config.modulo) return [];
        
        campo.options = []; // si la carga falla, el formulario igual debe abrir
        try {
            const respuesta = await this.api.listar(config.modulo, 1, 10000);
            return respuesta.data.map(item => ({
                value: item[config.campoId || 'id'],
                text: item[config.mostrar || config.campoNombre || 'nombre']
            }));
        } catch (error) {
            mostrarNotificacion(`No se pudieron cargar las opciones de "${campo.label}": ${panelInicio.escapar(error.message)}`, 'warning');
            return [];
        }
    }

    // Cargar datos para selects dependientes
    async cargarDatosDependientes(modulo, camposConfig) {
        console.log('🔄 Cargando datos dependientes para:', modulo);
        
        for (let campo of camposConfig) {
            try {
                if (campo.type === 'select' && campo.name === 'categoria_padre_id') {
                    const respuesta = await this.api.listar('categorias', 1, 100);
                    campo.options = respuesta.data.map(cat => ({
                        value: cat.id,
                        text: cat.nombre
                    }));
                    console.log('📂 Categorías padre cargadas:', campo.options.length);
                    
                } else if (campo.type === 'select-multiple' && campo.name === 'categoria_ids') {
                    const respuesta = await this.api.listar('categorias', 1, 100);
                    campo.options = respuesta.data.map(cat => ({
                        value: cat.id,
                        text: cat.nombre
                    }));
                    console.log('📂 Categorías múltiples cargadas:', campo.options.length);
                    
                } else if (campo.type === 'select') {
                    campo.options = await this.obtenerOpcionesSelect(modulo, campo);
                }
				else if (campo.type === 'relation-mm') {
					// No necesitamos cargar nada aquí
					// El componente RelationMMSelector carga sus propios datos
					console.log('🔗 Relación M:M detectada:', campo.name);
				}
            } catch (error) {
                console.warn('⚠️ Error cargando datos para campo:', campo.name, error);
            }
        }
    }

	// ========================================
	// MÉTODO PARA RELACIONES M:M
	// ========================================
	async inicializarRelacionesMM(modulo, data = null) {
		this.relationSelectors = {}; // sin esto, lo elegido en otro módulo se enviaría con este
		const moduloConfig = window.CONFIGURACION_SISTEMA.modulos[modulo];
		if (!moduloConfig || !moduloConfig.columnasFormulario) {
			console.log('ℹ️ No hay configuración de formulario para:', modulo);
			return;
		}
		
		// Buscar campos de tipo relation-mm
		const camposRelacionMM = moduloConfig.columnasFormulario.filter(
			campo => campo.type === 'relation-mm' && !this.debeExcluirCampo(campo.name, modulo, this.currentId)
		);
		
		if (camposRelacionMM.length === 0) {
			console.log('ℹ️ No hay campos relation-mm para:', modulo);
			return;
		}
		
		console.log(`🔗 Inicializando ${camposRelacionMM.length} relaciones M:M para:`, modulo);
		
		for (const campo of camposRelacionMM) {
			const containerId = `${this.prefijo}relation-mm-${campo.name}`;
			
			// Items ya seleccionados (si estamos editando)
			let itemsSeleccionados = [];
			if (data && this.currentId) {
				try {
					itemsSeleccionados = await this.itemsRelacionadosMM(modulo, campo, this.currentId);
				} catch (error) {
					// Sin selector el campo no se envía, así que guardar no borra lo que ya había
					this.avisarRelacionNoCargada(containerId, campo, error);
					continue;
				}
			}

			console.log(`🔗 Creando selector para: ${campo.name}`, {
				items: itemsSeleccionados.length,
				data: itemsSeleccionados
			});
			
			// Verificar que el container existe
			const containerElement = document.getElementById(containerId);
			if (!containerElement) {
				console.error(`❌ Container no encontrado: ${containerId}`);
				continue;
			}
			
			// Crear instancia del selector
			try {
				const selector = new RelationMMSelector(containerId, {
					modulo: campo.options?.modulo || 'categorias',
					titulo: this.tituloRelacion(modulo, campo),
					nombreSingular: campo.options?.nombreSingular || 'Item',
					nombrePlural: campo.options?.nombrePlural || 'Items',
					campoId: campo.options?.campoId || 'id',
					campoNombre: campo.options?.mostrar || campo.options?.campoNombre || 'nombre',
					itemsSeleccionados: itemsSeleccionados,
					itemsPorPagina: campo.options?.itemsPorPagina || 10
				});
				
				// Guardar referencia
				this.relationSelectors[campo.name] = selector;
				
				console.log(`✅ Selector creado para: ${campo.name} con ${itemsSeleccionados.length} items`);
			} catch (error) {
				console.error(`❌ Error creando selector para ${campo.name}:`, error);
			}
		}
	}

	// En las bases propias y los módulos con diseño, el nombre del campo es el que se eligió en el diseño
	tituloRelacion(modulo, campo) {
		return window.CONFIGURACION_SISTEMA?.sistema?.basePropia === 'true' || window.CONFIGURACION_SISTEMA?.modulos?.[modulo]?.disenado ? `${window.generadorHTML.escaparHTML(campo.label)}${campo.required ? ' <span class="text-danger">*</span>' : ''}` : null;
	}

	// Filas del otro módulo asociadas a un registro. Si no se pueden listar, quedan con su número.
	async itemsRelacionadosMM(modulo, campo, id) {
		const { modulo: otro, campoId = 'id', campoNombre: propio = 'nombre', mostrar: campoNombre = propio } = campo.options || {};
		const ids = (await this.api.request({ module: modulo, relation_mm: campo.name, parent_id: id })).data;
		if (ids.length === 0) return [];
		let filas = [];
		try {
			filas = (await this.api.listar(otro, 1, 10000)).data;
		} catch (error) {
			console.warn(`No se pudo listar ${otro}:`, error.message);
		}
		return ids.map(x => filas.find(f => f[campoId] === x) || { [campoId]: x, [campoNombre]: `#${x}` });
	}

	avisarRelacionNoCargada(containerId, campo, error) {
		console.error(`Error cargando ${campo.name}:`, error);
		const contenedor = document.getElementById(containerId);
		if (contenedor) {
			contenedor.innerHTML = '<div class="alert alert-warning mb-0">No se pudo cargar esta lista. Lo que tenía guardado no cambiará.</div>';
		}
	}

	// ========================================
	// MÉTODO PARA RELACIONES 1:N (GENÉRICO)
	// ========================================
	async inicializarRelaciones1N(modulo, data = null) {
		this.relation1NEditors = {}; // sin esto, las filas de otro módulo se enviarían con este
		const moduloConfig = window.CONFIGURACION_SISTEMA.modulos[modulo];
		if (!moduloConfig || !moduloConfig.columnasFormulario) {
			console.log('ℹ️ No hay configuración de formulario para:', modulo);
			return;
		}
		
		// Buscar campos de tipo relation-1n
		const camposRelacion1N = moduloConfig.columnasFormulario.filter(
			campo => campo.type === 'relation-1n' && !this.debeExcluirCampo(campo.name, modulo, this.currentId)
		);
		
		if (camposRelacion1N.length === 0) {
			console.log('ℹ️ No hay campos relation-1n para:', modulo);
			return;
		}
		
		console.log(`🔗 Inicializando ${camposRelacion1N.length} relaciones 1:N para:`, modulo);
		
		// cfg: LIMPIAR editores anteriores completamente para evitar caché
		if (this.relation1NEditors && Object.keys(this.relation1NEditors).length > 0) {
			console.log('🧹 Limpiando editores 1:N anteriores...');
			this.relation1NEditors = {};
		}
		
		for (const campo of camposRelacion1N) {
			const containerId = `${this.prefijo}relation-1n-${campo.name}`;
			
			// Datos existentes (si estamos editando)
			let itemsExistentes = [];
			
			if (data && this.currentId) {
				console.log('📂 Cargando items existentes para:', campo.name);
				
				try {
					// ⭐ USAR ApiClient PARA INCLUIR AUTENTICACIÓN AUTOMÁTICA
					const params = {
						module: modulo,
						relation_1n: campo.name,
						parent_id: this.currentId
					};
					
					console.log('📞 Llamando a API con params:', params);
					
					const result = await this.api.request(params, 'GET');
					
					if (result.success && result.data) {
						itemsExistentes = result.data;
						console.log(`✅ Items 1:N cargados: ${itemsExistentes.length}`);
					} else {
						throw new Error(result.message);
					}
				} catch (error) {
					// Sin editor el campo no se envía: una lista vacía borraría las filas guardadas
					this.avisarRelacionNoCargada(containerId, campo, error);
					continue;
				}
			}
			
			console.log(`🔗 Creando editor 1:N para: ${campo.name}`, {
				items: itemsExistentes.length,
				opciones: campo.options
			});
			
			// Verificar que el container existe
			const containerElement = document.getElementById(containerId);
			if (!containerElement) {
				console.error(`❌ Container no encontrado: ${containerId}`);
				continue;
			}
			
			// Crear instancia del editor
			try {
				const editor = new RelationOneToMany(containerId, { ...campo.options, guardarJunto: !!this.prefijo, titulo: this.tituloRelacion(modulo, campo) });
				
				// Desde ya, no después: guardar antes de que se dibujen enviaría la lista vacía
				editor.setData(itemsExistentes);
				
				// Guardar referencia
				this.relation1NEditors[campo.name] = editor;
				
				console.log(`✅ Editor 1:N creado para: ${campo.name}`);
			} catch (error) {
				console.error(`❌ Error creando editor 1:N para ${campo.name}:`, error);
			}
		}
	}

    // Generar HTML del formulario
    generarFormulario(camposConfig, datos = null) {
        // Quitar una imagen solo lo entienden los SP genéricos
        const quitable = !!window.CONFIGURACION_SISTEMA?.modulos?.[this.currentModulo]?.generico;
        return window.generadorHTML.generarFormularioHTML(camposConfig.map(c => c.type === 'file' && !c.required ? { ...c, quitable } : c), datos);
    }

    // Generar HTML para cada tipo de campo
    generarCampo(campo, datos) {
        return window.generadorHTML.generarCampoFormularioHTML(campo, datos);
    }

    // Mostrar el modal con el contenido
	mostrarModal(titulo, contenido) {
		console.log('🎯 Mostrando modal:', titulo);
		
		// Actualizar contenido
		document.getElementById('modalGenericoTitle').querySelector('.modal-title-text').textContent = titulo;
		document.getElementById('modalGenericoBody').innerHTML = contenido;
		
		// ⭐ RESTAURAR FOOTER COMPLETO (por si fue modificado en modal detalle)
		const footer = document.querySelector('#modalGenerico .modal-footer');
		footer.innerHTML = `
			<button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">
				<i class="bi bi-x-circle me-1"></i>
				Cancelar
			</button>
			<button type="button" class="btn btn-primary" id="modalGenericoGuardar">
				<i class="bi bi-save me-1"></i>
				<span class="btn-text">${this.currentId ? 'Actualizar' : 'Guardar'}</span>
			</button>
		`;
		
		// Obtener elemento del modal
		const modalElement = document.getElementById('modalGenerico');
		
		// Crear instancia de Bootstrap Modal y guardarla
		this.modalElement = new bootstrap.Modal(modalElement);
		
		// NO refrescar automáticamente al cerrar
		// El refresh se hace solo después de guardar exitosamente
		
		this.modalElement.show();
		
		console.log('✅ Modal mostrado correctamente');
		
		// ⭐ CONECTAR EVENTOS FILE DESPUÉS DE MOSTRAR EL MODAL
		setTimeout(() => {
			this.conectarEventosFile();
		}, 100);
	}

    // Mi Perfil: al cambiar el correo aparece la contraseña actual, que el servidor exige
    pedirClaveConCorreo(actual) {
        const correo = document.querySelector('#modalGenericoBody [name="email"]');
        if (!correo) return;
        const zona = document.createElement('div');
        zona.className = 'mb-3';
        zona.hidden = true;
        zona.innerHTML = `<label class="form-label" for="perfil-clave">Contraseña actual</label>
            <input type="password" class="form-control" id="perfil-clave" maxlength="72" autocomplete="current-password">
            <div class="form-text">Se pide para cambiar el correo.</div>`;
        (correo.closest('.mb-3') || correo).after(zona);
        correo.addEventListener('input', () => { zona.hidden = correo.value.trim() === String(actual ?? '').trim(); });
    }

    // Configurar eventos del botón guardar
    configurarEventosGuardar() {
        $('#modalGenericoGuardar').off('click').on('click', () => {
            this.guardarRegistro();
        });
        
        $('#formModal').off('submit').on('submit', (e) => {
            e.preventDefault();
            this.guardarRegistro();
        });
    }

    // Guardar o actualizar registro
    async guardarRegistro() {
		const formData = this.obtenerDatosFormulario();
		
		// Caso especial para perfil_usuario - asegurar datos correctos
		if (this.currentModulo === 'perfil_usuario') {
			const usuario = auth.obtenerUsuario();
			this.currentId = usuario.id;  // Asegurar ID correcto
			formData.username = usuario.username; // No permitir cambio
			formData.rol = usuario.rol; // No permitir cambio
			formData.activo = true; // Siempre activo
		}
		
		console.log('💾 Operación:', this.currentId ? 'ACTUALIZAR' : 'CREAR');
		console.log('📊 Datos a enviar:', formData);
		console.log('📊 Cantidad de campos:', Object.keys(formData).length);
	   
		
		if (!this.validarFormulario(formData)) {
			return;
		}
		// Después de lo que se anota en la consola
		const clave = this.currentModulo === 'perfil_usuario' && document.getElementById('perfil-clave')?.value;
		if (clave) formData.password_actual = clave;
		
		// cfg: Validar que el botón guardar existe
		const botonGuardar = document.getElementById('modalGenericoGuardar');
		if (!botonGuardar) {
			console.error('❌ Botón guardar no encontrado');
			return;
		}
		
		const textoOriginal = botonGuardar.innerHTML;
		
		try {
			// Mostrar loading
			botonGuardar.innerHTML = `
				<span class="spinner-border spinner-border-sm me-2"></span>
				${this.currentId ? 'Actualizando...' : 'Guardando...'}
			`;
			botonGuardar.disabled = true;
			
			if (this.currentId) {
				if (await this.api.guardar(this.currentModulo, this.currentId, formData, this.estado) === null) return;
				mostrarNotificacion('Registro actualizado correctamente', 'success');
				
				// ⭐ SI ES PERFIL_USUARIO, ACTUALIZAR DATOS EN LOCALSTORAGE
				if (this.currentModulo === 'perfil_usuario') {
					console.log('🔄 Actualizando datos de usuario en localStorage...');
					
					// Obtener usuario actual del localStorage
					const usuarioActual = auth.obtenerUsuario();
					
					if (usuarioActual) {
						// Actualizar solo los campos que se pueden editar
						if (formData.nombre !== undefined) usuarioActual.nombre = formData.nombre;
						if (formData.apellido !== undefined) usuarioActual.apellido = formData.apellido;
						if (formData.email !== undefined) usuarioActual.email = formData.email;
						if (formData.telefono !== undefined) usuarioActual.telefono = formData.telefono;
						
						// Actualizar nombre completo para el header
						if (formData.nombre || formData.apellido) {
							usuarioActual.nombre_completo = `${usuarioActual.nombre || ''} ${usuarioActual.apellido || ''}`.trim();
						}
						
						// En la sesión guardada, que es de donde se lee
						auth.actualizarDatosSesion(usuarioActual);
						
						// Actualizar el header del usuario si existe la función
						if (typeof actualizarHeaderUsuario === 'function') {
							actualizarHeaderUsuario();
						} else {
							// Si no existe la función, actualizar directamente el DOM
							const nombreUsuarioElement = document.querySelector('.nombre-usuario');
							if (nombreUsuarioElement) {
								nombreUsuarioElement.textContent = usuarioActual.nombre_completo || usuarioActual.username;
							}
						}
						
						console.log('✅ Datos de usuario actualizados en localStorage');
					}
				}
			} else {
				if (await this.api.guardar(this.currentModulo, null, formData, this.estado) === null) return;
				mostrarNotificacion('Registro creado correctamente', 'success');
			}
			
			// ✅ CERRAR MODAL CORRECTAMENTE
			if (this.modalElement) {
				this.modalElement.hide();
			}
			
			// ⭐ REFRESCAR LA TABLA DEL MÓDULO ACTUAL
			setTimeout(() => {
				window.ficha?.refrescar();
				if (window.calendario?.refrescar()) return;
				console.log('🔄 Refrescando tabla después de guardar exitosamente...');
				
				if (!this.tableManager) {
					console.error('❌ tableManager no disponible');
					return;
				}
				
				// Generar el tableId basado en el módulo actual
				const tableId = this.tableManager.generarTableId(this.currentModulo);
				console.log(`📋 Refrescando tabla: ${tableId} para módulo: ${this.currentModulo}`);
				
				// Refrescar directamente por tableId
				const $tabla = $(`#${tableId}`);
				if ($tabla.length && $tabla.bootstrapTable) {
					$tabla.bootstrapTable('refresh');
					console.log(`✅ Tabla ${tableId} refrescada correctamente`);
				} else {
					console.error(`❌ Elemento tabla ${tableId} no encontrado o no inicializado`);
				}
			}, 300); // Esperar 300ms a que el modal se cierre
			
		} catch (error) {
			console.error('❌ Error guardando registro:', error);
			mostrarNotificacion('Error al guardar el registro: ' + panelInicio.escapar(error.message), 'error');
			
			// Restaurar botón en caso de error
			botonGuardar.innerHTML = textoOriginal;
			botonGuardar.disabled = false;
		}
	}

    // Obtener datos del formulario
	obtenerDatosFormulario() {
		const formData = {};
		const camposConfig = this.getCamposConfig(this.currentModulo);
		
		console.log('📋 Procesando campos para:', this.currentModulo, this.currentId ? 'ACTUALIZACIÓN' : 'CREACIÓN');
		
		camposConfig.forEach(campo => {
			// NUEVO: Saltar campos de solo lectura
			if (campo.type === 'solo_lectura') {
				console.log(`⏭️ Saltando campo solo-lectura: ${campo.name}`);
				return;
			}
			// Las relaciones se agregan al final, solo si su lista se pudo cargar
			if (campo.type === 'relation-1n' || campo.type === 'relation-mm') {
				return;
			}
			
			// EXCLUIR CAMPOS PROBLEMÁTICOS SEGÚN MÓDULO Y OPERACIÓN
			const excluir = this.debeExcluirCampo(campo.name, this.currentModulo, this.currentId);
			if (excluir) {
				console.log(`🚫 Excluyendo campo: ${campo.name} - ${excluir}`);
				return;
			}
			
			// ⭐ MANEJO ESPECIAL PARA ARCHIVOS
			if (campo.type === 'file') {
				const pathField = document.getElementById(`${this.prefijo}${campo.name}_path`);
				
				if (pathField && pathField.value && pathField.value.trim() !== '') {
					// Hay un archivo nuevo subido
					formData[campo.name] = pathField.value;
					console.log(`✅ Archivo nuevo agregado: ${campo.name} = ${pathField.value}`);
				} else if (document.getElementById(`${this.prefijo}${campo.name}_quitar`)?.checked) {
					formData[campo.name] = '';
				} else {
					// No hay archivo nuevo - SIEMPRE enviar null
					// El backend usa COALESCE para mantener el valor anterior en updates
					formData[campo.name] = null;
					console.log(`📎 No hay archivo, enviando NULL: ${campo.name}`);
				}
				return; // No procesar el input file directamente
			} else if (campo.type === 'select-multiple') {
				// ⭐ Para select-multiple, convertir array a string separado por comas
				const valores = element.val(); // jQuery devuelve array
				formData[campo.name] = valores ? valores.join(',') : '';
				console.log(`✅ Select-multiple: ${campo.name} = [${formData[campo.name]}]`);
			}
			
			// Solo dentro del modal: el formulario de ingreso también tiene #username y #password
			const element = this.campoFormulario(campo.name);
			
			if (element.length === 0) {
				console.warn('⚠️ Elemento no encontrado:', campo.name);
				return;
			}
			
			if (campo.type === 'checkbox') {
				formData[campo.name] = element.is(':checked');
			} else if (campo.type === 'select-multiple') {
				formData[campo.name] = element.val() ? element.val().join(',') : '';
			} else {
				formData[campo.name] = element.val();
			}
		});
		
		// ⭐ AGREGAR DATOS DE RELACIONES M:M
		if (this.relationSelectors && Object.keys(this.relationSelectors).length > 0) {
			console.log('🔗 Procesando relaciones M:M...');
			Object.keys(this.relationSelectors).forEach(fieldName => {
				const selector = this.relationSelectors[fieldName];
				const selectedIds = selector.getSelectedIds();
				formData[fieldName] = selectedIds;
				console.log(`✅ Relación M:M: ${fieldName} = [${selectedIds.join(', ')}]`);
			});
		}
		
		// ⭐ AGREGAR DATOS DE RELACIONES 1:N
		if (this.relation1NEditors && Object.keys(this.relation1NEditors).length > 0) {
			console.log('🔗 Procesando relaciones 1:N...');
			Object.keys(this.relation1NEditors).forEach(fieldName => {
				const editor = this.relation1NEditors[fieldName];
				const data = editor.getData();
				formData[fieldName] = data;
				console.log(`✅ Relación 1:N: ${fieldName} = ${data.length} items`);
			});
		}
		console.log('📤 FormData final:', formData);
		console.log('📊 Cantidad de campos:', Object.keys(formData).length);
		return formData;
	}
    // Nuevo método para determinar qué campos excluir
    debeExcluirCampo(nombreCampo, modulo, esEdicion) {
        const definido = window.CONFIGURACION_SISTEMA.modulos[modulo]?.columnasFormulario?.find(c => c.name === nombreCampo);
        if (definido?.oculto || (definido && this.bloqueado(definido, esEdicion))) return 'No está en el diseño para esta persona';
        const exclusiones = {
            // Para todos los módulos en actualización
            '*': {
                actualizacion: ['created_at', 'updated_at', 'password']
            },
            // Exclusiones específicas por módulo
            'productos': {
                creacion: [],
                actualizacion: ['stock_actual', 'stock_minimo']
            },
            'usuarios': {
                creacion: [],
                actualizacion: ['password']
            },
            'tipos_documento': {
                creacion: [],
                actualizacion: ['correlativo_actual']
            },
            'tipos_promocion': {
                creacion: [],
                actualizacion: []
            },
            'metodos_pago': {
                creacion: [],
                actualizacion: []
            }
        };
        
        // Verificar exclusiones globales
        if (esEdicion && exclusiones['*'].actualizacion.includes(nombreCampo)) {
            return 'Exclusión global para actualización';
        }
        
        // Verificar exclusiones específicas del módulo
        if (exclusiones[modulo]) {
            if (esEdicion && exclusiones[modulo].actualizacion.includes(nombreCampo)) {
                return `Exclusión específica para actualización en ${modulo}`;
            }
            if (!esEdicion && exclusiones[modulo].creacion.includes(nombreCampo)) {
                return `Exclusión específica para creación en ${modulo}`;
            }
        }
        
        return false;
    }

    campoFormulario(nombre) {
        return $(`${this.cuerpo} #${this.prefijo}${nombre}`);
    }

    enfocarCampo(nombre) {
        this.campoFormulario(nombre).focus();
    }

    // Validar formulario
    validarFormulario(formData) {
        const camposConfig = this.getCamposConfig(this.currentModulo);
        
        for (let campo of camposConfig) {
            // Los campos que no se envían (ej. la contraseña al editar) no se exigen
            if (campo.type === 'solo_lectura' || this.debeExcluirCampo(campo.name, this.currentModulo, this.currentId)) {
                continue;
            }
            // cfg: Validar campos requeridos - permitir 0 como valor válido
            if (campo.required) {
                const valor = formData[campo.name];
                // El valor es inválido si es: undefined, null, o string vacío
                // PERO 0, false, y otros valores "falsy" son válidos
                const esVacio = valor === undefined || valor === null || valor === '' || (Array.isArray(valor) && valor.length === 0);
                
                if (esVacio) {
                    mostrarNotificacion(`El campo "${campo.label}" es requerido`, 'warning');
                    this.enfocarCampo(campo.name);
                    return false;
                }
            }
            // Un correo mal escrito, un número fuera de su límite o a medio escribir. Lo que ya estaba guardado así no se reclama
            const control = this.campoFormulario(campo.name)[0], v = control?.validity;
            if (v && !v.valid && !v.valueMissing && (v.badInput || control.value !== control.defaultValue)) {
                mostrarNotificacion(`${campo.label}: ${control.validationMessage}`, 'warning');
                this.enfocarCampo(campo.name);
                return false;
            }
        }
        
        return true;
    }
}

// Instancia global del modal manager
let modalManager;

// FUNCIONES GLOBALES
function abrirModal(modulo) {
    if (window.ficha?.definicion(modulo)) return window.ficha.crear(modulo);
    console.log('🆕 abrirModal global llamado con:', modulo);
    if (modalManager) {
        console.log('✅ ModalManager disponible');
        modalManager.abrirModalCrear(modulo);
    } else {
        console.error('❌ ModalManager NO está definido');
        mostrarNotificacion('Error: Sistema de modales no disponible', 'error');
    }
}

function editar(modulo, id) {
    if (window.ficha?.definicion(modulo)) return window.ficha.abrir(modulo, id, 'editar');
    console.log('✏️ editar global llamado con:', modulo, id);
    if (modalManager) {
        modalManager.abrirModalEditar(modulo, id);
    } else {
        console.error('❌ ModalManager no disponible para editar');
        mostrarNotificacion('Error: Sistema de modales no disponible', 'error');
    }
}

async function eliminar(modulo, id) {
    const nombreModulo = modalManager ? modalManager.getNombreModulo(modulo) : modulo;
    
    // cfg: La confirmación ya se hace en ejecutarAccion, no duplicar
    try {
        await window.api.eliminar(modulo, id);
        mostrarNotificacion(`${nombreModulo} eliminado correctamente`, 'success');
        window.ficha?.alEliminar(modulo, id);
        window.tableManager.refrescarTablaActual();
    } catch (error) {
        console.error('❌ Error eliminando registro:', error);
        mostrarNotificacion('Error al eliminar el registro: ' + panelInicio.escapar(error.message), 'error');
    }
}

function verDetalle(modulo, id) {
    if (window.ficha?.definicion(modulo)) return window.ficha.abrir(modulo, id);
    console.log('👁️ verDetalle global llamado con:', modulo, id);
    if (modalManager) {
        modalManager.abrirModalVerDetalle(modulo, id);
    } else {
        console.error('❌ ModalManager no disponible para ver detalle');
        mostrarNotificacion('Error: Sistema de modales no disponible', 'error');
    }
}

// Función para actualizar el header del usuario
function actualizarHeaderUsuario() {
    const usuario = auth.obtenerUsuario();
    if (!usuario) return;
    
    // Buscar todos los elementos que muestren el nombre del usuario
    const elementosNombre = document.querySelectorAll('.nombre-usuario, #nombreUsuario, .user-name');
    elementosNombre.forEach(elemento => {
        if (elemento) {
            elemento.textContent = usuario.nombre_completo || `${usuario.nombre || ''} ${usuario.apellido || ''}`.trim() || usuario.username;
        }
    });
    
    // Actualizar el dropdown del usuario si existe
    const dropdownUsuario = document.querySelector('[data-bs-toggle="dropdown"] .nombre-usuario');
    if (dropdownUsuario) {
        dropdownUsuario.textContent = usuario.nombre_completo || usuario.username;
    }
    
    console.log('✅ Header de usuario actualizado');
}

// Hacer la función disponible globalmente
window.actualizarHeaderUsuario = actualizarHeaderUsuario;

// Inicialización
$(document).ready(() => {
    console.log('🔄 Inicializando ModalManager con nueva estructura...');
    
    // Esperar a que ConfigManager esté disponible
    const inicializarModal = () => {
        if (window.api && window.tableManager) {
            modalManager = new ModalManager(window.api, window.tableManager);
            window.modalManager = modalManager;
            
            // Hacer funciones globales
            window.abrirModal = abrirModal;
            window.editar = editar;
            window.eliminar = eliminar;
            window.verDetalle = verDetalle;
            
            console.log('✅ ModalManager inicializado con nueva estructura');
            return true;
        } else {
            console.log('⏳ Esperando API y TableManager...');
            return false;
        }
    };

    // Intentar inicializar, si falla, reintentar
    if (!inicializarModal()) {
        setTimeout(() => {
            if (!inicializarModal()) {
                console.error('❌ No se pudo inicializar ModalManager después de reintentos');
            }
        }, 1000);
    }
});