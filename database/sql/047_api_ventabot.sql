-- 047: API de solo lectura para VentaBot (bot de ventas por WhatsApp, otra plataforma).
-- 1) tokens_api: el token con que VentaBot lee el catálogo de UNA empresa. Se guarda solo su hash (SHA-256);
--    el token en claro se muestra una única vez al generarlo. Un token vigente por empresa e integración;
--    los revocados se conservan para la auditoría.
-- 2) Un cambio en una presentación (precio, nombre, alta, baja) marca el producto como modificado: la API
--    filtra por productos.actualizado_en ("modificado_desde") y las presentaciones no tienen fecha propia.
-- Idempotente. La BD se gestiona fuera de Laravel: espejar este script en los scripts externos.

CREATE TABLE IF NOT EXISTS tokens_api (
    id            UUID PRIMARY KEY DEFAULT uuid_v7(),
    empresa_id    UUID NOT NULL REFERENCES empresas(id),
    integracion   VARCHAR(30) NOT NULL DEFAULT 'ventabot',
    token_hash    CHAR(64) NOT NULL,
    -- los 4 últimos caracteres, para reconocerlo en pantalla sin poder reconstruirlo
    final         VARCHAR(4) NOT NULL,
    creado_por    UUID REFERENCES usuarios(id),
    creado_en     TIMESTAMPTZ NOT NULL DEFAULT now(),
    ultimo_uso_en TIMESTAMPTZ,
    revocado_en   TIMESTAMPTZ,
    CONSTRAINT uq_tokens_api_hash UNIQUE (token_hash)
);

CREATE UNIQUE INDEX IF NOT EXISTS uq_tokens_api_vigente ON tokens_api (empresa_id, integracion) WHERE revocado_en IS NULL;

-- la sincronización incremental pide "lo que cambió desde tal fecha" de una empresa
CREATE INDEX IF NOT EXISTS idx_productos_empresa_actualizado ON productos (empresa_id, actualizado_en);

CREATE OR REPLACE FUNCTION tocar_producto_por_presentacion() RETURNS TRIGGER AS $$
BEGIN
    -- el disparador trg_productos_upd pone actualizado_en = now() en cualquier UPDATE del producto
    IF TG_OP = 'DELETE' THEN
        UPDATE productos SET actualizado_en = now() WHERE id = OLD.producto_id;
        RETURN OLD;
    END IF;

    UPDATE productos SET actualizado_en = now() WHERE id = NEW.producto_id;
    RETURN NEW;
END;
$$ LANGUAGE plpgsql;

-- CREATE OR REPLACE (PG 14+): sin DROP, para no pedir un bloqueo de más si el script se vuelve a correr
CREATE OR REPLACE TRIGGER trg_presentaciones_tocan_producto
    AFTER INSERT OR UPDATE OR DELETE ON producto_presentaciones
    FOR EACH ROW EXECUTE FUNCTION tocar_producto_por_presentacion();

-- 3) El nombre de la categoría, la marca y el grupo de variantes también sale en la API: si se renombra,
--    sus productos cuentan como modificados. (Si se borra, la FK ya actualiza el producto.)
CREATE OR REPLACE FUNCTION tocar_productos_por_nombre() RETURNS TRIGGER AS $$
BEGIN
    EXECUTE format('UPDATE productos SET actualizado_en = now() WHERE %I = $1', TG_ARGV[0]) USING NEW.id;
    RETURN NEW;
END;
$$ LANGUAGE plpgsql;

CREATE OR REPLACE TRIGGER trg_categorias_tocan_productos
    AFTER UPDATE OF nombre ON categorias
    FOR EACH ROW WHEN (OLD.nombre IS DISTINCT FROM NEW.nombre)
    EXECUTE FUNCTION tocar_productos_por_nombre('categoria_id');

CREATE OR REPLACE TRIGGER trg_marcas_tocan_productos
    AFTER UPDATE OF nombre ON marcas
    FOR EACH ROW WHEN (OLD.nombre IS DISTINCT FROM NEW.nombre)
    EXECUTE FUNCTION tocar_productos_por_nombre('marca_id');

CREATE OR REPLACE TRIGGER trg_grupos_tocan_productos
    AFTER UPDATE OF nombre ON producto_grupos
    FOR EACH ROW WHEN (OLD.nombre IS DISTINCT FROM NEW.nombre)
    EXECUTE FUNCTION tocar_productos_por_nombre('grupo_id');
