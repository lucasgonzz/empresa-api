<?php

namespace Tests\Feature\Meta;

use App\Http\Controllers\Helpers\asistente_ia\EjecutorAccionesIaHelper;
use App\Models\AiMessageAction;
use App\Models\User;
use App\Services\AsistenteIa\HerramientasDeCarga;
use App\Services\AsistenteIa\HerramientasDeMeta;
use App\Services\Meta\MetaGraphClient;
use App\Services\Meta\MetaOperacionNoPermitidaException;
use Carbon\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;

/**
 * Misión meta-campanas-agente (14/12/2026), ETAPA E4 — CA7 y CA8 del plan: usar el video editado que quedó en el admin,
 * para anunciarlo (`subir_video_a_meta` con `video_uuid`) o para publicarlo como reel con tarjeta (`proponer_publicacion_de_video`).
 *
 * Contrato que fija:
 *   - `consultar_videos_para_anuncios` (LECTURA, sirve en un turno desatendido): `datos.videos` = los videos del dueño con
 *     `uuid`, `nombre_archivo`, `estado`, `etapa`, `nota`, `editado_duracion_segundos`; los que esperan se refrescan contra el admin (V4).
 *   - `proponer_publicacion_de_video {video_uuid, destinos, texto, programar_para?}` (ESCRIBE: se rechaza en un turno desatendido):
 *     deja una tarjeta `publicacion_video_meta` y no sale NADA a Meta ni al admin. Se rechaza (sin tarjeta) un video que no existe,
 *     de otro dueño o que no está `editado`, un destino inválido, un texto vacío o de más de 2200 caracteres y una fecha pasada.
 *   - Al confirmar sin fecha: pide la URL firmada al admin (V5 `enlace`) y publica: Facebook `POST {pagina}/videos {file_url, description}`
 *     con el token de Página; Instagram `POST {ig}/media {media_type: REELS, video_url, caption}`, espera `status_code` FINISHED
 *     (`services.meta.reel_intentos` × `services.meta.reel_espera_ms`) y `POST {ig}/media_publish`. La fila de `meta_publicaciones`
 *     queda `tipo_contenido = reel` con `meta_video_uuid`.
 *   - Con fecha: queda `pendiente` y NO pide la URL todavía (vence en minutos): la pide el comando `meta:publicar-programadas` a su hora.
 *   - Si el contenedor del reel sigue procesándose al agotar la espera, la fila vuelve a `pendiente` unos minutos después; no falla.
 *   - `subir_video_a_meta {video_uuid, nombre}` usa la URL firmada de V5 como `file_url` de `advideos` y guarda el id en `meta_ad_video_id`.
 *   - Lista blanca: `POST {id}/videos` sólo con `file_url` (https) y `description`, ruta anclada `^[0-9]+/videos$`.
 *
 * 🔴 SEGURIDAD: la tarjeta va en `NUNCA_AUTO_CONFIRMABLES` y en `TIPOS_DE_DOS_ETAPAS`; ni en modo «directo» se confirma sola.
 *
 * 🔴 Todo con `fake_meta()`: ningún test sale a Meta ni al admin.
 *
 * @group meta
 */
class Usar_el_video_editado_Test extends MetaTestCase
{
    /** El uuid del video editado de la escena. */
    const UUID = '3f0c7d52-8a3e-4c1e-9d2b-1b7e5c0a6f11';

    /** La URL firmada que devuelve el admin. */
    const URL_FIRMADA = 'https://api-admin.comerciocity.com/meta-videos/7/editado?signature=abc';

    /** Texto del reel. */
    const TEXTO = 'Mirá cómo corta la amoladora';

    /**
     * La escena: anuncios prendidos con el conector completo, la espera del reel sin dormir y un video editado del dueño.
     *
     * @param  array  $video  Columnas de `meta_videos` a pisar.
     * @return void
     */
    protected function escena(array $video = [])
    {
        $this->conector_con_anuncios();

        config(['services.meta.reel_intentos' => 3, 'services.meta.reel_espera_ms' => 0]);

        $this->video(array_merge(['estado' => 'editado'], $video));
    }

    /**
     * Una fila `meta_videos` del dueño.
     *
     * @param  array  $columnas
     * @return int
     */
    protected function video(array $columnas = [])
    {
        return (int) DB::table('meta_videos')->insertGetId(array_merge([
            'owner_id'                  => $this->dueno->id,
            'uuid'                      => self::UUID,
            'nombre_archivo'            => 'crudo-frio.mp4',
            'mime'                      => 'video/mp4',
            'bytes'                     => 12582912,
            'parte_bytes'               => 5242880,
            'partes_totales'            => 3,
            'estado'                    => 'editado',
            'etapa'                     => 'frio',
            'editado_bytes'             => 9000000,
            'editado_duracion_segundos' => 42,
            'created_at'                => '2026-12-17 11:00:00',
            'updated_at'                => '2026-12-17 11:00:00',
        ], $columnas));
    }

    /**
     * Los stubs: el enlace firmado del admin, la publicación en Facebook y el reel de Instagram (contenedor ya terminado).
     *
     * @param  array  $sobre  Patrón => respuesta que pisan o suman.
     * @return array
     */
    protected function stubs_del_reel(array $sobre = [])
    {
        return $sobre + [
            'api-admin.comerciocity.com/api/inbound/meta-videos/' . self::UUID . '/enlace' => Http::response(['url' => self::URL_FIRMADA, 'vence_at' => '2026-12-17T18:00:00-03:00'], 200),
            $this->patron_graph('101?*')                 => Http::response(['access_token' => self::TOKEN_DE_PAGINA, 'id' => '101'], 200),
            $this->patron_graph('101/videos')            => Http::response(['id' => 'v77'], 200),
            $this->patron_graph('201/media')             => Http::response(['id' => 'c1'], 200),
            $this->patron_graph('c1?*')                  => Http::response(['id' => 'c1', 'status_code' => 'FINISHED'], 200),
            $this->patron_graph('201/media_publish')     => Http::response(['id' => 'r1'], 200),
        ];
    }

    /**
     * Propone publicar el video por la herramienta del agente y devuelve el resultado con su tarjeta (si dejó una).
     *
     * @param  array  $input
     * @param  array|null  $turno
     * @return array
     */
    protected function proponer_video(array $input, $turno = null)
    {
        $resultado = $this->herramienta('proponer_publicacion_de_video', array_merge([
            'video_uuid' => self::UUID,
            'destinos'   => ['facebook', 'instagram'],
            'texto'      => self::TEXTO,
        ], $input), $turno);

        $resultado['tarjeta'] = AiMessageAction::where('ai_message_id', $resultado['turno']['assistant']->id)
            ->where('tipo', 'publicacion_video_meta')
            ->orderByDesc('id')
            ->first();

        return $resultado;
    }

    /**
     * Los pedidos que salieron al admin.
     *
     * @return array<int,\Illuminate\Http\Client\Request>
     */
    protected function pedidos_al_admin()
    {
        $pedidos = [];

        foreach (Http::recorded()->all() as $par) {
            if (strpos($par[0]->url(), 'api-admin.comerciocity.com') !== false) {
                $pedidos[] = $par[0];
            }
        }

        return $pedidos;
    }

    /**
     * Las filas de `meta_publicaciones` del dueño.
     *
     * @return array<int,object>
     */
    protected function publicaciones()
    {
        return DB::table('meta_publicaciones')->where('user_id', $this->dueno->id)->orderBy('id')->get()->all();
    }

    /**
     * 🔴 Seguridad: la tarjeta nueva no se auto-confirma nunca (tampoco en modo «directo»), va por dos etapas y al FINAL de la lista;
     * la herramienta escribe, así que un turno desatendido la rechaza.
     *
     * @group meta
     * @test
     */
    public function la_tarjeta_va_en_las_listas_de_seguridad()
    {
        $this->assertSame('publicacion_video_meta', AiMessageAction::TIPO_PUBLICACION_VIDEO_META);

        $tipo = AiMessageAction::TIPO_PUBLICACION_VIDEO_META;

        $this->assertContains($tipo, HerramientasDeCarga::NUNCA_AUTO_CONFIRMABLES);
        $this->assertContains($tipo, EjecutorAccionesIaHelper::TIPOS_DE_DOS_ETAPAS);
        $this->assertNotContains($tipo, HerramientasDeCarga::AUTO_CONFIRMABLES_DIRECTO);
        $this->assertNotContains($tipo, HerramientasDeCarga::TIPOS_DE_ENVIO);
        $this->assertSame($tipo, EjecutorAccionesIaHelper::TIPOS_DE_DOS_ETAPAS[count(EjecutorAccionesIaHelper::TIPOS_DE_DOS_ETAPAS) - 1], 'Se suma al final: lo que ya estaba no se mueve.');

        $this->assertTrue(HerramientasDeMeta::escribe('proponer_publicacion_de_video'));
        $this->assertFalse(HerramientasDeMeta::escribe('consultar_videos_para_anuncios'));

        $this->escena();
        $this->fake_meta($this->stubs_del_reel());
        $this->dueno->agente_confianza = 'directo';
        $this->dueno->save();

        $propuesta = $this->proponer_video([]);

        $this->assertFalse($propuesta['rechazada'], $propuesta['texto']);
        $this->assertNotNull($propuesta['tarjeta'], 'Tiene que dejar la tarjeta publicacion_video_meta.');
        $this->assertSame(AiMessageAction::ESTADO_PROPUESTA, $propuesta['tarjeta']->estado, 'Ni en modo directo se confirma sola.');
        $this->assertSame([], $this->escrituras_a_graph(), 'Proponer no escribe en Meta.');
        $this->assertSame([], $this->pedidos_al_admin(), 'Proponer tampoco llama al admin.');

        $desatendido = $this->herramienta('proponer_publicacion_de_video', ['video_uuid' => self::UUID, 'destinos' => ['facebook'], 'texto' => self::TEXTO], $this->turno_del_agente(null, true));
        $this->assertTrue($desatendido['is_error'], 'Un turno programado no publica.');
        $this->assertStringContainsString('En un turno programado', $desatendido['texto']);
    }

    /**
     * La lectura: los videos del dueño con su estado; refresca los que esperan; sirve desatendida; no se ofrece a un empleado ni sin anuncios.
     *
     * @group meta
     * @test
     */
    public function consultar_videos_para_anuncios_lee_y_refresca()
    {
        $otro = User::create(['name' => 'Otro', 'email' => 'otro-ca7-' . uniqid() . '@test.local', 'password' => Hash::make('secret')]);

        $this->escena();
        $this->video(['uuid' => '22222222-2222-4222-8222-222222222222', 'estado' => 'en_cola', 'etapa' => 'remarketing', 'editado_bytes' => null, 'editado_duracion_segundos' => null, 'created_at' => '2026-12-17 11:30:00']);
        $this->video(['uuid' => '33333333-3333-4333-8333-333333333333', 'owner_id' => $otro->id]);

        $this->fake_meta([
            'api-admin.comerciocity.com/api/inbound/meta-videos/22222222-2222-4222-8222-222222222222' => Http::response([
                'uuid' => '22222222-2222-4222-8222-222222222222', 'estado' => 'editado', 'partes_recibidas' => [0, 1, 2],
                'editado' => ['bytes' => 8000000, 'duracion_segundos' => 31], 'nota' => null,
            ], 200),
        ]);

        $turno = $this->turno_del_agente(null, true);
        $this->assertContains('consultar_videos_para_anuncios', $this->nombres_de_herramientas($turno), 'Una lectura se ofrece también desatendida.');

        $resultado = $this->herramienta('consultar_videos_para_anuncios', [], $turno);

        $this->assertFalse($resultado['rechazada'], $resultado['texto']);

        $por_uuid = [];
        foreach ($resultado['datos']['videos'] as $video) {
            $por_uuid[$video['uuid']] = $video;
        }

        $this->assertEqualsCanonicalizing([self::UUID, '22222222-2222-4222-8222-222222222222'], array_keys($por_uuid), 'Sólo los del dueño.');
        $this->assertSame('editado', $por_uuid['22222222-2222-4222-8222-222222222222']['estado'], 'El que esperaba se refrescó contra el admin.');
        $this->assertEquals(31, $por_uuid['22222222-2222-4222-8222-222222222222']['editado_duracion_segundos']);
        $this->assertSame('crudo-frio.mp4', $por_uuid[self::UUID]['nombre_archivo']);
        $this->assertSame([], $this->escrituras_a_graph());

        // Sin el interruptor no se ofrece; un empleado tampoco la ve.
        config(['services.meta.anuncios_disponibles' => false]);
        $this->assertNotContains('consultar_videos_para_anuncios', $this->nombres_de_herramientas($this->turno_del_agente()));
        config(['services.meta.anuncios_disponibles' => true]);
        $empleado = $this->actuar_como_empleado();
        $del_empleado = $this->nombres_de_herramientas($this->turno_del_agente($empleado));
        foreach (['consultar_videos_para_anuncios', 'proponer_publicacion_de_video'] as $nombre) {
            $this->assertNotContains($nombre, $del_empleado);
        }
    }

    /**
     * 🔴 CA8. Lo inválido se rechaza al proponer, por una regla de negocio, sin tarjeta y sin tocar a Meta ni al admin.
     *
     * @group meta
     * @test
     */
    public function lo_invalido_se_rechaza_al_proponer()
    {
        $otro = User::create(['name' => 'Otro', 'email' => 'otro-ca8-' . uniqid() . '@test.local', 'password' => Hash::make('secret')]);

        $this->escena();
        $this->video(['uuid' => '44444444-4444-4444-8444-444444444444', 'estado' => 'en_cola']);
        $this->video(['uuid' => '55555555-5555-4555-8555-555555555555', 'estado' => 'rechazado']);
        $this->video(['uuid' => '66666666-6666-4666-8666-666666666666', 'owner_id' => $otro->id]);
        $this->fake_meta($this->stubs_del_reel());

        $casos = [
            'un video que no existe'              => ['video_uuid' => '99999999-9999-4999-8999-999999999999'],
            'un video de otro negocio'            => ['video_uuid' => '66666666-6666-4666-8666-666666666666'],
            'un video todavía en cola'            => ['video_uuid' => '44444444-4444-4444-8444-444444444444'],
            'un video rechazado'                  => ['video_uuid' => '55555555-5555-4555-8555-555555555555'],
            'un uuid que no es uuid'              => ['video_uuid' => 'cualquier-cosa'],
            'sin destinos'                        => ['destinos' => []],
            'un destino que no existe'            => ['destinos' => ['tiktok']],
            'sin texto'                           => ['texto' => '  '],
            'un texto de más de 2200 caracteres'  => ['texto' => str_repeat('a', 2201)],
            'una fecha pasada'                    => ['programar_para' => '2026-12-01 10:00'],
            'una fecha a menos de 10 minutos'     => ['programar_para' => '2026-12-17 12:05'],
            'una fecha a más de 90 días'          => ['programar_para' => '2027-04-01 10:00'],
        ];

        foreach ($casos as $motivo => $cambios) {

            $resultado = $this->proponer_video($cambios);

            $this->assertRechazada($resultado, 'Tiene que rechazar ' . $motivo);
            $this->assertNull($resultado['tarjeta'], 'Sin tarjeta con ' . $motivo);
        }

        $this->assertSame([], $this->pedidos_a_graph());
        $this->assertSame([], $this->pedidos_al_admin());
        $this->assertSame([], $this->publicaciones());
    }

    /**
     * 🔴 CA8. Confirmar sin fecha: pide la URL firmada al admin y publica el reel en Facebook (token de Página) y en Instagram (contenedor
     * REELS, espera, publicación); la fila queda `reel` con el uuid; sólo se escribe por la lista blanca.
     *
     * @group meta
     * @test
     */
    public function confirmar_publica_el_reel_en_facebook_e_instagram()
    {
        $this->escena();
        $this->fake_meta($this->stubs_del_reel());

        $propuesta = $this->proponer_video([]);

        $this->assertNotNull($propuesta['tarjeta'], $propuesta['texto']);

        $this->confirmar_tarjeta($propuesta['tarjeta'], $propuesta['turno'])->assertStatus(200);

        // La URL firmada se pide al admin con la clave saliente, recién al confirmar.
        $enlaces = array_values(array_filter($this->pedidos_al_admin(), function ($pedido) {
            return strtoupper($pedido->method()) === 'POST' && substr($pedido->url(), -7) === '/enlace';
        }));
        $this->assertCount(1, $enlaces);
        $this->assertSame([self::CLAVE_SALIENTE], $enlaces[0]->header('X-Admin-Api-Key'));

        // Facebook: video por URL, con el token de Página.
        $facebook = $this->pedido_a('POST', '101/videos');
        $this->assertNotNull($facebook, 'Facebook va por 101/videos.');
        $this->assertSame(self::TOKEN_DE_PAGINA, $this->bearer_de($facebook));
        $this->assertEqualsCanonicalizing(['file_url', 'description'], array_keys($facebook->data()), 'Sólo file_url y description.');
        $this->assertSame(self::URL_FIRMADA, $facebook->data()['file_url']);
        $this->assertSame(self::TEXTO, $facebook->data()['description']);

        // Instagram: contenedor REELS, espera y publicación.
        $contenedor = $this->pedido_a('POST', '201/media');
        $this->assertNotNull($contenedor);
        $this->assertSame('REELS', $contenedor->data()['media_type']);
        $this->assertSame(self::URL_FIRMADA, $contenedor->data()['video_url']);
        $this->assertSame(self::TEXTO, $contenedor->data()['caption']);
        $this->assertSame(self::TOKEN, $this->bearer_de($contenedor));

        $estado = $this->pedido_a('GET', 'c1');
        $this->assertNotNull($estado, 'Espera a que el contenedor termine antes de publicar.');
        $this->assertSame('status_code', $this->query_de($estado)['fields']);

        $this->assertSame('c1', $this->pedido_a('POST', '201/media_publish')->data()['creation_id']);

        foreach ($this->escrituras_a_graph() as $escritura) {
            $ruta = str_replace(self::GRAPH . '/', '', explode('?', $escritura->url())[0]);
            $this->assertContains($ruta, ['101/videos', '201/media', '201/media_publish'], 'Escritura fuera de la lista blanca: ' . $ruta);
        }

        $filas = $this->publicaciones();
        $this->assertCount(1, $filas);
        $this->assertSame('publicada', $filas[0]->estado);
        $this->assertSame('reel', $filas[0]->tipo_contenido);
        $this->assertSame(self::UUID, $filas[0]->meta_video_uuid);
        $this->assertSame('facebook,instagram', $filas[0]->destinos);
        $this->assertSame('v77', $filas[0]->facebook_post_id);
        $this->assertSame('r1', $filas[0]->instagram_media_id);
        $this->assertSame((int) $propuesta['tarjeta']->id, (int) $filas[0]->ai_message_action_id);

        // Confirmar de nuevo no publica dos veces.
        $this->confirmar_tarjeta($propuesta['tarjeta'], $propuesta['turno']);
        $this->assertCount(1, $this->publicaciones());
        $this->assertCount(3, $this->escrituras_a_graph(), 'Facebook, contenedor y publicación: una sola vez.');
    }

    /**
     * Con fecha: confirmar deja la fila `pendiente` SIN pedir la URL (vence en minutos) ni llamar a Meta; el comando por minuto la
     * pide y publica a su hora.
     *
     * @group meta
     * @test
     */
    public function programada_pide_la_url_recien_a_su_hora()
    {
        $this->escena();
        $this->fake_meta($this->stubs_del_reel());

        $propuesta = $this->proponer_video(['destinos' => ['facebook'], 'programar_para' => '2026-12-20 10:00']);

        $this->assertNotNull($propuesta['tarjeta'], $propuesta['texto']);
        $this->confirmar_tarjeta($propuesta['tarjeta'], $propuesta['turno'])->assertStatus(200);

        $filas = $this->publicaciones();
        $this->assertCount(1, $filas);
        $this->assertSame('pendiente', $filas[0]->estado);
        $this->assertSame('reel', $filas[0]->tipo_contenido);
        $this->assertSame(self::UUID, $filas[0]->meta_video_uuid);
        $this->assertSame('2026-12-20 10:00:00', $filas[0]->programada_para);
        $this->assertSame([], $this->pedidos_al_admin(), 'Todavía no se pide el enlace.');
        $this->assertSame([], $this->pedidos_a_graph());

        Carbon::setTestNow(Carbon::parse('2026-12-20 10:00:00'));
        $this->assertSame(0, Artisan::call('meta:publicar-programadas'));

        $this->assertNotEmpty($this->pedidos_al_admin(), 'A su hora pide el enlace fresco.');
        $this->assertSame(self::URL_FIRMADA, $this->pedido_a('POST', '101/videos')->data()['file_url']);
        $this->assertSame('publicada', $this->publicaciones()[0]->estado);
    }

    /**
     * Si el admin no da el enlace (editado vencido, 5xx) NO sale nada a Meta y la publicación no queda como publicada.
     *
     * @group meta
     * @test
     */
    public function sin_enlace_no_sale_nada_a_meta()
    {
        $this->escena();
        $this->fake_meta($this->stubs_del_reel([
            'api-admin.comerciocity.com/api/inbound/meta-videos/' . self::UUID . '/enlace' => Http::response(['code' => 'no_editado', 'error' => 'El video todavía no está editado.'], 409),
        ]));

        $propuesta = $this->proponer_video([]);
        $this->confirmar_tarjeta($propuesta['tarjeta'], $propuesta['turno']);

        $this->assertSame([], $this->escrituras_a_graph(), 'Sin enlace no hay posteo.');

        $filas = $this->publicaciones();
        $this->assertCount(1, $filas);
        $this->assertNotSame('publicada', $filas[0]->estado);
        $this->assertNotEmpty($filas[0]->error);
    }

    /**
     * Un contenedor de reel que sigue procesándose al agotar la espera no es un fallo: la fila vuelve a `pendiente` unos minutos
     * después, sin llamar a `media_publish`.
     *
     * @group meta
     * @test
     */
    public function un_reel_que_sigue_procesando_se_reintenta_mas_tarde()
    {
        $this->escena();
        $this->fake_meta($this->stubs_del_reel([
            $this->patron_graph('c1?*') => Http::response(['id' => 'c1', 'status_code' => 'IN_PROGRESS'], 200),
        ]));

        $propuesta = $this->proponer_video(['destinos' => ['instagram']]);
        $this->confirmar_tarjeta($propuesta['tarjeta'], $propuesta['turno']);

        $this->assertNull($this->pedido_a('POST', '201/media_publish'), 'No publica un contenedor sin terminar.');

        $filas = $this->publicaciones();
        $this->assertCount(1, $filas);
        $this->assertSame('pendiente', $filas[0]->estado);
        $this->assertSame(1, (int) $filas[0]->intentos);
        $this->assertTrue(Carbon::parse($filas[0]->programada_para)->gt(Carbon::now()), 'Vuelve a intentarse más tarde.');
    }

    /**
     * 🔴 Lista blanca: `POST {id}/videos` pasa sólo con `file_url` https y `description`; cualquier otra clave, ruta o forma se corta
     * antes de salir; con el interruptor apagado no sale nada.
     *
     * @group meta
     * @test
     */
    public function la_lista_blanca_de_videos_es_estricta()
    {
        $this->escena();
        $this->fake_meta($this->stubs_del_reel());

        $cliente = new MetaGraphClient(self::TOKEN_DE_PAGINA);

        $cliente->post('101/videos', ['file_url' => self::URL_FIRMADA, 'description' => 'Hola']);
        $this->assertNotNull($this->pedido_a('POST', '101/videos'), 'La forma exacta pasa.');

        $cortadas = [
            'otra clave'                 => ['101/videos', ['file_url' => self::URL_FIRMADA, 'description' => 'x', 'published' => 'true']],
            'sin file_url'               => ['101/videos', ['description' => 'x']],
            'file_url sin https'         => ['101/videos', ['file_url' => 'http://cdn.ejemplo.test/v.mp4', 'description' => 'x']],
            'file_url que no es una URL' => ['101/videos', ['file_url' => 'no-es-url', 'description' => 'x']],
            'ruta con más segmentos'     => ['101/videos/77', ['file_url' => self::URL_FIRMADA, 'description' => 'x']],
            'ruta con prefijo'           => ['x101/videos', ['file_url' => self::URL_FIRMADA, 'description' => 'x']],
            'ruta con comodín'           => ['101/videos*', ['file_url' => self::URL_FIRMADA, 'description' => 'x']],
            'ruta de una cuenta'         => ['act_301/videos', ['file_url' => self::URL_FIRMADA, 'description' => 'x']],
            'ruta con id no numérico'    => ['me/videos', ['file_url' => self::URL_FIRMADA, 'description' => 'x']],
        ];

        $antes = count($this->escrituras_a_graph());

        foreach ($cortadas as $motivo => $caso) {

            try {

                $cliente->post($caso[0], $caso[1]);

                $this->fail('Tenía que cortarse (' . $motivo . ').');

            } catch (MetaOperacionNoPermitidaException $e) {

                $this->assertTrue(true);
            }
        }

        $this->assertCount($antes, $this->escrituras_a_graph(), 'Lo cortado no sale a Graph.');

        // Con el interruptor de anuncios apagado, ni la forma exacta sale.
        config(['services.meta.anuncios_disponibles' => false]);
        $this->expectException(MetaOperacionNoPermitidaException::class);
        $cliente->post('101/videos', ['file_url' => self::URL_FIRMADA, 'description' => 'Hola']);
    }

    /**
     * CA7. `subir_video_a_meta` con `video_uuid`: usa la URL firmada de V5 como `file_url`, espera a `ready` y guarda el id de
     * Meta en `meta_ad_video_id`. Un video que no está editado o es de otro se rechaza sin tocar a Meta.
     *
     * @group meta
     * @test
     */
    public function subir_a_la_cuenta_publicitaria_con_el_video_editado()
    {
        $this->escena();
        $this->video(['uuid' => '44444444-4444-4444-8444-444444444444', 'estado' => 'en_cola']);

        $this->fake_meta($this->stubs_del_reel([
            $this->patron_graph('act_301/advideos') => Http::response(['id' => '5601'], 200),
            $this->patron_graph('5601?*')           => Http::response(['id' => '5601', 'status' => ['video_status' => 'ready']], 200),
        ]));

        $resultado = $this->herramienta('subir_video_a_meta', ['video_uuid' => self::UUID, 'nombre' => 'Reel frío']);

        $this->assertFalse($resultado['rechazada'], $resultado['texto']);
        $this->assertSame('5601', (string) $resultado['datos']['video_id']);

        $subidas = $this->cuerpos_de('POST', 'act_301/advideos');
        $this->assertCount(1, $subidas);
        $this->assertEqualsCanonicalizing(['file_url', 'name'], array_keys($subidas[0]));
        $this->assertSame(self::URL_FIRMADA, $subidas[0]['file_url']);
        $this->assertSame('5601', DB::table('meta_videos')->where('uuid', self::UUID)->value('meta_ad_video_id'));

        // Uno que no está editado, o que no existe: se rechaza por regla de negocio y no sale otra subida.
        foreach (['44444444-4444-4444-8444-444444444444', '99999999-9999-4999-8999-999999999999'] as $uuid) {

            $rechazada = $this->herramienta('subir_video_a_meta', ['video_uuid' => $uuid, 'nombre' => 'Otro']);

            $this->assertRechazada($rechazada, 'Un video no editado o inexistente no se sube.');
        }

        $this->assertCount(1, $this->cuerpos_de('POST', 'act_301/advideos'));

        // El camino viejo (video_url) sigue funcionando igual.
        $viejo = $this->herramienta('subir_video_a_meta', ['video_url' => 'https://cdn.ejemplo.test/v.mp4', 'nombre' => 'Viejo']);
        $this->assertFalse($viejo['rechazada'], $viejo['texto']);
    }
}
