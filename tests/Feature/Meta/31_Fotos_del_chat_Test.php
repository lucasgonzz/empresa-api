<?php

namespace Tests\Feature\Meta;

use App\Http\Controllers\Helpers\ApiUrlHelper;
use App\Models\AiConversation;
use App\Models\AiMessage;
use App\Models\AiMessageAction;
use App\Models\AiMessageImagen;
use App\Services\AsistenteIa\HerramientasDeMeta;
use Carbon\Carbon;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Intervention\Image\ImageManager;

/**
 * Misión meta-fotos-del-chat (15/12/2026) — publicar en Instagram/Facebook, y usar en un anuncio, una foto que el dueño
 * mandó por el chat (o por WhatsApp). Un test por criterio de aceptación del PLAN §6 (CA1 a CA10; el CA11, «los tests
 * existentes de `tests/Feature/Meta` siguen verdes», lo prueba la suite entera).
 *
 * Contrato que fija:
 *   - `proponer_publicacion_en_redes` y `crear_anuncio_en_meta` aceptan `con_foto` (bool, «la foto que mandé») e
 *     `imagen_id` (int, el de la línea «[imagen_id N]» del historial), además de `imagen_url`.
 *   - Al PROPONER no se hace pública ninguna foto: la tarjeta guarda `datos.imagen_id` y muestra la miniatura privada.
 *     Al CONFIRMAR se revalida la foto y se crea la copia pública: JPEG, lado mayor ≤ 1440 y proporción entre 4:5 y
 *     1.91:1 (completando con fondo blanco, sin recortar), en el disco `public` bajo `meta/<40 caracteres>.jpg`.
 *   - Un `imagen_id` inválido es un error claro: NUNCA se usa otra foto en silencio.
 *   - Una `imagen_url` propia (WebP del storage público) también sale como JPEG; la de otro host sale tal cual.
 *   - `meta:limpiar-fotos-publicas` (diario) borra sólo `meta/*.jpg` de más de 100 días.
 *
 * 🔴 Todo con `fake_meta()`, `Storage::fake()` y el reloj fijo de `MetaTestCase`: ningún test sale a Meta ni escribe en
 * el disco real.
 *
 * @group meta
 */
class Fotos_del_chat_Test extends MetaTestCase
{
    /** Origen público de la API en esta escena (https, VPS: sin `/public`). */
    const HOST_PUBLICO = 'https://api-prueba.comerciocity.test';

    /** Color de las fotos de prueba (rojo): lo que NO es rojo en la copia es relleno blanco. */
    const COLOR = '#cc3333';

    /** Texto de las publicaciones de prueba. */
    const TEXTO = 'Velas de soja recién hechas';

    /**
     * Deja la API con origen https, los discos falsos y el contenedor de Instagram sin espera.
     *
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();

        config([
            'app.APP_URL'                       => self::HOST_PUBLICO,
            'app.VPS'                           => true,
            'services.meta.contenedor_espera_ms' => 0,
            'services.meta.contenedor_intentos' => 5,
        ]);

        Storage::fake('local');
        Storage::fake('public');
    }

    /* ─────────────────────────────── escena ─────────────────────────────── */

    /**
     * Un binario de imagen liso del color de la escena.
     *
     * @param  int  $ancho
     * @param  int  $alto
     * @param  string  $formato  webp | png | jpg.
     * @return string
     */
    protected function binario($ancho, $alto, $formato = 'webp')
    {
        return (string) (new ImageManager())->canvas($ancho, $alto, self::COLOR)->encode($formato);
    }

    /**
     * Una foto del chat (fila + archivo en el disco privado) colgada de un mensaje nuevo de la conversación.
     *
     * @param  \App\Models\AiConversation  $conversacion
     * @param  string  $rol  user | assistant.
     * @param  int  $ancho
     * @param  int  $alto
     * @param  array  $columnas  Columnas de la fila a pisar (`gestionada_at`, `created_at`, `user_id`…).
     * @return \App\Models\AiMessageImagen
     */
    protected function foto_en(AiConversation $conversacion, $rol = 'user', $ancho = 600, $alto = 600, array $columnas = [])
    {
        $mensaje = AiMessage::create([
            'ai_conversation_id' => $conversacion->id,
            'rol'                => $rol,
            'contenido'          => 'Mirá esta foto',
            'estado'             => 'listo',
        ]);

        $user_id = isset($columnas['user_id']) ? $columnas['user_id'] : $this->dueno->id;
        $binario = $this->binario($ancho, $alto);
        $path = 'asistente_imagenes/' . $user_id . '/' . $mensaje->id . '/1.webp';

        Storage::disk('local')->put($path, $binario);

        return AiMessageImagen::create(array_merge([
            'ai_message_id' => $mensaje->id,
            'user_id'       => $this->dueno->id,
            'orden'         => 1,
            'path'          => $path,
            'mime'          => 'image/webp',
            'bytes'         => strlen($binario),
        ], $columnas));
    }

    /**
     * Un turno del agente (conversación del dueño) donde el dueño ya mandó una foto: primero la foto y después el
     * mensaje `assistant` que propone, como pasa en el chat real.
     *
     * @param  int  $ancho
     * @param  int  $alto
     * @return array  Un turno de `turno_del_agente()` más `foto` (AiMessageImagen).
     */
    protected function turno_con_foto($ancho = 600, $alto = 600)
    {
        $conversacion = AiConversation::create(['user_id' => $this->dueno->id, 'auth_user_id' => $this->dueno->id]);

        $foto = $this->foto_en($conversacion, 'user', $ancho, $alto);

        $assistant = AiMessage::create([
            'ai_conversation_id'   => $conversacion->id,
            'rol'                  => 'assistant',
            'estado'               => 'listo',
            'contenido'            => 'Listo.',
            'acciones_habilitadas' => true,
        ]);

        return ['conversacion' => $conversacion, 'assistant' => $assistant, 'foto' => $foto];
    }

    /**
     * Un turno nuevo (sin foto) en una conversación nueva del dueño.
     *
     * @return array
     */
    protected function turno_sin_foto()
    {
        return $this->turno_del_agente();
    }

    /**
     * Los archivos públicos de la carpeta `meta/` del disco falso.
     *
     * @return array<int,string>
     */
    protected function copias_publicas()
    {
        return Storage::disk('public')->allFiles('meta');
    }

    /**
     * El binario de la única copia pública que hay, o falla el test si no hay exactamente una.
     *
     * @return string
     */
    protected function binario_de_la_copia()
    {
        $archivos = $this->copias_publicas();

        $this->assertCount(1, $archivos, 'Tenía que haber exactamente una copia pública en meta/.');

        return Storage::disk('public')->get($archivos[0]);
    }

    /**
     * Las dimensiones [ancho, alto, mime] de un binario.
     *
     * @param  string  $binario
     * @return array
     */
    protected function dimensiones($binario)
    {
        $info = getimagesizefromstring($binario);

        $this->assertNotFalse($info, 'La copia no es una imagen legible.');

        return [(int) $info[0], (int) $info[1], (string) $info['mime']];
    }

    /**
     * El color [r, g, b] de un píxel.
     *
     * @param  string  $binario
     * @param  int  $x
     * @param  int  $y
     * @return array<int,int>
     */
    protected function color_en($binario, $x, $y)
    {
        $imagen = imagecreatefromstring($binario);
        $rgb = imagecolorat($imagen, $x, $y);

        return [($rgb >> 16) & 0xFF, ($rgb >> 8) & 0xFF, $rgb & 0xFF];
    }

    /**
     * Afirma que un color es el rojo de la escena (con la tolerancia de la compresión JPEG).
     *
     * @param  array  $color
     * @param  string  $donde
     * @return void
     */
    protected function assertRojo(array $color, $donde)
    {
        $this->assertGreaterThan(150, $color[0], $donde . ' tenía que ser rojo (contenido de la foto): ' . json_encode($color));
        $this->assertLessThan(110, $color[1], $donde . ' tenía que ser rojo (contenido de la foto): ' . json_encode($color));
    }

    /**
     * Afirma que un color es el blanco del relleno.
     *
     * @param  array  $color
     * @param  string  $donde
     * @return void
     */
    protected function assertBlanco(array $color, $donde)
    {
        $this->assertGreaterThan(240, min($color), $donde . ' tenía que ser el fondo blanco: ' . json_encode($color));
    }

    /**
     * Propone una publicación y la confirma; devuelve la propuesta (con su `tarjeta`) y la respuesta HTTP.
     *
     * @param  array  $input  Lo que manda el modelo.
     * @param  array|null  $turno
     * @return array  La propuesta con la clave `respuesta` (TestResponse del confirmar).
     */
    protected function proponer_y_confirmar(array $input, $turno)
    {
        $propuesta = $this->proponer_publicacion($input, $turno);

        $this->assertFalse($propuesta['rechazada'], 'La propuesta válida no se rechaza: ' . $propuesta['texto']);
        $this->assertNotNull($propuesta['tarjeta'], 'Tiene que dejar una tarjeta `publicacion_meta`.');

        $propuesta['respuesta'] = $this->confirmar_tarjeta($propuesta['tarjeta'], $propuesta['turno']);

        return $propuesta;
    }

    /**
     * Las URL `image_url` que salieron a `{ig}/media`, en orden.
     *
     * @return array<int,string>
     */
    protected function image_urls_a_instagram()
    {
        $urls = [];

        foreach ($this->pedidos_a_graph() as $pedido) {
            if ($this->es_pedido($pedido, 'POST', '201/media')) {
                $urls[] = (string) $pedido->data()['image_url'];
            }
        }

        return $urls;
    }

    /**
     * Afirma que una URL es la de una copia pública: https, de esta API, `meta/<40 caracteres>.jpg`, y que el archivo
     * existe en el disco público.
     *
     * @param  string  $url
     * @return string  El nombre del archivo dentro del disco (`meta/xxxx.jpg`).
     */
    protected function assertUrlDeCopia($url)
    {
        $this->assertSame(1, preg_match('#^' . preg_quote(self::HOST_PUBLICO, '#') . '/storage/(meta/[A-Za-z0-9]{40}\.jpg)$#', (string) $url, $m), 'La URL que sale a Meta tiene que ser una copia `meta/<40>.jpg` de esta API, y vino: ' . $url);

        $this->assertTrue(Storage::disk('public')->exists($m[1]), 'El archivo de la copia tiene que existir en el disco público.');

        return $m[1];
    }

    /* ─────────────────────────────── CA1 ─────────────────────────────── */

    /**
     * 🔴 CA1. Instagram con `con_foto`: la tarjeta queda armada con la foto del chat, pero NO se hace pública ninguna
     * foto y NO sale nada a Meta antes de confirmar.
     *
     * @group meta
     * @test
     */
    public function con_foto_deja_la_tarjeta_sin_publicar_nada()
    {
        $this->conector_meta_conectado();
        $this->fake_meta($this->stubs_de_publicacion());

        $turno = $this->turno_con_foto();

        $propuesta = $this->proponer_publicacion([
            'destinos'  => ['instagram'],
            'texto'     => self::TEXTO,
            'con_foto'  => true,
        ], $turno);

        $this->assertFalse($propuesta['rechazada'], 'Con la foto del chat, Instagram tiene imagen: ' . $propuesta['texto']);
        $this->assertNotNull($propuesta['tarjeta'], 'Tiene que dejar la tarjeta.');
        $this->assertSame(AiMessageAction::ESTADO_PROPUESTA, $propuesta['tarjeta']->estado);

        $datos = $propuesta['tarjeta']->datos;
        $this->assertSame((int) $turno['foto']->id, (int) $datos['imagen_id'], 'La tarjeta guarda el imagen_id de la foto elegida.');
        $this->assertEmpty($datos['imagen_url'], 'No hay URL pública hasta que el dueño confirme.');

        $presentacion = $propuesta['tarjeta']->presentacion;
        $this->assertStringContainsString('ai-mensajes/' . $turno['foto']->ai_message_id . '/imagen/1', (string) $presentacion['imagen_url'], 'La tarjeta muestra la miniatura privada del chat.');

        $this->assertSame([], $this->copias_publicas(), 'Proponer no hace pública ninguna foto.');
        $this->assertSame([], $this->pedidos_a_graph(), 'Hasta que el dueño confirma no sale NADA a Meta.');
        $this->assertNull(AiMessageImagen::find($turno['foto']->id)->gestionada_at, 'Proponer no sella la foto.');
    }

    /* ─────────────────────────────── CA2 ─────────────────────────────── */

    /**
     * 🔴 CA2. Al confirmar, la `image_url` que recibe Meta es https, apunta a `meta/….jpg` de esta API y el archivo es
     * un JPEG de verdad (aunque la foto del chat estuviera guardada en WebP).
     *
     * @group meta
     * @test
     */
    public function al_confirmar_meta_recibe_la_copia_jpeg()
    {
        $this->conector_meta_conectado();
        $this->fake_meta($this->stubs_de_publicacion());

        $turno = $this->turno_con_foto(800, 800);

        $propuesta = $this->proponer_y_confirmar(['destinos' => ['instagram'], 'texto' => self::TEXTO, 'con_foto' => true], $turno);
        $propuesta['respuesta']->assertStatus(200);

        $urls = $this->image_urls_a_instagram();
        $this->assertCount(1, $urls, 'Instagram arma un solo contenedor.');

        $nombre = $this->assertUrlDeCopia($urls[0]);

        $binario = Storage::disk('public')->get($nombre);
        $this->assertSame("\xFF\xD8\xFF", substr($binario, 0, 3), 'Los primeros bytes tienen que ser los de un JPEG.');

        list($ancho, $alto, $mime) = $this->dimensiones($binario);
        $this->assertSame('image/jpeg', $mime);
        $this->assertLessThanOrEqual(1440, max($ancho, $alto));

        $this->assertStringNotContainsString('Exif', substr($binario, 0, 64), 'La copia sale sin EXIF.');
    }

    /* ─────────────────────────────── CA3 ─────────────────────────────── */

    /**
     * 🔴 CA3. Una foto 9:16 y una panorámica quedan dentro de 4:5–1.91:1 SIN recortar (se completa con blanco), y una
     * grande se achica a 1440 de lado mayor sin tocar su proporción.
     *
     * @group meta
     * @test
     */
    public function la_proporcion_queda_dentro_de_lo_que_acepta_instagram_sin_recortar()
    {
        $this->conector_meta_conectado();
        $this->fake_meta($this->stubs_de_publicacion());

        // 9:16 (historia vertical): el producto ocupa todo el alto; los costados se completan con blanco.
        $vertical = $this->turno_con_foto(720, 1280);
        $this->proponer_y_confirmar(['destinos' => ['instagram'], 'texto' => self::TEXTO, 'con_foto' => true], $vertical)['respuesta']->assertStatus(200);

        $binario = $this->binario_de_la_copia();
        list($ancho, $alto) = $this->dimensiones($binario);
        $this->assertGreaterThanOrEqual(0.8, $ancho / $alto, '9:16 tiene que subir a 4:5 como mínimo: ' . $ancho . 'x' . $alto);
        $this->assertLessThanOrEqual(1.91, $ancho / $alto);
        $this->assertRojo($this->color_en($binario, (int) ($ancho / 2), 2), 'El borde superior (sin recorte)');
        $this->assertRojo($this->color_en($binario, (int) ($ancho / 2), $alto - 3), 'El borde inferior (sin recorte)');
        $this->assertBlanco($this->color_en($binario, 3, (int) ($alto / 2)), 'El costado izquierdo');

        Storage::disk('public')->deleteDirectory('meta');

        // Panorámica 2000x600: el producto ocupa todo el ancho; arriba y abajo se completan con blanco.
        $panoramica = $this->turno_con_foto(2000, 600);
        $this->proponer_y_confirmar(['destinos' => ['instagram'], 'texto' => self::TEXTO, 'con_foto' => true], $panoramica)['respuesta']->assertStatus(200);

        $binario = $this->binario_de_la_copia();
        list($ancho, $alto) = $this->dimensiones($binario);
        $this->assertLessThanOrEqual(1440, $ancho);
        $this->assertGreaterThanOrEqual(0.8, $ancho / $alto);
        $this->assertLessThanOrEqual(1.91, $ancho / $alto, 'Una panorámica tiene que bajar a 1.91:1 como máximo: ' . $ancho . 'x' . $alto);
        $this->assertRojo($this->color_en($binario, 2, (int) ($alto / 2)), 'El borde izquierdo (sin recorte)');
        $this->assertRojo($this->color_en($binario, $ancho - 3, (int) ($alto / 2)), 'El borde derecho (sin recorte)');
        $this->assertBlanco($this->color_en($binario, (int) ($ancho / 2), 3), 'El borde superior');

        Storage::disk('public')->deleteDirectory('meta');

        // Una foto grande que ya tiene buena proporción: sólo se achica, sin relleno.
        $grande = $this->turno_con_foto(3000, 2000);
        $this->proponer_y_confirmar(['destinos' => ['instagram'], 'texto' => self::TEXTO, 'con_foto' => true], $grande)['respuesta']->assertStatus(200);

        $binario = $this->binario_de_la_copia();
        list($ancho, $alto) = $this->dimensiones($binario);
        $this->assertSame(1440, max($ancho, $alto), 'El lado mayor se achica a 1440.');
        $this->assertEqualsWithDelta(1.5, $ancho / $alto, 0.01, 'La proporción de una foto que ya servía no cambia.');
        $this->assertRojo($this->color_en($binario, 2, 2), 'La esquina (sin relleno)');
    }

    /* ─────────────────────────────── CA4 ─────────────────────────────── */

    /**
     * 🔴 CA4. Un `imagen_id` de otro dueño, de otra conversación, del asistente, de una factura confirmada o vencido
     * se rechaza con un error claro y sin dejar tarjeta; y un id inexistente NUNCA cae en «la última foto».
     *
     * Se prueba con destino Facebook: sin la regla, un `imagen_id` desconocido pasaría en silencio como un posteo de
     * sólo texto, y eso es justo lo que no tiene que pasar.
     *
     * @group meta
     * @test
     */
    public function un_imagen_id_invalido_se_rechaza_y_nunca_cae_en_otra_foto()
    {
        $this->conector_meta_conectado();
        $this->fake_meta($this->stubs_de_publicacion());

        $turno = $this->turno_con_foto();

        // Otro dueño: su conversación, su mensaje y su foto.
        $ajena = AiConversation::create(['user_id' => $this->dueno->id + 5000, 'auth_user_id' => $this->dueno->id + 5000]);
        $de_otro_dueno = $this->foto_en($ajena, 'user', 400, 400, ['user_id' => $this->dueno->id + 5000]);

        // Otra conversación del mismo dueño.
        $otra_conversacion = AiConversation::create(['user_id' => $this->dueno->id, 'auth_user_id' => $this->dueno->id]);
        $de_otra_conversacion = $this->foto_en($otra_conversacion);

        // Una foto que dejó el asistente en ESTA conversación (la búsqueda por código de barras).
        $del_asistente = $this->foto_en($turno['conversacion'], 'assistant');

        // Una factura ya cargada como compra confirmada (foto sellada).
        $de_factura = $this->foto_en($turno['conversacion'], 'user', 500, 700, ['gestionada_at' => Carbon::now()]);
        AiMessageAction::create([
            'ai_conversation_id' => $turno['conversacion']->id,
            'ai_message_id'      => $turno['assistant']->id,
            'user_id'            => $this->dueno->id,
            'auth_user_id'       => $this->dueno->id,
            'tipo'               => AiMessageAction::TIPO_COMPRA_CON_FACTURA,
            'clave'              => 'compra_con_factura:prueba',
            'estado'             => AiMessageAction::ESTADO_CONFIRMADA,
            'datos'              => ['imagen_ids' => [(int) $de_factura->id]],
            'presentacion'       => ['titulo' => 'Compra', 'renglones' => []],
        ]);

        // Una foto de hace 30 horas (más que la vida de una tarjeta).
        $vieja = $this->foto_en($turno['conversacion'], 'user', 400, 400, ['created_at' => Carbon::now()->subHours(30)]);

        $casos = [
            'de otro dueño'                  => (int) $de_otro_dueno->id,
            'de otra conversación'           => (int) $de_otra_conversacion->id,
            'del asistente'                  => (int) $del_asistente->id,
            'de una factura confirmada'      => (int) $de_factura->id,
            'de hace más de un día'          => (int) $vieja->id,
            'que no existe'                  => 987654,
        ];

        foreach ($casos as $motivo => $imagen_id) {

            $resultado = $this->proponer_publicacion([
                'destinos'  => ['facebook'],
                'texto'     => self::TEXTO,
                'imagen_id' => $imagen_id,
            ], $turno);

            $this->assertRechazada($resultado, 'Un imagen_id ' . $motivo . ' se rechaza (y no se usa la foto más nueva del chat)');
            $this->assertNull($resultado['tarjeta'], 'Un imagen_id ' . $motivo . ' no deja tarjeta.');
        }

        $this->assertSame([], $this->copias_publicas(), 'Ningún rechazo hace pública una foto.');
        $this->assertSame([], $this->pedidos_a_graph());

        // Lo mismo por `con_foto` si en esta conversación no hay ninguna foto del dueño para usar.
        $sin_foto = $this->proponer_publicacion(['destinos' => ['facebook'], 'texto' => self::TEXTO, 'con_foto' => true], $this->turno_sin_foto());
        $this->assertRechazada($sin_foto, '`con_foto` sin ninguna foto del dueño en el chat se rechaza');
        $this->assertNull($sin_foto['tarjeta']);
        $this->assertStringContainsString('foto', mb_strtolower($sin_foto['texto']), 'El error le pide la foto al dueño.');

        // Y pedir la foto del chat junto con una URL es ambiguo: no se elige una en silencio.
        $ambigua = $this->proponer_publicacion([
            'destinos'   => ['facebook'],
            'texto'      => self::TEXTO,
            'con_foto'   => true,
            'imagen_url' => 'https://cdn.ejemplo.test/a.jpg',
        ], $turno);
        $this->assertRechazada($ambigua, 'con_foto junto con imagen_url es ambiguo y se rechaza');
        $this->assertNull($ambigua['tarjeta']);
    }

    /* ─────────────────────────────── CA5 ─────────────────────────────── */

    /**
     * 🔴 CA5. Facebook + Instagram usan LA MISMA copia (una sola en el disco) y la foto queda sellada.
     *
     * @group meta
     * @test
     */
    public function facebook_e_instagram_comparten_la_copia_y_la_foto_queda_sellada()
    {
        $this->conector_meta_conectado();
        $this->fake_meta($this->stubs_de_publicacion());

        $turno = $this->turno_con_foto();

        $propuesta = $this->proponer_y_confirmar(['destinos' => ['facebook', 'instagram'], 'texto' => self::TEXTO, 'con_foto' => true], $turno);
        $propuesta['respuesta']->assertStatus(200);

        $foto_de_facebook = $this->pedido_a('POST', '101/photos');
        $this->assertNotNull($foto_de_facebook, 'Con imagen, Facebook va por 101/photos.');

        $urls = $this->image_urls_a_instagram();
        $this->assertCount(1, $urls);

        $this->assertSame($urls[0], (string) $foto_de_facebook->data()['url'], 'Facebook e Instagram reciben la misma copia.');
        $this->assertUrlDeCopia($urls[0]);
        $this->assertCount(1, $this->copias_publicas(), 'Una sola copia en el disco.');

        $fila = DB::table('meta_publicaciones')->where('user_id', $this->dueno->id)->first();
        $this->assertSame('publicada', $fila->estado);
        $this->assertSame($urls[0], $fila->imagen_url, 'La fila guarda la URL de la copia.');

        $this->assertNotNull(AiMessageImagen::find($turno['foto']->id)->gestionada_at, 'Publicada la fila, la foto queda sellada.');
    }

    /* ─────────────────────────────── CA6 ─────────────────────────────── */

    /**
     * 🔴 CA6. Una `imagen_url` propia en WebP (la foto de un artículo) sale como JPEG; la de otro host sale igual; y una
     * URL propia que intenta salirse del storage no lee nada ni sale a Meta.
     *
     * @group meta
     * @test
     */
    public function la_imagen_url_propia_sale_como_jpeg_y_la_ajena_sale_igual()
    {
        $this->conector_meta_conectado();
        $this->fake_meta($this->stubs_de_publicacion());

        // Foto de artículo: WebP en el disco público de esta API.
        Storage::disk('public')->put('1765000000123.webp', $this->binario(900, 900));
        $url_propia = ApiUrlHelper::storage('1765000000123.webp');

        $this->proponer_y_confirmar(['destinos' => ['instagram'], 'texto' => self::TEXTO, 'imagen_url' => $url_propia], $this->turno_sin_foto())['respuesta']->assertStatus(200);

        $urls = $this->image_urls_a_instagram();
        $this->assertCount(1, $urls);
        $this->assertNotSame($url_propia, $urls[0], 'La URL propia en WebP no sale tal cual.');

        $nombre = $this->assertUrlDeCopia($urls[0]);
        $this->assertSame('image/jpeg', $this->dimensiones(Storage::disk('public')->get($nombre))[2]);

        // Otra URL pública (de otro host): sale tal cual y no se descarga nada.
        $ajena = 'https://cdn.ejemplo.test/a.jpg';
        $this->proponer_y_confirmar(['destinos' => ['facebook'], 'texto' => self::TEXTO . ' 2', 'imagen_url' => $ajena], $this->turno_sin_foto())['respuesta']->assertStatus(200);

        $foto = $this->pedido_a('POST', '101/photos');
        $this->assertNotNull($foto);
        $this->assertSame($ajena, (string) $foto->data()['url'], 'La imagen de otro host sale igual.');
        $this->assertCount(1, $this->copias_publicas(), 'La de otro host no genera copia.');

        foreach (Http::recorded()->all() as $par) {
            $this->assertStringNotContainsString('cdn.ejemplo.test', $par[0]->url(), 'Nunca se descarga la imagen de otro host.');
        }
    }

    /**
     * 🔴 CA6 (confinamiento). Una URL «propia» con `..` no puede leer fuera de `storage/app/public`: la confirmación
     * falla con un 422 claro y no sale nada a Meta ni se crea ninguna copia.
     *
     * @group meta
     * @test
     */
    public function una_url_propia_no_puede_salirse_del_storage()
    {
        $this->conector_meta_conectado();
        $this->fake_meta($this->stubs_de_publicacion());

        $propuesta = $this->proponer_publicacion([
            'destinos'   => ['instagram'],
            'texto'      => self::TEXTO,
            'imagen_url' => self::HOST_PUBLICO . '/storage/../../.env',
        ], $this->turno_sin_foto());

        // O se rechaza al proponer, o la tarjeta falla al confirmar: lo que no puede pasar es que salga algo.
        if (!$propuesta['rechazada']) {
            $this->assertNotNull($propuesta['tarjeta']);
            $this->confirmar_tarjeta($propuesta['tarjeta'], $propuesta['turno'])->assertStatus(422);
        }

        $this->assertSame([], $this->escrituras_a_graph(), 'Una URL que se sale del storage no llega a Meta.');
        $this->assertSame([], $this->copias_publicas());
    }

    /* ─────────────────────────────── CA7 ─────────────────────────────── */

    /**
     * 🔴 CA7. Programada: la copia se crea AL CONFIRMAR (no a la hora de publicar), no sale nada a Meta hasta entonces y
     * a su hora el comando publica con esa misma copia.
     *
     * @group meta
     * @test
     */
    public function la_programada_crea_la_copia_al_confirmar_y_sale_a_su_hora()
    {
        $this->conector_meta_conectado();
        $this->fake_meta($this->stubs_de_publicacion());

        $turno = $this->turno_con_foto();

        $this->proponer_y_confirmar([
            'destinos'       => ['instagram'],
            'texto'          => self::TEXTO,
            'con_foto'       => true,
            'programar_para' => '2026-12-20 10:00',
        ], $turno)['respuesta']->assertStatus(200);

        $fila = DB::table('meta_publicaciones')->where('user_id', $this->dueno->id)->first();
        $this->assertSame('pendiente', $fila->estado);
        $this->assertSame([], $this->pedidos_a_graph(), 'Programar no sale a Meta.');

        $nombre = $this->assertUrlDeCopia($fila->imagen_url);
        $this->assertCount(1, $this->copias_publicas(), 'La copia se creó al confirmar.');
        $this->assertNotNull(AiMessageImagen::find($turno['foto']->id)->gestionada_at, 'Una programada también sella la foto.');

        Carbon::setTestNow(Carbon::parse('2026-12-20 10:01:00'));

        Artisan::call('meta:publicar-programadas');

        $urls = $this->image_urls_a_instagram();
        $this->assertSame([$fila->imagen_url], $urls, 'A su hora sale con la copia que se creó al confirmar.');
        $this->assertSame('publicada', DB::table('meta_publicaciones')->where('id', $fila->id)->value('estado'));
        $this->assertTrue(Storage::disk('public')->exists($nombre));
    }

    /* ─────────────────────────────── CA8 ─────────────────────────────── */

    /**
     * 🔴 CA8. Reconfirmar una publicación fallida reutiliza la copia (no acumula otra), y confirmar dos veces la
     * tarjeta ya publicada tampoco crea copias ni publica de nuevo.
     *
     * @group meta
     * @test
     */
    public function reconfirmar_o_confirmar_dos_veces_no_duplica_copias()
    {
        $this->conector_meta_conectado();

        // Instagram falla la primera vez (contenedor rechazado) y anda la segunda.
        $contenedor = Http::sequence()
            ->push($this->error_de_graph(100, 'Parámetro inválido'), 400)
            ->push(['id' => 'c1'], 200);

        $this->fake_meta([
            $this->patron_graph('201/media')    => $contenedor,
            $this->patron_graph('201/media?*') => Http::response(['data' => []], 200),
        ] + $this->stubs_de_publicacion());

        $turno = $this->turno_con_foto();

        $propuesta = $this->proponer_publicacion(['destinos' => ['instagram'], 'texto' => self::TEXTO, 'con_foto' => true], $turno);
        $this->assertFalse($propuesta['rechazada'], $propuesta['texto']);

        $this->confirmar_tarjeta($propuesta['tarjeta'], $turno)->assertStatus(422);
        $this->assertCount(1, $this->copias_publicas(), 'El primer intento creó la copia.');
        $this->assertSame('fallida', DB::table('meta_publicaciones')->where('user_id', $this->dueno->id)->value('estado'));

        $this->confirmar_tarjeta($propuesta['tarjeta'], $turno)->assertStatus(200);
        $this->assertCount(1, $this->copias_publicas(), 'Reconfirmar la fallida reutiliza la copia: no se acumula otra.');

        $urls = $this->image_urls_a_instagram();
        $this->assertCount(2, $urls);
        $this->assertSame($urls[0], $urls[1], 'Los dos intentos salen con la misma copia.');

        // Una tercera confirmación de la tarjeta ya publicada: ni copia nueva ni segundo posteo.
        $this->confirmar_tarjeta($propuesta['tarjeta'], $turno);

        $this->assertCount(1, $this->copias_publicas(), 'Confirmar dos veces no crea copias.');

        $publicaciones = array_filter($this->pedidos_a_graph(), function ($pedido) {
            return $this->es_pedido($pedido, 'POST', '201/media_publish');
        });
        $this->assertCount(1, $publicaciones, 'Se publicó una sola vez.');
    }

    /* ─────────────────────────────── CA9 ─────────────────────────────── */

    /**
     * La escena de un anuncio: anuncios prendidos, el conjunto del embudo registrado y los stubs de Graph.
     *
     * @return void
     */
    protected function escena_de_anuncio_con_foto()
    {
        $this->conector_con_anuncios();
        $this->objeto_publicitario('adset', self::CONJUNTO_FRIO_ID, [
            'nombre' => self::COMERCIO . ' | Embudo | 1 Frío', 'etapa' => 'frio', 'padre_meta_id' => self::CAMPANA_ID, 'presupuesto_diario' => 800000,
        ]);
        $this->fake_meta($this->stubs_de_anuncios());
    }

    /**
     * 🔴 CA9. `crear_anuncio_en_meta` con la foto del chat manda la copia JPEG al creativo y deja el anuncio EN PAUSA.
     *
     * @group meta
     * @test
     */
    public function el_anuncio_con_la_foto_manda_la_copia_y_queda_en_pausa()
    {
        $this->escena_de_anuncio_con_foto();

        $turno = $this->turno_con_foto(1000, 1000);

        $resultado = $this->herramienta('crear_anuncio_en_meta', [
            'conjunto_id' => self::CONJUNTO_FRIO_ID,
            'nombre'      => 'Velas de soja',
            'texto'       => 'Hechas a mano',
            'imagen_id'   => (int) $turno['foto']->id,
        ], $turno);

        $this->assertFalse($resultado['rechazada'], $resultado['texto']);

        $creativos = $this->cuerpos_de('POST', 'act_301/adcreatives');
        $this->assertCount(1, $creativos);

        $historia = $this->decodificado($creativos[0]['object_story_spec']);
        $nombre = $this->assertUrlDeCopia($historia['link_data']['picture']);
        $this->assertSame('image/jpeg', $this->dimensiones(Storage::disk('public')->get($nombre))[2]);

        $anuncios = $this->cuerpos_de('POST', 'act_301/ads');
        $this->assertCount(1, $anuncios);
        $this->assertSame('PAUSED', $anuncios[0]['status'], 'El anuncio queda en pausa.');
    }

    /**
     * 🔴 CA9 (validaciones primero). Si la validación falla (conjunto que no armó el asistente, o un `imagen_id` que no
     * sirve) no se crea ninguna copia ni sale nada a Meta.
     *
     * @group meta
     * @test
     */
    public function si_la_validacion_del_anuncio_falla_no_se_crea_la_copia()
    {
        $this->escena_de_anuncio_con_foto();

        $turno = $this->turno_con_foto();

        $conjunto_ajeno = $this->herramienta('crear_anuncio_en_meta', [
            'conjunto_id' => '999999',
            'nombre'      => 'Velas de soja',
            'texto'       => 'Hechas a mano',
            'imagen_id'   => (int) $turno['foto']->id,
        ], $turno);

        $this->assertRechazada($conjunto_ajeno, 'Un conjunto que no armó el asistente se rechaza');
        $this->assertSame([], $this->copias_publicas(), 'Con la validación fallida no se crea la copia.');

        $foto_invalida = $this->herramienta('crear_anuncio_en_meta', [
            'conjunto_id' => self::CONJUNTO_FRIO_ID,
            'nombre'      => 'Velas de soja',
            'texto'       => 'Hechas a mano',
            'imagen_id'   => 987654,
        ], $turno);

        $this->assertRechazada($foto_invalida, 'Un imagen_id que no existe se rechaza (no se usa otra foto)');
        $this->assertStringContainsString('foto', mb_strtolower($foto_invalida['texto']), 'El error habla de la foto que no sirve.');
        $this->assertSame([], $this->copias_publicas());
        $this->assertSame([], $this->cuerpos_de('POST', 'act_301/adcreatives'), 'No se crea ningún creativo.');
        $this->assertSame([], $this->cuerpos_de('POST', 'act_301/ads'), 'No se crea ningún anuncio.');
    }

    /**
     * 🔴 CA9 (descripción). Las dos herramientas declaran `con_foto` e `imagen_id`, y la del anuncio le pide al modelo
     * que sólo la use si el dueño pidió el anuncio con esa foto.
     *
     * @group meta
     * @test
     */
    public function las_herramientas_declaran_la_foto_y_piden_usarla_solo_si_el_dueno_la_pidio()
    {
        $this->prender_anuncios();

        $por_nombre = [];

        foreach (HerramientasDeMeta::definiciones() as $definicion) {
            $por_nombre[$definicion['name']] = $definicion;
        }

        foreach (['proponer_publicacion_en_redes', 'crear_anuncio_en_meta'] as $nombre) {

            $this->assertArrayHasKey($nombre, $por_nombre);

            $propiedades = $por_nombre[$nombre]['input_schema']['properties'];
            $this->assertArrayHasKey('imagen_id', $propiedades, $nombre . ' acepta imagen_id.');
            $this->assertSame('integer', $propiedades['imagen_id']['type']);
        }

        // La publicación acepta con_foto; el anuncio NO (sin tarjeta, «la más nueva» podría ser una factura): sólo imagen_id.
        $this->assertSame('boolean', $por_nombre['proponer_publicacion_en_redes']['input_schema']['properties']['con_foto']['type']);
        $this->assertArrayNotHasKey('con_foto', $por_nombre['crear_anuncio_en_meta']['input_schema']['properties'], 'El anuncio no ofrece con_foto.');

        $descripcion = $por_nombre['crear_anuncio_en_meta']['description'];
        $this->assertStringContainsString('imagen_id', $descripcion);
        $this->assertStringContainsString('[imagen_id N]', $descripcion, 'Dice de dónde sale el imagen_id.');
        $this->assertStringContainsString('pidió', $descripcion, 'Tiene que pedir que se use sólo si el dueño pidió el anuncio con esa foto.');
    }

    /* ─────────────────────────────── ronda 2 ─────────────────────────────── */

    /**
     * Deja una tarjeta de compra con factura (con la foto entre sus páginas) en el estado pedido.
     *
     * @param  array  $turno
     * @param  \App\Models\AiMessageImagen  $foto
     * @param  string  $estado  propuesta | en_curso | confirmada…
     * @return \App\Models\AiMessageAction
     */
    protected function compra_con_factura(array $turno, AiMessageImagen $foto, $estado)
    {
        return AiMessageAction::create([
            'ai_conversation_id' => $turno['conversacion']->id,
            'ai_message_id'      => $turno['assistant']->id,
            'user_id'            => $this->dueno->id,
            'auth_user_id'       => $this->dueno->id,
            'tipo'               => AiMessageAction::TIPO_COMPRA_CON_FACTURA,
            'clave'              => 'compra_con_factura:' . $estado . $foto->id,
            'estado'             => $estado,
            'datos'              => ['imagen_ids' => [(int) $foto->id]],
            'presentacion'       => ['titulo' => 'Compra', 'renglones' => []],
        ]);
    }

    /**
     * Un mensaje `assistant` nuevo en una conversación (el turno siguiente).
     *
     * @param  \App\Models\AiConversation  $conversacion
     * @return \App\Models\AiMessage
     */
    protected function turno_siguiente(AiConversation $conversacion)
    {
        return AiMessage::create([
            'ai_conversation_id'   => $conversacion->id,
            'rol'                  => 'assistant',
            'estado'               => 'listo',
            'contenido'            => 'Listo.',
            'acciones_habilitadas' => true,
        ]);
    }

    /**
     * 🔴 Ronda 2, punto 1. La secuencia real: se publica la vela (queda sellada), llega una factura y el dueño pide un anuncio.
     * El anuncio NO tiene tarjeta, así que no toma «la más nueva»: `con_foto` se rechaza pidiendo el imagen_id, no se crea ninguna
     * copia y la factura nunca se hace pública. Con el imagen_id de la vela, en cambio, sale, y la respuesta dice qué foto usó.
     *
     * @group meta
     * @test
     */
    public function la_factura_que_llega_despues_no_se_cuela_en_el_anuncio()
    {
        $this->conector_con_anuncios();
        $this->objeto_publicitario('adset', self::CONJUNTO_FRIO_ID, [
            'nombre' => self::COMERCIO . ' | Embudo | 1 Frío', 'etapa' => 'frio', 'padre_meta_id' => self::CAMPANA_ID, 'presupuesto_diario' => 800000,
        ]);
        $this->fake_meta($this->stubs_de_anuncios() + $this->stubs_de_publicacion());

        // 1. Se publica la vela: queda sellada.
        $turno = $this->turno_con_foto();
        $this->proponer_y_confirmar(['destinos' => ['instagram'], 'texto' => self::TEXTO, 'con_foto' => true], $turno)['respuesta']->assertStatus(200);
        $this->assertNotNull(AiMessageImagen::find($turno['foto']->id)->gestionada_at);
        $copias_antes = $this->copias_publicas();

        // 2. Llega una factura (sin sellar) en la misma conversación y el modelo arma el turno siguiente.
        $factura = $this->foto_en($turno['conversacion'], 'user', 500, 700);
        $siguiente = ['conversacion' => $turno['conversacion'], 'assistant' => $this->turno_siguiente($turno['conversacion'])];

        // 3. «Hacé un anuncio»: con_foto se rechaza (pide el imagen_id) y no se crea nada.
        $con_foto = $this->herramienta('crear_anuncio_en_meta', [
            'conjunto_id' => self::CONJUNTO_FRIO_ID, 'nombre' => 'Velas', 'texto' => 'Hechas a mano', 'con_foto' => true,
        ], $siguiente);

        $this->assertRechazada($con_foto, 'El anuncio con con_foto se rechaza');
        $this->assertStringContainsString('imagen_id', $con_foto['texto'], 'El error pide el imagen_id.');
        $this->assertSame($copias_antes, $this->copias_publicas(), 'No se hizo pública ninguna foto (la factura menos).');
        $this->assertSame([], $this->cuerpos_de('POST', 'act_301/adcreatives'));

        // 4. Con el imagen_id de la vela (la que el dueño señaló) sí sale, y la respuesta identifica la foto usada.
        $con_id = $this->herramienta('crear_anuncio_en_meta', [
            'conjunto_id' => self::CONJUNTO_FRIO_ID, 'nombre' => 'Velas', 'texto' => 'Hechas a mano', 'imagen_id' => (int) $turno['foto']->id,
        ], $siguiente);

        $this->assertFalse($con_id['rechazada'], $con_id['texto']);
        $this->assertSame((int) $turno['foto']->id, (int) $con_id['datos']['foto_usada']['imagen_id'], 'La respuesta dice qué foto usó.');
        $this->assertNotEmpty($con_id['datos']['foto_usada']['llego'], 'Y cuándo llegó.');
        $this->assertNull(AiMessageImagen::find($factura->id)->gestionada_at);
        $this->assertCount(count($copias_antes) + 1, $this->copias_publicas(), 'Una sola copia nueva: la de la vela.');
    }

    /**
     * 🔴 Ronda 2, punto 1. Una foto que está en una tarjeta de compra con factura EN PROPUESTA o EN CURSO (no sólo confirmada)
     * no se publica ni se usa en un anuncio. Con `con_foto`, si la más nueva es una de ésas el error es claro y NO se salta a otra.
     *
     * @group meta
     * @test
     */
    public function una_factura_en_propuesta_o_en_curso_no_se_usa()
    {
        $this->conector_con_anuncios();
        $this->objeto_publicitario('adset', self::CONJUNTO_FRIO_ID, [
            'nombre' => self::COMERCIO . ' | Embudo | 1 Frío', 'etapa' => 'frio', 'padre_meta_id' => self::CAMPANA_ID, 'presupuesto_diario' => 800000,
        ]);
        $this->fake_meta($this->stubs_de_anuncios() + $this->stubs_de_publicacion());

        $turno = $this->turno_con_foto();                       // una foto de producto, sin usar
        $factura = $this->foto_en($turno['conversacion'], 'user', 500, 700);   // la más nueva, es una factura
        $this->compra_con_factura($turno, $factura, AiMessageAction::ESTADO_PROPUESTA);

        // El turno siguiente (la factura llegó después del mensaje que ya existía): es el que propone.
        $turno = ['conversacion' => $turno['conversacion'], 'assistant' => $this->turno_siguiente($turno['conversacion']), 'foto' => $turno['foto']];

        $publicacion = $this->proponer_publicacion(['destinos' => ['facebook'], 'texto' => self::TEXTO, 'con_foto' => true], $turno);
        $this->assertRechazada($publicacion, 'La más nueva es una factura en propuesta: error claro, no se salta a la foto de producto');
        $this->assertNull($publicacion['tarjeta'], 'No deja tarjeta con otra foto en silencio.');
        $this->assertStringContainsString('factura', mb_strtolower($publicacion['texto']));

        $otra = $this->foto_en($turno['conversacion'], 'user', 500, 700);
        $this->compra_con_factura($turno, $otra, AiMessageAction::ESTADO_EN_CURSO);

        $anuncio = $this->herramienta('crear_anuncio_en_meta', [
            'conjunto_id' => self::CONJUNTO_FRIO_ID, 'nombre' => 'Velas', 'texto' => 'Hechas a mano', 'imagen_id' => (int) $otra->id,
        ], $turno);
        $this->assertRechazada($anuncio, 'Una factura en curso no va a un anuncio');
        $this->assertStringContainsString('factura', mb_strtolower($anuncio['texto']));

        $this->assertSame([], $this->copias_publicas());
        $this->assertSame([], $this->cuerpos_de('POST', 'act_301/adcreatives'));
    }

    /**
     * Un PNG de unos pocos bytes cuya cabecera DECLARA un tamaño enorme: sirve para probar que se mide antes de decodificar.
     *
     * @param  int  $ancho
     * @param  int  $alto
     * @return string
     */
    protected function png_que_declara($ancho, $alto)
    {
        $cabecera = pack('NN', $ancho, $alto) . "\x08\x02\x00\x00\x00";

        return "\x89PNG\r\n\x1a\n" . pack('N', 13) . 'IHDR' . $cabecera . pack('N', crc32('IHDR' . $cabecera));
    }

    /**
     * 🔴 Ronda 2, punto 2. Una imagen propia (o foto del chat) que declara dimensiones enormes se rechaza ANTES de decodificarla,
     * con un error de negocio (422): sin fatal por memoria y con la tarjeta confirmable (no queda trabada en `en_curso`).
     *
     * @group meta
     * @test
     */
    public function una_imagen_enorme_se_rechaza_sin_decodificarla()
    {
        $this->conector_meta_conectado();
        $this->fake_meta($this->stubs_de_publicacion());

        $limite = ini_get('memory_limit');
        ini_set('memory_limit', '256M');

        try {

            // Imagen propia que declara 30000 x 30000.
            Storage::disk('public')->put('enorme.png', $this->png_que_declara(30000, 30000));

            $propia = $this->proponer_publicacion([
                'destinos' => ['facebook'], 'texto' => self::TEXTO, 'imagen_url' => ApiUrlHelper::storage('enorme.png'),
            ], $this->turno_sin_foto());
            $this->assertFalse($propia['rechazada'], $propia['texto']);

            $respuesta = $this->confirmar_tarjeta($propia['tarjeta'], $propia['turno']);
            $respuesta->assertStatus(422);
            $this->assertStringContainsString('demasiado grande', mb_strtolower(json_encode($respuesta->json(), JSON_UNESCAPED_UNICODE)), 'Error de negocio que dice que la imagen es demasiado grande.');
            $this->assertSame(AiMessageAction::ESTADO_PROPUESTA, $propia['tarjeta']->fresh()->estado, 'La tarjeta no queda trabada en en_curso.');

            // Foto del chat con la misma cabecera.
            $turno = $this->turno_con_foto();
            Storage::disk('local')->put($turno['foto']->path, $this->png_que_declara(30000, 30000));

            $del_chat = $this->proponer_publicacion(['destinos' => ['facebook'], 'texto' => self::TEXTO . ' 2', 'con_foto' => true], $turno);
            $this->assertFalse($del_chat['rechazada'], $del_chat['texto']);
            $respuesta = $this->confirmar_tarjeta($del_chat['tarjeta'], $turno);
            $respuesta->assertStatus(422);
            $this->assertStringContainsString('demasiado grande', mb_strtolower(json_encode($respuesta->json(), JSON_UNESCAPED_UNICODE)));
            $this->assertSame(AiMessageAction::ESTADO_PROPUESTA, $del_chat['tarjeta']->fresh()->estado);

        } finally {

            ini_set('memory_limit', $limite);
        }

        $this->assertSame([], $this->copias_publicas());
        $this->assertSame([], $this->escrituras_a_graph(), 'No sale nada a Meta.');
    }

    /**
     * 🔴 Ronda 2, punto 3. Una imagen que YA está dentro de 4:5–1.91:1 (1080x1350, 1200x628) sale con su tamaño y sin franjas
     * blancas: sólo se completa lo que está afuera.
     *
     * @group meta
     * @test
     */
    public function lo_que_ya_esta_dentro_de_la_proporcion_no_lleva_franjas()
    {
        $this->conector_meta_conectado();
        $this->fake_meta($this->stubs_de_publicacion());

        foreach ([[1080, 1350], [1200, 628]] as $i => $medidas) {

            Storage::disk('public')->deleteDirectory('meta');

            $turno = $this->turno_con_foto($medidas[0], $medidas[1]);

            $this->proponer_y_confirmar(['destinos' => ['instagram'], 'texto' => self::TEXTO . ' ' . $i, 'con_foto' => true], $turno)['respuesta']->assertStatus(200);

            $binario = $this->binario_de_la_copia();
            list($ancho, $alto) = $this->dimensiones($binario);

            $this->assertSame($medidas[0], $ancho, 'El ancho no cambia: ' . $ancho . 'x' . $alto);
            $this->assertSame($medidas[1], $alto, 'El alto no cambia: ' . $ancho . 'x' . $alto);
            $this->assertRojo($this->color_en($binario, 1, 1), $medidas[0] . 'x' . $medidas[1] . ' esquina superior (sin franjas)');
            $this->assertRojo($this->color_en($binario, $ancho - 2, $alto - 2), $medidas[0] . 'x' . $medidas[1] . ' esquina inferior (sin franjas)');
        }
    }

    /**
     * 🔴 Ronda 2, punto 4a. Si el anuncio falla en Meta después de crear la copia, esa copia se borra (y sólo ésa).
     *
     * @group meta
     * @test
     */
    public function si_el_anuncio_falla_en_meta_se_borra_la_copia_de_ese_intento()
    {
        $this->conector_con_anuncios();
        $this->objeto_publicitario('adset', self::CONJUNTO_FRIO_ID, [
            'nombre' => self::COMERCIO . ' | Embudo | 1 Frío', 'etapa' => 'frio', 'padre_meta_id' => self::CAMPANA_ID, 'presupuesto_diario' => 800000,
        ]);

        // Una copia de otra publicación, que tiene que seguir ahí.
        Storage::disk('public')->put('meta/' . str_repeat('a', 40) . '.jpg', 'x');

        $this->fake_meta($this->stubs_de_anuncios([
            $this->patron_graph('act_301/adcreatives') => Http::response($this->error_de_graph(100, 'Imagen no válida'), 400),
        ]));

        $turno = $this->turno_con_foto();

        $resultado = $this->herramienta('crear_anuncio_en_meta', [
            'conjunto_id' => self::CONJUNTO_FRIO_ID, 'nombre' => 'Velas', 'texto' => 'Hechas a mano', 'imagen_id' => (int) $turno['foto']->id,
        ], $turno);

        $this->assertRechazada($resultado, 'Meta rechazó el creativo');
        $this->assertSame(['meta/' . str_repeat('a', 40) . '.jpg'], $this->copias_publicas(), 'Se borró la copia de este intento y sólo ésa.');
    }

    /**
     * 🔴 Ronda 2, punto 4b. Una copia `meta/` que se reusa por URL se RENUEVA con una copia nueva: la vieja podría estar a punto
     * de caer en la limpieza diaria antes de que salga una programada.
     *
     * @group meta
     * @test
     */
    public function una_copia_reusada_por_url_se_renueva()
    {
        $this->conector_meta_conectado();
        $this->fake_meta($this->stubs_de_publicacion());

        $vieja = 'meta/' . str_repeat('b', 40) . '.jpg';
        Storage::disk('public')->put($vieja, $this->binario(900, 900, 'jpg'));
        touch(Storage::disk('public')->path($vieja), Carbon::now()->subDays(95)->timestamp);

        $this->proponer_y_confirmar([
            'destinos' => ['instagram'], 'texto' => self::TEXTO, 'imagen_url' => ApiUrlHelper::storage($vieja),
        ], $this->turno_sin_foto())['respuesta']->assertStatus(200);

        $urls = $this->image_urls_a_instagram();
        $this->assertCount(1, $urls);
        $this->assertNotSame(ApiUrlHelper::storage($vieja), $urls[0], 'Sale con una copia nueva, no con la vieja.');

        $nueva = $this->assertUrlDeCopia($urls[0]);
        $this->assertGreaterThan(Storage::disk('public')->lastModified($vieja), Storage::disk('public')->lastModified($nueva), 'La nueva es más reciente que la vieja.');

        Artisan::call('meta:limpiar-fotos-publicas');
        $this->assertTrue(Storage::disk('public')->exists($nueva), 'La limpieza no toca la copia nueva.');
    }

    /* ─────────────────────────────── CA10 ─────────────────────────────── */

    /**
     * Pone a un archivo del disco falso una antigüedad en días (respecto del reloj fijo de la suite).
     *
     * @param  string  $nombre  Nombre dentro del disco público.
     * @param  int  $dias
     * @return void
     */
    protected function envejecer($nombre, $dias)
    {
        Storage::disk('public')->put($nombre, 'x');

        touch(Storage::disk('public')->path($nombre), Carbon::now()->subDays($dias)->timestamp);
    }

    /**
     * 🔴 CA10. El comando diario borra sólo los `meta/*.jpg` de más de 100 días: ni los de 99 días, ni los de otra
     * carpeta, ni los que no son JPEG de `meta/`.
     *
     * @group meta
     * @test
     */
    public function la_limpieza_borra_solo_lo_viejo_de_meta()
    {
        $this->envejecer('meta/vieja.jpg', 101);
        $this->envejecer('meta/de_99_dias.jpg', 99);
        $this->envejecer('meta/reciente.jpg', 1);
        $this->envejecer('meta/vieja.png', 300);
        $this->envejecer('articulos/vieja.jpg', 300);
        $this->envejecer('1765000000123.webp', 300);

        $this->assertSame(0, Artisan::call('meta:limpiar-fotos-publicas'));

        $this->assertFalse(Storage::disk('public')->exists('meta/vieja.jpg'), 'La de 101 días se borra.');
        $this->assertTrue(Storage::disk('public')->exists('meta/de_99_dias.jpg'), 'Una programada a 90 días todavía la necesita.');
        $this->assertTrue(Storage::disk('public')->exists('meta/reciente.jpg'));
        $this->assertTrue(Storage::disk('public')->exists('meta/vieja.png'), 'Sólo se tocan los .jpg.');
        $this->assertTrue(Storage::disk('public')->exists('articulos/vieja.jpg'), 'Nada fuera de meta/.');
        $this->assertTrue(Storage::disk('public')->exists('1765000000123.webp'), 'Nunca las fotos de los artículos.');
    }

    /**
     * 🔴 CA10 (schedule). El comando entra por el schedule una vez por día (no cada minuto).
     *
     * @group meta
     * @test
     */
    public function la_limpieza_esta_en_el_schedule_una_vez_por_dia()
    {
        $schedule = new Schedule();
        $kernel = $this->app->make(\App\Console\Kernel::class);
        $metodo = new \ReflectionMethod($kernel, 'schedule');
        $metodo->setAccessible(true);
        $metodo->invoke($kernel, $schedule);

        $encontrado = null;

        foreach ($schedule->events() as $evento) {
            if (strpos((string) $evento->command, 'meta:limpiar-fotos-publicas') !== false) {
                $encontrado = $evento;
            }
        }

        $this->assertNotNull($encontrado, 'meta:limpiar-fotos-publicas tiene que estar en el schedule.');
        $this->assertNotSame('* * * * *', $encontrado->expression, 'Corre una vez por día.');
        $this->assertMatchesRegularExpression('/^\d+ \d+ \* \* \*$/', $encontrado->expression);
    }
}
