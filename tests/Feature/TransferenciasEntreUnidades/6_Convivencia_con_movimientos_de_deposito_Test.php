<?php

namespace Tests\Feature\TransferenciasEntreUnidades;

use App\Models\DepositMovementStatus;
use Illuminate\Support\Facades\DB;

/**
 * Transferencias entre unidades (c2), CA9 - convivencia con el movimiento de deposito de siempre: una transferencia no se mueve,
 * edita ni borra por los endpoints viejos (422 que dice donde se gestiona); un movimiento comun se mueve igual que hoy; el doble
 * clic en "Enviar" no mueve stock dos veces.
 *
 * @group transferencias-entre-unidades
 */
class Convivencia_con_movimientos_de_deposito_Test extends TransferenciasTestCase
{
    /**
     * Estado fijo "En proceso" (el que manda la pantalla vieja).
     *
     * @return \App\Models\DepositMovementStatus
     */
    protected function estado_en_proceso()
    {
        $estado = DepositMovementStatus::whereNull('user_id')->where('name', 'En proceso')->orderBy('id')->first();

        $this->assertNotNull($estado, 'El fixture no tiene el estado fijo "En proceso".');

        return $estado;
    }

    /**
     * Payload de `POST|PUT api/deposit-movement` con la forma que manda la pantalla vieja.
     *
     * @param \App\Models\Address|int $origen
     * @param \App\Models\Address|int $destino
     * @param array $items  Cada uno: [Article, cantidad].
     * @return array
     */
    protected function payload_viejo($origen, $destino, $items)
    {
        $articulos = [];

        foreach ($items as $item) {
            $articulos[] = ['id' => $item[0]->id, 'pivot' => ['amount' => $item[1], 'article_variant_id' => null]];
        }

        return [
            'from_address_id'            => is_object($origen) ? $origen->id : $origen,
            'to_address_id'              => is_object($destino) ? $destino->id : $destino,
            'deposit_movement_status_id' => $this->estado_en_proceso()->id,
            'employee_id'                => null,
            'recibido_at'                => null,
            'notes'                      => 'zz movimiento viejo',
            'articles'                   => $articulos,
        ];
    }

    /**
     * CA9: sobre una transferencia en 'pedido', `move-stock`, `PUT` (cambia el destino) y `DELETE` del movimiento viejo dan 422 con
     * el texto que dice donde se gestiona, y no cambia nada (ni la fila, ni el stock, ni los movimientos).
     *
     * @test
     */
    public function test_endpoints_viejos_422_sobre_transferencia()
    {
        $e = $this->escenario();
        $this->assert_esquema_transferencias();

        $id = $this->crear_pedido($e);
        $tercera = $this->crear_sucursal('Depósito para el PUT');

        $antes = $this->transferencia($id);
        $foto = $this->foto_de_conteos();

        $pedidos = [
            ['POST', 'api/deposit-movement/'.$id.'/move-stock', []],
            ['PUT', 'api/deposit-movement/'.$id, $this->payload_viejo($e['a'], $tercera, [[$e['chocolate'], 100], [$e['cucurucho'], 200]])],
            ['DELETE', 'api/deposit-movement/'.$id, []],
        ];

        foreach ($pedidos as $pedido) {

            $respuesta = $this->json($pedido[0], $pedido[1], $pedido[2]);

            $this->assertSame(422, $respuesta->getStatusCode(), $pedido[0].' '.$pedido[1].' sobre una transferencia tiene que dar 422 (dio '.$respuesta->getStatusCode().').');
            $this->assertSame(self::MSG_ENDPOINT_VIEJO, $respuesta->json('message'), $pedido[0].' '.$pedido[1].': texto del 422.');
        }

        $despues = $this->transferencia($id);

        $this->assertSame((int) $antes->to_address_id, (int) $despues->to_address_id, 'El PUT no cambió el destino.');
        $this->assertSame('pedido', $despues->transfer_status);
        $this->assertNull($despues->stock_moved_at, 'Mover stock no lo movió.');
        $this->assertEquals($foto, $this->foto_de_conteos(), 'Nada cambió.');
    }

    /**
     * CA9: un movimiento comun (sin `transfer_status`) del mismo dueño, con la extension prendida, se crea y se mueve igual que hoy:
     * A -> B 10, un movimiento de stock "Mov entre depositos". (Fija comportamiento que no debe cambiar: pasa antes de la mision.)
     *
     * @test
     */
    public function test_movimiento_comun_igual_que_hoy()
    {
        $e = $this->escenario();

        $creado = $this->postJson('api/deposit-movement', $this->payload_viejo($e['a'], $e['b'], [[$e['cucurucho'], 10]]));

        $creado->assertStatus(201);

        $id = (int) $creado->json('model.id');

        $this->postJson('api/deposit-movement/'.$id.'/move-stock')->assertStatus(200);

        $this->assertEquals(290.0, $this->stock_o_cero($e['cucurucho'], $e['id_a']), 'A: 300 - 10.');
        $this->assertEquals(10.0, $this->stock_o_cero($e['cucurucho'], $e['id_b']), 'B: 10.');
        $this->assertCount(1, $this->movimientos_de_transferencia($id, 'Mov entre depositos'), 'Un movimiento "Mov entre depositos".');
        $this->assertNotNull(DB::table('deposit_movements')->where('id', $id)->value('stock_moved_at'));

        /* Y sigue sin poder moverse dos veces (la guarda de siempre). */
        $this->postJson('api/deposit-movement/'.$id.'/move-stock')->assertStatus(422);
        $this->assertEquals(290.0, $this->stock_o_cero($e['cucurucho'], $e['id_a']));
    }

    /**
     * CA9: doble clic en "Enviar": la segunda llamada da 422 y sigue habiendo exactamente 2 movimientos de envío (uno por artículo).
     *
     * @test
     */
    public function test_doble_envio()
    {
        $e = $this->escenario();
        $this->assert_esquema_transferencias();

        $id = $this->crear_pedido($e);

        $renglones = [[$e['chocolate'], 100, [[$e['l1'], 100]]], [$e['cucurucho'], 150]];

        $this->enviar($id, $renglones, 'Se enviaron 150')->assertStatus(200);

        $segundo = $this->enviar($id, $renglones, 'Se enviaron 150');

        $this->assertSame(422, $segundo->getStatusCode());
        $this->assertSame(self::MSG_YA_ENVIADA, $segundo->json('message'));
        $this->assertCount(2, $this->movimientos_de_transferencia($id, self::CONCEPTO_ENVIO), 'Siguen siendo 2 movimientos de envío.');
        $this->assertEquals(70.0, $this->stock_o_cero($e['chocolate'], $e['id_a']), 'El stock salió una sola vez.');
        $this->assertEquals(150.0, $this->stock_o_cero($e['cucurucho'], $e['id_a']));
        $this->assertCount(2, $this->lineas_de($id), 'Y dos renglones, no cuatro.');
    }
}
