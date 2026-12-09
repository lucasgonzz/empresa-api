<?php

namespace Tests\Feature\DescuentoAutomaticoEnTicket;

use App\Http\Controllers\CommonLaravel\Helpers\Numbers;

/**
 * Archivo 3 — CA2, CA6, CA7, CA8 y CA9 sobre el ticket de 80 mm (`SaleTicketPdf`): la linea
 * informativa "Incluye descuento por pago en Efectivo (5%): $5,00" debajo del TOTAL.
 *
 * El espia llama a `Footer()` y `getPdfHeight()` REALES (ver la base de la suite). Los textos
 * esperados se arman a mano con el mismo formateador del TOTAL (`Numbers::price`).
 *
 * Caso del pedido (venta 295903 de La Martina): renglon de $95 (los $100 ya descontados),
 * sub_total 95, total 95, pivote Efectivo (amount 95, discount_percentage 5, discount_amount null).
 * Importe = 95 x 5 / (100 - 5) = 5,00.
 *
 * Antes de implementar fallan porque la opcion (`sale_ticket_show_payment_discount`) no existe, o
 * porque la linea no esta; los tests de "apagada" y "sin descuento" fallan solo por la opcion.
 *
 * IMPORTANTE: PHP 7.4 estricto (nada de sintaxis de PHP 8).
 * @group facturacion
 * @group descuento_automatico_ticket
 */
class Linea_en_el_ticket_pdf_Test extends DescuentoAutomaticoEnTicketTestCase
{
    /**
     * Venta integra del pedido: sub_total 95, total 95, Efectivo al 5 % sin discount_amount.
     *
     * @return \App\Models\Sale
     */
    protected function venta_integra()
    {
        return $this->crear_venta_en_base(95, 95, [
            'metodo'              => self::METODO_EFECTIVO,
            'amount'              => 95,
            'discount_percentage' => 5,
            'discount_amount'     => null,
        ]);
    }

    /**
     * Texto de la linea del caso integro, armado a mano.
     *
     * @return string
     */
    protected function linea_integra()
    {
        return 'Incluye descuento por pago en Efectivo (5%): $'.Numbers::price(5);
    }

    /**
     * CA2 — una unica linea con el 5 % y $5, DESPUES del TOTAL; el TOTAL sigue en 95 y todo lo
     * anterior al TOTAL es identico a la misma venta con la opcion apagada.
     *
     * @test
     */
    public function test_venta_integra_muestra_5_de_95()
    {
        $sale = $this->venta_integra();

        $this->opcion(false);
        $apagada = $this->renglones_del_ticket($this->venta_releida($sale->id));

        $this->opcion(true);
        $prendida = $this->renglones_del_ticket($this->venta_releida($sale->id));

        $lineas = $this->lineas_incluye($prendida);

        $this->assertSame([$this->linea_integra()], $lineas, 'Una unica linea con el 5 % y $5. Renglones: '.json_encode($prendida));

        $total = 'TOTAL: $'.Numbers::price(95);
        $posicion_total = $this->posicion_de($prendida, $total);

        $this->assertNotNull($posicion_total, 'El TOTAL sigue en 95.');
        $this->assertGreaterThan($posicion_total, $this->posicion_de($prendida, 'Incluye descuento'),
            'La linea va despues del TOTAL.');

        $this->assertSame(
            array_slice($apagada, 0, $posicion_total + 1),
            array_slice($prendida, 0, $posicion_total + 1),
            'Todo lo anterior al TOTAL (incluido) es identico con la opcion apagada.'
        );
    }

    /**
     * CA6 — reimpresion: cambiar la regla de Efectivo a 20 % o borrarla no mueve la linea. Sale de
     * lo guardado en la venta (sub_total y porcentaje del pivote), nunca de la configuracion actual.
     *
     * @test
     */
    public function test_reimpresion_ignora_la_regla_actual()
    {
        $this->opcion(true);

        $sale = $this->venta_integra();

        $this->fijar_regla(self::METODO_EFECTIVO, 20);
        $con_20 = $this->lineas_incluye($this->renglones_del_ticket($this->venta_releida($sale->id)));

        $this->fijar_regla(self::METODO_EFECTIVO, null);
        $sin_regla = $this->lineas_incluye($this->renglones_del_ticket($this->venta_releida($sale->id)));

        $this->assertSame([$this->linea_integra()], $con_20, 'Con la regla en 20 % la linea sigue en 5 % y $5.');
        $this->assertSame([$this->linea_integra()], $sin_regla, 'Sin regla la linea sigue en 5 % y $5.');
    }

    /**
     * Casos de CA7 en los que NO tiene que haber ninguna linea nueva. Cada uno devuelve la venta
     * (creada con la opcion prendida).
     *
     * @return array
     */
    public function casos_sin_descuento()
    {
        return [
            'porcentaje null'       => ['porcentaje_null'],
            'porcentaje 0'          => ['porcentaje_cero'],
            'recargo -10'           => ['recargo'],
            'cuenta corriente'      => ['cuenta_corriente'],
            'mixto historico'       => ['mixto_historico'],
        ];
    }

    /**
     * CA7 — sin descuento no hay linea: porcentaje null, 0, -10 (recargo), venta a cuenta corriente
     * (sin pivote) y mixto historico (dos filas sin `auto_*` ni `discount_amount`).
     *
     * @dataProvider casos_sin_descuento
     * @test
     */
    public function test_sin_descuento_no_hay_linea($caso)
    {
        $this->opcion(true);

        if ($caso === 'cuenta_corriente') {
            $sale = $this->crear_venta_en_base(100, 100, null);
        } elseif ($caso === 'mixto_historico') {
            $sale = $this->crear_venta_en_base(100, 97.50, null);
            $this->agregar_pivote($sale, ['metodo' => self::METODO_EFECTIVO, 'amount' => 47.50]);
            $this->agregar_pivote($sale, ['metodo' => self::METODO_CREDITO, 'amount' => 50]);
        } else {
            $porcentajes = ['porcentaje_null' => null, 'porcentaje_cero' => 0, 'recargo' => -10];

            $sale = $this->crear_venta_en_base(100, 100, [
                'metodo'              => self::METODO_EFECTIVO,
                'amount'              => 100,
                'discount_percentage' => $porcentajes[$caso],
            ]);
        }

        $renglones = $this->renglones_del_ticket($this->venta_releida($sale->id));

        $this->assertSame([], $this->lineas_incluye($renglones), 'Caso "'.$caso.'": no hay descuento, no hay linea.');
    }

    /**
     * CA7 — sub_total null con porcentaje 5: se informa el porcentaje SIN importe antes que un
     * numero falso.
     *
     * @test
     */
    public function test_sub_total_null_da_linea_sin_importe()
    {
        $this->opcion(true);

        $sale = $this->crear_venta_en_base(null, 95, [
            'metodo'              => self::METODO_EFECTIVO,
            'amount'              => 95,
            'discount_percentage' => 5,
        ]);

        $lineas = $this->lineas_incluye($this->renglones_del_ticket($this->venta_releida($sale->id)));

        $this->assertSame(['Incluye descuento por pago en Efectivo (5%)'], $lineas);
    }

    /**
     * CA8 — con la opcion apagada, el ticket es el de hoy: ninguna linea nueva, mismos renglones
     * que con la opcion prendida menos la linea, y el alto no cambia. Aplica a la venta integra, al
     * mixto con `auto_*` y al legado con `discount_amount`.
     *
     * @test
     */
    public function test_apagada_es_identica_a_hoy()
    {
        $integra = $this->venta_integra();

        $mixta = $this->crear_venta_en_base(100, 97.50, null);
        $this->agregar_pivote($mixta, [
            'metodo'                   => self::METODO_EFECTIVO,
            'amount'                   => 47.50,
            'auto_discount_amount'     => 2.50,
            'auto_discount_percentage' => 5,
        ]);
        $this->agregar_pivote($mixta, ['metodo' => self::METODO_CREDITO, 'amount' => 50]);

        $legado = $this->crear_venta_en_base(100, 95, [
            'metodo'              => self::METODO_EFECTIVO,
            'amount'              => 100,
            'discount_percentage' => 5,
            'discount_amount'     => 5,
        ]);

        foreach ([$integra, $mixta, $legado] as $sale) {

            $this->opcion(true);
            $prendida = $this->renglones_del_ticket($this->venta_releida($sale->id));

            $this->opcion(false);
            $apagada = $this->renglones_del_ticket($this->venta_releida($sale->id));

            $this->assertSame([], $this->lineas_incluye($apagada), 'Apagada: ninguna linea nueva (venta '.$sale->id.').');

            $sin_la_linea = [];

            foreach ($prendida as $renglon) {
                if (strpos((string) $renglon, 'Incluye descuento') === false) {
                    $sin_la_linea[] = $renglon;
                }
            }

            $this->assertSame($sin_la_linea, $apagada, 'Apagada = prendida menos la linea: nada mas cambia (venta '.$sale->id.').');
        }
    }

    /**
     * CA8 — `getPdfHeight()`: con la opcion apagada devuelve lo de hoy, y prendida crece 8 mm por
     * linea (1 en la venta integra, 2 en el mixto con dos elegibles).
     *
     * @test
     */
    public function test_alto_del_pdf()
    {
        /* Sin logo remoto: getPdfHeight() no debe salir a internet (el entorno de test lo bloquea). */
        \Illuminate\Support\Facades\DB::table('users')->where('id', $this->comercio()->id)->update(['image_url' => null]);

        $integra = $this->venta_integra();

        $dos = $this->crear_venta_en_base(100, 92, null);
        $this->agregar_pivote($dos, [
            'metodo'                   => self::METODO_EFECTIVO,
            'amount'                   => 54,
            'auto_discount_amount'     => 6,
            'auto_discount_percentage' => 10,
        ]);
        $this->agregar_pivote($dos, [
            'metodo'                   => self::METODO_TRANSFERENCIA,
            'amount'                   => 38,
            'auto_discount_amount'     => 2,
            'auto_discount_percentage' => 5,
        ]);

        $sin_pivote = $this->crear_venta_en_base(100, 100, null);

        $this->opcion(false);
        $alto_integra_apagada = $this->alto_del_ticket($this->venta_releida($integra->id));
        $alto_dos_apagada     = $this->alto_del_ticket($this->venta_releida($dos->id));
        $alto_sin_pivote_a    = $this->alto_del_ticket($this->venta_releida($sin_pivote->id));

        $this->opcion(true);
        $alto_integra_prendida = $this->alto_del_ticket($this->venta_releida($integra->id));
        $alto_dos_prendida     = $this->alto_del_ticket($this->venta_releida($dos->id));
        $alto_sin_pivote_p     = $this->alto_del_ticket($this->venta_releida($sin_pivote->id));

        $this->assertEqualsWithDelta($alto_integra_apagada + 8, $alto_integra_prendida, self::DELTA, 'Una linea reserva 8 mm.');
        $this->assertEqualsWithDelta($alto_dos_apagada + 16, $alto_dos_prendida, self::DELTA, 'Dos lineas reservan 16 mm.');
        $this->assertEqualsWithDelta($alto_sin_pivote_a, $alto_sin_pivote_p, self::DELTA, 'Sin descuento el alto no cambia.');
    }

    /**
     * CA9 — legado: venta con medio unico y pivote (amount 100, 5 %, discount_amount 5), sub_total
     * 100, total 95. El renglon existente "Desc $5,00 Efe" sigue igual, el TOTAL sigue en 95 (no se
     * resta dos veces) y la linea nueva sale de `discount_amount`: 5 % y $5.
     *
     * @test
     */
    public function test_legado_discount_amount_no_resta_dos_veces()
    {
        $sale = $this->crear_venta_en_base(100, 95, [
            'metodo'              => self::METODO_EFECTIVO,
            'amount'              => 100,
            'discount_percentage' => 5,
            'discount_amount'     => 5,
        ]);

        $this->opcion(false);
        $apagada = $this->renglones_del_ticket($this->venta_releida($sale->id));

        $this->opcion(true);
        $prendida = $this->renglones_del_ticket($this->venta_releida($sale->id));

        $this->assertNotNull($this->posicion_de($apagada, 'Desc $'.Numbers::price(5)), 'El renglon "Desc $5,00 Efe" ya existe hoy.');
        $this->assertNotNull($this->posicion_de($prendida, 'Desc $'.Numbers::price(5)), 'Y sigue igual con la opcion prendida.');
        $this->assertNotNull($this->posicion_de($prendida, 'TOTAL: $'.Numbers::price(95)), 'El TOTAL sigue en 95: no se resta dos veces.');

        $this->assertSame([$this->linea_integra()], $this->lineas_incluye($prendida));
    }

    /**
     * CA9 — venta con descuento directo a los renglones (`aplicar_descuentos_directo_a_items = 1` y
     * un descuento del 10 %) y 5 % de medio de pago: `sub_total` trae esos factores adentro y la
     * cuenta no seria exacta, asi que la linea informa el porcentaje SIN importe.
     *
     * @test
     */
    public function test_factores_directos_sin_importe()
    {
        $this->opcion(true);

        $sale = $this->crear_venta_en_base(90, 85.50, [
            'metodo'              => self::METODO_EFECTIVO,
            'amount'              => 85.50,
            'discount_percentage' => 5,
        ], ['aplicar_descuentos_directo_a_items' => 1]);

        $sale->discounts()->attach(\App\Models\Discount::create([
            'name'       => 'zz Descuento directo del descuento automatico',
            'percentage' => 10,
            'user_id'    => $this->comercio()->id,
        ])->id, ['percentage' => 10]);

        $lineas = $this->lineas_incluye($this->renglones_del_ticket($this->venta_releida($sale->id)));

        $this->assertSame(['Incluye descuento por pago en Efectivo (5%)'], $lineas);
    }
}
