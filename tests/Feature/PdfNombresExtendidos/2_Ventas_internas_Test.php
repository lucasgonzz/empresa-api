<?php

namespace Tests\Feature\PdfNombresExtendidos;

use App\Http\Controllers\Pdf\SaleTicketPdf;
use App\Models\Sale;
use Carbon\Carbon;
use Database\Seeders\testing\TestingFerreteriaSeeder;
use Illuminate\Support\Facades\DB;

/**
 * Archivo 2 — CA3 a CA6 y CA11 (tienda sin CAE): con la opción NUEVA prendida, el comprobante interno de una venta
 * (de contado o a cuenta corriente) y el ticket de venta sugieren «Cliente - Venta N.pdf».
 *
 * Todo se pide por el controlador real (`GET sale/pdf/{id}` y `GET sale/sale-ticket-pdf/{id}`) y se lee lo que
 * emitió por el seam `SalePdfFileNameHelper::$emission_capture`. Los casos que esperan «nombre de siempre» con la
 * opción nueva prendida pasan por el seam con las cuatro cabeceras de `doc.pdf`.
 *
 * Antes de implementar, estos tests tienen que fallar por la columna inexistente
 * (`Unknown column 'pdf_name_extended_with_client_and_num'`).
 *
 * IMPORTANTE: PHP 7.4 estricto (nada de sintaxis de PHP 8).
 *
 * @group sales
 * @group pdf_nombres_extendidos
 */
class Ventas_internas_Test extends PdfNombresExtendidosTestCase
{
    /**
     * Nombre esperado de una venta del cliente de cuenta corriente del fixture.
     *
     * @param  \App\Models\Sale  $venta
     * @return string
     */
    protected function nombre_de_la_venta($venta)
    {
        return TestingFerreteriaSeeder::CLIENTE_CC.' - Venta '.$venta->num.'.pdf';
    }

    /**
     * CA3 + CA20 — venta DE CONTADO con cliente (sin débito en cuenta corriente) y la opción previa apagada:
     * «Cliente Cuenta Corriente - Venta N.pdf» con `filename` y `filename*` exactos; el cuerpo es el PDF de
     * siempre y no cambia ninguna fila.
     *
     * @test
     */
    public function test_contado_con_cliente()
    {
        $venta = $this->venta_de_contado_con_cliente();

        $this->opcion(false);
        $this->opcion_extendida(true);

        $esperado = $this->pdf_clasico_de_venta($venta);
        $antes = $this->foto_de_las_tablas();

        $emitido = $this->emitir('sale/pdf/'.$venta->id);

        $n = $venta->num;

        $this->assertSame([
            'Content-Type: application/pdf',
            'Content-Disposition: inline; filename="Cliente Cuenta Corriente - Venta '.$n.'.pdf"; filename*=UTF-8\'\'Cliente%20Cuenta%20Corriente%20-%20Venta%20'.$n.'.pdf',
            'Cache-Control: private, max-age=0, must-revalidate',
            'Pragma: public',
        ], $emitido['headers']);

        $this->assert_mismo_cuerpo($esperado, $emitido);
        $this->assertSame($antes, $this->foto_de_las_tablas(), 'Abrir el PDF no escribe en sales, afip_tickets, budgets ni current_acounts.');
    }

    /**
     * CA4 — venta sin cliente, o con un cliente sin nombre utilizable (`'  ///  '`): «Venta N.pdf».
     *
     * @test
     */
    public function test_sin_cliente_y_sin_nombre_utilizable()
    {
        $sin_cliente = $this->venta_sin_cliente();
        $con_cliente = $this->venta_de_contado_con_cliente();

        DB::table('clients')->where('id', $con_cliente->client_id)->update(['name' => '  ///  ']);

        $this->opcion_extendida(true);

        $emitido_1 = $this->emitir('sale/pdf/'.$sin_cliente->id);
        $emitido_2 = $this->emitir('sale/pdf/'.$con_cliente->id);

        $this->assert_nombre($emitido_1, 'Venta '.$sin_cliente->num.'.pdf');
        $this->assert_nombre($emitido_2, 'Venta '.$con_cliente->num.'.pdf');
    }

    /**
     * CA4 — una venta con `num = 0` no puede armar «Venta N»: sale con el nombre de siempre (`doc.pdf`).
     *
     * @test
     */
    public function test_sin_numero_nombre_de_siempre()
    {
        $venta = $this->venta_de_contado_con_cliente();

        DB::table('sales')->where('id', $venta->id)->update(['num' => 0]);

        $this->opcion_extendida(true);

        $emitido = $this->emitir('sale/pdf/'.$venta->id);

        $this->assert_nombre_de_siempre($emitido);
        $this->assertStringStartsWith('%PDF', $emitido['body']);
    }

    /**
     * CA5 — venta a cuenta corriente con la opción previa apagada y la nueva prendida: el mismo nombre que da la
     * previa («Cliente Cuenta Corriente - Venta N.pdf»).
     *
     * @test
     */
    public function test_cuenta_corriente_igual_que_la_previa()
    {
        $venta = $this->venta_a_cuenta_corriente($this->cliente_cc());

        $this->opcion(false);
        $this->opcion_extendida(true);

        $this->assert_nombre_del_cliente_cc($this->emitir('sale/pdf/'.$venta->id), $venta);
    }

    /**
     * CA6 + CA20 — ticket de venta (`sale/sale-ticket-pdf/{id}`): «Cliente - Venta N.pdf»; el cuerpo es el de
     * `new SaleTicketPdf($venta, null, false)` y no cambia ninguna fila. Contado y cuenta corriente.
     *
     * @test
     */
    public function test_ticket_de_venta()
    {
        $contado = $this->venta_de_contado_con_cliente();
        $cuenta = $this->venta_a_cuenta_corriente($this->cliente_cc(), ['total' => self::MONTO + 1, 'sub_total' => self::MONTO + 1]);

        $this->opcion_extendida(true);

        $esperado_contado = (new SaleTicketPdf(Sale::find($contado->id), null, false))->Output('S');
        $esperado_cuenta = (new SaleTicketPdf(Sale::find($cuenta->id), null, false))->Output('S');
        $antes = $this->foto_de_las_tablas();

        $emitido_contado = $this->emitir('sale/sale-ticket-pdf/'.$contado->id);
        $emitido_cuenta = $this->emitir('sale/sale-ticket-pdf/'.$cuenta->id);

        $this->assert_nombre($emitido_contado, $this->nombre_de_la_venta($contado));
        $this->assert_nombre($emitido_cuenta, $this->nombre_de_la_venta($cuenta));
        $this->assert_mismo_cuerpo($esperado_contado, $emitido_contado, 'El ticket de contado no cambia.');
        $this->assert_mismo_cuerpo($esperado_cuenta, $emitido_cuenta, 'El ticket de cuenta corriente no cambia.');
        $this->assertSame($antes, $this->foto_de_las_tablas(), 'Abrir el ticket no escribe en la base.');
    }

    /**
     * CA11 — `origin=tienda` con el token de un solo uso y la venta SIN CAE: sigue siendo el comprobante interno y
     * lleva el nombre de venta interna.
     *
     * @test
     */
    public function test_tienda_sin_cae()
    {
        $venta = $this->venta_de_contado_con_cliente();

        $this->assertSame(0, $venta->afip_tickets()->count(), 'Guarda: la venta de la escena no tiene factura.');

        $this->opcion_extendida(true);

        DB::table('sale_pdf_access_tokens')->insert([
            'sale_id'    => $venta->id,
            'token'      => 'token-tienda-nombres-extendidos',
            'expires_at' => Carbon::now()->addMinutes(10),
            'created_at' => Carbon::now(),
            'updated_at' => Carbon::now(),
        ]);

        $this->sin_sesion();

        $emitido = $this->emitir('sale/pdf/'.$venta->id.'?origin=tienda&token=token-tienda-nombres-extendidos');

        $this->assert_nombre($emitido, $this->nombre_de_la_venta($venta));
    }
}
