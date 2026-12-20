<?php

namespace Tests\Feature\Caja;

use App\Models\Expense;
use App\Models\MovimientoCaja;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Misión soporte-t249-m81, CA5-CA7: el alta, la consulta, la edición y el borrado de gastos respetan
 * «Quiénes la ven en Tesorería».
 *
 * Hoy `ExpenseController` sólo prevalida apertura y endoso: Brisa carga gastos contra cualquier caja
 * abierta (incluso la de otro dueño), ve los gastos de todas las cajas, y `show`/`update`/`destroy`
 * resuelven el gasto por id sin mirar dueño ni visibilidad. Contrato nuevo (plan §2.2): 403 accionable
 * ante cajas no visibles, 422 ante cajas inexistentes / de otro dueño, 404 ante gastos de otra cuenta;
 * el 403 llega ANTES del 422 de apertura y nada se escribe. Un gasto sin caja sigue visible para todos.
 *
 * @group caja
 */
class Gastos_respetan_tesoreria_Test extends TesoreriaPorSucursalTestCase
{
    /**
     * CA5: Brisa carga un gasto de 200 en Caja A (queda en 800) y otro en Banco visible: 201.
     *
     * @test
     * @return void
     */
    public function test_empleada_carga_gasto_en_su_caja()
    {
        $this->actuar_como($this->brisa);

        $this->post_gasto([$this->fila_de_pago($this->caja_a, 200)])->assertStatus(201);
        $this->assertEquals(800, $this->saldo_de($this->caja_a), 'Caja A queda en 1000 - 200.');

        $this->post_gasto([$this->fila_de_pago($this->banco_visible, 50)])->assertStatus(201);
        $this->assertEquals(-50, $this->saldo_de($this->banco_visible), 'Banco visible queda en 0 - 50.');
    }

    /**
     * CA6: una fila en Caja B, en Banco compartido o mixta (A + B) → 403 con el mensaje exacto y sin escribir.
     *
     * @test
     * @return void
     */
    public function test_gasto_en_caja_ajena_banco_o_mixto_da_403_sin_escribir()
    {
        $this->actuar_como($this->brisa);

        $casos = [
            'fila en Caja B'            => [[$this->fila_de_pago($this->caja_b, 100)], [$this->caja_b]],
            'fila en Banco compartido'  => [[$this->fila_de_pago($this->banco_compartido, 100)], [$this->banco_compartido]],
            'mixto A + B'               => [
                [$this->fila_de_pago($this->caja_a, 50), $this->fila_de_pago($this->caja_b, 50)],
                [$this->caja_b],
            ],
        ];

        foreach ($casos as $nombre => $caso) {

            list($filas, $no_permitidas) = $caso;

            $antes = $this->foto();

            $response = $this->post_gasto($filas);

            $this->assert_403_no_operable($response, $no_permitidas, $nombre);

            $this->assertSame($antes, $this->foto(), $nombre . ': sin gasto, sin pivot, sin movimiento y saldos intactos.');
        }

        $this->assertEquals(1000, $this->saldo_de($this->caja_a));
        $this->assertEquals(5000, $this->saldo_de($this->caja_b));
        $this->assertEquals(20000, $this->saldo_de($this->banco_compartido));
    }

    /**
     * CA6 (bis): una caja ajena que además nunca se abrió da 403, no el 422 «nunca se abrieron» (que revelaría datos).
     *
     * @test
     * @return void
     */
    public function test_403_va_antes_que_el_422_de_apertura()
    {
        // Caja de la sucursal B, sin ninguna apertura, que sólo ve Beto.
        $caja_b_sin_abrir = $this->crear_caja_sin_apertura('Caja B sin abrir', $this->direccion_b->id, 300);
        $caja_b_sin_abrir->treasury_users()->attach($this->beto->id);

        $this->actuar_como($this->brisa);

        $antes = $this->foto();

        $response = $this->post_gasto([$this->fila_de_pago($caja_b_sin_abrir, 100)]);

        $this->assert_403_no_operable($response, [$caja_b_sin_abrir], 'caja ajena sin apertura');

        $this->assertSame($antes, $this->foto());
    }

    /**
     * CA6 (ter): una caja de otro dueño → 422 «no existe en tu cuenta», sin escribir (también para el dueño).
     *
     * @test
     * @return void
     */
    public function test_gasto_en_caja_de_otro_dueno_da_422()
    {
        foreach ([['dueño', $this->owner], ['Brisa', $this->brisa]] as $actor) {

            list($quien, $usuario) = $actor;

            $this->actuar_como($usuario);

            foreach ([$this->caja_otro_dueno->id, self::ID_INEXISTENTE] as $caja_id) {

                $antes = $this->foto();

                $response = $this->post_gasto([$this->fila_de_pago($caja_id, 100)]);

                $this->assert_422_inexistente($response, $caja_id, $quien . ' con la caja ' . $caja_id);

                $this->assertSame($antes, $this->foto(), $quien . ': no se escribe nada.');
            }
        }

        $this->assertEquals(self::SALDO_CAJA_OTRO_DUENO, $this->saldo_de($this->caja_otro_dueno));
    }

    /**
     * CA7: el listado y la exportación le muestran a Brisa los gastos de Caja A y el que no tiene caja, no el de Caja B.
     *
     * @test
     * @return void
     */
    public function test_listado_y_exportacion_ocultan_gastos_ajenos_y_muestran_sin_caja()
    {
        $gasto_b = $this->gasto_del_dueno([$this->fila_de_pago($this->caja_b, 21)], 'gasto en B');
        $gasto_a = $this->gasto_del_dueno([$this->fila_de_pago($this->caja_a, 22)], 'gasto en A');
        $gasto_sin_caja = $this->gasto_del_dueno([], 'gasto sin caja');

        $hoy = Carbon::today()->format('Y-m-d');
        $url_exportacion = 'api/expense/export/data?from_date=' . $hoy . '&until_date=' . $hoy;

        // El dueño ve los tres.
        $this->actuar_como($this->owner);

        foreach ([
            'listado'      => $this->ids_de($this->getJson('api/expense/from-date/' . $hoy)->assertStatus(200)),
            'exportación'  => $this->ids_de($this->getJson($url_exportacion)->assertStatus(200)),
        ] as $vista => $ids) {
            foreach ([$gasto_a, $gasto_b, $gasto_sin_caja] as $gasto) {
                $this->assertContains((int) $gasto->id, $ids, 'El dueño ve todos los gastos en ' . $vista . '.');
            }
        }

        // Brisa: A y sin caja, no B.
        $this->dar_permiso_de_gastos($this->brisa);
        $this->actuar_como($this->brisa);

        foreach ([
            'listado'      => $this->ids_de($this->getJson('api/expense/from-date/' . $hoy)->assertStatus(200)),
            'exportación'  => $this->ids_de($this->getJson($url_exportacion)->assertStatus(200)),
        ] as $vista => $ids) {
            $this->assertContains((int) $gasto_a->id, $ids, 'Brisa ve el gasto de Caja A en ' . $vista . '.');
            $this->assertContains((int) $gasto_sin_caja->id, $ids, 'Brisa ve el gasto sin caja en ' . $vista . '.');
            $this->assertNotContains((int) $gasto_b->id, $ids, 'Brisa no puede ver el gasto de Caja B en ' . $vista . '.');
        }
    }

    /**
     * CA7 (bis): detalle, edición y borrado de un gasto de Caja B dan 403 a Brisa y no cambian nada.
     *
     * @test
     * @return void
     */
    public function test_detalle_edicion_y_borrado_de_gasto_ajeno_dan_403_sin_cambios()
    {
        $gasto_b = $this->gasto_del_dueno([$this->fila_de_pago($this->caja_b, 21)], 'gasto en B');
        $gasto_a = $this->gasto_del_dueno([$this->fila_de_pago($this->caja_a, 22)], 'gasto en A');

        $this->actuar_como($this->brisa);

        // Detalle: el propio no se rechaza por visibilidad, el ajeno sí. No se exige 200 para el propio:
        // `ExpenseController@show` hoy responde 500 para TODOS (pide la relación inexistente
        // `payment_methods`), un defecto preexistente que esta misión no tiene que arreglar.
        $this->assertNotSame(403, $this->getJson('api/expense/' . $gasto_a->id)->getStatusCode(), 'El gasto de Caja A no se rechaza por visibilidad.');
        $this->assert_403_no_operable($this->getJson('api/expense/' . $gasto_b->id), [$this->caja_b], 'GET del gasto de B');

        $antes = $this->foto();
        $egreso_antes = (float) MovimientoCaja::where('expense_id', $gasto_b->id)->firstOrFail()->egreso;
        $pivot_antes = DB::table('expense_current_acount_payment_method')->where('expense_id', $gasto_b->id)->pluck('amount')->all();

        // Edición.
        $response = $this->putJson('api/expense/' . $gasto_b->id, [
            'expense_concept_id' => $gasto_b->expense_concept_id,
            'amount'             => 999,
            'importe_iva'        => 0,
            'observations'       => 'editado por Brisa',
            'created_at'         => Carbon::now()->format('Y-m-d H:i:s'),
        ]);
        $this->assert_403_no_operable($response, [$this->caja_b], 'PUT del gasto de B');

        $this->assertEquals(21, (float) Expense::find($gasto_b->id)->amount, 'El monto del gasto no cambia.');
        $this->assertEquals($egreso_antes, (float) MovimientoCaja::where('expense_id', $gasto_b->id)->firstOrFail()->egreso, 'El movimiento de caja no cambia.');
        $this->assertEquals($pivot_antes, DB::table('expense_current_acount_payment_method')->where('expense_id', $gasto_b->id)->pluck('amount')->all(), 'El desglose no cambia.');

        // Borrado con compensación de caja.
        $response = $this->deleteJson('api/expense/' . $gasto_b->id . '?compensar_caja=1');
        $this->assert_403_no_operable($response, [$this->caja_b], 'DELETE del gasto de B');

        $this->assertNotNull(Expense::find($gasto_b->id), 'El gasto tiene que seguir.');
        $this->assertSame($antes, $this->foto(), 'Ni compensación de caja ni cambios de saldo.');
    }

    /**
     * CA7 (ter): un gasto de OTRO dueño da 404 en detalle, edición y borrado, también al dueño (hoy es una fuga).
     *
     * @test
     * @return void
     */
    public function test_gasto_de_otro_dueno_da_404()
    {
        // Se inserta a mano: ningún endpoint de esta cuenta puede crear un gasto de otro dueño.
        $ajeno = Expense::create([
            'num'          => 987654,
            'amount'       => 5,
            'moneda_id'    => 1,
            'importe_iva'  => 0,
            'observations' => 'gasto ajeno ' . $this->sufijo,
            'user_id'      => $this->otro_dueno->id,
            'caja_id'      => 0,
        ]);

        foreach ([['dueño', $this->owner], ['Brisa', $this->brisa]] as $actor) {

            list($quien, $usuario) = $actor;

            $this->actuar_como($usuario);

            $respuestas = [
                'GET'    => $this->getJson('api/expense/' . $ajeno->id),
                'PUT'    => $this->putJson('api/expense/' . $ajeno->id, ['amount' => 1, 'importe_iva' => 0, 'created_at' => Carbon::now()->format('Y-m-d H:i:s')]),
                'DELETE' => $this->deleteJson('api/expense/' . $ajeno->id),
            ];

            foreach ($respuestas as $verbo => $response) {
                $response->assertStatus(404);
                $this->assertSame('El gasto no existe en tu cuenta.', $response->json('message'), $quien . ' ' . $verbo);
            }
        }

        $this->assertEquals(5, (float) Expense::find($ajeno->id)->amount, 'El gasto ajeno no se toca.');
    }

    /**
     * CA7 (cuarto): los buscadores no le devuelven a Brisa el gasto de Caja B; el dueño lo encuentra.
     *
     * @test
     * @return void
     */
    public function test_busqueda_oculta_gastos_ajenos()
    {
        $gasto_b = $this->gasto_del_dueno([$this->fila_de_pago($this->caja_b, 21)], 'gasto en B');
        $gasto_a = $this->gasto_del_dueno([$this->fila_de_pago($this->caja_a, 22)], 'gasto en A');

        $buscar_global = function () {
            return $this->ids_de($this->postJson('api/global-search/expense', [
                'query_value' => $this->sufijo,
                'props'       => ['observations'],
            ])->assertStatus(200));
        };

        $buscar = function () {
            return $this->ids_de($this->postJson('api/search/expense', ['filters' => []])->assertStatus(200));
        };

        $this->actuar_como($this->owner);

        foreach (['global-search' => $buscar_global(), 'search' => $buscar()] as $buscador => $ids) {
            $this->assertContains((int) $gasto_b->id, $ids, 'El dueño encuentra el gasto de B en ' . $buscador . '.');
            $this->assertContains((int) $gasto_a->id, $ids, 'El dueño encuentra el gasto de A en ' . $buscador . '.');
        }

        $this->actuar_como($this->brisa);

        foreach (['global-search' => $buscar_global(), 'search' => $buscar()] as $buscador => $ids) {
            $this->assertContains((int) $gasto_a->id, $ids, 'Brisa encuentra el gasto de A en ' . $buscador . '.');
            $this->assertNotContains((int) $gasto_b->id, $ids, 'Brisa no puede encontrar el gasto de Caja B en ' . $buscador . '.');
        }
    }
}
