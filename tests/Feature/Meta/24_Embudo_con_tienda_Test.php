<?php

namespace Tests\Feature\Meta;

use App\Services\Meta\MetaReglasDeEscritura;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

/**
 * Misión meta-campanas-agente (14/12/2026), ETAPA E2 (parte empresa) — E2-CA8 del plan: la receta del embudo CON
 * TIENDA, `armar_embudo_en_meta` cuando el comercio tiene tienda online y el píxel de Meta cargado y prendido
 * (`online_configurations.meta_pixel_id` + `meta_eventos_activos=1` + `users.online`).
 *
 * Contrato que fija (se suma al de E1, `16_Embudo_sin_tienda_Test`):
 *   - Campaña `OUTCOME_SALES`, EN PAUSA y con `spend_cap` (seguridad de gasto de E1: nada cambia). El tope y los mínimos de
 *     la cuenta se exigen igual.
 *   - Lee `GET <pixel>?fields=name,last_fired_time`: un píxel que nunca disparó no arma el conjunto 3.
 *   - Públicos de sitio web, sin `subtype` (API-META §8c), con `event_sources=[{id:<pixel>, type:"pixel"}]`, creados después
 *     de «Interacción» y «Video» y en este orden: «Visitas tienda 30 d» (PageView y ViewContent), «Carrito 14 d»
 *     (AddToCart), «Compras 14 d», «Compras 30 d» y «Compras 180 d» (Purchase).
 *   - Tres conjuntos 70 / 20 / 10 (10.000 por día → 700.000 / 200.000 / 100.000 en unidades menores):
 *       1 Frío        ADD_TO_CART  excluye Interacción, Video, Visitas 30 d, Carrito 14 d, Compras 180 d y Clientes del sistema.
 *       2 Remarketing PURCHASE     incluye Interacción, Video y Visitas 30 d; excluye Carrito 14 d y Compras 30 d.
 *       3 Carrito     PURCHASE     incluye Carrito 14 d; excluye Compras 14 d.
 *     Cada uno con `destination_type=WEBSITE`, `optimization_goal=OFFSITE_CONVERSIONS` y
 *     `promoted_object={pixel_id, custom_event_type}`.
 *   - Un público de menos de 1.000 personas saca su conjunto y el presupuesto se reparte así: 1+2+3 = 70/20/10,
 *     1+2 = 80/20, 1+3 = 90/10, sólo 1 = 100.
 *   - Sin píxel, con el píxel apagado o sin tienda (`users.online` vacío) la receta es la de E1, sin cambios.
 *   - `MetaReglasDeEscritura` deja crear públicos `WEBSITE` sólo con una regla de píxel bien formada.
 *
 * 🔴 Todo con `fake_meta()`: ningún test sale a Meta. Hoy es el jueves 17/12/2026 (MetaTestCase).
 *
 * @group meta
 */
class Embudo_con_tienda_Test extends MetaTestCase
{
    /** El píxel de la tienda de la escena. */
    const PIXEL = '123456789012345';

    /** El público «Clientes del sistema» que el dueño ya subió (está en el registro). */
    const PUBLICO_CLIENTES_ID = '5599';

    /** Ids que reparte el stub de públicos, en el orden en que la receta los crea. */
    const PUBLICO_VISITAS_ID = '5503';
    const PUBLICO_CARRITO_ID = '5504';
    const PUBLICO_COMPRAS_14_ID = '5505';
    const PUBLICO_COMPRAS_30_ID = '5506';
    const PUBLICO_COMPRAS_180_ID = '5507';
    const CONJUNTO_CARRITO_ID = '5203';

    /**
     * Deja al comercio con tienda y el píxel de Meta cargado (y prendido, salvo que se pida lo contrario).
     *
     * @param  bool  $activos  `meta_eventos_activos`.
     * @param  string|null  $pixel  `meta_pixel_id` (null = sin píxel).
     * @param  string|null  $online  `users.online` (la dirección de la tienda; null = sin tienda).
     * @return void
     */
    protected function tienda_con_pixel($activos = true, $pixel = self::PIXEL, $online = 'https://tienda-x.comerciocity.test')
    {
        DB::table('users')->where('id', $this->dueno->id)->update(['online' => $online]);

        $existe = DB::table('online_configurations')->where('user_id', $this->dueno->id)->exists();

        $columnas = ['meta_pixel_id' => $pixel, 'meta_eventos_activos' => $activos ? 1 : 0];

        if ($existe) {

            DB::table('online_configurations')->where('user_id', $this->dueno->id)->update($columnas);

        } else {

            DB::table('online_configurations')->insert(array_merge(['user_id' => $this->dueno->id, 'created_at' => self::AHORA, 'updated_at' => self::AHORA], $columnas));
        }

        $this->dueno = $this->dueno->fresh();
    }

    /**
     * La lista de públicos que lee la receta (siete, con el tamaño que se pida; el resto, 5.000).
     *
     * @param  array  $tamanos  `[id => tamaño]` que pisan los 5.000 de cada público.
     * @return \GuzzleHttp\Promise\PromiseInterface
     */
    protected function publicos_de_la_tienda(array $tamanos = [])
    {
        $nombres = [
            self::PUBLICO_INTERACCION_ID => ' | Interacción 30 d',
            self::PUBLICO_VIDEO_ID       => ' | Video 50 % 30 d',
            self::PUBLICO_VISITAS_ID     => ' | Visitas tienda 30 d',
            self::PUBLICO_CARRITO_ID     => ' | Carrito 14 d',
            self::PUBLICO_COMPRAS_14_ID  => ' | Compras 14 d',
            self::PUBLICO_COMPRAS_30_ID  => ' | Compras 30 d',
            self::PUBLICO_COMPRAS_180_ID => ' | Compras 180 d',
        ];

        $filas = [];

        foreach ($nombres as $id => $sufijo) {

            $filas[] = ['id' => (string) $id, 'name' => self::COMERCIO . $sufijo, 'approximate_count_lower_bound' => isset($tamanos[$id]) ? $tamanos[$id] : 5000];
        }

        return Http::response(['data' => $filas], 200);
    }

    /**
     * Arma el embudo con tienda con los stubs de la escena (más los `$stubs` que pisen) y devuelve el resultado.
     *
     * @param  array  $pedido  Cambios sobre `pedido_de_embudo()`.
     * @param  array  $stubs  Stubs por delante de los de la escena.
     * @param  bool  $con_clientes  true = el dueño ya tiene el público «Clientes del sistema» en el registro.
     * @return array  El resultado de `herramienta()`.
     */
    protected function armar_embudo_con_tienda(array $pedido = [], array $stubs = [], $con_clientes = true)
    {
        $this->conector_con_anuncios();
        $this->tienda_con_pixel();

        if ($con_clientes) {

            $this->objeto_publicitario('audience', self::PUBLICO_CLIENTES_ID, ['nombre' => self::COMERCIO . ' | Clientes del sistema', 'estado_meta' => 'CREATED']);
        }

        $this->fake_meta($this->stubs_de_anuncios($stubs + [
            $this->patron_graph(self::PIXEL . '?*')          => Http::response(['id' => self::PIXEL, 'name' => 'Píxel de Ferretería X', 'last_fired_time' => '2026-12-17T11:30:00+0000'], 200),
            $this->patron_graph('act_301/customaudiences?*') => $this->publicos_de_la_tienda(),
        ]));

        return $this->herramienta('armar_embudo_en_meta', $this->pedido_de_embudo($pedido));
    }

    /**
     * La segmentación (decodificada) que se mandó al conjunto de una posición.
     *
     * @param  int  $posicion  0 = 1 Frío, 1 = 2 Remarketing, 2 = 3 Carrito (cuando existen).
     * @return array
     */
    protected function segmentacion_del_conjunto($posicion)
    {
        $conjuntos = $this->cuerpos_de('POST', 'act_301/adsets');

        $this->assertArrayHasKey($posicion, $conjuntos, 'No se creó el conjunto #' . ($posicion + 1) . '.');

        return $this->decodificado($conjuntos[$posicion]['targeting']);
    }

    /**
     * Los ids de una lista `[{id: …}, …]`, como strings y ordenados.
     *
     * @param  array|null  $lista
     * @return array<int,string>
     */
    protected function ids_de($lista)
    {
        $ids = array_map(function ($elemento) {
            return (string) $elemento['id'];
        }, is_array($lista) ? $lista : []);

        sort($ids);

        return $ids;
    }

    /**
     * Lo que dice una regla de público de sitio web, aplanado: `[[pixel, tipo, retención, evento], …]`.
     *
     * @param  mixed  $regla  La `rule` del cuerpo (arreglo o texto JSON).
     * @return array<int,array>
     */
    protected function eventos_de_la_regla($regla)
    {
        $regla = $this->decodificado($regla);

        $salida = [];

        foreach ($regla['inclusions']['rules'] as $parte) {

            foreach ($parte['event_sources'] as $fuente) {

                foreach ($parte['filter']['filters'] as $filtro) {

                    $this->assertSame('event', $filtro['field']);
                    $this->assertSame('eq', $filtro['operator']);

                    $salida[] = [(string) $fuente['id'], $fuente['type'], (int) $parte['retention_seconds'], $filtro['value']];
                }
            }
        }

        return $salida;
    }

    /**
     * Los cuerpos de los públicos creados, por nombre.
     *
     * @return array<string,array>
     */
    protected function publicos_creados_por_nombre()
    {
        $por_nombre = [];

        foreach ($this->cuerpos_de('POST', 'act_301/customaudiences') as $cuerpo) {

            $por_nombre[$cuerpo['name']] = $cuerpo;
        }

        return $por_nombre;
    }

    /**
     * Afirma que lo que salió es la receta de E1 (mensajes a WhatsApp, 2 conjuntos, sin píxel).
     *
     * @param  array  $resultado
     * @return void
     */
    protected function assertEmbudoDeMensajes(array $resultado)
    {
        $this->assertFalse($resultado['rechazada'], $resultado['texto']);

        $this->assertSame('OUTCOME_ENGAGEMENT', $this->cuerpos_de('POST', 'act_301/campaigns')[0]['objective']);

        $conjuntos = $this->cuerpos_de('POST', 'act_301/adsets');
        $this->assertCount(2, $conjuntos);

        foreach ($conjuntos as $conjunto) {

            $this->assertSame('WHATSAPP', $conjunto['destination_type']);
            $this->assertSame('CONVERSATIONS', $conjunto['optimization_goal']);
            $this->assertArrayNotHasKey('custom_event_type', $this->decodificado($conjunto['promoted_object']));
        }

        $this->assertCount(2, $this->cuerpos_de('POST', 'act_301/customaudiences'), 'Sólo Interacción y Video.');

        foreach ($this->pedidos_a_graph() as $pedido) {

            $this->assertStringNotContainsString(self::PIXEL, $pedido->url(), 'Sin tienda con píxel no se lee el píxel.');
        }
    }

    /**
     * 🔴 E2-CA8. La receta completa con tienda: campaña de Ventas en pausa y con tope, siete públicos, tres conjuntos
     * 70 / 20 / 10 optimizando AddToCart / Purchase / Purchase, y las exclusiones EXACTAS de la tabla de la
     * especificación. Todo queda en el registro.
     *
     * @group meta
     * @test
     */
    public function receta_completa_con_tienda()
    {
        $resultado = $this->armar_embudo_con_tienda();

        $this->assertFalse($resultado['rechazada'], $resultado['texto']);

        // El píxel se lee antes de armar el conjunto 3.
        $pixel = $this->pedido_a('GET', self::PIXEL);
        $this->assertNotNull($pixel, 'Lee el píxel (GET <pixel>?fields=name,last_fired_time).');
        $this->assertStringContainsString('last_fired_time', $this->query_de($pixel)['fields']);
        $this->assertSame(self::TOKEN, $this->bearer_de($pixel));

        // La campaña: Ventas, en pausa, con el tope.
        $campanas = $this->cuerpos_de('POST', 'act_301/campaigns');
        $this->assertCount(1, $campanas);
        $this->assertSame(self::COMERCIO . ' | Embudo', $campanas[0]['name']);
        $this->assertSame('OUTCOME_SALES', $campanas[0]['objective']);
        $this->assertSame('PAUSED', $campanas[0]['status']);
        $this->assertSame(30000000, (int) $campanas[0]['spend_cap']);
        $this->assertSame([], $campanas[0]['special_ad_categories']);
        $this->assertFalse(filter_var($campanas[0]['is_adset_budget_sharing_enabled'], FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE));
        $this->assertArrayNotHasKey('daily_budget', $campanas[0]);

        // Los públicos del sitio, en el orden de la receta y sin subtype.
        $nombres = array_map(function ($cuerpo) {
            return $cuerpo['name'];
        }, $this->cuerpos_de('POST', 'act_301/customaudiences'));

        $this->assertSame([
            self::COMERCIO . ' | Interacción 30 d',
            self::COMERCIO . ' | Video 50 % 30 d',
            self::COMERCIO . ' | Visitas tienda 30 d',
            self::COMERCIO . ' | Carrito 14 d',
            self::COMERCIO . ' | Compras 14 d',
            self::COMERCIO . ' | Compras 30 d',
            self::COMERCIO . ' | Compras 180 d',
        ], $nombres);

        $publicos = $this->publicos_creados_por_nombre();

        foreach (['Visitas tienda 30 d', 'Carrito 14 d', 'Compras 14 d', 'Compras 30 d', 'Compras 180 d'] as $sufijo) {

            $this->assertArrayNotHasKey('subtype', $publicos[self::COMERCIO . ' | ' . $sufijo], $sufijo . ': los públicos del sitio no llevan subtype (API-META).');
        }

        $this->assertEqualsCanonicalizing(
            [[self::PIXEL, 'pixel', 2592000, 'PageView'], [self::PIXEL, 'pixel', 2592000, 'ViewContent']],
            $this->eventos_de_la_regla($publicos[self::COMERCIO . ' | Visitas tienda 30 d']['rule'])
        );
        $this->assertSame([[self::PIXEL, 'pixel', 1209600, 'AddToCart']], $this->eventos_de_la_regla($publicos[self::COMERCIO . ' | Carrito 14 d']['rule']));
        $this->assertSame([[self::PIXEL, 'pixel', 1209600, 'Purchase']], $this->eventos_de_la_regla($publicos[self::COMERCIO . ' | Compras 14 d']['rule']));
        $this->assertSame([[self::PIXEL, 'pixel', 2592000, 'Purchase']], $this->eventos_de_la_regla($publicos[self::COMERCIO . ' | Compras 30 d']['rule']));
        $this->assertSame([[self::PIXEL, 'pixel', 15552000, 'Purchase']], $this->eventos_de_la_regla($publicos[self::COMERCIO . ' | Compras 180 d']['rule']));

        // Los tres conjuntos.
        $conjuntos = $this->cuerpos_de('POST', 'act_301/adsets');
        $this->assertCount(3, $conjuntos);

        $esperados = [
            [self::COMERCIO . ' | Embudo | 1 Frío', 700000, 'ADD_TO_CART'],
            [self::COMERCIO . ' | Embudo | 2 Remarketing', 200000, 'PURCHASE'],
            [self::COMERCIO . ' | Embudo | 3 Carrito', 100000, 'PURCHASE'],
        ];

        foreach ($esperados as $posicion => $esperado) {

            $conjunto = $conjuntos[$posicion];

            $this->assertSame($esperado[0], $conjunto['name']);
            $this->assertSame($esperado[1], (int) $conjunto['daily_budget']);
            $this->assertSame('PAUSED', $conjunto['status']);
            $this->assertSame(self::CAMPANA_ID, (string) $conjunto['campaign_id']);
            $this->assertSame('WEBSITE', $conjunto['destination_type']);
            $this->assertSame('OFFSITE_CONVERSIONS', $conjunto['optimization_goal']);
            $this->assertSame('IMPRESSIONS', $conjunto['billing_event']);
            $this->assertSame('LOWEST_COST_WITHOUT_CAP', $conjunto['bid_strategy']);

            $objeto = $this->decodificado($conjunto['promoted_object']);
            $this->assertEquals(['pixel_id' => self::PIXEL, 'custom_event_type' => $esperado[2]], $objeto, 'promoted_object del conjunto ' . ($posicion + 1));
        }

        // Las exclusiones, EXACTAS (tabla de la especificación).
        $frio = $this->segmentacion_del_conjunto(0);
        $this->assertSame(
            [self::PUBLICO_INTERACCION_ID, self::PUBLICO_VIDEO_ID, self::PUBLICO_VISITAS_ID, self::PUBLICO_CARRITO_ID, self::PUBLICO_COMPRAS_180_ID, self::PUBLICO_CLIENTES_ID],
            $this->ids_de($frio['excluded_custom_audiences'])
        );
        $this->assertTrue(empty($frio['custom_audiences']), 'El frío no incluye ningún público.');
        $this->assertEquals(1, $frio['targeting_automation']['advantage_audience']);

        $remarketing = $this->segmentacion_del_conjunto(1);
        $this->assertSame([self::PUBLICO_INTERACCION_ID, self::PUBLICO_VIDEO_ID, self::PUBLICO_VISITAS_ID], $this->ids_de($remarketing['custom_audiences']));
        $this->assertSame([self::PUBLICO_CARRITO_ID, self::PUBLICO_COMPRAS_30_ID], $this->ids_de($remarketing['excluded_custom_audiences']));
        $this->assertEquals(0, $remarketing['targeting_automation']['advantage_audience']);
        $this->assertArrayNotHasKey('flexible_spec', $remarketing);
        $this->assertEquals($frio['geo_locations'], $remarketing['geo_locations']);

        $carrito = $this->segmentacion_del_conjunto(2);
        $this->assertSame([self::PUBLICO_CARRITO_ID], $this->ids_de($carrito['custom_audiences']));
        $this->assertSame([self::PUBLICO_COMPRAS_14_ID], $this->ids_de($carrito['excluded_custom_audiences']));
        $this->assertEquals(0, $carrito['targeting_automation']['advantage_audience']);
        $this->assertArrayNotHasKey('flexible_spec', $carrito);
        $this->assertEquals($frio['geo_locations'], $carrito['geo_locations']);

        // El registro: campaña, 3 conjuntos y los 7 públicos nuevos (más el de clientes que ya estaba).
        $this->assertCount(1, $this->registro_publicitario('campaign'));
        $this->assertCount(3, $this->registro_publicitario('adset'));
        $this->assertCount(8, $this->registro_publicitario('audience'));

        $this->assertSame('carrito', $this->objeto_del_registro(self::CONJUNTO_CARRITO_ID)->etapa);
        $this->assertSame(100000, (int) $this->objeto_del_registro(self::CONJUNTO_CARRITO_ID)->presupuesto_diario);
        $this->assertSame('frio', $this->objeto_del_registro(self::CONJUNTO_FRIO_ID)->etapa);
        $this->assertSame(700000, (int) $this->objeto_del_registro(self::CONJUNTO_FRIO_ID)->presupuesto_diario);

        // La respuesta trae los tres ids y apunta a la tarjeta de activación.
        foreach ([self::CAMPANA_ID, self::CONJUNTO_FRIO_ID, self::CONJUNTO_REMARKETING_ID, self::CONJUNTO_CARRITO_ID, 'proponer_gasto_en_meta'] as $dato) {
            $this->assertStringContainsString($dato, $resultado['texto']);
        }
    }

    /**
     * 🔴 Seguridad de gasto de E1 (no se relaja): con tienda TODO nace en PAUSED, nada es ACTIVE, y sólo se escribe en
     * las tres rutas de la receta (nada de anuncios ni creativos).
     *
     * @group meta
     * @test
     */
    public function con_tienda_todo_nace_en_pausa()
    {
        $resultado = $this->armar_embudo_con_tienda();

        $this->assertFalse($resultado['rechazada'], $resultado['texto']);

        foreach ($this->escrituras_con_ruta() as $escritura) {

            $this->assertContains($escritura['ruta'], ['act_301/campaigns', 'act_301/adsets', 'act_301/customaudiences']);
            $this->assertStringNotContainsString('ACTIVE', json_encode($escritura['datos']));

            if ($escritura['ruta'] !== 'act_301/customaudiences') {

                $this->assertSame('PAUSED', $escritura['datos']['status']);
            }
        }

        foreach ($this->registro_publicitario() as $fila) {

            $this->assertNotSame('ACTIVE', $fila->estado_meta);
        }

        $this->assertSame([], $this->cuerpos_de('POST', 'act_301/ads'));
        $this->assertSame([], $this->cuerpos_de('POST', 'act_301/adcreatives'));
    }

    /**
     * 🔴 Seguridad de gasto. Con tienda también el tope total es obligatorio: sin él (o con 0) no sale ningún pedido,
     * ni siquiera la lectura del píxel.
     *
     * @group meta
     * @test
     */
    public function con_tienda_sin_tope_no_arma()
    {
        $this->conector_con_anuncios();
        $this->tienda_con_pixel();
        $this->fake_meta($this->stubs_de_anuncios([
            $this->patron_graph(self::PIXEL . '?*') => Http::response(['id' => self::PIXEL, 'last_fired_time' => '2026-12-17T11:30:00+0000'], 200),
        ]));

        foreach ([null, 0] as $tope) {

            $resultado = $this->herramienta('armar_embudo_en_meta', $this->pedido_de_embudo(['tope_total' => $tope]));

            $this->assertRechazada($resultado, 'Sin tope total (' . var_export($tope, true) . ') no se arma el embudo con tienda');
            $this->assertStringContainsString('Necesito el tope total de gasto', $resultado['texto']);
            $this->assertSame([], $this->pedidos_a_graph());
            $this->assertSame([], $this->cuerpos_de('POST', 'act_301/campaigns'));
        }
    }

    /**
     * 🔴 Con tres conjuntos el mínimo diario de la cuenta (ARS 500) se exige al más chico: con ARS 3.000 por día el
     * conjunto 3 (10 %) queda en ARS 300 y no se crea nada.
     *
     * @group meta
     * @test
     */
    public function con_tienda_el_conjunto_chico_respeta_el_minimo_diario()
    {
        $resultado = $this->armar_embudo_con_tienda(['presupuesto_diario_total' => 3000]);

        $this->assertRechazada($resultado, 'El conjunto 3 quedaría en ARS 300, bajo el mínimo de ARS 500');
        $this->assertStringContainsString('500', $resultado['texto']);
        $this->assertSame([], $this->escrituras_a_graph());
        $this->assertSame([], $this->registro_publicitario('campaign'));
    }

    /**
     * 🔴 El tope de la cuenta (ARS 120.000) se sigue exigiendo con tienda.
     *
     * @group meta
     * @test
     */
    public function con_tienda_el_tope_menor_al_minimo_se_rechaza()
    {
        $resultado = $this->armar_embudo_con_tienda(['tope_total' => 100000]);

        $this->assertRechazada($resultado, 'Un tope de ARS 100.000 queda bajo el mínimo de la cuenta');
        $this->assertStringContainsString('120.000', $resultado['texto']);
        $this->assertSame([], $this->escrituras_a_graph());
    }

    /**
     * 🔴 CA8. Sin Clientes del sistema en el registro, el frío no excluye ese público (nada se inventa).
     *
     * @group meta
     * @test
     */
    public function sin_lista_de_clientes_el_frio_no_la_excluye()
    {
        $resultado = $this->armar_embudo_con_tienda([], [], false);

        $this->assertFalse($resultado['rechazada'], $resultado['texto']);

        $this->assertSame(
            [self::PUBLICO_INTERACCION_ID, self::PUBLICO_VIDEO_ID, self::PUBLICO_VISITAS_ID, self::PUBLICO_CARRITO_ID, self::PUBLICO_COMPRAS_180_ID],
            $this->ids_de($this->segmentacion_del_conjunto(0)['excluded_custom_audiences'])
        );
    }

    /**
     * 🔴 CA8 (sin píxel = E1). Sin píxel cargado la receta es la de E1: mensajes a WhatsApp, dos conjuntos 80 / 20.
     *
     * @group meta
     * @test
     */
    public function sin_pixel_es_la_receta_de_mensajes()
    {
        $this->conector_con_anuncios();
        $this->tienda_con_pixel(true, null);
        $this->fake_meta($this->stubs_de_anuncios());

        $resultado = $this->herramienta('armar_embudo_en_meta', $this->pedido_de_embudo());

        $this->assertEmbudoDeMensajes($resultado);
        $this->assertSame(800000, (int) $this->cuerpos_de('POST', 'act_301/adsets')[0]['daily_budget']);
    }

    /**
     * 🔴 CA8 (apagado = E1). Con el píxel cargado pero «Mandar eventos a Meta» destildado, la receta es la de E1.
     *
     * @group meta
     * @test
     */
    public function con_el_pixel_apagado_es_la_receta_de_mensajes()
    {
        $this->conector_con_anuncios();
        $this->tienda_con_pixel(false);
        $this->fake_meta($this->stubs_de_anuncios());

        $this->assertEmbudoDeMensajes($this->herramienta('armar_embudo_en_meta', $this->pedido_de_embudo()));
    }

    /**
     * 🔴 CA8 (sin tienda = E1). Con el píxel prendido pero sin tienda online (`users.online` vacío) tampoco se arma la
     * receta de ventas.
     *
     * @group meta
     * @test
     */
    public function sin_tienda_es_la_receta_de_mensajes()
    {
        $this->conector_con_anuncios();
        $this->tienda_con_pixel(true, self::PIXEL, null);
        $this->fake_meta($this->stubs_de_anuncios());

        $this->assertEmbudoDeMensajes($this->herramienta('armar_embudo_en_meta', $this->pedido_de_embudo()));
    }

    /**
     * 🔴 CA8. Un píxel que todavía no disparó nunca (sin `last_fired_time`) no arma el conjunto 3: quedan frío y
     * remarketing 80 / 20 y el agente lo explica.
     *
     * @group meta
     * @test
     */
    public function pixel_mudo_sin_conjunto_3()
    {
        $resultado = $this->armar_embudo_con_tienda([], [
            $this->patron_graph(self::PIXEL . '?*') => Http::response(['id' => self::PIXEL, 'name' => 'Píxel de Ferretería X'], 200),
        ]);

        $this->assertFalse($resultado['rechazada'], $resultado['texto']);

        $conjuntos = $this->cuerpos_de('POST', 'act_301/adsets');
        $this->assertCount(2, $conjuntos);
        $this->assertSame(800000, (int) $conjuntos[0]['daily_budget']);
        $this->assertSame(200000, (int) $conjuntos[1]['daily_budget']);
        $this->assertStringContainsString('píxel', $resultado['texto']);
        $this->assertStringContainsString('Carrito', $resultado['texto']);
    }

    /**
     * 🔴 CA8. Un público de carrito de menos de 1.000 personas saca el conjunto 3: frío y remarketing 80 / 20.
     *
     * @group meta
     * @test
     */
    public function carrito_chico_sin_conjunto_3()
    {
        $resultado = $this->armar_embudo_con_tienda([], [
            $this->patron_graph('act_301/customaudiences?*') => $this->publicos_de_la_tienda([self::PUBLICO_CARRITO_ID => 400]),
        ]);

        $this->assertFalse($resultado['rechazada'], $resultado['texto']);

        $conjuntos = $this->cuerpos_de('POST', 'act_301/adsets');
        $this->assertCount(2, $conjuntos);
        $this->assertSame([800000, 200000], [(int) $conjuntos[0]['daily_budget'], (int) $conjuntos[1]['daily_budget']]);
        $this->assertStringContainsString('3 Carrito', $resultado['texto']);
        $this->assertStringContainsString('1.000', $resultado['texto']);
    }

    /**
     * 🔴 CA8. Un público del remarketing de menos de 1.000 personas (las visitas) saca el conjunto 2 pero el carrito
     * sigue: frío y carrito 90 / 10.
     *
     * @group meta
     * @test
     */
    public function visitas_chicas_sin_conjunto_2_pero_con_carrito()
    {
        $resultado = $this->armar_embudo_con_tienda([], [
            $this->patron_graph('act_301/customaudiences?*') => $this->publicos_de_la_tienda([self::PUBLICO_VISITAS_ID => 300]),
        ]);

        $this->assertFalse($resultado['rechazada'], $resultado['texto']);

        $conjuntos = $this->cuerpos_de('POST', 'act_301/adsets');
        $this->assertCount(2, $conjuntos);
        $this->assertSame(self::COMERCIO . ' | Embudo | 1 Frío', $conjuntos[0]['name']);
        $this->assertSame(self::COMERCIO . ' | Embudo | 3 Carrito', $conjuntos[1]['name']);
        $this->assertSame([900000, 100000], [(int) $conjuntos[0]['daily_budget'], (int) $conjuntos[1]['daily_budget']]);
        $this->assertStringContainsString('2 Remarketing', $resultado['texto']);
    }

    /**
     * 🔴 CA8. Con todos los públicos chicos queda sólo el frío con todo el presupuesto.
     *
     * @group meta
     * @test
     */
    public function todo_chico_solo_el_frio()
    {
        $resultado = $this->armar_embudo_con_tienda([], [
            $this->patron_graph('act_301/customaudiences?*') => $this->publicos_de_la_tienda([
                self::PUBLICO_INTERACCION_ID => 10, self::PUBLICO_VIDEO_ID => 10, self::PUBLICO_VISITAS_ID => 10, self::PUBLICO_CARRITO_ID => 10,
            ]),
        ]);

        $this->assertFalse($resultado['rechazada'], $resultado['texto']);

        $conjuntos = $this->cuerpos_de('POST', 'act_301/adsets');
        $this->assertCount(1, $conjuntos);
        $this->assertSame(1000000, (int) $conjuntos[0]['daily_budget']);
        $this->assertEquals('ADD_TO_CART', $this->decodificado($conjuntos[0]['promoted_object'])['custom_event_type']);
    }

    /**
     * 🔴 Idempotencia (E1) también con tienda: repetir el mismo pedido no duplica la campaña, los públicos ni los
     * conjuntos.
     *
     * @group meta
     * @test
     */
    public function repetir_el_pedido_no_duplica()
    {
        $this->armar_embudo_con_tienda([], [
            $this->patron_graph(self::CAMPANA_ID . '?*') => Http::response(['id' => self::CAMPANA_ID, 'status' => 'PAUSED'], 200),
        ]);

        $otra_vez = $this->herramienta('armar_embudo_en_meta', $this->pedido_de_embudo());

        $this->assertFalse($otra_vez['rechazada'], $otra_vez['texto']);

        $this->assertCount(1, $this->cuerpos_de('POST', 'act_301/campaigns'));
        $this->assertCount(7, $this->cuerpos_de('POST', 'act_301/customaudiences'));
        $this->assertCount(3, $this->cuerpos_de('POST', 'act_301/adsets'));
    }

    /**
     * 🔴 `crear_publico_en_meta` con los tipos del sitio: «visitas», «carrito» y «compras» con su retención; el nombre y la
     * regla salen del tipo y de los días.
     *
     * @group meta
     * @test
     */
    public function publicos_del_sitio_por_herramienta()
    {
        $this->conector_con_anuncios();
        $this->tienda_con_pixel();
        $this->fake_meta($this->stubs_de_anuncios());

        foreach ([['visitas', 30], ['carrito', 7], ['compras', 60]] as $caso) {

            $resultado = $this->herramienta('crear_publico_en_meta', ['tipo' => $caso[0], 'dias' => $caso[1]]);

            $this->assertFalse($resultado['rechazada'], $caso[0] . ': ' . $resultado['texto']);
        }

        $publicos = $this->publicos_creados_por_nombre();

        $this->assertArrayHasKey(self::COMERCIO . ' | Visitas tienda 30 d', $publicos);
        $this->assertArrayHasKey(self::COMERCIO . ' | Carrito 7 d', $publicos);
        $this->assertArrayHasKey(self::COMERCIO . ' | Compras 60 d', $publicos);

        $this->assertSame([[self::PIXEL, 'pixel', 604800, 'AddToCart']], $this->eventos_de_la_regla($publicos[self::COMERCIO . ' | Carrito 7 d']['rule']));
        $this->assertSame([[self::PIXEL, 'pixel', 5184000, 'Purchase']], $this->eventos_de_la_regla($publicos[self::COMERCIO . ' | Compras 60 d']['rule']));

        foreach ($publicos as $cuerpo) {

            $this->assertArrayNotHasKey('subtype', $cuerpo);
        }

        $this->assertCount(3, $this->registro_publicitario('audience'));
    }

    /**
     * 🔴 Los públicos del sitio: sin píxel prendido se rechazan con el motivo y sin pedido; más de 180 días (el máximo de
     * Meta para el sitio) también.
     *
     * @group meta
     * @test
     */
    public function publicos_del_sitio_sin_pixel_o_con_dias_de_mas()
    {
        $this->conector_con_anuncios();
        $this->tienda_con_pixel(false);
        $this->fake_meta($this->stubs_de_anuncios());

        $sin_pixel = $this->herramienta('crear_publico_en_meta', ['tipo' => 'carrito', 'dias' => 14]);
        $this->assertRechazada($sin_pixel, 'Sin el píxel prendido no hay público de carrito');
        $this->assertStringContainsString('píxel', $sin_pixel['texto']);

        $this->tienda_con_pixel(true);

        $largo = $this->herramienta('crear_publico_en_meta', ['tipo' => 'compras', 'dias' => 181]);
        $this->assertRechazada($largo, 'Un público del sitio retiene hasta 180 días');
        $this->assertStringContainsString('180', $largo['texto']);

        $this->assertSame([], $this->escrituras_a_graph());
    }

    /**
     * 🔴 Lista blanca. `WEBSITE` se permite SÓLO con una regla de píxel bien formada (fuentes de tipo `pixel` con id
     * numérico y retención hasta 180 días); una regla vacía, de otra fuente o con un id raro se corta antes de salir.
     *
     * @group meta
     * @test
     */
    public function la_lista_blanca_deja_pasar_website_solo_con_regla_de_pixel()
    {
        $this->prender_anuncios();

        $regla = function ($fuente_tipo, $fuente_id, $retencion) {

            return ['inclusions' => ['operator' => 'or', 'rules' => [[
                'event_sources'     => [['id' => $fuente_id, 'type' => $fuente_tipo]],
                'retention_seconds' => $retencion,
                'filter'            => ['operator' => 'and', 'filters' => [['field' => 'event', 'operator' => 'eq', 'value' => 'AddToCart']]],
            ]]]];
        };

        $permitidos = [
            ['name' => 'Web', 'subtype' => 'WEBSITE', 'rule' => $regla('pixel', self::PIXEL, 1209600)],
            ['name' => 'Web', 'subtype' => 'WEBSITE', 'rule' => json_encode($regla('pixel', self::PIXEL, 15552000))],
        ];

        foreach ($permitidos as $cuerpo) {

            $this->assertNull(MetaReglasDeEscritura::motivo_de_rechazo_del_post('act_301/customaudiences', $cuerpo), 'Un público WEBSITE de píxel pasa.');
        }

        $prohibidos = [
            'regla vacía'               => ['name' => 'Web', 'subtype' => 'WEBSITE', 'rule' => []],
            'sin regla'                 => ['name' => 'Web', 'subtype' => 'WEBSITE'],
            'fuente que no es píxel'    => ['name' => 'Web', 'subtype' => 'WEBSITE', 'rule' => $regla('page', '101', 1209600)],
            'id de píxel no numérico'   => ['name' => 'Web', 'subtype' => 'WEBSITE', 'rule' => $regla('pixel', '12345/../me', 1209600)],
            'retención de más de 180 d' => ['name' => 'Web', 'subtype' => 'WEBSITE', 'rule' => $regla('pixel', self::PIXEL, 15552001)],
            'retención en cero'         => ['name' => 'Web', 'subtype' => 'WEBSITE', 'rule' => $regla('pixel', self::PIXEL, 0)],
            'otro subtipo'              => ['name' => 'Parecido', 'subtype' => 'LOOKALIKE', 'rule' => $regla('pixel', self::PIXEL, 1209600)],
        ];

        foreach ($prohibidos as $motivo => $cuerpo) {

            $this->assertNotNull(MetaReglasDeEscritura::motivo_de_rechazo_del_post('act_301/customaudiences', $cuerpo), 'Se corta: ' . $motivo);
        }
    }

    /**
     * 🔴 Enmienda 17. La validación del público del sitio se decide por la FORMA de la regla (fuentes de tipo píxel), con o
     * sin `subtype`: sin subtype y con una fuente que no es píxel mezclada, con un id raro o con más de 180 días, se corta.
     * Un público de interacción (sólo `page` / `ig_business`, sin subtype) sigue pasando.
     *
     * @group meta
     * @test
     */
    public function la_regla_de_pixel_se_valida_aunque_no_haya_subtype()
    {
        $this->prender_anuncios();

        $parte = function ($tipo, $id, $retencion) {

            return [
                'event_sources'     => [['id' => $id, 'type' => $tipo]],
                'retention_seconds' => $retencion,
                'filter'            => ['operator' => 'and', 'filters' => [['field' => 'event', 'operator' => 'eq', 'value' => 'AddToCart']]],
            ];
        };

        $regla = function (array $partes) {

            return ['inclusions' => ['operator' => 'or', 'rules' => $partes]];
        };

        $this->assertNull(MetaReglasDeEscritura::motivo_de_rechazo_del_post('act_301/customaudiences', ['name' => 'Web', 'rule' => $regla([$parte('pixel', self::PIXEL, 1209600)])]), 'Sin subtype y con píxel válido pasa.');
        $this->assertNull(MetaReglasDeEscritura::motivo_de_rechazo_del_post('act_301/customaudiences', ['name' => 'Interacción', 'rule' => $regla([$parte('page', '101', 63072000), $parte('ig_business', '201', 63072000)])]), 'La interacción sigue pasando.');

        $prohibidos = [
            'píxel mezclado con una Página'  => $regla([$parte('pixel', self::PIXEL, 1209600), $parte('page', '101', 1209600)]),
            'id de píxel no numérico'        => $regla([$parte('pixel', '12345/../me', 1209600)]),
            'más de 180 días'                => $regla([$parte('pixel', self::PIXEL, 15552001)]),
            'retención en cero'              => $regla([$parte('pixel', self::PIXEL, 0)]),
        ];

        foreach ($prohibidos as $motivo => $regla_mala) {

            $this->assertNotNull(MetaReglasDeEscritura::motivo_de_rechazo_del_post('act_301/customaudiences', ['name' => 'Web', 'rule' => $regla_mala]), 'Sin subtype se corta: ' . $motivo);
            $this->assertNotNull(MetaReglasDeEscritura::motivo_de_rechazo_del_post('act_301/customaudiences', ['name' => 'Web', 'rule' => json_encode($regla_mala)]), 'Con la regla como texto JSON también: ' . $motivo);
        }
    }

    /**
     * 🔴 Enmienda 17. Los públicos del sitio que arma la receta (sin subtype) pasan por esa misma validación: cada cuerpo
     * que sale a Graph la cumple.
     *
     * @group meta
     * @test
     */
    public function los_publicos_de_la_receta_pasan_por_la_validacion()
    {
        $resultado = $this->armar_embudo_con_tienda();

        $this->assertFalse($resultado['rechazada'], $resultado['texto']);

        foreach ($this->publicos_creados_por_nombre() as $nombre => $cuerpo) {

            $this->assertNull(MetaReglasDeEscritura::motivo_de_rechazo_del_post('act_301/customaudiences', $cuerpo), $nombre . ' tiene que pasar la lista blanca.');
        }
    }
}
