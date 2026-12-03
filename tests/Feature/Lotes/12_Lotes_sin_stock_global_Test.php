<?php

namespace Tests\Feature\Lotes;

use App\Models\Address;
use Illuminate\Support\Facades\DB;

/**
 * Lotes y vencimientos (a1) - ronda 3 de la revision.
 *
 * Regla: un articulo con lotes NUNCA lleva stock global ni saldos de lotes sin deposito
 * (address_id NULL). Al prender los lotes, el stock global del articulo (aunque sea 0 o
 * negativo) se pasa primero a la sucursal principal y recien ahi se siembra "Sin identificar".
 * Un dueño sin ninguna sucursal recibe 422 y no cambia nada. Las compras de un articulo con
 * lotes dejan sus lotes en la principal, y borrarlas los revierte exactos.
 *
 * IMPORTANTE: el archivo es PHP 7.4 estricto.
 */
class Lotes_sin_stock_global_Test extends LotesTestCase
{
    /**
     * Sucursal principal del dueño de testing.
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
     * Cantidad de filas de saldo de lotes sin deposito (address_id NULL) de un articulo.
     *
     * @param \App\Models\Article $articulo
     * @return int
     */
    protected function filas_de_lotes_sin_deposito($articulo)
    {
        return (int) DB::table('article_lot_address')
            ->join('article_lots', 'article_lots.id', '=', 'article_lot_address.article_lot_id')
            ->where('article_lots.article_id', $articulo->id)
            ->whereNull('article_lot_address.address_id')
            ->count();
    }

    /**
     * Saldo de "Sin identificar" de un articulo en un deposito (0 si no hay).
     *
     * @param \App\Models\Article $articulo
     * @param int $address_id
     * @return float
     */
    protected function saldo_sin_identificar($articulo, $address_id)
    {
        $lote = $this->lotes_sin_identificar($articulo)->first();

        return is_null($lote) ? 0.0 : $this->saldo($lote->id, $address_id);
    }

    /**
     * Activar con stock global 50: la principal queda con 50 y "Sin identificar" de la principal con 50.
     *
     * @group lotes
     * @test
     */
    public function test_activar_con_stock_global_lo_pasa_a_la_principal()
    {
        $principal = $this->principal();

        $articulo = $this->crear_articulo('zz Lotes sin global 50', ['stock' => 50]);

        $this->assertEquals(0, $this->cantidad_de_depositos($articulo), 'Parte sin filas de deposito.');

        $this->activar_lotes($articulo, 1)->assertStatus(200);

        $this->assertEquals(50.0, $this->stock_en_deposito($articulo, $principal->id), 'La principal tiene el stock global.');
        $this->assertEquals(50.0, $this->saldo_sin_identificar($articulo, $principal->id), '"Sin identificar" de la principal.');
        $this->assertEquals(0, $this->filas_de_lotes_sin_deposito($articulo), 'Ningun saldo sin deposito.');
        $this->assertEquals(50.0, $this->stock($articulo), 'El stock total no cambia.');
        $this->assert_invariante($articulo, $principal->id);
    }

    /**
     * Activar con stock global negativo (-6): la principal y "Sin identificar" quedan en -6.
     *
     * @group lotes
     * @test
     */
    public function test_activar_con_stock_global_negativo()
    {
        $principal = $this->principal();

        $articulo = $this->crear_articulo('zz Lotes sin global negativo', ['stock' => -6]);

        $this->activar_lotes($articulo, 1)->assertStatus(200);

        $this->assertEquals(-6.0, $this->stock_en_deposito($articulo, $principal->id), 'La principal tiene -6.');
        $this->assertEquals(-6.0, $this->saldo_sin_identificar($articulo, $principal->id), '"Sin identificar" tiene -6.');
        $this->assertEquals(0, $this->filas_de_lotes_sin_deposito($articulo), 'Ningun saldo sin deposito.');
        $this->assertEquals(-6.0, $this->stock($articulo), 'El stock total no cambia.');
        $this->assert_invariante($articulo, $principal->id);
    }

    /**
     * Activar con stock global 0: la principal queda con fila en 0 y no hay saldos sin deposito.
     *
     * @group lotes
     * @test
     */
    public function test_activar_con_stock_global_cero()
    {
        $principal = $this->principal();

        $articulo = $this->crear_articulo('zz Lotes sin global cero', ['stock' => 0]);

        $this->activar_lotes($articulo, 1)->assertStatus(200);

        $this->assertNotNull($this->stock_en_deposito($articulo, $principal->id), 'La principal tiene que tener su fila aunque sea en 0.');
        $this->assertEquals(0.0, $this->stock_en_deposito($articulo, $principal->id), 'La principal tiene fila en 0.');
        $this->assertEquals(0, $this->filas_de_lotes_sin_deposito($articulo), 'Ningun saldo sin deposito.');
        $this->assertEquals(0.0, $this->suma_de_lotes($articulo, $principal->id), 'Los lotes de la principal suman 0.');
        $this->assert_invariante($articulo, $principal->id);
    }

    /**
     * Compra con L1 de 100 a un articulo con lotes (que era global): L1 queda en la principal y no
     * queda nada sin deposito. Despues, borrar la compra deja L1 en 0, "Sin identificar" sin
     * cambios y el stock igual a la suma de los lotes.
     *
     * @group lotes
     * @test
     */
    public function test_compra_con_lote_a_articulo_con_lotes_y_su_borrado()
    {
        $principal = $this->principal();

        $articulo = $this->crear_articulo('zz Lotes sin global compra', ['stock' => 20]);

        $this->activar_lotes($articulo, 1)->assertStatus(200);

        $compra = $this->crear_compra_con($this->payload_compra_de($articulo, $principal, 100, 1350, [
            'lot_code'            => 'L1',
            'lot_expiration_date' => '2027-03-31',
        ]));

        $l1 = $this->lote_id($articulo, 'L1');

        $this->assertNotNull($l1, 'La compra tenia que crear L1.');
        $this->assertEquals(100.0, $this->saldo($l1, $principal->id), 'L1 queda en la principal.');
        $this->assertEquals(20.0, $this->saldo_sin_identificar($articulo, $principal->id), '"Sin identificar" conserva el stock previo.');
        $this->assertEquals(0, $this->filas_de_lotes_sin_deposito($articulo), 'Nada queda sin deposito.');
        $this->assertEquals(120.0, $this->stock_en_deposito($articulo, $principal->id), 'Stock de la principal.');
        $this->assert_invariante($articulo, $principal->id);

        $this->deleteJson('api/provider-order/'.$compra->id)->assertStatus(200);

        $this->assertEquals(0.0, $this->saldo($l1, $principal->id), 'Borrar la compra deja L1 en 0.');
        $this->assertEquals(20.0, $this->saldo_sin_identificar($articulo, $principal->id), '"Sin identificar" no cambia.');
        $this->assertEquals(0, $this->filas_de_lotes_sin_deposito($articulo), 'Nada queda sin deposito.');
        $this->assertEquals(20.0, $this->stock($articulo), 'El stock vuelve a lo que habia.');
        $this->assertEquals($this->stock($articulo), $this->suma_de_lotes($articulo, $principal->id), 'Stock = suma de lotes.');
        $this->assert_invariante($articulo, $principal->id);
    }

    /**
     * Un dueño sin ninguna sucursal que prende lotes en un articulo global recibe 422 con un
     * mensaje claro y no cambia nada (ni usa_lotes, ni lotes, ni filas de deposito).
     *
     * @group lotes
     * @test
     */
    public function test_activar_sin_ninguna_sucursal_responde_422_y_no_cambia_nada()
    {
        $articulo = $this->crear_articulo('zz Lotes sin sucursal', ['stock' => 30]);

        // El dueño queda sin sucursales (la transaccion del test lo revierte).
        Address::where('user_id', $this->usuario()->id)->delete();

        $this->assertEquals(0, Address::sucursales_de((int) $this->usuario()->id)->count(), 'El dueño no tiene sucursales.');

        $respuesta = $this->activar_lotes($articulo, 1);

        $respuesta->assertStatus(422);

        $this->assertNotEmpty($respuesta->json('message'), 'El 422 trae un mensaje.');
        $this->assertStringContainsString('sucursal', mb_strtolower((string) $respuesta->json('message')));

        $this->assertEquals(0, (int) DB::table('articles')->where('id', $articulo->id)->value('usa_lotes'), 'usa_lotes sigue en 0.');
        $this->assertEquals(0, DB::table('article_lots')->where('article_id', $articulo->id)->count(), 'No se creo ningun lote.');
        $this->assertEquals(0, $this->cantidad_de_depositos($articulo), 'No se abrio ningun deposito.');
        $this->assertEquals(30.0, $this->stock($articulo), 'El stock no cambia.');
    }
}
