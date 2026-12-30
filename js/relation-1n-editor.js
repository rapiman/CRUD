// relation-1n-editor.js - Editor para relaciones 1:N (uno a muchos)

class RelationOneToMany {
    constructor(containerId, config) {
        this.containerId = containerId;
        this.config = config;
        this.childFormConfig = null;
        this.items = [];
        this.editingIndex = null;
        
        console.log('🔗 Inicializando RelationOneToMany:', config);
        
        // Cargar configuración del módulo hijo
        this.loadChildFormConfig().then(() => {
            // cfg: Cargar opciones dinámicas después de cargar config
            return this.loadDynamicOptions();
        }).then(() => {
            this.render();
            this.attachEvents();
        }).catch(error => {
            console.error('❌ Error inicializando RelationOneToMany:', error);
        });
    }
    
    async loadChildFormConfig() {
        const moduloHijo = this.config.moduloHijo;
        console.log(`📋 Cargando configuración de módulo hijo: ${moduloHijo}`);
        
        if (!window.configManager) {
            throw new Error('ConfigManager no disponible');
        }
        
        const configOriginal = window.configManager.getCamposConfig(moduloHijo);
        
        if (!configOriginal || configOriginal.length === 0) {
            throw new Error(`No se encontró configuración para módulo: ${moduloHijo}`);
        }
        
        // cfg: Hacer COPIA PROFUNDA para evitar modificar la configuración original
        // Esto asegura que cada editor tenga su propia instancia de opciones
        this.childFormConfig = JSON.parse(JSON.stringify(configOriginal));
        
        console.log(`✅ Configuración cargada (copia fresca): ${this.childFormConfig.length} campos`);
    }
    
    // cfg: Cargar opciones dinámicas para campos select
    // SIEMPRE recarga desde el servidor para tener datos frescos
    async loadDynamicOptions() {
        console.log('🔄 [1:N] Iniciando carga de opciones dinámicas (forzando refresh)...');
        
        for (let campo of this.childFormConfig) {
            try {
                // cfg: El SP retorna 'options', no 'opciones'
                const opcionesConfig = campo.options || campo.opciones;
                
                // Solo procesar campos select con opciones configuradas
                if (campo.type === 'select' && opcionesConfig) {
                    console.log(`🔍 [1:N] Campo ${campo.name}: tiene opciones`, opcionesConfig);
                    
                    const config = typeof opcionesConfig === 'string' 
                        ? JSON.parse(opcionesConfig) 
                        : opcionesConfig;
                    
                    console.log(`🔍 [1:N] Config parseada para ${campo.name}:`, config);
                    
                    // Si tiene configuración de módulo, cargar dinámicamente
                    if (config.modulo) {
                        console.log(`🔄 [1:N] Cargando opciones para ${campo.name} desde módulo: ${config.modulo}`);
                        
                        if (!window.api) {
                            console.error('❌ [1:N] window.api no disponible');
                            campo.options = [];
                            continue;
                        }
                        
                        // cfg: Usar timestamp para evitar caché del navegador
                        const respuesta = await window.api.listar(config.modulo, 1, 10000);
                        
                        console.log(`📦 [1:N] Respuesta de ${config.modulo}:`, respuesta);
                        
                        if (!respuesta || !respuesta.data) {
                            console.error(`❌ [1:N] Respuesta inválida para ${campo.name}:`, respuesta);
                            campo.options = [];
                            continue;
                        }
                        
                        const campoId = config.campoId || 'id';
                        const campoNombre = config.mostrar || config.campoNombre || 'nombre';
                        
                        // cfg: SIEMPRE crear nuevo array de opciones (no reusar)
                        campo.options = respuesta.data.map(item => ({
                            value: item[campoId],
                            text: item[campoNombre]
                        }));
                        
                        console.log(`✅ [1:N] ${campo.options.length} opciones cargadas para ${campo.name}:`, campo.options);
                    }
                    // Si tiene opciones estáticas (array de {value, text})
                    else if (Array.isArray(config)) {
                        campo.options = config;
                        console.log(`✅ [1:N] ${config.length} opciones estáticas para ${campo.name}`);
                    }
                    else {
                        // Si config no tiene modulo ni es array, dejar como array vacío
                        console.warn(`⚠️ [1:N] Config de ${campo.name} no tiene módulo ni es array, dejando vacío`);
                        campo.options = [];
                    }
                } else if (campo.type === 'select' && !opcionesConfig) {
                    console.warn(`⚠️ [1:N] Campo select ${campo.name} sin configuración de opciones`);
                    campo.options = [];
                }
            } catch (error) {
                console.error(`❌ [1:N] Error cargando opciones para ${campo.name}:`, error);
                campo.options = [];
            }
        }
        
        console.log('✅ [1:N] Carga de opciones dinámicas completada');
    }
    
    // cfg: Método público para refrescar opciones dinámicas
    async refreshDynamicOptions() {
        console.log('🔄 [1:N] Refrescando opciones dinámicas...');
        await this.loadDynamicOptions();
        // Re-renderizar el formulario si está visible
        const formCard = document.getElementById(`${this.containerId}-form-card`);
        if (formCard && !formCard.classList.contains('d-none')) {
            this.renderForm();
        }
    }
    
    // cfg: Verificar si un campo debe mostrarse en el formulario
    // No mostrar: campos hidden, campo FK (se asigna automáticamente)
    esCampoVisible(campo) {
        // No mostrar campos de tipo hidden
        if (campo.type === 'hidden') {
            console.log(`🚫 [1:N] Campo ${campo.name} oculto (tipo=hidden)`);
            return false;
        }
        
        // No mostrar el campo FK (se obtiene de config.campoFK)
        if (this.config.campoFK && campo.name === this.config.campoFK) {
            console.log(`🚫 [1:N] Campo ${campo.name} oculto (es FK: ${this.config.campoFK})`);
            return false;
        }
        
        return true;
    }
    
    // cfg: Obtener solo los campos visibles para el formulario
    getCamposVisibles() {
        return this.childFormConfig.filter(campo => this.esCampoVisible(campo));
    }
    
    render() {
        const container = document.getElementById(this.containerId);
        if (!container) {
            console.error(`❌ Container no encontrado: ${this.containerId}`);
            return;
        }
        
        // ⭐ USAR getModuloConfig que sí existe
        const moduloConfig = window.configManager.getModuloConfig(this.config.moduloHijo);
        const nombrePlural = moduloConfig ? moduloConfig.plural : 'Items';
        const nombreSingular = moduloConfig ? moduloConfig.singular : 'Item';
        
        container.innerHTML = `
            <div class="relation-1n-container">
                <!-- Lista de items -->
                <div class="mb-3">
                    <div class="d-flex justify-content-between align-items-center mb-2">
                        <h6 class="mb-0">
                            ${this.config.titulo || nombrePlural}
                        </h6>
                        <span class="badge bg-secondary" id="${this.containerId}-count">0</span>
                    </div>
                    <div id="${this.containerId}-list" class="relation-1n-list">
                        <!-- La lista se genera dinámicamente -->
                    </div>
                </div>
                
                <!-- SEGUNDO: Botón para mostrar formulario -->
                <div class="text-center mb-3" id="${this.containerId}-add-button-container">
                    <button type="button" class="btn btn-primary btn-sm" id="${this.containerId}-show-form">
                        <i class="bi bi-plus-circle me-1"></i>
                        Agregar ${nombreSingular}
                    </button>
                </div>
                
                <!-- TERCERO: Formulario (oculto por defecto) -->
                <div class="card d-none" id="${this.containerId}-form-card">
                    <div class="card-header bg-light">
                        <div class="d-flex justify-content-between align-items-center">
                            <h6 class="mb-0">
                                <i class="bi bi-plus-circle me-2"></i>
                                <span id="${this.containerId}-form-title">${this.editingIndex !== null ? 'Editar' : 'Agregar'} ${nombreSingular}</span>
                            </h6>
                            <button type="button" class="btn-close" id="${this.containerId}-hide-form" title="Cerrar"></button>
                        </div>
                    </div>
                    <div class="card-body">
                        <div id="${this.containerId}-form">
                            <div class="row g-3" id="${this.containerId}-form-fields">
                                <!-- Los campos se generan dinámicamente -->
                            </div>
                            <div class="mt-3 text-end">
                                <button type="button" class="btn btn-sm btn-secondary" id="${this.containerId}-cancel">
                                    <i class="bi bi-x-circle me-1"></i>
                                    Cancelar
                                </button>
                                <button type="button" class="btn btn-sm btn-primary" id="${this.containerId}-add-btn">
                                    <i class="bi bi-${this.editingIndex !== null ? 'save' : 'plus-circle'} me-1"></i>
                                    ${this.editingIndex !== null ? 'Actualizar' : 'Agregar'}
                                </button>
                            </div>
                        </div>
                    </div>
                </div>
                
                <!-- Campo oculto con los datos -->
                <input type="hidden" id="${this.containerId}-data" name="${this.containerId}" value="[]">
            </div>
        `;
        
        this.renderForm();
        this.renderList();
    }
    
    renderForm(data = null) {
        const formFields = document.getElementById(`${this.containerId}-form-fields`);
        if (!formFields) return;
        
        formFields.innerHTML = '';
        
        // cfg: Solo renderizar campos visibles (excluir hidden y FK)
        const camposVisibles = this.getCamposVisibles();
        
        camposVisibles.forEach(campo => {
            const valor = data ? data[campo.name] ?? '' : (campo.default ?? '');
            const campoHTML = this.generateFieldHTML(campo, valor);
            
            // ⭐ NUEVO: Usar colSize del campo o determinar automáticamente
            let colSize;
            
            if (campo.colSize) {
                // Si el campo tiene colSize definido, usarlo
                colSize = campo.colSize;
            } else if (campo.type === 'textarea') {
                // Textareas ocupan todo el ancho por defecto
                colSize = 'col-12';
            } else {
                // Demás campos usan 2 columnas por defecto
                colSize = 'col-md-6';
            }
            
            const wrapper = document.createElement('div');
            wrapper.className = colSize;
            wrapper.innerHTML = campoHTML;
            formFields.appendChild(wrapper);
        });
    }
    
    // ⭐ NUEVO: Método para limpiar formulario sin re-renderizar
    limpiarFormulario() {
        // cfg: Solo limpiar campos visibles
        this.getCamposVisibles().forEach(campo => {
            const input = document.querySelector(`#${this.containerId}-form [name="${campo.name}"]`);
            if (input) {
                if (campo.type === 'checkbox') {
                    input.checked = ['true', '1', true].includes(campo.default);
                } else {
                    input.value = campo.default ?? '';
                }
            }
        });
        recalcular(document.getElementById(`${this.containerId}-form-fields`));
    }
    
    // ⭐ NUEVO: Método para actualizar solo el header del formulario
    renderFormHeader() {
        const moduloConfig = window.configManager.getModuloConfig(this.config.moduloHijo);
        const nombreSingular = moduloConfig ? moduloConfig.singular : 'Item';
        
        const header = document.querySelector(`#${this.containerId} .card-header h6`);
        if (header) {
            header.innerHTML = `
                <i class="bi bi-plus-circle me-2"></i>
                ${this.editingIndex !== null ? 'Editar' : 'Agregar'} ${nombreSingular}
            `;
        }
        
        // Actualizar botones
        const btnContainer = document.querySelector(`#${this.containerId}-form .mt-3`);
        if (btnContainer) {
            btnContainer.innerHTML = `
                ${this.editingIndex !== null ? `
                    <button type="button" class="btn btn-sm btn-secondary" id="${this.containerId}-cancel">
                        <i class="bi bi-x-circle me-1"></i>
                        Cancelar
                    </button>
                ` : ''}
                <button type="button" class="btn btn-sm btn-primary" id="${this.containerId}-add-btn">
                    <i class="bi bi-${this.editingIndex !== null ? 'save' : 'plus-circle'} me-1"></i>
                    ${this.editingIndex !== null ? 'Actualizar' : 'Agregar'}
                </button>
            `;
            
            // Re-conectar eventos de los nuevos botones
            this.attachEvents();
        }
    }
    
    generateFieldHTML(campo, valor = '') {
        const required = campo.required ? 'required' : '';
        const esc = v => window.generadorHTML.escaparHTML(v ?? '');
        const placeholder = esc(campo.placeholder);
        const reglas = campo.validations || {}, largo = reglas.maxLength ? `maxlength="${esc(reglas.maxLength)}"` : '';
        
        // cfg: Si es select y options no es array, convertirlo
        if (campo.type === 'select' && campo.options && !Array.isArray(campo.options)) {
            console.warn(`⚠️ [1:N] Campo ${campo.name} tiene options que no es array, limpiando...`, campo.options);
            campo.options = [];
        }
        
        let html = `
            <label class="form-label">${esc(campo.label)}${campo.required ? ' <span class="text-danger">*</span>' : ''}</label>
        `;
        
        switch(campo.type) {
            case 'solo_lectura':
                if (campo.options?.formula) html += window.generadorHTML.celdaCalculada(campo, null);
                break;
                
            case 'text':
            case 'email':
            case 'tel':
                html += `<input type="${campo.type}" class="form-control form-control-sm" 
                         name="${campo.name}" value="${esc(valor)}" ${largo}
                         placeholder="${placeholder}" ${required}>`;
                break;
                
            case 'number':
                const min = campo.validations?.min ?? campo.min ?? '';
                const max = campo.validations?.max ?? campo.max ?? '';
                html += `<input type="number" class="form-control form-control-sm" 
                         name="${campo.name}" value="${esc(valor)}" step="${campo.validations?.step ?? 'any'}"
                         placeholder="${placeholder}" ${required}
                         ${min !== '' ? `min="${min}"` : ''} ${max !== '' ? `max="${max}"` : ''}>`;
                break;
                
            case 'date':
            case 'time':
                html += `<input type="${campo.type}" class="form-control form-control-sm" 
                         name="${campo.name}" value="${esc(valor)}" ${required}>`;
                break;
                
            case 'textarea':
                html += `<textarea class="form-control form-control-sm" 
                         name="${campo.name}" rows="2" 
                         placeholder="${placeholder}" ${largo} ${required}>${esc(valor)}</textarea>`;
                break;
                
            case 'select':
                html += `<select class="form-select form-select-sm" name="${campo.name}" ${required}>
                    <option value="">Seleccione...</option>`;
                
                // cfg: Proteger contra opciones que no son array
                if (campo.options && Array.isArray(campo.options)) {
                    campo.options.forEach(opt => {
                        const selected = valor == opt.value ? 'selected' : '';
                        if (opt.inactiva && !selected) return;
                        html += `<option value="${esc(opt.value)}" ${selected}>${esc(opt.text)}</option>`;
                    });
                } else if (campo.options) {
                    console.warn(`⚠️ Campo ${campo.name} tiene options pero no es array:`, campo.options);
                }
                // Como en el formulario: lo que ya tiene la fila se conserva aunque no venga en la lista
                if (this.editingIndex !== null && (valor ?? '') !== '' && Array.isArray(campo.options) && !campo.options.some(opt => valor == opt.value)) html += `<option value="${esc(valor)}" selected>${esc(valor)}</option>`;
                html += `</select>`;
                break;
                
            case 'checkbox':
                const checked = valor === true || valor === 'true' || valor === '1' ? 'checked' : '';
                html += `
                    <div class="form-check">
                        <input type="checkbox" class="form-check-input" 
                               name="${campo.name}" value="1" ${checked}>
                        <label class="form-check-label">${esc(campo.label)}</label>
                    </div>
                `;
                break;
                
            // cfg: Campos hidden no deberían llegar aquí, pero por si acaso
            case 'hidden':
                html = `<input type="hidden" name="${campo.name}" value="${esc(valor)}">`;
                break;
        }
        
        return html;
    }
    
    renderList() {
        const list = document.getElementById(`${this.containerId}-list`);
        const count = document.getElementById(`${this.containerId}-count`);
        
        if (!list) return;
        
        count.textContent = this.items.length;
        
        if (this.items.length === 0) {
            list.innerHTML = `
                <div class="alert alert-info mb-0">
                    <i class="bi bi-info-circle me-2"></i>
                    No hay registros agregados aún
                </div>
            `;
            return;
        }
        
        list.innerHTML = '';
        
        this.items.forEach((item, index) => {
            const card = document.createElement('div');
            card.className = 'card mb-2';
            card.innerHTML = `
                <div class="card-body p-2">
                    <div class="d-flex justify-content-between align-items-start">
                        <div class="flex-grow-1">
                            ${this.renderItemDetails(item)}
                        </div>
                        <div class="btn-group btn-group-sm">
                            <button type="button" class="btn btn-outline-primary btn-sm" 
                                    data-action="edit" data-index="${index}"
                                    title="Editar">
                                <i class="bi bi-pencil"></i>
                            </button>
                            <button type="button" class="btn btn-outline-danger btn-sm" 
                                    data-action="delete" data-index="${index}"
                                    title="Eliminar">
                                <i class="bi bi-trash"></i>
                            </button>
                        </div>
                    </div>
                </div>
            `;
            list.appendChild(card);
        });
        
        // Actualizar campo hidden
        document.getElementById(`${this.containerId}-data`).value = JSON.stringify(this.items);
    }
    
    renderItemDetails(item) {
        let html = '<div class="small">';
        
        // cfg: Solo mostrar campos visibles en la lista
        const camposVisibles = this.getCamposVisibles();
        
        camposVisibles.forEach((campo, index) => {
            // El calculado se ve antes de guardar; lo que queda es lo que calcula la base
            let valor = campo.options?.formula ? calcularFormula(campo.options.formula, n => item[n]) : item[campo.name];
            valor = formatoNumero(campo, valor) ?? valor ?? '';
            
            // Formatear según tipo
            if (campo.type === 'select' && campo.options && Array.isArray(campo.options)) {
                const opcion = campo.options.find(o => o.value == valor);
                valor = opcion ? opcion.text : valor;
                valor = window.generadorHTML.escaparHTML(valor);
            } else if (campo.type === 'checkbox') {
                valor = valor ? '<i class="bi bi-check-circle text-success"></i>' : '<i class="bi bi-x-circle text-muted"></i>';
            } else {
                valor = window.generadorHTML.escaparHTML(campo.type === 'date' ? window.tableManager?.fechaCampoFormatter(valor) ?? valor : valor);
            }
            
            if (index === 0) {
                html += `<strong>${valor}</strong><br>`;
            } else {
                html += `<span class="text-muted">${window.generadorHTML.escaparHTML(campo.label)}:</span> ${valor}`;
                if (index < camposVisibles.length - 1) html += ' | ';
            }
        });
        
        html += '</div>';
        return html;
    }
    
    attachEvents() {
        // ⭐ Botón para MOSTRAR el formulario
        const showFormBtn = document.getElementById(`${this.containerId}-show-form`);
        if (showFormBtn) {
            showFormBtn.addEventListener('click', () => {
                this.mostrarFormulario();
            });
        }
        
        // ⭐ Botón X para OCULTAR el formulario
        const hideFormBtn = document.getElementById(`${this.containerId}-hide-form`);
        if (hideFormBtn) {
            hideFormBtn.addEventListener('click', () => {
                this.ocultarFormulario();
            });
        }
        
        // ⭐ Botón GUARDAR/AGREGAR
        const addBtn = document.getElementById(`${this.containerId}-add-btn`);
        if (addBtn) {
            addBtn.addEventListener('click', (e) => {
                e.preventDefault();
                e.stopPropagation();
                this.saveItem();
            });
        }
        
        // ⭐ Botón CANCELAR
        const cancelBtn = document.getElementById(`${this.containerId}-cancel`);
        if (cancelBtn) {
            cancelBtn.addEventListener('click', () => {
                this.cancelEdit();
            });
        }
        
        // ⭐ Eventos de la LISTA (editar/eliminar)
        const list = document.getElementById(`${this.containerId}-list`);
        if (list) {
            list.addEventListener('click', (e) => {
                const btn = e.target.closest('button[data-action]');
                if (!btn) return;
                
                const action = btn.dataset.action;
                const index = parseInt(btn.dataset.index);
                
                if (action === 'edit') {
                    this.editItem(index);
                } else if (action === 'delete') {
                    this.deleteItem(index);
                }
            });
        }
    }
    
    // ⭐ NUEVO: Mostrar formulario
    mostrarFormulario() {
        const formCard = document.getElementById(`${this.containerId}-form-card`);
        const addButtonContainer = document.getElementById(`${this.containerId}-add-button-container`);
        
        if (formCard) {
            formCard.classList.remove('d-none');
            
            // Scroll suave al formulario
            setTimeout(() => {
                formCard.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
            }, 100);
        }
        
        // Ocultar botón "Agregar"
        if (addButtonContainer) {
            addButtonContainer.classList.add('d-none');
        }
    }
    
    // ⭐ NUEVO: Ocultar formulario
    ocultarFormulario() {
        const formCard = document.getElementById(`${this.containerId}-form-card`);
        const addButtonContainer = document.getElementById(`${this.containerId}-add-button-container`);
        
        if (formCard) {
            formCard.classList.add('d-none');
        }
        
        // Mostrar botón "Agregar"
        if (addButtonContainer) {
            addButtonContainer.classList.remove('d-none');
        }
        
        // Limpiar formulario
        this.limpiarFormulario();
        this.editingIndex = null;
        this.actualizarTituloFormulario();
    }
    
    // ⭐ NUEVO: Actualizar título del formulario
    actualizarTituloFormulario() {
        const moduloConfig = window.configManager.getModuloConfig(this.config.moduloHijo);
        const nombreSingular = moduloConfig ? moduloConfig.singular : 'Item';
        
        const titulo = document.getElementById(`${this.containerId}-form-title`);
        if (titulo) {
            titulo.innerHTML = `${this.editingIndex !== null ? 'Editar' : 'Agregar'} ${nombreSingular}`;
        }
        
        // Actualizar texto del botón
        const btnAgregar = document.getElementById(`${this.containerId}-add-btn`);
        if (btnAgregar) {
            btnAgregar.innerHTML = `
                <i class="bi bi-${this.editingIndex !== null ? 'save' : 'plus-circle'} me-1"></i>
                ${this.editingIndex !== null ? 'Actualizar' : 'Agregar'}
            `;
        }
    }

    async saveItem() {
        // ⭐ CAMBIO: Capturar valores directamente sin FormData
        const item = {};
        const moduloHijo = this.config.moduloHijo;
        
        // cfg: Solo capturar campos visibles
        this.getCamposVisibles().forEach(campo => {
            if (campo.type === 'solo_lectura') return;
            const input = document.querySelector(`#${this.containerId}-form [name="${campo.name}"]`);
            
            if (!input) {
                console.warn(`⚠️ Input no encontrado: ${campo.name}`);
                return;
            }
            
            if (campo.type === 'checkbox') {
                item[campo.name] = input.checked;
            } else if (campo.type === 'select') {
                item[campo.name] = input.value || '';
            } else if (campo.type === 'number') {
                item[campo.name] = input.value ? parseFloat(input.value) : '';
            } else {
                item[campo.name] = input.value || '';
            }
        });
        
        // cfg: Asegurar que 'activo' siempre se envíe (campo estándar para soft delete)
        if (item.activo === undefined) {
            item.activo = true;
        }
        
        // Validar
        if (!this.validateItem(item)) {
            return;
        }
        
        // cfg: Si estamos editando un item existente (tiene ID), actualizar en BD
        if (this.editingIndex !== null) {
            const itemExistente = this.items[this.editingIndex];
            
            // Sin permiso propio sobre las filas, el cambio se guarda junto con el formulario
            if (itemExistente.id && !this.config.guardarJunto && auth.tienePermiso(moduloHijo, 'editar')) {
                console.log(`📝 [1:N] Actualizando ${moduloHijo} ID: ${itemExistente.id}`);
                console.log(`📝 [1:N] Item existente:`, itemExistente);
                
                try {
                    // Incluir el ID en los datos a enviar
                    item.id = itemExistente.id;
                    
                    // cfg: Incluir el campo FK del item existente (requerido por el SP)
                    const campoFK = this.config.campoFK;
                    console.log(`🔗 [1:N] Campo FK configurado: ${campoFK}`);
                    
                    // Buscar el FK en el item existente o en el formulario padre
                    let valorFK = itemExistente[campoFK];
                    
                    // Si no está en el item, buscarlo en el modal principal (currentId)
                    if (!valorFK && window.modalManager && window.modalManager.currentId) {
                        valorFK = window.modalManager.currentId;
                        console.log(`🔗 [1:N] FK obtenido del modal padre: ${valorFK}`);
                    }
                    
                    if (campoFK && valorFK) {
                        item[campoFK] = valorFK;
                        console.log(`🔗 [1:N] Incluyendo FK: ${campoFK} = ${valorFK}`);
                    } else {
                        console.warn(`⚠️ [1:N] No se pudo obtener FK. campoFK=${campoFK}, valor=${valorFK}`);
                    }
                    
                    console.log(`📤 [1:N] Datos a enviar:`, item);
                    
                    const resultado = await window.api.actualizar(moduloHijo, itemExistente.id, item);
                    
                    if (resultado && resultado.success) {
                        console.log(`✅ [1:N] Registro actualizado en BD`);
                        // Mantener el ID y FK en el item local
                        item.id = itemExistente.id;
                        if (campoFK && valorFK) {
                            item[campoFK] = valorFK;
                        }
                        this.items[this.editingIndex] = item;
                        mostrarNotificacion('Registro actualizado', 'success');
                    } else {
                        console.error(`❌ [1:N] Error al actualizar:`, resultado);
                        mostrarNotificacion(panelInicio.escapar(resultado?.message) || 'Error al actualizar registro', 'error');
                        return;
                    }
                } catch (error) {
                    console.error(`❌ [1:N] Error al actualizar:`, error);
                    mostrarNotificacion('Error al actualizar registro: ' + panelInicio.escapar(error.message), 'error');
                    return;
                }
            } else {
                // Se actualiza solo en la lista y se guarda con el registro principal
                if (itemExistente.id) item.id = itemExistente.id;
                this.items[this.editingIndex] = item;
                this.avisarEnLista('Registro actualizado');
            }
            
            this.editingIndex = null;
        } else {
            // cfg: Agregar nuevo - NO guardar en BD aún, se guarda cuando se guarda el padre
            // PERO si el padre ya existe (estamos editando), guardar directamente
            const parentIdField = this.config.campoFK;
            const parentIdInput = document.querySelector(`input[name="id"]`) || 
                                  document.querySelector(`#formEditar input[name="id"]`);
            const parentId = parentIdInput ? parentIdInput.value : null;
            
            if (parentId && !this.config.guardarJunto && auth.tienePermiso(moduloHijo, 'crear')) {
                // El padre existe, guardar directamente en BD
                console.log(`➕ [1:N] Creando ${moduloHijo} para padre ID: ${parentId}`);
                
                try {
                    // Agregar el FK del padre
                    item[parentIdField] = parentId;
                    
                    const resultado = await window.api.crear(moduloHijo, item);
                    
                    if (resultado && (resultado.success || resultado.id)) {
                        console.log(`✅ [1:N] Registro creado en BD con ID: ${resultado.id}`);
                        item.id = resultado.id;
                        this.items.push(item);
                        mostrarNotificacion('Registro agregado', 'success');
                    } else {
                        console.error(`❌ [1:N] Error al crear:`, resultado);
                        mostrarNotificacion(panelInicio.escapar(resultado?.message) || 'Error al crear registro', 'error');
                        return;
                    }
                } catch (error) {
                    console.error(`❌ [1:N] Error al crear:`, error);
                    mostrarNotificacion('Error al crear registro: ' + panelInicio.escapar(error.message), 'error');
                    return;
                }
            } else {
                // El padre aún no existe, solo agregar al array local
                this.items.push(item);
                this.avisarEnLista('Registro agregado');
            }
        }
        
        // ⭐ Ocultar formulario y limpiar
        this.ocultarFormulario();
        
        // ⭐ Solo actualizar la lista
        this.renderList();
    }
    
    editItem(index) {
        this.editingIndex = index;
        const item = this.items[index];
        
        // ⭐ Mostrar formulario
        this.mostrarFormulario();
        
        // ⭐ Cargar datos en el formulario
        this.cargarDatosEnFormulario(item);
        
        // ⭐ Actualizar título y botón
        this.actualizarTituloFormulario();
    }
    
    cancelEdit() {
        // ⭐ Ocultar formulario y limpiar todo
        this.ocultarFormulario();
    }
    
    // ⭐ NUEVO: Método para cargar datos en el formulario sin re-renderizar
    cargarDatosEnFormulario(data) {
        // cfg: Solo cargar en campos visibles
        this.getCamposVisibles().forEach(campo => {
            const input = document.querySelector(`#${this.containerId}-form [name="${campo.name}"]`);
            
            if (!input) {
                console.warn(`⚠️ Input no encontrado: ${campo.name}`);
                return;
            }
            
            const valor = data[campo.name];
            
            if (campo.type === 'checkbox') {
                input.checked = valor === true || valor === 'true' || valor === 1;
            } else if (campo.type === 'select') {
                // Una opción que ya no se ofrece sigue estando en las filas que la tienen
                const vieja = (campo.options || []).find(o => o.inactiva && String(o.value) === String(valor));
                if (vieja && ![...input.options].some(o => o.value === String(valor))) input.add(new Option(vieja.text, vieja.value));
                input.value = valor ?? '';
            } else {
                input.value = valor ?? '';
            }
        });
        recalcular(document.getElementById(`${this.containerId}-form-fields`));
    }
    
    deleteItem(index) {
        const item = this.items[index];
        const moduloHijo = this.config.moduloHijo;
        
        // Usar sistema de confirmación
        const confirmar = window.sistemaNotificaciones 
            ? window.sistemaNotificaciones.confirmacion('¿Está seguro de eliminar este registro?')
            : Promise.resolve(confirm('¿Está seguro de eliminar este registro?'));
        
        confirmar.then(async (confirmado) => {
            if (!confirmado) return;
            
            // cfg: Si el item tiene ID, eliminar de la BD
            if (item.id && !this.config.guardarJunto && auth.tienePermiso(moduloHijo, 'eliminar')) {
                console.log(`🗑️ [1:N] Eliminando ${moduloHijo} ID: ${item.id}`);
                
                try {
                    const resultado = await window.api.eliminar(moduloHijo, item.id);
                    
                    if (resultado && resultado.success) {
                        console.log(`✅ [1:N] Registro eliminado de BD`);
                        this.items.splice(index, 1);
                        this.renderList();
                        mostrarNotificacion('Registro eliminado', 'success');
                    } else {
                        console.error(`❌ [1:N] Error al eliminar:`, resultado);
                        mostrarNotificacion(panelInicio.escapar(resultado?.message) || 'Error al eliminar registro', 'error');
                    }
                } catch (error) {
                    console.error(`❌ [1:N] Error al eliminar:`, error);
                    mostrarNotificacion('Error al eliminar registro: ' + panelInicio.escapar(error.message), 'error');
                }
            } else {
                // Item nuevo (sin ID), solo eliminar del array local
                console.log(`🗑️ [1:N] Eliminando item local (sin ID)`);
                this.items.splice(index, 1);
                this.renderList();
                this.avisarEnLista('Registro eliminado');
            }
        });
    }
    
    // En la ficha las filas se guardan con el resto del registro: su pestaña queda marcada
    avisarEnLista(mensaje) {
        if (this.config.guardarJunto) {
            document.getElementById(this.containerId)?.dispatchEvent(new Event('change', { bubbles: true }));
        } else {
            mostrarNotificacion(mensaje, 'success');
        }
    }
    
    validateItem(item) {
        // cfg: Solo validar campos visibles (no hidden ni FK)
        const camposVisibles = this.getCamposVisibles();
        
        // Validar campos requeridos
        for (const campo of camposVisibles) {
            if (campo.required) {
                const valor = item[campo.name];
                // cfg: El valor es inválido si es: undefined, null, o string vacío
                // PERO 0, false, y otros valores "falsy" son válidos
                const esVacio = valor === undefined || valor === null || valor === '';
                
                if (esVacio) {
                    mostrarNotificacion(`El campo "${campo.label}" es requerido`, 'warning');
                    return false;
                }
            }
        }
        
        // Validaciones específicas de config
        const validaciones = this.config.validaciones || {};
        
        // Validar unique
        if (validaciones.unique && Array.isArray(validaciones.unique)) {
            for (const fieldName of validaciones.unique) {
                const valor = item[fieldName];
                const existe = this.items.some((existingItem, idx) => {
                    return idx !== this.editingIndex && existingItem[fieldName] === valor;
                });
                
                if (existe) {
                    const campo = camposVisibles.find(c => c.name === fieldName);
                    if (campo) {
                        mostrarNotificacion(`El valor de "${campo.label}" ya existe`, 'warning');
                        return false;
                    }
                }
            }
        }
        
        // Validar maxItems
        if (validaciones.maxItems && this.editingIndex === null) {
            if (this.items.length >= validaciones.maxItems) {
                mostrarNotificacion(`No puede agregar más de ${validaciones.maxItems} registros`, 'warning');
                return false;
            }
        }
        
        return true;
    }
    
    // Método público para obtener datos
    getData() {
        return this.items;
    }
    
    // Método público para cargar datos existentes
    setData(data) {
        if (Array.isArray(data)) {
            this.items = data;
            this.renderList();
        }
    }
}

console.log('✅ RelationOneToMany cargado');
