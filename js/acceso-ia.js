// acceso-ia.js - Pantalla Acceso de IA: tokens para que una IA use el sistema por api/v1.php con lo que permite un rol. Solo para ADMIN y si el tenant tiene
// "api" en el JSON; los datos llegan de api/tokens.php.

class AccesoIA {
    constructor() { this.pedido = 0; }

    itemMenu(clase, grupo = '') {
        if (window.CONFIGURACION_SISTEMA?.sistema?.api !== 'true' || !auth.obtenerSesion()?.es_super_admin) return '';
        return `<a href="#" class="${clase}" data-modulo="acceso_ia" data-grupo="${grupo}" onclick="${grupo ? `cerrarOtrosMenus('${grupo}'); ` : ''}cargarModuloMenu('acceso_ia'); document.getElementById('sidebar-wrapper')?.classList.remove('show');
            document.getElementById('navbarContent')?.classList.remove('show'); return false;"><i class="bi bi-robot me-2"></i><span>Acceso de IA</span></a>`;
    }

    async llamar(metodo = 'GET', cuerpo = null, consulta = '') {
        const respuesta = await fetch('api/tokens.php' + consulta, {
            method: metodo, headers: auth.headersSesion({ 'Content-Type': 'application/json' }), body: cuerpo && JSON.stringify(cuerpo)
        });
        if (respuesta.status === 401) { auth.manejarSesionInvalida(); throw new Error('Sesión vencida'); }
        const r = await respuesta.json();
        if (!r.success) throw new Error(r.message);
        return r.data;
    }

    async abrir() {
        const pedido = ++this.pedido, contenido = document.getElementById('contenido-modulo');
        window.ficha?.entrar(null);
        document.querySelectorAll('[data-modulo]').forEach(i => i.classList.toggle('active', i.dataset.modulo === 'acceso_ia'));
        contenido.innerHTML = '<div class="modulos acceso-ia"><div class="text-center text-muted p-5"><div class="spinner-border" role="status"></div><div class="mt-2">Cargando los tokens...</div></div></div>';
        const contenedor = this.contenedor = contenido.firstElementChild;
        try {
            const datos = await this.llamar();
            if (pedido !== this.pedido || !contenedor.isConnected) return; // se abrió otra pantalla mientras cargaba
            this.datos = datos;
            this.dibujar();
        } catch (error) {
            console.error('Acceso de IA:', error);
            if (!contenedor.isConnected) return;
            contenedor.innerHTML = `<div class="alert alert-warning m-3">${panelInicio.escapar(error.message)}
                <button type="button" class="btn btn-sm btn-outline-dark ms-2" onclick="accesoIA.abrir()">Reintentar</button></div>`;
        }
    }

    fecha(f, hora = false) {
        return f ? new Date(f).toLocaleString('es-CL', { day: '2-digit', month: '2-digit', year: 'numeric', ...(hora && { hour: '2-digit', minute: '2-digit', hour12: false }) }) : '';
    }

    dibujar() {
        const h = panelInicio.escapar, { tokens } = this.datos;
        const fila = t => {
            const [estado, color] = t.anulado ? ['Anulado', 'secondary'] : t.vencido ? ['Vencido', 'warning'] : ['Vigente', 'success'];
            const detalle = [`Rol ${t.rol}`, `creado el ${this.fecha(t.creado)}${t.creado_por ? ` por ${t.creado_por}` : ''}`,
                t.anulado ? `anulado el ${this.fecha(t.anulado)}${t.anulado_por ? ` por ${t.anulado_por}` : ''}` : `${t.vencido ? 'venció' : 'vence'} el ${this.fecha(t.expira)}`,
                t.ultimo_uso ? `último uso ${this.fecha(t.ultimo_uso, true)}${t.ultima_ip ? ` desde ${t.ultima_ip}` : ''}` : 'sin uso'];
            return `<tr data-codigo="${t.id}"><th scope="row">${h(t.nombre)} <span class="badge text-bg-${color}">${estado}</span><div class="small text-muted fw-normal">${h(detalle.join(', '))}</div></th>
                <td class="modulos-acciones">${t.anulado ? '' : `<button type="button" class="btn btn-sm btn-outline-danger" data-anular="${t.id}" aria-label="Anular ${h(t.nombre)}"><i class="bi bi-x-circle me-1"></i>Anular</button>`}</td></tr>`;
        };
        this.contenedor.innerHTML = `<div class="roles-tarjeta"><div class="bootstrap-table"><div class="fixed-table-toolbar"><div class="module-toolbar">
                <div class="module-toolbar-info"><i class="bi bi-robot module-toolbar-icon"></i><div class="module-toolbar-text"><span class="module-toolbar-title">Acceso de IA</span></div></div>
                <button type="button" class="btn btn-primary btn-sm ms-auto" data-nuevo><i class="bi bi-plus-lg me-1"></i>Nuevo token</button></div></div></div>
            <p class="px-3 pt-3 mb-2 text-muted">Con un token, una IA usa el sistema y puede lo mismo que su rol. No puede ver ni cambiar usuarios, roles ni tokens. Lo que hace queda en la auditoría con el nombre del token.</p>
            <div class="roles-tabla"><table class="table table-sm"><tbody>${tokens.map(fila).join('') || '<tr><td class="text-muted p-3">Todavía no hay tokens</td></tr>'}</tbody></table></div></div>`;
        this.contenedor.onclick = e => {
            if (e.target.closest('[data-nuevo]')) return this.pedir();
            const boton = e.target.closest('[data-anular]');
            if (boton) this.anular(tokens.find(t => t.id === +boton.dataset.anular));
        };
    }

    async anular(t) {
        if (!await window.sistemaNotificaciones.confirmacion(`¿Anular el token ${panelInicio.escapar(t.nombre)}? La IA que lo usa deja de entrar al momento, y no se puede volver a activar.`)) return;
        try {
            await this.llamar('DELETE', null, `?id=${t.id}`);
            mostrarNotificacion('Token anulado', 'success');
        } catch (error) {
            mostrarNotificacion(panelInicio.escapar(error.message), 'error');
        }
        await this.abrir();
    }

    pedir() {
        const h = panelInicio.escapar, { roles, dias } = this.datos, inicial = roles.find(r => !r.es_super_admin) || roles[0];
        this.modal?.remove();
        this.modal = document.createElement('div');
        Object.assign(this.modal, { className: 'modal fade', id: 'modalToken', tabIndex: -1 });
        this.modal.setAttribute('aria-labelledby', 'modalTokenTitulo');
        this.modal.innerHTML = `<div class="modal-dialog"><form class="modal-content" novalidate>
            <div class="modal-header"><h5 class="modal-title" id="modalTokenTitulo">Nuevo token</h5><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Cerrar"></button></div>
            <div class="modal-body">
                <label class="form-label" for="token-nombre">Nombre, como se verá en la auditoría</label>
                <input id="token-nombre" name="nombre" class="form-control mb-3" maxlength="50" autocomplete="off" placeholder="Asistente de ventas">
                <label class="form-label" for="token-rol">Rol</label>
                <select id="token-rol" name="rol" class="form-select">${roles.map(r => `<option value="${r.id}" ${r === inicial ? 'selected' : ''}>${h(r.nombre)}</option>`).join('')}</select>
                <p class="disenador-pista mb-3" data-pista></p>
                <label class="form-label" for="token-dias">Vence en</label>
                <select id="token-dias" name="dias" class="form-select">${dias.map(d => `<option value="${d}" ${d === 90 ? 'selected' : ''}>${d === 365 ? 'Un año' : `${d} días`}</option>`).join('')}</select></div>
            <div class="modal-footer"><button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancelar</button><button type="submit" class="btn btn-primary">Crear</button></div></form></div>`;
        document.body.append(this.modal);
        const form = this.modal.querySelector('form'), { nombre, rol } = form.elements;
        const pista = () => {
            this.modal.querySelector('[data-pista]').textContent = roles.find(r => r.id === +rol.value).es_super_admin
                ? 'Podrá ver, cambiar y eliminar todo, y también crear módulos y campos.' : 'Podrá lo que ese rol tenga marcado en Roles, también eliminar si lo permite.';
        };
        rol.onchange = pista;
        pista();
        form.onsubmit = e => { e.preventDefault(); this.crear(form); };
        this.modal.addEventListener('shown.bs.modal', () => nombre.focus());
        bootstrap.Modal.getOrCreateInstance(this.modal).show();
    }

    async crear(form) {
        const { nombre, rol, dias } = form.elements, boton = form.querySelector('[type=submit]');
        if (!nombre.value.trim()) {
            nombre.focus();
            return mostrarNotificacion('Falta el nombre', 'warning');
        }
        boton.disabled = true;
        try {
            const nuevo = await this.llamar('POST', { nombre: nombre.value, rol: +rol.value, dias: +dias.value });
            this.entregar(nuevo);
            this.abrir();
        } catch (error) {
            boton.disabled = false;
            mostrarNotificacion(panelInicio.escapar(error.message), 'error');
        }
    }

    /** El token se muestra solo aquí; al cerrar la ventana se quita también de la página. */
    entregar(nuevo) {
        const h = panelInicio.escapar, url = new URL('api/v1.php', location.href.split(/[?#]/)[0]).href;
        const dato = (id, etiqueta, valor) => `<label class="form-label" for="${id}">${etiqueta}</label>
            <div class="input-group mb-3"><input id="${id}" class="form-control font-monospace" readonly value="${h(valor)}"><button type="button" class="btn btn-outline-secondary" data-copiar="${id}"><i class="bi bi-copy me-1"></i>Copiar</button></div>`;
        this.modal.querySelector('.modal-title').textContent = nuevo.nombre;
        this.modal.querySelector('.modal-body').innerHTML = `<div class="alert alert-warning">Hay que copiar el token ahora: no se vuelve a mostrar.</div>
            ${dato('token-valor', 'Token', nuevo.token)}${dato('token-url', 'Dirección de la API', url)}
            <p class="disenador-pista mb-0">La IA lo manda en cada pedido, en el encabezado Authorization: Bearer. En esa dirección encuentra la guía con todo lo que puede hacer. Vence el ${this.fecha(nuevo.expira)}.</p>`;
        this.modal.querySelector('.modal-footer').innerHTML = '<button type="button" class="btn btn-primary" data-bs-dismiss="modal">Listo</button>';
        this.modal.querySelector('form').onsubmit = e => e.preventDefault();
        const modal = this.modal;
        modal.addEventListener('hidden.bs.modal', () => modal.remove());
        modal.onclick = async e => {
            const boton = e.target.closest('[data-copiar]');
            if (!boton) return;
            const campo = document.getElementById(boton.dataset.copiar);
            campo.select();
            try {
                await navigator.clipboard.writeText(campo.value);
                mostrarNotificacion('Copiado', 'success');
            } catch {
                mostrarNotificacion('No se pudo copiar solo; quedó seleccionado para copiarlo con Ctrl+C', 'warning');
            }
        };
    }
}

window.accesoIA = new AccesoIA();
