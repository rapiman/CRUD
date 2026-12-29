// auditoria.js - Consulta de la auditoría: quién cambió qué y cuándo. Los datos llegan de api/auditoria.php.
// Se activa con "auditoria" en el JSON del tenant. Con el permiso "auditoria" de un módulo se ve la de ese módulo; ADMIN ve todo.
// montar() dibuja la lista en cualquier contenedor, por ejemplo una pestaña: auditoria.montar(panel, { modulo: 'mascotas', registro_id: 5 })

const AUDITORIA_ACCIONES = {
    crear: ['Creó', 'success'], modificar: ['Modificó', 'primary'], eliminar: ['Eliminó', 'danger'],
    exportar: ['Exportó', 'secondary'], importar: ['Importó', 'success'], iniciar_sesion: ['Inició sesión', 'secondary'], acceso_fallido: ['Acceso fallido', 'warning']
};
const AUDITORIA_USUARIO = { username: 'Usuario', password: 'Contraseña', rol: 'Rol', activo: 'Activo', email: 'Correo', telefono: 'Teléfono' };

class Auditoria {
    disponible(modulo) {
        return window.CONFIGURACION_SISTEMA?.sistema?.auditoria === 'true' && auth.tienePermiso(modulo, 'auditoria');
    }

    /** Botón de la barra del listado. */
    boton(modulo) {
        if (!this.disponible(modulo)) return '';
        return `<button type="button" class="btn btn-sm auditoria-boton" onclick="auditoria.abrir({ modulo: '${modulo}' })" title="Auditoría" aria-label="Auditoría"><i class="bi bi-clock-history"></i></button>`;
    }

    /** Entrada del menú con todo, incluidos los inicios de sesión: solo ADMIN. */
    itemMenu(clase) {
        if (window.CONFIGURACION_SISTEMA?.sistema?.auditoria !== 'true' || !auth.obtenerSesion()?.es_super_admin) return '';
        return `<a href="#" class="${clase}" onclick="auditoria.abrir(); document.getElementById('sidebar-wrapper')?.classList.remove('show');
            document.getElementById('navbarContent')?.classList.remove('show'); return false;"><i class="bi bi-clock-history me-2"></i><span>Auditoría</span></a>`;
    }

    abrir(filtro = {}) {
        if (!this.modal) {
            this.modal = document.createElement('div');
            this.modal.className = 'modal fade';
            this.modal.id = 'modalAuditoria';
            this.modal.tabIndex = -1;
            this.modal.setAttribute('aria-labelledby', 'modalAuditoriaTitulo');
            document.body.append(this.modal);
        }
        const h = panelInicio.escapar, modulo = this.modulos()[filtro.modulo];
        this.modal.innerHTML = `<div class="modal-dialog modal-xl modal-dialog-scrollable modal-fullscreen-md-down"><div class="modal-content">
            <div class="modal-header"><h5 class="modal-title" id="modalAuditoriaTitulo">Auditoría${modulo ? ` de ${h(modulo.plural)}` : ''}</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Cerrar"></button></div>
            <div class="modal-body"></div></div></div>`;
        this.montar(this.modal.querySelector('.modal-body'), filtro);
        bootstrap.Modal.getOrCreateInstance(this.modal).show();
    }

    modulos() { return window.CONFIGURACION_SISTEMA?.modulos || {}; }

    /** fijo: { modulo, registro_id }, lo que no se puede cambiar en los filtros. */
    montar(contenedor, fijo = {}) {
        const h = panelInicio.escapar;
        const opciones = lista => lista.map(([v, t]) => `<option value="${h(v)}">${h(t)}</option>`).join('');
        const conModulo = Object.entries(this.modulos()).filter(([m, c]) => this.enMenu(m) && this.disponible(m));
        contenedor.innerHTML = `<div class="auditoria">
            <form class="auditoria-filtros">
                ${fijo.modulo ? '' : `<label>Módulo<select name="modulo" class="form-select form-select-sm"><option value="">Todos</option>${opciones([...conModulo.map(([m, c]) => [m, c.plural]), ...(auth.obtenerSesion()?.es_super_admin ? [['roles', 'Roles'], ...(window.CONFIGURACION_SISTEMA?.sistema?.api === 'true' ? [['acceso_ia', 'Tokens de IA']] : [])] : [])])}</select></label>`}
                <label>Acción<select name="accion" class="form-select form-select-sm"><option value="">Todas</option>${opciones(Object.entries(AUDITORIA_ACCIONES)
                    .filter(([a]) => !fijo.modulo || !['iniciar_sesion', 'acceso_fallido'].includes(a)).filter(([a]) => !fijo.registro_id || !['exportar', 'importar'].includes(a)).map(([a, [t]]) => [a, t]))}</select></label>
                <label>Usuario<input name="usuario" class="form-control form-control-sm" autocomplete="off" maxlength="50"></label>
                <label>Desde<input type="date" name="desde" class="form-control form-control-sm"></label>
                <label>Hasta<input type="date" name="hasta" class="form-control form-control-sm"></label>
            </form>
            <div class="auditoria-operacion" hidden><span>Todo lo que cambió en la misma operación</span>
                <button type="button" class="btn btn-sm btn-link" data-quitar-operacion>Volver a la lista</button></div>
            <div class="auditoria-lista" aria-live="polite"></div>
            <button type="button" class="btn btn-sm btn-outline-secondary" data-mas hidden>Ver anteriores</button></div>`;
        const uno = s => contenedor.querySelector(s), form = uno('form');
        const estado = { contenedor, fijo, form, pedido: 0, operacion: null, ultimo: null };
        form.onsubmit = e => { e.preventDefault(); this.cargar(estado); };
        form.onchange = () => this.cargar(estado);
        uno('[data-mas]').onclick = () => this.cargar(estado, true);
        uno('[data-quitar-operacion]').onclick = () => { estado.operacion = null; this.cargar(estado); };
        uno('.auditoria-lista').onclick = e => {
            const boton = e.target.closest('[data-operacion]');
            if (boton) { estado.operacion = boton.dataset.operacion; this.cargar(estado); }
            if (e.target.closest('[data-reintentar]')) this.cargar(estado);
        };
        return this.cargar(estado);
    }

    enMenu(modulo) {
        return (window.CONFIGURACION_SISTEMA?.estructuraMenu || []).some(g => g.submenus.includes(modulo));
    }

    async cargar(estado, seguir = false) {
        const { contenedor, form, fijo } = estado, pedido = ++estado.pedido;
        const lista = contenedor.querySelector('.auditoria-lista'), mas = contenedor.querySelector('[data-mas]');
        const parametros = new URLSearchParams(estado.operacion ? { operacion_id: estado.operacion }
            : { ...Object.fromEntries([...new FormData(form)].filter(([, v]) => v.trim() !== '')), ...fijo });
        if (seguir) parametros.set('antes_de', estado.ultimo);
        form.hidden = !!estado.operacion;
        contenedor.querySelector('.auditoria-operacion').hidden = !estado.operacion;
        mas.disabled = true;
        if (!seguir) lista.innerHTML = '<p class="text-muted p-3 mb-0">Cargando...</p>';
        try {
            const respuesta = await fetch('api/auditoria.php?' + parametros, { headers: auth.headersSesion() });
            if (respuesta.status === 401) return auth.manejarSesionInvalida();
            const cuerpo = await respuesta.json();
            if (!cuerpo.success) throw new Error(cuerpo.message);
            if (pedido !== estado.pedido) return;
            const { filas, nombres, hayMas } = cuerpo.data;
            const html = filas.map(f => this.fila(f, nombres, !!estado.operacion)).join('');
            if (seguir) lista.insertAdjacentHTML('beforeend', html);
            else lista.innerHTML = html || '<p class="text-muted p-3 mb-0">No hay nada anotado con esos filtros</p>';
            if (filas.length) estado.ultimo = filas[filas.length - 1].id;
            mas.hidden = !hayMas;
        } catch (error) {
            console.error('Auditoría:', error);
            if (pedido !== estado.pedido) return;
            if (seguir) mostrarNotificacion('No se pudieron cargar los anteriores: ' + panelInicio.escapar(error.message), 'error');
            else lista.innerHTML = `<div class="alert alert-warning mb-0">${panelInicio.escapar(error.message)}
                <button type="button" class="btn btn-sm btn-outline-dark ms-2" data-reintentar>Reintentar</button></div>`;
        } finally {
            mas.disabled = false;
        }
    }

    // ---------------------------------------------------------------- Dibujar

    fila(f, nombres, enOperacion) {
        const h = panelInicio.escapar, modulo = this.modulos()[f.modulo];
        const [accion, color] = AUDITORIA_ACCIONES[f.accion] || [f.accion, 'secondary'];
        const id = f.registro_llave ? configManager.nombreId(f.modulo, f.registro_llave) : `#${f.registro_id}`;
        const que = !f.modulo ? '' : f.modulo === 'diseno' ? `Diseño de ${f.registro}` : f.registro_id || f.registro_llave ? `${f.modulo === 'roles' ? 'Rol' : f.modulo === 'acceso_ia' ? 'Token de IA' : modulo?.singular || f.modulo} ${f.registro ? `${f.registro} (${id})` : id}` : modulo?.plural || f.modulo;
        const d = f.detalle || {};
        const detalle = f.accion === 'exportar' ? `${d.filas} registros${d.busqueda ? `, con la búsqueda "${d.busqueda}"` : ''}${d.filtrado ? ', con un filtro' : ''}` : f.accion === 'importar' ? `${d.creados} creados y ${d.actualizados} actualizados${d.archivo ? `, del archivo ${d.archivo}` : ''}` : d.motivo || d.navegador || '';
        return `<article class="auditoria-fila">
            <header><span class="badge text-bg-${color}">${h(accion)}</span> <strong>${h(que)}</strong>
                <span class="auditoria-quien">${h(f.usuario)}${f.rol ? ` (${h(f.rol)})` : ''}, ${h(f.fecha)}${f.origen === 'pantalla' ? '' : `, desde la ${h(f.origen)}`}${f.ip ? `, IP ${h(f.ip)}` : ''}</span>
                ${enOperacion || !['crear', 'modificar', 'eliminar', 'importar'].includes(f.accion) || ['usuarios', 'roles', 'diseno', 'acceso_ia'].includes(f.modulo) ? '' : `<button type="button" class="btn btn-sm btn-link" data-operacion="${f.operacion_id}">Ver la operación</button>`}</header>
            ${detalle ? `<p class="mb-0 text-muted">${h(detalle)}</p>` : ''}${this.cambios(f, nombres)}</article>`;
    }

    cambios(f, nombres) {
        const campos = [...new Set([...Object.keys(f.antes), ...Object.keys(f.despues)])].filter(c => c !== 'id');
        if (!campos.length) return '';
        const h = panelInicio.escapar, ambos = f.accion === 'modificar';
        const valor = (lado, campo) => h(this.valor(f.modulo, campo, lado[campo], nombres));
        // En una lista hija van solo las filas que se quitaron y las que se agregaron
        const filas = campos.map(c => `<tr><th scope="row">${h(this.etiqueta(f.modulo, c))}</th>
            ${ambos ? `<td>${valor(f.antes, c)}</td><td>${valor(f.despues, c)}</td>` : `<td>${valor(f.accion === 'crear' ? f.despues : f.antes, c)}</td>`}</tr>`);
        return `<table class="table table-sm auditoria-cambios">${ambos ? '<thead><tr><th scope="col">Campo</th><th scope="col">Antes</th><th scope="col">Después</th></tr></thead>' : ''}<tbody>${filas.join('')}</tbody></table>`;
    }

    campo(modulo, nombre) {
        return (this.modulos()[modulo]?.columnasFormulario || []).find(c => c.name === nombre);
    }

    etiqueta(modulo, nombre) {
        if (modulo === 'diseno' || modulo === 'acceso_ia') return nombre;
        if (modulo === 'roles' && nombre !== 'nombre') return `Permisos en ${this.modulos()[nombre]?.plural || nombre}`;
        return this.campo(modulo, nombre)?.label
            || (this.modulos()[modulo]?.columnasTablas || []).find(c => c.field === nombre)?.title
            || (modulo === 'usuarios' && AUDITORIA_USUARIO[nombre])
            || nombre.charAt(0).toUpperCase() + nombre.slice(1).replace(/_/g, ' ');
    }

    /** Texto de un valor: el nombre en vez del número, Sí o No, la fecha como se escribe. */
    valor(modulo, nombre, v, nombres) {
        if (v === null || v === undefined || v === '') return '—';
        const c = this.campo(modulo, nombre), o = c?.options;
        if (c?.type === 'relation-1n' && Array.isArray(v)) {
            return v.map(fila => Object.entries(fila).map(([k, x]) => `${this.etiqueta(o.moduloHijo, k)}: ${this.valor(o.moduloHijo, k, x, nombres)}`).join(', ')).join('\n');
        }
        if (o?.modulo) return [].concat(v).map(id => nombres[o.modulo]?.[id] ?? `#${id}`).join(', ');
        if (typeof v === 'boolean') return v ? 'Sí' : 'No';
        if (Array.isArray(o)) return o.find(x => String(x.value) === String(v))?.text ?? String(v);
        if (typeof v === 'object') return JSON.stringify(v);
        const fecha = /^(\d{4})-(\d\d)-(\d\d)(?:[T ](\d\d:\d\d))?/.exec(v);
        return fecha ? `${fecha[3]}-${fecha[2]}-${fecha[1]}${fecha[4] ? ' ' + fecha[4] : ''}` : String(v);
    }
}

window.auditoria = new Auditoria();
