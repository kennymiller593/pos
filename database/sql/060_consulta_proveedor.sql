-- 060: de qué proveedor es cada cuenta de consultas de DNI y RUC (superadmin → Consultas DNI / RUC).
-- Hasta ahora todas eran de Decolecta; ahora también se pueden registrar cuentas de APIsPERU
-- (https://dniruc.apisperu.com). Las que ya existen quedan como 'decolecta', que es lo que son.
-- Idempotente y sin reescribir datos: este script se vuelve a correr en cada despliegue.
-- La BD se gestiona fuera de Laravel: espejar este script en los scripts externos.

ALTER TABLE consulta_cuentas ADD COLUMN IF NOT EXISTS proveedor VARCHAR(20) NOT NULL DEFAULT 'decolecta';

DO $$
BEGIN
    IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conname = 'ck_consulta_cuentas_proveedor') THEN
        ALTER TABLE consulta_cuentas ADD CONSTRAINT ck_consulta_cuentas_proveedor CHECK (proveedor IN ('decolecta', 'apisperu'));
    END IF;
END $$;
