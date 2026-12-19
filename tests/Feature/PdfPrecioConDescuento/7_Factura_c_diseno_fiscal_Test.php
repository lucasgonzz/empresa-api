<?php

namespace Tests\Feature\PdfPrecioConDescuento;

use App\Models\PdfColumnProfile;

/**
 * Archivo 7 — CA18 (adenda §12 del plan, revisión 1): el diseño fiscal sembrado «Factura comun» (Pre s/IVA + Imp IVA +
 * Total c/IVA) con la opción prendida.
 *
 * Problema que cubre: en Factura C (monotributo), exportación y renglones Exento / No Gravado / 0 % / sin alícuota de
 * una A/B, «Pre s/IVA» sale del precio CRUDO (`AfipItemCalculator::get_article_price()` en su rama final) mientras que
 * «Total c/IVA» de la misma fila ya resta el descuento del renglón. Con la opción prendida el unitario tiene que salir
 * con el descuento (R1: «$562,12» y no «$611»); con la opción apagada, todo igual que hoy.
 *
 * Lo que fijan estos tests:
 *  - (a) Factura C: apagada «$611», prendida «$562,12»; «Total c/IVA», «Imp IVA» y el pie fiscal idénticos.
 *  - (b) Factura A gravada: «Pre s/IVA» idéntico prendida y apagada (el neto fiscal ya trae el descuento: sin doble descuento).
 *  - (c) Factura A y B con un renglón Exento con descuento: prendida muestra el unitario con el descuento.
 *  - (d) Factura C con total forzado: el factor del forzado se conserva sobre el unitario descontado.
 *
 * Cada caso corre con los dos motores de PDF (remito clásico y diseño de página) y arma el perfil con las mismas
 * columnas (resolvers) que el perfil «Factura comun» de `PdfColumnProfileSeeder`.
 *
 * IMPORTANTE: PHP 7.4 estricto (nada de sintaxis de PHP 8).
 *
 * @group sales
 * @group facturacion
 * @group pdf_precio_con_descuento
 */
class Factura_c_diseno_fiscal_Test extends PdfPrecioConDescuentoTestCase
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
     * Cada motor con las letras que muestran un renglón Exento con el unitario crudo (A y B).
     *
     * @return array<string, array>
     */
    public function motores_y_letras_con_exento()
    {
        return [
            'A con NewSalePdf'    => ['clasico', 'A'],
            'A con SaleLayoutPdf' => ['diseno', 'A'],
            'B con NewSalePdf'    => ['clasico', 'B'],
            'B con SaleLayoutPdf' => ['diseno', 'B'],
        ];
    }

    /**
     * Perfil fiscal con las columnas del perfil sembrado «Factura comun» (índice, nombre, cantidad, Pre s/IVA,
     * Imp IVA, Total c/IVA), con diseño de totales para `SaleLayoutPdf` y sin diseño para `NewSalePdf`.
     *
     * @param  string  $motor  'clasico' | 'diseno'
     * @return \App\Models\PdfColumnProfile
     */
    protected function perfil_factura_comun($motor)
    {
        return $this->perfil_con_columnas([
            'row_index'              => 8,
            'item_name'              => 40,
            'item_amount'            => 12,
            'item_price_without_iva' => 26,
            'item_iva_amount'        => 26,
            'item_subtotal_with_iva' => 30,
        ], ['is_afip_ticket' => true], $motor === 'diseno' ? $this->diseno_de_totales() : null);
    }

    /**
     * Pide los textos de una factura con la red de https cortada (el pie fiscal intenta bajar el QR).
     *
     * @param  string                        $motor
     * @param  \App\Models\Sale              $venta
     * @param  \App\Models\PdfColumnProfile  $perfil
     * @param  \App\Models\AfipTicket        $factura
     * @return array<int, string>
     */
    protected function textos_de_factura($motor, $venta, $perfil, $factura)
    {
        return $this->sin_red_https(function () use ($motor, $venta, $perfil, $factura) {
            return $this->textos_de_venta($motor, $venta, $perfil, $factura);
        });
    }

    /**
     * CA18 (a) — Factura C con el perfil «Factura comun»: R1 ($611 × 15, 8 %) y R2 ($14.414,29 × 2, 8 %) más un renglón
     * sin descuento. Apagada «Pre s/IVA» «$611» y «$14.414,29»; prendida «$562,12» y «$13.261,15»; el renglón sin
     * descuento no cambia. «Total c/IVA» («$8.431,80» y «$26.522,29»), «Imp IVA» y el pie fiscal son idénticos.
     *
     * @test
     * @dataProvider motores
     *
     * @param  string  $motor
     * @return void
     */
    public function test_factura_c_con_perfil_factura_comun_muestra_el_unitario_descontado($motor)
    {
        $renglones = array_merge($this->renglones_del_comprobante(), [
            ['nombre' => 'Renglon R3', 'price' => 611, 'amount' => 1, 'discount' => null, 'iva' => '21'],
        ]);
        $venta = $this->venta_con_renglones($renglones);
        $factura = $this->factura_de($venta, 'C');
        $perfil = $this->perfil_factura_comun($motor);

        $apagada = $this->textos_de_factura($motor, $venta, $perfil, $factura);

        $this->assertSame(['15', '$611'], array_slice($this->celdas_del_renglon($apagada, 'Renglon R1', 2), 1), 'Hoy: R1 con el unitario crudo.');
        $this->assertSame(['2', '$14.414,29'], array_slice($this->celdas_del_renglon($apagada, 'Renglon R2', 2), 1), 'Hoy: R2 con el unitario crudo.');
        $this->assertSame(['1', '$611'], array_slice($this->celdas_del_renglon($apagada, 'Renglon R3', 2), 1), 'Hoy: R3 sin descuento.');
        $this->assertContains('$8.431,80', $apagada, 'Guarda: «Total c/IVA» de R1 ya resta el descuento del renglón.');
        $this->assertContains('$26.522,29', $apagada, 'Guarda: «Total c/IVA» de R2 ya resta el descuento del renglón.');

        $this->prender_opcion();

        $prendida = $this->textos_de_factura($motor, $venta, $perfil, $factura);

        $this->assertSame(['15', '$562,12'], array_slice($this->celdas_del_renglon($prendida, 'Renglon R1', 2), 1), 'R1: «Pre s/IVA» con el 8 %.');
        $this->assertSame(['2', '$13.261,15'], array_slice($this->celdas_del_renglon($prendida, 'Renglon R2', 2), 1), 'R2: «Pre s/IVA» con el 8 %.');
        $this->assertSame(['1', '$611'], array_slice($this->celdas_del_renglon($prendida, 'Renglon R3', 2), 1), 'R3 sin descuento: igual.');
        $this->assertContains('$8.431,80', $prendida, '«Total c/IVA» de R1 no cambia.');
        $this->assertContains('$26.522,29', $prendida, '«Total c/IVA» de R2 no cambia.');

        // «Imp IVA», «Total c/IVA» y el pie fiscal idénticos: sólo cambian los dos unitarios descontados.
        $this->assert_solo_cambian_los_precios($apagada, $prendida, [
            ['$611', '$562,12'],
            ['$14.414,29', '$13.261,15'],
        ]);
    }

    /**
     * CA18 (b) — Factura A gravada con el mismo perfil: el neto fiscal ya trae el descuento del renglón, así que
     * «Pre s/IVA» («$464,56» y «$12.001,04») es idéntico con la opción prendida y apagada (sin doble descuento) y el
     * PDF entero no cambia.
     *
     * @test
     * @dataProvider motores
     *
     * @param  string  $motor
     * @return void
     */
    public function test_factura_a_gravada_con_perfil_factura_comun_no_descuenta_dos_veces($motor)
    {
        $venta = $this->venta_con_renglones($this->renglones_del_comprobante());
        $factura = $this->factura_de($venta, 'A');
        $perfil = $this->perfil_factura_comun($motor);

        $apagada = $this->textos_de_factura($motor, $venta, $perfil, $factura);

        $this->assertSame(['15', '$464,56'], array_slice($this->celdas_del_renglon($apagada, 'Renglon R1', 2), 1), 'Hoy: R1 con el neto fiscal.');
        $this->assertSame(['2', '$12.001,04'], array_slice($this->celdas_del_renglon($apagada, 'Renglon R2', 2), 1), 'Hoy: R2 con el neto fiscal.');

        $this->prender_opcion();

        $prendida = $this->textos_de_factura($motor, $venta, $perfil, $factura);

        $this->assertSame($apagada, $prendida, 'Una factura A gravada con «Factura comun» sale igual con la opción prendida.');
    }

    /**
     * CA18 (c) — Factura A o B con un renglón Exento con descuento del 8 % ($1.000 × 3) junto a uno gravado: apagada,
     * «Pre s/IVA» del exento es «$1.000» (el crudo de hoy); prendida, «$920». El renglón gravado, «Total c/IVA»
     * («$2.760») y el pie no cambian.
     *
     * @test
     * @dataProvider motores_y_letras_con_exento
     *
     * @param  string  $motor
     * @param  string  $letra
     * @return void
     */
    public function test_factura_a_o_b_con_renglon_exento_muestra_el_unitario_descontado($motor, $letra)
    {
        $venta = $this->venta_con_renglones([
            ['nombre' => 'Renglon R1', 'price' => 611, 'amount' => 15, 'discount' => 8, 'iva' => '21'],
            ['nombre' => 'Renglon EX', 'price' => 1000, 'amount' => 3, 'discount' => 8, 'iva' => 'Exento'],
        ]);
        $factura = $this->factura_de($venta, $letra);
        $perfil = $this->perfil_factura_comun($motor);

        $apagada = $this->textos_de_factura($motor, $venta, $perfil, $factura);

        $this->assertSame(['3', '$1.000'], array_slice($this->celdas_del_renglon($apagada, 'Renglon EX', 2), 1), 'Hoy: el exento con el unitario crudo.');
        $this->assertContains('$2.760', $apagada, 'Guarda: «Total c/IVA» del exento ya resta el descuento del renglón.');

        $this->prender_opcion();

        $prendida = $this->textos_de_factura($motor, $venta, $perfil, $factura);

        $this->assertSame(['3', '$920'], array_slice($this->celdas_del_renglon($prendida, 'Renglon EX', 2), 1), 'El exento con el 8 %.');
        $this->assertSame(
            array_slice($this->celdas_del_renglon($apagada, 'Renglon R1', 2), 1),
            array_slice($this->celdas_del_renglon($prendida, 'Renglon R1', 2), 1),
            'El renglón gravado no cambia (el neto fiscal ya trae el descuento).'
        );

        $this->assert_solo_cambian_los_precios($apagada, $prendida, [
            ['$1.000', '$920'],
        ]);
    }

    /**
     * CA18 (d) — Factura C con el total forzado a $9.000 (los renglones suman $8.431,80): el factor del forzado
     * ($9.000 / $8.431,80) se conserva. Apagada, «Pre s/IVA» es $611 × factor = «$652,17»; prendida, $562,12 × factor =
     * «$600» (el subtotal del renglón forzado es $9.000 = $600 × 15).
     *
     * @test
     * @dataProvider motores
     *
     * @param  string  $motor
     * @return void
     */
    public function test_factura_c_con_total_forzado_conserva_el_factor($motor)
    {
        $venta = $this->venta_con_renglones([
            ['nombre' => 'Renglon R1', 'price' => 611, 'amount' => 15, 'discount' => 8, 'iva' => '21'],
        ], 1, null, ['forzar_total_monto' => 568.20, 'total' => 9000]);
        $factura = $this->factura_de($venta, 'C');
        $perfil = $this->perfil_factura_comun($motor);

        $apagada = $this->textos_de_factura($motor, $venta, $perfil, $factura);

        $this->assertSame(['15', '$652,17'], array_slice($this->celdas_del_renglon($apagada, 'Renglon R1', 2), 1), 'Hoy: crudo por el factor del forzado.');

        $this->prender_opcion();

        $prendida = $this->textos_de_factura($motor, $venta, $perfil, $factura);

        $this->assertSame(['15', '$600'], array_slice($this->celdas_del_renglon($prendida, 'Renglon R1', 2), 1), 'Con el 8 %, el factor se conserva.');
    }
}
