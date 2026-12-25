// estados.js - Estados con aprobación de un registro: botones para cambiarlo, pestaña Estados y bloqueo en pantalla. Usa api/estados.php.
// Se activan con "estados" en el módulo, en el JSON del tenant. Lo que se puede hacer lo decide el servidor; aquí solo se evita ofrecer lo que rechazaría.

class Estados {
    /** Definición del módulo, o undefined si no tiene estados. */
    definicion(modulo) {
        this.definiciones ??= JSON.parse(window.CONFIGURACION_SISTEMA?.sistema?.estados || '{}');
        return this.definiciones[modulo];
    }

    /** El registro, o la fila del listado, está en un estado donde no se modifica ni se elimina. */
    bloqueado(modulo, registro) {
        const def = registro && this.definicion(modulo);
        return !!def && def.bloqueados.includes(registro[def.campo]);
    }

    /** Celda del listado: el estado, con un candado si está bloqueado. */
    celda(modulo, valor) {
        const candado = this.bloqueado(modulo, { [this.definicion(modulo).campo]: valor });
        return `${panelInicio.escapar(valor ?? '')}${candado ? ' <i class="bi bi-lock text-muted" title="No se puede modificar" aria-label="No se puede modificar"></i>' : ''}`;
    }

    async pedir(modulo, id, cuerpo = null) {
        const respuesta = await fetch('api/estados.php?' + new URLSearchParams({ modulo, registro_id: id }), {
            method: cuerpo ? 'POST' : 'GET', headers: auth.headersSesion({ 'Content-Type': 'application/json' }), body: cuerpo && JSON.stringify(cuerpo)
        });
        if (respuesta.status === 401) auth.manejarSesionInvalida();
        const r = await respuesta.json().catch(() => null);
        if (!r?.success) throw new Error(r?.message || `Error ${respuesta.status}`);
        return r.data;
    }

    // ---------------------------------------------------------------- Botones

    /** Pone en "lugar" los cambios que puede hacer la persona. sinGuardar() dice si hay algo escrito en el formulario; alCambiar() vuelve a abrir el registro. */
    async botones(lugar, modulo, id, sinGuardar, alCambiar) {
        const h = panelInicio.escapar;
        try {
            const { cambios, ultimo } = await this.pedir(modulo, id);
            lugar.innerHTML = cambios.map(c => `<button type="button" class="btn btn-sm btn-outline-primary" data-cambio="${h(c.codigo)}"
                ${c.impedido ? `disabled title="${h(c.impedido)}"` : `title="Pasa a ${h(c.a)}"`}>${h(c.nombre)}</button>`).join('');
            lugar.querySelectorAll('[data-cambio]').forEach(b => {
                b.onclick = () => {
                    if (sinGuardar()) return mostrarNotificacion('Hay cambios sin guardar. Primero hay que guardarlos', 'warning');
                    this.confirmar(modulo, id, cambios.find(c => c.codigo === b.dataset.cambio), ultimo, alCambiar);
                };
            });
        } catch (error) {
            console.error('Estados:', error);
            lugar.innerHTML = `<span class="text-danger small">${h(error.message)}</span>`;
        }
    }

    confirmar(modulo, id, cambio, ultimo, alCambiar) {
        const h = panelInicio.escapar;
        const modal = document.createElement('div');
        modal.className = 'modal fade';
        modal.id = 'modalEstado';
        modal.tabIndex = -1;
        modal.setAttribute('aria-labelledby', 'modalEstadoTitulo');
        modal.innerHTML = `<div class="modal-dialog"><form class="modal-content" novalidate>
            <div class="modal-header"><h5 class="modal-title" id="modalEstadoTitulo">${h(cambio.nombre)}</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Cerrar"></button></div>
            <div class="modal-body"><p>Pasa al estado <strong>${h(cambio.a)}</strong>${this.bloqueado(modulo, { [this.definicion(modulo).campo]: cambio.a }) ? ', donde no se puede modificar' : ''}.</p>
                <label class="form-label" for="estado-comentario">Comentario${cambio.comentario ? ' *' : ' (opcional)'}</label>
                <textarea class="form-control" id="estado-comentario" rows="3" maxlength="1000"></textarea>
                <div class="text-danger small mt-2" role="alert"></div></div>
            <div class="modal-footer"><button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancelar</button>
                <button type="submit" class="btn btn-primary">${h(cambio.nombre)}</button></div></form></div>`;
        document.body.append(modal);
        const ventana = new bootstrap.Modal(modal), texto = modal.querySelector('textarea'), aviso = modal.querySelector('[role=alert]'), boton = modal.querySelector('[type=submit]');
        let hecho = false;
        modal.addEventListener('shown.bs.modal', () => texto.focus());
        modal.addEventListener('hidden.bs.modal', () => { modal.remove(); if (hecho) alCambiar(); });
        modal.querySelector('form').onsubmit = async e => {
            e.preventDefault();
            if (cambio.comentario && !texto.value.trim()) {
                aviso.textContent = 'Falta el comentario';
                return texto.focus();
            }
            boton.disabled = true;
            aviso.textContent = '';
            try {
                const { estado } = await this.pedir(modulo, id, { cambio: cambio.codigo, comentario: texto.value, ultimo });
                mostrarNotificacion(`Estado: ${h(estado)}`, 'success');
                hecho = true;
                ventana.hide();
            } catch (error) {
                aviso.textContent = error.message;
                boton.disabled = false;
            }
        };
        ventana.show();
    }

    // ---------------------------------------------------------------- Pestaña Estados

    async montar(panel, modulo, id) {
        const h = panelInicio.escapar;
        panel.innerHTML = '<p class="text-muted mb-0">Cargando...</p>';
        try {
            const { historial } = await this.pedir(modulo, id);
            panel.innerHTML = historial.map(m => `<article class="estados-fila">
                <header><strong>${h(m.nombre)}</strong> <span>${m.de ? `${h(m.de)} <i class="bi bi-arrow-right" aria-label="a"></i> ` : ''}${h(m.a)}</span>
                    <span class="text-muted">${h(m.usuario)}, ${h(new Date(m.fecha).toLocaleString('es-CL', { dateStyle: 'short', timeStyle: 'short', hour12: false }))}</span></header>
                ${m.comentario ? `<p>${h(m.comentario)}</p>` : ''}</article>`).join('')
                || '<p class="text-muted mb-0">Sin cambios de estado desde que se activaron</p>';
        } catch (error) {
            console.error('Estados:', error);
            panel.innerHTML = `<div class="alert alert-warning mb-0">${h(error.message)}
                <button type="button" class="btn btn-sm btn-outline-dark ms-2" data-reintentar>Reintentar</button></div>`;
            panel.querySelector('[data-reintentar]').onclick = () => this.montar(panel, modulo, id);
        }
    }
}

window.estados = new Estados();
