-- Superadmin: crea y administra tenants y sus usuarios ADMIN (superadmin.html, api/superadmin.php). Se carga en configuraciones_db; se puede cargar más de una vez.
-- Es una cuenta aparte de las de los tenants: no entra a ellos ni ve sus datos. Se crea con herramientas/superadmin.php.
CREATE TABLE IF NOT EXISTS public.cfg_superadmins (
    id serial PRIMARY KEY,
    username varchar(50) NOT NULL,
    password_hash varchar(255) NOT NULL,
    activo boolean NOT NULL DEFAULT true,
    creado timestamptz NOT NULL DEFAULT now()
);
CREATE UNIQUE INDEX IF NOT EXISTS uk_cfg_superadmins_username ON public.cfg_superadmins (lower(username));

-- Vence a las 2 horas sin uso. Del token se guarda solo su SHA-256.
CREATE TABLE IF NOT EXISTS public.cfg_superadmin_sesiones (
    token_hash character(64) PRIMARY KEY,
    superadmin_id integer NOT NULL REFERENCES public.cfg_superadmins (id) ON DELETE CASCADE,
    creada timestamptz NOT NULL DEFAULT now(),
    expira timestamptz NOT NULL DEFAULT now() + interval '2 hours',
    ip varchar(64)
);

-- Tokens de su API (api/superadmin-v1.php). Del token se guarda solo su SHA-256.
CREATE TABLE IF NOT EXISTS public.cfg_superadmin_tokens (
    id serial PRIMARY KEY,
    superadmin_id integer NOT NULL REFERENCES public.cfg_superadmins (id) ON DELETE CASCADE,
    nombre varchar(50) NOT NULL,
    token_hash character(64) NOT NULL UNIQUE,
    creado timestamptz NOT NULL DEFAULT now(),
    expira timestamptz NOT NULL,
    anulado timestamptz,
    ultimo_uso timestamptz,
    ultima_ip varchar(64)
);
CREATE UNIQUE INDEX IF NOT EXISTS uk_cfg_superadmin_tokens_nombre ON public.cfg_superadmin_tokens (superadmin_id, lower(nombre)) WHERE anulado IS NULL;

-- Lo que hizo cada superadmin. Lo de un tenant con auditoría se anota además en la suya.
CREATE TABLE IF NOT EXISTS public.cfg_superadmin_registro (
    id bigserial PRIMARY KEY,
    fecha timestamptz NOT NULL DEFAULT now(),
    superadmin varchar(50) NOT NULL,
    accion varchar(40) NOT NULL,
    tenant varchar(50),
    detalle jsonb,
    ip varchar(64)
);
