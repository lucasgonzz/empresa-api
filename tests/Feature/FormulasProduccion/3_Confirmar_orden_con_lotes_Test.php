<?php

namespace Tests\Feature\FormulasProduccion;

use Illuminate\Support\Facades\DB;

/**
 * Formulas y produccion (a2a) - confirmar una orden de produccion con lotes.
 *
 * Cubre CA5 (orden de 12 baldes: FEFO en insumos, lote del producto, costo real), CA6 (lote
 * elegido a mano), CA7 (cantidad obtenida distinta de la planeada) y CA13 (codigo de lote
 * repetido / autogenerado).
 *
 * Sintaxis: PHP 7.4 estricto (nada de PHP 8).
 */
class Confirmar_orden_con_lotes_Test extends FormulasProduccionTestCase
{
    /**
     * CA5: confirmar 12 baldes con fecha 01/12/2026.
     *
     * @group formulas
     * @test
     */
    public function test_confirmar_12_baldes_fefo_lote_y_costo()
    {
        $e = $this->escenario_base();
        $a = $e['a'];

        $recipe_id = $this->guardar_formula($this->payload_formula($e));

        $orden_id = $this->confirmar_orden($recipe_id, 12, ['production_date' => '2026-12-01']);

        /* Insumos: FEFO. */
        $this->assertEquals(0.0, $this->saldo($e['lotes']['L1'], $a->id), 'L1 se consumio entero.');
        $this->assertEquals(25.6, $this->saldo($e['lotes']['L2'], $a->id));
        $this->assertEquals(25.6, $this->stock($e['leche']));
        $this->assertEquals(25.6, $this->stock_en_deposito($e['leche'], $a->id));
        $this->assertEquals(45.2, $this->stock($e['azucar']));
        $this->assertEquals(4.91, $this->stock($e['estabilizante']));

        /* Producto: +12 en un lote nuevo con vencimiento a 180 dias de la fecha de produccion. */
        $this->assertEquals(12.0, $this->stock($e['producto']));

        $lote_id = $this->lote_id($e['producto'], 'L-20261201-01');
        $this->assertNotNull($lote_id, 'El producto entra en el lote L-20261201-01.');

        $lote = $this->lote($lote_id);
        $this->assertSame('2027-05-30', substr((string) $lote->expiration_date, 0, 10));
        $this->assertSame('2026-12-01', substr((string) $lote->production_date, 0, 10));
        $this->assertEquals(2645.5, (float) $lote->cost);
        $this->assertEquals($orden_id, (int) $lote->production_batch_id, 'El lote queda vinculado a la orden.');
        $this->assertEquals(12.0, $this->saldo($lote_id, $a->id));

        /* La orden. */
        $orden = $this->orden($orden_id);
        $this->assertEquals(1, (int) $orden->is_production_run);
        $this->assertEquals(1, (int) $orden->run_number);
        $this->assertEquals($this->estado_de_orden_id('closed'), (int) $orden->production_batch_status_id);
        $this->assertEquals(28860.0, (float) $orden->materials_cost);
        $this->assertEquals(31746.0, (float) $orden->total_cost);
        $this->assertEquals(2645.5, (float) $orden->unit_cost);
        $this->assertSame('L-20261201-01', $orden->lot_code);
        $this->assertNotNull($orden->output_stock_movement_id);

        /* Tres filas de insumos con su movimiento de stock. */
        $filas = DB::table('production_batch_inputs')->where('production_batch_id', $orden_id)->get();
        $this->assertCount(3, $filas);

        foreach ($filas as $fila) {
            $this->assertNotNull($fila->stock_movement_id, 'Cada insumo guarda su movimiento.');
        }

        /* Movimientos: uno de "Insumo de produccion" por insumo y uno de "Produccion". */
        $this->assertEquals(1, $this->cantidad_de_movimientos($e['leche'], 'Insumo de produccion'));
        $this->assertEquals(1, $this->cantidad_de_movimientos($e['azucar'], 'Insumo de produccion'));
        $this->assertEquals(1, $this->cantidad_de_movimientos($e['estabilizante'], 'Insumo de produccion'));
        $this->assertEquals(1, $this->cantidad_de_movimientos($e['producto'], 'Produccion'));

        /* El movimiento de la leche saco 3 de L1 y 14,40 de L2. */
        $movimiento_leche = $this->movimientos($e['leche'], 'Insumo de produccion')->first();
        $this->assertEquals(-17.4, (float) $movimiento_leche->amount);

        $firma = $this->firma_del_movimiento($movimiento_leche->id);
        $this->assertEquals(-3.0, $firma[$e['lotes']['L1']]);
        $this->assertEquals(-14.4, $firma[$e['lotes']['L2']]);

        /* Invariante de lotes en los articulos con lotes. */
        $this->assert_invariante_en_principal($e['leche']);
        $this->assert_invariante_en_principal($e['producto']);
    }

    /**
     * CA6: eligiendo el lote L2 para la leche, L1 queda intacto y el costo sube.
     *
     * @group formulas
     * @test
     */
    public function test_lote_elegido()
    {
        $e = $this->escenario_base();
        $a = $e['a'];

        $recipe_id = $this->guardar_formula($this->payload_formula($e));

        $orden_id = $this->confirmar_orden($recipe_id, 12, [
            'production_date' => '2026-12-01',
            'inputs'          => [['article_id' => $e['leche']->id, 'article_lot_id' => $e['lotes']['L2']]],
        ]);

        $this->assertEquals(3.0, $this->saldo($e['lotes']['L1'], $a->id), 'L1 queda intacto.');
        $this->assertEquals(22.6, $this->saldo($e['lotes']['L2'], $a->id));

        $orden = $this->orden($orden_id);
        $this->assertEquals(31911.0, (float) $orden->total_cost);
        $this->assertEquals(2659.25, (float) $orden->unit_cost);

        $this->assert_invariante_en_principal($e['leche']);
    }

    /**
     * CA7: se planearon 12 pero salieron 11. Se consume lo de 12, el lote del producto es de 11 y
     * el costo unitario se reparte entre 11.
     *
     * @group formulas
     * @test
     */
    public function test_cantidad_obtenida_real()
    {
        $e = $this->escenario_base();
        $a = $e['a'];

        $recipe_id = $this->guardar_formula($this->payload_formula($e));

        $orden_id = $this->confirmar_orden($recipe_id, 12, [
            'production_date' => '2026-12-01',
            'obtained_amount' => 11,
        ]);

        $this->assertEquals(25.6, $this->stock($e['leche']), 'Consume lo de 12 baldes.');

        $lote_id = $this->lote_id($e['producto'], 'L-20261201-01');
        $this->assertNotNull($lote_id);
        $this->assertEquals(11.0, $this->saldo($lote_id, $a->id));
        $this->assertEquals(11.0, $this->stock($e['producto']));

        $orden = $this->orden($orden_id);
        $this->assertEquals(2886.0, (float) $orden->unit_cost);
        $this->assertEquals(11.0, (float) $orden->obtained_amount);
    }

    /**
     * CA13: un codigo escrito a mano que ya existe en el producto devuelve 422 y no mueve nada; el
     * autogenerado salta al siguiente libre (L-20261201-02).
     *
     * @group formulas
     * @test
     */
    public function test_codigo_de_lote_repetido()
    {
        $e = $this->escenario_base();

        $recipe_id = $this->guardar_formula($this->payload_formula($e));

        /* Primera orden: autogenerado L-20261201-01. */
        $this->confirmar_orden($recipe_id, 2, ['production_date' => '2026-12-01']);

        $this->assertNotNull($this->lote_id($e['producto'], 'L-20261201-01'));

        $stock_leche = $this->stock($e['leche']);
        $ordenes = DB::table('production_batches')->where('is_production_run', 1)->count();

        /* Segunda orden con el mismo codigo escrito a mano: 422. */
        $respuesta = $this->postJson('api/production-runs', $this->payload_orden($recipe_id, 2, [
            'production_date' => '2026-12-01',
            'lot_code'        => 'L-20261201-01',
        ]));

        $respuesta->assertStatus(422);
        $this->assertSame('Ya existe el lote L-20261201-01 de Balde helado DDL. Elegí otro código.', $respuesta->json('message'));

        $this->assertEquals($stock_leche, $this->stock($e['leche']), 'El 422 no mueve stock.');
        $this->assertEquals($ordenes, DB::table('production_batches')->where('is_production_run', 1)->count(), 'El 422 no crea la orden.');

        /* Tercera orden autogenerada: el codigo salta al 02. */
        $this->confirmar_orden($recipe_id, 2, ['production_date' => '2026-12-01']);

        $this->assertNotNull($this->lote_id($e['producto'], 'L-20261201-02'), 'El autogenerado usa el siguiente libre.');
    }
}
