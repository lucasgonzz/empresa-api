<?php

namespace Tests\Feature\Whatsapp;

use App\Http\Controllers\Helpers\WhatsappChatHelper;
use App\Jobs\AutoSendWhatsappAiMessageJob;
use App\Jobs\GenerateWhatsappAiReplyJob;
use App\Models\User;
use App\Models\WhatsappBotConfig;
use App\Models\WhatsappChat;
use App\Models\WhatsappChatMessage;
use App\Models\WhatsappErrorEvent;
use App\Models\WhatsappTemplate;
use App\Services\WhatsappAgentScheduler;
use App\Services\WhatsappAiAutoSendScheduler;
use App\Services\WhatsappBotSendService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Monolog\Handler\TestHandler;
use Tests\Feature\AgentesIa\OtorgaAgentesIa;
use Tests\TestCase;

/**
 * Misión errores-whatsapp-resumen — los ENGANCHES: cada punto donde WhatsApp falla y hoy sólo queda una línea en el log.
 *
 * Origen: Ferretotal (15/12/2026) tuvo 261 entrantes sin guardar durante dos semanas y nadie lo supo, porque
 * `WhatsappBotController::receive()` captura la excepción, la loguea y contesta 200 a Kapso. Esta misión suma un
 * registro (`whatsapp_error_events`, vía `WhatsappErrorEventHelper::registrar()`) que alimenta el grupo «Errores» del
 * Resumen de WhatsApp. Este archivo prueba, punto por punto, que la falla DEJA la fila de error y que NADA de lo que ya
 * hacía el sistema cambia (mismo código HTTP, mismo relanzamiento, mismas filas de mensajes).
 *
 * Puntos cubiertos (PLAN §1/§2.1): a1/a2 (entrante no guardado, CA1), a3 (saliente no guardado, CA5), b1 (el service de
 * envío, CA6), b2 (CA7), c (entrega fallida, CA8), d1/d2/d3 (el agente y sus jobs, CA9), e1/e2 (conexión, CA10), f
 * (adjunto, CA11), y las exclusiones a propósito (simulación y demostración, CA6/CA12). CA2 y CA4 (el registro nunca
 * rompe; sin secretos) también viven acá porque se prueban pasando por el flujo real.
 *
 * 🔴 `Queue::fake()` en todos los casos y NINGUNA llamada real: `Http::fake()` por método (en Laravel 8 los stubs se
 * acumulan) y las claves de IA en null salvo donde el caso las necesita.
 * 🔴 PHP 7.4: sin `?->`, `match`, `str_contains`, argumentos nombrados.
 */
class Errores_enganches_Test extends TestCase
{
    use DatabaseTransactions;
    use OtorgaAgentesIa;

    /** Teléfono del cliente final del caso real de Ferretotal. */
    const PHONE = '5493416017501';

    /** Secreto con el que se firma el webhook. */
    const SECRETO = 'secreto-errores-175b';

    /** Clave de Kapso de la configuración de prueba (tiene que NO aparecer jamás en una fila de error). */
    const CLAVE_KAPSO = 'KAPSO-CLAVE-LARGA-175';

    /** `phone_number_id` propio: así el webhook resuelve SIEMPRE esta configuración y no otra de la base. */
    const PHONE_NUMBER_ID = '5491100000175';

    /** @var User */
    protected $comercio;

    /** @var WhatsappBotConfig */
    protected $config;

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.deepseek.api_key' => null]);
        config(['services.openai.api_key' => null]);
        // WhatsappChatUpdated es ShouldBroadcastNow: sin esto los tests pegan en Pusher de verdad.
        config(['broadcasting.default' => 'null']);

        Queue::fake();
        // Los adjuntos van al disco `local`: se fakea para no dejar archivos en el storage del worktree.
        Storage::fake('local');

        $this->comercio = User::create([
            'name'         => 'Comercio errores enganches',
            'company_name' => 'Ferreteria errores enganches',
            'email'        => 'errores-enganches-' . uniqid() . '@test.local',
            'password'     => Hash::make('secret'),
        ]);

        $this->otorgar_agentes_ia($this->comercio);

        $this->config = WhatsappBotConfig::create([
            'user_id'            => $this->comercio->id,
            'kapso_api_key'      => self::CLAVE_KAPSO,
            'phone_number_id'    => self::PHONE_NUMBER_ID,
            'webhook_secret'     => self::SECRETO,
            'is_active'          => true,
            // El agente apagado: acá se mide el registro de errores, no la respuesta del agente.
            'ai_enabled_default' => false,
        ]);
    }

    protected function tearDown(): void
    {
        // Saca los listeners de falla simulada para que no se filtren a otros tests del mismo proceso.
        WhatsappChatMessage::flushEventListeners();
        WhatsappChat::flushEventListeners();
        if (class_exists(WhatsappErrorEvent::class)) {
            WhatsappErrorEvent::flushEventListeners();
        }

        parent::tearDown();
    }

    // ───────────────────────────────── helpers ─────────────────────────────────

    /**
     * Un wamid del largo pedido, con la forma de los de Meta (`wamid.` + base64).
     *
     * @param  int  $largo
     * @return string
     */
    protected function wamid($largo)
    {
        return substr('wamid.' . str_repeat('HBgNNTQ5MzQxNjAxNTU1NRUCABIYFjNFQjBDMDk4', 12), 0, $largo);
    }

    /**
     * Postea al webhook público firmando el cuerpo con HMAC-SHA256, igual que Kapso. Le agrega `phone_number_id` para
     * que resuelva esta configuración aunque la base tenga otras.
     *
     * @param  array        $payload
     * @param  string|null  $secreto  null = el secreto real.
     * @return \Illuminate\Testing\TestResponse
     */
    protected function postear(array $payload, $secreto = null)
    {
        $payload = array_merge(['phone_number_id' => self::PHONE_NUMBER_ID], $payload);
        $firma = hash_hmac('sha256', json_encode($payload), $secreto === null ? self::SECRETO : $secreto);

        return $this->postJson('api/whatsapp-bot/webhook', $payload, ['X-Kapso-Signature' => $firma]);
    }

    /**
     * Payload de un entrante de texto de Kapso.
     *
     * @param  string  $wamid
     * @param  string  $texto
     * @return array
     */
    protected function entrante($wamid, $texto = 'hola, ¿tenés martillos?')
    {
        return ['message' => [
            'id'   => $wamid,
            'from' => self::PHONE,
            'type' => 'text',
            'text' => ['body' => $texto],
        ]];
    }

    /**
     * Las filas de error del comercio de prueba, más viejas primero; opcionalmente de un solo tipo.
     *
     * @param  string|null  $tipo
     * @return \Illuminate\Database\Eloquent\Collection
     */
    protected function errores($tipo = null)
    {
        $consulta = WhatsappErrorEvent::where('user_id', $this->comercio->id)->orderBy('id');
        if (! is_null($tipo)) {
            $consulta->where('type', $tipo);
        }

        return $consulta->get();
    }

    /**
     * Fuerza que guardar un mensaje de WhatsApp con wamid de 191 caracteres falle, tal como falla el INSERT del caso
     * real (Ferretotal): `wamid.largo` ya se recorta a 191 antes del INSERT, así que es lo que le llega al listener.
     *
     * @return void
     */
    protected function forzar_falla_de_wamid_largo()
    {
        WhatsappChatMessage::creating(function ($mensaje) {
            if (strlen((string) $mensaje->wa_message_id) >= 191) {
                throw new \RuntimeException("SQLSTATE[22001]: String data, right truncated: 1406 Data too long for column 'wa_message_id'");
            }
        });
    }

    /**
     * Un chat del comercio con la ventana de 24 h abierta y un entrante sin responder.
     *
     * @param  string  $phone
     * @return WhatsappChat
     */
    protected function chat_con_entrante($phone = self::PHONE)
    {
        $chat = WhatsappChat::create([
            'user_id'         => $this->comercio->id,
            'phone'           => $phone,
            'ai_enabled'      => true,
            'unread_count'    => 1,
            'last_message_at' => now(),
            'last_inbound_at' => now(),
        ]);

        WhatsappChatMessage::create([
            'whatsapp_chat_id' => $chat->id,
            'direction'        => 'in',
            'source'           => 'cliente',
            'body'             => 'hola, ¿tenés tornillos?',
        ]);

        return $chat;
    }

    // ───────────────────────── CA1 / CA2: el entrante que no se guarda ─────────────────────────

    /**
     * 🔴 CA1 — EL CASO REAL (Ferretotal). Un POST firmado con un `message.id` de 250 caracteres, con el INSERT del
     * mensaje forzado a fallar (lo que le llega al INSERT tras el recorte a 191): Kapso recibe 200 `{ok:true}` como
     * siempre, no queda el chat a medias y queda UNA fila `mensaje_no_guardado` con todo lo que hace falta para
     * enterarse. Un segundo POST igual (otro wamid) suma una ocurrencia a la MISMA fila: a1 no duplica lo que ya
     * registró a2.
     *
     * @group whatsapp
     * @test
     */
    public function un_entrante_que_no_se_guarda_deja_un_error_y_kapso_recibe_200()
    {
        $this->forzar_falla_de_wamid_largo();

        $this->postear($this->entrante($this->wamid(250)))
            ->assertStatus(200)
            ->assertExactJson(['ok' => true]);

        $this->assertSame(0, WhatsappChat::where('user_id', $this->comercio->id)->count(), 'El chat no queda a medias.');

        $filas = $this->errores();
        $this->assertCount(1, $filas, 'Una sola fila de error: a1 no duplica lo que ya registró a2.');

        $fila = $filas[0];
        $this->assertSame((int) $this->comercio->id, (int) $fila->user_id);
        $this->assertSame('mensaje_no_guardado', $fila->type);
        $this->assertSame(self::PHONE, $fila->phone);
        $this->assertSame(1, (int) $fila->occurrences);
        $this->assertSame('in', $fila->context['direction']);
        $this->assertEquals(191, $fila->context['wamid_length'], 'El largo es el del wamid ya recortado, el que llegó al INSERT.');
        $this->assertStringContainsString('SQLSTATE[22001]', (string) $fila->message);
        $this->assertNull($fila->seen_at);
        $this->assertNull($fila->resolved_at);

        // Un segundo entrante igual, con otro wamid de 250: misma fila, dos ocurrencias.
        $this->postear($this->entrante($this->wamid(250) . 'OTRO'))
            ->assertStatus(200)
            ->assertExactJson(['ok' => true]);

        $filas = $this->errores();
        $this->assertCount(1, $filas, 'No son dos filas: se agrupan.');
        $this->assertSame(2, (int) $filas[0]->occurrences);
    }

    /**
     * a1. Si lo que falla no es el INSERT del mensaje sino ANTES (acá, crear el chat), la excepción cae en el catch
     * general de `receive()`, que registra `mensaje_no_guardado` con el teléfono de `message.from` y el evento. Sigue
     * contestando 200.
     *
     * @group whatsapp
     * @test
     */
    public function un_chat_que_no_se_puede_crear_cae_en_el_catch_general_como_no_guardado()
    {
        WhatsappChat::creating(function () {
            throw new \RuntimeException('falla simulada al crear el chat');
        });

        $this->postear($this->entrante('wamid.CORTO175'))
            ->assertStatus(200)
            ->assertExactJson(['ok' => true]);

        $filas = $this->errores('mensaje_no_guardado');
        $this->assertCount(1, $filas);
        $this->assertSame(self::PHONE, $filas[0]->phone);
        $this->assertSame('whatsapp.message.received', $filas[0]->context['event']);
        $this->assertStringContainsString('falla simulada al crear el chat', (string) $filas[0]->message);
    }

    /**
     * 🔴 CA2. El registro NUNCA rompe: con `WhatsappErrorEvent::creating` lanzando, el mismo POST de CA1 sigue dando 200
     * `{ok:true}` y el error del propio registro queda en el log (`WhatsappErrorEventHelper: …`).
     *
     * @group whatsapp
     * @test
     */
    public function si_falla_el_registro_el_webhook_sigue_igual()
    {
        // El canal `daily` va a un handler en memoria para poder leer lo que se loguea (mismo patrón que
        // EmbeddingsCorteCredencialTest).
        $handler = new TestHandler();
        Log::extend('captura_errores_175b', function () use ($handler) {
            return new \Monolog\Logger('captura', [$handler]);
        });
        config(['logging.default' => 'daily', 'logging.channels.daily' => ['driver' => 'captura_errores_175b']]);
        Log::forgetChannel('daily');
        Log::forgetChannel('stack');

        $this->forzar_falla_de_wamid_largo();
        WhatsappErrorEvent::creating(function () {
            throw new \RuntimeException('falla simulada al guardar el error');
        });

        $this->postear($this->entrante($this->wamid(250)))
            ->assertStatus(200)
            ->assertExactJson(['ok' => true]);

        WhatsappErrorEvent::flushEventListeners();
        $this->assertCount(0, $this->errores(), 'No se pudo guardar la fila de error, y no hay otra.');

        $lineas = [];
        foreach ($handler->getRecords() as $registro) {
            $lineas[] = (string) $registro['message'];
        }
        $this->assertNotEmpty(
            array_filter($lineas, function ($linea) {
                return strpos($linea, 'WhatsappErrorEventHelper') !== false;
            }),
            'El error del registro tiene que quedar en el log. Líneas: ' . json_encode($lineas)
        );
    }

    /**
     * 🔴 CA2 (lado sano). Con el INSERT sano el entrante se guarda como siempre y NO hay fila de error.
     *
     * @group whatsapp
     * @test
     */
    public function un_entrante_sano_no_registra_error()
    {
        $this->postear($this->entrante('wamid.SANO175'))
            ->assertStatus(200)
            ->assertExactJson(['ok' => true]);

        $chat = WhatsappChat::where('user_id', $this->comercio->id)->where('phone', self::PHONE)->first();
        $this->assertNotNull($chat, 'El chat se creó.');
        $this->assertSame(1, WhatsappChatMessage::where('whatsapp_chat_id', $chat->id)->count(), 'El mensaje se guardó.');
        $this->assertCount(0, $this->errores(), 'Sin falla no hay fila de error.');
    }

    // ───────────────────────── CA4: sin secretos ─────────────────────────

    /**
     * 🔴 CA4. Después de un envío fallido, ni `kapso_api_key` ni `webhook_secret` de la configuración (ni el cuerpo que
     * devolvió Kapso, que acá trae la clave) aparecen en NINGUNA columna de las filas de error.
     *
     * @group whatsapp
     * @test
     */
    public function un_envio_fallido_no_guarda_secretos()
    {
        Http::fake([
            'api.kapso.ai/*' => Http::response(['error' => 'token inválido ' . self::CLAVE_KAPSO . ' secret ' . self::SECRETO], 500),
        ]);

        $this->assertNull((new WhatsappBotSendService())->send_text(self::PHONE, 'hola', $this->config));

        $filas = $this->errores();
        $this->assertGreaterThanOrEqual(1, $filas->count(), 'El envío fallido tiene que dejar fila.');

        $crudo = json_encode($filas->map(function ($fila) {
            return $fila->getAttributes();
        })->all());
        $this->assertStringNotContainsString(self::CLAVE_KAPSO, $crudo, 'La clave de Kapso no se guarda.');
        $this->assertStringNotContainsString(self::SECRETO, $crudo, 'El secreto del webhook no se guarda.');
    }

    // ───────────────────────── CA5: el saliente que no se guarda ─────────────────────────

    /**
     * 🔴 CA5. `store_outbound_manual_message` con el `create` forzado a fallar RELANZA la misma excepción (como hoy) y
     * deja la fila `mensaje_no_guardado` con `direction = out` y el chat.
     *
     * @group whatsapp
     * @test
     */
    public function un_saliente_que_no_se_guarda_relanza_y_registra()
    {
        $chat = WhatsappChat::create([
            'user_id'      => $this->comercio->id,
            'phone'        => self::PHONE,
            'unread_count' => 0,
        ]);

        WhatsappChatMessage::creating(function () {
            throw new \RuntimeException('falla simulada al guardar el saliente');
        });

        $capturada = null;
        try {
            WhatsappChatHelper::store_outbound_manual_message($chat, 'Te lo mando hoy', 'wamid.SALIENTE175', $this->comercio->id);
        } catch (\Throwable $e) {
            $capturada = $e;
        }

        $this->assertNotNull($capturada, 'La excepción se relanza: el endpoint sigue viendo el mismo error.');
        $this->assertSame('falla simulada al guardar el saliente', $capturada->getMessage());

        $filas = $this->errores('mensaje_no_guardado');
        $this->assertCount(1, $filas);
        $this->assertSame((int) $chat->id, (int) $filas[0]->whatsapp_chat_id);
        $this->assertSame(self::PHONE, $filas[0]->phone);
        $this->assertSame('out', $filas[0]->context['direction']);
        $this->assertStringContainsString('falla simulada al guardar el saliente', (string) $filas[0]->message);
    }

    // ───────────────────────── CA6: el embudo de envío ─────────────────────────

    /**
     * 🔴 CA6. Con Kapso en 500, `send_text`, `send_template` y `send_image` siguen devolviendo null y dejan una fila
     * `envio_fallido` cada uno, con el canal (`texto`/`plantilla`/`imagen`) y el `http_status` 500. Se usa un teléfono
     * distinto por canal para que la agrupación no los junte en una sola fila.
     *
     * @group whatsapp
     * @test
     */
    public function kapso_en_500_registra_envio_fallido_por_canal()
    {
        Http::fake([
            'api.kapso.ai/*' => Http::response(['error' => 'boom'], 500),
        ]);

        $servicio = new WhatsappBotSendService();
        $plantilla = WhatsappTemplate::create([
            'user_id'            => $this->comercio->id,
            'name'               => 'Comprobante de compra',
            'meta_template_name' => 'cc_cli_comprobante_175',
            'category'           => 'utility',
            'language'           => 'es_AR',
            'body_preview'       => 'Hola {{1}}, tu comprobante {{2}} de {{3}}.',
            'variables'          => ['Nombre', 'Comprobante', 'Negocio'],
            'status'             => 'aprobada',
            'is_system'          => true,
        ]);

        $this->assertNull($servicio->send_text('5493416017511', 'hola', $this->config));
        $this->assertNull($servicio->send_template('5493416017512', $plantilla, ['Juan', 'F-1', 'Ferre'], $this->config));
        $this->assertNull($servicio->send_image('5493416017513', ['link' => 'https://fotos-de-prueba.test/a.jpg'], 'mirá', $this->config));

        $filas = $this->errores('envio_fallido');
        $this->assertCount(3, $filas, 'Una fila por teléfono/canal.');

        $por_telefono = [];
        foreach ($filas as $fila) {
            $por_telefono[$fila->phone] = $fila;
        }

        $this->assertSame('texto', $por_telefono['5493416017511']->context['canal']);
        $this->assertSame('plantilla', $por_telefono['5493416017512']->context['canal']);
        $this->assertSame('imagen', $por_telefono['5493416017513']->context['canal']);
        foreach ($por_telefono as $fila) {
            $this->assertEquals(500, $fila->context['http_status']);
            $this->assertSame((int) $this->comercio->id, (int) $fila->user_id);
        }
    }

    /**
     * 🔴 CA6. Un número inválido (`'abc'`) sigue devolviendo null y deja una fila con el motivo.
     *
     * @group whatsapp
     * @test
     */
    public function numero_invalido_registra()
    {
        Http::fake(['*' => Http::response([], 200)]);

        $this->assertNull((new WhatsappBotSendService())->send_text('abc', 'hola', $this->config));

        $filas = $this->errores('envio_fallido');
        $this->assertCount(1, $filas);
        $this->assertSame('texto', $filas[0]->context['canal']);
        $this->assertNotEmpty($filas[0]->context['motivo'], 'La fila dice por qué (número destino inválido).');
        Http::assertNothingSent();
    }

    /**
     * 🔴 CA6. Los frenos a propósito NO son errores: en modo demostración (`envio_simulado`) el envío devuelve un id
     * ficticio, y con el chat en simulación (el último entrante lo inyectó `simulate-inbound`) el texto libre no sale.
     * Ninguno de los dos deja fila.
     *
     * @group whatsapp
     * @test
     */
    public function demostracion_y_simulacion_no_registran()
    {
        Http::fake(['*' => Http::response(['error' => 'no debería llamarse'], 500)]);

        // Chat en simulación (configuración normal): el freno devuelve null sin salir a Kapso.
        WhatsappChat::create([
            'user_id'                 => $this->comercio->id,
            'phone'                   => self::PHONE,
            'unread_count'            => 0,
            'last_inbound_simulated'  => 1,
            'last_inbound_at'         => now(),
        ]);
        $this->assertNull((new WhatsappBotSendService())->send_text(self::PHONE, 'hola', $this->config));
        $this->assertCount(0, $this->errores(), 'El freno por simulación no es un error.');

        // Modo demostración: el envío «sale» con un id ficticio.
        $this->config->envio_simulado = true;
        $this->config->save();
        $id = (new WhatsappBotSendService())->send_text('5493416017514', 'hola', $this->config->fresh());
        $this->assertNotNull($id);
        $this->assertTrue(WhatsappBotSendService::es_id_simulado($id));
        $this->assertCount(0, $this->errores(), 'El modo demostración no es un error.');

        Http::assertNothingSent();
    }

    // ───────────────────────── CA7: la respuesta del agente ─────────────────────────

    /**
     * 🔴 CA7. `send_pending_ai_message` con Kapso en 500: la fila queda `a_confirmar` / `fallido` como hoy y hay UNA sola
     * fila `envio_fallido` con una ocurrencia: el aviso de b1 (el service) y el de b2 (el helper) no se duplican.
     *
     * @group whatsapp
     * @test
     */
    public function la_respuesta_del_agente_que_falla_registra_una_sola_vez()
    {
        Http::fake(['api.kapso.ai/*' => Http::response(['error' => 'boom'], 500)]);

        $chat = $this->chat_con_entrante();
        $mensaje = WhatsappChatHelper::store_pending_ai_message($chat, 'Sí, tenemos tornillos de varios tamaños.');

        $resultado = WhatsappChatHelper::send_pending_ai_message($mensaje, $chat, $this->config);

        $this->assertSame(WhatsappChatHelper::ENVIO_FALLIDO, $resultado);
        $mensaje = $mensaje->fresh();
        $this->assertSame('a_confirmar', $mensaje->ai_status);
        $this->assertSame('fallido', $mensaje->delivery_status);

        $filas = $this->errores('envio_fallido');
        $this->assertCount(1, $filas);
        $this->assertSame(1, (int) $filas[0]->occurrences, 'Un solo aviso por intento fallido.');
        $this->assertSame(self::PHONE, $filas[0]->phone);
    }

    // ───────────────────────── CA8: la entrega que WhatsApp rechaza ─────────────────────────

    /**
     * 🔴 CA8. Un evento `whatsapp.message.failed` firmado para un saliente `pendiente` lo pasa a `fallido` como hoy y
     * deja una fila `entrega_fallida` con el motivo de Meta y el chat. Un `failed` repetido no suma (el rango ya lo
     * descarta).
     *
     * @group whatsapp
     * @test
     */
    public function un_failed_de_meta_registra_entrega_fallida()
    {
        $chat = $this->chat_con_entrante();
        $saliente = WhatsappChatMessage::create([
            'whatsapp_chat_id' => $chat->id,
            'direction'        => 'out',
            'source'           => 'manual',
            'body'             => 'Te lo mando hoy',
            'wa_message_id'    => 'wamid.F175FALLA',
            'delivery_status'  => 'pendiente',
        ]);

        $evento = [
            'event'   => 'whatsapp.message.failed',
            'message' => [
                'id'     => 'wamid.F175FALLA',
                'errors' => [['code' => 131047, 'title' => 'Re-engagement message', 'message' => 'Pasaron más de 24 horas desde la última respuesta']],
            ],
        ];

        $this->postear($evento)->assertStatus(200)->assertExactJson(['ok' => true]);

        $this->assertSame('fallido', $saliente->fresh()->delivery_status, 'El estado cambia como siempre.');

        $filas = $this->errores('entrega_fallida');
        $this->assertCount(1, $filas);
        $this->assertSame((int) $chat->id, (int) $filas[0]->whatsapp_chat_id);
        $this->assertStringContainsString('131047', (string) $filas[0]->message);
        $this->assertStringContainsString('Pasaron más de 24 horas', (string) $filas[0]->message);

        // El mismo `failed` otra vez: el estado ya es fallido, no se suma nada.
        $this->postear($evento)->assertStatus(200);
        $filas = $this->errores('entrega_fallida');
        $this->assertCount(1, $filas);
        $this->assertSame(1, (int) $filas[0]->occurrences);
    }

    // ───────────────────────── CA9: el agente y sus jobs ─────────────────────────

    /**
     * 🔴 CA9. `GenerateWhatsappAiReplyJob::handle` con el proveedor de IA en 500: no persiste ninguna respuesta (como
     * hoy) y deja una fila `agente_fallo` con `context.motivo = error_api` y el chat.
     *
     * @group whatsapp
     * @test
     */
    public function el_agente_sin_respuesta_por_error_api_registra()
    {
        config(['services.deepseek.api_key' => 'clave-de-prueba']);
        Http::fake([
            'api.deepseek.com/*' => Http::response(['error' => 'boom'], 500),
            // Embeddings de OpenAI con un vector válido: la búsqueda de artículos no debe fallar antes de llegar al 500 del proveedor.
            'api.openai.com/v1/embeddings' => Http::response(['data' => [['embedding' => [0.1, 0.2, 0.3]]], 'usage' => ['prompt_tokens' => 1]], 200),
            '*'                  => Http::response([], 200),
        ]);

        $chat = $this->chat_con_entrante();
        // Token de debounce vigente (1): el scheduler lo bumpea sin encolar nada.
        (new WhatsappAgentScheduler())->cancel((int) $chat->id);

        (new GenerateWhatsappAiReplyJob((int) $chat->id, 1))->handle(app(WhatsappAgentScheduler::class));

        $this->assertSame(0, WhatsappChatMessage::where('whatsapp_chat_id', $chat->id)->where('direction', 'out')->count(), 'No se persiste respuesta.');

        $filas = $this->errores('agente_fallo');
        $this->assertCount(1, $filas);
        $this->assertSame('error_api', $filas[0]->context['motivo']);
        $this->assertSame((int) $chat->id, (int) $filas[0]->whatsapp_chat_id);
    }

    /**
     * 🔴 CA9. Sin historial que contestar (la ventana abierta pero ningún mensaje del cliente sin responder) el job se
     * abstiene como siempre y NO registra nada: no es una falla técnica.
     *
     * @group whatsapp
     * @test
     */
    public function sin_historial_no_registra()
    {
        config(['services.deepseek.api_key' => 'clave-de-prueba']);
        Http::fake([
            'api.deepseek.com/*' => Http::response(['error' => 'boom'], 500),
            '*'                  => Http::response([], 200),
        ]);

        // Chat con la ventana abierta pero sin un solo mensaje.
        $chat = WhatsappChat::create([
            'user_id'         => $this->comercio->id,
            'phone'           => self::PHONE,
            'ai_enabled'      => true,
            'last_message_at' => now(),
            'last_inbound_at' => now(),
        ]);
        (new WhatsappAgentScheduler())->cancel((int) $chat->id);

        (new GenerateWhatsappAiReplyJob((int) $chat->id, 1))->handle(app(WhatsappAgentScheduler::class));

        $this->assertCount(0, $this->errores(), 'Sin nada que contestar no hay error que informar.');
        Http::assertNothingSent();
    }

    /**
     * d2. Si el job del agente se cae con una excepción (hoy sólo la loguea), queda una fila `agente_fallo` con
     * `context.job = generar`. La excepción se fuerza en la PRIMERA lectura del chat y se apaga sola, para que el
     * propio registro pueda leer el chat.
     *
     * @group whatsapp
     * @test
     */
    public function el_job_del_agente_que_se_cae_registra()
    {
        $chat = $this->chat_con_entrante();
        (new WhatsappAgentScheduler())->cancel((int) $chat->id);

        $lecturas = 0;
        WhatsappChat::retrieved(function () use (&$lecturas) {
            $lecturas++;
            if ($lecturas === 1) {
                throw new \RuntimeException('falla simulada del job del agente');
            }
        });

        // No relanza: el job sigue sin declarar `$tries`.
        (new GenerateWhatsappAiReplyJob((int) $chat->id, 1))->handle(app(WhatsappAgentScheduler::class));

        $filas = $this->errores('agente_fallo');
        $this->assertCount(1, $filas);
        $this->assertSame('generar', $filas[0]->context['job']);
        $this->assertSame((int) $chat->id, (int) $filas[0]->whatsapp_chat_id);
        $this->assertStringContainsString('falla simulada del job del agente', (string) $filas[0]->message);
    }

    /**
     * d3. Si el job de auto-envío se cae con una excepción (hoy sólo la loguea), queda una fila `envio_fallido` con
     * `context.job = auto_envio`, resuelta por el id del mensaje.
     *
     * @group whatsapp
     * @test
     */
    public function el_auto_envio_que_se_cae_registra()
    {
        $chat = $this->chat_con_entrante();
        $mensaje = WhatsappChatHelper::store_pending_ai_message($chat, 'Respuesta lista para salir');
        // Token vigente del auto-envío (1), como lo deja el scheduler al programar.
        DB::table('whatsapp_chat_messages')->where('id', $mensaje->id)->update(['ai_auto_send_token' => 1]);

        $lecturas = 0;
        WhatsappChatMessage::retrieved(function () use (&$lecturas) {
            $lecturas++;
            if ($lecturas === 1) {
                throw new \RuntimeException('falla simulada del auto-envío');
            }
        });

        (new AutoSendWhatsappAiMessageJob((int) $mensaje->id, 1))->handle(app(WhatsappAiAutoSendScheduler::class));

        $filas = $this->errores('envio_fallido');
        $this->assertCount(1, $filas);
        $this->assertSame('auto_envio', $filas[0]->context['job']);
        $this->assertSame((int) $chat->id, (int) $filas[0]->whatsapp_chat_id);
        $this->assertStringContainsString('falla simulada del auto-envío', (string) $filas[0]->message);
    }

    // ───────────────────────── CA10: la conexión ─────────────────────────

    /**
     * 🔴 CA10 (e1). Una conexión sin `webhook_secret` sigue contestando 200 (descarta el evento) y deja una fila
     * `conexion_webhook`.
     *
     * @group whatsapp
     * @test
     */
    public function sin_webhook_secret_registra()
    {
        WhatsappBotConfig::where('id', $this->config->id)->update(['webhook_secret' => '']);

        $this->postear($this->entrante('wamid.SINSECRETO175'))
            ->assertStatus(200)
            ->assertExactJson(['ok' => true]);

        $filas = $this->errores('conexion_webhook');
        $this->assertCount(1, $filas);
        $this->assertSame((int) $this->comercio->id, (int) $filas[0]->user_id);
        $this->assertSame(0, WhatsappChat::where('user_id', $this->comercio->id)->count(), 'El evento se descartó como siempre.');
    }

    /**
     * 🔴 CA10 (e2). Una firma inválida sigue contestando 401 y deja una fila `conexion_webhook`; cinco seguidas son UNA
     * fila con cinco ocurrencias.
     *
     * @group whatsapp
     * @test
     */
    public function firma_invalida_registra_y_agrupa()
    {
        $this->postear($this->entrante('wamid.FIRMA175'), 'otro-secreto')->assertStatus(401);

        $filas = $this->errores('conexion_webhook');
        $this->assertCount(1, $filas);
        $this->assertSame((int) $this->comercio->id, (int) $filas[0]->user_id);

        for ($i = 0; $i < 4; $i++) {
            $this->postear($this->entrante('wamid.FIRMA175' . $i), 'otro-secreto')->assertStatus(401);
        }

        $filas = $this->errores('conexion_webhook');
        $this->assertCount(1, $filas, 'Cinco firmas inválidas son una sola fila.');
        $this->assertSame(5, (int) $filas[0]->occurrences);
    }

    /**
     * a1 (rama «no es un entrante»). Si lo que explota es un evento que no es un mensaje recibido (acá, un estado de
     * entrega) la falla queda como `conexion_webhook`, y el webhook contesta 200.
     *
     * @group whatsapp
     * @test
     */
    public function una_falla_en_un_evento_que_no_es_un_entrante_cae_como_conexion()
    {
        $chat = $this->chat_con_entrante();
        WhatsappChatMessage::create([
            'whatsapp_chat_id' => $chat->id,
            'direction'        => 'out',
            'source'           => 'manual',
            'body'             => 'hola',
            'wa_message_id'    => 'wamid.EVENTO175',
            'delivery_status'  => 'pendiente',
        ]);

        $lecturas = 0;
        WhatsappChatMessage::retrieved(function () use (&$lecturas) {
            $lecturas++;
            if ($lecturas === 1) {
                throw new \RuntimeException('falla simulada procesando un estado');
            }
        });

        $this->postear(['event' => 'whatsapp.message.delivered', 'message' => ['id' => 'wamid.EVENTO175']])
            ->assertStatus(200)
            ->assertExactJson(['ok' => true]);

        $filas = $this->errores('conexion_webhook');
        $this->assertCount(1, $filas);
        $this->assertSame('whatsapp.message.delivered', $filas[0]->context['event']);
        $this->assertCount(0, $this->errores('mensaje_no_guardado'));
    }

    // ───────────────────────── CA11: el adjunto ─────────────────────────

    /**
     * 🔴 CA11. Un entrante con imagen cuya descarga responde 404 se guarda sin archivo (como hoy) y deja una fila
     * `adjunto_no_descargado` con el chat.
     *
     * @group whatsapp
     * @test
     */
    public function adjunto_que_no_baja_registra()
    {
        // Un solo Http::fake por método: la CDN del adjunto y el proxy de Kapso responden 404.
        Http::fake([
            'cdn-errores-175.test/*' => Http::response('', 404),
            '*'                      => Http::response([], 404),
        ]);

        $this->postear(['message' => [
            'id'    => 'wamid.IMAGEN175',
            'from'  => self::PHONE,
            'type'  => 'image',
            'image' => ['id' => 'media-175', 'mime_type' => 'image/jpeg'],
            'kapso' => ['media_url' => 'https://cdn-errores-175.test/foto.bin'],
        ]])->assertStatus(200)->assertExactJson(['ok' => true]);

        $chat = WhatsappChat::where('user_id', $this->comercio->id)->where('phone', self::PHONE)->first();
        $this->assertNotNull($chat);
        $mensaje = WhatsappChatMessage::where('whatsapp_chat_id', $chat->id)->first();
        $this->assertNotNull($mensaje, 'El mensaje se guarda igual.');
        $this->assertSame('image', $mensaje->media_type);
        $this->assertEmpty($mensaje->media_path, 'Sin archivo.');

        $filas = $this->errores('adjunto_no_descargado');
        $this->assertCount(1, $filas);
        $this->assertSame((int) $chat->id, (int) $filas[0]->whatsapp_chat_id);
        $this->assertSame((int) $this->comercio->id, (int) $filas[0]->user_id);
    }

    // ───────────────────────── CA12: lo simulado no es un error ─────────────────────────

    /**
     * 🔴 CA12. `simulate_inbound` con el INSERT forzado a fallar NO deja fila de error: lo simulado lo dispara el dueño
     * a mano, no es un problema del canal.
     *
     * @group whatsapp
     * @test
     */
    public function simulado_que_falla_no_registra()
    {
        $this->config->chat_simulation_enabled = true;
        $this->config->save();

        WhatsappChatMessage::creating(function () {
            throw new \RuntimeException('falla simulada al guardar el entrante simulado');
        });

        $this->actingAs($this->comercio, 'web');
        $this->postJson('api/whatsapp-bot/simulate-inbound', ['phone' => '3416017501', 'body' => 'hola, ¿tenés tornillos?']);

        $chat = WhatsappChat::where('user_id', $this->comercio->id)->first();
        $this->assertTrue(
            is_null($chat) || WhatsappChatMessage::where('whatsapp_chat_id', $chat->id)->count() === 0,
            'El INSERT forzado tiene que haber fallado: no queda mensaje guardado.'
        );
        $this->assertCount(0, $this->errores(), 'Lo simulado no se informa como error.');
    }
}
