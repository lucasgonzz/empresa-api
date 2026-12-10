<?php

namespace Tests\Feature\Meta;

use App\Models\MetaPublicacion;
use App\Services\Meta\MetaPublicacionService;
use App\Services\Meta\MetaRendimientoService;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

/**
 * Misión meta-conexion-clientes, ronda 2 de corrección. Tests nuevos (no tocan los de aceptación):
 *   - Instagram espera a que el contenedor esté FINISHED antes de publicar.
 *   - Una escritura sin respuesta (timeout) no se reintenta a ciegas.
 *   - Los resultados de anuncios equivalentes no se suman.
 *   - `instagram_business_account` como id suelto no rompe los activos.
 *
 * @group meta
 */
class Correcciones_ronda_2_Test extends MetaTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // Los tests no duermen.
        config(['services.meta.contenedor_espera_ms' => 0, 'services.meta.contenedor_intentos' => 5]);
    }

    /**
     * Publica (ya) con el servicio, sin pasar por la tarjeta.
     *
     * @param  array  $destinos
     * @param  string|null  $programada
     * @return \App\Models\MetaPublicacion
     */
    protected function publicar_directo(array $destinos, $programada = null)
    {
        return (new MetaPublicacionService())->registrar_y_publicar($this->dueno->id, null, [
            'destinos'        => $destinos,
            'texto'           => 'Hola',
            'imagen_url'      => 'https://ejemplo.com/foto.jpg',
            'programada_para' => $programada,
        ]);
    }

    /**
     * Cuántos pedidos POST salieron a esa ruta.
     *
     * @param  string  $ruta
     * @return int
     */
    protected function posts_a($ruta)
    {
        $cuenta = 0;

        foreach ($this->pedidos_a_graph() as $pedido) {
            if ($this->es_pedido($pedido, 'POST', $ruta)) {
                $cuenta++;
            }
        }

        return $cuenta;
    }

    /**
     * IN_PROGRESS y después FINISHED: espera y publica una sola vez.
     *
     * @test
     */
    public function contenedor_en_proceso_espera_y_publica_una_vez()
    {
        $this->conector_meta_conectado();
        $stubs = $this->stubs_de_publicacion();
        $stubs['graph.facebook.com/' . self::GRAPH_VERSION . '/c1*'] = Http::sequence()
            ->push(['status_code' => 'IN_PROGRESS'], 200)
            ->push(['status_code' => 'FINISHED'], 200);
        $this->fake_meta($stubs);

        $fila = $this->publicar_directo(['instagram']);

        $this->assertSame('publicada', $fila->estado);
        $this->assertSame('m1', $fila->instagram_media_id);
        $this->assertSame(1, $this->posts_a('201/media_publish'));
    }

    /**
     * Contenedor en ERROR: fallo claro y no se publica.
     *
     * @test
     */
    public function contenedor_en_error_no_publica()
    {
        $this->conector_meta_conectado();
        $stubs = $this->stubs_de_publicacion();
        $stubs['graph.facebook.com/' . self::GRAPH_VERSION . '/c1*'] = Http::response(['status_code' => 'ERROR'], 200);
        $this->fake_meta($stubs);

        $fila = $this->publicar_directo(['instagram']);

        $this->assertSame('fallida', $fila->estado);
        $this->assertStringContainsString('ERROR', (string) $fila->error);
        $this->assertSame(0, $this->posts_a('201/media_publish'));
    }

    /**
     * Se agotan los intentos sin FINISHED: no se publica; la inmediata queda fallida con un mensaje honesto y la
     * programada vuelve a pendiente para el minuto siguiente.
     *
     * @test
     */
    public function contenedor_que_no_termina_no_publica_y_queda_reintentable()
    {
        $this->conector_meta_conectado();
        $stubs = $this->stubs_de_publicacion();
        $stubs['graph.facebook.com/' . self::GRAPH_VERSION . '/c1*'] = Http::response(['status_code' => 'IN_PROGRESS'], 200);
        $this->fake_meta($stubs);

        $inmediata = $this->publicar_directo(['instagram']);

        $this->assertSame('fallida', $inmediata->estado);
        $this->assertStringContainsString('procesando la imagen', (string) $inmediata->error);
        $this->assertSame(0, $this->posts_a('201/media_publish'));

        // Programada vencida: vuelve a pendiente.
        $programada = $this->publicar_directo(['instagram'], '2026-12-17 13:00:00');
        $this->assertSame('pendiente', $programada->estado);

        \Carbon\Carbon::setTestNow(\Carbon\Carbon::parse('2026-12-17 13:01:00'));
        (new MetaPublicacionService())->publicar_vencidas($this->dueno->id);

        $programada = $programada->fresh();
        $this->assertSame('pendiente', $programada->estado);
        $this->assertSame(1, (int) $programada->intentos);
        $this->assertSame(0, $this->posts_a('201/media_publish'));
    }

    /**
     * Un timeout al publicar en Facebook (photos) no se reintenta: una sola llamada y cierre con el aviso.
     *
     * @test
     */
    public function timeout_en_photos_no_se_reintenta()
    {
        $this->conector_meta_conectado();
        $stubs = $this->stubs_de_publicacion();
        $llamadas = 0;
        $stubs[$this->patron_graph('101/photos')] = function () use (&$llamadas) {
            $llamadas++;
            throw new ConnectionException('timeout');
        };
        $this->fake_meta($stubs);

        $fila = $this->publicar_directo(['facebook']);

        $this->assertSame('fallida', $fila->estado);
        $this->assertSame(MetaPublicacion::MAX_INTENTOS, (int) $fila->intentos);
        $this->assertStringContainsString('revisá', (string) $fila->error);
        $this->assertSame(1, $llamadas, 'Una sola llamada: no se reintenta.');
    }

    /**
     * Un timeout en media_publish: una sola llamada, sin reintento, aunque sea programada.
     *
     * @test
     */
    public function timeout_en_media_publish_no_se_reintenta()
    {
        $this->conector_meta_conectado();
        $stubs = $this->stubs_de_publicacion();
        $llamadas = 0;
        $stubs[$this->patron_graph('201/media_publish')] = function () use (&$llamadas) {
            $llamadas++;
            throw new ConnectionException('timeout');
        };
        $this->fake_meta($stubs);

        $programada = $this->publicar_directo(['instagram'], '2026-12-17 13:00:00');

        \Carbon\Carbon::setTestNow(\Carbon\Carbon::parse('2026-12-17 13:01:00'));
        (new MetaPublicacionService())->publicar_vencidas($this->dueno->id);
        (new MetaPublicacionService())->publicar_vencidas($this->dueno->id);

        $programada = $programada->fresh();
        $this->assertSame('fallida', $programada->estado);
        $this->assertStringContainsString('Instagram', (string) $programada->error);
        $this->assertSame(1, $llamadas, 'Una sola llamada: no se reintenta.');
    }

    /**
     * lead + lead_grouped = 10 (no 20); purchase + omni_purchase = 3 (no 6).
     *
     * @test
     */
    public function resultados_equivalentes_no_se_suman()
    {
        $this->conector_meta_conectado();
        $this->fake_meta([
            $this->patron_graph('act_301/insights*') => Http::response(['data' => [[
                'campaign_name' => 'C', 'spend' => '10', 'reach' => '1', 'impressions' => '1', 'clicks' => '1',
                'actions' => [
                    ['action_type' => 'lead', 'value' => '10'],
                    ['action_type' => 'onsite_conversion.lead_grouped', 'value' => '10'],
                    ['action_type' => 'purchase', 'value' => '3'],
                    ['action_type' => 'omni_purchase', 'value' => '3'],
                ],
            ]]], 200),
        ]);

        $resultado = (new MetaRendimientoService())->consultar($this->dueno->id, '2026-12-01', '2026-12-15');

        $this->assertSame([
            ['tipo' => 'clientes potenciales', 'cantidad' => 10],
            ['tipo' => 'compras', 'cantidad' => 3],
        ], $resultado['campanas'][0]['resultados']);
    }

    /**
     * Sin `lead` ni `omni_purchase` se usa el segundo de la prioridad.
     *
     * @test
     */
    public function resultados_toma_el_segundo_si_falta_el_primero()
    {
        $this->conector_meta_conectado();
        $this->fake_meta([
            $this->patron_graph('act_301/insights*') => Http::response(['data' => [[
                'campaign_name' => 'C', 'spend' => '1', 'reach' => '1', 'impressions' => '1', 'clicks' => '1',
                'actions' => [
                    ['action_type' => 'onsite_conversion.lead_grouped', 'value' => '7'],
                    ['action_type' => 'purchase', 'value' => '2'],
                ],
            ]]], 200),
        ]);

        $resultado = (new MetaRendimientoService())->consultar($this->dueno->id, '2026-12-01', '2026-12-15');

        $this->assertSame([
            ['tipo' => 'clientes potenciales', 'cantidad' => 7],
            ['tipo' => 'compras', 'cantidad' => 2],
        ], $resultado['campanas'][0]['resultados']);
    }

    /**
     * `instagram_business_account` como id suelto (string): no rompe y se toma como id sin usuario.
     *
     * @test
     */
    public function activos_con_instagram_como_id_suelto()
    {
        $this->conector_meta_conectado();
        $this->fake_meta([
            $this->patron_graph('me/accounts*')   => Http::response(['data' => [
                ['id' => '101', 'name' => 'Ferretería Prueba', 'followers_count' => 5, 'instagram_business_account' => '201'],
            ]], 200),
            $this->patron_graph('me/adaccounts*') => Http::response($this->cuentas_varias(), 200),
        ]);

        $respuesta = $this->getJson('api/integraciones/meta/activos');

        $respuesta->assertStatus(200);
        $this->assertSame(['id' => '201', 'usuario' => ''], $respuesta->json('paginas.0.instagram'));
    }
}
