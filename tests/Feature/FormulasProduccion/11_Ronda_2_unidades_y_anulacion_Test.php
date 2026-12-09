<?php

namespace Tests\Feature\FormulasProduccion;

use Illuminate\Support\Facades\DB;

/**
 * Formulas y produccion (a2a, ronda 2) - etiquetas de insumos que se llevan por bulto y anulacion
 * de una orden cuyo producto (sin lotes) ya se vendio.
 *
 * H1: con `articles.medida` distinta de 1 (bolsa de 25 kg) la cantidad de stock esta en BULTOS; las
 * etiquetas tienen que nombrar el bulto y su contenido y mostrar la equivalencia en la unidad base.
 * H2: anular una orden de un producto sin lotes que ya se vendio es 422 y no mueve nada.
 *
 * Sintaxis: PHP 7.4 estricto (nada de PHP 8).
 */
class Ronda_2_unidades_y_anulacion_Test extends FormulasProduccionTestCase
{
    /**
     * Arma una formula de un producto con un solo insumo "Azucar bolsa" (Kilo, medida 25, 10 bolsas,
     * 800 g por tanda, rinde 1).
     *
     * @param array $e  Escenario.
     * @return array  [recipe_id, bolsa].
     */
    protected function formula_con_bolsa($e)
    {
        $bolsa = $this->articulo_con_stock('Azucar bolsa', [$e['a']->id => 10]);
        $bolsa = $this->ajustar_articulo($bolsa, ['unidad_medida_id' => $e['kilo_id'], 'medida' => 25, 'cost' => 30000]);

        $dulce = $this->articulo_con_stock('Dulce de azucar', []);

        $recipe_id = $this->guardar_formula([
            'article_id'            => $dulce->id,
            'yield_amount'          => 1,
            'waste_percentage'      => 0,
            'fixed_cost_percentage' => 0,
            'inputs'                => [['article_id' => $bolsa->id, 'formula_amount' => 800, 'formula_unit' => 'g']],
        ]);

        return [$recipe_id, $bolsa];
    }

    /**
     * H1 (costo de la formula): la linea nombra el bulto y trae la equivalencia en kilos.
     *
     * @group formulas
     * @test
     */
    public function test_costo_de_formula_nombra_el_bulto_y_su_equivalencia()
    {
        $e = $this->escenario_base();

        list($recipe_id, $bolsa) = $this->formula_con_bolsa($e);

        $costo = $this->getJson('api/formulas/'.$recipe_id)->assertStatus(200)->json('cost');

        $linea = $this->fila_de_articulo($costo['lines'], $bolsa->id);

        $this->assertSame('u. de 25 kg', $linea['stock_unit']);
        $this->assertSame('0,80 kg', $linea['stock_equivalent'], '0,032 bolsas son 0,80 kg.');
    }

    /**
     * H1 (vista previa y aviso de redondeo): una orden de 1 unidad usa 0,032 bolsas y se descuenta
     * 0,03; el aviso y la fila hablan de bolsas con su equivalencia en kilos.
     *
     * @group formulas
     * @test
     */
    public function test_vista_previa_y_aviso_con_bulto()
    {
        $e = $this->escenario_base();

        list($recipe_id, $bolsa) = $this->formula_con_bolsa($e);

        $respuesta = $this->postJson('api/production-runs/preview', $this->payload_orden($recipe_id, 1));

        $respuesta->assertStatus(200);

        $fila = $this->fila_de_articulo($respuesta->json('inputs'), $bolsa->id);

        $this->assertSame('u. de 25 kg', $fila['stock_unit']);
        $this->assertSame('0,75 kg', $fila['stock_equivalent'], '0,03 bolsas son 0,75 kg.');

        $this->assertContains(
            'Azucar bolsa: se descuentan 0,03 u. de 25 kg (0,75 kg) en lugar de 0,032 u. de 25 kg (0,80 kg) (el stock se guarda con 2 decimales). Para dosis chicas, cargá el insumo en gramos.',
            $respuesta->json('warnings')
        );
    }

    /**
     * H1 (faltantes): el 422 nombra el bulto y la equivalencia en kilos.
     *
     * @group formulas
     * @test
     */
    public function test_faltante_con_bulto_trae_la_equivalencia()
    {
        $e = $this->escenario_base();

        list($recipe_id, $bolsa) = $this->formula_con_bolsa($e);

        /* 400 unidades x 0,032 = 12,80 bolsas; hay 10: faltan 2,80 bolsas (70 kg). */
        $respuesta = $this->postJson('api/production-runs', $this->payload_orden($recipe_id, 400));

        $respuesta->assertStatus(422);
        $this->assertSame('Faltan insumos: Azucar bolsa 2,80 u. de 25 kg (70,00 kg).', $respuesta->json('message'));
    }

    /**
     * H2: con producto SIN lotes que ya se vendio, anular es 422 y no mueve nada.
     *
     * @group formulas
     * @test
     */
    public function test_no_anula_si_el_producto_sin_lotes_ya_se_vendio()
    {
        $e = $this->escenario_base(false);

        $recipe_id = $this->guardar_formula($this->payload_formula($e));

        $orden_id = $this->confirmar_orden($recipe_id, 12, ['production_date' => '2026-12-01']);

        $this->crear_venta([['article' => $e['producto'], 'amount' => 12, 'price' => 5000]]);

        $this->assertEquals(0.0, $this->stock($e['producto']), 'Precondicion: se vendieron los 12.');

        $movimientos = DB::table('stock_movements')->count();
        $stock_leche = $this->stock($e['leche']);

        $respuesta = $this->postJson('api/production-runs/'.$orden_id.'/cancel');

        $respuesta->assertStatus(422);
        $this->assertSame('No se puede anular: del lote L-20261201-01 ya salieron 12 de 12.', $respuesta->json('message'));

        $this->assertEquals($movimientos, DB::table('stock_movements')->count(), 'No se mueve nada.');
        $this->assertEquals($stock_leche, $this->stock($e['leche']), 'Los insumos no vuelven.');
        $this->assertEquals(0.0, $this->stock($e['producto']), 'El producto no queda en negativo.');
        $this->assertNull($this->orden($orden_id)->canceled_at);
    }
}
