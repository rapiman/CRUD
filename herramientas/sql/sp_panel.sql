-- SP del panel de inicio: calculan los indicadores, gráficos y mapa definidos en "panel" del JSON del tenant.
-- Los instala herramientas/crear_tenant.php y se pueden volver a ejecutar sin efectos. Solo leen.
--
-- p_def es un bloque del panel, con las fechas ya resueltas por config/Panel.php:
--   {"modulo": "ventas", "hijos": "productos", "sumar": "cantidad", "filtro": [["stock", "<=", 5]],
--    "campoFecha": "fecha", "desde": "2026-12-01", "hasta": "2026-12-31",
--    "agrupar": "producto_id", "tabla": "productos", "mostrar": "nombre"}
-- Con "hijos", "agrupar", "sumar" y "promediar" son campos de las filas hijas; lo demás es del módulo.

CREATE OR REPLACE FUNCTION sp_panel_filtro(p_filtro jsonb)
RETURNS text LANGUAGE plpgsql IMMUTABLE AS $$
DECLARE
  f jsonb;
  v_sql text := '';
BEGIN
  FOR f IN SELECT * FROM jsonb_array_elements(COALESCE(p_filtro, '[]')) LOOP
    v_sql := v_sql || CASE
      WHEN f->>1 = 'vacio' THEN format(' AND NULLIF(t.%I::text, '''') IS NULL', f->>0)
      WHEN f->>1 = 'no_vacio' THEN format(' AND NULLIF(t.%I::text, '''') IS NOT NULL', f->>0)
      WHEN f->>1 IN ('=', '<>', '<', '<=', '>', '>=') THEN format(' AND t.%I %s %L', f->>0, f->>1, f->>2)
    END;
    IF v_sql IS NULL THEN
      RAISE EXCEPTION 'Filtro inválido en el panel: %', f;
    END IF;
  END LOOP;
  RETURN v_sql;
END;
$$;

-- FROM y WHERE del bloque. El número del panel y el listado que abre salen de aquí, por eso coinciden.
CREATE OR REPLACE FUNCTION sp_panel_origen(p_def jsonb)
RETURNS text LANGUAGE sql IMMUTABLE AS $$
  SELECT format(' FROM %I t', p_def->>'modulo')
    || CASE WHEN p_def ? 'hijos' THEN format(' JOIN %I h ON h.%I = t.id',
         (p_def->>'modulo') || '_' || (p_def->>'hijos'), (p_def->>'modulo') || '_id') ELSE '' END
    || ' WHERE true'
    || CASE WHEN p_def ? 'desde' THEN format(' AND t.%1$I >= %2$L::date AND t.%1$I < %3$L::date + 1',
         p_def->>'campoFecha', p_def->>'desde', p_def->>'hasta') ELSE '' END
    || sp_panel_filtro(p_def->'filtro');
$$;

-- Expresión por la que se agrupa: un día, el primer día del mes o el valor del campo, siempre como texto
CREATE OR REPLACE FUNCTION sp_panel_grupo(p_def jsonb)
RETURNS text LANGUAGE sql IMMUTABLE AS $$
  SELECT CASE WHEN p_def ? 'por'
    THEN format('to_char(date_trunc(%L, t.%I), ''YYYY-MM-DD'')', p_def->>'por', p_def->>'agrupar')
    ELSE format('%s.%I::text', CASE WHEN p_def ? 'hijos' THEN 'h' ELSE 't' END, p_def->>'agrupar') END;
$$;

-- Devuelve [{"clave": "3", "etiqueta": "Alimento", "valor": 12}]; sin "agrupar", una sola fila
CREATE OR REPLACE FUNCTION sp_panel_calcular(p_def jsonb)
RETURNS jsonb LANGUAGE plpgsql STABLE AS $$
DECLARE
  v_alias text := CASE WHEN p_def ? 'hijos' THEN 'h' ELSE 't' END;
  v_valor text;
  v_etiqueta text := 'g.clave';
  v_datos jsonb;
BEGIN
  v_valor := CASE
    WHEN p_def ? 'sumar' THEN format('COALESCE(sum(%s.%I), 0)', v_alias, p_def->>'sumar')
    WHEN p_def ? 'promediar' THEN format('round(avg(%s.%I), 2)', v_alias, p_def->>'promediar')
    ELSE 'count(*)' END;
  IF NOT p_def ? 'agrupar' THEN
    EXECUTE 'SELECT jsonb_build_array(jsonb_build_object(''valor'', ' || v_valor || '))' || sp_panel_origen(p_def) INTO v_datos;
    RETURN v_datos;
  END IF;
  IF p_def ? 'tabla' THEN
    v_etiqueta := format('(SELECT o.%I::text FROM %I o WHERE o.id::text = g.clave)', p_def->>'mostrar', p_def->>'tabla');
  END IF;
  EXECUTE format('SELECT jsonb_agg(jsonb_build_object(''clave'', g.clave, ''etiqueta'', %s, ''valor'', g.valor) ORDER BY g.valor DESC NULLS LAST, g.clave)
      FROM (SELECT %s AS clave, %s AS valor%s GROUP BY 1) g',
    v_etiqueta, sp_panel_grupo(p_def), v_valor, sp_panel_origen(p_def)) INTO v_datos;
  RETURN COALESCE(v_datos, '[]');
END;
$$;

-- Registros del módulo que cuenta el bloque. Con "grupo" en p_def, solo los de ese grupo (null = sin dato).
CREATE OR REPLACE FUNCTION sp_panel_ids(p_def jsonb)
RETURNS SETOF integer LANGUAGE plpgsql STABLE AS $$
BEGIN
  RETURN QUERY EXECUTE 'SELECT DISTINCT t.id' || sp_panel_origen(p_def)
    || CASE WHEN p_def ? 'grupo' THEN format(' AND %s IS NOT DISTINCT FROM %L', sp_panel_grupo(p_def), p_def->>'grupo') ELSE '' END;
END;
$$;

-- "campo" es de tipo ubicacion: guarda "latitud,longitud". "destacar" es un filtro como los demás.
CREATE OR REPLACE FUNCTION sp_panel_mapa(p_def jsonb)
RETURNS jsonb LANGUAGE plpgsql STABLE AS $$
DECLARE
  v_datos jsonb;
BEGIN
  EXECUTE format('SELECT jsonb_build_object(
      ''puntos'', COALESCE(jsonb_agg(jsonb_build_object(''id'', p.id, ''etiqueta'', p.etiqueta, ''destacado'', p.destacado,
        ''lat'', split_part(p.lugar, '','', 1)::numeric, ''lng'', split_part(p.lugar, '','', 2)::numeric) ORDER BY p.id) FILTER (WHERE p.lugar IS NOT NULL), ''[]''),
      ''sinUbicacion'', count(*) FILTER (WHERE p.lugar IS NULL))
    FROM (SELECT t.id, t.%I::text AS etiqueta, COALESCE(%s, false) AS destacado,
        CASE WHEN t.%I ~ ''^-?\d{1,2}(\.\d+)?,-?\d{1,3}(\.\d+)?$'' THEN t.%3$I END AS lugar %s) p',
    p_def->>'mostrar',
    CASE WHEN p_def ? 'destacar' THEN 'true' || sp_panel_filtro(p_def->'destacar') ELSE 'false' END,
    p_def->>'campo', sp_panel_origen(p_def)) INTO v_datos;
  RETURN v_datos;
END;
$$;
