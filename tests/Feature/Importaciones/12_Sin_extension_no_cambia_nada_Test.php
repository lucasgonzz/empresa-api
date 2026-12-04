<?php

namespace Tests\Feature\Importaciones;

use Illuminate\Support\Facades\DB;

/**
 * Importaciones (d3), CA12 - un comercio SIN la extension `importaciones` no ve ni sufre cambios: las rutas dan 403,
 * una compra comun asienta como siempre (Mercaderias contra Proveedores) y no nace ninguna cuenta de importacion. Con
 * importaciones y SIN contabilidad todo funciona sin escribir una fila contable.
 *
 * IMPORTANTE (PHP 7.4): el codigo tiene que correr en PHP 7.4 (ver RESTRICCIONES.md de la mision).
 */
class Sin_extension_no_cambia_nada_Test extends ImportacionesTestCase
{
    /**
     * Cantidad de filas contables que hay hoy (la bandeja de eventos y los asientos).
     *
     * @return array
     */
    protected function foto_contable()
    {
        return [
            'eventos'  => DB::table('accounting_events')->count(),
            'asientos' => DB::table('journal_entries')->count(),
            'lineas'   => DB::table('journal_entry_lines')->count(),
        ];
    }

    /**
     * Compra comun en pesos por el endpoint real (un renglon de 10 u a $1.000), con stock y sin despacho.
     *
     * @return \App\Models\ProviderOrder
     */
    protected function compra_comun_de_10000()
    {
        $articulo = $this->crear_articulo('Insumo de compra comun '.uniqid(), ['cost' => 900, 'stock' => 0]);
        $proveedor = $this->crear_proveedor_cc('Proveedor local '.uniqid());

        $respuesta = $this->postJson('api/provider-order', [
            'provider_id'                            => $proveedor->id,
            'address_id'                             => $this->sucursal()->id,
            'modo_facturacion'                       => 'manual',
            'update_prices'                          => 0,
            'update_stock'                           => 1,
            'total_with_iva'                         => 0,
            'precios_incluyen_iva'                   => 0,
            'moneda_id'                              => 1,
            'generate_current_acount'                => 1,
            'total_from_provider_order_afip_tickets' => 0,
            'provider_order_status_id'               => 1,
            'days_to_advise'                         => null,
            'numero_comprobante'                     => null,
            'articles'                               => [[
                'id'            => $articulo->id,
                'bar_code'      => $articulo->bar_code,
                'provider_code' => $articulo->provider_code,
                'pivot'         => [
                    'cost'            => 1000,
                    'amount'          => 10,
                    'received'        => 10,
                    'price'           => null,
                    'discount'        => null,
                    'iva_id'          => $articulo->iva_id,
                    'cost_in_dollars' => 0,
                    'update_provider' => 0,
                ],
            ]],
        ]);

        $respuesta->assertStatus(201);

        return \App\Models\ProviderOrder::find($respuesta->json('model.id'));
    }

    /**
     * CA12: sin la extension, todas las rutas de `import-dispatches` dan 403 y no cambian nada.
     *
     * @group importaciones
     * @test
     */
    public function test_todas_las_rutas_dan_403_sin_la_extension()
    {
        $this->assert_esquema();
        $this->escenario_importacion();

        $despacho = $this->crear_despacho(['costs' => [$this->gasto('freight', 1000000)]]);

        $this->quitar_extension_importaciones();

        $foto = $this->foto_de_importaciones();

        $id = $despacho['id'];

        $rutas = [
            ['GET',    'import-dispatches',                      []],
            ['GET',    'import-dispatches/'.$id,                  []],
            ['POST',   'import-dispatches',                      $this->cuerpo_de_despacho(['number' => 'INTRUSO'])],
            ['PUT',    'import-dispatches/'.$id,                  $this->cuerpo_de_despacho(['number' => 'PISADO'])],
            ['POST',   'import-dispatches/'.$id.'/preview',        []],
            ['POST',   'import-dispatches/'.$id.'/settle',         ['settled_at' => '2030-05-20']],
            ['POST',   'import-dispatches/'.$id.'/undo-settlement', []],
            ['DELETE', 'import-dispatches/'.$id,                  []],
        ];

        foreach ($rutas as $ruta) {

            $respuesta = $this->json($ruta[0], 'api/'.$ruta[1], $ruta[2]);

            $this->assertSame(403, $respuesta->getStatusCode(), $ruta[0].' '.$ruta[1].' sin la extension tiene que dar 403.');
        }

        $this->assertEquals($foto, $this->foto_de_importaciones(), 'Los 403 no tocan nada.');
        $this->assertSame(self::NUMERO, $this->despacho($id)->number);
    }

    /**
     * CA12: con contabilidad y SIN importaciones, una compra comun genera el mismo asiento de siempre (Mercaderias D /
     * Proveedores H), nace una sola vez aunque se procese de nuevo (mismo `hash`) y no existe ninguna cuenta de
     * importacion. Tambien con la extension dada: una compra sin `import_dispatch_id` no cambia de asiento.
     *
     * @group importaciones
     * @test
     */
    public function test_la_compra_comun_asienta_igual_y_no_hay_cuentas_de_importacion()
    {
        $this->mover_reloj('2030-05-01');
        $this->activar_contabilidad();
        $this->mover_reloj('2030-06-01');

        $this->quitar_extension_importaciones();

        $compra = $this->compra_comun_de_10000();

        $this->procesar();

        $asiento = $this->asiento_vigente_de('provider_orders', $compra->id);

        $this->assert_lineas_por_nombre($asiento->id, [
            self::CUENTA_MERCADERIAS => [10000, 0],
            self::CUENTA_PROVEEDORES => [0, 10000],
        ], 'Compra comun sin importaciones');

        $hash = $asiento->hash;

        $this->assertNotEmpty($hash, 'El asiento lleva su hash.');
        $this->assertSame(0, $this->cantidad_de_cuentas_de_importacion(), 'No existe ninguna cuenta de importacion.');

        $this->procesar();

        $this->assertSame($hash, $this->asiento_vigente_de('provider_orders', $compra->id)->hash, 'Procesar de nuevo no cambia el hash.');
        $this->assertCount(1, $this->asientos_de('provider_orders', $compra->id), 'Ni genera versiones nuevas.');

        /* Con la extension dada, una compra comun asienta igual. */
        $this->dar_extension_importaciones();

        $otra = $this->compra_comun_de_10000();

        $this->procesar();

        $this->assert_lineas_por_nombre($this->asiento_vigente_de('provider_orders', $otra->id)->id, [
            self::CUENTA_MERCADERIAS => [10000, 0],
            self::CUENTA_PROVEEDORES => [0, 10000],
        ], 'Compra comun con la extension de importaciones');

        $this->assertSame(0, $this->cantidad_de_cuentas_de_importacion(), 'Una compra comun no crea cuentas de importacion.');
    }

    /**
     * CA12: con importaciones y SIN contabilidad, el alta y la liquidacion funcionan (stock, costo y compra) y no queda
     * ni una fila en `accounting_events`, `journal_entries` ni `journal_entry_lines`.
     *
     * @group importaciones
     * @test
     */
    public function test_con_importaciones_y_sin_contabilidad_no_se_escribe_nada_contable()
    {
        $this->assert_esquema();
        $this->quitar_extension_contabilidad();
        $this->escenario_importacion();

        $antes = $this->foto_contable();

        $despacho = $this->crear_despacho(['costs' => $this->gastos_completos()]);

        $this->liquidar($despacho['id'])->assertStatus(200);

        $this->procesar();

        $this->assertEqualsWithDelta(100, $this->stock($this->articulo_a), self::DELTA, 'El stock de A entra.');
        $this->assertEqualsWithDelta(80000, $this->costo_de($this->articulo_a), self::DELTA, 'El costo de A se actualiza.');
        $this->assertSame('settled', $this->despacho($despacho['id'])->status);
        $this->assertNotNull($this->compra_del_despacho($despacho['id']), 'La compra del despacho existe.');

        $this->assertEquals($antes, $this->foto_contable(), 'Sin contabilidad no se escribe ninguna fila contable.');
    }
}
