<?php

namespace Tests\Feature\CentrosDeCosto;

use Illuminate\Support\Facades\DB;

/**
 * Centros de costo (d1), ronda 2 de la revision:
 *  1. un centro desactivado que YA figura en la distribucion guardada de un gasto o una compra (o en las lineas
 *     de un asiento manual) no bloquea la edicion; uno desactivado que entra como NUEVO si se rechaza;
 *  2. en modo importe, si la SPA reenvia los importes guardados y cambio la base, se reescalan en proporcion;
 *     si el usuario cambio los importes se validan contra la base nueva;
 *  3. el informe de imputaciones no hace una consulta por documento.
 *
 * IMPORTANTE (PHP 7.4): el codigo tiene que correr en PHP 7.4 (ver RESTRICCIONES.md de la mision).
 */
class Ronda_2_centros_inactivos_importes_y_consultas_Test extends CentrosDeCostoTestCase
{
    /**
     * Desactiva un centro directo en la tabla (lo que haria el ABM).
     *
     * @param object $centro
     * @return void
     */
    protected function desactivar($centro)
    {
        DB::table('cost_centers')->where('id', $centro->id)->update(['is_active' => 0]);
    }

    /**
     * Gasto 50/50 HEL/POL con HEL desactivado despues: editarlo reenviando la misma distribucion da 200 y la
     * conserva; sumar un centro desactivado NUEVO da 422 con el mensaje exacto.
     *
     * @group centros_de_costo
     * @test
     */
    public function test_gasto_con_centro_desactivado_ya_imputado_se_edita()
    {
        list($hel, $pol, $luz, $caja) = $this->escenario_base();

        $gasto = $this->gasto_con_centros($luz, 12100, 2100, $caja, [$this->imputacion($hel, 50), $this->imputacion($pol, 50)]);

        $this->desactivar($hel);

        $this->editar_gasto($gasto, $luz, 24200, 4200, $caja, [$this->imputacion($hel, 50), $this->imputacion($pol, 50)])->assertStatus(200);

        $filas = $this->filas_de_imputacion('expense', $gasto->id);

        $this->assertCount(2, $filas, 'La distribucion se conserva.');
        $this->assertEquals([$hel->id, $pol->id], $filas->pluck('cost_center_id')->map(function ($id) { return (int) $id; })->all());

        /* Uno desactivado que entra como nuevo: 422. */
        $env = $this->crear_centro('ENV', 'Envases', 0);

        $antes = $this->foto_de_documentos();

        $nuevo = $this->editar_gasto($gasto, $luz, 24200, 4200, $caja, [$this->imputacion($hel, 40), $this->imputacion($pol, 30), $this->imputacion($env, 30)]);

        $nuevo->assertStatus(422);
        $this->assertSame('El centro de costo Envases está desactivado.', $nuevo->json('message'));
        $this->assertEquals($antes, $this->foto_de_documentos(), 'El 422 no escribe.');

        /* Y un gasto NUEVO con el desactivado sigue dando 422 (el centro no estaba en ese documento). */
        $this->postear_gasto($luz, 12100, 2100, $caja, [$this->imputacion($hel, 100)])->assertStatus(422);
    }

    /**
     * Idem en una compra.
     *
     * @group centros_de_costo
     * @test
     */
    public function test_compra_con_centro_desactivado_ya_imputado_se_edita()
    {
        list($hel, $pol) = $this->escenario_base();

        $proveedor = $this->crear_proveedor_cc('zz Proveedor inactivo');
        $articulo = $this->articulo_al_21();

        $compra = $this->compra_con_centros($proveedor, $articulo, [$this->imputacion($hel, 50), $this->imputacion($pol, 50)]);

        $this->desactivar($hel);

        $this->avanzar_reloj();

        $this->putJson('api/provider-order/'.$compra->id, $this->payload_de_compra($proveedor, $articulo, 10000, [$this->imputacion($hel, 50), $this->imputacion($pol, 50)]))->assertStatus(200);

        $this->assertCount(2, $this->filas_de_imputacion('provider_order', $compra->id), 'La distribucion se conserva.');

        $env = $this->crear_centro('ENV', 'Envases', 0);

        $this->avanzar_reloj();

        $nuevo = $this->putJson('api/provider-order/'.$compra->id, $this->payload_de_compra($proveedor, $articulo, 10000, [$this->imputacion($hel, 40), $this->imputacion($pol, 30), $this->imputacion($env, 30)]));

        $nuevo->assertStatus(422);
        $this->assertSame('El centro de costo Envases está desactivado.', $nuevo->json('message'));
        $this->assertCount(2, $this->filas_de_imputacion('provider_order', $compra->id), 'El 422 deja la distribucion como estaba.');
    }

    /**
     * Asiento manual: editarlo con el centro desactivado que ya tenia da 200; poner uno desactivado en otro
     * renglon (que no lo tenia) da 422.
     *
     * @group centros_de_costo
     * @test
     */
    public function test_asiento_manual_con_centro_desactivado_ya_usado_se_edita()
    {
        list($hel, $pol) = $this->escenario_base();

        $payload = function ($centro_debe, $centro_haber = null) {
            $haber = ['accounting_account_id' => $this->cuenta_id('1.1.01.01'), 'debit' => 0, 'credit' => 1000];

            if (!is_null($centro_haber)) {
                $haber['cost_center_id'] = $centro_haber;
            }

            return [
                'date'        => '2030-06-05',
                'description' => 'Manual con centro',
                'lines'       => [
                    ['accounting_account_id' => $this->cuenta_id('5.2.01'), 'debit' => 1000, 'credit' => 0, 'cost_center_id' => $centro_debe],
                    $haber,
                ],
            ];
        };

        $alta = $this->postJson('api/contabilidad/asientos', $payload($hel->id));

        $alta->assertStatus(201);

        $id = (int) $alta->json('model.id');

        $this->desactivar($hel);

        $this->putJson('api/contabilidad/asientos/'.$id, $payload($hel->id))->assertStatus(200);

        $this->assertEquals($hel->id, (int) DB::table('journal_entry_lines')->where('journal_entry_id', $id)->whereNotNull('cost_center_id')->value('cost_center_id'));

        $env = $this->crear_centro('ENV', 'Envases', 0);

        $respuesta = $this->putJson('api/contabilidad/asientos/'.$id, $payload($hel->id, $env->id));

        $respuesta->assertStatus(422);
        $this->assertSame('El centro de costo Envases está desactivado.', $respuesta->json('message'));
    }

    /**
     * Modo importe: gasto de neto 10.000 con 7.000 / 3.000; se edita a neto 20.000 reenviando los mismos importes
     * -> 200 y se reescalan (14.000 / 6.000). Si el usuario cambia los importes, se validan contra la base nueva.
     *
     * @group centros_de_costo
     * @test
     */
    public function test_gasto_en_modo_importe_se_reescala_si_cambia_la_base()
    {
        list($hel, $pol, $luz, $caja) = $this->escenario_base();

        $gasto = $this->gasto_con_centros($luz, 12100, 2100, $caja, [$this->imputacion($hel, null, 7000), $this->imputacion($pol, null, 3000)]);

        $this->editar_gasto($gasto, $luz, 24200, 4200, $caja, [$this->imputacion($hel, null, 7000), $this->imputacion($pol, null, 3000)])->assertStatus(200);

        $modelos = $this->getJson('api/cost-center-allocations/expense/'.$gasto->id)->assertStatus(200)->json('models');

        $this->assertEqualsWithDelta(14000, (float) $modelos[0]['imputed_amount'], self::DELTA);
        $this->assertEqualsWithDelta(6000, (float) $modelos[1]['imputed_amount'], self::DELTA);

        $filas = $this->filas_de_imputacion('expense', $gasto->id);

        $this->assertEqualsWithDelta(14000, (float) $filas[0]->amount, self::DELTA, 'Los importes guardados quedan reescalados.');
        $this->assertEqualsWithDelta(6000, (float) $filas[1]->amount, self::DELTA);

        /* Importes nuevos que no suman la base nueva: 422 como siempre. */
        $otros = $this->editar_gasto($gasto, $luz, 24200, 4200, $caja, [$this->imputacion($hel, null, 15000), $this->imputacion($pol, null, 3000)]);

        $otros->assertStatus(422);
        $this->assertSame('La distribución suma $ 18.000,00 y el neto del gasto es $ 20.000,00: tienen que coincidir.', $otros->json('message'));
    }

    /**
     * Modo importe en una compra: 8.000 / 4.100 sobre un total de 12.100; al pasar a neto 20.000 (total 24.200)
     * con los mismos importes reenviados se reescalan a 16.000 / 8.200.
     *
     * @group centros_de_costo
     * @test
     */
    public function test_compra_en_modo_importe_se_reescala_si_cambia_la_base()
    {
        list($hel, $pol) = $this->escenario_base();

        $proveedor = $this->crear_proveedor_cc('zz Proveedor reescala');
        $articulo = $this->articulo_al_21();

        $compra = $this->compra_con_centros($proveedor, $articulo, [$this->imputacion($hel, null, 8000), $this->imputacion($pol, null, 4100)]);

        $this->avanzar_reloj();

        $this->putJson('api/provider-order/'.$compra->id, $this->payload_de_compra($proveedor, $articulo, 20000, [$this->imputacion($hel, null, 8000), $this->imputacion($pol, null, 4100)]))->assertStatus(200);

        $filas = $this->filas_de_imputacion('provider_order', $compra->id);

        $this->assertEqualsWithDelta(16000, (float) $filas[0]->amount, self::DELTA);
        $this->assertEqualsWithDelta(8200, (float) $filas[1]->amount, self::DELTA);
    }

    /**
     * El informe de imputaciones no consulta por documento: la cantidad de SQL con 3 gastos es la misma que con 30.
     *
     * @group centros_de_costo
     * @test
     */
    public function test_informe_con_consultas_acotadas()
    {
        list($hel, $pol, $luz, $caja) = $this->escenario_base();

        $medir = function () {
            $consultas = $this->sql_de(function () {
                $this->getJson('api/cost-center-report?desde=2030-06-01&hasta=2030-06-30')->assertStatus(200);
            });

            return count($consultas);
        };

        for ($i = 0; $i < 3; $i++) {
            $this->gasto_con_centros($luz, 1210, 210, $caja, [$this->imputacion($hel, 60), $this->imputacion($pol, 40)]);
        }

        $con_tres = $medir();

        for ($i = 0; $i < 27; $i++) {
            $this->gasto_con_centros($luz, 1210, 210, $caja, [$this->imputacion($hel, 60), $this->imputacion($pol, 40)]);
        }

        $con_treinta = $medir();

        $this->assertGreaterThan(0, $con_tres);
        $this->assertSame($con_tres, $con_treinta, 'La cantidad de consultas del informe no depende de la cantidad de documentos.');
    }
}
