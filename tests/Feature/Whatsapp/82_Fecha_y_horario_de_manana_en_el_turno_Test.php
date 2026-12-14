<?php

namespace Tests\Feature\Whatsapp;

use App\Models\BusinessHoursConfig;
use App\Models\User;
use App\Models\WhatsappBotConfig;
use App\Models\WhatsappChat;
use App\Models\WhatsappChatMessage;
use App\Services\WhatsappBotAiService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Misión asistente-diario-20261211 (K4) — el agente de clientes sabe qué día y qué hora es, y cómo es el horario de hoy y de mañana.
 *
 * 🔴 EL CASO REAL (10/12): el agente le dijo a un cliente «mañana sábado de 8 a 13» un MIÉRCOLES: no sabía la fecha de hoy. Lo único temporal
 * que llevaba el prompt era la capa de horario («Hoy es miércoles y el negocio cierra a las…»), sin fecha ni «mañana», y nada si no había
 * horario cargado. Ahora el último mensaje del turno (la parte variable, para no romper el caché del prompt) lleva una nota interna con
 * «Hoy es <día> <dd/mm/aaaa>, <hh:mm>» y «Mañana es <día> <dd/mm>», y con horario cargado también el de hoy y el de mañana.
 *
 * Reloj fijo: miércoles 09/12/2026 a las 13:25, hora de Argentina. Horario cargado: miércoles de 8 a 13, jueves de 8 a 13 y de 16 a 20.
 * (El plan decía «miércoles 10/12»: el 10/12/2026 es jueves; se usa el miércoles 9.)
 *
 * Nada sale a la red. PHP 7.4.
 *
 * @group whatsapp
 */
class Test82_Fecha_y_horario_de_manana_en_el_turno_Test extends TestCase
{
    use DatabaseTransactions;

    /** Zona horaria del comercio. */
    const TZ = 'America/Argentina/Buenos_Aires';

    /** @var User */
    protected $comercio;

    /** @var WhatsappBotConfig */
    protected $config;

    /** @var WhatsappChat */
    protected $chat;

    /** @var array|null Lo que viajó al proveedor de IA. */
    protected $payload = null;

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.deepseek.api_key' => 'clave-de-prueba']);
        config(['services.openai.api_key' => null]);
        config(['broadcasting.default' => 'null']);

        BusinessHoursConfig::query()->delete();

        Carbon::setTestNow(Carbon::parse('2026-12-09 13:25:00', self::TZ));

        $this->comercio = User::create([
            'name'         => 'Comercio whatsapp 82',
            'company_name' => 'Ferretería 82',
            'email'        => 'whatsapp-82-' . uniqid() . '@test.local',
            'password'     => Hash::make('secret'),
        ]);

        $this->config = WhatsappBotConfig::create([
            'user_id'            => $this->comercio->id,
            'kapso_api_key'      => 'kapso-82',
            'phone_number_id'    => '5491100000082',
            'webhook_secret'     => 'secreto-82',
            'is_active'          => true,
            'ai_enabled_default' => true,
        ]);

        $this->chat = WhatsappChat::create([
            'user_id'                => $this->comercio->id,
            'phone'                  => '5493416013382',
            'ai_enabled'             => true,
            'unread_count'           => 0,
            'last_message_at'        => now(),
            'last_inbound_at'        => now(),
            'last_inbound_simulated' => 0,
        ]);

        WhatsappChatMessage::create(['whatsapp_chat_id' => $this->chat->id, 'direction' => 'in', 'source' => 'cliente', 'body' => '¿Mañana abren?']);

        Http::fake([
            'api.openai.com/*'   => Http::response(['data' => [['embedding' => [1.0, 0.0, 0.0]]]], 200),
            'api.deepseek.com/*' => function ($request) {
                $this->payload = $request->data();

                return Http::response([
                    'model'   => 'deepseek-de-prueba',
                    'content' => [['type' => 'text', 'text' => 'Sí, abrimos.']],
                    'usage'   => ['input_tokens' => 100, 'output_tokens' => 20],
                ], 200);
            },
            '*' => Http::response([], 200),
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow(null);

        parent::tearDown();
    }

    /** Un día de la semana de la fila espejo del horario. */
    protected function dia($dow, array $rangos)
    {
        $dias   = ['domingo', 'lunes', 'martes', 'miercoles', 'jueves', 'viernes', 'sabado'];
        $labels = ['Domingo', 'Lunes', 'Martes', 'Miércoles', 'Jueves', 'Viernes', 'Sábado'];

        return [
            'dia_semana' => $dow,
            'dia'        => $dias[$dow],
            'dia_label'  => $labels[$dow],
            'abierto'    => count($rangos) > 0,
            'estado'     => 'con_horario',
            'origen'     => 'dia_puntual',
            'rangos'     => $rangos,
            'cierre'     => count($rangos) ? end($rangos)['hasta'] : null,
        ];
    }

    /** Carga el horario del caso. */
    protected function cargar_horario()
    {
        $semana = [];

        for ($dow = 0; $dow < 7; $dow++) {
            $semana[] = $this->dia($dow, [['desde' => '08:00', 'hasta' => '18:00']]);
        }

        $semana[3] = $this->dia(3, [['desde' => '08:00', 'hasta' => '13:00']]);
        $semana[4] = $this->dia(4, [['desde' => '08:00', 'hasta' => '13:00'], ['desde' => '16:00', 'hasta' => '20:00']]);

        BusinessHoursConfig::updateOrCreate(['user_id' => $this->comercio->id], [
            'timezone'       => self::TZ,
            'actualizado_en' => '2026-12-01T10:00:00-03:00',
            'configurado'    => true,
            'semana'         => $semana,
            'dias_crudos'    => [],
            'recibido_at'    => Carbon::now(),
        ]);
    }

    /** Genera la respuesta y devuelve el texto del ÚLTIMO mensaje que viajó al modelo. */
    protected function ultimo_mensaje_que_viaja()
    {
        $this->payload = null;

        (new WhatsappBotAiService())->generate_response($this->chat, $this->config->fresh());

        $this->assertNotNull($this->payload, 'La llamada al modelo tiene que haber salido.');

        $ultimo = $this->payload['messages'][count($this->payload['messages']) - 1];

        if (is_string($ultimo['content'])) {
            return $ultimo['content'];
        }

        $textos = [];

        foreach ($ultimo['content'] as $bloque) {
            if (isset($bloque['text'])) {
                $textos[] = $bloque['text'];
            }
        }

        return implode("\n", $textos);
    }

    /**
     * 🔴 CA22 — Con horario cargado, el último mensaje lleva la fecha de hoy con la hora, la de mañana y el horario de mañana (jueves 8 a 13 y 16 a 20).
     *
     * @group whatsapp
     * @test
     */
    public function ca22_con_horario_cargado_el_turno_trae_hoy_manana_y_el_horario()
    {
        $this->cargar_horario();

        $ultimo = $this->ultimo_mensaje_que_viaja();

        $this->assertStringContainsString('Hoy es miércoles 09/12/2026, 13:25', $ultimo);
        $this->assertStringContainsString('Mañana es jueves 10/12', $ultimo);
        $this->assertStringContainsString('Horario de hoy: 8 a 13', $ultimo);
        $this->assertStringContainsString('Horario de mañana: 8 a 13 y 16 a 20', $ultimo);
    }

    /**
     * 🔴 CA22 — Sin horario cargado va sólo la línea de fecha (y nada de horarios).
     *
     * @group whatsapp
     * @test
     */
    public function ca22_sin_horario_cargado_va_solo_la_fecha()
    {
        $ultimo = $this->ultimo_mensaje_que_viaja();

        $this->assertStringContainsString('Hoy es miércoles 09/12/2026, 13:25', $ultimo);
        $this->assertStringContainsString('Mañana es jueves 10/12', $ultimo);
        $this->assertStringNotContainsString('Horario de mañana', $ultimo);
    }
}
