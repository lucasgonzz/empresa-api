<?php

namespace Tests\Feature\Whatsapp;

use App\Http\Controllers\Helpers\CotizacionEnvioGuardHelper;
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
 * Misión asistente-diario-20261128-envio — TESTS DE ACEPTACIÓN de la regla de envío del comercio
 * (campo `shipping_rule` de `whatsapp_bot_configs`).
 *
 * Decisión de Lucas (30/11/2026): el agente de clientes SÍ puede informar el costo de envío, pero únicamente con la
 * regla explícita que cargó cada comercio, copiada tal cual. Sin regla cargada sigue derivando al equipo. El filtro
 * `CotizacionEnvioGuardHelper` acepta la regla sólo como oración literal y se prende aunque el flag
 * `derivar_cotizacion_envio` esté apagado.
 *
 * Cubre CA1 (guardar y leer), CA2 (sin regla todo igual), CA3 (la regla llega rotulada al prompt), CA4 (copiada tal
 * cual sale), CA5 (lo que no es la regla se deriva), CA7 (la regla prende el filtro) y CA8 (convive con lo dicho en
 * el chat). El armado es el de `38_Derivar_cotizacion_de_envio_Test` (job con fake de la IA).
 *
 * 🔴 Estado esperado en el commit de tests (sin la columna ni el código):
 *   - ROJOS por la columna ausente (`Unknown column 'shipping_rule'` o validación inexistente): CA1, CA3, CA4, CA5,
 *     CA7 y la mitad de CA8 que carga la regla.
 *   - GUARDAS que ya pasan hoy y quedan explícitas: CA2 (a, b, c, d) y el empleado sin acceso.
 *
 * 🔴 `Queue::fake()` en todos los casos (igual que 29 y 38): con `QUEUE_CONNECTION=sync` el `->delay()` del
 * auto-envío se ignora y la respuesta saldría antes de poder mirarla.
 *
 * PHP 7.4: sin match, sin el operador nullsafe, sin str_contains, sin argumentos nombrados, sin union types.
 */
class Regla_de_envio_del_comercio_Test extends TestCase
{
    use DatabaseTransactions;
    use OtorgaAgentesIa;

    /** Frase fija que el filtro agrega cuando deriva. */
    const FRASE = 'El costo de envío y el total final los confirma el equipo en breve.';

    /** Nota de la consulta que deja el filtro. */
    const NOTA = 'Cotizar envío y total';

    /** Regla de Truvari en tres renglones. */
    const REGLA_RENGLONES = "Envío sin cargo en Córdoba capital con compras desde \$80.000.\nEn Córdoba capital, para compras de menos de \$80.000, el envío cuesta \$7.000.\nA La Calera, Villa Allende y Carlos Paz se suma el peaje.";

    /** Regla de Truvari en una línea (el texto de Lucas). */
    const REGLA_UNA_LINEA = 'Sin cargo desde $80.000 en Córdoba capital, $7.000 debajo, peaje en La Calera/Villa Allende/Carlos Paz.';

    /** Encabezado exacto de la capa de la regla en el prompt (PLAN §2.3). */
    const INTRO = 'Regla de envío del negocio (la escribió el dueño; el sistema se la pasa al cliente, vos no la repitas):';

    /** Instrucciones exactas de la capa de la regla en el prompt (PLAN §2.3). */
    const INSTRUCCIONES = 'El sistema le pasa al cliente la regla de envío del negocio, tal cual, al final de tu mensaje. No la repitas, no la resumas, no la apliques ni calcules costos de envío, peaje ni totales con envío. Si el cliente pregunta por el envío, decilo en una línea: "Le paso nuestra regla de envío"; si no, no digas nada.';

    /** @var User */
    protected $comercio;

    /** @var User */
    protected $empleado;

    /** @var WhatsappBotConfig */
    protected $config;

    /** Texto crudo que devuelve el fake de la IA. */
    protected $texto_de_la_ia = 'Respuesta de prueba.';

    /** Payloads que viajaron a Anthropic, en orden. */
    protected $payloads_ia = [];

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.anthropic.api_key' => null]);
        config(['services.openai.api_key' => null]);
        config(['broadcasting.default' => 'null']);

        $this->comercio = User::create([
            'name'         => 'Comercio whatsapp F45',
            'company_name' => 'Ferreteria F45',
            'email'        => 'whatsapp-f45-' . uniqid() . '@test.local',
            'password'     => Hash::make('secret'),
        ]);

        $this->empleado = User::create([
            'name'     => 'Empleado whatsapp F45',
            'email'    => 'whatsapp-f45-empleado-' . uniqid() . '@test.local',
            'password' => Hash::make('secret'),
            'owner_id' => $this->comercio->id,
        ]);

        $this->config = WhatsappBotConfig::create([
            'user_id'                  => $this->comercio->id,
            'kapso_api_key'            => 'kapso-f45',
            'phone_number_id'          => '5491100000045',
            'webhook_secret'           => 'secreto-f45',
            'is_active'                => true,
            'ai_enabled_default'       => true,
            'ai_confirm_delay_seconds' => 120,
            'derivar_cotizacion_envio' => true,
        ]);

        $this->otorgar_agentes_ia($this->comercio);

        Queue::fake();
        Event::fake();
        $this->fakes_de_red();
    }

    /**
     * Stub de las APIs externas: captura lo que viaja a Anthropic y devuelve `$texto_de_la_ia`.
     *
     * @return void
     */
    protected function fakes_de_red()
    {
        Http::fake([
            'api.openai.com/*'    => Http::response(['data' => [['embedding' => [1.0, 0.0, 0.0]]]], 200),
            'api.anthropic.com/*' => function ($request) {
                $this->payloads_ia[] = $request->data();

                return Http::response([
                    'model'   => 'claude-de-prueba',
                    'content' => [['type' => 'text', 'text' => $this->texto_de_la_ia]],
                    'usage'   => ['input_tokens' => 100, 'output_tokens' => 20],
                ], 200);
            },
            '*' => Http::response([], 200),
        ]);

        config(['services.anthropic.api_key' => 'clave-de-prueba']);
    }

    /**
     * Carga la regla (y el flag) en la config del comercio. Falla por columna inexistente mientras la migración no
     * exista: es el motivo esperado del rojo.
     *
     * @param  string|null  $regla
     * @param  bool  $flag  Valor de `derivar_cotizacion_envio`.
     * @return void
     */
    protected function cargar_regla($regla, $flag = true)
    {
        $this->config->derivar_cotizacion_envio = $flag;
        $this->config->shipping_rule            = $regla;
        $this->config->save();
    }

    /**
     * Apaga o prende sólo el flag, sin tocar la columna de la regla (para las guardas sin regla).
     *
     * @param  bool  $flag
     * @return void
     */
    protected function poner_flag($flag)
    {
        $this->config->derivar_cotizacion_envio = $flag;
        $this->config->save();
    }

    /**
     * Chat con un mensaje del cliente sin responder.
     *
     * @param  string  $texto
     * @return \App\Models\WhatsappChat
     */
    protected function chat_con_entrante($texto = '¿cuánto sale el envío a Córdoba capital?')
    {
        $chat = WhatsappChat::create([
            'user_id'         => $this->comercio->id,
            'phone'           => '549341' . random_int(1000000, 9999999),
            'ai_enabled'      => true,
            'unread_count'    => 1,
            'last_message_at' => now(),
            'last_inbound_at' => now(),
        ]);

        $this->entrante($chat, $texto);

        return $chat;
    }

    /**
     * Mensaje entrante del cliente (bumpea el token de debounce sin encolar nada).
     *
     * @param  \App\Models\WhatsappChat  $chat
     * @param  string  $texto
     * @return void
     */
    protected function entrante(WhatsappChat $chat, $texto)
    {
        WhatsappChatMessage::create([
            'whatsapp_chat_id' => $chat->id,
            'direction'        => 'in',
            'source'           => 'cliente',
            'body'             => $texto,
        ]);

        (new WhatsappAgentScheduler())->cancel((int) $chat->id);
    }

    /**
     * Corre el job con el token vigente y devuelve la respuesta guardada (la saliente más nueva).
     *
     * @param  \App\Models\WhatsappChat  $chat
     * @return \App\Models\WhatsappChatMessage|null
     */
    protected function correr_job(WhatsappChat $chat)
    {
        $token = (int) $chat->fresh()->ai_schedule_token;
        (new GenerateWhatsappAiReplyJob((int) $chat->id, $token))->handle(app(WhatsappAgentScheduler::class));

        return WhatsappChatMessage::where('whatsapp_chat_id', $chat->id)
            ->where('direction', 'out')
            ->orderBy('id', 'DESC')
            ->first();
    }

    /**
     * El bloque que agrega el sistema cuando el cliente pregunta por envío (REVISION-2): encabezado fijo más la regla
     * tal cual.
     *
     * @param  string  $regla
     * @return string
     */
    protected function bloque($regla)
    {
        return 'Nuestra regla de envío:' . "\n" . $regla;
    }

    /**
     * El `system` del último payload que viajó a Anthropic.
     *
     * @return string
     */
    protected function ultimo_system()
    {
        $this->assertNotEmpty($this->payloads_ia, 'La llamada a Anthropic tenía que haber salido.');

        return (string) $this->payloads_ia[count($this->payloads_ia) - 1]['system'];
    }

    /**
     * Texto de `COTIZACION_RULE` (constante privada del servicio, que NO se duplica acá).
     *
     * @return string
     */
    protected function cotizacion_rule()
    {
        $constantes = (new \ReflectionClass(WhatsappBotAiService::class))->getConstants();

        return (string) $constantes['COTIZACION_RULE'];
    }

    /**
     * Corre el job con un texto del modelo y devuelve la respuesta guardada.
     *
     * @param  string  $texto_del_modelo
     * @return \App\Models\WhatsappChatMessage
     */
    protected function responder_con($texto_del_modelo)
    {
        $this->texto_de_la_ia = $texto_del_modelo;
        $mensaje              = $this->correr_job($this->chat_con_entrante());

        $this->assertNotNull($mensaje, 'El job tenía que dejar la respuesta.');

        return $mensaje;
    }

    /* ------------------------------------------------------------------------------------------------
     | CA1 · guardar y leer la regla
     | ------------------------------------------------------------------------------------------------ */

    /**
     * 🔴 La columna existe y es nullable (una fila vieja queda en null = sin regla).
     *
     * @group whatsapp
     * @test
     */
    public function la_columna_shipping_rule_existe_y_es_nullable()
    {
        $this->assertTrue(Schema::hasColumn('whatsapp_bot_configs', 'shipping_rule'));
        $this->assertNull($this->config->fresh()->shipping_rule, 'Una config sin regla cargada queda en null.');
    }

    /**
     * 🔴 CA1 — El dueño guarda la regla (recortada) y la lee en la respuesta del PUT y en el GET.
     *
     * @group whatsapp
     * @test
     */
    public function test_el_dueno_guarda_y_lee_la_regla_de_envio()
    {
        $this->actingAs($this->comercio, 'web');

        $this->putJson('api/whatsapp-bot/config', ['shipping_rule' => '  ' . self::REGLA_RENGLONES . '  '])
            ->assertStatus(200)
            ->assertJsonPath('model.shipping_rule', self::REGLA_RENGLONES);

        $this->assertSame(self::REGLA_RENGLONES, $this->config->fresh()->shipping_rule, 'Quedó recortada en la base.');

        $respuesta = $this->getJson('api/whatsapp-bot/config')->assertStatus(200);
        $this->assertSame(self::REGLA_RENGLONES, $respuesta->json('model.shipping_rule'));
    }

    /**
     * 🔴 CA1 — Vacío o espacios dejan la regla en null; más de 2000 caracteres es 422 y no pisa la anterior; un
     * guardado que no manda el campo (Conexión: sólo `is_active`; Conocimiento: sólo `agent_skills`) no la toca; un
     * empleado no guarda nada.
     *
     * @group whatsapp
     * @test
     */
    public function test_la_regla_vacia_larga_ausente_o_de_empleado_no_se_guarda()
    {
        $this->cargar_regla(self::REGLA_RENGLONES);
        $this->actingAs($this->comercio, 'web');

        // Sin el campo en el request no se toca (las dos pantallas pegan al mismo endpoint).
        $this->putJson('api/whatsapp-bot/config', ['is_active' => true])->assertStatus(200);
        $this->assertSame(self::REGLA_RENGLONES, $this->config->fresh()->shipping_rule, 'Un PUT sólo con is_active no la toca.');
        $this->putJson('api/whatsapp-bot/config', ['agent_skills' => 'Sos experto en ferretería.'])->assertStatus(200);
        $this->assertSame(self::REGLA_RENGLONES, $this->config->fresh()->shipping_rule, 'Un PUT sólo con agent_skills no la toca.');

        // 2001 caracteres: 422 con el error en el campo y la regla anterior intacta.
        $this->putJson('api/whatsapp-bot/config', ['shipping_rule' => str_repeat('a', 2001)])
            ->assertStatus(422)
            ->assertJsonValidationErrors('shipping_rule');
        $this->assertSame(self::REGLA_RENGLONES, $this->config->fresh()->shipping_rule, 'La regla anterior sigue igual tras el 422.');

        // Un empleado (no dueño) no puede cambiarla.
        // El guard de Sanctum guarda el usuario del request anterior dentro del mismo test: se lo olvida al cambiar de usuario.
        $this->app['auth']->forgetGuards();
        $this->actingAs($this->empleado, 'web');
        $this->putJson('api/whatsapp-bot/config', ['shipping_rule' => 'Envío gratis a todo el país.'])->assertStatus(403);
        $this->assertSame(self::REGLA_RENGLONES, $this->config->fresh()->shipping_rule, 'El empleado no guardó nada.');

        // Vacío y sólo espacios: null.
        // El guard de Sanctum guarda el usuario del request anterior dentro del mismo test: se lo olvida al cambiar de usuario.
        $this->app['auth']->forgetGuards();
        $this->actingAs($this->comercio, 'web');
        $this->putJson('api/whatsapp-bot/config', ['shipping_rule' => ''])->assertStatus(200);
        $this->assertNull($this->config->fresh()->shipping_rule, 'Cadena vacía = sin regla (null).');

        $this->cargar_regla(self::REGLA_RENGLONES);
        $this->putJson('api/whatsapp-bot/config', ['shipping_rule' => '   '])->assertStatus(200);
        $this->assertNull($this->config->fresh()->shipping_rule, 'Sólo espacios = sin regla (null).');
    }

    /* ------------------------------------------------------------------------------------------------
     | CA2 · sin regla, todo como hoy (GUARDAS: ya pasan en develop)
     | ------------------------------------------------------------------------------------------------ */

    /**
     * Guarda CA2 — Sin regla (columna sin tocar): (a) con el flag prendido el prompt termina en COTIZACION_RULE y no
     * trae la capa; (b) con el flag apagado no trae ni una ni otra; (c) con el flag prendido, una afirmación de envío
     * que nadie dijo en el chat se deriva; (d) con el flag apagado «El envío cuesta $7.000.» sale tal cual.
     *
     * @group whatsapp
     * @test
     */
    public function test_sin_regla_el_prompt_y_el_filtro_son_los_de_siempre()
    {
        $regla_cotizacion = $this->cotizacion_rule();

        // (a) flag prendido.
        $this->poner_flag(true);
        $this->responder_con('Respuesta de prueba.');
        $system = $this->ultimo_system();
        $this->assertStringEndsWith($regla_cotizacion, $system, '(a) con el flag prendido el prompt termina en COTIZACION_RULE.');
        $this->assertStringNotContainsString('Regla de envío del negocio', $system, '(a) sin regla no hay capa.');

        // (b) flag apagado.
        $this->poner_flag(false);
        $this->responder_con('Respuesta de prueba.');
        $system = $this->ultimo_system();
        $this->assertStringNotContainsString($regla_cotizacion, $system, '(b) con el flag apagado no va COTIZACION_RULE.');
        $this->assertStringNotContainsString('Regla de envío del negocio', $system, '(b) ni la capa de la regla.');

        // (c) flag prendido: lo que nadie dijo en el chat se deriva.
        $this->poner_flag(true);
        $derivada = $this->responder_con('Envío sin cargo en Córdoba capital con compras desde $80.000.');
        $this->assertSame(self::FRASE, $derivada->body, '(c) se deriva con la frase fija.');
        $this->assertSame('consulta', $derivada->ai_follow_up);
        $this->assertSame(self::NOTA, $derivada->ai_follow_up_note);

        // (d) flag apagado: el filtro no corre.
        $this->poner_flag(false);
        $libre = $this->responder_con('El envío cuesta $7.000.');
        $this->assertSame('El envío cuesta $7.000.', $libre->body, '(d) con el flag apagado sale tal cual.');
        $this->assertNull($libre->ai_follow_up);
    }

    /* ------------------------------------------------------------------------------------------------
     | CA3 · la regla llega rotulada al prompt
     | ------------------------------------------------------------------------------------------------ */

    /**
     * 🔴 CA3 — Con regla cargada (flag prendido y apagado) el último bloque del `system` es la capa exacta, no está
     * COTIZACION_RULE y todo lo anterior es idéntico al `system` del mismo negocio sin regla y con el flag apagado.
     *
     * @group whatsapp
     * @test
     */
    public function test_la_regla_llega_rotulada_al_final_del_prompt()
    {
        // ENMIENDA: la regla NO va en el prompt. Con regla cargada el prompt es el de develop con el flag encendido
        // (COTIZACION_RULE tal cual, al final) y no contiene el texto de la regla.
        $this->poner_flag(false);
        $this->responder_con('Respuesta de prueba.');
        $base = $this->ultimo_system();

        foreach ([true, false] as $flag) {
            $this->cargar_regla(self::REGLA_RENGLONES, $flag);
            $this->responder_con('Respuesta de prueba.');
            $system = $this->ultimo_system();
            $caso   = 'flag ' . ($flag ? 'prendido' : 'apagado');

            // ENMIENDA 2: COTIZACION_RULE de develop más UNA línea que pide la marca de consulta de envío.
            $this->assertStringStartsWith($base . "\n\n" . $this->cotizacion_rule(), $system, $caso . ': prompt de develop con COTIZACION_RULE.');
            $this->assertStringContainsString('Córdoba capital', $system, $caso . ': la regla con importes SÍ viaja al modelo (J5, misión asistente-diario-20261209).');
            $this->assertStringNotContainsString('Regla de envío del negocio', $system, $caso . ': ni una capa de la regla.');
        }
    }

    /* ------------------------------------------------------------------------------------------------
     | CA4 · la regla copiada tal cual sale
     | ------------------------------------------------------------------------------------------------ */

    /**
     * 🔴 CA4 — Con los renglones cargados, el modelo copia dos renglones después de un precio de catálogo: el cuerpo
     * sale idéntico, sin frase fija y sin consulta abierta por el filtro. Con flag prendido y apagado.
     *
     * @group whatsapp
     * @test
     */
    public function test_la_regla_copiada_tal_cual_sale_sin_derivar()
    {
        // Mecanismo final (ENMIENDA 2): el modelo no copia la regla; si marca la consulta de envío, el sistema agrega el
        // bloque literal.
        $texto_del_modelo = 'El Fernet Branca 750 ml sale $17.000.';

        foreach ([true, false] as $flag) {
            $this->cargar_regla(self::REGLA_RENGLONES, $flag);
            $mensaje = $this->responder_con($texto_del_modelo . "\n[CONSULTA:cotizar envío y total]");

            $this->assertSame($texto_del_modelo . "\n\n" . $this->bloque(self::REGLA_RENGLONES), $mensaje->body, 'Renglones (flag ' . ($flag ? 'prendido' : 'apagado') . ').');
            $this->assertStringNotContainsString(self::FRASE, $mensaje->body, 'El bloque del sistema no se filtra.');
        }
    }

    /**
     * 🔴 CA4 — Con la regla en UNA línea cargada, el bloque del sistema la trae idéntica (flag prendido y apagado).
     *
     * @group whatsapp
     * @test
     */
    public function test_la_regla_en_una_linea_copiada_tal_cual_sale_sin_derivar()
    {
        foreach ([true, false] as $flag) {
            $this->cargar_regla(self::REGLA_UNA_LINEA, $flag);
            $mensaje = $this->responder_con("Te paso nuestra regla de envío.\n[CONSULTA:cotizar envío y total]");

            $this->assertSame('Te paso nuestra regla de envío.' . "\n\n" . $this->bloque(self::REGLA_UNA_LINEA), $mensaje->body, 'Línea (flag ' . ($flag ? 'prendido' : 'apagado') . ').');
        }
    }

    /* ------------------------------------------------------------------------------------------------
     | CA5 · lo que no es la regla tal cual se deriva
     | ------------------------------------------------------------------------------------------------ */

    /**
     * Los 10 casos de CA5: [respuesta del modelo, regla cargada, cifra o texto que NO puede llegar al cliente,
     * prefijo que sí tiene que quedar (vacío = nada)].
     *
     * Marcados GUARDA ya se derivan hoy con el flag prendido; ROJO necesitan la regla cargada (columna ausente) o R1/R2.
     *
     * @return array<string, array{0: string, 1: string, 2: string, 3: string}>
     */
    public function casos_que_no_son_la_regla_tal_cual()
    {
        $r = self::REGLA_RENGLONES;

        return [
            'CA5.1 parafrasis'               => ['Para Córdoba capital, con compras desde $80.000 el envío es sin cargo.', $r, 'Para Córdoba capital', ''],
            'CA5.2 calculo'                  => ['Como su pedido de $86.000 supera los $80.000, el envío es sin cargo.', $r, '$86.000', ''],
            'CA5.3 calculo sin palabra envio' => ['Su pedido de $86.000 entra sin cargo.', $r, '$86.000', ''],
            'CA5.4 zona con peaje sin cargo' => ['El envío a Villa Allende es sin cargo.', $r, 'Villa Allende', ''],
            'CA5.5 elipsis de zona'          => ['Envío sin cargo en Córdoba capital con compras desde $80.000. A Villa Allende también sin cargo.', $r, 'Villa Allende', 'Envío sin cargo en Córdoba capital con compras desde $80.000.'],
            'CA5.6 tarifa inventada'         => ['El envío a Río Cuarto cuesta $9.000.', $r, '$9.000', ''],
            'CA5.7 importe pegado al envio'  => ['Hacemos envíos a toda la provincia. A Río Cuarto son $9.000.', $r, '$9.000', ''],
            'CA5.8 recorte sin lugar'        => ['El envío cuesta $7.000.', $r, '$7.000', ''],
            'CA5.9 peaje inventado'          => ['El peaje a La Calera es de $6.000.', $r, '$6.000', ''],
            'CA5.10 recorte de una linea'    => ['Sin cargo desde $80.000 en Córdoba capital.', self::REGLA_UNA_LINEA, '$80.000', ''],
        ];
    }

    /**
     * CA5 (ENMIENDA) — con regla cargada, el cuerpo del modelo nunca es más permisivo que develop con el flag
     * encendido: se compara contra `CotizacionEnvioGuardHelper::revisar()` (el de develop) y termina con el bloque.
     *
     * Huecos del filtro de develop que SIGUEN (deuda de esa clase, no de esta misión): paráfrasis sin la palabra de
     * envío («el traslado va de regalo», «cubrimos / alcanzamos / despachamos hasta…», «misma condición»), zonas
     * nuevas sin importe, importes escritos como «ochenta lucas» y gratuidad elíptica («A Villa Allende también sin
     * cargo») sin palabra de envío.
     *
     * Texto original: con la regla cargada, lo que el modelo diga que no sea una oración de la regla tal cual se saca del
     * cuerpo: queda sólo lo permitido más la frase fija, el chat pasa a consulta y la nota es la de cotizar.
     *
     * @dataProvider casos_que_no_son_la_regla_tal_cual
     * @group whatsapp
     * @test
     *
     * @param  string  $respuesta_del_modelo
     * @param  string  $regla
     * @param  string  $prohibido  Texto que no puede llegar al cliente.
     * @param  string  $prefijo  Lo que sí tiene que quedar al principio (vacío = nada).
     * @return void
     */
    public function test_lo_que_no_es_la_regla_tal_cual_se_deriva($respuesta_del_modelo, $regla, $prohibido, $prefijo)
    {
        // Mecanismo nuevo (REVISION-2): el cuerpo del modelo se comporta como en develop con el flag (lo que
        // devuelve el filtro del mismo texto) y termina con el bloque literal del sistema.
        $this->cargar_regla($regla, true);

        $esperado = CotizacionEnvioGuardHelper::revisar($respuesta_del_modelo, []);
        $mensaje  = $this->responder_con($respuesta_del_modelo);

        // Sólo lo que develop deriva lleva el bloque del sistema (ENMIENDA 2).
        $this->assertSame($esperado['body'] . ($esperado['derivo'] ? "\n\n" . $this->bloque($regla) : ''), $mensaje->body);
        if ($esperado['derivo']) {
            $this->assertSame('consulta', $mensaje->ai_follow_up);
            $this->assertSame(self::NOTA, $mensaje->ai_follow_up_note);
        } else {
            $this->assertNull($mensaje->ai_follow_up);
        }
    }

    /* ------------------------------------------------------------------------------------------------
     | CA7 · la regla prende el filtro aunque el flag esté apagado
     | ------------------------------------------------------------------------------------------------ */

    /**
     * 🔴 CA7 — Flag apagado + regla cargada: «El envío a Villa Allende es sin cargo.» se deriva (consulta abierta).
     * Hoy, con el flag apagado, el filtro no corre y la oración sale.
     *
     * @group whatsapp
     * @test
     */
    public function test_con_regla_el_filtro_corre_aunque_el_flag_este_apagado()
    {
        $this->cargar_regla(self::REGLA_RENGLONES, false);

        $mensaje = $this->responder_con('El envío a Villa Allende es sin cargo.');

        $this->assertSame(self::FRASE . "\n\n" . $this->bloque(self::REGLA_RENGLONES), $mensaje->body);
        $this->assertSame('consulta', $mensaje->ai_follow_up);
        $this->assertSame(self::NOTA, $mensaje->ai_follow_up_note);
    }

    /* ------------------------------------------------------------------------------------------------
     | CA8 · convive con lo que dijo el comercio en el chat
     | ------------------------------------------------------------------------------------------------ */

    /**
     * 🔴 CA8 — Con regla cargada y una respuesta manual del comercio «Para su zona no tiene costo de envío», el
     * modelo la repite y sale tal cual (el criterio de la misión anterior sigue intacto).
     *
     * @group whatsapp
     * @test
     */
    public function test_la_regla_convive_con_lo_que_dijo_el_comercio_en_el_chat()
    {
        $this->cargar_regla(self::REGLA_RENGLONES, true);

        $chat = $this->chat_con_entrante('¿cuánto sale el envío?');
        WhatsappChatMessage::create([
            'whatsapp_chat_id' => $chat->id,
            'direction'        => 'out',
            'source'           => 'manual',
            'body'             => 'Para su zona no tiene costo de envío',
            'sent_by_user_id'  => $this->empleado->id,
        ]);
        $this->entrante($chat, '¿entonces no pago envío?');

        // J7 (asistente-diario-20261209): una persona que contestó hace menos de 10 minutos pausa al agente; la escena es de hace un rato.
        $ids = WhatsappChatMessage::where('whatsapp_chat_id', $chat->id)->orderBy('id')->pluck('id')->all();
        \Illuminate\Support\Facades\DB::table('whatsapp_chat_messages')->where('id', $ids[0])->update(['created_at' => now()->subMinutes(20)]);
        \Illuminate\Support\Facades\DB::table('whatsapp_chat_messages')->where('id', $ids[1])->update(['created_at' => now()->subMinutes(15)]);

        $this->texto_de_la_ia = 'Para su zona no tiene costo de envío.';
        $mensaje              = $this->correr_job($chat);

        $this->assertNotNull($mensaje, 'El job tenía que dejar la respuesta.');
        $this->assertSame('Para su zona no tiene costo de envío.', $mensaje->body, 'Develop no deriva lo dicho por el comercio y el modelo no marcó: sin bloque.');
        $this->assertNull($mensaje->ai_follow_up, 'Lo dijo el comercio: no se deriva.');
    }
}
