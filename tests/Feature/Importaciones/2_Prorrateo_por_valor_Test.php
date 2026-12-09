<?php

namespace Tests\Feature\Importaciones;

use Illuminate\Support\Facades\DB;

/**
 * Importaciones (d3), CA2 - la vista previa reparte los gastos por valor FOB (ejemplo del plan maestro §7) sin escribir
 * nada, y el ultimo renglon absorbe la diferencia de redondeo.
 *
 * Rojo esperado ANTES de construir: la ruta `POST api/import-dispatches` no existe (404 en vez de 201).
 *
 * IMPORTANTE (PHP 7.4): el codigo tiene que correr en PHP 7.4 (ver RESTRICCIONES.md de la mision).
 */
class Prorrateo_por_valor_Test extends ImportacionesTestCase
{
    /**
     * Verifica los numeros del ejemplo (flete 1.000.000 por valor): A 8.800.000 (88.000 c/u) y B 2.200.000 (44.000 c/u),
     * y que la vista previa no escribio nada.
     *
     * @param array $despacho  `model` del alta.
     * @return void
     */
    protected function assert_ejemplo_del_plan_maestro($despacho)
    {
        $stock_a = $this->stock($this->articulo_a);
        $stock_b = $this->stock($this->articulo_b);
        $foto = $this->foto_de_importaciones();

        $respuesta = $this->vista_previa($despacho['id']);

        $respuesta->assertStatus(200);

        $this->assert_fila($respuesta, $this->articulo_a, 8000000, 800000, 8800000, 88000);
        $this->assert_fila($respuesta, $this->articulo_b, 2000000, 200000, 2200000, 44000);

        $this->assertEqualsWithDelta(10000000, (float) $respuesta->json('totals.fob_pesos'), self::DELTA);
        $this->assertEqualsWithDelta(1000000, (float) $respuesta->json('totals.allocated_cost'), self::DELTA);
        $this->assertEqualsWithDelta(11000000, (float) $respuesta->json('totals.total_cost'), self::DELTA);

        /* La vista previa es de solo lectura. */
        $this->assertEqualsWithDelta($stock_a, $this->stock($this->articulo_a), self::DELTA, 'La vista previa no mueve stock.');
        $this->assertEqualsWithDelta($stock_b, $this->stock($this->articulo_b), self::DELTA);
        $this->assertEqualsWithDelta(70000, $this->costo_de($this->articulo_a), self::DELTA, 'La vista previa no toca el costo.');
        $this->assertEqualsWithDelta(39000, $this->costo_de($this->articulo_b), self::DELTA);
        $this->assertEquals($foto, $this->foto_de_importaciones(), 'La vista previa no escribe filas.');
        $this->assertSame(0, DB::table('import_dispatch_items')->where('import_dispatch_id', $despacho['id'])->whereNotNull('unit_cost')->count(), 'Los renglones siguen sin `unit_cost`.');
        $this->assertSame(0, DB::table('import_dispatch_items')->where('import_dispatch_id', $despacho['id'])->whereNotNull('allocated_cost')->count(), 'Y sin `allocated_cost`.');
        $this->assertSame('in_transit', $this->despacho($despacho['id'])->status);
    }

    /**
     * CA2: dolares 80 y 40 al TC 1.000 y un flete neto de $1.000.000 repartido por valor: A $8.800.000 y B $2.200.000.
     *
     * @group importaciones
     * @test
     */
    public function test_flete_por_valor_8800000_y_2200000()
    {
        $this->assert_esquema();
        $this->escenario_importacion();

        $despacho = $this->crear_despacho(['costs' => [$this->gasto('freight', 1000000)]]);

        $this->assert_ejemplo_del_plan_maestro($despacho);
    }

    /**
     * CA2: el mismo flete cargado como 1.000 u$s (`moneda_id 2`) se pasa a pesos con el TC del despacho y da lo mismo.
     *
     * @group importaciones
     * @test
     */
    public function test_flete_en_dolares_igual()
    {
        $this->assert_esquema();
        $this->escenario_importacion();

        $despacho = $this->crear_despacho(['costs' => [$this->gasto('freight', 1000, ['moneda_id' => 2])]]);

        $this->assert_ejemplo_del_plan_maestro($despacho);
    }

    /**
     * CA2: tres renglones de FOB 1/1/1 con un flete de 100 (en pesos, TC 1): 33,33 / 33,33 / 33,34, que suman 100.
     *
     * @group importaciones
     * @test
     */
    public function test_tres_renglones_absorbe_el_ultimo()
    {
        $this->assert_esquema();
        $this->escenario_importacion();

        $uno = $this->crear_articulo_importado('Insumo uno', 10, 1);
        $dos = $this->crear_articulo_importado('Insumo dos', 10, 1);
        $tres = $this->crear_articulo_importado('Insumo tres', 10, 1);

        $despacho = $this->crear_despacho([
            'moneda_id'     => 1,
            'exchange_rate' => 1,
            'items'         => [
                $this->renglon_de_despacho($uno, 1, 1),
                $this->renglon_de_despacho($dos, 1, 1),
                $this->renglon_de_despacho($tres, 1, 1),
            ],
            'costs'         => [$this->gasto('freight', 100)],
        ]);

        $respuesta = $this->vista_previa($despacho['id']);

        $respuesta->assertStatus(200);

        $this->assert_fila($respuesta, $uno, 1, 33.33, 34.33, 34.33);
        $this->assert_fila($respuesta, $dos, 1, 33.33, 34.33, 34.33);
        $this->assert_fila($respuesta, $tres, 1, 33.34, 34.34, 34.34);

        $this->assertEqualsWithDelta(100, (float) $respuesta->json('totals.allocated_cost'), self::DELTA, 'Los renglones suman exactamente el gasto.');
    }
}
