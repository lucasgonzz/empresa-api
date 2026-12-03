<?php

namespace Tests\Feature\Lotes;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

/**
 * Lotes y vencimientos (a1) - comando `lotes:conciliar`.
 *
 * Cubre CA13: cuando una escritura esquiva el motor (una importacion, por ejemplo) y el stock del
 * deposito queda distinto de la suma de los lotes, el comando ajusta la diferencia en "Sin
 * identificar" con motivo 'conciliacion', y es idempotente.
 *
 * IMPORTANTE (PHP 7.4): sin match, str_contains, nullsafe (?->), argumentos nombrados, union
 * types, promocion de constructor, readonly, enum ni #[...].
 */
class Conciliacion_de_lotes_Test extends LotesTestCase
{
    /**
     * CA13: A con L1 = 40. Se fuerza address_article de A a 45 por SQL; la conciliacion suma +5 a
     * "Sin identificar", la suma de lotes queda en 45 y una segunda corrida no agrega filas.
     *
     * @group lotes
     * @test
     */
    public function test_conciliar_ajusta_sin_identificar_e_idempotente()
    {
        $a = $this->sucursal();

        list($azucar, $lotes) = $this->articulo_con_lotes('zz Azucar lotes conciliar', [
            ['code' => 'L1', 'vence' => '2027-03-01', 'saldos' => [$a->id => 40]],
        ]);

        /* Simula una importacion: toca el stock del deposito sin pasar por el motor. */
        DB::table('address_article')->where('article_id', $azucar->id)->where('address_id', $a->id)->update(['amount' => 45]);

        Artisan::call('lotes:conciliar');

        $sin_identificar = $this->lotes_sin_identificar($azucar);

        $this->assertCount(1, $sin_identificar, 'La conciliacion crea "Sin identificar".');
        $this->assertEquals(5.0, $this->saldo($sin_identificar[0]->id, $a->id), 'Sin identificar recibe la diferencia.');
        $this->assertEquals(40.0, $this->saldo($lotes['L1'], $a->id), 'L1 no se toca.');
        $this->assertEquals(45.0, $this->suma_de_lotes($azucar, $a->id), 'La suma de lotes alcanza el stock.');

        $this->assertEquals(
            1,
            DB::table('stock_movement_lots')->where('article_lot_id', $sin_identificar[0]->id)->where('motivo', 'conciliacion')->count(),
            'Una fila de firma con motivo "conciliacion".'
        );

        /* Segunda corrida: nada nuevo. */
        Artisan::call('lotes:conciliar');

        $this->assertEquals(45.0, $this->suma_de_lotes($azucar, $a->id));
        $this->assertEquals(
            1,
            DB::table('stock_movement_lots')->where('article_lot_id', $sin_identificar[0]->id)->where('motivo', 'conciliacion')->count(),
            'Idempotente: la segunda corrida no agrega filas.'
        );
    }
}
