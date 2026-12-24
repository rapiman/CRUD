// leer-excel.js - Lee la primera hoja visible de un .xlsx en el navegador, sin librerías: es un ZIP con XML.
// leerExcel(buffer) devuelve { titulos: [...], filas: [[número de fila en Excel, [valores]], ...] }, sin las filas vacías.
// Las fechas salen como "2026-12-24 15:30:00"; lo demás, como texto, número o sí/no.

async function leerExcel(buffer) {
    const datos = new DataView(buffer);
    const firma = buffer.byteLength > 4 ? datos.getUint32(0, false) : 0;
    if (firma === 0xD0CF11E0) throw new Error('El archivo es de un Excel antiguo (.xls) o tiene contraseña. Hay que guardarlo como .xlsx, sin contraseña');
    if (firma !== 0x504B0304) throw new Error('El archivo no es un Excel .xlsx');
    if (typeof DecompressionStream === 'undefined') throw new Error('Este navegador no puede leer archivos de Excel. Hay que actualizarlo');

    const partes = indiceZip(datos);
    const texto = async nombre => {
        const p = partes.get(nombre);
        if (!p) return null;
        const inicio = p.lugar + 30 + datos.getUint16(p.lugar + 26, true) + datos.getUint16(p.lugar + 28, true);
        const contenido = new Uint8Array(buffer, inicio, p.comprimido);
        if (p.metodo === 0) return new TextDecoder().decode(contenido);
        if (p.metodo !== 8) throw new Error('El archivo no se pudo leer');
        return new Response(new Blob([contenido]).stream().pipeThrough(new DecompressionStream('deflate-raw'))).text();
    };
    const xml = async nombre => {
        const t = await texto(nombre);
        return t === null ? null : new DOMParser().parseFromString(t, 'application/xml');
    };
    const todos = (nodo, nombre) => nodo ? [...nodo.getElementsByTagNameNS('*', nombre)] : [];

    const libro = await xml('xl/workbook.xml');
    const hoja = todos(libro, 'sheet').find(s => !['hidden', 'veryHidden'].includes(s.getAttribute('state')));
    if (!hoja) throw new Error('El archivo no tiene hojas');
    const idHoja = [...hoja.attributes].find(a => a.localName === 'id')?.value;
    const destino = todos(await xml('xl/_rels/workbook.xml.rels'), 'Relationship').find(r => r.getAttribute('Id') === idHoja)?.getAttribute('Target') || '';
    const contenido = await xml(destino.startsWith('/') ? destino.slice(1) : 'xl/' + destino);
    if (!contenido) throw new Error('El archivo no se pudo leer');

    // Un texto puede venir en trozos con distinto formato; rPh es la guía de pronunciación
    const juntar = nodo => todos(nodo, 't').filter(t => t.parentNode.localName !== 'rPh').map(t => t.textContent).join('');
    const compartidos = todos(await xml('xl/sharedStrings.xml'), 'si').map(juntar);
    const esFecha = estilosDeFecha(await xml('xl/styles.xml'), todos);
    const desde1904 = ['1', 'true'].includes(todos(libro, 'workbookPr')[0]?.getAttribute('date1904'));

    const valor = celda => {
        const tipo = celda.getAttribute('t') || 'n';
        if (tipo === 'inlineStr') return juntar(celda);
        const v = todos(celda, 'v')[0]?.textContent ?? '';
        if (v === '') return null;
        if (tipo === 's') return compartidos[Number(v)] ?? '';
        if (tipo === 'b') return v === '1';
        if (tipo === 'd') return v.replace('T', ' ').replace(/(\.\d+)?Z?$/, '');
        if (tipo !== 'n') return v; // str: resultado de una fórmula; e: error, por ejemplo #N/A
        const numero = Number(Number(v).toPrecision(15)); // Excel guarda 19.99 como 19.989999999999998
        return esFecha[Number(celda.getAttribute('s') || 0)] ? fechaDeExcel(numero, desde1904) : numero;
    };

    const filas = [];
    let ultima = 0;
    for (const fila of todos(contenido, 'row')) {
        const numero = ultima = Number(fila.getAttribute('r')) || ultima + 1;
        const valores = [];
        let columna = -1;
        for (const celda of todos(fila, 'c')) {
            const letras = /^[A-Z]+/.exec(celda.getAttribute('r') || '')?.[0];
            columna = letras ? [...letras].reduce((n, l) => n * 26 + l.charCodeAt(0) - 64, 0) - 1 : columna + 1;
            let v = valor(celda);
            if (typeof v === 'string') v = v.trim();
            if (v !== null && v !== '') valores[columna] = v;
        }
        if (valores.length) filas.push([numero, Array.from(valores, v => v ?? null)]);
    }
    if (!filas.length) throw new Error('El archivo está vacío');
    const [, titulos] = filas.shift();
    return { titulos: titulos.map(t => t === null ? '' : String(t)), filas };
}

/** Lista de archivos del ZIP: nombre => { metodo, comprimido, lugar } */
function indiceZip(datos) {
    let fin = datos.byteLength - 22;
    while (fin >= 0 && datos.getUint32(fin, true) !== 0x06054b50) fin--;
    if (fin < 0) throw new Error('El archivo está incompleto o dañado');
    const partes = new Map();
    let lugar = datos.getUint32(fin + 16, true), total = 0;
    for (let i = datos.getUint16(fin + 10, true); i > 0; i--) {
        const [nombre, extra, nota] = [28, 30, 32].map(d => datos.getUint16(lugar + d, true));
        total += datos.getUint32(lugar + 24, true);
        partes.set(new TextDecoder().decode(new Uint8Array(datos.buffer, lugar + 46, nombre)),
            { metodo: datos.getUint16(lugar + 10, true), comprimido: datos.getUint32(lugar + 20, true), lugar: datos.getUint32(lugar + 42, true) });
        lugar += 46 + nombre + extra + nota;
    }
    if (total > 100 * 1024 * 1024) throw new Error('El archivo es demasiado grande');
    return partes;
}

/** Por cada estilo de celda, si muestra una fecha u hora. */
function estilosDeFecha(estilos, todos) {
    const propios = {};
    todos(estilos, 'numFmt').forEach(f => {
        const formato = (f.getAttribute('formatCode') || '').replace(/"[^"]*"|\[[^\]]*\]|\\./g, '');
        propios[f.getAttribute('numFmtId')] = formato !== 'General' && /[dmyhs]/i.test(formato);
    });
    return todos(todos(estilos, 'cellXfs')[0], 'xf').map(x => {
        const id = Number(x.getAttribute('numFmtId') || 0);
        return propios[id] ?? ((id >= 14 && id <= 22) || (id >= 27 && id <= 36) || (id >= 45 && id <= 47) || (id >= 50 && id <= 58));
    });
}

/** Excel cuenta días desde 1900 (o 1904); la parte decimal es la hora. */
function fechaDeExcel(numero, desde1904) {
    const iso = new Date(Math.round((numero + (desde1904 ? 1462 : 0) - 25569) * 86400) * 1000);
    if (isNaN(iso)) return numero;
    const [dia, hora] = iso.toISOString().slice(0, 19).split('T');
    if (numero < 1) return hora;
    return hora === '00:00:00' ? dia : `${dia} ${hora}`;
}
