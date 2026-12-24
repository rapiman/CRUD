-- Avisos definidos en "avisos" del JSON del tenant: qué registros se avisaron, los correos y lo que vio cada usuario.
-- Los instala herramientas/crear_tenant.php, después de sp_panel.sql, y se pueden volver a ejecutar sin efectos.

-- Un registro por cada vez que algo pasó a cumplir un aviso. Mientras "resuelto" está vacío no se vuelve a avisar.
CREATE TABLE IF NOT EXISTS sis_avisos (
  id serial PRIMARY KEY,
  aviso text NOT NULL,             -- "codigo" del aviso
  registro_id integer NOT NULL,
  clave text NOT NULL DEFAULT '',  -- la fecha avisada: si cambia, corresponde avisar de nuevo
  creado timestamptz NOT NULL DEFAULT now(),
  resuelto timestamptz
);
CREATE UNIQUE INDEX IF NOT EXISTS sis_avisos_abiertos ON sis_avisos (aviso, registro_id) WHERE resuelto IS NULL;

CREATE TABLE IF NOT EXISTS sis_avisos_correos (
  id serial PRIMARY KEY,
  aviso text NOT NULL,
  destino text NOT NULL,
  asunto text NOT NULL,
  texto text NOT NULL,
  estado text NOT NULL DEFAULT 'pendiente' CHECK (estado IN ('pendiente', 'enviado', 'fallido', 'omitido')),
  intentos integer NOT NULL DEFAULT 0,
  detalle text,                    -- motivo, si falló o se omitió
  creado timestamptz NOT NULL DEFAULT now(),
  ultimo_intento timestamptz
);
CREATE INDEX IF NOT EXISTS sis_avisos_correos_pendientes ON sis_avisos_correos (id) WHERE estado = 'pendiente';

CREATE TABLE IF NOT EXISTS sis_avisos_vistos (
  usuario_id integer PRIMARY KEY,  -- usuarios.id de configuraciones_db
  hasta integer NOT NULL           -- último sis_avisos.id que vio en la campana
);

-- Cierra lo que dejó de cumplirse y, con p_abrir, anota lo nuevo. Devuelve los registros nuevos.
-- p_def es un bloque como los de sp_panel_origen, más "codigo". Con fecha, un aviso sigue abierto hasta que pasa el día.
CREATE OR REPLACE FUNCTION sp_avisos_revisar(p_def jsonb, p_hoy date, p_abrir boolean)
RETURNS SETOF integer LANGUAGE plpgsql AS $$
DECLARE
  v_clave text := CASE WHEN p_def ? 'campoFecha'
    THEN format('COALESCE(to_char(t.%I, ''YYYY-MM-DD HH24:MI''), '''')', p_def->>'campoFecha') ELSE '''''' END;
BEGIN
  EXECUTE format('UPDATE sis_avisos a SET resuelto = now() WHERE a.aviso = %L AND a.resuelto IS NULL
      AND NOT EXISTS (SELECT 1 %s AND t.id = a.registro_id AND %s = a.clave %s)',
    p_def->>'codigo', sp_panel_origen(p_def - 'desde' - 'hasta'), v_clave,
    CASE WHEN p_def ? 'campoFecha' THEN format('AND t.%I >= %L::date', p_def->>'campoFecha', p_hoy) ELSE '' END);
  IF p_abrir THEN
    RETURN QUERY EXECUTE format('INSERT INTO sis_avisos (aviso, registro_id, clave) SELECT %L, t.id, %s %s ORDER BY 3, 2
        ON CONFLICT DO NOTHING RETURNING registro_id', p_def->>'codigo', v_clave, sp_panel_origen(p_def));
  END IF;
END;
$$;

CREATE OR REPLACE FUNCTION sp_avisos_encolar(p_aviso text, p_destino text, p_asunto text, p_texto text, p_omitir text DEFAULT NULL)
RETURNS integer LANGUAGE sql AS $$
  INSERT INTO sis_avisos_correos (aviso, destino, asunto, texto, estado, detalle)
  VALUES (p_aviso, p_destino, p_asunto, p_texto, CASE WHEN p_omitir IS NULL THEN 'pendiente' ELSE 'omitido' END, p_omitir) RETURNING id;
$$;

-- Hasta tres intentos: al momento, a los 5 minutos y a la hora. No más de 50 correos por vuelta.
CREATE OR REPLACE FUNCTION sp_avisos_pendientes()
RETURNS SETOF sis_avisos_correos LANGUAGE sql STABLE AS $$
  SELECT * FROM sis_avisos_correos WHERE estado = 'pendiente' AND (ultimo_intento IS NULL
      OR ultimo_intento < now() - CASE intentos WHEN 1 THEN interval '4 minutes' ELSE interval '59 minutes' END)
  ORDER BY id LIMIT 50;
$$;

-- p_error vacío = enviado
CREATE OR REPLACE FUNCTION sp_avisos_resultado(p_id integer, p_error text)
RETURNS text LANGUAGE sql AS $$
  UPDATE sis_avisos_correos SET intentos = intentos + 1, ultimo_intento = now(), detalle = NULLIF(p_error, ''),
      estado = CASE WHEN p_error = '' THEN 'enviado' WHEN intentos >= 2 THEN 'fallido' ELSE 'pendiente' END
  WHERE id = p_id RETURNING estado;
$$;

-- Lo que muestra la campana: [{"codigo", "total", "nuevos", "ultimo", "ids": los 5 primeros}]
CREATE OR REPLACE FUNCTION sp_avisos_campana(p_codigos jsonb, p_usuario integer)
RETURNS jsonb LANGUAGE sql STABLE AS $$
  SELECT COALESCE(jsonb_agg(x), '[]') FROM (
    SELECT a.aviso AS codigo, count(*) AS total, max(a.id) AS ultimo,
        count(*) FILTER (WHERE a.id > COALESCE((SELECT v.hasta FROM sis_avisos_vistos v WHERE v.usuario_id = p_usuario), 0)) AS nuevos,
        to_jsonb((array_agg(a.registro_id ORDER BY a.clave, a.id DESC))[1:5]) AS ids
    FROM sis_avisos a WHERE a.resuelto IS NULL AND a.aviso IN (SELECT jsonb_array_elements_text(p_codigos))
    GROUP BY a.aviso) x;
$$;

CREATE OR REPLACE FUNCTION sp_avisos_ids(p_aviso text)
RETURNS SETOF integer LANGUAGE sql STABLE AS $$
  SELECT registro_id FROM sis_avisos WHERE aviso = p_aviso AND resuelto IS NULL;
$$;

CREATE OR REPLACE FUNCTION sp_avisos_visto(p_usuario integer, p_hasta integer)
RETURNS void LANGUAGE sql AS $$
  INSERT INTO sis_avisos_vistos VALUES (p_usuario, LEAST(p_hasta, (SELECT COALESCE(max(id), 0) FROM sis_avisos)))
  ON CONFLICT (usuario_id) DO UPDATE SET hasta = GREATEST(sis_avisos_vistos.hasta, EXCLUDED.hasta);
$$;

CREATE OR REPLACE FUNCTION sp_avisos_limpiar()
RETURNS void LANGUAGE sql AS $$
  DELETE FROM sis_avisos WHERE resuelto < now() - interval '90 days';
  DELETE FROM sis_avisos_correos WHERE estado <> 'pendiente' AND creado < now() - interval '90 days';
$$;
