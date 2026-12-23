<?php

namespace App\Http\Controllers;

use App\Exceptions\SaleWhatsappSendException;
use App\Exports\SalesBreakdownExport;
use App\Exports\SalesFullExport;
use App\Http\Controllers\AfipWsController;
use App\Http\Controllers\CommonLaravel\SearchController;
use App\Http\Controllers\CommissionController;
use App\Http\Controllers\CurrentAcountController;
use App\Http\Controllers\Helpers\Afip\MakeAfipTicket;
use App\Http\Controllers\Helpers\PruebaHitosHelper;
use App\Http\Controllers\Helpers\ArticleHelper;
use App\Http\Controllers\Helpers\CajaHelper;
use App\Http\Controllers\Helpers\ComercioCityMailHelper;
use App\Http\Controllers\Helpers\CurrentAcountDeleteSaleHelper;
use App\Http\Controllers\Helpers\LimiteCreditoHelper;
use App\Http\Controllers\Helpers\PaymentMethodHelper;
use App\Http\Controllers\Helpers\PriceTypeHelper;
use App\Http\Controllers\Helpers\SaleChartHelper;
use App\Http\Controllers\Helpers\SaleHelper;
use App\Http\Controllers\Helpers\SaleModificationsHelper;
use App\Http\Controllers\Helpers\SaleProviderOrderHelper;
use App\Http\Controllers\Helpers\UserHelper;
use App\Http\Controllers\Helpers\puntos\PuntosAcumulacionHelper;
use App\Http\Controllers\Helpers\puntos\PuntosCanjeHelper;
use App\Http\Controllers\Helpers\comisiones\ventasTerminadas\VentaTerminadaComisionesHelper;
use App\Http\Controllers\Helpers\sale\AcopioHelper;
use App\Http\Controllers\Helpers\sale\CambioDeCuentaDeVentaHelper;
use App\Http\Controllers\Helpers\sale\SalePdfFileNameHelper;
use App\Http\Controllers\Helpers\sale\SaleRepricingHelper;
use App\Http\Controllers\Helpers\sale\DescuentosEnPreciosEsquemaHelper;
use App\Http\Controllers\Helpers\sale\ForzarTotalEsquemaHelper;
use App\Http\Controllers\Helpers\sale\GuardadaOfflineEsquemaHelper;
use App\Http\Controllers\Helpers\remitos\DeliveryNoteSaleGuardHelper;
use App\Http\Controllers\Helpers\sale\IvaEnArticulosSinIvaEsquemaHelper;
use App\Http\Controllers\Helpers\sale\OfflineUuidEsquemaHelper;
use App\Http\Controllers\Helpers\sale\VentaOfflineHelper;
use App\Http\Controllers\Helpers\sale\UpdateHelper;
use App\Http\Controllers\Helpers\sale\SaleArticlesEagerLoadHelper;
use App\Http\Controllers\Helpers\caja\DeleteCajaCompensacionHelper;
use App\Http\Controllers\Helpers\currentAcount\CuentaCorrienteLock;
use App\Http\Controllers\Helpers\sale\DeleteSaleHelper;
use App\Http\Controllers\Helpers\sale\SaleCajaReversionHelper;
use App\Http\Controllers\Helpers\sale\ListadoVentasHelper;
use App\Http\Controllers\Helpers\Devoluciones\DevolucionExcedidaException;
use App\Http\Controllers\Helpers\Devoluciones\ValidarDevolucionHelper;
use App\Http\Controllers\Helpers\sale\ConsolidarFacturacionHelper;
use App\Http\Controllers\Helpers\sale\CotizacionDeVentaHelper;
use App\Http\Controllers\Helpers\sale\SaleTicketComanderaHelper;
use App\Http\Controllers\Helpers\sale\SaleTicketRasterHelper;
use App\Http\Controllers\Helpers\sale\VentasSinCobrarHelper;
use App\Jobs\SendSaleWhatsappJob;
use App\Services\SaleWhatsappSenderService;
use App\Http\Controllers\Pdf\Afip\AfipPdfHelper;
use App\Http\Controllers\Pdf\EtiquetaEnvioPdf;
use App\Http\Controllers\Pdf\NewSalePdf;
use App\Http\Controllers\Pdf\SaleAfipTicketPdf;
use App\Http\Controllers\Pdf\SaleDeliveredArticlesPdf;
use App\Http\Controllers\Pdf\SaleLayoutPdf;
use App\Http\Controllers\Pdf\SalePdf;
use App\Http\Controllers\Pdf\SaleTicketPdf;
use App\Http\Controllers\Pdf\SaleTicketRaw;
use App\Http\Controllers\SellerCommissionController;
use App\Models\AfipTicket;
use App\Models\Client;
use App\Models\SaleDeliveryInfo;
use App\Models\SaleSenderInfo;
use App\Models\CurrentAcount;
use App\Models\Sale;
use App\Models\SaleModification;
use App\Models\User;
use App\Models\WhatsappBotConfig;
use Carbon\Carbon;
use App\Services\DemoEventoEmitter;
use Exception;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Maatwebsite\Excel\Facades\Excel;

class SaleController extends Controller
{


    public function index(Request $request, $modulo, $from_date = null, $until_date = null) {
        /*
         * La query base (usuario + modulo + fecha) se arma SIN `orderBy` ni `withAll`: el modo
         * paginado de mas abajo necesita correr agregados (COUNT/SUM/GROUP BY) sobre este mismo
         * builder, y un ORDER BY sobre una columna sin agrupar revienta en MySQL con
         * ONLY_FULL_GROUP_BY. El orden y el eager load se agregan en cada camino, al final.
         */
        $models = Sale::where('user_id', $this->userId());
                        /** Excluye ventas contenedoras de facturación del listado general de ventas. */
                        // ->soloVentasReales()

        if ($modulo == 'por_entregar') {

            /*
             * Pendientes de entrega, incluidas las de pedido web (flags en 0) y las atrasadas. El criterio
             * vive en ListadoVentasHelper (ticket #216); la SPA filtra igual que siempre.
             */
            $models = ListadoVentasHelper::aplicar_listado_por_entregar($models);

        } else if ($modulo == 'por_estado') {
            
            $models = $models->whereNotNull('sale_status_id')
                                ->where('sale_status_id', '!=', 0);
                                
        } else if ($modulo == 'ventas') {

            /*
             * Terminadas y sin estado de venta. El criterio vive en Sale::scopeDelModuloVentas() y
             * NO se copia aca: lo consumen tambien los dos Excel de la pantalla en su rama SIN
             * filtro de columnas (la rama filtrada espeja a /api/search/sale y a proposito no lo
             * usa, ver resolve_sales_for_export) y las rutas GET viejas excel_export /
             * excel_breakdown_export. Si el listado y esos Excel no se mueven juntos, el Excel suma
             * ventas que la pantalla no muestra (5/10/2026, ver el docblock del scope).
             */
            $models = $models->delModuloVentas();

            /*
             * 🔴 DIAS ANTERIORES (`sale.index.previus_days`), IMPUESTO POR EL SERVIDOR (mision
             * alcance-de-ventas-caminos-faltantes, 16/10/2026). Un empleado sin el permiso recibe
             * SIEMPRE las ventas de hoy, pida la fecha, el rango o la ausencia de fecha que pida.
             * Antes lo imponia solo la SPA (y a medias: escondia la tira de dias pero no el
             * calendario). Solo el modulo `ventas`: Deposito, Por entregar y Por estado tienen
             * permisos propios. Va ANTES del scope de fechas de mas abajo, que es el que consume
             * estos valores. Dueño y administrador no se acotan nunca.
             */
            list($from_date, $until_date) = ListadoVentasHelper::acotar_fechas($from_date, $until_date);
        }

        if (!is_null($from_date)) {

            /*
             * El criterio de fechado vive en Sale::scopeEnRangoDeFechas() y NO se copia aca: el
             * listado, los dos Excel, el grafico y Rendimiento tienen que moverse juntos o el
             * comercio ve el mismo mes con dos numeros distintos. Con la preferencia apagada este
             * scope devuelve las mismas filas que el whereDate que habia escrito aca, pero pidiendo
             * el dia como rango para poder usar el indice (ver el docblock del scope, 14/9/2026).
             */
            $models = $models->enRangoDeFechas($from_date, $until_date, $this->userId());

        }
        // else {

        //     // Si entra aca es porque se esta llamando desde DEPOSITO
        //     // Porque solo de esa seccion se puede llamar sin que sea from_date

        //     $models = $models->where(function($query) {
        //                             $query->where('to_check', 1)
        //                                   ->orWhere('checked', 1)
        //                                   ->orWhere('confirmed', 1);
        //                         })->where('terminada', 0);
            
        // }

        /*
         * 🔴 El modo paginado es OPT-IN por `per_page` en la query string, y la respuesta cambia de
         * forma (`models` pasa a ser un paginador y se suma `totales`). No se puede paginar por
         * defecto: `por_entregar`, `por_estado` y `deposito` de la SPA pegan a este mismo endpoint
         * con otro `modulo` y leen el LISTADO ENTERO del mismo store (`state.sale.models`); una
         * pagina les recortaria la pantalla sin ningun error. Solo la pantalla de Ventas manda
         * `per_page`. Sin el parametro, la respuesta es byte a byte la de siempre.
         */
        if (ListadoVentasHelper::pide_paginado($request)) {
            return response()->json(
                ListadoVentasHelper::respuesta_paginada($models, $request, $modulo, $this->userId()),
                200
            );
        }

        /*
         * 🔴 SIN `per_page` EL ALCANCE DEL EMPLEADO TAMBIEN LO IMPONE EL SERVIDOR, pero solo en el
         * modulo `ventas` (mision alcance-de-ventas-caminos-faltantes, 16/10/2026). Antes este camino
         * devolvia el dia entero con todas las filas e importes, sin mirar los permisos: un empleado
         * acotado ("solo sus ventas" / "solo su sucursal") las leia pegandole al endpoint sin
         * `per_page`. En el modo paginado el alcance se aplica adentro de
         * `ListadoVentasHelper::aplicar_filtros_de_pantalla()`; aca va la forma pelada. Deposito, Por
         * entregar y Por estado (otros `modulo`) pegan a este mismo camino y NO se acotan: tienen sus
         * propios permisos.
         */
        if ($modulo == 'ventas') {
            $models = ListadoVentasHelper::aplicar_alcance($models);
        }

        $models = $models->orderBy('created_at', 'DESC')
                        ->withAll();

        SaleArticlesEagerLoadHelper::apply_images_if_preferred($models, $this->userId());

        $models = $models->get();
        return response()->json(['models' => $models], 200);
    }

    /**
     * Ventas pendientes de entrega entre dos fechas (días completos, ambos inclusive).
     * Fechas inválidas o desde > hasta devuelven 422 con el texto para el usuario (nunca 500).
     *
     * @param  string  $from_depositos  Fecha `desde` (`YYYY-MM-DD`).
     * @param  string|null  $from_date  Fecha `hasta` (`YYYY-MM-DD`).
     * @return \Illuminate\Http\JsonResponse
     */
    public function por_entregar($from_depositos, $from_date = null) {
        $error = ListadoVentasHelper::validar_rango_de_entrega($from_depositos, $from_date);
        if (!is_null($error)) {
            return response()->json(['message' => $error], 422);
        }

        $models = Sale::where('user_id', $this->userId())
                        ->orderBy('created_at', 'DESC')
                        ->withAll();

        SaleArticlesEagerLoadHelper::apply_images_if_preferred($models, $this->userId());

        $models = ListadoVentasHelper::aplicar_pendientes_de_entrega($models);
        $models = ListadoVentasHelper::aplicar_rango_de_entrega($models, $from_depositos, $from_date)
                        ->get();

        return response()->json(['models' => $models], 200);
    }

    function show($id) {
        if (request()->boolean('vinculos_consolidacion')) {
            $ventas_visibles = function ($query) {
                $query->where('sales.user_id', $this->userId());
                ListadoVentasHelper::aplicar_alcance($query);
                if (ListadoVentasHelper::solo_hoy_permitido()) {
                    $query->whereDate('sales.created_at', Carbon::today()->toDateString());
                }
            };

            $query = Sale::whereKey($id)->withAll();
            $ventas_visibles($query);
            SaleArticlesEagerLoadHelper::apply_images_if_preferred($query, $this->userId());
            $venta = $query->firstOrFail();
            $datos_del_vinculo = function ($query) use ($ventas_visibles) {
                $ventas_visibles($query);
                $query->select('sales.id', 'sales.num', 'sales.consolidacion_facturacion_id');
            };

            $vinculos = [];
            if ($venta->is_consolidacion_facturacion) {
                $venta->load(['ventas_consolidadas' => $datos_del_vinculo]);
                $vinculos['ventas_de_origen'] = $venta->ventas_consolidadas;
                $venta->unsetRelation('ventas_consolidadas');
            } elseif ($venta->consolidacion_facturacion_id) {
                $venta->load(['consolidacion_facturacion' => $datos_del_vinculo]);
                if ($venta->consolidacion_facturacion) {
                    $venta->consolidacion_facturacion->load(['afip_tickets' => function ($query) {
                        $query->select('id', 'sale_id', 'cbte_numero')->whereNotNull('cae')->where('cae', '<>', '');
                    }]);
                }
                $vinculos['consolidada'] = $venta->consolidacion_facturacion;
                $venta->unsetRelation('consolidacion_facturacion');
            }

            $venta->vinculos_consolidacion = $vinculos;
            return response()->json(['model' => $venta], 200);
        }

        return response()->json(['model' => $this->fullModel('Sale', $id)], 200);
    }

    /**
     * Guarda anti-duplicados: aborta la venta si hace 5 segundos o menos entro una identica.
     *
     * El select() explicito es parte del arreglo de performance del 1/9/2026, no cosmetico: de la
     * fila solo se leen num, total y created_at (las tres, para el Log de abajo). created_at se sigue
     * casteando a Carbon -- Eloquent castea CREATED_AT/UPDATED_AT via getDates() sobre el atributo
     * presente en el modelo, no sobre la lista del SELECT.
     *
     * El indice sales_user_id_created_at_idx (migracion 2026_09_01_180000) es lo que hace que esta
     * guarda FUNCIONE, no solo que sea rapida: medida en lamartina2 el 1/9/2026 tardaba 13 segundos
     * con una ventana de 5, o sea que terminaba de mirar cuando la venta anterior ya habia quedado
     * fuera de su propia ventana. Ese era el motivo de las ventas duplicadas.
     */
    function venta_ya_cread($request, $created_at = null) {
        /*
         * 🔴 EL ANCLA DE LA VENTANA ES EL `created_at` QUE SE VA A GUARDAR, NO `now()`. NO LO
         * "SIMPLIFIQUES" DE VUELTA (misión fecha-creacion-editable, 22/9/2026).
         *
         * Desde que el usuario elige la fecha de creación de la venta, `created_at` dejó de ser el
         * reloj del servidor, y la condición vieja (`>= now()-5s`, abierta por arriba) deja de
         * significar lo que dice en los dos extremos:
         *
         *  - con una fecha PASADA no encuentra nunca nada, y el doble clic vuelve a crear DOS
         *    ventas: stock descontado dos veces, dos movimientos de caja y dos comisiones. Es
         *    exactamente lo que la migración 2026_09_01_180000 avisa en mayúsculas;
         *  - con una fecha FUTURA el `>=` abierto da verdadero para CUALQUIER venta futura del
         *    mismo cliente/empleado/total, así que la guarda empieza a rechazar ventas legítimas
         *    devolviendo 200 con el cuerpo vacío: el vendedor cree que guardó y no guardó.
         *
         * Por eso la ventana de 5 segundos se centra en el instante que se va a insertar y se
         * cierra de los dos lados. Dos ventas de un doble clic llevan la MISMA fecha elegida y
         * horas a milisegundos de distancia, así que siguen cayendo adentro igual que antes.
         *
         * El rango sobre `created_at` se conserva a propósito: es lo que hace que se siga usando
         * el índice `sales_user_id_created_at_idx`, que era la otra razón por la que esta
         * condición estaba escrita así (sin él la guarda tardaba 13 segundos y no servía).
         *
         * El parámetro es opcional y cae a `now()` para los llamadores que no resuelven la fecha
         * (hoy, los tests que ejercitan la guarda sola).
         */
        if (is_null($created_at)) {
            $created_at = Carbon::now();
        }

        $sale_ya_creada = Sale::select('num', 'total', 'created_at')
                                ->where('user_id', $this->userId())
                                ->where('client_id', $request->client_id)
                                ->where('employee_id', SaleHelper::getEmployeeId($request))
                                ->where('total', $request->total)
                                ->where('created_at', '>=', $created_at->copy()->subSeconds(5))
                                ->where('created_at', '<=', $created_at->copy()->addSeconds(5))
                                ->orderBy('created_at', 'DESC')
                                ->first();
        if (!is_null($sale_ya_creada)) {
            Log::info('Casi se vuelve a crear venta N° '.$sale_ya_creada->num.'. Total: '.$sale_ya_creada->total.'. Hora: '.$sale_ya_creada->created_at->format('H:i:s'));
            return true;
        }
        return false;
    }

    public function store(Request $request) {

        $error_fecha = SaleHelper::error_fecha_de_venta($request);
        if ($error_fecha !== null) {
            return response()->json($error_fecha, 422);
        }

        /*
         * Moneda y cotización (misión corregir-ventas-en-dolares, 30/9/2026).
         *
         * 1. La moneda se normaliza UNA vez y sobre el request, antes de cualquier validación:
         *    ausente, null o 0 son pesos. Antes solo el null caía a pesos al crear la venta, y el 0
         *    se guardaba como moneda 0 (que `getCost()` no convierte) mientras que
         *    `LimiteCreditoHelper` —que lee `$request->moneda_id` y no la venta— buscaba la cuenta
         *    de crédito de una "moneda 0" inexistente y se salteaba el tope. Normalizando el
         *    request, el tope, el 422 de más abajo y el `Sale::create()` hablan de la misma moneda.
         *
         * 2. El 422 de la cotización: una venta EN DÓLARES que llega sin `valor_dolar` válido
         *    (ausente, no numérico o <= 0) se rechaza ACÁ y no dentro de `getCost()`, donde era un
         *    "Division by zero" (HTTP 500). Una venta en pesos con un artículo en dólares y sin
         *    cotización NO se rechaza: `getCost()` cuenta con el dólar del dueño (antes guardaba el
         *    costo en cero sin avisar). Mismo criterio que los 422 de más abajo: la SPA es guarda
         *    de UX y la autoridad es este rechazo, porque un POST directo, el asistente de IA o una
         *    PWA con datos viejos llegan igual hasta acá. No mira la base, va antes del candado y
         *    de la transacción: un rechazo no toca nada ni consume número de venta. La regla
         *    completa (qué es "necesita cotización") vive en CotizacionDeVentaHelper.
         */
        $request->merge(['moneda_id' => CotizacionDeVentaHelper::normalizar_moneda_id($request->moneda_id)]);

        $error_cotizacion = CotizacionDeVentaHelper::validar_venta_nueva($request);

        if (!is_null($error_cotizacion)) {

            Log::info('store sale: rechazada sin cotizacion del dolar (user_id '.$this->userId().', moneda_id '.$request->moneda_id.', valor_dolar '.var_export($request->valor_dolar, true).').');

            return response()->json($error_cotizacion, 422);
        }

        /**
         * Límite de crédito del cliente (misión 160). La validación de la SPA es guarda de UX; la
         * autoridad es este 422, porque un POST directo a /sale llega igual hasta acá. Es el mismo
         * criterio que ya aplica makeAfipTicket() con el tope del importe personalizado.
         *
         * Va ANTES de DB::beginTransaction() a propósito: no escribe nada, no consume número de
         * venta y no deja transacción abierta que después haya que cerrar en el camino del rechazo.
         * Mismo razonamiento que allá ("se valida ANTES de instanciar MakeAfipTicket, así que un
         * rechazo no toca ARCA"): un rechazo acá no toca la base.
         */
        $error_limite_credito = LimiteCreditoHelper::validar_venta_nueva($request);

        if (!is_null($error_limite_credito)) {

            return response()->json($error_limite_credito, 422);
        }

        /**
         * Canje de puntos (misión del 22/8/2026). Mismo lugar y mismo criterio que el límite de
         * crédito: la validación de VENDER es guarda de UX, la autoridad es este 422 porque un
         * POST directo a /sale llega igual hasta acá. Va ANTES de DB::beginTransaction() para
         * que un rechazo no toque la base ni consuma número de venta.
         *
         * Sin `puntos_canjeados` en el request sale en la primera línea, sin una sola query.
         */
        $error_canje_puntos = PuntosCanjeHelper::validar_venta_nueva($request);

        if (!is_null($error_canje_puntos)) {

            return response()->json($error_canje_puntos, 422);
        }

        /*
         * Lista de precios obligatoria (misión vender-lista-obligatoria, 17/9/2026). Tercer 422
         * temprano del método, con el mismo criterio que los dos de arriba: la SPA es guarda de UX
         * y la autoridad es este rechazo, porque un POST directo, una PWA con el bundle viejo o una
         * venta offline encolada llegan igual hasta acá. Va ANTES del candado y de la transacción:
         * un rechazo no toca la base ni consume número de venta.
         *
         * Se RECHAZA en vez de completar con una lista por defecto, y el porqué está en el docblock
         * de PriceTypeHelper: attachArticle() persiste el `price_vender` que mandó el front, así
         * que el back no tiene forma de volver a preciar los renglones con la lista que elegiría.
         * Lo único que se completa es la lista del cliente —lo que el front hubiera usado para
         * preciar, y lo que este método ya hacía después del create—, y por eso el cliente se
         * carga acá, antes de decidir.
         *
         * `withTrashed()` para leer al cliente igual que `Sale::client()`: el rescate anterior
         * pasaba por esa relación y copiaba la lista aunque el cliente estuviera borrado.
         */
        $client_de_la_venta = $request->client_id ? Client::withTrashed()->find($request->client_id) : null;

        // Las preferencias de Vender y las listas pertenecen al mismo dueño.
        $owner = $this->user();
        $price_type_id = PriceTypeHelper::resolver_price_type_id_para_guardar($request->price_type_id, $client_de_la_venta, $owner);

        if (is_null($price_type_id) && PriceTypeHelper::requiere_lista_de_precios($owner)) {

            Log::info('store sale: rechazada sin lista de precios (user_id '.$this->userId().', client_id '.$request->client_id.').');

            return response()->json([
                'message'               => PriceTypeHelper::mensaje_sin_lista(),
                'sin_lista_de_precios'  => true,
            ], 422);
        }

        /*
         * Método de pago obligatorio en la venta de contado (tanda 2 de la misma misión,
         * 18/9/2026). Cuarto 422 temprano, con el mismo criterio que los tres de arriba: la SPA es
         * guarda de UX (`chequeos/payment_methods.js`, que estuvo apagado del 4/3/2026 a la tanda
         * 1) y la autoridad es este rechazo. Hasta hoy una venta de contado con el select en
         * "Seleccione método de pago" (valor 0) se guardaba "cobrada" sin método y sin movimiento
         * de caja, sin error en ningún lado. La regla entera —qué es de contado, qué es un método
         * válido, y por qué un request que no habla del cobro no se rechaza— vive en el docblock
         * de PaymentMethodHelper.
         */
        // La preferencia es del comercio, también cuando vende un empleado.
        $account_as_payment = (bool) optional($owner)->cuenta_corriente_como_medio_de_pago;
        $error_metodo_de_pago = PaymentMethodHelper::validar_venta_nueva($request, $account_as_payment);

        if (!is_null($error_metodo_de_pago)) {

            Log::info('store sale: rechazada por metodo de pago (user_id '.$this->userId().', client_id '.$request->client_id.').');

            return response()->json($error_metodo_de_pago, 422);
        }

        /*
         * 🔴 Identificador de la venta para la idempotencia (misión ingreso-sin-internet,
         * 23/10/2026). Lo manda la SPA en el POST online de VENDER y en la subida de una venta
         * guardada en el equipo. Si viene válido y la columna ya está migrada, más abajo —adentro del
         * candado y de la transacción— se busca primero una venta con este uuid y, si la hay, se
         * devuelve esa en vez de crear otra. Null (no vino, no sirve, o la columna todavía no está)
         * = el camino de siempre, sin una sola diferencia. Se resuelve acá, antes del candado,
         * porque mirar si la columna existe es una consulta al esquema que no tiene por qué hacer
         * esperar a la otra caja. Toda la regla: `VentaOfflineHelper`.
         */
        $offline_uuid = VentaOfflineHelper::offline_uuid_utilizable($request->input('offline_uuid'));

        /*
         * 🔴 Venta cobrada con el QR de Mercado Pago (misión cobro-qr-mercado-pago, 26/10/2026).
         * Campo OPCIONAL: el SPA lo manda recién cuando vio el cobro `pagado`. Quinto 422
         * temprano, con el mismo criterio que los de arriba: antes del candado y de la
         * transacción, así un rechazo no toca la base ni consume número de venta. Exige que el
         * cobro sea del comercio, esté pagado y no lo haya usado otra venta, y que la venta sea de
         * contado (sin cuenta corriente), sin reparto, con el método de pago del cobro, en pesos y
         * por el mismo total. Sin el campo (SPA vieja, ventas offline viejas, cualquier otro cobro)
         * no corre ni una query.
         *
         * Va DESPUÉS de resolver el `offline_uuid` a propósito: un reintento de una venta que ya
         * se guardó con este cobro (mismo uuid) no es "cobro ya usado", y se deja pasar para que
         * la guarda de idempotencia de adentro devuelva esa venta sin revincular nada. Nombre
         * completo de la clase, mismo motivo que `SucursalVigenteHelper` más abajo: no tocar los
         * `use` de este controller, que otras misiones editan en paralelo. Toda la regla:
         * `MercadoPagoQrService::validar_cobro_para_venta()`.
         */
        $mercado_pago_qr_cobro_id = is_numeric($request->input('mercado_pago_qr_cobro_id')) ? (int) $request->input('mercado_pago_qr_cobro_id') : 0;

        if ($mercado_pago_qr_cobro_id > 0) {

            $error_cobro_qr = (new \App\Services\MercadoPago\MercadoPagoQrService())->validar_cobro_para_venta(
                $this->userId(),
                $mercado_pago_qr_cobro_id,
                $request,
                $offline_uuid
            );

            if (!is_null($error_cobro_qr)) {

                Log::info('store sale: rechazada por el cobro con QR '.$mercado_pago_qr_cobro_id.' (user_id '.$this->userId().'): '.$error_cobro_qr['message']);

                return response()->json($error_cobro_qr, 422);
            }
        }

        /*
         * 🔴 Candado por comercio mientras se crea la venta (auditoría de stock, 5/9/2026).
         *
         * venta_ya_cread() mira si hay una venta igual de los últimos 5 segundos, pero dos requests
         * simultáneos (doble clic en "Guardar", un reintento del cliente HTTP) pasaban los dos el
         * chequeo antes de que ninguno insertara: en Panchito quedaron dos ventas con el MISMO
         * número (86143) creadas en el mismo segundo, y con ellas el stock descontado dos veces.
         * El candado nombrado de MySQL serializa la creación por comercio: el segundo request
         * espera al primero y recién entonces pregunta si la venta ya existe. Se libera en el
         * `finally`, pase lo que pase.
         *
         * Va ANTES de abrir la transacción, y no adentro: en REPEATABLE READ la primera lectura de
         * la transacción fija la foto de la base, y si el candado se tomara después de esa lectura,
         * el segundo request esperaría al primero pero seguiría viendo la foto de antes de que la
         * venta existiera (la duplicaría igual). Tomado acá, el BEGIN y todas sus lecturas ocurren
         * después del commit del otro.
         */
        $candado = 'crear_venta_'.$this->userId();

        $lock = DB::select('SELECT GET_LOCK(?, 10) AS tomado', [$candado]);

        if (empty($lock) || (int) $lock[0]->tomado !== 1) {
            // Sin candado se sigue igual (una venta no se puede frenar por esto), pero queda dicho.
            Log::warning('store sale: no se pudo tomar el candado '.$candado.' en 10 segundos; la venta se crea sin serializar.');
        }

        DB::beginTransaction();

        try {

            /*
             * 🔴 Candado de la cuenta corriente del cliente, como PRIMERA sentencia de la transacción
             * (misión cuenta-corriente-carrera-y-velocidad, 23/9/2026). Una venta nueva entra a la
             * cuenta corriente del cliente, y en Fenix una venta creada mientras otra PC guardaba la
             * edición de otra venta del mismo cliente dejó la cadena de saldos corta (Bertolissi,
             * venta 54088). Ver CuentaCorrienteLock. Sin cliente no bloquea nada.
             */
            CuentaCorrienteLock::bloquear('client', $request->client_id);

            Log::info($this->user(false)->name.' va a crear venta');

            /*
             * La fecha de creación que eligió el usuario (misión fecha-creacion-editable,
             * 22/9/2026), resuelta UNA SOLA VEZ y antes de la guarda anti-duplicados: el mismo
             * instante que se usa para centrar la ventana de 5 segundos es el que se inserta más
             * abajo. Resolverlo dos veces haría que la ventana y la fila difieran en los
             * milisegundos que tarde el medio, y con eso la guarda dejaría de significar lo que
             * dice. Sin la clave en el request, esto es `Carbon::now()`: el comportamiento de
             * siempre. Ver `SaleHelper::resolver_created_at()`.
             */
            /*
             * En la SUBIDA de una venta guardada en el equipo (misión ingreso-sin-internet,
             * 23/10/2026) la hora sale del instante en que se guardó ahí (`capturada_at`), no del
             * momento en que volvió la red. Null = no es esa subida o la captura no sirve, y se
             * sigue con lo de siempre. Ver `SaleHelper::resolver_created_at_de_venta_offline()`.
             */
            $created_at = SaleHelper::resolver_created_at_de_venta_offline($request->created_at, $request);

            if (is_null($created_at)) {
                $created_at = SaleHelper::resolver_created_at($request->created_at);
            }

            /*
             * 🔴 Idempotencia por `offline_uuid` (misión ingreso-sin-internet, 23/10/2026). Va
             * ACÁ, adentro del candado y de la transacción, por el mismo motivo que la guarda de 5
             * segundos de abajo: el candado serializa los dos requests y la foto de la transacción
             * ya ve la venta que commiteó el primero. Si ya hay una venta de este comercio con el
             * uuid (borradas incluidas: una venta subida y borrada a mano no se recrea), se devuelve
             * ESA, con la misma forma y el mismo 201 que el alta de abajo: para la SPA es "la venta
             * quedó guardada", que es la verdad. Sin uuid utilizable, la búsqueda no corre.
             */
            $user_id = $this->userId();
            $venta_ya_subida = VentaOfflineHelper::buscar_venta_ya_subida($user_id, $offline_uuid);

            if (!is_null($venta_ya_subida)) {
                VentaOfflineHelper::log_venta_ya_subida($venta_ya_subida, $offline_uuid, 'busqueda previa');
                DB::rollBack();
                // `venta_ya_existia`: clave nueva y opcional para que la SPA sepa que no se creó una venta nueva (no se duplicó).
                return response()->json(['model' => $this->fullModel('Sale', $venta_ya_subida->id), 'venta_ya_existia' => true], 201);
            }

            // En un reintento de la misma venta no se valida ni se registra otra vez el cobro.
            $error_cobro_al_vender = \App\Http\Controllers\Helpers\sale\CobroAlVenderHelper::validar($request, $user_id);
            if ($error_cobro_al_vender !== null) {
                DB::rollBack();
                return response()->json($error_cobro_al_vender, 422);
            }

            /*
             * La guarda anti doble clic de 5 segundos se SALTEA solo en la subida de una venta
             * offline con uuid (`venta_offline` verdadero): ahí el uuid ya frenó los reintentos, y
             * esta guarda es la que descartaba la segunda de dos ventas iguales subidas seguidas
             * (venta perdida). En el POST online sigue corriendo aunque venga uuid: un doble clic
             * manda dos uuid distintos para la misma venta. Ver
             * `VentaOfflineHelper::saltear_guarda_de_cinco_segundos()`.
             */
            /*
             * Tampoco se aplica a una venta que trae un cobro QR de Mercado Pago TODAVÍA SIN VENTA
             * (misión cobro-qr-mercado-pago, 26/10/2026): dos ventas del mismo total en 5 segundos,
             * cada una con su propio cobro pagado, son dos clientes que pagaron lo mismo, no un
             * doble clic; descartar la segunda dejaría un pago sin venta. Se pregunta acá, adentro
             * del candado: en un doble clic de verdad con el MISMO cobro, el primer request ya lo
             * ató al commitear, este lo ve con venta y la guarda se comporta como siempre.
             */
            $saltear_guarda_por_cobro_qr = $mercado_pago_qr_cobro_id > 0
                && (new \App\Services\MercadoPago\MercadoPagoQrService())->cobro_todavia_sin_venta($this->userId(), $mercado_pago_qr_cobro_id);

            if (!VentaOfflineHelper::saltear_guarda_de_cinco_segundos($request, $offline_uuid)
                && !$saltear_guarda_por_cobro_qr
                && $this->venta_ya_cread($request, $created_at)) {
                Log::info('No se volvio a crear la venta');
                DB::rollBack();
                return response(null, 200);
            }

            /** Checkbox "Enviar correo" en vender: sin extensión no se persiste ni se encola mail. */
            $can_enviar_mail_a_clientes = UserHelper::hasExtencion('enviar_mail_a_clientes');

            /*
             * Remitos (misión remitos-entregas, a3a): ¿la venta se entrega por remitos? Sin el flag
             * `uses_delivery_notes` en el request esto no ejecuta ninguna consulta. Si es por remitos nace con
             * `discount_stock = 0` (el stock sale con cada remito) y se marca después de crearla; la clave
             * NO va en el array del create para no romper el INSERT en la ventana del deploy.
             */
            $por_remitos = DeliveryNoteSaleGuardHelper::es_venta_por_remitos($request);

            // La guarda de iva_en_articulos_sin_iva envuelve todo: saca la clave si la columna no está (ventana del deploy).
            // Y la de aplicar_descuentos_directo_a_items envuelve a esa: mismo motivo, otra columna (ver la clave, más abajo).
            // Y la de offline_uuid envuelve a todas: mismo motivo, otra columna (ver OfflineUuidEsquemaHelper).
            // Y la marca de guardada_offline va en la capa más externa: sólo la agrega si hay columnas y es una subida desde el equipo (ver GuardadaOfflineEsquemaHelper).
            $model = Sale::create(GuardadaOfflineEsquemaHelper::agregar_al_payload(OfflineUuidEsquemaHelper::quitar_si_no_hay_columna(DescuentosEnPreciosEsquemaHelper::quitar_flag_si_no_hay_columna(IvaEnArticulosSinIvaEsquemaHelper::quitar_si_no_hay_columna(ForzarTotalEsquemaHelper::agregar_al_payload([
                'num'                               => $this->num('sales'),
                /*
                 * El identificador de la venta para la idempotencia (misión ingreso-sin-internet,
                 * 23/10/2026): el que mandó la SPA, ya validado, o null (venta sin uuid, o columna
                 * todavía sin migrar: en ese caso la guarda de afuera saca la clave). El índice
                 * único `(user_id, offline_uuid)` es la última red contra dos altas con el mismo
                 * uuid; el catch de abajo reconoce ese rechazo.
                 */
                'offline_uuid'                      => $offline_uuid,
                /*
                 * La fecha de creación elegida por el usuario, ya resuelta arriba (día elegido +
                 * hora actual). `Sale` tiene `$guarded = []`, así que la clave entra sola. Nunca
                 * es null: sin la clave en el request el helper devuelve `Carbon::now()`, que es
                 * lo mismo que hubiera puesto Eloquent.
                 */
                'created_at'                        => $created_at,
                'client_id'                         => $request->client_id,
                'sale_type_id'                      => $request->sale_type_id,
                'observations'                      => $request->observations,
                'observations_ocultas'              => $request->observations_ocultas,
                /*
                 * Una sucursal borrada (la cookie de Vender la recuerda 3 años, o el empleado la
                 * tiene elegida) se reemplaza por una viva: así la venta y su movimiento de stock
                 * hablan de la misma sucursal (misión eliminar-sucursal-con-stock, D12). Nombre
                 * completo a propósito: no tocar los `use` de este controller, que otras misiones
                 * editan en paralelo.
                 */
                'address_id'                        => \App\Http\Controllers\Helpers\address\SucursalVigenteHelper::resolver($request->address_id, $this->userId(), $this->userId(false), 'SaleController@store'),
                'current_acount_payment_method_id'  => SaleHelper::getCurrentAcountPaymentMethodId($request),
                'afip_information_id'               => $request->afip_information_id,
                /*
                 * Default 1 si la clave no viaja (tanda 2 de la misión vender-lista-obligatoria,
                 * 18/9/2026, ítem A8), igual que `CreateSaleOrderHelper::createSale()`. La SPA lo
                 * manda siempre (arranca en 1), pero hasta hoy un request sin la clave insertaba
                 * null en una columna NOT NULL con default 1 y el alta moría con un 500 que no
                 * nombraba la causa —o, en una base sin modo estricto, dejaba la venta del cliente
                 * fuera de su cuenta corriente (`va_a_volver_a_la_cuenta_corriente()` lee este
                 * flag)—. La semántica que ya tenía la columna es "a la cuenta corriente salvo que
                 * alguien diga que no": el default la respeta.
                 */
                'save_current_acount'               => SaleHelper::get_save_current_acount_de_venta_nueva($request),
                'omitir_en_cuenta_corriente'        => $request->omitir_en_cuenta_corriente,
                // Ya resuelta y validada antes de la transacción: request → cliente → null (o 422).
                'price_type_id'                     => $price_type_id,
                // Mismo mecanismo que 'save_current_acount' arriba: columna NOT NULL con default,
                // y el DEFAULT de MySQL no aplica si la columna viaja con NULL explícito.
                'discounts_in_services'             => !is_null($request->discounts_in_services) ? $request->discounts_in_services : 1,
                'surchages_in_services'             => !is_null($request->surchages_in_services) ? $request->surchages_in_services : 1,
                'employee_id'                       => SaleHelper::getEmployeeId($request),
                'to_check'                          => !is_null($request->to_check) ? $request->to_check : 0,
                'confirmed'                         => SaleHelper::get_confirmed($request->to_check),
                'numero_orden_de_compra'            => $request->numero_orden_de_compra,
                'sub_total'                         => $request->sub_total,
                'total'                             => $request->total,
                'terminada'                         => SaleHelper::get_terminada($request->to_check, $request->fecha_entrega),
                'terminada_at'                      => SaleHelper::get_terminada_at($request->to_check, $request->fecha_entrega),
                'seller_id'                         => SaleHelper::get_seller_id($request),
                'cantidad_cuotas'                   => $request->cantidad_cuotas,
                'cuota_descuento'                   => $request->cuota_descuento,
                'cuota_recargo'                     => $request->cuota_recargo,
                'caja_id'                           => $request->caja_id,
                'afip_tipo_comprobante_id'          => $request->afip_tipo_comprobante_id,
                'fecha_entrega'                     => $request->fecha_entrega,
                // Ya normalizada al principio de store() (ausente, null o 0 = pesos).
                'moneda_id'                         => CotizacionDeVentaHelper::normalizar_moneda_id($request->moneda_id),
                /*
                 * La cotización redondeada a los 2 decimales de la columna (DECIMAL(20,2) desde la
                 * migración `2026_09_30_130000`, antes INT: 1234,56 se guardaba como 1235 y esa
                 * cotización es la que recibe ARCA) o null si no sirve. Ver
                 * CotizacionDeVentaHelper::valor_dolar_para_guardar(). Con la columna vieja (el
                 * deploy sube los archivos antes de migrar) sigue siendo solo un número: no rompe.
                 */
                'valor_dolar'                       => CotizacionDeVentaHelper::valor_dolar_para_guardar($request->valor_dolar),
                'incoterms'                         => $request->incoterms,
                'aplicar_recargos_directo_a_items'  => $request->aplicar_recargos_directo_a_items,
                /*
                 * 🔴 La opción hermana para DESCUENTOS (misión descuentos-aplicar-al-precio-del-articulo,
                 * 8/10/2026): prendida, el descuento viaja ADENTRO del `price` de cada renglón y
                 * `getTotalSale()`, la factura, los puntos y los PDF no lo vuelven a restar al pie.
                 * Se guarda tal cual vino (null = SPA anterior = apagada).
                 *
                 * ⚠️ Esta clave NO va pelada: `Sale` declara `$guarded = []`, el INSERT la manda aunque
                 * valga null, y entre que el deploy sube los archivos y corre las migraciones la columna
                 * no existe. La guarda que envuelve todo este array la saca en esa ventana. Ver
                 * `DescuentosEnPreciosEsquemaHelper`.
                 */
                'aplicar_descuentos_directo_a_items' => $request->aplicar_descuentos_directo_a_items,
                'sale_status_id'                    => $request->sale_status_id,
                // Si no se envía el campo, se asume true (comportamiento por defecto: descontar stock)
                'discount_stock'                    => $por_remitos ? 0 : (!is_null($request->discount_stock) ? $request->discount_stock : 1),
                // Si no se envía el campo, se asume true (comportamiento por defecto: precios con IVA).
                'iva_aplicado'                      => !is_null($request->iva_aplicado) ? $request->iva_aplicado : 1,
                // Check de Vender "Sumar IVA a los artículos sin IVA": si no se envía (SPA vieja), queda apagado.
                'iva_en_articulos_sin_iva'          => !is_null($request->iva_en_articulos_sin_iva) ? $request->iva_en_articulos_sin_iva : 0,
                /*
                 * `descuento` es el PORCENTAJE legacy del "forzar total" viejo, y se deja como está
                 * a propósito (auditoría del 17/9/2026, ítem A8 de la tanda 2): hoy ningún
                 * componente de VENDER lo commitea con valor (`limpiar_vender.js` lo deja en null)
                 * y `update()` no lo toca, así que `round(null)` = 0 es el único valor que llega
                 * por acá. `getTotalSale()` lo sigue aplicando para las ventas viejas que lo
                 * tienen. El forzado vigente es `forzar_total_monto`, más abajo.
                 */
                'descuento'                         => round($request->descuento, 2, PHP_ROUND_HALF_UP),
                'user_id'                           => $this->userId(),
                // Array de descripciones del cálculo del precio final, serializado como JSON desde el frontend
                'price_description'                 => $request->price_description,
                'send_mail'                         => $can_enviar_mail_a_clientes && !is_null($request->send_mail) ? (bool) $request->send_mail : false,
                // Log detallado de acciones en vender serializado desde frontend.
                'log'                               => $request->log,
                // Umbral opcional de días para alertas de cobro (null => reglas globales de usuario).
                'dias_alerta_venta_no_cobrada_personalizado' => $this->normalized_dias_alerta_venta_no_cobrada_personalizado($request),
            /*
             * El monto del total forzado (mision forzar-total-por-monto, 17/9/2026): plata CON
             * SIGNO —negativo = descuento, positivo = recargo, null = no se forzo nada—, y no un
             * porcentaje como `descuento`, que esta unas lineas mas arriba. La semantica completa
             * esta en la migracion `2026_09_17_100000`.
             *
             * 🔴 ENTRA POR EL HELPER Y NO COMO UNA CLAVE MAS DEL ARRAY, y eso no es cosmetico: un
             * deploy de empresa SUBE LOS ARCHIVOS ANTES DE MIGRAR
             * (`DeploymentService::execute_steps()`: upload_api -> sync_env_keys -> run_migrations).
             * En esa ventana el cliente tiene este codigo y no tiene la columna, y como `Sale`
             * declara `$guarded = []` Eloquent la mete en el INSERT aunque valga null: se caeria el
             * alta de TODA venta, forzada o no. El helper omite la clave mientras la columna no
             * este. Ver `ForzarTotalEsquemaHelper`.
             *
             * El cero se normaliza a null en `SaleHelper::normalized_forzar_total_monto()`.
             */
            ], SaleHelper::normalized_forzar_total_monto($request), 'sales'), 'sales'), 'sales')), $request));

            /*
             * El cobro con QR de Mercado Pago, ya validado afuera, se ata a la venta recién creada
             * (misión cobro-qr-mercado-pago, 26/10/2026). Va ACÁ, apenas existe la venta y antes
             * de lo pesado, para que si otra venta se llevó el cobro en el medio (el servicio lo
             * relee con lockForUpdate) se revierta todo sin haber movido stock ni caja. Los dos
             * caminos que devuelven una venta ya existente (uuid repetido y doble clic) salen
             * antes de llegar acá: nunca revinculan.
             */
            if ($mercado_pago_qr_cobro_id > 0) {
                (new \App\Services\MercadoPago\MercadoPagoQrService())->vincular_cobro_a_venta($this->userId(), $mercado_pago_qr_cobro_id, $model);
            }

            // El rescate de la lista del cliente que vivía acá pasó a PriceTypeHelper::resolver_price_type_id_para_guardar(), antes de la transacción.

            SaleHelper::check_guardad_cuenta_corriente_despues_de_facturar($model, $this);

            /**
             * El canje se escribe ANTES de attachProperies() a propósito. Adentro de
             * attachProperies() corre el reconciliador que le OTORGA los puntos de esta misma
             * venta, y si el canje corriera después, el FIFO podría llegar a comerse el lote
             * que la propia venta acaba de generar: el cliente estaría pagando con puntos que
             * ganó en la compra que está pagando. La validación de más arriba midió el saldo
             * anterior a esta venta, así que el orden de acá es el que la respeta.
             *
             * `sales.total` ya viene neteado por el front; lo que escribe aplicar() son las dos
             * columnas que explican esa diferencia y el movimiento negativo con su consumo FIFO.
             */
            if ($por_remitos) {
                DeliveryNoteSaleGuardHelper::marcar_venta($model);
            }

            PuntosCanjeHelper::aplicar($model, $request);

            SaleHelper::attachProperies($model, $request);

            SaleHelper::set_total_a_facturar($model, $request);

            SaleProviderOrderHelper::createProviderOrder($model, $this);

            // Por el error de Pack
            // SaleHelper::check_que_esten_todos_los_articulos($model);

            $this->sendAddModelNotification('Sale', $model->id);

            SaleHelper::sendUpdateClient($this, $model);

            Log::info('Se creo sale n°: '.$model->num.'. Total: '.$model->total);

            // $total_helper = (int)SaleHelper::getTotalSale($model, true, true, false, true);
            // $total_sale = (int)$model->total;

            // // Calcula la diferencia absoluta
            // $diferencia = abs($total_helper - $total_sale);

            // if ($diferencia > 3) {
            //     Log::info('Total mal para la venta '.$model->id);
            //     Log::info('total_sale '.$total_sale);
            //     Log::info('total_helper '.$total_helper);

            //     $message = 'El total de la venta no corresponde con los productos ingresados';
                
            //     throw new Exception($message);
            // }

            DB::commit();

            // El candado se suelta apenas la venta existe: lo que sigue (mail, WhatsApp, evento de
            // la demo) no tiene por qué hacer esperar a la otra caja del mismo comercio. El
            // `finally` de abajo lo vuelve a soltar por si acaso; la segunda vez es un no-op.
            DB::select('SELECT RELEASE_LOCK(?)', [$candado]);

            ComercioCityMailHelper::new_sale($model);

            /**
             * Envío automático opcional del comprobante por WhatsApp (grupo 137, Prompt 05).
             * Se despacha DESPUÉS del commit, nunca dentro de la transacción de guardado: si
             * el envío falla, la venta ya guardada no se ve afectada. Sólo se encola si el número del
             * dueño está configurado y migrado (fila activa + conexión completa; misión
             * whatsapp-venta-numero-migrado). El job revalida esa misma regla, el opt-in
             * (auto_send_sale_pdf) y cliente con teléfono por su cuenta,
             * y desde agentes-ia-extension-unica (22/10/2026) también la extensión `agentes_ia` del dueño.
             */
            if (WhatsappBotConfig::puede_enviar_comprobante_automatico((int) $model->user_id)) {
                SendSaleWhatsappJob::dispatch($model->id);
            }

            /**
             * Evento de la demo (mision 50). Igual que el WhatsApp de arriba, va DESPUES del
             * commit y nunca adentro de la transaccion: un evento emitido dentro de una
             * transaccion que despues revierte le reporta al roadmap una venta que no existe.
             *
             * En una instancia de cliente real no cuesta ni una query: la primera guarda del
             * emisor mira el marcador de sesion de demo y sale.
             */
            DemoEventoEmitter::emitir('venta.creada', null, ['id' => $model->id]);

            // Hito de la prueba gratuita (C2, misión prueba-experiencia-empresa): cero costo fuera de una prueba.
            PruebaHitosHelper::emitir('prueba.venta', ['id' => (int) $model->id]);

            /*
             * Segundo hito de la misma venta, solo si entró a la cuenta corriente del cliente (misión
             * prueba-e2e-campana-imperio, 11/11/2026). La pregunta la contesta PruebaHelper mirando el
             * movimiento que dejó la venta, no las banderas del request; fuera de una prueba no consulta
             * nada y nunca tira. Nombre completo a propósito: no se tocan los `use` de este controller.
             */
            if (\App\Http\Controllers\Helpers\PruebaHelper::venta_a_cuenta_corriente($model)) {
                PruebaHitosHelper::emitir('prueba.venta_cc', ['id' => (int) $model->id]);
            }

            return response()->json(['model' => $this->fullModel('Sale', $model->id)], 201);

        } catch(\Throwable $e) {

            DB::rollBack();

            if ($e instanceof \Illuminate\Validation\ValidationException) {
                $errores = $e->errors();
                $primero = reset($errores);
                $payload = ['message' => $primero[0], 'errors' => $errores];
                if (isset($errores['cobro_al_vender'])) {
                    $payload['cobro_al_vender_invalido'] = true;
                }
                return response()->json($payload, 422);
            }

            /*
             * El cobro con QR de Mercado Pago que se perdió entre la validación y el vínculo (misión
             * cobro-qr-mercado-pago, 26/10/2026): la venta ya se revirtió arriba, y se responde el
             * mismo 422 `{message, cobro_qr_invalido: true}` que la validación temprana, sin report()
             * porque no es un error del programa.
             */
            if ($e instanceof \App\Services\MercadoPago\MercadoPagoQrException) {
                return response()->json($e->payload(), $e->http_status());
            }

            /*
             * Última red de la idempotencia (misión ingreso-sin-internet, 23/10/2026): si el alta
             * murió porque el índice único `(user_id, offline_uuid)` rechazó el uuid —dos requests
             * con el mismo uuid que el candado no llegó a serializar—, la venta ya existe: se
             * devuelve esa con el mismo 201 del alta, sin report() porque no es un error. Cualquier
             * otra excepción sigue al 500 de siempre. Va después del rollBack(): la búsqueda tiene
             * que ver lo que commiteó el otro request, no la foto de esta transacción.
             */
            $venta_ya_subida = VentaOfflineHelper::venta_ya_subida_si_choco_el_indice($e, $this->userId(), $offline_uuid);

            if (!is_null($venta_ya_subida)) {
                // `venta_ya_existia`: clave nueva y opcional para que la SPA sepa que no se creó una venta nueva (no se duplicó).
                return response()->json(['model' => $this->fullModel('Sale', $venta_ya_subida->id), 'venta_ya_existia' => true], 201);
            }

            // El reporter de errores esta enganchado al handler global (Handler::register ->
            // reportable), que Laravel solo invoca para excepciones NO manejadas. Como esta la
            // capturamos nosotros para poder hacer rollback y responder 500, hay que empujarla a
            // mano con report(): sin esta linea el fallo no llega a errores/ y no existe para
            // nadie. Ya paso: dos actualizaciones de venta de Fenix que murieron por lock wait
            // timeout el 7/8/2026 no dejaron rastro fuera de este archivo de log.
            report($e);

            return response()->json(['error' => true, 'message' => $e->getMessage()], 500);

        } finally {

            // El candado se suelta siempre: con venta creada, con 500 o con la venta repetida.
            DB::select('SELECT RELEASE_LOCK(?)', [$candado]);
        }


    }

    function update(Request $request, $id) {
        $error_fecha = SaleHelper::error_fecha_de_venta($request);
        if ($error_fecha !== null) {
            return response()->json($error_fecha, 422);
        }
        return \App\Http\Controllers\Helpers\Afip\CandadoDeFacturaHelper::ventas([$id], function () use ($request, $id) {

        $sale_a_actualizar = Sale::find($id);

        if (is_null($sale_a_actualizar)) {

            return response()->json(['message' => 'La venta no existe o ya fue eliminada.'], 404);
        }

        $motivo = SaleHelper::motivo_por_el_que_no_se_puede_editar($sale_a_actualizar);

        if (!is_null($motivo)) {

            Log::info('update sale id '.$id.': rechazado. '.$motivo);

            return response()->json(['message' => $motivo], 409);
        }

        /*
         * 🔴 UNA SPA ANTERIOR A LA OPCIÓN DE DESCUENTOS NO PUEDE EDITAR UNA VENTA CON LOS DESCUENTOS
         * ADENTRO DE LOS PRECIOS (misión descuentos-aplicar-al-precio-del-articulo, 8/10/2026).
         *
         * El caso real es la caja con la pestaña vieja: la venta se guardó en una caja con la
         * versión nueva (`aplicar_descuentos_directo_a_items` = 1, renglones ya descontados) y en
         * otra caja del mismo comercio quedó abierta la versión anterior. Esa SPA no conoce el flag:
         * su pie vuelve a restar el descuento y su PUT manda un `total` doble-descontado, que este
         * método guarda tal cual (más abajo, `$model->total = $request->total`, sin validarlo contra
         * los renglones) mientras el flag se preserva. La venta quedaría para siempre con el total
         * mal. No hay forma de corregirlo desde acá, así que se corta con 409 ANTES de abrir la
         * transacción y de tocar nada, igual que el corte de arriba, y el vendedor recarga la página.
         *
         * Se reconoce a la SPA nueva porque manda la clave SIEMPRE (incluido el 0). Este método
         * solo se alcanza con los `items` de VENDER, así que no hay otra edición legítima sin la
         * clave. Los presupuestos no necesitan esto: `BudgetHelper::getTotal()` ya rebota a la SPA
         * vieja por la diferencia del total. Ver `DescuentosEnPreciosEsquemaHelper::requiere_spa_nueva()`.
         */
        if (DescuentosEnPreciosEsquemaHelper::requiere_spa_nueva($sale_a_actualizar, $request)) {

            Log::info('update sale id '.$id.': rechazado. La venta tiene los descuentos adentro de los precios y la SPA que edita no manda la clave aplicar_descuentos_directo_a_items.');

            return response()->json([
                'message'            => DescuentosEnPreciosEsquemaHelper::mensaje_spa_nueva(),
                'requiere_spa_nueva' => true,
            ], 409);
        }

        /*
         * Panel "Nota de crédito" de Vender: no se puede devolver más de lo que la venta tiene sin
         * devolver (auditoría de stock, 5/9/2026). Es el mismo freno que DevolucionesController y va
         * ANTES de abrir la transacción, para responder 422 con el motivo en vez de que el catch de
         * abajo lo convierta en un 500 mudo. SaleHelper::checkNotaCredito() lo vuelve a chequear
         * adentro, como última línea.
         */
        if ($request->save_nota_credito) {

            $motivo_devolucion = ValidarDevolucionHelper::motivo_por_el_que_no_se_puede_devolver($id, $request->returned_items);

            if (!is_null($motivo_devolucion)) {

                Log::info('update sale id '.$id.': devolucion rechazada. '.$motivo_devolucion);

                return response()->json(['message' => $motivo_devolucion, 'devolucion_excedida' => true], 422);
            }
        }

        /*
         * Lista de precios obligatoria (misión vender-lista-obligatoria, 17/9/2026). SOLO si el
         * request manda la clave, con el mismo `exists()` que `omitir_en_cuenta_corriente` más
         * abajo y por el mismo motivo: la SPA anterior no manda `price_type_id` en el PUT, y a
         * secas cualquier venta editada desde esa SPA perdería su lista sin que nadie la tocara.
         * Clave ausente = se preserva lo guardado.
         *
         * Clave presente y en null (o en 0, que se lee como null: ver PriceTypeHelper) en una
         * cuenta que trabaja con listas = 422, ANTES de abrir la transacción como los otros 4xx
         * tempranos de este método, para que no haya nada que revertir. No se completa con la
         * lista del cliente ni con la por defecto: los renglones ya vienen preciados por el front
         * y ponerles una lista ahora diría que se cobraron con precios que nadie aplicó. La
         * asignación va adentro, junto a las otras. La excepción es la «Precio final» sola, que es
         * el precio del artículo y no cambia lo que dicen los renglones (ver PriceTypeHelper).
         */
        $actualizar_price_type_id = $request->exists('price_type_id');

        $price_type_id_nuevo = null;

        if ($actualizar_price_type_id) {

            $price_type_id_nuevo = PriceTypeHelper::resolver_price_type_id_para_actualizar($request->price_type_id, $this->user());

            if (is_null($price_type_id_nuevo) && PriceTypeHelper::requiere_lista_de_precios($this->user())) {

                Log::info('update sale id '.$id.': rechazado sin lista de precios.');

                return response()->json([
                    'message'               => PriceTypeHelper::mensaje_sin_lista(),
                    'sin_lista_de_precios'  => true,
                ], 422);
            }
        }

        /*
         * Método de pago obligatorio, lado edición (tanda 2, 18/9/2026). Al actualizar una
         * venta de contado se rehace el cobro. Si falta un medio válido, el 422 evita que quede
         * cobrada con nada. El modo anterior conserva el chequeo temprano; el selector nuevo
         * se valida bajo candado porque una edición puede cambiar el modo de cobro guardado.
         */
        // La preferencia pertenece al dueño de la venta.
        $account_as_payment = (bool) optional($sale_a_actualizar->user)->cuenta_corriente_como_medio_de_pago;
        if (!$account_as_payment) {
            $error_metodo_de_pago = PaymentMethodHelper::validar_venta_actualizada($request, $sale_a_actualizar);
            if (!is_null($error_metodo_de_pago)) {
                Log::info('update sale id '.$id.': rechazado sin metodo de pago.');
                return response()->json($error_metodo_de_pago, 422);
            }
        }

        /*
         * Moneda y cotización de la venta (misión edicion-completa-ventas-presupuestos, 8/10/2026,
         * pedido de Lucas: "que se pueda editar la cotización del dólar [...] y cambiar la moneda").
         * Se resuelven ACÁ, antes de la transacción y sin escribir nada, igual que los otros 4xx
         * tempranos: un 422 es una respuesta, no un fallo que haya que revertir. La asignación va
         * adentro, antes del primer save() (ver más abajo).
         *
         * 🔴 La señal es `moneda_id`, NO `valor_dolar`: la SPA manda `valor_dolar` en todos los PUT
         * (también la vieja), así que honrarlo a secas pisaría la cotización en cualquier edición
         * común. Sin `moneda_id` en el request no se toca ni la moneda ni la cotización, idéntico a
         * antes. La regla completa, en CotizacionDeVentaHelper::resolver_moneda_y_cotizacion_de_update().
         */
        $moneda_y_cotizacion = CotizacionDeVentaHelper::resolver_moneda_y_cotizacion_de_update($request, $sale_a_actualizar);

        if (!is_null($moneda_y_cotizacion['error'])) {

            return response()->json($moneda_y_cotizacion['error'], 422);
        }

        /*
         * Cambio de lista en bloque de una venta de pedido web (misión soporte-t205-m68). Sólo si la
         * SPA lo declara con `cambio_de_lista_de_precios`; sin la clave NO se valida nada y el update
         * es el de siempre. Se resuelve ACÁ, antes de la transacción y sin escribir: el 403/422 es una
         * respuesta y la venta queda intacta (nunca un cambio parcial de lista).
         */
        if ($request->boolean('cambio_de_lista_de_precios')) {

            $error_cambio_de_lista = SaleRepricingHelper::validate_list_change($request, $sale_a_actualizar, $this->user(false), $this->user(), $moneda_y_cotizacion['moneda_id']);

            if (!is_null($error_cambio_de_lista)) {

                Log::info('update sale id '.$id.': cambio de lista rechazado ('.$error_cambio_de_lista['body']['motivo'].').');

                return response()->json($error_cambio_de_lista['body'], $error_cambio_de_lista['status']);
            }
        }

        /*
         * El cambio de CUENTA CORRIENTE (cliente o moneda de una venta que va a la cuenta corriente),
         * misma misión. La mudanza del débito ya la hace updateCurrentAcountsAndCommissions() más
         * abajo; acá se frenan, antes de escribir nada, los casos en los que esa mudanza deja la plata
         * mal: cliente inexistente o de otro comercio, venta con nota de crédito en la cuenta corriente
         * (la NC no viaja con el débito) o incluida en una facturación consolidada. Ver
         * CambioDeCuentaDeVentaHelper.
         */
        $error_cambio_de_cuenta = CambioDeCuentaDeVentaHelper::validar($request, $sale_a_actualizar, $moneda_y_cotizacion['moneda_id']);

        if (!is_null($error_cambio_de_cuenta)) {

            Log::info('update sale id '.$id.': cambio de cuenta rechazado ('.$error_cambio_de_cuenta['motivo'].').');

            return response()->json($error_cambio_de_cuenta, 422);
        }

        /*
         * Se lee ANTES de abrir la transacción, y no adentro, por el candado de más abajo: en
         * REPEATABLE READ la primera lectura de la transacción fija la foto de la base, y esta
         * lectura (User + extensiones) era la primera. Ver el comentario del lockForUpdate.
         */
        /** Misma regla que en store: send_mail solo si el comercio tiene la extensión. */
        $can_enviar_mail_a_clientes = UserHelper::hasExtencion('enviar_mail_a_clientes');

        DB::beginTransaction();

        Log::info('Se va a actualizar venta id: '.$id);
        try {

            /*
             * 🔴 lockForUpdate sobre la venta (auditoría de stock, 5/9/2026). Dos actualizaciones
             * simultáneas de la misma venta leían las dos los mismos `previus_articles`: la segunda
             * no veía los renglones que la primera acababa de agregar y los volvía a descontar como
             * "Venta" nuevos. Medido en Fénix el 7/8/2026 (venta 53328: cuatro artículos descontados
             * dos veces en dos guardados con dos minutos de diferencia, el mismo día en que el
             * hosting tiraba lock wait timeouts) y en Golonorte (182 renglones con "Venta"
             * repetida en cinco meses). Con el candado, el segundo guardado espera al primero y
             * lee la venta ya actualizada.
             *
             * 🔴 Y los renglones previos también se leen CON candado (`lockForUpdate` en cada
             * relación). Una lectura común dentro de la transacción devuelve la foto de la base que
             * se fijó en la primera lectura de la transacción —la de antes de esperar—, o sea los
             * renglones viejos: el candado sobre la venta serializaría los requests pero el segundo
             * igual descontaría de nuevo. Una lectura con candado siempre devuelve lo último
             * commiteado. Es la primera lectura de esta transacción a propósito.
             */
            if ($sale_a_actualizar->order_id) {
                \App\Http\Controllers\Helpers\Order\ReservaStockWebHelper::bloquear_configuracion($sale_a_actualizar->user_id);
            }

            $model = Sale::where('id', $id)
                            ->lockForUpdate()
                            ->first();

            if (is_null($model)) {
                DB::rollBack();
                return response()->json(['message' => 'La venta no existe o ya fue eliminada.'], 404);
            }

            /*
             * Remitos (misión remitos-entregas, a3a): una venta por remitos no puede llevar combos ni
             * promociones ni quedar con menos de lo ya remitido. Una venta común no consulta nada: la marca
             * `uses_delivery_notes` ya viene con la fila bloqueada de arriba.
             */
            $motivo_remitos = DeliveryNoteSaleGuardHelper::motivo_por_el_que_no_se_puede_editar($model, $request);

            if (!is_null($motivo_remitos)) {
                DB::rollBack();
                return response()->json(['message' => $motivo_remitos], 422);
            }

            /*
             * 🔴 Candado de la cuenta corriente, inmediatamente después del de la venta y antes de
             * cualquier lectura común (misión cuenta-corriente-carrera-y-velocidad, 23/9/2026). El
             * orden es fijo en todos los caminos: primero la venta, después la cuenta. Es la carrera
             * de la venta 54160 de Fenix: dos PCs editando a la vez dos ventas del MISMO cliente. El
             * candado de la venta no las serializaba (son dos ventas distintas); éste sí.
             *
             * Los dos clientes, el que tenía la venta y el que queda: si la edición le cambia el
             * cliente, el movimiento sale de una cuenta y entra en la otra. CuentaCorrienteLock los
             * bloquea en orden ascendente.
             */
            CuentaCorrienteLock::bloquear('client', [$model->client_id, $request->client_id]);

            // Usar la sucursal que efectivamente quedará en la venta para proteger el cobro registrado.
            $address_id_nuevo = \App\Http\Controllers\Helpers\address\SucursalVigenteHelper::resolver_al_editar($request->address_id, $model->address_id, $this->userId(), $this->userId(false), 'SaleController@update');
            \App\Http\Controllers\Helpers\sale\CobroAlVenderHelper::validar_edicion(
                $model,
                $request,
                $moneda_y_cotizacion['actualizar'] ? $moneda_y_cotizacion['moneda_id'] : $model->moneda_id,
                $address_id_nuevo
            );

            if ($account_as_payment) {
                // El PUT puede omitir la decisión. Se toma la de la venta bloqueada y se revisan
                // las imputaciones que hayan quedado antes de tomar el candado de la cuenta.
                $payment_error = PaymentMethodHelper::validar_venta_actualizada($request, $model, true)
                    ?? PaymentMethodHelper::validar_conversion_de_cuenta_corriente($request, $model);
                if (!is_null($payment_error)) {
                    DB::rollBack();
                    return response()->json($payment_error, 422);
                }
            }

            /*
             * Si el débito de la venta se muda (cambio de cliente o de moneda, misión
             * edicion-completa-ventas-presupuestos), el cliente que queda tiene que tener la cuenta
             * corriente de la moneda que queda: CurrentAcountFromSaleHelper la usa sin chequear null y
             * sin ella la edición terminaba en un 500. Va adentro de la transacción (un rechazo
             * posterior, como el del límite de crédito, la deshace con el rollback), después del
             * candado y ANTES de attachProperies(): una nota de crédito cargada en este mismo PUT ya
             * encuentra la cuenta del cliente nuevo. $model todavía tiene el cliente y la moneda
             * guardados, que es contra lo que se mide el cambio.
             */
            CambioDeCuentaDeVentaHelper::asegurar_cuenta_de_destino($request, $model, $moneda_y_cotizacion['moneda_id']);

            $previus_articles = $model->articles()->lockForUpdate()->get();
            $previus_combos = $model->combos()->lockForUpdate()->get();
            $previus_promos = $model->promocion_vinotecas()->lockForUpdate()->get();

            // Lo que el resto del update lea como $model->articles tiene que ser esta misma foto.
            $model->setRelation('articles', $previus_articles);
            $model->setRelation('combos', $previus_combos);
            $model->setRelation('promocion_vinotecas', $previus_promos);

            // Foto con el candado tomado, antes de modificar venta o renglones. La comparación
            // posterior evita borrar débitos y soltar cobros dirigidos por un guardado equivalente.
            $efectos_financieros_previos = \App\Http\Controllers\Helpers\sale\EfectosFinancierosDeVentaHelper::foto($model);

            $request->items = array_reverse($request->items);

            $sale_modification = SaleModificationsHelper::create($model, $this);

            $se_esta_confirmando = SaleHelper::get_se_esta_confirmando($request, $model);

            SaleHelper::detachItems($model, $sale_modification);
            
            $previus_client_id                          = $model->client_id;

            // Guardamos el valor anterior de discount_stock antes de modificar el modelo
            $old_discount_stock = $model->discount_stock;
            
            $model->actualizandose_por_id               = null;
           
            $model->discounts_in_services               = $request->discounts_in_services;
            
            $model->surchages_in_services               = $request->surchages_in_services;
            
            /*
                Solo si el request manda la clave. A secas, un payload que no la incluye la deja
                en null y la venta cambia de comportamiento sin que nadie la haya tocado. Mismo
                patron que dias_alerta_venta_no_cobrada_personalizado, mas abajo en esta funcion.
                Un null explicito enviado por el front sigue siendo un valor valido y se asigna.
            */
            if ($request->exists('current_acount_payment_method_id')) {
                $model->current_acount_payment_method_id = $request->current_acount_payment_method_id;
            }

            $model->afip_information_id                 = $request->afip_information_id;
            
            // La sucursal que tenia la venta, para mudar el stock si cambia (ver mas abajo).
            $address_id_anterior                        = $model->address_id;

            // Una sucursal borrada se reemplaza solo si el request trae una DISTINTA de la guardada: la
            // venta vieja conserva la suya (D2) y el motor redirige el stock (D12). Ver resolver_al_editar().
            $model->address_id                          = $address_id_nuevo;

            $model->sale_type_id                        = $request->sale_type_id;
            
            $model->observations                        = $request->observations;
            $model->observations_ocultas                = $request->observations_ocultas;

            $model->to_check                            = $request->to_check;
            
            $model->checked                             = $request->checked;
            
            $model->confirmed                           = $request->confirmed;
            
            $model->client_id                           = $request->client_id;
            
            /*
                Idem: sin la guarda, un request que no manda la clave deja el campo en null, la
                venta pasa a "no omitida" y SaleHelper la mete en la cuenta corriente del cliente
                sin que nadie lo haya pedido. Es el campo del bug de San Cayetano.
            */
            if ($request->exists('omitir_en_cuenta_corriente')) {
                $model->omitir_en_cuenta_corriente = $request->omitir_en_cuenta_corriente;
            }

            /*
                Misma guarda que omitir_en_cuenta_corriente: sin la clave, la lista guardada no se
                toca. El valor ya está normalizado y validado antes de la transacción (ver arriba).
            */
            if ($actualizar_price_type_id) {
                $model->price_type_id = $price_type_id_nuevo;
            }

            $model->numero_orden_de_compra              = $request->numero_orden_de_compra;
            
            $model->seller_id                           = $request->seller_id;

            $model->sub_total                           = $request->sub_total;

            $model->total                               = $request->total;

            /*
                El monto del total forzado (mision forzar-total-por-monto, 17/9/2026).

                🔴 SE ASIGNA PELADO, SIN GUARDA DE `$request->exists()`, Y ESO ES A PROPOSITO —
                justo al reves de `omitir_en_cuenta_corriente` doce lineas mas arriba.

                El motivo es que este campo NO ES INDEPENDIENTE de `total`: el monto esta definido
                CONTRA ese total ("la venta daba 4.012 y se cobro 4.000, entonces -12"). Y `total`
                se asigna pelado en la linea de arriba. Si se preservara el monto guardado cuando el
                request no lo manda —la SPA anterior, durante la ventana entre el despliegue de la
                api y el de la spa—, la venta quedaria con el total recalculado SIN forzar y con el
                monto del forzado viejo todavia puesto: `getTotalSale()` volveria a restar esos 12 y
                el prorrateo de AFIP sacaria el factor contra una base equivocada.

                Los dos campos se escriben juntos o no se escriben: vienen del mismo request, del
                mismo calculo y del mismo momento. Que la SPA vieja pierda el forzado al editar es
                la consecuencia correcta — es exactamente lo que esa SPA esta pidiendo al mandar el
                total sin forzar.

                ⚠️ Y va adentro de la guarda de esquema por el mismo motivo que en el alta: entre
                que el deploy sube los archivos y corre las migraciones, la columna puede no existir
                y esta asignacion tumbaria la actualizacion de cualquier venta. Ver
                `ForzarTotalEsquemaHelper`.
            */
            if (ForzarTotalEsquemaHelper::hay_columna_en_sales()) {
                $model->forzar_total_monto              = SaleHelper::normalized_forzar_total_monto($request);
            }

            /*
                El valor anterior se lee ANTES de asignar el nuevo: el helper reabre la venta solo si
                la fecha pasa de vacia a cargada. Se persiste con el `save()` de mas abajo.
            */
            $fecha_entrega_anterior                     = $model->fecha_entrega;

            $model->fecha_entrega                       = $request->fecha_entrega;

            SaleHelper::reabrir_si_se_asigna_fecha_de_entrega($model, $fecha_entrega_anterior, $request->fecha_entrega);

            /*
                Se PRESERVA el valor guardado si el request no trae la clave, igual que
                `BudgetController::update()` y a diferencia de como estaba hasta el 17/9/2026
                (asignado pelado). La SPA anterior a marzo de 2026 no manda esta clave en el PUT,
                y con la asignacion pelada la venta quedaba con el flag en null y los precios del
                pivot todavia recargados: al confirmar una venta chequeada (`update_total_sale`),
                al puntuar (`PuntosBaseHelper`) y al facturar (`AfipItemCalculator`) el recargo se
                sumaba DOS veces. Una SPA que no manda la clave no puede cambiar el comportamiento
                de la venta: misma clase de bug que `omitir_en_cuenta_corriente` (San Cayetano).
            */
            $model->aplicar_recargos_directo_a_items    = !is_null($request->aplicar_recargos_directo_a_items)
                                                            ? $request->aplicar_recargos_directo_a_items
                                                            : $model->aplicar_recargos_directo_a_items;

            /*
                La hermana para descuentos (misión descuentos-aplicar-al-precio-del-articulo,
                8/10/2026), con la MISMA regla de preservación y por el mismo motivo que la de
                arriba: una SPA anterior a esta misión no manda la clave, y asignarla pelada dejaría
                el flag en null con los precios del pivot todavía descontados, o sea que el
                descuento se restaría DOS veces (al confirmar una venta chequeada, al puntuar, al
                facturar). Pasa por la guarda de esquema: en la ventana del deploy la columna no
                existe y la asignación tumbaría la actualización de cualquier venta.
            */
            DescuentosEnPreciosEsquemaHelper::asignar_flag_en_update($model, $request->aplicar_descuentos_directo_a_items, 'sales');
            $model->sale_status_id                      = $request->sale_status_id;

            /*
             * discount_stock solo puede activarse, nunca desactivarse una vez que ya fue activado.
             * Si ya estaba en 1 (ya se descontó stock), ignoramos el valor enviado por el front.
             *
             * Y si el request NO trae la clave, se preserva lo guardado (hasta el 17/9/2026 acá
             * caía a 1): la ausencia de la clave ACTIVABA el descuento de stock de una venta que no
             * lo hacía, y con `$se_activando_discount_stock` de más abajo se descontaba el renglón
             * entero. Una SPA que no manda la clave no puede cambiar el comportamiento de la venta;
             * mismo patrón que `BudgetController::update()`.
             */
            // Una venta por remitos (a3a) conserva discount_stock en 0: el stock sale con cada remito.
            if (!$old_discount_stock && !$model->uses_delivery_notes) {
                $model->discount_stock = !is_null($request->discount_stock) ? $request->discount_stock : $model->discount_stock;
            }
            
            /*
             * iva_aplicado puede activarse y desactivarse libremente en una actualización.
             * Si no viene en el request, se preserva LO GUARDADO (hasta el 17/9/2026 acá caía a 1
             * aunque el comentario dijera "se preserva"): una venta con iva_aplicado = 0 editada
             * desde una SPA que no manda la clave pasaba a 1, y `PuntosBaseHelper` la lee para la
             * base de puntos. La columna nació con default 1, así que preservar nunca deja un null.
             * Mismo patrón que `BudgetController::update()`.
             */
            $model->iva_aplicado = !is_null($request->iva_aplicado) ? $request->iva_aplicado : $model->iva_aplicado;

            /*
             * iva_en_articulos_sin_iva ("Sumar IVA a los artículos sin IVA" en Vender) sigue el mismo
             * patrón: se prende y se apaga libremente, y si no viene en el request (SPA vieja) se
             * preserva lo guardado. La columna nació con default 0, así que nunca queda null. Pasa
             * por la guarda de esquema: en la ventana del deploy la columna puede no estar.
             */
            IvaEnArticulosSinIvaEsquemaHelper::asignar_en_update($model, $request->iva_en_articulos_sin_iva, 'sales');

            /*
             * Flag para indicar que discount_stock se activa por primera vez en esta actualización.
             * En ese caso el stock debe descontarse por la cantidad total actual (no la diferencia),
             * ya que antes no se había descontado stock para esta venta.
             */
            $se_activando_discount_stock = !$old_discount_stock && $model->discount_stock;

            // Array de descripciones del cálculo del precio final, serializado como JSON desde el frontend
            $model->price_description                   = $request->price_description;

            /*
                Sin extensión no se altera send_mail (no borrar histórico en ventas ya marcadas).

                Y SOLO si el request manda la clave (tanda 2 de la misión vender-lista-obligatoria,
                18/9/2026, ítem A8): hasta hoy la ausencia de la clave lo ponía en false, o sea que
                el "no borrar histórico" del comentario de arriba valía para la cuenta sin extensión
                pero no para la que sí la tiene y edita desde una SPA anterior a abril de 2026,
                que no manda `send_mail`. Mismo patrón que `omitir_en_cuenta_corriente` y
                `dias_alerta_venta_no_cobrada_personalizado` en este mismo método: clave ausente =
                se preserva; presente (también en null) = se asigna.
            */
            if ($can_enviar_mail_a_clientes && $request->exists('send_mail')) {
                $model->send_mail = (bool) $request->send_mail;
            }
            // Log detallado de acciones en vender serializado desde frontend.
            $model->log                                 = $request->log;

            // Umbral opcional de días para alertas de cobro (solo si el cliente envía la clave; permite limpiar con null).
            if ($request->exists('dias_alerta_venta_no_cobrada_personalizado')) {
                $model->dias_alerta_venta_no_cobrada_personalizado = $this->normalized_dias_alerta_venta_no_cobrada_personalizado($request);
            }

            /*
                Moneda y cotización, ya resueltas y validadas antes de la transacción (misión
                edicion-completa-ventas-presupuestos, 8/10/2026). Hasta ese día acá había una
                asignación de `valor_dolar` comentada y `moneda_id` no se tocaba nunca.

                🔴 NO "simplificar" a `$model->valor_dolar = $request->valor_dolar`:
                  - la CLAVE `moneda_id` AUSENTE (o en null) preserva las dos cosas. La SPA vieja manda
                    `valor_dolar` en todos los PUT —con el campo bloqueado, y con el dólar del dueño si
                    la venta no tenía cotización— pero nunca `moneda_id`: honrar su `valor_dolar` le
                    pisaría la cotización a cualquier venta que se edite para cambiar una cantidad;
                  - con `moneda_id`, una cotización null, vacía o 0 también PRESERVA la guardada (llega
                    `valor_dolar` null del helper): un 0 es "no hay dólar cargado", no "borrá la
                    cotización con la que se preciaron los renglones".

                ⚠️ Tiene que ir ANTES del primer save() y de attachProperies(): SaleHelper::getCost()
                cotiza el costo de cada renglón nuevo con la `moneda_id` y el `valor_dolar` de la venta
                EN MEMORIA (mismo motivo que en BudgetController::update()), y
                updateCurrentAcountsAndCommissions() mete el débito en la cuenta de esta moneda.
            */
            if ($moneda_y_cotizacion['actualizar']) {

                $model->moneda_id = $moneda_y_cotizacion['moneda_id'];

                if (!is_null($moneda_y_cotizacion['valor_dolar'])) {
                    $model->valor_dolar = $moneda_y_cotizacion['valor_dolar'];
                }
            }

            /*
                🔴 EDITAR NO CAMBIA EL EMPLEADO DE LA VENTA, salvo que el PUT mande explícitamente
                un `employee_id` mayor a cero (tanda 2 de la misión vender-lista-obligatoria,
                18/9/2026, ítem A5).

                Hasta hoy acá se llamaba a `SaleHelper::getEmployeeId($request)`, que es el
                resolvedor del ALTA: sin `employee_id` en el request (o con 0) devuelve el empleado
                LOGUEADO, y para el dueño devuelve null. Eso está bien para crear —el que vende es
                el que está sentado— pero en la edición significaba que una venta del DUEÑO
                (`employee_id` null) editada por un empleado quedaba a nombre del empleado: la SPA
                restauraba `employee_id` solo si era truthy (`previus_sale/index.js`), así que
                mandaba el empleado logueado, y las comisiones y los reportes por empleado se
                movían sin que nadie lo pidiera.

                Con esta regla: PUT sin la clave, con null o con 0 → queda el empleado guardado
                (null incluido); PUT con un id → se reasigna. La SPA vieja manda el empleado
                logueado (> 0) y sigue reasignando como hoy; la SPA nueva manda el de la venta.
                Compatible en las dos direcciones.
            */
            $model->employee_id                         = (int) $request->employee_id > 0
                                                            ? (int) $request->employee_id
                                                            : $model->employee_id;

            /*
                La fecha de creación editable (misión fecha-creacion-editable, 22/9/2026).

                Misma guarda que `omitir_en_cuenta_corriente` y `price_type_id`: si la clave no
                viaja —una SPA vieja, el asistente, cualquier PUT que no hable de la fecha— lo
                guardado NO se pisa.

                Y aunque venga, el helper devuelve null cuando el día pedido es el mismo que el
                guardado: así la HORA ORIGINAL de la venta queda intacta. Solo si el día cambió se
                reescribe, conservando esa hora. Ver `SaleHelper::resolver_created_at_de_update()`.
            */
            if ($request->exists('created_at')) {

                $created_at_nuevo = SaleHelper::resolver_created_at_de_update($model->created_at, $request->created_at);

                if (!is_null($created_at_nuevo)) {
                    $model->created_at = $created_at_nuevo;
                }
            }

            $model->updated_at                          = Carbon::now();

            SaleHelper::clear_previous_payments_for_current_account($model, $account_as_payment);
            $model->save();

            /*
             * Si la edicion le cambio la sucursal, lo vendido vuelve a la vieja y sale de la nueva
             * (mision variantes-mismo-articulo-en-vender, 8/10/2026). Va ANTES de re-adjuntar los
             * renglones: asi el calculo por diferencia, los renglones sacados y el borrado de la venta
             * operan todos sobre la sucursal nueva. Ver UpdateHelper::mudar_stock_de_sucursal().
             */
            UpdateHelper::mudar_stock_de_sucursal($model, $address_id_anterior, $model->address_id);

            SaleHelper::attachProperies($model, $request, false, $previus_articles, $previus_combos, $previus_promos, $sale_modification, $se_esta_confirmando, $se_activando_discount_stock);

            \App\Http\Controllers\Helpers\sale\EfectosFinancierosDeVentaHelper::conservar_totales_si_equivalente($efectos_financieros_previos, $model);

            $model->updated_at = Carbon::now();
            $model->save();

            $model = Sale::find($model->id);

            /**
             * Límite de crédito del cliente (misión 160), lado update(). A diferencia de store(),
             * acá corre DENTRO de la transacción (ya viene abierta desde el principio del método,
             * y para este punto ya se hicieron detachItems, dos $model->save() y attachProperies),
             * así que un rechazo tiene que hacer DB::rollBack() explícito antes de responder: si
             * no, la transacción queda abierta y nadie la cierra en este camino.
             *
             * Cubre el caso que store() no puede ver: una venta to_check que se confirma editando
             * (to_check pasa a 0) y recién ahí entra a la cuenta corriente, o una venta que ya
             * estaba y le suben el total. Ver LimiteCreditoHelper::validar_venta_actualizada().
             */
            $error_limite_credito = LimiteCreditoHelper::validar_venta_actualizada($model);

            if (!is_null($error_limite_credito)) {

                DB::rollBack();
                return response()->json($error_limite_credito, 422);
            }

            /**
             * Canje de puntos, lado update(). Son tres pasos y el orden es todo:
             *
             *  1. DESHACER el canje anterior de esta venta. Tiene que ir primero porque el
             *     saldo del cliente todavía incluye el movimiento negativo del canje viejo: si
             *     validáramos antes de deshacer, editar una venta SIN tocarle el canje se
             *     rechazaría a sí misma por saldo insuficiente. Es el mismo razonamiento por el
             *     que LimiteCreditoHelper::validar_venta_actualizada() resta el movimiento
             *     actual de la cuenta corriente antes de comparar contra el límite.
             *  2. VALIDAR contra el saldo ya limpio. Corre adentro de la transacción abierta,
             *     así que el rechazo hace DB::rollBack() explícito — y ese rollback es también
             *     lo que devuelve el canje viejo a su lugar.
             *  3. APLICAR el canje nuevo (o ninguno, si la venta se editó sacándolo).
             *
             * Va antes de updateCurrentAcountsAndCommissions() porque ese helper recrea el
             * movimiento de la cuenta corriente leyendo `sales.total`, que es el total que el
             * front ya mandó neteado por el canje.
             * Si el canje guardado no cambió, se conserva su movimiento y su consumo de lotes:
             * estos tres pasos sólo corresponden a un canje efectivamente modificado.
             */
            $conservar_canje = \App\Http\Controllers\Helpers\sale\EfectosFinancierosDeVentaHelper::conservar_canje($efectos_financieros_previos, $model, $request);
            if (!$conservar_canje) {
                PuntosCanjeHelper::deshacer($model);

                $error_canje_puntos = PuntosCanjeHelper::validar_venta_actualizada($model, $request);

                if (!is_null($error_canje_puntos)) {

                    DB::rollBack();
                    return response()->json($error_canje_puntos, 422);
                }

                PuntosCanjeHelper::aplicar($model, $request);
            }

            if ($model->client_id && !$model->to_check && !$model->checked) {
                SaleHelper::updateCurrentAcountsAndCommissions($model, $efectos_financieros_previos);
            } else if (!$model->client_id && $previus_client_id) {

                /*
                 * 🔴 La edición le SACÓ el cliente a la venta (misión
                 * cuenta-corriente-carrera-y-velocidad, 23/9/2026). Hasta hoy (ya pasaba en develop)
                 * este if no entraba y el movimiento de la venta quedaba en la cuenta del cliente
                 * viejo, cobrándole una venta que ya no era suya. Se saca el movimiento y se recalcula
                 * esa cuenta; el candado del cliente viejo se tomó al entrar (CuentaCorrienteLock, con
                 * el cliente que tenía la venta y el que queda).
                 */
                SaleHelper::sacar_de_la_cuenta_corriente($model);
            }

            /*
             * 🔴 La comisión del vendedor NO depende del cliente (misión
             * comision-mostrador-edicion-y-confirmacion, 4/11/2026). Una venta de MOSTRADOR (sin
             * cliente) con vendedor tiene comisión, y el `if` de arriba —que protege la cuenta
             * corriente— la dejaba afuera: editar la venta no la recalculaba y confirmar una venta de
             * depósito no la generaba. Cubre también la venta a la que la edición le sacó el cliente.
             * Misma foto que el camino con cliente: si el hecho económico no cambió, no se toca.
             */
            if (!$model->client_id && !$model->to_check && !$model->checked) {
                SaleHelper::actualizar_comisiones($model, $efectos_financieros_previos);
            }

            /**
             * Reconciliación de los puntos GANADOS por esta venta. Va acá y no adentro de
             * attachProperies() porque en el update attachProperies corre con
             * $from_store = false y el débito de la cuenta corriente todavía no está en su
             * estado final: preguntar antes daría "no corresponde" y revertiría puntos buenos.
             *
             * Corre SIEMPRE, también cuando la venta no entra a la cuenta corriente: es lo que
             * cubre la venta de mostrador editada y la que dejó de corresponder (se le sacó el
             * cliente, se la pasó a to_check, se le devolvió todo). El reconciliador decide.
             */
            \App\Http\Controllers\Helpers\puntos\PuntosReglaDeVentaHelper::refrescar_porciones_de_la_venta($model);
            PuntosAcumulacionHelper::reconciliar_venta($model);


            $sale_modification->estado_despues_de_actualizar = SaleModificationsHelper::get_estado($model);
            $sale_modification->save();

            DB::commit();

            $this->sendAddModelNotification('Sale', $model->id);
            SaleHelper::sendUpdateClient($this, $model);

            /** Misma regla que el checkbox en vender: sin extensión no se encola correo aunque send_mail siga en true. */
            if ($can_enviar_mail_a_clientes) {
                ComercioCityMailHelper::new_sale($model, true);
            }

            /**
             * Envío automático opcional del comprobante por WhatsApp (grupo 137, Prompt 05).
             * Mismo punto que el mail de arriba: después del commit, nunca dentro de la
             * transacción. Sólo se encola si el número del dueño está configurado y migrado (fila
             * activa + conexión completa; misión whatsapp-venta-numero-migrado). El job revalida esa
             * regla, el opt-in (auto_send_sale_pdf) y cliente con teléfono por su cuenta, y la
             * extensión `agentes_ia` del dueño (agentes-ia-extension-unica, 22/10/2026).
             */
            if (WhatsappBotConfig::puede_enviar_comprobante_automatico((int) $model->user_id)) {
                SendSaleWhatsappJob::dispatch($model->id);
            }

            return response()->json(['model' => $this->fullModel('Sale', $model->id)], 200);
        
        } catch (DevolucionExcedidaException $e) {

            // La NC del panel de Vender devolvía de más y lo detectó el re-chequeo con candado
            // (dos guardados simultáneos): se revierte todo y el usuario ve el motivo.
            DB::rollBack();

            Log::info('update sale id '.$id.': devolucion rechazada con candado. '.$e->getMessage());

            return response()->json(['message' => $e->getMessage(), 'devolucion_excedida' => true], 422);

        } catch (\Illuminate\Validation\ValidationException $e) {

            /*
             * Un renglon que la API no puede guardar (por ejemplo una fila de varios_precios con
             * cantidad y sin precio, mision panchito-venta-price-vender, 1/11/2026): se revierte todo
             * y el usuario ve el motivo, con el mismo 422 `{message, errors}` que el alta. Sin esto
             * caia al 500 generico de abajo, sin mensaje.
             */
            DB::rollBack();

            $errores = $e->errors();
            $primero = reset($errores);
            $payload = ['message' => $primero[0], 'errors' => $errores];
            if (isset($errores['cobro_al_vender'])) {
                $payload['cobro_al_vender_invalido'] = true;
            }

            return response()->json($payload, 422);

        } catch(\Throwable $e) {
            DB::rollBack();
            // El reporter de errores esta enganchado al handler global (Handler::register ->
            // reportable), que Laravel solo invoca para excepciones NO manejadas. Como esta la
            // capturamos nosotros para poder hacer rollback y responder 500, hay que empujarla a
            // mano con report(): sin esta linea el fallo no llega a errores/ y no existe para
            // nadie. Ya paso: dos actualizaciones de venta de Fenix que murieron por lock wait
            // timeout el 7/8/2026 no dejaron rastro fuera de este archivo de log.
            report($e);
            return response()->json(['error' => true], 500);
        }
        });
    }

    public function destroy(Request $request, $id) {
        return \App\Http\Controllers\Helpers\Afip\CandadoDeFacturaHelper::ventas([$id], function () use ($request, $id) {
        // Obtiene la venta por ID
        $model = Sale::find($id);

        // Verifica que la venta existe antes de continuar
        if (is_null($model)) {
            Log::info('destroy sale: no existe la venta id '.$id.'. Se responde 404 sin tocar nada.');
            return response()->json(['message' => 'La venta no existe o ya fue eliminada.'], 404);
        }

        /**
         * Una venta facturada no se borra (misión venta-facturada-no-se-borra, 5/10/2026): su
         * factura desaparecería del Libro IVA y de los TXT mientras sigue vigente en ARCA. El
         * criterio entero vive en DeleteSaleHelper::motivo_por_el_que_no_se_puede_eliminar().
         *
         * 🔴 Vive en la API aunque la SPA esconda "Eliminar" en una venta con tickets: a este
         * destroy() también llegan el borrado masivo (DeleteModelsHelper::process_delete) y la
         * baja genérica del asistente (EjecutorGenericoIaHelper), y ninguno de los dos pasa por
         * ese botón. Va ANTES del chequeo de cajas: no tiene sentido pedir que se abran cajas
         * para algo que no se va a poder borrar.
         *
         * `error_venta_facturada` es la misma clave que ya usa OrderController para su 422 al
         * cancelar un pedido facturado. Es opcional: una SPA que no la lee muestra el `message`
         * con el interceptor global.
         */
        $motivo = DeleteSaleHelper::motivo_por_el_que_no_se_puede_eliminar($model);

        if (!is_null($motivo)) {

            Log::info('destroy sale id '.$id.': rechazado. '.$motivo);

            /*
             * Un freno por devoluciones en cuenta corriente no es un problema de facturación: viaja con
             * su propia clave y sin `error_venta_facturada` (misión venta-eliminada-con-devolucion).
             */
            if ($motivo === DeleteSaleHelper::motivo_por_devoluciones_en_cuenta_corriente($model)) {
                return response()->json(['message' => $motivo, 'error_venta_con_devoluciones' => true], 422);
            }

            return response()->json(['message' => $motivo, 'error_venta_facturada' => true], 422);
        }

        /**
         * Motivo de la eliminación (misión ventas-eliminadas-y-devoluciones). Lo manda el modal de Ventas con
         * `exigir_motivo=1`: sin motivo válido se rechaza ANTES de tocar nada. Las bajas que no pasan por la
         * pantalla (asistente, borrado masivo, presupuesto, semillas) no mandan el flag y se registran sin
         * motivo, con quién y cuándo. El registro en sí lo hace DeleteSaleHelper adentro de la transacción de
         * la baja, así que una baja rechazada (factura, caja cerrada) no deja motivo ni historial.
         *
         * Ojo: `$motivo` de arriba es el mensaje fiscal; acá se usa otro nombre.
         */
        $motivo_de_eliminacion = \App\Http\Controllers\Helpers\sale\SaleDeletionReasonHelper::motivo_desde_request($request, $this->userId());
        $motivo_faltante = \App\Http\Controllers\Helpers\sale\SaleDeletionReasonHelper::motivo_faltante($request, $motivo_de_eliminacion);

        if (!is_null($motivo_faltante)) {
            return response()->json(['message' => $motivo_faltante, 'error_motivo_eliminacion' => true], 422);
        }

        /**
         * 🔴 Compensar la caja es el DEFAULT (misión anular-venta-revierte-caja, 9/12/2026): si el request no
         * trae `compensar_caja` (el asistente, el borrado masivo, el presupuesto, una llamada directa) se
         * compensa. Sólo un `compensar_caja=0` explícito (el checkbox destildado de Ventas) lo saltea.
         * Antes era opt-in y todo camino que no pasaba por la pantalla dejaba la plata en la caja.
         */
        $compensar_caja = $request->has('compensar_caja') ? $request->boolean('compensar_caja') : true;

        // Si hay que compensar, las cajas de las que tiene que salir plata deben estar abiertas: se rechaza antes de tocar nada.
        if ($compensar_caja) {
            $cajas_cerradas = SaleCajaReversionHelper::cajas_que_no_pueden_recibir($model->id);
            if (count($cajas_cerradas)) {
                $detalle = [];
                foreach ($cajas_cerradas as $caja_cerrada) {
                    $nombre_caja = !is_null($caja_cerrada['caja']) ? $caja_cerrada['caja']->name : ('N° '.$caja_cerrada['caja_id']);
                    $detalle[] = $nombre_caja.' ($ '.number_format($caja_cerrada['monto'], 2, ',', '.').')';
                }
                return response()->json([
                    'message' => 'No se puede anular la venta N° '.(is_null($model->num) ? $model->id : $model->num).': la plata que ingresó tiene que salir de estas cajas, que están cerradas: '.implode(', ', $detalle).'. Abrilas y volvé a anularla.',
                    'error_caja_cerrada' => true,
                ], 422);
            }
        }

        /**
         * La baja en si vive en DeleteSaleHelper::eliminar_venta(), no aca.
         *
         * 🔴 No la vuelvas a inlinear. Tiene dos entradas: este destroy() y la cancelacion de un
         * pedido online (OrderController@update cuando el estado pasa a "Cancelado"), que tiene que
         * hacer exactamente lo mismo. Con el cuerpo duplicado, la proxima correccion entra en un
         * solo lado y los dos caminos empiezan a diferir sin que nada lo denuncie.
         */
        DeleteSaleHelper::eliminar_venta($model, $this, $compensar_caja, $motivo_de_eliminacion);

        return response(null);
        });
    }

    function makeAfipTicket(Request $request) {

        $sale = \App\Http\Controllers\Helpers\Afip\FacturaDeVentaHelper::venta(
            $request->sale_id, $this->userId(), $request->user()
        );

        if (!is_null($sale)) {

            /**
             * Una venta incluida en una consolidacion no se factura suelta: su comprobante es el de la
             * contenedora, y emitir otro la dejaria facturada dos veces. Va PRIMERO, antes de cualquier
             * otra validacion y de instanciar MakeAfipTicket, asi que un rechazo no toca ARCA. La
             * propia contenedora si pasa (es como se reintenta su comprobante).
             */
            $motivo_consolidada = ConsolidarFacturacionHelper::motivo_por_el_que_no_se_puede_facturar_suelta($sale);

            if (!is_null($motivo_consolidada)) {

                return response()->json(['message' => $motivo_consolidada], 422);
            }
            // El calculador no puede resolver ni usar un emisor ajeno para producir un mensaje fiscal.
            \App\Http\Controllers\Helpers\Afip\FacturaDeVentaHelper::configuracion(
                $request->ventas_afip_information_id, $request->afip_tipo_comprobante_id, $this->userId()
            );

            /** @var mixed $monto Importe personalizado que pidio el usuario, en pesos. */
            $monto = $request->monto_a_facturar;

            /**
             * Validacion del importe personalizado. La del front es una guarda de UX; la
             * autoridad es este 422, porque un POST directo llega igual hasta aca. Se valida
             * ANTES de instanciar MakeAfipTicket, asi que un rechazo no toca ARCA.
             */
            if (!is_null($monto) && $monto !== '' && (float) $monto > 0) {

                /**
                 * Reparto por alicuota. Se valida con el MISMO criterio que despues usa
                 * `MakeAfipTicket::normalizar_importe_personalizado_ivas()` para guardarlo:
                 * si las dos capas filtraran distinto, una fila descartada en silencio dejaria
                 * un reparto que ya no suma, y el calculador le encajaria toda la diferencia a
                 * la alicuota mas baja. Una fila invalida se RECHAZA, nunca se descarta.
                 */
                $validacion = MakeAfipTicket::validar_filas_importe_personalizado($request->importe_personalizado_ivas);

                if (!is_null($validacion['error'])) {

                    return response()->json(['message' => $validacion['error']], 422);
                }

                /** @var array $filas Reparto ya validado, con los importes redondeados a 2 decimales. */
                $filas = $validacion['filas'];

                if (count($filas) >= 1) {

                    /** @var float $suma Suma del reparto, sobre los importes YA redondeados. */
                    $suma = 0;
                    foreach ($filas as $fila) {
                        $suma += (float) $fila['importe'];
                    }

                    if (abs($suma - (float) $monto) > 0.01) {

                        return response()->json([
                            'message' => 'La suma del reparto por alicuota no coincide con el importe a facturar.',
                        ], 422);
                    }
                }

                /**
                 * El tope se valida TAMBIEN cuando la venta tiene `descuento` POSITIVO. Hasta la
                 * tanda correctivos 24/8 aca habia un salteo para CUALQUIER descuento != 0:
                 * `SaleHelper::getTotalSale()` restaba el descuento como MONTO ABSOLUTO mientras
                 * `AfipItemCalculator` lo aplicaba como PORCENTAJE, asi que el techo no era un
                 * numero confiable. Lucas confirmo el 24/8/2026 que `sales.descuento` ES
                 * porcentaje, `getTotalSale()` quedo corregido a ese criterio, y el tope —que
                 * sale de `AfipHelper::getImportes()`, que siempre lo aplico como porcentaje—
                 * volvio a ser el total real de la venta. Ese salteo perdio su motivo.
                 *
                 * 🔴 EXCEPCION QUE QUEDA: el descuento NEGATIVO (asi representa el sistema un
                 * recargo global). `AfipItemCalculator` aplica `sales.descuento` solo con la
                 * guarda `> 0` (los recargos globales NO llegan al comprobante de ARCA;
                 * divergencia ya anotada en `PuntosBaseHelper::factor_descuentos_de_venta()`),
                 * mientras la SPA y `getTotalSale()` los aplican tambien. Sobre una venta de
                 * $1.000 con `descuento = -10`, la pantalla y `sales.total` dicen $1.100 pero el
                 * tope de `getImportes()` da $1.000: validar aca rechazaria facturar el total
                 * que la propia pantalla muestra (`ConfirmAfipTickets.vue::tope_en_pesos()` usa
                 * `sale.total`). Hasta que Lucas decida si los recargos globales deben llegar a
                 * ARCA (decision fiscal, fuera de esta tanda), con descuento negativo el tope no
                 * es un techo confiable y no se bloquea con el.
                 */
                if (!is_null($sale->descuento) && (float) $sale->descuento < 0) {

                    Log::warning(
                        'makeAfipTicket sale id '.$sale->id.': se saltea la validacion del tope del importe '.
                        'personalizado porque la venta tiene descuento NEGATIVO ('.$sale->descuento.'), o sea un '.
                        'recargo global. AfipItemCalculator lo aplica solo cuando es > 0, asi que el tope de '.
                        'AfipHelper::getImportes() quedaria menor al total real y rechazaria facturar el total '.
                        'que muestra la pantalla.'
                    );

                } else {

                    /** @var float|null $tope Total en pesos que se facturaria sin importe personalizado. */
                    $tope = MakeAfipTicket::get_tope_en_pesos(
                        $sale,
                        (int) $request->ventas_afip_information_id,
                        (int) $request->afip_tipo_comprobante_id
                    );

                    if (is_null($tope) || $tope <= 0) {

                        // Sin configuracion fiscal valida, o con un tope no positivo, el numero no
                        // sirve como techo: bloquear con el saldria siempre en 422.
                        Log::warning(
                            'makeAfipTicket sale id '.$sale->id.': tope no determinable ('.
                            (is_null($tope) ? 'null' : $tope).'). Se saltea la validacion del importe personalizado.'
                        );

                    } else if ((float) $monto > $tope + 0.01) {

                        /**
                         * El + 0.01 de tolerancia es a proposito: el total que muestra el front
                         * (sale.total x valor_dolar) y el del AfipHelper (suma de items con
                         * back-out) pueden diferir en centavos. Sin tolerancia se rechazaria el
                         * caso mas comun, que es "facturar exactamente el total".
                         */
                        return response()->json([
                            'message' => 'El importe a facturar ($'.number_format((float) $monto, 2, ',', '.').') no puede superar el total de la venta en pesos ($'.number_format($tope, 2, ',', '.').').',
                        ], 422);
                    }
                }
            }

            $afip = new MakeAfipTicket();

            $datos_fiscales = [
                'sale_id'                           => $request->sale_id,
                'afip_information_id'               => $request->ventas_afip_information_id,
                'afip_tipo_comprobante_id'          => $request->afip_tipo_comprobante_id,
                'afip_fecha_emision'                => $request->afip_fecha_emision,
                'facturar_importe_personalizado'    => $request->monto_a_facturar,
                'importe_personalizado_ivas'        => $request->importe_personalizado_ivas,
                'forma_de_pago'                     => $request->forma_de_pago,
                'permiso_existente'                 => $request->permiso_existente,
                'incoterms'                         => $request->incoterms,
            ];
            if ($request->has('_firma_fiscal_ia')) {
                $datos_fiscales['firma_fiscal_ia'] = $request->input('_firma_fiscal_ia');
            }
            // Facturar a terceros (misión facturar-a-terceros): clave opcional; sin ella el pedido es el de siempre.
            if ($request->filled('billing_third_party_id')) {
                $datos_fiscales['billing_third_party_id'] = $request->input('billing_third_party_id');
            }
            $resultado_fiscal = $afip->make_afip_ticket($datos_fiscales);


            return response()->json(array_merge(
                ['sale' => $this->fullModel('Sale', $request->sale_id)], $resultado_fiscal
            ), 201);
        }
        return response(null, 200);
    }

    function updatePrices(Request $request, $id) {
        return \App\Http\Controllers\Helpers\Afip\CandadoDeFacturaHelper::ventas([$id], function () use ($request, $id) {
        $model = Sale::find($id);

        if (is_null($model)) {

            return response()->json(['message' => 'La venta no existe o ya fue eliminada.'], 404);
        }

        $motivo = SaleHelper::motivo_por_el_que_no_se_puede_editar($model);

        if (!is_null($motivo)) {

            Log::info('updatePrices sale id '.$id.': rechazado. '.$motivo);

            return response()->json(['message' => $motivo], 409);
        }

        /*
         * 🔴 EL MODAL "ACTUALIZAR PRECIOS" DE UNA SPA ANTERIOR NO PUEDE TOCAR UNA VENTA CON LOS
         * DESCUENTOS ADENTRO DE LOS PRECIOS (misión descuentos-aplicar-al-precio-del-articulo,
         * 8/10/2026). Misma clase de daño que el 409 de `update()`, por otro endpoint: esa SPA manda
         * los items sin `price_vender_sin_descuentos`, `updateItemsPrices()` escribe el precio de
         * lista sin descuento y deja la base en NULL con el flag todavía en 1. El descuento se pierde
         * para siempre y la factura sale por más que el total. La SPA nueva manda la clave en CADA
         * item (en null o con número); si falta en alguno se corta ANTES de escribir nada. Ver
         * `DescuentosEnPreciosEsquemaHelper::requiere_spa_nueva_en_update_prices()`.
         */
        if (DescuentosEnPreciosEsquemaHelper::requiere_spa_nueva_en_update_prices($model, $request->items)) {

            Log::info('updatePrices sale id '.$id.': rechazado. La venta tiene los descuentos adentro de los precios y la SPA que actualiza no manda la clave price_vender_sin_descuentos en todos los items.');

            return response()->json([
                'message'            => DescuentosEnPreciosEsquemaHelper::mensaje_spa_nueva(),
                'requiere_spa_nueva' => true,
            ], 409);
        }

        /*
         * 🔴 Transacción + candado de la venta y de la cuenta corriente (misión
         * cuenta-corriente-carrera-y-velocidad, 23/9/2026). Este camino reescribe los precios de los
         * renglones y, con ellos, borra y recrea el movimiento de la venta en la cuenta corriente,
         * y corría sin transacción ni candado: la misma carrera que la edición de venta de Fenix
         * (dos requests sobre la misma cuenta, cada uno con su foto), y además un corte a mitad de
         * camino dejaba la venta sin su movimiento. Mismo orden que update(): venta, después cuenta.
         */
        DB::beginTransaction();

        try {

            $model = Sale::where('id', $id)
                            ->lockForUpdate()
                            ->first();

            if (is_null($model)) {
                DB::rollBack();
                return response()->json(['message' => 'La venta no existe o ya fue eliminada.'], 404);
            }

            CuentaCorrienteLock::bloquear('client', $model->client_id);

            SaleHelper::updateItemsPrices($model, $request->items);
            if ($model->client_id) {
                SaleHelper::updateCurrentAcountsAndCommissions($model);
            } else if (!$model->to_check && !$model->checked) {
                // Venta de mostrador: sin cuenta corriente que rehacer, pero la comisión del
                // vendedor sale de los precios de los renglones (ros_mar, golonorte, truvari).
                SaleHelper::actualizar_comisiones($model);
            }

            /*
             * Puntos para clientes. Cambiar los precios de los renglones cambia el monto base de la
             * venta, así que los puntos que otorgó dejaron de ser los que corresponden.
             *
             * 🔴 VA EXPLÍCITO Y NO POR REBOTE. Una venta de cuenta corriente se reconciliaba igual
             * porque `updateCurrentAcountsAndCommissions()` termina tocando la cuenta y el enganche
             * de `CurrentAcountPagoHelper::init()` la agarra de paso; una venta de MOSTRADOR no
             * pasa por ninguna cuenta corriente y se quedaba con el `monto_base` y los puntos
             * viejos para siempre. Depender del rebote es depender de un camino que la mitad de las
             * ventas no recorre.
             *
             * Es idempotente y sale sin tocar la base si el comercio no tiene el módulo.
             */
            PuntosAcumulacionHelper::reconciliar_venta($model);

            DB::commit();

        } catch (\Throwable $e) {

            DB::rollBack();

            if ($e instanceof \Illuminate\Validation\ValidationException && isset($e->errors()['cobro_al_vender'])) {
                $errores = $e->errors();
                return response()->json([
                    'message' => $errores['cobro_al_vender'][0],
                    'errors' => $errores,
                    'cobro_al_vender_invalido' => true,
                ], 422);
            }

            if ($e instanceof \Illuminate\Validation\ValidationException && isset($e->errors()['cuenta_corriente'])) { throw $e; }

            // Capturada para poder hacer rollback: sin report() no llegaría al reporter de errores
            // (APRENDER_NO_PARCHEAR: "excepción capturada que nunca llega al reporter").
            report($e);

            return response()->json(['error' => true], 500);
        }

        // $this->sendAddModelNotification('Sale', $id);
        return response()->json(['model' => $this->fullModel('Sale', $id)], 200);
        });
    }

    /**
     * Envía el comprobante de la venta al cliente por el agente de WhatsApp (grupo 137,
     * Prompt 05). Camino manual: lo llama el botón del modal de Ventas (Prompt 06). Con la
     * ventana de 24 h abierta manda el PDF directo por `send_document`; cerrada, usa la
     * plantilla `cc_cli_comprobante`. Ante cualquier condición esperable (sin teléfono, sin
     * configuración, plantilla no aprobada) responde 422 con un código controlado para que
     * el front lo muestre, en vez de un 500 genérico.
     *
     * @param  int  $id
     * @return \Illuminate\Http\JsonResponse
     */
    function send_whatsapp_agent($id) {
        $sale = Sale::where('id', $id)
            ->where('user_id', $this->userId())
            ->first();

        if (is_null($sale)) {
            return response()->json(['message' => 'Venta no encontrada.'], 404);
        }

        $sender_service = new SaleWhatsappSenderService();

        try {
            // Empleado autenticado (sin resolver al owner) que efectivamente disparó el envío manual.
            $message = $sender_service->send_sale($sale, $this->userId(false));

            return response()->json(['model' => $this->fullModel('WhatsappChatMessage', $message->id)], 201);
        } catch (SaleWhatsappSendException $e) {
            return response()->json(['code' => $e->error_code(), 'message' => $e->getMessage()], 422);
        }
    }

    function pdf(Request $request, $id) {
        $sale = Sale::find($id);

        /**
         * find() devuelve null si el id no existe o si la venta se borró entre que se abrió la
         * pantalla y se apretó imprimir. Sin esta guarda el null viaja hasta el constructor del
         * PDF, que lo desreferencia en su primera línea (User::find($sale->user_id)) y el cliente
         * recibe un 500 con stack trace en vez de un 404. Paso en produccion el 1/8/2026 en unicas.
         */
        if (is_null($sale)) {
            abort(404);
        }

        // SaleHelper::setPrinted($this, $sale, $confirmed, $user);
        $origin = $request->query('origin');
        $profile_id = $request->query('pdf_column_profile_id');
        $afip_ticket_id = $request->query('afip_ticket_id');

        /**
         * Capa de seguridad: si el request viene de la tienda, exige un token de un solo uso válido
         * emitido por tienda-api tras validar sesión y propiedad de la venta.
         */
        if ($origin === 'tienda') {
            $token = $request->query('token');
            $access = null;
            if (!empty($token)) {
                $access = \App\Models\SalePdfAccessToken::where('token', $token)
                    ->where('sale_id', $id)
                    ->whereNull('used_at')
                    ->where('expires_at', '>', now())
                    ->first();
            }
            if (!$access) {
                abort(403);
            }
            $access->used_at = now();
            $access->save();

            /**
             * Detección automática de factura: si la venta tiene un afip_ticket con CAE, se imprime la factura.
             */
            if (empty($afip_ticket_id)) {
                $afip_ticket = null;
                if ($sale) {
                    $afip_ticket = $sale->afip_tickets()
                        ->whereNotNull('cae')
                        ->orderBy('id', 'asc')
                        ->first();
                }
                if ($afip_ticket) {
                    $afip_ticket_id = $afip_ticket->id;
                }
            }
        }

        /**
         * Opción «nombres extendidos» (ticket 205, misión 76): si el dueño la prendió, el PDF de la venta
         * (interno o fiscal) sale con cliente + tipo + número. Apagada, se sigue por el camino de siempre.
         */
        if (SalePdfFileNameHelper::extended_names_enabled($sale->user_id)) {
            SalePdfFileNameHelper::emit_sale_pdf_with_extended_name($sale, $profile_id, $afip_ticket_id, $origin);
            return;
        }

        /**
         * Nombre sugerido del PDF (ticket 205): null = el nombre de siempre (opción apagada, venta
         * fiscal o fuera de alcance); con texto, el PDF sale inline con «Cliente - Venta N.pdf».
         */
        $suggested_file_name = SalePdfFileNameHelper::suggested_file_name($sale, $afip_ticket_id);

        /**
         * Diseño de PDF armado con cajas (misión diseno-pdf-configurable, 1/10/2026): el perfil se
         * resuelve con las MISMAS reglas que NewSalePdf y, SOLO si tiene `page_layout`, la venta
         * sale con SaleLayoutPdf. Sin diseño (todos los perfiles hasta que alguien diseña uno), o si
         * el diseño falla al dibujarse (`try_render()` devuelve null y deja el error en el log),
         * sale el PDF de siempre sin ningún cambio: este link lo abre también el cliente final.
         */
        $perfil_con_diseno = SaleLayoutPdf::perfil_con_diseno($sale, $profile_id, $afip_ticket_id, $origin);

        if (! is_null($perfil_con_diseno)) {
            $pdf = SaleLayoutPdf::try_render($sale, $perfil_con_diseno, $afip_ticket_id);

            if ($pdf) {
                if (is_null($suggested_file_name)) {
                    $pdf->emit();
                } else {
                    // Mismo PDF, con el nombre sugerido nuevo.
                    SalePdfFileNameHelper::send_inline_pdf($pdf->Output('S'), $suggested_file_name);
                    return;
                }
            }
        }

        if (is_null($suggested_file_name)) {
            $pdf = new NewSalePdf($sale, $profile_id, $afip_ticket_id, $origin);
        } else {
            // El último argumento (false) arma el PDF sin emitirlo; se emite con el nombre nuevo.
            $pdf = new NewSalePdf($sale, $profile_id, $afip_ticket_id, $origin, false);
            SalePdfFileNameHelper::send_inline_pdf($pdf->Output('S'), $suggested_file_name);
            return;
        }
    }

    function afipTicketA4Pdf(Request $request, $id) {
        $afip_ticket = AfipTicket::find($id);

        if (is_null($afip_ticket)) {
            abort(404);
        }

        $profile_id = $request->query('pdf_column_profile_id');

        // Nombres extendidos (ticket 205, misión 76): factura con receptor + tipo + número, sin emitir de más.
        if (!is_null($afip_ticket->sale) && SalePdfFileNameHelper::extended_names_enabled($afip_ticket->sale->user_id)) {
            $pdf = new SaleAfipTicketPdf($afip_ticket, $profile_id, false);
            SalePdfFileNameHelper::send_pdf($pdf->Output('S'), SalePdfFileNameHelper::fiscal_file_name($afip_ticket, $afip_ticket->sale));
            return;
        }

        $pdf = new SaleAfipTicketPdf($afip_ticket, $profile_id);
    }

    function deliveredArticlesPdf($id) {
        $sale = Sale::find($id);

        if (is_null($sale)) {
            abort(404);
        }

        $pdf = new SaleDeliveredArticlesPdf($sale);
    }

    function saleTicketPdf($sale_id) {
        $sale = Sale::find($sale_id);

        if (is_null($sale)) {
            abort(404);
        }

        // Nombres extendidos (ticket 205, misión 76): «Cliente - Venta N.pdf» sin emitir de más.
        if (SalePdfFileNameHelper::extended_names_enabled($sale->user_id)) {
            $pdf = new SaleTicketPdf($sale, null, false);
            SalePdfFileNameHelper::send_pdf($pdf->Output('S'), SalePdfFileNameHelper::internal_sale_file_name($sale));
            return;
        }

        $pdf = new SaleTicketPdf($sale);
    }

    function afipTicketPdf($afip_ticket_id) {
        $afip_ticket = AfipTicket::find($afip_ticket_id);

        if (is_null($afip_ticket)) {
            abort(404);
        }

        // Nombres extendidos (ticket 205, misión 76): factura con receptor + tipo + número.
        if (!is_null($afip_ticket->sale) && SalePdfFileNameHelper::extended_names_enabled($afip_ticket->sale->user_id)) {
            $pdf = new SaleTicketPdf($afip_ticket->sale, $afip_ticket, false);
            SalePdfFileNameHelper::send_pdf($pdf->Output('S'), SalePdfFileNameHelper::fiscal_file_name($afip_ticket, $afip_ticket->sale));
            return;
        }

        $pdf = new SaleTicketPdf($afip_ticket->sale, $afip_ticket);
    }

    function ticketRaw($id) {
        $sale = Sale::find($id);
        new SaleTicketRaw($sale);
    }

    function caja() {
        $caja = CajaHelper::getCaja($this);
        return response()->json(['caja' => $caja], 200);
    }

    function charts($from, $until) {
        $charts = SaleChartHelper::getCharts($this, $from, $until);
        return response()->json(['charts' => $charts], 200);
    }

    /**
     * Las ventas sin cobrar, agrupadas por cliente, para el modulo de alertas.
     *
     * El umbral de antiguedad en dias sale de la cascada por rol de siempre (dueño ->
     * administradores, empleado con columna propia -> la suya, admin sin columna propia ->
     * administradores). Desde esta mision se le puede pasar un `?dias=N` por query string: si
     * viene y es valido, PISA el resultado de la cascada. Sin `dias` en el query string el
     * endpoint se comporta exactamente como antes.
     *
     * @param \Illuminate\Http\Request $request Puede traer `dias` por query string.
     * @return \Illuminate\Http\JsonResponse
     */
    function ventas_sin_cobrar(Request $request) {

        $owner = $this->user();

        $user = $this->user(false);

        $dias = $owner->dias_alertar_empleados_ventas_no_cobradas;

        if ($this->is_owner()) {
            $dias = $owner->dias_alertar_administradores_ventas_no_cobradas;
        } else if ($this->is_admin() && is_null($user->dias_alertar_empleados_ventas_no_cobradas)) {
            $dias = $owner->dias_alertar_administradores_ventas_no_cobradas;
        } else if (!is_null($user->dias_alertar_empleados_ventas_no_cobradas)) {
            $dias = $user->dias_alertar_empleados_ventas_no_cobradas;
        }

        // El input del usuario pisa la cascada, no la reemplaza: si no vino (o vino basura),
        // `dias_del_input()` devuelve null y queda el $dias que resolvio la cascada de arriba.
        $dias_input = VentasSinCobrarHelper::dias_del_input($request->query('dias'));

        if (!is_null($dias_input)) {
            $dias = $dias_input;
        }

        $ver_solo_las_ventas_suyas = true;

        if ($this->is_owner()) {
            $ver_solo_las_ventas_suyas = false;
        } else if ($user->ver_alertas_de_todos_los_empleados) {
            $ver_solo_las_ventas_suyas = false;
        }

        // El recorte vive ahora en el helper: una sola implementacion de la query, compartida
        // con el recordatorio de cobro por WhatsApp. Es la misma de siempre, extraida tal cual.
        $employee_id = null;

        if ($ver_solo_las_ventas_suyas) {
            $employee_id = $user->id;
        }

        $sales = VentasSinCobrarHelper::query_de_ventas($this->userId(), $employee_id, $dias);

        // Log::info('ventas_sin_cobrar de hace '.$dias.' dias');
        // Log::info('ver_solo_las_ventas_suyas: '.$ver_solo_las_ventas_suyas);

        $sales = $sales->with('client.credit_accounts', 'employee', 'current_acount')
                        ->orderBy('created_at', 'DESC')
                        ->get();

        $clients = VentasSinCobrarHelper::ordenar_por_clientes($sales);

        return response()->json(['models' => $clients], 200);
    }

    /**
     * Marca una venta como terminada (la lógica vive en SaleHelper::marcar_como_terminada).
     * 404 si no existe o es de otro comercio; 201 con `ya_estaba_terminada` si ya lo estaba (mismo código que siempre);
     * 201 con la venta cuando se terminó recién.
     *
     * @param  int  $sale_id
     * @return \Illuminate\Http\JsonResponse
     */
    function set_terminada($sale_id) {
        $resultado = SaleHelper::marcar_como_terminada($sale_id, $this->userId(), $this->userId(false));

        if ($resultado['resultado'] == 'no_existe') {
            return response()->json(['message' => 'La venta no existe o ya fue eliminada.'], 404);
        }

        if ($resultado['resultado'] == 'ya_terminada') {
            return response()->json([
                'sale'                => $this->fullModel('Sale', $sale_id),
                'ya_estaba_terminada' => true,
                'message'             => 'La venta N° ' . $resultado['num'] . ' ya estaba marcada como terminada.',
            ], 201);
        }

        return response()->json(['sale' => $this->fullModel('Sale', $sale_id)], 201);
    }

    /*
     * nota_credito_afip() se eliminó el 24/8/2026 (tanda correctivos 2408, ítem 16) junto
     * con SaleNotaCreditoAfipHelper y su ruta: era la NC vieja, y su único consumidor era
     * BtnNotaCredito2.vue, que no estaba importado por ningún componente de la SPA. El
     * camino vigente de la NC facturada es DevolucionesController + AfipNotaCreditoHelper.
     */

    function clear_actualizandose_por($sale_id) {
        $sale = Sale::find($sale_id);
        /**
         * find() devuelve null si la venta ya no existe (borrada, o el id quedo viejo en el
         * frontend). Sin esta guarda, escribir sobre $sale null tira "Creating default object
         * from empty value" y el frontend lo muestra como "Error al limpiar venta" -- confirmado
         * en produccion (Tiju, 12/9/2026, sale_id inexistente). Si no existe, el objetivo de la
         * llamada (que ese id no quede marcado como en edicion) ya esta cumplido de hecho.
         */
        if (!is_null($sale)) {
            $sale->actualizandose_por_id = null;
            $sale->timestamps = false;
            $sale->save();
        }
        return response(null, 200);

    }

    /**
     * Guarda de los cuatro Excel de ventas: solo el dueño o un administrador puede exportar.
     *
     * Devuelve el 403 listo para retornar, o null si puede seguir. Es lo que la pantalla ya
     * prometia (`is_admin` en `Total.vue` esconde los botones) y que el servidor no exigia
     * (mision alcance-de-ventas-caminos-faltantes, 16/10/2026). La regla vive en
     * `ListadoVentasHelper::puede_exportar()` y es null-safe: sin usuario de sesion tambien es 403.
     *
     * @return \Illuminate\Http\JsonResponse|null
     */
    private function respuesta_si_no_puede_exportar()
    {
        if (ListadoVentasHelper::puede_exportar()) {
            return null;
        }

        return response()->json(['message' => ListadoVentasHelper::MENSAJE_SIN_PERMISO_PARA_EXPORTAR], 403);
    }

    function excel_export($from_date, $until_date = null) {

        $denegado = $this->respuesta_si_no_puede_exportar();

        if (!is_null($denegado)) {
            return $denegado;
        }

        $models = Sale::where('user_id', $this->userId())
                        /** Excluye ventas contenedoras de facturación del export Excel. */
                        ->soloVentasReales()
                        /*
                         * Solo las ventas del módulo Ventas (terminadas y sin estado), igual que
                         * el listado. Ruta GET vieja de routes/web.php, sin consumidor en la SPA
                         * desde el prompt 287, pero con el mismo defecto que el Excel de la
                         * pantalla: va con el mismo criterio para que nadie la reviva sumando
                         * ventas sin terminar (5/10/2026, ver Sale::scopeDelModuloVentas()).
                         */
                        ->delModuloVentas()
                        ->orderBy('created_at', 'DESC');

        if (!is_null($from_date)) {

            /* Mismo criterio de fechado que el listado y que los demas reportes (ver el scope). */
            $models = $models->enRangoDeFechas($from_date, $until_date, $this->userId());

        }
        $models = $models->get();

        return Excel::download(new SalesFullExport($models), 'ventas_'.date_format(Carbon::now(), 'd-m-y').'.xlsx');

    }

    function excel_breakdown_export($from_date, $until_date = null) {

        $denegado = $this->respuesta_si_no_puede_exportar();

        if (!is_null($denegado)) {
            return $denegado;
        }

        $models = Sale::where('user_id', $this->userId())
                        /** Excluye ventas contenedoras de facturación del export desglosado. */
                        ->soloVentasReales()
                        /* Mismo criterio que excel_export(): solo las ventas del módulo Ventas. */
                        ->delModuloVentas()
                        ->with(['articles', 'client', 'employee'])
                        ->orderBy('created_at', 'DESC');

        if (!is_null($from_date)) {

            /* Mismo criterio de fechado que el listado y que los demas reportes (ver el scope). */
            $models = $models->enRangoDeFechas($from_date, $until_date, $this->userId());

        }
        $models = $models->get();

        return Excel::download(new SalesBreakdownExport($models), 'ventas_desglosado_'.date_format(Carbon::now(), 'd-m-y').'.xlsx');

    }

    function etiqueta_envio(Request $request, $sale_id) {
        $sender_id = $request->query('sale_sender_info_id');
        if ($sender_id === null || $sender_id === '') {
            abort(404, 'Falta sale_sender_info_id');
        }

        $sale = Sale::where('user_id', $this->userId())
            ->where('id', $sale_id)
            ->with(['client.location.provincia', 'sale_delivery_info'])
            ->first();

        if (is_null($sale)) {
            abort(404);
        }

        $sender = SaleSenderInfo::where('user_id', $this->userId())
            ->where('id', $sender_id)
            ->first();

        if (is_null($sender)) {
            abort(404);
        }

        new EtiquetaEnvioPdf($sale, $sender);
    }

    /**
     * Guarda el remitente elegido para recordarlo en la próxima etiqueta.
     *
     * @param Request $request Body opcional: sale_sender_info_id (nullable para limpiar).
     * @param int|string $sale_id Id de venta.
     * @return \Illuminate\Http\JsonResponse
     */
    function update_etiqueta_sender(Request $request, $sale_id)
    {
        $sale = Sale::where('user_id', $this->userId())
            ->where('id', $sale_id)
            ->first();

        if (is_null($sale)) {
            return response()->json(['error' => true, 'message' => 'Venta no encontrada'], 404);
        }

        $sale->sale_sender_info_id = $request->input('sale_sender_info_id');
        $sale->save();

        return response()->json(['model' => $this->fullModel('Sale', $sale_id)], 200);
    }

    /**
     * Upsert de datos de envío para la etiqueta (SaleDeliveryInfo 1:1).
     * Solo ventas del usuario actual (owner).
     *
     * `address` (calle y número del destinatario) se guarda SOLO si el request trae la clave: un SPA
     * anterior a la misión etiqueta-envio-direccion (PWA con caché, el otro frente) no la manda, y
     * no puede borrar una dirección que ya se cargó. Mandarla vacía sí la limpia (la etiqueta vuelve
     * a usar el domicilio del cliente).
     *
     * @param Request $request Campos: first_name, last_name, phone, dni, cuit, address, locality, province, postal_code, email (opcionales).
     * @param int|string $sale_id Id de la venta.
     * @return \Illuminate\Http\JsonResponse Venta completa con sale_delivery_info.
     */
    function update_delivery_info(Request $request, $sale_id)
    {
        $sale = Sale::where('user_id', $this->userId())
            ->where('id', $sale_id)
            ->first();

        if (is_null($sale)) {
            return response()->json(['error' => true, 'message' => 'Venta no encontrada'], 404);
        }

        $campos = [
            'first_name' => $request->input('first_name'),
            'last_name' => $request->input('last_name'),
            'phone' => $request->input('phone'),
            'dni' => $request->input('dni'),
            'cuit' => $request->input('cuit'),
            'locality' => $request->input('locality'),
            'province' => $request->input('province'),
            'postal_code' => $request->input('postal_code'),
            'email' => $request->input('email'),
        ];

        /** Sin la clave no se toca la dirección guardada (compatibilidad con el SPA viejo). */
        if ($request->exists('address')) {
            $campos['address'] = $request->input('address');
        }

        SaleDeliveryInfo::updateOrCreate(
            ['sale_id' => $sale->id],
            $campos
        );

        return response()->json(['model' => $this->fullModel('Sale', $sale_id)], 200);
    }

    /**
     * Cambia o agrega SÓLO el cliente de una venta ya cobrada de contado (misión
     * venta-cobrada-cambiar-cliente). Toda la regla vive en CambioDeClienteDeVentaCobradaHelper.
     *
     * @param Request $request Campo: client_id (el cliente al que se pasa la venta).
     * @param int|string $sale_id Id de la venta.
     * @return \Illuminate\Http\JsonResponse 200 {model}; 404 {message}; 409/422 con el rechazo del helper.
     */
    function update_client(Request $request, $sale_id)
    {
        return \App\Http\Controllers\Helpers\Afip\CandadoDeFacturaHelper::ventas([$sale_id], function () use ($request, $sale_id) {

            $sale = Sale::where('user_id', $this->userId())
                ->where('id', $sale_id)
                ->first();

            if (is_null($sale)) {

                return response()->json(['message' => 'La venta no existe o ya fue eliminada.'], 404);
            }

            $rechazo = \App\Http\Controllers\Helpers\sale\CambioDeClienteDeVentaCobradaHelper::motivo($sale, $request->client_id);

            if (!is_null($rechazo)) {

                return response()->json($rechazo['body'], $rechazo['status']);
            }

            \App\Http\Controllers\Helpers\sale\CambioDeClienteDeVentaCobradaHelper::cambiar($sale, \App\Models\Client::find((int) $request->client_id), $this);

            return response()->json(['model' => $this->fullModel('Sale', $sale->id)], 200);
        });
    }

    /**
     * El ticket de comandera de la venta armado con un diseño de ticket (misión
     * diseno-ticket-comandera, 9/10/2026, contrato §3.6): los bytes ESC/POS en base64 que el Ticket
     * 2.0 manda a la impresora, o el texto para la vista previa del diseñador (`formato=texto`).
     *
     * GET api/sale/{sale_id}/ticket-comandera?pdf_column_profile_id=&afip_ticket_id=&formato=
     *
     * 404 si la venta no es del dueño (mismo criterio que ticket_logo_raster()); 422 si el perfil
     * pedido no es un ticket de venta del dueño. La lógica vive en SaleTicketComanderaHelper.
     *
     * @param int                      $sale_id
     * @param \Illuminate\Http\Request $request
     * @return \Illuminate\Http\JsonResponse
     */
    function ticket_comandera($sale_id, Request $request)
    {
        $sale = Sale::where('user_id', $this->userId())
            ->where('id', $sale_id)
            ->first();

        if (is_null($sale)) {
            return response()->json(['error' => true, 'message' => 'Venta no encontrada'], 404);
        }

        $resultado = SaleTicketComanderaHelper::responder(
            $sale,
            $this->userId(),
            $request->query('pdf_column_profile_id'),
            $request->query('afip_ticket_id'),
            $request->query('formato')
        );

        return response()->json($resultado['body'], $resultado['status']);
    }

    /**
     * Bytes ESC/POS (`GS v 0`) del logo del negocio para el header del Ticket 2.0.
     *
     * Mismo criterio de resolución que el logo del PDF: `AfipPdfHelper::resolve_logo_url()`
     * (sucursal de la venta primero, negocio como fallback) — es el único lugar del código
     * que decide de dónde sale el logo, no se duplica ese if acá. La conversión a bitmap la
     * hace `SaleTicketRasterHelper`, en el backend, porque el navegador no puede leer los
     * píxeles de una imagen de otro origen sin CORS habilitado.
     *
     * @param int|string $sale_id Id de la venta del usuario autenticado.
     * @param Request $request Query: ancho_mm (opcional, default 80).
     * @return \Illuminate\Http\JsonResponse {has_logo: false} o {has_logo: true, raster_base64}.
     */
    function ticket_logo_raster($sale_id, Request $request)
    {
        $sale = Sale::where('user_id', $this->userId())
            ->where('id', $sale_id)
            ->first();

        if (is_null($sale)) {
            return response()->json(['error' => true, 'message' => 'Venta no encontrada'], 404);
        }

        /*
         * Acotado a un rango real de comandera (20-120mm). Sin este clamp, un ancho_mm
         * absurdo (un bug del front, o un request directo al endpoint) llega crudo hasta
         * el canvas de GD del helper y puede pedir un lienzo de gigabytes -- un fatal de
         * memoria que ni el try/catch del helper puede atrapar. Hallazgo de la revision
         * independiente de la mision ticket-2-logo-header, 21/9/2026.
         */
        $ancho_mm = max(20, min(120, (int) $request->input('ancho_mm', 80)));
        $user = UserHelper::getFullModel();
        $logo_url = AfipPdfHelper::resolve_logo_url($sale->address, $user);

        if (is_null($logo_url)) {
            return response()->json(['has_logo' => false]);
        }

        $raster = SaleTicketRasterHelper::build_ticket_logo_raster($logo_url, $ancho_mm);

        if (is_null($raster)) {
            return response()->json(['has_logo' => false]);
        }

        return response()->json([
            'has_logo' => true,
            'raster_base64' => base64_encode($raster),
        ]);
    }

    /**
     * Encola el mismo correo de notificación de venta que al crear el registro (ComercioCityMailHelper::new_sale).
     * Requiere cliente con email válido. Marca send_mail en la venta para alinear el listado con el distintivo de correo.
     *
     * @param int|string $sale_id Id de la venta del usuario autenticado.
     * @return \Illuminate\Http\JsonResponse Venta completa vía fullModel o error 404/422.
     */
    function send_client_mail($sale_id)
    {
        if (!UserHelper::hasExtencion('enviar_mail_a_clientes')) {
            return response()->json(['error' => true, 'message' => 'No autorizado'], 403);
        }

        /** Venta propia del usuario actual (mismo criterio que update_delivery_info). */
        $sale = Sale::where('user_id', $this->userId())
            ->where('id', $sale_id)
            ->first();

        if (is_null($sale)) {
            return response()->json(['error' => true, 'message' => 'Venta no encontrada'], 404);
        }

        /** Validación + encolado + persistencia send_mail (misma lógica que el envío masivo por id). */
        $error_message = $this->try_queue_sale_client_mail($sale);
        if ($error_message !== null) {
            return response()->json(['error' => true, 'message' => $error_message], 422);
        }

        return response()->json(['model' => $this->fullModel('Sale', $sale_id)], 200);
    }

    /**
     * Encola el correo de notificación para cada venta indicada (ids únicos del usuario actual).
     * Las que fallen (sin cliente, mail inválido, etc.) se listan en failures sin abortar el resto.
     *
     * Request body: sale_ids (array de enteros).
     *
     * @param Request $request
     * @return \Illuminate\Http\JsonResponse models: fullModel por cada éxito; failures: { sale_id, message }[]
     */
    function send_client_mail_bulk(Request $request)
    {
        if (!UserHelper::hasExtencion('enviar_mail_a_clientes')) {
            return response()->json(['error' => true, 'message' => 'No autorizado'], 403);
        }

        /** Lista de ids enviada desde el SPA (selección múltiple en listado de ventas). */
        $ids = $request->input('sale_ids');
        if (!is_array($ids)) {
            return response()->json(['error' => true, 'message' => 'sale_ids debe ser un array'], 422);
        }

        /** Normaliza a enteros positivos y elimina duplicados. */
        $sale_ids = [];
        foreach ($ids as $raw) {
            $id = (int) $raw;
            if ($id > 0) {
                $sale_ids[] = $id;
            }
        }
        $sale_ids = array_values(array_unique($sale_ids));

        if (count($sale_ids) === 0) {
            return response()->json(['error' => true, 'message' => 'Indique al menos una venta'], 422);
        }

        /** Ventas del usuario: una query por id (volumen típico de selección manual es bajo). */
        $user_id = $this->userId();
        $models = [];
        $failures = [];

        foreach ($sale_ids as $sale_id) {
            $sale = Sale::where('user_id', $user_id)
                ->where('id', $sale_id)
                ->first();

            if (is_null($sale)) {
                $failures[] = [
                    'sale_id' => $sale_id,
                    'message' => 'Venta no encontrada',
                ];
                continue;
            }

            $error_message = $this->try_queue_sale_client_mail($sale);
            if ($error_message !== null) {
                $failures[] = [
                    'sale_id' => $sale_id,
                    'message' => $error_message,
                ];
                continue;
            }

            $models[] = $this->fullModel('Sale', $sale_id);
        }

        return response()->json([
            'models' => $models,
            'failures' => $failures,
        ], 200);
    }

    /**
     * Encola ComercioCityMailHelper::new_sale para una venta ya resuelta al usuario.
     *
     * @param Sale $sale Instancia persistida (user_id ya verificado en el llamador).
     * @return string|null Mensaje de error para API/toast, o null si se encoló el mail y se guardó send_mail.
     */
    protected function try_queue_sale_client_mail(Sale $sale): ?string
    {
        $sale->loadMissing('client', 'user', 'moneda');

        /** Cliente obligatorio para destinatario del correo. */
        $client = $sale->client;
        if (!$client) {
            return 'La venta no tiene cliente asociado';
        }

        /** Email del cliente: mismo criterio que el helper (vacío o inválido → no envío). */
        $email_raw = $client->email;
        if ($email_raw === null || trim((string) $email_raw) === '') {
            return 'El cliente no tiene correo electrónico';
        }

        $email = trim((string) $email_raw);
        if (filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            return 'Correo del cliente no válido';
        }

        /** Igual que en store() tras commit: notificación estándar de nueva venta (no modo "actualizada"). */
        ComercioCityMailHelper::new_sale($sale, false, true);

        /** Persiste el flag para que el listado muestre el mismo estado que el checkbox / badge de envío. */
        $sale->send_mail = true;
        $sale->save();

        return null;
    }

    function unidades_entregadas(Request $request, $sale_id) {
        $sale = Sale::find($sale_id);

        // Una venta por remitos (a3a) se entrega con Remitos, no con el acopio.
        $motivo_remitos = DeliveryNoteSaleGuardHelper::motivo_por_el_que_no_hay_acopio($sale);

        if (!is_null($motivo_remitos)) {
            return response()->json(['message' => $motivo_remitos], 422);
        }

        AcopioHelper::set_delivered_amount($sale, $request->articles);

        return response()->json(['model' => $this->fullModel('Sale', $sale_id)], 200);
    }

    function cerrar_venta($id) {
        $sale = Sale::find($id);
        $sale->is_cerrada = 1;
        $sale->save();
        return response()->json(['model' => $this->fullModel('Sale', $id)], 200);
    }

    /**
     * Lista las ventas de un cliente que son elegibles para ser consolidadas.
     * Respeta los mismos filtros que el usuario aplicaría manualmente.
     *
     * Query params:
     *   - client_id (requerido)
     *   - from (opcional, Y-m-d)
     *   - until (opcional, Y-m-d)
     *
     * @param  Request $request
     * @return \Illuminate\Http\JsonResponse
     */
    function ventasPorConsolidar(Request $request) {
        /** Ventas elegibles: terminadas, sin CAE, sin consolidación previa, del cliente indicado. */
        $ventas = ConsolidarFacturacionHelper::ventas_por_consolidar(
            (int) $request->client_id,
            $this->userId(),
            $request->from,
            $request->until
        );

        return response()->json(['models' => $ventas], 200);
    }

    /**
     * Crea la venta consolidada para facturación agrupando las ventas indicadas
     * y dispara el comprobante AFIP sobre ella.
     *
     * Request body esperado:
     *   - client_id                  (int, requerido)
     *   - sale_ids                   (array de ints, requerido)
     *   - afip_information_id        (int, requerido)
     *   - afip_tipo_comprobante_id   (int, requerido)
     *   - agrupar_items              (bool, opcional, default false)
     *   - afip_fecha_emision         (string Y-m-d, opcional)
     *   - forma_de_pago              (string, opcional)
     *   - permiso_existente          (string, opcional)
     *   - incoterms                  (string, opcional)
     *
     * NO se acepta `monto_a_facturar`: por decision de Lucas del 20/8/2026, si se consolidan
     * varias ventas en una sola factura no se puede informar ningun importe personalizado.
     * `ConsolidarFacturacionHelper::build_afip_ticket_data()` lo fuerza a null y lo loguea.
     *
     * @param  Request $request
     * @return \Illuminate\Http\JsonResponse
     */
    function vistaPreviaConsolidarFacturacion(Request $request) {
        try {
            return response()->json(ConsolidarFacturacionHelper::vista_previa(
                (array) $request->sale_ids,
                (int) $request->client_id,
                $this->userId()
            ));
        } catch (\Exception $e) {
            return response()->json(['error' => true, 'message' => $e->getMessage()], 422);
        }
    }

    function consolidarFacturacion(Request $request) {
        try {
            /** Construye el array de datos AFIP extra a partir del request. */
            $afip_data = [
                'afip_fecha_emision'             => $request->afip_fecha_emision,
                'forma_de_pago'                  => $request->forma_de_pago,
                'permiso_existente'              => $request->permiso_existente,
                'incoterms'                      => $request->incoterms,
                'firma_vista_previa'              => $request->firma_vista_previa,
            ];

            /** Llamada con argumentos posicionales (compatible con PHP 7.3; los nombres solo existen desde PHP 8.0). */
            $venta_consolidada = ConsolidarFacturacionHelper::consolidar(
                (array) $request->sale_ids,
                (int) $request->client_id,
                $this->userId(),
                (int) $request->afip_information_id,
                (int) $request->afip_tipo_comprobante_id,
                (bool) ($request->agrupar_items ?? false),
                $afip_data,
                true
            );

            return response()->json(['model' => $this->fullModel('Sale', $venta_consolidada->id)], 201);

        } catch (\Throwable $e) {
            $mensaje = $e instanceof \Illuminate\Validation\ValidationException
                ? ($e->errors()['facturacion'][0] ?? $e->errors()['message'][0] ?? $e->getMessage())
                : $e->getMessage();
            Log::error('consolidarFacturacion error: ' . $mensaje);
            return response()->json(['error' => true, 'message' => $mensaje], 422);
        }
    }

    /**
     * Normaliza el campo opcional de días hasta alertar cobro sin pagar (vender).
     * Si la clave no viene en el request, devuelve null (solo tiene sentido en store cuando no existe la clave).
     * Valores vacíos o null explícito => sin umbral personalizado (usa reglas globales en alertas).
     *
     * @param Request $request Request con posible `dias_alerta_venta_no_cobrada_personalizado`.
     * @return int|null Entero >= 0 o null.
     */
    protected function normalized_dias_alerta_venta_no_cobrada_personalizado(Request $request)
    {
        if (!$request->exists('dias_alerta_venta_no_cobrada_personalizado')) {
            return null;
        }
        $raw_value = $request->input('dias_alerta_venta_no_cobrada_personalizado');
        if ($raw_value === '' || $raw_value === null) {
            return null;
        }

        return max(0, (int) $raw_value);
    }

    /**
     * Export Excel de ventas fidedigno a la pantalla (botón "Excel").
     * Recibe el estado completo del filtro por POST y reconstruye el set completo.
     * Solo dueño o administrador: cualquier otro usuario recibe 403 (respuesta_si_no_puede_exportar).
     *
     * @param Request $request
     * @return \Symfony\Component\HttpFoundation\BinaryFileResponse|\Illuminate\Http\JsonResponse
     */
    function excel_export_view(Request $request)
    {
        $denegado = $this->respuesta_si_no_puede_exportar();

        if (!is_null($denegado)) {
            return $denegado;
        }

        $models = $this->resolve_sales_for_export($request);

        return Excel::download(
            new SalesFullExport($models),
            'ventas_'.date_format(Carbon::now(), 'd-m-y').'.xlsx'
        );
    }

    /**
     * Export Excel desglosado por artículo, fidedigno a la pantalla (botón "Excel full").
     * Solo dueño o administrador: cualquier otro usuario recibe 403 (respuesta_si_no_puede_exportar).
     *
     * @param Request $request
     * @return \Symfony\Component\HttpFoundation\BinaryFileResponse|\Illuminate\Http\JsonResponse
     */
    function excel_breakdown_export_view(Request $request)
    {
        $denegado = $this->respuesta_si_no_puede_exportar();

        if (!is_null($denegado)) {
            return $denegado;
        }

        $models = $this->resolve_sales_for_export($request);

        return Excel::download(
            new SalesBreakdownExport($models),
            'ventas_desglosado_'.date_format(Carbon::now(), 'd-m-y').'.xlsx'
        );
    }

    /**
     * Reconstruye el conjunto COMPLETO de ventas que corresponde a lo que el usuario ve en pantalla.
     * - Si hay filtro de columnas activo: reusa el mismo motor de búsqueda que /api/search/sale,
     *   completo (sin paginar) y con withAll(), pasando por SearchController. Esta rama NO filtra
     *   `terminada` ni `sale_status_id`, porque la pantalla filtrada tampoco lo hace: muestra el
     *   resultado de /api/search/sale tal cual, menos lo que saca `pasaFilaVenta` (decisión de
     *   Lucas, 5/10/2026: el Excel espeja la pantalla; que la pantalla filtrada muestre ventas sin
     *   terminar quedó como hallazgo aparte).
     * - Si no: las ventas del módulo Ventas (terminadas y sin estado, Sale::scopeDelModuloVentas(),
     *   el mismo criterio que el listado del día) en el rango de fechas, igual que
     *   excel_export/excel_breakdown_export.
     * Después aplica en PHP lo que la pantalla saca en las dos ramas (consolidadas, `to_check` /
     * `checked`), las show options y la pestaña sucursal/empleado (ver apply_view_show_option_filters).
     *
     * @param Request $request
     * @return \Illuminate\Support\Collection
     */
    private function resolve_sales_for_export(Request $request)
    {
        /** Indica si la pantalla tiene el filtro de columnas activo (mismo motor que /api/search/sale). */
        $is_filtered = (boolean) $request->input('is_filtered', false);

        if ($is_filtered) {
            /* Mismo motor de columnas que la pantalla, pero completo (sin paginar) y devolviendo modelos crudos. */
            $search = new SearchController();
            $models = $search->search($request, 'sale', null, 0, false, true);
        } else {
            /** Rango de fechas equivalente al que usan los endpoints GET viejos. */
            $from_date = $request->input('from_date');
            $until_date = $request->input('until_date');

            $query = Sale::where('user_id', $this->userId())
                        /*
                         * 🔴 Terminadas y sin estado, como el listado del día (5/10/2026). Sin esto
                         * el Excel traía también las ventas sin terminar de Depósito / Por entregar
                         * y las de Por estado: en la demo, 9 ventas y $175.890,04 en el Excel contra
                         * 8 y $167.890,04 en pantalla. Ver Sale::scopeDelModuloVentas().
                         */
                        ->delModuloVentas()
                        ->withAll()
                        ->orderBy('created_at', 'DESC');

            /*
             * 🔴 Este sitio NO estaba en la lista original de la mision (que hablaba de tres) y va
             * igual: es el que usa de verdad el boton de Excel de la pantalla de Ventas
             * (POST api/sales/excel/*), mientras que excel_export()/excel_breakdown_export() de mas
             * arriba son las rutas GET viejas de routes/web.php. Dejarlo afuera hacia justo lo que
             * esta mision viene a evitar: el Excel de la pantalla fechando distinto que la pantalla.
             */
            $query = $query->enRangoDeFechas($from_date, $until_date, $this->userId());

            $models = $query->get();
        }

        return $this->apply_view_show_option_filters($models, $request);
    }

    /**
     * Espeja los computed sales y sales_to_show del front (mixins/sale.js): saca lo que
     * `pasaFilaVenta` oculta y aplica sobre la colección las show options (cobradas/sin cobrar,
     * con/sin factura, método de pago) y la pestaña sucursal/empleado.
     * Corre para las dos ramas de resolve_sales_for_export() (con y sin filtro de columnas).
     * - Las ventas consolidadas (contenedoras de facturación) SIEMPRE se excluyen del Excel.
     * - Las ventas en revisión (`to_check` / `checked`) también se excluyen, igual que en pantalla
     *   (`!sale.to_check && !sale.checked`) y que el listado paginado (ListadoVentasHelper::aplicar_base).
     *
     * @param \Illuminate\Support\Collection $models
     * @param Request $request
     * @return \Illuminate\Support\Collection
     */
    private function apply_view_show_option_filters($models, Request $request)
    {
        /** Pestaña de sucursal (nullable: sin filtro por address). */
        $address_id  = $request->input('address_id');
        /** Pestaña "solo dueño" (ventas sin employee_id asignado). */
        $only_owner  = (boolean) $request->input('only_owner', false);
        /** Pestaña de empleado puntual (nullable). */
        $employee_id = $request->input('employee_id');
        /** Show option cobradas / sin cobrar. */
        $cobradas    = $request->input('ventas_cobradas_show_option', 'cobradas-y-no-cobradas');
        /** Show option con / sin factura AFIP. */
        $afip        = $request->input('afip_ticket_show_option', 'con-y-sin-factura');
        /** Show option método de pago (id de CurrentAcountPaymentMethod o 'todos'). */
        $payment     = $request->input('payment_method_show_option', 'todos');

        $self = $this;

        return $models->filter(function ($sale) use ($self, $address_id, $only_owner, $employee_id, $cobradas, $afip, $payment) {

            /* Consolidadas: siempre excluidas del Excel (decisión fija). */
            if ((int) $sale->is_consolidacion_facturacion === 1) {
                return false;
            }

            /*
             * En revisión (`to_check` / `checked`): la pantalla no las muestra en ninguno de los dos
             * modos (`pasaFilaVenta`), así que el Excel tampoco (5/10/2026). Una venta `checked`
             * puede estar además terminada (Depósito la terminó y set_terminada no limpia
             * `checked`): por eso no alcanza con el criterio del módulo de la rama sin filtro, y
             * por eso va acá, que corre también para la rama filtrada.
             */
            if (!empty($sale->to_check) || !empty($sale->checked)) {
                return false;
            }

            /* Pestaña de sucursal. */
            if (!is_null($address_id) && $address_id !== '') {
                if ((int) $sale->address_id !== (int) $address_id) {
                    return false;
                }
            }

            /* Pestaña de empleado (dueño = sin employee_id). */
            if ($only_owner) {
                if (!empty($sale->employee_id)) {
                    return false;
                }
            } else if (!is_null($employee_id) && $employee_id !== '') {
                if ((int) $sale->employee_id !== (int) $employee_id) {
                    return false;
                }
            }

            /* Show option cobradas / no cobradas. */
            if ($cobradas === 'solo-cobradas') {
                if (!$self->venta_cobrada_export($sale)) {
                    return false;
                }
            } else if ($cobradas === 'solo-sin-cobrar') {
                $sin_cobrar = $sale->client_id
                    && $sale->current_acount
                    && $sale->current_acount->status !== 'pagado';
                if (!$sin_cobrar) {
                    return false;
                }
            }

            /* Show option con / sin factura. */
            if ($afip === 'solo-con-factura') {
                if ($sale->afip_tickets->count() === 0) {
                    return false;
                }
            } else if ($afip === 'solo-sin-factura') {
                if ($sale->afip_tickets->count() > 0) {
                    return false;
                }
            }

            /* Show option método de pago. */
            if ($payment !== 'todos') {
                $match = $sale->current_acount_payment_methods->first(function ($pm) use ($payment) {
                    return (string) $pm->id === (string) $payment;
                });
                if (is_null($match)) {
                    return false;
                }
            }

            return true;
        })->values();
    }

    /**
     * Espeja venta_cobrada del front (mixins/generals.js): venta cobrada si no tiene cliente,
     * si está omitida de cuenta corriente, o si su cuenta corriente está 'pagado'.
     *
     * @param Sale $sale
     * @return boolean
     */
    private function venta_cobrada_export($sale)
    {
        if (!$sale->client_id) {
            return true;
        }
        if ($sale->omitir_en_cuenta_corriente) {
            return true;
        }
        if ($sale->current_acount && $sale->current_acount->status === 'pagado') {
            return true;
        }
        return false;
    }
}
