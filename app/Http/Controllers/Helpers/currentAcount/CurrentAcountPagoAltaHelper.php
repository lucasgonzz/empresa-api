<?php

namespace App\Http\Controllers\Helpers\currentAcount;

use App\Http\Controllers\Helpers\CurrentAcountHelper;
use App\Http\Controllers\Helpers\CurrentAcountPagoHelper;
use App\Http\Controllers\Helpers\business_units\CuentaPorUnidadHelper;
use App\Http\Controllers\Helpers\UserHelper;
use App\Models\CurrentAcount;
use Illuminate\Support\Facades\Log;

/**
 * Alta de un pago de cuenta corriente (cobro a un cliente o pago a un proveedor), extraída de
 * CurrentAcountController::pago() en la misión asistente-ia-acciones (15/9/2026).
 *
 * Existe porque ahora hay DOS caminos que registran pagos: la pantalla (`POST api/current-acount/pago`)
 * y el asistente de IA, que ejecuta el pago cuando la persona confirma la tarjeta. Si el asistente
 * armara un `Request` falso contra el controller caería en la clase "el store() que lee un
 * subconjunto del request y el llamador que le manda el resto" (APRENDER_NO_PARCHEAR.md, 5/9/2026):
 * con un array de claves explícitas (CLAVES), lo que el alta lee está a la vista y cada llamador arma
 * exactamente eso. Un solo camino para la plata.
 *
 * 🔴 ES UNA MUDANZA, NO UN ARREGLO. El cuerpo de registrar() es el de pago() desde el
 * `CurrentAcount::create` hasta `pagar_cuota`, en el MISMO orden y con las MISMAS escrituras. No hace
 * lo que el controller hace alrededor, y cada cosa tiene su porqué:
 *   - Desde el arreglo de Ananda (23/10/2026), valida y bloquea las cajas con apertura vigente
 *     antes del alta, además del prechequeo que pueda hacer cada llamador.
 *   - No abre transacción: cada llamador decide. El asistente llama a registrar() adentro de la
 *     suya, y desde la misión cheques-endoso-y-bancos (21/9/2026) la pantalla y el botón Endosar
 *     del módulo de cheques también (cerró el hallazgo 5 del informe del 21/8/2026: un endoso que
 *     corta adentro de attachPaymentMethods() no puede dejar el pago huérfano).
 *   - No manda la notificación: eso es del HTTP de la pantalla, y adentro de la transacción del
 *     asistente un aviso que falla voltearía un pago que ya quedó bien.
 */
class CurrentAcountPagoAltaHelper {

    /**
     * Las 13 claves que pago() le leía al request (las 12 de siempre más `to_pay_ids`, misión
     * pago-cc-multiples-movimientos, 22/10/2026). Toda clave que no vino vale null, igual que
     * `$request->clave`.
     *
     * @var array<int,string>
     */
    const CLAVES = [
        'credit_account_id',
        'model_name',
        'model_id',
        'current_acount_payment_methods',
        'haber',
        'description',
        'numero_orden_de_compra',
        'is_provisorio',
        'current_date',
        'created_at',
        'to_pay',
        'to_pay_ids',
        'payment_plan_cuota',
        /*
         * Cuentas por unidad (mision cuentas-por-unidad, c3): unidad de negocio del cobro. Null (lo que valen la pantalla
         * sin la extension, el asistente y el endoso) = el pago de siempre, sin ninguna consulta ni columna nueva.
         */
        'business_unit_id',
        /*
         * Pago de un tercero (misión pago-terceros-cc): id del cliente que hizo el pago. Null (pantalla sin la casilla,
         * endoso de cheques y asistente) = el pago de siempre.
         */
        'third_party_client_id',
    ];

    /**
     * Registra el pago, adjunta sus métodos de pago (con sus movimientos de caja), recalcula el
     * saldo, imputa contra los débitos pendientes y, si vino de una cuota, la marca.
     *
     * @param  array  $datos  Las claves de CLAVES. `current_acount_payment_methods` con la forma que
     *                        produce MultiPaymentMethods en la SPA.
     * @return \App\Models\CurrentAcount  El pago recién creado, con los atributos que quedaron
     *                                    guardados (es lo que la pantalla devuelve bajo `current_acount`).
     */
    static function registrar(array $datos) {

        /*
         * 🔴 Los helpers viejos que reciben el pedido (CurrentAcountHelper::getCreatedAt(),
         * CurrentAcountCuotaHelper::get_to_pay_id() y pagar_cuota()) lo leen como objeto
         * (`$request->current_date`, `isset($request->payment_plan_cuota)`). Por eso se les pasa un
         * objeto con las 13 claves SIEMPRE presentes: con una clave ausente, un `->clave` suelto
         * sería un "Undefined property" donde antes el Request devolvía null.
         */
        $pedido = self::pedido($datos);

        /*
         * 🔴 Candado de la cuenta corriente, como primera sentencia (misión
         * cuenta-corriente-carrera-y-velocidad, 23/9/2026). Va ACÁ y no en cada llamador porque por
         * acá pasan los tres caminos que registran pagos (la pantalla, el endoso del módulo de
         * cheques y el asistente de IA), y los tres llaman adentro de su propia transacción: puesto
         * en el alta, el candado cubre la familia por construcción. `pedido()` no lee la base, así
         * que ésta es la primera lectura del alta. Ver CuentaCorrienteLock.
         */
        CuentaCorrienteLock::bloquear($pedido->model_name, $pedido->model_id);

        /*
         * Cuentas por unidad (c3): SOLO si el pedido trae una unidad se valida (es del dueño y el dueño tiene la extension) y
         * que los movimientos elegidos sean de esa misma unidad. Sin unidad no se ejecuta ni una consulta nueva.
         */
        $unidad_del_pago = null;

        if (!is_null($pedido->business_unit_id) && $pedido->business_unit_id !== '') {

            $dueno_id = UserHelper::userId();

            $unidad_del_pago = CuentaPorUnidadHelper::validar_unidad_del_pedido($dueno_id, $pedido->business_unit_id);

            $dirigidos = [];

            if (is_array($pedido->to_pay) && isset($pedido->to_pay['id'])) {
                $dirigidos[] = (int) $pedido->to_pay['id'];
            }

            $lista = self::to_pay_ids_normalizados($pedido->to_pay_ids);

            if (!is_null($lista)) {
                $dirigidos = array_merge($dirigidos, $lista);
            }

            if (count($dirigidos)) {
                CuentaPorUnidadHelper::validar_movimientos_dirigidos($dueno_id, $unidad_del_pago, $dirigidos);
            }
        }

        /*
         * Ningún pago nace con Haber negativo, venga de donde venga. La pantalla ya rechaza la fila negativa con su
         * mensaje (CurrentAcountPagoMonedaHelper::validar_y_normalizar); el endoso de cheques y el asistente de IA
         * arman sus filas solos y llegaban hasta acá sin chequeo. Va antes de tocar cajas y de crear el pago.
         *
         * 🔴 No alcanza con mirar get_haber(): valor_de_la_fila_en_la_cuenta() vale 0 para una fila con monto <= 0,
         * así que una fila de -10 daba un pago con haber 0 pero con el saldo restando `$pedido->haber` (-10) y un
         * movimiento de caja de -10. Por eso se mira cada fila, el `haber` del pedido y el total.
         */
        $negativo = self::monto_negativo_del_pedido($pedido);
        if (!is_null($negativo)) {
            throw \Illuminate\Validation\ValidationException::withMessages(['cuenta_corriente' => 'El total del pago no puede ser negativo (llegó '.$negativo.'). Revisá los montos de las formas de pago; no se registró el pago.']);
        }

        /*
         * Pago de un tercero (misión pago-terceros-cc): se valida acá, antes de crear nada. Devuelve null sin tercero
         * y rechaza con 422 un tercero inválido (no es cliente, es el mismo titular, ajeno o borrado).
         */
        $tercero = ThirdPartyPaymentHelper::resolve_third_party_client(
            $pedido->model_name,
            $pedido->model_id,
            $pedido->third_party_client_id,
            UserHelper::userId()
        );

        \App\Http\Controllers\Helpers\caja\MovimientoCajaHelper::validar_cajas_para_operacion(
            \App\Http\Controllers\Helpers\caja\MovimientoCajaHelper::cajas_del_payload($pedido->current_acount_payment_methods)
        );

        /*
         * La unidad se agrega al create SOLO cuando hay: sin unidad el INSERT es idéntico al de siempre (y no se cae con
         * "Unknown column" en una base donde la migración todavía no corrió).
         */
        $datos_de_unidad = is_null($unidad_del_pago) ? [] : ['business_unit_id' => (int) $unidad_del_pago->id];

        $pago = CurrentAcount::create(array_merge($datos_de_unidad, [
            'haber'                             => self::get_haber($pedido),
            'description'                       => $pedido->description,
            'numero_orden_de_compra'            => $pedido->numero_orden_de_compra,
            'credit_account_id'                 => $pedido->credit_account_id,
            'is_provisorio'                     => $pedido->is_provisorio,
            'status'                            => 'pago_from_client',
            'user_id'                           => UserHelper::userId(),
            'num_receipt'                       => CurrentAcountHelper::getNumReceipt(),
            /*
             * to_pay explícito del pedido, o —si el pago viene de una cuota de un plan de
             * pago— el débito de la venta del plan (tanda correctivos 2408, ítem 13: regla
             * de Lucas, el pago de una cuota se imputa a la venta del plan y no al
             * comprobante más viejo). Ver CurrentAcountCuotaHelper::get_to_pay_id().
             */
            'to_pay_id'                         => CurrentAcountCuotaHelper::get_to_pay_id($pedido),
            'client_id'                         => $pedido->model_name == 'client' ? $pedido->model_id : null,
            'provider_id'                       => $pedido->model_name == 'provider' ? $pedido->model_id : null,
            'created_at'                        => CurrentAcountHelper::getCreatedAt($pedido),
            'employee_id'                       => UserHelper::userId(false),
        ]));

        $pago->detalle = 'Pago N°'.$pago->num_receipt;

        /*
         * Pago a VARIOS movimientos (misión pago-cc-multiples-movimientos, 22/10/2026): la lista
         * se persiste porque la imputación se REHACE leyendo el pago (check_saldos_y_pagos,
         * "Chequear saldos", un pago con fecha pasada) y sin ella el primer recálculo lo
         * convertiría en FIFO. Con menos de 2 ids distintos queda null y el pago es el de
         * siempre, dirigido por `to_pay_id`.
         *
         * 🔴 Se escribe DESPUÉS del create y solo cuando hay lista, no como una clave más del
         * create: así el cobro de todos los días (y el endoso de cheques y el asistente de IA, que
         * pasan por acá) nunca toca la columna nueva, y no se caen con "Unknown column" si el
         * código llega a una base donde la migración todavía no corrió.
         *
         * `to_pay_id` sigue guardando el `to_pay` explícito o, si no vino, el primero de la lista,
         * para los consumidores que solo lo conocen a él (liberar_pago_con_to_pay_id, los comandos
         * de chequeo). La imputación con lista no lo usa: manda la lista.
         */
        $to_pay_ids = self::to_pay_ids_normalizados($pedido->to_pay_ids);

        if (!is_null($to_pay_ids)) {

            $pago->to_pay_ids = $to_pay_ids;

            if (is_null($pago->to_pay_id)) {

                $pago->to_pay_id = $to_pay_ids[0];
            }
        }

        /*
         * Pago de un tercero: se escribe DESPUÉS del create y sólo cuando hay tercero (mismo patrón que `to_pay_ids`),
         * así el INSERT del cobro de todos los días no cambia. No toca saldo, imputación ni caja.
         */
        if (!is_null($tercero)) {

            $pago->third_party_client_id = $tercero->id;
        }

        $pago->save();

        CurrentAcountPagoHelper::attachPaymentMethods($pago, $pedido->current_acount_payment_methods, $pedido->model_name);

        if (!$pago->is_provisorio) {

            /*
             * Calcular el saldo que genera este pago y persistirlo: se resta el haber al saldo
             * previo de la cuenta corriente.
             *
             * ⚠️ Rareza heredada y conservada a propósito: el `create` de arriba guarda como haber
             * la SUMA de las filas de métodos de pago (get_haber()), pero el saldo resta
             * `$pedido->haber`. La pantalla manda los dos iguales (el total del modal sale de la
             * misma suma) y el asistente también; corregirlo acá sería cambiar el comportamiento de
             * la pantalla adentro de una mudanza.
             */
            $saldo = CurrentAcountHelper::getSaldo($pedido->credit_account_id, $pago) - (float)$pedido->haber;
            $pago->saldo = $saldo;
            $pago->save();
            // Sincroniza saldo de la cuenta corriente y saldo por moneda en el model asociado.
            CurrentAcountHelper::update_credit_account_saldo($pedido->credit_account_id);

            /*
             * 🔴 LAS DOS RAMAS SALDAN EL MISMO DÉBITO, ASÍ QUE LAS DOS TIENEN QUE DEJAR TODO
             *    LO QUE DEPENDE DE QUE UN DÉBITO QUEDE SALDADO.
             *
             * `current_date` NO es una bandera de negocio: es una optimización. Con fecha pasada
             * hay que recalcular la cuenta entera porque el pago se mete en el medio del orden
             * cronológico; con la fecha de hoy alcanza con imputar el pago nuevo contra los
             * débitos pendientes. El hecho económico es el mismo.
             *
             * Y el default de la SPA es `current_date = 1`, o sea que la rama de abajo es EL
             * COBRO DE TODOS LOS DÍAS, no el caso raro. Cualquier efecto que se enganche a "el
             * débito quedó pagado" y viva solo del lado del recálculo completo va a andar en la
             * excepción y fallar en la regla — es exactamente lo que pasó con los puntos para
             * clientes hasta el 22/8/2026.
             *
             * Por eso acá NO hay ninguna llamada al módulo de puntos, ni la tiene que haber:
             * el enganche está al final de `CurrentAcountPagoHelper::init()`, que es el único
             * método por el que pasan las DOS ramas (check_saldos_y_pagos() también termina
             * llamándolo, una vez por pago). Si mañana aparece otro efecto de ese tipo, el lugar
             * es ése y no una copia en cada rama de este if.
             */
            if (!$pedido->current_date) {
                // Pago con fecha pasada: el recálculo completo ya se encarga
                // de recalcular saldos e imputar todos los pagos (incluyendo este)
                Log::info('Chequeando cuenta corriente entera');
                CurrentAcountHelper::check_saldos_y_pagos($pedido->credit_account_id);
            } else {
                // Pago con fecha actual: solo imputar el nuevo pago a los débitos pendientes
                // No hace falta recalcular toda la cuenta corriente
                Log::info('NO se chequeo cuenta corriente entera');
                $pago_helper = new CurrentAcountPagoHelper($pedido->credit_account_id, $pedido->model_name, $pedido->model_id, $pago);
                $pago_helper->init();

                /*
                 * 🔴 Y la cadena de saldos se recalcula ENTERA también en el cobro de todos los días
                 * (misión cuenta-corriente-carrera-y-velocidad, 23/9/2026). "Fecha de hoy" no quiere
                 * decir "último movimiento": una venta con fecha editable puede estar más adelante, y
                 * el saldo de todo lo que viniera después del pago quedaba sin el pago. Con el índice
                 * de la cuenta cuesta una consulta más las filas que cambian. La re-imputación
                 * completa (checkPagos) sigue siendo solo de la rama de fecha pasada.
                 */
                CurrentAcountHelper::checkSaldos($pedido->credit_account_id);
            }


            CurrentAcountCuotaHelper::pagar_cuota($pago, $pedido);
        }

        // Cuentas por unidad (c3): un cobro con unidad que quedo con sobrante prende el flag que hace re-imputar a las ventas nuevas.
        if (!is_null($unidad_del_pago)) {
            CuentaPorUnidadHelper::marcar_cobro_con_unidad($pedido->credit_account_id);
        }

        /*
         * Pago de un tercero: la respuesta siempre trae la clave `third_party_client_id` (null si no hay tercero). Se fija
         * en memoria y se sincroniza como "original" para que ningún save posterior intente escribir la columna.
         */
        if (!array_key_exists('third_party_client_id', $pago->getAttributes())) {

            $pago->setAttribute('third_party_client_id', null);
            $pago->syncOriginalAttribute('third_party_client_id');
        }

        return $pago;
    }

    /**
     * Total del pago: la suma de las filas de métodos de pago, EN LA MONEDA DE LA CUENTA que se
     * paga. Mudado desde CurrentAcountController::get_haber() y corregido en la misión
     * corregir-ventas-en-dolares (30/9/2026).
     *
     * Antes tomaba el `amount_cotizado` de cualquier fila que lo trajera con valor, sin mirar en
     * qué moneda estaba la fila: un cotizado residual en una fila de la moneda de la cuenta
     * duplicaba el total, y una fila cruzada que llegaba sin cotizado valía su monto nominal (120000
     * pesos contaban como 120000 dólares). Ahora cada fila vale lo que dice
     * CurrentAcountPagoMonedaHelper::valor_de_la_fila_en_la_cuenta(): su `amount` si está en la
     * moneda de la cuenta, y su cotizado (calculado con la cotización si falta) si vino en otra.
     *
     * 🔴 Es defensivo a propósito y no rechaza nada. La pantalla ya pasó por
     * CurrentAcountPagoMonedaHelper::validar_y_normalizar() y sus filas llegan coherentes, pero el
     * asistente de IA y el endoso de cheques llaman a registrar() directo, sin pasar por el
     * controlador: para ésos, get_haber() es la única barrera entre una fila mal armada y un haber
     * inflado.
     *
     * Con una cuenta que no existe (un llamador viejo sin `credit_account_id`) queda el criterio de
     * siempre: el cotizado si vino con valor y si no el monto.
     *
     * @param  object  $pedido  Objeto armado por pedido().
     * @return float|int
     */
    static function get_haber($pedido) {

        /** Moneda de la cuenta que se paga (null si la cuenta no existe). Una sola lectura por pago. */
        $moneda_de_la_cuenta = CurrentAcountPagoMonedaHelper::moneda_de_la_cuenta($pedido->credit_account_id);

        $total = 0;
        foreach ($pedido->current_acount_payment_methods as $payment_method) {

            $total += CurrentAcountPagoMonedaHelper::valor_de_la_fila_en_la_cuenta($payment_method, $moneda_de_la_cuenta);
        }
        return $total;
    }

    /**
     * La lista de débitos dirigidos de un pago a varios movimientos, normalizada: enteros positivos,
     * sin repetidos y en el orden en que vinieron. Con menos de 2 ids distintos devuelve null: un
     * solo movimiento es el `to_pay` de siempre y la lista no se usa ni se guarda.
     *
     * 🔴 Es la ÚNICA definición de "este pago es a varios movimientos": la validación de la cuenta,
     * el alta, la imputación y el borrado la llaman, así que ninguno puede tomar una lista que otro
     * descarta.
     *
     * @param  mixed  $ids  Lo que vino en `to_pay_ids` (array, o cualquier otra cosa si el cliente se equivocó).
     * @return array<int,int>|null
     */
    static function to_pay_ids_normalizados($ids) {

        if (!is_array($ids)) {

            return null;
        }

        $normalizados = [];

        foreach ($ids as $id) {

            if (is_numeric($id) && (int) $id > 0 && !in_array((int) $id, $normalizados, true)) {

                $normalizados[] = (int) $id;
            }
        }

        return count($normalizados) >= 2 ? $normalizados : null;
    }

    /**
     * Primer importe negativo que trae el pedido de pago (una fila de forma de pago, su `haber` o el total
     * calculado), o null si ninguno lo es. Una fila sin monto numérico no cuenta: eso lo decide quien arma el pedido.
     *
     * @param  object  $pedido  El pedido normalizado por pedido().
     * @return float|null
     */
    private static function monto_negativo_del_pedido($pedido) {

        foreach ($pedido->current_acount_payment_methods as $fila) {

            if (isset($fila['amount']) && is_numeric($fila['amount']) && (float) $fila['amount'] < 0) {

                return (float) $fila['amount'];
            }
        }

        if (is_numeric($pedido->haber) && (float) $pedido->haber < 0) {

            return (float) $pedido->haber;
        }

        $total = self::get_haber($pedido);

        return $total < 0 ? (float) $total : null;
    }

    /**
     * Objeto con las 13 claves siempre presentes (null las que no vinieron), que es la forma en que
     * los helpers viejos leen el pedido.
     *
     * @param  array  $datos
     * @return \stdClass
     */
    static function pedido(array $datos) {

        $pedido = new \stdClass();

        foreach (self::CLAVES as $clave) {

            $pedido->{$clave} = array_key_exists($clave, $datos) ? $datos[$clave] : null;
        }

        return $pedido;
    }
}
