<?php

namespace Tests\Feature\Meta;

use App\Services\Meta\MetaAnunciosService;
use Illuminate\Support\Facades\Http;

/**
 * Misión meta-campanas-agente (14/12/2026), ETAPA E1 — CA16 del plan (D10) con las enmiendas 7 y 11: subir un video a
 * la cuenta publicitaria y armar creativos y anuncios, siempre en pausa.
 *
 * Contrato que fija:
 *   - `subir_video_a_meta {video_url, nombre}` (sólo `https://`) → `POST act_301/advideos` con EXACTAMENTE `file_url` y
 *     `name`, y espera `GET <video>?fields=status` hasta `status.video_status`:
 *       `ready` → listo (devuelve `video_id`);  `processing` / `uploading` / `upload_complete` → sigue esperando;
 *       `error` / `upload_failed` / `expired` → fallo con error claro.
 *     La espera es configurable (`services.meta.video_espera_segundos`, pausa entre lecturas, y
 *     `services.meta.video_lecturas_maximas`, tope de lecturas; los tests las dejan en 0 s y 5 lecturas) y si se
 *     agota el tope devuelve un error que dice que sigue procesándose. Un `Http::fake` instantáneo esconde el paso
 *     asíncrono: los tests dan estados intermedios.
 *   - `crear_anuncio_en_meta {conjunto_id, nombre, texto, titulo?, video_id? | imagen_url? | publicacion_id?}` sobre un
 *     conjunto del registro: `POST act_301/adcreatives` (sin `status`) y después `POST act_301/ads` con
 *     `{name, adset_id, creative: {creative_id}, status: PAUSED}`; los dos quedan en el registro.
 *       · con `video_id`: `object_story_spec {page_id, instagram_user_id, video_data {video_id, image_url (miniatura:
 *         `imagen_url` o, si no viene, el `picture` de `GET <video>?fields=picture`), message, title,
 *         call_to_action = MetaAnunciosService::CTA_WHATSAPP_VIDEO}}` (la forma con `value.link` no está documentada
 *         para video: vive en esa constante);
 *       · con `imagen_url`: `object_story_spec {page_id, instagram_user_id, link_data {message, name, picture, link:
 *         "https://api.whatsapp.com/send", call_to_action {type: WHATSAPP_MESSAGE, value {app_destination: WHATSAPP}}}}`;
 *       · con `publicacion_id`: `object_story_id` (sin `object_story_spec`).
 *
 * 🔴 Todo con `fake_meta()`: ningún test sale a Meta.
 *
 * @group meta
 */
class Videos_y_creativos_Test extends MetaTestCase
{
    /** URL pública del video de la escena. */
    const VIDEO_URL = 'https://cdn.ejemplo.test/v.mp4';

    /** Miniatura que pasa el dueño. */
    const MINIATURA = 'https://cdn.ejemplo.test/mini.jpg';

    /**
     * Una respuesta de `GET <video>?fields=status`.
     *
     * @param  string  $estado  Valor de `status.video_status`.
     * @return array
     */
    protected function estado_de_video($estado)
    {
        return ['id' => self::VIDEO_ID, 'status' => ['video_status' => $estado]];
    }

    /**
     * Sube el video con la lectura de estado que se pase y devuelve el resultado.
     *
     * @param  array  $estados  Los `video_status` que va contestando Meta, en orden (el último se repite).
     * @return array
     */
    protected function subir_video_con_estados(array $estados)
    {
        $this->conector_con_anuncios();

        $secuencia = Http::sequence();
        foreach ($estados as $estado) {
            $secuencia->push($this->estado_de_video($estado), 200);
        }
        $secuencia->whenEmpty(Http::response($this->estado_de_video(end($estados)), 200));

        $this->fake_meta($this->stubs_de_anuncios([$this->patron_graph(self::VIDEO_ID . '?*') => $secuencia]));

        return $this->herramienta('subir_video_a_meta', ['video_url' => self::VIDEO_URL, 'nombre' => 'Video herramientas']);
    }

    /**
     * Cuántas lecturas de estado del video salieron.
     *
     * @return int
     */
    protected function lecturas_del_video()
    {
        $cuenta = 0;

        foreach ($this->pedidos_a_graph() as $pedido) {
            if ($this->es_pedido($pedido, 'GET', self::VIDEO_ID)) {
                $cuenta++;
            }
        }

        return $cuenta;
    }

    /**
     * 🔴 CA16. La subida manda sólo `file_url` y `name`, espera mientras el video está `processing` y recién cuando
     * está `ready` devuelve el id (un fake instantáneo escondería este paso: acá hay dos estados intermedios).
     *
     * @group meta
     * @test
     */
    public function espera_ready()
    {
        $resultado = $this->subir_video_con_estados(['processing', 'uploading', 'ready']);

        $this->assertFalse($resultado['rechazada'], $resultado['texto']);

        $subidas = $this->cuerpos_de('POST', 'act_301/advideos');
        $this->assertCount(1, $subidas);
        $this->assertEqualsCanonicalizing(['file_url', 'name'], array_keys($subidas[0]), 'Sólo file_url y name.');
        $this->assertSame(self::VIDEO_URL, $subidas[0]['file_url']);
        $this->assertSame('Video herramientas', $subidas[0]['name']);
        $this->assertSame(self::TOKEN, $this->bearer_de($this->pedido_a('POST', 'act_301/advideos')));

        $this->assertSame(3, $this->lecturas_del_video(), 'Leyó el estado tres veces: processing, uploading y ready.');
        $this->assertStringContainsString('status', $this->query_de($this->pedido_a('GET', self::VIDEO_ID))['fields']);

        $this->assertSame(self::VIDEO_ID, (string) $resultado['datos']['video_id']);
        $this->assertSame('video', $this->objeto_del_registro(self::VIDEO_ID)->nivel);
    }

    /**
     * 🔴 CA16. `upload_complete` también es un estado intermedio (no se da por listo ni por fallido).
     *
     * @group meta
     * @test
     */
    public function upload_complete_sigue_esperando()
    {
        $resultado = $this->subir_video_con_estados(['upload_complete', 'processing', 'ready']);

        $this->assertFalse($resultado['rechazada'], $resultado['texto']);
        $this->assertSame(3, $this->lecturas_del_video());
    }

    /**
     * 🔴 CA16 + enmienda 11. Un video en `error` devuelve un error claro, deja de leer y no crea ningún creativo.
     *
     * @group meta
     * @test
     */
    public function error_de_video()
    {
        $resultado = $this->subir_video_con_estados(['processing', 'error']);

        $this->assertRechazada($resultado, 'Un video con error no sirve');
        $this->assertStringContainsString('video', mb_strtolower($resultado['texto']));
        $this->assertSame(2, $this->lecturas_del_video(), 'Al ver el error deja de leer.');
        $this->assertSame([], $this->cuerpos_de('POST', 'act_301/adcreatives'), 'Sin video no hay creativo.');
        $this->assertSame([], $this->cuerpos_de('POST', 'act_301/ads'));
    }

    /**
     * 🔴 Enmienda 11. `upload_failed` es un fallo.
     *
     * @group meta
     * @test
     */
    public function video_upload_failed()
    {
        $resultado = $this->subir_video_con_estados(['upload_failed']);

        $this->assertRechazada($resultado, 'upload_failed es un fallo');
        $this->assertSame([], $this->cuerpos_de('POST', 'act_301/adcreatives'));
    }

    /**
     * 🔴 Enmienda 11. `expired` es un fallo.
     *
     * @group meta
     * @test
     */
    public function video_expired()
    {
        $resultado = $this->subir_video_con_estados(['expired']);

        $this->assertRechazada($resultado, 'expired es un fallo');
        $this->assertSame([], $this->cuerpos_de('POST', 'act_301/adcreatives'));
    }

    /**
     * 🔴 CA16. Si el video nunca termina de procesarse, la espera tiene tope (5 lecturas en el test): devuelve un
     * error que dice que sigue procesándose y no se queda colgado.
     *
     * @group meta
     * @test
     */
    public function video_que_no_termina_de_procesarse()
    {
        $resultado = $this->subir_video_con_estados(['processing']);

        $this->assertRechazada($resultado, 'Un video que no termina no es un video listo');
        $this->assertStringContainsString('proces', mb_strtolower($resultado['texto']), 'Dice que sigue procesándose.');
        $this->assertSame(5, $this->lecturas_del_video(), 'Respeta services.meta.video_lecturas_maximas.');
        $this->assertCount(1, $this->cuerpos_de('POST', 'act_301/advideos'), 'No re-sube el video.');
    }

    /**
     * 🔴 D2. Una URL sin `https://` se rechaza antes de salir (Meta la descarga: tiene que ser pública y segura).
     *
     * @group meta
     * @test
     */
    public function video_con_url_sin_https()
    {
        $this->conector_con_anuncios();
        $this->fake_meta($this->stubs_de_anuncios());

        $resultado = $this->herramienta('subir_video_a_meta', ['video_url' => 'http://cdn.ejemplo.test/v.mp4', 'nombre' => 'Video']);

        $this->assertRechazada($resultado, 'Un video por http:// se rechaza');
        $this->assertSame([], $this->escrituras_a_graph());
    }

    /**
     * Deja la escena de anuncios: el conjunto 1 Frío registrado y los stubs del video (estado listo y miniatura).
     *
     * @return void
     */
    protected function escena_de_anuncio()
    {
        $this->conector_con_anuncios();
        $this->objeto_publicitario('adset', self::CONJUNTO_FRIO_ID, [
            'nombre' => self::COMERCIO . ' | Embudo | 1 Frío', 'etapa' => 'frio', 'padre_meta_id' => self::CAMPANA_ID, 'presupuesto_diario' => 800000,
        ]);
        $this->fake_meta($this->stubs_de_anuncios([
            $this->patron_graph(self::VIDEO_ID . '?*') => Http::response([
                'id' => self::VIDEO_ID, 'status' => ['video_status' => 'ready'], 'picture' => 'https://miniatura.ejemplo.test/p.jpg',
            ], 200),
        ]));
    }

    /**
     * El cuerpo (decodificado) de `object_story_spec` del único creativo que se creó.
     *
     * @return array
     */
    protected function historia_del_creativo()
    {
        $creativos = $this->cuerpos_de('POST', 'act_301/adcreatives');

        $this->assertCount(1, $creativos, 'Tiene que crear un creativo.');
        $this->assertArrayNotHasKey('status', $creativos[0], 'Un creativo no lleva status.');

        return $this->decodificado($creativos[0]['object_story_spec']);
    }

    /**
     * Afirma el anuncio que quedó creado: en pausa, atado al conjunto y al creativo, y registrado.
     *
     * @param  string  $nombre  Nombre del anuncio.
     * @return void
     */
    protected function assertAnuncioEnPausa($nombre)
    {
        $anuncios = $this->cuerpos_de('POST', 'act_301/ads');

        $this->assertCount(1, $anuncios);
        $this->assertSame($nombre, $anuncios[0]['name']);
        $this->assertSame(self::CONJUNTO_FRIO_ID, (string) $anuncios[0]['adset_id']);
        $this->assertSame(['creative_id' => self::CREATIVO_ID], $this->decodificado($anuncios[0]['creative']));
        $this->assertSame('PAUSED', $anuncios[0]['status']);

        $creativo = $this->objeto_del_registro(self::CREATIVO_ID);
        $this->assertNotNull($creativo, 'El creativo queda registrado.');
        $this->assertSame('creative', $creativo->nivel);

        $anuncio = $this->objeto_del_registro('5301');
        $this->assertNotNull($anuncio, 'El anuncio queda registrado.');
        $this->assertSame('ad', $anuncio->nivel);
        $this->assertSame(self::CONJUNTO_FRIO_ID, (string) $anuncio->padre_meta_id);
        $this->assertSame('PAUSED', $anuncio->estado_meta);
    }

    /**
     * 🔴 CA16 + enmienda 7. Anuncio con video: creativo con `video_data` (miniatura, mensaje, título y el CTA de
     * WhatsApp de la constante) y anuncio en pausa.
     *
     * @group meta
     * @test
     */
    public function crear_anuncio_con_video()
    {
        $this->assertSame(
            ['type' => 'WHATSAPP_MESSAGE', 'value' => ['app_destination' => 'WHATSAPP', 'link' => 'https://api.whatsapp.com/send']],
            MetaAnunciosService::CTA_WHATSAPP_VIDEO,
            'La forma del CTA para video vive en MetaAnunciosService::CTA_WHATSAPP_VIDEO (enmienda 7).'
        );

        $this->escena_de_anuncio();

        $resultado = $this->herramienta('crear_anuncio_en_meta', [
            'conjunto_id' => self::CONJUNTO_FRIO_ID, 'nombre' => 'Video herramientas', 'texto' => 'Todo para tu obra',
            'titulo' => 'Herramientas', 'video_id' => self::VIDEO_ID, 'imagen_url' => self::MINIATURA,
        ]);

        $this->assertFalse($resultado['rechazada'], $resultado['texto']);

        $historia = $this->historia_del_creativo();
        $this->assertSame('101', (string) $historia['page_id']);
        $this->assertSame('201', (string) $historia['instagram_user_id']);
        $this->assertArrayNotHasKey('link_data', $historia);

        $video = $historia['video_data'];
        $this->assertSame(self::VIDEO_ID, (string) $video['video_id']);
        $this->assertSame(self::MINIATURA, $video['image_url'], 'La miniatura va siempre en video_data.');
        $this->assertSame('Todo para tu obra', $video['message']);
        $this->assertSame('Herramientas', $video['title']);
        $this->assertEquals(MetaAnunciosService::CTA_WHATSAPP_VIDEO, $video['call_to_action']);

        $this->assertAnuncioEnPausa('Video herramientas');
        $this->assertSame(self::TOKEN, $this->bearer_de($this->pedido_a('POST', 'act_301/adcreatives')));
    }

    /**
     * 🔴 Enmienda 7. Sin `imagen_url`, la miniatura sale del `picture` del video (`GET <video>?fields=picture`).
     *
     * @group meta
     * @test
     */
    public function miniatura_del_video_si_no_viene()
    {
        $this->escena_de_anuncio();

        $resultado = $this->herramienta('crear_anuncio_en_meta', [
            'conjunto_id' => self::CONJUNTO_FRIO_ID, 'nombre' => 'Video sin miniatura', 'texto' => 'Todo para tu obra', 'video_id' => self::VIDEO_ID,
        ]);

        $this->assertFalse($resultado['rechazada'], $resultado['texto']);
        $this->assertSame('https://miniatura.ejemplo.test/p.jpg', $this->historia_del_creativo()['video_data']['image_url']);
        $this->assertStringContainsString('picture', $this->query_de($this->pedido_a('GET', self::VIDEO_ID))['fields']);
        $this->assertAnuncioEnPausa('Video sin miniatura');
    }

    /**
     * 🔴 Enmienda 7. Anuncio con imagen: `link_data` con el enlace de WhatsApp y el CTA SIN `link` adentro de `value`.
     *
     * @group meta
     * @test
     */
    public function crear_anuncio_con_imagen()
    {
        $this->escena_de_anuncio();

        $resultado = $this->herramienta('crear_anuncio_en_meta', [
            'conjunto_id' => self::CONJUNTO_FRIO_ID, 'nombre' => 'Imagen herramientas', 'texto' => 'Todo para tu obra',
            'titulo' => 'Herramientas', 'imagen_url' => self::MINIATURA,
        ]);

        $this->assertFalse($resultado['rechazada'], $resultado['texto']);

        $historia = $this->historia_del_creativo();
        $this->assertSame('101', (string) $historia['page_id']);
        $this->assertSame('201', (string) $historia['instagram_user_id']);
        $this->assertArrayNotHasKey('video_data', $historia);

        $enlace = $historia['link_data'];
        $this->assertSame('Todo para tu obra', $enlace['message']);
        $this->assertSame('Herramientas', $enlace['name']);
        $this->assertSame(self::MINIATURA, $enlace['picture']);
        $this->assertSame('https://api.whatsapp.com/send', $enlace['link'], 'Con link_data el enlace va al lado del CTA.');
        $this->assertEquals(
            ['type' => 'WHATSAPP_MESSAGE', 'value' => ['app_destination' => 'WHATSAPP']],
            $enlace['call_to_action'],
            'Dentro de value va sólo app_destination.'
        );

        $this->assertAnuncioEnPausa('Imagen herramientas');
    }

    /**
     * 🔴 D10. Anuncio desde un posteo existente: `object_story_id`, sin `object_story_spec`.
     *
     * @group meta
     * @test
     */
    public function crear_anuncio_desde_un_posteo()
    {
        $this->escena_de_anuncio();

        $resultado = $this->herramienta('crear_anuncio_en_meta', [
            'conjunto_id' => self::CONJUNTO_FRIO_ID, 'nombre' => 'Posteo', 'texto' => 'Ya publicado', 'publicacion_id' => '101_555',
        ]);

        $this->assertFalse($resultado['rechazada'], $resultado['texto']);

        $creativos = $this->cuerpos_de('POST', 'act_301/adcreatives');
        $this->assertCount(1, $creativos);
        $this->assertSame('101_555', $creativos[0]['object_story_id']);
        $this->assertArrayNotHasKey('object_story_spec', $creativos[0]);
        $this->assertArrayNotHasKey('status', $creativos[0]);

        $this->assertAnuncioEnPausa('Posteo');
    }

    /**
     * 🔴 D10. Sin video, imagen ni posteo no hay con qué armar el anuncio: se rechaza sin pedidos de escritura.
     *
     * @group meta
     * @test
     */
    public function anuncio_sin_material()
    {
        $this->escena_de_anuncio();

        $resultado = $this->herramienta('crear_anuncio_en_meta', [
            'conjunto_id' => self::CONJUNTO_FRIO_ID, 'nombre' => 'Vacío', 'texto' => 'Sin nada',
        ]);

        $this->assertRechazada($resultado, 'Un anuncio sin video, imagen ni posteo');
        $this->assertSame([], $this->escrituras_a_graph());
    }

    /**
     * 🔴 CA19. No se crean anuncios en un conjunto que no armó el asistente (no está en el registro del dueño).
     *
     * @group meta
     * @test
     */
    public function anuncio_en_conjunto_ajeno()
    {
        $this->escena_de_anuncio();

        $resultado = $this->herramienta('crear_anuncio_en_meta', [
            'conjunto_id' => '999000', 'nombre' => 'En ajeno', 'texto' => 'Hola', 'imagen_url' => self::MINIATURA,
        ]);

        $this->assertRechazada($resultado, 'Un conjunto que no armó el asistente');
        $this->assertSame([], $this->escrituras_a_graph());
    }
}
