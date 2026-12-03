<?php

namespace Tests\Feature\FormulasProduccion;

use Illuminate\Support\Facades\DB;

/**
 * Formulas y produccion (a2a) - faltantes de insumo y doble clic en "Confirmar produccion".
 *
 * Cubre CA10 (faltante: vista previa, 422 y "Confirmar igual" con stock negativo en "Sin
 * identificar") y CA11 (dos confirmaciones con el mismo `client_token` dejan UNA orden).
 *
 * Sintaxis: PHP 7.4 estricto (nada de PHP 8).
 */
class Faltantes_y_doble_clic_Test extends FormulasProduccionTestCase
{
    /**
     * CA10: 30 baldes necesitan 43,5 l de leche y hay 43.
     *
     * @group formulas
     * @test
     */
    public function test_faltante_422_y_confirmar_igual()
    {
        $e = $this->escenario_base();
        $a = $e['a'];

        $recipe_id = $this->guardar_formula($this->payload_formula($e));

        /* Vista previa: faltante de 0,50 l. */
        $preview = $this->postJson('api/production-runs/preview', $this->payload_orden($recipe_id, 30));

        $preview->assertStatus(200);

        $leche = $this->fila_de_articulo($preview->json('inputs'), $e['leche']->id);
        $this->assertEquals(0.5, (float) $leche['shortage']);

        /* Confirmar sin permiso para faltantes: 422 y no se mueve nada. */
        $movimientos = DB::table('stock_movements')->count();

        $respuesta = $this->postJson('api/production-runs', $this->payload_orden($recipe_id, 30));

        $respuesta->assertStatus(422);
        $this->assertSame('Faltan insumos: Leche 0,50 l.', $respuesta->json('message'));

        $this->assertEquals($movimientos, DB::table('stock_movements')->count(), 'Sin movimientos.');
        $this->assertEquals(43.0, $this->stock($e['leche']));
        $this->assertEquals(3.0, $this->saldo($e['lotes']['L1'], $a->id));
        $this->assertEquals(40.0, $this->saldo($e['lotes']['L2'], $a->id));

        /* "Confirmar igual": consume todo y deja -0,50 en "Sin identificar". */
        $this->confirmar_orden($recipe_id, 30, ['allow_missing_stock' => true]);

        $this->assertEquals(0.0, $this->saldo($e['lotes']['L1'], $a->id));
        $this->assertEquals(0.0, $this->saldo($e['lotes']['L2'], $a->id));

        $sin_identificar = $this->lotes_sin_identificar($e['leche']);
        $this->assertCount(1, $sin_identificar, 'El faltante cae en "Sin identificar".');
        $this->assertEquals(-0.5, $this->saldo($sin_identificar[0]->id, $a->id));

        $this->assertEquals(-0.5, $this->stock($e['leche']));

        $this->assert_invariante_en_principal($e['leche']);
    }

    /**
     * CA11: dos POST con el mismo `client_token`. El segundo devuelve 200 con la misma orden y no
     * descuenta de nuevo.
     *
     * @group formulas
     * @test
     */
    public function test_mismo_token_una_sola_orden()
    {
        $e = $this->escenario_base();
        $a = $e['a'];

        $recipe_id = $this->guardar_formula($this->payload_formula($e));

        $payload = $this->payload_orden($recipe_id, 12, ['production_date' => '2026-12-01']);

        $primera = $this->postJson('api/production-runs', $payload);
        $primera->assertStatus(201);

        $segunda = $this->postJson('api/production-runs', $payload);
        $segunda->assertStatus(200);

        $this->assertEquals($primera->json('model.id'), $segunda->json('model.id'), 'Mismo id de orden.');

        $this->assertEquals(1, DB::table('production_batches')->where('is_production_run', 1)->where('client_token', $payload['client_token'])->count());
        $this->assertEquals(25.6, $this->saldo($e['lotes']['L2'], $a->id), 'L2 se descuenta una sola vez (no 11,20).');
        $this->assertEquals(25.6, $this->stock($e['leche']));
        $this->assertEquals(12.0, $this->stock($e['producto']));
    }
}
