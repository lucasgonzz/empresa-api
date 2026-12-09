<?php

namespace Tests\Feature\TransferenciasEntreUnidades;

/**
 * Transferencias entre unidades (c2), CA6 - un faltante no mueve stock: queda "en camino" hasta que se resuelve (llego, vuelve al
 * origen o merma), de a partes, sin poder resolver mas de lo pendiente.
 *
 * @group transferencias-entre-unidades
 */
class Faltante_y_resolucion_Test extends TransferenciasTestCase
{
    /**
     * CA6: tras el envio de CA2, recibir chocolate 95 con destino 'faltante' deja `missing_amount` 5 en el renglon, 5 en camino, sin
     * stock ni movimiento extra: lo que falta sigue siendo mercaderia del negocio, en ningun deposito.
     *
     * @test
     */
    public function test_faltante_queda_en_camino()
    {
        $e = $this->escenario();
        $this->assert_esquema_transferencias();

        $id = $this->transferencia_enviada($e);

        $this->recibir($id, [$this->clave($e['chocolate'], $e['l1']) => [95, 'faltante']])->assertStatus(200);

        $this->assertSame('recibido_con_diferencias', $this->transferencia($id)->transfer_status);

        $linea = $this->linea_de($id, $e['chocolate'], $e['l1']);

        $this->assertEquals(95.0, (float) $linea->received_amount);
        $this->assertEquals(5.0, (float) $linea->missing_amount, 'El faltante queda pendiente en el renglón.');
        $this->assertEquals([$e['chocolate']->id.':'.$e['l1'] => 5.0], $this->en_camino(), 'En camino: chocolate 5.');

        $this->assertEquals(95.0, $this->stock_o_cero($e['chocolate'], $e['id_b']), 'B: 95.');
        $this->assertEquals(70.0, $this->stock_o_cero($e['chocolate'], $e['id_a']), 'A sin cambios.');
        $this->assertEquals(165.0, $this->stock($e['chocolate']), 'Los 5 faltantes no están en ningún depósito.');
        $this->assertEquals(['faltante' => [5.0]], $this->diferencias_de($id));
        $this->assertCount(0, $this->movimientos_de_transferencia($id, self::CONCEPTO_DEVOLUCION), 'Un faltante no devuelve nada al origen.');
    }

    /**
     * CA6: sobre un faltante de 5, `resolve-missing` {llego, 3} entra 3 al destino con su lote (B 98) y quedan 2; {devolucion, 2}
     * los devuelve al origen (A: L1 22) y el pendiente queda en 0 y nada en camino.
     *
     * @test
     */
    public function test_resolver_llego_y_devolucion()
    {
        $e = $this->escenario();
        $this->assert_esquema_transferencias();

        $id = $this->transferencia_enviada($e);

        $this->recibir($id, [$this->clave($e['chocolate'], $e['l1']) => [95, 'faltante']])->assertStatus(200);

        $linea = $this->linea_de($id, $e['chocolate'], $e['l1']);

        $this->resolver($id, $linea->id, 'llego', 3)->assertStatus(200);

        $this->assertEquals(98.0, $this->stock_o_cero($e['chocolate'], $e['id_b']), 'B: 95 + 3 que llegaron.');
        $this->assertEquals(98.0, $this->saldo($e['l1'], $e['id_b']), 'B: L1 98.');
        $this->assertEquals(2.0, (float) $this->linea_de($id, $e['chocolate'], $e['l1'])->missing_amount, 'Quedan 2 pendientes.');
        $this->assertEquals([$e['chocolate']->id.':'.$e['l1'] => 2.0], $this->en_camino());

        $this->resolver($id, $linea->id, 'devolucion', 2)->assertStatus(200);

        $this->assertEquals(22.0, $this->saldo($e['l1'], $e['id_a']), 'A: L1 20 + 2 que vuelven.');
        $this->assertEquals(98.0, $this->saldo($e['l1'], $e['id_b']), 'B no cambia.');
        $this->assertEquals(0.0, (float) $this->linea_de($id, $e['chocolate'], $e['l1'])->missing_amount, 'Sin pendientes.');
        $this->assertSame([], $this->en_camino(), 'Nada en camino.');
        $this->assert_invariante($e['chocolate'], $e['id_a']);
        $this->assert_invariante($e['chocolate'], $e['id_b']);

        $resueltas = \Illuminate\Support\Facades\DB::table('deposit_movement_differences')
            ->where('deposit_movement_id', $id)->where('from_missing', 1)->orderBy('id')->get();

        $this->assertCount(2, $resueltas, 'Cada resolución queda en la bitácora marcada como proveniente de un faltante.');
        $this->assertSame(['llego', 'devolucion'], [$resueltas[0]->kind, $resueltas[1]->kind]);
        $this->assertEquals([3.0, 2.0], [(float) $resueltas[0]->amount, (float) $resueltas[1]->amount]);
    }

    /**
     * CA6: con el faltante ya resuelto, intentar una merma de 1 da 422 con el texto exacto y no cambia nada.
     *
     * @test
     */
    public function test_no_resuelve_mas_de_lo_pendiente()
    {
        $e = $this->escenario();
        $this->assert_esquema_transferencias();

        $id = $this->transferencia_enviada($e);

        $this->recibir($id, [$this->clave($e['chocolate'], $e['l1']) => [95, 'faltante']])->assertStatus(200);

        $linea = $this->linea_de($id, $e['chocolate'], $e['l1']);

        $this->resolver($id, $linea->id, 'llego', 3)->assertStatus(200);
        $this->resolver($id, $linea->id, 'devolucion', 2)->assertStatus(200);

        $foto = $this->foto_de_conteos();

        $respuesta = $this->resolver($id, $linea->id, 'merma', 1);

        $this->assertSame(422, $respuesta->getStatusCode());
        $this->assertSame('En «Base helado chocolate» (lote L1) quedan 0 pendientes: no podés resolver 1.', $respuesta->json('message'));
        $this->assertEquals($foto, $this->foto_de_conteos(), 'El rechazo no escribe nada.');
    }
}
