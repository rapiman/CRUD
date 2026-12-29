<?php
require_once __DIR__ . '/SQLQueries.php';
require_once __DIR__ . '/Sesion.php';

/**
 * Auditoría del tenant (tabla sis_auditoria de su base, herramientas/sql/sp_auditoria.sql). Se activa con "auditoria" en el JSON.
 * Los cambios de los módulos los anota un trigger; aquí se le informa quién los hace, y se anota lo que no pasa por él:
 * usuarios, inicios de sesión y exportaciones.
 */
class Auditoria {
    const FUERA_DE_LA_API = ['usuarios', 'perfil_usuario', 'roles', 'acceso_ia']; // lo que un token no ve ni cambia
    const CAMPOS_USUARIO = ['username', 'nombre', 'apellido', 'email', 'telefono', 'rol', 'activo'];

    /** Lo configurado en el JSON, o null si el tenant no la usa. */
    public static function definicion(PDO $config, $tenantId) {
        $stmt = $config->prepare(SQLQueries::auditoria()['definicion']);
        $stmt->execute(['tenant_id' => $tenantId]);
        $valor = $stmt->fetchColumn();
        return $valor === false ? null : (json_decode($valor, true) ?: []);
    }

    /** Informa a la base quién hace los cambios de esta petición, también para los estados. Devuelve la definición, o null si no se usa. */
    public static function contexto(PDO $config, PDO $datos, $tenantId, $usuarioId, $origen = 'pantalla') {
        $definicion = self::definicion($config, $tenantId);
        $stmt = $config->prepare(SQLQueries::auditoria()['quien']);
        $stmt->execute(['usuario_id' => $usuarioId, 'tenant_id' => $tenantId]);
        $quien = $stmt->fetch(PDO::FETCH_ASSOC) ?: ['usuario' => '(desconocido)', 'rol' => null];
        $datos->prepare(SQLQueries::auditoria()['contexto'])->execute([
            json_encode($quien + ['usuario_id' => (int)$usuarioId, 'origen' => Sesion::esDeToken() ? 'API' : $origen, 'ip' => Sesion::ip()], JSON_UNESCAPED_UNICODE)]);
        return $definicion;
    }

    /**
     * Anota algo que no pasa por un trigger. Un error aquí queda en el registro del servidor y no impide la acción,
     * que ya ocurrió en la otra base.
     * $evento: accion y, si corresponde, modulo, registro_id, registro, antes, despues y detalle.
     */
    public static function registrar(PDO $config, PDO $datos, $tenantId, $usuarioId, array $evento) {
        try {
            $definicion = self::contexto($config, $datos, $tenantId, $usuarioId);
            if ($definicion === null) return;
            self::anotar($datos, $evento);
            // Lo que ya cumplió el tiempo de guardado se borra al iniciar sesión alguien
            if ($evento['accion'] === 'iniciar_sesion' && isset($definicion['guardarDias'])) {
                $datos->prepare(SQLQueries::auditoria()['limpiar'])->execute([$definicion['guardarDias']]);
            }
        } catch (Throwable $e) {
            error_log('Auditoría: ' . $e->getMessage());
        }
    }

    /** Anota con el contexto ya informado y sin atrapar el error: sirve dentro de una transacción, para que se guarde todo o nada. */
    public static function anotar(PDO $datos, array $evento) {
        $json = function ($clave) use ($evento) { return json_encode((object)($evento[$clave] ?? []), JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE); };
        $datos->prepare(SQLQueries::auditoria()['registrar'])->execute([$evento['accion'], $evento['modulo'] ?? null,
            $evento['registro_id'] ?? null, $evento['registro'] ?? null, $json('antes'), $json('despues'),
            isset($evento['detalle']) ? $json('detalle') : null]);
    }

    /** Lo que se guarda de un usuario; la contraseña nunca. */
    public static function datosUsuario($usuario) {
        return array_intersect_key($usuario ?: [], array_flip(self::CAMPOS_USUARIO));
    }

    /** Módulos cuya auditoría puede ver la persona; null = todo, incluidos los inicios de sesión. Un token de la API no ve la de usuarios, roles, tokens ni inicios. */
    public static function modulosPermitidos(PDO $config, $tenantId, $usuarioId) {
        $deToken = Sesion::esDeToken();
        if ((new Permisos())->esSuperAdmin($usuarioId, $tenantId)) {
            if (!$deToken) return null;
            $stmt = $config->prepare(SQLQueries::api_tokens()['modulos']);
            $stmt->execute(['tenant_id' => $tenantId]);
            return array_values(array_diff(array_merge($stmt->fetchAll(PDO::FETCH_COLUMN), ['diseno']), self::FUERA_DE_LA_API));
        }
        $stmt = $config->prepare(SQLQueries::auditoria()['modulos']);
        $stmt->execute(['usuario_id' => $usuarioId, 'tenant_id' => $tenantId]);
        $modulos = $stmt->fetchAll(PDO::FETCH_COLUMN);
        return $deToken ? array_values(array_diff($modulos, self::FUERA_DE_LA_API)) : $modulos;
    }

    /** Nombres de los registros de otros módulos que aparecen en las filas: ['duenos' => [5 => 'Ana']] */
    public static function nombres(PDO $datos, array $filas, array $modulos) {
        $ids = $claveDe = [];
        $reunir = function ($modulo, array $valores) use (&$reunir, &$ids, &$claveDe, $modulos) {
            foreach ($modulos[$modulo]['columnasFormulario'] ?? [] as $c) {
                $valor = $valores[$c['name']] ?? null;
                if ($valor === null) continue;
                if ($c['type'] === 'relation-1n') {
                    foreach ((array)$valor as $hija) $reunir($c['options']['moduloHijo'], (array)$hija);
                } elseif (!empty($c['options']['modulo'])) {
                    $clave = $c['options']['modulo'] . '.' . ($c['options']['mostrar'] ?? $c['options']['campoNombre'] ?? 'nombre');
                    if (!empty($c['options']['llave'])) $claveDe[$clave] = $c['options']['campoId'];
                    foreach ((array)$valor as $id) $ids[$clave][isset($claveDe[$clave]) ? (string)$id : (int)$id] = true;
                }
            }
        };
        foreach ($filas as $f) {
            $reunir($f['modulo'], $f['antes']);
            $reunir($f['modulo'], $f['despues']);
        }
        $nombres = [];
        foreach ($ids as $clave => $lista) {
            list($tabla, $campo) = explode('.', $clave); // salen de la configuración, no de la petición
            if (isset($claveDe[$clave])) {
                $stmt = $datos->prepare(sprintf('SELECT "%1$s"::text, "%2$s"::text FROM "%3$s" WHERE "%1$s"::text IN (SELECT jsonb_array_elements_text(?::jsonb))', $claveDe[$clave], $campo, $tabla));
                $stmt->execute([json_encode(array_map('strval', array_keys($lista)), JSON_UNESCAPED_UNICODE)]);
                $nombres[$tabla] = ($nombres[$tabla] ?? []) + $stmt->fetchAll(PDO::FETCH_KEY_PAIR);
                continue;
            }
            $stmt = $datos->prepare(sprintf('SELECT id, "%s"::text FROM "%s" WHERE id = ANY (?::integer[])', $campo, $tabla));
            $stmt->execute(['{' . implode(',', array_keys($lista)) . '}']);
            $nombres[$tabla] = ($nombres[$tabla] ?? []) + $stmt->fetchAll(PDO::FETCH_KEY_PAIR);
        }
        return $nombres;
    }
}
