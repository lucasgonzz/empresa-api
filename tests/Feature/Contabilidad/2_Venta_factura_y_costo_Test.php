<?php

namespace Tests\Feature\Contabilidad;

use Illuminate\Support\Facades\DB;

/**
 * Contabilidad (b1) - asientos de una venta: a cuenta corriente con factura A y costo (CA3) y de
 * contado a una caja (CA4).
 *
 * El asiento de la VENTA lleva Deudores (o la caja) contra Ventas por el total y el costo de ventas
 * contra Mercaderias; el de la FACTURA lleva el IVA por separado (Ventas contra IVA debito fiscal),
 * fechado en la emision del comprobante.
 *
 * IMPORTANTE (PHP 7.4): el codigo tiene que correr en PHP 7.4 (ver RESTRICCIONES.md de la mision).
 */
class Venta_factura_y_costo_Test extends ContabilidadTestCase
{
    /**
     * CA3: articulo de costo neto 600, venta a cuenta corriente de 1 u por 1.210 y factura A con IVA
     * 210 el mismo dia. Saldos y asientos exactos.
     *
     * @group contabilidad
     * @test
     */
    public function test_venta_factura_a_deudores_ventas_iva_y_costo()
    {
        $this->activar_contabilidad();

        $articulo = $this->articulo_con_costo('zz Articulo venta contable', 600);

        $venta = $this->venta_a_cuenta_corriente($articulo, 1, 1210);

        $ticket = $this->facturar_venta($venta, 210);

        $this->procesar();

        /* Saldos del caso (debe - haber): Deudores 1.210 D, Ventas 1.000 H, IVA debito 210 H, CMV 600 D, Mercaderias 600 H. */
        $this->assertEqualsWithDelta(1210, $this->delta('1.1.03'), self::DELTA, 'Deudores por ventas');
        $this->assertEqualsWithDelta(-1000, $this->delta('4.1'), self::DELTA, 'Ventas');
        $this->assertEqualsWithDelta(-210, $this->delta('2.1.03'), self::DELTA, 'IVA debito fiscal');
        $this->assertEqualsWithDelta(600, $this->delta('5.1'), self::DELTA, 'Costo de mercaderias vendidas');
        $this->assertEqualsWithDelta(-600, $this->delta('1.1.06.01'), self::DELTA, 'Mercaderias');

        /* Asiento de la venta. */
        $de_la_venta = $this->activos_de('sales', $venta->id);

        $this->assertCount(1, $de_la_venta, 'La venta tiene un unico asiento activo.');
        $this->assertStringStartsWith('Venta N° ', $de_la_venta[0]->description);
        $this->assertEquals('2030-06-01', substr((string) $de_la_venta[0]->date, 0, 10), 'El asiento de la venta lleva la fecha de la venta.');
        $this->assertEquals(1, (int) $de_la_venta[0]->version);

        $this->assert_lineas($de_la_venta[0]->id, [
            '1.1.03'    => [1210, 0],
            '4.1'       => [0, 1210],
            '5.1'       => [600, 0],
            '1.1.06.01' => [0, 600],
        ], 'Asiento de la venta');

        $this->assert_balancea($de_la_venta[0]->id);

        /* Asiento de la factura: Ventas contra IVA debito por el IVA. */
        $de_la_factura = $this->activos_de('afip_tickets', $ticket->id);

        $this->assertCount(1, $de_la_factura, 'La factura tiene su propio asiento activo.');
        $this->assertStringStartsWith('Factura A', $de_la_factura[0]->description);
        $this->assertEquals('2030-06-01', substr((string) $de_la_factura[0]->date, 0, 10), 'El asiento de la factura se fecha en la emision.');

        $this->assert_lineas($de_la_factura[0]->id, [
            '4.1'    => [210, 0],
            '2.1.03' => [0, 210],
        ], 'Asiento de la factura');

        $this->assert_balancea($de_la_factura[0]->id);
    }

    /**
     * CA3 (fecha): si la factura se emite otro dia, su asiento va en la fecha de emision y el de la
     * venta no se toca (por eso no hay contraasientos por facturar despues).
     *
     * @group contabilidad
     * @test
     */
    public function test_factura_de_otro_dia_se_fecha_en_su_emision_sin_tocar_la_venta()
    {
        $this->activar_contabilidad();

        $articulo = $this->articulo_con_costo('zz Articulo factura posterior', 600);

        $venta = $this->venta_a_cuenta_corriente($articulo, 1, 1210);

        $this->procesar();

        $asiento_de_la_venta = $this->activos_de('sales', $venta->id)[0];

        $ticket = $this->facturar_venta($venta, 210, '2030-06-05');

        $this->procesar();

        $de_la_factura = $this->activos_de('afip_tickets', $ticket->id);

        $this->assertCount(1, $de_la_factura);
        $this->assertEquals('2030-06-05', substr((string) $de_la_factura[0]->date, 0, 10));

        /* La venta sigue con su asiento original: ni version nueva ni contraasiento. */
        $this->assertCount(1, $this->asientos_de('sales', $venta->id), 'Facturar despues no toca el asiento de la venta.');
        $this->assertEquals($asiento_de_la_venta->id, $this->activos_de('sales', $venta->id)[0]->id);
        $this->assertEquals($asiento_de_la_venta->hash, $this->activos_de('sales', $venta->id)[0]->hash);
    }

    /**
     * CA4: consumidor final, 1.000 en efectivo a la caja "Mostrador", sin factura, costo 600. El
     * movimiento de caja (concepto Venta) NO genera otro asiento: la caja queda en 1.000, no en 2.000.
     *
     * @group contabilidad
     * @test
     */
    public function test_venta_de_contado_va_a_la_caja_sin_duplicar()
    {
        $this->activar_contabilidad();

        $caja = $this->crear_caja_abierta('Mostrador');

        $articulo = $this->articulo_con_costo('zz Articulo contado contable', 600);

        $venta = $this->venta_de_contado($articulo, 1, 1000, $caja);

        $this->procesar();

        $this->assertEquals(
            1,
            DB::table('movimiento_cajas')->where('sale_id', $venta->id)->count(),
            'Precondicion: la venta de contado dejo su movimiento de caja concepto Venta.'
        );

        $this->assertEqualsWithDelta(1000, $this->delta_por_nombre('Mostrador'), self::DELTA, 'La caja Mostrador queda en 1.000 (no 2.000).');
        $this->assertEqualsWithDelta(-1000, $this->delta('4.1'), self::DELTA, 'Ventas');
        $this->assertEqualsWithDelta(600, $this->delta('5.1'), self::DELTA, 'Costo de mercaderias vendidas');
        $this->assertEqualsWithDelta(-600, $this->delta('1.1.06.01'), self::DELTA, 'Mercaderias');

        $de_la_venta = $this->activos_de('sales', $venta->id);

        $this->assertCount(1, $de_la_venta);

        /* La subcuenta de la caja se crea sola al primer uso: su codigo depende de las cajas que ya tenia el dueño. */
        $codigo_de_la_caja = DB::table('accounting_accounts')->where('user_id', $this->usuario()->id)->where('name', 'Mostrador')->value('code');

        $this->assertNotNull($codigo_de_la_caja, 'La primera venta a la caja Mostrador crea su subcuenta.');
        $this->assertStringStartsWith('1.1.01.', $codigo_de_la_caja, 'La subcuenta cuelga de 1.1.01 Caja y bancos.');

        $this->assert_lineas($de_la_venta[0]->id, [
            $codigo_de_la_caja => [1000, 0],
            '4.1'       => [0, 1000],
            '5.1'       => [600, 0],
            '1.1.06.01' => [0, 600],
        ], 'Asiento de la venta de contado');

        /* Ningun asiento nace del movimiento de caja de la venta. */
        $movimiento_ids = DB::table('movimiento_cajas')->where('sale_id', $venta->id)->pluck('id')->all();

        $this->assertEquals(
            0,
            DB::table('journal_entries')->where('user_id', $this->usuario()->id)->where('source_type', 'movimiento_cajas')->whereIn('source_id', $movimiento_ids)->count(),
            'El movimiento de caja de una venta no genera asiento propio.'
        );
    }
}
