-- 057 · Número de orden de compra del cliente en cotizaciones y comprobantes, opcional por empresa.
--
-- Las empresas que venden a otras empresas reciben de su cliente una orden de compra o de servicio con un
-- número (p. ej. "5100000889"), y el cliente exige que la factura haga referencia a ese número.
--
-- ORDEN DE DESPLIEGUE: como el 051, el 053, el 054, el 055 y el 056, este archivo se aplica a mano en producción
-- ANTES de subir el código. Es seguro con el código anterior corriendo: solo añade columnas que ese código ni
-- lee ni escribe (las dos de texto NULL y el interruptor apagado).
--
-- Aditivo e idempotente: una empresa sin orden_cliente_activo cotiza, vende, imprime y envía a SUNAT exactamente
-- igual; con el interruptor encendido, una venta sin número también queda igual.
--
-- Reglas:
--   · orden_compra_cliente es texto libre corto que escribe el vendedor: de 1 a 20 caracteres, letras, números,
--     espacio, punto, guion, guion bajo y barra, empezando por letra o número (lo comprueba el código:
--     App\Support\OrdenCliente). NULL = sin número (todo lo anterior).
--   · En la cotización es solo un dato que viaja al POS; en el comprobante se imprime y, en factura y boleta,
--     va al XML como cac:OrderReference/cbc:ID. La nota de crédito no lo lleva.

-- Si una tabla está ocupada no se espera indefinidamente con el bloqueo pedido: el archivo falla a los
-- 5 segundos. Solo puede pasar la primera vez; en las ejecuciones siguientes este archivo no pide ningún
-- bloqueo, porque cada columna se comprueba antes en el catálogo.
SET lock_timeout = '5s';

-- Columnas nuevas. Se crean solo si faltan: un ADD COLUMN IF NOT EXISTS pediría bloqueo exclusivo sobre la
-- tabla en cada deploy aunque la columna ya exista.
--   · empresas: el interruptor.
--   · cotizaciones y comprobantes: el número de orden de compra del cliente.
DO $$
DECLARE
    c TEXT[];
BEGIN
    FOREACH c SLICE 1 IN ARRAY ARRAY[
        ['empresas',     'orden_cliente_activo', 'BOOLEAN NOT NULL DEFAULT FALSE'],
        ['cotizaciones', 'orden_compra_cliente', 'VARCHAR(20)'],
        ['comprobantes', 'orden_compra_cliente', 'VARCHAR(20)']
    ] LOOP
        IF NOT EXISTS (
            SELECT 1 FROM pg_attribute
            WHERE attrelid = ('public.' || c[1])::regclass AND attname = c[2] AND NOT attisdropped
        ) THEN
            EXECUTE format('ALTER TABLE public.%I ADD COLUMN %I %s', c[1], c[2], c[3]);
        END IF;
    END LOOP;
END $$;
