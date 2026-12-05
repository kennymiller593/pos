-- 051 · Vender en dólares (opcional por empresa) — PARTE 1 de 2: columnas y restricciones.
--
-- ORDEN DE DESPLIEGUE (importante):
--   1) ESTE archivo se aplica a mano en producción ANTES de subir el código. Es seguro con el código anterior
--      corriendo: solo añade columnas con valor por defecto (PEN, tipo de cambio 1) y CHECKs que los datos
--      actuales ya cumplen. El código anterior ni las lee ni las escribe.
--   2) Después se sube el código. El deploy vuelve a ejecutar este archivo (no hace nada: es idempotente)
--      y ejecuta el 052, que crea los medios de pago en dólares.
--   Los medios de pago en dólares NO van aquí: el código anterior lista todos los medios de pago sin mirar
--   la moneda, y los mostraría en el POS de todas las empresas hasta que llegara el código nuevo.
--   El código nuevo funciona con el 051 aplicado y el 052 todavía no: sin medios en dólares no hay con qué
--   cobrar en dólares, y todo lo de soles sigue igual.
--
-- Aditivo e idempotente: una empresa sin moneda_usd_activo sigue igual (PEN, tipo de cambio 1).
--
-- Regla de caja: pagos.monto, cobros.monto y movimientos_caja.monto van SIEMPRE en soles. Cuando la operación
-- es en dólares se guarda además el importe original (monto_origen) y el tipo de cambio usado; así ninguna
-- suma de caja existente cambia y una suma olvidada da soles en vez de mezclar monedas.

-- Si una tabla está ocupada no se espera indefinidamente con el bloqueo pedido (bloquearía las ventas que
-- vengan detrás): el archivo falla a los 5 segundos. Solo puede pasar la primera vez (cuando de verdad hay
-- algo que crear, y eso se hace a mano antes del deploy): en las ejecuciones siguientes este archivo no
-- pide ningún bloqueo, porque cada columna y cada CHECK se comprueba antes en el catálogo.
SET lock_timeout = '5s';

-- Columnas nuevas. Se crean solo si faltan: un ADD COLUMN IF NOT EXISTS pediría bloqueo exclusivo sobre la
-- tabla en cada deploy aunque la columna ya exista.
--   · empresas.moneda_usd_activo: función opcional por empresa.
--   · cotizaciones: moneda del documento y tipo de cambio referencial del día en que se guardó.
--   · medios_pago.moneda: cada medio es de una moneda (los de dólares, con código propio, se crean en el 052).
--   · pagos, cobros, movimientos_caja: monto en soles + importe original en dólares (NULL en operaciones en soles).
--   · cuentas_por_cobrar: la cuenta va en la moneda de su comprobante (monto_total y monto_pagado en esa moneda).
DO $$
DECLARE
    c TEXT[];
BEGIN
    FOREACH c SLICE 1 IN ARRAY ARRAY[
        ['empresas',           'moneda_usd_activo', 'BOOLEAN NOT NULL DEFAULT FALSE'],
        ['cotizaciones',       'moneda',            'CHAR(3) NOT NULL DEFAULT ''PEN'''],
        ['cotizaciones',       'tipo_cambio',       'NUMERIC(8,4) NOT NULL DEFAULT 1'],
        ['medios_pago',        'moneda',            'CHAR(3) NOT NULL DEFAULT ''PEN'''],
        ['pagos',              'moneda',            'CHAR(3) NOT NULL DEFAULT ''PEN'''],
        ['pagos',              'monto_origen',      'NUMERIC(12,2)'],
        ['pagos',              'tipo_cambio',       'NUMERIC(8,4) NOT NULL DEFAULT 1'],
        ['cobros',             'moneda',            'CHAR(3) NOT NULL DEFAULT ''PEN'''],
        ['cobros',             'monto_origen',      'NUMERIC(12,2)'],
        ['cobros',             'tipo_cambio',       'NUMERIC(8,4) NOT NULL DEFAULT 1'],
        ['movimientos_caja',   'moneda',            'CHAR(3) NOT NULL DEFAULT ''PEN'''],
        ['movimientos_caja',   'monto_origen',      'NUMERIC(12,2)'],
        ['movimientos_caja',   'tipo_cambio',       'NUMERIC(8,4) NOT NULL DEFAULT 1'],
        ['cuentas_por_cobrar', 'moneda',            'CHAR(3) NOT NULL DEFAULT ''PEN'''],
        ['cuentas_por_cobrar', 'tipo_cambio',       'NUMERIC(8,4) NOT NULL DEFAULT 1']
    ] LOOP
        IF NOT EXISTS (
            SELECT 1 FROM pg_attribute
            WHERE attrelid = ('public.' || c[1])::regclass AND attname = c[2] AND NOT attisdropped
        ) THEN
            EXECUTE format('ALTER TABLE public.%I ADD COLUMN %I %s', c[1], c[2], c[3]);
        END IF;
    END LOOP;
END $$;

-- Solo soles o dólares. Cada CHECK se crea UNA sola vez (este archivo se reejecuta en cada deploy):
--   · se añade NOT VALID: bloqueo breve, sin recorrer la tabla;
--   · se valida aparte: recorre la tabla sin impedir ventas (SHARE UPDATE EXCLUSIVE).
-- En las ejecuciones siguientes no se hace nada (ni bloqueo exclusivo ni recorrido).
DO $$
DECLARE
    t TEXT;
    restriccion TEXT;
BEGIN
    FOREACH t IN ARRAY ARRAY['comprobantes', 'cotizaciones', 'cuentas_por_cobrar'] LOOP
        restriccion := t || '_moneda_check';

        IF NOT EXISTS (
            SELECT 1 FROM pg_constraint
            WHERE conname = restriccion AND conrelid = ('public.' || t)::regclass
        ) THEN
            EXECUTE format(
                'ALTER TABLE public.%I ADD CONSTRAINT %I CHECK (moneda IN (''PEN'', ''USD'')) NOT VALID',
                t, restriccion
            );
        END IF;
    END LOOP;
END $$;

-- Fuera del bloque anterior, para que el recorrido no se haga con el bloqueo exclusivo del ADD todavía tomado.
-- Solo valida las que estén pendientes (también si una ejecución anterior se cortó entre el ADD y el VALIDATE).
DO $$
DECLARE
    t TEXT;
    restriccion TEXT;
BEGIN
    FOREACH t IN ARRAY ARRAY['comprobantes', 'cotizaciones', 'cuentas_por_cobrar'] LOOP
        restriccion := t || '_moneda_check';

        IF EXISTS (
            SELECT 1 FROM pg_constraint
            WHERE conname = restriccion AND conrelid = ('public.' || t)::regclass AND NOT convalidated
        ) THEN
            EXECUTE format('ALTER TABLE public.%I VALIDATE CONSTRAINT %I', t, restriccion);
        END IF;
    END LOOP;
END $$;
