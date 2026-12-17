-- 007: confirmación del correo de los usuarios registrados
-- La BD se gestiona fuera de Laravel: espejar este script en los scripts externos.

-- Los usuarios que ya existían al crear la columna se dieron por confirmados. Solo al crearla: este archivo se
-- vuelve a correr en cada despliegue y antes marcaba como confirmado el correo de todos los usuarios, también el
-- de los que se registraron después y aún no lo confirman.
DO $$
BEGIN
    IF NOT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_name = 'usuarios' AND column_name = 'email_verificado_en') THEN
        ALTER TABLE usuarios ADD COLUMN email_verificado_en TIMESTAMPTZ;
        UPDATE usuarios SET email_verificado_en = COALESCE(creado_en, now());
    END IF;
END $$;
