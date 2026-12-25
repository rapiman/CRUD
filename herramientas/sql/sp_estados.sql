-- Estados con aprobación (config/Estados.php). Lo instala herramientas/crear_tenant.php si algún módulo define "estados",
-- y se puede volver a ejecutar sin efectos.
--
-- Las reglas las cumple la base, así valen para el formulario, el calendario, la importación y los SP propios:
--   un registro nuevo parte en el estado inicial;
--   el estado cambia solo con sp_estados_cambiar;
--   en un estado bloqueado no se modifica ni se elimina el registro, ni sus filas hijas.
-- Quién hace el cambio lo informa la aplicación en crud.contexto, igual que en la auditoría.

CREATE TABLE IF NOT EXISTS sis_estados (
  id bigserial PRIMARY KEY,
  modulo text NOT NULL,
  registro_id bigint NOT NULL,
  cambio text,                    -- código del cambio; NULL al crear el registro
  de text,
  a text NOT NULL,
  comentario text,
  usuario_id integer,
  usuario text NOT NULL,
  fecha timestamptz NOT NULL DEFAULT now()
);
CREATE INDEX IF NOT EXISTS sis_estados_registro ON sis_estados (modulo, registro_id, id);

CREATE OR REPLACE FUNCTION sis_estados_anotar(p_modulo text, p_id bigint, p_cambio text, p_de text, p_a text, p_comentario text)
RETURNS void LANGUAGE sql AS $$
  INSERT INTO sis_estados (modulo, registro_id, cambio, de, a, comentario, usuario_id, usuario)
    SELECT p_modulo, p_id, p_cambio, p_de, p_a, p_comentario, (c->>'usuario_id')::integer, COALESCE(c->>'usuario', session_user)
    FROM (SELECT COALESCE(NULLIF(current_setting('crud.contexto', true), '')::jsonb, '{}') AS c) x;
$$;

-- El registro está en medio de un cambio de estado: su SP puede completarlo aunque el estado nuevo sea bloqueado
CREATE OR REPLACE FUNCTION sis_estados_en_cambio(p_modulo text, p_id bigint)
RETURNS boolean LANGUAGE sql STABLE AS $$
  SELECT starts_with(COALESCE(current_setting('crud.cambio_estado', true), ''), p_modulo || ':' || p_id || ':');
$$;

-- Argumentos: módulo y {"campo": "estado", "inicial": "Borrador", "bloqueados": ["Aprobada"]}
CREATE OR REPLACE FUNCTION sis_estados_revisar()
RETURNS trigger LANGUAGE plpgsql AS $$
DECLARE
  d jsonb := TG_ARGV[1]::jsonb;
  v_campo text := d->>'campo';
  v_viejo jsonb;
  v_nuevo jsonb;
BEGIN
  IF TG_OP = 'INSERT' THEN
    v_nuevo := to_jsonb(NEW);
    IF v_nuevo->>v_campo IS NULL THEN
      NEW := jsonb_populate_record(NEW, jsonb_build_object(v_campo, d->>'inicial'));
    ELSIF v_nuevo->>v_campo <> d->>'inicial' THEN
      RAISE EXCEPTION 'Un registro nuevo parte en el estado "%"', d->>'inicial';
    END IF;
    PERFORM sis_estados_anotar(TG_ARGV[0], (v_nuevo->>'id')::bigint, NULL, NULL, d->>'inicial', NULL);
    RETURN NEW;
  END IF;

  v_viejo := to_jsonb(OLD);
  IF TG_OP = 'DELETE' THEN
    IF d->'bloqueados' ? (v_viejo->>v_campo) THEN
      RAISE EXCEPTION 'Está en el estado "%" y no se puede eliminar', v_viejo->>v_campo;
    END IF;
    RETURN OLD;
  END IF;

  v_nuevo := to_jsonb(NEW);
  IF v_nuevo->'id' IS DISTINCT FROM v_viejo->'id' THEN
    RAISE EXCEPTION 'El número de un registro con estados no se puede cambiar';
  END IF;
  IF v_nuevo->>v_campo IS DISTINCT FROM v_viejo->>v_campo THEN
    IF current_setting('crud.cambio_estado', true) IS DISTINCT FROM format('%s:%s:%s', TG_ARGV[0], v_viejo->>'id', v_nuevo->>v_campo) THEN
      RAISE EXCEPTION 'El estado se cambia con sus botones, no al modificar el registro';
    END IF;
  ELSIF d->'bloqueados' ? (v_viejo->>v_campo) AND v_nuevo - 'updated_at' <> v_viejo - 'updated_at'
    AND NOT sis_estados_en_cambio(TG_ARGV[0], (v_viejo->>'id')::bigint) THEN
    RAISE EXCEPTION 'Está en el estado "%" y no se puede modificar', v_viejo->>v_campo;
  END IF;
  RETURN NEW;
END;
$$;

-- Filas hijas y relaciones de varios: siguen el estado de su registro. Argumentos: los mismos, y la columna que apunta a él
CREATE OR REPLACE FUNCTION sis_estados_revisar_hijas()
RETURNS trigger LANGUAGE plpgsql AS $$
DECLARE
  d jsonb := TG_ARGV[1]::jsonb;
  v_ids bigint[];
  v_id bigint;
  v_estado text;
BEGIN
  IF TG_OP <> 'INSERT' THEN v_ids := v_ids || (to_jsonb(OLD)->>TG_ARGV[2])::bigint; END IF;
  IF TG_OP <> 'DELETE' THEN v_ids := v_ids || (to_jsonb(NEW)->>TG_ARGV[2])::bigint; END IF;
  FOR v_id IN SELECT DISTINCT unnest(v_ids) LOOP
    -- Espera a quien esté cambiando el estado. Si el registro ya no está, se está eliminando junto con sus filas
    v_estado := NULL;
    EXECUTE format('SELECT %I::text FROM %I WHERE id = $1 FOR SHARE', d->>'campo', TG_ARGV[0]) INTO v_estado USING v_id;
    IF d->'bloqueados' ? v_estado AND NOT sis_estados_en_cambio(TG_ARGV[0], v_id) THEN
      RAISE EXCEPTION 'Está en el estado "%" y no se puede modificar', v_estado;
    END IF;
  END LOOP;
  RETURN COALESCE(NEW, OLD);
END;
$$;

-- p_hijas: tablas de sus filas hijas y relaciones de varios
CREATE OR REPLACE FUNCTION sp_estados_activar(p_modulo text, p_def jsonb, p_hijas text[])
RETURNS void LANGUAGE plpgsql AS $$
DECLARE
  v_campo text := p_def->>'campo';
  v_hija text;
  v_otros text;
BEGIN
  EXECUTE format('DROP TRIGGER IF EXISTS sis_estados ON %I', p_modulo);
  EXECUTE format('UPDATE %I SET %I = %L WHERE %2$I IS NULL', p_modulo, v_campo, p_def->>'inicial');
  EXECUTE format('SELECT string_agg(DISTINCT %1$I::text, '', '') FROM %2$I WHERE NOT $1 ? %1$I::text', v_campo, p_modulo)
    INTO v_otros USING p_def->'estados';
  IF v_otros IS NOT NULL THEN
    RAISE EXCEPTION '%: hay registros en estados que no están en la definición: %', p_modulo, v_otros;
  END IF;
  EXECUTE format('ALTER TABLE %I ALTER COLUMN %I SET DEFAULT %L, ALTER COLUMN %2$I SET NOT NULL', p_modulo, v_campo, p_def->>'inicial');
  EXECUTE format('CREATE TRIGGER sis_estados BEFORE INSERT OR UPDATE OR DELETE ON %I FOR EACH ROW EXECUTE FUNCTION sis_estados_revisar(%L, %L)',
    p_modulo, p_modulo, p_def::text);
  FOREACH v_hija IN ARRAY p_hijas LOOP
    EXECUTE format('DROP TRIGGER IF EXISTS sis_estados ON %I', v_hija);
    EXECUTE format('CREATE TRIGGER sis_estados BEFORE INSERT OR UPDATE OR DELETE ON %I FOR EACH ROW EXECUTE FUNCTION sis_estados_revisar_hijas(%L, %L, %L)',
      v_hija, p_modulo, p_def::text, p_modulo || '_id');
  END LOOP;
END;
$$;

-- Hace un cambio de estado. p_cambio sale de la configuración, no del navegador, y quien llama ya revisó el permiso:
--   {"campo": "estado", "codigo": "aprobar", "de": ["Por aprobar"], "a": "Aprobada", "comentario": true, "otraPersona": true, "sp": "sp_x"}
-- p_ultimo: último movimiento que vio la persona; si después hubo otro, no se cambia nada.
-- El SP propio recibe el id, corre con el estado ya cambiado y un RAISE EXCEPTION suyo deshace todo.
CREATE OR REPLACE FUNCTION sp_estados_cambiar(p_modulo text, p_id bigint, p_cambio jsonb, p_comentario text, p_ultimo bigint)
RETURNS text LANGUAGE plpgsql AS $$
DECLARE
  v_estado text;
  v_nuevo text := p_cambio->>'a';
  v_ultimo bigint;
  v_creador integer;
  v_quien integer := (NULLIF(current_setting('crud.contexto', true), '')::jsonb->>'usuario_id')::integer;
BEGIN
  EXECUTE format('SELECT %I::text FROM %I WHERE id = $1 FOR UPDATE', p_cambio->>'campo', p_modulo) INTO v_estado USING p_id;
  IF v_estado IS NULL THEN
    RAISE EXCEPTION 'El registro ya no existe';
  END IF;
  SELECT max(id) INTO v_ultimo FROM sis_estados WHERE modulo = p_modulo AND registro_id = p_id;
  IF v_ultimo IS DISTINCT FROM p_ultimo OR NOT p_cambio->'de' ? v_estado THEN
    RAISE EXCEPTION 'Otra persona cambió el estado, ahora es "%". Hay que revisar el registro de nuevo', v_estado;
  END IF;
  p_comentario := NULLIF(btrim(p_comentario), '');
  IF (p_cambio->>'comentario')::boolean AND p_comentario IS NULL THEN
    RAISE EXCEPTION 'Falta el comentario';
  END IF;
  IF (p_cambio->>'otraPersona')::boolean THEN
    SELECT usuario_id INTO v_creador FROM sis_estados WHERE modulo = p_modulo AND registro_id = p_id AND cambio IS NULL ORDER BY id LIMIT 1;
    IF v_quien IS NULL OR v_creador = v_quien THEN
      RAISE EXCEPTION 'Lo tiene que hacer una persona distinta de quien creó el registro';
    END IF;
  END IF;

  PERFORM set_config('crud.cambio_estado', format('%s:%s:%s', p_modulo, p_id, v_nuevo), true);
  EXECUTE format('UPDATE %I SET %I = $1%s WHERE id = $2', p_modulo, p_cambio->>'campo',
    CASE WHEN EXISTS (SELECT 1 FROM pg_attribute WHERE attrelid = format('%I', p_modulo)::regclass AND attname = 'updated_at' AND NOT attisdropped)
      THEN ', updated_at = CURRENT_TIMESTAMP' ELSE '' END) USING v_nuevo, p_id;
  IF p_cambio->>'sp' IS NOT NULL THEN
    EXECUTE format('SELECT %I($1)', p_cambio->>'sp') USING p_id::integer;
  END IF;
  PERFORM set_config('crud.cambio_estado', '', true);
  PERFORM sis_estados_anotar(p_modulo, p_id, p_cambio->>'codigo', v_estado, v_nuevo, p_comentario);
  RETURN v_nuevo;
END;
$$;
