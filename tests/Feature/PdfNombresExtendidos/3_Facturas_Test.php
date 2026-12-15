<?php

namespace Tests\Feature\PdfNombresExtendidos;

use App\Http\Controllers\Pdf\NewSalePdf;
use App\Http\Controllers\Pdf\SaleAfipTicketPdf;
use App\Http\Controllers\Pdf\SaleLayoutPdf;
use App\Http\Controllers\Pdf\SaleTicketPdf;
use App\Models\AfipTicket;
use App\Models\Sale;
use Carbon\Carbon;
use Database\Seeders\testing\TestingFerreteriaSeeder;
use Illuminate\Support\Facades\DB;

/**
 * Archivo 3 — CA7 a CA13: facturas fiscales descargadas desde el sistema. El nombre es «Receptor - Tipo Letra
 * PPPPP-NNNNNNNN.pdf» (receptor del comprobante, tipo por `cbte_tipo`, letra, punto de venta y número a 5 y 8
 * dígitos) y nombra la factura que el PDF imprime de verdad.
 *
 * Puntos de entrada cubiertos: `sale/pdf/{id}?afip_ticket_id=` (clásico y con diseño de página), el mismo con
 * `origin=tienda` (factura detectada por CAE), `sale/afip-ticket-pdf/{ticket}` y `sale/afip-ticket-a4-pdf/{ticket}`.
 * Todo lo que dibuja una factura va dentro de `sin_red_https()` (el QR sale a api.qrserver.com).
 *
 * Antes de implementar, estos tests tienen que fallar por la columna inexistente
 * (`Unknown column 'pdf_name_extended_with_client_and_num'`).
 *
 * IMPORTANTE: PHP 7.4 estricto (nada de sintaxis de PHP 8).
 *
 * @group sales
 * @group pdf_nombres_extendidos
 */
class Facturas_Test extends PdfNombresExtendidosTestCase
{
    /**
     * Nombre esperado de la factura A número 27, punto de venta 1, del cliente de cuenta corriente.
     *
     * @return string
     */
    protected function nombre_de_la_factura_27()
    {
        return TestingFerreteriaSeeder::CLIENTE_CC.' - Factura A 00001-00000027.pdf';
    }

    /**
     * Pide `GET <url>` con la red de https cortada (el pie fiscal intenta bajar el QR) y devuelve lo emitido.
     *
     * @param  string  $url
     * @return array
     */
    protected function emitir_factura($url)
    {
        return $this->sin_red_https(function () use ($url) {
            return $this->emitir($url);
        });
    }

    /**
     * Venta a cuenta corriente con una factura A (punto de venta 1, número 27) y un perfil fiscal.
     *
     * @return array  `[$venta, $ticket, $perfil]`
     */
    protected function escena_de_factura()
    {
        $venta = $this->venta_a_cuenta_corriente($this->cliente_cc());
        $ticket = $this->factura_de($venta, 'A', 27, 1);
        $perfil = $this->perfil_fiscal();

        return [$venta, $ticket, $perfil];
    }

    /**
     * CA7 + CA20 — factura A4 clásica: `sale/pdf/{id}?pdf_column_profile_id=<fiscal>&afip_ticket_id=<A, pv 1, 27>`
     * da «Cliente Cuenta Corriente - Factura A 00001-00000027.pdf» (el `filename*` con `%20`); el cuerpo es el de
     * `NewSalePdf` y no cambia ninguna fila.
     *
     * @test
     */
    public function test_factura_a4_clasica()
    {
        list($venta, $ticket, $perfil) = $this->escena_de_factura();

        $this->opcion_extendida(true);

        $esperado = $this->sin_red_https(function () use ($venta, $perfil, $ticket) {
            return $this->pdf_clasico_de_venta($venta, $perfil->id, $ticket->id);
        });
        $antes = $this->foto_de_las_tablas();

        $emitido = $this->emitir_factura('sale/pdf/'.$venta->id.'?pdf_column_profile_id='.$perfil->id.'&afip_ticket_id='.$ticket->id);

        $this->assertSame(
            'Content-Disposition: inline; filename="Cliente Cuenta Corriente - Factura A 00001-00000027.pdf"; filename*=UTF-8\'\'Cliente%20Cuenta%20Corriente%20-%20Factura%20A%2000001-00000027.pdf',
            $emitido['headers'][1]
        );
        $this->assert_nombre($emitido, $this->nombre_de_la_factura_27());
        $this->assert_mismo_cuerpo($esperado, $emitido);
        $this->assertSame($antes, $this->foto_de_las_tablas(), 'Abrir la factura no escribe en la base.');
    }

    /**
     * CA8 — dos facturas de la misma venta (27 y 28, y otra de punto de venta 2) dan nombres distintos, cada uno
     * con su número y su punto de venta.
     *
     * @test
     */
    public function test_dos_facturas_de_la_misma_venta()
    {
        list($venta, $primera, $perfil) = $this->escena_de_factura();

        $segunda = $this->factura_de($venta, 'A', 28, 1);
        $tercera = $this->factura_de($venta, 'A', 27, 2);

        $this->opcion_extendida(true);

        $url = 'sale/pdf/'.$venta->id.'?pdf_column_profile_id='.$perfil->id.'&afip_ticket_id=';

        $emitido_1 = $this->emitir_factura($url.$primera->id);
        $emitido_2 = $this->emitir_factura($url.$segunda->id);
        $emitido_3 = $this->emitir_factura($url.$tercera->id);

        $this->assert_nombre($emitido_1, TestingFerreteriaSeeder::CLIENTE_CC.' - Factura A 00001-00000027.pdf');
        $this->assert_nombre($emitido_2, TestingFerreteriaSeeder::CLIENTE_CC.' - Factura A 00001-00000028.pdf');
        $this->assert_nombre($emitido_3, TestingFerreteriaSeeder::CLIENTE_CC.' - Factura A 00002-00000027.pdf');

        $this->assertCount(3, array_unique([$emitido_1['headers'][1], $emitido_2['headers'][1], $emitido_3['headers'][1]]), 'Tres facturas, tres nombres.');
    }

    /**
     * CA9 + CA20 — factura con diseño de página (`SaleLayoutPdf`): el mismo nombre que la clásica y el cuerpo es el
     * del render con diseño.
     *
     * @test
     */
    public function test_factura_con_diseno_de_pagina()
    {
        $venta = $this->venta_a_cuenta_corriente($this->cliente_cc());
        $ticket = $this->factura_de($venta, 'A', 27, 1);
        $perfil = $this->perfil_fiscal([], $this->diseno_de_remito_completo());

        $this->opcion_extendida(true);

        $esperado = $this->sin_red_https(function () use ($venta, $perfil, $ticket) {
            $con_diseno = SaleLayoutPdf::try_render(Sale::find($venta->id), $perfil, $ticket->id);

            $this->assertNotNull($con_diseno, 'Guarda: el diseño de la escena se dibuja.');

            return $con_diseno->Output('S');
        });

        $emitido = $this->emitir_factura('sale/pdf/'.$venta->id.'?pdf_column_profile_id='.$perfil->id.'&afip_ticket_id='.$ticket->id);

        $this->assert_nombre($emitido, $this->nombre_de_la_factura_27());
        $this->assert_mismo_cuerpo($esperado, $emitido, 'El contenido del PDF con diseño no cambia.');
    }

    /**
     * CA10 + CA20 — ticket de factura (`sale/afip-ticket-pdf/{ticket}`): el mismo nombre; el cuerpo es el de
     * `new SaleTicketPdf($venta, $ticket, false)`.
     *
     * @test
     */
    public function test_ticket_de_factura()
    {
        list($venta, $ticket) = $this->escena_de_factura();

        $this->opcion_extendida(true);

        $esperado = $this->sin_red_https(function () use ($venta, $ticket) {
            return (new SaleTicketPdf(Sale::find($venta->id), AfipTicket::find($ticket->id), false))->Output('S');
        });
        $antes = $this->foto_de_las_tablas();

        $emitido = $this->emitir_factura('sale/afip-ticket-pdf/'.$ticket->id);

        $this->assert_nombre($emitido, $this->nombre_de_la_factura_27());
        $this->assert_mismo_cuerpo($esperado, $emitido);
        $this->assertSame($antes, $this->foto_de_las_tablas(), 'Abrir el ticket de la factura no escribe en la base.');
    }

    /**
     * CA10 + CA20 — factura A4 directa (`sale/afip-ticket-a4-pdf/{ticket}`): el mismo nombre; el cuerpo es el de
     * `new SaleAfipTicketPdf($ticket, null, false)`.
     *
     * @test
     */
    public function test_factura_a4_directa()
    {
        list($venta, $ticket) = $this->escena_de_factura();

        $this->opcion_extendida(true);

        $esperado = $this->sin_red_https(function () use ($ticket) {
            return (new SaleAfipTicketPdf(AfipTicket::find($ticket->id), null, false))->Output('S');
        });

        $emitido = $this->emitir_factura('sale/afip-ticket-a4-pdf/'.$ticket->id);

        $this->assert_nombre($emitido, $this->nombre_de_la_factura_27());
        $this->assert_mismo_cuerpo($esperado, $emitido);
    }

    /**
     * CA11 — tienda con CAE: `sale/pdf/{id}?origin=tienda&token=…` con dos facturas con CAE nombra la PRIMERA por id
     * (la que el PDF imprime), no la segunda.
     *
     * @test
     */
    public function test_tienda_con_cae_nombra_la_factura_detectada()
    {
        $venta = $this->venta_a_cuenta_corriente($this->cliente_cc());
        $primera = $this->factura_de($venta, 'A', 27, 1);
        $segunda = $this->factura_de($venta, 'B', 28, 1);

        $this->assertLessThan($segunda->id, $primera->id, 'Guarda: la primera por id es la A 27.');

        $this->perfil_fiscal(['is_default_tienda' => true]);

        $this->opcion_extendida(true);

        DB::table('sale_pdf_access_tokens')->insert([
            'sale_id'    => $venta->id,
            'token'      => 'token-tienda-factura-extendida',
            'expires_at' => Carbon::now()->addMinutes(10),
            'created_at' => Carbon::now(),
            'updated_at' => Carbon::now(),
        ]);

        $esperado = $this->sin_red_https(function () use ($venta, $primera) {
            return $this->pdf_clasico_de_venta($venta, null, $primera->id, 'tienda');
        });

        $this->sin_sesion();

        $emitido = $this->emitir_factura('sale/pdf/'.$venta->id.'?origin=tienda&token=token-tienda-factura-extendida');

        $this->assert_nombre($emitido, $this->nombre_de_la_factura_27());
        $this->assert_mismo_cuerpo($esperado, $emitido);
    }

    /**
     * CA12 — receptor tercero (`receptor_doc_type = 80`, `receptor_name = «Peña & Hijos S.R.L.»`): el nombre lleva
     * al receptor del comprobante y no al cliente de la venta; el respaldo ASCII pierde la tilde y el
     * `filename*` va percent-encodeado.
     *
     * @test
     */
    public function test_factura_a_tercero_usa_el_receptor()
    {
        list($venta, $ticket, $perfil) = $this->escena_de_factura();

        DB::table('afip_tickets')->where('id', $ticket->id)->update([
            'receptor_doc_type' => '80',
            'receptor_name'     => 'Peña & Hijos S.R.L.',
            'cuit_cliente'      => '30711111118',
        ]);

        $this->opcion_extendida(true);

        $emitido = $this->emitir_factura('sale/pdf/'.$venta->id.'?pdf_column_profile_id='.$perfil->id.'&afip_ticket_id='.$ticket->id);

        $this->assert_nombre(
            $emitido,
            'Peña & Hijos S.R.L. - Factura A 00001-00000027.pdf',
            'Pena & Hijos S.R.L. - Factura A 00001-00000027.pdf'
        );
        $this->assertStringContainsString('filename*=UTF-8\'\'Pe%C3%B1a%20%26%20Hijos', $emitido['headers'][1]);
        $this->assertStringNotContainsString('Cliente Cuenta Corriente', $emitido['headers'][1], 'No se nombra al cliente de la venta.');
    }

    /**
     * CA13 — un `afip_ticket_id` de OTRA venta en un negocio sin perfil fiscal: el PDF no imprime ninguna factura
     * (sale el remito de siempre), así que no se inventa un nombre fiscal y sale el nombre de siempre; el cuerpo es el
     * de siempre. Ojo: con un perfil fiscal el `NewSalePdf` de hoy revienta con un ticket ajeno (medido: «Trying to
     * get property 'cbte_letra' of non-object»), por eso la escena borra los perfiles fiscales del dueño (dentro de la
     * transacción del test) antes de pedir el PDF.
     *
     * @test
     */
    public function test_factura_de_otra_venta_nombre_de_siempre()
    {
        $venta = $this->venta_a_cuenta_corriente($this->cliente_cc());
        $otra_venta = $this->venta_a_cuenta_corriente($this->cliente_cc(), ['total' => self::MONTO + 1, 'sub_total' => self::MONTO + 1]);
        $ajena = $this->factura_de($otra_venta, 'A', 99, 1);

        \App\Models\PdfColumnProfile::where('user_id', $this->comercio()->id)->where('model_name', 'sale')->where('is_afip_ticket', true)->get()->each(function ($perfil) {
            $perfil->delete();
        });

        $this->assertSame(0, \App\Models\PdfColumnProfile::where('user_id', $this->comercio()->id)->where('model_name', 'sale')->where('is_afip_ticket', true)->count(), 'Guarda: el dueño de la escena no tiene perfil fiscal.');

        $this->opcion_extendida(true);

        $esperado = $this->sin_red_https(function () use ($venta, $ajena) {
            return $this->pdf_clasico_de_venta($venta, null, $ajena->id);
        });

        $emitido = $this->emitir_factura('sale/pdf/'.$venta->id.'?afip_ticket_id='.$ajena->id);

        $this->assert_nombre_de_siempre($emitido);
        $this->assert_mismo_cuerpo($esperado, $emitido);
    }

    /**
     * CA13 — un ticket sin número fiscal armable (`cbte_numero` en 0 o `punto_venta` no numérico): nombre de
     * siempre, en `sale/pdf` y en `sale/afip-ticket-pdf`.
     *
     * @test
     */
    public function test_ticket_sin_numero_nombre_de_siempre()
    {
        list($venta, $ticket, $perfil) = $this->escena_de_factura();

        $this->opcion_extendida(true);

        // Control positivo: con número válido, el nombre fiscal sale.
        $this->assert_nombre(
            $this->emitir_factura('sale/afip-ticket-pdf/'.$ticket->id),
            $this->nombre_de_la_factura_27()
        );

        DB::table('afip_tickets')->where('id', $ticket->id)->update(['cbte_numero' => '0']);

        $this->assert_nombre_de_siempre($this->emitir_factura('sale/afip-ticket-pdf/'.$ticket->id));
        $this->assert_nombre_de_siempre($this->emitir_factura('sale/pdf/'.$venta->id.'?pdf_column_profile_id='.$perfil->id.'&afip_ticket_id='.$ticket->id));

        DB::table('afip_tickets')->where('id', $ticket->id)->update(['cbte_numero' => '27', 'punto_venta' => 'abc']);

        $this->assert_nombre_de_siempre($this->emitir_factura('sale/afip-ticket-pdf/'.$ticket->id));
    }
}
