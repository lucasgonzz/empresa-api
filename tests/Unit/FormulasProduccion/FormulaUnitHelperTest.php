<?php

namespace Tests\Unit\FormulasProduccion;

use App\Http\Controllers\Helpers\formulas\FormulaUnitHelper;
use Tests\TestCase;

/**
 * Formulas y produccion (a2a) - conversion pura de unidades (`FormulaUnitHelper`).
 *
 * Cubre CA20. Contrato: `FormulaUnitHelper::to_stock_units($cantidad, $unidad_formula,
 * $unidad_del_insumo, $medida)` convierte una cantidad escrita en la unidad de la formula
 * ('mg', 'g', 'kg', 'ml', 'cc', 'l', 'cm', 'm' o 'same') a unidades de stock del insumo.
 * `$unidad_del_insumo` es la fila de `unidad_medidas` del insumo (objeto con `name`, `magnitude` y
 * `base_factor`); `$medida` es `articles.medida` (contenido por unidad de stock, null = 1).
 * Cuando las magnitudes no coinciden (o el insumo no tiene magnitud) lanza una excepcion.
 * No usa la base: los objetos de unidad se arman en memoria.
 *
 * Sintaxis: PHP 7.4 estricto (nada de PHP 8).
 */
class FormulaUnitHelperTest extends TestCase
{
    /**
     * Arma en memoria la fila de una unidad de medida.
     *
     * @param string $nombre
     * @param string|null $magnitud
     * @param float|null $factor
     * @return object
     */
    protected function unidad($nombre, $magnitud, $factor)
    {
        return (object) ['name' => $nombre, 'magnitude' => $magnitud, 'base_factor' => $factor];
    }

    /**
     * 2900 ml de leche (Litro, sin medida) son 2,9 litros de stock.
     *
     * @test
     */
    public function test_mililitros_a_litros()
    {
        $this->assertEqualsWithDelta(2.9, FormulaUnitHelper::to_stock_units(2900, 'ml', $this->unidad('Litro', 'volume', 1000), null), 0.000001);
    }

    /**
     * 800 g de azucar que se compra en bolsas de 25 kg son 0,032 bolsas.
     *
     * @test
     */
    public function test_gramos_a_bolsas_de_25_kilos()
    {
        $this->assertEqualsWithDelta(0.032, FormulaUnitHelper::to_stock_units(800, 'g', $this->unidad('Kilo', 'mass', 1000), 25), 0.000001);
    }

    /**
     * 15 g de un insumo en kilos son 0,015 kg.
     *
     * @test
     */
    public function test_gramos_a_kilos()
    {
        $this->assertEqualsWithDelta(0.015, FormulaUnitHelper::to_stock_units(15, 'g', $this->unidad('Kilo', 'mass', 1000), null), 0.000001);
    }

    /**
     * 1 kg de un insumo que se lleva en gramos son 1000 gramos de stock.
     *
     * @test
     */
    public function test_kilos_a_gramos()
    {
        $this->assertEqualsWithDelta(1000.0, FormulaUnitHelper::to_stock_units(1, 'kg', $this->unidad('Gramo', 'mass', 1), null), 0.000001);
    }

    /**
     * "Igual que el insumo" devuelve la cantidad tal cual, aunque el insumo no tenga magnitud.
     *
     * @test
     */
    public function test_igual_que_el_insumo_devuelve_la_cantidad()
    {
        $this->assertEqualsWithDelta(7.5, FormulaUnitHelper::to_stock_units(7.5, 'same', $this->unidad('Rollo', null, null), null), 0.000001);
    }

    /**
     * Gramos contra un insumo en litros no se puede convertir.
     *
     * @test
     */
    public function test_magnitudes_distintas_lanza_error()
    {
        $this->expectException(\Exception::class);

        FormulaUnitHelper::to_stock_units(500, 'g', $this->unidad('Litro', 'volume', 1000), null);
    }

    /**
     * Un insumo sin magnitud (Rollo) solo admite "igual que el insumo".
     *
     * @test
     */
    public function test_insumo_sin_magnitud_lanza_error()
    {
        $this->expectException(\Exception::class);

        FormulaUnitHelper::to_stock_units(5, 'g', $this->unidad('Rollo', null, null), null);
    }
}
