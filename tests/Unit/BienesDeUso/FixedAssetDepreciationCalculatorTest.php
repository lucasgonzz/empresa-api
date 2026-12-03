<?php

namespace Tests\Unit\BienesDeUso;

use App\Http\Controllers\Helpers\fixed_assets\FixedAssetDepreciationCalculator;
use PHPUnit\Framework\TestCase;

/**
 * Bienes de uso (d2), CA3 - calculo lineal de la amortizacion (puro, sin base de datos).
 *
 * Contrato de la API que fijan estos tests (el plan solo nombra los metodos):
 *  - `FixedAssetDepreciationCalculator::monthly_amount($origin_value, $residual_value, $useful_life_months)` ->
 *    float, `round((origen - residual) / vida, 2)`.
 *  - `FixedAssetDepreciationCalculator::schedule($asset)` -> `['AAAA-MM' => importe]` desde el mes de alta
 *    (mes completo), cortado por la vida util y por la baja (no se amortiza el mes de baja). El ultimo mes lleva la
 *    diferencia para que el total sea exacto. `$asset` es un `FixedAsset` o cualquier objeto con `acquired_at`
 *    ('Y-m-d'), `origin_value`, `useful_life_months`, `residual_value` y `disposed_at` (null o 'Y-m-d').
 *  - `FixedAssetDepreciationCalculator::accumulated_until($asset, 'AAAA-MM')` -> suma de las cuotas hasta ese mes
 *    inclusive.
 *
 * IMPORTANTE (PHP 7.4): el codigo tiene que correr en PHP 7.4 (ver RESTRICCIONES.md de la mision).
 */
class FixedAssetDepreciationCalculatorTest extends TestCase
{
    /** Tolerancia para comparar plata. */
    const DELTA = 0.005;

    /**
     * Arma un bien en memoria (sin base de datos).
     *
     * @param string $alta  'Y-m-d'.
     * @param float $origen
     * @param int $vida  Meses.
     * @param float $residual
     * @param string|null $baja  'Y-m-d' o null.
     * @return object
     */
    protected function bien($alta, $origen, $vida, $residual = 0, $baja = null)
    {
        return (object) [
            'acquired_at'        => $alta,
            'origin_value'       => $origen,
            'useful_life_months' => $vida,
            'residual_value'     => $residual,
            'disposed_at'        => $baja,
        ];
    }

    /**
     * Suma de un cronograma.
     *
     * @param array $cronograma
     * @return float
     */
    protected function total($cronograma)
    {
        return round(array_sum($cronograma), 2);
    }

    /**
     * CA3: 1.200.000 / 60 meses / residual 0 -> 60 cuotas de 20.000 (de 2027-01 a 2031-12), total 1.200.000.
     *
     * @group bienes-de-uso
     * @test
     */
    public function test_cuota_pareja_de_veinte_mil_por_sesenta_meses()
    {
        $bien = $this->bien('2027-01-01', 1200000, 60);

        $this->assertEqualsWithDelta(20000, FixedAssetDepreciationCalculator::monthly_amount(1200000, 0, 60), self::DELTA);

        $cronograma = FixedAssetDepreciationCalculator::schedule($bien);

        $this->assertCount(60, $cronograma);
        $this->assertSame('2027-01', array_keys($cronograma)[0], 'La primera cuota es el mes de alta.');
        $this->assertSame('2031-12', array_keys($cronograma)[59], 'La ultima cuota es la numero 60.');

        foreach ($cronograma as $periodo => $importe) {
            $this->assertEqualsWithDelta(20000, $importe, self::DELTA, 'Cuota de '.$periodo);
        }

        $this->assertEqualsWithDelta(1200000, $this->total($cronograma), self::DELTA);
    }

    /**
     * CA3: 1.000.000 / 36 -> 27.777,78 por 35 meses y 27.777,70 el mes 36; el total es exacto.
     *
     * @group bienes-de-uso
     * @test
     */
    public function test_el_ultimo_mes_lleva_la_diferencia_del_redondeo()
    {
        $this->assertEqualsWithDelta(27777.78, FixedAssetDepreciationCalculator::monthly_amount(1000000, 0, 36), self::DELTA);

        $cronograma = FixedAssetDepreciationCalculator::schedule($this->bien('2027-01-01', 1000000, 36));

        $this->assertCount(36, $cronograma);

        $importes = array_values($cronograma);

        for ($i = 0; $i < 35; $i++) {
            $this->assertEqualsWithDelta(27777.78, $importes[$i], self::DELTA, 'Cuota '.($i + 1));
        }

        $this->assertEqualsWithDelta(27777.70, $importes[35], self::DELTA, 'La cuota 36 lleva la diferencia.');
        $this->assertEqualsWithDelta(1000000.00, $this->total($cronograma), self::DELTA, 'El total es exacto.');
    }

    /**
     * CA3: 500.000 / 24 meses / residual 50.000 -> 24 cuotas de 18.750 y el valor final es el residual (50.000).
     *
     * @group bienes-de-uso
     * @test
     */
    public function test_con_valor_residual_el_bien_termina_en_el_residual()
    {
        $bien = $this->bien('2027-01-01', 500000, 24, 50000);

        $this->assertEqualsWithDelta(18750, FixedAssetDepreciationCalculator::monthly_amount(500000, 50000, 24), self::DELTA);

        $cronograma = FixedAssetDepreciationCalculator::schedule($bien);

        $this->assertCount(24, $cronograma);

        foreach ($cronograma as $periodo => $importe) {
            $this->assertEqualsWithDelta(18750, $importe, self::DELTA, 'Cuota de '.$periodo);
        }

        $acumulada = FixedAssetDepreciationCalculator::accumulated_until($bien, '2028-12');

        $this->assertEqualsWithDelta(450000, $acumulada, self::DELTA, 'Amortizado al ultimo mes: origen menos residual.');
        $this->assertEqualsWithDelta(50000, 500000 - $acumulada, self::DELTA, 'Valor final = residual.');
    }

    /**
     * CA3: el mes de alta se amortiza completo aunque el alta sea el dia 20, y despues del mes 60 no hay cuota.
     *
     * @group bienes-de-uso
     * @test
     */
    public function test_el_mes_de_alta_cuenta_completo_y_despues_de_la_vida_util_no_hay_mas()
    {
        $cronograma = FixedAssetDepreciationCalculator::schedule($this->bien('2027-03-20', 1200000, 60));

        $this->assertSame('2027-03', array_keys($cronograma)[0], 'Alta el 20/03: la primera cuota es 2027-03.');
        $this->assertSame('2032-02', array_keys($cronograma)[59], 'Sesenta cuotas desde marzo de 2027 terminan en 2032-02.');
        $this->assertArrayNotHasKey('2032-03', $cronograma, 'Despues del mes 60 no hay cuota.');
        $this->assertCount(60, $cronograma);

        $this->assertEqualsWithDelta(1200000, FixedAssetDepreciationCalculator::accumulated_until($this->bien('2027-03-20', 1200000, 60), '2040-01'), self::DELTA, 'Pasada la vida util el acumulado no crece.');
    }

    /**
     * CA3: con baja el 15/07/2027 la ultima cuota es 2027-06 (no se amortiza el mes de baja) y el acumulado a
     * partir de ahi no crece.
     *
     * @group bienes-de-uso
     * @test
     */
    public function test_el_mes_de_baja_no_se_amortiza()
    {
        $bien = $this->bien('2027-01-01', 1200000, 60, 0, '2027-07-15');

        $cronograma = FixedAssetDepreciationCalculator::schedule($bien);

        $periodos = array_keys($cronograma);

        $this->assertCount(6, $cronograma, 'Enero a junio: seis cuotas.');
        $this->assertSame('2027-06', end($periodos), 'La ultima cuota es la del mes anterior a la baja.');
        $this->assertArrayNotHasKey('2027-07', $cronograma);
        $this->assertEqualsWithDelta(120000, FixedAssetDepreciationCalculator::accumulated_until($bien, '2027-06'), self::DELTA);
        $this->assertEqualsWithDelta(120000, FixedAssetDepreciationCalculator::accumulated_until($bien, '2027-12'), self::DELTA, 'Dado de baja, el acumulado queda congelado.');
    }

    /**
     * CA5 (base del listado): el acumulado a un mes es la suma de las cuotas hasta ese mes inclusive; antes del alta
     * es cero.
     *
     * @group bienes-de-uso
     * @test
     */
    public function test_acumulado_hasta_un_mes()
    {
        $bien = $this->bien('2027-01-01', 1200000, 60);

        $this->assertEqualsWithDelta(0, FixedAssetDepreciationCalculator::accumulated_until($bien, '2026-12'), self::DELTA, 'Antes del alta no hay amortizacion.');
        $this->assertEqualsWithDelta(20000, FixedAssetDepreciationCalculator::accumulated_until($bien, '2027-01'), self::DELTA);
        $this->assertEqualsWithDelta(120000, FixedAssetDepreciationCalculator::accumulated_until($bien, '2027-06'), self::DELTA);
        $this->assertEqualsWithDelta(240000, FixedAssetDepreciationCalculator::accumulated_until($bien, '2027-12'), self::DELTA);
    }
}
