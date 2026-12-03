<?php

namespace Tests\Feature\Lotes;

use App\Models\ArticleVariant;
use Illuminate\Support\Facades\DB;

/**
 * Lotes y vencimientos (a1) - activacion de "Controla lotes y vencimientos" en un articulo.
 *
 * Cubre CA1 (activar con stock previo: un lote "Sin identificar" por deposito con su saldo, e
 * idempotente) y CA2 (los articulos con variantes no pueden llevar lotes todavia).
 *
 * IMPORTANTE (PHP 7.4): sin match, str_contains, nullsafe (?->), argumentos nombrados, union
 * types, promocion de constructor, readonly, enum ni #[...].
 */
class Activar_lotes_en_articulo_Test extends LotesTestCase
{
    /**
     * CA1: Azucar con 50 en A y 20 en B. Al activar queda un lote "Sin identificar" con 50 y 20,
     * dos filas de firma con motivo 'activacion', y una segunda llamada no duplica nada.
     *
     * @group lotes
     * @test
     */
    public function test_activar_crea_sin_identificar_por_deposito_e_idempotente()
    {
        $a = $this->sucursal();
        $b = $this->segunda_sucursal();

        $azucar = $this->articulo_con_stock('zz Azucar lotes activar', [$a->id => 50, $b->id => 20]);

        $this->activar_lotes($azucar, 1)->assertStatus(200);

        $this->assertEquals(1, (int) DB::table('articles')->where('id', $azucar->id)->value('usa_lotes'), 'usa_lotes tiene que quedar en 1.');

        $sin_identificar = $this->lotes_sin_identificar($azucar);

        $this->assertCount(1, $sin_identificar, 'Tiene que haber UN lote "Sin identificar".');

        $lote_id = (int) $sin_identificar[0]->id;

        $this->assertEquals(50.0, $this->saldo($lote_id, $a->id), 'Saldo de "Sin identificar" en A.');
        $this->assertEquals(20.0, $this->saldo($lote_id, $b->id), 'Saldo de "Sin identificar" en B.');

        $this->assertEquals(
            2,
            DB::table('stock_movement_lots')->where('article_lot_id', $lote_id)->where('motivo', 'activacion')->count(),
            'Dos filas de firma con motivo "activacion" (una por deposito).'
        );

        /* Segunda llamada: idempotente. */
        $this->activar_lotes($azucar, 1)->assertStatus(200);

        $sin_identificar = $this->lotes_sin_identificar($azucar);

        $this->assertCount(1, $sin_identificar, 'Activar dos veces no puede crear un segundo "Sin identificar".');
        $this->assertEquals(50.0, $this->saldo($lote_id, $a->id));
        $this->assertEquals(20.0, $this->saldo($lote_id, $b->id));
        $this->assertEquals(
            2,
            DB::table('stock_movement_lots')->where('article_lot_id', $lote_id)->where('motivo', 'activacion')->count(),
            'La segunda llamada no suma filas de activacion.'
        );
    }

    /**
     * CA2: un articulo con variantes devuelve 422 con el mensaje pedido y queda con usa_lotes = 0.
     *
     * @group lotes
     * @test
     */
    public function test_articulo_con_variantes_no_activa()
    {
        $articulo = $this->crear_articulo('zz Remera lotes variantes', ['stock' => 0]);

        ArticleVariant::create([
            'article_id'          => $articulo->id,
            'variant_description' => 'Rojo S',
            'oculta'              => false,
        ]);

        $respuesta = $this->activar_lotes($articulo, 1);

        $respuesta->assertStatus(422);
        $respuesta->assertJson(['message' => 'Los artículos con variantes todavía no pueden llevar lotes']);

        $this->assertEquals(0, (int) DB::table('articles')->where('id', $articulo->id)->value('usa_lotes'), 'usa_lotes sigue en 0.');
    }
}
