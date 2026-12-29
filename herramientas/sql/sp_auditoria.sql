-- Auditoría de la base del tenant. La instala herramientas/crear_tenant.php si el JSON trae "auditoria",
-- y se puede volver a ejecutar sin efectos.
--
-- Una fila por registro y operación (transacción), con la diferencia final: si un SP borra y vuelve a crear las filas
-- hijas, o devuelve y descuenta el mismo stock, no queda nada anotado. Las filas hijas van dentro de su registro:
--   antes {"productos": [{"producto_id": 3, "cantidad": 1}]}   despues {"productos": [{"producto_id": 3, "cantidad": 2}]}
-- Quién hizo el cambio lo informa la aplicación con sp_auditoria_contexto; sin eso, el origen es "base de datos".

CREATE TABLE IF NOT EXISTS sis_auditoria (
  id bigserial PRIMARY KEY,
  fecha timestamptz NOT NULL DEFAULT now(),
  operacion_id bigint NOT NULL DEFAULT txid_current(),
  accion text NOT NULL,           -- crear, modificar, eliminar, exportar, iniciar_sesion, acceso_fallido
  modulo text,                    -- NULL en los inicios de sesión
  registro_id bigint,
  registro text,                  -- su nombre en ese momento, si tiene
  antes jsonb NOT NULL DEFAULT '{}',
  despues jsonb NOT NULL DEFAULT '{}',
  detalle jsonb,
  usuario_id integer,
  usuario text NOT NULL,
  rol text,
  origen text NOT NULL,           -- pantalla o base de datos
  ip text
);
ALTER TABLE sis_auditoria ADD COLUMN IF NOT EXISTS registro_llave text; -- en vez de registro_id, si la tabla no se identifica con un id numerado (sp_crud_llave.sql)
CREATE INDEX IF NOT EXISTS sis_auditoria_llave ON sis_auditoria (modulo, registro_llave, id) WHERE registro_llave IS NOT NULL;
CREATE INDEX IF NOT EXISTS sis_auditoria_registro ON sis_auditoria (modulo, registro_id, id);
CREATE INDEX IF NOT EXISTS sis_auditoria_operacion ON sis_auditoria (operacion_id);
CREATE INDEX IF NOT EXISTS sis_auditoria_fecha ON sis_auditoria (fecha);

-- Vale para toda la conexión, que en la aplicación dura una petición
CREATE OR REPLACE FUNCTION sp_auditoria_contexto(p_contexto jsonb)
RETURNS void LANGUAGE sql AS $$
  SELECT set_config('crud.contexto', p_contexto::text, false);
$$;

-- Completa quién hizo el cambio y no deja modificar lo ya anotado
CREATE OR REPLACE FUNCTION sis_auditoria_proteger()
RETURNS trigger LANGUAGE plpgsql AS $$
DECLARE
  c jsonb;
BEGIN
  IF TG_OP = 'INSERT' THEN
    c := COALESCE(NULLIF(current_setting('crud.contexto', true), '')::jsonb, '{}');
    NEW.usuario_id := (c->>'usuario_id')::integer;
    NEW.usuario := COALESCE(c->>'usuario', session_user);
    NEW.rol := c->>'rol';
    NEW.origen := COALESCE(c->>'origen', 'base de datos');
    NEW.ip := c->>'ip';
    RETURN NEW;
  END IF;
  IF TG_OP = 'DELETE' AND current_setting('crud.auditoria_limpiar', true) = 'on' THEN
    RETURN OLD;
  END IF;
  -- Solo la operación que creó la fila puede completarla
  IF TG_OP <> 'TRUNCATE' AND OLD.operacion_id = txid_current() AND OLD.fecha = now() THEN
    RETURN CASE WHEN TG_OP = 'DELETE' THEN OLD ELSE NEW END;
  END IF;
  RAISE EXCEPTION 'La auditoría no se puede modificar ni borrar';
END;
$$;
DROP TRIGGER IF EXISTS sis_auditoria_proteger ON sis_auditoria;
CREATE TRIGGER sis_auditoria_proteger BEFORE INSERT OR UPDATE OR DELETE ON sis_auditoria
  FOR EACH ROW EXECUTE FUNCTION sis_auditoria_proteger();
DROP TRIGGER IF EXISTS sis_auditoria_no_vaciar ON sis_auditoria;
CREATE TRIGGER sis_auditoria_no_vaciar BEFORE TRUNCATE ON sis_auditoria
  FOR EACH STATEMENT EXECUTE FUNCTION sis_auditoria_proteger();

-- Pone o quita un elemento de una lista de antes/despues; si estaba en la contraria, se anulan
CREATE OR REPLACE FUNCTION sis_auditoria_mover(INOUT p_a jsonb, INOUT p_contraria jsonb, p_campo text, p_item jsonb)
LANGUAGE plpgsql IMMUTABLE AS $$
DECLARE
  v_pos integer;
BEGIN
  SELECT i - 1 INTO v_pos FROM jsonb_array_elements(p_contraria->p_campo) WITH ORDINALITY x(e, i) WHERE e = p_item LIMIT 1;
  IF v_pos IS NULL THEN
    p_a := jsonb_set(p_a, ARRAY[p_campo], COALESCE(p_a->p_campo, '[]') || jsonb_build_array(p_item));
  ELSE
    p_contraria := p_contraria #- ARRAY[p_campo, v_pos::text];
    IF p_contraria->p_campo = '[]' THEN
      p_contraria := p_contraria - p_campo;
    END IF;
  END IF;
END;
$$;

-- Argumentos del trigger: módulo y, en las tablas de filas hijas, campo del módulo y columna que apunta al registro.
-- El cuarto, con los del medio vacíos, son las columnas de la llave si no es un id numerado
CREATE OR REPLACE FUNCTION sis_auditoria_anotar()
RETURNS trigger LANGUAGE plpgsql AS $$
DECLARE
  v_modulo text := TG_ARGV[0];
  v_campo text := NULLIF(TG_ARGV[1], '');
  v_llave text;
  v_viejo jsonb;
  v_nuevo jsonb;
  v_fila jsonb;
  v_id bigint;
  a sis_auditoria;
BEGIN
  IF TG_OP <> 'INSERT' THEN v_viejo := to_jsonb(OLD) - '{created_at,updated_at}'::text[]; END IF;
  IF TG_OP <> 'DELETE' THEN v_nuevo := to_jsonb(NEW) - '{created_at,updated_at}'::text[]; END IF;
  IF v_viejo = v_nuevo THEN
    RETURN NULL;
  END IF;

  -- En una fila hija, primero lo que se quita y después lo que se agrega: podrían ser de registros distintos
  FOREACH v_fila IN ARRAY CASE WHEN v_campo IS NULL THEN ARRAY[COALESCE(v_nuevo, v_viejo)] ELSE ARRAY[v_viejo, v_nuevo] END LOOP
    CONTINUE WHEN v_fila IS NULL;
    IF TG_ARGV[3] IS NULL THEN
      v_id := (v_fila->>CASE WHEN v_campo IS NULL THEN 'id' ELSE TG_ARGV[2] END)::bigint;
    ELSE
      v_llave := sp_llave_texto(v_fila, TG_ARGV[3]::text[]);
    END IF;
    a := NULL;
    SELECT * INTO a FROM sis_auditoria
      WHERE operacion_id = txid_current() AND fecha = now() AND modulo = v_modulo AND (registro_id = v_id OR registro_llave = v_llave)
        AND accion IN ('crear', 'modificar', 'eliminar');
    a.antes := COALESCE(a.antes, '{}');
    a.despues := COALESCE(a.despues, '{}');

    IF v_campo IS NOT NULL THEN
      a.accion := COALESCE(a.accion, 'modificar');
      IF a.registro IS NULL THEN
        EXECUTE format('SELECT to_jsonb(t)->>''nombre'' FROM %I t WHERE id = $1', v_modulo) INTO a.registro USING v_id;
      END IF;
      DECLARE
        v_item jsonb := jsonb_strip_nulls(v_fila - ARRAY['id', 'activo', TG_ARGV[2]]);
      BEGIN
        IF v_item ? 'relacionado_id' THEN v_item := v_item->'relacionado_id'; END IF;
        IF v_fila = v_viejo THEN
          SELECT p_a, p_contraria INTO a.antes, a.despues FROM sis_auditoria_mover(a.antes, a.despues, v_campo, v_item);
        ELSE
          SELECT p_a, p_contraria INTO a.despues, a.antes FROM sis_auditoria_mover(a.despues, a.antes, v_campo, v_item);
        END IF;
      END;
    ELSE
      a.registro := COALESCE(v_fila->>'nombre', a.registro);
      IF TG_OP = 'INSERT' THEN
        a.accion := CASE WHEN a.accion = 'eliminar' THEN 'modificar' ELSE 'crear' END;
        a.despues := a.despues || v_nuevo;
      ELSIF TG_OP = 'DELETE' THEN
        a.antes := CASE WHEN a.accion = 'crear' THEN '{}' ELSE v_viejo || a.antes END;
        a.despues := '{}';
        a.accion := CASE WHEN a.accion = 'crear' THEN 'modificar' ELSE 'eliminar' END; -- creado y eliminado: queda sin diferencia
      ELSE
        SELECT COALESCE(jsonb_object_agg(key, value), '{}') INTO v_nuevo FROM jsonb_each(v_nuevo) WHERE value IS DISTINCT FROM v_viejo->key;
        IF a.accion IS DISTINCT FROM 'crear' THEN
          SELECT COALESCE(jsonb_object_agg(key, value), '{}') || a.antes INTO a.antes FROM jsonb_each(v_viejo) WHERE v_nuevo ? key;
        END IF;
        a.despues := a.despues || v_nuevo;
        a.accion := COALESCE(a.accion, 'modificar');
      END IF;
    END IF;

    IF a.accion = 'modificar' THEN
      -- Un campo que terminó igual que al empezar no cambió
      SELECT a.antes - COALESCE(array_agg(key), '{}'), a.despues - COALESCE(array_agg(key), '{}') INTO a.antes, a.despues
        FROM jsonb_each(a.antes) WHERE value = a.despues->key;
    ELSE
      a.antes := jsonb_strip_nulls(a.antes);
      a.despues := jsonb_strip_nulls(a.despues);
    END IF;

    IF a.id IS NULL THEN
      INSERT INTO sis_auditoria (accion, modulo, registro_id, registro_llave, registro, antes, despues)
        SELECT a.accion, v_modulo, v_id, v_llave, a.registro, a.antes, a.despues WHERE a.antes <> '{}' OR a.despues <> '{}';
    ELSIF a.antes = '{}' AND a.despues = '{}' THEN
      DELETE FROM sis_auditoria WHERE id = a.id;
    ELSE
      UPDATE sis_auditoria SET accion = a.accion, registro = a.registro, antes = a.antes, despues = a.despues WHERE id = a.id;
    END IF;
  END LOOP;
  RETURN NULL;
END;
$$;

CREATE OR REPLACE FUNCTION sp_auditoria_activar(p_tabla text, p_modulo text, p_campo text DEFAULT NULL)
RETURNS void LANGUAGE plpgsql AS $$
BEGIN
  EXECUTE format('DROP TRIGGER IF EXISTS sis_auditoria ON %I', p_tabla);
  EXECUTE format('CREATE TRIGGER sis_auditoria AFTER INSERT OR UPDATE OR DELETE ON %I FOR EACH ROW EXECUTE FUNCTION sis_auditoria_anotar(%s)',
    p_tabla, CASE WHEN p_campo IS NULL THEN quote_literal(p_modulo)
      ELSE concat_ws(', ', quote_literal(p_modulo), quote_literal(p_campo), quote_literal(p_modulo || '_id')) END);
END;
$$;

CREATE OR REPLACE FUNCTION sp_auditoria_activar_llave(p_tabla text, p_llave text[])
RETURNS void LANGUAGE plpgsql AS $$
BEGIN
  EXECUTE format('DROP TRIGGER IF EXISTS sis_auditoria ON %I', p_tabla);
  EXECUTE format('CREATE TRIGGER sis_auditoria AFTER INSERT OR UPDATE OR DELETE ON %I FOR EACH ROW EXECUTE FUNCTION sis_auditoria_anotar(%1$L, '''', '''', %L)', p_tabla, p_llave::text);
END;
$$;

-- Lo que no pasa por un trigger: usuarios, inicios de sesión y exportaciones
CREATE OR REPLACE FUNCTION sp_auditoria_registrar(p_accion text, p_modulo text, p_registro_id bigint, p_registro text,
  p_antes jsonb, p_despues jsonb, p_detalle jsonb)
RETURNS void LANGUAGE plpgsql AS $$
BEGIN
  IF p_accion = 'modificar' THEN
    SELECT p_antes - COALESCE(array_agg(key), '{}'), p_despues - COALESCE(array_agg(key), '{}') INTO p_antes, p_despues
      FROM jsonb_each(p_antes) WHERE value = p_despues->key;
    IF p_antes = '{}' AND p_despues = '{}' THEN RETURN; END IF;
  END IF;
  INSERT INTO sis_auditoria (accion, modulo, registro_id, registro, antes, despues, detalle)
    VALUES (p_accion, p_modulo, p_registro_id, p_registro, p_antes, p_despues, p_detalle);
END;
$$;

-- p_modulos: los que puede ver la persona; NULL es todo, incluidos los inicios de sesión.
-- p_filtro: modulo, registro_id, operacion_id, accion, usuario, desde, hasta (sin incluirlo) y antes_de (id, para la página siguiente).
CREATE OR REPLACE FUNCTION sp_auditoria_listar(p_modulos text[], p_filtro jsonb, p_limite integer)
RETURNS SETOF jsonb LANGUAGE sql STABLE AS $$
  SELECT to_jsonb(s) FROM sis_auditoria s
  WHERE (p_modulos IS NULL OR s.modulo = ANY (p_modulos))
    AND (p_filtro->>'modulo' IS NULL OR s.modulo = p_filtro->>'modulo')
    AND (p_filtro->>'registro_id' IS NULL OR s.registro_id = (p_filtro->>'registro_id')::bigint)
    AND (p_filtro->>'registro_llave' IS NULL OR s.registro_llave = p_filtro->>'registro_llave')
    AND (p_filtro->>'operacion_id' IS NULL OR s.operacion_id = (p_filtro->>'operacion_id')::bigint)
    AND (p_filtro->>'accion' IS NULL OR s.accion = p_filtro->>'accion')
    AND (p_filtro->>'usuario' IS NULL OR s.usuario = p_filtro->>'usuario')
    AND (p_filtro->>'desde' IS NULL OR s.fecha >= (p_filtro->>'desde')::timestamptz)
    AND (p_filtro->>'hasta' IS NULL OR s.fecha < (p_filtro->>'hasta')::timestamptz)
    AND (p_filtro->>'antes_de' IS NULL OR s.id < (p_filtro->>'antes_de')::bigint)
  ORDER BY s.id DESC LIMIT p_limite;
$$;

-- Borra lo más antiguo que p_dias. Solo la llama la aplicación si el tenant definió "guardarDias".
CREATE OR REPLACE FUNCTION sp_auditoria_limpiar(p_dias integer)
RETURNS integer LANGUAGE plpgsql AS $$
DECLARE
  v_borradas integer;
BEGIN
  IF p_dias IS NULL OR p_dias < 30 THEN
    RAISE EXCEPTION 'La auditoría se guarda al menos 30 días';
  END IF;
  PERFORM set_config('crud.auditoria_limpiar', 'on', true);
  DELETE FROM sis_auditoria WHERE fecha < now() - make_interval(days => p_dias);
  GET DIAGNOSTICS v_borradas = ROW_COUNT;
  PERFORM set_config('crud.auditoria_limpiar', '', true);
  RETURN v_borradas;
END;
$$;
