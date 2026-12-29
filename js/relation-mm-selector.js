/**
 * Selector elegante para relaciones Muchos a Muchos
 * Con búsqueda, paginación y selección múltiple
 */
class RelationMMSelector {
    constructor(containerId, config) {
        this.containerId = containerId;
        this.config = {
            modulo: config.modulo,
            titulo: config.titulo,
            nombreSingular: config.nombreSingular,
            nombrePlural: config.nombrePlural,
            campoId: config.campoId || 'id',
            campoNombre: config.campoNombre || 'nombre',
            itemsSeleccionados: config.itemsSeleccionados || [],
            itemsPorPagina: config.itemsPorPagina || 10
        };
        
        this.items = [];
        this.filteredItems = [];
        this.selectedItems = new Map();
        this.currentPage = 1;
        this.totalPages = 1;
        this.searchTerm = '';
        
        // Inicializar con items ya seleccionados
        this.config.itemsSeleccionados.forEach(item => {
            this.selectedItems.set(item[this.config.campoId], item);
        });
        
        this.init();
    }
    
    async init() {
        this.render();
        await this.cargarItems();
        this.attachEvents();
    }
    
    render() {
        const container = document.getElementById(this.containerId);
        if (!container) {
            console.error(`Container ${this.containerId} no encontrado`);
            return;
        }
        
        container.innerHTML = window.generadorHTML.generarRelationMMSelector(
            this.containerId,
            this.config
        );
        
        this.renderSelectedItems();
    }
    
    async cargarItems() {
        const loadingEl = document.getElementById(`${this.containerId}-loading`);
        if (loadingEl) loadingEl.classList.remove('d-none');
        
        try {
            // ⭐ USAR ApiClient PARA INCLUIR AUTENTICACIÓN AUTOMÁTICA
            if (!window.api) {
                throw new Error('ApiClient no disponible');
            }
            
            const result = await window.api.request({
                module: this.config.modulo,
                limit: 10000
            }, 'GET');
            
            if (result.success && result.data) {
                this.items = result.data;
                this.filteredItems = [...this.items];
                this.updatePagination();
            }
        } catch (error) {
            console.error('Error cargando items:', error);
            mostrarNotificacion('Error cargando datos', 'error');
        } finally {
            if (loadingEl) loadingEl.classList.add('d-none');
        }
    }
    
    updatePagination() {
        this.totalPages = Math.ceil(this.filteredItems.length / this.config.itemsPorPagina);
        if (this.currentPage > this.totalPages) {
            this.currentPage = Math.max(1, this.totalPages);
        }
    }
    
    getPaginatedItems() {
        const start = (this.currentPage - 1) * this.config.itemsPorPagina;
        const end = start + this.config.itemsPorPagina;
        return this.filteredItems.slice(start, end);
    }
    
    renderSelectedItems() {
        const container = document.getElementById(`${this.containerId}-selected`);
        const countBadge = document.getElementById(`${this.containerId}-count`);
        const modalCount = document.getElementById(`${this.containerId}-modal-count`);
        
        if (!container) return;
        
        // Actualizar contadores
        const count = this.selectedItems.size;
        if (countBadge) {
            countBadge.textContent = count;
        }
        if (modalCount) {
            modalCount.textContent = count;
        }
        
        container.innerHTML = window.generadorHTML.generarItemsSeleccionados(
            this.selectedItems,
            this.config,
            this.containerId
        );
        
        // Eventos para eliminar
        container.querySelectorAll('[data-remove-id]').forEach(btn => {
            btn.addEventListener('click', (e) => {
                const id = parseInt(e.currentTarget.getAttribute('data-remove-id'));
                this.removeItem(id);
            });
        });
    }
    
    renderResults(searchTerm = '') {
        this.searchTerm = searchTerm;
        const resultsContainer = document.getElementById(`${this.containerId}-results`);
        const noResultsEl = document.getElementById(`${this.containerId}-no-results`);
        const paginationContainer = document.getElementById(`${this.containerId}-pagination`);
        
        if (!resultsContainer) return;
        
        // Filtrar items
        this.filteredItems = this.items.filter(item => {
            const nombre = String(item[this.config.campoNombre] ?? '').toLowerCase();
            const descripcion = (item.descripcion || '').toLowerCase();
            const term = searchTerm.toLowerCase();
            return nombre.includes(term) || descripcion.includes(term);
        });
        
        // Actualizar paginación
        this.updatePagination();
        
        // Mostrar/ocultar mensaje de sin resultados
        if (this.filteredItems.length === 0) {
            resultsContainer.innerHTML = '';
            if (noResultsEl) noResultsEl.classList.remove('d-none');
            if (paginationContainer) paginationContainer.classList.add('d-none');
            return;
        }
        
        if (noResultsEl) noResultsEl.classList.add('d-none');
        if (paginationContainer) paginationContainer.classList.remove('d-none');
        
        // Obtener items de la página actual
        const paginatedItems = this.getPaginatedItems();
        
        // Renderizar resultados
        resultsContainer.innerHTML = window.generadorHTML.generarResultadosRelationMM(
            paginatedItems,
            this.selectedItems,
            this.config,
            this.containerId
        );
        
        // Renderizar paginación
        this.renderPagination();
        
        // Eventos para seleccionar individualmente
        resultsContainer.querySelectorAll('[data-select-id]').forEach(btn => {
            btn.addEventListener('click', (e) => {
                const id = parseInt(e.currentTarget.getAttribute('data-select-id'));
                this.selectItem(id);
            });
        });
        
        // Eventos para checkboxes
        resultsContainer.querySelectorAll('[data-checkbox-id]').forEach(checkbox => {
            checkbox.addEventListener('change', (e) => {
                const id = parseInt(e.target.getAttribute('data-checkbox-id'));
                if (e.target.checked) {
                    this.selectItem(id, false); // false = no mostrar notificación
                } else {
                    this.removeItem(id, false);
                }
            });
        });
        
        // Checkbox "seleccionar todos"
        const selectAllCheckbox = document.getElementById(`${this.containerId}-select-all`);
        if (selectAllCheckbox) {
            selectAllCheckbox.addEventListener('change', (e) => {
                this.selectAllInPage(e.target.checked);
            });
            
            // Actualizar estado del checkbox "seleccionar todos"
            this.updateSelectAllCheckbox();
        }
    }
    
    renderPagination() {
        const paginationContainer = document.getElementById(`${this.containerId}-pagination`);
        if (!paginationContainer || this.totalPages <= 1) {
            if (paginationContainer) paginationContainer.innerHTML = '';
            return;
        }
        
        paginationContainer.innerHTML = window.generadorHTML.generarPaginacionRelationMM(
            this.currentPage,
            this.totalPages,
            this.containerId
        );
        
        // Eventos de paginación
        paginationContainer.querySelectorAll('[data-page]').forEach(btn => {
            btn.addEventListener('click', (e) => {
                e.preventDefault();
                const page = e.currentTarget.getAttribute('data-page');
                
                if (page === 'prev' && this.currentPage > 1) {
                    this.currentPage--;
                } else if (page === 'next' && this.currentPage < this.totalPages) {
                    this.currentPage++;
                } else if (page !== 'prev' && page !== 'next') {
                    this.currentPage = parseInt(page);
                }
                
                this.renderResults(this.searchTerm);
            });
        });
    }
    
    selectItem(id, showNotification = true) {
        const item = this.items.find(i => i[this.config.campoId] === id);
        if (!item) return;
        
        this.selectedItems.set(id, item);
        this.renderSelectedItems();
        this.renderResults(this.searchTerm);
        
        if (showNotification) {
            mostrarNotificacion(
                `Se agregó ${panelInicio.escapar(item[this.config.campoNombre])}`, 
                'success'
            );
        }
    }
    
    removeItem(id, showNotification = true) {
        const item = this.selectedItems.get(id);
        this.selectedItems.delete(id);
        this.renderSelectedItems();
        
        // Actualizar resultados si el modal está abierto
        const searchInput = document.getElementById(`${this.containerId}-search`);
        if (searchInput) {
            this.renderResults(searchInput.value);
        }
        
        if (item && showNotification) {
            mostrarNotificacion(
                `Se quitó ${panelInicio.escapar(item[this.config.campoNombre])}`, 
                'info'
            );
        }
    }
    
    selectAllInPage(selected) {
        const paginatedItems = this.getPaginatedItems();
        
        paginatedItems.forEach(item => {
            const id = item[this.config.campoId];
            if (selected) {
                this.selectItem(id, false);
            } else {
                this.removeItem(id, false);
            }
        });
        
        this.renderSelectedItems();
        this.renderResults(this.searchTerm);
        
        mostrarNotificacion(
            selected ? 
                `${paginatedItems.length} items seleccionados` : 
                `${paginatedItems.length} items deseleccionados`,
            'info'
        );
    }
    
    updateSelectAllCheckbox() {
        const selectAllCheckbox = document.getElementById(`${this.containerId}-select-all`);
        if (!selectAllCheckbox) return;
        
        const paginatedItems = this.getPaginatedItems();
        const allSelected = paginatedItems.every(item => 
            this.selectedItems.has(item[this.config.campoId])
        );
        
        selectAllCheckbox.checked = allSelected && paginatedItems.length > 0;
        selectAllCheckbox.indeterminate = !allSelected && paginatedItems.some(item => 
            this.selectedItems.has(item[this.config.campoId])
        );
    }
    
    attachEvents() {
        // Botón para abrir modal
        const addBtn = document.getElementById(`${this.containerId}-add-btn`);
        const modal = document.getElementById(`${this.containerId}-modal`);
        
        if (addBtn && modal) {
            const bsModal = new bootstrap.Modal(modal);
            
            addBtn.addEventListener('click', () => {
                this.currentPage = 1;
                this.renderResults();
                bsModal.show();
            });
            
            // NO refrescar automáticamente al cerrar el modal del selector
            // El refresh se hace después de guardar el producto principal
        }
        
        // Búsqueda en tiempo real
        const searchInput = document.getElementById(`${this.containerId}-search`);
        if (searchInput) {
            let timeoutId;
            searchInput.addEventListener('input', (e) => {
                clearTimeout(timeoutId);
                timeoutId = setTimeout(() => {
                    this.currentPage = 1; // Volver a página 1 al buscar
                    this.renderResults(e.target.value);
                }, 300);
            });
        }
    }
    
    // Método para obtener IDs seleccionados (para enviar al backend)
    getSelectedIds() {
        return Array.from(this.selectedItems.keys());
    }
    
    // Método para obtener items completos seleccionados
    getSelectedItems() {
        return Array.from(this.selectedItems.values());
    }
}

// Hacer disponible globalmente
window.RelationMMSelector = RelationMMSelector;

console.log('✅ RelationMMSelector cargado y disponible globalmente');
