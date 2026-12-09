<?php

namespace Tests\Feature\FormulasProduccion;

use App\Http\Controllers\Helpers\contabilidad\asientos\AccountingGate;
use Illuminate\Support\Facades\DB;

/**
 * Produccion desde pedidos (a2b) - producir y anular una orden planificada.
 *
 * Cubre CA8 (producir actualiza la MISMA orden con los movimientos, lotes y costos de a2a), CA9
 * (validaciones al producir), CA10 (anular una planificada no mueve nada) y CA11 (la contabilidad
 * ve lo mismo que con una orden manual).
 *
 * Sintaxis: PHP 7.4 estricto (nada de PHP 8).
 */
class Producir_y_anular_planificada_Test extends ProduccionDesdePedidosTestCase
{
    /**
     * Cuerpo para producir una planificada: sin cantidad ni fecha (salen de la orden).
     *
     * @param int $recipe_id
     * @param int $orden_id
     * @param array $extra
     * @return array
     */
    protected function payload_producir($recipe_id, $orden_id, $extra = [])
    {
        $this->contador_de_tokens++;

        return array_merge([
            'recipe_id'      => $recipe_id,
            'planned_run_id' => $orden_id,
            'client_token'   => 'tok-producir-'.$this->contador_de_tokens,
        ], $extra);
    }

    /**
     * CA8: producir la orden 1 (Balde 16) la cierra sin crear otra, descuenta los insumos por FEFO,
     * da de alta el lote del Balde y repetir el POST no descuenta de nuevo.
     *
     * @group formulas
     * @test
     */
    public function test_producir_planificada_actualiza_la_misma_orden()
    {
        $e = $this->escenario_pedidos();
        $a = $e['a'];

        list($orden_1, $orden_2) = $this->planificar_v1_v2($e);

        $payload = $this->payload_producir($e['recipe_balde'], $orden_1);

        $respuesta = $this->postJson('api/production-runs', $payload);

        $this->assertContains($respuesta->getStatusCode(), [200, 201], 'Producir la planificada responde 200 o 201.');
        $this->assertEquals($orden_1, (int) $respuesta->json('model.id'), 'Es la misma orden, no una nueva.');

        /* La orden 1 queda cerrada con su numero, sus costos y sus tandas. */
        $orden = $this->orden($orden_1);

        $this->assertEquals(1, (int) $orden->run_number, 'Conserva el numero de orden.');
        $this->assertEquals($this->estado_de_orden_id('closed'), (int) $orden->production_batch_status_id);
        $this->assertSame('L-20270102-01', $orden->lot_code);
        $this->assertSame('2027-07-01', substr((string) $orden->expiration_date, 0, 10));
        $this->assertEquals(38530.0, (float) $orden->materials_cost);
        $this->assertEquals(42383.0, (float) $orden->total_cost);
        $this->assertEquals(2648.9375, (float) $orden->unit_cost);
        $this->assertEquals(8.0, (float) $orden->batch_count);
        $this->assertNotNull($orden->output_stock_movement_id);

        $this->assertCount(2, $this->ordenes_de_produccion(), 'Siguen siendo dos ordenes (no se creo una tercera).');
        $this->assertCount(3, DB::table('production_batch_inputs')->where('production_batch_id', $orden_1)->get(), 'Tres insumos consumidos.');

        /* Insumos: la leche sale de L1 (3) y L2 (20,20). */
        $this->assertEquals(0.0, $this->saldo($e['lotes']['L1'], $a->id));
        $this->assertEquals(19.8, $this->saldo($e['lotes']['L2'], $a->id));
        $this->assertEquals(19.8, $this->stock($e['leche']));
        $this->assertEquals(43.6, $this->stock($e['azucar']));
        $this->assertEquals(4.88, $this->stock($e['estabilizante']));

        /* Producto: 12 + 16 = 28, con el lote nuevo a 180 dias de la fecha de la orden. */
        $this->assertEquals(28.0, $this->stock($e['balde']));

        $lote_id = $this->lote_id($e['balde'], 'L-20270102-01');
        $this->assertNotNull($lote_id, 'El Balde entra en el lote L-20270102-01.');
        $this->assertSame('2027-07-01', substr((string) $this->lote($lote_id)->expiration_date, 0, 10));
        $this->assertEqualsWithDelta(2648.9375, (float) $this->lote($lote_id)->cost, 0.01);
        $this->assertEquals(16.0, $this->saldo($lote_id, $a->id));

        foreach ([$e['leche'], $e['balde']] as $articulo) {
            $this->assert_invariante_en_principal($articulo);
        }

        /* La orden 2 (Pote) sigue planificada, sin tocar. */
        $this->assertSame('open', $this->slug_de_estado_de_orden($orden_2));

        /* Repetir el POST con el mismo token: 200 y no descuenta de nuevo. */
        $segunda = $this->postJson('api/production-runs', $payload);

        $segunda->assertStatus(200);
        $this->assertEquals($orden_1, (int) $segunda->json('model.id'));
        $this->assertEquals(19.8, $this->stock($e['leche']), 'La leche no se descuenta dos veces.');
        $this->assertEquals(28.0, $this->stock($e['balde']));
    }

    /**
     * CA9: producir la orden 2 sin leche alcanzando es 422 y no se mueve nada; con
     * `allow_missing_stock` produce como a2a; una formula ajena o una orden de otro dueño se
     * rechazan sin mover nada.
     *
     * @group formulas
     * @test
     */
    public function test_validaciones_al_producir()
    {
        $e = $this->escenario_pedidos();

        list($orden_1, $orden_2) = $this->planificar_v1_v2($e);

        /* Producir la 1 (consume 23,20 l de los 43: quedan 19,80). */
        $this->postJson('api/production-runs', $this->payload_producir($e['recipe_balde'], $orden_1))->assertSuccessful();

        $this->assertEquals(19.8, $this->stock($e['leche']), 'Precondicion: la orden 1 consumio 23,20 l.');

        /* Producir la 2 (Pote 25 necesita 25 l): faltan 5,20 l. */
        $movimientos = $this->cantidad_de_movimientos_de_stock();

        $faltante = $this->postJson('api/production-runs', $this->payload_producir($e['recipe_pote'], $orden_2));

        $faltante->assertStatus(422);
        $this->assertSame('Faltan insumos: Leche 5,20 l.', $faltante->json('message'));

        $this->assertEquals($movimientos, $this->cantidad_de_movimientos_de_stock(), 'El 422 no mueve nada.');
        $this->assertEquals(19.8, $this->stock($e['leche']));
        $this->assertSame('open', $this->slug_de_estado_de_orden($orden_2), 'La orden 2 sigue planificada.');

        /* Una orden planificada de OTRA formula: una tercera orden de Balde (2 unidades) no se produce con la formula del Pote. */
        $orden_nueva = $this->planificar([$e['v1']], ['production_date' => '2027-01-03', 'items' => [['recipe_id' => $e['recipe_balde'], 'amount' => 2]]]);

        $orden_nueva->assertStatus(201);

        $ordenes = $this->ordenes_planificadas();
        $orden_3 = (int) $ordenes[count($ordenes) - 1]->id;

        $movimientos = $this->cantidad_de_movimientos_de_stock();

        $ajena_a_la_formula = $this->postJson('api/production-runs', $this->payload_producir($e['recipe_pote'], $orden_3));

        $ajena_a_la_formula->assertStatus(422);
        $this->assertSame('La orden planificada es de otra fórmula.', $ajena_a_la_formula->json('message'));
        $this->assertEquals($movimientos, $this->cantidad_de_movimientos_de_stock());

        /* La orden planificada de otro dueño: ni se toca ni se produce. */
        $ajena = $this->sembrar_orden_ajena();

        $de_otro = $this->postJson('api/production-runs', $this->payload_producir($e['recipe_balde'], $ajena));

        $this->assertContains($de_otro->getStatusCode(), [404, 422], 'La orden de otro dueño no se produce.');
        $this->assertEquals($movimientos, $this->cantidad_de_movimientos_de_stock());
        $this->assertSame('open', $this->slug_de_estado_de_orden($ajena));

        /* Con `allow_missing_stock` produce como a2a: consume lo que hay y deja el faltante. */
        $this->postJson('api/production-runs', $this->payload_producir($e['recipe_pote'], $orden_2, ['allow_missing_stock' => true]))->assertSuccessful();

        $this->assertSame('closed', $this->slug_de_estado_de_orden($orden_2));
        $this->assertEquals(25.0, $this->stock($e['pote']), 'El Pote queda dado de alta.');
        $this->assertEquals(-5.2, $this->stock($e['leche']), 'El faltante de leche queda en negativo, como en a2a.');
    }

    /**
     * CA10: anular una planificada la deja anulada sin mover stock; despues no se puede producir y
     * el analisis la deja de contar.
     *
     * @group formulas
     * @test
     */
    public function test_anular_planificada_sin_movimientos()
    {
        $e = $this->escenario_pedidos();

        list($orden_1, $orden_2) = $this->planificar_v1_v2($e);

        $movimientos = $this->cantidad_de_movimientos_de_stock();

        $respuesta = $this->postJson('api/production-runs/'.$orden_2.'/cancel');

        $respuesta->assertStatus(200);

        $orden = $this->orden($orden_2);

        $this->assertEquals($this->estado_de_orden_id('canceled'), (int) $orden->production_batch_status_id);
        $this->assertNotNull($orden->canceled_at);
        $this->assertEquals($movimientos, $this->cantidad_de_movimientos_de_stock(), 'Anular una planificada no mueve stock.');
        $this->assertEquals(43.0, $this->stock($e['leche']));
        $this->assertSame('open', $this->slug_de_estado_de_orden($orden_1), 'La otra orden no se toca.');

        /* No se puede producir una orden anulada. */
        $producir = $this->postJson('api/production-runs', $this->payload_producir($e['recipe_pote'], $orden_2));

        $producir->assertStatus(422);
        $this->assertSame('La orden N° 2 está anulada.', $producir->json('message'));

        /* El analisis ya no cuenta esa orden: el Pote vuelve a pedir 25. */
        $analisis = $this->analizar([$e['v1'], $e['v2']]);

        $analisis->assertStatus(200);

        $pote = $this->producto_del_analisis($analisis->json(), $e['pote']->id);

        $this->assertEquals(0.0, (float) $pote['planned']);
        $this->assertEquals(25.0, (float) $pote['to_produce']);
    }

    /**
     * CA11: con Contabilidad activa, generar y producir una planificada deja en `accounting_events`
     * las mismas filas que una orden manual de a2a con los mismos datos, y ninguna de las tablas nuevas.
     *
     * @group formulas
     * @test
     */
    public function test_contabilidad_igual_que_orden_manual()
    {
        $e = $this->escenario_pedidos();

        /* Activa la contabilidad del dueño (extension + plan de cuentas). */
        $extencion = \App\Models\ExtencionEmpresa::where('slug', 'contabilidad')->first();

        if (is_null($extencion)) {
            $extencion = \App\Models\ExtencionEmpresa::forceCreate(['slug' => 'contabilidad', 'name' => 'Contabilidad']);
        }

        $this->usuario()->extencions()->syncWithoutDetaching([$extencion->id]);

        if (class_exists(AccountingGate::class)) {
            AccountingGate::forget();
        }

        $this->getJson('api/contabilidad/cuentas')->assertStatus(200);

        /* Orden manual de a2a: 8 baldes. */
        $antes_manual = $this->eventos_contables();

        $this->confirmar_orden($e['recipe_balde'], 8, ['production_date' => '2027-01-02']);

        $eventos_manual = $this->diferencia_de_eventos($antes_manual, $this->eventos_contables());

        /* Orden desde pedidos: V1 pide 20, quedan 12 + 8 producidos = 20 -> mismos 8 baldes planificados. */
        $analisis = $this->analizar([$e['v1']]);

        $analisis->assertStatus(200);

        $balde = $this->producto_del_analisis($analisis->json(), $e['balde']->id);

        /* Tras la manual el stock es 20 (12 + 8) y V1 pide 20: no queda nada que producir; se fuerza con items. */
        $this->assertEquals(0.0, (float) $balde['to_produce'], 'Precondicion: tras la orden manual V1 ya esta cubierta.');

        $antes_pedidos = $this->eventos_contables();

        $this->planificar([$e['v1']], [
            'production_date' => '2027-01-02',
            'items'           => [['recipe_id' => $e['recipe_balde'], 'amount' => 8]],
        ])->assertStatus(201);

        $ordenes = $this->ordenes_planificadas();

        $this->assertCount(1, $ordenes);

        $this->postJson('api/production-runs', $this->payload_producir($e['recipe_balde'], (int) $ordenes[0]->id))->assertSuccessful();

        $eventos_pedidos = $this->diferencia_de_eventos($antes_pedidos, $this->eventos_contables());

        $this->assertEquals($eventos_manual, $eventos_pedidos, 'La contabilidad ve lo mismo con una orden manual y con una planificada.');

        foreach ($eventos_pedidos as $clave => $cantidad) {
            $this->assertStringNotContainsString('production_batch_sales', $clave, 'Las filas nuevas no generan eventos contables.');
        }
    }

    /**
     * Foto de los eventos contables del dueño: 'source_type|reason' => cantidad.
     *
     * @return array
     */
    protected function eventos_contables()
    {
        $filas = DB::table('accounting_events')->where('user_id', $this->usuario()->id)->get();

        $foto = [];

        foreach ($filas as $fila) {

            $clave = $fila->source_type.'|'.$fila->reason;

            $foto[$clave] = (isset($foto[$clave]) ? $foto[$clave] : 0) + 1;
        }

        ksort($foto);

        return $foto;
    }

    /**
     * Lo que agrego una operacion a la foto de eventos.
     *
     * @param array $antes
     * @param array $despues
     * @return array  'source_type|reason' => cantidad nueva (solo las que crecieron).
     */
    protected function diferencia_de_eventos($antes, $despues)
    {
        $nuevo = [];

        foreach ($despues as $clave => $cantidad) {

            $previa = isset($antes[$clave]) ? $antes[$clave] : 0;

            if ($cantidad > $previa) {
                $nuevo[$clave] = $cantidad - $previa;
            }
        }

        ksort($nuevo);

        return $nuevo;
    }
}
