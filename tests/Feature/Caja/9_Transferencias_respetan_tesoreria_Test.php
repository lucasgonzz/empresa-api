<?php

namespace Tests\Feature\Caja;

use App\Models\MovimientoEntreCaja;
use Carbon\Carbon;

/**
 * Misión soporte-t249-m81, CA1-CA4: las transferencias entre cajas respetan «Quiénes la ven en Tesorería».
 *
 * Hoy `MovimientoEntreCajaController` sólo valida que las cajas existan y estén abiertas: un empleado
 * transfiere desde/hacia cualquier caja (incluso de otro dueño), ve todas las transferencias del dueño,
 * y `update`/`destroy` revientan con 500. El contrato nuevo (plan §2.2): 403 con mensaje accionable
 * ante una caja que el empleado no ve, 422 ante caja inexistente o de otro dueño o sin destino, y 404
 * ante una transferencia de otra cuenta; todo ANTES de escribir.
 *
 * @group caja
 */
class Transferencias_respetan_tesoreria_Test extends TesoreriaPorSucursalTestCase
{
    /** Monto de la transferencia B→Caja libre que arma el dueño (distinguible en el buscador). */
    const MONTO_B_A_LIBRE = 4711;

    /** Monto de la transferencia A→A2 que arma el dueño. */
    const MONTO_A_A_A2 = 4722;

    /**
     * CA1: Brisa transfiere entre cajas que ve en Tesorería (A→A2 y A→Banco visible): 201 y saldos movidos.
     *
     * @test
     * @return void
     */
    public function test_empleada_transfiere_entre_sus_cajas()
    {
        $this->actuar_como($this->brisa);

        $this->post_transferencia($this->caja_a->id, $this->caja_a2->id, 300)->assertStatus(201);

        $this->assertEquals(700, $this->saldo_de($this->caja_a), 'Caja A queda en 1000 - 300.');
        $this->assertEquals(300, $this->saldo_de($this->caja_a2), 'Caja A2 recibe los 300.');

        $this->post_transferencia($this->caja_a->id, $this->banco_visible->id, 100)->assertStatus(201);

        $this->assertEquals(600, $this->saldo_de($this->caja_a), 'Caja A queda en 700 - 100.');
        $this->assertEquals(100, $this->saldo_de($this->banco_visible), 'Banco visible recibe los 100.');
    }

    /**
     * CA2: caja B como origen, como destino o Banco compartido (Vender sí, Tesorería no) → 403, sin escribir nada.
     *
     * @test
     * @return void
     */
    public function test_caja_ajena_como_origen_destino_o_banco_da_403_sin_escribir()
    {
        $this->actuar_como($this->brisa);

        $casos = [
            'Caja B como origen'              => [$this->caja_b, $this->caja_a, $this->caja_b],
            'Caja B como destino'             => [$this->caja_a, $this->caja_b, $this->caja_b],
            'Banco compartido como destino'   => [$this->caja_a, $this->banco_compartido, $this->banco_compartido],
            'Banco compartido como origen'    => [$this->banco_compartido, $this->caja_a, $this->banco_compartido],
        ];

        foreach ($casos as $nombre => $caso) {

            list($origen, $destino, $no_permitida) = $caso;

            $antes = $this->foto();

            $response = $this->post_transferencia($origen->id, $destino->id, 50);

            $this->assert_403_no_operable($response, [$no_permitida], $nombre);

            $this->assertSame($antes, $this->foto(), $nombre . ': no puede quedar ninguna fila ni saldo cambiado.');
        }

        $this->assertEquals(1000, $this->saldo_de($this->caja_a));
        $this->assertEquals(5000, $this->saldo_de($this->caja_b));
        $this->assertEquals(20000, $this->saldo_de($this->banco_compartido));
    }

    /**
     * CA3: caja de otro dueño o id inexistente → 422 «no existe en tu cuenta», también para el dueño; sin escribir.
     *
     * @test
     * @return void
     */
    public function test_caja_de_otro_dueno_o_inexistente_da_422_tambien_al_dueno()
    {
        $ajena = $this->caja_otro_dueno->id;

        foreach ([['dueño', $this->owner], ['Brisa', $this->brisa]] as $actor) {

            list($quien, $usuario) = $actor;

            $this->actuar_como($usuario);

            $casos = [
                'caja de otro dueño como destino' => [$this->caja_a->id, $ajena, $ajena],
                'caja de otro dueño como origen'  => [$ajena, $this->caja_a->id, $ajena],
                'destino inexistente'             => [$this->caja_a->id, self::ID_INEXISTENTE, self::ID_INEXISTENTE],
            ];

            foreach ($casos as $nombre => $caso) {

                list($origen_id, $destino_id, $id_nombrado) = $caso;

                $antes = $this->foto();

                $response = $this->post_transferencia($origen_id, $destino_id, 50);

                $this->assert_422_inexistente($response, $id_nombrado, $quien . ' - ' . $nombre);

                $this->assertSame($antes, $this->foto(), $quien . ' - ' . $nombre . ': no puede escribir nada.');
            }
        }

        $this->assertEquals(self::SALDO_CAJA_OTRO_DUENO, $this->saldo_de($this->caja_otro_dueno), 'La caja ajena no se toca.');
    }

    /**
     * CA3 (bis): sin caja de destino (o sin origen) → 422 «Elegí la caja de origen y la de destino.» (hoy 500).
     *
     * @test
     * @return void
     */
    public function test_falta_caja_destino_da_422()
    {
        $this->actuar_como($this->brisa);

        foreach ([[$this->caja_a->id, null], [null, $this->caja_a2->id]] as $caso) {

            $antes = $this->foto();

            $response = $this->post_transferencia($caso[0], $caso[1], 50);

            $response->assertStatus(422);
            $this->assertSame('Elegí la caja de origen y la de destino.', $response->json('message'));
            $this->assertSame($antes, $this->foto(), 'Sin una de las dos cajas no se escribe nada.');
        }
    }

    /**
     * CA4: listado, detalle, edición, borrado y buscadores ocultan las transferencias ajenas a Brisa; el dueño ve las dos.
     *
     * @test
     * @return void
     */
    public function test_listado_detalle_edicion_borrado_y_busqueda_ocultan_transferencias_ajenas()
    {
        $ajena = $this->transferencia_del_dueno($this->caja_b, $this->caja_libre, self::MONTO_B_A_LIBRE);
        $propia = $this->transferencia_del_dueno($this->caja_a, $this->caja_a2, self::MONTO_A_A_A2);

        $hoy = Carbon::today()->format('Y-m-d');

        // El dueño ve las dos, en el listado y en los dos buscadores.
        $this->actuar_como($this->owner);

        $ids = $this->ids_de($this->getJson('api/movimiento-entre-caja/from-date/' . $hoy)->assertStatus(200));
        $this->assertContains((int) $ajena->id, $ids, 'El dueño ve la transferencia B→libre.');
        $this->assertContains((int) $propia->id, $ids, 'El dueño ve la transferencia A→A2.');

        $ids = $this->ids_de($this->postJson('api/search/movimiento_entre_caja', ['filters' => []])->assertStatus(200));
        $this->assertContains((int) $ajena->id, $ids, 'El dueño la encuentra en search.');

        $ids = $this->ids_de($this->postJson('api/global-search/movimiento_entre_caja', [
            'query_value' => (string) self::MONTO_B_A_LIBRE,
            'props'       => ['amount'],
        ])->assertStatus(200));
        $this->assertContains((int) $ajena->id, $ids, 'El dueño la encuentra en global-search.');

        // Brisa sólo ve la suya.
        $this->actuar_como($this->brisa);

        $ids = $this->ids_de($this->getJson('api/movimiento-entre-caja/from-date/' . $hoy)->assertStatus(200));
        $this->assertContains((int) $propia->id, $ids, 'Brisa ve A→A2.');
        $this->assertNotContains((int) $ajena->id, $ids, 'Brisa no puede ver una transferencia que sale de la Caja B.');

        $ids = $this->ids_de($this->postJson('api/search/movimiento_entre_caja', ['filters' => []])->assertStatus(200));
        $this->assertNotContains((int) $ajena->id, $ids, 'search no puede devolverle la transferencia ajena.');

        $ids = $this->ids_de($this->postJson('api/global-search/movimiento_entre_caja', [
            'query_value' => (string) self::MONTO_B_A_LIBRE,
            'props'       => ['amount'],
        ])->assertStatus(200));
        $this->assertNotContains((int) $ajena->id, $ids, 'global-search no puede devolverle la transferencia ajena.');

        // Detalle.
        $this->getJson('api/movimiento-entre-caja/' . $propia->id)->assertStatus(200);
        $this->assert_403_no_operable($this->getJson('api/movimiento-entre-caja/' . $ajena->id), [$this->caja_b], 'GET de la ajena');

        // Edición: la ajena es 403; la propia es 422 «no se edita» (hoy 500 por una columna inexistente).
        $this->assert_403_no_operable($this->putJson('api/movimiento-entre-caja/' . $ajena->id, ['amount' => 1]), [$this->caja_b], 'PUT de la ajena');

        $response = $this->putJson('api/movimiento-entre-caja/' . $propia->id, ['amount' => 1]);
        $response->assertStatus(422);
        $this->assertSame(
            'Un movimiento entre cajas no se edita. Si hubo un error, cargá otro en sentido contrario.',
            $response->json('message')
        );

        // Borrado de la ajena: 403 y la fila sigue.
        $this->assert_403_no_operable($this->deleteJson('api/movimiento-entre-caja/' . $ajena->id), [$this->caja_b], 'DELETE de la ajena');
        $this->assertNotNull(MovimientoEntreCaja::find($ajena->id), 'La transferencia ajena tiene que seguir en la base.');
        $this->assertEquals(self::MONTO_B_A_LIBRE, (float) MovimientoEntreCaja::find($ajena->id)->amount);
    }

    /**
     * CA4 (bis): una transferencia de OTRO dueño da 404 en detalle, edición y borrado, también al dueño.
     *
     * @test
     * @return void
     */
    public function test_transferencia_de_otro_dueno_da_404()
    {
        // Se inserta a mano: ningún endpoint de esta cuenta puede crear una transferencia de otro dueño.
        $otra_caja = $this->crear_caja_abierta('Caja otro dueno 2', null, 10);
        $otra_caja->user_id = $this->otro_dueno->id;
        $otra_caja->save();

        $ajena = MovimientoEntreCaja::create([
            'num'          => 1,
            'from_caja_id' => $this->caja_otro_dueno->id,
            'to_caja_id'   => $otra_caja->id,
            'amount'       => 5,
            'employee_id'  => $this->otro_dueno->id,
            'user_id'      => $this->otro_dueno->id,
        ]);

        foreach ([['dueño', $this->owner], ['Brisa', $this->brisa]] as $actor) {

            list($quien, $usuario) = $actor;

            $this->actuar_como($usuario);

            foreach (['GET' => 'getJson', 'PUT' => 'putJson', 'DELETE' => 'deleteJson'] as $verbo => $metodo) {

                $response = $verbo === 'PUT'
                    ? $this->putJson('api/movimiento-entre-caja/' . $ajena->id, ['amount' => 1])
                    : $this->{$metodo}('api/movimiento-entre-caja/' . $ajena->id);

                $response->assertStatus(404);
                $this->assertSame('El movimiento entre cajas no existe en tu cuenta.', $response->json('message'), $quien . ' ' . $verbo);
            }
        }

        $this->assertNotNull(MovimientoEntreCaja::find($ajena->id), 'La transferencia ajena no se borra.');
    }
}
