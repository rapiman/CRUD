// calendario.js - Vista de calendario de un módulo con fecha.
// Se define en "calendario" del módulo, en el JSON del tenant. Los datos y los cambios pasan por la misma API
// que el listado, así que el servidor valida los permisos de siempre.

const CALENDARIO_LIBRERIA = [
    'https://cdn.jsdelivr.net/npm/fullcalendar@6.1.22/index.global.min.js',
    'https://cdn.jsdelivr.net/npm/@fullcalendar/core@6.1.22/locales/es.global.min.js'
];
const CALENDARIO_MAXIMO = 5000; // registros por cada mes, semana o día que se muestra

class Calendario {
    constructor() {
        this.vista = null;
        this.modulo = null;
        this.pedido = 0;
    }

    /** Definición del módulo, o undefined si no tiene calendario. */
    definicion(modulo) {
        this.definiciones ??= JSON.parse(window.CONFIGURACION_SISTEMA?.sistema?.calendarios || '{}');
        return this.definiciones[modulo];
    }

    /** Botones para cambiar entre el listado y el calendario. */
    selector(modulo, activo = 'lista') {
        if (!this.definicion(modulo)) return '';
        const boton = (id, icono, texto, accion) => `<button type="button" class="btn ${id === activo ? 'active' : ''}" aria-pressed="${id === activo}"
            title="Ver como ${texto.toLowerCase()}" aria-label="Ver como ${texto.toLowerCase()}" onclick="${accion}"><i class="bi ${icono}"></i><span class="ms-1">${texto}</span></button>`;
        return `<div class="btn-group calendario-selector" role="group" aria-label="Forma de ver">
            ${boton('lista', 'bi-list-ul', 'Lista', `cargarModuloMenu('${modulo}')`)}
            ${boton('calendario', 'bi-calendar3', 'Calendario', `calendario.abrir('${modulo}')`)}
        </div>`;
    }

    cerrar() {
        this.pedido++; // si la librería termina de bajar después, ya no se dibuja
        this.vista?.destroy();
        this.vista = null;
        this.modulo = null;
    }

    /** Vuelve a pedir los datos. Devuelve false si no hay un calendario abierto. */
    refrescar() {
        this.vista?.refetchEvents();
        return !!this.vista;
    }

    async abrir(modulo) {
        window.filtroPanel = null;
        panelInicio.cerrar();
        this.cerrar();
        window.ficha?.entrar(modulo);
        const pedido = this.pedido;
        const filtrosListos = filtros.preparar(modulo);
        const def = this.definicion(modulo);
        const config = CONFIGURACION_SISTEMA.modulos[modulo];
        const h = panelInicio.escapar;
        const contenido = document.getElementById('contenido-modulo');
        const puedeCrear = config.tieneFormulario && auth.tienePermiso(modulo, 'crear');
        contenido.innerHTML = `
            <div class="calendario-tarjeta"><div class="bootstrap-table"><div class="fixed-table-toolbar calendario-cabecera"><div class="module-toolbar">
                <div class="module-toolbar-info">
                    <i class="${h(config.icono || 'bi bi-calendar3')} module-toolbar-icon"></i>
                    <div class="module-toolbar-text"><span class="module-toolbar-title">${h(config.plural)}</span></div>
                </div>
                ${this.selector(modulo, 'calendario')}
                ${puedeCrear ? `<button type="button" class="btn btn-primary btn-sm" onclick="abrirModal('${modulo}')">
                    <i class="bi bi-plus-lg me-1"></i>${String(config.genero).toUpperCase().startsWith('F') ? 'Nueva' : 'Nuevo'}</button>` : ''}
            </div></div></div>
            <div class="panel-leyenda calendario-leyenda">${this.opcionesColor(modulo, def).map((o, i) =>
                `<span><span class="panel-punto" style="background:${panelInicio.color(i)}"></span>${h(o.text)}</span>`).join('')}</div>
            <div class="calendario"><div class="text-center text-muted p-5"><div class="spinner-border" role="status"></div><div class="mt-2">Cargando el calendario...</div></div></div></div>`;
        document.querySelectorAll('[data-modulo]').forEach(i => i.classList.toggle('active', i.dataset.modulo === modulo));
        window.ficha?.dibujarListado();
        try {
            await panelInicio.cargar(CALENDARIO_LIBRERIA);
        } catch (error) {
            console.error('Calendario:', error);
            if (pedido !== this.pedido) return;
            contenido.querySelector('.calendario').innerHTML = `<div class="alert alert-warning">No se pudo cargar el calendario.
                <button type="button" class="btn btn-sm btn-outline-dark ms-2" onclick="calendario.abrir('${modulo}')">Reintentar</button></div>`;
            return;
        }
        await filtrosListos;
        if (pedido !== this.pedido) return;
        this.dibujar(contenido.querySelector('.calendario'), modulo, def, puedeCrear);
        filtros.montar(modulo);
    }

    dibujar(elemento, modulo, def, puedeCrear) {
        const campos = window.configManager.getCamposConfig(modulo);
        const conHora = campos.find(c => c.name === def.fecha).type !== 'date';
        const angosto = window.innerWidth < 768;
        elemento.innerHTML = '';
        this.modulo = modulo;
        this.vista = new FullCalendar.Calendar(elemento, {
            locale: 'es',
            // Las fechas de la base no tienen zona horaria: se muestran tal cual, sin convertirlas
            timeZone: 'UTC',
            now: () => this.ahora(),
            initialView: angosto ? 'listWeek' : 'dayGridMonth',
            headerToolbar: {
                left: 'prev,next today', center: 'title',
                right: angosto ? 'listWeek,dayGridMonth' : conHora ? 'dayGridMonth,timeGridWeek,timeGridDay' : 'dayGridMonth,dayGridWeek'
            },
            buttonText: { list: 'Agenda' },
            height: 'auto',
            dayMaxEvents: 4,
            lazyFetching: false, // al cambiar de vista se piden de nuevo: otra persona pudo mover algo
            navLinks: conHora && !angosto,
            nowIndicator: true,
            allDaySlot: !conHora,
            slotMinTime: '07:00', slotMaxTime: '21:00', // se amplía si hay registros fuera de ese horario
            slotEventOverlap: false,
            eventDisplay: 'block',
            eventTimeFormat: { hour: '2-digit', minute: '2-digit', hour12: false },
            defaultTimedEventDuration: { minutes: def.minutos || 30 },
            eventStartEditable: auth.tienePermiso(modulo, 'editar') && !modalManager.debeExcluirCampo(def.fecha, modulo, true),
            eventDurationEditable: false,
            events: info => this.eventos(modulo, def, conHora, info),
            eventDidMount: ({ el, event }) => {
                el.style.setProperty('--calendario-color', event.extendedProps.color);
                el.title = event.extendedProps.detalle;
            },
            eventClick: ({ event }) => this.verFicha(modulo, event.id),
            dateClick: puedeCrear ? info => this.crear(modulo, def, conHora, info) : undefined,
            eventDrop: info => this.mover(modulo, def, conHora, info)
        });
        this.vista.render();
    }

    async eventos(modulo, def, conHora, { start, end }) {
        const respuesta = await window.api.request({
            module: modulo, campoFecha: def.fecha, desde: start.toISOString().slice(0, 10), hasta: end.toISOString().slice(0, 10),
            sort: def.fecha, order: 'ASC', limit: CALENDARIO_MAXIMO, ...filtros.parametro(modulo)
        }).catch(error => {
            mostrarNotificacion('No se pudieron cargar los registros: ' + panelInicio.escapar(error.message), 'error');
            throw error;
        });
        const { data, total } = respuesta;
        if (total > data.length) mostrarNotificacion(`Se muestran ${data.length} de ${total} registros`, 'warning');
        const colores = this.opcionesColor(modulo, def);
        const eventos = data.map(fila => {
            const inicio = String(fila[def.fecha]).replace(' ', 'T').slice(0, conHora ? 16 : 10);
            const i = colores.findIndex(o => String(o.value) === String(fila[def.color]));
            const titulo = def.titulo.map(c => fila[c]).filter(v => v !== null && v !== undefined && v !== '').join(' · ') || `#${fila.id}`;
            return {
                id: String(fila.id), title: titulo, start: inicio, allDay: !conHora,
                ...(window.estados.bloqueado(modulo, fila) && { startEditable: false }),
                extendedProps: {
                    color: colores.length ? panelInicio.color(i) : panelInicio.color(0),
                    detalle: [conHora ? inicio.slice(11) : '', titulo, colores[i]?.text].filter(Boolean).join(' · ')
                }
            };
        });
        if (conHora) this.ajustarHorario(eventos);
        return eventos;
    }

    // Un registro de madrugada o de noche no puede quedar escondido en la semana ni en el día
    ajustarHorario(eventos) {
        const horas = eventos.map(e => Number(e.start.slice(11, 13)));
        const desde = `${String(Math.min(7, ...horas)).padStart(2, '0')}:00`;
        const hasta = `${Math.max(21, ...horas.map(x => x + 1))}:00`;
        // Fuera del ciclo de carga, porque cambiar una opción vuelve a dibujar
        setTimeout(() => {
            if (!this.vista) return;
            if (this.vista.getOption('slotMinTime') !== desde) this.vista.setOption('slotMinTime', desde);
            if (this.vista.getOption('slotMaxTime') !== hasta) this.vista.setOption('slotMaxTime', hasta);
        });
    }

    async verFicha(modulo, id) {
        if (window.ficha?.definicion(modulo)) return window.ficha.abrir(modulo, CONFIGURACION_SISTEMA.modulos[modulo].llave ? id : Number(id));
        await modalManager.abrirModalVerDetalle(modulo, id);
        const pie = document.querySelector('#modalGenerico .modal-footer');
        window.configManager.getAccionesModulo(modulo).filter(a => ['editar', 'eliminar'].includes(a.id)).forEach(a => {
            const boton = document.createElement('button');
            boton.type = 'button';
            boton.className = `btn ${a.clase || 'btn-secondary'}`;
            boton.innerHTML = `<i class="${a.icono} me-1"></i>${panelInicio.escapar(a.nombre)}`;
            boton.onclick = () => {
                const modal = document.getElementById('modalGenerico');
                modal.addEventListener('hidden.bs.modal', () => ejecutarAccion(modulo, a.id, id, a.confirmacion), { once: true });
                bootstrap.Modal.getInstance(modal).hide();
            };
            pie.prepend(boton);
        });
    }

    async crear(modulo, def, conHora, { dateStr }) {
        // En la vista de mes el día no trae hora
        const valor = !conHora ? dateStr.slice(0, 10) : dateStr.includes('T') ? dateStr.slice(0, 16) : `${dateStr}T09:00`;
        if (window.ficha?.definicion(modulo)) return window.ficha.crear(modulo, { [def.fecha]: valor });
        await modalManager.abrirModalCrear(modulo);
        const campo = document.querySelector(`#modalGenerico [name="${def.fecha}"]`);
        if (!campo) return;
        campo.value = valor;
        campo.dispatchEvent(new Event('change', { bubbles: true }));
    }

    async mover(modulo, def, conHora, { event, revert }) {
        const valor = event.start.toISOString().slice(0, conHora ? 16 : 10);
        const confirmado = await window.sistemaNotificaciones.confirmacion(
            `¿Mover "${panelInicio.escapar(event.title)}" al ${window.tableManager.fechaCampoFormatter(valor)}?`);
        if (!confirmado) return revert();
        try {
            await window.api.actualizar(modulo, event.id, { [def.fecha]: valor });
            mostrarNotificacion('Fecha actualizada', 'success');
            this.refrescar();
        } catch (error) {
            revert();
            mostrarNotificacion('No se pudo cambiar la fecha: ' + panelInicio.escapar(error.message), 'error');
        }
    }

    opcionesColor(modulo, def) {
        const opciones = window.configManager.getCamposConfig(modulo).find(c => c.name === def.color)?.options;
        return Array.isArray(opciones) ? opciones : [];
    }

    // Hora del computador, escrita como las fechas de la base
    ahora() {
        const d = new Date();
        return new Date(d.getTime() - d.getTimezoneOffset() * 60000).toISOString().slice(0, 19);
    }
}

window.calendario = new Calendario();
