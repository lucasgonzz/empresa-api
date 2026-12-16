<?php

namespace Tests\Feature\Whatsapp;

use App\Jobs\GenerateWhatsappAiReplyJob;
use App\Models\User;
use App\Models\WhatsappBotConfig;
use App\Models\WhatsappChat;
use App\Models\WhatsappChatMessage;
use App\Services\WhatsappAgentScheduler;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\Feature\AgentesIa\OtorgaAgentesIa;
use Tests\TestCase;

/**
 * Misión asistente-diario-20261216 — T6 / S13: el agente de clientes no insiste con una consulta que ya avisó.
 *
 * 🔴 EL CASO REAL (Ferre Total, chat 154, mensajes 851-858, 15/12/2026). Un cliente pidió «espuma base piletas de lona» y el agente contestó «no lo
 * tengo cargado en el catálogo… Lo consulto con el equipo y te confirmo» (852), y quedó la consulta abierta. Cuando el cliente siguió («necesito 10
 * m2», «por base pileta», «4,00 x 2,40»), el agente repitió en cuatro mensajes que no está en el catálogo y pidió medidas que no le servían para
 * contestar. Es el mismo defecto de siempre: nada le decía al modelo que ESE chat ya tiene la consulta avisada y esperando al equipo.
 *
 * Lo que fija este archivo (CA23):
 *  - con la consulta abierta (`follow_up = consulta`) y una respuesta del AGENTE en el historial que la prometió, el último mensaje del cliente
 *    viaja con la nota «ya le avisaste… no repitas que no está en el catálogo, no pidas más datos y no vuelvas a prometer»;
 *  - sin `follow_up`, con `follow_up = pedido`, sin promesa previa del agente (o prometida sólo por una persona o por el propio cliente), el
 *    payload es BYTE POR BYTE el de hoy;
 *  - la nota no cambia las marcas `[CONSULTA]` ni el estado del chat: sólo da contexto.
 * Que el modelo haga caso es consigna y no se prueba con un modelo real: se prueba cuándo viaja.
 *
 * Nada sale a la red: el modelo es un Http::fake. PHP 7.4.
 *
 * @group whatsapp
 */
class Test98_Consulta_ya_avisada_Test extends TestCase
{
    use DatabaseTransactions;
    use OtorgaAgentesIa;

    /** Lo que dice la nota. */
    const NOTA = 'Ya le avisaste que lo consultás y el equipo todavía no contestó';

    /** La primera respuesta real del agente (mensaje 852), con su promesa. */
    const PROMESA = "Hola. De espuma base para pileta de lona no lo tengo cargado en el catálogo, así que no te puedo confirmar medidas, espesor ni precio. Lo consulto con el equipo y te confirmo.\n\n¿Para qué pileta es (medidas o modelo) y qué espesor buscás? Con eso lo revisamos mejor.";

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
            'name'         => 'Comercio whatsapp 98',
            'company_name' => 'Ferretería 98',
            'email'        => 'whatsapp-98-' . uniqid() . '@test.local',
            'password'     => Hash::make('secret'),
        ]);

        $this->config = WhatsappBotConfig::create([
            'user_id'                  => $this->comercio->id,
            'kapso_api_key'            => 'kapso-98',
            'phone_number_id'          => '5491100000098',
            'webhook_secret'           => 'secreto-98',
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
                    'content' => [['type' => 'text', 'text' => 'Perfecto, lo sumo a la consulta.']],
                    'usage'   => ['input_tokens' => 100, 'output_tokens' => 20],
                ], 200);
            },
            '*' => Http::response([], 200),
        ]);

        // La hora del comercio entra al payload (nota de fecha): congelada, dos corridas iguales dan el mismo texto.
        Carbon::setTestNow(Carbon::parse('2026-12-16 10:00:00'));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    // ---------------------------------------------------------------------
    // Fixture
    // ---------------------------------------------------------------------

    /**
     * Un chat nuevo del comercio.
     *
     * @return WhatsappChat
     */
    protected function chat()
    {
        return WhatsappChat::create([
            'user_id'         => $this->comercio->id,
            'phone'           => '549341' . random_int(1000000, 9999999),
            'ai_enabled'      => true,
            'unread_count'    => 1,
            'last_message_at' => now(),
            'last_inbound_at' => now(),
        ]);
    }

    /**
     * Un mensaje del chat, `$hace_minutos` atrás. `$extra` pisa columnas (source, ai_follow_up, sent_by_user_id).
     *
     * @param  WhatsappChat  $chat
     * @param  string  $direccion  in | out
     * @param  string  $texto
     * @param  int  $hace_minutos
     * @param  array  $extra
     * @return void
     */
    protected function mensaje(WhatsappChat $chat, $direccion, $texto, $hace_minutos = 0, array $extra = [])
    {
        WhatsappChatMessage::create(array_merge([
            'whatsapp_chat_id' => $chat->id,
            'direction'        => $direccion,
            'source'           => $direccion === 'in' ? 'cliente' : 'ia',
            'body'             => $texto,
            'created_at'       => now()->subMinutes($hace_minutos),
            'updated_at'       => now()->subMinutes($hace_minutos),
        ], $extra));

        (new WhatsappAgentScheduler())->cancel((int) $chat->id);
    }

    /**
     * La charla real hasta «necesito 10 m2.», con la consulta que dejó la respuesta 852.
     *
     * @param  string|null  $follow_up  Cómo queda marcado el chat (consulta | pedido | null).
     * @param  string  $promesa  Lo que dijo el agente en la 852.
     * @param  array  $extra_de_la_promesa  Columnas del mensaje 852.
     * @return WhatsappChat
     */
    protected function chat_de_la_espuma($follow_up = 'consulta', $promesa = self::PROMESA, array $extra_de_la_promesa = [])
    {
        $chat = $this->chat();

        $this->mensaje($chat, 'in', 'Agradecere puedan decirma si tienen "espuma base piletas de lona" medidas, espesor y el valor. Muchas gracias', 70);
        $this->mensaje($chat, 'out', $promesa, 69, array_merge(['ai_follow_up' => $follow_up === 'consulta' ? 'consulta' : null], $extra_de_la_promesa));
        $this->mensaje($chat, 'in', 'necesito 10 m2.', 0);

        if (!is_null($follow_up)) {
            $chat->mark_follow_up($follow_up, 'espuma base para pileta de lona: medidas, espesor y precio');
            $chat->save();
        }

        return $chat->fresh();
    }

    /**
     * Corre el job del chat y devuelve lo que viajó al modelo (los turnos).
     *
     * @param  WhatsappChat  $chat
     * @return array
     */
    protected function turnos_de(WhatsappChat $chat)
    {
        $this->payloads = [];

        $token = (int) $chat->fresh()->ai_schedule_token;

        (new GenerateWhatsappAiReplyJob((int) $chat->id, $token))->handle(app(WhatsappAgentScheduler::class));

        $this->assertNotEmpty($this->payloads, 'El agente tenía que llamar al modelo.');

        return $this->payloads[0]['messages'];
    }

    /**
     * El texto del último turno (el del cliente, con las notas del servidor).
     *
     * @param  array  $turnos
     * @return string
     */
    protected function ultimo_turno(array $turnos)
    {
        $ultimo = $turnos[count($turnos) - 1];

        if (is_string($ultimo['content'])) {
            return $ultimo['content'];
        }

        $texto = '';

        foreach ((array) $ultimo['content'] as $bloque) {
            $texto .= isset($bloque['text']) ? $bloque['text'] . "\n" : '';
        }

        return $texto;
    }

    // =====================================================================
    // CA23
    // =====================================================================

    /**
     * 🔴 CA23 (a): con la consulta abierta y ya prometida, la nota viaja en el último turno (y sigue en el que viene, mientras la consulta siga
     * abierta). No cambia el estado del chat ni la marca de la consulta.
     *
     * @test
     */
    public function no_insiste_con_la_consulta_abierta()
    {
        $chat = $this->chat_de_la_espuma('consulta');

        $ultimo = $this->ultimo_turno($this->turnos_de($chat));

        $this->assertStringContainsString('necesito 10 m2.', $ultimo, 'El mensaje del cliente viaja intacto.');
        $this->assertStringContainsString(self::NOTA, $ultimo);
        $this->assertStringContainsString('no repitas que no está en el catálogo', $ultimo);
        $this->assertStringContainsString('no pidas más datos', $ultimo);
        $this->assertStringContainsString('no vuelvas a prometer', $ultimo);
        $this->assertStringContainsString('Si pregunta otra cosa, atendelo normal', $ultimo);

        // Sólo da contexto: la consulta sigue abierta como estaba.
        $this->assertSame('consulta', $chat->fresh()->follow_up);

        // El turno siguiente (el cliente sigue, el agente volvió a avisar): la nota sigue mientras la consulta esté abierta. Es otro chat con esa
        // misma historia: el job del primero dejó su respuesta esperando y no vuelve a llamar al modelo hasta que alguien la resuelva.
        $siguiente = $this->chat_de_la_espuma('consulta');
        $this->mensaje($siguiente, 'out', 'Quedó anotado para confirmártelo por este chat. Lo consulto con el equipo y te confirmo.', 0);
        $this->mensaje($siguiente, 'in', 'por base pileta', 0);

        $this->assertStringContainsString(self::NOTA, $this->ultimo_turno($this->turnos_de($siguiente)), 'En el turno siguiente, con la consulta todavía abierta.');
    }

    /**
     * 🔴 CA23 (b): sin `follow_up` (la atendió una persona, o nunca hubo), o con `follow_up = pedido`, el payload es BYTE POR BYTE el de hoy: el
     * mismo historial sin la marca de consulta viaja idéntico, y la nota no aparece.
     *
     * @test
     */
    public function sin_la_consulta_abierta_el_payload_es_el_de_hoy()
    {
        $sin_marca = $this->turnos_de($this->chat_de_la_espuma(null));
        $de_pedido = $this->turnos_de($this->chat_de_la_espuma('pedido'));

        $this->assertStringNotContainsString(self::NOTA, $this->ultimo_turno($sin_marca), 'Sin follow_up no hay nota.');
        $this->assertStringNotContainsString(self::NOTA, $this->ultimo_turno($de_pedido), 'Un pedido no es una consulta abierta.');
        $this->assertSame($sin_marca, $de_pedido, 'El mismo historial, otro tipo de marca: el payload no cambia.');
    }

    /**
     * CA23 (c): la consulta está abierta pero ningún mensaje del AGENTE la prometió (el historial trae sólo respuestas sin promesa, o la promesa
     * es de una persona del comercio o la dijo el propio cliente): sin nota, y el payload es el mismo que sin la marca.
     *
     * @test
     */
    public function sin_una_promesa_del_agente_en_el_historial_no_hay_nota()
    {
        $casos = [
            'el agente contestó sin prometer' => ['Hola. De espuma base para pileta de lona no lo tengo cargado en el catálogo. ¿Para qué pileta es?', []],
            'la promesa es de una persona' => [self::PROMESA, ['source' => 'celular']],
            'la promesa la editó una persona' => [self::PROMESA, ['sent_by_user_id' => 12345]],
        ];

        foreach ($casos as $descripcion => $caso) {

            $abierta = $this->turnos_de($this->chat_de_la_espuma('consulta', $caso[0], $caso[1]));
            $cerrada = $this->turnos_de($this->chat_de_la_espuma(null, $caso[0], $caso[1]));

            $this->assertStringNotContainsString(self::NOTA, $this->ultimo_turno($abierta), 'Caso «' . $descripcion . '»: sin nota.');
            $this->assertSame($cerrada, $abierta, 'Caso «' . $descripcion . '»: el payload es el de hoy.');
        }

        // El cliente que dice «lo consulto y te confirmo» no es el agente prometiendo.
        $chat = $this->chat();
        $this->mensaje($chat, 'in', 'Lo consulto con mi socio y te confirmo si necesito más', 70);
        $this->mensaje($chat, 'out', 'Dale, avisame.', 69);
        $this->mensaje($chat, 'in', 'necesito 10 m2.', 0);
        $chat->mark_follow_up('consulta', 'algo');
        $chat->save();

        $this->assertStringNotContainsString(self::NOTA, $this->ultimo_turno($this->turnos_de($chat->fresh())), 'Lo prometió el cliente, no el agente.');
    }
}
