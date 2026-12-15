<?php

namespace Tests\Feature\Meta;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

/**
 * Misión meta-campanas-agente (14/12/2026), ETAPA E1 — CA5 y CA6 del plan (D8) con las enmiendas del 14/12: la receta
 * del embudo SIN tienda, `armar_embudo_en_meta`.
 *
 * Contrato que fija (entrada, pesos y nombres):
 *   - Entrada: `{presupuesto_diario_total, tope_total, fecha_fin?, ubicacion, edad_min?, edad_max?, generos?,
 *     intereses[], publico_ampliado?}` con importes en PESOS. `ubicacion` es `{tipo: pais|provincia|ciudad|sucursal,
 *     key?, radio_km?, nombre?}`; `intereses` es `[{id, nombre}]` con ids reales de `buscar_intereses_en_meta`.
 *   - Antes de crear nada: valida la entrada (sin `tope_total` > 0 → «Necesito el tope total de gasto…» y NINGÚN pedido),
 *     lee `GET act_301?fields=currency,min_daily_budget,min_campaign_group_spend_cap` (enmienda 3) y valida los
 *     intereses con `GET search?type=adinterestvalid&interest_fbid_list=[…]` descartando (y avisando) los no válidos
 *     (enmienda 4). Un tope menor al mínimo de la cuenta o un conjunto bajo `min_daily_budget` se rechazan con el mínimo
 *     en pesos y sin crear nada.
 *   - Campaña `<comercio> | Embudo`: `OUTCOME_ENGAGEMENT`, `PAUSED`, `spend_cap` en unidades menores (ARS × 100),
 *     `special_ad_categories=[]`, `buying_type=AUCTION`, `is_adset_budget_sharing_enabled=false`, sin presupuesto.
 *   - Públicos (se crean antes que los conjuntos, en este orden): «Interacción 30 d» y «Video 50 % 30 d»; después se
 *     lee `GET act_301/customaudiences` para saber su tamaño (`approximate_count_lower_bound`).
 *   - Conjunto «1 Frío»: 80 % del total (el resto del redondeo), `destination_type=WHATSAPP`,
 *     `optimization_goal=CONVERSATIONS`, `billing_event=IMPRESSIONS`, `bid_strategy=LOWEST_COST_WITHOUT_CAP`,
 *     `promoted_object={page_id}` (jamás `page_whatsapp_number_id`), ubicación, `age_min` (≤ 25 con público
 *     ampliado, `age_max` sólo sin él, la franja preferida en `age_range`), `flexible_spec` con los intereses,
 *     `targeting_automation.advantage_audience=1` y `excluded_custom_audiences` = los dos públicos.
 *   - Conjunto «2 Remarketing»: 20 %, misma ubicación, `custom_audiences` = los dos públicos, sin intereses y con
 *     `advantage_audience=0`. Si algún público tiene menos de 1.000 personas, NO se crea (todo el presupuesto va al 1 y
 *     se explica).
 *   - Todo en pausa; cada objeto queda en `meta_objetos_publicitarios`; la respuesta trae los ids y apunta a
 *     `proponer_gasto_en_meta` para la activación.
 *
 * 🔴 Todo con `fake_meta()`: ningún test sale a Meta.
 *
 * @group meta
 */
class Embudo_sin_tienda_Test extends MetaTestCase
{
    /**
     * Arma el embudo con los stubs de la escena (más los `$stubs` que pisen) y devuelve el resultado.
     *
     * @param  array  $pedido  Cambios sobre `pedido_de_embudo()`.
     * @param  array  $stubs  Stubs por delante de los de la escena.
     * @return array  El resultado de `herramienta()`.
     */
    protected function armar_embudo(array $pedido = [], array $stubs = [])
    {
        $this->conector_con_anuncios();
        $this->fake_meta($this->stubs_de_anuncios($stubs));

        return $this->herramienta('armar_embudo_en_meta', $this->pedido_de_embudo($pedido));
    }

    /**
     * La segmentación (decodificada) que se mandó a un conjunto.
     *
     * @param  int  $posicion  0 = el primer conjunto creado (1 Frío), 1 = el segundo (2 Remarketing).
     * @return array
     */
    protected function segmentacion_del_conjunto($posicion)
    {
        $conjuntos = $this->cuerpos_de('POST', 'act_301/adsets');

        $this->assertArrayHasKey($posicion, $conjuntos, 'No se creó el conjunto #' . ($posicion + 1) . '.');

        return $this->decodificado($conjuntos[$posicion]['targeting']);
    }

    /**
     * Los ids de una lista `[{id: …}, …]`, ordenados y como strings.
     *
     * @param  array  $lista
     * @return array<int,string>
     */
    protected function ids_de($lista)
    {
        $ids = array_map(function ($elemento) {
            return (string) $elemento['id'];
        }, $lista);

        sort($ids);

        return $ids;
    }

    /**
     * 🔴 CA5. La receta completa con el caso del plan: total diario ARS 10.000, tope ARS 300.000, ciudad de 20 km,
     * edad 25 a 55 y dos intereses → 1 campaña, 2 públicos y 2 conjuntos, todo PAUSED, con los números y la
     * segmentación del plan, y 5 filas en el registro.
     *
     * @group meta
     * @test
     */
    public function receta_completa_en_pausa()
    {
        $resultado = $this->armar_embudo();

        $this->assertFalse($resultado['rechazada'], $resultado['texto']);

        // Lecturas previas: la cuenta (mínimos) y la validación de los intereses.
        $cuenta = $this->pedido_a('GET', 'act_301');
        $this->assertNotNull($cuenta, 'Antes de crear lee los mínimos de la cuenta.');
        foreach (['currency', 'min_daily_budget', 'min_campaign_group_spend_cap'] as $campo) {
            $this->assertStringContainsString($campo, $this->query_de($cuenta)['fields']);
        }

        $validacion = null;
        foreach ($this->pedidos_a_graph() as $pedido) {
            if ($this->es_pedido($pedido, 'GET', 'search') && ($this->query_de($pedido)['type'] === 'adinterestvalid')) {
                $validacion = $pedido;
            }
        }
        $this->assertNotNull($validacion, 'Valida los intereses con search?type=adinterestvalid.');
        $this->assertEqualsCanonicalizing(
            ['6003139266461', '6003348604581'],
            array_map('strval', $this->decodificado($this->query_de($validacion)['interest_fbid_list']))
        );

        // La campaña.
        $campanas = $this->cuerpos_de('POST', 'act_301/campaigns');
        $this->assertCount(1, $campanas);
        $campana = $campanas[0];

        $this->assertSame(self::COMERCIO . ' | Embudo', $campana['name']);
        $this->assertSame('OUTCOME_ENGAGEMENT', $campana['objective']);
        $this->assertSame('PAUSED', $campana['status']);
        $this->assertSame(30000000, (int) $campana['spend_cap']);
        $this->assertSame([], $campana['special_ad_categories']);
        $this->assertSame('AUCTION', $campana['buying_type']);
        $this->assertFalse(filter_var($campana['is_adset_budget_sharing_enabled'], FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE), 'is_adset_budget_sharing_enabled=false (enmienda 2).');
        $this->assertArrayNotHasKey('daily_budget', $campana, 'El presupuesto va por conjunto.');
        $this->assertArrayNotHasKey('lifetime_budget', $campana);
        $this->assertSame(self::TOKEN, $this->bearer_de($this->pedido_a('POST', 'act_301/campaigns')));

        // Los públicos, antes que los conjuntos.
        $publicos = $this->cuerpos_de('POST', 'act_301/customaudiences');
        $this->assertCount(2, $publicos);
        $this->assertSame(self::COMERCIO . ' | Interacción 30 d', $publicos[0]['name']);
        $this->assertArrayNotHasKey('subtype', $publicos[0]);
        $this->assertSame(self::COMERCIO . ' | Video 50 % 30 d', $publicos[1]['name']);
        $this->assertSame('ENGAGEMENT', $publicos[1]['subtype']);

        // Los conjuntos.
        $conjuntos = $this->cuerpos_de('POST', 'act_301/adsets');
        $this->assertCount(2, $conjuntos);

        foreach ($conjuntos as $conjunto) {

            $this->assertSame(self::CAMPANA_ID, (string) $conjunto['campaign_id']);
            $this->assertSame('PAUSED', $conjunto['status']);
            $this->assertSame('IMPRESSIONS', $conjunto['billing_event']);
            $this->assertSame('LOWEST_COST_WITHOUT_CAP', $conjunto['bid_strategy']);
            $this->assertSame('WHATSAPP', $conjunto['destination_type']);
            $this->assertSame('CONVERSATIONS', $conjunto['optimization_goal']);

            $objeto_promocionado = $this->decodificado($conjunto['promoted_object']);
            $this->assertSame('101', (string) $objeto_promocionado['page_id']);
            $this->assertArrayNotHasKey('page_whatsapp_number_id', $objeto_promocionado, 'Ese campo no existe en la API (enmienda 6).');
            if (isset($objeto_promocionado['whatsapp_phone_number'])) {
                $this->assertMatchesRegularExpression('/^[0-9]{10,15}$/', (string) $objeto_promocionado['whatsapp_phone_number'], 'El número va en dígitos con código de país.');
            }
        }

        $this->assertSame(self::COMERCIO . ' | Embudo | 1 Frío', $conjuntos[0]['name']);
        $this->assertSame(800000, (int) $conjuntos[0]['daily_budget']);
        $this->assertSame(self::COMERCIO . ' | Embudo | 2 Remarketing', $conjuntos[1]['name']);
        $this->assertSame(200000, (int) $conjuntos[1]['daily_budget']);

        // 1 Frío: ubicación, edad con público ampliado, intereses y exclusiones.
        $frio = $this->segmentacion_del_conjunto(0);
        $this->assertEquals([['key' => '2420605', 'radius' => 20, 'distance_unit' => 'kilometer']], $frio['geo_locations']['cities']);
        $this->assertArrayNotHasKey('countries', $frio['geo_locations']);
        $this->assertSame(25, (int) $frio['age_min']);
        $this->assertArrayNotHasKey('age_max', $frio, 'Con público ampliado no se manda age_max (enmienda 5).');
        $this->assertEquals([25, 55], $frio['age_range']);
        $this->assertEquals(
            [['interests' => [['id' => '6003139266461', 'name' => 'Ferretería'], ['id' => '6003348604581', 'name' => 'Bricolaje']]]],
            $frio['flexible_spec']
        );
        $this->assertEquals(1, $frio['targeting_automation']['advantage_audience']);
        $this->assertSame([self::PUBLICO_INTERACCION_ID, self::PUBLICO_VIDEO_ID], $this->ids_de($frio['excluded_custom_audiences']));

        // 2 Remarketing: los dos públicos, sin intereses, sin público ampliado, misma ubicación.
        $remarketing = $this->segmentacion_del_conjunto(1);
        $this->assertSame([self::PUBLICO_INTERACCION_ID, self::PUBLICO_VIDEO_ID], $this->ids_de($remarketing['custom_audiences']));
        $this->assertArrayNotHasKey('flexible_spec', $remarketing);
        $this->assertEquals(0, $remarketing['targeting_automation']['advantage_audience']);
        $this->assertEquals($frio['geo_locations'], $remarketing['geo_locations']);
        $this->assertTrue(empty($remarketing['excluded_custom_audiences']), 'El remarketing no excluye a nadie.');

        // Nada de anuncios ni de creativos en la receta, y nada ACTIVE.
        $this->assertSame([], $this->cuerpos_de('POST', 'act_301/ads'));
        $this->assertSame([], $this->cuerpos_de('POST', 'act_301/adcreatives'));
        foreach ($this->escrituras_con_ruta() as $escritura) {
            $this->assertContains($escritura['ruta'], ['act_301/campaigns', 'act_301/adsets', 'act_301/customaudiences']);
            $this->assertStringNotContainsString('"ACTIVE"', json_encode($escritura['datos']));
        }

        // Registro: 1 campaña, 2 conjuntos, 2 públicos.
        $this->assertCount(5, $this->registro_publicitario());
        $this->assertCount(1, $this->registro_publicitario('campaign'));
        $this->assertCount(2, $this->registro_publicitario('adset'));
        $this->assertCount(2, $this->registro_publicitario('audience'));

        $campana_registrada = $this->objeto_del_registro(self::CAMPANA_ID);
        $this->assertSame('act_301', $campana_registrada->cuenta_publicitaria_id);
        $this->assertSame('PAUSED', $campana_registrada->estado_meta);
        $this->assertSame(30000000, (int) $campana_registrada->spend_cap);

        $registrado_frio = $this->objeto_del_registro(self::CONJUNTO_FRIO_ID);
        $this->assertSame('frio', $registrado_frio->etapa);
        $this->assertSame(800000, (int) $registrado_frio->presupuesto_diario);
        $this->assertSame(self::CAMPANA_ID, (string) $registrado_frio->padre_meta_id);
        $this->assertSame('PAUSED', $registrado_frio->estado_meta);

        $registrado_remarketing = $this->objeto_del_registro(self::CONJUNTO_REMARKETING_ID);
        $this->assertSame('remarketing', $registrado_remarketing->etapa);
        $this->assertSame(200000, (int) $registrado_remarketing->presupuesto_diario);

        // La respuesta trae los ids y el siguiente paso.
        foreach ([self::CAMPANA_ID, self::CONJUNTO_FRIO_ID, self::CONJUNTO_REMARKETING_ID, 'proponer_gasto_en_meta'] as $dato) {
            $this->assertStringContainsString($dato, $resultado['texto']);
        }
    }

    /**
     * 🔴 CA5. Si el público de remarketing tiene menos de 1.000 personas, la receta crea SÓLO el conjunto 1 (con todo
     * el presupuesto: 1.000.000) y lo explica.
     *
     * @group meta
     * @test
     */
    public function publico_chico_solo_frio()
    {
        $resultado = $this->armar_embudo([], [
            $this->patron_graph('act_301/customaudiences?*') => Http::response(['data' => [
                ['id' => self::PUBLICO_INTERACCION_ID, 'name' => self::COMERCIO . ' | Interacción 30 d', 'approximate_count_lower_bound' => 300],
                ['id' => self::PUBLICO_VIDEO_ID, 'name' => self::COMERCIO . ' | Video 50 % 30 d', 'approximate_count_lower_bound' => 400],
            ]], 200),
        ]);

        $this->assertFalse($resultado['rechazada'], $resultado['texto']);

        $conjuntos = $this->cuerpos_de('POST', 'act_301/adsets');
        $this->assertCount(1, $conjuntos, 'Sólo el conjunto 1 Frío.');
        $this->assertSame(self::COMERCIO . ' | Embudo | 1 Frío', $conjuntos[0]['name']);
        $this->assertSame(1000000, (int) $conjuntos[0]['daily_budget'], 'Todo el presupuesto al conjunto 1.');
        $this->assertSame([self::PUBLICO_INTERACCION_ID, self::PUBLICO_VIDEO_ID], $this->ids_de($this->segmentacion_del_conjunto(0)['excluded_custom_audiences']));

        $this->assertCount(4, $this->registro_publicitario(), 'Campaña, conjunto 1 y los dos públicos.');
        $this->assertStringContainsString('Remarketing', $resultado['texto'], 'Explica por qué no creó el conjunto 2.');
        $this->assertStringContainsString('1.000', $resultado['texto']);
    }

    /**
     * 🔴 CA6. El tope de gasto es obligatorio: sin `tope_total`, con 0 o negativo vuelve «Necesito el tope total de
     * gasto…» y no sale NINGÚN pedido a Graph (ni siquiera lecturas).
     *
     * @group meta
     * @test
     */
    public function sin_tope_no_arma()
    {
        $this->conector_con_anuncios();
        $this->fake_meta($this->stubs_de_anuncios());

        foreach ([null, 0, -100] as $tope) {

            $resultado = $this->herramienta('armar_embudo_en_meta', $this->pedido_de_embudo(['tope_total' => $tope]));

            $this->assertRechazada($resultado, 'Sin tope total de gasto (' . var_export($tope, true) . ') no se arma el embudo');
            $this->assertStringContainsString('Necesito el tope total de gasto', $resultado['texto']);
        }

        $this->assertSame([], $this->pedidos_a_graph(), 'Sin tope no hay ningún pedido.');
        $this->assertSame([], $this->registro_publicitario());
    }

    /**
     * 🔴 Enmienda 3. Un tope menor al mínimo de la cuenta (`min_campaign_group_spend_cap` = ARS 120.000) se rechaza
     * con el mínimo en pesos y no crea nada.
     *
     * @group meta
     * @test
     */
    public function tope_menor_al_minimo_de_la_cuenta()
    {
        $resultado = $this->armar_embudo(['tope_total' => 100000]);

        $this->assertRechazada($resultado, 'Un tope de ARS 100.000 queda bajo el mínimo de la cuenta');
        $this->assertStringContainsString('120.000', $resultado['texto'], 'Dice cuál es el mínimo, en pesos.');
        $this->assertNotNull($this->pedido_a('GET', 'act_301'), 'Leyó los mínimos de la cuenta.');
        $this->assertSame([], $this->escrituras_a_graph(), 'No crea nada.');
        $this->assertSame([], $this->registro_publicitario());
    }

    /**
     * 🔴 Enmienda 3 (borde). Un tope IGUAL al mínimo sí pasa.
     *
     * @group meta
     * @test
     */
    public function tope_igual_al_minimo_pasa()
    {
        $resultado = $this->armar_embudo(['tope_total' => 120000]);

        $this->assertFalse($resultado['rechazada'], $resultado['texto']);
        $this->assertSame(12000000, (int) $this->cuerpos_de('POST', 'act_301/campaigns')[0]['spend_cap']);
    }

    /**
     * 🔴 D8. Si un conjunto queda bajo el `min_daily_budget` de la cuenta (ARS 500) la receta se rechaza entera: con
     * un total de ARS 2.000 el remarketing (20 %) queda en ARS 400.
     *
     * @group meta
     * @test
     */
    public function presupuesto_bajo_el_minimo_diario()
    {
        $resultado = $this->armar_embudo(['presupuesto_diario_total' => 2000]);

        $this->assertRechazada($resultado, 'El conjunto 2 quedaría en ARS 400, bajo el mínimo de ARS 500');
        $this->assertStringContainsString('500', $resultado['texto'], 'Dice el mínimo diario, en pesos.');
        $this->assertSame([], $this->escrituras_a_graph());
        $this->assertSame([], $this->registro_publicitario());
    }

    /**
     * 🔴 Enmienda 5. Con público ampliado (el valor por defecto), `age_min` se acota a 25, `age_max` no se manda y la
     * franja pedida (30 a 55) viaja como sugerencia en `age_range`.
     *
     * @group meta
     * @test
     */
    public function edad_con_publico_ampliado()
    {
        $resultado = $this->armar_embudo(['edad_min' => 30, 'edad_max' => 55]);

        $this->assertFalse($resultado['rechazada'], $resultado['texto']);

        $frio = $this->segmentacion_del_conjunto(0);
        $this->assertSame(25, (int) $frio['age_min'], 'Con público ampliado age_min no pasa de 25.');
        $this->assertArrayNotHasKey('age_max', $frio);
        $this->assertEquals([30, 55], $frio['age_range']);
        $this->assertEquals(1, $frio['targeting_automation']['advantage_audience']);
    }

    /**
     * 🔴 Enmienda 5. Sin público ampliado: `advantage_audience=0` y `age_min` / `age_max` normales.
     *
     * @group meta
     * @test
     */
    public function edad_sin_publico_ampliado()
    {
        $resultado = $this->armar_embudo(['edad_min' => 30, 'edad_max' => 55, 'publico_ampliado' => false]);

        $this->assertFalse($resultado['rechazada'], $resultado['texto']);

        $frio = $this->segmentacion_del_conjunto(0);
        $this->assertSame(30, (int) $frio['age_min']);
        $this->assertSame(55, (int) $frio['age_max']);
        $this->assertEquals(0, $frio['targeting_automation']['advantage_audience']);
    }

    /**
     * 🔴 Enmienda 4. Un interés que Meta ya no acepta (`valid=false`) se descarta de `flexible_spec` y el agente lo
     * dice; la receta sigue con el válido.
     *
     * @group meta
     * @test
     */
    public function interes_invalido_se_descarta()
    {
        $resultado = $this->armar_embudo([], [
            $this->patron_graph('search?*') => Http::response(['data' => [
                ['id' => '6003139266461', 'name' => 'Ferretería', 'valid' => true],
                ['id' => '6003348604581', 'name' => 'Bricolaje', 'valid' => false],
            ]], 200),
        ]);

        $this->assertFalse($resultado['rechazada'], $resultado['texto']);

        $this->assertEquals(
            [['interests' => [['id' => '6003139266461', 'name' => 'Ferretería']]]],
            $this->segmentacion_del_conjunto(0)['flexible_spec']
        );
        $this->assertStringContainsString('Bricolaje', $resultado['texto'], 'El agente cuenta qué interés se descartó.');
    }

    /**
     * 🔴 D8. Ubicación «país»: `geo_locations.countries=["AR"]`.
     *
     * @group meta
     * @test
     */
    public function ubicacion_pais()
    {
        $resultado = $this->armar_embudo(['ubicacion' => ['tipo' => 'pais']]);

        $this->assertFalse($resultado['rechazada'], $resultado['texto']);
        $this->assertEquals(['countries' => ['AR']], $this->segmentacion_del_conjunto(0)['geo_locations']);
    }

    /**
     * 🔴 D8. Ubicación «provincia»: `geo_locations.regions=[{key}]`.
     *
     * @group meta
     * @test
     */
    public function ubicacion_provincia()
    {
        $resultado = $this->armar_embudo(['ubicacion' => ['tipo' => 'provincia', 'key' => '2510', 'nombre' => 'Santa Fe']]);

        $this->assertFalse($resultado['rechazada'], $resultado['texto']);
        $this->assertEquals(['regions' => [['key' => '2510']]], $this->segmentacion_del_conjunto(0)['geo_locations']);
    }

    /**
     * 🔴 D8. Ubicación «sucursal»: `custom_locations` con la latitud y longitud de la primera sucursal del comercio
     * (`addresses`), en kilómetros (la unidad por defecto de Meta es la milla).
     *
     * @group meta
     * @test
     */
    public function ubicacion_de_la_sucursal()
    {
        DB::table('addresses')->insert([
            'street' => 'San Martín', 'street_number' => '100', 'city' => 'Rafaela', 'province' => 'Santa Fe',
            'lat' => '-31.2503', 'lng' => '-61.4867', 'user_id' => $this->dueno->id, 'default_address' => 1,
            'created_at' => '2026-12-01 10:00:00', 'updated_at' => '2026-12-01 10:00:00',
        ]);

        $resultado = $this->armar_embudo(['ubicacion' => ['tipo' => 'sucursal', 'radio_km' => 10]]);

        $this->assertFalse($resultado['rechazada'], $resultado['texto']);

        $ubicaciones = $this->segmentacion_del_conjunto(0)['geo_locations']['custom_locations'];
        $this->assertCount(1, $ubicaciones);
        $this->assertEqualsWithDelta(-31.2503, (float) $ubicaciones[0]['latitude'], 0.00001);
        $this->assertEqualsWithDelta(-61.4867, (float) $ubicaciones[0]['longitude'], 0.00001);
        $this->assertEquals(10, $ubicaciones[0]['radius']);
        $this->assertSame('kilometer', $ubicaciones[0]['distance_unit']);
    }

    /**
     * 🔴 API-META §5. El radio de una ciudad va de 17 a 80 km: fuera de ese rango se rechaza con el motivo y sin crear
     * nada (el plan decía 15 km en el ejemplo, pero Meta no lo acepta para `cities`).
     *
     * @group meta
     * @test
     */
    public function radio_de_ciudad_fuera_de_rango()
    {
        $this->conector_con_anuncios();
        $this->fake_meta($this->stubs_de_anuncios());

        $corto = $this->herramienta('armar_embudo_en_meta', $this->pedido_de_embudo(['ubicacion' => ['tipo' => 'ciudad', 'key' => '2420605', 'radio_km' => 15]]));
        $this->assertRechazada($corto, 'Un radio de 15 km no vale para una ciudad');
        $this->assertStringContainsString('17', $corto['texto']);

        $largo = $this->herramienta('armar_embudo_en_meta', $this->pedido_de_embudo(['ubicacion' => ['tipo' => 'ciudad', 'key' => '2420605', 'radio_km' => 81]]));
        $this->assertRechazada($largo, 'Un radio de 81 km no vale para una ciudad');
        $this->assertStringContainsString('80', $largo['texto']);

        $this->assertSame([], $this->escrituras_a_graph());
        $this->assertSame([], $this->registro_publicitario());
    }
}
