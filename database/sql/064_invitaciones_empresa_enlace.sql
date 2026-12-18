-- 064: la invitación a una empresa también llega por correo.
-- A quien ya tiene cuenta en inkaPos se le avisa que la acepte en su panel; a quien no, el correo lleva un enlace
-- para crear su usuario en la empresa que lo invitó. De ese enlace solo se guarda la huella (sha256) y vale
-- 7 días desde que se envió la invitación (creado_en).
-- Idempotente y sin reescribir datos: este script se vuelve a correr en cada despliegue.
-- La BD se gestiona fuera de Laravel: espejar este script en los scripts externos.

ALTER TABLE invitaciones_empresa ADD COLUMN IF NOT EXISTS token_hash VARCHAR(64);

CREATE INDEX IF NOT EXISTS idx_invitaciones_empresa_token ON invitaciones_empresa (token_hash);
