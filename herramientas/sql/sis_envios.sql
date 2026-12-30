-- Un formulario nuevo lleva una clave única (js/ficha.js, js/modales.js). Si el mismo envío llega dos veces, porque la respuesta no alcanzó a llegar
-- o se apretó dos veces, api/crud.php entrega el registro que ya creó en vez de crear otro. Se borran a los dos días.
CREATE TABLE IF NOT EXISTS sis_envios (
  clave text PRIMARY KEY,
  modulo text NOT NULL,
  contenido text NOT NULL, -- md5 de lo que se envió
  registro text,
  creado timestamptz NOT NULL DEFAULT now()
);
