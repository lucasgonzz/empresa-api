<?php

namespace Tests\Feature\Lotes;

/**
 * Lotes y vencimientos (a1) - ajuste manual de stock con lote (`POST api/stock-movement`).
 *
 * Cubre CA9: egreso eligiendo el lote, ingreso con un lote nuevo, y que sin `lots` el movimiento
 * deja el mismo stock que hoy (el egreso sale por FEFO).
 *
 * Escenario comun: A con L1 30 (vence 2027-01-10) y L2 50 (vence 2027-02-10).
 *
 * IMPORTANTE (PHP 7.4): sin match, str_contains, nullsafe (?->), argumentos nombrados, union
 * types, promocion de constructor, readonly, enum ni #[...].
 */
class Ajuste_manual_con_lote_Test extends LotesTestCase
{
    /**
     * @param string $nombre
     * @param bool $con_lotes  false = articulo gemelo sin lotes (para comparar contra "hoy").
     * @return array  [Article, ids de lotes, Address A]
     */
    protected function escenario($nombre, $con_lotes = true)
    {
        $a = $this->sucursal();

        if (!$con_lotes) {
            return [$this->articulo_con_stock($nombre, [$a->id => 80]), [], $a];
        }

        list($azucar, $lotes) = $this->articulo_con_lotes($nombre, [
            ['code' => 'L1', 'vence' => '2027-01-10', 'saldos' => [$a->id => 30]],
            ['code' => 'L2', 'vence' => '2027-02-10', 'saldos' => [$a->id => 50]],
        ]);

        return [$azucar, $lotes, $a];
    }

    /**
     * CA9 (egreso): -5 desde A eligiendo L2 -> L2 45 y L1 sigue en 30.
     *
     * @group lotes
     * @test
     */
    public function test_egreso_con_lote_elegido()
    {
        list($azucar, $lotes, $a) = $this->escenario('zz Azucar lotes ajuste egreso');

        $this->postJson('api/stock-movement', [
            'model_id'        => $azucar->id,
            'amount'          => -5,
            'from_address_id' => $a->id,
            'lots'            => [['article_lot_id' => $lotes['L2'], 'amount' => -5]],
        ])->assertStatus(201);

        $this->assertEquals(45.0, $this->saldo($lotes['L2'], $a->id), 'El egreso sale del lote elegido.');
        $this->assertEquals(30.0, $this->saldo($lotes['L1'], $a->id), 'L1 no se toca aunque venza antes.');
        $this->assertEquals(75.0, $this->stock_en_deposito($azucar, $a->id), 'Stock de A.');
        $this->assert_invariante($azucar, $a->id);
    }

    /**
     * CA9 (ingreso): +12 con un lote nuevo 'L3' que vence el 2027-05-01 -> el lote existe con 12 en A.
     *
     * @group lotes
     * @test
     */
    public function test_ingreso_con_lote_nuevo()
    {
        list($azucar, $lotes, $a) = $this->escenario('zz Azucar lotes ajuste ingreso');

        $this->postJson('api/stock-movement', [
            'model_id'      => $azucar->id,
            'amount'        => 12,
            'to_address_id' => $a->id,
            'lots'          => [['code' => 'L3', 'expiration_date' => '2027-05-01', 'amount' => 12]],
        ])->assertStatus(201);

        $l3 = $this->lote_id($azucar, 'L3');

        $this->assertNotNull($l3, 'El ingreso tenia que crear el lote L3.');
        $this->assertEquals('2027-05-01', substr((string) $this->lote($l3)->expiration_date, 0, 10));
        $this->assertEquals(12.0, $this->saldo($l3, $a->id), 'L3 tiene 12 en A.');
        $this->assertEquals(92.0, $this->stock_en_deposito($azucar, $a->id), 'Stock de A.');
        $this->assert_invariante($azucar, $a->id);
    }

    /**
     * CA9 (sin lots): el mismo egreso de -5 sin `lots` deja el mismo stock que en un articulo gemelo
     * sin lotes, y sale por FEFO (L1 queda en 25).
     *
     * @group lotes
     * @test
     */
    public function test_sin_lots_igual_que_hoy()
    {
        list($gemelo, $sin_lotes, $a) = $this->escenario('zz Azucar lotes ajuste gemelo', false);
        list($azucar, $lotes) = $this->escenario('zz Azucar lotes ajuste sin lots');

        $this->postJson('api/stock-movement', [
            'model_id'        => $gemelo->id,
            'amount'          => -5,
            'from_address_id' => $a->id,
        ])->assertStatus(201);

        $this->postJson('api/stock-movement', [
            'model_id'        => $azucar->id,
            'amount'          => -5,
            'from_address_id' => $a->id,
        ])->assertStatus(201);

        $this->assertEquals(
            $this->stock_en_deposito($gemelo, $a->id),
            $this->stock_en_deposito($azucar, $a->id),
            'Sin `lots`, el stock queda igual que en un articulo sin lotes.'
        );
        $this->assertEquals($this->stock($gemelo), $this->stock($azucar), 'El stock global tambien.');

        $this->assertEquals(25.0, $this->saldo($lotes['L1'], $a->id), 'Sin `lots` el egreso sale por FEFO: del lote que vence antes.');
        $this->assertEquals(50.0, $this->saldo($lotes['L2'], $a->id));
        $this->assert_invariante($azucar, $a->id);
    }
}
