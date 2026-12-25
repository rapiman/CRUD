<?php
require_once __DIR__ . '/SQLQueries.php';

/**
 * Estados con aprobación de un módulo. Se definen en "estados" del módulo, en el JSON del tenant, y quedan en cfg_sistema (sistema.estados).
 * Cada cambio es un permiso más del módulo, con su código como acción: se marca en la pantalla Roles.
 * El bloqueo y los cambios posibles los hace cumplir la base (herramientas/sql/sp_estados.sql), venga de donde venga la modificación.
 */
class Estados {
    /** [módulo => {campo, inicial, estados, bloqueados, cambios}] del tenant. */
    public static function definiciones(PDO $config, $tenantId) {
        $stmt = $config->prepare(SQLQueries::estados_con_aprobacion()['definiciones']);
        $stmt->execute(['tenant_id' => $tenantId]);
        return json_decode((string)$stmt->fetchColumn(), true) ?: [];
    }

    /** Estado actual, o null si el registro no existe. $modulo debe venir de definiciones(). */
    public static function actual(PDO $datos, $modulo, array $def, $id) {
        $stmt = $datos->prepare(sprintf('SELECT "%s"::text FROM "%s" WHERE id = ?', $def['campo'], $modulo));
        $stmt->execute([$id]);
        $estado = $stmt->fetchColumn();
        return $estado === false ? null : $estado;
    }

    /** Movimientos del registro, del más nuevo al más antiguo. */
    public static function historial(PDO $datos, $modulo, $id) {
        $stmt = $datos->prepare(SQLQueries::estados_con_aprobacion()['historial']);
        $stmt->execute([$modulo, $id]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /** Lanza PDOException P0001, con el motivo para la persona, si el cambio no corresponde. Antes hay que informar quién es (Auditoria::contexto). */
    public static function cambiar(PDO $datos, $modulo, array $def, $id, array $cambio, $comentario, $ultimo) {
        $datos->beginTransaction();
        try {
            $stmt = $datos->prepare(SQLQueries::estados_con_aprobacion()['cambiar']);
            $stmt->execute([$modulo, $id, json_encode(['campo' => $def['campo']] + $cambio, JSON_UNESCAPED_UNICODE), $comentario, $ultimo]);
            $estado = $stmt->fetchColumn();
            $datos->commit();
            return $estado;
        } catch (Throwable $e) {
            if ($datos->inTransaction()) $datos->rollBack();
            throw $e;
        }
    }
}
