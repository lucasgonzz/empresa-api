<?php

namespace Tests\Feature\Remitos;

use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Servicios en remitos (mision soporte-t251-m88, ticket 251) - edicion de la venta, notas de credito y
 * permisos (CA7 y CA8 del plan).
 *
 * Todo con la opcion `delivery_notes_include_services` PRENDIDA salvo donde se diga. Las ediciones van por
 * `PUT api/sale/{id}` y las notas de credito por `POST api/devoluciones`, los endpoints reales.
 *
 * IMPORTANTE (PHP 7.4): el codigo tiene que correr en PHP 7.4 (ver RESTRICCIONES.md de la mision).
 */
class Servicios_en_remitos_edicion_nc_y_permisos_Test extends RemitosTestCase
{
    use ServiciosEnRemitosEscenarios;

    /**
     * Escenario F con la opcion prendida.
     *
     * @return array  ['d1', 'a', 'b', 'c', 'cliente', 'venta', 'servicio']
     */
    protected function escenario_f_prendido()
    {
        $e = $this->escenario_servicios();

        $this->prender_remitir_servicios(1);

        $e['venta'] = $this->venta_f($e);
        $e['servicio'] = $this->servicios_creados['Colocación zz'];

        return $e;
    }

    /**
     * Edita la venta F dejando los mismos articulos y los servicios que se indiquen.
     *
     * @param array $e
     * @param \App\Models\Sale $venta
     * @param array $servicios  [[nombre, cantidad, precio], ...]
     * @return \Illuminate\Testing\TestResponse
     */
    protected function editar_servicios_de($e, $venta, $servicios)
    {
        return $this->actualizar_venta_con_servicios(
            $venta,
            [[$e['a'], 10, 100], [$e['b'], 5, 200], [$e['c'], 3, 50]],
            $servicios
        );
    }

    /**
     * Cambia el usuario de la sesion y olvida el usuario que `UserHelper::user()` y `MostradorHelper::puede_ver()`
     * (la puerta `solo_administrador`) dejan en la sesion de prueba: sin esto, el empleado hereda el permiso del
     * dueño del request anterior y la puerta lo deja pasar.
     *
     * @param \App\Models\User $user
     * @return void
     */
    protected function actuar_como_limpiando_sesion($user)
    {
        session()->forget(['auth_user', 'owner']);

        $this->remitos_actuar_como($user);
    }

    /**
     * CA7: sin remitos, subir el servicio de 500 a 600 deja pendiente 600; agregar "Flete zz" (2 u) lo muestra
     * con pendiente 2 y un solo renglon por servicio (nada duplicado); quitar el flete lo hace desaparecer.
     * Con 200 remitidos, subir de 500 a 600 es valido y deja pendiente 400.
     *
     * @group remitos
     * @test
     */
    public function test_edicion_cambia_agrega_y_quita_servicios_sin_duplicar()
    {
        $e = $this->escenario_f_prendido();

        /* Sin remitos: 500 -> 600. */
        $this->editar_servicios_de($e, $e['venta'], [['Colocación zz', 600, 10]])->assertStatus(200);

        $this->assertEquals(600.0, $this->servicio_pendiente($e['venta'], $e['servicio']), '500 -> 600 sin remitos: pendiente 600.');
        $this->assertCount(1, $this->servicios_pendientes_de($e['venta']), 'Un solo servicio.');

        /* Se agrega el flete. */
        $this->editar_servicios_de($e, $e['venta'], [['Colocación zz', 600, 10], ['Flete zz', 2, 30]])->assertStatus(200);

        $flete = $this->servicios_creados['Flete zz'];
        $servicios = $this->servicios_pendientes_de($e['venta']);

        $this->assertCount(2, $servicios, 'Dos servicios, sin duplicar ninguno.');
        $this->assertEquals(2.0, (float) $servicios[$flete->id]['pending'], 'El flete aparece con pendiente 2.');
        $this->assertEquals(600.0, (float) $servicios[$e['servicio']->id]['pending'], 'El otro no se duplica.');
        $this->assertEquals(2, DB::table('sale_service')->where('sale_id', $e['venta']->id)->count(), 'Dos filas en la venta.');
        $this->assertEquals(620.0, (float) $this->fila_de_pendientes($e['venta'])['pending_amount'], '18 de articulos + 600 + 2 de servicios.');

        /* Se quita el flete (sin remitos). */
        $this->editar_servicios_de($e, $e['venta'], [['Colocación zz', 600, 10]])->assertStatus(200);

        $servicios = $this->servicios_pendientes_de($e['venta']);

        $this->assertCount(1, $servicios, 'El flete desaparecio.');
        $this->assertArrayNotHasKey($flete->id, $servicios);

        /* Otra venta con 200 remitidos: 500 -> 600 es valido y el pendiente es 400. */
        $con_remitos = $this->venta_f($e);

        $this->remito_de_servicios_ok($con_remitos, [[$e['servicio'], 200]]);

        $this->editar_servicios_de($e, $con_remitos, [['Colocación zz', 600, 10]])->assertStatus(200);

        $this->assertEquals(400.0, $this->servicio_pendiente($con_remitos, $e['servicio']), '600 pedidos - 200 remitidos = 400.');
        $this->assertEquals(200.0, (float) $this->servicios_pendientes_de($con_remitos)[$e['servicio']->id]['delivered'], 'Lo remitido se conserva.');
    }

    /**
     * CA7: con 200 remitidos del servicio, bajarlo a 150 es 422 ("ya se remitieron 200: no podés dejarlo en
     * 150") y quitarlo es 422 ("...no podés quitarlo de la venta"); dejarlo justo en 200 se puede. La guarda no
     * depende de la opcion: apagada tambien rechaza. La venta no cambia.
     *
     * @group remitos
     * @test
     */
    public function test_no_se_baja_ni_quita_un_servicio_remitido()
    {
        $e = $this->escenario_f_prendido();

        $this->remito_de_servicios_ok($e['venta'], [[$e['servicio'], 200]]);

        $total_antes = round((float) DB::table('sales')->where('id', $e['venta']->id)->value('total'), 2);

        $bajar = $this->editar_servicios_de($e, $e['venta'], [['Colocación zz', 150, 10]]);

        $bajar->assertStatus(422);
        $this->assertSame('Del servicio Colocación zz ya se remitieron 200: no podés dejarlo en 150', $bajar->json('message'));

        $quitar = $this->editar_servicios_de($e, $e['venta'], []);

        $quitar->assertStatus(422);
        $this->assertSame('Del servicio Colocación zz ya se remitieron 200: no podés quitarlo de la venta', $quitar->json('message'));

        $this->assertEquals(500, (int) DB::table('sale_service')->where('sale_id', $e['venta']->id)->value('amount'), 'El pedido del servicio sigue en 500.');
        $this->assertEquals($total_antes, round((float) DB::table('sales')->where('id', $e['venta']->id)->value('total'), 2), 'El total de la venta no cambia.');

        /* La guarda no depende de la opcion del dueño. */
        $this->prender_remitir_servicios(0);

        $apagada = $this->editar_servicios_de($e, $e['venta'], [['Colocación zz', 150, 10]]);

        $apagada->assertStatus(422);
        $this->assertSame('Del servicio Colocación zz ya se remitieron 200: no podés dejarlo en 150', $apagada->json('message'));

        /* Justo lo remitido: se puede. */
        $this->editar_servicios_de($e, $e['venta'], [['Colocación zz', 200, 10]])->assertStatus(200);

        $this->assertEquals(200, (int) DB::table('sale_service')->where('sale_id', $e['venta']->id)->value('amount'), 'Quedo en 200.');
    }

    /**
     * CA7: una nota de credito de 100 del servicio (sin remitos) baja el pendiente a 400 y lo deja como
     * acreditado 100; una de 500 saca la venta de pendientes de remitir (cuando no tiene articulos por
     * remitir); con 200 remitidos y una NC de 100 el pendiente es 200.
     *
     * @group remitos
     * @test
     */
    public function test_nc_de_servicio_baja_el_pendiente()
    {
        $e = $this->escenario_f_prendido();

        /* NC de 100 sin remitos. */
        $this->devolver_servicio_de_venta($e['venta'], $e['servicio'], 500, 100, 10)->assertStatus(201);

        $this->assertEquals(1, DB::table('current_acount_service')->where('service_id', $e['servicio']->id)->count(), 'Precondicion: la NC quedo asentada.');

        $servicios = $this->servicios_pendientes_de($e['venta']);

        $this->assertArrayHasKey($e['servicio']->id, $servicios, '`services` trae el servicio de la venta.');
        $this->assertEquals(400.0, (float) $servicios[$e['servicio']->id]['pending'], '500 - 100 acreditados = 400.');
        $this->assertEquals(100.0, (float) $servicios[$e['servicio']->id]['credited'], 'Acreditado 100.');
        $this->assertEquals(418.0, (float) $this->fila_de_pendientes($e['venta'])['pending_amount']);

        /* Venta con articulos ya remitidos y NC de todo el servicio: sale de pendientes. */
        $segunda = $this->venta_por_remitos_con_servicios([[$e['a'], 10, 100]], [['Colocación zz', 500, 10]], $e['cliente']);

        $this->remito_ok($segunda, [[$e['a'], 10]]);

        $this->assertNotNull($this->fila_de_pendientes($segunda), 'Precondicion: queda el servicio por remitir.');
        $this->assertEquals(500.0, (float) $this->fila_de_pendientes($segunda)['pending_amount']);

        $this->devolver_servicio_de_venta($segunda, $e['servicio'], 500, 500, 10)->assertStatus(201);

        $this->assertNull($this->fila_de_pendientes($segunda), 'Con el servicio acreditado entero la venta no queda pendiente.');
        $this->assertEquals(0.0, $this->servicio_pendiente($segunda, $e['servicio']));

        /* 200 remitidos y NC de 100: 500 - 100 - 200 = 200. */
        $tercera = $this->venta_por_remitos_con_servicios([[$e['a'], 5, 100]], [['Colocación zz', 500, 10]], $e['cliente']);

        $this->remito_de_servicios_ok($tercera, [[$e['servicio'], 200]]);
        $this->devolver_servicio_de_venta($tercera, $e['servicio'], 500, 100, 10)->assertStatus(201);

        $this->assertEquals(200.0, $this->servicio_pendiente($tercera, $e['servicio']), '500 - 100 acreditados - 200 remitidos.');
    }

    /**
     * CA7: si la NC tambien actualiza las unidades devueltas de la venta (`update_unidades_devueltas`), que
     * escribe el acreditado en `sale_service.returned_amount` ademas del asiento de la NC, el acreditado NO se
     * cuenta dos veces: 500 - 100 = 400, no 300.
     *
     * @group remitos
     * @test
     */
    public function test_nc_con_unidades_devueltas_no_se_cuenta_dos_veces()
    {
        $e = $this->escenario_f_prendido();

        $this->devolver_servicio_de_venta($e['venta'], $e['servicio'], 500, 100, 10, ['update_unidades_devueltas' => true])->assertStatus(201);

        $this->assertEquals(100, (int) DB::table('sale_service')->where('sale_id', $e['venta']->id)->value('returned_amount'), 'Precondicion: la venta guarda 100 devueltas.');

        $servicios = $this->servicios_pendientes_de($e['venta']);

        $this->assertArrayHasKey($e['servicio']->id, $servicios, '`services` trae el servicio de la venta.');
        $this->assertEquals(100.0, (float) $servicios[$e['servicio']->id]['credited'], 'Las dos fuentes son la misma NC: acreditado 100.');
        $this->assertEquals(400.0, (float) $servicios[$e['servicio']->id]['pending'], 'Pendiente 400, no 300.');
    }

    /**
     * CA8: un empleado sin permisos especiales ve `services` en `sale/{id}` y emite un remito de servicio (201),
     * igual que puede con los articulos. Sin la extension de remitos los endpoints siguen respondiendo 403
     * (control).
     *
     * @group remitos
     * @test
     */
    public function test_empleado_remite_servicios_como_articulos()
    {
        $e = $this->escenario_f_prendido();

        $empleado = $this->remitos_empleado([]);

        $this->remitos_actuar_como($empleado);

        $respuesta = $this->getJson('api/delivery-notes/sale/'.$e['venta']->id);

        $respuesta->assertStatus(200);
        $this->assertCount(1, (array) $respuesta->json('services'), 'El empleado ve los servicios de la venta.');

        $remito = $this->emitir_remito_de_servicios($e['venta'], [[$e['servicio'], 200]]);

        $remito->assertStatus(201);
        $this->assertEquals($e['servicio']->id, (int) $remito->json('model.items.0.service_id'));

        $this->assertEquals(300.0, $this->servicio_pendiente($e['venta'], $e['servicio']), 'El empleado tambien ve el pendiente.');

        /* Control: sin la extension, 403 como siempre. */
        $this->remitos_volver_al_duenio();
        $this->quitar_extencion_remitos();
        $this->remitos_actuar_como($empleado);

        $this->getJson('api/delivery-notes/sale/'.$e['venta']->id)->assertStatus(403);
        $this->emitir_remito_de_servicios($e['venta'], [[$e['servicio'], 1]])->assertStatus(403);
    }

    /**
     * CA8: la opcion sólo la cambia el dueño. `PUT api/user/{dueño}` con la clave en 1 la prende y en 0 la apaga;
     * el mismo PUT hecho por un empleado sobre su propio usuario no toca la del dueño ni la suya; un PUT sin la
     * clave no la cambia (la SPA vieja nunca la manda). Un usuario nuevo nace apagado y `GET api/user` la expone
     * como false.
     *
     * @group remitos
     * @test
     */
    public function test_opcion_solo_la_cambia_el_duenio()
    {
        $duenio = $this->usuario();

        /* Nace apagada y se expone como false. */
        $this->assertEquals(0, $this->servicios_opcion_guardada($duenio->id), 'Precondicion: apagada por defecto.');

        $usuario = $this->getJson('api/user')->json('user');

        $this->assertArrayHasKey('delivery_notes_include_services', $usuario, 'GET api/user expone la opcion.');
        $this->assertFalse($usuario['delivery_notes_include_services'], 'Expuesta como false (boolean).');

        /* El dueño la prende y la apaga. */
        $this->putJson('api/user/'.$duenio->id, array_merge(User::find($duenio->id)->toArray(), ['delivery_notes_include_services' => 1]))->assertStatus(200);

        $this->assertEquals(1, $this->servicios_opcion_guardada($duenio->id), 'El dueño la prende.');

        /* Un PUT sin la clave no la cambia. */
        $sin_clave = User::find($duenio->id)->toArray();

        unset($sin_clave['delivery_notes_include_services']);

        $this->putJson('api/user/'.$duenio->id, $sin_clave)->assertStatus(200);

        $this->assertEquals(1, $this->servicios_opcion_guardada($duenio->id), 'Sin la clave queda como estaba.');

        /* Un empleado comun no pasa de la puerta: `PUT api/user/{id}` es sólo de dueño o administrador (403). */
        $comun = $this->remitos_empleado([]);

        $this->actuar_como_limpiando_sesion($comun);

        $this->putJson('api/user/'.$comun->id, array_merge(User::find($comun->id)->toArray(), ['delivery_notes_include_services' => 0]))->assertStatus(403);

        $this->assertEquals(1, $this->servicios_opcion_guardada($duenio->id), 'El empleado comun no apaga la del dueño.');

        /* Administrador que no es dueño (empleado con admin_access): llega al guardado, pero la opcion no es suya. */
        $administrador = $this->remitos_empleado([]);

        DB::table('users')->where('id', $administrador->id)->update(['admin_access' => 1]);

        $this->actuar_como_limpiando_sesion($administrador->fresh());

        $this->putJson('api/user/'.$administrador->id, array_merge(User::find($administrador->id)->toArray(), ['delivery_notes_include_services' => 0]))->assertStatus(200);

        $this->assertEquals(1, $this->servicios_opcion_guardada($duenio->id), 'El administrador no apaga la opcion del dueño.');
        $this->assertEquals(0, $this->servicios_opcion_guardada($administrador->id), 'La fila del administrador no se toca.');

        /* Con la del dueño apagada, el administrador manda 1: no la prende ni en la del dueño ni en la suya. */
        $this->actuar_como_limpiando_sesion(User::find($duenio->id));
        $this->prender_remitir_servicios(0);
        $this->actuar_como_limpiando_sesion($administrador->fresh());

        $this->putJson('api/user/'.$administrador->id, array_merge(User::find($administrador->id)->toArray(), ['delivery_notes_include_services' => 1]))->assertStatus(200);

        $this->assertEquals(0, $this->servicios_opcion_guardada($duenio->id), 'Un administrador no prende la opcion del dueño.');
        $this->assertEquals(0, $this->servicios_opcion_guardada($administrador->id), 'La fila del administrador no se toca.');

        /* El dueño la apaga por el endpoint. */
        $this->prender_remitir_servicios(1);
        $this->actuar_como_limpiando_sesion(User::find($duenio->id));

        $this->putJson('api/user/'.$duenio->id, array_merge(User::find($duenio->id)->toArray(), ['delivery_notes_include_services' => 0]))->assertStatus(200);

        $this->assertEquals(0, $this->servicios_opcion_guardada($duenio->id), 'El dueño la apaga.');
    }
}
