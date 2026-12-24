// avisos.js - Campana de la barra superior. Los avisos se definen en "avisos" del JSON del tenant; llegan de api/avisos.php.

const AVISOS_CADA = 5 * 60 * 1000;
const AVISOS_INACTIVO = 30 * 60 * 1000; // sin uso no se consulta, para no mantener viva la sesión

class Avisos {
    constructor() {
        this.lista = null; // null = todavía no se sabe
        this.error = false;
        this.uso = Date.now();
        if (!this.disponible()) return;
        ['pointerdown', 'keydown'].forEach(e => document.addEventListener(e, () => { this.uso = Date.now(); }, { passive: true }));
        setInterval(() => {
            if (!document.hidden && Date.now() - this.uso < AVISOS_INACTIVO) this.cargar();
        }, AVISOS_CADA);
        document.addEventListener('show.bs.dropdown', e => { if (e.target.closest('.avisos')) this.abrir(); });
        document.addEventListener('click', e => this.clic(e));
    }

    disponible() {
        return window.CONFIGURACION_SISTEMA?.sistema?.avisos === 'true';
    }

    // La barra se vuelve a generar al editar el perfil, así que siempre se dibuja desde lo ya cargado
    html() {
        if (!this.disponible()) return '';
        if (this.lista === null) setTimeout(() => this.cargar());
        return `<div class="dropdown avisos">
            <button type="button" class="btn avisos-boton" data-bs-toggle="dropdown" data-bs-auto-close="outside" aria-expanded="false" aria-label="${this.rotulo()}">
                <i class="bi bi-bell"></i><span class="badge rounded-pill text-bg-danger avisos-numero">${this.numero()}</span>
            </button>
            <div class="dropdown-menu dropdown-menu-end avisos-menu">${this.contenido()}</div>
        </div>`;
    }

    nuevos() {
        return (this.lista || []).reduce((n, a) => n + a.nuevos, 0);
    }

    numero() {
        const n = this.nuevos();
        return n > 99 ? '99+' : n || '';
    }

    rotulo() {
        const n = this.nuevos();
        return n ? `Avisos, ${n} sin ver` : 'Avisos';
    }

    contenido() {
        const h = window.panelInicio.escapar;
        if (this.error) return '<p class="avisos-vacio">No se pudieron cargar los avisos</p>';
        if (this.lista === null) return '<p class="avisos-vacio">Cargando...</p>';
        if (!this.lista.length) return '<p class="avisos-vacio">No hay avisos</p>';
        return this.lista.map((a, i) => `<section class="avisos-grupo">
            <h6><i class="${h(a.icono)} me-2"></i>${h(a.titulo)} <span class="badge text-bg-light">${a.total}</span></h6>
            ${a.registros.map(r => `<button type="button" class="avisos-registro" data-aviso="${i}" data-registro="${r.id}">${h(r.texto)}</button>`).join('')}
            <button type="button" class="btn btn-sm btn-link px-0" data-aviso="${i}">Ver el listado</button>
        </section>`).join('');
    }

    dibujar() {
        document.querySelectorAll('.avisos').forEach(e => {
            e.querySelector('.avisos-numero').textContent = this.numero();
            e.querySelector('.avisos-boton').setAttribute('aria-label', this.rotulo());
            e.querySelector('.avisos-menu').innerHTML = this.contenido();
        });
    }

    async cargar() {
        try {
            const respuesta = await fetch('api/avisos.php', { headers: auth.headersSesion() });
            if (respuesta.status === 401) return auth.manejarSesionInvalida();
            const cuerpo = await respuesta.json();
            if (!cuerpo.success) throw new Error(cuerpo.message);
            this.lista = cuerpo.data;
            this.error = false;
        } catch (error) {
            console.error('Error en los avisos:', error);
            this.error = true;
        }
        this.dibujar();
    }

    // Al abrir se marcan como vistos los que se alcanzaron a mostrar, no los que lleguen después
    async abrir() {
        await this.cargar();
        if (this.error || !this.nuevos()) return;
        try {
            const respuesta = await fetch('api/avisos.php', {
                method: 'POST',
                headers: auth.headersSesion({ 'Content-Type': 'application/json' }),
                body: JSON.stringify({ hasta: Math.max(...this.lista.map(a => a.ultimo)) })
            });
            if (!respuesta.ok) return;
            this.lista.forEach(a => { a.nuevos = 0; });
            this.dibujar();
        } catch (error) {
            console.error('Error al marcar los avisos:', error);
        }
    }

    clic(e) {
        const boton = e.target.closest('.avisos [data-aviso]');
        if (!boton) return;
        const a = this.lista[boton.dataset.aviso];
        bootstrap.Dropdown.getInstance(boton.closest('.avisos').querySelector('.avisos-boton'))?.hide();
        if (boton.dataset.registro) ejecutarAccion(a.modulo, 'ver', Number(boton.dataset.registro));
        else cargarModuloMenu(a.modulo, { titulo: a.titulo, parametros: { aviso: a.codigo } });
    }
}

window.avisos = new Avisos();
