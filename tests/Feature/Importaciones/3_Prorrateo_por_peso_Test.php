<?php

namespace Tests\Feature\Importaciones;

/**
 * Importaciones (d3), CA3 - el reparto por peso (`allocation_method = weight`) usa `unit_weight x amount` de cada
 * renglon; si a un renglon le falta el peso, la vista previa y la liquidacion se rechazan con el texto exacto.
 *
 * Rojo esperado ANTES de construir: la ruta `POST api/import-dispatches` no existe (404 en vez de 201).
 *
 * IMPORTANTE (PHP 7.4): el codigo tiene que correr en PHP 7.4 (ver RESTRICCIONES.md de la mision).
 */
class Prorrateo_por_peso_Test extends ImportacionesTestCase
{
    /**
     * CA3: pesos 100 kg (A: 1 kg x 100) y 100 kg (B: 2 kg x 50), flete 1.000.000: A $8.500.000 (85.000 c/u) y B
     * $2.500.000 (50.000 c/u).
     *
     * @group importaciones
     * @test
     */
    public function test_por_peso_8500000_y_2500000()
    {
        $this->assert_esquema();
        $this->escenario_importacion();

        $despacho = $this->crear_despacho([
            'allocation_method' => 'weight',
            'costs'             => [$this->gasto('freight', 1000000)],
        ]);

        $respuesta = $this->vista_previa($despacho['id']);

        $respuesta->assertStatus(200);

        $this->assert_fila($respuesta, $this->articulo_a, 8000000, 500000, 8500000, 85000);
        $this->assert_fila($respuesta, $this->articulo_b, 2000000, 500000, 2500000, 50000);
    }

    /**
     * CA3: con B sin peso, la vista previa y la liquidacion devuelven 422 con el texto exacto y no mueven nada.
     *
     * @group importaciones
     * @test
     */
    public function test_sin_peso_422()
    {
        $this->assert_esquema();
        $this->escenario_importacion(false);

        $despacho = $this->crear_despacho([
            'allocation_method' => 'weight',
            'costs'             => [$this->gasto('freight', 1000000)],
        ]);

        $foto = $this->foto_de_importaciones();

        $vista = $this->vista_previa($despacho['id']);

        $vista->assertStatus(422);
        $this->assertSame('Para repartir por peso falta el peso de: Vainilla.', $vista->json('message'));

        $liquidacion = $this->liquidar($despacho['id']);

        $liquidacion->assertStatus(422);
        $this->assertSame('Para repartir por peso falta el peso de: Vainilla.', $liquidacion->json('message'));

        $this->assertEquals($foto, $this->foto_de_importaciones(), 'Los 422 no escriben nada.');
        $this->assertSame('in_transit', $this->despacho($despacho['id'])->status);
        $this->assertSame(0, $this->cantidad_de_movimientos_a_y_b(), 'No entro stock.');
        $this->assertEqualsWithDelta(70000, $this->costo_de($this->articulo_a), self::DELTA, 'El costo de A no cambia.');
    }
}
