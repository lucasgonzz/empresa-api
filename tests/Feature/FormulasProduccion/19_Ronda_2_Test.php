<?php

namespace Tests\Feature\FormulasProduccion;

use App\Http\Controllers\Helpers\formulas\ProductionRunSheetHelper;
use App\Http\Controllers\Pdf\ProductionRunPdf;
use App\Jobs\ProcessSetFinalPrices;
use App\Models\Provider;
use App\Models\ProductionBatch;
use Illuminate\Support\Facades\DB;

/**
 * Produccion desde pedidos (a2b) - ronda 2 de la revision.
 *
 * Cubre: el dolar (del usuario y del proveedor) recalcula el costo de los productos con costo
 * automatico; el diamante de subrecetas no depende del orden de los ids; el parte del dia no reparte
 * dos veces el mismo lote y muestra el faltante; el PDF no corta nombres ni lotes, usa la unidad real
 * y avisa cuando no hay ordenes.
 *
 * Sintaxis: PHP 7.4 estricto (nada de PHP 8).
 */
class Ronda_2_Test extends ProduccionDesdePedidosTestCase
{
    /**
     * Arma el escenario base con la Azucar cotizada en dolares (1,5 USD, dolar 1.000 = 1.500 pesos) y
     * la formula del Balde con costo automatico: cuesta 2.659,25.
     *
     * @return array  Escenario de `escenario_base`.
     */
    protected function escenario_en_dolares()
    {
        $e = $this->escenario_base();

        DB::table('users')->where('id', $this->usuario()->id)->update(['cotizar_precios_en_dolares' => 1, 'dollar' => 1000]);

        DB::table('articles')->where('id', $e['azucar']->id)->update(['cost' => 1.5, 'costo_real' => 1.5, 'cost_in_dollars' => 1]);

        $this->guardar_formula_con_costo_automatico($e);

        $this->assertEqualsWithDelta(2659.25, $this->costo_de($e['producto']), 0.005, 'Precondicion: el Balde cuesta 2.659,25 con el dolar a 1.000.');

        return $e;
    }

    /**
     * Corre una corrida de recalculo de precios por cambio de dolar, como la que despachan el usuario,
     * la cotizacion y el proveedor (la cola de los tests es inline).
     *
     * @param int|null $provider_id  null = dolar del usuario.
     * @param string $provider_name
     * @return void
     */
    protected function correr_recalculo_por_dolar($provider_id = null, $provider_name = '')
    {
        $job = is_null($provider_id)
            ? new ProcessSetFinalPrices($this->usuario()->id, null, null, true, 'dolar')
            : new ProcessSetFinalPrices($this->usuario()->id, 'provider_id', $provider_id, true, 'proveedor', $provider_name);

        $job->handle();
    }

    /**
     * Ronda 2 (A1): sube el dolar del usuario y el producto de la formula se recalcula solo.
     *
     * @group formulas
     * @test
     */
    public function test_dolar_del_usuario_recalcula_el_producto()
    {
        $e = $this->escenario_en_dolares();

        DB::table('users')->where('id', $this->usuario()->id)->update(['dollar' => 1100]);

        $this->correr_recalculo_por_dolar();

        /* Azucar: 1,5 x 1.100 = 1.650 por kilo -> 4.955 de materiales x 1,10 / 2 = 2.725,25. */
        $this->assertEqualsWithDelta(2725.25, $this->costo_de($e['producto']), 0.005, 'El Balde sigue al dolar.');
    }

    /**
     * Ronda 2 (nota del revisor): el dolar que cambia junto con otro parametro del usuario sale con el
     * origen `configuracion_usuario` y tambien recalcula el producto.
     *
     * @group formulas
     * @test
     */
    public function test_dolar_junto_con_otro_parametro_recalcula_el_producto()
    {
        $e = $this->escenario_en_dolares();

        DB::table('users')->where('id', $this->usuario()->id)->update(['dollar' => 1100]);

        $job = new ProcessSetFinalPrices($this->usuario()->id, null, null, false, 'configuracion_usuario');

        $job->handle();

        $this->assertEqualsWithDelta(2725.25, $this->costo_de($e['producto']), 0.005, 'El Balde sigue al dolar aunque la corrida sea de configuracion.');
    }

    /**
     * Ronda 2 (A1): el dolar del proveedor del insumo manda sobre el del usuario.
     *
     * @group formulas
     * @test
     */
    public function test_dolar_del_proveedor_recalcula_el_producto()
    {
        $e = $this->escenario_en_dolares();

        $proveedor_id = (int) DB::table('articles')->where('id', $e['azucar']->id)->value('provider_id');

        $this->assertGreaterThan(0, $proveedor_id, 'Precondicion: el Azucar tiene proveedor.');

        DB::table('providers')->where('id', $proveedor_id)->update(['dolar' => 1200]);

        $proveedor = Provider::find($proveedor_id);

        $this->correr_recalculo_por_dolar($proveedor_id, (string) $proveedor->name);

        /* Azucar: 1,5 x 1.200 = 1.800 por kilo -> 5.075 de materiales x 1,10 / 2 = 2.791,25. */
        $this->assertEqualsWithDelta(2791.25, $this->costo_de($e['producto']), 0.005, 'El Balde sigue al dolar del proveedor.');
    }

    /**
     * Ronda 2 (C1): diamante con la formula del Pote (usa Base y Azucar) creada ANTES que la de la
     * Base: el resultado no depende del orden de los ids.
     *
     * @group formulas
     * @test
     */
    public function test_diamante_en_orden_inverso()
    {
        $e = $this->escenario_base();

        $this->ajustar_articulo($e['azucar'], ['cost' => 1350]);

        $base = $this->articulo_con_stock('Base diamante', []);
        $base = $this->ajustar_articulo($base, ['unidad_medida_id' => $e['kilo_id'], 'cost' => 2500]);

        $pote = $this->articulo_con_stock('Pote diamante', []);
        $pote = $this->ajustar_articulo($pote, ['unidad_medida_id' => $e['unidad_id']]);

        /* Primero el Pote (receta de id menor): 500 g de Base + 100 g de Azucar. */
        $this->guardar_formula_con_costo_automatico($e, [
            'article_id'            => $pote->id,
            'yield_amount'          => 1,
            'fixed_cost_percentage' => 0,
            'inputs'                => [
                ['article_id' => $base->id, 'formula_amount' => 500, 'formula_unit' => 'g'],
                ['article_id' => $e['azucar']->id, 'formula_amount' => 100, 'formula_unit' => 'g'],
            ],
        ]);

        /* Despues la Base: Leche 1.000 ml + Azucar 1.000 g = 2.500. */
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

        $this->cambiar_costo_por_ficha($e['azucar'], 1500)->assertStatus(200);

        $this->assertEqualsWithDelta(2650.0, $this->costo_de($base), 0.005, 'La Base sube a 2.650.');
        $this->assertEqualsWithDelta(1475.0, $this->costo_de($pote), 0.005, 'El Pote (500 g de Base + 100 g de Azucar) queda en 1.475, no en 1.400.');
    }

    /**
     * Ronda 2 (A2): el parte del dia reparte los lotes una sola vez y muestra el faltante en la orden
     * que no alcanza (Balde 16 y Pote 25 del 02/01; L1 3 l y L2 40 l).
     *
     * @group formulas
     * @test
     */
    public function test_parte_del_dia_no_reparte_dos_veces_el_mismo_lote()
    {
        $e = $this->escenario_pedidos();

        list($orden_1, $orden_2) = $this->planificar_v1_v2($e);

        $partes = ProductionRunSheetHelper::sheets_of_day(ProductionBatch::find($orden_1));

        $this->assertCount(2, $partes);

        $leche_balde = $this->fila_de_articulo($partes[0]['inputs'], $e['leche']->id);
        $leche_pote = $this->fila_de_articulo($partes[1]['inputs'], $e['leche']->id);

        $this->assertEquals([['L1', 3.0, '10/01/2027'], ['L2', 20.2, '20/01/2027']], $this->lotes_de($leche_balde), 'El Balde toma L1 y 20,20 de L2.');

        $codigos_del_pote = [];

        foreach ($leche_pote['lots'] as $lote) {
            $codigos_del_pote[] = $lote['code'];
        }

        $this->assertNotContains('L1', $codigos_del_pote, 'L1 ya lo propuso el Balde: el Pote no lo repite.');

        $pedido_de_l2 = 0.0;

        foreach ([$leche_balde, $leche_pote] as $fila) {
            foreach ($fila['lots'] as $lote) {
                if ($lote['code'] === 'L2') {
                    $pedido_de_l2 += $lote['amount'];
                }
            }
        }

        $this->assertLessThanOrEqual(40.0, round($pedido_de_l2, 2), 'Entre las dos ordenes no se piden mas de los 40 l de L2.');
        $this->assertEquals([['L2', 19.8, '20/01/2027']], $this->lotes_de($leche_pote), 'Al Pote le quedan 19,80 l de L2.');
        $this->assertEquals(5.2, (float) $leche_pote['shortage'], 'Faltan 5,20 l para el Pote.');
        $this->assertEquals(0.0, (float) $leche_balde['shortage']);
    }

    /**
     * Lotes de una fila de insumo como [[code, amount, expiration_date]].
     *
     * @param array $fila
     * @return array
     */
    protected function lotes_de($fila)
    {
        $lotes = [];

        foreach ($fila['lots'] as $lote) {
            $lotes[] = [$lote['code'], (float) $lote['amount'], $lote['expiration_date']];
        }

        return $lotes;
    }

    /**
     * Parte armado a mano con codigos de lote del sistema, un nombre largo y el producto en kg.
     *
     * @return array
     */
    protected function parte_largo()
    {
        return [
            'status'          => 'Planificada',
            'run_number'      => 7,
            'production_date' => '02/01/2027',
            'article_name'    => 'Dulce de leche',
            'amount'          => 12.5,
            'amount_unit'     => 'kg',
            'lot_code'        => 'L-20270102-01 (propuesto)',
            'expiration_date' => '01/07/2027',
            'sales'           => [],
            'inputs'          => [[
                'article_id'     => 1,
                'article_name'   => 'Crema de leche pasteurizada entera de alto contenido graso',
                'formula_amount' => 23200.0,
                'formula_unit'   => 'ml',
                'stock_amount'   => 23.2,
                'stock_unit'     => 'l',
                'lots'           => [
                    ['code' => 'L-20270102-0001', 'amount' => 3.0, 'expiration_date' => '10/01/2027'],
                    ['code' => 'L-20270102-0002', 'amount' => 20.2, 'expiration_date' => '20/01/2027'],
                ],
                'shortage'       => 0.0,
            ]],
        ];
    }

    /**
     * Ronda 2 (A3): el PDF trae completos el nombre del insumo y los dos lotes, y la unidad del producto.
     *
     * @group formulas
     * @test
     */
    public function test_pdf_no_corta_nombres_ni_lotes_y_usa_la_unidad_real()
    {
        $pdf = (new ProductionRunPdf([$this->parte_largo()], 'Comercio de prueba'))->render(false);

        $this->assertStringStartsWith('%PDF', $pdf);

        foreach (['L-20270102-0001', 'L-20270102-0002', '10/01/2027', '20/01/2027'] as $texto) {
            $this->assertStringContainsString($texto, $pdf, 'El PDF trae completo: '.$texto);
        }

        foreach (explode(' ', 'Crema de leche pasteurizada entera de alto contenido graso') as $palabra) {
            $this->assertStringContainsString($palabra, $pdf, 'El nombre del insumo no se corta: '.$palabra);
        }

        $this->assertStringContainsString('12,5 kg', $pdf, 'La cantidad del producto lleva su unidad real.');
        $this->assertStringNotContainsString('12,5 u.', $pdf);
    }

    /**
     * Ronda 2 (A3): el parte de un producto real trae su unidad en los datos.
     *
     * @group formulas
     * @test
     */
    public function test_el_parte_trae_la_unidad_del_producto()
    {
        $e = $this->escenario_pedidos();

        list($orden_1, $orden_2) = $this->planificar_v1_v2($e);

        $parte = ProductionRunSheetHelper::sheet(ProductionBatch::find($orden_1));

        $this->assertArrayHasKey('amount_unit', $parte);
        $this->assertNotSame('', $parte['amount_unit'], 'El Balde se mide en una unidad.');
    }

    /**
     * Ronda 2 (A3): sin ordenes vigentes el PDF lo dice (no una hoja en blanco).
     *
     * @group formulas
     * @test
     */
    public function test_pdf_sin_ordenes_lo_dice()
    {
        $pdf = (new ProductionRunPdf([], 'Comercio de prueba'))->render(false);

        $this->assertStringStartsWith('%PDF', $pdf);
        /* Se buscan los tramos sin tildes: la codificacion de la letra acentuada en el PDF es un detalle de fpdf. */
        $this->assertStringContainsString('No hay ', $pdf);
        $this->assertStringContainsString('rdenes planificadas para ese d', $pdf);
    }
}
