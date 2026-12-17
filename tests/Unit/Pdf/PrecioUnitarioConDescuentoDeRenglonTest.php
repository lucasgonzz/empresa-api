<?php

namespace Tests\Unit\Pdf;

use App\Http\Controllers\Helpers\PdfDocument\LineDiscountUnitPriceHelper;
use PHPUnit\Framework\TestCase;

/**
 * CA3 — la fórmula y la precisión del precio unitario con el descuento del renglón (misión soporte-t205-m77,
 * ticket de soporte #205 de un comercio).
 *
 * `LineDiscountUnitPriceHelper::apply($unit_price, $discount_percentage)` descuenta SÓLO el porcentaje del propio
 * renglón al unitario que la celda muestra hoy, y devuelve el resultado redondeado a 4 decimales (un precio de 2
 * decimales por un porcentaje de 2 decimales tiene a lo sumo 4 decimales exactos: el redondeo saca el ruido del
 * float y deja que el formateador del PDF decida cuántos mostrar). Sin descuento (null, vacío, no numérico o cero)
 * devuelve el unitario tal cual, SIN redondear: el documento sale igual que hoy.
 *
 * Es un cálculo aislado: no toca la base ni el framework.
 *
 * Antes de implementar falla por la clase inexistente (`LineDiscountUnitPriceHelper`).
 *
 * IMPORTANTE: PHP 7.4 estricto (nada de sintaxis de PHP 8).
 *
 * @group pdf_precio_con_descuento
 */
class PrecioUnitarioConDescuentoDeRenglonTest extends TestCase
{
    /**
     * Los casos de §6 CA3 más los que llegan de la base: el pivot guarda el precio y el descuento como strings
     * decimales («611.00», «8.00»).
     *
     * @return array<string, array>
     */
    public function casos_con_descuento()
    {
        return [
            '611 con 8 % (el comprobante)'                   => [611, 8, 562.12],
            '14.414,29 con 8 % (diferencia de un centavo)'   => [14414.29, 8, 13261.1468],
            '611 con 12,5 % (tres decimales exactos)'        => [611, 12.5, 534.625],
            '1.000 con 10 % (queda entero)'                  => [1000, 10, 900.0],
            '611 con 8 % como llega del pivot (strings)'     => ['611.00', '8.00', 562.12],
            '14.414,29 con 8 % como llega del pivot'         => ['14414.29', '8.00', 13261.1468],
            '1.000 con 100 % (todo bonificado)'              => [1000, 100, 0.0],
        ];
    }

    /**
     * CA3 — el unitario con el descuento del renglón, con la precisión de 4 decimales.
     *
     * @test
     * @dataProvider casos_con_descuento
     *
     * @param  mixed  $unitario
     * @param  mixed  $descuento
     * @param  float  $esperado
     * @return void
     */
    public function test_aplica_el_descuento_del_renglon($unitario, $descuento, $esperado)
    {
        $this->assertSame($esperado, LineDiscountUnitPriceHelper::apply($unitario, $descuento));
    }

    /**
     * Los descuentos «sin descuento» (null, vacío, cero, «0.00», no numérico) devuelven el unitario como float,
     * idéntico al de hoy: la celda de una línea sin descuento no cambia ni un dígito.
     *
     * @return array<string, array>
     */
    public function casos_sin_descuento()
    {
        return [
            'null'          => [611, null],
            'vacio'         => [611, ''],
            'cero entero'   => [611, 0],
            'cero decimal'  => [611, '0.00'],
            'cero float'    => [611, 0.0],
            'no numerico'   => [611, 'abc'],
            'unitario string sin descuento' => ['611.00', null],
        ];
    }

    /**
     * CA3 — identidad: sin descuento el unitario vuelve igual, como float.
     *
     * @test
     * @dataProvider casos_sin_descuento
     *
     * @param  mixed  $unitario
     * @param  mixed  $descuento
     * @return void
     */
    public function test_sin_descuento_devuelve_el_unitario_sin_tocar($unitario, $descuento)
    {
        $this->assertSame(611.0, LineDiscountUnitPriceHelper::apply($unitario, $descuento));
    }

    /**
     * Un unitario con muchos decimales que NO viene de un precio de 2 decimales (un neto calculado) no se redondea
     * cuando no hay descuento: «sin descuento = igual que hoy» vale también para el neto de 4 decimales.
     *
     * @test
     */
    public function test_sin_descuento_no_redondea_un_neto_calculado()
    {
        $this->assertSame(504.9586776859504, LineDiscountUnitPriceHelper::apply(504.9586776859504, null));
    }

    /**
     * El descuento se aplica sobre el neto calculado (presupuesto con desglose de IVA, CA12): 611 / 1,21 = 504,9587
     * con 8 % de bonificación da $464,56.
     *
     * @test
     */
    public function test_aplica_el_descuento_a_un_neto_calculado()
    {
        $neto = 611 / 1.21;

        $this->assertEqualsWithDelta(464.56, round(LineDiscountUnitPriceHelper::apply($neto, 8), 2), 0.000001);
    }
}
