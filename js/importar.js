// importar.js - Importar desde un Excel: plantilla, revisión y guardado. Una fila sin ID crea un registro; con ID, lo actualiza.
// El archivo se lee aquí (leer-excel.js); api/crud.php lo revisa, sin guardar, y lo guarda con las mismas reglas del formulario.

const IMPORTAR_MAXIMO = 2000; // el mismo de config/Importar.php
const IMPORTAR_TIPOS = ['text', 'email', 'tel', 'textarea', 'number', 'checkbox', 'date', 'time', 'datetime', 'select', 'ubicacion', 'relation-mm'];

class Importar {
    /** La persona puede importar y además crear o editar, y el módulo no exige algo que no cabe en una fila ni sus filas son de otro registro. La misma regla está en config/Importar.php. */
    disponible(modulo) {
        const modulos = window.CONFIGURACION_SISTEMA?.modulos || {}, m = modulos[modulo];
        if (!m?.tieneFormulario || ['usuarios', 'perfil_usuario'].includes(modulo)) return false;
        if (Object.values(modulos).some(o => (o.columnasFormulario || []).some(c => c.type === 'relation-1n' && c.options?.moduloHijo === modulo))) return false;
        const sirve = c => IMPORTAR_TIPOS.includes(c.type) && (!['select', 'relation-mm'].includes(c.type) || (Array.isArray(c.options) ? c.options.length > 0 : !!c.options));
        const campos = (m.columnasFormulario || []).filter(c => c.type !== 'solo_lectura' && c.name !== 'id' && !c.oculto && (!c.bloqueado || c.pedirAlCrear));
        return campos.some(sirve) && campos.every(c => sirve(c) || !c.required) && auth.tienePermiso(modulo, 'ver') && auth.tienePermiso(modulo, 'importar')
            && ['crear', 'editar'].some(a => auth.tienePermiso(modulo, a));
    }

    /** Botón de la barra del listado; comparte el estilo del de auditoría. */
    boton(modulo) {
        if (!this.disponible(modulo)) return '';
        return `<button type="button" class="btn btn-sm auditoria-boton" onclick="importar.abrir('${modulo}')" title="Importar desde Excel" aria-label="Importar desde Excel"><i class="bi bi-upload"></i></button>`;
    }

    abrir(modulo) {
        if (!this.modal) {
            this.modal = document.createElement('div');
            this.modal.className = 'modal fade';
            this.modal.id = 'modalImportar';
            this.modal.tabIndex = -1;
            this.modal.setAttribute('aria-labelledby', 'modalImportarTitulo');
            document.body.append(this.modal);
        }
        this.modulo = modulo;
        this.config = window.CONFIGURACION_SISTEMA.modulos[modulo];
        this.pedido = (this.pedido || 0) + 1; // una revisión de antes ya no se muestra
        const h = panelInicio.escapar;
        this.modal.innerHTML = `<div class="modal-dialog modal-lg modal-dialog-scrollable modal-fullscreen-md-down"><div class="modal-content">
            <div class="modal-header"><h5 class="modal-title" id="modalImportarTitulo">Importar ${h(this.config.plural)} desde Excel</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Cerrar"></button></div>
            <div class="modal-body">
                <p>La primera fila del archivo lleva los títulos de las columnas. Hasta ${IMPORTAR_MAXIMO.toLocaleString('es-CL')} filas.</p>
                <ul>${auth.tienePermiso(modulo, 'crear') ? '<li><strong>Crear:</strong> llenar la plantilla, con el ID vacío.</li>' : ''}
                    ${auth.tienePermiso(modulo, 'editar') ? `<li><strong>Actualizar:</strong> poner el ID del registro y solo lo que cambia. Sirve también el archivo del botón Excel del listado, que ya trae el ID. Una celda vacía no cambia nada.</li>` : ''}</ul>
                <div class="d-flex flex-wrap gap-2 mb-3">
                    <button type="button" class="btn btn-outline-secondary" data-plantilla><i class="bi bi-download me-1"></i>Descargar la plantilla</button>
                    <button type="button" class="btn btn-primary" data-elegir><i class="bi bi-file-earmark-excel me-1"></i>Elegir el archivo</button>
                    <input type="file" accept=".xlsx" hidden aria-label="Archivo de Excel">
                </div>
                <div data-resultado aria-live="polite"></div></div></div></div>`;
        const uno = s => this.modal.querySelector(s), entrada = uno('input[type=file]');
        uno('[data-plantilla]').onclick = e => this.plantilla(e.currentTarget);
        uno('[data-elegir]').onclick = () => entrada.click();
        entrada.onchange = () => {
            const archivo = entrada.files[0];
            entrada.value = ''; // así se puede elegir de nuevo el mismo archivo, ya corregido
            if (archivo) this.elegir(archivo);
        };
        bootstrap.Modal.getOrCreateInstance(this.modal).show();
    }

    get resultado() { return this.modal.querySelector('[data-resultado]'); }

    async llamar(accion, cuerpo) {
        const respuesta = await fetch(`${rutaApiModulo(this.modulo).url}?${new URLSearchParams({ module: this.modulo, importar: accion })}`, {
            method: cuerpo ? 'POST' : 'GET', headers: auth.headersSesion({ 'Content-Type': 'application/json' }), body: cuerpo && JSON.stringify(cuerpo)
        });
        if (respuesta.status === 401) { auth.manejarSesionInvalida(); throw new Error('Sesión vencida'); }
        return respuesta;
    }

    async plantilla(boton) {
        boton.disabled = true;
        try {
            const respuesta = await this.llamar('plantilla');
            if (!respuesta.ok || !(respuesta.headers.get('Content-Type') || '').includes('spreadsheetml')) {
                throw new Error((await respuesta.json().catch(() => ({}))).message || 'No se pudo descargar la plantilla');
            }
            const enlace = document.createElement('a');
            enlace.href = URL.createObjectURL(await respuesta.blob());
            enlace.download = `Plantilla ${this.config.plural.replace(/[\\/:*?"<>|]/g, ' ')}.xlsx`;
            document.body.append(enlace);
            enlace.click();
            enlace.remove();
            setTimeout(() => URL.revokeObjectURL(enlace.href), 60000);
        } catch (error) {
            mostrarNotificacion(panelInicio.escapar(error.message), 'error');
        } finally {
            boton.disabled = false;
        }
    }

    // ---------------------------------------------------------------- Revisar

    async elegir(archivo) {
        const pedido = ++this.pedido, vigente = () => pedido === this.pedido;
        this.espera(`Revisando ${archivo.name}...`);
        try {
            const { titulos, filas } = await leerExcel(await archivo.arrayBuffer());
            if (!filas.length) throw new Error('El archivo tiene los títulos, pero ninguna fila con datos');
            if (filas.length > IMPORTAR_MAXIMO) throw new Error(`El archivo tiene ${filas.length} filas y el máximo es ${IMPORTAR_MAXIMO}. Hay que dividirlo`);
            const datos = { archivo: archivo.name, titulos, filas };
            const cuerpo = await (await this.llamar('revisar', datos)).json();
            if (!vigente()) return;
            if (!cuerpo.success) throw new Error(cuerpo.message);
            this.mostrar(datos, cuerpo.data);
        } catch (error) {
            console.error('Importar:', error);
            if (vigente()) this.error(error.message);
        }
    }

    espera(texto) {
        this.resultado.innerHTML = `<p class="text-muted"><span class="spinner-border spinner-border-sm me-2"></span>${panelInicio.escapar(texto)}</p>`;
    }

    error(mensaje) {
        this.resultado.innerHTML = `<div class="alert alert-warning mb-0">${panelInicio.escapar(mensaje)}</div>`;
    }

    cantidad(n, uno, varios) { return `${n.toLocaleString('es-CL')} ${n === 1 ? uno : varios}`; }

    /** aviso: texto que va primero, cuando no se pudo guardar. */
    mostrar(datos, r, aviso = '') {
        const h = panelInicio.escapar, c = this.cantidad, { nuevos, cambios, errores, repetidas, ignoradas } = r, total = nuevos.length + cambios.length;
        const lineas = [`<strong>${h(datos.archivo)}</strong>: ${c(nuevos.length, 'registro nuevo', 'registros nuevos')}, ${c(cambios.length, 'actualizado', 'actualizados')} y ${c(errores.length, 'fila con problemas', 'filas con problemas')}. Todavía no se guarda nada.`];
        if (errores.length) lineas.push(`Se puede corregir el archivo y elegirlo de nuevo${total ? ', o importar solo las filas correctas' : ''}.`);
        if (r.sin_cambios) lineas.push(`${c(r.sin_cambios, 'fila no cambia nada', 'filas no cambian nada')} en su registro.`);
        if (ignoradas.length) lineas.push(`Columnas que no se usan: ${h(ignoradas.join(', '))}.`);
        const etiqueta = (color, texto) => `<span class="badge text-bg-${color}">${texto}</span>`;
        const porFila = lista => lista.sort((a, b) => a[0] - b[0]);
        // Primero lo que hay que corregir
        const filas = [...porFila(errores.map(e => [e.fila, etiqueta('danger', 'Problema'), e.problemas.map(p => h(p)).join('<br>')])),
            ...porFila([...cambios.map(x => [x.fila, etiqueta('primary', 'Actualiza'), `<strong>${h(x.registro)} (#${x.id})</strong>${x.campos.map(([campo, antes, despues]) =>
                `<br>${h(campo)}: <del class="text-muted">${h(antes || 'vacío')}</del> <i class="bi bi-arrow-right" aria-label="cambia a"></i> ${h(despues || 'vacío')}`).join('')}`]),
            ...nuevos.map(x => [x.fila, etiqueta('success', 'Crea'), h(x.registro)]),
            ...repetidas.map(x => [x.fila, etiqueta('secondary', 'Se omite'), x.igual_a ? `Es igual a la fila ${x.igual_a}` : 'Ya existe un registro igual'])])];
        const dibujar = lista => lista.map(([n, e, t]) => `<tr><th scope="row">${n}</th><td>${e}</td><td>${t}</td></tr>`).join(''), primeras = 200;
        this.resultado.innerHTML = `${aviso ? `<div class="alert alert-warning">${h(aviso)}</div>` : ''}${lineas.map(l => `<p class="mb-2">${l}</p>`).join('')}
            ${total ? `<button type="button" class="btn btn-success my-2" data-guardar><i class="bi bi-check-lg me-1"></i>${errores.length ? 'Importar solo' : 'Importar'} ${c(total, 'fila', 'filas')}</button>` : ''}
            ${filas.length ? `<div class="table-responsive"><table class="table table-sm"><thead><tr><th scope="col">Fila</th><th scope="col">Acción</th><th scope="col">Detalle</th></tr></thead>
                <tbody>${dibujar(filas.slice(0, primeras))}</tbody></table></div>
                ${filas.length > primeras ? `<button type="button" class="btn btn-sm btn-outline-secondary" data-todas>Ver las ${filas.length} filas</button>` : ''}` : ''}`;
        const uno = s => this.resultado.querySelector(s), guardar = uno('[data-guardar]'), todas = uno('[data-todas]');
        if (guardar) guardar.onclick = () => this.guardar(datos, r);
        if (todas) todas.onclick = () => { uno('tbody').innerHTML = dibujar(filas); todas.remove(); };
    }

    // ---------------------------------------------------------------- Guardar

    async guardar(datos, { errores, firma }) {
        const pedido = ++this.pedido, vigente = () => pedido === this.pedido, { modulo } = this;
        this.modal.querySelector('[data-elegir]').disabled = true;
        this.espera('Importando...');
        try {
            const respuesta = await this.llamar('guardar', { ...datos, omitir: errores.map(e => e.fila), firma });
            const cuerpo = await respuesta.json();
            if (cuerpo.success) {
                const { nuevos, cambios } = cuerpo.data;
                const texto = [nuevos.length && this.cantidad(nuevos.length, 'registro creado', 'registros creados'), cambios.length && this.cantidad(cambios.length, 'registro actualizado', 'registros actualizados')].filter(Boolean).join(' y ');
                mostrarNotificacion(`${this.config.plural}: ${texto}`, 'success');
                if (vigente()) this.resultado.innerHTML = `<div class="alert alert-success mb-0">${texto}.</div>`;
                window.tableManager.refrescarTablaActual();
            } else if (vigente() && cuerpo.data) {
                this.mostrar(datos, cuerpo.data, cuerpo.message);
            } else {
                throw new Error(cuerpo.message);
            }
        } catch (error) {
            console.error('Importar:', error);
            // Sin respuesta no se sabe si alcanzó a guardar; al repetir, las filas ya creadas se omiten por idénticas
            if (vigente()) this.error(error instanceof TypeError || error instanceof SyntaxError
                ? 'Se perdió la conexión y no se sabe si se guardó. Conviene revisar el listado; si se elige de nuevo el archivo, las filas ya creadas se omiten' : error.message);
        } finally {
            const boton = this.modal.querySelector('[data-elegir]');
            if (boton) boton.disabled = false;
        }
    }
}

window.importar = new Importar();
