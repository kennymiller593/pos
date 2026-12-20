-- 068 · Dato adicional de la venta, con el nombre que elige cada empresa (p. ej. "Placa" en un lubricentro,
-- "Mesa" en un restaurante). Opcional por empresa: Empresa → Módulos y opciones.
--
-- ORDEN DE DESPLIEGUE: se aplica a mano en producción ANTES de subir el código. Es seguro con el código anterior
-- corriendo: solo añade columnas que ese código ni lee ni escribe.
--
-- Aditivo e idempotente: una empresa sin dato_extra_activo vende e imprime exactamente igual; con el interruptor
-- encendido, una venta sin el dato también queda igual.
--
-- Reglas:
--   · empresas.dato_extra_nombre: el nombre del dato (hasta 30 caracteres), el que ve el cajero y sale impreso.
--   · comprobantes.dato_extra_valor: lo que se escribió al vender (hasta 60 caracteres). NULL = sin dato.
--   · comprobantes.dato_extra_nombre: el nombre que tenía el dato al vender; así un comprobante viejo conserva
--     su etiqueta aunque la empresa la cambie después.
--   · Solo se imprime (ticket y A4/A5). No va al XML de SUNAT.
-- La BD se gestiona fuera de Laravel: espejar este script en los scripts externos.

SET lock_timeout = '5s';

DO $$
DECLARE
    c TEXT[];
BEGIN
    FOREACH c SLICE 1 IN ARRAY ARRAY[
        ['empresas',     'dato_extra_activo', 'BOOLEAN NOT NULL DEFAULT FALSE'],
        ['empresas',     'dato_extra_nombre', 'VARCHAR(30)'],
        ['comprobantes', 'dato_extra_nombre', 'VARCHAR(30)'],
        ['comprobantes', 'dato_extra_valor',  'VARCHAR(60)']
    ] LOOP
        IF NOT EXISTS (
            SELECT 1 FROM pg_attribute
            WHERE attrelid = ('public.' || c[1])::regclass AND attname = c[2] AND NOT attisdropped
        ) THEN
            EXECUTE format('ALTER TABLE public.%I ADD COLUMN %I %s', c[1], c[2], c[3]);
        END IF;
    END LOOP;
END $$;
