<?php

namespace Tests\Feature\TransferenciasEntreUnidades;

use App\Models\Article;
use Illuminate\Support\Facades\DB;

/**
 * Transferencias entre unidades (c2), CA1 a CA3 - el pedido no mueve stock; el envio saca del origen (con el lote elegido o por
 * FEFO), deja un renglon por lote con su costo, el numero de remito de salida y lo que queda "en camino"; la numeracion es por
 * dueño.
 *
 * @group transferencias-entre-unidades
 */
class Pedido_y_envio_Test extends TransferenciasTestCase
{
    /**
     * CA1: el pedido P entre A (Fábrica) y B (Local) queda en 'pedido', con el siguiente `num` del dueño, las unidades de cada
     * deposito fotografiadas y sin mover una sola unidad de stock.
     *
     * @test
     */
    public function test_pedido_no_mueve_stock()
    {
        $e = $this->escenario();
        $this->assert_esquema_transferencias();

        $siguiente_num = (int) DB::table('deposit_movements')->where('user_id', $this->usuario()->id)->max('num') + 1;

        $respuesta = $this->pedir($e);

        $respuesta->assertStatus(201);

        $id = (int) $respuesta->json('model.id');
        $fila = $this->transferencia($id);

        $this->assertSame('pedido', $fila->transfer_status);
        $this->assertSame($siguiente_num, (int) $fila->num, 'El pedido toma el siguiente num del dueño.');
        $this->assertNull($fila->shipping_note_number, 'Un pedido no tiene remito de salida.');
        $this->assertSame($e['unidad_fabrica'], (int) $fila->from_business_unit_id, 'Foto de la unidad de origen.');
        $this->assertSame($e['unidad_local'], (int) $fila->to_business_unit_id, 'Foto de la unidad de destino.');
        $this->assertNull($fila->stock_moved_at);
        $this->assertNull($fila->recibido_at);

        $this->assertEquals($this->filas_de_pivot('article_deposit_movement', 'deposit_movement_id', $id), [
            $e['chocolate']->id => 100.0,
            $e['cucurucho']->id => 200.0,
        ], 'El pedido guarda los artículos y cantidades pedidas en el pivote de siempre.');

        $this->assertEquals(170.0, $this->stock_o_cero($e['chocolate'], $e['id_a']), 'Stock de chocolate en A sin cambios.');
        $this->assertEquals(300.0, $this->stock_o_cero($e['cucurucho'], $e['id_a']), 'Stock de cucurucho en A sin cambios.');
        $this->assertSame(0, DB::table('stock_movements')->where('deposit_movement_id', $id)->count(), 'Un pedido no genera movimientos de stock.');
        $this->assertSame(0, DB::table('deposit_movement_lines')->where('deposit_movement_id', $id)->count(), 'Ni renglones enviados.');
    }

    /**
     * Pivote de artículos como `[article_id => cantidad]`.
     *
     * @param string $tabla
     * @param string $columna
     * @param int $id
     * @return array
     */
    protected function filas_de_pivot($tabla, $columna, $id)
    {
        $resultado = [];

        foreach (DB::table($tabla)->where($columna, $id)->orderBy('article_id')->get() as $fila) {
            $resultado[(int) $fila->article_id] = (float) $fila->amount;
        }

        return $resultado;
    }

    /**
     * CA2: envio parcial con lote elegido. Chocolate 100 con lots [L1 100], cucurucho 150, nota "Se enviaron 150": sale del origen,
     * queda 'en_transito' con el remito de salida 1, dos renglones con su costo unitario y todo "en camino".
     *
     * @test
     */
    public function test_envio_parcial_con_lote_elegido()
    {
        $e = $this->escenario();
        $this->assert_esquema_transferencias();

        $id = $this->crear_pedido($e);

        $this->enviar($id, [[$e['chocolate'], 100, [[$e['l1'], 100]]], [$e['cucurucho'], 150]], 'Se enviaron 150')->assertStatus(200);

        $fila = $this->transferencia($id);

        $this->assertSame('en_transito', $fila->transfer_status);
        $this->assertSame(1, (int) $fila->shipping_note_number, 'Primer remito de salida del dueño.');
        $this->assertSame('Se enviaron 150', $fila->shipping_notes);
        $this->assertNotNull($fila->sent_at);
        $this->assertNotNull($fila->sent_user_id);
        $this->assertNotNull($fila->stock_moved_at, 'Marca de stock movido: el "Mover stock" viejo y el frente viejo lo ven movido.');
        $this->assertNotNull($fila->recibido_at, 'Idem: `recibido_at` también cuenta como stock movido.');

        $this->assertEquals(70.0, $this->stock_o_cero($e['chocolate'], $e['id_a']), 'A: chocolate 70.');
        $this->assertEquals(20.0, $this->saldo($e['l1'], $e['id_a']), 'A: L1 20.');
        $this->assertEquals(50.0, $this->saldo($e['l2'], $e['id_a']), 'A: L2 50.');
        $this->assertEquals(150.0, $this->stock_o_cero($e['cucurucho'], $e['id_a']), 'A: cucurucho 150.');
        $this->assertEquals(0.0, $this->stock_o_cero($e['chocolate'], $e['id_b']), 'B todavía no recibió nada.');
        $this->assertEquals(0.0, $this->stock_o_cero($e['cucurucho'], $e['id_b']));
        $this->assertEquals(70.0, $this->stock($e['chocolate']), 'Mientras viaja, el stock total es menor (lo en camino no está en ningún depósito).');
        $this->assert_invariante($e['chocolate'], $e['id_a']);

        $salidas = $this->movimientos_de_transferencia($id, self::CONCEPTO_ENVIO);

        $this->assertCount(2, $salidas, 'Un movimiento "Envio a otra unidad" por artículo.');
        $this->assertEquals([$e['chocolate']->id => -100.0, $e['cucurucho']->id => -150.0], $this->cantidades_por_articulo($id, self::CONCEPTO_ENVIO));

        foreach ($salidas as $salida) {
            $this->assertSame($e['id_a'], (int) $salida->from_address_id, 'La salida es del depósito de origen.');
        }

        $lineas = $this->lineas_de($id);

        $this->assertCount(2, $lineas, 'Dos renglones enviados.');

        $linea_chocolate = $this->linea_de($id, $e['chocolate'], $e['l1']);
        $linea_cucurucho = $this->linea_de($id, $e['cucurucho'], null);

        $this->assertNotNull($linea_chocolate, 'Renglón de chocolate con el lote L1.');
        $this->assertEquals(100.0, (float) $linea_chocolate->sent_amount);
        $this->assertEquals(1000.0, (float) $linea_chocolate->unit_cost, 'Costo del lote L1.');

        $this->assertNotNull($linea_cucurucho, 'Renglón de cucurucho sin lote.');
        $this->assertEquals(150.0, (float) $linea_cucurucho->sent_amount);
        $this->assertEquals(50.0, (float) $linea_cucurucho->unit_cost, 'Sin lote, el costo del artículo.');

        $this->assertEquals([$e['chocolate']->id.':'.$e['l1'] => 100.0, $e['cucurucho']->id.':0' => 150.0], $this->en_camino(), 'Lo enviado queda "en camino".');
    }

    /**
     * El detalle (`GET api/unit-transfers/{id}`) trae los renglones con las claves que usa la pantalla.
     *
     * @test
     */
    public function test_detalle_con_renglones()
    {
        $e = $this->escenario();
        $this->assert_esquema_transferencias();

        $id = $this->transferencia_enviada($e);

        $respuesta = $this->getJson('api/unit-transfers/'.$id);

        $respuesta->assertStatus(200);

        $this->assertSame($id, (int) $respuesta->json('model.id'));
        $this->assertSame('en_transito', $respuesta->json('model.transfer_status'));
        $this->assertSame(1, (int) $respuesta->json('model.shipping_note_number'));

        $lineas = $respuesta->json('model.lines');

        $this->assertCount(2, $lineas);

        $chocolate = null;

        foreach ($lineas as $linea) {

            foreach (['id', 'article_id', 'article_name', 'article_variant_id', 'article_lot_id', 'lot_code', 'expiration_date', 'sent_amount', 'received_amount', 'missing_amount', 'unit_cost'] as $clave) {
                $this->assertArrayHasKey($clave, $linea, 'El renglón del detalle trae '.$clave.'.');
            }

            if ((int) $linea['article_id'] === (int) $e['chocolate']->id) {
                $chocolate = $linea;
            }
        }

        $this->assertNotNull($chocolate, 'El detalle trae el renglón de chocolate.');
        $this->assertSame('Base helado chocolate', $chocolate['article_name']);
        $this->assertSame('L1', $chocolate['lot_code']);
        $this->assertSame('2027-03-10', substr((string) $chocolate['expiration_date'], 0, 10));
        $this->assertEquals(100.0, (float) $chocolate['sent_amount']);
        $this->assertEquals(0.0, (float) $chocolate['missing_amount']);
    }

    /**
     * CA3: envio por FEFO. Chocolate 130 sin lotes sale L1 120 (costo 1000) y L2 10 (costo 1200): dos renglones; A queda L1 0 y L2 40.
     *
     * @test
     */
    public function test_envio_por_fefo_parte_en_dos_lineas()
    {
        $e = $this->escenario();
        $this->assert_esquema_transferencias();

        $id = $this->crear_pedido($e);

        $this->enviar($id, [[$e['chocolate'], 130], [$e['cucurucho'], 0]])->assertStatus(200);

        $this->assertSame('en_transito', $this->transferencia($id)->transfer_status);

        $l1 = $this->linea_de($id, $e['chocolate'], $e['l1']);
        $l2 = $this->linea_de($id, $e['chocolate'], $e['l2']);

        $this->assertNotNull($l1, 'FEFO: renglón del lote que vence primero.');
        $this->assertNotNull($l2, 'FEFO: renglón del segundo lote.');
        $this->assertEquals(120.0, (float) $l1->sent_amount);
        $this->assertEquals(1000.0, (float) $l1->unit_cost);
        $this->assertEquals(10.0, (float) $l2->sent_amount);
        $this->assertEquals(1200.0, (float) $l2->unit_cost);

        $this->assertEquals(0.0, $this->saldo($e['l1'], $e['id_a']), 'A: L1 queda en 0.');
        $this->assertEquals(40.0, $this->saldo($e['l2'], $e['id_a']), 'A: L2 queda en 40.');
        $this->assertEquals(40.0, $this->stock_o_cero($e['chocolate'], $e['id_a']));
        $this->assertEquals(300.0, $this->stock_o_cero($e['cucurucho'], $e['id_a']), 'Lo que no se envió no se toca.');
        $this->assert_invariante($e['chocolate'], $e['id_a']);
    }

    /**
     * CA3: el numero de remito de salida es correlativo por dueño: el segundo envio del mismo dueño es el 2 y el primero de otro
     * dueño es el 1.
     *
     * @test
     */
    public function test_numeracion_por_duenio()
    {
        $e = $this->escenario();
        $this->assert_esquema_transferencias();

        $primero = $this->crear_pedido($e);
        $this->enviar($primero, [[$e['chocolate'], 100, [[$e['l1'], 100]]]])->assertStatus(200);

        $segundo = $this->crear_pedido($e, [[$e['cucurucho'], 20]]);
        $this->enviar($segundo, [[$e['cucurucho'], 20]])->assertStatus(200);

        $this->assertSame(1, (int) $this->transferencia($primero)->shipping_note_number);
        $this->assertSame(2, (int) $this->transferencia($segundo)->shipping_note_number, 'El segundo envío del mismo dueño es el 2.');

        /* Otro dueño: su primer envío es el 1. El stock de partida se siembra directo (no es lo que se mide). */
        $otro = $this->otro_duenio();
        $this->dar_extension_multiempresa($otro);

        $origen = $this->crear_sucursal('Depósito ajeno origen', $otro->id);
        $destino = $this->crear_sucursal('Depósito ajeno destino', $otro->id);
        $ajeno = Article::create(['name' => 'Articulo ajeno', 'user_id' => $otro->id, 'cost' => 10, 'stock' => 20]);

        DB::table('address_article')->insert(['article_id' => $ajeno->id, 'address_id' => $origen->id, 'amount' => 20]);

        $this->actuar_como($otro);

        $respuesta = $this->postJson('api/unit-transfers', $this->payload_pedido($origen, $destino, [[$ajeno, 5]]));
        $respuesta->assertStatus(201);

        $ajeno_id = (int) $respuesta->json('model.id');

        $this->enviar($ajeno_id, [[$ajeno, 5]])->assertStatus(200);

        $this->assertSame(1, (int) $this->transferencia($ajeno_id)->shipping_note_number, 'La numeración es por dueño: el primer envío del otro dueño es el 1.');
    }
}
