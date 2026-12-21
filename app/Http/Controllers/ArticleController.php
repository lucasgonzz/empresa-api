<?php

namespace App\Http\Controllers;

use App\Exports\ArticleClientsExport;
use App\Exports\ArticleExport;
use App\Http\Controllers\CommonLaravel\Helpers\GeneralHelper;
use App\Http\Controllers\CommonLaravel\Helpers\ImportHelper;
use App\Http\Controllers\CommonLaravel\ImageController;
use App\Http\Controllers\CommonLaravel\SearchController;
use App\Http\Controllers\Helpers\ArticleChannelDescriptionHelper;
use App\Http\Controllers\Helpers\ArticleHelper;
use App\Http\Controllers\Helpers\PruebaHitosHelper;
use App\Http\Controllers\Helpers\ArticleImportHelper;
use App\Http\Controllers\Helpers\ArticleTablePdfHelper;
use App\Http\Controllers\Helpers\ArticleTablePdfPriceTypeHelper;
use App\Http\Controllers\Helpers\ArticleTicketDesignHelper;
use App\Http\Controllers\Helpers\CriterioDePrecioHelper;
use App\Http\Controllers\Helpers\DesglosePrecioHelper;
use App\Http\Controllers\Helpers\InventoryLinkageHelper;
use App\Http\Controllers\Helpers\Numbers;
use App\Http\Controllers\Helpers\OnlineStoreSeoHelper;
use App\Http\Controllers\Helpers\UserHelper;
use App\Http\Controllers\Helpers\VehicleCompatibilityHelper;
use App\Http\Controllers\Helpers\article\ArticlePriceTypeHelper;
use App\Http\Controllers\Helpers\article\ArticlePricesHelper;
use App\Http\Controllers\Helpers\article\ArticlePriceTypeMonedaHelper;
use App\Http\Controllers\Helpers\article\ArticleProviderDiscountHelper;
use App\Http\Controllers\Helpers\article\ArticleUbicationsHelper;
use App\Http\Controllers\Helpers\article\ArticleVariantHelper;
use App\Http\Controllers\Helpers\article\BarCodeAutomaticoHelper;
use App\Http\Controllers\Helpers\asistente_ia\FichaArticuloIaHelper;
use App\Http\Controllers\Helpers\article\ResetStockHelper;
use App\Http\Controllers\Helpers\article\SincronizacionOfflineArticulosHelper;
use App\Http\Controllers\Helpers\article\UpdateAddressesStockHelper;
use App\Http\Controllers\Helpers\article\UpdateVariantsStockHelper;
use App\Http\Controllers\Helpers\combo\ComboCalculadoHelper;
use App\Http\Controllers\Helpers\import\article\InitExcelImport;
use App\Http\Controllers\Pdf\ArticleBarCodePdf;
use App\Http\Controllers\Pdf\ArticleListPdf;
use App\Http\Controllers\Pdf\ArticleOfferSheetPdf;
use App\Http\Controllers\Pdf\ArticleTablePdf;
use App\Http\Controllers\Pdf\ArticlePdf\TruvariArticleListPdf;
use App\Http\Controllers\Pdf\ArticleTicketPdf;
use App\Http\Controllers\Pdf\ArticleTicket\ArticleBarCodeEtiquetasPdf;
use App\Http\Controllers\Pdf\ArticleTicket\ArticleTicketDesignPdf;
use App\Imports\ArticleImport;
use App\Imports\LocationImport;
use App\Imports\ProvinciaImport;
use App\Jobs\ProcessArticleImport;
use App\Http\Controllers\Helpers\ExportHistoryHelper;
use App\Jobs\ProcessArticleExportJob;
use App\Http\Controllers\Helpers\Excel\Article\ArticleExportStreamer;
use App\Services\Filter\FilterHistoryService;
use App\Jobs\ProcessDeleteArticleFromTiendaNube;
use App\Models\ArticlePdf as ArticlePdfLayout;
use App\Jobs\ProcessSyncArticleToTiendaNube;
use App\Jobs\SyncProductToMercadoLibre;
use App\Models\Article;
use App\Models\PdfColumnProfile;
use App\Services\DemoEventoEmitter;
use App\Models\User;
use App\Services\MercadoLibre\ProductService;
use App\Http\Controllers\Helpers\ArticleMeliHelper;
use App\Services\Pdf\Catalog\CatalogClassic;
use App\Services\Pdf\Catalog\TCPDCCatalog;
use App\Services\TiendaNube\TiendaNubeSyncArticleService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Session;
use Illuminate\Support\Str;
use Maatwebsite\Excel\Facades\Excel;

class ArticleController extends Controller
{

    // Se usa para descargar los articulos para modo offline
    function index(Request $request) {
        // Techo en 1000 (no 2000 como Provider/Client): cada fila trae ~20 relaciones via
        // withAll(), la respuesta más pesada del sistema.
        $per_page = (int) $request->input('per_page', 500);
        if ($per_page <= 0) {
            $per_page = 500;
        }
        if ($per_page > 1000) {
            $per_page = 1000;
        }

        /*
         * La marca de esta sincronización (misión ingreso-sin-internet, 23/10/2026), tomada ANTES
         * de la consulta y devuelta como `sincronizado_hasta`: la SPA la usa como `updated_after`
         * de la próxima vuelta en lugar del reloj del equipo al terminar la descarga, que perdía
         * artículos. Ver SincronizacionOfflineArticulosHelper::marca_de_sincronizacion().
         */
        $sincronizado_hasta = SincronizacionOfflineArticulosHelper::marca_de_sincronizacion();

        $models = Article::where('user_id', $this->userId())
                            // ->where('id', 0)
                            ->where('status', 'active')
                            ->where(function($q) {
                                $q->where('es_insumo', 0)
                                    ->orWhereNull('es_insumo');
                            });

        $updated_after = $request->input('updated_after');

        if ($updated_after) {

            Log::info('updated_after: '.$updated_after);

            $models = $models->where(function($query) use ($updated_after) {
                                $query->where('updated_at', '>', $updated_after)
                                    ->orWhere('final_price_updated_at', '>', $updated_after);
                            });
        }
        $models = $models->orderBy('created_at', 'DESC')
                            // Sin el vector de embeddings: 29 KB por fila que ningún front lee
                            // (4.0.24). El select explícito del scope va antes de withAll(), que
                            // sólo agrega eager loads y no toca las columnas.
                            ->sinEmbedding()
                            ->withAll()
                            ->paginate($per_page);

        // `models` queda idéntico; `sincronizado_hasta` y `description_channels_available` son claves nuevas que la
        // SPA vieja ignora. La segunda le avisa a la SPA nueva que el servidor ya maneja las descripciones por
        // canal, también cuando la página viene sin filas (alta con base vacía).
        return response()->json([
            'models'                         => $models,
            'sincronizado_hasta'             => $sincronizado_hasta,
            'description_channels_available' => true,
        ], 200);
    }

    /**
     * Devuelve únicamente artículos marcados como insumos.
     *
     * Se usa en Producción V2 para seleccionar insumos sin mezclar con el listado general.
     *
     * @param  \Illuminate\Http\Request  $request Request HTTP (opcional: updated_after).
     * @return \Illuminate\Http\JsonResponse
     */
    function get_insumos(Request $request) {
        // Techo en 1000: mismo criterio que ArticleController@index (withAll() por fila).
        $per_page = (int) $request->input('per_page', 500);
        if ($per_page <= 0) {
            $per_page = 500;
        }
        if ($per_page > 1000) {
            $per_page = 1000;
        }

        // Query base: insumos activos del usuario autenticado.
        $models = Article::where('user_id', $this->userId())
                            ->where('status', 'active')
                            ->where('es_insumo', 1)
                            ->orderBy('created_at', 'DESC')
                            ->withAll()
                            ->paginate($per_page);

        return response()->json(['models' => $models], 200);
    }

    function index_deleted(Request $request) {

        /**
         * Define cantidad de registros por página para sincronización offline.
         * Se limita para evitar requests demasiado pesadas en catálogos grandes.
         */
        $per_page = (int) $request->input('per_page', 500);
        if ($per_page <= 0) {
            $per_page = 500;
        }
        if ($per_page > 2000) {
            $per_page = 2000;
        }

        $updated_after = $request->input('updated_after');

        $models = Article::where('user_id', $this->userId())
                            ->withTrashed();

        if ($updated_after) {

            Log::info('index_deleted updated_after: '.$updated_after);

            /*
             * Con marca, además de los borrados vienen los artículos VIVOS que dejaron de ser
             * vendibles (pasados a inactivo o a insumo) después de la marca (misión
             * ingreso-sin-internet, 23/10/2026). La SPA saca del caché offline todo lo que llega
             * acá, y esos no venían ni acá (no están borrados) ni en index() (ya no son
             * vendibles): quedaban en el caché para siempre y se podían vender sin conexión. El
             * criterio es exactamente el complemento del de index(); ver
             * SincronizacionOfflineArticulosHelper::aplicar_criterio_de_no_vendibles().
             *
             * 🔴 Y el orden pasa a ser por `id`: los vivos tienen `deleted_at` NULL, y ordenar por
             * una columna con valores repetidos no es estable entre páginas (la misma fila puede
             * caer en dos páginas y otra en ninguna). Por `id` es único y estable. La SPA no
             * depende del orden: borra por id.
             */
            $models = SincronizacionOfflineArticulosHelper::aplicar_criterio_de_no_vendibles($models, $updated_after)
                            ->orderBy('id', 'ASC');

        } else {

            // Sin marca (primera sincronización, caché vacío): solo los borrados, como siempre.
            $models = $models->whereNotNull('deleted_at')
                            ->orderBy('deleted_at', 'DESC');
        }
        
        $models = $models
                            // Sin el vector de embeddings: mismo criterio que index() (misión
                            // busqueda-lenta-y-pausa-embeddings, sobre lo que dejó optimizacion-vps-fase1
                            // / 4.0.24). Esta consulta no usa withAll(), así que el scope no tiene que
                            // ir antes de nada más: alcanza con encadenarlo antes de paginate().
                            ->sinEmbedding()
                            ->paginate($per_page);

        return response()->json(['models' => $models], 200);
    }

    function deletedModels($last_updated) {
        $models = Article::where('user_id', $this->userId())
                            // ->whereNotNull('deleted_at')
                            ->withTrashed()
                            ->where('deleted_at', '>', $last_updated)
                            ->orderBy('created_at', 'DESC')
                            // ->withAll()
                            ->get();
        // return response()->json(['models' => []], 200);
        return response()->json(['models' => $models], 200);
    }

    function show($id) {
        return response()->json(['model' => $this->fullModel('article', $id)], 200);
    }

    /**
     * La ficha del artículo para la tarjeta que abre el hover sobre una mención del chat del
     * asistente (misión agente-ia-mano-derecha, §2 del contrato, 16/9/2026): nombre, foto, código,
     * precio, proveedor, stock total, stock por depósito y listas de precios en UN request.
     *
     * 🔴 Es una ruta aparte de `show()` y no un `with` más: `show()` resuelve por id PELADO
     * (Controller::fullModel()) y devuelve el artículo de cualquier comercio; acá la consulta va
     * scopeada por `user_id` y contesta 404 si el artículo no es del dueño. Y devuelve SOLO lo que
     * la tarjeta dibuja: `show()` arrastra el modelo entero con todas sus relaciones, que para un
     * hover de dos segundos es pagar de más.
     *
     * El recorte por `article.stock_only_sucursal` lo hace el helper: la SPA dibuja lo que llega.
     *
     * @param  int  $id
     * @return \Illuminate\Http\JsonResponse  200 {model} · 404 {message}
     */
    function ficha_asistente($id) {
        $model = FichaArticuloIaHelper::ficha($id, $this->userId(), UserHelper::user(false));

        if (is_null($model)) {

            return response()->json(['message' => 'Artículo no encontrado.'], 404);
        }

        return response()->json(['model' => $model], 200);
    }

    /**
     * Misión `costo-bruto-por-condicion-fiscal` (20/8/2026) — Resuelve `articles.cost` a partir de
     * lo que tipeó el usuario en el ABM del listado.
     *
     * El formulario tiene DOS inputs: uno para el costo NETO (sin IVA) y otro para el BRUTO (con
     * IVA). El request trae el número tipeado en `cost` y, en `cost_incluye_iva`, en cuál de los dos
     * lo tipeó. Si fue en el de bruto, acá se le saca el IVA.
     *
     * 🔴 **Siempre se guarda el neto.** Es la convención del sistema y no se negocia: hay 176
     * lecturas de `->cost` en 62 archivos que la asumen, y `articles` es tabla compartida con
     * tienda. Lo que cambia con esta misión es que `cost` pasa a ser DERIVADO — lo calcula el
     * sistema — en vez de ser lo que alguien tipeó.
     *
     * Hasta esta misión el ABM hacía `$model->cost = $request->cost` literal, o sea daba por hecho
     * que el número ya venía neto, mientras la compra a proveedor sí le sacaba el IVA. El mismo
     * artículo costeaba distinto según por dónde entrara: un Monotributista que cargaba 1000 desde
     * el listado terminaba costeando 1210, porque aplicar_descuentos_e_iva() le suma el IVA encima
     * de un número que ya lo tenía adentro.
     *
     * 🔴 `cost_incluye_iva` viaja SIEMPRE, aunque sea en `false`, y acá no hay ningún fallback por
     * condición fiscal ni por configuración de la cuenta. Si la clave no llegara y esto asumiera
     * algo, un guardado que ni toca el costo —corregir el nombre, cambiar la categoría— terminaría
     * descomponiendo un número que YA era neto: 1000 → 826,45 → 683,01, un 21% por guardado. Lo
     * midió el checker de la Fase 5 sobre una versión anterior de esta misma misión.
     *
     * 🔴 Se llama DESPUES de asignar `iva_id`, nunca antes. Si el usuario cambió la alícuota y el
     * costo en el mismo submit, el back-out tiene que usar la alícuota NUEVA: por eso
     * back_out_iva() fuerza `load('iva')` en vez de `loadMissing()`, y por eso acá el orden importa.
     *
     * @param  \App\Models\Article $model
     * @param  Request             $request
     * @return \App\Models\Article
     */
    private function set_costo_desde_request($model, Request $request)
    {
        $cost = $request->cost;

        // Costo vacío: no hay nada que descomponer.
        if (is_null($cost) || $cost === '') {
            $model->cost = $cost;
            return $model;
        }

        /*
         * 🔴 El costo puede llegar escrito con formato («$88.782,13», pegado desde un Excel o la
         * edición rápida). En PHP 8 (VPS) eso es TypeError en `Numbers::price()` y en el shared lo
         * rechaza MySQL con «Incorrect decimal value». Se lee con el formato argentino; un número
         * común («88782.13») pasa tal cual.
         */
        if (!is_numeric($cost)) {

            $costo_leido = Numbers::parse_input_decimal($cost);

            if (is_null($costo_leido)) {
                throw \Illuminate\Validation\ValidationException::withMessages([
                    'cost' => ['El costo no es un número válido.'],
                ]);
            }

            $cost = $costo_leido;
        }

        /*
         * Para un Responsable Inscripto manda el formulario: declara en cuál de los dos inputs se
         * tipeó. Para un Monotributista migrado no se descompone nunca y el resolvedor ignora lo
         * declarado — ver el bloque en ArticlePricesHelper::el_costo_cargado_es_bruto().
         *
         * 🔴 Que para el MT la respuesta sea SIEMPRE "no descomponer" es lo que hace seguro usar el
         * resolvedor acá. Con la regla anterior (MT ⇒ siempre bruto) esto no se podía: el formulario
         * manda el modelo entero en cada guardado, así que corregirle el nombre a un artículo llega
         * con el `cost` que devolvió el servidor, y forzar "bruto" le sacaba el IVA a un número que
         * ya no lo tenía — 1000 → 826,45 → 683,01, un 21% por guardado, medido por el checker de la
         * Fase 5 de la misión anterior. "No descomponer" no tiene ese riesgo: es idempotente.
         */
        $lo_tipeado_es_bruto = ArticlePricesHelper::el_costo_cargado_es_bruto(
            UserHelper::user(),
            $request->cost_incluye_iva
        );

        if (!$lo_tipeado_es_bruto) {
            $model->cost = $cost;
            return $model;
        }

        $model->cost = ArticlePricesHelper::back_out_iva($model, $cost);

        return $model;
    }

    function store(Request $request) {
        $argumentos = func_get_args();
        return \App\Services\HistorialPreciosService::ejecutar([], null, 'ficha', function () use ($argumentos) {
            return call_user_func_array([$this, 'store_sin_historial'], $argumentos);
        });
    }

    function store_sin_historial(Request $request) {
        // El campo opcional se valida antes de crear la ficha y se guarda en su misma transacción.
        $vehicle_rows = VehicleCompatibilityHelper::submitted_rows($request, 'article.store');
        \App\Services\ProductFacts\ApplyProductFacts::validate($request, $this->userId());
        $model = new Article();
        // $model->num                               = $this->num('articles');
        $model->bar_code                          = $request->bar_code;
        $model->sku                               = $request->sku;
        $model->provider_code                     = $request->provider_code;
        $model->provider_id                       = $request->provider_id;
        $model->category_id                       = $request->category_id;
        $model->sub_category_id                   = $request->sub_category_id;
        $model->brand_id                          = \App\Services\ProductFacts\ApplyProductFacts::brand($request, $this->userId());
        $model->name                              = ucfirst($request->name);
        $model->slug                              = ArticleHelper::slug($request->name);
        // `cost` NO se asigna acá: lo resuelve set_costo_desde_request() más abajo, después de
        // `iva_id` y `aplicar_iva`, porque el back-out del IVA necesita la alícuota ya seteada.
        $model->cost_in_dollars                   = $request->cost_in_dollars;
        $model->costo_mano_de_obra                = $request->costo_mano_de_obra;
        $model->provider_cost_in_dollars          = $request->provider_cost_in_dollars;
        $model->apply_provider_percentage_gain    = $request->apply_provider_percentage_gain;
        /*
         * Mision 44: un margen o un precio manual que llegan vacios o en cero se guardan
         * como null. Un percentage_gain = 0 conviviendo con un price cargado es el estado
         * que dejaba los DOS inputs de la ficha bloqueados y sin salida; normalizarlo aca
         * es lo que impide que la interfaz lo vuelva a generar. No cambia ningun precio:
         * sumar 0% y no sumar nada dan el mismo numero.
         */
        $model->price                             = CriterioDePrecioHelper::normalizar($request->price);
        $model->percentage_gain                   = CriterioDePrecioHelper::normalizar($request->percentage_gain);
        $model->percentage_gain_blanco                   = $request->percentage_gain_blanco;
        $model->provider_price_list_id            = $request->provider_price_list_id;
        $model->iva_id                            = $request->iva_id;
        $model->aplicar_iva                       = $request->aplicar_iva;

        // Con `iva_id` y `aplicar_iva` ya asignados, recién ahora se puede descomponer el costo.
        $model = $this->set_costo_desde_request($model, $request);

        // $model->stock                             = $request->stock;
        $model->stock_min                         = $request->stock_min;
        $model->online                            = $request->online;
        $model->in_offer                          = $request->in_offer;
        $model->precio_pausado                    = $request->precio_pausado;
        $model->default_in_vender                 = $request->default_in_vender;
        $model->personalizar_price_en_vender                 = $request->personalizar_price_en_vender;


        // Vinoteca
        $model->bodega_id                           = $request->bodega_id;
        $model->cepa_id                             = $request->cepa_id;
        $model->origen                              = $request->origen;
        $model->presentacion                        = $request->presentacion;


        // Autopartes
        $model->espesor                         = $request->espesor;
        $model->modelo                          = $request->modelo;
        $model->pastilla                        = $request->pastilla;
        $model->diametro                        = $request->diametro;
        $model->litros                          = $request->litros;
        // Descripciones por canal (Categoría, Tienda online, Mercado Libre) y texto plano de búsqueda
        // (`descripcion`, `meli_descripcion`): sólo se tocan las claves que vienen en el request, una clave
        // omitida no limpia el valor guardado (misión descripcion-articulo-por-canal).
        ArticleChannelDescriptionHelper::apply_request($model, $request);
        OnlineStoreSeoHelper::apply_request($model, $request, OnlineStoreSeoHelper::ARTICLE_FIELDS);
        $model->contenido                       = $request->contenido;
        $model->cm3                             = $request->cm3;
        $model->calipers                        = $request->calipers;
        $model->juego                           = $request->juego;

        // Propiedades de distribuidora (extensión articulos_con_propiedades_de_distribuidora).
        // `contenido` se asigna arriba, en el bloque de autopartes, porque lo comparten las dos.
        $model->unidades_por_bulto              = $request->unidades_por_bulto;
        $model->tipo_envase_id                  = $request->tipo_envase_id;


        $model->unidades_individuales              = $request->unidades_individuales;
        $model->unidad_medida_id                   = $request->unidad_medida_id;
        $model->medida                             = $request->medida;
        $model->omitir_en_lista_pdf                = $request->omitir_en_lista_pdf;


        // Tienda nube
        $model->peso                                = $request->peso;
        $model->profundidad                         = $request->profundidad;
        $model->ancho                               = $request->ancho;
        $model->alto                                = $request->alto;
        $model->disponible_tienda_nube              = $request->disponible_tienda_nube;
        $model->precio_promocional                  = $request->precio_promocional;

        $model->seo_title                           = $request->seo_title;
        $model->seo_description                     = $request->seo_description;
        $model->requires_shipping                   = $request->requires_shipping;
        $model->free_shipping                       = $request->free_shipping;
        $model->video_url                           = $request->video_url;

        $model->needs_sync_with_tn                  = 1;


        // Mercado Libre
        $model->mercado_libre                       = $request->mercado_libre;
        $model->meli_listing_type_id                = $request->meli_listing_type_id;
        $model->meli_buying_mode_id                 = $request->meli_buying_mode_id;
        $model->meli_item_condition_id              = $request->meli_item_condition_id;

        $model->plu                                = $request->plu;
        $model->es_insumo                           = $request->es_insumo;

        $model->user_id                           = $this->userId();
        if (isset($request->status)) {
            $model->status = $request->status;
        }
        $model->save();
        if ($vehicle_rows !== null) {
            VehicleCompatibilityHelper::replace_rows($model, $vehicle_rows);
        }

        BarCodeAutomaticoHelper::set_bar_code($model);

        $model->addresses()->sync([]);
        
        ArticlePriceTypeMonedaHelper::attach_price_type_monedas($model, $request->price_type_monedas, null, $request->price_types);

        ArticlePriceTypeHelper::attach_price_types($model, $request->price_types);

        // GeneralHelper::attachModels($model, 'addresses', $request->addresses, ['amount']);
        // ArticleHelper::setArticleStockFromAddresses($model);

        ArticleHelper::setDeposits($model, $request);

        $this->updateRelationsCreated('article', $model->id, $request->childrens);

        \App\Services\ProductFacts\ApplyProductFacts::description($request, $model);

        GeneralHelper::attachModels($model, 'tags', $request->tags);

        /**
         * Dinamica anterior al merge de refractor, detras de la preferencia del comercio
         * `users.aplicar_descuentos_proveedor_al_asignar` (APAGADA por defecto): crear un articulo
         * con proveedor le materializa los descuentos de ese proveedor.
         *
         * Va ANTES de setFinalPrice porque es justamente el costo_real lo que tiene que salir con
         * los descuentos ya aplicados. Con la preferencia apagada cuesta un solo acceso a columna y
         * el articulo se guarda exactamente igual que antes.
         *
         * Sin proveedor anterior: el articulo se acaba de crear.
         */
        ArticleProviderDiscountHelper::aplicar_al_asignar_proveedor($model, null);

        $model = ArticleHelper::setFinalPrice($model);

        // Relacionar proveedor y codigo de proveedor
        $this->attach_provider($model);
        // ArticleHelper::attachProvider($request, $model);

        // ArticleHelper::setStockFromStockMovement($model);

        // $this->sendAddModelNotification('article', $model->id);

        ArticleVariantHelper::set_default_properties($model);

        ArticleUbicationsHelper::init_ubications($model);

        // ProductService::add_article_to_sync($model);
        // TiendaNubeSyncArticleService::add_article_to_sync($model);

        $this->guardar_mercado_libre($model, $request);

        $inventory_linkage_helper = new InventoryLinkageHelper();
        $inventory_linkage_helper->checkArticle($model);

        Log::info('se guardo article con id: '.$model->id);

        /**
         * Evento de la demo (mision 50). Va del lado del servidor y no del SPA porque desde
         * el front seria falsificable y, peor, se perderia cuando el lead cree el articulo
         * por un camino distinto al guiado — que es justo lo que la demo quiere permitir
         * (decision T4 de demo_experiencia.md §9).
         *
         * 🔴 En una instancia de cliente real esto es un no-op de costo cero: la primera
         * guarda de emitir() mira el marcador de sesion de demo y sale sin tocar la base.
         * Este endpoint es de los mas calientes del sistema y no puede pagar una query mas.
         *
         * Va despues del save() y de todo lo que cuelga de el, con el articulo ya escrito:
         * un evento emitido antes de que la escritura este confirmada le miente al roadmap.
         */
        DemoEventoEmitter::emitir('articulo.creado', null, ['id' => $model->id]);

        // Hito de la prueba gratuita (C2, misión prueba-experiencia-empresa): cero costo fuera de una prueba.
        \Illuminate\Support\Facades\DB::afterCommit(function () use ($model) {
            PruebaHitosHelper::emitir('prueba.articulo_creado', ['id' => (int) $model->id]);
        });

        return response()->json(['model' => $this->fullModel('Article', $model->id)], 201);
    }

    function attach_provider($article) {
        if (
            $article->provider_id
        ) {

            // Se incluyen proveedores borrados (SoftDeletes): el vínculo puede existir en
            // article_provider aunque el proveedor esté borrado, y un attach() chocaría
            // con el índice único uniq_article_provider (error 500).
            $exist = $article->providers()->withTrashed()->where('provider_id', $article->provider_id)->first();

            if ($exist) {
                
                $article->providers()->updateExistingPivot($article->provider_id, [
                    'cost'                      => $article->cost,
                    'price'                     => $article->final_price,
                    'provider_code'             => $article->provider_code,
                ]);

            } else {

                $article->providers()->attach($article->provider_id, [
                    'cost'                      => $article->cost,
                    'price'                     => $article->final_price,
                    'provider_code'             => $article->provider_code,
                ]);

            }


        }
    }

    function update(Request $request) {
        $argumentos = func_get_args();
        return \App\Services\HistorialPreciosService::ejecutar([(int) $request->id], null, 'ficha', function () use ($argumentos) {
            return call_user_func_array([$this, 'update_sin_historial'], $argumentos);
        });
    }

    function update_sin_historial(Request $request) {
        // Log::info('Se esta usando la bbdd = '.config('database.connections.mysql.database'));
        // Las escrituras nuevas verifican que la ficha de la ruta pertenezca al comercio.
        $vehicle_rows = VehicleCompatibilityHelper::submitted_rows($request, 'article.update');
        $has_seo_fields = !empty(OnlineStoreSeoHelper::submitted_changes($request, OnlineStoreSeoHelper::ARTICLE_FIELDS));
        if ($vehicle_rows !== null || $has_seo_fields) {
            abort_unless((string) $request->route('article') === (string) $request->id, 404);
            $model = VehicleCompatibilityHelper::owned_article((int) $request->id, $this->userId(), true);
            if ($vehicle_rows !== null) {
                VehicleCompatibilityHelper::check_revision($model, $request);
            }
        } else {
            $model = Article::find($request->id);
        }

        $actual_stock = $model->stock;
        $actual_provider_id = $model->provider_id;

        /*
         * Entradas del costo real ANTES de pisar nada con el request (misión
         * guardar-sin-cambios-listas-y-costo-real): si después del guardado siguen iguales, el costo real
         * guardado se conserva (ver ArticleHelper::setFinalPrice_sin_historial). Y el `costo_real` guardado
         * y las monedas, para saber si el guardado cambió algo de las listas (ver la foto de más abajo).
         */
        $entradas_del_costo_antes = ArticlePricesHelper::entradas_del_costo_real($model);
        $costo_real_antes         = $model->costo_real;
        
        $model->status                            = 'active';
        $model->provider_id                       = $request->provider_id;
        $model->featured                          = $request->featured;
        $model->bar_code                          = $request->bar_code;
        $model->sku                               = $request->sku;
        $model->provider_code                     = $request->provider_code;
        $model->provider_id                       = $request->provider_id;
        $model->category_id                       = $request->category_id;
        $model->sub_category_id                   = $request->sub_category_id;
        // `cost`: ver la nota en store(). Se resuelve después de `iva_id` / `aplicar_iva`.
        $model->costo_mano_de_obra                = $request->costo_mano_de_obra;
        $model->cost_in_dollars                   = $request->cost_in_dollars;
        $model->provider_cost_in_dollars          = $request->provider_cost_in_dollars;
        $model->brand_id                          = $request->brand_id;
        $model->iva_id                            = $request->iva_id;
        $model->aplicar_iva                       = $request->aplicar_iva;

        // Con `iva_id` y `aplicar_iva` ya asignados, recién ahora se puede descomponer el costo.
        $model = $this->set_costo_desde_request($model, $request);

        // ¿El request cambió algo de lo que entra al costo real? (costo, alícuota de IVA, si se aplica, proveedor)
        $costo_sin_cambios = ArticlePricesHelper::entradas_del_costo_real($model) === $entradas_del_costo_antes;

        /* Mision 44: mismo criterio que en store(), ver el comentario de alla. */
        $model->percentage_gain                   = CriterioDePrecioHelper::normalizar($request->percentage_gain);
        $model->percentage_gain_blanco                   = $request->percentage_gain_blanco;
        $model->provider_price_list_id            = $request->provider_price_list_id;
        $model->price                             = CriterioDePrecioHelper::normalizar($request->price);
        $model->apply_provider_percentage_gain    = $request->apply_provider_percentage_gain;
        // $model->stock                             = $request->stock;
        // $model->stock                             += $request->new_stock;
        $model->stock_min                         = $request->stock_min;
        $model->online                            = $request->online;
        $model->in_offer                          = $request->in_offer;
        $model->precio_pausado                    = $request->precio_pausado;
        $model->default_in_vender                 = $request->default_in_vender;
        $model->personalizar_price_en_vender                 = $request->personalizar_price_en_vender;
        


        // Vinoteca
        $model->bodega_id                           = $request->bodega_id;
        $model->cepa_id                             = $request->cepa_id;
        $model->origen                              = $request->origen;
        $model->presentacion                        = $request->presentacion;


        $model->unidades_individuales               = $request->unidades_individuales;
        $model->unidad_medida_id                    = $request->unidad_medida_id;
        $model->medida                              = $request->medida;
        $model->omitir_en_lista_pdf                 = $request->omitir_en_lista_pdf;


        $model->mercado_libre                       = $request->mercado_libre;
        $model->meli_listing_type_id                = $request->meli_listing_type_id;
        $model->meli_buying_mode_id                 = $request->meli_buying_mode_id;
        $model->meli_item_condition_id              = $request->meli_item_condition_id;




        // Autopartes
        
        $model->espesor                         = $request->espesor;
        $model->modelo                          = $request->modelo;
        $model->pastilla                        = $request->pastilla;
        $model->diametro                        = $request->diametro;
        $model->litros                          = $request->litros;
        // Descripciones por canal (Categoría, Tienda online, Mercado Libre) y texto plano de búsqueda
        // (`descripcion`, `meli_descripcion`): sólo se tocan las claves que vienen en el request, una clave
        // omitida no limpia el valor guardado (misión descripcion-articulo-por-canal).
        ArticleChannelDescriptionHelper::apply_request($model, $request);
        OnlineStoreSeoHelper::apply_request($model, $request, OnlineStoreSeoHelper::ARTICLE_FIELDS);
        $model->contenido                       = $request->contenido;
        $model->cm3                             = $request->cm3;
        $model->calipers                        = $request->calipers;
        $model->juego                           = $request->juego;

        // Propiedades de distribuidora (extensión articulos_con_propiedades_de_distribuidora).
        // `contenido` se asigna arriba, en el bloque de autopartes, porque lo comparten las dos.
        $model->unidades_por_bulto              = $request->unidades_por_bulto;
        $model->tipo_envase_id                  = $request->tipo_envase_id;




        // Tienda nube
        $model->peso                                = $request->peso;
        $model->profundidad                         = $request->profundidad;
        $model->ancho                               = $request->ancho;
        $model->alto                                = $request->alto;
        $model->disponible_tienda_nube              = $request->disponible_tienda_nube;
        $model->precio_promocional                  = $request->precio_promocional;

        $model->seo_title                           = $request->seo_title;
        $model->seo_description                     = $request->seo_description;
        $model->requires_shipping                   = $request->requires_shipping;
        $model->free_shipping                       = $request->free_shipping;
        $model->video_url                           = $request->video_url;
        
        $model->needs_sync_with_tn                  = 1;


        $model->plu                                 = $request->plu;
        $model->es_insumo                           = $request->es_insumo;

        
        $model->name = ucfirst($request->name);

        /**
         * El slug es la URL pública del artículo en la tienda (`/articulos/<slug>/<commerce_id>`):
         * un link compartido se rompe si cambia. Por eso solo se recalcula si cambió el nombre o
         * si el artículo no tiene slug todavía.
         *
         * Antes se recalculaba en CADA guardado y sin excluir al propio artículo: slug() lo
         * encontraba a sí mismo con ese slug y le agregaba `-1`, y en el guardado siguiente, con
         * el slug base ya libre, volvía al original. El slug alternaba `nombre` <-> `nombre-1`.
         * Cuando sí se recalcula, se pasa `$model->id` para que no choque consigo mismo.
         */
        if ($model->isDirty('name') || is_null($model->slug) || $model->slug === '') {
            $model->slug = ArticleHelper::slug($request->name, $model->id);
        }
        $model->save();
        if ($vehicle_rows !== null) {
            VehicleCompatibilityHelper::replace_rows($model, $vehicle_rows);
        }

        
        // GeneralHelper::attachModels($model, 'addresses', $request->addresses, ['amount']);
        // ArticleHelper::setArticleStockFromAddresses($model);

        /*
         * 🔴 Foto de las filas de `article_price_type` ANTES de que attach_price_types() las pise con el
         * valor del request: setFinalPrice() la usa para decidir el `previus_final_price` de cada lista
         * (sólo se mueve si cambió el precio persistible; un precio a mano 9 -> 10 deja 9 como anterior).
         * Sin foto compararía 10 contra 10. Se descarta en el `finally` de abajo. Ver PLAN
         * guardar-sin-cambios-derivados-null.
         */
        $foto_de_pivots  = ArticlePricesHelper::foto_de_pivots($model);
        $foto_de_monedas = ArticlePricesHelper::foto_de_monedas($model);

        ArticlePriceTypeMonedaHelper::attach_price_type_monedas($model, $request->price_type_monedas, null, $request->price_types);
        
        ArticlePriceTypeHelper::attach_price_types($model, $request->price_types);

        /**
         * Mismo criterio que en store(), con el proveedor que el articulo tenia ANTES de este
         * guardado (`$actual_provider_id`, capturado arriba de todo, antes de pisar la propiedad).
         *
         * En la practica cubre el hueco de "articulo sin proveedor al que se le pone uno". El
         * cambio A -> B por ELEGIR otro proveedor no llega hasta aca: lo intercepta el modal de
         * confirmacion (ChangeProvider.vue) y pega contra `change_provider`, que tiene sus propios
         * flags y NO depende de esta preferencia.
         *
         * ⚠️ Lo que SI llega hasta aca es QUITAR el proveedor con la X del campo: ese camino no
         * pasa por `confirm_change_function` (el hook solo corre al elegir un modelo, no al
         * limpiar). El helper sale solo en ese caso y no toca ningun descuento — ver la guarda de
         * "sin proveedor nuevo no se toca nada" en aplicar_al_asignar_proveedor(), que es lo que
         * evita que quitar el proveedor le borre al articulo los descuentos de una compra.
         */
        ArticleProviderDiscountHelper::aplicar_al_asignar_proveedor($model, $actual_provider_id);

        ArticlePricesHelper::usar_foto_de_pivots($model->id, $foto_de_pivots);
        ArticlePricesHelper::usar_foto_de_monedas($model->id, $foto_de_monedas, $costo_real_antes);

        if ($costo_sin_cambios) {
            ArticlePricesHelper::conservar_costo_real($model->id);
        }

        try {
            $model = ArticleHelper::setFinalPrice($model);
        } finally {
            ArticlePricesHelper::olvidar_foto_de_pivots();
        }

        $this->attach_provider($model);

        ArticleHelper::setDeposits($model, $request);
        // ArticleHelper::checkAdvises($model);

        ArticleHelper::checkRecipesForSetPirces($model, $this);
        
        GeneralHelper::attachModels($model, 'tags', $request->tags);

        // $this->sendAddModelNotification('article', $model->id);

        // ProductService::add_article_to_sync($model);
        // TiendaNubeSyncArticleService::add_article_to_sync($model);

        $this->guardar_mercado_libre($model, $request);
        
        $inventory_linkage_helper = new InventoryLinkageHelper();
        $inventory_linkage_helper->checkArticle($model);

        /*
         * Hito de la prueba gratuita (misión prueba-e2e-campana-imperio, 11/11/2026): el dueño editó desde la
         * ficha un artículo que ya existía (nombre, costo, precio, stock). Cero costo fuera de una prueba.
         *
         * Va acá y en ningún otro lado a propósito: este método solo lo alcanza `PUT api/article/{id}`, o sea
         * el formulario del artículo. La importación de Excel, la actualización masiva y el alta (`store` y
         * `newArticle`, que tienen su propio hito `prueba.articulo_creado`) no pasan por acá. Después del
         * commit, igual que el del alta: `update()` corre adentro de la transacción del historial de precios.
         */
        \Illuminate\Support\Facades\DB::afterCommit(function () use ($model) {
            PruebaHitosHelper::emitir('prueba.articulo_actualizado', ['id' => (int) $model->id]);
        });

        $response = ['model' => $this->fullModel('Article', $model->id)];
        if ($vehicle_rows !== null && $request->exists('vehicle_compatibilities_revision')) {
            $response['vehicle_compatibilities_revision'] = VehicleCompatibilityHelper::current_revision($model);
        }

        return response()->json($response, 200);
    }

    /**
     * Categoría y atributos de Mercado Libre del formulario del artículo (misión
     * mercado-libre-integracion, 27/10/2026).
     *
     * 🔴 Solo si el request trae `meli_attributes`: el formulario genérico manda el artículo ENTERO
     * en todo guardado (con el `meli_category_id` de la fila, que puede estar vieja), así que esa
     * clave sola no dice que el usuario tocó Mercado Libre; `meli_attributes` lo manda únicamente
     * el formulario nuevo de ML (ver el docblock de `ArticleMeliHelper`). Después se encola la
     * sincronización (si el artículo cumple las condiciones de siempre; ver
     * `ProductService::add_article_to_sync`).
     *
     * @param Article $model Artículo ya guardado.
     * @param Request $request
     * @return void
     */
    protected function guardar_mercado_libre($model, Request $request)
    {
        if (!ArticleMeliHelper::guardar_categoria_y_atributos($model, $request)) {
            return;
        }

        ProductService::add_article_to_sync($model);
    }

    // function check_tienda_nube($article) {

    //     if (env('USA_TIENDA_NUBE', false)) {
    //         dispatch(new ProcessSyncArticleToTiendaNube($article));
    //     }
    // }

    function check_delete_tienda_nube($article) {

        if (
            env('USA_TIENDA_NUBE', false)
            && $article->tiendanube_product_id
        ) {
            dispatch(new ProcessDeleteArticleFromTiendaNube($article));
        }
    }

    function newArticle(Request $request) {
        $model = new Article();
        $model->user_id = $this->userId();
        $model->price = $request->price;
        if ($request->bar_code != '') {
            $model->bar_code = $request->bar_code;
        }
        if ($request->name != '') {
            $model->name = $request->name;
        }
        $model->save();
        ArticleHelper::setFinalPrice($model);

        /**
         * El alta rápida desde vender también es un artículo creado (misión 50). Va acá y no
         * sólo en store() porque este ES el "camino distinto al guiado" que la decisión T4 de
         * demo_experiencia.md §9 dice que no se puede perder: el lead que arma una venta y
         * carga el artículo desde ahí hizo la acción igual, y el roadmap tiene que enterarse.
         */
        DemoEventoEmitter::emitir('articulo.creado', null, ['id' => $model->id]);

        // Hito de la prueba gratuita (C2, misión prueba-experiencia-empresa): cero costo fuera de una prueba.
        \Illuminate\Support\Facades\DB::afterCommit(function () use ($model) {
            PruebaHitosHelper::emitir('prueba.articulo_creado', ['id' => (int) $model->id]);
        });

        return response()->json(['model' => $this->fullModel('Article', $model->id)], 201);
    }

    function import(Request $request) {
        $columns = GeneralHelper::getImportColumns($request);

        // Prompt 310: flags "permitir_valores_en_blanco" por columna mapeada (default false).
        $blank_flags = GeneralHelper::getImportBlankFlags($request);

        // Log::info('columns:');
        // Log::info($columns);
        /*
            Agrego columnas de:
                1. Direcciones
                2. Listas de precios
                3. Precios en BLANCO
        */
        // $columns = ArticleImportHelper::add_columns($columns);

        if ($request->has('models') && $request->file('models')->isValid()) {

            Log::info('se va a guardar archivo');
            Log::info($request->file('models'));

            $original_extension = 'xlsx';
            // $original_extension = $request->file('models')->getClientOriginalExtension();
            
            // Con time() a secas, dos importaciones del mismo segundo (dos usuarios, o dos corridas de tests)
            // pisaban el mismo archivo y el CSV que sale de él (misión importacion-excel-motor-rapido, 24/9/2026).
            // Mismo criterio que AiExcelImportController::analyze(): time() más un sufijo aleatorio.
            $filename = 'import_' . time() . '_' . Str::random(8) . '.' . $original_extension;
            $archivo_excel_path = $request->file('models')->storeAs('imported_files', $filename);

            Log::info($archivo_excel_path);

        } else if ($request->has('archivo_excel_path')) {

            Log::info('ya viene la ruta del archivo');
            $archivo_excel_path = $request->archivo_excel_path;

        } else {
            Log::info('NO se va a guardar archivo');
            return response()->json([
                'hubo_un_error' => true, 
                'message' => $request->file('models')->getError()
            ]);
        }

        Log::info('archivo_excel_path: '.$archivo_excel_path);
        $archivo_excel = storage_path('app/' . $archivo_excel_path);

        $import_uuid = (string) Str::uuid();    

        $owner = User::find($this->userId());
        
        $excel = new InitExcelImport();
        $result = $excel->importar([
            'import_uuid'           => $import_uuid, 
            'archivo_excel'         => $archivo_excel, 
            'columns'               => $columns,
            'blank_flags'           => $blank_flags,

            /*
             * Misión `costo-bruto-por-condicion-fiscal` (20/8/2026): la planilla declara si sus
             * costos vienen con IVA adentro, igual que la compra lo declara con
             * `provider_orders.precios_incluyen_iva`. Es la ÚNICA fuente de esa decisión para el
             * import: no hay fallback por condición fiscal ni por configuración de la cuenta.
             *
             * Default `false` (= los costos de la planilla son netos), que es el comportamiento
             * histórico del import: una importación que hoy anda no cambia de resultado.
             */
            'precios_incluyen_iva'  => filter_var($request->precios_incluyen_iva, FILTER_VALIDATE_BOOLEAN),
            'create_and_edit'       => $request->create_and_edit,

            /*
             * Hoja a importar, 0-based. Default 0 = primera hoja: un FormData que no manda
             * 'hoja' (la SPA sin desplegar) importa exactamente lo que importaba hasta hoy.
             *
             * No va acompañado de una fila de encabezado: la importación se rige por start_row,
             * que ya viaja y que el usuario ve. Y start_row/finish_row tienen que estar
             * calculados sobre ESTA hoja — el CSV que arma InitExcelImport es la hoja elegida,
             * 1:1, así que el número de fila cambia de significado al cambiar de hoja.
             */
            'hoja'                  => $request->input('hoja', 0),

            /*
             * Nombre de la hoja elegida, OPCIONAL (default null = "usá el índice").
             *
             * Existe por lo mismo que existe ExcelWorkbookReader::resolver_indice(): el
             * índice lo calcula SheetJS en el navegador y quien lee después es OpenSpout,
             * y los dos pueden discrepar. En el camino con IA eso queda tapado porque hay
             * ida y vuelta con el backend; acá, en el import clásico, el índice del
             * navegador va derecho a armar_archivo_csv() y nadie lo revisa. Cuando el
             * nombre viaja, gana él; cuando no, se usa el índice crudo, como hasta hoy.
             */
            'hoja_nombre'           => $request->input('hoja_nombre'),
            'start_row'             => $request->start_row,
            'finish_row'            => $request->finish_row,
            'provider_id'           => $request->provider_id, 
            'user'                  => $owner, 
            'auth_user_id'          => Auth()->user()->id, 
            'archivo_excel_path'    => $archivo_excel_path,
            'registrar_art_cre'    => $request->registrar_art_cre,
            'registrar_art_act'    => $request->registrar_art_act,

            'permitir_provider_code_repetido'                       => $request->permitir_provider_code_repetido,
            'permitir_provider_code_repetido_en_multi_providers'    => $request->permitir_provider_code_repetido_en_multi_providers,
            'actualizar_articulos_de_otro_proveedor'                => $request->actualizar_articulos_de_otro_proveedor,
            'actualizar_por_provider_code'                          => $request->actualizar_por_provider_code,
            'actualizar_proveedor'                                  => $request->actualizar_proveedor,
            'filas_repetidas_del_archivo'                           => $request->filas_repetidas_del_archivo,

            /*
             * Modo elegido por el usuario para interpretar el punto en columnas numéricas
             * ambiguas (grupo 239, prompt 04). Se normaliza acá, único punto de entrada:
             * no confiamos en que el frontend siempre mande un valor válido.
             */
            'interpretacion_punto'                                  => ImportHelper::normalizarInterpretacionPunto($request->interpretacion_punto),

            /*
             * Misión `desempate-por-nombre-codigo-repetido` (9/9/2026): cuando un
             * provider_code matchea más de un artículo, quedarse con el que además
             * coincide en nombre. Default false = comportamiento de siempre, así que una
             * SPA que todavía no lo manda importa exactamente igual que hasta hoy.
             *
             * filter_var y no cast crudo: `(bool) 'false'` en PHP da TRUE. Mismo criterio
             * que `precios_incluyen_iva`, unas líneas más arriba.
             */
            'desempatar_por_nombre'                                 => filter_var($request->desempatar_por_nombre, FILTER_VALIDATE_BOOLEAN),

            /*
             * Misión `importacion-formula-precio` (20/11/2026): opciones de lectura del Excel,
             * las mismas que manda el modal con IA. Default false = comportamiento de siempre.
             */
            'descuentos_negativos_descuentan'                       => filter_var($request->descuentos_negativos_descuentan, FILTER_VALIDATE_BOOLEAN),
            'barras_repetidas_por_codigo_de_proveedor'              => filter_var($request->barras_repetidas_por_codigo_de_proveedor, FILTER_VALIDATE_BOOLEAN),

        ]);
        
        if ($result['hubo_un_error']) {
            return response()->json([
                // 'hubo_un_error' => true,
                'message'       => $result['message'] ?? 'Ocurrió un error al preparar la importación.',
                // 'info_to_show'  => $result['info_to_show'],
                // 'functions_to_execute'  => $result['functions_to_execute'],
            ], 409);
        } else {
            return response(null, 200);
        }

    }

    function export(Request $request) {
        /**
         * Lista final de IDs de artículos a exportar.
         * Se calcula en request y se procesa el archivo dentro del job.
         */
        $article_ids = [];

        /**
         * Filtros del listado que viajan al job (null si no es una exportación filtrada).
         */
        $filters_para_el_job = null;

        if ($request->has('filters')) {
            // Filtros serializados que llegan desde frontend para el exportado.
            $jsonData = $request->query('filters');
            $filters = json_decode($jsonData, true);

            if (!is_array($filters) || !count($filters)) {
                return response()->json([
                    'message' => 'No hay filtros activos para exportar articulos',
                ], 422);
            }

            /*
             * Solo se CUENTA (28/9/2026). Antes esto corría el buscador completo -withAll() y
             * ->get() de todos los artículos filtrados- para sacarles el id y mandarle la lista al
             * job: con un filtro amplio en un catálogo como el de Servian (750k) eran cientos de
             * miles de modelos en el request. Ahora el job reaplica los mismos filtros
             * (ColumnFiltersHelper, igual que el buscador) y los recorre por lotes.
             */
            $filtrado = ArticleExportStreamer::consulta_de_filtros($this->userId(), $filters);
            $cantidad = $filtrado['models']->count();

            // Mismo registro que dejaba el buscador al resolver el filtro de la exportación.
            FilterHistoryService::log_action([
                'user_id'         => $this->userId(true),
                'auth_user_id'    => $this->userId(false),
                'action'          => 'busqueda',
                'model_name'      => 'article',
                'filtrados_count' => $cantidad,
                'afectados_count' => 0,
                'used_filters'    => $filtrado['used_filters'],
            ]);

            if (!$cantidad) {
                return response()->json([
                    'message' => 'No hay articulos que coincidan con el filtro para exportar',
                ], 422);
            }

            $filters_para_el_job = $filters;
        } else if ($request->has('articles_id')) {
            // IDs seleccionados manualmente desde listado.
            $ids = explode('-', $request->query('articles_id'));
            $article_ids = array_values(array_filter(array_map('intval', $ids)));

            if (!count($article_ids)) {
                return response()->json([
                    'message' => 'No hay articulos para exportar',
                ], 422);
            }
        }

        $export_history = ExportHistoryHelper::create_pending(
            $this->userId(),
            $this->userId(false),
            'article'
        );

        ProcessArticleExportJob::dispatch(
            $this->userId(),
            $this->userId(false),
            $article_ids,
            $export_history->id,
            $filters_para_el_job
        );

        return response()->json([
            'message' => 'La exportacion de articulos se esta procesando',
        ], 200);
    }

    function clientsExport($price_type_id = null) {
        Log::info('controller: '.$price_type_id);
        return Excel::download(new ArticleClientsExport($price_type_id), 'cc-articulos-clientes_'.date_format(Carbon::now(), 'd-m-y').'.xlsx');
    }

    function baseExport() {
        return Excel::download(new ArticleExport(null, $this->userId(), true), 'base-comerciocity-articulos.xlsx');
    }

    function providersHistory($article_id) {
        $model = Article::where('id', $article_id)
                        ->with('providers')
                        ->first();
        return response()->json(['model' => $model], 200);
    }

    function setFeatured($id) {
        $model = Article::find($id);
        // Misión asistente-diario-20261121 (M1): la cuenta del orden vive en el helper, que usa también el asistente.
        \App\Http\Controllers\Helpers\article\DestacadoDeArticuloHelper::alternar($model, $this->userId());
        return response()->json(['model' => $this->fullModel('Article', $model->id)], 200);
    }

    function setOnline($id) {
        $model = Article::find($id);
        if ($model->online) {
            $model->online = 0;
        } else {
            $model->online = 1;
        }
        $model->save();
        return response()->json(['model' => $this->fullModel('Article', $model->id)], 200);
    }

    function destroy($id, $send_notification = true) {
        $model = Article::find($id);
        
        Log::info(Auth()->user()->name.' va a eliminar ARTICLE '.$model->name.' desde controller, id: '.$model->id);

        $recipes_donde_esta_este_articulo = ArticleHelper::get_recipes_que_tienen_este_articulo_como_insumo($model);

        ArticleHelper::check_article_recipe_to_delete($model);

        $this->check_delete_tienda_nube($model);

        // Propaga el delete a los artículos espejo en clientes con inventory linkage.
        $inventory_linkage_helper = new InventoryLinkageHelper(null, $model->user_id);
        $inventory_linkage_helper->delete_client_articles_for_provider_article($model);
        
        // ImageController::deleteModelImages($model);
        $model->delete();

        /*
         * Combos calculados (misión combos-calculados, 30/9/2026): un componente borrado sigue
         * contando en el costo y el precio del combo con sus últimos valores (lo que cambia es su
         * stock, que es 0: el combo no se puede armar), así que hoy este recálculo no mueve
         * números. Está igual, y es una consulta, para que la regla "cada cambio en un componente
         * pasa por ComboCalculadoHelper" no dependa de que nadie decida distinto sobre los
         * borrados sin acordarse de enganchar esto.
         */
        ComboCalculadoHelper::recalcular_por_articulos([$model->id]);

        ArticleHelper::check_recipes_despues_de_eliminar_articulo($recipes_donde_esta_este_articulo, $this);

        if ($send_notification) {
            // $this->sendDeleteModelNotification('article', $model->id);
        }

        return response(null);
    }

    function charts($id, $from_date, $until_date) {
        $result = ArticleHelper::getChartsFromArticle($id, $from_date, $until_date);
        return response()->json(['result' => $result], 200);
    }

    function sales($id, $from_date, $until_date) {
        $result = ArticleHelper::getSalesFromArticle($id, $from_date, $until_date);
        return response()->json(['result' => $result], 200);
    }

    function barCodePdf($ids) {
        new ArticleBarCodePdf($ids);
    }

    function barCodeEtiquetasPdf(Request $request, $ids) {
        $ancho = $request->query('ancho');
        $alto = $request->query('alto');
        $propiedades = null;
        $propiedades_config_raw = $request->query('propiedades_config');

        if ($propiedades_config_raw) {
            $decoded = json_decode($propiedades_config_raw, true);
            if (is_array($decoded)) {
                $propiedades = $decoded;
            }
        }

        if (!is_array($propiedades)) {
            $propiedades_raw = $request->query('propiedades');
            if ($propiedades_raw) {
                $propiedades = array_filter(explode(',', $propiedades_raw));
            }
        }

        $codigo_barras_alto = $request->query('codigo_barras_alto');
        $interlineado = $request->query('interlineado');

        new ArticleBarCodeEtiquetasPdf(
            $ids,
            $ancho ? (int) $ancho : null,
            $alto ? (int) $alto : null,
            $propiedades,
            $codigo_barras_alto !== null && $codigo_barras_alto !== '' ? (int) $codigo_barras_alto : null,
            $interlineado !== null && $interlineado !== '' ? (int) $interlineado : null
        );
    }

    /**
     * Etiquetas de góndola de los artículos `$ids` (separados por `-`).
     *
     * Con `?article_ticket_design_id=` de un diseño DEL DUEÑO (misión disenos-etiquetas-gondola,
     * 29/9/2026) las dibuja `ArticleTicketDesignPdf` según ese diseño y responde el PDF inline.
     * Sin ese parámetro, o con un id que no es del dueño, sale el camino de siempre
     * (`ArticleTicketPdf`, con su `?price_type_id=` y la variante golonorte) sin ningún cambio:
     * un SPA viejo sigue imprimiendo igual.
     */
    function ticketsPdf($ids) {
        $diseno = $this->diseno_de_etiquetas_pedido(request()->query('article_ticket_design_id'));

        if (!is_null($diseno)) {
            $pdf = new ArticleTicketDesignPdf($diseno->diseno, $ids, $this->userId());

            return response($pdf->generar(), 200, [
                'Content-Type'        => 'application/pdf',
                'Content-Disposition' => 'inline; filename="etiquetas.pdf"',
            ]);
        }

        new ArticleTicketPdf($ids);
    }

    /**
     * La bifurcación de `ticketsPdf()`: el diseño de etiquetas pedido si es DEL DUEÑO, o null
     * (-> camino de siempre, `ArticleTicketPdf`). Separado en su propio método para poder
     * testearlo: el camino de siempre termina en `exit` y no se puede ejercitar desde PHPUnit.
     *
     * @param  mixed  $article_ticket_design_id  El `?article_ticket_design_id=` tal cual llegó.
     * @return \App\Models\ArticleTicketDesign|null
     */
    function diseno_de_etiquetas_pedido($article_ticket_design_id) {
        return ArticleTicketDesignHelper::diseno_del_dueno($article_ticket_design_id, $this->userId());
    }

    function pdf($ids, $moneda_id = null) {
        $user = $this->user();     

        if ($moneda_id == 'undefined') {
            $moneda_id = null;
        }

        if (config('app.APP_ENV') == 'production') {
            $image = $user->image_url;
        } else {
            $image = 'https://api.freelogodesign.org/assets/thumb/logo/ad95beb06c4e4958a08bf8ca8a278bad_400.png';
        }

        $pdf = new TCPDCCatalog();
        $pdf->generate(
            $image,
            $user->company_name,
            [
                'Telefono' => $user->phone,
                'Email' => $user->email,
                'Email' => $user->email,
            ],
            $ids,
            $moneda_id,
        );
    }

    function listPdf($ids) {
        new ArticleListPdf($ids);
    }

    /**
     * PDF tabular de artículos según plantilla PdfColumnProfile (model_name article).
     * Query: pdf_column_profile_id (requerido), articles_id o filters (como export Excel).
     * Opcional: price_type_id cuando el dueño usa listas de precio (columna precio final del pivot).
     *
     * Los artículos salen EN EL ORDEN que pidió el usuario: el del filtrado (ordenar_de de los
     * filtros, que aplica SearchController::search) o el de la selección (articles_id tal como
     * viene). Antes esta función terminaba con orderBy('created_at', 'DESC') y pisaba los dos
     * (misión catalogo-pdf-encabezado, 18/9/2026); la resolución y la carga viven en
     * ArticleTablePdfHelper, donde se prueban con PHPUnit.
     *
     * @param \Illuminate\Http\Request $request
     * @return void
     */
    function tablePdf(Request $request)
    {
        $profile_id = (int) $request->query('pdf_column_profile_id');
        $profile = PdfColumnProfile::where('user_id', $this->userId())
            ->where('model_name', 'article')
            ->where('id', $profile_id)
            ->with(['pdf_column_options' => function ($relation) {
                $relation->orderByPivot('order', 'asc');
            }])
            ->firstOrFail();

        $article_ids = ArticleTablePdfHelper::resolve_article_ids($request);

        if (! count($article_ids)) {
            abort(404, 'No hay artículos para generar el PDF');
        }

        /** Dueño de la sesión con sus extensiones (un empleado usa la configuración de su dueño). */
        $owner_user = UserHelper::getFullModel();

        /**
         * En el modo por extensión (flag apagado + precios por categoría/rango) una lista de la URL
         * que no es del dueño no se resuelve en silencio con el precio general: 404.
         */
        if (ArticleTablePdfPriceTypeHelper::requested_price_type_is_invalid($request->query('price_type_id'), $owner_user)) {
            abort(404, 'La lista de precios pedida no existe');
        }

        /**
         * Lista con la que se cargan los precios: la fija del diseño si la tiene (manda sobre la
         * URL); si no, la del pedido como siempre.
         */
        $effective_price_type_id = ArticleTablePdfPriceTypeHelper::effective_price_type_id(
            $profile,
            $request->query('price_type_id'),
            $owner_user
        );

        $articles = ArticleTablePdfHelper::load_articles_in_order(
            $article_ids,
            $this->userId(),
            $effective_price_type_id
        );

        new ArticleTablePdf($profile, $articles);
    }

    /**
     * Aviso previo al catálogo PDF por lista (misión soporte-t179-m47): cuántos de los artículos a
     * imprimir no tienen precio en la lista en juego y saldrían con la celda vacía. Recibe los mismos
     * parámetros que `tablePdf` (diseño, `articles_id` o `filters`, `price_type_id`). La lógica vive en
     * `ArticleTablePdfPriceTypeHelper::missing_price_summary()`.
     *
     * @param \Illuminate\Http\Request $request
     * @return \Illuminate\Http\JsonResponse {sin_precio, total, lista}
     */
    function tablePdfMissingListPrice(Request $request)
    {
        $profile = PdfColumnProfile::where('user_id', $this->userId())
            ->where('model_name', 'article')
            ->where('id', (int) $request->query('pdf_column_profile_id'))
            ->firstOrFail();

        $owner_user = UserHelper::getFullModel();

        if (ArticleTablePdfPriceTypeHelper::requested_price_type_is_invalid($request->query('price_type_id'), $owner_user)) {
            abort(404, 'La lista de precios pedida no existe');
        }

        return response()->json(ArticleTablePdfPriceTypeHelper::missing_price_summary(
            $profile,
            $owner_user,
            $request->query('price_type_id'),
            ArticleTablePdfHelper::resolve_article_ids_without_hydrating($request),
            $this->userId()
        ));
    }

    /**
     * PDF de ofertas (media página A4 por artículo) según plantilla `article_pdfs` del usuario autenticado.
     *
     * @param int    $article_pdf_id ID de la plantilla.
     * @param string $ids            IDs de artículos separados por guión.
     * @return void
     */
    function articleOfferSheetPdf($article_pdf_id, $ids)
    {
        $layout = ArticlePdfLayout::where('user_id', $this->userId())
            ->where('id', $article_pdf_id)
            ->firstOrFail();

        new ArticleOfferSheetPdf($layout, $ids);
    }

    function pdfPersonalizado() {
        if ($this->user()->article_pdf_personalizado) {
            if ($this->user()->article_pdf_personalizado == 'truvari') {
                new TruvariArticleListPdf($this->user());
            }
        }
    }

    function resetStock(Request $request) {
        foreach ($request->articles_id as $article_id) {

            $helper = new ResetStockHelper();
            $helper->reset_stock($article_id);

        }

        return response(null, 200);
    }

    /**
     * Edición de stock por sucursal del Listado (y del asistente IA, que llega acá con un Request
     * armado y la persona en el user resolver).
     *
     * Misión stock-sucursal-desde-listado (14/10/2026): si alguna sucursal que el usuario cambió
     * tiene hoy en la base un stock distinto del que él tenía en pantalla (`pivot.amount_original`),
     * contesta 409 con el motivo, los conflictos y el artículo actualizado, SIN aplicar ningún
     * renglón. Sin `errors` en la respuesta: así la SPA muestra el `message` tal cual.
     */
    function update_addresses_stock(Request $request) {

        $helper = new UpdateAddressesStockHelper($request->article_id, $request->addresses, $request->user());

        $conflictos = $helper->conflictos();

        if (count($conflictos) > 0) {

            return response()->json([
                'message'    => UpdateAddressesStockHelper::mensaje_de_conflictos($conflictos),
                'conflictos' => $conflictos,
                'model'      => $this->fullModel('Article', $request->article_id),
            ], 409);
        }

        $helper->update_addresses();
        $helper->set_stock_min_max();

        return response()->json(['model' => $this->fullModel('Article', $request->article_id)], 200);

    }

    function update_variants_stock(Request $request) {

        $helper = new UpdateVariantsStockHelper($request->article_id, $request->variants_to_update);
        $helper->update_variants();

        return response()->json(['model' => $this->fullModel('Article', $request->article_id)], 200);

    }

    function articles_por_defecto() {
        // where('default_in_vender', '>', 0) y no whereNotNull: la columna es un INT que
        // arranca en 0 (no en NULL) para los articulos que nunca se marcaron, asi que
        // whereNotNull traia el catalogo entero en vez de solo los marcados. Mismo criterio
        // que ultimos_actualizados() unas lineas mas abajo, que ya lo hacia bien.
        $models = Article::where('user_id', $this->userId())
                            ->where('status', 'active')
                            ->where('default_in_vender', '>', 0)
                            ->orderBy('default_in_vender', 'DESC')
                            ->withAll()
                            ->get();

        return response()->json(['models' => $models], 200);
    }

    function ultimos_actualizados() {

        // Solo articulos activos, mismo criterio que index(), articles_por_defecto() y los tres
        // buscadores de SearchController: un articulo que ningun buscador encuentra tampoco se
        // lista. Los inactivos son los "fantasma" que crean SaleProviderOrderHelper y
        // ProviderOrderArticleImport, y que NewProviderOrderHelper::check_article_status() activa
        // cuando la orden de compra actualiza stock.
        $articulos_por_defecto = Article::where('user_id', $this->userId())
                                        ->orderBy('id', 'DESC')
                                        ->where('default_in_vender', 1)
                                        ->where('status', 'active')
                                        ->withAll()
                                        ->get();

        $models = Article::where('user_id', $this->userId())
                            ->orderBy('id', 'DESC')
                            ->where('status', 'active')
                            ->where(function($q) {
                                $q->where('es_insumo', 0)
                                    ->orWhereNull('es_insumo');
                            })
                            // ->orderBy('updated_at', 'DESC')
                            ->withAll()
                            ->take(50)
                            ->get();


        $results = $articulos_por_defecto->merge($models->reverse());
        // $results = $articulos_por_defecto->merge(array_reverse($models));

        // Invertimos el orden usando Collection::reverse() y reindexamos con values()
        $models_invertidos = $models->reverse()->values();

        return response()->json(['models' => $results], 200);
    }

    function ventas_con_acopio($article_id) {
        $article = Article::findOrFail($article_id);

        $sales = $article->sales()
                ->withPivot('delivered_amount')
                ->wherePivotNotNull('delivered_amount')
                ->where('en_acopio', true)
                ->withAll()
                ->get();

        return response()->json(['sales'    => $sales], 200);
    }

    /**
     * Desglose del calculo del precio final del articulo, para el boton "?" del modal.
     *
     * El articulo se resuelve SIEMPRE acotado a la cuenta (userId()), no con un find() suelto, por
     * dos motivos que aparecieron juntos en el hallazgo
     * 20260805-final-price-description-500-si-no-existe-el-articulo:
     *
     *   1. Con un id inexistente, find() devuelve null y setFinalPrice() reventaba con 500. Un id
     *      que no existe es un 404, no un error del servidor.
     *   2. Sin el filtro por cuenta, un id de OTRO cliente devolvia su desglose de precios: costo
     *      real, margenes y precio final. Es una fuga de datos entre las ~40 cuentas del sistema, y
     *      el 404 de arriba es justamente lo que la cierra sin decir si el id existe o no.
     *
     * @param int $id Id del articulo.
     * @return \Illuminate\Http\JsonResponse
     */
    function get_final_price_description($id) {
        $article = Article::where('id', $id)
                        ->where('user_id', $this->userId())
                        ->first();

        if (is_null($article)) {
            return response()->json(['message' => 'No se encontro el articulo'], 404);
        }

        $detalle = ArticleHelper::setFinalPrice($article, null, null, null, true, null, true);

        // Un articulo sin costo NI precio hace que setFinalPrice() corte antes de armar nada y
        // devuelva el MODELO en vez de un array. Se normaliza aca, en el borde: el modal ahora abre
        // al instante, asi que sin esto el usuario ve girar el spinner y despues un cuadro vacio.
        if (!is_array($detalle)) {
            $detalle = DesglosePrecioHelper::sin_calculo();
        }

        // `description` se DERIVA de `detalle`: una sola emision, dos vistas de lo mismo. Sigue
        // siendo array de strings a proposito, para que un bundle viejo de la PWA -que pinta cada
        // renglon tal cual- no reciba objetos y muestre '[object Object]'.
        return response()->json([
            'description'    => DesglosePrecioHelper::solo_textos($detalle),
            'detalle'        => $detalle,
        ], 200);
    }

    /**
     * Prompt 357/01 — desglose del calculo del precio de UNA lista de precio, para el boton "?" de
     * cada tarjeta de lista en el modal del articulo. Devuelve la cadena completa: el costo real y
     * el precio final unico que ya devolvia get_final_price_description(), mas el tramo propio de
     * esa lista al final.
     *
     * El $guardar_cambios en true es deliberado, igual que en el endpoint de al lado: pedir la
     * explicacion recalcula y guarda. Ponerlo en false daria la ilusion de una simulacion sin
     * efectos que igual escribiria, porque aplicar_precios_segun_listas_de_precios() toca los
     * pivots con syncWithoutDetaching()/updateExistingPivot() sin mirar esa bandera (esta advertido
     * en el docblock de setFinalPrice).
     */
    function get_price_type_description($id, $price_type_id) {
        // Mismo filtro por cuenta que el metodo hermano de arriba: este endpoint tenia el guard del
        // 404 pero tampoco acotaba por userId(), asi que devolvia el desglose de precios de un
        // articulo de otro cliente. Los dos endpoints del boton "?" quedan con el mismo criterio.
        $article = Article::where('id', $id)
                        ->where('user_id', $this->userId())
                        ->first();

        if (is_null($article)) {
            return response()->json(['message' => 'No se encontro el articulo'], 404);
        }

        // `moneda_id` (opcional): en una cuenta con `ventas_en_dolares` cada lista tiene un precio por
        // moneda, y el "?" de cada bloque pide el de la suya. Sin el parametro -o en una cuenta sin
        // dolares- el endpoint contesta exactamente lo de siempre, asi que un front viejo no nota nada.
        $moneda_id = request()->query('moneda_id');
        $moneda_id = is_numeric($moneda_id) ? (int) $moneda_id : null;

        $detalle = ArticleHelper::setFinalPrice($article, null, null, null, true, null, true, $price_type_id, $moneda_id);

        // Mismo guard que el endpoint hermano de arriba, por el mismo motivo.
        if (!is_array($detalle)) {
            $detalle = DesglosePrecioHelper::sin_calculo();
        }

        // Mismo criterio que el endpoint hermano de arriba: `description` se DERIVA de `detalle`
        // (una sola emision, dos vistas) y se mantiene como array de strings para no romperle el
        // desglose a una PWA que todavia no actualizo su bundle.
        return response()->json([
            'description'    => DesglosePrecioHelper::solo_textos($detalle),
            'detalle'        => $detalle,
        ], 200);
    }

    /**
     * Prompt 308: cambio MANUAL de proveedor de un artículo desde el listado, con dos flags
     * independientes (ver modal del prompt 309):
     *   - eliminar_descuentos_proveedor_anterior (default true)
     *   - crear_descuentos_proveedor_nuevo (default true)
     * La lógica de negocio (qué descuentos borrar/crear, recálculo de costo_real) vive en
     * ArticleProviderDiscountHelper::change_provider(), no acá.
     *
     * @param \Illuminate\Http\Request $request Espera: id (artículo), provider_id (nuevo
     *                                          proveedor), y los dos flags opcionales.
     * @return \Illuminate\Http\JsonResponse
     */
    function change_provider(Request $request) {

        $model = Article::find($request->id);

        // Los dos flags son independientes y ambos activados por defecto (ver prompt 308/309):
        // si no vienen en el request, se asume que el usuario quiere el comportamiento
        // "reemplazar" completo (barrer lo viejo + crear lo nuevo).
        $eliminar_descuentos_proveedor_anterior = $request->has('eliminar_descuentos_proveedor_anterior')
            ? filter_var($request->eliminar_descuentos_proveedor_anterior, FILTER_VALIDATE_BOOLEAN)
            : true;

        $crear_descuentos_proveedor_nuevo = $request->has('crear_descuentos_proveedor_nuevo')
            ? filter_var($request->crear_descuentos_proveedor_nuevo, FILTER_VALIDATE_BOOLEAN)
            : true;

        $model = ArticleProviderDiscountHelper::change_provider(
            $model,
            $request->provider_id,
            $eliminar_descuentos_proveedor_anterior,
            $crear_descuentos_proveedor_nuevo
        );

        $this->attach_provider($model);

        return response()->json(['model' => $this->fullModel('Article', $model->id)], 200);
    }

    /**
     * Prompt 308 (tarea 4): datos para pre-llenar el modal de cambio de proveedor (prompt 309) —
     * qué descuentos tagueados tiene HOY el proveedor anterior del artículo (candidatos a
     * borrarse) y qué bonificaciones estándar (`provider_discounts`) tiene el proveedor destino
     * (candidatas a crearse). Consulta pura, no modifica nada.
     *
     * @param int $id          Id del artículo.
     * @param int $provider_id Id del proveedor DESTINO (todavía no aplicado al artículo).
     * @return \Illuminate\Http\JsonResponse
     */
    function change_provider_preview($id, $provider_id) {

        $article = Article::find($id);

        $preview = ArticleProviderDiscountHelper::get_change_provider_preview($article, $provider_id);

        return response()->json($preview, 200);
    }
}
