<?php

namespace Tests\Feature\Whatsapp;

use App\Http\Controllers\Helpers\WhatsappChatHelper;
use App\Jobs\GenerateWhatsappAiReplyJob;
use App\Models\Provider;
use App\Models\User;
use App\Models\WhatsappBotConfig;
use App\Models\WhatsappChat;
use App\Models\WhatsappChatMessage;
use App\Services\WhatsappAgentScheduler;
use App\Services\WhatsappBotAiService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\Feature\AgentesIa\OtorgaAgentesIa;
use Tests\TestCase;

/**
 * Misión asistente-diario-20261211 (L6) — un proveedor o viajante que escribe al comercio no recibe una oferta de precios.
 *
 * 🔴 EL CASO REAL: un distribuidor escribió «Mañana andamos por la zona avisame si necesitan algo» y el agente de clientes le ofreció precios
 * como si fuera un cliente. Contrato: si el teléfono del chat coincide (últimos 10 dígitos) con un proveedor cargado del MISMO dueño, el agente
 * no llama al modelo: deja una respuesta neutra («Gracias, le paso tu mensaje al equipo del comercio.») marcada como consulta para el comercio, y
 * no vuelve a contestar mientras el chat siga en esa consulta. Además, la regla fija del prompt le dice al modelo que no le venda a quien no es
 * cliente (para el viajante que no está cargado como proveedor).
 *
 * Nada sale a la red: el modelo es un Http::fake. PHP 7.4.
 *
 * @group whatsapp
 */
class Test81_Proveedor_no_recibe_ventas_Test extends TestCase
{
    use DatabaseTransactions;
    use OtorgaAgentesIa;

    /** El mensaje real del distribuidor. */
    const MENSAJE = 'Mañana andamos por la zona avisame si necesitan algo';

    /** La respuesta neutra. */
    const NEUTRA = 'Gracias, le paso tu mensaje al equipo del comercio.';

    /** @var User */
    protected $comercio;

    /** @var WhatsappBotConfig */
    protected $config;

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.deepseek.api_key' => 'clave-de-prueba']);
        config(['services.openai.api_key' => null]);
        config(['broadcasting.default' => 'null']);

        $this->comercio = $this->crear_comercio('81');

        $this->config = WhatsappBotConfig::create([
            'user_id'                  => $this->comercio->id,
            'kapso_api_key'            => 'kapso-81',
            'phone_number_id'          => '5491100000081',
            'webhook_secret'           => 'secreto-81',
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
                'content' => [['type' => 'text', 'text' => 'Sí, tenemos de todo. ¿Qué precio querés ver?']],
                'usage'   => ['input_tokens' => 100, 'output_tokens' => 20],
            ], 200),
            '*' => Http::response([], 200),
        ]);
    }

    /** Un comercio nuevo. */
    protected function crear_comercio($sufijo)
    {
        return User::create([
            'name'         => 'Comercio whatsapp ' . $sufijo,
            'company_name' => 'Ferretería ' . $sufijo,
            'email'        => 'whatsapp-' . $sufijo . '-' . uniqid() . '@test.local',
            'password'     => Hash::make('secret'),
        ]);
    }

    /** Un chat nuevo del comercio con el teléfono dado y el mensaje del cliente (entrante). */
    protected function chat_que_escribe($telefono, $mensaje = self::MENSAJE)
    {
        $chat = WhatsappChat::create([
            'user_id'         => $this->comercio->id,
            'phone'           => $telefono,
            'ai_enabled'      => true,
            'unread_count'    => 1,
            'last_message_at' => now(),
            'last_inbound_at' => now(),
        ]);

        WhatsappChatMessage::create(['whatsapp_chat_id' => $chat->id, 'direction' => 'in', 'source' => 'cliente', 'body' => $mensaje]);

        (new WhatsappAgentScheduler())->cancel((int) $chat->id);

        return $chat;
    }

    /** Corre el job del chat. */
    protected function correr_job(WhatsappChat $chat)
    {
        $token = (int) $chat->fresh()->ai_schedule_token;

        (new GenerateWhatsappAiReplyJob((int) $chat->id, $token))->handle(app(WhatsappAgentScheduler::class));
    }

    /** Cuántas llamadas hubo al proveedor de IA. */
    protected function llamadas_al_modelo()
    {
        $llamadas = 0;

        foreach (Http::recorded() as $par) {
            if (strpos($par[0]->url(), 'api.deepseek.com') !== false) {
                $llamadas++;
            }
        }

        return $llamadas;
    }

    /** Los salientes de la IA del chat. */
    protected function salientes_de_la_ia(WhatsappChat $chat)
    {
        return WhatsappChatMessage::where('whatsapp_chat_id', $chat->id)->where('direction', 'out')->where('source', 'ia')->orderBy('id')->get();
    }

    /**
     * 🔴 CA19 — El teléfono del chat es el de un proveedor del comercio (escrito con otro formato: lo que cuentan son los últimos 10 dígitos): 0
     * llamadas al modelo, una saliente de la IA neutra marcada como consulta con el nombre del proveedor.
     *
     * @group whatsapp
     * @test
     */
    public function ca19_el_proveedor_recibe_una_respuesta_neutra_y_queda_para_el_comercio()
    {
        Provider::create(['name' => 'Distribuidora Pérez', 'user_id' => $this->comercio->id, 'phone' => '+54 9 341 601-3321']);

        $chat = $this->chat_que_escribe('5493416013321');

        $this->correr_job($chat);

        $this->assertSame(0, $this->llamadas_al_modelo(), 'A un proveedor no se le consulta al modelo.');

        $salientes = $this->salientes_de_la_ia($chat);

        $this->assertCount(1, $salientes);
        $this->assertSame(self::NEUTRA, (string) $salientes[0]->body);
        $this->assertSame(WhatsappChat::FOLLOW_UP_CONSULTA, (string) $salientes[0]->ai_follow_up);
        $this->assertStringContainsString('Mensaje de proveedor: Distribuidora Pérez', (string) $salientes[0]->ai_follow_up_note);
    }

    /**
     * 🔴 CA19 — Un segundo mensaje del mismo proveedor, con la neutra ya enviada y el chat en consulta: 0 llamadas al modelo y ninguna saliente nueva.
     *
     * @group whatsapp
     * @test
     */
    public function ca19_un_segundo_mensaje_del_proveedor_no_vuelve_a_contestar()
    {
        Provider::create(['name' => 'Distribuidora Pérez', 'user_id' => $this->comercio->id, 'phone' => '5493416013321']);

        $chat = $this->chat_que_escribe('5493416013321');

        $this->correr_job($chat);

        $salientes = $this->salientes_de_la_ia($chat);

        $this->assertCount(1, $salientes, 'Primero: la respuesta neutra de la primera vez.');

        // La neutra salió: el comercio la ve enviada y el chat queda marcado como consulta.
        WhatsappChatHelper::mark_ai_message_sent($salientes[0], 'wamid.NEUTRA81');

        WhatsappChatMessage::create(['whatsapp_chat_id' => $chat->id, 'direction' => 'in', 'source' => 'cliente', 'body' => 'Che, ¿viste mi mensaje?']);

        $this->correr_job($chat->fresh());

        $this->assertSame(0, $this->llamadas_al_modelo());
        $this->assertCount(1, $this->salientes_de_la_ia($chat), 'No hay otra saliente.');
    }

    /**
     * CA19 (contraste, hoy ya pasa) — un proveedor de OTRO dueño con ese número no cuenta: el agente contesta como siempre.
     *
     * @group whatsapp
     * @test
     */
    public function ca19_un_proveedor_de_otro_dueno_no_cuenta()
    {
        $otro = $this->crear_comercio('81b');

        Provider::create(['name' => 'Distribuidora de otro', 'user_id' => $otro->id, 'phone' => '5493416013321']);

        $chat = $this->chat_que_escribe('5493416013321', '¿Tienen tornillos?');

        $this->correr_job($chat);

        $this->assertSame(1, $this->llamadas_al_modelo(), 'Para este comercio es un cliente: contesta el agente.');
        $this->assertCount(1, $this->salientes_de_la_ia($chat));
        $this->assertNotSame(self::NEUTRA, (string) $this->salientes_de_la_ia($chat)[0]->body);
    }

    /**
     * 🔴 CA20 — La regla fija del prompt le dice al modelo que a quien le ofrece algo al comercio no le ofrezca productos ni precios y lo deje
     * marcado como consulta.
     *
     * @group whatsapp
     * @test
     */
    public function ca20_el_prompt_trae_la_regla_de_no_vender_a_quien_no_es_cliente()
    {
        $chat = $this->chat_que_escribe('5493415550000', self::MENSAJE);

        $payload = null;

        Http::fake([
            'api.openai.com/*'   => Http::response(['data' => [['embedding' => [1.0, 0.0, 0.0]]]], 200),
            'api.deepseek.com/*' => function ($request) use (&$payload) {
                $payload = $request->data();

                return Http::response([
                    'model'   => 'deepseek-de-prueba',
                    'content' => [['type' => 'text', 'text' => 'Gracias por avisar.']],
                    'usage'   => ['input_tokens' => 100, 'output_tokens' => 20],
                ], 200);
            },
            '*' => Http::response([], 200),
        ]);

        (new WhatsappBotAiService())->generate_response($chat, $this->config->fresh());

        $this->assertNotNull($payload, 'El modelo tiene que haber sido llamado.');

        $system = (string) ($payload['system'] ?? '');

        $this->assertStringContainsString('no le ofrezcas productos ni precios', $system);
        $this->assertStringContainsString('[CONSULTA:mensaje de proveedor o vendedor]', $system);
    }
}
