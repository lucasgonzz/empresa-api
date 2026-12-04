<?php

namespace Tests\Feature\Importaciones;

/**
 * Importaciones (d3), CA13 - la vista previa del despacho trae el aviso de precio de compras (f1) con el FOB unitario
 * en pesos contra el costo actual del articulo, solo si el dueño tiene la extension `aviso_precio_compras`.
 *
 * Rojo esperado ANTES de construir: la ruta `POST api/import-dispatches` no existe (404 en vez de 201).
 *
 * IMPORTANTE (PHP 7.4): el codigo tiene que correr en PHP 7.4 (ver RESTRICCIONES.md de la mision).
 */
class Aviso_de_precio_Test extends ImportacionesTestCase
{
    /**
     * Fila del aviso para un articulo (null si no vino).
     *
     * @param array $avisos  `price_warnings` de la vista previa.
     * @param \App\Models\Article $articulo
     * @return array|null
     */
    protected function aviso_de($avisos, $articulo)
    {
        foreach ($avisos as $fila) {

            if ((int) $fila['article_id'] === (int) $articulo->id) {
                return $fila;
            }
        }

        return null;
    }

    /**
     * CA13: con `aviso_precio_compras`, A (FOB 80.000 vs costo 70.000) trae `variacion_porcentaje` 14,29 y
     * `supera_umbral` true; B (40.000 vs 39.000) 2,56 y false.
     *
     * @group importaciones
     * @test
     */
    public function test_con_la_extension_trae_el_aviso_de_precio()
    {
        $this->assert_esquema();
        $this->escenario_importacion();
        $this->dar_extension_aviso_de_precio();

        $despacho = $this->crear_despacho(['costs' => $this->gastos_completos()]);

        $respuesta = $this->vista_previa($despacho['id']);

        $respuesta->assertStatus(200);

        $avisos = $respuesta->json('price_warnings');

        $this->assertIsArray($avisos, 'Con la extension, `price_warnings` es la lista de avisos.');

        $a = $this->aviso_de($avisos, $this->articulo_a);
        $b = $this->aviso_de($avisos, $this->articulo_b);

        $this->assertNotNull($a, 'El aviso trae a Cacao en polvo.');
        $this->assertNotNull($b, 'El aviso trae a Vainilla.');

        $this->assertEqualsWithDelta(80000, (float) $a['costo_nuevo'], 0.01, 'El costo nuevo es el FOB unitario en pesos.');
        $this->assertEqualsWithDelta(70000, (float) $a['costo_actual'], 0.01);
        $this->assertEqualsWithDelta(14.29, (float) $a['variacion_porcentaje'], 0.01);
        $this->assertTrue((bool) $a['supera_umbral'], '14,29 % supera el 10 %.');

        $this->assertEqualsWithDelta(2.56, (float) $b['variacion_porcentaje'], 0.01);
        $this->assertFalse((bool) $b['supera_umbral'], '2,56 % no supera el 10 %.');
    }

    /**
     * CA13: sin la extension `aviso_precio_compras`, `price_warnings` es null (la vista previa funciona igual).
     *
     * @group importaciones
     * @test
     */
    public function test_sin_la_extension_price_warnings_es_null()
    {
        $this->assert_esquema();
        $this->escenario_importacion();
        $this->quitar_extension_aviso_de_precio();

        $despacho = $this->crear_despacho(['costs' => $this->gastos_completos()]);

        $respuesta = $this->vista_previa($despacho['id']);

        $respuesta->assertStatus(200);

        $this->assertArrayHasKey('price_warnings', $respuesta->json(), 'La clave existe aunque sea null.');
        $this->assertNull($respuesta->json('price_warnings'));
        $this->assertEqualsWithDelta(12500000, (float) $respuesta->json('totals.total_cost'), self::DELTA, 'El resto de la vista previa funciona igual.');
    }
}
