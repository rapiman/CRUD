// filtros.js - Lista desplegable de filtros en la barra del listado y del calendario, y el formulario para agregarlos y editarlos.
// Cada filtro guarda sus condiciones y, si se eligen, las columnas del listado y su orden ("vista").
// Al llegar desde el panel de inicio o un aviso, la lista muestra ese filtro (window.filtroPanel) hasta que se elija otro.
// Los campos y los filtros llegan de api/filtros.php; los aplica api/crud.php, por eso el Excel sale igual.

const FILTROS_CONDICIONES = {
    texto: { contiene: 'contiene', no_contiene: 'no contiene', '=': 'es igual a', vacio: 'sin dato', no_vacio: 'con dato' },
    numero: { '<=': 'hasta', '>=': 'desde', '=': 'igual a', '<>': 'distinto de', entre: 'entre', vacio: 'sin dato', no_vacio: 'con dato' },
    fecha: { periodo: 'período', '=': 'el día', '>=': 'desde', '<=': 'hasta', entre: 'entre', vacio: 'sin dato', no_vacio: 'con dato' },
    lista: { en: 'es', no_en: 'no es', vacio: 'sin dato', no_vacio: 'con dato' },
    si_no: { '=': 'es' }
};
const FILTROS_PERIODOS = {
    hoy: 'hoy', manana: 'mañana', semana: 'esta semana', proximos_7: 'próximos 7 días', mes: 'este mes', anio: 'este año',
    ultimos_7: 'últimos 7 días', ultimos_30: 'últimos 30 días', ultimos_365: 'últimos 12 meses'
};

class Filtros {
    constructor() {
        this.estados = {}; // por módulo; se recuerda mientras no se recargue la página
        this.lista = null;
        this.modulo = null;
        this.modal = null;
        this.vista = '{}'; // la que tiene puesta la tabla
    }

    disponible(modulo) {
        return !['usuarios', 'perfil_usuario'].includes(modulo); // tienen su propia API
    }

    /** Trae los campos y los filtros guardados. No falla: sin ellos, el listado se muestra igual que antes. */
    async preparar(modulo, desdePanel = false) {
        if (!this.disponible(modulo)) return;
        const anterior = this.estados[modulo];
        try {
            const datos = await this.pedir('GET', { modulo });
            const recordar = anterior && !anterior.desdePanel;
            // El número del panel y su listado deben coincidir, así que ahí no se agrega el filtro inicial
            const activo = desdePanel ? null : datos.filtros.find(f => recordar ? f.id === anterior.activo : f.inicial);
            this.estados[modulo] = { ...datos, activo: activo?.id ?? null, desdePanel };
        } catch (error) {
            console.error('Filtros:', error);
            delete this.estados[modulo];
            // Aunque falten los guardados, se debe ver y poder quitar el filtro con que se llegó
            if (desdePanel) this.estados[modulo] = { campos: [], filtros: [], activo: null, desdePanel };
            mostrarNotificacion('No se pudieron cargar los filtros guardados.', 'warning');
        }
    }

    async pedir(metodo, datos) {
        const conCuerpo = !['GET', 'DELETE'].includes(metodo);
        const respuesta = await fetch('api/filtros.php' + (conCuerpo ? '' : '?' + new URLSearchParams(datos)), {
            method: metodo,
            headers: auth.headersSesion({ 'Content-Type': 'application/json' }),
            body: conCuerpo ? JSON.stringify(datos) : undefined,
            signal: AbortSignal.timeout(10000)
        });
        if (respuesta.status === 401) {
            auth.manejarSesionInvalida();
            throw new Error('Sesión vencida');
        }
        const cuerpo = await respuesta.json();
        if (!cuerpo.success) throw new Error(cuerpo.message);
        return cuerpo.data;
    }

    /** Lo que se agrega a la consulta del listado o del calendario. */
    parametro(modulo) {
        const estado = this.estados[modulo];
        const condiciones = estado?.filtros.find(f => f.id === estado.activo)?.condiciones || [];
        return condiciones.length ? { filtro: JSON.stringify(condiciones) } : {};
    }

    columnas(modulo) { return window.configManager.getColumnasConfig(modulo).filter(c => c.field !== 'operate'); }

    /** Columnas y orden de la tabla según el filtro elegido; lo que el filtro no define queda como está configurado. */
    vistaTabla(modulo, columnas) {
        const estado = this.estados[modulo];
        const vista = estado?.filtros.find(f => f.id === estado.activo)?.vista || {};
        const config = window.CONFIGURACION_SISTEMA?.modulos?.[modulo] || {};
        const lugar = c => (vista.columnas.indexOf(c.field) + 1 || Infinity);
        this.vista = JSON.stringify(vista);
        return {
            // Las no elegidas quedan ocultas, para poder mostrarlas desde el selector de columnas; Acciones va al final
            columns: !vista.columnas ? columnas.map(c => ({ ...c })) : [
                ...columnas.filter(c => c.field !== 'operate').map(c => ({ ...c, visible: vista.columnas.includes(c.field) })).sort((a, b) => lugar(a) === lugar(b) ? 0 : lugar(a) - lugar(b)),
                ...columnas.filter(c => c.field === 'operate').map(c => ({ ...c }))],
            sortName: vista.orden?.[0] || config.sortField || 'id',
            sortOrder: vista.orden?.[1] || config.sortOrder || 'desc'
        };
    }

    // ----- La lista desplegable -----

    /** Pone la lista en la barra, junto al título. */
    montar(modulo) {
        document.querySelector('#contenido-modulo .filtros')?.remove();
        const barra = document.querySelector('#contenido-modulo .module-toolbar');
        const estado = this.estados[modulo];
        if (!barra || !estado || !(estado.campos.length || window.filtroPanel)) return;
        this.modulo = modulo;
        this.lista = document.createElement('div');
        this.lista.className = 'dropdown filtros';
        barra.append(this.lista);
        this.lista.addEventListener('click', e => {
            const d = e.target.closest('button')?.dataset;
            if (!d) return;
            if ('filtro' in d) d.filtro === 'llegada' || this.usar(Number(d.filtro) || null);
            else if ('editar' in d) this.abrir(this.estado.filtros.find(f => f.id === Number(d.editar)));
            else if ('agregar' in d) this.abrir(null);
        });
        this.dibujar();
    }

    get estado() { return this.estados[this.modulo]; }
    get activo() { return this.estado.filtros.find(f => f.id === this.estado.activo); }
    campo(nombre) { return this.estado.campos.find(c => c.campo === nombre); }

    dibujar() {
        const h = panelInicio.escapar;
        const { filtros, campos } = this.estado;
        const deLlegada = window.filtroPanel && { id: 'llegada', nombre: window.filtroPanel.titulo, fijo: true };
        const activo = deLlegada || this.activo;
        const fila = f => `<li class="filtros-item">
            <button type="button" class="dropdown-item ${f === activo ? 'elegido' : ''}" data-filtro="${f?.id ?? ''}" ${f === activo ? 'aria-current="true"' : ''}>
                <i class="bi bi-check2 ${f === activo ? '' : 'invisible'}"></i><span class="filtros-nombre">${f ? h(f.nombre) : 'Todos'}</span>
                ${f?.inicial ? '<i class="bi bi-star-fill" title="Se usa al entrar"></i>' : ''}
                ${f?.incompleto ? '<i class="bi bi-exclamation-triangle" title="Una condición usaba un campo que ya no está"></i>' : ''}</button>
            ${f && !f.fijo ? `<button type="button" class="filtros-editar" data-editar="${f.id}" title="${f.editable ? 'Editar' : 'Ver'}" aria-label="${f.editable ? 'Editar' : 'Ver'} ${h(f.nombre)}"><i class="bi bi-${f.editable ? 'pencil' : 'eye'}"></i></button>` : ''}</li>`;
        const grupo = (titulo, lista) => lista.length ? `<li><h6 class="dropdown-header">${titulo}</h6></li>${lista.map(fila).join('')}` : '';
        const nombre = activo ? h(activo.nombre) : 'Todos';
        this.lista.innerHTML = `
            <button type="button" class="btn filtros-boton ${activo ? 'activo' : ''}" data-bs-toggle="dropdown" data-bs-popper-config='{"strategy":"fixed"}' aria-expanded="false" title="Filtro: ${nombre}" aria-label="Filtro: ${nombre}">
                <i class="bi bi-funnel${activo ? '-fill' : ''}"></i><span class="filtros-nombre">${nombre}</span><i class="bi bi-chevron-down"></i></button>
            <ul class="dropdown-menu filtros-menu">
                ${deLlegada ? fila(deLlegada) : ''}
                ${fila(undefined)}
                ${grupo('Mis filtros', filtros.filter(f => !f.compartido))}
                ${grupo('Compartidos', filtros.filter(f => f.compartido))}
                ${campos.length ? `<li><hr class="dropdown-divider"></li>
                <li><button type="button" class="dropdown-item" data-agregar><i class="bi bi-plus-lg"></i>Agregar filtro</button></li>` : ''}
            </ul>`;
    }

    usar(id) {
        window.filtroPanel = null; // el elegido reemplaza al del panel o aviso, no se suma
        Object.assign(this.estado, { activo: id, desdePanel: false });
        this.dibujar();
        if (window.calendario?.refrescar()) return;
        const tableId = window.tableManager.generarTableId(this.modulo);
        const tabla = $(`#${tableId}`);
        if (this.vista === '{}' && JSON.stringify(this.activo?.vista || {}) === '{}') tabla.bootstrapTable('refresh', { pageNumber: 1 });
        else tabla.bootstrapTable('refreshOptions', { ...this.vistaTabla(this.modulo, window.tableManager.tables[tableId].columns), pageNumber: 1 });
    }

    // ----- El formulario -----

    /** Abre el formulario: sin filtro, uno nuevo; con "copia", uno nuevo con lo de otro. */
    abrir(filtro, copia = null) {
        const h = panelInicio.escapar;
        const { avanzado, compartir } = this.estado;
        const plural = window.configManager.getNombrePlural(this.modulo);
        const editable = !filtro || filtro.editable;
        const base = filtro || copia;
        const texto = base?.condiciones.find(c => c[1] === 'sql')?.[2];
        const simples = (base?.condiciones || []).filter(c => c[1] !== 'sql');
        const inicio = texto !== undefined && !simples.length ? 'avanzado' : 'simple';
        const opcion = (nombre, rotulo, marcado) => `<label class="filtros-opcion"><input type="checkbox" class="form-check-input" name="${nombre}" ${marcado ? 'checked' : ''}> ${h(rotulo)}</label>`;
        const partes = [['simple', 'Simple', `<div class="filtros-filas"></div>${editable ? '<button type="button" class="btn btn-sm btn-link px-0" data-sumar><i class="bi bi-plus-lg me-1"></i>Agregar condición</button>' : ''}`],
            ...(avanzado || texto !== undefined ? [['avanzado', 'Avanzado', this.areaAvanzada(texto)]] : []),
            ['columnas', 'Columnas', this.listaColumnas(base?.vista.columnas)],
            ['orden', 'Orden', this.selectorOrden(base?.vista.orden)]];
        this.filtro = filtro;
        this.crearModal();
        this.modal.innerHTML = `<div class="modal-dialog modal-dialog-scrollable"><form class="modal-content" novalidate>
            <div class="modal-header"><h5 class="modal-title" id="modalFiltroTitulo">${!filtro ? 'Agregar filtro' : editable ? 'Editar filtro' : 'Filtro compartido'}</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Cerrar"></button></div>
            <div class="modal-body">
                <fieldset ${editable ? '' : 'disabled'}>
                    <label class="form-label" for="filtro-nombre">Nombre</label>
                    <input id="filtro-nombre" name="nombre" class="form-control" maxlength="60" autocomplete="off" value="${h(filtro?.nombre ?? (copia ? `${copia.nombre} (copia)`.slice(0, 60) : ''))}">
                </fieldset>
                <ul class="nav nav-tabs mt-3" role="tablist">${partes.map(([id, rotulo]) => `<li class="nav-item" role="presentation"><button type="button" class="nav-link ${id === inicio ? 'active' : ''}" id="filtro-parte-${id}"
                    data-bs-toggle="tab" data-bs-target="#filtro-${id}" role="tab" aria-controls="filtro-${id}" aria-selected="${id === inicio}">${rotulo}</button></li>`).join('')}</ul>
                <fieldset ${editable ? '' : 'disabled'}>
                    <div class="tab-content pt-3">${partes.map(([id, , cuerpo]) => `<div class="tab-pane ${id === inicio ? 'active' : ''}" id="filtro-${id}" role="tabpanel" aria-labelledby="filtro-parte-${id}">${cuerpo}</div>`).join('')}</div>
                    ${editable && compartir ? opcion('compartido', `Compartir con quienes ven ${plural}`, filtro?.compartido) : ''}
                </fieldset>
                ${opcion('inicial', `Usar al entrar a ${plural}`, filtro?.inicial)}
                <div class="filtros-error" role="alert"></div>
            </div>
            <div class="modal-footer">
                ${filtro ? `<div class="me-auto">${editable ? '<button type="button" class="btn btn-outline-danger" data-eliminar>Eliminar</button>' : ''}
                    <button type="button" class="btn btn-outline-secondary" data-copiar>Copiar</button></div>` : ''}
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancelar</button>
                <button type="submit" class="btn btn-primary">Guardar</button>
            </div></form></div>`;
        (simples.length ? simples : editable ? [['']] : []).forEach(c => this.agregarFila(c));
        bootstrap.Modal.getOrCreateInstance(this.modal).show();
    }

    crearModal() {
        if (this.modal) return;
        this.modal = document.createElement('div');
        this.modal.className = 'modal fade';
        this.modal.id = 'modalFiltro';
        this.modal.tabIndex = -1;
        this.modal.setAttribute('aria-labelledby', 'modalFiltroTitulo');
        document.body.append(this.modal);
        this.modal.addEventListener('shown.bs.modal', () => this.modal.querySelector('[name=nombre]').focus());
        this.modal.addEventListener('submit', e => {
            e.preventDefault();
            this.guardar(e.target);
        });
        this.modal.addEventListener('input', e => {
            this.avisar('');
            if (e.target.name === 'buscar') this.buscarOpcion(e.target);
        });
        this.modal.addEventListener('change', e => {
            const { name } = e.target;
            const fila = e.target.closest('.filtros-fila');
            if (name === 'campo') this.condiciones(fila);
            else if (name === 'condicion') this.valor(fila);
        });
        this.modal.addEventListener('click', e => {
            const boton = e.target.closest('button');
            if (!boton) return;
            if ('sumar' in boton.dataset) this.agregarFila(['']).querySelector('select').focus();
            else if ('quitar' in boton.dataset) boton.closest('.filtros-fila').remove();
            else if ('eliminar' in boton.dataset) this.eliminar(this.filtro);
            else if ('copiar' in boton.dataset) this.abrir(null, this.filtro);
            else if ('mover' in boton.dataset) {
                const fila = boton.closest('li');
                if (boton.dataset.mover === 'subir') fila.previousElementSibling?.before(fila);
                else fila.nextElementSibling?.after(fila);
                boton.focus();
            }
            else if ('insertar' in boton.dataset) {
                const area = this.modal.querySelector('[name=texto]');
                area.setRangeText(boton.dataset.insertar + ' ', area.selectionStart, area.selectionEnd, 'end');
                area.focus();
            }
        });
    }

    avisar(texto) { this.modal.querySelector('.filtros-error').textContent = texto; }

    areaAvanzada(texto = '') {
        const h = panelInicio.escapar;
        const { campos, avanzado } = this.estado;
        const numero = campos.find(c => c.tipo === 'numero');
        const letras = campos.find(c => c.tipo === 'texto' || c.tipo === 'lista');
        const ejemplo = [numero && `${numero.campo} <= 5`, letras && `${letras.campo} LIKE '%abc%'`].filter(Boolean).join(' OR ');
        return `<textarea name="texto" class="form-control font-monospace" rows="4" maxlength="1000" spellcheck="false" autocapitalize="off"
                aria-label="Condición avanzada" placeholder="${h(ejemplo)}" ${avanzado ? '' : 'readonly'}>${h(texto)}</textarea>
            ${avanzado ? `<div class="filtros-nombres">${campos.map(c => `<button type="button" data-insertar="${h(c.campo)}" title="${h(c.etiqueta)}">${h(c.campo)}</button>`).join('')}</div>
            <div class="small text-muted">AND, OR, NOT, paréntesis, = &lt;&gt; &lt; &lt;= &gt; &gt;=, IN, LIKE, BETWEEN, IS NULL. Textos y fechas entre comillas simples; HOY + 7 también sirve. Se suma a las condiciones simples.</div>` : ''}`;
    }

    listaColumnas(elegidas) {
        const h = panelInicio.escapar;
        const todas = this.columnas(this.modulo);
        const orden = elegidas ? [...elegidas.map(e => todas.find(c => c.field === e)), ...todas.filter(c => !elegidas.includes(c.field))] : todas;
        const mover = (hacia, icono, c) => `<button type="button" class="filtros-editar" data-mover="${hacia}" aria-label="${hacia === 'subir' ? 'Subir' : 'Bajar'} ${h(c.title)}"><i class="bi ${icono}"></i></button>`;
        return `<ul class="filtros-columnas">${orden.map(c => `<li><label><input type="checkbox" class="form-check-input" name="columna" value="${h(c.field)}" ${!elegidas || elegidas.includes(c.field) ? 'checked' : ''}> ${h(c.title)}</label>
            ${mover('subir', 'bi-arrow-up', c)}${mover('bajar', 'bi-arrow-down', c)}</li>`).join('')}</ul>`;
    }

    selectorOrden([nombre, sentido] = []) {
        const h = panelInicio.escapar;
        return `<div class="filtros-orden"><select name="orden" class="form-select form-select-sm" aria-label="Ordenar por"><option value="">El orden habitual</option>
                ${this.columnas(this.modulo).filter(c => c.sortable !== false).map(c => `<option value="${h(c.field)}" ${c.field === nombre ? 'selected' : ''}>${h(c.title)}</option>`).join('')}</select>
            <select name="sentido" class="form-select form-select-sm" aria-label="Sentido"><option value="asc">De menor a mayor</option><option value="desc" ${sentido === 'desc' ? 'selected' : ''}>De mayor a menor</option></select></div>`;
    }

    /** Las columnas y el orden elegidos; vacío si quedan como en el listado. */
    leerVista(form) {
        const casillas = [...form.querySelectorAll('[name=columna]')];
        const columnas = casillas.filter(c => c.checked).map(c => c.value);
        if (!columnas.length) throw new Error('Elija al menos una columna');
        const igual = columnas.join() === this.columnas(this.modulo).map(c => c.field).join();
        return { ...(igual ? {} : { columnas }), ...(form.orden.value ? { orden: [form.orden.value, form.sentido.value] } : {}) };
    }

    /** Una condición simple: campo, condición y valor. */
    agregarFila([nombre, op, valor]) {
        const h = panelInicio.escapar;
        const fila = document.createElement('div');
        fila.className = 'filtros-fila';
        fila.innerHTML = `<select name="campo" class="form-select form-select-sm" aria-label="Campo"><option value="">Elegir campo</option>${this.estado.campos.map(c => `<option value="${h(c.campo)}" ${c.campo === nombre ? 'selected' : ''}>${h(c.etiqueta)}</option>`).join('')}</select>
            <select name="condicion" class="form-select form-select-sm" aria-label="Condición"></select>
            <button type="button" class="btn-close" data-quitar aria-label="Quitar condición"></button>
            <div class="filtros-valor"></div>`;
        this.modal.querySelector('.filtros-filas').append(fila);
        this.condiciones(fila, op, valor);
        return fila;
    }

    condiciones(fila, op, valor) {
        const campo = this.campo(fila.querySelector('[name=campo]').value);
        fila.querySelector('[name=condicion]').hidden = !campo;
        if (!campo) {
            fila.querySelector('.filtros-valor').innerHTML = '';
            return;
        }
        fila.querySelector('[name=condicion]').innerHTML = Object.entries(FILTROS_CONDICIONES[campo.tipo])
            .map(([v, t]) => `<option value="${panelInicio.escapar(v)}" ${v === op ? 'selected' : ''}>${t}</option>`).join('');
        this.valor(fila, valor);
    }

    /** Dibuja el valor que corresponde a la condición elegida. */
    async valor(fila, actual) {
        const c = this.campo(fila.querySelector('[name=campo]').value);
        const op = fila.querySelector('[name=condicion]').value;
        const lugar = fila.querySelector('.filtros-valor');
        const h = panelInicio.escapar;
        const vigente = () => fila.isConnected && fila.querySelector('[name=campo]').value === c.campo && fila.querySelector('[name=condicion]').value === op;
        const entrada = (nombre, valor, rotulo) => `<input name="${nombre}" class="form-control form-control-sm" aria-label="${rotulo}" value="${h(valor ?? '')}"
            type="${{ numero: 'number', fecha: 'date' }[c.tipo] || 'text'}" ${c.tipo === 'numero' ? 'step="any"' : 'maxlength="200"'}>`;
        if (op === 'vacio' || op === 'no_vacio') lugar.innerHTML = '';
        else if (c.tipo === 'si_no') lugar.innerHTML = `<select name="valor" class="form-select form-select-sm" aria-label="Valor"><option value="1">Sí</option><option value="0" ${actual === false ? 'selected' : ''}>No</option></select>`;
        else if (op === 'periodo') lugar.innerHTML = `<select name="valor" class="form-select form-select-sm" aria-label="Período">${Object.entries(FILTROS_PERIODOS).map(([v, t]) => `<option value="${v}" ${actual === v ? 'selected' : ''}>${t}</option>`).join('')}</select>`;
        else if (op === 'entre') lugar.innerHTML = `${entrada('valor', actual?.[0], 'Desde')}<span>y</span>${entrada('valor2', actual?.[1], 'Hasta')}`;
        else if (c.tipo === 'lista') {
            if (!c.completas) { // las opciones configuradas pueden no incluir todo lo que hay en los datos
                lugar.innerHTML = '<span class="text-muted small">Cargando...</span>';
                try {
                    await this.cargarOpciones(c);
                } catch (error) {
                    if (vigente()) lugar.innerHTML = '<span class="filtros-error">No se pudo cargar la lista</span>';
                    return;
                }
                if (!vigente()) return; // mientras cargaba se eligió otra cosa
            }
            const elegidos = Array.isArray(actual) ? actual : [];
            // Un valor elegido que hoy no aparece en el listado se conserva a la vista
            const opciones = [...c.opciones, ...elegidos.filter(v => !c.opciones.some(o => o.valor === v)).map(v => ({ valor: v, texto: `${v} (sin registros)` }))];
            lugar.innerHTML = opciones.length ? `${opciones.length > 8 ? '<input type="search" name="buscar" class="form-control form-control-sm" placeholder="Buscar" aria-label="Buscar en la lista">' : ''}
                <div class="filtros-lista">${opciones.map(o => `<label><input type="checkbox" class="form-check-input" name="opcion" value="${h(o.valor)}" ${elegidos.includes(o.valor) ? 'checked' : ''}> ${h(o.texto)}</label>`).join('')}</div>`
                : '<span class="text-muted small">No hay valores en este listado</span>';
        } else lugar.innerHTML = entrada('valor', Array.isArray(actual) ? '' : actual, 'Valor');
    }

    async cargarOpciones(campo) {
        const modulo = this.modulo;
        campo.carga ??= window.api.request({ module: modulo, valores: campo.campo }).then(r => { campo.opciones = r.data || []; campo.completas = true; })
            .catch(error => { delete campo.carga; throw error; });
        return campo.carga;
    }

    buscarOpcion(entrada) {
        const texto = entrada.value.trim().toLowerCase();
        entrada.parentElement.querySelectorAll('.filtros-lista label').forEach(l => { l.hidden = !l.textContent.toLowerCase().includes(texto); });
    }

    /** [campo, condición, valor] de una fila. Si falta algo, lanza el mensaje. */
    leer(fila) {
        const c = this.campo(fila.querySelector('[name=campo]').value);
        const op = fila.querySelector('[name=condicion]').value;
        const texto = nombre => fila.querySelector(`[name=${nombre}]`).value.trim();
        const falla = mensaje => { throw new Error(`${c.etiqueta}: ${mensaje}`); };
        if (op === 'vacio' || op === 'no_vacio') return [c.campo, op];
        if (c.tipo === 'lista') {
            const elegidos = [...fila.querySelectorAll('[name=opcion]:checked')].map(o => o.value);
            return elegidos.length ? [c.campo, op, elegidos] : falla('falta elegir al menos una opción');
        }
        if (c.tipo === 'si_no') return [c.campo, op, texto('valor') === '1'];
        const textos = [texto('valor'), ...(op === 'entre' ? [texto('valor2')] : [])];
        if (textos.includes('')) falla('falta el valor');
        const valores = c.tipo === 'numero' ? textos.map(Number) : textos;
        if (op === 'entre' && valores[0] > valores[1]) falla('el primer valor debe ser el menor');
        return [c.campo, op, op === 'entre' ? valores : valores[0]];
    }

    // ----- Guardar y eliminar -----

    async guardar(form) {
        const { modulo, filtro } = this;
        const inicial = form.inicial.checked;
        const soloInicial = filtro && !filtro.editable;
        let datos = { inicial };
        if (!soloInicial) {
            const nombre = form.nombre.value.trim();
            if (!nombre) {
                this.avisar('Falta el nombre');
                return form.nombre.focus();
            }
            try {
                const condiciones = [...form.querySelectorAll('.filtros-fila')].filter(f => f.querySelector('[name=campo]').value).map(f => this.leer(f));
                const texto = form.texto?.value.trim();
                if (texto) condiciones.push(['', 'sql', texto]);
                const vista = this.leerVista(form);
                if (!condiciones.length && !Object.keys(vista).length) throw new Error('Falta una condición, o elegir columnas u orden');
                datos = { nombre, condiciones, vista, compartido: form.compartido?.checked || false, inicial };
            } catch (error) {
                return this.avisar(error.message);
            }
        }
        const boton = form.querySelector('[type=submit]');
        boton.disabled = true;
        try {
            const { id } = await this.pedir(soloInicial ? 'PATCH' : filtro ? 'PUT' : 'POST', { modulo, ...(filtro ? { id: filtro.id } : {}), ...datos });
            bootstrap.Modal.getInstance(this.modal).hide();
            mostrarNotificacion('Filtro guardado', 'success');
            await this.recargar(modulo, soloInicial ? undefined : id);
        } catch (error) {
            if (this.modal.classList.contains('show')) this.avisar(error.message);
            else mostrarNotificacion(panelInicio.escapar(error.message), 'error');
        } finally {
            boton.disabled = false;
        }
    }

    async eliminar({ id, nombre, compartido }) {
        const modulo = this.modulo;
        bootstrap.Modal.getInstance(this.modal).hide();
        const aviso = compartido ? ' Dejarán de verlo las demás personas.' : '';
        if (!await window.sistemaNotificaciones.confirmacion(`¿Eliminar el filtro "${panelInicio.escapar(nombre)}"?${aviso}`)) return;
        try {
            await this.pedir('DELETE', { modulo, id });
            mostrarNotificacion('Filtro eliminado', 'success');
            await this.recargar(modulo, this.estados[modulo].activo === id ? null : undefined);
        } catch (error) {
            mostrarNotificacion(panelInicio.escapar(error.message), 'error');
        }
    }

    /** Vuelve a pedir los filtros. Con "usar", además muestra el listado con ese filtro (null: Todos). */
    async recargar(modulo, usar) {
        const { filtros, compartir, avanzado } = await this.pedir('GET', { modulo });
        const estado = Object.assign(this.estados[modulo], { filtros, compartir, avanzado });
        const aLaVista = this.modulo === modulo && this.lista.isConnected;
        if (usar === undefined) return aLaVista && this.dibujar();
        if (aLaVista) this.usar(usar);
        else estado.activo = usar;
    }
}

window.filtros = new Filtros();
