# CRUD

Aplicación web para administrar registros de varios negocios (tenants) con una sola instalación. Los módulos, campos, listados, formularios, roles, avisos y paneles se definen en la base de datos, sin programar cada pantalla.

Usa PHP, PostgreSQL y Bootstrap. Para instalarla, seguir [INSTALAR.md](INSTALAR.md).

## Qué incluye

- Listados con filtros guardados, calendario, exportación a Excel e importación desde Excel.
- Registro en pestañas, con sus datos, archivos adjuntos, registros relacionados e historial de cambios.
- Estados con aprobación: qué cambios admite cada registro, quién puede hacerlos y cuándo deja de modificarse.
- Diseñador de pantalla: orden, nombres y visibilidad de campos, columnas y pestañas, para todos o por rol.
- Campos y módulos nuevos desde la pantalla, con listas, tablas de filas y campos calculados.
- API REST para que una IA use el sistema con un token y los permisos de un rol. Los usuarios, roles y tokens quedan fuera.
- Superadmin: una cuenta aparte que crea y desactiva tenants y administra a sus usuarios ADMIN, sin entrar a ellos. También por una API REST, con un token.
- Un tenant se puede crear desde una base de PostgreSQL que ya existe, copiada o usada directamente, o desde un respaldo: cada tabla que se elige queda como un módulo.
- Roles y permisos por módulo, panel de inicio, avisos por correo y auditoría.

## Licencia

Copyright (C) 2026 Juan Pablo Rapiman Risco

CRUD es software libre: puede redistribuirse y modificarse bajo los términos de la
[GNU Affero General Public License](LICENSE) publicada por la Free Software Foundation,
versión 3 o (a elección) cualquier versión posterior (`AGPL-3.0-or-later`).

Se distribuye con la esperanza de que sea útil, pero SIN NINGUNA GARANTÍA. Quien
ofrezca una versión modificada a usuarios a través de una red debe poner a su
disposición el código fuente correspondiente (sección 13 de la licencia).

`lib/phpmailer` es [PHPMailer](https://github.com/PHPMailer/PHPMailer) 6.12.0, sin cambios, y conserva su
propia licencia, la GNU LGPL versión 2.1 ([lib/phpmailer/LICENSE](lib/phpmailer/LICENSE)).
