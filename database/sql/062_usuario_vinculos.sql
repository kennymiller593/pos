-- 062: empresas vinculadas de una misma persona (selector "Empresa activa" del menú).
-- Quien trabaja en dos empresas tiene un usuario en cada una; aquí se anota que son la misma persona para
-- pasar de una a otra sin cerrar sesión. Todos los usuarios con el mismo grupo_id se pueden alternar entre sí.
-- La vinculación la hace el propio usuario desde "Mis empresas", demostrando con correo y contraseña que la
-- otra cuenta es suya; nunca se deduce de que dos cuentas tengan el mismo correo.
-- Idempotente y sin reescribir datos: este script se vuelve a correr en cada despliegue.
-- La BD se gestiona fuera de Laravel: espejar este script en los scripts externos.

CREATE TABLE IF NOT EXISTS usuario_vinculos (
    usuario_id UUID PRIMARY KEY REFERENCES usuarios(id) ON DELETE CASCADE,
    grupo_id   UUID NOT NULL,
    creado_en  TIMESTAMPTZ NOT NULL DEFAULT now()
);

CREATE INDEX IF NOT EXISTS idx_usuario_vinculos_grupo ON usuario_vinculos (grupo_id);

-- Cuándo el propio usuario creó su contraseña (al registrarse, al cambiarla él mismo o al recuperarla por correo).
-- NULL = se la puso otra persona (el administrador al crearlo o al cambiársela) o todavía no se sabe: con una
-- contraseña que conoce otro no se vinculan empresas, porque quien la sabe podría pasar a las demás.
ALTER TABLE usuarios ADD COLUMN IF NOT EXISTS password_propia_en TIMESTAMPTZ;
