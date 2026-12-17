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
 * Misión asistente-diario-20261217 (tanda B), unidad B7 / W17 — quien le ofrece una visita al comercio no es un cliente.
 *
 * 🔴 EL CASO REAL. Un contacto que no estaba cargado como proveedor escribió «Buen día! Cómo están? Mañana andamos por la zona, avisame si necesitan
 * algo» y el agente le contestó, escrito por el modelo, que el comercio no necesitaba nada: algo que sólo el equipo puede decir. R12 (15/12) ya cubría a
 * quien dice que le cotiza («te lo cotizo»); la oferta de una visita no entraba, y `NOT_A_CUSTOMER_RULE` no prohibía opinar sobre lo que el comercio necesita.
 *
 * Contrato (PLAN §2 B7 y §6 CA20): `cotiza_al_comercio()` reconoce también el ofrecimiento de visita, con las DOS señales en la MISMA oración y sin pregunta
 * en esa oración: «(andamos|ando|estamos|pasamos) por la zona» y «(avisame|avisanos|avisen|avisá) si (necesitan|precisan|les hace falta)». El «?» se mira
 * por oración sólo para esta frase (el saludo «Como estan?» no la anula); la de «te lo cotizo» queda igual. Reusa la respuesta neutra, la nota y las
 * exclusiones de R12: un chat vinculado a un cliente, o con el teléfono de un cliente del comercio, se atiende como cliente. Y la regla del prompt que
 * dice qué hacer con quien ofrece algo suma: no digas si el comercio necesita o no necesita algo, eso lo ve el equipo.
 *
 * Los casos negativos (frases parecidas que SE ATIENDEN como cliente) ya nacen en verde: son la no regresión. Nada sale a la red: el modelo es un Http::fake.
 * PHP 7.4.
 *
 * @group whatsapp
 */
class Test180_Proveedor_que_ofrece_visita_Test extends TestCase
{
    use DatabaseTransactions;
    use OtorgaAgentesIa;

    /** La respuesta neutra de L6 y R12. */
    const NEUTRA = 'Gracias, le paso tu mensaje al equipo del comercio.';

    /** El mensaje del caso real, anonimizado. */
    const OFERTA_DE_VISITA = 'Buen diaaaa! Como estan? Mañana andamos por la zona avisame si necesitan algo';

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
            'name'         => 'Comercio whatsapp 180',
            'company_name' => 'Ferretería 180',
            'email'        => 'whatsapp-180-' . uniqid() . '@test.local',
            'password'     => Hash::make('secret'),
        ]);

        $this->config = WhatsappBotConfig::create([
            'user_id'                  => $this->comercio->id,
            'kapso_api_key'            => 'kapso-180',
            'phone_number_id'          => '5491100000180',
            'webhook_secret'           => 'secreto-180',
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
     * 🔴 CA20 — Un contacto que NO está cargado escribe el ofrecimiento de visita (con un «?» en el saludo, en otra oración): 0 llamadas al modelo, la respuesta
     * neutra fija marcada como consulta con «Mensaje de proveedor (no está cargado)», y el chat queda en consulta (el siguiente mensaje que no pide nada
     * no se contesta).
     *
     * @group whatsapp
     * @test
     */
    public function test_ca20_quien_ofrece_una_visita_recibe_la_respuesta_neutra()
    {
        $chat = $this->chat_que_escribe(self::OFERTA_DE_VISITA, null, 30);

        $this->correr_job($chat);

        $this->assertCount(0, $this->payloads, 'A quien ofrece una visita no se le consulta al modelo.');

        $salientes = $this->salientes_de_la_ia($chat);

        $this->assertCount(1, $salientes);
        $this->assertSame(self::NEUTRA, (string) $salientes[0]->body);
        $this->assertSame(WhatsappChat::FOLLOW_UP_CONSULTA, (string) $salientes[0]->ai_follow_up);
        $this->assertStringContainsString('Mensaje de proveedor (no está cargado)', (string) $salientes[0]->ai_follow_up_note);

        // La neutra salió: el chat queda en consulta y un mensaje que no pide nada como cliente no se contesta.
        WhatsappChatHelper::mark_ai_message_sent($salientes[0], 'wamid.NEUTRA180');

        $this->entrante($chat, 'dale, cualquier cosa me escriben', 0);

        $this->correr_job($chat->fresh());

        $this->assertCount(0, $this->payloads, 'Con el chat en consulta no se llama al modelo.');
        $this->assertCount(1, $this->salientes_de_la_ia($chat), 'Y no hay otra saliente.');
    }

    /**
     * 🔴 CA20 (variantes) — Otras formas del mismo ofrecimiento, con las dos señales en la misma oración o en oraciones seguidas sin pregunta, también
     * reciben la neutra.
     *
     * @group whatsapp
     * @test
     */
    public function test_ca20_otras_formas_del_mismo_ofrecimiento()
    {
        $casos = [
            'Hola! Estamos por la zona el jueves, avisanos si precisan algo',
            'Pasamos por la zona mañana. Avisen si les hace falta algo',
            'Buenas tardes, ando por la zona toda la semana, avisame si necesitan mercadería',
        ];

        foreach ($casos as $texto) {

            $chat = $this->chat_que_escribe($texto, null, 30);

            $this->correr_job($chat);

            $this->assertCount(0, $this->payloads, '«' . $texto . '»: no se consulta al modelo.');

            $salientes = $this->salientes_de_la_ia($chat);

            $this->assertCount(1, $salientes, '«' . $texto . '»');
            $this->assertSame(self::NEUTRA, (string) $salientes[0]->body, '«' . $texto . '»: la respuesta es la neutra.');
        }
    }

    /**
     * 🔴 CA20 (no de más) — Frases parecidas que se atienden como un cliente: la visita con una pregunta de producto en la misma oración, el «avisame si
     * necesitan» sin la visita, la visita sin el «avisame», y el ofrecimiento que además pide como un cliente. Se contesta con el modelo.
     *
     * @group whatsapp
     * @test
     */
    public function test_ca20_las_frases_parecidas_se_atienden_como_clientes()
    {
        $casos = [
            'mañana ando por la zona, ¿tienen cemento?',
            'avisame si necesitan algún dato más',
            'mañana ando por la zona, paso a buscar el pedido',
            'ando por la zona, avisame si necesitan que les lleve el pedido, ¿llegan hoy los tornillos?',
            'Mañana andamos por la zona avisame si necesitan algo, quiero confirmar el pedido',
        ];

        foreach ($casos as $texto) {

            $chat = $this->chat_que_escribe($texto);

            $this->correr_job($chat);

            $this->assertCount(1, $this->payloads, '«' . $texto . '»: se atiende con el modelo.');

            $salientes = $this->salientes_de_la_ia($chat);

            $this->assertCount(1, $salientes);
            $this->assertSame('Sí, tenemos de todo. ¿Qué querés ver?', (string) $salientes[0]->body, '«' . $texto . '»: la respuesta es la del modelo, no la neutra.');
        }
    }

    /**
     * 🔴 CA20 (exclusiones de R12) — El mismo mensaje del caso real dicho desde un chat vinculado a un cliente, o desde el teléfono de un cliente cargado,
     * se atiende como cliente: nunca se lo trata como un proveedor.
     *
     * @group whatsapp
     * @test
     */
    public function test_ca20_un_cliente_cargado_que_dice_lo_mismo_se_atiende()
    {
        $vinculado = Client::create(['name' => 'Cliente 180', 'user_id' => $this->comercio->id]);
        Client::create(['name' => 'Cliente 180b', 'user_id' => $this->comercio->id, 'phone' => '+54 9 341 601-0180']);

        $casos = [
            'vinculado'          => [(int) $vinculado->id, null],
            'teléfono de cliente' => [null, '5493416010180'],
        ];

        foreach ($casos as $quien => $datos) {

            $chat = $this->chat_que_escribe(self::OFERTA_DE_VISITA, $datos[0], 0, $datos[1]);

            $this->correr_job($chat);

            $this->assertCount(1, $this->payloads, $quien . ': se atiende con el modelo.');
            $this->assertSame('Sí, tenemos de todo. ¿Qué querés ver?', (string) $this->salientes_de_la_ia($chat)[0]->body, $quien . ': la respuesta es la del modelo.');
        }
    }

    /**
     * 🔴 CA20 (detector) — `cotiza_al_comercio()` reconoce el ofrecimiento de visita (las dos señales, en la misma oración, sin pregunta en ESA oración) y
     * deja pasar lo parecido. Lo de «te lo cotizo» sigue igual.
     *
     * @group whatsapp
     * @test
     */
    public function test_ca20_el_detector_de_quien_ofrece_una_visita()
    {
        $si = [
            self::OFERTA_DE_VISITA,
            'ando por la zona, avisame si necesitan algo',
            'Estamos por la zona el jueves, avisanos si precisan algo',
            'Pasamos por la zona mañana. Avisen si les hace falta algo',
            // Lo de R12 sigue valiendo.
            'Dale ya te lo cotizo',
        ];

        foreach ($si as $texto) {

            $this->assertTrue(WhatsappContactoSinVentaHelper::cotiza_al_comercio($this->chat_que_escribe($texto)), '«' . $texto . '» es un ofrecimiento que va al equipo.');
        }

        $no = [
            'mañana ando por la zona, ¿tienen cemento?',
            'avisame si necesitan algún dato más',
            'mañana ando por la zona, paso a buscar el pedido',
            'ando por la zona, avisame si necesitan que les lleve el pedido, ¿llegan hoy los tornillos?',
            '¿andan por la zona? avisame si necesitan algo',
            'necesito saber si andan por la zona',
            'hola buen día',
        ];

        foreach ($no as $texto) {

            $this->assertFalse(WhatsappContactoSinVentaHelper::cotiza_al_comercio($this->chat_que_escribe($texto)), '«' . $texto . '» no es un ofrecimiento de visita.');
        }

        // Un chat de un cliente nunca.
        $cliente = Client::create(['name' => 'Cliente 180c', 'user_id' => $this->comercio->id]);

        $this->assertFalse(WhatsappContactoSinVentaHelper::cotiza_al_comercio($this->chat_que_escribe(self::OFERTA_DE_VISITA, (int) $cliente->id)));
    }

    /**
     * 🔴 CA20 (prompt) — La regla de quien ofrece algo al comercio viaja en el prompt y suma que no se diga si el comercio necesita o no necesita algo (eso lo
     * ve el equipo). Se mira en un turno normal de un cliente.
     *
     * @group whatsapp
     * @test
     */
    public function test_ca20_la_regla_del_prompt_no_opina_sobre_lo_que_necesita_el_comercio()
    {
        $chat = $this->chat_que_escribe('¿cuánto sale el bulón de 3 pulgadas?');

        $this->correr_job($chat);

        $this->assertCount(1, $this->payloads);

        $prompt = json_encode($this->payloads[0]['system'], JSON_UNESCAPED_UNICODE);

        $this->assertStringContainsString('necesita o no necesita', $prompt, 'La regla le dice al modelo que no opine sobre lo que el comercio necesita.');
    }

    /**
     * 🔴 R2 — El aviso sólo cuenta si después de «necesitan / precisan / les hace falta» viene «algo», «alguna cosa», «mercadería», «reponer» o el final de la
     * frase; y nunca si el mensaje habla de retirar, transferencia, pago, comprobante, pedido, compra, turno, presupuesto o «mis datos». Un cliente que avisa que
     * pasa a retirar lo que pagó se atiende como cliente.
     *
     * @group whatsapp
     * @test
     */
    public function test_r2_el_aviso_acotado_y_los_clientes_que_pagaron_o_retiran()
    {
        $clientes = [
            'Ya hice la transferencia. Mañana ando por la zona y lo retiro. Avisame si necesitan el comprobante',
            'Mañana ando por la zona, avisame si necesitan mis datos',
            'Ando por la zona, avisame si necesitan que pase a pagar',
            'Estamos por la zona, avisanos si necesitan el presupuesto',
            'Ando por la zona, avisame si necesitan que retire el pedido',
            'Ando por la zona, avisame si necesitan la compra',
            'Pasamos por la zona, avisen si les hace falta turno',
        ];

        foreach ($clientes as $texto) {

            $this->assertFalse(WhatsappContactoSinVentaHelper::cotiza_al_comercio($this->chat_que_escribe($texto)), '«' . $texto . '» es un cliente.');
        }

        $proveedores = [
            'Ando por la zona, avisame si necesitan',
            'Estamos por la zona, avisanos si precisan mercadería',
            'Pasamos por la zona, avisen si necesitan reponer',
            'Mañana ando por la zona, avisame si necesitan alguna cosa',
        ];

        foreach ($proveedores as $texto) {

            $this->assertTrue(WhatsappContactoSinVentaHelper::cotiza_al_comercio($this->chat_que_escribe($texto)), '«' . $texto . '» es un ofrecimiento.');
        }

        // Y por el job: al cliente que retira se lo atiende con el modelo.
        $chat = $this->chat_que_escribe($clientes[0]);

        $this->correr_job($chat);

        $this->assertCount(1, $this->payloads, 'Se atiende con el modelo.');
        $this->assertSame('Sí, tenemos de todo. ¿Qué querés ver?', (string) $this->salientes_de_la_ia($chat)[0]->body);
    }
}
