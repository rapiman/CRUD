# Instalar desde cero

El repositorio lleva solo la estructura de las bases, sin datos. Las copias de bases (`pg_dump`) no se suben: `.gitignore` las excluye.

Hace falta un servidor web con PHP 8.1 o superior (extensiones `pgsql` y `mbstring`) y PostgreSQL 14 o superior.

1. Crear la base de configuración y cargar la estructura:

   ```
   createdb -T template0 -E UTF8 configuraciones_db
   psql -v ON_ERROR_STOP=1 -1 -d configuraciones_db -f herramientas/sql/configuraciones_db.sql
   psql -v ON_ERROR_STOP=1 -1 -d configuraciones_db -f herramientas/sql/sp_ingresos.sql
   psql -v ON_ERROR_STOP=1 -1 -d configuraciones_db -f herramientas/sql/api_tokens.sql
   psql -v ON_ERROR_STOP=1 -1 -d configuraciones_db -f herramientas/sql/superadmin.sql
   ```

   Lo hace un superusuario de PostgreSQL, igual que el paso siguiente, que crea el usuario con que trabaja el sistema, `crud`, sin privilegios de administrador. La contraseña se pide por teclado.

   ```
   psql -v ON_ERROR_STOP=1 -1 -v usuario=crud -d configuraciones_db -f herramientas/sql/usuario_base.sql
   psql -v ON_ERROR_STOP=1 -1 -v usuario=crud -v modo=usar -d configuraciones_db -f herramientas/sql/permitir_base.sql
   psql -d configuraciones_db -c '\password crud'
   ```

2. Copiar `config/db.local.php.example` como `config/db.local.php` y completar el servidor y la clave del usuario `crud`. Para enviar correos, hacer lo mismo con `config/mail.local.php.example`.

3. Crear el primer tenant. Esto crea su base, sus tablas, los roles y el primer usuario, con rol ADMIN. La clave se pide por teclado.

   ```
   php herramientas/crear_tenant.php herramientas/ejemplos/veterinaria.json
   php herramientas/crear_tenant.php herramientas/ejemplos/veterinaria.json --aplicar
   ```

   El primer comando solo muestra el plan. Para otro negocio, copiar `veterinaria.json` y cambiarlo.

4. Abrir `index.html?tenant=VETERINARIA` e ingresar con el usuario `admin`.

   Con el rol ADMIN se pueden crear módulos y campos, y cambiar el diseño de las pantallas, sin editar el archivo. El diseñador cambia las tablas solo en las bases que crea `crear_tenant.php` y en los módulos con SP genéricos.

5. Impedir que se vean desde el navegador las carpetas internas. Con Apache, usar `herramientas/apache/crud.conf`, ajustando la ruta. Con otro servidor, bloquear lo mismo.

Opcional:

- Tenants desde una base que ya existe en el servidor: el sistema solo entra a las que se le permiten. Un superusuario carga `herramientas/sql/permitir_base.sql` en esa base, con `-v modo=copiar` para crear el tenant con una copia, o `-v modo=usar` para usarla directamente. Los respaldos que se suben desde la pantalla no lo necesitan.
- Actualizar una instalación que usaba otro usuario: cargar `usuario_base.sql` en `configuraciones_db`, y `permitir_base.sql` con `modo=usar` en ella y en la base de cada tenant. Después, cambiar el usuario y la clave en `config/db.local.php` y en `cfg_sistema` (`tenant.data_db_user` y `tenant.data_db_password`).
- Datos inventados para ver el panel con contenido: `psql -v ON_ERROR_STOP=1 -1 -d veterinaria -f herramientas/ejemplos/veterinaria_datos.sql`
- Archivos adjuntos: crear `/var/lib/crud-archivos`, del usuario del servidor web y con permisos 750.
- Avisos por correo: instalar `herramientas/systemd/crud-avisos.service` y `crud-avisos.timer`, ajustando la ruta.
- Respaldo diario de las bases y los archivos: `herramientas/respaldo.php`, que se programa con `crud-respaldo.service`, `crud-respaldo.timer` y `crud-respaldo-aviso.service`, de `herramientas/systemd`, ajustando la ruta. Quedan en `/var/backups/crud` y se conservan 14 días. Con `RESPALDO_CORREO` en `config/mail.local.php` llega un correo si falla.
- Aviso por correo de los errores internos: `crud-errores.service` y `crud-errores.timer`, con el mismo correo.
- Actualizar una instalación anterior: cargar `herramientas/sql/sp_crud.sql` y `herramientas/sql/sis_envios.sql` en la base de cada tenant, con el usuario `crud`.
- API para IA: con `"api": true` en el archivo del tenant, un administrador crea los tokens en Administración, Acceso de IA. Debe usarse con HTTPS. `GET api/v1.php` con el encabezado `Authorization: Bearer` entrega la guía de rutas. Para quitarla, `"api": false`.
- Superadmin: `php herramientas/superadmin.php nombre` crea una cuenta aparte, con la clave por teclado. Con ella se ingresa por `index.html`, con el código de la empresa vacío o en la dirección de cualquier tenant, para crear tenants y administrar a sus usuarios ADMIN. El mismo comando cambia la clave. En su menú, Acceso por API crea los tokens para hacer lo mismo desde un programa: `GET api/superadmin-v1.php` con el encabezado `Authorization: Bearer` entrega la guía de rutas. Al actualizar una instalación, volver a cargar `herramientas/sql/superadmin.sql`. Debe usarse con HTTPS.

`configuraciones_db.sql` corresponde a la estructura del 2026-12-25. La tabla `cfg_deshacer`, que guarda el último cambio del diseñador para poder deshacerlo, la crea el sistema cuando se usa. Si cambia una tabla o función de `configuraciones_db`, hay que actualizarlo.
