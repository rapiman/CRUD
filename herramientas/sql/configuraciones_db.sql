-- Estructura de configuraciones_db para instalar el sistema desde cero (ver INSTALAR.md).
-- Crea tablas, funciones y triggers, más las filas fijas que el sistema necesita para arrancar.
-- No lleva usuarios, tenants ni registros: los crea herramientas/crear_tenant.php.
-- Se carga una sola vez, en una base nueva y vacía.

SET statement_timeout = 0;
SET lock_timeout = 0;
SET idle_in_transaction_session_timeout = 0;
SET client_encoding = 'UTF8';
SET standard_conforming_strings = on;
SELECT pg_catalog.set_config('search_path', '', false);
SET check_function_bodies = false;
SET xmloption = content;
SET client_min_messages = warning;
SET row_security = off;

--
-- Name: sp_auth_login(character varying, integer); Type: FUNCTION; Schema: public; Owner: -
--

CREATE FUNCTION public.sp_auth_login(p_username character varying, p_tenant_id integer) RETURNS TABLE(id integer, tenant_id integer, username character varying, password_hash character varying, nombre character varying, apellido character varying, email character varying, telefono character varying, rol_id integer, rol_codigo character varying, rol_nombre character varying, es_super_admin boolean, activo boolean, permisos json)
    LANGUAGE plpgsql
    AS $$
BEGIN
    RETURN QUERY
    SELECT 
        u.id,
        u.tenant_id,
        u.username,
        u.password_hash,
        u.nombre,
        u.apellido,
        u.email,
        u.telefono,
        u.rol_id,
        r.codigo as rol_codigo,
        r.nombre as rol_nombre,
        r.es_super_admin,
        u.activo,
        COALESCE(
            (SELECT json_agg(
                json_build_object(
                    'modulo', rp.modulo,
                    'accion', rp.accion
                )
            )
            FROM cfg_rol_permisos rp
            WHERE rp.rol_id = u.rol_id
            AND rp.tenant_id = p_tenant_id),
            '[]'::json
        ) as permisos
    FROM usuarios u
    INNER JOIN cfg_roles r ON r.id = u.rol_id AND r.tenant_id = p_tenant_id
    WHERE u.username = p_username 
    AND u.tenant_id = p_tenant_id
    AND u.activo = true
    AND r.activo = true;
END;
$$;

--
-- Name: FUNCTION sp_auth_login(p_username character varying, p_tenant_id integer); Type: COMMENT; Schema: public; Owner: -
--

COMMENT ON FUNCTION public.sp_auth_login(p_username character varying, p_tenant_id integer) IS 'Login completo con roles y permisos - TODO en configuraciones_db';

--
-- Name: sp_cfg_modulos_obtener_por_codigo(character varying, integer); Type: FUNCTION; Schema: public; Owner: -
--

CREATE FUNCTION public.sp_cfg_modulos_obtener_por_codigo(p_codigo character varying, p_tenant_id integer) RETURNS TABLE(id integer, codigo character varying, singular character varying, plural character varying, icono character varying, genero character varying, descripcion text, tab_id character varying, table_id character varying, tiene_formulario boolean, orden integer, activo boolean)
    LANGUAGE plpgsql
    AS $$
BEGIN
    RETURN QUERY
    SELECT 
        m.id, m.codigo, m.singular, m.plural, m.icono, m.genero, 
        m.descripcion, m.tab_id, m.table_id, m.tiene_formulario, 
        m.orden, m.activo
    FROM cfg_modulos m
    WHERE m.codigo = p_codigo 
    AND m.tenant_id = p_tenant_id
    AND m.activo = TRUE;
END;
$$;

--
-- Name: FUNCTION sp_cfg_modulos_obtener_por_codigo(p_codigo character varying, p_tenant_id integer); Type: COMMENT; Schema: public; Owner: -
--

COMMENT ON FUNCTION public.sp_cfg_modulos_obtener_por_codigo(p_codigo character varying, p_tenant_id integer) IS 'Obtiene un módulo por código y tenant';

--
-- Name: sp_cfg_obtener_completa(integer); Type: FUNCTION; Schema: public; Owner: -
--

CREATE FUNCTION public.sp_cfg_obtener_completa(p_tenant_id integer) RETURNS json
    LANGUAGE plpgsql
    AS $$
DECLARE
    v_configuracion JSON;
BEGIN
    SELECT json_build_object(
        -- ===== SISTEMA =====
        'sistema', (
            SELECT json_object_agg(
                REPLACE(clave, 'sistema.', ''),
                valor
            )
            FROM cfg_sistema
            WHERE clave LIKE 'sistema.%'
            AND tenant_id = p_tenant_id
        ),
        
        -- ===== BRANDING =====
        'branding', (
            SELECT json_object_agg(
                REPLACE(clave, 'branding.', ''),
                valor
            )
            FROM cfg_sistema
            WHERE clave LIKE 'branding.%'
            AND tenant_id = p_tenant_id
        ),
        
        -- ===== UI =====
        'ui', (
            SELECT json_object_agg(
                REPLACE(clave, 'ui.', ''),
                valor
            )
            FROM cfg_sistema
            WHERE clave LIKE 'ui.%'
            AND tenant_id = p_tenant_id
        ),
        
        -- ===== NAVEGACIÓN =====
        'navegacion', (
            SELECT json_build_object(
                'items', (
                    SELECT COALESCE(json_agg(
                        json_build_object(
                            'tipo', ni.tipo,
                            'nombre', ni.nombre,
                            'icono', ni.icono,
                            'url', ni.url,
                            'accion', ni.accion,
                            'clase', ni.clase,
                            'separador', ni.es_separador
                        ) ORDER BY ni.tipo, ni.orden
                    ), '[]'::json)
                    FROM cfg_navegacion_items ni
                    WHERE ni.tenant_id = p_tenant_id
                    AND ni.activo = TRUE
                )
            )
        ),
        
        -- ===== MODAL =====
        'modal', (
            SELECT json_object_agg(
                REPLACE(clave, 'modal.', ''),
                valor
            )
            FROM cfg_sistema
            WHERE clave LIKE 'modal.%'
            AND tenant_id = p_tenant_id
        ),
        
        -- ===== NOTIFICACIONES =====
        'notificaciones', (
            SELECT json_build_object(
                'duracion', (SELECT valor::int FROM cfg_sistema WHERE clave = 'notificaciones.duracion' AND tenant_id = p_tenant_id),
                'posicion', (SELECT valor FROM cfg_sistema WHERE clave = 'notificaciones.posicion' AND tenant_id = p_tenant_id),
                'animacion', (SELECT valor FROM cfg_sistema WHERE clave = 'notificaciones.animacion' AND tenant_id = p_tenant_id),
                'maxVisible', (SELECT valor::int FROM cfg_sistema WHERE clave = 'notificaciones.maxVisible' AND tenant_id = p_tenant_id),
                'tipos', (
                    SELECT COALESCE(json_object_agg(
                        nt.tipo,
                        json_build_object(
                            'icono', nt.icono,
                            'clase', nt.clase,
                            'titulo', nt.titulo
                        )
                    ), '{}'::json)
                    FROM cfg_notificacion_tipos nt
                    WHERE nt.activo = TRUE
                )
            )
        ),
        
        -- ===== TABLAS =====
        'tablas', (
            SELECT json_object_agg(
                REPLACE(clave, 'tablas.', ''),
                valor
            )
            FROM cfg_sistema
            WHERE clave LIKE 'tablas.%'
            AND tenant_id = p_tenant_id
        ),
        
        -- ===== API =====
        'api', (
            SELECT COALESCE(json_object_agg(
                a.nombre,
                json_build_object(
                    'url', a.url,
                    'timeout', a.timeout,
                    'retries', a.retries,
                    'descripcion', a.descripcion
                )
            ), '{}'::json)
            FROM cfg_api a
            WHERE a.activo = TRUE
        ),
        
        -- ===== VALIDACIONES =====
        'validaciones', (
            SELECT json_build_object(
                'globales', (
                    SELECT COALESCE(json_object_agg(
                        vg.codigo,
                        json_build_object(
                            'patron', vg.patron,
                            'mensaje', vg.mensaje,
                            'configuracion', COALESCE(vg.configuracion, '{}'::json)
                        )
                    ), '{}'::json)
                    FROM cfg_validaciones_globales vg
                    WHERE vg.activo = TRUE
                )
            )
        ),
        
        -- ===== MÓDULOS =====
        'modulos', (
            SELECT COALESCE(json_object_agg(
                m.codigo,
                json_build_object(
                    'singular', m.singular,
                    'plural', m.plural,
                    'icono', m.icono,
                    'genero', m.genero,
                    'descripcion', m.descripcion,
                    'tabId', m.tab_id,
                    'tableId', m.table_id,
                    'tieneFormulario', m.tiene_formulario,
                    'sortField', COALESCE(m.sort_field, 'id'),
                    'sortOrder', COALESCE(m.sort_order, 'desc'),
                    'columnasFormulario', (
                        SELECT COALESCE(json_agg(
                            json_build_object(
                                'name', cf.nombre,
                                'label', cf.label,
                                'type', cf.tipo,
                                'required', cf.requerido,
                                'readonly', cf.readonly,
                                'placeholder', cf.placeholder,
                                'default', cf.valor_defecto,
                                'options', COALESCE(cf.opciones, '[]'::json),
                                'validations', COALESCE(cf.validaciones, '{}'::json),
                                'anchoColumnas', COALESCE(cf.ancho_columnas, 1),
                                'filaNueva', COALESCE(cf.fila_nueva, false)
                            ) ORDER BY cf.orden
                        ), '[]'::json)
                        FROM cfg_modulo_columnas_formulario cf
                        WHERE cf.modulo_id = m.id AND cf.activo = TRUE
                    ),
                    'columnasTablas', (
                        SELECT COALESCE(json_agg(
                            json_build_object(
                                'field', mct.field,
                                'title', mct.title,
                                'sortable', mct.sortable,
                                'width', mct.width,
                                'align', mct.align,
                                'editableInline', COALESCE(mct.editable_inline, false),
                                'tipoEditor', mct.tipo_editor,
                                'validacionInline', mct.validacion_inline
                            ) ORDER BY mct.orden
                        ), '[]'::json)
                        FROM cfg_modulo_columnas_tabla mct
                        WHERE mct.modulo_id = m.id AND mct.activo = TRUE
                    ),
                    'acciones', (
                        SELECT COALESCE(json_agg(
                            json_build_object(
                                'id', b.codigo,
                                'nombre', b.nombre,
                                'icono', b.icono,
                                'clase', b.clase,
                                'confirmacion', b.requiere_confirmacion
                            ) ORDER BY ma.orden
                        ), '[]'::json)
                        FROM cfg_modulo_acciones ma
                        INNER JOIN cfg_botones b ON b.id = ma.boton_id
                        WHERE ma.modulo_id = m.id 
                        AND ma.activo = TRUE 
                        AND b.activo = TRUE
                        AND b.contexto = 'tabla'
                    ),
                    'relacionesMM', (
                        SELECT COALESCE(json_agg(
                            json_build_object(
                                'campo_formulario', rmm.campo_formulario,
                                'tabla_intermedia', rmm.tabla_intermedia,
                                'columna_principal', rmm.columna_principal,
                                'columna_relacionada', rmm.columna_relacionada,
                                'modulo_relacionado', rmm.modulo_relacionado,
                                'label', rmm.label
                            ) ORDER BY rmm.orden
                        ), '[]'::json)
                        FROM cfg_modulo_relaciones_mm rmm
                        WHERE rmm.modulo_id = m.id AND rmm.activo = TRUE
                    )
                )
            ), '{}'::json)
            FROM cfg_modulos m
            WHERE m.tenant_id = p_tenant_id
            AND m.activo = TRUE
        ),

        -- ===== ESTRUCTURA MENU =====
        'estructuraMenu', (
            SELECT COALESCE(json_agg(
                json_build_object(
                    'id', grupo.codigo,
                    'nombre', grupo.nombre,
                    'icono', grupo.icono,
                    'descripcion', grupo.descripcion,
                    'submenus', (
                        SELECT COALESCE(json_agg(m.codigo ORDER BY submenu.orden), '[]'::json)
                        FROM cfg_estructura_menu submenu
                        INNER JOIN cfg_modulos m ON m.id = submenu.modulo_id
                        WHERE submenu.grupo_padre_id = grupo.id 
                        AND submenu.es_grupo = FALSE
                        AND submenu.activo = TRUE
                        AND m.activo = TRUE
                    )
                ) ORDER BY grupo.orden
            ), '[]'::json)
            FROM cfg_estructura_menu grupo
            WHERE grupo.es_grupo = TRUE 
            AND grupo.activo = TRUE
            AND grupo.grupo_padre_id IS NULL
            AND grupo.tenant_id = p_tenant_id
        ),
        
        -- ===== ROLES =====
        'roles', (
            SELECT COALESCE(json_agg(
                json_build_object(
                    'id', r.id,
                    'codigo', r.codigo,
                    'nombre', r.nombre,
                    'descripcion', r.descripcion,
                    'es_super_admin', r.es_super_admin
                )
            ), '[]'::json)
            FROM cfg_roles r
            WHERE r.tenant_id = p_tenant_id
            AND r.activo = TRUE
        ),
        
        -- ===== TEXTOS =====
        'textos', (
            SELECT json_build_object(
                'botones', (
                    SELECT COALESCE(json_object_agg(
                        REPLACE(clave, 'textos.botones.', ''),
                        valor
                    ), '{}'::json)
                    FROM cfg_textos_sistema
                    WHERE clave LIKE 'textos.botones.%'
                    AND tenant_id = p_tenant_id
                ),
                'mensajes', (
                    SELECT COALESCE(json_object_agg(
                        REPLACE(clave, 'textos.mensajes.', ''),
                        valor
                    ), '{}'::json)
                    FROM cfg_textos_sistema
                    WHERE clave LIKE 'textos.mensajes.%'
                    AND tenant_id = p_tenant_id
                ),
                'etiquetas', (
                    SELECT COALESCE(json_object_agg(
                        REPLACE(clave, 'textos.etiquetas.', ''),
                        valor
                    ), '{}'::json)
                    FROM cfg_textos_sistema
                    WHERE clave LIKE 'textos.etiquetas.%'
                    AND tenant_id = p_tenant_id
                )
            )
        )
    ) INTO v_configuracion;
    
    RETURN v_configuracion;
END;
$$;

--
-- Name: FUNCTION sp_cfg_obtener_completa(p_tenant_id integer); Type: COMMENT; Schema: public; Owner: -
--

COMMENT ON FUNCTION public.sp_cfg_obtener_completa(p_tenant_id integer) IS 'Obtiene configuración completa del sistema filtrada por tenant_id';

--
-- Name: sp_get_tenant_config(integer); Type: FUNCTION; Schema: public; Owner: -
--

CREATE FUNCTION public.sp_get_tenant_config(p_tenant_id integer) RETURNS json
    LANGUAGE plpgsql
    AS $$
DECLARE
    v_config JSONB;  -- Usar JSONB en lugar de JSON
    v_count INTEGER;
BEGIN
    -- Verificar si existen registros para este tenant
    SELECT COUNT(*) INTO v_count
    FROM cfg_sistema
    WHERE clave LIKE 'tenant.%'
    AND tenant_id = p_tenant_id
    AND activo = true;
    
    IF v_count = 0 THEN
        RAISE EXCEPTION 'No se encontró ninguna configuración para tenant_id: %. Verifica que existan registros en cfg_sistema con prefijo tenant.*', p_tenant_id;
    END IF;
    
    -- Obtener configuración del tenant como JSONB
    SELECT jsonb_object_agg(
        REPLACE(clave, 'tenant.', ''),
        valor
    ) INTO v_config
    FROM cfg_sistema
    WHERE clave LIKE 'tenant.%'
    AND tenant_id = p_tenant_id
    AND activo = true;
    
    IF v_config IS NULL THEN
        RAISE EXCEPTION 'Error al construir configuración para tenant_id: %', p_tenant_id;
    END IF;
    
    -- Agregar tenant_id a la configuración usando JSONB
    v_config := v_config || jsonb_build_object('tenant_id', p_tenant_id);
    
    -- Verificar campos obligatorios
    IF NOT v_config ? 'codigo' THEN
        RAISE EXCEPTION 'Falta el campo obligatorio "tenant.codigo" para tenant_id: %. Debe existir un registro con clave=tenant.codigo', p_tenant_id;
    END IF;
    
    IF NOT v_config ? 'nombre' THEN
        RAISE EXCEPTION 'Falta el campo obligatorio "tenant.nombre" para tenant_id: %', p_tenant_id;
    END IF;
    
    IF NOT v_config ? 'data_db_name' THEN
        RAISE EXCEPTION 'Falta el campo obligatorio "tenant.data_db_name" para tenant_id: %', p_tenant_id;
    END IF;
    
    -- Convertir a JSON para retornar
    RETURN v_config::json;
END;
$$;

--
-- Name: FUNCTION sp_get_tenant_config(p_tenant_id integer); Type: COMMENT; Schema: public; Owner: -
--

COMMENT ON FUNCTION public.sp_get_tenant_config(p_tenant_id integer) IS 'Obtiene la configuración completa de un tenant por su ID (usa JSONB internamente para soporte del operador ||)';

--
-- Name: sp_get_tenant_id(character varying); Type: FUNCTION; Schema: public; Owner: -
--

CREATE FUNCTION public.sp_get_tenant_id(p_tenant_code character varying) RETURNS integer
    LANGUAGE plpgsql
    AS $$
DECLARE
    v_tenant_id INTEGER;
BEGIN
    SELECT tenant_id INTO v_tenant_id
    FROM cfg_sistema
    WHERE clave = 'tenant.codigo'
    AND valor = p_tenant_code
    AND activo = true
    LIMIT 1;
    
    IF v_tenant_id IS NULL THEN
        RAISE EXCEPTION 'Tenant no encontrado: %', p_tenant_code;
    END IF;
    
    RETURN v_tenant_id;
END;
$$;

--
-- Name: sp_get_usuario_rol(integer, integer); Type: FUNCTION; Schema: public; Owner: -
--

CREATE FUNCTION public.sp_get_usuario_rol(p_usuario_id integer, p_tenant_id integer) RETURNS integer
    LANGUAGE plpgsql
    AS $$
DECLARE
    v_rol_id INTEGER;
BEGIN
    SELECT rol_id
    INTO v_rol_id
    FROM public.usuarios
    WHERE id = p_usuario_id
      AND tenant_id = p_tenant_id
      AND activo = TRUE
    LIMIT 1;

    RETURN v_rol_id;
END;
$$;

--
-- Name: FUNCTION sp_get_usuario_rol(p_usuario_id integer, p_tenant_id integer); Type: COMMENT; Schema: public; Owner: -
--

COMMENT ON FUNCTION public.sp_get_usuario_rol(p_usuario_id integer, p_tenant_id integer) IS 'Retorna el rol_id del usuario activo dentro del tenant especificado.';

--
-- Name: sp_listar_tenants_disponibles(boolean); Type: FUNCTION; Schema: public; Owner: -
--

CREATE FUNCTION public.sp_listar_tenants_disponibles(p_activos_solamente boolean DEFAULT true) RETURNS TABLE(tenant_id integer, codigo text, nombre text, activo boolean)
    LANGUAGE plpgsql
    AS $$
BEGIN
    RETURN QUERY
    SELECT 
        c.tenant_id,
        c.valor as codigo,
        n.valor as nombre,
        c.activo
    FROM cfg_sistema c
    LEFT JOIN cfg_sistema n ON n.tenant_id = c.tenant_id 
        AND n.clave = 'tenant.nombre'
        AND n.activo = true
    WHERE c.clave = 'tenant.codigo'
    AND (NOT p_activos_solamente OR c.activo = true)
    ORDER BY c.valor ASC;
END;
$$;

--
-- Name: sp_obtener_permisos_usuario(integer, integer); Type: FUNCTION; Schema: public; Owner: -
--

CREATE FUNCTION public.sp_obtener_permisos_usuario(p_usuario_id integer, p_tenant_id integer) RETURNS TABLE(modulo character varying, accion character varying)
    LANGUAGE plpgsql
    AS $$
DECLARE
    v_resultado JSON;
BEGIN
    
    RETURN QUERY
    SELECT rp.modulo, rp.accion
    FROM cfg_rol_permisos rp
	inner join usuarios u on u.id=p_usuario_id
    WHERE rp.rol_id = u.rol_id
    AND rp.tenant_id = p_tenant_id
    ORDER BY rp.modulo, rp.accion;
END;
$$;

--
-- Name: FUNCTION sp_obtener_permisos_usuario(p_usuario_id integer, p_tenant_id integer); Type: COMMENT; Schema: public; Owner: -
--

COMMENT ON FUNCTION public.sp_obtener_permisos_usuario(p_usuario_id integer, p_tenant_id integer) IS 'Obtiene permisos de un usuario - REQUIERE CONTEXTO DE BD DATOS';

--
-- Name: sp_password_reset_solicitar(integer, character varying, character, character varying); Type: FUNCTION; Schema: public; Owner: -
--

CREATE FUNCTION public.sp_password_reset_solicitar(p_tenant_id integer, p_identificador character varying, p_token_hash character, p_ip character varying) RETURNS TABLE(usuario_id integer, email character varying, nombre character varying, username character varying)
    LANGUAGE plpgsql
    AS $$
DECLARE
    v_u RECORD;
    v_recientes INTEGER;
BEGIN
    SELECT u.id, u.email, u.nombre, u.username INTO v_u
      FROM usuarios u
     WHERE u.tenant_id = p_tenant_id AND u.activo = TRUE
       AND (lower(u.username) = lower(trim(p_identificador)) OR lower(u.email) = lower(trim(p_identificador)))
     LIMIT 1;

    IF v_u.id IS NULL OR coalesce(v_u.email, '') = '' THEN
        RETURN;
    END IF;

    SELECT count(*) INTO v_recientes FROM password_resets pr
     WHERE pr.usuario_id = v_u.id AND pr.creado > now() - INTERVAL '1 hour';
    IF v_recientes >= 3 THEN
        RETURN;
    END IF;

    UPDATE password_resets pr SET usado = now() WHERE pr.usuario_id = v_u.id AND pr.usado IS NULL;

    INSERT INTO password_resets (token_hash, usuario_id, tenant_id, expira, ip)
    VALUES (p_token_hash, v_u.id, p_tenant_id, now() + INTERVAL '30 minutes', LEFT(p_ip, 64));

    RETURN QUERY SELECT v_u.id, v_u.email::VARCHAR, v_u.nombre::VARCHAR, v_u.username::VARCHAR;
END;
$$;

--
-- Name: sp_password_reset_usar(character, integer, character varying); Type: FUNCTION; Schema: public; Owner: -
--

CREATE FUNCTION public.sp_password_reset_usar(p_token_hash character, p_tenant_id integer, p_password_hash character varying) RETURNS boolean
    LANGUAGE plpgsql
    AS $$
DECLARE v_usuario_id INTEGER;
BEGIN
    UPDATE password_resets pr SET usado = now()
      FROM usuarios u
     WHERE pr.token_hash = p_token_hash AND pr.tenant_id = p_tenant_id
       AND pr.usado IS NULL AND pr.expira > now()
       AND u.id = pr.usuario_id AND u.activo = TRUE
    RETURNING pr.usuario_id INTO v_usuario_id;

    IF v_usuario_id IS NULL THEN
        RETURN FALSE;
    END IF;

    UPDATE usuarios SET password_hash = p_password_hash, updated_at = CURRENT_TIMESTAMP
     WHERE id = v_usuario_id AND tenant_id = p_tenant_id;

    -- Los demás enlaces pendientes del usuario dejan de servir
    UPDATE password_resets pr SET usado = now()
     WHERE pr.usuario_id = v_usuario_id AND pr.usado IS NULL;

    PERFORM sp_sesiones_cerrar_usuario(v_usuario_id, p_tenant_id, NULL);
    RETURN TRUE;
END;
$$;

--
-- Name: sp_password_reset_validar(character, integer); Type: FUNCTION; Schema: public; Owner: -
--

CREATE FUNCTION public.sp_password_reset_validar(p_token_hash character, p_tenant_id integer) RETURNS TABLE(usuario_id integer, username character varying)
    LANGUAGE sql
    AS $$
    SELECT pr.usuario_id, u.username
      FROM password_resets pr JOIN usuarios u ON u.id = pr.usuario_id
     WHERE pr.token_hash = p_token_hash AND pr.tenant_id = p_tenant_id
       AND pr.usado IS NULL AND pr.expira > now() AND u.activo = TRUE;
$$;

--
-- Name: sp_sesiones_cerrar(character); Type: FUNCTION; Schema: public; Owner: -
--

CREATE FUNCTION public.sp_sesiones_cerrar(p_token_hash character) RETURNS boolean
    LANGUAGE plpgsql
    AS $$
BEGIN
    UPDATE sesiones SET cerrada = now() WHERE token_hash = p_token_hash AND cerrada IS NULL;
    RETURN FOUND;
END;
$$;

--
-- Name: sp_sesiones_cerrar_usuario(integer, integer, character); Type: FUNCTION; Schema: public; Owner: -
--

CREATE FUNCTION public.sp_sesiones_cerrar_usuario(p_usuario_id integer, p_tenant_id integer, p_excepto_hash character DEFAULT NULL::bpchar) RETURNS integer
    LANGUAGE plpgsql
    AS $$
DECLARE v_n INTEGER;
BEGIN
    UPDATE sesiones SET cerrada = now()
     WHERE usuario_id = p_usuario_id AND tenant_id = p_tenant_id AND cerrada IS NULL
       AND (p_excepto_hash IS NULL OR token_hash <> p_excepto_hash);
    GET DIAGNOSTICS v_n = ROW_COUNT;
    RETURN v_n;
END;
$$;

--
-- Name: sp_sesiones_crear(integer, integer, character, boolean, character varying, character varying); Type: FUNCTION; Schema: public; Owner: -
--

CREATE FUNCTION public.sp_sesiones_crear(p_usuario_id integer, p_tenant_id integer, p_token_hash character, p_recordar boolean, p_ip character varying, p_user_agent character varying) RETURNS integer
    LANGUAGE plpgsql
    AS $$
DECLARE
    v_duracion INTERVAL := CASE WHEN p_recordar THEN INTERVAL '30 days' ELSE INTERVAL '12 hours' END;
    v_id INTEGER;
BEGIN
    -- Limpieza de sesiones vencidas hace más de 30 días
    DELETE FROM sesiones WHERE expira < now() - INTERVAL '30 days';

    INSERT INTO sesiones (token_hash, usuario_id, tenant_id, recordar, duracion, expira, ip, user_agent)
    VALUES (p_token_hash, p_usuario_id, p_tenant_id, p_recordar, v_duracion, now() + v_duracion,
            LEFT(p_ip, 64), LEFT(p_user_agent, 255))
    RETURNING id INTO v_id;
    RETURN v_id;
END;
$$;

--
-- Name: sp_sesiones_validar(character, integer); Type: FUNCTION; Schema: public; Owner: -
--

CREATE FUNCTION public.sp_sesiones_validar(p_token_hash character, p_tenant_id integer) RETURNS TABLE(usuario_id integer, username character varying, sesion_id integer)
    LANGUAGE plpgsql
    AS $$
BEGIN
    RETURN QUERY
    UPDATE sesiones s
       SET ultimo_uso = now(), expira = now() + s.duracion
      FROM usuarios u
     WHERE s.token_hash = p_token_hash
       AND s.tenant_id = p_tenant_id
       AND s.cerrada IS NULL
       AND s.expira > now()
       AND u.id = s.usuario_id
       AND u.tenant_id = s.tenant_id
       AND u.activo = TRUE
    RETURNING s.usuario_id, u.username, s.id;
END;
$$;

--
-- Name: sp_usuarios_actualizar(integer, integer, character varying, character varying, character varying, character varying, character varying); Type: FUNCTION; Schema: public; Owner: -
--

CREATE FUNCTION public.sp_usuarios_actualizar(p_id integer, p_tenant_id integer, p_username character varying, p_nombre character varying, p_apellido character varying, p_email character varying, p_telefono character varying) RETURNS TABLE(success boolean)
    LANGUAGE plpgsql
    AS $$
BEGIN
    UPDATE usuarios
    SET 
        username = p_username,
        nombre = p_nombre,
        apellido = p_apellido,
        email = p_email,
        telefono = p_telefono,
        updated_at = CURRENT_TIMESTAMP
    WHERE 
        id = p_id
        AND tenant_id = p_tenant_id;
    
    RETURN QUERY SELECT FOUND AS success;
END;
$$;

--
-- Name: sp_usuarios_actualizar_admin(integer, integer, character varying, character varying, character varying, character varying, character varying, integer, boolean); Type: FUNCTION; Schema: public; Owner: -
--

CREATE FUNCTION public.sp_usuarios_actualizar_admin(p_id integer, p_tenant_id integer, p_username character varying, p_nombre character varying, p_apellido character varying, p_email character varying, p_telefono character varying, p_rol_id integer, p_activo boolean) RETURNS TABLE(success boolean)
    LANGUAGE plpgsql
    AS $$
BEGIN
    -- Validar que el rol existe y pertenece al tenant
    IF NOT EXISTS (
        SELECT 1 FROM cfg_roles 
        WHERE cfg_roles.id = p_rol_id 
        AND tenant_id = p_tenant_id
        AND activo = true
    ) THEN
        RAISE EXCEPTION 'Rol no encontrado o no pertenece al tenant';
    END IF;
    
    UPDATE usuarios
    SET username = p_username,
        nombre = p_nombre,
        apellido = p_apellido,
        email = p_email,
        telefono = p_telefono,
        rol_id = p_rol_id,
        activo = p_activo,
        updated_at = CURRENT_TIMESTAMP
    WHERE id = p_id
    AND tenant_id = p_tenant_id;
    
    RETURN QUERY SELECT FOUND AS success;
END;
$$;

--
-- Name: sp_usuarios_cambiar_password(integer, integer, character varying); Type: FUNCTION; Schema: public; Owner: -
--

CREATE FUNCTION public.sp_usuarios_cambiar_password(p_id integer, p_tenant_id integer, p_password_hash character varying) RETURNS TABLE(success boolean)
    LANGUAGE plpgsql
    AS $$
BEGIN
    UPDATE usuarios 
    SET 
        password_hash = p_password_hash,
        updated_at = CURRENT_TIMESTAMP
    WHERE 
        id = p_id 
        AND tenant_id = p_tenant_id
        AND activo = true;
    
    RETURN QUERY SELECT FOUND;
END;
$$;

--
-- Name: sp_usuarios_crear(integer, character varying, character varying, character varying, character varying, character varying, character varying, integer, boolean); Type: FUNCTION; Schema: public; Owner: -
--

CREATE FUNCTION public.sp_usuarios_crear(p_tenant_id integer, p_username character varying, p_password_hash character varying, p_nombre character varying, p_apellido character varying, p_email character varying, p_telefono character varying, p_rol_id integer, p_activo boolean DEFAULT true) RETURNS TABLE(id integer)
    LANGUAGE plpgsql
    AS $$
BEGIN
    -- Validar que el rol existe y pertenece al tenant
    IF NOT EXISTS (
        SELECT 1 FROM cfg_roles 
        WHERE cfg_roles.id = p_rol_id 
        AND tenant_id = p_tenant_id
        AND activo = true
    ) THEN
        RAISE EXCEPTION 'Rol no encontrado o no pertenece al tenant';
    END IF;
    
    RETURN QUERY
    INSERT INTO usuarios (
        tenant_id, username, password_hash, nombre, apellido, 
        email, telefono, rol_id, activo
    )
    VALUES (
        p_tenant_id, p_username, p_password_hash, p_nombre, p_apellido,
        p_email, p_telefono, p_rol_id, p_activo
    )
    RETURNING usuarios.id;
END;
$$;

--
-- Name: sp_usuarios_eliminar(integer, integer); Type: FUNCTION; Schema: public; Owner: -
--

CREATE FUNCTION public.sp_usuarios_eliminar(p_id integer, p_tenant_id integer) RETURNS TABLE(success boolean)
    LANGUAGE plpgsql
    AS $$
BEGIN
    UPDATE usuarios
    SET activo = false,
        updated_at = CURRENT_TIMESTAMP
    WHERE id = p_id
    AND tenant_id = p_tenant_id;
    
    RETURN QUERY SELECT FOUND AS success;
END;
$$;

--
-- Name: sp_usuarios_listar(integer); Type: FUNCTION; Schema: public; Owner: -
--

CREATE FUNCTION public.sp_usuarios_listar(p_tenant_id integer) RETURNS TABLE(id integer, username character varying, nombre character varying, apellido character varying, email character varying, telefono character varying, rol_id integer, rol_nombre character varying, activo boolean, created_at timestamp without time zone)
    LANGUAGE plpgsql
    AS $$
BEGIN
    RETURN QUERY
    SELECT 
        u.id,
        u.username,
        u.nombre,
        u.apellido,
        u.email,
        u.telefono,
        u.rol_id,
        r.nombre as rol_nombre,
        u.activo,
        u.created_at
    FROM usuarios u
    INNER JOIN cfg_roles r ON r.id = u.rol_id
    WHERE u.tenant_id = p_tenant_id
    ORDER BY u.nombre, u.apellido;
END;
$$;

--
-- Name: sp_usuarios_obtener_password_hash(integer, integer); Type: FUNCTION; Schema: public; Owner: -
--

CREATE FUNCTION public.sp_usuarios_obtener_password_hash(p_id integer, p_tenant_id integer) RETURNS character varying
    LANGUAGE sql
    AS $$
    SELECT password_hash FROM usuarios WHERE id = p_id AND tenant_id = p_tenant_id AND activo = TRUE;
$$;

--
-- Name: sp_usuarios_obtener_username(integer, integer); Type: FUNCTION; Schema: public; Owner: -
--

CREATE FUNCTION public.sp_usuarios_obtener_username(p_id integer, p_tenant_id integer) RETURNS character varying
    LANGUAGE plpgsql
    AS $$
DECLARE
    v_username VARCHAR;
BEGIN
    SELECT username INTO v_username
    FROM usuarios
    WHERE id = p_id
    AND tenant_id = p_tenant_id
    LIMIT 1;
    
    RETURN v_username;
END;
$$;

--
-- Name: FUNCTION sp_usuarios_obtener_username(p_id integer, p_tenant_id integer); Type: COMMENT; Schema: public; Owner: -
--

COMMENT ON FUNCTION public.sp_usuarios_obtener_username(p_id integer, p_tenant_id integer) IS 'Obtiene el username de un usuario por su ID y tenant_id. Retorna NULL si no se encuentra el usuario.';

--
-- Name: sp_verificar_permiso(integer, integer, character varying, character varying); Type: FUNCTION; Schema: public; Owner: -
--

CREATE FUNCTION public.sp_verificar_permiso(p_rol_id integer, p_tenant_id integer, p_modulo character varying, p_accion character varying) RETURNS boolean
    LANGUAGE plpgsql
    AS $$
DECLARE
    v_es_super_admin BOOLEAN;
    v_tiene_permiso BOOLEAN;
BEGIN
    -- Verificar si es super admin
    SELECT es_super_admin INTO v_es_super_admin
    FROM cfg_roles
    WHERE id = p_rol_id 
    AND tenant_id = p_tenant_id
    AND activo = true;
    
    -- Super admin tiene todos los permisos
    IF v_es_super_admin THEN
        RETURN true;
    END IF;
    
    -- Verificar permiso específico
    SELECT EXISTS (
        SELECT 1 
        FROM cfg_rol_permisos
        WHERE rol_id = p_rol_id
        AND tenant_id = p_tenant_id
        AND modulo = p_modulo
        AND accion = p_accion
    ) INTO v_tiene_permiso;
    
    RETURN v_tiene_permiso;
END;
$$;

--
-- Name: FUNCTION sp_verificar_permiso(p_rol_id integer, p_tenant_id integer, p_modulo character varying, p_accion character varying); Type: COMMENT; Schema: public; Owner: -
--

COMMENT ON FUNCTION public.sp_verificar_permiso(p_rol_id integer, p_tenant_id integer, p_modulo character varying, p_accion character varying) IS 'Verifica si un rol tiene un permiso específico en un tenant';

--
-- Name: sp_verificar_super_admin(integer, integer); Type: FUNCTION; Schema: public; Owner: -
--

CREATE FUNCTION public.sp_verificar_super_admin(p_usuario_id integer, p_tenant_id integer) RETURNS boolean
    LANGUAGE plpgsql
    AS $$
DECLARE
    v_es_super_admin BOOLEAN;
BEGIN
    SELECT r.es_super_admin INTO v_es_super_admin
    FROM usuarios u
    INNER JOIN cfg_roles r ON r.id = u.rol_id
    WHERE u.id = p_usuario_id
      AND u.tenant_id = p_tenant_id
      AND r.tenant_id = p_tenant_id
      AND u.activo = true
      AND r.activo = true
    LIMIT 1;
    
    RETURN COALESCE(v_es_super_admin, false);
END;
$$;

--
-- Name: FUNCTION sp_verificar_super_admin(p_usuario_id integer, p_tenant_id integer); Type: COMMENT; Schema: public; Owner: -
--

COMMENT ON FUNCTION public.sp_verificar_super_admin(p_usuario_id integer, p_tenant_id integer) IS 'Verifica si un usuario es super administrador.';

--
-- Name: update_updated_at_column(); Type: FUNCTION; Schema: public; Owner: -
--

CREATE FUNCTION public.update_updated_at_column() RETURNS trigger
    LANGUAGE plpgsql
    AS $$
BEGIN
    NEW.updated_at = CURRENT_TIMESTAMP;
    RETURN NEW;
END;
$$;

--
-- Name: usuarios_updated_at(); Type: FUNCTION; Schema: public; Owner: -
--

CREATE FUNCTION public.usuarios_updated_at() RETURNS trigger
    LANGUAGE plpgsql
    AS $$
BEGIN
    NEW.updated_at = CURRENT_TIMESTAMP;
    RETURN NEW;
END;
$$;

SET default_tablespace = '';

SET default_table_access_method = heap;

--
-- Name: cfg_api; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.cfg_api (
    id integer NOT NULL,
    nombre character varying(50) NOT NULL,
    descripcion text,
    url character varying(200) NOT NULL,
    timeout integer DEFAULT 30000,
    retries integer DEFAULT 3,
    activo boolean DEFAULT true,
    created_at timestamp without time zone DEFAULT CURRENT_TIMESTAMP,
    updated_at timestamp without time zone DEFAULT CURRENT_TIMESTAMP
);

--
-- Name: cfg_api_id_seq; Type: SEQUENCE; Schema: public; Owner: -
--

CREATE SEQUENCE public.cfg_api_id_seq
    AS integer
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;

--
-- Name: cfg_api_id_seq; Type: SEQUENCE OWNED BY; Schema: public; Owner: -
--

ALTER SEQUENCE public.cfg_api_id_seq OWNED BY public.cfg_api.id;

--
-- Name: cfg_botones; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.cfg_botones (
    id integer NOT NULL,
    codigo character varying(50) NOT NULL,
    nombre character varying(100) NOT NULL,
    icono character varying(100),
    clase character varying(50) DEFAULT 'btn-secondary'::character varying,
    contexto character varying(20) NOT NULL,
    requiere_confirmacion boolean DEFAULT false,
    descripcion text,
    orden integer DEFAULT 0,
    activo boolean DEFAULT true,
    created_at timestamp without time zone DEFAULT CURRENT_TIMESTAMP,
    updated_at timestamp without time zone DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT cfg_botones_contexto_check CHECK (((contexto)::text = ANY ((ARRAY['tabla'::character varying, 'modal'::character varying, 'global'::character varying])::text[])))
);

--
-- Name: cfg_botones_id_seq; Type: SEQUENCE; Schema: public; Owner: -
--

CREATE SEQUENCE public.cfg_botones_id_seq
    AS integer
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;

--
-- Name: cfg_botones_id_seq; Type: SEQUENCE OWNED BY; Schema: public; Owner: -
--

ALTER SEQUENCE public.cfg_botones_id_seq OWNED BY public.cfg_botones.id;

--
-- Name: cfg_estructura_menu; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.cfg_estructura_menu (
    id integer NOT NULL,
    tenant_id integer NOT NULL,
    codigo character varying(50) NOT NULL,
    nombre character varying(100) NOT NULL,
    icono character varying(100),
    descripcion text,
    es_grupo boolean DEFAULT false,
    grupo_padre_id integer,
    modulo_id integer,
    orden integer DEFAULT 0,
    activo boolean DEFAULT true,
    created_at timestamp without time zone DEFAULT CURRENT_TIMESTAMP,
    updated_at timestamp without time zone DEFAULT CURRENT_TIMESTAMP
);

--
-- Name: cfg_estructura_menu_id_seq; Type: SEQUENCE; Schema: public; Owner: -
--

CREATE SEQUENCE public.cfg_estructura_menu_id_seq
    AS integer
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;

--
-- Name: cfg_estructura_menu_id_seq; Type: SEQUENCE OWNED BY; Schema: public; Owner: -
--

ALTER SEQUENCE public.cfg_estructura_menu_id_seq OWNED BY public.cfg_estructura_menu.id;

--
-- Name: cfg_filtros; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.cfg_filtros (
    id integer NOT NULL,
    tenant_id integer NOT NULL,
    modulo character varying(100) NOT NULL,
    nombre character varying(60) NOT NULL,
    condiciones jsonb NOT NULL,
    usuario_id integer,
    compartido boolean DEFAULT false NOT NULL,
    created_at timestamp without time zone DEFAULT CURRENT_TIMESTAMP NOT NULL,
    updated_at timestamp without time zone DEFAULT CURRENT_TIMESTAMP NOT NULL,
    vista jsonb DEFAULT '{}'::jsonb NOT NULL
);

--
-- Name: cfg_filtros_id_seq; Type: SEQUENCE; Schema: public; Owner: -
--

CREATE SEQUENCE public.cfg_filtros_id_seq
    AS integer
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;

--
-- Name: cfg_filtros_id_seq; Type: SEQUENCE OWNED BY; Schema: public; Owner: -
--

ALTER SEQUENCE public.cfg_filtros_id_seq OWNED BY public.cfg_filtros.id;

--
-- Name: cfg_filtros_inicial; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.cfg_filtros_inicial (
    usuario_id integer NOT NULL,
    modulo character varying(100) NOT NULL,
    filtro_id integer NOT NULL
);

--
-- Name: cfg_modulo_acciones; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.cfg_modulo_acciones (
    id integer NOT NULL,
    tenant_id integer NOT NULL,
    modulo_id integer NOT NULL,
    boton_id integer NOT NULL,
    orden integer DEFAULT 0,
    activo boolean DEFAULT true,
    created_at timestamp without time zone DEFAULT CURRENT_TIMESTAMP
);

--
-- Name: cfg_modulo_acciones_id_seq; Type: SEQUENCE; Schema: public; Owner: -
--

CREATE SEQUENCE public.cfg_modulo_acciones_id_seq
    AS integer
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;

--
-- Name: cfg_modulo_acciones_id_seq; Type: SEQUENCE OWNED BY; Schema: public; Owner: -
--

ALTER SEQUENCE public.cfg_modulo_acciones_id_seq OWNED BY public.cfg_modulo_acciones.id;

--
-- Name: cfg_modulo_columnas_formulario; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.cfg_modulo_columnas_formulario (
    id integer NOT NULL,
    tenant_id integer NOT NULL,
    modulo_id integer NOT NULL,
    nombre character varying(100) NOT NULL,
    label character varying(200) NOT NULL,
    tipo character varying(50) NOT NULL,
    requerido boolean DEFAULT false,
    readonly boolean DEFAULT false,
    placeholder text,
    valor_defecto text,
    opciones json,
    validaciones json,
    orden integer DEFAULT 0,
    ancho_columnas integer DEFAULT 1,
    fila_nueva boolean DEFAULT false,
    activo boolean DEFAULT true,
    created_at timestamp without time zone DEFAULT CURRENT_TIMESTAMP,
    updated_at timestamp without time zone DEFAULT CURRENT_TIMESTAMP
);

--
-- Name: cfg_modulo_columnas_formulario_id_seq; Type: SEQUENCE; Schema: public; Owner: -
--

CREATE SEQUENCE public.cfg_modulo_columnas_formulario_id_seq
    AS integer
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;

--
-- Name: cfg_modulo_columnas_formulario_id_seq; Type: SEQUENCE OWNED BY; Schema: public; Owner: -
--

ALTER SEQUENCE public.cfg_modulo_columnas_formulario_id_seq OWNED BY public.cfg_modulo_columnas_formulario.id;

--
-- Name: cfg_modulo_columnas_tabla; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.cfg_modulo_columnas_tabla (
    id integer NOT NULL,
    tenant_id integer NOT NULL,
    modulo_id integer NOT NULL,
    field character varying(100) NOT NULL,
    title character varying(200) NOT NULL,
    sortable boolean DEFAULT true,
    width integer,
    align character varying(20) DEFAULT 'left'::character varying,
    editable_inline boolean DEFAULT false,
    tipo_editor character varying(50),
    validacion_inline character varying(200),
    orden integer DEFAULT 0,
    activo boolean DEFAULT true,
    created_at timestamp without time zone DEFAULT CURRENT_TIMESTAMP,
    updated_at timestamp without time zone DEFAULT CURRENT_TIMESTAMP
);

--
-- Name: cfg_modulo_columnas_tabla_id_seq; Type: SEQUENCE; Schema: public; Owner: -
--

CREATE SEQUENCE public.cfg_modulo_columnas_tabla_id_seq
    AS integer
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;

--
-- Name: cfg_modulo_columnas_tabla_id_seq; Type: SEQUENCE OWNED BY; Schema: public; Owner: -
--

ALTER SEQUENCE public.cfg_modulo_columnas_tabla_id_seq OWNED BY public.cfg_modulo_columnas_tabla.id;

--
-- Name: cfg_modulo_relaciones_1n; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.cfg_modulo_relaciones_1n (
    id integer NOT NULL,
    tenant_id integer NOT NULL,
    modulo_padre character varying(100) NOT NULL,
    campo_formulario character varying(100) NOT NULL,
    tabla_hija character varying(100) NOT NULL,
    campo_fk character varying(100) NOT NULL,
    campos_seleccion text[],
    order_by character varying(100) DEFAULT 'id'::character varying,
    activo boolean DEFAULT true,
    created_at timestamp without time zone DEFAULT CURRENT_TIMESTAMP
);

--
-- Name: cfg_modulo_relaciones_1n_id_seq; Type: SEQUENCE; Schema: public; Owner: -
--

CREATE SEQUENCE public.cfg_modulo_relaciones_1n_id_seq
    AS integer
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;

--
-- Name: cfg_modulo_relaciones_1n_id_seq; Type: SEQUENCE OWNED BY; Schema: public; Owner: -
--

ALTER SEQUENCE public.cfg_modulo_relaciones_1n_id_seq OWNED BY public.cfg_modulo_relaciones_1n.id;

--
-- Name: cfg_modulo_relaciones_mm; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.cfg_modulo_relaciones_mm (
    id integer NOT NULL,
    tenant_id integer NOT NULL,
    modulo_id integer NOT NULL,
    campo_formulario character varying(100) NOT NULL,
    tabla_intermedia character varying(100) NOT NULL,
    columna_principal character varying(100) NOT NULL,
    columna_relacionada character varying(100) NOT NULL,
    modulo_relacionado character varying(100),
    label character varying(200),
    orden integer DEFAULT 0,
    activo boolean DEFAULT true,
    created_at timestamp without time zone DEFAULT CURRENT_TIMESTAMP
);

--
-- Name: cfg_modulo_relaciones_mm_id_seq; Type: SEQUENCE; Schema: public; Owner: -
--

CREATE SEQUENCE public.cfg_modulo_relaciones_mm_id_seq
    AS integer
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;

--
-- Name: cfg_modulo_relaciones_mm_id_seq; Type: SEQUENCE OWNED BY; Schema: public; Owner: -
--

ALTER SEQUENCE public.cfg_modulo_relaciones_mm_id_seq OWNED BY public.cfg_modulo_relaciones_mm.id;

--
-- Name: cfg_modulos; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.cfg_modulos (
    id integer NOT NULL,
    tenant_id integer NOT NULL,
    codigo character varying(50) NOT NULL,
    singular character varying(100) NOT NULL,
    plural character varying(100) NOT NULL,
    icono character varying(100),
    genero character varying(1) DEFAULT 'M'::character varying,
    descripcion text,
    tab_id character varying(100),
    table_id character varying(100),
    tiene_formulario boolean DEFAULT true,
    orden integer DEFAULT 0,
    activo boolean DEFAULT true,
    created_at timestamp without time zone DEFAULT CURRENT_TIMESTAMP,
    updated_at timestamp without time zone DEFAULT CURRENT_TIMESTAMP,
    sort_field character varying(50) DEFAULT 'id'::character varying,
    sort_order character varying(4) DEFAULT 'desc'::character varying,
    sp jsonb
);

--
-- Name: COLUMN cfg_modulos.sort_field; Type: COMMENT; Schema: public; Owner: -
--

COMMENT ON COLUMN public.cfg_modulos.sort_field IS 'Campo por defecto para ordenar la tabla';

--
-- Name: COLUMN cfg_modulos.sort_order; Type: COMMENT; Schema: public; Owner: -
--

COMMENT ON COLUMN public.cfg_modulos.sort_order IS 'Orden por defecto: asc o desc';

--
-- Name: cfg_modulos_id_seq; Type: SEQUENCE; Schema: public; Owner: -
--

CREATE SEQUENCE public.cfg_modulos_id_seq
    AS integer
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;

--
-- Name: cfg_modulos_id_seq; Type: SEQUENCE OWNED BY; Schema: public; Owner: -
--

ALTER SEQUENCE public.cfg_modulos_id_seq OWNED BY public.cfg_modulos.id;

--
-- Name: cfg_navegacion_items; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.cfg_navegacion_items (
    id integer NOT NULL,
    tenant_id integer NOT NULL,
    tipo character varying(20) NOT NULL,
    nombre character varying(100) NOT NULL,
    icono character varying(100),
    url character varying(200),
    accion character varying(100),
    clase character varying(100),
    es_separador boolean DEFAULT false,
    orden integer DEFAULT 0,
    activo boolean DEFAULT true,
    created_at timestamp without time zone DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT cfg_navegacion_items_tipo_check CHECK (((tipo)::text = ANY ((ARRAY['principal'::character varying, 'modulo'::character varying, 'secundario'::character varying, 'usuario'::character varying])::text[])))
);

--
-- Name: cfg_navegacion_items_id_seq; Type: SEQUENCE; Schema: public; Owner: -
--

CREATE SEQUENCE public.cfg_navegacion_items_id_seq
    AS integer
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;

--
-- Name: cfg_navegacion_items_id_seq; Type: SEQUENCE OWNED BY; Schema: public; Owner: -
--

ALTER SEQUENCE public.cfg_navegacion_items_id_seq OWNED BY public.cfg_navegacion_items.id;

--
-- Name: cfg_notificacion_tipos; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.cfg_notificacion_tipos (
    id integer NOT NULL,
    tipo character varying(20) NOT NULL,
    icono character varying(100),
    clase character varying(100),
    titulo character varying(100),
    activo boolean DEFAULT true,
    created_at timestamp without time zone DEFAULT CURRENT_TIMESTAMP
);

--
-- Name: cfg_notificacion_tipos_id_seq; Type: SEQUENCE; Schema: public; Owner: -
--

CREATE SEQUENCE public.cfg_notificacion_tipos_id_seq
    AS integer
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;

--
-- Name: cfg_notificacion_tipos_id_seq; Type: SEQUENCE OWNED BY; Schema: public; Owner: -
--

ALTER SEQUENCE public.cfg_notificacion_tipos_id_seq OWNED BY public.cfg_notificacion_tipos.id;

--
-- Name: cfg_rol_permisos; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.cfg_rol_permisos (
    id integer NOT NULL,
    tenant_id integer NOT NULL,
    rol_id integer NOT NULL,
    modulo character varying(50) NOT NULL,
    accion character varying(50) NOT NULL,
    created_at timestamp without time zone DEFAULT CURRENT_TIMESTAMP
);

--
-- Name: cfg_rol_permisos_id_seq; Type: SEQUENCE; Schema: public; Owner: -
--

CREATE SEQUENCE public.cfg_rol_permisos_id_seq
    AS integer
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;

--
-- Name: cfg_rol_permisos_id_seq; Type: SEQUENCE OWNED BY; Schema: public; Owner: -
--

ALTER SEQUENCE public.cfg_rol_permisos_id_seq OWNED BY public.cfg_rol_permisos.id;

--
-- Name: cfg_roles; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.cfg_roles (
    id integer NOT NULL,
    tenant_id integer NOT NULL,
    codigo character varying(50) NOT NULL,
    nombre character varying(100) NOT NULL,
    descripcion text,
    es_super_admin boolean DEFAULT false,
    activo boolean DEFAULT true,
    created_at timestamp without time zone DEFAULT CURRENT_TIMESTAMP,
    updated_at timestamp without time zone DEFAULT CURRENT_TIMESTAMP
);

--
-- Name: cfg_roles_id_seq; Type: SEQUENCE; Schema: public; Owner: -
--

CREATE SEQUENCE public.cfg_roles_id_seq
    AS integer
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;

--
-- Name: cfg_roles_id_seq; Type: SEQUENCE OWNED BY; Schema: public; Owner: -
--

ALTER SEQUENCE public.cfg_roles_id_seq OWNED BY public.cfg_roles.id;

--
-- Name: cfg_sistema; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.cfg_sistema (
    id integer NOT NULL,
    tenant_id integer NOT NULL,
    clave character varying(200) NOT NULL,
    valor text,
    descripcion text,
    tipo_dato character varying(20),
    activo boolean DEFAULT true,
    created_at timestamp without time zone DEFAULT CURRENT_TIMESTAMP,
    updated_at timestamp without time zone DEFAULT CURRENT_TIMESTAMP
);

--
-- Name: TABLE cfg_sistema; Type: COMMENT; Schema: public; Owner: -
--

COMMENT ON TABLE public.cfg_sistema IS 'Configuración centralizada del sistema. tenant_id identifica a cada tenant';

--
-- Name: cfg_sistema_id_seq; Type: SEQUENCE; Schema: public; Owner: -
--

CREATE SEQUENCE public.cfg_sistema_id_seq
    AS integer
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;

--
-- Name: cfg_sistema_id_seq; Type: SEQUENCE OWNED BY; Schema: public; Owner: -
--

ALTER SEQUENCE public.cfg_sistema_id_seq OWNED BY public.cfg_sistema.id;

--
-- Name: cfg_textos_sistema; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.cfg_textos_sistema (
    id integer NOT NULL,
    tenant_id integer NOT NULL,
    clave character varying(200) NOT NULL,
    valor text NOT NULL,
    idioma character varying(5) DEFAULT 'es'::character varying,
    categoria character varying(50),
    activo boolean DEFAULT true,
    created_at timestamp without time zone DEFAULT CURRENT_TIMESTAMP,
    updated_at timestamp without time zone DEFAULT CURRENT_TIMESTAMP,
    descripcion character varying(255)
);

--
-- Name: cfg_textos_sistema_id_seq; Type: SEQUENCE; Schema: public; Owner: -
--

CREATE SEQUENCE public.cfg_textos_sistema_id_seq
    AS integer
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;

--
-- Name: cfg_textos_sistema_id_seq; Type: SEQUENCE OWNED BY; Schema: public; Owner: -
--

ALTER SEQUENCE public.cfg_textos_sistema_id_seq OWNED BY public.cfg_textos_sistema.id;

--
-- Name: cfg_validaciones_globales; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.cfg_validaciones_globales (
    id integer NOT NULL,
    codigo character varying(50) NOT NULL,
    patron character varying(500),
    mensaje character varying(500) NOT NULL,
    configuracion json,
    activo boolean DEFAULT true,
    created_at timestamp without time zone DEFAULT CURRENT_TIMESTAMP
);

--
-- Name: cfg_validaciones_globales_id_seq; Type: SEQUENCE; Schema: public; Owner: -
--

CREATE SEQUENCE public.cfg_validaciones_globales_id_seq
    AS integer
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;

--
-- Name: cfg_validaciones_globales_id_seq; Type: SEQUENCE OWNED BY; Schema: public; Owner: -
--

ALTER SEQUENCE public.cfg_validaciones_globales_id_seq OWNED BY public.cfg_validaciones_globales.id;

--
-- Name: password_resets; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.password_resets (
    id integer NOT NULL,
    token_hash character(64) NOT NULL,
    usuario_id integer NOT NULL,
    tenant_id integer NOT NULL,
    creado timestamp with time zone DEFAULT now() NOT NULL,
    expira timestamp with time zone NOT NULL,
    usado timestamp with time zone,
    ip character varying(64)
);

--
-- Name: password_resets_id_seq; Type: SEQUENCE; Schema: public; Owner: -
--

CREATE SEQUENCE public.password_resets_id_seq
    AS integer
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;

--
-- Name: password_resets_id_seq; Type: SEQUENCE OWNED BY; Schema: public; Owner: -
--

ALTER SEQUENCE public.password_resets_id_seq OWNED BY public.password_resets.id;

--
-- Name: sesiones; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.sesiones (
    id integer NOT NULL,
    token_hash character(64) NOT NULL,
    usuario_id integer NOT NULL,
    tenant_id integer NOT NULL,
    recordar boolean DEFAULT false NOT NULL,
    duracion interval NOT NULL,
    creada timestamp with time zone DEFAULT now() NOT NULL,
    ultimo_uso timestamp with time zone DEFAULT now() NOT NULL,
    expira timestamp with time zone NOT NULL,
    cerrada timestamp with time zone,
    ip character varying(64),
    user_agent character varying(255)
);

--
-- Name: sesiones_id_seq; Type: SEQUENCE; Schema: public; Owner: -
--

CREATE SEQUENCE public.sesiones_id_seq
    AS integer
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;

--
-- Name: sesiones_id_seq; Type: SEQUENCE OWNED BY; Schema: public; Owner: -
--

ALTER SEQUENCE public.sesiones_id_seq OWNED BY public.sesiones.id;

--
-- Name: usuarios; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.usuarios (
    id integer NOT NULL,
    tenant_id integer NOT NULL,
    username character varying(50) NOT NULL,
    password_hash character varying(255) NOT NULL,
    nombre character varying(100) NOT NULL,
    apellido character varying(100) NOT NULL,
    email character varying(100),
    telefono character varying(20),
    rol_id integer NOT NULL,
    activo boolean DEFAULT true,
    created_at timestamp without time zone DEFAULT CURRENT_TIMESTAMP,
    updated_at timestamp without time zone DEFAULT CURRENT_TIMESTAMP
);

--
-- Name: TABLE usuarios; Type: COMMENT; Schema: public; Owner: -
--

COMMENT ON TABLE public.usuarios IS 'Usuarios del sistema con soporte multi-tenant. tenant_id se valida en aplicación';

--
-- Name: COLUMN usuarios.tenant_id; Type: COMMENT; Schema: public; Owner: -
--

COMMENT ON COLUMN public.usuarios.tenant_id IS 'ID del tenant - debe existir en cfg_sistema pero no hay FK por diseño de cfg_sistema';

--
-- Name: usuarios_id_seq; Type: SEQUENCE; Schema: public; Owner: -
--

CREATE SEQUENCE public.usuarios_id_seq
    AS integer
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;

--
-- Name: usuarios_id_seq; Type: SEQUENCE OWNED BY; Schema: public; Owner: -
--

ALTER SEQUENCE public.usuarios_id_seq OWNED BY public.usuarios.id;

--
-- Name: cfg_api id; Type: DEFAULT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.cfg_api ALTER COLUMN id SET DEFAULT nextval('public.cfg_api_id_seq'::regclass);

--
-- Name: cfg_botones id; Type: DEFAULT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.cfg_botones ALTER COLUMN id SET DEFAULT nextval('public.cfg_botones_id_seq'::regclass);

--
-- Name: cfg_estructura_menu id; Type: DEFAULT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.cfg_estructura_menu ALTER COLUMN id SET DEFAULT nextval('public.cfg_estructura_menu_id_seq'::regclass);

--
-- Name: cfg_filtros id; Type: DEFAULT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.cfg_filtros ALTER COLUMN id SET DEFAULT nextval('public.cfg_filtros_id_seq'::regclass);

--
-- Name: cfg_modulo_acciones id; Type: DEFAULT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.cfg_modulo_acciones ALTER COLUMN id SET DEFAULT nextval('public.cfg_modulo_acciones_id_seq'::regclass);

--
-- Name: cfg_modulo_columnas_formulario id; Type: DEFAULT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.cfg_modulo_columnas_formulario ALTER COLUMN id SET DEFAULT nextval('public.cfg_modulo_columnas_formulario_id_seq'::regclass);

--
-- Name: cfg_modulo_columnas_tabla id; Type: DEFAULT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.cfg_modulo_columnas_tabla ALTER COLUMN id SET DEFAULT nextval('public.cfg_modulo_columnas_tabla_id_seq'::regclass);

--
-- Name: cfg_modulo_relaciones_1n id; Type: DEFAULT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.cfg_modulo_relaciones_1n ALTER COLUMN id SET DEFAULT nextval('public.cfg_modulo_relaciones_1n_id_seq'::regclass);

--
-- Name: cfg_modulo_relaciones_mm id; Type: DEFAULT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.cfg_modulo_relaciones_mm ALTER COLUMN id SET DEFAULT nextval('public.cfg_modulo_relaciones_mm_id_seq'::regclass);

--
-- Name: cfg_modulos id; Type: DEFAULT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.cfg_modulos ALTER COLUMN id SET DEFAULT nextval('public.cfg_modulos_id_seq'::regclass);

--
-- Name: cfg_navegacion_items id; Type: DEFAULT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.cfg_navegacion_items ALTER COLUMN id SET DEFAULT nextval('public.cfg_navegacion_items_id_seq'::regclass);

--
-- Name: cfg_notificacion_tipos id; Type: DEFAULT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.cfg_notificacion_tipos ALTER COLUMN id SET DEFAULT nextval('public.cfg_notificacion_tipos_id_seq'::regclass);

--
-- Name: cfg_rol_permisos id; Type: DEFAULT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.cfg_rol_permisos ALTER COLUMN id SET DEFAULT nextval('public.cfg_rol_permisos_id_seq'::regclass);

--
-- Name: cfg_roles id; Type: DEFAULT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.cfg_roles ALTER COLUMN id SET DEFAULT nextval('public.cfg_roles_id_seq'::regclass);

--
-- Name: cfg_sistema id; Type: DEFAULT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.cfg_sistema ALTER COLUMN id SET DEFAULT nextval('public.cfg_sistema_id_seq'::regclass);

--
-- Name: cfg_textos_sistema id; Type: DEFAULT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.cfg_textos_sistema ALTER COLUMN id SET DEFAULT nextval('public.cfg_textos_sistema_id_seq'::regclass);

--
-- Name: cfg_validaciones_globales id; Type: DEFAULT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.cfg_validaciones_globales ALTER COLUMN id SET DEFAULT nextval('public.cfg_validaciones_globales_id_seq'::regclass);

--
-- Name: password_resets id; Type: DEFAULT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.password_resets ALTER COLUMN id SET DEFAULT nextval('public.password_resets_id_seq'::regclass);

--
-- Name: sesiones id; Type: DEFAULT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.sesiones ALTER COLUMN id SET DEFAULT nextval('public.sesiones_id_seq'::regclass);

--
-- Name: usuarios id; Type: DEFAULT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.usuarios ALTER COLUMN id SET DEFAULT nextval('public.usuarios_id_seq'::regclass);

--
-- Name: cfg_api cfg_api_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.cfg_api
    ADD CONSTRAINT cfg_api_pkey PRIMARY KEY (id);

--
-- Name: cfg_botones cfg_botones_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.cfg_botones
    ADD CONSTRAINT cfg_botones_pkey PRIMARY KEY (id);

--
-- Name: cfg_estructura_menu cfg_estructura_menu_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.cfg_estructura_menu
    ADD CONSTRAINT cfg_estructura_menu_pkey PRIMARY KEY (id);

--
-- Name: cfg_filtros_inicial cfg_filtros_inicial_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.cfg_filtros_inicial
    ADD CONSTRAINT cfg_filtros_inicial_pkey PRIMARY KEY (usuario_id, modulo);

--
-- Name: cfg_filtros cfg_filtros_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.cfg_filtros
    ADD CONSTRAINT cfg_filtros_pkey PRIMARY KEY (id);

--
-- Name: cfg_modulo_acciones cfg_modulo_acciones_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.cfg_modulo_acciones
    ADD CONSTRAINT cfg_modulo_acciones_pkey PRIMARY KEY (id);

--
-- Name: cfg_modulo_columnas_formulario cfg_modulo_columnas_formulario_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.cfg_modulo_columnas_formulario
    ADD CONSTRAINT cfg_modulo_columnas_formulario_pkey PRIMARY KEY (id);

--
-- Name: cfg_modulo_columnas_tabla cfg_modulo_columnas_tabla_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.cfg_modulo_columnas_tabla
    ADD CONSTRAINT cfg_modulo_columnas_tabla_pkey PRIMARY KEY (id);

--
-- Name: cfg_modulo_relaciones_1n cfg_modulo_relaciones_1n_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.cfg_modulo_relaciones_1n
    ADD CONSTRAINT cfg_modulo_relaciones_1n_pkey PRIMARY KEY (id);

--
-- Name: cfg_modulo_relaciones_mm cfg_modulo_relaciones_mm_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.cfg_modulo_relaciones_mm
    ADD CONSTRAINT cfg_modulo_relaciones_mm_pkey PRIMARY KEY (id);

--
-- Name: cfg_modulos cfg_modulos_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.cfg_modulos
    ADD CONSTRAINT cfg_modulos_pkey PRIMARY KEY (id);

--
-- Name: cfg_navegacion_items cfg_navegacion_items_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.cfg_navegacion_items
    ADD CONSTRAINT cfg_navegacion_items_pkey PRIMARY KEY (id);

--
-- Name: cfg_notificacion_tipos cfg_notificacion_tipos_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.cfg_notificacion_tipos
    ADD CONSTRAINT cfg_notificacion_tipos_pkey PRIMARY KEY (id);

--
-- Name: cfg_rol_permisos cfg_rol_permisos_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.cfg_rol_permisos
    ADD CONSTRAINT cfg_rol_permisos_pkey PRIMARY KEY (id);

--
-- Name: cfg_roles cfg_roles_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.cfg_roles
    ADD CONSTRAINT cfg_roles_pkey PRIMARY KEY (id);

--
-- Name: cfg_sistema cfg_sistema_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.cfg_sistema
    ADD CONSTRAINT cfg_sistema_pkey PRIMARY KEY (id);

--
-- Name: cfg_textos_sistema cfg_textos_sistema_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.cfg_textos_sistema
    ADD CONSTRAINT cfg_textos_sistema_pkey PRIMARY KEY (id);

--
-- Name: cfg_validaciones_globales cfg_validaciones_globales_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.cfg_validaciones_globales
    ADD CONSTRAINT cfg_validaciones_globales_pkey PRIMARY KEY (id);

--
-- Name: password_resets password_resets_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.password_resets
    ADD CONSTRAINT password_resets_pkey PRIMARY KEY (id);

--
-- Name: password_resets password_resets_token_hash_key; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.password_resets
    ADD CONSTRAINT password_resets_token_hash_key UNIQUE (token_hash);

--
-- Name: sesiones sesiones_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.sesiones
    ADD CONSTRAINT sesiones_pkey PRIMARY KEY (id);

--
-- Name: sesiones sesiones_token_hash_key; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.sesiones
    ADD CONSTRAINT sesiones_token_hash_key UNIQUE (token_hash);

--
-- Name: cfg_modulos uk_cfg_modulos_codigo_tenant; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.cfg_modulos
    ADD CONSTRAINT uk_cfg_modulos_codigo_tenant UNIQUE (codigo, tenant_id);

--
-- Name: cfg_roles uk_cfg_roles_codigo_tenant; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.cfg_roles
    ADD CONSTRAINT uk_cfg_roles_codigo_tenant UNIQUE (codigo, tenant_id);

--
-- Name: cfg_rol_permisos uk_cfg_rp_rol_modulo_accion; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.cfg_rol_permisos
    ADD CONSTRAINT uk_cfg_rp_rol_modulo_accion UNIQUE (rol_id, modulo, accion);

--
-- Name: cfg_sistema uk_cfg_sistema_clave_tenant; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.cfg_sistema
    ADD CONSTRAINT uk_cfg_sistema_clave_tenant UNIQUE (clave, tenant_id);

--
-- Name: cfg_textos_sistema uk_cfg_ts_clave_idioma_tenant; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.cfg_textos_sistema
    ADD CONSTRAINT uk_cfg_ts_clave_idioma_tenant UNIQUE (clave, idioma, tenant_id);

--
-- Name: usuarios uk_usuarios_email_tenant; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.usuarios
    ADD CONSTRAINT uk_usuarios_email_tenant UNIQUE (email, tenant_id);

--
-- Name: usuarios uk_usuarios_username_tenant; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.usuarios
    ADD CONSTRAINT uk_usuarios_username_tenant UNIQUE (username, tenant_id);

--
-- Name: usuarios usuarios_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.usuarios
    ADD CONSTRAINT usuarios_pkey PRIMARY KEY (id);

--
-- Name: cfg_api_nombre_idx; Type: INDEX; Schema: public; Owner: -
--

CREATE UNIQUE INDEX cfg_api_nombre_idx ON public.cfg_api USING btree (nombre);

--
-- Name: cfg_botones_codigo_idx; Type: INDEX; Schema: public; Owner: -
--

CREATE UNIQUE INDEX cfg_botones_codigo_idx ON public.cfg_botones USING btree (codigo);

--
-- Name: cfg_notificacion_tipos_tipo_idx; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX cfg_notificacion_tipos_tipo_idx ON public.cfg_notificacion_tipos USING btree (tipo);

--
-- Name: cfg_validaciones_globales_codigo_idx; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX cfg_validaciones_globales_codigo_idx ON public.cfg_validaciones_globales USING btree (codigo);

--
-- Name: idx_cfg_em_tenant; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX idx_cfg_em_tenant ON public.cfg_estructura_menu USING btree (tenant_id);

--
-- Name: idx_cfg_em_tenant_codigo; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX idx_cfg_em_tenant_codigo ON public.cfg_estructura_menu USING btree (tenant_id, codigo);

--
-- Name: idx_cfg_filtros_modulo; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX idx_cfg_filtros_modulo ON public.cfg_filtros USING btree (tenant_id, modulo);

--
-- Name: idx_cfg_ma_modulo; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX idx_cfg_ma_modulo ON public.cfg_modulo_acciones USING btree (modulo_id);

--
-- Name: idx_cfg_ma_tenant; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX idx_cfg_ma_tenant ON public.cfg_modulo_acciones USING btree (tenant_id);

--
-- Name: idx_cfg_ma_tenant_modulo; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX idx_cfg_ma_tenant_modulo ON public.cfg_modulo_acciones USING btree (tenant_id, modulo_id);

--
-- Name: idx_cfg_mcf_modulo; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX idx_cfg_mcf_modulo ON public.cfg_modulo_columnas_formulario USING btree (modulo_id);

--
-- Name: idx_cfg_mcf_tenant; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX idx_cfg_mcf_tenant ON public.cfg_modulo_columnas_formulario USING btree (tenant_id);

--
-- Name: idx_cfg_mcf_tenant_modulo; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX idx_cfg_mcf_tenant_modulo ON public.cfg_modulo_columnas_formulario USING btree (tenant_id, modulo_id);

--
-- Name: idx_cfg_mct_modulo; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX idx_cfg_mct_modulo ON public.cfg_modulo_columnas_tabla USING btree (modulo_id);

--
-- Name: idx_cfg_mct_tenant; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX idx_cfg_mct_tenant ON public.cfg_modulo_columnas_tabla USING btree (tenant_id);

--
-- Name: idx_cfg_mct_tenant_modulo; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX idx_cfg_mct_tenant_modulo ON public.cfg_modulo_columnas_tabla USING btree (tenant_id, modulo_id);

--
-- Name: idx_cfg_modulos_tenant; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX idx_cfg_modulos_tenant ON public.cfg_modulos USING btree (tenant_id);

--
-- Name: idx_cfg_modulos_tenant_codigo; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX idx_cfg_modulos_tenant_codigo ON public.cfg_modulos USING btree (tenant_id, codigo);

--
-- Name: idx_cfg_mrm_modulo; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX idx_cfg_mrm_modulo ON public.cfg_modulo_relaciones_mm USING btree (modulo_id);

--
-- Name: idx_cfg_mrm_tenant; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX idx_cfg_mrm_tenant ON public.cfg_modulo_relaciones_mm USING btree (tenant_id);

--
-- Name: idx_cfg_mrm_tenant_modulo; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX idx_cfg_mrm_tenant_modulo ON public.cfg_modulo_relaciones_mm USING btree (tenant_id, modulo_id);

--
-- Name: idx_cfg_ni_tenant; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX idx_cfg_ni_tenant ON public.cfg_navegacion_items USING btree (tenant_id);

--
-- Name: idx_cfg_ni_tenant_tipo; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX idx_cfg_ni_tenant_tipo ON public.cfg_navegacion_items USING btree (tenant_id, tipo);

--
-- Name: idx_cfg_r1n_tenant; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX idx_cfg_r1n_tenant ON public.cfg_modulo_relaciones_1n USING btree (tenant_id);

--
-- Name: idx_cfg_r1n_tenant_modulo; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX idx_cfg_r1n_tenant_modulo ON public.cfg_modulo_relaciones_1n USING btree (tenant_id, modulo_padre);

--
-- Name: idx_cfg_roles_tenant; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX idx_cfg_roles_tenant ON public.cfg_roles USING btree (tenant_id);

--
-- Name: idx_cfg_roles_tenant_codigo; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX idx_cfg_roles_tenant_codigo ON public.cfg_roles USING btree (tenant_id, codigo);

--
-- Name: idx_cfg_rp_rol; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX idx_cfg_rp_rol ON public.cfg_rol_permisos USING btree (rol_id);

--
-- Name: idx_cfg_rp_tenant; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX idx_cfg_rp_tenant ON public.cfg_rol_permisos USING btree (tenant_id);

--
-- Name: idx_cfg_rp_tenant_rol; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX idx_cfg_rp_tenant_rol ON public.cfg_rol_permisos USING btree (tenant_id, rol_id);

--
-- Name: idx_cfg_sistema_tenant; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX idx_cfg_sistema_tenant ON public.cfg_sistema USING btree (tenant_id);

--
-- Name: idx_cfg_sistema_tenant_clave; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX idx_cfg_sistema_tenant_clave ON public.cfg_sistema USING btree (tenant_id, clave);

--
-- Name: idx_cfg_ts_tenant; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX idx_cfg_ts_tenant ON public.cfg_textos_sistema USING btree (tenant_id);

--
-- Name: idx_cfg_ts_tenant_clave; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX idx_cfg_ts_tenant_clave ON public.cfg_textos_sistema USING btree (tenant_id, clave);

--
-- Name: idx_password_resets_usuario; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX idx_password_resets_usuario ON public.password_resets USING btree (usuario_id, creado);

--
-- Name: idx_sesiones_expira; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX idx_sesiones_expira ON public.sesiones USING btree (expira);

--
-- Name: idx_sesiones_usuario; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX idx_sesiones_usuario ON public.sesiones USING btree (usuario_id, tenant_id);

--
-- Name: idx_usuarios_rol; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX idx_usuarios_rol ON public.usuarios USING btree (rol_id);

--
-- Name: idx_usuarios_tenant; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX idx_usuarios_tenant ON public.usuarios USING btree (tenant_id);

--
-- Name: idx_usuarios_tenant_activo; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX idx_usuarios_tenant_activo ON public.usuarios USING btree (tenant_id, activo);

--
-- Name: idx_usuarios_tenant_username; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX idx_usuarios_tenant_username ON public.usuarios USING btree (tenant_id, username);

--
-- Name: cfg_api trg_cfg_api_updated_at; Type: TRIGGER; Schema: public; Owner: -
--

CREATE TRIGGER trg_cfg_api_updated_at BEFORE UPDATE ON public.cfg_api FOR EACH ROW EXECUTE FUNCTION public.update_updated_at_column();

--
-- Name: cfg_botones trg_cfg_botones_updated_at; Type: TRIGGER; Schema: public; Owner: -
--

CREATE TRIGGER trg_cfg_botones_updated_at BEFORE UPDATE ON public.cfg_botones FOR EACH ROW EXECUTE FUNCTION public.update_updated_at_column();

--
-- Name: cfg_estructura_menu trg_cfg_em_updated_at; Type: TRIGGER; Schema: public; Owner: -
--

CREATE TRIGGER trg_cfg_em_updated_at BEFORE UPDATE ON public.cfg_estructura_menu FOR EACH ROW EXECUTE FUNCTION public.update_updated_at_column();

--
-- Name: cfg_modulo_columnas_formulario trg_cfg_mcf_updated_at; Type: TRIGGER; Schema: public; Owner: -
--

CREATE TRIGGER trg_cfg_mcf_updated_at BEFORE UPDATE ON public.cfg_modulo_columnas_formulario FOR EACH ROW EXECUTE FUNCTION public.update_updated_at_column();

--
-- Name: cfg_modulo_columnas_tabla trg_cfg_mct_updated_at; Type: TRIGGER; Schema: public; Owner: -
--

CREATE TRIGGER trg_cfg_mct_updated_at BEFORE UPDATE ON public.cfg_modulo_columnas_tabla FOR EACH ROW EXECUTE FUNCTION public.update_updated_at_column();

--
-- Name: cfg_modulos trg_cfg_modulos_updated_at; Type: TRIGGER; Schema: public; Owner: -
--

CREATE TRIGGER trg_cfg_modulos_updated_at BEFORE UPDATE ON public.cfg_modulos FOR EACH ROW EXECUTE FUNCTION public.update_updated_at_column();

--
-- Name: cfg_roles trg_cfg_roles_updated_at; Type: TRIGGER; Schema: public; Owner: -
--

CREATE TRIGGER trg_cfg_roles_updated_at BEFORE UPDATE ON public.cfg_roles FOR EACH ROW EXECUTE FUNCTION public.update_updated_at_column();

--
-- Name: cfg_sistema trg_cfg_sistema_updated_at; Type: TRIGGER; Schema: public; Owner: -
--

CREATE TRIGGER trg_cfg_sistema_updated_at BEFORE UPDATE ON public.cfg_sistema FOR EACH ROW EXECUTE FUNCTION public.update_updated_at_column();

--
-- Name: cfg_textos_sistema trg_cfg_ts_updated_at; Type: TRIGGER; Schema: public; Owner: -
--

CREATE TRIGGER trg_cfg_ts_updated_at BEFORE UPDATE ON public.cfg_textos_sistema FOR EACH ROW EXECUTE FUNCTION public.update_updated_at_column();

--
-- Name: usuarios trg_usuarios_updated_at; Type: TRIGGER; Schema: public; Owner: -
--

CREATE TRIGGER trg_usuarios_updated_at BEFORE UPDATE ON public.usuarios FOR EACH ROW EXECUTE FUNCTION public.usuarios_updated_at();

--
-- Name: cfg_estructura_menu cfg_estructura_menu_grupo_padre_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.cfg_estructura_menu
    ADD CONSTRAINT cfg_estructura_menu_grupo_padre_id_fkey FOREIGN KEY (grupo_padre_id) REFERENCES public.cfg_estructura_menu(id);

--
-- Name: cfg_estructura_menu cfg_estructura_menu_modulo_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.cfg_estructura_menu
    ADD CONSTRAINT cfg_estructura_menu_modulo_id_fkey FOREIGN KEY (modulo_id) REFERENCES public.cfg_modulos(id);

--
-- Name: cfg_filtros_inicial cfg_filtros_inicial_filtro_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.cfg_filtros_inicial
    ADD CONSTRAINT cfg_filtros_inicial_filtro_id_fkey FOREIGN KEY (filtro_id) REFERENCES public.cfg_filtros(id) ON DELETE CASCADE;

--
-- Name: cfg_filtros_inicial cfg_filtros_inicial_usuario_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.cfg_filtros_inicial
    ADD CONSTRAINT cfg_filtros_inicial_usuario_id_fkey FOREIGN KEY (usuario_id) REFERENCES public.usuarios(id) ON DELETE CASCADE;

--
-- Name: cfg_filtros cfg_filtros_usuario_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.cfg_filtros
    ADD CONSTRAINT cfg_filtros_usuario_id_fkey FOREIGN KEY (usuario_id) REFERENCES public.usuarios(id) ON DELETE SET NULL;

--
-- Name: cfg_modulo_acciones cfg_modulo_acciones_boton_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.cfg_modulo_acciones
    ADD CONSTRAINT cfg_modulo_acciones_boton_id_fkey FOREIGN KEY (boton_id) REFERENCES public.cfg_botones(id);

--
-- Name: cfg_modulo_acciones cfg_modulo_acciones_modulo_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.cfg_modulo_acciones
    ADD CONSTRAINT cfg_modulo_acciones_modulo_id_fkey FOREIGN KEY (modulo_id) REFERENCES public.cfg_modulos(id) ON DELETE CASCADE;

--
-- Name: cfg_modulo_columnas_formulario cfg_modulo_columnas_formulario_modulo_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.cfg_modulo_columnas_formulario
    ADD CONSTRAINT cfg_modulo_columnas_formulario_modulo_id_fkey FOREIGN KEY (modulo_id) REFERENCES public.cfg_modulos(id) ON DELETE CASCADE;

--
-- Name: cfg_modulo_columnas_tabla cfg_modulo_columnas_tabla_modulo_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.cfg_modulo_columnas_tabla
    ADD CONSTRAINT cfg_modulo_columnas_tabla_modulo_id_fkey FOREIGN KEY (modulo_id) REFERENCES public.cfg_modulos(id) ON DELETE CASCADE;

--
-- Name: cfg_modulo_relaciones_mm cfg_modulo_relaciones_mm_modulo_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.cfg_modulo_relaciones_mm
    ADD CONSTRAINT cfg_modulo_relaciones_mm_modulo_id_fkey FOREIGN KEY (modulo_id) REFERENCES public.cfg_modulos(id) ON DELETE CASCADE;

--
-- Name: cfg_rol_permisos cfg_rol_permisos_rol_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.cfg_rol_permisos
    ADD CONSTRAINT cfg_rol_permisos_rol_id_fkey FOREIGN KEY (rol_id) REFERENCES public.cfg_roles(id) ON DELETE CASCADE;

--
-- Name: usuarios fk_usuarios_rol; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.usuarios
    ADD CONSTRAINT fk_usuarios_rol FOREIGN KEY (rol_id) REFERENCES public.cfg_roles(id);

--
-- Name: password_resets password_resets_usuario_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.password_resets
    ADD CONSTRAINT password_resets_usuario_id_fkey FOREIGN KEY (usuario_id) REFERENCES public.usuarios(id) ON DELETE CASCADE;

--
-- Name: sesiones sesiones_usuario_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.sesiones
    ADD CONSTRAINT sesiones_usuario_id_fkey FOREIGN KEY (usuario_id) REFERENCES public.usuarios(id) ON DELETE CASCADE;

--
-- Filas fijas: botones, tipos de aviso en pantalla, validaciones y direcciones de la API
--

INSERT INTO public.cfg_api (id, nombre, descripcion, url, timeout, retries) VALUES
  (1, 'crud', 'API principal para operaciones CRUD de módulos', 'api/crud.php', 30000, 3),
  (2, 'auth', 'API de autenticación y gestión de sesiones', 'api/auth.php', 30000, 3),
  (3, 'configuracion', 'API de configuración del sistema', 'api/configuracion.php', 10000, 2),
  (4, 'upload', 'API para subida de archivos', 'api/upload.php', 60000, 2),
  (5, 'export', 'API para exportación de datos', 'api/export.php', 45000, 2);

-- crear_tenant.php usa los botones 1, 2 y 3
INSERT INTO public.cfg_botones (id, codigo, nombre, icono, clase, contexto, requiere_confirmacion, descripcion, orden) VALUES
  (1, 'ver', 'Ver Detalle', 'bi bi-eye', 'btn-info', 'tabla', false, 'Ver los detalles del registro', 0),
  (2, 'editar', 'Editar', 'bi bi-pencil-square', 'btn-warning', 'tabla', false, 'Editar el registro', 0),
  (3, 'eliminar', 'Eliminar', 'bi bi-trash3', 'btn-danger', 'tabla', true, 'Eliminar el registro', 0),
  (4, 'duplicar', 'Duplicar', 'bi bi-files', 'btn-secondary', 'tabla', false, 'Duplicar el registro', 0),
  (5, 'descargar', 'Descargar', 'bi bi-download', 'btn-primary', 'tabla', false, 'Descargar archivo', 0),
  (6, 'imprimir', 'Imprimir', 'bi bi-printer', 'btn-secondary', 'tabla', false, 'Imprimir registro', 0),
  (7, 'activar', 'Activar', 'bi bi-check-circle', 'btn-success', 'tabla', false, 'Activar registro', 0),
  (8, 'desactivar', 'Desactivar', 'bi bi-x-circle', 'btn-warning', 'tabla', true, 'Desactivar registro', 0),
  (9, 'cancelar', 'Cancelar', 'bi bi-times', 'btn-outline-secondary', 'modal', false, 'Botón de modal Cancelar', 1),
  (10, 'guardar', 'Guardar', 'bi bi-save', 'btn-primary', 'modal', false, 'Botón de modal Guardar', 2),
  (11, 'actualizar', 'Actualizar', 'bi bi-save', 'btn-primary', 'modal', false, 'Botón de modal Actualizar', 3);

INSERT INTO public.cfg_notificacion_tipos (id, tipo, icono, clase, titulo) VALUES
  (1, 'success', 'bi bi-check-circle-fill', 'alert-success', 'Éxito'),
  (2, 'error', 'bi bi-x-circle-fill', 'alert-danger', 'Error'),
  (3, 'warning', 'bi bi-exclamation-triangle-fill', 'alert-warning', 'Advertencia'),
  (4, 'info', 'bi bi-info-circle-fill', 'alert-info', 'Información');

INSERT INTO public.cfg_validaciones_globales (id, codigo, patron, mensaje, configuracion) VALUES
  (1, 'requerido', NULL, 'Este campo es requerido', '{"tipo": "required"}'),
  (2, 'email', '^[^\s@]+@[^\s@]+\.[^\s@]+$', 'Ingrese un email válido', '{}'),
  (3, 'telefono', '^\+?[0-9\s\-\(\)]+$', 'Ingrese un teléfono válido', '{}'),
  (4, 'rut', '^\d{1,2}\.\d{3}\.\d{3}-[\dkK]$', 'Formato de RUT inválido (12.345.678-9)', '{}'),
  (5, 'numero', NULL, 'Debe ser un número válido', '{"min": 0}'),
  (16, 'monto', NULL, 'El monto debe ser un valor positivo', '{"tipo": "number", "min": 0, "step": "0.01"}'),
  (17, 'cuotas', NULL, 'Las cuotas deben estar entre 1 y 48', '{"tipo": "number", "min": 1, "max": 48}'),
  (18, 'peso', NULL, 'El peso debe estar entre 1 y 1000', '{"tipo": "number", "min": 1, "max": 1000}'),
  (19, 'codigo_corto', '^.{1,10}$', 'Máximo 10 caracteres', '{"tipo": "text", "maxLength": 10}'),
  (20, 'codigo_medio', '^.{1,20}$', 'Máximo 20 caracteres', '{"tipo": "text", "maxLength": 20}'),
  (21, 'texto_corto', '^.{1,50}$', 'Máximo 50 caracteres', '{"tipo": "text", "maxLength": 50}'),
  (22, 'referencia', '^.{1,100}$', 'Máximo 100 caracteres', '{"tipo": "text", "maxLength": 100}'),
  (23, 'mensaje', '^.{1,255}$', 'Máximo 255 caracteres', '{"tipo": "text", "maxLength": 255}'),
  (24, 'numero_tarjeta', '^[0-9\-]{0,20}$', 'Solo números y guiones, máximo 20 caracteres', '{"tipo": "text", "maxLength": 20, "pattern": "[0-9-]+"}'),
  (25, 'decimal', NULL, 'Debe ser un número decimal válido', '{"tipo": "number", "step": "0.01"}');

SELECT setval('public.cfg_api_id_seq', 5), setval('public.cfg_botones_id_seq', 11),
       setval('public.cfg_notificacion_tipos_id_seq', 4), setval('public.cfg_validaciones_globales_id_seq', 25);
