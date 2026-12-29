// superadmin.js - Pantalla del superadmin (superadmin.html): crear y administrar tenants y sus usuarios ADMIN. Los datos llegan de api/superadmin.php.
// Es una página aparte: no carga la configuración de ningún tenant ni usa sus sesiones.

const h = t => String(t ?? '').replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' })[c]);

class SuperadminPantalla {
    constructor(lugar) {
        this.lugar = lugar;
        this.clave = 'superadmin_token';
        this.token ? this.abrir() : this.pedirIngreso();
    }

    get token() { return sessionStorage.getItem(this.clave); }

    /** Si datos es un trozo de archivo, accion son los parámetros de la dirección. */
    async llamar(accion = null, datos = {}) {
        let respuesta, r;
        try {
            respuesta = await fetch('api/superadmin.php' + (datos instanceof Blob ? '?' + accion : ''), {
                method: accion ? 'POST' : 'GET', headers: { 'Content-Type': datos instanceof Blob ? 'application/octet-stream' : 'application/json', ...(this.token && { 'X-Superadmin-Token': this.token }) },
                body: datos instanceof Blob ? datos : accion && JSON.stringify({ accion, ...datos })
            });
            r = await respuesta.json();
        } catch {
            throw new Error('No se pudo conectar. Hay que intentar de nuevo');
        }
        if (respuesta.status === 401 && accion !== 'ingresar') {
            sessionStorage.removeItem(this.clave);
            this.cerrarVentana();
            this.pedirIngreso('La sesión venció. Hay que ingresar de nuevo.');
        }
        if (!r.success) throw new Error(r.message);
        return r.data;
    }

    pedirIngreso(mensaje = '') {
        this.lugar.innerHTML = `<div class="login-page"><div class="login-card">
            <div class="login-header"><i class="bi bi-buildings"></i><h3>Administración de tenants</h3></div>
            <div class="login-body"><form>
                <div class="login-form-group"><label class="login-form-label" for="super-usuario"><i class="bi bi-person"></i>Usuario</label>
                    <input class="login-input" id="super-usuario" name="username" autocomplete="username" required maxlength="50"></div>
                <div class="login-form-group"><label class="login-form-label" for="super-clave"><i class="bi bi-lock"></i>Contraseña</label>
                    <input class="login-input" id="super-clave" name="password" type="password" autocomplete="current-password" required></div>
                <div class="login-error ${mensaje ? '' : 'd-none'}" role="alert">${h(mensaje)}</div>
                <button class="login-btn"><i class="bi bi-box-arrow-in-right"></i> Ingresar</button>
            </form></div></div></div>`;
        const form = this.lugar.querySelector('form'), error = form.querySelector('.login-error'), boton = form.querySelector('button');
        form.elements.username.focus();
        form.onsubmit = async e => {
            e.preventDefault();
            boton.disabled = true;
            try {
                sessionStorage.setItem(this.clave, (await this.llamar('ingresar', Object.fromEntries(new FormData(form)))).token);
                this.abrir();
            } catch (x) {
                error.textContent = x.message;
                error.classList.remove('d-none');
                boton.disabled = false;
            }
        };
    }

    async abrir(aviso = '') {
        try {
            this.datos = await this.llamar();
            this.dibujar(aviso);
        } catch (error) {
            if (!this.token) return; // ya se pidió ingresar
            this.fallo(error, () => this.abrir());
        }
    }

    fallo(error, reintentar) {
        this.lugar.innerHTML = `<div class="alert alert-warning m-3">${h(error.message)} <button type="button" class="btn btn-sm btn-outline-dark ms-2">Reintentar</button></div>`;
        this.lugar.querySelector('button').onclick = reintentar;
    }

    dibujar(aviso) {
        const { yo, tenants } = this.datos;
        const estado = (activo, si, no) => `<span class="badge text-bg-${activo ? 'success' : 'secondary'}">${activo ? si : no}</span>`;
        const fecha = f => f ? `último ingreso ${new Date(f.replace(' ', 'T').replace(/([+-]\d\d)$/, '$1:00')).toLocaleDateString('es-CL')}` : 'sin ingresos recientes';
        const admin = (t, u) => `<li><div><strong>${h(u.username)}</strong> ${u.activo ? '' : estado(false, '', 'Inactivo')}
                <div class="small text-muted">${h([`${u.nombre} ${u.apellido}`.trim(), u.email, fecha(u.ingreso)].filter(Boolean).join(', '))}</div></div>
            <button type="button" class="btn btn-sm btn-outline-secondary" data-admin="${u.id}" data-tenant="${h(t.codigo)}" aria-label="Editar ${h(u.username)} de ${h(t.nombre)}"><i class="bi bi-pencil"></i></button></li>`;
        this.lugar.innerHTML = `<header class="super-barra"><h1><i class="bi bi-buildings me-2"></i>Tenants</h1>
                <button type="button" class="btn btn-primary btn-sm" data-nuevo><i class="bi bi-plus-lg me-1"></i>Nuevo tenant</button>
                <div class="dropdown"><button type="button" class="btn btn-sm btn-outline-secondary dropdown-toggle" data-bs-toggle="dropdown" aria-expanded="false"><i class="bi bi-person-circle me-1"></i>${h(yo)}</button>
                    <ul class="dropdown-menu dropdown-menu-end"><li><button type="button" class="dropdown-item" data-tokens>Acceso por API</button></li><li><button type="button" class="dropdown-item" data-clave>Cambiar contraseña</button></li><li><button type="button" class="dropdown-item" data-salir>Salir</button></li></ul></div></header>
            <main class="super-lista"><div role="status">${aviso ? `<div class="alert alert-success">${aviso}</div>` : ''}</div>
                ${tenants.map(t => `<section class="super-tenant" data-codigo="${h(t.codigo)}">
                    <div class="super-titulo"><div><h2>${h(t.nombre)} ${estado(t.activo, 'Activo', 'Inactivo')}</h2><div class="small text-muted">Código ${h(t.codigo)}, base de datos ${h(t.base)}</div></div>
                        <div class="super-botones">${t.activo ? `<a class="btn btn-sm btn-outline-secondary" href="index.html?tenant=${encodeURIComponent(t.codigo)}" target="_blank" rel="noopener">Abrir su ingreso</a>` : ''}
                            <button type="button" class="btn btn-sm btn-outline-secondary" data-editar="${h(t.codigo)}">Editar</button></div></div>
                    <h3>Usuarios ADMIN</h3>
                    <ul>${t.admins.map(u => admin(t, u)).join('') || '<li class="text-muted">No tiene</li>'}</ul>
                    <button type="button" class="btn btn-sm btn-link px-0" data-agregar="${h(t.codigo)}"><i class="bi bi-person-plus me-1"></i>Agregar un ADMIN</button>
                </section>`).join('')}</main>`;
        const tenant = c => tenants.find(t => t.codigo === c);
        this.lugar.onclick = e => {
            const b = e.target.closest('button');
            if (!b) return;
            if ('nuevo' in b.dataset) this.crearTenant();
            else if ('tokens' in b.dataset) this.verTokens();
            else if ('clave' in b.dataset) this.cambiarClave();
            else if ('salir' in b.dataset) this.salir();
            else if (b.dataset.editar) this.editarTenant(tenant(b.dataset.editar));
            else if (b.dataset.agregar) this.editarAdmin(tenant(b.dataset.agregar));
            else if (b.dataset.admin) this.editarAdmin(tenant(b.dataset.tenant), tenant(b.dataset.tenant).admins.find(u => u.id === +b.dataset.admin));
        };
    }

    async salir() {
        await this.llamar('salir').catch(() => {});
        sessionStorage.removeItem(this.clave);
        this.pedirIngreso();
    }

    // ---- Ventanas

    campo(nombre, etiqueta, valor = '', { tipo = 'text', largo = 100, pista = '', opcional = false, mas = '' } = {}) {
        return `<div class="mb-3"><label class="form-label" for="super-${nombre}">${etiqueta}${opcional ? ' <span class="text-muted">(opcional)</span>' : ''}</label>
            <input class="form-control" id="super-${nombre}" name="${nombre}" type="${tipo}" maxlength="${largo}" value="${h(valor)}" ${opcional ? '' : 'required'} autocomplete="${tipo === 'password' ? 'new-password' : 'off'}"
                ${pista ? `aria-describedby="super-${nombre}-pista"` : ''} ${mas}>${pista ? `<div class="form-text" id="super-${nombre}-pista">${pista}</div>` : ''}</div>`;
    }

    interruptor(activo, etiqueta, pista = '') {
        return `<div class="form-check form-switch"><input class="form-check-input" type="checkbox" role="switch" id="super-activo" name="activo" ${activo ? 'checked' : ''}><label class="form-check-label" for="super-activo">${etiqueta}</label></div>
            ${pista ? `<div class="form-text">${pista}</div>` : ''}`;
    }

    persona(u = {}, conClave = true) {
        return this.campo('username', 'Usuario', u.username, { largo: 50 }) + `<div class="row"><div class="col-sm-6">${this.campo('nombre', 'Nombre', u.nombre)}</div><div class="col-sm-6">${this.campo('apellido', 'Apellido', u.apellido)}</div></div>`
            + this.campo('email', 'Correo', u.email, { tipo: 'email' }) + this.campo('telefono', 'Teléfono', u.telefono, { largo: 20, opcional: true })
            + this.campo('password', conClave ? 'Contraseña' : 'Contraseña nueva', '', { tipo: 'password', largo: 72, opcional: !conClave, mas: 'minlength="8"', pista: conClave ? 'Mínimo 8 caracteres.' : 'Si queda vacía, sigue la actual. Al cambiarla se cierran sus sesiones.' });
    }

    /** guardar(form) hace el pedido y devuelve el aviso, en HTML, que recibe despues. Si falla, la ventana sigue abierta con el motivo. */
    ventana(titulo, cuerpo, boton, guardar, esperando = 'Guardando...', despues = aviso => this.abrir(aviso)) {
        const nodo = document.createElement('div');
        Object.assign(nodo, { className: 'modal fade', tabIndex: -1 });
        nodo.setAttribute('aria-labelledby', 'super-ventana');
        nodo.innerHTML = `<div class="modal-dialog modal-dialog-scrollable"><form class="modal-content">
            <div class="modal-header"><h2 class="modal-title fs-5" id="super-ventana">${titulo}</h2><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Cerrar"></button></div>
            <div class="modal-body">${cuerpo}</div>
            <div class="modal-footer"><div class="alert alert-danger w-100 d-none" role="alert"></div><button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancelar</button><button type="submit" class="btn btn-primary">${boton}</button></div></form></div>`;
        document.body.append(nodo);
        const modal = this.modal = new bootstrap.Modal(nodo, { backdrop: 'static' }), form = nodo.querySelector('form'), error = nodo.querySelector('[role=alert]');
        let ocupado = false;
        nodo.addEventListener('hide.bs.modal', e => { if (ocupado) e.preventDefault(); });
        nodo.addEventListener('hidden.bs.modal', () => nodo.remove());
        nodo.addEventListener('shown.bs.modal', () => form.querySelector('.modal-body input, .modal-body select')?.focus());
        form.onsubmit = async e => {
            e.preventDefault();
            const enviar = form.querySelector('[type=submit]');
            ocupado = enviar.disabled = true;
            enviar.textContent = esperando;
            error.classList.add('d-none');
            try {
                const aviso = await guardar(form);
                ocupado = false;
                this.cerrarVentana();
                await despues(aviso);
            } catch (x) {
                ocupado = enviar.disabled = false;
                enviar.textContent = boton;
                error.textContent = x.message;
                error.classList.remove('d-none');
                if (!this.token) this.cerrarVentana();
            }
        };
        modal.show();
        return form;
    }

    cerrarVentana() {
        this.modal?.hide();
        this.modal = null;
    }

    crearTenant() {
        const { plantillas } = this.datos, valores = f => Object.fromEntries(new FormData(f));
        const form = this.ventana('Nuevo tenant', this.campo('empresa', 'Nombre') + `<div class="row"><div class="col-sm-6">${this.campo('codigo', 'Código', '', { largo: 40, mas: 'pattern="[A-Za-z][A-Za-z0-9_]*" title="Parte con una letra; letras sin tilde, números y guion bajo"', pista: 'Va en su dirección y no se cambia después.' })}</div>
                <div class="col-sm-6">${this.campo('nombreCorto', 'Nombre corto', '', { largo: 20, pista: 'Para el teléfono.' })}</div></div>
            <div class="mb-3"><label class="form-label" for="super-plantilla">Partir con</label><select class="form-select" id="super-plantilla" name="plantilla"><option value="">Un solo módulo</option><option value="_base">Una base de datos que ya existe</option><option value="_archivo">Un respaldo de PostgreSQL</option>
                ${Object.entries(plantillas).map(([c, n]) => `<option value="${h(c)}">Copia del ejemplo ${h(n)}</option>`).join('')}</select></div>
            <div data-base hidden></div>
            <div class="row" data-modulo><div class="col-sm-6">${this.campo('modulo', 'Primer módulo', 'Clientes', { largo: 40 })}</div><div class="col-sm-6">${this.campo('singular', 'Un registro se llama', 'Cliente', { largo: 40 })}</div>
                <p class="form-text mt-0">Parte solo con el campo Nombre. Los demás campos y módulos los agrega su ADMIN.</p></div>
            <h3 class="fs-6 mt-2">Primer usuario ADMIN</h3>${this.persona()}`, 'Crear', async f => {
            const v = valores(f), { codigo } = await this.llamar('crear_tenant', { codigo: v.codigo, nombre: v.empresa, nombreCorto: v.nombreCorto, ...(['_base', '_archivo'].includes(v.plantilla) ? { origen: this.origen(f) } : { plantilla: v.plantilla, modulo: v.modulo, singular: v.singular }),
                admin: { username: v.username, nombre: v.nombre, apellido: v.apellido, email: v.email, telefono: v.telefono, password: v.password } });
            return `Tenant creado. Se entra en <a href="index.html?tenant=${encodeURIComponent(codigo)}" target="_blank" rel="noopener">index.html?tenant=${h(codigo)}</a>`;
        }, 'Creando...');
        const { empresa, codigo, plantilla } = form.elements, modulo = form.querySelector('[data-modulo]');
        empresa.oninput = () => { if (!codigo.dataset.propio) codigo.value = empresa.value.normalize('NFD').replace(/[\u0300-\u036f]/g, '').toUpperCase().replace(/[^A-Z0-9]+/g, '_').replace(/^[^A-Z]+|_+$/g, '').slice(0, 40); };
        codigo.oninput = () => { codigo.dataset.propio = codigo.value ? '1' : ''; };
        plantilla.onchange = () => {
            modulo.hidden = plantilla.value !== '';
            modulo.querySelectorAll('input').forEach(i => { i.disabled = modulo.hidden; });
            const lugar = form.querySelector('[data-base]');
            lugar.innerHTML = '';
            this.elegirBase(lugar, plantilla.value === '_base');
            if (plantilla.value === '_archivo') this.elegirArchivo(lugar);
        };
    }

    // ---- Tenant desde una base de datos

    async elegirBase(lugar, mostrar) {
        lugar.hidden = !mostrar;
        if (!mostrar) return;
        lugar.innerHTML = '<p class="text-muted">Buscando las bases...</p>';
        try {
            const bases = await this.llamar('bases');
            if (lugar.hidden || lugar.querySelector('[type=file]')) return;
            lugar.innerHTML = `<div class="mb-3"><label class="form-label" for="super-base">Base de datos</label><select class="form-select" id="super-base" name="base" required><option value="">Elegir...</option>${bases.map(b => `<option>${h(b)}</option>`).join('')}</select></div>
                <fieldset class="mb-3"><legend class="form-label fs-6">Cómo se usa</legend>
                    <div class="form-check"><input class="form-check-input" type="radio" name="modo" value="copia" id="super-copia" checked><label class="form-check-label" for="super-copia">Copiarla a una base nueva</label><div class="form-text mt-0">La original no se toca.</div></div>
                    <div class="form-check ms-4" data-datos><input class="form-check-input" type="checkbox" name="datos" id="super-datos" checked><label class="form-check-label" for="super-datos">Con sus registros</label></div>
                    <div class="form-check"><input class="form-check-input" type="radio" name="modo" value="directa" id="super-directa"><label class="form-check-label" for="super-directa">Usarla directamente</label><div class="form-text mt-0">Lo que se cambie aquí cambia los datos reales del otro sistema. Se le agregan las funciones de este sistema, pero no se modifican sus tablas.</div></div></fieldset>
                <div data-tablas></div>`;
            const base = lugar.querySelector('[name=base]'), tablas = lugar.querySelector('[data-tablas]');
            let leidas = null;
            const dibujar = () => {
                const copia = lugar.querySelector('[name=modo]:checked').value === 'copia';
                lugar.querySelector('[data-datos]').hidden = !copia;
                if (leidas) this.dibujarTablas(tablas, leidas);
            };
            lugar.querySelectorAll('[name=modo]').forEach(r => { r.onchange = dibujar; });
            base.onchange = async () => {
                const elegida = base.value;
                leidas = null;
                tablas.innerHTML = elegida ? '<p class="text-muted">Leyendo las tablas...</p>' : '';
                if (!elegida) return;
                try {
                    const r = await this.llamar('tablas', { base: elegida });
                    if (base.value !== elegida) return;
                    leidas = r;
                    dibujar();
                } catch (x) {
                    if (base.value === elegida) tablas.innerHTML = `<div class="alert alert-warning">${h(x.message)}</div>`;
                }
            };
        } catch (x) {
            lugar.innerHTML = `<div class="alert alert-warning">${h(x.message)}</div>`;
        }
    }

    /** El respaldo se sube por partes y el servidor lo carga en una base nueva; después se eligen sus tablas. */
    elegirArchivo(lugar) {
        lugar.hidden = false;
        lugar.innerHTML = `<div class="mb-3"><label class="form-label" for="super-archivo">Archivo del respaldo</label><input class="form-control" type="file" id="super-archivo" accept=".sql,.gz,.dump,.backup,.tar,.bak">
                <div class="form-text">De pg_dump, en SQL o en su formato propio, también comprimido con gzip. Hasta 200 MB. Se carga en una base nueva; si el tenant no se crea, se elimina al día siguiente.</div></div>
            <div data-avance role="status"></div><input type="hidden" name="base"><input type="hidden" name="modo" value="importada">
            <div class="form-check mb-3" data-datos hidden><input class="form-check-input" type="checkbox" name="datos" id="super-datos" checked><label class="form-check-label" for="super-datos">Con sus registros</label></div><div data-tablas></div>`;
        const [archivo, avance, base, datos, tablas] = ['[type=file]', '[data-avance]', '[name=base]', '[data-datos]', '[data-tablas]'].map(s => lugar.querySelector(s));
        archivo.onchange = async () => {
            const f = archivo.files[0], sigue = () => archivo.isConnected && archivo.files[0] === f, decir = t => { avance.innerHTML = `<p class="text-muted">${t}</p>`; };
            base.value = tablas.innerHTML = avance.innerHTML = '';
            datos.hidden = true;
            if (!f) return;
            try {
                const r = await this.llamar('importar', { archivo: f.name, bytes: f.size });
                for (let desde = 0; desde < f.size; desde += r.parte) {
                    if (!sigue()) return;
                    decir(`Subiendo, ${Math.floor(desde / f.size * 100)} %`);
                    await this.llamar(new URLSearchParams({ importar: r.base, desde }).toString(), f.slice(desde, desde + r.parte));
                }
                await this.llamar('importar_cargar', { base: r.base });
                decir('Cargando el respaldo. Puede tardar varios minutos si es grande');
                for (let e; e?.estado !== 'lista';) {
                    await new Promise(listo => setTimeout(listo, 1500));
                    if (!sigue()) return;
                    e = await this.llamar('importar_estado', { base: r.base });
                    if (e.estado === 'error') throw new Error(e.mensaje);
                }
                const leidas = await this.llamar('tablas', { base: r.base });
                if (!sigue()) return;
                avance.innerHTML = '';
                base.value = r.base;
                datos.hidden = false;
                this.dibujarTablas(tablas, leidas);
            } catch (x) {
                if (sigue()) avance.innerHTML = `<div class="alert alert-warning">${h(x.message)}</div>`;
            }
        };
    }

    /** Cada tabla que se marca queda como un módulo. */
    dibujarTablas(lugar, { tablas, otras }) {
        const antes = new Map([...lugar.querySelectorAll('[name=tabla]')].map(i => [i.value, i.checked]));
        const sirve = t => t.estado !== 'no';
        const nota = t => [t.estado === 'completo' ? '' : t.motivo, t.estado === 'consulta' ? 'queda solo para consulta' : '', t.llave?.length ? `se identifica con ${t.llave.join(' y ')}` : '',
            sirve(t) && t.omitidos.length ? `sin ${t.omitidos.map(o => `${o.campo} (${o.motivo})`).join(', ')}` : ''].filter(Boolean).join('; ');
        lugar.innerHTML = `<fieldset><legend class="form-label fs-6">Tablas que quedan como módulos</legend>
            <div class="mb-1"><button type="button" class="btn btn-sm btn-link px-0 me-3" data-marcar="1">Marcar todas</button><button type="button" class="btn btn-sm btn-link px-0" data-marcar="">Ninguna</button> <span class="small text-muted ms-2" role="status"></span></div>
            <div class="super-tablas">${tablas.map((t, i) => `<div class="form-check"><input class="form-check-input" type="checkbox" name="tabla" value="${h(t.tabla)}" id="super-tabla-${i}" ${sirve(t) ? (antes.get(t.tabla) ? 'checked' : '') : 'disabled'}>
                <label class="form-check-label" for="super-tabla-${i}">${h(t.plural)} <span class="small text-muted">${h(t.tabla)}, ${t.campos} ${t.campos === 1 ? 'campo' : 'campos'}${t.registros === null ? '' : `, cerca de ${t.registros.toLocaleString('es-CL')} registros`}</span></label>
                ${nota(t) ? `<div class="form-text mt-0">${h(nota(t))}</div>` : ''}</div>`).join('') || '<p class="text-muted m-0">No tiene tablas</p>'}</div>
            ${otras ? `<p class="form-text">Hay ${otras} ${otras === 1 ? 'tabla' : 'tablas'} en otros esquemas de la base, que no se muestran.</p>` : ''}</fieldset>`;
        const cajas = [...lugar.querySelectorAll('[name=tabla]:not(:disabled)')], cuenta = () => { lugar.querySelector('[role=status]').textContent = `${cajas.filter(c => c.checked).length} de ${tablas.length}`; };
        lugar.querySelectorAll('[data-marcar]').forEach(b => { b.onclick = () => { cajas.forEach(c => { c.checked = !!b.dataset.marcar; }); cuenta(); }; });
        cajas.forEach(c => { c.onchange = cuenta; });
        cuenta();
    }

    origen(form) {
        const f = new FormData(form), tablas = f.getAll('tabla'), modo = f.get('modo');
        if (!f.get('base')) throw new Error(modo === 'importada' ? 'Falta subir el respaldo, o esperar que termine de cargarse' : 'Falta elegir la base de datos');
        if (!tablas.length) throw new Error('Falta marcar al menos una tabla');
        return { base: f.get('base'), modo, tablas, ...(modo !== 'directa' && { datos: f.has('datos') }) };
    }

    editarTenant(t) {
        this.ventana(`Editar ${h(t.nombre)}`, this.campo('nombre', 'Nombre', t.nombre) + this.campo('nombreCorto', 'Nombre corto', t.nombreCorto, { largo: 20 })
            + this.interruptor(t.activo, 'Activo', 'Inactivo, nadie puede entrar ni usar su API. Sus datos se conservan y se puede volver a activar.'), 'Guardar', async f => {
            await this.llamar('guardar_tenant', { tenant: t.codigo, nombre: f.elements.nombre.value, nombreCorto: f.elements.nombreCorto.value, activo: f.elements.activo.checked });
            return 'Tenant guardado';
        });
    }

    editarAdmin(t, u = null) {
        this.ventana(u ? `${h(u.username)}, ADMIN de ${h(t.nombre)}` : `Nuevo ADMIN de ${h(t.nombre)}`, this.persona(u || {}, !u) + (u ? this.interruptor(u.activo, 'Activo') : ''), u ? 'Guardar' : 'Crear', async f => {
            const { activo, ...v } = Object.fromEntries(new FormData(f));
            await this.llamar('guardar_admin', { tenant: t.codigo, ...v, ...(u && { id: u.id, activo: f.elements.activo.checked }) });
            return u ? 'Usuario guardado' : 'Usuario creado';
        });
    }

    // ---- Tokens de la API

    async verTokens(aviso = '') {
        let datos;
        try {
            datos = await this.llamar('tokens');
        } catch (error) {
            if (this.token) this.fallo(error, () => this.verTokens());
            return;
        }
        const { tokens, dias } = datos, nuevo = this.nuevo, fecha = (f, hora) => new Date(f).toLocaleString('es-CL', { dateStyle: 'short', ...(hora && { timeStyle: 'short' }) });
        this.nuevo = null; // el token recién creado se muestra una sola vez
        const dato = (id, etiqueta, valor) => `<label class="form-label mt-2" for="${id}">${etiqueta}</label><div class="input-group"><input id="${id}" class="form-control font-monospace" readonly value="${h(valor)}"><button type="button" class="btn btn-outline-secondary" data-copiar="${id}">Copiar</button></div>`;
        const fila = t => {
            const [estado, color] = t.anulado ? ['Anulado', 'secondary'] : t.vencido ? ['Vencido', 'warning'] : ['Vigente', 'success'];
            const detalle = [`creado el ${fecha(t.creado)}`, t.anulado ? `anulado el ${fecha(t.anulado)}` : `${t.vencido ? 'venció' : 'vence'} el ${fecha(t.expira)}`,
                t.ultimo_uso ? `último uso ${fecha(t.ultimo_uso, true)}${t.ultima_ip ? ` desde ${t.ultima_ip}` : ''}` : 'sin uso'];
            return `<li><div><strong>${h(t.nombre)}</strong> <span class="badge text-bg-${color}">${estado}</span><div class="small text-muted">${h(detalle.join(', '))}</div></div>
                ${t.anulado ? '' : `<button type="button" class="btn btn-sm btn-outline-danger" data-anular="${t.id}" aria-label="Anular ${h(t.nombre)}">Anular</button>`}</li>`;
        };
        this.lugar.innerHTML = `<header class="super-barra"><h1><i class="bi bi-key me-2"></i>Acceso por API</h1>
                <button type="button" class="btn btn-primary btn-sm" data-crear><i class="bi bi-plus-lg me-1"></i>Nuevo token</button><button type="button" class="btn btn-sm btn-outline-secondary" data-volver>Volver</button></header>
            <main class="super-lista"><div role="status">${aviso ? `<div class="alert alert-success">${aviso}</div>` : ''}</div>
                ${nuevo ? `<section class="super-tenant"><h2>${h(nuevo.nombre)}</h2><p class="mb-0">Hay que copiar el token ahora: no se vuelve a mostrar.</p>${dato('super-token', 'Token', nuevo.token)}${dato('super-url', 'Dirección de la API', new URL('api/superadmin-v1.php', location.href.split(/[?#]/)[0]).href)}
                    <p class="small text-muted mt-2 mb-0">El token va en el encabezado Authorization: Bearer. En esa dirección está la guía con todo lo que se puede hacer.</p></section>` : ''}
                <section class="super-tenant"><p class="text-muted">Con un token, un programa o una IA hace lo mismo que esta pantalla: crear y desactivar tenants, y administrar a sus usuarios ADMIN, también sus contraseñas. No puede crear otros tokens ni cambiar la contraseña de esta cuenta.</p>
                    <ul>${tokens.map(fila).join('') || '<li class="text-muted">Todavía no hay tokens</li>'}</ul></section></main>`;
        const volver = a => this.verTokens(a);
        this.lugar.onclick = async e => {
            const b = e.target.closest('button');
            if (!b) return;
            if ('volver' in b.dataset) this.abrir();
            else if ('crear' in b.dataset) this.crearToken(dias, volver);
            else if (b.dataset.copiar) {
                const campo = document.getElementById(b.dataset.copiar);
                campo.select();
                b.textContent = await navigator.clipboard.writeText(campo.value).then(() => 'Copiado', () => 'Copiar con Ctrl+C');
            } else if (b.dataset.anular) {
                const t = tokens.find(x => x.id === +b.dataset.anular);
                this.ventana(`Anular ${h(t.nombre)}`, '<p class="mb-0">Lo que usa este token deja de entrar al momento, y no se puede volver a activar.</p>', 'Anular', async () => {
                    await this.llamar('anular_token', { id: t.id });
                    return 'Token anulado';
                }, 'Anulando...', volver);
            }
        };
    }

    crearToken(dias, volver) {
        this.ventana('Nuevo token', this.campo('nombre', 'Nombre', '', { largo: 50, pista: 'Para reconocerlo en el registro.' })
            + `<label class="form-label" for="super-dias">Vence en</label><select class="form-select" id="super-dias" name="dias">${dias.map(d => `<option value="${d}" ${d === 90 ? 'selected' : ''}>${d === 365 ? 'Un año' : `${d} días`}</option>`).join('')}</select>`, 'Crear', async f => {
            this.nuevo = await this.llamar('crear_token', { nombre: f.elements.nombre.value, dias: +f.elements.dias.value });
            return 'Token creado';
        }, 'Creando...', volver);
    }

    cambiarClave() {
        this.ventana('Cambiar contraseña', this.campo('actual', 'Contraseña actual', '', { tipo: 'password', largo: 72 }) + this.campo('nueva', 'Contraseña nueva', '', { tipo: 'password', largo: 72, mas: 'minlength="8"', pista: 'Mínimo 8 caracteres.' })
            + this.campo('repetir', 'Repetir la nueva', '', { tipo: 'password', largo: 72 }) + '<p class="small text-muted mb-0">Los tokens de Acceso por API se anulan, y hay que crearlos de nuevo.</p>', 'Guardar', async f => {
            const { actual, nueva, repetir } = f.elements;
            if (nueva.value !== repetir.value) throw new Error('Las contraseñas nuevas no son iguales');
            await this.llamar('cambiar_clave', { actual: actual.value, nueva: nueva.value });
            return 'Contraseña cambiada';
        });
    }
}

window.superadmin = new SuperadminPantalla(document.getElementById('superadmin'));
