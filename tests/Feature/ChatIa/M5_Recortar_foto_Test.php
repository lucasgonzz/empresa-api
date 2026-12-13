<?php

namespace Tests\Feature\ChatIa;

use App\Http\Controllers\Helpers\ApiUrlHelper;
use App\Http\Controllers\Helpers\asistente_ia\AsistenteImagenHelper;
use App\Models\AiConversation;
use App\Models\AiMessage;
use App\Models\AiMessageImagen;
use App\Models\Article;
use App\Models\Image;
use App\Models\User;
use App\Services\AsistenteIa\HerramientasDeCarga;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Intervention\Image\ImageManager;
use Tests\TestCase;

/**
 * Misión asistente-diario-20261213 — M5 (CA12): recortar una foto por bordes o a la proporción de la foto
 * principal de un artículo.
 *
 * EL CASO REAL (informe del 13/12, Truvari): «recortá la foto de arriba, que sobra, y que quede del mismo
 * tamaño que la principal». `ajustar_foto_a_medida` sólo sabe de un ancho × alto exactos y centrados; no
 * hay recorte por bordes ni a la proporción de otra foto. La herramienta nueva `recortar_foto`:
 *  - `arriba` / `abajo` / `izquierda` / `derecha`: porcentaje 0–45 de cada borde (por eje la suma < 90);
 *  - o `igualar_a_articulo_id` + `quitar_de`: recorta a la proporción de la PORTADA de ese artículo;
 *  - nunca agranda ni deforma; devuelve un `imagen_id` NUEVO, el link y el adjunto.
 *
 * Fixture: foto de 300 × 400, franja ROJA en el 20 % de arriba (filas 0–79) y AZUL el resto.
 *
 * 🔴 Sin red: Storage `local` falso. La portada local de los artículos va a storage/app/public (disco real)
 * y se borra en el tearDown. PHP 7.4.
 *
 * @group chat-ia
 */
class M5_Recortar_foto_Test extends TestCase
{
    use DatabaseTransactions;

    /** @var User */
    protected $comercio;

    /** @var array<int,string> Archivos sueltos de storage/app/public a borrar. */
    protected $archivos_a_limpiar = [];

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.deepseek.api_key' => null]);
        config(['broadcasting.default' => 'null']);

        Storage::fake('local');

        $this->comercio = User::create([
            'name'             => 'Vinoteca recorte M5',
            'company_name'     => 'Vinoteca recorte M5',
            'email'            => 'recorte-m5-' . uniqid() . '@test.local',
            'password'         => Hash::make('secret'),
            'api_url'          => 'https://api-test.comerciocity.com',
            'agente_confianza' => 'cauteloso',
        ]);
    }

    protected function tearDown(): void
    {
        foreach (array_unique($this->archivos_a_limpiar) as $nombre) {
            $ruta = storage_path() . '/app/public/' . $nombre;
            if ($nombre !== '' && is_file($ruta)) {
                @unlink($ruta);
            }
        }

        parent::tearDown();
    }

    /**
     * Conversación del comercio con un assistant 'listo' (de donde cuelgan las fotos nuevas).
     *
     * @return array{0: AiConversation, 1: AiMessage}
     */
    protected function conversacion()
    {
        $conversation = AiConversation::create(['user_id' => $this->comercio->id, 'auth_user_id' => $this->comercio->id]);

        $assistant = AiMessage::create([
            'ai_conversation_id'   => $conversation->id,
            'rol'                  => 'assistant',
            'contenido'            => 'Listo.',
            'estado'               => 'listo',
            'acciones_habilitadas' => true,
        ]);

        return [$conversation, $assistant];
    }

    /**
     * La foto que mandó la persona: 300 × 400, franja roja arriba (20 %) y azul el resto, en webp.
     *
     * @param  AiConversation  $conversation
     * @param  int  $owner_id
     * @return AiMessageImagen
     */
    protected function foto_del_dueno(AiConversation $conversation, $owner_id = null)
    {
        $owner_id = is_null($owner_id) ? $this->comercio->id : $owner_id;

        $mensaje = AiMessage::create([
            'ai_conversation_id' => $conversation->id,
            'rol'                => 'user',
            'contenido'          => 'Recortala, que sobra arriba',
            'estado'             => 'listo',
        ]);

        $imagen = (new ImageManager())->canvas(300, 400, '#0000cc');
        $imagen->rectangle(0, 0, 299, 79, function ($dibujo) {
            $dibujo->background('#cc0000');
        });

        $binario = (string) $imagen->encode('webp', 95);
        $path = 'asistente_imagenes/' . (int) $owner_id . '/' . $mensaje->id . '/1.webp';
        Storage::disk('local')->put($path, $binario);

        return AiMessageImagen::create([
            'ai_message_id' => $mensaje->id,
            'user_id'       => (int) $owner_id,
            'orden'         => 1,
            'path'          => $path,
            'mime'          => 'image/webp',
            'bytes'         => strlen($binario),
        ]);
    }

    /**
     * Le cuelga al artículo una portada LOCAL (un webp real en storage/app/public) de ancho × alto.
     *
     * @param  Article  $articulo
     * @param  int  $ancho
     * @param  int  $alto
     * @return Image
     */
    protected function portada_local($articulo, $ancho, $alto)
    {
        $nombre = 'zzm5_portada_' . uniqid() . '.webp';

        file_put_contents(storage_path() . '/app/public/' . $nombre, (string) (new ImageManager())->canvas($ancho, $alto, '#888888')->encode('webp'));

        $this->archivos_a_limpiar[] = $nombre;

        return Image::create([
            'hosting_url'    => ApiUrlHelper::storage($nombre),
            'imageable_id'   => (int) $articulo->id,
            'imageable_type' => 'article',
        ]);
    }

    /**
     * Ejecuta una herramienta de carga por el despacho real y devuelve lo que ve el modelo.
     *
     * @param  AiConversation  $conversation
     * @param  AiMessage  $assistant
     * @param  string  $nombre
     * @param  array  $input
     * @return array
     */
    protected function herramienta(AiConversation $conversation, AiMessage $assistant, $nombre, array $input)
    {
        $this->actingAs($this->comercio);

        $resultado = HerramientasDeCarga::ejecutar($nombre, $input, $conversation, $assistant);

        $this->assertFalse($resultado['is_error'], 'Falla técnica de ' . $nombre . ': ' . $resultado['content']);

        return json_decode($resultado['content'], true);
    }

    /**
     * Color de un píxel como [r, g, b].
     *
     * @param  string  $binario
     * @param  int  $x
     * @param  int  $y
     * @return array
     */
    protected function color($binario, $x, $y)
    {
        $c = (new ImageManager())->make($binario)->pickColor($x, $y);

        return [(int) $c[0], (int) $c[1], (int) $c[2]];
    }

    protected function es_azul(array $rgb)
    {
        return $rgb[2] > 150 && $rgb[0] < 80 && $rgb[1] < 80;
    }

    /**
     * Cantidad de fotos que cuelgan del mensaje del asistente (las que dejaron las herramientas).
     *
     * @param  AiMessage  $assistant
     * @return int
     */
    protected function fotos_del_asistente(AiMessage $assistant)
    {
        return AiMessageImagen::where('ai_message_id', $assistant->id)->count();
    }

    /**
     * CA12 (a): `{arriba: 20}` sobre la foto de 300 × 400 → imagen NUEVA de 300 × 320 sin la franja roja,
     * con link y adjunto.
     *
     * @test
     */
    public function ca12_recortar_el_veinte_por_ciento_de_arriba()
    {
        list($conversation, $assistant) = $this->conversacion();
        $original = $this->foto_del_dueno($conversation);

        $r = $this->herramienta($conversation, $assistant, 'recortar_foto', ['arriba' => 20]);

        $this->assertTrue(!empty($r['ok']), json_encode($r, JSON_UNESCAPED_UNICODE));
        $this->assertNotSame((int) $original->id, (int) $r['imagen_id'], 'La foto recortada es una imagen NUEVA: la original queda como estaba.');
        $this->assertSame(300, (int) $r['ancho']);
        $this->assertSame(320, (int) $r['alto']);
        $this->assertArrayHasKey('tamano_original', $r);
        $this->assertNotEmpty($r['link']);
        $this->assertNotEmpty($r['adjuntos_de_la_respuesta'], 'La foto recortada va adjunta para verla por el canal.');
        $this->assertSame('imagen', $r['adjuntos_de_la_respuesta'][0]['tipo']);

        $nueva = AiMessageImagen::findOrFail($r['imagen_id']);

        $this->assertSame((int) $assistant->id, (int) $nueva->ai_message_id, 'Cuelga del mensaje del asistente.');

        $binario = AsistenteImagenHelper::binario($nueva);
        $medidas = getimagesizefromstring($binario);

        $this->assertSame([300, 320], [$medidas[0], $medidas[1]]);
        $this->assertTrue($this->es_azul($this->color($binario, 150, 5)), 'Sin la franja roja: arriba queda el azul.');

        // La original no se tocó.
        $medidas_original = getimagesizefromstring(AsistenteImagenHelper::binario($original->fresh()));
        $this->assertSame([300, 400], [$medidas_original[0], $medidas_original[1]]);
    }

    /**
     * CA12 (b): `{igualar_a_articulo_id, quitar_de: arriba}` con una portada local de 300 × 300 → la foto
     * queda a esa proporción (300 × 300) sacando de arriba (sin franja roja).
     *
     * @test
     */
    public function ca12_igualar_a_la_proporcion_de_la_portada_de_un_articulo()
    {
        $articulo = Article::create(['name' => 'zz-m5 MALBEC PRINCIPAL', 'user_id' => $this->comercio->id, 'status' => 'active']);
        $this->portada_local($articulo, 300, 300);

        list($conversation, $assistant) = $this->conversacion();
        $this->foto_del_dueno($conversation);

        $r = $this->herramienta($conversation, $assistant, 'recortar_foto', ['igualar_a_articulo_id' => $articulo->id, 'quitar_de' => 'arriba']);

        $this->assertTrue(!empty($r['ok']), json_encode($r, JSON_UNESCAPED_UNICODE));
        $this->assertSame(300, (int) $r['ancho']);
        $this->assertSame(300, (int) $r['alto']);

        $binario = AsistenteImagenHelper::binario(AiMessageImagen::findOrFail($r['imagen_id']));
        $medidas = getimagesizefromstring($binario);

        $this->assertSame([300, 300], [$medidas[0], $medidas[1]]);
        $this->assertTrue($this->es_azul($this->color($binario, 150, 5)), 'Se sacó de arriba: no queda la franja roja.');
    }

    /**
     * CA12 (c): porcentajes fuera de rango → error y ninguna imagen nueva.
     *
     * @test
     */
    public function ca12_porcentajes_invalidos_vuelven_con_error_y_sin_imagen_nueva()
    {
        list($conversation, $assistant) = $this->conversacion();
        $this->foto_del_dueno($conversation);

        $antes = $this->fotos_del_asistente($assistant);

        $cincuenta = $this->herramienta($conversation, $assistant, 'recortar_foto', ['arriba' => 50]);
        $this->assertFalse(!empty($cincuenta['ok']), 'El tope por borde es 45 %.');
        $this->assertNotEmpty($cincuenta['error']);

        $suma = $this->herramienta($conversation, $assistant, 'recortar_foto', ['arriba' => 30, 'abajo' => 60]);
        $this->assertFalse(!empty($suma['ok']), 'Por eje la suma tiene que ser menor a 90.');
        $this->assertNotEmpty($suma['error']);

        $this->assertSame($antes, $this->fotos_del_asistente($assistant), 'Ningún error deja una imagen nueva.');
    }

    /**
     * CA12 (d): si la portada del artículo es externa (no hay archivo de este frente) → error que pide el
     * porcentaje a recortar.
     *
     * @test
     */
    public function ca12_con_la_portada_externa_se_pide_el_porcentaje()
    {
        $articulo = Article::create(['name' => 'zz-m5 MALBEC EXTERNO', 'user_id' => $this->comercio->id, 'status' => 'active']);

        Image::create([
            'hosting_url'    => 'https://cdn.otro-host.test/fotos/zzm5_' . (int) $articulo->id . '.webp',
            'imageable_id'   => (int) $articulo->id,
            'imageable_type' => 'article',
        ]);

        list($conversation, $assistant) = $this->conversacion();
        $this->foto_del_dueno($conversation);

        $antes = $this->fotos_del_asistente($assistant);

        $r = $this->herramienta($conversation, $assistant, 'recortar_foto', ['igualar_a_articulo_id' => $articulo->id, 'quitar_de' => 'parejo']);

        $this->assertFalse(!empty($r['ok']));
        $this->assertStringContainsString('cuánto recortar', (string) $r['error'], 'Pide el porcentaje a recortar.');
        $this->assertSame($antes, $this->fotos_del_asistente($assistant));
    }
}
