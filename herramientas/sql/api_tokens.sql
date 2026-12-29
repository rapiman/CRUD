-- Tokens de la API para IA (api/v1.php, api/tokens.php). Se carga en configuraciones_db; se puede cargar más de una vez.
-- La identidad de cada token es una fila de usuarios con su rol y sin clave (password_hash '!api'): no puede iniciar sesión.
-- Del token se guarda solo su SHA-256.
CREATE TABLE IF NOT EXISTS public.cfg_api_tokens (
    id serial PRIMARY KEY,
    tenant_id integer NOT NULL,
    usuario_id integer NOT NULL REFERENCES public.usuarios (id) ON DELETE CASCADE,
    token_hash character(64) NOT NULL UNIQUE,
    creado timestamptz NOT NULL DEFAULT now(),
    creado_por varchar(50),
    expira timestamptz NOT NULL,
    anulado timestamptz,
    anulado_por varchar(50),
    ultimo_uso timestamptz,
    ultima_ip varchar(64)
);
CREATE INDEX IF NOT EXISTS idx_cfg_api_tokens_tenant ON public.cfg_api_tokens (tenant_id);
