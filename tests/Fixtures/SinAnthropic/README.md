# Fixtures ficticias de la misión producto-sin-anthropic

Respuestas **inventadas a mano** del endpoint compatible de DeepSeek (`POST {base_url}/v1/messages`). No son
capturas ni salen de ninguna llamada real; los datos (artículos, razones sociales, CUIT) son de mentira.

Forma: `id`, `type`, `role`, `model`, `content[]` (bloques `thinking` primero cuando el razonamiento está prendido y
`text` después), `stop_reason`, `usage`. Fuente del formato: api-docs.deepseek.com/guides/anthropic_api (leída el
8/12/2026). Los ids de modelo son los de `config/services.php` (`deepseek-flash`, `deepseek-v4-pro`).

- `excel_articulos_pro.json`, `excel_clientes_pro.json`, `excel_proveedores_pro.json`: respuesta de DeepSeek Pro con
  bloque `thinking` primero y prosa antes del JSON (`column_mapping`).
- `validacion_imagen_flash.json`: veredicto de la validación de imágenes (Flash).
- `whatsapp_respuesta_flash.json`: texto del bot de WhatsApp (Flash).

Las unidades U2 y U3 agregan acá sus propias fixtures.

## Agregadas por U2 (flujos de texto de empresa-api)

- `resumen_texto_flash.json`: resumen de stock en texto corrido (hasta 6 oraciones).
- `resumen_ofertas_con_prosa_flash.json`: resumen de ofertas con PROSA antes del JSON (el recorte lo tiene que leer igual).
- `descripcion_fiel_flash.json`, `descripcion_con_rasgo_inventado_flash.json`, `descripcion_con_numero_inventado_flash.json`:
  descripciones de la evidencia ficticia «Taladro percutor 13 mm 650 W»: una fiel y dos que agregan lo que la evidencia no dice.
- `paletas_validas_flash.json`, `paletas_con_color_invalido_flash.json`, `paletas_con_prosa_flash.json`: tres paletas `#RRGGBB`.
- `catalogo_pdf_flash.json`: tabla de un catálogo PDF ficticio de 2 páginas.
