<?php

namespace Tests\Feature\VistaFiscalFacturaA;

/**
 * CA10 de la misión soporte-t205-m75: el resumen que se ve en Vender es el MISMO número que calcula la emisión.
 *
 * Cada test arma el borrador UNA vez y lo manda a los dos endpoints: a `POST api/sale-fiscal-preview` y a
 * `POST api/sale` (que guarda la venta de verdad). Después compara el bloque `importes` de la previsualización,
 * campo por campo, con `AfipHelper::getImportes()` armado sobre la venta guardada (como
 * `SaleHelper::set_total_a_facturar()`) y con `sales.total_a_facturar`. No hay ninguna cifra escrita a mano acá:
 * la referencia es el cálculo real de la emisión (`cotejar_con_la_emision()` en la base).
 *
 * Los escenarios son los que más se prestan a que un borrador en memoria se arme distinto de la venta guardada:
 * mezcla de alícuotas, descuentos y recargos de venta, filas de «varios precios», total forzado y venta en
 * dólares con cotización.
 */
class Cotejo_con_la_emision_Test extends VistaFiscalFacturaATestCase
{
    /**
     * Mezcla de alícuotas con exento y no gravado (E1).
     *
     * @return void
     */
    public function test_mezcla_de_alicuotas()
    {
        $this->cotejar_con_la_emision($this->payload($this->items_e1()));
    }

    /**
     * Descuento y recargo de venta, descuento global y descuento de renglón a la vez.
     *
     * @return void
     */
    public function test_descuentos_y_recargos()
    {
        $descuento = $this->crear_descuento(10);
        $recargo = $this->crear_recargo(5);

        $items = [
            $this->renglon($this->martillo(), 1210, 2, ['discount' => 5]),
            $this->renglon($this->tornillo(), 221, 4),
            $this->renglon($this->semilla_exenta(), 500, 1),
            $this->renglon($this->libro_no_gravado(), 300, 1),
        ];

        $this->cotejar_con_la_emision($this->payload($items, [
            'discounts' => [['id' => $descuento->id, 'percentage' => 10]],
            'surchages' => [['id' => $recargo->id, 'percentage' => 5]],
            'descuento' => 3,
        ]));
    }

    /**
     * Un artículo vendido con «varios precios»: una fila a 1.210 × 1 y otra a 1.100 × 2 (el guardado las
     * convierte en dos renglones; la previsualización tiene que hacer lo mismo).
     *
     * @return void
     */
    public function test_varios_precios()
    {
        $items = [
            $this->renglon($this->martillo(), 1210, 3, [
                'varios_precios' => [
                    ['price_vender' => 1210, 'amount' => 1],
                    ['price_vender' => 1100, 'amount' => 2],
                ],
            ]),
            $this->renglon($this->semilla_exenta(), 500, 1),
        ];

        // La pantalla suma las filas (1.210 + 2 × 1.100) más la semilla.
        $payload = $this->payload($items, ['total' => 3910]);

        $importes = $this->cotejar_con_la_emision($payload);

        // Dos renglones del mismo artículo no se pierden ni se duplican: el total es el de las filas.
        $this->assertEqualsWithDelta(3910.00, (float) $importes['total'], self::DELTA);
    }

    /**
     * Total forzado: el vendedor le dice al cliente «pagame 4.000» sobre una venta de 4.104. El ajuste se
     * reparte entre todos los renglones al facturar.
     *
     * @return void
     */
    public function test_total_forzado()
    {
        $payload = $this->payload($this->items_e1(), [
            'total'              => 4000,
            'sub_total'          => 4104,
            'forzar_total_monto' => -104,
        ]);

        $importes = $this->cotejar_con_la_emision($payload);

        $this->assertEqualsWithDelta(4000.00, (float) $importes['total'], self::DELTA, 'La factura sale por el total forzado.');
    }

    /**
     * Venta en dólares con cotización: los precios son en USD y la factura es en pesos.
     *
     * @return void
     */
    public function test_venta_en_dolares()
    {
        $items = [
            $this->renglon($this->martillo(), 12.1, 2),
            $this->renglon($this->semilla_exenta(), 5, 1),
        ];

        $payload = $this->payload($items, [
            'moneda_id'   => 2,
            'valor_dolar' => 1000,
            'total'       => 29.2,
        ]);

        $importes = $this->cotejar_con_la_emision($payload);

        $this->assertEqualsWithDelta(29200.00, (float) $importes['total'], self::DELTA, 'La factura está en pesos.');

        // La venta vale 29,20 USD = 29.200 pesos: la factura no difiere de la venta.
        $cuerpo = $this->previsualizar_ok($payload);

        $this->assertEqualsWithDelta(0.0, (float) $cuerpo['diferencia_con_la_venta'], self::DELTA);
    }

    /**
     * Cuando la factura difiere de la venta (el descuento global no está en el total de pantalla), el aviso
     * `diferencia_con_la_venta` es la resta exacta entre el total de la factura y el de la venta.
     *
     * @return void
     */
    public function test_la_diferencia_con_la_venta_es_la_resta()
    {
        $payload = $this->payload($this->items_e1(), ['total' => 4104, 'descuento' => 10]);

        $cuerpo = $this->previsualizar_ok($payload);

        $this->assertSame('ok', $cuerpo['estado']);
        $this->assertEqualsWithDelta(3693.60, (float) $cuerpo['importes']['total'], self::DELTA);
        $this->assertEqualsWithDelta(
            round(3693.60 - 4104, 2),
            (float) $cuerpo['diferencia_con_la_venta'],
            self::DELTA,
            'diferencia_con_la_venta = total de la factura - total de la venta en pesos.'
        );
    }
}
