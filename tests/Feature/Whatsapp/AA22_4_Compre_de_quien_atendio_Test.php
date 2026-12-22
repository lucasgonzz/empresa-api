<?php

namespace Tests\Feature\Whatsapp;

use App\Jobs\GenerateWhatsappAiReplyJob;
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
 * Misión asistente-diario-20261222 (AA3, CA7) — «compré de Yoana» es quien atendió, y no se repite una pregunta ya
 * contestada.
 *
 * Regla FIJA del prompt, después de la de medidas y antes de las capas opcionales, con y sin configuración.
 *
 * Nada sale a la red. PHP 7.4.
 *
 * @group whatsapp
 */
class AA22_4_Compre_de_quien_atendio_Test extends TestCase
{
    use DatabaseTransactions;
    use OtorgaAgentesIa;

    /** @var array Cuerpos que salieron hacia el modelo. */
    protected $payloads = [];

    /** La regla, literal (PLAN §2). */
    const CONSIGNA = 'Si el cliente dice "compré de X", "me atendió X" o "compré con X", X es la persona del comercio que lo atendió, no el cliente: no lo llames X ni anotes nada a nombre de X. No vuelvas a pedir un dato que el cliente ya te dio en el chat, por texto o en una foto que te llegó (un ticket, una lata): usalo; si la foto no te llegó adjunta, pedilo una sola vez.';

    /** Comienzo de la regla de medidas (92_), que va antes. */
    const REGLA_DE_MEDIDAS = 'Si el cliente dio una medida (diámetro, largo, rosca, voltaje)';

    /**
     * CA7: la regla viaja una sola vez y en su lugar.
     *
     * @test
     */
    public function ca7_regla_fija_en_su_lugar()
    {
        $configuraciones = [
            'sin configuración'  => [],
            'con todas las capas' => [
                'agent_personality' => 'Sos el vendedor de una ferretería de barrio.',
                'agent_skills'      => 'Rubro ferretería: preguntá siempre la medida.',
                'shipping_rule'     => 'Envío sin cargo desde $80.000. Costo $7.000 en la ciudad.',
                'sales_rule'        => 'Vendemos por unidad; no hay compra mínima.',
            ],
        ];

        foreach ($configuraciones as $nombre => $configuracion) {
            $this->turno('Hoy compré de Yoana', [], $configuracion);

            $system = (string) $this->payloads[0]['system'];

            $this->assertSame(1, substr_count($system, self::CONSIGNA), $nombre . ': la regla de quien atendió viaja una vez.');

            $posicion = strpos($system, self::CONSIGNA);
            $medidas = strpos($system, self::REGLA_DE_MEDIDAS);

            $this->assertNotFalse($medidas);
            $this->assertGreaterThan($medidas, $posicion, $nombre . ': va después de la regla de medidas.');

            foreach (['Nombre del negocio: ', 'Lo que el comercio dice sobre sus envíos', 'Si el cliente pregunta cómo vendemos un producto'] as $capa) {
                $donde = strpos($system, $capa);

                if ($donde !== false) {
                    $this->assertLessThan($donde, $posicion, $nombre . ': antes de la capa «' . $capa . '».');
                }
            }
        }
    }

    // ---------------------------------------------------------------------

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.deepseek.api_key' => 'clave-de-prueba']);
        config(['services.openai.api_key' => null]);
        config(['broadcasting.default' => 'null']);

        Queue::fake();
        Event::fake();

        Http::fake([
            'api.openai.com/*'   => Http::response(['data' => [['embedding' => [1.0, 0.0, 0.0]]]], 200),
            'api.deepseek.com/*' => function ($request) {
                $this->payloads[] = $request->data();

                return Http::response([
                    'model'   => 'deepseek-de-prueba',
                    'content' => [['type' => 'text', 'text' => 'Dejame ver.']],
                    'usage'   => ['input_tokens' => 100, 'output_tokens' => 20],
                ], 200);
            },
            '*' => Http::response([], 200),
        ]);
    }

    /**
     * Un turno de un comercio nuevo con un solo entrante; deja los payloads en `$this->payloads`.
     *
     * @param  string  $mensaje
     * @param  array  $extra  Columnas extra del entrante.
     * @param  array  $configuracion  Columnas extra del bot.
     * @return void
     */
    protected function turno($mensaje, array $extra = [], array $configuracion = [])
    {
        $comercio = User::create([
            'name'         => 'Comercio whatsapp AA22',
            'company_name' => 'Ferretería AA22',
            'email'        => 'whatsapp-aa22-' . uniqid() . '@test.local',
            'password'     => Hash::make('secret'),
        ]);

        WhatsappBotConfig::create(array_merge([
            'user_id'                  => $comercio->id,
            'kapso_api_key'            => 'kapso-aa22-' . uniqid(),
            'phone_number_id'          => '5491100000223',
            'webhook_secret'           => 'secreto-aa22-' . uniqid(),
            'is_active'                => true,
            'ai_enabled_default'       => true,
            'ai_confirm_delay_seconds' => 120,
            'derivar_cotizacion_envio' => false,
        ], $configuracion));

        $this->otorgar_agentes_ia($comercio);

        $chat = WhatsappChat::create([
            'user_id'         => $comercio->id,
            'phone'           => '549341' . random_int(1000000, 9999999),
            'ai_enabled'      => true,
            'unread_count'    => 1,
            'last_message_at' => now(),
            'last_inbound_at' => now(),
        ]);

        WhatsappChatMessage::create(array_merge(['whatsapp_chat_id' => $chat->id, 'direction' => 'in', 'source' => 'cliente', 'body' => $mensaje], $extra));
        (new WhatsappAgentScheduler())->cancel((int) $chat->id);

        $this->payloads = [];

        $token = (int) $chat->fresh()->ai_schedule_token;
        (new GenerateWhatsappAiReplyJob((int) $chat->id, $token))->handle(app(WhatsappAgentScheduler::class));

        $this->assertNotEmpty($this->payloads, 'El agente tenía que llamar al modelo.');
    }
}
