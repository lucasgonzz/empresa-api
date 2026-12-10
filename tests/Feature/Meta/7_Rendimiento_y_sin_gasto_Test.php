<?php

namespace Tests\Feature\Meta;

use App\Services\AsistenteIa\HerramientasDeMeta;
use App\Services\Meta\MetaGraphClient;
use App\Services\Meta\MetaOperacionNoPermitidaException;
use Illuminate\Support\Facades\Http;

/**
 * Misión meta-conexion-clientes (10/12/2026) — CA16 y CA17 del plan: leer el rendimiento de los anuncios y la
 * garantía MECÁNICA de que el agente no puede gastar plata.
 *
 * Contrato que fija:
 *   - `consultar_rendimiento_de_anuncios {desde, hasta}` lee `act_x/insights` de la cuenta publicitaria elegida
 *     (C7: `level=campaign`, `time_range={"since","until"}`, `fields` con spend, reach, impressions, clicks,
 *     actions y campaign_name; Bearer) y devuelve `{cuenta, moneda, desde, hasta, campanas[], totales}`. Sin
 *     fechas, los últimos 7 días; más de 90 días o sin cuenta elegida es un error con el motivo.
 *   - `MetaGraphClient` tiene una LISTA BLANCA de escrituras (`POST {page}/feed`, `POST {page}/photos`,
 *     `POST {ig}/media`, `POST {ig}/media_publish`, `DELETE me/permissions`): cualquier otra escritura lanza
 *     `MetaOperacionNoPermitidaException` ANTES de salir el pedido. Activar, pausar, crear campañas o tocar
 *     presupuestos queda para otra misión y NO es alcanzable.
 *   - Ninguna herramienta del agente se llama activar/pausar/campaña/presupuesto, y la descripción del
 *     rendimiento deriva al «Administrador de anuncios».
 *
 * Supuesto de forma del cliente (el plan fija su comportamiento, no su firma): `new MetaGraphClient($token)` con
 * los métodos `get($ruta, array $query)`, `post($ruta, array $datos)` y `delete($ruta, array $datos)`; las rutas
 * son relativas a la versión de Graph (`act_301/campaigns`).
 *
 * 🔴 Todo con `fake_meta()`: ningún test sale a Meta.
 *
 * @group meta
 */
class Rendimiento_y_sin_gasto_Test extends MetaTestCase
{
    /**
     * Las dos campañas de la escena, con su gasto, alcance, impresiones, clics y conversaciones iniciadas.
     *
     * @return array
     */
    protected function insights_de_dos_campanas()
    {
        return ['data' => [
            [
                'campaign_name' => 'Campaña Verano',
                'spend'         => '1234.56',
                'reach'         => '1000',
                'impressions'   => '2500',
                'clicks'        => '80',
                'actions'       => [['action_type' => 'onsite_conversion.messaging_conversation_started_7d', 'value' => '12']],
            ],
            [
                'campaign_name' => 'Campaña Herramientas',
                'spend'         => '765.44',
                'reach'         => '400',
                'impressions'   => '900',
                'clicks'        => '20',
                'actions'       => [['action_type' => 'onsite_conversion.messaging_conversation_started_7d', 'value' => '3']],
            ],
        ]];
    }

    /**
     * 🔴 CA16. El rendimiento por campaña: el pedido sale con los parámetros de C7 y el agente recibe las dos
     * campañas con sus números ya convertidos y los totales sumados.
     *
     * @group meta
     * @test
     */
    public function rendimiento_por_campana_con_totales()
    {
        $this->conector_meta_conectado();
        $this->fake_meta([
            $this->patron_graph('act_301/insights*') => Http::response($this->insights_de_dos_campanas(), 200),
        ]);

        $resultado = $this->herramienta('consultar_rendimiento_de_anuncios', ['desde' => '2026-12-01', 'hasta' => '2026-12-15']);

        $this->assertFalse($resultado['rechazada'], $resultado['texto']);

        // C7: el pedido a Graph.
        $pedido = $this->pedido_a('GET', 'act_301/insights');
        $this->assertNotNull($pedido, 'Tiene que leer act_301/insights.');
        $this->assertSame(self::TOKEN, $this->bearer_de($pedido));

        $query = $this->query_de($pedido);
        $this->assertSame('campaign', $query['level']);
        $this->assertSame(['since' => '2026-12-01', 'until' => '2026-12-15'], json_decode($query['time_range'], true));

        foreach (['spend', 'reach', 'impressions', 'clicks', 'actions', 'campaign_name'] as $campo) {
            $this->assertStringContainsString($campo, $query['fields'], 'El pedido tiene que pedir el campo ' . $campo . '.');
        }

        $this->assertSame([], $this->escrituras_a_graph(), 'Leer el rendimiento no escribe nada en Meta.');

        // Lo que recibe el agente.
        $datos = $resultado['datos'];
        $this->assertIsArray($datos, 'El resultado tiene que ser un JSON: ' . $resultado['texto']);
        $this->assertSame('Cuenta Principal', $datos['cuenta']);
        $this->assertSame('ARS', $datos['moneda']);
        $this->assertSame('2026-12-01', $datos['desde']);
        $this->assertSame('2026-12-15', $datos['hasta']);

        $this->assertCount(2, $datos['campanas']);
        $this->assertStringContainsString('Campaña Verano', $resultado['texto']);
        $this->assertStringContainsString('Campaña Herramientas', $resultado['texto']);

        $primera = $datos['campanas'][0];
        $this->assertEquals(1234.56, $primera['gasto']);
        $this->assertSame(1000, $primera['alcance']);
        $this->assertSame(2500, $primera['impresiones']);
        $this->assertSame(80, $primera['clics']);
        $this->assertSame([['tipo' => 'conversaciones iniciadas', 'cantidad' => 12]], $primera['resultados']);

        $segunda = $datos['campanas'][1];
        $this->assertEquals(765.44, $segunda['gasto']);
        $this->assertSame(400, $segunda['alcance']);
        $this->assertSame([['tipo' => 'conversaciones iniciadas', 'cantidad' => 3]], $segunda['resultados']);

        $this->assertEqualsWithDelta(2000.00, $datos['totales']['gasto'], 0.001);
        $this->assertSame(3400, $datos['totales']['impresiones']);
        $this->assertSame(100, $datos['totales']['clics']);
    }

    /**
     * 🔴 CA16. Sin fechas, los últimos 7 días contados desde hoy (17/12/2026).
     *
     * @group meta
     * @test
     */
    public function sin_fechas_son_los_ultimos_7_dias()
    {
        $this->conector_meta_conectado();
        $this->fake_meta([
            $this->patron_graph('act_301/insights*') => Http::response($this->insights_de_dos_campanas(), 200),
        ]);

        $resultado = $this->herramienta('consultar_rendimiento_de_anuncios', []);

        $this->assertFalse($resultado['rechazada'], $resultado['texto']);

        $rango = json_decode($this->query_de($this->pedido_a('GET', 'act_301/insights'))['time_range'], true);

        $this->assertContains($rango['since'], ['2026-12-10', '2026-12-11'], 'La ventana es de 7 días hacia atrás desde hoy.');
        $this->assertContains($rango['until'], ['2026-12-16', '2026-12-17']);
    }

    /**
     * 🔴 CA16. Un rango de más de 90 días y una cuenta publicitaria sin elegir son errores con el motivo, y en
     * ninguno sale un pedido a Graph.
     *
     * @group meta
     * @test
     */
    public function rango_y_cuenta_faltante()
    {
        $conector = $this->conector_meta_conectado();
        $this->fake_meta([
            $this->patron_graph('act_301/insights*') => Http::response($this->insights_de_dos_campanas(), 200),
        ]);

        // Más de 90 días.
        $largo = $this->herramienta('consultar_rendimiento_de_anuncios', ['desde' => '2026-01-01', 'hasta' => '2026-12-15']);

        $this->assertRechazada($largo, 'Un rango de casi un año se rechaza');
        $this->assertSame([], $this->pedidos_a_graph());

        // Sin cuenta publicitaria elegida.
        $conector->update(['extra_config' => $this->extra_config_conectada([
            'cuenta_publicitaria_id' => null, 'cuenta_publicitaria_nombre' => null, 'cuenta_publicitaria_moneda' => null,
        ])]);

        $sin_cuenta = $this->herramienta('consultar_rendimiento_de_anuncios', ['desde' => '2026-12-01', 'hasta' => '2026-12-15']);

        $this->assertRechazada($sin_cuenta, 'Sin cuenta publicitaria elegida se rechaza');
        $this->assertStringContainsString('elegí la cuenta publicitaria en Integraciones → Facebook e Instagram', $sin_cuenta['texto']);
        $this->assertSame([], $this->pedidos_a_graph());
    }

    /**
     * 🔴 CA17. El cliente de Graph corta cualquier escritura que no esté en la lista blanca ANTES de que salga el
     * pedido: crear campañas o conjuntos, activar/pausar (POST a un id suelto) y borrar un objeto. Las cinco
     * escrituras permitidas, en cambio, pasan.
     *
     * @group meta
     * @test
     */
    public function cliente_rechaza_escrituras_de_anuncios_sin_salir()
    {
        $this->fake_meta([
            $this->patron_graph('101/feed*')         => Http::response(['id' => '101_7'], 200),
            $this->patron_graph('101/photos*')       => Http::response(['id' => '9'], 200),
            $this->patron_graph('201/media')         => Http::response(['id' => 'c1'], 200),
            $this->patron_graph('201/media_publish') => Http::response(['id' => 'm1'], 200),
            $this->patron_graph('me/permissions*')   => Http::response(['success' => true], 200),
        ]);

        $cliente = new MetaGraphClient(self::TOKEN);

        // Escrituras de anuncios: todas se cortan sin salir.
        $prohibidas = [
            ['post', 'act_301/campaigns', ['name' => 'Campaña nueva', 'objective' => 'OUTCOME_LEADS']],
            ['post', '123456', ['status' => 'ACTIVE']],
            ['post', '123456', ['status' => 'PAUSED']],
            ['post', '123456', ['daily_budget' => 99999]],
            ['post', 'act_301/adsets', ['name' => 'Conjunto', 'daily_budget' => 1000]],
            ['post', 'act_301/ads', ['name' => 'Anuncio']],
            ['delete', '123456', []],
        ];

        foreach ($prohibidas as $caso) {
            list($metodo, $ruta, $datos) = $caso;

            try {
                $cliente->{$metodo}($ruta, $datos);

                $this->fail('Tenía que lanzar MetaOperacionNoPermitidaException: ' . strtoupper($metodo) . ' ' . $ruta);
            } catch (MetaOperacionNoPermitidaException $e) {
                $this->assertTrue(true);
            }
        }

        Http::assertNothingSent();

        // Las cinco permitidas salen (la lista blanca no es un "no" a todo).
        $cliente->post('101/feed', ['message' => 'Hola']);
        $cliente->post('101/photos', ['url' => 'https://cdn.ejemplo.test/a.jpg', 'message' => 'Hola']);
        $cliente->post('201/media', ['image_url' => 'https://cdn.ejemplo.test/a.jpg', 'caption' => 'Hola']);
        $cliente->post('201/media_publish', ['creation_id' => 'c1']);
        $cliente->delete('me/permissions', []);

        $this->assertCount(5, $this->escrituras_a_graph(), 'Las cinco escrituras de la lista blanca tienen que salir.');
    }

    /**
     * 🔴 CA17. Ningún nombre de herramienta de Meta habla de activar, pausar, campañas o presupuestos como acción;
     * son exactamente las cuatro del plan; y la descripción del rendimiento dice que eso no se puede todavía y
     * deriva al «Administrador de anuncios».
     *
     * @group meta
     * @test
     */
    public function ninguna_herramienta_gasta_y_la_descripcion_deriva()
    {
        $this->assertSame(self::HERRAMIENTAS, HerramientasDeMeta::nombres(), 'Las herramientas de Meta son exactamente las cuatro del plan.');

        foreach (HerramientasDeMeta::nombres() as $nombre) {
            $this->assertDoesNotMatchRegularExpression(
                '/activar|pausar|presupuesto|campana|campaña|duplicar|reanudar|crear_anuncio/',
                $nombre,
                'La herramienta ' . $nombre . ' no puede sonar a algo que gasta plata.'
            );
            $this->assertTrue(HerramientasDeMeta::maneja($nombre));
        }

        $this->assertFalse(HerramientasDeMeta::maneja('activar_campana'));

        $descripciones = [];
        foreach (HerramientasDeMeta::definiciones() as $definicion) {
            $descripciones[$definicion['name']] = $definicion['description'];
        }

        $this->assertArrayHasKey('consultar_rendimiento_de_anuncios', $descripciones);
        $this->assertStringContainsString(
            'Administrador de anuncios',
            $descripciones['consultar_rendimiento_de_anuncios'],
            'La descripción tiene que derivar al Administrador de anuncios de Meta.'
        );
    }

    /**
     * 🔴 CA17. Lo que ve el modelo en un turno del dueño conectado: ninguna herramienta (ni de Meta ni del resto)
     * activa, pausa o crea campañas, y si el modelo inventa una («Activá la campaña X») el motor la rechaza como
     * desconocida sin que salga nada a Meta.
     *
     * @group meta
     * @test
     */
    public function el_agente_no_puede_activar_ni_pausar_campanas()
    {
        $this->conector_meta_conectado();
        $this->fake_meta();

        $nombres = $this->nombres_de_herramientas($this->turno_del_agente());

        $this->assertContains('consultar_rendimiento_de_anuncios', $nombres);

        foreach ($nombres as $nombre) {
            if ($nombre === 'consultar_rendimiento_de_anuncios') {
                continue;
            }

            $this->assertDoesNotMatchRegularExpression(
                '/(activar|pausar|reanudar|duplicar|crear|subir|bajar|cambiar|editar)_.*(campana|campaña|anuncio|adset)/',
                $nombre,
                'El agente no tiene que tener ' . $nombre . ': gasta plata y queda para otra misión.'
            );
        }

        foreach (['activar_campana', 'pausar_campana', 'subir_presupuesto_de_campana'] as $inventada) {
            $resultado = $this->herramienta($inventada, ['campana_id' => '123456']);

            $this->assertTrue($resultado['is_error'], $inventada . ' no existe y tiene que volver con is_error: ' . $resultado['texto']);
        }

        $this->assertSame([], $this->pedidos_a_graph(), 'Pedir activar o pausar no sale nunca a Meta.');
    }
}
