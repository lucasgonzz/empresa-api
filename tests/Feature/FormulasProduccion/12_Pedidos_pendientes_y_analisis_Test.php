<?php

namespace Tests\Feature\FormulasProduccion;

use Illuminate\Support\Facades\DB;

/**
 * Produccion desde pedidos (a2b) - pedidos pendientes y analisis de produccion.
 *
 * Cubre CA1 (pedidos pendientes y el aviso sin `remitos_entregas`), CA2 (analisis por producto:
 * pendiente - stock - planificado, tandas y costo), CA3 (insumos consolidados con faltante) y CA4
 * (los renglones con variante no se planifican).
 *
 * Sintaxis: PHP 7.4 estricto (nada de PHP 8).
 */
class Pedidos_pendientes_y_analisis_Test extends ProduccionDesdePedidosTestCase
{
    /**
     * CA1: V1 y V2 con sus pendientes; sin `remitos_entregas` la lista viene vacia y explica que
     * activar, y el analisis es 422.
     *
     * @group formulas
     * @test
     */
    public function test_pedidos_pendientes_y_sin_remitos()
    {
        $e = $this->escenario_pedidos();

        $respuesta = $this->getJson('api/production-plans/pending-orders');

        $respuesta->assertStatus(200);

        $por_venta = [];

        foreach ($respuesta->json('sales') as $venta) {

            $items = [];

            foreach ($venta['items'] as $item) {
                $items[(int) $item['article_id']] = (float) $item['pending'];
            }

            $por_venta[(int) $venta['sale_id']] = $items;
        }

        $this->assertCount(2, $por_venta, 'Las dos ventas por remitos tienen algo pendiente.');
        $this->assertEquals([$e['balde']->id => 20.0, $e['cucurucho']->id => 50.0], $por_venta[$e['v1']->id], 'V1: Balde 20 y Cucurucho 50.');
        $this->assertEquals([$e['balde']->id => 8.0, $e['pote']->id => 25.0], $por_venta[$e['v2']->id], 'V2: Balde 8 (10 menos el remito de 2) y Pote 25.');

        /* Sin la extension de remitos: aviso de que activar, y el analisis se niega. */
        $this->quitar_extencion_remitos();

        $sin_remitos = $this->getJson('api/production-plans/pending-orders');

        $sin_remitos->assertStatus(200);
        $this->assertSame('remitos_entregas', $sin_remitos->json('requires_extension'));
        $this->assertSame([], $sin_remitos->json('sales'));

        $analisis = $this->analizar([$e['v1'], $e['v2']]);

        $analisis->assertStatus(422);
        $this->assertSame('Para producir desde pedidos activá la extensión Remitos y entregas.', $analisis->json('message'));
    }

    /**
     * CA2: Balde y Pote (con formula) y Cucurucho (sin formula) de V1 + V2. No escribe nada.
     *
     * @group formulas
     * @test
     */
    public function test_analisis_por_producto()
    {
        $e = $this->escenario_pedidos();

        $ordenes = DB::table('production_batches')->count();
        $movimientos = $this->cantidad_de_movimientos_de_stock();

        $respuesta = $this->analizar([$e['v1'], $e['v2']]);

        $respuesta->assertStatus(200);

        $analisis = $respuesta->json();

        /* Balde: 28 pendientes, 12 en stock, nada planificado -> 16 a producir (8 tandas). */
        $balde = $this->producto_del_analisis($analisis, $e['balde']->id);

        $this->assertNotNull($balde, 'El Balde (con formula) esta en products.');
        $this->assertEquals($e['recipe_balde'], (int) $balde['recipe_id']);
        $this->assertEquals(28.0, (float) $balde['pending']);
        $this->assertEquals(12.0, (float) $balde['stock_available']);
        $this->assertEquals(0.0, (float) $balde['planned']);
        $this->assertEquals(16.0, (float) $balde['to_produce']);
        $this->assertEquals(8.0, (float) $balde['batch_count']);
        $this->assertEqualsWithDelta(2659.25, (float) $balde['unit_cost'], 0.005);

        $ventas_balde = [];

        foreach ($balde['sales'] as $venta) {
            $ventas_balde[(int) $venta['sale_id']] = (float) $venta['pending'];
        }

        $this->assertEquals([$e['v1']->id => 20.0, $e['v2']->id => 8.0], $ventas_balde, 'El Balde se debe a V1 (20) y V2 (8).');

        /* Pote: 25 pendientes, stock 0 -> 25 a producir (rinde 1: 25 tandas). */
        $pote = $this->producto_del_analisis($analisis, $e['pote']->id);

        $this->assertNotNull($pote, 'El Pote (con formula) esta en products.');
        $this->assertEquals(25.0, (float) $pote['pending']);
        $this->assertEquals(0.0, (float) $pote['stock_available']);
        $this->assertEquals(25.0, (float) $pote['to_produce']);
        $this->assertEquals(25.0, (float) $pote['batch_count']);
        $this->assertEqualsWithDelta(1900.0, (float) $pote['unit_cost'], 0.005);

        /* Cucurucho: sin formula, se informa y no se planifica. */
        $this->assertCount(1, $analisis['without_formula']);
        $this->assertEquals($e['cucurucho']->id, (int) $analisis['without_formula'][0]['article_id']);
        $this->assertEquals(50.0, (float) $analisis['without_formula'][0]['pending']);
        $this->assertEquals(100.0, (float) $analisis['without_formula'][0]['stock_available']);
        $this->assertNull($this->producto_del_analisis($analisis, $e['cucurucho']->id), 'El Cucurucho no se planifica.');

        /* 16 x 2.659,25 + 25 x 1.900 = 90.048. */
        $this->assertEqualsWithDelta(90048.0, (float) $analisis['estimated_cost'], 0.005);

        /* Es una lectura: no escribe nada. */
        $this->assertEquals($ordenes, DB::table('production_batches')->count(), 'El analisis no crea ordenes.');
        $this->assertEquals($movimientos, $this->cantidad_de_movimientos_de_stock(), 'El analisis no mueve stock.');
        $this->assertEquals(12.0, $this->stock($e['balde']));
    }

    /**
     * CA2 (resto): con solo V1 el Balde pide 8; las ventas sin pendiente o de otro dueño se
     * ignoran; si ninguna sirve, 422 y no se escribe nada.
     *
     * @group formulas
     * @test
     */
    public function test_analisis_ignora_ventas_ajenas_o_sin_pendiente()
    {
        $e = $this->escenario_pedidos();

        /* Solo V1: pendiente 20, stock 12 -> a producir 8. */
        $solo_v1 = $this->analizar([$e['v1']]);

        $solo_v1->assertStatus(200);

        $balde = $this->producto_del_analisis($solo_v1->json(), $e['balde']->id);

        $this->assertEquals(20.0, (float) $balde['pending']);
        $this->assertEquals(8.0, (float) $balde['to_produce']);

        /* V3: una venta por remitos que ya se entrego entera (sin pendiente). */
        $v3 = $this->venta_por_remitos([[$e['cucurucho'], 5, 100]], $e['sur']);
        $this->remito_ok($v3, [[$e['cucurucho'], 5]]);

        /* Una venta por remitos de OTRO dueño con Balde pendiente. */
        $otro = $this->remitos_otro_duenio();

        $ajena = DB::table('sales')->insertGetId([
            'user_id'             => $otro,
            'num'                 => 1,
            'uses_delivery_notes' => 1,
            'created_at'          => now(),
            'updated_at'          => now(),
        ]);

        DB::table('article_sale')->insert([
            'sale_id'    => $ajena,
            'article_id' => $e['balde']->id,
            'amount'     => 100,
            'price'      => 4000,
        ]);

        $mezcla = $this->postJson('api/production-plans/analyze', ['sale_ids' => [$e['v1']->id, $v3->id, $ajena]]);

        $mezcla->assertStatus(200);

        $balde = $this->producto_del_analisis($mezcla->json(), $e['balde']->id);

        $this->assertEquals(20.0, (float) $balde['pending'], 'La venta ajena y la sin pendiente no suman.');

        /* Ninguna venta valida: 422 y no se escribe nada. */
        $ordenes = DB::table('production_batches')->count();

        $ninguna = $this->postJson('api/production-plans/analyze', ['sale_ids' => [$v3->id, $ajena]]);

        $ninguna->assertStatus(422);
        $this->assertSame('Elegí al menos un pedido con algo por entregar.', $ninguna->json('message'));

        $this->assertEquals($ordenes, DB::table('production_batches')->count());
    }

    /**
     * CA3: los insumos de las dos formulas se juntan en una sola lista en unidad de stock, con el
     * faltante contra el deposito y el aviso con la cuenta.
     *
     * @group formulas
     * @test
     */
    public function test_insumos_consolidados_con_faltante()
    {
        $e = $this->escenario_pedidos();

        $respuesta = $this->analizar([$e['v1'], $e['v2']]);

        $respuesta->assertStatus(200);

        $insumos = $respuesta->json('inputs');

        /* Leche: 8 tandas x 2,9 l + 25 x 1 l = 48,20 l; hay 43 -> faltan 5,20. */
        $leche = $this->fila_de_articulo($insumos, $e['leche']->id);

        $this->assertNotNull($leche, 'La leche esta en los insumos consolidados.');
        $this->assertEquals(48.2, (float) $leche['amount']);
        $this->assertSame('l', $leche['stock_unit']);
        $this->assertEquals(43.0, (float) $leche['stock_available']);
        $this->assertEquals(5.2, (float) $leche['shortage']);

        /* Azucar: 6,40 + 12,50 = 18,90 kg; hay 50. */
        $azucar = $this->fila_de_articulo($insumos, $e['azucar']->id);

        $this->assertEquals(18.9, (float) $azucar['amount']);
        $this->assertSame('kg', $azucar['stock_unit']);
        $this->assertEquals(50.0, (float) $azucar['stock_available']);
        $this->assertEquals(0.0, (float) $azucar['shortage']);

        /* Estabilizante: solo el Balde, 8 tandas x 15 g = 0,12 kg. */
        $estabilizante = $this->fila_de_articulo($insumos, $e['estabilizante']->id);

        $this->assertEquals(0.12, (float) $estabilizante['amount']);
        $this->assertEquals(0.0, (float) $estabilizante['shortage']);

        $this->assertContains('Faltan insumos para producir todo: Leche 5,20 l.', $respuesta->json('warnings'));
    }

    /**
     * CA4: un renglon de Pote con variante va a `with_variants` con el texto del PLAN y no suma al
     * pendiente del Pote.
     *
     * @group formulas
     * @test
     */
    public function test_renglon_con_variante_no_se_planifica()
    {
        $e = $this->escenario_pedidos();

        /* V3 por remitos con 3 Potes; el renglon se marca como variante (el id no necesita existir). */
        $v3 = $this->venta_por_remitos([[$e['pote'], 3, 2500]], $e['sur']);

        DB::table('article_sale')->where('sale_id', $v3->id)->where('article_id', $e['pote']->id)->update(['article_variant_id' => 987654]);

        $respuesta = $this->analizar([$e['v2'], $v3]);

        $respuesta->assertStatus(200);

        $analisis = $respuesta->json();

        $pote = $this->producto_del_analisis($analisis, $e['pote']->id);

        $this->assertNotNull($pote, 'El renglon sin variante del Pote (V2) se sigue planificando.');
        $this->assertEquals(25.0, (float) $pote['pending'], 'Los 3 Potes con variante no suman.');

        $this->assertCount(1, $analisis['with_variants']);
        $this->assertEquals($e['pote']->id, (int) $analisis['with_variants'][0]['article_id']);
        $this->assertSame(
            'Los artículos con variantes no se planifican desde pedidos: cargá la orden a mano.',
            $analisis['with_variants'][0]['message']
        );
    }
}
