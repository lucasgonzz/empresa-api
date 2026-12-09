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
 * Misión asistente-diario-20261209, ronda 2 (68, J5): el monto con su condición se rescata aunque no lleve «porque», y también un precio ya dicho en el chat.
 */
class Test68_Regla_de_envio_monto_con_condicion_sin_conector_Test extends TestCase
{
    use DatabaseTransactions;
    use OtorgaAgentesIa;

    /** Frase fija que el filtro agrega cuando deriva. */
    const FRASE = 'El costo de envío y el total final los confirma el equipo en breve.';

    /** Regla de Truvari (la de los tests 45 y 46). */
    const REGLA = "Envío sin cargo en Córdoba capital con compras desde \$80.000.\nEn Córdoba capital, para compras de menos de \$80.000, el envío cuesta \$7.000.\nA La Calera, Villa Allende y Carlos Paz se suma el peaje.";

    /** Regla de venta del caso. */
    const REGLA_DE_VENTA = 'Vendemos por caja de 6 botellas; compra mínima de una caja.';

    /** @var User */
    protected $comercio;

    /** @var WhatsappBotConfig */
    protected $config;

    /** @var string Lo que contesta el modelo. */
    protected $texto_de_la_ia = 'Claro.';

    /** @var array Los cuerpos que salieron hacia el modelo (el último es el del turno). */
    protected $payloads = [];

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.anthropic.api_key' => 'clave-de-prueba']);
        config(['services.openai.api_key' => null]);
        config(['broadcasting.default' => 'null']);

        $this->comercio = User::create([
            'name'         => 'Comercio whatsapp 63',
            'company_name' => 'Ferreteria 63',
            'email'        => 'whatsapp-63-' . uniqid() . '@test.local',
            'password'     => Hash::make('secret'),
        ]);

        $this->config = WhatsappBotConfig::create([
            'user_id'                  => $this->comercio->id,
            'kapso_api_key'            => 'kapso-63',
            'phone_number_id'          => '5491100000063',
            'webhook_secret'           => 'secreto-63',
            'is_active'                => true,
            'ai_enabled_default'       => true,
            'ai_confirm_delay_seconds' => 120,
            'derivar_cotizacion_envio' => false,
        ]);

        $this->otorgar_agentes_ia($this->comercio);

        Queue::fake();
        Event::fake();

        Http::fake([
            'api.openai.com/*'    => Http::response(['data' => [['embedding' => [1.0, 0.0, 0.0]]]], 200),
            'api.anthropic.com/*' => function ($request) {
                $this->payloads[] = $request->data();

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
     * Carga la regla de envío (null = sin regla) y el flag del filtro.
     *
     * @param  string|null  $regla
     * @param  bool  $flag
     * @return void
     */
    protected function cargar_regla($regla, $flag = false)
    {
        $this->config->shipping_rule            = $regla;
        $this->config->derivar_cotizacion_envio = $flag;
        $this->config->save();
    }

    /**
     * Chat nuevo con mensajes entrantes sin responder.
     *
     * @param  array<int, string>  $textos
     * @return WhatsappChat
     */
    protected function chat_con($textos)
    {
        $chat = WhatsappChat::create([
            'user_id'         => $this->comercio->id,
            'phone'           => '549341' . random_int(1000000, 9999999),
            'ai_enabled'      => true,
            'unread_count'    => 1,
            'last_message_at' => now(),
            'last_inbound_at' => now(),
        ]);

        foreach ($textos as $texto) {
            $this->mensaje($chat, 'in', $texto);
        }

        return $chat;
    }

    /**
     * Agrega un mensaje al chat (los salientes son de la IA) y bumpea el token de debounce.
     *
     * @param  WhatsappChat  $chat
     * @param  string  $direccion
     * @param  string  $texto
     * @return void
     */
    protected function mensaje(WhatsappChat $chat, $direccion, $texto)
    {
        WhatsappChatMessage::create([
            'whatsapp_chat_id' => $chat->id,
            'direction'        => $direccion,
            'source'           => $direccion === 'in' ? 'cliente' : 'ia',
            'body'             => $texto,
        ]);

        (new WhatsappAgentScheduler())->cancel((int) $chat->id);
    }

    /**
     * Corre el job y devuelve la respuesta guardada (la saliente más nueva).
     *
     * @param  WhatsappChat  $chat
     * @return WhatsappChatMessage
     */
    protected function correr_job(WhatsappChat $chat)
    {
        $token = (int) $chat->fresh()->ai_schedule_token;
        (new GenerateWhatsappAiReplyJob((int) $chat->id, $token))->handle(app(WhatsappAgentScheduler::class));

        $mensaje = WhatsappChatMessage::where('whatsapp_chat_id', $chat->id)->where('direction', 'out')->orderBy('id', 'DESC')->first();

        $this->assertNotNull($mensaje, 'El job tenía que dejar una respuesta.');

        return $mensaje;
    }

    /**
     * El `system` del último pedido al modelo.
     *
     * @return string
     */
    protected function ultimo_system()
    {
        return (string) $this->payloads[count($this->payloads) - 1]['system'];
    }

    /**
     * Cuerpo de la respuesta del modelo con un turno nuevo (limpia el estado de «esperando confirmación» del anterior).
     *
     * @param  string  $texto_del_modelo
     * @return WhatsappChatMessage
     */
    protected function responder_con($texto_del_modelo)
    {
        WhatsappChatMessage::query()->update(['ai_status' => null]);

        $this->texto_de_la_ia = $texto_del_modelo;

        return $this->correr_job($this->chat_con(['¿Cuánto sale el envío a Córdoba capital?']));
    }

    /**
     * 🔴 Los dos giros que hoy se derivan por no traer «porque»: el monto y el umbral están en la regla.
     *
     * @group whatsapp
     * @test
     */
    public function test_el_monto_con_su_condicion_llega_aunque_no_diga_porque()
    {
        foreach ([false, true] as $flag) {

            $this->cargar_regla(self::REGLA, $flag);

            $mensaje = $this->responder_con('Sí, tiene costo de envío: $7.000 para pedidos que no superen los $80.000.');

            $this->assertSame('Sí, tiene costo de envío: $7.000 para pedidos que no superen los $80.000.', $mensaje->body, 'flag ' . ($flag ? 'prendido' : 'apagado') . '. Salió: «' . $mensaje->body . '»');
        }
    }

    /**
     * 🔴 Un precio que ya se dijo en el chat (el de un mensaje del cliente) no cuenta como importe inventado: «su pedido de $18.000».
     *
     * @group whatsapp
     * @test
     */
    public function test_un_precio_ya_dicho_en_el_chat_no_se_deriva()
    {
        $this->cargar_regla(self::REGLA, false);

        WhatsappChatMessage::query()->update(['ai_status' => null]);

        $this->texto_de_la_ia = 'El envío cuesta $7.000 porque su pedido de $18.000 no supera los $80.000.';

        $mensaje = $this->correr_job($this->chat_con(['Quiero la caja de Malbec que sale $18.000, ¿cuánto sale el envío a Córdoba capital?']));

        $this->assertSame('El envío cuesta $7.000 porque su pedido de $18.000 no supera los $80.000.', $mensaje->body, 'Salió: «' . $mensaje->body . '»');
    }

    /**
     * 🔴 Pero un importe que ni la regla ni el chat dijeron se sigue derivando, y un monto sin ninguna condición también.
     *
     * @group whatsapp
     * @test
     */
    public function test_lo_que_ni_la_regla_ni_el_chat_dijeron_se_deriva()
    {
        $this->cargar_regla(self::REGLA, false);

        $ajeno = $this->responder_con('Sí, tiene costo de envío: $9.500 para pedidos que no superen los $80.000.');

        $this->assertSame(0, strpos((string) $ajeno->body, self::FRASE), 'Salió: «' . $ajeno->body . '»');

        $sin_condicion = $this->responder_con('El envío cuesta $7.000.');

        $this->assertSame(0, strpos((string) $sin_condicion->body, self::FRASE), 'Salió: «' . $sin_condicion->body . '»');
    }
}
