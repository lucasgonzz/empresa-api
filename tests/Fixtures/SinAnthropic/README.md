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

## Agregadas por U3 (flujos con capacidades de empresa-api)

- `busqueda_web_declaracion_deepseek.json`: la DECLARACIÓN de la herramienta de búsqueda web de DeepSeek, copiada de
  api-docs.deepseek.com/guides/web_tools/ («Declare the Tools») y api-docs.deepseek.com/guides/anthropic_api
  («Server tool usage»), leídas el 08/12/2026, con sus notas (sin `max_uses`, `tool_choice` no puede nombrarla).
  Ojo: el ejemplo de la página anthropic_api dice `web_search_20250305`; la guía propia de las herramientas web de
  DeepSeek dice `deepseek_web_search`. Se usa la segunda (la de DeepSeek) y la guardia de código prohíbe la primera.
- `busqueda_web_flash.json`, `busqueda_web_sin_confirmar_flash.json`, `busqueda_web_error_flash.json`: respuestas con
  los bloques `server_tool_use` / `web_search_tool_result` (forma de la doc; datos ficticios), una con `citations`.
- `codigo_de_barras_redaccion_flash.json`, `ficha_producto_flash.json`: redacción desde una base abierta y extracción de ficha.
- `escaneo_factura_flash.json`, `escaneo_factura_mal_leida_flash.json`: factura ficticia de 3 renglones que cierra
  (cantidad × costo × (1 − descuento) = total del renglón; neto 26.571,50; IVA 21 % 5.580,02; total 32.151,52) y una
  lectura con el total del renglón 2 sin el descuento (no cierra: pide relectura).
- `hechos_web_flash.json`, `hechos_web_con_cita_inventada_flash.json`: hechos de una ficha web con cita literal y con
  una cita que NO está en la página.

## Agregadas por los ajustes de calidad (9/12/2026)

A diferencia de las de arriba, éstas son las respuestas CRUDAS que devolvió DeepSeek en la medición real del informe
`trabajo/informes/20261209-producto-sin-anthropic-calidad-real.md` (entradas con datos ficticios; sin claves ni
headers; `id` reemplazado por uno ficticio y `encrypted_content` vaciado para achicar el archivo).

- `descripcion_mecanismo_inventado_flash.json`, `descripcion_mecanismo_boca_inventado_flash.json`: la llave combinada
  Bahco 10 mm de cromo vanadio, donde el modelo inventó «llave de tubo» y «boca combinada».
- `descripcion_electrica_con_potencia_flash.json`, `descripcion_electrica_con_potencia_2_flash.json`: el taladro TM500
  (evidencia con «500 W» y «mandril», sin la palabra «eléctrico») descrito correctamente como «herramienta eléctrica».
- `escaneo_factura_numero_corto_medido_flash.json`, `escaneo_factura_numero_largo_medido_flash.json`: lecturas de dos
  facturas sintéticas con el número de comprobante mal leído (`000101`, `000001003`).
- `busqueda_web_de_memoria_medida_flash.json`: el modelo NO buscó y contestó de memoria «Yerba Taragüi» con URLs inventadas.
- `busqueda_web_con_token_especial_medida_flash.json`: búsqueda real de un EAN de gaseosa con dos búsquedas; una consulta
  salió con el token `<｜end▁of▁thinking｜>` pegado.
