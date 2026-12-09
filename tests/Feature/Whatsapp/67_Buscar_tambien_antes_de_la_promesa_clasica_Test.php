<?php

namespace Tests\Feature\Whatsapp;

use App\Jobs\GenerateWhatsappAiReplyJob;
use App\Models\Article;
use App\Models\User;
use App\Models\WhatsappBotConfig;
use App\Models\WhatsappChat;
use App\Models\WhatsappChatMessage;
use App\Services\WhatsappAgentScheduler;
use App\Services\WhatsappBotAiService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Feature\AgentesIa\OtorgaAgentesIa;
use Tests\TestCase;

/**
 * Misión asistente-diario-20261209, ronda 2 (67, J6): la promesa CLÁSICA («los consulto y te confirmo», Ferre Total chat 120 msj 518) también busca primero.
 */
class Test67_Buscar_tambien_antes_de_la_promesa_clasica_Test extends TestCase
{
    use DatabaseTransactions;
    use OtorgaAgentesIa;

    /** Frase que el sistema agrega cuando el texto final sigue prometiendo y no lo dice. */
    const FRASE_DE_ANOTADO = 'Quedó anotado para confirmártelo por este chat.';

    /** La promesa de Truvari (msj 461). */
    const PROMESA = 'Respecto de la caja DV Cabernet Malbec, permítame verificarlo y en la brevedad le confirmo la disponibilidad.';

    /** @var User */
    protected $comercio;

    /** @var WhatsappBotConfig */
    protected $config;

    /** @var array<int, string> Lo que contesta el modelo, llamada por llamada (la última se repite). */
    protected $respuestas = [];

    /** @var array<int, array> Los cuerpos que salieron hacia el modelo, en orden. */
    protected $payloads = [];

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.anthropic.api_key' => 'clave-de-prueba']);
        config(['services.openai.api_key' => null]);
        config(['broadcasting.default' => 'null']);

        $this->comercio = User::create([
            'name'         => 'Comercio whatsapp 64',
            'company_name' => 'Pileteria 64',
            'email'        => 'whatsapp-64-' . uniqid() . '@test.local',
            'password'     => Hash::make('secret'),
        ]);

        $this->config = WhatsappBotConfig::create([
            'user_id'                  => $this->comercio->id,
            'kapso_api_key'            => 'kapso-64',
            'phone_number_id'          => '5491100000064',
            'webhook_secret'           => 'secreto-64',
            'is_active'                => true,
            'ai_enabled_default'       => true,
            'ai_confirm_delay_seconds' => 120,
            'derivar_cotizacion_envio' => false,
        ]);

        $this->otorgar_agentes_ia($this->comercio);

        // El artículo que la búsqueda tiene que encontrar (con vector: la consulta falsa [1,0,0] lo trae por cualquier término).
        $articulo = Article::create([
            'name'        => 'Limpiafondo rígido 8 ruedas Vulcano',
            'user_id'     => $this->comercio->id,
            'status'      => 'active',
            'final_price' => 120000,
            'stock'       => 4,
            'slug'        => Str::slug('Limpiafondo rígido 8 ruedas Vulcano') . '-' . uniqid(),
        ]);

        DB::table('articles')->where('id', $articulo->id)->update(['embedding' => json_encode([0.9, sqrt(1 - 0.81), 0.0])]);

        Queue::fake();
        Event::fake();

        Http::fake([
            'api.openai.com/*'    => Http::response(['data' => [['embedding' => [1.0, 0.0, 0.0]]]], 200),
            'api.anthropic.com/*' => function ($request) {
                $indice = count($this->payloads);

                $this->payloads[] = $request->data();

                $texto = $this->respuestas[min($indice, count($this->respuestas) - 1)];

                return Http::response([
                    'model'   => 'claude-de-prueba',
                    'content' => [['type' => 'text', 'text' => $texto]],
                    'usage'   => ['input_tokens' => 100, 'output_tokens' => 20],
                ], 200);
            },
            '*' => Http::response([], 200),
        ]);
    }

    /**
     * Chat nuevo con un mensaje entrante sin responder.
     *
     * @param  string  $texto
     * @return WhatsappChat
     */
    protected function chat_con($texto)
    {
        $chat = WhatsappChat::create([
            'user_id'         => $this->comercio->id,
            'phone'           => '549341' . random_int(1000000, 9999999),
            'ai_enabled'      => true,
            'unread_count'    => 1,
            'last_message_at' => now(),
            'last_inbound_at' => now(),
        ]);

        WhatsappChatMessage::create(['whatsapp_chat_id' => $chat->id, 'direction' => 'in', 'source' => 'cliente', 'body' => $texto]);

        (new WhatsappAgentScheduler())->cancel((int) $chat->id);

        return $chat;
    }

    /**
     * Corre el job con las respuestas del modelo dadas y devuelve la respuesta guardada.
     *
     * @param  WhatsappChat  $chat
     * @param  array<int, string>  $respuestas
     * @return WhatsappChatMessage
     */
    protected function correr_job(WhatsappChat $chat, array $respuestas)
    {
        $this->respuestas = $respuestas;
        $this->payloads   = [];

        $token = (int) $chat->fresh()->ai_schedule_token;
        (new GenerateWhatsappAiReplyJob((int) $chat->id, $token))->handle(app(WhatsappAgentScheduler::class));

        $mensaje = WhatsappChatMessage::where('whatsapp_chat_id', $chat->id)->where('direction', 'out')->orderBy('id', 'DESC')->first();

        $this->assertNotNull($mensaje, 'El job tenía que dejar una respuesta.');

        return $mensaje;
    }

    /**
     * Los mensajes (sin el `system`) de un cuerpo enviado al modelo, aplanados a texto.
     *
     * @param  array  $payload
     * @return string
     */
    protected function mensajes_como_texto(array $payload)
    {
        return json_encode($payload['messages'], JSON_UNESCAPED_UNICODE);
    }

    /** La promesa de Ferre Total (chat 120, msj 518). */
    const PROMESA_CLASICA = 'Esos modelos no los veo en el catálogo, los consulto y te confirmo.';

    /**
     * 🔴 Promesa clásica sin marca → un reintento (que pide buscar), la búsqueda con el resultado y la respuesta final: tres llamadas.
     * Hoy la red de seguridad sólo marca el chat y el cliente se queda con el «te confirmo».
     *
     * @group whatsapp
     * @test
     */
    public function test_la_promesa_clasica_busca_antes_de_quedar_en_consulta()
    {
        $mensaje = $this->correr_job(
            $this->chat_con('¿Tienen limpiafondo rígido de 8 ruedas?'),
            [
                self::PROMESA_CLASICA,
                "Busco ese producto.\n[BUSCAR:limpiafondo rígido 8 ruedas]",
                'Sí, tenemos el Limpiafondo rígido 8 ruedas Vulcano, con stock.',
            ]
        );

        $this->assertCount(3, $this->payloads, 'Llamada inicial, reintento y llamada con el resultado de la búsqueda.');
        $this->assertNotFalse(strpos($this->mensajes_como_texto($this->payloads[2]), 'Resultado de la búsqueda'), 'La tercera trae el resultado.');
        $this->assertSame('Sí, tenemos el Limpiafondo rígido 8 ruedas Vulcano, con stock.', $mensaje->body);
        $this->assertFalse(strpos((string) $mensaje->body, '[BUSCAR'));
    }

    /**
     * 🔴 Si la búsqueda no encuentra, sigue el flujo clásico: el texto con «lo consulto y te confirmo» y el chat en consulta.
     *
     * @group whatsapp
     * @test
     */
    public function test_si_la_busqueda_no_encuentra_sigue_el_flujo_clasico()
    {
        $mensaje = $this->correr_job(
            $this->chat_con('¿Tienen limpiafondo rígido de 8 ruedas?'),
            [
                self::PROMESA_CLASICA,
                "[BUSCAR:limpiafondo rígido 8 ruedas]",
                "No lo encuentro cargado, lo consulto y te confirmo.\n[CONSULTA:limpiafondo 8 ruedas]",
            ]
        );

        $this->assertCount(3, $this->payloads);
        $this->assertSame('No lo encuentro cargado, lo consulto y te confirmo.', $mensaje->body);
        $this->assertSame('consulta', $mensaje->ai_follow_up);
    }

    /**
     * 🔴 Los encabezados del catálogo ya no mandan prometer sin buscar: mandan usar [BUSCAR].
     *
     * @group whatsapp
     * @test
     */
    public function test_el_catalogo_manda_buscar_y_no_prometer()
    {
        $this->correr_job($this->chat_con('¿Tienen limpiafondo rígido de 8 ruedas?'), ['Sí, hay.']);

        $turno = $this->mensajes_como_texto($this->payloads[0]);

        $this->assertFalse(strpos($turno, 'decile que lo consultás y le confirmás'), 'El catálogo no manda prometer.');
        $this->assertNotFalse(strpos($turno, '[BUSCAR:'), 'Manda buscar con la marca.');
    }

    /**
     * 🔴 J7: un comprobante mandado desde el modal de Ventas (saliente `manual` con un PDF) no es una persona atendiendo el chat.
     *
     * @group whatsapp
     * @test
     */
    public function test_un_comprobante_de_ventas_no_pausa_al_agente()
    {
        $chat = $this->chat_con('Hola, ¿tienen el limpiafondo?');

        $saliente = WhatsappChatMessage::create(['whatsapp_chat_id' => $chat->id, 'direction' => 'out', 'source' => 'manual', 'body' => 'Comprobante de venta', 'media_type' => 'document']);
        DB::table('whatsapp_chat_messages')->where('id', $saliente->id)->update(['created_at' => now()->subMinutes(2)]);
        WhatsappChatMessage::create(['whatsapp_chat_id' => $chat->id, 'direction' => 'in', 'source' => 'cliente', 'body' => 'Gracias, ¿y el limpiafondo?']);

        (new WhatsappAgentScheduler())->cancel((int) $chat->id);

        $mensaje = $this->correr_job($chat, ['Sí, hay.']);

        $this->assertSame('Sí, hay.', $mensaje->body, 'El agente contesta: el comprobante no es una persona atendiendo.');
        $this->assertCount(1, $this->payloads);
    }
}
