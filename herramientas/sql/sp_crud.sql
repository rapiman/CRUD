-- SP genéricos: hacen el CRUD normal de cualquier tabla de la base del tenant.
-- Los instala herramientas/crear_tenant.php y se pueden volver a ejecutar sin efectos.
--
-- La tabla necesita una columna id numerada; para otras llaves está sp_crud_llave.sql. Las relaciones se reconocen por el nombre:
--   filas hijas:      tabla mascotas_vacunas (mascotas_id, ...)          en p_datos: "vacunas":  [{"vacuna": "..."}]
--   muchos a muchos:  tabla planes_servicios (planes_id, relacionado_id) en p_datos: "servicios": [1, 2]
-- Una lista vacía quita todo; si la lista no viene en p_datos, no se toca.

-- p_ref: textos de otros módulos que acompañan a cada fila, por ejemplo
--   [{"campo": "dueno_id",  "tabla": "duenos",    "mostrar": "nombre", "como": "dueno_nombre"},
--    {"campo": "servicios", "tabla": "servicios", "mostrar": "nombre", "como": "servicios", "varios": true}]
-- "clave" es la columna del otro módulo a la que apunta el campo, si no es id. Devuelve lo que se agrega a la fila t.
CREATE OR REPLACE FUNCTION sp_crud_textos(p_tabla text, p_ref jsonb)
RETURNS text LANGUAGE plpgsql IMMUTABLE AS $$
DECLARE
  r jsonb;
  v_extra text := '';
BEGIN
  FOR r IN SELECT * FROM jsonb_array_elements(p_ref) LOOP
    IF (r->>'varios')::boolean THEN
      v_extra := v_extra || format(
        ' || jsonb_build_object(%L, (SELECT string_agg(o.%I::text, '', '' ORDER BY o.%2$I::text) FROM %I x JOIN %I o ON o.id = x.relacionado_id WHERE x.%I = t.id))',
        r->>'como', r->>'mostrar', p_tabla || '_' || (r->>'campo'), r->>'tabla', p_tabla || '_id');
    ELSE
      v_extra := v_extra || format(
        ' || jsonb_build_object(%L, (SELECT o.%I::text FROM %I o WHERE o.%I = t.%I))',
        r->>'como', r->>'mostrar', r->>'tabla', COALESCE(r->>'clave', 'id'), r->>'campo');
    END IF;
  END LOOP;
  RETURN v_extra;
END;
$$;

CREATE OR REPLACE FUNCTION sp_crud_listar(p_tabla text, p_ref jsonb DEFAULT '[]', p_id integer DEFAULT NULL)
RETURNS SETOF jsonb LANGUAGE plpgsql STABLE AS $$
BEGIN
  RETURN QUERY EXECUTE format('SELECT to_jsonb(t)%s FROM %I t WHERE $1 IS NULL OR t.id = $1 ORDER BY t.id', sp_crud_textos(p_tabla, p_ref), p_tabla)
    USING p_id;
END;
$$;

CREATE OR REPLACE FUNCTION sp_crud_obtener(p_tabla text, p_id integer, p_ref jsonb DEFAULT '[]')
RETURNS jsonb LANGUAGE sql STABLE AS $$
  SELECT fila FROM sp_crud_listar(p_tabla, p_ref, p_id) fila WHERE p_id IS NOT NULL;
$$;

-- p_id NULL crea; con número actualiza solo los campos que vienen en p_datos.
-- Devuelve el id, o NULL si el registro no existe.
CREATE OR REPLACE FUNCTION sp_crud_guardar(p_tabla text, p_id integer, p_datos jsonb)
RETURNS integer LANGUAGE plpgsql AS $$
DECLARE
  v_id integer;
  v_fila jsonb;      -- campos de la tabla
  v_columnas text;
  v_valores text;
  v_hija text;
  v_fk text := p_tabla || '_id';
  r record;
  h jsonb;
BEGIN
  SELECT COALESCE(jsonb_object_agg(key, value), '{}') INTO v_fila
    FROM jsonb_each(p_datos) WHERE jsonb_typeof(value) <> 'array' AND key <> 'id';

  IF p_id IS NULL THEN
    v_fila := jsonb_strip_nulls(v_fila); -- lo que viene vacío toma el valor por defecto de la columna
    SELECT string_agg(quote_ident(k), ', ') INTO v_columnas FROM jsonb_object_keys(v_fila) k;
    IF v_columnas IS NULL THEN
      EXECUTE format('INSERT INTO %I DEFAULT VALUES RETURNING id', p_tabla) INTO v_id;
    ELSE
      EXECUTE format('INSERT INTO %I (%s) SELECT %2$s FROM jsonb_populate_record(NULL::%1$I, $1) RETURNING id', p_tabla, v_columnas)
        INTO v_id USING v_fila;
    END IF;
  ELSE
    IF EXISTS (SELECT 1 FROM pg_attribute WHERE attrelid = format('%I', p_tabla)::regclass AND attname = 'updated_at' AND NOT attisdropped) THEN
      v_fila := v_fila || jsonb_build_object('updated_at', CURRENT_TIMESTAMP::timestamp);
    END IF;
    SELECT string_agg(format('%I = n.%1$I', k), ', ') INTO v_valores FROM jsonb_object_keys(v_fila) k;
    EXECUTE format('UPDATE %I t SET %s FROM jsonb_populate_record(NULL::%1$I, $1) n WHERE t.id = $2 RETURNING t.id',
      p_tabla, COALESCE(v_valores, 'id = t.id')) INTO v_id USING v_fila, p_id;
    IF v_id IS NULL THEN
      RETURN NULL;
    END IF;
  END IF;

  FOR r IN SELECT key, value FROM jsonb_each(p_datos) WHERE jsonb_typeof(value) = 'array' LOOP
    v_hija := p_tabla || '_' || r.key;
    EXECUTE format('DELETE FROM %I WHERE %I = $1', v_hija, v_fk) USING v_id;
    FOR h IN SELECT * FROM jsonb_array_elements(r.value) LOOP
      IF jsonb_typeof(h) = 'object' THEN
        h := jsonb_strip_nulls(h) - 'id' || jsonb_build_object(v_fk, v_id);
      ELSE
        h := jsonb_build_object(v_fk, v_id, 'relacionado_id', h);
      END IF;
      SELECT string_agg(quote_ident(k), ', ') INTO v_columnas FROM jsonb_object_keys(h) k;
      EXECUTE format('INSERT INTO %I (%s) SELECT %2$s FROM jsonb_populate_record(NULL::%1$I, $1)', v_hija, v_columnas) USING h;
    END LOOP;
  END LOOP;
  RETURN v_id;
END;
$$;

CREATE OR REPLACE FUNCTION sp_crud_eliminar(p_tabla text, p_id integer)
RETURNS boolean LANGUAGE plpgsql AS $$
DECLARE
  v_id integer;
BEGIN
  EXECUTE format('DELETE FROM %I WHERE id = $1 RETURNING id', p_tabla) INTO v_id USING p_id;
  RETURN v_id IS NOT NULL;
EXCEPTION WHEN foreign_key_violation THEN
  RAISE EXCEPTION 'No se puede eliminar porque otros registros lo usan';
END;
$$;
