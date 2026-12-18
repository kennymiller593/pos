-- 063: acceso a otra empresa por invitación.
-- El administrador de una empresa escribe en Usuarios el correo de alguien que ya usa inkaPos en otra empresa.
-- Cuando esa persona acepta (o la plataforma acepta por ella) se le crea un usuario en la empresa que invita,
-- con el rol elegido, y queda unido a su cuenta de siempre (usuario_vinculos, 062): pasa de una empresa a otra
-- con el selector "Empresa activa" del menú, sin cerrar sesión.
-- Idempotente y sin reescribir datos: este script se vuelve a correr en cada despliegue.
-- La BD se gestiona fuera de Laravel: espejar este script en los scripts externos.

-- Usuario creado por una invitación: lleva el correo de la cuenta principal de la persona, no tiene contraseña
-- utilizable y no entra por la pantalla de ingreso; solo se llega a él con el selector de empresa.
ALTER TABLE usuarios ADD COLUMN IF NOT EXISTS es_invitado BOOLEAN NOT NULL DEFAULT false;

-- Invitaciones pendientes (al aceptarlas o rechazarlas se borran).
CREATE TABLE IF NOT EXISTS invitaciones_empresa (
    id           UUID PRIMARY KEY DEFAULT gen_random_uuid(),
    empresa_id   UUID NOT NULL REFERENCES empresas(id) ON DELETE CASCADE,
    email        VARCHAR(150) NOT NULL,
    rol_id       INTEGER NOT NULL REFERENCES roles(id),
    invitado_por UUID REFERENCES usuarios(id) ON DELETE SET NULL,
    creado_en    TIMESTAMPTZ NOT NULL DEFAULT now(),
    UNIQUE (empresa_id, email)
);

CREATE INDEX IF NOT EXISTS idx_invitaciones_empresa_email ON invitaciones_empresa (email);

-- Sobra: la primera versión (062) pedía una contraseña creada por el propio usuario para vincular cuentas.
ALTER TABLE usuarios DROP COLUMN IF EXISTS password_propia_en;
