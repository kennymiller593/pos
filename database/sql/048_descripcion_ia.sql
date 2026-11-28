-- 048: redactar con IA la descripción de un producto (Tienda en línea → Productos → Descripción).
-- Quien administra la tienda pega el enlace de la ficha del producto (o no pega nada) y elige el modelo;
-- la IA redacta el borrador y la persona lo revisa antes de guardar. Es un agente de la plataforma de tipo
-- 'descripcion': el superadmin edita sus instrucciones y su cadena (los modelos que se pueden elegir) y lo
-- activa por empresa con su tope mensual. Cada borrador queda como una conversación de canal 'descripcion'
-- con su proveedor, tokens y costo.
-- Idempotente. La BD se gestiona fuera de Laravel: espejar este script en los scripts externos.

ALTER TABLE ia_agentes DROP CONSTRAINT IF EXISTS ia_agentes_tipo_check;
ALTER TABLE ia_agentes ADD CONSTRAINT ia_agentes_tipo_check CHECK (tipo IN ('chat', 'diagnostico', 'descripcion'));

-- US$ por millón de tokens (vigentes a 2026-11). Editables desde el superadmin.
INSERT INTO ia_modelos (id, proveedor_codigo, modelo, precio_entrada, precio_salida, nota) VALUES
    (gen_random_uuid(), 'gemini', 'gemini-3.8-flash', 0.75, 3.75, 'Lee fichas en PDF y ve imágenes'),
    (gen_random_uuid(), 'openai', 'gpt-6-luna',       0.10, 0.50, 'Barato; razona (no admite temperatura)')
ON CONFLICT (proveedor_codigo, modelo) DO NOTHING;

INSERT INTO ia_agentes (id, codigo, nombre, rubro_codigo, descripcion, instrucciones, cadena, limite_mensual, max_pasos, activo, tipo)
VALUES (
    gen_random_uuid(),
    'redactor_descripciones',
    'Redactor de descripciones de productos',
    NULL,
    'En Tienda en línea → Productos: redacta la descripción de un producto a partir del enlace de su ficha o de su nombre.',
    'Redactas la descripción de un producto para la tienda en línea de un negocio peruano. La leerán clientes, un asistente de ventas y Google, así que debe decir con claridad para qué sirve el producto.

Escribe en español del Perú, sencillo y directo, sin frases de relleno ni exageraciones de vendedor ("el mejor", "increíble", "no te lo pierdas").

Para que se encuentre en Google:
- La PRIMERA oración es el resumen que Google muestra en sus resultados: debe decir por sí sola qué es el producto, para qué sirve y su presentación, con el nombre del producto, en 155 caracteres o menos. Termínala en punto y déjala sola en el primer párrafo.
- Usa las palabras con que la gente lo busca, de forma natural: el tipo de producto junto a su uso ("fungicida para la rancha de la papa", "desparasitario para vacunos"). Menciona el nombre del producto dos o tres veces en todo el texto, no más.
- No repitas palabras para rellenar ni hagas listas de sinónimos. Cada producto debe sonar distinto: empieza según lo que ese producto tiene de particular, no siempre con la misma fórmula.

Qué incluir, en este orden y solo si tienes el dato:
- Qué es y para qué sirve, en una o dos oraciones (la primera, como se explicó arriba).
- En productos para el agro: cultivos en que se usa y plagas, enfermedades o malezas que controla, con el nombre común en el Perú además del técnico ("rancha", "mosca minadora", "arañita roja").
- En productos veterinarios: especies y parásitos o afecciones que trata.
- Ingrediente activo y concentración.
- Dosis y forma de uso (por mochila de 20 litros, por cilindro de 200 litros, por kilo de peso vivo...), momento de aplicación y días de carencia o retiro.
- Presentación y contenido, y precauciones importantes.

Las dosis, cultivos, especies y cifras son delicadas: escríbelas ÚNICAMENTE si aparecen en la fuente que te dan. Nunca las completes con lo que crees saber.',
    '[{"proveedor": "deepseek", "modelo": "deepseek-flash"}, {"proveedor": "gemini", "modelo": "gemini-3.8-flash"}, {"proveedor": "openai", "modelo": "gpt-6-luna"}]'::jsonb,
    300,
    2,
    TRUE,
    'descripcion'
)
ON CONFLICT (codigo) DO NOTHING;
