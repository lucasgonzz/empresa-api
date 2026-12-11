<?php

namespace Tests\Feature\Whatsapp;

use App\Http\Controllers\Helpers\WhatsappChatHelper;
use App\Jobs\GenerateWhatsappAiReplyJob;
use App\Models\Client;
use App\Models\Provider;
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
 * Misión asistente-diario-20261211, revisión 1 (L6 y L7, agente de clientes) — el agente no silencia a clientes reales.
 *
 *  - L7: sólo es cierre del cliente un agradecimiento o una despedida (no un saludo ni «dale»/«ok»/«perfecto» solos); la saliente es despedida sólo si TODA
 *    ella es cortesía de cierre; y la despedida tiene que ser de las últimas 2 horas.
 *  - L6: un chat vinculado a un cliente (o con el teléfono de un cliente) no es un proveedor; y un proveedor al que ya se le contestó que después pide
 *    productos o precios recibe respuesta normal.
 *
 * Nada sale a la red. PHP 7.4.
 *
 * @group whatsapp
 */
class Test84_Proveedor_cliente_y_cortesia_con_ventana_Test extends TestCase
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
            'name' => 'Comercio whatsapp 84', 'company_name' => 'Ferretería 84', 'email' => 'whatsapp-84-' . uniqid() . '@test.local', 'password' => Hash::make('secret'),
        ]);

        WhatsappBotConfig::create([
            'user_id' => $this->comercio->id, 'kapso_api_key' => 'kapso-84', 'phone_number_id' => '5491100000084', 'webhook_secret' => 'secreto-84',
            'is_active' => true, 'ai_enabled_default' => true, 'ai_confirm_delay_seconds' => 120, 'derivar_cotizacion_envio' => false,
        ]);

        $this->otorgar_agentes_ia($this->comercio);

        Queue::fake();
        Event::fake();

        Http::fake([
            'api.openai.com/*'   => Http::response(['data' => [['embedding' => [1.0, 0.0, 0.0]]]], 200),
            'api.deepseek.com/*' => Http::response([
                'model' => 'deepseek-de-prueba', 'content' => [['type' => 'text', 'text' => 'Sí, tenemos. ¿Cuántos querés?']], 'usage' => ['input_tokens' => 100, 'output_tokens' => 20],
            ], 200),
            '*' => Http::response([], 200),
        ]);
    }

    /**
     * Un chat con un entrante del cliente, una saliente de la IA enviada hace `$minutos_la_saliente` y un último entrante.
     *
     * @param  string|null  $saliente  null = sin saliente.
     * @param  string  $entrante
     * @param  int  $minutos_la_saliente
     * @param  string  $telefono
     * @param  int|null  $client_id
     * @return \App\Models\WhatsappChat
     */
    protected function chat($saliente, $entrante, $minutos_la_saliente = 20, $telefono = null, $client_id = null)
    {
        $chat = WhatsappChat::create([
            'user_id' => $this->comercio->id, 'phone' => $telefono ?: '549341' . random_int(1000000, 9999999), 'client_id' => $client_id,
            'ai_enabled' => true, 'unread_count' => 1, 'last_message_at' => now(), 'last_inbound_at' => now(),
        ]);

        $primero = WhatsappChatMessage::create(['whatsapp_chat_id' => $chat->id, 'direction' => 'in', 'source' => 'cliente', 'body' => '¿Cuánto sale la manguera?']);
        DB::table('whatsapp_chat_messages')->where('id', $primero->id)->update(['created_at' => now()->subMinutes($minutos_la_saliente + 10)]);

        if (!is_null($saliente)) {
            $out = WhatsappChatMessage::create([
                'whatsapp_chat_id' => $chat->id, 'direction' => 'out', 'source' => 'ia', 'body' => $saliente, 'ai_status' => 'enviado', 'wa_message_id' => 'wamid.R1' . uniqid(),
            ]);
            DB::table('whatsapp_chat_messages')->where('id', $out->id)->update(['created_at' => now()->subMinutes($minutos_la_saliente)]);
        }

        $ultimo = WhatsappChatMessage::create(['whatsapp_chat_id' => $chat->id, 'direction' => 'in', 'source' => 'cliente', 'body' => $entrante]);
        DB::table('whatsapp_chat_messages')->where('id', $ultimo->id)->update(['created_at' => now()->subMinutes(1)]);

        (new WhatsappAgentScheduler())->cancel((int) $chat->id);

        return $chat;
    }

    /** Corre el job y devuelve cuántas llamadas hubo al modelo EN TOTAL en el test. */
    protected function correr($chat)
    {
        (new GenerateWhatsappAiReplyJob((int) $chat->id, (int) $chat->fresh()->ai_schedule_token))->handle(app(WhatsappAgentScheduler::class));

        $llamadas = 0;

        foreach (Http::recorded() as $par) {
            if (strpos($par[0]->url(), 'api.deepseek.com') !== false) {
                $llamadas++;
            }
        }

        return $llamadas;
    }

    /**
     * 🔴 CA L7 — El caso real (621/622): «De nada, Diego. Que tengas buen día.» minutos antes y «Igualmente»: no contesta. Es el guardián que no se puede perder.
     *
     * @test
     */
    public function el_caso_real_de_la_despedida_con_nombre_no_se_contesta()
    {
        $this->assertSame(0, $this->correr($this->chat('De nada, Diego. Que tengas buen día.', 'Igualmente', 5)));
    }

    /**
     * 🔴 Una saliente que saluda pero vende («¡Buen día! Tenemos cemento a $5.000. Si querés te lo reservo.») no es una despedida: «Dale» se contesta.
     *
     * @test
     */
    public function un_dale_despues_de_una_oferta_se_contesta()
    {
        $this->assertSame(0, $this->correr($this->chat('De nada, Diego. Que tengas buen día.', 'Igualmente', 5)), 'Primero: la regla de L7 sigue andando.');

        $this->assertSame(1, $this->correr($this->chat('¡Buen día! Tenemos cemento a $5.000. Si querés te lo reservo.', 'Dale', 20)));
    }

    /**
     * 🔴 La despedida de hace 3 días no cuenta: un «Igualmente» o un «Buen día» de hoy se contesta.
     *
     * @test
     */
    public function una_despedida_de_hace_dias_no_silencia_al_cliente()
    {
        $this->assertSame(0, $this->correr($this->chat('De nada, Diego. Que tengas buen día.', 'Igualmente', 5)), 'Primero: la regla de L7 sigue andando.');

        $this->assertSame(1, $this->correr($this->chat('De nada, Diego. Que tengas buen día.', 'Buen día', 3 * 24 * 60)));
    }

    /**
     * 🔴 L6 — Un chat vinculado a un cliente (client_id) con el teléfono de un proveedor es un cliente: contesta el modelo.
     *
     * @test
     */
    public function un_chat_vinculado_a_un_cliente_no_es_un_proveedor()
    {
        Provider::create(['name' => 'Distribuidora R1', 'user_id' => $this->comercio->id, 'phone' => '5493416010084']);
        $cliente = Client::create(['name' => 'Cliente R1', 'user_id' => $this->comercio->id]);

        $chat = $this->chat(null, 'Mañana andamos por la zona avisame si necesitan algo', 20, '5493416010084', $cliente->id);

        $this->assertSame(1, $this->correr($chat));
    }

    /**
     * 🔴 L6 — Si el teléfono es también el de un Client del dueño, no es un proveedor.
     *
     * @test
     */
    public function un_telefono_que_tambien_es_de_un_cliente_no_es_un_proveedor()
    {
        Provider::create(['name' => 'Distribuidora R1', 'user_id' => $this->comercio->id, 'phone' => '5493416010085']);
        Client::create(['name' => 'Cliente R1b', 'user_id' => $this->comercio->id, 'phone' => '+54 9 341 601-0085']);

        $chat = $this->chat(null, 'Hola, ¿tienen precio del cemento?', 20, '5493416010085');

        $this->assertSame(1, $this->correr($chat));
    }

    /**
     * 🔴 L6 — Un proveedor al que ya se le contestó la neutra y después pide precios o productos recibe respuesta normal; si sólo insiste sin pedir nada, sigue
     * callado.
     *
     * @test
     */
    public function el_proveedor_que_despues_pide_productos_recibe_respuesta()
    {
        Provider::create(['name' => 'Distribuidora R1', 'user_id' => $this->comercio->id, 'phone' => '5493416010086']);

        $chat = $this->chat(null, 'Mañana andamos por la zona avisame si necesitan algo', 20, '5493416010086');

        $this->assertSame(0, $this->correr($chat), 'Primero: la respuesta neutra no llama al modelo.');

        $neutra = WhatsappChatMessage::where('whatsapp_chat_id', $chat->id)->where('direction', 'out')->where('source', 'ia')->first();
        WhatsappChatHelper::mark_ai_message_sent($neutra, 'wamid.NEUTRA84');

        WhatsappChatMessage::create(['whatsapp_chat_id' => $chat->id, 'direction' => 'in', 'source' => 'cliente', 'body' => 'Che, ¿viste mi mensaje?']);
        $this->assertSame(0, $this->correr($chat->fresh()), 'Si sólo insiste, sigue callado.');

        WhatsappChatMessage::create(['whatsapp_chat_id' => $chat->id, 'direction' => 'in', 'source' => 'cliente', 'body' => 'Necesito precios de cemento, ¿tienen stock?']);
        $this->assertSame(1, $this->correr($chat->fresh()), 'Si pide precios o productos, contesta el agente.');
    }
}
