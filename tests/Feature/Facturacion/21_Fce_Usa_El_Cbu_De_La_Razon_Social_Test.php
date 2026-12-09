<?php

namespace Tests\Feature\Facturacion;

use App\Http\Controllers\Helpers\Afip\AfipNotaCreditoHelper;
use App\Http\Controllers\Helpers\Afip\AfipWsfeHelper;
use App\Http\Controllers\Helpers\Afip\TransporteDeFacturaHelper;
use App\Models\AfipInformation;
use App\Models\AfipTicket;
use App\Models\Article;
use App\Models\AfipTipoComprobante;
use App\Models\Client;
use App\Models\IvaCondition;
use App\Models\Sale;
use Illuminate\Support\Facades\Auth;
use Tests\EmpresaTestCase;

/**
 * Misión fce-cbu-fijo — la Factura de Crédito Electrónica MiPyME (201/206/211 y sus NC) mandaba a ARCA
 * un CBU fijo (el de un tercero) para TODO cliente. Ahora el CBU (y el alias) salen de la razón social
 * emisora (`afip_informations.cbu` / `cbu_alias`) y, sin CBU, la emisión se frena antes de llamar a ARCA.
 *
 * CA1: con CBU cargado, el opcional 2101 lleva ESE CBU (y 2102 el alias si hay).
 * CA2: sin CBU, el endpoint real responde 422 con un mensaje claro, no crea ticket y no llama al WS.
 * CA3: ningún camino manda el CBU fijo viejo (ni el código fuente lo conserva).
 */
class Fce_Usa_El_Cbu_De_La_Razon_Social_Test extends EmpresaTestCase
{
    const CBU_VIEJO = '0070177420000002704140';
    const CBU_PROPIO = '0170099220000067797370';

    protected $dueno;
    protected $transporte;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dueno = Auth::user();
        $this->transporte = new TransporteFceSimulado();
        $this->app->instance(TransporteDeFacturaHelper::class, $this->transporte);
    }

    /** Emisor Responsable Inscripto con los datos de CBU indicados. */
    protected function emisor(array $extra = [])
    {
        return AfipInformation::create($extra + [
            'user_id' => $this->dueno->id, 'cuit' => '20111111112', 'punto_venta' => 9,
            'razon_social' => 'Emisor FCE',
            'iva_condition_id' => IvaCondition::where('name', 'Responsable inscripto')->firstOrFail()->id,
        ]);
    }

    protected function tipo($codigo)
    {
        return AfipTipoComprobante::where('codigo', $codigo)->firstOrFail();
    }

    /** Ticket en memoria listo para que los helpers armen los opcionales. */
    protected function ticket($emisor, $codigo)
    {
        $t = AfipTicket::create([
            'afip_information_id' => $emisor->id,
            'afip_tipo_comprobante_id' => $this->tipo($codigo)->id, 'cbte_tipo' => $codigo,
        ]);
        return AfipTicket::find($t->id);
    }

    protected function helper($clase, $ticket)
    {
        $h = (new \ReflectionClass($clase))->newInstanceWithoutConstructor();
        $h->afip_ticket = $ticket;
        return $h;
    }

    protected function ids($opcionales)
    {
        $m = [];
        foreach ($opcionales as $o) {
            $m[(string) $o['Id']] = $o['Valor'];
        }
        return $m;
    }

    /** CA1 (emisión): la FCE manda el CBU y el alias del emisor, y mantiene la opción SCA. */
    public function test_fce_manda_el_cbu_y_el_alias_del_emisor()
    {
        $emisor = $this->emisor(['cbu' => self::CBU_PROPIO, 'cbu_alias' => 'mi.negocio.pagos']);
        foreach ([201, 206, 211] as $codigo) {
            $ids = $this->ids($this->helper(AfipWsfeHelper::class, $this->ticket($emisor, $codigo))->getOpcionales());
            $this->assertSame(self::CBU_PROPIO, $ids['2101'], "FCE $codigo");
            $this->assertSame('mi.negocio.pagos', $ids['2102']);
            $this->assertSame('SCA', $ids['27']);
        }
    }

    /**
     * La nota de crédito de FCE NO manda el CBU del emisor: ARCA la rechaza con el error 10172 (en NC/ND de FCE
     * no se informan CBU 2101, alias 2102 ni transferencia 27). Reemplaza al antiguo test de la NC con CBU.
     * Lo que sí manda la NC (opcional 22) se prueba en el test 22.
     */
    public function test_nota_de_credito_de_fce_no_manda_el_cbu_del_emisor()
    {
        $emisor = $this->emisor(['cbu' => self::CBU_PROPIO]);
        $ids = $this->ids($this->helper(AfipNotaCreditoHelper::class, $this->ticket($emisor, 201))->getOpcionales());
        $this->assertArrayNotHasKey('2101', $ids);
        $this->assertArrayNotHasKey('2102', $ids);
        $this->assertArrayNotHasKey('27', $ids);
    }

    /** CA3: sin CBU cargado el helper se niega a armar opcionales: jamás devuelve el CBU fijo. */
    public function test_sin_cbu_los_helpers_no_arman_opcionales_ni_mandan_el_fijo()
    {
        $emisor = $this->emisor();
        $h = $this->helper(AfipWsfeHelper::class, $this->ticket($emisor, 201));
        try {
            $opcionales = $h->getOpcionales();
            $this->fail('Con emisor sin CBU no tenía que devolver opcionales: '.json_encode($opcionales));
        } catch (\Throwable $e) {
            $this->assertStringContainsString('CBU', $e->getMessage());
            $this->assertStringNotContainsString(self::CBU_VIEJO, $e->getMessage());
        }
        // La NC de FCE no usa CBU (ARCA 10172): no lanza excepción por falta de CBU ni lo manda (ver test 22).
        $nc = $this->helper(AfipNotaCreditoHelper::class, $this->ticket($emisor, 201));
        $this->assertNotContains('2101', array_map('strval', array_column($nc->getOpcionales(), 'Id')));
    }

    /** Las facturas comunes (no FCE) siguen sin opcionales ni vencimiento de pago. */
    public function test_factura_comun_no_lleva_opcionales()
    {
        $h = $this->helper(AfipWsfeHelper::class, $this->ticket($this->emisor(), 1));
        $this->assertNull($h->getOpcionales());
        $this->assertNull($h->FchVtoPago());
    }

    /** CA2: endpoint real, FCE sin CBU → 422 claro, sin ticket y sin llamar a ARCA. */
    public function test_emitir_fce_sin_cbu_se_frena_antes_de_arca()
    {
        $emisor = $this->emisor();
        $venta = $this->venta();
        $r = $this->postJson('api/afip-ticket', [
            'sale_id' => $venta->id, 'ventas_afip_information_id' => $emisor->id,
            'afip_tipo_comprobante_id' => $this->tipo(201)->id, 'afip_fecha_emision' => date('Y-m-d'),
        ]);
        $r->assertStatus(422);
        $this->assertStringContainsString('CBU', $r->json('message'));
        $this->assertSame(0, $venta->afip_tickets()->count());
        $this->assertSame(0, $this->transporte->emisiones);
    }

    /** CA1: con CBU cargado la misma emisión sale al transporte. */
    public function test_emitir_fce_con_cbu_llega_al_transporte()
    {
        $emisor = $this->emisor(['cbu' => self::CBU_PROPIO]);
        $venta = $this->venta();
        $r = $this->postJson('api/afip-ticket', [
            'sale_id' => $venta->id, 'ventas_afip_information_id' => $emisor->id,
            'afip_tipo_comprobante_id' => $this->tipo(201)->id, 'afip_fecha_emision' => date('Y-m-d'),
        ]);
        $this->assertSame(201, $r->status(), (string) $r->getContent());
        $this->assertSame(1, $this->transporte->emisiones);
    }

    /** Un CBU mal formado (no son 22 dígitos) también frena: ARCA lo rechazaría. */
    public function test_cbu_mal_formado_se_frena()
    {
        $emisor = $this->emisor(['cbu' => '123']);
        $venta = $this->venta();
        $this->postJson('api/afip-ticket', [
            'sale_id' => $venta->id, 'ventas_afip_information_id' => $emisor->id,
            'afip_tipo_comprobante_id' => $this->tipo(201)->id, 'afip_fecha_emision' => date('Y-m-d'),
        ])->assertStatus(422);
        $this->assertSame(0, $this->transporte->emisiones);
    }

    /** El formulario guarda el CBU y el alias por el endpoint real, y no los pisa si no vienen. */
    public function test_el_endpoint_de_razon_social_guarda_cbu_y_alias()
    {
        $emisor = $this->emisor();
        $this->putJson('api/afip-information/'.$emisor->id, [
            'razon_social' => 'Emisor FCE', 'cuit' => '20111111112', 'punto_venta' => 9, 'afip_ticket_production' => 0,
            'iva_condition_id' => $emisor->iva_condition_id,
            'cbu' => self::CBU_PROPIO.' ', 'cbu_alias' => 'mi.alias',
        ])->assertStatus(200);
        $this->assertSame(self::CBU_PROPIO, $emisor->fresh()->cbu);
        $this->assertSame('mi.alias', $emisor->fresh()->cbu_alias);
        $this->putJson('api/afip-information/'.$emisor->id, [
            'razon_social' => 'Emisor FCE', 'cuit' => '20111111112', 'punto_venta' => 9, 'afip_ticket_production' => 0,
            'iva_condition_id' => $emisor->iva_condition_id,
        ])->assertStatus(200);
        $this->assertSame(self::CBU_PROPIO, $emisor->fresh()->cbu);
    }

    /** Un intento pendiente firmado antes del CBU sigue pudiendo consultarse: la firma ignora el CBU. */
    public function test_la_firma_no_depende_del_cbu_y_un_intento_pendiente_no_pide_cbu()
    {
        $emisor = $this->emisor();
        $venta = $this->venta();
        AfipTicket::create([
            'sale_id' => $venta->id, 'afip_information_id' => $emisor->id, 'cbte_numero' => 77,
            'afip_tipo_comprobante_id' => $this->tipo(201)->id, 'cbte_tipo' => 201,
        ]);
        $datos = ['sale_id' => $venta->id, 'afip_information_id' => $emisor->id,
            'afip_tipo_comprobante_id' => $this->tipo(201)->id, 'afip_fecha_emision' => date('Y-m-d')];
        // Sin CBU cargado: no se rechaza porque el intento ya salió con número.
        $sin = \App\Http\Controllers\Helpers\Afip\FacturaDeVentaHelper::preparar($datos, $this->dueno->id);
        $emisor->update(['cbu' => self::CBU_PROPIO, 'cbu_alias' => 'otro.alias']);
        $con = \App\Http\Controllers\Helpers\Afip\FacturaDeVentaHelper::preparar($datos, $this->dueno->id);
        $this->assertSame($sin['firma_contenido'], $con['firma_contenido']);
    }

    /** CA3: el CBU de otro negocio no puede quedar escrito en el código. */
    public function test_el_cbu_fijo_no_esta_en_el_codigo()
    {
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(app_path(), \FilesystemIterator::SKIP_DOTS));
        foreach ($it as $f) {
            if ($f->getExtension() === 'php' && $f->getSize() < 2000000) {
                $this->assertStringNotContainsString(self::CBU_VIEJO, file_get_contents($f->getPathname()), $f->getPathname());
            }
        }
    }

    protected function venta()
    {
        $cliente = Client::create(['user_id' => $this->dueno->id, 'name' => 'Cliente con CUIT', 'cuit' => '30711111118']);
        $venta = Sale::create([
            'user_id' => $this->dueno->id, 'num' => 91301, 'client_id' => $cliente->id,
            'total' => 1000, 'sub_total' => 1000, 'moneda_id' => 1, 'descuento' => 0,
            'terminada' => 1, 'is_cerrada' => 0, 'save_current_acount' => 0,
        ]);
        $articulo = Article::where('user_id', $this->dueno->id)->firstOrFail();
        $venta->articles()->attach($articulo->id, ['amount' => 1, 'price' => 1000, 'cost' => 500]);
        return $venta;
    }
}

/** Transporte que cuenta las emisiones y no sale a la red. */
class TransporteFceSimulado extends TransporteDeFacturaHelper
{
    public $emisiones = 0;

    public function emitir($ticket): void
    {
        $this->emisiones++;
        $ticket->update(['cbte_numero' => $ticket->id, 'cbte_tipo' => $ticket->afip_tipo_comprobante->codigo,
            'imp_total_enviado' => $ticket->sale->total, 'cae' => 'cae-'.$ticket->id, 'resultado' => 'A',
            'importe_total' => $ticket->sale->total, 'importe_iva' => 0, 'moneda_id' => 'PES']);
    }

    public function conciliar($ticket): void {}
    public function consultar($ticket): void {}
}
