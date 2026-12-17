<?php

namespace Tests\Feature\PdfPrecioConDescuento;

use App\Http\Controllers\Helpers\AfipHelper;
use App\Http\Controllers\Pdf\SaleAfipTicketPdf;
use App\Models\AfipTicket;
use App\Models\PdfColumnProfile;
use App\Services\PdfColumnService;

/**
 * Archivo 3 — CA8, CA9 y CA10 (facturas): la opción prendida cambia SÓLO la columna «Precio» (`item_price`) de una
 * factura; los importes fiscales (neto, IVA, total con IVA), el pie fiscal (Neto Gravado, IVA por alícuota, Importe
 * Total, CAE) y el Sub total del renglón son idénticos con la opción apagada y prendida.
 *
 * Reglas fiscales que fijan estos tests (PLAN §2.3):
 *  - «Pre s/IVA» y «Pre c/IVA» con `afip_helper` en pesos YA traen el descuento del renglón por la cuenta fiscal
 *    (`AfipItemCalculator`): no se tocan, para no descontar dos veces.
 *  - «Pre c/IVA» y «Pre s/IVA» en el camino de respaldo (sin helper o en dólares) sí aplican el descuento del
 *    renglón, porque su Sub total también lo resta.
 *  - La factura A4 sin perfil de columnas (`SaleAfipTicketPdf` sin perfil) es la cuenta fiscal pura: el PDF sale
 *    igual con la opción prendida y apagada.
 *
 * Todo lo que dibuja una factura va dentro de `sin_red_https()` (el QR sale a api.qrserver.com). Antes de
 * implementar estos tests fallan por la columna inexistente (`Unknown column 'pdf_unit_price_with_line_discount'`)
 * o, los de contexto, por «$611» donde se espera «$562,12».
 *
 * IMPORTANTE: PHP 7.4 estricto (nada de sintaxis de PHP 8).
 *
 * @group sales
 * @group facturacion
 * @group pdf_precio_con_descuento
 */
class Facturas_Test extends PdfPrecioConDescuentoTestCase
{
    /**
     * Los dos motores de PDF de una factura emitida desde el sistema.
     *
     * @return array<string, array>
     */
    public function motores()
    {
        return [
            'remito clasico (NewSalePdf)'      => ['clasico'],
            'diseno de pagina (SaleLayoutPdf)' => ['diseno'],
        ];
    }

    /**
     * Cada letra de factura con cada motor (la «Precio» + «Sub total» de CA9).
     *
     * @return array<string, array>
     */
    public function motores_y_letras()
    {
        return [
            'B con NewSalePdf'    => ['clasico', 'B'],
            'B con SaleLayoutPdf' => ['diseno', 'B'],
            'C con NewSalePdf'    => ['clasico', 'C'],
            'C con SaleLayoutPdf' => ['diseno', 'C'],
        ];
    }

    /**
     * Perfil fiscal del dueño con las columnas pedidas, para el motor pedido (con diseño de totales para
     * `SaleLayoutPdf`, sin diseño de página para `NewSalePdf`).
     *
     * @param  string  $motor
     * @param  array   $columnas
     * @return \App\Models\PdfColumnProfile
     */
    protected function perfil_fiscal_para($motor, array $columnas)
    {
        return $this->perfil_con_columnas($columnas, ['is_afip_ticket' => true], $motor === 'diseno' ? $this->diseno_de_totales() : null);
    }

    /**
     * Pide los textos de una factura con la red de https cortada (el pie fiscal intenta bajar el QR).
     *
     * @param  string                          $motor
     * @param  \App\Models\Sale                $venta
     * @param  \App\Models\PdfColumnProfile    $perfil
     * @param  \App\Models\AfipTicket          $factura
     * @return array<int, string>
     */
    protected function textos_de_factura($motor, $venta, $perfil, $factura)
    {
        return $this->sin_red_https(function () use ($motor, $venta, $perfil, $factura) {
            return $this->textos_de_venta($motor, $venta, $perfil, $factura);
        });
    }

    /**
     * El `AfipHelper` en memoria que arma el PDF fiscal para una venta (sin persistir el comprobante), con la letra
     * pedida: nada del camino bajo prueba vuelve a leer el `AfipTicket` de la base.
     *
     * @param  \App\Models\Sale  $venta
     * @param  string            $letra
     * @return \App\Http\Controllers\Helpers\AfipHelper
     */
    protected function afip_helper_de($venta, $letra = 'B')
    {
        $tipos = ['A' => 1, 'B' => 6, 'C' => 11];

        $ticket = new AfipTicket(['cbte_letra' => $letra, 'cbte_tipo' => $tipos[$letra]]);

        return new AfipHelper($ticket, $venta->articles, $venta->services, $this->comercio(), $venta);
    }

    /**
     * CA8 — factura A con desglose de IVA y dos alícuotas (R1 al 21 % y R2 al 10,5 %), diseño fiscal con «Pre s/IVA»,
     * «Imp IVA», «Total c/IVA» y «Precio»: apagada, «Pre s/IVA» es «$464,56» y «$12.001,04» y «Precio» «$611» y
     * «$14.414,29»; prendida, «Precio» pasa a «$562,12» y «$13.261,15» y TODO lo demás (neto, IVA, total con IVA y
     * el pie fiscal con las dos alícuotas) es idéntico.
     *
     * @test
     * @dataProvider motores
     *
     * @param  string  $motor
     * @return void
     */
    public function test_factura_a_con_desglose_y_dos_alicuotas($motor)
    {
        $venta = $this->venta_con_renglones($this->renglones_del_comprobante());
        $factura = $this->factura_de($venta, 'A');
        $perfil = $this->perfil_fiscal_para($motor, [
            'row_index'              => 8,
            'item_name'              => 40,
            'item_amount'            => 12,
            'item_price'             => 24,
            'item_price_without_iva' => 26,
            'item_iva_amount'        => 26,
            'item_subtotal_with_iva' => 30,
        ]);

        $apagada = $this->textos_de_factura($motor, $venta, $perfil, $factura);

        $r1 = $this->celdas_del_renglon($apagada, 'Renglon R1', 3);
        $r2 = $this->celdas_del_renglon($apagada, 'Renglon R2', 3);

        $this->assertSame(['15', '$611', '$464,56'], array_slice($r1, 1), 'Hoy: R1 con «Pre s/IVA» ya con el descuento del renglón.');
        $this->assertSame(['2', '$14.414,29', '$12.001,04'], array_slice($r2, 1), 'Hoy: R2 (10,5 %).');
        $this->assertStringContainsString('34.954,09', implode(' | ', $apagada), 'Guarda: el pie fiscal imprime el Importe Total del comprobante.');

        $this->prender_opcion();

        $prendida = $this->textos_de_factura($motor, $venta, $perfil, $factura);

        $this->assertSame(['15', '$562,12', '$464,56'], array_slice($this->celdas_del_renglon($prendida, 'Renglon R1', 3), 1), 'R1: sólo «Precio» cambia; «Pre s/IVA» igual.');
        $this->assertSame(['2', '$13.261,15', '$12.001,04'], array_slice($this->celdas_del_renglon($prendida, 'Renglon R2', 3), 1), 'R2: sólo «Precio» cambia; «Pre s/IVA» igual.');

        // «Imp IVA», «Total c/IVA» y el pie fiscal (Neto Gravado, IVA 21 %, IVA 10,5 %, Importe Total): idénticos.
        $this->assert_solo_cambian_los_precios($apagada, $prendida, [
            ['$611', '$562,12'],
            ['$14.414,29', '$13.261,15'],
        ]);
    }

    /**
     * CA9 — factura B y factura C con diseño «Precio» + «Sub total»: apagada «$611» y «$14.414,29»; prendida
     * «$562,12» y «$13.261,15»; Sub total «$8.431,80» y «$26.522,29» en las dos; el pie fiscal es idéntico.
     *
     * @test
     * @dataProvider motores_y_letras
     *
     * @param  string  $motor
     * @param  string  $letra
     * @return void
     */
    public function test_factura_b_y_c_con_columna_precio($motor, $letra)
    {
        $venta = $this->venta_con_renglones($this->renglones_del_comprobante());
        $factura = $this->factura_de($venta, $letra);
        $perfil = $this->perfil_fiscal_para($motor, [
            'row_index'     => 8,
            'item_name'     => 60,
            'item_amount'   => 15,
            'item_price'    => 30,
            'item_subtotal' => 30,
        ]);

        $apagada = $this->textos_de_factura($motor, $venta, $perfil, $factura);

        $this->assertSame(['15', '$611', '$8.431,80'], array_slice($this->celdas_del_renglon($apagada, 'Renglon R1', 3), 1), 'Hoy: R1.');
        $this->assertSame(['2', '$14.414,29', '$26.522,29'], array_slice($this->celdas_del_renglon($apagada, 'Renglon R2', 3), 1), 'Hoy: R2.');
        $this->assertStringContainsString('34.954,09', implode(' | ', $apagada), 'Guarda: el pie fiscal imprime el Importe Total del comprobante.');

        $this->prender_opcion();

        $prendida = $this->textos_de_factura($motor, $venta, $perfil, $factura);

        $this->assertSame(['15', '$562,12', '$8.431,80'], array_slice($this->celdas_del_renglon($prendida, 'Renglon R1', 3), 1), 'R1 de la factura '.$letra.'.');
        $this->assertSame(['2', '$13.261,15', '$26.522,29'], array_slice($this->celdas_del_renglon($prendida, 'Renglon R2', 3), 1), 'R2 de la factura '.$letra.'.');

        $this->assert_solo_cambian_los_precios($apagada, $prendida, [
            ['$611', '$562,12'],
            ['$14.414,29', '$13.261,15'],
        ]);
    }

    /**
     * CA9 — la factura A4 SIN perfil de columnas (`SaleAfipTicketPdf`, camino fiscal puro: Precio Unit y Subtotal
     * salen del mismo cálculo de `AfipItemCalculator`) produce el mismo PDF byte a byte (sin la fecha de creación)
     * con la opción prendida y apagada. Ojo de armado: el negocio del fixture no puede tener un perfil fiscal, o el
     * camino «con perfil» tomaría el pedido.
     *
     * @test
     */
    public function test_factura_a4_sin_perfil_es_igual_prendida_y_apagada()
    {
        $venta = $this->venta_con_renglones($this->renglones_del_comprobante());
        $factura = $this->factura_de($venta, 'A');

        PdfColumnProfile::where('user_id', $this->comercio()->id)->where('model_name', 'sale')->where('is_afip_ticket', true)->get()->each(function ($perfil) {
            $perfil->delete();
        });

        $this->assertSame(0, PdfColumnProfile::where('user_id', $this->comercio()->id)->where('model_name', 'sale')->where('is_afip_ticket', true)->count(), 'Guarda: el negocio no tiene perfil fiscal.');

        $apagada = $this->sin_red_https(function () use ($factura) {
            return (new SaleAfipTicketPdf(AfipTicket::find($factura->id), null, false))->Output('S');
        });

        $this->assertStringStartsWith('%PDF', $apagada, 'Guarda: la factura A4 se armó.');

        $this->prender_opcion();

        $prendida = $this->sin_red_https(function () use ($factura) {
            return (new SaleAfipTicketPdf(AfipTicket::find($factura->id), null, false))->Output('S');
        });

        $this->assertSame($this->sin_fecha_de_creacion($apagada), $this->sin_fecha_de_creacion($prendida), 'La factura A4 sin perfil no cambia con la opción.');
    }

    /**
     * CA9 (camino 3a) — la factura A4 CON perfil de columnas JSON (`SaleAfipTicketPdf::get_profile_column_value`) sí
     * pasa la clave a `resolve_value`: «Precio» (`item_price`) muestra el unitario descontado y «Sub total» sigue
     * igual. El perfil se guarda con sus columnas en el JSON `columns`, que es lo que lee ese PDF.
     *
     * @test
     */
    public function test_factura_a4_con_perfil_de_columnas_muestra_el_precio_descontado()
    {
        $venta = $this->venta_con_renglones($this->renglones_del_comprobante());
        $factura = $this->factura_de($venta, 'A');

        PdfColumnProfile::where('user_id', $this->comercio()->id)->where('model_name', 'sale')->where('is_afip_ticket', true)->get()->each(function ($perfil) {
            $perfil->delete();
        });

        $columnas = [];
        $orden = 1;

        foreach (['item_name' => 'Producto', 'item_price' => 'Precio', 'item_subtotal' => 'Sub total'] as $resolver => $etiqueta) {
            $columnas[] = [
                'key'            => $resolver,
                'label'          => $etiqueta,
                'value_resolver' => $resolver,
                'visible'        => true,
                'width'          => 60,
                'order'          => $orden++,
                'wrap_content'   => false,
            ];
        }

        $perfil = PdfColumnProfile::create([
            'user_id'            => $this->comercio()->id,
            'model_name'         => 'sale',
            'name'               => 'zz Factura A4 con perfil '.uniqid(),
            'paper_width_mm'     => 210,
            'printable_width_mm' => 210,
            'margin_mm'          => 5,
            'columns'            => $columnas,
            'is_afip_ticket'     => true,
        ]);

        $armar = function () use ($factura, $perfil) {
            return $this->sin_red_https(function () use ($factura, $perfil) {
                $pdf = new SaleAfipTicketPdf(AfipTicket::find($factura->id), $perfil->id, false);
                $pdf->SetCompression(false);

                return $this->textos($pdf->Output('S'));
            });
        };

        $apagada = $armar();

        $this->assertSame(['$611', '$8.431,80'], array_slice($this->celdas_del_renglon($apagada, 'Renglon R1', 2), 1), 'Hoy: R1.');

        $this->prender_opcion();

        $prendida = $armar();

        $this->assertSame(['$562,12', '$8.431,80'], array_slice($this->celdas_del_renglon($prendida, 'Renglon R1', 2), 1), 'R1: Precio descontado, Sub total igual.');
        $this->assertSame(['$13.261,15', '$26.522,29'], array_slice($this->celdas_del_renglon($prendida, 'Renglon R2', 2), 1), 'R2.');

        $this->assert_solo_cambian_los_precios($apagada, $prendida, [
            ['$611', '$562,12'],
            ['$14.414,29', '$13.261,15'],
        ]);
    }

    /**
     * CA10 (resolve_value) — moneda extranjera: venta en USD (cotización 1.000) con R1 y factura B. «Pre c/IVA» y
     * «Pre s/IVA» caen al respaldo del pivot (`$es_usd`) y, con la clave, aplican el descuento del renglón en la
     * moneda de la venta: «$611.000» -> «$562.120». «Total c/IVA» es «$8.431.800» con y sin la clave.
     *
     * @test
     */
    public function test_moneda_extranjera()
    {
        $venta = $this->venta_con_renglones([$this->renglones_del_comprobante()[0]], 2, 1000);
        $helper = $this->afip_helper_de($venta, 'B');
        $item = $venta->articles->first();
        $neto_con_descuento = round((float) $item->pivot->price_sin_iva - (float) $item->pivot->price_sin_iva * 8 / 100, 4);

        // Hoy (sin clave y con la clave en false): el precio del pivot sin descuento.
        foreach ([null, false] as $clave) {
            $contexto = $this->contexto_del_renglon($venta, 'Renglon R1', $clave, $helper);

            $this->assertSame('$611.000', PdfColumnService::resolve_value('item_price_with_iva', $contexto), 'Hoy: «Pre c/IVA» en USD.');
            $this->assertSame('$8.431.800', PdfColumnService::resolve_value('item_subtotal_with_iva', $contexto), 'Hoy: «Total c/IVA» en USD.');
        }

        $contexto = $this->contexto_del_renglon($venta, 'Renglon R1', true, $helper);

        $this->assertSame('$562.120', PdfColumnService::resolve_value('item_price_with_iva', $contexto), '«Pre c/IVA» en USD con el descuento del renglón.');
        $this->assertSame('$562.120', PdfColumnService::resolve_value('item_price', $contexto), '«Precio» en USD con el descuento del renglón.');
        $this->assertSame($this->en_pesos($neto_con_descuento * 1000), PdfColumnService::resolve_value('item_price_without_iva', $contexto), '«Pre s/IVA» en USD (respaldo del pivot) con el descuento del renglón.');
        $this->assertSame('$8.431.800', PdfColumnService::resolve_value('item_subtotal_with_iva', $contexto), '«Total c/IVA» no cambia.');
    }

    /**
     * CA8/CA10 (resolve_value) — con `afip_helper` en pesos los resolvers fiscales conservan su valor (la cuenta
     * fiscal ya descuenta el renglón): «Pre s/IVA» «$464,56» y «$12.001,04», «Pre c/IVA» y «Total c/IVA» iguales con
     * y sin la clave; sólo `item_price` cambia a «$562,12» / «$13.261,15». Evita descontar dos veces.
     *
     * @test
     */
    public function test_los_resolvers_fiscales_en_pesos_no_cambian_con_la_clave()
    {
        $venta = $this->venta_con_renglones($this->renglones_del_comprobante());
        $helper = $this->afip_helper_de($venta, 'A');

        $fiscales = ['item_price_without_iva', 'item_price_with_iva', 'item_iva_amount', 'item_subtotal_without_iva', 'item_subtotal_with_iva'];

        foreach (['Renglon R1', 'Renglon R2'] as $nombre) {
            foreach ($fiscales as $resolver) {
                $sin_clave = PdfColumnService::resolve_value($resolver, $this->contexto_del_renglon($venta, $nombre, null, $helper));
                $con_clave = PdfColumnService::resolve_value($resolver, $this->contexto_del_renglon($venta, $nombre, true, $helper));

                $this->assertNotSame('', $sin_clave, $nombre.' '.$resolver.': guarda, la celda fiscal tiene valor.');
                $this->assertSame($sin_clave, $con_clave, $nombre.' '.$resolver.': el importe fiscal no cambia con la clave.');
            }
        }

        $this->assertSame('$464,56', PdfColumnService::resolve_value('item_price_without_iva', $this->contexto_del_renglon($venta, 'Renglon R1', true, $helper)), '«Pre s/IVA» R1.');
        $this->assertSame('$12.001,04', PdfColumnService::resolve_value('item_price_without_iva', $this->contexto_del_renglon($venta, 'Renglon R2', true, $helper)), '«Pre s/IVA» R2.');

        $this->assertSame('$562,12', PdfColumnService::resolve_value('item_price', $this->contexto_del_renglon($venta, 'Renglon R1', true, $helper)), '«Precio» R1 sí cambia.');
        $this->assertSame('$13.261,15', PdfColumnService::resolve_value('item_price', $this->contexto_del_renglon($venta, 'Renglon R2', true, $helper)), '«Precio» R2 sí cambia.');
    }

    /**
     * CA8/§2.3 (resolve_value) — sin comprobante (sin `afip_helper`) los respaldos de las columnas fiscales SÍ
     * aplican el descuento, porque sus subtotales de respaldo lo restan: «Pre c/IVA» «$562,12» (el unitario del pivot
     * con el 8 %) y «Pre s/IVA» el neto del pivot con el 8 %. Con la clave en false o ausente, el valor de hoy.
     *
     * @test
     */
    public function test_los_respaldos_sin_comprobante_aplican_el_descuento()
    {
        $venta = $this->venta_con_renglones([$this->renglones_del_comprobante()[0]]);
        $item = $venta->articles->first();
        $neto = (float) $item->pivot->price_sin_iva;
        $neto_con_descuento = round($neto - $neto * 8 / 100, 4);

        $hoy_con_iva = PdfColumnService::resolve_value('item_price_with_iva', $this->contexto_del_renglon($venta, 'Renglon R1'));
        $hoy_sin_iva = PdfColumnService::resolve_value('item_price_without_iva', $this->contexto_del_renglon($venta, 'Renglon R1'));

        $this->assertSame('$611', $hoy_con_iva, 'Hoy: «Pre c/IVA» sin comprobante es el unitario del pivot.');
        $this->assertSame($this->en_pesos($neto), $hoy_sin_iva, 'Hoy: «Pre s/IVA» sin comprobante es el neto congelado del pivot.');
        $this->assertSame($hoy_con_iva, PdfColumnService::resolve_value('item_price_with_iva', $this->contexto_del_renglon($venta, 'Renglon R1', false)), 'Con la clave en false, igual que hoy.');

        $contexto = $this->contexto_del_renglon($venta, 'Renglon R1', true);

        $this->assertSame('$562,12', PdfColumnService::resolve_value('item_price_with_iva', $contexto), '«Pre c/IVA» de respaldo con el descuento.');
        $this->assertSame($this->en_pesos($neto_con_descuento), PdfColumnService::resolve_value('item_price_without_iva', $contexto), '«Pre s/IVA» de respaldo con el descuento.');
    }
}
