<?php

namespace Tests\Feature\DescripcionesIa;

use App\Models\SerperUsageEvent;
use Illuminate\Support\Facades\Http;

/**
 * Misión asistente-diario-20261206, unidad U4 (G6, alta) — «generar descripción con IA… no reconoce el producto… con todos».
 *
 * 🔴 EL CASO REAL (Ferre Total, conv. 126): el botón «Generar descripción con IA» respondía «No se encontró información confiable
 * sobre este producto» con TODOS los artículos. La búsqueda de descripciones sólo usaba Google Custom Search; cualquier error de
 * Google (key sin permiso, referrer bloqueado, API deshabilitada, 4xx/5xx) se tragaba como «sin resultados» (`return [];`) y el
 * controlador lo traducía a «No se encontró información sobre este producto». Las imágenes ya migraron a Serper
 * (`ImageSearchProviderFactory::clave_serper_para()`); las descripciones nunca.
 *
 * Contrato:
 *  - dueño con clave de Serper: la búsqueda web va a Serper (no se llama a googleapis.com) y registra su consumo en
 *    `serper_usage_events` con `process = descripcion_articulo`;
 *  - sin clave de Serper: Google Custom Search como hoy, pero si TODAS las consultas fallan por error (no por «cero resultados»)
 *    el preview responde 200 `{found: false, search_error: true, reason: <mensaje claro>}` (claves agregadas: compatible);
 *  - un buscador que responde bien sin resultados sigue siendo «no encontrado», sin `search_error`.
 *
 * Nada sale a la red: Google, Serper y Anthropic se simulan con `Http::fake`.
 *
 * IMPORTANTE (PHP 7.4): nada de `?->`, `match`, `str_contains` ni argumentos nombrados.
 */
class Busqueda_con_serper_y_error_del_buscador_Test extends DescripcionesIaTestCase
{
    /** La clave de Serper del dueño (32 a 64 caracteres alfanuméricos, como la valida el admin). */
    const CLAVE_DEL_DUENO = 'serperDelDueno0123456789abcdefABCD';

    /** El mensaje claro cuando el buscador falla (no es que no reconozca el producto). */
    const MENSAJE_DEL_BUSCADOR = 'El buscador de productos no está respondiendo; avisá a soporte (no es que no reconozca el producto).';

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.anthropic.api_key'     => 'clave-anthropic-de-prueba-u254',
            'services.google_search.api_key' => 'clave-google-de-prueba',
            'services.serper.api_key'        => '',
        ]);
    }

    /**
     * La respuesta de Anthropic con una descripción válida (el sintetizador).
     *
     * @return array
     */
    protected function respuesta_de_anthropic()
    {
        return [
            'model'   => 'claude-de-prueba',
            'content' => [[
                'type' => 'text',
                'text' => json_encode([
                    'found'      => true,
                    'confidence' => 'medium',
                    'sections'   => [['title' => 'Descripción', 'content' => 'Taladro percutor de 550 W con mandril de 13 mm.']],
                    'sources'    => [['url' => 'https://www.ejemplo.com.ar/taladro', 'title' => 'Ficha de ejemplo']],
                ]),
            ]],
            'usage'   => ['input_tokens' => 100, 'output_tokens' => 50],
        ];
    }

    /**
     * Los pedidos grabados cuya URL contiene el texto.
     *
     * @param  string  $host
     * @return int
     */
    protected function pedidos_a($host)
    {
        $cantidad = 0;

        foreach (Http::recorded() as $par) {
            if (strpos($par[0]->url(), $host) !== false) {
                $cantidad++;
            }
        }

        return $cantidad;
    }

    /**
     * 🔴 CA13 (reproduce G6): el dueño tiene clave de Serper; Google responde 403 y Serper responde 2 resultados; Anthropic devuelve
     * una sección válida. El preview responde `found: true` con la sección, y NO se llamó a `googleapis.com`. Hoy busca sólo en Google
     * y da `found: false`.
     *
     * @test
     * @group descripciones_ia
     */
    public function test_con_clave_de_serper_busca_en_serper()
    {
        $this->owner->serper_api_key = self::CLAVE_DEL_DUENO;
        $this->owner->save();

        Http::fake([
            'www.googleapis.com/*'   => Http::response(['error' => ['code' => 403, 'message' => 'API key sin permiso']], 403),
            'google.serper.dev/*'    => Http::response(['organic' => [
                ['title' => 'Taladro percutor 550 W', 'snippet' => 'Taladro percutor de 550 W, mandril de 13 mm.', 'link' => 'https://www.ejemplo.com.ar/taladro'],
                ['title' => 'Taladro 550 W — ficha técnica', 'snippet' => 'Potencia 550 W, velocidad variable.', 'link' => 'https://www.otro.com.ar/taladro-550'],
            ]], 200),
            'api.anthropic.com/*'    => Http::response($this->respuesta_de_anthropic(), 200),
            '*'                      => Http::response(['error' => 'host sin stub'], 500),
        ]);

        $articulo = $this->crear_articulo('Taladro percutor 550 W');

        $respuesta = $this->postJson('api/article-description-ai/preview/' . $articulo->id);

        $respuesta->assertStatus(200);

        $this->assertTrue($respuesta->json('found'), 'Con Serper encuentra: ' . $respuesta->getContent());
        $this->assertSame('Taladro percutor de 550 W con mandril de 13 mm.', $respuesta->json('sections.0.content'));
        $this->assertSame(0, $this->pedidos_a('googleapis.com'), 'Con clave de Serper no se llama a Google.');
        $this->assertGreaterThanOrEqual(1, $this->pedidos_a('google.serper.dev'));

        // La clave del dueño es la que sale en el header.
        $claves = [];

        foreach (Http::recorded() as $par) {
            if (strpos($par[0]->url(), 'google.serper.dev') !== false) {
                $claves[] = $par[0]->header('X-API-KEY')[0];
            }
        }

        $this->assertSame([self::CLAVE_DEL_DUENO], array_values(array_unique($claves)));
    }

    /**
     * 🔴 CA14 (mensaje claro): el dueño NO tiene clave de Serper y Google responde 403 a todas las consultas: 200 con `found: false`,
     * `search_error: true` y el `reason` claro. Hoy el `reason` es «No se encontro informacion sobre este producto.».
     *
     * @test
     * @group descripciones_ia
     */
    public function test_error_del_buscador_no_se_disfraza_de_no_encontrado()
    {
        Http::fake([
            'www.googleapis.com/*' => Http::response(['error' => ['code' => 403, 'message' => 'API key sin permiso']], 403),
            'api.anthropic.com/*'  => Http::response($this->respuesta_de_anthropic(), 200),
            '*'                    => Http::response(['error' => 'host sin stub'], 500),
        ]);

        $articulo = $this->crear_articulo('Taladro percutor 550 W');

        $respuesta = $this->postJson('api/article-description-ai/preview/' . $articulo->id);

        $respuesta->assertStatus(200);

        $this->assertFalse($respuesta->json('found'));
        $this->assertTrue((bool) $respuesta->json('search_error'), 'El error del buscador se dice: ' . $respuesta->getContent());
        $this->assertSame(self::MENSAJE_DEL_BUSCADOR, $respuesta->json('reason'));
        $this->assertFalse((bool) $respuesta->json('quota_reached'), 'Claves de siempre: quota_reached sigue y es false.');
        $this->assertSame(0, $this->pedidos_a('api.anthropic.com'), 'Sin evidencia no se llama a la IA.');
        $this->assertGreaterThanOrEqual(1, $this->pedidos_a('googleapis.com'), 'Sin clave de Serper se intentó con Google.');
    }

    /**
     * 🔴 CA15: un buscador que responde BIEN sin resultados (Serper `organic: []`) sigue siendo «no encontrado»: `found: false` SIN
     * `search_error` y con el `reason` de hoy. Y el consumo queda en `serper_usage_events` con `process = descripcion_articulo`.
     *
     * @test
     * @group descripciones_ia
     */
    public function test_sin_resultados_sigue_siendo_no_encontrado_y_se_registra_el_consumo()
    {
        $this->owner->serper_api_key = self::CLAVE_DEL_DUENO;
        $this->owner->save();

        Http::fake([
            'google.serper.dev/*' => Http::response(['organic' => []], 200),
            'api.anthropic.com/*' => Http::response($this->respuesta_de_anthropic(), 200),
            '*'                   => Http::response(['error' => 'host sin stub'], 500),
        ]);

        $articulo = $this->crear_articulo('Producto inexistente XJ-9000');

        $antes = SerperUsageEvent::where('user_id', $this->owner->id)->where('process', 'descripcion_articulo')->count();

        $respuesta = $this->postJson('api/article-description-ai/preview/' . $articulo->id);

        $respuesta->assertStatus(200);

        $this->assertFalse($respuesta->json('found'));
        $this->assertSame('No se encontro informacion sobre este producto.', $respuesta->json('reason'), 'El reason de hoy.');
        $this->assertArrayNotHasKey('search_error', $respuesta->json(), 'Cero resultados NO es un error del buscador.');
        $this->assertSame(0, $this->pedidos_a('googleapis.com'));

        $despues = SerperUsageEvent::where('user_id', $this->owner->id)->where('process', 'descripcion_articulo')->count();

        $this->assertSame($antes + 1, $despues, 'Una búsqueda de Serper, una fila de consumo con process descripcion_articulo.');
    }
}
