<?php

namespace Tests\Feature\FormulasProduccion;

/**
 * Formulas y produccion (a2a) - trazabilidad de lotes a traves de la produccion.
 *
 * Cubre CA14: desde el lote del producto se ve con que lotes de insumo se hizo (hacia atras) y a
 * quien se vendio (hacia adelante); desde un lote de insumo se ve en que producto termino.
 * El contrato de las filas esta en el docblock de `FormulasProduccionTestCase`.
 *
 * Sintaxis: PHP 7.4 estricto (nada de PHP 8).
 */
class Trazabilidad_de_produccion_Test extends FormulasProduccionTestCase
{
    /**
     * Primera fila de una lista con ese tipo, o null.
     *
     * @param array $filas
     * @param string $tipo
     * @return array|null
     */
    protected function fila_de_tipo($filas, $tipo)
    {
        foreach ($filas as $fila) {
            if (isset($fila['tipo']) && $fila['tipo'] === $tipo) {
                return $fila;
            }
        }

        return null;
    }

    /**
     * CA14: orden de 12 baldes y venta de 2 a "Heladeria Centro".
     *
     * @group formulas
     * @test
     */
    public function test_hacia_atras_y_hacia_adelante()
    {
        $e = $this->escenario_base();

        $recipe_id = $this->guardar_formula($this->payload_formula($e));

        $orden_id = $this->confirmar_orden($recipe_id, 12, ['production_date' => '2026-12-01']);

        $cliente = $this->crear_cliente('Heladería Centro');

        $this->crear_venta(
            [['article' => $e['producto'], 'amount' => 2, 'price' => 5000]],
            ['client_id' => $cliente->id]
        );

        /* Lote del producto. */
        $lote_producto = $this->lote_id($e['producto'], 'L-20261201-01');

        $this->assertNotNull($lote_producto);

        $respuesta = $this->getJson('api/article-lots/'.$lote_producto.'/trazabilidad');

        $respuesta->assertStatus(200);

        $origen = $this->fila_de_tipo($respuesta->json('de_donde_vino'), 'produccion');

        $this->assertNotNull($origen, '"De donde vino" tiene que traer la produccion.');
        $this->assertEquals($orden_id, (int) $origen['production_batch_id']);
        $this->assertEquals(1, (int) $origen['run_number']);
        $this->assertEquals(12.0, (float) $origen['amount']);

        $this->assertCount(4, $origen['inputs'], 'Leche L1, Leche L2, Azucar y Estabilizante.');

        $leche_l1 = null;
        $leche_l2 = null;
        $azucar = null;
        $estabilizante = null;

        foreach ($origen['inputs'] as $insumo) {
            if ((int) $insumo['article_id'] === (int) $e['leche']->id && $insumo['lot_code'] === 'L1') {
                $leche_l1 = $insumo;
            }
            if ((int) $insumo['article_id'] === (int) $e['leche']->id && $insumo['lot_code'] === 'L2') {
                $leche_l2 = $insumo;
            }
            if ((int) $insumo['article_id'] === (int) $e['azucar']->id) {
                $azucar = $insumo;
            }
            if ((int) $insumo['article_id'] === (int) $e['estabilizante']->id) {
                $estabilizante = $insumo;
            }
        }

        $this->assertNotNull($leche_l1, 'Leche del lote L1.');
        $this->assertEquals(3.0, (float) $leche_l1['amount']);
        $this->assertSame('2027-01-10', substr((string) $leche_l1['expiration_date'], 0, 10));

        $this->assertNotNull($leche_l2, 'Leche del lote L2.');
        $this->assertEquals(14.4, (float) $leche_l2['amount']);
        $this->assertSame('2027-01-20', substr((string) $leche_l2['expiration_date'], 0, 10));

        $this->assertNotNull($azucar);
        $this->assertNull($azucar['lot_code'], 'El azucar no usa lotes.');
        $this->assertEquals(4.8, (float) $azucar['amount']);

        $this->assertNotNull($estabilizante);
        $this->assertNull($estabilizante['lot_code']);
        $this->assertEquals(0.09, (float) $estabilizante['amount']);

        $venta = $this->fila_de_tipo($respuesta->json('a_donde_fue'), 'venta');

        $this->assertNotNull($venta, '"A donde fue" sigue trayendo la venta (a1).');
        $this->assertSame('Heladería Centro', $venta['client_name']);
        $this->assertEquals(-2.0, (float) $venta['amount']);

        /* Lote L1 de la leche: a donde fue. */
        $trazabilidad_l1 = $this->getJson('api/article-lots/'.$e['lotes']['L1'].'/trazabilidad');

        $trazabilidad_l1->assertStatus(200);

        $consumo = $this->fila_de_tipo($trazabilidad_l1->json('a_donde_fue'), 'consumo_produccion');

        $this->assertNotNull($consumo, 'El lote del insumo cuenta en que produccion se uso.');
        $this->assertEquals($orden_id, (int) $consumo['production_batch_id']);
        $this->assertEquals(1, (int) $consumo['run_number']);
        $this->assertSame('Balde helado DDL', $consumo['product_name']);
        $this->assertSame('L-20261201-01', $consumo['product_lot_code']);
        $this->assertEquals(-3.0, (float) $consumo['amount']);
    }
}
