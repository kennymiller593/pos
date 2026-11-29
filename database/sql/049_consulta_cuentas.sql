-- 049: cuentas de la API de consultas de DNI y RUC (Decolecta), administradas desde el superadmin.
-- Antes había un solo token en el .env del servidor: al agotarse su cuota, la búsqueda por DNI/RUC dejaba de
-- funcionar en todos los negocios hasta cambiarlo a mano por SSH. Ahora la plataforma registra varias cuentas,
-- marca cuál se usa y las demás quedan de respaldo: si la que está en uso responde "sin cuota" (403/429) o
-- "token inválido" (401), se pausa un rato y la consulta pasa a la siguiente.
-- El token se guarda cifrado (lo cifra la aplicación con su APP_KEY). Si no hay ninguna cuenta registrada se
-- sigue usando el token del .env (API_TOKEN_SUNAT), así que aplicar este script no cambia nada por sí solo.
-- Idempotente. La BD se gestiona fuera de Laravel: espejar este script en los scripts externos.

CREATE TABLE IF NOT EXISTS consulta_cuentas (
    id              UUID PRIMARY KEY DEFAULT uuid_v7(),
    nombre          VARCHAR(60) NOT NULL,
    -- cifrado por la aplicación; "final" son sus 4 últimos caracteres, para reconocerlo en pantalla
    token           TEXT NOT NULL,
    final           VARCHAR(4) NOT NULL,
    en_uso          BOOLEAN NOT NULL DEFAULT FALSE,
    orden           INTEGER NOT NULL DEFAULT 0,
    -- consultas respondidas por esta cuenta en el mes "mes" (AAAA-MM): para vigilar la cuota
    consultas_mes   INTEGER NOT NULL DEFAULT 0,
    mes             CHAR(7),
    ultimo_ok_en    TIMESTAMPTZ,
    ultimo_error    TEXT,
    ultimo_error_en TIMESTAMPTZ,
    pausada_hasta   TIMESTAMPTZ,
    creado_en       TIMESTAMPTZ NOT NULL DEFAULT now(),
    actualizado_en  TIMESTAMPTZ NOT NULL DEFAULT now()
);

-- una sola cuenta marcada "en uso"
CREATE UNIQUE INDEX IF NOT EXISTS uq_consulta_cuentas_en_uso ON consulta_cuentas (en_uso) WHERE en_uso;
