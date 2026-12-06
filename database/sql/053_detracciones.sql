-- 053 · Detracciones (SPOT) en ventas, opcional por empresa.
--
-- ORDEN DE DESPLIEGUE: como el 051, este archivo se puede aplicar a mano en producción ANTES de subir el
-- código. Es seguro con el código anterior corriendo: solo añade columnas que ese código ni lee ni escribe
-- (todas NULL salvo el interruptor de la empresa, que nace apagado).
--
-- Aditivo e idempotente: una empresa sin detraccion_activo sigue exactamente igual.
--
-- Reglas:
--   · comprobantes.detraccion_monto va SIEMPRE en soles y sin decimales (regla del SPOT);
--     detraccion_monto_moneda es lo que se descuenta del cobro, en la moneda del comprobante.
--   · El catálogo de bienes y servicios sujetos (catálogo 54 de SUNAT) vive en el código (App\Support\Detracciones).
--   · Los permisos también viven en el código (App\Support\Permisos): aquí no hay nada que dar de alta.

-- Si una tabla está ocupada no se espera indefinidamente con el bloqueo pedido: el archivo falla a los
-- 5 segundos. Solo puede pasar la primera vez; en las ejecuciones siguientes este archivo no pide ningún
-- bloqueo, porque cada columna se comprueba antes en el catálogo.
SET lock_timeout = '5s';

-- Columnas nuevas. Se crean solo si faltan: un ADD COLUMN IF NOT EXISTS pediría bloqueo exclusivo sobre la
-- tabla en cada deploy aunque la columna ya exista.
--   · empresas: el interruptor y la cuenta de detracciones del Banco de la Nación.
--   · productos: código de detracción (catálogo 54) y porcentaje que se propone al vender.
--   · comprobantes: la detracción aplicada a la factura y la constancia del depósito (se registra después).
DO $$
DECLARE
    c TEXT[];
BEGIN
    FOREACH c SLICE 1 IN ARRAY ARRAY[
        ['empresas',     'detraccion_activo',       'BOOLEAN NOT NULL DEFAULT FALSE'],
        ['empresas',     'detraccion_cuenta_bn',    'VARCHAR(20)'],
        ['productos',    'detraccion_codigo',       'VARCHAR(3)'],
        ['productos',    'detraccion_porcentaje',   'NUMERIC(5,2)'],
        ['comprobantes', 'detraccion_codigo',       'VARCHAR(3)'],
        ['comprobantes', 'detraccion_porcentaje',   'NUMERIC(5,2)'],
        ['comprobantes', 'detraccion_monto',        'NUMERIC(12,2)'],
        ['comprobantes', 'detraccion_monto_moneda', 'NUMERIC(12,2)'],
        ['comprobantes', 'detraccion_cuenta',       'VARCHAR(20)'],
        ['comprobantes', 'detraccion_medio_pago',   'VARCHAR(3)'],
        ['comprobantes', 'detraccion_constancia',   'VARCHAR(30)'],
        ['comprobantes', 'detraccion_fecha_pago',   'DATE']
    ] LOOP
        IF NOT EXISTS (
            SELECT 1 FROM pg_attribute
            WHERE attrelid = ('public.' || c[1])::regclass AND attname = c[2] AND NOT attisdropped
        ) THEN
            EXECUTE format('ALTER TABLE public.%I ADD COLUMN %I %s', c[1], c[2], c[3]);
        END IF;
    END LOOP;
END $$;
