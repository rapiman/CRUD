<?php
class SQLQueries {
    
    // ==========================================
    // GESTIÓN DE TENANT
    // ==========================================
    
    public static function tenant() {
        return [
            'obtener_por_codigo' => "SELECT sp_get_tenant_id(:tenant_code) as tenant_id",
            'obtener_config' => "SELECT sp_get_tenant_config(:tenant_id) as config",
        ];
    }
    
    // ==========================================
    // MÓDULOS PRINCIPALES
    // ==========================================
    
    public static function categorias() {
        return [
            'listar' => "SELECT * FROM sp_categorias_listar()",
			'crear_completo' => "SELECT * FROM sp_productos_crear_completo(
				:codigo_barras, :sku, :nombre, :descripcion, 
				:precio_compra, :precio_venta, :unidad_medida, 
				:tiene_iva, :activo, :icono, :imagen,
				:stock_inicial, :bodega_id, :stock_minimo, :stock_maximo
			)",
            'crear' => "SELECT sp_categorias_crear(:nombre, :descripcion, :categoria_padre_id, :activo) as id",
            'actualizar' => "SELECT sp_categorias_actualizar(:id, :nombre, :descripcion, :categoria_padre_id, :activo) as success",
            'eliminar' => "SELECT sp_categorias_eliminar(:id) as success"
        ];
    }
	public static function productos() {
		return [
			'listar' => "SELECT * FROM sp_productos_listar()",
			'crear' => "SELECT sp_productos_crear(:sku, :nombre, :descripcion, :precio_compra, :precio_venta, :unidad_medida, :tiene_iva, :activo, :icono, :imagen) as id",
			'crear_completo' => "SELECT * FROM sp_productos_crear_completo(
				:sku, :nombre, :descripcion, :precio_compra, :precio_venta, :unidad_medida, :tiene_iva, :activo, :icono, :imagen,
				:codigo_barra, :tipo_codigo, :cantidad_unidades, :es_principal,
				:stock_inicial, :bodega_id, :stock_minimo, :stock_maximo, :ubicacion
			)",
			'actualizar' => "SELECT sp_productos_actualizar(:id, :sku, :nombre, :descripcion, :precio_compra, :precio_venta, :unidad_medida, :tiene_iva, :activo, :icono, :imagen) as success",
			'eliminar' => "SELECT sp_productos_eliminar(:id) as success"
		];
	} 
    
    public static function usuarios() {
        return [
            'listar' => "SELECT * FROM sp_usuarios_listar(:tenant_id)",
            'nombres' => "SELECT id, trim(concat_ws(' ', nombre, apellido)) FROM usuarios WHERE tenant_id = :tenant_id",
            'crear' => "SELECT sp_usuarios_crear(:tenant_id, :username, :password_hash, :nombre, :apellido, :email, :telefono, :rol_id, :activo) as id",
            'actualizar' => "SELECT sp_usuarios_actualizar_admin(:id, :tenant_id, :username, :nombre, :apellido, :email, :telefono, :rol_id, :activo) as success",
            'eliminar' => "SELECT sp_usuarios_eliminar(:id, :tenant_id) as success",
            'roles' => "SELECT id, codigo, nombre, es_super_admin FROM cfg_roles WHERE tenant_id = :tenant_id AND activo = true ORDER BY nombre",
			'rol_id' => "SELECT sp_get_usuario_rol(:usuario_id, :tenant_id) AS rol_id",
            // cfg: Nuevo - Obtener username específico (reemplaza query en duro en usuarios.php)
            'obtener_username' => "SELECT sp_usuarios_obtener_username(:id, :tenant_id) as username"
        ];
    }
    
    public static function perfil_usuario() {
        return [
            'actualizar' => "SELECT sp_usuarios_actualizar(:id, :tenant_id, :username, :nombre, :apellido, :email, :telefono) as success"
        ];
    }
    
    // ==========================================
    // CÓDIGOS DE BARRA
    // cfg: Nuevo - Migrado desde codigos_barras.php
    // ==========================================
    
    public static function codigos_barras() {
        return [
            // cfg: Listar códigos de barra de un producto
            'listar' => "SELECT * FROM sp_codigos_barras_listar(:producto_id)"
        ];
    }

    public static function bodegas() {
        return [
            'listar' => "SELECT * FROM sp_bodegas_listar()",
            'crear' => "SELECT sp_bodegas_crear(:nombre, :codigo, :direccion, :es_principal, :activa) as id",
            'actualizar' => "SELECT sp_bodegas_actualizar(:id, :nombre, :codigo, :direccion, :es_principal, :activa) as success",
            'eliminar' => "SELECT sp_bodegas_eliminar(:id) as success"
        ];
    }

    public static function cajas() {
        return [
            'listar' => "SELECT * FROM sp_cajas_listar()",
            'crear' => "SELECT sp_cajas_crear(:nombre, :codigo, :bodega_id, :activa) as id",
            'actualizar' => "SELECT sp_cajas_actualizar(:id, :nombre, :codigo, :bodega_id, :activa) as success",
            'eliminar' => "SELECT sp_cajas_eliminar(:id) as success"
        ];
    }

    public static function estados() {
        return [
            'listar' => "SELECT * FROM sp_estados_listar()",
            'crear' => "SELECT sp_estados_crear(:modulo, :codigo, :nombre, :descripcion, :orden, :es_activo) as id",
            'actualizar' => "SELECT sp_estados_actualizar(:id, :modulo, :codigo, :nombre, :descripcion, :orden, :es_activo) as success",
            'eliminar' => "SELECT sp_estados_eliminar(:id) as success"
        ];
    }

    public static function tipos_documento() {
        return [
            'listar' => "SELECT * FROM sp_tipos_documento_listar()",
            'crear' => "SELECT sp_tipos_documento_crear(:codigo, :nombre, :descripcion, :requiere_cliente, :serie, :correlativo_actual, :activo) as id",
            'actualizar' => "SELECT sp_tipos_documento_actualizar(:id, :codigo, :nombre, :descripcion, :requiere_cliente, :serie, :activo) as success",
            'eliminar' => "SELECT sp_tipos_documento_eliminar(:id) as success"
        ];
    }

    public static function tipos_promocion() {
        return [
            'listar' => "SELECT * FROM sp_tipos_promocion_listar()",
            'crear' => "SELECT sp_tipos_promocion_crear(:codigo, :nombre, :descripcion, :formula, :activo) as id",
            'actualizar' => "SELECT sp_tipos_promocion_actualizar(:id, :codigo, :nombre, :descripcion, :formula, :activo) as success",
            'eliminar' => "SELECT sp_tipos_promocion_eliminar(:id) as success"
        ];
    }

    public static function metodos_pago() {
        return [
            'listar' => "SELECT * FROM sp_metodos_pago_listar()",
            'crear' => "SELECT sp_metodos_pago_crear(:codigo, :nombre, :descripcion, :requiere_referencia, :orden, :activo) as id",
            'actualizar' => "SELECT sp_metodos_pago_actualizar(:id, :codigo, :nombre, :descripcion, :requiere_referencia, :orden, :activo) as success",
            'eliminar' => "SELECT sp_metodos_pago_eliminar(:id) as success"
        ];
    }

    public static function proveedores() {
        return [
            'listar' => "SELECT * FROM sp_proveedores_listar()",
            'crear' => "SELECT sp_proveedores_crear(:nombre, :rut, :telefono, :email, :direccion, :activo) as id",
            'actualizar' => "SELECT sp_proveedores_actualizar(:id, :nombre, :rut, :telefono, :email, :direccion, :activo) as success",
            'eliminar' => "SELECT sp_proveedores_eliminar(:id) as success"
        ];
    }
    

    public static function turnos_caja() {
        return [
            'listar' => "SELECT * FROM sp_turnos_caja_listar()"
        ];
    }
    
    // ==========================================
    // CONFIGURACIÓN DEL SISTEMA
    // ==========================================
    
    public static function configuracion_sistema() {
        return [
            'obtener_completa' => "SELECT sp_cfg_obtener_completa(:tenant_id) as configuracion",
            'obtener_por_clave' => "SELECT sp_cfg_sistema_obtener_por_clave(:clave, :tenant_id) as valor",
            'actualizar' => "SELECT sp_cfg_sistema_actualizar(:clave, :valor, :tenant_id) as success"
        ];
    }
    
    public static function modulos_config() {
        return [
            'listar' => "SELECT * FROM sp_cfg_modulos_listar(:tenant_id)",
            'obtener_por_codigo' => "SELECT * FROM sp_cfg_modulos_obtener_por_codigo(:codigo, :tenant_id)",
            'sp' => "SELECT sp FROM cfg_modulos WHERE id = :modulo_id",
            'crear' => "SELECT sp_cfg_modulos_crear(:tenant_id, :codigo, :singular, :plural, :icono, :genero, :descripcion, :tab_id, :table_id, :tiene_formulario, :orden) as id",
            'actualizar' => "SELECT sp_cfg_modulos_actualizar(:id, :tenant_id, :codigo, :singular, :plural, :icono, :genero, :descripcion, :tab_id, :table_id, :tiene_formulario, :orden) as success",
            'eliminar' => "SELECT sp_cfg_modulos_eliminar(:id, :tenant_id) as success"
        ];
    }

    public static function modulo_columnas_formulario() {
        return [
            'listar_por_modulo' => "SELECT * FROM sp_cfg_modulo_columnas_formulario_listar(:modulo_id, :tenant_id)",
            'crear' => "SELECT sp_cfg_modulo_columnas_formulario_crear(:tenant_id, :modulo_id, :nombre, :label, :tipo, :requerido, :placeholder, :valor_defecto, :opciones, :validaciones, :orden) as id"
        ];
    }

    public static function modulo_columnas_tabla() {
        return [
            'listar_por_modulo' => "SELECT * FROM sp_cfg_modulo_columnas_tabla_listar(:modulo_id, :tenant_id)",
            'crear' => "SELECT sp_cfg_modulo_columnas_tabla_crear(:tenant_id, :modulo_id, :field, :title, :sortable, :width, :align, :orden) as id"
        ];
    }

    public static function modulo_acciones() {
        return [
            'listar_por_modulo' => "SELECT * FROM sp_cfg_modulo_acciones_listar(:modulo_id, :tenant_id)"
        ];
    }

    public static function estructura_menu() {
        return [
            'listar' => "SELECT * FROM sp_cfg_estructura_menu_listar(:tenant_id)"
        ];
    }

    public static function textos_sistema() {
        return [
            'listar_por_categoria' => "SELECT * FROM sp_cfg_textos_sistema_listar(:categoria, :idioma, :tenant_id)"
        ];
    }
	
    // ==========================================
    // RELACIONES MUCHOS A MUCHOS
    // ==========================================
    
    public static function relaciones_mm() {
        return [
            'procesar' => "SELECT sp_procesar_relacion_mm(:tabla_intermedia, :columna_principal, :columna_relacionada, :id_principal, :ids_relacionados) as success"
        ];
    }

    public static function modulo_relaciones_mm() {
        return [
            'listar_por_modulo' => "SELECT * FROM cfg_modulo_relaciones_mm WHERE modulo_id = :modulo_id AND activo = true"
        ];
    }
    
    // ==========================================
    // RELACIONES UNO A MUCHOS (1:N)
    // ==========================================
    
    public static function relaciones_1n() {
        return [
            'obtener_config' => "
                SELECT 
                    tabla_hija,
                    campo_fk,
                    campos_seleccion,
                    order_by
                FROM cfg_modulo_relaciones_1n
                WHERE tenant_id = :tenant_id
                AND modulo_padre = :modulo_padre
                AND campo_formulario = :campo_formulario
                AND activo = true
            "
        ];
    }
    
    // ==========================================
    // AUTENTICACIÓN
    // ==========================================

    public static function auth() {
        return [
            'login' => "SELECT * FROM sp_auth_login(:username, :tenant_id)",
            // herramientas/sql/sp_ingresos.sql
            'intento' => "SELECT sp_ingresos_intento(:tenant_id, :username, :ip) as espera",
            'intento_correcto' => "SELECT sp_ingresos_correcto(:tenant_id, :username, :ip)",
            'cambiar_password' => "SELECT sp_usuarios_cambiar_password(:id, :tenant_id, :password_hash) as success",
            // 2026-12-21: contraseña actual para exigirla al cambiarla
            'password_hash' => "SELECT sp_usuarios_obtener_password_hash(:id, :tenant_id) as password_hash",
            // 2026-12-21: recuperación de contraseña por correo
            'reset_solicitar' => "SELECT * FROM sp_password_reset_solicitar(:tenant_id, :identificador, :token_hash, :ip)",
            'reset_validar' => "SELECT * FROM sp_password_reset_validar(:token_hash, :tenant_id)",
            'reset_usar' => "SELECT sp_password_reset_usar(:token_hash, :tenant_id, :password_hash) as success"
        ];
    }

    // ==========================================
    // SESIONES (2026-12-21)
    // ==========================================

    public static function sesiones() {
        return [
            'crear' => "SELECT sp_sesiones_crear(:usuario_id, :tenant_id, :token_hash, :recordar, :ip, :user_agent) as id",
            'validar' => "SELECT * FROM sp_sesiones_validar(:token_hash, :tenant_id)",
            'cerrar' => "SELECT sp_sesiones_cerrar(:token_hash) as success",
            'cerrar_usuario' => "SELECT sp_sesiones_cerrar_usuario(:usuario_id, :tenant_id, :excepto_hash) as cerradas"
        ];
    }
    
    // ==========================================
    // EDICIÓN INLINE
    // ==========================================

    public static function filtros() {
        $visibles = "f.tenant_id = :tenant_id AND f.modulo = :modulo AND (f.compartido OR f.usuario_id = :usuario_id)";
        $columnas = "f.id, f.nombre, f.condiciones, f.vista, f.compartido, f.usuario_id IS NOT DISTINCT FROM :usuario_id AS mio";
        return [
            'tipos' => "SELECT column_name, data_type FROM information_schema.columns WHERE table_schema = 'public' AND table_name = :tabla",
            'listar' => "SELECT $columnas, i.filtro_id IS NOT NULL AS inicial FROM cfg_filtros f
                LEFT JOIN cfg_filtros_inicial i ON i.filtro_id = f.id AND i.usuario_id = :usuario_id
                WHERE $visibles ORDER BY f.compartido DESC, lower(f.nombre), f.id",
            'obtener' => "SELECT $columnas FROM cfg_filtros f WHERE $visibles AND f.id = :id",
            'usa_expresion' => "SELECT EXISTS (SELECT 1 FROM cfg_filtros f WHERE $visibles AND f.condiciones @> CAST(:condicion AS jsonb))",
            'crear' => "INSERT INTO cfg_filtros (tenant_id, modulo, usuario_id, nombre, condiciones, vista, compartido)
                VALUES (:tenant_id, :modulo, :usuario_id, :nombre, :condiciones, :vista, :compartido) RETURNING id",
            'actualizar' => "UPDATE cfg_filtros SET nombre = :nombre, condiciones = :condiciones, vista = :vista, compartido = :compartido,
                usuario_id = COALESCE(usuario_id, :usuario_id), updated_at = CURRENT_TIMESTAMP WHERE id = :id RETURNING id",
            'eliminar' => "DELETE FROM cfg_filtros WHERE id = :id",
            'poner_inicial' => "INSERT INTO cfg_filtros_inicial (usuario_id, modulo, filtro_id) VALUES (:usuario_id, :modulo, :id)
                ON CONFLICT (usuario_id, modulo) DO UPDATE SET filtro_id = EXCLUDED.filtro_id",
            'quitar_inicial' => "DELETE FROM cfg_filtros_inicial WHERE usuario_id = :usuario_id AND modulo = :modulo AND filtro_id = :id"
        ];
    }

    // Auditoría: definicion, quien, modulos y zona van a configuraciones_db; el resto, a la base del tenant
    public static function auditoria() {
        return [
            'definicion' => "SELECT COALESCE((SELECT valor FROM cfg_sistema d WHERE d.tenant_id = s.tenant_id AND d.clave = 'auditoria.definicion'), '{}')
                FROM cfg_sistema s WHERE s.tenant_id = :tenant_id AND s.clave = 'sistema.auditoria' AND s.valor = 'true'",
            'quien' => "SELECT u.username AS usuario, r.codigo AS rol FROM usuarios u LEFT JOIN cfg_roles r ON r.id = u.rol_id
                WHERE u.id = :usuario_id AND u.tenant_id = :tenant_id",
            'modulos' => "SELECT DISTINCT p.modulo FROM cfg_rol_permisos p JOIN usuarios u ON u.rol_id = p.rol_id
                WHERE u.id = :usuario_id AND u.tenant_id = :tenant_id AND p.tenant_id = :tenant_id AND u.activo AND p.accion = 'auditoria'",
            'zona' => "SELECT valor::json->>'zonaHoraria' FROM cfg_sistema WHERE tenant_id = :tenant_id AND clave = 'panel.definicion'",
            'contexto' => "SELECT sp_auditoria_contexto(?::jsonb)",
            'registrar' => "SELECT sp_auditoria_registrar(?, ?, ?, ?, ?::jsonb, ?::jsonb, ?::jsonb)",
            'listar' => "SELECT sp_auditoria_listar(?::text[], ?::jsonb, ?)",
            'limpiar' => "SELECT sp_auditoria_limpiar(?)"
        ];
    }

    /** Archivos adjuntos a los registros (config/Archivos.php). "fichas" va a la base de configuración; lo demás, a la del tenant. */
    public static function archivos() {
        return [
            'fichas' => "SELECT valor FROM cfg_sistema WHERE tenant_id = :tenant_id AND clave = 'sistema.fichas'",
            'listar' => "SELECT * FROM sis_archivos WHERE modulo = ? AND registro_id = ? AND eliminado IS NULL ORDER BY creado DESC, id DESC",
            'obtener' => "SELECT * FROM sis_archivos WHERE modulo = ? AND registro_id = ? AND id = ? AND eliminado IS NULL",
            'agregar' => "INSERT INTO sis_archivos (modulo, registro_id, nombre, tipo, tamano, codigo, usuario_id, usuario) VALUES (?, ?, ?, ?, ?, ?, ?, ?)",
            'eliminar' => "UPDATE sis_archivos SET eliminado = now() WHERE id = ? AND eliminado IS NULL",
            'vencidos' => "SELECT id, codigo FROM sis_archivos WHERE eliminado < now() - make_interval(days => ?)",
            'borrar' => "DELETE FROM sis_archivos WHERE id = ?"
        ];
    }

    public static function inline_update() {
        return [
            'ejecutar' => "SELECT sp_inline_update(:tabla, :id, :campo, :valor) as success"
        ];
    }
    
    public static function campos_editables() {
        return [
            'listar_por_modulo' => "
                SELECT 
                    field,
                    tipo_editor,
                    validacion_inline,
                    title
                FROM cfg_modulo_columnas_tabla
                WHERE modulo_id = :modulo_id 
                AND editable_inline = true 
                AND activo = true
                ORDER BY orden
            ",
            'validar_campo' => "
                SELECT EXISTS (
                    SELECT 1 
                    FROM cfg_modulo_columnas_tabla mct
                    INNER JOIN cfg_modulos m ON m.id = mct.modulo_id
                    WHERE m.tenant_id = :tenant_id
                    AND m.codigo = :modulo 
                    AND mct.field = :campo 
                    AND mct.editable_inline = true
                    AND mct.activo = true
                ) as es_editable
            "
        ];
    }
    
    public static function inline_config() {
        return [
            'obtener_configuracion' => "
                SELECT 
                    m.codigo as modulo,
                    json_agg(
                        json_build_object(
                            'field', mct.field,
                            'title', mct.title,
                            'tipo_editor', mct.tipo_editor,
                            'validacion', mct.validacion_inline
                        ) ORDER BY mct.orden
                    ) as campos_editables
                FROM cfg_modulos m
                INNER JOIN cfg_modulo_columnas_tabla mct ON mct.modulo_id = m.id
                WHERE mct.editable_inline = true 
                AND mct.activo = true
                AND m.activo = true
                GROUP BY m.codigo
            "
        ];
    }
    
    // ==========================================
    // ROLES Y PERMISOS
    // ==========================================
    
    public static function roles() {
        return [
            'listar' => "SELECT id, codigo, nombre, es_super_admin FROM cfg_roles WHERE tenant_id = :tenant_id AND activo ORDER BY es_super_admin IS TRUE DESC, nombre",
            'obtener' => "SELECT id, nombre, es_super_admin FROM cfg_roles WHERE id = :id AND tenant_id = :tenant_id AND activo",
            'por_codigo' => "SELECT id, activo FROM cfg_roles WHERE codigo = :codigo AND tenant_id = :tenant_id",
            'nombre_usado' => "SELECT 1 FROM cfg_roles WHERE tenant_id = :tenant_id AND activo AND lower(nombre) = lower(:nombre) AND id <> :id",
            'personas' => "SELECT username FROM usuarios WHERE rol_id = :id AND tenant_id = :tenant_id AND activo ORDER BY username",
            'permisos' => "SELECT modulo, accion FROM cfg_rol_permisos WHERE rol_id = :id AND tenant_id = :tenant_id",
            // Sin perfil_usuario ni las listas hijas de los módulos genéricos, que se guardan con su registro
            'modulos' => "SELECT m.codigo, m.plural AS nombre, g.nombre AS grupo FROM cfg_modulos m
                LEFT JOIN LATERAL (SELECT grupo_padre_id, orden FROM cfg_estructura_menu WHERE modulo_id = m.id AND tenant_id = m.tenant_id ORDER BY id LIMIT 1) e ON true
                LEFT JOIN cfg_estructura_menu g ON g.id = e.grupo_padre_id
                WHERE m.tenant_id = :tenant_id AND m.activo AND m.codigo <> 'perfil_usuario' AND NOT (m.sp IS NOT NULL AND EXISTS
                    (SELECT 1 FROM cfg_modulo_relaciones_1n r WHERE r.tenant_id = m.tenant_id AND r.tabla_hija = m.codigo))
                ORDER BY g.orden NULLS LAST, g.id, e.orden, m.orden, m.codigo",
            'bloquear' => "SELECT pg_advisory_xact_lock(hashtext('cfg_roles'), :tenant_id)",
            'crear' => "INSERT INTO cfg_roles (tenant_id, codigo, nombre) VALUES (:tenant_id, :codigo, :nombre) RETURNING id",
            'reactivar' => "UPDATE cfg_roles SET activo = true, nombre = :nombre WHERE id = :id AND tenant_id = :tenant_id RETURNING id",
            'renombrar' => "UPDATE cfg_roles SET nombre = :nombre WHERE id = :id AND tenant_id = :tenant_id",
            'desactivar' => "UPDATE cfg_roles SET activo = false WHERE id = :id AND tenant_id = :tenant_id",
            'dar' => "INSERT INTO cfg_rol_permisos (tenant_id, rol_id, modulo, accion) VALUES (:tenant_id, :id, :modulo, :accion)",
            'quitar' => "DELETE FROM cfg_rol_permisos WHERE tenant_id = :tenant_id AND rol_id = :id AND modulo = :modulo AND accion = :accion",
            'quitar_todos' => "DELETE FROM cfg_rol_permisos WHERE tenant_id = :tenant_id AND rol_id = :id"
        ];
    }
    
    // Panel de inicio (config/Panel.php). Los sp_panel_* están en la base de cada tenant.
    public static function panel() {
        return [
            'definicion' => "SELECT valor FROM cfg_sistema WHERE clave = 'panel.definicion' AND tenant_id = :tenant_id AND activo = true",
            'rol' => "SELECT r.codigo FROM usuarios u JOIN cfg_roles r ON r.id = u.rol_id WHERE u.id = :usuario_id AND u.tenant_id = :tenant_id",
            'calcular' => "SELECT sp_panel_calcular(?::jsonb)",
            'mapa' => "SELECT sp_panel_mapa(?::jsonb)",
            'ids' => "SELECT sp_panel_ids(?::jsonb)"
        ];
    }

    // Avisos (config/Avisos.php). Los sp_avisos_* están en la base de cada tenant.
    public static function avisos() {
        return [
            'definicion' => "SELECT valor FROM cfg_sistema WHERE clave = 'avisos.definicion' AND tenant_id = :tenant_id AND activo = true",
            'tenants' => "SELECT c.valor FROM cfg_sistema c JOIN cfg_sistema a ON a.tenant_id = c.tenant_id AND a.clave = 'sistema.avisos'
                JOIN cfg_sistema t ON t.tenant_id = c.tenant_id AND t.clave = 'tenant.activo' AND t.valor = 'true'
                WHERE c.clave = 'tenant.codigo' AND a.valor = 'true' AND a.activo = true ORDER BY c.tenant_id",
            'usuarios' => "SELECT u.id, u.email, r.codigo AS rol FROM usuarios u JOIN cfg_roles r ON r.id = u.rol_id
                WHERE u.tenant_id = :tenant_id AND u.activo = true AND r.activo = true ORDER BY u.id",
            'revisar' => "SELECT sp_avisos_revisar(?::jsonb, ?::date, ?::boolean)",
            'encolar' => "SELECT sp_avisos_encolar(?, ?, ?, ?, ?)",
            'pendientes' => "SELECT * FROM sp_avisos_pendientes()",
            'resultado' => "SELECT sp_avisos_resultado(?, ?)",
            'limpiar' => "SELECT sp_avisos_limpiar()",
            'campana' => "SELECT sp_avisos_campana(?::jsonb, ?)",
            'ids' => "SELECT sp_avisos_ids(?)",
            'visto' => "SELECT sp_avisos_visto(?, ?)",
            'registro' => "SELECT sp_crud_listar(?, ?::jsonb, ?)"
        ];
    }

    public static function permisos() {
        return [
            'verificar' => "SELECT sp_verificar_permiso(:rol_id, :tenant_id, :modulo, :accion) as tiene_permiso",
            'obtener_usuario' => "SELECT sp_obtener_permisos_usuario(:usuario_id, :tenant_id) as permisos",
            'obtener_rol' => "SELECT * FROM sp_obtener_permisos_rol(:rol_id, :tenant_id)",
            'asignar' => "SELECT sp_cfg_rol_asignar_permiso(:tenant_id, :rol_id, :modulo, :accion) as id",
            'revocar' => "SELECT sp_cfg_rol_revocar_permiso(:tenant_id, :rol_id, :modulo, :accion) as success",
            'sincronizar' => "SELECT sp_cfg_rol_sincronizar_permisos(:tenant_id, :rol_id, :permisos) as success",
            // cfg: Nuevo - Verificar si usuario es super admin (reemplaza query en duro en Permisos.php)
            'verificar_super_admin' => "SELECT sp_verificar_super_admin(:usuario_id, :tenant_id) as es_super_admin"
        ];
    }

	public static function ventas() {
		return [
		
			'listar' => "SELECT * FROM sp_ventas_listar()",
			'obtener' => "SELECT * FROM sp_ventas_obtener(:id)",
			'crear' => "SELECT * FROM sp_ventas_crear(
				:tipo_documento_id, :turno_caja_id, :usuario_id, :bodega_id,
				:cliente_nombre, :cliente_rut, :cliente_direccion, :observaciones,
				:detalles::json, :pagos::json
			)",
			'anular' => "SELECT sp_ventas_anular(:id, :motivo) as success"
		];
	}

	// =====================================================
	// MÓDULO: INVENTARIO
	// =====================================================
	public static function inventario() {
		return [
			'listar' => "SELECT * FROM sp_inventario_listar()",
			'obtener' => "SELECT * FROM sp_inventario_obtener(:producto_id, :bodega_id)",
			'obtener_por_producto' => "SELECT * FROM sp_inventario_obtener_por_producto(:producto_id)",
			'crear_o_actualizar' => "SELECT * FROM sp_inventario_crear_o_actualizar(:producto_id, :bodega_id, :stock_actual, :stock_minimo, :stock_maximo, :ubicacion)",
			'actualizar_stock' => "SELECT * FROM sp_inventario_actualizar_stock(:id, :stock_actual, :motivo)",
			'eliminar' => "SELECT * FROM sp_inventario_eliminar(:id)",
			'productos_bajo_stock' => "SELECT * FROM sp_inventario_productos_bajo_stock(:bodega_id)"
		];
	}

}
?>
