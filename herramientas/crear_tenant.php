<?php
/**
 * Crea un tenant completo (base de datos, configuración, roles, primer usuario,
 * módulos, menú y permisos) desde un archivo JSON.
 *
 *   php herramientas/crear_tenant.php definicion.json              revisa y muestra el plan; no escribe nada
 *   php herramientas/crear_tenant.php definicion.json --sql        muestra además el SQL de la base del tenant
 *   php herramientas/crear_tenant.php definicion.json --aplicar    crea el tenant
 *   php herramientas/crear_tenant.php definicion.json --agregar    agrega al tenant existente los módulos y campos que falten
 *
 * La clave del primer usuario se pide por teclado (o en la variable CLAVE_ADMIN).
 * "origen" crea el tenant sobre las tablas de otra base de este servidor (config/EsquemaBase.php arma los módulos):
 *   {"modo": "directa"} usa tenant.base como está y solo le agrega los SP genéricos, sin panel, avisos ni auditoría; {"modo": "copia", "base": "otra", "datos": true} la copia antes a tenant.base.
 *   "soloConsulta" son los módulos que nadie cambia desde aquí. Un módulo lleva "llave" si su tabla no tiene un id numerado: las columnas que identifican
 *   a cada registro, o ninguna. Un campo que apunta a él lleva en "clave" la columna a la que apunta (sql/sp_crud_llave.sql).
 * También lo usa la pantalla del superadmin, por config/AltaTenant.php: ahí la definición y la clave no salen de un archivo ni del teclado.
 * Las credenciales de PostgreSQL salen de config/db.local.php.
 * Ejemplo de definición: herramientas/ejemplos/veterinaria.json
 *
 * Los campos también se agregan, cambian y eliminan en la pantalla (config/Campos.php). Con --agregar, uno eliminado que siga en el archivo se vuelve a crear.
 *
 * No genera SP por módulo: el CRUD normal lo hacen los de herramientas/sql/sp_crud.sql.
 * Un módulo puede usar SP propios en "sp"; su código va en un archivo indicado en "sql".
 * "panel" define la pantalla de inicio. Con --agregar el panel se reemplaza entero por el del archivo.
 * "avisos" define los correos y la campana (config/Avisos.php). Con --agregar se reemplazan por los del archivo; [] los quita.
 * "auditoria": true anota quién cambia qué; {"guardarDias": 365} borra además lo más antiguo; false deja de anotar.
 * "api": true permite que ADMIN cree tokens para que una IA use el sistema con un rol (api/v1.php); false los deja a todos sin efecto.
 *   Antes hay que cargar herramientas/sql/api_tokens.sql en configuraciones_db.
 * "calendario", dentro de un módulo con fecha, le agrega esa vista. Con --agregar queda como en el archivo.
 * "estados", dentro de un módulo, define qué cambios admite un select con opciones y en qué estados no se modifica el registro
 *   (config/Estados.php). El "codigo" de cada cambio es una acción más para los permisos de los roles.
 * "roles": con --agregar, los permisos de un rol que ya existe no cambian, porque se marcan en la pantalla Roles (api/roles.php);
 * del archivo se toman solo los de módulos nuevos, y se avisa lo que difiere. Un rol eliminado en la pantalla no se vuelve a crear.
 * Cada módulo se ve en una sola pantalla con las pestañas Listado y Registro (js/ficha.js). "ficha", dentro de un módulo,
 *   le agrega otras en "pestanas", y elige con "titulo" y "resumen" los campos que identifican el registro. Todo es opcional.
 *   Una pestaña con "archivos": true permite adjuntar documentos y fotos a cada registro (config/Archivos.php).
 */
if (PHP_SAPI !== 'cli' && !class_exists('AltaTenant', false)) {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/../config/ConfigDb.php';
require_once __DIR__ . '/../config/SQLQueries.php';
require_once __DIR__ . '/../config/Panel.php';
require_once __DIR__ . '/../config/Avisos.php';
require_once __DIR__ . '/../config/Archivos.php';
require_once __DIR__ . '/../config/Campos.php';
require_once __DIR__ . '/../config/CopiaBase.php';

const IDENTIFICADOR = '/^[a-z][a-z0-9_]{0,39}$/';
const ACCIONES = Permisos::ACCIONES;
const TIPOS = Campos::TIPOS;
const TIPOS_HIJOS = ['text', 'email', 'tel', 'textarea', 'number', 'checkbox', 'date', 'time', 'select'];
const BOTONES = [1, 2, 3]; // ver, editar, eliminar (cfg_botones)
const MODULOS_USUARIOS = ['usuarios', 'perfil_usuario', 'roles'];
// acción que admite un SP propio => parámetros que recibe
const PARAMETROS_SP = ['listar' => '', 'obtener' => 'integer', 'crear' => 'integer,jsonb',
    'actualizar' => 'integer,jsonb', 'eliminar' => 'integer'];
const SP_LLAVE = __DIR__ . '/sql/sp_crud_llave.sql';
const SP_GENERICOS = [__DIR__ . '/sql/sp_crud.sql', __DIR__ . '/sql/sp_panel.sql', __DIR__ . '/sql/sp_avisos.sql'];
const SP_AUDITORIA = __DIR__ . '/sql/sp_auditoria.sql';
const SP_ARCHIVOS = __DIR__ . '/sql/sp_archivos.sql';
const SP_ESTADOS = __DIR__ . '/sql/sp_estados.sql';
const TIPOS_GRAFICO = ['barras', 'linea', 'dona', 'ranking'];
const COMPARADORES = ['=', '<>', '<', '<=', '>', '>=', 'vacio', 'no_vacio'];
const CAMPOS_EXCLUIDOS = Campos::EXCLUIDOS;

// ---------------------------------------------------------------------------
// Lectura y revisión de la definición
// ---------------------------------------------------------------------------

function fallar(array $errores) {
    if (class_exists('AltaTenant', false)) throw new ErrorAlta(implode('; ', $errores));
    fwrite(STDERR, "No se hizo ningún cambio. Hay que corregir:\n  - " . implode("\n  - ", $errores) . "\n");
    exit(1);
}

function etiqueta($nombre) {
    return ucfirst(str_replace('_', ' ', preg_replace('/_id$/', '', $nombre)));
}

/** Completa los valores que se pueden omitir en un campo. */
function normalizarCampo(array $c) {
    $c['tipo'] = $c['tipo'] ?? 'text';
    $c['etiqueta'] = $c['etiqueta'] ?? etiqueta($c['nombre'] ?? '');
    $c['requerido'] = $c['requerido'] ?? false;
    $c['lista'] = $c['lista'] ?? !in_array($c['tipo'], ['textarea', 'hijos'], true);
    $c['formulario'] = $c['formulario'] ?? true;
    $c['ancho'] = $c['ancho'] ?? (in_array($c['tipo'], ['textarea', 'hijos', 'varios'], true) ? 1 : 2);
    if ($c['tipo'] === 'hijos') {
        $c['campos'] = array_map('normalizarCampo', $c['campos'] ?? []);
    }
    return $c;
}

function revisarCampo(array $c, $lugar, array $modulos, array $reservadas, $esHijo, array &$errores, $conOrigen = false) {
    $nombre = $c['nombre'] ?? '';
    $lugar .= '.' . ($nombre ?: '(sin nombre)');
    if (!preg_match(IDENTIFICADOR, $nombre)) {
        $errores[] = "$lugar: el nombre solo admite minúsculas sin tilde, números y guion bajo";
    }
    if (in_array($nombre, array_merge(['id', 'created_at', 'updated_at'], $esHijo ? ['activo'] : []), true)) {
        $errores[] = "$lugar: ese nombre lo usa el sistema; elegir otro";
    }
    if (in_array($nombre, $reservadas, true)) {
        $errores[] = "$lugar: es una palabra reservada de PostgreSQL; elegir otro nombre";
    }
    $tipos = $esHijo ? TIPOS_HIJOS : array_merge(array_keys(TIPOS), ['hijos', 'varios']);
    if (!in_array($c['tipo'], $tipos, true)) {
        $errores[] = "$lugar: tipo '{$c['tipo']}' no disponible aquí. Tipos: " . implode(', ', $tipos);
    }
    if (!in_array($c['ancho'], [1, 2, 3, 4], true)) {
        $errores[] = "$lugar: 'ancho' es la cantidad de campos por fila, de 1 a 4";
    }
    if ($c['requerido'] && !$c['formulario']) {
        $errores[] = "$lugar: no puede ser requerido si no está en el formulario";
    }
    if ($c['tipo'] === 'varios' && !isset($c['modulo'])) {
        $errores[] = "$lugar: 'varios' necesita 'modulo'";
    } elseif (in_array($c['tipo'], ['select', 'varios'], true)) {
        if (isset($c['modulo']) === isset($c['opciones'])) {
            $errores[] = "$lugar: un select lleva 'opciones' (lista fija) o 'modulo' (datos de otro módulo), solo uno";
        } elseif (isset($c['modulo'])) {
            $destino = $modulos[$c['modulo']] ?? null;
            if (!$destino) {
                $errores[] = "$lugar: el módulo '{$c['modulo']}' no está en la definición";
            } elseif (!in_array($c['mostrar'] ?? 'nombre', array_column($destino['campos'], 'nombre'), true)) {
                $errores[] = "$lugar: '{$c['modulo']}' no tiene el campo '" . ($c['mostrar'] ?? 'nombre') . "'; indicar uno en 'mostrar'";
            }
            if (isset($c['clave']) && ($destino['llave'] ?? null) !== [$c['clave']]) {
                $errores[] = "$lugar: 'clave' es la columna de la llave de '{$c['modulo']}'";
            }
            if ($c['tipo'] === 'select' && !$conOrigen && !preg_match('/_id$/', $nombre)) {
                $errores[] = "$lugar: un select de otro módulo debe terminar en _id";
            }
        } elseif (!is_array($c['opciones']) || !$c['opciones']) {
            $errores[] = "$lugar: 'opciones' está vacío";
        }
    }
}

/** Devuelve la definición completa y validada, o termina con la lista de errores. */
function leerDefinicion($archivo, array $reservadas) {
    $dePantalla = class_exists('AltaTenant', false);
    if (!$dePantalla && !is_readable($archivo)) {
        fallar(["No se puede leer el archivo $archivo"]);
    }
    $def = $dePantalla ? AltaTenant::$definicion : json_decode(file_get_contents($archivo), true);
    if (!is_array($def)) {
        fallar(['El archivo no es un JSON válido: ' . json_last_error_msg()]);
    }

    $errores = [];
    $t = $def['tenant'] ?? [];
    if (!preg_match('/^[A-Z][A-Z0-9_]*$/', $t['codigo'] ?? '')) {
        $errores[] = "tenant.codigo: solo mayúsculas, números y guion bajo";
    }
    if (empty($t['nombre'])) {
        $errores[] = 'tenant.nombre: falta';
    }
    $t['base'] = $t['base'] ?? strtolower($t['codigo'] ?? '');
    // Una base que ya existe puede tener otro nombre, como mi-base
    if (!preg_match(($def['origen']['modo'] ?? '') === 'directa' ? '/^[\w-]{1,63}$/D' : IDENTIFICADOR, $t['base'])) {
        $errores[] = 'tenant.base: nombre de base de datos inválido';
    }

    $origen = isset($def['origen']) ? revisarOrigen($def['origen'], $t['base'], $def['modulos'] ?? [], $errores) : null;

    $modulos = $def['modulos'] ?? [];
    if (!$modulos) {
        $errores[] = 'modulos: hace falta al menos uno, o la aplicación no abre';
    }
    foreach ($modulos as $codigo => $m) {
        $modulos[$codigo]['campos'] = array_map('normalizarCampo', $m['campos'] ?? []);
    }

    $codigos = array_keys($modulos);
    foreach ($modulos as $codigo => $m) {
        if (!$origen && isset($m['llave'])) $errores[] = "modulos.$codigo.llave: solo con 'origen'; las tablas que crea este script llevan un id numerado";
        if (!preg_match(IDENTIFICADOR, $codigo)) {
            $errores[] = "modulos.$codigo: el código solo admite minúsculas sin tilde, números y guion bajo";
        } elseif (in_array($codigo, $reservadas, true)) {
            $errores[] = "modulos.$codigo: es una palabra reservada de PostgreSQL; elegir otro nombre";
        } elseif (in_array($codigo, MODULOS_USUARIOS, true)) {
            $errores[] = "modulos.$codigo: ese nombre lo usa el sistema; elegir otro";
        }
        foreach ($m['sp'] ?? [] as $accion => $sp) {
            if (!isset(PARAMETROS_SP[$accion])) {
                $errores[] = "modulos.$codigo.sp: acciones posibles: " . implode(', ', array_keys(PARAMETROS_SP));
            } elseif (!preg_match('/^[a-z_][a-z0-9_]{0,62}$/', $sp)) {
                $errores[] = "modulos.$codigo.sp.$accion: nombre de SP inválido";
            }
        }
        if (empty($m['singular']) || empty($m['plural'])) {
            $errores[] = "modulos.$codigo: faltan 'singular' o 'plural'";
        }
        if (!array_filter($m['campos'], function ($c) { return esColumna($c); })) {
            $errores[] = "modulos.$codigo: necesita al menos un campo propio";
        }
        $nombres = array_column($m['campos'], 'nombre');
        if (count($nombres) !== count(array_unique($nombres))) {
            $errores[] = "modulos.$codigo: hay campos repetidos";
        }
        foreach ($m['campos'] as $c) {
            revisarCampo($c, "modulos.$codigo", $modulos, $reservadas, false, $errores, $origen !== null);
            if (in_array($c['nombre'] ?? '', CAMPOS_EXCLUIDOS[$codigo] ?? [], true)) {
                $errores[] = "modulos.$codigo.{$c['nombre']}: la pantalla no envía ese campo al editar; elegir otro nombre";
            }
            if (!esColumna($c) && strlen("{$codigo}_" . ($c['nombre'] ?? '')) > 60) {
                $errores[] = "modulos.$codigo.{$c['nombre']}: el nombre de la tabla quedaría demasiado largo";
            }
            if ($c['tipo'] === 'varios' && isset($modulos["{$codigo}_" . ($c['nombre'] ?? '')])) {
                $errores[] = "modulos.$codigo.{$c['nombre']}: ya hay un módulo llamado {$codigo}_{$c['nombre']}";
            }
            if ($c['tipo'] === 'hijos') {
                $hijo = $codigo . '_' . ($c['nombre'] ?? '');
                if (isset($modulos[$hijo])) {
                    $errores[] = "modulos.$codigo.{$c['nombre']}: ya hay un módulo llamado $hijo";
                }
                if (!$c['campos']) {
                    $errores[] = "modulos.$codigo.{$c['nombre']}: necesita 'campos'";
                }
                foreach ($c['campos'] as $ch) {
                    revisarCampo($ch, "modulos.$codigo.{$c['nombre']}", $modulos, $reservadas, true, $errores);
                }
            }
        }
    }

    foreach ($modulos as $codigo => $m) {
        if (isset($m['calendario'])) $modulos[$codigo]['calendario'] = revisarCalendario($m['calendario'], $codigo, $m['campos'], $errores);
        if (isset($m['ficha'])) $modulos[$codigo]['ficha'] = revisarFicha($m['ficha'], $codigo, $modulos, $errores);
        if (isset($m['estados'])) $modulos[$codigo]['estados'] = revisarEstados($m['estados'], $codigo, $m['campos'], $errores);
    }

    $visibles = array_merge($codigos, ['usuarios']);
    $roles = $def['roles'] ?? [];
    foreach ($roles as $r) {
        $rol = $r['codigo'] ?? '';
        if (!preg_match('/^[A-Z][A-Z0-9_]*$/', $rol) || $rol === 'ADMIN' || empty($r['nombre'])) {
            $errores[] = "roles.$rol: necesita 'nombre' y un código en mayúsculas distinto de ADMIN, que se crea solo";
        }
        foreach ($r['permisos'] ?? [] as $modulo => $acciones) {
            if (!in_array($modulo, $visibles, true)) {
                $errores[] = "roles.$rol: el módulo '$modulo' no existe";
            }
            $posibles = array_merge(ACCIONES, array_column($modulos[$modulo]['estados']['cambios'] ?? [], 'codigo'));
            if (array_diff($acciones, $posibles)) {
                $errores[] = "roles.$rol.$modulo: acciones posibles: " . implode(', ', $posibles);
            }
        }
    }

    $menu = $def['menu'] ?? [['nombre' => 'Gestión', 'icono' => 'bi bi-folder', 'modulos' => $codigos]];
    $enMenu = $menu ? array_merge(...array_map(function ($g) { return $g['modulos'] ?? []; }, $menu)) : [];
    foreach (array_diff($enMenu, $visibles) as $modulo) {
        $errores[] = "menu: el módulo '$modulo' no existe";
    }
    foreach ($menu as $g) {
        if (empty($g['nombre'])) {
            $errores[] = 'menu: hay un grupo sin nombre';
        }
    }
    if (!in_array('usuarios', $enMenu, true)) {
        $menu[] = ['nombre' => 'Administración', 'icono' => 'bi bi-gear', 'modulos' => ['usuarios']];
    }

    $inicial = $t['moduloInicial'] ?? $codigos[0] ?? '';
    if ($codigos && !in_array($inicial, $codigos, true)) {
        $errores[] = "tenant.moduloInicial: el módulo '$inicial' no existe";
    }
    $t['moduloInicial'] = $inicial;

    $u = $def['usuario'] ?? [];
    foreach (['username', 'nombre', 'apellido', 'email'] as $campo) {
        if (empty($u[$campo])) {
            $errores[] = "usuario.$campo: falta (es el primer administrador)";
        }
    }
    $rolesPanel = array_merge(['ADMIN'], array_column($roles, 'codigo'));
    $panel = isset($def['panel']) ? revisarPanel($def['panel'], $modulos, $rolesPanel, $errores) : null;
    $porAvisar = isset($def['avisos']) ? revisarAvisos($def['avisos'], $modulos, $rolesPanel, $errores) : null;
    if ($porAvisar !== null) $porAvisar = ['zonaHoraria' => $panel['zonaHoraria'] ?? 'America/Santiago', 'lista' => $porAvisar];
    $auditoria = $def['auditoria'] ?? null;
    if ($auditoria !== null && !is_bool($auditoria)) {
        $dias = is_array($auditoria) && array_keys($auditoria) === ['guardarDias'] ? $auditoria['guardarDias'] : null;
        if (!is_int($dias) || $dias < 30) $errores[] = 'auditoria: puede ser true, false o {"guardarDias": 365}, con 30 días o más';
    }
    if (isset($def['api']) && !is_bool($def['api'])) $errores[] = 'api: puede ser true o false';
    // Archivos con los SP propios, con ruta relativa al JSON
    $sqlPropio = '';
    foreach ((array)($def['sql'] ?? []) as $nombre) {
        $ruta = dirname($archivo) . '/' . $nombre;
        if (is_readable($ruta)) {
            $sqlPropio .= file_get_contents($ruta) . "\n";
        } else {
            $errores[] = "sql: no se puede leer $ruta";
        }
    }
    if ($errores) {
        fallar($errores);
    }

    $avisos = [];
    foreach (array_diff($codigos, $enMenu) as $modulo) {
        $avisos[] = "El módulo '$modulo' no está en ningún grupo del menú";
    }
    foreach ($roles as $r) {
        foreach ($porAvisar['lista'] ?? [] as $a) {
            if (in_array($r['codigo'], $a['para']['roles'] ?? [], true) && !in_array('ver', $r['permisos'][$a['modulo']] ?? [], true)) {
                $avisos[] = "El rol {$r['codigo']} no puede ver '{$a['modulo']}', así que no recibirá el aviso '{$a['codigo']}'";
            }
        }
        foreach ($r['permisos'] ?? [] as $modulo => $acciones) {
            if (in_array('auditoria', $acciones, true) && !$auditoria) {
                $avisos[] = "El rol {$r['codigo']} puede ver la auditoría de '$modulo', pero el tenant no la tiene activada";
            }
            if (array_diff($acciones, ACCIONES) && !in_array('ver', $acciones, true)) {
                $avisos[] = "El rol {$r['codigo']} puede cambiar el estado en '$modulo' pero no verlo, así que no podrá hacerlo";
            }
            if (in_array('exportar', $acciones, true) && !in_array('ver', $acciones, true)) {
                $avisos[] = "El rol {$r['codigo']} puede exportar '$modulo' pero no verlo, así que no podrá hacerlo";
            }
            if (in_array('importar', $acciones, true) && (!in_array('ver', $acciones, true) || !array_intersect(['crear', 'editar'], $acciones))) {
                $avisos[] = "El rol {$r['codigo']} puede importar '$modulo', pero le falta verlo, o crear o editar en él, así que no podrá hacerlo";
            }
            if (array_intersect(['compartir', 'avanzado'], $acciones) && !in_array('ver', $acciones, true)) {
                $avisos[] = "El rol {$r['codigo']} tiene permisos de filtros en '$modulo' pero no puede verlo, así que no podrá usarlos";
            }
            foreach (array_intersect(['crear', 'editar'], $acciones) ? ($modulos[$modulo]['campos'] ?? []) : [] as $c) {
                foreach (array_merge([$c], $c['campos'] ?? []) as $s) {
                    if (isset($s['modulo']) && !in_array('ver', $r['permisos'][$s['modulo']] ?? [], true)) {
                        $avisos[] = "El rol {$r['codigo']} no puede ver '{$s['modulo']}', así que la lista '{$s['etiqueta']}' de '$modulo' le saldrá vacía";
                    }
                }
            }
        }
    }
    return ['tenant' => $t, 'origen' => $origen, 'modulos' => $origen ? $modulos : ordenarModulos($modulos), 'roles' => $roles,
        'menu' => $menu, 'usuario' => $u, 'sql' => $sqlPropio, 'panel' => $panel, 'avisos' => $porAvisar, 'auditoria' => $auditoria, 'api' => $def['api'] ?? null, 'advertencias' => array_unique($avisos)];
}

/** De qué base salen las tablas, que ya existen: por eso sus módulos llevan solo campos con columna, y no se crea ninguna. */
function revisarOrigen($o, $base, array $modulos, array &$errores) {
    $modo = is_array($o) ? $o['modo'] ?? '' : '';
    if (!in_array($modo, ['directa', 'copia', 'importada'], true) || ($modo === 'importada' && !(class_exists('AltaTenant', false) && AltaTenant::$usuario))) {
        $errores[] = "origen.modo: puede ser directa o copia"; // importada, solo desde la pantalla del superadmin
        return null;
    }
    $o += ['base' => $base, 'datos' => true, 'soloConsulta' => []];
    if (!is_string($o['base']) || ($o['base'] === $base) !== ($modo === 'directa')) $errores[] = $modo === 'directa' ? 'origen: directa usa la misma base de tenant.base' : 'origen.base: falta la base que se copia, distinta de tenant.base';
    if (array_diff($o['soloConsulta'], array_keys($modulos))) $errores[] = 'origen.soloConsulta: lleva módulos de la definición';
    foreach ($modulos as $codigo => $m) {
        if (isset($m['estados']) || conArchivos($m['ficha'] ?? null)) $errores[] = "modulos.$codigo: con 'origen' no lleva estados ni archivos";
        if (array_intersect(array_column($m['campos'] ?? [], 'tipo'), ['hijos', 'varios'])) $errores[] = "modulos.$codigo: con 'origen' no lleva campos hijos ni varios";
        if (isset($m['llave']) && !$m['llave'] && !in_array($codigo, $o['soloConsulta'], true)) $errores[] = "modulos.$codigo: sin llave va en origen.soloConsulta";
    }
    return $o;
}

/** Revisa el panel y le agrega lo que necesita para calcular: la tabla de cada nombre y las opciones de cada lista. */
function revisarPanel(array $panel, array $modulos, array $roles, array &$errores) {
    if (isset($panel['periodo']) && !in_array($panel['periodo'], Panel::PERIODOS_GRAFICO, true)) {
        $errores[] = 'panel.periodo: puede ser ' . implode(', ', Panel::PERIODOS_GRAFICO);
    }
    if (isset($panel['zonaHoraria']) && !in_array($panel['zonaHoraria'], timezone_identifiers_list(), true)) {
        $errores[] = "panel.zonaHoraria: no existe '{$panel['zonaHoraria']}'; un ejemplo es America/Santiago";
    }
    $bloques = isset($panel['mapa']) ? [['mapa', 'mapa', &$panel['mapa']]] : [];
    foreach (['indicadores', 'graficos'] as $tipo) {
        foreach ($panel[$tipo] ?? [] as $i => $_) $bloques[] = [$tipo, "$tipo." . ($i + 1), &$panel[$tipo][$i]];
    }
    if (!$bloques) $errores[] = "panel: necesita 'indicadores', 'graficos' o 'mapa'";

    foreach ($bloques as &$x) {
        list($tipo, $lugar) = $x;
        $b = &$x[2];
        $lugar = "panel.$lugar";
        if (empty($b['titulo'])) $errores[] = "$lugar: falta 'titulo'";
        $modulo = $modulos[$b['modulo'] ?? ''] ?? null;
        if (!$modulo) {
            $errores[] = "$lugar: el módulo '" . ($b['modulo'] ?? '') . "' no está en la definición";
            continue;
        }
        if ($desconocidos = array_diff((array)($b['roles'] ?? []), $roles)) {
            $errores[] = "$lugar.roles: no existe " . implode(', ', $desconocidos);
        }
        $campos = array_column(array_filter($modulo['campos'], 'esColumna'), null, 'nombre');
        $propios = $campos; // de donde salen agrupar, sumar y promediar
        if (isset($b['hijos'])) {
            $hijo = array_column($modulo['campos'], null, 'nombre')[$b['hijos']] ?? null;
            if (($hijo['tipo'] ?? '') !== 'hijos') {
                $errores[] = "$lugar.hijos: '{$b['hijos']}' no es un campo de tipo hijos de {$b['modulo']}";
                continue;
            }
            $propios = array_column($hijo['campos'], null, 'nombre');
        }
        $exigir = function ($clave, array $tipos, array $entre) use (&$b, $lugar, &$errores) {
            if (isset($b[$clave]) && !in_array($entre[$b[$clave]]['tipo'] ?? '', $tipos, true)) {
                $errores[] = "$lugar.$clave: '{$b[$clave]}' debe ser un campo de tipo " . implode(' o ', $tipos);
            }
        };
        $exigir('sumar', ['number'], $propios);
        $exigir('promediar', ['number'], $propios);
        $exigir('campoFecha', ['date', 'datetime'], $campos);
        foreach (['filtro', 'destacar'] as $clave) {
            if (!isset($b[$clave])) continue;
            $b[$clave] = revisarFiltro($b[$clave], $campos, $b['modulo'], "$lugar.$clave", $errores);
        }
        if (isset($b['periodo']) && (!in_array($b['periodo'], Panel::PERIODOS, true) || $tipo === 'mapa')) {
            $errores[] = "$lugar.periodo: en indicadores y gráficos puede ser " . implode(', ', Panel::PERIODOS);
        }

        if ($tipo === 'mapa') {
            $exigir('campo', ['ubicacion'], $campos);
            $b['mostrar'] = $b['mostrar'] ?? 'nombre';
            if (empty($b['campo'])) $errores[] = "$lugar: falta 'campo', de tipo ubicacion";
            if (!isset($campos[$b['mostrar']])) $errores[] = "$lugar.mostrar: '{$b['modulo']}' no tiene el campo '{$b['mostrar']}'";
            if (isset($b['destacar']) && count((array)($b['leyenda'] ?? [])) !== 2) {
                $errores[] = "$lugar: con 'destacar' hace falta 'leyenda' con dos textos: el de los destacados y el del resto";
            }
            continue;
        }
        if ($tipo === 'graficos') {
            if (!in_array($b['tipo'] ?? '', TIPOS_GRAFICO, true)) {
                $errores[] = "$lugar.tipo: puede ser " . implode(', ', TIPOS_GRAFICO);
                continue;
            }
            $c = $propios[$b['agrupar'] ?? ''] ?? null;
            if (!$c) {
                $errores[] = "$lugar.agrupar: falta, o no es un campo de " . (isset($b['hijos']) ? $b['hijos'] : $b['modulo']);
                continue;
            }
            $esFecha = in_array($c['tipo'], ['date', 'datetime'], true);
            if ($esFecha !== in_array($b['tipo'], ['barras', 'linea'], true) || ($esFecha && isset($b['hijos']))) {
                $errores[] = "$lugar: barras y linea se agrupan por una fecha del módulo; dona y ranking, por otro campo";
                continue;
            }
            if ($esFecha) {
                $b['campoFecha'] = $b['agrupar'];
            } elseif (isset($c['modulo'])) {
                $b += ['tabla' => $c['modulo'], 'mostrar' => $c['mostrar'] ?? 'nombre'];
            } elseif (isset($c['opciones'])) {
                $b['opciones'] = [];
                foreach ($c['opciones'] as $o) $b['opciones'][is_array($o) ? $o['value'] : $o] = is_array($o) ? $o['text'] : $o;
            } elseif ($c['tipo'] === 'checkbox') {
                $b['opciones'] = ['true' => 'Sí', 'false' => 'No'];
            }
            if ($b['tipo'] === 'dona' && (empty($b['opciones']) || count($b['opciones']) > 6)) {
                $errores[] = "$lugar: dona se agrupa por un select con hasta 6 'opciones' o por un checkbox; para lo demás se usa ranking";
            }
        }
        if (isset($b['periodo']) && empty($b['campoFecha'])) $errores[] = "$lugar: con 'periodo' hace falta 'campoFecha'";
        if ($tipo === 'indicadores' && isset($b['campoFecha']) && empty($b['periodo'])) $errores[] = "$lugar: con 'campoFecha' hace falta 'periodo'";
    }
    return $panel;
}

/**
 * Revisa los avisos y les agrega lo que config/Avisos.php necesita: el tipo y el origen de cada campo que se muestra,
 * y los pasos para llegar al correo del cliente.
 */
function revisarAvisos($avisos, array $modulos, array $roles, array &$errores) {
    if (!is_array($avisos) || array_keys($avisos) !== array_keys(array_keys($avisos))) {
        $errores[] = 'avisos: es una lista';
        return [];
    }
    $lista = [];
    foreach ($avisos as $i => $a) {
        $lugar = 'avisos.' . ($i + 1);
        $previos = count($errores);
        if (!is_array($a) || $sobran = array_diff(array_keys($a), ['codigo', 'titulo', 'icono', 'modulo', 'campoFecha', 'periodo', 'filtro', 'hora', 'cadaMinutos', 'mostrar', 'para'])) {
            $errores[] = "$lugar: no se reconoce " . implode(', ', $sobran ?? ['el contenido']);
            continue;
        }
        if (!preg_match(IDENTIFICADOR, $a['codigo'] ?? '')) $errores[] = "$lugar.codigo: solo admite minúsculas sin tilde, números y guion bajo";
        elseif (in_array($a['codigo'], array_column($lista, 'codigo'), true)) $errores[] = "$lugar.codigo: '{$a['codigo']}' está repetido";
        if (empty($a['titulo'])) $errores[] = "$lugar: falta 'titulo'";
        $modulo = $modulos[$a['modulo'] ?? ''] ?? null;
        if (!$modulo) {
            $errores[] = "$lugar: el módulo '" . ($a['modulo'] ?? '') . "' no está en la definición";
            continue;
        }
        $campos = array_column(array_filter($modulo['campos'], 'esColumna'), null, 'nombre');
        if (isset($a['campoFecha']) !== isset($a['periodo'])) $errores[] = "$lugar: 'campoFecha' y 'periodo' van juntos";
        if (isset($a['campoFecha']) && !in_array($campos[$a['campoFecha']]['tipo'] ?? '', ['date', 'datetime'], true)) $errores[] = "$lugar.campoFecha: debe ser un campo date o datetime";
        if (isset($a['periodo']) && !in_array($a['periodo'], Avisos::PERIODOS, true)) $errores[] = "$lugar.periodo: puede ser " . implode(', ', Avisos::PERIODOS);
        if (!isset($a['campoFecha']) && empty($a['filtro'])) $errores[] = "$lugar: necesita 'filtro', o 'campoFecha' con 'periodo'";
        if (isset($a['filtro'])) $a['filtro'] = revisarFiltro($a['filtro'], $campos, $a['modulo'], "$lugar.filtro", $errores);
        if (isset($a['hora']) && !preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $a['hora'])) $errores[] = "$lugar.hora: se escribe como 18:00";
        $cada = $a['cadaMinutos'] ?? 5;
        if (!is_int($cada) || $cada < 5 || $cada > 720 || $cada % 5) $errores[] = "$lugar.cadaMinutos: un múltiplo de 5, hasta 720";

        $para = $a['para'] ?? [];
        if (!is_array($para) || array_diff(array_keys($para), ['roles', 'cliente']) || (empty($para['roles']) && empty($para['cliente']))) {
            $errores[] = "$lugar.para: lleva 'roles', 'cliente' o ambos";
            continue;
        }
        if ($desconocidos = array_diff((array)($para['roles'] ?? []), $roles)) $errores[] = "$lugar.para.roles: no existe " . implode(', ', $desconocidos);
        $a['para']['roles'] = array_values((array)($para['roles'] ?? []));
        $usados = $a['mostrar'] = array_values((array)($a['mostrar'] ?? []));
        if ($a['para']['roles'] && !$usados) $errores[] = "$lugar.mostrar: falta; es la lista de campos que se leen en cada registro";
        if (isset($para['cliente'])) {
            $cliente = $para['cliente'];
            if (empty($cliente['correo']) || empty($cliente['asunto']) || empty($cliente['mensaje'])) {
                $errores[] = "$lugar.para.cliente: necesita 'correo', 'asunto' y 'mensaje'";
                continue;
            }
            // "mascota_id.dueno_id.email": cada paso es un select de otro módulo; el último, el campo con el correo
            $pasos = explode('.', $cliente['correo']);
            $final = array_pop($pasos);
            $ruta = [];
            $origen = $modulo;
            foreach ($pasos as $paso) {
                $c = array_column($origen['campos'], null, 'nombre')[$paso] ?? [];
                $origen = ($c['tipo'] ?? '') === 'select' && isset($c['modulo'], $modulos[$c['modulo']]) ? $modulos[$c['modulo']] : null;
                if (!$origen) break;
                $ruta[] = [$paso, $c['modulo']];
            }
            if (!$origen || (array_column($origen['campos'], null, 'nombre')[$final]['tipo'] ?? '') !== 'email') {
                $errores[] = "$lugar.para.cliente.correo: '{$cliente['correo']}' no llega a un campo de tipo email";
            }
            $a['para']['cliente'] = ['ruta' => $ruta, 'campo' => $final, 'asunto' => $cliente['asunto'], 'mensaje' => $cliente['mensaje']];
            preg_match_all('/\{(\w+)\}/', $cliente['mensaje'], $x);
            $usados = array_merge($usados, $x[1]);
        }
        $a['campos'] = [];
        foreach (array_unique($usados) as $nombre) {
            $c = $campos[$nombre] ?? null;
            if (!$c) {
                $errores[] = "$lugar: '$nombre' no es un campo de {$a['modulo']}";
                continue;
            }
            $a['campos'][$nombre] = ['etiqueta' => $c['etiqueta'], 'tipo' => $c['tipo']];
            if (isset($c['modulo'])) $a['campos'][$nombre] += ['tabla' => $c['modulo'], 'mostrar' => $c['mostrar'] ?? 'nombre'];
            foreach ($c['opciones'] ?? [] as $o) $a['campos'][$nombre]['opciones'][is_array($o) ? $o['value'] : $o] = is_array($o) ? $o['text'] : $o;
        }
        if (count($errores) === $previos) $lista[] = $a;
    }
    return $lista;
}

/** Devuelve el filtro como lista de condiciones. */
function revisarFiltro($filtro, array $campos, $modulo, $lugar, array &$errores) {
    if (!is_array($filtro) || !$filtro) {
        $errores[] = "$lugar: se escribe [\"campo\", \"=\", valor]";
        return null;
    }
    if (!is_array($filtro[0])) $filtro = [$filtro]; // una sola condición
    foreach ($filtro as $f) {
        if (!isset($campos[$f[0] ?? '']) || !in_array($f[1] ?? '', COMPARADORES, true)
            || (!in_array($f[1], ['vacio', 'no_vacio'], true) && !is_scalar($f[2] ?? null))) {
            $errores[] = "$lugar: se escribe [\"campo\", comparador, valor], con un campo de $modulo y uno de estos comparadores: "
                . implode(' ', COMPARADORES);
        }
    }
    return $filtro;
}

/** Revisa el calendario de un módulo y cambia cada select de otro módulo por la columna que trae su nombre. */
function revisarCalendario($cal, $codigo, array $campos, array &$errores) {
    $lugar = "modulos.$codigo.calendario";
    if (!is_array($cal) || array_diff(array_keys($cal), ['fecha', 'titulo', 'color', 'minutos'])) {
        $errores[] = "$lugar: se escribe con 'fecha', 'titulo', 'color' y 'minutos'";
        return null;
    }
    $campos = array_column(array_filter($campos, 'esColumna'), null, 'nombre');
    $fecha = $campos[$cal['fecha'] ?? ''] ?? null;
    if (!$fecha || !in_array($fecha['tipo'], ['date', 'datetime'], true) || !$fecha['formulario']) {
        $errores[] = "$lugar.fecha: debe ser un campo date o datetime del formulario";
    }
    $titulo = [];
    foreach ((array)($cal['titulo'] ?? []) as $nombre) {
        $c = is_string($nombre) ? $campos[$nombre] ?? null : null;
        if (!$c || !in_array($c['tipo'], ['text', 'email', 'tel', 'textarea', 'number', 'select'], true)) {
            $errores[] = "$lugar.titulo: cada uno debe ser un campo de texto, número o select del módulo";
            continue;
        }
        $titulo[] = isset($c['modulo']) ? columnaMostrada($c) : $nombre;
    }
    if (empty($cal['titulo'])) $errores[] = "$lugar.titulo: falta; es la lista de campos que se leen en cada registro";
    if (isset($cal['color'])) {
        $opciones = $campos[$cal['color']]['opciones'] ?? [];
        if (!$opciones || count($opciones) > 6 || !$campos[$cal['color']]['formulario']) {
            $errores[] = "$lugar.color: debe ser un select del formulario con hasta 6 'opciones'";
        }
    }
    $minutos = $cal['minutos'] ?? 30;
    if (!is_int($minutos) || $minutos < 5 || $minutos > 1440) $errores[] = "$lugar.minutos: es un número entero, de 5 a 1440";
    return ['fecha' => $cal['fecha'] ?? '', 'titulo' => $titulo, 'color' => $cal['color'] ?? null, 'minutos' => $minutos];
}

/**
 * Revisa la ficha de un módulo. Los campos que no se ponen en una pestaña quedan en Registro, y las pestañas de otro módulo
 * indican en "por" el select de ese módulo que apunta a este. La de los adjuntos lleva "archivos": true.
 */
function revisarFicha($ficha, $codigo, array $modulos, array &$errores) {
    $lugar = "modulos.$codigo.ficha";
    if (!is_array($ficha) || array_diff(array_keys($ficha), ['titulo', 'resumen', 'pestanas']) || !is_array($ficha['pestanas'] ?? [])) {
        $errores[] = "$lugar: se escribe con 'titulo', 'resumen' y 'pestanas'";
        return null;
    }
    $campos = array_column($modulos[$codigo]['campos'], null, 'nombre');
    $leer = function ($nombre, $clave) use ($campos, $lugar, &$errores) {
        $c = is_string($nombre) ? $campos[$nombre] ?? null : null;
        if (!$c || !in_array($c['tipo'], ['text', 'email', 'tel', 'number', 'date', 'datetime', 'select'], true)) {
            $errores[] = "$lugar.$clave: debe ser un campo de texto, número, fecha o select del módulo";
            return null;
        }
        return isset($c['modulo']) ? columnaMostrada($c) : $nombre;
    };
    $salida = ['titulo' => isset($ficha['titulo']) ? $leer($ficha['titulo'], 'titulo') : null, 'resumen' => [], 'pestanas' => []];
    foreach ((array)($ficha['resumen'] ?? []) as $nombre) $salida['resumen'][] = $leer($nombre, 'resumen');

    $usados = [];
    foreach ($ficha['pestanas'] ?? [] as $i => $p) {
        $aqui = "$lugar.pestanas." . ($p['nombre'] ?? $i);
        if (!is_array($p) || !is_string($p['nombre'] ?? null) || $p['nombre'] === '') {
            $errores[] = "$aqui: falta 'nombre'";
        } elseif (in_array($p['nombre'], ['Listado', 'Registro', 'Estados', 'Historial'], true)) {
            $errores[] = "$aqui: esa pestaña se agrega sola";
        } elseif (isset($p['campos']) + isset($p['modulo']) + isset($p['archivos']) !== 1) {
            $errores[] = "$aqui: lleva 'campos', o 'modulo' con 'por', o 'archivos', pero solo uno";
        } elseif (isset($p['archivos'])) {
            if ($p['archivos'] !== true) $errores[] = "$aqui.archivos: solo puede ser true";
            if (conArchivos($salida)) $errores[] = "$aqui: ya hay otra pestaña con 'archivos'";
            $salida['pestanas'][] = ['nombre' => $p['nombre'], 'archivos' => true];
        } elseif (isset($p['campos'])) {
            foreach ((array)$p['campos'] as $nombre) {
                if (!is_string($nombre) || empty($campos[$nombre]['formulario'])) $errores[] = "$aqui: " . json_encode($nombre) . " no es un campo del formulario";
                elseif (in_array($nombre, $usados, true)) $errores[] = "$aqui: el campo '$nombre' ya está en otra pestaña";
                $usados[] = $nombre;
            }
            if (!$p['campos']) $errores[] = "$aqui: 'campos' está vacío";
            $salida['pestanas'][] = ['nombre' => $p['nombre'], 'campos' => array_values((array)$p['campos'])];
        } else {
            $otro = is_string($p['modulo']) ? $modulos[$p['modulo']] ?? null : null;
            $por = $otro ? array_column($otro['campos'], null, 'nombre')[$p['por'] ?? ''] ?? null : null;
            if (!$otro) $errores[] = "$aqui: el módulo no está en la definición";
            elseif (!$por || $por['tipo'] !== 'select' || ($por['modulo'] ?? '') !== $codigo || !$por['formulario']) {
                $errores[] = "$aqui.por: debe ser un select del formulario de '{$p['modulo']}' que apunte a '$codigo'";
            } else {
                $salida['pestanas'][] = ['nombre' => $p['nombre'], 'modulo' => $p['modulo'], 'por' => $p['por'], 'columna' => columnaMostrada($por)];
            }
        }
    }
    if (!array_diff(array_keys(array_filter($campos, function ($c) { return $c['formulario']; })), $usados)) {
        $errores[] = "$lugar.pestanas: al menos un campo debe quedar fuera, para la pestaña Registro";
    }
    return $salida;
}

/**
 * Revisa los estados de un módulo y completa cada cambio. "campo" es un select con opciones y su "defecto" es el estado inicial.
 *   {"campo": "estado", "bloqueados": ["Aprobada"], "cambios": [{"codigo": "aprobar", "nombre": "Aprobar", "de": "Borrador", "a": "Aprobada",
 *    "comentario": true (se exige), "otraPersona": true (no lo hace quien creó el registro), "sp": "sp_x" (recibe el id)}]}
 */
function revisarEstados($def, $codigo, array $campos, array &$errores) {
    $lugar = "modulos.$codigo.estados";
    if (!is_array($def) || array_diff(array_keys($def), ['campo', 'bloqueados', 'cambios']) || !is_array($def['cambios'] ?? null) || !is_array($def['bloqueados'] ?? [])) {
        $errores[] = "$lugar: se escribe con 'campo', 'bloqueados' y 'cambios'";
        return null;
    }
    $c = array_column($campos, null, 'nombre')[is_string($def['campo'] ?? null) ? $def['campo'] : ''] ?? null;
    if (!$c || $c['tipo'] !== 'select' || empty($c['opciones']) || !$c['formulario']) {
        $errores[] = "$lugar.campo: debe ser un select del formulario con 'opciones'";
        return null;
    }
    $estados = array_map(function ($o) { return (string)(is_array($o) ? $o['value'] : $o); }, $c['opciones']);
    $inicial = $c['defecto'] ?? null;
    $bloqueados = array_values($def['bloqueados'] ?? []);
    if (!in_array($inicial, $estados, true)) $errores[] = "$lugar: el campo '{$c['nombre']}' necesita en 'defecto' el estado inicial, que es una de sus opciones";
    if (array_diff($bloqueados, $estados)) $errores[] = "$lugar.bloqueados: no son opciones de '{$c['nombre']}': " . implode(', ', array_diff($bloqueados, $estados));
    if (in_array($inicial, $bloqueados, true)) $errores[] = "$lugar.bloqueados: el estado inicial no puede estar bloqueado, porque no se podría completar el registro";
    $cambios = [];
    foreach (array_values($def['cambios']) as $i => $x) {
        $aqui = "$lugar.cambios." . ($i + 1);
        if (!is_array($x) || array_diff(array_keys($x), ['codigo', 'nombre', 'de', 'a', 'comentario', 'otraPersona', 'sp'])) {
            $errores[] = "$aqui: lleva 'codigo', 'nombre', 'de' y 'a', y puede llevar 'comentario', 'otraPersona' y 'sp'";
            continue;
        }
        $de = array_values((array)($x['de'] ?? []));
        if (!is_string($x['codigo'] ?? null) || !preg_match(IDENTIFICADOR, $x['codigo'])) $errores[] = "$aqui.codigo: solo admite minúsculas sin tilde, números y guion bajo";
        elseif (in_array($x['codigo'], ACCIONES, true)) $errores[] = "$aqui.codigo: '{$x['codigo']}' ya es un permiso; elegir otro";
        elseif (in_array($x['codigo'], array_column($cambios, 'codigo'), true)) $errores[] = "$aqui.codigo: '{$x['codigo']}' está repetido";
        if (empty($x['nombre']) || !is_string($x['nombre'])) $errores[] = "$aqui: falta 'nombre'";
        if (!$de || array_diff($de, $estados) || !in_array($x['a'] ?? null, $estados, true)) $errores[] = "$aqui: 'de' y 'a' deben ser opciones de '{$c['nombre']}'";
        elseif (in_array($x['a'], $de, true)) $errores[] = "$aqui: 'a' no puede ser el mismo estado de partida";
        if (!is_bool($x['comentario'] ?? false) || !is_bool($x['otraPersona'] ?? false)) $errores[] = "$aqui: 'comentario' y 'otraPersona' son true o false";
        if (isset($x['sp']) && (!is_string($x['sp']) || !preg_match('/^[a-z_][a-z0-9_]{0,62}$/', $x['sp']))) $errores[] = "$aqui.sp: nombre de SP inválido";
        $cambios[] = ['codigo' => $x['codigo'] ?? '', 'nombre' => $x['nombre'] ?? '', 'de' => $de, 'a' => $x['a'] ?? '',
            'comentario' => $x['comentario'] ?? false, 'otraPersona' => $x['otraPersona'] ?? false, 'sp' => $x['sp'] ?? null];
    }
    if (!$cambios) $errores[] = "$lugar.cambios: está vacío";
    return ['campo' => $c['nombre'], 'inicial' => $inicial, 'estados' => $estados, 'bloqueados' => $bloqueados, 'cambios' => $cambios];
}

/** La ficha tiene la pestaña de los adjuntos. */
function conArchivos($ficha) {
    return in_array(true, array_column($ficha['pestanas'] ?? [], 'archivos'), true);
}

/** Primero los módulos a los que otros hacen referencia. */
function ordenarModulos(array $modulos) {
    $orden = [];
    $visitar = function ($codigo, $camino) use (&$visitar, &$orden, $modulos) {
        if (isset($orden[$codigo])) return;
        if (in_array($codigo, $camino, true)) {
            fallar(['Referencia circular entre módulos: ' . implode(' > ', array_merge($camino, [$codigo]))]);
        }
        foreach ($modulos[$codigo]['campos'] as $c) {
            foreach (array_merge([$c], $c['campos'] ?? []) as $s) {
                if (isset($s['modulo']) && $s['modulo'] !== $codigo) {
                    $visitar($s['modulo'], array_merge($camino, [$codigo]));
                }
            }
        }
        $orden[$codigo] = $modulos[$codigo];
    };
    foreach (array_keys($modulos) as $codigo) $visitar($codigo, []);
    return $orden;
}

// ---------------------------------------------------------------------------
// SQL de la base del tenant
// ---------------------------------------------------------------------------

/** Falso para 'hijos' y 'varios', que tienen su propia tabla. */
function esColumna(array $c) {
    return !in_array($c['tipo'], ['hijos', 'varios'], true);
}

function tipoColumna(array $c) {
    return isset($c['modulo']) ? 'integer' : TIPOS[$c['tipo']];
}

function definicionColumna(array $c, $tablaNueva = true) {
    $sql = "{$c['nombre']} " . tipoColumna($c);
    // En una tabla con filas no se puede exigir: lo exige solo el formulario
    if (($c['requerido'] && $tablaNueva) || $c['tipo'] === 'checkbox') $sql .= ' NOT NULL';
    if ($c['tipo'] === 'checkbox') $sql .= ' DEFAULT false';
    if (isset($c['modulo'])) $sql .= " REFERENCES {$c['modulo']}(id)";
    return $sql;
}

/** Nombre de la columna de texto que acompaña a un select de otro módulo: dueno_id => dueno_nombre */
function columnaMostrada(array $c) {
    return preg_replace('/_id$/', '', $c['nombre']) . '_' . ($c['mostrar'] ?? 'nombre');
}

function sqlTabla($tabla, array $columnas) {
    return "CREATE TABLE $tabla (\n  " . implode(",\n  ", $columnas) . "\n);\n";
}

/**
 * SQL de lo que falta en un módulo: la tabla completa si es nuevo, o solo sus campos nuevos.
 * $columnasDe($tabla) devuelve las columnas que ya existen, o [] si la tabla no existe.
 */
function sqlModulo($codigo, array $m, callable $columnasDe) {
    $sql = '';
    $completar = function ($tabla, array $campos, array $antes, array $despues) use (&$sql, $columnasDe) {
        $hay = $columnasDe($tabla);
        if (!$hay) {
            $sql .= sqlTabla($tabla, array_merge($antes, array_map('definicionColumna', $campos), $despues));
            return true;
        }
        foreach ($campos as $c) {
            if (!in_array($c['nombre'], $hay, true)) {
                $sql .= "ALTER TABLE $tabla ADD COLUMN " . definicionColumna($c, false) . ";\n";
            }
        }
        return false;
    };

    $completar($codigo, array_filter($m['campos'], 'esColumna'), ['id serial PRIMARY KEY'],
        ['created_at timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP', 'updated_at timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP']);
    foreach ($m['campos'] as $c) {
        $tabla = "{$codigo}_{$c['nombre']}";
        $padre = "{$codigo}_id integer NOT NULL REFERENCES $codigo(id) ON DELETE CASCADE";
        if ($c['tipo'] === 'hijos') {
            if ($completar($tabla, $c['campos'], ['id serial PRIMARY KEY', $padre], ['activo boolean NOT NULL DEFAULT true'])) {
                $sql .= "CREATE INDEX ON $tabla ({$codigo}_id);\n";
            }
        } elseif ($c['tipo'] === 'varios' && !$columnasDe($tabla)) {
            $sql .= sqlTabla($tabla, [$padre, "relacionado_id integer NOT NULL REFERENCES {$c['modulo']}(id)",
                "PRIMARY KEY ({$codigo}_id, relacionado_id)"]);
        }
    }
    return $sql;
}

/** Triggers de la auditoría de todos los módulos; las tablas de filas hijas se anotan dentro de su registro. */
function sqlAuditoria($auditoria, array $modulos) {
    if ($auditoria === null) return '';
    $sql = $auditoria ? file_get_contents(SP_AUDITORIA) . "\n" : '';
    foreach ($modulos as $codigo => $m) {
        if (isset($m['llave'])) {
            if ($m['llave']) $sql .= $auditoria ? "SELECT sp_auditoria_activar_llave('$codigo', ARRAY['" . implode("', '", array_map(function ($c) { return str_replace("'", "''", $c); }, $m['llave'])) . "']);\n" : "DROP TRIGGER IF EXISTS sis_auditoria ON $codigo;\n";
            continue;
        }
        $tablas = [$codigo => "'$codigo'"];
        foreach ($m['campos'] as $c) {
            if (!esColumna($c)) $tablas["{$codigo}_{$c['nombre']}"] = "'$codigo', '{$c['nombre']}'";
        }
        foreach ($tablas as $tabla => $argumentos) {
            $sql .= $auditoria ? "SELECT sp_auditoria_activar('$tabla', $argumentos);\n" : "DROP TRIGGER IF EXISTS sis_auditoria ON $tabla;\n";
        }
    }
    return $sql;
}

/** Tabla de los adjuntos, y el trigger que los elimina junto con su registro. Lo ya adjuntado se conserva si se quita la pestaña. */
function sqlArchivos(array $modulos) {
    $con = array_filter($modulos, function ($m) { return conArchivos($m['ficha'] ?? null); });
    $sql = $con ? file_get_contents(SP_ARCHIVOS) . "\n" : '';
    foreach (array_keys($con) as $codigo) {
        $sql .= "DROP TRIGGER IF EXISTS sis_archivos ON $codigo;\n"
            . "CREATE TRIGGER sis_archivos AFTER DELETE ON $codigo FOR EACH ROW EXECUTE FUNCTION sis_archivos_del_registro('$codigo');\n";
    }
    return $sql;
}

/** Reglas de los estados en cada tabla. Un módulo del archivo sin "estados" queda sin ellas; el historial se conserva. */
function sqlEstados(array $modulos) {
    $con = array_filter($modulos, function ($m) { return isset($m['estados']); });
    $sql = $con ? file_get_contents(SP_ESTADOS) . "\n" : '';
    foreach ($modulos as $codigo => $m) {
        $hijas = [];
        foreach ($m['campos'] as $c) if (!esColumna($c)) $hijas[] = "{$codigo}_{$c['nombre']}";
        if (isset($m['estados'])) {
            $def = json_encode(array_diff_key($m['estados'], ['cambios' => 1]), JSON_UNESCAPED_UNICODE);
            $sql .= "SELECT sp_estados_activar('$codigo', '" . str_replace("'", "''", $def) . "', '{" . implode(',', $hijas) . "}');\n";
        } else {
            foreach (array_merge([$codigo], $hijas) as $tabla) $sql .= "DROP TRIGGER IF EXISTS sis_estados ON $tabla;\n";
        }
    }
    return $sql;
}

/** SP propios indicados en la definición que no existen con los parámetros que les pasa la aplicación. */
function spFaltantes(PDO $datos, array $modulos) {
    $errores = [];
    $stmt = $datos->prepare('SELECT to_regprocedure(?)');
    foreach ($modulos as $codigo => $m) {
        foreach ($m['estados']['cambios'] ?? [] as $x) {
            if ($x['sp'] === null) continue;
            $stmt->execute(["{$x['sp']}(integer)"]);
            if (!$stmt->fetchColumn()) $errores[] = "modulos.$codigo.estados.{$x['codigo']}: no existe {$x['sp']}(integer) en la base del tenant; su código va en un archivo indicado en 'sql'";
        }
        foreach ($m['sp'] ?? [] as $accion => $sp) {
            $firma = "$sp(" . PARAMETROS_SP[$accion] . ')';
            $stmt->execute([$firma]);
            if (!$stmt->fetchColumn()) {
                $errores[] = "modulos.$codigo.sp.$accion: no existe $firma en la base del tenant; su código va en un archivo indicado en 'sql'";
            }
        }
    }
    return $errores;
}

// ---------------------------------------------------------------------------
// Filas de configuraciones_db
// ---------------------------------------------------------------------------

class Configuracion {
    private $db;
    private $tenant;

    public function __construct(PDO $db, $tenant) {
        $this->db = $db;
        $this->tenant = $tenant;
    }

    private function insertar($tabla, array $fila) {
        $fila = ['tenant_id' => $this->tenant] + $fila;
        $columnas = array_keys($fila);
        $stmt = $this->db->prepare("INSERT INTO $tabla (" . implode(', ', $columnas) . ')
            VALUES (:' . implode(', :', $columnas) . ') RETURNING id');
        foreach ($fila as $k => $v) {
            $stmt->bindValue(":$k", $v, is_bool($v) ? PDO::PARAM_BOOL : ($v === null ? PDO::PARAM_NULL : PDO::PARAM_STR));
        }
        $stmt->execute();
        return (int)$stmt->fetchColumn();
    }

    /** id de la fila que cumple las condiciones, o null. */
    private function buscar($tabla, array $condiciones) {
        $condiciones = ['tenant_id' => $this->tenant] + $condiciones;
        $donde = implode(' AND ', array_map(function ($c) { return "$c = :$c"; }, array_keys($condiciones)));
        $stmt = $this->db->prepare("SELECT id FROM $tabla WHERE $donde ORDER BY id LIMIT 1");
        $stmt->execute($condiciones);
        return $stmt->fetchColumn() ?: null;
    }

    public function sistema(array $t, $origen = null) {
        $corto = $t['nombreCorto'] ?? substr($t['codigo'], 0, 3);
        $claves = [
            'tenant.codigo' => $t['codigo'], 'tenant.nombre' => $t['nombre'],
            'tenant.tipo_aislamiento' => 'DEDICATED', 'tenant.activo' => 'true',
            'tenant.data_db_host' => DB_HOST, 'tenant.data_db_port' => DB_PORT,
            'tenant.data_db_name' => $t['base'], 'tenant.data_db_user' => usuarioDeDatos()[0],
            'tenant.data_db_password' => usuarioDeDatos()[1],
            'sistema.nombre' => $t['nombre'], 'sistema.version' => '1.0',
            'sistema.moduloInicial' => $t['moduloInicial'],
            // La base la crea este script: se pueden agregar campos desde el diseño (config/Campos.php). Si es de otro sistema, no
            'sistema.basePropia' => ($origen['modo'] ?? '') === 'directa' ? 'false' : 'true',
            'branding.nombre' => $t['nombre'], 'branding.nombreCorto' => $corto,
            'branding.logo' => $t['logo'] ?? 'bi bi-building', 'branding.slogan' => $t['slogan'] ?? '',
            'notificaciones.posicion' => 'top-right', 'notificaciones.duracion' => '5000',
            'notificaciones.maxVisible' => '3', 'notificaciones.animacion' => 'fade',
            'ui.layout.footer.mostrar' => 'true', 'ui.layout.footer.fijo' => 'false',
        ];
        if (!empty($origen['soloConsulta'])) $claves['sistema.soloConsulta'] = json_encode(array_values($origen['soloConsulta']));
        foreach ($t['colores'] ?? [] as $nombre => $valor) {
            $claves["branding.colores.$nombre"] = $valor;
        }
        foreach ($claves as $clave => $valor) {
            $this->insertar('cfg_sistema', ['clave' => $clave, 'valor' => $valor, 'tipo_dato' => 'string']);
        }
    }

    /** El panel queda igual al del archivo; sin "panel" en el archivo no se toca. */
    public function panel($panel) {
        if (!$panel) return;
        $this->claves(['sistema.panel' => 'true', 'panel.definicion' => json_encode($panel, JSON_UNESCAPED_UNICODE)]);
    }

    /** Igual que el panel; con una lista vacía dejan de revisarse. */
    public function avisos($avisos) {
        if (!$avisos) return;
        $this->claves(['sistema.avisos' => $avisos['lista'] ? 'true' : 'false', 'avisos.definicion' => json_encode($avisos, JSON_UNESCAPED_UNICODE)]);
    }

    /** Sin "auditoria" en el archivo no se toca. Con false se deja de anotar, pero lo ya anotado se conserva. */
    public function auditoria($auditoria) {
        if ($auditoria === null) return;
        $this->claves(['sistema.auditoria' => $auditoria ? 'true' : 'false', 'auditoria.definicion' => json_encode(is_array($auditoria) ? $auditoria : new stdClass())]);
    }

    /** Sin "api" en el archivo no se toca. */
    public function api($api) {
        if ($api !== null) $this->claves(['sistema.api' => $api ? 'true' : 'false']);
    }

    private function claves(array $claves) {
        foreach ($claves as $clave => $valor) {
            $id = $this->buscar('cfg_sistema', ['clave' => $clave]);
            if ($id) $this->actualizar('cfg_sistema', $id, 'valor', $valor);
            else $this->insertar('cfg_sistema', ['clave' => $clave, 'valor' => $valor, 'tipo_dato' => 'string']);
        }
    }

    /**
     * Cada módulo del archivo queda con su calendario o su ficha, o sin ellos; los que no están en el archivo no se tocan.
     * $siempre: se guarda aunque ningún módulo lo defina.
     */
    public function porModulo($propiedad, $clave, array $modulos, $siempre = false) {
        $stmt = $this->db->prepare('SELECT valor FROM cfg_sistema WHERE tenant_id = ? AND clave = ?');
        $stmt->execute([$this->tenant, $clave]);
        $actual = $stmt->fetchColumn();
        $todos = json_decode((string)$actual, true) ?: [];
        foreach ($modulos as $codigo => $m) {
            unset($todos[$codigo]);
            if (isset($m[$propiedad])) $todos[$codigo] = $m[$propiedad];
        }
        $valor = json_encode((object)$todos, JSON_UNESCAPED_UNICODE);
        if ($actual !== false) $this->actualizar('cfg_sistema', $this->buscar('cfg_sistema', ['clave' => $clave]), 'valor', $valor);
        elseif ($todos || $siempre) $this->insertar('cfg_sistema', ['clave' => $clave, 'valor' => $valor, 'tipo_dato' => 'string']);
    }

    public function menuDeUsuario() {
        $items = [
            ['Perfil', 'bi-person-circle', '#perfil', "editar('perfil_usuario', auth.obtenerUsuario().id)", null, false],
            ['Cambiar Contraseña', 'bi-key', '#cambiar-password', 'cambiarPassword()', null, false],
            ['Separador', null, null, null, null, true],
            ['Cerrar Sesión', 'bi-box-arrow-right', null, 'logout', 'text-danger', false],
        ];
        foreach ($items as $i => list($nombre, $icono, $url, $accion, $clase, $separador)) {
            $this->insertar('cfg_navegacion_items', ['tipo' => 'usuario', 'nombre' => $nombre, 'icono' => $icono,
                'url' => $url, 'accion' => $accion, 'clase' => $clase, 'es_separador' => $separador, 'orden' => $i + 1]);
        }
    }

    public function rol($codigo, $nombre, $descripcion, $superAdmin) {
        return $this->buscar('cfg_roles', ['codigo' => $codigo])
            ?? $this->insertar('cfg_roles', ['codigo' => $codigo, 'nombre' => $nombre,
                'descripcion' => $descripcion, 'es_super_admin' => $superAdmin]);
    }

    /** El rol si ya está en el tenant, con sus permisos como "modulo.accion"; null si no está. */
    public function rolActual($codigo) {
        $id = $this->buscar('cfg_roles', ['codigo' => $codigo]);
        if (!$id) return null;
        $stmt = $this->db->prepare('SELECT activo FROM cfg_roles WHERE id = ?');
        $stmt->execute([$id]);
        $activo = $stmt->fetchColumn();
        $stmt = $this->db->prepare("SELECT modulo || '.' || accion FROM cfg_rol_permisos WHERE rol_id = ? AND tenant_id = ?");
        $stmt->execute([$id, $this->tenant]);
        return ['activo' => $activo, 'permisos' => $stmt->fetchAll(PDO::FETCH_COLUMN)];
    }

    public function permisos($rolId, array $permisos) {
        foreach ($permisos as $modulo => $acciones) {
            foreach ($acciones as $accion) {
                $fila = ['rol_id' => $rolId, 'modulo' => $modulo, 'accion' => $accion];
                $this->buscar('cfg_rol_permisos', $fila) ?? $this->insertar('cfg_rol_permisos', $fila);
            }
        }
    }

    public function usuario(array $u, $hash, $rolId) {
        $stmt = $this->db->prepare(SQLQueries::usuarios()['crear']);
        $stmt->execute(['tenant_id' => $this->tenant, 'username' => $u['username'], 'password_hash' => $hash,
            'nombre' => $u['nombre'], 'apellido' => $u['apellido'], 'email' => $u['email'],
            'telefono' => $u['telefono'] ?? null, 'rol_id' => $rolId, 'activo' => 'true']);
    }

    /** 'no' (no existe), 'generico' (usa los SP genéricos) o 'manual' (consultas en SQLQueries.php). */
    public function estadoModulo($codigo) {
        $id = $this->buscar('cfg_modulos', ['codigo' => $codigo]);
        if (!$id) return 'no';
        $stmt = $this->db->prepare('SELECT sp IS NOT NULL FROM cfg_modulos WHERE id = ?');
        $stmt->execute([$id]);
        return $stmt->fetchColumn() ? 'generico' : 'manual';
    }

    private function actualizar($tabla, $id, $columna, $valor) {
        $this->db->prepare("UPDATE $tabla SET $columna = ? WHERE id = ?")->execute([$valor, $id]);
    }

    /** Inserta la fila, o si ya está solo la pone en el orden del archivo. */
    private function insertarUOrdenar($tabla, array $clave, array $fila, $orden) {
        $id = $this->buscar($tabla, $clave);
        if ($id) {
            $this->actualizar($tabla, $id, 'orden', $orden);
        } else {
            $this->insertar($tabla, $clave + $fila + ['orden' => $orden]);
        }
    }

    private function filaModulo($codigo, array $m, $orden, $conFormulario = true) {
        return $this->insertar('cfg_modulos', ['codigo' => $codigo, 'singular' => $m['singular'],
            'plural' => $m['plural'], 'icono' => $m['icono'] ?? 'bi bi-table', 'genero' => $m['genero'] ?? 'M',
            'descripcion' => $m['descripcion'] ?? '', 'tab_id' => str_replace('_', '-', $codigo),
            'table_id' => 'tabla' . str_replace('_', '', ucwords($codigo, '_')),
            'tiene_formulario' => $conFormulario, 'orden' => $orden, 'sort_field' => 'id', 'sort_order' => 'desc']);
    }

    private function campos($moduloId, array $campos, $codigo = null) {
        foreach ($campos as $i => $c) {
            if (!$c['formulario']) continue;
            $tipo = $c['tipo'];
            $opciones = null;
            if ($tipo === 'hijos') {
                $tipo = 'relation-1n';
                $opciones = ['tabla' => "{$codigo}_{$c['nombre']}", 'campoFK' => "{$codigo}_id",
                    'moduloHijo' => "{$codigo}_{$c['nombre']}"];
            } elseif (isset($c['modulo'])) {
                $opciones = ['modulo' => $c['modulo'], 'campoId' => $c['clave'] ?? 'id', 'campoNombre' => $c['mostrar'] ?? 'nombre'] + (isset($c['clave']) ? ['llave' => true] : []);
                if ($tipo === 'varios') {
                    $tipo = 'relation-mm';
                    $opciones += ['nombreSingular' => $c['singular'] ?? $c['etiqueta'], 'nombrePlural' => $c['etiqueta']];
                }
            } elseif (isset($c['opciones'])) {
                // "Texto" o {"value": "...", "text": "..."}
                $opciones = array_map(function ($o) { return is_array($o) ? $o : ['value' => $o, 'text' => $o]; }, $c['opciones']);
            }
            $validaciones = array_intersect_key($c, array_flip(['min', 'max', 'step', 'accept', 'maxSize', 'maxLength']));
            if ($tipo === 'number' && !isset($validaciones['step'])) $validaciones['step'] = 'any';
            $defecto = $c['defecto'] ?? null;
            $this->insertarUOrdenar('cfg_modulo_columnas_formulario', ['modulo_id' => $moduloId, 'nombre' => $c['nombre']], [
                'label' => $c['etiqueta'], 'tipo' => $tipo, 'requerido' => (bool)$c['requerido'],
                'placeholder' => $c['ayuda'] ?? null,
                'valor_defecto' => is_bool($defecto) ? ($defecto ? 'true' : 'false') : $defecto,
                'opciones' => $opciones === null ? null : json_encode($opciones, JSON_UNESCAPED_UNICODE),
                'validaciones' => $validaciones ? json_encode($validaciones) : null,
                'ancho_columnas' => $c['ancho'], 'fila_nueva' => (bool)($c['filaNueva'] ?? false)], $i + 1);
        }
    }

    /** Lista de un módulo: [campo, título, ancho, alineación, se puede ordenar] */
    private function columnas($moduloId, array $columnas) {
        foreach ($columnas as $i => list($campo, $titulo, $ancho, $alineacion, $ordenable)) {
            $this->insertarUOrdenar('cfg_modulo_columnas_tabla', ['modulo_id' => $moduloId, 'field' => $campo], [
                'title' => $titulo, 'sortable' => $ordenable, 'width' => $ancho, 'align' => $alineacion], $i + 1);
        }
    }

    private function botones($moduloId) {
        foreach (BOTONES as $i => $boton) {
            $this->insertar('cfg_modulo_acciones', ['modulo_id' => $moduloId, 'boton_id' => $boton, 'orden' => $i + 1]);
        }
    }

    /** Crea el módulo o le agrega lo que falte. */
    public function modulo($codigo, array $m, $orden) {
        $id = $this->buscar('cfg_modulos', ['codigo' => $codigo]);
        if (!$id) {
            $id = $this->filaModulo($codigo, $m, $orden);
            $this->botones($id);
        }
        $this->actualizar('cfg_modulos', $id, 'sp', json_encode((object)($m['sp'] ?? [])));
        $this->campos($id, $m['campos'], $codigo);
        // El estado se muestra en el formulario, pero se cambia con sus botones
        foreach ($m['campos'] as $c) {
            $campo = $c['tipo'] === 'select' && isset($c['opciones']) ? $this->buscar('cfg_modulo_columnas_formulario', ['modulo_id' => $id, 'nombre' => $c['nombre']]) : null;
            if (!$campo) continue;
            if ($c['nombre'] === ($m['estados']['campo'] ?? null)) $this->actualizar('cfg_modulo_columnas_formulario', $campo, 'tipo', 'solo_lectura');
            else $this->db->prepare("UPDATE cfg_modulo_columnas_formulario SET tipo = 'select' WHERE id = ? AND tipo = 'solo_lectura'")->execute([$campo]); // otro tipo es el que se eligió en el diseño
        }

        $columnas = isset($m['llave']) ? [] : [['id', 'ID', 80, 'center', true]];
        foreach ($m['campos'] as $c) {
            if (!$c['lista']) continue;
            $campo = $c['tipo'] === 'select' && isset($c['modulo']) ? columnaMostrada($c) : $c['nombre'];
            $columnas[] = [$campo, $c['etiqueta'], null, $c['tipo'] === 'number' ? 'right' : 'left', true];
        }
        $columnas[] = ['operate', 'Acciones', 120, 'center', false];
        $this->columnas($id, $columnas);

        foreach ($m['campos'] as $c) {
            $tabla = "{$codigo}_{$c['nombre']}";
            if ($c['tipo'] === 'hijos') {
                $hijoId = $this->buscar('cfg_modulos', ['codigo' => $tabla])
                    ?? $this->filaModulo($tabla, ['singular' => $c['singular'] ?? $c['etiqueta'], 'plural' => $c['etiqueta']], 900);
                $this->actualizar('cfg_modulos', $hijoId, 'sp', '{}');
                $this->campos($hijoId, $c['campos']);
                $relacion = $this->buscar('cfg_modulo_relaciones_1n', ['modulo_padre' => $codigo, 'campo_formulario' => $c['nombre']])
                    ?? $this->insertar('cfg_modulo_relaciones_1n', ['modulo_padre' => $codigo, 'campo_formulario' => $c['nombre'],
                        'tabla_hija' => $tabla, 'campo_fk' => "{$codigo}_id", 'order_by' => 'id']);
                $visibles = array_filter($c['campos'], function ($ch) { return $ch['formulario']; });
                $this->actualizar('cfg_modulo_relaciones_1n', $relacion, 'campos_seleccion',
                    '{' . implode(',', array_merge(['id'], array_column($visibles, 'nombre'))) . '}');
            } elseif ($c['tipo'] === 'varios') {
                $this->buscar('cfg_modulo_relaciones_mm', ['modulo_id' => $id, 'campo_formulario' => $c['nombre']])
                    ?? $this->insertar('cfg_modulo_relaciones_mm', ['modulo_id' => $id, 'campo_formulario' => $c['nombre'],
                        'tabla_intermedia' => $tabla, 'columna_principal' => "{$codigo}_id", 'columna_relacionada' => 'relacionado_id',
                        'modulo_relacionado' => $c['modulo'], 'label' => $c['etiqueta']]);
            }
        }
    }

    public function modulosDeUsuarios() {
        $datos = [
            ['nombre' => 'nombre', 'etiqueta' => 'Nombre', 'requerido' => true],
            ['nombre' => 'apellido', 'etiqueta' => 'Apellido', 'requerido' => true],
            ['nombre' => 'email', 'etiqueta' => 'Correo', 'tipo' => 'email', 'requerido' => true],
            ['nombre' => 'telefono', 'etiqueta' => 'Teléfono', 'tipo' => 'tel'],
        ];
        $id = $this->filaModulo('usuarios', ['singular' => 'Usuario', 'plural' => 'Usuarios', 'icono' => 'bi bi-people'], 901);
        $this->campos($id, array_map('normalizarCampo', array_merge([
            ['nombre' => 'username', 'etiqueta' => 'Usuario', 'requerido' => true],
            ['nombre' => 'password', 'etiqueta' => 'Contraseña', 'tipo' => 'password', 'requerido' => true],
        ], $datos, [
            ['nombre' => 'rol', 'etiqueta' => 'Rol', 'tipo' => 'select', 'requerido' => true, 'opciones' => []],
            ['nombre' => 'activo', 'etiqueta' => 'Activo', 'tipo' => 'checkbox', 'defecto' => true],
        ])));
        $this->columnas($id, [['id', 'ID', 80, 'center', true], ['username', 'Usuario', null, 'left', true],
            ['nombre', 'Nombre', null, 'left', true], ['apellido', 'Apellido', null, 'left', true],
            ['email', 'Correo', null, 'left', true], ['rol_nombre', 'Rol', null, 'left', true],
            ['activo', 'Estado', 100, 'center', true], ['operate', 'Acciones', 120, 'center', false]]);
        $this->botones($id);

        $id = $this->filaModulo('perfil_usuario', ['singular' => 'Perfil', 'plural' => 'Perfil de Usuario',
            'icono' => 'bi bi-person-circle'], 902, false);
        $this->campos($id, array_map('normalizarCampo', $datos));
    }

    public function menu(array $menu) {
        foreach ($menu as $i => $g) {
            $grupo = $this->buscar('cfg_estructura_menu', ['nombre' => $g['nombre'], 'es_grupo' => 'true'])
                ?? $this->insertar('cfg_estructura_menu', ['codigo' => 'grupo_' . ($i + 1) . '_' . substr(md5($g['nombre']), 0, 6),
                    'nombre' => $g['nombre'], 'icono' => $g['icono'] ?? 'bi bi-folder', 'es_grupo' => true, 'orden' => $i + 1]);
            foreach ($g['modulos'] as $j => $codigo) {
                $modulo = $this->buscar('cfg_modulos', ['codigo' => $codigo]);
                if ($this->buscar('cfg_estructura_menu', ['modulo_id' => $modulo])) continue;
                $this->insertar('cfg_estructura_menu', ['codigo' => "menu_$codigo", 'nombre' => $codigo,
                    'es_grupo' => false, 'grupo_padre_id' => $grupo, 'modulo_id' => $modulo, 'orden' => $j + 1]);
            }
        }
    }
}

// ---------------------------------------------------------------------------
// Ejecución
// ---------------------------------------------------------------------------

/** Una base importada trabaja con su propio usuario (config/ImportarBase.php) */
function usuarioDeDatos() {
    return class_exists('AltaTenant', false) && AltaTenant::$usuario ? AltaTenant::$usuario : [DB_USER, DB_PASS];
}

function conectarA($base) {
    $db = new PDO(sprintf('pgsql:host=%s;port=%s;dbname=%s', DB_HOST, DB_PORT, $base), ...usuarioDeDatos());
    $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    return $db;
}

/**
 * Las filas cargadas antes a mano con id explícito dejaron contadores atrasados
 * (cfg_roles, por ejemplo) y el alta fallaba por id duplicado.
 */
function ponerSecuenciasAlDia(PDO $db) {
    foreach (['cfg_sistema', 'cfg_navegacion_items', 'cfg_roles', 'cfg_rol_permisos', 'usuarios', 'cfg_modulos',
        'cfg_modulo_columnas_formulario', 'cfg_modulo_columnas_tabla', 'cfg_modulo_acciones',
        'cfg_modulo_relaciones_1n', 'cfg_modulo_relaciones_mm', 'cfg_estructura_menu'] as $tabla) {
        $db->exec("SELECT setval(s.nombre, GREATEST(m.mayor, u.ultimo)) FROM
            (SELECT pg_get_serial_sequence('$tabla', 'id')::regclass AS nombre) s,
            (SELECT COALESCE(max(id), 1) AS mayor FROM $tabla) m,
            (SELECT last_value AS ultimo FROM {$tabla}_id_seq) u");
    }
}

/** Deja solo la estructura de una base importada */
function vaciar(PDO $datos) {
    $tablas = $datos->query("SELECT string_agg(format('%I.%I', schemaname, tablename), ', ') FROM pg_tables WHERE schemaname NOT IN ('pg_catalog', 'information_schema')")->fetchColumn();
    if ($tablas) $datos->exec("TRUNCATE $tablas RESTART IDENTITY CASCADE");
}

function pedirClave() {
    $clave = class_exists('AltaTenant', false) ? AltaTenant::$clave : getenv('CLAVE_ADMIN');
    if ($clave === false) {
        fwrite(STDERR, 'Clave del primer usuario (no se muestra): ');
        shell_exec('stty -echo 2>/dev/null');
        $clave = rtrim((string)fgets(STDIN), "\r\n");
        shell_exec('stty echo 2>/dev/null');
        fwrite(STDERR, "\n");
    }
    if (strlen($clave) < 8) {
        fallar(['La clave del primer usuario debe tener al menos 8 caracteres']);
    }
    return $clave;
}

$opciones = array_slice($argv, 2);
if (empty($argv[1]) || array_diff($opciones, ['--sql', '--aplicar', '--agregar'])
    || (in_array('--aplicar', $opciones) && in_array('--agregar', $opciones))) {
    fwrite(STDERR, "Uso: php crear_tenant.php definicion.json [--sql] [--aplicar | --agregar]\n");
    exit(2);
}
$agregar = in_array('--agregar', $opciones);
$escribir = $agregar || in_array('--aplicar', $opciones);

$config = ConfigDb::conectar();
$reservadas = $config->query("SELECT word FROM pg_get_keywords() WHERE catcode IN ('R', 'T')")->fetchAll(PDO::FETCH_COLUMN);
$def = leerDefinicion($argv[1], $reservadas);
$t = $def['tenant'];

$stmt = $config->prepare("SELECT s.tenant_id, (SELECT valor FROM cfg_sistema b WHERE b.tenant_id = s.tenant_id AND b.clave = 'tenant.data_db_name') AS base
    FROM cfg_sistema s WHERE s.clave = 'tenant.codigo' AND s.valor = ?");
$stmt->execute([$t['codigo']]);
$existente = $stmt->fetch(PDO::FETCH_ASSOC);
$stmt = $config->prepare('SELECT 1 FROM pg_database WHERE datname = ?');
$stmt->execute([$t['base']]);
$hayBase = (bool)$stmt->fetchColumn();
// Sin --aplicar ni --agregar solo se muestra el plan: el del alta, o el de lo que falta si ya existe
if (!$escribir && $existente) $agregar = true;

if ($agregar && !$existente) {
    fallar(["El tenant {$t['codigo']} no existe; para crearlo se usa --aplicar"]);
}
if ($agregar && $existente['base'] !== $t['base']) {
    fallar(["El tenant {$t['codigo']} usa la base '{$existente['base']}', no '{$t['base']}'"]);
}
if (!$agregar && $existente) {
    fallar(["El tenant {$t['codigo']} ya existe; para agregarle lo que falte se usa --agregar"]);
}
$origen = $def['origen'];
if ($agregar && $origen) fallar(["'origen' es solo para crear el tenant"]);
$directa = $origen && $origen['modo'] === 'directa';
$importada = $origen && $origen['modo'] === 'importada';
if ($directa && !$hayBase) fallar(["No existe la base de datos '{$t['base']}'"]);
if ($origen && !$directa) {
    $stmt->execute([$origen['base']]);
    if (!$stmt->fetchColumn()) fallar(["No existe la base de datos '{$origen['base']}'"]);
}
if (!$agregar && $hayBase && !$directa) {
    fallar(["Ya existe una base de datos llamada '{$t['base']}'; indicar otra en tenant.base"]);
}

$datos = $agregar ? conectarA($t['base']) : null;
$actual = $agregar ? new Configuracion($config, (int)$existente['tenant_id']) : null;
$columnasDe = function ($tabla) use ($datos) {
    if (!$datos) return [];
    $stmt = $datos->prepare("SELECT column_name FROM information_schema.columns WHERE table_schema = 'public' AND table_name = ?");
    $stmt->execute([$tabla]);
    return $stmt->fetchAll(PDO::FETCH_COLUMN);
};

echo ($agregar ? 'Agregar al' : 'Crear el') . " tenant {$t['codigo']} ({$t['nombre']}), base de datos {$t['base']}\n";
$sql = '';
$pendientes = [];
$nuevos = [];
foreach ($def['modulos'] as $codigo => $m) {
    $estado = $actual ? $actual->estadoModulo($codigo) : 'no';
    if ($estado === 'manual') {
        echo "  módulo $codigo: ya existe con SP escritos a mano, no se modifica\n";
        continue;
    }
    if ($estado === 'no' && $columnasDe($codigo)) {
        fallar(["modulos.$codigo: la base {$t['base']} ya tiene una tabla con ese nombre; elegir otro"]);
    }
    $pendientes[$codigo] = $m;
    $sqlDelModulo = $origen ? '' : sqlModulo($codigo, $m, $columnasDe);
    $sql .= $sqlDelModulo === '' ? '' : "$sqlDelModulo\n";
    if ($estado === 'no') {
        $nuevos[$codigo] = true;
        echo "  módulo $codigo: " . count($m['campos']) . " campos\n";
    } else {
        preg_match_all('/ADD COLUMN (\w+)|CREATE TABLE (\w+)/', $sqlDelModulo, $x);
        $nuevo = array_filter(array_merge($x[1], $x[2]));
        echo "  módulo $codigo: " . ($nuevo ? 'se agrega ' . implode(', ', $nuevo) : 'sin campos nuevos') . "\n";
    }
    foreach ($m['sp'] ?? [] as $accion => $sp) echo "    $accion usa el SP propio $sp\n";
    if (isset($m['calendario'])) echo "    con calendario por {$m['calendario']['fecha']}\n";
    if (isset($m['estados'])) echo "    cambios de estado: " . implode(', ', array_column($m['estados']['cambios'], 'codigo')) . '; sin modificar en: ' . (implode(', ', $m['estados']['bloqueados']) ?: 'ninguno') . "\n";
    if (isset($m['ficha'])) echo "    pestañas: " . implode(', ', array_merge(['Listado', 'Registro'], array_column($m['ficha']['pestanas'], 'nombre'))) . "\n";
}
if ($def['panel']) {
    echo '  panel: ' . count($def['panel']['indicadores'] ?? []) . ' indicadores, ' . count($def['panel']['graficos'] ?? []) . ' gráficos'
        . (isset($def['panel']['mapa']) ? ' y mapa' : '') . "\n";
}
if ($def['avisos']) echo '  avisos: ' . (implode(', ', array_column($def['avisos']['lista'], 'codigo')) ?: 'ninguno') . "\n";
if ($def['auditoria'] !== null) {
    echo '  auditoría: ' . (!$def['auditoria'] ? 'no' : (is_array($def['auditoria']) ? "sí, se guarda {$def['auditoria']['guardarDias']} días" : 'sí, sin borrar nada')) . "\n";
}
if ($def['api'] !== null) echo '  API para IA: ' . ($def['api'] ? 'sí' : 'no') . "\n";
foreach ($def['menu'] as $g) echo "  menú {$g['nombre']}: " . implode(', ', $g['modulos']) . "\n";
echo '  roles: ADMIN' . implode('', array_map(function ($r) { return ', ' . $r['codigo']; }, $def['roles'])) . "\n";
if (array_filter($pendientes, function ($m) { return conArchivos($m['ficha'] ?? null); }) && !is_dir(Archivos::CARPETA)) {
    $def['advertencias'][] = 'Falta la carpeta de los archivos: install -d -o www-data -g www-data -m 750 ' . Archivos::CARPETA;
}
$roles = [];
foreach ($def['roles'] as $r) {
    $previo = $actual ? $actual->rolActual($r['codigo']) : null;
    if ($previo && !$previo['activo']) {
        echo "  rol {$r['codigo']}: se eliminó en la pantalla Roles, no se vuelve a crear\n";
        continue;
    }
    $r['permisos'] = $r['permisos'] ?? [];
    if ($previo) {
        $delArchivo = [];
        foreach (array_diff_key($r['permisos'], $nuevos) as $modulo => $acciones) {
            foreach ($acciones as $accion) $delArchivo[] = "$modulo.$accion";
        }
        // Los módulos que el archivo no nombra, como los agregados con otro, no se comparan
        $dePantalla = array_filter($previo['permisos'], function ($p) use ($def) {
            $modulo = strstr($p, '.', true);
            return $modulo === 'usuarios' || isset($def['modulos'][$modulo]);
        });
        foreach (['solo en el archivo, no se aplica' => array_diff($delArchivo, $dePantalla),
            'solo en la pantalla Roles, se conserva' => array_diff($dePantalla, $delArchivo)] as $texto => $lista) {
            if ($lista) echo "  rol {$r['codigo']}, $texto: " . implode(', ', $lista) . "\n";
        }
        $r['permisos'] = array_intersect_key($r['permisos'], $nuevos);
    }
    $roles[] = $r;
}
foreach ($def['advertencias'] as $advertencia) echo "  ADVERTENCIA: $advertencia\n";

if (in_array('--sql', $opciones)) echo "\n$sql";
if (!$escribir) {
    echo "\nNo se escribió nada. Para hacerlo, repetir con " . ($agregar ? "--agregar" : "--aplicar") . ".\n";
    exit(0);
}

$hash = $agregar ? null : password_hash(pedirClave(), PASSWORD_DEFAULT);
$baseCreada = $baseRenombrada = false;
try {
    if (!$agregar) {
        if ($importada) {
            ImportarBase::renombrar($config, $origen['base'], $t['base']);
            $baseRenombrada = true;
            AltaTenant::$usuario[0] = $t['base'];
        } elseif (!$directa) {
            $config->exec("CREATE DATABASE {$t['base']}" . ($origen ? ' TEMPLATE template0' : ''));
            $baseCreada = true;
        }
        if ($origen && $origen['modo'] === 'copia') CopiaBase::copiar($origen['base'], $t['base'], $origen['datos']);
        $datos = conectarA($t['base']);
    }
    $datos->beginTransaction();
    if ($importada && !$origen['datos']) vaciar($datos);
    if ($directa) $datos->exec("SET LOCAL lock_timeout = '5s'"); // la usa otro sistema: no se lo deja esperando
    $datos->exec($sql . implode("\n", array_map('file_get_contents', array_merge($directa ? [SP_GENERICOS[0]] : SP_GENERICOS, $origen ? [SP_LLAVE] : []))) . "\n" . $def['sql'] . "\n" . sqlAuditoria($def['auditoria'], $pendientes) . sqlArchivos($pendientes) . ($origen ? '' : sqlEstados($pendientes)));
    if ($faltan = spFaltantes($datos, $pendientes)) {
        throw new Exception(implode("\n  - ", $faltan));
    }

    $config->beginTransaction();
    $config->exec('LOCK TABLE cfg_sistema IN SHARE ROW EXCLUSIVE MODE'); // dos altas a la vez no toman el mismo número
    if ($agregar) {
        $id = (int)$existente['tenant_id'];
    } else {
        $id = (int)$config->query('SELECT GREATEST((SELECT max(tenant_id) FROM cfg_sistema), (SELECT max(tenant_id) FROM cfg_modulos),
            (SELECT max(tenant_id) FROM cfg_roles), (SELECT max(tenant_id) FROM usuarios), 0) + 1')->fetchColumn();
    }
    ponerSecuenciasAlDia($config);
    $c = new Configuracion($config, $id);
    if (!$agregar) {
        $c->sistema($t, $origen);
        $c->menuDeUsuario();
        $c->modulosDeUsuarios();
        $c->usuario($def['usuario'], $hash, $c->rol('ADMIN', 'Administrador', 'Acceso total', true));
    }
    $posicion = array_flip(array_keys($def['modulos']));
    foreach ($pendientes as $codigo => $m) $c->modulo($codigo, $m, $posicion[$codigo] + 1);
    foreach ($roles as $r) {
        $c->permisos($c->rol($r['codigo'], $r['nombre'], $r['descripcion'] ?? null, false), $r['permisos']);
    }
    $c->menu($def['menu']);
    $c->panel($def['panel']);
    $c->avisos($def['avisos']);
    $c->auditoria($def['auditoria']);
    $c->api($def['api']);
    $c->porModulo('calendario', 'sistema.calendarios', $pendientes);
    $c->porModulo('estados', 'sistema.estados', $pendientes);
    $c->porModulo('llave', 'sistema.llaves', $pendientes);
    $c->porModulo('ficha', 'sistema.fichas', $pendientes, true); // sin esta clave, el tenant usa la ventana

    $datos->commit();
    $config->commit();
} catch (Throwable $e) {
    if ($config->inTransaction()) $config->rollBack();
    if ($datos && $datos->inTransaction()) $datos->rollBack();
    $datos = null;
    if ($baseRenombrada) ImportarBase::renombrar($config, $t['base'], $origen['base']); // para intentarlo de nuevo sin volver a subirla
    if ($baseCreada) $config->exec("DROP DATABASE {$t['base']}"); // la creó esta misma ejecución y quedó sin uso
    if (class_exists('AltaTenant', false)) throw $e; // la pantalla no muestra los errores de la base
    fallar([$e->getMessage()]);
}

echo "\nListo. Tenant número $id. Se abre con index.html?tenant={$t['codigo']}\n";
