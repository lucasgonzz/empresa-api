<?php

namespace Tests\Feature\PdfPrecioConDescuento;

use App\Http\Controllers\Helpers\PdfDocument\BudgetPdfDocument;
use App\Http\Controllers\Helpers\PdfDocument\LineDiscountUnitPriceHelper;
use App\Http\Controllers\Pdf\BudgetPdf;
use App\Http\Controllers\Pdf\SaleAfipTicketPdf;
use App\Models\AfipTicket;
use App\Models\Budget;
use App\Models\PdfColumnProfile;
use App\Models\Sale;
use App\Services\PdfColumnService;

/**
 * Archivo 6 — CA14, CA15 y CA16: la opción apagada no cambia nada, los documentos históricos muestran su propio
 * dato y un negocio con la opción apagada no se entera de que otro la prendió.
 *
 * Antes de implementar estos tests tienen que fallar por la clase inexistente (`LineDiscountUnitPriceHelper`), por
 * la columna inexistente (`Unknown column 'pdf_unit_price_with_line_discount'`) o por «$611» donde se espera
 * «$562,12»; nunca por el armado del test.
 *
 * IMPORTANTE: PHP 7.4 estricto (nada de sintaxis de PHP 8).
 *
 * @group sales
 * @group pdf_precio_con_descuento
 */
class Apagada_historicos_y_aislamiento_Test extends PdfPrecioConDescuentoTestCase
{
    /**
     * Cada resolver de renglón de venta y su comportamiento esperado con la clave de contexto en true: `unitario`
     * (muestra el precio con el descuento del renglón) o `igual` (no puede cambiar: subtotales, IVA, cantidad,
     * columnas de descuento).
     *
     * @return array<string, array>
     */
    public function resolvers_de_venta()
    {
        return [
            'item_price'                => ['item_price', 'unitario'],
            'item_price_with_iva'       => ['item_price_with_iva', 'unitario'],
            'item_price_without_iva'    => ['item_price_without_iva', 'unitario'],
            'item_subtotal'             => ['item_subtotal', 'igual'],
            'item_subtotal_with_iva'    => ['item_subtotal_with_iva', 'igual'],
            'item_subtotal_without_iva' => ['item_subtotal_without_iva', 'igual'],
            'item_iva_amount'           => ['item_iva_amount', 'igual'],
            'item_discount_percentage'  => ['item_discount_percentage', 'igual'],
            'item_discount_total'       => ['item_discount_total', 'igual'],
            'item_amount'               => ['item_amount', 'igual'],
            'item_name'                 => ['item_name', 'igual'],
        ];
    }

    /**
     * CA14 (resolve_value, venta) — con la clave AUSENTE y con la clave en FALSE cada resolver de renglón devuelve el
     * mismo string de hoy (el negocio con la opción apagada no pasa la clave en true); y con la clave en TRUE sólo
     * cambian los tres resolvers de precio unitario sin comprobante, nunca los subtotales, el IVA ni las columnas de
     * descuento. La decisión del negocio, `enabled_for_user()`, es false mientras la opción esté apagada.
     *
     * @test
     * @dataProvider resolvers_de_venta
     *
     * @param  string  $resolver
     * @param  string  $esperado   'unitario' | 'igual'
     * @return void
     */
    public function test_resolve_value_sin_clave_y_con_false_son_iguales($resolver, $esperado)
    {
        $venta = $this->venta_con_renglones($this->renglones_del_comprobante());

        foreach (['Renglon R1', 'Renglon R2'] as $nombre) {
            $sin_clave = PdfColumnService::resolve_value($resolver, $this->contexto_del_renglon($venta, $nombre));
            $con_false = PdfColumnService::resolve_value($resolver, $this->contexto_del_renglon($venta, $nombre, false));
            $con_true = PdfColumnService::resolve_value($resolver, $this->contexto_del_renglon($venta, $nombre, true));

            $this->assertSame($sin_clave, $con_false, $nombre.' '.$resolver.': clave en false = clave ausente.');

            if ($esperado === 'unitario') {
                $this->assertNotSame($sin_clave, $con_true, $nombre.' '.$resolver.': con la clave en true muestra el unitario con el descuento.');
            } else {
                $this->assertSame($sin_clave, $con_true, $nombre.' '.$resolver.': no cambia con la clave.');
            }
        }

        // La decisión del negocio (la que arma la clave del contexto en cada PDF) es false mientras la opción esté apagada.
        $this->assertFalse(LineDiscountUnitPriceHelper::enabled_for_user($venta->user_id), 'Con la opción apagada la decisión del negocio es false.');
    }

    /**
     * CA14 (resolve_value, presupuesto) — los resolvers de presupuesto con diseño: sin clave y con la clave en false
     * son iguales; con la clave en true sólo cambia `document_item_price` (la bonificación del renglón) y no el
     * subtotal, la bonificación ni la cantidad.
     *
     * @test
     */
    public function test_resolve_value_de_presupuesto_sin_clave_y_con_false_son_iguales()
    {
        $this->usar_dueno_con_disenos();

        $presupuesto = $this->presupuesto_con_renglones($this->renglones_de_presupuesto(), ['total' => 35565.09]);
        $documento = new BudgetPdfDocument(Budget::find($presupuesto->id));
        $item = $documento->items()[0];

        $contexto = function ($clave) use ($documento, $item) {
            $base = ['item' => $item, 'index' => 1, 'document' => $documento, 'numbers' => \App\Http\Controllers\Helpers\Numbers::class];

            return is_null($clave) ? $base : array_merge($base, [self::CLAVE_DE_CONTEXTO => $clave]);
        };

        foreach (['document_item_subtotal', 'document_item_bonus', 'document_item_amount', 'document_item_name'] as $resolver) {
            $this->assertSame(
                PdfColumnService::resolve_value($resolver, $contexto(null)),
                PdfColumnService::resolve_value($resolver, $contexto(true)),
                $resolver.': no cambia con la clave.'
            );
        }

        $hoy = PdfColumnService::resolve_value('document_item_price', $contexto(null));

        $this->assertSame('$611', $hoy, 'Hoy: el precio sin bonificación.');
        $this->assertSame($hoy, PdfColumnService::resolve_value('document_item_price', $contexto(false)), 'Clave en false = clave ausente.');
        $this->assertSame('$562,12', PdfColumnService::resolve_value('document_item_price', $contexto(true)), 'Con la clave en true: el unitario con la bonificación del 8 %.');

        // La decisión del negocio es false mientras la opción esté apagada.
        $this->assertFalse(LineDiscountUnitPriceHelper::enabled_for_user($presupuesto->user_id), 'Con la opción apagada la decisión del negocio es false.');
    }

    /**
     * CA14 (PDF de venta) — una venta SIN ningún descuento de renglón imprime el mismo PDF byte a byte (sin la fecha de
     * creación) con la opción apagada y prendida, en los tres caminos de impresión de una venta: `NewSalePdf`,
     * `SaleLayoutPdf` y la factura A4 (`SaleAfipTicketPdf`) con y sin perfil de columnas. La opción prendida sin
     * descuento no puede mover ni un byte (ni columnas, ni fuentes, ni totales).
     *
     * @test
     */
    public function test_sin_descuento_de_renglon_los_pdf_de_venta_son_identicos_con_la_opcion_prendida()
    {
        $venta = $this->venta_con_renglones([
            ['nombre' => 'Renglon R3', 'price' => 611, 'amount' => 1, 'discount' => null],
            ['nombre' => 'Renglon R4', 'price' => 611, 'amount' => 1, 'discount' => 0],
        ]);
        $factura = $this->factura_de($venta, 'A');
        $perfil = $this->perfil_de_remito();
        $perfil_con_diseno = $this->perfil_de_remito([], $this->diseno_de_totales());
        $perfil_fiscal = $this->perfil_con_columnas(['row_index' => 8, 'item_name' => 60, 'item_amount' => 15, 'item_price' => 30, 'item_subtotal' => 30], ['is_afip_ticket' => true]);

        $armar = function () use ($venta, $factura, $perfil, $perfil_con_diseno, $perfil_fiscal) {
            return $this->sin_red_https(function () use ($venta, $factura, $perfil, $perfil_con_diseno, $perfil_fiscal) {
                return [
                    'NewSalePdf remito'          => $this->pdf_new_sale($venta, $perfil),
                    'SaleLayoutPdf'              => $this->pdf_de_venta($venta, $perfil_con_diseno),
                    'NewSalePdf factura'         => $this->pdf_new_sale($venta, $perfil_fiscal, $factura),
                    'SaleAfipTicketPdf con perfil' => (new SaleAfipTicketPdf(AfipTicket::find($factura->id), $perfil_fiscal->id, false))->Output('S'),
                ];
            });
        };

        $apagada = $armar();

        $this->prender_opcion();

        $prendida = $armar();

        foreach ($apagada as $nombre => $pdf) {
            $this->assertStringStartsWith('%PDF', $pdf, $nombre.': guarda, el PDF se armó.');
            $this->assertSame($this->sin_fecha_de_creacion($pdf), $this->sin_fecha_de_creacion($prendida[$nombre]), $nombre.': sin descuento de renglón el PDF es idéntico.');
        }

        // La factura A4 sin perfil de columnas (camino fiscal puro) tampoco se mueve.
        PdfColumnProfile::where('user_id', $this->comercio()->id)->where('model_name', 'sale')->where('is_afip_ticket', true)->get()->each(function ($p) {
            $p->delete();
        });

        $this->prender_opcion(false);

        $sin_perfil_apagada = $this->sin_red_https(function () use ($factura) {
            return (new SaleAfipTicketPdf(AfipTicket::find($factura->id), null, false))->Output('S');
        });

        $this->prender_opcion();

        $sin_perfil_prendida = $this->sin_red_https(function () use ($factura) {
            return (new SaleAfipTicketPdf(AfipTicket::find($factura->id), null, false))->Output('S');
        });

        $this->assertSame($this->sin_fecha_de_creacion($sin_perfil_apagada), $this->sin_fecha_de_creacion($sin_perfil_prendida), 'SaleAfipTicketPdf sin perfil: idéntico.');
    }

    /**
     * CA14 (PDF de presupuesto) — un presupuesto SIN bonificaciones imprime el mismo PDF byte a byte con la opción
     * apagada y prendida, con diseño (`ProfileDocumentPdf`) y sin diseño (`BudgetPdf`).
     *
     * @test
     */
    public function test_sin_bonificacion_los_pdf_de_presupuesto_son_identicos_con_la_opcion_prendida()
    {
        $this->usar_dueno_con_disenos();

        $presupuesto = $this->presupuesto_con_renglones([
            ['nombre' => 'Renglon R3', 'price' => 611, 'amount' => 1, 'bonus' => null],
            ['nombre' => 'Renglon R4', 'price' => 611, 'amount' => 1, 'bonus' => 0],
        ], ['total' => 611]);

        $armar = function () use ($presupuesto) {
            $legacy = new BudgetPdf(Budget::find($presupuesto->id), 1, 0, false);
            $legacy->SetCompression(false);

            return [
                'ProfileDocumentPdf' => $this->renderizar(new BudgetPdfDocument(Budget::find($presupuesto->id)), $this->diseno('budget', 'Presupuesto')),
                'BudgetPdf'          => $legacy->Output('S'),
            ];
        };

        $apagada = $armar();

        $this->prender_opcion();

        $prendida = $armar();

        foreach ($apagada as $nombre => $pdf) {
            $this->assertStringStartsWith('%PDF', $pdf, $nombre.': guarda, el PDF se armó.');
            $this->assertSame($this->sin_fecha_de_creacion($pdf), $this->sin_fecha_de_creacion($prendida[$nombre]), $nombre.': sin bonificación el PDF es idéntico.');
        }
    }

    /**
     * CA15 — documento histórico: un renglón viejo (sin `price_sin_iva`, sin `iva_percentage`, sin nombre propio) de
     * una venta cuyo artículo hoy vale $900. Apagada, el PDF muestra «$611» (el precio del renglón) en «Precio» y en
     * «Pre s/IVA» (sin comprobante cae al `price`, como hoy); prendida, «$562,12» en las dos: el dato sale del renglón
     * guardado, NUNCA del precio actual del artículo ($900 ni $828), y el Sub total «$8.431,80» no cambia.
     *
     * @test
     */
    public function test_documento_historico_usa_el_renglon_guardado()
    {
        $venta = $this->venta_con_renglones([[
            'nombre'   => 'Renglon R1',
            'price'    => 611,
            'amount'   => 15,
            'discount' => 8,
            'articulo' => ['price' => 900, 'final_price' => 900],
            'pivot'    => ['price_sin_iva' => null, 'iva_percentage' => null],
        ]]);

        $item = $venta->articles->first();

        $this->assertNull($item->pivot->price_sin_iva, 'Guarda: el renglón es histórico (sin neto congelado).');
        $this->assertNull($item->pivot->iva_percentage, 'Guarda: el renglón es histórico (sin alícuota).');
        $this->assertEquals(900, $item->final_price, 'Guarda: el artículo hoy vale otro precio.');

        $perfil = $this->perfil_con_columnas([
            'row_index'              => 8,
            'item_name'              => 50,
            'item_amount'            => 15,
            'item_price'             => 30,
            'item_price_without_iva' => 30,
            'item_subtotal'          => 30,
        ]);

        $apagada = $this->textos_de_venta('clasico', $venta, $perfil);

        $this->assertSame(['15', '$611', '$611', '$8.431,80'], array_slice($this->celdas_del_renglon($apagada, 'Renglon R1', 4), 1), 'Hoy: el precio del renglón en las dos columnas.');

        $this->prender_opcion();

        $prendida = $this->textos_de_venta('clasico', $venta, $perfil);

        $this->assertSame(['15', '$562,12', '$562,12', '$8.431,80'], array_slice($this->celdas_del_renglon($prendida, 'Renglon R1', 4), 1), 'Prendida: el dato sale del renglón guardado.');
        $this->assertNotContains('$900', $prendida, 'No se lee el precio actual del artículo.');
        $this->assertNotContains('$828', $prendida, 'No se descuenta sobre el precio actual del artículo (900 × 0,92).');
        $this->assert_solo_cambian_los_precios($apagada, $prendida, [['$611', '$562,12'], ['$611', '$562,12']]);
    }

    /**
     * CA15 — documento histórico de presupuesto: un renglón sin bonificación guardada (null) y uno con ella; el
     * precio sale del pivot aunque el artículo hoy valga otra cosa. Sin bonificación no se infiere ningún descuento.
     *
     * @test
     */
    public function test_presupuesto_historico_no_infiere_descuentos()
    {
        $this->usar_dueno_con_disenos();

        $presupuesto = $this->presupuesto_con_renglones([
            ['nombre' => 'Renglon R3', 'price' => 611, 'amount' => 1, 'bonus' => null],
        ], ['total' => 611]);

        foreach ($presupuesto->articles as $articulo) {
            $articulo->update(['price' => 900, 'final_price' => 900]);
        }

        $this->prender_opcion();

        $textos = $this->textos($this->renderizar(new BudgetPdfDocument(Budget::find($presupuesto->id)), $this->diseno('budget', 'Presupuesto')));

        $this->assertContains('$611', array_slice($this->celdas_del_renglon($textos, 'Renglon R3', 5), 1), 'Sin bonificación guardada, el precio del renglón no se toca.');
        $this->assertNotContains('$900', $textos, 'No se lee el precio actual del artículo.');
    }

    /**
     * CA16 — aislamiento entre negocios: el negocio A prendido y el negocio B apagado con los MISMOS datos. El PDF de B
     * muestra «$611»; el de A «$562,12»; una venta hecha por un empleado de A (sale con `user_id` del dueño y
     * `employee_id`) también muestra «$562,12»; y `enabled_for_user()` con un id inexistente devuelve false sin
     * excepción.
     *
     * @test
     */
    public function test_segundo_negocio_apagado_y_empleado_del_negocio_prendido()
    {
        $negocio_b = $this->crear_otro_dueno();
        $empleado = $this->crear_empleado();

        $renglon = [$this->renglones_del_comprobante()[0]];

        $venta_a = $this->venta_con_renglones($renglon);
        $venta_del_empleado = $this->venta_con_renglones($renglon, 1, null, ['employee_id' => $empleado->id]);
        $venta_b = $this->venta_con_renglones($renglon, 1, null, [], $negocio_b->id);

        $perfil_a = $this->perfil_de_remito();
        $perfil_b = $this->perfil_de_remito([], null, $negocio_b->id);

        // Antes de prender nada, los dos negocios imprimen lo mismo: «$611».
        $this->assertSame('$611', $this->celdas_del_renglon($this->textos_de_venta('clasico', $venta_a, $perfil_a), 'Renglon R1', 3)[2], 'Hoy, negocio A.');
        $this->assertSame('$611', $this->celdas_del_renglon($this->textos_de_venta('clasico', $venta_b, $perfil_b), 'Renglon R1', 3)[2], 'Hoy, negocio B.');

        $this->prender_opcion(true, $this->comercio()->id);

        $this->assertSame(1, $this->valor_de_la_opcion($this->comercio()->id), 'Guarda: A prendido.');
        $this->assertSame(0, $this->valor_de_la_opcion($negocio_b->id), 'Guarda: B apagado.');

        $this->assertSame('$562,12', $this->celdas_del_renglon($this->textos_de_venta('clasico', $venta_a, $perfil_a), 'Renglon R1', 3)[2], 'Negocio A prendido.');
        $this->assertSame('$562,12', $this->celdas_del_renglon($this->textos_de_venta('clasico', $venta_del_empleado, $perfil_a), 'Renglon R1', 3)[2], 'Venta de un empleado de A: manda la opción del dueño.');
        $this->assertSame('$611', $this->celdas_del_renglon($this->textos_de_venta('clasico', $venta_b, $perfil_b), 'Renglon R1', 3)[2], 'Negocio B apagado: sigue en «$611».');

        $this->assertTrue(LineDiscountUnitPriceHelper::enabled_for_user($this->comercio()->id), 'Dueño A.');
        $this->assertTrue(LineDiscountUnitPriceHelper::enabled_for_user($empleado->id), 'Empleado de A hereda la opción de su dueño.');
        $this->assertFalse(LineDiscountUnitPriceHelper::enabled_for_user($negocio_b->id), 'Dueño B.');
        $this->assertFalse(LineDiscountUnitPriceHelper::enabled_for_user(987654321), 'Un usuario inexistente da false, sin excepción.');
    }
}
