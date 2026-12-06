-- 056 · Percepción del IGV en compras, dentro de "Datos para el contador en compras" (opcional por empresa).
--
-- Algunos proveedores son agentes de percepción: cobran al comprador un porcentaje adicional sobre el total del
-- comprobante (normalmente 2 %) y lo pagan a SUNAT a su nombre. La compra guarda cuánto fue.
--
-- ORDEN DE DESPLIEGUE: como el 051, el 053, el 054 y el 055, este archivo se aplica a mano en producción ANTES
-- de subir el código. Es seguro con el código anterior corriendo: solo añade dos columnas que ese código ni lee
-- ni escribe (ambas NULL). No tiene interruptor propio: usa empresas.compras_contable_activo (SQL 055).
--
-- Aditivo e idempotente: una empresa sin compras_contable_activo, o que no escribe percepción, registra sus
-- compras exactamente igual.
--
-- Reglas:
--   · percepcion_monto va en soles y cumple 0 < percepcion_monto <= compras.total (lo comprueba el código).
--     NULL = compra sin percepción (todas las anteriores).
--   · percepcion_porcentaje es solo informativo (el que figura en la factura); puede faltar aunque haya monto.
--   · compras.total NO incluye la percepción: sigue siendo el total del comprobante. Lo que se paga al proveedor
--     es total + percepcion_monto, y por ese importe nacen la cuenta por pagar o el pago desde caja.
--   · La percepción nunca entra al costo del inventario (capas FIFO, costo de las líneas).

-- Si la tabla está ocupada no se espera indefinidamente con el bloqueo pedido: el archivo falla a los
-- 5 segundos. Solo puede pasar la primera vez; en las ejecuciones siguientes este archivo no pide ningún
-- bloqueo, porque cada columna se comprueba antes en el catálogo.
SET lock_timeout = '5s';

-- Columnas nuevas. Se crean solo si faltan: un ADD COLUMN IF NOT EXISTS pediría bloqueo exclusivo sobre la
-- tabla en cada deploy aunque la columna ya exista.
DO $$
DECLARE
    c TEXT[];
BEGIN
    FOREACH c SLICE 1 IN ARRAY ARRAY[
        ['compras', 'percepcion_porcentaje', 'NUMERIC(5,2)'],
        ['compras', 'percepcion_monto',      'NUMERIC(12,2)']
    ] LOOP
        IF NOT EXISTS (
            SELECT 1 FROM pg_attribute
            WHERE attrelid = ('public.' || c[1])::regclass AND attname = c[2] AND NOT attisdropped
        ) THEN
            EXECUTE format('ALTER TABLE public.%I ADD COLUMN %I %s', c[1], c[2], c[3]);
        END IF;
    END LOOP;
END $$;
