<?php

namespace Tests\Feature\Meta;

/**
 * Misión meta-campanas-agente (14/12/2026), ETAPA E1 — CA17 del plan (D11): las métricas por conjunto o anuncio, por
 * día, y las cuatro recomendaciones deterministas. Todo es LECTURA: recomendar no escribe nada en Meta.
 *
 * Contrato que fija:
 *   - `consultar_metricas_de_anuncios {campana_id?, nivel: conjunto|anuncio, desde?, hasta?, por_dia?}` →
 *     `GET act_301/insights` con `level=adset` (o `ad`), `time_range={"since","until"}` (como máximo 90 días),
 *     `time_increment=1` sólo con `por_dia`, `filtering` por `campaign.id` cuando hay `campana_id` y `fields` con
 *     `adset_id,adset_name` (o `ad_id,ad_name`), `spend`, `impressions`, `reach`, `clicks`, `ctr`, `frequency`,
 *     `actions`.
 *   - Devuelve `{filas: [{conjunto_id|anuncio_id, conjunto|anuncio, fecha, gasto, impresiones, alcance, clics, ctr,
 *     frecuencia, resultados}], recomendaciones: [{tipo, objeto_id, texto}]}`; `resultados` sigue la regla de
 *     `MetaRendimientoService` (un `action_type` por grupo, nunca la suma: `lead` y `onsite_conversion.lead_grouped`
 *     son el mismo hecho).
 *   - Recomendaciones (constantes, umbrales exactos):
 *       `cambiar_creativo`  anuncio con ≥ 1.000 impresiones y CTR < 0,5 %  → «cambiar el video o la imagen».
 *       `renovar_creativo`  conjunto con frecuencia > 3,0                    → «renovar el creativo».
 *       `escalar`           conjunto con ≥ 10 resultados y costo por resultado ≤ 0,7 × el de la campaña (los
 *                           conjuntos de la respuesta) → «escalar 20 %» (sólo propone: subir es tarjeta).
 *       `pausar`            conjunto con gasto ≥ 2 × su presupuesto diario (registro local) y 0 resultados → «pausar».
 *
 * 🔴 Todo con `fake_meta()`: ningún test sale a Meta.
 *
 * @group meta
 */
class Metricas_y_recomendaciones_Test extends MetaTestCase
{
    /**
     * Prepara la escena: dueño con anuncios, embudo registrado (presupuestos de ARS 8.000 y ARS 2.000 por día) y los
     * insights que se le pasen (por referencia: el test puede cambiarlos entre una consulta y otra).
     *
     * @param  array  $filas  `[level => [fila, …]]`.
     * @return void
     */
    protected function escena(array &$filas)
    {
        $this->conector_con_anuncios();
        $this->registrar_embudo('ACTIVE');
        $this->fake_meta($this->stubs_de_anuncios([
            $this->patron_graph('act_301/insights*') => $this->insights_por_nivel($filas),
        ]));
    }

    /**
     * Las recomendaciones del resultado agrupadas: `[tipo => [objeto_id, …]]` (ids ordenados, como string).
     *
     * @param  array  $resultado  Lo que devolvió `herramienta()`.
     * @return array<string,array<int,string>>
     */
    protected function recomendaciones_de(array $resultado)
    {
        $this->assertFalse($resultado['rechazada'], $resultado['texto']);
        $this->assertArrayHasKey('recomendaciones', $resultado['datos'], 'El resultado trae `recomendaciones`.');

        $agrupadas = [];

        foreach ($resultado['datos']['recomendaciones'] as $recomendacion) {

            $this->assertNotSame('', trim((string) $recomendacion['texto']));
            $agrupadas[$recomendacion['tipo']][] = (string) $recomendacion['objeto_id'];
        }

        foreach ($agrupadas as $tipo => $ids) {
            sort($ids);
            $agrupadas[$tipo] = $ids;
        }

        return $agrupadas;
    }

    /**
     * Una fila de insights a nivel conjunto con su costo por resultado ya resuelto en `spend` y `actions`.
     *
     * @param  string  $conjunto_id
     * @param  float  $gasto
     * @param  int  $resultados
     * @param  string  $frecuencia
     * @return array
     */
    protected function fila_de_conjunto($conjunto_id, $gasto, $resultados, $frecuencia = '1.50')
    {
        return $this->fila_de_insights([
            'adset_id'   => (string) $conjunto_id,
            'adset_name' => 'Conjunto ' . $conjunto_id,
            'spend'      => number_format($gasto, 2, '.', ''),
            'frequency'  => $frecuencia,
            'actions'    => $resultados > 0 ? $this->conversaciones($resultados) : [],
        ]);
    }

    /**
     * 🔴 CA17. Por conjunto y por día: el pedido sale con `level=adset`, `time_increment=1`, el filtro por campaña y los
     * campos del plan; el agente recibe una fila por conjunto y día, sin doble conteo de `action_type`.
     *
     * @group meta
     * @test
     */
    public function por_dia_a_nivel_conjunto()
    {
        $acciones = [
            ['action_type' => 'onsite_conversion.messaging_conversation_started_7d', 'value' => '5'],
            ['action_type' => 'lead', 'value' => '2'],
            ['action_type' => 'onsite_conversion.lead_grouped', 'value' => '2'],
            ['action_type' => 'link_click', 'value' => '9'],
        ];

        $filas = ['adset' => [
            $this->fila_de_insights(['adset_id' => self::CONJUNTO_FRIO_ID, 'adset_name' => 'Frío', 'date_start' => '2026-12-14', 'date_stop' => '2026-12-14', 'spend' => '1234.50', 'actions' => $acciones]),
            $this->fila_de_insights(['adset_id' => self::CONJUNTO_FRIO_ID, 'adset_name' => 'Frío', 'date_start' => '2026-12-15', 'date_stop' => '2026-12-15', 'spend' => '900.00', 'actions' => $acciones]),
            $this->fila_de_insights(['adset_id' => self::CONJUNTO_REMARKETING_ID, 'adset_name' => 'Remarketing', 'date_start' => '2026-12-14', 'date_stop' => '2026-12-14', 'spend' => '300.00', 'actions' => $acciones]),
            $this->fila_de_insights(['adset_id' => self::CONJUNTO_REMARKETING_ID, 'adset_name' => 'Remarketing', 'date_start' => '2026-12-15', 'date_stop' => '2026-12-15', 'spend' => '250.00', 'actions' => $acciones]),
        ]];
        $this->escena($filas);

        $resultado = $this->herramienta('consultar_metricas_de_anuncios', [
            'campana_id' => self::CAMPANA_ID, 'nivel' => 'conjunto', 'desde' => '2026-12-14', 'hasta' => '2026-12-15', 'por_dia' => true,
        ]);

        $this->assertFalse($resultado['rechazada'], $resultado['texto']);

        $pedido = $this->pedido_a('GET', 'act_301/insights');
        $this->assertNotNull($pedido);
        $this->assertSame(self::TOKEN, $this->bearer_de($pedido));

        $query = $this->query_de($pedido);
        $this->assertSame('adset', $query['level']);
        $this->assertSame('1', (string) $query['time_increment']);
        $this->assertSame(['since' => '2026-12-14', 'until' => '2026-12-15'], $this->decodificado($query['time_range']));

        $filtro = $this->decodificado($query['filtering'])[0];
        $this->assertSame('campaign.id', $filtro['field']);
        $this->assertStringContainsString(self::CAMPANA_ID, json_encode($filtro['value']));

        foreach (['adset_id', 'adset_name', 'spend', 'impressions', 'reach', 'clicks', 'ctr', 'frequency', 'actions'] as $campo) {
            $this->assertStringContainsString($campo, $query['fields'], 'El pedido tiene que pedir ' . $campo . '.');
        }

        $this->assertSame([], $this->escrituras_a_graph());

        // Una fila por conjunto y día.
        $filas_devueltas = $resultado['datos']['filas'];
        $this->assertCount(4, $filas_devueltas);
        $this->assertSame('2026-12-14', $filas_devueltas[0]['fecha']);
        $this->assertSame('Frío', $filas_devueltas[0]['conjunto']);
        $this->assertSame(self::CONJUNTO_FRIO_ID, (string) $filas_devueltas[0]['conjunto_id']);
        $this->assertEquals(1234.50, $filas_devueltas[0]['gasto']);
        $this->assertSame('2026-12-15', $filas_devueltas[1]['fecha']);
        $this->assertSame('Remarketing', $filas_devueltas[2]['conjunto']);

        // Sin doble conteo: `lead` y `lead_grouped` son el mismo hecho (2, no 4).
        $this->assertSame(
            [
                ['tipo' => 'conversaciones iniciadas', 'cantidad' => 5],
                ['tipo' => 'clientes potenciales', 'cantidad' => 2],
                ['tipo' => 'clics en el enlace', 'cantidad' => 9],
            ],
            $filas_devueltas[0]['resultados']
        );
    }

    /**
     * 🔴 CA17. Sin `por_dia` no se manda `time_increment` (una fila por conjunto en todo el período); a nivel anuncio
     * el pedido es `level=ad` con los campos del anuncio; y más de 90 días es un error sin pedido.
     *
     * @group meta
     * @test
     */
    public function sin_por_dia_nivel_anuncio_y_rango_largo()
    {
        $filas = ['ad' => [$this->fila_de_insights(['ad_id' => self::ANUNCIO_FRIO_ID, 'ad_name' => 'Anuncio frío'])]];
        $this->escena($filas);

        $largo = $this->herramienta('consultar_metricas_de_anuncios', ['nivel' => 'anuncio', 'desde' => '2026-01-01', 'hasta' => '2026-12-15']);
        $this->assertRechazada($largo, 'Casi un año de métricas diarias se rechaza');
        $this->assertSame([], $this->pedidos_a_graph());

        $resultado = $this->herramienta('consultar_metricas_de_anuncios', ['nivel' => 'anuncio', 'desde' => '2026-12-01', 'hasta' => '2026-12-15']);

        $this->assertFalse($resultado['rechazada'], $resultado['texto']);

        $query = $this->query_de($this->pedido_a('GET', 'act_301/insights'));
        $this->assertSame('ad', $query['level']);
        $this->assertTrue(!isset($query['time_increment']) || $query['time_increment'] === 'all_days', 'Sin por_dia no hay incremento diario.');
        $this->assertStringContainsString('ad_id', $query['fields']);
        $this->assertStringContainsString('ad_name', $query['fields']);
        $this->assertArrayNotHasKey('filtering', $query, 'Sin campana_id no se filtra.');

        $this->assertCount(1, $resultado['datos']['filas']);
        $this->assertSame('Anuncio frío', $resultado['datos']['filas'][0]['anuncio']);
    }

    /**
     * 🔴 CA17. CTR bajo: un anuncio con 10.000 impresiones y 0,49 % se recomienda cambiar; con 0,50 % no; y con 999
     * impresiones (menos de las 1.000 mínimas) tampoco, aunque el CTR sea 0.
     *
     * @group meta
     * @test
     */
    public function ctr_bajo_recomienda_cambiar_el_creativo()
    {
        $filas = ['ad' => [
            $this->fila_de_insights(['ad_id' => '5301', 'ad_name' => 'Anuncio A', 'impressions' => '10000', 'clicks' => '49', 'ctr' => '0.49']),
            $this->fila_de_insights(['ad_id' => '5302', 'ad_name' => 'Anuncio B', 'impressions' => '10000', 'clicks' => '50', 'ctr' => '0.50']),
            $this->fila_de_insights(['ad_id' => '5399', 'ad_name' => 'Anuncio C', 'impressions' => '999', 'clicks' => '0', 'ctr' => '0']),
        ]];
        $this->escena($filas);

        $resultado = $this->herramienta('consultar_metricas_de_anuncios', ['nivel' => 'anuncio']);
        $recomendaciones = $this->recomendaciones_de($resultado);

        $this->assertSame(['cambiar_creativo' => ['5301']], $recomendaciones);
        $this->assertStringContainsString('cambiar el video o la imagen', $resultado['texto']);
        $this->assertSame([], $this->escrituras_a_graph(), 'Recomendar no escribe nada.');
    }

    /**
     * 🔴 CA17. Frecuencia: 3,01 se recomienda renovar el creativo; 3,0 no.
     *
     * @group meta
     * @test
     */
    public function frecuencia_alta_recomienda_renovar_el_creativo()
    {
        $filas = ['adset' => [
            $this->fila_de_conjunto(self::CONJUNTO_FRIO_ID, 1000, 5, '3.01'),
            $this->fila_de_conjunto(self::CONJUNTO_REMARKETING_ID, 1000, 5, '3.0'),
        ]];
        $this->escena($filas);

        $resultado = $this->herramienta('consultar_metricas_de_anuncios', ['campana_id' => self::CAMPANA_ID, 'nivel' => 'conjunto']);

        $this->assertSame(['renovar_creativo' => [self::CONJUNTO_FRIO_ID]], $this->recomendaciones_de($resultado));
        $this->assertStringContainsString('renovar el creativo', $resultado['texto']);
    }

    /**
     * 🔴 CA17. Escalar: con 10 o más resultados y un costo por resultado de ≤ 0,7 × el de la campaña, se recomienda
     * escalar 20 % (sólo recomienda); con 9 resultados, no.
     *
     * @group meta
     * @test
     */
    public function costo_bajo_recomienda_escalar()
    {
        // Campaña: ARS 10.000 con 20 resultados = ARS 500. El Frío cuesta ARS 200 (≤ 350); el Remarketing, ARS 800.
        $filas = ['adset' => [
            $this->fila_de_conjunto(self::CONJUNTO_FRIO_ID, 2000, 10),
            $this->fila_de_conjunto(self::CONJUNTO_REMARKETING_ID, 8000, 10),
        ]];
        $this->escena($filas);

        $resultado = $this->herramienta('consultar_metricas_de_anuncios', ['campana_id' => self::CAMPANA_ID, 'nivel' => 'conjunto']);

        $this->assertSame(['escalar' => [self::CONJUNTO_FRIO_ID]], $this->recomendaciones_de($resultado));
        $this->assertStringContainsString('escalar 20 %', $resultado['texto']);
        $this->assertSame([], $this->escrituras_a_graph(), 'Escalar es una recomendación: subir el presupuesto es una tarjeta.');

        // Con 9 resultados el Frío ya no alcanza el mínimo para escalar.
        $filas['adset'] = [
            $this->fila_de_conjunto(self::CONJUNTO_FRIO_ID, 2000, 9),
            $this->fila_de_conjunto(self::CONJUNTO_REMARKETING_ID, 8000, 10),
        ];

        $con_nueve = $this->herramienta('consultar_metricas_de_anuncios', ['campana_id' => self::CAMPANA_ID, 'nivel' => 'conjunto']);

        $this->assertSame([], $this->recomendaciones_de($con_nueve));
    }

    /**
     * 🔴 CA17. Pausar: un conjunto que gastó 2 veces su presupuesto diario (ARS 16.000) o más sin ningún resultado se
     * recomienda pausar; con un poco menos, o con un resultado, no. El otro conjunto (ARS 3.000 contra 2 × ARS 2.000)
     * no cumple.
     *
     * @group meta
     * @test
     */
    public function gasto_sin_resultados_recomienda_pausar()
    {
        $filas = ['adset' => [
            $this->fila_de_conjunto(self::CONJUNTO_FRIO_ID, 17000, 0),
            $this->fila_de_conjunto(self::CONJUNTO_REMARKETING_ID, 3000, 0),
        ]];
        $this->escena($filas);

        $resultado = $this->herramienta('consultar_metricas_de_anuncios', ['campana_id' => self::CAMPANA_ID, 'nivel' => 'conjunto']);

        $this->assertSame(['pausar' => [self::CONJUNTO_FRIO_ID]], $this->recomendaciones_de($resultado));
        $this->assertSame([], $this->escrituras_a_graph(), 'Pausar acá es una recomendación; la pausa de verdad la hace pausar_en_meta o la vigilancia.');

        // Bajo el umbral (ARS 15.900 < 16.000).
        $filas['adset'] = [$this->fila_de_conjunto(self::CONJUNTO_FRIO_ID, 15900, 0)];
        $this->assertSame([], $this->recomendaciones_de($this->herramienta('consultar_metricas_de_anuncios', ['campana_id' => self::CAMPANA_ID, 'nivel' => 'conjunto'])));

        // Con un resultado ya no es «sin resultados».
        $filas['adset'] = [$this->fila_de_conjunto(self::CONJUNTO_FRIO_ID, 17000, 1)];
        $this->assertSame([], $this->recomendaciones_de($this->herramienta('consultar_metricas_de_anuncios', ['campana_id' => self::CAMPANA_ID, 'nivel' => 'conjunto'])));
    }
}
