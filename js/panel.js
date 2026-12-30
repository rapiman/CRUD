// panel.js - Panel de inicio (indicadores, gráficos y mapa) y campo de ubicación del formulario.
// Lo que se muestra se define en "panel" del JSON del tenant; los datos llegan de api/panel.php.

const PANEL_CHART = ['https://cdn.jsdelivr.net/npm/chart.js@4.4.1/dist/chart.umd.min.js'];
const PANEL_LEAFLET = [
    'https://unpkg.com/leaflet@1.9.4/dist/leaflet.css',
    'https://unpkg.com/leaflet@1.9.4/dist/leaflet.js',
    'https://unpkg.com/leaflet.markercluster@1.5.3/dist/MarkerCluster.css',
    'https://unpkg.com/leaflet.markercluster@1.5.3/dist/leaflet.markercluster.js'
];
// El color sigue a la opción, no a su tamaño: el orden es fijo
const PANEL_COLORES = ['#257de0', '#f47230', '#00b894', '#f2a600', '#ee7fac', '#008a17'];
const PANEL_PERIODOS = { ultimos_7: '7 días', ultimos_30: '30 días', ultimos_365: '12 meses' };
const PANEL_MAX_RANKING = 8;

class PanelInicio {
    constructor() {
        this.graficos = [];
        this.mapa = null;
        this.periodo = null;
        this.pedido = 0;
        this.cargas = {};
    }

    disponible() {
        return window.CONFIGURACION_SISTEMA?.sistema?.panel === 'true';
    }

    itemMenu(clase) {
        if (!this.disponible()) return '';
        return `<a href="#" class="${clase}" data-modulo="panel"
            onclick="cargarModuloMenu('panel'); document.getElementById('sidebar-wrapper')?.classList.remove('show');
                     document.getElementById('navbarContent')?.classList.remove('show'); return false;">
            <i class="bi bi-speedometer2 me-2"></i><span>Inicio</span></a>`;
    }

    cerrar() {
        this.pedido++; // una respuesta que llegue tarde ya no se dibuja
        this.graficos.forEach(g => g.destroy());
        this.graficos = [];
        this.mapa?.remove();
        this.mapa = null;
    }

    async abrir(periodo = this.periodo) {
        this.cerrar();
        const pedido = this.pedido;
        document.querySelectorAll('[data-modulo]').forEach(i => i.classList.toggle('active', i.dataset.modulo === 'panel'));
        const contenido = document.getElementById('contenido-modulo');
        contenido.innerHTML = '<div class="text-center text-muted p-5"><div class="spinner-border" role="status"></div><div class="mt-2">Cargando el panel...</div></div>';
        try {
            const respuesta = await fetch('api/panel.php' + (periodo ? `?periodo=${periodo}` : ''), { headers: auth.headersSesion() });
            if (respuesta.status === 401) return auth.manejarSesionInvalida();
            const cuerpo = await respuesta.json();
            if (!cuerpo.success) throw new Error(cuerpo.message);
            if (pedido !== this.pedido) return;
            this.periodo = cuerpo.data.periodo;
            await this.dibujar(contenido, cuerpo.data, pedido);
        } catch (error) {
            console.error('Error en el panel:', error);
            if (pedido !== this.pedido) return;
            contenido.innerHTML = `<div class="alert alert-warning m-3">No se pudo cargar el panel.
                <button type="button" class="btn btn-sm btn-outline-dark ms-2" onclick="panelInicio.abrir()">Reintentar</button></div>`;
        }
    }

    async dibujar(contenido, d, pedido) {
        const h = this.escapar;
        const hayPeriodo = d.graficos.some(g => g.usaPeriodo);
        if (!d.indicadores.length && !d.graficos.length && !d.mapa) {
            contenido.innerHTML = '<div class="alert alert-info m-3">Su perfil no tiene indicadores. Use el menú para continuar.</div>';
            return;
        }
        contenido.innerHTML = `<div class="panel-inicio">
            <div class="panel-cabecera">
                <h4 class="mb-0">${h(d.titulo)}</h4>
                <button type="button" class="btn btn-sm btn-outline-secondary" onclick="panelInicio.abrir()" title="Actualizar" aria-label="Actualizar"><i class="bi bi-arrow-clockwise"></i></button>
            </div>
            <div class="panel-indicadores">${d.indicadores.map(i => this.indicador(i)).join('')}</div>
            ${hayPeriodo ? `<div class="btn-group btn-group-sm panel-periodo" role="group" aria-label="Período de los gráficos">
                ${Object.entries(PANEL_PERIODOS).map(([k, t]) => `<button type="button" aria-pressed="${k === d.periodo}"
                    class="btn ${k === d.periodo ? 'btn-primary' : 'btn-outline-primary'}" onclick="panelInicio.abrir('${k}')">${t}</button>`).join('')}
            </div>` : ''}
            <div class="panel-graficos">${d.graficos.map(g => this.marcoGrafico(g)).join('')}</div>
            ${d.mapa ? this.marcoMapa(d.mapa) : ''}
        </div>`;
        contenido.querySelectorAll('[data-indicador]').forEach(b => {
            const i = d.indicadores.find(x => x.id === b.dataset.indicador);
            b.onclick = () => this.abrirListado(i);
        });
        contenido.querySelectorAll('[data-fila]').forEach(b => {
            const g = d.graficos.find(x => x.id === b.dataset.grafico);
            b.onclick = () => this.abrirListado(g, g.datos[b.dataset.fila]);
        });
        const enlace = contenido.querySelector('[data-sin-ubicacion]');
        if (enlace) enlace.onclick = () => this.abrirListado({ ...d.mapa, titulo: 'Sin ubicación' });

        // Si no se pudo bajar la librería, quedan los números y las tablas
        const conLienzo = d.graficos.filter(g => contenido.querySelector(`canvas[data-lienzo="${g.id}"]`));
        const tareas = [];
        if (conLienzo.length) tareas.push(this.cargar(PANEL_CHART).then(() => {
            if (pedido === this.pedido) conLienzo.forEach(g => this.dibujarGrafico(contenido, g));
        }));
        if (d.mapa && !d.mapa.error && d.mapa.puntos.length) tareas.push(this.cargar(PANEL_LEAFLET).then(() => {
            if (pedido === this.pedido) this.dibujarMapa(contenido.querySelector('.panel-mapa'), d.mapa);
        }));
        (await Promise.allSettled(tareas)).filter(t => t.status === 'rejected').forEach(t => {
            console.error('Panel:', t.reason);
            if (pedido === this.pedido) mostrarNotificacion('No se pudieron cargar los gráficos o el mapa', 'warning');
        });
    }

    indicador(i) {
        const h = this.escapar;
        if (i.error) return `<div class="panel-tarjeta"><span class="panel-rotulo">${h(i.titulo)}</span><span class="text-muted">${h(i.error)}</span></div>`;
        const alerta = i.alerta !== undefined && Number(i.valor) >= Number(i.alerta);
        return `<button type="button" class="panel-tarjeta ${alerta ? 'panel-alerta' : ''}" data-indicador="${h(i.id)}" title="Ver el listado">
            <span class="panel-rotulo"><i class="${h(i.icono || 'bi bi-bar-chart')} me-1"></i>${h(i.titulo)}</span>
            <span class="panel-valor">${this.formato(i, i.valor)}</span>
            <span class="panel-pie">${alerta ? '<i class="bi bi-exclamation-triangle-fill me-1"></i>Requiere atención' : 'Ver el listado'}</span>
        </button>`;
    }

    marcoGrafico(g) {
        const h = this.escapar;
        const total = (g.datos || []).reduce((s, x) => s + Number(x.valor || 0), 0);
        let cuerpo;
        if (g.error) cuerpo = `<p class="text-muted">${h(g.error)}</p>`;
        else if (!total) cuerpo = '<p class="text-muted panel-vacio">Sin datos en este período</p>';
        else if (g.tipo === 'ranking') cuerpo = this.ranking(g);
        else cuerpo = `<div class="panel-lienzo"><canvas data-lienzo="${h(g.id)}" role="img" aria-label="${h(g.titulo)}"></canvas></div>
            ${g.tipo === 'dona' ? this.leyendaDona(g) : ''}
            <details class="panel-tabla"><summary>Ver los datos en una tabla</summary><table class="table table-sm mb-0"><tbody>
                ${g.datos.map(x => `<tr><td>${h(this.etiqueta(g, x))}</td><td class="text-end">${this.formato(g, x.valor)}</td></tr>`).join('')}
            </tbody></table></details>`;
        return `<section class="panel-tarjeta"><h6>${h(g.titulo)}</h6>${cuerpo}</section>`;
    }

    ranking(g) {
        const h = this.escapar;
        const mayor = Math.max(...g.datos.map(x => Number(x.valor)));
        const resto = g.datos.length - PANEL_MAX_RANKING;
        return `<div class="panel-ranking">${g.datos.slice(0, PANEL_MAX_RANKING).map((x, i) => `
            <button type="button" data-grafico="${h(g.id)}" data-fila="${i}" title="Ver el listado">
                <span>${h(this.etiqueta(g, x))}</span><span class="panel-cifra">${this.formato(g, x.valor)}</span>
                <span class="panel-barra"><span style="width:${Math.max(0, 100 * x.valor / mayor)}%"></span></span>
            </button>`).join('')}</div>${resto > 0 ? `<p class="panel-pie mb-0">y ${resto} más</p>` : ''}`;
    }

    leyendaDona(g) {
        const h = this.escapar;
        return `<div class="panel-leyenda">${g.datos.map((x, i) => `<button type="button" data-grafico="${h(g.id)}" data-fila="${i}" title="Ver el listado">
            <span class="panel-punto" style="background:${this.color(i)}"></span>${h(this.etiqueta(g, x))}: <strong>${this.formato(g, x.valor)}</strong></button>`).join('')}</div>`;
    }

    dibujarGrafico(contenido, g) {
        const valores = g.datos.map(x => Number(x.valor));
        const dona = g.tipo === 'dona', linea = g.tipo === 'linea';
        this.graficos.push(new Chart(contenido.querySelector(`canvas[data-lienzo="${g.id}"]`), {
            type: dona ? 'doughnut' : linea ? 'line' : 'bar',
            data: {
                labels: g.datos.map(x => this.etiqueta(g, x)),
                datasets: [dona
                    ? { data: valores, backgroundColor: valores.map((_, i) => this.color(i)), borderWidth: 2, borderColor: '#fff' }
                    : { data: valores, backgroundColor: PANEL_COLORES[0], borderColor: PANEL_COLORES[0], borderWidth: linea ? 2 : 0,
                        pointRadius: linea ? 4 : 0, borderRadius: { topLeft: 4, topRight: 4 }, borderSkipped: 'bottom', maxBarThickness: 32 }]
            },
            options: {
                maintainAspectRatio: false,
                animation: { duration: 300 },
                interaction: dona ? undefined : { mode: 'index', intersect: false },
                // Abrir el listado destruye el gráfico, así que se espera a que termine de atender el clic
                onClick: (e, puntos) => { if (puntos.length) setTimeout(() => this.abrirListado(g, g.datos[puntos[0].index])); },
                onHover: (e, puntos) => { e.native.target.style.cursor = puntos.length ? 'pointer' : 'default'; },
                plugins: {
                    legend: { display: false },
                    tooltip: { callbacks: { label: c => ' ' + this.formato(g, valores[c.dataIndex]) } }
                },
                scales: dona ? {} : {
                    x: { grid: { display: false }, ticks: { maxRotation: 0, autoSkipPadding: 12 } },
                    y: { beginAtZero: true, border: { display: false }, grid: { color: '#eef0f3' },
                        ticks: { maxTicksLimit: 5, precision: g.formato === 'dinero' ? undefined : 0, callback: v => this.formato(g, v) } }
                }
            }
        }));
    }

    marcoMapa(m) {
        const h = this.escapar;
        if (m.error) return `<section class="panel-tarjeta"><h6>${h(m.titulo)}</h6><p class="text-muted">${h(m.error)}</p></section>`;
        return `<section class="panel-tarjeta"><h6>${h(m.titulo)}</h6>
            ${m.puntos.length ? '<div class="panel-mapa"></div>' : '<p class="text-muted panel-vacio">Todavía no hay registros con ubicación</p>'}
            <div class="panel-leyenda">
                ${m.leyenda && m.puntos.length ? `<span><span class="panel-punto" style="background:${PANEL_COLORES[1]}"></span>${h(m.leyenda[0])}</span>
                    <span><span class="panel-punto" style="background:${PANEL_COLORES[0]}"></span>${h(m.leyenda[1])}</span>` : ''}
                ${m.sinUbicacion ? `<button type="button" data-sin-ubicacion>${m.sinUbicacion} sin ubicación</button>` : ''}
            </div></section>`;
    }

    dibujarMapa(elemento, m) {
        const mapa = this.mapa = this.crearMapa(elemento);
        const grupo = L.markerClusterGroup({ showCoverageOnHover: false, maxClusterRadius: 40 });
        m.puntos.forEach(p => {
            const ventana = document.createElement('div');
            ventana.innerHTML = `<strong>${this.escapar(p.etiqueta)}</strong>${m.leyenda ? `<br>${this.escapar(m.leyenda[p.destacado ? 0 : 1])}` : ''}
                <br><button type="button" class="btn btn-sm btn-outline-primary mt-2">Ver ficha</button>`;
            ventana.querySelector('button').onclick = () => ejecutarAccion(m.modulo, 'ver', p.id);
            L.circleMarker([p.lat, p.lng], { radius: 9, color: '#fff', weight: 2, fillOpacity: 1, fillColor: PANEL_COLORES[p.destacado ? 1 : 0] })
                .bindPopup(ventana).addTo(grupo);
        });
        mapa.addLayer(grupo);
        mapa.fitBounds(m.puntos.map(p => [p.lat, p.lng]), { padding: [30, 30], maxZoom: 15, animate: false }); // animado, falla si se sale del panel antes de que termine
    }

    crearMapa(elemento) {
        const mapa = L.map(elemento, { scrollWheelZoom: false }).setView([-33.45, -70.66], 11);
        L.tileLayer('https://tile.openstreetmap.org/{z}/{x}/{y}.png', { attribution: '© OpenStreetMap', maxZoom: 19 }).addTo(mapa);
        return mapa;
    }

    // Campo "ubicacion" del formulario: un clic en el mapa escribe las coordenadas
    async elegirUbicacion(boton) {
        const elemento = boton.closest('.input-group').nextElementSibling;
        const campo = boton.parentElement.querySelector('input');
        if (elemento.dataset.listo) {
            elemento.classList.toggle('d-none');
            return;
        }
        elemento.dataset.listo = '1';
        try {
            await this.cargar(PANEL_LEAFLET);
        } catch (error) {
            delete elemento.dataset.listo;
            mostrarNotificacion('No se pudo cargar el mapa', 'warning');
            return;
        }
        elemento.classList.remove('d-none');
        const mapa = this.crearMapa(elemento);
        let marca = null;
        const marcar = () => {
            const [lat, lng] = campo.value.split(',').map(Number);
            marca?.remove();
            marca = campo.value && isFinite(lat) && isFinite(lng)
                ? L.circleMarker([lat, lng], { radius: 9, color: '#fff', weight: 2, fillOpacity: 1, fillColor: PANEL_COLORES[1] }).addTo(mapa) : null;
            if (marca) mapa.setView([lat, lng], Math.max(mapa.getZoom(), 14));
        };
        mapa.on('click', e => {
            const p = e.latlng.wrap();
            campo.value = `${p.lat.toFixed(6)},${p.lng.toFixed(6)}`;
            campo.dispatchEvent(new Event('input', { bubbles: true }));
            marcar();
        });
        campo.addEventListener('change', marcar);
        marcar();
    }

    abrirListado(bloque, fila = null) {
        const parametros = { panel: bloque.id };
        if (this.periodo) parametros.periodo = this.periodo;
        if (fila) parametros.grupo = fila.clave ?? '';
        cargarModuloMenu(bloque.modulo, { titulo: bloque.titulo + (fila ? ': ' + this.etiqueta(bloque, fila) : ''), parametros });
    }

    etiqueta(g, x) {
        if (!g.por) return x.etiqueta === null || x.etiqueta === '' ? 'Sin dato' : String(x.etiqueta);
        const [a, m, d] = x.clave.split('-');
        return g.por === 'month' ? `${m}-${a}` : `${d}-${m}`;
    }

    formato(bloque, valor) {
        if (valor === null || valor === undefined) return '—';
        return (bloque.formato === 'dinero' ? '$' : '') + Number(valor).toLocaleString('es-CL', { maximumFractionDigits: bloque.formato === 'dinero' ? 0 : 1 });
    }

    color(i) {
        return PANEL_COLORES[i] || '#8a8f98';
    }

    escapar(valor) {
        return String(valor ?? '').replace(/[&<>"']/g, c => `&#${c.charCodeAt(0)};`);
    }

    // Baja las librerías la primera vez que hacen falta, en orden
    cargar(archivos) {
        const clave = archivos[0];
        this.cargas[clave] ??= archivos.reduce((antes, url) => antes.then(() => new Promise((listo, falla) => {
            const css = url.endsWith('.css');
            const e = document.createElement(css ? 'link' : 'script');
            if (css) { e.rel = 'stylesheet'; e.href = url; } else e.src = url;
            e.onload = listo;
            e.onerror = () => falla(new Error('No se pudo bajar ' + url));
            document.head.appendChild(e);
        })), Promise.resolve()).catch(error => {
            delete this.cargas[clave]; // se vuelve a intentar la próxima vez
            throw error;
        });
        return this.cargas[clave];
    }
}

window.panelInicio = new PanelInicio();
