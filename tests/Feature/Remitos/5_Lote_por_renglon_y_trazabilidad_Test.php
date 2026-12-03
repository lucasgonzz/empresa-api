<?php

namespace Tests\Feature\Remitos;

use App\Models\StockMovement;

/**
 * Remitos y entregas (a3a) - lote por renglon (FEFO propuesto y editable) y trazabilidad hasta el cliente.
 *
 * Cubre CA8 (el remito sin lotes toma FEFO solo; con lotes elegidos respeta la eleccion; los lotes
 * tienen que sumar el renglon y tener saldo) y CA9 (la trazabilidad de un lote cuenta lote, remito y
 * cliente; una muestra con lote figura como 'remito_muestra').
 *
 * Escenario de lotes: articulo L con L1 (8 u, vence 2027-01-10) y L2 (20 u, vence 2027-02-10) en
 * el deposito D1; venta por remitos de L 12 a Heladería Sur.
 *
 * IMPORTANTE (PHP 7.4): el codigo tiene que correr en PHP 7.4 (ver RESTRICCIONES.md de la mision).
 */
class Lote_por_renglon_y_trazabilidad_Test extends RemitosTestCase
{
    /**
     * Escenario de lotes del plan, con un articulo de lotes y la venta de 12 por remitos.
     *
     * @param array $saldos  [codigo => cantidad] por lote; por defecto L1 8 y L2 20.
     * @return array  ['d1', 'l', 'lotes', 'cliente', 'venta']
     */
    protected function escenario_de_lotes($saldos = ['L1' => 8, 'L2' => 20])
    {
        $d1 = $this->sucursal();

        $vencimientos = ['L1' => '2027-01-10', 'L2' => '2027-02-10'];

        $definicion = [];

        foreach ($saldos as $codigo => $cantidad) {
            $definicion[] = ['code' => $codigo, 'vence' => $vencimientos[$codigo], 'saldos' => [$d1->id => $cantidad]];
        }

        list($articulo, $lotes) = $this->articulo_con_lotes('zz Remito lotes L', $definicion);

        $cliente = $this->remitos_cliente('Heladería Sur');

        $venta = $this->venta_por_remitos([[$articulo, 12, 100]], $cliente);

        return ['d1' => $d1, 'l' => $articulo, 'lotes' => $lotes, 'cliente' => $cliente, 'venta' => $venta];
    }

    /**
     * CA8: remito 1 de 10 sin lotes -> FEFO solo (L1 -8, L2 -2); remito 2 de 2 con L2 elegido -> L2 16.
     *
     * @group remitos
     * @test
     */
    public function test_fefo_automatico_y_lotes_elegidos()
    {
        $e = $this->escenario_de_lotes();

        $this->assertEquals(28.0, $this->stock_en_deposito($e['l'], $e['d1']->id), 'Precondicion: la venta por remitos no movio el stock.');

        $remito_1 = $this->remito_ok($e['venta'], [[$e['l'], 10]]);

        $movimientos = $this->movimientos_de_venta($e['venta'], $e['l']);

        $this->assertCount(1, $movimientos, 'Un movimiento por el remito 1.');
        $this->assertEquals(-10.0, (float) $movimientos[0]->amount);

        $firma = $this->firma_del_movimiento($movimientos[0]->id);

        $this->assertCount(2, $firma, 'La firma del remito 1 tiene dos lotes.');
        $this->assertEquals(-8.0, $firma[$e['lotes']['L1']], 'FEFO: L1 (vence antes) sale entero.');
        $this->assertEquals(-2.0, $firma[$e['lotes']['L2']], 'FEFO: el resto sale de L2.');

        $this->assertEquals(0.0, $this->saldo($e['lotes']['L1'], $e['d1']->id), 'Saldo de L1.');
        $this->assertEquals(18.0, $this->saldo($e['lotes']['L2'], $e['d1']->id), 'Saldo de L2.');
        $this->assert_invariante($e['l'], $e['d1']->id);

        /* Remito 2: el usuario elige L2 para las 2 unidades. */
        $remito_2 = $this->remito_ok($e['venta'], [[$e['l'], 2, [[$e['lotes']['L2'], 2]]]]);

        $this->assertEquals(2, (int) $remito_2['num']);
        $this->assertEquals(16.0, $this->saldo($e['lotes']['L2'], $e['d1']->id), 'Saldo de L2 tras el remito 2.');
        $this->assertEquals(0.0, $this->saldo($e['lotes']['L1'], $e['d1']->id), 'L1 sigue en 0.');
        $this->assert_invariante($e['l'], $e['d1']->id);

        $movimientos = $this->movimientos_de_venta($e['venta'], $e['l']);

        $this->assertCount(2, $movimientos, 'Dos movimientos de remito.');
        $this->assertEquals([$e['lotes']['L2'] => -2.0], $this->firma_del_movimiento($movimientos[1]->id), 'La firma del remito 2 es la eleccion.');
    }

    /**
     * CA8: lotes que suman 9 para un renglon de 10 es 422 con el mensaje del plan y no se mueve nada.
     *
     * @group remitos
     * @test
     */
    public function test_lotes_que_no_suman_el_renglon()
    {
        $e = $this->escenario_de_lotes();

        $respuesta = $this->emitir_remito($e['venta'], [[$e['l'], 10, [[$e['lotes']['L1'], 8], [$e['lotes']['L2'], 1]]]]);

        $respuesta->assertStatus(422);

        $this->assertEquals('Los lotes del renglón suman 9 y el renglón lleva 10', $respuesta->json('message'));

        $this->assertEquals(28.0, $this->stock_en_deposito($e['l'], $e['d1']->id), 'El stock no cambia.');
        $this->assertEquals(8.0, $this->saldo($e['lotes']['L1'], $e['d1']->id), 'Saldo de L1.');
        $this->assertEquals(20.0, $this->saldo($e['lotes']['L2'], $e['d1']->id), 'Saldo de L2.');
        $this->assertEquals(0, $this->cantidad_de_remitos(), 'No se creo ningun remito.');
    }

    /**
     * CA8: un lote con saldo 3 en el deposito para un renglon que pide 5 es 422 con el mensaje del plan.
     *
     * @group remitos
     * @test
     */
    public function test_lote_sin_saldo_suficiente()
    {
        $e = $this->escenario_de_lotes(['L1' => 8, 'L2' => 3]);

        $respuesta = $this->emitir_remito($e['venta'], [[$e['l'], 5, [[$e['lotes']['L2'], 5]]]]);

        $respuesta->assertStatus(422);

        $this->assertEquals('El lote L2 tiene 3 en el depósito y el renglón pide 5', $respuesta->json('message'));

        $this->assertEquals(3.0, $this->saldo($e['lotes']['L2'], $e['d1']->id), 'Saldo de L2 sin cambios.');
        $this->assertEquals(0, $this->cantidad_de_remitos(), 'No se creo ningun remito.');
    }

    /**
     * Plan 2.2: un lote de otro articulo no se puede usar en el renglon.
     *
     * @group remitos
     * @test
     */
    public function test_lote_de_otro_articulo_es_422()
    {
        $e = $this->escenario_de_lotes();

        list($otro, $lotes_del_otro) = $this->articulo_con_lotes('zz Remito lotes otro', [
            ['code' => 'M1', 'vence' => '2027-03-01', 'saldos' => [$e['d1']->id => 10]],
        ]);

        $respuesta = $this->emitir_remito($e['venta'], [[$e['l'], 2, [[$lotes_del_otro['M1'], 2]]]]);

        $respuesta->assertStatus(422);

        $this->assertEquals(10.0, $this->saldo($lotes_del_otro['M1'], $e['d1']->id), 'El lote ajeno no se toca.');
        $this->assertEquals(0, $this->cantidad_de_remitos(), 'No se creo ningun remito.');
    }

    /**
     * CA9: la trazabilidad de L1 trae, en "a donde fue", una fila 'remito' con el numero de remito, el
     * cliente, la cantidad con signo y la venta; y una muestra con lote figura como 'remito_muestra'
     * con el cliente o el destinatario.
     *
     * @group remitos
     * @test
     */
    public function test_trazabilidad_lote_remito_cliente()
    {
        $e = $this->escenario_de_lotes();

        $remito = $this->remito_ok($e['venta'], [[$e['l'], 10]]);

        $respuesta = $this->getJson('api/article-lots/'.$e['lotes']['L1'].'/trazabilidad');

        $respuesta->assertStatus(200);

        $fila = $this->fila_de_trazabilidad($respuesta->json('a_donde_fue'), 'remito');

        $this->assertNotNull($fila, '"A donde fue" tiene que traer una fila de tipo remito.');
        $this->assertEquals(1, (int) $fila['delivery_note_num'], 'Numero del remito.');
        $this->assertEquals($remito['id'], (int) $fila['delivery_note_id']);
        $this->assertEquals('Heladería Sur', $fila['client_name']);
        $this->assertEquals(-8.0, (float) $fila['amount'], 'Cantidad de L1 que salio, con signo.');
        $this->assertEquals($e['venta']->id, (int) $fila['sale_id']);
        $this->assertEquals(\App\Models\Sale::find($e['venta']->id)->num, $fila['numero'], 'Numero de la venta.');

        $this->assertNull($this->fila_de_trazabilidad($respuesta->json('a_donde_fue'), 'venta'), 'Un remito no figura como venta.');

        /* Muestras con L2: una a un cliente y otra a un destinatario. */
        $muestra_cliente = $this->muestra_ok([[$e['l'], 3, [[$e['lotes']['L2'], 3]]]], ['client_id' => $e['cliente']->id, 'address_id' => $e['d1']->id]);
        $muestra_feria = $this->muestra_ok([[$e['l'], 1, [[$e['lotes']['L2'], 1]]]], ['recipient_name' => 'Feria Expo Helado', 'address_id' => $e['d1']->id]);

        $filas = $this->getJson('api/article-lots/'.$e['lotes']['L2'].'/trazabilidad')->json('a_donde_fue');

        $a_cliente = $this->fila_de_trazabilidad($filas, 'remito_muestra', $muestra_cliente['num']);
        $a_feria = $this->fila_de_trazabilidad($filas, 'remito_muestra', $muestra_feria['num']);

        $this->assertNotNull($a_cliente, 'La muestra al cliente figura como remito_muestra.');
        $this->assertEquals('Heladería Sur', $a_cliente['client_name']);
        $this->assertEquals(-3.0, (float) $a_cliente['amount']);

        $this->assertNotNull($a_feria, 'La muestra al destinatario figura como remito_muestra.');
        $this->assertEquals('Feria Expo Helado', $a_feria['client_name']);
        $this->assertEquals(-1.0, (float) $a_feria['amount']);
    }
}
