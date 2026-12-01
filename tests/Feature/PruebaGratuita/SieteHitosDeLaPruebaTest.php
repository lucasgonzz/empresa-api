<?php

namespace Tests\Feature\PruebaGratuita;

use App\Events\ChatIaMensajeActualizado;
use App\Http\Controllers\Helpers\CreditAccountHelper;
use App\Http\Controllers\Helpers\DemoTrackingConfigHelper;
use App\Http\Controllers\Helpers\PruebaHelper;
use App\Http\Controllers\Helpers\asistente_ia\ConfianzaDelAgenteIaHelper;
use App\Jobs\ResponderMensajeChatIaJob;
use App\Jobs\RunProviderOrderScanJob;
use App\Models\AiConversation;
use App\Models\AiMessage;
use App\Models\AiMessageAction;
use App\Models\Brand;
use App\Models\CurrentAcountPaymentMethod;
use App\Models\DemoEvento;
use App\Models\Pending;
use App\Models\ProviderOrder;
use App\Models\ProviderOrderScan;
use App\Models\ProviderOrderScanImage;
use App\Models\PruebaHito;
use App\Models\User;
use App\Services\AsistenteIa\AsistenteIaService;
use Database\Seeders\testing\TestingFerreteriaSeeder;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Tests\EmpresaTestCase;
use Tests\Feature\AgentesIa\OtorgaAgentesIa;

/**
 * Misión seguimiento-implementacion-contextual (1/12/2026), parte empresa-api: los hitos de la prueba que
 * el admin usa para saber en qué punto del flujo está cada negocio (CA30 a CA32 del plan).
 *
 * Lo que se fija, hito por hito, con un caso «emite» y otro «no emite»:
 *
 *  - CA30 `prueba.pago_cc`: sólo el cobro a un CLIENTE (`model_name === 'client'`); el pago a un proveedor
 *    no cuenta, porque no es lo que el flujo del admin quiere medir.
 *  - CA31 `prueba.agente`: una consulta EFECTIVA al agente (el turno llegó a `listo` sin error, pasó la
 *    guarda de la extensión `agentes_ia`), con `datos.canal` = `sistema` | `whatsapp`. Un turno con error,
 *    cortado o de un dueño sin la extensión no cuenta.
 *  - CA32 `prueba.agente_trabajo` (tipo NUEVO): el agente HIZO un trabajo: una tarjeta de acción
 *    CONFIRMADA sin error (de una o de dos etapas) o un escaneo de factura `listo` pedido desde una
 *    conversación (`ai_conversation_id`). Nunca por la solicitud (tarjeta propuesta, escaneo
 *    pendiente/procesando/error), único por dueño y tipo, sin métricas espejo.
 *
 * La regresión de `articulo_creado`, `articulo_actualizado`, `venta` y `venta_cc` está en
 * `HitosDeVentaCcYArticuloActualizadoTest` y `HitosDePruebaTest` (siguen verdes, no se tocan).
 *
 * En la suite la cola es `sync` (phpunit.xml): `RegistrarHitoDePruebaJob` corre adentro del request o del
 * job, así que alcanza con mirar `prueba_hitos` y `demo_eventos` después de cada paso.
 *
 * Ninguna prueba sale a la red: Http::fake en todas, con claves inventadas.
 *
 * PHP 7.4: sin match, sin str_contains, sin argumentos nombrados, sin operador nullsafe.
 */
class SieteHitosDeLaPruebaTest extends EmpresaTestCase
{
    use OtorgaAgentesIa;

    const TOKEN = 'token-de-eventos-del-test-de-siete-hitos-3e9a';
    const URL = 'https://admin.test.local/api/demo-eventos';

    /** @var \App\Models\User */
    protected $dueno;

    /** @var array Fotos escritas en disco por los tests de escaneo, para borrarlas al terminar. */
    protected $archivos_creados = [];

    protected function setUp(): void
    {
        parent::setUp();

        // El modo prueba existe sólo con FOR_USER=prueba (lo escribe el script de alta del admin).
        config(['app.FOR_USER' => 'prueba']);

        // Nunca las claves reales del .env.testing: cada test prende la suya.
        config(['services.anthropic.api_key' => null, 'services.deepseek.api_key' => null]);

        PruebaHelper::olvidar_cache();
        DemoTrackingConfigHelper::olvidar_cache();

        Notification::fake();
        Event::fake([ChatIaMensajeActualizado::class]);

        $this->dueno = User::where('email', TestingFerreteriaSeeder::USER_EMAIL)->first();
        config(['app.USER_ID' => $this->dueno->id]);

        // Cauteloso: lo que el agente propone queda en tarjeta, no se ejecuta solo.
        $this->dueno->agente_confianza = ConfianzaDelAgenteIaHelper::CAUTELOSO;
        $this->dueno->save();

        $this->otorgar_agentes_ia($this->dueno);

        $this->prender_la_prueba();
        $this->abrir_el_canal();
    }

    protected function tearDown(): void
    {
        foreach ($this->archivos_creados as $ruta) {
            if (is_file($ruta)) {
                @unlink($ruta);
                @rmdir(dirname($ruta));
            }
        }

        $this->archivos_creados = [];

        PruebaHelper::olvidar_cache();
        DemoTrackingConfigHelper::olvidar_cache();
        parent::tearDown();
    }

    /* ------------------------------------------------------------------ *
     *  Andamiaje común
     * ------------------------------------------------------------------ */

    private function prender_la_prueba()
    {
        PruebaHelper::activar_desde_payload($this->dueno, ['dias' => 7, 'whatsapp_soporte' => '+5493444622139']);
    }

    /**
     * Abre el canal de eventos hacia el admin y deja su respuesta fakeada. Los tests que además fakean la IA
     * llaman a fakes() para no pisar este stub.
     *
     * @return void
     */
    private function abrir_el_canal()
    {
        DemoTrackingConfigHelper::guardar(self::TOKEN, self::URL, null, null);
        DemoTrackingConfigHelper::olvidar_cache();
        Http::fake([self::URL => Http::response(['ok' => true], 200)]);
    }

    /**
     * Http::fake que conserva el stub del canal del admin y suma los de la IA.
     *
     * @param array $stubs
     * @return void
     */
    private function fakes(array $stubs)
    {
        Http::fake(array_merge([self::URL => Http::response(['ok' => true], 200)], $stubs));
    }

    /**
     * @param string $tipo
     * @return int Cuántas veces quedó registrado el hito del dueño (0 o 1: el índice es único).
     */
    private function hitos($tipo)
    {
        return PruebaHito::where('owner_id', $this->dueno->id)->where('tipo', $tipo)->count();
    }

    /**
     * @param string $tipo
     * @return \Illuminate\Database\Eloquent\Collection Los eventos que el admin recibió de ese tipo.
     */
    private function eventos($tipo)
    {
        return DemoEvento::where('nombre', $tipo)->get();
    }

    /* ------------------------------------------------------------------ *
     *  CA30 · prueba.pago_cc sólo de cliente
     * ------------------------------------------------------------------ */

    /**
     * Cuenta corriente en pesos del cliente o del proveedor del fixture.
     *
     * @param string $model_name 'client' | 'provider'
     * @return \App\Models\CreditAccount
     */
    private function cuenta_corriente($model_name)
    {
        $modelo = $model_name === 'client'
            ? \App\Models\Client::where('name', TestingFerreteriaSeeder::CLIENTE_CC)->first()
            : \App\Models\Provider::where('name', TestingFerreteriaSeeder::PROVIDER_BSAS)->first();

        $this->assertNotNull($modelo, 'Falta el ' . $model_name . ' del fixture.');

        CreditAccountHelper::crear_credit_accounts($model_name, $modelo->id);

        return \App\Models\CreditAccount::where('model_name', $model_name)->where('model_id', $modelo->id)->where('moneda_id', 1)->firstOrFail();
    }

    /**
     * `POST api/current-acount/pago` por el endpoint real.
     *
     * @param string $model_name
     * @param float $monto
     * @return int El id del pago.
     */
    private function pagar($model_name, $monto)
    {
        $this->actingAs($this->dueno, 'web');

        $cuenta = $this->cuenta_corriente($model_name);

        $respuesta = $this->postJson('api/current-acount/pago', [
            'credit_account_id' => $cuenta->id,
            'model_name'        => $model_name,
            'model_id'          => $cuenta->model_id,
            'is_provisorio'     => 0,
            'description'       => 'Pago del test de hitos',
            'current_date'      => 1,
            'haber'             => $monto,
            'to_pay'            => null,
            'payment_plan_cuota' => null,
            'current_acount_payment_methods' => [[
                'current_acount_payment_method_id' => CurrentAcountPaymentMethod::where('name', 'Efectivo')->firstOrFail()->id,
                'amount'                           => $monto,
                'moneda_id'                        => 1,
            ]],
        ]);

        $this->assertSame(201, $respuesta->getStatusCode(), 'POST api/current-acount/pago (' . $model_name . '): ' . $respuesta->getContent());

        return (int) $respuesta->json('current_acount.id');
    }

    public function test_pago_cc_solo_de_cliente()
    {
        // (1) Pago a un PROVEEDOR: ni hito ni evento.
        $this->pagar('provider', 500);

        $this->assertSame(0, $this->hitos('prueba.pago_cc'), 'El pago a un proveedor no es el hito pago_cc.');
        $this->assertCount(0, $this->eventos('prueba.pago_cc'));

        // (2) Cobro a un CLIENTE: un hito y un evento con el model_name.
        $pago_id = $this->pagar('client', 300);

        $this->assertSame(1, $this->hitos('prueba.pago_cc'));
        $eventos = $this->eventos('prueba.pago_cc');
        $this->assertCount(1, $eventos);
        $this->assertSame('client', $eventos->first()->datos['model_name']);
        $this->assertSame($pago_id, (int) $eventos->first()->datos['id']);

        // (3) Un segundo cobro de cliente no repite.
        $this->pagar('client', 200);

        $this->assertSame(1, $this->hitos('prueba.pago_cc'));
        $this->assertCount(1, $this->eventos('prueba.pago_cc'));
    }

    public function test_pago_cc_fuera_de_la_prueba_no_registra_nada()
    {
        config(['app.FOR_USER' => null]);
        PruebaHelper::olvidar_cache();

        $this->pagar('client', 300);

        $this->assertSame(0, PruebaHito::where('owner_id', $this->dueno->id)->count());
        $this->assertCount(0, $this->eventos('prueba.pago_cc'));
    }

    /* ------------------------------------------------------------------ *
     *  CA31 · prueba.agente = consulta efectiva, con canal
     * ------------------------------------------------------------------ */

    /**
     * Conversación del dueño con su pregunta y el assistant pendiente.
     *
     * @param string|null $canal null = el panel del sistema.
     * @return \App\Models\AiMessage El assistant pendiente.
     */
    private function turno_pendiente($canal = null)
    {
        $conversation = AiConversation::create([
            'user_id'      => $this->dueno->id,
            'auth_user_id' => $this->dueno->id,
            'origen'       => $canal === AiMessage::CANAL_WHATSAPP ? AiConversation::ORIGEN_WHATSAPP : 'usuario',
        ]);

        $user = [
            'ai_conversation_id' => $conversation->id,
            'rol'                => 'user',
            'contenido'          => '¿Cuánto stock tengo de tornillos?',
            'estado'             => 'listo',
        ];

        $assistant = [
            'ai_conversation_id'   => $conversation->id,
            'rol'                  => 'assistant',
            'estado'               => 'pendiente',
            'acciones_habilitadas' => true,
        ];

        if (!is_null($canal)) {
            $user['canal'] = $canal;
            $assistant['canal'] = $canal;
        }

        AiMessage::create($user);

        return AiMessage::create($assistant);
    }

    /**
     * La IA fakeada contesta bien (turno OK).
     *
     * @return void
     */
    private function ia_que_contesta_bien()
    {
        config(['services.deepseek.api_key' => 'clave-de-prueba-hitos']);

        $this->fakes([
            'api.deepseek.com/*' => Http::response([
                'model'       => 'deepseek-modelo-fake',
                'stop_reason' => 'end_turn',
                'content'     => [['type' => 'text', 'text' => 'Tenés 12 unidades de tornillos.']],
                'usage'       => ['input_tokens' => 500, 'output_tokens' => 30],
            ], 200),
        ]);
    }

    public function test_agente_turno_ok_sistema()
    {
        $this->ia_que_contesta_bien();
        $assistant = $this->turno_pendiente();

        (new ResponderMensajeChatIaJob($assistant->id))->handle();

        $this->assertSame('listo', $assistant->fresh()->estado);
        $this->assertSame(1, $this->hitos('prueba.agente'));

        $eventos = $this->eventos('prueba.agente');
        $this->assertCount(1, $eventos);
        $this->assertSame((int) $assistant->id, (int) $eventos->first()->datos['id']);
        $this->assertSame('sistema', isset($eventos->first()->datos['canal']) ? $eventos->first()->datos['canal'] : null, 'El evento tiene que decir de qué canal vino la consulta.');
    }

    public function test_agente_turno_ok_whatsapp()
    {
        $this->ia_que_contesta_bien();
        $assistant = $this->turno_pendiente(AiMessage::CANAL_WHATSAPP);

        (new ResponderMensajeChatIaJob($assistant->id))->handle();

        $this->assertSame('listo', $assistant->fresh()->estado);
        $this->assertSame(1, $this->hitos('prueba.agente'));

        $eventos = $this->eventos('prueba.agente');
        $this->assertCount(1, $eventos);
        $this->assertSame('whatsapp', isset($eventos->first()->datos['canal']) ? $eventos->first()->datos['canal'] : null);
    }

    public function test_agente_sin_extension()
    {
        $this->ia_que_contesta_bien();
        $this->dueno->extencions()->detach(\App\Models\ExtencionEmpresa::where('slug', 'agentes_ia')->first()->id);
        $this->dueno->load('extencions');

        $assistant = $this->turno_pendiente();

        (new ResponderMensajeChatIaJob($assistant->id))->handle();

        $this->assertSame('error', $assistant->fresh()->estado, 'Sin la extensión el turno termina en error amigable.');
        $this->assertSame(0, $this->hitos('prueba.agente'), 'Un dueño sin agentes_ia no consultó al agente.');
        $this->assertCount(0, $this->eventos('prueba.agente'));
    }

    public function test_agente_turno_con_error()
    {
        config(['services.deepseek.api_key' => 'clave-de-prueba-hitos']);
        $this->fakes([
            'api.deepseek.com/*' => Http::response(['error' => ['type' => 'invalid_request_error', 'message' => 'rechazado (test de hitos)']], 400),
        ]);

        $assistant = $this->turno_pendiente();

        (new ResponderMensajeChatIaJob($assistant->id))->handle();

        $this->assertSame('error', $assistant->fresh()->estado);
        $this->assertSame(0, $this->hitos('prueba.agente'), 'Un turno que terminó en error no es una consulta efectiva.');
        $this->assertCount(0, $this->eventos('prueba.agente'));
    }

    public function test_agente_turno_cortado()
    {
        config(['services.deepseek.api_key' => 'clave-de-prueba-hitos']);

        // El proveedor siempre pide una herramienta y la llamada de cierre (con tool_choice) vuelve 400:
        // el turno queda `listo` con lo hecho, pero con el detalle técnico en error_mensaje.
        $this->fakes([
            'api.deepseek.com/*' => function ($request) {
                $body = json_decode($request->body(), true);

                if (isset($body['tool_choice'])) {
                    return Http::response(['error' => ['type' => 'invalid_request_error', 'message' => 'tool_choice no soportado (test de hitos)']], 400);
                }

                return Http::response([
                    'model'       => 'lo-que-diga-el-proveedor',
                    'stop_reason' => 'tool_use',
                    'content'     => [['type' => 'tool_use', 'id' => 'toolu_hitos_' . uniqid(), 'name' => 'consultar_stock_de_articulos', 'input' => ['busqueda' => '']]],
                    'usage'       => ['input_tokens' => 11, 'output_tokens' => 7],
                ], 200);
            },
        ]);

        $assistant = $this->turno_pendiente();

        (new ResponderMensajeChatIaJob($assistant->id))->handle();

        $assistant = $assistant->fresh();
        $this->assertSame('listo', $assistant->estado, (string) $assistant->error_mensaje);
        $this->assertNotNull($assistant->error_mensaje, 'El turno cortado deja su detalle técnico.');
        $this->assertSame(0, $this->hitos('prueba.agente'), 'Un turno cortado a mitad no es una consulta efectiva.');
        $this->assertCount(0, $this->eventos('prueba.agente'));
    }

    public function test_agente_idempotente()
    {
        $this->ia_que_contesta_bien();

        $primero = $this->turno_pendiente();
        $segundo = $this->turno_pendiente();

        (new ResponderMensajeChatIaJob($primero->id))->handle();
        (new ResponderMensajeChatIaJob($segundo->id))->handle();

        $this->assertSame('listo', $primero->fresh()->estado);
        $this->assertSame('listo', $segundo->fresh()->estado);
        $this->assertSame(1, $this->hitos('prueba.agente'));

        $eventos = $this->eventos('prueba.agente');
        $this->assertCount(1, $eventos, 'El segundo turno no vuelve a emitir.');
        $this->assertSame('sistema', isset($eventos->first()->datos['canal']) ? $eventos->first()->datos['canal'] : null);
    }

    /* ------------------------------------------------------------------ *
     *  CA32 · prueba.agente_trabajo sólo con trabajo hecho
     * ------------------------------------------------------------------ */

    /**
     * Conversación del dueño con el assistant YA `listo` (la confirmación humana lo exige).
     *
     * @return array{0: AiConversation, 1: AiMessage}
     */
    private function conversacion_lista()
    {
        $conversation = AiConversation::create([
            'user_id'      => $this->dueno->id,
            'auth_user_id' => $this->dueno->id,
        ]);

        AiMessage::create([
            'ai_conversation_id' => $conversation->id,
            'rol'                => 'user',
            'contenido'          => 'Cargame esto',
            'estado'             => 'listo',
        ]);

        $assistant = AiMessage::create([
            'ai_conversation_id'   => $conversation->id,
            'rol'                  => 'assistant',
            'contenido'            => 'Te dejé la tarjeta para confirmar.',
            'estado'               => 'listo',
            'acciones_habilitadas' => true,
        ]);

        return [$conversation, $assistant];
    }

    /**
     * Llama a una herramienta de propuesta por el mismo camino que el loop del servicio.
     *
     * @param AiConversation $conversation
     * @param AiMessage $assistant
     * @param string $herramienta
     * @param array $input
     * @return int El id de la tarjeta propuesta.
     */
    private function proponer($conversation, $assistant, $herramienta, array $input)
    {
        $resultados = (new AsistenteIaService())->execute_tool_calls([[
            'type'  => 'tool_use',
            'id'    => 'toolu_' . uniqid(),
            'name'  => $herramienta,
            'input' => $input,
        ]], $conversation, $assistant);

        $this->assertArrayNotHasKey('is_error', $resultados[0], 'La herramienta falló: ' . $resultados[0]['content']);

        $respuesta = json_decode($resultados[0]['content'], true);
        $this->assertTrue($respuesta['ok'], json_encode($respuesta));

        return (int) $respuesta['tarjeta_id'];
    }

    /** Tarjeta de UNA etapa: una tarea nueva. */
    private function proponer_de_una_etapa($conversation, $assistant)
    {
        return $this->proponer($conversation, $assistant, 'proponer_tarea', [
            'detalle' => 'zz-hitos Llamar al contador ' . uniqid(),
            'fecha'   => \Carbon\Carbon::tomorrow()->format('Y-m-d'),
        ]);
    }

    /** Tarjeta de DOS etapas: el alta genérica de una marca. */
    private function proponer_de_dos_etapas($conversation, $assistant)
    {
        return $this->proponer($conversation, $assistant, 'proponer_alta', [
            'entidad' => 'brand',
            'datos'   => ['name' => 'zz-hitos Marca ' . uniqid()],
        ]);
    }

    /**
     * Confirma la tarjeta por el endpoint real.
     *
     * @param AiConversation $conversation
     * @param int $tarjeta_id
     * @return \Illuminate\Testing\TestResponse
     */
    private function confirmar($conversation, $tarjeta_id)
    {
        $this->actingAs($this->dueno, 'web');

        return $this->postJson('api/ai-conversations/' . $conversation->id . '/acciones/' . $tarjeta_id . '/confirmar');
    }

    public function test_trabajo_accion_una_etapa()
    {
        list($conversation, $assistant) = $this->conversacion_lista();
        $tarjeta_id = $this->proponer_de_una_etapa($conversation, $assistant);

        // Propuesta, sin confirmar: todavía no se hizo nada.
        $this->assertSame(0, $this->hitos('prueba.agente_trabajo'), 'La propuesta no es un trabajo hecho.');

        $this->confirmar($conversation, $tarjeta_id)->assertStatus(200);

        $this->assertSame(AiMessageAction::ESTADO_CONFIRMADA, AiMessageAction::find($tarjeta_id)->estado_guardado());
        $this->assertSame(1, $this->hitos('prueba.agente_trabajo'));

        $eventos = $this->eventos('prueba.agente_trabajo');
        $this->assertCount(1, $eventos);
        $datos = $eventos->first()->datos;
        $this->assertSame('accion', isset($datos['fuente']) ? $datos['fuente'] : null);
        $this->assertSame($tarjeta_id, isset($datos['id']) ? (int) $datos['id'] : null);
        $this->assertSame('sistema', isset($datos['canal']) ? $datos['canal'] : null);
    }

    public function test_trabajo_accion_dos_etapas()
    {
        list($conversation, $assistant) = $this->conversacion_lista();
        $tarjeta_id = $this->proponer_de_dos_etapas($conversation, $assistant);

        $this->assertSame(0, $this->hitos('prueba.agente_trabajo'));

        $this->confirmar($conversation, $tarjeta_id)->assertStatus(200);

        $this->assertSame(AiMessageAction::ESTADO_CONFIRMADA, AiMessageAction::find($tarjeta_id)->estado_guardado());
        $this->assertSame(1, $this->hitos('prueba.agente_trabajo'));

        $eventos = $this->eventos('prueba.agente_trabajo');
        $this->assertCount(1, $eventos);
        $datos = $eventos->first()->datos;
        $this->assertSame('accion', isset($datos['fuente']) ? $datos['fuente'] : null);
        $this->assertSame($tarjeta_id, isset($datos['id']) ? (int) $datos['id'] : null);
    }

    public function test_trabajo_no_por_propuesta_cancelada_ni_descartada()
    {
        list($conversation, $assistant) = $this->conversacion_lista();

        // Propuesta sin confirmar.
        $propuesta = $this->proponer_de_una_etapa($conversation, $assistant);

        // Cancelada por la persona.
        $cancelada = $this->proponer_de_una_etapa($conversation, $assistant);
        $this->actingAs($this->dueno, 'web');
        $this->postJson('api/ai-conversations/' . $conversation->id . '/acciones/' . $cancelada . '/cancelar')->assertStatus(200);
        $this->assertSame(AiMessageAction::ESTADO_CANCELADA, AiMessageAction::find($cancelada)->estado_guardado());

        // Descartada: ya no se puede confirmar, y el intento no cuenta como trabajo.
        $descartada = $this->proponer_de_una_etapa($conversation, $assistant);
        AiMessageAction::where('id', $descartada)->update(['estado' => AiMessageAction::ESTADO_DESCARTADA]);
        $this->assertNotSame(200, $this->confirmar($conversation, $descartada)->getStatusCode());

        $this->assertSame(AiMessageAction::ESTADO_PROPUESTA, AiMessageAction::find($propuesta)->estado_guardado());
        $this->assertSame(0, $this->hitos('prueba.agente_trabajo'));
        $this->assertCount(0, $this->eventos('prueba.agente_trabajo'));
    }

    public function test_trabajo_confirmacion_que_falla()
    {
        list($conversation, $assistant) = $this->conversacion_lista();

        // Una etapa: la tarea no se puede escribir.
        $una = $this->proponer_de_una_etapa($conversation, $assistant);
        Pending::creating(function () {
            throw new HttpResponseException(response()->json(['message' => 'La pantalla no la quiso'], 422));
        });
        $this->assertNotSame(200, $this->confirmar($conversation, $una)->getStatusCode());
        $this->assertNotSame(AiMessageAction::ESTADO_CONFIRMADA, AiMessageAction::find($una)->estado_guardado());

        // Dos etapas: la marca no se puede escribir.
        $dos = $this->proponer_de_dos_etapas($conversation, $assistant);
        Brand::creating(function () {
            throw new HttpResponseException(response()->json(['message' => 'La pantalla no la quiso'], 422));
        });
        $this->assertNotSame(200, $this->confirmar($conversation, $dos)->getStatusCode());
        $this->assertNotSame(AiMessageAction::ESTADO_CONFIRMADA, AiMessageAction::find($dos)->estado_guardado());

        $this->assertSame(0, $this->hitos('prueba.agente_trabajo'), 'Una confirmación que falló no es trabajo hecho.');
        $this->assertCount(0, $this->eventos('prueba.agente_trabajo'));
    }

    public function test_trabajo_cierre_fallido()
    {
        list($conversation, $assistant) = $this->conversacion_lista();
        $tarjeta_id = $this->proponer_de_dos_etapas($conversation, $assistant);

        // La carga se ejecuta, pero cerrar la tarjeta como confirmada falla: queda `en_curso`.
        AiMessageAction::updating(function ($accion) {
            if ($accion->estado === AiMessageAction::ESTADO_CONFIRMADA) {
                throw new \RuntimeException('no se pudo cerrar (test de hitos)');
            }
        });

        $this->confirmar($conversation, $tarjeta_id);

        $this->assertSame(AiMessageAction::ESTADO_EN_CURSO, AiMessageAction::find($tarjeta_id)->estado_guardado(), 'El escenario tiene que dejar la tarjeta en curso.');
        $this->assertSame(0, $this->hitos('prueba.agente_trabajo'), 'Una tarjeta que no quedó confirmada no cuenta.');
        $this->assertCount(0, $this->eventos('prueba.agente_trabajo'));
    }

    /* ---- escaneos de factura ---- */

    /**
     * Escaneo de la compra del fixture, con el estado y la conversación indicados.
     *
     * @param array $overrides
     * @return \App\Models\ProviderOrderScan
     */
    private function escaneo(array $overrides = [])
    {
        $proveedor = \App\Models\Provider::where('name', TestingFerreteriaSeeder::PROVIDER_BSAS)->first();

        $compra = ProviderOrder::create([
            'provider_id' => $proveedor->id,
            'user_id'     => $this->dueno->id,
        ]);

        return ProviderOrderScan::create(array_merge([
            'uuid'              => Str::uuid()->toString(),
            'user_id'           => $this->dueno->id,
            'auth_user_id'      => $this->dueno->id,
            'provider_order_id' => $compra->id,
            'estado'            => 'pendiente',
            'progreso'          => 0,
        ], $overrides));
    }

    /**
     * Una foto real (JPEG chiquito) para el escaneo: el servicio la abre antes de mandarla.
     *
     * @param \App\Models\ProviderOrderScan $scan
     * @return void
     */
    private function foto(ProviderOrderScan $scan)
    {
        $ruta_relativa = 'provider_order_scans/' . $scan->user_id . '/' . $scan->uuid . '/1.jpg';
        $ruta_absoluta = storage_path('app/' . $ruta_relativa);

        if (!is_dir(dirname($ruta_absoluta))) {
            mkdir(dirname($ruta_absoluta), 0777, true);
        }

        $gd = imagecreatetruecolor(120, 90);
        imagefilledrectangle($gd, 0, 0, 119, 89, imagecolorallocate($gd, 235, 235, 235));
        imagefilledrectangle($gd, 10, 25, 110, 29, imagecolorallocate($gd, 30, 30, 30));

        ob_start();
        imagejpeg($gd);
        $binario = ob_get_clean();
        imagedestroy($gd);

        file_put_contents($ruta_absoluta, $binario);
        $this->archivos_creados[] = $ruta_absoluta;

        ProviderOrderScanImage::create([
            'provider_order_scan_id' => $scan->id,
            'provider_order_id'      => $scan->provider_order_id,
            'user_id'                => $scan->user_id,
            'orden'                  => 1,
            'path'                   => $ruta_relativa,
            'mime'                   => 'image/jpeg',
            'bytes'                  => strlen($binario),
            'nombre_original'        => 'pagina1.jpg',
        ]);
    }

    /**
     * La IA fakeada lee bien la factura.
     *
     * @return void
     */
    private function ia_que_lee_la_factura()
    {
        config(['services.anthropic.api_key' => 'clave-de-prueba-hitos']);

        $factura = json_encode([
            'columnas_detectadas' => [['clave' => 'nombre', 'etiqueta_en_factura' => 'DESCRIPCIÓN', 'confianza' => 0.97]],
            'articulos'           => [[
                'fila' => 1, 'pagina' => 1, 'bar_code' => null, 'codigo_proveedor' => null,
                'nombre' => TestingFerreteriaSeeder::ARTICULO_CENTINELA, 'cantidad' => 12, 'costo_unitario' => 2450.5,
                'descuento_porcentaje' => 10, 'iva_porcentaje' => 21, 'total_linea' => 26465.4, 'notas' => null,
                'confianza_fila' => 0.93, 'campos_dudosos' => ['costo_unitario'],
            ]],
            'factura' => [
                'es_factura_afip' => true, 'neto_gravado' => 26465.4, 'total_iva' => 5557.73, 'total' => 32023.13,
                'ivas' => [['porcentaje' => 21, 'neto' => 26465.4, 'importe' => 5557.73]], 'campos_dudosos' => [],
            ],
            'avisos' => [],
        ], JSON_UNESCAPED_UNICODE);

        $this->fakes([
            'api.anthropic.com/*' => Http::response([
                'model'   => 'claude-modelo-fake',
                'content' => [['type' => 'text', 'text' => $factura]],
                'usage'   => ['input_tokens' => 4210, 'output_tokens' => 1980],
            ], 200),
        ]);
    }

    /**
     * Corre el job del escaneo y lo devuelve refrescado.
     *
     * @param \App\Models\ProviderOrderScan $scan
     * @return \App\Models\ProviderOrderScan
     */
    private function correr_el_escaneo(ProviderOrderScan $scan)
    {
        (new RunProviderOrderScanJob($scan->id))->handle();

        return $scan->fresh();
    }

    public function test_trabajo_escaneo_listo_del_agente()
    {
        $this->ia_que_lee_la_factura();
        list($conversation) = $this->conversacion_lista();

        $scan = $this->escaneo(['ai_conversation_id' => $conversation->id]);
        $this->foto($scan);

        // El escaneo recién pedido (pendiente) todavía no es trabajo hecho.
        $this->assertSame(0, $this->hitos('prueba.agente_trabajo'));

        $scan = $this->correr_el_escaneo($scan);

        $this->assertSame('listo', $scan->estado, (string) $scan->error);
        $this->assertSame(1, $this->hitos('prueba.agente_trabajo'));

        $eventos = $this->eventos('prueba.agente_trabajo');
        $this->assertCount(1, $eventos);
        $datos = $eventos->first()->datos;
        $this->assertSame('escaneo', isset($datos['fuente']) ? $datos['fuente'] : null);
        $this->assertSame((int) $scan->id, isset($datos['id']) ? (int) $datos['id'] : null);
        $this->assertArrayHasKey('canal', $datos);
        $this->assertContains($datos['canal'], ['sistema', 'whatsapp']);

        // Sin métricas espejo: el trabajo del agente no suma ningún otro hito.
        $otros = PruebaHito::where('owner_id', $this->dueno->id)->where('tipo', '!=', 'prueba.agente_trabajo')->pluck('tipo')->all();
        $this->assertSame([], $otros, 'agente_trabajo no tiene que arrastrar otros hitos.');
    }

    public function test_trabajo_escaneo_no_cuenta()
    {
        list($conversation) = $this->conversacion_lista();

        // Listo SIN conversación: lo sacó una persona desde la pantalla de compras, no el agente.
        $this->ia_que_lee_la_factura();
        $manual = $this->escaneo();
        $this->foto($manual);
        $manual = $this->correr_el_escaneo($manual);
        $this->assertSame('listo', $manual->estado, (string) $manual->error);
        $this->assertSame(0, $this->hitos('prueba.agente_trabajo'), 'Un escaneo sin ai_conversation_id no es trabajo del agente.');

        // Con conversación pero en error (sin clave de IA).
        config(['services.anthropic.api_key' => null]);
        $con_error = $this->escaneo(['ai_conversation_id' => $conversation->id]);
        $this->foto($con_error);
        $con_error = $this->correr_el_escaneo($con_error);
        $this->assertSame('error', $con_error->estado);
        $this->assertSame(0, $this->hitos('prueba.agente_trabajo'), 'Un escaneo en error no es trabajo hecho.');

        // Pendiente y procesando: la solicitud no cuenta.
        $this->escaneo(['ai_conversation_id' => $conversation->id, 'estado' => 'pendiente']);
        $this->escaneo(['ai_conversation_id' => $conversation->id, 'estado' => 'procesando', 'progreso' => 40]);
        $this->assertSame(0, $this->hitos('prueba.agente_trabajo'));
        $this->assertCount(0, $this->eventos('prueba.agente_trabajo'));
    }

    public function test_trabajo_unico_por_duenio()
    {
        // Una acción confirmada...
        list($conversation, $assistant) = $this->conversacion_lista();
        $tarjeta_id = $this->proponer_de_una_etapa($conversation, $assistant);
        $this->confirmar($conversation, $tarjeta_id)->assertStatus(200);

        $this->assertSame(1, $this->hitos('prueba.agente_trabajo'));

        // ...y después un escaneo del agente: el hito sigue siendo uno solo (único por dueño y tipo).
        $this->ia_que_lee_la_factura();
        $scan = $this->escaneo(['ai_conversation_id' => $conversation->id]);
        $this->foto($scan);
        $scan = $this->correr_el_escaneo($scan);
        $this->assertSame('listo', $scan->estado, (string) $scan->error);

        $this->assertSame(1, $this->hitos('prueba.agente_trabajo'));
        $this->assertCount(1, $this->eventos('prueba.agente_trabajo'), 'El segundo trabajo no vuelve a emitir.');
        $this->assertSame('accion', $this->eventos('prueba.agente_trabajo')->first()->datos['fuente']);
    }
}
