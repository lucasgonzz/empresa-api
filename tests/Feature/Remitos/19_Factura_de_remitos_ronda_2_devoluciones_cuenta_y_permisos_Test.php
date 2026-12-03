<?php

namespace Tests\Feature\Remitos;

use App\Models\AfipTicket;
use App\Models\Sale;
use Illuminate\Support\Facades\DB;

/**
 * Factura de remitos (a3b) - ronda 2 de la revision independiente.
 *
 * Cubre: (1) lo devuelto se toma de lo que REGISTRA la devolucion en la venta (los renglones de la nota
 * de credito), no del libro de stock: una devolucion sin "Regresar al stock" o de un articulo sin
 * stock tambien se descuenta de lo facturable (antes: factura 1.000 con deuda 800); (2) una venta con
 * remitos en una factura viva no cambia de cliente ni de moneda; (3) los tres endpoints de la factura
 * exigen el permiso y el alcance de Ventas; (4) una venta con un intento de factura sin confirmar no
 * aparece como facturable.
 *
 * IMPORTANTE (PHP 7.4): el codigo tiene que correr en PHP 7.4 (ver RESTRICCIONES.md de la mision).
 */
class Factura_de_remitos_ronda_2_devoluciones_cuenta_y_permisos_Test extends RemitosTestCase
{
    use FacturaDeRemitosEscenarios;

    /**
     * Devolucion de unidades de una venta con control fino de que hace: stock, unidades devueltas y el
     * `stock` del renglon (null = el articulo no lleva stock).
     *
     * @param \App\Models\Sale $venta
     * @param \App\Models\Article $articulo
     * @param float $vendidas
     * @param float $devueltas
     * @param float $precio
     * @param bool $regresar_stock
     * @param bool $actualizar_unidades
     * @param mixed $stock_del_renglon
     * @return \Illuminate\Testing\TestResponse
     */
    protected function devolver_con_opciones($venta, $articulo, $vendidas, $devueltas, $precio, $regresar_stock, $actualizar_unidades, $stock_del_renglon)
    {
        $this->remitos_avanzar_reloj();

        return $this->postJson('api/devoluciones', [
            'sale_id'                   => $venta->id,
            'client_id'                 => $venta->client_id,
            'address_id'                => $venta->address_id,
            'generar_current_acount'    => true,
            'total_devolucion'          => $devueltas * $precio,
            'observaciones'             => 'Devolucion de la ronda 2 de remitos',
            'items'                     => [[
                'is_article'         => true,
                'id'                 => $articulo->id,
                'name'               => $articulo->name,
                'price_vender'       => $precio,
                'amount'             => $vendidas,
                'returned_amount'    => $devueltas,
                'unidades_devueltas' => $devueltas,
                'discount'           => null,
                'costo_real'         => $articulo->costo_real,
                'stock'              => $stock_del_renglon,
            ]],
            'descriptions'              => [],
            'discounts'                 => [],
            'surchages'                 => [],
            'regresar_stock'            => $regresar_stock,
            'update_unidades_devueltas' => $actualizar_unidades,
            'facturar_nota_credito'     => null,
        ]);
    }

    /**
     * Venta por remitos de A 10 x 100, remito de 10 y devolucion de 2 con las opciones dadas: la factura
     * es de A 8 x 100 = 800 (igual a la deuda que queda), con el aviso en la vista previa.
     *
     * @param bool $regresar_stock
     * @param bool $actualizar_unidades
     * @param bool $con_stock_en_el_renglon
     * @return void
     */
    protected function assert_devolucion_se_descuenta($regresar_stock, $actualizar_unidades, $con_stock_en_el_renglon)
    {
        $e = $this->escenario_factura_sin_ventas();

        $venta = $this->venta_por_remitos([[$e['a'], 10, 100]], $e['cliente']);
        $remito = $this->remito_ok($venta, [[$e['a'], 10]]);

        $stock_del_renglon = $con_stock_en_el_renglon ? $this->stock($e['a']) : null;

        $this->devolver_con_opciones($venta, $e['a'], 10, 2, 100, $regresar_stock, $actualizar_unidades, $stock_del_renglon)->assertStatus(201);

        $this->assertEqualsWithDelta(800, $this->saldo_del_cliente($e['cliente']), 0.005, 'Precondicion: la deuda quedo en 800 (1.000 - NC de 200).');

        $notas_de_stock = DB::table('stock_movements as m')
            ->join('concepto_stock_movements as c', 'c.id', '=', 'm.concepto_stock_movement_id')
            ->where('m.sale_id', $venta->id)->where('c.name', 'Nota de credito')->count();

        $this->assertEquals($regresar_stock && $con_stock_en_el_renglon ? 1 : 0, $notas_de_stock, 'Precondicion: la NC movio (o no) el stock segun las opciones.');

        $previa = $this->vista_previa_de_factura($e['cliente'], [$remito['id']]);

        $previa->assertStatus(200);

        $this->assertEqualsWithDelta(800, (float) $previa->json('total'), 0.005, 'La vista previa factura lo neto de la devolucion.');
        $this->assertStringContainsString('se devolvieron 2', implode(' | ', (array) $previa->json('avisos')));

        $factura = $this->factura_ok($e['cliente'], [$remito['id']]);

        $this->assertEqualsWithDelta(800, (float) $this->venta_en_base($factura['id'])->total, 0.005, 'La factura es de 800, igual que la deuda.');
        $this->assertEquals([$e['a']->id => 8.0], $this->cantidad_facturada_de_remito($remito['id']), 'invoiced_amount 8.');
    }

    /**
     * Ronda 2, punto 1: devolucion SIN "Regresar al stock" ni unidades devueltas (solo la NC).
     *
     * @group remitos
     * @test
     */
    public function test_devolucion_sin_regresar_stock_se_descuenta()
    {
        $this->assert_devolucion_se_descuenta(false, false, true);
    }

    /**
     * Ronda 2, punto 1: devolucion de un articulo que no lleva stock (el renglon manda `stock` null y
     * "Regresar al stock" no mueve nada).
     *
     * @group remitos
     * @test
     */
    public function test_devolucion_de_articulo_sin_stock_se_descuenta()
    {
        $this->assert_devolucion_se_descuenta(true, false, false);
    }

    /**
     * Ronda 2, punto 1 (control): con stock y tambien "actualizar unidades devueltas" (que escribe
     * `returned_amount` en la venta) lo devuelto se cuenta UNA sola vez: A 8, no A 6.
     *
     * @group remitos
     * @test
     */
    public function test_devolucion_con_stock_y_unidades_devueltas_se_cuenta_una_vez()
    {
        $this->assert_devolucion_se_descuenta(true, true, true);
    }

    /**
     * Ronda 2, punto 1: dos devoluciones sobre la misma venta (una sin stock y otra con stock) suman, y
     * lo devuelto nunca deja facturar mas que lo entregado: A 10, remito de 6, devueltas 2 + 1 = 3 ->
     * se factura min(6, 10 - 3) = 6; con un remito de 9 se factura min(9, 7) = 7.
     *
     * @group remitos
     * @test
     */
    public function test_dos_devoluciones_suman_y_el_tope_es_pedido_menos_devuelto()
    {
        $e = $this->escenario_factura_sin_ventas();

        $venta = $this->venta_por_remitos([[$e['a'], 10, 100]], $e['cliente']);
        $remito = $this->remito_ok($venta, [[$e['a'], 9]]);

        $this->devolver_con_opciones($venta, $e['a'], 10, 2, 100, false, false, $this->stock($e['a']))->assertStatus(201);
        $this->devolver_con_opciones($venta, $e['a'], 10, 1, 100, true, false, $this->stock($e['a']))->assertStatus(201);

        $factura = $this->factura_ok($e['cliente'], [$remito['id']]);

        $this->assertEquals([$e['a']->id => 7.0], $this->cantidad_facturada_de_remito($remito['id']), 'min(remitido 9, pedido 10 - devuelto 3) = 7.');
        $this->assertEqualsWithDelta(700, (float) $this->venta_en_base($factura['id'])->total, 0.005);
    }

    /**
     * Ronda 2, punto 2: una venta con remitos en una factura viva no cambia de cliente ni de moneda (422
     * `remitos_facturados` y nada cambia); sin remitos facturados la misma edicion del cliente si pasa.
     *
     * @group remitos
     * @test
     */
    public function test_venta_con_remitos_facturados_no_cambia_de_cliente_ni_de_moneda()
    {
        $e = $this->escenario_factura_de_remitos();

        $otro = $this->factura_cliente_nuevo('Almacén Norte');

        $items = $this->remitos_items([[$e['a'], 12, 100]]);

        $this->remitos_avanzar_reloj();

        $control = $this->actualizar_venta($e['v2'], $this->remitos_items([[$e['b'], 10, 200]]), ['client_id' => $otro->id, 'uses_delivery_notes' => 1]);

        $this->assertNotEquals(422, $control->getStatusCode(), 'Control: sin remitos facturados la venta no se frena por esta guarda. Cuerpo: '.substr($control->getContent(), 0, 300));
        $this->assertNotEquals('remitos_facturados', $control->json('motivo'));

        $this->factura_ok($e['cliente'], [$e['r1']['id']]);

        $cliente_antes = DB::table('sales')->where('id', $e['v1']->id)->value('client_id');

        $this->remitos_avanzar_reloj();

        $respuesta = $this->actualizar_venta($e['v1'], $items, ['client_id' => $otro->id, 'uses_delivery_notes' => 1]);

        $respuesta->assertStatus(422);

        $this->assertTrue((bool) $respuesta->json('cambio_de_cuenta_rechazado'));
        $this->assertEquals('remitos_facturados', $respuesta->json('motivo'));
        $this->assertStringContainsString('factura de remitos N°', (string) $respuesta->json('message'));
        $this->assertEquals($cliente_antes, DB::table('sales')->where('id', $e['v1']->id)->value('client_id'), 'El cliente no cambio.');

        $this->remitos_avanzar_reloj();

        $moneda = $this->actualizar_venta($e['v1'], $items, ['moneda_id' => 2, 'valor_dolar' => 1000, 'uses_delivery_notes' => 1]);

        $moneda->assertStatus(422);

        $this->assertEquals('remitos_facturados', $moneda->json('motivo'));
        $this->assertEquals(1, (int) DB::table('sales')->where('id', $e['v1']->id)->value('moneda_id'), 'La moneda no cambio.');
    }

    /**
     * Ronda 2, punto 3: un empleado con la extension pero sin el permiso de Ventas recibe 403 en los tres
     * endpoints de la factura y no se graba nada; con `sale.index` pasa (control).
     *
     * @group remitos
     * @test
     */
    public function test_empleado_sin_permiso_de_ventas_recibe_403()
    {
        $e = $this->escenario_factura_de_remitos();

        $sin_permiso = $this->remitos_empleado([]);

        $this->remitos_actuar_como($sin_permiso);

        $contenedoras = $this->cantidad_de_contenedoras();

        $this->getJson('api/delivery-notes/invoiceable')->assertStatus(403);
        $this->vista_previa_de_factura($e['cliente'], [$e['r1']['id']])->assertStatus(403);
        $this->facturar_remitos($e['cliente'], [$e['r1']['id']])->assertStatus(403);

        $this->assertEquals($contenedoras, $this->cantidad_de_contenedoras(), 'No se creo nada.');
        $this->assertNull($this->contenedora_de_remito($e['r1']['id']));

        $con_permiso = $this->remitos_empleado(['sale.index']);

        $this->remitos_actuar_como($con_permiso);

        $this->getJson('api/delivery-notes/invoiceable')->assertStatus(200);
        $this->vista_previa_de_factura($e['cliente'], [$e['r1']['id']])->assertStatus(200);
    }

    /**
     * Ronda 2, punto 3: el alcance de Ventas tambien vale. Un empleado limitado a SUS ventas
     * (`sale.index.employees.only_your`) no ve ni factura los remitos de ventas ajenas: la vista previa y
     * la factura son 422 y `invoiceable` no los lista.
     *
     * @group remitos
     * @test
     */
    public function test_empleado_con_alcance_propio_no_factura_ventas_ajenas()
    {
        $e = $this->escenario_factura_de_remitos();

        $empleado = $this->remitos_empleado(['sale.index', 'sale.index.employees.only_your']);

        $this->remitos_actuar_como($empleado);

        $this->assertNotContains((int) $e['r1']['id'], $this->ids_de_remitos_facturables(), 'No lista remitos de ventas ajenas.');

        $this->vista_previa_de_factura($e['cliente'], [$e['r1']['id']])->assertStatus(422);

        $contenedoras = $this->cantidad_de_contenedoras();

        $this->facturar_remitos($e['cliente'], [$e['r1']['id']])->assertStatus(422);

        $this->assertEquals($contenedoras, $this->cantidad_de_contenedoras(), 'No se creo nada.');
        $this->assertNull($this->contenedora_de_remito($e['r1']['id']));
    }

    /**
     * Nota de la revision: una venta con un intento de factura sin confirmar (numero pedido a ARCA, sin
     * CAE ni rechazo) no aparece en `invoiceable`; las demas siguen.
     *
     * @group remitos
     * @test
     */
    public function test_venta_con_intento_sin_confirmar_no_es_facturable()
    {
        $e = $this->escenario_factura_de_remitos();

        AfipTicket::create([
            'sale_id'                  => $e['v1']->id,
            'afip_information_id'      => $this->emisor_fiscal->id,
            'afip_tipo_comprobante_id' => $this->tipo_factura_a->id,
            'cbte_numero'              => '777',
        ]);

        $facturables = $this->ids_de_remitos_facturables();

        $this->assertNotContains((int) $e['r1']['id'], $facturables, 'V1 tiene un intento sin confirmar.');
        $this->assertContains((int) $e['r2']['id'], $facturables, 'V2 sigue facturable.');
    }
}
