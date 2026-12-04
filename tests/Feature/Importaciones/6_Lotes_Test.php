<?php

namespace Tests\Feature\Importaciones;

use Illuminate\Support\Facades\DB;

/**
 * Importaciones (d3), CA6 - el lote nace con el costo puesto (no el FOB) y cuelga de la compra del despacho; un
 * articulo que maneja lotes exige el codigo de lote del renglon al liquidar.
 *
 * Rojo esperado ANTES de construir: la ruta `POST api/import-dispatches` no existe (404 en vez de 201).
 *
 * IMPORTANTE (PHP 7.4): el codigo tiene que correr en PHP 7.4 (ver RESTRICCIONES.md de la mision).
 */
class Lotes_Test extends ImportacionesTestCase
{
    /**
     * CA6: A con `usa_lotes` y renglon `IMP-001` que vence 2031-01-31: queda el lote con 100, `cost` 100.000 (80.000 +
     * 20.000 de gastos), `provider_order_id` de la compra y vencimiento; B, sin lotes, entra normal.
     *
     * @group importaciones
     * @test
     */
    public function test_lote_con_costo_puesto()
    {
        $this->assert_esquema();
        $this->escenario_importacion();

        $this->activar_lotes_del_articulo($this->articulo_a);

        $despacho = $this->crear_despacho([
            'items' => [
                $this->renglon_de_despacho($this->articulo_a, 100, 80, ['lot_code' => 'IMP-001', 'lot_expiration_date' => '2031-01-31']),
                $this->renglon_de_despacho($this->articulo_b, 50, 40),
            ],
            'costs' => $this->gastos_completos(),
        ]);

        $compra = $this->compra_del_despacho($despacho['id']);

        $this->liquidar($despacho['id'])->assertStatus(200);

        $lote = $this->lote_de($this->articulo_a, 'IMP-001');

        $this->assertNotNull($lote, 'Nace el lote IMP-001 de A.');
        $this->assertSame('2031-01-31', $this->dia($lote->expiration_date));
        $this->assertEqualsWithDelta(100000, (float) $lote->cost, 0.0001, 'El lote lleva el costo puesto, no el FOB.');
        $this->assertSame((int) $compra->id, (int) $lote->provider_order_id, 'El lote cuelga de la compra del despacho.');
        $this->assertEqualsWithDelta(100, $this->saldo_del_lote($lote->id), self::DELTA, 'El lote tiene las 100 unidades.');
        $this->assertEqualsWithDelta(
            100,
            (float) DB::table('article_lot_address')->where('article_lot_id', $lote->id)->where('address_id', $this->sucursal()->id)->sum('amount'),
            self::DELTA,
            'Y estan en el deposito del despacho.'
        );

        $this->assertSame(0, DB::table('article_lots')->where('article_id', $this->articulo_b->id)->count(), 'B no maneja lotes.');
        $this->assertEqualsWithDelta(50, $this->stock($this->articulo_b), self::DELTA, 'B entra normal.');
    }

    /**
     * CA6: A con lotes y el renglon sin `lot_code`: el alta se acepta, pero `settle` devuelve 422 con el texto exacto y
     * no se mueve nada.
     *
     * @group importaciones
     * @test
     */
    public function test_lote_obligatorio_si_usa_lotes()
    {
        $this->assert_esquema();
        $this->escenario_importacion();

        $this->activar_lotes_del_articulo($this->articulo_a);

        $despacho = $this->crear_despacho(['costs' => $this->gastos_completos()]);

        $foto = $this->foto_de_importaciones();

        $respuesta = $this->liquidar($despacho['id']);

        $respuesta->assertStatus(422);
        $this->assertSame('Cacao en polvo maneja lotes: cargá el lote del renglón.', $respuesta->json('message'));

        $this->assertEquals($foto, $this->foto_de_importaciones(), 'El 422 no escribe filas.');
        $this->assertSame('in_transit', $this->despacho($despacho['id'])->status, 'Sigue en transito.');
        $this->assertSame(0, $this->cantidad_de_movimientos_a_y_b(), 'No entro stock.');
        $this->assertEqualsWithDelta(0, $this->stock($this->articulo_a), self::DELTA);
        $this->assertEqualsWithDelta(0, $this->stock($this->articulo_b), self::DELTA, 'B tampoco entra: la liquidacion es todo o nada.');
        $this->assertEqualsWithDelta(70000, $this->costo_de($this->articulo_a), self::DELTA, 'El costo no cambia.');
        $this->assertEqualsWithDelta(39000, $this->costo_de($this->articulo_b), self::DELTA);
        $this->assertSame(0, DB::table('article_lots')->where('article_id', $this->articulo_a->id)->count(), 'No nace ningun lote.');
        $compra = $this->compra_del_despacho($despacho['id']);
        $this->assertSame(0, (int) $compra->update_stock, 'La compra sigue sin mover stock.');
    }
}
