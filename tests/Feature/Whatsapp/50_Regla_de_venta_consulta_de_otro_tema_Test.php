<?php

namespace Tests\Feature\Whatsapp;

use App\Jobs\GenerateWhatsappAiReplyJob;
use App\Models\User;
use App\Models\WhatsappBotConfig;
use App\Models\WhatsappChat;
use App\Models\WhatsappChatMessage;
use App\Services\WhatsappAgentScheduler;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\Feature\AgentesIa\OtorgaAgentesIa;
use Tests\TestCase;

/**
 * Misión agente-regla-de-venta, ronda 2 — al agregar el bloque de la regla de venta, el seguimiento 'consulta' de la
 * red de seguridad («lo consulto y te confirmo») se descarta SOLO si la promesa es genérica. Si nombra otro tema
 * («Lo del Rosé lo consulto y te confirmo»), se conserva: ante la duda, derivar.
 *
 * El armado es el de 49_ (job real con la IA falsa). PHP 7.4.
 */
class Regla_de_venta_consulta_de_otro_tema_Test extends TestCase
{
    use DatabaseTransactions;
    use OtorgaAgentesIa;

    /** Regla literal del dueño. */
    const REGLA = 'En todo lo que se refiere vinos y espumantes, los comercializamos por caja cerrada únicamente.';

    /** @var User */
    protected $comercio;

    /** @var WhatsappBotConfig */
    protected $config;

    /** @var string Lo que contesta el modelo. */
    protected $texto_de_la_ia = 'Claro, te cuento.';

    /**
     * Dueño con la extensión de agentes, regla de venta cargada y la IA falsa.
     *
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();

        config(['services.anthropic.api_key' => 'clave-de-prueba']);
        config(['services.openai.api_key' => null]);
        config(['broadcasting.default' => 'null']);

        $this->comercio = User::create([
            'name'         => 'Comercio whatsapp F50',
            'company_name' => 'Vinoteca F50',
            'email'        => 'whatsapp-f50-' . uniqid() . '@test.local',
            'password'     => Hash::make('secret'),
        ]);

        $this->config = WhatsappBotConfig::create([
            'user_id'                  => $this->comercio->id,
            'kapso_api_key'            => 'kapso-f50',
            'phone_number_id'          => '5491100000050',
            'webhook_secret'           => 'secreto-f50',
            'is_active'                => true,
            'ai_enabled_default'       => true,
            'ai_confirm_delay_seconds' => 120,
            'derivar_cotizacion_envio' => false,
        ]);

        $this->otorgar_agentes_ia($this->comercio);

        WhatsappBotConfig::where('id', $this->config->id)->update(['sales_rule' => self::REGLA]);

        Queue::fake();
        Event::fake();

        Http::fake([
            'api.openai.com/*'    => Http::response(['data' => [['embedding' => [1.0, 0.0, 0.0]]]], 200),
            'api.anthropic.com/*' => function ($request) {
                return Http::response([
                    'model'   => 'claude-de-prueba',
                    'content' => [['type' => 'text', 'text' => $this->texto_de_la_ia]],
                    'usage'   => ['input_tokens' => 100, 'output_tokens' => 20],
                ], 200);
            },
            '*' => Http::response([], 200),
        ]);
    }

    /**
     * Charla nueva con la pregunta dada, corrida con el texto del modelo; devuelve la respuesta guardada.
     *
     * @param  string  $pregunta
     * @param  string  $texto_del_modelo
     * @return \App\Models\WhatsappChatMessage
     */
    protected function responder_con($pregunta, $texto_del_modelo)
    {
        $this->texto_de_la_ia = $texto_del_modelo;

        $chat = WhatsappChat::create([
            'user_id'         => $this->comercio->id,
            'phone'           => '549341' . random_int(1000000, 9999999),
            'ai_enabled'      => true,
            'unread_count'    => 1,
            'last_message_at' => now(),
            'last_inbound_at' => now(),
        ]);

        WhatsappChatMessage::create([
            'whatsapp_chat_id' => $chat->id,
            'direction'        => 'in',
            'source'           => 'cliente',
            'body'             => $pregunta,
        ]);
        (new WhatsappAgentScheduler())->cancel((int) $chat->id);

        $token = (int) $chat->fresh()->ai_schedule_token;
        (new GenerateWhatsappAiReplyJob((int) $chat->id, $token))->handle(app(WhatsappAgentScheduler::class));

        $mensaje = WhatsappChatMessage::where('whatsapp_chat_id', $chat->id)
            ->where('direction', 'out')
            ->orderBy('id', 'DESC')
            ->first();

        $this->assertNotNull($mensaje, 'El job tenía que dejar una respuesta.');

        return $mensaje;
    }

    /**
     * (1) La promesa nombra otro tema (Rosé): el bloque se agrega y la consulta se conserva.
     *
     * @group whatsapp
     * @test
     */
    public function test_promesa_de_otro_tema_conserva_la_consulta()
    {
        $respuesta = $this->responder_con('¿Se vende por caja? ¿Y tienen Rosé?', "Lo del Rosé lo consulto y te confirmo.\n[CONSULTA:regla de venta]");

        $this->assertStringEndsWith("Nuestra regla de venta:\n" . self::REGLA, $respuesta->body);
        $this->assertSame('consulta', $respuesta->ai_follow_up, 'La consulta del Rosé no puede quedar sin anotar.');
    }

    /**
     * (2) Promesa genérica: el bloque ya contesta, sin seguimiento.
     *
     * @group whatsapp
     * @test
     */
    public function test_promesa_generica_no_deriva()
    {
        $respuesta = $this->responder_con('¿Se vende por caja?', "Lo consulto y te confirmo.\n[CONSULTA:regla de venta]");

        $this->assertStringEndsWith("Nuestra regla de venta:\n" . self::REGLA, $respuesta->body);
        $this->assertNull($respuesta->ai_follow_up);
    }

    /**
     * (3) Promesa genérica con «eso»: sin seguimiento.
     *
     * @group whatsapp
     * @test
     */
    public function test_promesa_generica_con_eso_no_deriva()
    {
        $respuesta = $this->responder_con('¿Se vende por caja?', "Eso lo averiguo y te aviso.\n[CONSULTA:regla de venta]");

        $this->assertStringEndsWith("Nuestra regla de venta:\n" . self::REGLA, $respuesta->body);
        $this->assertNull($respuesta->ai_follow_up);
    }

    /**
     * (4) Promesa con contenido (Malbec): se conserva.
     *
     * @group whatsapp
     * @test
     */
    public function test_promesa_con_otro_producto_conserva_la_consulta()
    {
        $respuesta = $this->responder_con('¿Se vende por caja? ¿Cuánto sale el Malbec?', "Te averiguo el precio del Malbec y te confirmo.\n[CONSULTA:regla de venta]");

        $this->assertStringEndsWith("Nuestra regla de venta:\n" . self::REGLA, $respuesta->body);
        $this->assertSame('consulta', $respuesta->ai_follow_up);
    }

    /**
     * (5) «Del Rosé no tengo precio. Lo consulto y te confirmo.»: la otra oración nombra el tema, se conserva.
     *
     * @group whatsapp
     * @test
     */
    public function test_oracion_con_dato_mas_promesa_generica_conserva_la_consulta()
    {
        $respuesta = $this->responder_con('¿Se vende por caja? ¿Y el Rosé?', "Del Rosé no tengo precio. Lo consulto y te confirmo.\n[CONSULTA:regla de venta]");

        $this->assertStringEndsWith("Nuestra regla de venta:\n" . self::REGLA, $respuesta->body);
        $this->assertSame('consulta', $respuesta->ai_follow_up, 'La consulta no puede perderse.');
    }

    /**
     * (6) «No tengo el Rosé en la lista. Lo consulto y te confirmo.»: se conserva.
     *
     * @group whatsapp
     * @test
     */
    public function test_no_tengo_el_producto_mas_promesa_generica_conserva_la_consulta()
    {
        $respuesta = $this->responder_con('¿Se vende por caja? ¿Y el Rosé?', "No tengo el Rosé en la lista. Lo consulto y te confirmo.\n[CONSULTA:regla de venta]");

        $this->assertStringEndsWith("Nuestra regla de venta:\n" . self::REGLA, $respuesta->body);
        $this->assertSame('consulta', $respuesta->ai_follow_up, 'La consulta no puede perderse.');
    }

    /**
     * (7) «Dale, lo consulto y te confirmo.»: cualquier palabra con contenido conserva la consulta (ante la duda, derivar).
     *
     * @group whatsapp
     * @test
     */
    public function test_saludo_mas_promesa_conserva_la_consulta()
    {
        $respuesta = $this->responder_con('¿Se vende por caja?', "Dale, lo consulto y te confirmo.\n[CONSULTA:regla de venta]");

        $this->assertStringEndsWith("Nuestra regla de venta:\n" . self::REGLA, $respuesta->body);
        $this->assertSame('consulta', $respuesta->ai_follow_up, 'La consulta no puede perderse.');
    }
}
