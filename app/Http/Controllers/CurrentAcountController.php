<?php

namespace App\Http\Controllers;

use App\Http\Controllers\ClientController;
use App\Http\Controllers\CommissionController;
use App\Http\Controllers\CommonLaravel\Helpers\GeneralHelper;
use App\Http\Controllers\Helpers\AssignedClientsScopeHelper;
use App\Http\Controllers\Helpers\caja\DeleteCajaCompensacionHelper;
use App\Http\Controllers\Helpers\PruebaHitosHelper;
use App\Http\Controllers\Helpers\ChequeHelper;
use App\Http\Controllers\Helpers\currentAcount\CuentaCorrienteLock;
use App\Http\Controllers\Helpers\currentAcount\NotaCreditoDestinoHelper;
use App\Http\Controllers\Helpers\currentAcount\CurrentAcountCajaHelper;
use App\Http\Controllers\Helpers\currentAcount\CuentaCorrientePeriodoHelper;
use App\Http\Controllers\Helpers\CurrentAcountDeletePagoHelper;
use App\Http\Controllers\Helpers\CurrentAcountHelper;
use App\Http\Controllers\Helpers\CurrentAcountPagoHelper;
use App\Http\Controllers\Helpers\DiscountHelper;
use App\Http\Controllers\Helpers\NotaCreditoHelper;
use App\Http\Controllers\Helpers\Numbers;
use App\Http\Controllers\Helpers\PdfPrintCurrentAcounts;
use App\Http\Controllers\Helpers\SaleHelper;
use App\Http\Controllers\Helpers\UserHelper;
use App\Http\Controllers\Helpers\currentAcount\CurrentAcountCuotaHelper;
use App\Http\Controllers\Helpers\currentAcount\CurrentAcountPagoAltaHelper;
use App\Http\Controllers\Helpers\currentAcount\CurrentAcountPagoMonedaHelper;
use App\Http\Controllers\Pdf\AfipTicketPdf;
use App\Http\Controllers\Pdf\CurrentAcountPdf;
use App\Http\Controllers\Pdf\CurrentAcount\NewPagoPdf;
use App\Http\Controllers\Pdf\NotaCreditoPdf;
use App\Http\Controllers\Pdf\PagoPdf;
use App\Imports\CurrentAcountsImport;
use App\Models\Commissioner;
use App\Models\CreditAccount;
use App\Models\CurrentAcount;
use App\Models\CurrentAcountPaymentMethod;
use App\Models\RetencionSufrida;
use App\Models\Sale;
use App\Models\Seller;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Maatwebsite\Excel\Facades\Excel;

class CurrentAcountController extends Controller
{

    function index($model_name, $model_id, $months_ago) {
        $months_ago = Carbon::now()->subMonths($months_ago);
        $models = CurrentAcount::whereDate('created_at', '>=', $months_ago);
        if ($model_name == 'client') {
            $models = $models->where('client_id', $model_id);
        } else {
            $models = $models->where('provider_id', $model_id);
        }
        $models = $models->with('current_acount_payment_methods')
                        ->with('pagado_por')
                        ->with('cheques')
                        ->with('sale.afip_ticket')
                        ->with('provider_order.provider_order_afip_tickets')
                        ->orderBy('created_at', 'DESC')
                        // ->get();
                        ->get()
                        ->reverse() // <- Este es el truco
                        ->values(); // <- Esto resetea los índices del array
        // $models = CurrentAcountHelper::format($models);
        return response()->json(['models' => $models], 200);
    }

    /**
     * El botón "Chequear saldos": recalcula la cadena y las imputaciones de la cuenta.
     *
     * 🔴 Con transacción y con el candado de la cuenta (misión cuenta-corriente-carrera-y-velocidad,
     * 23/9/2026). Es el botón que se usa justamente para arreglar una cadena rota; si corriera a la
     * vez que un guardado sobre la misma cuenta podía volver a romperla, y un corte a mitad dejaba
     * los débitos reseteados y sin imputar.
     *
     * @param  int  $credit_account_id
     * @return \Illuminate\Http\JsonResponse|null
     */
    function check_saldos_y_pagos($credit_account_id) {
        // Misión soporte-t241-m78: el empleado limitado a sus clientes asignados sólo consulta; no recalcula saldos.
        if ($denied = AssignedClientsScopeHelper::deny_write_response()) {
            return $denied;
        }


        $duenio = CuentaCorrienteLock::duenio_de_la_cuenta($credit_account_id);

        DB::beginTransaction();

        try {

            CuentaCorrienteLock::bloquear_duenio($duenio);

            CurrentAcountHelper::check_saldos_y_pagos($credit_account_id);

            DB::commit();

        } catch (\Throwable $e) {

            DB::rollBack();

            if ($e instanceof \Illuminate\Validation\ValidationException && isset($e->errors()['cuenta_corriente'])) { throw $e; }

            // Capturada para poder hacer rollback: sin report() no llega al reporter de errores.
            report($e);

            return response()->json(['error' => true], 500);
        }
    }

    public function pago(Request $request) {
        // Misión soporte-t241-m78: el empleado limitado a sus clientes asignados sólo consulta; no registra cobros.
        if ($denied = AssignedClientsScopeHelper::deny_write_response()) {
            return $denied;
        }


        // CurrentAcountHelper::eliminar_pagos_provisorios($request->credit_account_id, $request->is_provisorio);

        /*
         * 🔴 Las cajas destino se validan ACA, antes de crear absolutamente nada.
         *
         * Un pago se puede repartir entre varias cajas (tipico con la extension de ventas en
         * dolares: efectivo en dolares a la caja en dolares + efectivo en pesos a la caja en
         * pesos). Los movimientos se crean uno por uno mas abajo, en attachPaymentMethods(), y si
         * la segunda caja no tenia apertura el flujo se cortaba ahi: el primer movimiento ya
         * estaba hecho, el pago ya estaba creado, y no llegaban a correr ni el saldo ni la
         * imputacion. Quedaba un pago huerfano y una caja sin la plata (reportado el 21/8/2026).
         *
         * Validar despues no alcanza: para cuando falla, la mitad del trabajo ya esta persistida.
         * Es la misma convencion que ya usa delete() de este mismo controlador para el borrado.
         *
         * Este prechequeo detecta cajas nunca abiertas; el alta vuelve a validar el turno
         * vigente bajo lock dentro de la transacción y también rechaza las cajas cerradas.
         */
        $cajas_sin_apertura = CurrentAcountCajaHelper::cajas_sin_apertura_en_payload($request->current_acount_payment_methods);

        if (count($cajas_sin_apertura)) {

            return response()->json([
                'message' => 'Las siguientes cajas nunca se abrieron: '.implode(', ', $cajas_sin_apertura).'. Hay que abrirlas para poder registrar el pago.',
            ], 422);
        }

        /*
         * 🔴 Las MONEDAS del pago se validan ACA, por el mismo motivo que las cajas: antes de crear
         * nada (misión corregir-ventas-en-dolares, 30/9/2026).
         *
         * El `haber` de un pago se arma con el `amount_cotizado` que calcula el FRONT, y el back lo
         * tomaba tal cual: una fila en pesos sin cotizado valía su monto nominal en dólares, un
         * cotizado residual duplicaba el total, una fila en dólares podía caer en una caja en pesos y
         * un `to_pay` de la cuenta en otra moneda cambiaba de estado a un débito que el pago no
         * salda. Ver CurrentAcountPagoMonedaHelper para la regla completa.
         *
         * Devuelve el 422 (con nada escrito) o las filas NORMALIZADAS, que reemplazan a las del
         * request: así todo lo que sigue —los endosos, el pivote, la caja, el haber y los
         * certificados de retención— lee datos coherentes y no el payload crudo. Si no hay cuenta
         * (`credit_account_id` ausente) el helper no opina y las filas quedan como vinieron.
         */
        list($error_de_monedas, $filas_normalizadas) = CurrentAcountPagoMonedaHelper::validar_y_normalizar(
            $request->credit_account_id,
            $request->current_acount_payment_methods,
            $request->to_pay,
            $request->to_pay_ids
        );

        if (!is_null($error_de_monedas)) {

            return response()->json([
                'message' => $error_de_monedas,
            ], 422);
        }

        if (is_array($filas_normalizadas)) {

            $request->merge(['current_acount_payment_methods' => $filas_normalizadas]);
        }

        /*
         * Los endosos de la fila de pago (misión cheques-endoso-y-bancos, 21/9/2026): una fila de
         * tipo cheque con `cheque_id` endosa ese cheque recibido en vez de crear uno nuevo. Se
         * valida ACA, por el mismo motivo que las cajas: el cheque se marca adentro de
         * attachPaymentMethods(), con el pago ya creado, y una fila que no se puede endosar tiene
         * que frenar antes de escribir nada. Y solo en un pago a PROVEEDOR: un cobro a un cliente
         * no cambia el cheque de manos.
         */
        if ($request->model_name != 'provider' && ChequeHelper::payload_pide_endoso($request->current_acount_payment_methods)) {

            return response()->json([
                'message' => 'Un cheque recibido se endosa en un pago a un proveedor o en un gasto, no en un cobro a un cliente.',
            ], 422);
        }

        $problemas_de_endoso = ChequeHelper::problemas_de_endoso_en_payload($request->current_acount_payment_methods, $this->userId());

        if (count($problemas_de_endoso)) {

            return response()->json([
                'message' => implode('. ', $problemas_de_endoso).'.',
            ], 422);
        }

        /*
         * El alta en sí (el create, los métodos de pago con sus movimientos de caja, el saldo, la
         * imputación contra los débitos y la cuota) vive en CurrentAcountPagoAltaHelper::registrar()
         * desde la misión asistente-ia-acciones (15/9/2026), junto con get_haber(): el asistente de
         * IA registra pagos por el MISMO camino, adentro de su propia transacción. Acá queda lo que
         * es del HTTP: la prevalidación de cajas de arriba, armar las claves que el alta le leía
         * al request, la notificación y la respuesta. El payload y las respuestas de
         * `POST api/current-acount/pago` no cambiaron.
         */
        $datos = [];

        foreach (CurrentAcountPagoAltaHelper::CLAVES as $clave) {

            // `$request->clave` devuelve null si no vino: es exactamente lo que leía pago().
            $datos[$clave] = $request->{$clave};
        }

        /*
         * El alta va adentro de una transacción (misión cheques-endoso-y-bancos, 21/9/2026).
         * registrar() está pensado para que el llamador decida la transacción —el asistente ya lo
         * llama adentro de la suya— y hasta acá la pantalla era el único camino que no la abría:
         * el hallazgo 5 del informe del 21/8/2026 ("la pantalla sigue sin transacción"). Lo que lo
         * volvió urgente es el endoso: un cheque que otra request endosó entre la prevalidación y
         * attachPaymentMethods() corta con una excepción con el pago YA creado, y sin transacción
         * ese pago quedaba huérfano, sin métodos ni imputación. Con esto, para este camino, el
         * hallazgo queda cerrado. La notificación y los certificados de retención siguen afuera,
         * como estaban: no son del circuito de la plata.
         */
        $pago = DB::transaction(function () use ($datos) {

            return CurrentAcountPagoAltaHelper::registrar($datos);
        });

        /*
         * Los certificados de las filas de medio de pago que son RETENCIONES. Va despues del alta
         * porque necesita el id del cobro recien creado, y fuera de
         * CurrentAcountPagoAltaHelper::registrar() a proposito: el alta es el circuito de la PLATA
         * (el haber, el saldo, la imputacion, la caja) y ya funciona sin saber nada de esto. La
         * retencion cancela deuda por su fila de `current_acount_payment_methods`, igual que
         * cualquier otro medio de pago; lo que se guarda aca es el papel.
         */
        $this->guardar_retenciones_sufridas($pago, $request->current_acount_payment_methods, $request->model_name, $request->model_id);

        /*
         * Hito de la prueba gratuita (C2, misión prueba-experiencia-empresa): cero costo fuera de una prueba.
         * Misión seguimiento-implementacion-contextual (CA30): sólo el cobro a un CLIENTE cuenta. El pago a un
         * proveedor pasa por este mismo método, pero no es lo que el flujo del admin quiere medir (cobrar en
         * cuenta corriente); por eso se compara contra 'client' y no contra «cualquier cosa menos proveedor».
         */
        if ((string) $request->model_name === 'client') {
            PruebaHitosHelper::emitir('prueba.pago_cc', ['id' => (int) $pago->id, 'model_name' => 'client']);
        }

        $this->sendAddModelNotification($request->model_name, $request->model_id);
        Log::info('Terminando de guardar pago');
        return response()->json(['current_acount' => $pago], 201);
    }

    /**
     * Guarda un `retenciones_sufridas` por cada fila de medio de pago del cobro cuyo tipo sea
     * `retencion` (mision compras-factura-manual-alicuotas, 17/9/2026, parte C).
     *
     * 🔴 ESTE METODO NO MUEVE UN PESO Y NO TIENE QUE MOVERLO. Lo que cancela la deuda es el `amount`
     * de la fila de medio de pago, que ya sumo al haber en
     * CurrentAcountPagoAltaHelper::get_haber(): si el cliente te debe $100.000 y te retiene $2.000,
     * te paga $98.000 y la deuda se cancela por $100.000. Si alguna vez alguien siente que aca hay
     * que restar, descontar o ajustar algo, es el error clasico de este circuito y le deja al
     * cliente $2.000 de deuda que ya pago.
     *
     * 🔴 SOLO PARA COBROS A CLIENTES. Una retencion SUFRIDA la practica el cliente cuando te paga.
     * En un pago a un PROVEEDOR el agente de retencion sos vos, o sea que esa retencion es
     * PRACTICADA, y meterla en esta tabla se la restaria a tu propia posicion de IVA o de IIBB como
     * si te la hubieran hecho a vos. El medio de pago sigue funcionando igual en los dos lados (la
     * deuda se cancela entera sin que salga plata de la caja, que para un pago a proveedor tambien
     * es lo correcto); lo unico que no se guarda es el certificado.
     *
     * @param  \App\Models\CurrentAcount $pago El cobro recien creado.
     * @param  array|null $payment_methods Las filas tal como las manda el modal de cobro.
     * @param  string|null $model_name `client` o `provider`.
     * @param  int|null $model_id
     * @return int Cantidad de certificados guardados.
     */
    protected function guardar_retenciones_sufridas($pago, $payment_methods, $model_name, $model_id) {

        if ($model_name != 'client' || !is_array($payment_methods)) {

            return 0;
        }

        $guardadas = 0;

        foreach ($payment_methods as $payment_method) {

            if (!isset($payment_method['current_acount_payment_method_id'])) {

                continue;
            }

            $metodo = CurrentAcountPaymentMethod::find($payment_method['current_acount_payment_method_id']);

            if (
                is_null($metodo)
                || is_null($metodo->type)
                || $metodo->type->slug != 'retencion'
            ) {

                continue;
            }

            $importe = isset($payment_method['amount']) ? (float) $payment_method['amount'] : 0;

            if ($importe <= 0) {

                /*
                 * Una fila de retencion sin monto no cancelo nada (attach_payment_methods tampoco
                 * la adjunta), asi que no hay certificado que guardar. Se avisa por log porque del
                 * lado del usuario parece cargada.
                 */
                Log::warning('guardar_retenciones_sufridas: el cobro '.$pago->id.' trae una fila de retencion sin importe. No se guarda certificado.');

                continue;
            }

            RetencionSufrida::create([
                'user_id'                       => $pago->user_id,
                'current_acount_id'             => $pago->id,
                'client_id'                     => $model_id,
                /*
                 * Ganancias/IVA/IIBB o un `imp_<id>` propio del comercio (misión
                 * retenciones-abm-impuestos, 8/10/2026). Se le pasa el dueño del cobro porque un
                 * `imp_<id>` solo vale si es suyo: el valor viaja desde la SPA y es texto libre.
                 */
                'impuesto'                      => RetencionSufrida::normalizar_impuesto($this->dato_de_retencion($payment_method, 'impuesto'), $pago->user_id),
                'numero_certificado'            => $this->dato_de_retencion($payment_method, 'numero_certificado'),
                /*
                 * La fecha del certificado es obligatoria: es la que decide en que periodo fiscal
                 * entra la retencion. Si el papel no la trae, se usa la del cobro — el agente
                 * entrega el certificado en el momento de practicar la retencion (RG 2233, art. 8),
                 * asi que es la mejor aproximacion posible y no bloquea el cobro por un campo
                 * administrativo.
                 */
                'fecha'                         => $this->fecha_de_retencion($payment_method, $pago),
                'regimen'                       => $this->dato_de_retencion($payment_method, 'regimen'),
                'base_imponible'                => $this->numero_de_retencion($payment_method, 'base_imponible'),
                'alicuota'                      => $this->numero_de_retencion($payment_method, 'alicuota'),
                'importe'                       => $importe,
                'origen'                        => RetencionSufrida::ORIGEN_COBRO,
                'provider_order_afip_ticket_id' => null,
            ]);

            $guardadas++;
        }

        return $guardadas;
    }

    /**
     * Lee un campo del certificado de una fila de medio de pago. Las claves viajan prefijadas con
     * `retencion_` para no chocar con las del cheque (`numero`, `banco`, `fecha_emision`), que
     * comparten la misma fila del payload.
     *
     * @param  array $payment_method
     * @param  string $campo Sin el prefijo.
     * @return string|null
     */
    private function dato_de_retencion($payment_method, $campo) {

        $clave = 'retencion_'.$campo;

        if (!isset($payment_method[$clave]) || $payment_method[$clave] === '') {

            return null;
        }

        return $payment_method[$clave];
    }

    /**
     * Idem, para los campos numericos: un string vacio tiene que quedar NULL y no 0, que se leeria
     * como "la base imponible fue cero".
     *
     * 🔴 LO MISMO VALE PARA UN TEXTO QUE NO ES UN NUMERO. Los dos campos son inputs de texto libre
     * en la SPA (no `type=number`, porque la coma y el punto decimal los escribe cada comercio como
     * puede), y `(float)'abc'` en PHP da 0 sin avisar. Un 0 guardado no se distingue de un cero
     * declarado, y en `base_imponible` eso es "la retencion se practico sobre una base de cero".
     * Lo que no es un numero es un campo NO CARGADO.
     *
     * @param  array $payment_method
     * @param  string $campo
     * @return float|null
     */
    private function numero_de_retencion($payment_method, $campo) {

        $valor = $this->dato_de_retencion($payment_method, $campo);

        if (is_null($valor)) {

            return null;
        }

        $valor = self::normalizar_numero_escrito_a_mano($valor);

        if (!is_numeric($valor)) {

            return null;
        }

        return (float) $valor;
    }

    /**
     * Pasa un numero escrito a mano al formato que entiende PHP.
     *
     * El comercio copia estos dos campos del certificado de papel, y en Argentina eso se escribe
     * "2.500,50": punto de miles y coma decimal. `is_numeric('2.500,50')` da false, asi que sin
     * esto el dato se descartaba en silencio — el comercio escribia la base imponible, la veia en
     * pantalla, y se guardaba NULL.
     *
     * Solo se toca el separador: lo que despues de esto sigue sin ser un numero (un "n/a", un
     * "-") lo descarta igual el `is_numeric` de arriba, que es lo correcto.
     *
     * @param  string $valor
     * @return string
     */
    private static function normalizar_numero_escrito_a_mano($valor) {

        $valor = trim((string) $valor);

        // Con coma Y punto, el ultimo es el decimal y el otro es separador de miles ("2.500,50" o
        // "2,500.50"). Con una sola coma, es el decimal ("2500,50").
        if (strpos($valor, ',') !== false && strpos($valor, '.') !== false) {

            $valor = (strrpos($valor, ',') > strrpos($valor, '.'))
                        ? str_replace(['.', ','], ['', '.'], $valor)
                        : str_replace(',', '', $valor);

        } else if (strpos($valor, ',') !== false) {

            $valor = str_replace(',', '.', $valor);
        }

        return $valor;
    }

    /**
     * Fecha del certificado, con la del cobro como respaldo (ver el comentario del create).
     *
     * @param  array $payment_method
     * @param  \App\Models\CurrentAcount $pago
     * @return string Fecha en formato Y-m-d.
     */
    private function fecha_de_retencion($payment_method, $pago) {

        $fecha = $this->dato_de_retencion($payment_method, 'fecha');

        if (!is_null($fecha)) {

            return Carbon::parse($fecha)->format('Y-m-d');
        }

        if (!is_null($pago->created_at)) {

            return Carbon::parse($pago->created_at)->format('Y-m-d');
        }

        return Carbon::now()->format('Y-m-d');
    }

    /**
     * Nota de crédito de MONTO LIBRE sobre la cuenta corriente del cliente.
     *
     * 🔴 ACÁ NO SE PASA `sale_id`, Y NO ES UN OLVIDO. El request de la SPA
     * (`components/common/current-acounts/NotaCredito.vue`) manda monto, descripción y
     * modelo, y nada más: esta NC es un ajuste a la CUENTA del cliente y puede no
     * corresponder a ninguna venta. Inventarle una acá —la más vieja sin saldar, por
     * ejemplo— sería escribir en `current_acounts.sale_id` un dato que nadie declaró, y ese
     * campo es el que después usan los comprobantes y el módulo de puntos para decir "esta NC
     * es de esta venta".
     *
     * La consecuencia para los puntos está resuelta del otro lado y hay que dejarla dicha,
     * porque es la parte que no se ve desde acá: esta NC entra a la cola FIFO y puede saldar
     * el débito de una venta. Que un débito quede saldado por una NC NO es un cobro, y quien
     * lo distingue es `PuntosAcumulacionHelper::corresponde_acumular()` mirando `pagado_por`
     * y el `status` de los haberes; cuánto de la venta anula, lo decide
     * `PuntosBaseHelper::factor_nota_credito()`. El enganche que vuelve a preguntar cuelga de
     * `CurrentAcountPagoHelper::init()`, por el que esta NC pasa sí o sí.
     *
     * @param  \Illuminate\Http\Request  $request
     * @return \Illuminate\Http\JsonResponse
     */
    public function notaCredito(Request $request) {
        // Misión soporte-t241-m78: el empleado limitado a sus clientes asignados sólo consulta; no genera notas de crédito.
        if ($denied = AssignedClientsScopeHelper::deny_write_response()) {
            return $denied;
        }


        /*
         * Un monto no numérico, cero o negativo no se registra (NC N°267 de la cuenta 5377: Haber -334.851
         * por escribir "-" en un input `min="0"`). El back es la autoridad. Va ANTES de la transacción y
         * responde directo: una ValidationException dentro del try caería al catch de abajo.
         */
        $monto_libre = isset($request->form['nota_credito']) ? $request->form['nota_credito'] : null;
        if (!is_numeric($monto_libre) || (float) $monto_libre <= 0) {
            $llego = is_scalar($monto_libre) ? (string) $monto_libre : json_encode($monto_libre);
            return response()->json(['message' => 'El monto de la nota de crédito tiene que ser un número mayor a 0 (llegó '.$llego.'). No se registró nada.'], 422);
        }

        /*
         * 🔴 Transacción + candado de la cuenta corriente como primera sentencia (misión
         * cuenta-corriente-carrera-y-velocidad, 23/9/2026). Hasta hoy la nota de crédito de monto
         * libre corría sin transacción: podía intercalarse con otra escritura sobre la misma cuenta
         * (la carrera de Fenix) y un corte a mitad dejaba la NC creada sin imputar. El dueño se
         * resuelve ANTES de abrir la transacción (ver CuentaCorrienteLock).
         */
        $duenio = $this->duenio_del_movimiento($request);

        // Cuentas por unidad (c3): sólo si el pedido trae unidad; se valida ANTES de abrir la transacción (422 sin escribir).
        $unidad = $this->unidad_del_pedido($request);

        /*
         * Misión soporte-t250-m82 (ticket 250, Arfren): destino opcional de la NC de proveedor. Sin `to_pay_id` (ausente, null
         * o vacío) todo sigue como siempre: la NC entra a la cola FIFO. Con `to_pay_id` se valida ANTES de abrir la
         * transacción (422 sin escribir; nunca se cae a FIFO en silencio) y de nuevo bajo el candado, más abajo. El motor de
         * imputación ya dirige la NC al destino y sigue FIFO con el sobrante: acá sólo se le pasa lo que el usuario eligió.
         */
        $to_pay_id = NotaCreditoDestinoHelper::destino_pedido($request);

        if (!is_null($to_pay_id)) {

            $motivo_previo = NotaCreditoDestinoHelper::motivo_previo($request, $to_pay_id, $this->userId(), $unidad);

            if (!is_null($motivo_previo)) {
                return response()->json(['message' => $motivo_previo['message'], 'error_destino_nota_credito' => $motivo_previo['codigo']], 422);
            }
        }

        DB::beginTransaction();

        try {

            CuentaCorrienteLock::bloquear_duenio($duenio);

            /*
             * Con el candado ya tomado se vuelve a leer el destino (FOR UPDATE): entre la validación previa y acá otra NC o un
             * pago pudo saldarlo. Si ya no sirve se corta sin crear nada (rollback), no se aplica a otra deuda.
             */
            if (!is_null($to_pay_id)) {

                $motivo_bajo_candado = NotaCreditoDestinoHelper::motivo_bajo_candado($to_pay_id, $request->credit_account_id);

                if (!is_null($motivo_bajo_candado)) {

                    DB::rollBack();

                    return response()->json(['message' => $motivo_bajo_candado['message'], 'error_destino_nota_credito' => $motivo_bajo_candado['codigo']], 422);
                }
            }

            // notaCredito() ya termina con checkSaldos() de la cuenta entera: el recálculo parcial
            // que venía acá (checkCurrentAcountSaldo, las últimas 3 filas) sobraba.
            $nota_credito = CurrentAcountHelper::notaCredito($request->credit_account_id, $request->form['nota_credito'], $request->form['description'], $request->model_name, $request->model_id, null, null, null, is_null($to_pay_id) ? null : (int) $to_pay_id);

            // Con unidad, la NC se graba en ella y la cuenta se re-imputa para que la NC (que nació FIFO) salde sólo deudas de su unidad.
            if (!is_null($unidad)) {

                $nota_credito->business_unit_id = (int) $unidad->id;
                $nota_credito->save();

                CurrentAcountHelper::checkPagos($request->credit_account_id);
                \App\Http\Controllers\Helpers\business_units\CuentaPorUnidadHelper::marcar_cobro_con_unidad($request->credit_account_id);
            }

            DB::commit();

        } catch (\Throwable $e) {

            DB::rollBack();

            if ($e instanceof \Illuminate\Validation\ValidationException && isset($e->errors()['cuenta_corriente'])) { throw $e; }

            // Capturada para poder hacer rollback: sin report() no llega al reporter de errores.
            report($e);

            return response()->json(['error' => true], 500);
        }

        $this->sendAddModelNotification($request->model_name, $request->model_id);

        // Con destino pedido la respuesta suma `destino` (campo nuevo y opcional: la SPA vieja no lo lee).
        if (!is_null($to_pay_id)) {
            return response()->json(['current_acount' => $nota_credito, 'destino' => NotaCreditoDestinoHelper::resumen_del_destino($to_pay_id, $nota_credito)], 201);
        }

        return response()->json(['current_acount' => $nota_credito], 201);
    }


    public function notaDebito(Request $request) {
        // Misión soporte-t241-m78: el empleado limitado a sus clientes asignados sólo consulta; no genera notas de débito.
        if ($denied = AssignedClientsScopeHelper::deny_write_response()) {
            return $denied;
        }


        // Mismo tratamiento que notaCredito(): transacción y candado de la cuenta al entrar.
        $duenio = $this->duenio_del_movimiento($request);

        // Cuentas por unidad (c3): sólo si el pedido trae unidad; se valida antes de abrir la transacción.
        $unidad = $this->unidad_del_pedido($request);

        DB::beginTransaction();

        try {

            CuentaCorrienteLock::bloquear_duenio($duenio);

            $nota_debito = CurrentAcount::create(array_merge(is_null($unidad) ? [] : ['business_unit_id' => (int) $unidad->id], [
                'detalle'           => 'Nota de debito',
                'description'       => $request->description,
                'debe'              => $request->debe,
                'status'            => 'sin_pagar',
                'client_id'         => $request->model_name == 'client' ? $request->model_id : null,
                'provider_id'       => $request->model_name == 'provider' ? $request->model_id : null,
                'user_id'           => $this->userId(),
                'credit_account_id' => $request->credit_account_id,
            ]));
            $nota_debito->saldo = CurrentAcountHelper::getSaldo($request->credit_account_id, $nota_debito) + $request->debe;
            $nota_debito->save();

            /*
             * 🔴 La cadena entera (misión cuenta-corriente-carrera-y-velocidad, 23/9/2026). Antes:
             * recálculo de las últimas 3 filas + copiar el saldo del último movimiento a la cuenta.
             * checkSaldos() hace las dos cosas para toda la cadena.
             */
            CurrentAcountHelper::checkSaldos($request->credit_account_id);

            if (!is_null($unidad) || \App\Http\Controllers\Helpers\currentAcount\CreditosHistoricosHelper::tiene_creditos($request->credit_account_id)) {
                // Con unidad se re-imputa siempre: los pagos de esa unidad toman la deuda nueva.
                CurrentAcountHelper::checkPagos($request->credit_account_id);
            }

            DB::commit();

        } catch (\Throwable $e) {

            DB::rollBack();

            if ($e instanceof \Illuminate\Validation\ValidationException && isset($e->errors()['cuenta_corriente'])) { throw $e; }

            // Capturada para poder hacer rollback: sin report() no llega al reporter de errores.
            report($e);

            return response()->json(['error' => true], 500);
        }

        $this->sendAddModelNotification($request->model_name, $request->model_id);
        return response()->json(['current_acount' => $nota_debito], 201);
    }

    /**
     * El dueño de la cuenta corriente sobre la que escribe un request de la pantalla de cuenta
     * corriente, para bloquearla con CuentaCorrienteLock.
     *
     * La SPA manda `model_name` y `model_id`; si no vinieran, se resuelve por `credit_account_id`.
     * 🔴 Se llama ANTES de abrir la transacción: resolverlo por la cuenta es una lectura común, y
     * adentro fijaría la foto de la base antes de esperar el candado.
     *
     * @param  \Illuminate\Http\Request  $request
     * @return array|null  ['model_name' => ..., 'model_id' => ...]
     */
    /**
     * Unidad de negocio que trae el pedido (cuentas por unidad, c3), ya validada.
     *
     * Sin `business_unit_id` devuelve null sin consultar nada (el camino de siempre). Con una unidad ajena, o con un dueño
     * sin la extension `multiempresa`, lanza un 422 sin haber escrito nada.
     *
     * @param  \Illuminate\Http\Request  $request
     * @return \App\Models\BusinessUnit|null
     * @throws \Illuminate\Validation\ValidationException
     */
    protected function unidad_del_pedido(Request $request) {

        $business_unit_id = $request->input('business_unit_id');

        if (is_null($business_unit_id) || $business_unit_id === '') {
            return null;
        }

        return \App\Http\Controllers\Helpers\business_units\CuentaPorUnidadHelper::validar_unidad_del_pedido($this->userId(), $business_unit_id);
    }

    protected function duenio_del_movimiento(Request $request) {

        if (!empty($request->model_name) && !empty($request->model_id)) {

            return [
                'model_name'    => $request->model_name,
                'model_id'      => $request->model_id,
            ];
        }

        return CuentaCorrienteLock::duenio_de_la_cuenta($request->credit_account_id);
    }

    function updateDebe(Request $request) {
        $current_acount = CurrentAcount::find($request->id);
        $current_acount->debe = $request->debe;
        $current_acount->save();
        return response(null, 200);
        // $client_controller = new ClientController();
        // $client_controller->checkSaldoss($current_acount->client_id);
    }

    /**
     * Saldo inicial de una cuenta corriente: el primer movimiento de una cuenta vacía, con la deuda
     * (debe) o el saldo a favor (haber) que el cliente o el proveedor ya traía de antes de usar el
     * sistema.
     *
     * 🔴 Reescrito en la misión saldo-inicial-cuenta-corriente (5/10/2026). La versión anterior era
     * de antes de las cuentas por moneda y estaba rota de dos formas: creaba el movimiento SIN
     * `credit_account_id` ni `user_id` —una fila huérfana, que el listado de la cuenta no muestra
     * porque filtra por `credit_account_id`—, y después llamaba a `updateModelSaldo()`, que le pasa
     * ('client', $id) a `getSaldo()` con la firma vieja y revienta con un 500. Nadie lo notaba porque
     * el botón de la SPA tampoco aparecía nunca.
     *
     * Request: `credit_account_id` (la cuenta de la moneda que está abierta), `model_name`,
     * `model_id`, `is_for_debe` y `saldo_inicial`. Sin `credit_account_id` —una SPA anterior a esta
     * misión— se usa la cuenta en PESOS de `model_name` / `model_id`, que era la única que existía
     * cuando se escribió el botón. Si vienen las dos cosas, la cuenta tiene que ser de ese modelo.
     *
     * El movimiento va SIN `user_id`, como el de la importación de Excel: ver el comentario en el
     * create (recibos y reportes de caja).
     *
     * @param  \Illuminate\Http\Request  $request
     * @return \Illuminate\Http\JsonResponse  201 `{ current_acount, credit_account }`, o 422 `{ message }`.
     */
    function saldoInicial(Request $request) {
        // Misión soporte-t241-m78: el empleado limitado a sus clientes asignados sólo consulta; no carga saldos iniciales.
        if ($denied = AssignedClientsScopeHelper::deny_write_response()) {
            return $denied;
        }


        $credit_account = $this->cuenta_del_saldo_inicial($request);

        if (is_null($credit_account)) {
            return response()->json(['message' => 'No existe la cuenta corriente.'], 422);
        }

        /*
         * 🔴 La cuenta tiene que ser del cliente o proveedor que la pantalla dice. Hay caminos que
         * abren el modal con un modelo y SIN cambiar la cuenta (`showProviderCurrentAcount()` de
         * Alertas, al 5/10/2026): queda la última que se abrió, que puede ser la de otro cliente, y
         * el saldo inicial se grabaría ahí con el nombre del proveedor en el título. Si el pedido
         * dice de quién es, tiene que coincidir con la cuenta.
         */
        if (!empty($request->model_name) && !empty($request->model_id)
            && ($request->model_name != $credit_account->model_name || $request->model_id != $credit_account->model_id)) {

            return response()->json(['message' => 'La cuenta corriente abierta no es de ese cliente o proveedor. Cerrá la cuenta y volvé a abrirla.'], 422);
        }

        // El monto va siempre positivo: el lado (debe o haber) lo elige el radio del modal, no el
        // signo. Un negativo en el debe sería un haber disfrazado y la cadena lo sumaría al revés.
        $monto = is_numeric($request->saldo_inicial) ? round((float) $request->saldo_inicial, 2) : 0;

        if ($monto <= 0) {
            return response()->json(['message' => 'Ingresá un saldo inicial mayor a 0.'], 422);
        }

        // Cuentas por unidad (c3): sólo si el pedido trae unidad; se valida antes de abrir la transacción.
        $unidad = $this->unidad_del_pedido($request);

        // true = el cliente/proveedor debe ese monto; false = lo tiene a favor.
        $is_for_debe = $request->boolean('is_for_debe');

        // El dueño sale de la CUENTA y no del request: así el candado, el client_id/provider_id y la
        // cuenta no pueden apuntar a dos dueños distintos. Se lee antes de la transacción (ver
        // CuentaCorrienteLock: el dueño de una cuenta no cambia nunca).
        $duenio = [
            'model_name'    => $credit_account->model_name,
            'model_id'      => $credit_account->model_id,
        ];

        // Mismo tratamiento que notaDebito(): transacción y candado de la cuenta al entrar.
        DB::beginTransaction();

        try {

            CuentaCorrienteLock::bloquear_duenio($duenio);

            /*
             * 🔴 El saldo inicial es el PRIMER movimiento de la cuenta o no es. Se pregunta con el
             * candado ya tomado y con una lectura que también bloquea: dos clics seguidos (o dos
             * pestañas, o una pestaña vieja con el botón todavía a la vista) se esperan acá, y el
             * segundo ve el saldo inicial del primero y se niega. Sin esta guarda, la cuenta quedaba
             * con dos saldos iniciales y la deuda duplicada.
             */
            $primer_movimiento = CurrentAcount::where('credit_account_id', $credit_account->id)
                                                ->lockForUpdate()
                                                ->first(['id']);

            if (!is_null($primer_movimiento)) {

                DB::rollBack();

                return response()->json([
                    'message' => 'La cuenta ya tiene movimientos: el saldo inicial va solo en una cuenta vacía. Para ajustarla usá una nota de crédito o de débito.',
                ], 422);
            }

            $current_acount = CurrentAcount::create(array_merge(is_null($unidad) ? [] : ['business_unit_id' => (int) $unidad->id], [
                'detalle'           => 'Saldo inicial',
                'status'            => $is_for_debe ? 'sin_pagar' : 'pago_from_client',
                'client_id'         => $credit_account->model_name == 'client' ? $credit_account->model_id : null,
                'provider_id'       => $credit_account->model_name == 'provider' ? $credit_account->model_id : null,
                'debe'              => $is_for_debe ? $monto : null,
                'haber'             => !$is_for_debe ? $monto : null,
                'saldo'             => $is_for_debe ? $monto : -$monto,
                /*
                 * 🔴 SIN `user_id`, a propósito, igual que el saldo inicial de la importación de
                 * Excel (LocalImportHelper::crearSaldoInicialPorImportacion). Todo lo que toca este
                 * movimiento va por `credit_account_id` (el listado, tiene_movimientos(), la cadena de
                 * saldos), y la tenencia la da la cuenta. Con `user_id`, un saldo inicial en el haber
                 * —status `pago_from_client`, sin `num_receipt`— entra en todo lo que cuenta "los
                 * cobros del dueño": `CurrentAcountHelper::getNumReceipt()` lo toma como el último
                 * recibo y el próximo cobro de CUALQUIER cliente sale "Pago N°1", y los reportes de
                 * caja y de rendimiento lo suman como plata que entró ese día. No es un cobro: es
                 * plata que el cliente ya tenía a favor antes de usar el sistema.
                 */
                'credit_account_id' => $credit_account->id,
                'moneda_id'         => $credit_account->moneda_id,
            ]));

            // Deja el saldo de la cadena, el de la cuenta y el `saldo_pesos`/`saldo_dolares` del
            // cliente o proveedor. Reemplaza a updateModelSaldo(), que escribía la columna vieja `saldo`.
            //
            // 🔴 `clients.saldo` / `providers.saldo` es la columna de antes de las cuentas por moneda y
            // NO es el saldo vivo: `set_model_saldo()` no la escribe, así que guarda un valor congelado
            // (o NULL). El vivo es `credit_accounts.saldo` (una fila por moneda), que se espeja en
            // `saldo_pesos` / `saldo_dolares` del cliente o proveedor. Para MOSTRAR un saldo se usa el
            // espejo, que es lo que ve la lista; para DECIDIR plata se lee `credit_accounts.saldo`, la
            // fuente. Ojo: `ClientController` todavía le asigna a `clients.saldo` lo que venga en el
            // request.
            CurrentAcountHelper::checkSaldos($credit_account->id);

            // Con unidad, la cuenta se re-imputa para que la imputación quede por unidad.
            if (!is_null($unidad)) {
                CurrentAcountHelper::checkPagos($credit_account->id);
                \App\Http\Controllers\Helpers\business_units\CuentaPorUnidadHelper::marcar_cobro_con_unidad($credit_account->id);
            }

            DB::commit();

        } catch (\Throwable $e) {

            DB::rollBack();

            if ($e instanceof \Illuminate\Validation\ValidationException && isset($e->errors()['cuenta_corriente'])) { throw $e; }

            // Capturada para poder hacer rollback: sin report() no llega al reporter de errores.
            report($e);

            return response()->json(['error' => true], 500);
        }

        $this->sendAddModelNotification($credit_account->model_name, $credit_account->model_id);

        return response()->json([
            'current_acount'    => $current_acount,
            // Clave nueva (5/10/2026): la cuenta con el saldo ya recalculado, para que la franja
            // "Saldo actual" del modal se actualice sin cerrar y volver a abrir la cuenta.
            'credit_account'    => $credit_account->fresh(),
        ], 201);
    }

    /**
     * La cuenta corriente donde va un saldo inicial, siempre del dueño de la sesión.
     *
     * 🔴 El cruce con el dueño no es opcional: en las bases compartidas los ids son correlativos
     * entre comercios, y un `credit_account_id` ajeno escribiría un movimiento en la cuenta de un
     * cliente de otro negocio.
     *
     * @param  \Illuminate\Http\Request  $request
     * @return \App\Models\CreditAccount|null  null si no existe o no es del dueño.
     */
    protected function cuenta_del_saldo_inicial(Request $request) {

        $query = CreditAccount::where('user_id', $this->userId());

        if (!empty($request->credit_account_id)) {
            return $query->where('id', $request->credit_account_id)->first();
        }

        // SPA anterior a la misión: no manda la cuenta, solo el cliente o el proveedor.
        if (empty($request->model_name) || empty($request->model_id)) {
            return null;
        }

        return $query->where('model_name', $request->model_name)
                     ->where('model_id', $request->model_id)
                     ->where('moneda_id', 1)
                     ->first();
    }

    function updateSaldo($client_id, $current_acounts) {
        foreach ($current_acounts as $current_acount) {
            if ($this->esUnPago($current_acount)) {
                $current_acount->saldo = CurrentAcountHelper::getSaldo($client_id, $current_acount) - $current_acount->haber;
            } else {
                $current_acount->saldo = CurrentAcountHelper::getSaldo($client_id, $current_acount) + $current_acount->debe;
            }
            $current_acount->save();
        }
    }

    function esUnPago($current_acount) {
        return $current_acount->status == 'pago_from_client' || $current_acount->status == 'nota_credito';
    }

    function import(Request $request, $client_id) {
        Excel::import(new CurrentAcountsImport($client_id), $request->file('current_acounts'));
        return response(null, 200);
    }

    function delete(Request $request, $model_name, $id) {
        // Misión soporte-t241-m78: el empleado limitado a sus clientes asignados sólo consulta; no elimina movimientos.
        if ($denied = AssignedClientsScopeHelper::deny_write_response()) {
            return $denied;
        }

        $current_acount = CurrentAcount::find($id);

        if (is_null($current_acount)) {
            return response()->json(['message' => 'El movimiento no existe o ya fue eliminado.'], 404);
        }

        /*
         * Una nota de crédito ya facturada no se elimina (misión nc-aviso-existente-y-sin-cliente,
         * 8/10/2026): ver NotaCreditoHelper::motivo_por_el_que_no_se_puede_eliminar().
         * `error_nota_credito_facturada` es opcional: una SPA que no la lee muestra el `message`.
         */
        if ($current_acount->status == 'nota_credito') {

            $motivo = NotaCreditoHelper::motivo_por_el_que_no_se_puede_eliminar($current_acount);

            if (!is_null($motivo)) {
                return response()->json(['message' => $motivo, 'error_nota_credito_facturada' => true], 422);
            }

            /*
             * Tampoco la de una venta eliminada (misión venta-eliminada-con-devolucion): ver
             * NotaCreditoHelper::motivo_por_venta_eliminada().
             */
            $motivo_venta_eliminada = NotaCreditoHelper::motivo_por_venta_eliminada($current_acount);

            if (!is_null($motivo_venta_eliminada)) {
                return response()->json(['message' => $motivo_venta_eliminada, 'error_nota_credito_de_venta_eliminada' => true], 422);
            }
        }

        /** Solo aplica a pagos en cuenta corriente con impacto en caja (no a notas de crédito en este alcance). */
        $compensar_caja = $request->boolean('compensar_caja');
        /** Helper para validar apertura de cajas y emitir movimientos compensatorios consistentes con ventas/gastos. */
        $helper_caja_compensacion = new DeleteCajaCompensacionHelper();
        $metodos_para_compensacion = null;

        if ($compensar_caja && $current_acount->status === 'pago_from_client') {
            $current_acount->loadMissing('current_acount_payment_methods');
            $cajas_cerradas = $helper_caja_compensacion->verificar_cajas_abiertas($current_acount->current_acount_payment_methods);
            if (count($cajas_cerradas)) {
                return response()->json([
                    'message' => 'Las siguientes cajas están cerradas: '.implode(', ', $cajas_cerradas).'. Debe abrirlas para poder eliminar el pago y compensar caja.',
                ], 422);
            }
            $metodos_para_compensacion = $current_acount->current_acount_payment_methods;
        }

        /*
         * 🔴 La baja va en una transacción con el candado de la cuenta como primera sentencia
         * (misión cuenta-corriente-carrera-y-velocidad, 23/9/2026). Borra el movimiento y
         * recalcula la cadena y las imputaciones de toda la cuenta: sin transacción, un corte a
         * mitad dejaba los débitos reseteados sin imputar, y sin candado podía intercalarse con
         * otra escritura sobre la misma cuenta. El dueño se resuelve antes de abrirla.
         */
        $duenio = CuentaCorrienteLock::duenio_de_la_cuenta($current_acount->credit_account_id);

        DB::beginTransaction();

        try {

            CuentaCorrienteLock::bloquear_duenio($duenio);

            /*
             * Segunda mirada con la nota bloqueada (misión nc-aviso-existente-y-sin-cliente): la guarda
             * de arriba corre sin candado, y FacturarNotaCreditoExistenteHelper emite con la nota
             * bloqueada. Sin esto, una baja y una emisión simultáneas podían cruzarse: la baja
             * borraba el comprobante recién autorizado. Con el mismo candado, una espera a la otra y
             * la que llega segunda ve el resultado de la primera.
             */
            if ($current_acount->status == 'nota_credito') {

                CurrentAcount::where('id', $current_acount->id)->lockForUpdate()->first(['id']);

                $motivo_ahora = NotaCreditoHelper::motivo_por_el_que_no_se_puede_eliminar($current_acount);

                if (!is_null($motivo_ahora)) {

                    DB::rollBack();

                    return response()->json(['message' => $motivo_ahora, 'error_nota_credito_facturada' => true], 422);
                }

                /* La venta pudo eliminarse entre la primera pregunta y el candado: se vuelve a mirar. */
                $motivo_venta_eliminada_ahora = NotaCreditoHelper::motivo_por_venta_eliminada($current_acount);

                if (!is_null($motivo_venta_eliminada_ahora)) {

                    DB::rollBack();

                    return response()->json(['message' => $motivo_venta_eliminada_ahora, 'error_nota_credito_de_venta_eliminada' => true], 422);
                }
            }

            /*
             * 🔴 Los cheques del movimiento se deshacen ACÁ (misión cheque-endoso-deshacer-al-borrar-pago,
             * 9/10/2026): adentro de la transacción, con el candado ya tomado y ANTES de soltar las
             * filas de métodos de pago, que es como se reconocen los cheques de un pago. El recibido
             * que este pago endosó vuelve a la cartera; la copia emitida, el cheque nuevo y el
             * recibido de un cobro se borran. Hasta entonces el borrado no tocaba ningún cheque: el
             * recibido quedaba endosado fuera de la cartera y la copia, pendiente con el proveedor sin
             * pago que la respaldara. Si alguno ya se cobró, se pagó, se rechazó o se endosó, no se
             * borra nada: 422 con el motivo (ver ChequeHelper::deshacer_cheques_del_movimiento()).
             */
            $problemas_de_cheques = ChequeHelper::deshacer_cheques_del_movimiento($current_acount, $this->userId());

            if (count($problemas_de_cheques)) {

                DB::rollBack();

                return response()->json(['message' => ChequeHelper::mensaje_de_borrado_frenado($current_acount, $problemas_de_cheques)], 422);
            }

            if ($current_acount->status == 'pago_from_client' || $current_acount->status == 'nota_credito') {

                // $ct = new CurrentAcountDeletePagoHelper($model_name, $current_acount);
                // $ct->deletePago();
                if ($current_acount->status == 'nota_credito') {
                    NotaCreditoHelper::resetUnidadesDevueltas($current_acount);
                }
                // $current_acount->pagando_a()->detach();
                CurrentAcountHelper::updateSellerCommissionsStatus($current_acount);

            } else {
                // CurrentAcountDeleteNotaDebitoHelper::deleteNotaDebito($current_acount, $model_name);
            }

            $credit_account_id = $current_acount->credit_account_id;

            /** Texto de referencia para el movimiento de caja (se conserva antes del delete). */
            $notas_compensacion = 'Eliminación de pago en cuenta corriente';
            if (! is_null($current_acount->num_receipt)) {
                $notas_compensacion .= ' N° '.$current_acount->num_receipt;
            }

            /*
             * 🔴 Las filas de medios de pago del cobro se sueltan ANTES de borrarlo (misión
             * corregir-ventas-en-dolares, 30/9/2026). Cada fila del pivote
             * `current_acount_current_acount_payment_method` guarda lo que el cliente entregó con
             * su moneda, cotización y caja; la tabla no tiene clave foránea con cascada, así que
             * borrar el movimiento las dejaba huérfanas: cobros "fantasma" con moneda y caja que
             * ningún pago reclama y que cualquier lectura del pivote por moneda o por caja
             * contaba igual.
             *
             * No rompe la compensación de caja: `$metodos_para_compensacion` se cargó más arriba y
             * es una colección en memoria (con el pivote de cada fila adentro). `detach()` borra
             * las filas de la base y no toca lo ya cargado, que es lo que lee
             * `crear_movimientos_compensacion()` más abajo.
             */
            $current_acount->current_acount_payment_methods()->detach();

            /*
             * El comprobante de un intento que ARCA no autorizó (sin CAE ni número: la guarda de
             * arriba ya dejó pasar solo ese caso) se da de baja con la nota, para que no quede un
             * "SIN CAE" huérfano colgado de la venta.
             */
            if ($current_acount->status == 'nota_credito') {
                \App\Models\AfipTicket::where('nota_credito_id', $current_acount->id)->delete();
            }

            $current_acount->delete();

            if ($compensar_caja && ! is_null($metodos_para_compensacion) && $metodos_para_compensacion->count()) {
                $helper_caja_compensacion->crear_movimientos_compensacion(
                    $metodos_para_compensacion,
                    DeleteCajaCompensacionHelper::MODEL_TYPE_CURRENT_ACOUNT,
                    $model_name,
                    $notas_compensacion,
                    $current_acount->id
                );
            }

            CurrentAcountHelper::checkSaldos($credit_account_id);

            CurrentAcountHelper::checkPagos($credit_account_id, true);

            DB::commit();

        } catch (\Throwable $e) {

            DB::rollBack();

            // Capturada para poder hacer rollback: sin report() no llega al reporter de errores.
            if ($e instanceof \Illuminate\Validation\ValidationException) {
                throw $e;
            }
            report($e);

            return response()->json(['error' => true], 500);
        }

        // $this->sendAddModelNotification($model_name, $model_id, false);
    }

    function pdfFromModel($current_acount_id, $cantidad_movimientos = 0, $type = 'simple') {

        // Misión soporte-t241-m78: el PDF de la cuenta de un cliente no asignado al empleado limitado da 404,
        // antes de armar nada. El primer parámetro es el id de la cuenta corriente si la cantidad es mayor a 0 y el
        // id de UN MOVIMIENTO si es 0 (misma regla que `DescargaDelComercio::tipo_de_cuenta_corriente`).
        $puede_verlo = $cantidad_movimientos > 0
            ? AssignedClientsScopeHelper::can_see_credit_account($current_acount_id)
            : AssignedClientsScopeHelper::can_see_current_acount($current_acount_id);

        if (!$puede_verlo) {
            abort(404);
        }
        
        // Período por fecha (misión cuenta-corriente-periodo, 1/10/2026): el PDF sale con los mismos
        // movimientos que la pantalla, y SIN `minimo` — lo que se imprime es exactamente el período
        // elegido. Sin `desde` válido (o sin cantidad), el camino de siempre.
        $desde = CuentaCorrientePeriodoHelper::fecha(request()->query('desde'));

        if ($cantidad_movimientos > 0 && !is_null($desde)) {
            return $this->pdfDePeriodo($current_acount_id, $desde, CuentaCorrientePeriodoHelper::fecha(request()->query('hasta')), $type);
        }

        // Si es > 0 son todos los movimientos de una credit_accounts
        if ($cantidad_movimientos > 0) {
            $models = CurrentAcount::where('credit_account_id', $current_acount_id)
                                    ->orderBy('created_at', 'DESC')
                                    ->take($cantidad_movimientos);
        } else {
            $models = CurrentAcount::where('id', $current_acount_id)
                                    ->orderBy('created_at', 'DESC');
        }

        if ($type == 'details') {
            $models = $models->with('articles', 'sale.articles');
        }

        $models = $models->get();

        $models = $models->reverse()->values();

        $user_id = null;
        if (count($models) >= 1) {
            $user_id = $models[0]->user_id;
            
            if ($user_id) {
                
                $user = User::find($user_id);

                if ($user->cc_ultimas_arriba) {
                    $models = $models->reverse()->values();
                }
            }

        }

        $credit_account = CreditAccount::find($models[0]->credit_account_id);

        if (is_null($credit_account)) {
            abort(404);
        }

        new CurrentAcountPdf($credit_account, $models, $type);
    }

    /**
     * PDF de la cuenta corriente de un período (ver pdfFromModel()). Toma la cuenta del id de la
     * ruta y no del primer movimiento: un período puede no tener ninguno.
     *
     * @param  int          $credit_account_id
     * @param  string       $desde
     * @param  string|null  $hasta
     * @param  string       $type  'simple' o 'details'
     * @return void
     */
    protected function pdfDePeriodo($credit_account_id, $desde, $hasta, $type) {

        $credit_account = CreditAccount::find($credit_account_id);

        if (is_null($credit_account)) {
            abort(404);
        }

        $with = $type == 'details' ? ['articles', 'sale.articles'] : [];

        $models = CuentaCorrientePeriodoHelper::consultar($credit_account->id, $desde, $hasta, null, $with)['models'];

        if (!$models->count()) {
            abort(404, 'No hay movimientos en el período seleccionado.');
        }

        // El helper devuelve DESC; el PDF de siempre arma ASC y recién ahí respeta el orden del
        // usuario (cc_ultimas_arriba), tomado del dueño del primer movimiento.
        $models = $models->reverse()->values();

        $user = User::find($models[0]->user_id);

        if ($user && $user->cc_ultimas_arriba) {
            $models = $models->reverse()->values();
        }

        new CurrentAcountPdf($credit_account, $models, $type, ['desde' => $desde, 'hasta' => $hasta]);
    }

    // function pdfFromModel($credit_account_id, $cantidad_movimientos) {
    //     $credit_account = CreditAccount::find($credit_account_id);
    //     $models = CurrentAcount::where('credit_account_id', $credit_account_id)
    //                             ->orderBy('created_at', 'ASC')
    //                             ->take($cantidad_movimientos)
    //                             ->get();
                                
    //     new CurrentAcountPdf($credit_account, $models);
    // }


    // Se usa para un pago o nota de credito
    function pdf($id) {

        // Misión soporte-t241-m78: el PDF de un movimiento de un cliente no asignado al empleado limitado da 404.
        if (!AssignedClientsScopeHelper::can_see_current_acount($id)) {
            abort(404);
        }

        $model = CurrentAcount::find($id);

        if (is_null($model)) {
            abort(404);
        }

        if ($model->status == 'pago_from_client') {
            if (!is_null($model->client_id)) {
                $model_name = 'client';
            } else {
                $model_name = 'provider';
            }
            $pdf = new NewPagoPdf($model, $model_name);

        } else if ($model->status == 'nota_credito') {
           
            if (!is_null($model->afip_ticket)) {
                $pdf = new AfipTicketPdf($model);
            } else {
                $pdf = new NotaCreditoPdf($model);
                $pdf->printCurrentAcounts();
            }
        }
    }
}
