-- Datos inventados para ver el panel de la veterinaria con contenido. Se cargan una sola vez, en la base del tenant:
--   psql -v ON_ERROR_STOP=1 -1 -d veterinaria -f veterinaria_datos.sql
-- Las fechas se calculan desde el día en que se carga. Las ventas pasan por el SP propio, así que descuentan stock.
DO $$
DECLARE
  v_hoy date := (now() AT TIME ZONE 'America/Santiago')::date;
  v_mascotas integer[];
  v_vets integer[];
  v_duenos integer[];
  v_prod integer[];
  v_dia date;
  i integer;
  n integer := 0;
BEGIN
  IF EXISTS (SELECT 1 FROM productos) THEN
    RAISE EXCEPTION 'La base ya tiene productos; los datos de ejemplo se cargan una sola vez';
  END IF;

  INSERT INTO veterinarios (nombre, especialidad, activo)
    SELECT 'Marta Vidal', 'Dermatología', true WHERE NOT EXISTS (SELECT 1 FROM veterinarios WHERE nombre = 'Marta Vidal');
  WITH d AS (
    INSERT INTO duenos (nombre, telefono, direccion, a_domicilio, ubicacion) VALUES
      ('Elena Fuentes', '+56 9 5555 0101', 'Ñuñoa', true, '-33.4569,-70.5975'),
      ('Tomás Araya', '+56 9 5555 0102', 'Providencia', false, '-33.4314,-70.6093'),
      ('Paula Contreras', '+56 9 5555 0103', 'La Reina', true, '-33.4453,-70.5400'),
      ('Diego Morales', '+56 9 5555 0104', 'Santiago centro', false, '-33.4420,-70.6540'),
      ('Isabel Lagos', '+56 9 5555 0105', 'Macul', false, '-33.4870,-70.5990'),
      ('Hugo Tapia', '+56 9 5555 0106', 'Las Condes', true, '-33.4120,-70.5670'),
      ('Rocío Navarro', '+56 9 5555 0107', 'San Miguel', false, '-33.4970,-70.6510'),
      ('Bruno Salas', '+56 9 5555 0108', 'Sin ubicar todavía', false, NULL)
    RETURNING id, nombre)
  INSERT INTO mascotas (nombre, dueno_id, especie, nacimiento, esterilizada)
    SELECT m.nombre, d.id, m.especie, v_hoy - m.dias, m.est FROM d JOIN (VALUES
      ('Luna', 'Elena Fuentes', 'Gato', 900, true), ('Rocky', 'Tomás Araya', 'Perro', 1500, false),
      ('Kiwi', 'Paula Contreras', 'Ave', 400, false), ('Nala', 'Diego Morales', 'Gato', 700, true),
      ('Toby', 'Isabel Lagos', 'Perro', 2100, true), ('Simón', 'Hugo Tapia', 'Gato', 1100, false),
      ('Canela', 'Rocío Navarro', 'Perro', 300, false), ('Copito', 'Bruno Salas', 'Otro', 250, false)
    ) m(nombre, dueno, especie, dias, est) ON m.dueno = d.nombre;

  INSERT INTO productos (nombre, precio, stock) VALUES
    ('Alimento perro 15 kg', 38990, 400), ('Alimento gato 7 kg', 27990, 400), ('Antiparasitario', 12990, 400),
    ('Arena sanitaria', 8990, 400), ('Correa', 7490, 400), ('Shampoo', 6990, 400);
  SELECT array_agg(id ORDER BY id) INTO v_prod FROM productos;
  SELECT array_agg(id ORDER BY id DESC) INTO v_mascotas FROM (SELECT id FROM mascotas ORDER BY id DESC LIMIT 8) x;
  SELECT array_agg(id ORDER BY id DESC) INTO v_duenos FROM (SELECT id FROM duenos ORDER BY id DESC LIMIT 8) x;
  SELECT array_agg(id ORDER BY id) INTO v_vets FROM veterinarios;

  -- Citas: 60 días hacia atrás y 10 hacia adelante
  FOR v_dia IN SELECT generate_series(v_hoy - 60, v_hoy + 10, interval '1 day')::date LOOP
    CONTINUE WHEN extract(isodow FROM v_dia) = 7 AND v_dia <> v_hoy;
    FOR i IN 1 .. 1 + (extract(day FROM v_dia)::integer * 7) % 4 LOOP
      n := n + 1;
      INSERT INTO citas (mascota_id, veterinario_id, fecha, estado, valor, motivo) VALUES
        (v_mascotas[1 + n % 8], v_vets[1 + (n * n) % array_length(v_vets, 1)], v_dia + time '09:00' + i * interval '75 minutes',
         CASE WHEN n % 9 = 0 THEN 'Cancelada' WHEN v_dia < v_hoy THEN 'Atendida' ELSE 'Agendada' END,
         15000 + 5000 * (n % 3), (ARRAY['Control', 'Vacuna', 'Herida', 'Revisión de piel'])[1 + n % 4]);
    END LOOP;
  END LOOP;

  -- Ventas de los últimos 11 meses, más seguidas en los últimos 45 días
  n := 0;
  FOR v_dia IN SELECT generate_series(v_hoy - 330, v_hoy, interval '1 day')::date LOOP
    CONTINUE WHEN extract(isodow FROM v_dia) = 7 OR (v_dia < v_hoy - 45 AND extract(day FROM v_dia)::integer % 6 <> 0);
    n := n + 1;
    PERFORM sp_ventas_registrar(NULL, jsonb_build_object('dueno_id', v_duenos[1 + n % 8], 'fecha', v_dia, 'productos', jsonb_build_array(
      jsonb_build_object('producto_id', v_prod[1 + (n * n) % 6], 'cantidad', 1 + n % 3),
      jsonb_build_object('producto_id', v_prod[1 + (n * 5 + 2) % 6], 'cantidad', 1))));
  END LOOP;

  -- Existencias del día: dos productos quedan por agotarse
  UPDATE productos SET stock = x.stock FROM (VALUES ('Alimento perro 15 kg', 24), ('Alimento gato 7 kg', 18), ('Antiparasitario', 3),
    ('Arena sanitaria', 31), ('Correa', 5), ('Shampoo', 12)) x(nombre, stock) WHERE productos.nombre = x.nombre;
END;
$$;
