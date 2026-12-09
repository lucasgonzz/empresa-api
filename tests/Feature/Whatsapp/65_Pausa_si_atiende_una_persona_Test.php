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
 * Misión asistente-diario-20261209, unidad 65 (J7) — el agente de clientes se calla 10 minutos si una persona del comercio atiende el chat.
 *
 * 🔴 EL CASO REAL (Ferre Total, chat 120): el vendedor contestaba desde el celular (12:44:42, 12:44:46) y el cliente respondía
 * (12:45:25…38), pero el agente automático contestó igual a las 12:46:06, pisando al vendedor; después el vendedor escribió de nuevo
 * (12:46:17) y el agente mandó una foto a las 12:47:33. El eco del celular sólo cancelaba el job en curso: el próximo entrante del
 * cliente reagendaba al agente y nada miraba que una persona estaba atendiendo.
 *
 * Contrato (CA15 del PLAN): si hay un saliente con `source` `manual` o `celular` de los últimos 10 minutos, el job sale sin llamar al
 * modelo y sin dejar saliente de la IA; con uno de hace 15 minutos contesta; un saliente de la `ia` reciente no cuenta como persona.
 *
 * Nada sale a la red: el modelo es un Http::fake. PHP 7.4.
 */
class Test65_Pausa_si_atiende_una_persona_Test extends TestCase
{
    use DatabaseTransactions;
    use OtorgaAgentesIa;

    /** @var User */
    protected $comercio;

    /** @var WhatsappBotConfig */
    protected $config;

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.deepseek.api_key' => 'clave-de-prueba']);
        config(['services.openai.api_key' => null]);
        config(['broadcasting.default' => 'null']);

        $this->comercio = User::create([
            'name'         => 'Comercio whatsapp 65',
            'company_name' => 'Ferreteria 65',
            'email'        => 'whatsapp-65-' . uniqid() . '@test.local',
            'password'     => Hash::make('secret'),
        ]);

        $this->config = WhatsappBotConfig::create([
            'user_id'                  => $this->comercio->id,
            'kapso_api_key'            => 'kapso-65',
            'phone_number_id'          => '5491100000065',
            'webhook_secret'           => 'secreto-65',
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
            'api.deepseek.com/*' => Http::response([
                'model'   => 'deepseek-de-prueba',
                'content' => [['type' => 'text', 'text' => 'Sí, tenemos. ¿Cuántas querés?']],
                'usage'   => ['input_tokens' => 100, 'output_tokens' => 20],
            ], 200),
            '*' => Http::response([], 200),
        ]);
    }

    /**
     * Un chat donde el cliente preguntó, alguien contestó con la fuente y la antigüedad dadas, y el cliente volvió a escribir.
     *
     * @param  string  $fuente_del_saliente  'celular' | 'manual' | 'ia'.
     * @param  int  $minutos  Hace cuánto salió ese saliente.
     * @return WhatsappChat
     */
    protected function chat_donde_contesto($fuente_del_saliente, $minutos)
    {
        $chat = WhatsappChat::create([
            'user_id'         => $this->comercio->id,
            'phone'           => '549341' . random_int(1000000, 9999999),
            'ai_enabled'      => true,
            'unread_count'    => 1,
            'last_message_at' => now(),
            'last_inbound_at' => now(),
        ]);

        WhatsappChatMessage::create(['whatsapp_chat_id' => $chat->id, 'direction' => 'in', 'source' => 'cliente', 'body' => 'Hola, ¿tienen mangueras?']);

        $saliente = WhatsappChatMessage::create(['whatsapp_chat_id' => $chat->id, 'direction' => 'out', 'source' => $fuente_del_saliente, 'body' => 'Sí, ¿cuántos metros necesitás?']);

        DB::table('whatsapp_chat_messages')->where('id', $saliente->id)->update(['created_at' => now()->subMinutes($minutos)]);

        WhatsappChatMessage::create(['whatsapp_chat_id' => $chat->id, 'direction' => 'in', 'source' => 'cliente', 'body' => 'Quince metros, ¿cuánto sale?']);

        (new WhatsappAgentScheduler())->cancel((int) $chat->id);

        return $chat;
    }

    /**
     * Corre el job y dice si salió una respuesta de la IA y cuántas llamadas hubo al modelo.
     *
     * @param  WhatsappChat  $chat
     * @return array{0: bool, 1: int}  [salió una respuesta de la IA, llamadas al proveedor de IA]
     */
    protected function correr_job(WhatsappChat $chat)
    {
        $token = (int) $chat->fresh()->ai_schedule_token;

        (new GenerateWhatsappAiReplyJob((int) $chat->id, $token))->handle(app(WhatsappAgentScheduler::class));

        $respondio = WhatsappChatMessage::where('whatsapp_chat_id', $chat->id)->where('direction', 'out')->where('source', 'ia')->exists();

        $llamadas = 0;

        foreach (Http::recorded() as $par) {
            if (strpos($par[0]->url(), 'api.deepseek.com') !== false) {
                $llamadas++;
            }
        }

        return [$respondio, $llamadas];
    }

    /**
     * 🔴 CA15: un saliente del `celular` de hace 3 minutos pausa al agente (sin llamada al modelo ni saliente de la IA); uno de `manual`
     * de hace 2 minutos también. Hoy el agente contesta encima del vendedor.
     *
     * @group whatsapp
     * @test
     */
    public function test_ca15_si_una_persona_contesto_hace_poco_el_agente_se_calla()
    {
        foreach ([['celular', 3], ['manual', 2]] as $caso) {

            list($respondio, $llamadas) = $this->correr_job($this->chat_donde_contesto($caso[0], $caso[1]));

            $this->assertFalse($respondio, 'Con un saliente «' . $caso[0] . '» de hace ' . $caso[1] . ' minutos no sale una respuesta de la IA.');
            $this->assertSame(0, $llamadas, 'Y no se llama al modelo («' . $caso[0] . '»).');
        }
    }

    /**
     * 🔴 CA15 (contraste): con el `celular` de hace 15 minutos la pausa ya pasó y contesta; un saliente de la `ia` reciente no es una
     * persona y también contesta. Se exige primero el caso que pausa para que estos contrastes no se cumplan por no estar
     * implementada la pausa.
     *
     * @group whatsapp
     * @test
     */
    public function test_ca15_pasados_diez_minutos_o_si_fue_la_ia_el_agente_contesta()
    {
        list($respondio_pausa) = $this->correr_job($this->chat_donde_contesto('celular', 3));

        $this->assertFalse($respondio_pausa, 'Primero: con una persona reciente el agente se calla.');

        list($respondio, $llamadas) = $this->correr_job($this->chat_donde_contesto('celular', 15));

        $this->assertTrue($respondio, 'Con el celular de hace 15 minutos contesta.');
        $this->assertGreaterThanOrEqual(1, $llamadas);

        list($respondio_ia) = $this->correr_job($this->chat_donde_contesto('ia', 1));

        $this->assertTrue($respondio_ia, 'Un saliente de la IA reciente no cuenta como persona: contesta.');
    }
}
