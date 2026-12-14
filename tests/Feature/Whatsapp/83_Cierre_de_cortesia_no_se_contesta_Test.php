<?php

namespace Tests\Feature\Whatsapp;

use App\Jobs\GenerateWhatsappAiReplyJob;
use App\Models\User;
use App\Models\WhatsappBotConfig;
use App\Models\WhatsappChat;
use App\Models\WhatsappChatMessage;
use App\Services\WhatsappAgentScheduler;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\Feature\AgentesIa\OtorgaAgentesIa;
use Tests\TestCase;

/**
 * Misión asistente-diario-20261211 (L7, agente de clientes) — el cierre de cortesía no se contesta con otra despedida.
 *
 * 🔴 EL CASO REAL (Ferre Total, chat 134, mensajes 620-623): el agente se despidió («¡Gracias a vos! Que tengas buen día»), el cliente contestó «Igualmente» y el
 * agente volvió a escribir otra despedida. Contrato: si la última saliente de la IA ya fue un cierre de cortesía y lo único que escribió el cliente
 * desde entonces es otro cierre («Igualmente», «Perfecto, muchas gracias»), el agente se calla (sin modelo y sin borrador). Si la última saliente no era una
 * despedida (un precio), o el cliente agrega una pregunta, contesta como siempre.
 *
 * Nada sale a la red: el modelo es un Http::fake. PHP 7.4.
 *
 * @group whatsapp
 */
class Test83_Cierre_de_cortesia_no_se_contesta_Test extends TestCase
{
    use DatabaseTransactions;
    use OtorgaAgentesIa;

    /** @var User */
    protected $comercio;

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.deepseek.api_key' => 'clave-de-prueba']);
        config(['services.openai.api_key' => null]);
        config(['broadcasting.default' => 'null']);

        $this->comercio = User::create([
            'name'         => 'Comercio whatsapp 83',
            'company_name' => 'Ferretería 83',
            'email'        => 'whatsapp-83-' . uniqid() . '@test.local',
            'password'     => Hash::make('secret'),
        ]);

        WhatsappBotConfig::create([
            'user_id'                  => $this->comercio->id,
            'kapso_api_key'            => 'kapso-83',
            'phone_number_id'          => '5491100000083',
            'webhook_secret'           => 'secreto-83',
            'is_active'                => true,
            'ai_enabled_default'       => true,
            'ai_confirm_delay_seconds' => 120,
            'derivar_cotizacion_envio' => false,
        ]);

        $this->otorgar_agentes_ia($this->comercio);

        Queue::fake();
        Event::fake();

        Http::fake([
            'api.openai.com/*'   => Http::response(['data' => [['embedding' => [1.0, 0.0, 0.0]]]], 200),
            'api.deepseek.com/*' => Http::response([
                'model'   => 'deepseek-de-prueba',
                'content' => [['type' => 'text', 'text' => 'De nada, cualquier cosa avisame.']],
                'usage'   => ['input_tokens' => 100, 'output_tokens' => 20],
            ], 200),
            '*' => Http::response([], 200),
        ]);
    }

    /**
     * Un chat donde el cliente preguntó, la IA contestó (ya enviado) y el cliente volvió a escribir.
     *
     * @param  string  $saliente_de_la_ia  Lo que contestó el agente.
     * @param  string  $entrante  Lo que escribió después el cliente.
     * @return \App\Models\WhatsappChat
     */
    protected function chat_donde($saliente_de_la_ia, $entrante)
    {
        $chat = WhatsappChat::create([
            'user_id'         => $this->comercio->id,
            'phone'           => '549341' . random_int(1000000, 9999999),
            'ai_enabled'      => true,
            'unread_count'    => 1,
            'last_message_at' => now(),
            'last_inbound_at' => now(),
        ]);

        $primero = WhatsappChatMessage::create(['whatsapp_chat_id' => $chat->id, 'direction' => 'in', 'source' => 'cliente', 'body' => '¿Cuánto sale la manguera de 15 metros?']);

        $saliente = WhatsappChatMessage::create([
            'whatsapp_chat_id' => $chat->id,
            'direction'        => 'out',
            'source'           => 'ia',
            'body'             => $saliente_de_la_ia,
            'ai_status'        => 'enviado',
            'wa_message_id'    => 'wamid.CORTESIA' . uniqid(),
        ]);

        $ultimo = WhatsappChatMessage::create(['whatsapp_chat_id' => $chat->id, 'direction' => 'in', 'source' => 'cliente', 'body' => $entrante]);

        // Orden y antigüedad: la pregunta hace 30 min, la IA hace 20, y lo último del cliente hace 1 (la persona no atendió: no cuenta como pausa).
        DB::table('whatsapp_chat_messages')->where('id', $primero->id)->update(['created_at' => now()->subMinutes(30)]);
        DB::table('whatsapp_chat_messages')->where('id', $saliente->id)->update(['created_at' => now()->subMinutes(20)]);
        DB::table('whatsapp_chat_messages')->where('id', $ultimo->id)->update(['created_at' => now()->subMinutes(1)]);

        (new WhatsappAgentScheduler())->cancel((int) $chat->id);

        return $chat;
    }

    /**
     * Corre el job y dice cuántas llamadas hubo al modelo y cuántas salientes de la IA hay en total.
     *
     * @param  \App\Models\WhatsappChat  $chat
     * @return array{0: int, 1: int}  [llamadas al proveedor de IA, salientes de la IA del chat]
     */
    protected function correr_job(WhatsappChat $chat)
    {
        $token = (int) $chat->fresh()->ai_schedule_token;

        (new GenerateWhatsappAiReplyJob((int) $chat->id, $token))->handle(app(WhatsappAgentScheduler::class));

        $llamadas = 0;

        foreach (Http::recorded() as $par) {
            if (strpos($par[0]->url(), 'api.deepseek.com') !== false) {
                $llamadas++;
            }
        }

        return [$llamadas, WhatsappChatMessage::where('whatsapp_chat_id', $chat->id)->where('direction', 'out')->where('source', 'ia')->count()];
    }

    /**
     * 🔴 CA21 — «Igualmente» después de «¡Gracias a vos! Que tengas buen día»: 0 llamadas al modelo y ninguna saliente nueva (sigue habiendo una sola).
     *
     * @group whatsapp
     * @test
     */
    public function ca21_igualmente_despues_de_una_despedida_no_se_contesta()
    {
        $chat = $this->chat_donde('¡Gracias a vos! Que tengas buen día', 'Igualmente');

        list($llamadas, $salientes) = $this->correr_job($chat);

        $this->assertSame(0, $llamadas, 'No se llama al modelo para contestar una cortesía.');
        $this->assertSame(1, $salientes, 'No sale otra despedida.');
    }

    /**
     * CA21 (contraste) — «Perfecto, muchas gracias» después de un precio (no era un cierre) sí se contesta; y «Gracias, ¿tienen envío?» también. Se exige
     * primero el caso que se calla para que los contrastes no pasen por no estar implementada la regla.
     *
     * @group whatsapp
     * @test
     */
    public function ca21_si_la_ultima_no_era_un_cierre_o_hay_una_pregunta_el_agente_contesta()
    {
        list($llamadas_cierre) = $this->correr_job($this->chat_donde('¡Gracias a vos! Que tengas buen día', 'Igualmente'));

        $this->assertSame(0, $llamadas_cierre, 'Primero: después de una despedida el agente se calla.');

        list($llamadas) = $this->correr_job($this->chat_donde('La manguera de 15 metros sale $ 12.000.', 'Perfecto, muchas gracias'));

        $this->assertSame(1, $llamadas, 'Después de un precio, el agradecimiento se contesta.');

        list($llamadas_b) = $this->correr_job($this->chat_donde('¡Gracias a vos! Que tengas buen día', 'Gracias, ¿tienen envío?'));

        $this->assertSame(2, $llamadas_b, 'Con una pregunta, contesta (la llamada acumulada es la segunda).');
    }
}
