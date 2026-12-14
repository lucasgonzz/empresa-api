<?php

namespace Tests\Feature\Meta;

use Illuminate\Support\Facades\Http;

/**
 * Misión meta-campanas-agente (14/12/2026), ETAPA E1 — CA14 del plan (D9): buscar intereses y ubicaciones y estimar
 * el tamaño del público. Son LECTURAS: no escriben nada en Meta.
 *
 * Contrato que fija (con las enmiendas 4 y 12 y `.mision/API-META.md` §6 y §7):
 *   - `buscar_intereses_en_meta {texto}` → `GET search` con `type=adinterest`, `q=<texto>`, `locale=es_LA`, `limit=25`
 *     y devuelve `{intereses: [{id, nombre, tamano}]}`.
 *   - `buscar_ubicaciones_en_meta {texto, tipos?}` → `GET search` con `type=adgeolocation`, `q`, `country_code=AR` y
 *     `location_types` (JSON) — por defecto `["country","region","city"]`; `tipos` acepta `pais`, `provincia`,
 *     `ciudad` — y devuelve `{ubicaciones: [{key, nombre, tipo, …}]}`.
 *   - `estimar_publico_en_meta {segmentacion, objetivo}` → `GET act_301/delivery_estimate` con `targeting_spec` (JSON de
 *     la segmentación) y `optimization_goal`; usa SÓLO `estimate_mau_lower_bound`, `estimate_mau_upper_bound` y
 *     `estimate_ready` (nunca `estimate_dau`, dado de baja) y devuelve `{minimo, maximo}`.
 *   - Un error de Graph (400…) vuelve como error CLARO del agente (con el mensaje de Meta), nunca como excepción.
 *   - Sin cuenta publicitaria elegida, la estimación lo dice y no sale ningún pedido.
 *
 * 🔴 Todo con `fake_meta()`: ningún test sale a Meta.
 *
 * @group meta
 */
class Segmentacion_y_estimacion_Test extends MetaTestCase
{
    /**
     * 🔴 CA14. Buscar intereses: el pedido sale como el contrato y el agente recibe `[{id, nombre, tamano}]`.
     *
     * @group meta
     * @test
     */
    public function buscar_intereses()
    {
        $this->conector_con_anuncios();
        $this->fake_meta([
            $this->patron_graph('search?*') => Http::response(['data' => [
                ['id' => '6003139266461', 'name' => 'Ferretería', 'audience_size_lower_bound' => 1000000, 'audience_size_upper_bound' => 1200000, 'path' => ['Intereses', 'Negocios'], 'topic' => 'Negocios'],
                ['id' => '6003348604581', 'name' => 'Bricolaje', 'audience_size_lower_bound' => 3000000, 'audience_size_upper_bound' => 3500000, 'path' => ['Intereses', 'Hobbies'], 'topic' => 'Hobbies'],
            ]], 200),
        ]);

        $resultado = $this->herramienta('buscar_intereses_en_meta', ['texto' => 'ferretería']);

        $this->assertFalse($resultado['rechazada'], $resultado['texto']);

        $pedido = $this->pedido_a('GET', 'search');
        $this->assertNotNull($pedido, 'Tiene que llamar a GET search.');
        $this->assertSame(self::TOKEN, $this->bearer_de($pedido));

        $query = $this->query_de($pedido);
        $this->assertSame('adinterest', $query['type']);
        $this->assertSame('ferretería', $query['q']);
        $this->assertSame('es_LA', $query['locale']);
        $this->assertSame('25', (string) $query['limit']);

        $intereses = $resultado['datos']['intereses'];
        $this->assertCount(2, $intereses);
        $this->assertSame('6003139266461', (string) $intereses[0]['id']);
        $this->assertSame('Ferretería', $intereses[0]['nombre']);
        $this->assertArrayHasKey('tamano', $intereses[0], 'Cada interés trae su tamaño estimado.');
        $this->assertNotNull($intereses[0]['tamano']);
        $this->assertSame('Bricolaje', $intereses[1]['nombre']);

        $this->assertSame([], $this->escrituras_a_graph());
    }

    /**
     * 🔴 CA14. Buscar ubicaciones: `type=adgeolocation`, país AR y los tipos pedidos (por defecto país, provincia y
     * ciudad); el agente recibe la `key` que después usa el embudo.
     *
     * @group meta
     * @test
     */
    public function buscar_ubicaciones()
    {
        $this->conector_con_anuncios();
        $this->fake_meta([
            $this->patron_graph('search?*') => Http::response(['data' => [
                ['key' => '2420605', 'name' => 'Rafaela', 'type' => 'city', 'country_code' => 'AR', 'region' => 'Santa Fe', 'region_id' => 2515, 'supports_city' => true, 'supports_region' => true],
            ]], 200),
        ]);

        // Por defecto.
        $resultado = $this->herramienta('buscar_ubicaciones_en_meta', ['texto' => 'Rafaela']);

        $this->assertFalse($resultado['rechazada'], $resultado['texto']);

        $query = $this->query_de($this->pedido_a('GET', 'search'));
        $this->assertSame('adgeolocation', $query['type']);
        $this->assertSame('Rafaela', $query['q']);
        $this->assertSame('AR', $query['country_code']);
        $this->assertEqualsCanonicalizing(['country', 'region', 'city'], $this->decodificado($query['location_types']));

        $ubicaciones = $resultado['datos']['ubicaciones'];
        $this->assertCount(1, $ubicaciones);
        $this->assertSame('2420605', (string) $ubicaciones[0]['key']);
        $this->assertSame('Rafaela', $ubicaciones[0]['nombre']);
        $this->assertSame('city', $ubicaciones[0]['tipo']);

        $this->assertSame([], $this->escrituras_a_graph());
    }

    /**
     * 🔴 CA14. Con `tipos` el pedido sólo pide esos (`ciudad` → `city`).
     *
     * @group meta
     * @test
     */
    public function buscar_ubicaciones_solo_ciudades()
    {
        $this->conector_con_anuncios();
        $this->fake_meta([
            $this->patron_graph('search?*') => Http::response(['data' => []], 200),
        ]);

        $resultado = $this->herramienta('buscar_ubicaciones_en_meta', ['texto' => 'Rafaela', 'tipos' => ['ciudad']]);

        $this->assertFalse($resultado['rechazada'], $resultado['texto']);
        $this->assertSame(['city'], $this->decodificado($this->query_de($this->pedido_a('GET', 'search'))['location_types']));
    }

    /**
     * 🔴 CA14 + enmienda 12. Estimar el público: manda `targeting_spec` y `optimization_goal`, usa sólo los tres
     * campos vigentes (nunca `estimate_dau`) y devuelve `{minimo, maximo}` y lo muestra.
     *
     * @group meta
     * @test
     */
    public function estimar_publico()
    {
        $this->conector_con_anuncios();
        $this->fake_meta([
            $this->patron_graph('act_301/delivery_estimate*') => Http::response(['data' => [[
                'estimate_ready' => true, 'estimate_mau_lower_bound' => 100000, 'estimate_mau_upper_bound' => 120000,
            ]]], 200),
        ]);

        $segmentacion = [
            'geo_locations' => ['countries' => ['AR']],
            'age_min'       => 25,
            'flexible_spec' => [['interests' => [['id' => '6003139266461', 'name' => 'Ferretería']]]],
        ];

        $resultado = $this->herramienta('estimar_publico_en_meta', ['segmentacion' => $segmentacion, 'objetivo' => 'CONVERSATIONS']);

        $this->assertFalse($resultado['rechazada'], $resultado['texto']);

        $pedido = $this->pedido_a('GET', 'act_301/delivery_estimate');
        $this->assertNotNull($pedido, 'Tiene que leer act_301/delivery_estimate.');
        $this->assertSame(self::TOKEN, $this->bearer_de($pedido));

        $query = $this->query_de($pedido);
        $this->assertEquals($segmentacion, $this->decodificado($query['targeting_spec']));
        $this->assertSame('CONVERSATIONS', $query['optimization_goal']);
        $this->assertStringNotContainsString('estimate_dau', $pedido->url(), 'estimate_dau está dado de baja: nunca se pide.');

        $this->assertSame(100000, (int) $resultado['datos']['minimo']);
        $this->assertSame(120000, (int) $resultado['datos']['maximo']);
        $this->assertStringContainsString('120000', $resultado['texto'], 'El agente recibe el máximo y el mínimo.');

        $this->assertSame([], $this->escrituras_a_graph());
    }

    /**
     * 🔴 CA14. Un 400 de Graph vuelve como error claro con el mensaje de Meta (no una excepción), en las tres lecturas.
     *
     * @group meta
     * @test
     */
    public function error_de_graph_es_un_error_claro()
    {
        $this->conector_con_anuncios();
        $this->fake_meta([
            $this->patron_graph('search?*')                   => Http::response($this->error_de_graph(100, 'Parámetro inválido de prueba'), 400),
            $this->patron_graph('act_301/delivery_estimate*') => Http::response($this->error_de_graph(100, 'Segmentación inválida de prueba'), 400),
        ]);

        $intereses = $this->herramienta('buscar_intereses_en_meta', ['texto' => 'ferretería']);
        $this->assertRechazada($intereses, 'Un 400 al buscar intereses');
        $this->assertStringContainsString('Parámetro inválido de prueba', $intereses['texto']);

        $ubicaciones = $this->herramienta('buscar_ubicaciones_en_meta', ['texto' => 'Rafaela']);
        $this->assertRechazada($ubicaciones, 'Un 400 al buscar ubicaciones');
        $this->assertStringContainsString('Parámetro inválido de prueba', $ubicaciones['texto']);

        $estimacion = $this->herramienta('estimar_publico_en_meta', ['segmentacion' => ['geo_locations' => ['countries' => ['AR']]], 'objetivo' => 'CONVERSATIONS']);
        $this->assertRechazada($estimacion, 'Un 400 al estimar');
        $this->assertStringContainsString('Segmentación inválida de prueba', $estimacion['texto']);

        $this->assertSame([], $this->escrituras_a_graph());
    }

    /**
     * 🔴 CA14. Sin cuenta publicitaria elegida la estimación lo dice con el motivo de siempre y no sale ningún pedido.
     *
     * @group meta
     * @test
     */
    public function sin_cuenta_publicitaria_no_estima()
    {
        $this->conector_con_anuncios(['cuenta_publicitaria_id' => null, 'cuenta_publicitaria_nombre' => null, 'cuenta_publicitaria_moneda' => null]);
        $this->fake_meta();

        $resultado = $this->herramienta('estimar_publico_en_meta', ['segmentacion' => ['geo_locations' => ['countries' => ['AR']]], 'objetivo' => 'CONVERSATIONS']);

        $this->assertRechazada($resultado, 'Sin cuenta publicitaria no hay estimación');
        $this->assertStringContainsString('elegí la cuenta publicitaria en Integraciones → Facebook e Instagram', $resultado['texto']);
        $this->assertSame([], $this->pedidos_a_graph());
    }
}
