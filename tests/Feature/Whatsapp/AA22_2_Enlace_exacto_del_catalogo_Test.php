<?php

namespace Tests\Feature\Whatsapp;

use App\Jobs\GenerateWhatsappAiReplyJob;
use App\Models\Article;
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
 * Misión asistente-diario-20261222 (AA1, CA5) — el agente de clientes tampoco manda un enlace del catálogo mal
 * copiado, y no toca los enlaces externos.
 *
 * Nada sale a la red: el modelo es un Http::fake. PHP 7.4.
 *
 * @group whatsapp
 */
class AA22_2_Enlace_exacto_del_catalogo_Test extends TestCase
{
    use DatabaseTransactions;
    use OtorgaAgentesIa;

    /** @var User */
    protected $comercio;

    /** @var string Lo que contesta el modelo. */
    protected $texto_de_la_ia = '';

    /** @var array Cuerpos que salieron hacia el modelo. */
    protected $payloads = [];

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.deepseek.api_key' => 'clave-de-prueba']);
        config(['services.openai.api_key' => null]);
        config(['broadcasting.default' => 'null']);

        $this->comercio = User::create([
            'name'         => 'Comercio whatsapp AA22-2',
            'company_name' => 'Ferretería AA22',
            'email'        => 'whatsapp-aa22-2-' . uniqid() . '@test.local',
            'password'     => Hash::make('secret'),
            'online'       => 'https://tienda-ejemplo.com.ar',
        ]);

        WhatsappBotConfig::create([
            'user_id'                  => $this->comercio->id,
            'kapso_api_key'            => 'kapso-aa22-2',
            'phone_number_id'          => '5491100000222',
            'webhook_secret'           => 'secreto-aa22-2',
            'is_active'                => true,
            'ai_enabled_default'       => true,
            'ai_confirm_delay_seconds' => 120,
            'derivar_cotizacion_envio' => false,
        ]);

        $this->otorgar_agentes_ia($this->comercio);

        Article::create([
            'name'        => 'TALADRO PERCUTOR AA22',
            'user_id'     => $this->comercio->id,
            'status'      => 'active',
            'final_price' => 55000,
            'stock'       => 10,
            'slug'        => '77-taladro',
        ]);

        Queue::fake();
        Event::fake();

        Http::fake([
            'api.openai.com/*'   => Http::response(['data' => [['embedding' => [1.0, 0.0, 0.0]]]], 200),
            'api.deepseek.com/*' => function ($request) {
                $this->payloads[] = $request->data();

                return Http::response([
                    'model'   => 'deepseek-de-prueba',
                    'content' => [['type' => 'text', 'text' => $this->texto_de_la_ia]],
                    'usage'   => ['input_tokens' => 100, 'output_tokens' => 20],
                ], 200);
            },
            '*' => Http::response([], 200),
        ]);
    }

    /**
     * El enlace del artículo tal como lo arma el sistema para el catálogo.
     *
     * @return string
     */
    protected function link_del_catalogo()
    {
        return 'https://tienda-ejemplo.com.ar/articulos/77-taladro/' . $this->comercio->id;
    }

    /**
     * Corre el job con el pedido de link y devuelve lo que quedó guardado.
     *
     * @return string
     */
    protected function respuesta_guardada()
    {
        $chat = WhatsappChat::create([
            'user_id'         => $this->comercio->id,
            'phone'           => '549341' . random_int(1000000, 9999999),
            'ai_enabled'      => true,
            'unread_count'    => 1,
            'last_message_at' => now(),
            'last_inbound_at' => now(),
        ]);

        WhatsappChatMessage::create(['whatsapp_chat_id' => $chat->id, 'direction' => 'in', 'source' => 'cliente', 'body' => 'pasame el link del taladro percutor']);
        (new WhatsappAgentScheduler())->cancel((int) $chat->id);

        $token = (int) $chat->fresh()->ai_schedule_token;
        (new GenerateWhatsappAiReplyJob((int) $chat->id, $token))->handle(app(WhatsappAgentScheduler::class));

        $this->assertNotEmpty($this->payloads, 'El agente tenía que llamar al modelo.');
        $this->assertStringContainsString(
            $this->link_del_catalogo(),
            (string) json_encode($this->payloads[0], JSON_UNESCAPED_SLASHES),
            'Fixture: el catálogo del turno lleva el link del artículo.'
        );

        $salida = WhatsappChatMessage::where('whatsapp_chat_id', $chat->id)->where('direction', 'out')->orderBy('id', 'DESC')->first();

        $this->assertNotNull($salida, 'El job tenía que dejar una respuesta.');

        return (string) $salida->body;
    }

    /**
     * CA5: el modelo copia mal el enlace del catálogo (le falta el final) y sale el exacto.
     *
     * @test
     */
    public function ca5_link_del_catalogo_mal_copiado_sale_exacto()
    {
        $exacto = $this->link_del_catalogo();
        $this->texto_de_la_ia = 'Acá lo tenés: ' . str_replace('77-taladro', '77-taladr', $exacto);

        $this->assertSame('Acá lo tenés: ' . $exacto, $this->respuesta_guardada());
    }

    /**
     * CA5 (negativo, pasa hoy): un enlace externo que no está en el prompt queda igual.
     *
     * @test
     */
    public function ca5_link_externo_queda_igual()
    {
        $this->texto_de_la_ia = 'Mirá también https://www.fabricante-externo.com/manuales/percutor';

        $this->assertSame($this->texto_de_la_ia, $this->respuesta_guardada());
    }
}
