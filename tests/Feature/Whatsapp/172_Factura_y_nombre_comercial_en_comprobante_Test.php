<?php

namespace Tests\Feature\Whatsapp;

use App\Http\Controllers\Helpers\asistente_ia\PropuestaEnvioComprobanteIaHelper;
use App\Models\AfipTicket;
use App\Models\Client;
use App\Models\Sale;
use App\Models\User;
use App\Models\WhatsappBotConfig;
use App\Models\WhatsappChat;
use App\Services\SaleWhatsappSenderService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use ReflectionMethod;
use Tests\Feature\AgentesIa\OtorgaAgentesIa;
use Tests\TestCase;

/**
 * Misión ferretotal-factura-nombre-whatsapp-t172 (error #172 de Ferretotal).
 *
 * El comprobante de venta que sale por WhatsApp tenía dos defectos:
 *  1. Adjuntaba el comprobante X aunque la venta tuviera una factura autorizada: la URL del PDF
 *     no llevaba `afip_ticket_id` (el botón wa.me de la SPA sí lo agrega).
 *  2. Firmaba con el `name` del dueño ("compra en Pablo") en vez del nombre comercial
 *     (`company_name`, "Ferretotal Matheu").
 *
 * Criterios de aceptación cubiertos acá: CA1 (URL con factura), CA2 (URL sin factura),
 * CA3 (nombre comercial con fallbacks) y CA4 (asistente: nombre_del_negocio y url_del_pdf).
 *
 * 🔴 Todo `Http::fake([...])` lleva stub `'*'` al final: en Laravel 8 una request que no
 * matchea ningún stub sale a la red de verdad.
 */
class Factura_y_nombre_comercial_en_comprobante_Test extends TestCase
{
    use DatabaseTransactions;
    use OtorgaAgentesIa;

    /** Teléfono del cliente final. */
    const PHONE = '5493416007272';

    /** @var User Dueño del comercio: `name` personal y `company_name` comercial distintos a propósito. */
    protected $comercio;

    /** @var Client */
    protected $cliente;

    /** @var Sale */
    protected $venta;

    protected function setUp(): void
    {
        parent::setUp();

        // Nunca claves reales: lo que se prueba no necesita IA.
        config(['services.deepseek.api_key' => null]);
        config(['services.openai.api_key' => null]);
        // WhatsappChatUpdated es ShouldBroadcastNow: sin esto pega en Pusher de verdad.
        config(['broadcasting.default' => 'null']);

        $this->comercio = User::create([
            'name'         => 'Pablo',
            'company_name' => 'Ferretotal Matheu',
            'email'        => 'whatsapp-t172-' . uniqid() . '@test.local',
            'password'     => Hash::make('secret'),
            'api_url'      => 'https://api.ferretotal.test',
        ]);

        $this->otorgar_agentes_ia($this->comercio);

        WhatsappBotConfig::create([
            'user_id'            => $this->comercio->id,
            'kapso_api_key'      => 'kapso-t172',
            'phone_number_id'    => '5491100000172',
            'webhook_secret'     => 'secreto-t172',
            'is_active'          => true,
            'ai_enabled_default' => true,
        ]);

        $this->cliente = Client::create([
            'name'    => 'Cliente Ferretotal',
            'user_id' => $this->comercio->id,
            'phone'   => self::PHONE,
        ]);

        $this->venta = Sale::create([
            'user_id'   => $this->comercio->id,
            'client_id' => $this->cliente->id,
            'moneda_id' => 1,
            'total'     => 1000,
            'terminada' => 1,
        ]);

        // Ventana de 24 h abierta: el comprobante sale como documento con caption.
        WhatsappChat::create([
            'user_id'         => $this->comercio->id,
            'client_id'       => $this->cliente->id,
            'phone'           => self::PHONE,
            'ai_enabled'      => true,
            'unread_count'    => 0,
            'last_message_at' => now(),
            'last_inbound_at' => now(),
        ]);
    }

    /**
     * Crea un ticket de AFIP de la venta.
     *
     * @param  string|null  $cae  CAE del ticket (null o '' = sin autorizar).
     * @return AfipTicket
     */
    protected function ticket($cae)
    {
        return AfipTicket::create([
            'sale_id'     => $this->venta->id,
            'punto_venta' => 3,
            'cbte_numero' => 100 + AfipTicket::count(),
            'cbte_letra'  => 'A',
            'cae'         => $cae,
        ]);
    }

    /**
     * Envía la venta con Kapso falseado y devuelve el body JSON de la request de documento.
     *
     * @return array
     */
    protected function enviar_y_capturar_documento()
    {
        Http::fake([
            'api.kapso.ai/*' => Http::response(['messages' => [['id' => 'wamid.T172']]], 200),
            '*' => Http::response([], 200),
        ]);

        (new SaleWhatsappSenderService())->send_sale($this->venta->fresh(), null);

        $capturado = [];
        Http::assertSent(function ($request) use (&$capturado) {
            $body = json_decode($request->body(), true);
            if (isset($body['type']) && $body['type'] === 'document') {
                $capturado = $body;
            }

            return true;
        });

        return $capturado;
    }

    /**
     * CA1: con un ticket autorizado (CAE), la URL adjunta lleva `afip_ticket_id=<id>` antes del token.
     *
     * @group whatsapp
     * @test
     */
    public function la_url_del_documento_lleva_el_id_de_la_factura_autorizada()
    {
        // El primero sin CAE (no cuenta) y el segundo autorizado: se elige el primero CON cae.
        $this->ticket(null);
        $autorizado = $this->ticket('71234567890123');
        $this->ticket('71234567890999');

        $body = $this->enviar_y_capturar_documento();

        $link = $body['document']['link'];
        $this->assertStringContainsString('afip_ticket_id=' . $autorizado->id, $link);
        $this->assertStringContainsString('&t=', $link);
        $this->assertLessThan(strpos($link, '&t='), strpos($link, 'afip_ticket_id='), 'afip_ticket_id va antes del token');
    }

    /**
     * CA2: sin ticket, o con ticket sin CAE, la URL queda como hoy (sin afip_ticket_id).
     *
     * @group whatsapp
     * @test
     */
    public function sin_factura_autorizada_la_url_no_lleva_afip_ticket_id()
    {
        $this->ticket('');

        $url = (new SaleWhatsappSenderService())->url_del_pdf_que_adjunta($this->venta->fresh());

        $this->assertStringContainsString('/sale/pdf/' . $this->venta->id . '?t=', $url);
        $this->assertStringNotContainsString('afip_ticket_id', $url);
    }

    /**
     * CA3: el caption del documento firma con el nombre comercial, no con el nombre personal del dueño.
     *
     * @group whatsapp
     * @test
     */
    public function el_caption_usa_el_nombre_comercial_del_negocio()
    {
        $body = $this->enviar_y_capturar_documento();

        $this->assertSame('Comprobante de tu compra en Ferretotal Matheu', $body['document']['caption']);
    }

    /**
     * CA3: sin company_name cae al name, y sin ninguno de los dos a 'nuestro negocio'.
     *
     * @group whatsapp
     * @test
     */
    public function el_nombre_del_negocio_tiene_fallback_al_name_y_a_nuestro_negocio()
    {
        $service = new SaleWhatsappSenderService();

        $this->comercio->company_name = '';
        $this->comercio->save();
        $this->assertSame('Pablo', $service->nombre_del_negocio($this->comercio->fresh()));

        $this->comercio->company_name = 'Ferretotal Matheu';
        $this->comercio->save();
        $this->assertSame('Ferretotal Matheu', $service->nombre_del_negocio($this->comercio->fresh()));

        $this->assertSame('nuestro negocio', $service->nombre_del_negocio(null));
    }

    /**
     * CA3: sin company_name el caption sale con el name del dueño.
     *
     * @group whatsapp
     * @test
     */
    public function el_caption_sin_nombre_comercial_usa_el_name()
    {
        $this->comercio->company_name = null;
        $this->comercio->save();

        $body = $this->enviar_y_capturar_documento();

        $this->assertSame('Comprobante de tu compra en Pablo', $body['document']['caption']);
    }

    /**
     * CA4: el link de la venta que arma la asistente (rama venta, sin opción de PDF cargada, o sea
     * el de fallback) también lleva la factura autorizada, antes del token.
     *
     * @group whatsapp
     * @test
     */
    public function el_link_de_la_asistente_lleva_el_id_de_la_factura_autorizada()
    {
        $autorizado = $this->ticket('71234567890123');

        $metodo = new ReflectionMethod(PropuestaEnvioComprobanteIaHelper::class, 'url_del_pdf');
        $metodo->setAccessible(true);
        $url = $metodo->invoke(null, $this->comercio->id, 'venta', $this->venta->fresh());

        $this->assertStringContainsString('/sale/pdf/' . $this->venta->id, $url);
        $this->assertStringContainsString('afip_ticket_id=' . $autorizado->id, $url);
        $this->assertLessThan(strpos($url, '&t='), strpos($url, 'afip_ticket_id='), 'afip_ticket_id va antes del token');
    }
}
