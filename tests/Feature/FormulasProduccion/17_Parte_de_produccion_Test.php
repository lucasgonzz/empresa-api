<?php

namespace Tests\Feature\FormulasProduccion;

use App\Http\Controllers\Helpers\formulas\ProductionRunSheetHelper;
use App\Models\ProductionBatch;
use Illuminate\Support\Facades\Route;

/**
 * Produccion desde pedidos (a2b) - parte de produccion imprimible.
 *
 * Cubre CA12 (los datos del parte: planificado y producido), el parte del dia y CA13 (el PDF
 * responde para el dueño y esta protegido).
 *
 * Sintaxis: PHP 7.4 estricto (nada de PHP 8).
 */
class Parte_de_produccion_Test extends ProduccionDesdePedidosTestCase
{
    /**
     * Datos del parte de una orden, leidos del helper.
     *
     * @param int $orden_id
     * @return array
     */
    protected function parte_de($orden_id)
    {
        $this->assertTrue(class_exists(ProductionRunSheetHelper::class), 'Falta la clase '.ProductionRunSheetHelper::class.'.');

        return ProductionRunSheetHelper::sheet(ProductionBatch::find($orden_id));
    }

    /**
     * Lotes de una fila de insumo como [[code, amount, expiration_date]].
     *
     * @param array $fila
     * @return array
     */
    protected function lotes_del_parte($fila)
    {
        $lotes = [];

        foreach ($fila['lots'] as $lote) {
            $lotes[] = [$lote['code'], (float) $lote['amount'], $lote['expiration_date']];
        }

        return $lotes;
    }

    /**
     * CA12: el parte de la orden 1 planificada (con el lote propuesto y los lotes FEFO a sacar) y,
     * despues de producir, el mismo parte como Producido con los lotes reales.
     *
     * @group formulas
     * @test
     */
    public function test_datos_del_parte_planificado_y_producido()
    {
        $e = $this->escenario_pedidos();

        list($orden_1, $orden_2) = $this->planificar_v1_v2($e);

        $parte = $this->parte_de($orden_1);

        $this->assertSame('Planificada', $parte['status']);
        $this->assertEquals(1, (int) $parte['run_number']);
        $this->assertSame('02/01/2027', $parte['production_date']);
        $this->assertSame('Balde helado DDL', $parte['article_name']);
        $this->assertEquals(16.0, (float) $parte['amount']);
        $this->assertSame('L-20270102-01 (propuesto)', $parte['lot_code']);
        $this->assertSame('01/07/2027', $parte['expiration_date']);

        /* Leche: 8 tandas x 2.900 ml = 23.200 ml = 23,20 l, FEFO: L1 3 y L2 20,20. */
        $leche = $this->fila_de_articulo($parte['inputs'], $e['leche']->id);

        $this->assertNotNull($leche, 'La leche esta en el parte.');
        $this->assertEquals(23200.0, (float) $leche['formula_amount']);
        $this->assertSame('ml', $leche['formula_unit']);
        $this->assertEquals(23.2, (float) $leche['stock_amount']);
        $this->assertSame('l', $leche['stock_unit']);
        $this->assertEquals([['L1', 3.0, '10/01/2027'], ['L2', 20.2, '20/01/2027']], $this->lotes_del_parte($leche));

        /* Azucar y estabilizante: sin lotes (no los usan). */
        $azucar = $this->fila_de_articulo($parte['inputs'], $e['azucar']->id);

        $this->assertEquals(6400.0, (float) $azucar['formula_amount']);
        $this->assertSame('g', $azucar['formula_unit']);
        $this->assertEquals(6.4, (float) $azucar['stock_amount']);
        $this->assertSame('kg', $azucar['stock_unit']);
        $this->assertSame([], $azucar['lots']);

        $estabilizante = $this->fila_de_articulo($parte['inputs'], $e['estabilizante']->id);

        $this->assertEquals(120.0, (float) $estabilizante['formula_amount']);
        $this->assertEquals(0.12, (float) $estabilizante['stock_amount']);

        /* Los pedidos que cubre. */
        $pedidos = [];

        foreach ($parte['sales'] as $venta) {
            $pedidos[(int) $venta['sale_id']] = [$venta['client_name'], (float) $venta['amount']];
        }

        $this->assertEquals([
            $e['v1']->id => ['Heladería Sur', 20.0],
            $e['v2']->id => ['Heladería Centro', 8.0],
        ], $pedidos);

        /* Se produce la orden 1: el parte pasa a Producido con el lote real y los lotes consumidos. */
        $this->postJson('api/production-runs', [
            'recipe_id'      => $e['recipe_balde'],
            'planned_run_id' => $orden_1,
            'client_token'   => 'tok-parte-1',
        ])->assertSuccessful();

        $producida = $this->parte_de($orden_1);

        $this->assertSame('Producida', $producida['status']);
        $this->assertSame('L-20270102-01', $producida['lot_code'], 'Ya es el lote real: sin "(propuesto)".');
        $this->assertSame('01/07/2027', $producida['expiration_date']);

        $leche_producida = $this->fila_de_articulo($producida['inputs'], $e['leche']->id);

        $this->assertEquals([['L1', 3.0, '10/01/2027'], ['L2', 20.2, '20/01/2027']], $this->lotes_del_parte($leche_producida), 'Los lotes de la firma real.');
        $this->assertEquals(23.2, (float) $leche_producida['stock_amount']);
    }

    /**
     * Parte del dia: las ordenes no anuladas de la misma fecha, por numero; una anulada no cuenta y
     * una orden de otro dia tampoco.
     *
     * @group formulas
     * @test
     */
    public function test_parte_del_dia()
    {
        $e = $this->escenario_pedidos();

        list($orden_1, $orden_2) = $this->planificar_v1_v2($e);

        /* Una tercera orden de otro dia (3/1): no entra en el parte del 2/1. */
        $this->planificar([$e['v1']], [
            'production_date' => '2027-01-03',
            'items'           => [['recipe_id' => $e['recipe_balde'], 'amount' => 2]],
        ])->assertStatus(201);

        $this->assertTrue(class_exists(ProductionRunSheetHelper::class), 'Falta la clase '.ProductionRunSheetHelper::class.'.');

        $del_dia = ProductionRunSheetHelper::sheets_of_day(ProductionBatch::find($orden_1));

        $this->assertCount(2, $del_dia, 'El 2/1 tiene dos ordenes.');
        $this->assertEquals([1, 2], [(int) $del_dia[0]['run_number'], (int) $del_dia[1]['run_number']], 'Por numero de orden.');

        /* Anulada la 2: queda una. */
        $this->postJson('api/production-runs/'.$orden_2.'/cancel')->assertStatus(200);

        $del_dia = ProductionRunSheetHelper::sheets_of_day(ProductionBatch::find($orden_1));

        $this->assertCount(1, $del_dia, 'La anulada no entra en el parte del dia.');
        $this->assertEquals(1, (int) $del_dia[0]['run_number']);

        /* El parte de una anulada dice Anulada. */
        $this->assertSame('Anulada', $this->parte_de($orden_2)['status']);
    }

    /**
     * Ruta del PDF del parte (`production-run/pdf/{id}`) registrada, o null.
     *
     * @return array|null  Middleware de la ruta.
     */
    protected function middleware_de_la_ruta_del_parte()
    {
        foreach (Route::getRoutes() as $ruta) {

            if ($ruta->uri() === 'production-run/pdf/{id}') {
                return $ruta->gatherMiddleware();
            }
        }

        return null;
    }

    /**
     * CA13: el PDF responde para el dueño (la orden sola y el dia), se rechaza para otro dueño y
     * para un lote de Produccion V2, y sin la extension es 403.
     *
     * @group formulas
     * @test
     */
    public function test_pdf_responde_y_protege()
    {
        $e = $this->escenario_pedidos();

        list($orden_1, $orden_2) = $this->planificar_v1_v2($e);

        $this->assertNotNull($this->middleware_de_la_ruta_del_parte(), 'La ruta web production-run/pdf/{id} tiene que estar registrada (sin ruta, un 404 no prueba nada).');
        $this->assertContains('descarga.comercio:production_run,id', (array) $this->middleware_de_la_ruta_del_parte(), 'La ruta pasa por descarga.comercio con el tipo production_run.');

        /* Para el dueño: el PDF de la orden y el del dia. */
        list($respuesta, $pdf) = $this->bajar_parte($orden_1);

        $respuesta->assertStatus(200);
        $this->assertStringStartsWith('%PDF', $pdf, 'La orden se baja como PDF.');

        list($respuesta_dia, $pdf_dia) = $this->bajar_parte($orden_1, true);

        $respuesta_dia->assertStatus(200);
        $this->assertStringStartsWith('%PDF', $pdf_dia, 'El parte del dia se baja como PDF.');

        /* Una orden de otro dueño: ni 200 ni PDF. */
        $ajena = $this->sembrar_orden_ajena();

        list($respuesta_ajena, $cuerpo_ajeno) = $this->bajar_parte($ajena);

        $this->assertContains($respuesta_ajena->getStatusCode(), [403, 404], 'La orden de otro comercio no se baja.');
        $this->assertStringStartsNotWith('%PDF', $cuerpo_ajeno);

        /* Un lote de Produccion V2 (is_production_run = 0): 404. */
        $v2 = $this->armar_v2();

        list($respuesta_v2, $cuerpo_v2) = $this->bajar_parte($v2['lote']->id);

        $respuesta_v2->assertStatus(404);
        $this->assertStringStartsNotWith('%PDF', $cuerpo_v2);

        /* Sin la extension de formulas: 403. */
        $this->quitar_extencion_formulas();

        list($respuesta_sin, $cuerpo_sin) = $this->bajar_parte($orden_1);

        $respuesta_sin->assertStatus(403);
        $this->assertStringStartsNotWith('%PDF', $cuerpo_sin);
    }
}
