<?php
/**
 * Diseño de la pantalla de un módulo (config/Diseno.php), para todos o para un rol. Solo para super administradores.
 *   GET    ?modulo=ventas                                 pantallas de todos y de cada rol, y lo que no se puede elegir
 *   POST   {modulo, rol, campos, columnas, pestanas}      vista previa: cómo quedaría el módulo, sin guardar
 *   PUT    {modulo, rol, version, campos, columnas, pestanas}  guarda. "rol" es el id, o null para todos
 *   PATCH  {modulo, accion, ...}                          cambia los campos de la tabla (config/Campos.php), solo en bases propias o módulos con los SP genéricos:
 *            agregar {nombre, tipo, relacion | lista: {nombre, filas}, pestana, enListado}, usos {clave}, eliminar {clave}, tipo {clave, tipo, opciones},
 *            valores {clave} y a_lista {clave, relacion | lista} pasa un campo a lista de otro módulo, codigo {activo, numerar} para verse como "código - nombre",
 *            reglas {clave, ayuda, defecto, unico, min, max, minLength, maxLength, pattern} y encabezado {titulo, resumen} para el registro abierto
 *            tipo "calculado" {formula, formato, decimales} lo calcula la base con otros campos (config/Formula.php) y se cambia con formula {clave, formula, formato, decimales}
 *            tipo "varios" (relacion | lista) marca varios registros y "filas" {singular, columnas} es una tabla propia. Con {filas: clave de ese campo} las acciones
 *            agregar, usos, eliminar, tipo, valores, a_lista y reglas son para sus columnas, y también columna {clave, nombre, obligatorio | paso}
 *          o sus pestañas (config/Pestanas.php): pestana_agregar {nombre, otro, por}, pestana_crear {nombre, singular, genero, icono} con un módulo nuevo
 *            que depende de este (solo en bases propias), pestana_quitar {clave}, pestana_mover {clave, pestana} pasa un campo
 *          deshacer {id} vuelve atrás el último de esos cambios (config/Deshacer.php)
 *   DELETE ?modulo=ventas&rol=14&version=3                vuelve al original; sin rol, el de todos y los nombres
 * "version" es la que se abrió: si otra persona guardó después, se rechaza.
 */
ini_set('display_errors', '0');
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
require_once '../config/TenantConnectionManager.php';
require_once '../config/Permisos.php';
require_once '../config/Auditoria.php';
require_once '../config/Diseno.php';
require_once '../config/Deshacer.php';
require_once '../config/ConConsultas.php';

$responder = function ($codigo, array $cuerpo) {
    http_response_code($codigo);
    echo json_encode($cuerpo, JSON_UNESCAPED_UNICODE);
    exit;
};
$fallar = function ($codigo, $mensaje) use ($responder) { $responder($codigo, ['success' => false, 'message' => $mensaje]); };

$tenant = $_SERVER['HTTP_X_TENANT_CODE'] ?? '';
$metodo = $_SERVER['REQUEST_METHOD'];
if (!in_array($metodo, ['GET', 'POST', 'PUT', 'PATCH', 'DELETE'], true)) $fallar(405, 'Método no permitido');
if ($tenant === '') $fallar(400, 'Falta el código del tenant');

try {
    $tm = new TenantConnectionManager();
    $tm->initializeTenant($tenant);
    $db = $tm->getConfigConnection();
    $tenantId = $tm->getTenantId();
    $usuario = Sesion::requerir($db, $tenantId)['usuario_id'];
    if (!(new Permisos())->esSuperAdmin($usuario, $tenantId)) $fallar(403, 'Solo un administrador puede diseñar las pantallas');

    $entrada = in_array($metodo, ['GET', 'DELETE'], true) ? $_GET : json_decode(file_get_contents('php://input'), true);
    if (!is_array($entrada)) $fallar(400, 'Datos no válidos');
    $codigo = is_string($entrada['modulo'] ?? null) ? $entrada['modulo'] : '';
    $stmt = $db->prepare(SQLQueries::diseno()['modulos']);
    $stmt->execute(['tenant_id' => $tenantId]);
    $sp = $stmt->fetchAll(PDO::FETCH_KEY_PAIR)[$codigo] ?? null;
    $sistema = Diseno::sinDiseno($db, $tenantId);
    $modulo = $sistema['modulos'][$codigo] ?? null;
    if ($sp === null || !$modulo) $fallar(404, 'La pantalla de este módulo no se puede diseñar');
    $modulo = Diseno::conPosibles($codigo, $sistema);

    $stmt = $db->prepare(SQLQueries::diseno()['roles']);
    $stmt->execute(['tenant_id' => $tenantId, 'modulo' => $codigo]);
    $roles = array_column($stmt->fetchAll(PDO::FETCH_ASSOC), null, 'id');

    // Lo que condiciona el diseño: estados, calendario, módulos que muestran a este por un campo y si guarda con un SP propio
    $delTenant = function ($clave) use ($sistema, $codigo) { return json_decode($sistema['sistema'][$clave] ?? '', true)[$codigo] ?? []; };
    $propios = json_decode($sp, true) ?: [];
    $contexto = ['propio' => isset($propios['crear']) || isset($propios['actualizar']), 'estado' => $delTenant('estados')['campo'] ?? null,
        'fecha' => $delTenant('calendarios')['fecha'] ?? null, 'nombres' => [], 'sinLeer' => $sp === '' ? ConConsultas::sinLeer($tm->getDataConnection(), $codigo) : []];
    foreach ($sistema['modulos'] as $otro) {
        foreach ($otro['columnasFormulario'] ?? [] as $c) {
            if (($c['options']['modulo'] ?? null) === $codigo) $contexto['nombres'] += [$c['options']['campoNombre'] ?? 'nombre' => $otro['plural']] + (isset($c['options']['mostrar']) ? ['codigo' => $otro['plural']] : []);
        }
    }
    $impedidos = function ($rol) use (&$modulo, $contexto, $roles) {
        return Diseno::impedidos($modulo, $contexto + ['crea' => $rol === null || $roles[$rol]['crea']]);
    };

    $rol = $entrada['rol'] ?? null;
    if ($rol === '') $rol = null;
    if ($rol !== null) {
        $rol = filter_var($rol, FILTER_VALIDATE_INT);
        if (!isset($roles[$rol])) $fallar(404, 'Ese rol ya no existe');
    }

    $enviar = function (array $d, array $mas = []) use (&$modulo, &$sistema, $sp, $roles, $impedidos, $responder, $db, $tm, $codigo, $tenantId, $usuario) {
        $propia = Campos::permitido($sistema, $sp);
        $suyos = $propia ? new Campos($db, $tm->getDataConnection(), $tenantId, $codigo, $sistema) : null;
        $mas += ['deshacer' => (new Deshacer($db, $tenantId, $codigo))->ultimo(), 'codigo' => $suyos ? $suyos->estadoCodigo() : null, 'unicos' => $suyos ? array_keys($suyos->unicos()) : []];
        $mas['hijas'] = [];
        foreach ($modulo['columnasFormulario'] as $c) if ($c['type'] === 'relation-1n') $mas['hijas'][$c['options']['moduloHijo']] = $sistema['modulos'][$c['options']['moduloHijo']];
        $mas['hijas'] = (object)$mas['hijas'];
        $lista = function (array $p) { return ['campos' => array_values($p['campos']), 'columnas' => array_values($p['columnas']), 'pestanas' => array_values($p['pestanas'])]; };
        $trabas = function ($rol) use (&$modulo, $impedidos) { $i = $impedidos($rol); return ['impedidos' => (object)$i, 'pestanasImpedidas' => (object)Diseno::pestanasImpedidas($modulo, $i)]; };
        $pantallas = ['todos' => $lista(Diseno::pantalla($modulo, $d, null)) + ['propio' => !empty($d['todos']) || !empty($d['nombres']) || !empty($d['nombresPestanas'])] + $trabas(null)];
        foreach ($roles as $id => $r) $pantallas[$id] = $lista(Diseno::pantalla($modulo, $d, $id)) + ['propio' => !empty($d['roles'][$id])] + $trabas($id);
        $stmt = $db->prepare(SQLQueries::usuarios()['rol_id']);
        $stmt->execute(['usuario_id' => $usuario, 'tenant_id' => $tenantId]);
        $responder(200, ['success' => true, 'data' => $mas + ['propia' => $propia, 'creaModulos' => Campos::permitido($sistema), 'fichas' => $sistema['sistema']['fichas'] ?? null, 'version' => $d['version'] ?? 0, 'pantallas' => $pantallas,
            'roles' => array_map(function ($r) { return ['id' => $r['id'], 'nombre' => $r['nombre']]; }, array_values($roles)),
            'original' => $modulo, 'vigente' => Diseno::paraNavegador(Diseno::aplicar($modulo, $d, (int)$stmt->fetchColumn()))]]);
    };

    if ($metodo === 'GET') $enviar(Diseno::guardados($db, $tenantId)[$codigo] ?? []);
    if ($metodo === 'POST') {
        $d = Diseno::con($modulo, Diseno::guardados($db, $tenantId)[$codigo] ?? [], $rol, Diseno::revisar($entrada, $modulo, $impedidos($rol)));
        $responder(200, ['success' => true, 'data' => Diseno::paraNavegador(Diseno::aplicar($modulo, $d, $rol))]);
    }

    if ($metodo === 'PATCH') {
        $accion = $entrada['accion'] ?? null;
        $clave = $entrada['clave'] ?? null;
        $dePestanas = in_array($accion, ['pestana_agregar', 'pestana_quitar', 'pestana_mover'], true);
        if (!$dePestanas && $accion !== 'deshacer' && !Campos::permitido($sistema, $accion === 'pestana_crear' ? '' : $sp)) $fallar(403, 'La base de datos de este tenant es de otro sistema: sus campos no se cambian desde aquí');
        $datos = $tm->getDataConnection();
        $db->beginTransaction();
        Diseno::bloquear($db, $tenantId);
        $sistema = Diseno::sinDiseno($db, $tenantId); // lo que haya cambiado mientras se esperaba
        $deshacer = new Deshacer($db, $tenantId, $codigo);
        if ($accion === 'deshacer') {
            $datos->beginTransaction();
            $objetivo = $deshacer->deQuien($entrada['id'] ?? '');
            $padre = $objetivo === $codigo ? null : $codigo;
            if ($padre !== null && !isset($sistema['modulos'][$objetivo])) $fallar(422, 'No se puede deshacer porque esa tabla ya no existe');
            $campos = Campos::permitido($sistema, $sp) ? new Campos($db, $datos, $tenantId, $objetivo, $sistema, $padre) : null;
            if ($campos) $campos->reservar();
            $hecho = (new Deshacer($db, $tenantId, $objetivo, $padre))->ejecutar($datos, $entrada['id'] ?? null, $sistema);
            if ($padre !== null) {
                $campos->alinearFilas();
                $hecho = ['clave' => substr($objetivo, strlen($codigo) + 1), 'columna' => $hecho['clave'] ?? null] + $hecho;
            }
            $datos->commit();
            $db->commit();
            $sistema = Diseno::sinDiseno($db, $tenantId);
            $modulo = Diseno::conPosibles($codigo, $sistema);
            Auditoria::registrar($db, $datos, $tenantId, $usuario, ['accion' => 'modificar', 'modulo' => 'diseno', 'registro' => $modulo['plural'] . ', deshacer',
                'antes' => ['Cambio' => $hecho['descripcion']], 'despues' => ['Cambio' => 'Deshecho']]);
            $enviar(Diseno::guardados($db, $tenantId)[$codigo] ?? [], $hecho + ['menu' => $sistema['estructuraMenu'], 'mostrar' => in_array($codigo, json_decode($sistema['sistema']['codigos'] ?? '', true) ?: [], true) ? Diseno::CON_CODIGO : null]);
        }
        if ($dePestanas || $accion === 'pestana_crear') {
            $describir = function (array $m) {
                $salida = [];
                foreach ($m['pestanas'] as $p) $salida["Pestaña {$p['clave']}"] = $p['modulo'] !== null ? "registros de {$p['modulo']}" : ($p['campos'] === null ? 'del sistema' : 'campos: ' . implode(', ', $p['campos']));
                return $salida;
            };
            $antes = $describir($sistema['modulos'][$codigo]);
            $foto = $deshacer->foto($sistema);
            $pestanas = new Pestanas($db, $tenantId, $codigo, $sistema);
            $extra = [];
            if ($accion === 'pestana_agregar') $clave = $pestanas->agregar($entrada);
            elseif ($accion === 'pestana_quitar') $pestanas->quitar($clave);
            elseif ($accion === 'pestana_mover') $pestanas->mover($clave, $entrada['pestana'] ?? null);
            else {
                $datos->beginTransaction();
                list($clave, $nuevo) = $pestanas->crearDependiente($datos, $entrada);
                $datos->commit(); // si después fallara la configuración, sobra una tabla que no se ve
            }
            $sistema = Diseno::sinDiseno($db, $tenantId);
            $deQue = $accion === 'pestana_mover' ? array_column($sistema['modulos'][$codigo]['columnasFormulario'], 'label', 'name')[$clave] : $clave;
            $deshacer->guardar($usuario, $accion, ['pestana_agregar' => "Agregar la pestaña $deQue", 'pestana_crear' => "Agregar la pestaña $deQue, con un módulo nuevo", 'pestana_quitar' => "Quitar la pestaña $deQue",
                'pestana_mover' => "Pasar $deQue a otra pestaña"][$accion], $foto, $sistema, null, $clave, isset($nuevo) ? ['modulo' => $nuevo] : ['pestana' => $clave]);
            $db->commit();
            $modulo = Diseno::conPosibles($codigo, $sistema);
            if (isset($nuevo)) {
                $extra = ['menu' => $sistema['estructuraMenu'], 'lista' => ['codigo' => $nuevo, 'modulo' => Diseno::paraNavegador(Diseno::aplicar($sistema['modulos'][$nuevo], Diseno::guardados($db, $tenantId)[$nuevo], null))]];
                Auditoria::registrar($db, $datos, $tenantId, $usuario, ['accion' => 'crear', 'modulo' => 'diseno', 'registro' => $sistema['modulos'][$nuevo]['plural'] . ', módulo',
                    'antes' => [], 'despues' => ['Módulo' => $sistema['modulos'][$nuevo]['plural'], 'Depende de' => $modulo['plural']]]);
            }
            $despues = $describir($modulo);
            Auditoria::registrar($db, $datos, $tenantId, $usuario, ['accion' => 'modificar', 'modulo' => 'diseno', 'registro' => $modulo['plural'] . ', pestañas',
                'antes' => array_diff_assoc($antes, $despues), 'despues' => array_diff_assoc($despues, $antes)]);
            $enviar(Diseno::guardados($db, $tenantId)[$codigo] ?? [], $extra + ($accion === 'pestana_mover' ? ['clave' => $clave] : ['pestana' => $accion === 'pestana_quitar' ? null : $clave]));
        }
        // Las columnas de una tabla de filas son los campos de esa tabla
        $filas = $entrada['filas'] ?? null;
        $objetivo = $codigo;
        if ($filas !== null) {
            $deFilas = array_column($sistema['modulos'][$codigo]['columnasFormulario'], null, 'name')[is_string($filas) ? $filas : ''] ?? null;
            $objetivo = $deFilas['options']['moduloHijo'] ?? null;
            if (($deFilas['type'] ?? null) !== 'relation-1n' || $objetivo !== "{$codigo}_$filas" || !isset($sistema['modulos'][$objetivo])) $fallar(404, 'Esa tabla ya no existe. Hay que abrir el diseño de nuevo');
            if (!in_array($accion, ['agregar', 'usos', 'eliminar', 'tipo', 'valores', 'a_lista', 'reglas', 'columna', 'formula'], true)) $fallar(400, 'Acción no válida');
            $deshacer = new Deshacer($db, $tenantId, $objetivo, $codigo);
        } elseif ($accion === 'columna') $fallar(400, 'Acción no válida');
        $campos = new Campos($db, $datos, $tenantId, $objetivo, $sistema, $filas === null ? null : $codigo);
        if ($accion === 'usos') $responder(200, ['success' => true, 'data' => ['usos' => $campos->usos($clave)]]);
        if ($accion === 'valores') $responder(200, ['success' => true, 'data' => ['valores' => $campos->valores($clave)]]);
        $describir = function (array $c) use ($filas) {
            $lista = is_array($c['options'] ?? null) ? array_column($c['options'], 'text') : [];
            $reglas = array_diff_key((array)($c['validations'] ?? []), ['step' => 0]) + (($c['default'] ?? '') !== '' ? ['valor inicial' => $c['default']] : []);
            return "\"{$c['label']}\", " . (isset($c['options']['formula']) ? "calculado: {$c['options']['formula']}" : $c['type']) . ($reglas ? ' (' . implode(', ', array_map(function ($k, $v) { return "$k $v"; }, array_keys($reglas), $reglas)) . ')' : '') . ($lista ? ': ' . implode(', ', $lista) : '') . (!empty($c['options']['modulo']) ? " de {$c['options']['modulo']}" : '') . ($filas !== null && !empty($c['required']) ? ', obligatoria' : '');
        };
        $datos->beginTransaction();
        $campos->reservar();
        $previo = $masDeshacer = [];
        $foto = $deshacer->foto($sistema, $datos, $clave);
        $vieja = $clave;
        if ($accion === 'agregar') $clave = $campos->agregar($entrada);
        elseif ($accion === 'eliminar') $previo = $campos->eliminar($clave);
        elseif ($accion === 'tipo') $previo = $campos->cambiarTipo($clave, $entrada['tipo'] ?? null, $entrada['opciones'] ?? null);
        elseif ($accion === 'formula') $previo = $campos->cambiarFormula($clave, $entrada);
        elseif ($accion === 'a_lista') list($previo, $clave) = $campos->aLista($clave, $entrada);
        elseif ($accion === 'codigo') {
            $activo = ($entrada['activo'] ?? null) === true;
            if ($activo) $masDeshacer = ['creo' => $campos->conCodigo(($entrada['numerar'] ?? null) === true)];
            else $campos->sinCodigo();
            $clave = null;
        } elseif ($accion === 'reglas') {
            $previo = array_column($sistema['modulos'][$objetivo]['columnasFormulario'], null, 'name')[(string)$clave] ?? [];
            $masDeshacer = ['unico' => isset($campos->unicos()[$clave])];
            $malos = $campos->reglas($clave, $entrada);
        } elseif ($accion === 'columna') {
            $previo = array_column($sistema['modulos'][$objetivo]['columnasFormulario'], null, 'name')[(string)$clave] ?? [];
            $malos = $campos->columna($clave, $entrada);
        } elseif ($accion === 'encabezado') {
            $campos->encabezado($entrada['titulo'] ?? null, $entrada['resumen'] ?? null);
            $clave = null;
        } else $fallar(400, 'Acción no válida');
        if ($filas !== null) $campos->alinearFilas();
        $sistema = Diseno::sinDiseno($db, $tenantId);
        $modulo = Diseno::conPosibles($codigo, $sistema);
        $quedo = array_column($filas === null ? $modulo['columnasFormulario'] : $sistema['modulos'][$objetivo]['columnasFormulario'], null, 'name')[(string)$clave] ?? null;
        if ($quedo && isset($entrada['lista'])) $masDeshacer = ['lista' => $quedo['options']['modulo']];
        $deQue = ($previo['label'] ?? $quedo['label'] ?? '') . ($filas !== null ? ", de {$deFilas['label']}" : '');
        if ($accion === 'eliminar' && in_array($previo['type'], Campos::EN_TABLA, true)) $deshacer->olvidar(); // su tabla ya no está
        else $deshacer->guardar($usuario, $accion === 'codigo' && !$activo ? 'sin_codigo' : $accion, ['agregar' => "Agregar el campo $deQue", 'eliminar' => "Eliminar el campo $deQue", 'tipo' => "Cambiar el tipo de $deQue",
            'a_lista' => "Pasar $deQue a lista de otro módulo", 'codigo' => empty($activo) ? 'Mostrar los registros sin su código' : 'Mostrar los registros con su código',
            'reglas' => "Cambiar las reglas de $deQue", 'columna' => "Cambiar la columna $deQue", 'formula' => "Cambiar la fórmula de $deQue", 'encabezado' => 'Cambiar el encabezado del registro'][$accion], $foto, $sistema, $datos, $clave, $masDeshacer);
        $datos->commit(); // si después fallara la configuración, sobra una columna que no se ve; al revés, faltaría una que se pide
        $db->commit();
        $extra = $accion === 'codigo' ? ['mostrar' => $activo ? Diseno::CON_CODIGO : null] : ($accion === 'a_lista' && $filas === null ? ['antes' => $vieja] : []);
        if ($accion === 'encabezado') $extra = ['pestana' => 'Registro'];
        if (!empty($malos)) $extra = $accion === 'columna' ? ['aviso' => $malos === 1 ? 'Una fila que ya estaba no tiene ese dato y se conserva como está' : "$malos filas que ya estaban no tienen ese dato y se conservan como están"] : ['aviso' => ($malos === 1 ? 'Un registro que ya estaba no cumple y se conserva' : "$malos registros que ya estaban no cumplen y se conservan") . ' como está' . ($malos === 1 ? '' : 'n')];
        if (in_array($accion, ['agregar', 'a_lista'], true) && !empty($quedo['options']['modulo'])) {
            $lista = $quedo['options']['modulo'];
            $stmt = $db->prepare(SQLQueries::campos()['sin_lista']);
            $stmt->execute(['tenant_id' => $tenantId, 'origen' => $codigo, 'codigo' => $lista]);
            $extra += ['sinLista' => $stmt->fetchAll(PDO::FETCH_COLUMN), 'lista' => ['codigo' => $lista, 'modulo' => $sistema['modulos'][$lista]]];
        }
        $deFicha = function ($f) { return $f ? ['Encabezado' => implode(', ', array_merge([$f['titulo'] ?? ''], $f['resumen'] ?? []))] : []; };
        $anotar = $accion === 'encabezado' ? [$deFicha($foto['ficha']), $deFicha(json_decode($sistema['sistema']['fichas'], true)[$codigo])] : ($accion === 'codigo' ? [['En otros módulos' => $activo ? 'por su nombre' : 'con su código'], ['En otros módulos' => $activo ? 'con su código' : 'por su nombre']]
            : [$previo ? [$vieja => $describir($previo)] : [], $quedo ? [$clave => $describir($quedo)] : []]);
        Auditoria::registrar($db, $datos, $tenantId, $usuario, ['accion' => 'modificar', 'modulo' => 'diseno', 'registro' => $modulo['plural'] . ($filas === null ? ', campos' : ", {$deFilas['label']}"), 'antes' => $anotar[0], 'despues' => $anotar[1]]);
        $enviar(Diseno::guardados($db, $tenantId)[$codigo] ?? [], ($filas !== null ? ['clave' => $filas, 'columna' => $quedo ? $clave : null] : ['clave' => $quedo ? $clave : null]) + $extra);
    }

    $nueva = $metodo === 'PUT' ? Diseno::revisar($entrada, $modulo, $impedidos($rol)) : null;
    $db->beginTransaction();
    Diseno::bloquear($db, $tenantId);
    $disenos = Diseno::guardados($db, $tenantId);
    $antes = $d = $disenos[$codigo] ?? [];
    if (filter_var($entrada['version'] ?? null, FILTER_VALIDATE_INT) !== ($d['version'] ?? 0)) {
        $fallar(409, 'Otra persona cambió el diseño de este módulo. Hay que abrirlo de nuevo para no perder sus cambios');
    }
    if ($nueva) $d = Diseno::con($modulo, $d, $rol, $nueva);
    elseif ($rol === null) $d = ['roles' => $d['roles'] ?? []];
    else unset($d['roles'][$rol]);
    $d['version'] = ($antes['version'] ?? 0) + 1;
    $disenos[$codigo] = $d;
    Diseno::escribir($db, $tenantId, $disenos);
    $db->commit();

    list($previo, $actual) = Diseno::resumen(Diseno::pantalla($modulo, $antes, $rol), Diseno::pantalla($modulo, $d, $rol));
    if ($previo || $actual) {
        Auditoria::registrar($db, $tm->getDataConnection(), $tenantId, $usuario, ['accion' => 'modificar', 'modulo' => 'diseno',
            'registro' => $modulo['plural'] . ', ' . ($rol === null ? 'todos los roles' : $roles[$rol]['nombre']), 'antes' => $previo, 'despues' => $actual]);
    }
    $enviar($d);
} catch (InvalidArgumentException $e) {
    $fallar(400, $e->getMessage());
} catch (Throwable $e) {
    error_log('api/diseno.php: ' . $e->getMessage());
    if ($e->getCode() === '55P03') $fallar(409, 'El módulo está ocupado en este momento. No se cambió nada; hay que intentarlo de nuevo');
    if (in_array($e->getCode(), ['2BP01', '0A000', '42883', '42804'], true)) $fallar(409, 'Otro objeto de la base de datos usa este campo. No se cambió nada');
    $fallar(500, 'No se pudo completar la operación con el diseño');
}
