<?php

namespace App\Http\Controllers;

use App\Exceptions\CobroDePresupuestoInvalidoException;
use App\Http\Controllers\CommonLaravel\Helpers\GeneralHelper;
use App\Http\Controllers\CommonLaravel\ImageController;
use App\Http\Controllers\Helpers\Budget\BudgetCobroHelper;
use App\Http\Controllers\Helpers\Budget\BudgetPdfIva;
use App\Http\Controllers\Helpers\Budget\BudgetDuplicarHelper;
use App\Http\Controllers\Helpers\Budget\CobroPresupuestoEsquemaHelper;
use App\Http\Controllers\Helpers\BudgetHelper;
use App\Http\Controllers\Helpers\CurrentAcountHelper;
use App\Http\Controllers\Helpers\PdfDocument\BudgetPdfDocument;
use App\Http\Controllers\Helpers\PriceTypeHelper;
use App\Http\Controllers\Helpers\SaleHelper;
use App\Http\Controllers\Helpers\currentAcount\CuentaCorrienteLock;
use App\Http\Controllers\Helpers\sale\CotizacionDeVentaHelper;
use App\Http\Controllers\Helpers\sale\DeleteSaleHelper;
use App\Http\Controllers\Helpers\sale\DescuentosEnPreciosEsquemaHelper;
use App\Http\Controllers\Helpers\sale\ForzarTotalEsquemaHelper;
use App\Http\Controllers\Helpers\sale\SalePdfFileNameHelper;
use App\Http\Controllers\Helpers\sale\IvaEnArticulosSinIvaEsquemaHelper;
use App\Http\Controllers\Helpers\UserHelper;
use App\Http\Controllers\Helpers\address\SucursalVigenteHelper;
use App\Http\Controllers\Pdf\BudgetPdf;
use App\Http\Controllers\Pdf\ProfileDocumentPdf;
use App\Models\Budget;
use App\Models\Client;
use App\Models\Sale;
use App\Services\PdfColumnService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Exception;
use Illuminate\Support\Facades\Log;

class BudgetController extends Controller
{

    /**
     * Estados de presupuesto, de `BudgetStatusSeeder`: se siembran en este orden y la tabla
     * `budget_statuses` es GLOBAL, no por usuario, y de solo lectura (`BudgetStatusController` solo
     * expone `index()`). O sea que los ids son fijos y no los puede inventar un cliente.
     *
     * Se nombran acá porque el 1 y el 2 ya estaban hardcodeados en la SPA (`Budget.vue`
     * `show_btn_save`, `BtnActualizarEnVender` `:disabled`) y en el back no tenían nombre.
     *
     * ⚠️ `BudgetHelper::checkStatus()` compara por NOMBRE (`budget_status->name == 'Confirmado'`),
     * no por id. Son dos formas de preguntar lo mismo; si alguna vez se renombra un estado hay que
     * tocar los dos lados.
     */
    const ESTADO_SIN_CONFIRMAR = 1;
    const ESTADO_CONFIRMADO    = 2;

    public function index($from_date = null, $until_date = null) {
        $models = Budget::where('user_id', $this->userId())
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

    public function store(Request $request) {

        /*
         * Lista de precios obligatoria (misión vender-lista-obligatoria, 17/9/2026): el mismo 422
         * que `SaleController::store()`, con el mismo resolvedor. Va ANTES de la transacción para
         * que un rechazo no consuma número de presupuesto ni deje nada que revertir. Un presupuesto
         * de VENDER lleva cliente siempre, así que la lista del cliente rescata antes de llegar al
         * rechazo; el 422 queda para el cliente que tampoco tiene lista. Por qué se rechaza y no se
         * completa con la lista por defecto: docblock de PriceTypeHelper (los renglones ya vienen
         * preciados por el front y `attachArticles()` los persiste tal cual).
         *
         * `Client::find()` sin trashed, igual que la relación `Budget::client()` que después lee
         * `BudgetHelper::get_price_type_id()` al confirmar: el alta y la confirmación miran al
         * mismo cliente.
         */
        $client_del_presupuesto = $request->client_id ? Client::find($request->client_id) : null;

        $price_type_id = PriceTypeHelper::resolver_price_type_id_para_guardar($request->price_type_id, $client_del_presupuesto, $this->user());

        if (is_null($price_type_id) && PriceTypeHelper::requiere_lista_de_precios($this->user())) {

            Log::info('store budget: rechazado sin lista de precios (user_id '.$this->userId().', client_id '.$request->client_id.').');

            return response()->json([
                'message'               => PriceTypeHelper::mensaje_sin_lista_presupuesto(),
                'sin_lista_de_precios'  => true,
            ], 422);
        }

        /*
         * El cobro de un presupuesto "de contado" (mision presupuesto-contado-o-cuenta-corriente,
         * 1/10/2026). Mismo lugar y mismo criterio que el 422 de la lista de precios de arriba: ANTES
         * de la transaccion, para que un rechazo no consuma numero de presupuesto ni deje nada que
         * revertir.
         *
         * `validar_request()` es V1 (metodo de pago real), V2 (cajas existentes y abiertas), V3 (el
         * reparto suma el total) y V4 (sin endosos). Para un request que NO es de contado --la SPA
         * vieja, el asistente de IA, cualquier alta a cuenta corriente-- devuelve null sin una sola
         * consulta. La regla de "de contado" vive en un solo lugar: `BudgetCobroHelper`.
         */
        $cobro_invalido = BudgetCobroHelper::validar_request($request);

        if (!is_null($cobro_invalido)) {

            Log::info('store budget: rechazado por cobro invalido (user_id '.$this->userId().', client_id '.$request->client_id.'): '.$cobro_invalido['message']);

            return response()->json($cobro_invalido, 422);
        }

        // null = cuenta corriente (lo de siempre); un array = de contado, con su reparto.
        $filas_de_cobro = BudgetCobroHelper::filas_del_request($request);

        DB::beginTransaction();

        try {

            /*
                🔴 Candado de la cuenta corriente del cliente como primera sentencia (misión
                cuenta-corriente-carrera-y-velocidad, 23/9/2026): un presupuesto que nace confirmado
                crea la venta y su movimiento en la cuenta corriente. Mismo motivo y mismo orden que
                confirmar(). Ver CuentaCorrienteLock.
            */
            CuentaCorrienteLock::bloquear('client', $request->client_id);

            // La guarda de iva_en_articulos_sin_iva envuelve todo: saca la clave si la columna no está (ventana del deploy).
            // Y la de aplicar_descuentos_directo_a_items envuelve a esa: mismo motivo, otra columna (ver la clave, más abajo).
            $model = Budget::create(DescuentosEnPreciosEsquemaHelper::quitar_flag_si_no_hay_columna(IvaEnArticulosSinIvaEsquemaHelper::quitar_si_no_hay_columna(CobroPresupuestoEsquemaHelper::agregar_al_payload(ForzarTotalEsquemaHelper::agregar_al_payload([
                'num'                       => $this->num('budgets'),
                'client_id'                 => $request->client_id,
                'start_at'                  => $request->start_at,
                'finish_at'                 => $request->finish_at,
                'observations'              => $request->observations,
                // Ya resuelta y validada antes de la transacción: request → cliente → null (o 422).
                'price_type_id'             => $price_type_id,
                'sale_status_id'            => $request->sale_status_id,
                'discount_stock'            => !is_null($request->discount_stock) ? $request->discount_stock : 1,
                'iva_aplicado'              => !is_null($request->iva_aplicado) ? $request->iva_aplicado : 1,
                // Check de Vender "Sumar IVA a los artículos sin IVA": si no se envía (SPA vieja), queda apagado.
                'iva_en_articulos_sin_iva'  => !is_null($request->iva_en_articulos_sin_iva) ? $request->iva_en_articulos_sin_iva : 0,
                'total'                     => $request->total,
                'budget_status_id'          => $request->budget_status_id,
                // Una sucursal borrada se reemplaza por una viva: al confirmar, el presupuesto le pasa
                // esta sucursal a la venta y a su stock (misión eliminar-sucursal-con-stock, D12).
                'address_id'                => SucursalVigenteHelper::resolver($request->address_id, $this->userId(), $this->userId(false), 'BudgetController@store'),
                'surchages_in_services'     => $request->surchages_in_services,
                'discounts_in_services'     => $request->discounts_in_services,
                'aplicar_recargos_directo_a_items' => $request->aplicar_recargos_directo_a_items,
                /*
                 * 🔴 La opción hermana para DESCUENTOS (misión descuentos-aplicar-al-precio-del-articulo,
                 * 8/10/2026). Prendida, el descuento viaja ADENTRO del `price` de cada renglón y
                 * `BudgetHelper::getTotal()` no lo vuelve a restar: si lo hiciera, la diferencia contra
                 * `budgets.total` se pasaría del margen de 3 de más abajo y el alta moriría con "El total
                 * del presupuesto no corresponde con los productos ingresados".
                 *
                 * ⚠️ Esta clave NO va pelada: `Budget` declara `$guarded = []` y entre que el deploy sube
                 * los archivos y corre las migraciones la columna no existe. La guarda que envuelve todo
                 * este array la saca en esa ventana. Ver `DescuentosEnPreciosEsquemaHelper`.
                 */
                'aplicar_descuentos_directo_a_items' => $request->aplicar_descuentos_directo_a_items,
                /*
                 * Default 1 (pesos) si no viaja, igual que `SaleController::store()` (tanda 2 de la
                 * mision vender-lista-obligatoria, 18/9/2026, item A6). Hasta hoy iba pelado: la
                 * columna es NOT NULL default 1, asi que un request sin la clave (la SPA la manda
                 * desde septiembre de 2025) insertaba null y el alta moria con un 500 que no
                 * nombraba la causa; en una base sin modo estricto quedaba 0, `getCost()` no
                 * cotizaba (ni `== 1` ni `== 2`) y `saveSale()` le pasaba ese 0 a la venta.
                 */
                'moneda_id'                 => !is_null($request->moneda_id) ? $request->moneda_id : 1,
                'valor_dolar'               => $request->valor_dolar,
                /*
                 * 🔴 SOLO SE HONRA UN "OMITIR" JUNTO CON UN REPARTO DE METODOS DE PAGO (mision
                 * presupuesto-contado-o-cuenta-corriente, 1/10/2026). Esto levanta PARCIALMENTE la
                 * decision de Lucas del 18/9/2026 ("un presupuesto va SIEMPRE a la cuenta corriente",
                 * tanda 3 de la mision vender-lista-obligatoria).
                 *
                 * Aquella decision se tomo porque el presupuesto no guardaba ningun dato de cobro: la
                 * venta que nacia al confirmarlo desde el listado quedaba "de contado" sin metodo de
                 * pago ni movimiento de caja, que es justo lo que `SaleController::store()` rechaza con
                 * el 422 `sin_metodo_de_pago`. Ahora el presupuesto GUARDA el reparto
                 * (`selected_payment_methods`, mas abajo) y la venta lo recibe al confirmar, asi que
                 * esa causa desaparecio.
                 *
                 * Lo que NO cambia, y es lo que impide "simplificar" esto de vuelta a `$request->omitir...`:
                 * un 1 SIN reparto --una SPA vieja que arrastra el toggle del store de Vender-- sigue
                 * guardando 0. La regla (omitir Y al menos una fila Y la columna existe) esta en
                 * `BudgetCobroHelper::es_de_contado_request()`; se evalua UNA vez, antes de la
                 * transaccion, y el resultado es el `$filas_de_cobro` de arriba.
                 */
                'omitir_en_cuenta_corriente' => !is_null($filas_de_cobro) ? 1 : 0,
                'employee_id'               => $this->userId(false),
                'user_id'                   => $this->userId(),
            /*
             * El monto del total forzado (mision forzar-total-por-monto, 17/9/2026): plata con
             * signo, negativo = descuento, positivo = recargo, null = no se forzo nada.
             *
             * Sin el, el `total` forzado que manda VENDER se guardaria igual pero la validacion de
             * treinta lineas mas abajo —`BudgetHelper::getTotal()` contra `$model->total`, margen
             * de 3— lo rechazaria con "El total del presupuesto no corresponde con los productos
             * ingresados", porque los renglones suman el total SIN forzar. La otra mitad del
             * arreglo esta en `BudgetHelper::getTotal()`.
             *
             * 🔴 Y entra por el helper de esquema, no como una clave mas: un deploy de empresa sube
             * los archivos ANTES de migrar, y en esa ventana `Budget` —que declara `$guarded = []`—
             * mandaria la columna en el INSERT aunque valga null, tumbando el alta de TODO
             * presupuesto. Ver `ForzarTotalEsquemaHelper`.
             *
             * 🔴 Y el reparto de metodos de pago (`selected_payment_methods`; null = cuenta corriente)
             * entra por SU guarda, la del medio: mismo motivo, otra columna. Ver
             * `CobroPresupuestoEsquemaHelper`, que lista los puntos de escritura. La de mas afuera es
             * la de `iva_en_articulos_sin_iva` (mision iva-a-articulos-sin-iva-en-vender): las tres
             * guardas se anidan y cada una saca SU clave si SU columna todavia no esta.
             */
            ], SaleHelper::normalized_forzar_total_monto($request), 'budgets'), $filas_de_cobro), 'budgets'), 'budgets'));
            GeneralHelper::attachModels($model, 'discounts', $request->discounts, ['percentage'], false);
            GeneralHelper::attachModels($model, 'surchages', $request->surchages, ['percentage'], false);

            $previus_articles = $model->articles;

            BudgetHelper::attachArticles($model, $request->articles);

            BudgetHelper::attachServices($model, $request->services);
            BudgetHelper::attachPromocionVinotecas($model, $request->promocion_vinotecas);
            BudgetHelper::attachCombos($model, $request->combos);
            // Capturar después de adjuntar para cotejar contra el precio realmente persistido.
            BudgetPdfIva::capture($model, $request->all());

            BudgetHelper::checkStatus($this->fullModel('Budget', $model->id), $previus_articles);

            $this->sendAddModelNotification('Budget', $model->id);



            $total_helper = (int)BudgetHelper::getTotal($model);
            $total_budget = (int)$model->total;

            // Calcula la diferencia absoluta
            $diferencia = abs($total_helper - $total_budget);

            if ($diferencia > 3) {
                Log::info('Total mal para presupuesto '.$model->id);
                Log::info('total_helper: '.$total_helper);
                Log::info('total_budget: '.$total_budget);

                $message = 'El total del presupuesto no corresponde con los productos ingresados';
                
                throw new Exception($message);
            }

            DB::commit();

            return response()->json(['model' => $this->fullModel('Budget', $model->id)], 201);

        } catch(CobroDePresupuestoInvalidoException $e) {

            /*
             * Un presupuesto que NACE confirmado (estado 2 en el alta) con un cobro de contado crea la
             * venta adentro de esta transaccion, y `saveSale()` re-valida el cobro. Ya se valido antes
             * de abrirla, asi que solo puede saltar por una carrera (la caja se cerro en el medio).
             * Va ANTES del `catch (\Throwable)`: es una respuesta del negocio, no un fallo.
             */
            DB::rollBack();

            return response()->json($e->getCuerpo(), 422);

        } catch (\App\Exceptions\CotizacionPorArticuloInvalidaException $e) {
            DB::rollBack();
            $errores = $e->errors();
            $primero = reset($errores);
            return response()->json(['message' => $primero[0], 'errors' => $errores], 422);

        } catch(\Throwable $e) {

            DB::rollBack();

            if ($e instanceof \Illuminate\Validation\ValidationException && isset($e->errors()['cuenta_corriente'])) { throw $e; }

            // El reporter de errores esta enganchado al handler global (Handler::register ->
            // reportable), que Laravel solo invoca para excepciones NO manejadas. Como esta la
            // capturamos nosotros para poder hacer rollback y responder 500, hay que empujarla a
            // mano con report(): sin esta linea el fallo no llega a errores/ y no existe para
            // nadie. Ya paso: dos actualizaciones de venta de Fenix que murieron por lock wait
            // timeout el 7/8/2026 no dejaron rastro fuera de este archivo de log.
            report($e);

            return response()->json(['error' => true, 'message' => $e->getMessage()], 500);
        }
    }  

    /**
     * Duplica un presupuesto existente (mismo usuario) en uno nuevo en estado sin confirmar.
     *
     * @param int|string $id Identificador del presupuesto origen.
     * @return \Illuminate\Http\JsonResponse Modelo creado o error 500.
     */
    public function duplicate($id) {

        if (!UserHelper::hasExtencion('duplicar_presupuestos')) {
            return response()->json(['error' => true, 'message' => 'No autorizado'], 403);
        }

        DB::beginTransaction();

        try {

            /** Origen con el mismo criterio de carga que el listado / alta. */
            $source = Budget::withAll()->find($id);
            if (is_null($source)) {
                throw new Exception('Presupuesto no encontrado');
            }

            $model = BudgetDuplicarHelper::duplicate($source, $this);

            $this->sendAddModelNotification('Budget', $model->id);

            $total_helper = (int) BudgetHelper::getTotal($model);
            $total_budget = (int) $model->total;

            $diferencia = abs($total_helper - $total_budget);

            if ($diferencia > 3) {
                Log::info('Total mal para presupuesto duplicado '.$model->id);
                Log::info('total_helper: '.$total_helper);
                Log::info('total_budget: '.$total_budget);

                throw new Exception('El total del presupuesto no corresponde con los productos ingresados');
            }

            DB::commit();

            return response()->json(['model' => $this->fullModel('Budget', $model->id)], 201);

        } catch (\Throwable $e) {

            DB::rollBack();

            if ($e instanceof \Illuminate\Validation\ValidationException && isset($e->errors()['cuenta_corriente'])) { throw $e; }

            // El reporter de errores esta enganchado al handler global (Handler::register ->
            // reportable), que Laravel solo invoca para excepciones NO manejadas. Como esta la
            // capturamos nosotros para poder hacer rollback y responder 500, hay que empujarla a
            // mano con report(): sin esta linea el fallo no llega a errores/ y no existe para
            // nadie. Ya paso: dos actualizaciones de venta de Fenix que murieron por lock wait
            // timeout el 7/8/2026 no dejaron rastro fuera de este archivo de log.
            report($e);

            return response()->json(['error' => true, 'message' => $e->getMessage()], 500);
        }
    }

    public function show($id) {
        return response()->json(['model' => $this->fullModel('Budget', $id)], 200);
    }

    public function update(Request $request, $id) {
        $model = Budget::find($id);

        if (is_null($model)) {
            return response()->json(['message' => 'El presupuesto no existe.'], 404);
        }

        /*
            Un presupuesto confirmado no se edita: primero se anula.

            La interfaz ya lo impedia por dos lados (Budget.vue esconde el boton de guardar cuando
            budget_status_id == 2, y BtnActualizarEnVender esta disabled para ese estado), pero el
            endpoint quedaba alcanzable con la sesion abierta. Y llegar aca con un presupuesto
            confirmado significaba borrar y recrear su venta, incluso si ya estaba facturada, porque
            deleteSale() llama a SaleController::destroy() y ese metodo no chequea el AfipTicket.
            Mismo criterio que SaleHelper::motivo_por_el_que_no_se_puede_editar(): la decision vive
            en el back, no solo en el front.
        */
        if ($model->budget_status_id == Self::ESTADO_CONFIRMADO) {

            return response()->json([
                'message' => 'El presupuesto esta confirmado. Anulalo antes de editarlo.',
            ], 422);
        }

        /*
            Lista de precios obligatoria (mision vender-lista-obligatoria, 17/9/2026). Mismo patron
            que `SaleController::update()` y que `aplicar_recargos_directo_a_items` mas abajo: SOLO
            si el request manda la clave. La SPA anterior no manda `price_type_id` en el PUT de
            presupuestos (`vender_presupuestos.js::actualizar()` recien lo manda desde esta mision),
            asi que a secas cualquier edicion desde esa SPA dejaria el presupuesto sin lista y la
            venta que nace al confirmarlo saldria con la del cliente o con ninguna. Clave ausente =
            se preserva lo guardado.

            Clave presente y en null (o en 0, que se lee como null: ver PriceTypeHelper) con la
            cuenta trabajando con listas = 422 ANTES de escribir nada. Desde la tanda 2 de la
            mision (18/9/2026, item A1) este metodo corre en una transaccion, pero el 422 sigue
            yendo antes de abrirla: es una respuesta, no un fallo que haya que revertir. La excepcion
            es la «Precio final» sola, que es el precio del articulo (ver PriceTypeHelper).
        */
        $actualizar_price_type_id = $request->exists('price_type_id');

        $price_type_id_nuevo = null;

        if ($actualizar_price_type_id) {

            $price_type_id_nuevo = PriceTypeHelper::resolver_price_type_id_para_actualizar($request->price_type_id, $this->user());

            if (is_null($price_type_id_nuevo) && PriceTypeHelper::requiere_lista_de_precios($this->user())) {

                Log::info('update budget id '.$id.': rechazado sin lista de precios.');

                return response()->json([
                    'message'               => PriceTypeHelper::mensaje_sin_lista_presupuesto(),
                    'sin_lista_de_precios'  => true,
                ], 422);
            }
        }

        /*
            Moneda y cotizacion del presupuesto (mision 2r-presupuestos-editables, 1/10/2026): editar
            un presupuesto ya generado puede cambiarle la moneda de $ a USD o de USD a $, y la
            cotizacion con la que se preciaron sus renglones tiene que viajar y quedar guardada.
            Hasta hoy `update()` persistia `moneda_id` pero NO `valor_dolar`: un presupuesto pasado
            a dolares quedaba con la cotizacion vieja (o NULL) y la venta que nace al confirmarlo
            --`BudgetHelper::saveSale()` copia `valor_dolar` tal cual-- la heredaba.

            REGLAS (todas COMPATIBLES HACIA ATRAS: la api y la spa no llegan juntas a produccion):

              - Clave ausente (o en null) = se PRESERVA la cotizacion guardada. Es la SPA vieja, que
                no manda `valor_dolar` en el PUT; mismo patron que `moneda_id` e `iva_aplicado` mas
                abajo. Con una asignacion pelada, esa SPA borraria la cotizacion de un presupuesto en
                dolares en cada edicion.
              - Clave con un numero valido (> 0) = se guarda redondeada a 2 decimales, la misma
                funcion que usa `SaleController::store()` (`CotizacionDeVentaHelper`). Se redondea
                porque la columna es DECIMAL(20,2) y `getCost()` convierte con ESTE valor: tiene que
                ser el que despues lee la venta.
              - Clave con un valor que no sirve (0, negativo, texto) y el presupuesto QUEDA en
                dolares = 422. Guardarlo seria perder la cotizacion con la que estan preciados los
                renglones. Con el presupuesto en pesos no se rechaza (la cotizacion no interviene en
                nada) y tampoco se escribe: se preserva la guardada, que sirve si despues se lo
                vuelve a pasar a dolares.
              - El presupuesto CAMBIA a dolares en este request y no hay cotizacion valida ni en el
                request ni guardada = 422. Sin cotizacion no hay precios en dolares que se puedan
                explicar ni venta que se pueda facturar (ver `CotizacionDeVentaHelper`).

            🔴 NO se rechaza la edicion de un presupuesto que YA estaba en dolares con `valor_dolar`
            NULL cuando el request no manda la clave: asi quedaron los presupuestos de 2R (su
            version es vieja y la SPA no la manda), y un 422 aca les impediria guardar cualquier
            cambio. Solo se exige cotizacion a quien la esta tocando o a quien esta pasando a
            dolares. No hay forma de distinguir una cosa de la otra sin mirar si la moneda cambio,
            por eso se lee `$model->moneda_id` (lo guardado) contra la que queda.

            Va ANTES de la transaccion y sin escribir nada, igual que el 422 de lista de precios
            de arriba: es una respuesta, no un fallo que haya que revertir.
        */
        $moneda_que_queda = !is_null($request->moneda_id) ? $request->moneda_id : $model->moneda_id;

        $queda_en_dolares = $moneda_que_queda == CotizacionDeVentaHelper::MONEDA_DOLAR;

        $estaba_en_dolares = $model->moneda_id == CotizacionDeVentaHelper::MONEDA_DOLAR;

        // Lo que se va a guardar: lo guardado, salvo que el request traiga una cotizacion que sirva.
        $valor_dolar_que_queda = $model->valor_dolar;

        if (!is_null($request->valor_dolar)) {

            $valor_dolar_del_request = CotizacionDeVentaHelper::valor_dolar_para_guardar($request->valor_dolar);

            // Redondeada a 2 decimales puede dar 0 (0.004): tampoco sirve, no se guarda un cero.
            if (!is_null($valor_dolar_del_request) && $valor_dolar_del_request > 0) {

                $valor_dolar_que_queda = $valor_dolar_del_request;

            } else if ($queda_en_dolares) {

                Log::info('update budget id '.$id.': rechazado con cotizacion del dolar invalida (valor_dolar '.var_export($request->valor_dolar, true).').');

                return response()->json([
                    'message'               => 'La cotización del dólar tiene que ser un número mayor a cero. Cargá el valor del dólar y volvé a guardar el presupuesto.',
                    'sin_cotizacion_dolar'  => true,
                ], 422);
            }
        }

        if ($queda_en_dolares && !$estaba_en_dolares && !CotizacionDeVentaHelper::es_cotizacion_valida($valor_dolar_que_queda)) {

            Log::info('update budget id '.$id.': rechazado al pasarlo a dolares sin cotizacion del dolar.');

            return response()->json([
                'message'               => 'El presupuesto se pasó a dólares y no tiene cotización. Cargá el valor del dólar y volvé a guardarlo.',
                'sin_cotizacion_dolar'  => true,
            ], 422);
        }

        /*
            El cobro del presupuesto: cuenta corriente o de contado con su reparto (mision
            presupuesto-contado-o-cuenta-corriente, 1/10/2026). Mismo patron que `price_type_id` y
            `valor_dolar` de arriba: la CLAVE AUSENTE no es lo mismo que la clave en 0.

              - Clave `omitir_en_cuenta_corriente` PRESENTE = la manda la SPA de Vender (siempre, junto
                con `selected_payment_methods`) y TAMBIEN EL FORM GENERICO del modulo Presupuestos:
                `getModelToSend()` de `common-vue` (`components/model/Index.vue`) manda en cada PUT
                `{...this.model}`, el modelo entero tal como lo devolvio el listado. O sea que en ese
                form la clave esta SIEMPRE, con el cobro que el presupuesto ya tenia.

                Entonces hay dos casos con la clave presente:

                  a) El cobro del request es IGUAL al guardado (`es_el_cobro_guardado()`: mismas filas
                     normalizadas, sin contar el `__row_id` ni el orden de las claves). Es el form
                     generico editando otra cosa, o la SPA reenviando lo mismo. Se CONSERVA lo guardado
                     tal cual y NO se vuelven a pedir V1, los montos, V4 ni V2: si la caja se cerro
                     desde que se guardo el presupuesto, eso no tiene por que impedir editar una
                     observacion. V3 SI se sigue pidiendo, porque el `total` del request pudo cambiar
                     (cambiaron los renglones) y el reparto guardado ya no suma.

                  b) El cobro CAMBIO. Validacion completa (V1 a V4, 422 antes de escribir nada) y el
                     presupuesto queda de contado si el request lo pide --omitir Y al menos una fila--,
                     o a cuenta corriente y SIN reparto si no. Una SPA vieja que edita (PUT con omitir
                     en 0 y sin reparto) un presupuesto de contado lo pasa a cuenta corriente: es el
                     lado conservador, nunca deja plata sin registrar.

              - Clave AUSENTE = una SPA vieja, o un cliente HTTP que arma el PUT a mano y no sabe de
                cobros. Se PRESERVAN los dos valores guardados: sin esto, cualquier edicion de un campo
                cualquiera (una observacion) pasaria a cuenta corriente un presupuesto cobrado de
                contado, y el cobro que el vendedor armo se perderia en silencio.

                Lo unico que se normaliza es el `omitir` suelto: un presupuesto con un 1 viejo y SIN
                reparto (el residuo de la tanda 2 del 18/9/2026, o una SPA que mando el toggle) vuelve
                a 0, como siempre. Por eso el valor que queda NO es "lo guardado" sino
                `es_de_contado($model)`.

                ⚠️ Con la clave ausente y un presupuesto de contado, NO se valida nada aca: el request
                no habla del cobro. Si esa edicion cambio los renglones, el reparto guardado puede
                haber quedado con un total viejo.

            🔴 LA RED DE VERDAD CONTRA UN COBRO VIEJO ES `validar_para_confirmar()`, que corre al
            confirmar sobre lo que hay en la columna (caja cerrada, metodo borrado, caja de otro
            dueño, reparto que ya no suma). Lo que se valida aca es lo que el request DICE, no lo que
            el presupuesto ya traia.

            Va ANTES de la transaccion, igual que los 422 de arriba: es una respuesta, no un fallo.
        */
        $actualizar_cobro = $request->exists('omitir_en_cuenta_corriente');

        $filas_de_cobro_que_quedan = null;

        // true = la clave vino con el MISMO cobro que ya estaba guardado: no se toca la columna.
        $conserva_el_cobro_guardado = false;

        if ($actualizar_cobro) {

            $conserva_el_cobro_guardado = BudgetCobroHelper::es_el_cobro_guardado($request, $model);

            $cobro_invalido = BudgetCobroHelper::validar_request($request, $conserva_el_cobro_guardado);

            if (!is_null($cobro_invalido)) {

                Log::info('update budget id '.$id.': rechazado por cobro invalido: '.$cobro_invalido['message']);

                return response()->json($cobro_invalido, 422);
            }

            if ($conserva_el_cobro_guardado) {

                $omitir_que_queda = 1;

            } else {

                $filas_de_cobro_que_quedan = BudgetCobroHelper::filas_del_request($request);

                $omitir_que_queda = !is_null($filas_de_cobro_que_quedan) ? 1 : 0;
            }

        } else {

            $omitir_que_queda = BudgetCobroHelper::es_de_contado($model) ? 1 : 0;
        }

        /*
            🔴 EL TOTAL SE VALIDA CUANDO UNA SPA ANTERIOR PODRIA HABERLO DOBLE-DESCONTADO (mision
            descuentos-aplicar-al-precio-del-articulo, 8/10/2026). Se decide ACA, antes de pisar
            `$model->total` con el del request, porque necesita el flag y el total GUARDADOS.

            Este metodo nunca valido el total (`store()` si: compara contra `getTotal()` con margen de 3). Con el flag de
            descuentos en 1 los precios ya traen el descuento adentro, y una SPA que no conoce la
            opcion reabre el presupuesto, vuelve a restar el descuento en su pie y manda un total mas
            chico que el de los renglones: guardarlo dejaria el presupuesto mal, y al confirmarlo la
            venta heredaria ese total. No se corta por la ausencia de la clave porque el form
            generico de Presupuestos es un llamador legitimo sin ella; se valida el total, y solo si
            el request lo MUEVE. El porque completo, en
            `DescuentosEnPreciosEsquemaHelper::requiere_validar_el_total_del_presupuesto()`.
        */
        $validar_el_total = DescuentosEnPreciosEsquemaHelper::requiere_validar_el_total_del_presupuesto($model, $request);

        /*
            🔴 TODO LO QUE SIGUE ES UNA SOLA TRANSACCION (tanda 2 de la mision
            vender-lista-obligatoria, 18/9/2026, item A1). Hasta hoy este metodo era el unico de la
            clase sin `DB::beginTransaction()` ni try/catch: store(), duplicate(), confirmar() y
            anular() envuelven todo. Y el orden de adentro lo hacia peligroso: el `save()` de los
            campos y el detach TOTAL de los articulos (`BudgetHelper::attachArticles()` empieza por
            `detach()`) van ANTES de `attachArticles()`, `attachCombos()` y `checkStatus()`. Un
            fallo en cualquiera de esos tres —un renglon mal formado, un `budget_status_id` que no
            existe y deja `$budget->budget_status` en null— respondia 500 con el `total` ya
            cambiado y el presupuesto SIN RENGLONES, o con los renglones a medias. El vendedor veia
            un error y, si volvia a abrir el presupuesto, lo encontraba vacio.

            Los 404 y 422 de arriba quedan afuera a proposito: no escriben nada y no tienen que
            abrir ni cerrar nada. El orden de lo de adentro NO se cambia; solo se lo hace atomico.
            Mismo estilo que store(): `report()` a mano porque el reporter global solo corre para
            excepciones no manejadas.
        */
        DB::beginTransaction();

        try {

            // Confirmar y anular toman primero el presupuesto. Mantener el orden presupuesto, cuenta y stock.
            BudgetPdfIva::lock_snapshot_for_update($model);

            /*
                Candado de la cuenta corriente del cliente que tenía y del que queda. Cuando un
                cambio de estado crea o revierte una venta, la cuenta se bloquea antes del stock,
                igual que al editar una venta. Ver CuentaCorrienteLock.
            */
            CuentaCorrienteLock::bloquear('client', [$model->client_id, $request->client_id]);

            /*
                Se lee el estado GUARDADO antes de pisarlo con el del request: es lo que despues permite
                saber si el estado cambio de verdad en este update.
            */
            $estado_anterior = $model->budget_status_id;

            $model->client_id                 = $request->client_id;
            $model->start_at                  = $request->start_at;
            $model->finish_at                 = $request->finish_at;
            $model->observations              = $request->observations;
            $model->total                     = $request->total;
            /*
                El monto del total forzado, asignado PELADO y junto a `total` (mision
                forzar-total-por-monto, 17/9/2026).

                🔴 Sin guarda de `$request->exists()`, al reves que `aplicar_recargos_directo_a_items`
                cinco lineas mas abajo, y por el mismo motivo que en `SaleController::update()`: el
                monto esta definido CONTRA el total de la linea de arriba, que se asigna pelado. Los dos
                se escriben juntos o el presupuesto queda con un total sin forzar y un monto de forzado
                viejo colgando, y en ese estado `BudgetHelper::getTotal()` suma el monto de mas y el
                proximo guardado muere con "El total del presupuesto no corresponde con los productos
                ingresados".

                ⚠️ Adentro de la guarda de esquema por el mismo motivo que el alta: entre que el deploy
                sube los archivos y corre las migraciones, la columna puede no existir y esta asignacion
                tumbaria la actualizacion de cualquier presupuesto. Ver `ForzarTotalEsquemaHelper`.
            */
            if (ForzarTotalEsquemaHelper::hay_columna_en_budgets()) {
                $model->forzar_total_monto    = SaleHelper::normalized_forzar_total_monto($request);
            }
            $model->budget_status_id          = $request->budget_status_id;
            // Una sucursal borrada se reemplaza solo si el request trae una DISTINTA de la guardada: el
            // presupuesto viejo conserva la suya (D2). Ver SucursalVigenteHelper::resolver_al_editar().
            $model->address_id                = SucursalVigenteHelper::resolver_al_editar($request->address_id, $model->address_id, $this->userId(), $this->userId(false), 'BudgetController@update');
            // Misma guarda que en SaleController::update(): sin la clave, la lista guardada no se toca.
            if ($actualizar_price_type_id) {
                $model->price_type_id         = $price_type_id_nuevo;
            }
            /*
                Cuenta corriente (0) o de contado (1), ya resuelto y validado antes de la transaccion
                (ver "El cobro del presupuesto" arriba). Hasta la mision presupuesto-contado-o-cuenta-
                corriente (1/10/2026) esto fijaba 0 pase lo que mandara el request (decision de
                Lucas, 18/9/2026, "un presupuesto no se omite"); sigue siendo 0 salvo que el request
                traiga ademas un reparto de metodos de pago.
            */
            $model->omitir_en_cuenta_corriente = $omitir_que_queda;

            /*
                El reparto, SOLO si el request hablo del cobro (clave presente) Y lo CAMBIO: con la clave
                ausente, o presente con el mismo cobro que ya estaba (el form generico reenvia el
                modelo entero), el guardado no se toca --queda tal cual, con su `__row_id` y todo--.
                null = sin reparto (pasa a cuenta corriente). Por la guarda de esquema: entre que el
                deploy sube los archivos y corre las migraciones la columna puede no existir, y esta
                asignacion tumbaria la edicion de cualquier presupuesto. Ver
                `CobroPresupuestoEsquemaHelper`.
            */
            if ($actualizar_cobro && !$conserva_el_cobro_guardado) {
                CobroPresupuestoEsquemaHelper::asignar_al_modelo($model, $filas_de_cobro_que_quedan);
            }

            $model->surchages_in_services     = $request->surchages_in_services;
            $model->discounts_in_services     = $request->discounts_in_services;
            /*
                Se PRESERVA el valor guardado si el request no trae el campo, igual que `discount_stock`
                e `iva_aplicado` dos lineas mas abajo, y a diferencia de `SaleController::update()`, que
                lo asigna pelado.

                El motivo es la SPA VIEJA, no la actual: `vender_presupuestos.js::actualizar()` SI manda
                este campo desde esta misma tanda, pero la api y la spa no llegan juntas a produccion y
                entre un despliegue y el otro hay una ventana con la spa anterior, que no lo manda.

                Con una asignacion pelada --como la de `SaleController::update()`-- ese PUT dejaria el
                flag en null con los precios del pivot todavia recargados. Y no falla ahi, que es lo
                peligroso: `update()` no valida el total como `store()`, asi que el presupuesto se
                guarda mal y recien al confirmarlo la venta nace inflada el porcentaje del recargo.
            */
            $model->aplicar_recargos_directo_a_items = !is_null($request->aplicar_recargos_directo_a_items)
                                                        ? $request->aplicar_recargos_directo_a_items
                                                        : $model->aplicar_recargos_directo_a_items;
            /*
                La hermana para descuentos (misión descuentos-aplicar-al-precio-del-articulo,
                8/10/2026), con la MISMA regla de preservación y por el mismo motivo que la de arriba:
                una SPA anterior a esta misión no manda la clave, y asignarla pelada dejaría el flag
                en null con los precios del pivot todavía descontados; `update()` no valida el total
                como `store()`, así que el presupuesto se guardaría mal y recién al confirmarlo la
                venta nacería con el descuento restado DOS veces. Pasa por la guarda de esquema: en la
                ventana del deploy la columna no existe.
            */
            DescuentosEnPreciosEsquemaHelper::asignar_flag_en_update($model, $request->aplicar_descuentos_directo_a_items, 'budgets');
            // Sin la clave se preserva la guardada (columna NOT NULL): mismo motivo que el default 1 de store().
            $model->moneda_id                 = !is_null($request->moneda_id) ? $request->moneda_id : $model->moneda_id;
            /*
                Ya resuelta y validada antes de la transaccion (ver "Moneda y cotizacion" arriba).
                ⚠️ Tiene que asignarse ANTES de `save()` y de `attachArticles()`: `SaleHelper::getCost()`
                cotiza el costo de cada renglon con la `moneda_id` y el `valor_dolar` del presupuesto
                EN MEMORIA, y con la cotizacion vieja el costo quedaria convertido a otro valor.
            */
            $model->valor_dolar               = $valor_dolar_que_queda;
            $model->sale_status_id           = $request->sale_status_id;
            $model->discount_stock            = !is_null($request->discount_stock) ? $request->discount_stock : $model->discount_stock;
            $model->iva_aplicado              = !is_null($request->iva_aplicado) ? $request->iva_aplicado : $model->iva_aplicado;
            // Mismo patrón que iva_aplicado: si no viene en el PUT (SPA vieja), se preserva lo guardado.
            // Pasa por la guarda de esquema: en la ventana del deploy la columna puede no estar.
            IvaEnArticulosSinIvaEsquemaHelper::asignar_en_update($model, $request->iva_en_articulos_sin_iva, 'budgets');

            $model->save();
            GeneralHelper::attachModels($model, 'discounts', $request->discounts, ['percentage'], false);
            GeneralHelper::attachModels($model, 'surchages', $request->surchages, ['percentage'], false);
        
            $previus_articles = $model->articles;

            BudgetHelper::attachArticles($model, $request->articles, true);
            BudgetHelper::attachServices($model, $request->services);
            BudgetHelper::attachPromocionVinotecas($model, $request->promocion_vinotecas);
            /*
                Va DESPUES de los otros tres y antes de `checkStatus()`: si este update confirma el
                presupuesto, `checkStatus()` crea la venta leyendo `$budget->combos` de la base, asi que
                los combos ya tienen que estar adjuntados.
            */
            BudgetHelper::attachCombos($model, $request->combos);
            // Capturar después de adjuntar para cotejar contra el precio realmente persistido.
            BudgetPdfIva::capture($model, $request->all());

            /*
                La validacion del total que `store()` hace con estos mismos numeros: la diferencia
                absoluta entre `getTotal()` y el total del request no puede pasar de 3. Va despues de
                adjuntar los renglones (`getTotal()` los lee de la base) y ANTES de `checkStatus()`:
                un rechazo no puede haber confirmado ni creado nada. El `throw` cae en el
                `catch (\Throwable)` de abajo, que revierte la transaccion entera: no queda escrito
                ni el total, ni los renglones, ni el flag. Mismo mensaje que el alta.
            */
            if ($validar_el_total) {

                $diferencia_del_total = abs((int) BudgetHelper::getTotal($model) - (int) $model->total);

                if ($diferencia_del_total > 3) {

                    Log::info('update budget id '.$id.': total mal para presupuesto con los descuentos adentro de los precios. getTotal: '.(int) BudgetHelper::getTotal($model).', total del request: '.(int) $model->total);

                    throw new Exception('El total del presupuesto no corresponde con los productos ingresados');
                }
            }

            /*
                🔴 checkStatus() SOLO si el estado cambio de verdad.

                Hasta el 21/8/2026 esto se llamaba en cada update, y checkStatus() arranca siempre por
                deleteCurrentAcount() + deleteSale() antes de mirar el estado. O sea que guardar un
                presupuesto confirmado —aunque no se le tocara nada— borraba su venta y creaba una
                nueva CON NUMERO NUEVO (saveSale usa $ct->num('sales')), devolviendo y volviendo a
                descontar el stock y rehaciendo el movimiento de cuenta corriente.

                El guard del estado confirmado de mas arriba ya corta el caso peor. Esta condicion cubre
                el resto: un update que no toca el estado no tiene por que pasar por el borrado.

                Por que condicional y no sacarlo del todo (decision de Lucas, 21/8/2026): asi una SPA
                todavia no actualizada, que confirma cambiando el select y guardando, sigue creando la
                venta igual. El orden de despliegue entre api y spa deja de importar.
            */
            if ($estado_anterior != $model->budget_status_id) {

                BudgetHelper::checkStatus($this->fullModel('Budget', $model->id), $previus_articles);
            }

            DB::commit();

            /*
                La notificacion va DESPUES del commit, como en confirmar() y anular(): una
                notificacion de un update que despues se revierte le anunciaria a la SPA un
                presupuesto que no cambio.
            */
            $this->sendAddModelNotification('Budget', $model->id);
            return response()->json(['model' => $this->fullModel('Budget', $model->id)], 200);

        } catch (CobroDePresupuestoInvalidoException $e) {

            /*
                Este PUT confirmo un presupuesto de contado (el estado cambio) y su cobro guardado ya
                no sirve. Tipicamente se conservo el cobro guardado (la clave no viajo, o viajo con el
                mismo cobro: el form generico reenvia el modelo entero y ahi NO se revalidan la caja ni
                el metodo) y desde que se guardo la caja se cerro, el metodo se borro o la caja paso a
                otro dueño. Rollback completo (renglones y campos vuelven a como estaban) y 422 con el
                cuerpo de la validacion, no 500. Ver `confirmar()`, que tiene el mismo catch por el
                mismo motivo.
            */
            DB::rollBack();

            return response()->json($e->getCuerpo(), 422);

        } catch (\App\Exceptions\CotizacionPorArticuloInvalidaException $e) {
            DB::rollBack();
            $errores = $e->errors();
            $primero = reset($errores);
            return response()->json(['message' => $primero[0], 'errors' => $errores], 422);

        } catch (\Throwable $e) {

            DB::rollBack();

            if ($e instanceof \Illuminate\Validation\ValidationException && isset($e->errors()['cuenta_corriente'])) { throw $e; }

            // report() a mano por el mismo motivo que en store(): el reporter global solo corre
            // para excepciones NO manejadas, y esta la capturamos nosotros.
            report($e);

            return response()->json(['error' => true, 'message' => $e->getMessage()], 500);
        }
    }

    /**
     * Confirma un presupuesto y le crea la venta.
     *
     * Reemplaza al gesto viejo de cambiar el select de estado y guardar el presupuesto entero
     * (pedido de Lucas en el audio 2.6 del volcado y en prompt_161). La diferencia no es solo de
     * comodidad: por el camino de `update()` la confirmacion viajaba adentro de un guardado
     * completo, asi que confirmar y editar eran el mismo request y no se podian distinguir.
     *
     * Idempotente a proposito: confirmar dos veces no crea dos ventas.
     *
     * @param  int|string $id
     * @return \Illuminate\Http\JsonResponse
     */
    public function confirmar($id) {

        /*
            El usuario se resuelve ANTES de abrir la transacción (misión
            cuenta-corriente-carrera-y-velocidad, 23/9/2026): puede leer la base, y adentro esa
            lectura común sería la primera de la transacción, antes de los candados del presupuesto y
            de la cuenta corriente.
        */
        $user_id = $this->userId();

        DB::beginTransaction();

        try {

            /*
                lockForUpdate ademas del filtro por usuario: sin el, dos POST simultaneos —dos
                pestañas, el modal abierto sobre el listado (que monta DOS instancias del boton,
                cada una con su propio `loading`), o un reintento del cliente HTTP— leen los dos
                "no hay venta" y crean DOS. Y despues no se puede arreglar desde la interfaz,
                porque anular() borra una sola con ->first() y deja la otra viva.

                El chequeo de `loading` del boton es por instancia: no coordina nada entre
                pestañas. La exclusion tiene que estar acá.
            */
            $model = Budget::where('id', $id)
                            ->where('user_id', $user_id)
                            ->lockForUpdate()
                            ->first();

            if (is_null($model)) {
                DB::rollBack();
                return response()->json(['message' => 'El presupuesto no existe.'], 404);
            }

            /*
                🔴 Candado de la cuenta corriente del cliente, después del del presupuesto y antes de
                cualquier lectura común (misión cuenta-corriente-carrera-y-velocidad, 23/9/2026):
                confirmar crea la venta y su movimiento en la cuenta corriente. Tomarlo acá, y no
                recién cuando CurrentAcountFromSaleHelper lo pide, deja el mismo orden que la edición
                de una venta (cuenta antes que stock) y evita que las dos se esperen en círculo.
            */
            CuentaCorrienteLock::bloquear('client', $model->client_id);

            /*
                Sin withTrashed: una venta borrada por una anulacion anterior no cuenta como venta
                existente, justamente para que se pueda volver a confirmar despues de anular.
            */
            $venta_existente = Sale::where('budget_id', $model->id)->first();

            if ($model->budget_status_id == Self::ESTADO_CONFIRMADO && !is_null($venta_existente)) {

                DB::commit();

                return response()->json(['model' => $this->fullModel('Budget', $model->id)], 200);
            }

            $model->budget_status_id = Self::ESTADO_CONFIRMADO;
            $model->save();

            /*
                saveSale() tiene su propio guard `is_null($budget->sale)`, asi que un presupuesto que
                quedo confirmado sin venta (estado inconsistente) se repara al confirmarlo de nuevo.

                El segundo parametro es $previus_articles, que checkStatus/saveSale/attachSaleArticles
                se pasan entre si y ninguno lee. Se manda la coleccion actual para no cambiar la firma,
                que la usan tambien store() y update().
            */
            BudgetHelper::saveSale($this->fullModel('Budget', $model->id), $model->articles);

            DB::commit();

            $this->sendAddModelNotification('Budget', $model->id);

            return response()->json(['model' => $this->fullModel('Budget', $model->id)], 200);

        } catch(CobroDePresupuestoInvalidoException $e) {

            /*
                🔴 El cobro guardado en un presupuesto "de contado" ya no se puede aplicar (mision
                presupuesto-contado-o-cuenta-corriente, 1/10/2026): la caja se cerro, el metodo de pago
                se borro o el presupuesto se edito por otro camino y su reparto quedo con un total
                viejo. `BudgetHelper::saveSale()` lo detecta ANTES de crear la venta, pero el
                `save()` del estado "Confirmado" de arriba ya corrio: el rollback es lo que deja el
                presupuesto sin confirmar, sin venta y sin stock descontado.

                422 con el cuerpo de la validacion (`cobro_invalido`, y `caja_cerrada` o
                `sin_metodo_de_pago`) y no 500: es una respuesta del negocio, no un fallo, y no hay
                nada que reportar. Va ANTES del `catch (\Throwable)` de abajo, que lo trataria como un
                fallo comun.
            */
            DB::rollBack();

            return response()->json($e->getCuerpo(), 422);

        } catch(\Throwable $e) {

            DB::rollBack();

            if ($e instanceof \Illuminate\Validation\ValidationException && isset($e->errors()['cuenta_corriente'])) { throw $e; }

            /*
                Sin transaccion, un fallo a mitad de saveSale() dejaba la venta creada, el stock ya
                descontado y el presupuesto en estado 2, con un 500 en la cara del usuario. El caso
                concreto que lo dispara: un cliente sin `credit_accounts` para la moneda del
                presupuesto hace que CurrentAcountFromSaleHelper reviente en su linea 54, DESPUES de
                haber creado la venta y descontado el stock.

                report() a mano por el mismo motivo que en store(): el reporter global solo corre
                para excepciones NO manejadas, y esta la capturamos nosotros.
            */
            report($e);

            return response()->json(['error' => true, 'message' => $e->getMessage()], 500);
        }
    }

    /**
     * Anula un presupuesto confirmado: le borra la venta y lo devuelve a "Sin confirmar".
     *
     * 🔴 Antes de esto NO habia forma de desconfirmar un presupuesto desde la interfaz. El select de
     * estado solo se puede cambiar guardando, y `Budget.vue` esconde el boton de guardar cuando el
     * presupuesto esta confirmado: un confirmado era un callejon sin salida.
     *
     * @param  int|string $id
     * @return \Illuminate\Http\JsonResponse
     */
    public function anular($id) {

        DB::beginTransaction();

        try {

            $model = Budget::where('id', $id)
                            ->where('user_id', $this->userId())
                            ->lockForUpdate()
                            ->first();

            if (is_null($model)) {
                DB::rollBack();
                return response()->json(['message' => 'El presupuesto no existe.'], 404);
            }

            if ($model->budget_status_id != Self::ESTADO_CONFIRMADO) {
                DB::rollBack();
                return response()->json(['message' => 'El presupuesto no esta confirmado.'], 422);
            }

            $sale = Sale::where('budget_id', $model->id)->first();

            /*
                🔴 Se valida ANTES de tocar nada. Un 422 no puede dejar el presupuesto desconfirmado
                con la venta viva: quedarian los dos estados peleados.

                Se pregunta por la regla completa y no solo por la factura (decision de Lucas,
                21/8/2026). El motivo es que BudgetHelper::deleteSale() llama a
                SaleController::destroy() con un Request vacio: si la venta ya movio una caja, borrarla
                la compensaria (desde el 9/12/2026 es el default) y regenerarla dejaria el movimiento
                de caja duplicado en vez de actualizado. La regla de motivo_por_el_que_no_se_puede_editar() ya cubre ese caso y
                varios mas (facturada, cerrada, mas de un metodo de pago), y esta centralizada desde
                el 3/8/2026 justamente para no duplicarla en cada controlador.
            */
            if (!is_null($sale)) {

                /*
                    El segundo argumento en true es el criterio CONSERVADOR de tickets:
                    cualquier AfipTicket congela la anulacion, tambien uno sin CAE. Desde el
                    24/8/2026 la EDICION de la venta solo se congela con CAE (decision de
                    Lucas: un rechazado no existe ante ARCA y no debe trabar el mostrador),
                    pero anular BORRA la venta, y con un ticket pendiente-sin-respuesta el
                    borrado podria dejar un CAE huerfano si ARCA aprueba despues. La politica
                    de anulacion queda como estaba hasta que Lucas la revise.
                */
                $motivo = SaleHelper::motivo_por_el_que_no_se_puede_editar($sale, true);

                if (!is_null($motivo)) {
                    DB::rollBack();
                    return response()->json(['message' => $motivo], 422);
                }

                /*
                    Y la regla de BORRADO, que no es la misma (mision venta-facturada-no-se-borra,
                    5/10/2026): la de edicion no mira la consolidacion, asi que la venta original de
                    una consolidada con tickets pasaba y llegaba a deleteSale(), donde destroy() la
                    frena. Se pregunta aca para responder 422 antes de tocar nada.
                */
                $motivo = DeleteSaleHelper::motivo_por_el_que_no_se_puede_eliminar($sale);

                if (!is_null($motivo)) {
                    DB::rollBack();
                    return response()->json(['message' => $motivo], 422);
                }

                BudgetHelper::deleteSale($model);
            }

            /*
                Va FUERA del `if ($sale)`: el movimiento de cuenta corriente se busca por budget_id,
                no depende de que exista la venta. Hoy es un no-op porque nadie llama a
                BudgetHelper::saveCurrentAcount() desde presupuestos, pero si esas filas vuelven a
                existir, un presupuesto confirmado SIN venta tiene que poder limpiarlas igual.
            */
            BudgetHelper::deleteCurrentAcount($model);

            $model->budget_status_id = Self::ESTADO_SIN_CONFIRMAR;
            $model->save();

            DB::commit();

            $this->sendAddModelNotification('Budget', $model->id);

            return response()->json(['model' => $this->fullModel('Budget', $model->id)], 200);

        } catch(\Throwable $e) {

            DB::rollBack();

            if ($e instanceof \Illuminate\Validation\ValidationException && isset($e->errors()['cuenta_corriente'])) { throw $e; }

            /*
                Sin transaccion, si deleteSale() reventaba a mitad quedaba el presupuesto todavia
                confirmado, sin su movimiento de cuenta corriente y con la venta viva. Mismo criterio
                que store() y duplicate(), que ya envolvian todo.
            */
            report($e);

            return response()->json(['error' => true, 'message' => $e->getMessage()], 500);
        }
    }

    public function destroy($id) {

        /*
            Mision asistente-truvari-pedidos-fallidos (13/11/2026, B8): el asistente borra
            presupuestos por esta ruta (proponer_borrado_por_pantalla). Antes era `Budget::find($id)`
            sin dueño ni estado: un id ajeno se borraba igual, y un confirmado tambien (el comentario
            de abajo dice que no se puede, pero nada lo frenaba). Ahora solo los del dueño (404 si no)
            y un confirmado da 422 con el camino: se anula primero. Protege tambien a la pantalla.
        */
        $model = Budget::where('id', $id)
                        ->where('user_id', $this->userId())
                        ->first();

        if (is_null($model)) {
            return response()->json(['message' => 'El presupuesto no existe.'], 404);
        }

        if ($model->budget_status_id == Self::ESTADO_CONFIRMADO) {
            return response()->json(['message' => 'El presupuesto N° '.$model->num.' esta confirmado y no se puede eliminar: primero hay que anularlo.'], 422);
        }

        // Quito esto porque los presupuestos confirmados no se pueden eliminar, y los sin confirmar no impactan en la cuenta corriente
        // if (BudgetHelper::deleteCurrentAcount($model)) {
            
        //     CurrentAcountHelper::checkSaldos($model->credit_account_id);
        //     SaleHelper::deleteSaleFrom('budget', $model->id, $this);
        //     $this->sendAddModelNotification('client', $model->client_id, false);
        // }

        $model->delete();
        ImageController::deleteModelImages($model);
        $this->sendDeleteModelNotification('Budget', $model->id);
        return response(null);
    }

    function pdf(Request $request, $id, $with_prices, $with_images) {
        $budget = Budget::find($id);

        if (is_null($budget)) {
            abort(404);
        }

        // Nombres extendidos (ticket 205, misión 76): «Cliente - Presupuesto N.pdf» si el dueño lo prendió.
        if (SalePdfFileNameHelper::extended_names_enabled($budget->user_id)) {
            SalePdfFileNameHelper::emit_budget_pdf_with_extended_name($budget, $request, $with_prices, $with_images);
            return;
        }

        /**
         * Diseño de PDF (`?pdf_column_profile_id=`): SOLO con ese parámetro se imprime con
         * `ProfileDocumentPdf`. Sin él, el PDF es el de siempre (`BudgetPdf`), sin ningún cambio:
         * los links de WhatsApp que ya recibieron los clientes y las pestañas viejas de la SPA no
         * mandan el parámetro y tienen que seguir imprimiendo lo mismo. En la rama del diseño,
         * `with_prices` y `with_images` se ignoran: el diseño manda.
         *
         * El perfil se busca con el dueño DEL PRESUPUESTO y nunca con el usuario logueado (la ruta
         * es pública por id): un id de otro dueño o inexistente cae al default del dueño, y si el
         * dueño no tiene ningún diseño de presupuesto todavía, al PDF de siempre.
         */
        if ($request->filled('pdf_column_profile_id')) {

            $profile = PdfColumnService::get_profile_for_print(
                $budget->user_id,
                'budget',
                $request->query('pdf_column_profile_id'),
                null
            );

            if ($profile) {
                /**
                 * Si el diseño falla al dibujarse, `try_render()` devuelve null (y deja el error en
                 * el log) y se cae al PDF de siempre: este link lo abre el cliente final por WhatsApp.
                 */
                $pdf = ProfileDocumentPdf::try_render(new BudgetPdfDocument($budget), $profile);

                if ($pdf) {
                    $pdf->emit();
                }
            }
        }

        $pdf = new BudgetPdf($budget, $with_prices, $with_images);
    }
}
