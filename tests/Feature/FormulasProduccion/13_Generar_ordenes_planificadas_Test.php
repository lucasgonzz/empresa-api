<?php

namespace Tests\Feature\FormulasProduccion;

use Illuminate\Support\Facades\DB;

/**
 * Produccion desde pedidos (a2b) - generar las ordenes planificadas.
 *
 * Cubre CA5 (una orden planificada por producto, sin mover stock), CA6 (doble clic y reanalisis:
 * lo planificado se resta del "a producir") y CA7 (cantidad editada antes de generar).
 *
 * Sintaxis: PHP 7.4 estricto (nada de PHP 8).
 */
class Generar_ordenes_planificadas_Test extends ProduccionDesdePedidosTestCase
{
    /**
     * CA5: V1 + V2 generan la orden 1 (Balde 16) y la 2 (Pote 25), ligadas a sus pedidos, sin tocar
     * el stock ni crear insumos o movimientos.
     *
     * @group formulas
     * @test
     */
    public function test_genera_planificadas_sin_mover_stock()
    {
        $e = $this->escenario_pedidos();
        $a = $e['a'];

        $movimientos = $this->cantidad_de_movimientos_de_stock();
        $insumos = DB::table('production_batch_inputs')->count();

        $respuesta = $this->planificar([$e['v1'], $e['v2']], ['client_token' => 'plan-ca5']);

        $respuesta->assertStatus(201);
        $this->assertCount(2, $respuesta->json('models'), 'La respuesta trae las dos ordenes.');
        $this->assertContains('Faltan insumos para producir todo: Leche 5,20 l.', $respuesta->json('warnings'));

        $ordenes = $this->ordenes_planificadas();

        $this->assertCount(2, $ordenes);

        /* Orden 1: el Balde, 16 unidades = 8 tandas. */
        $balde = $ordenes[0];

        $this->assertEquals(1, (int) $balde->run_number);
        $this->assertEquals($e['balde']->id, (int) $balde->article_id);
        $this->assertEquals($e['recipe_balde'], (int) $balde->recipe_id);
        $this->assertEquals(16.0, (float) $balde->planned_amount);
        $this->assertEquals(8.0, (float) $balde->batch_count);
        $this->assertSame('orders', $balde->source);
        $this->assertSame('2027-01-02', substr((string) $balde->production_date, 0, 10));
        $this->assertSame('open', $this->slug_de_estado_de_orden($balde->id), 'Queda Planificada (estado open).');
        $this->assertEquals(1, (int) $balde->is_production_run);

        /* Orden 2: el Pote, 25 unidades. */
        $pote = $ordenes[1];

        $this->assertEquals(2, (int) $pote->run_number);
        $this->assertEquals($e['pote']->id, (int) $pote->article_id);
        $this->assertEquals(25.0, (float) $pote->planned_amount);
        $this->assertEquals(25.0, (float) $pote->batch_count);
        $this->assertSame('open', $this->slug_de_estado_de_orden($pote->id));

        /* Los pedidos que cubre cada orden. */
        $this->assertEquals([
            [$e['v1']->id, $e['balde']->id, 20.0],
            [$e['v2']->id, $e['balde']->id, 8.0],
        ], $this->pedidos_de_orden($balde->id), 'La orden 1 cubre V1 (20) y V2 (8).');

        $this->assertEquals([
            [$e['v2']->id, $e['pote']->id, 25.0],
        ], $this->pedidos_de_orden($pote->id), 'La orden 2 cubre V2 (25).');

        /* El detalle de la orden (`GET api/production-runs/{id}`) trae los pedidos que cubre. */
        $detalle = $this->getJson('api/production-runs/'.$balde->id);

        $detalle->assertStatus(200);

        $cubiertos = [];

        foreach ($detalle->json('model.sales') as $venta) {
            $cubiertos[(int) $venta['sale_id']] = [$venta['client_name'], (float) $venta['amount']];
        }

        $this->assertEquals([
            $e['v1']->id => ['Heladería Sur', 20.0],
            $e['v2']->id => ['Heladería Centro', 8.0],
        ], $cubiertos, 'El detalle de la orden 1 trae sales con cliente y cantidad.');

        /* No mueve stock: planificar no es producir. */
        $this->assertEquals(3.0, $this->saldo($e['lotes']['L1'], $a->id), 'L1 intacto.');
        $this->assertEquals(40.0, $this->saldo($e['lotes']['L2'], $a->id), 'L2 intacto.');
        $this->assertEquals(43.0, $this->stock($e['leche']));
        $this->assertEquals(50.0, $this->stock($e['azucar']));
        $this->assertEquals(12.0, $this->stock($e['balde']));
        $this->assertEquals(0.0, $this->stock($e['pote']));
        $this->assertEquals($movimientos, $this->cantidad_de_movimientos_de_stock(), 'Ningun movimiento de stock nuevo.');
        $this->assertEquals($insumos, DB::table('production_batch_inputs')->count(), 'Ninguna fila de insumos consumidos.');
    }

    /**
     * CA6: el mismo `client_token` devuelve las mismas ordenes (200) y un nuevo analisis ya las
     * descuenta: nada mas para producir.
     *
     * @group formulas
     * @test
     */
    public function test_mismo_token_y_reanalisis()
    {
        $e = $this->escenario_pedidos();

        $primera = $this->planificar([$e['v1'], $e['v2']], ['client_token' => 'plan-ca6']);

        $primera->assertStatus(201);

        $segunda = $this->planificar([$e['v1'], $e['v2']], ['client_token' => 'plan-ca6']);

        $segunda->assertStatus(200);

        $ids_primera = [];
        $ids_segunda = [];

        foreach ($primera->json('models') as $modelo) {
            $ids_primera[] = (int) $modelo['id'];
        }

        foreach ($segunda->json('models') as $modelo) {
            $ids_segunda[] = (int) $modelo['id'];
        }

        sort($ids_primera);
        sort($ids_segunda);

        $this->assertEquals($ids_primera, $ids_segunda, 'El doble clic devuelve las mismas ordenes.');
        $this->assertCount(2, $this->ordenes_planificadas(), 'Siguen siendo dos ordenes.');

        /* Reanalisis: lo planificado se resta del "a producir". */
        $analisis = $this->analizar([$e['v1'], $e['v2']]);

        $analisis->assertStatus(200);

        $balde = $this->producto_del_analisis($analisis->json(), $e['balde']->id);
        $pote = $this->producto_del_analisis($analisis->json(), $e['pote']->id);

        $this->assertEquals(16.0, (float) $balde['planned'], 'El Balde ya tiene 16 planificados.');
        $this->assertEquals(0.0, (float) $balde['to_produce'], '28 - 12 de stock - 16 planificados = 0.');
        $this->assertEquals(25.0, (float) $pote['planned']);
        $this->assertEquals(0.0, (float) $pote['to_produce']);
    }

    /**
     * CA7: con `items` el usuario pisa lo calculado: Balde 20 (10 tandas) y Pote 0 (no producir).
     *
     * @group formulas
     * @test
     */
    public function test_cantidad_editada()
    {
        $e = $this->escenario_pedidos();

        $respuesta = $this->planificar([$e['v1'], $e['v2']], [
            'items' => [
                ['recipe_id' => $e['recipe_balde'], 'amount' => 20],
                ['recipe_id' => $e['recipe_pote'], 'amount' => 0],
            ],
        ]);

        $respuesta->assertStatus(201);

        $ordenes = $this->ordenes_planificadas();

        $this->assertCount(1, $ordenes, 'El Pote con 0 no genera orden.');
        $this->assertEquals($e['balde']->id, (int) $ordenes[0]->article_id);
        $this->assertEquals(20.0, (float) $ordenes[0]->planned_amount);
        $this->assertEquals(10.0, (float) $ordenes[0]->batch_count);
    }
}
