-- 052 · Vender en dólares — PARTE 2 de 2: medios de pago en dólares.
--
-- ORDEN DE DESPLIEGUE (importante):
--   Este archivo NO se aplica a mano antes de subir el código: llega con el deploy, junto al código nuevo.
--   El código anterior lista todos los medios de pago sin mirar la moneda, así que si estas filas existieran
--   antes de que el código nuevo esté en el servidor, "Efectivo US$" y los demás aparecerían en el POS de
--   todas las empresas. El código nuevo solo los muestra a las empresas con moneda_usd_activo y en
--   operaciones en dólares.
--   Necesita el 051 (columna medios_pago.moneda), que sí se aplica antes.
--
-- Código propio por medio: cada uno sale en su propia fila del arqueo y no infla Efectivo / Transferencia
-- en soles. Idempotente (ON CONFLICT DO NOTHING).

SET lock_timeout = '5s';

INSERT INTO medios_pago (codigo, nombre, requiere_referencia, moneda) VALUES
    ('efectivo_usd', 'Efectivo US$', FALSE, 'USD'),
    ('transferencia_usd', 'Transferencia US$', TRUE, 'USD'),
    ('deposito_usd', 'Depósito US$', TRUE, 'USD')
ON CONFLICT (codigo) DO NOTHING;
