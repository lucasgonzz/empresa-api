<?php

namespace Tests\Feature\PdfPrecioConDescuento;

use App\Http\Controllers\Pdf\SaleTicketPdf;
use App\Http\Controllers\Pdf\Ticket\TicketComanderaEscPos;
use App\Models\Sale;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Pdf\Concerns\PerfilesDeTicketDeComandera;

/**
 * Archivo 5 — CA13: los tickets.
 *
 *  - Ticket de venta de 80 mm (`SaleTicketPdf`): el renglón de un ARTÍCULO ya imprime hoy el unitario con el
 *    descuento del renglón (siempre, sin opción), así que con la opción prendida NO se descuenta dos veces: sigue
 *    «$562,12». Un SERVICIO imprime hoy el precio sin descuento y, con la opción prendida, el descontado
 *    («$1.000» -> «$900»). El total del renglón y del ticket no cambian.
 *  - Ticket de comandera (`TicketComanderaEscPos`) con la columna «Precio» (`item_price`): muestra el unitario con
 *    el descuento prendida y el de siempre apagada; el Sub total no cambia.
 *
 * Cada test mide primero con la opción APAGADA (valida el armado) y recién después la prende: antes de implementar
 * eso falla con «Unknown column 'pdf_unit_price_with_line_discount'».
 *
 * IMPORTANTE: PHP 7.4 estricto (nada de sintaxis de PHP 8).
 *
 * @group sales
 * @group pdf-ticket-comandera
 * @group pdf_precio_con_descuento
 */
class Tickets_Test extends PdfPrecioConDescuentoTestCase
{
    use PerfilesDeTicketDeComandera;

    /**
     * Los textos que dibuja el ticket de venta de 80 mm (`SaleTicketPdf`) del dueño logueado. Relee la venta con todo
     * lo que usa el endpoint de impresión y deja el ancho del ticket en 80 mm (con menos de 60 el ticket no imprime
     * la columna de precio unitario).
     *
     * @param  \App\Models\Sale  $venta
     * @return array<int, string>
     */
    protected function textos_del_ticket($venta)
    {
        DB::table('users')->where('id', $this->comercio()->id)->update(['sale_ticket_width' => 80]);

        $pdf = new SaleTicketPdf(Sale::withAll()->find($venta->id), null, false);
        $pdf->SetCompression(false);

        return $this->textos($pdf->Output('S'));
    }

    /**
     * El precio unitario y el total de un renglón del ticket: los dos primeros importes («$…») que siguen al nombre.
     * El nombre y la cantidad («(15.00)») se parten en celdas de texto aparte según el ancho del rollo, así que se
     * descartan todas las celdas que no son un importe.
     *
     * @param  array<int, string>  $textos
     * @param  string              $nombre
     * @return array<int, string>
     */
    protected function importes_del_renglon(array $textos, $nombre)
    {
        $importes = array_values(array_filter($this->celdas_del_renglon($textos, $nombre, 5), function ($celda) {
            return strpos($celda, '$') === 0;
        }));

        return array_slice($importes, 0, 2);
    }

    /**
     * CA13 — ticket de 80 mm: el artículo R1 (15 × $611 con 8 %) muestra «$562,12» con la opción apagada Y prendida
     * (ya viene descontado: sin doble descuento) y total «$8.431,80»; el servicio de $1.000 con 10 % muestra
     * «$1.000» apagada y «$900» prendida, con total «$900» en las dos; el total del ticket es el mismo.
     *
     * @test
     */
    public function test_ticket_80mm_articulo_sin_doble_descuento_y_servicio_descontado()
    {
        $venta = $this->venta_con_renglones([$this->renglones_del_comprobante()[0]]);
        $venta = $this->con_servicio($venta, 'Servicio X', 1000, 10);

        $apagada = $this->textos_del_ticket($venta);

        $this->assertSame(['$562,12', '$8.431,80'], $this->importes_del_renglon($apagada, 'Renglon R1'), 'Hoy: el artículo ya muestra el unitario con el descuento.');
        $this->assertSame(['$1.000', '$900'], $this->importes_del_renglon($apagada, 'Servicio X'), 'Hoy: el servicio muestra el precio sin descuento y el total con descuento.');

        $this->prender_opcion();

        $prendida = $this->textos_del_ticket($venta);

        $this->assertSame(['$562,12', '$8.431,80'], $this->importes_del_renglon($prendida, 'Renglon R1'), 'El artículo NO se descuenta dos veces.');
        $this->assertSame(['$900', '$900'], $this->importes_del_renglon($prendida, 'Servicio X'), 'El servicio muestra el unitario con el 10 %.');

        $this->assert_solo_cambian_los_precios($apagada, $prendida, [['$1.000', '$900']], 'El total del renglón y del ticket no cambian.');
    }

    /**
     * CA13 — ticket de comandera con la columna «Precio» (`item_price`): apagada, el precio de siempre («611»);
     * prendida, el unitario con el descuento («562,12»); el Sub total («8.431,80») es el mismo.
     *
     * @test
     */
    public function test_ticket_de_comandera_columna_precio()
    {
        $venta = $this->venta_con_renglones([$this->renglones_del_comprobante()[0]]);
        $perfil = $this->perfil_de_ticket($this->comercio()->id, false, [], 80, null);

        $lineas = function () use ($venta, $perfil) {
            return (new TicketComanderaEscPos(Sale::find($venta->id), $perfil, null, null))->lineas();
        };

        $lineas_apagada = $lineas();
        $apagada = implode("\n", $lineas_apagada);

        $this->assertStringContainsString('Renglon R1', $apagada, 'Guarda: el ticket imprime el renglón.');
        $this->assertStringContainsString('611', $apagada, 'Hoy: el precio sin descuento.');
        $this->assertStringContainsString('8.431,80', $apagada, 'Hoy: el Sub total con descuento.');
        $this->assertStringNotContainsString('562,12', $apagada, 'Hoy: nada de unitario descontado.');

        $this->prender_opcion();

        $lineas_prendida = $lineas();
        $prendida = implode("\n", $lineas_prendida);

        $this->assertStringContainsString('562,12', $prendida, 'El Precio lleva el descuento del renglón.');
        $this->assertStringContainsString('8.431,80', $prendida, 'El Sub total no cambia.');
        $this->assertCount(count($lineas_apagada), $lineas_prendida, 'El ticket tiene las mismas líneas: sólo cambia el número de la columna Precio.');
    }
}
