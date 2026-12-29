// roles.js - Pantalla Roles: qué puede hacer cada rol en cada módulo. Solo para ADMIN; los datos llegan de api/roles.php.

const ROLES_ACCIONES = {
    ver: 'Ver', crear: 'Crear', editar: 'Editar', eliminar: 'Eliminar', exportar: 'Exportar a Excel', importar: 'Importar desde Excel',
    compartir: 'Compartir filtros', avanzado: 'Filtro avanzado', auditoria: 'Ver auditoría'
};

class Roles {
    constructor() {
        this.pedido = 0;
        window.addEventListener('beforeunload', e => { if (this.sinGuardar()) e.preventDefault(); });
    }

    itemMenu(clase, grupo = '') {
        if (!auth.obtenerSesion()?.es_super_admin) return '';
        return `<a href="#" class="${clase}" data-modulo="roles" data-grupo="${grupo}" onclick="${grupo ? `cerrarOtrosMenus('${grupo}'); ` : ''}cargarModuloMenu('roles'); document.getElementById('sidebar-wrapper')?.classList.remove('show');
            document.getElementById('navbarContent')?.classList.remove('show'); return false;"><i class="bi bi-shield-lock me-2"></i><span>Roles</span></a>`;
    }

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

    async llamar(metodo = 'GET', cuerpo = null, consulta = '') {
        const respuesta = await fetch('api/roles.php' + consulta, {
            method: metodo, headers: auth.headersSesion({ 'Content-Type': 'application/json' }), body: cuerpo && JSON.stringify(cuerpo)
        });
        if (respuesta.status === 401) { auth.manejarSesionInvalida(); throw new Error('Sesión vencida'); }
        const r = await respuesta.json();
        if (!r.success) throw new Error(r.message);
        return r.data;
    }

    /** elegir: id del rol que queda a la vista. */
    async abrir(elegir = null) {
        const pedido = ++this.pedido;
        const contenido = document.getElementById('contenido-modulo');
        this.base = null;
        window.ficha?.entrar(null);
        document.querySelectorAll('[data-modulo]').forEach(i => i.classList.toggle('active', i.dataset.modulo === 'roles'));
        contenido.innerHTML = '<div class="text-center text-muted p-5"><div class="spinner-border" role="status"></div><div class="mt-2">Cargando los roles...</div></div>';
        const vigente = () => pedido === this.pedido && contenido.querySelector('.spinner-border');
        try {
            const datos = await this.llamar();
            if (!vigente()) return; // se abrió otro módulo mientras cargaba
            this.datos = datos;
            contenido.innerHTML = '<div class="roles"></div>';
            this.contenedor = contenido.firstElementChild;
            const { roles } = datos;
            this.mostrar(roles.find(r => r.id === elegir) || roles.find(r => !r.es_super_admin) || roles[0]);
        } catch (error) {
            console.error('Roles:', error);
            if (!vigente()) return;
            contenido.innerHTML = `<div class="alert alert-warning m-3">${panelInicio.escapar(error.message)}
                <button type="button" class="btn btn-sm btn-outline-dark ms-2" onclick="roles.abrir()">Reintentar</button></div>`;
        }
    }

    // ---------------------------------------------------------------- Dibujar

    mostrar(rol) {
        const h = panelInicio.escapar, { modulos, roles } = this.datos, fijo = rol.es_super_admin;
        this.rol = rol;
        const columnas = Object.keys(ROLES_ACCIONES).filter(a => modulos.some(m => m.acciones.includes(a)));
        let grupo;
        const filas = modulos.map(m => {
            const titulo = m.grupo === grupo ? '' : `<tr class="roles-grupo"><th colspan="${columnas.length + 1}">${h(m.grupo || 'Fuera del menú')}</th></tr>`;
            grupo = m.grupo;
            return `${titulo}<tr><th scope="row">${h(m.nombre)}</th>${columnas.map(a => `<td>${!m.acciones.includes(a) ? '' :
                `<label><input type="checkbox" class="form-check-input" data-permiso="${h(m.codigo)}" value="${a}" ${fijo || rol.permisos[m.codigo]?.includes(a) ? 'checked' : ''}
                    aria-label="${h(m.nombre)}: ${ROLES_ACCIONES[a]}"></label>`}</td>`).join('')}</tr>${this.cambios(m, rol, columnas.length)}`;
        }).join('');
        const personas = !rol.id ? 'Al guardarlo se podrá elegir en Usuarios.'
            : rol.personas.length ? `Lo ${rol.personas.length === 1 ? 'tiene' : 'tienen'}: ${rol.personas.join(', ')}.` : 'Ninguna persona activa lo tiene.';
        this.contenedor.innerHTML = `<form class="roles-tarjeta" novalidate>
            <div class="bootstrap-table"><div class="fixed-table-toolbar roles-cabecera"><div class="module-toolbar">
                <div class="module-toolbar-info"><i class="bi bi-shield-lock module-toolbar-icon"></i>
                    <div class="module-toolbar-text"><span class="module-toolbar-title">Roles</span></div></div>
                <select class="form-select form-select-sm" data-elegir aria-label="Rol">${rol.id ? '' : '<option selected>Rol nuevo</option>'}${roles.map(r =>
                    `<option value="${r.id}" ${r === rol ? 'selected' : ''}>${h(r.nombre)}</option>`).join('')}</select>
                ${rol.id && !fijo ? '<button type="button" class="btn btn-outline-danger btn-sm" data-eliminar><i class="bi bi-trash me-1"></i>Eliminar</button>' : ''}
                ${rol.id ? '<button type="button" class="btn btn-primary btn-sm" data-nuevo><i class="bi bi-plus-lg me-1"></i>Nuevo</button>' : ''}
            </div></div></div>
            <fieldset ${fijo ? 'disabled' : ''}>
                <div class="roles-datos"><label>Nombre<input name="nombre" class="form-control form-control-sm" maxlength="50" autocomplete="off" value="${h(rol.nombre)}"></label>
                    <p>${h(personas)}${fijo ? ' Este rol siempre puede todo y no se puede cambiar.' : ''}</p></div>
                <div class="roles-tabla"><table class="table table-sm"><thead><tr><th scope="col">Módulo</th>${columnas.map(a =>
                    `<th scope="col">${ROLES_ACCIONES[a]}</th>`).join('')}</tr></thead><tbody>${filas}</tbody></table></div>
            </fieldset>
            ${fijo ? '' : `<ul class="roles-avisos" aria-live="polite"></ul>
            <div class="roles-acciones"><button type="button" class="btn btn-outline-secondary btn-sm" data-deshacer>${rol.id ? 'Deshacer' : 'Cancelar'}</button>
                <button type="submit" class="btn btn-primary btn-sm">Guardar</button></div>`}</form>`;

        const form = this.contenedor.querySelector('form'), uno = s => form.querySelector(s);
        this.base = fijo ? null : this.estado();
        this.avisar();
        form.onsubmit = e => { e.preventDefault(); this.guardar(); };
        form.oninput = e => { if (e.target.dataset.permiso) this.marcar(e.target); this.avisar(); };
        // Si no se quiere perder lo cambiado, el selector vuelve al rol que está a la vista
        uno('[data-elegir]').onchange = async e => {
            const id = Number(e.target.value);
            if (await this.puedeSalir()) this.mostrar(roles.find(r => r.id === id));
            else e.target.value = rol.id ?? e.target.options[0].value;
        };
        const nuevo = uno('[data-nuevo]'), eliminar = uno('[data-eliminar]'), deshacer = uno('[data-deshacer]');
        if (nuevo) nuevo.onclick = async () => {
            if (!await this.puedeSalir()) return;
            this.mostrar({ nombre: '', permisos: {}, personas: [] });
            this.contenedor.querySelector('[name=nombre]').focus();
        };
        if (eliminar) eliminar.onclick = () => this.eliminar(rol);
        if (deshacer) deshacer.onclick = () => this.mostrar(rol.id ? rol : roles.find(r => !r.es_super_admin) || roles[0]);
    }

    /** Fila con los cambios de estado del módulo, si tiene: cada uno es un permiso. */
    cambios(m, rol, columnas) {
        const h = panelInicio.escapar, lista = Object.entries(m.cambios);
        if (!lista.length) return '';
        return `<tr class="roles-cambios"><th scope="row">Cambios de estado</th><td colspan="${columnas}">${lista.map(([a, nombre]) =>
            `<label><input type="checkbox" class="form-check-input" data-permiso="${h(m.codigo)}" value="${h(a)}" ${rol.es_super_admin || rol.permisos[m.codigo]?.includes(a) ? 'checked' : ''}> ${h(nombre)}</label>`).join('')}</td></tr>`;
    }

    /** Sin ver el módulo, lo demás no sirve: marcar otra acción marca Ver, y quitar Ver quita las demás. */
    marcar(casilla) {
        const delModulo = [...this.contenedor.querySelectorAll('[data-permiso]')].filter(i => i.dataset.permiso === casilla.dataset.permiso);
        const ver = delModulo.find(i => i.value === 'ver');
        if (casilla.checked) ver.checked = true;
        else if (casilla === ver) delModulo.forEach(i => { i.checked = false; });
    }

    /** Listas de otros módulos que le saldrán vacías al crear o editar. */
    avisar() {
        const lugar = this.contenedor.querySelector('.roles-avisos');
        if (!lugar) return;
        const { permisos } = this.leer(), config = window.CONFIGURACION_SISTEMA?.modulos || {}, avisos = new Set();
        const conocidos = this.datos.modulos.map(m => m.codigo);
        const revisar = (modulo, campos) => (campos || []).forEach(c => {
            if (c.type === 'relation-1n') return revisar(modulo, config[c.options?.moduloHijo]?.columnasFormulario);
            const otro = c.options?.modulo;
            if (otro && conocidos.includes(otro) && !permisos[otro]?.includes('ver')) {
                avisos.add(`En ${config[modulo].plural}, la lista "${c.label}" le saldrá vacía: falta Ver en ${config[otro]?.plural || otro}.`);
            }
        });
        Object.entries(permisos).filter(([, a]) => a.includes('crear') || a.includes('editar')).forEach(([m]) => revisar(m, config[m]?.columnasFormulario));
        lugar.innerHTML = [...avisos].map(a => `<li>${panelInicio.escapar(a)}</li>`).join('');
    }

    // ---------------------------------------------------------------- Guardar

    leer() {
        const permisos = {};
        this.contenedor.querySelectorAll('[data-permiso]:checked').forEach(i => (permisos[i.dataset.permiso] ??= []).push(i.value));
        return { nombre: this.contenedor.querySelector('[name=nombre]').value.trim(), permisos };
    }

    estado() { return JSON.stringify(this.leer()); }

    sinGuardar() { return !!this.base && !!this.contenedor?.isConnected && this.estado() !== this.base; }

    async guardar() {
        const datos = this.leer(), { rol } = this, boton = this.contenedor.querySelector('[type=submit]');
        if (!datos.nombre) {
            this.contenedor.querySelector('[name=nombre]').focus();
            return mostrarNotificacion('Falta el nombre del rol', 'warning');
        }
        boton.disabled = true;
        try {
            const { id } = await this.llamar(rol.id ? 'PUT' : 'POST', rol.id ? { id: rol.id, ...datos } : datos);
            mostrarNotificacion(rol.personas.length ? 'Permisos guardados. Quienes tienen el rol verán los botones al recargar la página.' : 'Rol guardado', 'success');
            await this.abrir(id);
        } catch (error) {
            boton.disabled = false;
            mostrarNotificacion(panelInicio.escapar(error.message), 'error');
        }
    }

    async eliminar(rol) {
        if (rol.personas.length) return mostrarNotificacion(`Tienen este rol: ${panelInicio.escapar(rol.personas.join(', '))}. Primero hay que darles otro en Usuarios.`, 'warning');
        if (!await window.sistemaNotificaciones.confirmacion(`¿Eliminar el rol ${panelInicio.escapar(rol.nombre)}?`)) return;
        try {
            await this.llamar('DELETE', null, `?id=${rol.id}`);
            mostrarNotificacion('Rol eliminado', 'success');
            await this.abrir();
        } catch (error) {
            mostrarNotificacion(panelInicio.escapar(error.message), 'error');
        }
    }
}

window.roles = new Roles();
