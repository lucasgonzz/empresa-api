<?php

namespace Tests\Feature\Caja;

use App\Models\AperturaCaja;
use App\Models\Caja;
use App\Models\Expense;
use App\Models\MovimientoEntreCaja;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Misión soporte-t249-m81, ronda 2 (H1, H2 y H3 de las revisiones).
 *
 *  - H1: un empleado no administrador necesita `expense.store/update/delete` y
 *    `movimiento_entre_caja.store/update/delete` en el servidor, y el 403 de permiso llega ANTES de validar cajas.
 *  - H2: CajaController (update, destroy, abrir, cerrar, liquidaciones) y AperturaCajaController@reabrir
 *    verifican dueño y visibilidad; editar y borrar cajas es sólo del dueño y los administradores.
 *  - H3: un gasto o una transferencia YA guardados cuya caja se borró no se bloquean con el 422 de «no existe».
 *
 * @group caja
 */
class Permisos_cajas_ajenas_y_registros_huerfanos_Test extends TesoreriaPorSucursalTestCase
{
    /**
     * Empleado no administrador sin ningún permiso de operación.
     *
     * @return \App\Models\User
     */
    protected function empleado_sin_permisos()
    {
        return $this->crear_empleado('Sinpermiso', null, 0);
    }

    /**
     * Aserción del 403 de permiso: código y texto «No tenés permiso para <acción>. Pedíselo al dueño.».
     *
     * @param \Illuminate\Testing\TestResponse $response
     * @param string $accion Acción en infinitivo (p. ej. «crear gastos»).
     * @return void
     */
    protected function assert_403_sin_permiso($response, $accion)
    {
        $response->assertStatus(403);

        $this->assertSame('No tenés permiso para ' . $accion . '. Pedíselo al dueño.', $response->json('message'));
    }

    /**
     * H1: sin permiso, alta, edición y baja de gastos dan 403 sin escribir, y el permiso va antes que la caja.
     *
     * @test
     * @return void
     */
    public function test_gastos_sin_permiso_dan_403_antes_de_validar_cajas()
    {
        $gasto = $this->gasto_del_dueno([$this->fila_de_pago($this->caja_libre, 10)], 'gasto libre');

        $this->actuar_como($this->empleado_sin_permisos());
        $antes = $this->foto();

        $this->assert_403_sin_permiso($this->post_gasto([$this->fila_de_pago($this->caja_libre, 5)]), 'crear gastos');
        // Caja ajena y sin permiso: manda el permiso, no el 403 de la caja.
        $this->assert_403_sin_permiso($this->post_gasto([$this->fila_de_pago($this->caja_b, 5)]), 'crear gastos');

        $this->assert_403_sin_permiso($this->putJson('api/expense/' . $gasto->id, [
            'expense_concept_id' => $gasto->expense_concept_id,
            'amount'             => 999,
            'importe_iva'        => 0,
            'created_at'         => Carbon::now()->format('Y-m-d H:i:s'),
        ]), 'editar gastos');

        $this->assert_403_sin_permiso($this->deleteJson('api/expense/' . $gasto->id), 'eliminar gastos');

        $this->assertSame($antes, $this->foto(), 'Sin permiso no se escribe nada.');
        $this->assertEquals(10, (float) Expense::find($gasto->id)->amount);
    }

    /**
     * H1: sin permiso, alta, edición y baja de transferencias dan 403 sin escribir.
     *
     * @test
     * @return void
     */
    public function test_transferencias_sin_permiso_dan_403_antes_de_validar_cajas()
    {
        $transferencia = $this->transferencia_del_dueno($this->caja_libre, $this->caja_libre_2, 5);

        $this->actuar_como($this->empleado_sin_permisos());
        $antes = $this->foto();

        $this->assert_403_sin_permiso($this->post_transferencia($this->caja_libre->id, $this->caja_libre_2->id, 1), 'crear movimientos entre cajas');
        $this->assert_403_sin_permiso($this->post_transferencia($this->caja_b->id, $this->caja_libre_2->id, 1), 'crear movimientos entre cajas');
        $this->assert_403_sin_permiso($this->putJson('api/movimiento-entre-caja/' . $transferencia->id, ['amount' => 9]), 'editar movimientos entre cajas');
        $this->assert_403_sin_permiso($this->deleteJson('api/movimiento-entre-caja/' . $transferencia->id), 'eliminar movimientos entre cajas');

        $this->assertSame($antes, $this->foto(), 'Sin permiso no se escribe nada.');
        $this->assertNotNull(MovimientoEntreCaja::find($transferencia->id));
    }

    /**
     * H1: un permiso suelto no alcanza para las otras acciones (sólo `expense.store` crea; no edita ni borra).
     *
     * @test
     * @return void
     */
    public function test_un_permiso_no_habilita_las_otras_acciones()
    {
        $gasto = $this->gasto_del_dueno([$this->fila_de_pago($this->caja_libre, 10)], 'gasto libre');
        $empleado = $this->empleado_sin_permisos();
        $this->dar_permisos($empleado, ['expense.store']);

        $this->actuar_como($empleado);

        $this->post_gasto([$this->fila_de_pago($this->caja_libre, 5)])->assertStatus(201);
        $this->assert_403_sin_permiso($this->deleteJson('api/expense/' . $gasto->id), 'eliminar gastos');
    }

    /**
     * H1: dueño y administrador no necesitan permisos.
     *
     * @test
     * @return void
     */
    public function test_dueno_y_admin_no_necesitan_permisos()
    {
        foreach ([$this->owner, $this->admin_empleada] as $usuario) {
            $this->actuar_como($usuario);
            $this->post_gasto([$this->fila_de_pago($this->caja_libre, 1)])->assertStatus(201);
            $this->post_transferencia($this->caja_libre->id, $this->caja_libre_2->id, 1)->assertStatus(201);
        }
    }

    /**
     * Cuerpo de edición de una caja que además agrega a Brisa a las dos listas.
     *
     * @param \App\Models\Caja $caja
     * @return array
     */
    protected function cuerpo_de_caja_con_brisa($caja)
    {
        return [
            'name'            => $caja->name . ' editada',
            'notas'           => $caja->notas,
            'moneda_id'       => $caja->moneda_id,
            'address_id'      => $caja->address_id,
            'current_acount_payment_methods' => [],
            'users'           => [['id' => $this->brisa->id]],
            'treasury_users'  => [['id' => $this->brisa->id]],
        ];
    }

    /**
     * H2: un empleado no administrador no edita ni borra cajas (ni las ajenas ni las que ve).
     *
     * @test
     * @return void
     */
    public function test_empleado_no_edita_ni_borra_cajas()
    {
        $this->actuar_como($this->brisa);

        foreach ([$this->caja_b, $this->caja_a] as $caja) {
            $response = $this->putJson('api/caja/' . $caja->id, $this->cuerpo_de_caja_con_brisa($caja));
            $response->assertStatus(403);
            $this->assertNotEmpty($response->json('message'));

            $this->deleteJson('api/caja/' . $caja->id)->assertStatus(403);

            $this->assertNotNull(Caja::find($caja->id), 'La caja sigue existiendo.');
            $this->assertSame($caja->name, Caja::find($caja->id)->name, 'El nombre no cambió.');
        }

        // Brisa no se pudo anotar en la lista de Tesorería de Caja B (que es de Beto).
        $this->assertSame([$this->beto->id], $this->caja_b->treasury_users()->pluck('users.id')->map(function ($id) { return (int) $id; })->all());
        $this->assertSame([], $this->caja_b->users()->pluck('users.id')->all());
    }

    /**
     * H2: abrir, cerrar, reabrir y ver liquidaciones de una caja que el empleado no ve dan 403 sin cambios.
     *
     * @test
     * @return void
     */
    public function test_empleado_no_opera_cajas_que_no_ve()
    {
        $apertura_id = $this->caja_b->current_apertura_caja_id;

        $this->actuar_como($this->brisa);

        $this->putJson('api/cerrar-caja/' . $this->caja_b->id)->assertStatus(403);
        $this->putJson('api/abrir-caja/' . $this->caja_b->id)->assertStatus(403);
        $this->getJson('api/caja/' . $this->caja_b->id . '/liquidaciones-pendientes')->assertStatus(403);
        $this->postJson('api/apertura-caja/reabrir/' . $apertura_id)->assertStatus(403);

        $caja = Caja::find($this->caja_b->id);
        $this->assertEquals(1, (int) $caja->abierta, 'Caja B sigue abierta.');
        $this->assertNull(AperturaCaja::find($apertura_id)->cerrada_at);

        // La caja que sí ve sigue andando.
        $this->getJson('api/caja/' . $this->caja_a->id . '/liquidaciones-pendientes')->assertStatus(200);
        $this->assertNotSame(403, $this->putJson('api/cerrar-caja/' . $this->caja_a->id)->getStatusCode());
    }

    /**
     * H2: cajas de otro dueño dan 404 al dueño (no se abren, cierran, reabren, editan ni borran); la propia sigue andando.
     *
     * @test
     * @return void
     */
    public function test_cajas_de_otro_dueno_dan_404_y_la_propia_sigue_andando()
    {
        $apertura_id = $this->caja_otro_dueno->current_apertura_caja_id;

        $this->actuar_como($this->owner);

        $this->putJson('api/cerrar-caja/' . $this->caja_otro_dueno->id)->assertStatus(404);
        $this->putJson('api/abrir-caja/' . $this->caja_otro_dueno->id)->assertStatus(404);
        $this->getJson('api/caja/' . $this->caja_otro_dueno->id . '/liquidaciones-pendientes')->assertStatus(404);
        $this->postJson('api/apertura-caja/reabrir/' . $apertura_id)->assertStatus(404);
        $this->putJson('api/caja/' . $this->caja_otro_dueno->id, ['name' => 'robada'])->assertStatus(404);
        $this->deleteJson('api/caja/' . $this->caja_otro_dueno->id)->assertStatus(404);

        $this->assertSame('Caja otro dueno ' . $this->sufijo, Caja::find($this->caja_otro_dueno->id)->name);
        $this->assertEquals(1, (int) Caja::find($this->caja_otro_dueno->id)->abierta);

        // El dueño edita la propia y el administrador también.
        foreach ([$this->owner, $this->admin_empleada] as $usuario) {
            $this->actuar_como($usuario);
            $this->putJson('api/caja/' . $this->caja_b->id, $this->cuerpo_de_caja_con_brisa($this->caja_b))->assertStatus(200);
        }
    }

    /**
     * H3: un gasto cuya caja se borró sigue consultable, editable y borrable para el dueño y el administrador.
     *
     * @test
     * @return void
     */
    public function test_gasto_con_caja_borrada_no_da_422_a_dueno_ni_admin()
    {
        foreach ([['dueño', $this->owner], ['administrador', $this->admin_empleada]] as $actor) {

            list($quien, $usuario) = $actor;

            // Un gasto huérfano por actor: el destroy del primero lo borraría para el segundo.
            $caja_borrada = $this->crear_caja_abierta('Caja a borrar', null, 100);
            $gasto = $this->gasto_del_dueno([$this->fila_de_pago($caja_borrada, 10)], 'gasto huérfano');
            DB::table('cajas')->where('id', $caja_borrada->id)->delete();
            $this->actuar_como($usuario);

            $this->assertNotSame(422, $this->getJson('api/expense/' . $gasto->id)->getStatusCode(), $quien . ': show.');
            // La edición mueve plata en la caja: sobre una caja borrada la regla de apertura de MovimientoCajaHelper
            // (preexistente) responde su propio 422; lo que NO puede aparecer es el rechazo de «no existe en tu cuenta» del validador.
            $edicion = $this->putJson('api/expense/' . $gasto->id, [
                'expense_concept_id' => $gasto->expense_concept_id,
                'amount'             => 10,
                'importe_iva'        => 0,
                'created_at'         => Carbon::now()->format('Y-m-d H:i:s'),
            ]);
            $this->assertNotContains($edicion->getStatusCode(), [403, 404, 500], $quien . ': update.');
            $this->assertStringNotContainsString('no existe en tu cuenta', (string) $edicion->json('message'), $quien . ': update.');
            $this->assertNotSame(422, $this->deleteJson('api/expense/' . $gasto->id)->getStatusCode(), $quien . ': destroy.');
        }
    }

    /**
     * H3: una transferencia cuya caja se borró se consulta y se borra; la edición responde su 422 propio («no se edita»).
     *
     * @test
     * @return void
     */
    public function test_transferencia_con_caja_borrada_no_da_el_422_de_inexistente()
    {
        $caja_borrada = $this->crear_caja_abierta('Caja a borrar', null, 100);
        $transferencia = $this->transferencia_del_dueno($caja_borrada, $this->caja_libre, 5);
        DB::table('cajas')->where('id', $caja_borrada->id)->delete();

        foreach ([['dueño', $this->owner], ['administrador', $this->admin_empleada]] as $actor) {

            list($quien, $usuario) = $actor;
            $this->actuar_como($usuario);

            $this->getJson('api/movimiento-entre-caja/' . $transferencia->id)->assertStatus(200);

            $edicion = $this->putJson('api/movimiento-entre-caja/' . $transferencia->id, ['amount' => 9]);
            $this->assertStringStartsWith('Un movimiento entre cajas no se edita', (string) $edicion->json('message'), $quien . ': update.');
        }

        $this->actuar_como($this->owner);
        $this->deleteJson('api/movimiento-entre-caja/' . $transferencia->id)->assertStatus(200);
    }

    /**
     * H3: un empleado sólo se bloquea por cajas EXISTENTES que no ve; la caja borrada se ignora.
     *
     * @test
     * @return void
     */
    public function test_empleado_se_bloquea_solo_por_cajas_existentes_que_no_ve()
    {
        $caja_borrada = $this->crear_caja_abierta('Caja a borrar', null, 100);
        $gasto = $this->gasto_del_dueno([$this->fila_de_pago($caja_borrada, 10), $this->fila_de_pago($this->caja_b, 10)], 'mixto');
        DB::table('cajas')->where('id', $caja_borrada->id)->delete();

        $this->actuar_como($this->brisa);

        // Caja B existe y Brisa no la ve: 403 nombrando sólo a Caja B.
        $this->assert_403_no_operable($this->getJson('api/expense/' . $gasto->id), [$this->caja_b], 'gasto con una caja ajena y otra borrada');
    }

    /**
     * H3 (alta): en un alta, la caja inexistente sigue dando el 422 de siempre.
     *
     * @test
     * @return void
     */
    public function test_en_el_alta_la_caja_inexistente_sigue_dando_422()
    {
        $this->actuar_como($this->owner);

        $this->assert_422_inexistente($this->post_gasto([$this->fila_de_pago(self::ID_INEXISTENTE, 5)]), self::ID_INEXISTENTE, 'alta de gasto');
    }
}
