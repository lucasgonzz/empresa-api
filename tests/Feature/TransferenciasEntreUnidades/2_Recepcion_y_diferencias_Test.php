<?php

namespace Tests\Feature\TransferenciasEntreUnidades;

use Illuminate\Support\Facades\DB;

/**
 * Transferencias entre unidades (c2), CA4 y CA5 - la recepcion confirma cantidad por renglon: lo recibido entra al destino con
 * su lote, y toda diferencia tiene destino explicito (merma sin movimiento de stock, vuelve al origen, faltante en camino);
 * un sobrante se descuenta ademas del origen. Parte siempre del envio de CA2 (A: chocolate 70 con L1 20 y L2 50, cucurucho 150).
 *
 * @group transferencias-entre-unidades
 */
class Recepcion_y_diferencias_Test extends TransferenciasTestCase
{
    /**
     * CA4: recibir chocolate L1 95 con destino 'merma' y cucurucho 150: queda 'recibido_con_diferencias' con el remito de recepcion
     * 1, B recibe 95 (con L1) y 150, el origen no cambia, la diferencia es una merma de 5 a costo 1000 y nada queda en camino. Un
     * segundo `receive` da 422.
     *
     * @test
     */
    public function test_recepcion_con_merma()
    {
        $e = $this->escenario();
        $this->assert_esquema_transferencias();

        $id = $this->transferencia_enviada($e);

        $this->recibir($id, [$this->clave($e['chocolate'], $e['l1']) => [95, 'merma']])->assertStatus(200);

        $fila = $this->transferencia($id);

        $this->assertSame('recibido_con_diferencias', $fila->transfer_status);
        $this->assertSame(1, (int) $fila->receipt_note_number, 'Primer remito de recepción del dueño.');
        $this->assertNotNull($fila->transfer_received_at);
        $this->assertNotNull($fila->received_user_id);

        $this->assertEquals(95.0, $this->stock_o_cero($e['chocolate'], $e['id_b']), 'B: chocolate 95.');
        $this->assertEquals(95.0, $this->saldo($e['l1'], $e['id_b']), 'B: L1 95 (el mismo lote que salió).');
        $this->assertEquals(150.0, $this->stock_o_cero($e['cucurucho'], $e['id_b']), 'B: cucurucho 150.');
        $this->assertEquals(70.0, $this->stock_o_cero($e['chocolate'], $e['id_a']), 'A sin cambios: chocolate 70.');
        $this->assertEquals(150.0, $this->stock_o_cero($e['cucurucho'], $e['id_a']), 'A sin cambios: cucurucho 150.');
        $this->assertEquals(165.0, $this->stock($e['chocolate']), 'Stock total de chocolate 165 (170 menos la merma de 5).');
        $this->assert_invariante($e['chocolate'], $e['id_b']);

        $linea = $this->linea_de($id, $e['chocolate'], $e['l1']);

        $this->assertEquals(95.0, (float) $linea->received_amount);
        $this->assertEquals(0.0, (float) $linea->missing_amount, 'Una merma no queda pendiente.');

        $this->assertEquals(['merma' => [5.0]], $this->diferencias_de($id), 'Una sola diferencia: merma de 5.');
        $this->assertEquals(1000.0, (float) DB::table('deposit_movement_differences')->where('deposit_movement_id', $id)->value('unit_cost'), 'La merma lleva el costo del lote.');
        $this->assertSame([], $this->en_camino(), 'Nada queda en camino.');

        $entradas = $this->movimientos_de_transferencia($id, self::CONCEPTO_RECEPCION);

        $this->assertCount(2, $entradas, 'Dos movimientos "Recepcion de otra unidad".');
        $this->assertEquals([$e['chocolate']->id => 95.0, $e['cucurucho']->id => 150.0], $this->cantidades_por_articulo($id, self::CONCEPTO_RECEPCION));

        foreach ($entradas as $entrada) {

            $this->assertSame($e['id_b'], (int) $entrada->to_address_id, 'La entrada es al depósito de destino.');

            if ((int) $entrada->article_id === (int) $e['chocolate']->id) {
                $this->assertEquals([$e['l1'] => 95.0], $this->firma_del_movimiento($entrada->id), 'La entrada de chocolate lleva el lote L1.');
            }
        }

        $segunda = $this->recibir($id);

        $this->assertSame(422, $segunda->getStatusCode());
        $this->assertSame(self::MSG_YA_RECIBIDA, $segunda->json('message'));
    }

    /**
     * CA5 (a): recibir exactamente lo enviado deja la transferencia 'recibido', con todo en B y ninguna diferencia.
     *
     * @test
     */
    public function test_recepcion_exacta()
    {
        $e = $this->escenario();
        $this->assert_esquema_transferencias();

        $id = $this->transferencia_enviada($e);

        $this->recibir($id)->assertStatus(200);

        $this->assertSame('recibido', $this->transferencia($id)->transfer_status);
        $this->assertEquals(100.0, $this->stock_o_cero($e['chocolate'], $e['id_b']));
        $this->assertEquals(150.0, $this->stock_o_cero($e['cucurucho'], $e['id_b']));
        $this->assertEquals(100.0, $this->saldo($e['l1'], $e['id_b']));
        $this->assertSame([], $this->diferencias_de($id), 'Sin diferencias.');
        $this->assertSame([], $this->en_camino());
    }

    /**
     * CA5 (b): recibir chocolate 95 con destino 'devolucion': B recibe 95, los 5 vuelven al origen con el mismo lote (A: L1 25) con
     * un movimiento "Devolucion de envio a otra unidad".
     *
     * @test
     */
    public function test_diferencia_vuelve_al_origen()
    {
        $e = $this->escenario();
        $this->assert_esquema_transferencias();

        $id = $this->transferencia_enviada($e);

        $this->recibir($id, [$this->clave($e['chocolate'], $e['l1']) => [95, 'devolucion']])->assertStatus(200);

        $this->assertSame('recibido_con_diferencias', $this->transferencia($id)->transfer_status);
        $this->assertEquals(95.0, $this->stock_o_cero($e['chocolate'], $e['id_b']), 'B: chocolate 95.');
        $this->assertEquals(25.0, $this->saldo($e['l1'], $e['id_a']), 'A: L1 20 + 5 que vuelven.');
        $this->assertEquals(75.0, $this->stock_o_cero($e['chocolate'], $e['id_a']), 'A: chocolate 75.');
        $this->assertEquals(170.0, $this->stock($e['chocolate']), 'El stock total no se pierde: 170.');
        $this->assert_invariante($e['chocolate'], $e['id_a']);

        $devoluciones = $this->movimientos_de_transferencia($id, self::CONCEPTO_DEVOLUCION);

        $this->assertCount(1, $devoluciones, 'Un movimiento "Devolucion de envio a otra unidad".');
        $this->assertEquals(5.0, (float) $devoluciones[0]->amount);
        $this->assertSame($e['id_a'], (int) $devoluciones[0]->to_address_id, 'La devolución entra al origen.');
        $this->assertEquals([$e['l1'] => 5.0], $this->firma_del_movimiento($devoluciones[0]->id), 'Con el mismo lote.');
        $this->assertEquals(['devolucion' => [5.0]], $this->diferencias_de($id));
    }

    /**
     * CA5 (c): recibir 152 de cucurucho (se enviaron 150) deja el sobrante en la bitacora y lo descuenta tambien del origen:
     * B 152 y A 148 (300 - 150 - 2); el stock total no cambia.
     *
     * @test
     */
    public function test_sobrante_descuenta_del_origen()
    {
        $e = $this->escenario();
        $this->assert_esquema_transferencias();

        $id = $this->transferencia_enviada($e);

        $this->recibir($id, [$this->clave($e['cucurucho']) => [152]])->assertStatus(200);

        $this->assertSame('recibido_con_diferencias', $this->transferencia($id)->transfer_status);
        $this->assertEquals(152.0, $this->stock_o_cero($e['cucurucho'], $e['id_b']), 'B: cucurucho 152.');
        $this->assertEquals(148.0, $this->stock_o_cero($e['cucurucho'], $e['id_a']), 'A: 300 - 150 - 2 de sobrante.');
        $this->assertEquals(300.0, $this->stock($e['cucurucho']), 'El stock total no cambia: 148 + 152.');
        $this->assertEquals(['sobrante' => [2.0]], $this->diferencias_de($id));
        $this->assertEquals(-152.0, $this->cantidades_por_articulo($id, self::CONCEPTO_ENVIO)[$e['cucurucho']->id], 'El sobrante sale del origen con un movimiento de envío extra.');
    }

    /**
     * CA5 (d): una variante (stock A 10) pedida y enviada por 4 y recibida por 4: la variante queda 6 en A y 4 en B.
     *
     * @test
     */
    public function test_variante()
    {
        $e = $this->escenario();
        $this->assert_esquema_transferencias();

        list($remera, $variante) = $this->articulo_con_variante('Remera de la unidad', $e['id_a'], 10);

        $this->assertEquals(10.0, $this->stock_de_variante($variante, $e['id_a']), 'Precondición: la variante parte con 10 en A.');

        $id = $this->crear_pedido($e, [[$remera, 4, $variante->id]]);

        $this->enviar($id, [[$remera, 4, [], $variante->id]])->assertStatus(200);

        $this->assertEquals(6.0, $this->stock_de_variante($variante, $e['id_a']), 'A: la variante queda en 6.');

        $this->recibir($id)->assertStatus(200);

        $this->assertSame('recibido', $this->transferencia($id)->transfer_status);
        $this->assertEquals(6.0, $this->stock_de_variante($variante, $e['id_a']), 'A sigue en 6.');
        $this->assertEquals(4.0, $this->stock_de_variante($variante, $e['id_b']), 'B: la variante 4.');

        $linea = DB::table('deposit_movement_lines')->where('deposit_movement_id', $id)->first();

        $this->assertSame((int) $variante->id, (int) $linea->article_variant_id, 'El renglón guarda la variante.');
    }
}
