// disenador.js - Diseñar la pantalla de un módulo en su mismo lugar: cada pestaña pasa a modo diseño, sin datos, para todos o para un rol.
// Solo para ADMIN. Se guarda en api/diseno.php; el servidor aplica el diseño (config/Diseno.php) y rechaza lo que no se puede.

const DISENO_ESTADOS = {
    obligatorio: ['Obligatorio', 'No se guarda sin este dato'],
    opcional: ['Opcional', 'Se puede dejar vacío'],
    lectura: ['Solo lectura', 'Se ve, pero no se cambia'],
    oculto: ['Oculto en el formulario', 'Puede seguir en el listado, los filtros y el Excel'],
    no_disponible: ['No disponible', 'No llega a la persona por ninguna vía: ni listado, ni búsqueda, ni Excel']
};
const DISENO_TIPOS = {
    text: 'Texto', textarea: 'Texto largo', number: 'Número', date: 'Fecha', time: 'Hora', datetime: 'Fecha y hora', checkbox: 'Sí o no',
    select: 'Lista', email: 'Correo', tel: 'Teléfono', ubicacion: 'Ubicación en el mapa'
};
const DISENO_EN_TABLA = { varios: 'Marcar varias opciones', filas: 'Tabla de filas' }; // se guardan en su propia tabla
const DISENO_SOLO_NUEVOS = { calculado: 'Calculado con otros campos', file: 'Imagen' }; // no se cambia a otro tipo ni desde otro
const DISENO_SIN_COLUMNA = ['datetime', 'ubicacion', 'file']; // tipos que no sirven en una tabla de filas
const DISENO_A_LISTA = ['text', 'textarea', 'email', 'tel', 'number', 'select']; // los que pueden pasar a lista de otro módulo (config/Campos.php)
const DISENO_ENCABEZADO = ['text', 'email', 'tel', 'number', 'date', 'datetime', 'time', 'select'];
const DISENO_ANCHOS = { 1: 'Completo', 2: 'Mitad', 3: 'Un tercio', 4: 'Un cuarto' };

class Disenador {
    constructor() {
        this.base = null;
        window.addEventListener('beforeunload', e => { if (this.sinGuardar()) e.preventDefault(); });
    }

    /** Botón de la barra del listado; comparte el estilo del de auditoría. */
    boton(modulo) {
        if (!window.CONFIGURACION_SISTEMA?.modulos?.[modulo]?.disenable) return '';
        return `<button type="button" class="btn btn-sm auditoria-boton" onclick="disenador.abrir('${modulo}')" title="Diseñar esta pantalla" aria-label="Diseñar esta pantalla"><i class="bi bi-columns-gap"></i></button>`;
    }

    // ---------------------------------------------------------------- Entrar y salir

    /** Igual que ficha.salir: true si hay cambios sin guardar y se quedó preguntando; seguir() continúa si se aceptan perder. */
    salir(seguir) {
        if (!this.sinGuardar()) return false;
        this.puedeSalir().then(si => { if (si) seguir(); });
        return true;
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

    sinGuardar() { return !!this.base && !!this.contenedor?.isConnected && this.estado() !== this.base; }

    estado() { return JSON.stringify([this.pantalla.campos, this.pantalla.columnas, this.pantalla.pestanas]); }

    async llamar(metodo, datos) {
        const conCuerpo = ['POST', 'PUT', 'PATCH'].includes(metodo);
        const respuesta = await fetch('api/diseno.php' + (conCuerpo ? '' : '?' + new URLSearchParams(datos)), {
            method: metodo, headers: auth.headersSesion({ 'Content-Type': 'application/json' }), body: conCuerpo ? JSON.stringify(datos) : undefined
        });
        if (respuesta.status === 401) { auth.manejarSesionInvalida(); throw new Error('Sesión vencida'); }
        const r = await respuesta.json();
        if (!r.success) throw new Error(r.message);
        return r.data;
    }

    /** El diseño ocupa el lugar del listado y sus pestañas, que quedan debajo tal como estaban (css: #contenido-modulo:has(> .disenador)). */
    async abrir(modulo) {
        const registro = window.ficha?.pila.length === 1 && window.ficha.actual.modulo === modulo ? window.ficha.actual : null;
        const conCambios = !!window.ficha?.sinGuardar();
        if (window.ficha && !await window.ficha.puedeSalir()) return;
        const contenido = document.getElementById('contenido-modulo');
        contenido.querySelector(':scope > .disenador')?.remove();
        const contenedor = this.contenedor = document.createElement('div');
        contenedor.className = 'disenador';
        contenedor.innerHTML = '<div class="disenador-tarjeta text-center text-muted p-5"><div class="spinner-border" role="status"></div><div class="mt-2">Cargando el diseño...</div></div>';
        contenido.append(contenedor);
        this.base = null;
        this.modulo = modulo;
        this.rehacer = conCambios; // lo escrito en el registro que se aceptó perder
        this.guardado = false;
        try {
            const datos = await this.llamar('GET', { modulo });
            if (!contenedor.isConnected) return; // se abrió otra pantalla mientras cargaba
            this.datos = datos;
            const abierta = registro && window.ficha.pestanas?.[registro.pestana]?.clave;
            this.pestana = this.entrada = 'Listado';
            this.mostrar('todos');
            if (registro) this.entrada = this.pestanas().some(p => p.clave === abierta) ? abierta : 'Registro';
            this.irA(this.entrada);
        } catch (error) {
            console.error('Diseñador:', error);
            if (!contenedor.isConnected) return;
            contenedor.innerHTML = `<div class="alert alert-warning m-3">${panelInicio.escapar(error.message)}
                <button type="button" class="btn btn-sm btn-outline-dark ms-2" data-reintentar>Reintentar</button>
                <button type="button" class="btn btn-sm btn-outline-dark ms-2" data-cerrar>Cerrar</button></div>`;
            contenedor.querySelector('[data-reintentar]').onclick = () => this.abrir(modulo);
            contenedor.querySelector('[data-cerrar]').onclick = () => contenedor.remove();
        }
    }

    /** Sale del diseño y deja la misma pestaña, normal. Si se guardó algo, el listado se arma de nuevo con lo que cambió. */
    async cerrar() {
        if (!await this.puedeSalir()) return;
        const { modulo, pestana } = this, ficha = window.ficha, enRegistro = pestana !== 'Listado';
        const abierto = ficha?.pila.length === 1 && ficha.actual.modulo === modulo ? { ...ficha.actual } : null;
        // Sin un registro elegido se abre el primero del listado, igual que con Siguiente. Sin registros solo hay Listado
        const primero = () => ficha?.tablaListado.data('bootstrap.table') && ficha.tablaListado.bootstrapTable('getData')[0]?.id;
        const f = abierto || { modulo, modo: 'ver', ...(ficha?.elegido || { id: primero() }) };
        const seguir = () => {
            if (!enRegistro || (!abierto && !f.id)) return true;
            if (f.id && !primero()) return false; // el listado todavía carga
            const lugar = ficha.pestanasDe(modulo, !!f.id).findIndex(p => p.clave === pestana);
            ficha.apilar({ ...f, pestana: Math.max(lugar, 0), lista: ficha.lugarEnLista(modulo, f.id) || f.lista });
            return true;
        };
        this.contenedor.remove();
        if (this.guardado) {
            cargarModuloMenu(modulo);
            if (ficha) ficha.alCargar = seguir;
        } else if (!ficha || (pestana === this.entrada && !this.rehacer && enRegistro === !!abierto)) return;
        else if (!abierto) seguir();
        else if (!enRegistro) ficha.volver();
        else {
            ficha.actual.pestana = Math.max(ficha.pestanasDe(modulo, !!abierto.id).findIndex(p => p.clave === pestana), 0);
            ficha.mostrar();
        }
    }

    /** Registros de ejemplo para la vista previa del listado. */
    async ejemplos(modulo) {
        return (await window.api.request({ module: modulo, sort: 'id', order: 'DESC', offset: 0, limit: 3, page: 1 }).catch(() => ({}))).data || [];
    }

    /** destino: "todos" o el id de un rol. */
    mostrar(destino) {
        this.destino = destino;
        this.elegido = this.nuevo = this.usos = this.vista = this.columnaFila = null;
        this.pantalla = JSON.parse(JSON.stringify(this.datos.pantallas[destino]));
        this.base = this.estado();
        this.dibujar();
    }

    get rol() { return this.destino === 'todos' ? null : Number(this.destino); }
    get nombreDestino() { return this.rol === null ? 'todos los roles' : this.datos.roles.find(r => r.id === this.rol).nombre; }
    campo(clave) { return this.pantalla.campos.find(c => c.clave === clave); }
    columnaDe(clave) { return this.pantalla.columnas.find(c => c.de === clave); }
    impedido(clave, estado) { return this.pantalla.impedidos[clave]?.[estado]; }
    /** Módulo que guarda las filas de un campo, y la columna que se está cambiando de él. */
    hija(clave) {
        const c = this.datos.original.columnasFormulario.find(x => x.name === clave && x.type === 'relation-1n');
        return c && CONFIGURACION_SISTEMA.modulos[c.options.moduloHijo];
    }
    get enCambio() {
        const o = this.columnaFila && this.deFabrica(this.columnaFila);
        return o ? { clave: o.name, nombre: o.label } : this.campo(this.elegido);
    }
    enFormulario(c) { return !c.soloListado && !['oculto', 'no_disponible'].includes(c.estado); }
    enListado(col) { return col.visible && this.campo(col.de).estado !== 'no_disponible'; }

    // ---------------------------------------------------------------- Dibujar

    dibujar() {
        const h = panelInicio.escapar, config = CONFIGURACION_SISTEMA.modulos[this.modulo];
        this.contenedor.innerHTML = `
            <div class="disenador-tarjeta"><div class="bootstrap-table"><div class="fixed-table-toolbar"><div class="module-toolbar">
                <div class="module-toolbar-info"><i class="${h(config.icono || 'bi bi-box')} module-toolbar-icon"></i>
                    <div class="module-toolbar-text"><span class="module-toolbar-title">${h(config.plural)}</span></div><span class="disenador-modo">Diseño</span></div>
                <label class="disenador-para">Para <select class="form-select form-select-sm" data-destino>
                    <option value="todos">Todos los roles</option>${this.datos.roles.map(r => `<option value="${r.id}">${h(r.nombre)}${this.datos.pantallas[r.id].propio ? ' (con diseño propio)' : ''}</option>`).join('')}</select></label>
                <div class="disenador-botones">
                    ${this.datos.roles.length ? '<button type="button" class="btn btn-sm btn-outline-secondary" data-copiar><i class="bi bi-copy me-1"></i>Copiar de otro rol</button>' : ''}
                    ${this.datos.deshacer ? `<button type="button" class="btn btn-sm btn-outline-secondary" data-deshacer title="Deshacer: ${h(this.datos.deshacer.descripcion)}"><i class="bi bi-arrow-90deg-left me-1"></i>Deshacer</button>` : ''}
                    <button type="button" class="btn btn-sm btn-outline-secondary" data-original><i class="bi bi-arrow-counterclockwise me-1"></i>Volver al original</button>
                    <button type="button" class="btn btn-sm btn-outline-secondary" data-previa></button>
                    <button type="button" class="btn btn-sm btn-outline-secondary" data-cancelar></button>
                    <button type="button" class="btn btn-sm btn-primary" data-guardar><i class="bi bi-save me-1"></i>Guardar</button></div>
            </div></div></div>
            <div class="ficha-barra"><div class="ficha-pestanas" role="tablist"></div>${this.pantalla.pestanas.length ? '<button type="button" class="disenador-agregar-pestana" data-nueva-pestana aria-label="Agregar pestaña" title="Agregar pestaña"><i class="bi bi-plus-lg"></i></button>' : ''}</div>
            <div class="disenador-cuerpo"><div class="disenador-lienzo" role="tabpanel"></div><aside class="disenador-panel" aria-label="Campo elegido"></aside></div></div>`;
        const uno = s => this.contenedor.querySelector(s), selector = uno('[data-destino]'), pestanas = uno('.ficha-pestanas');
        selector.value = this.destino;
        selector.onchange = async () => {
            const nuevo = selector.value;
            if (await this.puedeSalir()) this.mostrar(nuevo);
            else selector.value = this.destino;
        };
        uno('[data-previa]').onclick = () => this.previa();
        uno('[data-guardar]').onclick = () => this.guardar();
        uno('[data-original]').onclick = () => this.original();
        uno('[data-cancelar]').onclick = () => this.cerrar();
        if (uno('[data-copiar]')) uno('[data-copiar]').onclick = () => {
            this.elegir(null);
            this.nuevo = { nombre: '', esCopia: true };
            this.panel();
        };
        if (uno('[data-deshacer]')) uno('[data-deshacer]').onclick = () => this.deshacer();
        pestanas.onclick = e => {
            const b = e.target.closest('[data-ir]');
            if (b) this.irA(b.dataset.ir);
        };
        this.conectarPestanas(pestanas);
        if (uno('[data-nueva-pestana]')) uno('[data-nueva-pestana]').onclick = () => {
            this.elegir(null);
            this.nuevo = { nombre: '', esPestana: true };
            this.panel();
        };
        pestanas.onkeydown = e => {
            const paso = { ArrowRight: 1, ArrowLeft: -1 }[e.key], activas = [...pestanas.querySelectorAll('button:not(:disabled)')];
            if (paso) activas[(activas.indexOf(document.activeElement) + paso + activas.length) % activas.length].focus();
        };
        this.conectarLienzo(uno('.disenador-lienzo'));
        this.conectarPanel(uno('.disenador-panel'));
        this.lienzo();
        this.panel();
    }

    irA(clave) {
        const conFoco = this.contenedor.querySelector('.ficha-pestanas').contains(document.activeElement);
        this.pestana = clave;
        if (this.nuevo?.esPestana || this.nuevo?.esCopia) this.nuevo = null;
        if (!this.nuevo) this.elegido = this.usos = null; // el panel pasa a ser el de la pestaña
        this.lienzo();
        this.panel();
        if (conFoco) this.contenedor.querySelector('.ficha-pestanas [aria-selected=true]').focus();
    }

    /** Listado y las del registro, en su orden. "campos" solo en las que tienen; las ocultas se ven tachadas, y en la vista previa no están. */
    pestanas() {
        const grupos = this.grupos();
        return [{ clave: 'Listado', nombre: 'Listado' }, ...this.pantalla.pestanas.flatMap(p => {
            const campos = grupos.find(g => g.clave === p.clave)?.campos;
            if (this.vista && (!p.visible || (campos && !campos.some(c => this.enFormulario(c))))) return [];
            return [{ ...p, campos }];
        })];
    }

    /** Las pestañas del módulo que tienen campos. */
    grupos() {
        const campos = this.pantalla.campos.filter(c => !c.soloListado);
        if (!this.pantalla.pestanas.length) return [{ clave: 'Registro', nombre: 'Registro', campos }]; // el tenant usa la ventana
        return this.pantalla.pestanas.filter(p => p.campos).map(p => ({ clave: p.clave, nombre: p.nombre, campos: campos.filter(c => p.campos.includes(c.clave)) }));
    }

    /** La pestaña abierta: para diseñarla, o como la verá la persona si está la vista previa. */
    lienzo() {
        const h = panelInicio.escapar, lugar = this.contenedor.querySelector('.disenador-lienzo'), pestanas = this.pestanas(), uno = s => this.contenedor.querySelector(s);
        if (!pestanas.some(p => p.clave === this.pestana)) this.pestana = 'Listado';
        uno('.ficha-pestanas').innerHTML = pestanas.map(p => `<button type="button" role="tab" data-ir="${h(p.clave)}" aria-selected="${p.clave === this.pestana}" tabindex="${p.clave === this.pestana ? 0 : -1}"
            ${p.clave !== 'Listado' && !this.vista ? 'draggable="true"' : ''} ${p.visible === false ? 'class="disenador-oculta" title="Oculta"' : ''}>${h(p.nombre)}</button>`).join('');
        const foco = document.activeElement?.closest?.('.disenador-lienzo [data-clave], .disenador-lienzo [data-columna]');
        const enfocar = foco && (foco.dataset.clave ? `[data-clave="${foco.dataset.clave}"]` : `[data-columna="${foco.dataset.columna}"]`);
        const grupo = pestanas.find(p => p.clave === this.pestana), sinCampos = grupo.clave !== 'Listado' && !grupo.campos;
        lugar.setAttribute('aria-label', grupo.nombre);
        lugar.innerHTML = sinCampos ? this.zonaAjena(grupo) : this.vista ? this.verPrevia(grupo) : `
            <div class="disenador-titulo"><p>${this.rol === null ? 'Vale para todos los roles, salvo lo que se cambie en cada uno.' : 'Parte del diseño de todos. Lo que se cambie aquí vale solo para este rol.'}
                ${grupo.campos ? 'Los campos' : 'Las columnas'} se arrastran; con un clic se cambian.</p>
                ${this.datos.propia ? '<button type="button" class="btn btn-sm btn-outline-primary" data-nuevo><i class="bi bi-plus-lg me-1"></i>Agregar campo</button>' : ''}</div>
            ${grupo.campos ? this.zonaFormulario(grupo) : this.zonaListado()}`;
        if (enfocar) lugar.querySelector(enfocar)?.focus({ preventScroll: true });
        const cambios = this.sinGuardar();
        uno('.disenador-cuerpo').classList.toggle('disenador-previa', !!this.vista);
        uno('[data-previa]').innerHTML = this.vista ? '<i class="bi bi-pencil-square me-1"></i>Seguir diseñando' : '<i class="bi bi-eye me-1"></i>Vista previa';
        uno('[data-guardar]').disabled = !cambios;
        uno('[data-cancelar]').textContent = cambios ? 'Cancelar' : 'Salir';
        uno('[data-original]').disabled = !this.datos.pantallas[this.destino].propio;
    }

    /** Una pestaña sin campos propios: la lista de otro módulo, o una del sistema. */
    zonaAjena(p) {
        const h = panelInicio.escapar, otro = p.modulo && CONFIGURACION_SISTEMA.modulos[p.modulo], columnas = otro ? this.columnasPestana(p) : [];
        const tabla = otro ? `<div class="table-responsive"><table class="table"><thead class="table-dark"><tr>${columnas.map(c => `<th scope="col" ${this.vista ? '' : 'draggable="true"'} data-de-pestana="${h(c)}">${this.vista ? '' : '<i class="bi bi-grip-vertical" aria-hidden="true"></i>'}${h(this.nombreColumna(p, c))}</th>`).join('')}</tr></thead>
            <tbody>${`<tr>${'<td>&nbsp;</td>'.repeat(columnas.length)}</tr>`.repeat(3)}</tbody></table></div>` : '';
        return `${tabla}<div class="disenador-ajena"><p>${otro ? `Muestra los registros de ${h(otro.plural)} que corresponden al registro abierto. Las columnas se eligen solo para esta pestaña; los campos se diseñan en ese módulo.`
            : 'La llena el sistema: no tiene campos para diseñar.'}</p>
            ${otro?.disenable && !this.vista ? `<button type="button" class="btn btn-sm btn-outline-primary" data-disenar="${h(p.modulo)}"><i class="bi bi-columns-gap me-1"></i>Diseñar ${h(otro.plural)}</button>` : ''}</div>`;
    }

    /** Las elegidas para la pestaña o, si no se eligió, las del listado de ese módulo. */
    columnasPestana(p) {
        if (p.columnas) return p.columnas;
        const posibles = (p.posibles || []).map(c => c.campo);
        return CONFIGURACION_SISTEMA.modulos[p.modulo].columnasTablas.map(c => c.field).filter(c => posibles.includes(c));
    }

    nombreColumna(p, campo) { return CONFIGURACION_SISTEMA.modulos[p.modulo].columnasTablas.find(c => c.field === campo)?.title || p.posibles.find(c => c.campo === campo).nombre; }

    pieza(clave, atributo, nombre, nota) {
        const h = panelInicio.escapar;
        return `<button type="button" class="disenador-ficha ${clave === this.elegido ? 'disenador-elegido' : ''}" draggable="true" ${atributo}>${h(nombre)}${nota ? ` <small>${h(nota)}</small>` : ''}</button>`;
    }

    zonaFormulario(grupo) {
        const h = panelInicio.escapar, fuera = grupo.campos.filter(c => !this.enFormulario(c));
        return `<section data-zona="formulario"><div class="row g-3">${grupo.campos.filter(c => this.enFormulario(c)).map((c, i) => `${c.fila && i ? '<div class="w-100 m-0"></div>' : ''}
                <div class="col-${12 / c.ancho}"><div class="disenador-campo ${c.clave === this.elegido ? 'disenador-elegido' : ''}" draggable="true" tabindex="0" role="button" data-clave="${h(c.clave)}" aria-label="${h(c.nombre)}">
                    <i class="bi bi-grip-vertical disenador-asa" aria-hidden="true"></i><div inert>${this.control(c)}</div></div></div>`).join('')}</div>
            <div class="disenador-fuera" data-zona="fuera-formulario"><span>Fuera del formulario</span>${fuera.map(c => this.pieza(c.clave, `data-clave="${h(c.clave)}"`, c.nombre, c.estado === 'oculto' ? 'oculto' : 'no disponible')).join('') || '<em>Nada. Un campo se quita arrastrándolo aquí</em>'}</div></section>`;
    }

    /** Las columnas en su lugar, sin datos. */
    zonaListado() {
        const h = panelInicio.escapar, visibles = this.pantalla.columnas.filter(c => this.enListado(c)), quitadas = this.pantalla.columnas.filter(c => !this.enListado(c));
        const conAcciones = this.datos.original.columnasTablas.some(c => c.field === 'operate'), fila = `<tr>${'<td>&nbsp;</td>'.repeat(visibles.length + conAcciones)}</tr>`;
        return `<section data-zona="listado"><div class="table-responsive"><table class="table"><thead class="table-dark"><tr>${visibles.map(c => `<th scope="col" class="${c.de === this.elegido ? 'disenador-elegido' : ''}" draggable="true" tabindex="0" data-columna="${h(c.campo)}">
                <i class="bi bi-grip-vertical" aria-hidden="true"></i>${h(this.campo(c.de).nombre)}</th>`).join('')}${conAcciones ? '<th scope="col" class="text-center">Acciones</th>' : ''}</tr></thead><tbody>${fila.repeat(3)}</tbody></table></div>
            <div class="disenador-fuera" data-zona="fuera-listado"><span>Fuera del listado</span>${quitadas.map(c => this.pieza(c.de, `data-columna="${h(c.campo)}"`, this.campo(c.de).nombre, this.campo(c.de).estado === 'no_disponible' ? 'no disponible' : '')).join('') || '<em>Nada. Una columna se quita arrastrándola aquí</em>'}</div></section>`;
    }

    /** La pestaña como quedará, con lo que respondió el servidor. */
    verPrevia(grupo) {
        const h = panelInicio.escapar, aviso = `<p class="disenador-pista">Vista previa para ${h(this.nombreDestino)}. ${this.sinGuardar() ? 'Todavía no se guarda. ' : ''}`;
        if (!grupo.campos) {
            const titulos = this.vista.columnasTablas.filter(c => c.field !== 'operate');
            return `${aviso}Se muestran hasta tres registros.</p><div class="table-responsive"><table class="table"><thead class="table-dark"><tr>${titulos.map(c => `<th scope="col">${h(c.title)}</th>`).join('')}</tr></thead><tbody>${this.celdas(titulos.map(c => c.field))}</tbody></table></div>`;
        }
        const campos = this.vista.columnasFormulario.filter(c => !c.oculto && grupo.campos.some(x => x.clave === c.name));
        return `${aviso}Se muestra como al crear un registro.</p><div class="row g-3" inert>${campos.map((c, i) => `${c.filaNueva && i ? '<div class="w-100 m-0"></div>' : ''}
            <div class="col-${12 / c.anchoColumnas}">${this.dibujarControl({ ...c, bloqueado: c.bloqueado && !c.pedirAlCrear })}</div>`).join('')}</div>`;
    }

    /** El control del formulario, tal como se verá. */
    control(c) {
        const original = this.datos.original.columnasFormulario.find(x => x.name === c.clave);
        const lectura = c.estado === 'lectura' && c.tipo !== 'solo_lectura' && !this.pideAlCrear(c);
        return this.dibujarControl({ ...original, label: c.nombre, required: c.estado === 'obligatorio' || (c.estado === 'lectura' && this.pideAlCrear(c)), ...(lectura && { bloqueado: true }) })
            + (c.estado === 'lectura' && c.tipo !== 'solo_lectura' ? `<small class="disenador-nota"><i class="bi bi-lock-fill me-1"></i>${this.pideAlCrear(c) ? 'Se llena al crear y después no se cambia' : 'Solo lectura'}</small>` : '');
    }

    /** La misma regla de config/Diseno.php: la base lo exige y no tiene un valor por defecto. */
    pideAlCrear(c) {
        const original = this.datos.original.columnasFormulario.find(x => x.name === c.clave);
        return !!original.required && original.type !== 'checkbox' && String(original.default ?? '') === '';
    }

    dibujarControl(campo) {
        const h = panelInicio.escapar, molde = document.createElement('template');
        if (campo.type === 'relation-1n') return `<label class="form-label">${h(campo.label)}${campo.required ? ' <span class="text-danger">*</span>' : ''}</label><div class="disenador-lista disenador-filas"><table class="table table-sm mb-0"><thead><tr>${(this.hija(campo.name)?.columnasFormulario || []).map(c => `<th>${h(c.label)}</th>`).join('')}</tr></thead></table></div>`;
        if (campo.type === 'relation-mm') return `<label class="form-label">${h(campo.label)}</label><div class="disenador-lista"><i class="bi bi-list-ul me-2"></i>Se marcan de ${h(CONFIGURACION_SISTEMA.modulos[campo.options?.modulo]?.plural || campo.label)}</div>`;
        if (campo.bloqueado) return `<label class="form-label">${h(campo.label)}</label><div class="form-control-plaintext">${h(campo.default || '-')}</div>`;
        // Las opciones de otro módulo no hacen falta para diseñar
        molde.innerHTML = window.generadorHTML.generarCampoFormularioHTML({ ...campo, options: Array.isArray(campo.options) ? campo.options : [] });
        molde.content.querySelectorAll('[id], [name], [for]').forEach(e => ['id', 'name', 'for'].forEach(a => e.removeAttribute(a)));
        return molde.innerHTML;
    }

    /** Hasta tres registros reales, con el mismo formato del listado. */
    celdas(columnas) {
        const formatos = window.tableManager.aplicarFormateadores(columnas.map(field => ({ field })), this.modulo);
        return this.filas.map((fila, i) => `<tr>${formatos.map(c => {
            const v = fila[c.field];
            return `<td>${v === null || v === undefined ? '-' : c.formatter ? c.formatter(typeof v === 'string' ? panelInicio.escapar(v) : v, fila, i) : panelInicio.escapar(v)}</td>`;
        }).join('')}</tr>`).join('') || `<tr><td colspan="${columnas.length || 1}" class="text-muted">Todavía no hay registros para mostrar de ejemplo</td></tr>`;
    }

    panel() {
        const lugar = this.contenedor.querySelector('.disenador-panel'), c = this.elegido && this.campo(this.elegido), h = panelInicio.escapar;
        const pestana = !c && !this.nuevo && this.pantalla.pestanas.find(p => p.clave === this.pestana);
        lugar.classList.toggle('disenador-vacio', !c && !this.nuevo);
        lugar.classList.toggle('disenador-de-pestana', !!pestana);
        if (this.nuevo?.esCopia) return this.panelCopiar(lugar);
        if (this.nuevo) return this.nuevo.esPestana ? this.panelNuevaPestana(lugar) : this.panelNuevo(lugar);
        if (pestana) return this.panelPestana(lugar, pestana);
        if (!c) {
            lugar.innerHTML = '<p class="text-muted mb-0">Al elegir un campo o una columna, aquí se cambia su nombre, su estado, su ancho y su tipo.</p>';
            return;
        }
        if (this.columnaFila) return this.panelColumnaFila(lugar, c);
        const foco = lugar.contains(document.activeElement) && document.activeElement.dataset.foco;
        const col = this.columnaDe(c.clave), estados = c.soloListado ? ['opcional', 'no_disponible'] : Object.keys(DISENO_ESTADOS);
        const mover = (donde, texto, lista, clave) => {
            const i = lista.indexOf(clave);
            return i < 0 ? '' : `<div class="disenador-mover"><span>${texto}</span>${[[-1, 'left', 'antes'], [1, 'right', 'después']].map(([paso, icono, nombre]) =>
                `<button type="button" class="btn btn-sm btn-outline-secondary" data-mover="${donde}" data-paso="${paso}" data-foco="${donde}${paso}" ${lista[i + paso] === undefined ? 'disabled' : ''}
                    aria-label="Mover ${nombre} en el ${donde}" title="Mover ${nombre}"><i class="bi bi-arrow-${icono}"></i></button>`).join('')}</div>`;
        };
        const grupo = this.grupos().find(g => g.campos.includes(c))?.campos.filter(x => this.enFormulario(x)).map(x => x.clave) || [];
        lugar.innerHTML = `<button type="button" class="btn-close disenador-cerrar" data-cerrar aria-label="Cerrar"></button>
            <label class="form-label" for="disenador-nombre">Nombre</label>
            <input id="disenador-nombre" class="form-control form-control-sm" maxlength="60" autocomplete="off" data-nombre data-foco="nombre" value="${h(c.nombre)}">
            <p class="disenador-pista">El nombre cambia para todos los roles.</p>
            <fieldset><legend>Estado</legend>${estados.map(e => {
                const motivo = this.impedido(c.clave, e), [nombre, detalle] = c.soloListado && e === 'opcional' ? ['Disponible', 'Se puede ver en el listado'] : DISENO_ESTADOS[e];
                return `<label class="disenador-opcion ${motivo ? 'disenador-impedida' : ''}"><input type="radio" class="form-check-input" name="disenador-estado" value="${e}" data-foco="estado-${e}" ${c.estado === e ? 'checked' : ''} ${motivo ? 'disabled' : ''}>
                    <span>${nombre}<small>${h(motivo || detalle)}</small></span></label>`;
            }).join('')}</fieldset>
            ${this.enFormulario(c) ? `<fieldset><legend>Ancho</legend><div class="disenador-anchos">${Object.entries(DISENO_ANCHOS).map(([n, nombre]) =>
                `<button type="button" class="btn btn-sm btn-outline-secondary ${c.ancho === Number(n) ? 'active' : ''}" aria-pressed="${c.ancho === Number(n)}" data-ancho="${n}" data-foco="ancho${n}">${nombre}</button>`).join('')}</div>
                <label class="disenador-casilla"><input type="checkbox" class="form-check-input" data-fila data-foco="fila" ${c.fila ? 'checked' : ''}> Empezar una fila nueva</label></fieldset>` : ''}
            ${col && c.estado !== 'no_disponible' ? `<label class="disenador-casilla"><input type="checkbox" class="form-check-input" data-visible data-foco="visible" ${col.visible ? 'checked' : ''}> Mostrar en el listado</label>` : ''}
            ${this.enFormulario(c) ? mover('formulario', 'Lugar en el formulario', grupo, c.clave) : ''}
            ${col && this.enListado(col) ? mover('listado', 'Lugar en el listado', this.pantalla.columnas.filter(x => this.enListado(x)).map(x => x.campo), col.campo) : ''}
            ${this.grupos().length > 1 && !c.soloListado ? `<label class="form-label mt-2" for="disenador-campo-pestana">Pestaña</label><select id="disenador-campo-pestana" class="form-select form-select-sm" data-campo-pestana data-foco="campo-pestana">
                ${this.grupos().map(g => `<option value="${h(g.clave)}" ${g.campos.includes(c) ? 'selected' : ''}>${h(g.nombre)}</option>`).join('')}</select><p class="disenador-pista">Cambia al momento y para todos los roles.</p>` : ''}
            ${this.panelFilas(c)}${this.panelReglas(c)}${this.panelTipo(c)}`;
        if (foco) lugar.querySelector(`[data-foco="${foco}"]`)?.focus();
    }

    panelCopiar(lugar) {
        const h = panelInicio.escapar, otros = [...this.datos.roles.map(r => [String(r.id), r.nombre]), ['todos', 'Todos los roles']].filter(([id]) => id !== String(this.destino));
        lugar.innerHTML = `<button type="button" class="btn-close disenador-cerrar" data-cerrar aria-label="Cerrar"></button><h6>Copiar el diseño a ${h(this.nombreDestino)}</h6>
            <label class="form-label" for="disenador-copia">Desde</label>
            <select id="disenador-copia" class="form-select form-select-sm" data-copia>${otros.map(([id, nombre]) => `<option value="${h(id)}">${h(nombre)}${id !== 'todos' && !this.datos.pantallas[id].propio ? ' (igual al de todos)' : ''}</option>`).join('')}</select>
            <p class="disenador-pista">Trae el estado, el ancho y el orden de los campos, las columnas del listado y las pestañas. Reemplaza lo que se ve ahora y no cambia nada hasta presionar Guardar.</p>
            <button type="button" class="btn btn-sm btn-primary" data-copiar-de>Copiar</button>`;
        lugar.querySelector('select').focus();
    }

    /** Lo que aquí no se puede elegir queda como estaba, y se avisa. */
    copiar(origen) {
        const de = JSON.parse(JSON.stringify(this.datos.pantallas[origen])), quedan = [];
        for (const c of de.campos) {
            const mio = this.campo(c.clave);
            c.nombre = mio.nombre;
            if (c.estado !== mio.estado && this.impedido(c.clave, c.estado)) { c.estado = mio.estado; quedan.push(c.nombre); }
        }
        for (const p of de.pestanas) {
            const mia = this.pantalla.pestanas.find(x => x.clave === p.clave);
            p.nombre = mia.nombre;
            if (!p.visible && this.pantalla.pestanasImpedidas[p.clave]) { p.visible = mia.visible; if (mia.visible) quedan.push(`la pestaña ${p.nombre}`); }
        }
        Object.assign(this.pantalla, { campos: de.campos, columnas: de.columnas, pestanas: de.pestanas });
        this.nuevo = this.elegido = null;
        this.actualizar();
        mostrarNotificacion(panelInicio.escapar(!this.sinGuardar() ? 'Ya eran iguales' : `Copiado. Falta guardar${quedan.length ? `. Para ${this.nombreDestino} no se puede cambiar el estado de: ${quedan.join(', ')}` : ''}`), quedan.length ? 'warning' : 'info');
    }

    /** Nombre, lugar y si se muestra la pestaña abierta. */
    panelPestana(lugar, p) {
        const h = panelInicio.escapar, foco = lugar.contains(document.activeElement) && document.activeElement.dataset.foco;
        const orden = this.pestanas().slice(1).map(x => x.clave), i = orden.indexOf(p.clave), motivo = p.visible && this.pantalla.pestanasImpedidas[p.clave];
        lugar.innerHTML = `<h6>Pestaña</h6>
            <label class="form-label" for="disenador-pestana-nombre">Nombre</label>
            <input id="disenador-pestana-nombre" class="form-control form-control-sm" maxlength="60" autocomplete="off" data-pestana-nombre data-foco="pestana-nombre" value="${h(p.nombre)}">
            <p class="disenador-pista">El nombre cambia para todos los roles.</p>
            <label class="disenador-casilla ${motivo ? 'disenador-impedida' : ''}"><input type="checkbox" class="form-check-input" data-pestana-visible data-foco="pestana-visible" ${p.visible ? 'checked' : ''} ${motivo ? 'disabled' : ''}> Mostrar la pestaña</label>
            <p class="disenador-pista">${motivo ? `No se puede ocultar. ${h(motivo)}` : p.campos ? 'Al ocultarla, sus campos salen del formulario.' : 'Ocultarla no quita el permiso para ver sus datos por otra parte. Eso se cambia en Roles.'}</p>
            <div class="disenador-mover"><span>Lugar entre las pestañas</span>${[[-1, 'left', 'antes'], [1, 'right', 'después']].map(([paso, icono, nombre]) =>
                `<button type="button" class="btn btn-sm btn-outline-secondary" data-mover-pestana="${paso}" data-foco="pestana${paso}" ${orden[i + paso] === undefined ? 'disabled' : ''} aria-label="Mover la pestaña ${nombre}" title="Mover ${nombre}"><i class="bi bi-arrow-${icono}"></i></button>`).join('')}</div>
            ${p.posibles ? this.panelColumnas(p) : ''}
            ${p.clave === 'Registro' ? this.panelEncabezado() + this.panelCodigo() : ''}
            ${p.modulo || (p.campos && p.clave !== 'Registro') ? '<button type="button" class="btn btn-sm btn-outline-danger mt-3" data-quitar-pestana data-foco="quitar"><i class="bi bi-x-lg me-1"></i>Quitar pestaña</button>' : ''}`;
        if (foco) lugar.querySelector(`[data-foco="${foco}"]`)?.focus();
    }

    /** Campo de título del registro abierto y los que van debajo. */
    panelEncabezado() {
        const h = panelInicio.escapar, campos = this.datos.original.columnasFormulario.filter(c => DISENO_ENCABEZADO.includes(c.type));
        if (!this.datos.propia || !window.ficha || !campos.length) return '';
        const def = ficha.definicion(this.modulo) || {}, base = JSON.parse(CONFIGURACION_SISTEMA.sistema.fichas || '{}')[this.modulo] || {};
        const es = (c, x) => x === c.name || x === ficha.mostrada(c), titulo = base.titulo || def.titulo, resumen = base.resumen || [];
        const nombre = c => h(this.campo(c.name)?.nombre || c.label);
        return `<fieldset class="mt-3"><legend>Encabezado del registro</legend>
            <label class="form-label" for="disenador-titulo">Título</label><select id="disenador-titulo" class="form-select form-select-sm" data-titulo>${campos.map(c => `<option value="${h(c.name)}" ${es(c, titulo) ? 'selected' : ''}>${nombre(c)}</option>`).join('')}</select>
            <p class="disenador-pista mb-1">Y debajo:</p>${campos.map(c => `<label class="disenador-casilla"><input type="checkbox" class="form-check-input" data-resumen="${h(c.name)}" ${resumen.some(x => es(c, x)) ? 'checked' : ''}> ${nombre(c)}</label>`).join('')}
            <button type="button" class="btn btn-sm btn-outline-secondary mt-1" data-encabezado>Aplicar</button><p class="disenador-pista">Vale para todos los roles.</p></fieldset>`;
    }

    panelReglas(c) {
        const h = panelInicio.escapar, o = this.deFabrica(c.clave);
        if (!this.datos.propia || !o || !DISENO_TIPOS[o.type]) return '';
        const v = o.validations || {}, texto = ['text', 'textarea', 'email', 'tel'].includes(o.type), numero = o.type === 'number';
        const par = (a, b, x, y) => `<div class="disenador-par"><label>${x}<input type="number" class="form-control form-control-sm" data-regla="${a}" ${texto ? 'min="1"' : 'step="any"'} value="${h(v[a] ?? '')}"></label>
            <label>${y}<input type="number" class="form-control form-control-sm" data-regla="${b}" ${texto ? 'min="1"' : 'step="any"'} value="${h(v[b] ?? '')}"></label></div>`;
        const inicial = o.type === 'checkbox' ? `<select class="form-select form-select-sm" data-regla="defecto"><option value="">No</option><option value="true" ${['true', '1', true].includes(o.default) ? 'selected' : ''}>Sí</option></select>`
            : o.type === 'select' ? (o.options?.modulo ? '' : `<select class="form-select form-select-sm" data-regla="defecto"><option value="">Ninguno</option>${(o.options || []).filter(x => !x.inactiva).map(x => `<option value="${h(x.value)}" ${String(o.default ?? '') === String(x.value) ? 'selected' : ''}>${h(x.text)}</option>`).join('')}</select>`)
            : texto || numero ? `<input class="form-control form-control-sm" autocomplete="off" data-regla="defecto" value="${h(o.default ?? '')}">` : '';
        const propio = v.pattern && !FORMATOS_CAMPO[v.pattern];
        return `<fieldset class="mt-3 disenador-reglas"><legend>Reglas</legend>
            ${numero ? par('min', 'max', 'Mínimo', 'Máximo') : texto ? par('minLength', 'maxLength', 'Largo mínimo', 'Largo máximo') : ''}
            ${['text', 'tel'].includes(o.type) ? `<label>Formato<select class="form-select form-select-sm" data-regla="pattern"><option value="">Cualquiera</option>${Object.entries({ ...FORMATOS_CAMPO, ...(propio && { [v.pattern]: 'El que ya tenía' }) }).map(([k, n]) => `<option value="${h(k)}" ${v.pattern === k ? 'selected' : ''}>${n}</option>`).join('')}</select></label>` : ''}
            ${inicial ? `<label>Valor inicial${inicial}</label>` : ''}
            ${o.type === 'checkbox' ? '' : `<label>Ayuda debajo del campo<input class="form-control form-control-sm" maxlength="200" autocomplete="off" data-regla="ayuda" value="${h(o.placeholder ?? '')}"></label>
            ${this.columnaFila ? '' : `<label class="disenador-casilla"><input type="checkbox" class="form-check-input" data-regla="unico" ${this.datos.unicos.includes(c.clave) ? 'checked' : ''}> No se puede repetir en otro registro</label>`}`}
            ${numero ? this.elegirFormato(v, 'data-regla') : ''}
            <button type="button" class="btn btn-sm btn-outline-secondary" data-aplicar-reglas>Aplicar</button>
            <p class="disenador-pista">Valen para todos los roles. Los registros que ya están no cambian.</p></fieldset>`;
    }

    /** Cómo se muestra un número. */
    elegirFormato(v, atributo) {
        return `<div class="disenador-par"><label>Se muestra como<select class="form-select form-select-sm" ${atributo}="formato"><option value="">Número</option><option value="dinero" ${v.formato === 'dinero' ? 'selected' : ''}>Dinero</option></select></label>
            <label>Decimales<select class="form-select form-select-sm" ${atributo}="decimales"><option value="">Los que tenga</option>${[0, 1, 2, 3, 4].map(n => `<option ${v.decimales === n ? 'selected' : ''}>${n}</option>`).join('')}</select></label></div>`;
    }

    /** La fórmula con los nombres que ve la persona. */
    formulaLegible(formula, campos) {
        const nombres = campos.map(c => c.label.toLowerCase());
        return formula.replace(/\[([^\]]+)\]/g, (todo, n) => {
            const c = campos.find(x => x.name === n);
            return c && !/[\[\]]/.test(c.label) && nombres.filter(x => x === c.label.toLowerCase()).length === 1 ? `[${c.label}]` : todo;
        }).replace(/(\d)\.(\d)/g, '$1,$2').replace(/\( /g, '(').replace(/ \)/g, ')');
    }

    escribirFormula(campos, o = null) {
        const h = panelInicio.escapar, numeros = campos.filter(c => c.type === 'number');
        if (!numeros.length) return '<p class="disenador-pista">Primero hace falta un campo de número para calcular con él.</p>';
        return `<label class="form-label" for="disenador-formula">Fórmula</label>
            <textarea id="disenador-formula" class="form-control form-control-sm" rows="3" maxlength="500" spellcheck="false" placeholder="[${h(numeros[0].label)}] * 1,19" data-formula-texto>${o ? h(this.formulaLegible(o.options.formula, campos)) : ''}</textarea>
            <div class="disenador-insertar">${numeros.map(c => `<button type="button" class="disenador-ficha" data-insertar="${h(/[\[\]]/.test(c.label) ? c.name : c.label)}">${h(c.label)}</button>`).join('')}</div>
            <p class="disenador-pista">Un clic agrega el campo. Sirven + - * / y paréntesis. Lo vacío cuenta como 0.</p>${this.elegirFormato(o?.validations || {}, 'data-formato')}`;
    }

    formulaEscrita(panel) {
        return { formula: panel.querySelector('[data-formula-texto]')?.value, ...Object.fromEntries([...panel.querySelectorAll('[data-formato]')].map(x => [x.dataset.formato, x.value])) };
    }

    /** Los campos entre los que se elige: los del módulo, o los de la tabla de filas que se está cambiando. */
    get hermanos() {
        const filas = this.nuevo ? this.nuevo.filas : this.columnaFila && this.elegido;
        return ((filas && this.hija(filas)) || this.datos.original).columnasFormulario;
    }

    aplicarReglas(panel, c) {
        const mala = [...panel.querySelectorAll('[data-regla]')].find(x => x.validity?.badInput);
        if (mala) { mala.focus(); return mostrarNotificacion('El mínimo y el máximo deben ser números', 'error'); }
        return this.cambiarBase({ accion: 'reglas', clave: c.clave, ...Object.fromEntries([...panel.querySelectorAll('[data-regla]')].map(x => [x.dataset.regla, x.type === 'checkbox' ? x.checked : x.value])) }, 'Reglas aplicadas');
    }

    /** Cómo se ve un registro de este módulo donde se elige o se muestra en otros. */
    panelCodigo() {
        const c = this.datos.codigo;
        if (!c) return '';
        return `<fieldset class="mt-3"><legend>Cómo se ve en otros módulos</legend>${c.activo ? `<p class="disenador-pista">Con su código y su nombre, como 001 - Ana. Sin código se ve solo el nombre.</p>
                <button type="button" class="btn btn-sm btn-outline-secondary" data-sin-codigo>Mostrar solo el nombre</button>`
            : `<p class="disenador-pista">Solo por su nombre.${c.campo ? '' : ' Para verlo como 001 - Ana se agrega un campo Código, que no se puede repetir.'}</p>
                ${c.campo ? '' : '<label class="disenador-casilla"><input type="checkbox" class="form-check-input" data-numerar checked> Numerar los registros que ya hay</label>'}
                <button type="button" class="btn btn-sm btn-outline-secondary" data-con-codigo>Mostrar código y nombre</button>`}</fieldset>`;
    }

    panelColumnas(p) {
        const h = panelInicio.escapar, elegidas = this.columnasPestana(p), resto = p.posibles.map(c => c.campo).filter(c => !elegidas.includes(c));
        return `<fieldset class="mt-3"><legend>Columnas en esta pestaña</legend>${[...elegidas, ...resto].map((c, i) => `<div class="disenador-mover"><label class="disenador-casilla"><input type="checkbox" class="form-check-input" data-columna-pestana="${h(c)}" data-foco="col-${h(c)}"
                ${i < elegidas.length ? 'checked' : ''} ${elegidas.length === 1 && !i ? 'disabled' : ''}> ${h(this.nombreColumna(p, c))}</label>${i < elegidas.length ? [[-1, 'up', 'antes'], [1, 'down', 'después']].map(([paso, icono, nombre]) =>
                `<button type="button" class="btn btn-sm btn-outline-secondary" data-mover-columna="${h(c)}" data-paso="${paso}" data-foco="col${paso}-${h(c)}" ${elegidas[i + paso] === undefined ? 'disabled' : ''} aria-label="Mover ${h(this.nombreColumna(p, c))} ${nombre}"><i class="bi bi-arrow-${icono}"></i></button>`).join('') : ''}</div>`).join('')}
            ${p.columnas ? `<button type="button" class="btn btn-sm btn-outline-secondary mt-1" data-columnas-modulo>Usar las del módulo</button>` : ''}</fieldset>`;
    }

    /** Módulos con una lista que apunta a este y que todavía no tienen su pestaña. */
    dependientes() {
        const puestas = (JSON.parse(CONFIGURACION_SISTEMA.sistema.fichas || '{}')[this.modulo]?.pestanas || []).filter(p => p.modulo).map(p => `${p.modulo}|${p.por}`);
        return Object.entries(CONFIGURACION_SISTEMA.modulos).filter(([, m]) => m.disenable).flatMap(([codigo, m]) => (m.columnasFormulario || []).filter(c => c.type === 'select' && c.options?.modulo === this.modulo)
            .map(c => ({ valor: `${codigo}|${c.name}`, nombre: m.plural, campo: c.label }))).filter(x => !puestas.includes(x.valor));
    }

    panelNuevaPestana(lugar) {
        const h = panelInicio.escapar, otros = this.dependientes();
        lugar.innerHTML = `<button type="button" class="btn-close disenador-cerrar" data-cerrar aria-label="Cerrar"></button><h6>Agregar pestaña</h6>
            <label class="form-label" for="disenador-pestana-nueva">Nombre</label>
            <input id="disenador-pestana-nueva" class="form-control form-control-sm mb-2" maxlength="60" autocomplete="off" data-nueva-nombre>
            <label class="form-label" for="disenador-pestana-que">Qué contiene</label>
            <select id="disenador-pestana-que" class="form-select form-select-sm mb-2" data-nueva-que><option value="">Campos de este módulo</option>
                ${otros.map(o => `<option value="${h(o.valor)}">Registros de ${h(o.nombre)}${otros.filter(x => x.nombre === o.nombre).length > 1 ? `, por ${h(o.campo)}` : ''}</option>`).join('')}
                ${this.datos.creaModulos ? '<option value="+">Registros de un módulo nuevo</option>' : ''}</select>
            <div data-nueva-modulo hidden><label class="form-label" for="disenador-pestana-singular">Un registro se llama</label>
                <div class="input-group input-group-sm"><select class="form-select modulos-genero" aria-label="Un o una" data-nueva-genero><option value="M">Un</option><option value="F">Una</option></select>
                    <input id="disenador-pestana-singular" class="form-control" maxlength="60" autocomplete="off" data-nueva-singular></div>${window.modulos.paleta()}</div>
            <p class="disenador-pista mt-2" data-nueva-pista></p>
            <button type="button" class="btn btn-sm btn-primary" data-agregar-pestana><i class="bi bi-plus-lg me-1"></i>Agregar</button>`;
        this.explicarPestana(lugar);
        lugar.querySelector('[data-nueva-nombre]').focus();
    }

    explicarPestana(lugar) {
        const que = lugar.querySelector('[data-nueva-que]').value;
        lugar.querySelector('[data-nueva-modulo]').hidden = que !== '+';
        lugar.querySelector('[data-nueva-pista]').textContent = !que ? 'Se agrega al momento, vacía. Después se arrastran campos hasta ella o se agregan nuevos. Sin campos no se muestra.'
            : que === '+' ? 'Se crea un módulo que depende de este, con el campo que los une ya puesto. Lo ve solo el administrador hasta que se den permisos en Roles.'
            : 'Se agrega al momento, para los roles que pueden ver ese módulo.';
    }

    async agregarPestana(panel) {
        const v = s => panel.querySelector(s).value, que = v('[data-nueva-que]'), nombre = v('[data-nueva-nombre]'), [otro, por] = que.split('|');
        if (que !== '+') return this.cambiarBase({ accion: 'pestana_agregar', nombre, ...(que && { otro, por }) }, 'Pestaña agregada');
        await this.cambiarBase({ accion: 'pestana_crear', nombre, singular: v('[data-nueva-singular]'), genero: v('[data-nueva-genero]'), icono: panel.querySelector('[name=icono]:checked').value },
            'Módulo creado y agregado como pestaña. Sus campos se agregan en su diseño');
    }

    async quitarPestana(p) {
        const h = panelInicio.escapar;
        if (!await window.sistemaNotificaciones.confirmacion(`¿Quitar la pestaña ${h(p.nombre)}, para todos los roles? ${p.modulo ? `Los registros de ${h(CONFIGURACION_SISTEMA.modulos[p.modulo].plural)} no se borran.` : 'Sus campos vuelven a Registro.'}`)) return;
        await this.cambiarBase({ accion: 'pestana_quitar', clave: p.clave }, 'Pestaña quitada');
    }

    // ---------------------------------------------------------------- Agregar, eliminar y cambiar el tipo: se hace al momento en la base de datos

    /** Con una tabla de filas abierta, sus columnas. */
    deFabrica(clave) { return ((this.columnaFila && this.hija(this.elegido)) || this.datos.original).columnasFormulario.find(c => c.name === clave); }

    opcionesTipo(elegido, sin = []) {
        return Object.entries(DISENO_TIPOS).filter(([t]) => !sin.includes(t)).map(([t, nombre]) => `<option value="${t}" ${t === elegido ? 'selected' : ''}>${nombre}</option>`).join('');
    }

    /** Lo que pide cada clase de lista. */
    detalleTipo(tipo, textos = '') {
        const h = panelInicio.escapar;
        if (tipo === 'calculado') return this.escribirFormula(this.hermanos);
        if (tipo === 'filas') return `<label class="form-label" for="disenador-singular">Una fila se llama</label>
            <input id="disenador-singular" class="form-control form-control-sm mb-2" maxlength="60" autocomplete="off" placeholder="Contacto" data-singular>
            <label class="form-label" for="disenador-columnas">Columnas, una por línea</label>
            <textarea id="disenador-columnas" class="form-control form-control-sm" rows="4" placeholder="Nombre&#10;Teléfono" data-columnas></textarea>
            <p class="disenador-pista">Parten como texto. Al elegir la tabla se cambia el tipo de cada una.</p>`;
        if (tipo === 'select' && this.enCambio && !this.nuevo) return `<label class="form-label" for="disenador-opciones">Opciones, una por línea</label>
            <textarea id="disenador-opciones" class="form-control form-control-sm" rows="5" data-opciones>${h(textos)}</textarea>`;
        if (!['select', 'a_lista', 'varios'].includes(tipo)) return '';
        const modulos = Object.entries(CONFIGURACION_SISTEMA.modulos).filter(([, m]) => m.disenable).sort((a, b) => a[1].plural.localeCompare(b[1].plural));
        return `<label class="form-label" for="disenador-relacion">De dónde salen las opciones</label>
            <select id="disenador-relacion" class="form-select form-select-sm" data-relacion>${modulos.map(([codigo, m]) => `<option value="${h(codigo)}">${h(m.plural)}</option>`).join('')}<option value="">Crear una lista nueva</option></select>
            <div data-lista-nueva hidden><label class="form-label mt-2" for="disenador-lista">Nombre de la lista</label>
                <input id="disenador-lista" class="form-control form-control-sm mb-2" maxlength="60" autocomplete="off" data-lista>
                <label class="form-label" for="disenador-filas">Código y descripción, uno por línea</label>
                <textarea id="disenador-filas" class="form-control form-control-sm" rows="4" placeholder="P - Pequeño&#10;M - Mediano" data-filas></textarea>
                <p class="disenador-pista">Queda como un módulo más, en Listas del menú. También se puede llenar después.</p></div>`;
    }

    panelNuevo(lugar) {
        const h = panelInicio.escapar, n = this.nuevo, grupos = n.filas ? [] : this.grupos();
        lugar.innerHTML = `<button type="button" class="btn-close disenador-cerrar" data-cerrar aria-label="Cerrar"></button><h6>${n.filas ? `Agregar columna a ${h(this.campo(n.filas).nombre)}` : 'Agregar campo'}</h6>
            <label class="form-label" for="disenador-nuevo-nombre">Nombre</label>
            <input id="disenador-nuevo-nombre" class="form-control form-control-sm mb-2" maxlength="60" autocomplete="off" data-nuevo-nombre value="${h(n.nombre)}">
            <label class="form-label" for="disenador-nuevo-tipo">Tipo</label>
            <select id="disenador-nuevo-tipo" class="form-select form-select-sm mb-2" data-nuevo-tipo>${this.opcionesTipo(n.tipo, n.filas ? DISENO_SIN_COLUMNA : [])}${Object.entries({ ...DISENO_SOLO_NUEVOS, ...DISENO_EN_TABLA }).filter(([t]) => !n.filas || t === 'calculado').map(([t, nombre]) => `<option value="${t}">${nombre}</option>`).join('')}</select>
            <div data-detalle>${this.detalleTipo(n.tipo)}</div>
            ${grupos.length > 1 ? `<label class="form-label mt-2" for="disenador-nuevo-pestana">Pestaña</label>
                <select id="disenador-nuevo-pestana" class="form-select form-select-sm" data-nuevo-pestana>${grupos.map(g => `<option value="${h(g.clave)}" ${g.clave === this.pestana ? 'selected' : ''}>${h(g.nombre)}</option>`).join('')}</select>` : ''}
            ${n.filas ? '' : '<label class="disenador-casilla"><input type="checkbox" class="form-check-input" data-nuevo-listado checked> Mostrar en el listado</label>'}
            <p class="disenador-pista">Se agrega al momento en la base de datos, para todos los roles. Después se puede ordenar${n.filas ? '' : ', ocultar'} o dejar obligatori${n.filas ? 'a' : 'o'}.</p>
            <button type="button" class="btn btn-sm btn-primary" data-agregar><i class="bi bi-plus-lg me-1"></i>Agregar</button>`;
        lugar.querySelector('[data-nuevo-nombre]').focus();
    }

    /** Tipo del campo elegido y botón para eliminarlo. */
    panelTipo(c) {
        const o = this.deFabrica(c.clave), h = panelInicio.escapar;
        if (!this.datos.propia || !o) return '';
        const enTabla = ['relation-1n', 'relation-mm'].includes(o.type), calculado = !!o.options?.formula;
        const otro = o.options?.modulo, fijo = otro || !DISENO_TIPOS[o.type];
        const opciones = Array.isArray(o.options) ? o.options : [], retiradas = opciones.filter(x => x.inactiva);
        const tipo = calculado ? `${this.escribirFormula(this.hermanos, o)}<button type="button" class="btn btn-sm btn-outline-secondary" data-aplicar-formula>Aplicar</button><p class="disenador-pista">Lo calcula la base de datos, también en los registros que ya están.</p>`
            : fijo ? `<p class="mb-2">${o.type === 'relation-1n' ? 'Tabla de filas' : enTabla ? `Se marcan varios registros de ${h(CONFIGURACION_SISTEMA.modulos[otro]?.plural || otro)}` : otro ? `Lista con registros de ${h(CONFIGURACION_SISTEMA.modulos[otro]?.plural || otro)}` : o.type === 'file' ? 'Imagen' : 'Lo maneja el sistema'}</p>`
            : `<select class="form-select form-select-sm mb-2" aria-label="Tipo" data-tipo data-foco="tipo">${this.opcionesTipo(o.type, [...(o.type === 'select' ? [] : ['select']), ...(this.columnaFila ? DISENO_SIN_COLUMNA : [])])}${DISENO_A_LISTA.includes(o.type) ? '<option value="a_lista">Lista de otro módulo</option>' : ''}</select>
                <div data-detalle>${this.detalleTipo(o.type, opciones.filter(x => !x.inactiva).map(x => x.text).join('\n'))}</div>
                ${retiradas.length ? `<p class="disenador-pista">Ya no se ofrecen, pero hay registros que las tienen: ${h(retiradas.map(x => x.text).join(', '))}</p>` : ''}
                <button type="button" class="btn btn-sm btn-outline-secondary" data-cambiar-tipo disabled>${o.type === 'select' ? 'Cambiar la lista' : 'Cambiar el tipo'}</button>`;
        return `<fieldset class="disenador-base"><legend>${calculado ? 'Campo calculado' : 'Tipo'}</legend>${tipo}
            ${fijo ? '' : '<p class="disenador-pista">El tipo cambia al momento y para todos los roles. Si algún dato no se puede convertir, se avisa y no cambia nada.</p>'}</fieldset>
            ${this.usos ? `<div class="alert alert-warning p-2" role="status">No se puede eliminar porque está en uso:<ul class="mb-2 ps-3">${this.usos.map(u => `<li>${h(u)}</li>`).join('')}</ul>
                ${this.columnaFila ? '' : '<button type="button" class="btn btn-sm btn-outline-dark" data-ocultar>Ocultarlo</button>'}</div>`
            : '<button type="button" class="btn btn-sm btn-outline-danger" data-eliminar data-foco="eliminar"><i class="bi bi-trash me-1"></i>Eliminar</button>'}`;
    }

    /** Las columnas de una tabla de filas: al elegir una se cambia. */
    panelFilas(c) {
        const h = panelInicio.escapar, columnas = this.datos.propia && this.hija(c.clave)?.columnasFormulario;
        if (!columnas) return '';
        return `<fieldset class="disenador-base"><legend>Columnas de la tabla</legend>${columnas.map((x, i) => `<div class="disenador-mover">
                <button type="button" class="disenador-ficha disenador-columna" data-columna-fila="${h(x.name)}">${h(x.label)}${x.required ? ' *' : ''} <small>${h(x.options?.formula ? 'Calculado' : x.options?.modulo ? CONFIGURACION_SISTEMA.modulos[x.options.modulo]?.plural || 'Lista' : DISENO_TIPOS[x.type] || x.type)}</small></button>
                ${[[-1, 'up', 'antes'], [1, 'down', 'después']].map(([paso, icono, nombre]) => `<button type="button" class="btn btn-sm btn-outline-secondary" data-mover-fila="${h(x.name)}" data-paso="${paso}" ${columnas[i + paso] ? '' : 'disabled'} aria-label="Mover ${h(x.label)} ${nombre}"><i class="bi bi-arrow-${icono}"></i></button>`).join('')}</div>`).join('')}
            <button type="button" class="btn btn-sm btn-outline-primary mt-2" data-nueva-columna><i class="bi bi-plus-lg me-1"></i>Agregar columna</button>
            <p class="disenador-pista">Cambian al momento y para todos los roles.</p></fieldset>`;
    }

    panelColumnaFila(lugar, tabla) {
        const h = panelInicio.escapar, c = this.enCambio, o = this.deFabrica(c.clave);
        lugar.innerHTML = `<button type="button" class="btn btn-sm btn-outline-secondary mb-3" data-volver-tabla><i class="bi bi-arrow-left me-1"></i>${h(tabla.nombre)}</button>
            <label class="form-label" for="disenador-columna-nombre">Nombre de la columna</label>
            <input id="disenador-columna-nombre" class="form-control form-control-sm" maxlength="60" autocomplete="off" data-columna-nombre value="${h(c.nombre)}">
            ${o.type === 'checkbox' || o.options?.formula ? '' : `<label class="disenador-casilla"><input type="checkbox" class="form-check-input" data-columna-obligatoria ${o.required ? 'checked' : ''}> Obligatoria</label>`}
            <button type="button" class="btn btn-sm btn-outline-secondary mt-1" data-aplicar-columna>Aplicar</button>
            ${this.panelReglas(c)}${this.panelTipo(c)}`;
    }

    listaEscrita(panel) { return panel.querySelector('[data-opciones]')?.value.split('\n'); }

    async agregar(panel) {
        const v = s => panel.querySelector(s)?.value, origen = this.origenEscrito(panel);
        if (!origen) return;
        const filas = this.nuevo.filas, tipo = v('[data-nuevo-tipo]');
        await this.cambiarBase({ accion: 'agregar', ...(filas && { filas }), nombre: v('[data-nuevo-nombre]'), tipo, ...origen, ...(tipo === 'filas' && { singular: v('[data-singular]'), columnas: v('[data-columnas]').split('\n') }),
            ...(tipo === 'calculado' && this.formulaEscrita(panel)), pestana: v('[data-nuevo-pestana]'), enListado: !!panel.querySelector('[data-nuevo-listado]')?.checked }, filas ? 'Columna agregada' : 'Campo agregado');
    }

    /** De dónde salen las opciones: { relacion } o { lista: { nombre, filas } }. null si hay una línea mal escrita, que se avisa. */
    origenEscrito(panel) {
        const v = s => panel.querySelector(s)?.value, relacion = v('[data-relacion]');
        if (relacion !== '') return { relacion };
        // "P - Pequeño", o dos columnas pegadas desde Excel
        const filas = v('[data-filas]').split('\n').map(x => x.trim()).filter(Boolean).map(x => x.match(/^(.+?)(?:\t+|\s+-\s+)(.+)$/)?.slice(1) || x);
        const mala = filas.find(x => typeof x === 'string');
        if (!mala) return { lista: { nombre: v('[data-lista]'), filas } };
        mostrarNotificacion(`Falta el código o la descripción en: ${panelInicio.escapar(mala)}. Se escribe como P - Pequeño`, 'error');
        return null;
    }

    async pasarALista(panel, c) {
        const origen = this.origenEscrito(panel);
        if (origen) await this.cambiarBase({ accion: 'a_lista', clave: c.clave, ...origen }, 'El campo ahora es una lista');
    }

    /** Una lista nueva parte con los datos que ya tiene el campo, cada uno con un código que se puede cambiar. */
    async proponerFilas(panel, c) {
        const lugar = panel.querySelector('[data-filas]'), nombre = panel.querySelector('[data-lista]');
        if (lugar.value) return;
        nombre.value ||= c.nombre;
        try {
            const { valores } = await this.llamar('PATCH', { modulo: this.modulo, ...this.deFilas, accion: 'valores', clave: c.clave }), usados = new Set();
            if (!lugar.isConnected || lugar.value) return;
            lugar.value = valores.map(v => {
                const letras = v.normalize('NFD').replace(/[^a-z0-9]/gi, '').toUpperCase() || 'X';
                let codigo = letras.slice(0, 3);
                for (let n = 2; usados.has(codigo); n++) codigo = letras.slice(0, 3) + n;
                usados.add(codigo);
                return `${codigo} - ${v}`;
            }).join('\n');
        } catch (error) {
            mostrarNotificacion(panelInicio.escapar(error.message), 'error');
        }
    }

    async deshacer() {
        const h = panelInicio.escapar, { id, descripcion, usuario } = this.datos.deshacer;
        if (!await window.sistemaNotificaciones.confirmacion(`¿Deshacer el último cambio de este módulo? ${h(descripcion)}${usuario ? `, hecho por ${h(usuario)}` : ''}.`)) return;
        await this.cambiarBase({ accion: 'deshacer', id }, `Deshecho: ${descripcion}`);
    }

    async eliminar(c) {
        const h = panelInicio.escapar;
        this.contenedor.inert = true;
        try {
            const { usos } = await this.llamar('PATCH', { modulo: this.modulo, ...this.deFilas, accion: 'usos', clave: c.clave });
            this.usos = usos.length ? usos : null;
        } catch (error) {
            mostrarNotificacion(h(error.message), 'error');
            return;
        } finally {
            this.contenedor.inert = false;
        }
        if (this.usos) return this.panel();
        if (!await window.sistemaNotificaciones.confirmacion(`¿Eliminar ${this.columnaFila ? 'la columna' : 'el campo'} ${h(c.nombre)}? No tiene datos y nada lo usa. Se borra de la base de datos y no se puede recuperar.`)) return;
        await this.cambiarBase({ accion: 'eliminar', clave: c.clave }, this.columnaFila ? 'Columna eliminada' : 'Campo eliminado');
    }

    /** Lo que se le pide al servidor es para una columna de la tabla de filas abierta. */
    get deFilas() { return this.columnaFila ? { filas: this.elegido } : {}; }

    /** Lo que la persona estaba diseñando sin guardar se mantiene. */
    async cambiarBase(datos, mensaje) {
        const sinGuardar = this.sinGuardar();
        this.contenedor.inert = true;
        try {
            const nuevos = await this.llamar('PATCH', { modulo: this.modulo, ...(!['deshacer', 'pestana_mover'].includes(datos.accion) && this.deFilas), ...datos }), previa = this.pantalla;
            if (nuevos.antes && nuevos.clave) { // el campo pasó a llamarse de otra forma en la base
                const c = previa.campos.find(x => x.clave === nuevos.antes), col = previa.columnas.find(x => x.de === nuevos.antes);
                if (c) c.clave = nuevos.clave;
                if (col) Object.assign(col, { de: nuevos.clave, campo: nuevos.pantallas[this.destino].columnas.find(x => x.de === nuevos.clave)?.campo });
            }
            this.recibir(nuevos);
            this.mostrar(this.destino);
            if (sinGuardar) {
                for (const [lista, llave, propio] of [['campos', 'clave', ['nombre', 'estado', 'ancho', 'fila']], ['columnas', 'campo', ['visible']], ['pestanas', 'clave', ['nombre', 'visible', 'columnas']]]) {
                    const quedan = new Map(this.pantalla[lista].map(x => [x[llave], x]));
                    const antes = previa[lista].filter(x => quedan.has(x[llave])).map(x => ({ ...quedan.get(x[llave]), ...Object.fromEntries(propio.map(k => [k, x[k]])) }));
                    this.pantalla[lista] = [...antes, ...this.pantalla[lista].filter(x => !antes.some(y => y[llave] === x[llave]))];
                }
            }
            const suya = nuevos.clave && this.grupos().find(g => g.campos.some(c => c.clave === nuevos.clave));
            if (suya && this.pestana !== 'Listado') this.pestana = suya.clave;
            if (nuevos.pestana) this.pestana = nuevos.pestana;
            this.elegir(nuevos.clave || null);
            if (nuevos.columna && this.hija(nuevos.clave)) this.abrirColumna(datos.paso ? null : nuevos.columna);
            mostrarNotificacion(panelInicio.escapar([mensaje, datos.lista && 'La lista nueva aparece en el menú al recargar la página', nuevos.aviso].filter(Boolean).join('. ')), 'success');
            if (nuevos.sinLista?.length) mostrarNotificacion(`A ${panelInicio.escapar(nuevos.sinLista.join(', '))} esta lista le saldrá vacía: falta Ver en ${panelInicio.escapar(nuevos.lista.modulo.plural)}, en la pantalla Roles`, 'warning', { duracion: 12000 });
        } catch (error) {
            mostrarNotificacion(panelInicio.escapar(error.message), 'error', { duracion: 12000 });
        } finally {
            this.contenedor.inert = false;
        }
    }

    // ---------------------------------------------------------------- Cambiar

    elegir(clave) {
        const otro = clave !== this.elegido;
        this.nuevo = this.columnaFila = null;
        if (otro) this.usos = null;
        this.elegido = clave;
        this.lienzo();
        this.panel();
        // En el teléfono el panel tapa la mitad de abajo
        if (otro && clave && window.innerWidth < 992) this.contenedor.querySelector('.disenador-lienzo .disenador-elegido')?.scrollIntoView({ block: 'start' });
    }

    actualizar() { this.elegir(this.elegido); }

    /** Una columna de la tabla de filas elegida; null vuelve a la tabla. */
    abrirColumna(clave) {
        this.columnaFila = clave;
        this.usos = null;
        this.panel();
    }

    /** Cambia el estado, o avisa por qué no se puede. */
    ponerEstado(clave, estado) {
        const motivo = this.impedido(clave, estado), c = this.campo(clave);
        if (motivo) {
            mostrarNotificacion(`${panelInicio.escapar(c.nombre)}: ${panelInicio.escapar(motivo)}`, 'warning');
            return false;
        }
        c.estado = estado;
        return true;
    }

    /** Al volver a la pantalla queda como venía de fábrica. */
    mostrarCampo(clave) {
        const o = this.datos.original.columnasFormulario.find(c => c.name === clave);
        return this.ponerEstado(clave, !o ? 'opcional' : o.type === 'solo_lectura' ? 'lectura' : o.required ? 'obligatorio' : 'opcional');
    }

    /** Deja un elemento antes o después de otro. */
    ubicar(lista, llave, clave, otra, despues) {
        if (clave === otra) return;
        const [x] = lista.splice(lista.findIndex(e => e[llave] === clave), 1);
        lista.splice(lista.findIndex(e => e[llave] === otra) + (despues ? 1 : 0), 0, x);
    }

    conectarPanel(panel) {
        // El tipo y las opciones no son parte del diseño que se guarda: tienen su propio botón
        const revisarTipo = () => {
            const boton = panel.querySelector('[data-cambiar-tipo]'), o = boton && this.deFabrica(this.enCambio.clave);
            if (!o) return;
            const tipo = panel.querySelector('[data-tipo]').value, limpia = l => JSON.stringify(l.map(x => x.trim()).filter(Boolean));
            boton.textContent = tipo === 'a_lista' ? 'Pasar a lista' : o.type === 'select' && tipo === 'select' ? 'Cambiar la lista' : 'Cambiar el tipo';
            boton.disabled = tipo === o.type && (tipo !== 'select' || limpia(this.listaEscrita(panel)) === limpia(o.options.filter(x => !x.inactiva).map(x => x.text)));
        };
        panel.addEventListener('input', e => {
            if (e.target.dataset.nuevoNombre !== undefined) this.nuevo.nombre = e.target.value;
            if (this.nuevo?.esPestana) return;
            if (e.target.dataset.opciones !== undefined) revisarTipo();
            if (e.target.dataset.pestanaNombre !== undefined) {
                this.pestanaAbierta.nombre = e.target.value;
                return this.lienzo();
            }
            const c = this.campo(this.elegido);
            if (e.target.dataset.nombre === undefined) return;
            c.nombre = e.target.value;
            this.lienzo(); // el panel no, para no perder lo que se está escribiendo
        });
        panel.addEventListener('change', e => {
            const c = this.enCambio, t = e.target;
            if (this.nuevo?.esCopia) return;
            if (this.nuevo?.esPestana) return t.dataset.nuevaQue !== undefined && this.explicarPestana(panel);
            if (t.dataset.campoPestana !== undefined) return this.cambiarBase({ accion: 'pestana_mover', clave: c.clave, pestana: t.value }, 'Campo cambiado de pestaña');
            if (t.dataset.columnaPestana !== undefined) {
                const p = this.pestanaAbierta, antes = this.columnasPestana(p);
                p.columnas = t.checked ? [...antes, t.dataset.columnaPestana] : antes.filter(x => x !== t.dataset.columnaPestana);
                return this.actualizar();
            }
            if (t.dataset.nuevoTipo !== undefined || t.dataset.tipo !== undefined) {
                panel.querySelector('[data-detalle]').innerHTML = this.detalleTipo(t.value, c && this.deFabrica(c.clave).type === 'select' ? this.deFabrica(c.clave).options.filter(x => !x.inactiva).map(x => x.text).join('\n') : '');
                return revisarTipo();
            }
            if (t.dataset.relacion !== undefined) {
                panel.querySelector('[data-lista-nueva]').hidden = t.value !== '';
                if (t.value === '' && c && !this.nuevo) this.proponerFilas(panel, c);
            }
            if (t.dataset.pestanaVisible !== undefined) this.pestanaAbierta.visible = t.checked;
            else if (t.name === 'disenador-estado') this.ponerEstado(c.clave, t.value);
            else if (t.dataset.fila !== undefined) c.fila = t.checked;
            else if (t.dataset.visible !== undefined) this.columnaDe(c.clave).visible = t.checked;
            else return;
            this.actualizar();
        });
        panel.addEventListener('click', e => {
            const b = e.target.closest('button'), c = this.enCambio;
            if (!b) return;
            if (b.dataset.columnaFila) return this.abrirColumna(b.dataset.columnaFila);
            if (b.dataset.insertar) {
                const t = panel.querySelector('[data-formula-texto]'), antes = t.value.slice(0, t.selectionStart);
                t.setRangeText(`${antes && !/[\s(]$/.test(antes) ? ' ' : ''}[${b.dataset.insertar}]`, t.selectionStart, t.selectionEnd, 'end');
                return t.focus();
            }
            if (b.dataset.aplicarFormula !== undefined) return this.cambiarBase({ accion: 'formula', clave: c.clave, ...this.formulaEscrita(panel) }, 'Fórmula aplicada');
            if (b.dataset.copiarDe !== undefined) return this.copiar(panel.querySelector('[data-copia]').value);
            if (b.dataset.volverTabla !== undefined) return this.abrirColumna(null);
            if (b.dataset.moverFila) return this.cambiarBase({ accion: 'columna', filas: this.elegido, clave: b.dataset.moverFila, paso: Number(b.dataset.paso) }, 'Orden cambiado');
            if (b.dataset.aplicarColumna !== undefined) return this.cambiarBase({ accion: 'columna', clave: c.clave, nombre: panel.querySelector('[data-columna-nombre]').value, obligatorio: !!panel.querySelector('[data-columna-obligatoria]')?.checked }, 'Columna cambiada');
            if (b.dataset.nuevaColumna !== undefined) {
                this.nuevo = { nombre: '', tipo: 'text', filas: this.elegido };
                return this.panel();
            }
            if (b.dataset.cerrar !== undefined && this.nuevo?.filas) return this.elegir(this.elegido);
            if (b.dataset.cerrar !== undefined) return this.elegir(null);
            if (b.dataset.agregarPestana !== undefined) return this.agregarPestana(panel);
            if (b.dataset.quitarPestana !== undefined) return this.quitarPestana(this.pestanaAbierta);
            if (b.dataset.columnasModulo !== undefined) this.pestanaAbierta.columnas = null;
            if (b.dataset.moverColumna) {
                const orden = this.columnasPestana(this.pestanaAbierta), paso = Number(b.dataset.paso);
                this.ubicarColumna(b.dataset.moverColumna, orden[orden.indexOf(b.dataset.moverColumna) + paso], paso > 0);
            }
            if (b.dataset.columnasModulo !== undefined || b.dataset.moverColumna) return this.actualizar();
            if (b.dataset.moverPestana) {
                const orden = this.pestanas().slice(1).map(x => x.clave), paso = Number(b.dataset.moverPestana);
                this.ubicar(this.pantalla.pestanas, 'clave', this.pestana, orden[orden.indexOf(this.pestana) + paso], paso > 0);
                return this.actualizar();
            }
            if (b.dataset.agregar !== undefined) return this.agregar(panel);
            if (b.dataset.eliminar !== undefined) return this.eliminar(c);
            if (b.dataset.conCodigo !== undefined) return this.cambiarBase({ accion: 'codigo', activo: true, numerar: !!panel.querySelector('[data-numerar]')?.checked }, 'Listo. En los demás módulos se ven con su código');
            if (b.dataset.aplicarReglas !== undefined) return this.aplicarReglas(panel, c);
            if (b.dataset.encabezado !== undefined) return this.cambiarBase({ accion: 'encabezado', titulo: panel.querySelector('[data-titulo]').value,
                resumen: [...panel.querySelectorAll('[data-resumen]:checked')].map(x => x.dataset.resumen) }, 'Encabezado aplicado');
            if (b.dataset.sinCodigo !== undefined) return this.cambiarBase({ accion: 'codigo', activo: false }, 'Listo. En los demás módulos se ven solo por su nombre');
            if (b.dataset.cambiarTipo !== undefined && panel.querySelector('[data-tipo]').value === 'a_lista') return this.pasarALista(panel, c);
            if (b.dataset.cambiarTipo !== undefined) return this.cambiarBase({ accion: 'tipo', clave: c.clave, tipo: panel.querySelector('[data-tipo]').value, opciones: this.listaEscrita(panel) }, 'Tipo cambiado');
            if (b.dataset.ocultar !== undefined) {
                if (this.ponerEstado(c.clave, 'oculto')) {
                    if (this.columnaDe(c.clave)) this.columnaDe(c.clave).visible = false;
                    this.usos = null;
                    mostrarNotificacion('El campo quedó fuera del formulario y del listado. Falta guardar', 'info');
                }
                return this.actualizar();
            }
            if (b.dataset.ancho) c.ancho = Number(b.dataset.ancho);
            if (b.dataset.mover) {
                const enFormulario = b.dataset.mover === 'formulario', paso = Number(b.dataset.paso);
                const lista = enFormulario ? this.grupos().find(g => g.campos.includes(c)).campos.filter(x => this.enFormulario(x)).map(x => x.clave) : this.pantalla.columnas.filter(x => this.enListado(x)).map(x => x.campo);
                const clave = enFormulario ? c.clave : this.columnaDe(c.clave).campo;
                this.ubicar(enFormulario ? this.pantalla.campos : this.pantalla.columnas, enFormulario ? 'clave' : 'campo', clave, lista[lista.indexOf(clave) + paso], paso > 0);
            }
            this.actualizar();
        });
    }

    conectarLienzo(lienzo) {
        this.arrastrable(lienzo, 'dePestana', (campo, otra, despues) => {
            this.ubicarColumna(campo, otra, despues);
            this.actualizar();
        });
        const pieza = e => e.target.closest?.('[data-clave], [data-columna]');
        const elegir = e => {
            const p = pieza(e);
            if (p) this.elegir(p.dataset.clave || this.pantalla.columnas.find(c => c.campo === p.dataset.columna).de);
        };
        lienzo.addEventListener('click', e => {
            const otro = e.target.closest('[data-disenar]');
            if (otro) return this.disenarOtro(otro.dataset.disenar);
            if (e.target.closest('[data-nuevo]')) this.pedirCampo(); else elegir(e);
        });
        lienzo.addEventListener('keydown', e => {
            if (!['Enter', ' '].includes(e.key) || e.target.tagName === 'BUTTON' || !pieza(e)) return;
            e.preventDefault();
            elegir(e);
        });
        let arrastrada = null;
        const limpiar = () => lienzo.querySelectorAll('.disenador-antes, .disenador-despues, .disenador-recibe').forEach(x => x.classList.remove('disenador-antes', 'disenador-despues', 'disenador-recibe'));
        lienzo.addEventListener('dragstart', e => {
            const p = pieza(e);
            if (!p) return;
            arrastrada = { ...p.dataset };
            this.campoArrastrado = p.dataset.clave || null;
            e.dataTransfer.effectAllowed = 'move';
            e.dataTransfer.setData('text/plain', ''); // Firefox lo necesita para empezar a arrastrar
        });
        lienzo.addEventListener('dragend', () => { arrastrada = this.campoArrastrado = null; limpiar(); });
        lienzo.addEventListener('dragover', e => {
            if (!arrastrada) return;
            limpiar();
            const d = this.destinoDe(e, arrastrada);
            if (!d) return;
            e.preventDefault();
            (d.sobre || d.zona).classList.add(d.sobre ? (d.despues ? 'disenador-despues' : 'disenador-antes') : 'disenador-recibe');
        });
        lienzo.addEventListener('drop', e => {
            const d = this.destinoDe(e, arrastrada), a = arrastrada;
            if (!a) return;
            limpiar();
            arrastrada = null;
            if (!d) return;
            e.preventDefault();
            this.soltar(a, d);
        });
    }

    /** Ordena las columnas de la pestaña abierta. */
    ubicarColumna(campo, otra, despues) {
        const p = this.pestanaAbierta, lista = this.columnasPestana(p).map(campo => ({ campo }));
        this.ubicar(lista, 'campo', campo, otra, despues);
        p.columnas = lista.map(x => x.campo);
    }

    get pestanaAbierta() { return this.pantalla.pestanas.find(p => p.clave === this.pestana); }

    async disenarOtro(modulo) {
        if (!await this.puedeSalir()) return;
        cargarModuloMenu(modulo);
        this.abrir(modulo);
    }

    /** Ordenar arrastrando dentro de una fila de botones o encabezados. */
    arrastrable(lugar, llave, alSoltar) {
        let arrastrada = null;
        const pieza = e => e.target.closest?.(`[data-${llave.replace(/[A-Z]/g, x => '-' + x.toLowerCase())}]`);
        const limpiar = () => lugar.querySelectorAll('.disenador-antes, .disenador-despues').forEach(x => x.classList.remove('disenador-antes', 'disenador-despues'));
        const destino = e => {
            const sobre = arrastrada && pieza(e);
            if (!sobre || sobre.dataset[llave] === arrastrada) return null;
            const r = sobre.getBoundingClientRect();
            return { sobre, despues: sobre.dataset[llave] === 'Listado' || e.clientX > r.left + r.width / 2 };
        };
        lugar.addEventListener('dragstart', e => {
            const p = pieza(e);
            if (!p) return;
            arrastrada = p.dataset[llave];
            e.dataTransfer.effectAllowed = 'move';
            e.dataTransfer.setData('text/plain', '');
        });
        lugar.addEventListener('dragend', () => { arrastrada = null; limpiar(); });
        lugar.addEventListener('dragover', e => {
            if (!arrastrada) return;
            limpiar();
            const d = destino(e);
            if (!d) return;
            e.preventDefault();
            d.sobre.classList.add(d.despues ? 'disenador-despues' : 'disenador-antes');
        });
        lugar.addEventListener('drop', e => {
            const d = destino(e), clave = arrastrada;
            if (!clave) return;
            limpiar();
            arrastrada = null;
            if (!d) return;
            e.preventDefault();
            alSoltar(clave, d.sobre.dataset[llave], d.despues);
        });
    }

    /** Las pestañas se arrastran para ordenarlas, y reciben campos. Listado queda siempre primero. */
    conectarPestanas(barra) {
        this.arrastrable(barra, 'ir', (clave, otra, despues) => {
            const lista = this.pantalla.pestanas;
            if (otra !== 'Listado') this.ubicar(lista, 'clave', clave, otra, despues);
            else lista.unshift(...lista.splice(lista.findIndex(p => p.clave === clave), 1));
            this.nuevo = null;
            this.irA(clave);
        });
        const recibe = e => {
            const b = this.campoArrastrado && e.target.closest?.('[data-ir]'), g = b && this.grupos().find(x => x.clave === b.dataset.ir);
            return g && !g.campos.some(c => c.clave === this.campoArrastrado) ? b : null;
        };
        const limpiar = () => barra.querySelectorAll('.disenador-recibe').forEach(x => x.classList.remove('disenador-recibe'));
        barra.addEventListener('dragover', e => {
            limpiar();
            const b = recibe(e);
            if (!b) return;
            e.preventDefault();
            b.classList.add('disenador-recibe');
        });
        barra.addEventListener('dragleave', limpiar);
        barra.addEventListener('drop', e => {
            const b = recibe(e), clave = this.campoArrastrado;
            limpiar();
            if (!b) return;
            e.preventDefault();
            this.cambiarBase({ accion: 'pestana_mover', clave, pestana: b.dataset.ir }, 'Campo cambiado de pestaña');
        });
    }

    pedirCampo() {
        this.elegir(null);
        this.nuevo = { nombre: '', tipo: 'text' };
        this.panel();
    }

    /** Un módulo recién creado se abre en Registro, listo para agregar su primer campo. */
    async empezar(modulo) {
        cargarModuloMenu(modulo);
        await this.abrir(modulo);
        if (!this.contenedor.isConnected || !this.datos || this.modulo !== modulo) return;
        this.guardado = true;
        this.irA('Registro');
        this.pedirCampo();
    }

    /** Dónde quedaría lo que se arrastra: { zona, sobre, despues }, o null si ahí no va. */
    destinoDe(e, a) {
        const zona = a && e.target.closest?.('[data-zona]');
        if (!zona || !zona.dataset.zona.endsWith(a.clave ? 'formulario' : 'listado')) return null;
        if (zona.dataset.zona.startsWith('fuera')) return { zona };
        const sobre = e.target.closest(a.clave ? '.disenador-campo' : 'th[data-columna]');
        if (a.clave && sobre) {
            // Cada pestaña ordena sus campos; a otra pestaña se pasan soltándolos sobre ella (conectarPestanas)
            const grupo = this.grupos().find(g => g.campos.some(c => c.clave === a.clave));
            if (!grupo.campos.some(c => c.clave === sobre.dataset.clave)) return null;
        }
        if (!sobre) return { zona };
        const r = sobre.getBoundingClientRect(), completo = a.clave && this.campo(sobre.dataset.clave).ancho === 1;
        return { zona, sobre, despues: completo ? e.clientY > r.top + r.height / 2 : e.clientX > r.left + r.width / 2 };
    }

    soltar({ clave, columna }, { zona, sobre, despues }) {
        const fuera = zona.dataset.zona.startsWith('fuera');
        if (clave) {
            const c = this.campo(clave), dentro = this.enFormulario(c);
            if (fuera ? dentro && !this.ponerEstado(clave, 'oculto') : !dentro && !this.mostrarCampo(clave)) return;
            if (sobre) this.ubicar(this.pantalla.campos, 'clave', clave, sobre.dataset.clave, despues);
            return this.elegir(clave);
        }
        const col = this.pantalla.columnas.find(c => c.campo === columna);
        if (fuera) col.visible = false;
        else {
            if (this.campo(col.de).estado === 'no_disponible' && !this.mostrarCampo(col.de)) return;
            col.visible = true;
        }
        if (sobre) this.ubicar(this.pantalla.columnas, 'campo', columna, sobre.dataset.columna, despues);
        this.elegir(col.de);
    }

    // ---------------------------------------------------------------- Vista previa y guardar

    envio() { return { modulo: this.modulo, rol: this.rol, version: this.datos.version, campos: this.pantalla.campos, columnas: this.pantalla.columnas, pestanas: this.pantalla.pestanas }; }

    /** Cambia entre diseñar y ver cómo queda, en la misma pestaña. El servidor aplica el diseño sin guardarlo, así se ve lo mismo que verá la persona. */
    async previa() {
        if (this.vista) this.vista = null;
        else {
            this.contenedor.inert = true;
            try {
                [this.vista, this.filas] = await Promise.all([this.llamar('POST', this.envio()), this.ejemplos(this.modulo)]);
            } catch (error) {
                return mostrarNotificacion(panelInicio.escapar(error.message), 'error');
            } finally {
                this.contenedor.inert = false;
            }
        }
        this.lienzo();
        this.contenedor.querySelector('[data-previa]').focus();
    }

    async guardar() {
        await this.enviar(() => this.llamar('PUT', this.envio()), 'Diseño guardado. Quienes ya están en el sistema lo verán al recargar la página.');
    }

    async original() {
        const pregunta = this.rol === null ? '¿Volver al original, también con los nombres? Se conserva lo que cada rol tiene propio.'
            : `¿Quitar lo que ${panelInicio.escapar(this.nombreDestino)} tiene propio? Quedará con el diseño de todos.`;
        if (!await window.sistemaNotificaciones.confirmacion(pregunta)) return;
        await this.enviar(() => this.llamar('DELETE', { modulo: this.modulo, rol: this.rol ?? '', version: this.datos.version }), 'La pantalla volvió al original');
    }

    /** La propia persona lo ve sin recargar. */
    recibir(datos) {
        this.datos = datos;
        this.guardado = true;
        CONFIGURACION_SISTEMA.modulos[this.modulo] = { ...datos.vigente, disenable: true, generico: CONFIGURACION_SISTEMA.modulos[this.modulo]?.generico };
        for (const [codigo, m] of Object.entries(datos.hijas || {})) CONFIGURACION_SISTEMA.modulos[codigo] = m;
        if (datos.lista) CONFIGURACION_SISTEMA.modulos[datos.lista.codigo] = { ...datos.lista.modulo, disenable: true, generico: !(datos.lista.codigo in CONFIGURACION_SISTEMA.modulos) || CONFIGURACION_SISTEMA.modulos[datos.lista.codigo].generico };
        if (datos.quitado) delete CONFIGURACION_SISTEMA.modulos[datos.quitado];
        if (datos.mostrar !== undefined) { // cómo ven los demás módulos a los registros de este
            for (const m of Object.values(CONFIGURACION_SISTEMA.modulos)) for (const c of m.columnasFormulario || []) if (c.options?.modulo === this.modulo) c.options.mostrar = datos.mostrar || undefined;
        }
        if (datos.fichas) CONFIGURACION_SISTEMA.sistema.fichas = datos.fichas;
        if (datos.menu) window.modulos.recibir({ menu: datos.menu });
        if (window.ficha) window.ficha.definiciones = {};
    }

    async enviar(accion, mensaje) {
        this.contenedor.inert = true; // lo que se cambie mientras guarda se perdería
        try {
            this.recibir(await accion());
            const elegido = this.elegido;
            this.mostrar(this.destino);
            if (elegido) this.elegir(elegido);
            mostrarNotificacion(mensaje, 'success');
        } catch (error) {
            mostrarNotificacion(panelInicio.escapar(error.message), 'error');
        } finally {
            this.contenedor.inert = false;
        }
    }
}

window.disenador = new Disenador();
