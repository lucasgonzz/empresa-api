<?php

namespace Tests\Feature\Importaciones;

use Illuminate\Support\Facades\DB;

/**
 * Importaciones (d3), ronda 2 - tipo de cambio propio de cada gasto en dolares, renglones con cantidad y FOB mayores a
 * cero, Mercaderia en transito exactamente en cero con FOB de varios decimales y nombre del articulo en cada renglon.
 *
 * IMPORTANTE (PHP 7.4): el codigo tiene que correr en PHP 7.4 (ver RESTRICCIONES.md de la mision).
 */
class Ronda_2_Test extends ImportacionesTestCase
{
    /**
     * Despacho en PESOS con un gasto en dolares: sin tipo de cambio propio devuelve 422 con el texto exacto y no crea
     * nada; con el suyo (1.000) el flete de 1.000 u$s pesa 1.000.000 pesos.
     *
     * @group importaciones
     * @test
     */
    public function test_gasto_en_dolares_de_un_despacho_en_pesos_pide_su_tipo_de_cambio()
    {
        $this->assert_esquema();
        $this->escenario_importacion();

        $pesos = ['moneda_id' => 1, 'exchange_rate' => 1, 'items' => [
            $this->renglon_de_despacho($this->articulo_a, 100, 80000),
            $this->renglon_de_despacho($this->articulo_b, 50, 40000),
        ]];

        $foto = $this->foto_de_importaciones();

        $sin_tc = $this->postJson('api/import-dispatches', $this->cuerpo_de_despacho(array_merge($pesos, [
            'costs' => [$this->gasto('freight', 1000, ['moneda_id' => 2])],
        ])));

        $sin_tc->assertStatus(422);
        $this->assertSame('Indicá el tipo de cambio del gasto en dólares «Flete».', $sin_tc->json('message'));
        $this->assertEquals($foto, $this->foto_de_importaciones(), 'El 422 no crea nada.');

        $despacho = $this->crear_despacho(array_merge($pesos, [
            'costs' => [$this->gasto('freight', 1000, ['moneda_id' => 2, 'exchange_rate' => 1000])],
        ]));

        $vista = $this->vista_previa($despacho['id']);

        $vista->assertStatus(200);
        $this->assert_fila($vista, $this->articulo_a, 8000000, 800000, 8800000, 88000);
        $this->assertEqualsWithDelta(1000, (float) DB::table('import_dispatch_costs')->where('import_dispatch_id', $despacho['id'])->value('exchange_rate'), 0.0001);
    }

    /**
     * Despacho en DOLARES: un gasto en dolares con su propio tipo de cambio (1.100) usa el suyo; sin el, el del despacho.
     *
     * @group importaciones
     * @test
     */
    public function test_gasto_en_dolares_con_tipo_de_cambio_propio_en_despacho_en_dolares()
    {
        $this->assert_esquema();
        $this->escenario_importacion();

        $despacho = $this->crear_despacho(['costs' => [
            $this->gasto('freight', 1000, ['moneda_id' => 2, 'exchange_rate' => 1100]),
            $this->gasto('insurance', 1000, ['moneda_id' => 2]),
        ]]);

        $vista = $this->vista_previa($despacho['id']);

        $vista->assertStatus(200);
        $this->assertEqualsWithDelta(2100000, (float) $vista->json('totals.allocated_cost'), self::DELTA, 'Flete a 1.100 e seguro a 1.000.');
    }

    /**
     * Un renglon con cantidad 0 o FOB 0 devuelve 422 con el nombre del articulo y no crea nada.
     *
     * @group importaciones
     * @test
     */
    public function test_renglon_vacio_422_con_el_nombre_del_articulo()
    {
        $this->assert_esquema();
        $this->escenario_importacion();

        $foto = $this->foto_de_importaciones();

        foreach ([[0, 80], [100, 0]] as $par) {

            $respuesta = $this->postJson('api/import-dispatches', $this->cuerpo_de_despacho(['items' => [
                $this->renglon_de_despacho($this->articulo_a, $par[0], $par[1]),
                $this->renglon_de_despacho($this->articulo_b, 50, 40),
            ]]));

            $respuesta->assertStatus(422);
            $this->assertSame('Cacao en polvo: la cantidad y el FOB tienen que ser mayores a cero.', $respuesta->json('message'));
        }

        $this->assertEquals($foto, $this->foto_de_importaciones(), 'Los 422 no crean nada.');
    }

    /**
     * FOB con varios decimales (A 7 u x 12,3456 u$s, B 3 u x 0,3333 u$s, TC 1.000): tras liquidar, Mercaderia en transito
     * queda EXACTAMENTE en 0 y el total de la liquidacion es el de la compra en pesos mas el gasto.
     *
     * @group importaciones
     * @test
     */
    public function test_transito_en_cero_exacto_con_fob_de_varios_decimales()
    {
        $this->assert_esquema();
        $this->escenario_contable_de_importacion();

        $despacho = $this->crear_despacho([
            'items' => [
                $this->renglon_de_despacho($this->articulo_a, 7, 12.3456),
                $this->renglon_de_despacho($this->articulo_b, 3, 0.3333),
            ],
            'costs' => [$this->gasto('freight', 100)],
        ]);

        $compra = $this->compra_del_despacho($despacho['id']);

        $this->liquidar($despacho['id'])->assertStatus(200);

        $this->procesar();

        $total_compra_en_pesos = round((float) $compra->total * 1000, 2);

        $liquidacion = DB::table('import_dispatch_settlements')->where('import_dispatch_id', $despacho['id'])->first();

        $this->assertEqualsWithDelta($total_compra_en_pesos + 100, (float) $liquidacion->total_cost, 0.0001, 'La liquidacion sale de la misma base que la compra.');
        $this->assertEqualsWithDelta(0, $this->delta_por_nombre(self::CUENTA_TRANSITO), 0.0001, 'El transito queda exactamente en cero.');

        $suma_de_renglones = (float) DB::table('import_dispatch_items')->where('import_dispatch_id', $despacho['id'])->sum(DB::raw('allocated_cost'));

        $this->assertEqualsWithDelta(100, $suma_de_renglones, 0.0001, 'Los gastos asignados suman el gasto.');
    }

    /**
     * El detalle trae el articulo de cada renglon con su nombre (la vista previa y la edicion no muestran "#id").
     *
     * @group importaciones
     * @test
     */
    public function test_el_detalle_trae_el_nombre_del_articulo_de_cada_renglon()
    {
        $this->assert_esquema();
        $this->escenario_importacion();

        $despacho = $this->crear_despacho();

        $respuesta = $this->getJson('api/import-dispatches/'.$despacho['id']);

        $respuesta->assertStatus(200);

        $nombres = [];

        foreach ($respuesta->json('model.items') as $renglon) {
            $nombres[] = $renglon['article']['name'];
        }

        sort($nombres);

        $this->assertSame(['Cacao en polvo', 'Vainilla'], $nombres);
    }
}
