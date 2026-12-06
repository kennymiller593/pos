-- 058 · Órdenes de compra y de servicio a proveedores (opcional por empresa).
--
-- El negocio emite a su proveedor una orden de compra (OC, bienes) o una orden de servicio (OS, trabajos de un
-- subcontratista): número correlativo por tipo y año (OC-2026-0001, OS-2026-0001), proveedor, ítems, precios,
-- moneda, condiciones y firma. Se envía en PDF y, cuando llega la mercadería o la factura, se convierte en una
-- compra con un clic.
--
-- ORDEN DE DESPLIEGUE: como el 051 y del 053 al 057, este archivo se aplica a mano en producción ANTES de subir el
-- código. Es seguro con el código anterior corriendo: crea dos tablas que ese código no conoce y añade columnas
-- que ni lee ni escribe (todas NULL o con valor por defecto: interruptor apagado, PEN, tipo de cambio 1).
--
-- Aditivo e idempotente: una empresa sin ordenes_compra_activo no ve nada nuevo, y una compra registrada como
-- siempre (sin orden) se guarda exactamente igual aunque la empresa tenga la opción.
--
-- Reglas:
--   · La numeración es por empresa, tipo y año y empieza en 1 (UNIQUE empresa_id + tipo + anio + numero). La
--     serializa el código con pg_advisory_xact_lock, como el correlativo de cotizaciones.
--   · Estados: emitida (editable y anulable), convertida (ya es una compra) y anulada. Una orden → una compra:
--     compras.orden_compra_id la enlaza. Si esa compra se anula, la orden vuelve a emitida.
--   · La orden puede ir en dólares (moneda + tipo de cambio referencial), pero la compra que nace de ella queda
--     SIEMPRE en soles (costo, deuda, pago, capas FIFO). compras.moneda, compras.tipo_cambio y
--     compras.total_origen son solo de referencia (PEN, 1 y NULL en todas las compras de siempre).
--   · Las líneas de la orden pueden no tener producto del catálogo (texto libre); al convertir, cada una se enlaza
--     a un producto o se quita. El texto de la orden se conserva en compra_detalles.descripcion (NULL = sin texto).

-- Si una tabla está ocupada no se espera indefinidamente con el bloqueo pedido: el archivo falla a los
-- 5 segundos. Solo puede pasar la primera vez; en las ejecuciones siguientes este archivo no pide ningún
-- bloqueo sobre tablas existentes, porque cada columna y cada restricción se comprueba antes en el catálogo.
SET lock_timeout = '5s';

-- Tablas nuevas (nadie las usa hasta que llega el código).
CREATE TABLE IF NOT EXISTS ordenes_compra (
    id                     UUID PRIMARY KEY DEFAULT uuid_v7(),
    empresa_id             UUID NOT NULL REFERENCES empresas(id),
    sucursal_id            UUID NOT NULL REFERENCES sucursales(id),
    usuario_id             UUID NOT NULL REFERENCES usuarios(id),
    proveedor_id           UUID NOT NULL REFERENCES proveedores(id),
    tipo                   VARCHAR(10) NOT NULL,                 -- compra (OC) | servicio (OS)
    anio                   SMALLINT NOT NULL,
    numero                 INTEGER NOT NULL,                     -- correlativo por empresa, tipo y año
    fecha_emision          DATE NOT NULL,
    fecha_entrega          DATE,
    moneda                 CHAR(3) NOT NULL DEFAULT 'PEN',
    tipo_cambio            NUMERIC(8,4) NOT NULL DEFAULT 1,      -- referencial
    -- foto del proveedor al emitir la orden
    proveedor_ruc          VARCHAR(20),
    proveedor_razon_social VARCHAR(250),
    proveedor_direccion    VARCHAR(250),
    atencion               VARCHAR(150),
    referencia_proveedor   VARCHAR(50),                          -- n.º de la cotización del proveedor
    facturar_a             VARCHAR(300),
    enviar_a               VARCHAR(300),
    contacto_recepcion     VARCHAR(100),
    condicion_pago         VARCHAR(100),
    observaciones          VARCHAR(1000),
    igv_modo               VARCHAR(10) NOT NULL DEFAULT 'mas_igv', -- mas_igv | incluido | sin_igv
    subtotal               NUMERIC(12,2) NOT NULL DEFAULT 0,
    igv                    NUMERIC(12,2) NOT NULL DEFAULT 0,
    total                  NUMERIC(12,2) NOT NULL DEFAULT 0,
    estado                 VARCHAR(12) NOT NULL DEFAULT 'emitida',
    anulada_en             TIMESTAMPTZ,
    anulada_por            UUID REFERENCES usuarios(id),
    creado_en              TIMESTAMPTZ NOT NULL DEFAULT now(),
    actualizado_en         TIMESTAMPTZ NOT NULL DEFAULT now(),
    CONSTRAINT ordenes_compra_tipo_check CHECK (tipo IN ('compra', 'servicio')),
    CONSTRAINT ordenes_compra_moneda_check CHECK (moneda IN ('PEN', 'USD')),
    CONSTRAINT ordenes_compra_igv_modo_check CHECK (igv_modo IN ('mas_igv', 'incluido', 'sin_igv')),
    CONSTRAINT ordenes_compra_estado_check CHECK (estado IN ('emitida', 'convertida', 'anulada')),
    CONSTRAINT ordenes_compra_entrega_check CHECK (fecha_entrega IS NULL OR fecha_entrega >= fecha_emision)
);

-- (CREATE INDEX IF NOT EXISTS pide bloqueo sobre la tabla antes de ver que el índice ya existe: se comprueba antes en el catálogo)
DO $$
BEGIN
    IF to_regclass('public.uq_ordenes_compra_numero') IS NULL THEN
        CREATE UNIQUE INDEX uq_ordenes_compra_numero ON public.ordenes_compra (empresa_id, tipo, anio, numero);
    END IF;
    IF to_regclass('public.idx_ordenes_compra_fecha') IS NULL THEN
        CREATE INDEX idx_ordenes_compra_fecha ON public.ordenes_compra (empresa_id, fecha_emision DESC);
    END IF;
    IF to_regclass('public.idx_ordenes_compra_proveedor') IS NULL THEN
        CREATE INDEX idx_ordenes_compra_proveedor ON public.ordenes_compra (proveedor_id);
    END IF;
END $$;

CREATE TABLE IF NOT EXISTS orden_compra_detalles (
    id               UUID PRIMARY KEY DEFAULT uuid_v7(),
    empresa_id       UUID NOT NULL REFERENCES empresas(id),
    orden_id         UUID NOT NULL REFERENCES ordenes_compra(id) ON DELETE CASCADE,
    orden            SMALLINT NOT NULL DEFAULT 0,
    producto_id      UUID REFERENCES productos(id),            -- NULL = texto libre (se enlaza al convertir)
    presentacion_id  UUID REFERENCES producto_presentaciones(id),
    descripcion      VARCHAR(250) NOT NULL,
    codigo_proveedor VARCHAR(60),                              -- Part # / código del proveedor
    unidad           VARCHAR(20),
    cantidad         NUMERIC(12,3) NOT NULL CHECK (cantidad > 0),
    precio_unitario  NUMERIC(14,6) NOT NULL,                   -- en la moneda de la orden, según igv_modo
    total            NUMERIC(12,2) NOT NULL
);

DO $$
BEGIN
    IF to_regclass('public.idx_orden_compra_detalles_orden') IS NULL THEN
        CREATE INDEX idx_orden_compra_detalles_orden ON public.orden_compra_detalles (orden_id, orden);
    END IF;
END $$;

-- Columnas nuevas en tablas existentes. Se crean solo si faltan: un ADD COLUMN IF NOT EXISTS pediría bloqueo
-- exclusivo sobre la tabla en cada deploy aunque la columna ya exista.
--   · empresas: el interruptor y quién firma las órdenes (nombre, cargo e imagen opcional de la firma).
--   · proveedores: dirección y correo (opcionales; la orden los copia y el correo se propone al enviarla).
--   · compras: la orden de la que nació (NULL = compra de siempre) y su moneda de referencia.
--   · compra_detalles: el texto de la línea de la orden (NULL = compra de siempre).
DO $$
DECLARE
    c TEXT[];
BEGIN
    FOREACH c SLICE 1 IN ARRAY ARRAY[
        ['empresas',        'ordenes_compra_activo', 'BOOLEAN NOT NULL DEFAULT FALSE'],
        ['empresas',        'orden_firma_nombre',    'VARCHAR(120)'],
        ['empresas',        'orden_firma_cargo',     'VARCHAR(80)'],
        ['empresas',        'orden_firma_url',       'VARCHAR(300)'],
        ['proveedores',     'direccion',             'VARCHAR(250)'],
        ['proveedores',     'email',                 'VARCHAR(150)'],
        ['compras',         'orden_compra_id',       'UUID'],
        ['compras',         'moneda',                'CHAR(3) NOT NULL DEFAULT ''PEN'''],
        ['compras',         'tipo_cambio',           'NUMERIC(8,4) NOT NULL DEFAULT 1'],
        ['compras',         'total_origen',          'NUMERIC(12,2)'],
        ['compra_detalles', 'descripcion',           'VARCHAR(250)']
    ] LOOP
        IF NOT EXISTS (
            SELECT 1 FROM pg_attribute
            WHERE attrelid = ('public.' || c[1])::regclass AND attname = c[2] AND NOT attisdropped
        ) THEN
            EXECUTE format('ALTER TABLE public.%I ADD COLUMN %I %s', c[1], c[2], c[3]);
        END IF;
    END LOOP;
END $$;

-- Restricciones sobre compras (la llave hacia la orden y la moneda). Cada una se crea UNA sola vez:
--   · se añade NOT VALID: bloqueo breve, sin recorrer la tabla;
--   · se valida aparte, más abajo, sin impedir que se registren compras.
DO $$
BEGIN
    IF NOT EXISTS (
        SELECT 1 FROM pg_constraint WHERE conname = 'compras_orden_compra_id_fkey' AND conrelid = 'public.compras'::regclass
    ) THEN
        ALTER TABLE public.compras
            ADD CONSTRAINT compras_orden_compra_id_fkey FOREIGN KEY (orden_compra_id) REFERENCES public.ordenes_compra(id) NOT VALID;
    END IF;

    IF NOT EXISTS (
        SELECT 1 FROM pg_constraint WHERE conname = 'compras_moneda_check' AND conrelid = 'public.compras'::regclass
    ) THEN
        ALTER TABLE public.compras ADD CONSTRAINT compras_moneda_check CHECK (moneda IN ('PEN', 'USD')) NOT VALID;
    END IF;
END $$;

-- Fuera del bloque anterior, para que el recorrido no se haga con el bloqueo del ADD todavía tomado. Solo valida
-- las que estén pendientes (también si una ejecución anterior se cortó entre el ADD y el VALIDATE).
DO $$
DECLARE
    restriccion TEXT;
BEGIN
    FOREACH restriccion IN ARRAY ARRAY['compras_orden_compra_id_fkey', 'compras_moneda_check'] LOOP
        IF EXISTS (
            SELECT 1 FROM pg_constraint
            WHERE conname = restriccion AND conrelid = 'public.compras'::regclass AND NOT convalidated
        ) THEN
            EXECUTE format('ALTER TABLE public.compras VALIDATE CONSTRAINT %I', restriccion);
        END IF;
    END LOOP;
END $$;

-- Buscar la compra que nació de una orden. Parcial: solo esas compras. Se comprueba antes en el catálogo (un
-- CREATE INDEX IF NOT EXISTS pediría bloqueo sobre compras en cada deploy). La primera vez recorre compras una
-- vez, bloqueando solo las escrituras en esa tabla mientras dura (un instante con decenas de miles de filas).
DO $$
BEGIN
    IF to_regclass('public.idx_compras_orden_compra') IS NULL THEN
        CREATE INDEX idx_compras_orden_compra ON public.compras (orden_compra_id) WHERE orden_compra_id IS NOT NULL;
    END IF;
END $$;
