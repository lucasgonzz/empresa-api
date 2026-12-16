<?php

namespace Tests\Feature\VistaFiscalFacturaA;

/**
 * CA4 a CA9 de la misión soporte-t205-m75: el desglose (subtotal sin IVA, IVA por alícuota y total con IVA) de
 * una Factura A armada con varias alícuotas, exento y no gravado, cantidades, precios personalizados,
 * descuentos y recargos, y las dos llamadas sucesivas con borradores distintos (editar y quitar ítems).
 *
 * Todos los números esperados son los del plan (§6) y cada escenario se coteja además contra el cálculo REAL
 * de la emisión (`cotejar_con_la_emision()`: `AfipHelper::getImportes()` sobre la venta que guarda
 * `POST api/sale` y `sales.total_a_facturar`).
 */
class Desglose_por_alicuota_Test extends VistaFiscalFacturaATestCase
{
    /**
     * CA4: E1 con varias alícuotas, exento y no gravado.
     *
     * @return void
     */
    public function test_varias_alicuotas_exento_y_no_gravado()
    {
        $payload = $this->payload($this->items_e1());

        $importes = $this->cotejar_con_la_emision($payload);

        $this->assert_importes($importes, [
            'neto_gravado' => 2800.00,
            'no_gravado'   => 300.00,
            'exento'       => 500.00,
            'iva_total'    => 504.00,
            'total'        => 4104.00,
            'alicuotas'    => ['21' => [2000.00, 420.00], '10' => [800.00, 84.00]],
        ]);

        // La respuesta lleva las etiquetas legibles y un orden fijo (21 antes que 10,5).
        $cuerpo = $this->previsualizar_ok($payload);

        $this->assertSame([], $cuerpo['motivos'], 'Un cálculo ok no trae motivos.');
        $this->assertSame(['21', '10,5'], array_column($cuerpo['importes']['alicuotas'], 'etiqueta'));
        $this->assertEqualsWithDelta(21.0, (float) $cuerpo['importes']['alicuotas'][0]['porcentaje'], self::DELTA);
        $this->assertEqualsWithDelta(10.5, (float) $cuerpo['importes']['alicuotas'][1]['porcentaje'], self::DELTA);
        $this->assertEqualsWithDelta(0.0, (float) $cuerpo['diferencia_con_la_venta'], self::DELTA, 'Sin ajustes, la factura coincide con la venta.');
    }

    /**
     * CA5: dos llamadas sucesivas con borradores distintos. Primero E1; después el vendedor sube el Martillo a
     * 3 unidades y quita el Tornillo. El resultado de la segunda tiene que ser el del nuevo borrador, sin rastro
     * del anterior.
     *
     * @return void
     */
    public function test_editar_cantidad_y_quitar_un_item()
    {
        $primera = $this->previsualizar_ok($this->payload($this->items_e1()));

        $this->assertSame('ok', $primera['estado']);
        $this->assertEqualsWithDelta(4104.00, (float) $primera['importes']['total'], self::DELTA);

        $items_editados = [
            $this->renglon($this->martillo(), 1210, 3),
            $this->renglon($this->semilla_exenta(), 500, 1),
            $this->renglon($this->libro_no_gravado(), 300, 1),
        ];

        $payload = $this->payload($items_editados);

        $importes = $this->cotejar_con_la_emision($payload);

        $this->assert_importes($importes, [
            'neto_gravado' => 3000.00,
            'no_gravado'   => 300.00,
            'exento'       => 500.00,
            'iva_total'    => 630.00,
            'total'        => 4430.00,
            'alicuotas'    => ['21' => [3000.00, 630.00]],
        ]);

        // La secuencia de la segunda llamada es la de la segunda llamada (eco), no la de la primera.
        $segunda = $this->previsualizar_ok($payload);

        $this->assertGreaterThan($primera['secuencia'], $segunda['secuencia']);
    }

    /**
     * CA6: precio personalizado. El Martillo se vende a 1.331 en vez de a 1.210.
     *
     * @return void
     */
    public function test_precio_personalizado()
    {
        $payload = $this->payload([$this->renglon($this->martillo(), 1331, 1)]);

        $importes = $this->cotejar_con_la_emision($payload);

        $this->assert_importes($importes, [
            'neto_gravado' => 1100.00,
            'no_gravado'   => 0.00,
            'exento'       => 0.00,
            'iva_total'    => 231.00,
            'total'        => 1331.00,
            'alicuotas'    => ['21' => [1100.00, 231.00]],
        ]);
    }

    /**
     * CA7: descuento por renglón del 10 % sobre 4 Tornillos de 221.
     *
     * @return void
     */
    public function test_descuento_por_renglon()
    {
        $payload = $this->payload([$this->renglon($this->tornillo(), 221, 4, ['discount' => 10])]);

        $importes = $this->cotejar_con_la_emision($payload);

        $this->assert_importes($importes, [
            'neto_gravado' => 720.00,
            'no_gravado'   => 0.00,
            'exento'       => 0.00,
            'iva_total'    => 75.60,
            'total'        => 795.60,
            'alicuotas'    => ['10' => [720.00, 75.60]],
        ]);
    }

    /**
     * CA8: descuento de venta del 10 % y recargo de venta del 5 % sobre E1 (se aplican a todos los renglones,
     * también a los exentos y no gravados).
     *
     * @return void
     */
    public function test_descuento_y_recargo_de_venta()
    {
        $descuento = $this->crear_descuento(10);
        $recargo = $this->crear_recargo(5);

        $payload = $this->payload($this->items_e1(), [
            'discounts' => [['id' => $descuento->id, 'percentage' => 10]],
            'surchages' => [['id' => $recargo->id, 'percentage' => 5]],
        ]);

        $importes = $this->cotejar_con_la_emision($payload);

        $this->assert_importes($importes, [
            'neto_gravado' => 2646.00,
            'no_gravado'   => 283.50,
            'exento'       => 472.50,
            'iva_total'    => 476.28,
            'total'        => 3878.28,
            'alicuotas'    => ['21' => [1890.00, 396.90], '10' => [756.00, 79.38]],
        ]);
    }

    /**
     * CA9: descuento global porcentual (`descuento` = 10) sobre E1.
     *
     * @return void
     */
    public function test_descuento_global_porcentual()
    {
        $payload = $this->payload($this->items_e1(), ['descuento' => 10]);

        $importes = $this->cotejar_con_la_emision($payload);

        $this->assert_importes($importes, [
            'neto_gravado' => 2520.00,
            'no_gravado'   => 270.00,
            'exento'       => 450.00,
            'iva_total'    => 453.60,
            'total'        => 3693.60,
            'alicuotas'    => ['21' => [1800.00, 378.00], '10' => [720.00, 75.60]],
        ]);
    }

    /**
     * Factura A de Crédito Electrónica MiPyMEs (código 201) también es «Factura A» para el resumen.
     *
     * @return void
     */
    public function test_fce_a_tambien_calcula()
    {
        $payload = $this->payload($this->items_e1(), ['afip_tipo_comprobante_id' => $this->tipo_comprobante_id(201)]);

        $cuerpo = $this->previsualizar_ok($payload);

        $this->assertSame('ok', $cuerpo['estado'], 'FCE A es Factura A: '.json_encode($cuerpo));
        $this->assertEqualsWithDelta(4104.00, (float) $cuerpo['importes']['total'], self::DELTA);
    }
}
