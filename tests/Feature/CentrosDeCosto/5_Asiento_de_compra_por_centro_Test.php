<?php

namespace Tests\Feature\CentrosDeCosto;

/**
 * Centros de costo (d1) - el asiento de una compra abre Mercaderias por centro (CA9), decision 4 del plan.
 *
 * Compra de total 12.100 (neto 10.000 + IVA 2.100) repartida 50/50 entre HEL y POL:
 *  - asiento de la compra: D Mercaderias 6.050 HEL, D Mercaderias 6.050 POL, H Proveedores 12.100 (sin centro);
 *  - asiento de su factura: D IVA credito fiscal 2.100, H Mercaderias 1.050 HEL y H Mercaderias 1.050 POL;
 *  - Mercaderias filtrada por HEL: 6.050 - 1.050 = 5.000 (lo comprado neto de IVA para ese centro).
 *
 * IMPORTANTE (PHP 7.4): el codigo tiene que correr en PHP 7.4 (ver RESTRICCIONES.md de la mision).
 */
class Asiento_de_compra_por_centro_Test extends CentrosDeCostoTestCase
{
    /**
     * CA9: los renglones de la compra y de su factura, y el mayor de Mercaderias filtrado por HEL (5.000).
     *
     * @group centros_de_costo
     * @test
     */
    public function test_compra_y_factura_por_centro()
    {
        list($hel, $pol) = $this->escenario_base();

        $proveedor = $this->crear_proveedor_cc('zz Proveedor asiento centros');
        $articulo = $this->articulo_al_21();

        $compra = $this->compra_con_centros($proveedor, $articulo, [$this->imputacion($hel, 50), $this->imputacion($pol, 50)]);

        $facturas = $this->facturas_de($compra);

        $this->assertCount(1, $facturas, 'Precondicion: la compra automatica tiene su factura con IVA.');

        $this->procesar();

        $de_la_compra = $this->activos_de('provider_orders', $compra->id);

        $this->assertCount(1, $de_la_compra, 'La compra tiene un unico asiento activo.');

        $this->assertEquals([
            ['code' => '1.1.06.01', 'name' => 'Mercaderías', 'debit' => 6050.0, 'credit' => 0.0, 'centro' => 'HEL'],
            ['code' => '1.1.06.01', 'name' => 'Mercaderías', 'debit' => 6050.0, 'credit' => 0.0, 'centro' => 'POL'],
            ['code' => '2.1.01', 'name' => 'Proveedores', 'debit' => 0.0, 'credit' => 12100.0, 'centro' => null],
        ], $this->lineas_con_centro($de_la_compra[0]->id), 'Asiento de la compra');

        $de_la_factura = $this->activos_de('provider_order_afip_tickets', $facturas[0]);

        $this->assertCount(1, $de_la_factura, 'La factura de compra tiene un unico asiento activo.');

        $this->assertEquals([
            ['code' => '1.1.05.01', 'name' => 'IVA crédito fiscal', 'debit' => 2100.0, 'credit' => 0.0, 'centro' => null],
            ['code' => '1.1.06.01', 'name' => 'Mercaderías', 'debit' => 0.0, 'credit' => 1050.0, 'centro' => 'HEL'],
            ['code' => '1.1.06.01', 'name' => 'Mercaderías', 'debit' => 0.0, 'credit' => 1050.0, 'centro' => 'POL'],
        ], $this->lineas_con_centro($de_la_factura[0]->id), 'Asiento de la factura de compra');

        $this->assert_balancea($de_la_compra[0]->id);
        $this->assert_balancea($de_la_factura[0]->id);

        /* Mayor de Mercaderias filtrado por centro: lo comprado, neto de IVA, para ese centro. */
        $mercaderias = $this->cuenta_id('1.1.06.01');

        $mayor = $this->getJson('api/contabilidad/mayor?cuenta_id='.$mercaderias.'&desde='.self::DESDE.'&hasta='.self::HASTA.'&cost_center_id='.$hel->id);

        $mayor->assertStatus(200);

        $this->assertEqualsWithDelta(0, (float) $mayor->json('opening_balance'), self::DELTA, 'Saldo anterior del centro.');
        $this->assertEqualsWithDelta(5000, (float) $mayor->json('closing_balance'), self::DELTA, 'Mercaderias de HEL: 6.050 - 1.050.');
        $this->assertCount(2, $mayor->json('models'), 'Dos movimientos de HEL: la compra y su factura.');
    }

    /**
     * CA9 (extension del cambio de distribucion a la compra): pasar la compra a 70/30 re-asienta la compra y
     * su factura, y Mercaderias queda 7.000 en HEL y 3.000 en POL (neto de IVA).
     *
     * @group centros_de_costo
     * @test
     */
    public function test_cambiar_la_distribucion_de_la_compra_reasienta_la_factura()
    {
        list($hel, $pol) = $this->escenario_base();

        $proveedor = $this->crear_proveedor_cc('zz Proveedor cambia distribucion');
        $articulo = $this->articulo_al_21();

        $compra = $this->compra_con_centros($proveedor, $articulo, [$this->imputacion($hel, 50), $this->imputacion($pol, 50)]);

        $this->procesar();

        $this->avanzar_reloj();

        $this->putJson(
            'api/provider-order/'.$compra->id,
            $this->payload_de_compra($proveedor, $articulo, 10000, [$this->imputacion($hel, 70), $this->imputacion($pol, 30)])
        )->assertStatus(200);

        $this->procesar();

        $mercaderias = $this->cuenta_id('1.1.06.01');

        $this->assertEqualsWithDelta(7000, $this->saldo_de_cuenta_por_centro($mercaderias, $hel->id), self::DELTA, 'Mercaderias de HEL (70% del neto).');
        $this->assertEqualsWithDelta(3000, $this->saldo_de_cuenta_por_centro($mercaderias, $pol->id), self::DELTA, 'Mercaderias de POL (30% del neto).');
    }
}
