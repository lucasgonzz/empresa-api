<?php

namespace Tests\Feature\Lotes;

use App\Models\Address;
use Illuminate\Support\Facades\DB;

/**
 * Lotes y vencimientos (a1) - ronda 4 de la revision.
 *
 * Un articulo con lotes que se quedo sin filas en `address_article` (dato anterior a la regla de
 * la ronda 3, o filas borradas al eliminar una sucursal) recibe un ajuste SIN deposito: el stock
 * tiene que pasar primero a la principal y el movimiento terminar ahi, sin perder cantidad ni
 * crear saldos de lotes con address_id NULL. Un articulo sin lotes sigue como siempre.
 *
 * IMPORTANTE: el archivo es PHP 7.4 estricto.
 */
class Movimiento_sin_deposito_en_articulo_con_lotes_Test extends LotesTestCase
{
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
     * Ajuste sin deposito sobre un articulo con lotes y sin filas: -5 y despues -3 sobre stock 10.
     *
     * @group lotes
     * @test
     */
    public function test_ajuste_sin_deposito_en_articulo_con_lotes_sin_filas()
    {
        $principal = Address::principal_de((int) $this->usuario()->id);

        $articulo = $this->crear_articulo('zz Lotes ajuste sin deposito', ['stock' => 10]);

        // Articulo "legado": con lotes prendidos pero sin filas de deposito.
        DB::table('articles')->where('id', $articulo->id)->update(['usa_lotes' => 1]);

        $this->assertEquals(0, $this->cantidad_de_depositos($articulo), 'Parte sin filas de deposito.');

        $this->postJson('api/stock-movement', ['model_id' => $articulo->id, 'amount' => -5])->assertStatus(201);

        $this->assertEquals(5.0, $this->stock($articulo), 'El -5 no se pierde.');
        $this->assertEquals(5.0, $this->stock_en_deposito($articulo, $principal->id), 'La principal tiene 5.');
        $this->assertEquals(5.0, $this->saldo_sin_identificar($articulo, $principal->id), '"Sin identificar" de la principal tiene 5.');
        $this->assertEquals(0, $this->filas_de_lotes_sin_deposito($articulo), 'Ningun saldo sin deposito.');

        $this->postJson('api/stock-movement', ['model_id' => $articulo->id, 'amount' => -3])->assertStatus(201);

        $this->assertEquals(2.0, $this->stock($articulo), 'Despues del -3 quedan 2.');
        $this->assertEquals(2.0, $this->stock_en_deposito($articulo, $principal->id), 'La principal tiene 2.');
        $this->assertEquals(2.0, $this->saldo_sin_identificar($articulo, $principal->id), '"Sin identificar" tiene 2.');
        $this->assertEquals(0, $this->filas_de_lotes_sin_deposito($articulo), 'Ningun saldo sin deposito.');
        $this->assert_invariante($articulo, $principal->id);
    }

    /**
     * El mismo ajuste en un articulo SIN lotes sigue como hoy: stock 5, sin filas de deposito y
     * ninguna fila de lotes.
     *
     * @group lotes
     * @test
     */
    public function test_ajuste_sin_deposito_en_articulo_sin_lotes_no_cambia()
    {
        $articulo = $this->crear_articulo('zz Sin lotes ajuste sin deposito', ['stock' => 10]);

        $this->postJson('api/stock-movement', ['model_id' => $articulo->id, 'amount' => -5])->assertStatus(201);

        $this->assertEquals(5.0, $this->stock($articulo), 'Stock 5.');
        $this->assertEquals(0, $this->cantidad_de_depositos($articulo), 'Sigue sin filas de deposito.');
        $this->assertEquals(0, DB::table('article_lots')->where('article_id', $articulo->id)->count(), 'No hay lotes.');
        $this->assertEquals(0, DB::table('stock_movement_lots')->count(), 'No hay firmas de lotes.');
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
}
