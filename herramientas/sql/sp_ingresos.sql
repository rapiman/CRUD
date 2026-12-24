-- Límite de intentos de ingreso (api/auth.php). Se carga en configuraciones_db; se puede cargar más de una vez.
-- En 15 minutos: 5 por usuario y dirección, 20 por dirección y 50 por usuario.
CREATE TABLE IF NOT EXISTS public.ingresos_intentos (
    id bigserial PRIMARY KEY,
    tenant_id integer NOT NULL,
    username varchar(100) NOT NULL,
    ip varchar(45) NOT NULL,
    creado timestamptz NOT NULL DEFAULT clock_timestamp()
);
CREATE INDEX IF NOT EXISTS idx_ingresos_intentos_ip ON public.ingresos_intentos (ip, creado);
CREATE INDEX IF NOT EXISTS idx_ingresos_intentos_usuario ON public.ingresos_intentos (tenant_id, username, creado);

-- Anota un intento. Devuelve 0 si se puede revisar la clave, o los segundos que faltan para poder intentar.
CREATE OR REPLACE FUNCTION public.sp_ingresos_intento(p_tenant_id integer, p_username text, p_ip text)
RETURNS integer LANGUAGE plpgsql AS $$
DECLARE
    v_usuario text := lower(left(coalesce(p_username, ''), 100));
    v_ip text := left(coalesce(p_ip, ''), 45);
    v_libre timestamptz;
BEGIN
    PERFORM pg_advisory_xact_lock(hashtext('sp_ingresos_intento'));
    DELETE FROM public.ingresos_intentos WHERE creado < clock_timestamp() - interval '15 minutes';
    -- El intento que debe vencer para bajar del límite
    SELECT max(t.creado) INTO v_libre FROM (
        (SELECT creado FROM public.ingresos_intentos WHERE tenant_id = p_tenant_id AND username = v_usuario AND ip = v_ip ORDER BY creado DESC OFFSET 4 LIMIT 1)
        UNION ALL
        (SELECT creado FROM public.ingresos_intentos WHERE ip = v_ip ORDER BY creado DESC OFFSET 19 LIMIT 1)
        UNION ALL
        (SELECT creado FROM public.ingresos_intentos WHERE tenant_id = p_tenant_id AND username = v_usuario ORDER BY creado DESC OFFSET 49 LIMIT 1)
    ) t;
    IF v_libre IS NOT NULL THEN
        RETURN greatest(1, ceil(extract(epoch FROM v_libre + interval '15 minutes' - clock_timestamp()))::integer);
    END IF;
    INSERT INTO public.ingresos_intentos (tenant_id, username, ip) VALUES (p_tenant_id, v_usuario, v_ip);
    RETURN 0;
END;
$$;

-- Ingresó bien: se olvidan sus intentos desde esa dirección.
CREATE OR REPLACE FUNCTION public.sp_ingresos_correcto(p_tenant_id integer, p_username text, p_ip text)
RETURNS void LANGUAGE sql AS $$
    DELETE FROM public.ingresos_intentos
    WHERE tenant_id = p_tenant_id AND username = lower(left(coalesce(p_username, ''), 100)) AND ip = left(coalesce(p_ip, ''), 45);
$$;
