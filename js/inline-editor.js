class InlineEditor {
    constructor(tableManager) {
        this.tableManager = tableManager;
        this.editableColumns = {}; 
        this.configCargada = false;
        this.editingCell = null;
    }
    
    cargarColumnasEditables() {
        try {
            console.log('📥 Cargando configuración inline desde columnasTablas...');
            
            if (typeof CONFIGURACION_SISTEMA === 'undefined') {
                throw new Error('CONFIGURACION_SISTEMA no está disponible');
            }
            
            if (!CONFIGURACION_SISTEMA.modulos) {
                throw new Error('No hay módulos en la configuración');
            }
            
            this.editableColumns = {};
            
            Object.keys(CONFIGURACION_SISTEMA.modulos).forEach(modulo => {
                const config = CONFIGURACION_SISTEMA.modulos[modulo];
                
                if (!config.columnasTablas || !Array.isArray(config.columnasTablas)) {
                    return;
                }
                
                const columnasEditables = config.columnasTablas.filter(col => 
                    col.editableInline === true
                );
                
                if (columnasEditables.length > 0) {
                    this.editableColumns[modulo] = columnasEditables.map(col => ({
                        field: col.field,
                        title: col.title,
                        tipo_editor: col.tipoEditor || 'text',
                        validacion: col.validacionInline
                    }));
                }
            });
            
            this.configCargada = true;
            
            const modulosEditables = Object.keys(this.editableColumns);
            
            if (modulosEditables.length === 0) {
                console.warn('⚠️ No hay columnas editables inline configuradas');
            } else {
                console.log('✅ Configuración inline cargada:', modulosEditables);
                modulosEditables.forEach(mod => {
                    const campos = this.editableColumns[mod].map(c => c.field);
                    console.log(`  📋 ${mod}: ${campos.join(', ')}`);
                });
            }
            
            return this.editableColumns;
            
        } catch (error) {
            console.error('❌ ERROR cargando configuración inline:', error);
            mostrarNotificacion('Error: ' + panelInicio.escapar(error.message), 'error');
            throw error;
        }
    }
    
    moduloTieneEdicionInline(modulo) {
        return this.configCargada && 
               this.editableColumns[modulo] && 
               this.editableColumns[modulo].length > 0 &&
               auth.tienePermiso(modulo, 'editar');
    }
    
    getCamposEditables(modulo) {
        if (!this.configCargada) {
            console.error('❌ Configuración inline no cargada');
            return [];
        }
        return this.editableColumns[modulo] || [];
    }
    
    aplicarEdicionInline(tableId, modulo) {
        if (!this.moduloTieneEdicionInline(modulo)) {
            console.log(`ℹ️ Módulo ${modulo} no tiene edición inline configurada`);
            return;
        }
        
        const campos = this.getCamposEditables(modulo);
        console.log(`✏️ Aplicando edición inline nativa a ${tableId}:`, campos.map(c => c.field));
        
        // Agregar evento click a las celdas editables
        $(`#${tableId}`).off('click.inline-edit').on('click.inline-edit', 'tbody td', (e) => {
            const $cell = $(e.currentTarget);
            const $row = $cell.closest('tr');
            const columnIndex = $cell.index();
            const table = $(`#${tableId}`).bootstrapTable('getOptions');
            const column = table.columns[0][columnIndex];
            
            if (!column || !column.field) return;
            
            // Verificar si el campo es editable
            const campoConfig = campos.find(c => c.field === column.field);
            if (!campoConfig) return;
            
            // No editar si ya hay una celda en edición
            if (this.editingCell) return;
            
            // Obtener índice real de la fila
            const rowIndex = $row.data('index');
            const rowData = $(`#${tableId}`).bootstrapTable('getData')[rowIndex];
            
            if (!rowData) return;
            
            const valorActual = rowData[column.field];
            
            // Activar edición
            this.activarEdicion($cell, campoConfig, rowData, valorActual, tableId, modulo, rowIndex);
        });
    }
    
    activarEdicion($cell, campoConfig, rowData, valorActual, tableId, modulo, rowIndex) {
        this.editingCell = $cell;
        const valorOriginal = valorActual;
        
        // Guardar contenido original
        const contenidoOriginal = $cell.html();
        
        // Crear input según tipo
        let input;
        if (campoConfig.tipo_editor === 'textarea') {
            input = $('<textarea>')
                .addClass('form-control form-control-sm inline-edit-input')
                .val(valorActual || '')
                .css({ width: '100%', minHeight: '60px' });
        } else {
            input = $('<input>')
                .attr('type', campoConfig.tipo_editor === 'number' ? 'number' : 'text')
                .addClass('form-control form-control-sm inline-edit-input')
                .val(valorActual || '')
                .css({ width: '100%' });
        }
        
        // Reemplazar contenido de celda con input
        $cell.html('').append(input);
        input.focus().select();
        
        // Handler para guardar
        const guardar = async () => {
            const nuevoValor = input.val();
            
            // Si no cambió, cancelar
            if (nuevoValor === valorOriginal) {
                $cell.html(contenidoOriginal);
                this.editingCell = null;
                return;
            }
            
            // Validar
            if (!nuevoValor || nuevoValor.trim() === '') {
                mostrarNotificacion('Campo requerido', 'error');
                input.focus();
                return;
            }
            
            console.log(`💾 Guardando ${campoConfig.field}: "${valorOriginal}" → "${nuevoValor}"`);
            
            // Mostrar loading en la celda
            $cell.html('<span class="spinner-border spinner-border-sm text-primary"></span>');
            
            try {
                // ⭐ USAR ApiClient PARA INCLUIR AUTENTICACIÓN AUTOMÁTICA
                if (!window.api) {
                    throw new Error('ApiClient no disponible');
                }
                
                const result = await window.api.request(
                    { module: modulo, id: rowData.id },
                    'PATCH',
                    {
                        field: campoConfig.field,
                        value: nuevoValor,
                        previo: valorOriginal ?? null, // si otra persona lo cambió, el servidor no lo reemplaza
						isNumeric: campoConfig.tipo_editor === 'number'
                    }
                );
                
                if (!result.success) {
                    throw new Error(result.message || 'Error actualizando campo');
                }
                
                // Actualizar valor en los datos de la fila
                rowData[campoConfig.field] = nuevoValor;
                
                // Actualizar la fila completa en la tabla
                $(`#${tableId}`).bootstrapTable('updateRow', {
                    index: rowIndex,
                    row: rowData
                });
                
                mostrarNotificacion(`${campoConfig.title} actualizado correctamente`, 'success');
                this.editingCell = null;
                
            } catch (error) {
                console.error('❌ Error actualizando:', error);
                mostrarNotificacion(`Error: ${panelInicio.escapar(error.message)}`, 'error');
                $cell.html(contenidoOriginal);
                this.editingCell = null;
                if (error.respuesta?.error === 'REGISTRO_CAMBIADO') $(`#${tableId}`).bootstrapTable('refresh');
            }
        };
        
        // Handler para cancelar
        const cancelar = () => {
            $cell.html(contenidoOriginal);
            this.editingCell = null;
        };
        
        // Eventos del input
        input.on('blur', guardar);
        
        input.on('keydown', (e) => {
            if (e.key === 'Enter' && campoConfig.tipo_editor !== 'textarea') {
                e.preventDefault();
                guardar();
            } else if (e.key === 'Escape') {
                e.preventDefault();
                cancelar();
            }
        });
    }
    
    configurarColumnaEditable(column, modulo) {
        if (!this.moduloTieneEdicionInline(modulo)) {
            return column;
        }
        
        const campos = this.getCamposEditables(modulo);
        const campoConfig = campos.find(c => c.field === column.field);
        
        if (!campoConfig) {
            return column;
        }
        
        console.log(`🔧 Marcando columna editable: ${column.field}`);
        
        // Agregar clase CSS y estilo para indicar que es editable
        return {
            ...column,
            class: 'editable-cell',
            cellStyle: () => {
                return {
                    css: {
                        'cursor': 'pointer',
                        'border-bottom': '1px dashed #0d6efd'
                    }
                };
            }
        };
    }
}

window.inlineEditor = null;