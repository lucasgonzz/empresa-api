<?php

namespace Tests\Feature\Lotes;

use Illuminate\Support\Facades\DB;

/**
 * Lotes y vencimientos (a1) - consumo FEFO en la venta y reversa por documento.
 *
 * Cubre CA5 (la venta consume primero el lote que vence antes y deja la firma por lote), CA6 (lo
 * que no alcanza queda en "Sin identificar" en negativo) y CA7 (la devolucion y el borrado de la
 * venta devuelven a los lotes que esa venta consumio).
 *
 * Escenario comun: en el deposito A (la sucursal principal, la que usa Vender) L1 con 30 que vence el
 * 2027-01-10 y L2 con 50 que vence el 2027-02-10, sin "Sin identificar".
 *
 * IMPORTANTE (PHP 7.4): sin match, str_contains, nullsafe (?->), argumentos nombrados, union
 * types, promocion de constructor, readonly, enum ni #[...].
 */
class Fefo_en_venta_Test extends LotesTestCase
{
    /**
     * Arma el escenario comun.
     *
     * @param string $nombre
     * @return array  [Article, ['L1' => id, 'L2' => id], Address A]
     */
    protected function escenario($nombre)
    {
        $a = $this->sucursal();

        list($azucar, $lotes) = $this->articulo_con_lotes($nombre, [
            ['code' => 'L1', 'vence' => '2027-01-10', 'saldos' => [$a->id => 30]],
            ['code' => 'L2', 'vence' => '2027-02-10', 'saldos' => [$a->id => 50]],
        ]);

        return [$azucar, $lotes, $a];
    }

    /**
     * CA5: venta de 40 desde A -> L1 = 0, L2 = 40, stock A = 40 y dos filas de firma (-30 y -10).
     *
     * @group lotes
     * @test
     */
    public function test_venta_consume_fefo()
    {
        list($azucar, $lotes, $a) = $this->escenario('zz Azucar lotes fefo');

        $venta = $this->crear_venta([['article' => $azucar, 'amount' => 40, 'price' => 100]]);

        $this->assertEquals(0.0, $this->saldo($lotes['L1'], $a->id), 'L1 (vence antes) se consume entero.');
        $this->assertEquals(40.0, $this->saldo($lotes['L2'], $a->id), 'L2 aporta los 10 que faltaban.');
        $this->assertEquals(40.0, $this->stock_en_deposito($azucar, $a->id), 'Stock de A.');
        $this->assert_invariante($azucar, $a->id);

        $movimientos = $this->movimientos_de_venta($venta, $azucar);

        $this->assertCount(1, $movimientos, 'La venta genera un movimiento de stock.');

        $firma = $this->firma_del_movimiento($movimientos[0]->id);

        $this->assertCount(2, $firma, 'La firma del movimiento tiene dos filas.');
        $this->assertEquals(-30.0, $firma[$lotes['L1']]);
        $this->assertEquals(-10.0, $firma[$lotes['L2']]);
    }

    /**
     * CA6: venta de 100 -> L1 0, L2 0, "Sin identificar" en -20 y stock A en -20 (= suma de lotes).
     *
     * @group lotes
     * @test
     */
    public function test_faltante_queda_en_sin_identificar_negativo()
    {
        list($azucar, $lotes, $a) = $this->escenario('zz Azucar lotes faltante');

        $this->crear_venta([['article' => $azucar, 'amount' => 100, 'price' => 100]]);

        $this->assertEquals(0.0, $this->saldo($lotes['L1'], $a->id));
        $this->assertEquals(0.0, $this->saldo($lotes['L2'], $a->id));

        $sin_identificar = $this->lotes_sin_identificar($azucar);

        $this->assertCount(1, $sin_identificar, 'El faltante crea "Sin identificar".');
        $this->assertEquals(-20.0, $this->saldo($sin_identificar[0]->id, $a->id), 'El faltante queda en negativo.');

        $this->assertEquals(-20.0, $this->stock_en_deposito($azucar, $a->id), 'Stock de A.');
        $this->assert_invariante($azucar, $a->id);
    }

    /**
     * CA7 (a): una nota de credito de 10 sobre la venta de 40 vuelve primero al ULTIMO lote
     * consumido (L2) -> L2 = 50, L1 sigue en 0.
     *
     * @group lotes
     * @test
     */
    public function test_devolucion_vuelve_al_ultimo_lote_consumido()
    {
        list($azucar, $lotes, $a) = $this->escenario('zz Azucar lotes devolucion');

        $venta = $this->crear_venta([['article' => $azucar, 'amount' => 40, 'price' => 100]]);

        $renglon = [
            'is_article'         => true,
            'id'                 => $azucar->id,
            'name'               => $azucar->name,
            'price_vender'       => 100,
            'amount'             => 40,
            'returned_amount'    => 10,
            'unidades_devueltas' => 10,
            'discount'           => null,
            'costo_real'         => $azucar->costo_real,
        ];

        $this->putJson('api/sale/'.$venta->id, $this->payload_venta([$renglon], [
            'id'                       => $venta->id,
            'save_nota_credito'        => 1,
            'nota_credito_description' => 'Devolucion de 10 kilos',
            'returned_items'           => [$renglon],
        ]))->assertStatus(200);

        $this->assertEquals(50.0, $this->saldo($lotes['L2'], $a->id), 'Los 10 devueltos vuelven a L2, el ultimo lote consumido.');
        $this->assertEquals(0.0, $this->saldo($lotes['L1'], $a->id), 'L1 no recibe nada.');
        $this->assertEquals(50.0, $this->stock_en_deposito($azucar, $a->id), 'Stock de A.');
        $this->assert_invariante($azucar, $a->id);
    }

    /**
     * CA7 (b): borrar la venta de 40 restaura los lotes de origen -> L1 = 30, L2 = 50.
     *
     * @group lotes
     * @test
     */
    public function test_borrar_venta_restaura_lotes()
    {
        list($azucar, $lotes, $a) = $this->escenario('zz Azucar lotes borrar venta');

        $venta = $this->crear_venta([['article' => $azucar, 'amount' => 40, 'price' => 100]]);

        $this->assertEquals(0.0, $this->saldo($lotes['L1'], $a->id), 'Precondicion: la venta consumio L1.');

        $this->deleteJson('api/sale/'.$venta->id)->assertStatus(200);

        $this->assertEquals(30.0, $this->saldo($lotes['L1'], $a->id), 'Borrar la venta devuelve L1 a 30.');
        $this->assertEquals(50.0, $this->saldo($lotes['L2'], $a->id), 'Y L2 a 50.');
        $this->assertEquals(80.0, $this->stock_en_deposito($azucar, $a->id), 'Stock de A.');
        $this->assert_invariante($azucar, $a->id);

        $this->assertEquals(
            0,
            DB::table('article_lots')->where('article_id', $azucar->id)->where('is_unidentified', 1)->count(),
            'La reversa no tiene que crear "Sin identificar".'
        );
    }
}
