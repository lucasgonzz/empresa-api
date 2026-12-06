<?php

namespace Tests\Feature\DescripcionesIa;

use Illuminate\Support\Facades\Http;

/**
 * Misión asistente-diario-20261206, revisión 1: si Serper responde 200 sin la clave `organic` (una búsqueda sin resultados),
 * es «no encontrado» y NO un error del buscador. Un error de verdad (HTTP no exitoso) sigue siendo `search_error`.
 *
 * IMPORTANTE (PHP 7.4): nada de nullsafe, match, str_contains ni argumentos nombrados.
 */
class Serper_sin_lista_organic_Test extends DescripcionesIaTestCase
{
    /** La clave de Serper del dueño de prueba. */
    const CLAVE_DEL_DUENO = 'serperDelDueno0123456789abcdefABCD';

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.anthropic.api_key' => 'clave-anthropic-de-prueba',
            'services.serper.api_key'    => '',
        ]);

        $this->owner->serper_api_key = self::CLAVE_DEL_DUENO;
        $this->owner->save();
    }

    /**
     * @test
     * @group descripciones_ia
     */
    public function test_200_sin_organic_es_no_encontrado_y_no_error_del_buscador()
    {
        Http::fake([
            'google.serper.dev/*' => Http::response(['searchParameters' => ['q' => 'x']], 200),
            '*'                   => Http::response(['error' => 'host sin stub'], 500),
        ]);

        $articulo = $this->crear_articulo('Producto sin resultados XJ-1');

        $respuesta = $this->postJson('api/article-description-ai/preview/' . $articulo->id);

        $respuesta->assertStatus(200);

        $this->assertFalse($respuesta->json('found'));
        $this->assertArrayNotHasKey('search_error', $respuesta->json(), 'Un 200 sin organic no es un error del buscador.');
        $this->assertSame('No se encontro informacion sobre este producto.', $respuesta->json('reason'));
    }

    /**
     * @test
     * @group descripciones_ia
     */
    public function test_un_http_de_error_sigue_siendo_error_del_buscador()
    {
        Http::fake([
            'google.serper.dev/*' => Http::response(['message' => 'Unauthorized'], 403),
            '*'                   => Http::response(['error' => 'host sin stub'], 500),
        ]);

        $articulo = $this->crear_articulo('Producto con error XJ-2');

        $respuesta = $this->postJson('api/article-description-ai/preview/' . $articulo->id);

        $this->assertTrue((bool) $respuesta->json('search_error'), $respuesta->getContent());
    }
}
