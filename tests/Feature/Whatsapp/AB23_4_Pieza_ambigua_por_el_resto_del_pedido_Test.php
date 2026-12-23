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
 * Misión asistente-diario-20261223 (AB4, CA11) — una pieza de nombre ambiguo se entiende por el resto del pedido.
 *
 * EL CASO REAL (Ferre Total, chat 175, msgs 1318-1321): junto a un pedido de electricidad, una pieza que sirve para más de un rubro se
 * leyó como de otro. Consigna FIJA del prompt, después de la de «compré de X» y antes de las capas opcionales.
 *
 * Nada sale a la red. PHP 7.4.
 *
 * @group whatsapp
 */
class AB23_4_Pieza_ambigua_por_el_resto_del_pedido_Test extends TestCase
{
    use DatabaseTransactions;
    use OtorgaAgentesIa;

    /** @var array Cuerpos que salieron hacia el modelo. */
    protected $payloads = [];

    /** La regla, literal (PLAN §2 AB4). */
    const CONSIGNA = 'Si el cliente pide una pieza con un nombre que sirve para más de un rubro (hembra o macho, cupla, llave, enchufe, conector, unión, adaptador), entendela por el resto del pedido: junto a un cable es de electricidad, junto a caños o canillas es de plomería. No le ofrezcas una pieza de otro rubro como si fuera la que pidió; si con el resto del pedido no alcanza para saberlo, preguntale para qué la usa.';

    /** Comienzo de la regla de quien atendió (AA3), que va antes. */
    const REGLA_DE_QUIEN_ATENDIO = 'Si el cliente dice "compré de X"';

    /**
     * CA11: la consigna viaja una sola vez y en su lugar, con y sin configuración.
     *
     * @test
     */
    public function test_ca11_la_consigna_de_pieza_ambigua_viaja_en_el_prompt()
    {
        $configuraciones = [
            'sin configuración'   => [],
            'con todas las capas' => [
                'agent_personality' => 'Sos el vendedor de una ferretería de barrio.',
                'agent_skills'      => 'Rubro ferretería: preguntá siempre la medida.',
                'shipping_rule'     => 'Envío sin cargo desde $80.000. Costo $7.000 en la ciudad.',
                'sales_rule'        => 'Vendemos por unidad; no hay compra mínima.',
            ],
        ];

        foreach ($configuraciones as $nombre => $configuracion) {
            $this->turno('Necesito 10 metros de cable y una hembra', [], $configuracion);

            $system = (string) $this->payloads[0]['system'];

            $this->assertSame(1, substr_count($system, self::CONSIGNA), $nombre . ': la consigna viaja una vez.');

            $posicion = strpos($system, self::CONSIGNA);
            $atendio = strpos($system, self::REGLA_DE_QUIEN_ATENDIO);

            $this->assertNotFalse($atendio);
            $this->assertGreaterThan($atendio, $posicion, $nombre . ': después de la de quien atendió.');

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
            'name'         => 'Comercio whatsapp AB23',
            'company_name' => 'Ferretería AB23',
            'email'        => 'whatsapp-ab23-' . uniqid() . '@test.local',
            'password'     => Hash::make('secret'),
        ]);

        WhatsappBotConfig::create(array_merge([
            'user_id'                  => $comercio->id,
            'kapso_api_key'            => 'kapso-ab23-' . uniqid(),
            'phone_number_id'          => '5491100000231',
            'webhook_secret'           => 'secreto-ab23-' . uniqid(),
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
