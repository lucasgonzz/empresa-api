<?php

namespace Tests\Feature\Remitos;

use App\Models\StockMovement;

/**
 * Remitos y entregas (a3a) - anular un remito devuelve la mercaderia (al mismo lote) y reabre el pendiente.
 *
 * Cubre CA10: anular el remito 1 de un articulo con lotes devuelve cada lote lo que habia dado
 * (la firma del movimiento original, invertida); anular dos veces es 422; anular una entrega o una
 * muestra del escenario base repone el stock y el pendiente.
 *
 * IMPORTANTE (PHP 7.4): el codigo tiene que correr en PHP 7.4 (ver RESTRICCIONES.md de la mision).
 */
class Anular_remito_Test extends RemitosTestCase
{
    /**
     * CA10: articulo L (L1 8 y L2 20), venta por remitos de 12, remito 1 de 10 (FEFO: L1 -8, L2 -2) y
     * remito 2 de 2 con L2. Anular el remito 1 -> L1 8, L2 18, stock 26, movimiento
     * 'Anulacion de remito' +10 con `sale_id`, pendiente 10; anular otra vez -> 422.
     *
     * @group remitos
     * @test
     */
    public function test_anular_devuelve_al_lote()
    {
        $d1 = $this->sucursal();

        list($l, $lotes) = $this->articulo_con_lotes('zz Remito lotes anular', [
            ['code' => 'L1', 'vence' => '2027-01-10', 'saldos' => [$d1->id => 8]],
            ['code' => 'L2', 'vence' => '2027-02-10', 'saldos' => [$d1->id => 20]],
        ]);

        $cliente = $this->remitos_cliente('Heladería Sur');

        $venta = $this->venta_por_remitos([[$l, 12, 100]], $cliente);

        $remito_1 = $this->remito_ok($venta, [[$l, 10]]);
        $this->remito_ok($venta, [[$l, 2, [[$lotes['L2'], 2]]]]);

        $this->assertEquals(16.0, $this->saldo($lotes['L2'], $d1->id), 'Precondicion: L2 en 16.');

        $anulado = $this->anular_remito($remito_1['id']);

        $anulado->assertStatus(200);

        $this->assertNotNull($anulado->json('model.annulled_at'), 'La respuesta trae el remito con annulled_at.');
        $this->assertNotNull($this->remito_en_base($remito_1['id'])->annulled_at, 'El remito queda anulado en la base.');

        $this->assertEquals(8.0, $this->saldo($lotes['L1'], $d1->id), 'L1 recupera lo que dio.');
        $this->assertEquals(18.0, $this->saldo($lotes['L2'], $d1->id), 'L2 recupera 2: 16 + 2.');
        $this->assertEquals(26.0, $this->stock_en_deposito($l, $d1->id), 'Stock de L.');
        $this->assert_invariante($l, $d1->id);

        $vueltas = $this->movimientos($l, 'Anulacion de remito');

        $this->assertCount(1, $vueltas, 'Un movimiento de anulacion.');
        $this->assertEquals(10.0, (float) $vueltas[0]->amount);
        $this->assertEquals($venta->id, (int) $vueltas[0]->sale_id, 'La anulacion lleva el sale_id de la venta.');
        $this->assertEquals($d1->id, (int) $vueltas[0]->to_address_id, 'Vuelve al deposito del remito.');
        $this->assertEquals(
            [$lotes['L1'] => 8.0, $lotes['L2'] => 2.0],
            $this->firma_del_movimiento($vueltas[0]->id),
            'La firma de la anulacion es la del remito, invertida.'
        );

        $this->assertEquals(10.0, $this->pendiente_de($venta)[$l->id]['pending'], 'Pendiente de L: 12 pedidos menos los 2 del remito 2.');

        /* Anular otra vez: 422 y nada cambia. */
        $otra_vez = $this->anular_remito($remito_1['id']);

        $otra_vez->assertStatus(422);

        $this->assertEquals('El remito N° 1 ya está anulado', $otra_vez->json('message'));

        $this->assertEquals(26.0, $this->stock_en_deposito($l, $d1->id), 'La segunda anulacion no mueve stock.');
        $this->assertCount(1, $this->movimientos($l, 'Anulacion de remito'), 'Sigue habiendo un solo movimiento de anulacion.');

        /* La trazabilidad cuenta la anulacion. */
        $filas = $this->filas_de_trazabilidad($lotes['L1']);

        $fila = $this->fila_de_trazabilidad($filas, 'anulacion_remito', 1);

        $this->assertNotNull($fila, 'La trazabilidad de L1 trae la anulacion del remito 1.');
        $this->assertEquals(8.0, (float) $fila['amount']);
    }

    /**
     * CA10: en el escenario base, anular el remito 2 (A 4, B 5) deja A en 44 y B en 25 y reabre el
     * pendiente (A 6, B 5).
     *
     * @group remitos
     * @test
     */
    public function test_anular_el_remito_2_del_escenario_base()
    {
        $e = $this->escenario_remitos();

        $venta = $this->venta_por_remitos([
            [$e['a'], 12, 100],
            [$e['b'], 10, 200],
            [$e['c'], 4, 50],
        ], $e['cliente']);

        $this->remito_ok($venta, [[$e['a'], 6], [$e['b'], 5], [$e['c'], 2]]);
        $remito_2 = $this->remito_ok($venta, [[$e['a'], 4], [$e['b'], 5]]);

        $this->anular_remito($remito_2['id'])->assertStatus(200);

        $this->assertEquals(44.0, $this->stock_en_deposito($e['a'], $e['d1']->id), 'Stock de A.');
        $this->assertEquals(25.0, $this->stock_en_deposito($e['b'], $e['d1']->id), 'Stock de B.');
        $this->assertEquals(18.0, $this->stock_en_deposito($e['c'], $e['d1']->id), 'C no se toca: no estaba en el remito 2.');

        $pendiente = $this->pendiente_de($venta);

        $this->assertEquals(6.0, $pendiente[$e['a']->id]['pending'], 'Pendiente de A.');
        $this->assertEquals(5.0, $pendiente[$e['b']->id]['pending'], 'Pendiente de B.');
        $this->assertEquals(2.0, $pendiente[$e['c']->id]['pending'], 'Pendiente de C.');

        $this->assertEquals(3400.0, $this->saldo_del_cliente($e['cliente']), 'Anular no toca la cuenta corriente.');
    }

    /**
     * CA10: anular una muestra devuelve las unidades (A +3).
     *
     * @group remitos
     * @test
     */
    public function test_anular_la_muestra()
    {
        $e = $this->escenario_remitos();

        $muestra = $this->muestra_ok([[$e['a'], 3]], ['client_id' => $e['cliente']->id, 'address_id' => $e['d1']->id]);

        $this->assertEquals(47.0, $this->stock_en_deposito($e['a'], $e['d1']->id), 'Precondicion: la muestra bajo A a 47.');

        $this->anular_remito($muestra['id'])->assertStatus(200);

        $this->assertEquals(50.0, $this->stock_en_deposito($e['a'], $e['d1']->id), 'Anular la muestra repone las 3 unidades.');

        $vueltas = $this->movimientos($e['a'], 'Anulacion de remito');

        $this->assertCount(1, $vueltas);
        $this->assertNull($vueltas[0]->sale_id, 'La muestra no tenia venta.');
        $this->assertEquals(3.0, (float) $vueltas[0]->amount);

        $this->assertEquals(0, StockMovement::where('article_id', $e['a']->id)->whereNotNull('sale_id')->count(), 'Ningun movimiento de venta.');
    }
}
