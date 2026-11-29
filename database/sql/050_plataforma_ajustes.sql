-- 050: ajustes generales de la plataforma que el superadmin cambia sin tocar el código.
-- El primero es el periodo de gracia de las suscripciones: cuántas HORAS sigue operando una empresa después
-- de que termina el último día de su plan. Antes eran 3 días fijos en el código; ahora arranca en 1 hora y se
-- cambia en Superadmin → Planes.
-- Idempotente. La BD se gestiona fuera de Laravel: espejar este script en los scripts externos.

CREATE TABLE IF NOT EXISTS plataforma_ajustes (
    clave          VARCHAR(60) PRIMARY KEY,
    valor          JSONB NOT NULL,
    actualizado_en TIMESTAMPTZ NOT NULL DEFAULT now()
);

-- DO NOTHING: si el superadmin ya lo cambió, volver a correr el script no lo pisa
INSERT INTO plataforma_ajustes (clave, valor) VALUES ('suscripcion_gracia_horas', '1')
ON CONFLICT (clave) DO NOTHING;
