<?php

namespace Tests\Feature\CentrosDeCosto;

use Illuminate\Support\Facades\DB;

/**
 * Centros de costo (d1) - informe operativo "Imputaciones por centro" SIN contabilidad (CA14), decision 1 del
 * plan: la extension `centros_de_costo` funciona sola, y el informe sale de las imputaciones, nunca del mayor.
 *
 * Escenario (dueño con `centros_de_costo` y SIN `contabilidad`), informe del 01/12/2026 al 31/12/2026:
 *  - gasto neto 10.000 al 60/40 HEL/POL del 01/12 (pesos);
 *  - compra de total 20.000 al 100% POL del 02/12 (pesos);
 *  - gasto neto 1.000 100% HEL del 15/11 (fuera del rango);
 *  - gasto en dolares neto 100 100% HEL del 03/12.
 *
 * IMPORTANTE (PHP 7.4): el codigo tiene que correr en PHP 7.4 (ver RESTRICCIONES.md de la mision).
 */
class Informe_de_imputaciones_sin_contabilidad_Test extends CentrosDeCostoTestCase
{
    /**
     * Fila del informe de un centro y una moneda.
     *
     * @param array $modelos
     * @param string $codigo
     * @param int $moneda_id
     * @return array|null
     */
    protected function fila_del_informe($modelos, $codigo, $moneda_id)
    {
        foreach ($modelos as $fila) {

            if ($fila['code'] === $codigo && (int) $fila['moneda_id'] === (int) $moneda_id) {
                return $fila;
            }
        }

        return null;
    }

    /**
     * CA14: HEL en pesos (gastos 6.000, compras 0), POL en pesos (gastos 4.000, compras 20.000), HEL en
     * dolares (gastos 100) y totales en pesos de 30.000; ninguna SQL del request toca las tablas contables.
     *
     * @group centros_de_costo
     * @test
     */
    public function test_informe_por_centro_y_moneda()
    {
        $this->exigir_esquema();

        $this->quitar_extension_contabilidad();
        $this->dar_extension_centros();

        $hel = $this->crear_centro('HEL', 'Helados');
        $pol = $this->crear_centro('POL', 'Polvos');
        $luz = $this->crear_concepto_de_gasto('Luz');
        $caja = $this->crear_caja_abierta('Mostrador');
        $caja_usd = $this->crear_caja_en_dolares('Caja dolares');

        /* Gasto de 10.000 neto al 60/40 del 01/12/2026. */
        $this->gasto_con_centros($luz, 12100, 2100, $caja, [$this->imputacion($hel, 60), $this->imputacion($pol, 40)], '2026-12-01 10:00:00');

        /* Compra de 20.000 al 100% POL del 02/12/2026 (articulo exento de IVA: total = neto). */
        $proveedor = $this->crear_proveedor_cc('zz Proveedor del informe');
        $articulo = $this->articulo_con_iva('0');

        $respuesta = $this->postear_compra($proveedor, $articulo, [$this->imputacion($pol, 100)], 20000);

        $respuesta->assertStatus(201);

        $compra_id = (int) $respuesta->json('model.id');

        $this->assertEqualsWithDelta(20000, (float) DB::table('provider_orders')->where('id', $compra_id)->value('total'), self::DELTA, 'Precondicion: la compra totaliza 20.000.');

        DB::table('provider_orders')->where('id', $compra_id)->update(['created_at' => '2026-12-02 10:00:00']);

        /* Gasto de 1.000 neto del 15/11/2026: fuera del rango. */
        $this->gasto_con_centros($luz, 1210, 210, $caja, [$this->imputacion($hel, 100)], '2026-11-15 10:00:00');

        /* Gasto en dolares de 100 neto del 03/12/2026. */
        $this->avanzar_reloj();

        $payload_usd = $this->payload_de_gasto($luz, 121, 21, $caja_usd, [$this->imputacion($hel, 100)], '2026-12-03 10:00:00');
        $payload_usd['moneda_id'] = 2;

        $this->postJson('api/expense', $payload_usd)->assertStatus(201);

        /* El informe, midiendo las SQL del request. */
        $respuesta = null;

        $consultas = $this->sql_de(function () use (&$respuesta) {
            $respuesta = $this->getJson('api/cost-center-report?desde=2026-12-01&hasta=2026-12-31');
        });

        $respuesta->assertStatus(200);

        $modelos = $respuesta->json('models');

        $hel_pesos = $this->fila_del_informe($modelos, 'HEL', 1);
        $pol_pesos = $this->fila_del_informe($modelos, 'POL', 1);
        $hel_dolares = $this->fila_del_informe($modelos, 'HEL', 2);

        $this->assertNotNull($hel_pesos, 'Fila de HEL en pesos.');
        $this->assertNotNull($pol_pesos, 'Fila de POL en pesos.');
        $this->assertNotNull($hel_dolares, 'Fila de HEL en dolares.');
        $this->assertNull($this->fila_del_informe($modelos, 'POL', 2), 'POL no tiene movimiento en dolares: no hay fila.');

        $this->assertEqualsWithDelta(6000, (float) $hel_pesos['gastos'], self::DELTA, 'HEL pesos: gastos (el del 15/11 queda afuera)');
        $this->assertEqualsWithDelta(0, (float) $hel_pesos['compras'], self::DELTA, 'HEL pesos: compras');
        $this->assertEqualsWithDelta(6000, (float) $hel_pesos['total'], self::DELTA, 'HEL pesos: total');

        $this->assertEqualsWithDelta(4000, (float) $pol_pesos['gastos'], self::DELTA, 'POL pesos: gastos');
        $this->assertEqualsWithDelta(20000, (float) $pol_pesos['compras'], self::DELTA, 'POL pesos: compras');
        $this->assertEqualsWithDelta(24000, (float) $pol_pesos['total'], self::DELTA, 'POL pesos: total');

        $this->assertEqualsWithDelta(100, (float) $hel_dolares['gastos'], self::DELTA, 'HEL dolares: gastos');

        $totales = $respuesta->json('totales_por_moneda');

        $this->assertEqualsWithDelta(30000, (float) $totales['1']['total'], self::DELTA, 'Total en pesos');
        $this->assertEqualsWithDelta(10000, (float) $totales['1']['gastos'], self::DELTA, 'Gastos en pesos');
        $this->assertEqualsWithDelta(20000, (float) $totales['1']['compras'], self::DELTA, 'Compras en pesos');
        $this->assertEqualsWithDelta(100, (float) $totales['2']['total'], self::DELTA, 'Total en dolares');

        /* Sale de las imputaciones: ninguna sentencia toca las tablas contables. */
        $this->assertGreaterThan(0, count($consultas), 'El listener tiene que haber visto las consultas del informe.');

        $contables = $this->sentencias_que_tocan($consultas, 'journal_entr|accounting_');

        $this->assertCount(0, $contables, 'El informe operativo no puede tocar tablas contables. Primera: '.(isset($contables[0]) ? $contables[0] : ''));
    }
}
