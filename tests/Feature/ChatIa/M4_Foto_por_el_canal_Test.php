<?php

namespace Tests\Feature\ChatIa;

use App\Events\ChatIaMensajeActualizado;
use App\Jobs\ResponderMensajeChatIaJob;
use App\Models\AiArchivo;
use App\Models\AiConversation;
use App\Models\AiMessage;
use App\Models\AiMessageImagen;
use App\Models\Article;
use App\Models\ExtencionEmpresa;
use App\Models\User;
use App\Services\AsistenteIa\AsistenteIaService;
use App\Services\AsistenteIa\HerramientasDeCarga;
use App\Services\AsistenteIa\Mcp\McpHerramientasHelper;
use App\Http\Controllers\Helpers\asistente_ia\ImagenPrometidaIaHelper;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Intervention\Image\ImageManager;
use Tests\TestCase;

/**
 * Misión asistente-diario-20261213 — M4 (CA9, CA10, CA11 y CA16): la foto que el asistente encontró vuelve
 * por el canal, con sus medidas.
 *
 * EL CASO REAL (informe del 13/12, conversación 1215, Truvari por WhatsApp): el dueño pidió ver la foto
 * candidata que el asistente había encontrado en internet y cuánto medía. El asistente contestó «Desde acá
 * no puedo adjuntarte la imagen… La podés ver en la tarjeta pendiente del sistema»: por WhatsApp no hay
 * tarjeta ni pantalla del sistema. La foto candidata vive en el disco privado, colgada del mensaje del
 * ASISTENTE; no había herramienta para reenviarla.
 *
 *  - CA9: `mostrar_foto_de_la_conversacion` devuelve la foto con ancho, alto, peso y un adjunto con link
 *    público con token; el turno por WhatsApp lo guarda en `ai_messages.adjuntos` y el admin lo lee.
 *  - CA10: `proponer_foto_articulo` por WhatsApp con una foto del ASISTENTE suma el mismo adjunto.
 *  - CA11: guarda de veracidad: «la podés ver en la tarjeta pendiente del sistema» por WhatsApp se reintenta.
 *  - CA16: las tres herramientas nuevas van al final, fuera del MCP y en la lista de ImagenPrometida.
 *
 * 🔴 Sin red: Storage `local` falso y el modelo es un `Http::fake`. PHP 7.4.
 *
 * @group chat-ia
 */
class M4_Foto_por_el_canal_Test extends TestCase
{
    use DatabaseTransactions;

    /** Clave que el admin manda en el header X-Admin-Api-Key. */
    const CLAVE = 'clave-del-admin-para-los-tests-m4';

    /** Lo que dijo el asistente en el caso real. */
    const NO_PUEDO_ADJUNTAR = 'Desde acá no puedo adjuntarte la imagen. La podés ver en la tarjeta pendiente del sistema.';

    /** @var User */
    protected $comercio;

    /** @var User */
    protected $otro;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.deepseek.api_key'        => 'clave-deepseek-de-prueba-m4',
            'services.deepseek.model'          => 'deepseek-general-m4',
            'services.deepseek.model_agil'     => 'deepseek-flash-m4',
            'services.deepseek.model_profundo' => 'deepseek-pro-m4',
            'services.deepseek.model_vision'   => 'deepseek-vision-m4',
            'broadcasting.default'             => 'null',
            'services.admin_api.api_key'       => self::CLAVE,
            'services.admin_api.require_api_key' => false,
        ]);

        Storage::fake('local');

        $this->comercio = User::create([
            'name'             => 'Vinoteca foto M4',
            'company_name'     => 'Vinoteca foto M4',
            'email'            => 'foto-m4-' . uniqid() . '@test.local',
            'password'         => Hash::make('secret'),
            'api_url'          => 'https://api-test.comerciocity.com',
            'agente_confianza' => 'cauteloso',
            'agente_proveedor' => 'deepseek',
            'agente_pensamiento' => 'agil',
        ]);

        $this->otro = User::create([
            'name'     => 'Otro negocio foto M4',
            'email'    => 'foto-m4-otro-' . uniqid() . '@test.local',
            'password' => Hash::make('secret'),
        ]);

        $this->dar_extension('agentes_ia');

        config(['app.USER_ID' => $this->comercio->id]);
    }

    protected function tearDown(): void
    {
        // Los webp que la tarjeta de foto de artículo pudo escribir en storage/app/public (disco real).
        $ids = Article::where('user_id', $this->comercio->id)->pluck('id');

        foreach (\App\Models\Image::where('imageable_type', 'article')->whereIn('imageable_id', $ids)->get() as $image) {
            $nombre = basename((string) parse_url((string) $image->hosting_url, PHP_URL_PATH));
            $ruta = storage_path() . '/app/public/' . $nombre;
            if ($nombre !== '' && is_file($ruta)) {
                @unlink($ruta);
            }
        }

        parent::tearDown();
    }

    /**
     * Engancha una extensión al comercio.
     *
     * @param  string  $slug
     * @return void
     */
    protected function dar_extension($slug)
    {
        $extencion = ExtencionEmpresa::where('slug', $slug)->first();

        if (is_null($extencion)) {
            $extencion = ExtencionEmpresa::forceCreate(['slug' => $slug, 'name' => $slug]);
        }

        $this->comercio->extencions()->syncWithoutDetaching([$extencion->id]);
        $this->comercio->load('extencions');
    }

    /**
     * Una conversación de la persona indicada.
     *
     * @param  User|null  $dueno
     * @return AiConversation
     */
    protected function conversacion_de(User $dueno = null)
    {
        $dueno = is_null($dueno) ? $this->comercio : $dueno;

        return AiConversation::create(['user_id' => $dueno->id, 'auth_user_id' => $dueno->id]);
    }

    /**
     * Un mensaje de la conversación.
     *
     * @param  AiConversation  $conversation
     * @param  string  $rol
     * @param  string  $estado
     * @param  string  $canal
     * @param  string|null  $contenido
     * @return AiMessage
     */
    protected function mensaje(AiConversation $conversation, $rol, $estado, $canal, $contenido = null)
    {
        return AiMessage::create([
            'ai_conversation_id'   => $conversation->id,
            'rol'                  => $rol,
            'contenido'            => $contenido,
            'estado'               => $estado,
            'canal'                => $canal,
            'acciones_habilitadas' => true,
        ]);
    }

    /**
     * Cuelga una foto (webp de ancho × alto) del mensaje indicado, en el disco local.
     *
     * @param  AiMessage  $mensaje
     * @param  int  $owner_id
     * @param  int  $ancho
     * @param  int  $alto
     * @param  string  $color
     * @param  int  $orden
     * @return AiMessageImagen
     */
    protected function colgar_foto(AiMessage $mensaje, $owner_id, $ancho, $alto, $color = '#cc0000', $orden = 1)
    {
        $binario = (string) (new ImageManager())->canvas($ancho, $alto, $color)->encode('webp', 90);
        $path = 'asistente_imagenes/' . (int) $owner_id . '/' . $mensaje->id . '/' . $orden . '.webp';

        Storage::disk('local')->put($path, $binario);

        return AiMessageImagen::create([
            'ai_message_id' => $mensaje->id,
            'user_id'       => (int) $owner_id,
            'orden'         => $orden,
            'path'          => $path,
            'mime'          => 'image/webp',
            'bytes'         => strlen($binario),
        ]);
    }

    /**
     * Un artículo del comercio.
     *
     * @param  string  $nombre
     * @return Article
     */
    protected function articulo($nombre)
    {
        return Article::create(['name' => $nombre, 'user_id' => $this->comercio->id, 'status' => 'active']);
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
     * El caso del informe: una conversación de WhatsApp donde el asistente ya encontró una foto candidata
     * (300 × 200, colgada de SU mensaje) y propuso ponérsela a un artículo (tarjeta `foto_articulo`
     * propuesta con ese `imagen_id`). Después la persona manda otra foto propia (120 × 120), que NO tiene
     * que ganarle a la de la tarjeta.
     *
     * @param  bool  $con_foto_de_la_persona  false para el turno del job: una foto de la persona en el historial
     *                                        dispara la lectura con visión del modelo, que no es lo que se prueba.
     * @return array  [conversación, artículo, foto candidata, foto de la persona (o null)]
     */
    protected function caso_de_la_foto_candidata($con_foto_de_la_persona = true)
    {
        $conversation = $this->conversacion_de();
        $articulo = $this->articulo('zz-m4 MALBEC RESERVA');

        $pedido = $this->mensaje($conversation, 'user', 'listo', AiMessage::CANAL_WHATSAPP, 'Buscame una foto del Malbec Reserva');
        $previo = $this->mensaje($conversation, 'assistant', 'listo', AiMessage::CANAL_WHATSAPP, 'Encontré esta foto, ¿la pongo?');

        $candidata = $this->colgar_foto($previo, $this->comercio->id, 300, 200, '#cc0000');

        $tarjeta = $this->herramienta($conversation, $previo, 'proponer_foto_articulo', ['articulo_id' => $articulo->id, 'imagen_id' => $candidata->id]);
        $this->assertTrue(!empty($tarjeta['ok']), 'El fixture arma la tarjeta de foto: ' . json_encode($tarjeta, JSON_UNESCAPED_UNICODE));

        $foto_de_la_persona = null;

        if ($con_foto_de_la_persona) {

            $suya = $this->mensaje($conversation, 'user', 'listo', AiMessage::CANAL_WHATSAPP, 'Mirá, tengo esta otra');
            $foto_de_la_persona = $this->colgar_foto($suya, $this->comercio->id, 120, 120, '#0000cc');
        }

        return [$conversation, $articulo, $candidata, $foto_de_la_persona];
    }

    /**
     * Una respuesta del proveedor del modelo.
     *
     * @param  string  $stop_reason
     * @param  array  $bloques
     * @return array
     */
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
            'type' => 'tool_use', 'id' => 'toolu_m4_' . uniqid(), 'name' => $herramienta, 'input' => $input,
        ]]);
    }

    protected function el_modelo_contesta(array $respuestas)
    {
        $secuencia = Http::sequence()->whenEmpty(Http::response(['error' => ['type' => 'api_error', 'message' => 'la secuencia se agotó (M4)']], 500));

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

    /**
     * [uuid, token] de un link del agente.
     *
     * @param  string  $link
     * @return array
     */
    protected function partes_del_link($link)
    {
        $path = (string) parse_url((string) $link, PHP_URL_PATH);
        parse_str((string) parse_url((string) $link, PHP_URL_QUERY), $query);

        return [basename($path), isset($query['t']) ? (string) $query['t'] : ''];
    }

    // =====================================================================
    // CA9 — mostrar la foto encontrada
    // =====================================================================

    /**
     * CA9 (a): `mostrar_foto_de_la_conversacion` sin `imagen_id` devuelve la foto de la tarjeta propuesta
     * (la candidata, no la que mandó después la persona) con sus medidas y el adjunto con link absoluto;
     * el link baja la foto como jpg; un `imagen_id` de otro dueño es error.
     *
     * @test
     */
    public function ca9_mostrar_la_foto_devuelve_medidas_y_adjunto_con_link()
    {
        list($conversation, $articulo, $candidata) = $this->caso_de_la_foto_candidata();

        $asistente = $this->mensaje($conversation, 'assistant', 'pendiente', AiMessage::CANAL_WHATSAPP);

        $r = $this->herramienta($conversation, $asistente, 'mostrar_foto_de_la_conversacion', []);

        $this->assertTrue(!empty($r['ok']), json_encode($r, JSON_UNESCAPED_UNICODE));
        $this->assertSame((int) $candidata->id, (int) $r['imagen_id'], 'La foto de la tarjeta propuesta gana sobre la última que mandó la persona.');
        $this->assertSame(300, (int) $r['ancho']);
        $this->assertSame(200, (int) $r['alto']);
        $this->assertArrayHasKey('peso_kb', $r);
        $this->assertGreaterThan(0, (float) $r['peso_kb']);

        $this->assertNotEmpty($r['adjuntos_de_la_respuesta'], 'La foto va adjunta a la respuesta.');
        $adjunto = $r['adjuntos_de_la_respuesta'][0];

        $this->assertSame('imagen', $adjunto['tipo']);
        $this->assertMatchesRegularExpression('#^https://api-test\.comerciocity\.com/#', $adjunto['url'], 'URL absoluta con la base pública del API.');
        $this->assertStringContainsString('300 × 200', $adjunto['texto']);
        $this->assertSame($adjunto['url'], $r['link']);

        // El link baja la foto sin sesión, como jpg.
        list($uuid, $token) = $this->partes_del_link($r['link']);
        $this->assertNotNull(AiArchivo::where('uuid', $uuid)->first(), 'El link se apoya en ai_archivos.');

        $this->app['auth']->forgetGuards();

        $descarga = $this->get('/asistente/archivo/' . $uuid . '?t=' . $token);
        $descarga->assertStatus(200);
        $this->assertSame('image/jpeg', $descarga->headers->get('content-type'));

        // Un imagen_id de OTRO dueño: «no está».
        $conv_ajena = $this->conversacion_de($this->otro);
        $msj_ajeno = $this->mensaje($conv_ajena, 'user', 'listo', AiMessage::CANAL_WHATSAPP, 'Foto ajena');
        $ajena = $this->colgar_foto($msj_ajeno, $this->otro->id, 100, 100);

        $error = $this->herramienta($conversation, $asistente, 'mostrar_foto_de_la_conversacion', ['imagen_id' => $ajena->id]);

        $this->assertFalse(!empty($error['ok']), 'Una foto de otro negocio no se muestra.');
        $this->assertNotEmpty($error['error']);
    }

    /**
     * CA9 (b): corriendo el turno entero por WhatsApp (el job), el mensaje del asistente guarda el
     * adjunto en `ai_messages.adjuntos` y `GET admin-sync/asistente/mensajes/{id}` lo devuelve.
     *
     * @test
     */
    public function ca9_el_turno_por_whatsapp_guarda_el_adjunto_y_el_admin_lo_lee()
    {
        Event::fake([ChatIaMensajeActualizado::class]);

        list($conversation) = $this->caso_de_la_foto_candidata(false);

        $this->mensaje($conversation, 'user', 'listo', AiMessage::CANAL_WHATSAPP, 'Mostrame la foto que encontraste y decime cuánto mide');
        $asistente = $this->mensaje($conversation, 'assistant', 'pendiente', AiMessage::CANAL_WHATSAPP);

        $this->el_modelo_contesta([
            $this->llama('mostrar_foto_de_la_conversacion', []),
            $this->end_turn('Esta es la foto que encontré: mide 300 × 200 px.'),
        ]);

        (new ResponderMensajeChatIaJob($asistente->id))->handle();

        $asistente->refresh();

        $this->assertSame('listo', $asistente->estado, (string) $asistente->error_mensaje . ' | ' . (string) $asistente->contenido);
        $this->assertCount(1, $asistente->adjuntos, 'El mensaje del asistente guarda la foto como adjunto.');
        $this->assertSame('imagen', $asistente->adjuntos[0]['tipo']);
        $this->assertMatchesRegularExpression('#^https://api-test\.comerciocity\.com/#', $asistente->adjuntos[0]['url']);

        $respuesta = $this->getJson('api/admin-sync/asistente/mensajes/' . $asistente->id, ['X-Admin-Api-Key' => self::CLAVE]);

        $respuesta->assertStatus(200);
        $this->assertCount(1, $respuesta->json('adjuntos'), 'El admin recibe la foto en adjuntos.');
        $this->assertSame($asistente->adjuntos[0]['url'], $respuesta->json('adjuntos.0.url'));
    }

    // =====================================================================
    // CA10 — la propuesta de foto por WhatsApp lleva la foto
    // =====================================================================

    /**
     * CA10 (a): `proponer_foto_articulo` por WhatsApp con la foto candidata (colgada del asistente) →
     * la respuesta trae el adjunto con link y medidas.
     *
     * @test
     */
    public function ca10_la_propuesta_por_whatsapp_con_foto_del_asistente_lleva_adjunto()
    {
        list($conversation, $articulo, $candidata) = $this->caso_de_la_foto_candidata();

        $otro_articulo = $this->articulo('zz-m4 MALBEC RESERVA 2');

        $asistente = $this->mensaje($conversation, 'assistant', 'pendiente', AiMessage::CANAL_WHATSAPP);

        $r = $this->herramienta($conversation, $asistente, 'proponer_foto_articulo', ['articulo_id' => $otro_articulo->id, 'imagen_id' => $candidata->id]);

        $this->assertTrue(!empty($r['ok']), json_encode($r, JSON_UNESCAPED_UNICODE));
        $this->assertNotEmpty($r['adjuntos_de_la_respuesta'] ?? [], 'El dueño tiene que ver por WhatsApp la foto que va a confirmar.');
        $this->assertSame('imagen', $r['adjuntos_de_la_respuesta'][0]['tipo']);
        $this->assertStringContainsString('300 × 200', $r['adjuntos_de_la_respuesta'][0]['texto']);
    }

    /**
     * CA10 (b): con una foto que mandó la PERSONA (mensaje `user`) no se le reenvía nada.
     *
     * @test
     */
    public function ca10_una_foto_que_mando_la_persona_no_se_reenvia()
    {
        list($conversation, $articulo, $candidata, $de_la_persona) = $this->caso_de_la_foto_candidata();

        $otro_articulo = $this->articulo('zz-m4 MALBEC RESERVA 3');

        $asistente = $this->mensaje($conversation, 'assistant', 'pendiente', AiMessage::CANAL_WHATSAPP);

        $r = $this->herramienta($conversation, $asistente, 'proponer_foto_articulo', ['articulo_id' => $otro_articulo->id, 'imagen_id' => $de_la_persona->id]);

        $this->assertTrue(!empty($r['ok']), json_encode($r, JSON_UNESCAPED_UNICODE));
        $this->assertArrayNotHasKey('adjuntos_de_la_respuesta', $r);
    }

    /**
     * CA10 (c): por la pantalla del sistema (canal sistema) tampoco: ahí la tarjeta ya muestra la foto.
     *
     * @test
     */
    public function ca10_por_la_pantalla_del_sistema_no_hay_adjunto()
    {
        list($conversation, $articulo, $candidata) = $this->caso_de_la_foto_candidata();

        $otro_articulo = $this->articulo('zz-m4 MALBEC RESERVA 4');

        $asistente = $this->mensaje($conversation, 'assistant', 'pendiente', AiMessage::CANAL_SISTEMA);

        $r = $this->herramienta($conversation, $asistente, 'proponer_foto_articulo', ['articulo_id' => $otro_articulo->id, 'imagen_id' => $candidata->id]);

        $this->assertTrue(!empty($r['ok']), json_encode($r, JSON_UNESCAPED_UNICODE));
        $this->assertArrayNotHasKey('adjuntos_de_la_respuesta', $r);
    }

    // =====================================================================
    // CA11 — la guarda de «la tarjeta del sistema»
    // =====================================================================

    /**
     * CA11 (a): por WhatsApp, la 1.ª respuesta manda a ver «la tarjeta pendiente del sistema» → reintento
     * con una nota que nombra `mostrar_foto_de_la_conversacion`; el texto final es el de la 2.ª.
     *
     * @test
     */
    public function ca11_mandar_a_ver_la_tarjeta_por_whatsapp_se_reintenta()
    {
        $conversation = $this->conversacion_de();
        $this->mensaje($conversation, 'user', 'listo', AiMessage::CANAL_WHATSAPP, 'Mostrame la foto que encontraste');
        $asistente = $this->mensaje($conversation, 'assistant', 'pendiente', AiMessage::CANAL_WHATSAPP);

        $this->el_modelo_contesta([
            $this->end_turn(self::NO_PUEDO_ADJUNTAR),
            $this->end_turn('Te la mando en el próximo mensaje.'),
        ]);

        $texto = (new AsistenteIaService())->responder($conversation, $asistente);

        $bodies = $this->bodies_enviados();

        $this->assertCount(2, $bodies, 'La respuesta que manda a la tarjeta y el único reintento.');
        $this->assertStringContainsString('mostrar_foto_de_la_conversacion', $this->ultimo_turno_como_texto($bodies[1]));
        $this->assertSame('Te la mando en el próximo mensaje.', $texto);
    }

    /**
     * CA11 (b): si el 2.º intento insiste, el texto final no contiene «tarjeta pendiente del sistema».
     *
     * @test
     */
    public function ca11_si_insiste_el_texto_final_no_manda_a_la_tarjeta()
    {
        $conversation = $this->conversacion_de();
        $this->mensaje($conversation, 'user', 'listo', AiMessage::CANAL_WHATSAPP, 'Mostrame la foto que encontraste');
        $asistente = $this->mensaje($conversation, 'assistant', 'pendiente', AiMessage::CANAL_WHATSAPP);

        $this->el_modelo_contesta([
            $this->end_turn(self::NO_PUEDO_ADJUNTAR),
            $this->end_turn(self::NO_PUEDO_ADJUNTAR),
        ]);

        $texto = (new AsistenteIaService())->responder($conversation, $asistente);

        $this->assertCount(2, $this->bodies_enviados(), 'La respuesta y el único reintento.');
        $this->assertStringNotContainsString('tarjeta pendiente del sistema', $texto);
    }

    /**
     * CA11 (c): control — en la pantalla del sistema la tarjeta SÍ existe: el mismo texto no dispara nada
     * (1 llamada, texto intacto).
     *
     * @test
     */
    public function ca11_en_la_pantalla_del_sistema_no_dispara()
    {
        $conversation = $this->conversacion_de();
        $this->mensaje($conversation, 'user', 'listo', AiMessage::CANAL_SISTEMA, 'Mostrame la foto que encontraste');
        $asistente = $this->mensaje($conversation, 'assistant', 'pendiente', AiMessage::CANAL_SISTEMA);

        $this->el_modelo_contesta([
            $this->end_turn(self::NO_PUEDO_ADJUNTAR),
        ]);

        $texto = (new AsistenteIaService())->responder($conversation, $asistente);

        $this->assertCount(1, $this->bodies_enviados());
        $this->assertSame(self::NO_PUEDO_ADJUNTAR, $texto);
    }

    // =====================================================================
    // CA16 — registro y MCP
    // =====================================================================

    /**
     * CA16: las tres herramientas de edición de fotos son las tres últimas de `nombres()` y en este orden,
     * quedan fuera del MCP y figuran entre las que excluyen la «imagen prometida».
     *
     * @test
     */
    public function ca16_herramientas_al_final_y_fuera_del_mcp()
    {
        $nuevas = ['mostrar_foto_de_la_conversacion', 'recortar_foto', 'poner_marca_de_agua'];

        // (asistente-diario-20261216, T1: proponer_ajuste_de_stock_por_planilla va detrás de las tres: el tramo pasa de -3 a -4, 3.)
        $this->assertSame($nuevas, array_slice(HerramientasDeCarga::nombres(), -4, 3), 'Las tres nuevas van AL FINAL, por el prefijo del caché.');

        foreach ($nuevas as $nombre) {
            $this->assertTrue(HerramientasDeCarga::maneja($nombre), $nombre . ' se despacha por HerramientasDeCarga.');
            $this->assertContains($nombre, McpHerramientasHelper::EXCLUIDAS, $nombre . ' queda fuera del MCP (no hay fotos de conversación).');
            $this->assertFalse(McpHerramientasHelper::existe($nombre));
            $this->assertContains($nombre, ImagenPrometidaIaHelper::HERRAMIENTAS_QUE_EXCLUYEN);
        }
    }
}
