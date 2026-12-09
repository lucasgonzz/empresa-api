<?php

namespace Tests\Feature\Facturacion;

use App\Http\Controllers\Helpers\Afip\AfipNotaCreditoHelper;
use App\Models\AfipInformation;
use App\Models\AfipTicket;
use App\Models\AfipTipoComprobante;
use App\Models\Client;
use App\Models\FceTracking;
use App\Models\IvaCondition;
use App\Models\Sale;
use Illuminate\Support\Facades\Auth;
use Tests\EmpresaTestCase;

/**
 * Doble de la NC que no sale a la red: init() corre sus frenos reales (total facturado, CBU) y despues
 * deja constancia de que llego a emitir, sin crear comprobante ni llamar a ARCA.
 */
class EmisorDeNcSinRed extends AfipNotaCreditoHelper
{
    /** @var bool true cuando init() paso todos los frenos y habria emitido. */
    public $llego_a_emitir = false;

    function create_afip_ticket()
    {
    }

    function notaCredito()
    {
        $this->llego_a_emitir = true;
    }
}

/**
 * Misión fce-nc-opcional-22 — la nota de crédito de una Factura de Crédito Electrónica MiPyME
 * (203/208/213) tiene que informar el opcional 22 «Anulación» (Manual COMPG v4.0, tabla de errores de
 * FECAESolicitar):
 *
 *  - 10154: si el comprobante asociado está RECHAZADO por el comprador, 22 = "S"; si no, 22 = "N".
 *  - 10167: los valores válidos de 22 son "S" y "N".
 *  - 10173: es OBLIGATORIO informar el 22 en las NC/ND de FCE.
 *  - 10172: en la NC/ND de FCE NO se informa CBU (2101), alias (2102) ni transferencia (27).
 *  - 10175: FchVtoPago no se informa en la NC/ND de FCE (sólo es opcional si anula).
 *
 * Este test REEMPLAZA dos aserciones de la misión fce-cbu-fijo (test 21) que codificaban que la NC mandaba
 * el CBU: ARCA la rechazaba con 10172. La factura FCE sigue mandando CBU/alias/SCA (test 21).
 *
 * CA6 (request completo de interno()): no hay punto de inyección sin tocar producción (interno() arma
 * WSAA/WSFE y sale a la red directo), así que se prueba el helper: getOpcionales() y FchVtoPago() son
 * exactamente lo que interno() pone en el request.
 *
 * @group facturacion
 * @group afip
 */
class Nc_De_Fce_Manda_Opcional_Anulacion_Test extends EmpresaTestCase
{
    protected $dueno;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dueno = Auth::user();
    }

    /** Emisor Responsable Inscripto con los datos indicados (por defecto, sin CBU). */
    protected function emisor(array $extra = [])
    {
        return AfipInformation::create($extra + [
            'user_id' => $this->dueno->id, 'cuit' => '20111111112', 'punto_venta' => 9,
            'razon_social' => 'Emisor FCE',
            'iva_condition_id' => IvaCondition::where('name', 'Responsable inscripto')->firstOrFail()->id,
        ]);
    }

    /** Ticket de la factura asociada (el que se anula), recargado desde la base. */
    protected function ticket($emisor, $codigo, $sale_id = null)
    {
        $t = AfipTicket::create([
            'afip_information_id' => $emisor->id, 'sale_id' => $sale_id,
            'afip_tipo_comprobante_id' => AfipTipoComprobante::where('codigo', $codigo)->firstOrFail()->id,
            'cbte_tipo' => $codigo,
        ]);
        return AfipTicket::find($t->id);
    }

    /** Helper de NC sin constructor (patrón del test 21), apuntando a la factura asociada. */
    protected function helper($ticket, $clase = AfipNotaCreditoHelper::class)
    {
        $h = (new \ReflectionClass($clase))->newInstanceWithoutConstructor();
        $h->afip_ticket = $ticket;
        return $h;
    }

    /** Seguimiento de la FCE con el estado de aceptación indicado. */
    protected function seguimiento($ticket, $estado)
    {
        FceTracking::create([
            'user_id' => $this->dueno->id, 'afip_ticket_id' => $ticket->id, 'acceptance_status' => $estado,
        ]);
    }

    /** CA1: FCE rechazada por el comprador (201, 206, 211) → la NC manda exactamente 22 = "S". */
    public function test_nc_de_fce_rechazada_manda_22_s()
    {
        $emisor = $this->emisor();
        foreach ([201, 206, 211] as $codigo) {
            $ticket = $this->ticket($emisor, $codigo);
            $this->seguimiento($ticket, 'rejected');
            $this->assertSame([['Id' => 22, 'Valor' => 'S']], $this->helper($ticket)->getOpcionales(), "FCE $codigo");
        }
    }

    /** CA2: pendiente, aceptada o sin seguimiento (NC parcial/ajuste) → 22 = "N". */
    public function test_nc_de_fce_no_rechazada_manda_22_n()
    {
        $emisor = $this->emisor();
        $pendiente = $this->ticket($emisor, 201);
        $this->seguimiento($pendiente, 'pending');
        $aceptada = $this->ticket($emisor, 206);
        $this->seguimiento($aceptada, 'accepted');
        $sin_seguimiento = $this->ticket($emisor, 211);
        foreach ([$pendiente, $aceptada, $sin_seguimiento] as $ticket) {
            $this->assertSame([['Id' => 22, 'Valor' => 'N']], $this->helper($ticket)->getOpcionales(), 'FCE '.$ticket->cbte_tipo);
        }
    }

    /** El "S" depende de LA factura asociada: el rechazo de otra FCE no cuenta. */
    public function test_el_rechazo_de_otra_fce_no_marca_anulacion()
    {
        $emisor = $this->emisor();
        $otra = $this->ticket($emisor, 201);
        $this->seguimiento($otra, 'rejected');
        $propia = $this->ticket($emisor, 201);
        $this->assertSame([['Id' => 22, 'Valor' => 'N']], $this->helper($propia)->getOpcionales());
    }

    /** CA3: la NC de FCE no manda CBU (2101), alias (2102) ni transferencia (27) aunque el emisor los tenga (10172), ni FchVtoPago (10175). */
    public function test_nc_de_fce_no_manda_cbu_alias_sca_ni_vencimiento_de_pago()
    {
        $emisor = $this->emisor(['cbu' => '0170099220000067797370', 'cbu_alias' => 'mi.negocio.pagos']);
        foreach ([201, 206, 211] as $codigo) {
            $ticket = $this->ticket($emisor, $codigo);
            $this->seguimiento($ticket, 'rejected');
            $h = $this->helper($ticket);
            $ids = [];
            foreach ($h->getOpcionales() as $o) {
                $ids[] = (string) $o['Id'];
            }
            $this->assertSame(['22'], $ids, "FCE $codigo");
            $this->assertNull($h->FchVtoPago(), "FCE $codigo");
        }
    }

    /** CA4: la NC común (1, 6, 11) no lleva opcionales (sin 22) ni vencimiento de pago. */
    public function test_nc_comun_no_lleva_opcional_22()
    {
        $emisor = $this->emisor();
        foreach ([1, 6, 11] as $codigo) {
            $h = $this->helper($this->ticket($emisor, $codigo));
            $this->assertNull($h->getOpcionales(), "comprobante $codigo");
            $this->assertNull($h->FchVtoPago(), "comprobante $codigo");
        }
    }

    /** CA5 (opcionales): sin CBU cargado, la NC de FCE arma el 22 sin lanzar excepción. */
    public function test_nc_de_fce_sin_cbu_arma_el_22_sin_excepcion()
    {
        $ticket = $this->ticket($this->emisor(), 201);
        $this->seguimiento($ticket, 'rejected');
        $this->assertSame([['Id' => 22, 'Valor' => 'S']], $this->helper($ticket)->getOpcionales());
    }

    /** CA5 (init): el emisor sin CBU ya no frena la NC de FCE: init() llega a emitir. */
    public function test_init_de_nc_de_fce_no_se_frena_por_falta_de_cbu()
    {
        $emisor = $this->emisor();
        $cliente = Client::create(['user_id' => $this->dueno->id, 'name' => 'Cliente FCE', 'cuit' => '30711111118']);
        $venta = Sale::create([
            'user_id' => $this->dueno->id, 'num' => 91401, 'client_id' => $cliente->id,
            'total' => 1000, 'sub_total' => 1000, 'moneda_id' => 1, 'descuento' => 0,
            'terminada' => 1, 'is_cerrada' => 0, 'save_current_acount' => 0,
        ]);
        $ticket = $this->ticket($emisor, 201, $venta->id);
        $h = $this->helper($ticket, EmisorDeNcSinRed::class);
        $h->sale = $venta;
        $h->init();
        $this->assertTrue($h->llego_a_emitir, 'init() tenía que llegar a emitir sin exigir CBU');
    }
}
