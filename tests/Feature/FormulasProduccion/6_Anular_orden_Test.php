<?php

namespace Tests\Feature\FormulasProduccion;

use Illuminate\Support\Facades\DB;

/**
 * Formulas y produccion (a2a) - anular una orden de produccion.
 *
 * Cubre CA12: anular devuelve cada insumo a los MISMOS lotes y saca el producto; anular dos
 * veces es 422; si parte del lote del producto ya se vendio, no deja anular.
 *
 * Sintaxis: PHP 7.4 estricto (nada de PHP 8).
 */
class Anular_orden_Test extends FormulasProduccionTestCase
{
    /**
     * Arma la formula del PLAN y confirma 12 baldes con fecha 01/12/2026.
     *
     * @param array $e  Escenario.
     * @return int  id de la orden.
     */
    protected function orden_de_12($e)
    {
        $recipe_id = $this->guardar_formula($this->payload_formula($e));

        return $this->confirmar_orden($recipe_id, 12, ['production_date' => '2026-12-01']);
    }

    /**
     * CA12 (devolucion): la orden se anula y todo vuelve a su lugar; la segunda anulacion es 422.
     *
     * @group formulas
     * @test
     */
    public function test_anular_devuelve_a_los_mismos_lotes()
    {
        $e = $this->escenario_base();
        $a = $e['a'];

        $orden_id = $this->orden_de_12($e);

        $this->postJson('api/production-runs/'.$orden_id.'/cancel')->assertStatus(200);

        $this->assertEquals(3.0, $this->saldo($e['lotes']['L1'], $a->id), 'L1 vuelve a 3.');
        $this->assertEquals(40.0, $this->saldo($e['lotes']['L2'], $a->id), 'L2 vuelve a 40.');
        $this->assertEquals(43.0, $this->stock($e['leche']));
        $this->assertEquals(50.0, $this->stock($e['azucar']));
        $this->assertEquals(5.0, $this->stock($e['estabilizante']));

        $lote_id = $this->lote_id($e['producto'], 'L-20261201-01');
        $this->assertNotNull($lote_id, 'El lote del producto sigue existiendo.');
        $this->assertEquals(0.0, $this->saldo($lote_id, $a->id), 'El lote del producto queda en 0.');
        $this->assertEquals(0.0, $this->stock($e['producto']));

        $orden = $this->orden($orden_id);
        $this->assertEquals($this->estado_de_orden_id('canceled'), (int) $orden->production_batch_status_id);
        $this->assertNotNull($orden->canceled_at);

        $this->assert_invariante_en_principal($e['leche']);
        $this->assert_invariante_en_principal($e['producto']);
    }

    /**
     * CA12 (doble anulacion): la segunda vez es 422 y no mueve nada.
     *
     * @group formulas
     * @test
     */
    public function test_anular_dos_veces_422()
    {
        $e = $this->escenario_base();

        $orden_id = $this->orden_de_12($e);

        $this->postJson('api/production-runs/'.$orden_id.'/cancel')->assertStatus(200);

        $stock_leche = $this->stock($e['leche']);
        $movimientos = DB::table('stock_movements')->count();

        $respuesta = $this->postJson('api/production-runs/'.$orden_id.'/cancel');

        $respuesta->assertStatus(422);
        $this->assertSame('La orden ya está anulada.', $respuesta->json('message'));

        $this->assertEquals($stock_leche, $this->stock($e['leche']));
        $this->assertEquals($movimientos, DB::table('stock_movements')->count());
    }

    /**
     * CA12 (lote vendido): con 5 baldes ya vendidos no se puede anular y nada se mueve.
     *
     * @group formulas
     * @test
     */
    public function test_no_anula_si_el_lote_ya_salio()
    {
        $e = $this->escenario_base();
        $a = $e['a'];

        $orden_id = $this->orden_de_12($e);

        $this->crear_venta([['article' => $e['producto'], 'amount' => 5, 'price' => 5000]]);

        $lote_id = $this->lote_id($e['producto'], 'L-20261201-01');
        $this->assertEquals(7.0, $this->saldo($lote_id, $a->id), 'Precondicion: salieron 5 del lote.');

        $movimientos = DB::table('stock_movements')->count();

        $respuesta = $this->postJson('api/production-runs/'.$orden_id.'/cancel');

        $respuesta->assertStatus(422);
        $this->assertSame('No se puede anular: del lote L-20261201-01 ya salieron 5 de 12.', $respuesta->json('message'));

        $this->assertEquals($movimientos, DB::table('stock_movements')->count(), 'No se mueve nada.');
        $this->assertEquals(25.6, $this->stock($e['leche']));
        $this->assertEquals(7.0, $this->saldo($lote_id, $a->id));
        $this->assertEquals($this->estado_de_orden_id('closed'), (int) $this->orden($orden_id)->production_batch_status_id);
    }
}
