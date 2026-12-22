<?php

namespace Tests\Feature\CobrosPorEntregar;

/**
 * Archivo 4 — CA4: con la opción PRENDIDA, una venta a CUENTA CORRIENTE con entrega programada y
 * SIN anticipo no computa nada en la caja hasta que se recibe el dinero, y el pago íntegro del
 * día de la entrega cae en ese día.
 *
 * Escenario: venta a CC de $1.000.000 el lunes 14/12/2026 sin cobrar nada, entrega y cobro
 * completo el miércoles 16/12.
 *
 * Fallan HOY por la columna de la opción inexistente (`prender_opcion()`), aunque el comportamiento
 * de la cuenta corriente ya sea el pedido: son la red que impide que la implementación lo rompa
 * (por ejemplo, contando la venta a CC como cobro de mostrador al "reconocer" las pendientes).
 *
 * @group cobros_por_entregar
 */
class Pago_integro_al_entregar_Test extends CobrosPorEntregarTestCase
{
    /**
     * Sin anticipo: el lunes no hay ingreso en ninguna de las tres superficies, no se mueve ninguna
     * caja y el cliente debe el millón entero.
     *
     * @test
     */
    public function test_sin_anticipo_no_hay_ingreso_hasta_el_pago()
    {
        $this->prender_opcion(1);
        $this->en_lunes();

        $marca_de_movimientos = $this->max_id_movimiento_caja();

        $venta = $this->vender_cc_pendiente(null);

        // Flujo de caja del lunes: nada en mostrador, nada en cobranzas.
        $this->assertEqualsWithDelta(0, $this->cobros_mostrador(self::LUNES), self::DELTA, 'La venta a CC pendiente no es un cobro de mostrador.');
        $this->assertEqualsWithDelta(0, $this->cobranzas_cc(self::LUNES), self::DELTA, 'No se recibió dinero: ninguna cobranza.');
        $this->assertEqualsWithDelta(0, $this->total_ingresos(self::LUNES), self::DELTA);

        // Caja vieja del lunes: nada.
        $this->assertEqualsWithDelta(0, $this->caja_vieja(self::LUNES), self::DELTA, 'Caja vieja del lunes en cero.');

        // Ninguna caja se movió.
        $this->assertEquals($marca_de_movimientos, $this->max_id_movimiento_caja(), 'No hay movimientos de caja nuevos.');
        $this->assertCount(0, $this->movimientos_de($venta));

        // La deuda es la venta entera, sin pagos.
        $this->assertEqualsWithDelta(self::TOTAL, $this->saldo_del_escenario(), self::DELTA, 'El cliente debe el millón.');
        $this->assertEquals('sin_pagar', $this->debito_de($venta)->status);
        $this->assertCount(0, $this->haberes_del_cliente()->where('sale_id', $venta->id), 'Sin pagos.');
    }

    /**
     * El miércoles se cobra el millón con caja: un solo pago y un solo movimiento, ambos del
     * miércoles; el lunes sigue en cero y entregar la venta no agrega nada.
     *
     * @test
     */
    public function test_un_solo_pago_y_movimiento_en_la_fecha_real()
    {
        $this->prender_opcion(1);
        $this->en_lunes();

        $venta = $this->vender_cc_pendiente(null);

        $haberes_antes = $this->haberes_del_cliente()->count();

        $this->en_miercoles();

        $marca_de_movimientos = $this->max_id_movimiento_caja();

        $pago = $this->cobrar_saldo(self::TOTAL);

        // Un solo pago, con la fecha real del cobro.
        $this->assertCount($haberes_antes + 1, $this->haberes_del_cliente(), 'Un solo pago nuevo.');
        $this->assertEqualsWithDelta(self::TOTAL, (float) $pago->haber, self::DELTA);
        $this->assertEquals(self::MIERCOLES, $pago->created_at->toDateString(), 'El pago es del miércoles.');

        // Un solo movimiento de caja, también del miércoles.
        $movimientos = \App\Models\MovimientoCaja::where('id', '>', $marca_de_movimientos)->orderBy('id')->get();

        $this->assertCount(1, $movimientos, 'Un solo movimiento de caja.');
        $this->assertEqualsWithDelta(self::TOTAL, (float) $movimientos->first()->ingreso, self::DELTA);
        $this->assertEquals(self::MIERCOLES, $movimientos->first()->created_at->toDateString());

        // Cuenta saldada.
        $this->assertEqualsWithDelta(0, $this->saldo_del_escenario(), self::DELTA);
        $this->assertEquals('pagado', $this->debito_de($venta)->status);

        // Entregar no agrega ni mueve plata.
        $antes = $this->foto_de_plata();

        $this->marcar_entregada($venta);

        $this->assertEquals($antes, $this->foto_de_plata(), 'Entregar la venta no agrega nada.');

        // Reportes: el millón es del miércoles y el lunes sigue en cero.
        $this->assertEqualsWithDelta(self::TOTAL, $this->cobranzas_cc(self::MIERCOLES), self::DELTA, 'El miércoles entra el millón.');
        $this->assertEqualsWithDelta(0, $this->cobros_mostrador(self::MIERCOLES), self::DELTA, 'Y no se cuenta además como mostrador.');
        $this->assertEqualsWithDelta(self::TOTAL, $this->caja_vieja(self::MIERCOLES), self::DELTA);

        $this->assertEqualsWithDelta(0, $this->total_ingresos(self::LUNES), self::DELTA, 'El lunes sigue en cero.');
        $this->assertEqualsWithDelta(0, $this->caja_vieja(self::LUNES), self::DELTA);
    }
}
