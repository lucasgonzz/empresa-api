<?php

namespace Tests\Feature\TransferenciasEntreUnidades;

use Illuminate\Support\Facades\DB;

/**
 * Transferencias entre unidades (c2), CA7 - rechazar todo devuelve lo enviado al origen con sus lotes; solo un pedido (sin enviar)
 * se borra; el listado separa abiertas y cerradas.
 *
 * @group transferencias-entre-unidades
 */
class Rechazo_y_borrado_Test extends TransferenciasTestCase
{
    /**
     * CA7: tras el envio de CA2, `reject` deja 'rechazado' con el remito de recepcion 1, todo vuelve al origen (chocolate L1 120 y L2
     * 50, cucurucho 300), B queda en 0 y hay dos diferencias 'devolucion' (100 y 150) con movimientos de devolucion.
     *
     * @test
     */
    public function test_rechazo_devuelve_todo_al_origen()
    {
        $e = $this->escenario();
        $this->assert_esquema_transferencias();

        $id = $this->transferencia_enviada($e);

        $this->postJson('api/unit-transfers/'.$id.'/reject', ['notes' => 'Llegó todo roto'])->assertStatus(200);

        $fila = $this->transferencia($id);

        $this->assertSame('rechazado', $fila->transfer_status);
        $this->assertSame(1, (int) $fila->receipt_note_number, 'Un rechazo también tiene remito de recepción.');
        $this->assertSame('Llegó todo roto', $fila->receipt_notes);

        $this->assertEquals(170.0, $this->stock_o_cero($e['chocolate'], $e['id_a']), 'A: chocolate vuelve a 170.');
        $this->assertEquals(120.0, $this->saldo($e['l1'], $e['id_a']), 'A: L1 120.');
        $this->assertEquals(50.0, $this->saldo($e['l2'], $e['id_a']), 'A: L2 50.');
        $this->assertEquals(300.0, $this->stock_o_cero($e['cucurucho'], $e['id_a']), 'A: cucurucho vuelve a 300.');
        $this->assertEquals(0.0, $this->stock_o_cero($e['chocolate'], $e['id_b']), 'B no recibió nada.');
        $this->assertEquals(0.0, $this->stock_o_cero($e['cucurucho'], $e['id_b']));
        $this->assertEquals(170.0, $this->stock($e['chocolate']), 'Stock total de chocolate otra vez 170.');
        $this->assert_invariante($e['chocolate'], $e['id_a']);

        $diferencias = $this->diferencias_de($id);

        $this->assertArrayHasKey('devolucion', $diferencias);

        $devueltas = $diferencias['devolucion'];
        sort($devueltas);

        $this->assertEquals([100.0, 150.0], $devueltas, 'Dos diferencias "devolucion": una por renglón.');
        $this->assertEquals([$e['chocolate']->id => 100.0, $e['cucurucho']->id => 150.0], $this->cantidades_por_articulo($id, self::CONCEPTO_DEVOLUCION));
        $this->assertSame([], $this->en_camino(), 'Nada queda en camino.');
        $this->assertCount(0, $this->movimientos_de_transferencia($id, self::CONCEPTO_RECEPCION), 'Rechazar no recibe nada en el destino.');
    }

    /**
     * CA7: un pedido se borra (200 y la fila ya no existe); una transferencia en camino no (422 con el texto exacto y sigue ahi).
     *
     * @test
     */
    public function test_borrar_solo_pedido()
    {
        $e = $this->escenario();
        $this->assert_esquema_transferencias();

        $pedido = $this->crear_pedido($e);

        $this->deleteJson('api/unit-transfers/'.$pedido)->assertStatus(200);

        $this->assertFalse(DB::table('deposit_movements')->where('id', $pedido)->exists(), 'El pedido borrado ya no existe.');
        $this->assertSame(0, DB::table('article_deposit_movement')->where('deposit_movement_id', $pedido)->count(), 'Ni sus artículos.');

        $enviada = $this->transferencia_enviada($e);
        $foto = $this->foto_de_conteos();

        $respuesta = $this->deleteJson('api/unit-transfers/'.$enviada);

        $this->assertSame(422, $respuesta->getStatusCode());
        $this->assertSame(self::MSG_SOLO_PEDIDO, $respuesta->json('message'));
        $this->assertTrue(DB::table('deposit_movements')->where('id', $enviada)->exists(), 'La transferencia en camino sigue existiendo.');
        $this->assertEquals($foto, $this->foto_de_conteos(), 'El 422 no escribe nada.');
    }

    /**
     * Ids de un listado.
     *
     * @param string $query
     * @return array
     */
    protected function ids_del_listado($query)
    {
        $respuesta = $this->getJson('api/unit-transfers'.$query);

        $respuesta->assertStatus(200);

        $ids = [];

        foreach ($respuesta->json('models') as $fila) {
            $ids[] = (int) $fila['id'];
        }

        sort($ids);

        return $ids;
    }

    /**
     * Listado (contrato del test, ver `TransferenciasTestCase`): las abiertas son pedido, en camino y las que tienen un faltante
     * pendiente; las cerradas son las recibidas del todo y las rechazadas. Sin filtro, el listado es el de las abiertas.
     *
     * @test
     */
    public function test_listado_abiertas_y_cerradas()
    {
        $e = $this->escenario();
        $this->assert_esquema_transferencias();

        $pedido = $this->crear_pedido($e, [[$e['cucurucho'], 10]]);
        $en_camino = $this->crear_pedido($e, [[$e['cucurucho'], 20]]);
        $con_faltante = $this->crear_pedido($e, [[$e['cucurucho'], 30]]);
        $recibida = $this->crear_pedido($e, [[$e['cucurucho'], 40]]);
        $rechazada = $this->crear_pedido($e, [[$e['cucurucho'], 50]]);

        $this->enviar($en_camino, [[$e['cucurucho'], 20]])->assertStatus(200);

        $this->enviar($con_faltante, [[$e['cucurucho'], 30]])->assertStatus(200);
        $this->recibir($con_faltante, [$this->clave($e['cucurucho']) => [28, 'faltante']])->assertStatus(200);

        $this->enviar($recibida, [[$e['cucurucho'], 40]])->assertStatus(200);
        $this->recibir($recibida)->assertStatus(200);

        $this->enviar($rechazada, [[$e['cucurucho'], 50]])->assertStatus(200);
        $this->postJson('api/unit-transfers/'.$rechazada.'/reject', ['notes' => ''])->assertStatus(200);

        $abiertas = [$pedido, $en_camino, $con_faltante];
        sort($abiertas);

        $cerradas = [$recibida, $rechazada];
        sort($cerradas);

        $this->assertEquals($abiertas, $this->ids_del_listado(''), 'Sin filtro: las abiertas.');
        $this->assertEquals($abiertas, $this->ids_del_listado('?estado=abiertas'));
        $this->assertEquals($cerradas, $this->ids_del_listado('?estado=cerradas'), 'Cerradas: recibida del todo y rechazada.');
    }
}
