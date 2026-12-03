<?php

namespace Tests\Feature\Lotes;

/**
 * Lotes y vencimientos (a1) - transferencia entre depositos.
 *
 * Cubre CA8: "Mover stock" de un movimiento de deposito A -> B traslada los MISMOS lotes (el reparto
 * FEFO que sale del origen es el que entra al destino).
 *
 * IMPORTANTE (PHP 7.4): sin match, str_contains, nullsafe (?->), argumentos nombrados, union
 * types, promocion de constructor, readonly, enum ni #[...].
 */
class Transferencia_entre_depositos_con_lotes_Test extends LotesTestCase
{
    /**
     * CA8: A tiene L1 30 (vence antes) y L2 50; B sin lotes. Se transfieren 40 de A a B:
     * A queda L1 0 / L2 40 y B recibe L1 30 / L2 10.
     *
     * @group lotes
     * @test
     */
    public function test_mover_stock_traslada_los_mismos_lotes()
    {
        $a = $this->sucursal();
        $b = $this->segunda_sucursal();

        list($azucar, $lotes) = $this->articulo_con_lotes('zz Azucar lotes transferencia', [
            ['code' => 'L1', 'vence' => '2027-01-10', 'saldos' => [$a->id => 30]],
            ['code' => 'L2', 'vence' => '2027-02-10', 'saldos' => [$a->id => 50]],
        ]);

        $this->transferir($azucar, $a, $b, 40);

        $this->assertEquals(0.0, $this->saldo($lotes['L1'], $a->id), 'A: L1 queda en 0.');
        $this->assertEquals(40.0, $this->saldo($lotes['L2'], $a->id), 'A: L2 queda en 40.');
        $this->assertEquals(30.0, $this->saldo($lotes['L1'], $b->id), 'B: recibe L1 30.');
        $this->assertEquals(10.0, $this->saldo($lotes['L2'], $b->id), 'B: recibe L2 10.');

        $this->assertEquals(40.0, $this->stock_en_deposito($azucar, $a->id), 'address_article de A.');
        $this->assertEquals(40.0, $this->stock_en_deposito($azucar, $b->id), 'address_article de B.');

        $this->assert_invariante($azucar, $a->id);
        $this->assert_invariante($azucar, $b->id);
    }
}
