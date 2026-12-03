<?php

namespace Tests\Feature\Remitos;

use App\Models\Combo;
use App\Models\Sale;
use App\Models\StockMovement;
use Illuminate\Support\Facades\DB;

/**
 * Remitos y entregas (a3a) - convivencia de la venta por remitos con edicion, borrado, acopio,
 * notas de credito y cambio de sucursal.
 *
 * Cubre CA11 (edicion y combos), CA12 (borrar la venta), CA13 (acopio), CA14 (nota de credito) y
 * CA15 (cambio de sucursal).
 *
 * IMPORTANTE (PHP 7.4): el codigo tiene que correr en PHP 7.4 (ver RESTRICCIONES.md de la mision).
 */
class Convivencia_edicion_borrado_acopio_nc_Test extends RemitosTestCase
{
    /**
     * Venta por remitos de A 12 y B 10 con un remito de A 10.
     *
     * @param array $e
     * @return \App\Models\Sale
     */
    protected function venta_con_a_remitido($e)
    {
        $venta = $this->venta_por_remitos([[$e['a'], 12, 100], [$e['b'], 10, 200]], $e['cliente']);

        $this->remito_ok($venta, [[$e['a'], 10]]);

        return $venta;
    }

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
     * Combo propio de 2 unidades del componente, con su renglon como lo manda Vender.
     *
     * @param \App\Models\Article $componente
     * @return array  El renglon del combo.
     */
    protected function renglon_de_combo($componente)
    {
        $combo = Combo::create([
            'num'     => 9003,
            'name'    => 'zz Combo remitos',
            'price'   => 500,
            'cost'    => 200,
            'user_id' => $this->usuario()->id,
        ]);

        $combo->articles()->attach($componente->id, ['amount' => 2]);

        return [
            'is_combo'     => true,
            'id'           => $combo->id,
            'name'         => $combo->name,
            'amount'       => 1,
            'price_vender' => 500,
            'articles'     => [
                ['id' => $componente->id, 'name' => $componente->name, 'pivot' => ['amount' => 2]],
            ],
        ];
    }

    /**
     * CA11: con A remitido 10 de 12, editar la venta dejando A en 5 es 422 con el mensaje del plan y
     * la venta no cambia.
     *
     * @group remitos
     * @test
     */
    public function test_edicion_no_deja_menos_que_lo_remitido()
    {
        $e = $this->escenario_remitos();

        $venta = $this->venta_con_a_remitido($e);

        $this->remitos_avanzar_reloj();

        $respuesta = $this->actualizar_venta($venta, $this->remitos_items([[$e['a'], 5, 100], [$e['b'], 10, 200]]), ['client_id' => $e['cliente']->id]);

        $respuesta->assertStatus(422);

        $this->assertEquals(
            'Del artículo '.$e['a']->name.' ya se remitieron 10: no podés dejarlo en 5',
            $respuesta->json('message')
        );

        $this->assertEquals(12.0, $this->pendiente_de($venta)[$e['a']->id]['ordered'], 'El pedido de A sigue en 12.');
        $this->assertEquals(3200.0, round((float) Sale::find($venta->id)->total, 2), 'El total de la venta no cambia.');
    }

    /**
     * CA11: no se puede quitar de la venta un articulo que ya tiene remitos.
     *
     * @group remitos
     * @test
     */
    public function test_edicion_no_quita_un_articulo_remitido()
    {
        $e = $this->escenario_remitos();

        $venta = $this->venta_con_a_remitido($e);

        $this->remitos_avanzar_reloj();

        $respuesta = $this->actualizar_venta($venta, $this->remitos_items([[$e['b'], 10, 200]]), ['client_id' => $e['cliente']->id]);

        $respuesta->assertStatus(422);

        $this->assertArrayHasKey($e['a']->id, $this->pendiente_de($venta), 'A sigue en la venta.');
    }

    /**
     * CA11: editar A a 10 (lo remitido) mandando `discount_stock` en 1 sale bien, el stock no cambia,
     * `discount_stock` sigue en 0 y el pendiente de A queda en 0.
     *
     * @group remitos
     * @test
     */
    public function test_edicion_con_discount_stock_no_descuenta()
    {
        $e = $this->escenario_remitos();

        $venta = $this->venta_con_a_remitido($e);

        $this->assertEquals(40.0, $this->stock_en_deposito($e['a'], $e['d1']->id), 'Precondicion: el remito de 10 bajo A a 40.');

        $this->remitos_avanzar_reloj();

        $this->actualizar_venta(
            $venta,
            $this->remitos_items([[$e['a'], 10, 100], [$e['b'], 10, 200]]),
            ['client_id' => $e['cliente']->id, 'discount_stock' => 1]
        )->assertStatus(200);

        $this->assertEquals(40.0, $this->stock_en_deposito($e['a'], $e['d1']->id), 'El stock de A no cambia.');
        $this->assertEquals(30.0, $this->stock_en_deposito($e['b'], $e['d1']->id), 'El stock de B no cambia.');

        $guardada = Sale::find($venta->id);

        $this->assertNotNull($guardada->discount_stock, 'discount_stock no puede quedar en null.');
        $this->assertEquals(0, (int) $guardada->discount_stock, 'discount_stock sigue en 0 aunque el pedido mande 1.');
        $this->assertEquals(1, (int) $guardada->uses_delivery_notes, 'La venta sigue siendo por remitos.');

        $pendiente = $this->pendiente_de($venta);

        $this->assertEquals(10.0, $pendiente[$e['a']->id]['ordered'], 'Pedido de A.');
        $this->assertEquals(0.0, $pendiente[$e['a']->id]['pending'], 'Pendiente de A.');
        $this->assertNotNull($pendiente[$e['a']->id]['pending']);
    }

    /**
     * CA11: una venta por remitos no admite combos, ni al crearla ni al editarla (422 con el mensaje
     * del plan, y no se crea ni se cambia nada).
     *
     * @group remitos
     * @test
     */
    public function test_combos_no_van_en_venta_por_remitos()
    {
        $e = $this->escenario_remitos();

        $componente = $this->remitos_articulo('zz Remito componente de combo', 40, [$e['d1']->id => 20]);

        $combo = $this->renglon_de_combo($componente);

        /* Al crearla. */
        $ventas_antes = Sale::count();

        $this->remitos_avanzar_reloj();

        $creada = $this->postJson('api/sale', $this->payload_venta(
            [$combo, ['article' => $e['a'], 'amount' => 2, 'price' => 100]],
            ['client_id' => $e['cliente']->id, 'uses_delivery_notes' => 1]
        ));

        $creada->assertStatus(422);

        $this->assertEquals($this->remitos_mensajes()['combos'], $creada->json('message'));
        $this->assertEquals($ventas_antes, Sale::count(), 'No se creo la venta.');
        $this->assertEquals(20.0, $this->stock_en_deposito($componente, $e['d1']->id), 'El componente no se toca.');

        /* Al editarla. */
        $venta = $this->venta_por_remitos([[$e['a'], 12, 100]], $e['cliente']);

        $this->remitos_avanzar_reloj();

        $editada = $this->actualizar_venta($venta, [$combo, ['article' => $e['a'], 'amount' => 12, 'price' => 100]], ['client_id' => $e['cliente']->id]);

        $editada->assertStatus(422);

        $this->assertEquals($this->remitos_mensajes()['combos'], $editada->json('message'));
        $this->assertEquals(20.0, $this->stock_en_deposito($componente, $e['d1']->id), 'El componente no se toca al editar.');
    }

    /**
     * CA12: borrar la venta con los remitos 1 y 2 vigentes devuelve el stock UNA sola vez (50/30/20) y
     * deja los remitos anulados, sin movimientos 'Anulacion de remito' (no se devuelve dos veces).
     *
     * @group remitos
     * @test
     */
    public function test_borrar_la_venta_devuelve_el_stock_una_vez()
    {
        $e = $this->escenario_remitos();

        $venta = $this->venta_base($e);

        $remito_1 = $this->remito_ok($venta, [[$e['a'], 6], [$e['b'], 5], [$e['c'], 2]]);
        $remito_2 = $this->remito_ok($venta, [[$e['a'], 4], [$e['b'], 5]]);

        $this->assertEquals(40.0, $this->stock_en_deposito($e['a'], $e['d1']->id), 'Precondicion: A en 40.');

        $this->deleteJson('api/sale/'.$venta->id)->assertStatus(200);

        $this->assertEquals(50.0, $this->stock_en_deposito($e['a'], $e['d1']->id), 'Stock de A vuelve a 50 (una sola vez).');
        $this->assertEquals(30.0, $this->stock_en_deposito($e['b'], $e['d1']->id), 'Stock de B vuelve a 30.');
        $this->assertEquals(20.0, $this->stock_en_deposito($e['c'], $e['d1']->id), 'Stock de C vuelve a 20.');

        foreach ([$remito_1['id'], $remito_2['id']] as $remito_id) {

            $en_base = $this->remito_en_base($remito_id);

            $this->assertNotNull($en_base, 'El remito sigue existiendo.');
            $this->assertNotNull($en_base->annulled_at, 'El remito '.$remito_id.' queda anulado al borrar la venta.');
        }

        $this->assertEquals(
            0,
            StockMovement::where('sale_id', $venta->id)->where('concepto_stock_movement_id', $this->concepto_id('Anulacion de remito'))->count(),
            'Borrar la venta no genera movimientos de anulacion de remito.'
        );
    }

    /**
     * CA13: "unidades entregadas" (acopio) de una venta por remitos es 422 con el mensaje del plan;
     * en una venta comun sigue funcionando.
     *
     * @group remitos
     * @test
     */
    public function test_acopio_no_aplica_a_una_venta_por_remitos()
    {
        $e = $this->escenario_remitos();

        $payload = ['articles' => [['id' => $e['a']->id, 'add_delivered_amount' => 1, 'article_variant_id' => 0]]];

        $por_remitos = $this->venta_por_remitos([[$e['a'], 12, 100]], $e['cliente']);

        $rechazada = $this->putJson('api/sale/unidades-entregadas/'.$por_remitos->id, $payload);

        $rechazada->assertStatus(422);

        $this->assertEquals($this->remitos_mensajes()['acopio'], $rechazada->json('message'));

        /* La venta comun, con la extension de remitos prendida, sigue como siempre. */
        $comun = $this->venta_con_marca(['client_id' => $e['cliente']->id], [[$e['b'], 5, 200]]);

        $this->putJson('api/sale/unidades-entregadas/'.$comun->id, [
            'articles' => [['id' => $e['b']->id, 'add_delivered_amount' => 1, 'article_variant_id' => 0]],
        ])->assertStatus(200);
    }

    /**
     * CA14: devolver 2 de A en una venta por remitos con A remitido 6 repone 2 al stock; devolver 2
     * en una venta por remitos sin remitos no repone nada (no aparece stock fantasma).
     *
     * @group remitos
     * @test
     */
    public function test_nota_de_credito_repone_lo_remitido_y_no_mas()
    {
        $e = $this->escenario_remitos();

        $con_remito = $this->venta_por_remitos([[$e['a'], 12, 100]], $e['cliente']);

        $this->remito_ok($con_remito, [[$e['a'], 6]]);

        $this->assertEquals(44.0, $this->stock_en_deposito($e['a'], $e['d1']->id), 'Precondicion: el remito de 6 bajo A a 44.');

        $this->devolver_de_venta($con_remito, $e['a'], 12, 2, 100)->assertStatus(201);

        $this->assertEquals(46.0, $this->stock_en_deposito($e['a'], $e['d1']->id), 'Devolver 2 de lo remitido repone 2.');

        /* Una venta por remitos sin remitos: la devolucion no inventa stock. */
        $sin_remito = $this->venta_por_remitos([[$e['b'], 10, 200]], $e['cliente']);

        $this->assertEquals(30.0, $this->stock_en_deposito($e['b'], $e['d1']->id), 'Precondicion: B sin tocar.');

        $this->devolver_de_venta($sin_remito, $e['b'], 10, 2, 200);

        $this->assertEquals(30.0, $this->stock_en_deposito($e['b'], $e['d1']->id), 'Sin remitos no hay nada que reponer: stock fantasma.');
    }

    /**
     * CA15: editar una venta por remitos pasandola a otra sucursal no muda stock ni genera
     * movimientos 'Act Venta'; el stock de las dos sucursales queda como estaba.
     *
     * @group remitos
     * @test
     */
    public function test_cambio_de_sucursal_no_muda_stock()
    {
        $e = $this->escenario_remitos();

        $d2 = $this->segunda_sucursal();

        $articulo = $this->remitos_articulo('zz Remito en dos depositos', 60, [$e['d1']->id => 50, $d2->id => 10]);

        $venta = $this->venta_por_remitos([[$articulo, 12, 100]], $e['cliente'], ['address_id' => $e['d1']->id]);

        $this->remito_ok($venta, [[$articulo, 6]]);

        $this->assertEquals(44.0, $this->stock_en_deposito($articulo, $e['d1']->id), 'Precondicion: el remito salio de D1.');

        $this->remitos_avanzar_reloj();

        $this->actualizar_venta(
            $venta,
            $this->remitos_items([[$articulo, 12, 100]]),
            ['client_id' => $e['cliente']->id, 'address_id' => $d2->id]
        )->assertStatus(200);

        $this->assertEquals(
            0,
            StockMovement::where('sale_id', $venta->id)->where('concepto_stock_movement_id', $this->concepto_id('Act Venta'))->count(),
            'Cambiar de sucursal una venta por remitos no genera movimientos Act Venta.'
        );

        $this->assertEquals(44.0, $this->stock_en_deposito($articulo, $e['d1']->id), 'Stock de D1 sin cambios.');
        $this->assertEquals(10.0, $this->stock_en_deposito($articulo, $d2->id), 'Stock de D2 sin cambios.');

        $this->assertEquals(
            $d2->id,
            (int) DB::table('sales')->where('id', $venta->id)->value('address_id'),
            'La venta si cambio de sucursal.'
        );
    }
}
