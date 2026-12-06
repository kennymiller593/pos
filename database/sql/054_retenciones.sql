-- 054 · Retenciones del IGV en ventas, opcional por empresa.
--
-- ORDEN DE DESPLIEGUE: como el 051 y el 053, este archivo se puede aplicar a mano en producción ANTES de subir
-- el código. Es seguro con el código anterior corriendo: solo añade columnas que ese código ni lee ni escribe
-- (todas NULL salvo los dos interruptores, que nacen apagados).
--
-- Aditivo e idempotente: una empresa sin retencion_activo sigue exactamente igual, aunque tenga clientes
-- marcados como agentes de retención.
--
-- Reglas:
--   · comprobantes.retencion_monto va en la moneda del comprobante y con céntimos (3 % de la operación gravada).
--   · El porcentaje y el mínimo viven en el código (App\Support\Retenciones).
--   · retencion_comprobante / retencion_fecha: el comprobante de retención que entrega el cliente al pagar
--     (se anota después; es solo un dato de control).
--   · Los permisos también viven en el código (App\Support\Permisos): aquí no hay nada que dar de alta.

-- Si una tabla está ocupada no se espera indefinidamente con el bloqueo pedido: el archivo falla a los
-- 5 segundos. Solo puede pasar la primera vez; en las ejecuciones siguientes este archivo no pide ningún
-- bloqueo, porque cada columna se comprueba antes en el catálogo.
SET lock_timeout = '5s';

-- Columnas nuevas. Se crean solo si faltan: un ADD COLUMN IF NOT EXISTS pediría bloqueo exclusivo sobre la
-- tabla en cada deploy aunque la columna ya exista.
--   · empresas: el interruptor.
--   · clientes: si el cliente es agente de retención (designado por SUNAT).
--   · comprobantes: la retención aplicada a la factura y el comprobante de retención del cliente.
DO $$
DECLARE
    c TEXT[];
BEGIN
    FOREACH c SLICE 1 IN ARRAY ARRAY[
        ['empresas',     'retencion_activo',      'BOOLEAN NOT NULL DEFAULT FALSE'],
        ['clientes',     'agente_retencion',      'BOOLEAN NOT NULL DEFAULT FALSE'],
        ['comprobantes', 'retencion_porcentaje',  'NUMERIC(5,2)'],
        ['comprobantes', 'retencion_monto',       'NUMERIC(12,2)'],
        ['comprobantes', 'retencion_comprobante', 'VARCHAR(20)'],
        ['comprobantes', 'retencion_fecha',       'DATE']
    ] LOOP
        IF NOT EXISTS (
            SELECT 1 FROM pg_attribute
            WHERE attrelid = ('public.' || c[1])::regclass AND attname = c[2] AND NOT attisdropped
        ) THEN
            EXECUTE format('ALTER TABLE public.%I ADD COLUMN %I %s', c[1], c[2], c[3]);
        END IF;
    END LOOP;
END $$;
