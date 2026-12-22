<?php

namespace Tests\Feature\Caja;

use App\Models\Expense;
use App\Models\MovimientoEntreCaja;

/**
 * Misión soporte-t249-m84 — con la opción encendida, el empleado que no ve la Caja Principal transfiere a ella,
 * ve su propio comprobante sin saldo y no ve los de otros.
 *
 * Cubre CA4, CA5, CA6, CA11, CA12 y CA13.
 *
 * @group caja
 */
class Caja_receptora_transferencia_y_lectura_Test extends CajaReceptoraTestCase
{
    /**
     * CA4: Brisa manda A→Principal 300 una sola vez: Caja A 1000→700, Principal 50000→50300, una fila de
     * transferencia propia, exactamente 2 movimientos de caja (concepto 5) y ningún gasto. La respuesta no filtra saldos.
     *
     * @test
     * @return void
     */
    public function test_empleada_transfiere_a_la_receptora_una_sola_vez()
    {
        $this->encender_receptora();

        $this->actuar_como($this->brisa);

        $gastos_antes = Expense::count();
        $transferencias_antes = MovimientoEntreCaja::count();

        $response = $this->post_transferencia($this->caja_a->id, $this->caja_principal->id, self::MONTO_A_PRINCIPAL);

        $response->assertStatus(201);

        $this->assertEquals(700, $this->saldo_de($this->caja_a), 'Caja A baja 300.');
        $this->assertEquals(50300, $this->saldo_de($this->caja_principal), 'Principal sube 300.');

        $this->assertSame($transferencias_antes + 1, MovimientoEntreCaja::count(), 'Una sola transferencia.');

        $transferencia = MovimientoEntreCaja::findOrFail($response->json('model.id'));

        $this->assertEquals($this->brisa->id, $transferencia->employee_id);
        $this->assertEquals($this->owner->id, $transferencia->user_id);
        $this->assertEquals($this->caja_a->id, $transferencia->from_caja_id);
        $this->assertEquals($this->caja_principal->id, $transferencia->to_caja_id);
        $this->assertEquals(300, (float) $transferencia->amount);

        $movimientos = $this->movimientos_de_la_transferencia($transferencia->id);

        $this->assertCount(2, $movimientos, 'Exactamente un egreso y un ingreso.');

        foreach ($movimientos as $movimiento) {
            $this->assertEquals(self::CONCEPTO_TRANSFERENCIA, $movimiento->concepto_movimiento_caja_id);
        }

        $egreso = $movimientos->firstWhere('caja_id', $this->caja_a->id);
        $ingreso = $movimientos->firstWhere('caja_id', $this->caja_principal->id);

        $this->assertNotNull($egreso, 'Hay un movimiento en la Caja A.');
        $this->assertNotNull($ingreso, 'Hay un movimiento en la Principal.');
        $this->assertEquals(300, (float) $egreso->egreso);
        $this->assertEquals(300, (float) $ingreso->ingreso);

        $this->assertSame($gastos_antes, Expense::count(), 'No se crea ningún gasto.');

        // La respuesta no deja pasar saldos ni las cajas completas.
        $modelo = (array) $response->json('model');

        foreach (['saldo', 'to_caja', 'from_caja'] as $clave) {
            $this->assertArrayNotHasKey($clave, $modelo, 'La respuesta no incluye `' . $clave . '`.');
        }
    }

    /**
     * CA5: Brisa ve su comprobante (listado, search, global-search y GET por id) sin saldos del destino,
     * y el detalle de la Principal sale con los saldos en null.
     *
     * @test
     * @return void
     */
    public function test_ve_su_comprobante_sin_saldo_destino()
    {
        $this->encender_receptora();

        $transferencia = $this->transferencia_de_brisa_a_principal();
        $id = (int) $transferencia->id;

        $this->assertContains($id, $this->ids_de_transferencias_visibles(), 'Aparece en el listado del día.');
        $this->assertContains($id, $this->ids_de_transferencias_en_search(), 'Aparece en search.');
        $this->assertContains($id, $this->ids_de_transferencias_en_global_search(self::MONTO_A_PRINCIPAL), 'Aparece en global-search.');

        $detalle = $this->getJson('api/movimiento-entre-caja/' . $id)->assertStatus(200);
        $modelo = (array) $detalle->json('model');

        foreach (['num', 'amount', 'from_caja_id', 'to_caja_id', 'created_at'] as $clave) {
            $this->assertArrayHasKey($clave, $modelo, 'El comprobante trae `' . $clave . '`.');
        }

        $this->assertArrayNotHasKey('saldo', $modelo, 'El comprobante no trae saldo.');

        $caja = $this->getJson('api/caja/' . $this->caja_principal->id)->assertStatus(200);

        foreach (['saldo', 'saldo_contable', 'saldo_disponible', 'saldo_a_liquidar'] as $clave) {
            $this->assertNull($caja->json('model.' . $clave), 'El detalle de la Principal viene con `' . $clave . '` en null.');
        }
    }

    /**
     * CA6: Brisa no ve las transferencias de otros empleados ni de otras sucursales, ni las del dueño; ellos tampoco la suya.
     *
     * @test
     * @return void
     */
    public function test_no_ve_envios_de_otros_empleados_ni_sucursales()
    {
        $this->encender_receptora();

        // Brisa (sucursal A) manda A→Principal 300; Beto (sucursal B) manda B→Principal 200; el dueño manda A→Principal 100.
        $de_brisa = $this->transferencia_de_brisa_a_principal();

        $this->actuar_como($this->beto);
        $respuesta_beto = $this->post_transferencia($this->caja_b->id, $this->caja_principal->id, 200);
        $respuesta_beto->assertStatus(201);
        $de_beto = MovimientoEntreCaja::findOrFail($respuesta_beto->json('model.id'));

        $del_dueno = $this->transferencia_del_dueno($this->caja_a, $this->caja_principal, 100);

        // Brisa: sólo la suya.
        $this->actuar_como($this->brisa);

        foreach (['listado' => $this->ids_de_transferencias_visibles(), 'search' => $this->ids_de_transferencias_en_search(), 'global-search' => $this->ids_de_transferencias_en_global_search(200)] as $donde => $ids) {
            $this->assertNotContains((int) $de_beto->id, $ids, 'Brisa no ve la de Beto en ' . $donde . '.');
            $this->assertNotContains((int) $del_dueno->id, $ids, 'Brisa no ve la del dueño en ' . $donde . '.');
        }

        $this->assertContains((int) $de_brisa->id, $this->ids_de_transferencias_visibles(), 'Brisa sí ve la suya.');
        $this->getJson('api/movimiento-entre-caja/' . $de_beto->id)->assertStatus(403);
        $this->getJson('api/movimiento-entre-caja/' . $del_dueno->id)->assertStatus(403);

        // Beto: no ve la de Brisa.
        $this->actuar_como($this->beto);

        $this->assertNotContains((int) $de_brisa->id, $this->ids_de_transferencias_visibles(), 'Beto no ve la de Brisa en el listado.');
        $this->assertContains((int) $de_beto->id, $this->ids_de_transferencias_visibles(), 'Beto sí ve la suya.');
        $this->getJson('api/movimiento-entre-caja/' . $de_brisa->id)->assertStatus(403);

        // Carla (sucursal A, no ve Caja A): tampoco ve la de Brisa.
        $this->actuar_como($this->carla);

        $this->assertNotContains((int) $de_brisa->id, $this->ids_de_transferencias_visibles(), 'Carla no ve la de Brisa en el listado.');
        $this->assertNotContains((int) $de_brisa->id, $this->ids_de_transferencias_en_search(), 'Carla no ve la de Brisa en search.');
        $this->getJson('api/movimiento-entre-caja/' . $de_brisa->id)->assertStatus(403);
    }

    /**
     * CA11: el dueño y el administrador transfieren hacia y desde la Principal como siempre y ven todo el listado;
     * al dueño no se le aplica la validación nueva de moneda.
     *
     * @test
     * @return void
     */
    public function test_dueno_y_admin_sin_cambios()
    {
        $this->encender_receptora();

        $creadas = [];

        foreach ([$this->owner, $this->admin_empleada] as $usuario) {

            $this->actuar_como($usuario);

            $a_principal_antes = $this->saldo_de($this->caja_principal);
            $a_antes = $this->saldo_de($this->caja_a);

            $ida = $this->post_transferencia($this->caja_a->id, $this->caja_principal->id, 100);
            $ida->assertStatus(201);
            $creadas[] = (int) $ida->json('model.id');

            $this->assertEquals($a_principal_antes + 100, $this->saldo_de($this->caja_principal), 'Principal sube 100.');
            $this->assertEquals($a_antes - 100, $this->saldo_de($this->caja_a), 'Caja A baja 100.');

            $vuelta = $this->post_transferencia($this->caja_principal->id, $this->caja_a->id, 100);
            $vuelta->assertStatus(201);
            $creadas[] = (int) $vuelta->json('model.id');

            $this->assertEquals($a_principal_antes, $this->saldo_de($this->caja_principal), 'Principal vuelve al valor de partida.');
            $this->assertEquals($a_antes, $this->saldo_de($this->caja_a), 'Caja A vuelve al valor de partida.');

            $ids = $this->ids_de_transferencias_visibles();

            foreach ($creadas as $id) {
                $this->assertContains($id, $ids, 'El dueño y el administrador ven todas las transferencias.');
            }
        }

        // Al dueño no se le aplica la validación nueva de moneda: sigue como hoy.
        $this->actuar_como($this->owner);
        \Illuminate\Support\Facades\DB::table('cajas')->where('id', $this->caja_principal->id)->update(['moneda_id' => 2]);

        $this->post_transferencia($this->caja_a->id, $this->caja_principal->id, 50)->assertStatus(201);
    }

    /**
     * CA12: una caja con la opción encendida que Brisa YA ve en Tesorería no pierde nada: la usa de origen, ve su saldo
     * y sigue transfiriendo hacia ella por el camino general.
     *
     * @test
     * @return void
     */
    public function test_si_ya_la_ve_conserva_saldo_y_origen()
    {
        $this->poner_flag_receptora($this->banco_visible, true);

        // El dueño le pasa 500 desde Caja A al Banco visible.
        $this->transferencia_del_dueno($this->caja_a, $this->banco_visible, 500);

        $this->actuar_como($this->brisa);

        // Brisa lo usa de ORIGEN: Banco visible → Caja A2, 100.
        $this->post_transferencia($this->banco_visible->id, $this->caja_a2->id, 100)->assertStatus(201);

        $this->assertEquals(400, $this->saldo_de($this->banco_visible), 'Banco visible 500 → 400.');
        $this->assertEquals(100, $this->saldo_de($this->caja_a2), 'Caja A2 0 → 100.');

        // Y le sigue mostrando su saldo.
        $fila = $this->fila_de_caja_en_listado($this->banco_visible);

        $this->assertNotNull($fila);
        $this->assertTrue($fila['ve_en_tesoreria'], 'Brisa la ve en Tesorería.');
        $this->assertEquals(400, $fila['saldo_contable'], 'El saldo no queda en null.');

        // A→Banco visible sigue por el camino general.
        $this->post_transferencia($this->caja_a->id, $this->banco_visible->id, 100)->assertStatus(201);
        $this->assertEquals(500, $this->saldo_de($this->banco_visible));
    }

    /**
     * CA13: apagar la opción es reversible sin migrar datos: Brisa deja de ver la transferencia y de poder mandar nuevas
     * (403 como siempre), lo registrado queda intacto, y al reencender la vuelve a ver.
     *
     * @test
     * @return void
     */
    public function test_apagar_oculta_y_bloquea_sin_tocar_lo_registrado()
    {
        $this->encender_receptora();

        $transferencia = $this->transferencia_de_brisa_a_principal();
        $id = (int) $transferencia->id;

        $this->assertContains($id, $this->ids_de_transferencias_visibles(), 'Encendida, Brisa la ve.');

        // El dueño apaga la opción desde el formulario de la caja.
        $this->actuar_como($this->owner);
        $this->putJson('api/caja/' . $this->caja_principal->id, $this->cuerpo_de_edicion($this->caja_principal, false))->assertStatus(200);
        $this->assertSame(0, $this->flag_de($this->caja_principal));

        $this->actuar_como($this->brisa);

        $this->assertNotContains($id, $this->ids_de_transferencias_visibles(), 'Apagada, Brisa ya no la ve en el listado.');
        $this->getJson('api/movimiento-entre-caja/' . $id)->assertStatus(403);

        $antes = $this->foto();

        $this->assert_403_no_operable(
            $this->post_transferencia($this->caja_a->id, $this->caja_principal->id, self::MONTO_A_PRINCIPAL),
            [$this->caja_principal],
            'A→Principal con la opción apagada otra vez'
        );
        $this->assertSame($antes, $this->foto(), 'El rechazo no escribe nada.');

        // Lo registrado sigue intacto.
        $this->assertNotNull(MovimientoEntreCaja::find($id), 'La fila sigue.');
        $this->assertCount(2, $this->movimientos_de_la_transferencia($id), 'Los dos movimientos siguen.');
        $this->assertEquals(700, $this->saldo_de($this->caja_a));
        $this->assertEquals(50300, $this->saldo_de($this->caja_principal));

        // Al reencender vuelve a verla.
        $this->encender_receptora();

        $this->assertContains($id, $this->ids_de_transferencias_visibles(), 'Reencendida, Brisa la vuelve a ver.');
    }
}
