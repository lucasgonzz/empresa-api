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
 * Misión asistente-diario-20261222, revisión 1 (AA6) — el comercio le manda SU lista a un cliente: ese cliente no es un
 * proveedor y se lo atiende con el modelo. Nada sale a la red. PHP 7.4.
 *
 * @group whatsapp
 */
class AA22_10_Lista_que_el_comercio_entrega_Test extends TestCase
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
     * Mensajes del comercio a un cliente que nombran la lista y además traen un pedido o «necesito».
     *
     * @test
     */
    public function el_comercio_entrega_su_lista_y_el_cliente_se_atiende()
    {
        $salientes = [
            'Hola! Te paso la lista de precios actualizada. Me pasás lo que necesitás y te armo el pedido',
            'Ahí te mandé la lista de precios. Cualquier cosa que quieras pedir avisame',
            'te adjunto la lista de precios vigente. Necesito que me confirmes el pedido de ayer',
            'me pasás lo que necesitás de la lista de precios así te lo separo',
            'te envío los precios actualizados, si querés pedir algo me avisás',
        ];

        foreach ($salientes as $saliente) {
            $chat = $this->chat();
            $this->saliente($chat, $saliente, 'celular', 48);
            $this->entrante($chat, 'Quiero 3 bolsas de cemento y 2 de cal');

            $this->correr_job($chat);

            $this->assertCount(1, $this->payloads, 'Se atiende con el modelo: ' . $saliente);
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
