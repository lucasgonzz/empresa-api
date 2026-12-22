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
 * Misión asistente-diario-20261222 (AA6, CA12 y CA13) — el proveedor que contesta un pedido de lista de precios.
 *
 * El caso real (chats 115, 164, 166 y 167): el comercio pidió la lista desde el celular y la contestación del
 * proveedor se trató como la de un cliente.
 *
 * Molde: 91_. Nada sale a la red. PHP 7.4.
 *
 * @group whatsapp
 */
class AA22_7_Proveedor_que_contesta_pedido_de_lista_Test extends TestCase
{
    use DatabaseTransactions;
    use OtorgaAgentesIa;

    /** Lo que contesta el proveedor. */
    const RESPUESTA_DEL_PROVEEDOR = 'Hola buenos días ahí te envié la lista de precios vigente Diciembre 2026';

    /** El pedido real del comercio (chat 164). */
    const PEDIDO_164 = 'buenos dias podria pedirte la lista de precio sabana actualizada porfavor';

    /** @var User */
    protected $comercio;

    /** @var array Cuerpos hacia el modelo. */
    protected $payloads = [];

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.deepseek.api_key' => 'clave-de-prueba']);
        config(['services.openai.api_key' => null]);
        config(['broadcasting.default' => 'null']);

        $this->comercio = User::create([
            'name'         => 'Comercio whatsapp AA22-7',
            'company_name' => 'Ferretería AA22',
            'email'        => 'whatsapp-aa22-7-' . uniqid() . '@test.local',
            'password'     => Hash::make('secret'),
        ]);

        WhatsappBotConfig::create([
            'user_id'                  => $this->comercio->id,
            'kapso_api_key'            => 'kapso-aa22-7',
            'phone_number_id'          => '5491100000227',
            'webhook_secret'           => 'secreto-aa22-7',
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

    /**
     * CA12: el comercio pidió la lista desde el celular hace 2 días: respuesta fija sin modelo y seguimiento.
     *
     * @test
     */
    public function ca12_lista_pedida_desde_el_celular()
    {
        $chat = $this->chat();
        $this->saliente($chat, self::PEDIDO_164, 'celular', 48);
        $this->entrante($chat, self::RESPUESTA_DEL_PROVEEDOR);

        $this->correr_job($chat);

        $this->assert_respuesta_de_proveedor($chat);
    }

    /**
     * CA12: aunque el último saliente sea un «gracias!», y con las otras dos formas reales de pedir la lista.
     *
     * @test
     */
    public function ca12_con_gracias_del_comercio_en_el_medio()
    {
        $pedidos = [
            'necesitaria si me envias los precios actualizados por favor',
            'te puedo pedir si me envias la lista de precio actualizada',
        ];

        foreach ($pedidos as $pedido) {
            $chat = $this->chat();
            $this->saliente($chat, $pedido, 'celular', 48);
            $this->saliente($chat, 'gracias!', 'celular', 24);
            $this->entrante($chat, self::RESPUESTA_DEL_PROVEEDOR);

            $this->correr_job($chat);

            $this->assert_respuesta_de_proveedor($chat, $pedido);
        }
    }

    /**
     * CA12: un segundo mensaje del proveedor no se contesta.
     *
     * @test
     */
    public function ca12_segundo_mensaje_calla()
    {
        $chat = $this->chat();
        $this->saliente($chat, self::PEDIDO_164, 'celular', 48);
        $this->entrante($chat, self::RESPUESTA_DEL_PROVEEDOR);
        $this->correr_job($chat);

        $this->assert_respuesta_de_proveedor($chat);

        WhatsappChatHelper::mark_ai_message_sent($this->de_la_ia($chat)->first(), 'wamid.AA22.7');

        $this->entrante($chat, 'Si me transfieren la boleta, tiene un 10%');
        $this->correr_job($chat->fresh());

        $this->assertCount(0, $this->payloads, 'Con el chat en consulta no se llama al modelo.');
        $this->assertCount(1, $this->de_la_ia($chat), 'Y no hay otra saliente.');
    }

    /**
     * CA13 (negativos, pasan hoy): ninguno de estos casos es un proveedor; se llama al modelo.
     *
     * @test
     */
    public function ca13_negativos()
    {
        $casos = [
            'el comercio pasa su lista'  => ['te paso la lista de precios', 'celular', 48, false],
            'pide otra cosa'             => ['me pasás tu dirección', 'celular', 48, false],
            'pedido de hace 8 días'      => [self::PEDIDO_164, 'celular', 192, false],
            'lo escribió la IA'          => [self::PEDIDO_164, 'ia', 48, false],
            'chat vinculado a un cliente' => [self::PEDIDO_164, 'celular', 48, true],
        ];

        foreach ($casos as $nombre => $caso) {
            list($texto, $source, $horas, $es_cliente) = $caso;

            $cliente_id = $es_cliente ? Client::create(['name' => 'Cliente AA22', 'user_id' => $this->comercio->id])->id : null;

            $chat = $this->chat($cliente_id);
            $this->saliente($chat, $texto, $source, $horas);
            $this->entrante($chat, self::RESPUESTA_DEL_PROVEEDOR);

            $this->correr_job($chat);

            $this->assertCount(1, $this->payloads, 'Se atiende con el modelo: ' . $nombre);
        }
    }

    // ---------------------------------------------------------------------

    /**
     * La respuesta fija de proveedor, sin modelo, con el chat en seguimiento.
     *
     * @param  \App\Models\WhatsappChat  $chat
     * @param  string  $caso
     * @return void
     */
    protected function assert_respuesta_de_proveedor(WhatsappChat $chat, $caso = '')
    {
        $this->assertCount(0, $this->payloads, 'No se consulta al modelo. ' . $caso);

        $salientes = $this->de_la_ia($chat);

        $this->assertCount(1, $salientes, $caso);
        $this->assertSame(WhatsappContactoSinVentaHelper::RESPUESTA_A_PROVEEDOR, (string) $salientes[0]->body);
        $this->assertSame(WhatsappChat::FOLLOW_UP_CONSULTA, (string) $salientes[0]->ai_follow_up);
        $this->assertStringContainsString(WhatsappContactoSinVentaHelper::NOTA_DE_PROVEEDOR_NO_CARGADO, (string) $salientes[0]->ai_follow_up_note);
    }

    /** @return WhatsappChat */
    protected function chat($client_id = null)
    {
        return WhatsappChat::create([
            'user_id'         => $this->comercio->id,
            'phone'           => '549341' . random_int(1000000, 9999999),
            'client_id'       => $client_id,
            'ai_enabled'      => true,
            'unread_count'    => 1,
            'last_message_at' => now(),
            'last_inbound_at' => now(),
        ]);
    }

    /** Saliente del comercio (o de la IA), de hace `$horas`. */
    protected function saliente(WhatsappChat $chat, $texto, $source, $horas)
    {
        $this->mensaje($chat, 'out', $source, $texto, now()->subHours($horas));
    }

    /** Entrante del contacto, de ahora. */
    protected function entrante(WhatsappChat $chat, $texto)
    {
        $this->mensaje($chat, 'in', 'cliente', $texto, now());

        (new WhatsappAgentScheduler())->cancel((int) $chat->id);
    }

    /** Un mensaje con su fecha (`created_at` no es fillable en todos los casos: se fuerza). */
    protected function mensaje(WhatsappChat $chat, $direccion, $source, $texto, $fecha)
    {
        $mensaje = WhatsappChatMessage::create([
            'whatsapp_chat_id' => $chat->id,
            'direction'        => $direccion,
            'source'           => $source,
            'body'             => $texto,
        ]);

        $mensaje->forceFill(['created_at' => $fecha, 'updated_at' => $fecha])->save();
    }

    /** Corre el job y deja en `$this->payloads` sólo lo de esta corrida. */
    protected function correr_job(WhatsappChat $chat)
    {
        $this->payloads = [];

        $token = (int) $chat->fresh()->ai_schedule_token;
        (new GenerateWhatsappAiReplyJob((int) $chat->id, $token))->handle(app(WhatsappAgentScheduler::class));
    }

    /** Las salientes de la IA que se generaron en este test (las sembradas tienen más de una hora). */
    protected function de_la_ia(WhatsappChat $chat)
    {
        return WhatsappChatMessage::where('whatsapp_chat_id', $chat->id)->where('direction', 'out')->where('source', 'ia')->orderBy('id')->get();
    }
}
