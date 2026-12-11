<?php

namespace Tests\Feature\Whatsapp;

use App\Http\Controllers\Helpers\asistente_ia\LinkDePdfIaHelper;
use App\Http\Controllers\Helpers\ComercioCityMailHelper;
use App\Models\AfipTicket;
use App\Models\AiConversation;
use App\Models\Client;
use App\Models\PdfColumnOption;
use App\Models\Sale;
use App\Models\User;
use App\Services\RecordatorioCobroSenderService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Hash;
use ReflectionMethod;
use Tests\TestCase;

/**
 * Misión ferretotal-factura-nombre-whatsapp-t172, ronda 2: los demás links de PDF de una venta
 * (mail al cliente, link que da la asistente y renglón del recordatorio de cobro) también piden la
 * factura autorizada (`afip_ticket_id`) antes del token, y quedan como hoy si no hay factura.
 */
class Factura_en_links_de_mail_asistente_y_recordatorio_Test extends TestCase
{
    use DatabaseTransactions;

    /** @var User */
    protected $comercio;

    /** @var Sale */
    protected $venta;

    protected function setUp(): void
    {
        parent::setUp();

        $this->comercio = User::create([
            'name'         => 'Pablo',
            'company_name' => 'Ferretotal Matheu',
            'email'        => 'links-t172-' . uniqid() . '@test.local',
            'password'     => Hash::make('secret'),
            'api_url'      => 'https://api.ferretotal.test',
        ]);

        $cliente = Client::create(['name' => 'Cliente', 'user_id' => $this->comercio->id, 'email' => 'c@test.local']);

        $this->venta = Sale::create([
            'user_id'   => $this->comercio->id,
            'client_id' => $cliente->id,
            'num'       => 7001,
            'moneda_id' => 1,
            'total'     => 1000,
            'terminada' => 1,
        ]);

        // El link del mail sólo sale si hay alguna opción de PDF cargada.
        if (PdfColumnOption::count() === 0) {
            PdfColumnOption::create([
                'model_name' => 'sale', 'name' => 'x', 'label' => 'X', 'value_resolver' => 'x',
            ]);
        }
    }

    /**
     * Crea un ticket de AFIP de la venta.
     *
     * @param  string|null  $cae
     * @return AfipTicket
     */
    protected function ticket($cae)
    {
        return AfipTicket::create([
            'sale_id' => $this->venta->id, 'punto_venta' => 3, 'cbte_numero' => 200 + AfipTicket::count(),
            'cbte_letra' => 'A', 'cae' => $cae,
        ]);
    }

    /**
     * El link "Ver comprobante" del payload del mail.
     *
     * @return string
     */
    protected function link_del_mail()
    {
        foreach (ComercioCityMailHelper::payload_de_venta($this->venta->fresh(), false)->links as $link) {
            if (strpos($link['url'], '/sale/pdf/' . $this->venta->id . '?') !== false) {
                return $link['url'];
            }
        }

        return '';
    }

    /**
     * Mail con factura autorizada: el parámetro va una sola vez y antes del token.
     *
     * @group whatsapp
     * @test
     */
    public function el_link_del_mail_lleva_la_factura_sin_duplicar_el_parametro()
    {
        $autorizado = $this->ticket('71234567890123');

        $url = $this->link_del_mail();

        $this->assertSame(1, substr_count($url, 'afip_ticket_id='));
        $this->assertStringContainsString('&afip_ticket_id=' . $autorizado->id . '&t=', $url);
        $this->assertStringContainsString('?pdf_column_profile_id=', $url);
    }

    /**
     * Mail sin factura: el link es el de siempre.
     *
     * @group whatsapp
     * @test
     */
    public function el_link_del_mail_sin_factura_no_lleva_el_parametro()
    {
        $this->ticket('');

        $url = $this->link_del_mail();

        $this->assertNotSame('', $url);
        $this->assertStringNotContainsString('afip_ticket_id', $url);
    }

    /**
     * Link de la asistente con factura: `?afip_ticket_id=` antes del token; sin factura, como hoy.
     *
     * @group whatsapp
     * @test
     */
    public function el_link_de_pdf_de_la_asistente_lleva_la_factura_si_existe()
    {
        // Conversación del dueño: así la persona que pregunta tiene permiso para ver ventas.
        $conversacion = AiConversation::create(['user_id' => $this->comercio->id, 'auth_user_id' => $this->comercio->id]);

        // Base pública canónica del comercio (puede llevar /public, según ApiUrlHelper).
        $base = LinkDePdfIaHelper::base_publica($this->comercio->id);

        $sin = LinkDePdfIaHelper::link($this->comercio->id, $conversacion, 'venta', 7001);
        $this->assertTrue($sin['ok'], json_encode($sin));
        $this->assertStringStartsWith($base . '/sale/pdf/' . $this->venta->id . '?t=', $sin['link']);

        $autorizado = $this->ticket('71234567890123');

        $con = LinkDePdfIaHelper::link($this->comercio->id, $conversacion, 'venta', 7001);
        $this->assertStringStartsWith($base . '/sale/pdf/' . $this->venta->id . '?afip_ticket_id=' . $autorizado->id . '&t=', $con['link']);
    }

    /**
     * Recordatorio de cobro: el renglón de la venta lleva la factura autorizada, o no si no hay.
     *
     * @group whatsapp
     * @test
     */
    public function el_link_del_recordatorio_de_cobro_lleva_la_factura_si_existe()
    {
        $metodo = new ReflectionMethod(RecordatorioCobroSenderService::class, 'build_sale_pdf_url');
        $metodo->setAccessible(true);
        $servicio = new RecordatorioCobroSenderService();

        $sin = $metodo->invoke($servicio, $this->venta->fresh(), 'https://api.ferretotal.test');
        $this->assertStringNotContainsString('afip_ticket_id', $sin);

        $autorizado = $this->ticket('71234567890123');

        $con = $metodo->invoke($servicio, $this->venta->fresh(), 'https://api.ferretotal.test');
        $this->assertStringStartsWith('https://api.ferretotal.test/sale/pdf/' . $this->venta->id . '?afip_ticket_id=' . $autorizado->id . '&t=', $con);
    }
}
