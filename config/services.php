<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Mailgun, Postmark, AWS and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'mailgun' => [
        'domain' => env('MAILGUN_DOMAIN'),
        'secret' => env('MAILGUN_SECRET'),
        'endpoint' => env('MAILGUN_ENDPOINT', 'api.mailgun.net'),
    ],

    'postmark' => [
        'token' => env('POSTMARK_TOKEN'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    /**
     * Certificados y clave privada de AFIP (grupo 220, prompt 01): antes vivían bajo public/afip/
     * (document root de Laravel), lo que los hacía potencialmente descargables por HTTP. Ahora
     * cuelgan de storage/app/afip, fuera del docroot, y estas rutas son configurables por .env para
     * que cada servidor pueda apuntar al nombre real del archivo que copió a mano al provisionar.
     * Ver docs/afip.md para el procedimiento de instalación.
     */
    'afip' => [
        // Certificado de producción (.crt) — se copia a mano en cada servidor, nunca en el repo.
        'cert_path'         => env('AFIP_CERT_PATH', storage_path('app/afip/production/cert.crt')),
        // Clave privada de producción (.key) — nunca se commitea.
        'key_path'          => env('AFIP_KEY_PATH', storage_path('app/afip/production/privada.key')),
        // Certificado de testing/homologación.
        'cert_path_testing' => env('AFIP_CERT_PATH_TESTING', storage_path('app/afip/testing/afip_cert.pem')),
        // Clave privada de testing/homologación.
        'key_path_testing'  => env('AFIP_KEY_PATH_TESTING', storage_path('app/afip/testing/afip_private.key')),
        // Directorio de trabajo de WSAA (TRA/TA/CMS por ws_name): se crea solo al vuelo, no requiere
        // provisión manual. TA.xml es una credencial viva (token+sign), por eso no puede vivir en public/.
        'wsaa_path'         => env('AFIP_WSAA_PATH', storage_path('app/afip/wsaa')),
    ],

    // Integración con admin-api central (sistema de releases/versiones).
    // - api_key: clave que admin-api envía hacia este cliente (debe coincidir con clients.api_key en admin-api).
    // - inbound_key: clave que este cliente envía hacia admin-api al reportar lecturas (debe coincidir con clients.inbound_api_key en admin-api).
    // - client_uuid: uuid propio de este cliente dentro del admin-api.
    // - require_api_key: TRI-ESTADO (misión cerrar-admin-sync, 10/10/2026). Variable .env: ADMIN_SYNC_REQUIRE_API_KEY.
    //   * true  => el middleware admin.api.key exige X-Admin-Api-Key.
    //   * false => no exige (apagado a propósito; es lo único que lo deja abierto en una instancia con clave).
    //   * null  => variable sin definir o vacía: AUTOMÁTICO. Exige la clave si la instancia tiene
    //     ADMIN_API_INBOUND_KEY cargada; si no la tiene (demos, tests) no hay con qué comparar y no exige.
    //   Un valor que no se entiende ('banana') cuenta como sin definir: ante la duda, el automático.
    //   Ver App\Http\Middleware\AdminApiKey.
    'admin_api' => [
        'url'               => env('ADMIN_API_URL'),
        'print_agent_url'   => env('ADMIN_PRINT_AGENT_ADMIN_URL'),
        'print_agent_key'   => env('ADMIN_PRINT_AGENT_ADMIN_KEY'),
        'api_key'           => env('ADMIN_API_INBOUND_KEY'),
        'inbound_key'       => env('ADMIN_API_OUTBOUND_KEY'),
        'client_uuid'       => env('ADMIN_API_CLIENT_UUID'),
        'client_front_id'   => env('ADMIN_API_CLIENT_FRONT_ID'),
        'require_api_key'   => (env('ADMIN_SYNC_REQUIRE_API_KEY') === null || (is_string(env('ADMIN_SYNC_REQUIRE_API_KEY')) && trim(env('ADMIN_SYNC_REQUIRE_API_KEY')) === '')) ? null : filter_var(env('ADMIN_SYNC_REQUIRE_API_KEY'), FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE),
        /**
         * Exige X-Admin-Api-Key SOLO en admin-sync/user-setup (middleware ClaveDeAdminEnSetup).
         * Apagada por defecto a propósito: admin-api todavía no manda el header a esa ruta y
         * prenderla antes rompería el alta de clientes. No la prendas hasta que lo mande.
         * Es independiente del flag global `require_api_key`: prender el global NO la activa.
         *
         * Pasa por filter_var BOOLEAN y no se deja el valor crudo: `env()` de Laravel solo convierte
         * 'true'/'false'/'null'/'empty' y devuelve cualquier otro texto tal cual, y un 'off' o un 'no'
         * (string no vacío) es truthy: la dejaría PRENDIDA y rompería el alta de clientes. Con
         * FILTER_VALIDATE_BOOLEAN, 'off'/'no'/'0'/''/false => false y 'on'/'yes'/'1'/'true'/true => true.
         */
        'require_key_for_setup' => filter_var(env('ADMIN_SYNC_SETUP_REQUIRE_API_KEY', false), FILTER_VALIDATE_BOOLEAN),
    ],

    /**
     * Cliente HTTP hacia api.mercadolibre.com (Guzzle vía Illuminate\Http\Client).
     * En Windows/WAMP sin CA bundle suele aparecer cURL error 60; ver .env.example.
     */
    'mercadolibre' => [
        'guzzle_verify' => filter_var(
            env('MERCADO_LIBRE_GUZZLE_VERIFY_SSL', env('APP_ENV') === 'production'),
            FILTER_VALIDATE_BOOLEAN
        ),
        'guzzle_ca_bundle' => env('MERCADO_LIBRE_GUZZLE_CA_BUNDLE', ''),

        /*
         * Misión mercado-libre-integracion (27/10/2026). Todo lo de abajo se lee con config() y no
         * con env() suelto en el código: con config:cache activo (lo normal en producción) env()
         * fuera de config/ devuelve el default y la integración quedaba muda sin que nadie lo note.
         */

        // Credenciales de la APLICACIÓN de ComercioCity en Mercado Libre (no son del comercio).
        // `MercadoLibreAppCredentials` lee primero la fila `mercado_libre` de `platforms` y, si no
        // está completa, cae a estas. El secret nunca se loguea ni viaja en una respuesta.
        'client_id'     => env('MERCADO_LIBRE_CLIENT_ID'),
        'client_secret' => env('MERCADO_LIBRE_CLIENT_SECRET'),

        // LEGACY: callback propia de este backend registrada en la app de ML (una por cliente).
        // Solo se usa si `oauth_relay_url` viene vacía, o para canjear un `state` del formato viejo
        // (el id numérico del conector).
        'redirect_uri'  => env('MERCADO_LIBRE_REDIRECT_URI'),

        // URL CENTRAL del admin a la que ML redirige después de autorizar, para TODOS los clientes
        // (igual que Mercado Pago). Es la `redirect_uri` de la autorización Y del canje del code:
        // ML exige que sean idénticas. El admin lee el host que viaja en el `state` y reenvía a
        // `<base del cliente>/platform-connector/mercadolibre/callback`. Vacía = vuelve a la legacy.
        'oauth_relay_url' => env('MERCADO_LIBRE_OAUTH_RELAY_URL', 'https://api-admin.comerciocity.com/api/mercadolibre/callback'),

        // Un pedido PAGO de ML genera la venta solo (decisión de Lucas, 27/10/2026). En false los
        // pedidos llegan igual y la venta se genera a mano desde el módulo, como antes.
        'crear_venta_automatica' => filter_var(env('MERCADO_LIBRE_CREAR_VENTA_AUTOMATICA', true), FILTER_VALIDATE_BOOLEAN),

        // LEGACY: la variable vieja que hacía lo mismo. Si está en true también prende la venta
        // automática, para que un .env que ya la tenía no cambie de comportamiento.
        'crear_sales_al_descargar_legacy' => filter_var(env('CREAR_SALES_AL_DESCARGAR_MELI_ORDERS', false), FILTER_VALIDATE_BOOLEAN),

        // Tope de artículos que `sync_to_meli_articles` procesa por corrida (una por minuto). Con
        // 30 y la pausa de abajo, una corrida dura menos de un minuto aun con 2-3 llamadas por
        // artículo. La app de ML tiene un cupo compartido por TODOS los clientes.
        'max_por_corrida' => (int) env('MERCADO_LIBRE_MAX_POR_CORRIDA', 30),

        // Tope de pedidos que trae una consulta periódica (páginas de 50). Si ML tiene más
        // actualizados en la ventana, se traen los más recientes y se avisa al dueño una vez.
        'max_pedidos_por_consulta' => (int) env('MERCADO_LIBRE_MAX_PEDIDOS_POR_CONSULTA', 1000),

        // Pausa mínima entre dos llamadas a la API de ML desde un mismo proceso (milisegundos).
        'ms_entre_llamadas' => (int) env('MERCADO_LIBRE_MS_ENTRE_LLAMADAS', 250),

        // Base del backoff ante un 429 / 5xx (milisegundos): 1 s, 2 s, 4 s más jitter. Configurable
        // para que los tests no duerman de verdad.
        'backoff_ms' => (int) env('MERCADO_LIBRE_BACKOFF_MS', 1000),

        // Espera ante un 409 de ML ("optimistic locking"), en milisegundos, antes del único reintento.
        'espera_409_ms' => (int) env('MERCADO_LIBRE_ESPERA_409_MS', 2000),
    ],

    /*
     * Kapso (proxy WhatsApp / Meta Cloud API).
     * verify_ssl=false en WAMP/Windows si no hay CA bundle disponible.
     */
    'kapso' => [
        'verify_ssl' => env('KAPSO_VERIFY_SSL', true),
        'ca_bundle'  => env('KAPSO_CA_BUNDLE', null),
    ],

    // Extracción de catálogos PDF en la prueba, con DeepSeek Flash (el PDF se manda como TEXTO extraído).
    'importacion_pdf_ia' => [
        'model' => env('IMPORTACION_PDF_IA_MODEL', env('DEEPSEEK_MODEL_AGIL', 'deepseek-flash')),
    ],

    /*
     * API de DeepSeek — el ÚNICO proveedor de IA del producto (misión producto-sin-anthropic, 8/12/2026,
     * pedido de Lucas: "que ningún componente de ComercioCity llame a la API de Claude/Anthropic"; antes era
     * el segundo proveedor del asistente, misión proveedores-ia-deepseek, 22/9/2026).
     *
     * Cuatro tareas tienen su modelo elegible por cliente desde el admin (ModelosIaHelper): el asistente (que
     * se traduce a `agente_proveedor` + `agente_pensamiento`), el bot de WhatsApp (`users.ia_modelo_whatsapp`),
     * la verificación de imágenes (`users.ia_modelo_imagenes`) y la importación de Excel
     * (`users.ia_modelo_excel`). Por defecto van todas a DeepSeek (Flash, salvo Excel que va a Pro). Sin
     * DEEPSEEK_API_KEY cada flujo queda "sin configurar" (mensaje claro): no hay otro proveedor al que caer.
     *
     * Se le pega por su endpoint COMPATIBLE con el formato de mensajes (`base_url` termina en `/anthropic`;
     * api-docs.deepseek.com/guides/anthropic_api, leído el 8/12/2026): acepta el mismo payload de
     * `/v1/messages` —system, tools con input_schema, bloques tool_use / tool_result, imágenes base64— y
     * contesta con la misma forma (content[], stop_reason, usage). La clave viaja por `Authorization: Bearer`.
     * Por eso no hay un traductor de formatos: lo único que cambia por flujo es el id del modelo y el
     * parámetro `thinking`. Todo eso lo resuelve ProveedorIaHelper.
     *
     * Los ids de los modelos salen de api-docs.deepseek.com/quick_start/pricing (leída el 8/12/2026):
     * `deepseek-flash` es el rápido y barato, con visión; `deepseek-v4-pro` razona a fondo y no ve imágenes.
     * DeepSeek no tiene "equilibrado": el dueño elige entre Ágil (Flash) y Profundo (Pro). `model` es el
     * "general", el que usan el bot de WhatsApp y el título.
     *
     * `model_vision` es el modelo CON visión: cuando el dueño manda una foto y está en Profundo, esa
     * llamada va con este modelo (con el thinking de Profundo igual prendido: Flash también razona).
     * Sin esto la foto viajaría a Pro, que no la ve — y DeepSeek no devuelve un error: mapea el
     * pedido y contesta sin haber mirado la imagen. Por eso el modelo se elige explícito.
     *
     * Los flujos de texto y de capacidades (descripciones, paletas, resúmenes, catálogo PDF, escaneo,
     * código de barras, fichas web) leen el modelo de una clave PROPIA con default a Flash, así se mueve
     * por .env sin deploy de código (`model_descripciones`, `model_paletas`, `model_resumenes`,
     * `model_catalogo_pdf`, `model_escaneo`, `model_escaneo_revision`, `model_codigo_barras`,
     * `model_fichas_web`).
     *
     * El thinking de DeepSeek viene PRENDIDO por defecto, así que Ágil lo manda `disabled` (contestar
     * rápido) y Profundo lo manda `enabled`.
     *
     * `max_tokens_profundo` es el techo de salida cuando el thinking va `enabled` (Profundo): no está
     * documentado si el endpoint compatible cuenta los tokens de razonamiento contra
     * `max_tokens` (en el formato OpenAI no los cuenta; en el de Anthropic sí), y con los 1500 del
     * asistente un razonamiento largo podría cortar antes de escribir una sola palabra de respuesta.
     * ProveedorIaHelper::agregar_thinking() sube el techo del payload a este valor cuando el que trae
     * es menor (nunca lo baja). Es inocuo para el costo: la salida se paga por token generado, no
     * por el techo declarado.
     *
     * Sin `DEEPSEEK_API_KEY` en el .env de la instalación, DeepSeek no se puede elegir (el modal lo
     * muestra como no disponible y el PUT contesta 422). El bloque TLS hereda los nombres de variable
     * de siempre (`ANTHROPIC_CAINFO` / `ANTHROPIC_VERIFY_SSL`) como respaldo de `DEEPSEEK_CAINFO` /
     * `DEEPSEEK_VERIFY_SSL`: NO son llamadas, son el cacert.pem de instalaciones WAMP/Windows viejas, y
     * renombrarlos rompería su TLS (la guardia de código los documenta como excepción).
     */
    'deepseek' => [
        'api_key'             => env('DEEPSEEK_API_KEY'),
        'base_url'            => env('DEEPSEEK_BASE_URL', 'https://api.deepseek.com/anthropic'),
        'model'               => env('DEEPSEEK_MODEL', 'deepseek-flash'),
        'model_agil'          => env('DEEPSEEK_MODEL_AGIL', 'deepseek-flash'),
        'model_profundo'      => env('DEEPSEEK_MODEL_PROFUNDO', 'deepseek-v4-pro'),
        'model_vision'        => env('DEEPSEEK_MODEL_VISION', 'deepseek-flash'),
        // Modelos por flujo (default Flash; se mueven por .env sin deploy). Los usan las unidades de texto y de
        // capacidades de la misión producto-sin-anthropic.
        'model_descripciones'    => env('DEEPSEEK_MODEL_DESCRIPCIONES', env('DEEPSEEK_MODEL_AGIL', 'deepseek-flash')),
        'model_paletas'          => env('DEEPSEEK_MODEL_PALETAS', env('DEEPSEEK_MODEL_VISION', 'deepseek-flash')),
        'model_resumenes'        => env('DEEPSEEK_MODEL_RESUMENES', env('DEEPSEEK_MODEL_AGIL', 'deepseek-flash')),
        'model_catalogo_pdf'     => env('DEEPSEEK_MODEL_CATALOGO_PDF', env('DEEPSEEK_MODEL_AGIL', 'deepseek-flash')),
        'model_escaneo'          => env('DEEPSEEK_MODEL_ESCANEO', env('DEEPSEEK_MODEL_VISION', 'deepseek-flash')),
        'model_escaneo_revision' => env('DEEPSEEK_MODEL_ESCANEO_REVISION', env('DEEPSEEK_MODEL_VISION', 'deepseek-flash')),
        'model_codigo_barras'    => env('DEEPSEEK_MODEL_CODIGO_BARRAS', env('DEEPSEEK_MODEL_AGIL', 'deepseek-flash')),
        'model_fichas_web'       => env('DEEPSEEK_MODEL_FICHAS_WEB', env('DEEPSEEK_MODEL_AGIL', 'deepseek-flash')),
        'thinking_agil'       => env('DEEPSEEK_THINKING_AGIL', 'disabled'),
        'thinking_profundo'   => env('DEEPSEEK_THINKING_PROFUNDO', 'enabled'),
        'max_tokens_profundo' => (int) env('DEEPSEEK_MAX_TOKENS_PROFUNDO', 8000),
        /*
         * `budget_tokens` que acompaña al thinking `enabled`. DeepSeek lo ignora (lo dice su doc),
         * pero el esquema de Anthropic que ese endpoint imita lo exige con `enabled`: se manda para
         * que un Profundo no rebote con 400 si la validación copia el esquema. Tiene que quedar por
         * debajo de `max_tokens_profundo` (el helper lo recorta si no).
         */
        'thinking_budget_tokens' => (int) env('DEEPSEEK_THINKING_BUDGET_TOKENS', 4000),
        /*
         * Misión asistente-deepseek-pro-razona (24/9/2026): con true, un turno ESCALADO que lleva
         * fotos corre en `model_profundo` (Pro, que no ve imágenes) con el thinking prendido desde
         * la vuelta 0, y las fotos le llegan como TEXTO: las transcribe `model_vision` (Flash, sin
         * pensar) en una llamada al arrancar el turno (TranscripcionDeFotosIaHelper). Con false, un
         * turno con foto corre en `model_vision` con visión, como antes de esta misión. Existe para
         * poder comparar las dos formas (A/B) sin tocar código.
         */
        'pro_con_transcripcion' => filter_var(env('DEEPSEEK_PRO_CON_TRANSCRIPCION', true), FILTER_VALIDATE_BOOLEAN),
        'ca_bundle'           => env('DEEPSEEK_CAINFO', env('ANTHROPIC_CAINFO')),
        'verify_ssl'          => filter_var(env('DEEPSEEK_VERIFY_SSL', env('ANTHROPIC_VERIFY_SSL', true)), FILTER_VALIDATE_BOOLEAN),
    ],

    /**
     * Validación de imagen por visión IA (grupo 201, prompt 02): antes de asignar una imagen
     * encontrada por Google a un artículo, ArticleImageValidationService le pide a la IA (DeepSeek Flash) que
     * confirme si la imagen realmente muestra el producto (y no una lista de precios, un
     * catálogo en PDF, un logo, etc). Estas claves son propias de este servicio puntual; la clave
     * de API, la URL y el TLS salen del bloque del proveedor que corresponda.
     *
     * Misión modelos-ia-por-cliente (30/9/2026): el proveedor y el modelo los elige el admin por
     * cliente (`users.ia_modelo_imagenes`, default DeepSeek Flash, el único DeepSeek con visión) y
     * los resuelve ModelosIaHelper. Misión producto-sin-anthropic: se borró el modelo LEGADO de Claude;
     * sin DEEPSEEK_API_KEY la validación queda "sin evaluar" (fail-open).
     */
    'article_image_validation' => [
        // Permite apagar la validación por completo (fail-open): en false, el servicio
        // devuelve 'evaluated' => false y 'accepted' => true sin llamar a la API.
        'enabled'          => filter_var(env('ARTICLE_IMAGE_VALIDATION_ENABLED', true), FILTER_VALIDATE_BOOLEAN),
        // Timeout en segundos de la request HTTP al proveedor de IA (el que corresponda).
        'timeout'          => (int) env('ARTICLE_IMAGE_VALIDATION_TIMEOUT', 25),
        // Lado mayor máximo (px) al que se redimensiona la imagen antes de mandarla a la IA,
        // para bajar el costo en tokens sin perder precisión de la validación.
        'max_side'         => (int) env('ARTICLE_IMAGE_VALIDATION_MAX_SIDE', 512),
        // Techo de llamadas reales a la IA por corrida de batch (protección de costo).
        'max_calls_batch'  => (int) env('ARTICLE_IMAGE_VALIDATION_MAX_CALLS_BATCH', 300),
    ],

    /**
     * Importación de Excel con IA (AiExcelAnalyzer, AiClientAnalyzer, AiProviderAnalyzer): la
     * identificación de columnas y la recomendación. Misión modelos-ia-por-cliente (30/9/2026).
     *
     * El proveedor y el modelo los elige el admin por cliente (`users.ia_modelo_excel`, default
     * DeepSeek Pro: es una llamada por archivo y un mapeo mal hecho ensucia un catálogo entero) y
     * los resuelve ModelosIaHelper. La clave, la URL y el TLS salen del bloque del proveedor.
     *
     * - `timeout`: segundos de la llamada. Era 60 fijo en los tres analizadores; sube a 120 porque
     *   DeepSeek Pro razona (thinking enabled) antes de contestar y tarda más que un modelo sin razonar.
     *
     * Los techos de salida (4000 artículos / 2000 clientes y proveedores) siguen como constantes de
     * cada analizador para las llamadas sin razonamiento.
     *
     * - `max_tokens_con_razonamiento`: el techo cuando el thinking va prendido (DeepSeek Pro). El
     *   razonamiento puede contar contra max_tokens y el column_mapping de una planilla ancha es
     *   largo: con menos, Pro puede cortar el JSON a la mitad (stop_reason = max_tokens), y eso se
     *   le muestra al usuario como "no se pudo interpretar la planilla". No cambia el costo: se paga
     *   por token generado, no por el techo declarado.
     */
    'importacion_excel_ia' => [
        'timeout'                     => (int) env('IMPORTACION_EXCEL_IA_TIMEOUT', 120),
        'max_tokens_con_razonamiento' => (int) env('IMPORTACION_EXCEL_IA_MAX_TOKENS_CON_RAZONAMIENTO', 16000),
    ],

    /**
     * Escaneo de facturas de compra con IA (misión escaneo-factura-compra): el usuario saca
     * una foto de la factura del proveedor y el sistema extrae la tabla de artículos y los
     * datos del comprobante. Reutiliza la clave, el ca_bundle y el verify_ssl del bloque 'deepseek' de
     * arriba; estas claves son propias de este flujo.
     */
    'escaneo_factura_compra' => [
        /*
         * Modelo de la PRIMERA lectura (misión escaneo-factura-haiku, 2/11/2026). Es el económico
         * y alcanza porque no trabaja solo: lee la foto agrandada, y si la cuenta de los renglones
         * no da, `model_revision` relee la factura entera. Ver necesita_revision() en
         * EscaneoFacturaCompraService.
         *
         * 🔴 Solo no alcanza, y está medido (10 facturas reales, 30 lecturas): con la foto tal
         * cual leyó mal 17 códigos, y aun agrandada se equivoca al interpretar bonificaciones
         * dobles (50 % + 15 % tomado como 50 %). No lo dejes sin la revisión para ahorrar más.
         *
         * ⚠️ El id va SIN sufijo de fecha, y no es un descuido: los ids vigentes de Anthropic
         * son completos así como están. Los otros dos bloques de este archivo
         * (article_image_validation, anthropic) llevan fecha porque se escribieron cuando esa
         * era la convención, no porque haga falta. No le agregues una.
         *
         * Se puede cambiar por .env sin tocar código (ESCANEO_FACTURA_MODEL), que es la salida
         * si algún cliente necesita otro modelo o si aparece uno mejor para leer facturas.
         */
        'model'         => env('ESCANEO_FACTURA_MODEL', env('DEEPSEEK_MODEL_ESCANEO', env('DEEPSEEK_MODEL_VISION', 'deepseek-flash'))),
        /*
         * Modelo que RELEE la factura cuando la primera lectura no pasa el control, o falló. Gana
         * su lectura entera, sin mezclar campos con la anterior: en la medición no equivocó ningún
         * renglón en 20 lecturas, pero cuesta unas 15 veces más, por eso no lee todas.
         */
        'model_revision' => env('ESCANEO_FACTURA_MODEL_REVISION', env('DEEPSEEK_MODEL_ESCANEO_REVISION', env('DEEPSEEK_MODEL_VISION', 'deepseek-flash'))),
        // Timeout en segundos de CADA request a la IA (una factura revisada hace dos seguidas,
        // y RunProviderOrderScanJob tiene que tolerar las dos). Varias páginas tardan.
        'timeout'       => (int) env('ESCANEO_FACTURA_TIMEOUT', 180),
        // Lado mayor (px) al que se redimensiona cada foto. 1568 es el lado con el que se midió la
        // lectura de facturas; con 512 (el de la validación de imágenes de producto) los
        // códigos de artículo impresos chicos quedan ilegibles.
        'max_side'      => (int) env('ESCANEO_FACTURA_MAX_SIDE', 1568),
        // Páginas por escaneo. Más de 6 imágenes en una sola llamada empieza a costar caro y
        // a acercarse al límite de contexto.
        'max_imagenes'  => (int) env('ESCANEO_FACTURA_MAX_IMAGENES', 6),
        // Tamaño máximo por archivo subido, en MB, ANTES de redimensionar.
        'max_mb'        => (int) env('ESCANEO_FACTURA_MAX_MB', 12),
        // Tokens máximos de la respuesta. Con 8000 una factura de muchos renglones y nombres
        // largos (medido en demo el 5/9/2026: cañas de pescar con descripciones detalladas) corta
        // el JSON a mitad de camino y el escaneo falla con "JSON inválido".
        'max_tokens'    => (int) env('ESCANEO_FACTURA_MAX_TOKENS', 16000),
    ],

    /*
     * Asistente IA — búsqueda de un producto por su código de barras (misión
     * asistente-fotos-barras-y-compras, 24/9/2026). La usa BusquedaPorCodigoDeBarrasIaHelper.
     *
     * Va con la clave de DeepSeek de la plataforma (bloque 'deepseek' de arriba) y su herramienta de
     * búsqueda web del servidor (misión producto-sin-anthropic, 8/12/2026). Mismo criterio que el escaneo.
     *
     * `tope_diario_defecto` es el tope de búsquedas WEB por negocio por día cuando el admin no le
     * mandó uno (users.plan_ia_tope_busquedas_web_diarias null). Decisión de Lucas del 24/9: 30.
     * Lo que sale de Open Food Facts / Open Beauty Facts no cuenta: es gratis.
     */
    'asistente_ia' => [
        'busqueda_codigo_barras' => [
            // Flash alcanza: busca, lee dos o tres páginas y arma un JSON corto.
            'model'               => env('BUSQUEDA_CODIGO_BARRAS_MODEL', env('DEEPSEEK_MODEL_CODIGO_BARRAS', env('DEEPSEEK_MODEL_AGIL', 'deepseek-flash'))),
            'tope_diario_defecto' => (int) env('BUSQUEDA_CODIGO_BARRAS_TOPE_DIARIO', 30),
            // Búsquedas web por consulta (el `max_uses` de la herramienta de búsqueda web).
            'max_busquedas'       => (int) env('BUSQUEDA_CODIGO_BARRAS_MAX_BUSQUEDAS', 3),
            // Timeout de la llamada con búsqueda web; medido ~7 s el 24/9/2026.
            'timeout'             => (int) env('BUSQUEDA_CODIGO_BARRAS_TIMEOUT', 60),
        ],
    ],

    /*
     * API OpenAI — embeddings vectoriales del catálogo de artículos (text-embedding-3-small).
     * El token se configura en .env como OPENAI_API_KEY.
     * Reutiliza la configuración TLS de deepseek (verify_ssl / ca_bundle) para
     * mantener coherencia entre entornos Windows/WAMP y producción Linux.
     */
    'openai' => [
        'api_key' => env('OPENAI_API_KEY', ''),

        /*
         * Pausa global de la generación de embeddings (misión busqueda-lenta-y-pausa-embeddings,
         * 14/9/2026), independiente de la extensión whatsapp_ia por cliente — ver
         * EMBEDDINGS_GENERACION_PAUSADA en .env.example. Va acá y no se lee con env() directo en
         * el código de aplicación: con config:cache activo (lo normal en producción) env() fuera
         * de config/ devuelve el default, y esta misma clase de bug ya rompió DURACION_REPORTES
         * en producción (ver CompanyPerformanceController::check_tiempo_ultima_creada()).
         */
        'embeddings_generacion_pausada' => filter_var(env('EMBEDDINGS_GENERACION_PAUSADA', false), FILTER_VALIDATE_BOOLEAN),
        'embeddings_omitir_importacion' => filter_var(env('EMBEDDINGS_OMITIR_IMPORTACION', false), FILTER_VALIDATE_BOOLEAN),

        /*
         * Minutos que dura el corte automático de embeddings cuando OpenAI rechaza la credencial
         * (401/403 con cuerpo de OpenAI, o 429 sin crédito; misión embeddings-corte-credencial-20261123).
         * Pasado ese tiempo la siguiente pasada del comando vuelve a probar sola. Mismo motivo que arriba
         * para estar acá: con config:cache env() fuera de config/ devuelve el default. Ver
         * EmbeddingsCredencialCorte (incluye la salida manual con `cache:forget`).
         */
        'embeddings_corte_minutos' => (int) env('EMBEDDINGS_CORTE_MINUTOS', 60),

        /*
         * Modelo con que se pasan a texto los audios del dueño en la app «ComercioCity IA» (misión
         * app-ia-y-memoria, 29/10/2026): el mensaje de audio y el dictado del cuestionario. Misma clave que
         * los embeddings. Ver TranscripcionDeAudioIaHelper.
         */
        'modelo_transcripcion' => env('OPENAI_MODELO_TRANSCRIPCION', 'gpt-4o-mini-transcribe'),
    ],

    /*
     * Imágenes que el agente genera para el dueño desde la app «ComercioCity IA» (misión app-ia-y-memoria,
     * 29/10/2026): la herramienta pedir_imagen deja el pedido, el admin lo genera en la PC de Lucas y lo
     * devuelve. `tope_diario`: pedidos por día y por dueño; pasado el tope, el agente lo explica y no se
     * pide nada. Ver PedidosDeImagenIaHelper.
     */
    'ia_imagenes' => [
        'tope_diario' => (int) env('IA_IMAGENES_TOPE_DIARIO', 20),
    ],

    /**
     * Google Custom Search API (asignación batch de imágenes en ProcessArticleBatchImagesJob).
     * En Windows/WAMP sin CA bundle suele aparecer cURL error 60; ver .env.example.
     */
    'google_custom_search' => [
        'guzzle_verify' => filter_var(
            env('GOOGLE_CUSTOM_SEARCH_GUZZLE_VERIFY_SSL', env('APP_ENV') === 'production'),
            FILTER_VALIDATE_BOOLEAN
        ),
        'guzzle_ca_bundle' => env('GOOGLE_CUSTOM_SEARCH_GUZZLE_CA_BUNDLE', ''),

        /**
         * Fallback del header `Referer` que se manda en las llamadas server-to-server a la API de
         * Google (la key tiene restriccion por referrer HTTP: sin el header, Google responde
         * "Requests from referer <empty> are blocked").
         *
         * En el caso normal NO hace falta cargarla: el valor se deriva del host de `APP_URL`, que
         * es el mismo que el navegador manda cuando la busqueda se hace desde el front. Solo se
         * carga en instalaciones cuyo `APP_URL` no es `comerciocity.com` ni un subdominio suyo
         * (cliente con dominio propio), con una URL que matchee el patron cargado en Google Cloud
         * Console. Ver GoogleSearchHelpers::google_api_referer().
         */
        'referer' => env('GOOGLE_SEARCH_REFERER', ''),
    ],

    /**
     * Serper (https://serper.dev): Google Imágenes por API, el proveedor de búsqueda de las
     * asignaciones inteligentes de imágenes (misión imagenes-catalogo-completo, 27/9/2026).
     *
     * Por qué existe además de Google Custom Search: Custom Search da 100 búsquedas por día por
     * proyecto (el 22/9/2026 el panel no dejó subirlas), la clave es prácticamente una sola para
     * toda la flota y el servicio se apaga el 1/1/2027. Serper cobra USD 0,30 a 1 cada 1.000
     * búsquedas y no tiene ese techo. Custom Search queda de respaldo para las asignaciones por
     * selección de los clientes que no tengan esta clave.
     *
     * 🔴 "Todo el catálogo" (acceso maestro) NO se puede lanzar sin clave de Serper: con 100
     * búsquedas por día un catálogo de 5.000 artículos no termina nunca.
     *
     * La clave sale de dos lados (misión serper-en-user-setup, 28/9/2026), y la del comercio gana:
     *   1. `users.serper_api_key` del dueño: la manda el admin en el user-setup / demo-setup de una
     *      instalación nueva (Configuración → Implementación → Serper);
     *   2. esta, `SERPER_API_KEY` del .env: el respaldo, y el único camino para un cliente que ya
     *      estaba instalado (se carga a mano, tarea manual del despliegue).
     * Ver ImageSearchProviderFactory::clave_serper_para().
     *
     * `gl` y `hl` son el país y el idioma de la búsqueda (Argentina y español por defecto): cambian
     * qué tiendas aparecen primero y en qué idioma vienen los títulos.
     */
    'serper' => [
        'api_key' => env('SERPER_API_KEY', ''),
        'gl'      => env('SERPER_GL', 'ar'),
        'hl'      => env('SERPER_HL', 'es'),
    ],

    /**
     * Asignaciones inteligentes de imágenes (misión imagenes-catalogo-completo, 27/9/2026).
     *
     * `tope_catalogo`: artículos como máximo por cada lanzamiento de "todo el catálogo". Con más
     * artículos sin imagen se toman primero los publicados en la tienda, después los que tienen
     * stock y después el resto; al terminar se relanza y sigue con los que faltan. 5.000 son una
     * noche de trabajo (~8 s por artículo).
     *
     * `segundos_por_tramo`: cuánto trabaja cada tramo del job antes de re-encolarse. 50 s porque en
     * el VPS hay UN worker por cliente y el asistente / Tienda Nube no pueden esperar más que eso,
     * y porque Hostinger mata procesos largos. Un tramo procesa siempre al menos un artículo, y el
     * job lo acota a 20..90 s (ProcessImageAssignmentRunJob::segundos_por_tramo()).
     */
    'imagenes_inteligentes' => [
        'tope_catalogo'      => (int) env('IMAGENES_TOPE_CATALOGO', 5000),
        'segundos_por_tramo' => (int) env('IMAGENES_SEGUNDOS_POR_TRAMO', 50),
    ],

    /**
     * Búsqueda masiva de peso y medidas (misión medidas-masivas-catalogo, 27/10/2026). Espejo de
     * `imagenes_inteligentes`: `tope_catalogo` son los artículos como máximo por lanzamiento de «todo el
     * catálogo» (se relanza y sigue con los que faltan) y `segundos_por_tramo` cuánto trabaja cada tramo
     * del job antes de re-encolarse (el job lo acota a 20..90 s).
     *
     * Respaldo por el scrape de Serper (misión medidas-sin-datos, 28/10/2026): cuando una página no se baja
     * (403, timeout) o es un PDF, el motor le pide su texto a scrape.serper.dev (2 créditos normalmente, hasta 10
     * en sitios difíciles). Topes de costo:
     *   - `max_scrapes_por_articulo`: scrapes como máximo por artículo, sumando los planes (0 = apagado).
     *   - `max_creditos_por_scrape`: créditos que se esperan como máximo por scrape. Si Serper cobra más, igual se
     *     usa la respuesta pero queda anotado en el diagnóstico (`creditos_sobre_el_tope`).
     *   - `max_creditos_por_corrida`: créditos del respaldo como máximo por corrida (se suman los `credits` de
     *     `serper_usage_events` con proceso `medidas_scrape` desde que arrancó). Pasado el tope el respaldo se apaga
     *     para el resto de la corrida (las páginas quedan bloqueadas); la corrida sigue y no es un error.
     *   - `creditos_estimados_por_articulo`: lo que la previa suma como costo probable de scrapes por artículo
     *     (1,5 scrapes × 4 créditos = 6): es un promedio conservador, no un tope.
     */
    'medidas_masivas' => [
        'tope_catalogo'      => (int) env('MEDIDAS_TOPE_CATALOGO', 5000),
        'segundos_por_tramo' => (int) env('MEDIDAS_SEGUNDOS_POR_TRAMO', 50),
        'max_scrapes_por_articulo'        => (int) env('MEDIDAS_MAX_SCRAPES_POR_ARTICULO', 3),
        'max_creditos_por_scrape'         => (int) env('MEDIDAS_MAX_CREDITOS_POR_SCRAPE', 10),
        'max_creditos_por_corrida'        => (int) env('MEDIDAS_MAX_CREDITOS_POR_CORRIDA', 30000),
        'creditos_estimados_por_articulo' => (float) env('MEDIDAS_CREDITOS_ESTIMADOS_POR_ARTICULO', 6),
    ],

    /**
     * UPCitemdb (plan FREE, sin API key): lookup de producto por GTIN para el flujo de
     * descripciones inteligentes. Limite real: 100 requests/dia POR IP, compartidos por
     * TODOS los clientes de la plataforma. daily_cap deja margen antes de ese techo.
     */
    'upcitemdb' => [
        'enabled'   => filter_var(env('UPCITEMDB_ENABLED', true), FILTER_VALIDATE_BOOLEAN),
        'daily_cap' => (int) env('UPCITEMDB_DAILY_CAP', 90),
        'timeout'   => (int) env('UPCITEMDB_TIMEOUT', 8),
    ],

    /**
     * OAuth de Mercado Pago (grupo 170, prompt 598): credenciales de la APLICACIÓN de
     * ComercioCity dada de alta en Mercado Pago Developers (NO son credenciales del comercio;
     * las de cada comercio se guardan en su online_configuration tras el OAuth). Con este
     * client_id/client_secret la app pide autorización a la cuenta de Mercado Pago de cada
     * comercio y procesa pagos EN SU NOMBRE (no se usa application_fee/marketplace_fee).
     */
    'mercadopago' => [
        // client_id de la app de ComercioCity en Mercado Pago Developers.
        'app_id'             => env('MP_APP_ID'),
        // client_secret de la app de ComercioCity. Nunca debe loguearse ni exponerse en un response.
        'app_secret'         => env('MP_APP_SECRET'),
        // LEGACY: URL de ESTE backend a la que Mercado Pago redirigía tras autorizar (debía
        // coincidir exactamente con la registrada en la app de Mercado Pago Developers, o sea
        // una por cliente). Desde la misión mp-redireccion-central-admin (17/10/2026) solo se
        // usa como respaldo cuando `oauth_relay_url` viene vacía (desarrollo local).
        'oauth_redirect_uri' => env('MP_OAUTH_REDIRECT_URI'),
        // URL CENTRAL del admin a la que Mercado Pago redirige tras autorizar, para TODOS los
        // clientes: es la única que se registra en la app de Mercado Pago Developers. El admin
        // lee el host que viaja en el `state` y reenvía el callback al backend de este cliente.
        // Es la `redirect_uri` tanto de la autorización como del canje del code (Mercado Pago
        // exige que sean idénticas). El default está acá a propósito, para no tener que tocar
        // el `.env` de cada cliente; `MP_OAUTH_RELAY_URL=` vacío la apaga y vuelve a la legacy.
        'oauth_relay_url'    => env('MP_OAUTH_RELAY_URL', 'https://api-admin.comerciocity.com/api/mercadopago/callback'),
        // Pantalla de Integraciones del SPA de empresa a la que se vuelve luego del callback,
        // con ?mp=ok o ?mp=error agregado. Configurable porque empresa-api y empresa-spa pueden
        // vivir en dominios distintos según el cliente.
        //
        // Desde la misión de ABM -> Integraciones apunta a `/abm/integraciones/tienda-online`,
        // no más al viejo `/integraciones` del bloque de Configuración online. El segundo
        // segmento es obligatorio: el SPA rutea `/abm/:view?/:sub_view?` y sin él abre la solapa
        // "Sistema", donde el aviso de retorno del OAuth nunca corre. Ojo al desplegar: este
        // valor vive en el `.env` de cada cliente, así que actualizarlo es parte del deploy — si
        // queda el viejo, el comercio conecta bien y no se entera.
        'spa_redirect_url'   => env('MP_OAUTH_SPA_REDIRECT_URL'),
        // Mismo problema de cURL error 60 en WAMP/Windows que mercadolibre/google_custom_search:
        // sin CA bundle, verify=false salvo en producción.
        'guzzle_verify' => filter_var(
            env('MP_GUZZLE_VERIFY_SSL', env('APP_ENV') === 'production'),
            FILTER_VALIDATE_BOOLEAN
        ),
        'guzzle_ca_bundle' => env('MP_GUZZLE_CA_BUNDLE', ''),

        /*
         * Credenciales de Mercado Pago para conectar SOLAS una demo que no tiene ninguna cuenta
         * conectada todavía (misión mp-precio-servidor-y-credenciales-env, 16/9/2026). Van acá y
         * no se leen con env() directo en el código de aplicación: con config:cache activo (lo
         * normal en producción) env() fuera de config/ devuelve el default, y esta misma clase de
         * bug ya rompió DURACION_REPORTES en producción — ver el comentario de
         * 'embeddings_generacion_pausada' más arriba en este archivo, o
         * CompanyPerformanceController::check_tiempo_ultima_creada().
         *
         * 🔴 Esto es el RESPALDO (misión credenciales-demo-zipnova-mp, 14/10/2026): lo normal es
         * cargar las credenciales de prueba de las demos en el admin (Configuración →
         * Implementación), que las manda en el payload del demo-setup y le GANAN a estas
         * variables. Sin variable nueva: los nombres no se tocan.
         */
        'demo_access_token' => env('MERCADOPAGO_DEMO_ACCESS_TOKEN'),
        'demo_public_key'   => env('MERCADOPAGO_DEMO_PUBLIC_KEY'),
    ],

    /**
     * OAuth de Zippin (grupo 171, prompt 599): credenciales de la APLICACIÓN de ComercioCity
     * dada de alta en el programa de integradores de Zippin (NO son credenciales del comercio;
     * las de cada comercio se guardan en su online_configuration tras el OAuth). Con este
     * client_id/client_secret la app pide autorización a la cuenta Zipnova de cada comercio y
     * gestiona sus envíos EN SU NOMBRE.
     *
     * Las URLs de autorización/token/cuenta se dejan configurables (con valor por defecto) en
     * vez de hardcodeadas, porque el prompt pide verificarlas contra la doc oficial vigente de
     * Zippin (docs.zipnova.com) al implementar. Ajustar vía .env si difieren de la doc real.
     */
    'zippin' => [
        // client_id de la app de ComercioCity en Zippin.
        'client_id'          => env('ZIPPIN_CLIENT_ID'),
        // client_secret de la app de ComercioCity. Nunca debe loguearse ni exponerse en un response.
        'client_secret'      => env('ZIPPIN_CLIENT_SECRET'),
        // URL de este backend a la que Zippin redirige tras autorizar (debe coincidir
        // exactamente con la registrada en la app de Zippin).
        'oauth_redirect_uri' => env('ZIPPIN_OAUTH_REDIRECT_URI'),
        // Pantalla de autorización de Zippin que el comercio abre para conectar su cuenta.
        // Verificado contra docs.zipnova.com/envios/principios/autorizacion-con-oauth (22/7/2026):
        // el dominio real es zipnova.com.ar, no zippin.com.ar.
        'authorization_url'  => env('ZIPPIN_AUTHORIZATION_URL', 'https://api.zipnova.com.ar/oauth/authorize'),
        // Endpoint de canje/refresh de tokens de Zippin (sin el prefijo v2, ver prompt 599).
        'token_url'          => env('ZIPPIN_TOKEN_URL', 'https://api.zipnova.com.ar/oauth/token'),
        // Endpoint para obtener el account_id de la cuenta Zipnova recién conectada (no confirmado
        // en la doc oficial; fetch_account_id() del service prueba tanto account_id como id).
        'account_url'        => env('ZIPPIN_ACCOUNT_URL', 'https://api.zipnova.com.ar/v2/account'),
        // Permisos/scopes de Zippin separados por espacio, formato con punto según doc oficial.
        'oauth_scopes'       => env('ZIPPIN_OAUTH_SCOPES', 'shipments.create shipments.quote accounts.show'),
        // Pantalla de Integraciones del SPA de empresa a la que se vuelve luego del callback,
        // con ?zippin=ok o ?zippin=error agregado.
        'spa_redirect_url'   => env('ZIPPIN_OAUTH_SPA_REDIRECT_URL'),
        // Mismo problema de cURL error 60 en WAMP/Windows que mercadopago/mercadolibre: sin CA
        // bundle, verify=false salvo en producción.
        'guzzle_verify' => filter_var(
            env('ZIPPIN_GUZZLE_VERIFY_SSL', env('APP_ENV') === 'production'),
            FILTER_VALIDATE_BOOLEAN
        ),
        'guzzle_ca_bundle' => env('ZIPPIN_GUZZLE_CA_BUNDLE', ''),
    ],

    /**
     * Zipnova (ex Zippin), misión zipnova-envios (14/9/2026): el agregador de correos con el que
     * la tienda cotiza y despacha envíos.
     *
     * Acá NO hay credenciales: a diferencia del bloque `zippin` de arriba (OAuth con una app de
     * ComercioCity que nunca llegó a existir), cada comercio se conecta con SU API Token + API
     * Secret, que viven cifrados en `platform_connectors.access_token`. Lo único que se configura
     * a nivel instancia es cómo llegar a la API: el host (por si Zipnova lo cambia o para apuntar
     * a un stub en desarrollo), el timeout y la verificación SSL. `ZipnovaClient::base_url()` y
     * `ZipnovaClient::http_client_options()` son los únicos lectores.
     */
    'zipnova' => [
        // Host de la API v2. Los dominios `zippin` vencen el 1/4/2026; el vigente es zipnova.com.ar.
        'base_url'         => env('ZIPNOVA_BASE_URL', 'https://api.zipnova.com.ar/v2'),
        // Segundos máximos de espera por respuesta. Zipnova cotiza en ~1-3 s; 20 cubre un pico.
        'timeout'          => (int) env('ZIPNOVA_TIMEOUT', 20),
        // Reintento único ante 429 respetando Retry-After (máx. 5 s). En el ERP queda prendido:
        // opera de a un envío. En la tienda está apagado (endpoint público, IP compartida).
        'reintento_429'    => filter_var(env('ZIPNOVA_REINTENTO_429', true), FILTER_VALIDATE_BOOLEAN),
        // Verificación del certificado. Por defecto true (en el header viaja el token del
        // comercio: desactivarla no es opción en producción). En wamp el PHP no encuentra el
        // bundle solo: se le pasa por `guzzle_ca_bundle`, o cae al de `zippin` que ya está cargado.
        'guzzle_verify'    => filter_var(env('ZIPNOVA_GUZZLE_VERIFY_SSL', true), FILTER_VALIDATE_BOOLEAN),
        'guzzle_ca_bundle' => env('ZIPNOVA_GUZZLE_CA_BUNDLE', ''),

        /*
         * API Token + API Secret para conectar SOLA una demo (o una base local) que no tiene
         * ninguna cuenta de Zipnova conectada todavía (misión mp-zipnova-seed-local, 17/9/2026,
         * mismo patrón que 'demo_access_token'/'demo_public_key' del bloque 'mercadopago' de
         * arriba). Van acá y no se leen con env() directo en el código de aplicación: con
         * config:cache activo (lo normal en producción) env() fuera de config/ devuelve el
         * default — ver el comentario de 'demo_access_token' en el bloque 'mercadopago'.
         *
         * demo_account_id es opcional: sin él, el conector queda sin platform_user_id (mismo
         * criterio que un conector recién creado por OAuth antes de resolver la cuenta).
         *
         * 🔴 Esto es el RESPALDO (misión credenciales-demo-zipnova-mp, 14/10/2026): lo normal es
         * cargar las credenciales de prueba de las demos en el admin (Configuración →
         * Implementación), que las manda en el payload del demo-setup; con ellas la demo se conecta
         * por `ZipnovaConexionService::conectar()` (valida y deja el depósito de origen elegido) y
         * gana a estas variables. Sin variable nueva: los nombres no se tocan.
         */
        'demo_api_token'   => env('ZIPNOVA_DEMO_API_TOKEN'),
        'demo_api_secret'  => env('ZIPNOVA_DEMO_API_SECRET'),
        'demo_account_id'  => env('ZIPNOVA_DEMO_ACCOUNT_ID'),
    ],

    /**
     * Andreani directo, misión envios-andreani (25/11/2026): segunda opción de envío por correo de la tienda, al
     * lado de Zipnova. Sin credenciales a nivel instancia: cada comercio carga SU número de cliente y sus
     * contratos (`platform_connectors`). Lo único configurable es cómo llegar a la API pública de tarifas y
     * sucursales (`AndreaniClient`, único lector): host, timeout y verificación SSL.
     */
    'andreani' => [
        // Host de la API pública (tarifas v1, sucursales v2).
        'base_url'         => env('ANDREANI_BASE_URL', 'https://apis.andreani.com'),
        // Segundos máximos de espera. Un solo intento: si Andreani tarda no puede frenar nada de Zipnova.
        'timeout'          => (int) env('ANDREANI_TIMEOUT', 15),
        // Verificación del certificado (true salvo que el PHP local no encuentre el bundle).
        'guzzle_verify'    => filter_var(env('ANDREANI_GUZZLE_VERIFY_SSL', true), FILTER_VALIDATE_BOOLEAN),
        'guzzle_ca_bundle' => env('ANDREANI_GUZZLE_CA_BUNDLE', ''),
    ],

    /**
     * Credenciales de AFIP SDK (app.afipsdk.com), usadas por AfipSdk::__construct() para pedir
     * el token de autorizacion (TA) via WebService. Antes estaban escritas literalmente en
     * AfipSdk.php (grupo 220, prompt 02); el repositorio es publico, asi que ahora se leen del
     * .env del servidor. Prohibido volver a escribir el valor real como default aca.
     */
    'afip_sdk' => [
        // Access token de la cuenta de app.afipsdk.com. Obtenido de https://app.afipsdk.com
        'access_token' => env('AFIP_SDK_ACCESS_TOKEN', ''),
        // CUIT asociado a esa cuenta de AFIP SDK.
        'cuit'         => env('AFIP_SDK_CUIT', ''),
    ],

    /**
     * Tokens de Mercado Libre usados solo por los seeders de desarrollo
     * (MeliPlatformConnectorSeeder / MercadoLibreTokenSeeder) para crear un PlatformConnector de
     * ejemplo ya conectado. Son tokens de una cuenta real de Mercado Libre: nunca deben quedar
     * hardcodeados en el repositorio publico (grupo 220, prompt 02).
     */
    'mercado_libre' => [
        // Access token de la cuenta de Mercado Libre usada para sembrar el conector de ejemplo.
        'access_token'  => env('MERCADO_LIBRE_SEED_ACCESS_TOKEN', ''),
        // Refresh token de esa misma cuenta.
        'refresh_token' => env('MERCADO_LIBRE_SEED_REFRESH_TOKEN', ''),
    ],

    /**
     * Access token de una cuenta de prueba de Mercado Pago, usado solo por PaymentMethodSeeder
     * para sembrar el medio de pago de ejemplo. Credencial de entorno, no configuracion de
     * negocio (grupo 220, prompt 02).
     */
    'mercado_pago' => [
        'token' => env('MERCADO_PAGO_SEED_ACCESS_TOKEN', ''),
    ],

    /**
     * API key de fallback global de Google Custom Search: se usa cuando un User no tiene su
     * propia google_custom_search_api_key configurada (GoogleController,
     * ArticleDescriptionAiController, UserSeeder, set_datos_for_demo). Antes estaba hardcodeada
     * en varios archivos; el repositorio es publico, asi que ahora se lee del .env del servidor
     * (grupo 220, prompt 02).
     */
    'google_search' => [
        'api_key' => env('GOOGLE_SEARCH_API_KEY', ''),
    ],

    /**
     * Token de GitHub usado por GitHubErrorReporterService para subir reportes automáticos de
     * error al repo claude-comerciocity/errores/ (grupo 253, prompt 01). Antes se leía con
     * env() directo dentro del servicio: con config:cache corrido en producción eso devuelve
     * null y el reporter se apaga entero, sin avisar. Ahora se lee siempre de config().
     */
    'github_error_reporter' => [
        'token' => env('GITHUB_ERROR_REPORTER_TOKEN'),
    ],

    /**
     * Cotizaciones del dólar (misión cotizacion-dolar). Endpoint público de dolarapi.com, sin
     * credenciales: devuelve las siete casas del día en un array de objetos.
     * CotizacionDolarService se queda con tres — oficial, blue y bolsa (que es el MEP; la casa
     * 'mep' NO existe en esa API).
     *
     * Va en config y no leído con env() adentro del servicio por el mismo motivo que
     * github_error_reporter de acá arriba: con `config:cache` corrido en producción, un env()
     * dentro del código devuelve null y el servicio se apaga sin avisar.
     */
    'dolar_api' => [
        'url' => env('DOLAR_API_URL', 'https://dolarapi.com/v1/dolares'),
    ],

    /**
     * El mostrador del módulo IA visto desde afuera (misión asistente-por-whatsapp, 16/9/2026).
     *
     * `spa_url` es la URL del SISTEMA de este cliente —lo que el dueño abre en el navegador,
     * https://<cliente>.comerciocity.com—, y se usa para armar el link con el que el informe de la
     * mañana se abre desde el teléfono (MostradorAccesoHelper).
     *
     * 🔴 NO tiene repliegue a `app.url` a propósito. `app.url` es la URL de la API
     * (api-<cliente>.comerciocity.com): un link armado con eso da 404 en el teléfono del dueño, y
     * el error aparece recién cuando 40 dueños tocan el link a las 8:30 de la mañana. Es la clase
     * "la URL que un sistema le entrega a otro, armada con APP_URL" de APRENDER_NO_PARCHEAR.md
     * (9/9/2026). Sin esta variable cargada, el informe se manda SIN link y queda registrado en el
     * log: fallar visible antes que mandar un link roto.
     *
     * Va en config y no leído con env() adentro del código por el mismo motivo que
     * github_error_reporter: con `config:cache` corrido en producción, un env() devuelve null.
     */
    'mostrador' => [
        'spa_url' => env('SPA_URL'),
    ],

    /**
     * El centro de recursos (misión centro-de-recursos-clientes, 13/10/2026): la página con los
     * videos, a la que el menú "Centro de recursos" entra con un pase de un solo uso
     * (CentroRecursosController).
     *
     * 🔴 El default va ESCRITO ACÁ y no es un descuido: el `.env` de los clientes no trae esta
     * variable y nadie la va a agregar. La variable existe solo para poder apuntar a otra página en
     * desarrollo. El `?:` cubre también el caso `CENTRO_RECURSOS_URL=` en blanco.
     */
    'centro_recursos' => [
        'url' => env('CENTRO_RECURSOS_URL') ?: 'https://recursos.comerciocity.com',
    ],

    /**
     * Conexión de la cuenta de Meta del comercio (Facebook, Instagram y anuncios), misión
     * meta-conexion-clientes (10/12/2026).
     *
     * 🔴 Esta empresa NO conoce el app_id, el config_id ni el secret de la app de Meta: el diálogo lo arma
     * y el code lo canjea el admin (api-admin), que entrega el token con un ticket de un solo uso. Acá sólo
     * viven el interruptor, a dónde mandar al dueño, la versión de Graph y el timeout.
     *
     * - `disponible` (META_CONEXION_DISPONIBLE): APAGADO por defecto hasta que Meta apruebe la app (en modo
     *   desarrollo sólo conectan los que tienen un rol en la app). Apagado: la solapa dice "Disponible muy
     *   pronto", el connect responde 409 y el agente no ofrece las herramientas.
     * - `relay_url` (META_OAUTH_RELAY_URL): base de los pasos del admin (`<relay>/conectar?state=...`).
     * - `admin_url` (META_ADMIN_URL): origen del admin al que sale el canje del ticket (`/api/inbound/meta/canje`).
     * - `graph_version` (META_GRAPH_VERSION): versión fija de Graph (cambiarla es sólo .env).
     * - `timeout` : segundos de espera de cada pedido a Graph.
     */
    'meta' => [
        'disponible'    => filter_var(env('META_CONEXION_DISPONIBLE', false), FILTER_VALIDATE_BOOLEAN),
        'relay_url'     => env('META_OAUTH_RELAY_URL') ?: 'https://api-admin.comerciocity.com/api/meta',
        'admin_url'     => env('META_ADMIN_URL') ?: 'https://api-admin.comerciocity.com',
        'graph_version' => env('META_GRAPH_VERSION') ?: 'v24.0',
        'timeout'       => 20,
        // Espera a que Instagram procese la imagen del contenedor antes de publicarlo: consultas y pausa entre ellas.
        'contenedor_intentos'  => 5,
        'contenedor_espera_ms' => 2000,
        /*
         * Misión meta-campanas-agente (14/12/2026): el agente crea campañas EN PAUSA, públicos, videos y anuncios, y
         * activa sólo con la confirmación del dueño. `anuncios_disponibles` (META_ANUNCIOS_DISPONIBLE) nace APAGADO
         * hasta que Meta apruebe `ads_management`: apagado, el agente tiene las 4 herramientas de antes y el cliente
         * de Graph rechaza toda ruta de anuncios. `video_espera_segundos` y `video_lecturas_maximas` son la pausa y
         * el tope de lecturas mientras Meta procesa un video subido.
         */
        'anuncios_disponibles'    => filter_var(env('META_ANUNCIOS_DISPONIBLE', false), FILTER_VALIDATE_BOOLEAN),
        'video_espera_segundos'   => 5,
        'video_lecturas_maximas'  => 18,
    ],

];
