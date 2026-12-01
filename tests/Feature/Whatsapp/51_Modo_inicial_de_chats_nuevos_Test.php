<?php

namespace Tests\Feature\Whatsapp;

use App\Http\Controllers\Helpers\WhatsappDemoHelper;
use App\Jobs\GenerateWhatsappAiReplyJob;
use App\Models\Client;
use App\Models\Sale;
use App\Models\User;
use App\Models\WhatsappBotConfig;
use App\Models\WhatsappChat;
use App\Models\WhatsappChatMessage;
use App\Models\WhatsappTemplate;
use App\Services\RecordatorioCobroSenderService;
use App\Services\SaleWhatsappSenderService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use ReflectionMethod;
use Tests\Feature\AgentesIa\OtorgaAgentesIa;
use Tests\TestCase;

/**
 * Misión whatsapp-progreso-modo-inicial — CA1 a CA5: el modo con el que NACEN los chats nuevos.
 *
 * El dueño elige en Configuración → Agente → «Respuestas y pruebas» si las conversaciones nuevas arrancan en
 * Automático, Semiautomático o Manual (`whatsapp_bot_configs.ai_mode_default`). Lo que protege este archivo:
 *
 * 🔴 EL MODO SE APLICA SÓLO AL ALTA DEL CHAT, por los CINCO orígenes que crean chats de verdad (S1 entrante por webhook
 *    y por simulate-inbound, S2 «Nuevo chat», S3 eco del celular, S4 comprobante de venta, S5 recordatorio de cobro).
 *    Un chat que ya existe conserva el suyo, sea explícito o legacy (`configured_ai_mode = null`).
 * 🔴 SIN ELEGIR NADA TODO SIGUE COMO HOY: `ai_mode_default = null` es el comportamiento legacy, con `ai_enabled_default`
 *    mandando. Es lo que hace seguro el merge para los negocios que ya están en producción.
 * 🔴 LA SIMULACIÓN NO SE TOCA: el chat de prueba nace Automático y la demo sembrada queda legacy, elija lo que elija
 *    el dueño.
 * 🔴 UN CLIENTE LEGADO (la SPA vieja) SIGUE PUDIENDO ELEGIR: si manda sólo `ai_enabled_default` y el valor cambia
 *    respecto de lo guardado, se vuelve al comportamiento anterior (se limpia el modo explícito); si reenvía el mismo
 *    booleano que ya estaba al guardar otro ajuste, el modo explícito se conserva; y si vienen los dos, manda el explícito.
 *
 * 🔴 Cada test arranca verificando que la columna nueva exista (`exigir_columna`): sin la migración el fixture ni
 * siquiera se puede armar, y lo que tiene que fallar es la FEATURE ausente, no un `Unknown column` de un setup roto.
 *
 * 🔴 Con `Queue::fake()` la demora de 30 s del agente queda observable (con `QUEUE_CONNECTION=sync` correría inline) y
 * todo `Http::fake([...])` lleva stub `'*'` al final: en Laravel 8 una request sin stub sale a la red de verdad.
 *
 * PHP 7.4 (nada de `?->`, `match` ni `str_contains`).
 */
class Modo_inicial_de_chats_nuevos_Test extends TestCase
{
    use DatabaseTransactions;
    use OtorgaAgentesIa;

    /** Teléfono del cliente final que entra por el webhook (S1). */
    const PHONE_WEBHOOK = '5493415100001';

    /** Teléfono que se inyecta con «Simular mensaje» (S1 por simulate-inbound). */
    const PHONE_SIMULADO = '5493415100002';

    /** Teléfono de «Nuevo chat» (S2). */
    const PHONE_SALIENTE = '5493415100003';

    /** Teléfono del eco del celular del comercio (S3). */
    const PHONE_ECO = '5493415100004';

    /** Teléfono del cliente al que se le manda el comprobante (S4). */
    const PHONE_COMPROBANTE = '5493415100005';

    /** Teléfono del cliente al que se le manda el recordatorio de cobro (S5). */
    const PHONE_RECORDATORIO = '5493415100006';

    /** Teléfono del chat que ya existía antes de que el dueño eligiera un modo inicial. */
    const PHONE_EXISTENTE = '5493415100007';

    /** Secreto con el que se firman los webhooks. */
    const SECRET = 'secreto-webhook-modo-inicial';

    /** `phone_number_id` de la config, el que viaja en los ecos. */
    const PNID = '5491100000051';

    /** @var User */
    protected $comercio;

    /** @var User */
    protected $empleado;

    /** @var WhatsappBotConfig */
    protected $config;

    protected function setUp(): void
    {
        parent::setUp();

        // 🔴 Nunca las claves reales del .env.testing: cada test setea su fake si la necesita.
        config(['services.anthropic.api_key' => null]);
        config(['services.openai.api_key' => null]);
        // WhatsappChatUpdated es ShouldBroadcastNow: sin esto los tests pegan en Pusher de verdad.
        config(['broadcasting.default' => 'null']);

        $this->comercio = User::create([
            'name'         => 'Comercio modo inicial',
            'company_name' => 'Ferretería modo inicial',
            'email'        => 'whatsapp-modo-inicial-' . uniqid() . '@test.local',
            'password'     => Hash::make('secret'),
        ]);
        $this->otorgar_agentes_ia($this->comercio);

        $this->empleado = User::create([
            'name'     => 'Empleado modo inicial',
            'email'    => 'whatsapp-modo-inicial-empleado-' . uniqid() . '@test.local',
            'password' => Hash::make('secret'),
            'owner_id' => $this->comercio->id,
        ]);

        $this->config = WhatsappBotConfig::create([
            'user_id'                 => $this->comercio->id,
            'kapso_api_key'           => 'kapso-modo-inicial',
            'phone_number_id'         => self::PNID,
            'webhook_secret'          => self::SECRET,
            'is_active'               => true,
            'ai_enabled_default'      => true,
            // Con demora > 0 el job va a la cola y `Queue::fake()` lo registra (con 0 correría inline).
            'ai_reply_delay_seconds'  => 30,
            'ai_confirm_delay_seconds' => 0,
            // Hace falta para «Simular mensaje» sobre un teléfono que no es de prueba.
            'chat_simulation_enabled' => true,
        ]);
    }

    // ------------------------------------------------------------------------------------------------ helpers

    /**
     * Falla con un mensaje claro si la columna nueva no existe. Va PRIMERO en cada test: así el rojo es «falta la
     * feature» y no un error de SQL del fixture.
     *
     * @param  string  $tabla
     * @param  string  $columna
     * @return void
     */
    protected function exigir_columna($tabla, $columna)
    {
        $this->assertTrue(
            Schema::hasColumn($tabla, $columna),
            'Falta la migración: la columna ' . $tabla . '.' . $columna . ' todavía no existe.'
        );
    }

    /**
     * Deja el modo inicial elegido por el dueño (o null = legacy) directo en la base, sin pasar por el endpoint.
     * Así los casos de alta de chats no dependen de que CA1 ya funcione.
     *
     * @param  string|null  $modo  'automatic' | 'semi_automatic' | 'manual' | null.
     * @return void
     */
    protected function fijar_modo_inicial($modo)
    {
        $this->exigir_columna('whatsapp_bot_configs', 'ai_mode_default');

        DB::table('whatsapp_bot_configs')->where('id', $this->config->id)->update(['ai_mode_default' => $modo]);
        $this->config = WhatsappBotConfig::find($this->config->id);
    }

    /**
     * Lo que hay guardado hoy de la config, leído de la base y no del modelo en memoria.
     *
     * @return object
     */
    protected function fila_de_config()
    {
        return DB::table('whatsapp_bot_configs')->where('id', $this->config->id)->first();
    }

    /**
     * @param  string  $telefono
     * @return WhatsappChat|null
     */
    protected function chat_de($telefono)
    {
        return WhatsappChat::where('user_id', $this->comercio->id)->where('phone', $telefono)->first();
    }

    /**
     * Postea un mensaje entrante al webhook público firmándolo con HMAC-SHA256, igual que Kapso.
     *
     * @param  string  $telefono
     * @param  string  $cuerpo
     * @return \Illuminate\Testing\TestResponse
     */
    protected function postear_entrante($telefono, $cuerpo = 'hola, ¿tenés tornillos?')
    {
        $payload = [
            'message' => [
                'from' => $telefono,
                'type' => 'text',
                'text' => ['body' => $cuerpo],
            ],
        ];

        return $this->postJson('api/whatsapp-bot/webhook', $payload, [
            'X-Kapso-Signature' => hash_hmac('sha256', json_encode($payload), self::SECRET),
        ]);
    }

    /**
     * Postea al webhook el ECO de un mensaje que el dueño escribió desde el celular (coexistencia).
     *
     * @param  string  $telefono
     * @param  string  $wamid
     * @return \Illuminate\Testing\TestResponse
     */
    protected function postear_eco($telefono, $wamid = 'wamid.ECOMODOINICIAL')
    {
        $payload = [
            'message' => [
                'id'        => $wamid,
                'to'        => $telefono,
                'timestamp' => (string) time(),
                'type'      => 'text',
                'text'      => ['body' => 'Te lo guardo hasta el sábado'],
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
     * Cliente del comercio con teléfono cargado y SIN chat todavía.
     *
     * @param  string  $telefono
     * @return Client
     */
    protected function cliente_con_telefono($telefono)
    {
        return Client::create([
            'name'    => 'Cliente ' . $telefono,
            'user_id' => $this->comercio->id,
            'phone'   => $telefono,
        ]);
    }

    /**
     * Plantilla estándar del comprobante, aprobada en Meta: un chat nuevo no tiene ventana de 24 h abierta, así que el
     * comprobante sale por plantilla.
     *
     * @return WhatsappTemplate
     */
    protected function plantilla_de_comprobante_aprobada()
    {
        return WhatsappTemplate::create([
            'user_id'            => $this->comercio->id,
            'name'               => 'Comprobante de compra',
            'meta_template_name' => SaleWhatsappSenderService::TEMPLATE_META_NAME,
            'category'           => 'utility',
            'language'           => 'es_AR',
            'body_preview'       => 'Hola {{1}}, te dejamos el comprobante {{2}} de tu compra en {{3}}.',
            'variables'          => ['Nombre', 'Nº de comprobante', 'Negocio'],
            'status'             => 'aprobada',
            'is_system'          => true,
        ]);
    }

    /**
     * Stubs de red: Kapso responde bien y todo lo demás también, así nada sale a internet.
     *
     * @return void
     */
    protected function fakes_de_red()
    {
        Http::fake([
            'api.kapso.ai/*' => Http::response(['messages' => [['id' => 'wamid.DEPRUEBA']]], 200),
            '*'              => Http::response([], 200),
        ]);
    }

    /**
     * Manda el comprobante de una venta al cliente (S4). Si el envío en sí falla por algo ajeno al alta del chat, el chat
     * ya quedó creado: es lo único que mira el test.
     *
     * @param  Client  $cliente
     * @return void
     */
    protected function mandar_comprobante_a(Client $cliente)
    {
        $this->plantilla_de_comprobante_aprobada();

        $venta = Sale::create([
            'user_id'   => $this->comercio->id,
            'client_id' => $cliente->id,
            'moneda_id' => 1,
            'total'     => 1000,
            'terminada' => 1,
        ]);

        try {
            (new SaleWhatsappSenderService())->send_sale($venta, null);
        } catch (\Exception $e) {
            // Sin PDF real el envío puede cortar; el chat ya se resolvió antes. No es lo que se prueba acá.
        }
    }

    /**
     * Resuelve (y crea, si no existe) el chat del cliente por el camino del recordatorio de cobro (S5).
     *
     * @param  Client  $cliente
     * @return WhatsappChat
     */
    protected function resolver_chat_del_recordatorio(Client $cliente)
    {
        return (new RecordatorioCobroSenderService())->resolve_chat($this->comercio->id, $cliente, $this->config);
    }

    // ------------------------------------------------------------------------------------------------ CA1

    /**
     * CA1: el dueño guarda el modo inicial y el booleano viejo queda coherente para una versión anterior de la API:
     * `ai_enabled_default` = true sólo en Automático. Con null sólo se limpia el modo y el booleano no cambia. Sin la
     * clave, no cambia nada (la pantalla de Conexión no la manda). Y el GET la devuelve.
     *
     * @group whatsapp
     * @test
     */
    public function config_guarda_el_modo_inicial_y_sincroniza_el_booleano()
    {
        $this->exigir_columna('whatsapp_bot_configs', 'ai_mode_default');
        $this->actingAs($this->comercio, 'web');

        $esperado = ['semi_automatic' => 0, 'automatic' => 1, 'manual' => 0];
        foreach ($esperado as $modo => $booleano) {
            $this->putJson('api/whatsapp-bot/config', ['ai_mode_default' => $modo])->assertStatus(200);

            $fila = $this->fila_de_config();
            $this->assertSame($modo, $fila->ai_mode_default, 'El modo elegido se guarda tal cual.');
            $this->assertEquals($booleano, (int) $fila->ai_enabled_default, 'Con ' . $modo . ' el booleano viejo queda en ' . $booleano . '.');
        }

        // El GET trae el modo guardado (la columna del modelo viaja sola).
        $this->putJson('api/whatsapp-bot/config', ['ai_mode_default' => 'semi_automatic'])->assertStatus(200);
        $leido = $this->getJson('api/whatsapp-bot/config');
        $leido->assertStatus(200);
        $this->assertSame('semi_automatic', $leido->json('model.ai_mode_default'));

        // Sin la clave: guardar otro ajuste no toca ni el modo ni el booleano.
        $this->putJson('api/whatsapp-bot/config', ['ai_reply_delay_seconds' => 45])->assertStatus(200);
        $fila = $this->fila_de_config();
        $this->assertSame('semi_automatic', $fila->ai_mode_default);
        $this->assertEquals(0, (int) $fila->ai_enabled_default);
        $this->assertEquals(45, (int) $fila->ai_reply_delay_seconds);

        // Con null: vuelve a legacy y el booleano queda como estaba (acá, 0 por el semiautomático anterior).
        $respuesta = $this->putJson('api/whatsapp-bot/config', ['ai_mode_default' => null]);
        $respuesta->assertStatus(200);
        $fila = $this->fila_de_config();
        $this->assertNull($fila->ai_mode_default, 'null = el comportamiento de hoy.');
        $this->assertEquals(0, (int) $fila->ai_enabled_default, 'Limpiar el modo no toca el booleano.');
        $this->assertNull($respuesta->json('model.ai_mode_default'));
    }

    /**
     * CA1: un valor fuera de la lista cerrada es 422 con el error en `ai_mode_default` y no guarda nada; y la
     * configuración es del dueño: el empleado recibe 403 y la base queda igual.
     *
     * @group whatsapp
     * @test
     */
    public function config_rechaza_modo_invalido_y_empleado()
    {
        $this->exigir_columna('whatsapp_bot_configs', 'ai_mode_default');
        $this->fijar_modo_inicial('manual');

        $this->actingAs($this->comercio, 'web');
        $this->putJson('api/whatsapp-bot/config', ['ai_mode_default' => 'foo'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('ai_mode_default');
        $this->assertSame('manual', $this->fila_de_config()->ai_mode_default, 'Un valor inválido no pisa el guardado.');

        // Cada petición real resuelve su usuario. La prueba reutiliza la aplicación y el guard de Sanctum.
        $this->app['auth']->forgetGuards();
        $this->actingAs($this->empleado, 'web');
        $this->putJson('api/whatsapp-bot/config', ['ai_mode_default' => 'automatic'])->assertStatus(403);
        $this->assertSame('manual', $this->fila_de_config()->ai_mode_default, 'El empleado no puede cambiar el modo inicial.');
    }

    /**
     * Ajuste del Coordinador: un cliente legado (la SPA vieja) manda SÓLO `ai_enabled_default`. Si el valor CAMBIA respecto
     * de lo guardado, está eligiendo el comportamiento anterior: se limpia el modo inicial explícito y gana el booleano.
     *
     * @group whatsapp
     * @test
     */
    public function un_cliente_legado_que_cambia_el_booleano_vuelve_al_comportamiento_anterior()
    {
        $this->exigir_columna('whatsapp_bot_configs', 'ai_mode_default');
        $this->fijar_modo_inicial('semi_automatic');
        DB::table('whatsapp_bot_configs')->where('id', $this->config->id)->update(['ai_enabled_default' => 0]);
        $this->actingAs($this->comercio, 'web');

        // Estaba guardado 0 (por el semiautomático) y la SPA vieja manda 1: cambió, así que elige «responde sola».
        $this->putJson('api/whatsapp-bot/config', ['ai_enabled_default' => true])->assertStatus(200);

        $fila = $this->fila_de_config();
        $this->assertNull($fila->ai_mode_default, 'Cambiar sólo el booleano limpia el modo explícito: vuelve a legacy.');
        $this->assertEquals(1, (int) $fila->ai_enabled_default);
    }

    /**
     * Ajuste del Coordinador: la SPA vieja reenvía el booleano que ya estaba guardado mientras modifica OTRO ajuste. Eso no
     * es una elección: el modo explícito se conserva.
     *
     * @group whatsapp
     * @test
     */
    public function un_cliente_legado_que_reenvia_el_mismo_booleano_conserva_el_modo_explicito()
    {
        $this->exigir_columna('whatsapp_bot_configs', 'ai_mode_default');
        $this->fijar_modo_inicial('semi_automatic');
        DB::table('whatsapp_bot_configs')->where('id', $this->config->id)->update(['ai_enabled_default' => 0]);
        $this->actingAs($this->comercio, 'web');

        $this->putJson('api/whatsapp-bot/config', [
            'ai_enabled_default'     => false,
            'ai_reply_delay_seconds' => 20,
        ])->assertStatus(200);

        $fila = $this->fila_de_config();
        $this->assertSame('semi_automatic', $fila->ai_mode_default, 'El mismo booleano de siempre no pisa el modo elegido.');
        $this->assertEquals(0, (int) $fila->ai_enabled_default);
        $this->assertEquals(20, (int) $fila->ai_reply_delay_seconds, 'El otro ajuste sí se guarda.');
    }

    /**
     * Ajuste del Coordinador: si vienen los dos campos, manda el explícito (y el booleano queda sincronizado con él, no con
     * lo que mandó el cliente).
     *
     * @group whatsapp
     * @test
     */
    public function si_vienen_los_dos_campos_manda_el_modo_explicito()
    {
        $this->exigir_columna('whatsapp_bot_configs', 'ai_mode_default');
        $this->actingAs($this->comercio, 'web');

        $this->putJson('api/whatsapp-bot/config', [
            'ai_mode_default'    => 'manual',
            'ai_enabled_default' => true,
        ])->assertStatus(200);

        $fila = $this->fila_de_config();
        $this->assertSame('manual', $fila->ai_mode_default);
        $this->assertEquals(0, (int) $fila->ai_enabled_default, 'El booleano sigue al modo explícito: manual no responde solo.');
    }

    // ------------------------------------------------------------------------------------------------ CA2

    /**
     * CA2 / S1: un teléfono nuevo que escribe (webhook de Kapso) o que se inyecta con «Simular mensaje» nace en el modo
     * inicial. Con Semiautomático: `configured_ai_mode = semi_automatic`, `ai_enabled = 0`, `ai_mode = semi_automatic`; y
     * el agente igual se agenda (en semi genera borrador). Con Automático: `automatic` y `ai_enabled = 1`.
     *
     * @group whatsapp
     * @test
     */
    public function entrante_nuevo_nace_en_el_modo_inicial()
    {
        Queue::fake();
        $this->fakes_de_red();
        $this->fijar_modo_inicial('semi_automatic');

        $this->postear_entrante(self::PHONE_WEBHOOK)->assertStatus(200);

        $chat = $this->chat_de(self::PHONE_WEBHOOK);
        $this->assertNotNull($chat, 'El webhook tiene que haber creado el chat.');
        $this->assertSame('semi_automatic', $chat->configured_ai_mode);
        $this->assertEquals(0, (int) $chat->ai_enabled);
        $this->assertSame('semi_automatic', $chat->ai_mode);

        // El mismo alta por «Simular mensaje» (dueño autenticado, teléfono nuevo).
        $this->actingAs($this->comercio, 'web');
        $this->postJson('api/whatsapp-bot/simulate-inbound', ['phone' => self::PHONE_SIMULADO, 'body' => 'hola'])
            ->assertStatus(201);

        $simulado = $this->chat_de(self::PHONE_SIMULADO);
        $this->assertNotNull($simulado);
        $this->assertSame('semi_automatic', $simulado->configured_ai_mode);
        $this->assertEquals(0, (int) $simulado->ai_enabled);
        $this->assertSame('semi_automatic', $simulado->ai_mode);

        // En semi el agente sigue trabajando (deja borrador): se agendó uno por chat.
        Queue::assertPushed(GenerateWhatsappAiReplyJob::class, 2);
    }

    /**
     * CA2 / S1 con Automático: el chat nace con el modo explícito y la respuesta prendida.
     *
     * @group whatsapp
     * @test
     */
    public function entrante_nuevo_en_automatico_nace_automatico_y_prendido()
    {
        Queue::fake();
        $this->fakes_de_red();
        $this->fijar_modo_inicial('automatic');

        $this->postear_entrante(self::PHONE_WEBHOOK)->assertStatus(200);

        $chat = $this->chat_de(self::PHONE_WEBHOOK);
        $this->assertNotNull($chat);
        $this->assertSame('automatic', $chat->configured_ai_mode);
        $this->assertEquals(1, (int) $chat->ai_enabled);
        $this->assertSame('automatic', $chat->ai_mode);
        Queue::assertPushed(GenerateWhatsappAiReplyJob::class, 1);
    }

    /**
     * CA2 / S2: «Nuevo chat» (abrir desde pedido o cliente) con un teléfono que no tiene chat nace en el modo inicial.
     *
     * @group whatsapp
     * @test
     */
    public function chat_saliente_nuevo_nace_en_el_modo_inicial()
    {
        $this->fakes_de_red();
        $this->fijar_modo_inicial('semi_automatic');
        $this->actingAs($this->comercio, 'web');

        $respuesta = $this->postJson('api/whatsapp-chats', ['phone' => self::PHONE_SALIENTE]);
        $respuesta->assertStatus(201);

        $chat = $this->chat_de(self::PHONE_SALIENTE);
        $this->assertNotNull($chat);
        $this->assertSame('semi_automatic', $chat->configured_ai_mode);
        $this->assertEquals(0, (int) $chat->ai_enabled);
        $this->assertSame('semi_automatic', $chat->ai_mode);
        $this->assertSame('semi_automatic', $respuesta->json('model.ai_mode'), 'La respuesta ya trae el modo con el que nació.');
    }

    /**
     * CA2 / S3: el eco de un mensaje que el dueño escribió desde su celular a un teléfono sin chat crea el chat en el
     * modo inicial.
     *
     * @group whatsapp
     * @test
     */
    public function eco_nuevo_nace_en_el_modo_inicial()
    {
        Queue::fake();
        $this->fakes_de_red();
        $this->fijar_modo_inicial('semi_automatic');

        $this->postear_eco(self::PHONE_ECO)->assertStatus(200);

        $chat = $this->chat_de(self::PHONE_ECO);
        $this->assertNotNull($chat, 'El eco del celular tiene que haber creado el chat.');
        $this->assertSame('semi_automatic', $chat->configured_ai_mode);
        $this->assertEquals(0, (int) $chat->ai_enabled);
        $this->assertSame('semi_automatic', $chat->ai_mode);
    }

    /**
     * CA2 / S4 y S5: los chats que crean el comprobante de venta y el recordatorio de cobro para un cliente que todavía
     * no tenía conversación también nacen en el modo inicial.
     *
     * @group whatsapp
     * @test
     */
    public function comprobante_y_recordatorio_crean_el_chat_en_el_modo_inicial()
    {
        $this->fakes_de_red();
        $this->fijar_modo_inicial('semi_automatic');

        $cliente_comprobante = $this->cliente_con_telefono(self::PHONE_COMPROBANTE);
        $this->mandar_comprobante_a($cliente_comprobante);

        $chat_comprobante = $this->chat_de(self::PHONE_COMPROBANTE);
        $this->assertNotNull($chat_comprobante, 'El comprobante tiene que haber resuelto el chat del cliente.');
        $this->assertSame('semi_automatic', $chat_comprobante->configured_ai_mode);
        $this->assertEquals(0, (int) $chat_comprobante->ai_enabled);
        $this->assertSame('semi_automatic', $chat_comprobante->ai_mode);

        $cliente_recordatorio = $this->cliente_con_telefono(self::PHONE_RECORDATORIO);
        $chat_recordatorio = $this->resolver_chat_del_recordatorio($cliente_recordatorio);

        $this->assertSame('semi_automatic', $chat_recordatorio->fresh()->configured_ai_mode);
        $this->assertEquals(0, (int) $chat_recordatorio->fresh()->ai_enabled);
        $this->assertSame('semi_automatic', $chat_recordatorio->fresh()->ai_mode);
    }

    /**
     * CA2: con Manual, un entrante nuevo crea el chat Manual y NO encola el agente (0 jobs).
     *
     * @group whatsapp
     * @test
     */
    public function modo_inicial_manual_no_encola_el_agente()
    {
        Queue::fake();
        $this->fakes_de_red();
        $this->fijar_modo_inicial('manual');

        $this->postear_entrante(self::PHONE_WEBHOOK)->assertStatus(200);

        $chat = $this->chat_de(self::PHONE_WEBHOOK);
        $this->assertNotNull($chat);
        $this->assertSame('manual', $chat->configured_ai_mode);
        $this->assertEquals(0, (int) $chat->ai_enabled);
        $this->assertSame('manual', $chat->ai_mode);
        Queue::assertNotPushed(GenerateWhatsappAiReplyJob::class);
    }

    // ------------------------------------------------------------------------------------------------ CA3

    /**
     * CA3: ningún origen pisa el modo de un chat que ya existe. Chat con `semi_automatic` explícito y dueño con modo
     * inicial `manual`: después de «Nuevo chat», un entrante, un eco, un comprobante y un recordatorio sobre ese mismo
     * teléfono el chat sigue `semi_automatic`.
     *
     * @group whatsapp
     * @test
     */
    public function ningun_origen_pisa_el_modo_de_un_chat_existente()
    {
        Queue::fake();
        $this->fakes_de_red();
        $this->fijar_modo_inicial('manual');

        $cliente = $this->cliente_con_telefono(self::PHONE_EXISTENTE);
        $chat = WhatsappChat::create([
            'user_id'            => $this->comercio->id,
            'client_id'          => $cliente->id,
            'phone'              => self::PHONE_EXISTENTE,
            'ai_enabled'         => false,
            'configured_ai_mode' => 'semi_automatic',
            'unread_count'       => 0,
            'last_message_at'    => now()->subHour(),
            'last_inbound_at'    => now()->subHour(),
        ]);

        $this->actingAs($this->comercio, 'web');
        $this->postJson('api/whatsapp-chats', ['phone' => self::PHONE_EXISTENTE])->assertStatus(201);
        $this->assertSame('semi_automatic', $chat->fresh()->configured_ai_mode, 'S2 sobre un chat existente no toca el modo.');

        $this->postear_entrante(self::PHONE_EXISTENTE)->assertStatus(200);
        $this->assertSame('semi_automatic', $chat->fresh()->configured_ai_mode, 'S1 sobre un chat existente no toca el modo.');

        $this->postear_eco(self::PHONE_EXISTENTE)->assertStatus(200);
        $this->assertSame('semi_automatic', $chat->fresh()->configured_ai_mode, 'S3 sobre un chat existente no toca el modo.');

        $this->mandar_comprobante_a($cliente);
        $this->assertSame('semi_automatic', $chat->fresh()->configured_ai_mode, 'S4 sobre un chat existente no toca el modo.');

        $this->resolver_chat_del_recordatorio($cliente);

        $final = $chat->fresh();
        $this->assertSame('semi_automatic', $final->configured_ai_mode, 'S5 sobre un chat existente no toca el modo.');
        $this->assertEquals(0, (int) $final->ai_enabled);
        $this->assertSame('semi_automatic', $final->ai_mode);
        $this->assertEquals(
            1,
            WhatsappChat::where('user_id', $this->comercio->id)->where('phone', self::PHONE_EXISTENTE)->count(),
            'Ningún origen duplica el chat.'
        );
    }

    /**
     * CA3: un chat LEGACY (`configured_ai_mode = null`, `ai_enabled = 1`) sigue legacy aunque el dueño elija Manual
     * como modo inicial, y un entrante suyo SÍ encola el agente.
     *
     * @group whatsapp
     * @test
     */
    public function chat_legacy_existente_sigue_legacy()
    {
        Queue::fake();
        $this->fakes_de_red();
        $this->fijar_modo_inicial('manual');

        $chat = WhatsappChat::create([
            'user_id'         => $this->comercio->id,
            'phone'           => self::PHONE_EXISTENTE,
            'ai_enabled'      => true,
            'unread_count'    => 0,
            'last_message_at' => now()->subHour(),
            'last_inbound_at' => now()->subHour(),
        ]);
        $this->assertNull($chat->fresh()->configured_ai_mode, 'Precondición: el chat arranca legacy.');

        $this->postear_entrante(self::PHONE_EXISTENTE)->assertStatus(200);

        $final = $chat->fresh();
        $this->assertNull($final->configured_ai_mode, 'El modo inicial no se aplica a un chat que ya existía.');
        $this->assertEquals(1, (int) $final->ai_enabled);
        $this->assertSame('automatic', $final->ai_mode);
        Queue::assertPushed(GenerateWhatsappAiReplyJob::class, 1);
    }

    // ------------------------------------------------------------------------------------------------ CA4

    /**
     * CA4: sin modo inicial (`ai_mode_default = null`) se conserva el comportamiento de hoy. La columna nace en null para
     * todos; el chat nuevo toma `ai_enabled_default` y queda legacy (`configured_ai_mode = null`). Y «Nuevo chat» sin
     * fila de configuración nace con la IA prendida, como siempre.
     *
     * @group whatsapp
     * @test
     */
    public function sin_modo_inicial_se_conserva_el_comportamiento_de_hoy()
    {
        Queue::fake();
        $this->fakes_de_red();

        $this->exigir_columna('whatsapp_bot_configs', 'ai_mode_default');
        $this->assertNull($this->fila_de_config()->ai_mode_default, 'La columna nace en null: nadie cambia sin elegir.');

        // ai_enabled_default = 0 y sin modo: nace legacy y apagado.
        DB::table('whatsapp_bot_configs')->where('id', $this->config->id)->update(['ai_enabled_default' => 0]);
        $this->postear_entrante(self::PHONE_WEBHOOK)->assertStatus(200);
        $apagado = $this->chat_de(self::PHONE_WEBHOOK);
        $this->assertNotNull($apagado);
        $this->assertNull($apagado->configured_ai_mode);
        $this->assertEquals(0, (int) $apagado->ai_enabled);

        // ai_enabled_default = 1 y sin modo: nace legacy y prendido, con el agente agendado.
        DB::table('whatsapp_bot_configs')->where('id', $this->config->id)->update(['ai_enabled_default' => 1]);
        $this->postear_entrante(self::PHONE_SIMULADO)->assertStatus(200);
        $prendido = $this->chat_de(self::PHONE_SIMULADO);
        $this->assertNotNull($prendido);
        $this->assertNull($prendido->configured_ai_mode);
        $this->assertEquals(1, (int) $prendido->ai_enabled);
        Queue::assertPushed(GenerateWhatsappAiReplyJob::class, 1);

        // Sin fila de config, «Nuevo chat» nace con la IA prendida (como hoy).
        DB::table('whatsapp_bot_configs')->where('id', $this->config->id)->delete();
        $this->actingAs($this->comercio, 'web');
        $this->postJson('api/whatsapp-chats', ['phone' => self::PHONE_SALIENTE])->assertStatus(201);
        $sin_config = $this->chat_de(self::PHONE_SALIENTE);
        $this->assertNotNull($sin_config);
        $this->assertNull($sin_config->configured_ai_mode);
        $this->assertEquals(1, (int) $sin_config->ai_enabled);
    }

    // ------------------------------------------------------------------------------------------------ CA5

    /**
     * CA5: la simulación no se toca. Con Manual como modo inicial, el chat de prueba nace Automático, «Simular mensaje»
     * en él genera respuesta, y el chat que siembra la demo queda legacy (`configured_ai_mode = null`, `ai_enabled = 1`).
     *
     * @group whatsapp
     * @test
     */
    public function chat_de_prueba_y_demo_ignoran_el_modo_inicial()
    {
        config(['services.anthropic.api_key' => 'clave-de-prueba']);
        Http::fake([
            'api.openai.com/*'    => Http::response(['data' => [['embedding' => [1.0, 0.0, 0.0]]]], 200),
            'api.anthropic.com/*' => Http::response([
                'model'   => 'claude-de-prueba',
                'content' => [['type' => 'text', 'text' => 'Respuesta del agente de prueba.']],
                'usage'   => ['input_tokens' => 100, 'output_tokens' => 20],
            ], 200),
            'api.kapso.ai/*'      => Http::response(['messages' => [['id' => 'wamid.DEPRUEBA']]], 200),
            '*'                   => Http::response([], 200),
        ]);
        $this->fijar_modo_inicial('manual');
        $this->actingAs($this->comercio, 'web');

        $creado = $this->postJson('api/whatsapp-chats', ['is_test' => true]);
        $creado->assertStatus(201);

        $prueba = WhatsappChat::find($creado->json('model.id'));
        $this->assertNotNull($prueba);
        $this->assertTrue((bool) $prueba->is_test);
        $this->assertSame('automatic', $prueba->configured_ai_mode, 'El chat de prueba nace Automático, elija lo que elija el dueño.');
        $this->assertEquals(1, (int) $prueba->ai_enabled);

        $this->postJson('api/whatsapp-bot/simulate-inbound', ['chat_id' => $prueba->id, 'body' => 'hola, ¿tenés tornillos?'])
            ->assertStatus(201);

        $salientes = WhatsappChatMessage::where('whatsapp_chat_id', $prueba->id)->where('direction', 'out')->count();
        $this->assertEquals(1, $salientes, 'La simulación en el chat de prueba sigue generando respuesta.');

        // La demo sembrada (un chat del guion «atendido») queda legacy: ni toca ni lee el modo inicial.
        $cliente = $this->cliente_con_telefono('5493415100099');
        $sembrar = new ReflectionMethod(WhatsappDemoHelper::class, 'sembrar_chat');
        $sembrar->setAccessible(true);
        $sembrado = $sembrar->invoke(null, $this->comercio->id, $cliente, '5493415100099', 'atendido');

        $this->assertNull($sembrado->fresh()->configured_ai_mode, 'La demo no usa el modo inicial.');
        $this->assertEquals(1, (int) $sembrado->fresh()->ai_enabled);
    }
}
