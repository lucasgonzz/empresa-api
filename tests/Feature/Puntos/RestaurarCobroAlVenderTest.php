<?php

namespace Tests\Feature\Puntos;

use App\Models\CurrentAcount;
use App\Models\MovimientoCaja;
use App\Models\PuntosReglaDeVenta;

class RestaurarCobroAlVenderTest extends PuntosPorMedioDePagoTestCase
{
    public function test_restaurar_una_venta_mixta_recupera_su_cobro_dirigido(): void
    {
        $this->dar_extencion();
        $this->programa_de_masquito();
        $cuenta_anterior = $this->vender_a_cuenta_corriente();
        $caja = $this->caja_abierta();
        $venta = $this->vender_a_cuenta_corriente([
            $this->cobro_al_vender(self::TRANSFERENCIA, self::MITAD_VENTA, $caja->id),
        ]);

        $cobro_id = PuntosReglaDeVenta::where('sale_id', $venta->id)->value('cobro_current_acount_id');
        $debito_anterior = $this->debito_de_la_venta($venta)->id;
        $lote_id = $this->lote_de_la_venta($venta)->id;
        $movimientos_de_caja = MovimientoCaja::where('caja_id', $caja->id)->count();
        $this->assertEquals($debito_anterior, CurrentAcount::findOrFail($cobro_id)->to_pay_id);

        $this->deleteJson('api/sale/'.$venta->id)->assertStatus(200);
        $this->assertNull(CurrentAcount::findOrFail($cobro_id)->to_pay_id);
        $this->assertSame('pagandose', $this->debito_de_la_venta($cuenta_anterior)->status);

        $this->putJson('api/papelera/restaurar/sale/'.$venta->id)->assertStatus(200);

        $debito_restaurado = $this->debito_de_la_venta($venta);
        $this->assertNotEquals($debito_anterior, $debito_restaurado->id);
        $this->assertEquals($debito_restaurado->id, CurrentAcount::findOrFail($cobro_id)->to_pay_id);
        $this->assertSame('pagandose', $debito_restaurado->status);
        $this->assertSame('sin_pagar', $this->debito_de_la_venta($cuenta_anterior)->status);
        $this->assertSame($movimientos_de_caja, MovimientoCaja::where('caja_id', $caja->id)->count());
        $this->assertCount(1, $this->movimientos_de_la_venta($venta, 'ganados'));
        $this->assertEquals($lote_id, $this->lote_de_la_venta($venta)->id);
        $this->assertEqualsWithDelta(1, $this->puntos_de_la_venta($venta), self::DELTA);
    }
}
