<?php

namespace Tests\Feature\Lotes;

use App\Models\Address;
use App\Models\ArticleVariant;
use Illuminate\Support\Facades\DB;

/**
 * Lotes y vencimientos (a1) - ronda 2 de la revision.
 *
 * Cubre tres hallazgos de la revision 1:
 *  - H1: un articulo con stock GLOBAL (sin depositos) que activa lotes y despues recibe su primer
 *    movimiento por sucursal: el motor de stock pasa el stock global a la principal
 *    ("Creacion de deposito" con `sin_materializar`) y los saldos de lotes sin deposito
 *    (address_id NULL) tienen que viajar con el, sin duplicarse como "Sin identificar".
 *  - H2: dos compras que reusan el codigo de lote: borrar o editar la segunda tiene que revertir
 *    SU cantidad, no la de la primera.
 *  - H3: `PUT article-lots/article/{id}/usa-lotes` con solo `vida_util_dias` no apaga los lotes, y
 *    una respuesta 422 no guarda nada.
 *
 * IMPORTANTE: el archivo es PHP 7.4 estricto (nada de sintaxis de PHP 8).
 */
class Lotes_en_stock_global_y_compras_repetidas_Test extends LotesTestCase
{
    /**
     * Sucursal principal del dueño de testing (la que recibe el stock global al materializar).
     *
     * @return \App\Models\Address
     */
    protected function principal()
    {
        $principal = Address::principal_de((int) $this->usuario()->id);

        $this->assertNotNull($principal, 'El fixture tiene que tener sucursal principal.');

        return $principal;
    }

    /**
     * Suma de los saldos de TODOS los lotes de un articulo que no tienen deposito (address_id NULL).
     *
     * @param \App\Models\Article $articulo
     * @return float
     */
    protected function suma_sin_deposito($articulo)
    {
        return (float) DB::table('article_lot_address')
            ->join('article_lots', 'article_lots.id', '=', 'article_lot_address.article_lot_id')
            ->where('article_lots.article_id', $articulo->id)
            ->whereNull('article_lot_address.address_id')
            ->sum('article_lot_address.amount');
    }

    /**
     * Saldo del lote "Sin identificar" de un articulo en un deposito (0 si no hay).
     *
     * @param \App\Models\Article $articulo
     * @param int|null $address_id
     * @return float
     */
    protected function saldo_sin_identificar($articulo, $address_id)
    {
        $lote = $this->lotes_sin_identificar($articulo)->first();

        return is_null($lote) ? 0.0 : $this->saldo($lote->id, $address_id);
    }

    /**
     * H1 caso 1: Azucar con stock global 50, activa lotes y recibe +12 en la principal con lote L3.
     * El stock de la principal queda 62 y la suma de sus lotes 62 (50 en "Sin identificar" + 12 en
     * L3); no queda nada colgado sin deposito.
     *
     * @group lotes
     * @test
     */
    public function test_stock_global_con_lotes_pasa_a_la_principal_sin_duplicarse()
    {
        $principal = $this->principal();

        $azucar = $this->crear_articulo('zz Azucar lotes global ingreso', ['stock' => 50]);

        $this->activar_lotes($azucar, 1)->assertStatus(200);

        // Desde la ronda 3 la activacion pasa el stock global a la principal: el saldo nace ahi, no en address NULL.
        $this->assertEquals(50.0, $this->saldo_sin_identificar($azucar, $principal->id), 'Activar siembra el global en la principal.');

        $this->postJson('api/stock-movement', [
            'model_id'      => $azucar->id,
            'amount'        => 12,
            'to_address_id' => $principal->id,
            'lots'          => [['code' => 'L3', 'expiration_date' => '2027-05-01', 'amount' => 12]],
        ])->assertStatus(201);

        $l3 = $this->lote_id($azucar, 'L3');

        $this->assertEquals(62.0, $this->stock_en_deposito($azucar, $principal->id), 'Stock de la principal.');
        $this->assertEquals(62.0, $this->suma_de_lotes($azucar, $principal->id), 'Suma de lotes de la principal.');
        $this->assertEquals(12.0, $this->saldo($l3, $principal->id), 'L3 tiene lo que ingreso.');
        $this->assertEquals(50.0, $this->saldo_sin_identificar($azucar, $principal->id), 'El global viaja a "Sin identificar" de la principal.');
        $this->assertEquals(0.0, $this->suma_sin_deposito($azucar), 'Nada queda colgado sin deposito.');
        $this->assert_invariante($azucar, $principal->id);
    }

    /**
     * H1 caso 2: Azucar global con 20 y lotes activos; una compra de 100 con lote L1 (sin deposito
     * elegido, va al global). Despues un ingreso de 5 en la principal materializa el stock: L1 tiene
     * que quedar en la principal con 100 y nada puede quedar sin deposito.
     *
     * @group lotes
     * @test
     */
    public function test_lote_comprado_a_un_articulo_global_viaja_a_la_principal()
    {
        $principal = $this->principal();

        $azucar = $this->crear_articulo('zz Azucar lotes global compra', ['stock' => 20]);

        $this->activar_lotes($azucar, 1)->assertStatus(200);

        // Compra recibida en la principal: si el motor la materializa, el global ya viajo ahi.
        $this->crear_compra_con($this->payload_compra_de($azucar, $principal, 100, 1350, [
            'lot_code'            => 'L1',
            'lot_expiration_date' => '2027-03-31',
        ]));

        $this->postJson('api/stock-movement', [
            'model_id'      => $azucar->id,
            'amount'        => 5,
            'to_address_id' => $principal->id,
        ])->assertStatus(201);

        $l1 = $this->lote_id($azucar, 'L1');

        $this->assertNotNull($l1, 'La compra tenia que crear L1.');
        $this->assertEquals(100.0, $this->saldo($l1, $principal->id), 'L1 queda en la principal con 100.');
        $this->assertEquals(0.0, $this->saldo($l1, null), 'L1 no queda sin deposito.');
        $this->assertEquals(0.0, $this->suma_sin_deposito($azucar), 'Nada queda colgado sin deposito.');
        $this->assertEquals(125.0, $this->stock_en_deposito($azucar, $principal->id), 'Stock de la principal: 20 + 100 + 5.');
        $this->assert_invariante($azucar, $principal->id);
    }

    /**
     * H2 (borrar): compra 1 con L1 de 100 y compra 2 con L1 de 50 (mismo codigo, se reusa el lote).
     * Borrar la compra 2 deja L1 en 100, "Sin identificar" en 0 y el stock en 100.
     *
     * @group lotes
     * @test
     */
    public function test_borrar_la_segunda_compra_con_el_mismo_lote_revierte_solo_lo_suyo()
    {
        $a = $this->sucursal();

        $azucar = $this->crear_articulo('zz Azucar lotes compra repetida borrar', ['stock' => 0]);

        $this->activar_lotes($azucar, 1)->assertStatus(200);

        $this->crear_compra_con($this->payload_compra_de($azucar, $a, 100, 1350, ['lot_code' => 'L1']));

        $compra_2 = $this->crear_compra_con($this->payload_compra_de($azucar, $a, 50, 1350, ['lot_code' => 'L1']));

        $l1 = $this->lote_id($azucar, 'L1');

        $this->assertEquals(150.0, $this->saldo($l1, $a->id), 'Las dos compras suman en el mismo lote.');

        $this->deleteJson('api/provider-order/'.$compra_2->id)->assertStatus(200);

        $this->assertEquals(100.0, $this->saldo($l1, $a->id), 'Borrar la compra 2 deja L1 en 100.');
        $this->assertEquals(0.0, $this->saldo_sin_identificar($azucar, $a->id), '"Sin identificar" no se toca.');
        $this->assertEquals(100.0, $this->stock_en_deposito($azucar, $a->id), 'Stock de A.');
        $this->assert_invariante($azucar, $a->id);
    }

    /**
     * H2 (editar): sobre las dos compras, editar el recibido de la segunda de 50 a 20 deja L1 en 120
     * (100 de la primera + 20 de la segunda).
     *
     * @group lotes
     * @test
     */
    public function test_editar_el_recibido_de_la_segunda_compra_con_el_mismo_lote()
    {
        $a = $this->sucursal();

        $azucar = $this->crear_articulo('zz Azucar lotes compra repetida editar', ['stock' => 0]);

        $this->activar_lotes($azucar, 1)->assertStatus(200);

        $this->crear_compra_con($this->payload_compra_de($azucar, $a, 100, 1350, ['lot_code' => 'L1']));

        $compra_2 = $this->crear_compra_con($this->payload_compra_de($azucar, $a, 50, 1350, ['lot_code' => 'L1']));

        $l1 = $this->lote_id($azucar, 'L1');

        $this->putJson('api/provider-order/'.$compra_2->id, $this->payload_compra_de($azucar, $a, 20, 1350, ['lot_code' => 'L1']))
            ->assertStatus(200);

        $this->assertEquals(120.0, $this->saldo($l1, $a->id), 'Editar la compra 2 a 20 deja L1 en 120.');
        $this->assertEquals(0.0, $this->saldo_sin_identificar($azucar, $a->id), '"Sin identificar" no se toca.');
        $this->assertEquals(120.0, $this->stock_en_deposito($azucar, $a->id), 'Stock de A.');
        $this->assert_invariante($azucar, $a->id);
    }

    /**
     * H3 (a): llega solo `vida_util_dias`: se guarda y los lotes NO se apagan.
     *
     * @group lotes
     * @test
     */
    public function test_solo_vida_util_no_apaga_los_lotes()
    {
        $a = $this->sucursal();

        list($azucar, $lotes) = $this->articulo_con_lotes('zz Azucar lotes vida util', [
            ['code' => 'L1', 'vence' => '2027-01-10', 'saldos' => [$a->id => 30]],
        ]);

        $this->putJson('api/article-lots/article/'.$azucar->id.'/usa-lotes', ['vida_util_dias' => 90])
            ->assertStatus(200);

        $fila = DB::table('articles')->where('id', $azucar->id)->first();

        $this->assertEquals(1, (int) $fila->usa_lotes, 'Los lotes siguen prendidos.');
        $this->assertEquals(90, (int) $fila->vida_util_dias, 'La vida util se guardo.');
    }

    /**
     * H3 (b): un articulo con variantes que intenta prender lotes recibe 422 y no se guarda
     * ni siquiera la vida util que venia en el mismo pedido.
     *
     * @group lotes
     * @test
     */
    public function test_el_422_por_variantes_no_guarda_la_vida_util()
    {
        $articulo = $this->crear_articulo('zz Remera lotes vida util variantes', ['stock' => 0]);

        ArticleVariant::create([
            'article_id'          => $articulo->id,
            'variant_description' => 'Rojo S',
            'oculta'              => false,
        ]);

        $this->putJson('api/article-lots/article/'.$articulo->id.'/usa-lotes', ['usa_lotes' => 1, 'vida_util_dias' => 90])
            ->assertStatus(422);

        $fila = DB::table('articles')->where('id', $articulo->id)->first();

        $this->assertEquals(0, (int) $fila->usa_lotes, 'usa_lotes sigue en 0.');
        $this->assertNull($fila->vida_util_dias, 'Nada se guarda si la respuesta es 422.');
    }
}
