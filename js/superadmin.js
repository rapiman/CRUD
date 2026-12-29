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

    async llamar(accion = null, datos = {}) {
        let respuesta, r;
        try {
            respuesta = await fetch('api/superadmin.php', {
                method: accion ? 'POST' : 'GET', headers: { 'Content-Type': 'application/json', ...(this.token && { 'X-Superadmin-Token': this.token }) },
                body: accion && JSON.stringify({ accion, ...datos })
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
            this.lugar.innerHTML = `<div class="alert alert-warning m-3">${h(error.message)} <button type="button" class="btn btn-sm btn-outline-dark ms-2">Reintentar</button></div>`;
            this.lugar.querySelector('button').onclick = () => this.abrir();
        }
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
                    <ul class="dropdown-menu dropdown-menu-end"><li><button type="button" class="dropdown-item" data-clave>Cambiar contraseña</button></li><li><button type="button" class="dropdown-item" data-salir>Salir</button></li></ul></div></header>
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

    /** guardar(form) hace el pedido y devuelve el aviso, en HTML. Si falla, la ventana sigue abierta con el motivo. */
    ventana(titulo, cuerpo, boton, guardar, esperando = 'Guardando...') {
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
                await this.abrir(aviso);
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
            <div class="mb-3"><label class="form-label" for="super-plantilla">Partir con</label><select class="form-select" id="super-plantilla" name="plantilla"><option value="">Un solo módulo</option>
                ${Object.entries(plantillas).map(([c, n]) => `<option value="${h(c)}">Copia del ejemplo ${h(n)}</option>`).join('')}</select></div>
            <div class="row" data-modulo><div class="col-sm-6">${this.campo('modulo', 'Primer módulo', 'Clientes', { largo: 40 })}</div><div class="col-sm-6">${this.campo('singular', 'Un registro se llama', 'Cliente', { largo: 40 })}</div>
                <p class="form-text mt-0">Parte solo con el campo Nombre. Los demás campos y módulos los agrega su ADMIN.</p></div>
            <h3 class="fs-6 mt-2">Primer usuario ADMIN</h3>${this.persona()}`, 'Crear', async f => {
            const v = valores(f), { codigo } = await this.llamar('crear_tenant', { codigo: v.codigo, nombre: v.empresa, nombreCorto: v.nombreCorto, plantilla: v.plantilla, modulo: v.modulo, singular: v.singular,
                admin: { username: v.username, nombre: v.nombre, apellido: v.apellido, email: v.email, telefono: v.telefono, password: v.password } });
            return `Tenant creado. Se entra en <a href="index.html?tenant=${encodeURIComponent(codigo)}" target="_blank" rel="noopener">index.html?tenant=${h(codigo)}</a>`;
        }, 'Creando...');
        const { empresa, codigo, plantilla } = form.elements, modulo = form.querySelector('[data-modulo]');
        empresa.oninput = () => { if (!codigo.dataset.propio) codigo.value = empresa.value.normalize('NFD').replace(/[\u0300-\u036f]/g, '').toUpperCase().replace(/[^A-Z0-9]+/g, '_').replace(/^[^A-Z]+|_+$/g, '').slice(0, 40); };
        codigo.oninput = () => { codigo.dataset.propio = codigo.value ? '1' : ''; };
        plantilla.onchange = () => {
            modulo.hidden = plantilla.value !== '';
            modulo.querySelectorAll('input').forEach(i => { i.disabled = modulo.hidden; });
        };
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

    cambiarClave() {
        this.ventana('Cambiar contraseña', this.campo('actual', 'Contraseña actual', '', { tipo: 'password', largo: 72 }) + this.campo('nueva', 'Contraseña nueva', '', { tipo: 'password', largo: 72, mas: 'minlength="8"', pista: 'Mínimo 8 caracteres.' })
            + this.campo('repetir', 'Repetir la nueva', '', { tipo: 'password', largo: 72 }), 'Guardar', async f => {
            const { actual, nueva, repetir } = f.elements;
            if (nueva.value !== repetir.value) throw new Error('Las contraseñas nuevas no son iguales');
            await this.llamar('cambiar_clave', { actual: actual.value, nueva: nueva.value });
            return 'Contraseña cambiada';
        });
    }
}

window.superadmin = new SuperadminPantalla(document.getElementById('superadmin'));
