<?php

namespace Tests\Feature\FormulasProduccion;

use App\Models\Article;
use App\Models\Recipe;
use Illuminate\Support\Facades\DB;

/**
 * Formulas y produccion (a2a) - formula con unidades, rendimiento, merma y costo por costo.
 *
 * Cubre CA1 (costo por costo con unidades), CA2 (merma y contenido por bulto), CA3 (conversion
 * imposible) y CA18 (usar el costo en el articulo). Se guarda la formula por el endpoint real y
 * se lee el pivot y el costo de la base / de la respuesta de `GET api/formulas/{id}`.
 *
 * Sintaxis: PHP 7.4 estricto (nada de PHP 8).
 */
class Formula_con_unidades_y_costo_Test extends FormulasProduccionTestCase
{
    /**
     * CA1: Leche 2900 ml, Azucar 800 g, Estabilizante 15 g, rinde 2, costos fijos 10 %. El costo
     * sale del COSTO de los insumos (aunque la leche tenga precio de venta 5000) y el pivot guarda
     * la cantidad de la formula y la derivada para V2.
     *
     * @group formulas
     * @test
     */
    public function test_costo_por_costo_con_unidades()
    {
        $e = $this->escenario_base();

        /* El precio de venta de la leche no puede influir en el costo. */
        DB::table('articles')->where('id', $e['leche']->id)->update(['final_price' => 5000]);

        $recipe_id = $this->guardar_formula($this->payload_formula($e));

        /* Pivot de la ruta por defecto: lo que escribio el usuario y lo que lee V2. */
        $leche = $this->pivot_de_formula($recipe_id, $e['leche']->id);
        $this->assertNotNull($leche, 'La formula crea la ruta por defecto con el insumo Leche.');
        $this->assertEquals(2900.0, (float) $leche->formula_amount);
        $this->assertSame('ml', $leche->formula_unit);
        $this->assertEquals(1.45, (float) $leche->amount, 'amount (V2) = 2,9 l / 2 baldes.');

        $azucar = $this->pivot_de_formula($recipe_id, $e['azucar']->id);
        $this->assertEquals(800.0, (float) $azucar->formula_amount);
        $this->assertSame('g', $azucar->formula_unit);
        $this->assertEquals(0.4, (float) $azucar->amount);

        $estabilizante = $this->pivot_de_formula($recipe_id, $e['estabilizante']->id);
        $this->assertEquals(0.0075, (float) $estabilizante->amount);

        /* Columnas de la receta. */
        $receta = DB::table('recipes')->where('id', $recipe_id)->first();
        $this->assertEquals(2.0, (float) $receta->yield_amount);
        $this->assertEquals(0.0, (float) $receta->waste_percentage);
        $this->assertEquals(10.0, (float) $receta->fixed_cost_percentage);

        /* Costo teorico. */
        $respuesta = $this->getJson('api/formulas/'.$recipe_id);

        $respuesta->assertStatus(200);

        $costo = $respuesta->json('cost');

        $this->assertNotNull($costo, 'GET api/formulas/{id} trae el costo.');

        $linea_leche = $this->fila_de_articulo($costo['lines'], $e['leche']->id);
        $this->assertNotNull($linea_leche);
        $this->assertEquals(2.9, (float) $linea_leche['stock_amount']);
        $this->assertEquals(3335.0, (float) $linea_leche['cost']);

        $linea_azucar = $this->fila_de_articulo($costo['lines'], $e['azucar']->id);
        $this->assertEquals(0.8, (float) $linea_azucar['stock_amount']);
        $this->assertEquals(1200.0, (float) $linea_azucar['cost']);

        $linea_estabilizante = $this->fila_de_articulo($costo['lines'], $e['estabilizante']->id);
        $this->assertEquals(0.015, (float) $linea_estabilizante['stock_amount']);
        $this->assertEquals(300.0, (float) $linea_estabilizante['cost']);

        $this->assertEquals(4835.0, (float) $costo['materials_cost']);
        $this->assertEquals(5318.5, (float) $costo['cost_with_fixed']);
        $this->assertEqualsWithDelta(2659.25, (float) $costo['unit_cost'], 0.001);
    }

    /**
     * El preview de costo con el mismo body que el store calcula igual y no escribe nada.
     *
     * @group formulas
     * @test
     */
    public function test_preview_cost_no_guarda_nada()
    {
        $e = $this->escenario_base();

        $recetas_antes = Recipe::where('user_id', $this->usuario()->id)->count();

        $respuesta = $this->postJson('api/formulas/preview-cost', $this->payload_formula($e));

        $respuesta->assertStatus(200);

        $this->assertEqualsWithDelta(2659.25, (float) $respuesta->json('cost.unit_cost'), 0.001);

        $this->assertEquals($recetas_antes, Recipe::where('user_id', $this->usuario()->id)->count(), 'El preview no crea recetas.');
    }

    /**
     * CA2: con merma 5 % el costo por balde sale de dividir por 1,9; y un insumo que se compra por
     * bolsa de 25 kg (medida 25) con 800 g usa 0,032 bolsas.
     *
     * @group formulas
     * @test
     */
    public function test_merma_y_contenido_por_bulto()
    {
        $e = $this->escenario_base();

        $recipe_id = $this->guardar_formula($this->payload_formula($e, ['waste_percentage' => 5]));

        $costo = $this->getJson('api/formulas/'.$recipe_id)->assertStatus(200)->json('cost');

        $this->assertEqualsWithDelta(2799.21, (float) $costo['unit_cost'], 0.005, 'Con merma 5 % el rendimiento efectivo es 1,9.');

        /* Insumo por bolsa: Kilo con medida 25 (la bolsa trae 25 kg), costo 30.000 la bolsa. */
        $bolsa = $this->articulo_con_stock('Azucar bolsa', [$e['a']->id => 10]);
        $bolsa = $this->ajustar_articulo($bolsa, ['unidad_medida_id' => $e['kilo_id'], 'medida' => 25, 'cost' => 30000]);

        $otro = $this->articulo_con_stock('Dulce de azucar', []);

        $payload = [
            'article_id'            => $otro->id,
            'yield_amount'          => 1,
            'waste_percentage'      => 0,
            'fixed_cost_percentage' => 0,
            'inputs'                => [['article_id' => $bolsa->id, 'formula_amount' => 800, 'formula_unit' => 'g']],
        ];

        $recipe_bolsa_id = $this->guardar_formula($payload);

        $costo_bolsa = $this->getJson('api/formulas/'.$recipe_bolsa_id)->assertStatus(200)->json('cost');

        $linea = $this->fila_de_articulo($costo_bolsa['lines'], $bolsa->id);

        $this->assertEquals(0.032, (float) $linea['stock_amount'], '800 g / 25 kg por bolsa = 0,032 bolsas.');
        $this->assertEquals(960.0, (float) $linea['cost']);
    }

    /**
     * CA3: unidades que no se pueden convertir devuelven 422 con el texto del PLAN y no guardan
     * nada.
     *
     * @group formulas
     * @test
     */
    public function test_conversion_imposible_422()
    {
        $e = $this->escenario_base();

        /* Gramos contra un insumo en litros. */
        $payload = $this->payload_formula($e, ['inputs' => [
            ['article_id' => $e['leche']->id, 'formula_amount' => 500, 'formula_unit' => 'g'],
        ]]);

        $respuesta = $this->postJson('api/formulas', $payload);

        $respuesta->assertStatus(422);
        $this->assertSame(
            'La unidad de la fórmula (g) no se puede convertir a la del insumo Leche (Litro).',
            $respuesta->json('message')
        );

        /* Insumo con unidad Rollo (sin magnitud) y 'g'. */
        $rollo_id = $this->unidad('Rollo', null, null);

        $cinta = $this->articulo_con_stock('Cinta', [$e['a']->id => 10]);
        $this->ajustar_articulo($cinta, ['unidad_medida_id' => $rollo_id]);

        $payload_cinta = $this->payload_formula($e, ['inputs' => [
            ['article_id' => $cinta->id, 'formula_amount' => 5, 'formula_unit' => 'g'],
        ]]);

        $respuesta_cinta = $this->postJson('api/formulas', $payload_cinta);

        $respuesta_cinta->assertStatus(422);
        $this->assertSame(
            'El insumo Cinta tiene la unidad Rollo, que no es de peso, volumen ni longitud: usá "igual que el insumo".',
            $respuesta_cinta->json('message')
        );

        $this->assertEquals(0, Recipe::where('article_id', $e['producto']->id)->count(), 'Nada guardado.');
    }

    /**
     * CA18: "Usar como costo del articulo" copia el costo por unidad al costo del producto y
     * recalcula el precio final.
     *
     * @group formulas
     * @test
     */
    public function test_usar_costo_en_el_articulo()
    {
        $e = $this->escenario_base();

        $recipe_id = $this->guardar_formula($this->payload_formula($e));

        $precio_antes = (float) Article::find($e['producto']->id)->final_price;

        $this->postJson('api/formulas/'.$recipe_id.'/use-cost')->assertStatus(200);

        $producto = Article::find($e['producto']->id);

        $this->assertEqualsWithDelta(2659.25, (float) $producto->cost, 0.001);
        $this->assertGreaterThan($precio_antes, (float) $producto->final_price, 'El precio final se recalcula con el costo nuevo.');
        $this->assertGreaterThan(2659.25, (float) $producto->final_price, 'Con ganancia positiva el precio queda arriba del costo.');
    }
}
