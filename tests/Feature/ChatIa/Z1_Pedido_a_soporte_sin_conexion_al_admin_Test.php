<?php

namespace Tests\Feature\ChatIa;

use App\Events\SupportMessageReceived;
use App\Http\Controllers\Helpers\PruebaHelper;
use App\Http\Controllers\Helpers\SupportSyncHelper;
use App\Models\ExtencionEmpresa;
use App\Models\PruebaConfig;
use App\Models\SupportMessage;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Tests\EmpresaTestCase;

/**
 * Misión asistente-diario-20261219 (Z1) — el pedido a soporte que nunca llega.
 *
 * EL CASO REAL (Servian, informe del 19/12/2026): el `.env` no tenía `ADMIN_API_URL` ni `ADMIN_API_CLIENT_UUID`. El agente
 * dejó el pedido en el chat de soporte y le dijo a la persona «soporte lo va a ver», y la nota del sistema le prometía al
 * modelo «queda guardado y se reenvía solo en unos minutos». Mentira: sin configuración el reintento de cada 5 minutos
 * tampoco sale nunca, así que nadie de ComercioCity se enteró.
 *
 * Lo que protege este archivo:
 *  - con la configuración incompleta, la respuesta dice la verdad (NO le llegó a ComercioCity, no se reenvía solo, que lo
 *    avise por el WhatsApp de soporte, con el número de la prueba si existe) y trae `motivo_no_llego = configuracion_faltante`;
 *  - queda UN `Log::error` por mensaje con las CLAVES que faltan (nunca valores) y el reintento no lo repite;
 *  - con la configuración completa y el admin caído (falla pasajera) todo sigue como hoy (`falla_de_conexion`, «se reenvía solo»);
 *  - lo mismo en el chat de Ayuda del sistema (sólo el log; su texto no promete reenvío).
 *
 * IMPORTANTE (PHP 7.4): sin match, str_contains, ?->, argumentos nombrados, union types, promoción de constructor,
 * readonly, enum ni #[...].
 *
 * @group chat-ia
 */
class Z1_Pedido_a_soporte_sin_conexion_al_admin_Test extends EmpresaTestCase
{
    use EnviosAClientesFixtures;

    /** Una clave que NO puede aparecer jamás en el log. */
    const CLAVE_SECRETA = 'clave-secreta-z1';

    /** El detalle que redactaría el modelo. */
    const DETALLE = 'Servian necesita que revisen por qué no le salen las facturas electrónicas desde ayer.';

    protected function setUp(): void
    {
        parent::setUp();

        $this->armar_negocio();

        // El estado de la prueba gratuita se memoiza por dueño dentro del proceso: cada test arranca limpio.
        PruebaHelper::olvidar_cache();
    }

    /**
     * La configuración como la de Servian: sin URL del admin ni uuid del cliente (pero con una clave cargada, para probar que no se loguea).
     *
     * @return void
     */
    protected function sin_configuracion()
    {
        config([
            'services.admin_api.url'             => null,
            'services.admin_api.client_uuid'     => '',
            'services.admin_api.inbound_key'     => self::CLAVE_SECRETA,
            'services.admin_api.require_api_key' => false,
        ]);
    }

    /**
     * La configuración completa de un cliente bien instalado.
     *
     * @return void
     */
    protected function con_configuracion()
    {
        config([
            'services.admin_api.url'             => 'https://admin.z1.test',
            'services.admin_api.client_uuid'     => 'uuid-z1',
            'services.admin_api.inbound_key'     => self::CLAVE_SECRETA,
            'services.admin_api.require_api_key' => false,
        ]);
    }

    /**
     * Deja un pedido a soporte por el despacho real de las herramientas.
     *
     * @return array
     */
    protected function pedir_a_soporte()
    {
        list($conversation, $assistant) = $this->vuelta('Pedile a soporte que revise lo de las facturas');

        return $this->herramienta($conversation, $assistant, 'pedir_ayuda_a_soporte', ['detalle' => self::DETALLE]);
    }

    /**
     * Los `Log::error` que recibió el spy con el mensaje de configuración faltante.
     *
     * @param  int  $veces
     * @param  \Closure|null  $contexto  Chequeo extra sobre el contexto (devuelve bool).
     * @return void
     */
    protected function afirmar_errores_de_configuracion($veces, $contexto = null)
    {
        Log::shouldHaveReceived('error')->withArgs(function ($mensaje, $datos = []) use ($contexto) {
            if (strpos((string) $mensaje, 'falta configuración') === false) {
                return false;
            }

            return is_null($contexto) ? true : (bool) $contexto($datos);
        })->times($veces);
    }

    /**
     * CA1 + CA2 — Sin configuración: la nota NO promete el reenvío, el mensaje queda `not_received`, no sale ninguna request y el
     * `Log::error` trae la causa sin secretos.
     *
     * @test
     */
    public function sin_configuracion_no_promete_reenvio()
    {
        $this->sin_configuracion();
        Http::fake();
        Log::spy();

        $respuesta = $this->pedir_a_soporte();

        $this->assertTrue($respuesta['ok'], json_encode($respuesta));
        $this->assertFalse($respuesta['llego_a_soporte']);
        $this->assertSame('configuracion_faltante', $respuesta['motivo_no_llego']);

        $nota = $respuesta['nota'];

        $this->assertStringContainsString('NO le llegó a ComercioCity', $nota);
        $this->assertStringContainsString('no se va a reenviar solo', $nota);
        $this->assertStringContainsString('WhatsApp de soporte de ComercioCity', $nota);
        $this->assertStringNotContainsString('se reenvía solo', $nota);
        $this->assertStringNotContainsString('en unos minutos', $nota);
        $this->assertStringNotContainsString('soporte lo va a ver', $nota);

        $mensaje = SupportMessage::where('support_ticket_id', $respuesta['ticket']['id'])->orderBy('id', 'DESC')->first();

        $this->assertSame('not_received', $mensaje->remote_delivery_status);
        $this->assertNull($mensaje->synced_to_admin_at);

        Http::assertNothingSent();
    }

    /**
     * CA2 — Exactamente UN `Log::error`, con el id del mensaje, el origen y las claves que faltan, y ningún valor secreto.
     *
     * @test
     */
    public function deja_un_error_por_mensaje_sin_secretos()
    {
        $this->sin_configuracion();
        Http::fake();
        Log::spy();

        $respuesta = $this->pedir_a_soporte();

        $mensaje = SupportMessage::where('support_ticket_id', $respuesta['ticket']['id'])->orderBy('id', 'DESC')->first();

        // Un error en total, y es el de configuración.
        Log::shouldHaveReceived('error')->times(1);

        $this->afirmar_errores_de_configuracion(1, function ($datos) use ($mensaje) {
            return (int) $datos['support_message_id'] === (int) $mensaje->id
                && $datos['origen'] === 'asistente'
                && $datos['claves_faltantes'] === ['ADMIN_API_URL', 'ADMIN_API_CLIENT_UUID']
                && strpos(json_encode($datos), self::CLAVE_SECRETA) === false;
        });
    }

    /**
     * CA2 — El reintento de cada 5 minutos no agrega ningún `Log::error` (sí el warning de siempre).
     *
     * @test
     */
    public function el_reintento_no_repite_el_error()
    {
        $this->sin_configuracion();
        Http::fake();
        Log::spy();

        $this->pedir_a_soporte();

        $this->assertSame(0, Artisan::call('support:retry-pending-syncs'));

        Log::shouldHaveReceived('error')->times(1);
        Log::shouldHaveReceived('warning')->withArgs(function ($mensaje, $datos = []) {
            return strpos((string) $mensaje, 'configuración incompleta para sync de soporte') !== false;
        })->atLeast()->once();
    }

    /**
     * CA3 (control) — Con la configuración completa y el admin caído (500) sigue la falla pasajera de siempre; con 200, sin motivo.
     *
     * @test
     */
    public function falla_pasajera_sigue_igual()
    {
        $this->con_configuracion();

        // Un solo Http::fake (el primero que matchea gana): el status se cambia por referencia entre las dos corridas.
        $status = 500;
        Http::fake(function () use (&$status) {
            return Http::response(['ok' => $status === 200], $status);
        });
        Log::spy();

        $respuesta = $this->pedir_a_soporte();

        $this->assertTrue($respuesta['ok']);
        $this->assertFalse($respuesta['llego_a_soporte']);
        $this->assertSame('falla_de_conexion', $respuesta['motivo_no_llego']);
        $this->assertStringContainsString('se reenvía solo', $respuesta['nota']);
        $this->assertStringNotContainsString('NO le llegó a ComercioCity', $respuesta['nota']);

        Log::shouldNotHaveReceived('error');

        // Con el admin contestando 200 llega y no hay motivo.
        $status = 200;

        $llego = $this->pedir_a_soporte();

        $this->assertTrue($llego['llego_a_soporte']);
        $this->assertArrayNotHasKey('motivo_no_llego', $llego);
    }

    /**
     * CA4 — Con la prueba gratuita del dueño y su WhatsApp de soporte, la nota lo nombra; sin prueba no hay ningún número.
     *
     * @test
     */
    public function con_whatsapp_de_la_prueba_lo_nombra()
    {
        $this->sin_configuracion();
        Http::fake();

        // Sin PruebaConfig: ningún número de 10 o más dígitos.
        $sin_prueba = $this->pedir_a_soporte();

        $this->assertSame(0, preg_match('/\d{10,}/', $sin_prueba['nota']), 'Sin prueba no se inventa ningún número.');

        // Con PruebaConfig y su número.
        PruebaConfig::updateOrCreate(['owner_id' => $this->dueno->id], ['dias' => 7, 'whatsapp_soporte' => '5493410000000']);
        PruebaHelper::olvidar_cache();

        $con_prueba = $this->pedir_a_soporte();

        $this->assertStringContainsString('al 5493410000000', $con_prueba['nota']);
    }

    /**
     * CA5 — `claves_faltantes()` y `configuracion_completa()` según la configuración (sólo nombres de variable, nunca valores).
     *
     * @test
     */
    public function claves_faltantes_por_caso()
    {
        config(['services.admin_api.url' => 'https://admin.z1.test', 'services.admin_api.client_uuid' => 'uuid-z1',
            'services.admin_api.require_api_key' => false, 'services.admin_api.inbound_key' => '']);

        $this->assertSame([], SupportSyncHelper::claves_faltantes());
        $this->assertTrue(SupportSyncHelper::configuracion_completa());

        config(['services.admin_api.require_api_key' => true]);

        $this->assertSame(['ADMIN_API_OUTBOUND_KEY'], SupportSyncHelper::claves_faltantes());
        $this->assertFalse(SupportSyncHelper::configuracion_completa());

        config(['services.admin_api.inbound_key' => self::CLAVE_SECRETA]);

        $this->assertSame([], SupportSyncHelper::claves_faltantes());

        config(['services.admin_api.url' => '']);

        $this->assertSame(['ADMIN_API_URL'], SupportSyncHelper::claves_faltantes());
        $this->assertFalse(SupportSyncHelper::configuracion_completa());

        config(['services.admin_api.client_uuid' => null]);

        $this->assertSame(['ADMIN_API_URL', 'ADMIN_API_CLIENT_UUID'], SupportSyncHelper::claves_faltantes());
    }

    /**
     * CA6 — El chat de Ayuda del sistema (`POST api/support-message`): 201 como hoy, el mensaje `not_received` y un `Log::error` con origen `chat_de_ayuda`.
     *
     * @test
     */
    public function el_chat_de_ayuda_registra_el_error()
    {
        $this->sin_configuracion();
        Http::fake();
        Event::fake([SupportMessageReceived::class]);
        Log::spy();

        $extension = ExtencionEmpresa::firstOrCreate(['slug' => 'support_chat'], ['name' => 'Chat de soporte']);
        $this->dueno->extencions()->syncWithoutDetaching([$extension->id]);
        $this->dueno->load('extencions');

        $this->actingAs($this->dueno, 'web');

        $modelo = $this->postJson('/api/support-message', ['body' => 'No me salen las facturas'])
            ->assertStatus(201)
            ->json('model');

        $mensaje = SupportMessage::find($modelo['id']);

        $this->assertSame('not_received', $mensaje->remote_delivery_status);

        Http::assertNothingSent();

        $this->afirmar_errores_de_configuracion(1, function ($datos) use ($mensaje) {
            return (int) $datos['support_message_id'] === (int) $mensaje->id
                && $datos['origen'] === 'chat_de_ayuda'
                && $datos['claves_faltantes'] === ['ADMIN_API_URL', 'ADMIN_API_CLIENT_UUID']
                && strpos(json_encode($datos), self::CLAVE_SECRETA) === false;
        });
    }
}
