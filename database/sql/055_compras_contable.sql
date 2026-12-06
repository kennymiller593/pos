-- 055 · Datos para el contador en compras (base gravada, IGV y no gravado), opcional por empresa.
--
-- ORDEN DE DESPLIEGUE: como el 051, el 053 y el 054, este archivo se puede aplicar a mano en producción ANTES
-- de subir el código. Es seguro con el código anterior corriendo: solo añade columnas que ese código ni lee ni
-- escribe (todas NULL salvo el interruptor, que nace apagado).
--
-- Aditivo e idempotente: una empresa sin compras_contable_activo registra sus compras exactamente igual.
--
-- Reglas:
--   · compras.total_gravado + total_igv + total_no_gravado = compras.total (lo comprueba el código al guardar).
--   · NULL en las tres = compra sin desglose (todas las anteriores y las de empresas sin la opción): el Registro
--     de compras las muestra con base e IGV en blanco; nunca se calcula a partir del total.
--   · El desglose es solo un dato para el contador: no toca compras.total, el costo del inventario ni la deuda.

-- Si una tabla está ocupada no se espera indefinidamente con el bloqueo pedido: el archivo falla a los
-- 5 segundos. Solo puede pasar la primera vez; en las ejecuciones siguientes este archivo no pide ningún
-- bloqueo, porque cada columna se comprueba antes en el catálogo.
SET lock_timeout = '5s';

-- Columnas nuevas. Se crean solo si faltan: un ADD COLUMN IF NOT EXISTS pediría bloqueo exclusivo sobre la
-- tabla en cada deploy aunque la columna ya exista.
--   · empresas: el interruptor.
--   · compras: el desglose que figura en el comprobante del proveedor.
DO $$
DECLARE
    c TEXT[];
BEGIN
    FOREACH c SLICE 1 IN ARRAY ARRAY[
        ['empresas', 'compras_contable_activo', 'BOOLEAN NOT NULL DEFAULT FALSE'],
        ['compras',  'total_gravado',           'NUMERIC(12,2)'],
        ['compras',  'total_igv',               'NUMERIC(12,2)'],
        ['compras',  'total_no_gravado',        'NUMERIC(12,2)']
    ] LOOP
        IF NOT EXISTS (
            SELECT 1 FROM pg_attribute
            WHERE attrelid = ('public.' || c[1])::regclass AND attname = c[2] AND NOT attisdropped
        ) THEN
            EXECUTE format('ALTER TABLE public.%I ADD COLUMN %I %s', c[1], c[2], c[3]);
        END IF;
    END LOOP;
END $$;
