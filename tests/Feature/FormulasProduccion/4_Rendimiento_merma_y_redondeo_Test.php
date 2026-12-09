<?php

namespace Tests\Feature\FormulasProduccion;

use App\Models\Article;
use Illuminate\Support\Facades\DB;

/**
 * Formulas y produccion (a2a) - rendimiento con merma y redondeo a 2 decimales del stock.
 *
 * Cubre CA8 (19 baldes con merma 5 %) y CA9 (dosis chicas: aviso cuando el redondeo cambia la
 * dosis mas de 1 %, error bloqueante cuando redondea a cero).
 *
 * Sintaxis: PHP 7.4 estricto (nada de PHP 8).
 */
class Rendimiento_merma_y_redondeo_Test extends FormulasProduccionTestCase
{
    /**
     * CA8: con merma 5 % una tanda rinde 1,9; 19 baldes son 10 tandas.
     *
     * @group formulas
     * @test
     */
    public function test_merma_19_baldes()
    {
        $e = $this->escenario_base();
        $a = $e['a'];

        $recipe_id = $this->guardar_formula($this->payload_formula($e, ['waste_percentage' => 5]));

        $orden_id = $this->confirmar_orden($recipe_id, 19, ['production_date' => '2026-12-01']);

        $this->assertEquals(0.0, $this->saldo($e['lotes']['L1'], $a->id));
        $this->assertEquals(14.0, $this->saldo($e['lotes']['L2'], $a->id), 'Leche 29 l: L1 3 + L2 26.');
        $this->assertEquals(14.0, $this->stock($e['leche']));
        $this->assertEquals(42.0, $this->stock($e['azucar']), 'Azucar 8 kg.');
        $this->assertEquals(4.85, $this->stock($e['estabilizante']), 'Estabilizante 0,15 kg.');

        $orden = $this->orden($orden_id);
        $this->assertEquals(53020.0, (float) $orden->total_cost);
        $this->assertEqualsWithDelta(2790.53, (float) $orden->unit_cost, 0.005);

        $this->assert_invariante_en_principal($e['leche']);
    }

    /**
     * CA9 (aviso): 1 balde = media tanda. El Estabilizante (0,0075 exacto) se descuenta 0,01 y la
     * vista previa avisa; la Leche (1,45) no avisa.
     *
     * @group formulas
     * @test
     */
    public function test_redondeo_con_aviso()
    {
        $e = $this->escenario_base();

        $recipe_id = $this->guardar_formula($this->payload_formula($e));

        $respuesta = $this->postJson('api/production-runs/preview', $this->payload_orden($recipe_id, 1));

        $respuesta->assertStatus(200);

        $estabilizante = $this->fila_de_articulo($respuesta->json('inputs'), $e['estabilizante']->id);
        $this->assertEquals(0.01, (float) $estabilizante['amount'], 'Se descuenta 0,01 kg.');
        $this->assertEqualsWithDelta(0.0075, (float) $estabilizante['exact_amount'], 0.0000001);

        $leche = $this->fila_de_articulo($respuesta->json('inputs'), $e['leche']->id);
        $this->assertEquals(1.45, (float) $leche['amount']);

        $avisos = $respuesta->json('warnings');

        $this->assertContains(
            'Estabilizante: se descuentan 0,01 kg en lugar de 0,0075 kg (el stock se guarda con 2 decimales). Para dosis chicas, cargá el insumo en gramos.',
            $avisos
        );

        foreach ($avisos as $aviso) {
            $this->assertStringNotContainsString('Leche', $aviso, 'La leche no redondea: sin aviso.');
        }

        $this->assertCount(0, $respuesta->json('errors'), 'Un aviso no es un error.');
    }

    /**
     * CA9 (bloqueo): un colorante de 4 g por tanda (cargado en kilos) en un balde son 0,002 kg, que
     * redondea a cero: la vista previa trae el error y confirmar devuelve 422 sin mover nada.
     *
     * @group formulas
     * @test
     */
    public function test_dosis_que_redondea_a_cero_422()
    {
        $e = $this->escenario_base();

        $colorante = $this->articulo_con_stock('Colorante', [$e['a']->id => 5]);
        $colorante = $this->ajustar_articulo($colorante, ['unidad_medida_id' => $e['kilo_id'], 'cost' => 100]);

        $insumos = $this->insumos_base($e);
        $insumos[] = ['article_id' => $colorante->id, 'formula_amount' => 4, 'formula_unit' => 'g'];

        $recipe_id = $this->guardar_formula($this->payload_formula($e, ['inputs' => $insumos]));

        $mensaje = 'Colorante: la cantidad a descontar (0,002 kg) es menor que 0,01 kg. Cargá el insumo en gramos para poder descontarlo.';

        $preview = $this->postJson('api/production-runs/preview', $this->payload_orden($recipe_id, 1));

        $preview->assertStatus(200);
        $this->assertContains($mensaje, $preview->json('errors'));

        $stock_leche = $this->stock($e['leche']);
        $movimientos = DB::table('stock_movements')->count();

        $respuesta = $this->postJson('api/production-runs', $this->payload_orden($recipe_id, 1));

        $respuesta->assertStatus(422);
        $this->assertSame($mensaje, $respuesta->json('message'));

        $this->assertEquals($stock_leche, $this->stock($e['leche']), 'Nada se mueve.');
        $this->assertEquals($movimientos, DB::table('stock_movements')->count(), 'Ni un movimiento.');
        $this->assertEquals(5.0, (float) Article::find($colorante->id)->stock);
    }
}
