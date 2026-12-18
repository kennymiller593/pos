-- 066: dónde se aplica el color del menú (065): en el menú izquierdo y la barra superior, o solo en uno de los dos.
-- 'ambos' (por defecto, lo que ya había) | 'lateral' | 'superior'.
-- Idempotente y sin reescribir datos: este script se vuelve a correr en cada despliegue.
-- La BD se gestiona fuera de Laravel: espejar este script en los scripts externos.

ALTER TABLE empresas ADD COLUMN IF NOT EXISTS color_menu_zona VARCHAR(10) NOT NULL DEFAULT 'ambos';
