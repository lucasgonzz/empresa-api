<?php

namespace Tests\Feature\Importaciones;

use Illuminate\Support\Facades\DB;

/**
 * Importaciones (d3), CA10 - edicion de un despacho en transito, deshacer la liquidacion, borrado y la guarda de la
 * compra generada (se modifica desde Proveedores -> Importaciones, no por el camino comun de compras).
 *
 * Rojo esperado ANTES de construir: la ruta `POST api/import-dispatches` no existe (404 en vez de 201).
 *
 * IMPORTANTE (PHP 7.4): el codigo tiene que correr en PHP 7.4 (ver RESTRICCIONES.md de la mision).
 */
class Edicion_deshacer_y_borrado_Test extends ImportacionesTestCase
{
    /** Texto del 422 al tocar renglones de un despacho registrado. */
    const MENSAJE_RENGLONES_FIJOS = 'Los artículos, las cantidades y el FOB no se cambian en un despacho registrado: borralo y cargalo de nuevo.';

    /** Texto del 422 al borrar un despacho liquidado. */
    const MENSAJE_BORRAR_LIQUIDADO = 'Deshacé la liquidación antes de borrar el despacho.';

    /** Texto del 422 al modificar la compra que genero un despacho. */
    const MENSAJE_COMPRA_DEL_DESPACHO = 'Esta compra es del despacho de importación N° 30001IC04000123A: se modifica desde Proveedores → Importaciones.';

    /**
     * CA10: PUT en transito cambiando el flete a 2.000.000 -> la vista previa da A 9.600.000 (8.000.000 + 80 % de
     * 2.000.000).
     *
     * @group importaciones
     * @test
     */
    public function test_editar_el_flete_en_transito_cambia_el_reparto()
    {
        $this->assert_esquema();
        $this->escenario_importacion();

        $despacho = $this->crear_despacho(['costs' => [$this->gasto('freight', 1000000)]]);

        $costos = $this->getJson('api/import-dispatches/'.$despacho['id'])->json('model.costs');

        $this->assertCount(1, $costos, 'Precondicion: un solo gasto.');

        $costos[0]['amount'] = 2000000;

        $this->editar_despacho($despacho['id'], ['costs' => $costos, 'notes' => 'Flete corregido'])->assertStatus(200);

        $this->assertSame('Flete corregido', $this->despacho($despacho['id'])->notes, 'La cabecera tambien se edita.');
        $this->assertSame(1, DB::table('import_dispatch_costs')->where('import_dispatch_id', $despacho['id'])->count(), 'Sigue siendo un solo gasto.');

        $vista = $this->vista_previa($despacho['id']);

        $vista->assertStatus(200);

        $this->assert_fila($vista, $this->articulo_a, 8000000, 1600000, 9600000, 96000);
        $this->assert_fila($vista, $this->articulo_b, 2000000, 400000, 2400000, 48000);
    }

    /**
     * CA10: cambiar la cantidad de A (o agregar o sacar renglones) devuelve 422 con el texto exacto y no cambia nada.
     *
     * @group importaciones
     * @test
     */
    public function test_no_se_cambia_la_cantidad_de_un_renglon()
    {
        $this->assert_esquema();
        $this->escenario_importacion();

        $despacho = $this->crear_despacho(['costs' => [$this->gasto('freight', 1000000)]]);

        $renglones = $this->getJson('api/import-dispatches/'.$despacho['id'])->json('model.items');

        $this->assertCount(2, $renglones, 'Precondicion: dos renglones.');

        $foto = $this->foto_de_importaciones();

        /* Cambia la cantidad de A. */
        $con_cantidad = $renglones;

        foreach ($con_cantidad as $indice => $renglon) {

            if ((int) $renglon['article_id'] === (int) $this->articulo_a->id) {
                $con_cantidad[$indice]['amount'] = 120;
            }
        }

        $respuesta = $this->editar_despacho($despacho['id'], ['items' => $con_cantidad]);

        $respuesta->assertStatus(422);
        $this->assertSame(self::MENSAJE_RENGLONES_FIJOS, $respuesta->json('message'));

        /* Saca un renglon. */
        $sin_uno = $this->editar_despacho($despacho['id'], ['items' => [$renglones[0]]]);

        $sin_uno->assertStatus(422);
        $this->assertSame(self::MENSAJE_RENGLONES_FIJOS, $sin_uno->json('message'));

        $this->assertEquals($foto, $this->foto_de_importaciones(), 'Los 422 no escriben nada.');
        $this->assertEqualsWithDelta(100, (float) DB::table('import_dispatch_items')->where('import_dispatch_id', $despacho['id'])->where('article_id', $this->articulo_a->id)->value('amount'), self::DELTA, 'A sigue con 100.');
        $this->assertEqualsWithDelta(10000, (float) $this->compra_del_despacho($despacho['id'])->total, self::DELTA, 'La compra sigue en 10.000 u$s.');
    }

    /**
     * CA10: `undo-settlement` tras la liquidacion del escenario CA5 (con el lote IMP-001 de A): el stock de A y B vuelve
     * a su valor previo, el lote queda en 0, el despacho vuelve a `in_transit`, la fila de liquidacion desaparece, el
     * costo del articulo NO vuelve atras (misma regla que borrar una compra) y se puede volver a liquidar.
     *
     * @group importaciones
     * @test
     */
    public function test_deshacer_la_liquidacion_devuelve_stock_y_lote()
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

        $stock_a = $this->stock($this->articulo_a);
        $stock_b = $this->stock($this->articulo_b);

        $this->liquidar($despacho['id'])->assertStatus(200);

        $lote = $this->lote_de($this->articulo_a, 'IMP-001');

        $this->assertNotNull($lote, 'Precondicion: la liquidacion creo el lote.');

        $respuesta = $this->postJson('api/import-dispatches/'.$despacho['id'].'/undo-settlement', []);

        $respuesta->assertStatus(200);

        $this->assertEqualsWithDelta($stock_a, $this->stock($this->articulo_a), self::DELTA, 'El stock de A vuelve a su valor previo.');
        $this->assertEqualsWithDelta($stock_b, $this->stock($this->articulo_b), self::DELTA, 'El stock de B vuelve a su valor previo.');
        $this->assertEqualsWithDelta(0, $this->saldo_del_lote($lote->id), self::DELTA, 'El lote IMP-001 queda en 0.');
        $this->assertSame('in_transit', $this->despacho($despacho['id'])->status, 'Vuelve a estar en transito.');
        $this->assertSame(0, DB::table('import_dispatch_settlements')->where('import_dispatch_id', $despacho['id'])->count(), 'Sin fila de liquidacion.');
        $this->assertSame(0, (int) DB::table('provider_orders')->where('id', $compra->id)->value('update_stock'), 'La compra vuelve a no mover stock.');
        $this->assertSame(
            0,
            DB::table('import_dispatch_items')->where('import_dispatch_id', $despacho['id'])->whereNotNull('unit_cost')->count(),
            'Los renglones pierden el costo puesto.'
        );

        /* El costo del articulo no vuelve atras. */
        $this->assertEqualsWithDelta(80000, $this->costo_de($this->articulo_a), self::DELTA, 'El costo de A queda como lo dejo la liquidacion.');
        $this->assertEqualsWithDelta(40000, $this->costo_de($this->articulo_b), self::DELTA);

        /* La compra y la deuda siguen en pie. */
        $this->assertEqualsWithDelta(10000, $this->saldo_en_dolares_del_exterior(), self::DELTA, 'La deuda en dolares sigue.');

        /* Se puede volver a liquidar. */
        $this->liquidar($despacho['id'], '2030-05-25')->assertStatus(200);

        $this->assertEqualsWithDelta($stock_a + 100, $this->stock($this->articulo_a), self::DELTA, 'La segunda liquidacion vuelve a meter el stock.');
    }

    /**
     * CA10 (contabilidad): al deshacer la liquidacion el asiento de liquidacion queda con su contraasiento (ya no hay
     * ninguno vigente) y Mercaderias vuelve a 0.
     *
     * @group importaciones
     * @test
     */
    public function test_deshacer_la_liquidacion_contraasienta()
    {
        $this->assert_esquema();
        $this->escenario_contable_de_importacion();

        $despacho = $this->crear_despacho(['costs' => $this->gastos_completos()]);

        $this->liquidar($despacho['id'])->assertStatus(200);

        $liquidacion_id = (int) DB::table('import_dispatch_settlements')->where('import_dispatch_id', $despacho['id'])->value('id');

        $this->procesar();

        $this->assertCount(1, $this->activos_de('import_dispatch_settlements', $liquidacion_id), 'Precondicion: la liquidacion tiene su asiento.');
        $this->assertEqualsWithDelta(12500000, $this->delta_por_nombre(self::CUENTA_MERCADERIAS), self::DELTA);

        $this->postJson('api/import-dispatches/'.$despacho['id'].'/undo-settlement', [])->assertStatus(200);

        $this->procesar();

        $this->assertSame(0, $this->cantidad_de_asientos('import_dispatch_settlements', $liquidacion_id, 'active'), 'No queda ningun asiento vigente de la liquidacion.');
        $this->assertSame(1, $this->cantidad_de_asientos('import_dispatch_settlements', $liquidacion_id, 'reversed'), 'El original queda anulado.');
        $this->assertSame(1, $this->cantidad_de_asientos('import_dispatch_settlements', $liquidacion_id, 'reversal'), 'Con su contraasiento.');
        $this->assertEqualsWithDelta(0, $this->delta_por_nombre(self::CUENTA_MERCADERIAS), self::DELTA, 'Mercaderias vuelve a 0.');
        $this->assertEqualsWithDelta(12500000, $this->delta_por_nombre(self::CUENTA_TRANSITO), self::DELTA, 'El transito vuelve a tener compra y gastos: 10.000.000 + 2.500.000.');
    }

    /**
     * CA10: DELETE de un despacho liquidado -> 422 con el texto exacto y no se borra nada; DELETE en transito -> la
     * compra generada ya no existe, el saldo en dolares del proveedor vuelve a 0 y el despacho desaparece.
     *
     * @group importaciones
     * @test
     */
    public function test_borrar_el_despacho()
    {
        $this->assert_esquema();
        $this->escenario_importacion();

        /* Liquidado: no se borra. */
        $liquidado = $this->crear_despacho(['costs' => $this->gastos_completos()]);

        $this->liquidar($liquidado['id'])->assertStatus(200);

        $foto = $this->foto_de_importaciones();

        $rechazo = $this->deleteJson('api/import-dispatches/'.$liquidado['id']);

        $rechazo->assertStatus(422);
        $this->assertSame(self::MENSAJE_BORRAR_LIQUIDADO, $rechazo->json('message'));
        $this->assertEquals($foto, $this->foto_de_importaciones(), 'El 422 no borra nada.');

        /* En transito: se borra con su compra. */
        $this->postJson('api/import-dispatches/'.$liquidado['id'].'/undo-settlement', [])->assertStatus(200);
        $this->deleteJson('api/import-dispatches/'.$liquidado['id'])->assertStatus(200);

        $this->assertNull($this->despacho($liquidado['id']), 'El despacho ya no existe.');
        $this->assertSame(0, DB::table('import_dispatch_items')->where('import_dispatch_id', $liquidado['id'])->count(), 'Ni sus renglones.');
        $this->assertSame(0, DB::table('import_dispatch_costs')->where('import_dispatch_id', $liquidado['id'])->count(), 'Ni sus gastos.');

        $en_transito = $this->crear_despacho(['number' => 'EN-TRANSITO-1', 'costs' => [$this->gasto('freight', 1000000)]]);

        $compra = $this->compra_del_despacho($en_transito['id']);

        $this->assertEqualsWithDelta(10000, $this->saldo_en_dolares_del_exterior(), self::DELTA, 'Precondicion: la deuda en dolares existe.');

        $this->deleteJson('api/import-dispatches/'.$en_transito['id'])->assertStatus(200);

        $this->assertNull($this->despacho($en_transito['id']), 'El despacho en transito se borra.');
        $this->assertNull(DB::table('provider_orders')->where('id', $compra->id)->first(), 'La compra generada no existe mas.');
        $this->assertEqualsWithDelta(0, $this->saldo_en_dolares_del_exterior(), self::DELTA, 'El saldo en dolares vuelve a 0.');
        $this->assertEqualsWithDelta(0, $this->stock($this->articulo_a), self::DELTA, 'El stock sigue en 0: la liquidacion deshecha lo devolvio.');
    }

    /**
     * CA10: PUT y DELETE de la compra que genero el despacho por `api/provider-order/{id}` -> 422 con el texto exacto y
     * no cambian nada.
     *
     * @group importaciones
     * @test
     */
    public function test_la_compra_del_despacho_no_se_modifica_por_compras()
    {
        $this->assert_esquema();
        $this->escenario_importacion();

        $despacho = $this->crear_despacho(['costs' => [$this->gasto('freight', 1000000)]]);

        $compra = $this->compra_del_despacho($despacho['id']);

        $foto = $this->foto_de_importaciones();

        $edicion = $this->putJson('api/provider-order/'.$compra->id, [
            'provider_id'            => $this->proveedor_exterior->id,
            'address_id'             => $this->sucursal()->id,
            'moneda_id'              => 2,
            'generate_current_acount' => 1,
            'update_stock'           => 1,
            'update_prices'          => 1,
            'articles'               => [],
        ]);

        $edicion->assertStatus(422);
        $this->assertSame(self::MENSAJE_COMPRA_DEL_DESPACHO, $edicion->json('message'));

        $borrado = $this->deleteJson('api/provider-order/'.$compra->id);

        $borrado->assertStatus(422);
        $this->assertSame(self::MENSAJE_COMPRA_DEL_DESPACHO, $borrado->json('message'));

        $this->assertEquals($foto, $this->foto_de_importaciones(), 'Los 422 no escriben nada.');
        $this->assertEqualsWithDelta(10000, (float) DB::table('provider_orders')->where('id', $compra->id)->value('total'), self::DELTA);
        $this->assertSame(0, (int) DB::table('provider_orders')->where('id', $compra->id)->value('update_stock'), 'La compra sigue sin mover stock.');
        $this->assertEqualsWithDelta(10000, $this->saldo_en_dolares_del_exterior(), self::DELTA, 'La deuda sigue intacta.');
    }
}
