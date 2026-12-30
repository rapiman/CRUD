// ficha.js - Módulo con pestañas en una sola pantalla: Listado, la principal, y las de la ficha del registro elegido.
// Todos los módulos tienen Listado y, si tienen formulario, Registro. Las demás pestañas se agregan en "ficha" del módulo, en el JSON del tenant.
// Los tenants sin "sistema.fichas" siguen con la ventana de modales.js.
// Las pestañas con campos propios comparten un solo Guardar. Las de otro módulo son su listado, filtrado por este registro.

class Ficha {
    constructor() {
        this.pantalla = null; // módulo con ficha cuyo listado (o calendario) está abierto
        this.elegido = null; // registro marcado en ese listado: el que abren las demás pestañas
        this.porElegir = null; // { indice, id, modo } del registro que se marca cuando cargue su página
        this.pila = []; // fichas abiertas, una sobre otra: { modulo, id, modo, pestana, valores, lista }
        this.form = null;
        this.base = null; // lo que tenía el formulario al abrirse
        this.pedido = 0;
        if (history.state?.ficha) history.replaceState(null, ''); // quedó de antes de recargar la página
        window.addEventListener('popstate', e => this.alRetroceder(e));
        // Antes que los controles de la barra del listado, que sigue a la vista con un registro abierto
        document.addEventListener('click', e => this.alUsarBarra(e), true);
        document.addEventListener('input', e => this.alBuscar(e), true);
        window.addEventListener('beforeunload', e => { if (this.sinGuardar()) e.preventDefault(); });
    }

    /** El tenant usa pestañas y el módulo existe. */
    disponible(modulo) {
        const { sistema, modulos } = window.CONFIGURACION_SISTEMA || {};
        return !!(sistema?.fichas && modulos?.[modulo] && window.configManager);
    }

    /** { titulo, resumen, pestanas } del módulo, o undefined si no tiene registro: solo Listado, y el detalle se ve en la ventana. */
    definicion(modulo) {
        // Mi perfil se abre desde el menú sobre cualquier pantalla y no tiene listado: sigue en su ventana
        if (!this.disponible(modulo) || modulo === 'perfil_usuario') return undefined;
        this.definiciones ??= {};
        if (!(modulo in this.definiciones)) {
            const propia = JSON.parse(window.CONFIGURACION_SISTEMA.sistema.fichas)[modulo];
            const modal = new ModalManager(window.api, window.tableManager);
            this.definiciones[modulo] = propia || modal.getCamposConfig(modulo).length ? this.completar(propia, modal.camposDetalle(modulo), CONFIGURACION_SISTEMA.modulos[modulo].disenado) : undefined;
        }
        return this.definiciones[modulo];
    }

    /** Columna del listado donde se ve un campo: dueno_id se ve como dueno_nombre. */
    mostrada(c) { return c.type === 'select' && c.options?.modulo ? `${c.name.replace(/_id$/, '')}_${c.options.campoNombre || 'nombre'}` : c.name; }

    /** Agrega Registro, con los campos que no están en otra pestaña, y un título si no se definió. */
    completar({ titulo, resumen = [], pestanas = [] } = {}, campos, disenado) {
        if (disenado) { // el orden es el del diseño, y una pestaña que se queda sin campos no se muestra
            campos = campos.filter(c => !c.oculto);
            const orden = campos.map(c => c.name);
            pestanas = pestanas.map(p => p.campos ? { ...p, campos: orden.filter(c => p.campos.includes(c)) } : p);
            const mostradas = campos.map(c => this.mostrada(c)); // el encabezado puede nombrar dueno_id o dueno_nombre
            resumen = resumen.filter(c => orden.includes(c) || mostradas.includes(c));
        }
        pestanas = pestanas.filter(p => !p.campos || p.campos.length);
        const aparte = pestanas.flatMap(p => p.campos || []);
        titulo ??= (campos.find(c => c.name === 'nombre') || campos.find(c => ['text', 'select', 'email', 'date', 'datetime-local'].includes(c.type)))?.name;
        const registro = { nombre: 'Registro', campos: campos.map(c => c.name).filter(c => !aparte.includes(c)) };
        return { titulo, resumen, pestanas: [...(registro.campos.length || !aparte.length ? [registro] : []), ...pestanas] };
    }

    get actual() { return this.pila[this.pila.length - 1]; }
    get marco() { return document.getElementById('ficha-registro'); }

    /** Pestañas del registro que puede ver la persona. Un registro nuevo solo tiene las de sus campos. */
    pestanasDe(modulo, guardado) {
        const def = this.definicion(modulo);
        if (!def) return [];
        const pestanas = def.pestanas.filter(p => p.campos || (guardado && (p.archivos || (auth.tienePermiso(p.modulo, 'ver')
            && window.configManager.getCamposConfig(p.modulo).some(c => c.name === p.por))))); // sin ese campo, no se puede filtrar por este registro
        if (guardado && window.estados.definicion(modulo)) pestanas.push({ nombre: 'Estados', estados: true });
        if (guardado && window.auditoria?.disponible(modulo)) pestanas.push({ nombre: 'Historial', historial: true });
        // El diseño las ordena, les cambia el nombre y las oculta. "clave" es el nombre de la configuración, que no cambia
        const diseno = CONFIGURACION_SISTEMA.modulos[modulo].pestanas || [], lugar = p => (diseno.findIndex(x => x.clave === p.nombre) + 1) || Infinity;
        return pestanas.filter(p => diseno.find(x => x.clave === p.nombre)?.visible !== false).sort((a, b) => lugar(a) === lugar(b) ? 0 : lugar(a) - lugar(b))
            .map(p => { const d = diseno.find(x => x.clave === p.nombre); return { ...p, clave: p.nombre, nombre: d?.nombre || p.nombre, columnas: d?.columnas }; });
    }

    // ---------------------------------------------------------------- Listado, la pestaña principal

    /** Al abrir una pantalla. Las pestañas se dibujan cuando está lista la barra de herramientas, porque van debajo. */
    entrar(modulo) {
        this.pantalla = this.disponible(modulo) ? modulo : null;
        this.elegido = this.porElegir = this.alCargar = null;
        this.marco?.remove();
    }

    dibujarListado() {
        this.marco?.remove();
        if (!this.pantalla) return;
        this.colocarMarco();
        this.marco.innerHTML = `<div>${this.barra(this.pestanasDe(this.pantalla, true), true)}</div>`;
        this.conectarBarra(i => {
            const { id, modo } = this.elegido;
            this.abrir(this.pantalla, id, modo, i);
        }, paso => this.recorrerListado(paso));
        this.marcarElegido();
    }

    get tablaListado() { return $(`#${window.tableManager.generarTableId(this.pantalla)}`); }

    /** El listado terminó de cargar: otra página, otra búsqueda, o la tabla se armó de nuevo. */
    alCargarListado() {
        if (!this.pantalla || this.pila.length) return;
        const espera = this.porElegir;
        this.porElegir = null;
        if (espera) {
            const id = espera.id ?? this.tablaListado.bootstrapTable('getData')[espera.indice - this.consultaListado.offset]?.id;
            this.elegido = id ? { id, modo: espera.modo } : null;
        }
        if (this.marco) this.marcarElegido(); else this.dibujarListado();
        if (espera) this.mostrarElegido();
        if (this.alCargar?.()) this.alCargar = null; // al salir del diseño se vuelve a la pestaña en que se estaba
    }

    get consultaListado() { return window.tableManager.tables[window.tableManager.generarTableId(this.pantalla)]?.consulta; }

    /** Primero, anterior, siguiente y último sobre el listado: cambia de página si hace falta. */
    recorrerListado(paso) {
        if (this.porElegir) return; // todavía carga la página anterior
        const lugar = this.lugarEnLista(this.pantalla, this.elegido?.id), tabla = this.tablaListado, { offset, limit } = this.consultaListado;
        // Sin un registro elegido, Siguiente empieza por el primero de la página
        const indice = !lugar && paso === 1 ? offset : this.destino(paso, lugar?.indice, tabla.bootstrapTable('getOptions').totalRows);
        const fila = tabla.bootstrapTable('getData')[indice - offset];
        if (fila) {
            this.elegir(this.pantalla, fila.id);
            this.mostrarElegido();
        } else this.irAPagina({ indice, modo: 'ver' }, limit);
    }

    irAPagina(registro, limit) {
        this.porElegir = registro;
        this.tablaListado.bootstrapTable('selectPage', Math.floor(registro.indice / limit) + 1);
    }

    mostrarElegido() { document.querySelector('#contenido-modulo tr.ficha-elegido')?.scrollIntoView({ block: 'nearest' }); }

    /** El registro se elige con un clic en su fila. */
    elegir(modulo, id) {
        if (modulo !== this.pantalla || this.pila.length || !this.definicion(modulo)) return;
        if (this.elegido?.id !== id) this.elegido = { id, modo: 'ver' };
        this.marcarElegido();
    }

    /** Marca la fila del registro elegido. Si ya no está a la vista, por ejemplo en otra página, deja de estar elegido. */
    marcarElegido() {
        if (!this.pantalla || this.pila.length || !this.marco) return;
        const tabla = this.tablaListado;
        const fila = this.elegido && tabla.data('bootstrap.table') ? tabla.bootstrapTable('getData').findIndex(f => f.id == this.elegido.id) : -1;
        if (fila < 0) this.elegido = null;
        tabla.find('tbody tr').each((i, tr) => { tr.classList.toggle('ficha-elegido', fila >= 0 && Number(tr.dataset.index) === fila); });
        this.marco.querySelectorAll('[data-pestana]').forEach(b => {
            b.disabled = !this.elegido;
            b.title = this.elegido ? '' : 'Primero se elige un registro del listado';
        });
        const total = tabla.data('bootstrap.table') && this.definicion(this.pantalla) ? tabla.bootstrapTable('getOptions').totalRows : 0;
        this.marcarRecorrido(total ? { indice: fila < 0 ? null : this.consultaListado.offset + fila, total } : null);
        if (!total) return this.ofrecerEliminar(null);
        const registro = fila < 0 ? null : tabla.bootstrapTable('getData')[fila], titulo = registro?.[this.definicion(this.pantalla).titulo];
        this.ofrecerEliminar(this.pantalla, registro, typeof titulo === 'string' && isNaN(titulo) ? titulo : '');
    }

    // ---------------------------------------------------------------- La barra del listado, con un registro abierto

    /** La barra del listado (o del calendario) abierto, si la pantalla es de un módulo. */
    get barraListado() { return this.pantalla ? document.querySelector('#contenido-modulo .fixed-table-toolbar') : null; }

    /** Buscar, filtrar, elegir columnas o cambiar de vista vuelve al listado. Nuevo reemplaza al registro abierto, y Actualizar lo vuelve a pedir. */
    async alUsarBarra(e) {
        const boton = this.pila.length && e.target.closest?.('button');
        // Excel, importar, auditoría y abrir la lista de filtros no cambian lo que se ve
        if (!boton || !this.barraListado?.contains(boton) || boton.matches('.btn-outline-success, .auditoria-boton, .filtros-boton')) return;
        if (this.sinGuardar()) {
            e.preventDefault();
            e.stopImmediatePropagation();
            if (await this.puedeSalir()) boton.click();
        } else if (boton.name === 'refresh') this.mostrar();
        else if (boton.matches('.module-toolbar > .btn-primary')) {
            e.stopImmediatePropagation();
            const abiertas = this.pila.length;
            this.pila = [{ modulo: this.pantalla, id: null, modo: 'crear', pestana: 0 }];
            if (abiertas > 1) this.mover(1 - abiertas);
            this.mostrar();
        } else this.salir();
    }

    async alBuscar(e) {
        const campo = e.target;
        if (!this.pila.length || !campo.matches('.search-input') || !this.barraListado?.contains(campo)) return;
        if (!this.sinGuardar()) return void this.salir();
        const texto = campo.value;
        campo.value = this.tablaListado.bootstrapTable('getOptions').searchText || ''; // no se busca hasta que responda
        if (!await this.puedeSalir()) return;
        this.salir();
        campo.value = texto;
        campo.focus();
        campo.dispatchEvent(new KeyboardEvent('keyup', { bubbles: true }));
    }

    // ---------------------------------------------------------------- Abrir y volver

    /** Sin indicar una pestaña se abre la primera; para editar, la primera que tiene campos. */
    abrir(modulo, id, modo = 'ver', pestana = modo === 'editar' ? Math.max(this.pestanasDe(modulo, true).findIndex(p => p.campos), 0) : 0) {
        this.apilar({ modulo, id, modo, pestana, lista: this.lugarEnLista(modulo, id) });
    }

    crear(modulo, valores = {}) {
        this.apilar({ modulo, id: null, modo: 'crear', pestana: 0, valores });
    }

    async apilar(ficha) {
        if (!await this.puedeSalir()) return;
        this.pila.push(ficha);
        history.pushState({ ficha: this.pila.length }, '');
        this.mostrar();
    }

    /** Todo cierre pasa por el historial, así el botón Atrás del navegador y el de la pantalla hacen lo mismo. */
    volver() { history.back(); }

    async alRetroceder(e) {
        if (this.saltar) { this.saltar = false; return; }
        const nivel = e.state?.ficha || 0, abiertas = this.pila.length;
        if (nivel === abiertas) return;
        if (nivel > abiertas) return this.mover(abiertas - nivel); // Adelante: esa ficha ya se cerró
        if (this.sinGuardar()) {
            for (let n = nivel + 1; n <= abiertas; n++) history.pushState({ ficha: n }, '');
            if (await this.puedeSalir()) history.go(nivel - abiertas);
            return;
        }
        const { modulo, id, modo, lista } = this.pila[0];
        this.pila.length = nivel;
        if (nivel) return this.mostrar();
        if (id && modulo === this.pantalla) this.elegido = { id, modo };
        this.ocultar();
        // Se recorrió hasta un registro de otra página: el listado se abre en esa
        if (id && lista && modulo === this.pantalla && !this.elegido) this.irAPagina({ indice: lista.indice, id, modo }, lista.consulta.limit);
    }

    /** Cambia de lugar en el historial sin que cuente como una navegación. */
    mover(pasos) {
        this.saltar = true;
        history.go(pasos);
    }

    /** Antes de abrir otra pantalla. Devuelve true si hay que esperar la respuesta; "seguir" se llama si se acepta. */
    salir(seguir) {
        if (!this.pila.length) return false;
        if (this.sinGuardar()) {
            this.puedeSalir().then(si => { if (si) seguir(); });
            return true;
        }
        const abiertas = this.pila.length;
        this.pila = [];
        this.ocultar();
        this.mover(-abiertas);
        return false;
    }

    async puedeSalir() {
        if (!this.sinGuardar()) return true;
        if (this.preguntando) return false;
        this.preguntando = true;
        const si = await window.sistemaNotificaciones.confirmacion('Hay cambios sin guardar. ¿Salir sin guardarlos?');
        this.preguntando = false;
        if (si) this.base = null;
        return si;
    }

    ocultar() {
        this.limpiar();
        document.getElementById('contenido-modulo').classList.remove('d-none', 'ficha-abierta');
        this.dibujarListado();
        window.calendario?.vista?.updateSize(); // no se mide bien mientras está oculto
    }

    limpiar() {
        this.pedido++;
        this.base = null;
        this.form = null;
        clearTimeout(this.espera);
        this.marco?.querySelectorAll('table[data-modulo]').forEach(t => {
            $(t).bootstrapTable('destroy');
            delete window.tableManager.tables[t.id];
        });
    }

    alEliminar(modulo, id) {
        if (modulo === this.pantalla && this.elegido?.id == id) {
            this.elegido = null;
            this.marcarElegido();
        }
        if (this.actual?.modulo !== modulo || this.actual.id != id) return;
        this.base = null;
        this.actual.id = null; // ya no se puede elegir en el listado
        this.volver();
    }

    // ---------------------------------------------------------------- Primero, anterior, siguiente y último

    /** Posición a la que lleva un botón. indice es null si no hay un registro elegido. */
    destino(paso, indice, total) { return paso === 'primero' ? 0 : paso === 'ultimo' ? total - 1 : (indice ?? 0) + paso; }

    recorrido() {
        const boton = (paso, nombre, icono) => `<button type="button" class="btn btn-sm" data-paso="${paso}" aria-label="${nombre}" title="${nombre}"><i class="bi bi-${icono}"></i></button>`;
        return `<div class="ficha-recorrer" role="group" aria-label="Recorrer los registros del listado" hidden>
                ${boton('primero', 'Primero', 'chevron-bar-left')}${boton(-1, 'Anterior', 'chevron-left')}<span></span>${boton(1, 'Siguiente', 'chevron-right')}${boton('ultimo', 'Último', 'chevron-bar-right')}</div>`;
    }

    /** lugar: { indice, total }, o null si no hay un listado que recorrer. */
    marcarRecorrido(lugar) {
        const grupo = this.marco.querySelector('.ficha-recorrer');
        grupo.hidden = !lugar;
        if (!lugar) return;
        const { indice, total } = lugar, alInicio = indice === 0, alFinal = indice === total - 1;
        grupo.querySelector('span').textContent = `${indice === null ? '–' : indice + 1} de ${total}`;
        grupo.querySelectorAll('button').forEach(b => {
            b.disabled = { primero: alInicio, '-1': alInicio || indice === null, 1: alFinal, ultimo: alFinal }[b.dataset.paso];
        });
    }

    permite(modulo, accion, registro = null) { return window.configManager.getAccionesModulo(modulo, registro).some(a => a.id === accion); }

    /** Botón Eliminar, junto a los de recorrer. Sin permiso, o sin módulo, no se muestra; sin un registro elegido, o si su estado lo impide, se ve apagado. */
    ofrecerEliminar(modulo, registro, titulo) {
        const boton = this.marco.querySelector('[data-eliminar]');
        boton.hidden = !modulo || !this.permite(modulo, 'eliminar');
        if (boton.hidden) return;
        boton.disabled = !registro || !this.permite(modulo, 'eliminar', registro);
        boton.title = !registro ? 'Primero se elige un registro del listado' : boton.disabled ? 'Su estado no permite eliminarlo' : 'Eliminar registro';
        boton.onclick = () => this.pedirEliminar(modulo, registro.id, titulo);
    }

    /** La pregunta no bloquea la pantalla: dice qué registro es, por si mientras tanto se pasa a otro. */
    async pedirEliminar(modulo, id, titulo) {
        if (document.querySelector('.alert-warning .btn-success')) return; // ya hay una pregunta sin responder
        const nombre = `${CONFIGURACION_SISTEMA.modulos[modulo].singular || 'Registro'} #${id}`;
        if (await window.sistemaNotificaciones.confirmacion(panelInicio.escapar(`¿Eliminar ${titulo && titulo !== `#${id}` ? `${titulo} (${nombre})` : nombre}?`))) await eliminar(modulo, id);
    }

    tablaId(modulo) { return `ficha-tabla-${modulo}`; }

    /** Posición del registro en el listado desde el que se abre, para recorrerlo con la misma búsqueda y orden. */
    lugarEnLista(modulo, id) {
        const tableId = this.pila.length ? this.tablaId(modulo) : window.tableManager.generarTableId(modulo);
        const tabla = $(`#${tableId}`), consulta = window.tableManager.tables[tableId]?.consulta;
        if (!consulta || !tabla.data('bootstrap.table')) return null;
        const fila = tabla.bootstrapTable('getData').findIndex(f => f.id == id);
        if (fila < 0) return null;
        return { consulta: { ...consulta }, indice: consulta.offset + fila, total: tabla.bootstrapTable('getOptions').totalRows };
    }

    async recorrer(paso) {
        const f = this.actual, indice = this.destino(paso, f.lista.indice, f.lista.total);
        if (indice < 0 || indice >= f.lista.total || !await this.puedeSalir()) return;
        const pedido = this.pedido;
        try {
            const r = await window.api.request({ ...f.lista.consulta, offset: indice, limit: 1, page: indice + 1 });
            if (pedido !== this.pedido) return;
            if (!r.data.length) throw new Error('el listado cambió');
            Object.assign(f, { id: r.data[0].id, lista: { ...f.lista, indice, total: r.total } });
            this.mostrar();
        } catch (error) {
            mostrarNotificacion('No se pudo abrir el registro: ' + panelInicio.escapar(error.message), 'error');
        }
    }

    // ---------------------------------------------------------------- Dibujar

    async mostrar() {
        const f = this.actual, def = this.definicion(f.modulo);
        this.limpiar();
        const pedido = this.pedido;
        this.colocarMarco();
        document.getElementById('contenido-modulo').classList.add(this.barraListado ? 'ficha-abierta' : 'd-none');
        if (!this.marco.querySelector('.ficha-cuerpo')) {
            this.marco.innerHTML = `<div class="ficha">${this.barra(this.pestanasDe(f.modulo, !!f.id))}
                <div class="ficha-cuerpo text-center text-muted p-5"><div class="spinner-border" role="status"></div><div class="mt-2">Cargando...</div></div></div>`;
            this.conectarBarra(i => { f.pestana = i; }, paso => this.recorrer(paso)); // la pestaña se abre al terminar de cargar
        }
        this.marcarRecorrido(f.lista); // el lugar cambia al momento, aunque el registro tarde
        this.ofrecerEliminar(f.id ? f.modulo : null); // apagado hasta que cargue, para no eliminar el anterior
        this.marco.querySelector('.ficha-cuerpo').inert = true; // lo que se escriba mientras carga se perdería
        const form = new ModalManager(window.api, window.tableManager, '#ficha-formulario', 'ficha-');
        form.currentModulo = f.modulo;
        form.currentId = f.id;
        try {
            const campos = form.camposDetalle(f.modulo);
            const [registro] = await Promise.all([f.id ? this.traer(form, campos, f) : null, form.cargarDatosDependientes(f.modulo, campos)]);
            if (f.modo === 'editar' && window.estados.bloqueado(f.modulo, registro)) f.modo = 'ver';
            const detalle = f.modo === 'ver' ? { ...registro } : null;
            for (const c of detalle ? campos : []) {
                if (c.type === 'relation-1n') detalle[c.name] = await form.filasHijasDetalle(f.modulo, c, f.id);
                if (c.type === 'relation-mm') detalle[c.name] = await form.itemsRelacionadosMM(f.modulo, c, f.id);
            }
            const propios = detalle ? campos : await form.fijarBloqueados(f.modulo, campos, registro, f.id);
            if (pedido !== this.pedido) return;
            const pestanas = this.pestanasDe(f.modulo, !!f.id);
            f.pestana = Math.min(f.pestana, pestanas.length - 1);
            this.dibujar(f, def, form, campos, registro, detalle, pestanas, propios);
            if (f.modo !== 'ver') {
                await this.prepararFormulario(f, form, registro);
                if (pedido !== this.pedido) return;
                this.marco.querySelector('.ficha-cuerpo').inert = this.marco.querySelector('[data-guardar]').disabled = false;
            }
            this.activar(f.pestana);
        } catch (error) {
            console.error('Ficha:', error);
            if (pedido !== this.pedido) return;
            mostrarNotificacion('No se pudo abrir el registro: ' + panelInicio.escapar(error.message), 'error');
            this.volver();
        }
    }

    /** Registro con sus filas hijas. Sin versión del servidor, como en Usuarios, se vuelve a pedir antes de guardar para saber si otra persona lo cambió. */
    async traer(form, campos, f) {
        const { data: registro, version } = await window.api.request({ module: f.modulo, id: f.id, action: 'obtener' });
        const foto = {};
        for (const c of campos) {
            const relacion = { 'relation-1n': 'relation_1n', 'relation-mm': 'relation_mm' }[c.type];
            foto[c.name] = relacion
                ? (await window.api.request({ module: f.modulo, [relacion]: c.name, parent_id: f.id })).data
                : registro[c.name];
            if (c.type === 'relation-mm') foto[c.name].sort((a, b) => a - b);
        }
        form.foto = JSON.stringify(foto);
        form.estado = { version };
        return registro;
    }

    /** Bajo la barra del listado. En una pantalla que no es de un módulo, como Inicio, el registro ocupa su lugar. */
    colocarMarco() {
        const barra = this.barraListado;
        if (!this.marco) {
            document.getElementById('contenido-modulo').insertAdjacentHTML('beforebegin', '<div id="ficha-registro"></div>');
            // Ordenar la lista de una pestaña no debe ordenar también el listado que la contiene
            this.marco.addEventListener('click', e => { if (e.target.closest('.th-inner')) e.stopPropagation(); });
        }
        if (barra && barra.nextElementSibling !== this.marco) barra.after(this.marco);
    }

    /** Listado va primero si es la pantalla de abajo. Si se llegó desde otra parte, en su lugar está el botón para volver. */
    barra(pestanas, enListado = false) {
        const h = panelInicio.escapar, conListado = enListado || (this.pila.length === 1 && this.actual.modulo === this.pantalla);
        return `<div class="ficha-barra">
                ${conListado ? '' : `<button type="button" class="ficha-volver" data-volver><i class="bi bi-arrow-left me-1"></i>${h(this.origen())}</button>`}
                <div class="ficha-pestanas" role="tablist">${conListado ? `<button type="button" role="tab" id="ficha-pestana-listado" data-listado
                    aria-controls="${window.tableManager.generarTableId(this.pantalla)}" aria-selected="${enListado}">Listado</button>` : ''}${pestanas.map((p, i) => `<button type="button" role="tab" id="ficha-pestana-${i}" data-pestana="${i}"
                    aria-controls="ficha-panel-${i}" aria-selected="false" ${enListado ? 'disabled' : ''}>${h(p.nombre)}<span class="ficha-marca" title="Con cambios sin guardar" hidden></span></button>`).join('')}</div>
                <div class="ficha-lado">${this.recorrido()}
                <button type="button" class="btn btn-sm btn-outline-danger" data-eliminar aria-label="Eliminar registro" hidden><i class="bi bi-trash3"></i></button></div>
            </div>`;
    }

    /** Título y acciones del registro. */
    cabecera(config, titulo, resumen = '', acciones = '') {
        const h = panelInicio.escapar;
        return `<div class="ficha-cabecera">
                <i class="${h(config.icono || 'bi bi-box')} ficha-icono"></i>
                <div class="ficha-titulos"><h5>${h(titulo)}</h5><div>${h(resumen)}</div></div>
                <div class="ficha-acciones">${acciones}</div>
            </div>`;
    }

    conectarBarra(alElegir, alRecorrer) {
        const uno = s => this.marco.querySelector(s), botones = [...this.marco.querySelectorAll('[role=tab]')];
        this.marco.querySelectorAll('[data-paso]').forEach(b => { b.onclick = () => alRecorrer(Number(b.dataset.paso) || b.dataset.paso); });
        if (uno('[data-volver]')) uno('[data-volver]').onclick = () => this.volver();
        if (uno('[data-listado]')) uno('[data-listado]').onclick = () => { if (this.pila.length) this.volver(); };
        botones.forEach(b => {
            if (b.dataset.pestana) b.onclick = () => alElegir(Number(b.dataset.pestana));
            // Las flechas solo mueven el foco: pasar por Listado cerraría el registro
            b.onkeydown = e => {
                const paso = { ArrowRight: 1, ArrowLeft: -1 }[e.key], activos = botones.filter(x => !x.disabled);
                if (paso) activos[(activos.indexOf(b) + paso + activos.length) % activos.length].focus();
            };
        });
    }

    dibujar(f, def, form, campos, registro, detalle, pestanas, enPantalla) {
        const config = CONFIGURACION_SISTEMA.modulos[f.modulo];
        const editando = f.modo !== 'ver';
        const texto = campo => {
            const c = campos.find(x => x.name === campo);
            return c ? form.textoDetalle(c, registro[campo]) : registro[campo];
        };
        f.titulo = f.id ? String(texto(def.titulo) || window.configManager.nombreId(f.modulo, f.id) || config.singular) : form.getTituloFormulario(f.modulo, false);
        const resumen = f.id ? def.resumen.map(texto).filter(v => v !== null && v !== undefined && v !== '').join(' · ') : '';
        const puedeEditar = f.id && this.permite(f.modulo, 'editar', registro);
        const paneles = pestanas.map((p, i) => {
            const propios = (p.campos || []).map(n => enPantalla.find(c => c.name === n)).filter(Boolean);
            const contenido = !p.campos ? ''
                : editando ? form.generarFormulario(propios, registro).replace('<form id="formModal">', '').replace(/<\/form>$/, '')
                : form.generarVistaDetalle(propios, detalle);
            return `<div class="ficha-panel" role="tabpanel" id="ficha-panel-${i}" aria-labelledby="ficha-pestana-${i}" hidden>${contenido}</div>`;
        });
        const propias = pestanas.map((p, i) => p.campos ? paneles[i] : '').join('');
        this.marco.innerHTML = `<div class="ficha">
            ${this.barra(pestanas)}
            ${this.cabecera(config, f.titulo, [f.id ? config.singular : '', resumen].filter(Boolean).join(' · '), `${f.id && window.estados.definicion(f.modulo) ? '<span class="estados-botones"></span>' : ''}
                    ${editando ? '<button type="submit" form="ficha-formulario" class="btn btn-primary btn-sm" data-guardar disabled><i class="bi bi-save me-1"></i>Guardar</button>'
                        : puedeEditar ? '<button type="button" class="btn btn-primary btn-sm" data-editar><i class="bi bi-pencil-square me-1"></i>Editar</button>' : ''}`)}
            <div class="ficha-cuerpo" ${editando ? 'inert' : '' /* hasta que prepararFormulario termine */}>
                ${editando ? `<form id="ficha-formulario" novalidate>${propias}</form>` : propias}
                ${pestanas.map((p, i) => !p.campos ? paneles[i] : '').join('')}
            </div></div>`;
        this.pestanas = pestanas;
        const uno = s => this.marco.querySelector(s);
        this.conectarBarra(i => this.activar(i), paso => this.recorrer(paso));
        this.marcarRecorrido(f.lista);
        if (f.id) this.ofrecerEliminar(f.modulo, registro, f.titulo);
        if (uno('.estados-botones')) window.estados.botones(uno('.estados-botones'), f.modulo, f.id, () => this.sinGuardar(), () => {
            window.tableManager.refrescarTablaActual();
            if (this.actual === f) this.mostrar();
        });
        if (uno('[data-editar]')) uno('[data-editar]').onclick = () => { f.modo = 'editar'; this.mostrar(); };
    }

    /** Nombre de la pantalla a la que se vuelve. */
    origen() {
        const debajo = this.pila[this.pila.length - 2];
        if (debajo) return debajo.titulo;
        if (window.calendario?.vista) return 'Calendario';
        return document.querySelector('[data-modulo].active')?.dataset.modulo === 'panel' ? 'Inicio' : 'Volver';
    }

    async prepararFormulario(f, form, registro) {
        const formulario = document.getElementById('ficha-formulario');
        // Una ventana abierta encima puede tener campos con el mismo nombre
        formulario.querySelectorAll('[id]:not(.ficha-panel)').forEach(e => { e.id = 'ficha-' + e.id; });
        formulario.querySelectorAll('label[for]').forEach(e => { e.htmlFor = 'ficha-' + e.htmlFor; });
        for (const [campo, valor] of Object.entries(f.valores || {})) form.campoFormulario(campo).val(valor);
        form.conectarEventosFile();
        await form.inicializarRelacionesMM(f.modulo, registro);
        await form.inicializarRelaciones1N(f.modulo, registro);
        if (this.actual !== f || !formulario.isConnected) return;
        form.enfocarCampo = campo => {
            this.activar(this.pestanas.findIndex(p => p.campos?.includes(campo)));
            form.campoFormulario(campo).focus();
        };
        this.form = form;
        this.base = this.valores();
        const revisar = () => { clearTimeout(this.espera); this.espera = setTimeout(() => this.marcar(), 200); };
        ['input', 'change', 'click'].forEach(e => formulario.addEventListener(e, revisar));
        formulario.addEventListener('submit', e => {
            e.preventDefault();
            this.guardar();
        });
        // Enter mientras se escribe una fila, por ejemplo una vacuna, la agrega a la lista
        formulario.addEventListener('keydown', e => {
            const fila = e.key === 'Enter' && e.target.matches('input, select') && e.target.closest('.relation-1n-container');
            if (!fila) return;
            e.preventDefault();
            fila.querySelector('[id$="-add-btn"]').click();
        });
    }

    activar(i) {
        const f = this.actual, p = this.pestanas[i];
        if (!p) return;
        f.pestana = i;
        this.marco.querySelectorAll('[data-pestana]').forEach((b, k) => {
            b.setAttribute('aria-selected', k === i);
            b.tabIndex = k === i ? 0 : -1;
            document.getElementById(`ficha-panel-${k}`).hidden = k !== i;
            if (k === i) b.scrollIntoView({ block: 'nearest', inline: 'nearest' });
        });
        const panel = document.getElementById(`ficha-panel-${i}`);
        if (p.archivos && !panel.children.length) window.archivosRegistro.montar(panel, f.modulo, f.id);
        if (p.estados && !panel.children.length) window.estados.montar(panel, f.modulo, f.id);
        if (p.historial && !panel.children.length) window.auditoria.montar(panel, { modulo: f.modulo, registro_id: f.id });
        if (p.modulo && !panel.children.length) this.listar(panel, p, f);
    }

    // ---------------------------------------------------------------- Pestañas de otro módulo

    listar(panel, p, f) {
        const h = panelInicio.escapar, config = CONFIGURACION_SISTEMA.modulos[p.modulo], tableId = this.tablaId(p.modulo);
        const nueva = config.tieneFormulario && auth.tienePermiso(p.modulo, 'crear');
        panel.innerHTML = `<div id="toolbar-${tableId}" class="module-toolbar">
                <div class="module-toolbar-info"><i class="${h(config.icono || 'bi bi-box')} module-toolbar-icon"></i>
                    <div class="module-toolbar-text"><span class="module-toolbar-title">${h(p.nombre)}</span></div></div>
                ${nueva ? `<button type="button" class="btn btn-primary btn-sm" data-nuevo aria-label="${String(config.genero).toUpperCase().startsWith('F') ? 'Nueva' : 'Nuevo'}"><i class="bi bi-plus-lg"></i><span class="ms-1">${String(config.genero).toUpperCase().startsWith('F') ? 'Nueva' : 'Nuevo'}</span></button>` : ''}
            </div>
            <table id="${tableId}" class="table table-hover" data-toolbar="#toolbar-${tableId}" data-modulo="${h(p.modulo)}"><thead class="table-dark"><tr></tr></thead><tbody></tbody></table>`;
        if (nueva) panel.querySelector('[data-nuevo]').onclick = () => this.nuevo(p, f.id);
        // La columna de este registro sería igual en todas las filas
        const columnas = this.columnasDe(p);
        window.tableManager.inicializarTabla(tableId, p.modulo, columnas, { relacion: p.por, relacion_id: f.id });
    }

    /** Las del listado de ese módulo, o las que se eligieron para esta pestaña. Una que la persona no puede ver no está en su configuración, y se salta. */
    columnasDe({ modulo, por, columna, columnas }) {
        const todas = window.configManager.getColumnasConfig(modulo).filter(c => ![por, columna].includes(c.field)), campos = window.configManager.getCamposConfig(modulo);
        const elegidas = (columnas || []).flatMap(field => {
            const c = campos.find(x => this.mostrada(x) === field);
            return todas.find(x => x.field === field) || (field === 'id' ? { field, title: 'ID', sortable: true, align: 'center' } : c ? { field, title: c.label, sortable: true, align: c.type === 'number' ? 'right' : 'left' } : []);
        });
        return elegidas.length ? [...elegidas, ...todas.filter(c => c.field === 'operate')] : todas;
    }

    async nuevo(p, id) {
        if (this.definicion(p.modulo)) return this.crear(p.modulo, { [p.por]: id });
        await modalManager.abrirModalCrear(p.modulo);
        modalManager.campoFormulario(p.por).val(id);
    }

    /** Vuelve a pedir los listados de las pestañas ya abiertas. */
    refrescar() {
        this.marco?.querySelectorAll('table[data-modulo]').forEach(t => $(t).bootstrapTable('refresh'));
    }

    // ---------------------------------------------------------------- Guardar

    valores() { return this.form.obtenerDatosFormulario(); }

    cambiados() {
        if (!this.form || !this.base) return [];
        const ahora = this.valores();
        return Object.keys(ahora).filter(c => JSON.stringify(ahora[c]) !== this.textoBase[c]);
    }

    // Se guarda como texto: las filas hijas se modifican en la misma lista
    get base() { return this.textoBase; }
    set base(valores) {
        this.textoBase = valores && Object.fromEntries(Object.entries(valores).map(([c, v]) => [c, JSON.stringify(v)]));
    }

    sinGuardar() { return this.cambiados().length > 0 || !!this.filaAbierta(); }

    /** Fila hija que se está escribiendo y todavía no se agrega a la lista. */
    filaAbierta() {
        if (!this.form || !this.base) return null;
        return [...this.marco.querySelectorAll('.relation-1n-container [id$="-form-card"]:not(.d-none)')]
            .find(t => [...t.querySelectorAll('input:not([type=checkbox]), select, textarea')].some(e => e.value !== ''));
    }

    marcar() {
        const campos = this.cambiados();
        this.marco?.querySelectorAll('[data-pestana]').forEach((b, i) => {
            b.querySelector('.ficha-marca').hidden = !this.pestanas[i].campos?.some(c => campos.includes(c));
        });
    }

    async guardar() {
        const f = this.actual, form = this.form;
        if (!form || this.guardando) return;
        const datos = this.valores();
        if (!form.validarFormulario(datos)) return;
        const abierta = this.filaAbierta();
        if (abierta) {
            this.activar(Number(abierta.closest('.ficha-panel').id.split('-').pop()));
            mostrarNotificacion('Hay una fila sin agregar a la lista. Agréguela o cancélela antes de guardar', 'warning');
            return;
        }
        const boton = this.marco.querySelector('[data-guardar]');
        const cuerpo = this.marco.querySelector('.ficha-cuerpo');
        this.guardando = boton.disabled = cuerpo.inert = true;
        try {
            if (f.id && !form.estado.version) {
                const antes = form.foto;
                await this.traer(form, form.getCamposConfig(f.modulo), f);
                if (form.foto !== antes && !await window.sistemaNotificaciones.confirmacion(
                    'Otra persona cambió este registro mientras estaba abierto. ¿Guardar de todas formas y reemplazar sus cambios?')) {
                    form.foto = antes;
                    return;
                }
            }
            const id = await window.api.guardar(f.modulo, f.id, datos, form.estado ??= {});
            if (id === null) return;
            if (!f.id) {
                f.id = id;
                f.modo = auth.tienePermiso(f.modulo, 'editar') ? 'editar' : 'ver';
                const { clave } = this.pestanas[f.pestana]; // ya guardado tiene más pestañas
                f.pestana = Math.max(this.pestanasDe(f.modulo, true).findIndex(p => p.clave === clave), 0);
            }
            mostrarNotificacion(form.currentId ? 'Registro actualizado correctamente' : 'Registro creado correctamente', 'success');
            this.base = null;
            window.tableManager.refrescarTablaActual();
            if (this.actual !== f) return;
            if (f.id) await this.mostrar(); else this.volver();
        } catch (error) {
            console.error('Ficha:', error);
            mostrarNotificacion('Error al guardar el registro: ' + panelInicio.escapar(error.message), 'error');
        } finally {
            this.guardando = boton.disabled = cuerpo.inert = false;
        }
    }
}

window.ficha = new Ficha();
