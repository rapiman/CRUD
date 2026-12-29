// archivos.js - Pestaña de la ficha con los archivos de un registro: exámenes, fotos, documentos. Usa api/archivos.php.
// Se activa con una pestaña { "nombre": "Archivos", "archivos": true } en la ficha del módulo, en el JSON del tenant.
// Se suben y eliminan al momento, sin esperar el Guardar de la ficha.

const ARCHIVOS_MAXIMO_MB = 10; // igual que en config/Archivos.php
const ARCHIVOS_ACEPTA = '.pdf,.jpg,.jpeg,.png,.webp,.docx,.xlsx';
const ARCHIVOS_ICONOS = [[/pdf$/, 'bi-file-earmark-pdf'], [/^image/, 'bi-file-earmark-image'], [/word/, 'bi-file-earmark-word'], [/sheet/, 'bi-file-earmark-excel']];

class ArchivosRegistro {
    montar(panel, modulo, registroId) {
        const vista = { panel, modulo, registroId, lista: [] };
        const sube = auth.tienePermiso(modulo, 'editar');
        panel.innerHTML = `<div class="archivos">
            ${sube ? `<div class="archivos-agregar">
                <button type="button" class="btn btn-primary btn-sm" data-agregar><i class="bi bi-paperclip me-1"></i>Agregar archivos</button>
                <input type="file" multiple hidden accept="${ARCHIVOS_ACEPTA}" aria-label="Agregar archivos">
                <span class="text-muted small">PDF, imágenes, Word o Excel, hasta ${ARCHIVOS_MAXIMO_MB} MB cada uno. Se guardan al momento.</span></div>` : ''}
            <div class="archivos-lista" aria-live="polite"><p class="text-muted mb-0">Cargando...</p></div></div>`;
        if (sube) {
            const campo = panel.querySelector('input[type=file]');
            panel.querySelector('[data-agregar]').onclick = () => campo.click();
            campo.onchange = () => { const elegidos = [...campo.files]; campo.value = ''; this.subir(vista, elegidos); };
        }
        panel.querySelector('.archivos-lista').onclick = e => {
            const boton = e.target.closest('button');
            if (!boton) return;
            if ('reintentar' in boton.dataset) return this.cargar(vista);
            const archivo = vista.lista.find(a => a.id == boton.closest('[data-id]').dataset.id);
            if ('eliminar' in boton.dataset) this.eliminar(vista, archivo); else this.abrir(vista, archivo, 'descargar' in boton.dataset);
        };
        return this.cargar(vista);
    }

    /** Respuesta de la API; lanza un error con su mensaje si no resultó. */
    async pedir(vista, opciones = {}, id = null) {
        const parametros = new URLSearchParams({ modulo: vista.modulo, registro_id: vista.registroId, ...(id && { id }) });
        const respuesta = await fetch('api/archivos.php?' + parametros, { ...opciones, headers: auth.headersSesion() });
        if (respuesta.status === 401) auth.manejarSesionInvalida();
        if (!respuesta.ok) throw new Error((await respuesta.json().catch(() => null))?.message || `Error ${respuesta.status}`);
        return respuesta;
    }

    async cargar(vista) {
        const lista = vista.panel.querySelector('.archivos-lista'), h = panelInicio.escapar;
        try {
            vista.lista = (await (await this.pedir(vista)).json()).data;
            lista.innerHTML = vista.lista.map(a => this.fila(a)).join('') || '<p class="text-muted mb-0">Este registro no tiene archivos</p>';
        } catch (error) {
            console.error('Archivos:', error);
            lista.innerHTML = `<div class="alert alert-warning mb-0">${h(error.message)}
                <button type="button" class="btn btn-sm btn-outline-dark ms-2" data-reintentar>Reintentar</button></div>`;
        }
    }

    fila(a) {
        const h = panelInicio.escapar, icono = ARCHIVOS_ICONOS.find(([tipo]) => tipo.test(a.tipo))?.[1] || 'bi-file-earmark';
        const fecha = new Date(a.creado).toLocaleString('es-CL', { dateStyle: 'short', timeStyle: 'short', hour12: false });
        const tamano = a.tamano < 1048576 ? `${Math.max(1, Math.round(a.tamano / 1024))} KB` : `${(a.tamano / 1048576).toFixed(1).replace('.', ',')} MB`;
        const boton = (accion, icono, texto, clase) => `<button type="button" class="btn btn-sm ${clase}" data-${accion} title="${texto}" aria-label="${texto} ${h(a.nombre)}"><i class="bi ${icono}"></i></button>`;
        return `<div class="archivos-fila" data-id="${a.id}"><i class="bi ${icono} archivos-icono"></i>
            <div class="archivos-datos"><button type="button" class="archivos-nombre" data-abrir>${h(a.nombre)}</button>
                <div>${tamano} · ${h(a.usuario)}, ${h(fecha)}</div></div>
            ${boton('descargar', 'bi-download', 'Descargar', 'btn-outline-secondary')}
            ${a.puedeEliminar ? boton('eliminar', 'bi-trash3', 'Eliminar', 'btn-outline-danger') : ''}</div>`;
    }

    async subir(vista, elegidos) {
        if (!elegidos.length) return;
        const boton = vista.panel.querySelector('[data-agregar]'), texto = boton.innerHTML, fallas = [];
        boton.disabled = true;
        for (const [i, archivo] of elegidos.entries()) {
            boton.textContent = elegidos.length > 1 ? `Subiendo ${i + 1} de ${elegidos.length}...` : 'Subiendo...';
            try {
                if (archivo.size > ARCHIVOS_MAXIMO_MB * 1048576) throw new Error(`supera los ${ARCHIVOS_MAXIMO_MB} MB`);
                const body = new FormData();
                body.append('archivo', archivo);
                await this.pedir(vista, { method: 'POST', body });
            } catch (error) {
                fallas.push(`${archivo.name}: ${error.message}`);
            }
        }
        boton.innerHTML = texto;
        boton.disabled = false;
        const subidos = elegidos.length - fallas.length;
        if (subidos) mostrarNotificacion(subidos === 1 ? 'Archivo agregado' : `${subidos} archivos agregados`, 'success');
        fallas.forEach(f => mostrarNotificacion('No se agregó ' + panelInicio.escapar(f), 'error'));
        await this.cargar(vista);
    }

    /** Las imágenes y los PDF se ven en otra pestaña del navegador; lo demás se descarga. */
    async abrir(vista, archivo, descargar) {
        // La pestaña se abre antes de pedir el archivo: después, el navegador la bloquearía
        const ventana = !descargar && /^image|pdf$/.test(archivo.tipo) ? window.open('', '_blank') : null;
        try {
            const url = URL.createObjectURL(await (await this.pedir(vista, {}, archivo.id)).blob());
            if (ventana) {
                ventana.location = url;
            } else {
                const enlace = Object.assign(document.createElement('a'), { href: url, download: archivo.nombre });
                document.body.append(enlace);
                enlace.click();
                enlace.remove();
            }
            setTimeout(() => URL.revokeObjectURL(url), 60000);
        } catch (error) {
            ventana?.close();
            mostrarNotificacion(`No se pudo abrir ${panelInicio.escapar(archivo.nombre)}: ${panelInicio.escapar(error.message)}`, 'error');
        }
    }

    async eliminar(vista, archivo) {
        if (!await window.sistemaNotificaciones.confirmacion(`¿Eliminar el archivo ${panelInicio.escapar(archivo.nombre)}?`)) return;
        try {
            await this.pedir(vista, { method: 'DELETE' }, archivo.id);
            mostrarNotificacion('Archivo eliminado', 'success');
        } catch (error) {
            mostrarNotificacion('No se pudo eliminar: ' + panelInicio.escapar(error.message), 'error');
        }
        await this.cargar(vista);
    }
}

window.archivosRegistro = new ArchivosRegistro();
