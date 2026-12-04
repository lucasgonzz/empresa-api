<?php

namespace App\Http\Controllers\Helpers;

use App\Http\Controllers\CommonLaravel\Helpers\GeneralHelper;
use App\Http\Controllers\CommonLaravel\Helpers\Numbers;
use App\Http\Controllers\Helpers\ChequeHelper;
use App\Http\Controllers\Helpers\SellerCommissionHelper;
use App\Http\Controllers\Helpers\UserHelper;
use App\Http\Controllers\Helpers\currentAcount\CurrentAcountCajaHelper;
use App\Http\Controllers\Helpers\currentAcount\CurrentAcountPagoAltaHelper;
use App\Http\Controllers\Helpers\puntos\PuntosAcumulacionHelper;
use App\Models\Check;
use App\Models\CreditAccount;
use App\Models\CurrentAcount;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class CurrentAcountPagoHelper {

    public $model_name;
    public $model_id;
    public $pago;
    public $fondos;
    public $fondos_iniciales;
    public $sin_pagar;
    public $sin_pagar_index;

    /** Instancia de CreditAccount asociada a este procesamiento */
    public $credit_account;

    /** Monto pendiente del débito actual (debe - pagandose) */
    public $debe;

    /**
     * Colección de débitos pendientes cargada en memoria al inicio.
     * Se consume con shift() para evitar un query por iteración en setSinPagar().
     *
     * @var \Illuminate\Support\Collection
     */
    public $debitos_pendientes;

    /**
     * true cuando el pago está dirigido a VARIOS movimientos (`to_pay_ids` con 2 o más ids
     * distintos; misión pago-cc-multiples-movimientos, 22/10/2026). En ese caso los dirigidos
     * pendientes ya están al frente de `debitos_pendientes` y `setSinPagar()` no usa `to_pay_id`.
     *
     * @var bool
     */
    public $dirigido_a_varios = false;

    public $tiene_creditos_historicos = false;

    /**
     * Constructor del helper de imputación de pagos.
     *
     * @param int $credit_account_id  ID de la cuenta corriente
     * @param string $model_name      Tipo de modelo: 'client' o 'provider'
     * @param int $model_id           ID del cliente o proveedor
     * @param CurrentAcount $pago     Movimiento de tipo haber (pago) recién creado
     * @param CreditAccount|null $credit_account  Instancia ya cargada para evitar query extra
     */
    function __construct($credit_account_id, $model_name, $model_id, $pago, $credit_account = null) {
        Log::info('-------------');
        Log::info('procesando '.$pago->detalle);
        $this->model_name = $model_name;
        $this->model_id = $model_id;

        // Reusar la instancia ya cargada si se pasó como parámetro (evita query extra en checkPagos)
        $this->credit_account = $credit_account ?? CreditAccount::find($credit_account_id);

        $this->pago = $pago;
        $this->fondos = $pago->haber;
        $this->sin_pagar = null;
        $this->sin_pagar_index = 0;

        // Cargar todos los débitos pendientes de una sola vez en memoria
        // para evitar hacer 1 query por cada débito procesado en setSinPagar()
        //
        // Misión cuenta-corriente-carrera-y-velocidad (23/9/2026): adentro de una transacción se leen
        // CON CANDADO, porque de esta lista sale a qué débitos se imputa el pago: una lectura común ve
        // la foto de la transacción y podía imputar contra débitos que otro request ya había cambiado.
        // Y se desempata por id, el mismo orden de la cadena de saldos.
        $debitos_pendientes = CurrentAcount::where('credit_account_id', $this->credit_account->id)
                                                 ->where(function ($query) {
                                                     $query->whereIn('status', ['sin_pagar', 'pagandose'])->orWhere('debe', '<', 0);
                                                 })
                                                 ->orderBy('created_at', 'ASC')
                                                 ->orderBy('id', 'ASC');

        if (DB::transactionLevel() > 0) {
            $debitos_pendientes->lockForUpdate();
        }

        $this->debitos_pendientes = $debitos_pendientes->get();
        $this->tiene_creditos_historicos = $this->debitos_pendientes->contains(function ($movimiento) {
            return (float) $movimiento->debe < 0;
        });

        /*
         * Pago a varios movimientos: los débitos elegidos que SIGAN pendientes se ponen al frente de
         * la cola (del más viejo al más nuevo, que es el orden en que ya vienen) y el resto queda
         * detrás en FIFO, así que lo que sobra de saldarlos cae en las demás deudas como con un solo
         * `to_pay`. Un id elegido que no está pendiente (ya pagado, borrado, de otra cuenta) no está
         * en esta lista y simplemente se ignora. Sin lista (o con menos de 2 ids) no se toca nada: es
         * el camino de siempre, dirigido por `to_pay_id`.
         *
         * 🔴 Va ACÁ, en el constructor, porque es el único punto por el que pasa tanto el alta del
         * pago como la re-imputación de la cuenta entera (check_saldos_y_pagos arma un helper por
         * pago leyendo el pago de la base): si la lista se leyera solo en el alta, el primer
         * recálculo la perdería.
         */
        $ids_dirigidos = CurrentAcountPagoAltaHelper::to_pay_ids_normalizados($pago->to_pay_ids);

        if (!is_null($ids_dirigidos)) {

            $this->dirigido_a_varios = true;

            $dirigidos = $this->debitos_pendientes
                                ->filter(function ($d) use ($ids_dirigidos) { return in_array((int) $d->id, $ids_dirigidos, true); })
                                ->values();

            $resto = $this->debitos_pendientes
                                ->reject(function ($d) use ($ids_dirigidos) { return in_array((int) $d->id, $ids_dirigidos, true); })
                                ->values();

            $this->debitos_pendientes = $dirigidos->concat($resto)->values();

            Log::info('con to_pay_ids '.implode(',', $ids_dirigidos));
        }

        /*
         * Cuentas por unidad (mision cuentas-por-unidad, c3): un pago CON unidad solo salda las deudas de esa unidad (el mismo
         * orden; lo que sobra queda a favor de la unidad). El pago o la NC sin unidad (todo cliente sin la extension) no
         * entra acá: la cola queda como siempre y no se consulta nada. Va ACÁ, en el constructor, porque es el único punto
         * por el que pasan el alta y la re-imputación (check_saldos_y_pagos arma un helper por pago leyendo el pago de la base).
         */
        // Con la extensión apagada la unidad grabada deja de valer: la imputación vuelve a ser FIFO para todos los cobros (y "Chequear
        // saldos" re-imputa así). La compuerta (cache, sin SQL) sólo se consulta cuando el cobro trae unidad.
        if (!is_null($pago->business_unit_id) && \App\Http\Controllers\Helpers\business_units\MultiempresaGate::owner_enabled($this->credit_account->user_id)) {

            $unidades = \App\Http\Controllers\Helpers\business_units\CuentaPorUnidadHelper::unidades_de_movimientos(
                $this->credit_account->user_id,
                $this->debitos_pendientes->pluck('id')->all()
            );

            $this->debitos_pendientes = $this->debitos_pendientes
                ->filter(function ($d) use ($unidades, $pago) {
                    return isset($unidades[(int) $d->id]) && (int) $unidades[(int) $d->id] === (int) $pago->business_unit_id;
                })
                ->values();
        }

        $this->setSinPagar();
    }

    /**
     * Determina el próximo débito a procesar.
     * Si el pago tiene to_pay_id y es la primera llamada, usa ese débito específico.
     * Si el pago es a varios movimientos (`dirigido_a_varios`) los dirigidos ya están al frente de la
     * cola y se consume como FIFO.
     * En los demás casos consume el primer débito pendiente de la colección en memoria.
     */
    function setSinPagar() {

        $this->sin_pagar_index++;

        if (!$this->dirigido_a_varios && !is_null($this->pago->to_pay_id) && is_null($this->sin_pagar)) {

            // Buscar el débito dirigido dentro de la colección en memoria
            $found = $this->debitos_pendientes->firstWhere('id', $this->pago->to_pay_id);

            if ($found) {
                // Removerlo de la colección para no procesarlo de nuevo en las iteraciones siguientes
                $this->debitos_pendientes = $this->debitos_pendientes
                                                ->reject(function ($d) { return $d->id == $this->pago->to_pay_id; })
                                                ->values();
                $this->sin_pagar = $found;
            } else {
                // No estaba en los pendientes (puede ser un débito ya pagado o de otro estado)
                $dirigido = CurrentAcount::find($this->pago->to_pay_id);

                /*
                 * 🔴 Solo se acepta un débito de ESTA cuenta (misión corregir-ventas-en-dolares,
                 * 30/9/2026). Los pendientes de arriba ya son de la cuenta del pago, pero este
                 * `find()` no miraba la cuenta: un `to_pay` que apuntaba a un débito de la cuenta
                 * en OTRA moneda lo cargaba igual y el pago le imputaba un monto que no está en su
                 * moneda (50000 pesos dejaban en "pagandose" un débito en dólares mientras el saldo
                 * de esa cuenta no se movía). Pesos no saldan dólares sin cotizar.
                 *
                 * Un `to_pay` que no sirve (de otra cuenta, o un débito que ya no existe) se IGNORA y
                 * el pago sigue en orden (FIFO) sobre la cuenta que se está pagando: es lo que pasa
                 * con un pago sin `to_pay`, y deja el dinero imputado en vez de suelto.
                 * `CurrentAcountPagoMonedaHelper` ya rebota con 422 el caso del `to_pay` ajeno que
                 * llega por la pantalla; esto cubre los pagos que no pasan por el controlador y la
                 * re-imputación de cuentas viejas que tienen el `to_pay_id` ajeno guardado.
                 */
                if (!is_null($dirigido) && (int) $dirigido->credit_account_id == (int) $this->credit_account->id) {

                    $this->sin_pagar = $dirigido;

                } else {

                    $this->sin_pagar = $this->debitos_pendientes->shift();
                }
            }

            Log::info('con to_pay_id '.$this->pago->to_pay_id);
        } else {

            // Tomar el siguiente débito pendiente de la colección en memoria (FIFO)
            $this->sin_pagar = $this->debitos_pendientes->shift();

        }

        if (!is_null($this->sin_pagar)) {
            Log::info('se puso '.$this->sin_pagar->detalle.' para sin pagar');
        }

    }

    function init() {
        // Un crédito histórico puede quedar después de agotar el efectivo en FIFO. Reconciliar
        // todas las fuentes evita perderlo tanto en el alta actual como al repetir el cálculo.
        if ($this->tiene_creditos_historicos) {
            CurrentAcountHelper::checkPagos($this->credit_account->id);
            return;
        }
        while (!is_null($this->sin_pagar) && $this->fondos > 0) {
            $this->fondos_iniciales = $this->fondos;
            $this->procesarPago();
            $this->setSinPagar();
        }
        Log::info('Ya no entro en procesar pago');
        $this->setModelPagosCheckeados();

        /*
         * ─────────────────────────────────────────────────────────────────────────────
         *  🔴 PUNTOS PARA CLIENTES. EL ENGANCHE VA ACÁ Y NO PUEDE VIVIR SOLO EN checkPagos().
         * ─────────────────────────────────────────────────────────────────────────────
         *
         *  Hasta el 22/8/2026 el único enganche de la cuenta corriente estaba al final de
         *  `CurrentAcountHelper::checkPagos()`. El problema es que checkPagos() NO es el único
         *  camino por el que un débito llega a 'pagado': es uno de varios. Todos los demás
         *  arman este helper a mano y llaman a init() derecho, y el más importante de todos es
         *  EL COBRO DE TODOS LOS DÍAS — `CurrentAcountController@pago` se bifurca por
         *  `current_date`, y con `current_date = 1`, que es lo que la SPA manda por default,
         *  toma la rama que NO pasa por checkPagos(). O sea que el enganche de allá cubría la
         *  excepción (el pago con fecha pasada) y se perdía la regla: un comercio con cuenta
         *  corriente casi no acumulaba nada, y los puntos aparecían de rebote cuando cualquier
         *  otra cosa disparaba checkPagos() más tarde.
         *
         *  La familia entera que llega a 'pagado' es la de los llamadores de `init()`:
         *    - CurrentAcountController@pago       (cobro con current_date = 1)  ← el bug
         *    - CurrentAcountHelper::checkPagos()  (una vez por pago; ver más abajo)
         *    - CurrentAcountHelper::notaCredito() (la NC imputada al débito de la venta)
         *    - ChequeController                   (cheque de proveedor)
         *    - los helpers de baja (DeleteSale, DeleteNotaDebito), CheckSaldosHelper y las
         *      semillas.
         *
         *  Copiar la llamada en cada uno de esos lugares sería arreglar las instancias que el
         *  test nombró y no la familia: el próximo camino que se escriba nace roto y nada lo
         *  denuncia. `init()` es el punto por donde pasan TODOS —es el único método que corre
         *  procesarPago(), que es la línea que escribe `status = 'pagado'`—, así que puesto acá
         *  el enganche queda cubierto POR CONSTRUCCIÓN.
         *
         *  🔴 Y NO por eso se saca el del final de checkPagos(): checkPagos() re-imputa la
         *  cuenta entera y llama a init() UNA VEZ POR PAGO, así que reconciliar desde acá le
         *  costaría N pasadas por las mismas ventas. Por eso checkPagos() suspende este
         *  enganche mientras corre su loop y reconcilia una sola vez al final. No duplica
         *  puntos ni con suspensión ni sin ella (el reconciliador compara contra lo escrito),
         *  lo que se cuida es el costo en consultas de los dos jobs de fondo.
         *
         *  Costo para el comercio SIN la extensión: CERO consultas. `credit_account` ya está en
         *  memoria acá (lo cargó el constructor) y reconciliar_cuenta_corriente() corta con la
         *  respuesta memoizada de PuntosConfigHelper antes de leer una sola fila. Para una
         *  cuenta de PROVEEDOR corta antes todavía, por `model_name`.
         */
        PuntosAcumulacionHelper::reconciliar_cuenta_corriente($this->credit_account);
    }

    function setModelPagosCheckeados() {
        $model = GeneralHelper::getModelName($this->model_name)::find($this->model_id);
        if ($model) {
            $model->pagos_checkeados = 0;
            $model->save();
        }
    }

    function procesarPago() {
        Log::info('procesarPago');
        $this->debe = $this->sin_pagar->debe - $this->sin_pagar->pagandose;

        // $fondos = (float)$this->fondos;
        // $debe = (float)$this->debe;

        Log::info('Los fondos son '.Numbers::price($this->fondos).' y se debe '.Numbers::price($this->debe));
        Log::info('Los fondos son mayor o iguales: ');

        $delta = 0.00001;
        Log::info($this->fondos > $this->debe || abs($this->fondos - $this->debe) < $delta);

        if ($this->fondos > $this->debe || abs($this->fondos - $this->debe) < $delta) {
            $this->sin_pagar->pagandose += $this->debe;
            $this->sin_pagar->status = 'pagado';
            // Redondeamos a 2 decimales para evitar residuos de punto flotante
            // (ej: 249013.22 - 141481.34 - 107531.88 puede dar ~1e-10 en lugar de 0.00,
            //  lo que haría que el while vuelva a entrar y cree un pagado_por con monto 0)
            $this->fondos = Numbers::redondear($this->fondos - $this->debe);
            $this->savePagadoPor($this->debe);
            SellerCommissionHelper::checkCommissionStatus($this->sin_pagar, $this->pago);
            Log::info('Se puso en pagado');
        } else {
            $this->sin_pagar->pagandose += $this->fondos;
            $this->sin_pagar->status = 'pagandose';
            $pagado = $this->fondos;
            $this->fondos = 0;
            $this->savePagadoPor($pagado);
            Log::info('Se puso sin pagar');
        }
        $this->sin_pagar->save();
    }

    function savePagadoPor($pagado) {
        $this->sin_pagar->pagado_por()->attach($this->pago->id, [
            'pagado'            => $pagado,
            'total_pago'        => $this->pago->haber,
            'a_cubrir'          => $this->debe,
            'fondos_iniciales'  => $this->fondos_iniciales,
            'nuevos_fondos'     => $this->fondos,
            'remantente'        => $this->debe - $pagado,
            'created_at'        => $this->pago->created_at->copy()->addSeconds($this->sin_pagar_index),
        ]);
    }

    static function attachPaymentMethods($pago, $payment_methods, $model_name = null) {
        
        PaymentMethodHelper::attach_payment_methods($pago, $payment_methods);

        $pago->load('current_acount_payment_methods');
        
        foreach ($pago->current_acount_payment_methods as $payment_method) {

            if (Self::nunca_impacta_caja($payment_method)) {

                /*
                 * 🔴 UNA RETENCION NO ENTRA A NINGUNA CAJA, TRAIGA CAJA O NO. Se corta ACA, antes
                 * de mirar el caja_id, y no del lado del front (mision
                 * compras-factura-manual-alicuotas, 17/9/2026).
                 *
                 * La plata no la tiene el comercio: el cliente la deposito a su nombre en ARCA. Lo
                 * que cancela la deuda es el monto de la fila, no un ingreso de caja. Si esta fila
                 * impactara, un cobro de $100.000 con $98.000 en efectivo y $2.000 de retencion le
                 * meteria $100.000 a la caja y el arqueo del dia cerraria con $2.000 que no estan.
                 *
                 * La guarda del front (PaymentMethodsStep::show_caja_select() esconde el selector y
                 * set_caja_por_defecto() no le propone ninguna) NO alcanza, y hay mas de una via
                 * alcanzable de verdad: el ABM de "caja por defecto por metodo de pago" la sigue
                 * ofreciendo, y el asistente de IA arma cada fila con caja si o si
                 * (PagosIaHelper). Una guarda que vive solo en el front no es una guarda.
                 */
                Log::info('attachPaymentMethods: el metodo de pago '.$payment_method->id.' del pago '.$pago->id.' es una retencion, asi que no impacta en ninguna caja aunque tenga caja destino ('.$payment_method->pivot->caja_id.').');

            } else if ($payment_method->pivot->caja_id) {

                // Grupo 223 · Prompt 02: se pasa el id del método de pago (ya disponible acá en el
                // foreach) para que guardar_pago() pueda resolver la cascada de liquidación/comisión.
                CurrentAcountCajaHelper::guardar_pago($payment_method->pivot->amount, $payment_method->pivot->caja_id, $model_name, $pago, null, $payment_method->id);

            } else if (Self::deberia_haber_impactado_caja($payment_method)) {

                /*
                 * Un metodo de pago con monto pero SIN caja destino no impacta en ninguna caja, y
                 * hasta el 21/8/2026 eso pasaba sin dejar ningun rastro: la respuesta era 201, el
                 * pago aparecia cargado y la plata no estaba en ninguna caja. Es exactamente el
                 * modo de falla que reporto el usuario del pago en dos monedas.
                 *
                 * NO se lanza excepcion: el metodo igual queda guardado y el pago es valido; lo
                 * unico que falta es el movimiento de caja, y eso se arregla desde Tesoreria.
                 */
                Log::warning('attachPaymentMethods: el metodo de pago '.$payment_method->id.' del pago '.$pago->id.' tiene monto '.$payment_method->pivot->amount.' pero no tiene caja destino, asi que no impacta en ninguna caja.');

            // $amount = $payment_method['amount'];
            // $amount_cotizado = isset($payment_method['amount_cotizado']) ? $payment_method['amount_cotizado'] : null;
            // $cotizacion = isset($payment_method['cotizacion']) ? $payment_method['cotizacion'] : null;
            // $moneda_id = isset($payment_method['moneda_id']) ? $payment_method['moneda_id'] : null;

            // $haber = 0;

            // if (
            //     !is_null($amount_cotizado)
            //     && $amount_cotizado != ''
            //     && (float)$amount_cotizado > 0
            // ) {
            //     $haber = $amount_cotizado;
            // } else {

            //     $haber = $amount;
            // }
            
            // if ($amount == '' || is_null($amount)) {
            //     $amount = $pago->haber;
            // }
            
            // // Si es cheque
            // if ($payment_method['current_acount_payment_method_id'] == 1) {
            //     ChequeHelper::crear_cheque($pago, $payment_method);
            // }

            // $pago->current_acount_payment_methods()->attach($payment_method['current_acount_payment_method_id'], [
            //         'amount'    => $haber,
            //         'amount_cotizado'    => $amount_cotizado,
            //         'cotizacion'    => $cotizacion,
            //         'moneda_id'    => $moneda_id,
            //         'user_id'   => UserHelper::userId(),
            // ]);

            // if (
            //     $payment_method['current_acount_payment_method_id'] != 1
            //     && isset($payment_method['caja_id'])
            //     && $payment_method['caja_id'] != 0
            //     && !is_null($model_name)
            // ) {

            //     CurrentAcountCajaHelper::guardar_pago($amount, $payment_method['caja_id'], $model_name, $pago);
            // }
            }


        }
    }

    /**
     * Si un metodo de pago NO PUEDE mover plata de caja, ni siquiera cuando la fila llega con una
     * caja destino cargada.
     *
     * 🔴 ES DISTINTO DE deberia_haber_impactado_caja(), Y LA DIFERENCIA IMPORTA. Aquel decide si
     * hay que AVISAR por una fila que quedo sin caja; este decide si la fila puede IMPACTAR. Por
     * eso el cheque no esta en esta lista: un cheque con caja destino sigue impactando como
     * siempre (es la conducta que tiene hoy y no es de esta mision cambiarla), solo que no se
     * avisa cuando viene sin caja. La retencion, en cambio, no impacta nunca.
     *
     * @param \App\Models\CurrentAcountPaymentMethod $payment_method Metodo con su pivot cargado.
     * @return bool
     */
    static function nunca_impacta_caja($payment_method) {

        return !is_null($payment_method->type) && $payment_method->type->slug == 'retencion';
    }

    /**
     * Si un metodo de pago que quedo sin caja destino TENIA que haber impactado en una.
     *
     * Un cheque no toca caja al cargarse: entra por ChequeHelper y recien mueve plata cuando se
     * cobra (ChequeController, que ahi si manda su caja). Avisar por cada cheque seria un warning
     * por cobro, o sea ruido que tapa justo el caso que interesa ver.
     *
     * Una retencion, por el mismo motivo y mas fuerte: NUNCA entra a una caja (ver
     * nunca_impacta_caja()). Sin esta exclusion, cada cobro con retencion dispara el warning que
     * se puso el 21/8/2026 para cazar plata que no entro a ninguna caja, y ese detector se ahoga
     * en falsos positivos justo cuando mas hace falta.
     *
     * @param \App\Models\CurrentAcountPaymentMethod $payment_method Metodo con su pivot cargado.
     * @return bool
     */
    static function deberia_haber_impactado_caja($payment_method) {

        if (is_null($payment_method->pivot->amount) || (float)$payment_method->pivot->amount <= 0) {

            return false;
        }

        if (
            !is_null($payment_method->type)
            && ($payment_method->type->slug == 'cheque' || $payment_method->type->slug == 'retencion')
        ) {

            return false;
        }

        return true;
    }

    static function get_check_status($payment_method) {

        // if ($this->estadoManual === 'cobrado') return 'Cobrado';
        // if ($this->estadoManual === 'rechazado') return 'Rechazado';

        return 1;

        $hoy = Carbon::today();
        $fecha_pago = Carbon::parse($payment_method['fecha_pago']);
        $vencimiento = $fecha_pago->copy()->addDays(30);

        if ($hoy->lt($fecha_pago)) {
            return 'Pendiente';
        }

        if ($hoy->between($fecha_pago, $vencimiento->copy()->subDays(3))) {
            return 'Disponible para cobrar';
        }

        if ($hoy->between($vencimiento->copy()->subDays(2), $vencimiento)) {
            return 'Pronto a vencerse';
        }

        if ($hoy->gt($vencimiento)) {
            return 'Vencido';
        }
    }

}
