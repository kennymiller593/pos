-- 070: firma de comprobantes a cargo de un PSE (Proveedor de Servicios Electrónicos), por empresa.
-- Hasta ahora cada empresa firmaba sus XML con su propio certificado digital. Las que no pueden tenerlo gratis
-- (Nuevo RUS, o las que ya agotaron el CDT de SUNAT) ahora pueden firmar con el certificado de un PSE: inkaPos
-- arma el XML, el PSE lo firma y inkaPos lo envía a SUNAT como siempre. El primer proveedor es QPSE.
-- El modo se elige por empresa desde el superadmin; el valor por defecto es 'propio', así que aplicar este
-- script no cambia nada en las empresas que ya facturan con su certificado.
-- Idempotente. La BD se gestiona fuera de Laravel: espejar este script en los scripts externos.

ALTER TABLE empresas ADD COLUMN IF NOT EXISTS firma_modo VARCHAR(10) NOT NULL DEFAULT 'propio';
-- proveedor PSE de la empresa ('qpse'); null mientras no se registre en ninguno
ALTER TABLE empresas ADD COLUMN IF NOT EXISTS pse_proveedor VARCHAR(20);
-- credenciales que el PSE asigna a la empresa (la clave va cifrada por la aplicación)
ALTER TABLE empresas ADD COLUMN IF NOT EXISTS pse_usuario VARCHAR(120);
ALTER TABLE empresas ADD COLUMN IF NOT EXISTS pse_clave TEXT;
ALTER TABLE empresas ADD COLUMN IF NOT EXISTS pse_external_id VARCHAR(80);
-- entorno de la empresa EN EL PSE: 'demo' o 'produccion' (pasar a producción no tiene vuelta atrás)
ALTER TABLE empresas ADD COLUMN IF NOT EXISTS pse_entorno VARCHAR(12);
ALTER TABLE empresas ADD COLUMN IF NOT EXISTS pse_registrado_en TIMESTAMPTZ;

DO $$
BEGIN
    IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conname = 'empresas_firma_modo_check') THEN
        ALTER TABLE empresas ADD CONSTRAINT empresas_firma_modo_check CHECK (firma_modo IN ('propio', 'pse'));
    END IF;
    IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conname = 'empresas_pse_entorno_check') THEN
        ALTER TABLE empresas ADD CONSTRAINT empresas_pse_entorno_check CHECK (pse_entorno IS NULL OR pse_entorno IN ('demo', 'produccion'));
    END IF;
END $$;

-- Cada XML que firmó un PSE. Sirve para dos cosas: un reintento de envío reutiliza la firma (el PSE no firma
-- dos veces el mismo documento y cada firma se paga) y queda el registro de cuántas firmas consumió cada empresa.
CREATE TABLE IF NOT EXISTS pse_firmas (
    id          UUID PRIMARY KEY DEFAULT uuid_v7(),
    empresa_id  UUID NOT NULL REFERENCES empresas(id),
    proveedor   VARCHAR(20) NOT NULL,
    entorno     VARCHAR(12) NOT NULL,
    -- nombre SUNAT del archivo (RUC-TIPO-SERIE-NUMERO) y huella SHA-256 del XML sin firmar
    nombre      VARCHAR(80) NOT NULL,
    huella      CHAR(64) NOT NULL,
    external_id VARCHAR(80),
    xml_firmado TEXT NOT NULL,
    creado_en   TIMESTAMPTZ NOT NULL DEFAULT now()
);

CREATE UNIQUE INDEX IF NOT EXISTS uq_pse_firmas_documento ON pse_firmas (empresa_id, proveedor, entorno, nombre, huella);
CREATE INDEX IF NOT EXISTS idx_pse_firmas_empresa_fecha ON pse_firmas (empresa_id, creado_en);
