<?php

namespace Tests\Feature\Whatsapp;

use App\Jobs\GenerateWhatsappAiReplyJob;
use App\Models\User;
use App\Models\WhatsappBotConfig;
use App\Models\WhatsappChat;
use App\Models\WhatsappChatMessage;
use App\Services\WhatsappAgentScheduler;
use App\Services\WhatsappBotAiService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\Feature\AgentesIa\OtorgaAgentesIa;
use Tests\TestCase;

/**
 * Misión asistente-diario-20261222 (AA2, CA6) — «cargá esto a la cc de X» es un pedido a cuenta.
 *
 * El caso real (Ferre Total, chat 171, mensajes 1250 a 1254): foto + «Carga esto a la cc de Industrias Bellmor» y el
 * agente preguntó qué producto había que cargar.
 *
 * El texto de la nota se fija por la constante `WhatsappBotAiService::CHARGE_TO_ACCOUNT_NOTE` (pública).
 *
 * Nada sale a la red. PHP 7.4.
 *
 * @group whatsapp
 */
class AA22_3_Cargar_a_la_cuenta_corriente_Test extends TestCase
{
    use DatabaseTransactions;
    use OtorgaAgentesIa;

    /** Nombre de la constante con la nota del turno. */
    const CONSTANTE = 'App\\Services\\WhatsappBotAiService::CHARGE_TO_ACCOUNT_NOTE';

    /**
     * La nota, exigiendo primero que exista.
     *
     * @return string
     */
    protected function nota()
    {
        $this->assertTrue(defined(self::CONSTANTE), 'Falta la constante pública WhatsappBotAiService::CHARGE_TO_ACCOUNT_NOTE (AA2).');

        return (string) constant(self::CONSTANTE);
    }

    /**
     * CA6: foto + «Carga esto a la cc de Industrias Bellmor» → la nota viaja una vez.
     *
     * @test
     */
    public function ca6_cargar_a_la_cc_suma_la_nota()
    {
        $nota = $this->nota();

        $this->assertStringContainsString('cuenta corriente', $nota);

        $this->turno('Carga esto a la cc de Industrias Bellmor', ['media_type' => 'image']);

        $this->assertSame(1, substr_count($this->texto_de_los_mensajes(), $nota));
    }

    /**
     * CA6: otras formas de decirlo.
     *
     * @test
     */
    public function ca6_variantes()
    {
        $nota = $this->nota();

        foreach (['cargalo a la cuenta corriente de Juan', 'cargá en mi cuenta'] as $mensaje) {
            $this->turno($mensaje);

            $this->assertSame(1, substr_count($this->texto_de_los_mensajes(), $nota), 'Mensaje: ' . $mensaje);
        }
    }

    /**
     * CA6 (negativo, pasa hoy): «carga» como producto no suma la nota.
     *
     * @test
     */
    public function ca6_carga_como_producto_no_suma_nota()
    {
        foreach (['¿Tenés carga para matafuego?', 'quiero una carga de gas'] as $mensaje) {
            $this->turno($mensaje);

            $texto = $this->texto_de_los_mensajes();

            $this->assertStringNotContainsString('cuenta corriente', $texto, 'Mensaje: ' . $mensaje);

            if (defined(self::CONSTANTE)) {
                $this->assertStringNotContainsString((string) constant(self::CONSTANTE), $texto, 'Mensaje: ' . $mensaje);
            }
        }
    }

    /** @var array Cuerpos que salieron hacia el modelo. */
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

    /**
     * El texto de todos los mensajes del primer payload (sin el system prompt).
     *
     * @return string
     */
    protected function texto_de_los_mensajes()
    {
        $textos = [];

        foreach ($this->payloads[0]['messages'] as $mensaje) {
            if (is_string($mensaje['content'])) {
                $textos[] = $mensaje['content'];
                continue;
            }

            foreach ($mensaje['content'] as $bloque) {
                if (isset($bloque['text'])) {
                    $textos[] = $bloque['text'];
                }
            }
        }

        return implode("\n", $textos);
    }
}
