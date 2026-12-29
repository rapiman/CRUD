-- SP genéricos para las tablas que no se identifican con un id numerado: con un texto, una fecha o varias columnas.
-- Los instala herramientas/crear_tenant.php en los tenants que se crean desde otra base. Hacen lo mismo que los de sp_crud.sql,
-- pero reciben en p_llave las columnas de la llave y el registro se nombra con un texto:
--   una columna:      su valor                         'A-01'
--   varias columnas:  un arreglo JSON, en ese orden    '["2026", 15]'
--   sin llave:        la posición de la fila; sirve para mostrarla, no para cambiarla
-- Cada fila trae ese texto en "id". Si la tabla tiene una columna id, su valor va en "id_valor".

CREATE OR REPLACE FUNCTION sp_llave_texto(p_fila jsonb, p_llave text[])
RETURNS text LANGUAGE sql IMMUTABLE AS $$
  SELECT CASE WHEN cardinality(p_llave) = 1 THEN p_fila->>p_llave[1]
    ELSE (SELECT jsonb_agg(p_fila->c ORDER BY i)::text FROM unnest(p_llave) WITH ORDINALITY x(c, i)) END;
$$;

-- Al revés: las columnas de la llave con sus valores
CREATE OR REPLACE FUNCTION sp_llave_valores(p_id text, p_llave text[])
RETURNS jsonb LANGUAGE plpgsql IMMUTABLE AS $$
BEGIN
  IF cardinality(p_llave) = 1 THEN
    RETURN jsonb_build_object(p_llave[1], p_id);
  END IF;
  IF jsonb_typeof(p_id::jsonb) <> 'array' OR jsonb_array_length(p_id::jsonb) <> cardinality(p_llave) THEN
    RETURN NULL;
  END IF;
  RETURN (SELECT jsonb_object_agg(c, p_id::jsonb->(i::integer - 1)) FROM unnest(p_llave) WITH ORDINALITY x(c, i));
EXCEPTION WHEN invalid_text_representation THEN
  RETURN NULL;
END;
$$;

CREATE OR REPLACE FUNCTION sp_llave_igual(p_llave text[])
RETURNS text LANGUAGE sql IMMUTABLE AS $$
  SELECT string_agg(format('t.%I = k.%1$I', c), ' AND ' ORDER BY i) FROM unnest(p_llave) WITH ORDINALITY x(c, i);
$$;

CREATE OR REPLACE FUNCTION sp_crud_llave_listar(p_tabla text, p_llave text[], p_ref jsonb DEFAULT '[]', p_id text DEFAULT NULL)
RETURNS SETOF jsonb LANGUAGE plpgsql STABLE AS $$
DECLARE
  v_id text := 't.tableoid::text || t.ctid::text';
  v_de text := '';
  v_donde text := '';
  v_orden text := '';
BEGIN
  IF cardinality(p_llave) > 0 THEN
    v_id := format('sp_llave_texto(to_jsonb(t), %L::text[])', p_llave);
    SELECT ' ORDER BY ' || string_agg(format('t.%I', c), ', ' ORDER BY i) INTO v_orden FROM unnest(p_llave) WITH ORDINALITY x(c, i);
  END IF;
  IF p_id IS NOT NULL AND cardinality(p_llave) > 0 THEN
    v_de := format(', jsonb_populate_record(NULL::%I, sp_llave_valores($1, %L::text[])) k', p_tabla, p_llave);
    v_donde := ' WHERE ' || sp_llave_igual(p_llave);
  ELSIF p_id IS NOT NULL THEN
    v_donde := format(' WHERE %s = $1', v_id);
  END IF;
  RETURN QUERY EXECUTE format('SELECT to_jsonb(t) || CASE WHEN to_jsonb(t) ? ''id'' THEN jsonb_build_object(''id_valor'', to_jsonb(t)->''id'') ELSE ''{}'' END%s || jsonb_build_object(''id'', %s) FROM %I t%s%s%s',
    sp_crud_textos(p_tabla, p_ref), v_id, p_tabla, v_de, v_donde, v_orden) USING p_id;
EXCEPTION WHEN data_exception THEN
  IF p_id IS NULL THEN RAISE; END IF; -- un id que no puede ser de esta tabla no encuentra nada
END;
$$;

-- p_id NULL crea. Al modificar, las columnas de la llave no cambian. Devuelve el id, o NULL si el registro no existe.
CREATE OR REPLACE FUNCTION sp_crud_llave_guardar(p_tabla text, p_llave text[], p_id text, p_datos jsonb)
RETURNS text LANGUAGE plpgsql AS $$
DECLARE
  v_fila jsonb;
  v_columnas text;
  v_valores text;
  v_id text;
BEGIN
  IF cardinality(p_llave) = 0 THEN
    RAISE EXCEPTION 'Esta tabla no tiene una llave: sus registros solo se consultan';
  END IF;
  SELECT COALESCE(jsonb_object_agg(CASE key WHEN 'id_valor' THEN 'id' ELSE key END, value), '{}') INTO v_fila
    FROM jsonb_each(p_datos) WHERE jsonb_typeof(value) <> 'array' AND key <> 'id';

  IF p_id IS NULL THEN
    v_fila := jsonb_strip_nulls(v_fila);
    SELECT string_agg(quote_ident(k), ', ') INTO v_columnas FROM jsonb_object_keys(v_fila) k;
    IF v_columnas IS NULL THEN
      EXECUTE format('INSERT INTO %I AS t DEFAULT VALUES RETURNING sp_llave_texto(to_jsonb(t), $1)', p_tabla) INTO v_id USING p_llave;
    ELSE
      EXECUTE format('INSERT INTO %I AS t (%s) SELECT %2$s FROM jsonb_populate_record(NULL::%1$I, $1) RETURNING sp_llave_texto(to_jsonb(t), $2)', p_tabla, v_columnas)
        INTO v_id USING v_fila, p_llave;
    END IF;
    RETURN v_id;
  END IF;

  v_fila := v_fila - p_llave;
  IF EXISTS (SELECT 1 FROM pg_attribute WHERE attrelid = format('%I', p_tabla)::regclass AND attname = 'updated_at' AND NOT attisdropped) THEN
    v_fila := v_fila || jsonb_build_object('updated_at', CURRENT_TIMESTAMP::timestamp);
  END IF;
  SELECT string_agg(format('%I = n.%1$I', k), ', ') INTO v_valores FROM jsonb_object_keys(v_fila) k;
  IF v_valores IS NULL THEN
    RETURN (SELECT f->>'id' FROM sp_crud_llave_listar(p_tabla, p_llave, '[]', p_id) f);
  END IF;
  EXECUTE format('UPDATE %I t SET %s FROM jsonb_populate_record(NULL::%1$I, $1) n, jsonb_populate_record(NULL::%1$I, sp_llave_valores($2, $3)) k WHERE %3$s RETURNING sp_llave_texto(to_jsonb(t), $3)',
    p_tabla, v_valores, sp_llave_igual(p_llave)) INTO v_id USING v_fila, p_id, p_llave;
  RETURN v_id;
END;
$$;

CREATE OR REPLACE FUNCTION sp_crud_llave_eliminar(p_tabla text, p_llave text[], p_id text)
RETURNS boolean LANGUAGE plpgsql AS $$
DECLARE
  v_n integer;
BEGIN
  IF cardinality(p_llave) = 0 THEN
    RAISE EXCEPTION 'Esta tabla no tiene una llave: sus registros solo se consultan';
  END IF;
  EXECUTE format('DELETE FROM %I t USING jsonb_populate_record(NULL::%1$I, sp_llave_valores($1, $2)) k WHERE %s', p_tabla, sp_llave_igual(p_llave)) USING p_id, p_llave;
  GET DIAGNOSTICS v_n = ROW_COUNT;
  RETURN v_n > 0;
EXCEPTION WHEN foreign_key_violation THEN
  RAISE EXCEPTION 'No se puede eliminar porque otros registros lo usan';
END;
$$;
