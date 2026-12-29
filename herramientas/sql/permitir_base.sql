-- Permite al usuario del sistema (usuario_base.sql) trabajar en una base. Lo carga un superusuario en esa base; se puede cargar más de una vez.
--   psql -v ON_ERROR_STOP=1 -1 -v usuario=crud -v modo=usar -d LA_BASE -f herramientas/sql/permitir_base.sql
-- modo=usar: configuraciones_db, la base de un tenant, o la de otro sistema que un tenant va a usar directamente. Lo que es de un superusuario pasa a
--   ser del sistema, porque solo el dueño puede agregar campos; un superusuario sigue entrando igual. Lo que es de otro usuario sigue siendo de él.
-- modo=copiar: solo leer, para crear un tenant con una copia.
-- Hay que cargarla de nuevo si un superusuario crea después tablas o funciones ahí.
SELECT set_config('crud.usuario', :'usuario', true), set_config('crud.modo', :'modo', true) \g /dev/null
DO $$
DECLARE
  u text := current_setting('crud.usuario');
  usar boolean := current_setting('crud.modo') = 'usar';
  r record;
BEGIN
  IF current_setting('crud.modo') NOT IN ('usar', 'copiar') THEN RAISE EXCEPTION 'modo: usar o copiar'; END IF;
  IF EXISTS (SELECT 1 FROM pg_database d JOIN pg_auth_members m ON m.member = d.datdba WHERE d.datname = current_database() AND m.roleid = to_regrole('crud_importadas')) THEN
    RAISE EXCEPTION 'Es una base importada: se usa con su propio usuario';
  END IF;
  SET LOCAL lock_timeout = '5s';
  EXECUTE format('GRANT CONNECT ON DATABASE %I TO %I', current_database(), u);
  FOR r IN SELECT nspname, rolsuper FROM pg_namespace n JOIN pg_roles o ON o.oid = nspowner
      WHERE nspname !~ '^pg_' AND nspname NOT IN ('information_schema', 'crud_servidor')
        AND NOT EXISTS (SELECT 1 FROM pg_depend d WHERE d.classid = 'pg_namespace'::regclass AND d.objid = n.oid AND d.deptype = 'e') LOOP
    EXECUTE format('GRANT USAGE ON SCHEMA %I TO %I', r.nspname, u);
    EXECUTE format('GRANT SELECT ON ALL TABLES IN SCHEMA %I TO %I', r.nspname, u);
    EXECUTE format('GRANT SELECT ON ALL SEQUENCES IN SCHEMA %I TO %I', r.nspname, u);
    IF usar THEN
      EXECUTE format('GRANT CREATE ON SCHEMA %I TO %I', r.nspname, u);
      EXECUTE format('ALTER DEFAULT PRIVILEGES IN SCHEMA %I GRANT ALL ON TABLES TO %I', r.nspname, u);
      EXECUTE format('ALTER DEFAULT PRIVILEGES IN SCHEMA %I GRANT ALL ON SEQUENCES TO %I', r.nspname, u);
    END IF;
  END LOOP;
  IF NOT usar THEN RETURN; END IF;

  -- Con los permisos de otro dueño puede cambiar sus tablas, sin quitárselas
  FOR r IN SELECT DISTINCT o.rolname FROM pg_class c JOIN pg_namespace n ON n.oid = relnamespace JOIN pg_roles o ON o.oid = relowner
      WHERE nspname !~ '^pg_' AND nspname <> 'information_schema' AND relkind IN ('r', 'p') AND NOT o.rolsuper AND o.rolname <> u LOOP
    EXECUTE format('GRANT %I TO %I', r.rolname, u);
  END LOOP;
  FOR r IN
    WITH mios AS (SELECT n.oid, n.nspname FROM pg_namespace n WHERE nspname !~ '^pg_' AND nspname NOT IN ('information_schema', 'crud_servidor')),
      extension AS (SELECT classid, objid FROM pg_depend WHERE deptype = 'e'),
      jefes AS (SELECT oid FROM pg_roles WHERE rolsuper)
    SELECT 1 AS orden, CASE relkind WHEN 'v' THEN 'VIEW' WHEN 'm' THEN 'MATERIALIZED VIEW' WHEN 'S' THEN 'SEQUENCE' WHEN 'f' THEN 'FOREIGN TABLE' WHEN 'c' THEN 'TYPE' ELSE 'TABLE' END AS tipo, c.oid::regclass::text AS nombre
      FROM pg_class c JOIN mios ON mios.oid = relnamespace WHERE relkind IN ('r', 'p', 'v', 'm', 'f', 'S', 'c') AND relowner IN (SELECT oid FROM jefes)
        AND NOT EXISTS (SELECT 1 FROM extension e WHERE e.classid = 'pg_class'::regclass AND e.objid = c.oid)
        AND NOT (relkind = 'S' AND EXISTS (SELECT 1 FROM pg_depend d WHERE d.classid = 'pg_class'::regclass AND d.objid = c.oid AND d.deptype IN ('a', 'i') AND d.refclassid = 'pg_class'::regclass))
    UNION ALL SELECT 2, 'ROUTINE', p.oid::regprocedure::text FROM pg_proc p JOIN mios ON mios.oid = pronamespace WHERE proowner IN (SELECT oid FROM jefes)
        AND NOT EXISTS (SELECT 1 FROM extension e WHERE e.classid = 'pg_proc'::regclass AND e.objid = p.oid)
    UNION ALL SELECT 3, 'TYPE', t.oid::regtype::text FROM pg_type t JOIN mios ON mios.oid = typnamespace WHERE typtype IN ('e', 'd', 'r') AND typowner IN (SELECT oid FROM jefes)
        AND NOT EXISTS (SELECT 1 FROM extension e WHERE e.classid = 'pg_type'::regclass AND e.objid = t.oid)
    ORDER BY 1, 3 LOOP
    EXECUTE format('ALTER %s %s OWNER TO %I', r.tipo, r.nombre, u);
  END LOOP;
END $$;
