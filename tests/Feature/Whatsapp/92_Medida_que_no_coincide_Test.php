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
 * Misión asistente-diario-20261215-b (R13, D7) — el agente no dice que un producto sirve si su medida no es la que pidió el cliente.
 *
 * 🔴 EL CASO REAL (Ferre Total, chat 147, mensaje 794): el cliente pidió una barra de 20 mm y el agente contestó «el rulemán que te sirve es el
 * 6201, que tiene 12 mm… no 20». Ninguna consigna hablaba de medidas.
 *
 * Contrato: una consigna FIJA en el prompt (no una guarda de texto: el nombre «RULEMAN 6201» no trae el diámetro y frenar frases con dos medidas
 * cortaría respuestas correctas como «no es de 12, es de 20»), después de la regla de «quien no es cliente» y antes de las capas opcionales
 * (nombre del negocio, horario, objetivo, reglas de envío y de venta), con y sin configuración.
 *
 * Nada sale a la red: el modelo es un Http::fake. PHP 7.4.
 *
 * @group whatsapp
 */
class Test92_Medida_que_no_coincide_Test extends TestCase
{
    use DatabaseTransactions;
    use OtorgaAgentesIa;

    /** La consigna, literal. */
    const CONSIGNA = 'Si el cliente dio una medida (diámetro, largo, rosca, voltaje), no digas que un producto le sirve si su medida no es ésa o si no la sabés: decí que de esa medida no lo encontrás cargado y, si ofrecés otro, aclará primero que es de otra medida.';

    /** @var array Los cuerpos que salieron hacia el modelo, en orden. */
    protected $payloads = [];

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
                    'content' => [['type' => 'text', 'text' => 'Dejame ver qué tenemos.']],
                    'usage'   => ['input_tokens' => 100, 'output_tokens' => 20],
                ], 200);
            },
            '*' => Http::response([], 200),
        ]);
    }

    /**
     * Corre el job de un comercio con la configuración dada y devuelve el `system` que viajó al modelo.
     *
     * @param  array  $configuracion  Columnas extra del bot (personalidad, reglas de envío y de venta...).
     * @return string
     */
    protected function system_del_turno(array $configuracion)
    {
        $comercio = User::create([
            'name'         => 'Comercio whatsapp 92',
            'company_name' => 'Ferretería 92',
            'email'        => 'whatsapp-92-' . uniqid() . '@test.local',
            'password'     => Hash::make('secret'),
        ]);

        $config = WhatsappBotConfig::create(array_merge([
            'user_id'                  => $comercio->id,
            'kapso_api_key'            => 'kapso-92-' . uniqid(),
            'phone_number_id'          => '5491100000092',
            'webhook_secret'           => 'secreto-92-' . uniqid(),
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

        WhatsappChatMessage::create(['whatsapp_chat_id' => $chat->id, 'direction' => 'in', 'source' => 'cliente', 'body' => 'necesito una barra de 20 mm, 2 rulemanes y 2 soportes']);
        (new WhatsappAgentScheduler())->cancel((int) $chat->id);

        $this->payloads = [];

        $token = (int) $chat->fresh()->ai_schedule_token;
        (new GenerateWhatsappAiReplyJob((int) $chat->id, $token))->handle(app(WhatsappAgentScheduler::class));

        $this->assertNotEmpty($this->payloads, 'El agente tenía que llamar al modelo.');

        return (string) $this->payloads[0]['system'];
    }

    /**
     * 🔴 CA15 — La consigna de medidas viaja una sola vez en el prompt fijo, después de la regla de «quien no es un cliente» y antes de las capas
     * opcionales, con configuración mínima y con todas las capas cargadas (personalidad, habilidades, reglas de envío con importes y de venta).
     *
     * @group whatsapp
     * @test
     */
    public function test_ca15_la_consigna_de_medidas_viaja_en_el_prompt()
    {
        $configuraciones = [
            'sin configuración' => [],
            'con todas las capas' => [
                'agent_personality' => 'Sos el vendedor de una ferretería de barrio.',
                'agent_skills'      => 'Rubro ferretería: preguntá siempre la medida.',
                'shipping_rule'     => 'Envío sin cargo desde $80.000. Costo $7.000 en la ciudad.',
                'sales_rule'        => 'Vendemos por unidad; no hay compra mínima.',
            ],
        ];

        foreach ($configuraciones as $nombre => $configuracion) {
            $system = $this->system_del_turno($configuracion);

            $this->assertSame(1, substr_count($system, self::CONSIGNA), $nombre . ': la consigna de medidas viaja una vez.');

            $posicion = strpos($system, self::CONSIGNA);
            $regla_de_no_clientes = strpos($system, 'Si quien escribe no es un cliente');

            $this->assertNotFalse($regla_de_no_clientes);
            $this->assertGreaterThan($regla_de_no_clientes, $posicion, $nombre . ': va después de la regla de quien no es un cliente.');

            // Las capas opcionales van todas después de la parte fija.
            foreach (['Nombre del negocio: ', 'Lo que el comercio dice sobre sus envíos', 'Si el cliente pregunta cómo vendemos un producto'] as $capa) {
                $donde = strpos($system, $capa);

                if ($donde !== false) {
                    $this->assertLessThan($donde, $posicion, $nombre . ': antes de la capa «' . $capa . '».');
                }
            }
        }
    }
}
