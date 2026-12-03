<?php

namespace Tests\Feature\Remitos;

use Illuminate\Support\Facades\DB;

/**
 * Factura de remitos (a3b) - la factura agrupada de remitos, sus importes y lo que NO toca.
 *
 * Cubre CA1 a CA8 del plan: una factura de dos ventas con ARCA local (sin red), que no mueve stock
 * ni deuda, el mismo articulo de dos remitos en un solo renglon, la factura parcial y despues el
 * resto, el descuento de la venta, los servicios que entran una sola vez, la devolucion antes de
 * facturar y los precios distintos del mismo articulo (promedio ponderado).
 *
 * Escenario base (`escenario_factura_de_remitos`): A $100 costo 60, B $200, C $50; cliente
 * "Heladería Sur" RI con CUIT; V1 = venta por remitos de A 12, V2 = de B 10, R1 = remito de V1 con
 * A 6 y R2 = remito de V2 con B 5. El comprobante sale por `MakeAfipTicket` con el transporte
 * `ArcaLocalParaRemitos` (corre el emisor real con un doble del SOAP de ARCA).
 *
 * IMPORTANTE (PHP 7.4): el codigo tiene que correr en PHP 7.4 (ver RESTRICCIONES.md de la mision).
 */
class Factura_de_remitos_Test extends RemitosTestCase
{
    use FacturaDeRemitosEscenarios;

    /**
     * Cantidad facturada (con factura viva) de una venta: suma de `invoiced_amount` de los renglones de
     * sus remitos cuya contenedora no esta borrada.
     *
     * @param int $venta_id
     * @return float
     */
    protected function facturado_de_venta($venta_id)
    {
        return (float) DB::table('delivery_note_items')
            ->join('delivery_notes', 'delivery_notes.id', '=', 'delivery_note_items.delivery_note_id')
            ->join('sales', 'sales.id', '=', 'delivery_notes.invoice_sale_id')
            ->whereNull('sales.deleted_at')
            ->where('delivery_notes.sale_id', $venta_id)
            ->sum('delivery_note_items.invoiced_amount');
    }

    /**
     * CA1: facturar R1 y R2 (de dos ventas) deja UNA contenedora con A 6 x 100 y B 5 x 200 por $1.600, un
     * comprobante autorizado cuyo pedido a ARCA suma 1.600 (neto + IVA), las observaciones con los
     * numeros de remito y los remitos atados a la factura con la cantidad facturada.
     *
     * @group remitos
     * @test
     */
    public function test_factura_de_dos_ventas()
    {
        $e = $this->escenario_factura_de_remitos();

        $this->assertTrue($this->tiene_columnas_de_factura(), 'Precondicion: las columnas de a3b existen (migracion).');

        $contenedoras = $this->cantidad_de_contenedoras();

        $respuesta = $this->facturar_remitos($e['cliente'], [$e['r1']['id'], $e['r2']['id']]);

        $respuesta->assertStatus(201);

        $factura_id = (int) $respuesta->json('model.id');

        $this->assertGreaterThan(0, $factura_id, 'El POST devuelve la contenedora en model.');
        $this->assertEquals($contenedoras + 1, $this->cantidad_de_contenedoras(), 'Una sola venta contenedora nueva.');

        $venta = $this->venta_en_base($factura_id);

        $this->assertEquals(1, (int) $venta->is_consolidacion_facturacion, 'Es una contenedora de facturacion.');
        $this->assertEquals(1, (int) $venta->omitir_en_cuenta_corriente, 'No toca la cuenta corriente.');
        $this->assertEquals(0, (int) $venta->discount_stock, 'No descuenta stock.');
        $this->assertEquals($e['cliente']->id, (int) $venta->client_id);
        $this->assertEqualsWithDelta(1600, (float) $venta->total, 0.005, 'Total de la factura.');

        /* Renglones: A 6 x 100 y B 5 x 200. */
        $renglones = $this->renglones_de_factura($factura_id);

        $this->assertCount(2, $renglones, 'Dos renglones: A y B.');

        $por_articulo = [];

        foreach ($renglones as $renglon) {
            $por_articulo[$renglon['article_id']] = $renglon;
        }

        $this->assertEqualsWithDelta(6, $por_articulo[$e['a']->id]['amount'], 0.0001);
        $this->assertEqualsWithDelta(100, $por_articulo[$e['a']->id]['price'], 0.0001);
        $this->assertEqualsWithDelta(5, $por_articulo[$e['b']->id]['amount'], 0.0001);
        $this->assertEqualsWithDelta(200, $por_articulo[$e['b']->id]['price'], 0.0001);

        /* Comprobante: uno, autorizado, con CAE y el pedido a ARCA cerrando en 1.600. */
        $tickets = DB::table('afip_tickets')->where('sale_id', $factura_id)->get();

        $this->assertCount(1, $tickets, 'Un unico comprobante.');
        $this->assertEquals('A', $tickets[0]->resultado, 'Autorizado.');
        $this->assertNotEmpty($tickets[0]->cae, 'Con CAE.');
        $this->assertEqualsWithDelta(1600, (float) $tickets[0]->imp_total_enviado, 0.005, 'Importe total enviado.');
        $this->assertEqualsWithDelta(1600, (float) $tickets[0]->imp_neto_enviado + (float) $tickets[0]->imp_iva_enviado + (float) $tickets[0]->imp_op_ex_enviado + (float) $tickets[0]->imp_tot_conc_enviado, 0.005, 'Neto + IVA enviados.');
        $this->assertCount(1, $respuesta->json('model.afip_tickets'), 'La respuesta trae el comprobante.');

        $this->assertEquals(1, $this->arca->emisiones, 'Se le pidio un solo CAE a ARCA.');
        $this->assertEqualsWithDelta(1600, (float) $this->arca->payload['ImpTotal'], 0.005, 'ImpTotal del pedido SOAP.');
        $this->assertEqualsWithDelta(1600, (float) $this->arca->payload['ImpNeto'] + (float) $this->arca->payload['ImpIVA'], 0.005, 'ImpNeto + ImpIVA del pedido SOAP.');

        /* Trazabilidad: observaciones y remitos atados. */
        $this->assertStringContainsString('remitos N° '.$e['r1']['num'].', '.$e['r2']['num'], (string) $venta->observations, 'Las observaciones nombran los remitos.');

        $this->assertEquals($factura_id, $this->contenedora_de_remito($e['r1']['id']), 'R1 atado a la factura.');
        $this->assertEquals($factura_id, $this->contenedora_de_remito($e['r2']['id']), 'R2 atado a la factura.');
        $this->assertEquals([$e['a']->id => 6.0], $this->cantidad_facturada_de_remito($e['r1']['id']), 'Cantidad facturada de R1.');
        $this->assertEquals([$e['b']->id => 5.0], $this->cantidad_facturada_de_remito($e['r2']['id']), 'Cantidad facturada de R2.');
    }

    /**
     * CA2: facturar no mueve stock ni deuda: 0 movimientos de stock nuevos, el stock de A y B igual (44 y
     * 25), el saldo de la cuenta corriente igual (3.200, la deuda de V1 y V2) y 0 movimientos de cuenta
     * corriente nuevos.
     *
     * @group remitos
     * @test
     */
    public function test_no_mueve_stock_ni_deuda()
    {
        $e = $this->escenario_factura_de_remitos();

        $this->assertEquals(44.0, $this->stock_en_deposito($e['a'], $e['d1']->id), 'Precondicion: stock de A.');
        $this->assertEquals(25.0, $this->stock_en_deposito($e['b'], $e['d1']->id), 'Precondicion: stock de B.');
        $this->assertEqualsWithDelta(3200, $this->saldo_del_cliente($e['cliente']), 0.005, 'Precondicion: la deuda es la de las dos ventas.');

        $movimientos = $this->cantidad_de_movimientos_de_stock();
        $cuentas = $this->movimientos_de_cuenta_de($e['cliente']);

        $this->factura_ok($e['cliente'], [$e['r1']['id'], $e['r2']['id']]);

        $this->assertEquals($movimientos, $this->cantidad_de_movimientos_de_stock(), 'Facturar no crea movimientos de stock.');
        $this->assertEquals(44.0, $this->stock_en_deposito($e['a'], $e['d1']->id), 'Stock de A igual.');
        $this->assertEquals(25.0, $this->stock_en_deposito($e['b'], $e['d1']->id), 'Stock de B igual.');
        $this->assertEqualsWithDelta(3200, $this->saldo_del_cliente($e['cliente']), 0.005, 'La deuda no cambia al facturar.');
        $this->assertEquals($cuentas, $this->movimientos_de_cuenta_de($e['cliente']), 'Facturar no crea movimientos de cuenta corriente.');
    }

    /**
     * CA3: dos remitos de la misma venta con el mismo articulo (R1 con A 6 y R3 con A 4) salen en UN
     * renglon A 10 x 100 = 1.000.
     *
     * @group remitos
     * @test
     */
    public function test_mismo_articulo_de_dos_remitos_un_renglon()
    {
        $e = $this->escenario_factura_de_remitos();

        $r3 = $this->remito_ok($e['v1'], [[$e['a'], 4]]);

        $factura = $this->factura_ok($e['cliente'], [$e['r1']['id'], $r3['id']]);

        $renglones = $this->renglones_de_factura($factura['id']);

        $this->assertCount(1, $renglones, 'Un solo renglon para el mismo articulo y precio.');
        $this->assertEqualsWithDelta(10, $renglones[0]['amount'], 0.0001);
        $this->assertEqualsWithDelta(100, $renglones[0]['price'], 0.0001);
        $this->assertEqualsWithDelta(1000, (float) $this->venta_en_base($factura['id'])->total, 0.005);
    }

    /**
     * CA4: se factura R1 ($600); se emite R3 (A 4) y se factura: segunda factura de A 4 x 100 = $400. V1
     * queda con 10 de 12 facturados y `invoiceable` ya no lista R1 ni R3 (R2 sigue).
     *
     * @group remitos
     * @test
     */
    public function test_parcial_y_luego_el_resto()
    {
        $e = $this->escenario_factura_de_remitos();

        $primera = $this->factura_ok($e['cliente'], [$e['r1']['id']]);

        $this->assertEqualsWithDelta(600, (float) $this->venta_en_base($primera['id'])->total, 0.005, 'Primera factura: A 6 x 100.');

        $r3 = $this->remito_ok($e['v1'], [[$e['a'], 4]]);

        $facturables = $this->ids_de_remitos_facturables();

        $this->assertContains((int) $r3['id'], $facturables, 'R3 es facturable.');
        $this->assertNotContains((int) $e['r1']['id'], $facturables, 'R1 ya esta facturado.');

        $segunda = $this->factura_ok($e['cliente'], [$r3['id']]);

        $this->assertEqualsWithDelta(400, (float) $this->venta_en_base($segunda['id'])->total, 0.005, 'Segunda factura: A 4 x 100.');
        $this->assertNotEquals($primera['id'], $segunda['id'], 'Dos facturas distintas.');

        $this->assertEqualsWithDelta(10, $this->facturado_de_venta($e['v1']->id), 0.0001, 'V1 queda con 10 de 12 facturados.');

        $facturables = $this->ids_de_remitos_facturables();

        $this->assertNotContains((int) $e['r1']['id'], $facturables, 'R1 no se lista.');
        $this->assertNotContains((int) $r3['id'], $facturables, 'R3 no se lista.');
        $this->assertContains((int) $e['r2']['id'], $facturables, 'R2 sigue facturable.');
    }

    /**
     * CA5: V3 por remitos de A 10 con descuento del 10% (total 900): el remito de 4 se factura a 90 =
     * $360 y el de 6 a 90 = $540; 360 + 540 = 900, el total de V3.
     *
     * @group remitos
     * @test
     */
    public function test_descuento_de_la_venta()
    {
        $e = $this->escenario_factura_sin_ventas();

        $v3 = $this->venta_por_remitos([[$e['a'], 10, 100]], $e['cliente'], ['descuento' => 10, 'total' => 900, 'sub_total' => 1000]);

        $this->assertEqualsWithDelta(900, (float) $this->venta_en_base($v3->id)->total, 0.005, 'Precondicion: V3 vale 900.');
        $this->assertEqualsWithDelta(10, (float) $this->venta_en_base($v3->id)->descuento, 0.005, 'Precondicion: V3 tiene 10% de descuento.');

        $remito_4 = $this->remito_ok($v3, [[$e['a'], 4]]);
        $remito_6 = $this->remito_ok($v3, [[$e['a'], 6]]);

        $primera = $this->factura_ok($e['cliente'], [$remito_4['id']]);
        $segunda = $this->factura_ok($e['cliente'], [$remito_6['id']]);

        $this->assertEqualsWithDelta(360, (float) $this->venta_en_base($primera['id'])->total, 0.005, 'A 4 x 90.');
        $this->assertEqualsWithDelta(540, (float) $this->venta_en_base($segunda['id'])->total, 0.005, 'A 6 x 90.');

        $renglones = $this->renglones_de_factura($primera['id']);

        $this->assertCount(1, $renglones);
        $this->assertEqualsWithDelta(4, $renglones[0]['amount'], 0.0001);
        $this->assertEqualsWithDelta(90, $renglones[0]['price'] * (1 - $renglones[0]['discount'] / 100), 0.0001, 'Precio efectivo con el descuento de la venta.');

        $this->assertEqualsWithDelta(
            (float) $this->venta_en_base($v3->id)->total,
            (float) $this->venta_en_base($primera['id'])->total + (float) $this->venta_en_base($segunda['id'])->total,
            0.005,
            'Las dos facturas suman el total de la venta.'
        );
    }

    /**
     * CA6: V4 por remitos de A 5 + servicio Flete $300 (total 800): el remito de A 2 se factura a 200 +
     * 300 = $500 y queda con `invoiced_services` 1; el remito de A 3 se factura a $300 sin el flete; la
     * suma es 800.
     *
     * @group remitos
     * @test
     */
    public function test_servicios_una_sola_vez()
    {
        $e = $this->escenario_factura_sin_ventas();

        $v4 = $this->venta_por_remitos_con_servicio([[$e['a'], 5, 100]], 300, $e['cliente']);

        $this->assertEqualsWithDelta(800, (float) $this->venta_en_base($v4->id)->total, 0.005, 'Precondicion: V4 vale 800.');

        $remito_2 = $this->remito_ok($v4, [[$e['a'], 2]]);
        $remito_3 = $this->remito_ok($v4, [[$e['a'], 3]]);

        $primera = $this->factura_ok($e['cliente'], [$remito_2['id']]);

        $this->assertEqualsWithDelta(500, (float) $this->venta_en_base($primera['id'])->total, 0.005, 'A 2 x 100 + flete 300.');
        $this->assertEquals(1, (int) $this->remito_en_base($remito_2['id'])->invoiced_services, 'El primer remito lleva los servicios.');
        $this->assertEquals(1, DB::table('sale_service')->where('sale_id', $primera['id'])->count(), 'La factura lleva el flete.');

        $segunda = $this->factura_ok($e['cliente'], [$remito_3['id']]);

        $this->assertEqualsWithDelta(300, (float) $this->venta_en_base($segunda['id'])->total, 0.005, 'A 3 x 100 sin flete.');
        $this->assertEquals(0, (int) $this->remito_en_base($remito_3['id'])->invoiced_services, 'El segundo remito no lleva servicios.');
        $this->assertEquals(0, DB::table('sale_service')->where('sale_id', $segunda['id'])->count(), 'La segunda factura no lleva el flete.');

        $this->assertEqualsWithDelta(
            800,
            (float) $this->venta_en_base($primera['id'])->total + (float) $this->venta_en_base($segunda['id'])->total,
            0.005,
            'Las dos facturas suman el total de V4.'
        );
    }

    /**
     * CA7 (parte 1): V5 por remitos de A 10, remito de A 10 y devolucion con NC de 2 A: la vista previa
     * avisa "se devolvieron 2" y la factura es de A 8 x 100 = $800 con `invoiced_amount` 8.
     *
     * @group remitos
     * @test
     */
    public function test_devolucion_antes_de_facturar()
    {
        $e = $this->escenario_factura_sin_ventas();

        $v5 = $this->venta_por_remitos([[$e['a'], 10, 100]], $e['cliente']);
        $remito = $this->remito_ok($v5, [[$e['a'], 10]]);

        $this->devolver_de_venta($v5, $e['a'], 10, 2, 100)->assertStatus(201);

        $previa = $this->vista_previa_de_factura($e['cliente'], [$remito['id']]);

        $previa->assertStatus(200);

        $this->assertEqualsWithDelta(800, (float) $previa->json('total'), 0.005, 'La vista previa factura lo neto de devoluciones.');
        $this->assertStringContainsString('se devolvieron 2', implode(' | ', (array) $previa->json('avisos')), 'La vista previa avisa de la devolucion.');
        $this->assertNull($this->contenedora_de_remito($remito['id']), 'La vista previa no graba nada.');

        $factura = $this->factura_ok($e['cliente'], [$remito['id']]);

        $renglones = $this->renglones_de_factura($factura['id']);

        $this->assertCount(1, $renglones);
        $this->assertEqualsWithDelta(8, $renglones[0]['amount'], 0.0001, 'Se factura A 8.');
        $this->assertEqualsWithDelta(100, $renglones[0]['price'], 0.0001);
        $this->assertEqualsWithDelta(800, (float) $this->venta_en_base($factura['id'])->total, 0.005);
        $this->assertEquals([$e['a']->id => 8.0], $this->cantidad_facturada_de_remito($remito['id']), 'invoiced_amount 8.');
    }

    /**
     * CA7 (parte 2): V con A 10, remitos de A 8 y de A 2 (todo entregado) y una devolucion de 2. Se
     * factura el de 8 (lo neto de devoluciones, 8) y el remito de A 2 ya no tiene nada que facturar: 422
     * "no queda nada para facturar".
     *
     * @group remitos
     * @test
     */
    public function test_remito_sin_nada_para_facturar_por_devolucion()
    {
        $e = $this->escenario_factura_sin_ventas();

        $venta = $this->venta_por_remitos([[$e['a'], 10, 100]], $e['cliente']);
        $remito_8 = $this->remito_ok($venta, [[$e['a'], 8]]);
        $remito_2 = $this->remito_ok($venta, [[$e['a'], 2]]);

        $this->devolver_de_venta($venta, $e['a'], 10, 2, 100)->assertStatus(201);

        $factura = $this->factura_ok($e['cliente'], [$remito_8['id']]);

        $this->assertEqualsWithDelta(800, (float) $this->venta_en_base($factura['id'])->total, 0.005, 'El de 8 cubre todo lo neto (10 - 2).');
        $this->assertEquals([$e['a']->id => 8.0], $this->cantidad_facturada_de_remito($remito_8['id']));

        $contenedoras = $this->cantidad_de_contenedoras();

        $respuesta = $this->facturar_remitos($e['cliente'], [$remito_2['id']]);

        $respuesta->assertStatus(422);

        $this->assertStringContainsString('no queda nada para facturar', (string) $respuesta->json('message'));
        $this->assertEquals($contenedoras, $this->cantidad_de_contenedoras(), 'No se grabo nada.');
        $this->assertNull($this->contenedora_de_remito($remito_2['id']), 'El remito de 2 queda sin facturar.');
    }

    /**
     * CA8: V6 por remitos con dos filas del mismo articulo (A 4 x 100 y A 6 x 110): un remito de A 5 se
     * factura a 106 (promedio ponderado) = $530, el siguiente de A 5 tambien $530 y el total 1.060 es el
     * de V6.
     *
     * @group remitos
     * @test
     */
    public function test_precios_distintos_promedio_ponderado()
    {
        $e = $this->escenario_factura_sin_ventas();

        $v6 = $this->venta_por_remitos([[$e['a'], 4, 100], [$e['a'], 6, 110]], $e['cliente']);

        $this->assertEqualsWithDelta(1060, (float) $this->venta_en_base($v6->id)->total, 0.005, 'Precondicion: V6 vale 1.060.');
        $this->assertEquals(2, DB::table('article_sale')->where('sale_id', $v6->id)->count(), 'Precondicion: dos filas de A.');

        $remito_a = $this->remito_ok($v6, [[$e['a'], 5]]);
        $remito_b = $this->remito_ok($v6, [[$e['a'], 5]]);

        $primera = $this->factura_ok($e['cliente'], [$remito_a['id']]);
        $segunda = $this->factura_ok($e['cliente'], [$remito_b['id']]);

        $renglones = $this->renglones_de_factura($primera['id']);

        $this->assertCount(1, $renglones);
        $this->assertEqualsWithDelta(5, $renglones[0]['amount'], 0.0001);
        $this->assertEqualsWithDelta(106, $renglones[0]['price'], 0.0001, 'Precio ponderado: (4 x 100 + 6 x 110) / 10.');

        $this->assertEqualsWithDelta(530, (float) $this->venta_en_base($primera['id'])->total, 0.005);
        $this->assertEqualsWithDelta(530, (float) $this->venta_en_base($segunda['id'])->total, 0.005);
        $this->assertEqualsWithDelta(1060, (float) $this->venta_en_base($primera['id'])->total + (float) $this->venta_en_base($segunda['id'])->total, 0.005, 'Suman el total de V6.');
    }
}
