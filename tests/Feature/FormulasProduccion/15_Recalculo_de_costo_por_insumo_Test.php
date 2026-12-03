<?php

namespace Tests\Feature\FormulasProduccion;

use App\Http\Controllers\Helpers\ArticleHelper;
use App\Models\Article;
use App\Services\HistorialPreciosService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Produccion desde pedidos (a2b) - recalculo automatico del costo del producto cuando cambia el
 * costo de un insumo (gateado por `formulas_produccion` y por la opcion de cada formula).
 *
 * Cubre CA14 (ficha del insumo) y CA15 (compra recibida, importacion/motor en lote por SQL,
 * subrecetas y ciclo).
 *
 * Costos de referencia (Balde, rinde 2, fijos 10 %): con Azucar a 1.500 el costo de la formula es
 * 2.659,25; con Azucar a 1.350 es 2.593,25.
 *
 * Sintaxis: PHP 7.4 estricto (nada de PHP 8).
 */
class Recalculo_de_costo_por_insumo_Test extends ProduccionDesdePedidosTestCase
{
    /** Este archivo no usa pedidos: no hace falta la extension de remitos. */
    protected $con_remitos = false;

    /**
     * CA14: con la opcion prendida, guardar la formula aplica el costo en el acto y apaga la marca
     * vieja de la receta V1; un cambio del costo del insumo por la ficha recalcula el producto, su
     * precio final y deja un evento 'formula' en el historial.
     *
     * @group formulas
     * @test
     */
    public function test_ficha_recalcula_el_producto()
    {
        $e = $this->escenario_base();

        $this->ajustar_articulo($e['azucar'], ['cost' => 1350]);

        $recipe_id = $this->guardar_formula_con_costo_automatico($e);

        /* En el acto: el producto toma el costo de la formula y la receta V1 no lo pisa con final_price. */
        $this->assertEqualsWithDelta(2593.25, $this->costo_de($e['producto']), 0.005, 'Al guardar con la opcion prendida el producto toma el costo de la formula.');
        $this->assertEquals(0, (int) DB::table('recipes')->where('id', $recipe_id)->value('article_cost_from_recipe'));
        $this->assertEquals(1, (int) DB::table('recipes')->where('id', $recipe_id)->value('cost_follows_formula'));

        $precio_con_azucar_barata = (float) DB::table('articles')->where('id', $e['producto']->id)->value('final_price');

        /* El insumo sube de 1.350 a 1.500 por la ficha. */
        $this->cambiar_costo_por_ficha($e['azucar'], 1500)->assertStatus(200);

        $this->assertEquals(1500.0, $this->costo_de($e['azucar']), 'Precondicion: la ficha guardo el costo nuevo.');
        $this->assertEqualsWithDelta(2659.25, $this->costo_de($e['producto']), 0.005, 'El producto se recalcula solo.');

        /* El precio final lo recalculo `setFinalPrice` con el costo nuevo: recalcularlo otra vez no lo mueve. */
        $precio_nuevo = (float) DB::table('articles')->where('id', $e['producto']->id)->value('final_price');

        $this->assertGreaterThan($precio_con_azucar_barata, $precio_nuevo, 'El precio final sube con el costo.');

        ArticleHelper::setFinalPrice(Article::find($e['producto']->id), $this->usuario()->id);

        $this->assertEquals($precio_nuevo, (float) DB::table('articles')->where('id', $e['producto']->id)->value('final_price'), 'El precio final ya estaba calculado con el costo nuevo.');

        /* Historial: un evento 'formula' del Balde con el costo nuevo. */
        $con_costo_nuevo = [];

        foreach ($this->eventos_de_formula($e['producto']) as $evento) {
            if (abs((float) $evento->cost - 2659.25) < 0.005) {
                $con_costo_nuevo[] = $evento;
            }
        }

        $this->assertCount(1, $con_costo_nuevo, 'Una fila de price_changes del Balde con origen formula y costo 2.659,25.');
    }

    /**
     * CA14 (opcion apagada): el mismo cambio del insumo no mueve al producto.
     *
     * @group formulas
     * @test
     */
    public function test_opcion_apagada_no_recalcula()
    {
        $this->assertTrue(Schema::hasColumn('recipes', 'cost_follows_formula'), 'Falta la columna recipes.cost_follows_formula.');

        $e = $this->escenario_base();

        $this->ajustar_articulo($e['azucar'], ['cost' => 1350]);

        $recipe_id = $this->guardar_formula($this->payload_formula($e, ['cost_follows_formula' => 0]));

        $this->assertEquals(0, (int) DB::table('recipes')->where('id', $recipe_id)->value('cost_follows_formula'), 'Precondicion: la opcion quedo apagada (hace falta que la columna exista).');

        /* "Usar como costo": el producto toma 2.593,25 a mano. */
        $this->postJson('api/formulas/'.$recipe_id.'/use-cost')->assertStatus(200);

        $this->assertEqualsWithDelta(2593.25, $this->costo_de($e['producto']), 0.005);

        $this->cambiar_costo_por_ficha($e['azucar'], 1500)->assertStatus(200);

        $this->assertEquals(1500.0, $this->costo_de($e['azucar']));
        $this->assertEqualsWithDelta(2593.25, $this->costo_de($e['producto']), 0.005, 'Con la opcion apagada el producto no se entera.');
        $this->assertCount(0, $this->eventos_de_formula($e['producto']), 'Ningun evento formula.');
    }

    /**
     * CA15 (a): una compra recibida que sube el costo del insumo recalcula el producto.
     *
     * @group formulas
     * @test
     */
    public function test_compra_recibida()
    {
        $e = $this->escenario_base();

        $this->ajustar_articulo($e['azucar'], ['cost' => 1350]);

        $this->guardar_formula_con_costo_automatico($e);

        $this->assertEqualsWithDelta(2593.25, $this->costo_de($e['producto']), 0.005, 'Precondicion: el producto parte de 2.593,25.');

        $this->comprar_con_costo($e['azucar'], $e['a'], 5, 1500);

        $this->assertEquals(1500.0, $this->costo_de($e['azucar']), 'Precondicion: la compra subio el costo del Azucar a 1.500.');
        $this->assertEqualsWithDelta(2659.25, $this->costo_de($e['producto']), 0.005, 'La compra recalcula el costo del producto.');
    }

    /**
     * CA15 (b): el camino de la importacion de Excel y del motor en lote (un UPDATE por SQL dentro
     * del scope del historial de precios) tambien recalcula.
     *
     * @group formulas
     * @test
     */
    public function test_scope_con_sql_en_lote()
    {
        $e = $this->escenario_base();

        $this->ajustar_articulo($e['azucar'], ['cost' => 1350]);

        $this->guardar_formula_con_costo_automatico($e);

        $this->assertEqualsWithDelta(2593.25, $this->costo_de($e['producto']), 0.005, 'Precondicion: el producto parte de 2.593,25.');

        $azucar_id = $e['azucar']->id;

        HistorialPreciosService::ejecutar([$azucar_id], null, 'importacion', function () use ($azucar_id) {
            DB::statement('UPDATE articles SET cost = 1500, costo_real = 1500 WHERE id = ?', [$azucar_id]);
        });

        $this->assertEquals(1500.0, $this->costo_de($e['azucar']), 'Precondicion: el UPDATE por SQL se hizo.');
        $this->assertEqualsWithDelta(2659.25, $this->costo_de($e['producto']), 0.005, 'El scope exterior propaga al cerrar.');

        $this->assertCount(1, $this->eventos_de_formula($e['producto']), 'El producto deja un evento formula con el costo nuevo.');
    }

    /**
     * CA15 (c) y (d): una formula que usa como insumo el producto de otra (subreceta) se recalcula
     * en la misma operacion; un ciclo A <-> B termina y recalcula cada producto una sola vez.
     *
     * @group formulas
     * @test
     */
    public function test_subrecetas_y_ciclo()
    {
        $e = $this->escenario_base();
        $a = $e['a'];

        $this->ajustar_articulo($e['azucar'], ['cost' => 1350]);

        /* (c) Base (kilo): Leche 1000 ml + Azucar 1000 g, rinde 1, fijos 0 -> 2.500 con Azucar a 1.350. */
        $base = $this->articulo_con_stock('Base helado', []);
        $base = $this->ajustar_articulo($base, ['unidad_medida_id' => $e['kilo_id']]);

        $this->guardar_formula_con_costo_automatico($e, [
            'article_id'            => $base->id,
            'yield_amount'          => 1,
            'fixed_cost_percentage' => 0,
            'inputs'                => [
                ['article_id' => $e['leche']->id, 'formula_amount' => 1000, 'formula_unit' => 'ml'],
                ['article_id' => $e['azucar']->id, 'formula_amount' => 1000, 'formula_unit' => 'g'],
            ],
        ]);

        $this->assertEqualsWithDelta(2500.0, $this->costo_de($base), 0.005, 'Precondicion: la Base cuesta 2.500.');

        /* Pote con base: 500 g de Base, rinde 1, fijos 0 -> 1.250. */
        $pote = $this->articulo_con_stock('Pote con base', []);
        $pote = $this->ajustar_articulo($pote, ['unidad_medida_id' => $e['unidad_id']]);

        $this->guardar_formula_con_costo_automatico($e, [
            'article_id'            => $pote->id,
            'yield_amount'          => 1,
            'fixed_cost_percentage' => 0,
            'inputs'                => [
                ['article_id' => $base->id, 'formula_amount' => 500, 'formula_unit' => 'g'],
            ],
        ]);

        $this->assertEqualsWithDelta(1250.0, $this->costo_de($pote), 0.005, 'Precondicion: el Pote con base cuesta 1.250.');

        /* El Azucar sube a 1.500: la Base pasa a 2.650 y el Pote con base a 1.325, en la misma operacion. */
        $this->cambiar_costo_por_ficha($e['azucar'], 1500)->assertStatus(200);

        $this->assertEqualsWithDelta(2650.0, $this->costo_de($base), 0.005, 'La Base se recalcula.');
        $this->assertEqualsWithDelta(1325.0, $this->costo_de($pote), 0.005, 'La subreceta propaga al Pote con base.');

        /* (d) Ciclo: Alfa usa Azucar y Beta; Beta usa Leche y Alfa. */
        $alfa = $this->articulo_con_stock('Alfa ciclo', []);
        $alfa = $this->ajustar_articulo($alfa, ['unidad_medida_id' => $e['kilo_id']]);

        $beta = $this->articulo_con_stock('Beta ciclo', []);
        $beta = $this->ajustar_articulo($beta, ['unidad_medida_id' => $e['kilo_id']]);

        $this->guardar_formula_con_costo_automatico($e, [
            'article_id'            => $alfa->id,
            'yield_amount'          => 1,
            'fixed_cost_percentage' => 0,
            'inputs'                => [
                ['article_id' => $e['azucar']->id, 'formula_amount' => 1000, 'formula_unit' => 'g'],
                ['article_id' => $beta->id, 'formula_amount' => 100, 'formula_unit' => 'g'],
            ],
        ]);

        $this->guardar_formula_con_costo_automatico($e, [
            'article_id'            => $beta->id,
            'yield_amount'          => 1,
            'fixed_cost_percentage' => 0,
            'inputs'                => [
                ['article_id' => $e['leche']->id, 'formula_amount' => 1000, 'formula_unit' => 'ml'],
                ['article_id' => $alfa->id, 'formula_amount' => 100, 'formula_unit' => 'g'],
            ],
        ]);

        $antes_alfa = count($this->eventos_de_formula($alfa));
        $antes_beta = count($this->eventos_de_formula($beta));

        /* Un cambio de costo del Azucar con el ciclo armado: termina bien y recalcula cada uno una vez. */
        $this->cambiar_costo_por_ficha(Article::find($e['azucar']->id), 1600)->assertStatus(200);

        $this->assertEquals(1600.0, $this->costo_de($e['azucar']), 'Precondicion: la ficha guardo el costo.');

        $this->assertSame(1, count($this->eventos_de_formula($alfa)) - $antes_alfa, 'Alfa se recalcula una sola vez en la cadena.');
        $this->assertLessThanOrEqual(1, count($this->eventos_de_formula($beta)) - $antes_beta, 'Beta se recalcula como maximo una vez en la cadena.');
    }
}
