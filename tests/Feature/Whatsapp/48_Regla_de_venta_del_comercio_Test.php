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
use Illuminate\Support\Facades\Schema;
use Tests\Feature\AgentesIa\OtorgaAgentesIa;
use Tests\TestCase;

/**
 * Misión agente-regla-de-venta — TESTS DE ACEPTACIÓN del campo `sales_rule` de `whatsapp_bot_configs`
 * («Regla de venta» del comercio): contrato del endpoint (CA1), permisos (CA2) y prompt (CA3).
 *
 * Decisión de Lucas (30/11/2026): cada comercio puede cargar un texto libre con su forma de vender (ej. Truvari: vinos
 * y espumantes sólo por caja cerrada) y el sistema se lo pasa al cliente TAL CUAL cuando pregunta por esa condición.
 * La regla NO viaja al modelo: al prompt sólo se suma UNA línea al final que le pide marcar [CONSULTA:regla de venta].
 * Con la regla vacía el prompt es idéntico, byte a byte, al de hoy.
 *
 * 🔴 Estado esperado en el commit de tests (sin la columna ni el código):
 *   - ROJOS por la columna/línea ausente (`Unknown column 'sales_rule'`, validación inexistente o línea del prompt
 *     inexistente): CA1 (los dos tests) y CA3 (los cuatro).
 *   - GUARDA que ya pasa hoy y queda explícita: CA2 (el empleado ya recibe 403 en `update_config`).
 *
 * 🔴 `Queue::fake()` en todos los casos (igual que 45 y 46): con `QUEUE_CONNECTION=sync` el `->delay()` del auto-envío
 * se ignora y la respuesta saldría antes de poder mirarla.
 *
 * PHP 7.4: sin match, sin operador nullsafe, sin str_contains, sin argumentos nombrados, sin union types.
 */
class Regla_de_venta_del_comercio_Test extends TestCase
{
    use DatabaseTransactions;
    use OtorgaAgentesIa;

    /** Regla literal del dueño de Truvari (chat 73, 30/11/2026). */
    const REGLA = 'En todo lo que se refiere vinos y espumantes, los comercializamos por caja cerrada únicamente.';

    /** Regla en dos renglones (dato de prueba para fijar los saltos de línea). */
    const REGLA_RENGLONES = "Vinos y espumantes: por caja cerrada únicamente.\nEl resto de los productos, por unidad.";

    /** Regla de envío de prueba (para ver que las dos reglas conviven y no se pisan). */
    const REGLA_ENVIO = "Envío sin cargo en Córdoba capital con compras desde \$80.000.\nA La Calera se suma el peaje.";

    /**
     * Línea EXACTA que el sistema suma al final del prompt cuando hay regla de venta (PLAN §2). Se escribe literal
     * (no se lee de la constante del servicio) para que el test falle por «línea inexistente» y no por constante.
     */
    const LINEA_DE_VENTA = 'Si el cliente pregunta cómo vendemos un producto (por unidad, por caja o bulto, cantidades mínimas o compra mínima), no le digas que sí, que no ni que lo consultás, y no escribas nada sobre eso: terminá con [CONSULTA:regla de venta] (puede ir además de otra marca) y el sistema le pasa nuestra regla de venta.';

    /** @var User Dueño del comercio. */
    protected $comercio;

    /** @var User Empleado del comercio (owner_id = dueño). */
    protected $empleado;

    /** @var WhatsappBotConfig Config del bot del comercio. */
    protected $config;

    /** @var array Payloads que viajaron a Anthropic, en orden. */
    protected $payloads_ia = [];

    /**
     * Dueño y empleado con la extensión de agentes, config sin reglas y la IA falsa que captura lo que viaja.
     *
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();

        config(['services.anthropic.api_key' => 'clave-de-prueba']);
        config(['services.openai.api_key' => null]);
        config(['broadcasting.default' => 'null']);

        $this->comercio = User::create([
            'name'         => 'Comercio whatsapp F48',
            'company_name' => 'Vinoteca F48',
            'email'        => 'whatsapp-f48-' . uniqid() . '@test.local',
            'password'     => Hash::make('secret'),
        ]);

        $this->empleado = User::create([
            'name'     => 'Empleado whatsapp F48',
            'email'    => 'whatsapp-f48-empleado-' . uniqid() . '@test.local',
            'password' => Hash::make('secret'),
            'owner_id' => $this->comercio->id,
        ]);

        $this->config = WhatsappBotConfig::create([
            'user_id'                  => $this->comercio->id,
            'kapso_api_key'            => 'kapso-f48',
            'phone_number_id'          => '5491100000048',
            'webhook_secret'           => 'secreto-f48',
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
            'api.anthropic.com/*' => function ($request) {
                $this->payloads_ia[] = $request->data();

                return Http::response([
                    'model'   => 'claude-de-prueba',
                    'content' => [['type' => 'text', 'text' => 'Hola.']],
                    'usage'   => ['input_tokens' => 100, 'output_tokens' => 20],
                ], 200);
            },
            '*' => Http::response([], 200),
        ]);
    }

    /**
     * Escribe la regla de venta directo en la base (sin pasar por el endpoint). Falla con «Unknown column
     * 'sales_rule'» mientras la migración no exista: es el motivo esperado del rojo.
     *
     * @param  string|null  $regla
     * @return void
     */
    protected function cargar_regla_de_venta($regla)
    {
        WhatsappBotConfig::where('id', $this->config->id)->update(['sales_rule' => $regla]);
    }

    /**
     * Escribe la regla de envío y el flag directo en la base.
     *
     * @param  string|null  $regla
     * @param  bool  $flag
     * @return void
     */
    protected function cargar_regla_de_envio($regla, $flag = false)
    {
        $this->config->shipping_rule            = $regla;
        $this->config->derivar_cotizacion_envio = $flag;
        $this->config->save();
    }

    /**
     * Lee la regla de venta desde la base (columna directa, sin cache del modelo).
     *
     * @return string|null
     */
    protected function regla_de_venta_en_base()
    {
        return WhatsappBotConfig::where('id', $this->config->id)->value('sales_rule');
    }

    /**
     * Lee la regla de envío desde la base.
     *
     * @return string|null
     */
    protected function regla_de_envio_en_base()
    {
        return WhatsappBotConfig::where('id', $this->config->id)->value('shipping_rule');
    }

    /**
     * Corre el job de una charla nueva con un mensaje del cliente y devuelve el `system` que viajó al modelo.
     *
     * @return string
     */
    protected function system_enviado()
    {
        // El job se omite si hay una respuesta esperando: se da por enviada la de la corrida anterior.
        WhatsappChatMessage::query()->update(['ai_status' => null]);

        $chat = WhatsappChat::create([
            'user_id'         => $this->comercio->id,
            'phone'           => '549341' . random_int(1000000, 9999999),
            'ai_enabled'      => true,
            'unread_count'    => 1,
            'last_message_at' => now(),
            'last_inbound_at' => now(),
        ]);

        WhatsappChatMessage::create([
            'whatsapp_chat_id' => $chat->id,
            'direction'        => 'in',
            'source'           => 'cliente',
            'body'             => 'Hola',
        ]);
        (new WhatsappAgentScheduler())->cancel((int) $chat->id);

        $cantidad_antes = count($this->payloads_ia);
        $token          = (int) $chat->fresh()->ai_schedule_token;
        (new GenerateWhatsappAiReplyJob((int) $chat->id, $token))->handle(app(WhatsappAgentScheduler::class));

        $this->assertGreaterThan($cantidad_antes, count($this->payloads_ia), 'La llamada a Anthropic tenía que haber salido.');

        return (string) $this->payloads_ia[count($this->payloads_ia) - 1]['system'];
    }

    /**
     * Texto de `SHIPPING_RULE_ASK_MARKER` (constante privada que ya existe en el servicio; no se duplica acá).
     *
     * @return string
     */
    protected function linea_de_envio()
    {
        $constantes = (new \ReflectionClass(WhatsappBotAiService::class))->getConstants();

        return (string) $constantes['SHIPPING_RULE_ASK_MARKER'];
    }

    /* ------------------------------------------------------------------------------------------------
     | CA1 · guardar y leer la regla de venta
     | ------------------------------------------------------------------------------------------------ */

    /**
     * 🔴 CA1 — La columna existe y es null en una config nueva; el dueño guarda la regla recortada y la lee en la
     * respuesta del PUT, en la base y en el GET (con los saltos de línea intactos).
     *
     * @group whatsapp
     * @test
     */
    public function test_el_dueno_guarda_y_lee_la_regla_de_venta()
    {
        $this->assertTrue(Schema::hasColumn('whatsapp_bot_configs', 'sales_rule'), 'La columna sales_rule tiene que existir.');
        $this->assertNull($this->regla_de_venta_en_base(), 'Una config nueva queda sin regla (null).');

        $this->actingAs($this->comercio, 'web');

        $this->putJson('api/whatsapp-bot/config', ['sales_rule' => '  ' . self::REGLA_RENGLONES . '  '])
            ->assertStatus(200)
            ->assertJsonPath('model.sales_rule', self::REGLA_RENGLONES);

        $this->assertSame(self::REGLA_RENGLONES, $this->regla_de_venta_en_base(), 'Quedó recortada en la base.');

        $respuesta = $this->getJson('api/whatsapp-bot/config')->assertStatus(200);
        $this->assertSame(self::REGLA_RENGLONES, $respuesta->json('model.sales_rule'), 'El GET devuelve la regla.');
    }

    /**
     * 🔴 CA1 — Vacío o espacios dejan la regla en null; más de 2000 caracteres es 422 con el error en el campo y no pisa
     * la anterior; un PUT que no manda el campo (sólo `is_active`, sólo `agent_skills` o sólo `shipping_rule`) no la
     * toca; y un PUT sólo con `sales_rule` no toca `shipping_rule`.
     *
     * @group whatsapp
     * @test
     */
    public function test_vacia_larga_o_ausente_no_pisa_y_no_toca_la_de_envio()
    {
        $this->cargar_regla_de_venta(self::REGLA_RENGLONES);
        $this->actingAs($this->comercio, 'web');

        // Sin el campo en el request no se toca (las pantallas de Conexión y Conocimiento pegan al mismo endpoint).
        $this->putJson('api/whatsapp-bot/config', ['is_active' => true])->assertStatus(200);
        $this->assertSame(self::REGLA_RENGLONES, $this->regla_de_venta_en_base(), 'Un PUT sólo con is_active no la toca.');

        $this->putJson('api/whatsapp-bot/config', ['agent_skills' => 'Sos experto en vinos.'])->assertStatus(200);
        $this->assertSame(self::REGLA_RENGLONES, $this->regla_de_venta_en_base(), 'Un PUT sólo con agent_skills no la toca.');

        $this->putJson('api/whatsapp-bot/config', ['shipping_rule' => self::REGLA_ENVIO])->assertStatus(200);
        $this->assertSame(self::REGLA_RENGLONES, $this->regla_de_venta_en_base(), 'Un PUT sólo con shipping_rule no la toca.');
        $this->assertSame(self::REGLA_ENVIO, $this->regla_de_envio_en_base());

        // El camino inverso: guardar sólo la de venta deja la de envío como estaba.
        $this->putJson('api/whatsapp-bot/config', ['sales_rule' => self::REGLA])->assertStatus(200);
        $this->assertSame(self::REGLA, $this->regla_de_venta_en_base());
        $this->assertSame(self::REGLA_ENVIO, $this->regla_de_envio_en_base(), 'Un PUT sólo con sales_rule no toca shipping_rule.');

        // 2001 caracteres: 422 con el error en el campo y la regla anterior intacta.
        $this->putJson('api/whatsapp-bot/config', ['sales_rule' => str_repeat('a', 2001)])
            ->assertStatus(422)
            ->assertJsonValidationErrors('sales_rule');
        $this->assertSame(self::REGLA, $this->regla_de_venta_en_base(), 'La regla anterior sigue igual tras el 422.');

        // Vacío y sólo espacios: null.
        $this->putJson('api/whatsapp-bot/config', ['sales_rule' => ''])->assertStatus(200);
        $this->assertNull($this->regla_de_venta_en_base(), 'Cadena vacía = sin regla (null).');

        $this->cargar_regla_de_venta(self::REGLA);
        $this->putJson('api/whatsapp-bot/config', ['sales_rule' => '   '])->assertStatus(200);
        $this->assertNull($this->regla_de_venta_en_base(), 'Sólo espacios = sin regla (null).');
    }

    /* ------------------------------------------------------------------------------------------------
     | CA2 · sólo el dueño (GUARDA: ya pasa en develop)
     | ------------------------------------------------------------------------------------------------ */

    /**
     * Guarda CA2 — Un empleado (owner_id = dueño) que manda `sales_rule` recibe 403 y la base queda como estaba. Ya pasa
     * hoy (el `is_owner()` de `update_config` corta antes de validar) y se deja fijado para que nadie lo afloje.
     *
     * @group whatsapp
     * @test
     */
    public function test_el_empleado_no_guarda_la_regla_de_venta()
    {
        $antes = $this->config->fresh()->toArray();

        $this->actingAs($this->empleado, 'web');
        $this->putJson('api/whatsapp-bot/config', ['sales_rule' => 'Todo a mitad de precio.'])->assertStatus(403);

        $this->assertSame($antes, $this->config->fresh()->toArray(), 'El empleado no cambió nada en la config.');
    }

    /* ------------------------------------------------------------------------------------------------
     | CA3 · el prompt
     | ------------------------------------------------------------------------------------------------ */

    /**
     * 🔴 CA3 — Con `sales_rule` en null y con `'   '` (escrito directo en la base) el `system` es el mismo string y no
     * menciona la regla de venta: sin regla el prompt es el de siempre, byte a byte.
     *
     * @group whatsapp
     * @test
     */
    public function test_sin_regla_el_prompt_es_el_de_siempre()
    {
        $sin_regla = $this->system_enviado();

        $this->cargar_regla_de_venta('   ');
        $con_espacios = $this->system_enviado();

        $this->assertSame($sin_regla, $con_espacios, 'Null y sólo espacios dan el mismo prompt.');
        $this->assertStringNotContainsString('regla de venta', $sin_regla, 'Sin regla el prompt no habla de regla de venta.');
        $this->assertStringNotContainsString(self::LINEA_DE_VENTA, $sin_regla);
    }

    /**
     * 🔴 CA3 — Con regla cargada el `system` es EXACTAMENTE el de sin regla más una línea al final, separada por una
     * línea en blanco (así el prompt de antes sigue siendo prefijo del de después, como fijan 21_ y 28_).
     *
     * @group whatsapp
     * @test
     */
    public function test_con_regla_el_prompt_suma_solo_la_linea_al_final()
    {
        $sin_regla = $this->system_enviado();

        $this->cargar_regla_de_venta(self::REGLA);
        $con_regla = $this->system_enviado();

        $this->assertSame($sin_regla . "\n\n" . self::LINEA_DE_VENTA, $con_regla);
    }

    /**
     * 🔴 CA3 — La regla NO viaja al modelo: ni el texto del dueño ni sus palabras clave aparecen en el prompt (la
     * agrega el sistema, literal, después de la respuesta).
     *
     * @group whatsapp
     * @test
     */
    public function test_la_regla_no_viaja_al_prompt()
    {
        $this->cargar_regla_de_venta(self::REGLA);
        $system = $this->system_enviado();

        // Primero que la línea del sistema esté (si no, el test pasaría por ausencia de todo).
        $this->assertStringContainsString(self::LINEA_DE_VENTA, $system, 'La línea que pide la marca tiene que estar.');

        $this->assertStringNotContainsString(self::REGLA, $system, 'El texto del dueño no va en el prompt.');
        $this->assertStringNotContainsString('caja cerrada', $system, 'Ni sus palabras.');
        $this->assertStringNotContainsString('espumantes', $system);
    }

    /**
     * 🔴 CA3 — Con las dos reglas el prompt termina en la línea de envío y después la de venta (la de venta va última);
     * con sólo la de envío termina en la de envío, como hoy.
     *
     * @group whatsapp
     * @test
     */
    public function test_con_las_dos_reglas_la_de_venta_va_ultima()
    {
        $linea_de_envio = $this->linea_de_envio();

        // Sólo la regla de envío. Esta regla trae importes ($80.000): desde asistente-diario-20261209 (J5) el prompt cierra con la capa de
        // montos, que va AL FINAL, después de la línea de envío.
        $this->cargar_regla_de_envio(self::REGLA_ENVIO, false);
        $solo_envio = $this->system_enviado();
        $this->assertStringContainsString($linea_de_envio, $solo_envio, 'Sólo envío: la línea de envío sigue en el prompt.');
        $this->assertStringNotContainsString('regla de venta', $solo_envio);

        // La capa de montos es lo que sigue a la línea de envío.
        $corte = strpos($solo_envio, $linea_de_envio) + strlen($linea_de_envio);
        $hasta_la_linea = substr($solo_envio, 0, $corte);
        $capa = substr($solo_envio, $corte);
        $this->assertStringStartsWith("\n\n", $capa);
        $this->assertStringContainsString('$80.000', $capa, 'La capa de montos trae la regla.');

        // Las dos: ...envío + línea en blanco + venta, y la capa de montos al final.
        $this->cargar_regla_de_venta(self::REGLA);
        $las_dos = $this->system_enviado();
        $this->assertStringEndsWith($linea_de_envio . "\n\n" . self::LINEA_DE_VENTA . $capa, $las_dos);
        $this->assertSame($hasta_la_linea . "\n\n" . self::LINEA_DE_VENTA . $capa, $las_dos, 'Lo anterior no cambia: sólo se suma la línea de venta antes de la capa de montos.');
    }
}
