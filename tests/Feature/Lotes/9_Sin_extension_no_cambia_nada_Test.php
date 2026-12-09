<?php

namespace Tests\Feature\Lotes;

use App\Models\Client;
use Illuminate\Support\Facades\DB;

/**
 * Lotes y vencimientos (a1) - un comercio SIN la extension no ve ni sufre cambios.
 *
 * Cubre CA14 (los endpoints de lotes contestan 403 sin la extension) y CA15 (con `usa_lotes = 0` la
 * venta, la compra, la transferencia y el ajuste manual dejan el mismo stock que siempre y no
 * ejecutan ni una sola SQL que toque las tablas de lotes: cero costo para quien no los usa).
 *
 * IMPORTANTE (PHP 7.4): sin match, str_contains, nullsafe (?->), argumentos nombrados, union
 * types, promocion de constructor, readonly, enum ni #[...].
 */
class Sin_extension_no_cambia_nada_Test extends LotesTestCase
{
    /** Este dueño NO tiene la extension. */
    protected $con_extension = false;

    /**
     * CA14: sin `lotes_vencimientos`, el listado y la activacion devuelven 403.
     *
     * @group lotes
     * @test
     */
    public function test_endpoints_403_sin_extension()
    {
        $azucar = $this->crear_articulo('zz Azucar lotes sin extension', ['stock' => 0]);

        $this->getJson('api/article-lots')->assertStatus(403);

        $this->putJson('api/article-lots/article/'.$azucar->id.'/usa-lotes', ['usa_lotes' => 1])->assertStatus(403);

        $this->assertEquals(0, (int) DB::table('articles')->where('id', $azucar->id)->value('usa_lotes'), 'usa_lotes sigue en 0.');
    }

    /**
     * CA15: articulo con `usa_lotes = 0`. Se hacen una venta, una compra, una transferencia y un
     * ajuste manual por los endpoints reales; el stock queda como siempre y ninguna SQL menciona
     * `article_lot` ni `stock_movement_lots`.
     *
     * @group lotes
     * @test
     */
    public function test_venta_compra_transferencia_y_ajuste_sin_sql_de_lotes()
    {
        $a = $this->sucursal();
        $b = $this->segunda_sucursal();

        $articulo = $this->articulo_con_stock('zz Azucar lotes sin lotes', [$a->id => 100]);

        $this->assertEquals(
            0,
            (int) DB::table('articles')->where('id', $articulo->id)->value('usa_lotes'),
            'Precondicion: el articulo nace con usa_lotes = 0.'
        );

        /** SQL ejecutadas durante las cuatro operaciones. */
        $consultas = [];

        DB::listen(function ($consulta) use (&$consultas) {
            $consultas[] = $consulta->sql;
        });

        /* Venta de 10: 100 -> 90. */
        $this->crear_venta([['article' => $articulo, 'amount' => 10, 'price' => 100]]);

        $this->assertEquals(90.0, $this->stock_en_deposito($articulo, $a->id), 'Venta: stock de A.');

        /* Compra de 5 (con un lote que se tiene que ignorar): 90 -> 95. */
        $this->crear_compra_con($this->payload_compra_de($articulo, $a, 5, 100, [
            'lot_code'            => 'IGNORADO',
            'lot_expiration_date' => '2027-03-31',
        ]));

        $this->assertEquals(95.0, $this->stock_en_deposito($articulo, $a->id), 'Compra: stock de A.');

        /* Transferencia de 20 de A a B: A 75, B 20. */
        $this->transferir($articulo, $a, $b, 20);

        $this->assertEquals(75.0, $this->stock_en_deposito($articulo, $a->id), 'Transferencia: stock de A.');
        $this->assertEquals(20.0, $this->stock_en_deposito($articulo, $b->id), 'Transferencia: stock de B.');

        /* Ajuste manual de +3 en A (aunque mande `lots`, el articulo no los usa): A 78. */
        $this->postJson('api/stock-movement', [
            'model_id'      => $articulo->id,
            'amount'        => 3,
            'to_address_id' => $a->id,
            'lots'          => [['code' => 'IGNORADO', 'amount' => 3]],
        ])->assertStatus(201);

        $this->assertEquals(78.0, $this->stock_en_deposito($articulo, $a->id), 'Ajuste: stock de A.');

        /* Ninguna SQL toco las tablas de lotes. */
        $tocaron_lotes = [];

        foreach ($consultas as $sql) {
            if (stripos($sql, 'article_lot') !== false || stripos($sql, 'stock_movement_lots') !== false) {
                $tocaron_lotes[] = $sql;
            }
        }

        $this->assertCount(0, $tocaron_lotes, 'Un articulo sin lotes no puede ejecutar SQL de lotes. Primera: '.(isset($tocaron_lotes[0]) ? $tocaron_lotes[0] : ''));

        $this->assertGreaterThan(0, count($consultas), 'El listener tiene que haber visto las consultas de las operaciones.');
    }
}
