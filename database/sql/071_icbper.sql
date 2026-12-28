-- 071 · ICBPER: impuesto al consumo de las bolsas de plástico (Ley 30884). Opcional por empresa:
-- Empresa → Módulos y opciones. Para bodegas, minimarkets o boticas que entregan bolsas plásticas.
--
-- ORDEN DE DESPLIEGUE: se aplica a mano en producción ANTES de subir el código. Es seguro con el código anterior
-- corriendo: solo añade columnas con valor por defecto que ese código ni lee ni escribe.
--
-- Aditivo e idempotente: una empresa sin icbper_activo vende exactamente igual.
--
-- Reglas:
--   · El producto "bolsa" se marca con productos.es_bolsa_plastica (la casilla solo aparece con la opción activa).
--   · Al vender, cada bolsa suma un monto fijo (App\Support\Icbper::MONTO, S/ 0.50 desde 2023) que no lleva IGV.
--     Se guarda por línea en comprobante_detalles.icbper y su suma en comprobantes.total_icbper (columna de
--     siempre); comprobantes.total ya lo incluye. El total de la línea sigue siendo precio × cantidad.
--   · Va al XML de SUNAT (tributo 7152) en boletas, facturas y notas de crédito.
-- La BD se gestiona fuera de Laravel: espejar este script en los scripts externos.

SET lock_timeout = '5s';

DO $$
BEGIN
    IF NOT EXISTS (SELECT 1 FROM pg_attribute WHERE attrelid = 'public.empresas'::regclass AND attname = 'icbper_activo' AND NOT attisdropped) THEN
        ALTER TABLE public.empresas ADD COLUMN icbper_activo BOOLEAN NOT NULL DEFAULT FALSE;
    END IF;
    IF NOT EXISTS (SELECT 1 FROM pg_attribute WHERE attrelid = 'public.productos'::regclass AND attname = 'es_bolsa_plastica' AND NOT attisdropped) THEN
        ALTER TABLE public.productos ADD COLUMN es_bolsa_plastica BOOLEAN NOT NULL DEFAULT FALSE;
    END IF;
    IF NOT EXISTS (SELECT 1 FROM pg_attribute WHERE attrelid = 'public.comprobante_detalles'::regclass AND attname = 'icbper' AND NOT attisdropped) THEN
        ALTER TABLE public.comprobante_detalles ADD COLUMN icbper NUMERIC(12,2) NOT NULL DEFAULT 0;
    END IF;
END $$;
