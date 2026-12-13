<?php

namespace Tests\Feature\ChatIa;

use App\Http\Controllers\Helpers\ApiUrlHelper;
use App\Http\Controllers\Helpers\asistente_ia\AsistenteImagenHelper;
use App\Models\AiConversation;
use App\Models\AiMessage;
use App\Models\AiMessageAction;
use App\Models\AiMessageImagen;
use App\Models\Article;
use App\Models\Image;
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
 * Misión asistente-diario-20261213, RONDA 2 (revisión 1): controles que se agregan sin tocar los tests de aceptación.
 *
 *  1. Las guardas de «no puedo» (CapacidadNegadaIaHelper) no reemplazan negativas VERDADERAS: sin objeto de foto, tras
 *     una herramienta de fotos existente o cuando la negación da un motivo, no disparan; y si el modelo insiste, el
 *     texto nunca promete «esto sí lo puedo hacer».
 *  2. «Quedó guardado como referencia» es la frase de M6; «la imagen quedó guardada…» tras una herramienta de fotos no.
 *  3. El logo grande se rechaza por memoria ANTES de abrirlo.
 *  4. La foto editada llega al historial y, en el turno siguiente, proponer_foto_articulo la prefiere al logo y a la original.
 *
 * 🔴 Sin red: Storage `local` falso y el modelo es un `Http::fake`. PHP 7.4.
 *
 * @group chat-ia
 */
class M8_Controles_de_la_ronda_2_Test extends TestCase
{
    use DatabaseTransactions;

    /** @var User */
    protected $comercio;

    /** @var array<int,string> Archivos sueltos de storage/app/public a borrar. */
    protected $archivos_a_limpiar = [];

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.deepseek.api_key'        => 'clave-deepseek-de-prueba-m8',
            'services.deepseek.model'          => 'deepseek-general-m8',
            'services.deepseek.model_agil'     => 'deepseek-flash-m8',
            'services.deepseek.model_profundo' => 'deepseek-pro-m8',
            'services.deepseek.model_vision'   => 'deepseek-vision-m8',
            'broadcasting.default'             => 'null',
        ]);

        Storage::fake('local');

        $this->comercio = User::create([
            'name'               => 'Vinoteca ronda 2 M8',
            'company_name'       => 'Vinoteca ronda 2 M8',
            'email'              => 'ronda2-m8-' . uniqid() . '@test.local',
            'password'           => Hash::make('secret'),
            'api_url'            => 'https://api-test.comerciocity.com',
            'agente_confianza'   => 'directo',
            'agente_proveedor'   => 'deepseek',
            'agente_pensamiento' => 'agil',
        ]);
    }

    protected function tearDown(): void
    {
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

    protected function conversacion($canal = AiMessage::CANAL_WHATSAPP, $estado = 'pendiente', $pedido = 'Hola')
    {
        $conversation = AiConversation::create(['user_id' => $this->comercio->id, 'auth_user_id' => $this->comercio->id]);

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

    /** Un mensaje más de la conversación. */
    protected function mensaje(AiConversation $conversation, $rol, $estado, $contenido = null)
    {
        return AiMessage::create([
            'ai_conversation_id'   => $conversation->id,
            'rol'                  => $rol,
            'contenido'            => $contenido,
            'estado'               => $estado,
            'canal'                => AiMessage::CANAL_WHATSAPP,
            'acciones_habilitadas' => true,
        ]);
    }

    /** Cuelga una foto lisa (webp) de un mensaje. */
    protected function foto_en(AiMessage $mensaje, $ancho, $alto, $color)
    {
        $binario = (string) (new ImageManager())->canvas($ancho, $alto, $color)->encode('webp', 90);
        $orden = (int) AiMessageImagen::where('ai_message_id', $mensaje->id)->max('orden') + 1;
        $path = 'asistente_imagenes/' . (int) $this->comercio->id . '/' . $mensaje->id . '/' . $orden . '.webp';
        Storage::disk('local')->put($path, $binario);

        return AiMessageImagen::create([
            'ai_message_id' => $mensaje->id,
            'user_id'       => (int) $this->comercio->id,
            'orden'         => $orden,
            'path'          => $path,
            'mime'          => 'image/webp',
            'bytes'         => strlen($binario),
        ]);
    }

    /** Un artículo, con portada local blanca de 400 × 400 si se pide. */
    protected function articulo($nombre, $con_portada = false)
    {
        $articulo = Article::create(['name' => $nombre, 'user_id' => $this->comercio->id, 'status' => 'active']);

        if ($con_portada) {

            $archivo = 'zzm8_portada_' . uniqid() . '.webp';
            file_put_contents(storage_path() . '/app/public/' . $archivo, (string) (new ImageManager())->canvas(400, 400, '#ffffff')->encode('webp', 95));
            $this->archivos_a_limpiar[] = $archivo;

            Image::create(['hosting_url' => ApiUrlHelper::storage($archivo), 'imageable_id' => (int) $articulo->id, 'imageable_type' => 'article']);
        }

        return $articulo;
    }

    protected function herramienta(AiConversation $conversation, AiMessage $assistant, $nombre, array $input)
    {
        $this->actingAs($this->comercio);

        $resultado = HerramientasDeCarga::ejecutar($nombre, $input, $conversation, $assistant);

        $this->assertFalse($resultado['is_error'], 'Falla técnica de ' . $nombre . ': ' . $resultado['content']);

        return json_decode($resultado['content'], true);
    }

    protected function end_turn($texto)
    {
        return ['model' => 'x', 'stop_reason' => 'end_turn', 'content' => [['type' => 'text', 'text' => $texto]], 'usage' => ['input_tokens' => 11, 'output_tokens' => 7]];
    }

    protected function llama($herramienta, array $input)
    {
        return ['model' => 'x', 'stop_reason' => 'tool_use', 'content' => [[
            'type' => 'tool_use', 'id' => 'toolu_m8_' . uniqid(), 'name' => $herramienta, 'input' => $input,
        ]], 'usage' => ['input_tokens' => 11, 'output_tokens' => 7]];
    }

    protected function el_modelo_contesta(array $respuestas)
    {
        $secuencia = Http::sequence()->whenEmpty(Http::response(['error' => ['type' => 'api_error', 'message' => 'la secuencia se agotó (M8)']], 500));

        foreach ($respuestas as $respuesta) {
            $secuencia->push($respuesta, 200);
        }

        Http::fake(['api.deepseek.com/*' => $secuencia, '*' => Http::response(['error' => 'host sin stub'], 500)]);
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

    /** Corre un turno de WhatsApp con las respuestas del modelo y devuelve [texto final, cantidad de pedidos al modelo]. */
    protected function turno(array $respuestas)
    {
        $this->el_modelo_contesta($respuestas);

        list($conversation, $assistant) = $this->conversacion();

        $texto = (new AsistenteIaService())->responder($conversation, $assistant);

        return [$texto, count($this->bodies_enviados())];
    }

    // =====================================================================
    // 1 — las guardas no reemplazan negativas verdaderas
    // =====================================================================

    /**
     * @return array<string,array{0:string}>
     */
    public function negativas_verdaderas_sin_herramienta()
    {
        return [
            'recordatorios de cobro'  => ['Desde acá no puedo mandar recordatorios de cobro a tus clientes.'],
            'comprobante por mail'    => ['No puedo enviar el comprobante por mail.'],
            'tope de adjuntos'        => ['No puedo mostrarte las fotos de los 40 artículos juntas: te mando las primeras 10.'],
            'más de 48 horas'         => ['No puedo adjuntar la foto de la factura… pasaron más de 48 horas desde que la mandaste.'],
        ];
    }

    /**
     * @dataProvider negativas_verdaderas_sin_herramienta
     * @test
     */
    public function una_negativa_verdadera_no_dispara_la_guarda_de_fotos($texto)
    {
        list($final, $pedidos) = $this->turno([$this->end_turn($texto)]);

        $this->assertSame(1, $pedidos, 'Sin reintento.');
        $this->assertSame($texto, $final, 'El texto queda intacto.');
    }

    /**
     * «No puedo mandarte la foto… porque no tiene ninguna cargada» tras mostrar_imagenes_de_articulos con sin_imagen.
     *
     * @test
     */
    public function la_negativa_con_el_motivo_de_sin_imagen_tras_mostrar_imagenes_no_dispara()
    {
        $articulo = $this->articulo('zz-m8 MALBEC RESERVA');
        $texto = 'No puedo mandarte la foto del Malbec Reserva porque no tiene ninguna cargada.';

        list($final, $pedidos) = $this->turno([
            $this->llama('mostrar_imagenes_de_articulos', ['articulo_ids' => [$articulo->id]]),
            $this->end_turn($texto),
        ]);

        $this->assertSame(2, $pedidos, 'La herramienta y el cierre: sin reintento.');
        $this->assertSame($texto, $final);
    }

    /**
     * Con cualquier herramienta de fotos existente en el turno la guarda no dispara.
     *
     * @test
     */
    public function tras_ajustar_foto_a_medida_la_negativa_no_se_reintenta()
    {
        $texto = 'No puedo mandarte la foto: no encontré ninguna en esta conversación.';

        list($final, $pedidos) = $this->turno([$this->llama('ajustar_foto_a_medida', ['ancho' => 500, 'alto' => 500]), $this->end_turn($texto)]);

        $this->assertSame(2, $pedidos);
        $this->assertSame($texto, $final);
    }

    /**
     * Si el modelo insiste con «no puedo recortar», el texto final nunca promete «esto sí lo puedo hacer».
     *
     * @test
     */
    public function si_insiste_el_texto_no_promete_algo_que_no_se_hizo()
    {
        $texto = 'No tengo forma de cortar solo esa parte, la sumé tal cual.';

        list($final, $pedidos) = $this->turno([$this->end_turn($texto), $this->end_turn($texto)]);

        $this->assertSame(2, $pedidos, 'La respuesta y el único reintento.');
        $this->assertStringNotContainsString('sí lo puedo hacer', $final);
        $this->assertStringNotContainsString('lo armo', $final);
    }

    // =====================================================================
    // 2 — «quedó guardado» acotado a la frase de M6
    // =====================================================================

    /**
     * @return array<string,array{0:string}>
     */
    public function guardados_verdaderos()
    {
        return [
            'archivo en la ficha' => ['El archivo quedó guardado en la ficha del cliente.'],
            'logo en configuración' => ['Tu logo quedó guardado en Configuración.'],
        ];
    }

    /**
     * @dataProvider guardados_verdaderos
     * @test
     */
    public function un_quedo_guardado_que_no_es_de_referencia_no_dispara($texto)
    {
        list($final, $pedidos) = $this->turno([$this->end_turn($texto)]);

        $this->assertSame(1, $pedidos);
        $this->assertSame($texto, $final);
    }

    /**
     * «La imagen quedó guardada como imagen 512» después de recortar_foto no dispara.
     *
     * @test
     */
    public function la_imagen_guardada_tras_recortar_foto_no_dispara()
    {
        $texto = 'Listo, la imagen quedó guardada como imagen 512, te la mando adjunta.';

        list($final, $pedidos) = $this->turno([$this->llama('recortar_foto', ['arriba' => 20]), $this->end_turn($texto)]);

        $this->assertSame(2, $pedidos);
        $this->assertSame($texto, $final);
    }

    // =====================================================================
    // 3 — el logo también se mide antes de abrirlo
    // =====================================================================

    /**
     * Un logo enorme se rechaza por memoria con un error claro y sin abrirlo (sin fatal).
     *
     * @test
     */
    public function un_logo_enorme_se_rechaza_por_memoria_antes_de_abrirlo()
    {
        $articulo = $this->articulo('zz-m8 CON PORTADA', true);

        list($conversation, $assistant) = $this->conversacion(AiMessage::CANAL_WHATSAPP, 'listo');
        $logo = $this->foto_en($this->mensaje($conversation, 'user', 'listo', 'Mi logo'), 3000, 3000, '#000000');

        $limite_antes = ini_get('memory_limit');

        try {

            ini_set('memory_limit', (string) (memory_get_usage(true) + 40 * 1024 * 1024));

            $r = $this->herramienta($conversation, $assistant, 'poner_marca_de_agua', ['articulo_id' => $articulo->id, 'logo_imagen_id' => $logo->id]);

        } finally {

            ini_set('memory_limit', $limite_antes);
        }

        $this->assertFalse(!empty($r['ok']), json_encode($r, JSON_UNESCAPED_UNICODE));
        $this->assertStringContainsString('logo', mb_strtolower((string) $r['error']));
        $this->assertSame(0, AiMessageImagen::where('ai_message_id', $assistant->id)->count(), 'No se guardó ninguna foto nueva.');
    }

    // =====================================================================
    // 4 — la foto editada en el turno siguiente
    // =====================================================================

    /**
     * Turno 1: marca de agua sin tarjeta. Turno 2: «perfecto, ponésela al barril» → la tarjeta lleva la foto con la marca
     * (ni el logo ni la original), y el historial del modelo trae el imagen_id de la foto que armó el asistente. Con
     * `directo` tampoco se pone el logo.
     *
     * @test
     */
    public function el_turno_siguiente_a_una_marca_de_agua_propone_la_foto_editada_y_no_el_logo()
    {
        $base = $this->articulo('zz-m8 MALBEC', true);
        $barril = $this->articulo('zz-m8 BARRIL');

        list($conversation, $asistente_1) = $this->conversacion(AiMessage::CANAL_WHATSAPP, 'listo');
        $logo = $this->foto_en($this->mensaje($conversation, 'user', 'listo', 'Este es mi logo'), 80, 80, '#000000');

        $r = $this->herramienta($conversation, $asistente_1, 'poner_marca_de_agua', ['articulo_id' => $base->id, 'logo_imagen_id' => $logo->id]);
        $this->assertTrue(!empty($r['ok']), json_encode($r, JSON_UNESCAPED_UNICODE));

        $asistente_1->contenido = 'Así queda con tu logo.';
        $asistente_1->save();

        // Turno 2.
        $this->mensaje($conversation, 'user', 'listo', 'Perfecto, ponésela al barril');
        $asistente_2 = $this->mensaje($conversation, 'assistant', 'pendiente');

        // Varias respuestas: el historial con fotos puede sumar una llamada de lectura antes de la del turno.
        $this->el_modelo_contesta([$this->end_turn('Listo.'), $this->end_turn('Listo.'), $this->end_turn('Listo.')]);
        (new AsistenteIaService())->responder($conversation, $asistente_2);

        $cuerpos = json_encode($this->bodies_enviados(), JSON_UNESCAPED_UNICODE);
        $this->assertStringContainsString('imagen_id ' . $r['imagen_id'], $cuerpos, 'El historial dice el imagen_id de la foto que armó el asistente.');

        $t = $this->herramienta($conversation, $asistente_2, 'proponer_foto_articulo', ['articulo_id' => $barril->id]);
        $this->assertTrue(!empty($t['ok']), json_encode($t, JSON_UNESCAPED_UNICODE));

        $accion = AiMessageAction::findOrFail($t['tarjeta_id']);
        $this->assertSame((int) $r['imagen_id'], (int) $accion->datos['imagen_id'], 'La tarjeta lleva la foto con la marca de agua.');
        $this->assertNotSame((int) $logo->id, (int) $accion->datos['imagen_id']);
        $this->assertSame('propuesta', $accion->estado, 'Una foto armada por el asistente espera el sí, también en modo directo.');
    }

    /**
     * Lo mismo con un recorte: el turno siguiente toma la foto recortada y no la original del dueño.
     *
     * @test
     */
    public function el_turno_siguiente_a_un_recorte_propone_la_foto_recortada_y_no_la_original()
    {
        $barril = $this->articulo('zz-m8 BARRIL 2');

        list($conversation, $asistente_1) = $this->conversacion(AiMessage::CANAL_WHATSAPP, 'listo');
        $original = $this->foto_en($this->mensaje($conversation, 'user', 'listo', 'Recortala'), 300, 400, '#0000cc');

        $r = $this->herramienta($conversation, $asistente_1, 'recortar_foto', ['arriba' => 20]);
        $this->assertTrue(!empty($r['ok']), json_encode($r, JSON_UNESCAPED_UNICODE));

        $this->mensaje($conversation, 'user', 'listo', 'Perfecto, ponésela al barril');
        $asistente_2 = $this->mensaje($conversation, 'assistant', 'pendiente');

        $t = $this->herramienta($conversation, $asistente_2, 'proponer_foto_articulo', ['articulo_id' => $barril->id]);
        $this->assertTrue(!empty($t['ok']), json_encode($t, JSON_UNESCAPED_UNICODE));

        $accion = AiMessageAction::findOrFail($t['tarjeta_id']);
        $this->assertSame((int) $r['imagen_id'], (int) $accion->datos['imagen_id']);
        $this->assertNotSame((int) $original->id, (int) $accion->datos['imagen_id']);
    }

    /**
     * Si la persona manda una foto NUEVA después de la edición, esa gana (la más nueva).
     *
     * @test
     */
    public function una_foto_nueva_de_la_persona_gana_a_la_editada_mas_vieja()
    {
        $barril = $this->articulo('zz-m8 BARRIL 3');

        list($conversation, $asistente_1) = $this->conversacion(AiMessage::CANAL_WHATSAPP, 'listo');
        $this->foto_en($this->mensaje($conversation, 'user', 'listo', 'Recortala'), 300, 400, '#0000cc');

        $r = $this->herramienta($conversation, $asistente_1, 'recortar_foto', ['arriba' => 20]);

        $nueva = $this->foto_en($this->mensaje($conversation, 'user', 'listo', 'Mejor ponele esta'), 120, 120, '#00cc00');
        $asistente_2 = $this->mensaje($conversation, 'assistant', 'pendiente');

        $t = $this->herramienta($conversation, $asistente_2, 'proponer_foto_articulo', ['articulo_id' => $barril->id]);

        $this->assertSame((int) $nueva->id, (int) AiMessageAction::findOrFail($t['tarjeta_id'])->datos['imagen_id']);
        $this->assertNotSame((int) $r['imagen_id'], (int) $nueva->id);
    }

    /**
     * Revisión 2: recortar NO consume la original. Después del recorte se puede volver a ella por su imagen_id.
     *
     * @test
     */
    public function despues_de_recortar_la_original_sigue_disponible_por_su_imagen_id()
    {
        $barril = $this->articulo('zz-m8 BARRIL 4');

        list($conversation, $asistente_1) = $this->conversacion(AiMessage::CANAL_WHATSAPP, 'listo');
        $original = $this->foto_en($this->mensaje($conversation, 'user', 'listo', 'Recortala'), 300, 400, '#0000cc');

        $this->herramienta($conversation, $asistente_1, 'recortar_foto', ['arriba' => 20]);

        $this->assertNull($original->fresh()->gestionada_at, 'Recortar no marca la original como usada.');

        $this->mensaje($conversation, 'user', 'listo', 'No, poné la original');
        $asistente_2 = $this->mensaje($conversation, 'assistant', 'pendiente');

        $t = $this->herramienta($conversation, $asistente_2, 'proponer_foto_articulo', ['articulo_id' => $barril->id, 'imagen_id' => $original->id]);

        $this->assertTrue(!empty($t['ok']), json_encode($t, JSON_UNESCAPED_UNICODE));
        $this->assertSame((int) $original->id, (int) AiMessageAction::findOrFail($t['tarjeta_id'])->datos['imagen_id']);
    }

    /**
     * Revisión 2: una tarjeta de foto pendiente con la foto del dueño se puede confirmar aunque después se la haya recortado.
     *
     * @test
     */
    public function la_tarjeta_pendiente_con_la_original_se_confirma_despues_de_recortarla()
    {
        User::where('id', $this->comercio->id)->update(['agente_confianza' => 'cauteloso']);
        $this->comercio = User::find($this->comercio->id);

        $barril = $this->articulo('zz-m8 BARRIL 5');

        list($conversation, $asistente_1) = $this->conversacion(AiMessage::CANAL_WHATSAPP, 'pendiente');
        $original = $this->foto_en($this->mensaje($conversation, 'user', 'listo', 'Ponésela al barril'), 300, 400, '#0000cc');

        $tarjeta = $this->herramienta($conversation, $asistente_1, 'proponer_foto_articulo', ['articulo_id' => $barril->id, 'imagen_id' => $original->id]);
        $this->assertTrue(!empty($tarjeta['ok']), json_encode($tarjeta, JSON_UNESCAPED_UNICODE));
        $this->assertSame('propuesta', AiMessageAction::findOrFail($tarjeta['tarjeta_id'])->estado);

        $recorte = $this->herramienta($conversation, $asistente_1, 'recortar_foto', ['imagen_id' => $original->id, 'arriba' => 20]);
        $this->assertTrue(!empty($recorte['ok']), json_encode($recorte, JSON_UNESCAPED_UNICODE));

        // La tarjeta se confirma cuando el mensaje que la armó ya está listo.
        $asistente_1->contenido = 'Te dejé la tarjeta para confirmar.';
        $asistente_1->estado = 'listo';
        $asistente_1->save();

        $this->actingAs($this->comercio);

        $resultado = \App\Http\Controllers\Helpers\asistente_ia\EjecutorAccionesIaHelper::confirmar($conversation, (int) $tarjeta['tarjeta_id'], $this->comercio, function () {
            return 1;
        });

        $this->assertSame(200, $resultado['status'], json_encode($resultado, JSON_UNESCAPED_UNICODE));
    }
}
