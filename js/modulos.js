// modulos.js - Pantalla Módulos: crear uno desde cero, ocultarlo del menú y eliminarlo. Solo para ADMIN y en bases propias; los datos llegan de api/modulos.php.

const MODULOS_ICONOS = ['box', 'box-seam', 'people', 'person', 'person-badge', 'building', 'house', 'shop', 'truck', 'car-front', 'tools', 'wrench', 'gear', 'cart', 'bag', 'tag', 'cash-coin',
    'credit-card', 'receipt', 'file-text', 'folder', 'clipboard-check', 'journal-text', 'book', 'calendar-event', 'clock', 'geo-alt', 'telephone', 'envelope', 'heart-pulse', 'capsule', 'star', 'flag', 'list-ul'];

class Modulos {
    constructor() { this.pedido = 0; }

    itemMenu(clase, grupo = '') {
        if (window.CONFIGURACION_SISTEMA?.sistema?.basePropia !== 'true' || !auth.obtenerSesion()?.es_super_admin) return '';
        return `<a href="#" class="${clase}" data-modulo="modulos" data-grupo="${grupo}" onclick="${grupo ? `cerrarOtrosMenus('${grupo}'); ` : ''}cargarModuloMenu('modulos'); document.getElementById('sidebar-wrapper')?.classList.remove('show');
            document.getElementById('navbarContent')?.classList.remove('show'); return false;"><i class="bi bi-grid me-2"></i><span>Módulos</span></a>`;
    }

    async llamar(metodo = 'GET', cuerpo = null, consulta = '') {
        const respuesta = await fetch('api/modulos.php' + consulta, {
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
        this.marcar();
        contenido.innerHTML = '<div class="modulos"><div class="text-center text-muted p-5"><div class="spinner-border" role="status"></div><div class="mt-2">Cargando los módulos...</div></div></div>';
        this.contenedor = contenido.firstElementChild;
        const { contenedor } = this;
        try {
            const datos = await this.llamar();
            if (pedido !== this.pedido || !contenedor.isConnected) return; // se abrió otra pantalla mientras cargaba
            this.datos = datos;
            this.dibujar();
        } catch (error) {
            console.error('Módulos:', error);
            if (!contenedor.isConnected) return;
            contenedor.innerHTML = `<div class="alert alert-warning m-3">${panelInicio.escapar(error.message)}
                <button type="button" class="btn btn-sm btn-outline-dark ms-2" onclick="modulos.abrir()">Reintentar</button></div>`;
        }
    }

    marcar() { document.querySelectorAll('[data-modulo]').forEach(i => i.classList.toggle('active', i.dataset.modulo === 'modulos')); }

    dibujar() {
        const h = panelInicio.escapar;
        let grupo;
        this.contenedor.innerHTML = `<div class="roles-tarjeta"><div class="bootstrap-table"><div class="fixed-table-toolbar"><div class="module-toolbar">
                <div class="module-toolbar-info"><i class="bi bi-grid module-toolbar-icon"></i><div class="module-toolbar-text"><span class="module-toolbar-title">Módulos</span></div></div>
                <button type="button" class="btn btn-primary btn-sm ms-auto" data-nuevo><i class="bi bi-plus-lg me-1"></i>Nuevo módulo</button></div></div></div>
            <div class="roles-tabla"><table class="table table-sm"><tbody>${this.datos.modulos.map(m => {
                const titulo = m.grupo === grupo ? '' : `<tr class="roles-grupo"><th colspan="2">${h(m.grupo || 'Fuera del menú')}</th></tr>`;
                grupo = m.grupo;
                const vecinos = this.datos.modulos.filter(x => x.visible !== null && x.grupo_codigo === m.grupo_codigo), i = vecinos.indexOf(m);
                const boton = (accion, icono, texto, clase = 'secondary', inactivo = false) => `<button type="button" class="btn btn-sm btn-outline-${clase}" data-accion="${accion}" aria-label="${texto} ${h(m.nombre)}" title="${texto}" ${inactivo ? 'disabled' : ''}><i class="bi bi-${icono}"></i></button>`;
                return `${titulo}<tr data-codigo="${h(m.codigo)}"><th scope="row"><i class="${h(m.icono)} me-2"></i>${h(m.nombre)}${m.visible === false ? ' <span class="badge text-bg-secondary">Oculto</span>' : ''}</th>
                    <td class="modulos-acciones">${boton('disenar', 'columns-gap', 'Diseñar')}${boton('editar', 'pencil', 'Editar')}${i < 0 ? '' : boton('subir', 'arrow-up', 'Subir', 'secondary', !i) + boton('bajar', 'arrow-down', 'Bajar', 'secondary', i === vecinos.length - 1)}${m.visible === null ? '' : m.visible ? boton('ocultar', 'eye-slash', 'Ocultar del menú') : boton('mostrar', 'eye', 'Mostrar en el menú')}${boton('eliminar', 'trash3', 'Eliminar', 'danger')}</td></tr>`;
            }).join('')}</tbody></table></div></div>`;
        this.contenedor.onclick = e => {
            if (e.target.closest('[data-nuevo]')) return this.pedir();
            const boton = e.target.closest('[data-accion]');
            if (!boton) return;
            const m = this.datos.modulos.find(x => x.codigo === boton.closest('[data-codigo]').dataset.codigo);
            if (boton.dataset.accion === 'disenar') { cargarModuloMenu(m.codigo); disenador.abrir(m.codigo); }
            else if (boton.dataset.accion === 'eliminar') this.eliminar(m);
            else if (boton.dataset.accion === 'editar') this.pedir(m);
            else if (boton.dataset.accion === 'subir' || boton.dataset.accion === 'bajar') this.cambiar(() => this.llamar('PATCH', { codigo: m.codigo, paso: boton.dataset.accion === 'subir' ? -1 : 1 }), 'Orden cambiado');
            else this.mostrar(m, boton.dataset.accion === 'mostrar');
        };
    }

    /** El menú cambia al momento para quien lo hizo; las demás personas lo ven al recargar. */
    recibir({ menu, codigo, modulo, presentacion }) {
        CONFIGURACION_SISTEMA.estructuraMenu = menu;
        if (modulo) CONFIGURACION_SISTEMA.modulos[codigo] = { ...modulo, disenable: true, generico: true };
        if (presentacion) Object.assign(CONFIGURACION_SISTEMA.modulos[codigo] || {}, presentacion);
        const lateral = document.querySelector('#sidebar-wrapper .list-group'), movil = document.getElementById('menu-movil');
        const abiertos = [...document.querySelectorAll('.submenu-collapse.show')].map(x => x.id);
        lateral.innerHTML = generadorHTML.generarMenuLateral();
        if (movil) movil.innerHTML = generadorHTML.generarMenuLateralParaNavbar();
        lateral.querySelectorAll('.submenu-collapse').forEach(x => {
            const abierto = abiertos.includes(x.id), boton = x.previousElementSibling;
            x.classList.toggle('show', abierto);
            boton.classList.toggle('collapsed', !abierto);
            boton.setAttribute('aria-expanded', abierto);
        });
    }

    async cambiar(accion, mensaje) {
        this.contenedor.inert = true;
        try {
            this.recibir(await accion());
            mostrarNotificacion(mensaje, 'success');
            await this.abrir();
        } catch (error) {
            mostrarNotificacion(panelInicio.escapar(error.message), 'error', { duracion: 12000 });
        } finally {
            this.contenedor.inert = false;
        }
    }

    mostrar(m, visible) {
        const nombre = panelInicio.escapar(m.nombre);
        return this.cambiar(() => this.llamar('PATCH', { codigo: m.codigo, visible }), visible ? `${nombre} vuelve a estar en el menú` : `${nombre} ya no está en el menú. Sus registros se conservan`);
    }

    async eliminar(m) {
        const h = panelInicio.escapar, consulta = c => `?${c}=${encodeURIComponent(m.codigo)}`;
        let usos;
        try {
            ({ usos } = await this.llamar('GET', null, consulta('usos')));
        } catch (error) {
            return mostrarNotificacion(h(error.message), 'error');
        }
        const fila = [...this.contenedor.querySelectorAll('[data-codigo]')].find(x => x.dataset.codigo === m.codigo);
        this.contenedor.querySelector('.modulos-usos')?.remove();
        if (usos.length) {
            fila?.insertAdjacentHTML('afterend', `<tr class="modulos-usos" data-codigo="${h(m.codigo)}"><td colspan="2"><div class="alert alert-warning mb-0" role="status">${h(m.nombre)} no se puede eliminar porque está en uso:
                <ul class="mb-2">${usos.map(u => `<li>${h(u)}</li>`).join('')}</ul>${m.visible ? '<button type="button" class="btn btn-sm btn-outline-dark" data-accion="ocultar">Ocultarlo del menú</button>' : ''}</div></td></tr>`);
            return;
        }
        if (!await window.sistemaNotificaciones.confirmacion(`¿Eliminar el módulo ${h(m.nombre)}? No tiene registros y nada lo usa. Se borra de la base de datos con sus campos y sus permisos, y no se puede recuperar.`)) return;
        await this.cambiar(async () => {
            const datos = await this.llamar('DELETE', null, consulta('codigo'));
            delete CONFIGURACION_SISTEMA.modulos[m.codigo];
            return datos;
        }, 'Módulo eliminado');
    }

    // ---------------------------------------------------------------- Nuevo

    paleta(elegido = 'bi bi-' + MODULOS_ICONOS[0]) {
        const iconos = MODULOS_ICONOS.map(x => 'bi bi-' + x);
        if (!iconos.includes(elegido)) iconos.unshift(elegido);
        return `<fieldset class="mt-3"><legend class="form-label fs-6">Ícono</legend><div class="modulos-iconos">${iconos.map(x =>
            `<label title="${x.slice(6)}"><input type="radio" name="icono" value="${panelInicio.escapar(x)}" aria-label="${x.slice(6)}" ${x === elegido ? 'checked' : ''}><i class="${panelInicio.escapar(x)}"></i></label>`).join('')}</div></fieldset>`;
    }

    /** Crear un módulo, o cambiar cómo se presenta $m. */
    pedir(m = null) {
        const h = panelInicio.escapar, v = x => m ? `value="${h(m[x])}"` : '';
        this.modal?.remove();
        this.modal = document.createElement('div');
        Object.assign(this.modal, { className: 'modal fade', id: 'modalModulo', tabIndex: -1 });
        this.modal.setAttribute('aria-labelledby', 'modalModuloTitulo');
        this.modal.innerHTML = `<div class="modal-dialog"><form class="modal-content" novalidate>
            <div class="modal-header"><h5 class="modal-title" id="modalModuloTitulo">${m ? h(m.nombre) : 'Nuevo módulo'}</h5><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Cerrar"></button></div>
            <div class="modal-body">
                <label class="form-label" for="modulo-nombre">Nombre, como se verá en el menú</label>
                <input id="modulo-nombre" name="nombre" class="form-control mb-3" maxlength="60" autocomplete="off" placeholder="Proveedores" ${v('nombre')}>
                <label class="form-label" for="modulo-singular">Un registro se llama</label>
                <div class="input-group mb-3"><select name="genero" class="form-select modulos-genero" aria-label="Un o una"><option value="M">Un</option><option value="F" ${m && String(m.genero).toUpperCase().startsWith('F') ? 'selected' : ''}>Una</option></select>
                    <input id="modulo-singular" name="singular" class="form-control" maxlength="60" autocomplete="off" placeholder="Proveedor" ${v('singular')}></div>
                <div ${m && m.visible === null ? 'hidden' : ''}><label class="form-label" for="modulo-grupo">Grupo del menú</label>
                <select id="modulo-grupo" name="grupo" class="form-select">${this.datos.grupos.map(g => `<option value="${h(g.codigo)}" ${m?.grupo_codigo === g.codigo ? 'selected' : ''}>${h(g.nombre)}</option>`).join('')}<option value="">Crear un grupo nuevo</option></select>
                <input name="grupoNuevo" class="form-control mt-2" maxlength="60" autocomplete="off" aria-label="Nombre del grupo nuevo" placeholder="Nombre del grupo" hidden></div>
                ${this.paleta(m?.icono)}
                <p class="disenador-pista mt-3 mb-0">${m ? 'Cambia para todos. Los registros, los campos y los permisos siguen igual.' : 'Se crea vacío y se abre para agregarle los campos. Lo ve solo el administrador hasta que se den permisos en Roles.'}</p></div>
            <div class="modal-footer"><button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancelar</button><button type="submit" class="btn btn-primary">${m ? 'Guardar' : 'Crear'}</button></div></form></div>`;
        document.body.append(this.modal);
        const form = this.modal.querySelector('form'), campos = form.elements, nuevo = () => { campos.grupoNuevo.hidden = campos.grupo.value !== ''; };
        campos.grupo.onchange = nuevo;
        nuevo();
        form.onsubmit = e => { e.preventDefault(); this.crear(form, m); };
        this.modal.addEventListener('shown.bs.modal', () => campos.nombre.focus());
        bootstrap.Modal.getOrCreateInstance(this.modal).show();
    }

    async crear(form, m) {
        const { grupo, grupoNuevo, ...datos } = Object.fromEntries(new FormData(form)), boton = form.querySelector('[type=submit]');
        const falta = ['nombre', 'singular', ...(grupo ? [] : ['grupoNuevo'])].find(c => !form.elements[c].value.trim());
        if (falta) {
            form.elements[falta].focus();
            return mostrarNotificacion({ nombre: 'Falta el nombre', singular: 'Falta cómo se llama un registro', grupoNuevo: 'Falta el nombre del grupo' }[falta], 'warning');
        }
        boton.disabled = true;
        try {
            const r = await this.llamar(m ? 'PATCH' : 'POST', { ...datos, ...(grupo ? { grupo } : { grupoNuevo }), ...(m && { codigo: m.codigo }) });
            this.recibir(r);
            bootstrap.Modal.getInstance(this.modal).hide();
            if (m) {
                mostrarNotificacion('Módulo actualizado', 'success');
                return this.abrir();
            }
            await disenador.empezar(r.codigo);
        } catch (error) {
            boton.disabled = false;
            mostrarNotificacion(panelInicio.escapar(error.message), 'error');
        }
    }
}

window.modulos = new Modulos();
