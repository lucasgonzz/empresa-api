<?php

namespace Tests\Feature\Whatsapp;

use App\Http\Controllers\Helpers\WhatsappChatHelper;
use App\Jobs\GenerateWhatsappAiReplyJob;
use App\Models\AiAvisoDelAsistente;
use App\Models\AiTokenUsage;
use App\Models\User;
use App\Models\WhatsappBotConfig;
use App\Models\WhatsappChat;
use App\Models\WhatsappChatMessage;
use App\Services\WhatsappAgentScheduler;
use App\Services\WhatsappBotAiService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\Concerns\EscondeColumnas;
use Tests\Feature\AgentesIa\OtorgaAgentesIa;
use Tests\TestCase;

/**
 * Misión whatsapp-corte-saldo-agotado (14/12/2026), CA1 a CA9 — el agente de WhatsApp para clientes se corta
 * cuando se agota el saldo mensual del plan de Agentes.
 *
 * 🔴 EL CASO REAL: los tokens del agente de WhatsApp suman al gasto del mes (`TopeDeTokensHelper::gasto_del_mes`), pero
 * el agente no consultaba el saldo: seguía contestando con el saldo agotado, mientras que el asistente personal, Serper
 * y las imágenes sí se cortaban. Contrato:
 *
 *   - Con el saldo agotado del DUEÑO (tope de gasto efectivo alcanzado) el job NO llama al modelo, NO crea borrador, y deja
 *     el chat como consulta con la nota «El saldo de IA del mes se agotó: contestá vos.». El entrante queda intacto.
 *   - «Sugerir respuesta» y «Resumen» dan 422 con un mensaje claro y `code = 'saldo_agotado'`; escribir a mano sigue andando.
 *   - Exentos: modo demostración, chats `is_test` y la simulación de la prueba (invariantes).
 *   - Sin estado de «cortado»: al reponerse el saldo el agente vuelve solo. Si la consulta del saldo falla, el agente sigue.
 *   - El aviso al dueño se registra UNA vez por dueño y mes (tabla `ai_avisos_del_asistente`).
 *
 * Fixture: hoy = 15/12/2026 12:00, tope US$ 10, tarifa de claude-opus-5 a US$ 25 el millón de salida. «Saldo agotado» = 400.000
 * tokens de salida (US$ 10,00 exactos); «con saldo» = 200.000 (US$ 5,00). Nada sale a la red: el modelo es un Http::fake.
 *
 * Verdes a propósito ANTES de construir (fijan invariantes que no se pueden romper): CA2, CA6 y CA8.
 *
 * PHP 7.4 (nada de `?->`, `match` ni `str_contains`). No se usa `Log::spy()`: el job llama a `Log::channel('daily')`.
 *
 * @group whatsapp
 */
class Test85_Corte_por_saldo_agotado_Test extends TestCase
{
    use DatabaseTransactions;
    use OtorgaAgentesIa;
    use EscondeColumnas;

    /** La nota que queda en el chat. */
    const NOTA = 'El saldo de IA del mes se agotó: contestá vos.';

    /** El mensaje del 422 de «Sugerir respuesta». */
    const MENSAJE_SUGERENCIA = 'Se agotó el saldo de IA de este mes de tu plan: no se pueden generar sugerencias. Podés escribirle vos al cliente.';

    /** El mensaje del 422 de «Resumen». */
    const MENSAJE_RESUMEN = 'Se agotó el saldo de IA de este mes de tu plan: no se puede generar el resumen.';

    /** Tarifas del modelo del fixture (como `41_Saldo_mensual_imagenes_y_serper_Test::PRECIOS`). */
    const PRECIOS = [
        'claude-opus-5' => ['input' => 5.00, 'output' => 25.00, 'cache_write' => 6.25, 'cache_read' => 0.50],
    ];

    /** @var User */
    protected $comercio;

    /** @var User */
    protected $empleado;

    /** @var WhatsappBotConfig */
    protected $config;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow(Carbon::parse('2026-12-15 12:00:00'));

        config(['services.deepseek.api_key' => 'clave-de-prueba']);
        config(['services.openai.api_key' => null]);
        config(['broadcasting.default' => 'null']);

        $this->comercio = User::create([
            'name'         => 'Comercio saldo agotado',
            'company_name' => 'Ferretería saldo',
            'email'        => 'whatsapp-85-' . uniqid() . '@test.local',
            'password'     => Hash::make('secret'),
        ]);

        $this->empleado = User::create([
            'name'     => 'Empleado saldo agotado',
            'email'    => 'whatsapp-85-empleado-' . uniqid() . '@test.local',
            'password' => Hash::make('secret'),
            'owner_id' => $this->comercio->id,
        ]);

        $this->config = WhatsappBotConfig::create([
            'user_id'                  => $this->comercio->id,
            'kapso_api_key'            => 'kapso-85',
            'phone_number_id'          => '5491100000085',
            'webhook_secret'           => 'secreto-85',
            'is_active'                => true,
            'ai_enabled_default'       => true,
            'ai_confirm_delay_seconds' => 120,
            'derivar_cotizacion_envio' => false,
        ]);

        $this->otorgar_agentes_ia($this->comercio);

        $this->con_tope(10);

        Queue::fake();
        Event::fake();

        $this->fakes_de_red();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    // ------------------------------------------------------------------------------------------
    // Fixtures
    // ------------------------------------------------------------------------------------------

    /**
     * Stubs de las APIs externas. El `'*'` final evita que una request sin stub salga a la red de verdad.
     *
     * @return void
     */
    protected function fakes_de_red()
    {
        Http::fake([
            'api.openai.com/*'   => Http::response(['data' => [['embedding' => [1.0, 0.0, 0.0]]]], 200),
            'api.deepseek.com/*' => Http::response([
                'model'   => 'deepseek-de-prueba',
                'content' => [['type' => 'text', 'text' => 'Sí, tenemos tornillos. ¿Cuántos necesitás?']],
                'usage'   => ['input_tokens' => 100, 'output_tokens' => 20],
            ], 200),
            'api.kapso.ai/*'     => Http::response(['messages' => [['id' => 'wamid.T85']]], 200),
            '*'                  => Http::response([], 200),
        ]);
    }

    /**
     * Tope de gasto mensual y tabla de precios del dueño, como los manda el admin. Con `$con_precios = false` el tope no rige.
     *
     * @param  float|null  $tope
     * @param  bool  $con_precios
     * @return void
     */
    protected function con_tope($tope, $con_precios = true)
    {
        $this->comercio->plan_ia_tope_gasto_usd_mensual = $tope;
        $this->comercio->plan_ia_precios = $con_precios ? json_encode(self::PRECIOS) : null;
        $this->comercio->save();
    }

    /**
     * Una fila de consumo del dueño del mes: `$output_tokens` de salida de claude-opus-5 (400.000 = US$ 10,00).
     *
     * @param  int  $output_tokens
     * @return void
     */
    protected function tokens_de_salida($output_tokens)
    {
        AiTokenUsage::create([
            'user_id'                     => $this->comercio->id,
            'auth_user_id'                => $this->comercio->id,
            'proceso'                     => 'chat_mensaje',
            'proveedor'                   => 'anthropic',
            'modelo'                      => 'claude-opus-5',
            'input_tokens'                => 0,
            'output_tokens'               => (int) $output_tokens,
            'cache_creation_input_tokens' => 0,
            'cache_read_input_tokens'     => 0,
            'created_at'                  => Carbon::now(),
            'updated_at'                  => Carbon::now(),
        ]);
    }

    /** Deja el saldo del dueño agotado (US$ 10,00 de 10). */
    protected function agotar_el_saldo()
    {
        $this->tokens_de_salida(400000);
    }

    /** Deja saldo disponible (US$ 5,00 de 10). */
    protected function dejar_saldo()
    {
        $this->tokens_de_salida(200000);
    }

    /**
     * Un chat del comercio con un entrante sin responder y la ventana de 24 h abierta.
     *
     * @param  string  $telefono
     * @param  string  $mensaje
     * @return WhatsappChat
     */
    protected function chat_que_escribe($telefono = '5493416008501', $mensaje = 'hola, ¿tenés tornillos?')
    {
        $chat = WhatsappChat::create([
            'user_id'         => $this->comercio->id,
            'phone'           => $telefono,
            'ai_enabled'      => true,
            'unread_count'    => 1,
            'last_message_at' => now(),
            'last_inbound_at' => now(),
        ]);

        WhatsappChatMessage::create(['whatsapp_chat_id' => $chat->id, 'direction' => 'in', 'source' => 'cliente', 'body' => $mensaje]);

        (new WhatsappAgentScheduler())->cancel((int) $chat->id);

        return $chat;
    }

    /** Corre el job del chat con el token vigente. */
    protected function correr_job(WhatsappChat $chat)
    {
        $token = (int) $chat->fresh()->ai_schedule_token;

        (new GenerateWhatsappAiReplyJob((int) $chat->id, $token))->handle(app(WhatsappAgentScheduler::class));
    }

    /** Cuántas llamadas hubo a un proveedor de IA (DeepSeek, Anthropic u OpenAI). */
    protected function llamadas_al_modelo()
    {
        $llamadas = 0;

        foreach (Http::recorded() as $par) {
            $url = $par[0]->url();

            if (strpos($url, 'api.deepseek.com') !== false
                || strpos($url, 'api.anthropic.com') !== false
                || strpos($url, 'api.openai.com') !== false) {
                $llamadas++;
            }
        }

        return $llamadas;
    }

    /** Los salientes del chat. */
    protected function salientes(WhatsappChat $chat)
    {
        return WhatsappChatMessage::where('whatsapp_chat_id', $chat->id)->where('direction', 'out')->orderBy('id')->get();
    }

    /** Los borradores que esperan aprobación en el chat. */
    protected function borradores(WhatsappChat $chat)
    {
        return WhatsappChatMessage::where('whatsapp_chat_id', $chat->id)
            ->where('direction', 'out')
            ->where('ai_status', 'a_confirmar')
            ->orderBy('id')
            ->get();
    }

    /** Las filas de aviso de saldo agotado del dueño. */
    protected function avisos_de_saldo()
    {
        return AiAvisoDelAsistente::where('owner_id', $this->comercio->id)
            ->where('tipo', 'saldo_agotado_whatsapp')
            ->get();
    }

    /** Cambia el usuario autenticado (el guard cachea el primero que resolvió). */
    protected function actuar_como($usuario)
    {
        Auth::forgetGuards();

        $this->actingAs($usuario, 'web');
    }

    // ------------------------------------------------------------------------------------------
    // CA1 — el agente no contesta con el saldo agotado
    // ------------------------------------------------------------------------------------------

    /**
     * 🔴 CA1 — Saldo agotado: el job no llama al modelo, no deja salientes, el entrante queda intacto, el chat queda como consulta
     * con la nota de saldo, la viñeta de progreso apagada y ningún consumo `whatsapp_respuesta` nuevo.
     *
     * @group whatsapp
     * @test
     */
    public function con_el_saldo_agotado_el_agente_no_llama_al_modelo_y_deja_el_chat_como_consulta()
    {
        $this->agotar_el_saldo();

        $chat = $this->chat_que_escribe();

        $this->correr_job($chat);

        $this->assertSame(0, $this->llamadas_al_modelo(), 'Con el saldo agotado no se llama al modelo.');
        $this->assertCount(0, $this->salientes($chat), 'Ni borrador ni respuesta: nada saliente.');

        $entrantes = WhatsappChatMessage::where('whatsapp_chat_id', $chat->id)->where('direction', 'in')->get();

        $this->assertCount(1, $entrantes, 'El entrante no se pierde.');
        $this->assertSame('hola, ¿tenés tornillos?', (string) $entrantes[0]->body);

        $fresco = $chat->fresh();

        $this->assertSame(WhatsappChat::FOLLOW_UP_CONSULTA, (string) $fresco->follow_up, 'El chat queda como consulta.');
        $this->assertSame(self::NOTA, (string) $fresco->follow_up_note);
        $this->assertNotNull($fresco->follow_up_at);
        $this->assertEmpty($fresco->ai_progress, 'La viñeta de «generando» tiene que quedar apagada.');

        $this->assertSame(
            0,
            AiTokenUsage::where('user_id', $this->comercio->id)->where('proceso', 'whatsapp_respuesta')->count(),
            'No se consumió ni un token del agente.'
        );
    }

    // ------------------------------------------------------------------------------------------
    // CA2 — con saldo o sin tope, el agente responde como siempre (invariante)
    // ------------------------------------------------------------------------------------------

    /**
     * CA2 (invariante, verde hoy y después) — (a) con saldo, (b) sin tope y (c) con un tope que no rige (sin precios): el job llama al
     * modelo y deja un borrador `a_confirmar`, sin marcar el chat.
     *
     * @group whatsapp
     * @test
     */
    public function con_saldo_sin_tope_o_sin_precios_el_agente_responde_como_siempre()
    {
        // (a) Con saldo: US$ 5 de 10.
        $this->dejar_saldo();

        $chat_a = $this->chat_que_escribe('5493416008511');
        $this->correr_job($chat_a);

        $this->assertGreaterThanOrEqual(1, $this->llamadas_al_modelo(), '(a) con saldo el agente llama al modelo.');
        $this->assertCount(1, $this->borradores($chat_a), '(a) con saldo queda un borrador.');
        $this->assertNull($chat_a->fresh()->follow_up, '(a) con saldo el chat no se marca.');

        // (b) Sin tope de gasto: aunque haya 400.000 tokens de salida, nunca corta.
        $this->con_tope(null);
        $this->agotar_el_saldo();

        $chat_b = $this->chat_que_escribe('5493416008512');
        $this->correr_job($chat_b);

        $this->assertCount(1, $this->borradores($chat_b), '(b) sin tope queda un borrador.');
        $this->assertNull($chat_b->fresh()->follow_up, '(b) sin tope el chat no se marca.');

        // (c) Tope 10 pero sin tabla de precios: el tope no rige.
        $this->con_tope(10, false);

        $chat_c = $this->chat_que_escribe('5493416008513');
        $this->correr_job($chat_c);

        $this->assertCount(1, $this->borradores($chat_c), '(c) con un tope que no rige queda un borrador.');
        $this->assertNull($chat_c->fresh()->follow_up, '(c) con un tope que no rige el chat no se marca.');
    }

    // ------------------------------------------------------------------------------------------
    // CA3 — un pedido no se degrada
    // ------------------------------------------------------------------------------------------

    /**
     * 🔴 CA3 — Un chat ya marcado como `pedido` con su nota, con el saldo agotado: sigue `pedido` con la misma nota y el mismo
     * `follow_up_at`, y no se llama al modelo.
     *
     * @group whatsapp
     * @test
     */
    public function un_chat_con_pedido_pendiente_no_baja_a_consulta()
    {
        $this->agotar_el_saldo();

        $chat = $this->chat_que_escribe();

        $chat->mark_follow_up(WhatsappChat::FOLLOW_UP_PEDIDO, '2 cajas de tornillos');
        $chat->save();

        $antes = $chat->fresh();

        $this->assertSame(WhatsappChat::FOLLOW_UP_PEDIDO, (string) $antes->follow_up, 'Escenario: el chat arranca como pedido.');

        $this->correr_job($chat);

        $despues = $chat->fresh();

        $this->assertSame(0, $this->llamadas_al_modelo(), 'Con el saldo agotado no se llama al modelo.');
        $this->assertSame(WhatsappChat::FOLLOW_UP_PEDIDO, (string) $despues->follow_up, 'Un pedido no se degrada a consulta.');
        $this->assertSame('2 cajas de tornillos', (string) $despues->follow_up_note);
        $this->assertEquals($antes->follow_up_at, $despues->follow_up_at);
    }

    // ------------------------------------------------------------------------------------------
    // CA4 — «Sugerir respuesta» corta con un mensaje claro y no pisa el trabajo humano
    // ------------------------------------------------------------------------------------------

    /**
     * 🔴 CA4 — Saldo agotado, autenticado como EMPLEADO del dueño, con un borrador previo: `suggest` da 422 con el mensaje exacto y
     * `code = saldo_agotado`, sin llamar al modelo, el borrador previo sigue (mismo id y texto) y no nace otro saliente.
     *
     * @group whatsapp
     * @test
     */
    public function sugerir_con_el_saldo_agotado_da_422_claro_y_no_toca_el_borrador()
    {
        $this->agotar_el_saldo();

        $chat = $this->chat_que_escribe();
        $previo = WhatsappChatHelper::store_pending_ai_message($chat, 'Borrador previo del agente.');

        $this->actuar_como($this->empleado);

        $respuesta = $this->postJson('api/whatsapp-chats/' . $chat->id . '/suggest');

        $respuesta->assertStatus(422);
        $this->assertSame(self::MENSAJE_SUGERENCIA, $respuesta->json('message'));
        $this->assertSame('saldo_agotado', $respuesta->json('code'));
        $this->assertSame(0, $this->llamadas_al_modelo(), 'Sugerir no llama al modelo con el saldo agotado.');

        $salientes = $this->salientes($chat);

        $this->assertCount(1, $salientes, 'No nació otro saliente.');
        $this->assertSame((int) $previo->id, (int) $salientes[0]->id, 'El borrador previo sigue siendo el mismo.');
        $this->assertSame('Borrador previo del agente.', (string) $salientes[0]->body);
    }

    /**
     * 🔴 CA4 (flujo humano) — con el saldo agotado, escribir a mano sigue andando: 2xx y el saliente queda.
     *
     * @group whatsapp
     * @test
     */
    public function escribir_a_mano_con_el_saldo_agotado_sigue_andando()
    {
        $this->agotar_el_saldo();

        $chat = $this->chat_que_escribe();

        $this->actuar_como($this->empleado);

        $respuesta = $this->postJson('api/whatsapp-chats/' . $chat->id . '/messages', ['body' => 'Hola, ya te contesto yo.']);

        $this->assertContains($respuesta->getStatusCode(), [200, 201], 'Escribir a mano no depende del saldo de IA.');

        $salientes = $this->salientes($chat);

        $this->assertCount(1, $salientes);
        $this->assertSame('Hola, ya te contesto yo.', (string) $salientes[0]->body);
    }

    // ------------------------------------------------------------------------------------------
    // CA5 — «Resumen» corta con un mensaje claro
    // ------------------------------------------------------------------------------------------

    /**
     * 🔴 CA5 — Saldo agotado: `summary` da 422 con el mensaje exacto y `code = saldo_agotado`, sin llamar al modelo.
     *
     * @group whatsapp
     * @test
     */
    public function resumen_con_el_saldo_agotado_da_422_claro()
    {
        $this->agotar_el_saldo();

        $chat = $this->chat_que_escribe();

        $this->actuar_como($this->empleado);

        $respuesta = $this->postJson('api/whatsapp-chats/' . $chat->id . '/summary');

        $respuesta->assertStatus(422);
        $this->assertSame(self::MENSAJE_RESUMEN, $respuesta->json('message'));
        $this->assertSame('saldo_agotado', $respuesta->json('code'));
        $this->assertSame(0, $this->llamadas_al_modelo(), 'El resumen no llama al modelo con el saldo agotado.');
    }

    // ------------------------------------------------------------------------------------------
    // CA6 — exentos (invariantes)
    // ------------------------------------------------------------------------------------------

    /**
     * CA6a (invariante) — en modo demostración (`envio_simulado` + app.env=testing) el job llama al modelo, deja borrador y NO marca
     * la nota de saldo; `suggest` da 200.
     *
     * @group whatsapp
     * @test
     */
    public function en_modo_demostracion_el_agente_y_la_sugerencia_siguen()
    {
        $this->config->envio_simulado = true;
        $this->config->save();

        $this->assertTrue($this->config->fresh()->esta_en_modo_demostracion(), 'Escenario: la instancia está en modo demostración.');

        $this->agotar_el_saldo();

        $chat = $this->chat_que_escribe();

        $this->correr_job($chat);

        $this->assertGreaterThanOrEqual(1, $this->llamadas_al_modelo(), 'En la demo el agente llama al modelo.');
        $this->assertCount(1, $this->borradores($chat), 'En la demo queda el borrador.');
        $this->assertNotSame(self::NOTA, (string) $chat->fresh()->follow_up_note, 'En la demo no se marca la nota de saldo.');

        $otro = $this->chat_que_escribe('5493416008562');

        $this->actuar_como($this->empleado);

        $this->postJson('api/whatsapp-chats/' . $otro->id . '/suggest')->assertStatus(200);
    }

    /**
     * CA6b (invariante) — un chat de prueba (`phone` que empieza con `test-`) sigue respondiendo con el saldo agotado.
     *
     * @group whatsapp
     * @test
     */
    public function el_chat_de_prueba_sigue_respondiendo()
    {
        $this->agotar_el_saldo();

        $chat = $this->chat_que_escribe('test-85-prueba');

        $this->assertTrue((bool) $chat->fresh()->is_test, 'Escenario: es un chat de prueba.');

        $this->correr_job($chat);

        $this->assertGreaterThanOrEqual(1, $this->llamadas_al_modelo(), 'El chat de prueba llama al modelo.');
        $this->assertCount(1, $this->borradores($chat), 'El chat de prueba deja su borrador.');
        $this->assertNotSame(self::NOTA, (string) $chat->fresh()->follow_up_note);
    }

    /**
     * CA6c (invariante) — la simulación de la prueba gratuita (`simular_respuesta`) sigue contestando con el saldo agotado.
     *
     * @group whatsapp
     * @test
     */
    public function la_simulacion_de_la_prueba_sigue_respondiendo()
    {
        $this->agotar_el_saldo();

        $respuesta = (new WhatsappBotAiService())->simular_respuesta((int) $this->comercio->id, '¿tenés tornillos?');

        $this->assertNotSame('', trim((string) $respuesta['body']), 'La simulación no se corta por el saldo.');
    }

    // ------------------------------------------------------------------------------------------
    // CA7 — sin estado de «cortado»: el agente vuelve solo
    // ------------------------------------------------------------------------------------------

    /**
     * 🔴 CA7 — Saldo agotado: el job corta. Se sube el tope a 20 y entra otro mensaje (token nuevo): el job llama al modelo y deja
     * borrador. No hay un estado «cortado» persistido.
     *
     * @group whatsapp
     * @test
     */
    public function al_reponerse_el_saldo_el_agente_vuelve_solo()
    {
        $this->agotar_el_saldo();

        $chat = $this->chat_que_escribe();

        $this->correr_job($chat);

        $this->assertSame(0, $this->llamadas_al_modelo(), 'Primero: corta.');
        $this->assertCount(0, $this->borradores($chat));
        $this->assertSame(WhatsappChat::FOLLOW_UP_CONSULTA, (string) $chat->fresh()->follow_up, 'Primero: queda como consulta.');

        // Se amplía el plan: el tope sube a 20 y entra otro mensaje del cliente (el scheduler da un token nuevo).
        $this->con_tope(20);

        WhatsappChatMessage::create(['whatsapp_chat_id' => $chat->id, 'direction' => 'in', 'source' => 'cliente', 'body' => '¿Me contestás?']);

        $chat->fresh()->forceFill(['ai_schedule_token' => (int) $chat->fresh()->ai_schedule_token + 1])->save();

        $this->correr_job($chat);

        $this->assertGreaterThanOrEqual(1, $this->llamadas_al_modelo(), 'Con saldo otra vez el agente vuelve a llamar al modelo.');
        $this->assertCount(1, $this->borradores($chat), 'Y deja su borrador.');
    }

    // ------------------------------------------------------------------------------------------
    // CA8 — si falla la consulta del saldo, el agente sigue (invariante)
    // ------------------------------------------------------------------------------------------

    /**
     * CA8 (invariante, verde hoy y después) — con el saldo agotado pero la consulta del gasto fallando de verdad (se esconde la
     * columna `ai_token_usages.cache_read_input_tokens`), el agente sigue: llama al modelo, deja borrador y no deja la nota de saldo.
     *
     * @group whatsapp
     * @test
     */
    public function si_falla_la_consulta_del_saldo_el_agente_sigue()
    {
        $this->sin_la_columna('ai_token_usages', 'cache_read_input_tokens', function () {
            // `sin_la_columna()` revierte la transacción: el comercio y todo lo demás se arman acá adentro.
            $this->comercio = User::create([
                'name'                            => 'Comercio saldo agotado 8',
                'company_name'                    => 'Ferretería saldo 8',
                'email'                           => 'whatsapp-85-ca8-' . uniqid() . '@test.local',
                'password'                        => Hash::make('secret'),
                'plan_ia_tope_gasto_usd_mensual'  => 10,
                'plan_ia_precios'                 => json_encode(self::PRECIOS),
            ]);

            $this->config = WhatsappBotConfig::create([
                'user_id'                  => $this->comercio->id,
                'kapso_api_key'            => 'kapso-85b',
                'phone_number_id'          => '5491100000086',
                'webhook_secret'           => 'secreto-85b',
                'is_active'                => true,
                'ai_enabled_default'       => true,
                'ai_confirm_delay_seconds' => 120,
                'derivar_cotizacion_envio' => false,
            ]);

            $this->otorgar_agentes_ia($this->comercio);

            // El saldo ESTÁ agotado, pero la consulta que lo mide no puede correr sin la columna.
            \Illuminate\Support\Facades\DB::table('ai_token_usages')->insert([
                'user_id'                     => $this->comercio->id,
                'auth_user_id'                => $this->comercio->id,
                'proceso'                     => 'chat_mensaje',
                'proveedor'                   => 'anthropic',
                'modelo'                      => 'claude-opus-5',
                'input_tokens'                => 0,
                'output_tokens'               => 400000,
                'cache_creation_input_tokens' => 0,
                'created_at'                  => Carbon::now(),
                'updated_at'                  => Carbon::now(),
            ]);

            $chat = $this->chat_que_escribe('5493416008581');

            $this->correr_job($chat);

            $this->assertGreaterThanOrEqual(1, $this->llamadas_al_modelo(), 'Si no se puede medir el saldo, el agente sigue.');
            $this->assertCount(1, $this->borradores($chat), 'Y deja su borrador.');
            $this->assertNotSame(self::NOTA, (string) $chat->fresh()->follow_up_note, 'No queda la nota de saldo.');
            $this->assertCount(0, $this->avisos_de_saldo(), 'Tampoco se registra el aviso al dueño.');
        });
    }

    // ------------------------------------------------------------------------------------------
    // CA9 — el aviso al dueño se registra una vez por mes
    // ------------------------------------------------------------------------------------------

    /**
     * 🔴 CA9 — Un dueño con saldo disponible no registra ningún aviso. Con el saldo agotado, dos chats cortados (dos jobs) dejan
     * exactamente UNA fila `ai_avisos_del_asistente` (`tipo = saldo_agotado_whatsapp`, `uuid = 2026-12`) sin sellar.
     *
     * @group whatsapp
     * @test
     */
    public function el_aviso_al_dueno_se_registra_una_vez_por_mes()
    {
        $this->dejar_saldo();

        $con_saldo = $this->chat_que_escribe('5493416008591');
        $this->correr_job($con_saldo);

        $this->assertCount(0, $this->avisos_de_saldo(), 'Con saldo disponible no se registra ningún aviso.');

        $this->agotar_el_saldo();

        $primero = $this->chat_que_escribe('5493416008592');
        $segundo = $this->chat_que_escribe('5493416008593');

        $this->correr_job($primero);
        $this->correr_job($segundo);

        $this->assertSame(WhatsappChat::FOLLOW_UP_CONSULTA, (string) $primero->fresh()->follow_up, 'Escenario: los dos chats se cortaron.');
        $this->assertSame(WhatsappChat::FOLLOW_UP_CONSULTA, (string) $segundo->fresh()->follow_up, 'Escenario: los dos chats se cortaron.');

        $avisos = $this->avisos_de_saldo();

        $this->assertCount(1, $avisos, 'Una sola fila por dueño y mes, aunque se hayan cortado dos chats.');
        $this->assertSame('2026-12', (string) $avisos[0]->uuid);
        $this->assertNull($avisos[0]->avisado_por_whatsapp_at, 'Nace sin sellar: lo sella el admin al mandarlo.');
    }
}
