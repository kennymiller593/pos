-- 067: diseño del PDF de boletas, facturas, notas de venta y notas de crédito, elegido por la empresa
-- (Empresa → Comprobante PDF): plantilla, color, frase bajo el nombre, teléfono, correo, columna de código
-- y texto al pie. NULL = el diseño de siempre.
-- Idempotente y sin reescribir datos: este script se vuelve a correr en cada despliegue.
-- La BD se gestiona fuera de Laravel: espejar este script en los scripts externos.

ALTER TABLE empresas ADD COLUMN IF NOT EXISTS pdf_config JSONB;
