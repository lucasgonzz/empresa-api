<?php

namespace Tests\Feature\Lotes;

use App\Models\StockMovement;

/**
 * Lotes y vencimientos (a1) - baja de un lote vencido y filtros de vencimiento.
 *
 * Cubre CA10 (la baja saca el saldo del deposito con el concepto "Baja de lote", y un doble clic no
 * mueve dos veces) y CA11 (los filtros vencidos / por vencer / todos, y que un lote sin saldo no
 * aparece salvo `con_saldo=0`).
 *
 * Contrato del listado `GET api/article-lots`: la respuesta trae `models` como paginador de
 * Laravel (`models.data` con una fila por lote, cada una con `id` y `code`, y `models.total`).
 *
 * IMPORTANTE (PHP 7.4): sin match, str_contains, nullsafe (?->), argumentos nombrados, union
 * types, promocion de constructor, readonly, enum ni #[...].
 */
class Baja_de_lote_y_vencimientos_Test extends LotesTestCase
{
    /**
     * Codigos de los lotes que devuelve un listado, ordenados para comparar.
     *
     * @param \Illuminate\Testing\TestResponse $respuesta
     * @return array
     */
    protected function codigos($respuesta)
    {
        $codigos = [];

        foreach ($respuesta->json('models.data') as $fila) {
            $codigos[] = $fila['code'];
        }

        sort($codigos);

        return $codigos;
    }

    /**
     * CA10: L1 vencido (2026-12-20) con 12 en A. La baja deja el lote en 0, crea un movimiento
     * "Baja de lote" por -12 y baja el stock de A en 12. Repetir devuelve 200 sin movimiento nuevo.
     *
     * @group lotes
     * @test
     */
    public function test_baja_de_lote_vencido_y_doble_clic()
    {
        $a = $this->sucursal();

        list($azucar, $lotes) = $this->articulo_con_lotes('zz Azucar lotes baja', [
            ['code' => 'L1', 'vence' => '2026-12-20', 'saldos' => [$a->id => 12]],
            ['code' => 'L2', 'vence' => '2027-06-01', 'saldos' => [$a->id => 20]],
        ]);

        $this->assertEquals(32.0, $this->stock_en_deposito($azucar, $a->id), 'Precondicion: stock de A.');

        $this->postJson('api/article-lots/'.$lotes['L1'].'/baja', [
            'address_id'   => $a->id,
            'observations' => 'Vencido',
        ])->assertStatus(200);

        $this->assertEquals(0.0, $this->saldo($lotes['L1'], $a->id), 'La baja deja el lote en 0.');
        $this->assertEquals(20.0, $this->saldo($lotes['L2'], $a->id), 'L2 no se toca.');
        $this->assertEquals(20.0, $this->stock_en_deposito($azucar, $a->id), 'El stock de A baja 12.');
        $this->assert_invariante($azucar, $a->id);

        $bajas = StockMovement::where('article_id', $azucar->id)
            ->where('concepto_stock_movement_id', $this->concepto_id('Baja de lote'))
            ->get();

        $this->assertCount(1, $bajas, 'Un movimiento "Baja de lote".');
        $this->assertEquals(-12.0, (float) $bajas[0]->amount);
        $this->assertEquals($a->id, (int) $bajas[0]->from_address_id, 'Sale del deposito elegido.');

        /* Doble clic: 200 y nada se mueve de nuevo. */
        $this->postJson('api/article-lots/'.$lotes['L1'].'/baja', ['address_id' => $a->id])->assertStatus(200);

        $this->assertEquals(
            1,
            StockMovement::where('article_id', $azucar->id)->where('concepto_stock_movement_id', $this->concepto_id('Baja de lote'))->count(),
            'La segunda baja no crea otro movimiento.'
        );
        $this->assertEquals(20.0, $this->stock_en_deposito($azucar, $a->id), 'Ni vuelve a bajar el stock.');
    }

    /**
     * CA11: hoy es 2027-01-01. Lotes con saldo que vencen 2026-12-20, 2027-01-05, 2027-01-25 y
     * 2027-06-01, mas uno sin saldo.
     *
     * @group lotes
     * @test
     */
    public function test_filtros_de_vencimiento()
    {
        $a = $this->sucursal();

        list($azucar, $lotes) = $this->articulo_con_lotes('zz Azucar lotes vencimientos', [
            ['code' => 'V-0', 'vence' => '2026-12-20', 'saldos' => [$a->id => 5]],
            ['code' => 'V-7', 'vence' => '2027-01-05', 'saldos' => [$a->id => 5]],
            ['code' => 'V-30', 'vence' => '2027-01-25', 'saldos' => [$a->id => 5]],
            ['code' => 'V-LEJOS', 'vence' => '2027-06-01', 'saldos' => [$a->id => 5]],
            ['code' => 'V-VACIO', 'vence' => '2027-01-03', 'saldos' => [$a->id => 0]],
        ]);

        $base = 'api/article-lots?article_id='.$azucar->id.'&estado=';

        $this->assertEquals(['V-0'], $this->codigos($this->getJson($base.'vencidos')->assertStatus(200)), 'Vencidos.');
        $this->assertEquals(['V-7'], $this->codigos($this->getJson($base.'por_vencer_7')->assertStatus(200)), 'Vencen en 7 dias.');
        $this->assertEquals(['V-30', 'V-7'], $this->codigos($this->getJson($base.'por_vencer_30')->assertStatus(200)), 'Vencen en 30 dias.');
        $this->assertEquals(
            ['V-0', 'V-30', 'V-7', 'V-LEJOS'],
            $this->codigos($this->getJson($base.'todos')->assertStatus(200)),
            'Todos: el lote sin saldo no aparece.'
        );

        $this->assertEquals(
            ['V-0', 'V-30', 'V-7', 'V-LEJOS', 'V-VACIO'],
            $this->codigos($this->getJson($base.'todos&con_saldo=0')->assertStatus(200)),
            'Con con_saldo=0 aparece tambien el lote sin saldo.'
        );
    }
}
