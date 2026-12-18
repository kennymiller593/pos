-- 065: color del menú por empresa.
-- El administrador elige en Datos de la empresa el color del menú izquierdo y de la barra superior (#RRGGBB).
-- NULL = el diseño de siempre (blanco en modo claro, oscuro en modo oscuro). El mismo color vale en los dos modos.
-- Idempotente y sin reescribir datos: este script se vuelve a correr en cada despliegue.
-- La BD se gestiona fuera de Laravel: espejar este script en los scripts externos.

ALTER TABLE empresas ADD COLUMN IF NOT EXISTS color_menu VARCHAR(7);
