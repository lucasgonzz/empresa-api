<?php

namespace Tests\Feature\Importaciones;

use Illuminate\Support\Facades\DB;

/**
 * Importaciones (d3), CA11 - tenencia (un dueño no ve ni toca el despacho, el proveedor ni el articulo de otro: 404
 * unico) y permisos de empleado `importaciones.index` (ver) e `importaciones.editar` (crear, editar, liquidar,
 * deshacer y borrar).
 *
 * Rojo esperado ANTES de construir: las rutas `api/import-dispatches` no existen (404 en vez de la respuesta esperada).
 *
 * IMPORTANTE (PHP 7.4): el codigo tiene que correr en PHP 7.4 (ver RESTRICCIONES.md de la mision).
 */
class Tenencia_y_permisos_Test extends ImportacionesTestCase
{
    /**
     * CA11: sobre el despacho de OTRO dueño, GET, PUT, preview, settle, undo-settlement y DELETE dan 404 y no cambian
     * nada; el listado no lo muestra.
     *
     * @group importaciones
     * @test
     */
    public function test_el_despacho_de_otro_duenio_da_404_en_todo()
    {
        $this->assert_esquema();
        $this->escenario_importacion();

        $propio = $this->crear_despacho(['costs' => [$this->gasto('freight', 1000000)]]);

        $ajeno = $this->otro_duenio_con_despacho();

        $id = $ajeno['dispatch_id'];

        $foto_propia = $this->foto_de_importaciones();
        $foto_ajena = $this->foto_de_importaciones($ajeno['user']->id);

        $this->getJson('api/import-dispatches/'.$id)->assertStatus(404);
        $this->putJson('api/import-dispatches/'.$id, $this->cuerpo_de_despacho(['number' => 'PISADO']))->assertStatus(404);
        $this->postJson('api/import-dispatches/'.$id.'/preview', [])->assertStatus(404);
        $this->postJson('api/import-dispatches/'.$id.'/settle', ['settled_at' => '2030-05-20'])->assertStatus(404);
        $this->postJson('api/import-dispatches/'.$id.'/undo-settlement', [])->assertStatus(404);
        $this->deleteJson('api/import-dispatches/'.$id)->assertStatus(404);

        $this->assertEquals($foto_propia, $this->foto_de_importaciones(), 'Los 404 no tocan lo propio.');
        $this->assertEquals($foto_ajena, $this->foto_de_importaciones($ajeno['user']->id), 'Ni lo ajeno.');
        $this->assertSame('AJENO-0001', $this->despacho($id)->number, 'El despacho ajeno sigue como estaba.');
        $this->assertSame('in_transit', $this->despacho($id)->status);

        $listado = $this->getJson('api/import-dispatches');

        $listado->assertStatus(200);

        $ids = [];

        foreach ($listado->json('models') as $fila) {
            $ids[] = (int) $fila['id'];
        }

        $this->assertContains((int) $propio['id'], $ids, 'El listado trae el despacho propio.');
        $this->assertNotContains($id, $ids, 'Y no el del otro dueño.');
    }

    /**
     * CA11: un alta con el proveedor de otro dueño, o con un articulo de otro dueño, devuelve 404 y no crea nada
     * (ni despacho ni compra ni cuenta corriente).
     *
     * @group importaciones
     * @test
     */
    public function test_alta_con_proveedor_o_articulo_ajeno_404_sin_crear_nada()
    {
        $this->assert_esquema();
        $this->escenario_importacion();

        $ajeno = $this->otro_duenio_con_despacho();

        $foto = $this->foto_de_importaciones();
        $saldo = $this->saldo_en_dolares_del_exterior();

        $con_proveedor_ajeno = $this->postJson('api/import-dispatches', $this->cuerpo_de_despacho(['provider_id' => $ajeno['provider']->id]));

        $con_proveedor_ajeno->assertStatus(404);

        $con_articulo_ajeno = $this->postJson('api/import-dispatches', $this->cuerpo_de_despacho([
            'items' => [
                $this->renglon_de_despacho($this->articulo_a, 100, 80),
                $this->renglon_de_despacho($ajeno['article'], 10, 5),
            ],
        ]));

        $con_articulo_ajeno->assertStatus(404);

        $this->assertEquals($foto, $this->foto_de_importaciones(), 'Los 404 no crean despacho ni compra.');
        $this->assertEqualsWithDelta($saldo, $this->saldo_en_dolares_del_exterior(), self::DELTA, 'Ni deuda.');
    }

    /**
     * CA11: un empleado sin `importaciones.index` recibe 403; con solo `index` lee (listado y detalle) pero el alta y la
     * liquidacion son 403 y no escriben nada; con `index` y `editar` crea y liquida para el dueño.
     *
     * @group importaciones
     * @test
     */
    public function test_permisos_de_empleado()
    {
        $this->assert_esquema();
        $this->escenario_importacion();

        $despacho = $this->crear_despacho(['costs' => $this->gastos_completos()]);

        $foto = $this->foto_de_importaciones();

        /* Sin ningun permiso. */
        $this->actuar_como($this->crear_empleado([]));

        $this->getJson('api/import-dispatches')->assertStatus(403);
        $this->getJson('api/import-dispatches/'.$despacho['id'])->assertStatus(403);

        /* Solo lectura. */
        $this->volver_al_duenio();
        $this->actuar_como($this->crear_empleado(['importaciones.index']));

        $this->getJson('api/import-dispatches')->assertStatus(200);
        $this->getJson('api/import-dispatches/'.$despacho['id'])->assertStatus(200);

        $this->postJson('api/import-dispatches', $this->cuerpo_de_despacho(['number' => 'INTRUSO']))->assertStatus(403);
        $this->postJson('api/import-dispatches/'.$despacho['id'].'/settle', ['settled_at' => '2030-05-20'])->assertStatus(403);
        $this->postJson('api/import-dispatches/'.$despacho['id'].'/undo-settlement', [])->assertStatus(403);
        $this->putJson('api/import-dispatches/'.$despacho['id'], $this->cuerpo_de_despacho(['number' => 'PISADO']))->assertStatus(403);
        $this->deleteJson('api/import-dispatches/'.$despacho['id'])->assertStatus(403);

        $this->volver_al_duenio();

        $this->assertEquals($foto, $this->foto_de_importaciones(), 'Los 403 no escribieron nada.');
        $this->assertSame(self::NUMERO, $this->despacho($despacho['id'])->number);
        $this->assertSame('in_transit', $this->despacho($despacho['id'])->status);

        /* Con editar. */
        $this->actuar_como($this->crear_empleado(['importaciones.index', 'importaciones.editar']));

        $alta = $this->postJson('api/import-dispatches', $this->cuerpo_de_despacho(['number' => 'DEL-EMPLEADO', 'costs' => $this->gastos_completos()]));

        $alta->assertStatus(201);
        $this->liquidar($alta->json('model.id'))->assertStatus(200);

        $this->volver_al_duenio();

        $this->assertSame(2, DB::table('import_dispatches')->where('user_id', $this->usuario()->id)->count(), 'El empleado con `editar` carga despachos para el dueño.');
        $this->assertSame(1, DB::table('import_dispatch_settlements')->where('user_id', $this->usuario()->id)->count(), 'Y liquida.');
    }
}
