<?php

namespace Tests\Feature\CentrosDeCosto;

use Illuminate\Support\Facades\DB;

/**
 * Centros de costo (d1) - ABM de centros (CA1 y CA2) y permiso `centros_de_costo.index` (decision 10 del plan).
 *
 * Cubre: alta (201), codigo repetido y datos vacios (422 con el mensaje exacto), lista solo de los centros
 * del dueño, edicion ajena (404), baja bloqueada si el centro tiene imputaciones o renglones de asiento,
 * baja de un centro sin uso, desactivacion (no se acepta en imputaciones nuevas, conserva las viejas) y
 * el permiso: la lista la ve cualquiera con la extension; alta, edicion y baja piden el permiso.
 *
 * IMPORTANTE (PHP 7.4): el codigo tiene que correr en PHP 7.4 (ver RESTRICCIONES.md de la mision).
 */
class Abm_de_centros_Test extends CentrosDeCostoTestCase
{
    /**
     * CA1: `POST api/cost-center` {HEL, Helados} da 201 con code HEL e is_active 1; repetir el codigo da 422
     * con el mensaje exacto; vacios dan 422; `GET` lista solo los del dueño; `PUT` de un centro ajeno da 404.
     *
     * @group centros_de_costo
     * @test
     */
    public function test_alta_codigo_repetido_y_ajeno()
    {
        $this->dar_extension_centros();

        $alta = $this->postJson('api/cost-center', ['code' => 'HEL', 'name' => 'Helados']);

        $alta->assertStatus(201);
        $this->assertSame('HEL', $alta->json('model.code'));
        $this->assertSame('Helados', $alta->json('model.name'));
        $this->assertEquals(1, (int) $alta->json('model.is_active'), 'Un centro nace activo.');

        $fila = DB::table('cost_centers')->where('id', $alta->json('model.id'))->first();

        $this->assertNotNull($fila, 'El alta guarda el centro.');
        $this->assertEquals($this->usuario()->id, (int) $fila->user_id, 'El centro es del dueño.');

        /* Codigo repetido: 422 y no escribe. */
        $antes = DB::table('cost_centers')->count();

        $repetido = $this->postJson('api/cost-center', ['code' => 'HEL', 'name' => 'Otros helados']);

        $repetido->assertStatus(422);
        $this->assertSame('Ya existe un centro de costo con el código HEL.', $repetido->json('message'));
        $this->assertEquals($antes, DB::table('cost_centers')->count(), 'El 422 no escribe.');

        /* Datos vacios. */
        foreach ([['code' => '', 'name' => 'Sin codigo'], ['code' => 'XXX', 'name' => ''], []] as $vacio) {

            $respuesta = $this->postJson('api/cost-center', $vacio);

            $respuesta->assertStatus(422);
            $this->assertSame('Completá el código y el nombre del centro de costo.', $respuesta->json('message'));
        }

        $this->assertEquals($antes, DB::table('cost_centers')->count(), 'Los 422 no escriben.');

        /* Un centro de otro dueño: no aparece en la lista y no se puede editar. */
        $otro = $this->otro_duenio();
        $ajeno = $this->crear_centro('AJE', 'Ajeno', 1, $otro->id);

        $codigos = collect($this->getJson('api/cost-center')->assertStatus(200)->json('models'))->pluck('code')->all();

        $this->assertContains('HEL', $codigos, 'La lista trae los centros del dueño.');
        $this->assertNotContains('AJE', $codigos, 'La lista no trae los centros de otro dueño.');

        $this->putJson('api/cost-center/'.$ajeno->id, ['code' => 'AJE', 'name' => 'Robado', 'is_active' => 1])->assertStatus(404);

        $this->assertSame('Ajeno', DB::table('cost_centers')->where('id', $ajeno->id)->value('name'), 'El centro ajeno queda como estaba.');

        /* Edicion propia: 200 con el modelo completo. */
        $edicion = $this->putJson('api/cost-center/'.$alta->json('model.id'), ['code' => 'HEL', 'name' => 'Helados artesanales', 'is_active' => 1]);

        $edicion->assertStatus(200);
        $this->assertSame('Helados artesanales', $edicion->json('model.name'));
    }

    /**
     * CA2: un centro con una imputacion no se borra (422 con el mensaje exacto) y un centro sin uso si (200).
     * Un centro desactivado no se acepta en un gasto nuevo (422) y conserva sus imputaciones viejas.
     *
     * @group centros_de_costo
     * @test
     */
    public function test_baja_con_uso_y_desactivado()
    {
        list($hel, $pol, $luz, $caja) = $this->escenario_base();

        $this->gasto_con_centros($luz, 12100, 2100, $caja, [$this->imputacion($hel, 100)]);

        /* Con imputaciones: no se borra. */
        $con_uso = $this->deleteJson('api/cost-center/'.$hel->id);

        $con_uso->assertStatus(422);
        $this->assertSame('El centro de costo Helados tiene imputaciones o asientos: desactivalo en lugar de borrarlo.', $con_uso->json('message'));
        $this->assertEquals(1, DB::table('cost_centers')->where('id', $hel->id)->count(), 'El centro con uso sigue existiendo.');

        /* Sin uso: se borra. */
        $this->deleteJson('api/cost-center/'.$pol->id)->assertStatus(200);
        $this->assertEquals(0, DB::table('cost_centers')->where('id', $pol->id)->count(), 'El centro sin uso se borro.');

        /* Desactivar HEL: las imputaciones viejas quedan y el centro no se acepta en un gasto nuevo. */
        $this->putJson('api/cost-center/'.$hel->id, ['code' => 'HEL', 'name' => 'Helados', 'is_active' => 0])->assertStatus(200);

        $this->assertEquals(0, (int) DB::table('cost_centers')->where('id', $hel->id)->value('is_active'));
        $this->assertEquals(1, DB::table('cost_center_allocations')->where('cost_center_id', $hel->id)->count(), 'Desactivar no toca las imputaciones viejas.');

        $antes = $this->foto_de_documentos();

        $nuevo = $this->postear_gasto($luz, 12100, 2100, $caja, [$this->imputacion($hel, 100)]);

        $nuevo->assertStatus(422);
        $this->assertSame('El centro de costo Helados está desactivado.', $nuevo->json('message'));
        $this->assertEquals($antes, $this->foto_de_documentos(), 'El 422 no escribe nada.');

        /* La lista sigue mostrando el centro desactivado, marcado como tal. */
        $lista = collect($this->getJson('api/cost-center')->assertStatus(200)->json('models'))->keyBy('code');

        $this->assertEquals(0, (int) $lista['HEL']['is_active']);
    }

    /**
     * CA2 (asientos): un centro usado solo por el renglon de un asiento manual tampoco se borra.
     *
     * @group centros_de_costo
     * @test
     */
    public function test_baja_con_renglon_de_asiento_manual()
    {
        list($hel, $pol, $luz, $caja) = $this->escenario_base();

        $gastos = $this->cuenta_id('5.2.01');
        $caja_general = $this->cuenta_id('1.1.01.01');

        $this->postJson('api/contabilidad/asientos', [
            'date'        => '2030-06-05',
            'description' => 'Manual con centro',
            'lines'       => [
                ['accounting_account_id' => $gastos, 'debit' => 1000, 'credit' => 0, 'cost_center_id' => $hel->id],
                ['accounting_account_id' => $caja_general, 'debit' => 0, 'credit' => 1000],
            ],
        ])->assertStatus(201);

        $this->assertEquals(0, DB::table('cost_center_allocations')->where('cost_center_id', $hel->id)->count(), 'Precondicion: sin imputaciones.');

        $respuesta = $this->deleteJson('api/cost-center/'.$hel->id);

        $respuesta->assertStatus(422);
        $this->assertSame('El centro de costo Helados tiene imputaciones o asientos: desactivalo en lugar de borrarlo.', $respuesta->json('message'));
        $this->assertEquals(1, DB::table('cost_centers')->where('id', $hel->id)->count());
    }

    /**
     * Decision 10: la lista de centros la ve cualquiera con la extension; alta, edicion y baja piden el
     * permiso `centros_de_costo.index` (el dueño siempre lo tiene).
     *
     * @group centros_de_costo
     * @test
     */
    public function test_permiso_para_administrar()
    {
        $this->dar_extension_centros();

        $hel = $this->crear_centro('HEL', 'Helados');

        $sin_permiso = $this->crear_empleado([]);

        $this->actuar_como($sin_permiso);

        $this->getJson('api/cost-center')->assertStatus(200);

        $this->postJson('api/cost-center', ['code' => 'NUE', 'name' => 'Nuevo'])->assertStatus(403);
        $this->putJson('api/cost-center/'.$hel->id, ['code' => 'HEL', 'name' => 'Cambiado', 'is_active' => 1])->assertStatus(403);
        $this->deleteJson('api/cost-center/'.$hel->id)->assertStatus(403);
        $this->getJson('api/cost-center-report?desde=2030-06-01&hasta=2030-06-30')->assertStatus(403);

        $this->assertSame('Helados', DB::table('cost_centers')->where('id', $hel->id)->value('name'), 'El 403 no escribe.');

        $this->volver_al_duenio();

        $administrador = $this->crear_empleado(['centros_de_costo.index']);

        $this->actuar_como($administrador);

        $this->postJson('api/cost-center', ['code' => 'NUE', 'name' => 'Nuevo'])->assertStatus(201);
        $this->getJson('api/cost-center-report?desde=2030-06-01&hasta=2030-06-30')->assertStatus(200);
    }
}
