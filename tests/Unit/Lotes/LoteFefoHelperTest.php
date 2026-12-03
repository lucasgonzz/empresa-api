<?php

namespace Tests\Unit\Lotes;

use App\Http\Controllers\Helpers\lotes\LoteFefoHelper;
use Tests\Feature\Lotes\LotesTestCase;

/**
 * Lotes y vencimientos (a1) - reparto FEFO (`LoteFefoHelper::proponer`).
 *
 * Cubre CA17. El helper calcula el reparto sin escribir nada, pero lee los saldos de los lotes del
 * articulo en el deposito, asi que el test los siembra en la base de testing (misma base y mismos
 * guards que el resto de las suites de lotes: por eso extiende `LotesTestCase`).
 *
 * Contrato de `proponer($article_id, $address_id, $amount)`: devuelve
 * `['partes' => [['article_lot_id' => int, 'amount' => float], ...], 'faltante' => float]`, las partes
 * en el orden en que se consumen y el faltante en 0 cuando los lotes alcanzan.
 *
 * Orden FEFO: primero "Sin identificar", despues por vencimiento ascendente (los lotes sin
 * vencimiento al final) y por id.
 *
 * IMPORTANTE (PHP 7.4): sin match, str_contains, nullsafe (?->), argumentos nombrados, union
 * types, promocion de constructor, readonly, enum ni #[...].
 */
class LoteFefoHelperTest extends LotesTestCase
{
    /**
     * Convierte las partes propuestas en `[article_lot_id => cantidad]` conservando el orden.
     *
     * @param array $propuesta
     * @return array
     */
    protected function partes_por_lote($propuesta)
    {
        $partes = [];

        foreach ($propuesta['partes'] as $parte) {
            $partes[(int) $parte['article_lot_id']] = (float) $parte['amount'];
        }

        return $partes;
    }

    /**
     * CA17: Sin identificar 5, L1 (vence 10/1) 30, L2 (vence 10/2) 50 y L3 (sin vencimiento) 10.
     * Pedido 60 -> [SinId 5, L1 30, L2 25]. Pedido 100 -> [5, 30, 50, L3 10] y faltante 5.
     *
     * @group lotes
     * @test
     */
    public function test_reparto_fefo()
    {
        $a = $this->sucursal();

        /* Insertados en desorden a proposito: el orden sale del vencimiento, no del id. */
        list($azucar, $lotes) = $this->articulo_con_lotes('zz Azucar lotes fefo puro', [
            ['code' => 'L3', 'vence' => null, 'saldos' => [$a->id => 10]],
            ['code' => 'L2', 'vence' => '2027-02-10', 'saldos' => [$a->id => 50]],
            ['code' => 'L1', 'vence' => '2027-01-10', 'saldos' => [$a->id => 30]],
            ['code' => 'SIN', 'vence' => null, 'saldos' => [$a->id => 5], 'sin_identificar' => true],
        ]);

        /* Pedido 60: alcanza con los tres primeros. */
        $propuesta = LoteFefoHelper::proponer($azucar->id, $a->id, 60);

        $this->assertEquals(
            [$lotes['SIN'] => 5.0, $lotes['L1'] => 30.0, $lotes['L2'] => 25.0],
            $this->partes_por_lote($propuesta),
            'Pedido 60.'
        );
        $this->assertEquals(
            [$lotes['SIN'], $lotes['L1'], $lotes['L2']],
            array_keys($this->partes_por_lote($propuesta)),
            'El orden de consumo es Sin identificar, L1, L2.'
        );
        $this->assertEquals(0.0, (float) $propuesta['faltante'], 'Pedido 60: no falta nada.');

        /* Pedido 100: se agotan todos, L3 (sin vencimiento) al final, y faltan 5. */
        $propuesta = LoteFefoHelper::proponer($azucar->id, $a->id, 100);

        $this->assertEquals(
            [$lotes['SIN'] => 5.0, $lotes['L1'] => 30.0, $lotes['L2'] => 50.0, $lotes['L3'] => 10.0],
            $this->partes_por_lote($propuesta),
            'Pedido 100.'
        );
        $this->assertEquals(
            [$lotes['SIN'], $lotes['L1'], $lotes['L2'], $lotes['L3']],
            array_keys($this->partes_por_lote($propuesta)),
            'El lote sin vencimiento va al final.'
        );
        $this->assertEquals(5.0, (float) $propuesta['faltante'], 'Pedido 100: faltan 5.');
    }
}
