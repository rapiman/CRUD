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
            // Sin las identidades de los tokens de la API, que se manejan en api/tokens.php
            'listar' => "SELECT * FROM sp_usuarios_listar(:tenant_id) WHERE id NOT IN (SELECT u.id FROM usuarios u WHERE u.tenant_id = :tenant_id AND u.password_hash = '!api')",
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
            'contexto' => "SELECT set_config('crud.contexto', ?, false)", // también lo usan los estados, sin auditoría
            'registrar' => "SELECT sp_auditoria_registrar(?, ?, ?, ?, ?::jsonb, ?::jsonb, ?::jsonb)",
            'listar' => "SELECT sp_auditoria_listar(?::text[], ?::jsonb, ?)",
            'limpiar' => "SELECT sp_auditoria_limpiar(?)"
        ];
    }

    /** Superadmin (config/Superadmin.php). Las tablas están en herramientas/sql/superadmin.sql. */
    public static function superadmin() {
        $tenants = "SELECT c.tenant_id AS id, c.valor AS codigo, max(o.valor) FILTER (WHERE o.clave = 'branding.nombre') AS nombre, max(o.valor) FILTER (WHERE o.clave = 'branding.nombreCorto') AS nombre_corto,
                max(o.valor) FILTER (WHERE o.clave = 'tenant.data_db_name') AS base, max(o.valor) FILTER (WHERE o.clave = 'tenant.activo') AS activo
                FROM cfg_sistema c JOIN cfg_sistema o ON o.tenant_id = c.tenant_id WHERE c.clave = 'tenant.codigo'";
        // Los que tienen un rol de administrador, sin las identidades de los tokens de la API
        $admins = "FROM usuarios u JOIN cfg_roles r ON r.id = u.rol_id AND r.tenant_id = u.tenant_id WHERE r.es_super_admin AND u.password_hash <> '!api'";
        return [
            'por_nombre' => "SELECT id, username, password_hash, activo FROM cfg_superadmins WHERE lower(username) = lower(:username)",
            'crear' => "INSERT INTO cfg_superadmins (username, password_hash) VALUES (:username, :hash)",
            'cambiar_clave' => "UPDATE cfg_superadmins SET password_hash = :hash WHERE id = :id",
            'abrir' => "INSERT INTO cfg_superadmin_sesiones (token_hash, superadmin_id, ip) VALUES (:hash, :id, :ip)",
            'validar' => "UPDATE cfg_superadmin_sesiones s SET expira = now() + interval '2 hours' FROM cfg_superadmins a
                WHERE s.token_hash = :hash AND s.expira > now() AND a.id = s.superadmin_id AND a.activo RETURNING a.id, a.username, a.password_hash",
            'cerrar' => "DELETE FROM cfg_superadmin_sesiones WHERE token_hash = :hash OR expira < now()",
            'cerrar_todas' => "DELETE FROM cfg_superadmin_sesiones WHERE superadmin_id = :id AND token_hash <> :excepto",
            'token_validar' => "UPDATE cfg_superadmin_tokens t SET ultimo_uso = now(), ultima_ip = :ip FROM cfg_superadmins a
                WHERE t.token_hash = :hash AND t.anulado IS NULL AND t.expira > now() AND a.id = t.superadmin_id AND a.activo RETURNING a.id, a.username, t.nombre AS token, t.expira",
            'tokens' => "SELECT id, nombre, creado, expira, anulado, ultimo_uso, ultima_ip, expira <= now() AS vencido FROM cfg_superadmin_tokens
                WHERE superadmin_id = :id ORDER BY anulado IS NOT NULL, id DESC",
            'token_crear' => "INSERT INTO cfg_superadmin_tokens (superadmin_id, nombre, token_hash, expira) VALUES (:id, :nombre, :hash, now() + make_interval(days => :dias)) RETURNING expira",
            'token_anular' => "UPDATE cfg_superadmin_tokens SET anulado = now() WHERE id = :token AND superadmin_id = :id AND anulado IS NULL RETURNING nombre",
            'tokens_anular' => "UPDATE cfg_superadmin_tokens SET anulado = now() WHERE superadmin_id = :id AND anulado IS NULL",
            'anotar' => "INSERT INTO cfg_superadmin_registro (superadmin, accion, tenant, detalle, ip) VALUES (:superadmin, :accion, :tenant, CAST(:detalle AS jsonb), :ip)",
            'tenants' => "$tenants GROUP BY c.tenant_id, c.valor ORDER BY c.tenant_id",
            'tenant' => "$tenants AND c.valor = :codigo GROUP BY c.tenant_id, c.valor",
            'poner_clave' => "UPDATE cfg_sistema SET valor = :valor WHERE tenant_id = :tenant_id AND clave = :clave",
            'admins' => "SELECT u.id, u.tenant_id, u.username, u.nombre, u.apellido, u.email, u.telefono, u.activo, (SELECT max(s.creada) FROM sesiones s WHERE s.usuario_id = u.id) AS ingreso
                $admins ORDER BY u.activo DESC, u.username",
            'admin' => "SELECT u.username, u.nombre, u.apellido, u.email, u.telefono, u.activo, u.rol_id, r.codigo AS rol $admins AND u.id = :id AND u.tenant_id = :tenant_id",
            'rol_admin' => "SELECT id FROM cfg_roles WHERE tenant_id = :tenant_id AND es_super_admin AND activo ORDER BY codigo <> 'ADMIN', id LIMIT 1"
        ];
    }

    /** Tokens de la API para IA (api/v1.php y api/tokens.php). La tabla está en herramientas/sql/api_tokens.sql. */
    public static function api_tokens() {
        return [
            'activa' => "SELECT 1 FROM cfg_sistema WHERE tenant_id = :tenant_id AND clave = 'sistema.api' AND valor = 'true'",
            'validar' => "UPDATE cfg_api_tokens t SET ultimo_uso = now(), ultima_ip = :ip
                FROM usuarios u JOIN cfg_roles r ON r.id = u.rol_id AND r.tenant_id = u.tenant_id
                JOIN cfg_sistema a ON a.tenant_id = u.tenant_id AND a.clave = 'sistema.api' AND a.valor = 'true'
                JOIN cfg_sistema c ON c.tenant_id = u.tenant_id AND c.clave = 'tenant.codigo'
                WHERE t.token_hash = :token_hash AND t.anulado IS NULL AND t.expira > now()
                AND u.id = t.usuario_id AND u.tenant_id = t.tenant_id AND u.activo AND r.activo AND u.password_hash = '!api'
                RETURNING t.expira, u.id AS usuario_id, u.username, u.tenant_id, c.valor AS tenant, r.nombre AS rol, r.es_super_admin IS TRUE AS es_super_admin",
            'listar' => "SELECT t.id, u.username AS nombre, r.nombre AS rol, t.creado, t.creado_por, t.expira, t.anulado, t.anulado_por, t.ultimo_uso, t.ultima_ip, t.expira <= now() AS vencido
                FROM cfg_api_tokens t JOIN usuarios u ON u.id = t.usuario_id JOIN cfg_roles r ON r.id = u.rol_id
                WHERE t.tenant_id = :tenant_id ORDER BY t.anulado IS NOT NULL, t.id DESC",
            'obtener' => "SELECT t.usuario_id, t.anulado, u.username AS nombre, r.nombre AS rol FROM cfg_api_tokens t JOIN usuarios u ON u.id = t.usuario_id
                JOIN cfg_roles r ON r.id = u.rol_id WHERE t.id = :id AND t.tenant_id = :tenant_id FOR UPDATE OF t",
            'rol' => "SELECT nombre FROM cfg_roles WHERE id = :id AND tenant_id = :tenant_id AND activo",
            'bloquear' => "SELECT pg_advisory_xact_lock(hashtext('cfg_api_tokens'), :tenant_id)",
            'identidad' => "SELECT id, activo, password_hash = '!api' AS de_token,
                EXISTS (SELECT 1 FROM cfg_api_tokens t WHERE t.usuario_id = usuarios.id AND t.anulado IS NULL AND t.expira > now()) AS vigente FROM usuarios WHERE tenant_id = :tenant_id AND lower(username) = lower(:nombre)
                ORDER BY password_hash = '!api', id LIMIT 1",
            'crear_identidad' => "INSERT INTO usuarios (tenant_id, username, password_hash, nombre, apellido, rol_id, activo) VALUES (:tenant_id, :nombre, '!api', :nombre, '', :rol_id, true) RETURNING id",
            'reusar_identidad' => "UPDATE usuarios SET username = :nombre, nombre = :nombre, rol_id = :rol_id, activo = true WHERE id = :id AND tenant_id = :tenant_id AND password_hash = '!api' RETURNING id",
            'crear' => "INSERT INTO cfg_api_tokens (tenant_id, usuario_id, token_hash, creado_por, expira)
                VALUES (:tenant_id, :usuario_id, :token_hash, :creado_por, now() + make_interval(days => :dias)) RETURNING id, expira",
            'anular' => "UPDATE cfg_api_tokens SET anulado = now(), anulado_por = :anulado_por WHERE id = :id AND tenant_id = :tenant_id",
            'desactivar' => "UPDATE usuarios SET activo = false WHERE id = :usuario_id AND tenant_id = :tenant_id AND password_hash = '!api'",
            'modulos' => "SELECT codigo FROM cfg_modulos WHERE tenant_id = :tenant_id"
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

    /** Estados con aprobación (config/Estados.php). "definiciones" va a la base de configuración; lo demás, a la del tenant. */
    public static function estados_con_aprobacion() {
        return [
            'definiciones' => "SELECT valor FROM cfg_sistema WHERE tenant_id = :tenant_id AND clave = 'sistema.estados'",
            'historial' => "SELECT * FROM sis_estados WHERE modulo = ? AND registro_id = ? ORDER BY id DESC",
            'cambiar' => "SELECT sp_estados_cambiar(?, ?, ?::jsonb, ?, ?)"
        ];
    }

    /** Diseño de las pantallas (config/Diseno.php). "modulos" trae los que se pueden diseñar: los de SP genéricos que no son filas de otro. */
    public static function diseno() {
        return [
            'obtener' => "SELECT valor FROM cfg_sistema WHERE tenant_id = :tenant_id AND clave = 'diseno.pantallas'",
            'guardar' => "INSERT INTO cfg_sistema (tenant_id, clave, valor, tipo_dato) VALUES (:tenant_id, 'diseno.pantallas', :valor, 'string')
                ON CONFLICT (clave, tenant_id) DO UPDATE SET valor = EXCLUDED.valor, updated_at = CURRENT_TIMESTAMP",
            'bloquear' => "SELECT pg_advisory_xact_lock(hashtext('diseno.pantallas'), :tenant_id)",
            // Los que tienen sus propias consultas van con sp vacío, si están en el menú y tienen formulario. Usuarios y el perfil tienen su propia pantalla
            'modulos' => "SELECT m.codigo, COALESCE(m.sp::text, '') FROM cfg_modulos m WHERE m.tenant_id = :tenant_id AND m.activo AND NOT EXISTS
                (SELECT 1 FROM cfg_modulo_relaciones_1n r WHERE r.tenant_id = m.tenant_id AND r.tabla_hija = m.codigo)
                AND (m.sp IS NOT NULL OR (m.codigo NOT IN ('usuarios', 'perfil_usuario') AND EXISTS (SELECT 1 FROM cfg_estructura_menu e WHERE e.modulo_id = m.id)
                AND EXISTS (SELECT 1 FROM cfg_modulo_columnas_formulario f WHERE f.modulo_id = m.id)))",
            'roles' => "SELECT r.id, r.nombre, (r.es_super_admin IS TRUE OR EXISTS (SELECT 1 FROM cfg_rol_permisos p WHERE p.rol_id = r.id
                AND p.tenant_id = r.tenant_id AND p.modulo = :modulo AND p.accion = 'crear')) AS crea
                FROM cfg_roles r WHERE r.tenant_id = :tenant_id AND r.activo ORDER BY r.es_super_admin IS TRUE DESC, r.nombre"
        ];
    }

    /** Campos agregados, eliminados o cambiados desde el diseño (config/Campos.php). "funciones" y "nombre_calculado" van a la base del tenant. */
    public static function campos() {
        $modulo = "(SELECT id FROM cfg_modulos WHERE tenant_id = :tenant_id AND codigo = :codigo)";
        $formulario = "tenant_id = :tenant_id AND modulo_id = $modulo AND nombre = :nombre";
        $columna = "tenant_id = :tenant_id AND modulo_id = $modulo AND field = :field";
        return [
            'agregar_formulario' => "INSERT INTO cfg_modulo_columnas_formulario (tenant_id, modulo_id, nombre, label, tipo, requerido, opciones, validaciones, ancho_columnas, orden)
                SELECT :tenant_id, m.id, :nombre, :label, :tipo, false, CAST(:opciones AS json), CAST(:validaciones AS json), CAST(:ancho AS integer),
                (SELECT COALESCE(max(orden), 0) + 1 FROM cfg_modulo_columnas_formulario WHERE modulo_id = m.id) FROM cfg_modulos m WHERE m.id = $modulo",
            // La columna nueva ocupa el lugar de las acciones, que van al final
            'correr_acciones' => "UPDATE cfg_modulo_columnas_tabla SET orden = (SELECT max(orden) + 1 FROM cfg_modulo_columnas_tabla WHERE modulo_id = $modulo)
                WHERE tenant_id = :tenant_id AND modulo_id = $modulo AND field = 'operate'",
            'agregar_columna' => "INSERT INTO cfg_modulo_columnas_tabla (tenant_id, modulo_id, field, title, sortable, align, orden)
                SELECT :tenant_id, m.id, :field, :title, true, :align,
                (SELECT COALESCE(max(orden) FILTER (WHERE field <> 'operate'), 0) + 1 FROM cfg_modulo_columnas_tabla WHERE modulo_id = m.id) FROM cfg_modulos m WHERE m.id = $modulo",
            // Lista nueva: un módulo con código y descripción
            'modulo_existe' => "SELECT 1 FROM cfg_modulos WHERE tenant_id = :tenant_id AND codigo = :codigo",
            'crear_modulo' => "INSERT INTO cfg_modulos (tenant_id, codigo, singular, plural, icono, genero, descripcion, tab_id, table_id, tiene_formulario, orden, sort_field, sort_order, sp)
                SELECT :tenant_id, :codigo, :singular, :nombre, :icono, :genero, '', :tab, :tabla, true,
                COALESCE(max(orden) FILTER (WHERE orden < 900), 0) + 1, 'id', 'desc', '{}' FROM cfg_modulos WHERE tenant_id = :tenant_id",
            'botones' => "INSERT INTO cfg_modulo_acciones (tenant_id, modulo_id, boton_id, orden) SELECT :tenant_id, $modulo, b, b FROM generate_series(1, 3) b",
            'columna_fija' => "INSERT INTO cfg_modulo_columnas_tabla (tenant_id, modulo_id, field, title, sortable, width, align, orden)
                VALUES (:tenant_id, $modulo, :field, :title, CAST(:ordenable AS boolean), :ancho, 'center', :orden)",
            'exigir' => "UPDATE cfg_modulo_columnas_formulario SET requerido = true WHERE tenant_id = :tenant_id AND modulo_id = $modulo",
            'grupo_listas' => "INSERT INTO cfg_estructura_menu (tenant_id, codigo, nombre, icono, es_grupo, orden)
                SELECT :tenant_id, 'grupo_listas', 'Listas', 'bi bi-list-ul', true, COALESCE(max(orden) FILTER (WHERE es_grupo), 0) + 1 FROM cfg_estructura_menu
                WHERE tenant_id = :tenant_id HAVING count(*) FILTER (WHERE codigo = 'grupo_listas') = 0",
            'al_menu' => "INSERT INTO cfg_estructura_menu (tenant_id, codigo, nombre, es_grupo, grupo_padre_id, modulo_id, orden)
                SELECT :tenant_id, 'menu_' || :codigo, :codigo, false, g.id, $modulo, (SELECT count(*) + 1 FROM cfg_estructura_menu h WHERE h.grupo_padre_id = g.id)
                FROM cfg_estructura_menu g WHERE g.tenant_id = :tenant_id AND g.codigo = :grupo AND g.es_grupo",
            'permiso_ver' => "INSERT INTO cfg_rol_permisos (tenant_id, rol_id, modulo, accion)
                SELECT DISTINCT tenant_id, rol_id, :codigo, 'ver' FROM cfg_rol_permisos WHERE tenant_id = :tenant_id AND modulo = :origen AND accion = 'ver'",
            // Roles que llenan el módulo pero no pueden ver la lista, que les saldría vacía
            'sin_lista' => "SELECT r.nombre FROM cfg_roles r WHERE r.tenant_id = :tenant_id AND r.activo AND r.es_super_admin IS NOT TRUE
                AND EXISTS (SELECT 1 FROM cfg_rol_permisos p WHERE p.rol_id = r.id AND p.tenant_id = r.tenant_id AND p.modulo = :origen AND p.accion IN ('crear', 'editar'))
                AND NOT EXISTS (SELECT 1 FROM cfg_rol_permisos p WHERE p.rol_id = r.id AND p.tenant_id = r.tenant_id AND p.modulo = :codigo AND p.accion = 'ver') ORDER BY 1",
            'nombre_calculado' => "SELECT 1 FROM pg_attribute WHERE attrelid = to_regclass('public.' || :tabla) AND attname = 'nombre' AND attgenerated = 's'",
            // Columnas que la base arma con esta, como "código - nombre"
            'calculadas' => "SELECT a.attname FROM pg_attribute a JOIN pg_attrdef d ON d.adrelid = a.attrelid AND d.adnum = a.attnum
                WHERE a.attrelid = to_regclass('public.' || :tabla) AND a.attgenerated = 's' AND pg_get_expr(d.adbin, d.adrelid) ~ ('\\m' || :campo || '\\M')",
            'formula' => "UPDATE cfg_modulo_columnas_formulario SET opciones = CAST(:opciones AS json), validaciones = CAST(:validaciones AS json), updated_at = CURRENT_TIMESTAMP WHERE $formulario",
            'reglas' => "UPDATE cfg_modulo_columnas_formulario SET placeholder = :ayuda, valor_defecto = :defecto, validaciones = CAST(:validaciones AS json),
                updated_at = CURRENT_TIMESTAMP WHERE $formulario",
            // Campos que no se pueden repetir, por una restricción de esa sola columna
            'unicos' => "SELECT a.attname, c.conname FROM pg_constraint c JOIN pg_attribute a ON a.attrelid = c.conrelid AND c.conkey = ARRAY[a.attnum]
                WHERE c.conrelid = to_regclass('public.' || :tabla) AND c.contype = 'u'",
            'a_lista' => "UPDATE cfg_modulo_columnas_formulario SET nombre = :nueva, tipo = 'select', valor_defecto = :defecto, opciones = CAST(:opciones AS json),
                validaciones = NULL, updated_at = CURRENT_TIMESTAMP WHERE $formulario",
            'renombrar_columna' => "UPDATE cfg_modulo_columnas_tabla SET field = :nueva, align = 'left', editable_inline = false, tipo_editor = NULL, validacion_inline = NULL,
                updated_at = CURRENT_TIMESTAMP WHERE $columna",
            'renombrar_orden' => "UPDATE cfg_modulos SET sort_field = :nueva WHERE tenant_id = :tenant_id AND codigo = :codigo AND sort_field = :field",
            'codigo_primero' => "UPDATE cfg_modulo_columnas_formulario SET orden = (SELECT min(orden) - 1 FROM cfg_modulo_columnas_formulario WHERE modulo_id = $modulo) WHERE $formulario",
            'columna_primero' => "UPDATE cfg_modulo_columnas_tabla t SET orden = CASE WHEN field = :field THEN i.orden + 1 ELSE t.orden + 1 END
                FROM (SELECT orden FROM cfg_modulo_columnas_tabla WHERE tenant_id = :tenant_id AND modulo_id = $modulo AND field = 'id') i
                WHERE t.tenant_id = :tenant_id AND t.modulo_id = $modulo AND t.orden > i.orden",
            'guardar_codigos' => "INSERT INTO cfg_sistema (tenant_id, clave, valor, tipo_dato) VALUES (:tenant_id, 'sistema.codigos', :valor, 'string')
                ON CONFLICT (clave, tenant_id) DO UPDATE SET valor = EXCLUDED.valor, updated_at = CURRENT_TIMESTAMP",
            // Varios registros de otro módulo, o filas propias: cada una con su tabla
            'relacion_mm' => "INSERT INTO cfg_modulo_relaciones_mm (tenant_id, modulo_id, campo_formulario, tabla_intermedia, columna_principal, columna_relacionada, modulo_relacionado, label)
                VALUES (:tenant_id, $modulo, :nombre, :tabla, :fk, 'relacionado_id', :relacion, :label)",
            'relacion_1n' => "INSERT INTO cfg_modulo_relaciones_1n (tenant_id, modulo_padre, campo_formulario, tabla_hija, campo_fk, order_by)
                VALUES (:tenant_id, :codigo, :nombre, :tabla, :fk, 'id')",
            'quitar_mm' => "DELETE FROM cfg_modulo_relaciones_mm WHERE tenant_id = :tenant_id AND modulo_id = $modulo AND campo_formulario = :nombre",
            'quitar_1n' => "DELETE FROM cfg_modulo_relaciones_1n WHERE tenant_id = :tenant_id AND modulo_padre = :codigo AND campo_formulario = :nombre",
            'columnas_1n' => "UPDATE cfg_modulo_relaciones_1n SET campos_seleccion = :campos WHERE tenant_id = :tenant_id AND tabla_hija = :codigo",
            'cambiar_columna_fila' => "UPDATE cfg_modulo_columnas_formulario SET label = :label, requerido = CAST(:requerido AS boolean), updated_at = CURRENT_TIMESTAMP WHERE $formulario",
            'ordenar_formulario' => "UPDATE cfg_modulo_columnas_formulario SET orden = :orden WHERE $formulario",
            'guardar_vista' => "UPDATE cfg_filtros SET vista = CAST(:vista AS jsonb) WHERE id = :id AND tenant_id = :tenant_id",
            'eliminar_formulario' => "DELETE FROM cfg_modulo_columnas_formulario WHERE $formulario",
            'eliminar_columna' => "DELETE FROM cfg_modulo_columnas_tabla WHERE $columna",
            'cambiar_formulario' => "UPDATE cfg_modulo_columnas_formulario SET tipo = :tipo, valor_defecto = :defecto, opciones = CAST(:opciones AS json),
                validaciones = CAST(:validaciones AS json), updated_at = CURRENT_TIMESTAMP WHERE $formulario",
            'cambiar_columna' => "UPDATE cfg_modulo_columnas_tabla SET align = :align, editable_inline = false, tipo_editor = NULL, validacion_inline = NULL,
                updated_at = CURRENT_TIMESTAMP WHERE $columna",
            'guardar_fichas' => "UPDATE cfg_sistema SET valor = :valor, updated_at = CURRENT_TIMESTAMP WHERE tenant_id = :tenant_id AND clave = 'sistema.fichas'",
            'filtros' => "SELECT id, nombre, condiciones, vista, compartido FROM cfg_filtros WHERE tenant_id = :tenant_id AND modulo = :codigo ORDER BY nombre",
            'funciones' => "SELECT p.proname FROM pg_proc p WHERE p.pronamespace = 'public'::regnamespace
                AND p.prosrc ~ ('\\m' || :tabla || '\\M') AND p.prosrc ~ ('\\m' || :campo || '\\M') ORDER BY 1"
        ];
    }

    /** Deshacer el último cambio (config/Deshacer.php). "columna" y "restricciones" van a la base del tenant. */
    public static function deshacer() {
        $modulo = "(SELECT id FROM cfg_modulos WHERE tenant_id = :tenant_id AND codigo = :codigo)";
        $filas = function ($tabla) use ($modulo) { return "SELECT COALESCE(json_agg(t ORDER BY t.orden, t.id), '[]') FROM $tabla t WHERE t.tenant_id = :tenant_id AND t.modulo_id = $modulo"; };
        $quitar = function ($tabla) use ($modulo) { return "DELETE FROM $tabla WHERE tenant_id = :tenant_id AND modulo_id = $modulo"; };
        return [
            'tabla' => "CREATE TABLE IF NOT EXISTS cfg_deshacer (tenant_id integer NOT NULL, modulo varchar(100) NOT NULL, usuario varchar(200), descripcion text NOT NULL,
                datos jsonb NOT NULL, creado timestamptz NOT NULL DEFAULT clock_timestamp(), PRIMARY KEY (tenant_id, modulo))",
            'existe' => "SELECT to_regclass('public.cfg_deshacer') IS NOT NULL",
            'ultimo' => "SELECT creado::text AS id, descripcion, usuario FROM cfg_deshacer WHERE tenant_id = :tenant_id AND modulo = :codigo",
            'datos' => "SELECT datos FROM cfg_deshacer WHERE tenant_id = :tenant_id AND modulo = :codigo AND creado::text = :id",
            'olvidar' => "DELETE FROM cfg_deshacer WHERE tenant_id = :tenant_id AND modulo = :codigo",
            'guardar' => "INSERT INTO cfg_deshacer (tenant_id, modulo, usuario, descripcion, datos) VALUES (:tenant_id, :codigo, (SELECT username FROM usuarios WHERE id = :usuario_id), :descripcion, CAST(:datos AS jsonb))",
            'formulario' => $filas('cfg_modulo_columnas_formulario'), 'listado' => $filas('cfg_modulo_columnas_tabla'),
            'quitar_formulario' => $quitar('cfg_modulo_columnas_formulario'), 'quitar_listado' => $quitar('cfg_modulo_columnas_tabla'),
            'poner_formulario' => "INSERT INTO cfg_modulo_columnas_formulario SELECT * FROM json_populate_recordset(NULL::cfg_modulo_columnas_formulario, CAST(:filas AS json))",
            'poner_listado' => "INSERT INTO cfg_modulo_columnas_tabla SELECT * FROM json_populate_recordset(NULL::cfg_modulo_columnas_tabla, CAST(:filas AS json))",
            'orden' => "SELECT sort_field FROM cfg_modulos WHERE tenant_id = :tenant_id AND codigo = :codigo",
            'poner_orden' => "UPDATE cfg_modulos SET sort_field = :orden WHERE tenant_id = :tenant_id AND codigo = :codigo",
            'columna' => "SELECT format_type(a.atttypid, a.atttypmod) AS tipo, a.attnotnull AS exige, a.attgenerated = 's' AS generada, pg_get_expr(d.adbin, d.adrelid) AS defecto FROM pg_attribute a
                LEFT JOIN pg_attrdef d ON d.adrelid = a.attrelid AND d.adnum = a.attnum
                WHERE a.attrelid = to_regclass('public.' || :tabla) AND a.attname = :campo AND NOT a.attisdropped",
            // Solo las que son de esa única columna
            'restricciones' => "SELECT c.conname, pg_get_constraintdef(c.oid) AS definicion, c.contype FROM pg_constraint c JOIN pg_attribute a ON a.attrelid = c.conrelid AND c.conkey = ARRAY[a.attnum]
                WHERE c.conrelid = to_regclass('public.' || :tabla) AND a.attname = :campo AND c.contype IN ('f', 'u', 'c')"
        ];
    }

    /** Pantalla Módulos (config/Modulos.php). "funciones" va a la base del tenant. */
    public static function modulos_del_menu() {
        $modulo = "(SELECT id FROM cfg_modulos WHERE tenant_id = :tenant_id AND codigo = :codigo)";
        return [
            'listar' => "SELECT m.codigo, m.plural AS nombre, m.singular, m.genero, m.icono, g.nombre AS grupo, g.codigo AS grupo_codigo, e.activo AS visible FROM cfg_modulos m
                LEFT JOIN LATERAL (SELECT grupo_padre_id, orden, activo FROM cfg_estructura_menu WHERE modulo_id = m.id AND tenant_id = m.tenant_id ORDER BY id LIMIT 1) e ON true
                LEFT JOIN cfg_estructura_menu g ON g.id = e.grupo_padre_id
                WHERE m.tenant_id = :tenant_id ORDER BY g.orden NULLS LAST, g.id, e.orden, m.orden, m.codigo",
            'grupos' => "SELECT codigo, nombre FROM cfg_estructura_menu WHERE tenant_id = :tenant_id AND es_grupo AND activo AND grupo_padre_id IS NULL ORDER BY orden, id",
            'grupo_de' => "SELECT g.codigo FROM cfg_estructura_menu e JOIN cfg_estructura_menu g ON g.id = e.grupo_padre_id AND g.es_grupo AND g.activo
                WHERE e.tenant_id = :tenant_id AND e.modulo_id = $modulo ORDER BY e.id LIMIT 1",
            'crear_grupo' => "INSERT INTO cfg_estructura_menu (tenant_id, codigo, nombre, icono, es_grupo, orden)
                SELECT :tenant_id, 'grupo_' || substr(md5(:nombre), 1, 12), :nombre, 'bi bi-folder', true, COALESCE(max(orden) FILTER (WHERE es_grupo), 0) + 1
                FROM cfg_estructura_menu WHERE tenant_id = :tenant_id RETURNING codigo",
            'mostrar' => "UPDATE cfg_estructura_menu SET activo = CAST(:visible AS boolean), updated_at = CURRENT_TIMESTAMP WHERE tenant_id = :tenant_id AND modulo_id = $modulo",
            'cambiar' => "UPDATE cfg_modulos SET plural = :nombre, singular = :singular, genero = :genero, icono = :icono, updated_at = CURRENT_TIMESTAMP WHERE tenant_id = :tenant_id AND codigo = :codigo",
            'a_grupo' => "UPDATE cfg_estructura_menu e SET grupo_padre_id = g.id, orden = (SELECT COALESCE(max(orden), 0) + 1 FROM cfg_estructura_menu h WHERE h.grupo_padre_id = g.id), updated_at = CURRENT_TIMESTAMP
                FROM cfg_estructura_menu g WHERE g.tenant_id = :tenant_id AND g.codigo = :grupo AND g.es_grupo AND e.tenant_id = :tenant_id AND e.modulo_id = $modulo",
            'del_grupo' => "SELECT e.id, m.codigo FROM cfg_estructura_menu e LEFT JOIN cfg_modulos m ON m.id = e.modulo_id WHERE e.tenant_id = :tenant_id AND e.grupo_padre_id =
                (SELECT grupo_padre_id FROM cfg_estructura_menu WHERE tenant_id = :tenant_id AND modulo_id = $modulo ORDER BY id LIMIT 1) ORDER BY e.orden, m.orden, m.codigo",
            'ordenar' => "UPDATE cfg_estructura_menu SET orden = :orden WHERE tenant_id = :tenant_id AND id = :id",
            'filas' => "SELECT 1 FROM cfg_modulo_relaciones_1n WHERE tenant_id = :tenant_id AND modulo_padre = :codigo
                UNION ALL SELECT 1 FROM cfg_modulo_relaciones_mm WHERE modulo_id = $modulo OR (modulo_relacionado = :codigo AND modulo_id IN (SELECT id FROM cfg_modulos WHERE tenant_id = :tenant_id))",
            'funciones' => "SELECT p.proname FROM pg_proc p WHERE p.pronamespace = 'public'::regnamespace AND p.prosrc ~ ('\\m' || :tabla || '\\M') ORDER BY 1",
            'quitar_menu' => "DELETE FROM cfg_estructura_menu WHERE tenant_id = :tenant_id AND modulo_id = $modulo",
            'quitar_permisos' => "DELETE FROM cfg_rol_permisos WHERE tenant_id = :tenant_id AND modulo = :codigo",
            'quitar' => "DELETE FROM cfg_modulos WHERE tenant_id = :tenant_id AND codigo = :codigo" // sus campos, columnas y botones se borran con él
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
            'personas' => "SELECT username || CASE WHEN password_hash = '!api' THEN ' (token, en Acceso de IA)' ELSE '' END FROM usuarios WHERE rol_id = :id AND tenant_id = :tenant_id AND activo ORDER BY username",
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
                WHERE u.tenant_id = :tenant_id AND u.activo = true AND r.activo = true AND u.password_hash <> '!api' ORDER BY u.id",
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
            'solo_consulta' => "SELECT valor FROM cfg_sistema WHERE tenant_id = :tenant_id AND clave = 'sistema.soloConsulta'",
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
