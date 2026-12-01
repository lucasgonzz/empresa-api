<?php

namespace Tests\Feature\Facturacion;

use App\Http\Controllers\Helpers\Afip\AfipWsHelper;
use App\Http\Controllers\Helpers\Afip\TransporteDeFacturaHelper;
use App\Models\AfipError;
use App\Models\AfipInformation;
use App\Models\AfipTipoComprobante;
use App\Models\IvaCondition;
use App\Models\Sale;
use Illuminate\Support\Facades\Auth;
use Tests\EmpresaTestCase;

/**
 * Misión gradom-factura-chat — CA1, CA2 y CA3.
 *
 * ─── El defecto ───────────────────────────────────────────────────────────────────────────────
 * Si al sistema le falta el certificado de ARCA (homologación o producción), `AfipWSAAHelper` tira una
 * excepción ANTES de salir a la red. `MakeAfipTicket::contactar_arca` la tragaba como cualquier otra y
 * respondía «pendiente de verificación … todavía no se confirmó su autorización»: un texto falso, porque
 * no se envió nada a ARCA. Cada reintento repetía lo mismo y el usuario creía que ARCA estaba procesando.
 *
 * ─── Cómo se prueba ───────────────────────────────────────────────────────────────────────────
 * Endpoint real `POST api/afip-ticket` con el transporte REAL (sin simulado): la excepción de certificado
 * sale antes de cualquier conexión, así que el test no toca la red. Si algo llegara a `callWSAA`, es un
 * fallo del diseño del test. Para CA3 sí se usa un transporte simulado (propio de este archivo, con otro
 * nombre para no chocar con el de EmisionValidadaTest si se cargan juntos).
 */
class Factura_Sin_Certificado_De_Arca_Informa_Que_No_Se_Envio_Test extends EmpresaTestCase
{
    /** @var \App\Models\User Dueño autenticado por la clase base. */
    protected $dueno;

    /** @var AfipInformation Emisor de prueba (homologación por defecto). */
    protected $emisor;

    /** @var AfipTipoComprobante Factura C (código 11), la del Monotributista. */
    protected $tipo;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dueno = Auth::user();
        $this->emisor = AfipInformation::create([
            'user_id' => $this->dueno->id,
            'cuit' => '20111111112', 'punto_venta' => 7, 'razon_social' => 'Emisor sin certificado',
            'iva_condition_id' => IvaCondition::where('name', 'Monotributista')->firstOrFail()->id,
            'afip_ticket_production' => 0,
        ]);
        $this->tipo = AfipTipoComprobante::where('codigo', 11)->firstOrFail();
        // Certificados inexistentes para los dos ambientes: ninguna emisión puede salir a ARCA.
        config([
            'services.afip.cert_path_testing' => storage_path('app/no-existe-testing.pem'),
            'services.afip.key_path_testing' => storage_path('app/no-existe-testing.key'),
            'services.afip.cert_path' => storage_path('app/no-existe-produccion.crt'),
            'services.afip.key_path' => storage_path('app/no-existe-produccion.key'),
        ]);
    }

    /** Venta de mostrador de $1.000 lista para facturar. */
    protected function venta()
    {
        return Sale::create([
            'user_id' => $this->dueno->id, 'num' => 91201, 'client_id' => null,
            'total' => 1000, 'sub_total' => 1000, 'moneda_id' => 1, 'descuento' => 0,
            'terminada' => 1, 'is_cerrada' => 0, 'save_current_acount' => 0,
        ]);
    }

    /** POST real a la emisión de la venta con el emisor de prueba. */
    protected function postear($venta)
    {
        return $this->postJson('api/afip-ticket', [
            'sale_id' => $venta->id, 'ventas_afip_information_id' => $this->emisor->id,
            'afip_tipo_comprobante_id' => $this->tipo->id, 'afip_fecha_emision' => date('Y-m-d'),
        ]);
    }

    /** CA1: sin certificado de homologación se dice que no se envió nada, y no hay CAE ni número. */
    public function test_sin_certificado_de_homologacion_informa_que_no_se_envio()
    {
        $venta = $this->venta();
        $respuesta = $this->postear($venta);

        $respuesta->assertStatus(201)
            ->assertJsonPath('estado', 'pendiente_verificacion')
            ->assertJsonPath('motivo', 'sin_certificado');
        $mensaje = $respuesta->json('message');
        $this->assertStringContainsString('No se envió nada a ARCA', $mensaje);
        $this->assertStringContainsString('homologación', $mensaje);

        $ticket = $venta->afip_tickets()->firstOrFail();
        $this->assertEmpty($ticket->cae);
        $this->assertEmpty($ticket->cbte_numero);
        $errores = AfipError::where('afip_ticket_id', $ticket->id)->get();
        $this->assertCount(1, $errores);
        $this->assertSame($mensaje, $errores->first()->message);
    }

    /** CA2: el reintento no queda bloqueado por un «intento pendiente» y repite el mismo aviso. */
    public function test_reintento_sin_certificado_no_queda_bloqueado()
    {
        $venta = $this->venta();
        $this->postear($venta)->assertStatus(201)->assertJsonPath('motivo', 'sin_certificado');
        $this->postear($venta)->assertStatus(201)
            ->assertJsonPath('estado', 'pendiente_verificacion')
            ->assertJsonPath('motivo', 'sin_certificado');
    }

    /** CA2: con el emisor en producción el texto nombra a producción. */
    public function test_sin_certificado_de_produccion_lo_dice()
    {
        $this->emisor->update(['afip_ticket_production' => 1]);
        $respuesta = $this->postear($this->venta());

        $respuesta->assertStatus(201)->assertJsonPath('motivo', 'sin_certificado');
        $this->assertStringContainsString('No se envió nada a ARCA', $respuesta->json('message'));
        $this->assertStringContainsString('producción', $respuesta->json('message'));
    }

    /** CA3: la emisión normal y el timeout genérico conservan estado y texto de hoy, sin `motivo`. */
    public function test_emision_normal_y_timeout_no_cambian()
    {
        $transporte = new TransporteSimuladoSinCertificadoTest();
        $this->app->instance(TransporteDeFacturaHelper::class, $transporte);

        $respuesta = $this->postear($this->venta());
        $respuesta->assertStatus(201)->assertJsonPath('estado', 'emitida');
        $this->assertArrayNotHasKey('motivo', $respuesta->json());

        $transporte->modo = 'timeout';
        $respuesta = $this->postear(Sale::create([
            'user_id' => $this->dueno->id, 'num' => 91202, 'client_id' => null,
            'total' => 1000, 'sub_total' => 1000, 'moneda_id' => 1, 'descuento' => 0,
            'terminada' => 1, 'is_cerrada' => 0, 'save_current_acount' => 0,
        ]));
        $respuesta->assertStatus(201)->assertJsonPath('estado', 'pendiente_verificacion');
        $this->assertStringContainsString('No se pudo confirmar la emisión ante ARCA', $respuesta->json('message'));
        $this->assertArrayNotHasKey('motivo', $respuesta->json());
    }

    /**
     * Ronda 2 (revisor): si un intento YA numerado se concilia (consulta) y falta el certificado, el envío
     * original pudo haber llegado a ARCA, así que «No se envió nada» sería falso. Se conserva el texto de
     * siempre, sin `motivo`.
     */
    public function test_conciliar_un_intento_numerado_sin_certificado_no_afirma_que_no_se_envio()
    {
        $venta = $this->venta();
        // Primer intento con timeout simulado: queda numerado, sin CAE, con su AfipError genérico.
        $transporte = new TransporteSimuladoSinCertificadoTest();
        $transporte->modo = 'timeout';
        $this->app->instance(TransporteDeFacturaHelper::class, $transporte);
        $this->postear($venta)->assertStatus(201)->assertJsonPath('estado', 'pendiente_verificacion');

        // Reintento con el transporte REAL: concilia el intento numerado y falta el certificado.
        $this->app->instance(TransporteDeFacturaHelper::class, new TransporteDeFacturaHelper());
        $respuesta = $this->postear($venta);

        $respuesta->assertStatus(201)->assertJsonPath('estado', 'pendiente_verificacion');
        $this->assertArrayNotHasKey('motivo', $respuesta->json());
        $this->assertStringNotContainsString('No se envió nada a ARCA', $respuesta->json('message'));
        $this->assertStringContainsString('No se pudo confirmar la emisión ante ARCA', $respuesta->json('message'));
        $this->assertSame(1, $venta->afip_tickets()->count());
    }
}

/** Transporte sin red: autoriza con un CAE ficticio o simula un timeout genérico (no de certificado). */
class TransporteSimuladoSinCertificadoTest extends TransporteDeFacturaHelper
{
    /** @var string 'ok' autoriza; 'timeout' tira una excepción genérica después de numerar. */
    public $modo = 'ok';

    public function emitir($ticket): void
    {
        $ticket->update(['cbte_numero' => $ticket->id, 'cbte_tipo' => $ticket->afip_tipo_comprobante->codigo,
            'imp_total_enviado' => $ticket->sale->total]);
        if ($this->modo === 'timeout') {
            throw new \RuntimeException('Timeout de prueba, sin salida a la red');
        }
        $importe = (float) $ticket->imp_total_enviado;
        $ticket->update(['cae' => 'cae-'.$ticket->id, 'resultado' => 'A', 'importe_total' => $importe,
            'importe_iva' => 0, 'moneda_id' => 'PES']);
        AfipWsHelper::update_sale_total_facturado($ticket, $importe);
    }
}
