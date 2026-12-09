<?php

namespace Tests\Feature\Remitos;

use App\Models\StockMovement;

/**
 * Remitos y entregas (a3a) - pedido, remitido y pendiente; entregas parciales.
 *
 * Cubre CA2 (pendiente inicial), CA3 y CA4 (dos remitos parciales: el stock baja por lo realmente
 * entregado), CA5 (no se remite de mas ni un remito vacio ni sobre una venta que ya descontó stock)
 * y CA17 (listado de ventas con pendiente de remitir).
 *
 * IMPORTANTE (PHP 7.4): el codigo tiene que correr en PHP 7.4 (ver RESTRICCIONES.md de la mision).
 */
class Remitos_parciales_y_pendiente_Test extends RemitosTestCase
{
    /**
     * Venta del escenario base (A 12, B 10, C 4) por remitos.
     *
     * @param array $e
     * @return \App\Models\Sale
     */
    protected function venta_base($e)
    {
        return $this->venta_por_remitos([
            [$e['a'], 12, 100],
            [$e['b'], 10, 200],
            [$e['c'], 4, 50],
        ], $e['cliente']);
    }

    /**
     * Movimientos de concepto 'Remito' de un articulo para una venta.
     *
     * @param \App\Models\Sale $venta
     * @param \App\Models\Article $articulo
     * @return \Illuminate\Support\Collection
     */
    protected function movimientos_de_remito($venta, $articulo)
    {
        return $this->movimientos($articulo, 'Remito')->where('sale_id', $venta->id)->values();
    }

    /**
     * CA2: sin remitos, el pendiente es el pedido entero (A 12/0/12, B 10/0/10, C 4/0/4).
     *
     * @group remitos
     * @test
     */
    public function test_pendiente_inicial()
    {
        $e = $this->escenario_remitos();

        $venta = $this->venta_base($e);

        $respuesta = $this->getJson('api/delivery-notes/sale/'.$venta->id);

        $respuesta->assertStatus(200);

        $pendiente = $this->pendiente_de($venta);

        $esperado = [
            $e['a']->id => [12.0, 0.0, 12.0],
            $e['b']->id => [10.0, 0.0, 10.0],
            $e['c']->id => [4.0, 0.0, 4.0],
        ];

        $this->assertCount(3, $pendiente, 'La venta tiene tres articulos.');

        foreach ($esperado as $article_id => $cantidades) {

            $this->assertArrayHasKey($article_id, $pendiente, 'Falta el articulo '.$article_id.' en el pendiente.');
            $this->assertEquals($cantidades[0], $pendiente[$article_id]['ordered'], 'Pedido del articulo '.$article_id);
            $this->assertEquals($cantidades[1], $pendiente[$article_id]['delivered'], 'Remitido del articulo '.$article_id);
            $this->assertEquals($cantidades[2], $pendiente[$article_id]['pending'], 'Pendiente del articulo '.$article_id);
        }

        $this->assertCount(0, $respuesta->json('delivery_notes'), 'Todavia no hay remitos.');
    }

    /**
     * CA3: primer remito parcial (A 6, B 5, C 2) -> numero 1, stock 44/25/18, tres movimientos
     * 'Remito' con `sale_id` y la deuda del cliente intacta.
     *
     * @group remitos
     * @test
     */
    public function test_remito_parcial_1()
    {
        $e = $this->escenario_remitos();

        $venta = $this->venta_base($e);

        $remito = $this->remito_ok($venta, [[$e['a'], 6], [$e['b'], 5], [$e['c'], 2]]);

        $this->assertEquals(1, (int) $remito['num'], 'El primer remito del dueño es el 1.');
        $this->assertEquals('delivery', $remito['type'], 'Es un remito de entrega.');

        $this->assertEquals(44.0, $this->stock_en_deposito($e['a'], $e['d1']->id), 'Stock de A.');
        $this->assertEquals(25.0, $this->stock_en_deposito($e['b'], $e['d1']->id), 'Stock de B.');
        $this->assertEquals(18.0, $this->stock_en_deposito($e['c'], $e['d1']->id), 'Stock de C.');

        $esperado = [[$e['a'], -6.0], [$e['b'], -5.0], [$e['c'], -2.0]];

        foreach ($esperado as $par) {

            $movimientos = $this->movimientos_de_remito($venta, $par[0]);

            $this->assertCount(1, $movimientos, 'Un movimiento de concepto Remito por renglon ('.$par[0]->name.').');
            $this->assertEquals($par[1], (float) $movimientos[0]->amount, 'Cantidad del movimiento de '.$par[0]->name);
            $this->assertEquals($venta->id, (int) $movimientos[0]->sale_id, 'El movimiento lleva el sale_id de la venta.');
            $this->assertEquals($e['d1']->id, (int) $movimientos[0]->from_address_id, 'Sale del deposito del remito.');
        }

        $pendiente = $this->pendiente_de($venta);

        $this->assertEquals(6.0, $pendiente[$e['a']->id]['pending'], 'Pendiente de A.');
        $this->assertEquals(5.0, $pendiente[$e['b']->id]['pending'], 'Pendiente de B.');
        $this->assertEquals(2.0, $pendiente[$e['c']->id]['pending'], 'Pendiente de C.');

        $this->assertEquals(3400.0, $this->saldo_del_cliente($e['cliente']), 'El remito no toca la cuenta corriente.');
    }

    /**
     * CA4: segundo remito (A 4, B 5) -> numero 2, stock 40/20/18 y pendiente A 2, B 0, C 2.
     *
     * @group remitos
     * @test
     */
    public function test_remito_parcial_2()
    {
        $e = $this->escenario_remitos();

        $venta = $this->venta_base($e);

        $this->remito_ok($venta, [[$e['a'], 6], [$e['b'], 5], [$e['c'], 2]]);

        $remito = $this->remito_ok($venta, [[$e['a'], 4], [$e['b'], 5]]);

        $this->assertEquals(2, (int) $remito['num'], 'El segundo remito es el 2.');

        $this->assertEquals(40.0, $this->stock_en_deposito($e['a'], $e['d1']->id), 'Stock de A.');
        $this->assertEquals(20.0, $this->stock_en_deposito($e['b'], $e['d1']->id), 'Stock de B.');
        $this->assertEquals(18.0, $this->stock_en_deposito($e['c'], $e['d1']->id), 'Stock de C.');

        $pendiente = $this->pendiente_de($venta);

        $this->assertEquals(2.0, $pendiente[$e['a']->id]['pending'], 'Pendiente de A.');
        $this->assertEquals(0.0, $pendiente[$e['b']->id]['pending'], 'Pendiente de B.');
        $this->assertNotNull($pendiente[$e['b']->id]['pending'], 'B sigue en la lista con pendiente 0.');
        $this->assertEquals(2.0, $pendiente[$e['c']->id]['pending'], 'Pendiente de C.');

        $this->assertCount(2, $this->getJson('api/delivery-notes/sale/'.$venta->id)->json('delivery_notes'), 'La venta tiene dos remitos.');
    }

    /**
     * CA5: con A pendiente en 2, un remito de 3 es 422 con el mensaje del plan y no cambia nada.
     *
     * @group remitos
     * @test
     */
    public function test_no_se_remite_de_mas()
    {
        $e = $this->escenario_remitos();

        $venta = $this->venta_base($e);

        $this->remito_ok($venta, [[$e['a'], 6], [$e['b'], 5], [$e['c'], 2]]);
        $this->remito_ok($venta, [[$e['a'], 4], [$e['b'], 5]]);

        $remitos_antes = $this->cantidad_de_remitos();
        $movimientos_antes = StockMovement::where('sale_id', $venta->id)->count();

        $respuesta = $this->emitir_remito($venta, [[$e['a'], 3]]);

        $respuesta->assertStatus(422);

        $this->assertEquals(
            'Del artículo '.$e['a']->name.' quedan 2 por remitir y el remito lleva 3',
            $respuesta->json('message'),
            'Mensaje del exceso.'
        );

        $this->assertEquals(40.0, $this->stock_en_deposito($e['a'], $e['d1']->id), 'El stock no cambia.');
        $this->assertEquals($remitos_antes, $this->cantidad_de_remitos(), 'No se creo ningun remito.');
        $this->assertEquals($movimientos_antes, StockMovement::where('sale_id', $venta->id)->count(), 'No se creo ningun movimiento.');
    }

    /**
     * CA5: un remito sin renglones, o con un renglon en cantidad 0, es 422 y no deja nada.
     *
     * @group remitos
     * @test
     */
    public function test_remito_vacio_o_en_cero_es_422()
    {
        $e = $this->escenario_remitos();

        $venta = $this->venta_base($e);

        $remitos_antes = $this->cantidad_de_remitos();

        $this->emitir_remito($venta, [])->assertStatus(422);

        $this->emitir_remito($venta, [[$e['a'], 0]])->assertStatus(422);

        $this->emitir_remito($venta, [[$e['a'], -1]])->assertStatus(422);

        $this->assertEquals($remitos_antes, $this->cantidad_de_remitos(), 'Ninguno de los tres dejo un remito.');
        $this->assertEquals(50.0, $this->stock_en_deposito($e['a'], $e['d1']->id), 'El stock no cambia.');
    }

    /**
     * CA5: un articulo que no esta en la venta no se puede remitir.
     *
     * @group remitos
     * @test
     */
    public function test_articulo_que_no_esta_en_la_venta_es_422()
    {
        $e = $this->escenario_remitos();

        $venta = $this->venta_por_remitos([[$e['a'], 12, 100]], $e['cliente']);

        $this->emitir_remito($venta, [[$e['b'], 1]])->assertStatus(422);

        $this->assertEquals(30.0, $this->stock_en_deposito($e['b'], $e['d1']->id), 'El stock de B no cambia.');
    }

    /**
     * CA5: una venta comun (descuenta stock al venderse) no admite remitos.
     *
     * @group remitos
     * @test
     */
    public function test_venta_que_ya_desconto_no_admite_remitos()
    {
        $e = $this->escenario_remitos();

        $venta = $this->venta_con_marca(['client_id' => $e['cliente']->id], [[$e['a'], 12, 100]]);

        $this->assertEquals(38.0, $this->stock_en_deposito($e['a'], $e['d1']->id), 'Precondicion: la venta comun ya descontó el stock.');

        $respuesta = $this->emitir_remito($venta, [[$e['a'], 2]]);

        $respuesta->assertStatus(422);

        $this->assertEquals($this->remitos_mensajes()['venta_ya_descontada'], $respuesta->json('message'));

        $this->assertEquals(38.0, $this->stock_en_deposito($e['a'], $e['d1']->id), 'El stock no cambia.');
    }

    /**
     * CA17: despues de CA4 la venta aparece con 4 unidades pendientes (A 2, C 2); una venta por
     * remitos completa y una venta comun no aparecen.
     *
     * @group remitos
     * @test
     */
    public function test_pendientes_de_remitir()
    {
        $e = $this->escenario_remitos();

        $venta = $this->venta_base($e);

        $this->remito_ok($venta, [[$e['a'], 6], [$e['b'], 5], [$e['c'], 2]]);
        $this->remito_ok($venta, [[$e['a'], 4], [$e['b'], 5]]);

        /* Una venta por remitos que se entrega entera, y una venta comun. */
        $completa = $this->venta_por_remitos([[$e['a'], 2, 100]], $e['cliente']);

        $this->remito_ok($completa, [[$e['a'], 2]]);

        $comun = $this->venta_con_marca(['client_id' => $e['cliente']->id], [[$e['b'], 1, 200]]);

        $respuesta = $this->getJson('api/delivery-notes/pending-sales');

        $respuesta->assertStatus(200);

        $por_venta = [];

        foreach ($respuesta->json('models') as $fila) {
            $por_venta[(int) $fila['sale_id']] = $fila;
        }

        $this->assertArrayHasKey($venta->id, $por_venta, 'La venta con pendiente tiene que aparecer.');
        $this->assertEquals(4.0, (float) $por_venta[$venta->id]['pending_amount'], 'Faltan remitir 4 unidades.');

        $pendiente_por_articulo = [];

        foreach ($por_venta[$venta->id]['items'] as $fila) {
            $pendiente_por_articulo[(int) $fila['article_id']] = (float) $fila['pending'];
        }

        $this->assertEquals([$e['a']->id => 2.0, $e['c']->id => 2.0], $pendiente_por_articulo, 'Pendiente A 2 y C 2; B ya no tiene.');

        $this->assertArrayNotHasKey($completa->id, $por_venta, 'La venta entregada completa no aparece.');
        $this->assertArrayNotHasKey($comun->id, $por_venta, 'Una venta comun no aparece.');
    }
}
