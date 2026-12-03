<?php

namespace Tests\Feature\CentrosDeCosto;

/**
 * Centros de costo (d1) - filtro por centro en el mayor y en el estado de resultados (CA11 y CA12).
 *
 * `cost_center_id` ausente = la respuesta de siempre; un id = solo los renglones de ese centro; `0` = solo los
 * renglones sin centro. El saldo anterior del mayor tambien se filtra.
 *
 * Escenario (reloj fijo 01/06/2030): gasto de Luz neto 10.000 al 60/40 entre HEL y POL (junio), gasto de Luz
 * neto 1.000 al 100% POL el 15/05/2030, asiento manual D Gastos generales 1.000 HEL / H Caja, y gasto de Luz
 * neto 500 sin centros.
 *
 * IMPORTANTE (PHP 7.4): el codigo tiene que correr en PHP 7.4 (ver RESTRICCIONES.md de la mision).
 */
class Mayor_y_estado_de_resultados_por_centro_Test extends CentrosDeCostoTestCase
{
    /**
     * Mayor de una cuenta del dueño en junio de 2030 con filtro de centro opcional.
     *
     * @param int $cuenta_id
     * @param int|string|null $centro  null = sin el parametro.
     * @return \Illuminate\Testing\TestResponse
     */
    protected function mayor_de($cuenta_id, $centro = null)
    {
        $url = 'api/contabilidad/mayor?cuenta_id='.$cuenta_id.'&desde='.self::DESDE.'&hasta='.self::HASTA;

        if (!is_null($centro)) {
            $url .= '&cost_center_id='.$centro;
        }

        return $this->getJson($url)->assertStatus(200);
    }

    /**
     * Estado de resultados de junio de 2030 con filtro de centro opcional.
     *
     * @param int|string|null $centro  null = sin el parametro.
     * @return array
     */
    protected function estado_por_centro($centro = null)
    {
        $url = 'api/contabilidad/estado-de-resultados?desde='.self::DESDE.'&hasta='.self::HASTA;

        if (!is_null($centro)) {
            $url .= '&cost_center_id='.$centro;
        }

        return $this->getJson($url)->assertStatus(200)->json();
    }

    /**
     * CA11: mayor de Luz de junio. Con HEL: un movimiento al debe de 6.000, saldo anterior 0 y final 6.000; con
     * POL: saldo anterior 1.000 (el gasto de mayo) y final 5.000; sin el parametro: dos movimientos del mes,
     * saldo anterior 1.000 y final 11.000 (igual que hoy); con `0`: solo los renglones sin centro.
     *
     * @group centros_de_costo
     * @test
     */
    public function test_mayor_filtrado()
    {
        list($hel, $pol, $luz, $caja) = $this->escenario_base();

        $this->gasto_con_centros($luz, 12100, 2100, $caja, [$this->imputacion($hel, 60), $this->imputacion($pol, 40)]);
        $this->gasto_con_centros($luz, 1210, 210, $caja, [$this->imputacion($pol, 100)], '2030-05-15 10:00:00');

        $this->procesar();

        $cuenta_luz = $this->cuenta_id_por_nombre('Luz');

        $this->assertNotNull($cuenta_luz, 'Precondicion: el concepto Luz tiene su subcuenta.');

        $de_hel = $this->mayor_de($cuenta_luz, $hel->id);

        $this->assertCount(1, $de_hel->json('models'), 'HEL: un movimiento en junio.');
        $this->assertEqualsWithDelta(6000, (float) $de_hel->json('models.0.debit'), self::DELTA);
        $this->assertEqualsWithDelta(0, (float) $de_hel->json('opening_balance'), self::DELTA, 'HEL: saldo anterior.');
        $this->assertEqualsWithDelta(6000, (float) $de_hel->json('closing_balance'), self::DELTA, 'HEL: saldo final.');

        $de_pol = $this->mayor_de($cuenta_luz, $pol->id);

        $this->assertCount(1, $de_pol->json('models'), 'POL: un movimiento en junio.');
        $this->assertEqualsWithDelta(4000, (float) $de_pol->json('models.0.debit'), self::DELTA);
        $this->assertEqualsWithDelta(1000, (float) $de_pol->json('opening_balance'), self::DELTA, 'POL: el saldo anterior es el gasto de mayo.');
        $this->assertEqualsWithDelta(5000, (float) $de_pol->json('closing_balance'), self::DELTA, 'POL: saldo final.');

        $sin_parametro = $this->mayor_de($cuenta_luz);

        $this->assertCount(2, $sin_parametro->json('models'), 'Sin el parametro: los dos movimientos del mes, como hoy.');
        $this->assertEqualsWithDelta(1000, (float) $sin_parametro->json('opening_balance'), self::DELTA);
        $this->assertEqualsWithDelta(11000, (float) $sin_parametro->json('closing_balance'), self::DELTA);

        /* Un gasto sin centros aparece solo con cost_center_id = 0. */
        $this->gasto_con_centros($luz, 605, 105, $caja);

        $this->procesar();

        $sin_centro = $this->mayor_de($cuenta_luz, 0);

        $this->assertCount(1, $sin_centro->json('models'), 'cost_center_id=0: solo el renglon sin centro.');
        $this->assertEqualsWithDelta(500, (float) $sin_centro->json('models.0.debit'), self::DELTA);
        $this->assertEqualsWithDelta(0, (float) $sin_centro->json('opening_balance'), self::DELTA, 'El gasto de mayo tenia centro: no cuenta como saldo anterior sin centro.');
        $this->assertEqualsWithDelta(500, (float) $sin_centro->json('closing_balance'), self::DELTA);

        $this->assertCount(3, $this->mayor_de($cuenta_luz)->json('models'), 'Sin el parametro entran los tres.');
        $this->assertEqualsWithDelta(11500, (float) $this->mayor_de($cuenta_luz)->json('closing_balance'), self::DELTA);
    }

    /**
     * CA12: estado de resultados con HEL: egresos 7.000 (6.000 del gasto + 1.000 del manual) y resultado -7.000;
     * con POL: 4.000; con `0`: 500; sin el parametro: 11.500 (todo, como hoy).
     *
     * @group centros_de_costo
     * @test
     */
    public function test_estado_filtrado_y_sin_parametro_igual()
    {
        list($hel, $pol, $luz, $caja) = $this->escenario_base();

        $this->gasto_con_centros($luz, 12100, 2100, $caja, [$this->imputacion($hel, 60), $this->imputacion($pol, 40)]);
        $this->gasto_con_centros($luz, 605, 105, $caja);

        $this->postJson('api/contabilidad/asientos', [
            'date'        => '2030-06-05',
            'description' => 'Manual con centro',
            'lines'       => [
                ['accounting_account_id' => $this->cuenta_id('5.2.01'), 'debit' => 1000, 'credit' => 0, 'cost_center_id' => $hel->id],
                ['accounting_account_id' => $this->cuenta_id('1.1.01.01'), 'debit' => 0, 'credit' => 1000],
            ],
        ])->assertStatus(201);

        $this->procesar();

        $de_hel = $this->estado_por_centro($hel->id);

        $this->assertEqualsWithDelta(7000, (float) $de_hel['egresos']['total'], self::DELTA, 'Egresos de HEL');
        $this->assertEqualsWithDelta(0, (float) $de_hel['ingresos']['total'], self::DELTA, 'Ingresos de HEL');
        $this->assertEqualsWithDelta(-7000, (float) $de_hel['resultado'], self::DELTA, 'Resultado de HEL');

        $this->assertEqualsWithDelta(4000, (float) $this->estado_por_centro($pol->id)['egresos']['total'], self::DELTA, 'Egresos de POL');
        $this->assertEqualsWithDelta(500, (float) $this->estado_por_centro(0)['egresos']['total'], self::DELTA, 'Egresos sin centro');

        $todo = $this->estado_por_centro();

        $this->assertEqualsWithDelta(11500, (float) $todo['egresos']['total'], self::DELTA, 'Sin el parametro: egresos de todo el mayor, como hoy.');
        $this->assertEqualsWithDelta(-11500, (float) $todo['resultado'], self::DELTA);

        /* La suma de los tres filtros es el total: nada se pierde ni se cuenta dos veces. */
        $suma = (float) $de_hel['egresos']['total'] + (float) $this->estado_por_centro($pol->id)['egresos']['total'] + (float) $this->estado_por_centro(0)['egresos']['total'];

        $this->assertEqualsWithDelta((float) $todo['egresos']['total'], $suma, self::DELTA, 'HEL + POL + sin centro = total.');
    }
}
