<?php

namespace Tests\Feature\Meta;

use Illuminate\Support\Facades\Http;

/**
 * Misión meta-campanas-agente (14/12/2026), ronda 1 de E3/E4, hallazgo 2: los reels de Instagram no informan duración, así que
 * no tienen retención y nunca entraban a la propuesta de «frío» (un comercio sólo con Instagram recibía `frio: []`).
 *
 * Contrato que fija:
 *   - Un reel de Instagram es elegible para el frío si su tiempo promedio de visualización (`ig_reels_avg_watch_time`) es de
 *     3 s o más (supera el gancho); entre los elegibles se ordena por reproducciones, de mayor a menor.
 *   - `retencion_pct` de Instagram sigue en null y cada video de Instagram trae `criterio`: el texto que explica que Instagram no
 *     informa la duración y que se usó el tiempo promedio de visualización.
 *   - Facebook no cambia (retención con 100 reproducciones o más).
 *
 * 🔴 Todo con `fake_meta()`: ningún test sale a Meta.
 *
 * @group meta
 */
class Propuesta_con_reels_de_instagram_Test extends MetaTestCase
{
    /**
     * Las métricas de un reel tal como las devuelve Graph.
     *
     * @param  int  $reproducciones
     * @param  int  $milisegundos  `ig_reels_avg_watch_time`.
     * @return \Illuminate\Http\Client\PromiseInterface|\GuzzleHttp\Promise\PromiseInterface
     */
    protected function insights_de_reel($reproducciones, $milisegundos)
    {
        return Http::response(['data' => [
            ['name' => 'views', 'period' => 'lifetime', 'values' => [['value' => $reproducciones]]],
            ['name' => 'ig_reels_avg_watch_time', 'period' => 'lifetime', 'values' => [['value' => $milisegundos]]],
        ]], 200);
    }

    /**
     * 🔴 Con sólo reels de Instagram (la Página sin videos), el de 5 s de promedio entra al frío aunque tenga menos reproducciones,
     * y el de 1 s no; todos los reels traen el criterio y la retención en null.
     *
     * @group meta
     * @test
     */
    public function el_frio_propone_el_reel_que_supera_el_gancho()
    {
        $this->conector_con_metricas();

        $fila = function ($id) {
            return [
                'id' => $id, 'caption' => 'Reel ' . $id, 'media_type' => 'VIDEO', 'media_product_type' => 'REELS',
                'timestamp' => '2026-12-15T10:00:00+0000', 'permalink' => 'https://www.instagram.com/reel/' . $id . '/',
                'like_count' => 5, 'comments_count' => 1,
            ];
        };

        $this->fake_meta($this->stubs_de_videos_de_redes([
            $this->patron_graph('101/videos*')     => Http::response(['data' => []], 200),
            $this->patron_graph('201/media?*')     => Http::response(['data' => [$fila('9101'), $fila('9102')]], 200),
            $this->patron_graph('9101/insights*')  => $this->insights_de_reel(300, 5000),
            $this->patron_graph('9102/insights*')  => $this->insights_de_reel(4000, 1000),
        ]));

        $resultado = $this->herramienta('consultar_videos_de_redes', []);

        $this->assertFalse($resultado['rechazada'], $resultado['texto']);

        $videos = $this->videos_por_id($resultado);

        $this->assertSame(['9101'], $resultado['datos']['propuesta']['frio'], 'Entra el de 5 s de promedio y no el de 1 s, aunque éste tenga más reproducciones.');

        foreach (['9101', '9102'] as $id) {

            $this->assertArrayHasKey($id, $videos);
            $this->assertNull($videos[$id]['retencion_pct'], 'Instagram no informa la duración: no hay retención.');
            $this->assertArrayHasKey('criterio', $videos[$id], 'Cada video de Instagram explica con qué criterio se lo evalúa.');
            $this->assertStringContainsString('Instagram no informa la duración', $videos[$id]['criterio']);
            $this->assertStringContainsString('tiempo promedio de visualización', $videos[$id]['criterio']);
        }
    }
}
