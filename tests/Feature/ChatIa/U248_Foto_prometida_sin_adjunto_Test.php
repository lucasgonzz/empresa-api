<?php

namespace Tests\Feature\ChatIa;

use App\Http\Controllers\Helpers\asistente_ia\FotoPrometidaIaHelper;
use App\Models\AiConversation;
use App\Models\AiMessage;
use App\Models\Article;
use App\Models\Image;
use App\Models\User;
use App\Services\AsistenteIa\AsistenteIaService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Misión asistente-diario-20261205, unidad U10 (problema F12, media) — «Ahí va la foto» sin foto adjunta.
 *
 * 🔴 EL CASO REAL (San Blas, conversaciones 67-68 del 04/12/2026, por WhatsApp): la persona pidió la foto de un artículo y
 * el asistente contestó «Ahí va la foto del Nataclor.» sin llamar a `mostrar_imagenes_de_articulos`: no se adjuntó
 * ninguna imagen y la persona se quedó esperando. La foto de un artículo sale sólo si el turno llama a esa herramienta, y
 * ninguna guarda de veracidad miraba esta promesa (`ImagenPrometidaIaHelper` es sólo para `pedir_imagen`, y excluye a
 * propósito «foto del artículo»).
 *
 * Lo que se arregla: una guarda nueva (`FotoPrometidaIaHelper`, al final de `GUARDAS_DE_VERACIDAD`) detecta «ahí va / acá va /
 * te paso / te mando… la foto» cuando el turno no adjuntó nada, reintenta UNA vez con una nota que manda a llamar
 * `mostrar_imagenes_de_articulos`, y si el reintento tampoco adjunta cambia esa oración por un aviso honesto.
 *
 * El modelo es un `Http::fake` con una secuencia (agotada, contesta 500: una llamada de más queda grabada y el conteo la ve).
 * Ningún test sale a la red.
 *
 * IMPORTANTE (PHP 7.4): sin match, str_contains, nullsafe, argumentos nombrados, union types ni enum.
 *
 * @group chat-ia
 */
class U248_Foto_prometida_sin_adjunto_Test extends TestCase
{
    use DatabaseTransactions;

    /** La respuesta del caso real. */
    const AHI_VA_LA_FOTO = 'Ahí va la foto del Nataclor.';

    /** @var User */
    protected $comercio;

    /** @var Article El artículo con foto. */
    protected $nataclor;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.anthropic.api_key'       => 'clave-anthropic-de-prueba-u248',
            'services.deepseek.api_key'        => 'clave-deepseek-de-prueba-u248',
            'services.deepseek.model'          => 'deepseek-general-u248',
            'services.deepseek.model_agil'     => 'deepseek-flash-u248',
            'services.deepseek.model_profundo' => 'deepseek-pro-u248',
            'services.deepseek.model_vision'   => 'deepseek-vision-u248',
            'broadcasting.default'             => 'null',
        ]);

        $this->comercio = User::create([
            'name'         => 'Comercio foto U248',
            'company_name' => 'Ferreteria U248',
            'email'        => 'foto-u248-' . uniqid() . '@test.local',
            'password'     => Hash::make('secret'),
        ]);

        $this->comercio->agente_proveedor   = 'deepseek';
        $this->comercio->agente_pensamiento = 'agil';
        $this->comercio->agente_confianza   = 'resuelto';
        $this->comercio->save();

        // Un artículo con foto (el morph se siembra con el alias `article`, el del morph map).
        $this->nataclor = Article::create(['name' => 'Nataclor U248', 'user_id' => $this->comercio->id, 'status' => 'active']);

        Image::create(['hosting_url' => 'https://fotos.test/nataclor-u248.jpg', 'imageable_type' => 'article', 'imageable_id' => $this->nataclor->id]);
    }

    // ---------------------------------------------------------------------
    // Utilidades (mismo molde que 107_Veracidad_del_turno_Test)
    // ---------------------------------------------------------------------

    /**
     * Conversación de WhatsApp con el pedido y el assistant pendiente (con las herramientas de carga).
     *
     * @param  string  $pedido
     * @return array{0: AiConversation, 1: AiMessage}
     */
    protected function conversacion($pedido)
    {
        $conversation = AiConversation::create(['user_id' => $this->comercio->id, 'auth_user_id' => $this->comercio->id]);

        AiMessage::create(['ai_conversation_id' => $conversation->id, 'rol' => 'user', 'contenido' => $pedido, 'estado' => 'listo', 'canal' => AiMessage::CANAL_WHATSAPP]);

        $assistant = AiMessage::create([
            'ai_conversation_id'   => $conversation->id,
            'rol'                  => 'assistant',
            'estado'               => 'pendiente',
            'acciones_habilitadas' => true,
            'canal'                => AiMessage::CANAL_WHATSAPP,
        ]);

        return [$conversation, $assistant];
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

    /**
     * El modelo pide ver la foto del Nataclor.
     *
     * @return array
     */
    protected function pide_la_foto()
    {
        return $this->respuesta('tool_use', [[
            'type' => 'tool_use', 'id' => 'toolu_u248_' . uniqid(), 'name' => 'mostrar_imagenes_de_articulos', 'input' => ['articulo_ids' => [$this->nataclor->id]],
        ]]);
    }

    protected function el_modelo_contesta(array $respuestas)
    {
        $secuencia = Http::sequence()->whenEmpty(Http::response(['error' => ['type' => 'api_error', 'message' => 'la secuencia se agotó (U248)']], 500));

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
     * Lo último que se le dijo al modelo en un pedido, como texto (strings, bloques `text` y `tool_result`).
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

    // ---------------------------------------------------------------------
    // CA31 a CA33
    // ---------------------------------------------------------------------

    /**
     * 🔴 CA31 (el caso real): «Ahí va la foto del Nataclor.» sin llamar herramientas → un reintento con la nota; el reintento
     * llama `mostrar_imagenes_de_articulos` y contesta «Te mandé la foto.»: la persona recibe ESE texto y la respuesta lleva
     * 1 imagen adjunta.
     *
     * @test
     */
    public function la_foto_prometida_se_reintenta()
    {
        $this->el_modelo_contesta([
            $this->end_turn(self::AHI_VA_LA_FOTO),
            $this->pide_la_foto(),
            $this->end_turn('Te mandé la foto.'),
        ]);

        list($conversation, $assistant) = $this->conversacion('Pasame la foto del Nataclor');

        $servicio = new AsistenteIaService();

        $texto = $servicio->responder($conversation, $assistant);

        $bodies = $this->bodies_enviados();

        $this->assertCount(3, $bodies, 'La respuesta sin foto, el reintento que llama a la herramienta y su cierre.');
        $this->assertStringContainsString('no lleva ninguna', $this->ultimo_turno_como_texto($bodies[1]), 'El reintento lleva la nota de la foto prometida.');
        $this->assertSame('Te mandé la foto.', $texto);

        $adjuntos = $servicio->adjuntos();

        $this->assertCount(1, $adjuntos, 'La respuesta lleva la foto adjunta.');
        $this->assertSame('imagen', $adjuntos[0]['tipo']);
        $this->assertSame('https://fotos.test/nataclor-u248.jpg', $adjuntos[0]['url']);
    }

    /**
     * CA32: si el reintento vuelve a decir «Ahí va la foto» sin adjuntar nada, la persona no lo lee: esa oración se cambia
     * por el aviso honesto de la guarda.
     *
     * @test
     */
    public function sin_adjunto_va_el_aviso()
    {
        $this->el_modelo_contesta([
            $this->end_turn(self::AHI_VA_LA_FOTO),
            $this->end_turn(self::AHI_VA_LA_FOTO),
        ]);

        list($conversation, $assistant) = $this->conversacion('Pasame la foto del Nataclor');

        $texto = (new AsistenteIaService())->responder($conversation, $assistant);

        $this->assertTrue(class_exists(FotoPrometidaIaHelper::class), 'Existe FotoPrometidaIaHelper.');

        $this->assertCount(2, $this->bodies_enviados(), 'La respuesta y el único reintento.');
        $this->assertStringNotContainsString('Ahí va la foto', $texto, 'La promesa sin foto no llega a la persona.');
        $this->assertStringContainsString((string) constant(FotoPrometidaIaHelper::class . '::TEXTO_HONESTO'), $texto);
    }

    /**
     * CA33 (sin falsos positivos; guardián que puede estar verde hoy): una pregunta («¿Te paso la foto?») y una negación («No
     * tengo foto cargada de ese artículo.») no disparan la guarda (1 llamada cada una); y «Ahí va la foto…» con la foto
     * realmente adjunta (la herramienta contestó bien) pasa intacto (2 llamadas: la herramienta y el cierre).
     *
     * @test
     */
    public function sin_falsos_positivos()
    {
        $pregunta = '¿Te paso la foto?';
        $negacion = 'No tengo foto cargada de ese artículo.';

        $this->el_modelo_contesta([
            $this->end_turn($pregunta),
            $this->end_turn($negacion),
            $this->pide_la_foto(),
            $this->end_turn(self::AHI_VA_LA_FOTO),
        ]);

        list($conversation, $assistant) = $this->conversacion('Tenés foto del Nataclor?');
        $this->assertSame($pregunta, (new AsistenteIaService())->responder($conversation, $assistant));
        $this->assertCount(1, $this->bodies_enviados(), 'La pregunta no dispara la guarda.');

        list($conversation, $assistant) = $this->conversacion('Y del Nataclor chico?');
        $this->assertSame($negacion, (new AsistenteIaService())->responder($conversation, $assistant));
        $this->assertCount(2, $this->bodies_enviados(), 'La negación no dispara la guarda (una llamada más, no dos).');

        list($conversation, $assistant) = $this->conversacion('Pasame la foto del Nataclor');
        $servicio = new AsistenteIaService();
        $this->assertSame(self::AHI_VA_LA_FOTO, $servicio->responder($conversation, $assistant), 'Con la foto adjunta, «Ahí va la foto» pasa intacto.');
        $this->assertCount(4, $this->bodies_enviados(), 'La herramienta y el cierre: sin reintento.');
        $this->assertCount(1, $servicio->adjuntos());
    }
}
