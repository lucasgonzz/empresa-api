<?php

namespace Tests\Feature\PdfPrecioConDescuento;

use App\Models\Sale;
use App\Services\PdfColumnService;
use Illuminate\Support\Facades\DB;

/**
 * Archivo 2 — CA4, CA5, CA6, CA7 y CA10 (sin factura): el PDF de una venta interna (remito) con la opción
 * prendida muestra en «Precio» el unitario con el descuento del renglón, y NADA más cambia: ni el subtotal del
 * renglón, ni el pie, ni el total, ni los descuentos generales.
 *
 * Los dos motores de impresión de una venta interna se prueban con las mismas escenas: `NewSalePdf` (el remito de
 * siempre, sin diseño de página) y `SaleLayoutPdf` (con diseño de página y cajas).
 *
 * Cada test mide primero la venta con la opción APAGADA y afirma los valores de hoy («$611», «$14.414,29»): eso
 * valida el armado. Recién después prende la opción, y antes de implementar eso falla con «Unknown column»
 * (o, en los tests de contexto, con «$611» donde se espera «$562,12»).
 *
 * IMPORTANTE: PHP 7.4 estricto (nada de sintaxis de PHP 8).
 *
 * @group sales
 * @group pdf_precio_con_descuento
 */
class Ventas_internas_Test extends PdfPrecioConDescuentoTestCase
{
    /**
     * Los dos motores de PDF de una venta interna: nombre del motor => qué perfil necesita.
     *
     * @return array<string, array>
     */
    public function motores()
    {
        return [
            'remito clasico (NewSalePdf)'    => ['clasico'],
            'diseno de pagina (SaleLayoutPdf)' => ['diseno'],
        ];
    }

    /**
     * El perfil de remito que corresponde al motor: sin diseño de página para `NewSalePdf`, con el diseño de
     * totales para `SaleLayoutPdf`.
     *
     * @param  string  $motor
     * @param  array   $columnas  Columnas del perfil (null = las cinco del caso del comprobante).
     * @return \App\Models\PdfColumnProfile
     */
    protected function perfil_para($motor, $columnas = null)
    {
        $layout = $motor === 'diseno' ? $this->diseno_de_totales() : null;

        if (is_null($columnas)) {
            return $this->perfil_de_remito([], $layout);
        }

        return $this->perfil_con_columnas($columnas, [], $layout);
    }

    /**
     * CA4 — el caso del comprobante, con los dos motores. Apagada: R1 muestra «$611» y «$8.431,80»; R2 muestra
     * «$14.414,29» y «$26.522,29». Prendida: R1 «$562,12» y R2 «$13.261,15», con los mismos subtotales (el de R2 NO
     * se recalcula desde el unitario redondeado: «$26.522,29», nunca «$26.522,30»). Todo lo demás del PDF es
     * idéntico y la venta guardada no cambia.
     *
     * @test
     * @dataProvider motores
     *
     * @param  string  $motor
     * @return void
     */
    public function test_remito_muestra_562_12_y_13261_15_con_subtotales_de_siempre($motor)
    {
        $venta = $this->venta_con_renglones($this->renglones_del_comprobante());
        $perfil = $this->perfil_para($motor);
        $antes = (array) DB::table('sales')->where('id', $venta->id)->first();

        // Apagada: los valores de hoy.
        $apagada = $this->textos_de_venta($motor, $venta, $perfil);

        $this->assertSame(['15', '$611', '$8.431,80'], array_slice($this->celdas_del_renglon($apagada, 'Renglon R1', 3), 1), 'Hoy: R1 muestra el precio sin descuento y el subtotal con descuento.');
        $this->assertSame(['2', '$14.414,29', '$26.522,29'], array_slice($this->celdas_del_renglon($apagada, 'Renglon R2', 3), 1), 'Hoy: R2.');

        // Prendida: sólo cambia la columna Precio.
        $this->prender_opcion();

        $prendida = $this->textos_de_venta($motor, $venta, $perfil);

        $this->assertSame(['15', '$562,12', '$8.431,80'], array_slice($this->celdas_del_renglon($prendida, 'Renglon R1', 3), 1), 'R1: Precio con el descuento del 8 %, Sub total de siempre.');
        $this->assertSame(['2', '$13.261,15', '$26.522,29'], array_slice($this->celdas_del_renglon($prendida, 'Renglon R2', 3), 1), 'R2: el unitario redondeado, el Sub total de siempre.');
        $this->assertNotContains('$26.522,30', $prendida, 'El subtotal NO se recalcula desde el unitario redondeado (13.261,15 × 2 = 26.522,30).');

        $this->assert_solo_cambian_los_precios($apagada, $prendida, [
            ['$611', '$562,12'],
            ['$14.414,29', '$13.261,15'],
        ]);

        // El total guardado de la venta (y todo lo demás de su fila) no se toca.
        $this->assertSame($antes, (array) DB::table('sales')->where('id', $venta->id)->first(), 'Imprimir no cambia la venta guardada.');
    }

    /**
     * CA5 (resolve_value) — la clave de contexto `line_discount_in_unit_price` activa el descuento en `item_price`:
     * R1 «$562,12», R2 «$13.261,15», R3 (sin descuento) «$611», R4 (descuento 0) «$611», R5 (12,5 %) «$534,63» y R6
     * «$900». Con la clave en false o ausente, el precio sin descuento de siempre. «Sub total» no cambia.
     *
     * @test
     */
    public function test_resolve_value_con_la_clave_de_contexto()
    {
        $venta = $this->venta_con_renglones($this->renglones_de_referencia());

        $esperados = [
            'Renglon R1' => ['hoy' => '$611',        'con_descuento' => '$562,12',    'subtotal' => '$8.431,80'],
            'Renglon R2' => ['hoy' => '$14.414,29',  'con_descuento' => '$13.261,15', 'subtotal' => '$26.522,29'],
            'Renglon R3' => ['hoy' => '$611',        'con_descuento' => '$611',       'subtotal' => '$611'],
            'Renglon R4' => ['hoy' => '$611',        'con_descuento' => '$611',       'subtotal' => '$611'],
            'Renglon R5' => ['hoy' => '$611',        'con_descuento' => '$534,63',    'subtotal' => '$1.069,25'],
            'Renglon R6' => ['hoy' => '$1.000',      'con_descuento' => '$900',       'subtotal' => '$900'],
        ];

        foreach ($esperados as $nombre => $esperado) {
            $this->assertSame($esperado['hoy'], PdfColumnService::resolve_value('item_price', $this->contexto_del_renglon($venta, $nombre)), $nombre.': sin la clave, el precio de hoy.');
            $this->assertSame($esperado['hoy'], PdfColumnService::resolve_value('item_price', $this->contexto_del_renglon($venta, $nombre, false)), $nombre.': con la clave en false, el precio de hoy.');
            $this->assertSame($esperado['subtotal'], PdfColumnService::resolve_value('item_subtotal', $this->contexto_del_renglon($venta, $nombre, true)), $nombre.': el Sub total no cambia con la clave.');
            $this->assertSame($esperado['con_descuento'], PdfColumnService::resolve_value('item_price', $this->contexto_del_renglon($venta, $nombre, true)), $nombre.': con la clave en true, el unitario con el descuento del renglón.');
        }
    }

    /**
     * CA5 — descuentos distintos por renglón y líneas sin descuento, en el PDF: R3 (descuento null) y R4 (descuento
     * 0) quedan en «$611», R5 «$534,63» con Sub total «$1.069,25», R6 «$900». Las columnas «Des» y «T Des» (el
     * porcentaje y el total descontado) no cambian: el resto de los textos es idéntico apagada y prendida.
     *
     * @test
     * @dataProvider motores
     *
     * @param  string  $motor
     * @return void
     */
    public function test_descuentos_distintos_y_lineas_sin_descuento($motor)
    {
        $venta = $this->venta_con_renglones($this->renglones_de_referencia());
        $perfil = $this->perfil_para($motor);
        $perfil_con_descuentos = $this->perfil_para($motor, [
            'row_index'              => 8,
            'item_name'              => 50,
            'item_amount'            => 12,
            'item_price'             => 28,
            'item_discount_percentage' => 18,
            'item_discount_total'    => 28,
            'item_subtotal'          => 28,
        ]);

        $apagada = $this->textos_de_venta($motor, $venta, $perfil);
        $apagada_con_des = $this->textos_de_venta($motor, $venta, $perfil_con_descuentos);

        $this->assertSame(['1', '$611', '$611'], array_slice($this->celdas_del_renglon($apagada, 'Renglon R3', 3), 1), 'Hoy: R3.');
        $this->assertSame(['2', '$611', '$1.069,25'], array_slice($this->celdas_del_renglon($apagada, 'Renglon R5', 3), 1), 'Hoy: R5.');
        $this->assertSame(['1', '$1.000', '$900'], array_slice($this->celdas_del_renglon($apagada, 'Renglon R6', 3), 1), 'Hoy: R6.');

        $this->prender_opcion();

        $prendida = $this->textos_de_venta($motor, $venta, $perfil);
        $prendida_con_des = $this->textos_de_venta($motor, $venta, $perfil_con_descuentos);

        $this->assertSame(['15', '$562,12', '$8.431,80'], array_slice($this->celdas_del_renglon($prendida, 'Renglon R1', 3), 1), 'R1.');
        $this->assertSame(['2', '$13.261,15', '$26.522,29'], array_slice($this->celdas_del_renglon($prendida, 'Renglon R2', 3), 1), 'R2.');
        $this->assertSame(['1', '$611', '$611'], array_slice($this->celdas_del_renglon($prendida, 'Renglon R3', 3), 1), 'R3 (descuento null): sin cambio.');
        $this->assertSame(['1', '$611', '$611'], array_slice($this->celdas_del_renglon($prendida, 'Renglon R4', 3), 1), 'R4 (descuento 0): sin cambio.');
        $this->assertSame(['2', '$534,63', '$1.069,25'], array_slice($this->celdas_del_renglon($prendida, 'Renglon R5', 3), 1), 'R5 (12,5 %): 534,625 se muestra «$534,63».');
        $this->assertSame(['1', '$900', '$900'], array_slice($this->celdas_del_renglon($prendida, 'Renglon R6', 3), 1), 'R6 (10 %): $900.');

        // Con las columnas de descuento a la vista, lo único que cambia entre apagada y prendida son los precios.
        $this->assert_solo_cambian_los_precios($apagada, $prendida, [
            ['$611', '$562,12'],
            ['$14.414,29', '$13.261,15'],
            ['$611', '$534,63'],
            ['$1.000', '$900'],
        ], 'Perfil de cinco columnas.');
        $this->assert_solo_cambian_los_precios($apagada_con_des, $prendida_con_des, [
            ['$611', '$562,12'],
            ['$14.414,29', '$13.261,15'],
            ['$611', '$534,63'],
            ['$1.000', '$900'],
        ], 'Perfil con «Des» y «T Des».');
    }

    /**
     * CA6 — descuento ya incorporado: una venta con `aplicar_descuentos_directo_a_items` y un descuento general del 10
     * % ya metido en `pivot->price` (549,90; `price_sin_descuentos_de_venta` 611) y el renglón SIN descuento propio
     * muestra «$549,90» con la opción prendida, igual que apagada: nunca «$494,91» (descuento por segunda vez) ni
     * «$611» (precio inferido). El mismo renglón con `discount` 8 % muestra «$505,91» (549,90 × 0,92): un solo
     * descuento de renglón, sobre el precio guardado.
     *
     * @test
     * @dataProvider motores
     *
     * @param  string  $motor
     * @return void
     */
    public function test_descuento_general_ya_incorporado_no_se_descuenta_dos_veces($motor)
    {
        $pivot = ['price_sin_descuentos_de_venta' => 611];
        $sin_descuento = $this->venta_con_renglones([
            ['nombre' => 'Renglon R1', 'price' => 549.90, 'amount' => 1, 'discount' => null, 'pivot' => $pivot],
        ], 1, null, ['aplicar_descuentos_directo_a_items' => 1]);
        $con_descuento = $this->venta_con_renglones([
            ['nombre' => 'Renglon R1', 'price' => 549.90, 'amount' => 1, 'discount' => 8, 'pivot' => $pivot],
        ], 1, null, ['aplicar_descuentos_directo_a_items' => 1]);
        $perfil = $this->perfil_para($motor);

        $apagada_sin = $this->textos_de_venta($motor, $sin_descuento, $perfil);
        $apagada_con = $this->textos_de_venta($motor, $con_descuento, $perfil);

        $this->assertSame('$549,90', $this->celdas_del_renglon($apagada_sin, 'Renglon R1', 3)[2], 'Hoy: el precio guardado.');
        $this->assertSame('$549,90', $this->celdas_del_renglon($apagada_con, 'Renglon R1', 3)[2], 'Hoy: el precio guardado, aunque el renglón tenga descuento.');

        $this->prender_opcion();

        $prendida_sin = $this->textos_de_venta($motor, $sin_descuento, $perfil);
        $prendida_con = $this->textos_de_venta($motor, $con_descuento, $perfil);

        $this->assertSame('$549,90', $this->celdas_del_renglon($prendida_sin, 'Renglon R1', 3)[2], 'Sin descuento de renglón el precio no cambia: nunca $494,91 ni $611.');
        $this->assertNotContains('$494,91', $prendida_sin, 'El 10 % general ya incorporado no se descuenta otra vez.');
        $this->assertNotContains('$611', $prendida_sin, 'No se infiere el precio original desde price_sin_descuentos_de_venta.');
        $this->assertSame('$505,91', $this->celdas_del_renglon($prendida_con, 'Renglon R1', 3)[2], 'Con 8 % de renglón: 549,90 × 0,92 = 505,908.');

        $this->assert_solo_cambian_los_precios($apagada_sin, $prendida_sin, [], 'Sin descuento de renglón no cambia nada.');
        $this->assert_solo_cambian_los_precios($apagada_con, $prendida_con, [['$549,90', '$505,91']], 'Con descuento de renglón sólo cambia el Precio.');
    }

    /**
     * CA7 — descuento y recargo generales al pie siguen aparte: la venta R1 con un descuento general del 10 % y un
     * recargo del 5 % (`sale->discounts` / `sale->surchages`, no directos) muestra «$562,12» en Precio (NO prorratea
     * los ajustes generales) y «$8.431,80» en Sub total, y todo el pie («Menos …», «Mas …», total) es idéntico texto
     * a texto al de la opción apagada.
     *
     * @test
     * @dataProvider motores
     *
     * @param  string  $motor
     * @return void
     */
    public function test_descuento_y_recargo_al_pie_siguen_aparte($motor)
    {
        $venta = $this->con_descuento_y_recargo_al_pie($this->venta_con_renglones([$this->renglones_del_comprobante()[0]]));
        $perfil = $this->perfil_para($motor);

        $apagada = $this->textos_de_venta($motor, $venta, $perfil);

        $this->assertSame(['15', '$611', '$8.431,80'], array_slice($this->celdas_del_renglon($apagada, 'Renglon R1', 3), 1), 'Hoy: R1.');

        // Guarda del armado: el pie discrimina el descuento y el recargo generales y el total del documento.
        $pie = [
            'Sub Total: $8.431,80',
            'Menos $843,18 (10% Descuento general pie) = $7.588,62',
            'Mas $379,43 (5.00% Recargo general pie) = $7.968,05',
            'Total: $7.968,05',
        ];

        foreach ($pie as $linea) {
            $this->assertContains($linea, $apagada, 'Guarda: el pie de la venta dibuja «'.$linea.'».');
        }

        $this->prender_opcion();

        $prendida = $this->textos_de_venta($motor, $venta, $perfil);

        $this->assertSame(['15', '$562,12', '$8.431,80'], array_slice($this->celdas_del_renglon($prendida, 'Renglon R1', 3), 1), 'Precio sólo con el descuento del renglón; Sub total igual.');

        foreach ($pie as $linea) {
            $this->assertContains($linea, $prendida, 'El pie sigue discriminado: «'.$linea.'».');
        }

        $this->assert_solo_cambian_los_precios($apagada, $prendida, [['$611', '$562,12']], 'Los descuentos y recargos generales y el total del pie no cambian.');
    }

    /**
     * CA10 — venta en dólares (moneda 2, cotización 1.000), R1 = USD 611 × 15 con 8 %: apagada, Precio «$611.000»;
     * prendida, «$562.120» (el descuento se aplica en la moneda del renglón y el formateador convierte a pesos, igual
     * que el subtotal); Sub total «$8.431.800» en las dos.
     *
     * @test
     * @dataProvider motores
     *
     * @param  string  $motor
     * @return void
     */
    public function test_venta_en_dolares($motor)
    {
        $venta = $this->venta_con_renglones([$this->renglones_del_comprobante()[0]], 2, 1000);
        $perfil = $this->perfil_para($motor);

        $apagada = $this->textos_de_venta($motor, $venta, $perfil);

        $this->assertSame(['15', '$611.000', '$8.431.800'], array_slice($this->celdas_del_renglon($apagada, 'Renglon R1', 3), 1), 'Hoy: USD 611 × 1.000 y el subtotal en pesos.');

        $this->prender_opcion();

        $prendida = $this->textos_de_venta($motor, $venta, $perfil);

        $this->assertSame(['15', '$562.120', '$8.431.800'], array_slice($this->celdas_del_renglon($prendida, 'Renglon R1', 3), 1), 'USD 562,12 × 1.000; el Sub total no cambia.');
        $this->assert_solo_cambian_los_precios($apagada, $prendida, [['$611.000', '$562.120']]);
    }

    /**
     * CA4 — con una venta guardada con `Sale::find` fresca por cada render, la opción se lee de la base en cada PDF:
     * apagarla de nuevo devuelve el precio de hoy (no hay estado guardado entre un PDF y el siguiente).
     *
     * @test
     */
    public function test_apagar_de_nuevo_devuelve_el_precio_de_hoy()
    {
        $venta = $this->venta_con_renglones([$this->renglones_del_comprobante()[0]]);
        $perfil = $this->perfil_de_remito();

        $this->prender_opcion();

        $prendida = $this->textos_de_venta('clasico', $venta, $perfil);

        $this->assertSame('$562,12', $this->celdas_del_renglon($prendida, 'Renglon R1', 3)[2], 'Prendida.');

        $this->prender_opcion(false);

        $apagada = $this->textos_de_venta('clasico', Sale::find($venta->id), $perfil);

        $this->assertSame('$611', $this->celdas_del_renglon($apagada, 'Renglon R1', 3)[2], 'Volver a apagarla devuelve «$611».');
    }
}
