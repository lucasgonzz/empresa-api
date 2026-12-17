<?php

namespace Tests\Feature\CambioDeListaEnVentaDePedido;

use Illuminate\Support\Facades\DB;

/**
 * Misión soporte-t205-m68, CA1: el endpoint de la m62 (`POST api/vender/articulos-para-recalcular-precios`)
 * sabe decir si cada renglón tiene precio COMPROBABLE en una lista.
 *
 * CONTRATO (PLAN §2.5 A): con `price_type_id` (y `moneda_id`, opcional) cada fila suma
 * `precio_en_lista: bool`; sin `price_type_id` la respuesta es la de siempre, sin esa clave. Una
 * lista que no es del dueño o no existe responde 422 con
 * «La lista de precios elegida no existe en este negocio.». Un precio nulo o 0 cuenta como «sin
 * precio» (pregunta P5 del plan, recomendada (a)).
 *
 * ESTADO ESPERADO ANTES DE IMPLEMENTAR:
 *  - ROJO: test_con_lista_dice_si_hay_precio, test_precio_cero_o_nulo_es_sin_precio y
 *    test_lista_ajena_422 (el endpoint de hoy ignora `price_type_id`: no trae `precio_en_lista` y
 *    contesta 200 con una lista ajena).
 *  - VERDE (guardia de la m62): test_sin_lista_respuesta_de_siempre.
 *
 * @group cambio_de_lista
 */
class Endpoint_precio_en_lista_Test extends CambioDeListaTestCase
{
    /**
     * Las dos filas de la respuesta, con un mensaje claro si el endpoint no contestó 200.
     *
     * @param  \Illuminate\Testing\TestResponse  $response
     * @return array
     */
    protected function filas_de($response)
    {
        $this->assertEquals(200, $response->getStatusCode(), 'El endpoint tenía que contestar 200. Cuerpo: '.substr($response->getContent(), 0, 600));

        $filas = $response->json('renglones');

        $this->assertCount(2, $filas, 'Una fila por renglón pedido, en el mismo orden.');

        return $filas;
    }

    /**
     * CA1: con MAYORISTA los dos renglones tienen precio; con PARCIAL, A sí y B/Negra no.
     *
     * @test
     */
    public function test_con_lista_dice_si_hay_precio()
    {
        $filas = $this->filas_de($this->pedir_precios_de_lista($this->mayorista));

        $this->assertArrayHasKey('precio_en_lista', $filas[0], 'Con price_type_id cada fila tiene que traer precio_en_lista.');
        $this->assertArrayHasKey('precio_en_lista', $filas[1], 'Con price_type_id cada fila tiene que traer precio_en_lista.');
        $this->assertTrue($filas[0]['precio_en_lista'], 'A tiene precio en MAYORISTA.');
        $this->assertTrue($filas[1]['precio_en_lista'], 'B/Negra tiene precio en MAYORISTA.');

        // Los precios que ya trae la fila (los que la SPA usa para precear) siguen siendo los de la lista.
        $this->assertEqualsWithDelta(self::A_EN_MAY, $this->precio_de_la_respuesta($filas[0], $this->mayorista->id), self::DELTA);
        $this->assertEqualsWithDelta(self::B_EN_MAY, $this->precio_de_la_respuesta($filas[1], $this->mayorista->id), self::DELTA);

        $filas = $this->filas_de($this->pedir_precios_de_lista($this->parcial));

        $this->assertArrayHasKey('precio_en_lista', $filas[1]);
        $this->assertTrue($filas[0]['precio_en_lista'], 'A tiene precio en PARCIAL.');
        $this->assertFalse($filas[1]['precio_en_lista'], 'B/Negra NO tiene fila en PARCIAL: no hay precio comprobable.');
    }

    /**
     * CA1: una fila de MAYORISTA con `final_price` 0 o nulo no es un precio comprobable.
     *
     * @test
     */
    public function test_precio_cero_o_nulo_es_sin_precio()
    {
        foreach ([0, null] as $valor) {

            DB::table('article_price_type')
                ->where('article_id', $this->article_a->id)
                ->where('price_type_id', $this->mayorista->id)
                ->update(['final_price' => $valor]);

            $filas = $this->filas_de($this->pedir_precios_de_lista($this->mayorista));

            $etiqueta = is_null($valor) ? 'nulo' : (string) $valor;

            $this->assertArrayHasKey('precio_en_lista', $filas[0], 'Con price_type_id cada fila tiene que traer precio_en_lista.');
            $this->assertFalse($filas[0]['precio_en_lista'], 'A con final_price '.$etiqueta.' en MAYORISTA no tiene precio comprobable.');
            $this->assertTrue($filas[1]['precio_en_lista'], 'B/Negra sigue teniendo precio: el cero de A no la contagia.');
        }
    }

    /**
     * CA1: un artículo inexistente vuelve con `motivo` `articulo_no_encontrado` y
     * `precio_en_lista` false (nunca true: no hay nada que preciar).
     *
     * @test
     */
    public function test_articulo_inexistente_no_tiene_precio_en_lista()
    {
        $response = $this->postJson(self::RUTA_RECALCULO, [
            'renglones'     => [['article_id' => 999999999, 'article_variant_id' => 0]],
            'price_type_id' => $this->mayorista->id,
        ]);

        $this->assertEquals(200, $response->getStatusCode(), 'Cuerpo: '.substr($response->getContent(), 0, 600));

        $fila = $response->json('renglones.0');

        $this->assertEquals('articulo_no_encontrado', $fila['motivo']);
        $this->assertArrayHasKey('precio_en_lista', $fila, 'Con price_type_id la fila de un artículo inexistente también trae precio_en_lista.');
        $this->assertFalse($fila['precio_en_lista']);
    }

    /**
     * CA1 (guardia de la m62): SIN `price_type_id` la respuesta es la de siempre y ninguna fila trae
     * la clave `precio_en_lista`.
     *
     * @test
     */
    public function test_sin_lista_respuesta_de_siempre()
    {
        $filas = $this->filas_de($this->pedir_precios_de_lista(null));

        foreach ($filas as $fila) {
            $this->assertArrayNotHasKey('precio_en_lista', $fila, 'Sin price_type_id la respuesta no puede traer la clave nueva (compatibilidad hacia atrás).');
            $this->assertNull($fila['motivo']);
        }
    }

    /**
     * CA1: una lista de OTRO dueño o inexistente responde 422 con el mensaje del contrato.
     *
     * @test
     */
    public function test_lista_ajena_422()
    {
        $otro_duenio = $this->cliente_de_otro_comercio()->user_id;

        $lista_ajena = $this->crear_lista('zz LISTA AJENA', 7);
        $lista_ajena->user_id = $otro_duenio;
        $lista_ajena->save();

        foreach ([$lista_ajena->id, 999999999] as $lista_id) {

            $response = $this->pedir_precios_de_lista(null, ['price_type_id' => $lista_id]);

            $this->assertEquals(422, $response->getStatusCode(), 'La lista '.$lista_id.' no es del negocio: tenía que dar 422. Cuerpo: '.substr($response->getContent(), 0, 400));
            $this->assertEquals('La lista de precios elegida no existe en este negocio.', $response->json('message'));
        }
    }
}
