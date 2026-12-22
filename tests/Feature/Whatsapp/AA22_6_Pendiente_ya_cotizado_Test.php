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
 * Misión asistente-diario-20261222 (AA5, CA10 y CA11) — «Falta confirmar» no lista lo que ya está cotizado.
 *
 * El caso real (mensajes 1262 a 1270): «Tenés tela mosquitero de 150» quedó pendiente aunque el renglón
 * «TEJIDO MOSQUITERO ALUMINIO 1,50M X MT» (7 m) ya estaba cotizado.
 *
 * Nada sale a la red. PHP 7.4.
 *
 * @group whatsapp
 */
class AA22_6_Pendiente_ya_cotizado_Test extends TestCase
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
     * CA10: el mosquitero cotizado no queda pendiente.
     *
     * @test
     */
    public function ca10_mosquitero_cotizado_no_queda_pendiente()
    {
        $detalle = $this->primer_turno($this->chat());

        $this->assertStringContainsString(self::RENGLON, (string) $detalle->body);
        $this->assertStringNotContainsString('Falta confirmar', (string) $detalle->body);
    }

    /**
     * CA10: en el turno siguiente («Buenísimo») tampoco.
     *
     * @test
     */
    public function ca10_segundo_turno_tampoco()
    {
        $chat = $this->chat();

        WhatsappChatHelper::mark_ai_message_sent($this->primer_turno($chat), 'wamid.AA22.6');

        $this->entrante($chat, 'Buenísimo');
        $segundo = $this->correr_job($chat);

        $this->assertStringContainsString(self::RENGLON, (string) $segundo->body);
        $this->assertStringNotContainsString('Falta confirmar', (string) $segundo->body);
    }

    /**
     * CA11 (pasa hoy y tiene que seguir): si la palabra rara («sombra») no está en el renglón, sigue pendiente.
     *
     * @test
     */
    public function ca11_palabra_rara_faltante_sigue_pendiente()
    {
        $chat = $this->chat();
        $this->entrante($chat, 'Necesito tela media sombra y 2 mosquitero');
        $this->texto_de_la_ia = 'Te paso el detalle. ' . $this->marca(2);

        $cuerpo = (string) $this->correr_job($chat)->body;

        $this->assertStringContainsString('Falta confirmar', $cuerpo);
        $this->assertStringContainsString('sombra', mb_strtolower(substr($cuerpo, strpos($cuerpo, 'Falta confirmar'))));
    }

    /**
     * CA11 (pasa hoy y tiene que seguir): una pieza de una sola palabra sin cubrir sigue pendiente.
     *
     * @test
     */
    public function ca11_una_palabra_sigue_pendiente()
    {
        $chat = $this->chat();
        $this->entrante($chat, 'Necesito 2 mosquitero y 3 esmeril');
        $this->texto_de_la_ia = 'Te paso el detalle. ' . $this->marca(2);

        $cuerpo = (string) $this->correr_job($chat)->body;

        $this->assertStringContainsString('Falta confirmar', $cuerpo);
        $this->assertStringContainsString('esmeril', mb_strtolower(substr($cuerpo, strpos($cuerpo, 'Falta confirmar'))));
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
