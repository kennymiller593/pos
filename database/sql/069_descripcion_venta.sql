-- 069 · Editar la descripción de una línea al vender (p. ej. un lubricentro que vende "SERVICIO" y en cada venta
-- escribe qué hizo: "SERVICIO DE ESCAPE"). Opcional por empresa: Empresa → Módulos y opciones.
--
-- ORDEN DE DESPLIEGUE: se aplica a mano en producción ANTES de subir el código. Es seguro con el código anterior
-- corriendo: solo añade una columna que ese código ni lee ni escribe.
--
-- Aditivo e idempotente: una empresa sin descripcion_venta_activo vende exactamente igual.
--
-- Reglas:
--   · Lo escrito se guarda en comprobante_detalles.descripcion (columna de siempre): sale en el ticket, en el A4/A5
--     y va en el XML a SUNAT. El producto del catálogo no cambia…
--   · …salvo que el cajero marque "Guardar también en el producto": ahí la venta actualiza productos.nombre y el
--     precio de la presentación (exige los permisos de editar productos y de cambiar precios).
-- La BD se gestiona fuera de Laravel: espejar este script en los scripts externos.

SET lock_timeout = '5s';

DO $$
BEGIN
    IF NOT EXISTS (
        SELECT 1 FROM pg_attribute
        WHERE attrelid = 'public.empresas'::regclass AND attname = 'descripcion_venta_activo' AND NOT attisdropped
    ) THEN
        ALTER TABLE public.empresas ADD COLUMN descripcion_venta_activo BOOLEAN NOT NULL DEFAULT FALSE;
    END IF;
END $$;
