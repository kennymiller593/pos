-- 062: empresas vinculadas de una misma persona (selector "Empresa activa" del menú).
-- Quien trabaja en dos empresas tiene un usuario en cada una; aquí se anota que son la misma persona para
-- pasar de una a otra sin cerrar sesión. Todos los usuarios con el mismo grupo_id se pueden alternar entre sí.
-- El grupo se arma al aceptar una invitación (063): nunca se deduce de que dos cuentas tengan el mismo correo.
-- Idempotente y sin reescribir datos: este script se vuelve a correr en cada despliegue.
-- La BD se gestiona fuera de Laravel: espejar este script en los scripts externos.

CREATE TABLE IF NOT EXISTS usuario_vinculos (
    usuario_id UUID PRIMARY KEY REFERENCES usuarios(id) ON DELETE CASCADE,
    grupo_id   UUID NOT NULL,
    creado_en  TIMESTAMPTZ NOT NULL DEFAULT now()
);

CREATE INDEX IF NOT EXISTS idx_usuario_vinculos_grupo ON usuario_vinculos (grupo_id);
