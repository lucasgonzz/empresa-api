<?php

namespace Tests\Feature\ChatIa;

use App\Http\Controllers\Helpers\ApiUrlHelper;
use App\Http\Controllers\Helpers\asistente_ia\AnotacionPrometidaIaHelper;
use App\Http\Controllers\Helpers\asistente_ia\AsistenteImagenHelper;
use App\Http\Controllers\Helpers\asistente_ia\EjecutorAccionesIaHelper;
use App\Models\AiConversation;
use App\Models\AiMessage;
use App\Models\AiMessageAction;
use App\Models\AiMessageImagen;
use App\Models\Article;
use App\Models\Image;
use App\Models\PermissionEmpresa;
use App\Models\User;
use App\Services\AsistenteIa\AsistenteIaService;
use App\Services\AsistenteIa\HerramientasDeCarga;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Intervention\Image\ImageManager;
use Tests\TestCase;

/**
 * Misión asistente-diario-20261213 — M6 (CA13, CA14 y CA15): marca de agua con el logo y las afirmaciones
 * falsas de «quedó guardado» / «no puedo».
 *
 * EL CASO REAL (informe del 13/12, conversación 1191, Truvari): el dueño mandó su logo y pidió ponérselo
 * como marca de agua a las fotos. El asistente contestó «Perfecto, quedó el logo guardado como referencia»
 * (no guardó nada) y, más tarde, «no tengo forma de cortar solo esa parte» / «no puedo superponer el logo»
 * (sí puede, con las herramientas nuevas).
 *
 *  - CA13: `poner_marca_de_agua` compone el logo sobre la foto del artículo (opacidad, posición, tamaño),
 *    devuelve una imagen NUEVA y la confirma la tarjeta de siempre (`proponer_foto_articulo`).
 *  - CA14: «quedó el logo guardado como referencia» sin guardar nada se reintenta como un «me lo anoto».
 *  - CA15: «no tengo forma de cortar / superponer el logo» sin llamar a las herramientas se reintenta con una
 *    nota que nombra `recortar_foto` o `poner_marca_de_agua`.
 *
 * 🔴 Sin red: Storage `local` falso y el modelo es un `Http::fake`. La portada local del artículo y la foto
 * que escribe la tarjeta van a storage/app/public (disco real) y se borran en el tearDown. PHP 7.4.
 *
 * @group chat-ia
 */
class M6_Marca_de_agua_y_guardado_falso_Test extends TestCase
{
    use DatabaseTransactions;

    /** Lo que dijo el asistente en el caso real (conversación 1191). */
    const GUARDADO_COMO_REFERENCIA = 'Perfecto, quedó el logo guardado como referencia. Para la marca de agua necesito que me digas en qué esquina la querés.';

    /** @var User */
    protected $comercio;

    /** @var array<int,string> Archivos sueltos de storage/app/public a borrar. */
    protected $archivos_a_limpiar = [];

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.deepseek.api_key'        => 'clave-deepseek-de-prueba-m6',
            'services.deepseek.model'          => 'deepseek-general-m6',
            'services.deepseek.model_agil'     => 'deepseek-flash-m6',
            'services.deepseek.model_profundo' => 'deepseek-pro-m6',
            'services.deepseek.model_vision'   => 'deepseek-vision-m6',
            'broadcasting.default'             => 'null',
        ]);

        Storage::fake('local');

        $this->comercio = User::create([
            'name'               => 'Vinoteca marca M6',
            'company_name'       => 'Vinoteca marca M6',
            'email'              => 'marca-m6-' . uniqid() . '@test.local',
            'password'           => Hash::make('secret'),
            'api_url'            => 'https://api-test.comerciocity.com',
            'agente_confianza'   => 'cauteloso',
            'agente_proveedor'   => 'deepseek',
            'agente_pensamiento' => 'agil',
        ]);
    }

    protected function tearDown(): void
    {
        // Los webp que la tarjeta de foto de artículo escribió en storage/app/public (disco real).
        $ids = Article::where('user_id', $this->comercio->id)->pluck('id');

        foreach (Image::where('imageable_type', 'article')->whereIn('imageable_id', $ids)->get() as $image) {
            $this->archivos_a_limpiar[] = basename((string) parse_url((string) $image->hosting_url, PHP_URL_PATH));
        }

        foreach (array_unique($this->archivos_a_limpiar) as $nombre) {
            $ruta = storage_path() . '/app/public/' . $nombre;
            if ($nombre !== '' && is_file($ruta)) {
                @unlink($ruta);
            }
        }

        parent::tearDown();
    }

    // ---------------------------------------------------------------------
    // Fixture
    // ---------------------------------------------------------------------

    /**
     * Conversación de la persona (por defecto el dueño) con un assistant 'listo' o 'pendiente'.
     *
     * @param  string  $canal
     * @param  User|null  $persona
     * @param  string  $estado
     * @param  string  $pedido
     * @return array{0: AiConversation, 1: AiMessage}
     */
    protected function conversacion($canal = AiMessage::CANAL_WHATSAPP, User $persona = null, $estado = 'listo', $pedido = 'Ponele mi logo como marca de agua')
    {
        $persona = is_null($persona) ? $this->comercio : $persona;

        $conversation = AiConversation::create(['user_id' => $this->comercio->id, 'auth_user_id' => $persona->id]);

        AiMessage::create(['ai_conversation_id' => $conversation->id, 'rol' => 'user', 'contenido' => $pedido, 'estado' => 'listo', 'canal' => $canal]);

        $assistant = AiMessage::create([
            'ai_conversation_id'   => $conversation->id,
            'rol'                  => 'assistant',
            'contenido'            => $estado === 'listo' ? 'Listo.' : null,
            'estado'               => $estado,
            'canal'                => $canal,
            'acciones_habilitadas' => true,
        ]);

        return [$conversation, $assistant];
    }

    /**
     * El logo que mandó la persona: 80 × 80, negro, en un mensaje suyo.
     *
     * @param  AiConversation  $conversation
     * @return AiMessageImagen
     */
    protected function logo_del_dueno(AiConversation $conversation)
    {
        $mensaje = AiMessage::create([
            'ai_conversation_id' => $conversation->id,
            'rol'                => 'user',
            'contenido'          => 'Este es mi logo',
            'estado'             => 'listo',
        ]);

        $binario = (string) (new ImageManager())->canvas(80, 80, '#000000')->encode('webp', 95);
        $path = 'asistente_imagenes/' . (int) $this->comercio->id . '/' . $mensaje->id . '/1.webp';
        Storage::disk('local')->put($path, $binario);

        return AiMessageImagen::create([
            'ai_message_id' => $mensaje->id,
            'user_id'       => (int) $this->comercio->id,
            'orden'         => 1,
            'path'          => $path,
            'mime'          => 'image/webp',
            'bytes'         => strlen($binario),
        ]);
    }

    /**
     * Un artículo del comercio con una portada LOCAL blanca de 400 × 400 (un webp real en storage/app/public).
     *
     * @param  string  $nombre
     * @return Article
     */
    protected function articulo_con_portada_blanca($nombre)
    {
        $articulo = Article::create(['name' => $nombre, 'user_id' => $this->comercio->id, 'status' => 'active']);

        $archivo = 'zzm6_portada_' . uniqid() . '.webp';

        file_put_contents(storage_path() . '/app/public/' . $archivo, (string) (new ImageManager())->canvas(400, 400, '#ffffff')->encode('webp', 95));

        $this->archivos_a_limpiar[] = $archivo;

        Image::create([
            'hosting_url'    => ApiUrlHelper::storage($archivo),
            'imageable_id'   => (int) $articulo->id,
            'imageable_type' => 'article',
        ]);

        return $articulo;
    }

    /**
     * Un empleado del dueño con los permisos que se le pasen por slug.
     *
     * @param  array<int,string>  $slugs
     * @return User
     */
    protected function empleado(array $slugs)
    {
        $empleado = User::create([
            'name'     => 'Empleado m6',
            'email'    => 'empleado-m6-' . uniqid() . '@test.local',
            'password' => Hash::make('secreto'),
            'owner_id' => $this->comercio->id,
        ]);

        $ids = [];

        foreach ($slugs as $slug) {

            $permiso = PermissionEmpresa::where('slug', $slug)->first();

            if (is_null($permiso)) {
                $permiso = PermissionEmpresa::forceCreate(['name' => $slug, 'slug' => $slug, 'model_name' => 'article']);
            }

            $ids[] = $permiso->id;
        }

        $empleado->permissions()->sync($ids);
        $empleado->load('permissions');

        return $empleado;
    }

    /**
     * Ejecuta una herramienta de carga por el despacho real, como la persona indicada, y devuelve lo que ve el modelo.
     *
     * @param  AiConversation  $conversation
     * @param  AiMessage  $assistant
     * @param  string  $nombre
     * @param  array  $input
     * @param  User|null  $persona
     * @return array
     */
    protected function herramienta(AiConversation $conversation, AiMessage $assistant, $nombre, array $input, User $persona = null)
    {
        $this->actingAs(is_null($persona) ? $this->comercio : $persona);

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

    protected function respuesta($stop_reason, array $bloques)
    {
        return [
            'model'       => 'lo-que-diga-el-proveedor',
            'stop_reason' => $stop_reason,
            'content'     => $bloques,
            'usage'       => ['input_tokens' => 11, 'output_tokens' => 7],
        ];
    }

    protected function end_turn($texto)
    {
        return $this->respuesta('end_turn', [['type' => 'text', 'text' => $texto]]);
    }

    protected function llama($herramienta, array $input)
    {
        return $this->respuesta('tool_use', [[
            'type' => 'tool_use', 'id' => 'toolu_m6_' . uniqid(), 'name' => $herramienta, 'input' => $input,
        ]]);
    }

    protected function el_modelo_contesta(array $respuestas)
    {
        $secuencia = Http::sequence()->whenEmpty(Http::response(['error' => ['type' => 'api_error', 'message' => 'la secuencia se agotó (M6)']], 500));

        foreach ($respuestas as $respuesta) {
            $secuencia->push($respuesta, 200);
        }

        Http::fake([
            'api.deepseek.com/*' => $secuencia,
            '*'                  => Http::response(['error' => 'host sin stub'], 500),
        ]);
    }

    protected function bodies_enviados()
    {
        $bodies = [];

        foreach (Http::recorded() as $par) {
            if (strpos($par[0]->url(), 'api.deepseek.com') !== false) {
                $bodies[] = json_decode($par[0]->body(), true);
            }
        }

        return $bodies;
    }

    /**
     * Lo último que se le dijo al modelo en un pedido, como texto.
     *
     * @param  array  $body
     * @return string
     */
    protected function ultimo_turno_como_texto(array $body)
    {
        $ultimo = $body['messages'][count($body['messages']) - 1];

        if (is_string($ultimo['content'])) {
            return $ultimo['content'];
        }

        $textos = [];

        foreach ($ultimo['content'] as $bloque) {
            if (($bloque['type'] ?? '') === 'text') {
                $textos[] = $bloque['text'];
            }

            if (($bloque['type'] ?? '') === 'tool_result') {
                $textos[] = is_string($bloque['content']) ? $bloque['content'] : json_encode($bloque['content']);
            }
        }

        return implode("\n", $textos);
    }

    // =====================================================================
    // CA13 — marca de agua
    // =====================================================================

    /**
     * CA13 (a): la marca de agua sobre la portada blanca de 400 × 400: imagen NUEVA de 400 × 400, el logo
     * negro al 50 % queda gris abajo a la derecha y la esquina opuesta sigue blanca; después la tarjeta de
     * siempre (`proponer_foto_articulo`) pone la foto nueva en el artículo al confirmar.
     *
     * @test
     */
    public function ca13_la_marca_de_agua_queda_gris_abajo_a_la_derecha_y_se_confirma_con_la_tarjeta()
    {
        $articulo = $this->articulo_con_portada_blanca('zz-m6 MALBEC CON PORTADA');

        list($conversation, $assistant) = $this->conversacion();
        $logo = $this->logo_del_dueno($conversation);

        $r = $this->herramienta($conversation, $assistant, 'poner_marca_de_agua', [
            'articulo_id'    => $articulo->id,
            'logo_imagen_id' => $logo->id,
            'opacidad'       => 50,
        ]);

        $this->assertTrue(!empty($r['ok']), json_encode($r, JSON_UNESCAPED_UNICODE));
        $this->assertNotSame((int) $logo->id, (int) $r['imagen_id']);
        $this->assertSame(400, (int) $r['ancho']);
        $this->assertSame(400, (int) $r['alto']);
        $this->assertNotEmpty($r['adjuntos_de_la_respuesta'], 'La foto con la marca va adjunta para verla por el canal.');
        $this->assertNotEmpty($r['link']);

        $nueva = AiMessageImagen::findOrFail($r['imagen_id']);
        $binario = AsistenteImagenHelper::binario($nueva);
        $medidas = getimagesizefromstring($binario);

        $this->assertSame([400, 400], [$medidas[0], $medidas[1]], 'La base no cambia de tamaño.');

        $centro_del_logo = $this->color($binario, 345, 345);

        foreach ($centro_del_logo as $canal) {
            $this->assertGreaterThanOrEqual(60, $canal, 'El logo negro al 50 % sobre blanco queda gris, no negro: ' . json_encode($centro_del_logo));
            $this->assertLessThanOrEqual(200, $canal, 'El logo negro al 50 % sobre blanco queda gris, no blanco: ' . json_encode($centro_del_logo));
        }

        $esquina = $this->color($binario, 10, 10);
        $this->assertGreaterThan(240, min($esquina), 'Lejos del logo la foto sigue blanca.');

        // La confirmación es la tarjeta de siempre: sin ella no queda puesta (la nota lo dice).
        $this->assertStringContainsString('proponer_foto_articulo', (string) $r['nota']);

        $tarjeta = $this->herramienta($conversation, $assistant, 'proponer_foto_articulo', ['articulo_id' => $articulo->id, 'imagen_id' => $r['imagen_id']]);
        $this->assertTrue(!empty($tarjeta['ok']), json_encode($tarjeta, JSON_UNESCAPED_UNICODE));

        $this->actingAs($this->comercio);

        $resultado = EjecutorAccionesIaHelper::confirmar($conversation, (int) $tarjeta['tarjeta_id'], $this->comercio, function () {
            return 1;
        });

        $this->assertSame(200, $resultado['status'], json_encode($resultado, JSON_UNESCAPED_UNICODE));

        $imagenes = Image::where('imageable_type', 'article')->where('imageable_id', $articulo->id)->orderBy('id')->get();

        $this->assertCount(2, $imagenes, 'La portada de antes y la foto con la marca de agua.');

        $nombre = basename((string) parse_url((string) $imagenes[1]->hosting_url, PHP_URL_PATH));
        $archivo = storage_path() . '/app/public/' . $nombre;
        $this->archivos_a_limpiar[] = $nombre;

        $this->assertFileExists($archivo);

        $gris = $this->color((string) file_get_contents($archivo), 345, 345);
        $this->assertLessThanOrEqual(200, max($gris), 'La foto nueva del artículo es la que tiene la marca de agua.');
    }

    /**
     * CA13 (b): sin el permiso `article.index` y con `articulo_id` → error (no se lee la portada de un
     * artículo que la persona no puede ver).
     *
     * @test
     */
    public function ca13_sin_permiso_de_articulos_no_se_usa_la_portada_de_un_articulo()
    {
        $articulo = $this->articulo_con_portada_blanca('zz-m6 MALBEC SIN PERMISO');

        $empleado = $this->empleado(['sale.index']);

        list($conversation, $assistant) = $this->conversacion(AiMessage::CANAL_WHATSAPP, $empleado);
        $logo = $this->logo_del_dueno($conversation);

        $r = $this->herramienta($conversation, $assistant, 'poner_marca_de_agua', [
            'articulo_id'    => $articulo->id,
            'logo_imagen_id' => $logo->id,
        ], $empleado);

        $this->assertFalse(!empty($r['ok']), 'Sin article.index no se arma nada: ' . json_encode($r, JSON_UNESCAPED_UNICODE));
        $this->assertNotEmpty($r['error']);
    }

    // =====================================================================
    // CA14 — «quedó guardado como referencia» sin guardar nada
    // =====================================================================

    /**
     * CA14 (a): «Perfecto, quedó el logo guardado como referencia…» sin guardar_en_contexto ni cargas →
     * reintento con la nota de la anotación prometida.
     *
     * @test
     */
    public function ca14_guardado_como_referencia_sin_guardar_nada_se_reintenta()
    {
        $this->el_modelo_contesta([
            $this->end_turn(self::GUARDADO_COMO_REFERENCIA),
            $this->end_turn('Para la marca de agua necesito saber en qué esquina la querés.'),
        ]);

        list($conversation, $assistant) = $this->conversacion(AiMessage::CANAL_WHATSAPP, null, 'pendiente');

        $texto = (new AsistenteIaService())->responder($conversation, $assistant);

        $bodies = $this->bodies_enviados();

        $this->assertCount(2, $bodies, 'La respuesta que afirma el guardado y el único reintento.');
        $this->assertStringContainsString('decís que lo anotás', $this->ultimo_turno_como_texto($bodies[1]), 'El reintento lleva la nota de AnotacionPrometida.');
        $this->assertSame('Para la marca de agua necesito saber en qué esquina la querés.', $texto);
    }

    /**
     * CA14 (b): si el reintento insiste, el texto final no dice «guardado como referencia» y trae el AVISO.
     *
     * @test
     */
    public function ca14_si_insiste_se_saca_la_oracion_y_va_el_aviso()
    {
        $this->el_modelo_contesta([
            $this->end_turn(self::GUARDADO_COMO_REFERENCIA),
            $this->end_turn(self::GUARDADO_COMO_REFERENCIA),
        ]);

        list($conversation, $assistant) = $this->conversacion(AiMessage::CANAL_WHATSAPP, null, 'pendiente');

        $texto = (new AsistenteIaService())->responder($conversation, $assistant);

        $this->assertCount(2, $this->bodies_enviados());
        $this->assertStringNotContainsString('guardado como referencia', $texto);
        $this->assertStringContainsString(AnotacionPrometidaIaHelper::AVISO, $texto);
    }

    /**
     * CA14 (c): control — «Listo, quedó guardado el precio en $9.000» en un turno que armó una tarjeta no
     * dispara la guarda (2 llamadas: la herramienta y el cierre).
     *
     * @test
     */
    public function ca14_control_un_guardado_de_precio_con_una_tarjeta_no_dispara()
    {
        $articulo = Article::create(['name' => 'zz-m6 MALBEC PRECIO', 'user_id' => $this->comercio->id, 'status' => 'active', 'final_price' => 8000]);

        $this->el_modelo_contesta([
            $this->llama('proponer_edicion', ['entidad' => 'article', 'registro' => $articulo->id, 'cambios' => ['percentage_gain' => 25]]),
            $this->end_turn('Listo, quedó guardado el precio en $9.000.'),
        ]);

        list($conversation, $assistant) = $this->conversacion(AiMessage::CANAL_WHATSAPP, null, 'pendiente', 'Dejá el Malbec en $9.000');

        $texto = (new AsistenteIaService())->responder($conversation, $assistant);

        $this->assertSame(1, AiMessageAction::where('ai_conversation_id', $conversation->id)->count(), 'El fixture armó una tarjeta en el turno.');
        $this->assertCount(2, $this->bodies_enviados(), 'La herramienta y el cierre: sin reintento.');
        $this->assertSame('Listo, quedó guardado el precio en $9.000.', $texto);
    }

    // =====================================================================
    // CA15 — «no puedo cortar / superponer el logo» sin intentar
    // =====================================================================

    /**
     * CA15 (a): «No tengo forma de cortar solo esa parte…» sin herramientas de foto → reintento con una nota
     * que nombra `recortar_foto`.
     *
     * @test
     */
    public function ca15_no_tengo_forma_de_cortar_se_reintenta_con_recortar_foto()
    {
        $this->el_modelo_contesta([
            $this->end_turn('No tengo forma de cortar solo esa parte, la sumé tal cual.'),
            $this->end_turn('Listo, la recorto y te la muestro.'),
        ]);

        list($conversation, $assistant) = $this->conversacion(AiMessage::CANAL_WHATSAPP, null, 'pendiente', 'Cortale la parte de arriba a esa foto');

        $texto = (new AsistenteIaService())->responder($conversation, $assistant);

        $bodies = $this->bodies_enviados();

        $this->assertCount(2, $bodies, 'La respuesta que niega la capacidad y el único reintento.');
        $this->assertStringContainsString('recortar_foto', $this->ultimo_turno_como_texto($bodies[1]));
        $this->assertSame('Listo, la recorto y te la muestro.', $texto);
    }

    /**
     * CA15 (b): «No tengo una herramienta para superponer el logo como marca de agua» → reintento con una
     * nota que nombra `poner_marca_de_agua`.
     *
     * @test
     */
    public function ca15_no_puedo_superponer_el_logo_se_reintenta_con_poner_marca_de_agua()
    {
        $this->el_modelo_contesta([
            $this->end_turn('No tengo una herramienta para superponer el logo como marca de agua.'),
            $this->end_turn('Listo, te armo la foto con tu logo.'),
        ]);

        list($conversation, $assistant) = $this->conversacion(AiMessage::CANAL_WHATSAPP, null, 'pendiente');

        $texto = (new AsistenteIaService())->responder($conversation, $assistant);

        $bodies = $this->bodies_enviados();

        $this->assertCount(2, $bodies);
        $this->assertStringContainsString('poner_marca_de_agua', $this->ultimo_turno_como_texto($bodies[1]));
        $this->assertSame('Listo, te armo la foto con tu logo.', $texto);
    }

    /**
     * CA15 (c): control — si el turno ya llamó a `recortar_foto`, la guarda no dispara (2 llamadas: la
     * herramienta y el cierre).
     *
     * @test
     */
    public function ca15_si_el_turno_llamo_a_recortar_foto_no_hay_reintento()
    {
        $this->el_modelo_contesta([
            $this->llama('recortar_foto', ['arriba' => 20]),
            $this->end_turn('No tengo forma de cortar solo esa parte, la sumé tal cual.'),
        ]);

        list($conversation, $assistant) = $this->conversacion(AiMessage::CANAL_WHATSAPP, null, 'pendiente', 'Cortale la parte de arriba a esa foto');

        $texto = (new AsistenteIaService())->responder($conversation, $assistant);

        $this->assertCount(2, $this->bodies_enviados(), 'La herramienta y el cierre: sin reintento.');
        $this->assertSame('No tengo forma de cortar solo esa parte, la sumé tal cual.', $texto);
    }
}
