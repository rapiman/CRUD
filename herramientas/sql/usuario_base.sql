-- Usuario de PostgreSQL propio para el sistema, sin ser superusuario. Lo carga un superusuario en configuraciones_db; se puede cargar más de una vez:
--   psql -v ON_ERROR_STOP=1 -1 -v usuario=crud -d configuraciones_db -f herramientas/sql/usuario_base.sql
--   psql -d configuraciones_db -c '\password crud'
-- Después se carga permitir_base.sql en configuraciones_db y en la base de cada tenant.
-- Puede crear bases, pero no usuarios. Los de las bases importadas (config/ImportarBase.php) los crea con estas funciones, que no sirven para ningún otro.
SELECT set_config('crud.usuario', :'usuario', true) \g /dev/null
DO $$
DECLARE u text := current_setting('crud.usuario');
BEGIN
  IF to_regrole(quote_ident(u)) IS NULL THEN EXECUTE format('CREATE ROLE %I LOGIN NOSUPERUSER CREATEDB NOCREATEROLE NOREPLICATION NOBYPASSRLS', u); END IF;
  IF to_regrole('crud_importadas') IS NULL THEN CREATE ROLE crud_importadas NOLOGIN; END IF;
END $$;

CREATE SCHEMA IF NOT EXISTS crud_servidor;
REVOKE ALL ON SCHEMA crud_servidor FROM PUBLIC;

-- Se detiene si no es el usuario de una base importada
CREATE OR REPLACE FUNCTION crud_servidor.revisar(p_base text) RETURNS void LANGUAGE plpgsql SET search_path = pg_catalog, pg_temp AS $$
BEGIN
  IF p_base IS NULL OR p_base !~ '^importada_[0-9a-f]{12}$' OR NOT EXISTS (SELECT 1 FROM pg_auth_members m JOIN pg_roles r ON r.oid = m.member
      WHERE m.roleid = 'crud_importadas'::regrole AND r.rolname = p_base AND NOT r.rolsuper) THEN RAISE EXCEPTION 'No es una base importada'; END IF;
END $$;

CREATE OR REPLACE FUNCTION crud_servidor.importada_crear(p_base text) RETURNS void LANGUAGE plpgsql SECURITY DEFINER SET search_path = pg_catalog, pg_temp AS $$
BEGIN
  IF p_base IS NULL OR p_base !~ '^importada_[0-9a-f]{12}$' THEN RAISE EXCEPTION 'Nombre no válido'; END IF;
  EXECUTE format('CREATE ROLE %I LOGIN NOSUPERUSER NOCREATEDB NOCREATEROLE NOREPLICATION NOBYPASSRLS CONNECTION LIMIT 30 IN ROLE crud_importadas', p_base);
END $$;

-- La base recién creada pasa a ser de su usuario, y nadie más entra
CREATE OR REPLACE FUNCTION crud_servidor.importada_entregar(p_base text) RETURNS void LANGUAGE plpgsql SECURITY DEFINER SET search_path = pg_catalog, pg_temp AS $$
BEGIN
  PERFORM crud_servidor.revisar(p_base);
  IF NOT EXISTS (SELECT 1 FROM pg_database WHERE datname = p_base AND pg_get_userbyid(datdba) = session_user) THEN RAISE EXCEPTION 'La base no es de quien la entrega'; END IF;
  EXECUTE format('ALTER DATABASE %I OWNER TO %1$I', p_base);
  EXECUTE format('REVOKE ALL ON DATABASE %I FROM PUBLIC', p_base);
END $$;

CREATE OR REPLACE FUNCTION crud_servidor.importada_clave(p_base text, p_clave text) RETURNS void LANGUAGE plpgsql SECURITY DEFINER SET search_path = pg_catalog, pg_temp AS $$
BEGIN
  PERFORM crud_servidor.revisar(p_base);
  IF p_clave IS NULL OR p_clave !~ '^[0-9a-f]{48}$' THEN RAISE EXCEPTION 'Contraseña no válida'; END IF;
  EXECUTE format('ALTER ROLE %I PASSWORD %L', p_base, p_clave);
END $$;

-- La base y su usuario cambian de nombre juntos: al pasar a ser de un tenant, o de vuelta si el alta falla
CREATE OR REPLACE FUNCTION crud_servidor.importada_renombrar(p_desde text, p_hacia text) RETURNS void LANGUAGE plpgsql SECURITY DEFINER SET search_path = pg_catalog, pg_temp AS $$
DECLARE v_ida boolean := p_desde ~ '^importada_[0-9a-f]{12}$'; v_otro text := CASE WHEN p_desde ~ '^importada_[0-9a-f]{12}$' THEN p_hacia ELSE p_desde END;
BEGIN
  IF p_desde IS NULL OR p_hacia IS NULL OR v_otro !~ '^[a-z][a-z0-9_]{0,62}$' OR v_otro ~ '^pg_' OR (NOT v_ida AND p_hacia !~ '^importada_[0-9a-f]{12}$') THEN RAISE EXCEPTION 'Nombre no válido'; END IF;
  IF NOT EXISTS (SELECT 1 FROM pg_auth_members m JOIN pg_roles r ON r.oid = m.member JOIN pg_database d ON d.datdba = r.oid
      WHERE m.roleid = 'crud_importadas'::regrole AND r.rolname = p_desde AND d.datname = p_desde AND NOT r.rolsuper) THEN RAISE EXCEPTION 'No es una base importada'; END IF;
  EXECUTE format('ALTER DATABASE %I RENAME TO %I', p_desde, p_hacia);
  EXECUTE format('ALTER ROLE %I RENAME TO %I', p_desde, p_hacia);
END $$;

-- Para borrarla: la base vuelve a quien llama, que la elimina, y después se quita su usuario
CREATE OR REPLACE FUNCTION crud_servidor.importada_soltar(p_base text) RETURNS void LANGUAGE plpgsql SECURITY DEFINER SET search_path = pg_catalog, pg_temp AS $$
BEGIN
  IF to_regrole(quote_ident(p_base)) IS NULL THEN RETURN; END IF;
  PERFORM crud_servidor.revisar(p_base);
  IF NOT EXISTS (SELECT 1 FROM pg_database WHERE datname = p_base AND pg_get_userbyid(datdba) = p_base) THEN RETURN; END IF;
  EXECUTE format('ALTER ROLE %I NOLOGIN', p_base);
  PERFORM pg_terminate_backend(pid) FROM pg_stat_activity WHERE datname = p_base;
  EXECUTE format('ALTER DATABASE %I OWNER TO %I', p_base, session_user);
END $$;

CREATE OR REPLACE FUNCTION crud_servidor.importada_quitar(p_base text) RETURNS void LANGUAGE plpgsql SECURITY DEFINER SET search_path = pg_catalog, pg_temp AS $$
BEGIN
  IF to_regrole(quote_ident(p_base)) IS NULL THEN RETURN; END IF;
  PERFORM crud_servidor.revisar(p_base);
  EXECUTE format('DROP ROLE %I', p_base);
END $$;

REVOKE ALL ON ALL FUNCTIONS IN SCHEMA crud_servidor FROM PUBLIC;
GRANT USAGE ON SCHEMA crud_servidor TO :"usuario";
GRANT EXECUTE ON ALL FUNCTIONS IN SCHEMA crud_servidor TO :"usuario";
