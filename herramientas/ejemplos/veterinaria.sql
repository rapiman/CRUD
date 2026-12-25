-- SP propios de la veterinaria. Se indican en veterinaria.json, en "sp" de cada módulo.
-- Todos reciben lo mismo:
--   crear y actualizar  (p_id integer, p_datos jsonb) y devuelven el id; al crear, p_id viene NULL
--   eliminar            (p_id integer) y devuelve boolean
--   listar              () y obtener (p_id integer), que devuelven las filas
-- Un RAISE EXCEPTION deshace todo y su texto es lo que ve la persona en la pantalla.

-- Registra o corrige una venta y descuenta el stock
CREATE OR REPLACE FUNCTION sp_ventas_registrar(p_id integer, p_datos jsonb)
RETURNS integer LANGUAGE plpgsql AS $$
DECLARE
  v_id integer;
  v_faltan text;
BEGIN
  PERFORM sp_ventas_devolver_stock(p_id); -- al corregir, primero se devuelve lo que se había descontado

  v_id := sp_crud_guardar('ventas', p_id, p_datos); -- el guardado normal, con sus productos

  IF v_id IS NULL THEN
    RETURN NULL;
  END IF;
  IF NOT EXISTS (SELECT 1 FROM ventas_productos WHERE ventas_id = v_id) THEN
    RAISE EXCEPTION 'La venta necesita al menos un producto';
  END IF;
  IF EXISTS (SELECT 1 FROM ventas_productos WHERE ventas_id = v_id AND cantidad <= 0) THEN
    RAISE EXCEPTION 'La cantidad debe ser mayor que cero';
  END IF;

  UPDATE productos p SET stock = p.stock - v.cantidad
    FROM (SELECT producto_id, sum(cantidad) AS cantidad FROM ventas_productos WHERE ventas_id = v_id GROUP BY producto_id) v
    WHERE p.id = v.producto_id;

  SELECT string_agg(format('%s (quedan %s)', p.nombre, p.stock + v.cantidad), ', ') INTO v_faltan
    FROM productos p
    JOIN (SELECT producto_id, sum(cantidad) AS cantidad FROM ventas_productos WHERE ventas_id = v_id GROUP BY producto_id) v
      ON v.producto_id = p.id
    WHERE p.stock < 0;
  IF v_faltan IS NOT NULL THEN
    RAISE EXCEPTION 'No hay stock suficiente de: %', v_faltan;
  END IF;

  UPDATE ventas SET total = (SELECT sum(d.cantidad * p.precio) FROM ventas_productos d JOIN productos p ON p.id = d.producto_id
                             WHERE d.ventas_id = v_id)
    WHERE id = v_id;
  RETURN v_id;
END;
$$;

-- Elimina una venta y devuelve sus productos al stock
CREATE OR REPLACE FUNCTION sp_ventas_eliminar(p_id integer)
RETURNS boolean LANGUAGE plpgsql AS $$
BEGIN
  PERFORM sp_ventas_devolver_stock(p_id);
  RETURN sp_crud_eliminar('ventas', p_id);
END;
$$;

CREATE OR REPLACE FUNCTION sp_ventas_devolver_stock(p_id integer)
RETURNS void LANGUAGE sql AS $$
  UPDATE productos p SET stock = p.stock + v.cantidad
    FROM (SELECT producto_id, sum(cantidad) AS cantidad FROM ventas_productos WHERE ventas_id = p_id GROUP BY producto_id) v
    WHERE p.id = v.producto_id;
$$;

-- Al recibir una compra, sus productos se suman al stock. Lo llama el cambio de estado "recibir", que ocurre una sola vez
CREATE OR REPLACE FUNCTION sp_compras_recibir(p_id integer)
RETURNS void LANGUAGE plpgsql AS $$
BEGIN
  IF NOT EXISTS (SELECT 1 FROM compras_productos WHERE compras_id = p_id) THEN
    RAISE EXCEPTION 'La compra no tiene productos';
  END IF;
  UPDATE productos p SET stock = p.stock + c.cantidad
    FROM (SELECT producto_id, sum(cantidad) AS cantidad FROM compras_productos WHERE compras_id = p_id GROUP BY producto_id) c
    WHERE p.id = c.producto_id;
END;
$$;
