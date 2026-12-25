<?php

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

// Route::get('user', 'CommonLaravel\AuthController@get_user');

// Route::middleware('auth:sanctum')->get('/user', 'CommonLaravel\AuthController@get_user');

// Route::middleware(['set.user.database'])->group(function() {
// Route::middleware(['set.user.database', 'auth:sanctum'])->group(function() {
Route::middleware(['auth:sanctum', \App\Http\Middleware\DiagnosticoConexion::class])->group(function() {

    Route::get('vender/cotizaciones-articulos', 'CotizacionPorArticuloController@index');

    Route::get('diagnostico-conexion/config', 'DiagnosticoConexionController@configuracion')->middleware('throttle:20,1');
    Route::post('diagnostico-conexion/eventos', 'DiagnosticoConexionController@eventos')->middleware('throttle:10,1');

    // Ficha de producto por código de barras (GTIN) con IA. Misión agentes-ia-extension-unica
    // (22/10/2026): exige la extensión `agentes_ia` (403 sin ella; nunca 404, que el admin lee como
    // «versión vieja»).
    Route::middleware('check_extencion_empresa:agentes_ia')->group(function () {
        Route::post('article-enrichments', 'ProductEnrichmentController@store')->middleware('throttle:20,1');
        Route::get('article-enrichments/{uuid}', 'ProductEnrichmentController@show');
        Route::delete('article-enrichments/{uuid}', 'ProductEnrichmentController@destroy');
    });

    /*
        Todos los catalogos del arranque en UNA sola respuesta (mision 41, 12/8/2026). Reemplaza a
        ~70 requests que la SPA dispara una detras de otra al iniciar sesion.

        🔴 ES POST Y NO GET, A PROPOSITO. Son cerca de 70 nombres de modelo: una query string con
        todos queda cerca del limite de largo de URL de algunos proxies, y el dia que se pase nadie
        lo va a ver como "URL demasiado larga" sino como catalogos que no cargan en un cliente y si
        en otro. No lo cambies a GET. Si te molesta que un POST no sea cacheable: este endpoint no
        se cachea por diseno --se decidio dejar la cache para despues, ver el alcance de la mision--.

        Va adentro de este mismo grupo de middleware que los endpoints individuales, y no en otro:
        cada modelo se resuelve llamando al index() real de su controller, asi que los filtros por
        usuario y por permisos tienen que estar puestos igual que para ellos.
    */
    Route::post('recursos-iniciales', 'RecursosInicialesController@index');

    /*
        Eventos de UX de la demo (mision 50). Va adentro de este grupo porque el grupo 'api' ya
        trae DemoSessionVigente, que es el que corta el acceso cuando el turno del lead termino.

        Responde 204 y no 403 cuando la sesion no es de demo: este mismo empresa-spa se despliega
        en las instancias de los ~40 clientes reales.
    */
    Route::post('demo/evento', 'DemoEventoController@store');

    /*
        El plan de la demo para el panel lateral del lead (mision 51). Mismo criterio que el
        endpoint de arriba: 204 mudo fuera de una sesion de demo, sin tocar la base.
    */
    Route::get('demo/plan', 'DemoPlanController@index');

    Route::get('demo/chat', 'DemoChatController@index');
    Route::post('demo/chat/iniciar', 'DemoChatController@iniciar')->middleware('throttle:30,1');
    Route::post('demo/chat/mensajes', 'DemoChatController@mensaje')->middleware('throttle:30,1');
    Route::post('demo/chat/videos/progreso', 'DemoChatController@progreso')->middleware('throttle:120,1');
    Route::post('demo/chat/videos/omitir', 'DemoChatController@omitir')->middleware('throttle:30,1');
    Route::post('demo/chat/videos/seleccionar', 'DemoChatController@seleccionar')->middleware('throttle:30,1');

    /*
        Heartbeat de la demo (mision `demo-sesion-magic-link-no-expira`, 4/9/2026). El SPA le
        pega cada 5 minutos mientras el panel esta montado, solo para que el request pase por
        `StartSession` y la sesion general de Laravel no se enfrie si el lead pasa un rato
        largo sin generar otro request (por ejemplo, mirando un video). No persiste nada:
        el efecto que importa lo hace Laravel solo, con que la ruta este en este grupo
        autenticado alcanza. Tiene que quedar ADENTRO de este grupo, no afuera: fuera de
        sesion no tocaria la cookie y no serviria para nada.
    */
    Route::post('demo/heartbeat', 'DemoEventoController@heartbeat');
    /*
        Prueba gratuita de 7 días (misión prueba-experiencia-empresa, 3/11/2026): el estado que el Listado
        vuelve a pedir después de importar, y la marca del modal de primer ingreso. Fuera del modo prueba
        contestan `{prueba: null}` sin escribir nada: este SPA se despliega en los ~40 clientes reales.
    */
    Route::get('prueba/estado', 'PruebaController@estado');
    Route::post('prueba/modal-visto', 'PruebaController@modal_visto');
    Route::post('prueba/primer-recorrido/progreso', 'PruebaController@primer_recorrido_progreso')->middleware('throttle:30,1');
    Route::get('prueba/chat', 'PruebaChatController@index');
    Route::post('prueba/chat/trasladar', 'PruebaChatController@trasladar')->middleware('throttle:30,1');
    Route::post('prueba/chat/iniciar', 'PruebaChatController@iniciar')->middleware('throttle:30,1');
    Route::post('prueba/chat/mensajes', 'PruebaChatController@mensaje')->middleware('throttle:30,1');
    Route::get('implementacion', 'ImplementacionController@index');
    Route::post('implementacion/{id}/visto', 'ImplementacionController@visto');
    Route::post('implementacion/{id}/aprobar', 'ImplementacionController@aprobar');
    Route::post('prueba/simular-agente', 'PruebaController@simular_agente')
        ->name('prueba.simular-agente')
        ->middleware(['check_extencion_empresa:agentes_ia', 'throttle:prueba-simular-agente']);

    // CommonLaravel
    // ----------------------------------------------------------------------------------------------------
    // Generals
    Route::post('search/{model_name}/{_filters?}/{paginate?}', 'CommonLaravel\SearchController@search');
    Route::post('search-from-modal/{model_name}', 'CommonLaravel\SearchController@searchFromModal');
    // Buscador general unificado (view-header): OR entre props propias + relaciones + AND de filtros extra.
    Route::post('global-search/{model_name}', 'CommonLaravel\SearchController@globalSearch');
    Route::post('search/save-if-not-exist/{model_name}/{propertye}/{query}', 'CommonLaravel\SearchController@saveIfNotExist');
    // Excel de ventas fidedigno a la pantalla: recibe el estado completo del filtro por POST.
    Route::post('sales/excel/export', 'SaleController@excel_export_view');
    Route::post('sales/excel/breakdown-export', 'SaleController@excel_breakdown_export_view');
    Route::get('previus-day/{model_name}/{index}/{date_param?}', 'CommonLaravel\PreviusDayController@previusDays');
    Route::get('previus-next/{model_name}/{index}', 'CommonLaravel\PreviusNextController@previusNext');
    Route::get('previus-next-index/{model_name}/{id}', 'CommonLaravel\PreviusNextController@getIndexPreviusNext');
    /* Abre un modelo por id, en una sola request. Reemplaza al par indice + posicion de arriba. */
    Route::get('previus-next-by-id/{model_name}/{id}', 'CommonLaravel\PreviusNextController@byId');
    Route::put('update/{model_name}', 'CommonLaravel\UpdateController@update');
    Route::put('delete/{model_name}', 'CommonLaravel\DeleteController@delete');

    // Papelera
    Route::get('papelera/{model_name}', 'PapeleraController@index');
    Route::put('papelera/restaurar/{model_name}/{model_id}', 'PapeleraController@restaurar');
    Route::post('papelera/restaurar-lote/{model_name}', 'PapeleraController@restaurar_lote');
    Route::post('papelera/restaurar-filtrados/{model_name}', 'PapeleraController@restaurar_filtrados');
    
    // User
    Route::get('user', 'CommonLaravel\AuthController@get_user');
    // Aviso de actualización del sistema (misión aviso-actualizacion-sistema, 25/11/2026, contrato §4.3):
    // `estado` es el polling de 60 s del SPA (registra la presencia de la computadora) y `respuesta` el
    // Aceptar / "Ahora no" del pedido de OK. Con el sistema bloqueado ni llegan: el middleware ya contestó la marca.
    Route::get('actualizacion-del-sistema/estado', 'ActualizacionDelSistemaController@estado');
    Route::post('actualizacion-del-sistema/respuesta', 'ActualizacionDelSistemaController@respuesta');
    // Candado de sesión por pestaña (misión candado-sesion-por-pestana, 19/9/2026): la pestaña
    // nueva que perdió el candado estricto (get_user() respondió 403 con
    // misma_sesion_otra_pestana: true) lo reclama sin volver a pedir credenciales -ya hay
    // sesión Laravel válida por la cookie de este mismo navegador-.
    Route::post('session-lock/forzar-pestana', 'CommonLaravel\AuthController@forzar_pestana');
    // Preferencias de UI del chat con el asistente de IA (misión chat-ia-y-modulo-ia). Misma
    // familia que set-dark-mode: es una preferencia POR PERSONA (Auth::user()) y va acá, fuera
    // del gate de la extensión — el gate protege los DATOS del chat, no una coordenada de pantalla.
    // 🔴 Tiene que registrarse ANTES de `user/{id}`: las rutas se matchean en orden de registro
    // y esta tiene dos segmentos, igual que la del comodín — abajo de `user/{id}`, el PUT caería
    // en UserController@update con id = "set-chat-ia-preferencias" (set-dark-mode zafa solo
    // porque sus tres segmentos no calzan en el comodín de dos).
    Route::put('user/set-chat-ia-preferencias', 'UserController@set_chat_ia_preferencias');
    // Tres segmentos: una API vieja debe dar 404, nunca entrar al PUT user/{id} del perfil.
    Route::put('user/current-acount/consulta', 'UserController@set_current_acount_consulta');
    // Impresora del Ticket 2.0. Misma familia que las dos de arriba: preferencia POR PERSONA,
    // y con la misma trampa del orden — dos segmentos, así que abajo de `user/{id}` caería en
    // UserController@update con id = "set-impresora".
    Route::put('user/set-impresora', 'UserController@set_impresora');

    // Configuración del asistente de IA y consumo del plan, POR DUEÑO (misión
    // foto-sucursal-y-asistente-configurable). Mismo gate que el chat: la extensión agentes_ia
    // y solo el dueño (solo_el_dueno_ia); auth:sanctum ya lo pone el grupo de arriba.
    // 🔴 `user/asistente-config` va ANTES de `user/{id}` por la misma trampa del orden que
    // set-chat-ia-preferencias: son dos segmentos y abajo del comodín el PUT caería en
    // UserController@update con id = "asistente-config". `mi-consumo-ia` no tiene ese problema
    // (es de un solo segmento propio), pero comparte el mismo gate, así que va en el mismo grupo.
    Route::middleware(['check_extencion_empresa:agentes_ia', 'solo_el_dueno_ia'])->group(function () {
        Route::get('user/asistente-config', 'AsistenteConfigController@show');
        Route::put('user/asistente-config', 'AsistenteConfigController@update');
        Route::get('mi-consumo-ia', 'AsistenteConfigController@mi_consumo');
        // Detalle en dólares del consumo del plan (misión config-asistente-consumo-plan): saldo, rubros y listas. Sólo
        // lectura y sin tarifas; `mi-consumo-ia/detalle` tiene dos segmentos propios, no choca con `mi-consumo-ia`.
        Route::get('mi-consumo-ia/detalle', 'AsistenteConfigController@mi_consumo_detalle');
    });

    // Acceso a datos para tableros externos (mision api-datos-tableros, f2): la ADMINISTRACION de las claves, desde la
    // pantalla "Tableros externos". Cookie del sistema (auth:sanctum: ninguna clave MCP ni de datos pasa), extension
    // `api_datos` y solo el dueño o un administrador. Solo se puede listar, ver el catalogo, crear y revocar: no hay
    // edicion. `datasets` va ANTES de `{id}`. El endpoint de datos en si esta al final de este archivo, fuera de sanctum.
    Route::middleware(['check_extencion_empresa:api_datos', 'solo_el_dueno_ia'])->group(function () {
        Route::get('data-api-keys/datasets', 'DataApiKeyController@datasets');
        Route::get('data-api-keys', 'DataApiKeyController@index');
        Route::post('data-api-keys', 'DataApiKeyController@store');
        Route::delete('data-api-keys/{id}', 'DataApiKeyController@destroy');
    });

    // Agente de impresion: lo que consume el SPA. El agente en si tiene su propio grupo mas abajo,
    // fuera de sanctum, porque es un programa y no una persona con sesion.
    Route::post('print-agents/codigo', 'PrintAgentController@codigo');
    Route::get('print-agents', 'PrintAgentController@index');
    Route::delete('print-agents/{id}', 'PrintAgentController@destroy');
    Route::post('print-jobs', 'PrintAgentController@store_job');
    Route::get('print-jobs/{id}', 'PrintAgentController@show_job');
    Route::put('user/{id}', 'UserController@update')->middleware('solo_administrador');
    Route::put('user-password', 'CommonLaravel\UserController@updatePassword');
    Route::post('user/last-activity', 'CommonLaravel\UserController@setLastActivity');
    Route::put('user/set_eliminar_articulos_offline/{user_id}/{value}', 'UserController@set_eliminar_articulos_offline');
    Route::put('user/set-img-auto-timeout/{value}', 'UserController@set_img_auto_timeout');
    Route::put('user/set-dark-mode/{value}', 'UserController@set_dark_mode');



    // Configuración de layout del módulo de vender por usuario
    Route::put('user-configuration/vender-layout', 'UserConfigurationController@updateVenderLayout');

    // Atajos de teclado configurables del módulo Vender (por usuario autenticado)
    Route::get('vender-keyboard-shortcut', 'VenderKeyboardShortcutController@show');
    Route::put('vender-keyboard-shortcut', 'VenderKeyboardShortcutController@update');

    // Horarios comerciales del negocio (ABM > Horarios): leer, cualquier usuario del negocio; guardar, el dueño o un
    // administrador (lo valida el controlador). No exige la extensión de IA.
    Route::get('business-hours', 'BusinessHoursSettingsController@show');
    Route::put('business-hours', 'BusinessHoursSettingsController@update');

    // Employee
    // Va antes del resource, igual que budget/{id}/duplicate.
    Route::post('employee/{id}/duplicate', 'CommonLaravel\EmployeeController@duplicate');
    Route::resource('employee', 'CommonLaravel\EmployeeController');

    // Permissions
    Route::get('permission', 'CommonLaravel\PermissionController@index');

    // Extencions
    Route::get('extencion', 'CommonLaravel\ExtencionController@index');

    // Images
    Route::post('set-image/{prop}', 'CommonLaravel\ImageController@setImage');
    Route::delete('delete-image-prop/{model_name}/{id}/{prop_name}', 'CommonLaravel\ImageController@deleteImageProp');
    Route::delete('delete-image-model/{model_name}/{model_id}/{image_id}', 'CommonLaravel\ImageController@deleteImageModel');

    // Error
    Route::post('error', 'CommonLaravel\ErrorController@store');

    // ----------------------------------------------------------------------------------------------------


    Route::get('online-configuration', 'OnlineConfigurationController@index');
    Route::put('online-configuration/{id}', 'OnlineConfigurationController@update')->middleware('solo_administrador');
    // Prompt 358: prueba de la config SMTP propia del cliente. La usa el dueño del comercio desde
    // el ERP (no es pública), por eso va dentro del mismo grupo de middleware de autenticación.
    Route::post('online-configuration/test-mail', 'OnlineConfigurationController@testMail')->middleware('solo_administrador');
    // Grupo 202, prompt 02: paleta de colores generada por IA a partir del logo del comercio.
    // Tiene que quedar ANTES de cualquier ruta 'online-configuration/{id}' para que Laravel no
    // matchee 'generate-palette' como si fuera un {id}.
    Route::post('online-configuration/generate-palette', 'OnlineConfigurationController@generatePalette')->middleware('solo_administrador');
    Route::post('set-comercio-city-user', 'GeneralController@setComercioCityUser');
    Route::get('update-feature', 'UpdateFeatureController@index');

    // Notificaciones de versión sincronizadas desde admin-api (por usuario autenticado).
    Route::get('synced-version-notification/pending', 'SyncedVersionNotificationController@pending');
    Route::post('synced-version-notification/{id}/mark-read', 'SyncedVersionNotificationController@markRead');

    // Versión instalada del sistema y su historial de actualizaciones.
    Route::get('installed-version', 'InstalledVersionController@index');

    // Soporte tipo chat para clientes del sistema.
    Route::get('agentes/canales', 'AgentesController@canales');
    Route::get('support-ticket', 'SupportTicketController@index');
    Route::post('support-ticket', 'SupportTicketController@store');
    Route::get('support-ticket/{id}', 'SupportTicketController@show');
    Route::put('support-ticket/{id}', 'SupportTicketController@update');
    Route::post('support-message', 'SupportMessageController@store');
    Route::post('support-message/{id}/retry-remote-sync', 'SupportMessageController@retry_remote_sync');
    Route::post('support-message/{id}/mark-read', 'SupportMessageController@mark_read');
    Route::post('support-message/typing', 'SupportMessageController@typing');

    Route::get('support-tour/pending', 'SupportTourController@pending');
    Route::post('support-tour/{uuid}/accept', 'SupportTourController@accept')->whereUuid('uuid');
    Route::post('support-tour/{uuid}/event', 'SupportTourController@event')->whereUuid('uuid');
    Route::post('support-tour/{uuid}/question', 'SupportTourController@question')->whereUuid('uuid')->middleware('throttle:15,1');
    Route::post('support-tour/{uuid}/feedback', 'SupportTourController@feedback')->whereUuid('uuid');

    Route::get('online-template', 'OnlineTemplateController@index');

    Route::get('concepto-stock-movement', 'ConceptoStockMovementController@index');

    // Filter history
    Route::get('filter-history/from-date/{from_date?}/{until_date?}', 'FilterHistoryController@index');

    // Inventory performance
    Route::get('inventory-performance', 'InventoryPerformanceController@index');

    // Botón Actualizar del reporte de inventario (4.0.24): encola la generación a pedido, con el
    // mismo candado que el GET y que el comando nocturno inventario:generar. Aditivo: una SPA
    // vieja no lo llama, y una SPA nueva contra una API vieja recibe 404 y lo loguea sin romper.
    Route::post('inventory-performance/generate', 'InventoryPerformanceController@generate');

    // Artículos bajo el stock mínimo del último reporte, paginados y con buscador
    // (reemplaza el envío de todos los artículos dentro del JSON del reporte principal).
    Route::get('inventory-performance/articles-stock-minimo', 'InventoryPerformanceController@articles_stock_minimo');

    // Edición en línea desde la solapa de stock mínimo (misión stock-minimo-alertas-e-import): apagar o
    // prender «Avisar» y cambiar el mínimo que la alerta usa. Aditivo: una SPA vieja no la llama, y una
    // SPA nueva contra una API vieja recibe 404 y lo muestra sin romper la pantalla.
    Route::put('inventory-performance/articles-stock-minimo/{article}', 'InventoryPerformanceController@update_stock_minimo_alerta')
        ->where('article', '[0-9]{1,18}');

    // Contadores de estado de los embeddings del catálogo (whatsapp-dashboard, misión
    // embeddings-estado-whatsapp-dashboard, 15/9/2026): sin generar, pendiente y generándose.
    // Sólo lectura, nunca encola nada.
    Route::get('article-embeddings/estado', 'ArticleEmbeddingsController@estado');

    // Inputs Size
    Route::resource('inputs-size', 'InputsSizeController');

    // Afip Tipo Comprobantes
    Route::get('afip-tipo-comprobante', 'AfipTipoComprobanteController@index');

    // Grupos de articulos para tipos de precio en VENDER
    Route::resource('article-price-type-group', 'ArticlePriceTypeGroupController');

    // Consultora de precios
    Route::get('consultora-de-precio/buscador/{codigo}', 'ConsultoraDePrecioController@buscador');


    // Dias de entrega
    Route::resource('/delivery-day', 'DeliveryDayController');


    // Devolciones
    Route::get('devoluciones/search-sale/{num}', 'DevolucionesController@search_sale');
    Route::get('devoluciones/search-provider-order/{num}', 'DevolucionesController@search_provider_order');
    Route::post('devoluciones/', 'DevolucionesController@store');
    // Historial de devoluciones de mercadería por cliente (misión historial-devoluciones-cliente).
    Route::get('devoluciones/clients/{client_id}', 'DevolucionesDeVentaController@index_del_cliente');
    Route::get('devoluciones/clients/{client_id}/{return_id}', 'DevolucionesDeVentaController@show_del_cliente');
    Route::get('devoluciones/clients/{client_id}/{return_id}/sale', 'DevolucionesDeVentaController@sale_del_cliente');


    // Hojas de ruta
    Route::resource('road-map', 'RoadMapController');
    Route::get('road-map/search-sales/{fecha_entrega}', 'RoadMapController@search_sales');
    Route::get('road-map/{employee_id}/from-date/{date_param}/{from_date?}/{until_date?}', 'RoadMapController@index');

    // Observaciones de clientes
    Route::post('road-map-client-observation', 'RoadMapClientObservationController@store');

    // Repartidores 
    Route::resource('dealer', 'DealerController');

    // Catálogo global de plataformas (credenciales de app Comercio City; solo listado para selects)
    Route::resource('platform', 'PlatformController')->only(['index']);

    // Conectores OAuth (Mercado Libre, Tienda Nube)
    Route::resource('platform-connector', 'PlatformConnectorController');

    // Comisiones por ventas termiandas 
    Route::resource('venta-terminada-commission', 'VentaTerminadaCommissionController');

    // Promocion vinoteca comision
    Route::resource('promocion-vinoteca-commission', 'PromocionVinotecaCommissionController');
    

    // Observaciones para pdf de articulos
    Route::resource('article-pdf-observation', 'ArticlePdfObservationController');

    // Plantillas de PDF de ofertas (media página A4)
    Route::resource('article-pdf', 'ArticlePdfController');



    // Vinoteca

    Route::resource('cepa', 'CepaController');
    Route::resource('bodega', 'BodegaController');
    Route::resource('promocion-vinoteca', 'PromocionVinotecaController');
    Route::put('promocion-vinoteca/delete-stock/{id}', 'PromocionVinotecaController@delete_stock');

    // Categorias y rangos para tipos de precios | Golo norte
    Route::resource('category-price-type-range', 'CategoryPriceTypeRangeController');


    // Combos
    Route::resource('combo', 'ComboController');


    // Cajas
    Route::resource('caja', 'CajaController');
    Route::put('abrir-caja/{caja_id}', 'CajaController@abrir_caja');
    Route::put('cerrar-caja/{caja_id}', 'CajaController@cerrar_caja');

    // Línea de tiempo de liquidaciones pendientes de una caja (Grupo 223 · Prompt 02)
    Route::get('caja/{id}/liquidaciones-pendientes', 'CajaController@liquidaciones_pendientes');

    // Apertura de cajas
    Route::get('apertura-caja/{caja_id}', 'AperturaCajaController@index');
    Route::get('apertura-caja/show/{id}', 'AperturaCajaController@show');
    Route::post('apertura-caja/reabrir/{id}', 'AperturaCajaController@reabrir');

    // Movimientos de Caja
    Route::resource('movimiento-caja', 'MovimientoCajaController')->except('index', 'show');
    Route::get('movimiento-caja/{apertura_caja_id}', 'MovimientoCajaController@index');

    // Concepto de movimientos de Caja
    Route::resource('concepto-movimiento-caja', 'ConceptoMovimientoCajaController');

    // Bancos de cheques: el catálogo que reemplaza al texto libre del banco (misión
    // cheques-endoso-y-bancos, 21/9/2026). También baja por recursos-iniciales.
    Route::resource('cheque-banco', 'ChequeBancoController');

    // Impuestos de retención propios del comercio, además de Ganancias/IVA/IIBB (misión
    // retenciones-abm-impuestos, 8/10/2026). También baja por recursos-iniciales.
    Route::resource('retencion-impuesto', 'RetencionImpuestoController');

    // Balanzas del comercio: cómo leer los tickets de cada una y a qué artículo imputarlos, para la
    // lectura "por balanza" de VENDER (misión balanzas-configurables, 3/10/2026). También baja por
    // recursos-iniciales (la SPA las usa para leer tickets sin conexión).
    Route::resource('balanza', 'BalanzaController')->except(['create', 'edit']);

    // Override de liquidación/comisión por método de pago dentro de una caja (Grupo 223 · Prompt 01)
    // 'index' y 'show' se excluyen del resource porque comparten el mismo patrón de URI
    // (`{param}` único) y colisionarían entre sí; se define el listado filtrado por caja_id
    // aparte, mismo criterio que 'movimiento-caja' un poco más arriba.
    Route::get('caja-liquidacion-config/{caja_id}', 'CajaLiquidacionConfigController@index');
    Route::resource('caja-liquidacion-config', 'CajaLiquidacionConfigController')->except('index', 'show');

    // Cajas por defecto
    Route::resource('default-payment-method-caja', 'DefaultPaymentMethodCajaController');

    // Movimientos entre Cajas
    Route::resource('movimiento-entre-caja', 'MovimientoEntreCajaController')->except('index');
    Route::get('movimiento-entre-caja/from-date/{from_date?}/{until_date?}', 'MovimientoEntreCajaController@index');



    // Cuotas
    Route::resource('cuota', 'CuotaController');

    // Impuestos sobre ventas (Capa 2 — Prompt 260, ej. IIBB)
    Route::resource('sale-tax', 'SaleTaxController');



    // Insumos (Producción V2)
    // Importante: esta ruta debe ir ANTES del resource para que no la capture `article/{id}` (show)
    Route::get('article/get-insumos', 'ArticleController@get_insumos');

    // Aviso de artículos sin precio en la lista del catálogo PDF (misión soporte-t179-m47). Dos segmentos
    // después de `article/`: el resource `article/{article}` no la captura.
    Route::get('article/table-pdf/sin-precio-de-lista', 'ArticleController@tablePdfMissingListPrice');

    // Prompt 308: cambio MANUAL de proveedor de un artículo (dos flags independientes) y su
    // preview de descuentos para el modal (prompt 309). Igual que get-insumos: deben ir ANTES
    // del resource para que `article/{article}` (PUT/GET del resource) no las capture.
    Route::put('article/change-provider', 'ArticleController@change_provider');
    Route::get('article/change-provider/preview/{id}/{provider_id}', 'ArticleController@change_provider_preview');

    // Ficha e importador propios de compatibilidades para tiendas de repuestos.
    Route::middleware(['recursos.articulos', 'check_extencion_empresa:compatibilidad_vehiculos'])->group(function () {
        Route::get('article/{id}/vehicle-compatibilities', 'VehicleCompatibilityController@compatibilities')
            ->where('id', '[0-9]{1,18}');
        Route::post('vehicle-compatibility-imports', 'VehicleCompatibilityController@create_import')
            ->middleware('throttle:6,1,vehicle-compatibility-upload');
        Route::get('vehicle-compatibility-imports/{id}', 'VehicleCompatibilityController@import_status')
            ->where('id', '[0-9]{1,18}');

        // Autopartes: equivalencias por códigos de referencia (unidad 4).
        Route::get('article/{id}/equivalences', 'ArticleEquivalenceController@show')->where('id', '[0-9]{1,18}');
        Route::post('article/{id}/reference-codes', 'ArticleEquivalenceController@add_code')->where('id', '[0-9]{1,18}');
        Route::delete('article/{id}/reference-codes/{code_id}', 'ArticleEquivalenceController@remove_code')
            ->where(['id' => '[0-9]{1,18}', 'code_id' => '[0-9]{1,18}']);
        Route::post('article/{id}/equivalents', 'ArticleEquivalenceController@link')->where('id', '[0-9]{1,18}');
        Route::delete('article/{id}/equivalents/{other_id}', 'ArticleEquivalenceController@unlink')
            ->where(['id' => '[0-9]{1,18}', 'other_id' => '[0-9]{1,18}']);
        Route::post('article-reference-code-imports', 'ArticleEquivalenceController@create_import')
            ->middleware('throttle:6,1,article-reference-code-upload');

        // Autopartes: ABM de vehículos y reporte de vehículos de compradores (unidad 5).
        Route::get('vehicle-catalog', 'VehicleCatalogController@index');
        Route::get('vehicle-catalog/suggestions', 'VehicleCatalogController@suggestions');
        Route::put('vehicle-catalog/{level}/{id}', 'VehicleCatalogController@update')
            ->where(['level' => 'brand|model|version', 'id' => '[0-9]{1,18}']);
        Route::post('vehicle-catalog/{level}/{id}/merge', 'VehicleCatalogController@merge')
            ->where(['level' => 'brand|model|version', 'id' => '[0-9]{1,18}']);
        Route::delete('vehicle-catalog/{level}/{id}', 'VehicleCatalogController@destroy')
            ->where(['level' => 'brand|model|version', 'id' => '[0-9]{1,18}']);
        Route::get('buyer-vehicles/report', 'VehicleCatalogController@buyer_report');
    });

    Route::resource('article', 'ArticleController')->except(['index'])->middleware('recursos.articulos');

    // Preferencia opcional «alertar stock mínimo» de la ficha (misión stock-minimo-alertas-e-import): el
    // middleware se suma SÓLO a article.store y article.update, después del anterior. Las rutas, sus
    // nombres, verbos y el ArticleController quedan como estaban. Sin la clave en el request no hace nada.
    foreach (['article.store', 'article.update'] as $nombre_de_ruta_de_ficha) {
        Route::getRoutes()->getByName($nombre_de_ruta_de_ficha)->middleware(\App\Http\Middleware\ApplyArticleStockMinimoPreference::class);
    }
    Route::get('article/index/from-status', 'ArticleController@index');
    Route::get('article/index/eliminados', 'ArticleController@index_deleted');
    Route::get('/article/deleted-models/{last_updated}', 'ArticleController@deletedModels');
    Route::post('/article/excel/import', 'ArticleController@import');
    Route::post('/article/new-article', 'ArticleController@newArticle');
    Route::get('/article/set-featured/{id}', 'ArticleController@setFeatured');
    Route::get('/article/set-online/{id}', 'ArticleController@setOnline');
    Route::get('/article/charts/{id}/{from_date}/{until_date}', 'ArticleController@charts');
    Route::get('/article/sales/{id}/{from_date}/{until_date}', 'ArticleController@sales');
    Route::get('/article/providers-history/{article_id}', 'ArticleController@providersHistory');

    Route::put('/article/reset-stock/to-0', 'ArticleController@resetStock');
    // Reseteo a cero de TODOS los artículos del filtro del listado (misión stock-compras-y-reset-filtrados).
    // Viven bajo article/reset-stock/ para que el catálogo del asistente de IA las siga excluyendo.
    Route::post('/article/reset-stock/to-0/filtrados/contar', 'ArticleStockResetController@count_filtered');
    Route::post('/article/reset-stock/to-0/filtrados', 'ArticleStockResetController@reset_filtered');

    Route::get('/article-ticket-info', 'ArticleTicketInfoController@index');

    Route::put('/article-update-addresses', 'ArticleController@update_addresses_stock')->middleware('recursos.articulos');

    Route::put('/article-update-varians-stock', 'ArticleController@update_variants_stock')->middleware('recursos.articulos');

    
    // Ultimos articulos actualizados
    Route::get('/articles-ultimos-actualizados', 'ArticleController@ultimos_actualizados');

    // Articulos por defecto en VENDER
    Route::get('/articles-por-defecto', 'ArticleController@articles_por_defecto');

    Route::get('/article-acopios/{article_id}', 'ArticleController@ventas_con_acopio');

    // Descripcion del precio final
    Route::get('/article/final-price-description/{id}', 'ArticleController@get_final_price_description');
    Route::get('/article/price-type-description/{id}/{price_type_id}', 'ArticleController@get_price_type_description');
    
    // Exportar Excel (procesamiento en cola)
    Route::get('article/excel/export', 'ArticleController@export');
    Route::get('client/excel/export', 'ClientController@export');
    Route::get('provider/excel/export', 'ProviderController@export');



    // Vender
    // Esta ruta se usa en VENDER - LISTADO - CONSULTORA DE PRECIOS
    Route::get('/vender/buscar-articulo-por-codido/{code}', 'VenderController@search_bar_code');
    Route::post('/vender/buscar-articulo-por-nombre/{from_provider_order?}', 'VenderController@search_nombre')->middleware('throttle:300,1');
    // Misión soporte-t205-m62: artículos vigentes de los renglones de un presupuesto reabierto (sólo lectura),
    // para la acción «Recalcular precios». No pasa por ProtegerRecursosDeArticulos: ese candado sólo mira article/{article}.
    Route::post('/vender/articulos-para-recalcular-precios', 'VenderController@articles_for_repricing');

    // Demanda no satisfecha de Vender: el freno por falta de stock queda registrado (y se puede cancelar
    // si fue un error). Sin extensión propia: la SPA sólo lo llama cuando existe el freno de stock.
    Route::post('unmet-demand', 'UnmetDemandController@store');
    Route::put('unmet-demand/{id}/cancel', 'UnmetDemandController@cancel');



    Route::resource('stock-movement', 'Stock\StockMovementController')->except(['index', 'show']);
    // Route::resource('stock-movement', 'StockMovementController')->except(['index', 'show']);
    Route::get('stock-movement/{article_id}/{ultimos_movimientos}/{concepto_id}', 'Stock\StockMovementController@index');

    Route::get('price-change/{article_id}', 'PriceChangeController@index');

    // Historial de precios por proveedor de un artículo (misión historial-precios-proveedor).
    Route::get('provider-price-offer/article/{article_id}', 'ProviderPriceOfferController@index_by_article');

    Route::put('sale/{sale_id}/delivery-info', 'SaleController@update_delivery_info');
    Route::put('sale/{sale_id}/client', 'SaleController@update_client');
    Route::get('sale/{sale_id}/ticket-2-logo', 'SaleController@ticket_logo_raster');
    // Ticket de comandera armado con un diseño de ticket (misión diseno-ticket-comandera,
    // 9/10/2026): los bytes ESC/POS (o el texto, con formato=texto) que el Ticket 2.0 manda a la
    // impresora. Con un perfil sin diseño responde disenado:false y el SPA imprime el de siempre.
    Route::get('sale/{sale_id}/ticket-comandera', 'SaleController@ticket_comandera');
    Route::post('sale/{sale_id}/send-client-mail', 'SaleController@send_client_mail');
    Route::post('sale/send-client-mail-bulk', 'SaleController@send_client_mail_bulk');
    Route::put('sale/{sale_id}/etiqueta-sender', 'SaleController@update_etiqueta_sender');
    // Devoluciones de la venta (misión ventas-eliminadas-y-devoluciones): notas de crédito con artículos.
    Route::get('sale/{sale_id}/devoluciones', 'DevolucionesDeVentaController@index');
    Route::resource('sale-sender-info', 'SaleSenderInfoController')->except(['create', 'edit']);
    // Previsualización fiscal de la Factura A mientras se carga en Vender (misión soporte-t205-m75): no guarda ni emite.
    Route::post('sale-fiscal-preview', 'SaleFiscalPreviewController@preview')->middleware('throttle:180,1');
    Route::resource('sale', 'SaleController');
    Route::get('sale/from-date/{modulo}/{from_date?}/{until_date?}', 'SaleController@index');
    Route::put('sale/update-prices/{id}', 'SaleController@updatePrices');
    Route::get('sale/charts/{from}/{to}', 'SaleController@charts');
    Route::get('sales-ventas-sin-cobrar', 'SaleController@ventas_sin_cobrar');
    Route::put('sale-set-terminada/{sale_id}', 'SaleController@set_terminada');
    Route::put('sale-clear-actualizandose-por/{sale_id}', 'SaleController@clear_actualizandose_por');
    Route::get('sale/por-entregar/{from}/{to}', 'SaleController@por_entregar');
    Route::put('sale/unidades-entregadas/{sale_id}', 'SaleController@unidades_entregadas');
    Route::put('sale-cerrar-venta/{sale_id}', 'SaleController@cerrar_venta');


    // 
    Route::get('acopio-article-delivery/{sale_id}', 'AcopioArticleDeliveryController@from_sale');

    // La ruta de la NC vieja (sale/nota-credito-afip) se eliminó el 24/8/2026 junto con
    // SaleController@nota_credito_afip y SaleNotaCreditoAfipHelper (tanda 2408, ítem 16).



    // AFIP / Problemas al facturar
    Route::get('afip-ticket/problemas-al-facturar', 'AfipTicketController@problemas_al_facturar');
    Route::get('afip-ticket/consultar-comprobante/{afip_ticket_id}', 'AfipTicketController@consultar_comprobante');


    Route::delete('afip-ticket/{id}', 'AfipTicketController@destroy');


    Route::get('sale-modifications/{sale_id}', 'SaleModificationController@index');

    // Adjuntos por ítem de venta
    Route::post('sale-article-attachment', 'SaleArticleAttachmentController@store');
    Route::get('sale-article-attachment/by-sale/{sale_id}', 'SaleArticleAttachmentController@by_sale');
    Route::get('sale-article-attachment/file/{id}', 'SaleArticleAttachmentController@show_file');
    Route::delete('sale-article-attachment/{id}', 'SaleArticleAttachmentController@destroy');


    // Movimientos de depositos
    Route::resource('deposit-movement', 'DepositMovementController');
    Route::get('deposit-movement/from-date/{from_date?}/{until_date?}', 'DepositMovementController@index');

    // Botón "Mover stock" e historial de modificaciones de artículos (misión
    // movimientos-deposito-auditoria, 3/10/2026). `{id}/move-stock` tiene tres segmentos y no
    // choca con ninguna ruta del resource.
    Route::post('deposit-movement/{id}/move-stock', 'DepositMovementController@move_stock');
    // Ticket térmico de control del movimiento, sin precios (misión soporte-t249-m80, ticket #249).
    Route::get('deposit-movement/{id}/thermal-ticket', 'DepositMovementController@thermal_ticket');
    Route::get('deposit-movement-modifications/{deposit_movement_id}', 'DepositMovementModificationController@index');

    Route::get('deposit-movement-en-curso', 'DepositMovementController@en_curso');

    // ABM de estados de movimientos (misión movimientos-deposito-auditoria, 3/10/2026): fijos
    // (En proceso / Recibido, user_id NULL) + propios de cada comercio. El GET de la misma URL
    // sigue siendo el index de siempre (lo usa también recursos-iniciales).
    Route::resource('deposit-movement-status', 'DepositMovementStatusController')->except(['create', 'edit']);


    // Metodos de pago para facturar
    Route::resource('afip-selected-payment-method', 'AfipSelectedPaymentMethodController');


    // Descuentos en metodos de pago
    Route::resource('cc-payment-method-discount', 'CurrentAcountPaymentMethodDiscountController');


    // Agenda

    // Pending
    // 🔴 Va ANTES de Route::resource('pending'), como 'provider-order-scan/pendientes' antes de
    // '{uuid}': es un segmento fijo y si algún día se lo escribe como 'pending/agenda/...' lo
    // captura 'pending/{pending}' y responde 404 sin decir nada. Con el guion no choca, pero el
    // orden deja la intención a la vista (misión agenda-tareas-calendario, 14/9/2026).
    Route::get('pending-agenda/{desde}/{hasta}', 'PendingController@agenda');
    Route::resource('pending', 'PendingController');
    Route::get('pending/from-date/{from_date}/{until_date}', 'PendingController@index');
    Route::get('pending-recurrentes', 'PendingController@recurrentes');

    // Pending Completed
    Route::resource('pending-completed', 'PendingCompletedController');
    Route::get('pending-completed/from-date/{from_date}/{until_date}', 'PendingCompletedController@index');
    
    // Unidad Frecuencia
    Route::resource('unidad-frecuencia', 'UnidadFrecuenciaController');


    
    // Expenses | Gastos
    Route::get('expense/export/data', 'ExpenseController@exportData');
    Route::resource('expense', 'ExpenseController');
    Route::get('expense/from-date/{from_date?}/{until_date?}', 'ExpenseController@index');

    Route::resource('expense-concept', 'ExpenseConceptController');
    
    // Afip tickets
    Route::post('afip-ticket', 'SaleController@makeAfipTicket');
    Route::get('afip/get-importes/{sale_id}', 'AfipTicketController@get_importes');

    // Consolidación de ventas para facturación
    Route::get('sales/por-consolidar', 'SaleController@ventasPorConsolidar');
    Route::post('sales/consolidar-facturacion', 'SaleController@consolidarFacturacion');
    Route::post('sales/consolidar-facturacion/vista-previa', 'SaleController@vistaPreviaConsolidarFacturacion');

    // Article Performance
    Route::get('article-performance/{article_id}', 'ArticlePerformanceController@index');

    Route::resource('brand', 'BrandController');
    Route::resource('category', 'CategoryController');
    Route::resource('condition', 'ConditionController');
    Route::resource('iva', 'IvaController');
    // provider/options tiene que declararse ANTES del resource: Route::resource registra
    // GET provider/{provider} para el show, y esa ruta captura "options" como si fuera un id
    // si queda declarada primero (4/8/2026).
    Route::get('provider/options', 'ProviderController@options');
    // Propagar a los articulos un cambio en los descuentos del proveedor (mision
    // descuentos-proveedor-propagar). Van ANTES del resource por el mismo motivo que la ruta de
    // arriba: el show del resource captura cualquier `provider/{algo}`.
    Route::get('provider/{id}/propagar-descuentos/preview', 'ProviderController@propagar_descuentos_preview');
    Route::put('provider/{id}/propagar-descuentos', 'ProviderController@propagar_descuentos');
    // Boton "Sincronizar articulos" de la ficha del proveedor (mision
    // sincronizar-descuentos-proveedor, 17/9/2026). ANTES del resource, por el mismo motivo que las
    // de arriba: el show del resource captura cualquier `provider/{algo}`.
    Route::get('provider/{id}/sincronizar-descuentos/preview', 'ProviderController@sincronizar_descuentos_preview');
    Route::get('provider/{id}/sincronizar-descuentos/exportar-conflictos', 'ProviderController@sincronizar_descuentos_exportar_conflictos');
    Route::put('provider/{id}/sincronizar-descuentos', 'ProviderController@sincronizar_descuentos');
    Route::resource('provider', 'ProviderController');
    Route::get('provider/get-afip-information-by-cuit/{cuit}', 'ProviderController@get_afip_information_by_cuit');
    Route::post('/provider/excel/import', 'ProviderController@import');

    Route::resource('provider-price-list', 'ProviderPriceListController');
    Route::resource('sub-category', 'SubCategoryController');
    Route::resource('iva-condition', 'IvaConditionController');
    Route::resource('location', 'LocationController');
    Route::resource('current-acount-payment-method', 'CurrentAcountPaymentMethodController');
    // client/options tiene que declararse ANTES del resource, mismo motivo que provider/options.
    Route::get('client/options', 'ClientController@options');
    // Caché de clientes de VENDER sin conexión (misión clientes-sin-internet, 26/10/2026): mismo
    // contrato que `article/index/from-status` y `article/index/eliminados`. Antes del resource por
    // el mismo motivo que client/options.
    Route::get('client/index/offline', 'ClientController@index_offline');
    Route::get('client/index/offline-eliminados', 'ClientController@index_offline_eliminados');
    Route::resource('client', 'ClientController');
    Route::post('client/excel/import', 'ClientController@import');
    Route::get('client/get-afip-information-by-cuit/{cuit}', 'ClientController@get_afip_information_by_cuit');
    Route::patch('client/{id}/phone', 'ClientController@update_phone');
    // Números extra de WhatsApp del cliente (misión whatsapp-numeros-del-cliente).
    Route::get('client/{client_id}/whatsapp-numbers', 'ClientWhatsappNumberController@index');
    Route::post('client/{client_id}/whatsapp-numbers', 'ClientWhatsappNumberController@store');
    // Terceros de facturación de un cliente (misión facturar-a-terceros).
    Route::get('client/{client_id}/billing-third-parties', 'BillingThirdPartyController@index');
    Route::post('client/{client_id}/billing-third-parties', 'BillingThirdPartyController@store');
    Route::put('billing-third-parties/{id}', 'BillingThirdPartyController@update');
    Route::delete('billing-third-parties/{id}', 'BillingThirdPartyController@destroy');

    Route::resource('seller', 'SellerController');
    // Los números del modal "Sincronizar artículos" del margen de una lista (la sincronización
    // viaja en el PUT del resource, clave `sincronizar_margen`). Misión sincronizar-margen-lista-precios.
    Route::get('price-type/{id}/sincronizar-margen/preview', 'PriceTypeController@sincronizar_margen_preview');
    // El contador "X habilitados de Y" del catálogo restringido en la tienda de una lista
    // (misión catalogo-por-lista-tienda, 5/10/2026). Contrato C2 con empresa-spa.
    Route::get('price-type/{id}/habilitados-en-tienda', 'PriceTypeController@habilitados_en_tienda');
    Route::resource('price-type', 'PriceTypeController');

    // Aviso de precio anterior vs nuevo al cargar una compra (misión aviso-precio-compras). Sólo lectura.
    Route::post('provider-order/price-warnings', 'ProviderOrderPriceWarningController@index')
        ->middleware('check_extencion_empresa:aviso_precio_compras');
    Route::resource('provider-order', 'ProviderOrderController');
    Route::post('provider-order/excel/import', 'ProviderOrderController@import_excel_articles');
    Route::get('provider-order/{id}/import-diff', 'ProviderOrderController@import_diff');
    Route::get('provider-order/from-date/{from_date?}/{until_date?}', 'ProviderOrderController@index');
    Route::get('provider-order/days-to-advise/not-received', 'ProviderOrderController@indexDaysToAdvise');
    Route::resource('provider-order-status', 'ProviderOrderStatusController');
    Route::resource('provider-order-afip-ticket', 'ProviderOrderAfipTicketController');
    Route::resource('provider-order-afip-ticket-iva', 'ProviderOrderAfipTicketIvaController');
    Route::resource('provider-order-discount', 'ProviderOrderDiscountController');
    
    Route::resource('order', 'OrderController');
    Route::get('order/unconfirmed/models', 'OrderController@indexUnconfirmed');
    Route::get('order/from-date/{from_date?}/{until_date?}', 'OrderController@index');

    Route::get('meli-order-status', 'MeliOrderStatusController@index');
    Route::get('meli-order/from-date/{from_date?}/{until_date?}', 'MeLiOrderController@index');
    Route::post('meli-order/create-sale/{id}', 'MeLiOrderController@create_sale');
    Route::resource('meli-order', 'MeLiOrderController')->except(['index', 'create', 'edit']);


    /*
        Solo lectura, a proposito (decision de Lucas, 24/8/2026): "no se debe de poder editar".

        OrderStatusHelper depende de los nombres literales de estas filas para decidir si un pedido
        puede avanzar. Renombrar "Confirmado" deja todos los pedidos de ese comercio solo
        cancelables, y borrar un estado deja tapiados a los que estaban en el. No habia ninguna
        pantalla que los editara ni ningun consumidor de store/update/destroy: eran tres endpoints
        de escritura regalados contra una tabla de la que depende el modulo entero.
    */
    Route::resource('order-status', 'OrderStatusController')->only(['index', 'show']);

    // Vincular un comprador de la tienda con un cliente del sistema desde la tabla de Pedidos
    // (misión vincular-comprador-desde-pedidos, 24/9/2026). Van ANTES del resource, como el resto
    // de las rutas propias de este archivo (`client/options`, `provider/{id}/...`): las de tres
    // segmentos no chocan con el show del resource, pero así quedan a la vista junto a él.
    Route::get('buyer/{id}/clientes-para-vincular', 'BuyerController@clientes_para_vincular');
    Route::post('buyer/{id}/vincular-cliente', 'BuyerController@vincular_cliente');
    Route::resource('buyer', 'BuyerController');
    Route::resource('delivery-zone', 'DeliveryZoneController');

    Route::resource('payment-method', 'PaymentMethodController');

    Route::resource('payment-method-type', 'PaymentMethodTypeController');

    Route::resource('deposit', 'DepositController');
    Route::resource('size', 'SizeController');
    Route::resource('color', 'ColorController');

    Route::resource('article-discount', 'ArticleDiscountController');
    Route::resource('article-discount-blanco', 'ArticleDiscountBlancoController');
    Route::resource('article-surchage', 'ArticleSurchageController');
    Route::resource('article-surchage-blanco', 'ArticleSurchageBlancoController');


    Route::resource('tipo-envase', 'TipoEnvaseController');

    Route::resource('description', 'DescriptionController');
    Route::resource('discount', 'DiscountController');
    Route::resource('surchage', 'SurchageController');
    Route::post('service', 'ServiceController@store');
    // Route::resource('budget', 'BudgetController')->except(['index']);
    Route::post('budget/{id}/duplicate', 'BudgetController@duplicate');
    // Van antes del resource, igual que duplicate: acciones explicitas en vez de confirmar/anular
    // colando el cambio de estado adentro de un update completo.
    Route::post('budget/{id}/confirmar', 'BudgetController@confirmar');
    Route::post('budget/{id}/anular', 'BudgetController@anular');
    Route::resource('budget', 'BudgetController');
    Route::get('budget/from-date/{from_date}/{until_date?}', 'BudgetController@index');
    Route::resource('budget-status', 'BudgetStatusController');
    Route::resource('afip-information', 'AfipInformationController');

    Route::resource('production-movement', 'ProductionMovementController');
    Route::get('production-movement/from-date/{from_date?}/{until_date?}', 'ProductionMovementController@index');
    Route::get('production-movement/current-amounts/{article_id}', 'ProductionMovementController@currentAmounts');
    Route::get('production-movement/current-amounts/all-articles/all-recipes', 'ProductionMovementController@currentAmountsAllArticles');
    Route::get('production-movement/es-el-ultimo-creado/{production_movement_id}/{article_id}', 'ProductionMovementController@esElUltimoCreado');

    Route::resource('order-production', 'OrderProductionController');
    Route::resource('order-production-status', 'OrderProductionStatusController');
    // Resumen de lo que pasa si se elimina una sucursal (misión eliminar-sucursal-con-stock). Va ANTES
    // del resource para que nada lo confunda con una acción del recurso.
    Route::get('address/{id}/eliminar-resumen', 'AddressController@eliminar_resumen');
    Route::resource('address', 'AddressController');

    Route::resource('title', 'TitleController');

    Route::get('message/{buyer_id}', 'MessageController@fromBuyer');
    Route::get('message/set-read/{buyer_id}', 'MessageController@setRead');
    Route::post('message', 'MessageController@store');

    // Submódulo "Mensajes" de Tienda Online (misión mensajes-tienda-online, 28/9/2026). Los tres
    // de arriba quedan vivos para la SPA vieja de los clientes sin actualizar.
    // 🔴 `tienda-chats/resumen` va ANTES de las rutas con `{buyer_id}`.
    Route::get('tienda-chats', 'TiendaChatController@index');
    Route::get('tienda-chats/resumen', 'TiendaChatController@resumen');
    Route::get('tienda-chats/{buyer_id}/mensajes', 'TiendaChatController@mensajes');
    Route::post('tienda-chats/{buyer_id}/mensajes', 'TiendaChatController@enviar');
    Route::post('tienda-chats/{buyer_id}/leer', 'TiendaChatController@leer');

    //Route::resource('-', '-Controller');

    // CurrentAcounts
    
    // Antes usaba esta ruta para obtener los current_acounts, ahora llamo al controlador de CreditAccount
    // Route::get('/current-acount/{model_name}/{model_id}/{months_ago}', 'CurrentAcountController@index');
    Route::get('/current-acount/{credit_account_id}/{cantidad_movimientos}', 'CreditAccountController@index');
    Route::post('/credit-account/limite-credito', 'CreditAccountController@update_limite_credito');
    // Si la cuenta corriente (de una moneda) tiene algún movimiento: decide si la SPA ofrece "Saldo inicial".
    Route::get('/credit-account/{credit_account_id}/tiene-movimientos', 'CreditAccountController@tiene_movimientos');

    Route::post('/current-acount/pago', 'CurrentAcountController@pago');
    Route::post('/current-acount/nota-credito', 'CurrentAcountController@notaCredito');
    Route::post('/current-acount/nota-debito', 'CurrentAcountController@notaDebito');
    Route::post('/current-acount/saldo-inicial', 'CurrentAcountController@saldoInicial');
    Route::delete('/current-acount/{model_name}/{id}', 'CurrentAcountController@delete');
    Route::get('check-saldos/{credit_account_id}', 'CurrentAcountController@check_saldos_y_pagos');



    // Comprobantes

    // Notas de credito
    Route::get('nota-credito/from-date/{from_date?}/{until_date?}', 'NotaCreditoController@index');
    Route::get('nota-credito', 'NotaCreditoController@index');
    // Factura ante ARCA una nota de credito que se guardo sin facturar (CF, 7/10/2026).
    Route::post('nota-credito/{id}/facturar', 'NotaCreditoController@facturar');

    // Pagos de Clientes
    Route::get('pago-de-cliente/from-date/{from_date?}/{until_date?}', 'PagoDeClienteController@index');


    // CurrentAcounts Cheques
    Route::get('/cheque', 'ChequeController@index');
    // Los cheques recibidos que se pueden endosar en un pago a proveedor o en un gasto (misión
    // cheques-endoso-y-bancos, 21/9/2026). Va junto al resto del bloque, antes del DELETE con {id}.
    Route::get('/cheque/disponibles-para-endosar', 'ChequeController@disponibles_para_endosar');
    Route::put('/cheque/cobrar', 'ChequeController@cobrar');
    Route::put('/cheque/pagar', 'ChequeController@pagar');
    Route::put('/cheque/rechazar', 'ChequeController@rechazar');
    Route::put('/cheque/endosar', 'ChequeController@endosar');
    // El "Rechazado por proveedor" de un cheque EMITIDO, que le carga la nota de débito al proveedor
    // (misión cheques-emitidos-rechazo-proveedor, 9/10/2026). También antes de PUT /cheque/{id}.
    Route::put('/cheque/rechazar-por-proveedor', 'ChequeController@rechazar_por_proveedor');
    // La edición ACOTADA de un cheque (misión cheque-edicion-acotada, 8/10/2026): solo número, banco, notas,
    // fecha de emisión y fecha de pago. 🔴 Va DESPUÉS de las PUT fijas (cobrar, pagar, rechazar, endosar): si va
    // antes, {id} las captura y `PUT cheque/cobrar` terminaría en update().
    Route::put('/cheque/{id}', 'ChequeController@update');
    Route::delete('/cheque/{id}', 'ChequeController@destroy');



    // Reportes
    Route::get('company-performance/{mes_inicio?}/{mes_fin?}', 'CompanyPerformanceController@index');

    // Estado de Resultados devengado (Grupo 225 · Prompt 01): aditivo, no reemplaza el reporte
    // viejo de arriba (company-performance) hasta que se ejecute el grupo 227.
    Route::get('reportes/estado-resultados', 'EstadoResultadosController@index');

    // Posición fiscal: IVA, IIBB y pagos a cuenta de Ganancias (Grupo 225 · Prompt 02). Aditivo,
    // no reemplaza ningún reporte existente.
    Route::get('reportes/posicion-fiscal', 'PosicionFiscalController@index');
    // Lista de puntos de venta de ARCA del negocio (barra de la pantalla) y exportación a Excel con los
    // mismos parámetros (misión iva-posicion-fiscal-pv). Dentro del grupo autenticado.
    Route::get('reportes/posicion-fiscal/puntos-de-venta', 'PosicionFiscalController@puntos_de_venta');
    Route::get('reportes/posicion-fiscal/exportar', 'PosicionFiscalController@exportar');

    // Flujo de Caja percibido: ingresos/egresos por caja y método de pago + plata en tránsito
    // (Grupo 226 · Prompt 01). Aditivo, no reemplaza ningún reporte existente.
    Route::get('reportes/flujo-caja', 'FlujoCajaController@index');

    // Drill-down genérico de cualquier tarjeta de los reportes de arriba (Estado de Resultados,
    // Posición Fiscal, Flujo de Caja) — Grupo 226 · Prompt 02. Un solo endpoint parametrizado por
    // `concepto` en vez de veinte endpoints específicos.
    Route::get('reportes/detalle', 'ReporteDetalleController@index');

    // Ventas eliminadas (misión ventas-eliminadas-y-devoluciones): tarjeta, lista con motivo y venta abierta.
    Route::get('reportes/ventas-eliminadas', 'VentasEliminadasController@index');
    Route::get('reportes/ventas-eliminadas/{id}', 'VentasEliminadasController@show');

    // Article Purchase
    Route::post('article-purchase', 'ArticlePurchaseController@index');


    Route::get('/export-history/{model_name}', 'ExportHistoryController@index');

    Route::get('/masive-update/{model_name}', 'MasiveUpdateController@index');
    Route::get('/masive-update/detail/{id}', 'MasiveUpdateController@show');
    Route::post('/masive-update/{id}/revert', 'MasiveUpdateController@revert');

    Route::get('/import-history/{model_name}', 'ImportHistoryController@index');
    Route::get('/import-history/updated-models/{id}', 'ImportHistoryController@updated_models');
    Route::get('/import-history/created-models/{id}', 'ImportHistoryController@created_models');
    Route::get('/import-history/chunks/{import_history_id}', 'ImportHistoryController@chunks');
    Route::post('/import-history/rollback/{import_history_id}', 'ImportHistoryController@rollback');
    /* Lista de artículos creados con código repetido para el modal de resultado de importación. */
    Route::get('/import-history/repeated-code-articles/{import_history_id}', 'ImportHistoryController@repeated_code_articles');

    // Desglose completo de una corrida de recalculo de precios (el broadcast solo lleva el top).
    Route::get('/price-update-run/{id}/desglose', 'PriceUpdateRunController@desglose');
    Route::get('/import-history/{import_history_id}/conflicts', 'ImportHistoryController@conflicts');

    /*
     * Importación asistida por Claude IA (artículos, clientes, proveedores).
     *  - POST /ai-excel-import/analyze              : encola el análisis del Excel (grupo 291, prompt 02) y devuelve el uuid de la corrida
     *  - POST /ai-excel-import/inspeccionar-filas   : hojas y última fila con contenido de un .xlsx que el navegador no pudo leer (zip64); no guarda ni importa nada
     *  - GET  /ai-excel-import/analysis/{uuid}      : consulta estado/resultado de la corrida encolada por /analyze o /get-recomendacion
     *  - POST /ai-excel-import/import               : lanza la importación con el mapeo confirmado por el usuario
     *  - POST /ai-excel-import/refresh-provider-stats : recalcula conteos de códigos existentes al cambiar proveedor (sin releer el Excel si ya hay un análisis previo, grupo 291 prompt 03)
     *  - POST /ai-excel-import/get-recomendacion    : encola la recomendación de configuración con el proveedor real confirmado (grupo 291, prompt 03) y devuelve el uuid de la corrida
     *  - GET  /ai-excel-import/analysis-en-curso    : corrida abierta del usuario (en curso, o terminada y sin ver) para recuperar el hilo tras cerrar la pestaña
     *  - POST /ai-excel-import/analysis/{uuid}/visto : marca la corrida como vista, para dejar de ofrecerla
     *  - GET  /ai-excel-import/pendientes            : importaciones del usuario que puede retomar (paso 2 en adelante), sin volver a subir el archivo
     *  - POST /ai-excel-import/analysis/{uuid}/borrador : guarda lo editado en el modal para retomar
     *  - POST /ai-excel-import/analysis/{uuid}/descartar : saca la corrida de la lista de pendientes
     */
    Route::post('/ai-excel-import/analyze', 'AiExcelImportController@analyze');
    Route::post('/ai-excel-import/inspeccionar-filas', 'AiExcelImportController@inspeccionarFilas');
    /*
     * Va ANTES de /analysis/{uuid}: si se declara después, "analysis-en-curso" no
     * matchea ninguna ruta propia y cae en el patrón de arriba solo si comparten
     * prefijo — no es el caso acá (son segmentos distintos), pero el orden explícito
     * evita que un futuro cambio de nombre las haga colisionar en silencio.
     */
    Route::get('/ai-excel-import/analysis-en-curso', 'AiExcelImportController@analysisEnCurso');
    Route::get('/ai-excel-import/analysis/{uuid}', 'AiExcelImportController@analysisStatus');
    Route::post('/ai-excel-import/analysis/{uuid}/visto', 'AiExcelImportController@marcarAnalisisVisto');
    Route::get('/ai-excel-import/pendientes', 'AiExcelImportController@pendientes');
    Route::post('/ai-excel-import/analysis/{uuid}/borrador', 'AiExcelImportController@guardarBorrador');
    Route::post('/ai-excel-import/analysis/{uuid}/descartar', 'AiExcelImportController@descartarPendiente');
    Route::post('/ai-excel-import/import',  'AiExcelImportController@import');
    Route::post('/ai-excel-import/refresh-provider-stats', 'AiExcelImportController@refreshProviderStats');
    Route::post('/ai-excel-import/get-recomendacion', 'AiExcelImportController@getRecomendacion');

    Route::get('/online-price-type', 'OnlinePriceTypeController@index');

    Route::get('/mercado-pago/payment/{payment_id}', 'MercadoPagoController@payment');

    // Cobro con el QR de Mercado Pago en Vender (misión cobro-qr-mercado-pago, 26/10/2026). El
    // contrato con el SPA está fijado en el plan de la misión. Sin extensión: alcanza con tener
    // Mercado Pago conectado. Las de `cobros` con id van después del listado para que quede a la
    // vista que `cobros` a secas es el listado (los verbos y segmentos no colisionan igual).
    Route::get('/mercado-pago/qr/provincias', 'MercadoPagoQrController@provincias');
    Route::get('/mercado-pago/qr/provincias/{provincia}/localidades', 'MercadoPagoQrController@localidades');
    Route::get('/mercado-pago/qr', 'MercadoPagoQrController@index');
    Route::put('/mercado-pago/qr/config', 'MercadoPagoQrController@update_config');
    Route::post('/mercado-pago/qr/cajas', 'MercadoPagoQrController@store_qr');
    Route::put('/mercado-pago/qr/cajas/{id}', 'MercadoPagoQrController@update_qr');
    Route::delete('/mercado-pago/qr/cajas/{id}', 'MercadoPagoQrController@destroy_qr');
    Route::get('/mercado-pago/qr/cobros', 'MercadoPagoQrController@index_cobros');
    Route::post('/mercado-pago/qr/cobros', 'MercadoPagoQrController@store_cobro');
    Route::get('/mercado-pago/qr/cobros/{id}', 'MercadoPagoQrController@show_cobro');
    Route::post('/mercado-pago/qr/cobros/{id}/cancelar', 'MercadoPagoQrController@cancelar_cobro');

    // Estado de las integraciones del comercio, para pintar las tarjetas de ABM -> Integraciones.
    // Va ANTES de las rutas `integraciones/{proveedor}/...` para que quede claro que es el
    // listado del grupo, no un proveedor mas. No serializa ningun token: ese es el motivo de
    // fondo de haber sacado las credenciales de `online_configuration` (ver IntegracionesController).
    Route::get('integraciones', 'IntegracionesController@index');

    // OAuth de Mercado Pago (grupo 170, prompt 598): el comercio autenticado conecta/desconecta
    // su propia cuenta para cobrar. El callback (público, sin auth) se declara más abajo, fuera
    // de este grupo de middleware, porque es un redirect del navegador del comercio hacia este
    // backend y el comercio se identifica por el `state` persistido en connect, no por sesión.
    Route::get('integraciones/mercadopago/connect', 'MercadoPagoOAuthController@connect');
    Route::post('integraciones/mercadopago/disconnect', 'MercadoPagoOAuthController@disconnect');

    // Mercado Libre (misión mercado-libre-integracion, 27/10/2026): connect con state aleatorio y
    // la URL central del admin (mismo patrón que Mercado Pago). El callback sigue siendo el de
    // routes/web.php (`/platform-connector/mercadolibre/callback`), que es a donde reenvía el admin.
    Route::get('integraciones/mercadolibre/connect', 'MercadoLibreConexionController@connect');
    Route::post('integraciones/mercadolibre/disconnect', 'MercadoLibreConexionController@disconnect');

    // Facebook, Instagram y anuncios de Meta (misión meta-conexion-clientes, 10/12/2026, contrato C1): el dueño conecta
    // su cuenta, elige Página y cuenta publicitaria y desconecta. Sólo con Agentes de IA y sólo el dueño (403 si no).
    // El callback es público y está en routes/web.php (`/platform-connector/meta/callback`): es a donde vuelve el admin.
    Route::middleware(['check_extencion_empresa:agentes_ia', 'solo_el_dueno_ia'])->group(function () {
        Route::get('integraciones/meta', 'MetaConexionController@show');
        Route::get('integraciones/meta/connect', 'MetaConexionController@connect');
        Route::get('integraciones/meta/activos', 'MetaConexionController@activos');
        Route::put('integraciones/meta/seleccion', 'MetaConexionController@seleccion');
        Route::post('integraciones/meta/disconnect', 'MetaConexionController@disconnect');

        // Videos del dueño para anunciar (misión meta-campanas-agente, 14/12/2026, etapa E4): el ERP es un relé del video crudo
        // hacia el admin (V1 a V5). Contrato con la SPA en `.mision/CONTRATO-SPA-E4.md`.
        Route::get('meta-videos', 'MetaVideoController@index');
        Route::post('meta-videos', 'MetaVideoController@store');
        Route::post('meta-videos/{uuid}/partes', 'MetaVideoController@parte');
        Route::post('meta-videos/{uuid}/completar', 'MetaVideoController@completar');
        Route::get('meta-videos/{uuid}', 'MetaVideoController@show');
        Route::post('meta-videos/{uuid}/enlace', 'MetaVideoController@enlace');
    });
    // Solapa "Cuenta" del módulo: conexión, reputación, si puede publicar y la cola.
    Route::get('mercado-libre/cuenta', 'MercadoLibreConexionController@cuenta');
    // Estado de la publicación de un artículo y "Sincronizar ahora" (formulario del artículo).
    Route::get('mercado-libre/articulo/{id}', 'MercadoLibreController@articulo');
    Route::post('mercado-libre/articulo/{id}/sincronizar', 'MercadoLibreController@sincronizar');

    // OAuth de Zippin (grupo 171, prompt 599): el comercio autenticado conecta/desconecta su
    // propia cuenta para gestionar envíos. El callback (público, sin auth) se declara más abajo,
    // fuera de este grupo de middleware, mismo criterio que mercadopago/callback.
    Route::get('integraciones/zippin/connect', 'ZippinOAuthController@connect');
    Route::post('integraciones/zippin/disconnect', 'ZippinOAuthController@disconnect');

    // Zipnova (ex Zippin), misión zipnova-envios (14/9/2026): el comercio conecta SU cuenta con
    // API Token + API Secret (no hay OAuth ni callback: las credenciales se prueban contra
    // Zipnova y se guardan cifradas en platform_connectors). Las cinco responden `{integracion}`
    // con la misma forma que un item de `integraciones`. El webhook que Zipnova llama está más
    // abajo, fuera de este grupo. Las rutas `integraciones/zippin/*` de arriba quedan vivas pero
    // la tarjeta ya no las usa.
    Route::post('integraciones/zipnova/conectar', 'ZipnovaIntegracionController@conectar');
    Route::post('integraciones/zipnova/disconnect', 'ZipnovaIntegracionController@disconnect');
    Route::put('integraciones/zipnova/config', 'ZipnovaIntegracionController@config');
    Route::post('integraciones/zipnova/origenes', 'ZipnovaIntegracionController@origenes');
    Route::post('integraciones/zipnova/cotizar-prueba', 'ZipnovaIntegracionController@cotizar_prueba');

    // Andreani directo, misión envios-andreani (25/11/2026): el comercio carga su número de cliente y sus
    // contratos (la cotización es pública, sin usuario ni contraseña). Las cuatro responden `{integracion}` con la
    // misma forma que un item de `integraciones`, salvo `cotizar-prueba` que responde `{cotizacion}`.
    Route::post('integraciones/andreani/conectar', 'AndreaniIntegracionController@conectar');
    Route::post('integraciones/andreani/disconnect', 'AndreaniIntegracionController@disconnect');
    Route::put('integraciones/andreani/config', 'AndreaniIntegracionController@config');
    Route::post('integraciones/andreani/cotizar-prueba', 'AndreaniIntegracionController@cotizar_prueba');

    // Envío del pedido de la tienda (misión zipnova-envios): generar en Zipnova, ver, sincronizar,
    // cancelar y etiqueta. `generar` responde el PEDIDO completo (con `envio` por withAll); el
    // resto, el envío. Todo scopeado por el comercio autenticado (404 si es de otro).
    Route::post('envio/generar/{order_id}', 'EnvioController@generar');
    Route::get('envio/{id}', 'EnvioController@show');
    Route::post('envio/{id}/sincronizar', 'EnvioController@sincronizar');
    Route::post('envio/{id}/cancelar', 'EnvioController@cancelar');
    Route::get('envio/{id}/etiqueta', 'EnvioController@etiqueta');


    Route::get('report/from-date/{from_date}/{until_date?}/{employee_id?}', 'CajaViejaController@reports');
    Route::get('chart/from-date/{from_date}/{until_date?}', 'CajaViejaController@charts');

    Route::resource('commission', 'CommissionController');
    // Grupo 268 · Prompt 03: el alias viejo (3 segmentos, sin moneda_id) TIENE que quedar
    // registrado ANTES que la ruta nueva (4 segmentos, con {until_date?} opcional) - si no, una
    // URL de 3 segmentos podria matchear la ruta nueva primero (el ultimo segmento opcional la
    // deja aceptar 3 o 4) e interpretar mal los parametros (moneda_id recibiendo la fecha).
    Route::get('seller-commission/{model_id}/{from_date}/{until_date}', 'SellerCommissionController@indexLegacy');
    Route::get('seller-commission/{model_id}/{moneda_id}/{from_date}/{until_date?}', 'SellerCommissionController@index');
    Route::post('seller-commission/saldo-inicial', 'SellerCommissionController@saldoInicial');
    Route::post('seller-commission/pago', 'SellerCommissionController@pago');
    Route::delete('seller-commission/{id}', 'SellerCommissionController@destroy');
    // Panel de comisiones del vendedor (mision comisiones-vendedor-tablas, 24/9/2026): prefijo
    // DISTINTO (`seller-commission-panel`) para no chocar con `seller-commission/{model_id}/
    // {moneda_id}/{from_date}/{until_date?}`, que tambien matchearia 3-4 segmentos. Las rutas de
    // arriba quedan intactas para un SPA sin actualizar.
    Route::get('seller-commission-panel/{seller_id}/{moneda_id}/resumen', 'SellerCommissionController@panelResumen');
    Route::get('seller-commission-panel/{seller_id}/{moneda_id}/liquidadas', 'SellerCommissionController@panelLiquidadas');
    Route::get('seller-commission-panel/{seller_id}/{moneda_id}/pendientes', 'SellerCommissionController@panelPendientes');

    Route::resource('sale-type', 'SaleTypeController');

    Route::get('pagado-por/{model_name}/{model_id}/{debe_id}/{haber_id}', 'PagadoPorController@index');

    Route::resource('provider-order-extra-cost', 'ProviderOrderExtraCostController');

    Route::get('recipe/article-used-in-recipes/{article_id}', 'RecipeController@articleUsedInRecipes');

    Route::resource('task', 'TaskController');
    Route::put('task-finish/{id}', 'TaskController@finish');

    Route::get('inventory-linkage-scope', 'InventoryLinkageScopeController@index');
    Route::resource('inventory-linkage', 'InventoryLinkageController');

    Route::resource('article-property', 'ArticlePropertyController');

    Route::resource('article-property-type', 'ArticlePropertyTypeController');
    
    Route::resource('article-property-value', 'ArticlePropertyValueController');

    Route::post('article-variant', 'ArticleVariantController@store');
    Route::put('article-variant/{id}', 'ArticleVariantController@update');
    Route::delete('article-variant/{id}', 'ArticleVariantController@destroy');
    Route::put('article/{id}/variants-disponibilidad', 'ArticleVariantController@set_disponibilidad_masiva');

    Route::resource('payment-method-installment', 'PaymentMethodInstallmentController');



    // Articles Pre Import
    Route::get('articles-pre-import', 'ArticlesPreImportController@index');
    Route::get('articles-pre-import/from-date/{from_date}/{until_date?}', 'ArticlesPreImportController@index');
    Route::put('articles-pre-import/update-articles', 'ArticlesPreImportController@updateArticles');


    // Articles Pre Import Ranges
    Route::resource('article-pre-import-range', 'ArticlePreImportRangeController');


    // Unidades de medida
    Route::resource('unidad-medida', 'UnidadMedidaController');


    Route::resource('column-position', 'ColumnPositionController');
    // El where() es solo un guard de forma: valida que el segmento sea un identificador valido.
    // La lista completa de preference_type validos vive en TableColumnPreferenceController::assert_preference_type()
    // que aborta 404 para tipos invalidos. Esto evita duplicar la lista de tipos en dos lugares.
    Route::get('table-column-preference/{model_name}/{preference_type}', 'TableColumnPreferenceController@show')
        ->where('preference_type', '[a-z0-9_]+');
    Route::put('table-column-preference/{model_name}/{preference_type}', 'TableColumnPreferenceController@update')
        ->where('preference_type', '[a-z0-9_]+');

    Route::resource('table-column-preferences', 'TableColumnPreferenceCrudController');
    Route::get('pdf-column-options', 'PdfColumnOptionController@index');
    Route::get('pdf-column-options/{id}', 'PdfColumnOptionController@show');
    // Duplica un perfil de diseño de PDF con toda su configuración y columnas (pivots).
    Route::post('pdf-column-profiles/{id}/duplicate', 'PdfColumnProfileController@duplicate');
    // Datos del negocio, logo, nombre y diseño por defecto para el diseñador del encabezado del
    // catálogo de artículos. Va ANTES del resource: si no, el GET lo captura show/{id} con
    // id = "catalog-header-sources" y responde 404.
    Route::get('pdf-column-profiles/catalog-header-sources', 'PdfColumnProfileController@catalog_header_sources');
    // Catálogo de campos, límites y diseño derivado para el diseñador de PDF con cajas (misión
    // diseno-pdf-configurable). Va ANTES del resource por el mismo motivo que la de arriba.
    Route::get('pdf-column-profiles/page-layout-catalog', 'PdfColumnProfileController@page_layout_catalog');
    Route::resource('pdf-column-profiles', 'PdfColumnProfileController');
    // Tipos de hoja de los diseños de PDF: los del sistema y los anchos de comandera propios del
    // negocio (misión diseno-ticket-comandera, 9/10/2026, contrato §3.1).
    Route::get('sheet-types', 'SheetTypeController@index');
    Route::post('sheet-types', 'SheetTypeController@store');

    Route::get('etiqueta-medidas', 'EtiquetaMedidaController@index');
    Route::post('etiqueta-medidas', 'EtiquetaMedidaController@store');
    Route::delete('etiqueta-medidas/{id}', 'EtiquetaMedidaController@destroy');

    Route::resource('price-type-surchage', 'PriceTypeSurchageController');

    // Buscador MANUAL de imágenes de la ficha del artículo (SearchImage.vue): usa estos dos contadores
    // de cuota de Google. Es una búsqueda, no un agente: QUEDAN ABIERTOS a propósito (decisión
    // agentes-ia-extension-unica, 22/10/2026). Lo que sí es de `agentes_ia` es la asignación automática,
    // que arranca en `google/batch-assign-images` (grupo de abajo).
    Route::get('google/custom-search/aumentar-contador', 'GoogleController@aumentar_contador_custom_search');
    Route::get('google/get-current', 'GoogleController@get_current');

    /*
        Búsqueda masiva de peso y medidas (misión medidas-masivas-catalogo, 27/10/2026): Alertas → Catálogo →
        Medidas. Espejo de las rutas de imágenes de abajo, pero FUERA del grupo `agentes_ia` (decisión de
        producto del 27/10/2026): el negocio que la necesita (Masquito) no tiene «Agentes de IA», y activarla
        le prendería el paquete entero (agente personal, bot de WhatsApp...), que no se quiere. Lo que protege
        estas rutas es: la sesión del grupo (auth), la tenencia por dueño (todo filtra por userId()) y el
        acceso maestro para la previa, el lanzamiento, detener y reanudar de catálogo (lo valida
        DimensionSearchRunController, 403 sin él).
        Las rutas fijas (resumen, catalogo, aprobar-varios, rechazar-varios) van ANTES de las que llevan {id},
        y los {id} van restringidos a números.
    */
    Route::get('dimension-search-runs', 'DimensionSearchRunController@index');
    Route::get('dimension-search-runs/resumen', 'DimensionSearchRunController@resumen');
    Route::get('dimension-search-runs/catalogo/previa', 'DimensionSearchRunController@previa_catalogo');
    Route::post('dimension-search-runs/catalogo', 'DimensionSearchRunController@crear_catalogo');
    Route::get('dimension-search-runs/{id}', 'DimensionSearchRunController@show')->where('id', '[0-9]+');
    Route::get('dimension-search-runs/{id}/items', 'DimensionSearchRunController@items')->where('id', '[0-9]+');
    Route::post('dimension-search-runs/{id}/detener', 'DimensionSearchRunController@detener')->where('id', '[0-9]+');
    Route::post('dimension-search-runs/{id}/reanudar', 'DimensionSearchRunController@reanudar')->where('id', '[0-9]+');
    Route::post('dimension-search-items/aprobar-varios', 'DimensionSearchRunController@aprobar_varios');
    Route::post('dimension-search-items/rechazar-varios', 'DimensionSearchRunController@rechazar_varios');
    Route::post('dimension-search-items/{id}/aprobar', 'DimensionSearchRunController@aprobar')->where('id', '[0-9]+');
    Route::post('dimension-search-items/{id}/rechazar', 'DimensionSearchRunController@rechazar')->where('id', '[0-9]+');
    Route::post('dimension-search-items/{id}/quitar', 'DimensionSearchRunController@quitar')->where('id', '[0-9]+');
    // Los sitios de referencia del comercio (misión medidas-sitios-de-referencia, 11/11/2026): leer, cualquiera que ve
    // la solapa; guardar, solo el acceso maestro (lo valida el controlador).
    Route::get('dimension-search-reference-sites', 'DimensionSearchRunController@sitios_de_referencia');
    Route::put('dimension-search-reference-sites', 'DimensionSearchRunController@guardar_sitios_de_referencia');

    /*
        TODO lo que sigue hasta el cierre del grupo es de la extensión `agentes_ia` (misión
        agentes-ia-extension-unica, 22/10/2026): asignación automática de imágenes (la valida un modelo de
        visión), categorías con IA, intentos de búsqueda automática y descripciones con IA. Sin la
        extensión, 403 con «Extensión requerida: agentes_ia».
    */
    Route::middleware('check_extencion_empresa:agentes_ia')->group(function () {
        Route::post('google/batch-assign-images', 'GoogleController@batch_assign_images');

        /*
            Asignaciones inteligentes de imágenes (misión imagenes-catalogo-completo, 27/9/2026):
            Alertas → Imágenes. Las rutas fijas (resumen, catalogo, por-uuid, aprobar-varios) van ANTES
            de las que llevan {id}, y los {id} van restringidos a números: si no, "resumen" o "catalogo"
            se leerían como un id y responderían 404. El controlador habilita las acciones de
            catálogo para el acceso maestro y para el dueño de una cuenta que empezó como prueba.
        */
        Route::get('image-assignment-runs', 'ImageAssignmentRunController@index');
        Route::get('image-assignment-runs/resumen', 'ImageAssignmentRunController@resumen');
        // Misión tope-serper-demos (23/10/2026): búsquedas de la demo que le quedan al comercio.
        Route::get('image-assignment-runs/tope-demo', 'ImageAssignmentRunController@tope_demo');
        Route::get('image-assignment-runs/catalogo/previa', 'ImageAssignmentRunController@previa_catalogo');
        Route::post('image-assignment-runs/catalogo', 'ImageAssignmentRunController@crear_catalogo');
        Route::get('image-assignment-runs/por-uuid/{uuid}', 'ImageAssignmentRunController@por_uuid');
        Route::get('image-assignment-runs/{id}', 'ImageAssignmentRunController@show')->where('id', '[0-9]+');
        Route::get('image-assignment-runs/{id}/items', 'ImageAssignmentRunController@items')->where('id', '[0-9]+');
        Route::post('image-assignment-runs/{id}/detener', 'ImageAssignmentRunController@detener')->where('id', '[0-9]+');
        Route::post('image-assignment-runs/{id}/reanudar', 'ImageAssignmentRunController@reanudar')->where('id', '[0-9]+');
        Route::post('image-assignment-items/aprobar-varios', 'ImageAssignmentRunController@aprobar_varios');
        Route::post('image-assignment-items/rechazar-varios', 'ImageAssignmentRunController@rechazar_varios');
        Route::post('image-assignment-items/{id}/aprobar', 'ImageAssignmentRunController@aprobar')->where('id', '[0-9]+');
        Route::post('image-assignment-items/{id}/rechazar', 'ImageAssignmentRunController@rechazar')->where('id', '[0-9]+');
        Route::post('image-assignment-items/{id}/quitar', 'ImageAssignmentRunController@quitar')->where('id', '[0-9]+');

        /*
            Categorización con IA en tres modelos (misión categorizacion-tres-modelos, 5/10/2026): Alertas →
            Catálogo → Categorías. Contrato B del plan (§6). Las rutas fijas (resumen, actual,
            aprobar-varios, rechazar-varios) van ANTES de las que llevan {id}, y los {id} van restringidos a
            números: si no, "resumen" o "actual" se leerían como un id. Elegir, volver atrás, aprobar y
            rechazar son solo para el dueño o el acceso maestro (403 `solo_el_dueno`, lo valida el
            controlador); un id de otro comercio responde 404 igual que uno inexistente.
        */
        Route::get('category-proposal-runs/resumen', 'CategoryProposalRunController@resumen');
        Route::get('category-proposal-runs/actual', 'CategoryProposalRunController@actual');
        Route::put('category-proposal-runs/{id}/visto', 'CategoryProposalRunController@visto')->where('id', '[0-9]+');
        Route::get('category-proposal-runs/{id}/items', 'CategoryProposalRunController@items')->where('id', '[0-9]+');
        Route::post('category-proposal-runs/{id}/elegir', 'CategoryProposalEleccionController@elegir')->where('id', '[0-9]+');
        Route::post('category-proposal-runs/{id}/volver-atras', 'CategoryProposalEleccionController@volver_atras')->where('id', '[0-9]+');
        Route::post('category-proposal-items/aprobar-varios', 'CategoryProposalItemController@aprobar_varios');
        Route::post('category-proposal-items/rechazar-varios', 'CategoryProposalItemController@rechazar_varios');
        Route::post('category-proposal-items/{id}/aprobar', 'CategoryProposalItemController@aprobar')->where('id', '[0-9]+');
        Route::post('category-proposal-items/{id}/rechazar', 'CategoryProposalItemController@rechazar')->where('id', '[0-9]+');

        // Diagnóstico de intentos de búsqueda de imagen automática (grupo 201): últimas corridas y detalle por corrida.
        Route::get('article-image-search-attempts/recent', 'ArticleImageSearchAttemptController@recent_batches');
        // Resumen reconstruido de una corrida (grupo 217, prompt 03): mismo objeto que el payload de Pusher.
        Route::get('article-image-search-attempts/summary/{batch_uuid}', 'ArticleImageSearchAttemptController@summary');
        Route::get('article-image-search-attempts/batch/{batch_uuid}', 'ArticleImageSearchAttemptController@by_batch');

        // Descripciones inteligentes: preview individual, guardado, batch masivo (job + Pusher) y revisión.
        Route::post('article-description-ai/preview/{article_id}', 'ArticleDescriptionAiController@preview');
        Route::post('article-description-ai/store/{article_id}', 'ArticleDescriptionAiController@store');
        Route::post('article-description-ai/batch-generate', 'ArticleDescriptionAiController@batch_generate');
        Route::get('article-description-ai/pending-review', 'ArticleDescriptionAiController@pending_review');
        Route::put('article-description-ai/approve/{id}', 'ArticleDescriptionAiController@approve');
        Route::delete('article-description-ai/discard/{id}', 'ArticleDescriptionAiController@discard');

        /*
            Alertas → Catálogo → Descripciones (misión alertas-descripciones, 14/10/2026): las que la IA no
            pudo confirmar (A revisar) y las de IA ya publicadas. Contrato §1.4 del plan. Las rutas fijas
            (resumen, revision, aprobar-varios, descartar-varios) van ANTES de las que llevan
            {article_id}, y ese parámetro va restringido a números. Las ve cualquier sesión del comercio,
            como Imágenes; lo de otro comercio responde 404.
        */
        Route::get('article-description-ai/resumen', 'ArticleDescriptionReviewController@resumen');
        Route::get('article-description-ai/revision', 'ArticleDescriptionReviewController@revision');
        Route::post('article-description-ai/revision/aprobar-varios', 'ArticleDescriptionReviewController@aprobar_varios');
        Route::post('article-description-ai/revision/descartar-varios', 'ArticleDescriptionReviewController@descartar_varios');
        Route::post('article-description-ai/revision/{article_id}/aprobar', 'ArticleDescriptionReviewController@aprobar')->where('article_id', '[0-9]+');
        Route::post('article-description-ai/revision/{article_id}/descartar', 'ArticleDescriptionReviewController@descartar')->where('article_id', '[0-9]+');
        Route::put('article-description-ai/revision/{article_id}/publicada', 'ArticleDescriptionReviewController@publicada')->where('article_id', '[0-9]+');
        Route::post('article-description-ai/revision/{article_id}/quitar', 'ArticleDescriptionReviewController@quitar')->where('article_id', '[0-9]+');
    });


    Route::post('payment-plan', 'PaymentPlanController@store');
    // Total, pagado y saldo de una venta para el modal «Nuevo plan de pago» (misión planes-de-pago-saldo-y-dolares).
    Route::get('payment-plan/saldo-de-venta/{sale_id}', 'PaymentPlanController@saldo_de_venta')->where('sale_id', '[0-9]+');

    Route::resource('payment-plan-cuota', 'PaymentPlanCuotaController');
    Route::get('payment-plan-cuota/{estado}/from-date/{from_date?}/{until_date?}', 'PaymentPlanCuotaController@index');


    Route::resource('tienda-nube-order', 'TiendaNubeOrderController');
    Route::get('tienda-nube-order/from-date/{from_date?}/{until_date?}', 'TiendaNubeOrderController@index');

    Route::get('tienda-nube-order-status', 'TiendaNubeOrderStatusController@index');

    Route::get('moneda', 'MonedaController@index');

    Route::get('pais-exportacion', 'PaisExportacionController@index');

    // Route::resource('current-acount-payment-method-discount', 'CurrentAcountPaymentMethodDiscountController');

    Route::resource('provincia', 'ProvinciaController');

    Route::resource('provider-discount', 'ProviderDiscountController');

    Route::resource('client-reputation', 'ClientReputationController');

    Route::resource('expense-category', 'ExpenseCategoryController');

    // Categorías de ML para el formulario del artículo (misión mercado-libre-integracion): andan
    // SIN cuenta conectada (catálogo público, con token de app). Van antes del resource para que
    // `meli-category/resolve` no lo tome nadie más.
    Route::get('meli-category-predictor', 'MeliCategoryController@predictor');
    Route::get('meli-category-children/{meli_category_id?}', 'MeliCategoryController@children');
    Route::post('meli-category/resolve', 'MeliCategoryController@resolve');

    Route::resource('meli-category', 'MeliCategoryController');
    Route::get('meli-category-predictor/{article_name}', 'MeliCategoryController@category_predictor');
    Route::get('meli-category-predictor/asignar-meli-category/{article_id}/{mercado_libre_category_id}', 'MeliCategoryController@asignar_meli_category');



    Route::resource('article-meli-attribute', 'ArticleMeliAttributeController');

    Route::get('meli-listing-type', 'MeliListingTypeController@index');
    Route::get('meli-buying-mode', 'MeliBuyingModeController@index');
    Route::get('meli-item-condition', 'MeliItemConditionController@index');

    Route::get('sync-to-meli-article/from-date/{from_date?}/{until_date?}', 'SyncToMeliArticleController@index');
    Route::get('sync-to-meli-article/errores-vigentes', 'SyncToMeliArticleController@errores_vigentes');
    Route::get('sync-to-meli-article/resumen', 'SyncToMeliArticleController@resumen');
    
    Route::get('sync-from-meli-article/from-date/{from_date?}/{until_date?}', 'SyncFromMeliArticleController@index');
    Route::get('sync-from-meli-article/{id}', 'SyncFromMeliArticleController@show');
    Route::post('sync-from-meli-article', 'SyncFromMeliArticleController@store');
    Route::delete('sync-from-meli-article/{id}', 'SyncFromMeliArticleController@destroy');
    
    Route::get('sync-from-meli-order/from-date/{from_date?}/{until_date?}', 'SyncFromMeliOrderController@index');
    Route::post('sync-from-meli-order', 'SyncFromMeliOrderController@store');

    Route::get('sale-channel', 'SaleChannelController@index');

    Route::resource('article-ubication', 'ArticleUbicationController');
    Route::put('article-ubication/article/{article_id}', 'ArticleUbicationController@update_article');

    Route::resource('stock-suggestion', 'StockSuggestionController');
    Route::post('stock-suggestion/{id}/create-deposit-movement', 'StockSuggestionController@create_deposit_movement');
    Route::post('stock-suggestion-article', 'StockSuggestionArticleController@ver_por_deposito');



    Route::get('sync-to-tn-article/from-date/{from_date?}/{until_date?}', 'SyncToTNArticleController@index');
    Route::get('sync-to-tn-article/failed-count', 'SyncToTNArticleController@failed_count');


    Route::resource('article-price-range', 'ArticlePriceRangeController');

    Route::resource('turno-caja', 'TurnoCajaController');

    Route::resource('resumen-caja', 'ResumenCajaController');
    Route::get('resumen-caja/from-date/{from_date?}/{until_date?}', 'ResumenCajaController@index');

    Route::resource('tag', 'TagController');

    Route::get('import-status', 'ImportStatusController@index');

    /*
     * Procesos en segundo plano del comercio (misión procesos-en-segundo-plano, 18/9/2026):
     * la píldora de arriba a la derecha, el modal y el detalle. `vistos` va ANTES de `{id}`
     * a propósito, aunque hoy no choquen: si algún día la de `{id}` se vuelve un resource, el
     * literal tiene que seguir ganando.
     */
    Route::get('background-processes', 'BackgroundProcessController@index');
    Route::put('background-processes/vistos', 'BackgroundProcessController@vistos');
    Route::get('background-processes/{id}', 'BackgroundProcessController@show');
    Route::put('background-processes/{id}/visto', 'BackgroundProcessController@visto');


    /*
    |--------------------------------------------------------------------------
    | Production V2 (Batches)
    |--------------------------------------------------------------------------
    | Convención:
    | - production-batches: CRUD de lotes
    | - production-batch-movements: CRUD de movimientos (store/destroy/show opcional)
    | - preview + update_inputs: acciones específicas
    */

    Route::resource('recipe', 'RecipeController');
    Route::post('recipe/search-article', 'RecipeController@search_article');


    // Lotes (CRUD común)
    Route::resource('production-batch', 'ProductionBatchController');
    Route::get('production-batch/from-date/{from_date?}/{until_date?}', 'ProductionBatchController@index');

    // Movimientos (resource para comunes)
    // Nota: si no querés index/show/update, podés limitarlo con only()
    Route::resource('production-batch-movement', 'ProductionBatchMovementController');

    // Preview de movimiento (para calcular insumos planificados y devolver la tablita editable)
    Route::post('production-batch-movement/preview', 'ProductionBatchMovementController@preview');


    // Editar consumos reales del movimiento (delta de stock)
    Route::put('production-batch-movement/inputs/{id}', 'ProductionBatchMovementController@update_inputs');

    Route::resource('recipe-route', 'RecipeRouteController');

    Route::resource('recipe-route-type', 'RecipeRouteTypeController');
    Route::resource('production-batch-status', 'ProductionBatchStatusController');

    Route::resource('production-batch-movement-type', 'ProductionBatchMovementTypeController');

    // Multinivel de produccion (misión produccion-v2-multinivel, 26/8/2026)
    Route::resource('order-production-status-group', 'OrderProductionStatusGroupController');
    // -- ancla: las rutas de potencial de armado y de duplicar receta van acá abajo --
    Route::get('potencial-de-armado', 'PotencialDeArmadoController@index');
    Route::post('recipe/{id}/duplicar', 'RecipeController@duplicar');

    Route::resource('c-a-payment-method-type', 'CAPaymentMethodTypeController');




    Route::resource('sale-status', 'SaleStatusController');

    // Motivos de eliminación de ventas (misión ventas-eliminadas-y-devoluciones): ABM -> Ventas y modal de eliminar.
    Route::resource('sale-deletion-reason', 'SaleDeletionReasonController')->except(['create', 'edit']);

    // Diseños de Vender (misión diseno-vender-configurable, 28/9/2026): ABM -> Ventas -> "Diseños de Vender".
    // Sin create/edit: no hay vistas de servidor, y así `vender-layout/create` cae en show() y da 404.
    Route::resource('vender-layout', 'VenderLayoutController')->except(['create', 'edit']);

    // Diseños de etiquetas de góndola (misión disenos-etiquetas-gondola, 29/9/2026): ABM -> Artículos -> "Diseños de etiquetas".
    // El PDF sigue saliendo por la ruta web article/tickets-pdf/{ids}, ahora con ?article_ticket_design_id=.
    Route::resource('article-ticket-design', 'ArticleTicketDesignController')->except(['create', 'edit']);

    // Token del link de un PDF para compartir (misión pdf-de-venta-publico, 10/10/2026): el botón de
    // WhatsApp de la SPA lo suma como ?t= al link de la venta o del presupuesto. Solo para recursos del
    // dueño de la sesión y de los tipos que admiten token; si no, 404.
    Route::get('pdf-link/{tipo}/{id}', 'PdfLinkController@show');


});


// Bot WhatsApp para clientes finales
// Webhook público (Kapso lo llama sin auth)
Route::post('whatsapp-bot/webhook', 'WhatsappBotController@receive');

// Configuración autenticada (singleton por empresa; POST/PUT con o sin id para el ABM de empresa-spa).
// Misión agentes-ia-extension-unica (22/10/2026): el bot de WhatsApp a clientes es de `agentes_ia`, así
// que su configuración exige la extensión (403 sin ella). El webhook de arriba no tiene sesión: el
// gate de la extensión lo hace WhatsappBotController::receive() con el dueño de la instancia.
Route::middleware(['auth:sanctum', 'check_extencion_empresa:agentes_ia'])->group(function () {
    Route::get('whatsapp-bot/config', 'WhatsappBotController@get_config');
    Route::post('whatsapp-bot/config', 'WhatsappBotController@update_config');
    Route::put('whatsapp-bot/config', 'WhatsappBotController@update_config');
    Route::put('whatsapp-bot/config/{id}', 'WhatsappBotController@update_config');
});

// Endpoints REST del módulo de chats de WhatsApp con clientes (grupo 137, Prompt 02),
// gateados por auth Sanctum + la extensión 'agentes_ia' (ver ExtencionAgentesIaSeeder).
Route::middleware(['auth:sanctum', 'check_extencion_empresa:agentes_ia'])->group(function () {
    Route::get('whatsapp-chats', 'WhatsappChatController@index');

    // Contrato 3 de la misión sugerencia-ia-como-borrador. Va ANTES de cualquier
    // `whatsapp-chats/{id}` para que 'resumen' no caiga adentro de ese `{id}` en vez de resolver
    // a este endpoint (el `GET whatsapp-chats/{id}` puro existe desde la misión patch-chat-nuevo-en-vivo,
    // justo debajo, y además lleva un `where` numérico por si alguien reordena las rutas).
    Route::get('whatsapp-chats/resumen', 'WhatsappChatController@resumen');

    // Grupo «Errores» del Resumen de WhatsApp (misión errores-whatsapp-resumen): lista por tipo y marcar visto/resuelto.
    // Mismo gate que el resumen (agentes_ia), sin permiso propio.
    Route::get('whatsapp-errors', 'WhatsappErrorEventController@index');
    Route::put('whatsapp-errors/seen', 'WhatsappErrorEventController@mark_seen');
    Route::put('whatsapp-errors/resolve', 'WhatsappErrorEventController@resolve');

    // Un chat suelto, con la misma forma que una fila del índice (misión patch-chat-nuevo-en-vivo): la SPA lo pide
    // cuando el broadcast `WhatsappChatUpdated` trae un chat que todavía no está en su bandeja (un cliente que escribe
    // por primera vez), en vez de recargar el índice entero.
    Route::get('whatsapp-chats/{id}', 'WhatsappChatController@show')->where('id', '[0-9]+');

    Route::get('whatsapp-chats/{id}/messages', 'WhatsappChatController@messages');
    Route::post('whatsapp-chats', 'WhatsappChatController@store');
    Route::post('whatsapp-chats/{id}/messages', 'WhatsappChatController@send_message');
    Route::post('whatsapp-chats/{id}/suggest', 'WhatsappChatController@suggest')
        ->name('whatsapp.suggest')
        ->middleware('throttle:prueba-simular-agente');
    Route::post('whatsapp-chats/{id}/summary', 'WhatsappChatController@summary');
    Route::put('whatsapp-chats/{id}/toggle-ai', 'WhatsappChatController@toggle_ai');
    Route::put('whatsapp-chats/{id}/ai-mode', 'WhatsappChatController@set_ai_mode');
    Route::put('whatsapp-chats/{id}/link-client', 'WhatsappChatController@link_client');
    Route::put('whatsapp-chats/{id}/read', 'WhatsappChatController@mark_read');
    // Marcar como no leído (clic derecho en la lista de chats): unread_count 0 -> 1.
    Route::put('whatsapp-chats/{id}/unread', 'WhatsappChatController@mark_unread');
    // Misión senal-pedidos-y-consultas-del-agente: «Ya lo atendí», apaga el pedido o la consulta que el agente dejó marcados.
    Route::put('whatsapp-chats/{id}/resolve-follow-up', 'WhatsappChatController@resolve_follow_up');

    // Descarga del adjunto de un mensaje (misión whatsapp-sidebar-multimedia). Va ADENTRO de
    // este grupo y no suelta: los audios y las fotos de una conversación viven en el disco
    // `local`, fuera del docroot, justamente porque `/storage/{path}` de routes/web.php es
    // público y sin auth. Esta es la única puerta, y suma el chequeo de pertenencia del chat.
    Route::get('whatsapp-chats/{chat_id}/media/{message_id}', 'WhatsappChatController@media');

    // Envío de una foto o un audio desde el composer (misión whatsapp-sidebar-multimedia).
    // Multipart: `file` + `caption` opcional. Solo dentro de la ventana de 24 h de Meta; fuera
    // de ella devuelve 422 `fuera_de_ventana` SIN salir a Kapso, y el front ofrece plantillas.
    Route::post('whatsapp-chats/{id}/media', 'WhatsappChatController@send_media');

    // Envío de plantilla de Meta (grupo 137, Prompt 04): único camino cuando la ventana de 24 h está cerrada.
    Route::post('whatsapp-chats/{id}/send-template', 'WhatsappChatController@send_template');

    // Comprobante de venta enviado por el agente (grupo 137, Prompt 05): botón manual del modal de Ventas.
    Route::post('sales/{id}/send-whatsapp-agent', 'SaleController@send_whatsapp_agent');

    // Recordatorio de cobro por WhatsApp desde el módulo de alertas, solapa Cobros (misión
    // recordatorio-cobro-whatsapp). Van adentro de ESTE grupo y no sueltas: el recordatorio es
    // del módulo de WhatsApp, así que si la empresa no tiene la extensión no tiene por dónde
    // mandarlo. Las cuatro piden además el permiso `alerts.recordatorio_cobro` (403 sin él),
    // que se chequea adentro del controller.
    //
    // 🔴 Ninguna recibe `sale_ids`: reciben `client_id` y `dias`, y el backend recalcula la
    // query con el recorte del usuario autenticado.
    Route::get('recordatorio-cobro/preview/{client_id}', 'RecordatorioCobroController@preview');
    Route::post('recordatorio-cobro/enviar', 'RecordatorioCobroController@enviar');
    Route::post('recordatorio-cobro/enviar-masivo', 'RecordatorioCobroController@enviar_masivo');
    Route::get('recordatorio-cobro/lote/{lote_uuid}', 'RecordatorioCobroController@estado_lote');

    // CRUD de plantillas de WhatsApp (grupo 137, Prompt 04).
    Route::get('whatsapp-templates', 'WhatsappTemplateController@index');
    Route::post('whatsapp-templates', 'WhatsappTemplateController@store');
    Route::put('whatsapp-templates/{id}', 'WhatsappTemplateController@update');
    Route::delete('whatsapp-templates/{id}', 'WhatsappTemplateController@destroy');
    Route::put('whatsapp-templates/{id}/solicitar-alta', 'WhatsappTemplateController@solicitar_alta');

    // Confirmación humana de la respuesta del agente (grupo 137, misión whatsapp-agente).
    Route::put('whatsapp-chats/messages/{message_id}/confirm', 'WhatsappChatController@confirm_ai_message');
    Route::delete('whatsapp-chats/messages/{message_id}', 'WhatsappChatController@discard_ai_message');

    // Edita o pausa una respuesta pendiente (contrato 2 de la misión
    // sugerencia-ia-como-borrador): el "clic para editar" de la burbuja `a_confirmar`.
    Route::put('whatsapp-chats/messages/{message_id}', 'WhatsappChatController@update_ai_message');

    // Aprendizajes del agente (misión aprendizajes-agente-wpp): «Corregir» una respuesta ya enviada (cualquier
    // usuario del negocio) y la pantalla de reglas aprendidas (sólo dueño; el controller responde 403 solo_dueno).
    Route::post('whatsapp-chats/messages/{message_id}/correction', 'WhatsappChatController@correct_ai_message');
    Route::get('whatsapp-agent-learnings', 'WhatsappAgentLearningController@index');
    Route::put('whatsapp-agent-learnings/rules/{id}', 'WhatsappAgentLearningController@update_rule');
    Route::put('whatsapp-agent-learnings/rules/{id}/status', 'WhatsappAgentLearningController@set_rule_status');
    Route::post('whatsapp-agent-learnings/corrections/{id}/retry', 'WhatsappAgentLearningController@retry_correction');
    Route::put('whatsapp-agent-learnings/corrections/{id}/resolve-notice', 'WhatsappAgentLearningController@resolve_notice');

    // Inyecta un mensaje entrante como si lo hubiera mandado el cliente (solo dueño). Corre
    // exactamente el mismo camino que el webhook real: ventana de 24 h, debounce y agente.
    // Throttle propio y bajo, contra los 300/min genéricos: cada llamada gasta un embedding
    // pago de OpenAI más una respuesta paga de Anthropic. 10 por minuto alcanza de sobra para
    // probar la agrupación de mensajes seguidos y le pone un techo real al gasto.
    // La respuesta que genera el agente para un entrante simulado NO sale por Kapso: la frena
    // WhatsappBotSendService::chat_en_simulacion(), y el porqué está escrito ahí.
    Route::post('whatsapp-bot/simulate-inbound', 'WhatsappBotController@simulate_inbound')
        ->middleware('throttle:prueba-simular-agente');
});

// Callback público Mercado Libre (notificaciones); sin auth Sanctum.
Route::post('meli/notifications', 'MeLiOrderController@receive_notification');

// Callback público OAuth Mercado Pago (grupo 170, prompt 598): redirect del navegador del
// comercio de vuelta a este backend tras autorizar en Mercado Pago. Sin auth Sanctum a
// propósito (el navegador no manda el bearer token del SPA en esta redirección); el comercio se
// identifica mediante el `state` aleatorio que connect persistió y que este endpoint valida.
Route::get('integraciones/mercadopago/callback', 'MercadoPagoOAuthController@callback');

// Callback público OAuth Zippin (grupo 171, prompt 599): redirect del navegador del comercio de
// vuelta a este backend tras autorizar en Zippin. Sin auth Sanctum a propósito (el navegador no
// manda el bearer token del SPA en esta redirección); el comercio se identifica mediante el
// `state` aleatorio que connect persistió y que este endpoint valida.
Route::get('integraciones/zippin/callback', 'ZippinOAuthController@callback');

// Webhook público de Zipnova (misión zipnova-envios, 14/9/2026): Zipnova hace POST acá con
// cada cambio de estado de un envío. Sin auth a propósito (Zipnova no tiene sesión); no se
// confía en el payload: el controller re-consulta el envío con las credenciales del comercio y
// responde SIEMPRE 200, porque un 4xx hace que Zipnova reintente cada hora durante 12 horas.
// Throttle propio, como los otros webhooks públicos.
Route::post('zipnova/webhook', 'ZipnovaWebhookController@receive')
        ->middleware('throttle:120,1');


// Grupo 211: export de articulos para flujos automatizados externos (n8n). Sin auth a proposito
// (decision de Lucas): el consumidor solo pega una URL. El comercio se identifica por el
// articles_export_key aleatorio del path, que ademas resuelve el user_id — nunca se acepta un
// user_id por parametro. Throttle propio para que una corrida mal configurada no tumbe la base.
Route::get('integraciones/articulos/{export_key}', 'Integraciones\ArticulosExportController@index')
        ->middleware('throttle:120,1');

// Sugerencias inteligentes de stock (v2): rutas de la vista propia, gateadas por auth Sanctum +
// la extensión 'agentes_ia' (ver ExtencionAgentesIaSeeder). Las tres
// rutas viejas del módulo (resource + create-deposit-movement + stock-suggestion-article) quedan
// arriba SIN gate a propósito: son el flujo de modales que conservan los clientes sin la
// extensión, y create-deposit-movement lo comparten los dos flujos.
Route::middleware(['auth:sanctum', 'check_extencion_empresa:agentes_ia'])->group(function () {
    Route::get('stock-suggestion/{id}/articles', 'StockSuggestionController@articles');
    // Reintento del resumen IA desde la vista: el job no reintenta solo
    // ($tries = 1, D29), este botón es el camino de vuelta tras un 529.
    Route::post('stock-suggestion/{id}/resumen', 'StockSuggestionController@regenerar_resumen');
});

/*
 * OAuth del MCP para ChatGPT (misión mcp-chatgpt-oauth, 14/12/2026): registro dinámico del cliente y canje del código o del
 * refresh token. FUERA de `auth:sanctum` a propósito: ChatGPT es un cliente público y todavía no tiene ninguna credencial
 * (sin Bearer, DelimitarAccesoPorToken los deja pasar). La seguridad es PKCE, el `redirect_uri` registrado y el límite de
 * pedidos de cada punto (limitadores con clave propia en RouteServiceProvider). Con `mcp_oauth.enabled = false` dan 404.
 */
Route::post('mcp/oauth/register', 'McpOauthController@registrar')->middleware('throttle:mcp-oauth-registro');
Route::post('mcp/oauth/token', 'McpOauthController@token')->middleware('throttle:mcp-oauth-token');

// Chat con el asistente de IA del negocio (misión chat-ia-y-modulo-ia), gateado por auth
// Sanctum + la extensión 'agentes_ia' (ver ExtencionAgentesIaSeeder). La tenencia adentro
// del controller es por PERSONA (auth_user_id + user_id): el gate corta a quien no tiene la
// extensión, el filtro doble corta al empleado que quiera leer los chats del dueño. El POST
// del mensaje guarda y despacha el job de respuesta; el evento del canal privado avisa con
// ids y la SPA busca el texto acá (show_message, también usado por el polling de respaldo).
Route::middleware(['auth:sanctum', 'check_extencion_empresa:agentes_ia'])->group(function () {
    // Encima del gate de extensión, SOLO EL DUEÑO (o admin_access / acceso maestro) usa el chat:
    // decisión de Lucas del 16/9/2026. Es el mismo criterio y el mismo MostradorHelper::puede_ver()
    // que ya gateaba el mostrador, porque es el mismo módulo y el chat contesta lo mismo que traen
    // los informes: cobranzas, deudas y compras. La tenencia doble del controller no se va a ningún
    // lado — un empleado ya no llega, pero la defensa en profundidad se queda.
    Route::middleware('solo_el_dueno_ia:historial')->group(function () {
        Route::get('ai-conversations', 'AiConversationController@index');
        Route::delete('ai-conversations/{id}', 'AiConversationController@destroy');
        // Renombrar y fijar desde la barra lateral de la app (misión app-ia-y-memoria, contrato C5).
        Route::patch('ai-conversations/{id}', 'AiConversationController@update');
        Route::get('ai-conversations/{id}/messages', 'AiConversationController@messages');
        Route::post('ai-conversations/{id}/messages', 'AiConversationController@send_message');
        Route::get('ai-conversations/{id}/messages/{message_id}', 'AiConversationController@show_message');

        /*
         * El binario de una foto que el dueño mandó por WhatsApp (misión
         * asistente-capacidades-y-hilos, P5). Es la `url` que viaja en `imagenes` de cada mensaje.
         *
         * 🔴 VA ACÁ ADENTRO Y NO EN NINGÚN LADO PÚBLICO: la foto vive en el disco `local`
         * (privado) y puede ser la factura de un proveedor, con CUIT y precios de compra. Mismo
         * gate que el resto del chat, y adentro la misma tenencia doble. Va POR ID DE MENSAJE y no
         * colgada de la conversación porque la SPA tiene el mensaje a mano y no siempre la
         * conversación (el globo optimista del POST); la conversación igual se chequea adentro.
         */
        Route::get('ai-mensajes/{message_id}/imagen/{orden}', 'AiConversationController@imagen_de_mensaje');

        /*
         * La nota de voz y los archivos (PDF, Excel, CSV) que el dueño mandó desde la app (misión
         * app-ia-y-memoria, contrato C5). Mismo criterio que la foto de arriba: disco `local`, mismo gate
         * y la misma tenencia doble adentro; son las `url` de `audio` y `archivos` de cada mensaje.
         */
        Route::get('ai-mensajes/{message_id}/audio', 'AiConversationController@audio_de_mensaje');
        Route::get('ai-mensajes/{message_id}/archivo/{orden}', 'AiConversationController@archivo_de_mensaje');

        /*
         * Me gusta / no me gusta de una respuesta del agente, con el comentario del no me gusta (misión
         * agente-mejoras-uso-real, 29/10/2026). La usan el chat del sistema y la app; la lee el análisis
         * diario de las 22 h. Misma tenencia doble que el resto del chat.
         */
        Route::put('ai-mensajes/{message_id}/valoracion', 'AiConversationController@valorar_mensaje');

        // Tarjetas de carga del asistente (misión asistente-ia-acciones): confirmar ejecuta el gasto,
        // el pago o la tarea por el mismo camino que la pantalla, autenticado como la persona y con
        // candado contra el doble clic; cancelar la cierra sin escribir nada. Misma tenencia doble que
        // el resto del chat (AiConversationController::conversacion_de_la_persona()).
        Route::post('ai-conversations/{id}/acciones/{accion_id}/confirmar', 'AiConversationController@confirmar_accion');
        Route::post('ai-conversations/{id}/acciones/{accion_id}/cancelar', 'AiConversationController@cancelar_accion');
    });

    Route::middleware('solo_el_dueno_ia')->group(function () {
        Route::post('ai-conversations', 'AiConversationController@store');

        /*
         * La app «ComercioCity IA» (misión app-ia-y-memoria, 29/10/2026, contrato C5): quién es y qué sabe
         * este sistema, y cerrar sesión (revocar su token). Mismo gate que el chat: la app es este chat
         * visto desde otro lado. 🔴 La app nunca llama a `GET api/user` (corre el candado de sesión única).
         */
        Route::get('ia-app/yo', 'IaAppController@yo');
        Route::delete('ia-app/token', 'IaAppController@revocar_token');
        // El dictado del cuestionario de inicio: un audio que vuelve como texto (OpenAI).
        Route::post('ia-app/transcribir', 'IaAppController@transcribir');
        // La imagen que generó el agente (la `url` del bloque `imagen_generada`), con tenencia por dueño.
        Route::get('ia-imagenes/{uuid}', 'IaAppController@imagen_generada');

        /*
         * Lo que abren las menciones del chat (misión agente-ia-mano-derecha, §2 y §3 del
         * contrato): la ficha del artículo al pasar el mouse por encima de su nombre, y el cliente
         * con sus cuentas para abrir el modal de cuenta corriente al hacerle clic.
         *
         * 🔴 Van EN PLURAL (`articles/`, `clients/`) y no pegadas a los resources `article` y
         * `client`, que están en singular: así no las captura el `show` de ningún resource y no
         * dependen de dónde se declare cada una.
         *
         * Mismo gate que el resto del chat —extensión + solo el dueño— porque son parte del mismo:
         * las dos existen para lo que el chat nombró y no se usan desde ninguna otra pantalla. La
         * tenencia por `user_id` la resuelve igual cada controller, que es la que de verdad corta.
         */
        Route::get('articles/{id}/ficha-asistente', 'ArticleController@ficha_asistente');
        Route::get('clients/{id}/para-cuenta-corriente', 'ClientController@para_cuenta_corriente');

        /*
         * El servidor MCP (misión asistente-mcp, 22/9/2026): el mismo asistente, expuesto por el
         * Model Context Protocol para que Claude Desktop, Claude Code, la API de Anthropic o
         * cualquier cliente MCP se conecten AL SISTEMA DE ESTE CLIENTE y vean exactamente las
         * mismas herramientas que la pantalla (tools/list es el registro, tools/call es el
         * despacho, resources/* es el catálogo de entidades). JSON-RPC 2.0 sobre POST; GET
         * contesta 405 (no hay streams); DELETE cierra la sesión.
         *
         * 🔴 VA EN ESTE GATE Y NO EN EL auth:sanctum GRANDE porque un cliente MCP ES la persona
         * que abre el chat, con un token personal en vez de la cookie: lo que puede hacer desde
         * Claude Desktop es lo que puede hacer desde el panel, ni más ni menos. Por eso pide la
         * extensión y pasa por solo_el_dueno_ia, y encima McpController exige que el token tenga
         * la habilidad `mcp` (un token de otro uso no entra).
         *
         * `mcp/conexion` es la administración de esa clave desde el modal de configuración del
         * asistente (crear, ver el estado, revocar); el token viaja UNA sola vez, al crearlo.
         */
        // El maestro puede auditar la conexión MCP como el dueño; soporte firmado conserva su bloqueo.
        Route::middleware('solo_el_dueno_ia:sesion_propia')->group(function () {
            Route::post('mcp', 'McpController@post');
            Route::get('mcp', 'McpController@get');
            Route::delete('mcp', 'McpController@delete');
            Route::get('mcp/conexion', 'McpConexionController@estado');
            Route::post('mcp/conexion', 'McpConexionController@crear');
            Route::delete('mcp/conexion', 'McpConexionController@revocar');
            // Misión mcp-listas-excel: el permiso «Puede importar Excel» de la clave (sólo desde el sistema).
            Route::put('mcp/conexion/permisos', 'McpConexionController@permisos');
            // Misión mcp-chatgpt-oauth: la conexión de ChatGPT por OAuth, administrada desde el sistema (404 con el OAuth apagado).
            Route::get('mcp/conexion/chatgpt', 'McpConexionController@estado_chatgpt');
            Route::put('mcp/conexion/chatgpt/permisos', 'McpConexionController@permisos_chatgpt');
            Route::delete('mcp/conexion/chatgpt', 'McpConexionController@desconectar_chatgpt');
        });

        /*
         * La memoria de contexto del agente y el cuestionario de inicio de la app (misión
         * app-ia-y-memoria, E2, 29/10/2026, contrato C5). La memoria es del COMERCIO: se lee y se
         * escribe en el dueño (UserHelper::user(true)), con revisión en cada escritura. El PUT es la
         * edición del dueño desde la app; el cuestionario escribe la memoria de forma determinista y la
         * confianza en la misma columna que `user/asistente-config`. Mismo gate que el chat.
         */
        Route::get('agente-contexto', 'AgenteContextoController@index');
        Route::put('agente-contexto', 'AgenteContextoController@update');
        Route::get('ia-app/cuestionario', 'IaCuestionarioController@show');
        Route::post('ia-app/cuestionario', 'IaCuestionarioController@store');
        Route::post('ia-app/cuestionario/saltear', 'IaCuestionarioController@saltear');
        // Cómo quiere que le respondan, cambiado desde la configuración de la app: body parcial
        // {largo?, forma?, confianza?}; reescribe solo el bloque de preferencias de la memoria.
        Route::patch('ia-app/preferencias', 'IaCuestionarioController@preferencias');
    });

    // El mostrador del módulo IA (misión modulo-ia-mostrador): el escritorio de informes
    // del dueño, un informe abierto y su conversación. Mismo gate que el chat; encima, el
    // controlador deja pasar SOLO al dueño (o admin_access): los informes traen cobranzas
    // y deudas. La conversación que crea el POST es una AiConversation común, y la SPA
    // sigue por las rutas de ai-conversations de arriba.
    Route::get('mostrador/reportes', 'MostradorController@index');
    Route::get('mostrador/reportes/{id}', 'MostradorController@show');
    Route::post('mostrador/reportes/{id}/conversacion', 'MostradorController@conversacion');
});

// Sugerencias de compra a proveedores (misión sugerencias-compra-proveedores), gateado por auth
// Sanctum + la extensión 'agentes_ia' (ver ExtencionAgentesIaSeeder). Sin
// endpoint update: reprocesar es crear una corrida nueva (D10 del plan), no editar la existente.
Route::middleware(['auth:sanctum', 'check_extencion_empresa:agentes_ia'])->group(function () {
    Route::get('purchase-suggestion', 'PurchaseSuggestionController@index');
    Route::post('purchase-suggestion', 'PurchaseSuggestionController@store');
    Route::get('purchase-suggestion/{id}', 'PurchaseSuggestionController@show');
    Route::delete('purchase-suggestion/{id}', 'PurchaseSuggestionController@destroy');
    Route::get('purchase-suggestion/{id}/articles', 'PurchaseSuggestionController@articles');
    Route::post('purchase-suggestion/{id}/resumen', 'PurchaseSuggestionController@resumen');
    Route::post('purchase-suggestion/{id}/create-provider-order', 'PurchaseSuggestionController@create_provider_order');
});

// Lotes y vencimientos (mision lotes-formulas-remitos, a1), gateado por Sanctum + la extension
// 'lotes_vencimientos' (ver ExtencionLotesVencimientosSeeder). `fefo` y `article/{id}/usa-lotes`
// van antes de `{id}` para que no los capture el comodin.
Route::middleware(['auth:sanctum', 'check_extencion_empresa:lotes_vencimientos'])->group(function () {
    Route::get('article-lots', 'ArticleLotController@index');
    Route::get('article-lots/fefo', 'ArticleLotController@fefo');
    Route::put('article-lots/article/{article_id}/usa-lotes', 'ArticleLotController@usa_lotes');
    Route::get('article-lots/{id}/trazabilidad', 'ArticleLotController@trazabilidad');
    Route::post('article-lots/{id}/baja', 'ArticleLotController@baja');
    Route::get('article-lots/{id}', 'ArticleLotController@show');
    Route::put('article-lots/{id}', 'ArticleLotController@update');
});

// Centros de costo (mision centros-de-costo, d1): gateados por Sanctum + la extension 'centros_de_costo'
// (ver ExtencionCentrosDeCostoSeeder). Las rutas fijas van antes de `{id}`.
Route::middleware(['auth:sanctum', 'check_extencion_empresa:centros_de_costo'])->group(function () {
    Route::get('cost-center-report', 'CostCenterController@report');
    Route::get('cost-center-allocations/{tipo}/{id}', 'CostCenterController@allocations');
    Route::get('cost-center', 'CostCenterController@index');
    Route::post('cost-center', 'CostCenterController@store');
    Route::put('cost-center/{id}', 'CostCenterController@update');
    Route::delete('cost-center/{id}', 'CostCenterController@destroy');
});

// Contabilidad por partida doble (mision contabilidad-nucleo, b1), gateada por Sanctum + la extension
// 'contabilidad' (ver ExtencionContabilidadSeeder). Las rutas fijas van antes de `{id}`.
Route::middleware(['auth:sanctum', 'check_extencion_empresa:contabilidad'])->prefix('contabilidad')->group(function () {
    Route::get('cuentas', 'AccountingAccountController@index');
    Route::post('cuentas', 'AccountingAccountController@store');
    Route::put('cuentas/{id}', 'AccountingAccountController@update');
    Route::delete('cuentas/{id}', 'AccountingAccountController@destroy');
    Route::get('roles', 'AccountingAccountController@roles');
    Route::put('roles/{id}', 'AccountingAccountController@update_role');
    Route::get('diario', 'AccountingReportController@diario');
    Route::get('mayor', 'AccountingReportController@mayor');
    Route::get('sumas-y-saldos', 'AccountingReportController@sumas_y_saldos');
    Route::get('pendientes', 'AccountingReportController@pendientes');
    Route::post('procesar', 'AccountingReportController@procesar');
    Route::get('configuracion', 'AccountingSettingController@show');
    Route::put('configuracion', 'AccountingSettingController@update');
    Route::post('asientos', 'JournalEntryController@store');
    Route::get('asientos/{id}', 'JournalEntryController@show');
    Route::put('asientos/{id}', 'JournalEntryController@update');
    Route::delete('asientos/{id}', 'JournalEntryController@destroy');
    // Libros de IVA, TXT del Libro IVA Digital y posicion de IVA (mision contabilidad-libros-cierre, b2).
    Route::get('libro-iva/ventas', 'AccountingVatBookController@sales');
    Route::get('libro-iva/compras', 'AccountingVatBookController@purchases');
    Route::put('libro-iva/compras/documento', 'AccountingVatBookController@update_document');
    Route::get('libro-iva/{libro}/txt', 'AccountingVatBookController@txt');
    Route::get('posicion-iva', 'AccountingVatBookController@position');
    // Estados contables y ejercicios (mision contabilidad-libros-cierre, b2).
    Route::get('estado-de-resultados', 'AccountingStatementController@income');
    // Resultados por centro de costo (mision centros-de-costo, d1): pide ademas la extension de centros.
    Route::get('resultados-por-centro', 'AccountingStatementController@results_by_cost_center')->middleware('check_extencion_empresa:centros_de_costo');
    Route::get('balance', 'AccountingStatementController@balance');
    Route::get('ejercicios', 'AccountingFiscalYearController@index');
    Route::put('ejercicios/{id}', 'AccountingFiscalYearController@update');
    Route::get('ejercicios/{id}/vista-previa', 'AccountingFiscalYearController@preview');
    Route::post('ejercicios/{id}/cerrar', 'AccountingFiscalYearController@close');
    Route::post('ejercicios/{id}/reabrir', 'AccountingFiscalYearController@reopen');
});

// Bienes de uso y amortizaciones (mision bienes-de-uso, d2), gateado por Sanctum + la extension 'bienes_de_uso'
// (ver ExtencionBienesDeUsoSeeder). Las rutas fijas (settings, categories, depreciate) van antes de `{id}`.
Route::middleware(['auth:sanctum', 'check_extencion_empresa:bienes_de_uso'])->prefix('fixed-assets')->group(function () {
    Route::get('/', 'FixedAssetController@index');
    Route::post('/', 'FixedAssetController@store');
    Route::post('depreciate', 'FixedAssetController@depreciate');
    Route::get('settings', 'FixedAssetController@settings');
    Route::put('settings', 'FixedAssetController@update_settings');
    Route::get('categories', 'FixedAssetCategoryController@index');
    Route::post('categories', 'FixedAssetCategoryController@store');
    Route::put('categories/{id}', 'FixedAssetCategoryController@update');
    Route::delete('categories/{id}', 'FixedAssetCategoryController@destroy');
    Route::get('{id}', 'FixedAssetController@show');
    Route::put('{id}', 'FixedAssetController@update');
    Route::delete('{id}', 'FixedAssetController@destroy');
    Route::get('{id}/disposal-preview', 'FixedAssetController@disposal_preview');
    Route::post('{id}/dispose', 'FixedAssetController@dispose');
    Route::post('{id}/undo-disposal', 'FixedAssetController@undo_disposal');
});

// Importaciones: despachos con costo puesto (mision importaciones-despachos, d3), gateado por Sanctum + la extension
// 'importaciones' (ver ExtencionImportacionesSeeder). Las rutas fijas van antes de `{id}`.
Route::middleware(['auth:sanctum', 'check_extencion_empresa:importaciones'])->prefix('import-dispatches')->group(function () {
    Route::get('/', 'ImportDispatchController@index');
    Route::post('/', 'ImportDispatchController@store');
    Route::get('{id}', 'ImportDispatchController@show');
    Route::put('{id}', 'ImportDispatchController@update');
    Route::delete('{id}', 'ImportDispatchController@destroy');
    Route::post('{id}/preview', 'ImportDispatchController@preview');
    Route::post('{id}/settle', 'ImportDispatchController@settle');
    Route::post('{id}/undo-settlement', 'ImportDispatchController@undo_settlement');
});

// Formulas y produccion (mision formulas-produccion-lotes, a2a), gateado por Sanctum + la extension
// 'formulas_produccion' (ver ExtencionFormulasProduccionSeeder). Las rutas fijas (`preview-cost`,
// `preview`) van antes de `{id}` para que no las capture el comodin.
Route::middleware(['auth:sanctum', 'check_extencion_empresa:formulas_produccion'])->group(function () {
    Route::get('formulas', 'FormulaController@index');
    Route::post('formulas', 'FormulaController@store');
    Route::post('formulas/preview-cost', 'FormulaController@preview_cost');
    Route::post('formulas/{id}/use-cost', 'FormulaController@use_cost');
    Route::get('formulas/{id}', 'FormulaController@show');
    Route::put('formulas/{id}', 'FormulaController@update');
    Route::get('production-runs', 'ProductionRunController@index');
    Route::post('production-runs', 'ProductionRunController@store');
    Route::post('production-runs/preview', 'ProductionRunController@preview');
    Route::post('production-runs/{id}/cancel', 'ProductionRunController@cancel');
    Route::get('production-runs/{id}', 'ProductionRunController@show');
    // Produccion desde pedidos (a2b): rutas fijas, el analisis exige ademas remitos_entregas (lo dice la respuesta).
    Route::get('production-plans/pending-orders', 'ProductionPlanController@pending_orders');
    Route::post('production-plans/analyze', 'ProductionPlanController@analyze');
    Route::post('production-plans', 'ProductionPlanController@store');
});

// Remitos y entregas (mision remitos-entregas, a3a), gateado por Sanctum + la extension 'remitos_entregas'
// (ver ExtencionRemitosEntregasSeeder). Las rutas fijas (`pending-sales`, `sale/{sale_id}`) van antes de
// `{id}` para que no las capture el comodin. El PDF del remito vive en `routes/web.php`.
Route::middleware(['auth:sanctum', 'check_extencion_empresa:remitos_entregas'])->group(function () {
    Route::get('delivery-notes', 'DeliveryNoteController@index');
    Route::get('delivery-notes/pending-sales', 'DeliveryNoteController@pending_sales');
    Route::get('delivery-notes/sale/{sale_id}', 'DeliveryNoteController@sale');
    // Factura agrupada de remitos (mision remitos-factura-agrupada, a3b): rutas fijas antes de `{id}`.
    Route::get('delivery-notes/invoiceable', 'DeliveryNoteController@invoiceable');
    Route::post('delivery-notes/invoice/preview', 'DeliveryNoteController@invoice_preview');
    Route::post('delivery-notes/invoice', 'DeliveryNoteController@invoice');
    Route::post('delivery-notes', 'DeliveryNoteController@store');
    Route::post('delivery-notes/{id}/annul', 'DeliveryNoteController@annul');
    Route::get('delivery-notes/{id}', 'DeliveryNoteController@show');
});

// FCE MiPyME con seguimiento (mision fce-mipyme), gateado por Sanctum + la extension 'fce_mipyme'
// (ver ExtencionFceMipymeSeeder). `summary` va antes de `{id}`. No hay alta manual: las filas nacen de las FCE autorizadas.
Route::middleware(['auth:sanctum', 'check_extencion_empresa:fce_mipyme'])->group(function () {
    Route::get('fce-trackings', 'FceTrackingController@index');
    Route::get('fce-trackings/summary', 'FceTrackingController@summary');
    Route::get('fce-trackings/{id}', 'FceTrackingController@show');
    Route::put('fce-trackings/{id}', 'FceTrackingController@update');
});

// Motor de ofertas por cliente, gateado por Sanctum + 'motor_de_ofertas' (ExtencionMotorDeOfertasSeeder).
// 🔴 POST client-offer es el ÚNICO escritor de client_offers, la tabla que LEE LA TIENDA por SQL.
Route::middleware(['auth:sanctum', 'check_extencion_empresa:motor_de_ofertas'])->group(function () {
    Route::get('offer-suggestion', 'OfferSuggestionController@index');
    Route::post('offer-suggestion', 'OfferSuggestionController@store');
    Route::get('offer-suggestion/{id}', 'OfferSuggestionController@show');
    Route::delete('offer-suggestion/{id}', 'OfferSuggestionController@destroy');
    Route::get('offer-suggestion/{id}/lines', 'OfferSuggestionController@lines');
    // Misión agentes-ia-extension-unica (22/10/2026): el resumen con IA exige además `agentes_ia` (403);
    // el motor de ofertas en sí (corridas, líneas, ofertas) sigue siendo solo de `motor_de_ofertas`.
    Route::post('offer-suggestion/{id}/resumen', 'OfferSuggestionController@resumen')
        ->middleware('check_extencion_empresa:agentes_ia');
    Route::get('client-offer', 'ClientOfferController@index');
    Route::post('client-offer', 'ClientOfferController@store');
    Route::delete('client-offer/{id}', 'ClientOfferController@destroy');
});

// Actividad de los clientes en el ecommerce (misión actividad-de-clientes-y-oferta-por-whatsapp),
// gateado por Sanctum + la extensión 'tracking_buyers' (ExtencionTrackingBuyersSeeder).
// Esa extensión es EL interruptor del tracking de las dos puntas: sin ella la tienda no manda un
// solo evento y la ingesta no escribe una sola fila, así que la pantalla no tendría nada que
// mostrar. Las dos rutas son de LECTURA PURA: no escriben en buyer_tracking_events ni en
// buyer_tracking_daily.
Route::middleware(['auth:sanctum', 'check_extencion_empresa:tracking_buyers'])->group(function () {
    Route::get('actividad-de-clientes', 'ActividadDeClientesController@show');
    // La lectura en criollo. SINCRÓNICA a propósito, no un job: el modal no puede quedar
    // esperando a un worker. Molde: WhatsappChatController@summary (llama a Anthropic desde el
    // request y devuelve el texto sin persistir nada).
    // Misión agentes-ia-extension-unica (22/10/2026): el resumen llama a la IA, así que además de
    // `tracking_buyers` exige `agentes_ia` (403 «Extensión requerida: agentes_ia»). La lectura de la
    // actividad en sí (la ruta de arriba) sigue siendo solo de `tracking_buyers`.
    Route::post('actividad-de-clientes/resumen', 'ActividadDeClientesController@resumen')
        ->middleware('check_extencion_empresa:agentes_ia');
});

// Cotización del dólar al iniciar sesión. Gateado por Sanctum; el gate por rol (is_admin) va
// adentro del controller.
//
// Hasta la misión prueba-listas-siempre (3/11/2026) este grupo exigía además la extensión
// 'costo_en_dolares'. Los dólares pasaron al núcleo: el costo en dólares, el dólar de la cuenta y
// esta cotización están para todo negocio, sin extensión. La fila de `extencion_empresas` queda
// como dato y nadie la mira acá.
Route::middleware(['auth:sanctum'])->group(function () {
    Route::get('dolar-cotizacion', 'DolarCotizacionController@show');
    Route::post('dolar-cotizacion', 'DolarCotizacionController@store');
    Route::put('dolar-cotizacion/preferencias', 'DolarCotizacionController@preferencias');
});

// Sistema de puntos para clientes (misión puntos-clientes). Gateado por Sanctum + la extensión
// 'puntos_clientes' (ExtencionPuntosClientesSeeder), que viene APAGADA por default: sin ella todo
// este grupo responde 403 y las pantallas de la SPA ni se montan.
//
// La extensión es de la EMPRESA; el scope por comercio va adentro de cada controller, que son dos
// preguntas distintas: el middleware dice "este comercio compró el módulo" y el controller dice
// "este cliente/este programa es de este comercio". Sin lo segundo, un client_id de otra instancia
// devolvería el saldo de un desconocido.
//
// 🔴 NO hay endpoint de canje, y no es un olvido. El canje viaja adentro del POST/PUT de
// /api/sale, en `puntos_canjeados` y `descuento_puntos`: un endpoint aparte permitiría canjear sin
// vender y dejaría el descuento de la venta y el movimiento del libro en dos transacciones
// distintas, o sea con dos formas de quedar a medio hacer.
Route::middleware(['auth:sanctum', 'check_extencion_empresa:puntos_clientes'])->group(function () {
    // ABM de la configuración. El nombre en guiones lo espera `routeString('sistema_de_puntos')`
    // de la SPA (src/common-vue/mixins/generals.js:1521), que reemplaza los guiones bajos.
    // `except` de create/edit: son las dos rutas de formulario de Blade que Route::resource arma
    // sola y que este controller no implementa. Sin el except quedan publicadas y contestan un 500
    // (BadMethodCallException) en vez de un 404, que es lo que corresponde a una ruta que no
    // existe. Mismo recurso que usa MovimientoCajaController con su `except`.
    Route::resource('sistema-de-puntos', 'SistemaDePuntosController')->except(['create', 'edit']);
    Route::get('puntos/cliente/{client_id}',    'PuntoController@cliente');
    Route::get('puntos/disponible/{client_id}', 'PuntoController@disponible');
    Route::post('puntos/ajuste',                'PuntoController@ajuste');
    // El detalle se declara ANTES que el reporte. Hoy son dos rutas literales distintas y el
    // orden da igual, pero el día que alguien convierta 'puntos/reporte' en 'puntos/reporte/{algo}'
    // el parámetro se comería el detalle en silencio. Declarado en el orden que sobrevive a eso.
    Route::get('puntos/reporte/detalle',        'PuntoController@reporte_detalle');
    Route::get('puntos/reporte',                'PuntoController@reporte');
});


// Plans
Route::get('plan', 'PlanController@index');
Route::get('plan-feature', 'PlanFeatureController@index');

// Sincronización entrante desde admin-api central:
// - publish-version: publicación de versión + notificaciones
// - demo-setup:      disparo remoto del setup de demo
// - user-setup:      disparo remoto del setup del sistema real (cliente que ya compró)
// demo-setup sin middleware para integración directa desde admin-api sin API key.
// user-setup lleva `admin.setup.key` (ClaveDeAdminEnSetup): hoy es una pasada libre porque la clave
// está apagada por defecto (ADMIN_SYNC_SETUP_REQUIRE_API_KEY) hasta que admin-api mande el header;
// lo que la protege mientras tanto es la guarda de datos de UserSetupHelper::run(). Pasada libre para
// el setup normal, no para el borrado total: vaciar una base con datos exige la clave de admin
// SIEMPRE, aunque esa variable esté apagada (misión cerrar-forzado-user-setup, 10/10/2026).
Route::prefix('admin-sync')
    ->group(function () {
        Route::post('demo-setup', 'AdminSync\\DemoSetupController@store');
        Route::post('user-setup', 'AdminSync\\UserSetupController@store')->middleware('admin.setup.key');
    });

// Ingreso a la demo con la sesion ya iniciada (token emitido por admin-api).
Route::post('demo/ingreso', 'DemoIngresoController@store');

// Canje del acceso de soporte de un solo uso (misión acceso-soporte-firmado, 30/10/2026). 🔴 Es PÚBLICA a
// propósito: la llama el navegador del agente (Playwright) que todavía no tiene sesión, igual que
// `demo/ingreso`; no puede llevar `auth:sanctum` ni `admin.api.key` (el navegador no tiene la clave del
// admin). Lo que la protege es el token: se emitió con la clave compartida (`admin-sync/acceso-soporte`, más
// abajo), vive 2 minutos, se guarda solo su hash y se consume de forma atómica UNA vez. Mismo 401 para
// cualquier rechazo (no filtra el motivo) y `throttle:10,1` contra quien pruebe tokens. Declarada en el
// guardián Seguridad/RutasPublicas con este motivo.
Route::post('acceso-soporte/canjear', 'AccesoSoporteController@canjear')->middleware('throttle:10,1');
Route::get('acceso-soporte/verificacion-perfil', 'AccesoSoporteController@capacidad_verificacion_perfil');

// Empuje inmediato del aviso de pedido nuevo (misión whatsapp-aviso-pedido, 25/11/2026, contrato C2). 🔴 Es PÚBLICA a
// propósito: la llama tienda-api apenas crea el pedido y no comparte ningún secreto con empresa. Es segura porque sólo
// adelanta un aviso que igual saldría: el pedido tiene que ser del dueño de esta instancia y de los últimos 30 minutos,
// se empuja una sola vez por pedido (idempotente) y lleva `throttle:60,1`. Responde 202 {motivo} o 404.
Route::post('tienda/pedidos/{id}/aviso-al-asistente', 'TiendaAvisoDePedidoController@avisar')->whereNumber('id')->middleware('throttle:60,1');

// Acceso de un solo uso al configurador de extensiones, pedido por el admin (misión extensiones-desde-el-admin,
// 15/10/2026). `admin.api.key:siempre`: exige X-Admin-Api-Key aunque la instancia no tenga clave cargada,
// porque esta ruta EMITE un acceso (el tri-estado de `admin.api.key` a secas dejaría pasar sin clave).
// Se canjea en GET /extensiones?acceso=<token> (RutaDeMantenimiento).
Route::middleware('admin.api.key:siempre')
    ->prefix('admin-sync')
    ->group(function () {
        Route::post('extensiones/acceso', 'ExtensionesAccesoController@store');
        // Agentes de IA (misión agentes-ia-extension-unica, 22/10/2026): el admin lee y prende/apaga la extensión
        // única de IA de este cliente (ficha del cliente y activación automática al asignarle un plan de IA).
        // `siempre` por el mismo motivo que la de arriba: el PUT ESCRIBE un permiso del comercio, y «no hay clave
        // cargada» no puede significar «pasá». Idempotente. 409 si no hay dueño resoluble. Un cliente viejo sin
        // esta ruta responde 404/405 y el admin lo muestra como «versión vieja».
        Route::get('agentes-ia', 'AdminSync\\AgentesIaController@show');
        Route::put('agentes-ia', 'AdminSync\\AgentesIaController@update');
        // Aviso de actualización del sistema (misión aviso-actualizacion-sistema, 25/11/2026, contrato §4.1): el
        // admin prende y libera el estado durante el pipeline y pide el OK a los usuarios conectados. `siempre` por el
        // mismo motivo que las de arriba: prender `actualizando` bloquea a todo el comercio hasta 240 minutos, y «no
        // hay clave cargada» no puede significar «pasá». Sin `user_id`, el dueño es el de la instancia (USER_ID o el
        // único dueño; 409 `dueno_no_resoluble` si no se puede). Están en el `$except` del `down`. Un cliente viejo
        // contesta 404 y el admin lo lee como «esta versión no tiene el aviso».
        Route::get('actualizacion-del-sistema', 'AdminSync\\ActualizacionDelSistemaController@show');
        Route::put('actualizacion-del-sistema', 'AdminSync\\ActualizacionDelSistemaController@update');
        Route::post('actualizacion-del-sistema/pedido', 'AdminSync\\ActualizacionDelSistemaController@pedir');
        Route::delete('actualizacion-del-sistema/pedido', 'AdminSync\\ActualizacionDelSistemaController@cancelar');
        // Conexión de WhatsApp (Kapso) del cliente (misión kapso-secretos-fuera-del-navegador, 17/11/2026): único camino que
        // escribe phone_number_id / kapso_api_key / webhook_secret (el dueño ya no puede). `siempre`: el PUT ESCRIBE secretos.
        // La respuesta nunca incluye los secretos. 409 sin dueño resoluble; un cliente viejo sin la ruta responde 404/405.
        Route::get('whatsapp-bot/conexion', 'AdminSync\\WhatsappBotConexionController@show');
        Route::put('whatsapp-bot/conexion', 'AdminSync\\WhatsappBotConexionController@update');
        // Conexión de Meta (misión meta-conexion-clientes, 10/12/2026, contrato C6): el admin ordena borrar el token y la
        // selección del usuario de Meta que quitó la app o pidió borrar sus datos, y cancelar lo pendiente. `siempre`:
        // BORRA un secreto. 200 {ok, borrada, publicaciones_canceladas} · 422 falta_meta_user_id. Un cliente viejo
        // sin la ruta responde 404/405 y el admin reintenta.
        Route::delete('meta/conexion', 'AdminSync\\MetaConexionController@destroy');
        // Aviso del admin de que el video quedó editado o rechazado (misión meta-campanas-agente, 14/12/2026, etapa E4, contrato V6).
        // `siempre`: sin clave, 401. Idempotente: el admin reintenta. Un uuid que no es de este sistema contesta 404.
        Route::post('meta-videos/{uuid}/estado', 'AdminSync\\MetaVideoEstadoController@store');
        // Acceso de soporte de un solo uso (misión acceso-soporte-firmado, 30/10/2026): el admin pide un token que
        // se canjea por una sesión del dueño en `acceso-soporte/canjear` (pública, más arriba). `siempre` es lo
        // que firma el pedido: esta ruta ABRE LA PUERTA de un comercio, así que una instancia sin
        // ADMIN_API_INBOUND_KEY cargada contesta 401 igual (con el `admin.api.key` a secas pasaría libre, como en
        // las demos). 403 `acceso_soporte_desactivado` si el cliente lo apagó; 409 `dueno_no_resoluble` si no se
        // puede decidir de qué comercio se habla. Un cliente viejo sin esta ruta responde 404/405 SIN `code` y el
        // admin lo muestra como «versión vieja».
        Route::post('acceso-soporte', 'AdminSync\\AccesoSoporteController@store');
        // Reset de datos de negocio del cliente (misión reset-datos-cliente, 21/11/2026): vacía con TRUNCATE las tablas
        // de negocio (ids desde 1) y conserva la configuración; simula por defecto y para ejecutar exige el nombre de
        // la base y un token de simulación de un solo uso, escribe un respaldo SQL antes de borrar y deja registro de
        // cada intento. `siempre`: BORRA datos de producción, «no hay clave cargada» no puede significar «pasá».
        // Un cliente viejo sin esta ruta responde 404/405 y el admin lo muestra como «versión vieja».
        Route::post('reset-datos-negocio', 'AdminSync\\ResetDatosNegocioController@store');
        Route::get('reset-datos-negocio/registros', 'AdminSync\\ResetDatosNegocioController@registros');
        Route::post('support/tours', 'AdminSync\\SupportTourController@store');
        Route::get('support/tours/importaciones/candidatas', 'AdminSync\\SupportTourController@importaciones_candidatas');
        Route::get('support/tours/catalogo', 'AdminSync\\SupportTourController@catalogo');
        Route::get('support/tours/{ticket_uuid}', 'AdminSync\\SupportTourController@index')->whereUuid('ticket_uuid');
        // Recap anual del dueño (misión recap-anual-link, contrato C2): el admin empuja el link y si ya lo vio. `siempre`: sin clave,
        // 401 aunque la instancia no tenga clave cargada. 409 si el dueño no es el de esta instancia (base compartida).
        // Un cliente viejo sin la ruta responde 404/405 y el admin lo muestra como «versión vieja».
        Route::put('recap-anual', 'AdminSync\\AnnualRecapController@update');
        Route::post('prueba/cupo-imagenes', 'AdminSync\\PruebaController@cupo_imagenes');
        Route::get('ai-excel-import/prueba-pendientes', 'AdminSync\\ImportacionDePruebaController@pendientes');
        Route::post('ai-excel-import/prueba-resolver/{uuid}', 'AdminSync\\ImportacionDePruebaController@resolver');
        Route::post('ai-excel-import/analyze-stock-existente', 'AdminSync\\AiExcelImportController@analyzeStockExistente');
        // Clientes y proveedores desde el ticket de soporte, con resumen, `CONFIRMAR <código>` y deshacer (misión
        // importaciones-de-martin, 11/11/2026). `siempre`: escriben clientes, proveedores y cuentas corrientes.
        // Solo para el dueño activo (409 `dueno_no_activo`); un cliente viejo sin estas rutas responde 404 sin
        // `motivo` y el admin lo muestra como `version_vieja`. Contrato en AdminSync/ImportacionDeSoporteController.
        Route::post('importacion-soporte/{modelo}/iniciar', 'AdminSync\\ImportacionDeSoporteController@iniciar')->where('modelo', 'client|provider');
        Route::get('importacion-soporte/{corrida}', 'AdminSync\\ImportacionDeSoporteController@mostrar')->whereUuid('corrida');
        Route::post('importacion-soporte/{corrida}/confirmar', 'AdminSync\\ImportacionDeSoporteController@confirmar')->whereUuid('corrida');
        Route::post('importacion-soporte/{corrida}/revertir', 'AdminSync\\ImportacionDeSoporteController@revertir')->whereUuid('corrida');
    });

Route::middleware('admin.api.key')
    ->prefix('admin-sync')
    ->group(function () {
        Route::put('update-default-version', 'AdminSync\\UpdateDefaultVersionController@update');
        Route::post('publish-version', 'AdminSync\\PublishVersionController@store');
        Route::post('support/messages', 'AdminSync\\SupportMessageController@store');
        Route::post('support/messages/read', 'AdminSync\\SupportMessageController@mark_read');
        Route::post('support/typing', 'AdminSync\\SupportTypingController@store');
        Route::post('support/tickets', 'AdminSync\\SupportTicketController@store');
        Route::put('support/tickets/{ticket_uuid}', 'AdminSync\\SupportTicketController@update');
        Route::get('employees', 'AdminSync\\EmployeesController@index');
        // Branding real del comercio (logo, color, nombre) para que admin-api arme el favicon/logo
        // del ecommerce sin depender de la tienda-api del cliente (ver grupo 208, prompt 01)
        Route::get('branding/{user_id?}', 'AdminSync\\BrandingController@show');
        // Mensualidad: consulta y actualización desde admin (capa opcional de sincronización, ver prompt 326)
        Route::get('mensualidad-info/{user_id?}', 'AdminSync\\MensualidadController@show');
        Route::put('mensualidad-update/{user_id?}', 'AdminSync\\MensualidadController@update');
        // Prueba gratuita de 7 días (C3, misión prueba-experiencia-empresa, 3/11/2026): el admin fija o saca el
        // vencimiento (`{vence_at: ISO|null}` → `{vence_at}`) y lee el estado (`{vence_at, vencida,
        // semilla_presente, hitos: {tipo: ISO|null}}`). Un empresa viejo contesta 404 y el admin lo tolera.
        Route::post('prueba/vencimiento', 'AdminSync\\PruebaController@vencimiento');
        Route::get('prueba/estado', 'AdminSync\\PruebaController@estado');
        // Contacto del dueño (misión aviso-de-actualizacion-al-cliente): el admin necesita su
        // casilla para mandarle el mail con las novedades cuando le actualiza el sistema. Hoy el
        // único endpoint del canal que devuelve `email` es mostrador/duenos, que filtra por la
        // extensión `agentes_ia` y por eso devuelve vacío para la mayoría de los clientes;
        // branding y mensualidad-info no lo traen.
        // Solo lee: no escribe nada ni despacha jobs. Y devuelve UN solo campo, `contacto.email`:
        // el nombre y el teléfono el admin ya los tiene en `clients`, y esta ruta responde sin
        // validar el header mientras ADMIN_SYNC_REQUIRE_API_KEY siga apagado.
        Route::get('contacto-dueno/{user_id?}', 'AdminSync\\ContactoDuenoController@show');
        Route::post('ai-excel-import/analyze', 'AdminSync\\AiExcelImportController@analyze');
        Route::post('ai-excel-import/import', 'AdminSync\\AiExcelImportController@import');
        // Importación desde el ticket de soporte durante la prueba gratuita (misión cruzada
        // prueba-martin-importacion, 3/11/2026). `analyze` con `segundo_plano=1` encola la corrida y
        // contesta 202 con su uuid; esto la consulta (`user_id` obligatorio, el dueño de la corrida) y
        // `imagenes` asigna las fotos del catálogo del proveedor a los artículos por su código (el nombre
        // del archivo). Un admin viejo no las llama; un cliente viejo contesta 404 y el admin lo tolera.
        Route::get('ai-excel-import/analysis/{uuid}', 'AdminSync\\AiExcelImportController@analysisStatus');
        Route::post('ai-excel-import/imagenes', 'AdminSync\\AiExcelImportController@imagenes');
        // Canal "sistema:" de WhatsApp: consulta de datos del owner (stock, ventas, facturas, clientes).
        Route::post('sistema-query', 'AdminSync\\SistemaQueryController@query_data');
        // Horarios comerciales empujados por admin-api (ClientScheduleSyncService). El contrato viene
        // CERRADO del emisor: la semana llega YA RESUELTA y acá solo se guarda y se lee.
        // Idempotente: el push llega por job encolado y puede repetirse con el mismo contenido.
        Route::put('business-hours', 'AdminSync\\BusinessHoursController@update');
        // Candado de sesión por pestaña (misión candado-sesion-por-pestana, 19/9/2026): el toggle
        // que Lucas prende por cliente desde el admin (ClientSessionLockSyncService), mismo
        // patrón que business-hours (idempotente, guarda en el owner). 404 legítimo si este
        // cliente todavía no actualizó a la versión con este endpoint -el admin lo trata igual
        // que el 404 de business-hours, nunca como error que bloquee el guardado del admin-.
        Route::put('session-lock', 'AdminSync\\SessionLockController@update');
        // Reemision/revocacion del token de ingreso a la demo (grupo 233, prompt 05). Va dentro
        // de este grupo con admin.api.key para que quede protegida sola el dia que Lucas prenda
        // el flag services.admin_api.require_api_key (hoy sigue apagado).
        Route::post('demo-token', 'AdminSync\\DemoTokenController@store');
        // El mostrador del módulo IA (misión modulo-ia-mostrador): lo consume la skill /mostrador
        // desde Claude Code. El API calcula los hechos (POST hechos) y la skill deposita el texto
        // de cada informe (PUT reportes/{id}); contexto y memoria son lo que la skill sabe del
        // dueño entre corridas. Mismo header y mismo límite conocido que el resto del grupo.
        Route::get('mostrador/duenos', 'AdminSync\\MostradorController@duenos');
        Route::post('mostrador/hechos', 'AdminSync\\MostradorController@hechos');
        // Polling después de un 202 de POST hechos (compras y stock en un catálogo grande
        // se calculan en la cola): estado, hechos y error_mensaje de un informe.
        Route::get('mostrador/reportes/{id}', 'AdminSync\\MostradorController@mostrar');
        Route::put('mostrador/reportes/{id}', 'AdminSync\\MostradorController@depositar');
        Route::get('mostrador/contexto/{user_id}', 'AdminSync\\MostradorController@contexto');
        Route::put('mostrador/memoria/{user_id}', 'AdminSync\\MostradorController@memoria');
        // El asistente del negocio hablado desde WhatsApp (misión asistente-por-whatsapp): el
        // admin recibe el mensaje del dueño en el número de ComercioCity y lo empuja acá, donde
        // entra al MISMO asistente que el botón flotante. El POST deja el assistant 'pendiente' y
        // despacha el job de siempre; el GET es el polling con el que el admin espera el texto.
        // 🔴 Estas cuatro validan el header X-Admin-Api-Key ADENTRO del controlador, sin mirar
        // services.admin_api.require_api_key (que en producción está apagado): es un canal que
        // carga compras, gastos y pagos y no puede quedar abierto. Y el gate de la extensión
        // agentes_ia va a mano, porque admin-sync no pasa por auth:sanctum.
        Route::post('asistente/mensajes', 'AdminSync\\AsistenteController@mensajes');
        // Misión asistente-empleados (3/12/2026): el turno de un EMPLEADO del comercio por WhatsApp. Ruta
        // NUEVA a propósito: un empresa viejo contesta 404 y nunca corre el turno como el dueño.
        Route::post('asistente/empleados/mensajes', 'AdminSync\\AsistenteController@mensajes_de_empleado');
        Route::get('asistente/disponibilidad', 'AdminSync\\AsistenteController@disponibilidad');
        Route::get('asistente/mensajes/{id}', 'AdminSync\\AsistenteController@mostrar_mensaje');
        Route::post('asistente/mensajes/{id}/liberar-entrega', 'AdminSync\\AsistenteController@liberar_entrega');
        // La reacción del dueño (👍 / 👎 / 😡) a una respuesta del asistente por WhatsApp (misión
        // asistente-reacciones-wa): el admin la recibe en el número de ComercioCity y la reenvía acá. Valora la
        // respuesta; no crea turno ni despierta al asistente. Misma auth que las de arriba (clave adentro).
        Route::post('asistente/reacciones', 'AdminSync\\AsistenteController@reaccion');
        // Los informes de la mañana que el admin le manda al dueño por WhatsApp. Son dos rutas a
        // propósito: el admin pide los pendientes (con su link ya emitido) y recién DESPUÉS de que
        // el WhatsApp salió marca el aviso. Si el envío falla, el informe no queda marcado y sale
        // en la próxima corrida.
        Route::get('asistente/informes-pendientes', 'AdminSync\\AsistenteController@informes_pendientes');
        Route::post('asistente/informes/{id}/avisado', 'AdminSync\\AsistenteController@informe_avisado');
        // Los avisos de "terminó" que el admin le manda al dueño por WhatsApp (misión
        // asistente-aviso-escaneo-factura, 16/10/2026): hoy, el escaneo de una factura que mandó por
        // WhatsApp, con el link que abre la revisión. Mismo molde que los informes: el admin consulta
        // cada minuto y marca DESPUÉS de que el WhatsApp salió. Misma auth que las de arriba.
        Route::get('asistente/avisos-pendientes', 'AdminSync\\AsistenteController@avisos_pendientes');
        Route::post('asistente/avisos/avisado', 'AdminSync\\AsistenteController@aviso_avisado');
        // Los recordatorios de la Agenda que el admin le manda al dueño por WhatsApp a la hora de la
        // tarea (misión recordatorios-whatsapp, 16/10/2026): «recordame el viernes a las 10 que…».
        // Mismo molde que los avisos: el admin consulta cada 5 minutos (y la consulta deja el anuncio
        // de que consulta, con o sin plantilla) y marca DESPUÉS de que el WhatsApp salió. El id del
        // recordatorio va en el body porque lleva `:`. Misma auth que las de arriba.
        Route::get('asistente/recordatorios-pendientes', 'AdminSync\\AsistenteController@recordatorios_pendientes');
        Route::post('asistente/recordatorios/avisado', 'AdminSync\\AsistenteController@recordatorio_avisado');
        // Consumo de tokens de IA de este comercio (misión tokens-por-cliente): el admin lo
        // recolecta todas las noches, lo espeja en su propia base y ahí le pone precio. Solo
        // LEE ai_token_usages y devuelve contadores; la tabla de precios vive en el admin.
        // La clave del header se valida adentro del controlador PERO solo si este cliente la
        // tiene cargada: la mayoría todavía no tiene ADMIN_API_INBOUND_KEY en su .env y un 401
        // duro dejaría la recolección rota en casi todos. Ver el docblock de rechazo_por_clave().
        Route::get('consumo-ia', 'AdminSync\\ConsumoIaController@index');
        // El registro de las consultas de imágenes de artículos (misión imagenes-catalogo-completo,
        // agregado del 27/9/2026): cada búsqueda a Serper / Google y cada validación con IA, para la
        // solapa "Imágenes" del cliente en el admin. Solo LEE image_service_calls (el costo lo pone
        // el admin) y valida la clave igual que consumo-ia: adentro del controlador y solo si este
        // cliente la tiene cargada.
        Route::get('imagenes/resumen', 'AdminSync\\ImagenesController@resumen');
        Route::get('imagenes/consultas', 'AdminSync\\ImagenesController@consultas');
        // El plan de IA que el admin le asigna a este cliente (misión
        // foto-sucursal-y-asistente-configurable): el admin maneja los paquetes y su precio, y
        // pushea acá el nombre y los dos topes. Guarda en el dueño. Como el canal de WhatsApp y
        // consumo-ia, valida X-Admin-Api-Key ADENTRO del controlador (require_api_key está apagado
        // en producción) porque ESCRIBE el plan del cliente. Idempotente; 409 si no hay dueño resoluble.
        Route::put('plan-ia', 'AdminSync\\PlanIaController@update');
        // Los modelos de IA de este cliente (misión modelos-ia-por-cliente, 30/9/2026): la solapa
        // "Inteligencia artificial" del admin lee y escribe el modelo del asistente, del bot de
        // WhatsApp, de la verificación de imágenes y de la importación de Excel. El admin no
        // persiste nada: lee en vivo. Como plan-ia, valida X-Admin-Api-Key ADENTRO del controlador
        // porque ESCRIBE la configuración del cliente; 409 si no hay dueño resoluble, 422 si una
        // opción no vale para su tarea. Un cliente viejo sin estas rutas le da 404 al admin, que lo
        // muestra como "versión anterior" sin romper.
        Route::get('modelos-ia', 'AdminSync\\ModelosIaController@show');
        Route::put('modelos-ia', 'AdminSync\\ModelosIaController@update');

        // Categorización con IA en tres modelos (misión categorizacion-tres-modelos, 5/10/2026): lo que
        // la skill /categorizar lee del catálogo de un cliente y escribe en sus tablas de propuestas.
        // Contrato A del plan (§5). La clave X-Admin-Api-Key se exige SIEMPRE, ADENTRO de cada
        // controlador (trait ClaveEstrictaDeAdmin: "no hay clave" nunca es pase libre), aunque
        // ADMIN_SYNC_REQUIRE_API_KEY esté apagado en toda la flota; el dueño sale de
        // AsistenteCanalHelper::dueno() (409 si no se puede resolver). Nada de esto toca `categories` ni
        // `articles`. Un cliente viejo sin estas rutas responde 404 y la skill lo traduce a "actualizalo
        // primero". Las rutas fijas (actual) van ANTES de las que llevan {run_id}.
        Route::get('catalogo/resumen', 'AdminSync\\CatalogoController@resumen');
        Route::get('catalogo/articulos', 'AdminSync\\CatalogoController@articulos');
        // Fotos de la web de un proveedor, traídas por la tarea de soporte (misión importaciones-de-martin, 11/11/2026):
        // exactas asignadas solas, dudosas a revisar por el dueño. Clave estricta adentro del controlador.
        Route::post('catalogo/imagenes/proveedor', 'AdminSync\\ImagenesDeProveedorController@store');
        Route::post('catalogo/categorias/propuestas', 'AdminSync\\CatalogoCategoriasController@crear');
        Route::get('catalogo/categorias/propuestas/actual', 'AdminSync\\CatalogoCategoriasController@actual');
        Route::get('catalogo/categorias/propuestas/{run_id}', 'AdminSync\\CatalogoCategoriasController@mostrar')->where('run_id', '[0-9]+');
        Route::post('catalogo/categorias/propuestas/{run_id}/asignaciones', 'AdminSync\\CatalogoCategoriasController@asignaciones')->where('run_id', '[0-9]+');
        Route::get('catalogo/categorias/propuestas/{run_id}/pendientes', 'AdminSync\\CatalogoCategoriasController@pendientes')->where('run_id', '[0-9]+');
        Route::post('catalogo/categorias/propuestas/{run_id}/listo', 'AdminSync\\CatalogoCategoriasController@listo')->where('run_id', '[0-9]+');
        Route::post('catalogo/categorias/propuestas/{run_id}/descartar', 'AdminSync\\CatalogoCategoriasController@descartar')->where('run_id', '[0-9]+');

        // La memoria del agente, creada apenas el admin prende Agentes de IA (misión app-ia-y-memoria, E2,
        // 29/10/2026, contrato C1.3). Idempotente: `{creada, archivos}`. La clave X-Admin-Api-Key se exige
        // SIEMPRE adentro del controlador (trait ClaveEstrictaDeAdmin); 409 `sin_extension` si el comercio no
        // tiene la extensión. Un cliente viejo sin esta ruta responde 404 y el admin lo ignora con log.
        Route::put('agente-contexto/inicializar', 'AdminSync\\AgenteContextoController@inicializar');

        // Misión onboarding-conversacional-whatsapp (contrato C1): si el dueño ya contó su negocio (formulario de la
        // app o los temas esenciales por WhatsApp). Sólo lee; misma clave estricta y mismos errores que `inicializar`.
        // Un cliente viejo sin esta ruta responde 404 y el admin lo ignora.
        Route::get('agente-contexto/estado', 'AdminSync\\AgenteContextoController@estado');

        // El canje del pase del centro de recursos (misión centro-de-recursos-clientes, 13/10/2026,
        // contrato C3): el admin lo llama cuando la página le manda un pase que este sistema emitió en
        // POST centro-recursos/pase. Lo marca usado (una sola vez, vence a los 5 minutos) y devuelve el
        // usuario. 404 `pase_invalido` si no vale; un cliente viejo sin esta ruta también da 404 y el
        // admin lo trata igual (la página sigue sin sesión). La clave la pone el middleware del grupo.
        Route::post('recursos/canjear-pase', 'CentroRecursosController@canjear');
    });

// La app «ComercioCity IA» del lado del admin (misión app-ia-y-memoria, 29/10/2026, contratos C1.1 y C1.2):
// el admin atiende el login de la app y le pide acá el token del dueño, y arma su directorio con el
// documento del dueño. 🔴 Sin el middleware `admin.api.key` a propósito: la clave se exige SIEMPRE adentro
// (ClaveEstrictaDeAdmin), porque esta ruta EMITE un token, y así el 401 trae el `code` del contrato. Un
// cliente viejo sin estas rutas le da 404 al admin, que lo muestra como `version_vieja`.
Route::prefix('admin-sync')
    ->group(function () {
        Route::post('ia-app/token', 'AdminSync\\IaAppController@token');
        Route::get('ia-app/dueno', 'AdminSync\\IaAppController@dueno');
        // C1.4: el admin entrega la imagen generada de un pedido del agente (multipart, idempotente).
        Route::post('ia-imagenes/{uuid}/resultado', 'AdminSync\\IaImagenesController@resultado');
    });

// El centro de recursos (misión centro-de-recursos-clientes, 13/10/2026, contrato C1): el SPA pide un
// pase de un solo uso cuando el usuario toca "Centro de recursos" en el menú, y abre la página con él.
// Cualquier usuario logueado, dueño o empleado. Si la página todavía no responde devuelve
// `disponible: false` y no crea nada. La otra punta del pase es admin-sync/recursos/canjear-pase,
// en el grupo de arriba.
Route::middleware('auth:sanctum')->post('centro-recursos/pase', 'CentroRecursosController@pase');

// El informe del mostrador abierto desde el link que llegó por WhatsApp (misión
// asistente-por-whatsapp). PÚBLICA a propósito: el dueño lo abre desde el teléfono, en la calle,
// sin tipear usuario ni contraseña — decisión de Lucas en la Fase 2. Lo que la sostiene es el
// token: 64 caracteres al azar, guardado SOLO como hash, vencimiento de 7 días, y abre UN informe
// de solo lectura, nunca una sesión ni otra pantalla.
Route::get('informe-compartido/{token}', 'MostradorController@compartido');

// La dirección del sistema activo, consultable ANTES de iniciar sesión (misión
// redireccion-version-antes-del-login). PÚBLICA a propósito: la dispara el SPA apenas carga la
// aplicación, con o sin sesión iniciada (y también en /demo/ingreso y /informe/{token}), para poder
// mandar al negocio del frente en desuso a la versión actual sin que tenga que escribir su documento
// y su clave en el frente viejo. Solo lee `users.default_version`, y solo cuando la base tiene un
// único dueño (ver VersionActivaHelper); no devuelve datos del negocio.
// 🔴 `withoutMiddleware` de EnsureFrontendRequestsAreStateful: la llama CUALQUIER visitante en CADA
// carga de la aplicación, con o sin sesión, y ese middleware de Sanctum arranca la sesión (y emite el
// `Set-Cookie`) cada vez que el pedido viene de un dominio del frontend. Sin esta exclusión, cada
// carga anónima crearía una sesión en el servidor y le plantaría una cookie de sesión al navegador,
// y a quien ya tiene sesión iniciada se la reescribiría y le renovaría la cookie en un pedido que no
// tiene nada que ver con su sesión. El resto del grupo `api` (throttle, bindings y
// DemoSessionVigente, que tolera pedidos sin sesión) sigue aplicándose.
Route::get('version-activa', 'VersionActivaController@show')->withoutMiddleware([\Laravel\Sanctum\Http\Middleware\EnsureFrontendRequestsAreStateful::class]);

// Estado del aviso de actualización para la pantalla de login, SIN sesión (misión aviso-actualizacion-sistema,
// 25/11/2026): 200 `{estado}` o la marca 503 si se está actualizando. Responde `libre` si no puede resolver el dueño.
// 🔴 `withoutMiddleware` de EnsureFrontendRequestsAreStateful por el mismo motivo que `version-activa`: la mira cualquier
// visitante cada pocos segundos mientras tiene el login abierto, y ese middleware de Sanctum arrancaría una sesión y
// plantaría una cookie en cada pedido anónimo.
Route::get('actualizacion-del-sistema/publico', 'ActualizacionDelSistemaController@publico')
    ->withoutMiddleware([\Laravel\Sanctum\Http\Middleware\EnsureFrontendRequestsAreStateful::class]);

// Reporte de errores del SPA (sin auth — puede ocurrir antes del login)
Route::post('internal/report-front-error', [\App\Http\Controllers\Internal\ErrorReportController::class, 'store']);

// Escaneo de facturas de compra con IA (misión escaneo-factura-compra), gateado por auth
// Sanctum + la extensión 'agentes_ia' (ver ExtencionAgentesIaSeeder).
// 🔴 'pendientes' y 'en-curso' van ANTES de '{uuid}': son segmentos fijos y si se declaran
// después, /provider-order-scan/pendientes matchea el patrón {uuid} y devuelve 404 con un
// mensaje que no dice nada. Mismo motivo por el que 'analysis-en-curso' va antes de
// 'analysis/{uuid}' en el bloque de ai-excel-import.
Route::middleware(['auth:sanctum', 'check_extencion_empresa:agentes_ia'])->group(function () {
    Route::get('provider-order-scan/pendientes', 'ProviderOrderScanController@pendientes');
    Route::get('provider-order-scan/en-curso',   'ProviderOrderScanController@en_curso');
    // Historial de escaneos de una compra (misión historial-escaneos-compra). Tiene dos segmentos,
    // así que no choca con '{uuid}', pero se declara junto a los fijos por orden y legibilidad.
    Route::get('provider-order-scan/historial/{provider_order_id}', 'ProviderOrderScanController@historial');
    Route::post('provider-order-scan',           'ProviderOrderScanController@store');
    Route::get('provider-order-scan/{uuid}',     'ProviderOrderScanController@show');
    Route::get('provider-order-scan/{uuid}/imagen/{orden}', 'ProviderOrderScanController@imagen');
    Route::post('provider-order-scan/{uuid}/visto',     'ProviderOrderScanController@marcar_visto');
    Route::post('provider-order-scan/{uuid}/confirmar', 'ProviderOrderScanController@confirmar');
    Route::post('provider-order-scan/{uuid}/descartar', 'ProviderOrderScanController@descartar');
});


/*
|--------------------------------------------------------------------------
| Agente de impresion
|--------------------------------------------------------------------------
|
| Lo que consume el programa instalado en la PC de la caja. Va fuera de sanctum a proposito: no es
| una persona con sesion sino un ejecutable que se identifica con el token que recibio al
| vincularse, validado por print.agent.token.
|
| `vincular` es la unica sin ese middleware, porque es la que entrega el token.
|
| El throttle de `vincular` keyea por IP, y con TrustProxies aceptando X-Forwarded-For de
| cualquier origen eso se puede esquivar mandando un header distinto en cada request: sirve como
| freno para un script torpe, NO como defensa real. Lo que hace inviable adivinar un codigo son
| sus 128 bits de aleatoriedad, no este limite.
|
*/
Route::middleware('throttle:20,1')->group(function () {
    Route::post('print-agent/vincular', 'PrintAgentApiController@vincular');
});

Route::middleware(['throttle:print-agent', 'print.agent.token'])->group(function () {
    Route::post('print-agent/heartbeat', 'PrintAgentApiController@heartbeat');
    Route::get('print-agent/jobs', 'PrintAgentApiController@jobs');
    Route::post('print-agent/jobs/{id}/resultado', 'PrintAgentApiController@resultado');
});

/*
|--------------------------------------------------------------------------
| Acceso a datos para tableros externos (mision api-datos-tableros, f2)
|--------------------------------------------------------------------------
|
| `GET api/datos/v1/{dataset}`: solo lectura, FUERA de `auth:sanctum` a proposito. Lo consumen Power BI, Excel y
| Looker Studio con una clave del comercio (Bearer, Basica o ?clave=) que NO autentica ninguna otra ruta. El middleware
| `datos.api.clave` resuelve la clave, el limite por clave, la extension y los bloqueos; el dueño sale SOLO de la clave
| (nunca de la sesion ni de USER_ID). Cualquier otro metodo da 405.
*/
Route::middleware('datos.api.clave')->group(function () {
    Route::get('datos/v1/{dataset}', 'DataApiController@show');
});

// Unidades de negocio / multiempresa (mision unidades-de-negocio, c1), gateado por Sanctum + la extension 'multiempresa'
// (ver ExtencionMultiempresaSeeder). La ruta fija `dashboard` va antes de `{id}`.
Route::middleware(['auth:sanctum', 'check_extencion_empresa:multiempresa'])->prefix('business-units')->group(function () {
    Route::get('/', 'BusinessUnitController@index');
    Route::post('/', 'BusinessUnitController@store');
    Route::get('dashboard', 'BusinessUnitController@dashboard');
    // Cuentas por unidad (mision cuentas-por-unidad, c3): fijas, antes de las rutas `{id}`.
    Route::get('opciones', 'BusinessUnitController@opciones');
    Route::get('credit-account/{credit_account_id}/saldos', 'BusinessUnitController@saldos_de_cuenta');
    Route::put('{id}', 'BusinessUnitController@update');
    Route::delete('{id}', 'BusinessUnitController@destroy');
});

// Transferencias entre unidades (mision transferencias-entre-unidades, c2), gateado por Sanctum + la extension 'multiempresa'.
// La ruta fija `in-transit` va antes de `{id}`. Los permisos se chequean en el controlador.
Route::middleware(['auth:sanctum', 'check_extencion_empresa:multiempresa'])->prefix('unit-transfers')->group(function () {
    Route::get('/', 'UnitTransferController@index');
    Route::get('in-transit', 'UnitTransferController@in_transit');
    Route::post('/', 'UnitTransferController@store');
    Route::get('{id}', 'UnitTransferController@show');
    Route::delete('{id}', 'UnitTransferController@destroy');
    Route::post('{id}/send', 'UnitTransferController@send');
    Route::post('{id}/receive', 'UnitTransferController@receive');
    Route::post('{id}/reject', 'UnitTransferController@reject');
    Route::post('{id}/resolve-missing', 'UnitTransferController@resolve_missing');
});
