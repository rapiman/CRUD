# Instalar desde cero

El repositorio lleva solo la estructura de las bases, sin datos. Las copias de bases (`pg_dump`) no se suben: `.gitignore` las excluye.

Hace falta un servidor web con PHP 8.1 o superior (extensiones `pgsql` y `mbstring`) y PostgreSQL 14 o superior.

1. Crear la base de configuración y cargar la estructura:

   ```
   createdb -T template0 -E UTF8 configuraciones_db
   psql -v ON_ERROR_STOP=1 -1 -d configuraciones_db -f herramientas/sql/configuraciones_db.sql
   psql -v ON_ERROR_STOP=1 -1 -d configuraciones_db -f herramientas/sql/sp_ingresos.sql
   ```

2. Copiar `config/db.local.php.example` como `config/db.local.php` y completar servidor, usuario y clave de PostgreSQL. El usuario debe poder crear bases. Para enviar correos, hacer lo mismo con `config/mail.local.php.example`.

3. Crear el primer tenant. Esto crea su base, sus tablas, los roles y el primer usuario, con rol ADMIN. La clave se pide por teclado.

   ```
   php herramientas/crear_tenant.php herramientas/ejemplos/veterinaria.json
   php herramientas/crear_tenant.php herramientas/ejemplos/veterinaria.json --aplicar
   ```

   El primer comando solo muestra el plan. Para otro negocio, copiar `veterinaria.json` y cambiarlo.

4. Abrir `index.html?tenant=VETERINARIA` e ingresar con el usuario `admin`.

5. Impedir que se vean desde el navegador las carpetas internas. Con Apache, usar `herramientas/apache/crud.conf`, ajustando la ruta. Con otro servidor, bloquear lo mismo.

Opcional:

- Datos inventados para ver el panel con contenido: `psql -v ON_ERROR_STOP=1 -1 -d veterinaria -f herramientas/ejemplos/veterinaria_datos.sql`
- Archivos adjuntos: crear `/var/lib/crud-archivos`, del usuario del servidor web y con permisos 750.
- Avisos por correo: instalar `herramientas/systemd/crud-avisos.service` y `crud-avisos.timer`, ajustando la ruta.

`configuraciones_db.sql` corresponde a la estructura del 2026-12-24. Si cambia una tabla o función de `configuraciones_db`, hay que actualizarlo.
