-- Archivos adjuntos a los registros (config/Archivos.php). Lo instala herramientas/crear_tenant.php si algún módulo
-- tiene una pestaña con "archivos", y se puede volver a ejecutar sin efectos.
-- Aquí van los datos de cada archivo; el contenido queda en el disco del servidor, con "codigo" como nombre.

CREATE TABLE IF NOT EXISTS sis_archivos (
  id serial PRIMARY KEY,
  modulo text NOT NULL,
  registro_id bigint NOT NULL,
  nombre text NOT NULL,
  tipo text NOT NULL,
  tamano bigint NOT NULL,
  codigo text NOT NULL UNIQUE,
  usuario_id integer,
  usuario text NOT NULL,
  creado timestamptz NOT NULL DEFAULT now(),
  eliminado timestamptz          -- deja de verse; el contenido se borra del disco días después
);
CREATE INDEX IF NOT EXISTS sis_archivos_registro ON sis_archivos (modulo, registro_id) WHERE eliminado IS NULL;
CREATE INDEX IF NOT EXISTS sis_archivos_eliminado ON sis_archivos (eliminado) WHERE eliminado IS NOT NULL;

-- Al eliminar un registro se eliminan sus archivos. El argumento del trigger es el módulo.
CREATE OR REPLACE FUNCTION sis_archivos_del_registro()
RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
  UPDATE sis_archivos SET eliminado = now() WHERE modulo = TG_ARGV[0] AND registro_id = OLD.id AND eliminado IS NULL;
  RETURN NULL;
END;
$$;
