<?php

namespace Tests\Feature\Importaciones;

use Illuminate\Support\Facades\DB;

/**
 * Importaciones (d3), CA5 - la liquidacion hace entrar el stock con el concepto "Compra a proveedor" (de la compra
 * generada), actualiza el costo con la regla de compras (ultimo costo = FOB unitario en pesos) y deja el gasto
 * prorrateado como recargos por tipo; el doble clic no mueve nada; un renglon con `update_cost = 0` no toca su costo.
 *
 * Rojo esperado ANTES de construir: la ruta `POST api/import-dispatches` no existe (404 en vez de 201).
 *
 * IMPORTANTE (PHP 7.4): el codigo tiene que correr en PHP 7.4 (ver RESTRICCIONES.md de la mision).
 */
class Liquidacion_stock_y_costo_Test extends ImportacionesTestCase
{
    /**
     * CA5: escenario CA4 + `settle` (2030-05-20): stock A +100 y B +50 con concepto "Compra a proveedor" y la compra
     * generada; la compra pasa a `update_stock 1`; costo A 80.000 y B 40.000 (`cost_in_dollars 0`); recargos A
     * `transporte` 8.000 y `arancel_importacion` 12.000, B 4.000 y 6.000; renglones con `unit_cost` 100.000 / 50.000;
     * `settled`; fila de liquidacion con `total_cost` 12.500.000.
     *
     * @group importaciones
     * @test
     */
    public function test_liquidar_stock_costo_y_recargos()
    {
        $this->assert_esquema();
        $this->escenario_importacion();

        $despacho = $this->crear_despacho(['costs' => $this->gastos_completos()]);

        $compra = $this->compra_del_despacho($despacho['id']);

        $stock_a = $this->stock($this->articulo_a);
        $stock_b = $this->stock($this->articulo_b);

        $respuesta = $this->liquidar($despacho['id'], '2030-05-20');

        $respuesta->assertStatus(200);
        $this->assertSame('settled', $respuesta->json('model.status'));

        /* Stock con el concepto de siempre y la compra del despacho. */
        $this->assertEqualsWithDelta($stock_a + 100, $this->stock($this->articulo_a), self::DELTA, 'A suma 100.');
        $this->assertEqualsWithDelta($stock_b + 50, $this->stock($this->articulo_b), self::DELTA, 'B suma 50.');

        $movimientos_a = $this->movimientos($this->articulo_a, 'Compra a proveedor');
        $movimientos_b = $this->movimientos($this->articulo_b, 'Compra a proveedor');

        $this->assertCount(1, $movimientos_a, 'Un solo movimiento "Compra a proveedor" de A.');
        $this->assertCount(1, $movimientos_b, 'Un solo movimiento "Compra a proveedor" de B.');
        $this->assertSame((int) $compra->id, (int) $movimientos_a[0]->provider_order_id, 'El movimiento cuelga de la compra del despacho.');
        $this->assertEqualsWithDelta(100, (float) $movimientos_a[0]->amount, self::DELTA);
        $this->assertEqualsWithDelta(50, (float) $movimientos_b[0]->amount, self::DELTA);
        $this->assertSame(1, (int) DB::table('provider_orders')->where('id', $compra->id)->value('update_stock'), 'La compra pasa a mover stock.');

        /* Costo con la regla de compras: ultimo costo = FOB unitario en pesos. */
        $this->assertEqualsWithDelta(80000, $this->costo_de($this->articulo_a), self::DELTA, 'Costo de A = FOB 80 u$s x 1.000.');
        $this->assertEqualsWithDelta(40000, $this->costo_de($this->articulo_b), self::DELTA, 'Costo de B = FOB 40 u$s x 1.000.');
        $this->assertSame(0, (int) DB::table('articles')->where('id', $this->articulo_a->id)->value('cost_in_dollars'), 'El costo pasa a pesos.');
        $this->assertSame(0, (int) DB::table('articles')->where('id', $this->articulo_b->id)->value('cost_in_dollars'));

        /* Gastos como recargos unitarios por tipo (flete -> transporte; el resto -> arancel de importacion). */
        $this->assertEqualsWithDelta(8000, $this->recargo_de($this->articulo_a, 'transporte'), self::DELTA, 'A: flete 800.000 / 100 u.');
        $this->assertEqualsWithDelta(12000, $this->recargo_de($this->articulo_a, 'arancel_importacion'), self::DELTA, 'A: (1.000.000 + 300.000 + 200.000) x 80 % / 100 u.');
        $this->assertEqualsWithDelta(4000, $this->recargo_de($this->articulo_b, 'transporte'), self::DELTA, 'B: flete 200.000 / 50 u.');
        $this->assertEqualsWithDelta(6000, $this->recargo_de($this->articulo_b, 'arancel_importacion'), self::DELTA, 'B: 1.500.000 x 20 % / 50 u.');

        /* Costo puesto por renglon. */
        $renglon_a = DB::table('import_dispatch_items')->where('import_dispatch_id', $despacho['id'])->where('article_id', $this->articulo_a->id)->first();
        $renglon_b = DB::table('import_dispatch_items')->where('import_dispatch_id', $despacho['id'])->where('article_id', $this->articulo_b->id)->first();

        $this->assertEqualsWithDelta(100000, (float) $renglon_a->unit_cost, 0.0001, 'A: 80.000 + 8.000 + 12.000.');
        $this->assertEqualsWithDelta(50000, (float) $renglon_b->unit_cost, 0.0001);
        $this->assertEqualsWithDelta(2000000, (float) $renglon_a->allocated_cost, self::DELTA);
        $this->assertEqualsWithDelta(500000, (float) $renglon_b->allocated_cost, self::DELTA);

        /* Estado y fila de liquidacion. */
        $this->assertSame('settled', $this->despacho($despacho['id'])->status);

        $liquidaciones = DB::table('import_dispatch_settlements')->where('import_dispatch_id', $despacho['id'])->get();

        $this->assertCount(1, $liquidaciones, 'Una fila de liquidacion viva por despacho.');
        $this->assertSame($this->usuario()->id, (int) $liquidaciones[0]->user_id);
        $this->assertSame('2030-05-20', $this->dia($liquidaciones[0]->settled_at));
        $this->assertEqualsWithDelta(12500000, (float) $liquidaciones[0]->total_cost, self::DELTA);
    }

    /**
     * CA5: el segundo `settle` (doble clic) devuelve 422 con el texto exacto y el stock de A sigue en +100.
     *
     * @group importaciones
     * @test
     */
    public function test_doble_liquidacion_422()
    {
        $this->assert_esquema();
        $this->escenario_importacion();

        $despacho = $this->crear_despacho(['costs' => $this->gastos_completos()]);

        $stock_a = $this->stock($this->articulo_a);

        $this->liquidar($despacho['id'])->assertStatus(200);

        $segunda = $this->liquidar($despacho['id']);

        $segunda->assertStatus(422);
        $this->assertSame('El despacho ya está liquidado.', $segunda->json('message'));

        $this->assertEqualsWithDelta($stock_a + 100, $this->stock($this->articulo_a), self::DELTA, 'El stock de A sigue en +100.');
        $this->assertCount(1, $this->movimientos($this->articulo_a, 'Compra a proveedor'), 'Un solo movimiento de entrada.');
        $this->assertSame(1, DB::table('import_dispatch_settlements')->where('import_dispatch_id', $despacho['id'])->count(), 'Una sola liquidacion.');
    }

    /**
     * CA5: un renglon con `update_cost = 0` no cambia su costo ni sus recargos (el stock si entra); el otro si.
     *
     * @group importaciones
     * @test
     */
    public function test_renglon_sin_actualizar_costo()
    {
        $this->assert_esquema();
        $this->escenario_importacion();

        $despacho = $this->crear_despacho([
            'items' => [
                $this->renglon_de_despacho($this->articulo_a, 100, 80, ['update_cost' => 0]),
                $this->renglon_de_despacho($this->articulo_b, 50, 40),
            ],
            'costs' => $this->gastos_completos(),
        ]);

        $stock_a = $this->stock($this->articulo_a);

        $this->liquidar($despacho['id'])->assertStatus(200);

        $this->assertEqualsWithDelta($stock_a + 100, $this->stock($this->articulo_a), self::DELTA, 'El stock de A entra igual.');
        $this->assertEqualsWithDelta(70000, $this->costo_de($this->articulo_a), self::DELTA, 'El costo de A no cambia.');
        $this->assertNull($this->recargo_de($this->articulo_a, 'transporte'), 'A no recibe recargo de transporte.');
        $this->assertNull($this->recargo_de($this->articulo_a, 'arancel_importacion'), 'A no recibe recargo de arancel.');

        $this->assertEqualsWithDelta(40000, $this->costo_de($this->articulo_b), self::DELTA, 'B si actualiza su costo.');
        $this->assertEqualsWithDelta(4000, $this->recargo_de($this->articulo_b, 'transporte'), self::DELTA);
    }
}
