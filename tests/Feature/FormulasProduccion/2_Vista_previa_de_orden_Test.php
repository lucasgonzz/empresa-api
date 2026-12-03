<?php

namespace Tests\Feature\FormulasProduccion;

use Illuminate\Support\Facades\DB;

/**
 * Formulas y produccion (a2a) - vista previa de una orden de produccion.
 *
 * Cubre CA4: orden de 12 baldes (6 tandas). La vista previa muestra insumos, lotes propuestos por
 * FEFO, costo estimado, y el codigo y vencimiento del lote del producto, SIN escribir nada.
 *
 * Sintaxis: PHP 7.4 estricto (nada de PHP 8).
 */
class Vista_previa_de_orden_Test extends FormulasProduccionTestCase
{
    /**
     * CA4: 12 baldes. Leche 17,40 l repartidos L1 3 + L2 14,40; Azucar 4,80 kg; Estabilizante 0,09
     * kg; costo 31.746,00 (2.645,50 por balde); lote L-20270101-01 que vence 30/06/2027. Stock,
     * lotes y ordenes quedan como estaban.
     *
     * @group formulas
     * @test
     */
    public function test_vista_previa_12_baldes_no_escribe()
    {
        $e = $this->escenario_base();

        $recipe_id = $this->guardar_formula($this->payload_formula($e));

        $stock_leche = $this->stock($e['leche']);
        $saldo_l1 = $this->saldo($e['lotes']['L1'], $e['a']->id);
        $saldo_l2 = $this->saldo($e['lotes']['L2'], $e['a']->id);
        $lotes_antes = DB::table('article_lots')->count();
        $movimientos_antes = DB::table('stock_movements')->count();
        $ordenes_antes = DB::table('production_batches')->where('is_production_run', 1)->count();

        $respuesta = $this->postJson('api/production-runs/preview', $this->payload_orden($recipe_id, 12));

        $respuesta->assertStatus(200);

        $this->assertEquals(6.0, (float) $respuesta->json('tandas'));

        $filas = $respuesta->json('inputs');

        $leche = $this->fila_de_articulo($filas, $e['leche']->id);
        $this->assertNotNull($leche, 'La vista previa trae la leche.');
        $this->assertEquals(17.4, (float) $leche['amount']);
        $this->assertEquals(3.0, $this->parte_del_lote($leche, $e['lotes']['L1']), 'L1 se consume primero (vence antes).');
        $this->assertEquals(14.4, $this->parte_del_lote($leche, $e['lotes']['L2']));
        $this->assertEquals(0.0, (float) $leche['shortage']);

        foreach ($leche['lots'] as $parte) {
            if ((int) $parte['article_lot_id'] === (int) $e['lotes']['L1']) {
                $this->assertSame('2027-01-10', substr($parte['expiration_date'], 0, 10));
            }
            if ((int) $parte['article_lot_id'] === (int) $e['lotes']['L2']) {
                $this->assertSame('2027-01-20', substr($parte['expiration_date'], 0, 10));
            }
        }

        $azucar = $this->fila_de_articulo($filas, $e['azucar']->id);
        $this->assertEquals(4.8, (float) $azucar['amount']);

        $estabilizante = $this->fila_de_articulo($filas, $e['estabilizante']->id);
        $this->assertEquals(0.09, (float) $estabilizante['amount']);

        $this->assertEquals(28860.0, (float) $respuesta->json('materials_cost'));
        $this->assertEquals(31746.0, (float) $respuesta->json('total_cost'));
        $this->assertEquals(2645.5, (float) $respuesta->json('unit_cost'));
        $this->assertSame('L-20270101-01', $respuesta->json('lot_code'));
        $this->assertSame('2027-06-30', substr((string) $respuesta->json('expiration_date'), 0, 10));

        /* No escribe: ni stock, ni lotes, ni movimientos, ni ordenes. */
        $this->assertEquals($stock_leche, $this->stock($e['leche']));
        $this->assertEquals($saldo_l1, $this->saldo($e['lotes']['L1'], $e['a']->id));
        $this->assertEquals($saldo_l2, $this->saldo($e['lotes']['L2'], $e['a']->id));
        $this->assertEquals($lotes_antes, DB::table('article_lots')->count(), 'La vista previa no crea lotes.');
        $this->assertEquals($movimientos_antes, DB::table('stock_movements')->count(), 'La vista previa no mueve stock.');
        $this->assertEquals($ordenes_antes, DB::table('production_batches')->where('is_production_run', 1)->count(), 'La vista previa no crea ordenes.');
    }
}
