<?php

namespace Tests\Feature\Facturacion;

use App\Http\Controllers\Helpers\Afip\AfipWsfeHelper;
use App\Models\AfipInformation;
use App\Models\AfipTicket;
use App\Models\AfipTipoComprobante;
use App\Models\Article;
use App\Models\IvaCondition;
use App\Models\Sale;
use App\Models\User;
use Database\Seeders\testing\TestingFerreteriaSeeder;
use ReflectionClass;
use Tests\EmpresaTestCase;

/**
 * Misión iva-posicion-fiscal-pv (CA2) — la emisión guarda la fecha que se le mandó a ARCA.
 *
 * ─── El defecto ───────────────────────────────────────────────────────────────────────────────
 *
 * A ARCA se le manda `CbteFch` (la fecha elegida o, si el ticket no tenía, `date('Ymd')`), pero
 * `AfipWsfeHelper::update_afip_ticket()` (rama `A`) y `consultar_comprobante()` nunca escriben
 * `afip_fecha_emision`: un ticket que llegó sin fecha (legado, reintento de un intento viejo) queda
 * NULL para siempre y la Posición Fiscal lo dejaba afuera de su período.
 *
 * ─── Lo que se exige ──────────────────────────────────────────────────────────────────────────
 *
 *  1. Autorizado (`A`) sin fecha → se guarda la `CbteFch` de la respuesta (o, si no vino, la enviada).
 *  2. Con fecha elegida → NO se pisa (la fecha que eligió el usuario manda).
 *  3. Rechazado (`R`) → no se escribe ninguna fecha.
 *  4. `consultar_comprobante()` que adopta un CAE guarda `ResultGet->CbteFch` si el ticket no tenía
 *     fecha, y no la cambia si ya tenía.
 *
 * ─── Cómo se prueba ───────────────────────────────────────────────────────────────────────────
 *
 * Por el flujo real: `AfipWsfeHelper::procesar()` (`solicitar_cae → checkErrors → update_afip_ticket`)
 * y `consultar_comprobante()`, con el helper instanciado sin constructor (abriría el webservice) y un
 * doble de SOAP que sólo reemplaza `$helper->wsfe`. Mismo patrón que `19_Seiscientos_...` y
 * `Sales/29_Consultar_Comprobante_...`. Sin WSAA, sin certificado y sin red. Las clases auxiliares
 * llevan nombres propios porque phpunit carga la carpeta entera y comparten namespace.
 *
 * @group facturacion
 * @group afip
 * @group iva-posicion-fiscal-pv
 */
class Emision_Guarda_La_Fecha_Enviada_A_Arca_Test extends EmpresaTestCase
{
    /** Código de ARCA de la Factura B. */
    const FACTURA_B = 6;

    /** Código de ARCA de la Factura A (la consulta de los tests de `Sales/29` usa ésta). */
    const FACTURA_A = 1;

    /** Punto de venta del comprobante de la consulta. */
    const PUNTO_VENTA_CONSULTA = 4;

    /**
     * Ids de los artículos creados por este archivo, para borrarlos en el tearDown.
     *
     * @var array<int,int>
     */
    protected $articulos_creados = [];

    /**
     * Precio de la próxima venta (cada una con otro total por el candado antiduplicados).
     *
     * @var float
     */
    protected $proximo_precio = 15100.00;

    /**
     * Total de la última venta creada (la consulta con CAE tiene que coincidir con lo enviado).
     *
     * @var float
     */
    protected $ultimo_precio = 0;

    /**
     * Borra los artículos que creó el test antes del rollback de `DatabaseTransactions`.
     *
     * @return void
     */
    protected function tearDown(): void
    {
        if (count($this->articulos_creados) >= 1) {
            Article::whereIn('id', $this->articulos_creados)->forceDelete();
        }

        parent::tearDown();
    }

    // =========================================================================================
    // Emisión por `procesar()` (CA2, rama A y rama R)
    // =========================================================================================

    /**
     * CA2 — Autorizada sin fecha: se guarda la `CbteFch` de la respuesta (hoy queda NULL).
     *
     * El ticket nace sin `afip_fecha_emision`, así que `solicitar_cae()` manda `date('Ymd')` y el doble
     * contesta `A` con esa misma `CbteFch`.
     *
     * @test
     */
    public function test_autorizada_sin_fecha_guarda_cbte_fch()
    {
        $ticket = $this->emitir_por_procesar(null, 'autorizada');

        $this->assertSame('A', $ticket->resultado, 'Precondición: el doble contesta A, el intento tiene que quedar autorizado.');
        $this->assertNotNull($ticket->afip_fecha_emision, 'Autorizada por ARCA con CbteFch y sin fecha propia: la fecha enviada tiene que quedar guardada. Hoy queda NULL para siempre.');
        $this->assertSame(date('Y-m-d'), substr((string) $ticket->afip_fecha_emision, 0, 10));
    }

    /**
     * CA2 — Con fecha elegida (10/3/2031) la respuesta no la pisa, aunque ARCA conteste otra `CbteFch`.
     *
     * Es una guarda: el defecto de arriba no la rompe hoy, pero el arreglo ("guardar CbteFch si falta")
     * podría hacerlo si olvida el "sólo si falta". Por eso el doble contesta una fecha distinta.
     *
     * @test
     */
    public function test_fecha_elegida_no_se_pisa()
    {
        $ticket = $this->emitir_por_procesar('2031-03-10', 'autorizada', ['cbte_fch_respuesta' => '20310311']);

        $this->assertSame('A', $ticket->resultado, 'Precondición: autorizada.');
        $this->assertSame('2031-03-10', substr((string) $ticket->afip_fecha_emision, 0, 10), 'La fecha que eligió el usuario manda: la respuesta no la pisa.');
    }

    /**
     * CA2 — Un rechazo (`R`) no escribe fecha: el ticket sin fecha sigue sin fecha.
     *
     * Guarda: el intento rechazado se puede borrar y reemitir, y su fecha tiene que seguir siendo la
     * que se elija en la próxima emisión.
     *
     * @test
     */
    public function test_rechazo_no_escribe_fecha()
    {
        $ticket = $this->emitir_por_procesar(null, 'rechazada');

        $this->assertSame('R', $ticket->resultado, 'Precondición: el doble rechaza.');
        $this->assertNull($ticket->afip_fecha_emision, 'Un rechazo no autoriza nada: no se escribe ninguna fecha.');
    }

    // =========================================================================================
    // Consulta que adopta un CAE (CA2, `consultar_comprobante()`)
    // =========================================================================================

    /**
     * CA2 — `consultar_comprobante()` que adopta un CAE guarda `ResultGet->CbteFch` (15/3/2031) si el
     * ticket no tenía fecha (hoy queda NULL).
     *
     * @test
     */
    public function test_consulta_que_adopta_cae_guarda_cbte_fch()
    {
        $ticket = $this->consultar_con_cbte_fch(null, '20310315');

        $this->assertSame('A', $ticket->resultado, 'Precondición: la consulta adoptó el comprobante autorizado.');
        $this->assertSame('2031-03-15', substr((string) $ticket->afip_fecha_emision, 0, 10), 'El comprobante recuperado de ARCA trae su fecha de emisión: tiene que quedar guardada.');
    }

    /**
     * CA2 — Con fecha previa (10/3/2031) la consulta no la cambia aunque ARCA informe otra.
     *
     * @test
     */
    public function test_consulta_no_pisa_la_fecha_existente()
    {
        $ticket = $this->consultar_con_cbte_fch('2031-03-10', '20310315');

        $this->assertSame('A', $ticket->resultado, 'Precondición: la consulta adoptó el comprobante autorizado.');
        $this->assertSame('2031-03-10', substr((string) $ticket->afip_fecha_emision, 0, 10), 'Una fecha ya guardada no se pisa.');
    }

    // =========================================================================================
    // Helpers del archivo
    // =========================================================================================

    /**
     * Crea una venta y su ticket (como lo deja `MakeAfipTicket::emitir_con_candados()`) y corre la
     * emisión REAL (`procesar()`) con el doble de SOAP. Devuelve el ticket recargado de la base.
     *
     * @param  string|null $fecha Fecha elegida (Y-m-d) o null si el ticket nace sin fecha.
     * @param  string $modo `autorizada` o `rechazada`.
     * @param  array $opciones `cbte_fch_respuesta` (Ymd) para que ARCA conteste otra fecha.
     * @return \App\Models\AfipTicket
     */
    protected function emitir_por_procesar($fecha, $modo, $opciones = [])
    {
        $venta = $this->crear_venta();
        $afip_information = $this->punto_de_venta();

        $ticket = AfipTicket::create([
            'cuit_negocio'                    => $afip_information->cuit,
            'iva_negocio'                     => $afip_information->iva_condition->name,
            'punto_venta'                     => $afip_information->punto_venta,
            'iva_cliente'                     => '',
            'cuit_cliente'                    => 'NR',
            'sale_id'                         => $venta->id,
            'afip_information_id'             => $afip_information->id,
            'afip_tipo_comprobante_id'        => AfipTipoComprobante::firstOrCreate(['codigo' => self::FACTURA_B], ['name' => 'Factura B'])->id,
            'afip_fecha_emision'              => $fecha,
            'facturar_importe_personalizado'  => null,
            'importe_personalizado_ivas_json' => null,
            'forma_de_pago'                   => null,
            'permiso_existente'               => 'N',
        ]);

        $helper = (new ReflectionClass(AfipWsfeHelper::class))->newInstanceWithoutConstructor();
        $helper->afip_ticket = $ticket;
        $helper->testing = !$afip_information->afip_ticket_production;
        $helper->wsfe = new DobleDeWsfeQueGuardaLaFecha(['fecae' => $modo] + $opciones);

        $helper->procesar();

        return AfipTicket::findOrFail($ticket->id);
    }

    /**
     * Corre `consultar_comprobante()` sobre un ticket autorizado en ARCA pero sin resultado local,
     * con la `CbteFch` indicada en `ResultGet`. Devuelve el ticket recargado.
     *
     * El ticket se arma como en `Sales/29`: con los datos del comprobante ya resueltos (tipo, número,
     * punto de venta e importe enviado), que es lo que la consulta necesita para reconocerlo.
     *
     * @param  string|null $fecha Fecha previa del ticket (Y-m-d) o null.
     * @param  string $cbte_fch `CbteFch` que informa ARCA (Ymd).
     * @return \App\Models\AfipTicket
     */
    protected function consultar_con_cbte_fch($fecha, $cbte_fch)
    {
        $venta = $this->crear_venta();

        $ticket = AfipTicket::create([
            'sale_id'            => $venta->id,
            'cbte_tipo'          => self::FACTURA_A,
            'cbte_numero'        => (string) $venta->id,
            'punto_venta'        => self::PUNTO_VENTA_CONSULTA,
            'cuit_negocio'       => '20000000000',
            'importe_iva'        => null,
            'imp_total_enviado'  => $this->ultimo_precio,
            'afip_fecha_emision' => $fecha,
        ]);

        $helper = (new ReflectionClass(AfipWsfeHelper::class))->newInstanceWithoutConstructor();
        $helper->afip_ticket = AfipTicket::find($ticket->id);
        $helper->wsfe = new DobleDeWsfeQueGuardaLaFecha([
            'consulta'  => 'con_cae',
            'importe'   => $this->ultimo_precio,
            'cbte_fch'  => $cbte_fch,
            'pto_vta'   => self::PUNTO_VENTA_CONSULTA,
            'cbte_tipo' => self::FACTURA_A,
        ]);

        $helper->consultar_comprobante();

        return AfipTicket::findOrFail($ticket->id);
    }

    /**
     * El punto de venta del fixture como Responsable inscripto en producción (igual que `19_`).
     *
     * @return \App\Models\AfipInformation
     */
    protected function punto_de_venta()
    {
        $afip_information = AfipInformation::with('iva_condition')
                                ->where('user_id', $this->user_id())
                                ->where('punto_venta', TestingFerreteriaSeeder::PUNTO_VENTA)
                                ->first();

        if (is_null($afip_information) || is_null($afip_information->iva_condition)) {

            $condicion = IvaCondition::firstOrCreate(['name' => 'Responsable inscripto']);

            $afip_information = AfipInformation::create([
                'user_id'          => $this->user_id(),
                'punto_venta'      => TestingFerreteriaSeeder::PUNTO_VENTA,
                'iva_condition_id' => $condicion->id,
                'razon_social'     => 'zz Test fecha enviada a ARCA',
                'cuit'             => '20111111112',
            ]);
        }

        $afip_information->afip_ticket_production = 1;
        $afip_information->save();

        return $afip_information;
    }

    /**
     * Id del usuario dueño del fixture de testing.
     *
     * @return int
     */
    protected function user_id()
    {
        return (int) User::where('email', TestingFerreteriaSeeder::USER_EMAIL)->firstOrFail()->id;
    }

    /**
     * Crea una venta de una sola línea por el endpoint real. Cada una con otro total.
     *
     * @return \App\Models\Sale
     */
    protected function crear_venta()
    {
        $precio = $this->proximo_precio;
        $this->proximo_precio += 10;
        $this->ultimo_precio = $precio;

        $articulo = Article::create([
            'name'       => 'zz Test fecha enviada a ARCA '.uniqid(),
            'user_id'    => $this->user_id(),
            'costo_real' => 100,
        ]);

        $this->articulos_creados[] = $articulo->id;

        $response = $this->postJson('api/sale', [
            'client_id'                        => null,
            'address_id'                       => null,
            'save_current_acount'              => 0,
            'omitir_en_cuenta_corriente'       => 1,
            'to_check'                         => 0,
            'current_acount_payment_method_id' => null,
            'discounts_in_services'            => 1,
            'surchages_in_services'            => 1,
            'employee_id'                      => null,
            'sub_total'                        => $precio,
            'total'                            => $precio,
            'terminada'                        => 1,
            'seller_id'                        => null,
            'cantidad_cuotas'                  => null,
            'cuota_descuento'                  => 0,
            'cuota_recargo'                    => 0,
            'caja_id'                          => null,
            'afip_tipo_comprobante_id'         => null,
            'descuento'                        => null,
            'discounts'                        => [],
            'surchages'                        => [],
            'items'                            => [[
                'is_article'   => true,
                'id'           => $articulo->id,
                'price_vender' => $precio,
                'amount'       => 1,
                'costo_real'   => 100,
            ]],
        ]);

        if ($response->getStatusCode() !== 201) {
            $this->fail('POST api/sale devolvió '.$response->getStatusCode().'. Cuerpo completo: '.$response->getContent());
        }

        return Sale::find($response->json('model.id'));
    }
}

/**
 * Doble de WSFE de este archivo: contesta según un guion con la forma de `WS::__call()`.
 *
 * Guion (claves opcionales):
 *  - `fecae`: `autorizada` (cabecera `A` + detalle `A` con CAE y la `CbteFch` del pedido, o la de
 *    `cbte_fch_respuesta` si se indica) o `rechazada` (10016 sin 600, cabecera `R` + detalle `R`).
 *  - `consulta`: `con_cae` (el comprobante autorizado con CAE; usa `importe`, `cbte_fch`, `pto_vta`, `cbte_tipo`).
 */
class DobleDeWsfeQueGuardaLaFecha
{
    /** @var array */
    private $guion;

    /**
     * @param  array $guion
     */
    public function __construct(array $guion)
    {
        $this->guion = $guion;
    }

    /**
     * ARCA contesta que no hay comprobantes: la numeración empieza en 1.
     *
     * @param  array $pto_vta
     * @return array
     */
    public function FECompUltimoAutorizado($pto_vta)
    {
        return $this->respuesta((object) [
            'FECompUltimoAutorizadoResult' => (object) [
                'PtoVta'   => $pto_vta['PtoVta'],
                'CbteTipo' => $pto_vta['CbteTipo'],
                'CbteNro'  => 0,
            ],
        ]);
    }

    /**
     * Respuesta de `FECAESolicitar` según el guion.
     *
     * @param  array $invoice
     * @return array
     */
    public function FECAESolicitar($invoice)
    {
        $modo = isset($this->guion['fecae']) ? $this->guion['fecae'] : 'error_de_red';

        $cabecera = $invoice['FeCAEReq']['FeCabReq'];
        $detalle = $invoice['FeCAEReq']['FeDetReq']['FECAEDetRequest'];

        // Campos que ARCA repite del pedido en el detalle de la respuesta (la fecha puede ser otra).
        $eco = [
            'Concepto'  => $detalle['Concepto'],
            'DocTipo'   => $detalle['DocTipo'],
            'DocNro'    => $detalle['DocNro'] == 'NR' ? 0 : $detalle['DocNro'],
            'CbteDesde' => $detalle['CbteDesde'],
            'CbteHasta' => $detalle['CbteHasta'],
            'CbteFch'   => isset($this->guion['cbte_fch_respuesta']) ? $this->guion['cbte_fch_respuesta'] : $detalle['CbteFch'],
        ];

        $cab = function ($resultado) use ($cabecera) {
            return (object) ['PtoVta' => $cabecera['PtoVta'], 'CbteTipo' => $cabecera['CbteTipo'], 'Resultado' => $resultado];
        };

        $det = function ($resultado, $cae = null) use ($eco) {
            $nodo = $eco + ['Resultado' => $resultado];
            if (!is_null($cae)) {
                $nodo['CAE'] = $cae;
                $nodo['CAEFchVto'] = '20311231';
            }
            return (object) $nodo;
        };

        switch ($modo) {

            case 'autorizada':
                return $this->respuesta((object) ['FECAESolicitarResult' => (object) [
                    'FeCabResp' => $cab('A'),
                    'FeDetResp' => (object) ['FECAEDetResponse' => $det('A', '71279049124261')],
                ]], '<emision-solicitud/>', '<emision-respuesta-autorizada/>');

            case 'rechazada':
                return $this->respuesta((object) ['FECAESolicitarResult' => (object) [
                    'FeCabResp' => $cab('R'),
                    'FeDetResp' => (object) ['FECAEDetResponse' => $det('R')],
                    'Errors'    => (object) ['Err' => (object) ['Code' => 10016, 'Msg' => 'El numero o fecha del comprobante no se corresponde con el proximo a autorizar']],
                ]], '<emision-solicitud/>', '<emision-respuesta-10016/>');
        }

        return $this->error_de_red();
    }

    /**
     * Respuesta de `FECompConsultar` según el guion: el comprobante autorizado con su `CbteFch`.
     *
     * @param  array $invoice
     * @return array
     */
    public function FECompConsultar($invoice)
    {
        $modo = isset($this->guion['consulta']) ? $this->guion['consulta'] : null;

        if ($modo === 'con_cae') {
            return $this->respuesta((object) [
                'FECompConsultarResult' => (object) ['ResultGet' => (object) [
                    'PtoVta'          => $this->guion['pto_vta'],
                    'CbteTipo'        => $this->guion['cbte_tipo'],
                    'CbteDesde'       => $invoice['FeCompConsReq']['CbteNro'],
                    'CbteHasta'       => $invoice['FeCompConsReq']['CbteNro'],
                    'CbteFch'         => $this->guion['cbte_fch'],
                    'ImpTotal'        => $this->guion['importe'],
                    'ImpIVA'          => 0,
                    'MonId'           => 'PES',
                    'Resultado'       => 'A',
                    'CodAutorizacion' => '71279049124261',
                    'FchVto'          => '20311231',
                ]],
            ], '<consulta-solicitud/>', '<consulta-respuesta-con-cae/>');
        }

        return $this->error_de_red();
    }

    /**
     * @param  object $result
     * @param  string $request
     * @param  string $response
     * @return array
     */
    private function respuesta($result, $request = '<request/>', $response = '<response/>')
    {
        return [
            'hubo_un_error' => false,
            'result'        => $result,
            'request'       => $request,
            'response'      => $response,
        ];
    }

    /**
     * Lo que devuelve `WS::__call()` cuando la llamada no llega (el helper lo reconoce como error de red).
     *
     * @return array
     */
    private function error_de_red()
    {
        return [
            'hubo_un_error' => true,
            'result'        => null,
            'error'         => 'Could not connect to host',
            'request'       => '<request/>',
            'response'      => null,
        ];
    }
}
