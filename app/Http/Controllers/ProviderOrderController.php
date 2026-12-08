<?php

namespace App\Http\Controllers;

use App\Http\Controllers\CommonLaravel\Helpers\GeneralHelper;
use App\Http\Controllers\CommonLaravel\Helpers\ImportHelper;
use App\Http\Controllers\CommonLaravel\ImageController;
use App\Http\Controllers\Helpers\BackgroundProcessHelper;
use App\Http\Controllers\Helpers\ChequeHelper;
use App\Http\Controllers\Helpers\import_dispatches\ImportDispatchHelper;
use App\Http\Controllers\Helpers\import\article\ImportFailureHandler;
use App\Http\Controllers\Helpers\ProviderOrderHelper;
use App\Http\Controllers\Helpers\SaleHelper;
use App\Http\Controllers\Helpers\currentAcount\CuentaCorrienteLock;
use App\Http\Controllers\Pdf\ProviderOrderPdf;
use App\Http\Controllers\Helpers\providerOrder\FacturaDeCompraHelper;
use App\Http\Controllers\Helpers\providerOrder\ModoFacturacionHelper;
use App\Http\Controllers\Helpers\providerOrder\NewProviderOrderHelper;
use App\Http\Controllers\Helpers\providerOrder\ProviderOrderAltaHelper;
use App\Http\Controllers\Helpers\providerOrder\TenenciaDeLaCompraHelper;
use App\Imports\ProviderOrderArticleImport;
use App\Jobs\ProcessProviderOrderArticleImport;
use App\Http\Controllers\Helpers\Devoluciones\NotaCreditoProveedorHelper;
use App\Http\Controllers\Helpers\cost_centers\CostCenterAllocationHelper;
use App\Models\ImportHistory;
use App\Models\ImportStatus;
use App\Models\ProviderOrder;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class ProviderOrderController extends Controller
{

    public function index($from_date = null, $until_date = null) {
        $models = ProviderOrder::where('user_id', $this->userId())
                        ->orderBy('created_at', 'DESC')
                        ->withAll();
        if (!is_null($from_date)) {
            if (!is_null($until_date)) {
                $models = $models->whereDate('created_at', '>=', $from_date)
                                ->whereDate('created_at', '<=', $until_date);
            } else {
                $models = $models->whereDate('created_at', $from_date);
            }
        }

        $models = $models->get();
        return response()->json(['models' => $models], 200);
    }

    /*
     * Sin parametros: la ruta (`provider-order/days-to-advise/not-received`) no declara ninguno
     * y el cuerpo nunca los uso — la firma vieja `($from_date, $until_date = null)` venia
     * copiada del index por fechas. MEDIDO en la exploracion de Alertas (3/9/2026): el endpoint
     * respondia 200 igual con esa firma (el dispatcher de rutas invoca sin reventar aunque
     * `$from_date` no tenga de donde salir), asi que esto es limpieza de firma muerta, no el
     * arreglo de un 500. Se saca para que nadie vuelva a "arreglar" un parametro que no existe.
     */
    public function indexDaysToAdvise() {
        $models = ProviderOrder::where('user_id', $this->userId())
                                ->orderBy('created_at', 'DESC')
                                ->withAll()
                                ->whereNotNull('days_to_advise')
                                ->where('days_to_advise', '>', 0)
                                ->where('provider_order_status_id', 1)
                                ->get();
        $results = [];
        foreach ($models as $model) {
            if (
                $model->created_at->addDays($model->days_to_advise)->lte(Carbon::today())
                && !is_null($model->provider)
            ) {
                $results[] = $model;
            }
        }

        return response()->json(['models' => $results], 200);
    }

    /**
     * El cuerpo de este alta vive en ProviderOrderAltaHelper (misión asistente-por-whatsapp,
     * 16/9/2026): el asistente de IA también crea compras —la que va a recibir la foto de la
     * factura que el dueño manda por WhatsApp— y no tiene request del que leer los campos.
     * Dejar el alta inline acá era la clase de error "el store() que lee un subconjunto del
     * request y el llamador que le manda el resto" (APRENDER_NO_PARCHEAR.md, 5/9/2026).
     *
     * La extracción no cambió nada observable: misma transacción, mismo orden, mismo evento de
     * demo y misma respuesta 201 con el fullModel.
     */
    public function store(Request $request) {

        // Centros de costo (d1): con la clave `cost_center_allocations` el alta/edición corre dentro de una
        // transacción que valida y guarda la distribución (sin la clave este bloque no ejecuta nada).
        if (CostCenterAllocationHelper::applies($request)) {
            return CostCenterAllocationHelper::run_wrapped($request, 'provider_order', $this->userId(), function () use ($request) {
                return $this->store($request);
            });
        }

        // El proveedor y los artículos del cuerpo tienen que ser del dueño (misión
        // tenencia-compra-hermanos, 17/10/2026): sin esto la compra se colgaba de la cuenta
        // corriente de otro comercio y le movía el stock y los precios a un artículo ajeno.
        $cuerpo_ajeno = $this->cuerpo_ajeno_o_404($request);

        if (!is_null($cuerpo_ajeno)) {
            return $cuerpo_ajeno;
        }

        $model = ProviderOrderAltaHelper::crear([
            'user_id'                                   => $this->userId(),
            /*
             * 🔴 Una compra nueva arranca en 'automatico' (decisión de Lucas, misión
             * factura-compra-tres-defectos, 9/10/2026). La SPA vieja manda `0` cuando el select
             * quedó en "Seleccione", y hasta hoy ese `0` ya facturaba en automático —por el `0 ==
             * 'automatico'` de PHP 7.4, ver ModoFacturacionHelper::normalizar()— pero guardaba
             * "0" en la columna, así que al reabrir la compra no se veía en qué modo estaba. Ahora
             * hace lo mismo y además queda guardado con su nombre. Cualquier valor que no sea uno
             * de los tres modos (0, "0", "", null, la clave ausente) cae acá.
             *
             * Se resuelve en el controller y no en ProviderOrderAltaHelper a propósito: el otro
             * llamador del helper (el asistente de WhatsApp) no manda modo y ahí el default es
             * otro ('manual', ver el helper).
             */
            'modo_facturacion'                          => self::modo_facturacion_del_alta($request->modo_facturacion),
            /*
             * 🔴 Sin la clave (o con null), una compra nueva nace SUMANDO el IVA, como la del
             * formulario (misión compra-asistente-iva-total, 9/10/2026). La SPA la manda siempre
             * —en 1 en una compra nueva—, así que para la pantalla no cambia nada. Los que no la
             * mandan son el asistente de WhatsApp y el MCP, que crean la compra por la acción de
             * pantalla `POST api/provider-order` (CatalogoDeAccionesDePantallaIaHelper, donde la
             * clave es opcional): hasta hoy nacía en NULL, NewProviderOrderHelper::suma_iva_al_total()
             * no le sumaba el IVA y la deuda con el proveedor quedaba NETA. Un valor explícito (0 o
             * 1) se respeta. Ver total_with_iva_del_alta().
             */
            'total_with_iva'                            => self::total_with_iva_del_alta($request->total_with_iva),
            'total_from_provider_order_afip_tickets'    => $request->total_from_provider_order_afip_tickets,
            'provider_id'                               => $request->provider_id,
            'provider_order_status_id'                  => $request->provider_order_status_id,
            'days_to_advise'                            => $request->days_to_advise,
            'update_stock'                              => $request->update_stock,
            'update_prices'                             => $request->update_prices,
            'precios_incluyen_iva'                      => $request->precios_incluyen_iva,
            'moneda_id'                                 => $request->moneda_id,
            'generate_current_acount'                   => $request->generate_current_acount,
            'address_id'                                => $request->address_id,
            'numero_comprobante'                        => $request->numero_comprobante,
            /*
             * La fecha de creación que eligió el usuario en la solapa "Configuracion" de la compra
             * (misión fecha-creacion-editable, 22/9/2026). Esta lista de claves es una lista
             * blanca: lo que no está acá no llega al modelo aunque la SPA lo mande, así que la
             * clave tiene que figurar explícitamente.
             *
             * Se resuelve con el helper de ventas a propósito: es el ÚNICO lugar donde se
             * interpreta el campo, para los dos flujos. Sin la clave en el request devuelve
             * `Carbon::now()`, o sea lo mismo que hubiera puesto Eloquent.
             */
            'created_at'                                => SaleHelper::resolver_created_at($request->created_at),
            'childrens'                                 => $request->childrens,
            'articles'                                  => \App\Services\Compras\CodigosDeProveedor::articulos_de_carga_manual($request->articles, $this->userId(), $request->provider_id),
        ]);

        return response()->json(['model' => $this->fullModel('ProviderOrder', $model->id)], 201);
    }

    /**
     * 🔴 La compra se resuelve por DUEÑO antes de leerla (misión tenencia-compra-show, 16/10/2026).
     * Hasta hoy `show()` era `fullModel('ProviderOrder', $id)`, que busca por id pelado: en una base
     * compartida (`u767360347_empresa`, 51 comercios, ids correlativos) devolvía la compra de otro
     * comercio con su proveedor, artículos, costos y facturas. La compra ajena, la inexistente y lo
     * que no es un id se contestan igual: 404. Ver compra_del_dueno_o_404().
     */
    public function show($id) {

        $no_es_del_dueno = $this->compra_del_dueno_o_404($id);

        if (!is_null($no_es_del_dueno)) {
            return $no_es_del_dueno;
        }

        return response()->json(['model' => $this->fullModel('ProviderOrder', (int) $id)], 200);
    }

    /**
     * La tenencia de la compra que llega por id en la ruta (show, update, destroy). Devuelve null si
     * la compra es del dueño de la sesión (un empleado cuenta como su dueño: `userId()`), y si no el
     * 404 JSON que el llamador tiene que devolver SIN tocar nada. El mismo mensaje para la compra de
     * otro comercio, la que no existe y un id que no es un id (`12abc`, `true`, `0`): no se confirma
     * qué hay del otro lado. Reusa la lectura estricta y la consulta por dueño de ChequeHelper, que
     * es la regla de tenencia del proyecto.
     *
     * @param  mixed  $id  Lo que llegó en la ruta.
     * @return \Illuminate\Http\JsonResponse|null
     */
    protected function compra_del_dueno_o_404($id) {

        $id_del_dueno = ChequeHelper::id_del_dueno(ProviderOrder::class, $id, $this->userId());

        if (is_null($id_del_dueno)) {

            return response()->json(['message' => 'La compra no existe o no es de tu cuenta.'], 404);
        }

        return null;
    }

    /**
     * 🔴 El `provider_id` y los `articles` del cuerpo de la compra (store y update) tienen que ser del
     * dueño de la sesión (misión tenencia-compra-hermanos, 17/10/2026; el hallazgo 2 de
     * tenencia-compra-show). Devuelve null si están bien y, si no, un 404 JSON que el llamador
     * contesta SIN escribir nada: con un proveedor ajeno la compra entraba a la cuenta corriente de
     * otro comercio, y con un artículo ajeno se le movían el stock y los precios.
     *
     * @param  Request  $request
     * @param  int|null  $provider_id_actual  El proveedor que la compra YA tiene (update): si el
     *                                        cuerpo no lo cambia no se vuelve a juzgar, así una compra
     *                                        vieja con un proveedor dado de baja sigue editándose.
     * @return \Illuminate\Http\JsonResponse|null
     */
    protected function cuerpo_ajeno_o_404($request, $provider_id_actual = null) {

        $user_id = $this->userId();

        $cambia_proveedor = is_null($provider_id_actual) || (string) $provider_id_actual !== (string) $request->provider_id;

        if ($cambia_proveedor && TenenciaDeLaCompraHelper::proveedor_ajeno($request->provider_id, $user_id)) {

            return TenenciaDeLaCompraHelper::no_encontrado('El proveedor');
        }

        if (TenenciaDeLaCompraHelper::algun_articulo_ajeno($request->articles, $user_id)) {

            return TenenciaDeLaCompraHelper::no_encontrado('Uno de los artículos');
        }

        return null;
    }

    /**
     * El modo de facturación con el que nace una compra cargada desde la pantalla: el que eligió
     * el usuario si es uno de los tres válidos, y 'automatico' si no eligió ninguno (ver el
     * comentario en store()).
     *
     * @param  mixed  $modo  Lo que mandó la SPA.
     * @return string
     */
    protected static function modo_facturacion_del_alta($modo)
    {
        $modo = ModoFacturacionHelper::normalizar($modo);

        return is_null($modo) ? ModoFacturacionHelper::AUTOMATICO : $modo;
    }

    /**
     * La bandera `total_with_iva` con la que nace una compra: la que mandó el request si vino un
     * valor, y 1 —como una compra nueva del formulario— si no vino: la clave ausente, null, vacía o
     * algo que no se lee como booleano (ver total_with_iva_pedido() y el comentario en store()).
     *
     * @param  mixed  $valor  Lo que mandó la SPA o la acción de pantalla del asistente.
     * @return int
     */
    protected static function total_with_iva_del_alta($valor)
    {
        $pedido = self::total_with_iva_pedido($valor);

        return is_null($pedido) ? 1 : $pedido;
    }

    /**
     * La bandera `total_with_iva` tal como la pidió el request: 0 o 1 si vino un valor, y null si
     * NO VINO (misión compra-asistente-iva-total, 9/10/2026). Qué se hace con ese null lo decide
     * cada método: el alta nace en 1 (total_with_iva_del_alta()) y la edición conserva la que la
     * compra ya tenía (update()).
     *
     * 🔴 POR QUÉ SE NORMALIZA ACÁ Y NO SE CONFÍA EN EL MIDDLEWARE. Desde la SPA, un `""` llega en
     * null por ConvertEmptyStringsToNull. Pero el asistente de WhatsApp y el MCP ejecutan la acción
     * de pantalla con `$ruta->run()` (EjecutorAccionDePantallaIaHelper), que NO pasa por el
     * middleware global: el `""` llega crudo, y con un `$valor ? 1 : 0` a secas la compra nacía sin
     * IVA o la edición le apagaba la bandera. Mismo criterio que ModoFacturacionHelper::normalizar(),
     * que trata un `""` como "no vino". Qué da cada cosa:
     *
     *   null, "", "  ", "null", "abc"          → null (no vino)
     *   "1", "true", "on", "yes" (con o sin espacios) → 1
     *   "0", "false", "off", "no"              → 0
     *   cualquier otro tipo (int, bool)        → 1 si es verdadero, 0 si no
     *
     * @param  mixed  $valor
     * @return int|null
     */
    protected static function total_with_iva_pedido($valor)
    {
        if (is_null($valor)) {

            return null;
        }

        if (is_string($valor)) {

            $valor = trim($valor);

            if ($valor === '') {

                return null;
            }

            $booleano = filter_var($valor, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);

            if (is_null($booleano)) {

                return null;
            }

            return $booleano ? 1 : 0;
        }

        return $valor ? 1 : 0;
    }

    public function update(Request $request, $id) {

        // Centros de costo (d1): con la clave `cost_center_allocations` el alta/edición corre dentro de una
        // transacción que valida y guarda la distribución (sin la clave este bloque no ejecuta nada).
        if (CostCenterAllocationHelper::applies($request)) {
            return CostCenterAllocationHelper::run_wrapped($request, 'provider_order', $this->userId(), function () use ($request, $id) {
                return $this->update($request, $id);
            }, $id);
        }

        // Tenencia ANTES de abrir la transacción y de pedir candados: sobre la compra de otro
        // comercio no se escribe nada (ni la compra, ni los artículos, ni la cuenta del proveedor).
        $no_es_del_dueno = $this->compra_del_dueno_o_404($id);

        if (!is_null($no_es_del_dueno)) {
            return $no_es_del_dueno;
        }

        // Importaciones (d3): la compra que genero un despacho se modifica desde Proveedores -> Importaciones.
        $guarda_del_despacho = ImportDispatchHelper::guard_message_for_order($id);

        if (!is_null($guarda_del_despacho)) {
            return response()->json(['message' => $guarda_del_despacho], 422);
        }

        $cuerpo_ajeno = $this->cuerpo_ajeno_o_404($request, ProviderOrder::where('id', $id)->value('provider_id'));

        if (!is_null($cuerpo_ajeno)) {
            return $cuerpo_ajeno;
        }

        /*
         * Misma transacción que store() (tanda correctivos 2408, ítem 14): la actualización
         * re-adjunta artículos, recalcula stock/precios y rehace la cuenta corriente del
         * proveedor; a mitad de camino sin transacción quedaba una compra inconsistente.
         */
        $model = DB::transaction(function () use ($request, $id) {

            /*
             * 🔴 Candado sobre la compra y después sobre la cuenta corriente del proveedor, como
             * primeras sentencias de la transacción (misión cuenta-corriente-carrera-y-velocidad,
             * 23/9/2026). La compra se lee CON candado —el mismo orden que la edición de una venta:
             * primero el comprobante, después la cuenta— y se bloquean los dos proveedores, el que
             * tenía y el que queda: si cambia, el movimiento sale de una cuenta y entra en la otra.
             * Ver CuentaCorrienteLock.
             */
            $model = ProviderOrder::where('id', $id)->lockForUpdate()->first();

            CuentaCorrienteLock::bloquear('provider', [$model->provider_id, $request->provider_id]);

            $ya_se_actualizo_stock = $model->update_stock;

            /*
             * 🔴 Sin la clave (o con null) NO se pisa la bandera que la compra ya tenía (misión
             * compra-asistente-iva-total, 9/10/2026). La SPA la manda siempre, con lo guardado, así
             * que para la pantalla no cambia nada. El que no la manda es el asistente de WhatsApp
             * (y el MCP) por la acción de pantalla `PUT api/provider-order/{provider_order}`, donde
             * la clave es opcional: hasta hoy esa edición le APAGABA la bandera a una compra del
             * formulario, y desde ahí no sumaba más el IVA. Un valor explícito (0 o 1) se respeta.
             * Mismo criterio que el modo de facturación de abajo.
             */
            $total_with_iva = self::total_with_iva_pedido($request->total_with_iva);

            if (!is_null($total_with_iva)) {
                $model->total_with_iva                          = $total_with_iva;
            }

            /*
             * Un modo que no es ninguno de los tres (el `"0"` de "Seleccione", un "" o la clave
             * ausente) NO pisa el que la compra ya tenía (misión factura-compra-tres-defectos,
             * 9/10/2026). Hasta hoy se guardaba tal cual y la compra quedaba sin modo; como esa
             * basura no matcheaba ningún modo, se comportaba como 'manual' sin decirlo.
             */
            $modo_facturacion = ModoFacturacionHelper::normalizar($request->modo_facturacion);

            if (!is_null($modo_facturacion)) {
                $model->modo_facturacion                        = $modo_facturacion;
            }

            $model->total_from_provider_order_afip_tickets      = $request->total_from_provider_order_afip_tickets;
            $model->provider_id                                 = $request->provider_id;
            $model->provider_order_status_id                    = $request->provider_order_status_id;
            $model->days_to_advise                              = $request->days_to_advise;
            $model->update_stock                                = $request->update_stock;
            $model->update_prices                               = $request->update_prices;
            $model->precios_incluyen_iva                        = $request->precios_incluyen_iva;
            $model->generate_current_acount                     = $request->generate_current_acount;
            $model->numero_comprobante                          = $request->numero_comprobante;
            $model->moneda_id                                   = $request->moneda_id;

            /*
             * La fecha de creación editable (misión fecha-creacion-editable, 22/9/2026), mismo
             * criterio que el update de una venta: con `exists()`, porque un PUT que no manda la
             * clave —una SPA vieja— no puede pisar lo guardado; y el helper devuelve null cuando
             * el día pedido es el mismo que el guardado, así la hora original de la compra queda
             * intacta. Solo si el día cambió se reescribe, conservando esa hora.
             */
            if ($request->exists('created_at')) {

                $created_at_nuevo = SaleHelper::resolver_created_at_de_update($model->created_at, $request->created_at);

                if (!is_null($created_at_nuevo)) {
                    $model->created_at = $created_at_nuevo;
                }
            }

            $model->save();


            $articulos = \App\Services\Compras\CodigosDeProveedor::articulos_de_carga_manual($request->articles, $this->userId(), $model->provider_id);
            $helper = new NewProviderOrderHelper($model, $articulos, $ya_se_actualizo_stock);

            $helper->attach_articles(true);

            ModoFacturacionHelper::check_modo_facturacion($model, $helper);

            $helper->procesar_pedido();

            return $model;
        });

        return response()->json(['model' => $this->fullModel('ProviderOrder', $model->id)], 200);
    }

    public function destroy($id) {

        // Tenencia antes de cualquier otra cosa: ProviderOrder es borrado duro, y borrar la compra de
        // otro comercio devolvía su stock y rehacía la cuenta corriente de su proveedor.
        $no_es_del_dueno = $this->compra_del_dueno_o_404($id);

        if (!is_null($no_es_del_dueno)) {
            return $no_es_del_dueno;
        }

        // Importaciones (d3): la compra que genero un despacho se borra desde Proveedores -> Importaciones.
        $guarda_del_despacho = ImportDispatchHelper::guard_message_for_order($id);

        if (!is_null($guarda_del_despacho)) {
            return response()->json(['message' => $guarda_del_despacho], 422);
        }

        $model = ProviderOrder::find((int) $id);

        /*
         * 🔴 Una compra con notas de crédito a proveedor VIVAS no se borra (misión
         * devoluciones-compras-y-rediseno, 1/10/2026, decisión del orquestador). Borrarla dejaba la
         * NC apuntando a una compra inexistente, con su haber en la cuenta del proveedor imputado a
         * un débito que desaparecía, y el stock había que adivinarlo entre lo que entró y lo que ya
         * salió. Se frena ANTES de tocar nada, con el número de cada NC: se eliminan desde la
         * cuenta corriente del proveedor (eso devuelve su stock, ver
         * NotaCreditoProveedorHelper::deshacer_stock) y recién ahí se borra la compra.
         */
        $motivo = NotaCreditoProveedorHelper::motivo_por_el_que_no_se_puede_borrar_la_compra($id);

        if (!is_null($motivo)) {
            return response()->json(['message' => $motivo], 422);
        }

        /*
         * 🔴 La baja de la compra saca su movimiento de la cuenta corriente del proveedor y
         * recalcula la cadena: va en una transacción con el candado de la cuenta como primera
         * sentencia (misión cuenta-corriente-carrera-y-velocidad, 23/9/2026). Hasta hoy corría sin
         * transacción, y un corte a mitad dejaba la cuenta sin el movimiento y sin recalcular.
         * DB::transaction hace el rollback y relanza: la excepción sigue llegando al handler
         * global y al reporter.
         */
        DB::transaction(function () use ($model) {

            CuentaCorrienteLock::bloquear('provider', $model->provider_id);

            ProviderOrderHelper::deleteCurrentAcount($model);
            ProviderOrderHelper::resetArticlesStock($model);

            /*
             * 🔴 Las facturas de la compra se van con ella, CON sus alícuotas (misión
             * factura-compra-tres-defectos, 9/10/2026). `ProviderOrder` es borrado duro y ninguna
             * de las dos tablas tiene clave foránea, así que hasta hoy la compra desaparecía y sus
             * facturas quedaban vivas, con `user_id` e `issued_at`: la Posición Fiscal seguía
             * sumando su IVA crédito y sus percepciones de una compra que ya no existía. Va adentro
             * de la transacción y antes del delete: si algo corta, la compra y sus facturas vuelven
             * juntas. Incluye los comprobantes aparte de los costos extra, que también cuelgan de
             * la compra. Ver FacturaDeCompraHelper::borrar_facturas().
             */
            FacturaDeCompraHelper::borrar_facturas_de_la_compra($model->id);

            // if (!is_null($model->provider)) {
            //     $model->provider->pagos_checkeados = 0;
            //     $model->provider->save();
            // }
            $model->delete();
        });

        ImageController::deleteModelImages($model);
        $this->sendDeleteModelNotification('ProviderOrder', $model->id);
        return response(null);
    }

    /**
     * Recibe el Excel de artículos de una compra y despacha su procesamiento a la cola: hasta la
     * misión `import-excel-compras-chunks` (14/9/2026) esto corría síncrono dentro del request
     * (Excel::import de un solo tiro), lo que hacía que un archivo de 500-700 filas arriesgara el
     * max_execution_time del servidor. Ahora el request solo prepara el tracking y responde; el
     * trabajo real lo hace ProcessProviderOrderArticleImport, y el frontend se entera del avance
     * por el mismo mecanismo (ImportStatus + WebSocket) que ya usa la importación de artículos.
     *
     * @param Request $request
     * @return \Illuminate\Http\Response
     */
    function import_excel_articles(Request $request) {

        $user = $this->user();

        /*
         * 🔴 Mismo guard que InitExcelImport::tiene_importacion_en_curso() (import de artículos):
         * sin esto, dos imports concurrentes del mismo usuario (doble click, o reabrir el modal
         * para otra compra mientras la anterior todavía procesa) pueden correr
         * attach_articles()/procesar_pedido() en paralelo sobre la MISMA compra si
         * update_stock=1 (el default), duplicando el StockMovement generado. Antes de esta
         * misión el import era síncrono y el botón quedaba deshabilitado durante todo el
         * proceso; ahora el modal se cierra apenas se despacha el job, así que la ventana para
         * disparar esto por accidente es mucho más ancha. Chequeo temprano, antes de guardar el
         * archivo, para no gastar esa escritura si de entrada no va a procesarse.
         */
        /*
         * 🔴 Y filtrado por `model_name`: el candado es de COMPRAS contra COMPRAS, nunca contra la
         * importación de catálogo. Sin este filtro (como estaba hasta el 17/9/2026) un usuario que
         * dejó corriendo la importación de su catálogo de artículos —que tarda minutos u horas—
         * se comía un 409 al querer importar el Excel de una compra, y eso es una REGRESIÓN: antes
         * de pasar compras a la cola los dos caminos convivían sin pisarse. Lo que este guard tiene
         * que evitar es que DOS importaciones de la MISMA compra corran a la vez; el import de
         * artículos no toca `article_provider_order` ni `procesar_pedido()`.
         */
        if (ImportHistory::where('user_id', $user->id)
                            ->where('model_name', 'provider_order')
                            ->whereIn('status', ['en_preparacion', 'en_proceso'])
                            ->exists()) {
            return response()->json([
                'message' => 'Ya tenés una importación en curso. Esperá a que termine antes de iniciar otra.',
            ], 409);
        }

        $columns = GeneralHelper::getImportColumns($request);

        if ($request->has('models') && $request->file('models')->isValid()) {

            $original_extension = 'xlsx';

            /*
             * 'import_' . time() (sin más entropía) es el patrón que usan también el import de
             * artículos/clientes/proveedores. Con un procesamiento SÍNCRONO eso nunca importó: el
             * archivo se leía en el mismo request, milisegundos después de guardarse. Desde esta
             * misión (14/9/2026) el de compras quedó asíncrono, con una ventana real entre
             * guardar y leer (hasta que el worker levanta el job) — y dos imports de CUALQUIER
             * modelo en el mismo segundo pueden pisarse el archivo en `imported_files/`.
             * Medido de verdad: corriendo esta suite en paralelo con tests/Import, este job leyó
             * el fixture de OTRO test ("Barcode repetido nuevo") porque compartían el mismo
             * nombre. uniqid() (microtime con más precisión) saca a compras de esa colisión; los
             * otros importadores siguen expuestos entre sí, pero eso es preexistente y está fuera
             * de esta misión.
             */
            $filename = 'import_provider_order_' . time() . '_' . uniqid() . '.' . $original_extension;
            $archivo_excel_path = $request->file('models')->storeAs('imported_files', $filename);

        } else if ($request->has('archivo_excel_path')) {

            $archivo_excel_path = $request->archivo_excel_path;

        } else {
            Log::info('NO se va a guardar archivo');
            Log::info($request->file('models')->getError());
        }

        /*
         * 🔴 La compra se busca por DUEÑO (misión tenencia-compra-show, 16/10/2026): con el
         * `provider_order_id` de otro comercio, el import le adjuntaba los artículos del Excel, le
         * movía el stock y le tocaba la cuenta corriente de su proveedor. Ajena e inexistente dan el
         * mismo 404 de siempre.
         */
        $provider_order_id = ChequeHelper::id_del_dueno(ProviderOrder::class, $request->provider_order_id, $this->userId());

        $provider_order = is_null($provider_order_id) ? null : ProviderOrder::find($provider_order_id);

        if (is_null($provider_order)) {
            return response()->json(['message' => 'No se encontró la compra a importar'], 404);
        }

        $import_type        = $request->input('import_type', 'pedido');
        $overwrite_articles = $request->boolean('overwrite_articles', false);
        $start_row          = $request->start_row;
        $finish_row         = $request->finish_row;

        /*
         * Hoja elegida por el usuario, 0-based. Las dos claves son OPCIONALES: ausentes => hoja
         * 0, que es la primera y lo que veia un cliente viejo. El NOMBRE le gana al indice (ver
         * ProviderOrderArticleImport::sheets()).
         */
        $hoja        = $request->input('hoja', 0);
        $hoja_nombre = $request->input('hoja_nombre');

        /*
         * Declaradas ANTES del try para que el catch pueda limpiarlas: si el dispatch falla (Redis
         * caído, cola mal configurada) estas dos filas ya existen y nadie las va a cerrar. Ver el
         * catch más abajo.
         */
        $import_status  = null;
        $import_history = null;

        try {

            $total_chunks = ProviderOrderArticleImport::calcular_total_chunks($start_row, $finish_row);

            $import_status = ImportStatus::create([
                'user_id'           => $user->id,
                'provider_id'       => $provider_order->provider_id,
                'provider_order_id' => $provider_order->id,
                'total_chunks'      => $total_chunks,
                'processed_chunks'  => 0,
                'created_models'    => 0,
                'updated_models'    => 0,
                'articles_match'    => 0,
                'filas_procesadas'  => 0,
                'status'            => 'pendiente',
            ]);

            $import_history = ImportHistory::create([
                'user_id'           => $user->id,
                'model_name'        => 'provider_order',
                'provider_id'       => $provider_order->provider_id,
                'provider_order_id' => $provider_order->id,
                'total_chunks'      => $total_chunks,
                'processed_chunks'  => 0,
                'created_models'    => 0,
                'updated_models'    => 0,
                'status'            => 'en_preparacion',
                'observations'      => 'Importación de excel de la compra #' . $provider_order->id . ' (' . $import_type . ')',
                /*
                 * 🔴 Link al ImportStatus, igual que InitExcelImport::crear_import_history() en el
                 * camino de artículos. Sin esto el watchdog `imports:detectar-colgadas` solo puede
                 * cerrar el ImportHistory y el ImportStatus se queda en 'en_proceso' PARA SIEMPRE —
                 * y un ImportStatus huérfano en 'en_proceso' deja mudo al comando
                 * `articles:generate-embeddings` de ese usuario (ver el comentario de
                 * GenerateArticleEmbeddings), o sea que el agente de WhatsApp de ese cliente no
                 * vuelve a encontrar ningún artículo nuevo. Falla muda y cara.
                 */
                'import_status_id'  => $import_status->id,
            ]);

            /*
             * Registro visible del proceso (misión procesos-en-segundo-plano, 18/9/2026). Nace en
             * `pendiente` porque acá solo se encola: ProcessProviderOrderArticleImport lo pasa a
             * `en_proceso` con su primer aviso de avance. El total va en FILAS y no en los
             * "chunks lógicos" del ImportStatus, porque lo que el job cuenta al avanzar son filas
             * (ver avanzar_progreso() del job), y la barra tiene que medir lo mismo que se cuenta.
             *
             * Si el dispatch de abajo falla, el catch pasa por ImportFailureHandler::registrar(),
             * que cierra esta fila en `fallo` por referencia al ImportStatus. Y el helper nunca
             * tira: una falla acá no puede dejar al usuario sin su importación.
             */
            BackgroundProcessHelper::iniciar($user->id, 'importacion_compra', 'Importación de artículos de una compra', [
                'auth_user_id' => $this->userId(false),
                'referencia'   => $import_status,
                'total'        => max(1, (int) $finish_row - (int) $start_row + 1),
                'unidad'       => 'filas',
                'status'       => 'pendiente',
                'etapa'        => 'En espera del procesador',
                'detalle'      => $this->detalle_del_proceso_de_importacion($provider_order),
            ]);

            ProcessProviderOrderArticleImport::dispatch(
                $columns,
                $start_row,
                $finish_row,
                $user,
                $provider_order,
                $import_type,
                $overwrite_articles,
                $hoja,
                $hoja_nombre,
                $archivo_excel_path,
                $import_status->id,
                $import_history->id,
                /*
                 * Quién importó (el empleado o el dueño): el worker no tiene sesión, y el job corre
                 * la importación autenticado como esta persona (ver
                 * ProcessProviderOrderArticleImport::autenticado_como()). Va último y es opcional
                 * en el job: un job encolado antes de este cambio llega sin él y usa al dueño.
                 */
                $this->userId(false)
            );

        } catch (\Throwable $exception) {
            Log::error('Error al preparar la importación de Excel de compra a proveedor', [
                'provider_order_id' => $request->provider_order_id,
                'message' => $exception->getMessage(),
            ]);

            /*
             * 🔴 Soltar el candado antes de contestar el error. Si el dispatch falla después de
             * haber creado las dos filas, el ImportHistory queda en 'en_preparacion' y bloquea
             * TODA importación de compras de este usuario hasta que el watchdog lo levante — y el
             * watchdog tiene un umbral mínimo de 45 minutos. El usuario ve un error, reintenta, y
             * rebota media hora contra un 409 que no le explica nada.
             *
             * Se marcan como fallidas en vez de borrarlas: el historial de importaciones del
             * usuario tiene que mostrar que el intento existió y por qué no salió, que es
             * exactamente para lo que está `error_message`. Va por ImportFailureHandler porque es
             * el único punto que marca un import como fallido, es idempotente y no tira nunca.
             */
            ImportFailureHandler::registrar(
                !is_null($import_history) ? $import_history->id : null,
                !is_null($import_status) ? $import_status->id : null,
                $user->id,
                'No se pudo iniciar la importación de la compra #' . $provider_order->id . '. '
                    . ImportHelper::formatImportErrorMessage($exception)
            );

            $error_payload = ImportHelper::buildImportErrorPayload(
                $exception,
                'Hubo un error al iniciar la importación de artículos de la compra'
            );

            return response()->json($error_payload, 422);
        }

        return response(null, 200);
    }

    /**
     * Texto corto para la píldora y el modal de procesos: "Compra N° 123 · Proveedor Bulonera".
     * Si la compra no tiene número propio se usa el id, y si no hay proveedor queda solo la
     * compra. Nunca tira: es presentación, y esto corre antes del dispatch de una importación
     * que no puede quedar sin encolar por un nombre que no se pudo leer.
     *
     * @param  \App\Models\ProviderOrder $provider_order
     * @return string|null
     */
    protected function detalle_del_proceso_de_importacion($provider_order)
    {
        try {
            $numero = trim((string) $provider_order->num) !== ''
                ? 'N° ' . trim((string) $provider_order->num)
                : '#' . $provider_order->id;

            $partes = ['Compra ' . $numero];

            $provider = $provider_order->provider;

            if (!is_null($provider) && trim((string) $provider->name) !== '') {
                $partes[] = 'Proveedor ' . trim((string) $provider->name);
            }

            return implode(' · ', $partes);
        } catch (\Throwable $e) {
            Log::warning('ProviderOrderController: no se pudo armar el detalle del proceso en segundo plano.', [
                'provider_order_id' => isset($provider_order->id) ? $provider_order->id : null,
                'error'             => $e->getMessage(),
            ]);

            return null;
        }
    }

    /**
     * Diff pedido/recibido de la última importación en modo 'recibido' de esta compra. El
     * frontend lo pide cuando ve, por WebSocket, que el ImportStatus de esta compra llegó a
     * 'completado' — antes de la misión `import-excel-compras-chunks` (14/9/2026) este dato viajaba
     * en la respuesta HTTP directa del import, que ahora responde antes de que el procesamiento
     * exista.
     *
     * @param int $id ID de la ProviderOrder.
     * @return \Illuminate\Http\JsonResponse
     */
    function import_diff($id) {

        /*
         * 🔴 Escopado por user_id — sin esto, cualquier usuario autenticado podía pedir el diff
         * de una ProviderOrder de OTRO comercio con solo cambiar el id en la URL. Grave en las
         * bases compartidas por varios comercios (ver contexto del proyecto: u767360347_empresa
         * tiene 51 comercios en una sola base, con ids de ProviderOrder correlativos entre
         * todos). Mismo criterio que index()/pdf() de este controlador.
         */
        $import_history = ImportHistory::where('provider_order_id', $id)
            ->where('model_name', 'provider_order')
            ->where('user_id', $this->userId())
            ->orderBy('id', 'desc')
            ->first();

        $diff = [];

        if (!is_null($import_history) && !is_null($import_history->operaciones)) {
            $diff = $import_history->operaciones['diff'] ?? [];
        }

        return response()->json(['diff' => $diff], 200);
    }

    /**
     * Genera e imprime el PDF de la compra al proveedor.
     *
     * @param int $id ID del ProviderOrder
     */
    function pdf($id) {
        $model = ProviderOrder::where('id', $id)
            ->where('user_id', $this->userId())
            ->withAll()
            ->first();

        if (is_null($model)) {
            abort(404);
        }

        try {
            $resumen = \App\Services\Compras\ResumenDeCompraPdf::crear($model);
        } catch (\Illuminate\Validation\ValidationException $error) {
            $mensaje = $error->validator->errors()->first('compra');
            if (request()->expectsJson()) {
                return response()->json(['message' => $mensaje, 'errors' => ['compra' => [$mensaje]]], 422);
            }
            return response()->view('errors.compra-pdf', ['mensaje' => $mensaje], 422);
        }

        $pdf = new ProviderOrderPdf($model, $resumen);
        return response($pdf->Output('S'), 200)->header('Content-Type', 'application/pdf');
    }
}
