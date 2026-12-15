<?php

namespace App\Http\Controllers\Helpers\asistente_ia;

use App\Http\Controllers\Helpers\CatalogoDeDatosIaHelper;
use App\Http\Controllers\Helpers\ConsultasSistemaIaHelper;
use App\Services\Mostrador\RecolectorBase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * EL CATÁLOGO DE LO QUE EL ASISTENTE PUEDE LEER, DERIVADO DEL ESQUEMA DE LA BASE.
 *
 * Misión asistente-omnisciente (21/9/2026). Hasta esta misión `consultar_datos` sabía leer
 * diecisiete entidades escritas a mano en CatalogoDeDatosIaHelper::ENTIDADES, y todo lo demás
 * —los renglones de una compra, los movimientos de caja, las cuotas de un plan de pago, los
 * cheques endosados— era "no tengo acceso a eso". Lucas pidió lectura sin límites: esto arma la
 * declaración de CADA tabla de la base que tiene columna `user_id` leyendo `information_schema`,
 * y deja las diecisiete de siempre como OVERRIDES (descripción, etiquetas y relaciones curadas
 * mandan sobre lo derivado; lo derivado aporta los campos que nadie declaró).
 *
 * Cuatro listas negras explícitas, cada una con su motivo escrito al lado:
 *
 *   1. TABLAS_EXCLUIDAS: tablas con `user_id` que no describen nada del negocio que un dueño
 *      quiera leer (estado interno del asistente, tokens, credenciales, sesiones, colas,
 *      sincronizaciones, staging de importación, preferencias de pantalla, snapshots internos).
 *   2. COLUMNAS_SENSIBLES: un regex sobre el nombre de la columna. Se aplica a TODAS las tablas,
 *      curadas incluidas: `buyers.password`, `payment_methods.access_token` y
 *      `articles.embedding` no salen por acá aunque la tabla sí.
 *   3. `user_id` nunca es un campo: es el scope, no un dato.
 *   4. COLUMNAS_EXCLUIDAS_POR_TABLA: una columna concreta de una tabla concreta, para no ablandar
 *      el regex de la 2.
 *
 * 🔴 Y DOS GUARDAS QUE NO SON LISTAS, porque las listas solo frenan lo que alguien ya vio. El
 * catálogo se deriva del esquema REAL de cada cliente, que puede tener tablas que la base de
 * testing no tiene; estas dos miran la ESTRUCTURA y frenan igual lo que ninguna lista nombra
 * (misión catalogo-ia-tablas-sin-id, 29/9/2026):
 *
 *   - Una tabla sin columna `id` no se declara —ni derivada, ni curada, ni hija—, y una relación
 *     DERIVADA (por la convención `x_id → xs` o por RELACIONES_POR_CONVENCION) no apunta a una
 *     tabla sin `id`: el motor cuenta, proyecta, ordena, pagina y resuelve etiquetas por `id`. Ver
 *     tabla_legible().
 *   - Una columna que se lee del esquema nunca es un campo si su tipo vuelve como bytes (binario,
 *     espacial, VECTOR), se llame como se llame: rompe el `json_encode` del tool_result y el
 *     modelo lee "no hay registros". Ver TIPOS_BINARIOS.
 *
 * ⚠️ LO ESCRITO A MANO NO PASA POR ESTAS GUARDAS: las relaciones curadas de
 * CatalogoDeDatosIaHelper::ENTIDADES y de CURADAS_ADICIONALES (entran por aplicar_override()), los
 * campos curados, los `campos_del_padre` de una hija y la tabla padre de una hija. Todo eso apunta
 * a tablas núcleo (clientes, proveedores, ventas, cajas) y lo sostienen, sobre la base de testing,
 * el invariante del test 59 (toda entidad y toda relación apuntan a una tabla con `id`, ningún
 * campo es binario) y el test 30 (el padre de cada hija existe y tiene su columna de join).
 *
 * Las entidades HIJAS (renglón de venta, de compra, de presupuesto, de nota de crédito, de pedido,
 * movimiento de caja y empleado) no tienen `user_id` propio: se scopean por su padre
 * (`padre.user_id = dueño`) y exponen algunos campos del padre con nombre propio y columna SQL
 * calificada (`fecha_venta` = `sales.created_at`). Están declaradas a mano porque el join no se
 * deriva de nada.
 *
 * 🔴 LOS CAMPOS CALCULADOS: `importe`, y por qué existen.
 *
 * Un renglón guarda `amount` y `cost` (o `price`) por separado, y los dos son POR UNIDAD. La plata
 * del renglón no es ninguna columna: es la multiplicación. Como `resumir_datos` solo sabía sumar
 * columnas declaradas, la única columna de plata de un renglón de compra era el costo unitario, y
 * "¿cuánto le gasté a este proveedor?" se contestaba con `SUM(cost)` — un número chico, creíble y
 * falso. Medido el 21/9/2026 contra una conversación real: el asistente contestó $8.130 donde la
 * verdad era $257.596,80.
 *
 * Un campo calculado se declara en `campos_calculados` con su `expresion` SQL y viaja como un campo
 * `number` normal, con la marca `calculado`. A partir de ahí `consultar_datos` lo proyecta, lo
 * filtra y lo ordena, y `resumir_datos` lo suma, lo promedia y lo rankea, sin que el modelo tenga
 * que multiplicar nada. El filtro repite la expresión en el WHERE (no va a HAVING): así sigue
 * valiendo el mismo `count()` y la misma paginación que cualquier otro campo.
 *
 * ⚠️ LA EXPRESIÓN SALE SIEMPRE DE ACÁ, de esta constante, nunca del input del modelo. Lo que el
 * modelo manda es el NOMBRE del campo, que se busca en la declaración; si no está, corta con error.
 *
 * ⚠️ Y NO SE PUEDE ESCRIBIR: `CatalogoDeEscrituraIaHelper` arma sus campos recorriendo las columnas
 * reales de `information_schema`, así que un campo calculado —que no es una columna— no entra ni
 * por alta ni por edición. El test 40 lo verifica sobre las cinco entidades.
 *
 * 🔴 EL DESCUENTO NO SE INVENTÓ ACÁ. Cada expresión sigue la cuenta que ya hace el sistema para esa
 * tabla, citada en el bloque de cada entidad. El descuento de renglón es un PORCENTAJE que se
 * aplica sobre el bruto (`total -= total * discount / 100`), no está aplicado al precio guardado.
 * Los descuentos y recargos del ENCABEZADO (la lista de Descuentos, los Recargos, `sales.descuento`
 * y los del método de pago) no se prorratean al renglón, ni acá ni en `ResumenDeVentasIaHelper`: la
 * suma de los renglones puede no dar el total del comprobante, y las descripciones lo dicen.
 *
 * 🔴 SE CACHEA POR VERSIÓN DEL ESQUEMA. Derivar pega a `information_schema` (una consulta grande)
 * y la clave del caché lleva el nombre de la base y `count(*)` + `max(id)` de `migrations`: una
 * migración nueva invalida sola, y dos bases distintas (dos slots, dos clientes) no se pisan.
 * Además queda en una propiedad estática por proceso, para que el loop del asistente no vuelva al
 * caché en cada tool call. `olvidar()` limpia las dos capas (los tests lo necesitan).
 *
 * ⚠️ Los nombres de tabla y de columna que se interpolan en SQL más adelante (CatalogoDeDatosIaHelper
 * y ResumenDeDatosIaHelper) salen SIEMPRE de acá, o sea de `information_schema` o de una constante
 * de este archivo: nunca de lo que mandó el modelo. Lo que manda el modelo se busca en esta
 * declaración y, si no está, corta con error.
 */
class EsquemaDeDatosIaHelper
{
    /** Cuánto vive la derivación en el caché compartido (un día; una migración la invalida antes). */
    const TTL_SEGUNDOS = 86400;

    /**
     * Tope de columnas que viajan por defecto en una entidad derivada sin override. Las que
     * quedan afuera se informan en `campos_omitidos` y se piden con `campos`. Una tabla como
     * `envios` (34 columnas) o `buyers` mandaría filas de 2 KB cada una sin este tope.
     */
    const TOPE_COLUMNAS_POR_DEFECTO = 30;

    /**
     * Columnas que no salen nunca, por nombre. Se aplica a todas las tablas, curadas incluidas.
     *
     * `verification` no estaba en la lista original del plan: `buyers.verification_code` es el
     * código con el que un comprador valida su cuenta y no matcheaba con nada de lo demás.
     */
    const COLUMNAS_SENSIBLES = '/pass|token|secret|api_key|clave|embedding|cert|private|credential|_key$|^key$|hash|cookie|session|access_|refresh|bypass|verification/i';

    /**
     * LA CUARTA LISTA NEGRA: columna => por qué no sale, pero SOLO en esa tabla.
     *
     * Existe para no ablandar `COLUMNAS_SENSIBLES`, que se aplica a las ciento y pico de tablas:
     * hacer que atrape `_client_id` o `username` allá afuera se llevaría puestas decenas de
     * columnas legítimas. Cuando una tabla concreta tiene una columna concreta que no matchea el
     * regex y aun así no tiene que salir, se nombra acá.
     *
     * `online_configurations` (revisada columna por columna el 21/9/2026 contra
     * `information_schema`, 77 columnas): el regex ya atrapa TODOS los secretos de verdad —
     * `mail_password` (pass), `google_client_secret` (secret), `mp_access_token` y
     * `zippin_access_token` (access_), `mp_refresh_token` y `zippin_refresh_token` (token/refresh),
     * `mp_public_key` (_key$) y los tres `*_token_expires_at` (token)—. Lo que se le escapa son
     * las cuatro de abajo: ninguna es un secreto, pero son la otra mitad de un par de credenciales
     * o el identificador de una cuenta de un tercero, y ninguna le contesta nada a un comerciante.
     * Desde el 14/10/2026 también salen `usar_cupones` y `google_login_enabled`, por otro motivo
     * (ver su comentario).
     *
     * @var array<string, array<string, string>>
     */
    const COLUMNAS_EXCLUIDAS_POR_TABLA = [
        'online_configurations' => [
            'mail_username'     => 'usuario del SMTP: es la otra mitad de mail_password, que ya no sale',
            'google_client_id'  => 'mitad publica de la credencial de Google, no le contesta nada a un comerciante',
            'mp_user_id'        => 'identificador de la cuenta de Mercado Pago, no es un dato del negocio',
            'zippin_account_id' => 'identificador de la cuenta de Zipnova, no es un dato del negocio',
            /*
             * No son credenciales: son dos funciones que la tienda dejó de ofrecer (misión
             * tiendas-demo-y-limpieza-tienda, 14/10/2026, pedido de Lucas). Las columnas quedan
             * porque una tienda vieja todavía las lee, pero el sistema ya no las muestra ni deja
             * cambiarlas: contestarlas le haría creer al dueño que es algo que se configura.
             */
            'usar_cupones'         => 'la tienda ya no ofrece cupones y el sistema no lo deja configurar',
            'google_login_enabled' => 'la tienda ya no ofrece el ingreso con Google y el sistema no lo deja configurar',
        ],
        'afip_tickets' => [
            /*
             * Estas no se filtran por sensibles sino por TAMAÑO: son el XML crudo que va y viene
             * con ARCA y los detalles serializados. Una sola fila puede pesar más que la página
             * entera de veinte registros. Igual quedan afuera por `solo_campos`; están acá para que
             * no entren si alguien alguna vez saca esa lista.
             */
            'request'                        => 'XML crudo del pedido a ARCA: enorme y sin valor para el dueño',
            'response'                       => 'XML crudo de la respuesta de ARCA: enorme y sin valor para el dueño',
            'iva_detalle_enviado_json'       => 'detalle de IVA serializado (longtext)',
            'importe_personalizado_ivas_json' => 'importes personalizados serializados (longtext)',
        ],
    ];

    /**
     * 🔴 LOS TIPOS DE COLUMNA QUE NUNCA SON UN CAMPO, se llame como se llame la columna: los que por
     * PDO vuelven como BYTES y no como texto. Van como los reporta `information_schema.DATA_TYPE`.
     *
     *   - Los binarios: BINARY, VARBINARY y los BLOB.
     *   - Los espaciales: vuelven como el WKB de la geometría (con el SRID adelante, que es como
     *     MySQL los guarda). `geomcollection` es como lo reporta MySQL 8; `geometrycollection`,
     *     como lo reportan las versiones viejas.
     *   - `vector` (MySQL 9): vuelve como los float32 empaquetados.
     *
     * Esos bytes no son texto UTF-8, y el tool_result viaja por `json_encode`: con un solo valor así
     * en la página devuelve false, y AsistenteIaService::contenido_de_tool_result() lo reemplaza por
     * `'[]'`. El modelo lee "no hay registros" y lo contesta tranquilo: una falla muda con cara de
     * respuesta. Lo mismo al agrupar por esa columna en resumir_datos. Y adentro no hay nada que un
     * comerciante quiera leer: son vectores, imágenes, archivos serializados o geometrías crudas.
     *
     * El caso que la trajo (29/9/2026): `article_compact_embeddings.vector` (4.3.0), el vector
     * compacto de la búsqueda semántica del agente de WhatsApp, un BLOB de 2048 bytes por artículo.
     * No llegó a viajar porque la tabla tampoco tenía `id` (ver tabla_legible()); con un `id`, habría
     * ido en la proyección por defecto. Los espaciales y `vector` no tienen caso todavía —ninguna
     * migración crea una columna así (medido el 29/9/2026)—: están porque rompen exactamente igual
     * que un BLOB, y el esquema de un cliente puede tener lo que las migraciones no crean.
     *
     * Va por TIPO y no por nombre a propósito: COLUMNAS_SENSIBLES mira nombres, y `vector` no cae en
     * ninguno. Se chequea en columna_visible(), que es la puerta por la que pasa toda columna antes
     * de volverse un campo derivado.
     *
     * @var array<int, string>
     */
    const TIPOS_BINARIOS = [
        // Binarios.
        'binary', 'varbinary', 'tinyblob', 'blob', 'mediumblob', 'longblob',
        // Espaciales (WKB).
        'geometry', 'point', 'linestring', 'polygon', 'multipoint', 'multilinestring', 'multipolygon',
        'geomcollection', 'geometrycollection',
        // VECTOR de MySQL 9 (float32 empaquetados).
        'vector',
    ];

    /**
     * LA LISTA NEGRA DE TABLAS: tabla => por qué no es un dato del negocio.
     *
     * Revisadas una por una contra `SELECT DISTINCT table_name FROM information_schema.columns
     * WHERE column_name = 'user_id'` (182 tablas el 21/9/2026). Las dudosas se decidieron mirando
     * qué tienen y qué pantalla las muestra; la decisión está en el motivo.
     *
     * ⚠️ Una tabla con `user_id` y SIN `id` ya no entra aunque no esté acá (ver tabla_legible()),
     * pero igual se nombra con su motivo, y no es redundante: la guarda protege producción, y la
     * entrada deja escrita la decisión. El test 59 exige que toda tabla así de la base esté en
     * esta lista, así que una migración nueva que cree otra obliga a decidir qué es.
     *
     * @var array<string, string>
     */
    const TABLAS_EXCLUIDAS = [
        // Estado interno del asistente y del mostrador.
        'ai_conversations'                   => 'conversaciones del propio asistente: leerlas desde el chat es un bucle sin valor',
        'ai_message_actions'                 => 'tarjetas del asistente (estado interno)',
        'ai_message_imagenes'                => 'rutas de archivo de las fotos que mando la persona (interno)',
        'ai_token_usages'                    => 'consumo de tokens (interno)',
        'mostrador_accesos'                  => 'tokens de acceso a los informes del mostrador',
        'mostrador_memorias'                 => 'memoria interna del mostrador',
        'whatsapp_agent_corrections'         => 'aprendizajes del agente de WhatsApp (interno)',
        'whatsapp_agent_rules'               => 'aprendizajes del agente de WhatsApp (interno)',
        'whatsapp_agent_rule_events'         => 'aprendizajes del agente de WhatsApp (interno)',
        'agente_contexto_archivos'           => 'la memoria del negocio: el asistente la lee con leer_contexto, no por la consulta genérica',
        'agente_contexto_revisiones'         => 'historial de la memoria del negocio (interno)',
        'agente_consolidacion_estados'       => 'cursor del repaso nocturno de la memoria del negocio (interno); su clave es user_id, no tiene id',
        'ia_imagen_pedidos'                  => 'pedidos de imágenes de la app (estado interno)',
        'mostrador_reportes'                 => 'informes generados (el asistente ya los tiene como contexto cuando corresponde)',
        'embedding_runs'                     => 'corridas de embeddings (interno)',
        'article_compact_embeddings'         => 'vectores binarios de la busqueda semantica del agente de WhatsApp (interno); su clave es article_id, no tiene id',
        // Tokens, credenciales, sesiones y estados de OAuth.
        'demo_ingreso_tokens'                => 'tokens de ingreso a la demo',
        'mercado_libre_tokens'               => 'credenciales de Mercado Libre',
        'oauth_states'                       => 'estados de OAuth',
        'zippin_oauth_states'                => 'estados de OAuth de Zippin',
        'platform_connectors'                => 'credenciales de plataformas conectadas',
        'meta_conversiones_credenciales'     => 'token y codigo de pruebas de la API de conversiones de Meta (secretos)',
        'version_session_transfers'          => 'tokens de traspaso de sesion entre versiones',
        'centro_recursos_pases'              => 'pases de un solo uso al centro de recursos',
        'data_api_keys'                      => 'claves de acceso a datos para tableros externos (hash y prefijo): nunca se consulta desde el chat',
        'data_api_requests'                  => 'registro de uso de las claves de la API de datos (IP y volumen por clave)',
        'print_agents'                       => 'tokens de vinculacion de las impresoras',
        'print_jobs'                         => 'cola de impresion (payload en base64)',
        'whatsapp_bot_configs'               => 'credenciales de Kapso y configuracion del bot',
        // Colas, corridas, sincronizaciones y staging de importacion.
        'background_processes'               => 'registro de procesos en segundo plano (misma familia que las corridas de abajo; el sistema avisa cuando terminan)',
        'excel_analysis_runs'                => 'corridas del analisis de Excel con IA',
        'price_update_runs'                  => 'corridas de actualizacion de precios',
        'import_histories'                   => 'historial tecnico de importaciones (trazas de error, chunks)',
        'import_statuses'                    => 'estado de una importacion en curso',
        'export_histories'                   => 'historial tecnico de exportaciones',
        'articles_pre_imports'               => 'staging de importacion de articulos',
        'article_pre_import_ranges'          => 'staging de importacion (rangos de color)',
        'article_image_search_attempts'      => 'intentos de busqueda de imagenes (interno)',
        'category_proposal_runs'             => 'staging de la categorizacion con IA: corridas de la skill (interno)',
        'category_proposals'                 => 'staging de la categorizacion con IA: sistemas de categorias propuestos (interno)',
        'category_proposal_nodes'            => 'staging de la categorizacion con IA: arbol de cada sistema propuesto (interno)',
        'category_proposal_items'            => 'staging de la categorizacion con IA: a que categoria cae cada articulo en cada sistema (interno)',
        'article_description_proposals'      => 'staging de las descripciones automaticas: las que la IA no pudo confirmar, antes de que una persona las apruebe (interno)',
        'sync_from_meli_articles'            => 'sincronizacion con Mercado Libre',
        'sync_from_meli_orders'              => 'sincronizacion con Mercado Libre',
        'sync_to_meli_articles'              => 'sincronizacion con Mercado Libre',
        'sync_to_t_n_articles'               => 'sincronizacion con Tienda Nube',
        'synced_version_notification_reads'  => 'lecturas de avisos de version (interno)',
        'provider_order_scans'               => 'procesamiento de fotos de facturas (interno, resultado en JSON)',
        'provider_order_scan_images'         => 'rutas de archivo de las fotos de facturas (interno)',
        'errors'                             => 'errores de la aplicacion',
        'geocoder_counters'                  => 'contador interno de geocodificacion',
        'mantenimientos'                     => 'bitacora de los comandos de mantenimiento del cron (chequeo de saldos), no la carga nadie',
        'user_payments'                      => 'pagos del abono a ComercioCity: es la facturacion de la plataforma, no un dato del negocio',
        // Preferencias de pantalla y permisos.
        'column_positions'                   => 'posiciones de columnas para importar (preferencia de pantalla)',
        'table_column_preferences'           => 'columnas visibles de cada listado (preferencia de pantalla)',
        'vender_keyboard_shortcuts'          => 'atajos de teclado de Vender (preferencia de pantalla)',
        'user_configurations'                => 'preferencias de la cuenta (anchos de panel, flags de pantalla)',
        'filter_histories'                   => 'historial de filtros usados (preferencia de pantalla)',
        'etiqueta_medidas'                   => 'medidas de impresion de etiquetas: se siembran solas al crear la cuenta, no las carga nadie',
        'permission_beta_user'               => 'permisos (pivot sin contenido)',
        'permission_empresa_user'            => 'permisos (pivot sin contenido)',
        'permission_user'                    => 'permisos (pivot sin contenido)',
        'extencion_empresa_user'             => 'extensiones habilitadas (pivot sin contenido)',
        'extencion_user'                     => 'extensiones habilitadas (pivot sin contenido)',
        'task_user'                          => 'asignacion de tareas internas (pivot sin contenido)',
        'user_workday'                       => 'dias de trabajo de empleados (pivot sin contenido)',
        'caja_user'                          => 'que cajas ve cada empleado (pivot sin contenido)',
        'caja_treasury_user'                 => 'que cajas de tesoreria ve cada empleado (pivot sin contenido)',
        'afip_selected_payment_methods'      => 'metodos de pago marcados para facturar (pivot sin contenido)',
        // Snapshots internos: son fotos de un momento, no el dato vivo. El numero vivo sale de
        // consultar_resumen_de_ventas y consultar_reporte_contable.
        'company_performances'               => 'snapshot del reporte de Rendimiento (existe solo si alguien lo abrio ese dia y es de ese momento)',
        'company_performance_user'           => 'snapshot de Rendimiento por vendedor',
        'company_performance_user_payment_method' => 'snapshot de Rendimiento por metodo de pago',
        'article_performances'               => 'snapshot de Rendimiento por articulo',
        'inventory_performances'             => 'snapshot de la valuacion del inventario',
        'credit_account_snapshots'           => 'snapshot diario de saldos de cuentas (para graficos)',
        'debt_snapshots'                     => 'snapshot diario de deuda (para graficos)',
        'buyer_tracking_daily'               => 'agregado diario del tracking de la tienda (lo lee consultar_actividad_de_un_cliente)',
        'buyer_tracking_events'              => 'eventos crudos del tracking de la tienda (lo lee consultar_actividad_de_un_cliente)',
        'sale_modifications'                 => 'auditoria de ediciones de venta: dos fotos JSON de la venta entera por fila',
    ];

    /**
     * Etiquetas para los nombres de columna más comunes. Lo que no está acá sale con los guiones
     * bajos pasados a espacios.
     *
     * @var array<string, string>
     */
    const ETIQUETAS = [
        'name'            => 'nombre',
        'nombre'          => 'nombre',
        'amount'          => 'cantidad',
        'price'           => 'precio',
        'final_price'     => 'precio final',
        'cost'            => 'costo',
        'total'           => 'total',
        'sub_total'       => 'subtotal',
        'created_at'      => 'fecha de alta',
        'updated_at'      => 'fecha de ultima modificacion',
        'deleted_at'      => 'fecha de borrado',
        'observations'    => 'observaciones',
        'observaciones'   => 'observaciones',
        'description'     => 'descripcion',
        'descripcion'     => 'descripcion',
        'notes'           => 'notas',
        'notas'           => 'notas',
        'phone'           => 'telefono',
        'email'           => 'email',
        'address'         => 'domicilio',
        'street'          => 'calle',
        'num'             => 'numero',
        'numero'          => 'numero',
        'status'          => 'estado',
        'estado'          => 'estado',
        'stock'           => 'stock',
        'stock_min'       => 'stock minimo',
        'percentage'      => 'porcentaje',
        'discount'        => 'descuento',
        'surchage'        => 'recargo',
        'saldo'           => 'saldo',
        'debe'            => 'debe',
        'haber'           => 'haber',
        'detalle'         => 'detalle',
        'cuit'            => 'CUIT',
        'razon_social'    => 'razon social',
        'bar_code'        => 'codigo de barras',
        'provider_code'   => 'codigo del proveedor',
        'moneda_id'       => 'moneda',
        'iva_id'          => 'alicuota de IVA',
        'client_id'       => 'cliente',
        'provider_id'     => 'proveedor',
        'article_id'      => 'articulo',
        'category_id'     => 'rubro',
        'sub_category_id' => 'sub rubro',
        'brand_id'        => 'marca',
        'employee_id'     => 'empleado',
        'seller_id'       => 'vendedor',
        'address_id'      => 'sucursal',
        'caja_id'         => 'caja',
        'buyer_id'        => 'comprador de la tienda',
        'sale_id'         => 'venta',
        'budget_id'       => 'presupuesto',
        'order_id'        => 'pedido de la tienda',
        'provider_order_id' => 'compra a proveedor',
        'expense_concept_id' => 'concepto de gasto',
        'price_type_id'   => 'lista de precios',
        'current_acount_payment_method_id' => 'metodo de pago',
        'fecha_entrega'   => 'fecha de entrega',
        'fecha_pago'      => 'fecha de pago',
        'fecha_emision'   => 'fecha de emision',
        'terminada'       => 'terminada',
        'online'          => 'publicado en la tienda',
    ];

    /**
     * Relaciones que la convención `x_id → xs.name` no resuelve sola, por nombre de columna.
     *
     *   - `employee_id`, `owner_id` y los "por quién" apuntan a `users.name`.
     *   - `address_id` y sus variantes a `addresses.street`: las sucursales no tienen `name`.
     *   - `iva_id` a `ivas.percentage`: la tabla no tiene `name` (el plan pedía `ivas.name` si existe).
     *   - `moneda_id` NO va contra la tabla `monedas` (puede estar vacía en una base vieja): son
     *     etiquetas fijas, ver ETIQUETAS_DE_MONEDA.
     *
     * @var array<string, array<string, string>>
     */
    const RELACIONES_POR_CONVENCION = [
        'employee_id'              => ['tabla' => 'users',              'campo' => 'name'],
        'owner_id'                 => ['tabla' => 'users',              'campo' => 'name'],
        'auth_user_id'             => ['tabla' => 'users',              'campo' => 'name'],
        'from_user_id'             => ['tabla' => 'users',              'campo' => 'name'],
        'cobrado_por_id'           => ['tabla' => 'users',              'campo' => 'name'],
        'rechazado_por_id'         => ['tabla' => 'users',              'campo' => 'name'],
        'address_id'               => ['tabla' => 'addresses',          'campo' => 'street'],
        'from_address_id'          => ['tabla' => 'addresses',          'campo' => 'street'],
        'to_address_id'            => ['tabla' => 'addresses',          'campo' => 'street'],
        'from_caja_id'             => ['tabla' => 'cajas',              'campo' => 'name'],
        'to_caja_id'               => ['tabla' => 'cajas',              'campo' => 'name'],
        'iva_id'                   => ['tabla' => 'ivas',               'campo' => 'percentage'],
        'endosado_a_provider_id'   => ['tabla' => 'providers',          'campo' => 'name'],
        'endosado_desde_client_id' => ['tabla' => 'clients',            'campo' => 'name'],
        'comercio_city_client_id'  => ['tabla' => 'clients',            'campo' => 'name'],
        'sistema_de_puntos_id'     => ['tabla' => 'sistemas_de_puntos', 'campo' => 'nombre'],
        'price_type_personalizado_id' => ['tabla' => 'price_types',     'campo' => 'name'],
    ];

    /**
     * Etiquetas fijas de `moneda_id`. El criterio es el de RecolectorBase::MONEDAS_PESOS: 0, 1 y
     * null son pesos; solo 2 es dólares.
     *
     * @var array<int, string>
     */
    const ETIQUETAS_DE_MONEDA = [0 => 'pesos', 1 => 'pesos', 2 => 'dolares'];

    /**
     * Módulo de cada tabla, para agrupar la lista que ve el modelo. Lo que no está acá cae en
     * `otros`. El orden de las claves es el orden en que se lista.
     *
     * @var array<string, array<int, string>>
     */
    const MODULOS = [
        'articulos' => [
            'articles', 'categories', 'sub_categories', 'brands', 'combos', 'price_types', 'prices_lists',
            'article_prices', 'article_price_type_groups', 'article_property_types', 'article_property_values',
            'article_ubications', 'tags', 'colors', 'sizes', 'conditions', 'tipo_envases', 'bodegas', 'cepas',
            'platelets', 'article_pdfs', 'article_pdf_observations', 'promocion_vinotecas',
            'promocion_vinoteca_commissions', 'category_price_type_ranges', 'services', 'discounts', 'surchages',
            'masive_updates', 'dealers',
        ],
        'ventas' => [
            'sales', 'article_sale', 'budgets', 'article_budget', 'sale_types', 'sale_statuses', 'sale_channels',
            'sale_taxes', 'sale_sender_infos', 'sellers', 'seller_commissions', 'commissions', 'commissioners',
            'venta_terminada_commissions', 'seller_commission_current_acount_payment_method', 'road_maps',
            'payment_plans', 'payment_plan_cuotas', 'cuotas', 'credit_cards', 'current_acount_payment_method_discounts',
        ],
        'clientes' => [
            'clients', 'credit_accounts', 'current_acounts', 'article_current_acount', 'client_offers',
            'client_reputations', 'movimiento_puntos', 'sistemas_de_puntos', 'whatsapp_chats', 'offer_suggestions',
        ],
        'proveedores y compras' => [
            'providers', 'provider_orders', 'article_provider_order', 'provider_price_offers',
            'provider_order_afip_tickets', 'purchase_suggestions', 'unmet_demands',
        ],
        'caja y tesoreria' => [
            'cajas', 'movimiento_cajas', 'movimiento_entre_cajas', 'turno_cajas', 'resumen_cajas', 'cheques',
            'caja_liquidacion_configs', 'default_payment_method_cajas', 'current_acount_current_acount_payment_method',
            'dolar_cotizacion_registros',
        ],
        'gastos' => ['expenses', 'expense_concepts', 'expense_categories'],
        'agenda' => ['pendings', 'pending_completeds', 'tasks'],
        'tienda online' => [
            'orders', 'article_order', 'buyers', 'carts', 'cupons', 'delivery_zones', 'delivery_days',
            'payment_methods', 'messages', 'questions', 'calls', 'titles', 'schedules', 'envios', 'meli_orders',
            'meli_buyers', 'tienda_nube_orders', 'business_hours_configs', 'online_configurations',
        ],
        'facturacion' => ['afip_information', 'retenciones_sufridas'],
        'produccion' => [
            'order_productions', 'order_production_statuses', 'order_production_status_groups', 'production_batches',
            'production_batch_statuses', 'production_batch_movement_types', 'production_movements', 'recipes',
            'recipe_route_types',
        ],
        'stock' => ['stock_movements', 'deposit_movements', 'deposits', 'addresses', 'stock_suggestions', 'inventory_linkages'],
        /**
         * `sheet_types` tiene user_id desde la misión diseno-ticket-comandera (9/10/2026): los anchos
         * de comandera propios del negocio. Va al lado de los diseños de PDF que los usan.
         */
        'configuracion' => ['users', 'pdf_column_profiles', 'sheet_types', 'whatsapp_templates', 'localidads', 'locations', 'provincias', 'support_tickets'],
    ];

    /**
     * Curadas que NO están en CatalogoDeDatosIaHelper::ENTIDADES porque esa constante es el
     * contrato del test viejo (cada entrada tiene modelo con `scopeWithAll`), y `current_acount`
     * quedaba afuera justamente por no tenerlo. Con el motor nuevo ya no hace falta el scope, así
     * que entra por acá, con su descripción.
     *
     * @var array<string, array<string, mixed>>
     */
    const CURADAS_ADICIONALES = [
        /*
         * Pedidos que Vender frenó por falta de stock (misión demanda-sin-stock-vender): señal de
         * "alguien quiso comprar esto y no lo teníamos". Lo que el vendedor canceló (fue un error)
         * se oculta con la condición fija de condiciones_fijas_de().
         */
        'unmet_demand' => [
            'etiqueta'    => 'pedidos sin stock en Vender',
            'descripcion' => 'Cada vez que en Vender alguien eligio un articulo y el sistema no lo dejo agregar porque no habia stock (`motivo` sin_stock) o no alcanzaba para la cantidad pedida (`motivo` stock_insuficiente), queda un registro: es un cliente que quiso comprar algo que el negocio no tenia. `cantidad_pedida` es lo que quisieron llevar (vacio si el freno fue al elegir, antes de poner la cantidad) y `stock_disponible` lo que habia en ese momento. Sirve para "que me pidieron esta semana que no tenia" y para decidir que comprar. No incluye los que el vendedor cancelo por haber sido un error.',
            'campos'      => [
                'article_id'         => ['tipo' => 'search', 'etiqueta' => 'articulo'],
                'article_variant_id' => ['tipo' => 'number', 'etiqueta' => 'variante del articulo'],
                'combo_id'           => ['tipo' => 'search', 'etiqueta' => 'combo del que el articulo es componente'],
                'address_id'         => ['tipo' => 'search', 'etiqueta' => 'sucursal'],
                'employee_id'        => ['tipo' => 'search', 'etiqueta' => 'quien estaba vendiendo'],
                'motivo'             => ['tipo' => 'text',   'etiqueta' => 'motivo del freno (sin_stock o stock_insuficiente)'],
                'cantidad_pedida'    => ['tipo' => 'number', 'etiqueta' => 'cantidad que querian llevar'],
                'stock_disponible'   => ['tipo' => 'number', 'etiqueta' => 'stock que habia en ese momento'],
                'created_at'         => ['tipo' => 'date',   'etiqueta' => 'fecha'],
            ],
            'relaciones'  => [
                'articulo' => ['tabla' => 'articles',  'columna_id' => 'article_id',  'campo' => 'name'],
                'sucursal' => ['tabla' => 'addresses', 'columna_id' => 'address_id',  'campo' => 'street'],
                'empleado' => ['tabla' => 'users',     'columna_id' => 'employee_id', 'campo' => 'name'],
            ],
        ],
        'current_acount' => [
            'etiqueta'    => 'movimientos de cuenta corriente',
            'descripcion' => 'Los movimientos de cuenta corriente de clientes y proveedores: ventas a cuenta, pagos, notas de credito. `debe`, `haber` y `saldo` son de LA CUENTA de ese movimiento (un cliente puede tener una en pesos y otra en dolares), no de la persona. Para "que me debe Fulano" va consultar_ventas_impagas_de_un_cliente o consultar_movimientos_de_cuenta_corriente, que ya resuelven la cuenta.',
            'campos'      => [
                'detalle'      => ['tipo' => 'text',   'etiqueta' => 'detalle'],
                'debe'         => ['tipo' => 'number', 'etiqueta' => 'debe'],
                'haber'        => ['tipo' => 'number', 'etiqueta' => 'haber'],
                'saldo'        => ['tipo' => 'number', 'etiqueta' => 'saldo de la cuenta despues del movimiento'],
                'status'       => ['tipo' => 'text',   'etiqueta' => 'estado'],
                'client_id'    => ['tipo' => 'search', 'etiqueta' => 'cliente'],
                'provider_id'  => ['tipo' => 'search', 'etiqueta' => 'proveedor'],
                'sale_id'      => ['tipo' => 'number', 'etiqueta' => 'venta asociada'],
                'moneda_id'    => ['tipo' => 'search', 'etiqueta' => 'moneda'],
                'created_at'   => ['tipo' => 'date',   'etiqueta' => 'fecha'],
            ],
            'relaciones'  => [
                'cliente'   => ['tabla' => 'clients',   'columna_id' => 'client_id',   'campo' => 'name'],
                'proveedor' => ['tabla' => 'providers', 'columna_id' => 'provider_id', 'campo' => 'name'],
            ],
        ],
        /*
         * LA CONFIGURACIÓN DE LA TIENDA ONLINE, que hasta el 21/9/2026 estaba en TABLAS_EXCLUIDAS
         * entera con el motivo "credenciales SMTP y de plataformas mezcladas con sesenta flags de
         * pantalla". Las credenciales ya las filtra COLUMNAS_SENSIBLES —se revisó columna por
         * columna, está el detalle en COLUMNAS_EXCLUIDAS_POR_TABLA— y los flags no son "de
         * pantalla": son la pantalla que el dueño abre para decidir cómo vende. "¿Está pausada mi
         * tienda?", "¿pido registro para comprar?", "¿tengo Mercado Pago andando?" son preguntas de
         * todos los días y la respuesta estaba acá adentro.
         *
         * Se curan los que se preguntan; los otros sesenta quedan como campos_adicionales y se
         * piden por nombre.
         */
        'online_configuration' => [
            'etiqueta'    => 'configuracion de la tienda online',
            'descripcion' => 'Como esta configurada la tienda online del negocio: si esta pausada, que lista de precios publica, si muestra articulos sin stock, si pide registro para comprar, si tiene envio a domicilio o retiro por local, y que medios (Mercado Pago, Zipnova) estan habilitados. Es una sola fila por negocio. Las credenciales (contraseñas, tokens y claves de Mercado Pago, Zipnova y el SMTP) NO salen por aca: solo se puede saber si cada integracion esta habilitada o no. '
                . 'El cartel de agotado: un articulo con stock cero se ve como agotado solo si `show_articles_without_stock` esta prendido y `ignorar_stock` apagado; con `ignorar_stock` prendido la tienda no mira el stock (nada sale agotado y se puede pedir cualquier cantidad); con `permitir_pedidos_sin_stock` los de stock cero salen como «Consultar» y el pedido llega sin cobro para revisarlo. '
                . 'Los carritos de la tienda: con `ajustar_carritos_por_stock` prendido (viene prendido), cuando el stock baja por una venta o por un pedido confirmado los carritos abiertos pasan a la cantidad que todavia se puede comprar y el comprador ve un aviso en ese producto; cuando el negocio repone, se le completa la cantidad original si dejo marcada su casilla; con `avisar_ajuste_carrito_por_mail` prendido le llega un mail en cada ajuste, y con `avisar_puede_agotarse` el carrito avisa que un producto esta en carritos de otros clientes y puede agotarse. Si la tienda no controla el stock (`ignorar_stock`, stock vacio o «Consultar» con stock cero) los carritos no se tocan. '
                . 'Al registrarse, el comprador carga sus datos de siempre y, si `pedir_barrio_al_registrarse` esta prendido, tambien el barrio; si `repetir_contrasena_al_registrarse` esta prendido, tiene que escribir la contraseña dos veces (aparece el campo «Confirmar contraseña») y, si no coinciden, la cuenta no se crea (viene apagado); `register_to_buy` exige registrarse para comprar. Lo que el dueño puede elegir por su cuenta es el barrio y la confirmacion de la contraseña; pedir cualquier otro dato en el registro es un pedido a ComercioCity. '
                . 'Si `retiro_por_local` esta prendido, la ficha de cada producto dice «Retirá gratis por el local»; con `leyenda_retiro_deposito` prendido (viene apagado) dice «Retirá gratis por nuestro depósito». Solo cambia ese texto de la ficha: el checkout sigue diciendo «Retiro por el local». '
                . 'Con la plantilla ComercioCity las tarjetas muestran la foto recortada en un cuadrado; con `mostrar_foto_completa_en_tarjetas` prendido (viene apagado) los resultados de búsqueda y el listado de una categoría o marca muestran la foto entera dentro del mismo cuadrado, con margen si no es cuadrada. La ficha y el resto de la tienda no cambian. Moderno y Clásico ya muestran la foto entera. '
                . 'Estas opciones no se cambian desde aca: el dueño las prende o apaga en la configuracion de la Tienda Online del sistema (grupos «Catalogo y stock», «Registro de clientes», «Carrito y pedidos» y «Diseño»).',
            'campos'      => [
                'pausar_tienda_online'          => ['tipo' => 'checkbox', 'etiqueta' => 'la tienda esta pausada'],
                'mostrar_catalogo'              => ['tipo' => 'checkbox', 'etiqueta' => 'muestra el catalogo'],
                'tipo_de_precio'                => ['tipo' => 'text',     'etiqueta' => 'que precio publica'],
                'online_price_surchage'         => ['tipo' => 'number',   'etiqueta' => 'recargo sobre el precio publicado, en porcentaje'],
                'show_articles_without_stock'   => ['tipo' => 'checkbox', 'etiqueta' => 'muestra articulos sin stock'],
                'show_articles_without_images'  => ['tipo' => 'checkbox', 'etiqueta' => 'muestra articulos sin foto'],
                'stock_null_equal_0'            => ['tipo' => 'checkbox', 'etiqueta' => 'el stock vacio cuenta como cero'],
                'register_to_buy'               => ['tipo' => 'checkbox', 'etiqueta' => 'pide registrarse para comprar'],
                'has_delivery'                  => ['tipo' => 'checkbox', 'etiqueta' => 'tiene envio a domicilio'],
                'retiro_por_local'              => ['tipo' => 'checkbox', 'etiqueta' => 'tiene retiro por el local'],
                'save_sale_after_finish_order'  => ['tipo' => 'checkbox', 'etiqueta' => 'genera la venta al confirmarse el pedido'],
                'mp_enabled'                    => ['tipo' => 'checkbox', 'etiqueta' => 'Mercado Pago habilitado'],
                'zippin_enabled'                => ['tipo' => 'checkbox', 'etiqueta' => 'Zipnova (envios) habilitado'],
                'mail_enabled'                  => ['tipo' => 'checkbox', 'etiqueta' => 'envio de mails habilitado'],
                'notificar_pedido_al_negocio'   => ['tipo' => 'checkbox', 'etiqueta' => 'avisa al negocio cuando entra un pedido'],
                'notificar_pedido_al_cliente'   => ['tipo' => 'checkbox', 'etiqueta' => 'avisa al cliente cuando entra su pedido'],
                'mail_notificacion_pedidos'     => ['tipo' => 'text',     'etiqueta' => 'a que casilla llegan los avisos de pedidos'],
                'instagram'                     => ['tipo' => 'text',     'etiqueta' => 'instagram del negocio'],
                'facebook'                      => ['tipo' => 'text',     'etiqueta' => 'facebook del negocio'],
                'created_at'                    => ['tipo' => 'date',     'etiqueta' => 'fecha de alta'],
                /*
                 * P9 de la misión asistente-mejoras-4-dias (16/11/2026), al final. Pesca Mayorista (13/11) pidió
                 * «que los productos sin stock aparezca el cartel» y el asistente contestó que no había opción: la
                 * opción es `ignorar_stock` (con él prendido nada sale agotado). Y «dónde configuro qué datos pedirle
                 * a un cliente» tenía respuesta en `pedir_barrio_al_registrarse`. Solo lectura: la escritura de esta
                 * tabla está cerrada para el asistente (lleva credenciales).
                 */
                'ignorar_stock'                 => ['tipo' => 'checkbox', 'etiqueta' => 'ignora el stock: ningun articulo sale agotado'],
                'permitir_pedidos_sin_stock'    => ['tipo' => 'checkbox', 'etiqueta' => 'los articulos sin stock salen como Consultar y se pueden pedir'],
                'mostrar_stock_disponible'      => ['tipo' => 'checkbox', 'etiqueta' => 'muestra el stock disponible en la ficha del articulo'],
                'pedir_barrio_al_registrarse'   => ['tipo' => 'checkbox', 'etiqueta' => 'pide el barrio al registrarse'],
                'logear_cliente_al_registrar'   => ['tipo' => 'checkbox', 'etiqueta' => 'deja logueado al cliente al terminar el registro'],
                // Ajuste de carritos por stock (misión carritos-ajuste-stock, 25/11/2026).
                'ajustar_carritos_por_stock'    => ['tipo' => 'checkbox', 'etiqueta' => 'ajusta los carritos abiertos cuando baja el stock'],
                'avisar_ajuste_carrito_por_mail' => ['tipo' => 'checkbox', 'etiqueta' => 'avisa por mail al comprador cuando se le ajusta el carrito'],
                'avisar_puede_agotarse'         => ['tipo' => 'checkbox', 'etiqueta' => 'avisa en el carrito que un producto puede agotarse por otros carritos'],
                // Confirmar contraseña en el registro de la tienda (misión soporte-t201-m55, ticket #201), al final.
                'repetir_contrasena_al_registrarse' => ['tipo' => 'checkbox', 'etiqueta' => 'pide escribir la contraseña dos veces al registrarse'],
                // Leyenda de retiro por depósito en la ficha de la tienda (misión soporte-t190-m66, ticket #190), al final.
                'leyenda_retiro_deposito' => ['tipo' => 'checkbox', 'etiqueta' => 'la ficha dice «Retirá gratis por nuestro depósito» en vez de «por el local»'],
                // Foto completa en las tarjetas de la tienda (misión soporte-t234-m72, ticket #234), al final.
                'mostrar_foto_completa_en_tarjetas' => ['tipo' => 'checkbox', 'etiqueta' => 'muestra la foto completa en las tarjetas de búsqueda y de las categorías (plantilla ComercioCity)'],
            ],
            'relaciones'  => [],
        ],
        /*
         * LAS PROMOS DE VINOTECA (misión asistente-truvari-pedidos-fallidos, 13/11/2026, B5). Fernando
         * (Truvari) preguntó «¿el Combo Pinot Noir está habilitado en la tienda?» y el asistente
         * contestó «las herramientas no me muestran los combos ni si están publicados»: en una
         * vinoteca lo que el dueño llama combo o promo es una fila de `promocion_vinotecas` (el botón
         * Promos del Listado), que hasta acá era una entidad derivada sin descripción y sin la palabra
         * "combo" en ningún lado (que_puedo_consultar busca por entidad, etiqueta y módulo). La
         * etiqueta lleva "combos" y "promos" para que buscar cualquiera de las dos la encuentre, y
         * CatalogoDeDatosIaHelper::consultar_datos() le suma a cada fila el `link_tienda` de su ficha
         * (tienda-api resuelve `/articulos/{slug}/{comercio}` también para una promo con online = 1).
         */
        'promocion_vinoteca' => [
            'etiqueta'    => 'promos de vinoteca (combos y promociones del boton Promos)',
            'descripcion' => 'Las promos de vinoteca: el boton Promos del Listado (modulo Vinoteca). El dueño tambien les dice combos: "el Combo Pinot Noir" suele ser una de estas, y no un combo de la entidad combo. `online` dice si esta publicada en la tienda, `final_price` es su precio y `stock` cuantas hay. Cada fila trae `link_tienda`, el link de su ficha en la tienda (null si no esta publicada, no tiene slug o el negocio no tiene la direccion de la tienda): pasalo tal cual, nunca lo armes. Lo que se vendio de cada promo en un pedido de la tienda esta en renglon_de_pedido_promo. En una vinoteca, «el combo N° 4», «el mix clasico» o «la promo» es una de estas: buscala aca por la palabra y el numero de su nombre (COMBO Nº4), no en otro modulo. Para VENDERLA, proponer_venta con el renglon promo (1 = una promo).',
            'campos'      => [
                'name'        => ['tipo' => 'text',     'etiqueta' => 'nombre'],
                'final_price' => ['tipo' => 'number',   'etiqueta' => 'precio'],
                'stock'       => ['tipo' => 'number',   'etiqueta' => 'stock'],
                'online'      => ['tipo' => 'checkbox', 'etiqueta' => 'publicada en la tienda'],
                'slug'        => ['tipo' => 'text',     'etiqueta' => 'direccion dentro de la tienda (slug)'],
                'created_at'  => ['tipo' => 'date',     'etiqueta' => 'fecha de alta'],
            ],
            'relaciones'  => [],
        ],
    ];

    /**
     * LAS ENTIDADES HIJAS: sin `user_id` propio, scopeadas por su padre.
     *
     * `campos_del_padre` expone columnas del padre con nombre propio; `condiciones_fijas` son SQL
     * ya calificado (los nombres de tabla son constantes de este archivo, nunca del modelo).
     *
     * @var array<string, array<string, mixed>>
     */
    const HIJAS = [
        'renglon_de_venta' => [
            'tabla'       => 'article_sale',
            'etiqueta'    => 'renglones de venta (un articulo dentro de una venta)',
            'descripcion' => 'Cada articulo vendido, con su cantidad, precio y costo al momento de la venta. Es la tabla para "que articulos le vendi a", "cuantas unidades de X vendi" y para agrupar con resumir_datos. Solo ventas reales (sin las contenedoras de consolidacion AFIP) y no borradas. `fecha_venta`, `numero_venta`, `client_id`, `employee_id`, `seller_id`, `address_id`, `terminada` y `moneda_id` vienen de la venta. 🔴 PARA PLATA VA `importe` (unidades x precio, con el descuento del renglon), NUNCA `price`, que es el precio de UNA unidad: sumar `price` da un numero chico que no es plata. Lo que costo lo vendido es `costo_total` y la diferencia es `ganancia_estimada`. La columna `ganancia` NO se usa (esta mal calculada). Para el total vendido de un periodo va consultar_resumen_de_ventas, que es el mismo numero que Rendimiento: los descuentos y recargos de la venta entera no se prorratean al renglon (y aca entran tambien las ventas sin terminar), asi que la suma de los renglones puede no dar ese total. Para el margen o la ganancia por articulo de un periodo va consultar_resumen_de_ventas con agrupar_por articulo y orden ganancia, que si cuadra.',
            'modulo'      => 'ventas',
            'padre'       => ['tabla' => 'sales', 'columna_local' => 'sale_id', 'columna_padre' => 'id', 'entidad' => 'sale'],
            'campos_del_padre' => [
                'fecha_venta'  => ['columna' => 'sales.created_at',  'tipo' => 'date',     'etiqueta' => 'fecha de la venta'],
                'numero_venta' => ['columna' => 'sales.num',         'tipo' => 'number',   'etiqueta' => 'numero de la venta'],
                'client_id'    => ['columna' => 'sales.client_id',   'tipo' => 'search',   'etiqueta' => 'cliente'],
                'employee_id'  => ['columna' => 'sales.employee_id', 'tipo' => 'search',   'etiqueta' => 'empleado que la cargo'],
                'seller_id'    => ['columna' => 'sales.seller_id',   'tipo' => 'search',   'etiqueta' => 'vendedor'],
                'address_id'   => ['columna' => 'sales.address_id',  'tipo' => 'search',   'etiqueta' => 'sucursal'],
                'terminada'    => ['columna' => 'sales.terminada',   'tipo' => 'checkbox', 'etiqueta' => 'venta terminada'],
                'moneda_id'    => ['columna' => 'sales.moneda_id',   'tipo' => 'search',   'etiqueta' => 'moneda de la venta'],
            ],
            'condiciones_fijas' => [
                ['sql' => '(sales.is_consolidacion_facturacion IS NULL OR sales.is_consolidacion_facturacion = 0)', 'texto' => 'sin las ventas contenedoras de consolidacion AFIP'],
                ['sql' => 'sales.deleted_at IS NULL', 'texto' => 'solo ventas no borradas'],
            ],
            'etiquetas' => [
                'name'     => 'nombre del articulo al momento de la venta',
                'amount'   => 'unidades vendidas',
                'price'    => 'precio unitario cobrado (de UNA unidad: para plata va importe)',
                'cost'     => 'costo unitario al momento de la venta (de UNA unidad: para plata va costo_total)',
                'discount' => 'descuento del renglon, en porcentaje (ya aplicado en importe)',
                'ganancia' => 'ganancia persistida del renglon: NO la uses, esta mal calculada (usa ganancia_estimada)',
            ],
            /*
             * `total = price * amount`, y despues `total -= total * discount / 100`: la cuenta es
             * la de SaleHelper::getTotalItem() (SaleHelper.php:2343-2357), la misma que la SPA hace
             * al vender y la misma que ya usa ResumenDeVentasIaHelper.php:591 para "cuanto vendi"
             * por articulo. El `price` guardado es BRUTO: `attachArticle` persiste el precio y el
             * descuento por separado (SaleHelper.php:1264 y 1268).
             *
             * ⚠️ NO netea `returned_amount`: en getTotalItem() la resta de las devueltas esta
             * comentada (SaleHelper.php:2345-2347), asi que el importe es lo facturado. Para
             * devoluciones esta renglon_de_nota_de_credito.
             *
             * El costo va SIN descuento —el descuento es del precio, no de lo que costo la
             * mercaderia—: es el `(tabla.cost * tabla.amount)` de
             * CostoDeVentaHelper::expresion_costo_neto_de_linea() (CostoDeVentaHelper.php:364), el
             * mismo de SaleTotalesHelper::set_total_cost() (SaleTotalesHelper.php:19).
             *
             * 🔴 `ganancia_estimada` se calcula, no se lee de la columna `ganancia`. Esa columna se
             * llena con `(price - cost) * amount` sobre el precio BRUTO (SaleHelper.php:1258-1262),
             * o sea ignora el descuento y queda sobrevaluada en toda linea que lo tenga; y en las
             * filas viejas esta directamente rota (informes/20260917-saneo-ganancia-ventas.md).
             * Se deja declarada como campo derivado con la etiqueta que avisa, y nada la suma.
             */
            'campos_calculados' => [
                'importe' => [
                    'expresion' => 'article_sale.amount * COALESCE(article_sale.price, 0) * (1 - COALESCE(article_sale.discount, 0) / 100)',
                    'etiqueta'  => 'importe del renglon en plata (unidades x precio unitario, con el descuento del renglon)',
                ],
                'costo_total' => [
                    'expresion' => 'article_sale.amount * COALESCE(article_sale.cost, 0)',
                    'etiqueta'  => 'costo total del renglon (unidades x costo unitario)',
                ],
                'ganancia_estimada' => [
                    'expresion' => 'article_sale.amount * (COALESCE(article_sale.price, 0) * (1 - COALESCE(article_sale.discount, 0) / 100) - COALESCE(article_sale.cost, 0))',
                    'etiqueta'  => 'ganancia estimada del renglon (importe menos costo_total)',
                ],
            ],
        ],
        'renglon_de_compra' => [
            'tabla'       => 'article_provider_order',
            'etiqueta'    => 'renglones de compra (un articulo dentro de una compra a proveedor)',
            'descripcion' => 'Cada articulo comprado a un proveedor, con su cantidad pedida y recibida y su costo. Es la tabla para "que le compro mas a este proveedor" (resumir_datos agrupando por article_id con filtro provider_id) y "cuanto pague por X". `fecha_compra`, `numero_compra`, `provider_id`, `provider_order_status_id` y `moneda_id` vienen de la compra. 🔴 PARA SABER CUANTO GASTASTE EN UN ARTICULO SUMA `importe` (unidades x costo unitario, con el descuento del renglon), NUNCA `cost`, que es el costo de UNA unidad: sumar `cost` da un numero chico y creible que no es plata. `cost_in_dollars` en 1 dice que ese costo esta en dolares y que su importe no es comparable con los de pesos.',
            'modulo'      => 'proveedores y compras',
            'padre'       => ['tabla' => 'provider_orders', 'columna_local' => 'provider_order_id', 'columna_padre' => 'id', 'entidad' => 'provider_order'],
            'campos_del_padre' => [
                'fecha_compra'             => ['columna' => 'provider_orders.created_at',               'tipo' => 'date',   'etiqueta' => 'fecha de la compra'],
                'numero_compra'            => ['columna' => 'provider_orders.num',                      'tipo' => 'number', 'etiqueta' => 'numero de la compra'],
                'provider_id'              => ['columna' => 'provider_orders.provider_id',              'tipo' => 'search', 'etiqueta' => 'proveedor'],
                'provider_order_status_id' => ['columna' => 'provider_orders.provider_order_status_id', 'tipo' => 'search', 'etiqueta' => 'estado de la compra'],
                'moneda_id'                => ['columna' => 'provider_orders.moneda_id',                'tipo' => 'search', 'etiqueta' => 'moneda de la compra'],
            ],
            'condiciones_fijas' => [],
            'etiquetas' => [
                'amount'          => 'unidades pedidas',
                'received'        => 'unidades recibidas',
                'cost'            => 'costo unitario (de UNA unidad: para plata va importe)',
                'discount'        => 'descuento del renglon, en porcentaje (ya aplicado en importe)',
                'cost_in_dollars' => 'el costo de este renglon esta en dolares',
            ],
            /*
             * `total = cost * cantidad`, y despues `total -= total * discount / 100`: la cuenta de
             * NewProviderOrderHelper::get_total_article()
             * (providerOrder/NewProviderOrderHelper.php:754 y 775-779).
             *
             * ⚠️ DOS DIFERENCIAS con el total que muestra la pantalla de la compra, a proposito:
             *   - va sobre `amount` (la pedida) y no sobre la "cantidad efectiva", que es `received`
             *     cuando la compra esta completada (NewProviderOrderHelper.php:750-752). Eso
             *     necesita el estado de la compra y otro join; con `received` a mano en el campo,
             *     el que quiera el recibido lo suma aparte;
             *   - no multiplica por `articles.presentacion` (:766) ni convierte los dolares a pesos
             *     (:731-748). Lo segundo se avisa: ver `bandera_en_dolares`.
             */
            'campos_calculados' => [
                'importe' => [
                    'expresion' => 'article_provider_order.amount * COALESCE(article_provider_order.cost, 0) * (1 - COALESCE(article_provider_order.discount, 0) / 100)',
                    'etiqueta'  => 'importe del renglon en plata (unidades pedidas x costo unitario, con el descuento del renglon)',
                ],
            ],
            /*
             * El costo de un renglon puede estar en dolares aunque la compra este en pesos: es una
             * marca POR RENGLON, no la moneda del comprobante, asi que `en_otra_moneda` (que mira
             * `moneda_id`) no la ve. Sin este aviso, un importe en dolares se suma con los pesos y
             * nadie se entera.
             */
            'bandera_en_dolares' => [
                'campo' => 'cost_in_dollars',
                'aviso' => 'renglon(es) del conjunto tienen el costo en DOLARES (cost_in_dollars = 1) y su importe entro a la suma sin convertir: el total mezcla pesos con dolares. Filtra por cost_in_dollars (igual no) y volve a llamar, o pedi los dos grupos por separado.',
            ],
        ],
        'renglon_de_presupuesto' => [
            'tabla'       => 'article_budget',
            'etiqueta'    => 'renglones de presupuesto (un articulo dentro de un presupuesto)',
            'descripcion' => 'Cada articulo presupuestado, con su cantidad y precio. `fecha_presupuesto`, `numero_presupuesto`, `client_id`, `budget_status_id` y `moneda_id` vienen del presupuesto. 🔴 Para plata va `importe` (unidades x precio, con la bonificacion del renglon), nunca `price`, que es el precio de UNA unidad. Aca el descuento del renglon se llama `bonus`; cuando el presupuesto se convierte en venta pasa a ser el `discount` del renglon de venta.',
            'modulo'      => 'ventas',
            'padre'       => ['tabla' => 'budgets', 'columna_local' => 'budget_id', 'columna_padre' => 'id', 'entidad' => 'budget'],
            'campos_del_padre' => [
                'fecha_presupuesto'  => ['columna' => 'budgets.created_at',       'tipo' => 'date',   'etiqueta' => 'fecha del presupuesto'],
                'numero_presupuesto' => ['columna' => 'budgets.num',              'tipo' => 'number', 'etiqueta' => 'numero del presupuesto'],
                'client_id'          => ['columna' => 'budgets.client_id',        'tipo' => 'search', 'etiqueta' => 'cliente'],
                'budget_status_id'   => ['columna' => 'budgets.budget_status_id', 'tipo' => 'search', 'etiqueta' => 'estado del presupuesto'],
                'moneda_id'          => ['columna' => 'budgets.moneda_id',        'tipo' => 'search', 'etiqueta' => 'moneda del presupuesto'],
            ],
            'condiciones_fijas' => [],
            'etiquetas' => [
                'amount' => 'unidades',
                'price'  => 'precio unitario (de UNA unidad: para plata va importe)',
                'bonus'  => 'bonificacion del renglon, en porcentaje (ya aplicada en importe)',
            ],
            /*
             * `total = price * amount`, y despues `total -= total * bonus / 100`: la cuenta de
             * BudgetHelper::totalArticle() (BudgetHelper.php:613-620). Ojo que el descuento de
             * renglon de un presupuesto NO se llama `discount` —esta tabla no tiene esa columna—
             * sino `bonus`, y al convertirse en venta viaja al `discount` del renglon de venta
             * (BudgetHelper.php:277).
             */
            'campos_calculados' => [
                'importe' => [
                    'expresion' => 'article_budget.amount * COALESCE(article_budget.price, 0) * (1 - COALESCE(article_budget.bonus, 0) / 100)',
                    'etiqueta'  => 'importe del renglon en plata (unidades x precio unitario, con la bonificacion del renglon)',
                ],
            ],
        ],
        'renglon_de_nota_de_credito' => [
            'tabla'       => 'article_current_acount',
            'etiqueta'    => 'renglones de nota de credito (un articulo devuelto)',
            'descripcion' => 'Cada articulo devuelto en una nota de credito, con su cantidad y precio. Solo movimientos de cuenta corriente con estado nota_credito. `fecha_nota`, `client_id` y `moneda_id` vienen de la nota. 🔴 Para plata va `importe` (unidades devueltas x precio, con el descuento del renglon), nunca `price`, que es el precio de UNA unidad. Es la tabla de las devoluciones: `renglon_de_venta` es lo facturado y no las netea.',
            'modulo'      => 'clientes',
            'padre'       => ['tabla' => 'current_acounts', 'columna_local' => 'current_acount_id', 'columna_padre' => 'id', 'entidad' => 'current_acount'],
            'campos_del_padre' => [
                'fecha_nota' => ['columna' => 'current_acounts.created_at', 'tipo' => 'date',   'etiqueta' => 'fecha de la nota de credito'],
                'client_id'  => ['columna' => 'current_acounts.client_id',  'tipo' => 'search', 'etiqueta' => 'cliente'],
                'moneda_id'  => ['columna' => 'current_acounts.moneda_id',  'tipo' => 'search', 'etiqueta' => 'moneda de la nota'],
            ],
            'condiciones_fijas' => [
                ['sql' => "current_acounts.status = 'nota_credito'", 'texto' => 'solo notas de credito'],
            ],
            'etiquetas' => [
                'amount'   => 'unidades devueltas',
                'price'    => 'precio unitario (de UNA unidad: para plata va importe)',
                'discount' => 'descuento del renglon, en porcentaje (ya aplicado en importe)',
            ],
            /*
             * `total = amount * price`, y despues `total -= total * discount / 100`: la cuenta de
             * NotaCreditoPdf.php:158-166. El renglon copia `price`, `cost` y `discount` del renglon
             * de la venta original tal cual (CurrentAcountHelper::attachNotaCreditoArticles(),
             * CurrentAcountHelper.php:331-334), asi que es la misma forma que renglon_de_venta.
             */
            'campos_calculados' => [
                'importe' => [
                    'expresion' => 'article_current_acount.amount * COALESCE(article_current_acount.price, 0) * (1 - COALESCE(article_current_acount.discount, 0) / 100)',
                    'etiqueta'  => 'importe devuelto en el renglon (unidades x precio unitario, con el descuento del renglon)',
                ],
            ],
        ],
        'renglon_de_pedido' => [
            'tabla'       => 'article_order',
            'etiqueta'    => 'renglones de pedido de la tienda online (un articulo dentro de un pedido)',
            'descripcion' => 'Cada articulo de un pedido que entro por el ecommerce, con su cantidad y precio. `fecha_pedido`, `numero_pedido`, `buyer_id` y `order_status_id` vienen del pedido. 🔴 Para plata va `importe` (unidades x precio), nunca `price`, que es el precio de UNA unidad. Estos renglones no tienen descuento propio: el del pedido vive en el encabezado y no se prorratea. 🔴 Son SOLO los articulos sueltos: las promos de vinoteca del pedido estan en renglon_de_pedido_promo y los combos en renglon_de_pedido_combo. El total del pedido es la suma de los importes de las TRES: si los renglones de aca no llegan al total, faltan los de las otras dos, no es que el pedido este mal.',
            'modulo'      => 'tienda online',
            'padre'       => ['tabla' => 'orders', 'columna_local' => 'order_id', 'columna_padre' => 'id', 'entidad' => 'order'],
            'campos_del_padre' => [
                'fecha_pedido'    => ['columna' => 'orders.created_at',      'tipo' => 'date',   'etiqueta' => 'fecha del pedido'],
                'numero_pedido'   => ['columna' => 'orders.num',             'tipo' => 'number', 'etiqueta' => 'numero del pedido'],
                'buyer_id'        => ['columna' => 'orders.buyer_id',        'tipo' => 'search', 'etiqueta' => 'comprador'],
                'order_status_id' => ['columna' => 'orders.order_status_id', 'tipo' => 'search', 'etiqueta' => 'estado del pedido'],
            ],
            'condiciones_fijas' => [],
            'etiquetas' => [
                'amount' => 'unidades',
                'price'  => 'precio unitario (de UNA unidad: para plata va importe)',
            ],
            /*
             * `price * amount` y nada mas: la cuenta de OrderHelper::get_total()
             * (OrderHelper.php:51-68). Esta tabla no tiene columna de descuento —el del pedido es
             * del encabezado (`orders.payment_method_discount`)— asi que no hay factor que aplicar.
             */
            'campos_calculados' => [
                'importe' => [
                    'expresion' => 'article_order.amount * COALESCE(article_order.price, 0)',
                    'etiqueta'  => 'importe del renglon en plata (unidades x precio unitario)',
                ],
            ],
        ],
        /*
         * Misión asistente-truvari-pedidos-fallidos (13/11/2026, B6): el pedido N° 77 de Truvari, por
         * $188.000, mostró un solo renglón de $48.000 («los totales no cierran»). El resto era una
         * promo de vinoteca, que vive en `order_promocion_vinoteca` y no en `article_order`. Las dos
         * tablas hermanas tienen las mismas columnas de plata que `article_order` (amount, price,
         * cost) y la misma cuenta en OrderHelper::get_total(): `price * amount`, sin descuento propio.
         */
        'renglon_de_pedido_promo' => [
            'tabla'       => 'order_promocion_vinoteca',
            'etiqueta'    => 'renglones de pedido de la tienda online que son una promo de vinoteca (un combo de vinos)',
            'descripcion' => 'Cada promo de vinoteca (boton Promos; el dueño les dice combos) dentro de un pedido que entro por el ecommerce, con su cantidad y precio. `fecha_pedido`, `numero_pedido`, `buyer_id` y `order_status_id` vienen del pedido. 🔴 Para plata va `importe` (unidades x precio), nunca `price`. El total del pedido es la suma de los importes de renglon_de_pedido (articulos sueltos), renglon_de_pedido_promo y renglon_de_pedido_combo.',
            'modulo'      => 'tienda online',
            'padre'       => ['tabla' => 'orders', 'columna_local' => 'order_id', 'columna_padre' => 'id', 'entidad' => 'order'],
            'campos_del_padre' => [
                'fecha_pedido'    => ['columna' => 'orders.created_at',      'tipo' => 'date',   'etiqueta' => 'fecha del pedido'],
                'numero_pedido'   => ['columna' => 'orders.num',             'tipo' => 'number', 'etiqueta' => 'numero del pedido'],
                'buyer_id'        => ['columna' => 'orders.buyer_id',        'tipo' => 'search', 'etiqueta' => 'comprador'],
                'order_status_id' => ['columna' => 'orders.order_status_id', 'tipo' => 'search', 'etiqueta' => 'estado del pedido'],
            ],
            'condiciones_fijas' => [],
            'etiquetas' => [
                'amount' => 'unidades',
                'price'  => 'precio unitario (de UNA unidad: para plata va importe)',
            ],
            'campos_calculados' => [
                'importe' => [
                    'expresion' => 'order_promocion_vinoteca.amount * COALESCE(order_promocion_vinoteca.price, 0)',
                    'etiqueta'  => 'importe del renglon en plata (unidades x precio unitario)',
                ],
            ],
        ],
        'renglon_de_pedido_combo' => [
            'tabla'       => 'order_combo',
            'etiqueta'    => 'renglones de pedido de la tienda online que son un combo',
            'descripcion' => 'Cada combo dentro de un pedido que entro por el ecommerce, con su cantidad y precio. `fecha_pedido`, `numero_pedido`, `buyer_id` y `order_status_id` vienen del pedido. 🔴 Para plata va `importe` (unidades x precio), nunca `price`. El total del pedido es la suma de los importes de renglon_de_pedido (articulos sueltos), renglon_de_pedido_promo y renglon_de_pedido_combo.',
            'modulo'      => 'tienda online',
            'padre'       => ['tabla' => 'orders', 'columna_local' => 'order_id', 'columna_padre' => 'id', 'entidad' => 'order'],
            'campos_del_padre' => [
                'fecha_pedido'    => ['columna' => 'orders.created_at',      'tipo' => 'date',   'etiqueta' => 'fecha del pedido'],
                'numero_pedido'   => ['columna' => 'orders.num',             'tipo' => 'number', 'etiqueta' => 'numero del pedido'],
                'buyer_id'        => ['columna' => 'orders.buyer_id',        'tipo' => 'search', 'etiqueta' => 'comprador'],
                'order_status_id' => ['columna' => 'orders.order_status_id', 'tipo' => 'search', 'etiqueta' => 'estado del pedido'],
            ],
            'condiciones_fijas' => [],
            'etiquetas' => [
                'amount' => 'unidades',
                'price'  => 'precio unitario (de UNA unidad: para plata va importe)',
            ],
            'campos_calculados' => [
                'importe' => [
                    'expresion' => 'order_combo.amount * COALESCE(order_combo.price, 0)',
                    'etiqueta'  => 'importe del renglon en plata (unidades x precio unitario)',
                ],
            ],
        ],
        'movimiento_de_caja' => [
            'tabla'       => 'movimiento_cajas',
            'etiqueta'    => 'movimientos de caja',
            'descripcion' => 'Cada ingreso o egreso de una caja, con el saldo que dejo. `moneda_id` viene de la caja. Un movimiento con `fecha_liquidacion_estimada` es plata en transito (todavia no liquidada).',
            'modulo'      => 'caja y tesoreria',
            'padre'       => ['tabla' => 'cajas', 'columna_local' => 'caja_id', 'columna_padre' => 'id', 'entidad' => 'caja'],
            'campos_del_padre' => [
                'moneda_id' => ['columna' => 'cajas.moneda_id', 'tipo' => 'search', 'etiqueta' => 'moneda de la caja'],
            ],
            'condiciones_fijas' => [],
            'etiquetas' => ['ingreso' => 'ingreso', 'egreso' => 'egreso', 'saldo' => 'saldo de la caja despues del movimiento'],
        ],
        'apertura_caja' => [
            'tabla'       => 'apertura_cajas',
            'etiqueta'    => 'aperturas y cierres de caja (arqueos)',
            'descripcion' => 'Cada vez que se abrio y se cerro una caja, con el saldo con el que se abrio, el que quedo al cerrar y los ingresos y egresos del turno. Es la tabla para "como cerro la caja ayer", "con cuanto abrimos" y para los arqueos. Una fila con `cerrada_at` vacio es una caja que todavia esta abierta. `nombre_caja` y `moneda_id` vienen de la caja. Para el detalle de cada movimiento va movimiento_de_caja.',
            'modulo'      => 'caja y tesoreria',
            'padre'       => ['tabla' => 'cajas', 'columna_local' => 'caja_id', 'columna_padre' => 'id', 'entidad' => 'caja'],
            'campos_del_padre' => [
                'nombre_caja' => ['columna' => 'cajas.name',      'tipo' => 'text',   'etiqueta' => 'nombre de la caja'],
                'moneda_id'   => ['columna' => 'cajas.moneda_id', 'tipo' => 'search', 'etiqueta' => 'moneda de la caja'],
            ],
            'condiciones_fijas' => [],
            'etiquetas' => [
                'saldo_apertura'       => 'saldo con el que se abrio',
                'saldo_cierre'         => 'saldo con el que se cerro (vacio si sigue abierta)',
                'cerrada_at'           => 'cuando se cerro (vacio si sigue abierta)',
                'total_ingresos'       => 'ingresos del turno',
                'total_egresos'        => 'egresos del turno',
                'apertura_employee_id' => 'empleado que la abrio',
                'cierre_employee_id'   => 'empleado que la cerro',
            ],
        ],
        /*
         * LAS FACTURAS EMITIDAS. La tabla se llama `afip_tickets` pero el dueño dice "factura", así
         * que la entidad se llama como él la nombra.
         *
         * 🔴 EL SCOPE VA POR `sale_id` → `sales.user_id`, y eso deja algo afuera a propósito: una
         * fila de `afip_tickets` puede colgar de una VENTA (`sale_id`) o de una NOTA DE CRÉDITO
         * (`nota_credito_id` / `sale_nota_credito_id`), y el join de una entidad hija es uno solo.
         * Con el join por `sale_id`, las notas de crédito emitidas —que tienen `sale_id` en NULL—
         * no aparecen en esta entidad. Es la decisión honesta: la alternativa era un scope con OR
         * sobre dos padres, que ninguna otra hija tiene y que rompería el `count()` y la
         * paginación. Las devoluciones se leen por `renglon_de_nota_de_credito` y por
         * `current_acount`, y la descripción lo dice para que el modelo no afirme "no emitiste
         * ninguna nota de crédito" mirando acá.
         *
         * `solo_campos` recorta 43 columnas a las que le contestan algo a un comerciante: quedan
         * afuera el XML crudo de ARCA (`request` / `response`), los detalles serializados y los
         * `*_enviado` del armado del pedido. Y `moneda_id` NO se declara: en esta tabla es un
         * varchar con el código de AFIP ('PES'), no el moneda_id del sistema — declararlo haría que
         * `tiene_moneda()` diera true y que el aviso de otra moneda comparara texto contra ids.
         * La moneda legible es `moneda`.
         */
        'factura' => [
            'tabla'       => 'afip_tickets',
            'etiqueta'    => 'facturas emitidas (comprobantes de AFIP/ARCA)',
            'descripcion' => 'Cada comprobante electronico emitido: tipo y letra, punto de venta, numero, fecha, importe total, IVA, CAE con su vencimiento y el resultado que devolvio ARCA (A = aprobado, R = rechazado). Es la tabla para "cuantas facturas emiti", "que factura le hice a este cliente" y "hay alguna rechazada". `fecha_venta`, `numero_venta` y `client_id` vienen de la venta. ⚠️ Solo trae los comprobantes atados a una VENTA: las notas de credito emitidas cuelgan de la nota y no aparecen aca, asi que no digas que no se emitio ninguna mirando esta entidad.',
            'modulo'      => 'facturacion',
            'padre'       => ['tabla' => 'sales', 'columna_local' => 'sale_id', 'columna_padre' => 'id', 'entidad' => 'sale'],
            'campos_del_padre' => [
                'fecha_venta'  => ['columna' => 'sales.created_at', 'tipo' => 'date',   'etiqueta' => 'fecha de la venta'],
                'numero_venta' => ['columna' => 'sales.num',        'tipo' => 'number', 'etiqueta' => 'numero de la venta'],
                'client_id'    => ['columna' => 'sales.client_id',  'tipo' => 'search', 'etiqueta' => 'cliente'],
            ],
            'solo_campos' => [
                'sale_id', 'afip_fecha_emision', 'cbte_tipo', 'cbte_letra', 'punto_venta', 'cbte_numero',
                'importe_total', 'importe_iva', 'total_a_facturar', 'cae', 'cae_expired_at', 'resultado',
                'cuit_cliente', 'iva_cliente', 'cuit_negocio', 'moneda', 'moneda_cotizacion', 'created_at',
            ],
            'condiciones_fijas' => [
                ['sql' => 'afip_tickets.deleted_at IS NULL', 'texto' => 'solo comprobantes no anulados'],
            ],
            'etiquetas' => [
                'afip_fecha_emision' => 'fecha de emision',
                'cbte_tipo'          => 'tipo de comprobante',
                'cbte_letra'         => 'letra del comprobante (A, B, C)',
                'punto_venta'        => 'punto de venta',
                'cbte_numero'        => 'numero del comprobante',
                'importe_total'      => 'importe total facturado',
                'importe_iva'        => 'IVA del comprobante',
                'total_a_facturar'  => 'total que se mando a facturar',
                'cae'                => 'CAE que devolvio ARCA',
                'cae_expired_at'     => 'vencimiento del CAE',
                'resultado'          => 'resultado de ARCA (A aprobado, R rechazado)',
                'cuit_cliente'       => 'CUIT del cliente',
                'iva_cliente'        => 'condicion de IVA del cliente',
                'cuit_negocio'       => 'CUIT del negocio que emitio',
                'moneda'             => 'moneda del comprobante, como la nombra AFIP (PES, DOL)',
                'moneda_cotizacion'  => 'cotizacion usada',
            ],
        ],
        'empleado' => [
            'tabla'       => 'users',
            'etiqueta'    => 'empleados de la cuenta',
            'descripcion' => 'Los usuarios empleados del negocio (los que entran con el usuario del dueño). Solo nombre, email, telefono, fecha de alta y si tienen acceso de administrador.',
            'modulo'      => 'configuracion',
            'columna_dueno' => 'owner_id',
            'solo_campos' => ['name', 'email', 'phone', 'created_at', 'admin_access'],
            'condiciones_fijas' => [],
            'etiquetas' => ['admin_access' => 'tiene acceso de administrador'],
        ],
    ];

    /**
     * El catálogo del proceso: entidad => declaración. null = todavía no se derivó ni se leyó del
     * caché en este proceso.
     *
     * @var array<string, array<string, mixed>>|null
     */
    protected static $catalogo = null;

    /**
     * Los nombres de entidad que se pueden consultar.
     *
     * @return array<int, string>
     */
    public static function entidades(): array
    {
        return array_keys(self::catalogo());
    }

    /**
     * La declaración completa de una entidad, o null si no existe.
     *
     * @param  string  $entidad
     * @return array<string, mixed>|null
     */
    public static function declaracion(string $entidad)
    {
        $catalogo = self::catalogo();

        $entidad = trim($entidad);

        return isset($catalogo[$entidad]) ? $catalogo[$entidad] : null;
    }

    /**
     * @param  string  $entidad
     * @return bool
     */
    public static function existe(string $entidad): bool
    {
        return ! is_null(self::declaracion($entidad));
    }

    /**
     * La lista corta que ve el modelo: entidad, etiqueta, módulo y —solo para las curadas— la
     * descripción. Ordenada por módulo (en el orden de MODULOS, `otros` al final) y filtrada por
     * `buscar` (substring sin acentos sobre entidad, etiqueta y módulo).
     *
     * @param  string|null  $buscar
     * @return array<int, array<string, mixed>>
     */
    public static function lista_para_el_modelo($buscar = null): array
    {
        $buscar = is_null($buscar) ? '' : ConsultasSistemaIaHelper::normalize_text((string) $buscar);

        $orden_de_modulos = array_merge(array_keys(self::MODULOS), ['otros']);

        $por_modulo = [];

        foreach (self::catalogo() as $nombre => $declaracion) {
            $fila = [
                'entidad'  => $nombre,
                'etiqueta' => $declaracion['etiqueta'],
                'modulo'   => $declaracion['modulo'],
            ];

            if ($declaracion['curada']) {
                $fila['descripcion'] = $declaracion['descripcion'];
            }

            if ($buscar !== '') {
                $pajar = ConsultasSistemaIaHelper::normalize_text($nombre . ' ' . $declaracion['etiqueta'] . ' ' . $declaracion['modulo']);

                if (strpos($pajar, $buscar) === false) {
                    continue;
                }
            }

            $por_modulo[$declaracion['modulo']][] = $fila;
        }

        $lista = [];

        foreach ($orden_de_modulos as $modulo) {
            if (! isset($por_modulo[$modulo])) {
                continue;
            }

            foreach ($por_modulo[$modulo] as $fila) {
                $lista[] = $fila;
            }
        }

        return $lista;
    }

    /**
     * Tira las dos capas del caché. Lo usan los tests (que migran o siembran entre medio) y sirve
     * para forzar una rederivación a mano.
     *
     * @return void
     */
    public static function olvidar()
    {
        static::$catalogo = null;

        Cache::forget(self::clave_de_cache());
    }

    /**
     * El catálogo entero: propiedad estática → caché compartido → derivación.
     *
     * @return array<string, array<string, mixed>>
     */
    public static function catalogo(): array
    {
        if (! is_null(static::$catalogo)) {
            return static::$catalogo;
        }

        static::$catalogo = Cache::remember(self::clave_de_cache(), self::TTL_SEGUNDOS, function () {
            return self::derivar();
        });

        return static::$catalogo;
    }

    /**
     * La clave del caché lleva el nombre de la base y la versión del esquema (cuántas migraciones
     * corrieron y cuál fue la última): una migración nueva invalida sola.
     *
     * @return string
     */
    protected static function clave_de_cache(): string
    {
        $version = DB::table('migrations')->selectRaw('COUNT(*) as cuantas, COALESCE(MAX(id), 0) as ultima')->first();

        return 'asistente_ia:esquema:' . DB::connection()->getDatabaseName()
            . ':' . (int) $version->cuantas . ':' . (int) $version->ultima;
    }

    /**
     * LA DERIVACIÓN. Una sola consulta a `information_schema.columns` para toda la base, y de ahí
     * sale todo (ver derivar_de()).
     *
     * @return array<string, array<string, mixed>>
     */
    protected static function derivar(): array
    {
        return self::derivar_de(self::columnas_de_la_base());
    }

    /**
     * EL CATÁLOGO A PARTIR DE UN MAPA DE COLUMNAS: qué tablas tienen `user_id`, qué tablas existen
     * y tienen `id` (para las entidades y las relaciones), qué tablas tienen `name` y el tipo de
     * cada columna. derivar() es exactamente `derivar_de(columnas_de_la_base())`.
     *
     * Existe aparte para poder PROBAR la derivación con un esquema sintético. El test 59 le suma al
     * mapa real tablas que no existen —una sin `id`, una con una columna BLOB, un destino de
     * relación sin `id`— y verifica que las guardas las frenen. Crearlas de verdad no sirve: un
     * `CREATE TABLE` en MySQL hace commit implícito y rompe el `DatabaseTransactions` del test, y
     * una tabla temporal no aparece en `information_schema`. Por eso es PURA: no consulta la base
     * ni el caché; todo lo que sabe del esquema es el mapa que recibe.
     *
     * 🔴 SE LLAMA SOLO CON EL MAPA DE columnas_de_la_base() —o, en un test, con ese mapa más tablas
     * sintéticas—, NUNCA con un mapa armado con input del modelo o de un request. Los nombres de
     * tabla y de columna de la declaración terminan interpolados en SQL (CatalogoDeDatosIaHelper y
     * ResumenDeDatosIaHelper), y lo único que garantiza que salgan de `information_schema` o de una
     * constante de este archivo es que el mapa sale de acá.
     *
     * @param  array  $columnas  tabla => columna => info, con la forma de columnas_de_la_base()
     * @return array<string, array<string, mixed>>
     */
    public static function derivar_de(array $columnas): array
    {
        $curadas = array_merge(CatalogoDeDatosIaHelper::ENTIDADES, self::CURADAS_ADICIONALES);

        $catalogo = [];

        /*
         * 🔴 LOS TRES CAMINOS PREGUNTAN tabla_legible() ANTES DE DECLARAR: una tabla sin `id` no
         * entra ni como curada, ni como derivada, ni como hija, esté o no en TABLAS_EXCLUIDAS. El
         * motor cuenta, proyecta, ordena y pagina por `tabla.id`: declararla es ofrecerle al modelo
         * una consulta que revienta con `Unknown column` (29/9/2026: `article_compact_embeddings`,
         * 4.3.0). No saques la guarda porque "la tabla ya está en la lista negra": el esquema de un
         * cliente puede tener tablas que la lista no conoce. El detalle, en tabla_legible().
         */

        // Primero las curadas, en su orden: son las que el modelo ya conoce.
        foreach ($curadas as $entidad => $curada) {
            $tabla = self::tabla_de_la_curada($entidad, $columnas);

            if (is_null($tabla) || ! self::tabla_legible($tabla, $columnas)) {
                continue;
            }

            $catalogo[$entidad] = self::aplicar_override(self::derivada_de($tabla, $columnas), $curada, $columnas);
        }

        // Después el resto de las tablas con user_id, por orden alfabético.
        $tablas = array_keys($columnas);
        sort($tablas);

        foreach ($tablas as $tabla) {
            if (! isset($columnas[$tabla]['user_id']) || isset(self::TABLAS_EXCLUIDAS[$tabla])) {
                continue;
            }

            if (! self::tabla_legible($tabla, $columnas)) {
                continue;
            }

            $entidad = Str::singular($tabla);

            if (isset($catalogo[$entidad])) {
                continue;
            }

            $catalogo[$entidad] = self::derivada_de($tabla, $columnas);
        }

        // Y las hijas, que no tienen user_id propio.
        foreach (self::HIJAS as $entidad => $hija) {
            if (! self::tabla_legible($hija['tabla'], $columnas)) {
                continue;
            }

            $catalogo[$entidad] = self::declaracion_hija($entidad, $hija, $columnas);
        }

        return $catalogo;
    }

    /**
     * 🔴 SI EL MOTOR PUEDE LEER UNA TABLA: existe en el mapa y tiene columna `id`.
     *
     * CatalogoDeDatosIaHelper da por sentado que toda tabla que toca tiene `id`, y no por
     * descuido: cuenta el total con `count(DISTINCT tabla.id)` (consultar_datos), manda
     * `tabla.id as id` en cada fila (proyeccion / proyectar) porque es lo que permite encadenar con
     * otra consulta, desempata el orden por `id` y pagina sobre ese orden (traducir_orden), y del
     * lado de las relaciones filtra por nombre con `SELECT id FROM <destino>`
     * (condicion_por_nombre) y busca las etiquetas con `whereIn('id')` (etiquetas_de_relacion).
     * Una tabla sin `id` se puede declarar —figura en que_puedo_consultar y en los recursos MCP—,
     * pero consultar_datos sobre ella revienta, y recién cuando el modelo la pide. resumir_datos
     * andaría (cuenta con `COUNT(*)` y agrupa por campos, no toca el `id`), pero una entidad que se
     * puede sumar y no se puede listar confunde al modelo: queda afuera entera, a propósito.
     *
     * El caso que la trajo (29/9/2026): `article_compact_embeddings`, que entró con la 4.3.0 con
     * clave primaria `article_id`. Tenía `user_id`, así que se derivó como entidad, y cada
     * consultar_datos sobre ella volvía con `SQLSTATE[42S22]: Column not found: 1054 Unknown column
     * 'article_compact_embeddings.id'`. La conversación no se caía (AsistenteIaService atrapa la
     * excepción y se la pasa al modelo), pero la entidad figuraba como consultable y no lo era.
     *
     * ⚠️ POR QUÉ UNA GUARDA Y NO SOLO LA LISTA NEGRA. La tabla está en TABLAS_EXCLUIDAS, y eso
     * alcanzaría si el catálogo saliera de las migraciones. Pero sale del esquema REAL de cada
     * cliente, que puede tener tablas huérfanas que la base de testing no tiene (migraciones viejas
     * editadas, tablas que alguien creó y nadie borró), y entre una migración nueva y la próxima
     * corrida de los tests del asistente hay una ventana: la 4.3.0 salió por ahí. Lo que el motor no
     * puede leer no se declara, esté o no en la lista.
     *
     * Se usa en los tres caminos de derivar_de() (curadas, derivadas e hijas) y en relacion_para(),
     * para la tabla destino de una relación.
     *
     * @param  string  $tabla
     * @param  array   $columnas
     * @return bool
     */
    protected static function tabla_legible(string $tabla, array $columnas): bool
    {
        return isset($columnas[$tabla]['id']);
    }

    /**
     * Todas las columnas de la base conectada, agrupadas por tabla, en UNA consulta.
     *
     * ⚠️ Con MySQL 8 las columnas de `information_schema` vuelven en MAYÚSCULAS por PDO
     * (`TABLE_NAME`, no `table_name`): por eso van con alias explícito.
     *
     * Es pública para que un test pueda partir del mapa real y sumarle tablas sintéticas antes de
     * pasárselo a derivar_de().
     *
     * @return array<string, array<string, array<string, mixed>>>  tabla => columna => info
     */
    public static function columnas_de_la_base(): array
    {
        $filas = DB::table('information_schema.columns')
            ->where('table_schema', DB::connection()->getDatabaseName())
            ->orderBy('table_name')
            ->orderBy('ordinal_position')
            ->get([
                DB::raw('table_name as tabla'),
                DB::raw('column_name as columna'),
                DB::raw('data_type as tipo_dato'),
                DB::raw('column_type as tipo_columna'),
                DB::raw('ordinal_position as posicion'),
                DB::raw('is_nullable as admite_nulo'),
            ]);

        $columnas = [];

        foreach ($filas as $fila) {
            $columnas[(string) $fila->tabla][(string) $fila->columna] = [
                'tipo_dato'    => strtolower((string) $fila->tipo_dato),
                'tipo_columna' => strtolower((string) $fila->tipo_columna),
                'posicion'     => (int) $fila->posicion,
                'admite_nulo'  => strtoupper((string) $fila->admite_nulo) === 'YES',
            ];
        }

        return $columnas;
    }

    /**
     * La tabla de una entidad curada: el plural del nombre (la convención de Eloquent), verificado
     * contra el esquema.
     *
     * @param  string  $entidad
     * @param  array   $columnas
     * @return string|null
     */
    protected static function tabla_de_la_curada(string $entidad, array $columnas)
    {
        $tabla = Str::plural($entidad);

        return isset($columnas[$tabla]) ? $tabla : null;
    }

    /**
     * La declaración derivada de una tabla: todos sus campos menos los sensibles, los binarios y
     * `user_id`, con tipo, etiqueta, relaciones por convención y condiciones fijas.
     *
     * @param  string  $tabla
     * @param  array   $columnas
     * @return array<string, mixed>
     */
    protected static function derivada_de(string $tabla, array $columnas): array
    {
        $campos = [];
        $relaciones = [];

        foreach ($columnas[$tabla] as $columna => $info) {
            if (! self::columna_visible($columna, $tabla, $info)) {
                continue;
            }

            $campo = self::campo_derivado($tabla, $columna, $info, $columnas);

            if (isset($campo['relacion'])) {
                $clave = self::clave_de_relacion($columna, $columnas[$tabla], $relaciones);
                $relaciones[$clave] = array_merge($campo['relacion'], ['columna_id' => $columna]);
                unset($campo['relacion']);
            }

            $campos[$columna] = $campo;
        }

        $condiciones = self::condiciones_fijas_de($tabla, $columnas);

        $declaracion = [
            'entidad'           => Str::singular($tabla),
            'tabla'             => $tabla,
            'etiqueta'          => str_replace('_', ' ', $tabla),
            'descripcion'       => 'Los registros de "' . str_replace('_', ' ', $tabla) . '". Entidad derivada del esquema: los nombres de los campos son los de la base, sin descripcion curada.',
            'curada'            => false,
            'modulo'            => self::modulo_de($tabla),
            'columna_dueno'     => 'user_id',
            'padre'             => null,
            'campos'            => $campos,
            'relaciones'        => $relaciones,
            'condiciones_fijas' => $condiciones,
        ];

        return self::cerrar_declaracion($declaracion);
    }

    /**
     * Un campo derivado de una columna: tipo por DATA_TYPE / COLUMN_TYPE, etiqueta por diccionario
     * y relación por convención cuando es un `*_id` entero.
     *
     * @param  string  $tabla
     * @param  string  $columna
     * @param  array   $info
     * @param  array   $columnas
     * @return array<string, mixed>
     */
    protected static function campo_derivado(string $tabla, string $columna, array $info, array $columnas): array
    {
        $campo = [
            'tipo'     => self::tipo_de($info['tipo_dato'], $info['tipo_columna']),
            'etiqueta' => self::etiqueta_de($columna),
            'columna'  => $tabla . '.' . $columna,
        ];

        // Un enum le dice al modelo qué valores existen: sin esto filtra por "activo" donde la base
        // dice 'active'.
        if ($info['tipo_dato'] === 'enum') {
            $campo['valores'] = self::valores_del_enum($info['tipo_columna']);
        }

        if ($campo['tipo'] === 'number' && substr($columna, -3) === '_id') {
            $relacion = self::relacion_para($columna, $columnas);

            if (! is_null($relacion)) {
                $campo['tipo'] = 'search';
                $campo['relacion'] = $relacion;
            }
        }

        return $campo;
    }

    /**
     * Si una columna puede volverse un campo derivado. Es la única puerta: la usan derivada_de() y
     * declaracion_hija(), así que vale para toda columna que se lee del esquema, sea de una
     * derivada, de una curada o de una hija. Lo que una curada o una hija declara A MANO (sus
     * `campos`, `campos_del_padre`) no pasa por acá: lo escribió alguien, y el test 59 verifica
     * contra el esquema que ningún campo del catálogo sea una columna binaria.
     *
     * No pueden: `id` y `user_id` (el id viaja siempre y el user_id es el scope), las de
     * COLUMNAS_EXCLUIDAS_POR_TABLA, las binarias por TIPO (TIPOS_BINARIOS) y las que caen en
     * COLUMNAS_SENSIBLES por nombre.
     *
     * @param  string  $columna
     * @param  string  $tabla
     * @param  array   $info     la de columnas_de_la_base(): acá importa `tipo_dato`
     * @return bool
     */
    protected static function columna_visible(string $columna, string $tabla, array $info): bool
    {
        if ($columna === 'user_id' || $columna === 'id') {
            return false;
        }

        if (isset(self::COLUMNAS_EXCLUIDAS_POR_TABLA[$tabla][$columna])) {
            return false;
        }

        // 🔴 Por tipo, no por nombre: un BLOB vacía el tool_result entero (ver TIPOS_BINARIOS).
        if (isset($info['tipo_dato']) && in_array($info['tipo_dato'], self::TIPOS_BINARIOS, true)) {
            return false;
        }

        return preg_match(self::COLUMNAS_SENSIBLES, $columna) !== 1;
    }

    /**
     * El tipo del vocabulario del asistente para un tipo de MySQL.
     *
     * @param  string  $tipo_dato     DATA_TYPE (int, varchar, ...)
     * @param  string  $tipo_columna  COLUMN_TYPE (tinyint(1), decimal(12,2), enum(...), ...)
     * @return string
     */
    public static function tipo_de(string $tipo_dato, string $tipo_columna): string
    {
        if ($tipo_columna === 'tinyint(1)') {
            return 'checkbox';
        }

        if (in_array($tipo_dato, ['tinyint', 'smallint', 'mediumint', 'int', 'bigint', 'decimal', 'float', 'double'], true)) {
            return 'number';
        }

        if (in_array($tipo_dato, ['date', 'datetime', 'timestamp'], true)) {
            return 'date';
        }

        if (in_array($tipo_dato, ['text', 'mediumtext', 'longtext', 'json'], true)) {
            return 'textarea';
        }

        return 'text';
    }

    /**
     * @param  string  $columna
     * @return string
     */
    public static function etiqueta_de(string $columna): string
    {
        if (isset(self::ETIQUETAS[$columna])) {
            return self::ETIQUETAS[$columna];
        }

        return str_replace('_', ' ', $columna);
    }

    /**
     * Los valores de un `enum('a','b')` de MySQL.
     *
     * @param  string  $tipo_columna
     * @return array<int, string>
     */
    protected static function valores_del_enum(string $tipo_columna): array
    {
        if (preg_match_all("/'((?:[^'\\\\]|\\\\.)*)'/", $tipo_columna, $coincidencias) === false) {
            return [];
        }

        return array_map(function ($valor) {
            return str_replace("\\'", "'", $valor);
        }, $coincidencias[1]);
    }

    /**
     * LA RELACIÓN DE UNA COLUMNA `*_id`, por convención.
     *
     *   1. `moneda_id` → etiquetas fijas (ver ETIQUETAS_DE_MONEDA).
     *   2. RELACIONES_POR_CONVENCION, por nombre exacto de columna, si la tabla existe, tiene `id` y
     *      tiene el campo.
     *   3. `x_id` → tabla `Str::plural('x')` si existe en el esquema y tiene columnas `id` y `name`.
     *
     * El chequeo de existencia va contra el mapa de `information_schema` que ya se trajo, que es
     * exactamente lo que `Schema::hasTable` consultaría, sin una consulta por columna.
     *
     * 🔴 LA TABLA DESTINO TIENE QUE TENER `id` (tabla_legible()). Una relación se usa de dos formas
     * y las dos van por `id`: el filtro por nombre arma `x_id IN (SELECT id FROM <destino> WHERE
     * ...)` (CatalogoDeDatosIaHelper::condicion_por_nombre) y las etiquetas de la respuesta se
     * buscan con `whereIn('id', ...)` (etiquetas_de_relacion). Contra un destino sin `id` las dos
     * revientan con `Unknown column`, así que no hay relación: el campo queda `number`, que es lo
     * que es (misión catalogo-ia-tablas-sin-id, 29/9/2026).
     *
     * `con_user_id` dice si la tabla destino está scopeada por dueño: el filtro por nombre lo usa
     * para no matchear un rubro de OTRO comercio que se llame igual.
     *
     * @param  string  $columna
     * @param  array   $columnas
     * @return array<string, mixed>|null
     */
    public static function relacion_para(string $columna, array $columnas)
    {
        if ($columna === 'moneda_id') {
            return ['tabla' => null, 'campo' => null, 'etiquetas_fijas' => self::ETIQUETAS_DE_MONEDA, 'con_user_id' => false];
        }

        if (isset(self::RELACIONES_POR_CONVENCION[$columna])) {
            $fija = self::RELACIONES_POR_CONVENCION[$columna];

            if (! self::tabla_legible($fija['tabla'], $columnas) || ! isset($columnas[$fija['tabla']][$fija['campo']])) {
                return null;
            }

            return [
                'tabla'       => $fija['tabla'],
                'campo'       => $fija['campo'],
                'con_user_id' => isset($columnas[$fija['tabla']]['user_id']),
            ];
        }

        $destino = Str::plural(substr($columna, 0, -3));

        if (! self::tabla_legible($destino, $columnas) || ! isset($columnas[$destino]['name'])) {
            return null;
        }

        return [
            'tabla'       => $destino,
            'campo'       => 'name',
            'con_user_id' => isset($columnas[$destino]['user_id']),
        ];
    }

    /**
     * Cómo se llama la etiqueta de una relación derivada en la respuesta: la columna sin `_id`
     * (`client_id` → `client`), y con el sufijo `_nombre` si ese nombre ya es una columna de la
     * tabla (`clients.address` existe al lado de `clients.address_id`) o ya es otra relación.
     *
     * @param  string  $columna
     * @param  array   $columnas_de_la_tabla
     * @param  array   $relaciones_ya_armadas
     * @return string
     */
    protected static function clave_de_relacion(string $columna, array $columnas_de_la_tabla, array $relaciones_ya_armadas): string
    {
        $clave = substr($columna, 0, -3);

        if (isset($columnas_de_la_tabla[$clave]) || isset($relaciones_ya_armadas[$clave])) {
            $clave .= '_nombre';
        }

        return $clave;
    }

    /**
     * Las condiciones fijas de una tabla: `deleted_at IS NULL` si tiene la columna, solo activos
     * para artículos, sin consolidaciones para ventas (la misma condición que
     * Sale::scopeSoloVentasReales, en SQL).
     *
     * @param  string  $tabla
     * @param  array   $columnas
     * @return array<int, array<string, string>>
     */
    protected static function condiciones_fijas_de(string $tabla, array $columnas): array
    {
        $condiciones = [];

        if (isset($columnas[$tabla]['deleted_at'])) {
            $condiciones[] = ['sql' => $tabla . '.deleted_at IS NULL', 'texto' => 'solo registros no borrados'];
        }

        if ($tabla === 'articles') {
            $condiciones[] = ['sql' => "articles.status = 'active'", 'texto' => 'solo articulos activos (los pausados y los borrados no aparecen)'];
        }

        // Lo que el vendedor canceló en Vender (fue un error) nunca le llega al asistente.
        if ($tabla === 'unmet_demands') {
            $condiciones[] = ['sql' => 'unmet_demands.canceled_at IS NULL', 'texto' => 'sin los que el vendedor canceló'];
        }

        if ($tabla === 'sales') {
            $condiciones[] = [
                'sql'   => '(sales.is_consolidacion_facturacion IS NULL OR sales.is_consolidacion_facturacion = 0)',
                'texto' => 'sin las ventas contenedoras de consolidacion AFIP (agrupan otras ventas ya contadas)',
            ];
        }

        return $condiciones;
    }

    /**
     * @param  string  $tabla
     * @return string
     */
    public static function modulo_de(string $tabla): string
    {
        foreach (self::MODULOS as $modulo => $tablas) {
            if (in_array($tabla, $tablas, true)) {
                return $modulo;
            }
        }

        return 'otros';
    }

    /**
     * LOS OVERRIDES: la curada manda en descripción, etiqueta, etiquetas de campos y relaciones;
     * la derivada aporta los campos que la curada no declaró.
     *
     * Los campos curados van primero y en su orden, y son los que viajan por defecto (el test
     * viejo de proyección fija exactamente esas claves). Los derivados que faltaban quedan
     * declarados —se filtra, se ordena y se agrupa por ellos, y se piden con `campos`— pero no
     * viajan si nadie los pide: una fila de `article` con sus ochenta columnas es justo lo que la
     * proyección declarada vino a evitar.
     *
     * @param  array  $derivada
     * @param  array  $curada
     * @param  array  $columnas
     * @return array<string, mixed>
     */
    protected static function aplicar_override(array $derivada, array $curada, array $columnas): array
    {
        $campos = [];

        foreach ($curada['campos'] as $nombre => $campo_curado) {
            $base = isset($derivada['campos'][$nombre]) ? $derivada['campos'][$nombre] : ['columna' => $derivada['tabla'] . '.' . $nombre];

            $campos[$nombre] = array_merge($base, [
                'tipo'        => $campo_curado['tipo'],
                'etiqueta'    => $campo_curado['etiqueta'],
                'por_defecto' => true,
            ]);
        }

        foreach ($derivada['campos'] as $nombre => $campo) {
            if (isset($campos[$nombre])) {
                continue;
            }

            $campo['por_defecto'] = false;
            $campos[$nombre] = $campo;
        }

        // Las relaciones curadas mandan; las derivadas entran solo sobre columnas que la curada no
        // relacionó (y sin pisar una clave curada).
        $relaciones = [];

        foreach ($curada['relaciones'] as $clave => $relacion) {
            $relaciones[$clave] = array_merge($relacion, [
                'con_user_id' => isset($columnas[$relacion['tabla']]['user_id']),
            ]);
        }

        $columnas_relacionadas = array_column($relaciones, 'columna_id');

        foreach ($derivada['relaciones'] as $clave => $relacion) {
            if (in_array($relacion['columna_id'], $columnas_relacionadas, true) || isset($relaciones[$clave])) {
                continue;
            }

            $relaciones[$clave] = $relacion;
        }

        $derivada['etiqueta']    = $curada['etiqueta'];
        $derivada['descripcion'] = $curada['descripcion'];
        $derivada['curada']      = true;
        $derivada['campos']      = $campos;
        $derivada['relaciones']  = $relaciones;

        return self::cerrar_declaracion($derivada);
    }

    /**
     * La declaración de una entidad hija: los campos propios derivados de su tabla más los del
     * padre con nombre propio, las relaciones de las dos mitades por convención, y el scope por
     * el padre (o por `columna_dueno` cuando no hay padre, como `empleado`).
     *
     * @param  string  $entidad
     * @param  array   $hija
     * @param  array   $columnas
     * @return array<string, mixed>
     */
    protected static function declaracion_hija(string $entidad, array $hija, array $columnas): array
    {
        $tabla = $hija['tabla'];
        $campos = [];
        $relaciones = [];

        $solo = isset($hija['solo_campos']) ? $hija['solo_campos'] : null;

        /*
         * Los campos del padre van PRIMERO: son los que dan contexto a la fila (de qué venta, de
         * qué fecha, de qué cliente) y, si la tabla propia tuviera más columnas que el tope por
         * defecto, son los que no pueden quedar afuera.
         */
        if (isset($hija['campos_del_padre'])) {
            foreach ($hija['campos_del_padre'] as $nombre => $campo) {
                if ($campo['tipo'] === 'search') {
                    $relacion = self::relacion_para($nombre, $columnas);

                    if (is_null($relacion)) {
                        $campo['tipo'] = 'number';
                    } else {
                        $clave = self::clave_de_relacion($nombre, $columnas[$tabla], $relaciones);
                        $relaciones[$clave] = array_merge($relacion, ['columna_id' => $nombre]);
                    }
                }

                $campos[$nombre] = $campo;
            }
        }

        /*
         * Los campos calculados van JUSTO DESPUÉS de los del padre, y eso no es cosmético: son los
         * únicos campos de plata de un renglón, y `cerrar_declaracion()` corta los por defecto en
         * TOPE_COLUMNAS_POR_DEFECTO. `article_sale` ya tenía treinta campos entre los del padre y
         * los propios: declarados al final, `importe` no habría viajado sin pedirlo.
         */
        if (isset($hija['campos_calculados'])) {
            foreach ($hija['campos_calculados'] as $nombre => $calculado) {
                if (isset($campos[$nombre])) {
                    /*
                     * La tabla ya tiene una columna real con ese nombre: gana la real, porque es un
                     * dato y esto es una cuenta. Es un error de programación de este archivo, no
                     * algo que pueda pasar en runtime; el test 40 lo denuncia pidiendo que cada
                     * campo calculado declarado esté y esté marcado `calculado`.
                     */
                    continue;
                }

                $campos[$nombre] = [
                    'tipo'      => 'number',
                    'etiqueta'  => $calculado['etiqueta'],
                    'expresion' => $calculado['expresion'],
                    'calculado' => true,
                ];
            }
        }

        foreach ($columnas[$tabla] as $columna => $info) {
            if (! self::columna_visible($columna, $tabla, $info) || isset($campos[$columna])) {
                continue;
            }

            if (! is_null($solo) && ! in_array($columna, $solo, true)) {
                continue;
            }

            if (isset($hija['padre']) && $columna === $hija['padre']['columna_local']) {
                // El id del padre viaja como número: es lo que permite encadenar con la entidad padre.
                $campos[$columna] = [
                    'tipo'     => 'number',
                    'etiqueta' => 'id de ' . str_replace('_', ' ', Str::singular($hija['padre']['tabla'])),
                    'columna'  => $tabla . '.' . $columna,
                ];
                continue;
            }

            $campo = self::campo_derivado($tabla, $columna, $info, $columnas);

            if (isset($hija['etiquetas'][$columna])) {
                $campo['etiqueta'] = $hija['etiquetas'][$columna];
            }

            if (isset($campo['relacion'])) {
                $clave = self::clave_de_relacion($columna, $columnas[$tabla], $relaciones);
                $relaciones[$clave] = array_merge($campo['relacion'], ['columna_id' => $columna]);
                unset($campo['relacion']);
            }

            $campos[$columna] = $campo;
        }

        $declaracion = [
            'entidad'           => $entidad,
            'tabla'             => $tabla,
            'etiqueta'          => $hija['etiqueta'],
            'descripcion'       => $hija['descripcion'],
            'curada'            => true,
            'modulo'            => $hija['modulo'],
            'columna_dueno'     => isset($hija['columna_dueno']) ? $hija['columna_dueno'] : 'user_id',
            'padre'             => isset($hija['padre']) ? $hija['padre'] : null,
            'campos'            => $campos,
            'relaciones'        => $relaciones,
            'condiciones_fijas' => $hija['condiciones_fijas'],
        ];

        if (isset($hija['bandera_en_dolares']) && isset($campos[$hija['bandera_en_dolares']['campo']])) {
            $declaracion['bandera_en_dolares'] = $hija['bandera_en_dolares'];
        }

        return self::cerrar_declaracion($declaracion);
    }

    /**
     * Lo que toda declaración lleva al final: la lista de campos por defecto y los omitidos.
     *
     * Para una derivada sin override, los campos por defecto son los primeros
     * TOPE_COLUMNAS_POR_DEFECTO por orden ordinal; el resto va en `campos_omitidos`.
     *
     * @param  array  $declaracion
     * @return array<string, mixed>
     */
    protected static function cerrar_declaracion(array $declaracion): array
    {
        $por_defecto = [];
        $omitidos = [];

        $hay_marcas = false;

        foreach ($declaracion['campos'] as $nombre => $campo) {
            if (isset($campo['por_defecto'])) {
                $hay_marcas = true;
                break;
            }
        }

        $cuantos = 0;

        foreach ($declaracion['campos'] as $nombre => $campo) {
            if ($hay_marcas) {
                if (! empty($campo['por_defecto'])) {
                    $por_defecto[] = $nombre;
                } else {
                    $omitidos[] = $nombre;
                }

                continue;
            }

            if ($cuantos < self::TOPE_COLUMNAS_POR_DEFECTO) {
                $por_defecto[] = $nombre;
                $cuantos++;
            } else {
                $omitidos[] = $nombre;
            }
        }

        $declaracion['campos_por_defecto'] = $por_defecto;
        $declaracion['campos_omitidos'] = $omitidos;

        return $declaracion;
    }

    /**
     * Si una entidad tiene un campo `moneda_id` (propio o del padre): la agregación avisa cuando
     * hay registros en otra moneda.
     *
     * @param  array  $declaracion
     * @return bool
     */
    public static function tiene_moneda(array $declaracion): bool
    {
        return isset($declaracion['campos']['moneda_id']);
    }

    /**
     * Si un campo `checkbox` de la entidad marca, POR REGISTRO, que su plata está en otra moneda
     * (hoy solo `article_provider_order.cost_in_dollars`): la agregación avisa igual que con
     * `moneda_id`, porque esa marca no es la moneda del comprobante y `en_otra_moneda` no la ve.
     *
     * @param  array  $declaracion
     * @return array<string, string>|null
     */
    public static function bandera_en_dolares(array $declaracion)
    {
        return isset($declaracion['bandera_en_dolares']) ? $declaracion['bandera_en_dolares'] : null;
    }

    /**
     * Si un campo de una declaración es calculado (una expresión SQL declarada acá, no una columna).
     *
     * @param  array   $declaracion
     * @param  string  $campo
     * @return bool
     */
    public static function es_calculado(array $declaracion, string $campo): bool
    {
        return isset($declaracion['campos'][$campo]['calculado']) && $declaracion['campos'][$campo]['calculado'] === true;
    }

    /**
     * Los `moneda_id` que son pesos, para el aviso de otra moneda (RecolectorBase::MONEDAS_PESOS
     * más null, que se trata aparte en SQL).
     *
     * @return array<int, int>
     */
    public static function monedas_pesos(): array
    {
        return RecolectorBase::MONEDAS_PESOS;
    }
}
