<?php

namespace Tests\Feature\Whatsapp;

use App\Http\Controllers\Helpers\WhatsappChatHelper;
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
use Illuminate\Support\Str;
use Tests\Feature\AgentesIa\OtorgaAgentesIa;
use Tests\TestCase;

/**
 * Misión asistente-diario-20261222, revisión 1 (AA5) — un pedido que sólo comparte palabras con un renglón cotizado sigue en
 * «Falta confirmar». Nada sale a la red. PHP 7.4.
 *
 * @group whatsapp
 */
class AA22_11_Pendiente_que_comparte_una_palabra_Test extends TestCase
{
    use DatabaseTransactions;
    use OtorgaAgentesIa;

    /** El renglón del mosquitero tal como lo escribe el sistema. */
    const RENGLON = '• 7 × TEJIDO MOSQUITERO ALUMINIO 1,50M X MT — $8.140,32 c/u = $56.982,24';

    /** @var User */
    protected $comercio;

    /** @var string */
    protected $texto_de_la_ia = '';

    /** @var \App\Models\Article */
    protected $mosquitero;

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.deepseek.api_key' => 'clave-de-prueba']);
        config(['services.openai.api_key' => null]);
        config(['broadcasting.default' => 'null']);

        $this->comercio = User::create([
            'name'         => 'Comercio whatsapp AA22-6',
            'company_name' => 'Ferretería AA22',
            'email'        => 'whatsapp-aa22-6-' . uniqid() . '@test.local',
            'password'     => Hash::make('secret'),
        ]);

        WhatsappBotConfig::create([
            'user_id'                  => $this->comercio->id,
            'kapso_api_key'            => 'kapso-aa22-6',
            'phone_number_id'          => '5491100000226',
            'webhook_secret'           => 'secreto-aa22-6',
            'is_active'                => true,
            'ai_enabled_default'       => true,
            'ai_confirm_delay_seconds' => 120,
            'derivar_cotizacion_envio' => false,
        ]);

        $this->otorgar_agentes_ia($this->comercio);

        $this->mosquitero = $this->articulo('TEJIDO MOSQUITERO ALUMINIO 1,50M X MT', 8140.32);
        $this->articulo('TELA ESMERIL GRANO 80', 900);
        $this->articulo('TELA MEDIA SOMBRA 80%', 1500);

        Queue::fake();
        Event::fake();

        Http::fake([
            'api.openai.com/*'   => Http::response(['data' => [['embedding' => [1.0, 0.0, 0.0]]]], 200),
            'api.deepseek.com/*' => function ($request) {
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
     * «rueda de carretilla» no es la carretilla cotizada.
     *
     * @test
     */
    public function rueda_de_carretilla_sigue_pendiente()
    {
        $carretilla = $this->articulo('CARRETILLA REFORZADA 90 LTS', 95000);
        $this->articulo('RUEDA GOMA MACIZA 8', 5000);
        $this->articulo('RUEDA NEUMATICA 14', 9000);
        $this->articulo('RUEDA GIRATORIA 50MM', 1200);

        $chat = $this->chat();
        $this->entrante($chat, 'Necesito 1 carretilla y 2 rueda de carretilla');
        $this->texto_de_la_ia = 'Te paso el detalle. [TOTAL:art' . $carretilla->id . 'x1]';

        $cuerpo = (string) $this->correr_job($chat)->body;

        $this->assertStringContainsString('Falta confirmar', $cuerpo);
        $this->assertStringContainsString('rueda', mb_strtolower(substr($cuerpo, strpos($cuerpo, 'Falta confirmar'))));
    }

    // ---------------------------------------------------------------------

    /**
     * Los tres mensajes reales y el primer detalle.
     *
     * @param  \App\Models\WhatsappChat  $chat
     * @return \App\Models\WhatsappChatMessage
     */
    protected function primer_turno(WhatsappChat $chat)
    {
        $this->entrante($chat, 'Tenés tela mosquitero de 150');
        $this->entrante($chat, 'Aluminio');
        $this->entrante($chat, 'Necesito 7 ms');
        $this->texto_de_la_ia = 'Sí, te paso el detalle. ' . $this->marca(7);

        return $this->correr_job($chat);
    }

    /**
     * @param  int  $cantidad
     * @return string La marca [TOTAL:...] con sólo el mosquitero.
     */
    protected function marca($cantidad)
    {
        return '[TOTAL:art' . $this->mosquitero->id . 'x' . $cantidad . ']';
    }

    /** Artículo activo con stock. */
    protected function articulo($nombre, $precio)
    {
        return Article::create([
            'name'        => $nombre,
            'user_id'     => $this->comercio->id,
            'status'      => 'active',
            'final_price' => $precio,
            'stock'       => 100,
            'slug'        => Str::slug($nombre) . '-' . uniqid(),
        ]);
    }

    /** @return WhatsappChat */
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

    /** Entrante del cliente. */
    protected function entrante(WhatsappChat $chat, $texto)
    {
        WhatsappChatMessage::create(['whatsapp_chat_id' => $chat->id, 'direction' => 'in', 'source' => 'cliente', 'body' => $texto]);

        (new WhatsappAgentScheduler())->cancel((int) $chat->id);
    }

    /** @return WhatsappChatMessage La saliente más nueva. */
    protected function correr_job(WhatsappChat $chat)
    {
        $token = (int) $chat->fresh()->ai_schedule_token;
        (new GenerateWhatsappAiReplyJob((int) $chat->id, $token))->handle(app(WhatsappAgentScheduler::class));

        $mensaje = WhatsappChatMessage::where('whatsapp_chat_id', $chat->id)->where('direction', 'out')->orderBy('id', 'DESC')->first();

        $this->assertNotNull($mensaje, 'El job tenía que dejar una respuesta.');

        return $mensaje;
    }
}
