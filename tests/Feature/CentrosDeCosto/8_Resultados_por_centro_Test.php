<?php

namespace Tests\Feature\CentrosDeCosto;

/**
 * Centros de costo (d1) - informe "Resultados por centro" desde el mayor (CA13).
 *
 * `GET api/contabilidad/resultados-por-centro?desde&hasta` agrupa ingresos y egresos por centro (mas la fila
 * "Sin centro") con las mismas exclusiones que el estado de resultados, y su `total.resultado` cuadra con el
 * `resultado` del estado de resultados del mismo rango. Pide las dos extensiones y los dos permisos.
 *
 * Escenario: gasto de Luz neto 10.000 al 60/40 HEL/POL, gasto de Luz neto 500 sin centros, asiento manual
 * D Gastos generales 1.000 HEL / H Caja 1.000, y asiento manual D Caja 3.000 / H Ventas 3.000 (Ventas con HEL).
 *
 * IMPORTANTE (PHP 7.4): el codigo tiene que correr en PHP 7.4 (ver RESTRICCIONES.md de la mision).
 */
class Resultados_por_centro_Test extends CentrosDeCostoTestCase
{
    /** Ruta del informe en junio de 2030. */
    const RUTA = 'api/contabilidad/resultados-por-centro?desde=2030-06-01&hasta=2030-06-30';

    /**
     * Arma el escenario del informe y procesa los asientos.
     *
     * @return array  [hel, pol]
     */
    protected function escenario_de_resultados()
    {
        list($hel, $pol, $luz, $caja) = $this->escenario_base();

        $this->gasto_con_centros($luz, 12100, 2100, $caja, [$this->imputacion($hel, 60), $this->imputacion($pol, 40)]);
        $this->gasto_con_centros($luz, 605, 105, $caja);

        $this->postJson('api/contabilidad/asientos', [
            'date'        => '2030-06-05',
            'description' => 'Gasto manual de helados',
            'lines'       => [
                ['accounting_account_id' => $this->cuenta_id('5.2.01'), 'debit' => 1000, 'credit' => 0, 'cost_center_id' => $hel->id],
                ['accounting_account_id' => $this->cuenta_id('1.1.01.01'), 'debit' => 0, 'credit' => 1000],
            ],
        ])->assertStatus(201);

        $this->postJson('api/contabilidad/asientos', [
            'date'        => '2030-06-06',
            'description' => 'Venta manual de helados',
            'lines'       => [
                ['accounting_account_id' => $this->cuenta_id('1.1.01.01'), 'debit' => 3000, 'credit' => 0],
                ['accounting_account_id' => $this->cuenta_id('4.1'), 'debit' => 0, 'credit' => 3000, 'cost_center_id' => $hel->id],
            ],
        ])->assertStatus(201);

        $this->procesar();

        return [$hel, $pol];
    }

    /**
     * Fila del informe de un centro (por codigo) o de "Sin centro" (codigo null).
     *
     * @param array $modelos
     * @param string|null $codigo
     * @return array|null
     */
    protected function fila_de($modelos, $codigo)
    {
        foreach ($modelos as $fila) {

            if (is_null($codigo) && is_null($fila['cost_center_id'])) {
                return $fila;
            }

            if (!is_null($codigo) && isset($fila['code']) && $fila['code'] === $codigo) {
                return $fila;
            }
        }

        return null;
    }

    /**
     * CA13: HEL (ingresos 3.000, egresos 7.000, resultado -4.000), POL (0, 4.000, -4.000) y "Sin centro"
     * (0, 500, -500); el total es -8.500 y coincide con el resultado del estado de resultados del rango.
     *
     * @group centros_de_costo
     * @test
     */
    public function test_filas_y_cuadre_con_estado()
    {
        $this->escenario_de_resultados();

        $respuesta = $this->getJson(self::RUTA);

        $respuesta->assertStatus(200);

        $modelos = $respuesta->json('models');

        $hel = $this->fila_de($modelos, 'HEL');
        $pol = $this->fila_de($modelos, 'POL');
        $sin = $this->fila_de($modelos, null);

        $this->assertNotNull($hel, 'Fila de HEL.');
        $this->assertNotNull($pol, 'Fila de POL.');
        $this->assertNotNull($sin, 'Fila "Sin centro" (cost_center_id null).');

        $this->assertEqualsWithDelta(3000, (float) $hel['ingresos'], self::DELTA, 'HEL ingresos');
        $this->assertEqualsWithDelta(7000, (float) $hel['egresos'], self::DELTA, 'HEL egresos');
        $this->assertEqualsWithDelta(-4000, (float) $hel['resultado'], self::DELTA, 'HEL resultado');

        $this->assertEqualsWithDelta(0, (float) $pol['ingresos'], self::DELTA, 'POL ingresos');
        $this->assertEqualsWithDelta(4000, (float) $pol['egresos'], self::DELTA, 'POL egresos');
        $this->assertEqualsWithDelta(-4000, (float) $pol['resultado'], self::DELTA, 'POL resultado');

        $this->assertEqualsWithDelta(0, (float) $sin['ingresos'], self::DELTA, 'Sin centro ingresos');
        $this->assertEqualsWithDelta(500, (float) $sin['egresos'], self::DELTA, 'Sin centro egresos');
        $this->assertEqualsWithDelta(-500, (float) $sin['resultado'], self::DELTA, 'Sin centro resultado');

        $this->assertEqualsWithDelta(3000, (float) $respuesta->json('total.ingresos'), self::DELTA, 'Total ingresos');
        $this->assertEqualsWithDelta(11500, (float) $respuesta->json('total.egresos'), self::DELTA, 'Total egresos');
        $this->assertEqualsWithDelta(-8500, (float) $respuesta->json('total.resultado'), self::DELTA, 'Total resultado');

        $estado = $this->estado_de_resultados(self::DESDE, self::HASTA);

        $this->assertEqualsWithDelta((float) $estado['resultado'], (float) $respuesta->json('total.resultado'), self::DELTA, 'El total cuadra con el estado de resultados del mismo rango.');
    }

    /**
     * CA13: 403 sin `centros_de_costo` y 403 sin `contabilidad`; y los permisos: pide `contabilidad.index` y
     * `centros_de_costo.index` los dos.
     *
     * @group centros_de_costo
     * @test
     */
    public function test_403_sin_alguna_extension()
    {
        $this->escenario_de_resultados();

        $this->getJson(self::RUTA)->assertStatus(200);

        /* Sin contabilidad (con centros). */
        $this->quitar_extension_contabilidad();

        $sin_contabilidad = $this->getJson(self::RUTA);

        $sin_contabilidad->assertStatus(403);
        $this->assertStringContainsString('contabilidad', (string) $sin_contabilidad->json('message'));

        /* Sin centros (con contabilidad). */
        $this->dar_extension_contabilidad();
        $this->quitar_extension_centros();

        $sin_centros = $this->getJson(self::RUTA);

        $sin_centros->assertStatus(403);
        $this->assertSame(self::MENSAJE_SIN_EXTENSION, $sin_centros->json('message'));

        /* Permisos de un empleado con las dos extensiones del dueño. */
        $this->dar_extension_centros();

        $solo_contabilidad = $this->crear_empleado(['contabilidad.index']);

        $this->actuar_como($solo_contabilidad);

        $this->getJson(self::RUTA)->assertStatus(403);

        $this->volver_al_duenio();

        $solo_centros = $this->crear_empleado(['centros_de_costo.index']);

        $this->actuar_como($solo_centros);

        $this->getJson(self::RUTA)->assertStatus(403);

        $this->volver_al_duenio();

        $con_los_dos = $this->crear_empleado(['contabilidad.index', 'centros_de_costo.index']);

        $this->actuar_como($con_los_dos);

        $this->getJson(self::RUTA)->assertStatus(200);
    }
}
