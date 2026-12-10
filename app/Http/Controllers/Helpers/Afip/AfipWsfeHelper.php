<?php 

namespace App\Http\Controllers\Helpers\Afip;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Helpers\AfipHelper;
use App\Http\Controllers\Helpers\Afip\AfipSolicitarCaeHelper;
use App\Http\Controllers\Helpers\Afip\AfipWSAAHelper;
use App\Http\Controllers\Helpers\Afip\AfipWsHelper;
use App\Http\Controllers\Helpers\Afip\CondicionIvaReceptorHelper;
use App\Http\Controllers\Helpers\SaleHelper;
use App\Http\Controllers\Helpers\UserHelper;
use App\Http\Controllers\Helpers\Utf8Helper;
use App\Http\Controllers\Helpers\currentAcount\CuentaCorrienteLock;
use App\Models\AfipError;
use App\Models\AfipObservation;
use App\Models\AfipTicket;
use App\Models\Afip\WSAA;
use App\Models\Afip\WSFE;
use App\Models\Afip\WSSRConstanciaInscripcion;
use App\Models\Article;
use App\Models\Sale;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class AfipWsfeHelper extends Controller
{

    public $sale;
    public $errors;
    public $observations;
    public $afip_fecha_emision;

    /**
     * Fecha (`Y-m-d`) que `solicitar_cae()` mandó a ARCA como `CbteFch` en el último pedido. Si ARCA
     * autoriza y no repite `CbteFch` en la respuesta, `update_afip_ticket()` guarda ésta (la que de
     * verdad se envió) y no la del momento de la respuesta, que puede ser otro día.
     *
     * @var string|null
     */
    protected $fecha_enviada_a_arca;
    public $monto_minimo_para_factura_de_credito = 1357480;

    /**
     * Código de ARCA `ValidacionDeToken`: la autenticación del pedido falló (token vencido, firma inválida o
     * el CUIT no figura en la lista de relaciones del certificado). ARCA lo contesta ANTES de procesar el
     * comprobante, así que un 600 de `FECAESolicitar` sin CAE prueba que ese pedido no autorizó nada.
     */
    const ARCA_AUTENTICACION_RECHAZADA = '600';

    /**
     * Código de ARCA «no existen datos en nuestros registros» de `FECompConsultar`. 🔴 Es AUSENCIA de datos,
     * no prueba de rechazo: ARCA puede seguir procesando un envío cuya respuesta se perdió. Nunca resuelve
     * un intento (decisión de Lucas, 20/11/2026).
     */
    const ARCA_SIN_DATOS = '602';

    /**
     * Prefijo de los `AfipError` que nacen de una consulta a ARCA. Permite reemplazar los de la consulta
     * anterior (no apilarlos) sin tocar jamás los errores de la emisión.
     */
    const PREFIJO_DE_CONSULTA = 'Consulta a ARCA: ';

    public $consulto_despues_de_error_en_emision = false;
    public $error_al_consultar_comprobante = false;

    /**
     * true cuando `consultar_comprobante()` encontro en ARCA un comprobante con el mismo numero y
     * el mismo total, pero se nego a adoptarlo porque es de otro receptor o ya lo tiene otra venta.
     * Los callers pueden usarlo para distinguir "no lo pudimos consultar" de "lo consultamos y es ajeno".
     */
    public $comprobante_recuperado_descartado = false;

    public function __construct($afip_ticket, $testing = null) {

        $this->afip_ticket = $afip_ticket;

        $this->testing = $testing;
        
        if (is_null($testing)) {
            $this->testing = !$afip_ticket->afip_information->afip_ticket_production;
        } 

        $this->init_wsfe();
    
    }

    function procesar() {

        $this->solicitar_cae();

        $this->check_guardad_cuenta_corriente_despues_de_facturar();

        return [
            'errors'            => $this->errors,
            'observations'      => $this->observations,
            'afip_ticket'       => $this->afip_ticket->afip_ticket,
        ];
    }

    function init_wsfe() {

        $this->wsfe = new WSFE([
            'testing'=> $this->testing, 
            'cuit_representada' => $this->afip_ticket->afip_information->cuit
        ]);

        $this->wsfe->setXmlTa(file_get_contents(TA_file));

    }

    function eliminar_errores() {
        AfipObservation::where('sale_id', $this->afip_ticket->id)
                                    ->delete();

        AfipError::where('sale_id', $this->afip_ticket->id)
                                    ->delete();
    }

    function consultar_comprobante() {

        if (
            !is_null($this->afip_ticket->cbte_tipo) 
            && !is_null($this->afip_ticket->cbte_numero) 
            && !is_null($this->afip_ticket->punto_venta)
        ) {

            $invoice = [
                'FeCompConsReq' => [
                    'CbteTipo'  => $this->afip_ticket->cbte_tipo,
                    'CbteNro'   => $this->afip_ticket->cbte_numero,
                    'PtoVta'    => $this->afip_ticket->punto_venta,
               ]
            ];

            $result = $this->wsfe->FECompConsultar($invoice);
            
            Log::info('consultar_comprobante:');

            // Las NC de factura de crédito (203/208/213) tampoco tienen sale_id.
            $from_sale = !in_array((int) $this->afip_ticket->cbte_tipo, TotalFacturadoDeVentaHelper::NOTAS, true);

            if (!$result['hubo_un_error']) {

                $afip_result = (array)$result['result'];
                Log::info($afip_result);

                Log::info('se consulto comprobante');

                if (isset($afip_result['FECompConsultarResult'])) {
                    Log::info((array)$afip_result['FECompConsultarResult']);

                    $this->afip_ticket->consultado = 1;
                    $this->afip_ticket->save();

                    if (isset($afip_result['FECompConsultarResult']->ResultGet)) {

                        $this->limpiar_errores();

                        $data = $afip_result['FECompConsultarResult']->ResultGet;

                        $total_a_facturar = null;
                        
                        if ($from_sale) {

                            /**
                             * Fuente de verdad: el ImpTotal EXACTO que se mando en FECAESolicitar,
                             * ya persistido por persist_importes_enviados(). Re-derivarlo desde la
                             * venta era justamente lo que hacia que un comprobante con importe
                             * personalizado (o con reparto por alicuota) cayera en el
                             * "NO se actualizo la info del comprobante".
                             *
                             * La re-derivacion queda solo para comprobantes viejos, anteriores a
                             * la persistencia del snapshot de importes.
                             */
                            if (!is_null($this->afip_ticket->imp_total_enviado)) {

                                $total_a_facturar = (float) $this->afip_ticket->imp_total_enviado;

                            } else {

                                $total_a_facturar = $this->afip_ticket->sale->total;

                                if ($this->afip_ticket->facturar_importe_personalizado) {

                                    $total_a_facturar = $this->afip_ticket->facturar_importe_personalizado;

                                } else if (
                                    $this->afip_ticket->sale->moneda_id == 2
                                    && !is_null($this->afip_ticket->sale->valor_dolar)
                                    && (float)$this->afip_ticket->sale->valor_dolar > 0
                                ) {
                                    $total_a_facturar *= (float)$this->afip_ticket->sale->valor_dolar;
                                }
                            }

                            Log::info('total_a_facturar:');
                            Log::info($total_a_facturar);

                            Log::info('$data->ImpTotal:');
                            Log::info($data->ImpTotal);

                            Log::info($data->ImpTotal == $total_a_facturar);
                            Log::info($data->PtoVta == $this->afip_ticket->punto_venta);
                            Log::info($data->CbteTipo == $this->afip_ticket->cbte_tipo);
                        } 


                        $coincide_con_el_ticket = (
                            $data->PtoVta == $this->afip_ticket->punto_venta
                            && $data->CbteTipo == $this->afip_ticket->cbte_tipo
                            && (
                                !$from_sale
                                // Comparacion con tolerancia: ImpTotal viene de SOAP como float y
                                // imp_total_enviado sale de la base como string ("12100.00").
                                || abs((float) $data->ImpTotal - (float) $total_a_facturar) < 0.01
                            )
                        );

                        /**
                         * Coincidir en punto de venta, tipo y total NO alcanza para decir que el
                         * comprobante es de esta venta: dos ventas del mismo importe comparten
                         * esos tres datos (Ferretotal, 29/9/2026: dos ventas de $147.500 quedaron
                         * con el mismo 0005-19099 y el mismo CAE). Se valida ademas el receptor y
                         * que el numero no lo tenga ya otro ticket vivo.
                         */
                        $motivo_ajeno = null;

                        if ($coincide_con_el_ticket) {
                            $motivo_ajeno = $this->motivo_de_comprobante_ajeno($data, $from_sale);
                        }

                        if ($coincide_con_el_ticket && !is_null($motivo_ajeno)) {

                            $this->descartar_comprobante_ajeno($data, $motivo_ajeno);

                        } else if ($coincide_con_el_ticket) {

                            $campos = [
                                'cbte_letra'        => AfipWsHelper::getTipoLetra($data->CbteTipo),
                                'importe_total'     => $data->ImpTotal,
                                'moneda_id'         => $data->MonId,
                                'resultado'         => $data->Resultado,
                                // 'concepto'          => $data->FECAESolicitarResult->FeDetResp->FECAEDetResponse->Concepto,
                                // 'cuit_cliente'      => $data->FECAESolicitarResult->FeDetResp->FECAEDetResponse->DocNro,
                                'cae'               => $data->CodAutorizacion,
                                'cae_expired_at'    => $data->FchVto,
                                'request'           => $result['request'],
                                'response'          => $result['response'],
                            ];

                            /*
                             * Misión iva-posicion-fiscal-pv: el comprobante que ARCA devuelve trae su
                             * fecha de emisión (`CbteFch`, Ymd). Si el ticket no tenía `afip_fecha_emision`
                             * se la guarda; si ya tenía una (la que eligió el usuario) NO se toca: la
                             * firma fiscal del intento la incluye y la conciliación compara contra ella.
                             */
                            $fecha_consultada = $this->fecha_de_cbte_fch(isset($data->CbteFch) ? $data->CbteFch : null);

                            if (is_null($this->afip_ticket->afip_fecha_emision) && !is_null($fecha_consultada)) {
                                $campos['afip_fecha_emision'] = $fecha_consultada;
                            }

                            $importe_iva = $this->importe_iva_de_la_consulta($data);

                            if (!is_null($importe_iva)) {
                                $campos['importe_iva'] = $importe_iva;
                            }

                            $this->guardar_respuesta_de_consulta($campos, $from_sale, $total_a_facturar);
                            Log::info('se actualizo la info del comprobante');

                            if ($from_sale) {

                                /**
                                 * La ganancia depende del IVA declarado, que recien acaba de quedar
                                 * escrito en el ticket. En el camino "error de red al emitir" ya la
                                 * recalcula `MakeAfipTicket::recalcular_ganancia_facturada()` cuando
                                 * vuelve `procesar()`, asi que ahi NO se repite; en la consulta
                                 * manual (`AfipTicketController::consultar_comprobante`) nadie mas
                                 * lo hace y la venta se quedaba con la ganancia de antes del CAE.
                                 */
                                if (!$this->consulto_despues_de_error_en_emision) {
                                    $this->recalcular_ganancia_de_la_venta();
                                }

                                /**
                                 * Igual que en `solicitar_cae()`: con la factura recuperada, los otros
                                 * intentos de esta venta que se puede probar que nunca se autorizaron
                                 * salen de Alertas. Cubre los dos caminos que llegan aca: la consulta
                                 * manual y la automatica despues de un error de red al emitir. Primero
                                 * se restaura el ticket si quedo borrado: tiene CAE.
                                 */
                                IntentosDeFacturaFallidosHelper::restaurar_si_quedo_borrado($this->afip_ticket);
                                IntentosDeFacturaFallidosHelper::descartar_superados($this->afip_ticket);
                            }

                        } else {
                            Log::info('NO se actualizo la info del comprobante');
                        }

                    } else if (isset($afip_result['FECompConsultarResult']->Errors)) {
                        Log::info('Entro en errors:');
                        Log::info((array)$afip_result['FECompConsultarResult']->Errors);
                        $this->error_al_consultar_comprobante = true;
                        $this->informar_consulta_sin_comprobante($afip_result['FECompConsultarResult']->Errors, $result);
                    }
                } 

            } else {

                Log::info('Hubo un error a consultar comprobante');

                Log::info((array)$result);

                $this->afip_ticket->update([
                    'request'           => $result['request'],
                    'response'          => $result['response'],
                ]);

                $this->save_error($result);
            }
        }
    }

    /**
     * Informa al usuario lo que ARCA contestó al consultar un intento que no devolvió ningún comprobante
     * (`Errors` en vez de `ResultGet`): deja un `AfipError` por cada error de ARCA, con el XML de la consulta
     * como evidencia propia.
     *
     * 🔴 NUNCA escribe `resultado`, `request` ni `response` del ticket, ni con un 602 («no existen datos»):
     * es AUSENCIA de datos, no prueba de rechazo. ARCA puede estar todavía procesando un envío cuya respuesta
     * se perdió; marcarlo rechazado dejaría borrar o reemitir una factura que después se autoriza (dos
     * facturas para la misma venta). Un intento incierto sólo sale de ese estado con una respuesta firme de
     * ARCA (un CAE al consultar, o el 600 de la emisión en `checkErrors()`), nunca por tiempo, por consulta
     * manual ni por ambiente. Lucas lo aprobó así el 20/11/2026.
     *
     * Sólo informa sobre un intento incierto de factura: no toca tickets con CAE, ya resueltos (`A`/`R`) ni
     * notas de crédito. Reemplaza los mensajes de la consulta anterior para no apilarlos.
     *
     * @param  mixed $errores Nodo `FECompConsultarResult->Errors` (un `Err` o varios).
     * @param  array $result  Envoltorio de `WS::__call()` (request/response de la consulta).
     * @return void
     */
    protected function informar_consulta_sin_comprobante($errores, $result)
    {
        $ticket = AfipTicket::find($this->afip_ticket->id);

        if (is_null($ticket)
            || !empty($ticket->cae)
            || in_array($ticket->resultado, ['A', 'R'], true)
            || !empty($ticket->nota_credito_id)
            || !empty($ticket->sale_nota_credito_id)
            || in_array((int) $ticket->cbte_tipo, TotalFacturadoDeVentaHelper::NOTAS, true)
        ) {
            return;
        }

        $lista = $this->errores_de_arca($errores);

        if (count($lista) === 0) {
            return;
        }

        // Sólo los mensajes de consultas anteriores: los errores de la emisión no se tocan.
        AfipError::where('afip_ticket_id', $ticket->id)
                    ->where('message', 'like', self::PREFIJO_DE_CONSULTA.'%')
                    ->delete();

        foreach ($lista as $error) {

            if ((string) $error['Code'] === self::ARCA_SIN_DATOS) {

                $mensaje = 'ARCA todavía no informa este comprobante (código '.$error['Code'].': '.$error['Msg'].'). '
                    .'Eso no confirma que haya sido rechazado: ARCA puede seguir procesándolo. '
                    .'No lo elimines ni vuelvas a emitir: volvé a consultarlo más tarde o pedí ayuda a soporte.';

            } else {

                $mensaje = 'ARCA respondió el código '.$error['Code'].': '.$error['Msg'].'. '
                    .'El intento sigue pendiente de verificación: no lo elimines ni vuelvas a emitir hasta poder consultarlo.';
            }

            AfipError::create([
                'sale_id'           => $ticket->sale_id,
                'afip_ticket_id'    => $ticket->id,
                'code'              => $error['Code'],
                'message'           => self::PREFIJO_DE_CONSULTA.$mensaje,
                'request'           => isset($result['request']) ? $result['request'] : null,
                'response'          => isset($result['response']) ? $result['response'] : null,
            ]);
        }
    }

    /**
     * Normaliza los errores de ARCA a una lista de `['Code' => ..., 'Msg' => ...]` en UTF-8.
     *
     * El nodo `Errors` trae UN `Err` (objeto) o VARIOS (lista de objetos), y `Utf8Helper::convertir_utf8()`
     * lo vuelve array: leerlo siempre como un solo error rompía con «Undefined index: Code» apenas ARCA
     * devolvía dos (el intento quedaba incierto, trabado). `AfipNotaCreditoHelper::lista_de_arca_en_utf8()`
     * resuelve lo mismo; se replica acá para no tocar el circuito de notas de crédito.
     *
     * @param  mixed $nodo Nodo `Errors` (con o sin la clave `Err`), objeto o array; null si no hay.
     * @return array<int,array> Lista de errores; vacía si no hay ninguno legible.
     */
    protected function errores_de_arca($nodo)
    {
        if (is_null($nodo)) {
            return [];
        }

        $nodo = Utf8Helper::convertir_utf8($nodo);

        if (!is_array($nodo)) {
            return [];
        }

        if (isset($nodo['Err'])) {
            $nodo = $nodo['Err'];
        }

        // Un solo error: viene como {Code, Msg}. Varios: lista de {Code, Msg}.
        if (isset($nodo['Code']) || isset($nodo['Msg'])) {
            $nodo = [$nodo];
        }

        $lista = [];

        foreach ((array) $nodo as $error) {

            $error = (array) $error;

            if (isset($error['Code']) || isset($error['Msg'])) {
                $lista[] = [
                    'Code' => isset($error['Code']) ? $error['Code'] : '',
                    'Msg'  => isset($error['Msg']) ? $error['Msg'] : '',
                ];
            }
        }

        return $lista;
    }

    /**
     * Marca el intento como rechazado (`R`) cuando ARCA contestó `FECAESolicitar` con un 600 de
     * autenticación, y sólo si hay prueba firme de que ESE pedido no se procesó:
     *
     *  - respuesta real de ARCA (este método sólo corre desde `checkErrors()`, que no se llama ante un
     *    SoapFault ni un corte de red) con un 600 entre los `Err`;
     *  - la respuesta NO trae CAE ni `Resultado = 'A'`;
     *  - es una factura (no nota de crédito: las NC reutilizan el ticket) y el número y tipo que viajaron
     *    en el pedido de esta corrida son los del ticket;
     *  - el `UPDATE` repite esas condiciones en la base, así que un CAE, una NC o un cambio concurrente
     *    del ticket nunca se pisan (mismo patrón que `IntentosDeFacturaFallidosHelper::descartar_con_resultado()`).
     *
     * Un intento de factura WSFE se envía una sola vez (reemitir crea un ticket nuevo y la conciliación
     * sólo consulta), por eso un 600 de autenticación, que ARCA contesta antes de procesar, prueba que ese
     * número no se autorizó. Guarda el request/response de ESTA emisión en el ticket: es su evidencia.
     *
     * @param  mixed $afip_result Respuesta deserializada de `FECAESolicitar`.
     * @param  array $result      Envoltorio de `WS::__call()` (request/response de la emisión).
     * @param  array $lista       Errores ya normalizados por `errores_de_arca()`.
     * @return bool true si el intento quedó rechazado.
     */
    protected function rechazar_si_arca_no_proceso_el_pedido($afip_result, $result, $lista)
    {
        $hay_600 = false;

        foreach ($lista as $error) {
            if ((string) $error['Code'] === self::ARCA_AUTENTICACION_RECHAZADA) {
                $hay_600 = true;
            }
        }

        // Sin la prueba de identidad (número y tipo enviados en esta corrida) no se rechaza nada.
        if (!$hay_600 || !isset($this->comprobante_numero) || !isset($this->comprobante_tipo)) {
            return false;
        }

        if (in_array((int) $this->comprobante_tipo, TotalFacturadoDeVentaHelper::NOTAS, true)) {
            return false;
        }

        // 🔴 Cualquier señal de autorización en la respuesta (CAE, o `Resultado = 'A'` en la cabecera O en el
        // detalle) deja el intento incierto: ver `respuesta_trae_autorizacion()`.
        if ($this->respuesta_trae_autorizacion($afip_result)) {
            return false;
        }

        $filas = AfipTicket::where('id', $this->afip_ticket->id)
                            ->where('cbte_numero', $this->comprobante_numero)
                            ->where('cbte_tipo', $this->comprobante_tipo)
                            ->where(function ($q) {
                                $q->whereNull('cae')
                                  ->orWhere('cae', '');
                            })
                            ->whereNull('nota_credito_id')
                            ->whereNull('sale_nota_credito_id')
                            ->where(function ($q) {
                                $q->whereNull('resultado')
                                  ->orWhere('resultado', '!=', 'A');
                            })
                            ->update([
                                'resultado' => 'R',
                                'request'   => $result['request'],
                                'response'  => $result['response'],
                            ]);

        if ($filas < 1) {
            return false;
        }

        // El ticket en memoria tiene que reflejar lo que quedó en la base.
        $this->afip_ticket->refresh();

        return true;
    }

    /**
     * Indica si la respuesta de `FECAESolicitar` trae ALGUNA señal de que ARCA autorizó el comprobante:
     * un `CAE` no vacío o un `Resultado = 'A'`, en la cabecera o en el detalle.
     *
     * 🔴 Mirar sólo la cabecera dejaba rechazar una respuesta contradictoria (600 +
     * `FECAEDetResponse->Resultado = 'A'` sin CAE) y habilitaba borrar/reemitir un comprobante que ARCA dice
     * haber autorizado. Se recorre todo el árbol porque SoapClient entrega `FECAEDetResponse` como nodo único o
     * como lista, y `FeDetResp` puede venir como lista. No lo simplifiques a `->FeCabResp->Resultado`.
     *
     * No tiene estado: decide sólo con la respuesta que recibe, así que `checkErrors()` y
     * `update_afip_ticket()` llegan a la misma conclusión sobre la misma respuesta.
     *
     * @param  mixed $afip_result Respuesta deserializada de `FECAESolicitar` (con `FECAESolicitarResult`).
     * @return bool true si la respuesta trae CAE o `Resultado = 'A'`.
     */
    protected function respuesta_trae_autorizacion($afip_result)
    {
        $respuesta = $afip_result->FECAESolicitarResult;

        $cabecera = json_decode(json_encode(isset($respuesta->FeCabResp) ? $respuesta->FeCabResp : null), true);

        $detalle = json_decode(json_encode(isset($respuesta->FeDetResp) ? $respuesta->FeDetResp : null), true);

        $trae_autorizacion = false;

        foreach ([$cabecera, $detalle] as $nodo) {
            if (is_array($nodo)) {
                array_walk_recursive($nodo, function ($valor, $clave) use (&$trae_autorizacion) {
                    if ($clave === 'CAE' && trim((string) $valor) !== '') {
                        $trae_autorizacion = true;
                    }
                    if ($clave === 'Resultado' && strtoupper(trim((string) $valor)) === 'A') {
                        $trae_autorizacion = true;
                    }
                });
            }
        }

        return $trae_autorizacion;
    }

    /**
     * Indica si la respuesta de `FECAESolicitar` es contradictoria: trae un 600 de autenticación entre los
     * `Err` Y a la vez una señal de autorización (CAE o `Resultado = 'A'`).
     *
     * `checkErrors()` ya no marca `R` en ese caso, pero `update_afip_ticket()` escribe después, con sólo la
     * cabecera en `R`. Con este método esa segunda escritura se salta y el intento sigue incierto (protegido
     * contra el borrado y la reemisión) hasta que una consulta posterior informe el CAE. No tiene estado y no
     * adopta el CAE contradictorio.
     *
     * @param  mixed $afip_result Respuesta deserializada de `FECAESolicitar` (con `FECAESolicitarResult`).
     * @return bool true si hay un 600 y además una señal de autorización.
     */
    protected function autorizacion_incierta_con_600($afip_result)
    {
        $errores = isset($afip_result->FECAESolicitarResult->Errors) ? $afip_result->FECAESolicitarResult->Errors : null;

        $hay_600 = false;

        foreach ($this->errores_de_arca($errores) as $error) {
            if ((string) $error['Code'] === self::ARCA_AUTENTICACION_RECHAZADA) {
                $hay_600 = true;
            }
        }

        return $hay_600 && $this->respuesta_trae_autorizacion($afip_result);
    }

    /**
     * Motivo por el que el comprobante que devolvio ARCA NO puede adoptarse para este ticket, o null
     * si se puede adoptar.
     *
     * ─── Por que existe ───────────────────────────────────────────────────────────────────────
     *
     * `consultar_comprobante()` adoptaba lo que ARCA contestara para (punto de venta, tipo, numero)
     * con solo que el total coincidiera. Si otra venta del mismo importe habia quedado con ese
     * numero (numeracion pisada por una emision paralela o un reintento), la consulta le devolvia a
     * la segunda venta el CAE de la primera: mismo 0005-19099 y mismo CAE en dos ventas de
     * $147.500 (Ferretotal, 29/9/2026). Fiscalmente esa segunda venta quedaba facturada a un
     * receptor que no era el suyo.
     *
     * ─── Que se valida ────────────────────────────────────────────────────────────────────────
     *
     *  1. **Receptor** (solo facturas): el `DocTipo`/`DocNro` que ARCA tiene asentados contra los
     *     que se le mandan por esta venta (`AfipSolicitarCaeHelper::get_doc_client()`, "NR" es
     *     tipo 99 y numero 0). Se comparan como digitos. Si la respuesta no trae el dato (las
     *     respuestas transcriptas viejas), no se valida ese punto.
     *  2. **Unicidad**: que ningun OTRO `afip_tickets` vivo (el modelo usa SoftDeletes: un ticket
     *     borrado no cuenta) tenga ya ese numero de comprobante con CAE, ni ese mismo CAE. Rige
     *     tambien para las notas de credito.
     *
     * @param  mixed $data Nodo `FECompConsultarResult->ResultGet` de la respuesta de ARCA.
     * @param  bool  $from_sale true si el ticket es una factura, false si es una nota de credito.
     * @return string|null
     */
    protected function motivo_de_comprobante_ajeno($data, $from_sale)
    {
        if ($from_sale && isset($data->DocNro) && isset($data->DocTipo) && $this->afip_ticket->sale) {

            // Con un tercero, ARCA tiene registrado el documento del tercero (foto del ticket), no el del cliente.
            $esperado = InvoiceRecipientHelper::document_for($this->afip_ticket, $this->afip_ticket->sale);

            $doc_nro_esperado = $esperado['doc_client'] == 'NR' ? '0' : $this->solo_digitos($esperado['doc_client']);
            $doc_nro_arca     = $this->solo_digitos($data->DocNro);

            if (
                (string) $data->DocTipo !== (string) $esperado['doc_type']
                || ltrim($doc_nro_arca, '0') !== ltrim($doc_nro_esperado, '0')
            ) {
                return 'El comprobante N° '.$this->afip_ticket->cbte_numero.' de ARCA pertenece a otro receptor '
                    .'(documento '.$data->DocTipo.' '.$doc_nro_arca.'); no se asoció a esta venta.';
            }
        }

        $otros = AfipTicket::where('id', '!=', $this->afip_ticket->id)
                            ->whereNotNull('cae')
                            ->where('cae', '!=', '');

        if (is_null($this->afip_ticket->afip_information_id)) {
            $otros->whereNull('afip_information_id');
        } else {
            $otros->where('afip_information_id', $this->afip_ticket->afip_information_id);
        }

        $mismo_numero = (clone $otros)
                            ->where('punto_venta', $this->afip_ticket->punto_venta)
                            ->where('cbte_tipo', $this->afip_ticket->cbte_tipo)
                            ->where('cbte_numero', $this->afip_ticket->cbte_numero)
                            ->first();

        $mismo_cae = null;

        if (isset($data->CodAutorizacion) && (string) $data->CodAutorizacion !== '') {
            $mismo_cae = (clone $otros)->where('cae', (string) $data->CodAutorizacion)->first();
        }

        $otro = !is_null($mismo_numero) ? $mismo_numero : $mismo_cae;

        if (!is_null($otro)) {
            $venta_ajena = !is_null($otro->sale_id) ? $otro->sale_id : $otro->sale_nota_credito_id;

            return 'El comprobante N° '.$this->afip_ticket->cbte_numero.' de ARCA ya pertenece a otra venta (N° de venta '
                .$venta_ajena.'); no se asoció a esta venta.';
        }

        return null;
    }

    /**
     * Deja registrado que un comprobante recuperado por consulta se descarto por ser ajeno: no se
     * escribe ni el CAE ni el resultado, se loguea con las dos ventas y se crea un `AfipError` para
     * que el usuario lo vea en la venta en vez de un ticket que "no pasa nada".
     *
     * @param  mixed  $data   Nodo `ResultGet` de ARCA.
     * @param  string $motivo Mensaje en español ya armado por `motivo_de_comprobante_ajeno()`.
     * @return void
     */
    protected function descartar_comprobante_ajeno($data, $motivo)
    {
        $this->comprobante_recuperado_descartado = true;

        $sale_id = !is_null($this->afip_ticket->sale_id)
                    ? $this->afip_ticket->sale_id
                    : $this->afip_ticket->sale_nota_credito_id;

        Log::warning('consultar_comprobante: comprobante descartado, no se adopta. '.$motivo.' Ticket '
            .$this->afip_ticket->id.', venta '.$sale_id.', CAE de ARCA '
            .(isset($data->CodAutorizacion) ? $data->CodAutorizacion : '-'));

        AfipError::create([
            'message'           => $motivo,
            'code'              => 'Comprobante ajeno',
            'afip_ticket_id'    => $this->afip_ticket->id,
            'sale_id'           => $sale_id,
        ]);
    }

    /**
     * Consultar dos veces debe reparar IVA/ganancia, pero no sumar dos veces el mismo CAE.
     * La lectura fresca y las dos escrituras son atómicas; la llamada SOAP ya terminó afuera.
     */
    private function guardar_respuesta_de_consulta(array $campos, bool $desde_venta, $importe): void
    {
        $venta_id = $this->afip_ticket->sale_id ?: $this->afip_ticket->sale_nota_credito_id;
        $analisis = null;
        CandadoDeFacturaHelper::ventas($venta_id ? [$venta_id] : [], function () use ($campos, $desde_venta, $importe, $venta_id, &$analisis) {
            DB::transaction(function () use ($campos, $desde_venta, $importe, $venta_id, &$analisis) {
                $venta = $venta_id ? Sale::where('id', $venta_id)->lockForUpdate()->first() : null;
                $actual = AfipTicket::withTrashed()->where('id', $this->afip_ticket->id)->lockForUpdate()->first();
                if (!$actual || (int) $actual->sale_id !== (int) $this->afip_ticket->sale_id
                    || (int) $actual->sale_nota_credito_id !== (int) $this->afip_ticket->sale_nota_credito_id) {
                    FacturaDeVentaHelper::rechazar('El vínculo del comprobante cambió durante la consulta. Volvé a abrir la venta y revisá sus comprobantes antes de consultar.');
                }
                $ya_tenia_cae = IntentosDeFacturaFallidosHelper::tiene_cae($actual);
                // Una respuesta nueva no puede borrar ni reemplazar la autorización ya asentada.
                if ($ya_tenia_cae && (trim((string) $actual->cae) !== trim((string) ($campos['cae'] ?? ''))
                    || ($campos['resultado'] ?? null) !== 'A')) {
                    FacturaDeVentaHelper::rechazar('El comprobante consultado no coincide con el CAE ya registrado. No se cambió su autorización ni el saldo de la venta.');
                }
                $actual->update($campos);
                if ($venta) {
                    $actual->setRelation('sale', $venta);
                    if (IntentosDeFacturaFallidosHelper::tiene_cae($actual)) {
                        IntentosDeFacturaFallidosHelper::restaurar_si_quedo_borrado($actual);
                        $analisis = AfipWsHelper::update_sale_total_facturado($actual, $importe, !$ya_tenia_cae);
                    }
                }
                $this->afip_ticket = $actual;
            });
        });
        // Después de confirmar el CAE: el mensaje de revisión nunca revierte evidencia fiscal.
        if ($analisis !== null && !$this->consulto_despues_de_error_en_emision) {
            TotalFacturadoDeVentaHelper::exigir_verificable($analisis);
        }
    }

    /**
     * Recarga la venta del ticket y recalcula `sales.ganancia` (y la de sus consolidadas, si es una
     * consolidacion de facturacion). Se recarga en vez de usar la
     * instancia de la relacion para no guardar columnas viejas (mismo criterio que
     * `MakeAfipTicket::recalcular_ganancia_facturada()`).
     *
     * @return void
     */
    protected function recalcular_ganancia_de_la_venta()
    {
        $venta = Sale::find($this->afip_ticket->sale_id);

        if (is_null($venta)) {
            return;
        }

        SaleHelper::set_sale_ganancia($venta);

        /**
         * Igual que `MakeAfipTicket::recalcular_ganancia_facturada()`: si la venta es una
         * consolidacion de facturacion, el comprobante es el de TODAS las ventas que contiene y sus
         * ganancias tambien quedaron viejas. Se replica el bucle chico en vez de exponer el metodo
         * privado de MakeAfipTicket, para no tocar el camino de emision.
         */
        if ($venta->is_consolidacion_facturacion) {
            $consolidadas = Sale::where('consolidacion_facturacion_id', $venta->id)->get();

            foreach ($consolidadas as $consolidada) {
                SaleHelper::set_sale_ganancia($consolidada);
            }
        }
    }

    /**
     * Deja solo los digitos de un numero de documento (ARCA lo devuelve numerico; el sistema lo
     * guarda como texto, a veces con guiones).
     *
     * @param  mixed $valor
     * @return string
     */
    protected function solo_digitos($valor)
    {
        if (is_float($valor)) {
            $valor = sprintf('%.0f', $valor);
        }

        return preg_replace('/\D/', '', (string) $valor);
    }

    /**
     * 🔴 El `importe_iva` que corresponde escribir junto con el `resultado` en `consultar_comprobante()`,
     * o null cuando no hay ningun valor confiable y por lo tanto NO hay que tocar la columna.
     *
     * ─── Por que existe ───────────────────────────────────────────────────────────────────────
     *
     * `AfipWsfeHelper` escribe `afip_tickets.resultado` en DOS lugares vivos, no en uno:
     * `update_afip_ticket()` (la emision normal), que siempre escribio tambien `importe_iva`, y
     * `consultar_comprobante()`, que hasta el 17/9/2026 escribia `resultado = 'A'` y dejaba
     * `importe_iva` en NULL.
     *
     * Y a `consultar_comprobante()` se llega solo, no es un camino raro: ante un error de RED al
     * emitir, `solicitar_cae()` lo dispara para recuperar el CAE que puede haber quedado autorizado
     * en ARCA, y si lo recupera hace `return` tratandolo como exito. Tambien se llega a mano desde
     * `AfipTicketController::consultar_comprobante()`. Los dos son caminos de Responsable Inscripto,
     * que es justamente donde el IVA no es cero.
     *
     * Antes de la mision saneo-ganancia-ventas eso era inocuo. Ahora no: `IvaDeVentaHelper` cuenta un
     * comprobante autorizado sin `importe_iva` como `sin_medir`, `SaleHelper::calcular_ganancia()`
     * devuelve null para esa venta y `sales.ganancia` queda en NULL **para siempre** —la misma
     * ventana que la Factura E tenia por `AfipFexHelper` y que se cerro en esta misma rama—. La
     * invariante que se restituye es la que `update_afip_ticket()` ya cumplia: **el resultado y el
     * IVA se persisten en el MISMO `update()`**.
     *
     * ─── De donde sale el valor, en este orden ────────────────────────────────────────────────
     *
     *  1. **`ResultGet->ImpIVA` de la respuesta de ARCA.** Es el mejor dato posible: no es lo que
     *     nosotros calculamos, es lo que el organismo dice que tiene asentado ese comprobante. Y
     *     sirve para CUALQUIER comprobante, por viejo que sea — que es lo que convierte a este
     *     metodo en la via de recuperacion de los comprobantes que hoy tienen la columna en NULL.
     *  2. **`afip_tickets.imp_iva_enviado`**, el snapshot exacto de lo que se mando en
     *     `FECAESolicitar`. `persist_importes_enviados()` lo escribe ANTES de la llamada que puede
     *     fallar, asi que en el camino "error de red al emitir" siempre esta poblado. Pero la
     *     columna existe recien desde la migracion `2026_04_06_130000`: en un ticket anterior a esa
     *     fecha esta en NULL, y por eso no puede ser la fuente primaria.
     *  3. **Nada.** Se devuelve null y la columna queda como estaba. Escribir un NULL encima, o
     *     peor, un numero estimado, es lo unico que no vale: lo que este metodo arregla no es que
     *     el dato falte, es que faltara PUDIENDO saberse.
     *
     * No se filtra por `resultado`: si ARCA contesta el comprobante, el IVA que informa es el de ese
     * comprobante. `IvaDeVentaHelper` ya descarta lo que no esta autorizado.
     *
     * @param  mixed $data Nodo `FECompConsultarResult->ResultGet` de la respuesta de ARCA.
     * @return float|null
     */
    protected function importe_iva_de_la_consulta($data)
    {
        if (isset($data->ImpIVA) && is_numeric($data->ImpIVA)) {
            return (float) $data->ImpIVA;
        }

        if (!is_null($this->afip_ticket->imp_iva_enviado)) {
            return (float) $this->afip_ticket->imp_iva_enviado;
        }

        return null;
    }

    function solicitar_cae() {

        Log::info('solicitar_cae');


        // Receptor: el tercero de la foto del ticket si se facturó a un tercero; si no, el cliente (get_doc_client).
        $res = InvoiceRecipientHelper::document_for($this->afip_ticket, $this->afip_ticket->sale);

        $this->doc_client   = $res['doc_client'];
        $this->doc_type     = $res['doc_type'];

        $ok = $this->set_numero_comprobante();

        if (!$ok) return;

        /**
         * Con numero, este ticket va a ARCA: si otra emision de la misma venta lo descarto "sin
         * numero" mientras estaba en vuelo, se restaura ahora, antes de mandarlo. Salga autorizado,
         * rechazado o sin respuesta, tiene que quedar visible (ver el helper).
         */
        IntentosDeFacturaFallidosHelper::restaurar_si_va_a_arca($this->afip_ticket);

        $afip_helper = new AfipHelper($this->afip_ticket);
        $importes = $afip_helper->getImportes();

        Log::info('importes:');
        Log::info($importes);

        if ($importes['total'] <= 0) {
            $this->save_importe_0();
            return; 
        }

        $this->afip_ticket->total_a_facturar = $importes['total'];
        $this->afip_ticket->save();

        $moneda_id = 'PES';
        /*
         * El segundo parametro es lo que evita el error 10243 de ARCA ("Condicion IVA receptor no
         * valida para la clase de comprobante informado", excluyente: Resultado=R y no se emite).
         * Se pasa $this->comprobante_tipo porque es EXACTAMENTE la variable que viaja como CbteTipo
         * unas lineas mas abajo, ya resuelta por set_numero_comprobante() -que corre mas arriba, antes
         * de armar el $invoice-. Ese mismo metodo copia el valor a $this->afip_ticket->cbte_tipo y lo
         * guarda, asi que a esta altura las dos formas valen lo mismo: se usa la variable directa, que
         * es la que no depende de que el save() haya ocurrido. Lo que NO sirve es el
         * afip_tipo_comprobante_id: ese es el id de la tabla afip_tipo_comprobantes, no el codigo de
         * ARCA.
         */
        $iva_receptor = InvoiceRecipientHelper::iva_receptor_for($this->afip_ticket, $this->afip_ticket->sale, $this->comprobante_tipo);

        $afip_fecha_emision = !is_null($this->afip_ticket->afip_fecha_emision) ? Carbon::parse($this->afip_ticket->afip_fecha_emision)->format('Ymd') : date('Ymd');

        // Se recuerda la fecha enviada (Y-m-d) para `update_afip_ticket()`, por si la respuesta no trae `CbteFch`.
        $this->fecha_enviada_a_arca = Carbon::createFromFormat('Ymd', $afip_fecha_emision)->format('Y-m-d');

        Log::info('afip_fecha_emision');
        Log::info($afip_fecha_emision);

        $invoice = [
            'FeCAEReq' => [
                'FeCabReq' => [
                    'CantReg'      => 1,
                    'CbteTipo'     => $this->comprobante_tipo,                   
                    'PtoVta'       => $this->afip_ticket->afip_information->punto_venta,
                ],
                'FeDetReq' => [
                    'FECAEDetRequest' => [
                        'Concepto'     => 1,                
                        'DocTipo'      => $this->doc_type,           
                        'DocNro'       => $this->doc_client,
                        'CbteDesde'    => $this->comprobante_numero,
                        'CbteHasta'    => $this->comprobante_numero,
                        'CbteFch'      => $afip_fecha_emision,
                        'ImpTotal'     => $importes['total'],
                        'ImpTotConc'   => $importes['neto_no_gravado'],
                        'ImpNeto'      => $importes['gravado'],
                        'ImpOpEx'      => $importes['exento'],
                        'ImpIVA'       => $importes['iva'],
                        'ImpTrib'      => 0,
                        'MonId'        => $moneda_id,
                        'MonCotiz'     => 1,
                        'Opcionales'   => $this->getOpcionales(),
                        'CondicionIVAReceptorId'    => $iva_receptor,
                    ]
                ]
            ]
        ];
        
        if (!is_null($this->FchVtoPago())) {
            $invoice['FeCAEReq']['FeDetReq']['FECAEDetRequest']['FchVtoPago'] = $this->FchVtoPago();
        }

        // Si es Responsable inscripto se agregan los importes del IVA
        if ($this->afip_ticket->afip_information->iva_condition->name == 'Responsable inscripto') {
        // if ($this->afip_ticket->afip_information->iva_condition->name == 'Responsable inscripto' && $importes['iva'] > 0) {
            $ivas = [];
            foreach ($importes['ivas'] as $iva) {
                if ($iva['BaseImp'] > 0) {
                    $ivas[] = [
                        'Id'      => $iva['Id'],
                        'BaseImp' => $iva['BaseImp'],
                        'Importe' => $iva['Importe'],
                    ];
                }
            }
            $invoice['FeCAEReq']['FeDetReq']['FECAEDetRequest']['Iva'] = $ivas;
        }

        /**
         * Persistimos snapshot de importes enviados para reutilizar en impresión de comprobante
         * sin volver a calcular montos.
         */
        $this->persist_importes_enviados($importes, $invoice);
        
        Log::info('invoice:');
        Log::info((array)$invoice);

        // Se visualiza el resultado con el CAE correspondiente al comprobante.
        $result = $this->wsfe->FECAESolicitar($invoice);
        

        if (!$result['hubo_un_error']) {
            Log::info('Resultado:');
            Log::info((array)$result);

            $afip_result = $result['result'];

            $this->checkObservations($afip_result, $result);

            $this->checkErrors($afip_result, $result);

            $ya_tenia_cae = IntentosDeFacturaFallidosHelper::tiene_cae($this->afip_ticket->fresh());
            $this->update_afip_ticket($afip_result, $importes, $moneda_id, $result);
            
            if ($this->afip_ticket->resultado == 'A') {

                IntentosDeFacturaFallidosHelper::restaurar_si_quedo_borrado($this->afip_ticket);
                AfipWsHelper::update_sale_total_facturado($this->afip_ticket, $importes['total'], !$ya_tenia_cae);

                /**
                 * La venta ya quedo facturada: los intentos anteriores que se puede PROBAR que nunca
                 * se autorizaron (sin numero, mismo numero o rechazados) dejan de tenerla en Alertas.
                 * Antes, si este mismo ticket quedo borrado por otra emision de la venta mientras
                 * estaba en vuelo, se restaura: un comprobante con CAE nunca queda borrado.
                 * Ninguno de los dos tira: si fallan, la emision sigue siendo un exito (ver el helper).
                 */
                IntentosDeFacturaFallidosHelper::restaurar_si_quedo_borrado($this->afip_ticket);
                IntentosDeFacturaFallidosHelper::descartar_superados($this->afip_ticket);
            }

        } else {
            Log::info('HUBO UN ERROR:');
            Log::info((array)$result);

            $this->afip_ticket->update([
                'request'           => $result['request'],
                'response'          => $result['response'],
            ]);

            // Si fue un error de red, puede haber quedado autorizado en AFIP aunque no recibimos respuesta.
            $error_message = isset($result['error']) ? $result['error'] : null;

            if (
                !$this->consulto_despues_de_error_en_emision
                && $this->is_network_error($error_message)
            ) {
                $this->consulto_despues_de_error_en_emision = true;

                Log::warning('Error de red al emitir. Se intenta FECompConsultar automático para recuperar posible CAE.');

                // Esto ya tiene reintentos (porque FECompConsultar es "lectura")
                $this->consultar_comprobante();

                // Si luego de consultar ya tenemos CAE, tratamos como éxito y NO guardamos error de emisión.
                if (!is_null($this->afip_ticket->cae)) {
                    Log::info('Se recuperó CAE mediante consultar_comprobante() luego de error en emisión.');

                    return;
                }

                Log::warning('No se pudo recuperar CAE mediante consultar_comprobante(). Se guarda el error original.');
            } 

            $this->save_error($result);
        }


    }

    /**
     * Guarda en el ticket AFIP los importes exactos enviados en FECAESolicitar.
     *
     * @param array $importes Importes calculados previamente.
     * @param array $invoice Payload final armado para AFIP.
     * @return void
     */
    function persist_importes_enviados($importes, $invoice) {
        /**
         * Nodo fiscal concreto utilizado para enviar el comprobante.
         */
        $request_data = $invoice['FeCAEReq']['FeDetReq']['FECAEDetRequest'];
        /**
         * Detalle de IVA enviado por alícuota; puede ser null cuando no corresponde.
         */
        $iva_detalle_enviado = isset($request_data['Iva']) ? $request_data['Iva'] : [];

        $this->afip_ticket->update([
            'imp_total_enviado' => $request_data['ImpTotal'],
            'imp_tot_conc_enviado' => $request_data['ImpTotConc'],
            'imp_neto_enviado' => $request_data['ImpNeto'],
            'imp_op_ex_enviado' => $request_data['ImpOpEx'],
            'imp_iva_enviado' => $request_data['ImpIVA'],
            'iva_detalle_enviado_json' => $iva_detalle_enviado,
        ]);
    }

    function save_importe_0() {
        AfipError::create([
            'message'           => 'El importe a Facturar debe ser mayor a 0',
            'code'              => 'Omision',
            'afip_ticket_id'    => $this->afip_ticket->id,
            'sale_id'           => $this->afip_ticket->sale->id,
        ]);
    }

    function save_error($result) {

        if (isset($result['error'])) {

            $message = Utf8Helper::convertir_utf8($result['error']); 

            if (
                $message == 'Could not connect to host'
                || $message == 'Error Fetching http headers'
            ) {
                $message = 'No se pudo establecer conexion con AFIP. Intente nuevamente en unos minutos';
            }
            
            AfipError::create([
                'message'           => $message,
                'code'              => 'Error del lado de AFIP',
                'afip_ticket_id'    => $this->afip_ticket->id,
                'sale_id'           => $this->afip_ticket->sale->id,
                'request'           => isset($result['request']) ? $result['request'] : null,
                'response'          => isset($result['response']) ? $result['response'] : null,
            ]);
        }
    }

    /**
     * Guarda como `AfipError` los errores que ARCA contestó en `FECAESolicitar` (uno por error, sean uno o
     * varios) y, si es un 600 de autenticación sin CAE de este mismo intento, lo deja rechazado (`R`) para que
     * no quede trabado (ver `rechazar_si_arca_no_proceso_el_pedido()`).
     *
     * @param  mixed $afip_result Respuesta deserializada de `FECAESolicitar`.
     * @param  array $result      Envoltorio de `WS::__call()` (request/response de la emisión).
     * @return void
     */
    function checkErrors($afip_result, $result) {
        $errors = null;
        if (isset($afip_result->FECAESolicitarResult->Errors)) {
            $errors = $afip_result->FECAESolicitarResult->Errors;
            $errors = Utf8Helper::convertir_utf8($errors);
            Log::info('Errores que van a guardarse:');
            Log::info($errors);
            // Una lista normalizada: ARCA devuelve un solo Err o varios (ver `errores_de_arca()`).
            $lista = $this->errores_de_arca($errors);

            // 600 sin CAE y con prueba del intento: ARCA rechazó el pedido antes de procesarlo.
            $rechazado_por_autenticacion = $this->rechazar_si_arca_no_proceso_el_pedido($afip_result, $result, $lista);

            foreach ($lista as $error) {

                $code = $error['Code']; 
                
                if ($code == 10245) {
                    continue;
                }

                Log::info('Error Mensaje:');
                Log::info($error['Msg']);

                if (
                    $code == 'Could not connect to host'
                    || $code == 'Error Fetching http headers'
                ) {
                    $code = 'No se pudo establecer conexion con AFIP. Intente nuevamente en unos minutos';
                }

                $message = Utf8Helper::convertir_utf8($error['Msg']);

                if ($rechazado_por_autenticacion && (string) $code === self::ARCA_AUTENTICACION_RECHAZADA) {
                    $message = 'ARCA no aceptó la autenticación del pedido (código 600) y no lo procesó: la factura no se autorizó. '
                        .'Revisá la vinculación del certificado con el CUIT y el punto de venta (o su vencimiento). '
                        .'Podés eliminar este intento y volver a emitir. Detalle de ARCA: '.$message;
                }

                AfipError::create([
                    'message'           => $message,
                    'code'              => $code,
                    'sale_id'           => $this->afip_ticket->id,
                    'afip_ticket_id'    => $this->afip_ticket->id,
                    'request'           => $result['request'],
                    'response'          => $result['response'],
                ]);
            }
        }
        $this->errors = $errors;
    }

    function checkObservations($afip_result, $result) {
        $observations = null;
        if (isset($afip_result->FECAESolicitarResult->FeDetResp->FECAEDetResponse->Observaciones)) {
            $observations = (array)$afip_result->FECAESolicitarResult->FeDetResp->FECAEDetResponse->Observaciones->Obs;
            /**
             * 🔴 Esta conversion tiene que ir ACA, antes de la rama de abajo. El 'response' crudo
             * ya se sanitiza en un solo punto (WS::__call()), pero el Msg de esta observacion NO
             * sale de ahi: sale del arbol ya deserializado por SoapClient ($afip_result), que WS
             * no puede tocar sin romper el acceso por '->' que usa todo este archivo. Y la
             * observacion mas comun de todas -Code 10245, "Condicion Frente al IVA del
             * receptor... Resolucion General 5616"- entra por la rama que SALTEA
             * AfipObservation::create() un par de lineas mas abajo, que es la unica que convertia
             * el Msg. Sin esto, $this->observations quedaba con el byte crudo de ARCA (ISO-8859-1)
             * para el caso mas comun, y esa propiedad sale de procesar() sin pasar por ningun otro
             * conversor. Utf8Helper::convertir_utf8() es recursivo y preserva claves: no rompe el
             * isset('Msg') de aca abajo ni el (array) cast del foreach para mas de una observacion.
             */
            $observations = Utf8Helper::convertir_utf8($observations);
            if (isset($observations['Msg'])) {
                if ($observations['Code'] != 10245) {
                    AfipObservation::create([
                        'message'           => Utf8Helper::convertir_utf8($observations['Msg']),
                        'code'              => $observations['Code'],
                        'sale_id'           => $this->afip_ticket->id,
                        'afip_ticket_id'    => $this->afip_ticket->id,
                        'request'           => $result['request'],
                        'response'          => $result['response'],
                    ]);
                }
            } else {
                foreach ($observations as $observation) {
                    $observation = (array)$observation;
                    Log::info('observation:');
                    Log::info($observation);
                    if (
                        $observation['Code'] != 10245
                    ) {
                        AfipObservation::create([
                            'message'           => Utf8Helper::convertir_utf8($observation['Msg']),
                            'code'              => $observation['Code'],
                            'sale_id'           => $this->afip_ticket->id,
                            'afip_ticket_id'    => $this->afip_ticket->id,
                            'request'           => $result['request'],
                            'response'          => $result['response'],
                        ]);
                    }
                }
            }
        }
        $this->observations = $observations;
    }

    function create_afip_ticket() {
        $this->created_afip_ticket = AfipTicket::create([
            'cuit_negocio'      => $this->afip_ticket->afip_information->cuit,
            'iva_negocio'       => $this->afip_ticket->afip_information->iva_condition->name,
            'punto_venta'       => $this->afip_ticket->afip_information->punto_venta,

            'iva_negocio'       => $this->afip_ticket->afip_information->iva_condition->name,
            'iva_cliente'       => !is_null($this->afip_ticket->client) && !is_null($this->afip_ticket->client->iva_condition) ? $this->afip_ticket->client->iva_condition->name : '',
            'sale_id'           => $this->afip_ticket->id,
            'afip_information_id'        => $this->afip_ticket->afip_information_id,
            'afip_tipo_comprobante_id'   => $this->afip_ticket->afip_tipo_comprobante_id,
            'afip_fecha_emision'             => $this->afip_fecha_emision,
        ]);

        $this->afip_ticket->load('afip_ticket');
    }


    /**
     * Persiste en el ticket lo que contesto `FECAESolicitar`.
     *
     * Con `Resultado = 'A'` escribe el comprobante completo, con `resultado` e `importe_iva` en el
     * MISMO `update()` (ver `importe_iva_de_la_consulta()`).
     *
     * Con `Resultado = 'R'` (mision facturas-reintentadas-salen-de-alertas, 9/10/2026) guarda solo el
     * rechazo y el request/response. Hasta entonces no se guardaba nada y un rechazo explicito de
     * ARCA quedaba igual que un error de red: indistinguible de una factura que pudo haberse
     * autorizado. Con el `R` asentado, `IntentosDeFacturaFallidosHelper` puede sacarlo de Alertas
     * cuando la venta se factura con otro tipo o numero. No se escribe `importe_iva`: un rechazo no
     * declara IVA, y todos los lectores de esa columna filtran `resultado = 'A'`.
     *
     * 🔴 Excepción (misión arca-facturas-fallidas, 20/11/2026): si la respuesta es contradictoria (un 600 de
     * autenticación MÁS una señal de autorización, ver `autorizacion_incierta_con_600()`), la rama `R` no
     * escribe nada. `checkErrors()` ya había dejado ese intento incierto a propósito; escribir `R` acá lo
     * volvía borrable y reemitible aunque ARCA diga haber autorizado el comprobante (duplicado fiscal). No lo
     * simplifiques a «cabecera en R ⇒ R».
     *
     * @param  mixed  $afip_result Respuesta deserializada de `FECAESolicitar`.
     * @param  array  $importes
     * @param  string $moneda_id
     * @param  array  $result      Respuesta cruda de `WS::__call()` (request/response).
     * @return void
     */
    function update_afip_ticket($afip_result, $importes, $moneda_id, $result) {
        if (isset($afip_result->FECAESolicitarResult->FeCabResp) && $afip_result->FECAESolicitarResult->FeCabResp->Resultado == 'R'
            && !$this->autorizacion_incierta_con_600($afip_result)) {
            $this->afip_ticket->update([
                'resultado'         => 'R',
                'request'           => $result['request'],
                'response'          => $result['response'],
            ]);
        }

        if (isset($afip_result->FECAESolicitarResult->FeCabResp) && $afip_result->FECAESolicitarResult->FeCabResp->Resultado == 'A') {
            $campos_autorizados = [
                'cbte_letra'        => AfipWsHelper::getTipoLetra($afip_result->FECAESolicitarResult->FeCabResp->CbteTipo),
                'importe_total'     => $importes['total'],
                'moneda_id'         => $moneda_id,
                'resultado'         => $afip_result->FECAESolicitarResult->FeCabResp->Resultado,
                'concepto'          => $afip_result->FECAESolicitarResult->FeDetResp->FECAEDetResponse->Concepto,
                'cuit_cliente'      => $afip_result->FECAESolicitarResult->FeDetResp->FECAEDetResponse->DocNro,
                'cae'               => $afip_result->FECAESolicitarResult->FeDetResp->FECAEDetResponse->CAE,
                'cae_expired_at'    => $afip_result->FECAESolicitarResult->FeDetResp->FECAEDetResponse->CAEFchVto,
                'importe_iva'       => $importes['iva'],
                'request'           => $result['request'],
                'response'          => $result['response'],
            ];

            /*
             * Misión iva-posicion-fiscal-pv: a ARCA se le mandó `CbteFch` (la fecha elegida o, si el
             * ticket no tenía, la de hoy) pero la rama `A` nunca la guardaba: un ticket que llegaba sin
             * `afip_fecha_emision` quedaba NULL para siempre. Se escribe SOLO si falta (la fecha que
             * eligió el usuario manda y la conciliación del intento la compara) y SOLO en la rama `A`
             * (un rechazo no autoriza nada). Sale de la respuesta de ARCA y, si no vino, de la fecha
             * que se envió en `solicitar_cae()` (`$this->fecha_enviada_a_arca`; sólo si ese método no corrió en
     * este objeto, la de hoy).
             */
            if (is_null($this->afip_ticket->afip_fecha_emision)) {

                $fecha_respondida = $this->fecha_de_cbte_fch(
                    isset($afip_result->FECAESolicitarResult->FeDetResp->FECAEDetResponse->CbteFch)
                        ? $afip_result->FECAESolicitarResult->FeDetResp->FECAEDetResponse->CbteFch
                        : null
                );

                $campos_autorizados['afip_fecha_emision'] = !is_null($fecha_respondida)
                    ? $fecha_respondida
                    : (!is_null($this->fecha_enviada_a_arca) ? $this->fecha_enviada_a_arca : date('Y-m-d'));
            }

            $this->afip_ticket->update($campos_autorizados);
        } 
    }


    /**
     * Convierte la `CbteFch` de ARCA (`Ymd`, p. ej. `20310315`) a `Y-m-d` para guardarla en
     * `afip_tickets.afip_fecha_emision`.
     *
     * Devuelve null si el valor no viene o no es una fecha real, para que quien llama NO escriba
     * nada (mejor un ticket sin fecha, que se fecha por su creación, que una fecha inventada).
     *
     * @param  mixed $cbte_fch Valor crudo de `CbteFch` (string u objeto SOAP).
     * @return string|null `Y-m-d` o null.
     */
    private function fecha_de_cbte_fch($cbte_fch)
    {
        $texto = is_scalar($cbte_fch) ? trim((string) $cbte_fch) : '';

        if (!preg_match('/^(\d{4})(\d{2})(\d{2})$/', $texto, $partes) || !checkdate((int) $partes[2], (int) $partes[3], (int) $partes[1])) {
            return null;
        }

        return $partes[1].'-'.$partes[2].'-'.$partes[3];
    }

    /**
     * ⚠️ CODIGO MUERTO: nadie llama a este metodo (verificado el 17/9/2026 con un barrido de
     * `saveAfipTicket` sobre `app/` y `tests/`; el unico otro resultado es `SaleHelper::saveAfipTicket()`,
     * que es otro metodo). Se deja anotado y no se borra en esta mision, que no vino a limpiar este
     * archivo.
     *
     * 🔴 Si alguna vez se lo revive, tiene que escribir `importe_iva` en el MISMO `create()` que
     * `resultado`. Hoy no lo hace, y esa es exactamente la ventana que dejaba la ganancia de la
     * venta en NULL para siempre (ver `importe_iva_de_la_consulta()`).
     *
     * @param  mixed $result
     * @param  mixed $cbte_nro
     * @param  mixed $importe_total
     * @param  mixed $moneda_id
     * @return \App\Models\AfipTicket|null
     */
    function saveAfipTicket($result, $cbte_nro, $importe_total, $moneda_id) {
        if (!isset($result->FECAESolicitarResult->Errors)) {
        // if (!isset($result->FECAESolicitarResult->Errors) && !isset($result->FECAESolicitarResult->FeDetResp->FECAEDetResponse->Observaciones)) {
            
            // $this->deletePreviusAfipTicket();
            
            $afip_ticket = AfipTicket::create([
                'cuit_negocio'      => $result->FECAESolicitarResult->FeCabResp->Cuit,
                'iva_negocio'       => $this->afip_ticket->afip_information->iva_condition->name,
                'punto_venta'       => $result->FECAESolicitarResult->FeCabResp->PtoVta,
                'cbte_numero'       => $cbte_nro,
                'cbte_letra'        => AfipWsHelper::getTipoLetra($result->FECAESolicitarResult->FeCabResp->CbteTipo),
                'cbte_tipo'         => $result->FECAESolicitarResult->FeCabResp->CbteTipo,
                'importe_total'     => $importe_total,
                'moneda_id'         => $moneda_id,
                'resultado'         => $result->FECAESolicitarResult->FeCabResp->Resultado,
                'concepto'          => $result->FECAESolicitarResult->FeDetResp->FECAEDetResponse->Concepto,
                'cuit_cliente'      => $result->FECAESolicitarResult->FeDetResp->FECAEDetResponse->DocNro,
                'iva_cliente'       => !is_null($this->afip_ticket->client) && !is_null($this->afip_ticket->client->iva_condition) ? $this->afip_ticket->client->iva_condition->name : '',
                'cae'               => $result->FECAESolicitarResult->FeDetResp->FECAEDetResponse->CAE,
                'cae_expired_at'    => $result->FECAESolicitarResult->FeDetResp->FECAEDetResponse->CAEFchVto,
                'sale_id'           => $this->afip_ticket->id,
            ]);
            return $afip_ticket;
            // echo 'Se creo afip_ticket id: '.$afip_ticket->id.' </br>';
        } 
    }

    function deletePreviusAfipTicket() {
        $afip_ticket = $this->afip_ticket;
        if (!is_null($afip_ticket)) {
            // echo 'Se elimino el ticket id: '.$afip_ticket->id.' </br>';
            $afip_ticket->delete();
        }
    }

    function FchVtoPago() {
        if ($this->getTipoCbte() > 200) {
            return Carbon::today()->addDays(30)->format('Ymd');
        }
        return null;
    }

    /**
     * Opcionales de ARCA de la FCE: CBU/alias de la razón social emisora y opción SCA.
     * Sin CBU cargado lanza excepción (nunca se manda un CBU ajeno).
     *
     * @return array|null null si el comprobante no es FCE.
     */
    function getOpcionales() {
        if ($this->getTipoCbte() > 200) {
            return FceCbuHelper::opcionales($this->afip_ticket->afip_information);
        }
        return null;
    }

    function getTipoCbte() {

        if (!is_null($this->afip_ticket->afip_tipo_comprobante_id)) {
            Log::info('hay afip_tipo_comprobante_id: ');
            Log::info($this->afip_ticket->afip_tipo_comprobante->name.', codigo: '.$this->afip_ticket->afip_tipo_comprobante->codigo);
            return $this->afip_ticket->afip_tipo_comprobante->codigo;
        } else {
            Log::info('No entro en afip_tipo_comprobante_id: '.$this->afip_ticket->afip_tipo_comprobante_id);
        }

        return null;

        if (SaleHelper::getTotalSale($this->afip_ticket) >= $this->monto_minimo_para_factura_de_credito) {

            Log::info('Entro con mas al monto_minimo_para_factura_de_credito: '.SaleHelper::getTotalSale($this->afip_ticket));

            if ($this->afip_ticket->afip_information->iva_condition->name == 'Responsable inscripto') {
                if (!is_null($this->afip_ticket->client) && !is_null($this->afip_ticket->client->iva_condition) && $this->afip_ticket->client->iva_condition->name == 'Responsable inscripto') {
                    return 201; #A
                } else {
                    return 206; #B
                }
            } else if ($this->afip_ticket->afip_information->iva_condition->name == 'Monotributista') {
                return 211; #C
            }
        } else {
            if ($this->afip_ticket->afip_information->iva_condition->name == 'Responsable inscripto') {
                if (!is_null($this->afip_ticket->client) && !is_null($this->afip_ticket->client->iva_condition) && $this->afip_ticket->client->iva_condition->name == 'Responsable inscripto') {

                    if (env('FACTURA_M', false)) {

                        return 51; #A
                    } else {

                        return 1; #A
                    }
                } else {
                    return 6; #B
                }
            } else if ($this->afip_ticket->afip_information->iva_condition->name == 'Monotributista') {
                return 11; #C
            }
        } 
    }

    // function getTipoLetra($cbte_tipo) {
    //     Log::info('getTipoLetra: '.$cbte_tipo);
    //     if ($cbte_tipo == 1 || $cbte_tipo == 201) {
    //         return 'A';
    //     }
    //     if ($cbte_tipo == 6 || $cbte_tipo == 206) {
    //         return 'B';
    //     }
    //     if ($cbte_tipo == 11 || $cbte_tipo == 211) {
    //         return 'C';
    //     }
    //     if ($cbte_tipo == 51) {
    //         return 'M';
    //     }
    // }

    function getPersona() {
        $this->define(true);
        $this->checkWsaa('ws_sr_constancia_inscripcion');


        $this->ws_sr_constancia_inscripcion();
    }

    function set_numero_comprobante() {

        Log::info('Por aca set_numero_comprobante');

        $this->comprobante_tipo = $this->getTipoCbte();

        $result = AfipHelper::getNumeroComprobante(
                                $this->wsfe, 
                                $this->afip_ticket->afip_information->punto_venta, 
                                $this->comprobante_tipo
                            );

        if ($result['hubo_un_error']) {

            $this->save_error($result);

            return false;
        } 

        $this->comprobante_numero = $result['numero_comprobante'];


        $this->afip_ticket->cbte_numero = $this->comprobante_numero;
        $this->afip_ticket->cbte_tipo = $this->comprobante_tipo;
        $this->afip_ticket->save();

        Log::info('Numero comprobante: '.$this->comprobante_numero);

        return true;
    }

    function ws_sr_constancia_inscripcion() {
        $ws = new WSSRConstanciaInscripcion(['testing'=> false, 'cuit_representada' => '20423548984']);
        $ws->setXmlTa(file_get_contents(TA_file));
        
        $result = $ws->getPersona(['idPersona' => '20175018841']);
        dd($result);
    }

    function check_guardad_cuenta_corriente_despues_de_facturar() {
        if (UserHelper::hasExtencion('guardad_cuenta_corriente_despues_de_facturar')) {

            if ($this->afip_ticket->afip_ticket->resultado == 'A' 
                && !is_null($this->afip_ticket->client)
                && !$this->afip_ticket->client->pasar_ventas_a_la_cuenta_corriente_sin_esperar_a_facturar) {
                /*
                 * 🔴 En una transacción CORTA, solo alrededor de la escritura de la cuenta corriente,
                 * con el candado del cliente como primera sentencia (misión
                 * cuenta-corriente-carrera-y-velocidad, 23/9/2026). Este camino corre después de
                 * hablar con ARCA y sin transacción: el candado de CurrentAcountFromSaleHelper no
                 * hacía nada (logueaba un warning en cada factura) y el movimiento entraba a la cuenta
                 * sin serializar con las otras escrituras del mismo cliente. La llamada a ARCA queda
                 * AFUERA a propósito: una transacción abierta durante una llamada de red retiene los
                 * candados todo lo que tarde la red.
                 */
                $venta = $this->afip_ticket;

                DB::transaction(function () use ($venta) {

                    CuentaCorrienteLock::bloquear('client', $venta->client_id);

                    $venta->save_current_acount = 1;
                    $venta->save();

                    SaleHelper::create_current_acount($venta);
                });
            }

        }
    }

    function limpiar_errores() {
        foreach ($this->afip_ticket->afip_errors as $afip_error) {
             $afip_error->delete();
         } 
    }

    protected function is_network_error($message)
    {
        $message = mb_strtolower((string) $message);

        return strpos($message, 'could not connect to host') !== false
            || strpos($message, 'failed to connect') !== false
            || strpos($message, 'timed out') !== false
            || strpos($message, 'operation timed out') !== false
            || strpos($message, 'connection reset') !== false
            || strpos($message, 'name or service not known') !== false
            || strpos($message, 'temporary failure in name resolution') !== false
            || strpos($message, 'http request failed') !== false
            || strpos($message, 'ssl') !== false;
    }
}
