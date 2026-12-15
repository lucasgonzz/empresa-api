<?php

namespace Tests\Feature\Whatsapp;

use App\Http\Controllers\Helpers\WhatsappChatHelper;
use App\Http\Controllers\Helpers\WhatsappContactoSinVentaHelper;
use App\Jobs\GenerateWhatsappAiReplyJob;
use App\Models\Client;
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
 * Misión asistente-diario-20261215-b (R12, D6) — un proveedor que le dice al comercio que le cotiza, aunque no esté cargado como proveedor, no es un
 * cliente.
 *
 * 🔴 EL CASO REAL (Ferre Total, chat 126, mensajes 741 y 797–802): un proveedor escribió «Dale ya te lo cotizo» y el agente le contestó como si fuera
 * un cliente que pide cotización. L6 (4.4.0) sólo cubre al contacto cuyo teléfono está en `providers`.
 *
 * Contrato: un entrante de los últimos 30 días que dice, en primera persona y sin «?», que le cotiza al comercio («te lo cotizo», «les cotizamos», «te
 * paso la cotización»), en un chat que no es de un cliente, se trata como un proveedor de L6: respuesta neutra sin llamar al modelo, consulta marcada
 * («Mensaje de proveedor (no está cargado)»), silencio mientras el chat siga en consulta y respuesta normal (con una nota al modelo) si después pide
 * como un cliente. NO aplica a «¿cómo cotizo el envío?», «¿me lo cotizás?», «te paso la lista» ni a un chat vinculado a un cliente.
 *
 * Nada sale a la red: el modelo es un Http::fake. PHP 7.4.
 *
 * @group whatsapp
 */
class Test91_Proveedor_no_cargado_que_cotiza_Test extends TestCase
{
    use DatabaseTransactions;
    use OtorgaAgentesIa;

    /** La respuesta neutra de L6. */
    const NEUTRA = 'Gracias, le paso tu mensaje al equipo del comercio.';

    /** @var User */
    protected $comercio;

    /** @var WhatsappBotConfig */
    protected $config;

    /** @var array Los cuerpos que salieron hacia el modelo, en orden. */
    protected $payloads = [];

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.deepseek.api_key' => 'clave-de-prueba']);
        config(['services.openai.api_key' => null]);
        config(['broadcasting.default' => 'null']);

        $this->comercio = User::create([
            'name'         => 'Comercio whatsapp 91',
            'company_name' => 'Ferretería 91',
            'email'        => 'whatsapp-91-' . uniqid() . '@test.local',
            'password'     => Hash::make('secret'),
        ]);

        $this->config = WhatsappBotConfig::create([
            'user_id'                  => $this->comercio->id,
            'kapso_api_key'            => 'kapso-91',
            'phone_number_id'          => '5491100000091',
            'webhook_secret'           => 'secreto-91',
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
            'api.deepseek.com/*' => function ($request) {
                $this->payloads[] = $request->data();

                return Http::response([
                    'model'   => 'deepseek-de-prueba',
                    'content' => [['type' => 'text', 'text' => 'Sí, tenemos de todo. ¿Qué querés ver?']],
                    'usage'   => ['input_tokens' => 100, 'output_tokens' => 20],
                ], 200);
            },
            '*' => Http::response([], 200),
        ]);
    }

    /** Chat nuevo del comercio con el entrante dado (con la antigüedad dada, en minutos). */
    protected function chat_que_escribe($mensaje, $client_id = null, $hace_minutos = 0, $telefono = null)
    {
        $chat = WhatsappChat::create([
            'user_id'         => $this->comercio->id,
            'phone'           => $telefono ?: '549341' . random_int(1000000, 9999999),
            'client_id'       => $client_id,
            'ai_enabled'      => true,
            'unread_count'    => 1,
            'last_message_at' => now(),
            'last_inbound_at' => now(),
        ]);

        $this->entrante($chat, $mensaje, $hace_minutos);

        return $chat;
    }

    /** Agrega un entrante al chat. */
    protected function entrante(WhatsappChat $chat, $texto, $hace_minutos = 0)
    {
        WhatsappChatMessage::create([
            'whatsapp_chat_id' => $chat->id,
            'direction'        => 'in',
            'source'           => 'cliente',
            'body'             => $texto,
            'created_at'       => now()->subMinutes($hace_minutos),
            'updated_at'       => now()->subMinutes($hace_minutos),
        ]);

        (new WhatsappAgentScheduler())->cancel((int) $chat->id);
    }

    /** Corre el job del chat y limpia los pedidos al modelo anteriores. */
    protected function correr_job(WhatsappChat $chat)
    {
        $this->payloads = [];

        $token = (int) $chat->fresh()->ai_schedule_token;
        (new GenerateWhatsappAiReplyJob((int) $chat->id, $token))->handle(app(WhatsappAgentScheduler::class));
    }

    /** Los salientes de la IA del chat. */
    protected function salientes_de_la_ia(WhatsappChat $chat)
    {
        return WhatsappChatMessage::where('whatsapp_chat_id', $chat->id)->where('direction', 'out')->where('source', 'ia')->orderBy('id')->get();
    }

    /**
     * 🔴 CA13 — Un contacto que NO está cargado como proveedor escribe «Dale ya te lo cotizo»: 0 llamadas al modelo, una respuesta neutra marcada
     * como consulta con «Mensaje de proveedor (no está cargado)». Después, «ya avise a los chicos que el miercoles pasas a retirar» con el chat en
     * consulta: silencio. Y si después pide como un cliente, se le contesta normal y el modelo recibe una nota de que le cotiza al comercio.
     *
     * @group whatsapp
     * @test
     */
    public function test_ca13_el_proveedor_no_cargado_recibe_la_respuesta_neutra()
    {
        $chat = $this->chat_que_escribe('Dale ya te lo cotizo', null, 30);

        $this->correr_job($chat);

        $this->assertCount(0, $this->payloads, 'A quien dice que le cotiza al comercio no se le consulta al modelo.');

        $salientes = $this->salientes_de_la_ia($chat);

        $this->assertCount(1, $salientes);
        $this->assertSame(self::NEUTRA, (string) $salientes[0]->body);
        $this->assertSame(WhatsappChat::FOLLOW_UP_CONSULTA, (string) $salientes[0]->ai_follow_up);
        $this->assertStringContainsString('Mensaje de proveedor (no está cargado)', (string) $salientes[0]->ai_follow_up_note);

        // La neutra salió: el chat queda en consulta. Un mensaje que no pide nada como cliente no se contesta.
        WhatsappChatHelper::mark_ai_message_sent($salientes[0], 'wamid.NEUTRA91');

        $this->entrante($chat, 'ya avise a los chicos que el miercoles pasas a retirar', 0);

        $this->correr_job($chat->fresh());

        $this->assertCount(0, $this->payloads, 'Con el chat en consulta no se llama al modelo.');
        $this->assertCount(1, $this->salientes_de_la_ia($chat), 'Y no hay otra saliente.');

        // Pide como un cliente: respuesta normal, con la nota de que quien escribe le cotiza al comercio.
        $this->entrante($chat, '¿cuánto sale el bulón de 3 pulgadas?', 0);

        $this->correr_job($chat->fresh());

        $this->assertCount(1, $this->payloads, 'Si pide como un cliente se le contesta.');
        $this->assertStringContainsString('le cotiza al comercio', json_encode($this->payloads[0]['messages'], JSON_UNESCAPED_UNICODE));
    }

    /**
     * 🔴 CA14 — No de más: «¿cómo cotizo el envío?», «¿me lo cotizás?» y «te paso la lista» se atienden con el modelo. Tampoco un chat vinculado a
     * un cliente (ni uno con el teléfono de un cliente del comercio) que dice «te lo cotizo».
     *
     * @group whatsapp
     * @test
     */
    public function test_ca14_un_cliente_que_habla_de_cotizar_se_atiende()
    {
        $cliente = Client::create(['name' => 'Cliente 91', 'user_id' => $this->comercio->id]);
        Client::create(['name' => 'Cliente 91b', 'user_id' => $this->comercio->id, 'phone' => '+54 9 341 601-0091']);

        $casos = [
            '¿cómo cotizo el envío?'                    => [null, null],
            '¿me lo cotizás?'                           => [null, null],
            'te paso la lista'                          => [null, null],
            'te lo cotizo'                              => [(int) $cliente->id, null],
            'dale, te lo cotizo mañana'                 => [null, '5493416010091'],
        ];

        foreach ($casos as $texto => $datos) {
            $chat = $this->chat_que_escribe($texto, $datos[0], 0, $datos[1]);

            $this->correr_job($chat);

            $this->assertCount(1, $this->payloads, '«' . $texto . '»: se atiende con el modelo.');

            $salientes = $this->salientes_de_la_ia($chat);

            $this->assertCount(1, $salientes);
            $this->assertSame('Sí, tenemos de todo. ¿Qué querés ver?', (string) $salientes[0]->body, '«' . $texto . '»: la respuesta es la del modelo, no la neutra.');
            $this->assertStringNotContainsString('le cotiza al comercio', json_encode($this->payloads[0]['messages'], JSON_UNESCAPED_UNICODE), '«' . $texto . '»: sin la nota de proveedor.');
        }
    }

    /**
     * 🔴 CA13/CA14 (detector) — `cotiza_al_comercio()`: primera persona hacia el comercio, sin «?», de los últimos 30 días.
     *
     * @group whatsapp
     * @test
     */
    public function test_ca13_el_detector_de_quien_cotiza_al_comercio()
    {
        $si = [
            'Dale ya te lo cotizo',
            'te lo cotizamos hoy',
            'les cotizo mañana la mercadería',
            'te la cotizo y te aviso',
            'ya les cotice, les mando todo',
        ];

        foreach ($si as $texto) {
            $this->assertTrue(WhatsappContactoSinVentaHelper::cotiza_al_comercio($this->chat_que_escribe($texto)), '«' . $texto . '» le cotiza al comercio.');
        }

        $no = [
            '¿cómo cotizo el envío?',
            '¿me lo cotizás?',
            'te paso la lista',
            'cotizame los bulones',
            '¿te lo cotizo?',
            'necesito la lista de precios',
            'hola buen día',
            'te paso la cotización que me hicieron en otro lado a ver si me la mejoran',
            'te mando la cotizacion que me pasaron ustedes ayer, quiero confirmar el pedido',
            'les paso mi cotizacion hoy',
        ];

        foreach ($no as $texto) {
            $this->assertFalse(WhatsappContactoSinVentaHelper::cotiza_al_comercio($this->chat_que_escribe($texto)), '«' . $texto . '» no le cotiza al comercio.');
        }

        // Dicho hace más de 30 días ya no cuenta.
        $this->assertFalse(WhatsappContactoSinVentaHelper::cotiza_al_comercio($this->chat_que_escribe('Dale ya te lo cotizo', null, 31 * 24 * 60)));

        // Un chat de un cliente nunca.
        $cliente = Client::create(['name' => 'Cliente 91c', 'user_id' => $this->comercio->id]);
        $this->assertFalse(WhatsappContactoSinVentaHelper::cotiza_al_comercio($this->chat_que_escribe('Dale ya te lo cotizo', (int) $cliente->id)));
    }

    /**
     * 🔴 RONDA 2 (punto 2) — Si el mismo mensaje que dice «te lo cotizo» además pide como un cliente (quiero, pedido, precio...), se lo atiende normal:
     * respuesta del modelo, no la neutra.
     *
     * @group whatsapp
     * @test
     */
    public function test_r2_si_ademas_pide_como_cliente_se_atiende_normal()
    {
        foreach (['te lo cotizo, quiero confirmar el pedido', 'dale ya te lo cotizo, cuanto sale el bulon?'] as $texto) {
            $chat = $this->chat_que_escribe($texto);

            $this->correr_job($chat);

            $this->assertCount(1, $this->payloads, '«' . $texto . '»: se atiende con el modelo.');
            $this->assertSame('Sí, tenemos de todo. ¿Qué querés ver?', (string) $this->salientes_de_la_ia($chat)[0]->body);
        }
    }
}
