<?php

namespace Tests\Feature\Whatsapp;

use App\Events\WhatsappChatUpdated;
use App\Http\Controllers\Helpers\WhatsappChatHelper;
use App\Jobs\GenerateWhatsappAiReplyJob;
use App\Models\User;
use App\Models\WhatsappBotConfig;
use App\Models\WhatsappChat;
use App\Models\WhatsappChatMessage;
use App\Services\WhatsappAgentScheduler;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Tests\Feature\AgentesIa\OtorgaAgentesIa;
use Tests\TestCase;

/**
 * Misión whatsapp-progreso-modo-inicial — CA6 a CA10: el progreso del agente que ve el operador en la conversación.
 *
 * Cuando un cliente escribe, la conversación muestra una viñeta saliente «Esperando N s antes de responder»; cuando el
 * job arranca, «Armando la respuesta…». El estado vive en tres columnas de `whatsapp_chats` (`ai_progress_state`,
 * `ai_progress_at`, `ai_progress_token`) y viaja en el modelo (`ai_progress`, `ai_progress_remaining`) y en el evento
 * `WhatsappChatUpdated` (`chat.ai_progress`, `chat.ai_progress_remaining`, `chat.ai_schedule_token`). Lo que protege
 * este archivo:
 *
 * 🔴 LA VIÑETA SE LIMPIA SIEMPRE, y en el mismo evento que trae el borrador: no hay parpadeo entre «Armando…» y el
 *    mensaje. Termina el turno por donde termine (respuesta vacía, excepción, token que cambió, guard temprano,
 *    cancelación a Manual, envío manual, eco del celular).
 * 🔴 EL TOKEN MANDA. Todo se escribe y se limpia contra `ai_schedule_token`: el final de un turno VIEJO no puede borrar
 *    la espera o la generación de uno NUEVO, ni un job de un turno cancelado puede revivir la viñeta. El campo efectivo
 *    (`ai_progress`) además exige que el token del estado coincida con el token vigente del chat.
 * 🔴 `esperando` SE PUBLICA TAMBIÉN CON DEMORA CERO (con `remaining = 0`), antes de que arranque el job: la viñeta no
 *    tiene que depender de que haya una demora configurada.
 * 🔴 ABRIR EL CHAT A MITAD DE TURNO funciona: el estado persiste y show/index lo devuelven con los segundos que faltan
 *    calculados en el servidor; un estado huérfano (worker muerto) vence solo (120 s esperando, 180 s generando).
 * 🔴 AISLAMIENTO: sólo el negocio del chat (y sus empleados) ve el estado, y el evento sale sólo por `whatsapp.<owner>`.
 *
 * 🔴 Cada test arranca verificando que las columnas nuevas existan (`exigir_columna`): sin la migración el fixture no se
 * puede armar y lo que tiene que fallar es la FEATURE ausente, no un `Unknown column` de un setup roto.
 *
 * 🔴 `Queue::fake()` desde el `setUp`: con `QUEUE_CONNECTION=sync` la demora se ignora y el job correría inline; acá el
 * job se corre A MANO (`correr_job`) con el token que se quiera probar. Todo `Http::fake([...])` lleva stub `'*'` al
 * final: en Laravel 8 una request sin stub sale a la red de verdad. El reloj queda fijo (`Carbon::setTestNow`).
 *
 * Compatible con PHP 7.4.
 */
class Progreso_del_agente_en_el_chat_Test extends TestCase
{
    use DatabaseTransactions;
    use OtorgaAgentesIa;

    /** Teléfono del cliente final del chat principal. */
    const PHONE = '5493415200001';

    /** Teléfono de un segundo chat del mismo negocio. */
    const PHONE_2 = '5493415200002';

    /** Secreto con el que se firman los webhooks. */
    const SECRET = 'secreto-webhook-progreso';

    /** `phone_number_id` de la config, el que viaja en los ecos. */
    const PNID = '5491100000052';

    /** Instante fijo de arranque de cada test. */
    const AHORA = '2026-12-01 10:00:00';

    /** @var User */
    protected $comercio;

    /** @var User */
    protected $empleado;

    /** @var WhatsappBotConfig */
    protected $config;

    /** @var array Cada `WhatsappChatUpdated` emitido, con su payload congelado al momento de emitirse. */
    protected $eventos = [];

    /** @var string|null Estado de `ai_progress_state` en la base cuando el modelo recibió el pedido. */
    protected $estado_al_llamar_al_modelo = null;

    /** @var array Eventos registrados hasta el instante en que el modelo recibió el pedido. */
    protected $eventos_al_llamar_al_modelo = [];

    /** @var int Pedidos que recibió el fake de Anthropic. */
    protected $llamadas_al_modelo = 0;

    protected function setUp(): void
    {
        parent::setUp();

        // 🔴 Nunca las claves reales del .env.testing: cada test setea su fake si la necesita.
        config(['services.deepseek.api_key' => null]);
        config(['services.openai.api_key' => null]);
        // WhatsappChatUpdated es ShouldBroadcastNow: sin esto los tests pegan en Pusher de verdad.
        config(['broadcasting.default' => 'null']);

        Carbon::setTestNow(Carbon::parse(self::AHORA));
        Queue::fake();

        $this->comercio = User::create([
            'name'         => 'Comercio progreso del agente',
            'company_name' => 'Ferretería progreso',
            'email'        => 'whatsapp-progreso-' . uniqid() . '@test.local',
            'password'     => Hash::make('secret'),
        ]);
        $this->otorgar_agentes_ia($this->comercio);

        $this->empleado = User::create([
            'name'     => 'Empleado progreso del agente',
            'email'    => 'whatsapp-progreso-empleado-' . uniqid() . '@test.local',
            'password' => Hash::make('secret'),
            'owner_id' => $this->comercio->id,
        ]);

        $this->config = WhatsappBotConfig::create([
            'user_id'                  => $this->comercio->id,
            'kapso_api_key'            => 'kapso-progreso',
            'phone_number_id'          => self::PNID,
            'webhook_secret'           => self::SECRET,
            'is_active'                => true,
            'ai_enabled_default'       => true,
            'ai_reply_delay_seconds'   => 30,
            'ai_confirm_delay_seconds' => 0,
        ]);

        // Cada evento se congela al emitirse: el payload se arma ACÁ, no después, así se ve exactamente lo que habría
        // viajado por el canal en ese instante (el modelo que lleva el evento puede mutar más adelante).
        $this->eventos = [];
        Event::listen(WhatsappChatUpdated::class, function ($evento) {
            $this->eventos[] = [
                'canal'   => $evento->broadcastOn()->name,
                'payload' => json_decode(json_encode($evento->broadcastWith()), true),
            ];
        });
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    // ------------------------------------------------------------------------------------------------ helpers

    /**
     * Falla con un mensaje claro si la columna nueva no existe. Va PRIMERO en cada test: así el rojo es «falta la
     * feature» y no un error de SQL del fixture.
     *
     * @return void
     */
    protected function exigir_columnas_de_progreso()
    {
        foreach (['ai_progress_state', 'ai_progress_at', 'ai_progress_token'] as $columna) {
            $this->assertTrue(
                Schema::hasColumn('whatsapp_chats', $columna),
                'Falta la migración: la columna whatsapp_chats.' . $columna . ' todavía no existe.'
            );
        }
    }

    /**
     * Chat del negocio en el modo pedido, con la ventana de 24 h abierta.
     *
     * @param  string|null  $modo  'semi_automatic' | 'manual' | 'automatic' | null (legacy, `ai_enabled = 1`).
     * @param  string  $telefono
     * @return WhatsappChat
     */
    protected function crear_chat($modo = 'semi_automatic', $telefono = self::PHONE)
    {
        return WhatsappChat::create([
            'user_id'            => $this->comercio->id,
            'phone'              => $telefono,
            'ai_enabled'         => is_null($modo) || $modo === 'automatic',
            'configured_ai_mode' => $modo,
            'unread_count'       => 0,
            'last_message_at'    => now()->subMinutes(5),
            'last_inbound_at'    => now()->subMinutes(5),
        ]);
    }

    /**
     * Persiste un entrante y dispara el scheduler del agente, exactamente lo que hace `process_inbound()`.
     *
     * @param  string  $telefono
     * @param  string  $cuerpo
     * @return WhatsappChat
     */
    protected function entrante($telefono = self::PHONE, $cuerpo = 'hola, ¿tenés tornillos?')
    {
        $payload = ['message' => ['from' => $telefono, 'type' => 'text', 'text' => ['body' => $cuerpo]]];
        $config = WhatsappBotConfig::find($this->config->id);

        $chat = WhatsappChatHelper::store_inbound_message($this->comercio->id, $telefono, $cuerpo, $payload, $config);
        (new WhatsappAgentScheduler())->schedule_after_inbound($chat, $config);

        return $chat->fresh();
    }

    /**
     * Corre el job con el token indicado, como lo haría el worker al despertarse.
     *
     * @param  WhatsappChat  $chat
     * @param  int  $token
     * @return void
     */
    protected function correr_job(WhatsappChat $chat, $token)
    {
        (new GenerateWhatsappAiReplyJob((int) $chat->id, (int) $token))->handle(app(WhatsappAgentScheduler::class));
    }

    /**
     * Lo que hay guardado del progreso y del token, leído de la base y no del modelo en memoria.
     *
     * @param  int  $chat_id
     * @return object
     */
    protected function fila($chat_id)
    {
        return DB::table('whatsapp_chats')->where('id', $chat_id)->first();
    }

    /**
     * Deja un estado de progreso puntual directo en la base (para los casos de vencimiento y de token cruzado).
     *
     * @param  int  $chat_id
     * @param  string|null  $estado
     * @param  Carbon|null  $at
     * @param  int|null  $token
     * @return void
     */
    protected function fijar_progreso($chat_id, $estado, $at, $token)
    {
        DB::table('whatsapp_chats')->where('id', $chat_id)->update([
            'ai_progress_state' => $estado,
            'ai_progress_at'    => $at,
            'ai_progress_token' => $token,
        ]);
    }

    /**
     * El instante guardado en `ai_progress_at`, normalizado a `Y-m-d H:i:s` (o null).
     *
     * @param  object  $fila
     * @return string|null
     */
    protected function hora_de_progreso($fila)
    {
        return is_null($fila->ai_progress_at) ? null : Carbon::parse($fila->ai_progress_at)->format('Y-m-d H:i:s');
    }

    /**
     * Los eventos emitidos que traen exactamente ese `chat.ai_progress` (null incluido, pero con la clave presente).
     *
     * @param  string|null  $valor
     * @return array
     */
    protected function eventos_con_progreso($valor)
    {
        return array_values(array_filter($this->eventos, function ($evento) use ($valor) {
            return array_key_exists('ai_progress', $evento['payload']['chat'])
                && $evento['payload']['chat']['ai_progress'] === $valor;
        }));
    }

    /**
     * Posición (en el orden de emisión) del primer evento que cumple el criterio, o null.
     *
     * @param  callable  $criterio
     * @return int|null
     */
    protected function posicion_del_evento($criterio)
    {
        foreach ($this->eventos as $posicion => $evento) {
            if ($criterio($evento)) {
                return $posicion;
            }
        }

        return null;
    }

    /**
     * Stubs de red. El de Anthropic cuenta los pedidos y congela lo que había en la base y en los eventos en el momento
     * exacto en que el modelo recibe el pedido; su comportamiento se puede reemplazar con un callback.
     *
     * @param  callable|null  $en_el_pedido  Se ejecuta DENTRO del pedido a Anthropic (para provocar carreras).
     * @param  int  $status  Código HTTP con el que responde Anthropic.
     * @param  string  $texto  Texto de la respuesta del agente.
     * @return void
     */
    protected function fakes_de_red($en_el_pedido = null, $status = 200, $texto = 'Sí, tenemos tornillos de todas las medidas.')
    {
        config(['services.deepseek.api_key' => 'clave-de-prueba']);
        $this->llamadas_al_modelo = 0;

        Http::fake([
            'api.openai.com/*'    => Http::response(['data' => [['embedding' => [1.0, 0.0, 0.0]]]], 200),
            'api.deepseek.com/*' => function ($request) use ($en_el_pedido, $status, $texto) {
                $this->llamadas_al_modelo++;

                $chat = DB::table('whatsapp_chats')->where('user_id', $this->comercio->id)->orderBy('id')->first();
                $this->estado_al_llamar_al_modelo = ($chat && property_exists($chat, 'ai_progress_state')) ? $chat->ai_progress_state : null;
                $this->eventos_al_llamar_al_modelo = $this->eventos;

                if (! is_null($en_el_pedido)) {
                    $en_el_pedido();
                }

                if ($status !== 200) {
                    return Http::response(['error' => 'boom'], $status);
                }

                return Http::response([
                    'model'   => 'claude-de-prueba',
                    'content' => [['type' => 'text', 'text' => $texto]],
                    'usage'   => ['input_tokens' => 100, 'output_tokens' => 20],
                ], 200);
            },
            'api.kapso.ai/*'      => Http::response(['messages' => [['id' => 'wamid.DEPRUEBA']]], 200),
            '*'                   => Http::response([], 200),
        ]);
    }

    /**
     * Postea al webhook el ECO de un mensaje que el dueño escribió desde su celular (coexistencia).
     *
     * @param  string  $telefono
     * @return \Illuminate\Testing\TestResponse
     */
    protected function postear_eco($telefono = self::PHONE)
    {
        $payload = [
            'message' => [
                'id'        => 'wamid.ECOPROGRESO',
                'to'        => $telefono,
                'timestamp' => (string) time(),
                'type'      => 'text',
                'text'      => ['body' => 'Ya te lo preparo'],
                'kapso'     => ['direction' => 'outbound', 'origin' => 'business_app'],
            ],
            'conversation'    => ['phone_number' => '+' . $telefono],
            'phone_number_id' => self::PNID,
        ];

        return $this->postJson('api/whatsapp-bot/webhook', $payload, [
            'X-Webhook-Event'   => 'whatsapp.message.sent',
            'X-Kapso-Signature' => hash_hmac('sha256', json_encode($payload), self::SECRET),
            'X-Idempotency-Key' => 'idem-' . uniqid(),
        ]);
    }

    /**
     * Cantidad de salientes del chat.
     *
     * @param  WhatsappChat  $chat
     * @return int
     */
    protected function cantidad_de_salientes(WhatsappChat $chat)
    {
        return WhatsappChatMessage::where('whatsapp_chat_id', $chat->id)->where('direction', 'out')->count();
    }

    // ------------------------------------------------------------------------------------------------ CA6

    /**
     * CA6: un entrante a un chat que no está en Manual deja la espera persistida (hora prevista = ahora + demora, token
     * = el token vigente) y emite UN evento con `chat.ai_progress = 'esperando'`, `ai_progress_remaining = 30` y el
     * token del turno.
     *
     * @group whatsapp
     * @test
     */
    public function entrante_marca_esperando_y_emite_los_segundos()
    {
        $this->exigir_columnas_de_progreso();
        $chat = $this->crear_chat('semi_automatic');

        $this->entrante();

        $fila = $this->fila($chat->id);
        $this->assertSame('esperando', $fila->ai_progress_state);
        $this->assertSame('2026-12-01 10:00:30', $this->hora_de_progreso($fila));
        $this->assertEquals((int) $fila->ai_schedule_token, (int) $fila->ai_progress_token, 'El estado lleva el token del turno que lo puso.');
        $this->assertGreaterThan(0, (int) $fila->ai_schedule_token);

        $esperando = $this->eventos_con_progreso('esperando');
        $this->assertNotEmpty($esperando, 'Tiene que haberse emitido un WhatsappChatUpdated con la espera.');
        $evento = end($esperando);
        $this->assertSame($chat->id, $evento['payload']['chat_id']);
        $this->assertSame(30, $evento['payload']['chat']['ai_progress_remaining']);
        $this->assertSame((int) $fila->ai_schedule_token, $evento['payload']['chat']['ai_schedule_token']);
    }

    /**
     * CA6: cada entrante bumpea el token y vuelve a marcar: la cuenta se REINICIA. Segundo entrante a las 10:00:10 →
     * token + 1, hora prevista 10:00:40 y evento con `remaining = 30`.
     *
     * @group whatsapp
     * @test
     */
    public function otro_entrante_reinicia_la_espera()
    {
        $this->exigir_columnas_de_progreso();
        $chat = $this->crear_chat('semi_automatic');

        $this->entrante(self::PHONE, 'hola');
        $primero = $this->fila($chat->id);

        Carbon::setTestNow(Carbon::parse('2026-12-01 10:00:10'));
        $this->entrante(self::PHONE, 'tenés tornillos');
        $segundo = $this->fila($chat->id);

        $this->assertEquals((int) $primero->ai_schedule_token + 1, (int) $segundo->ai_schedule_token);
        $this->assertSame('esperando', $segundo->ai_progress_state);
        $this->assertSame('2026-12-01 10:00:40', $this->hora_de_progreso($segundo));
        $this->assertEquals((int) $segundo->ai_schedule_token, (int) $segundo->ai_progress_token);

        $esperando = $this->eventos_con_progreso('esperando');
        $ultimo = end($esperando);
        $this->assertSame(30, $ultimo['payload']['chat']['ai_progress_remaining'], 'La cuenta vuelve a arrancar desde la demora completa.');
        $this->assertSame((int) $segundo->ai_schedule_token, $ultimo['payload']['chat']['ai_schedule_token']);
    }

    /**
     * CA6: un chat en Manual no programa al agente, así que no hay espera: estado null y ningún evento con progreso.
     *
     * @group whatsapp
     * @test
     */
    public function chat_manual_no_marca_espera()
    {
        $this->exigir_columnas_de_progreso();
        $chat = $this->crear_chat('manual');

        $this->entrante();

        $fila = $this->fila($chat->id);
        $this->assertNull($fila->ai_progress_state);
        $this->assertNull($fila->ai_progress_at);
        $this->assertNull($fila->ai_progress_token);
        $this->assertEmpty($this->eventos_con_progreso('esperando'));
        $this->assertEmpty($this->eventos_con_progreso('generando'));
    }

    /**
     * Ajuste del Coordinador: con demora CERO `esperando` se publica igual, con `remaining = 0`, ANTES de que arranque
     * el job (acá no corre: el scheduler lo despacha en sync + afterResponse y no hay terminate). Escribe el estado y el
     * token juntos, igual que con demora positiva.
     *
     * @group whatsapp
     * @test
     */
    public function demora_cero_publica_la_espera_con_cero_segundos_antes_del_job()
    {
        $this->exigir_columnas_de_progreso();
        $this->config->ai_reply_delay_seconds = 0;
        $this->config->save();
        $chat = $this->crear_chat('semi_automatic');

        $this->entrante();

        $fila = $this->fila($chat->id);
        $this->assertSame('esperando', $fila->ai_progress_state, 'Con demora 0 también hay un instante de espera publicado.');
        $this->assertSame('2026-12-01 10:00:00', $this->hora_de_progreso($fila));
        $this->assertEquals((int) $fila->ai_schedule_token, (int) $fila->ai_progress_token);

        $esperando = $this->eventos_con_progreso('esperando');
        $this->assertNotEmpty($esperando);
        $evento = end($esperando);
        $this->assertSame(0, $evento['payload']['chat']['ai_progress_remaining']);
        $this->assertSame((int) $fila->ai_schedule_token, $evento['payload']['chat']['ai_schedule_token']);
    }

    /**
     * El evento SIEMPRE trae las tres claves nuevas (también cuando no hay progreso): es el contrato con la SPA y la
     * forma de que se entere de que se apagó. Sin tocar nada de lo que ya viajaba.
     *
     * @group whatsapp
     * @test
     */
    public function el_evento_siempre_trae_los_campos_nuevos_sin_quitar_los_viejos()
    {
        $chat = $this->crear_chat('semi_automatic');

        $payload = (new WhatsappChatUpdated((int) $this->comercio->id, $chat))->broadcastWith();

        foreach (['ai_progress', 'ai_progress_remaining', 'ai_schedule_token'] as $clave) {
            $this->assertArrayHasKey($clave, $payload['chat'], 'Falta chat.' . $clave . ' en el evento.');
        }
        $this->assertNull($payload['chat']['ai_progress']);
        $this->assertNull($payload['chat']['ai_progress_remaining']);

        foreach (['id', 'is_test', 'ai_enabled', 'ai_mode', 'unread_count', 'last_message_at', 'estado_pendiente', 'follow_up', 'follow_up_note', 'follow_up_at'] as $clave) {
            $this->assertArrayHasKey($clave, $payload['chat'], 'El contrato viejo no se rompe: sigue viajando chat.' . $clave . '.');
        }
    }

    // ------------------------------------------------------------------------------------------------ CA7

    /**
     * CA7: al correr el job con el token vigente, en el instante en que Anthropic recibe el pedido la fila ya dice
     * `generando` (con el inicio y el token del turno) y ya salió un evento con `chat.ai_progress = 'generando'` y sin
     * segundos restantes.
     *
     * @group whatsapp
     * @test
     */
    public function el_job_marca_generando_antes_de_llamar_al_modelo()
    {
        $this->exigir_columnas_de_progreso();
        $this->fakes_de_red();
        $chat = $this->crear_chat('semi_automatic');
        $this->entrante();
        $token = (int) $this->fila($chat->id)->ai_schedule_token;

        Carbon::setTestNow(Carbon::parse('2026-12-01 10:00:30'));
        $this->correr_job($chat, $token);

        $this->assertEquals(1, $this->llamadas_al_modelo, 'El job vigente sí llama al modelo.');
        $this->assertSame('generando', $this->estado_al_llamar_al_modelo, 'Cuando el modelo recibe el pedido, la base ya dice generando.');

        $generando_antes = array_values(array_filter($this->eventos_al_llamar_al_modelo, function ($evento) {
            return array_key_exists('ai_progress', $evento['payload']['chat']) && $evento['payload']['chat']['ai_progress'] === 'generando';
        }));
        $this->assertNotEmpty($generando_antes, 'El evento de «generando» tiene que salir ANTES de la llamada al modelo.');
        $this->assertNull($generando_antes[0]['payload']['chat']['ai_progress_remaining']);
        $this->assertSame($token, $generando_antes[0]['payload']['chat']['ai_schedule_token']);

        // Y sale antes que el evento del borrador.
        $pos_generando = $this->posicion_del_evento(function ($evento) {
            return array_key_exists('ai_progress', $evento['payload']['chat']) && $evento['payload']['chat']['ai_progress'] === 'generando';
        });
        $pos_borrador = $this->posicion_del_evento(function ($evento) {
            return ! empty($evento['payload']['message']) && ($evento['payload']['message']['ai_status'] ?? null) === 'a_confirmar';
        });
        $this->assertNotNull($pos_generando);
        $this->assertNotNull($pos_borrador);
        $this->assertLessThan($pos_borrador, $pos_generando);
    }

    /**
     * CA7: un job con token viejo no marca nada ni llama a Anthropic, y no pisa la espera del turno vigente.
     *
     * @group whatsapp
     * @test
     */
    public function job_con_token_viejo_no_marca_generando()
    {
        $this->exigir_columnas_de_progreso();
        $this->fakes_de_red();
        $chat = $this->crear_chat('semi_automatic');
        $this->entrante(self::PHONE, 'hola');
        $primero = (int) $this->fila($chat->id)->ai_schedule_token;
        $this->entrante(self::PHONE, 'tenés tornillos');
        $vigente = (int) $this->fila($chat->id)->ai_schedule_token;
        $this->assertGreaterThan($primero, $vigente);

        $this->correr_job($chat, $primero);

        $this->assertEquals(0, $this->llamadas_al_modelo, 'Un token viejo no gasta una llamada al modelo.');
        $this->assertEmpty($this->eventos_con_progreso('generando'));
        $fila = $this->fila($chat->id);
        $this->assertSame('esperando', $fila->ai_progress_state, 'La espera del turno vigente queda intacta.');
        $this->assertEquals($vigente, (int) $fila->ai_progress_token);
    }

    /**
     * Ajuste del Coordinador: un job de un turno que se canceló (pasaron el chat a Manual) NO puede revivir la viñeta
     * cuando el worker lo despierta: el token ya no es el vigente, no marca, no llama al modelo y todo sigue limpio.
     *
     * @group whatsapp
     * @test
     */
    public function un_job_de_un_turno_cancelado_no_revive_la_vineta()
    {
        $this->exigir_columnas_de_progreso();
        $this->fakes_de_red();
        $chat = $this->crear_chat('semi_automatic');
        $this->entrante();
        $token = (int) $this->fila($chat->id)->ai_schedule_token;

        $this->actingAs($this->comercio, 'web');
        $this->putJson('api/whatsapp-chats/' . $chat->id . '/ai-mode', ['ai_mode' => 'manual'])->assertStatus(200);
        $this->assertNull($this->fila($chat->id)->ai_progress_state, 'Precondición: pasar a Manual limpió la espera.');

        $this->correr_job($chat, $token);

        $this->assertEquals(0, $this->llamadas_al_modelo);
        $this->assertEmpty($this->eventos_con_progreso('generando'));
        $this->assertNull($this->fila($chat->id)->ai_progress_state, 'El job del turno cancelado no revive la viñeta.');
    }

    /**
     * Instalaciones en migración y jobs anteriores al despliegue: un job cuyo chat nunca recibió una espera marcada (la
     * columna recién agregada está en null) igual genera y deja el borrador, y termina sin estado.
     *
     * @group whatsapp
     * @test
     */
    public function un_job_sin_espera_previa_sigue_respondiendo()
    {
        $this->exigir_columnas_de_progreso();
        $this->fakes_de_red();
        $chat = $this->crear_chat('semi_automatic');
        $payload = ['message' => ['from' => self::PHONE, 'type' => 'text', 'text' => ['body' => 'hola']]];
        WhatsappChatHelper::store_inbound_message($this->comercio->id, self::PHONE, 'hola', $payload, $this->config);
        DB::table('whatsapp_chats')->where('id', $chat->id)->update(['ai_schedule_token' => 1]);

        $this->assertNull($this->fila($chat->id)->ai_progress_state, 'Precondición: viene de un job anterior, sin espera marcada.');

        $this->correr_job($chat, 1);

        $this->assertEquals(1, $this->llamadas_al_modelo);
        $this->assertEquals(1, $this->cantidad_de_salientes($chat), 'El borrador del agente se guardó.');
        $this->assertNull($this->fila($chat->id)->ai_progress_state);
    }

    // ------------------------------------------------------------------------------------------------ CA8

    /**
     * CA8 (a): la respuesta OK en Semiautomático. El evento que trae el mensaje `a_confirmar` lleva `chat.ai_progress =
     * null` (clave presente, sin parpadeo), la base queda en null y, como el borrador ya limpió, el job no emite un
     * evento extra: el del mensaje es el último.
     *
     * @group whatsapp
     * @test
     */
    public function el_borrador_publicado_limpia_en_el_mismo_evento()
    {
        $this->exigir_columnas_de_progreso();
        $this->fakes_de_red();
        $chat = $this->crear_chat('semi_automatic');
        $this->entrante();
        $token = (int) $this->fila($chat->id)->ai_schedule_token;

        Carbon::setTestNow(Carbon::parse('2026-12-01 10:00:30'));
        $this->correr_job($chat, $token);

        $posicion = $this->posicion_del_evento(function ($evento) {
            return ! empty($evento['payload']['message']) && ($evento['payload']['message']['ai_status'] ?? null) === 'a_confirmar';
        });
        $this->assertNotNull($posicion, 'Tiene que haberse emitido el evento con el borrador a confirmar.');

        $evento = $this->eventos[$posicion];
        $this->assertArrayHasKey('ai_progress', $evento['payload']['chat']);
        $this->assertNull($evento['payload']['chat']['ai_progress'], 'El mismo evento que trae el borrador trae la viñeta apagada.');
        $this->assertNull($evento['payload']['chat']['ai_progress_remaining']);

        $fila = $this->fila($chat->id);
        $this->assertNull($fila->ai_progress_state);
        $this->assertNull($fila->ai_progress_at);
        $this->assertNull($fila->ai_progress_token);
        $this->assertSame(count($this->eventos) - 1, $posicion, 'Si el borrador ya limpió, el cierre del job no emite otro evento.');
    }

    /**
     * CA8 (b): si Anthropic responde 500 (el service se traga el error y devuelve vacío) o lanza, no hay borrador: la
     * base queda en null y sale un evento con `ai_progress = null` para que la SPA apague la viñeta.
     *
     * @group whatsapp
     * @test
     */
    public function respuesta_vacia_limpia_y_avisa()
    {
        $this->exigir_columnas_de_progreso();
        /* Un modelo sin variante alternativa: con DeepSeek Flash un 500 manda UN segundo pedido de respaldo a Pro; este test mide un solo pedido. */
        config(['services.deepseek.model_agil' => 'deepseek-sin-alternativa']);
        $this->fakes_de_red(null, 500);
        $chat = $this->crear_chat('semi_automatic');
        $this->entrante();
        $token = (int) $this->fila($chat->id)->ai_schedule_token;

        Carbon::setTestNow(Carbon::parse('2026-12-01 10:00:30'));
        $this->correr_job($chat, $token);

        $this->assertEquals(1, $this->llamadas_al_modelo);
        $this->assertSame('generando', $this->estado_al_llamar_al_modelo);
        $this->assertEquals(0, $this->cantidad_de_salientes($chat), 'Sin respuesta no hay borrador.');
        $this->assertNull($this->fila($chat->id)->ai_progress_state, 'Una respuesta vacía no deja la viñeta colgada.');

        $pos_generando = $this->posicion_del_evento(function ($evento) {
            return array_key_exists('ai_progress', $evento['payload']['chat']) && $evento['payload']['chat']['ai_progress'] === 'generando';
        });
        // El evento del entrante precede a la programación. El apagado tiene que corresponder al turno vigente.
        $pos_apagado = $this->posicion_del_evento(function ($evento) use ($token) {
            $chat_del_evento = $evento['payload']['chat'];

            return $chat_del_evento['ai_schedule_token'] === $token
                && array_key_exists('ai_progress', $chat_del_evento)
                && is_null($chat_del_evento['ai_progress']);
        });
        $this->assertNotNull($pos_generando);
        $this->assertNotNull($pos_apagado, 'Tiene que salir un evento que apague la viñeta.');
        $this->assertGreaterThan($pos_generando, $pos_apagado);
    }

    /**
     * CA8 (c): una excepción cuando el turno ya estaba generando (acá, al guardar el borrador) cae en el `catch` del
     * job pero el cierre igual limpia el estado y avisa.
     *
     * @group whatsapp
     * @test
     */
    public function una_excepcion_al_guardar_el_borrador_limpia()
    {
        $this->exigir_columnas_de_progreso();
        $this->fakes_de_red();
        $chat = $this->crear_chat('semi_automatic');
        $this->entrante();
        $token = (int) $this->fila($chat->id)->ai_schedule_token;

        WhatsappChatMessage::creating(function () {
            throw new \RuntimeException('falla simulada al guardar el borrador');
        });

        Carbon::setTestNow(Carbon::parse('2026-12-01 10:00:30'));
        $this->correr_job($chat, $token);

        $this->assertEquals(1, $this->llamadas_al_modelo);
        $this->assertEquals(0, $this->cantidad_de_salientes($chat));
        $this->assertNull($this->fila($chat->id)->ai_progress_state, 'La excepción no deja la viñeta colgada.');

        // El entrante ya emitió un evento sin progreso (todavía no había espera): el que importa es el POSTERIOR al de
        // «generando».
        $pos_generando = $this->posicion_del_evento(function ($evento) {
            return array_key_exists('ai_progress', $evento['payload']['chat']) && $evento['payload']['chat']['ai_progress'] === 'generando';
        });
        $this->assertNotNull($pos_generando, 'Precondición: el job llegó a marcar generando.');
        $this->assertNull(
            $this->eventos[count($this->eventos) - 1]['payload']['chat']['ai_progress'],
            'El último evento apaga la viñeta: se avisa a la SPA aunque el job haya fallado.'
        );
        $this->assertGreaterThan($pos_generando, count($this->eventos) - 1);
    }

    /**
     * CA8 (d), el caso fino: el job del turno T está GENERANDO y, durante la llamada al modelo, el cliente escribe de
     * nuevo (turno T+1, `esperando`). Cuando el job de T vuelve y descarta su respuesta (el token cambió), su cierre NO
     * puede borrar la espera del turno nuevo: la fila conserva `esperando` / T+1 con su hora prevista.
     *
     * @group whatsapp
     * @test
     */
    public function job_viejo_no_borra_la_espera_del_turno_nuevo()
    {
        $this->exigir_columnas_de_progreso();
        $chat = $this->crear_chat('semi_automatic');
        $this->entrante(self::PHONE, 'hola');
        $viejo = (int) $this->fila($chat->id)->ai_schedule_token;

        $this->fakes_de_red(function () {
            // El cliente sigue escribiendo mientras el modelo responde.
            Carbon::setTestNow(Carbon::parse('2026-12-01 10:00:40'));
            $this->entrante(self::PHONE, 'y de 3 pulgadas');
        });

        Carbon::setTestNow(Carbon::parse('2026-12-01 10:00:30'));
        $this->correr_job($chat, $viejo);

        $fila = $this->fila($chat->id);
        $this->assertEquals($viejo + 1, (int) $fila->ai_schedule_token, 'Precondición: el segundo entrante abrió un turno nuevo.');
        $this->assertSame('esperando', $fila->ai_progress_state, 'El cierre del job viejo no borra la espera nueva.');
        $this->assertEquals($viejo + 1, (int) $fila->ai_progress_token);
        $this->assertSame('2026-12-01 10:01:10', $this->hora_de_progreso($fila));
        $this->assertEquals(0, $this->cantidad_de_salientes($chat), 'La respuesta del turno viejo se descartó.');
    }

    /**
     * CA8 (d) bis: un job viejo que termina por un guard temprano (su token ya no es el vigente) tampoco toca el estado
     * del turno vigente, aunque tenga una espera marcada.
     *
     * @group whatsapp
     * @test
     */
    public function el_fin_de_un_job_viejo_por_guard_no_borra_el_turno_vigente()
    {
        $this->exigir_columnas_de_progreso();
        $this->fakes_de_red();
        $chat = $this->crear_chat('semi_automatic');
        $this->entrante(self::PHONE, 'hola');
        $viejo = (int) $this->fila($chat->id)->ai_schedule_token;
        $this->entrante(self::PHONE, 'tenés tornillos');
        $vigente = (int) $this->fila($chat->id)->ai_schedule_token;

        $this->correr_job($chat, $viejo);

        $fila = $this->fila($chat->id);
        $this->assertSame('esperando', $fila->ai_progress_state);
        $this->assertEquals($vigente, (int) $fila->ai_progress_token);
    }

    /**
     * CA8 (e): un guard temprano del turno vigente (el bot se apagó durante la espera) cierra el turno: la base queda en
     * null y sale un evento sin progreso, sin haber llamado nunca al modelo.
     *
     * @group whatsapp
     * @test
     */
    public function guard_temprano_limpia()
    {
        $this->exigir_columnas_de_progreso();
        $this->fakes_de_red();
        $chat = $this->crear_chat('semi_automatic');
        $this->entrante();
        $token = (int) $this->fila($chat->id)->ai_schedule_token;
        $this->assertSame('esperando', $this->fila($chat->id)->ai_progress_state, 'Precondición: hay una espera marcada.');

        $this->config->is_active = false;
        $this->config->save();

        Carbon::setTestNow(Carbon::parse('2026-12-01 10:00:30'));
        $this->correr_job($chat, $token);

        $this->assertEquals(0, $this->llamadas_al_modelo);
        $this->assertNull($this->fila($chat->id)->ai_progress_state, 'Con el bot apagado la espera no queda colgada.');
        $ultimo = end($this->eventos);
        $this->assertNull($ultimo['payload']['chat']['ai_progress'], 'El último evento apaga la viñeta.');
    }

    /**
     * El fin ANTES de la llamada al modelo y el fin DESPUÉS de la llamada son el mismo cierre: con el mismo job y los
     * mismos fakes de red, tanto el guard previo como el descarte posterior (llegó un mensaje humano mientras el modelo
     * respondía) dejan la base limpia. Acá el humano contesta durante el pedido a Anthropic.
     *
     * @group whatsapp
     * @test
     */
    public function una_respuesta_humana_durante_la_generacion_descarta_el_borrador_y_limpia()
    {
        $this->exigir_columnas_de_progreso();
        $chat = $this->crear_chat('semi_automatic');
        $this->entrante();
        $token = (int) $this->fila($chat->id)->ai_schedule_token;

        $this->fakes_de_red(function () use ($chat) {
            WhatsappChatHelper::store_outbound_manual_message(WhatsappChat::find($chat->id), 'Te atiendo yo', 'wamid.HUMANO', $this->comercio->id);
        });

        Carbon::setTestNow(Carbon::parse('2026-12-01 10:00:30'));
        $this->correr_job($chat, $token);

        $this->assertEquals(1, $this->cantidad_de_salientes($chat), 'Sólo queda la respuesta de la persona: el agente no pisa.');
        $this->assertNull($this->fila($chat->id)->ai_progress_state);
    }

    // ------------------------------------------------------------------------------------------------ CA9

    /**
     * CA9: pasar el chat a Manual con una espera vigente apaga la viñeta: la respuesta trae `model.ai_progress = null` y
     * la base queda en null.
     *
     * @group whatsapp
     * @test
     */
    public function pasar_a_manual_cancela_la_vineta()
    {
        $this->exigir_columnas_de_progreso();
        $chat = $this->crear_chat('semi_automatic');
        $this->entrante();
        $this->assertSame('esperando', $this->fila($chat->id)->ai_progress_state, 'Precondición: hay una espera vigente.');

        $this->actingAs($this->comercio, 'web');
        $respuesta = $this->putJson('api/whatsapp-chats/' . $chat->id . '/ai-mode', ['ai_mode' => 'manual']);

        $respuesta->assertStatus(200);
        $this->assertArrayHasKey('ai_progress', $respuesta->json('model'), 'El modelo trae el atributo nuevo.');
        $this->assertNull($respuesta->json('model.ai_progress'));
        $this->assertNull($this->fila($chat->id)->ai_progress_state);
        $this->assertNull($this->fila($chat->id)->ai_progress_token);
    }

    /**
     * CA9: un envío manual con una espera vigente apaga la viñeta, y el evento del propio mensaje ya lleva
     * `ai_progress = null` (no hay un parpadeo entre el mensaje y la viñeta).
     *
     * @group whatsapp
     * @test
     */
    public function un_envio_manual_cancela_la_vineta_en_el_evento_del_mensaje()
    {
        $this->exigir_columnas_de_progreso();
        $this->fakes_de_red();
        $chat = $this->crear_chat('semi_automatic');
        $this->entrante();
        $this->assertSame('esperando', $this->fila($chat->id)->ai_progress_state, 'Precondición: hay una espera vigente.');
        $this->eventos = [];

        $this->actingAs($this->comercio, 'web');
        $respuesta = $this->postJson('api/whatsapp-chats/' . $chat->id . '/messages', ['body' => 'Hola, ya te atiendo']);
        $respuesta->assertStatus(201);

        $this->assertNull($this->fila($chat->id)->ai_progress_state);

        $mensaje_id = $respuesta->json('model.id');
        $posicion = $this->posicion_del_evento(function ($evento) use ($mensaje_id) {
            return ! empty($evento['payload']['message']) && $evento['payload']['message']['id'] === $mensaje_id;
        });
        $this->assertNotNull($posicion, 'Tiene que haberse emitido el evento del mensaje enviado.');
        $this->assertArrayHasKey('ai_progress', $this->eventos[$posicion]['payload']['chat']);
        $this->assertNull($this->eventos[$posicion]['payload']['chat']['ai_progress'], 'El evento del propio mensaje apaga la viñeta.');
    }

    /**
     * CA9: el eco del celular del dueño (coexistencia) cancela el turno entero: la base queda en null y el evento del eco
     * ya lleva `ai_progress = null`.
     *
     * @group whatsapp
     * @test
     */
    public function el_eco_del_celular_cancela_la_vineta()
    {
        $this->exigir_columnas_de_progreso();
        $this->fakes_de_red();
        $chat = $this->crear_chat('semi_automatic');
        $this->entrante();
        $this->assertSame('esperando', $this->fila($chat->id)->ai_progress_state, 'Precondición: hay una espera vigente.');
        $this->eventos = [];

        $this->postear_eco(self::PHONE)->assertStatus(200);

        $this->assertNull($this->fila($chat->id)->ai_progress_state);
        $con_mensaje = array_values(array_filter($this->eventos, function ($evento) {
            return ! empty($evento['payload']['message']);
        }));
        $this->assertNotEmpty($con_mensaje, 'El eco emite el evento con su mensaje.');
        $this->assertArrayHasKey('ai_progress', $con_mensaje[0]['payload']['chat']);
        $this->assertNull($con_mensaje[0]['payload']['chat']['ai_progress']);
    }

    /**
     * CA9: pasar a Semiautomático NO cancela al agente (sigue generando y deja borrador): la espera sigue vigente.
     *
     * @group whatsapp
     * @test
     */
    public function pasar_a_semi_conserva_la_espera()
    {
        $this->exigir_columnas_de_progreso();
        $chat = $this->crear_chat('automatic');
        $this->entrante();
        $this->assertSame('esperando', $this->fila($chat->id)->ai_progress_state, 'Precondición: hay una espera vigente.');

        $this->actingAs($this->comercio, 'web');
        $respuesta = $this->putJson('api/whatsapp-chats/' . $chat->id . '/ai-mode', ['ai_mode' => 'semi_automatic']);

        $respuesta->assertStatus(200);
        $this->assertSame('esperando', $respuesta->json('model.ai_progress'));
        $this->assertSame('esperando', $this->fila($chat->id)->ai_progress_state);
    }

    // ------------------------------------------------------------------------------------------------ CA10

    /**
     * CA10: abrir el chat a mitad de la espera. Marcada a las 10:00:00 con demora 30 y reloj en 10:00:12, el show y el
     * índice devuelven `ai_progress = 'esperando'`, `ai_progress_remaining = 18` y el token. Con `generando` devuelven
     * `'generando'` y sin segundos restantes.
     *
     * @group whatsapp
     * @test
     */
    public function abrir_el_chat_a_mitad_de_turno_devuelve_el_estado()
    {
        $this->exigir_columnas_de_progreso();
        $chat = $this->crear_chat('semi_automatic');
        $this->entrante();
        $token = (int) $this->fila($chat->id)->ai_schedule_token;

        Carbon::setTestNow(Carbon::parse('2026-12-01 10:00:12'));
        $this->actingAs($this->comercio, 'web');

        $show = $this->getJson('api/whatsapp-chats/' . $chat->id);
        $show->assertStatus(200);
        $this->assertSame('esperando', $show->json('model.ai_progress'));
        $this->assertSame(18, $show->json('model.ai_progress_remaining'));
        $this->assertSame($token, $show->json('model.ai_schedule_token'));

        $indice = $this->getJson('api/whatsapp-chats');
        $indice->assertStatus(200);
        $fila_del_indice = collect($indice->json('models'))->firstWhere('id', $chat->id);
        $this->assertNotNull($fila_del_indice);
        $this->assertSame('esperando', $fila_del_indice['ai_progress']);
        $this->assertSame(18, $fila_del_indice['ai_progress_remaining']);
        $this->assertSame($token, $fila_del_indice['ai_schedule_token']);

        // Mismo chat, ya generando: el show lo dice y no hay segundos que contar.
        $this->fijar_progreso($chat->id, 'generando', now(), $token);
        $generando = $this->getJson('api/whatsapp-chats/' . $chat->id);
        $this->assertSame('generando', $generando->json('model.ai_progress'));
        $this->assertNull($generando->json('model.ai_progress_remaining'));
        $this->assertSame($token, $generando->json('model.ai_schedule_token'));
    }

    /**
     * CA10: un estado huérfano (el worker murió y nadie lo limpió) vence solo. `esperando` vive 120 s después de la hora
     * prevista y `generando` 180 s desde su inicio: un segundo antes se ve, un segundo después no. Con los segundos
     * restantes en cero cuando la hora prevista ya pasó.
     *
     * @group whatsapp
     * @test
     */
    public function estado_vencido_no_se_muestra()
    {
        $this->exigir_columnas_de_progreso();
        $chat = $this->crear_chat('semi_automatic');
        DB::table('whatsapp_chats')->where('id', $chat->id)->update(['ai_schedule_token' => 7]);
        $this->actingAs($this->comercio, 'web');

        // esperando: la hora prevista fue hace 120 s → todavía vigente (límite inclusivo), con 0 s restantes.
        $this->fijar_progreso($chat->id, 'esperando', now()->subSeconds(120), 7);
        $limite = $this->getJson('api/whatsapp-chats/' . $chat->id);
        $this->assertSame('esperando', $limite->json('model.ai_progress'));
        $this->assertSame(0, $limite->json('model.ai_progress_remaining'));

        // esperando: hace 121 s → vencido.
        $this->fijar_progreso($chat->id, 'esperando', now()->subSeconds(121), 7);
        $vencido = $this->getJson('api/whatsapp-chats/' . $chat->id);
        $this->assertArrayHasKey('ai_progress', $vencido->json('model'));
        $this->assertNull($vencido->json('model.ai_progress'));
        $this->assertNull($vencido->json('model.ai_progress_remaining'));

        // generando iniciado hace 180 s → vigente; hace 181 s → vencido.
        $this->fijar_progreso($chat->id, 'generando', now()->subSeconds(180), 7);
        $this->assertSame('generando', $this->getJson('api/whatsapp-chats/' . $chat->id)->json('model.ai_progress'));

        $this->fijar_progreso($chat->id, 'generando', now()->subSeconds(181), 7);
        $generando_vencido = $this->getJson('api/whatsapp-chats/' . $chat->id);
        $this->assertArrayHasKey('ai_progress', $generando_vencido->json('model'));
        $this->assertNull($generando_vencido->json('model.ai_progress'));
    }

    /**
     * Ajuste del Coordinador: el campo efectivo exige que el token del ESTADO sea el vigente del chat. Un estado que quedó
     * de un turno anterior (token 3 con el chat ya en el token 4) no se muestra, aunque no haya vencido por tiempo.
     *
     * @group whatsapp
     * @test
     */
    public function un_estado_de_otro_token_no_se_muestra()
    {
        $this->exigir_columnas_de_progreso();
        $chat = $this->crear_chat('semi_automatic');
        DB::table('whatsapp_chats')->where('id', $chat->id)->update(['ai_schedule_token' => 4]);
        $this->fijar_progreso($chat->id, 'esperando', now()->addSeconds(20), 3);
        $this->actingAs($this->comercio, 'web');

        $mismatch = $this->getJson('api/whatsapp-chats/' . $chat->id);
        $mismatch->assertStatus(200);
        $this->assertArrayHasKey('ai_progress', $mismatch->json('model'));
        $this->assertNull($mismatch->json('model.ai_progress'), 'Un estado de un token que ya no es el vigente es un estado viejo.');
        $this->assertNull($mismatch->json('model.ai_progress_remaining'));

        // El mismo estado con el token vigente sí se ve: lo que se prueba es el token, no el estado.
        $this->fijar_progreso($chat->id, 'esperando', now()->addSeconds(20), 4);
        $this->assertSame('esperando', $this->getJson('api/whatsapp-chats/' . $chat->id)->json('model.ai_progress'));
    }

    /**
     * CA10: aislamiento. Un usuario de OTRO negocio recibe 404 en el show y no ve el chat en su índice; el evento se
     * emite sólo en `private-whatsapp.<owner_id>`; y un empleado del dueño ve el mismo estado que el dueño.
     *
     * @group whatsapp
     * @test
     */
    public function solo_el_negocio_del_chat_ve_el_estado()
    {
        $this->exigir_columnas_de_progreso();
        $chat = $this->crear_chat('semi_automatic');
        $this->entrante();

        Carbon::setTestNow(Carbon::parse('2026-12-01 10:00:12'));

        // El evento sale únicamente por el canal del dueño.
        $this->assertNotEmpty($this->eventos_con_progreso('esperando'));
        foreach ($this->eventos as $evento) {
            $this->assertSame('private-whatsapp.' . $this->comercio->id, $evento['canal']);
        }

        // Un empleado del dueño ve exactamente lo mismo.
        $this->actingAs($this->empleado, 'web');
        $empleado = $this->getJson('api/whatsapp-chats/' . $chat->id);
        $empleado->assertStatus(200);
        $this->assertSame('esperando', $empleado->json('model.ai_progress'));
        $this->assertSame(18, $empleado->json('model.ai_progress_remaining'));

        // Otro negocio: 404 y su bandeja no lo trae.
        $otro = User::create([
            'name'         => 'Otro comercio',
            'company_name' => 'Otra ferretería',
            'email'        => 'whatsapp-progreso-otro-' . uniqid() . '@test.local',
            'password'     => Hash::make('secret'),
        ]);
        $this->otorgar_agentes_ia($otro);
        // Sanctum conserva el usuario del pedido anterior en el mismo proceso de pruebas.
        $this->app['auth']->forgetGuards();
        $this->actingAs($otro, 'web');

        $this->getJson('api/whatsapp-chats/' . $chat->id)->assertStatus(404);
        $indice = $this->getJson('api/whatsapp-chats');
        $indice->assertStatus(200);
        $this->assertNull(collect($indice->json('models'))->firstWhere('id', $chat->id), 'La bandeja del otro negocio no trae el chat.');
    }
}
