-- 061: logo en negro para los tickets térmicos, por empresa (apagado por defecto).
-- Una ticketera solo imprime en negro: un logo de colores claros sale casi invisible y parece papel en blanco.
-- Con esto activo, el logo del ticket (venta, pedido y cotización) va en negro puro, sin bordes vacíos y más bajo.
-- La tienda, el panel y los PDF en A4 siguen con el logo a color.
-- Idempotente y sin reescribir datos: este script se vuelve a correr en cada despliegue.
-- La BD se gestiona fuera de Laravel: espejar este script en los scripts externos.

ALTER TABLE empresas ADD COLUMN IF NOT EXISTS ticket_logo_negro BOOLEAN NOT NULL DEFAULT false;
