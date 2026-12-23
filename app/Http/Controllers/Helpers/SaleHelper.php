<?php

namespace App\Http\Controllers\Helpers;

use App\Http\Controllers\Helpers\sale\CotizacionPorArticuloHelper;
use App\Http\Controllers\Helpers\sale\DescuentoAutomaticoDelTicketHelper;

use App\Http\Controllers\AfipWsController;
use App\Http\Controllers\ClientController;
use App\Http\Controllers\CommissionController;
use App\Http\Controllers\Controller;
use App\Http\Controllers\CurrentAcountController;
use App\Http\Controllers\Helpers\AfipHelper;
use App\Http\Controllers\Helpers\Afip\AfipNotaCreditoHelper;
use App\Http\Controllers\Helpers\ArticleHelper;
use App\Http\Controllers\Helpers\CurrentAcountAndCommissionHelper;
use App\Http\Controllers\Helpers\CurrentAcountFromSaleHelper;
use App\Http\Controllers\Helpers\CurrentAcountHelper;
use App\Http\Controllers\Helpers\DiscountHelper;
use App\Http\Controllers\Helpers\GeneralHelper;
use App\Http\Controllers\Helpers\MessageHelper;
use App\Http\Controllers\Helpers\Numbers;
use App\Http\Controllers\Helpers\PaymentMethodHelper;
use App\Http\Controllers\Helpers\SaleModificationsHelper;
use App\Http\Controllers\Helpers\UserHelper;
use App\Http\Controllers\Helpers\comisiones\ComisionesHelper;
use App\Http\Controllers\Helpers\sale\ArticlePurchaseHelper;
use App\Http\Controllers\Helpers\combo\ComboCostoDeVentaHelper;
use App\Http\Controllers\Helpers\sale\ComboHelper;
use App\Http\Controllers\Helpers\sale\CotizacionDeVentaHelper;
use App\Http\Controllers\Helpers\sale\CostoDeLineaDeVentaHelper;
use App\Http\Controllers\Helpers\sale\CostoDeVentaHelper;
use App\Http\Controllers\Helpers\sale\IvaDeVentaHelper;
use App\Http\Controllers\Helpers\sale\DescuentosEnPreciosEsquemaHelper;
use App\Http\Controllers\Helpers\sale\PromocionVinotecaHelper;
use App\Http\Controllers\Helpers\sale\RecargosEnPreciosEsquemaHelper;
use App\Http\Controllers\Helpers\sale\SaleCajaHelper;
use App\Http\Controllers\Helpers\sale\SaleTotalesHelper;
use App\Http\Controllers\Helpers\sale\UpdateHelper;
use App\Http\Controllers\Helpers\sale\VentaOfflineHelper;
use App\Http\Controllers\Helpers\puntos\PuntosAcumulacionHelper;
use App\Http\Controllers\Helpers\comisiones\ventasTerminadas\VentaTerminadaComisionesHelper;
use App\Http\Controllers\SaleController;
use App\Http\Controllers\SellerCommissionController;
/*
 * Import que faltaba: returnToStock() hace `new StockMovementController()` y sin esta línea
 * PHP lo resolvía a App\Http\Controllers\Helpers\StockMovementController (inexistente).
 * Nunca se notó porque el único camino que llega ahí (el panel NC de Vender) reventaba
 * antes por la firma vieja de notaCredito(), corregida el 24/8/2026.
 */
use App\Http\Controllers\Stock\StockMovementController;
use App\Http\Controllers\Helpers\Devoluciones\ValidarDevolucionHelper;
use App\Models\AfipTicket;
use App\Models\Article;
use App\Models\ArticleVariant;
use App\Models\Caja;
use App\Models\Cart;
use App\Models\Client;
use App\Models\Commissioner;
use App\Models\CreditAccount;
use App\Models\CurrentAcount;
use App\Models\CurrentAcountPaymentMethodDiscount;
use App\Models\Cuota;
use App\Models\Discount;
use App\Models\Iva;
use App\Models\Sale;
use App\Models\SaleType;
use App\Models\SellerCommission;
use App\Models\Service;
use App\Models\StockMovement;
use App\Models\User;
use App\Models\Variant;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;


class SaleHelper extends Controller {

    static function set_total_sales($user_id) {

        $sales = Sale::where('user_id', $user_id)
                        ->orderBy('created_at', 'ASC')
                        ->get();

        echo count($sales).' ventas <br> ';

        foreach ($sales as $sale) {
            
            $sale->total = Self::getTotalSale($sale);
            $sale->timestamps = false;

            $sale->save();
        }

        echo 'Termino <br> ';
    }

    static function update_total_sale($sale) {
        $sale->total = Self::getTotalSale($sale);
        $sale->save();
    }

    static function get_se_esta_confirmando($request, $sale) {
        // Una venta del pedido reservado todavía no descontó mientras estuvo en revisión.
        // También puede llegar directo de to_check a confirmada por API: restar el previo daría
        // cero y consumiría la reserva sin sacar físicamente las unidades.
        if ($sale->order_id && ($sale->to_check || $sale->checked)
            && !$request->to_check && !$request->checked
            && \App\Http\Controllers\Helpers\Order\ReservaStockWebHelper::hay_esquema()) {
            $pedido = \App\Models\Order::where('id', $sale->order_id)->first();
            if ($pedido && $pedido->reserva_stock_web && !$pedido->reserva_stock_web_consumida) {
                return true;
            }
            // Pedido eliminado: la venta en revisión nunca descontó stock, así que su primera
            // confirmación debe descontar la cantidad completa (igual que con el pedido vivo).
            if (!$pedido) {
                return true;
            }
        }
        if ($request->confirmed && $sale->checked) {
            return true;
        }
        return false;
    }

    static function get_terminada($to_check, $fecha_entrega) {
        if (UserHelper::hasExtencion('check_sales') && $to_check) {
            return 0;
        }

        if (UserHelper::hasExtencion('ventas_con_fecha_de_entrega') && $fecha_entrega) {
            return 0;
        }

        return 1;
    }

    static function get_terminada_at($to_check, $fecha_entrega) {
        if (Self::get_terminada($to_check, $fecha_entrega)) {
            return Carbon::now();
        }
        return null;
    }

    /**
     * Reabre una venta terminada cuando, editandola, se le asigna una fecha de entrega que antes no
     * tenia. Muta el modelo pero NO lo guarda: lo persiste el `save()` que ya hace `update()`.
     *
     * Una venta nacida de un pedido de la tienda queda `terminada = 1` porque el pedido no traia
     * fecha (`CreateSaleOrderHelper::is_terminada()`); si despues se le pone fecha, tiene que
     * aparecer en Por entregar, que solo lista `terminada = 0`. `store()` ya resuelve esto en el
     * alta con `get_terminada()`; el update nunca recalculaba nada.
     *
     * Solo reabre si la fecha anterior estaba vacia: cambiar una fecha por otra no reabre una venta
     * que alguien marco terminada a mano, y con la misma fecha no hay nada que decidir. Sin la
     * extension `ventas_con_fecha_de_entrega` no hace nada (mismo criterio que `get_terminada()`).
     * No toca `confirmed`, `to_check` ni `checked`: son del circuito de chequeo de deposito.
     *
     * @param  \App\Models\Sale  $sale
     * @param  mixed  $fecha_anterior  Valor de `fecha_entrega` ANTES de asignar el nuevo.
     * @param  mixed  $fecha_nueva
     * @return bool  true si reabrio la venta.
     */
    static function reabrir_si_se_asigna_fecha_de_entrega($sale, $fecha_anterior, $fecha_nueva) {
        if (!empty($fecha_anterior) || empty($fecha_nueva)) {
            return false;
        }

        if (!$sale->terminada) {
            return false;
        }

        if (!UserHelper::hasExtencion('ventas_con_fecha_de_entrega')) {
            return false;
        }

        $sale->terminada    = 0;
        $sale->terminada_at = null;

        return true;
    }

    /**
     * El `created_at` que se va a guardar en un ALTA, a partir de la fecha que eligio el usuario.
     *
     * 🔴 ES EL UNICO LUGAR DONDE SE INTERPRETA EL CAMPO, para los dos flujos que lo usan: el alta
     * de una venta (`SaleController::store()`) y el alta de una compra a proveedor
     * (`ProviderOrderController::store()`). Si aparece un tercero, llama a este metodo; no se
     * copia el parseo.
     *
     * 🔴 POR QUE LA HORA ACTUAL Y NO MEDIANOCHE. Un `<input type="date">` manda solo `YYYY-MM-DD`.
     * Guardar eso tal cual dejaria TODAS las ventas del dia a las `00:00:00`, y eso rompe tres
     * cosas que hoy funcionan:
     *   (a) el cierre de caja por turno (`ResumenCajaController:69-78` acota por `desde`/`hasta`
     *       CON hora, no por dia);
     *   (b) la guarda anti-duplicados del doble clic (`SaleController::venta_ya_cread()`, que
     *       mira una ventana de 5 segundos alrededor de este mismo instante);
     *   (c) el desempate por `created_at` de los movimientos de cuenta corriente.
     * Con la hora actual, el caso normal —el usuario no toca el campo, la fecha es hoy— guarda
     * exactamente lo mismo que hoy: cero cambio de comportamiento en el 99% de las ventas.
     *
     * 🔴 POR QUE LISTA BLANCA Y NO PARSEO LIBRE. Medido el 21/9/2026: reasignar un `created_at`
     * que viajo como ISO con `Z` lo corre +3 horas (`toArray()` serializa en UTC y al volver a
     * asignarlo se reinterpreta en la zona local). Por eso esto NO es un `try/catch` alrededor de
     * `Carbon::parse()` que acepte cualquier cosa parseable: se acepta EXACTAMENTE `YYYY-MM-DD` y
     * nada mas. Cualquier otro valor —null, vacio, un ISO con `Z`, basura, una fecha imposible
     * como `2026-13-45`— cae al comportamiento de siempre: `Carbon::now()`.
     *
     * @param  mixed  $valor  Lo que mando el front en la clave `created_at`.
     * @return \Carbon\Carbon
     */
    /** La ausencia sigue siendo compatible; una fecha explícita inválida nunca se cambia en silencio. */
    public static function error_fecha_de_venta($request) {
        if ($request->exists('created_at') && is_null(Self::dia_pedido($request->input('created_at')))) {
            return ['message' => 'La fecha de la venta está vacía o no es válida. Elegí una fecha válida en Fecha y volvé a guardar.',
                'errors' => ['created_at' => ['Elegí una fecha válida con formato AAAA-MM-DD.']]];
        }
        return null;
    }

    static function resolver_created_at($valor) {
        $ahora = Carbon::now();

        $dia = Self::dia_pedido($valor);

        if (is_null($dia)) {
            return $ahora;
        }

        return Carbon::create($dia[0], $dia[1], $dia[2], $ahora->hour, $ahora->minute, $ahora->second);
    }

    /**
     * El `created_at` del alta de una venta que se SUBE desde el equipo, con la hora en que se
     * guardó ahí y no la de la subida (misión ingreso-sin-internet, 23/10/2026).
     *
     * `resolver_created_at()` arma día elegido + hora ACTUAL, que en una venta offline es la hora
     * en que volvió la red (puede ser horas después): la venta caía en otro turno de caja y en
     * otro orden de la cuenta corriente. Acá la HORA (h:m:s) sale del instante de captura que
     * mandó el equipo, y el DÍA sale del `created_at` elegido si pasa la misma lista blanca
     * (`YYYY-MM-DD`, ver `dia_pedido()`); si no vino o no sirve, del día de la propia captura.
     *
     * Devuelve null cuando no hay captura válida (`VentaOfflineHelper::capturada_at_valida()`:
     * no es una subida offline, el valor es basura o está más de un día en el futuro), y el
     * llamador sigue con `resolver_created_at()`: lo de siempre.
     *
     * La captura llega ya convertida a `config('app.timezone')`, y `Carbon::create()` sin zona usa
     * la misma (Laravel fija la zona por defecto de PHP con esa clave), igual que
     * `resolver_created_at()`. Los milisegundos se descartan: la columna guarda segundos.
     *
     * @param  mixed                          $valor      Lo que mandó el front en la clave `created_at`.
     * @param  \Illuminate\Http\Request|null  $request    El request del alta (lee `capturada_at`).
     * @return \Carbon\Carbon|null
     */
    static function resolver_created_at_de_venta_offline($valor, $request) {
        $capturada = VentaOfflineHelper::capturada_at_valida($request);

        if (is_null($capturada)) {
            return null;
        }

        $dia = Self::dia_pedido($valor);

        if (is_null($dia)) {
            $dia = [$capturada->year, $capturada->month, $capturada->day];
        }

        return Carbon::create($dia[0], $dia[1], $dia[2], $capturada->hour, $capturada->minute, $capturada->second);
    }

    /**
     * El `created_at` que hay que guardar en un UPDATE, o null si no hay nada que tocar.
     *
     * En el update "la hora actual" no significa nada: el registro ya tiene su hora, que es cuando
     * se cargo de verdad. Asi que aca solo se le cambia el DIA y se conserva la hora, los minutos
     * y los segundos originales.
     *
     * Devuelve null —o sea "no toques `created_at`"— en los dos casos en que no hay nada pedido:
     * cuando el valor no pasa la lista blanca (ver `resolver_created_at()`) y cuando el dia pedido
     * es el mismo que el guardado. Lo segundo no es una optimizacion: reescribir el mismo dia con
     * la hora de ahora le correria la hora a la venta sin que nadie lo haya pedido.
     *
     * @param  mixed  $created_at_guardado  El `created_at` que tiene hoy el registro (Carbon o string).
     * @param  mixed  $valor                Lo que mando el front en la clave `created_at`.
     * @return \Carbon\Carbon|null
     */
    static function resolver_created_at_de_update($created_at_guardado, $valor) {
        $dia = Self::dia_pedido($valor);

        if (is_null($dia)) {
            return null;
        }

        // Un registro sin `created_at` no tiene hora que conservar: vale lo mismo que un alta.
        if (is_null($created_at_guardado)) {
            return Self::resolver_created_at($valor);
        }

        $guardado = $created_at_guardado instanceof Carbon
                        ? $created_at_guardado->copy()
                        : new Carbon($created_at_guardado);

        if ($guardado->format('Y-m-d') === sprintf('%04d-%02d-%02d', $dia[0], $dia[1], $dia[2])) {
            return null;
        }

        return $guardado->copy()->setDate($dia[0], $dia[1], $dia[2]);
    }

    /**
     * La lista blanca: devuelve [anio, mes, dia] si el valor es EXACTAMENTE un `YYYY-MM-DD` que
     * existe en el calendario, y null en cualquier otro caso.
     *
     * El `checkdate()` no sobra: `2026-13-45` pasa el regex y no es una fecha. Y el regex tampoco
     * sobra: sin el, un ISO con `Z` entraria por `explode('-')` y terminaria guardando un dia con
     * la hora corrida.
     *
     * @param  mixed  $valor
     * @return array|null
     */
    protected static function dia_pedido($valor) {
        if (!is_string($valor) || preg_match('/^[0-9]{4}-[0-9]{2}-[0-9]{2}$/', $valor) !== 1) {
            return null;
        }

        $partes = explode('-', $valor);

        $anio = (int) $partes[0];
        $mes  = (int) $partes[1];
        $dia  = (int) $partes[2];

        if (!checkdate($mes, $dia, $anio)) {
            return null;
        }

        return [$anio, $mes, $dia];
    }

    static function check_guardad_cuenta_corriente_despues_de_facturar($sale, $instance) {
        if (UserHelper::hasExtencion('guardad_cuenta_corriente_despues_de_facturar')
            && !Self::al_cliente_se_le_factura_en_el_acto($sale) ) {
            $sale->save_current_acount = 0;
            $sale->save();
        }
    }

    static function al_cliente_se_le_factura_en_el_acto($sale) {
        if (!is_null($sale->client) && $sale->client->pasar_ventas_a_la_cuenta_corriente_sin_esperar_a_facturar) {
            return true;            
        }
        return false;
    }

    static function setPrinted($instance, $sale, $confirmed, $user) {
        if (UserHelper::hasExtencion('check_sales', $user) && $confirmed) {
            $sale->printed = 1;
            $sale->save();
            $instance->sendAddModelNotification('Sale', $sale->id, false);
        }
    }

    static function log_client($sale) {
        $client = $sale->client;
        if (!is_null($client)) {
            Log::info('La venta '.$sale->id.' tiene el cliente: '.$client->name.'. Id: '.$client->id);
        }
    }

    static function log_articles($sale, $articles) {
        Log::info('La venta '.$sale->id.' tiene estos articulos:');
        foreach ($articles as $article) {
            Log::info('Id: '.$article->id.'. '.$article->name.'. amount: '.$article->pivot->amount.'. checked_amount: '.$article->pivot->checked_amount);
        }
    }

    static function updatePreivusClient($sale, $previus_client_id) {
        if (!is_null($sale->client_id) && $sale->client_id != $previus_client_id && !is_null($previus_client_id)) {
            CurrentAcountHelper::checkSaldos('client', $previus_client_id);
        }
    }

    static function sendUpdateClient($instance, $sale) {
        if (!is_null($sale->client_id) && !$sale->to_check && !$sale->checked) {
            $instance->sendAddModelNotification('Client', $sale->client_id);
        }
    }

    static function get_confirmed($to_check) {
        if (UserHelper::hasExtencion('check_sales') && $to_check) {
            return 0;
        }
        return 1;
    }

    /**
     * El empleado de la venta: el `employee_id` elegido en el request, o si no vino (0), el usuario
     * logueado cuando es un empleado, o null cuando es el dueño.
     *
     * 🔴 SUBIDA DE UNA VENTA OFFLINE QUE CARGÓ EL DUEÑO (misión ingreso-sin-internet, 23/10/2026).
     * La rama del 0 lee al usuario logueado del momento del POST, y una venta guardada en el equipo
     * se sube cuando vuelve la red, con quien esté logueado AHORA: una venta que cargó el dueño y
     * subió un empleado quedaba a nombre del empleado (empleado de la venta, vendedor y comisión).
     * Si el request es esa subida (`offline_uuid` válido + `venta_offline`) y trae
     * `cargada_por_duenio` verdadero, la venta es del dueño: null, aunque el que sube sea un
     * empleado. La regla vive en `VentaOfflineHelper::la_cargo_el_duenio()`.
     *
     * Va DESPUÉS del `employee_id` explícito a propósito: si en el equipo se eligió un empleado,
     * esa elección es de la venta y no del que la sube, y se respeta igual que online. Sin la
     * subida offline (online, presupuestos, pedidos, el asistente) esto no cambia nada.
     *
     * Todos los lugares de `SaleController::store()` que hablan del empleado de la venta pasan por
     * acá con el mismo `$request` (el `employee_id` del INSERT, la guarda de 5 segundos y el
     * vendedor de `get_seller_id()`), así que leen lo mismo.
     *
     * @param  \Illuminate\Http\Request|null  $request
     * @return int|null
     */
    static function getEmployeeId($request = null) {
        if (!is_null($request) && $request->employee_id != 0) {
            return $request->employee_id;
        }

        if (VentaOfflineHelper::la_cargo_el_duenio($request)) {
            return null;
        }

        $user = Auth()->user();
        if (!is_null($user->owner_id)) {
            return $user->id;
        }
        return null;
    }

    /* 
        Retorno siempre null porque se va a empezar a usar siempre el array
        de current_acount_payment_methods
    */
    static function getCurrentAcountPaymentMethodId($request) {
        return null;
        if (is_null($request->client_id)) {
            return $request->current_acount_payment_method_id;
        }
        return null;
    }

    static function saveAfipTicket($sale) {
        if (!is_null($sale->afip_information_id) && $sale->afip_information_id != 0) {
            $ct = new AfipWsController(['sale' => $sale]);
            $afip_ticket_result = $ct->init();
            return $afip_ticket_result;
        } 
    }

    static function getSelectedAddress($request) {
        return !is_null($request->selected_address) ? $request->selected_address['id'] : null;
    }

    static function getNumSaleFromSaleId($sale_id) {
        $sale = Sale::where('id', $sale_id)
                    ->select('num')
                    ->first();
        if ($sale) {
            return $sale->num;
        }
        return null;
    }

    static function attachProperies($model, $request, $from_store = true, $previus_articles = null, $previus_combos = null, $previus_promos = null, $sale_modification = null, $se_esta_confirmando_por_primera_vez = false, $se_activando_discount_stock = false) {

        \App\Http\Controllers\Helpers\Order\ReservaStockWebHelper::antes_de_venta($model, $request);

        Log::info('attachProperies');

        
        Self::attachDiscounts($model, $request->discounts);
        Self::attachSurchages($model, $request->surchages);

        $fecha_agregado_by_article_id = [];

        if (!is_null($previus_articles)) {
            $fecha_agregado_by_article_id = Self::get_fecha_agregado_map_for_normal_articles($request->items, $previus_articles);
        }

        Self::attachArticles($model, $request->items, $previus_articles, $se_esta_confirmando_por_primera_vez, $fecha_agregado_by_article_id, $se_activando_discount_stock);
        
        Log::info('1');

        /*
            🔴 Si la venta recien ahora empieza a descontar stock (se confirma un presupuesto, o se
            activa discount_stock en una venta que lo tenia apagado), los combos y promos previos
            NUNCA descontaron nada: se descuentan enteros, como hace attachArticles() con los
            articulos sueltos. Restarles el previo (que es lo que hace get_combo_amount() para
            calcular la diferencia en una actualizacion comun) daba 1 - 1 = 0 y el combo quedaba
            sin descontar para siempre (auditoria de stock, 5/9/2026).

            Las promos no miran discount_stock (descuentan siempre que la venta este confirmada),
            asi que para ellas solo cuenta la confirmacion.
        */
        $previus_promos_a_restar = $se_esta_confirmando_por_primera_vez ? null : $previus_promos;
        $previus_combos_a_restar = ($se_esta_confirmando_por_primera_vez || $se_activando_discount_stock) ? null : $previus_combos;

        Self::attachPromocionVinotecas($model, $request->items, $previus_promos_a_restar);
        /*
            El costo que los combos ya tenian (solo hay en la edicion) sale de `$previus_combos`
            COMPLETO y no de `$previus_combos_a_restar`: ese ultimo se anula al confirmar, y la
            confirmacion tambien tiene que conservar el costo ya congelado.
        */
        Self::attachCombos($model, $request->items, $previus_combos_a_restar, ComboCostoDeVentaHelper::costos_previos($previus_combos));
        Self::attachServices($model, $request->items);

        Self::attachSelectedPaymentMethods($model, $request);
        if ($from_store) {
            // La regla queda definida al crear la venta. La fecha del comprobante se puede editar.
            \App\Http\Controllers\Helpers\puntos\PuntosReglaDeVentaHelper::capturar($model);
        }
        
        Log::info('2');
        if (!$from_store) {
            SaleModificationsHelper::attach_articulos_despues_de_actualizar($model, $sale_modification);
            
            /*
                * Si la venta ya esta confirmada
                y no es que se esta confirmando por primera vez
                (osea ya estaba confirmada antes de actualizarce)
                Recien ahi veo si se elimino algun articulo para regresar al stock.
                Tampoco se revisa si se esta activando discount_stock por primera vez,
                ya que en ese caso los articulos previos nunca tuvieron stock descontado.
            */
            if (!$model->to_check && !$model->checked && !$se_esta_confirmando_por_primera_vez && !$se_activando_discount_stock) {

                UpdateHelper::check_articulos_eliminados($model, $request->items, $previus_articles, $se_esta_confirmando_por_primera_vez);

                if ((bool)$model->discount_stock) {
                    UpdateHelper::check_combos_eliminados($model, $request->items, $previus_combos);
                }
            }
        }

        Log::info('3');
        /*
            * Si se esta confirmando, el total que llega de vender esta mal
                porque no tiene en cuenta las unidades chequedas, las cuales ahora
                pasan a ser las unidades reales del articulo en la venta
            * Entonces se setea el total desde aca para tener eso en cuenta
        */
        if ($se_esta_confirmando_por_primera_vez) {
            Self::update_total_sale($model);
        }


        Log::info('4');
        if ($from_store && !$model->to_check && !$model->checked) {

            Self::create_current_acount($model);

            if ($request->cobro_al_vender ?? false) {
                $cobro = \App\Http\Controllers\Helpers\sale\CobroAlVenderHelper::registrar($model, $request);
                \App\Http\Controllers\Helpers\puntos\PuntosReglaDeVentaHelper::registrar_cobro_al_vender(
                    $model,
                    $cobro['pago'],
                    $cobro['filas']
                );
            }

            Self::crear_comision($model);

            SaleCajaHelper::check_caja($model);

            /*
             * Puntos para clientes. Lo que se cubre acá es la VENTA DE MOSTRADOR, que nunca
             * pasa por la cuenta corriente y por lo tanto nunca dispara checkPagos(): sin esta
             * línea, un comercio que no usa cuenta corriente no acumularía un solo punto.
             *
             * La venta mixta reconcilia después de registrar el cobro inmediato y conservar
             * sus medios en la regla de puntos. Los cobros posteriores no cambian esa parte.
             */
            PuntosAcumulacionHelper::reconciliar_venta($model);

        } else {

            Self::checkNotaCredito($model, $request);
        }

        Log::info('5');


        $h = new ArticlePurchaseHelper();
        $h->set_article_purcase($model);

        SaleTotalesHelper::set_total_cost($model);

        /**
         * Se recalcula y persiste la ganancia final de la venta
         * luego de actualizar el costo total.
         */
        Self::set_sale_ganancia($model);
        \App\Http\Controllers\Helpers\Order\ReservaStockWebHelper::despues_de_venta($model);
    }

    /**
     * Calcula y persiste la ganancia total de la venta.
     *
     * Fórmula (misión saneo-ganancia-ventas, 17/9/2026):
     *
     *     sales.ganancia = total − costo NETO − IVA efectivamente declarado por esa venta
     *
     * donde el costo neto es `total_cost` menos el crédito fiscal que ese costo trae adentro
     * (`CostoDeVentaHelper`), que es 0 en la enorme mayoría de las cuentas.
     *
     * 🔴 El tercer término es el que faltaba, y no es un detalle: `sales.total` es el precio CON
     * IVA y `sales.total_cost` es el costo SIN IVA. Para un Responsable Inscripto que aplica el
     * IVA después del margen, la resta pelada informaba como ganancia TODO el IVA débito. Con
     * costo 100 y margen 40 %, la venta sale 169,40 y la fórmula vieja informaba $69,40 de
     * ganancia donde la ganancia real es $40: los $29,40 restantes son de ARCA.
     *
     * 🔴 Y el segundo término no siempre es neto, que es lo que hacía que la fórmula nueva fuera
     * PEOR que la vieja en una cuenta **legacy con `aplicar_iva_al_costo` prendida**: ahí el costo
     * se guarda BRUTO y restarle además el IVA débito completo descuenta el IVA dos veces (costo
     * bruto 121 y margen 40 % daban $19,00 donde la ganancia real es $40). Ese IVA de compra es
     * crédito fiscal recuperable y se lo devuelve al costo antes de restar. Quién tiene el costo
     * bruto, quién recupera ese IVA y por qué el Monotributista no entra: `CostoDeVentaHelper`.
     *
     * El IVA sale del COMPROBANTE (`IvaDeVentaHelper`), nunca de la condición fiscal del negocio:
     * las ventas sin comprobante —el 63 % de ferretotal y el 51 % de golonorte— no declaran nada,
     * el IVA cobrado se lo queda la casa y para ellas la fórmula vieja ya era correcta. Ver el
     * PHPDoc de `IvaDeVentaHelper` para la tabla de casos completa.
     *
     * 🔴 Las notas de crédito NO se netean acá, a propósito. `sales.total` y `sales.total_cost` no
     * se tocan cuando se emite una nota de crédito (la devolución vive en `current_acounts` +
     * `article_current_acount`, ver `ContabilidadRepository::devoluciones()` y
     * `costo_mercaderia_devuelta()`): la fila de `sales` sigue describiendo la venta ORIGINAL
     * entera. Netearle solo el IVA de la NC dejaría un número mestizo —precio bruto, costo bruto,
     * IVA neteado— que no describe ninguna operación real. El neteo de las devoluciones es un
     * renglón del Estado de Resultados, donde las tres puntas se netean juntas.
     *
     * 🔴 Un comprobante autorizado sin `importe_iva` medido deja la ganancia en NULL, no en el
     * número viejo ni en "IVA 0". Null ya significa "no se puede calcular" en esta columna (es lo
     * que se persiste cuando falta el total o el costo), y es la única respuesta que no miente:
     * asumir 0 sería contar una venta facturada como si hubiera sido en negro. Recuperar ese IVA es
     * una tarea aparte y hoy no hay comando que la haga (ver el PHPDoc de `IvaDeVentaHelper`).
     *
     * @param \App\Models\Sale $sale
     * @return \App\Models\Sale
     */
    static function set_sale_ganancia($sale) {
        /** IVA declarado por esta venta y comprobantes suyos que todavía no lo tienen medido. */
        $medicion_iva = IvaDeVentaHelper::medir_venta($sale);

        /** Crédito fiscal contenido en el costo (0 salvo en las cuentas con el costo BRUTO). */
        $credito_fiscal = CostoDeVentaHelper::medir_venta($sale);

        /** Se guarda sin timestamps para mantener el comportamiento actual del helper. */
        $sale->ganancia = Self::calcular_ganancia($sale->total, $sale->total_cost, $medicion_iva, $credito_fiscal);
        $sale->timestamps = false;
        $sale->save();

        return $sale;
    }

    /**
     * La fórmula de la ganancia, sola y sin efectos: la comparten el guardado en vivo
     * (`set_sale_ganancia()`) y el backfill (`php artisan set_sales_ganancia`), para que no puedan
     * dar números distintos sobre la misma venta.
     *
     * El cuarto parámetro tiene default 0 y no es un atajo: 0 es la respuesta CORRECTA para toda
     * cuenta cuyo costo ya es neto, que son casi todas. Sólo las cuentas con el costo BRUTO mandan
     * algo distinto (ver `CostoDeVentaHelper`).
     *
     * @param  mixed $total Total de la venta (`sales.total`), puede venir null.
     * @param  mixed $total_cost Costo total de la venta (`sales.total_cost`), puede venir null.
     * @param  array{iva: float, sin_medir: int} $medicion_iva Salida de `IvaDeVentaHelper`.
     * @param  mixed $credito_fiscal_en_el_costo Salida de `CostoDeVentaHelper::medir_venta()`.
     * @return float|null Null cuando el número no se puede calcular (ver PHPDoc de set_sale_ganancia).
     */
    static function calcular_ganancia($total, $total_cost, $medicion_iva, $credito_fiscal_en_el_costo = 0.0) {
        if (is_null($total) || is_null($total_cost)) {
            return null;
        }

        if ((int) $medicion_iva['sin_medir'] > 0) {
            return null;
        }

        /** Costo YA NETO: se le devuelve al costo el IVA de compra que el negocio recupera. */
        $costo_neto = (float) $total_cost - (float) $credito_fiscal_en_el_costo;

        return (float) $total - $costo_neto - (float) $medicion_iva['iva'];
    }

    /*
        Chequeo que no falten articulos como le suele pasar a Pack.

        🔴 Se busca por articulo Y variante (mision variantes-mismo-articulo-en-vender, 8/10/2026).
        Con el id solo, el renglon de la Remera L encontraba la fila de la Remera M y, si a la L no
        la habia adjuntado attachArticles() (cantidad 0), quedaba fuera de la venta; a un articulo
        sin variantes, en el mismo caso, el chequeo si lo adjunta.
    */
    static function check_que_este_el_articulos($sale, $article) {

        $sale->load('articles');
        $article_sale = count(Self::filas_del_renglon($sale->id, $article['id'], Self::getArticleVariantId($article))) > 0;

        if (!$article_sale) {
            Self::attachArticle($sale, $article);
          
            // Log::info('No se estaba agregando el articulo '.$article['name'].'. N° '.$article['num'].' a la venta N° '.$sale->num);
        } else if (isset($article['name'])) {
            Log::info('La venta N° '.$sale->num.' SI tiene el articulo '.$article['name']);
        }
    }
    // static function check_que_esten_todos_los_articulos($sale) {

    //     foreach($sale->stock_movements as $stock_movement) {
    //         $article = $sale->articles()->find($stock_movement->article_id);
            
    //         if (!$article) {
                
    //             $article_faltante = $stock_movement->article;

    //             $sale->articles()->attach($stock_movement->article_id, [
    //                 'amount'    => abs($stock_movement->amount),
    //                 'price'     => $article_faltante->final_price,
    //             ]);
    //             Log::info('No se estaba agregando el articulo '.$article_faltante->name.'. N° '.$article_faltante->num.' a la venta N° '.$sale->num);
    //         } else {
    //             Log::info('La venta N° '.$sale->num.' SI tiene el articulo '.$article->name);
    //         }
    //     }
    // }

    static function set_total_a_facturar($sale, $request) {

        if (
            !is_null($request->afip_information_id) 
            && $request->afip_information_id != 0
        ) {

            $afip_ticket = new AfipTicket();
            $afip_ticket->afip_information_id = $request->afip_information_id;
            $afip_ticket->afip_tipo_comprobante_id = $request->afip_tipo_comprobante_id;
            $afip_ticket->facturar_importe_personalizado = null;
            $afip_ticket->sale = $sale;


            $afip_helper = new AfipHelper($afip_ticket);
            $importes = $afip_helper->getImportes();
            Log::info('pidiendo total_a_facturar: '.$importes['total']);

            $sale->total_a_facturar = $importes['total'];
            $sale->save();
        }
    }

    /**
     * Limpia el cobro anterior al editar una venta que queda a cuenta con el nuevo selector.
     *
     * @param \App\Models\Sale $sale Venta con cliente y decisión de omisión ya actualizados.
     * @param bool $account_as_payment El dueño habilitó la opción exclusiva.
     * @return void
     */
    static function clear_previous_payments_for_current_account($sale, bool $account_as_payment): void {

        if ($account_as_payment && $sale->client_id && !$sale->omitir_en_cuenta_corriente) {

            // El medio único puede venir de un PUT parcial y el pivote puede ser de un cobro anterior.
            $sale->current_acount_payment_method_id = null;
            $sale->current_acount_payment_methods()->detach();
            $sale->unsetRelation('current_acount_payment_methods');
        }
    }

    static function attachSelectedPaymentMethods($sale, $request){

        if (is_null($sale->client_id) || $sale->omitir_en_cuenta_corriente) {
            $sale->current_acount_payment_methods()->detach();

            if (
                is_array($request->selected_payment_methods)
                && count($request->selected_payment_methods) >= 1
            ) {
                PaymentMethodHelper::attach_payment_methods($sale, $request->selected_payment_methods);
                // Conserva, sólo como dato informativo del ticket, el descuento automático de cada fila del reparto.
                DescuentoAutomaticoDelTicketHelper::conservar_descuentos_del_reparto($sale, $request->selected_payment_methods);
                // foreach ($request->selected_payment_methods as $payment_method) {

                //     if (!is_null($payment_method['amount'])) {

                //         $amount = $payment_method['amount'];
                //         $amount_cotizado = $payment_method['amount_cotizado'];
                //         $cotizacion = $payment_method['cotizacion'];
                //         $moneda_id = $payment_method['moneda_id'];

                //         if ($payment_method['current_acount_payment_method_id'] == 5 
                //             && isset($request->monto_credito_real)
                //             && !is_null($request->monto_credito_real)) {

                //             $amount = $request->monto_credito_real;
                //         }

                //         $caja_id = null;

                //         if (isset($payment_method['caja_id'])
                //             && $payment_method['caja_id'] != 0) {
                //             $caja_id = $payment_method['caja_id'];
                //         }
                        
                //         $sale->current_acount_payment_methods()->attach($payment_method['current_acount_payment_method_id'],[
                //             'amount'            => $amount,
                //             'caja_id'           => $caja_id,
                //             'amount_cotizado'   => $amount_cotizado,
                //             'cotizacion'        => $cotizacion,
                //             'moneda_id'         => $moneda_id,
                //         ]);

                //         Log::info('adjuntando current_acount_payment_method_id: '.$payment_method['current_acount_payment_method_id'].' y caja_id: '.$caja_id);
                //     }
                // }
            } else {

                /*
                    🔴 El metodo unico se adjunta SOLO si es un metodo real (tanda 2 de la mision
                    vender-lista-obligatoria, 18/9/2026). Hasta hoy esta rama hacia
                    `attach($request->current_acount_payment_method_id, ...)` con lo que viniera:
                    con el 0 del placeholder del select de VENDER quedaba una fila en
                    `current_acount_payment_method_sale` apuntando a un metodo que no existe, la
                    relacion `current_acount_payment_methods` la ignoraba (no hay fila 0 contra la
                    cual unir) y `SaleCajaHelper::check_caja()` no creaba movimiento: venta
                    "cobrada" sin metodo y sin caja, sin error. Mismo criterio que
                    `PaymentMethodHelper::attach_payment_methods()` aplica al reparto desde el
                    3/8/2026: lo que no es un metodo se saltea y queda dicho en el log.

                    Con `null` el attach ya era un no-op (Eloquent no inserta nada con un id
                    nulo); ahora el no-op es explicito y logueado para el 0, el inexistente y el
                    null por igual.

                    Que no llegue nada hasta aca desde VENDER lo garantiza el 422 de
                    `SaleController` (`PaymentMethodHelper::validar_venta_nueva()`); esta guarda
                    es la ultima linea, para los llamadores que no pasan por ese chequeo.
                */
                $current_acount_payment_method_id = PaymentMethodHelper::metodo_de_pago_valido($request->current_acount_payment_method_id);

                if (is_null($current_acount_payment_method_id)) {

                    Log::warning('attachSelectedPaymentMethods: la venta '.$sale->id.' es de contado y el metodo unico ('.var_export($request->current_acount_payment_method_id, true).') no es un metodo de pago valido; no se adjunta ninguno.');

                    return;
                }

                $total = (float)$sale->total;

                if (!is_null($request->discount_amount)) {
                    $total += (float)$request->discount_amount;
                }

                // Descuento/recargo por metodo de pago: si el frontend ya lo mando calculado (comportamiento
                // actual, se preserva tal cual), se usa ese valor. Si no vino, se resuelve en base a las
                // reglas configuradas (metodo + cuotas) segun la precedencia de Capa 3 (Prompt 263).
                $discount_percentage = $request->discount_percentage;
                if (is_null($discount_percentage) && !is_null($request->current_acount_payment_method_id)) {
                    $discount_percentage = Self::resolver_descuento_recargo_metodo_pago(
                        $sale->user_id,
                        $request->current_acount_payment_method_id,
                        $request->cuotas
                    );
                }

                $sale->current_acount_payment_methods()->attach($current_acount_payment_method_id, [
                    'amount'                => $total,
                    'discount_percentage'   => $discount_percentage,
                    'discount_amount'       => $request->discount_amount,
                    'caja_id'               => $request->caja_id,
                ]);
            }
        }

    }
    /**
     * Resuelve el porcentaje de descuento/recargo aplicable al vender con un metodo de pago y una
     * cantidad de cuotas determinados (Capa 3 del motor de precios, Prompt 263).
     *
     * Precedencia (gana la primera regla que matchee; las reglas NO se acumulan), de mas especifica
     * a mas generica:
     *   1. Regla de `cuotas` con `payment_method_id` = metodo elegido Y `cantidad_cuotas` = cuotas elegidas.
     *   2. Regla de `cuotas` generica (`payment_method_id` NULL) con esa `cantidad_cuotas`.
     *   3. Regla de `current_acount_payment_method_discounts` del metodo con `cuotas` = cuotas elegidas.
     *   4. Regla de `current_acount_payment_method_discounts` del metodo con `cuotas` NULL (comportamiento
     *      actual, previo al Prompt 260/263).
     * Si ninguna regla matchea, devuelve null (sin descuento/recargo, igual que hoy).
     *
     * @param int $user_id Id del owner (dueño de cuenta) al que pertenecen las reglas configuradas.
     * @param int|null $current_acount_payment_method_id Metodo de pago elegido en la venta.
     * @param int|null $cuotas Cantidad de cuotas elegida (null si la venta no es en cuotas).
     * @return float|null Porcentaje a aplicar sobre el monto (positivo = descuento, negativo = recargo).
     */
    static function resolver_descuento_recargo_metodo_pago($user_id, $current_acount_payment_method_id, $cuotas = null) {

        if (is_null($current_acount_payment_method_id)) {
            return null;
        }

        // Pasos 1 y 2 (reglas de `cuotas`) solo aplican si se eligio una cantidad de cuotas.
        if (!is_null($cuotas)) {

            // 1. Regla especifica de este metodo de pago para esta cantidad de cuotas.
            $cuota_especifica = Cuota::where('user_id', $user_id)
                                ->where('payment_method_id', $current_acount_payment_method_id)
                                ->where('cantidad_cuotas', $cuotas)
                                ->first();
            if ($cuota_especifica) {
                return (float)$cuota_especifica->descuento - (float)$cuota_especifica->recargo;
            }

            // 2. Regla generica (sin metodo de pago) para esa cantidad de cuotas.
            $cuota_generica = Cuota::where('user_id', $user_id)
                                ->whereNull('payment_method_id')
                                ->where('cantidad_cuotas', $cuotas)
                                ->first();
            if ($cuota_generica) {
                return (float)$cuota_generica->descuento - (float)$cuota_generica->recargo;
            }

            // 3. Regla del metodo de pago limitada a esa cantidad de cuotas.
            $method_discount_con_cuotas = CurrentAcountPaymentMethodDiscount::where('user_id', $user_id)
                                ->where('current_acount_payment_method_id', $current_acount_payment_method_id)
                                ->where('cuotas', $cuotas)
                                ->first();
            if ($method_discount_con_cuotas) {
                return (float)$method_discount_con_cuotas->discount_percentage;
            }
        }

        // 4. Regla generica del metodo de pago (sin cuotas): comportamiento actual, previo al Prompt 260.
        $method_discount_generico = CurrentAcountPaymentMethodDiscount::where('user_id', $user_id)
                            ->where('current_acount_payment_method_id', $current_acount_payment_method_id)
                            ->whereNull('cuotas')
                            ->first();
        if ($method_discount_generico) {
            return (float)$method_discount_generico->discount_percentage;
        }

        return null;
    }

    /*
        Devuelve el motivo por el que una venta NO se puede editar, o null si se puede.

        La regla, definida por Lucas el 3/8/2026: los unicos dos casos editables son
        (a) una venta a la cuenta corriente de un cliente, sin facturar, y
        (b) una venta de mostrador en un comercio SIN cajas configuradas, con un unico metodo
            de pago y sin facturar.
        El caso (a) no necesita condicion propia: attachSelectedPaymentMethods() solo adjunta
        metodos de pago cuando la venta NO va a cuenta corriente, asi que una venta de cuenta
        corriente tiene cero current_acount_payment_methods y no la alcanza el chequeo de cajas.

        POR QUE ESTA EN UN SOLO LUGAR (no duplicar la condicion en cada controlador):
        hasta el 3/8/2026 esta decision vivia UNICAMENTE en el frontend
        (se_puede_actualizar.js), escondiendo el boton. El endpoint quedaba alcanzable con la
        sesion abierta, y el modal de la venta se pinta con los datos que tenia al abrirse, asi
        que el boton podia estar visible sobre una venta que ya habia cambiado. Cada lugar que
        modifique una venta ya guardada tiene que preguntar aca.

        Recibe el modelo ya cargado para no reconsultar, y usa loadMissing para no depender de
        que quien llama se haya acordado de traer las relaciones.
    */
    static function motivo_por_el_que_no_se_puede_editar($sale, $criterio_conservador_de_tickets = false) {

        $sale->loadMissing(['afip_tickets', 'current_acount_payment_methods']);

        /*
            Que congela segun el FLUJO que pregunta (tanda correctivos 2408, items 11 y su
            acotacion). Los dos criterios conviven a proposito:

            - EDICION de la venta ($criterio_conservador_de_tickets = false, el default:
              SaleController::update() y updatePrices()): solo congelan los comprobantes CON
              CAE. Un ticket RECHAZADO no existe ante ARCA y no debe trabar el mostrador
              (decision de Lucas, 24/8/2026). Es el mismo criterio que ya usa la SPA para
              decidir si una venta "tiene factura" (!!afip_ticket.cae en sale-print-buttons).

            - ANULACION del presupuesto ($criterio_conservador_de_tickets = true, lo pasa
              BudgetController::anular()): CUALQUIER AfipTicket congela, tambien uno sin CAE.
              Anular BORRA la venta, y con un ticket pendiente-sin-respuesta el borrado
              podria dejar un CAE huerfano si ARCA aprueba despues: primero se resuelve la
              situacion con ARCA. Es la politica conservadora previa, fijada por
              tests/Feature/Presupuestos/1 (anular_con_la_venta_facturada_se_rechaza_y_no_toca_nada)
              y vigente hasta que Lucas diga lo contrario.
        */
        $tickets_que_congelan = 0;

        foreach ($sale->afip_tickets as $afip_ticket) {

            if ($criterio_conservador_de_tickets) {
                $tickets_que_congelan++;
            } else if (!is_null($afip_ticket->cae) && $afip_ticket->cae !== '') {
                $tickets_que_congelan++;
            }
        }

        if ($tickets_que_congelan >= 1) {

            return 'La venta ya fue facturada. Una venta con comprobante AFIP emitido no se puede modificar.';
        }

        if ($sale->is_consolidacion_facturacion && !empty($sale->ajustes_consolidados_en_renglones)) {
            return 'Esta venta consolidada conserva los importes de las ventas originales y no se puede modificar.';
        }

        if ($sale->is_cerrada) {

            return 'La venta esta cerrada y no se puede modificar.';
        }

        if ($sale->caja_id && $sale->caja_id != 0) {

            return 'La venta ya movio una caja y no se puede modificar.';
        }

        /*
            Mas de un metodo de pago: actualizar la venta rehace el reparto desde cero
            (attachSelectedPaymentMethods hace detach y vuelve a adjuntar), asi que el reparto
            original se pierde y los importes por metodo dejan de cuadrar con el total.
            Va ANTES del chequeo de cajas para que el mensaje sea el mas especifico de los dos
            cuando aplican los dos.
        */
        if (count($sale->current_acount_payment_methods) > 1) {

            return 'La venta se cobro con mas de un metodo de pago. Para modificarla hay que eliminarla y volver a cargarla.';
        }

        /*
            Con cajas configuradas, cualquier venta ya cobrada movio plata en una caja y
            editarla descuadra el arqueo. La venta a cuenta corriente no entra aca porque no
            tiene metodos de pago adjuntos.
            Se cuenta contra el user_id de la venta y no contra el usuario autenticado: el
            helper es estatico y no tiene sesion, y ademas la venta es la que define el tenant.
        */
        if (count($sale->current_acount_payment_methods) >= 1) {

            $cantidad_de_cajas = Caja::where('user_id', $sale->user_id)->count();

            if ($cantidad_de_cajas >= 1) {

                return 'El comercio tiene cajas configuradas, asi que una venta ya cobrada no se puede modificar. Para corregirla hay que eliminarla y volver a cargarla.';
            }
        }

        return null;
    }
    static function checkNotaCredito($sale, $request) {
        if ($request->save_nota_credito) {

            /*
                Mismo freno que DevolucionesController::store(): la NC del panel de Vender tampoco
                puede devolver más de lo que la venta tiene sin devolver (auditoría de stock,
                5/9/2026). SaleController::update() ya lo chequea antes de abrir la transacción y
                responde 422 con el motivo; esto es la última línea para cualquier otro llamador:
                la excepción hace que el catch de update() revierta todo y la venta no se toque.
            */
            ValidarDevolucionHelper::exigir($sale->id, $request->returned_items);

            sleep(1);
            $haber = 0;

            foreach ($request->returned_items as $item) {

                // Log::info('item:');
                // Log::info($item);

                $total_item = (float)$item['price_vender'] * (float)$item['returned_amount'];

                if (!is_null($item['discount']) && $item['discount'] != 0) {
                    $total_item -= $total_item * $item['discount'] / 100;
                }

                /*
                    * Aplica los descuentos de la venta si:
                    La venta tiene descuentos 
                    Y
                    Si es un articulo (a los cuales SIEMPRE se le aplican los descuentos de la venta)
                    O (en caso que no sea un articulo, osea que es un SERVICIO) la venta tiene en TRUE discounts_in_services

                    🔴 Y SOLO SI LA VENTA NO TIENE `aplicar_descuentos_directo_a_items` (mision
                    descuentos-aplicar-al-precio-del-articulo, 8/10/2026). Con la opcion prendida el
                    `price_vender` de cada renglon devuelto YA TRAE EL DESCUENTO ADENTRO (es el precio
                    del renglon de la venta, que es el que manda VENDER en `returned_items`), y
                    restarlo de nuevo acredita DE MENOS al cliente: el descuento se aplicaria dos
                    veces. No es un detalle de estilo ni se puede "simplificar" sacando la guarda: es
                    exactamente la misma que ya pone `getTotalSale()` para el total de la venta.
                    Cada opcion gobierna SU PROPIO ajuste: una venta con los descuentos adentro y los
                    recargos al pie NO resta el descuento pero SI suma el recargo.
                */
                if (
                    count($sale->discounts) >= 1
                    && !$sale->aplicar_descuentos_directo_a_items
                    && (
                        (isset($item['is_article']) && $item['is_article'])
                        || $sale->discounts_in_services
                    )
                ) {


                    foreach ($sale->discounts as $discount) {

                        $total_item -= (float)$discount->pivot->percentage * $total_item / 100;
                    }

                }

                /*
                    * Aplica los recargos de la venta si:
                    La venta tiene recargos 
                    Y
                    Si es un articulo (a los cuales SIEMPRE se le aplican los recargos de la venta)
                    O (en caso que no sea un articulo, osea que es un SERVICIO) la venta tiene en TRUE surchages_in_services

                    🔴 Y SOLO SI LA VENTA NO TIENE `aplicar_recargos_directo_a_items` (decision de
                    Lucas, 8/10/2026: corregir la nota de credito para recargos Y descuentos; era el
                    hallazgo 1 del informe del 28/9/2026). Con la opcion prendida el `price_vender`
                    devuelto YA TRAE EL RECARGO ADENTRO, y sumarlo de nuevo acreditaba DE MAS al
                    cliente. Misma guarda que `getTotalSale()`, y por el mismo motivo que la de
                    descuentos de arriba.
                */
                if (
                    count($sale->surchages) >= 1
                    && !$sale->aplicar_recargos_directo_a_items
                    && (
                        (isset($item['is_article']) && $item['is_article'])
                        || $sale->surchages_in_services
                    )
                ) {


                    foreach ($sale->surchages as $surchage) {

                        $total_item += (float)$surchage->pivot->percentage * $total_item / 100;
                    }

                }


                $haber += $total_item;

            }

            /*
             * Cuenta corriente del cliente en la moneda de la venta, igual que en
             * DevolucionesController::store(). Hasta el 24/8/2026 este call site llamaba a
             * notaCredito() con la firma VIEJA (sin $credit_account_id como primer argumento):
             * el total entraba donde va el id de cuenta, la descripcion donde va el monto, y
             * todo lo demas corrido un lugar. El unico camino que quedo desactualizado era
             * este (el panel "Nota de credito" de Vender); Devoluciones ya usaba la firma nueva.
             */
            $credit_account_id = null;

            if (!is_null($request->client_id)) {

                /** Moneda de la venta; sin moneda cargada se asume pesos (id 1), mismo criterio que DevolucionesController::get_moneda_id(). */
                $moneda_id = !is_null($sale->moneda_id) && $sale->moneda_id != 0 ? $sale->moneda_id : 1;

                $credit_account = CreditAccount::where('model_name', 'client')
                                                ->where('model_id', $request->client_id)
                                                ->where('moneda_id', $moneda_id)
                                                ->first();

                if (!is_null($credit_account)) {
                    $credit_account_id = $credit_account->id;
                }
            }

            $nota_credito = CurrentAcountHelper::notaCredito(
                $credit_account_id,
                $haber,
                $request->nota_credito_description,
                'client',
                $request->client_id,
                $sale->id,
                $request->returned_items
            );

            /*
             * checkSaldos() tambien cambio de firma con el refactor de credit_account (ahora
             * recibe el id de la cuenta, no el par model_name/model_id): se recalculan los
             * saldos de la cuenta de la NC recien creada. Solo si hay cuenta: con null adentro
             * hace CreditAccount::find(null)->id y revienta.
             */
            if (!is_null($credit_account_id)) {
                CurrentAcountHelper::checkSaldos($credit_account_id);
            }

            $ct = new Controller();
            $ct->sendAddModelNotification('client', $request->client_id, false);

            Self::returnToStock($sale, $nota_credito, $request->returned_items);

            if (!is_null($sale->afip_ticket)) {
                $afip_helper = new AfipNotaCreditoHelper($sale, $nota_credito);
                $afip_helper->init();
            }
        }
    }

    /**
     * Devuelve al stock lo que la nota de credito del panel de Vender marca como devuelto.
     *
     * 🔴 Va por `crear()` y no por `store()` (auditoria de stock, 5/9/2026). `store()` lee un
     * puñado de claves del request y nada mas: `nota_credito_id`, `sale_id` y el texto de
     * `concepto` se perdian, y el movimiento quedaba etiquetado con el concepto por defecto,
     * "Ingreso manual", sin venta. Dos consecuencias medibles: al borrar la venta despues,
     * DeleteSaleHelper no encontraba ninguna devolucion con concepto "Nota de credito" y reponia
     * la cantidad completa (lo devuelto volvia al stock dos veces); y en un articulo con
     * `unidades_individuales` el "Ingreso manual" multiplicaba la cantidad devuelta.
     *
     * El deposito destino solo viaja si el articulo reparte por depositos; si lleva stock global,
     * la devolucion va al global (CheckToAddress tambien lo frena, pero no hace falta llegar ahi).
     *
     * @param  \App\Models\Sale           $sale
     * @param  \App\Models\CurrentAcount  $nota_credito  La NC recien creada en cuenta corriente.
     * @param  array                      $items         `returned_items` del request de Vender.
     * @return void
     */
    static function returnToStock($sale, $nota_credito, $items) {

        foreach ($items as $item) {
            if (
                isset($item['returned_amount'])
                && !is_null($item['returned_amount'])
                && (float)$item['returned_amount'] > 0
            ) {
                $article = Article::find($item['id']);

                if (is_null($article)) {
                    continue;
                }

                $a_reponer = ValidarDevolucionHelper::unidades_a_reponer($sale, $article->id, Self::getArticleVariantId($item), (float)$item['returned_amount']);

                if ($a_reponer <= 0) {
                    continue;
                }

                $data = [
                    'model_id'                      => $article->id,
                    'amount'                        => $a_reponer,
                    'sale_id'                       => $sale->id,
                    'nota_credito_id'               => !is_null($nota_credito) ? $nota_credito->id : null,
                    'article_variant_id'            => Self::getArticleVariantId($item),
                    'concepto_stock_movement_name'  => 'Nota de credito',
                    'observations'                  => 'Nota credito Venta N° '.$sale->num,
                ];

                if (count($article->addresses) >= 1) {
                    $data['to_address_id'] = $sale->address_id;
                }

                $ct = new StockMovementController();
                $ct->crear($data, false);
            }
        }

    }

    static function attachDiscounts($sale, $discounts) {
        $sale->discounts()->detach();
        // $discounts = GeneralHelper::getModelsFromId('Discount', $discounts_id);
        foreach ($discounts as $discount) {
            $sale->discounts()->attach($discount['id'], [
                'percentage' => $discount['percentage'],
            ]);
        }
    }

    static function attachSurchages($sale, $surchages) {
        $sale->surchages()->detach();
        // $surchages = GeneralHelper::getModelsFromId('Surchage', $surchages_id);
        foreach ($surchages as $surchage) {
            $sale->surchages()->attach($surchage['id'], [
                'percentage' => $surchage['percentage']
            ]);
        }
    }

    static function check_deleted_articles_from_check($sale, $previus_articles) {
        $sale->load('articles');

        if ($sale->checked && !is_null($previus_articles)) {
            Log::info('previus_articles:');
            foreach ($previus_articles as $article) {
                Log::info($article->name);
            }
            foreach ($previus_articles as $previus_article) {
                $is_deleted = true;
                foreach ($sale->articles as $sale_article) {
                    if ($previus_article->id == $sale_article->id) {
                        $is_deleted = false;
                        Log::info('Se encontro en previus_articles el articulo id: '.$previus_article->id);
                    }
                }
                if ($is_deleted) {
                    Log::info('No se encontro el articulo en previus_articles id: '.$previus_article->id);
                    $article = [
                        'id'                    => $previus_article->id,
                        'amount'                => (float)$previus_article->pivot->amount,
                        'cost'                  => $previus_article->pivot->cost,
                        /*
                            El costo del pivot ya es UNITARIO. La clave va presente y en null a
                            proposito: `getCost()` respeta la clave cuando viene y, sin ella, leeria
                            las unidades del articulo y lo dividiria por segunda vez.
                        */
                        'unidades_individuales' => null,
                        'price_vender'          => $previus_article->pivot->price,
                        'returned_amount'       => $previus_article->pivot->returned_amount,
                        'delivered_amount'      => $previus_article->pivot->delivered_amount,
                        'discount'              => $previus_article->pivot->discount,
                        'checked_amount'        => $previus_article->pivot->amount,
                        /*
                            La base del renglon viaja con su precio (mision
                            recargos-en-precios-editable, 28/9/2026): este renglon se re-adjunta
                            con el MISMO `price` que tenia, asi que si ese precio traia el recargo
                            adentro, sigue trayendolo. Sin esta linea el renglon volveria con la
                            base en NULL y la venta —con la opcion prendida— quedaria bloqueada
                            para siempre en VENDER por un renglon que nadie toco.
                        */
                        'price_vender_sin_recargos' => RecargosEnPreciosEsquemaHelper::base_del_pivot($previus_article->pivot),
                        // Y la de descuentos, por el mismo motivo (mision descuentos-aplicar-al-precio-del-articulo, 8/10/2026).
                        DescuentosEnPreciosEsquemaHelper::CLAVE_REQUEST => DescuentosEnPreciosEsquemaHelper::base_del_pivot($previus_article->pivot),
                        'created_at'            => Carbon::now(),
                    ];
                    Self::attachArticle($sale, $article);
                }
            }
        }
    }

    /**
     * El vendedor de una venta que entra por VENDER: el del request, o el del cliente, o el del
     * empleado que vende, o ninguno (0). Firma intacta; la regla vive en `get_seller_id_desde()`
     * para que la venta nacida de un presupuesto (`BudgetHelper::saveSale()`) resuelva el vendedor
     * con EXACTAMENTE el mismo criterio sin tener que fabricar un Request.
     *
     * @param  \Illuminate\Http\Request  $request
     * @return int  Id del vendedor, o 0.
     */
    static function get_seller_id($request) {

        return Self::get_seller_id_desde($request->seller_id, $request->client_id, Self::getEmployeeId($request));
    }

    /**
     * La regla del vendedor, sin request (tanda 2 de la mision vender-lista-obligatoria,
     * 18/9/2026, item A3): primero el vendedor elegido (si es un id real), despues el del cliente,
     * despues el del empleado que vende, y si no hay ninguno, 0 (que es lo que esta columna
     * siempre uso como "sin vendedor" en el alta; `ComisionesHelper` trata 0 y null igual).
     *
     * Un `client_id` que no existe se saltea en vez de reventar: hasta hoy `Client::find()` sin
     * guarda tiraba "Trying to get property 'seller_id' of null" y se llevaba puesta el alta.
     *
     * @param  mixed     $seller_id_elegido  El `seller_id` del request (null o 0 = no eligio).
     * @param  int|null  $client_id
     * @param  int|null  $employee_id        El empleado que vende (null = el dueno).
     * @return int
     */
    static function get_seller_id_desde($seller_id_elegido, $client_id, $employee_id) {

        if (!is_null($seller_id_elegido) && $seller_id_elegido != 0) {

            return $seller_id_elegido;
        }

        if (!is_null($client_id)) {

            $client = Client::find($client_id);

            if (!is_null($client) && !is_null($client->seller_id)) {

                return $client->seller_id;
            }
        }

        if ($employee_id) {

            $employee = User::find($employee_id);

            if (!is_null($employee) && $employee->seller_id) {
                Log::info('retornando seller_id en base al empleado '.$employee->name);
                return $employee->seller_id;
            }
        }

        return 0;
    }

    /**
     * Mete la venta en la cuenta corriente de su cliente, si corresponde.
     *
     * @param  \App\Models\Sale  $sale
     * @return int|null  El id de la cuenta en la que entró el movimiento, o null si no entró. Lo usa
     *                   updateCurrentAcountsAndCommissions() para saber si la cuenta de la que salió
     *                   el movimiento viejo es otra.
     */
    static function create_current_acount($sale) {
        if (!is_null($sale->client_id)
            && Self::va_a_volver_a_la_cuenta_corriente($sale)) {

            $helper = new CurrentAcountFromSaleHelper($sale);
            return $helper->crear_current_acount();
        }

        return null;
    }

    /**
     * Si la venta corresponde a la cuenta corriente del cliente.
     *
     * Son las dos condiciones que create_current_acount() ya usaba, extraidas para que
     * updateCurrentAcountsAndCommissions() pueda preguntarlo ANTES de borrar el movimiento y
     * dejar el rastro. Que la decision viva en un solo lugar es justamente lo que evita que el
     * borrado y la recreacion dejen de estar de acuerdo, que es lo que pasaba en el bug.
     *
     * @param  \App\Models\Sale  $sale
     * @return bool
     */
    static function va_a_volver_a_la_cuenta_corriente($sale) {
        return (bool) ($sale->save_current_acount && !$sale->omitir_en_cuenta_corriente);
    }

    /**
     * El `save_current_acount` con el que NACE una venta nueva, resuelto UNA sola vez a partir
     * del request: lo que viaja, o 1 si no viaja (como CreateSaleOrderHelper).
     *
     * 🔴 Lo tienen que usar TODOS los que miran el request antes del INSERT: el create() de
     * SaleController::store() y la venta hipotetica de LimiteCreditoHelper::validar_venta_nueva().
     * Cuando el default vivia solo en el create(), un POST sin la clave contra un cliente con
     * limite de credito lo esquivaba: el tope se evaluaba con el null crudo (no va a la cuenta
     * corriente -> no hay que controlar) y la venta se guardaba con 1 y su movimiento, por
     * encima del limite. Medido el 18/9/2026 (mision vender-lista-obligatoria, tanda 2).
     *
     * @param  \Illuminate\Http\Request  $request
     * @return int  0 o 1
     */
    static function get_save_current_acount_de_venta_nueva($request) {
        if (is_null($request->save_current_acount)) {
            return 1;
        }

        return $request->save_current_acount ? 1 : 0;
    }

    static function crear_comision($sale) {
        if (!is_null($sale->seller_id)) {
            
            $helper = new ComisionesHelper($sale);
            $helper->crear_comision();
        }
    }

    /**
     * Adjunta a la venta los renglones de articulo del request (o, con `varios_precios`, una fila
     * por cada precio) y descuenta el stock.
     *
     * 🔴 EL STOCK SE DESCUENTA POR ARTICULO + VARIANTE, NO POR RENGLON (mision
     * varios-precios-descuento-renglon, 3/10/2026). Cada renglon suma su cantidad a la clave de su
     * articulo y su variante (juntar_stock_a_descontar()) y `ArticleHelper::discountStock()` se llama
     * UNA vez por clave, al final. No "simplificarlo" de vuelta a un descuento por renglon: en la
     * edicion, `get_amount_for_stock_movement()` le resta a la SUMA de los renglones previos del
     * articulo + variante la cantidad que recibe, asi que con dos renglones del mismo articulo en el
     * request la diferencia se contaba dos veces. Es lo que pasaba al editar una venta con varios
     * precios desde la SPA que la reabre como un renglon por fila: guardarla sin tocar nada devolvia
     * al stock todo lo vendido (−3 de la venta, +1 y +2 de los dos "Act Venta"). En el alta da lo
     * mismo que antes (sin renglones previos cada clave descuenta su cantidad entera), en un solo
     * movimiento por articulo + variante.
     *
     * Las condiciones para descontar son las de siempre y se miran por renglon: la venta fuera del
     * circuito de deposito (`to_check` / `checked`), con `discount_stock`, y el articulo con stock.
     * `check_que_este_el_articulos()` sigue siendo por renglon.
     *
     * @param  \App\Models\Sale  $sale
     * @param  array             $articles  Los renglones del request (`items`).
     * @param  mixed             $previus_articles  Los renglones que tenia la venta antes (edicion), o null.
     * @param  bool              $se_esta_confirmando_por_primera_vez
     * @param  array             $fecha_agregado_by_article_id
     * @param  bool              $se_activando_discount_stock
     * @return void
     */
    static function attachArticles($sale, $articles, $previus_articles, $se_esta_confirmando_por_primera_vez, $fecha_agregado_by_article_id = [], $se_activando_discount_stock = false) {
        
        /*
            Lo que sale del stock, juntado por articulo + variante (ver juntar_stock_a_descontar()).
            Se descuenta recien despues del foreach, una vez por clave.
        */
        $stock_a_descontar = [];

        $fotos_cotizacion = $previus_articles ? $previus_articles->all() : [];
        foreach ($articles as $article) {
            if (isset($article['is_article'])) {
                $article = Self::tiene_varios_precios($article) ? $article : CotizacionPorArticuloHelper::preservar($article, $fotos_cotizacion);

                /*
                    🔴 Las filas sin precio (mision panchito-venta-price-vender, 1/11/2026): una fila sin
                    `price_vender` ni `price_vender_con_recargos` hacia reventar la venta entera con un
                    500 (`Undefined array key "price_vender"`). Ver filas_validas_de_varios_precios():
                    devuelve null si el renglon trae una fila vacia, y entonces el renglon se guarda como
                    uno normal (el precio y la cantidad del padre), que es lo que la SPA cobro: la fila
                    sin precio le deja `calculated_price_vender` en NaN, y getTotalItem() cae al precio
                    del padre. El stock sale de las MISMAS filas (mas abajo), asi que se reemplaza aca.
                */
                if (Self::tiene_varios_precios($article)) {

                    $filas_validas = Self::filas_validas_de_varios_precios($article, $sale);

                    if (is_null($filas_validas)) {
                        unset($article['varios_precios']);
                    } else {
                        $article['varios_precios'] = $filas_validas;
                    }
                }

                if (Self::tiene_varios_precios($article)) {

                    foreach ($article['varios_precios'] as $otro_precio) {

                        // Cada fila ES el renglon con otro precio y otra cantidad: ver fila_de_varios_precios().
                        $fila = Self::fila_de_varios_precios($article, $otro_precio);
                        $fila = CotizacionPorArticuloHelper::preservar($fila, $fotos_cotizacion);

                        // $fecha_agregado = Self::get_fecha_agregado_for_item($otro_precio, $fecha_agregado_map);
                        Self::attachArticle($sale, $fila, null);

                    }
                } else {

                    $amount = Self::getAmount($sale, $article);
                    
                    if (($sale->to_check || $sale->checked) 
                        || (!is_null($amount) && $amount > 0) ) {

                        // Log::info('Agregando el articulos: '.$article['name']);
                        // La clave es artículo + variante: ver get_fecha_agregado_map_for_normal_articles().
                        $clave_renglon = Self::clave_de_renglon($article['id'], Self::getArticleVariantId($article));
                        $fecha_agregado = $fecha_agregado_by_article_id[$clave_renglon] ?? null;

                        Self::attachArticle($sale, $article, $fecha_agregado);
                    } else {
                        // Log::info('No se agrego articulo '.$article['name'].' a la venta N° '.$sale->num.'. Amount: '.$amount);
                    }

                }


                /*
                 * Se descuenta stock solo si:
                 * - la venta no está en modo depósito (to_check / checked)
                 * - la venta tiene activado discount_stock
                 * - el artículo maneja stock
                 *
                 * Cuando se activa discount_stock por primera vez en una actualización,
                 * se combina con se_esta_confirmando_por_primera_vez para que ArticleHelper
                 * descuente la cantidad total actual (no la diferencia con artículos previos).
                 */

                Log::info('to_check: '.(bool)$sale->to_check);
                Log::info('checked: '.(bool)$sale->checked);
                Log::info('discount_stock: '.(bool)$sale->discount_stock);
                if (!(bool)$sale->to_check && !(bool)$sale->checked && (bool)$sale->discount_stock && Self::usa_stock($article)) {

                    $amount = Self::getAmount($sale, $article);

                    /*
                        Con `varios_precios` el articulo va a la venta como VARIOS renglones (uno por
                        precio, cada uno con su cantidad). Lo que sale del stock es la suma de esos
                        renglones, no la cantidad del item "padre", que es la que quedo en el
                        formulario antes de repartir.
                    */
                    if (Self::tiene_varios_precios($article)) {
                        $amount = Self::get_amount_varios_precios($article['varios_precios']);
                    }

                    $stock_a_descontar = Self::juntar_stock_a_descontar($stock_a_descontar, $article, $amount);

                } else {
                    Log::info('No se desconto stock para article_id '.$article['id']);
                }

                Self::check_que_este_el_articulos($sale, $article);

            }
        }

        // Si se activa discount_stock por primera vez, tratar como primera confirmación
        // para que se use la cantidad total y no la diferencia con artículos previos
        $es_primer_descuento = $se_esta_confirmando_por_primera_vez || $se_activando_discount_stock;

        foreach ($stock_a_descontar as $a_descontar) {
            ArticleHelper::discountStock($a_descontar['id'], $a_descontar['amount'], $sale, $previus_articles, $es_primer_descuento, $a_descontar['article_variant_id']);
        }
    }

    /**
     * Suma la cantidad de un renglon a lo que hay que descontar del stock de su articulo + variante
     * (ver attachArticles()).
     *
     * La clave es el id del articulo y la variante NORMALIZADA: null, 0 y '' son "sin variante", el
     * mismo criterio de `ArticleHelper::misma_variante()`, que es con el que
     * `get_amount_for_stock_movement()` junta los renglones previos de la venta. Se lo usa a el y no
     * una copia de la regla: si la clave usara la variante cruda, un renglon con variante 0 y otro con
     * null volverian a ser dos descuentos contra el mismo previo, que es justo lo que esto evita.
     *
     * Se guarda la variante CRUDA del primer renglon de la clave: es la que le llegaba hasta hoy a
     * `discountStock()` y la que queda escrita en el movimiento.
     *
     * @param  array  $stock_a_descontar  Lo juntado hasta ahora: clave => [id, article_variant_id, amount].
     * @param  array  $article            El renglon del request.
     * @param  float  $amount             Lo que ese renglon saca del stock.
     * @return array  `$stock_a_descontar` con la cantidad sumada.
     */
    static function juntar_stock_a_descontar($stock_a_descontar, $article, $amount) {

        if (isset($article['article_variant_id'])) {
            $article_variant_id = $article['article_variant_id'];
        } else {
            $article_variant_id = null;
        }

        // misma_variante(x, null) dice si x es "sin variante": la clave usa el mismo criterio.
        $variante_de_la_clave = ArticleHelper::misma_variante($article_variant_id, null) ? '' : (int) $article_variant_id;

        $clave = (int) $article['id'].'-'.$variante_de_la_clave;

        if (!isset($stock_a_descontar[$clave])) {
            $stock_a_descontar[$clave] = [
                'id'                    => $article['id'],
                'article_variant_id'    => $article_variant_id,
                'amount'                => 0,
            ];
        }

        $stock_a_descontar[$clave]['amount'] += (float) $amount;

        return $stock_a_descontar;
    }

    /**
     * ¿El renglon esta en modo "varios precios"? Tiene que traer `varios_precios` con AL MENOS una
     * fila.
     *
     * 🔴 Un `varios_precios` VACIO es un renglon NORMAL, igual que en la SPA
     * (`mixins/vender/varios_precios.js::tiene_varios_precios()`). Queda vacio cuando el vendedor borra
     * todas las filas con el tachito, y ahi el renglon vuelve a valer su precio de lista por su
     * cantidad. Si la API lo tomara como "varios precios" (un `is_array` a secas, como hasta el
     * 3/10/2026) no adjunta ninguna fila, el stock descuenta 0, y el renglon solo llega a la venta
     * porque `check_que_este_el_articulos()` lo adjunta despues, por casualidad a su precio de lista.
     *
     * @param  array  $article  Un renglon del request.
     * @return bool
     */
    static function tiene_varios_precios($article) {
        return isset($article['varios_precios'])
            && is_array($article['varios_precios'])
            && count($article['varios_precios']) > 0;
    }

    /**
     * Una fila de `varios_precios` lista para `attachArticle()`: ES EL RENGLON, con otro precio y otra
     * cantidad (mision varios-precios-descuento-renglon, 3/10/2026).
     *
     * Parte del renglon padre ENTERO y le saca solo lo que es de la cantidad o del precio del padre;
     * despues le pone lo de la fila (precio, cantidad y bases) y recien ahi resuelve el precio que se
     * guarda con `precio_y_base_de_varios_precios()`.
     *
     * 🔴 LISTA NEGRA Y NO LISTA BLANCA, a proposito. Hasta esta mision la fila se armaba al reves: con
     * una lista blanca de tres claves del padre (`id`, `name`, `name_vender_personalizado`) mas el
     * precio y la cantidad de la fila, y todo lo demas se perdia en silencio. Lo que se perdia era
     * justo lo que importa: el `discount` del renglon (las filas quedaban sin descuento, la factura y
     * los PDF cobraban de mas y la suma de las filas no daba `sales.total`), el costo (`getCost()`
     * daba null y la ganancia era el 100 % del precio) y la variante (al borrar o editar la venta, el
     * stock volvia al articulo padre aunque se habia descontado de la variante). No volver a una lista
     * blanca "para estar seguros": se repetiria este mismo defecto con el proximo dato por-articulo que
     * se le agregue al renglon. Con la lista negra ese dato llega solo a las filas.
     *
     * Lo que se saca del padre, y por que:
     *  - `varios_precios`: la fila es un renglon comun, no otro renglon con filas.
     *  - `calculated_price_vender` y `price_vender_personalizado`: son el total y el input del padre.
     *  - `checked_amount`, `returned_amount` y `delivered_amount`: son cantidades del PADRE y no se
     *    copian (decision de Lucas). Heredada, la chequeada le ganaria a la cantidad de la fila en
     *    `getAmount()`, y la entregada prenderia `en_acopio` en una venta que nadie acopio.
     *  - `price_vender_con_recargos`, `price_vender_sin_recargos` y `price_vender_sin_descuentos`: son
     *    el precio y las bases del PADRE; la fila trae las suyas.
     *
     * Queda heredado: `discount`, el costo (`cost`, `costo_real`, `cost_in_dollars`, `presentacion`,
     * `unidades_individuales`), `iva` / `iva_id`, `article_variant_id`, `price_type_personalizado_id`,
     * `name`, `name_vender_personalizado` y el `pivot` (en la edicion congela el costo, como en
     * cualquier renglon).
     *
     * @param  array  $article      El renglon padre, tal cual vino en el request.
     * @param  array  $otro_precio  Una fila de su `varios_precios`.
     * @return array  La fila armada como renglon.
     */
    static function fila_de_varios_precios($article, $otro_precio) {

        $fila = $article;

        // La lista negra: lo que es de la cantidad o del precio del padre (ver el PHPDoc).
        $claves_del_padre = [
            'varios_precios',
            'calculated_price_vender',
            'price_vender_personalizado',
            'checked_amount',
            'returned_amount',
            'delivered_amount',
            'price_vender_con_recargos',
            'price_vender_sin_recargos',
            DescuentosEnPreciosEsquemaHelper::CLAVE_REQUEST,
        ];

        foreach ($claves_del_padre as $clave) {
            unset($fila[$clave]);
        }

        /*
            El precio sale SIEMPRE de la fila, como hasta hoy (una fila sin `price_vender` ya era un
            error). No se completa con el del padre: ese es el precio de lista, no el de esta fila.
        */
        $fila['price_vender'] = Self::precio_de_fila_de_varios_precios($otro_precio);

        $fila['amount'] = Self::cantidad_de_fila_de_varios_precios($otro_precio);

        // Solo si la fila lo trae: sin el, precio_y_base_de_varios_precios() guarda el tipeado.
        if (array_key_exists('price_vender_con_recargos', $otro_precio)) {
            $fila['price_vender_con_recargos'] = $otro_precio['price_vender_con_recargos'];
        }

        /*
            🔴 La base es la de la FILA o null, NUNCA la del padre (por eso se saco arriba):
            `RecargosEnPreciosEsquemaHelper::base_del_item()` la lee con `array_key_exists`, y una base
            del padre que quedara en la fila se guardaria como si fuera la de este precio.
        */
        if (array_key_exists('price_vender_sin_recargos', $otro_precio)) {
            $fila['price_vender_sin_recargos'] = $otro_precio['price_vender_sin_recargos'];
        } else {
            $fila['price_vender_sin_recargos'] = null;
        }

        /*
            Y lo mismo para la base de DESCUENTOS (mision descuentos-aplicar-al-precio-del-articulo,
            8/10/2026): la de la FILA o null, NUNCA la del padre. Una base de descuentos del padre
            que quedara en la fila se guardaria como si fuera el precio original de ESTE precio.
        */
        if (array_key_exists(DescuentosEnPreciosEsquemaHelper::CLAVE_REQUEST, $otro_precio)) {
            $fila[DescuentosEnPreciosEsquemaHelper::CLAVE_REQUEST] = $otro_precio[DescuentosEnPreciosEsquemaHelper::CLAVE_REQUEST];
        } else {
            $fila[DescuentosEnPreciosEsquemaHelper::CLAVE_REQUEST] = null;
        }

        $fila = array_merge($fila, CotizacionPorArticuloHelper::datos($otro_precio));
        if (isset($otro_precio['pivot'])) $fila['pivot'] = $otro_precio['pivot'];
        unset($fila['_foto_monetaria_guardada']);
        return Self::precio_y_base_de_varios_precios($fila);
    }

    /**
     * El precio de UNA fila de `varios_precios`, sin leer una clave que puede no estar: el
     * `price_vender` de la fila (lo que tipeo el vendedor) y, si no viene, el
     * `price_vender_con_recargos` (el precio final de la misma fila). Null si no trae ninguno.
     *
     * `price_vender` presente pero vacio ('') es un precio, como siempre: la SPA lo cuenta como 0.
     *
     * @param  array  $otro_precio  Una fila de `varios_precios`.
     * @return mixed  El precio tal cual vino, o null.
     */
    static function precio_de_fila_de_varios_precios($otro_precio) {

        if (isset($otro_precio['price_vender'])) {
            return $otro_precio['price_vender'];
        }

        if (isset($otro_precio['price_vender_con_recargos'])) {
            return $otro_precio['price_vender_con_recargos'];
        }

        return null;
    }

    /**
     * Las filas de `varios_precios` de un renglon que se pueden guardar (mision
     * panchito-venta-price-vender, 1/11/2026).
     *
     * Hasta esta mision una fila sin `price_vender` tiraba `Undefined array key` y la venta daba 500.
     * La SPA puede mandarla asi: `JSON.stringify` descarta las claves `undefined` (Enter en el input
     * "Personalizado" de un renglon que todavia no tiene precio tipeado). Tres casos:
     *
     *  - Todas las filas traen precio: se devuelven tal cual (el caso de siempre).
     *  - Una fila sin precio y SIN cantidad (fila vacia): se devuelve null, que significa "guardar el
     *    renglon como uno normal, con el precio y la cantidad del padre". Es lo que la SPA cobro: con
     *    esa fila `Number(undefined)` da NaN, `calculated_price_vender` queda en NaN (falso) y
     *    `getTotalItem()` toma `price_vender × amount` del padre. Descartar solo la fila dejaba las
     *    lineas guardadas desparejas con `sales.total`. Queda en el log, con la venta y el articulo.
     *  - Una fila sin precio y CON cantidad: alguien tipeo cuanto llevaba y no a cuanto. No se inventa
     *    un precio: 422 con un mensaje que dice cual es el renglon. Es un rechazo definitivo para la
     *    SPA, que deja la venta guardada en el equipo.
     *
     * @param  array  $article  El renglon padre, con su `varios_precios`.
     * @param  \App\Models\Sale  $sale
     * @return array|null  Las filas, o null si hay que guardar el renglon como uno normal.
     * @throws \Illuminate\Validation\ValidationException
     */
    static function filas_validas_de_varios_precios($article, $sale = null) {

        $hay_fila_vacia = false;

        foreach ($article['varios_precios'] as $otro_precio) {

            if (!is_array($otro_precio) || !is_null(Self::precio_de_fila_de_varios_precios($otro_precio))) {
                continue;
            }

            $trae_cantidad = array_key_exists('amount', $otro_precio) && $otro_precio['amount'] != '';

            if ($trae_cantidad) {

                $nombre = isset($article['name']) ? $article['name'] : ('articulo '.($article['id'] ?? '?'));

                throw \Illuminate\Validation\ValidationException::withMessages([
                    'items' => ['El artículo «'.$nombre.'» tiene una fila de varios precios con cantidad pero sin precio. Completá el precio de esa fila o sacala de la venta.'],
                ]);
            }

            $hay_fila_vacia = true;
        }

        if ($hay_fila_vacia) {

            Log::warning('Venta'.($sale ? ' n° '.$sale->num : '').': el article_id '.($article['id'] ?? '?').' trajo una fila de varios_precios sin precio ni cantidad; se guarda como renglon normal con el precio del padre ('.($article['price_vender'] ?? 'sin precio').' x '.($article['amount'] ?? 'sin cantidad').').');

            return null;
        }

        return $article['varios_precios'];
    }

    /**
     * La cantidad de UNA fila de `varios_precios`: la que se guarda en su renglon Y la que sale del
     * stock (`get_amount_varios_precios()` suma estas). Una sola regla para las dos cosas, a
     * proposito: hasta el 3/10/2026 eran dos, y una fila con cantidad 0 se guardaba con 1 pero
     * descontaba 0 del stock.
     *
     * Vacia cuenta como 1, la regla de siempre al guardar la fila y la misma de la SPA
     * (`recalcular_varios_precios()`: `amount != ''`). El `== ''` suelto es el de siempre y es a
     * proposito: en PHP 7.4 tambien da true para null, 0 y false (y false para '0'). Una fila sin la
     * clave cuenta como vacia, como ya la contaba el stock.
     *
     * @param  array  $otro_precio  Una fila de `varios_precios`.
     * @return mixed  La cantidad tal cual vino, o 1.
     */
    static function cantidad_de_fila_de_varios_precios($otro_precio) {

        if (!array_key_exists('amount', $otro_precio) || $otro_precio['amount'] == '') {
            return 1;
        }

        return $otro_precio['amount'];
    }

    /**
     * Cantidad total que sale del stock con `varios_precios`: la suma de las cantidades de cada fila,
     * resueltas con la MISMA regla con la que se guardan (`cantidad_de_fila_de_varios_precios()`).
     *
     * @param  array  $varios_precios
     * @return float
     */
    static function get_amount_varios_precios($varios_precios) {
        $total = 0;
        foreach ($varios_precios as $otro_precio) {
            $total += (float) Self::cantidad_de_fila_de_varios_precios($otro_precio);
        }
        return $total;
    }

    /**
     * El precio que se guarda y su base, para UN renglon de `varios_precios` (mision
     * recargos-en-precios-editable, 28/9/2026).
     *
     * 🔴 ACA EL PRECIO QUE SE GUARDA NO ES `price_vender`, SI VIENE `price_vender_con_recargos`. Es
     * el unico tipo de renglon donde pasa: en `varios_precios` `price_vender` es LO QUE TIPEO EL
     * VENDEDOR en el input de cada precio, y la SPA no lo pisa con el precio recargado (si lo
     * pisara, apagar y prender la opcion le iria cambiando el numero que escribio). Por eso manda
     * el precio final aparte, en `price_vender_con_recargos`, y la base en
     * `price_vender_sin_recargos`.
     *
     * La SPA nueva manda `price_vender_con_recargos` SIEMPRE, tambien con la opcion apagada: ahi
     * vale lo mismo que el precio tipeado y `price_vender_sin_recargos` va en null, asi que se
     * guarda el tipeado con la base en NULL sin que este metodo tenga que distinguir nada.
     *
     * 🔴 EL NOMBRE `price_vender_con_recargos` QUEDO CHICO (mision descuentos-aplicar-al-precio-del-
     * articulo, 8/10/2026) Y NO SE RENOMBRA. Desde esa mision es EL PRECIO FINAL DEL RENGLON con los
     * descuentos y/o los recargos de venta adentro, segun cual de las dos opciones este prendida. Se
     * conserva el nombre por compatibilidad hacia atras: una SPA vieja y una API nueva (o al reves)
     * tienen que seguir entendiendose en este campo. Lo que cambia el significado de cada base es la
     * pila de capas: `price_vender_sin_recargos` es el precio sin los recargos (con los descuentos, si
     * los tiene adentro) y `price_vender_sin_descuentos` es el precio ORIGINAL, sin descuentos ni
     * recargos.
     *
     * Sin `price_vender_con_recargos` —solo la SPA VIEJA, anterior a esta mision— se guarda
     * `price_vender` como siempre y las bases van en NULL AUNQUE VENGAN `price_vender_sin_recargos` o
     * `price_vender_sin_descuentos`: en ese caso el precio guardado es el tipeado, que no tiene ni el
     * recargo ni el descuento adentro, y una base NO NULL diria lo contrario. La invariante de las
     * columnas manda sobre lo que diga el payload.
     *
     * @param  array  $otro_precio  La fila ya armada como renglon por `fila_de_varios_precios()`: con
     *                              el precio, la cantidad y las bases de la fila, nunca las del padre.
     * @return array  La misma fila, con `price_vender` y las dos bases resueltos.
     */
    static function precio_y_base_de_varios_precios($otro_precio) {

        $con_recargos = isset($otro_precio['price_vender_con_recargos'])
                            ? $otro_precio['price_vender_con_recargos']
                            : null;

        if (!is_null($con_recargos) && $con_recargos !== '' && is_numeric($con_recargos)) {

            $otro_precio['price_vender'] = $con_recargos;

            return $otro_precio;
        }

        $otro_precio['price_vender_sin_recargos'] = null;
        $otro_precio[DescuentosEnPreciosEsquemaHelper::CLAVE_REQUEST] = null;

        return $otro_precio;
    }

    static function usa_stock($article) {
        $_article = Article::find($article['id']);
        if (!is_null($_article)) {
            // Log::info('article stock: '.$_article->stock);
            return !is_null($_article->stock);
        } else {
            // Log::info('No se encontro article id '.$article['id']);
        }
        return false;
    }

    static function attachArticle($sale, $article, $fecha_agregado = null) {
        
        $delivered_amount = Self::getDeliveredAmount($article);

        $amount = Self::getAmount($sale, $article);
        $cost = Self::getCost($sale, $article);
        $price = $article['price_vender'];
        /**
         * Precio unitario sin IVA persistido para uso posterior en PDF sin recálculo.
         */
        $price_sin_iva = Self::get_price_sin_iva($article, $price);

        $ganancia = (float)$price - (float)$cost;

        /*
            🔴 La base (`price_sin_recargos_de_venta`) entra por la guarda de esquema y NO como una
            clave mas de este array (mision recargos-en-precios-editable, 28/9/2026): en la ventana
            del deploy la columna no existe y nombrarla tumba el alta de TODA venta. Ver
            `RecargosEnPreciosEsquemaHelper`.

            La API no la calcula ni la valida contra `price`: la calcula la SPA, que es la que
            recarga el precio. Clave ausente (SPA vieja) = NULL, y en una venta con la opcion
            prendida eso la deja bloqueada en VENDER — el modo de falla seguro. No se "completa"
            dividiendo `price` por el factor de los recargos: el precio guardado puede venir
            redondeado, y un precio adivinado es justo lo que la columna existe para evitar.
        */
        /*
            Y la base de DESCUENTOS (`price_sin_descuentos_de_venta`, el precio ORIGINAL; mision
            descuentos-aplicar-al-precio-del-articulo, 8/10/2026) entra por SU guarda, anidada con la
            de arriba: dos columnas, dos memos. Mismas reglas: la API no la calcula ni la valida, y
            clave ausente (SPA vieja) = NULL.
        */
        $datos_pivot = DescuentosEnPreciosEsquemaHelper::agregar_al_pivot(RecargosEnPreciosEsquemaHelper::agregar_al_pivot([
            'amount'                => $amount,
            'ganancia'              => $ganancia * $amount,
            'cost'                  => $cost,
            'price'                 => $price,
            'price_sin_iva'         => $price_sin_iva,
            'returned_amount'       => Self::getReturnedAmount($article),
            'delivered_amount'      => $delivered_amount,
            'discount'              => Self::getDiscount($article),
            /**
             * Alícuota de IVA al momento de la venta.
             * Se persiste para que notas de crédito y devoluciones usen el mismo IVA
             * sin verse afectadas por cambios futuros en el artículo.
             */
            'iva_percentage'        => Self::get_iva_percentage_for_pivot($article),
            'checked_amount'        => Self::getCheckedAmount($sale, $article),
            'article_variant_id'    => Self::getArticleVariantId($article),
            'variant_description'    => Self::getVariantDescription($article),
            /**
             * Nombre personalizado de la línea; null si no difiere del artículo.
             */
            'name'                  => Self::get_custom_name_for_pivot($article),
            'price_type_personalizado_id'    => Self::get_price_type_personalizado($article),

            'fecha_agregado'        => $fecha_agregado,

            'created_at'            => Carbon::now(),
        ], RecargosEnPreciosEsquemaHelper::base_del_item($article), 'article_sale'), DescuentosEnPreciosEsquemaHelper::base_del_item($article), 'article_sale');
        $foto = $article['_foto_monetaria_guardada'] ?? null;
        if ($foto && $sale->relationLoaded('foto_cotizacion_original')
            && $sale->getRelation('foto_cotizacion_original') == ['moneda_id' => $sale->moneda_id, 'iva_aplicado' => $sale->iva_aplicado, 'iva_en_articulos_sin_iva' => $sale->iva_en_articulos_sin_iva]
            && (float) ($foto['discount'] ?? 0) == (float) Self::getDiscount($article)
            && abs((float) $foto['cost'] - (float) $cost) < 0.000001 && abs((float) $foto['amount'] - (float) $amount) < 0.000001) {
            foreach (['ganancia', 'iva_percentage', 'price_sin_iva'] as $campo) {
                if (array_key_exists($campo, $foto)) {
                    $datos_pivot[$campo] = $foto[$campo];
                }
            }
        }
        $sale->articles()->attach($article['id'], CotizacionPorArticuloHelper::agregar($datos_pivot, $article, 'article_sale'));

        if (!is_null($delivered_amount) && !$sale->en_acopio) {
            $sale->en_acopio = 1;
            $sale->save();
        }
    }

    /**
     * Cambia el precio de los renglones de una venta ya guardada (endpoint
     * `PUT api/sale/update-prices/{id}`, `SaleController::updatePrices()`).
     *
     * 🔴 Y recalcula la GANANCIA de la línea, que hasta el 17/9/2026 no se tocaba. El pivot quedaba
     * con la ganancia del precio VIEJO —`(price_viejo − cost) × amount`— cada vez que alguien
     * editaba el precio de una venta guardada: un dato incorrecto que el sistema seguía generando
     * todos los días.
     *
     * Y no era sólo un número feo en una columna. Esa línea desincronizada cumple la firma
     * aritmética con la que `sale:sanear-costo-de-linea` reconoce las líneas que rompió
     * `set_costo_ventas`, así que el saneo la confundía con una línea a corregir y la "arreglaba"
     * sin que estuviera rota. Ese comando terminó necesitando una guarda extra para no comérselas:
     * la guarda tapa el síntoma, esto saca la causa.
     *
     * El `cost` y el `amount` se LEEN del pivot y no se recalculan: son la foto del momento de la
     * venta y este endpoint no los toca. La convención es la misma de `attachArticle()`, la ganancia
     * TOTAL de la línea y no la unitaria: `(price − cost) × amount`.
     *
     * ⚠️ Con `cost` en NULL la ganancia se persiste en NULL, que ya significa "no se puede calcular"
     * en el resto del sistema (`sales.ganancia`), en vez de inventarle un costo de cero. Pasa, por
     * ejemplo, con las líneas que deja `OrderProductionHelper::attachSaleArticles()`. Ojo con la
     * asimetría: `attachArticle()` sí le inventa el cero en ese caso (`(float) null` da 0, o sea
     * ganancia = precio × cantidad), y eso quedó como está a propósito — es el camino de creación,
     * con su propia batería de tests, y cambiarlo es una decisión aparte.
     *
     * @param  \App\Models\Sale $sale
     * @param  array $items Renglones con el precio nuevo, tal cual los manda la SPA.
     * @return void
     */
    static function updateItemsPrices($sale, $items) {
        foreach ($items as $item) {
            if (isset($item['is_article']) && $item['price_vender'] != '') {
                /**
                 * Recalcula precio sin IVA cada vez que se actualiza precio de artículo.
                 */
                $price_sin_iva = Self::get_price_sin_iva($item, $item['price_vender']);

                /*
                    La base se escribe SIEMPRE que se escribe el precio, aunque la clave no venga
                    (mision recargos-en-precios-editable, 28/9/2026). Con la clave, es la que
                    calculo el modal de "Actualizar precios" de la SPA nueva. SIN la clave (SPA
                    vieja) va NULL, y no se deja la base vieja: la base describe al `price` de la
                    MISMA fila, y un precio nuevo con la base del precio anterior haria que VENDER,
                    al reabrir la venta, recalcule desde un numero que ya no existe — o sea, que
                    cambie el precio que el vendedor acaba de poner. NULL la deja bloqueada, que es
                    lo seguro.
                */
                /*
                    Y lo mismo para la base de DESCUENTOS (mision descuentos-aplicar-al-precio-del-
                    articulo, 8/10/2026): se escribe SIEMPRE con el precio, y sin la clave va NULL.
                    Dejar la base de descuentos vieja con un precio nuevo haria que VENDER, al
                    reabrir, parta de un precio original que ya no es el de este renglon.
                */
                $cambios = DescuentosEnPreciosEsquemaHelper::agregar_al_pivot(RecargosEnPreciosEsquemaHelper::agregar_al_pivot([
                    'price' => $item['price_vender'],
                    'price_sin_iva' => $price_sin_iva,
                ], RecargosEnPreciosEsquemaHelper::base_del_item($item), 'article_sale'), DescuentosEnPreciosEsquemaHelper::base_del_item($item), 'article_sale');

                /*
                    🔴 Con la clave `article_variant_id` (la SPA nueva la manda SIEMPRE, con 0 para
                    el renglón sin variante) se escriben SOLO las filas de esa variante, cada una con
                    SU ganancia (misión variantes-mismo-articulo-en-vender, 8/10/2026). Sin la clave
                    (SPA vieja) queda lo de siempre: `updateExistingPivot()` escribe todas las filas
                    del artículo, y con dos variantes a precios distintos las dos terminaban con el
                    último precio.
                */
                if (array_key_exists('article_variant_id', $item)) {

                    foreach (Self::filas_del_renglon($sale->id, $item['id'], $item['article_variant_id']) as $fila) {

                        $cambios_de_la_fila = $cambios;

                        $cambios_de_la_fila['ganancia'] = Self::ganancia_de_linea($fila->cost, $fila->amount, $item['price_vender']);

                        DB::table('article_sale')
                            ->where('id', $fila->id)
                            ->update($cambios_de_la_fila);
                    }

                    continue;
                }

                /** Línea actual, para leerle el costo y la cantidad que ya tiene guardados. */
                $linea = $sale->articles()->find($item['id']);

                if (!is_null($linea) && !is_null($linea->pivot)) {

                    $cambios['ganancia'] = Self::ganancia_de_linea(
                        $linea->pivot->cost,
                        $linea->pivot->amount,
                        $item['price_vender']
                    );
                }

                $sale->articles()->updateExistingPivot($item['id'], $cambios);
            } else if (isset($item['is_service']) && $item['price_vender'] != '') {
                $service = Service::find($item['id']);
                $service->price = $item['price_vender'];
                $service->save();
                // La base va con el precio, por el mismo motivo que en el renglon de articulo de arriba.
                $sale->services()->updateExistingPivot($item['id'], DescuentosEnPreciosEsquemaHelper::agregar_al_pivot(RecargosEnPreciosEsquemaHelper::agregar_al_pivot([
                                                        'price' => $item['price_vender'],
                                                    ], RecargosEnPreciosEsquemaHelper::base_del_item($item), 'sale_service'), DescuentosEnPreciosEsquemaHelper::base_del_item($item), 'sale_service'));
            }
        }
    }

    /**
     * La ganancia de UNA línea de venta, sola y sin efectos.
     *
     * 🔴 Es la ganancia TOTAL de la línea, no la unitaria: `(price − cost) × amount`. Es la
     * convención que fija `attachArticle()` al crear la venta (`'ganancia' => $ganancia * $amount`),
     * y la que respeta todo lo que lee esa columna.
     *
     * Devuelve null cuando no hay con qué calcular —sin costo o sin cantidad—, que es lo mismo que
     * significa null en `sales.ganancia`. Inventarle un costo de cero informaría como ganancia el
     * precio entero.
     *
     * @param  mixed $cost Costo UNITARIO guardado en el pivot.
     * @param  mixed $amount Cantidad de la línea.
     * @param  mixed $price Precio unitario nuevo.
     * @return float|null
     */
    static function ganancia_de_linea($cost, $amount, $price) {
        if (is_null($cost) || is_null($amount)) {
            return null;
        }

        return ((float) $price - (float) $cost) * (float) $amount;
    }

    /**
     * Obtiene la alícuota de IVA del artículo al momento de la venta para persistirla en el pivot.
     * Usa la misma jerarquía de resolución que get_price_sin_iva para mantener coherencia.
     *
     * @param array $article_data Datos del artículo recibidos desde request/flujo interno.
     * @return float|string|int Porcentaje de IVA; 21 como valor por defecto si no se resuelve.
     */
    static function get_iva_percentage_for_pivot($article_data)
    {
        if (CotizacionPorArticuloHelper::datos($article_data) && isset($article_data['pivot']['iva_percentage'])) {
            return Self::normalize_iva_percentage_for_pivot($article_data['pivot']['iva_percentage']);
        }
        /** @var float|string|int $iva_percentage Alícuota por defecto cuando no hay IVA explícito. */
        $iva_percentage = 21;

        if (isset($article_data['iva']) && isset($article_data['iva']['percentage'])) {
            $iva_percentage = $article_data['iva']['percentage'];
        } elseif (isset($article_data['iva_id']) && !is_null($article_data['iva_id'])) {
            $iva_model = Iva::find($article_data['iva_id']);
            if (!is_null($iva_model)) {
                $iva_percentage = $iva_model->percentage;
            }
        } elseif (isset($article_data['id'])) {
            $article_model = Article::find($article_data['id']);
            if (!is_null($article_model) && !is_null($article_model->iva_id)) {
                $iva_model = Iva::find($article_model->iva_id);
                if (!is_null($iva_model)) {
                    $iva_percentage = $iva_model->percentage;
                }
            }
        }

        return Self::normalize_iva_percentage_for_pivot($iva_percentage);
    }

    /**
     * Normaliza el valor de IVA que se va a persistir en las columnas iva_percentage de los pivots
     * (article_sale y article_current_acount).
     *
     * POR QUE ESAS COLUMNAS SON DE TEXTO Y NO DECIMALES (grupo 275, 30/7/2026):
     * ivas.percentage es una columna string que guarda tanto alicuotas numericas ('21', '10.5')
     * como etiquetas fiscales ('Exento', 'No Gravado'). Los pivots nacieron decimal(8,2) y cualquier
     * venta con un articulo exento se caia entera con un error de MySQL. No se puede colapsar
     * 'Exento' y 'No Gravado' a 0: ante ARCA son alicuotas distintas de 0%, y el desglose de IVA del
     * comprobante deja de cerrar. Por eso la columna espeja el tipo de su fuente. Si alguna vez se
     * quiere volver a un tipo numerico, primero hay que separar la etiqueta fiscal del porcentaje en
     * la tabla ivas, no antes.
     *
     * @param mixed $value Valor resuelto desde ivas.percentage o el default.
     * @return string|null Texto a persistir, o null si no hay valor utilizable.
     */
    static function normalize_iva_percentage_for_pivot($value)
    {
        if (is_null($value)) {
            return null;
        }

        $value = trim((string) $value);

        if ($value === '') {
            return null;
        }

        return $value;
    }

    /**
     * Obtiene precio unitario sin IVA para persistir en article_sale.
     *
     * @param array $article_data Datos de artículo recibidos desde request/flujo interno.
     * @param float|int|string $price_with_iva Precio unitario con IVA.
     * @return float
     */
    static function get_price_sin_iva($article_data, $price_with_iva) {
        /**
         * Se parsea como float para normalizar entradas string provenientes de formularios.
         */
        $price_with_iva = (float) $price_with_iva;
        /**
         * Valor por defecto cuando no se logra resolver IVA del artículo.
         */
        $iva_percentage = 21;

        if (CotizacionPorArticuloHelper::datos($article_data) && isset($article_data['pivot']['iva_percentage'])) {
            $iva_percentage = $article_data['pivot']['iva_percentage'];
        } else if (isset($article_data['iva']) && isset($article_data['iva']['percentage'])) {
            $iva_percentage = $article_data['iva']['percentage'];
        } else if (isset($article_data['iva_id']) && !is_null($article_data['iva_id'])) {
            $iva_model = Iva::find($article_data['iva_id']);
            if (!is_null($iva_model)) {
                $iva_percentage = $iva_model->percentage;
            }
        } else if (isset($article_data['id'])) {
            $article_model = Article::find($article_data['id']);
            if (!is_null($article_model) && !is_null($article_model->iva_id)) {
                $iva_model = Iva::find($article_model->iva_id);
                if (!is_null($iva_model)) {
                    $iva_percentage = $iva_model->percentage;
                }
            }
        }

        /**
         * Si la condición IVA no es numérica gravada, se conserva precio original.
         */
        if (
            $iva_percentage === 'No Gravado'
            || $iva_percentage === 'Exento'
            || (float) $iva_percentage == 0
        ) {
            return round($price_with_iva, 2);
        }

        return round($price_with_iva / (((float) $iva_percentage / 100) + 1), 2);
    }

    /*
        Los tres `attach*` de abajo (promociones, combos y servicios) guardan la base del renglon
        igual que `attachArticle()`, y por la misma guarda de esquema (mision
        recargos-en-precios-editable, 28/9/2026).

        🔴 NO SE FILTRA POR TIPO NI POR `surchages_in_services`. Desde esta mision, con la opcion
        prendida, combos y promociones TAMBIEN llevan el recargo adentro del precio (decision 2 de
        Lucas: la opcion decide donde se ve el recargo, nunca si se cobra), y un servicio lo lleva
        solo si la venta tiene "recargos en servicios". Esa regla la aplica la SPA, que es la que
        recarga el precio: un servicio sin recargo llega con la clave en null. Si el back filtrara
        por su cuenta, dos lugares decidirian lo mismo y el dia que no coincidan un renglon con el
        recargo adentro quedaria sin base (bloqueado) o uno sin recargo quedaria con base (y apagar
        la opcion le cambiaria el precio).

        🔴 LO MISMO VALE PARA LA BASE DE DESCUENTOS (`price_sin_descuentos_de_venta`; mision
        descuentos-aplicar-al-precio-del-articulo, 8/10/2026), que se escribe en estos tres `attach*`
        igual que la de recargos y por su propia guarda. Con su opcion prendida, combos y promociones
        llevan el descuento adentro, y un servicio lo lleva solo con "descuentos en servicios": la
        SPA decide, la API no filtra.
    */
    static function attachPromocionVinotecas($sale, $promocion_vinotecas, $previus_promos) {
        foreach ($promocion_vinotecas as $promo) {
            if (isset($promo['is_promocion_vinoteca'])) {
                $sale->promocion_vinotecas()->attach($promo['id'], DescuentosEnPreciosEsquemaHelper::agregar_al_pivot(RecargosEnPreciosEsquemaHelper::agregar_al_pivot([
                                                            'amount' => (float)$promo['amount'],
                                                            'price' => $promo['price_vender'],
                                                            'created_at' => Carbon::now(),
                                                        ], RecargosEnPreciosEsquemaHelper::base_del_item($promo), 'promocion_vinoteca_sale'), DescuentosEnPreciosEsquemaHelper::base_del_item($promo), 'promocion_vinoteca_sale'));
                PromocionVinotecaHelper::discount_stock_promocion_vinoteca($sale, $promo, $previus_promos);
            }
        }
    }

    /**
     * @param  \App\Models\Sale  $sale
     * @param  array             $combos           Los renglones del request (`items`).
     * @param  mixed             $previus_combos   Para el stock (puede venir en null aunque la venta ya tuviera combos).
     * @param  array|null        $costos_previos   `ComboCostoDeVentaHelper::costos_previos()` de los combos que la venta
     *                                             ya tenía (solo en la edición): esos conservan su costo congelado.
     */
    static function attachCombos($sale, $combos, $previus_combos, $costos_previos = null) {
        foreach ($combos as $combo) {
            if (isset($combo['is_combo'])) {
                $sale->combos()->attach($combo['id'], DescuentosEnPreciosEsquemaHelper::agregar_al_pivot(RecargosEnPreciosEsquemaHelper::agregar_al_pivot([
                                                            'amount' => (float)$combo['amount'],
                                                            'price' => $combo['price_vender'],
                                                            /*
                                                                🔴 El costo UNITARIO del combo lo decide el servidor (misión
                                                                combos-calculados, Parte A2, 30/9/2026): Σ del costo de línea de cada
                                                                componente si el combo es calculado, o `combos.cost` si es manual.
                                                                NUNCA se lee `$combo['cost']`: ni el que mande el SPA ni el
                                                                `order_combo.cost` que `CreateSaleOrderHelper` copia del pedido de
                                                                la tienda (que hoy llega en NULL y mañana puede traer cualquier
                                                                cosa). Sin este costo, `sales.ganancia` tomaba el precio ENTERO
                                                                del combo como ganancia. NULL si no se puede resolver; ver
                                                                `ComboCostoDeVentaHelper`.

                                                                Se calcula acá, con los descuentos y recargos de la venta ya
                                                                adjuntados (`attachProperies()` los adjunta antes), porque la
                                                                cuenta que aplica los descuentos a los costos los lee.

                                                                🔴 EN UNA EDICIÓN, un combo que la venta YA TENÍA conserva su
                                                                costo congelado (`$costos_previos`, leído de la base): recalcularlo
                                                                con el costo de hoy cambiaría la ganancia de una venta vieja por
                                                                editarle cualquier cosa. Solo los combos NUEVOS se calculan.
                                                            */
                                                            'cost' => ComboCostoDeVentaHelper::costo_para_renglon($sale, $combo['id'], $costos_previos),
                                                            'created_at' => Carbon::now(),
                                                        ], RecargosEnPreciosEsquemaHelper::base_del_item($combo), 'combo_sale'), DescuentosEnPreciosEsquemaHelper::base_del_item($combo), 'combo_sale'));

                ComboHelper::discount_articles_stock($sale, $combo, $previus_combos);
            }
        }
    }

    static function attachServices($sale, $services) {
        foreach ($services as $service) {
            if (isset($service['is_service'])) {
                $sale->services()->attach($service['id'], DescuentosEnPreciosEsquemaHelper::agregar_al_pivot(RecargosEnPreciosEsquemaHelper::agregar_al_pivot([
                    'price' => $service['price_vender'],
                    'amount' => $service['amount'],
                    'returned_amount'   => Self::getReturnedAmount($service),
                    'discount' => Self::getDiscount($service),
                ], RecargosEnPreciosEsquemaHelper::base_del_item($service), 'sale_service'), DescuentosEnPreciosEsquemaHelper::base_del_item($service), 'sale_service'));
            }
        }
    }

    static function updateCurrentAcountsAndCommissions($sale, $foto_previa = null) {

        // Los otros llamadores conservan su comportamiento. En una edición se compara el estado
        // persistido, sin confiar en una marca enviada por el navegador ni omitir otros cambios.
        $conservar_cuenta = false;
        $conservar_comisiones = false;
        if (!is_null($foto_previa)) {
            $foto_actual = \App\Http\Controllers\Helpers\sale\EfectosFinancierosDeVentaHelper::foto($sale);
            $conservar_cuenta = $foto_previa['cuenta'] === $foto_actual['cuenta'];
            $conservar_comisiones = $foto_previa['comisiones'] === $foto_actual['comisiones'];
        }

        if ($conservar_cuenta && $conservar_comisiones) {
            return;
        }

        /*
            Se evalua ANTES de borrar si la venta va a volver a la cuenta corriente, con las
            mismas dos condiciones que decide create_current_acount(). El comportamiento no
            cambia -una venta que el usuario paso a omitida tiene que salir de la cuenta
            corriente-, lo que se gana es el rastro: el bug de San Cayetano (mision 56) saco
            ventas de la cuenta corriente de sus clientes y no dejo una sola linea en ningun lado,
            porque el borrado y la no-recreacion son dos pasos que por separado parecen correctos.
        */
        if (!is_null($sale->client_id) && !Self::va_a_volver_a_la_cuenta_corriente($sale)) {

            $current_acount_previa = CurrentAcount::where('sale_id', $sale->id)
                                            ->whereNull('haber')
                                            ->first();

            if (!is_null($current_acount_previa)) {

                /*
                    Los dos motivos, no uno: pueden darse a la vez, y el log de una venta que se
                    fue de la cuenta corriente se lee justamente para entender por que.
                */
                $motivos = [];

                if ($sale->omitir_en_cuenta_corriente) {
                    $motivos[] = 'omitir_en_cuenta_corriente vino en '.var_export($sale->omitir_en_cuenta_corriente, true);
                }

                if (!$sale->save_current_acount) {
                    $motivos[] = 'save_current_acount vino en '.var_export($sale->save_current_acount, true);
                }

                Log::info(
                    'SaleHelper: la venta '.$sale->id.' SALE de la cuenta corriente del cliente '
                    .$sale->client_id.'. Motivo: '.implode(' y ', $motivos)
                    .'. Se borra el movimiento '.$current_acount_previa->id.' y no se recrea.'
                );
            }
        }

        // El cobro al vender pertenece a esta venta y no se debe soltar para imputarlo por FIFO.
        $cobro_al_vender = $conservar_cuenta ? null : \App\Http\Controllers\Helpers\sale\CobroAlVenderHelper::cobro_vigente($sale);
        $credit_account_id_anterior = $conservar_cuenta || $cobro_al_vender ? null : Self::deleteCurrentAcountFromSale($sale);
        if (!$conservar_comisiones) {
            Self::deleteSellerCommissionsFromSale($sale);
        }

        /*
            🔴 La cuenta en la que entra el movimiento nuevo la recalcula ENTERA
            CurrentAcountFromSaleHelper (checkSaldos siempre; checkPagos si hay movimientos
            posteriores a la venta o saldo a favor), misión cuenta-corriente-carrera-y-velocidad,
            23/9/2026. Hasta hoy acá se repetía check_saldos_y_pagos() cuando había movimientos
            posteriores, o sea que en ese caso la cuenta se re-imputaba DOS veces seguidas —en Fenix,
            dos checkPagos de ~10 s cada uno por guardado—, y cuando el helper decidía mal que la venta
            era "la última" (comparaba por día) la única que corría era ésta.
        */
        $credit_account_id_nuevo = $conservar_cuenta || $cobro_al_vender ? null : Self::create_current_acount($sale);
        if ($cobro_al_vender) {
            \App\Http\Controllers\Helpers\sale\CobroAlVenderHelper::actualizar_debito($sale, $cobro_al_vender);
        }

        if (!$conservar_comisiones) {
            Self::crear_comision($sale);
        }

        /*
            🔴 Y la cuenta de la que SALIÓ el movimiento viejo, si no es la misma: la edición le cambió
            el cliente o la moneda a la venta, o la venta dejó de ir a la cuenta corriente. Esa cuenta
            perdió un débito en el medio de su cadena (y las imputaciones que lo saldaban) y nadie la
            recalculaba: quedaba cortada desde ahí hasta que otra cosa la tocara.
        */
        if (!is_null($credit_account_id_anterior) && $credit_account_id_anterior != $credit_account_id_nuevo) {

            Log::info('updateCurrentAcountsAndCommissions: el movimiento de la venta '.$sale->id.' salió de la cuenta '.$credit_account_id_anterior.'. Se la recalcula entera.');

            CurrentAcountHelper::check_saldos_y_pagos($credit_account_id_anterior);
        }

    }

    /**
     * Recalcula SOLO la comisión del vendedor de una venta que ya no está en revisión de depósito,
     * sin tocar su cuenta corriente.
     *
     * 🔴 Misión comision-mostrador-edicion-y-confirmacion (4/11/2026). La comisión no depende del
     * cliente: una venta de MOSTRADOR (sin cliente) con vendedor genera comisión `active` desde el
     * alta (`comisiones\Helper::get_status()`). Pero `SaleController::update()` y `updatePrices()`
     * solo llamaban a `updateCurrentAcountsAndCommissions()` con cliente, que es la condición que
     * protege la cuenta corriente, y la comisión quedó colgada de ella: una venta de mostrador de
     * $1.000 con vendedor al 10 % editada a $2.000 se quedaba con $100, y la que nacía en depósito
     * (`to_check`, sin comisión) y se confirmaba no generaba nunca la suya. Este método es el
     * camino de comisión de esa función, aparte de su cuenta, para las ventas sin cliente.
     *
     * Con `$foto_previa` (la edición) se compara contra la foto de comisiones de hoy, la misma que
     * usa `updateCurrentAcountsAndCommissions()`: si el hecho económico no cambió se conserva la
     * comisión tal cual (no se recrea ni se le pisa `liquidada_at`). Sin foto (`updatePrices`) se
     * recalcula siempre, como hace el camino con cliente.
     *
     * Respeta el motor de comisión del dueño (`ComisionesHelper::crear_comision()`: ros_mar,
     * fenix, golonorte, truvari, distri_creo o el genérico). Sin vendedor no deja nada: borra la
     * comisión que hubiera y `crear_comision()` no crea otra.
     *
     * @param  \App\Models\Sale  $sale
     * @param  array|null  $foto_previa  `EfectosFinancierosDeVentaHelper::foto()` tomada antes de editar.
     * @return void
     */
    static function actualizar_comisiones($sale, $foto_previa = null) {

        if (!is_null($foto_previa)) {

            $foto_actual = \App\Http\Controllers\Helpers\sale\EfectosFinancierosDeVentaHelper::foto($sale);

            if ($foto_previa['comisiones'] === $foto_actual['comisiones']) {
                return;
            }
        }

        Self::deleteSellerCommissionsFromSale($sale);

        /*
            Los motores leen relaciones de la venta: ros_mar, golonorte y truvari comisionan por
            renglón (`articles`, `promocion_vinotecas`), fenix pregunta por `current_acount` y todos
            por `seller`. Se las descarta para que cada motor las lea de la base con lo que la
            edición acaba de escribir, y no de una copia cargada antes (defensivo: hoy la venta que
            llega a este método no las trae cargadas, pero el día que alguien las cargue en el
            medio la comisión saldría de datos viejos).
        */
        foreach (['articles', 'combos', 'promocion_vinotecas', 'services', 'current_acount', 'seller'] as $relacion) {
            $sale->unsetRelation($relacion);
        }

        Self::crear_comision($sale);
    }

    /**
     * Saca la venta de la cuenta corriente en la que estaba y deja esa cuenta recalculada (cadena de
     * saldos e imputaciones). Para cuando la venta deja de tener cliente: no entra a ninguna otra
     * cuenta, así que no hay un movimiento nuevo que recalcule nada.
     *
     * Misión cuenta-corriente-carrera-y-velocidad (23/9/2026). El llamador tiene que haber tomado el
     * candado de la cuenta del cliente viejo al entrar (CuentaCorrienteLock).
     *
     * @param  \App\Models\Sale  $sale
     * @return int|null  El id de la cuenta de la que salió el movimiento, o null si no había.
     */
    static function sacar_de_la_cuenta_corriente($sale) {

        $credit_account_id = Self::deleteCurrentAcountFromSale($sale);

        if (!is_null($credit_account_id)) {

            Log::info('SaleHelper: la venta '.$sale->id.' quedó sin cliente. Se saca su movimiento de la cuenta '.$credit_account_id.' y se la recalcula entera.');

            CurrentAcountHelper::check_saldos_y_pagos($credit_account_id);
        }

        return $credit_account_id;
    }

    /**
     * Saca de la cuenta corriente el movimiento (débito) de la venta, liberando los pagos dirigidos
     * a él y sus imputaciones.
     *
     * @param  \App\Models\Sale  $sale
     * @return int|null  El id de la cuenta de la que salió el movimiento, o null si no había. No
     *                   recalcula esa cuenta: eso le toca al llamador (updateCurrentAcountsAndCommissions,
     *                   DeleteSaleHelper), que sabe si después entra otro movimiento.
     */
    static function deleteCurrentAcountFromSale($sale) {
        $current_acount = CurrentAcount::where('sale_id', $sale->id)
                                        ->whereNull('haber')
                                        ->first();

        if (is_null($current_acount)) {
            return null;
        }

        $credit_account_id = $current_acount->credit_account_id;

        if (!is_null($current_acount)) {



            /*
                Chequeo si habia algun pago especifico (con to_pay_id) para esta venta.
                Si lo habia, lo libero para que aporte a otras ventas.

                Van TODOS, no el primero: desde el grupo 327 la nota de credito de una
                devolucion tambien apunta con to_pay_id a la venta que la origino, asi que
                una misma venta puede tener a la vez esa NC y un pago imputado a mano. Si se
                libera solo uno, el otro queda apuntando a una fila borrada y
                CurrentAcountPagoHelper::setSinPagar() lo resuelve en null: ese movimiento
                deja de imputarse por completo, sin error visible.
            */
            $pagos_dirigidos = CurrentAcount::where('to_pay_id', $current_acount->id)
                                            ->get();

            foreach ($pagos_dirigidos as $pago_dirigido) {
                $pago_dirigido->to_pay_id = null;
                $pago_dirigido->save();
            }


            // Elimino current_acount de la venta
            $current_acount->pagado_por()->detach();
            $current_acount->delete();
        }

        return $credit_account_id;
    }

    static function deleteSellerCommissionsFromSale($sale) {
        $seller_commissions = SellerCommission::where('sale_id', $sale->id)
                                            ->whereNull('haber')
                                            ->get(['id', 'seller_id', 'moneda_id']);

        // Grupo 268 · Prompt 02, bug E: antes se borraba sin recalcular los saldos posteriores.
        // Se guardan los pares seller_id + moneda_id afectados ANTES de destruir las filas.
        $pares = [];
        foreach ($seller_commissions as $seller_commission) {
            $moneda_id = !is_null($seller_commission->moneda_id) ? $seller_commission->moneda_id : 1;
            $pares[$seller_commission->seller_id.'-'.$moneda_id] = [
                'seller_id' => $seller_commission->seller_id,
                'moneda_id' => $moneda_id,
            ];
        }

        SellerCommission::destroy($seller_commissions->pluck('id'));

        foreach ($pares as $par) {
            ComisionesHelper::recalcular_saldos($par['seller_id'], $par['moneda_id']);
        }
    }

    static function getDiscount($item) {
        if (isset($item['discount'])) {
            return $item['discount'];
        }
        return null;
    }

    static function getAmount($sale, $article) {
        if ($sale->confirmed && isset($article['checked_amount']) && !is_null($article['checked_amount'])) {
            return (float)$article['checked_amount'];
        }
        return (float)$article['amount'];
    }

    static function getCheckedAmount($sale, $article) {
        if (isset($article['checked_amount']) && !is_null($article['checked_amount'])) {
            if ($sale->confirmed && isset($article['checked_amount']) && !is_null($article['checked_amount']) && (float)$article['checked_amount'] > 0) {
                return null;
            }
            return $article['checked_amount'];
        }
        return null;
    }

    static function getArticleVariantId($article) {
        if (isset($article['article_variant_id']) && $article['article_variant_id'] != 0) {
            return $article['article_variant_id'];
        }
        return null;
    }

    static function get_price_type_personalizado($article) {
        if (isset($article['price_type_personalizado_id']) && $article['price_type_personalizado_id'] != 0) {
            return $article['price_type_personalizado_id'];
        }
        return null;
    }

    static function getVariantDescription($article) {
        if (isset($article['article_variant_id']) && $article['article_variant_id'] != 0) {
            $article_variant = ArticleVariant::find($article['article_variant_id']);
            
            if (!is_null($article_variant)) {
                return $article_variant->variant_description;
            }
        }
        return null;
    }

    /**
     * Resuelve el nombre personalizado para persistir en article_sale.
     * Solo guarda valor si el operador modificó el nombre respecto al artículo.
     *
     * @param  array  $article  Datos del ítem enviados desde vender.
     * @return string|null
     */
    static function get_custom_name_for_pivot($article)
    {
        if (!isset($article['name_vender_personalizado'])) {
            return null;
        }

        $custom_name = trim((string) $article['name_vender_personalizado']);
        if ($custom_name === '') {
            return null;
        }

        $article_base_name = '';
        if (isset($article['name'])) {
            $article_base_name = trim((string) $article['name']);
        } else {
            $article_model = Article::find($article['id']);
            if (!is_null($article_model)) {
                $article_base_name = trim((string) $article_model->name);
            }
        }

        if ($custom_name === $article_base_name) {
            return null;
        }

        return $custom_name;
    }

    static function getReturnedAmount($item) {
        if (isset($item['returned_amount'])) {
            return $item['returned_amount'];
        }
        return null;
    }

    static function getDeliveredAmount($item) {
        if (isset($item['delivered_amount'])) {
            return $item['delivered_amount'];
        }
        return null;
    }

    /**
     * Las `unidades_individuales` con las que hay que dividir el costo de un item y, cuando hace
     * falta, la ficha (`articles.costo_real`, el costo del BULTO) con la que se decide si el costo
     * guardado en un pivot es el del bulto sin dividir.
     *
     * Si el item TRAE la clave `unidades_individuales` (aunque sea null o 0) se respeta lo que mandó
     * el front, igual que siempre: la tabla de VENDER permite editarla por venta y el API no la pisa.
     * Si la clave NO viene, se lee de `articles.unidades_individuales`.
     *
     * 🔴 POR QUÉ el API la busca él mismo (misión ganancia-unidades-individuales, 29/9/2026): antes
     * "clave ausente" significaba "no dividir", o sea que el API le creía al front un dato que él
     * mismo tiene en la base. Cualquier camino que llegara sin la clave —el SPA viejo, una respuesta
     * liviana de búsqueda, un camino de IA, un duplicado— guardaba el costo del BULTO como unitario.
     * Así nació la venta 54.499 de ferretotal (presupuesto 411, SPA del 2/9 sin la clave).
     *
     * La ficha se toma de `$item['costo_real']` si viene numérica y > 0; si no, de la base. Las dos
     * lecturas salen de UNA sola consulta por renglón, y solo cuando falta algo que hace falta:
     * las unidades cuando la clave no viene, y la ficha únicamente para la rama del pivot y solo si
     * las unidades pueden ser > 1 (con ui <= 1 la guarda del pivot no actúa, no se la busca).
     *
     * `DB::table` y no `Article::find`: sin scopes ni eventos, y solo dos columnas. Se filtra por el
     * `user_id` de la venta para no leer nunca el artículo de otra cuenta. Los ítems sin `id`
     * numérico mayor a 0 (servicios, artículos inactivos con id <= 0) no consultan nada.
     *
     * @param  \App\Models\Sale|\App\Models\Budget $sale
     * @param  array $item
     * @param  bool $con_costo_de_pivot  Si el item va por la rama del pivot (ahí se necesita la ficha).
     * @return array  `['unidades' => mixed, 'costo_real' => mixed]`; el llamador decide si son > 0.
     */
    private static function get_unidades_y_ficha_del_item($sale, $item, $con_costo_de_pivot) {

        $tiene_la_clave = array_key_exists('unidades_individuales', $item);

        // Lo que manda el front manda; sin la clave, pendiente de leer de la base.
        $unidades = $tiene_la_clave ? $item['unidades_individuales'] : null;

        $ficha = null;

        if (isset($item['costo_real']) && is_numeric($item['costo_real']) && (float) $item['costo_real'] > 0) {
            $ficha = $item['costo_real'];
        }

        $falta_leer_unidades = !$tiene_la_clave;

        // Solo la rama del pivot usa la ficha, y solo si las unidades pueden ser > 1.
        $falta_leer_ficha = $con_costo_de_pivot
            && is_null($ficha)
            && ($falta_leer_unidades || (is_numeric($unidades) && (float) $unidades > 1));

        if (!$falta_leer_unidades && !$falta_leer_ficha) {
            return ['unidades' => $unidades, 'costo_real' => $ficha];
        }

        if (!isset($item['id']) || !is_numeric($item['id']) || (int) $item['id'] <= 0) {
            return ['unidades' => $unidades, 'costo_real' => $ficha];
        }

        $fila = DB::table('articles')
                    ->where('id', (int) $item['id'])
                    ->where('user_id', $sale->user_id)
                    ->first(['unidades_individuales', 'costo_real']);

        if (!is_null($fila)) {
            if ($falta_leer_unidades) {
                $unidades = $fila->unidades_individuales;
            }

            if (is_null($ficha)) {
                $ficha = $fila->costo_real;
            }
        }

        return ['unidades' => $unidades, 'costo_real' => $ficha];
    }

    static function getCost($sale, $item) {
        $user = $sale->user;
        Log::info('getCost');

        if (is_object($item)) {
            $item = json_decode(json_encode($item), true);
        }

        if (isset($item['_foto_monetaria_guardada'])) {
            return $item['_foto_monetaria_guardada']['cost'];
        }
        if (CotizacionPorArticuloHelper::datos($item) && isset($item['pivot']) && array_key_exists('cost', $item['pivot'])) {
            return $item['pivot']['cost'];
        }

        $cost = null;

        /*
         * Una sola vez por renglón: la usan la rama del pivot y la división del final, y la consulta
         * a la base (cuando falta la clave o hace falta la ficha) no tiene por qué repetirse.
         */
        $con_costo_de_pivot = isset($item['pivot']) && isset($item['pivot']['cost']);

        $lectura = Self::get_unidades_y_ficha_del_item($sale, $item, $con_costo_de_pivot);

        $unidades_individuales = $lectura['unidades'];

        // Si se esta actualizando, se retorna el valor que estaba guardado (ya cotizado)
        if (
            isset($item['pivot'])
            && isset($item['pivot']['cost'])
        ) {
            Log::info('retornando del pivot: '.$item['pivot']['cost']);
            $cost = (float) $item['pivot']['cost'];

            /*
             * 🔴 NO simplificar esto a "devolver el pivot tal cual", ni a "dividir siempre por las
             * unidades": el costo guardado en el pivot de una venta o de un presupuesto puede ser
             * el del BULTO sin dividir (el 2/9/2026 el SPA viejo guardó así el presupuesto 411 de
             * ferretotal) y este return lo propagaba de venta en venta y de presupuesto a venta.
             * La venta 54.499 salió con PRECINTOS a costo 4118,66 y precio 61,78.
             *
             * Y tampoco se puede comparar contra `articles.costo_real` de hoy: la ficha cambia
             * DESPUÉS de la venta (mangueras 3073/3074/3075: costo_real hoy 6,17 contra 388,77 con
             * el que se vendió, margen del 50 % y ganancia positiva; ese "arreglo" las rompería).
             * El criterio único —`CostoDeLineaDeVentaHelper::corregir_costo_de_bulto_sin_dividir`—
             * mira el PRECIO DE LA PROPIA LÍNEA (solo actúa si la línea pierde más del doble de lo
             * que factura Y dividir por las unidades la vuelve coherente) y, para no confundir una
             * pérdida real con un bulto sin dividir, exige además que el costo guardado esté más
             * cerca del BULTO que de la UNIDAD según la ficha de hoy (`costo_real`, del ítem o de la
             * base): sin eso, una línea sana con ui > 1 vendida a pérdida fuerte —cost 100, price 40,
             * ui 10— se "arreglaba" a 10. Una línea ya dividida pasa intacta, así que no hay riesgo
             * de dividir dos veces. Es una defensa: no reemplaza al saneo del histórico.
             *
             * El precio de la línea: `price_vender` (venta), si no `pivot.price`, si no `price`.
             */
            $price_de_la_linea = null;

            if (isset($item['price_vender'])) {
                $price_de_la_linea = $item['price_vender'];
            } else if (isset($item['pivot']['price'])) {
                $price_de_la_linea = $item['pivot']['price'];
            } else if (isset($item['price'])) {
                $price_de_la_linea = $item['price'];
            }

            return (float) CostoDeLineaDeVentaHelper::corregir_costo_de_bulto_sin_dividir(
                $cost,
                $price_de_la_linea,
                $unidades_individuales,
                $lectura['costo_real']
            );
        }


        // Solo truvari
        if (
            !$cost
            && isset($item['presentacion'])
        ) {

            $item_cost = (float)$item['cost'];
            if (isset($item['costo_real'])) {
                $item_cost = (float)$item['costo_real'];
            }
            
            $cost =  $item_cost * (float)$item['presentacion'];
        }


        if (!$cost) {
            if (isset($item['costo_real'])) {
                $cost = (float)$item['costo_real'];
            } else if (isset($item['cost'])) {
                $cost = (float)$item['cost'];
            }
        }

        Log::info('cost: '.$cost);

        if ($cost > 0) {

            /*
             * 🔴 La cotización SIEMPRE sale de CotizacionDeVentaHelper::resolver_para_costo() y no de
             * `(float) $sale->valor_dolar` pelado (misión corregir-ventas-en-dolares, 30/9/2026).
             * Con la venta sin valor_dolar el pelado daba 0: en la rama de dólares `$cost /= 0` era
             * un "Division by zero" (HTTP 500) y en la de pesos `$cost *= 0` guardaba el costo del
             * renglón en CERO, sin error y con la ganancia igual al precio entero.
             *
             * El helper cuenta con el dólar de la venta si sirve, con el del dueño si no (con un
             * warning) y, si tampoco hay, devuelve null: en ese caso el costo se deja como está,
             * sin dividir ni multiplicar, en vez de inventar un número. `store()` ya rechazó con 422
             * la venta que necesita cotización y no la trae; esta red es para los caminos que no
             * pasan por ahí (confirmar presupuesto, IA, SaleModificationsHelper, BudgetHelper).
             */
            /*
             * 🔴 Pesos es TODO lo que no es dólares (decisión de Lucas, 30/9/2026: una venta con
             * `moneda_id` NULL o 0 se trata SIEMPRE como pesos). Antes esta rama era `== 1` y la de
             * dólares `== 2`: una venta sin moneda no entraba en ninguna y el costo de un artículo
             * cargado en dólares quedaba sin convertir (en dólares, dentro de una venta en pesos).
             */
            if ($sale->moneda_id != CotizacionDeVentaHelper::MONEDA_DOLAR) {
                // Pesos: solo se convierte el costo de un artículo cargado en dólares.
                if (
                    CotizacionDeVentaHelper::item_esta_en_dolares($item)
                    // && (
                    //     $user
                    //     && $user->cotizar_precios_en_dolares == 0
                    // )
                ) {
                    $valor_dolar = (CotizacionPorArticuloHelper::positiva($item['cotizacion_aplicada'] ?? null) ? (float) $item['cotizacion_aplicada'] : CotizacionDeVentaHelper::resolver_para_costo($sale, $user));

                    if (!is_null($valor_dolar)) {
                        $cost *= $valor_dolar;
                    }
                }

            } else {

                /*
                 * Dólares: solo se convierte el costo de un artículo cargado en PESOS (el que está
                 * en dólares ya viene en la moneda de la venta). Un renglón sin la clave
                 * `cost_in_dollars` es un artículo en pesos: antes esta rama la leía sin `isset` y
                 * un renglón armado a mano moría con "Undefined index".
                 */
                if (CotizacionDeVentaHelper::item_esta_en_pesos($item)) {

                    $valor_dolar = (CotizacionPorArticuloHelper::positiva($item['cotizacion_aplicada'] ?? null) ? (float) $item['cotizacion_aplicada'] : CotizacionDeVentaHelper::resolver_para_costo($sale, $user));

                    if (!is_null($valor_dolar)) {
                        $cost /= $valor_dolar;
                    }
                }
            }
        }

        if (!is_null($user) && $user->aplicar_descuentos_de_venta_a_costos) {
            
            foreach ($sale->discounts as $discount) {
                $cost -= $cost * $discount->pivot->percentage / 100;
            }
            foreach ($sale->surchages as $surchage) {
                $cost += $cost * $surchage->pivot->percentage / 100;
            }
        }

        if (
            $unidades_individuales
            && (float)$unidades_individuales > 0
        ) {
            $cost /= (float)$unidades_individuales;
        }

        return $cost;
    }

    /**
     * Calcula el factor multiplicativo que en `getCost` se aplica al costo unitario
     * cuando el usuario tiene `aplicar_descuentos_de_venta_a_costos`: por cada descuento
     * de la venta se multiplica por (1 − porcentaje/100) y por cada recargo por (1 + porcentaje/100).
     *
     * Equivale al producto de los pasos de los bucles sobre `discounts` y `surchages` en `getCost`.
     *
     * @param \App\Models\Sale $sale Venta con relaciones `discounts` y `surchages` cargadas (pivote con `percentage`).
     * @return float|null Factor (> 0). `null` si el factor sería 0 (p. ej. descuento 100 %), no se puede revertir dividiendo.
     */
    static function sale_cost_factor_from_sale_discounts_and_surchages($sale) {
        /**
         * Acumulador del factor aplicado al costo antes de persistir en `article_sale.cost`.
         */
        $factor = 1.0;

        foreach ($sale->discounts as $discount) {
            /**
             * Porcentaje de descuento de venta asociado por pivote.
             */
            $percentage = (float) $discount->pivot->percentage;
            $factor *= (1 - $percentage / 100);
        }

        foreach ($sale->surchages as $surchage) {
            /**
             * Porcentaje de recargo de venta asociado por pivote.
             */
            $percentage = (float) $surchage->pivot->percentage;
            $factor *= (1 + $percentage / 100);
        }

        if ($factor <= 0) {
            return null;
        }

        return $factor;
    }

    /**
     * Revierte en la tabla pivote `article_sale` el efecto de descuentos y recargos a nivel venta sobre
     * el costo unitario guardado (inverso de la rama de `getCost` que aplica porcentajes de la venta).
     * Recalcula `ganancia` en pivote como (precio unitario − costo unitario) × cantidad, coherente con `attachArticle`.
     *
     * No es idempotente: ejecutar dos veces sobre la misma venta volvería a dividir costos ya corregidos.
     *
     * @param \App\Models\Sale $sale Venta con `articles`, `discounts`, `surchages` y `user` cargados.
     * @return array{articles_updated: int, reason_skipped: string|null} Conteo de filas pivote actualizadas o motivo de omisión.
     */
    static function restore_article_pivot_costs_without_sale_discounts($sale) {
        /**
         * Usuario dueño de la venta; misma referencia que usa `getCost` para el flag de costos.
         */
        $user = $sale->user;

        // if (is_null($user) || !(bool) $user->aplicar_descuentos_de_venta_a_costos) {
        //     return [
        //         'articles_updated' => 0,
        //         'reason_skipped' => 'user_missing_or_flag_off',
        //     ];
        // }

        /**
         * Sin descuentos ni recargos de venta, el factor es 1 y no hay nada que revertir a nivel venta.
         */
        if ($sale->discounts->isEmpty() && $sale->surchages->isEmpty()) {
            return [
                'articles_updated' => 0,
                'reason_skipped' => 'no_sale_discounts_or_surchages',
            ];
        }

        /**
         * Factor por el que hubo que dividir el costo persistido para obtener el costo “sin” dto/rec de venta.
         */
        $factor = Self::sale_cost_factor_from_sale_discounts_and_surchages($sale);

        if (is_null($factor)) {
            return [
                'articles_updated' => 0,
                'reason_skipped' => 'invalid_zero_factor',
            ];
        }

        /**
         * Contador de filas en pivote actualizadas.
         */
        $articles_updated = 0;

        foreach ($sale->articles as $article) {
            /**
             * Costo unitario actualmente guardado (con dto/rec de venta ya aplicados al crearse, si correspondía).
             */
            $stored_unit_cost = (float) $article->pivot->cost;

            /**
             * Costo unitario restaurado (antes de aplicar porcentajes de la venta al costo).
             */
            $restored_unit_cost = $stored_unit_cost / $factor;

            /**
             * Precio unitario en pivote y cantidad para recalcular ganancia como en `attachArticle`.
             */
            $unit_price = (float) $article->pivot->price;
            $amount = (float) $article->pivot->amount;

            /**
             * Ganancia total en línea: (precio − costo unitario restaurado) × cantidad.
             */
            $ganancia_line = ($unit_price - $restored_unit_cost) * $amount;

            $sale->articles()->updateExistingPivot($article->id, [
                'cost' => $restored_unit_cost,
                'ganancia' => $ganancia_line,
            ]);

            $articles_updated++;
        }

        return [
            'articles_updated' => $articles_updated,
            'reason_skipped' => null,
        ];
    }

    static function getDolar($article, $dolar_blue) {
        if (isset($article['with_dolar']) && $article['with_dolar']) {
            return $dolar_blue;
        }
        return null;
    }

    static function detachItems($sale, $sale_modification) {
        $sale->setRelation('foto_cotizacion_original', ['moneda_id' => $sale->moneda_id, 'iva_aplicado' => $sale->iva_aplicado, 'iva_en_articulos_sin_iva' => $sale->iva_en_articulos_sin_iva]);


        SaleModificationsHelper::attach_articulos_antes_de_actualizar($sale, $sale_modification);

        $sale->articles()->detach();
        $sale->combos()->detach();
        $sale->services()->detach();
        $sale->promocion_vinotecas()->detach();
    }

    static function restaurar_stock($sale) {
        foreach ($sale->articles as $article) {
            if (count($article->addresses) >= 1 && !is_null($sale->address_id)) {
                foreach ($article->addresses as $article_address) {
                    if ($article_address->pivot->address_id == $sale->address_id) {
                        $new_amount = $article_address->pivot->amount + $article->pivot->amount;
                        $article->addresses()->updateExistingPivot($article_address->id, [
                            'amount'    => $new_amount,
                        ]);
                    }
                }
            } else if (!is_null($article->stock)) {
                $stock = 0;
                $stock = (int)$article->pivot->amount;
                $article->stock += $stock;
                $article->save();
            }
            // Self::deleteStockMovement($sale, $article);
        }
    }

    static function deleteStockMovement($sale, $article) {
        $stock_movement = StockMovement::where('sale_id', $sale->id)
                                        ->where('article_id', $article->id)
                                        ->first();
        if (!is_null($stock_movement)) {
            $stock_movement->delete();
        }
    }

    static function get_sub_total($sale) {
        $total_articles = 0;
        $total_combos = 0;
        $total_services = 0;
        $total_promocion_vinotecas = 0;

        $sale->load('articles');
        $sale->load('combos');
        $sale->load('promocion_vinotecas');
        $sale->load('services');
        

        foreach ($sale->articles as $article) {
            $total_articles += Self::getTotalItem($article);
        }
        foreach ($sale->combos as $combo) {
            $total_combos += Self::getTotalItem($combo);
        }
        foreach ($sale->promocion_vinotecas as $promocion_vinoteca) {
            $total_promocion_vinotecas += Self::getTotalItem($promocion_vinoteca);
        }
        foreach ($sale->services as $service) {
            $total_services += Self::getTotalItem($service);
        }

        $sub_total = $total_articles + $total_combos + $total_promocion_vinotecas + $total_services;

        
        return $sub_total;
    }

    static function getTotalSale($sale, $with_discount = true, $with_surchages = true, $with_seller_commissions = false, $load_info = false) {
        $total_articles = 0;
        $total_combos = 0;
        $total_services = 0;
        $total_promocion_vinotecas = 0;

        if ($load_info) {
            $sale->load('articles');
            $sale->load('combos');
            $sale->load('promocion_vinotecas');
            $sale->load('services');
            $sale->load('discounts');
            $sale->load('surchages');
        }
        

        foreach ($sale->articles as $article) {
            $total_articles += Self::getTotalItem($article);
        }
        foreach ($sale->combos as $combo) {
            $total_combos += Self::getTotalItem($combo);
        }
        foreach ($sale->promocion_vinotecas as $promocion_vinoteca) {
            $total_promocion_vinotecas += Self::getTotalItem($promocion_vinoteca);
        }
        foreach ($sale->services as $service) {
            $total_services += Self::getTotalItem($service);
        }

        $sub_total = $total_articles + $total_combos + $total_promocion_vinotecas + $total_services;

        /*
            `sales.descuento` ES PORCENTAJE (confirmado por Lucas, 24/8/2026) y se aplica SOLO
            al total de los articulos, igual que la SPA (`vender_set_total.js::aplicar_descuento()`:
            "Aplicando descuento del X% solo al total de los articulos"). Hasta esta tanda aca se
            restaba como MONTO fijo, y toda venta con descuento que pasara por este metodo (la
            confirmacion de una venta chequeada, set_total_sales) quedaba con un total distinto
            del que calculo el front y del que factura AfipItemCalculator (que siempre lo aplico
            como porcentaje, renglon por renglon).

            La guarda truthy (y no `> 0`) es a proposito: un descuento NEGATIVO es como el
            sistema representa un recargo global, y la SPA lo aplica igual (`if (this.descuento)`).
            Mismo criterio que PuntosBaseHelper::factor_descuentos_de_venta().
        */
        if ($sale->descuento) {
            $total_articles -= $total_articles * $sale->descuento / 100;
        }

        /*
            🔴 LA GUARDA DEL FLAG DE DESCUENTOS (mision descuentos-aplicar-al-precio-del-articulo,
            8/10/2026), gemela de la de recargos de mas abajo: con `aplicar_descuentos_directo_a_items`
            el precio de cada renglon YA TRAE el descuento adentro, y restarlo aca otra vez lo cobraria
            DOS veces. Envuelve a LOS CUATRO buckets —combos y promociones incluidos— y a los servicios
            (que solo llevan el descuento adentro con `discounts_in_services`: sin esa opcion no lo
            llevan adentro NI se les resta al pie, que es lo que ya hacia el `if` de servicios).

            El flag decide DONDE se ve el descuento, nunca SI se cobra: no hay forma de que prender o
            apagar la opcion deje de cobrar un descuento, porque la SPA reescribe todos los precios
            junto con el flag. No "simplificar" sacando un bucket de esta guarda.
        */
        if (
            $with_discount
            && !$sale->aplicar_descuentos_directo_a_items
        ) {
            foreach ($sale->discounts as $discount) {
                $total_articles -= $total_articles * $discount->pivot->percentage / 100;
                $total_combos -= $total_combos * $discount->pivot->percentage / 100;
                $total_promocion_vinotecas -= $total_promocion_vinotecas * $discount->pivot->percentage / 100;

                if ($sale->discounts_in_services) {
                    $total_services -= $total_services * $discount->pivot->percentage / 100;
                }
            }
        }

        /*
            🔴 La guarda del flag envuelve a LOS CUATRO buckets, combos y promociones incluidos, y
            asi tiene que quedar. Desde la mision recargos-en-precios-editable (28/9/2026), con la
            opcion prendida VENDER mete el recargo adentro del precio de combos y promociones
            tambien (antes no lo hacia y el recargo, directamente, no se cobraba en ellos). Sacar
            un bucket de esta guarda —"total, los combos nunca lo traian adentro"— lo cobraria dos
            veces.
        */
        if (
            $with_surchages
            && !$sale->aplicar_recargos_directo_a_items
        ) {
            foreach ($sale->surchages as $surchage) {
                $total_articles += $total_articles * $surchage->pivot->percentage / 100;
                $total_combos += $total_combos * $surchage->pivot->percentage / 100;
                $total_promocion_vinotecas += $total_promocion_vinotecas * $surchage->pivot->percentage / 100;

                if ($sale->surchages_in_services) {
                    $total_services += $total_services * $surchage->pivot->percentage / 100;
                }
            }
        }

        $total = $total_articles + $total_services + $total_combos + $total_promocion_vinotecas;
        

        if ($sale->cuota_id) {
            
        }

        foreach ($sale->current_acount_payment_methods as $payment_method) {
            // if ($payment_method->pivot->cuota_id)
        }

       

        if ($with_seller_commissions) {
            foreach ($sale->seller_commissions as $seller_commission) {
                $total -= $seller_commission->debe;
            }
        }

        /*
            EL TOTAL FORZADO VA ULTIMO, DESPUES DE TODO (mision forzar-total-por-monto, 17/9/2026).
            Ver `aplicar_forzar_total_monto()` justo abajo para el porque del lugar y de la guarda.

            🔴 POR QUE AL FINAL Y NO EN EL MEDIO, que es donde se estaria tentado de ponerlo al
            lado de `$sale->descuento`. El monto es la diferencia contra EL TOTAL QUE VIO EL
            VENDEDOR EN PANTALLA: la venta daba 4.012 y el cliente pago 4.000, entonces el monto
            es -12 sobre el total completo. Si se aplicara antes de los descuentos y recargos, esos
            porcentajes caerian tambien sobre el monto forzado y el total dejaria de dar 4.000
            exacto, que es lo unico que el forzado promete.

            Y por eso mismo se aplica al `$total` ya armado y no a `$total_articles`: ESE es el
            defecto que esta mision viene a cerrar. La extension `forzar_total` vieja mandaba un
            porcentaje que se restaba solo a los articulos, y despues el total se rearmaba sumando
            articulos + servicios + combos + promociones. En una venta con servicios o combos el
            numero forzado no aparecia por ningun lado.

            La guarda de null va adentro de `get_forzar_total_monto()`: sin forzado esto es una
            suma de cero y el camino comun no cambia en nada.
        */
        $total = Self::aplicar_forzar_total_monto($sale, $total);

        return $total;
    }

    /**
     * Le aplica a un total el monto del forzado, con la guarda del total negativo.
     *
     * ─────────────────────────────────────────────────────────────────────────────
     *  🔴 POR QUE ESTA GUARDA EXISTE DEL LADO DEL BACK Y NO ALCANZA CON LA DE VENDER
     * ─────────────────────────────────────────────────────────────────────────────
     *
     *  El monto queda FIJO una vez aplicado, igual que cualquier descuento de venta. El caso borde
     *  es que los renglones de la venta cambien despues de forzar hasta que el total base quede por
     *  debajo del monto: ahi el forzado ya no describe nada y aplicarlo deja un total negativo.
     *
     *  En VENDER eso lo cubre el vendedor, que ve el numero. Pero hay un camino donde el total se
     *  recalcula SIN QUE LA SPA PARTICIPE: `attachProperies()` llama a `update_total_sale()` cuando
     *  una venta `to_check` se confirma por primera vez, justamente porque el total que mando
     *  VENDER no contempla las unidades chequeadas por el deposito. Medido: comercio con
     *  `check_sales`, venta forzada a $4.000 (monto -12), el deposito chequea un solo item de $10
     *  -> el total daria **-2**, y ese numero sigue derecho a la cuenta corriente y al importe del
     *  medio de pago. Nadie lo mira en el camino.
     *
     *  🔴 Y NO SE CLAMPEA A CERO EN SILENCIO. Un total pisado a 0 sin que nadie lo diga es plata que
     *  desaparece sin rastro: la venta queda cobrada en cero y no hay nada en la fila ni en el log
     *  que explique por que. Se devuelve el total SIN forzar —que es un numero real, el de los
     *  renglones que quedaron— y se deja el warning con los dos numeros para poder reconstruirlo.
     *  Es el mismo criterio que toma `AfipItemCalculator::get_factor_total_forzado()` cuando su
     *  base no da, y el mismo que pide la SPA en `aplicar_forzar_total_monto()`.
     *
     * @param  \Illuminate\Database\Eloquent\Model|object  $sale   Venta.
     * @param  float                                       $total  Total ya calculado, sin el forzado.
     * @return float
     */
    static function aplicar_forzar_total_monto($sale, $total) {

        /** Monto con signo. 0 = la venta no se forzo y no hay nada que hacer. */
        $monto = Self::get_forzar_total_monto($sale);

        if ($monto == 0) {
            return $total;
        }

        /** El total que quedaria al aplicar el monto. */
        $forzado = $total + $monto;

        if ($forzado < 0) {

            Log::warning(
                'SaleHelper: la venta '.(isset($sale->id) ? $sale->id : '?').' tiene forzar_total_monto ('.$monto.
                ') pero sus renglones suman '.$total.', asi que el total forzado daria '.$forzado.
                '. Se descarta el forzado y se deja el total sin forzar: los items cambiaron despues de forzar.'
            );

            return $total;
        }

        return $forzado;
    }

    /**
     * El monto del total forzado de una venta o un presupuesto, normalizado a float.
     *
     * Es el unico lector de `forzar_total_monto` del repo: cualquier otro lugar que necesite el
     * monto pasa por aca, para que la guarda de null y el casteo no se repitan (ni se olviden) en
     * cada llamador. `BudgetHelper` tambien lo usa, por eso recibe un modelo generico y no una
     * `Sale`.
     *
     * NEGATIVO = descuento, POSITIVO = recargo, NULL = no se forzo nada. La semantica completa
     * esta en la migracion `2026_09_17_100000_add_forzar_total_monto_to_sales_and_budgets_tables`.
     *
     * ─────────────────────────────────────────────────────────────────────────────
     *  ⚠️ POR QUE `isset()` Y NO `is_null($model->forzar_total_monto)`
     * ─────────────────────────────────────────────────────────────────────────────
     *
     *  NO es para tolerar una base sin migrar. Esa garantia seria FALSA y conviene decirlo, porque
     *  es lo primero que uno piensa: contra una base sin la columna, el alta de ventas ya revento
     *  mucho antes de llegar aca —`SaleController` manda la clave en el INSERT sin ninguna guarda—,
     *  asi que defender la lectura no salva nada.
     *
     *  La razon real es que este helper recibe modelos que NO SON `Sale` NI `Budget` y que nunca
     *  van a tener la columna, ni aunque todas las migraciones esten corridas:
     *
     *    - `OrderProductionPdf.php:148` le pasa un `OrderProduction` a `BudgetHelper::getTotal()`,
     *      que termina llamando acá. Ese modelo no tiene nada que ver con presupuestos.
     *    - `AfipWsfeHelper.php:664` le pasa un `AfipTicket` a `getTotalSale()` (hoy detras de un
     *      `return null` incondicional, o sea inalcanzable — pero la forma de la llamada existe y
     *      el dia que se destrabe va a entrar por acá).
     *
     *  Sobre esos modelos, `is_null($model->forzar_total_monto)` tira un warning por cada renglon
     *  del comprobante. `isset()` los cubre y de paso cubre el null, con la misma linea.
     *
     * @param  \Illuminate\Database\Eloquent\Model|object  $model  Venta o presupuesto.
     * @return float  0 si no hay forzado.
     */
    static function get_forzar_total_monto($model) {

        // En las consolidaciones nuevas el importe es histórico. Prorratearlo otra vez
        // cambiaría el total y el comprobante fiscal.
        if (is_null($model) || !isset($model->forzar_total_monto) || !empty($model->ajustes_consolidados_en_renglones)) {
            return 0.0;
        }

        return (float) $model->forzar_total_monto;
    }

    /**
     * Normaliza el `forzar_total_monto` que llega en un request antes de persistirlo.
     *
     * Devuelve null (= no hubo forzado) cuando el campo no viene, viene null, viene no numerico o
     * vale cero; y el monto redondeado a dos decimales en cualquier otro caso.
     *
     * 🔴 EL CERO SE GUARDA COMO NULL A PROPOSITO, y no como 0.00. Un cero seria "se forzo el total
     * y dio justo lo mismo", que es indistinguible de no haber forzado nada pero hace que TODOS
     * los lectores tengan que preguntar por las dos cosas: el renglon del comprobante, la caja de
     * totales del PDF y el prorrateo de AFIP pasarian a mostrar y a calcular un ajuste de $0. Con
     * null, la unica pregunta que hay que hacerse en todo el repo es "hay monto o no hay".
     *
     * ⚠️ `is_numeric()` y no un cast pelado: un `(float) 'cuatro mil'` da 0.0 en silencio, y ese
     * cero terminaria guardado como "no se forzo nada" sobre una venta que el vendedor SI forzo.
     * Preferimos que un payload roto no escriba la columna a que escriba un numero inventado.
     *
     * @param  \Illuminate\Http\Request  $request
     * @return float|null
     */
    static function normalized_forzar_total_monto($request) {

        if (!$request->exists('forzar_total_monto')) {
            return null;
        }

        $monto = $request->forzar_total_monto;

        if (is_null($monto) || !is_numeric($monto)) {
            return null;
        }

        $monto = round((float) $monto, 2, PHP_ROUND_HALF_UP);

        if ($monto == 0) {
            return null;
        }

        return $monto;
    }

    static function total_menos_comisiones($sale) {
        $total = $sale->total;
        foreach ($sale->seller_commissions as $seller_commission) {
            $total -= $seller_commission->debe;
        }
        return $total;
    }

    static function getTotalItem($item) {
        $amount = $item->pivot->amount;
        // if (!is_null($item->pivot->returned_amount)) {
        //     $amount -= $item->pivot->returned_amount;
        // }
        // Log::info('getTotalItem:');
        // Log::info('amount: '.$amount);
        // Log::info('price: '.$item->pivot->price);
        $total = $item->pivot->price * $amount;
        // Log::info('total: '.$total);
        if (!is_null($item->pivot->discount)) {
            $total -= $total * ($item->pivot->discount / 100);
        }
        return $total;
    }

    static function getTotalSaleFromArticles($sale, $articles) {
        $total = 0;
        foreach ($articles as $article) {
            if (!is_null($sale->percentage_card)) {
                $total += ($article->pivot->price * Numbers::percentage($sale->percentage_card)) * $article->pivot->amount;
            } else {
                $total += $article->pivot->price * $article->pivot->amount;
            }
        }
        return $total;
    }

    static function getTotalCostSale($sale) {
        $total = 0;
        foreach ($sale->articles as $article) {
            if (!is_null($article->pivot->cost)) {
                $total += $article->pivot->cost * $article->pivot->amount;
            }
        }
        return $total;
    }

    static function isSaleType($sale_type_name, $sale) {
        $sale_type = SaleType::where('user_id', UserHelper::userId())
                                    ->where('name', $sale_type_name)
                                    ->first();
        if (!is_null($sale_type) && $sale->sale_type_id == $sale_type->id) {
            return true;
        } 
        return false;
    }

    static function getPrecioConDescuento($sale) {
        // $discount = DiscountHelper::getTotalDiscountsPercentage($sale->discounts, true);
        $total = Self::getTotalSale($sale);
        foreach ($sale->discounts as $discount) {
            $total -= $total * Numbers::percentage($discount->pivot->percentage); 
        }
        return $total;
        // return Self::getTotalSale($sale) - (Self::getTotalSale($sale) * Numbers::percentage($discount));
    }

    static function getPrecioConDescuentoFromArticles($sale, $articles) {
        $discount = DiscountHelper::getTotalDiscountsPercentage($sale->discounts, true);
        $total = 0;
        foreach ($articles as $article) {
            if (!is_null($sale->percentage_card)) {
                $total += ($article->pivot->price * Numbers::percentage($sale->percentage_card)) * $article->pivot->amount;
            } else {
                $total += $article->pivot->price * $article->pivot->amount;
            }
        }
        return $total - ($total * Numbers::percentage($discount));
    }

    static function getTotalWithDiscountsAndSurchages($sale, $total_articles, $total_combos, $total_services) {
        foreach ($sale->discounts as $discount) {
            // Log::info('total_services: '.$total_services);
            if ($sale->discounts_in_services) {
                // Log::info('restando '.$total_services * Numbers::percentage($discount->pivot->percentage).' a los servicios');
                $total_services -= $total_services * Numbers::percentage($discount->pivot->percentage);
            } else {
                // Log::info('No se resto a los servicios');
            }
            // Log::info('total_services quedo en: '.$total_services);

            // Log::info('------------------------------------');
            // Log::info('total_articles: '.$total_articles);
            $total_articles -= $total_articles * Numbers::percentage($discount->pivot->percentage);
            // Log::info('total_articles quedo en: '.$total_articles);

            // Log::info('------------------------------------');
            // Log::info('total_combos: '.$total_combos);
            $total_combos -= $total_combos * Numbers::percentage($discount->pivot->percentage);
            // Log::info('total_combos quedo en: '.$total_combos);
        }
        foreach ($sale->surchages as $surchage) {
            if ($sale->surchages_in_services) {
                $total_services += $total_services * Numbers::percentage($surchage->pivot->percentage);
            }
            $total_articles += $total_articles * Numbers::percentage($surchage->pivot->percentage);
            $total_combos += $total_combos * Numbers::percentage($surchage->pivot->percentage);
        }
        if (!is_null($sale->order) && !is_null($sale->order->cupon)) {
            if (!is_null($sale->order->cupon->percentage)) {
                $total -= $total * $sale->order->cupon->percentage / 100;
            } else if (!is_null($sale->order->cupon->amount)) {
                $total -= $sale->order->cupon->amount;
            }
        }
        $total = $total_articles + $total_combos + $total_services;
        Log::info('------------------------------------');
        Log::info('retornando '.$total);

        return $total;
    }

    static function getTotalMenosDescuentos($sale, $total) {
        // Con la opcion prendida el $total que llega ya es la suma de precios CON el descuento adentro: restarlo seria cobrarlo dos veces (mision descuentos-aplicar-al-precio-del-articulo, 8/10/2026).
        if ($sale->aplicar_descuentos_directo_a_items) {
            return $total;
        }

        foreach ($sale->discounts as $discount) {
            $total -= $total * Numbers::percentage($discount->pivot->percentage);
        }
        return $total;
    }

    /**
     * La fecha en que se agregó cada renglón "normal" (sin varios precios) en una edición.
     *
     * 🔴 La clave es artículo + VARIANTE (misión variantes-mismo-articulo-en-vender, 8/10/2026):
     * con el id solo, agregar la Remera L a una venta que ya tenía la Remera M contaba como "ya
     * existía" y la L quedaba sin fecha. La clave la arma `clave_de_renglon()`, la misma que lee
     * `attachArticles()`.
     *
     * @param  array  $request_items
     * @param  mixed  $previus_articles  Renglones previos (con pivot).
     * @return array  clave => fecha_agregado a guardar.
     */
    static function get_fecha_agregado_map_for_normal_articles($request_items, $previus_articles)
    {
        $now = Carbon::now();

        // Mapa: clave => fecha_agregado previa (para preservarla si ya existía)
        $previus_fecha_agregado_by_clave = [];
        $previus_claves = [];

        foreach ($previus_articles as $article) {
            $clave = Self::clave_de_renglon($article->id, $article->pivot->article_variant_id);
            $previus_claves[$clave] = true;

            // preserva si ya tenía fecha (por un update anterior); si no, queda null. Con varias
            // filas de la misma clave, la primera que tenga fecha.
            if (!isset($previus_fecha_agregado_by_clave[$clave])) {
                $previus_fecha_agregado_by_clave[$clave] = $article->pivot->fecha_agregado ?? null;
            }
        }

        // claves "normales" que vienen en el request (sin varios_precios)
        $new_normal_claves = [];
        foreach ($request_items as $item) {
            if (!isset($item['is_article'])) {
                continue;
            }
            // Con el mismo criterio que attachArticles(): un varios_precios VACIO es un renglon normal.
            if (Self::tiene_varios_precios($item)) {
                // NO nos interesa para fecha_agregado
                continue;
            }
            $new_normal_claves[Self::clave_de_renglon($item['id'], Self::getArticleVariantId($item))] = true;
        }

        // Armar map final: clave => fecha_agregado a guardar
        $result = [];

        foreach (array_keys($new_normal_claves) as $clave) {

            $existed_before = isset($previus_claves[$clave]);

            if (!$existed_before) {
                // NUEVO renglón normal agregado en este update
                $result[$clave] = $now;
            } else {
                // Ya existía: preservar (probablemente null si era de creación)
                $result[$clave] = $previus_fecha_agregado_by_clave[$clave] ?? null;
            }
        }

        return $result;
    }

    /**
     * La clave de un renglón de venta: id del artículo + variante normalizada (null, 0 y '' son "sin
     * variante", el criterio de `ArticleHelper::misma_variante()`).
     *
     * @param  int|string  $article_id
     * @param  mixed       $article_variant_id
     * @return string
     */
    static function clave_de_renglon($article_id, $article_variant_id)
    {
        $variante = ArticleHelper::misma_variante($article_variant_id, null) ? '' : (int) $article_variant_id;

        return (int) $article_id.'-'.$variante;
    }

    /**
     * Las filas de `article_sale` de un artículo + variante en una venta, en orden de id. Variante
     * null, 0 o '' = las filas SIN variante (null o 0). Para los caminos que escriben UN renglón de
     * una venta guardada por variante (actualizar precios, unidades entregadas): la relación
     * `$sale->articles()` no expone el id del pivot y `updateExistingPivot()` escribe todas las
     * filas del artículo, también las de sus otras variantes.
     *
     * @param  int    $sale_id
     * @param  int    $article_id
     * @param  mixed  $article_variant_id
     * @return array  Filas (objetos) de article_sale.
     */
    static function filas_del_renglon($sale_id, $article_id, $article_variant_id)
    {
        $query = DB::table('article_sale')
                    ->where('sale_id', $sale_id)
                    ->where('article_id', $article_id)
                    ->orderBy('id', 'ASC');

        if (ArticleHelper::misma_variante($article_variant_id, null)) {
            $query->where(function ($q) {
                $q->whereNull('article_variant_id')->orWhere('article_variant_id', 0);
            });
        } else {
            $query->where('article_variant_id', (int) $article_variant_id);
        }

        return $query->get()->all();
    }

    // static function build_article_sale_key_from_item($item)
    // {
    //     $article_id = (int) $item['id'];

    //     $article_variant_id = $item['article_variant_id'] ?? null;
    //     $price_type_personalizado_id = $item['price_type_personalizado_id'] ?? null;

    //     $price = $item['price_vender'] ?? null;

    //     return implode('|', [
    //         (string)$article_id,
    //         (string)($article_variant_id ?? ''),
    //         // (string)($price_type_personalizado_id ?? ''),
    //         // (string)($price ?? ''),
    //     ]);
    // }

    // static function get_fecha_agregado_for_item($item, $fecha_agregado_map)
    // {
    //     $key = Self::build_article_sale_key_from_item($item);
    //     return $fecha_agregado_map[$key] ?? null;
    // }

    /**
     * Marca una venta como terminada de forma idempotente (ticket #216). Con la fila bloqueada
     * (`lockForUpdate`) dentro de una transacción: si ya estaba terminada NO pisa `terminada_at` ni
     * vuelve a correr las comisiones (antes Truvari creaba una `SellerCommission` por cada llamada).
     * Sólo busca ventas del comercio: una venta de otro comercio se trata como inexistente.
     * No toca stock, caja, cuenta corriente ni estados de pedido.
     *
     * @param  int  $sale_id       Id de la venta.
     * @param  int  $user_id       Dueño del comercio (userId()).
     * @param  int  $auth_user_id  Usuario autenticado (userId(false)), para las comisiones.
     * @return array  ['resultado' => 'no_existe'|'ya_terminada'|'terminada', 'num' => número de la venta|null]
     */
    public static function marcar_como_terminada($sale_id, $user_id, $auth_user_id) {
        return DB::transaction(function () use ($sale_id, $user_id, $auth_user_id) {

            // Venta bloqueada, acotada al comercio (no existe o es ajena => null).
            $sale = Sale::where('user_id', $user_id)->lockForUpdate()->find($sale_id);

            if (is_null($sale)) {
                return ['resultado' => 'no_existe', 'num' => null];
            }

            if ((int) $sale->terminada === 1) {
                return ['resultado' => 'ya_terminada', 'num' => $sale->num];
            }

            $sale->terminada = 1;
            $sale->terminada_at = Carbon::now();
            $sale->save();

            // Las comisiones por venta terminada corren una sola vez, al terminarla.
            new VentaTerminadaComisionesHelper($sale, $auth_user_id);

            return ['resultado' => 'terminada', 'num' => $sale->num];
        });
    }

}
