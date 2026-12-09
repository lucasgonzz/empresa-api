<?php

namespace Tests\Unit\Importaciones;

use App\Http\Controllers\Helpers\import_dispatches\ImportDispatchAllocationCalculator;
use Tests\TestCase;

/**
 * Importaciones (d3), CA2 a CA4 y CA9 - calculo puro del prorrateo de un despacho (sin base de datos).
 *
 * CONTRATO QUE FIJAN ESTOS TESTS (el plan nombra la clase `ImportDispatchAllocationCalculator`, no su firma):
 *
 *   ImportDispatchAllocationCalculator::calculate(array $dispatch, array $items, array $costs, $vat_is_cost): array
 *
 *  - `$dispatch`: ['moneda_id' => 1|2, 'exchange_rate' => float, 'allocation_method' => 'value'|'weight'].
 *    Con `moneda_id = 1` el tipo de cambio vale 1 (aunque `exchange_rate` traiga otro numero).
 *  - `$items`: [['article_id', 'name', 'amount', 'fob_unit', 'unit_weight' (null = sin peso)], ...] en orden.
 *  - `$costs`: [['type', 'moneda_id' (1|2), 'amount', 'vat', 'vat_perception', 'income_tax_perception',
 *    'iibb_perception'], ...]. Un gasto en dolares (`moneda_id 2`) se pasa a pesos con el TC del despacho.
 *  - `$vat_is_cost`: true cuando la cuenta NO recupera IVA (el IVA suma al costo a repartir).
 *  - Retorna ['rows' => [[article_id, fob_pesos, allocated_cost, total_cost, unit_cost], ...] (mismo orden que
 *    `$items`; redondeo a 2 decimales por renglon, el ULTIMO absorbe la diferencia; `unit_cost` a 4 decimales),
 *    'credits' => [vat, vat_perception, income_tax_perception, iibb_perception], 'cost_to_allocate' => float].
 *  - Si el metodo es 'weight' y a algun renglon le falta el peso, lanza `\DomainException` con el mensaje
 *    "Para repartir por peso falta el peso de: <nombre>, <nombre>."
 *
 * IMPORTANTE (PHP 7.4): el codigo tiene que correr en PHP 7.4 (ver RESTRICCIONES.md de la mision).
 */
class ImportDispatchAllocationCalculatorTest extends TestCase
{
    /** Tolerancia para comparar plata. */
    const DELTA = 0.005;

    /**
     * Cabecera de despacho en dolares a TC 1.000.
     *
     * @param string $metodo
     * @return array
     */
    protected function despacho_en_dolares($metodo = 'value')
    {
        return ['moneda_id' => 2, 'exchange_rate' => 1000, 'allocation_method' => $metodo];
    }

    /**
     * Los dos renglones del escenario: A 100 u x 80 u$s (1 kg) y B 50 u x 40 u$s (2 kg).
     *
     * @param bool $b_con_peso
     * @return array
     */
    protected function renglones($b_con_peso = true)
    {
        return [
            ['article_id' => 1, 'name' => 'Cacao en polvo', 'amount' => 100, 'fob_unit' => 80, 'unit_weight' => 1],
            ['article_id' => 2, 'name' => 'Vainilla', 'amount' => 50, 'fob_unit' => 40, 'unit_weight' => $b_con_peso ? 2 : null],
        ];
    }

    /**
     * Gasto en pesos sin credito fiscal.
     *
     * @param string $tipo
     * @param float $neto
     * @param array $extra
     * @return array
     */
    protected function gasto($tipo, $neto, $extra = [])
    {
        return array_merge([
            'type' => $tipo, 'moneda_id' => 1, 'amount' => $neto, 'vat' => 0,
            'vat_perception' => 0, 'income_tax_perception' => 0, 'iibb_perception' => 0,
        ], $extra);
    }

    /**
     * Los gastos del escenario CA4.
     *
     * @return array
     */
    protected function gastos_completos()
    {
        return [
            $this->gasto('freight', 1000000),
            $this->gasto('duties', 1000000, ['vat' => 2100000, 'vat_perception' => 600000, 'income_tax_perception' => 600000]),
            $this->gasto('statistics_fee', 300000),
            $this->gasto('customs_broker', 200000, ['vat' => 42000]),
        ];
    }

    /**
     * Verifica una fila del resultado.
     *
     * @param array $fila
     * @param float $fob_pesos
     * @param float $asignado
     * @param float $total
     * @param float $unitario
     * @param string $contexto
     * @return void
     */
    protected function assert_fila($fila, $fob_pesos, $asignado, $total, $unitario, $contexto)
    {
        $this->assertEqualsWithDelta($fob_pesos, (float) $fila['fob_pesos'], self::DELTA, $contexto.': FOB en pesos');
        $this->assertEqualsWithDelta($asignado, (float) $fila['allocated_cost'], self::DELTA, $contexto.': gasto asignado');
        $this->assertEqualsWithDelta($total, (float) $fila['total_cost'], self::DELTA, $contexto.': total puesto');
        $this->assertEqualsWithDelta($unitario, (float) $fila['unit_cost'], 0.0001, $contexto.': unitario puesto');
    }

    /**
     * CA2: flete 1.000.000 por valor sobre FOB 8.000.000 y 2.000.000: A 800.000 (8.800.000, 88.000 c/u) y B 200.000
     * (2.200.000, 44.000 c/u).
     *
     * @group importaciones
     * @test
     */
    public function test_reparto_por_valor_del_ejemplo_del_plan_maestro()
    {
        $resultado = ImportDispatchAllocationCalculator::calculate($this->despacho_en_dolares(), $this->renglones(), [$this->gasto('freight', 1000000)], false);

        $this->assertCount(2, $resultado['rows']);
        $this->assert_fila($resultado['rows'][0], 8000000, 800000, 8800000, 88000, 'A');
        $this->assert_fila($resultado['rows'][1], 2000000, 200000, 2200000, 44000, 'B');
        $this->assertEqualsWithDelta(1000000, (float) $resultado['cost_to_allocate'], self::DELTA);
    }

    /**
     * CA2: el flete cargado como 1.000 u$s se pasa a pesos con el TC del despacho y da lo mismo.
     *
     * @group importaciones
     * @test
     */
    public function test_gasto_en_dolares_se_pasa_con_el_tc_del_despacho()
    {
        $resultado = ImportDispatchAllocationCalculator::calculate(
            $this->despacho_en_dolares(),
            $this->renglones(),
            [$this->gasto('freight', 1000, ['moneda_id' => 2])],
            false
        );

        $this->assert_fila($resultado['rows'][0], 8000000, 800000, 8800000, 88000, 'A');
        $this->assert_fila($resultado['rows'][1], 2000000, 200000, 2200000, 44000, 'B');
    }

    /**
     * CA2: en un despacho en pesos el TC vale 1 aunque la cabecera traiga otro numero.
     *
     * @group importaciones
     * @test
     */
    public function test_despacho_en_pesos_no_aplica_tipo_de_cambio()
    {
        $resultado = ImportDispatchAllocationCalculator::calculate(
            ['moneda_id' => 1, 'exchange_rate' => 1000, 'allocation_method' => 'value'],
            [['article_id' => 1, 'name' => 'Insumo', 'amount' => 10, 'fob_unit' => 500, 'unit_weight' => null]],
            [],
            false
        );

        $this->assert_fila($resultado['rows'][0], 5000, 0, 5000, 500, 'Insumo en pesos');
    }

    /**
     * CA2: tres renglones de FOB 1/1/1 con un flete de 100: 33,33 / 33,33 / 33,34 (el ultimo absorbe la diferencia) y la
     * suma da exacto.
     *
     * @group importaciones
     * @test
     */
    public function test_el_ultimo_renglon_absorbe_la_diferencia_de_redondeo()
    {
        $renglones = [];

        foreach ([1, 2, 3] as $numero) {
            $renglones[] = ['article_id' => $numero, 'name' => 'Insumo '.$numero, 'amount' => 1, 'fob_unit' => 1, 'unit_weight' => null];
        }

        $resultado = ImportDispatchAllocationCalculator::calculate(
            ['moneda_id' => 1, 'exchange_rate' => 1, 'allocation_method' => 'value'],
            $renglones,
            [$this->gasto('freight', 100)],
            false
        );

        $this->assertEqualsWithDelta(33.33, (float) $resultado['rows'][0]['allocated_cost'], 0.0001);
        $this->assertEqualsWithDelta(33.33, (float) $resultado['rows'][1]['allocated_cost'], 0.0001);
        $this->assertEqualsWithDelta(33.34, (float) $resultado['rows'][2]['allocated_cost'], 0.0001);

        $suma = 0;

        foreach ($resultado['rows'] as $fila) {
            $suma += (float) $fila['allocated_cost'];
        }

        $this->assertEqualsWithDelta(100, $suma, 0.0001, 'La suma de los renglones es exactamente el gasto.');
    }

    /**
     * CA3: por peso, 100 kg y 100 kg: A 500.000 (8.500.000, 85.000 c/u) y B 500.000 (2.500.000, 50.000 c/u).
     *
     * @group importaciones
     * @test
     */
    public function test_reparto_por_peso()
    {
        $resultado = ImportDispatchAllocationCalculator::calculate($this->despacho_en_dolares('weight'), $this->renglones(), [$this->gasto('freight', 1000000)], false);

        $this->assert_fila($resultado['rows'][0], 8000000, 500000, 8500000, 85000, 'A');
        $this->assert_fila($resultado['rows'][1], 2000000, 500000, 2500000, 50000, 'B');
    }

    /**
     * CA3: por peso, a B le falta el peso: `DomainException` con el texto exacto (y con dos faltantes, separados por
     * coma).
     *
     * @group importaciones
     * @test
     */
    public function test_por_peso_falta_el_peso()
    {
        try {
            ImportDispatchAllocationCalculator::calculate($this->despacho_en_dolares('weight'), $this->renglones(false), [$this->gasto('freight', 1000000)], false);

            $this->fail('Tenia que lanzar DomainException por el peso faltante.');
        } catch (\DomainException $e) {
            $this->assertSame('Para repartir por peso falta el peso de: Vainilla.', $e->getMessage());
        }

        $renglones = $this->renglones(false);
        $renglones[0]['unit_weight'] = null;

        try {
            ImportDispatchAllocationCalculator::calculate($this->despacho_en_dolares('weight'), $renglones, [$this->gasto('freight', 1000000)], false);

            $this->fail('Tenia que lanzar DomainException por los pesos faltantes.');
        } catch (\DomainException $e) {
            $this->assertSame('Para repartir por peso falta el peso de: Cacao en polvo, Vainilla.', $e->getMessage());
        }
    }

    /**
     * CA3: por valor no hace falta el peso (no lanza nada).
     *
     * @group importaciones
     * @test
     */
    public function test_por_valor_no_pide_peso()
    {
        $resultado = ImportDispatchAllocationCalculator::calculate($this->despacho_en_dolares('value'), $this->renglones(false), [$this->gasto('freight', 1000000)], false);

        $this->assertCount(2, $resultado['rows']);
    }

    /**
     * CA4: con los gastos completos y una cuenta que recupera IVA, solo el neto (2.500.000) se reparte: A 10.000.000
     * (100.000 c/u) y B 2.500.000 (50.000 c/u); el IVA (2.142.000) y las percepciones (600.000 + 600.000) son credito.
     *
     * @group importaciones
     * @test
     */
    public function test_iva_y_percepciones_son_credito_no_costo()
    {
        $resultado = ImportDispatchAllocationCalculator::calculate($this->despacho_en_dolares(), $this->renglones(), $this->gastos_completos(), false);

        $this->assert_fila($resultado['rows'][0], 8000000, 2000000, 10000000, 100000, 'A');
        $this->assert_fila($resultado['rows'][1], 2000000, 500000, 2500000, 50000, 'B');
        $this->assertEqualsWithDelta(2500000, (float) $resultado['cost_to_allocate'], self::DELTA);

        $this->assertEqualsWithDelta(2142000, (float) $resultado['credits']['vat'], self::DELTA);
        $this->assertEqualsWithDelta(600000, (float) $resultado['credits']['vat_perception'], self::DELTA);
        $this->assertEqualsWithDelta(600000, (float) $resultado['credits']['income_tax_perception'], self::DELTA);
        $this->assertEqualsWithDelta(0, (float) $resultado['credits']['iibb_perception'], self::DELTA);
    }

    /**
     * La percepcion de IIBB es siempre credito (no entra al costo con ninguna condicion fiscal) y un credito en dolares
     * se pasa a pesos con el TC del despacho.
     *
     * @group importaciones
     * @test
     */
    public function test_la_percepcion_de_iibb_es_siempre_credito()
    {
        $gasto = $this->gasto('duties', 1000, ['moneda_id' => 2, 'iibb_perception' => 50]);

        foreach ([false, true] as $iva_es_costo) {

            $resultado = ImportDispatchAllocationCalculator::calculate($this->despacho_en_dolares(), $this->renglones(), [$gasto], $iva_es_costo);

            $this->assertEqualsWithDelta(50000, (float) $resultado['credits']['iibb_perception'], self::DELTA, 'La percepcion de IIBB de 50 u$s es credito por 50.000 pesos.');
            $this->assertEqualsWithDelta(1000000, (float) $resultado['cost_to_allocate'], self::DELTA, 'Solo el neto (1.000 u$s) es costo.');
        }
    }

    /**
     * CA9: con una cuenta que NO recupera IVA el IVA (2.142.000) suma al costo a repartir (4.642.000): A 11.713.600 y B
     * 2.928.400; las percepciones de IVA y de Ganancias siguen siendo credito y el IVA ya no.
     *
     * @group importaciones
     * @test
     */
    public function test_iva_al_costo_si_la_cuenta_no_recupera_iva()
    {
        $resultado = ImportDispatchAllocationCalculator::calculate($this->despacho_en_dolares(), $this->renglones(), $this->gastos_completos(), true);

        $this->assert_fila($resultado['rows'][0], 8000000, 3713600, 11713600, 117136, 'A');
        $this->assert_fila($resultado['rows'][1], 2000000, 928400, 2928400, 58568, 'B');
        $this->assertEqualsWithDelta(4642000, (float) $resultado['cost_to_allocate'], self::DELTA);

        $this->assertEqualsWithDelta(0, (float) $resultado['credits']['vat'], self::DELTA, 'El IVA ya no es credito.');
        $this->assertEqualsWithDelta(600000, (float) $resultado['credits']['vat_perception'], self::DELTA, 'La percepcion de IVA sigue siendo credito.');
        $this->assertEqualsWithDelta(600000, (float) $resultado['credits']['income_tax_perception'], self::DELTA, 'La de Ganancias tambien.');
    }
}
