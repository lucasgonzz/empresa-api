<?php

namespace Tests\Feature\Remitos;

use App\Http\Controllers\Helpers\Afip\AfipWsfeHelper;
use App\Http\Controllers\Helpers\Afip\TransporteDeFacturaHelper;

/**
 * Transporte fiscal local para los tests de "Factura de remitos" (mision remitos-factura-agrupada, a3b).
 *
 * Reemplaza el borde de red de `MakeAfipTicket` (`TransporteDeFacturaHelper`) pero, a diferencia del
 * transporte simulado de `EmisionValidadaTest` (que escribe `importe_iva 0` y nunca ejecuta el
 * emisor), corre el `AfipWsfeHelper` REAL con un doble del servicio SOAP de ARCA (mismo patron que
 * `tests/Feature/ConsolidarFacturacion/5_Redondeo_por_venta_Test.php`): asi el comprobante queda con
 * el snapshot fiscal completo (`imp_*_enviado`, `iva_detalle_enviado_json`, `importe_iva`) que leen
 * el asiento de IVA y el libro de IVA ventas. No sale a la red.
 *
 * Modos (propiedad `$modo`):
 *  - 'ok'      ARCA autoriza con CAE.
 *  - 'rechazo' ARCA responde Resultado 'R' con una observacion y sin CAE.
 *
 * IMPORTANTE (PHP 7.4): el codigo tiene que correr en PHP 7.4 (ver RESTRICCIONES.md de la mision).
 */
class ArcaLocalParaRemitos extends TransporteDeFacturaHelper
{
    /**
     * 'ok' o 'rechazo'.
     *
     * @var string
     */
    public $modo = 'ok';

    /**
     * Cantidad de comprobantes enviados al doble de ARCA.
     *
     * @var int
     */
    public $emisiones = 0;

    /**
     * Ultimo pedido FECAEDetRequest que recibio el doble (ImpTotal, ImpNeto, ImpIVA, Iva...).
     *
     * @var array|null
     */
    public $payload = null;

    /**
     * Todos los pedidos recibidos, en orden.
     *
     * @var array
     */
    public $payloads = [];

    /**
     * Emite el comprobante contra el doble de ARCA con el emisor real.
     *
     * @param \App\Models\AfipTicket $ticket
     * @return void
     */
    public function emitir($ticket): void
    {
        $this->emisiones++;

        $doble = new class($this->modo, 900000 + $this->emisiones) {

            /** @var string */
            public $modo;

            /** @var int */
            public $ultimo_numero;

            /** @var array|null */
            public $payload;

            /**
             * @param string $modo
             * @param int $ultimo_numero
             */
            public function __construct($modo, $ultimo_numero)
            {
                $this->modo = $modo;
                $this->ultimo_numero = $ultimo_numero;
            }

            /**
             * Ultimo numero autorizado del punto de venta.
             *
             * @param array $datos
             * @return array
             */
            public function FECompUltimoAutorizado($datos)
            {
                return ['hubo_un_error' => false, 'result' => (object) [
                    'FECompUltimoAutorizadoResult' => (object) ['CbteNro' => $this->ultimo_numero],
                ]];
            }

            /**
             * Solicitud de CAE: autoriza o rechaza segun el modo.
             *
             * @param array $payload
             * @return array
             */
            public function FECAESolicitar($payload)
            {
                $this->payload = $payload['FeCAEReq']['FeDetReq']['FECAEDetRequest'];

                $detalle = (object) [
                    'Concepto' => 1,
                    'DocNro'   => $this->payload['DocNro'],
                    'CAE'      => '71234567890123',
                    'CAEFchVto' => '20261231',
                ];

                if ($this->modo === 'rechazo') {
                    $detalle = (object) [
                        'Concepto'      => 1,
                        'DocNro'        => $this->payload['DocNro'],
                        'Observaciones' => (object) ['Obs' => (object) ['Code' => 10016, 'Msg' => 'Rechazo de prueba de la suite de remitos']],
                    ];
                }

                return ['hubo_un_error' => false, 'request' => '<prueba-local/>', 'response' => '<respuesta-local/>',
                    'result' => (object) ['FECAESolicitarResult' => (object) [
                        'FeCabResp' => (object) ['Resultado' => $this->modo === 'rechazo' ? 'R' : 'A', 'CbteTipo' => 1],
                        'FeDetResp' => (object) ['FECAEDetResponse' => $detalle],
                    ]],
                ];
            }
        };

        $emisor = new class($ticket, $doble) extends AfipWsfeHelper {

            /**
             * Emisor real con el servicio SOAP reemplazado por el doble.
             *
             * @param \App\Models\AfipTicket $ticket
             * @param object $doble
             */
            public function __construct($ticket, $doble)
            {
                $this->afip_ticket = $ticket;
                $this->wsfe = $doble;
            }
        };

        $emisor->solicitar_cae();

        $this->payload = $doble->payload;
        $this->payloads[] = $doble->payload;
    }

    /**
     * Conciliar no se usa en estos tests (nada queda "incierto").
     *
     * @param \App\Models\AfipTicket $ticket
     * @return void
     */
    public function conciliar($ticket): void
    {
    }

    /**
     * Consultar no se usa en estos tests.
     *
     * @param \App\Models\AfipTicket $ticket
     * @return void
     */
    public function consultar($ticket): void
    {
    }
}
