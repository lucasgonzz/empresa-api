<?php

namespace Tests\Feature\Contabilidad;

/**
 * Contabilidad (b1) - asientos de una compra con factura de compra, IVA y percepciones (CA5).
 *
 * El asiento de la COMPRA lleva Mercaderias contra Proveedores por el total de la compra; el de la
 * FACTURA DE COMPRA saca de Mercaderias el IVA credito fiscal y las percepciones (fechado en la
 * emision de la factura). El saldo de cada cuenta tiene que quedar igual al libro de IVA actual.
 *
 * IMPORTANTE (PHP 7.4): el codigo tiene que correr en PHP 7.4 (ver RESTRICCIONES.md de la mision).
 */
class Compra_con_percepciones_Test extends ContabilidadTestCase
{
    /**
     * CA5: factura de compra con neto 10.000 al 21% (IVA 2.100), percepcion de IVA 300 y de IIBB 250:
     * total 12.650 y cuenta corriente del proveedor 12.650.
     *
     * @group contabilidad
     * @test
     */
    public function test_compra_con_iva_y_percepciones()
    {
        $this->activar_contabilidad();

        $proveedor = $this->crear_proveedor_cc('zz Proveedor contable compra');

        $compra = $this->compra_con_factura($proveedor, 10000, 2100, 300, 250, '2030-06-01');

        $this->assertEqualsWithDelta(12650, (float) $compra->total, self::DELTA, 'Precondicion: el total de la compra es el de la factura.');

        $this->procesar();

        /* Saldos del caso (debe - haber). */
        $this->assertEqualsWithDelta(10000, $this->delta('1.1.06.01'), self::DELTA, 'Mercaderias');
        $this->assertEqualsWithDelta(2100, $this->delta('1.1.05.01'), self::DELTA, 'IVA credito fiscal');
        $this->assertEqualsWithDelta(300, $this->delta('1.1.05.02'), self::DELTA, 'Percepciones de IVA');
        $this->assertEqualsWithDelta(250, $this->delta('1.1.05.03'), self::DELTA, 'Percepciones de IIBB');
        $this->assertEqualsWithDelta(-12650, $this->delta('2.1.01'), self::DELTA, 'Proveedores');

        /* Asiento de la compra: Mercaderias contra Proveedores por el total. */
        $de_la_compra = $this->activos_de('provider_orders', $compra->id);

        $this->assertCount(1, $de_la_compra, 'La compra tiene un unico asiento activo.');

        $this->assert_lineas($de_la_compra[0]->id, [
            '1.1.06.01' => [12650, 0],
            '2.1.01'    => [0, 12650],
        ], 'Asiento de la compra');

        $this->assert_balancea($de_la_compra[0]->id);

        /* Asiento de la factura de compra: IVA y percepciones contra Mercaderias. */
        $facturas = \Illuminate\Support\Facades\DB::table('provider_order_afip_tickets')->where('provider_order_id', $compra->id)->pluck('id')->all();

        $this->assertCount(1, $facturas, 'Precondicion: la compra tiene una factura.');

        $de_la_factura = $this->activos_de('provider_order_afip_tickets', $facturas[0]);

        $this->assertCount(1, $de_la_factura, 'La factura de compra tiene su propio asiento.');
        $this->assertEquals('2030-06-01', substr((string) $de_la_factura[0]->date, 0, 10), 'Se fecha en la emision de la factura (issued_at).');

        $this->assert_lineas($de_la_factura[0]->id, [
            '1.1.05.01' => [2100, 0],
            '1.1.05.02' => [300, 0],
            '1.1.05.03' => [250, 0],
            '1.1.06.01' => [0, 2650],
        ], 'Asiento de la factura de compra');

        $this->assert_balancea($de_la_factura[0]->id);
    }

    /**
     * CA5 (fecha): una factura emitida otro dia lleva su asiento en esa fecha; el de la compra queda
     * en el dia de la compra.
     *
     * @group contabilidad
     * @test
     */
    public function test_factura_de_compra_se_fecha_en_su_emision()
    {
        $this->activar_contabilidad();

        $proveedor = $this->crear_proveedor_cc('zz Proveedor contable fecha');

        $compra = $this->compra_con_factura($proveedor, 10000, 2100, 0, 0, '2030-06-10');

        $this->procesar();

        $de_la_compra = $this->activos_de('provider_orders', $compra->id);

        $this->assertCount(1, $de_la_compra);
        $this->assertEquals('2030-06-01', substr((string) $de_la_compra[0]->date, 0, 10), 'El asiento de la compra va en el dia de la compra.');

        $facturas = \Illuminate\Support\Facades\DB::table('provider_order_afip_tickets')->where('provider_order_id', $compra->id)->pluck('id')->all();

        $de_la_factura = $this->activos_de('provider_order_afip_tickets', $facturas[0]);

        $this->assertCount(1, $de_la_factura);
        $this->assertEquals('2030-06-10', substr((string) $de_la_factura[0]->date, 0, 10), 'El asiento de la factura va en issued_at.');
    }
}
