<?php

namespace Tests\Feature\Meta;

use App\Models\Article;
use App\Models\Sale;
use App\Services\AsistenteIa\HerramientasDeMeta;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

/**
 * Misión meta-campanas-agente (14/12/2026), ETAPA E3 — CA1, CA2, CA3 y CA5 del plan: `consultar_videos_de_redes`, el
 * inventario de los videos que ya tiene el negocio en la Página y en Instagram, con sus métricas y una propuesta por
 * etapa del embudo.
 *
 * Contrato que fija:
 *   - `consultar_videos_de_redes {desde?, limite?}` (SÓLO LEE; se ofrece con `anuncios_disponibles`, después de las 14).
 *     Devuelve `{videos: [...], propuesta: {frio, remarketing, carrito}, nota?}`. Cada video:
 *     `plataforma` (facebook|instagram), `id`, `enlace`, `duracion_segundos`, `reproducciones`, `retencion_pct`,
 *     `me_gusta`, `comentarios`, `compartidos`, `guardados` (los que la plataforma no da van en null).
 *   - Facebook: token de la PÁGINA (`GET 101?fields=access_token`); `GET 101/videos` con `limit`; por video,
 *     `GET <id>/video_insights?metric=total_video_views,total_video_avg_time_watched,total_video_complete_views`.
 *     Retención % = tiempo promedio / duración, con un decimal.
 *   - Instagram: `GET 201/media` (sólo los videos) y por reel `GET <id>/insights?metric=views,reach,saved,shares,
 *     total_interactions,ig_reels_avg_watch_time`. Nunca `plays`, `impressions` ni `video_views` (enmienda 13).
 *   - Sin `read_insights` / `instagram_manage_insights` en `extra_config.scopes` NO se llama a ningún insights: salen las
 *     métricas básicas y la `nota` «volver a conectar con permisos nuevos». Un error de permisos de Graph en insights
 *     (códigos 10 o 200) vuelve como nota, nunca como error de toda la herramienta.
 *   - Propuesta (determinista): frío = los 3 de mayor retención con al menos 100 reproducciones; remarketing = los que en
 *     el texto mencionan testimonio, opinión, envío, cuotas, garantía o «cómo comprar»; carrito = los que nombran un
 *     artículo de los más vendidos del catálogo.
 *   - Ninguna herramienta de E3 escribe en Graph.
 *
 * 🔴 Todo con `fake_meta()`: ningún test sale a Meta.
 *
 * @group meta
 */
class Inventario_de_videos_Test extends MetaTestCase
{
    /**
     * Una consulta del inventario con la escena completa de Graph y los dos permisos de métricas.
     *
     * @param  array  $input  Lo que manda el modelo.
     * @param  array  $sobre  Stubs que pisan los de la escena.
     * @return array  El resultado de `herramienta()`.
     */
    protected function consultar_inventario(array $input = [], array $sobre = [])
    {
        $this->conector_con_metricas();
        $this->fake_meta($this->stubs_de_videos_de_redes($sobre));

        return $this->herramienta('consultar_videos_de_redes', $input);
    }

    /**
     * Un artículo con una venta de unidades (entra a «los más vendidos» del catálogo).
     *
     * @param  string  $nombre
     * @param  float  $unidades
     * @return \App\Models\Article
     */
    protected function articulo_vendido($nombre, $unidades)
    {
        $articulo = Article::create([
            'name'        => $nombre,
            'user_id'     => $this->dueno->id,
            'status'      => 'active',
            'stock'       => 10,
            'cost'        => 100,
            'final_price' => 200,
        ]);

        $venta = Sale::create(['user_id' => $this->dueno->id, 'total' => 100, 'terminada' => 1, 'moneda_id' => 1, 'created_at' => now()->subDays(5)]);

        DB::table('article_purchases')->insert([
            'article_id' => $articulo->id,
            'sale_id'    => $venta->id,
            'amount'     => $unidades,
            'created_at' => now()->subDays(5),
        ]);

        return $articulo;
    }

    /**
     * 🔴 CA1. Con los dos permisos, cada video trae plataforma, id, enlace, duración, reproducciones, retención, me gusta,
     * comentarios, compartidos y guardados; y la propuesta pone en «frío» los 3 de mayor retención (con 100 reproducciones
     * o más) en orden.
     *
     * @group meta
     * @test
     */
    public function ca1_el_inventario_trae_las_metricas_de_cada_video_y_propone_el_frio()
    {
        $resultado = $this->consultar_inventario();

        $this->assertFalse($resultado['rechazada'], $resultado['texto']);

        $videos = $this->videos_por_id($resultado);

        $this->assertSame(['8001', '8002', '8003', '8004', '8005', '9001'], array_map('strval', array_keys($videos)), 'Los 5 de la Página y el reel; la foto de Instagram no es un video.');

        // Un video de Facebook, completo.
        $uno = $videos['8002'];
        $this->assertSame('facebook', $uno['plataforma']);
        $this->assertSame('https://www.facebook.com/101/videos/8002/', $uno['enlace']);
        $this->assertEquals(30, $uno['duracion_segundos']);
        $this->assertEquals(900, $uno['reproducciones']);
        $this->assertEquals(80.0, $uno['retencion_pct'], 'Tiempo promedio 24 s sobre 30 s de duración.');
        $this->assertEquals(30, $uno['me_gusta']);
        $this->assertEquals(2, $uno['comentarios']);
        $this->assertArrayHasKey('compartidos', $uno);
        $this->assertArrayHasKey('guardados', $uno);

        $this->assertEquals(75.0, $videos['8001']['retencion_pct']);
        $this->assertEquals(30.0, $videos['8003']['retencion_pct']);
        $this->assertEquals(95.0, $videos['8004']['retencion_pct']);
        $this->assertEquals(60.0, $videos['8005']['retencion_pct']);

        // El reel de Instagram.
        $reel = $videos['9001'];
        $this->assertSame('instagram', $reel['plataforma']);
        $this->assertSame('https://www.instagram.com/reel/AAA/', $reel['enlace']);
        $this->assertEquals(2000, $reel['reproducciones']);
        $this->assertEquals(40, $reel['me_gusta']);
        $this->assertEquals(3, $reel['comentarios']);
        $this->assertEquals(15, $reel['compartidos']);
        $this->assertEquals(20, $reel['guardados']);

        // Frío: los 3 de mayor retención entre los que tienen 100 reproducciones o más (8004 tiene 95 % pero sólo 50).
        $this->assertSame(['8002', '8001', '8005'], $resultado['datos']['propuesta']['frio']);
        $this->assertNotContains('8004', $resultado['datos']['propuesta']['frio']);

        $this->assertSame([], $this->escrituras_a_graph(), 'El inventario sólo lee.');
    }

    /**
     * Las métricas que se piden son las vigentes (enmienda 13) y las de Facebook van con el token de la Página.
     *
     * @group meta
     * @test
     */
    public function ca1_pide_las_metricas_vigentes_y_las_de_la_pagina_van_con_su_token()
    {
        $this->consultar_inventario();

        $de_video = $this->pedido_a('GET', '8001/video_insights');
        $this->assertNotNull($de_video, 'Tiene que leer las métricas del video de la Página.');
        $this->assertSame(self::METRICAS_DE_VIDEO_DE_PAGINA, $this->query_de($de_video)['metric']);
        $this->assertSame(self::TOKEN_DE_PAGINA, $this->bearer_de($de_video), 'Los insights del video salen con el token de la Página.');

        $de_reel = $this->pedido_a('GET', '9001/insights');
        $this->assertNotNull($de_reel, 'Tiene que leer las métricas del reel.');
        $this->assertSame(self::METRICAS_DE_REEL, $this->query_de($de_reel)['metric']);

        // La foto de Instagram no es un video: no se le piden métricas.
        $this->assertNull($this->pedido_a('GET', '9002/insights'));

        // Nunca las métricas dadas de baja.
        foreach ($this->pedidos_a_graph() as $pedido) {
            $query = $this->query_de($pedido);
            if (isset($query['metric'])) {
                foreach (['plays', 'impressions', 'total_video_impressions'] as $baja) {
                    $this->assertNotContains($baja, explode(',', $query['metric']), 'Métrica dada de baja: ' . $baja);
                }
                $this->assertNotContains('video_views', explode(',', $query['metric']));
            }
        }

        // La lista de videos de la Página pide duración, comentarios y reacciones.
        $lista = $this->pedido_a('GET', '101/videos');
        $this->assertNotNull($lista);
        foreach (['length', 'permalink_url', 'created_time', 'comments', 'reactions'] as $campo) {
            $this->assertStringContainsString($campo, $this->query_de($lista)['fields'], 'La lista de videos tiene que pedir ' . $campo);
        }
    }

    /**
     * La propuesta de remarketing sale del texto del video y la de carrito, de los artículos más vendidos (y sólo de ésos).
     *
     * @group meta
     * @test
     */
    public function ca1_la_propuesta_de_remarketing_y_de_carrito()
    {
        $this->articulo_vendido('Amoladora Bosch', 40);
        // Existe en el catálogo pero no se vendió: no cuenta como «más vendido».
        Article::create(['name' => 'Taladro Percutor', 'user_id' => $this->dueno->id, 'status' => 'active', 'stock' => 3, 'cost' => 100, 'final_price' => 200]);

        $resultado = $this->consultar_inventario([], [
            $this->patron_graph('101/videos*') => Http::response(['data' => array_merge($this->videos_de_pagina_en_meta()['data'], [[
                'id' => '8006', 'title' => 'El taladro percutor', 'description' => 'Todo sobre el taladro percutor', 'length' => 30.0,
                'created_time' => '2026-12-14T12:00:00+0000', 'permalink_url' => '/101/videos/8006/',
                'comments' => ['summary' => ['total_count' => 0]], 'reactions' => ['summary' => ['total_count' => 0]],
            ]])], 200),
            $this->patron_graph('8006/video_insights*') => Http::response($this->metricas_de_video_de_pagina(10, 10000), 200),
        ]);

        $this->assertFalse($resultado['rechazada'], $resultado['texto']);

        $propuesta = $resultado['datos']['propuesta'];

        // Remarketing: 8003 (testimonio y envío) y el reel 9001 (cuotas).
        $this->assertSame(['8003', '9001'], $propuesta['remarketing']);

        // Carrito: 8005 nombra a la «amoladora bosch», que está entre los más vendidos; 8006 nombra a un taladro que nunca se vendió.
        $this->assertSame(['8005'], $propuesta['carrito']);
    }

    /**
     * `desde` descarta lo anterior y `limite` se pasa a Graph.
     *
     * @group meta
     * @test
     */
    public function ca1_desde_y_limite_acotan_el_inventario()
    {
        $resultado = $this->consultar_inventario(['desde' => '2026-12-13', 'limite' => 3]);

        $this->assertFalse($resultado['rechazada'], $resultado['texto']);

        $this->assertSame(['8004', '8005', '9001'], array_map('strval', array_keys($this->videos_por_id($resultado))), 'Sólo lo publicado desde el 13/12.');

        $this->assertSame('3', (string) $this->query_de($this->pedido_a('GET', '101/videos'))['limit']);
        $this->assertSame('3', (string) $this->query_de($this->pedido_a('GET', '201/media'))['limit']);
    }

    /**
     * 🔴 CA2. Sin `read_insights` ni `instagram_manage_insights` no se llama a ningún insights: salen las métricas básicas
     * (duración, me gusta, comentarios) y la nota de reconexión. Nunca un 500.
     *
     * @group meta
     * @test
     */
    public function ca2_sin_los_permisos_de_metricas_no_se_llama_a_insights_y_avisa_que_hay_que_reconectar()
    {
        $this->conector_con_anuncios();
        $this->fake_meta($this->stubs_de_videos_de_redes());

        $resultado = $this->herramienta('consultar_videos_de_redes', []);

        $this->assertFalse($resultado['rechazada'], $resultado['texto']);

        foreach ($this->pedidos_a_graph() as $pedido) {
            $this->assertStringNotContainsString('insights', $pedido->url(), 'Sin permisos no se pide ninguna métrica: ' . $pedido->url());
        }

        $videos = $this->videos_por_id($resultado);
        $this->assertSame(['8001', '8002', '8003', '8004', '8005', '9001'], array_map('strval', array_keys($videos)));

        $this->assertEquals(30, $videos['8002']['duracion_segundos']);
        $this->assertEquals(30, $videos['8002']['me_gusta']);
        $this->assertEquals(2, $videos['8002']['comentarios']);
        $this->assertEquals(40, $videos['9001']['me_gusta']);
        $this->assertNull($videos['8002']['reproducciones']);
        $this->assertNull($videos['8002']['retencion_pct']);
        $this->assertNull($videos['9001']['reproducciones']);

        $this->assertStringContainsString('volver a conectar con permisos nuevos', $resultado['datos']['nota']);

        // Sin retención no hay frío que proponer.
        $this->assertSame([], $resultado['datos']['propuesta']['frio']);

        $this->assertSame([], $this->escrituras_a_graph());
    }

    /**
     * Con uno solo de los dos permisos, se leen las métricas de esa plataforma y no las de la otra.
     *
     * @group meta
     * @test
     */
    public function ca2_con_un_solo_permiso_se_leen_las_metricas_de_esa_plataforma()
    {
        $this->conector_con_anuncios(['scopes' => array_merge(self::PERMISOS, ['read_insights'])]);
        $this->fake_meta($this->stubs_de_videos_de_redes());

        $resultado = $this->herramienta('consultar_videos_de_redes', []);

        $this->assertFalse($resultado['rechazada'], $resultado['texto']);

        $this->assertNotNull($this->pedido_a('GET', '8001/video_insights'));
        $this->assertNull($this->pedido_a('GET', '9001/insights'), 'Sin instagram_manage_insights no se piden las métricas del reel.');

        $videos = $this->videos_por_id($resultado);
        $this->assertEquals(900, $videos['8002']['reproducciones']);
        $this->assertNull($videos['9001']['reproducciones']);
        $this->assertStringContainsString('volver a conectar con permisos nuevos', $resultado['datos']['nota']);
    }

    /**
     * 🔴 CA3. Un error de permisos de Graph (código 10 o 200) en los insights vuelve como nota: la herramienta no falla.
     *
     * @group meta
     * @test
     */
    public function ca3_un_error_de_permisos_en_insights_vuelve_como_nota()
    {
        $resultado = $this->consultar_inventario([], [
            $this->patron_graph('8002/video_insights*') => Http::response($this->error_de_graph(10, 'Application does not have permission for this action'), 403),
            $this->patron_graph('9001/insights*')       => Http::response($this->error_de_graph(200, '(#200) Requires instagram_manage_insights permission'), 403),
        ]);

        $this->assertFalse($resultado['rechazada'], 'No es un error de toda la herramienta: ' . $resultado['texto']);
        $this->assertFalse($resultado['is_error']);

        $videos = $this->videos_por_id($resultado);

        $this->assertSame(['8001', '8002', '8003', '8004', '8005', '9001'], array_map('strval', array_keys($videos)), 'Los videos salen igual.');
        $this->assertNull($videos['8002']['reproducciones']);
        $this->assertNull($videos['9001']['reproducciones']);
        $this->assertEquals(1200, $videos['8001']['reproducciones'], 'Los demás conservan sus métricas.');

        $this->assertNotEmpty($resultado['datos']['nota']);
        $this->assertStringContainsString('8002', $resultado['datos']['nota'], 'La nota dice de qué video no se pudo leer.');

        // 8002 no tiene métricas: no puede ser parte del frío.
        $this->assertNotContains('8002', $resultado['datos']['propuesta']['frio']);
    }

    /**
     * Un token vencido (190) sí es un error de la herramienta, con la indicación de reconectar.
     *
     * @group meta
     * @test
     */
    public function un_token_vencido_dice_que_hay_que_reconectar()
    {
        $resultado = $this->consultar_inventario([], [
            $this->patron_graph('101?*') => Http::response($this->error_de_graph(190, 'Error validating access token'), 401),
        ]);

        $this->assertTrue($resultado['is_error']);
        $this->assertStringContainsString('Volvé a conectar', $resultado['texto']);
    }

    /**
     * 🔴 CA5. La herramienta es de lectura: no escribe en Meta, se puede usar en un turno desatendido, se ofrece sólo con
     * anuncios prendidos y sólo al dueño, y va después de las 14 de anuncios.
     *
     * @group meta
     * @test
     */
    public function ca5_es_una_lectura_y_se_ofrece_solo_prendida_y_al_dueno()
    {
        $this->conector_con_metricas();
        $this->fake_meta($this->stubs_de_videos_de_redes());

        $this->assertTrue(HerramientasDeMeta::maneja('consultar_videos_de_redes'));
        $this->assertFalse(HerramientasDeMeta::escribe('consultar_videos_de_redes'), 'El inventario sólo lee.');

        $normales = $this->nombres_de_herramientas($this->turno_del_agente());
        $this->assertSame(
            array_merge(self::HERRAMIENTAS, $this->herramientas_de_anuncios(), $this->herramientas_de_videos()),
            array_slice($normales, -(4 + 14 + count($this->herramientas_de_videos()))),
            'Van al final de build_tools(), a continuación de las 14.'
        );

        // Desatendido: la lectura sí funciona.
        $turno = $this->turno_del_agente(null, true);
        $this->assertContains('consultar_videos_de_redes', $this->nombres_de_herramientas($turno));
        $lectura = $this->herramienta('consultar_videos_de_redes', [], $turno);
        $this->assertFalse($lectura['rechazada'], $lectura['texto']);

        $this->assertSame([], $this->escrituras_a_graph());

        // Sin el interruptor de anuncios no se ofrece ni se ejecuta.
        config(['services.meta.anuncios_disponibles' => false]);
        $this->assertNotContains('consultar_videos_de_redes', $this->nombres_de_herramientas($this->turno_del_agente()));
        $this->assertFalse(HerramientasDeMeta::maneja('consultar_videos_de_redes'));

        // Un empleado no las ve.
        config(['services.meta.anuncios_disponibles' => true]);
        $empleado = $this->actuar_como_empleado();
        $del_empleado = $this->nombres_de_herramientas($this->turno_del_agente($empleado));
        foreach ($this->herramientas_de_videos() as $nombre) {
            $this->assertNotContains($nombre, $del_empleado, $nombre . ' no se ofrece a un empleado.');
        }
    }
}
