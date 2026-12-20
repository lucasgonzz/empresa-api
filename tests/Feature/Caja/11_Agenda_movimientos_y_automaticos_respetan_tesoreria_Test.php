<?php

namespace Tests\Feature\Caja;

use App\Http\Controllers\Helpers\agenda\AgendaCompletarHelper;
use App\Http\Controllers\Helpers\caja\CajaVisibilidadHelper;
use App\Http\Controllers\Helpers\CreditAccountHelper;
use App\Http\Controllers\Helpers\expense\ExpenseHelper;
use App\Models\Client;
use App\Models\CreditAccount;
use App\Models\CurrentAcountPaymentMethod;
use App\Models\Expense;
use App\Models\ExpenseConcept;
use App\Models\MovimientoCaja;
use App\Models\MovimientoEntreCaja;
use App\Models\Pending;
use App\Models\PendingCompleted;
use Carbon\Carbon;
use Database\Seeders\testing\TestingFerreteriaSeeder;

/**
 * Misión soporte-t249-m81, CA8-CA12: mismo criterio para empleados de la misma sucursal o sin
 * sucursal, dueño y administrador sin cambios, Vender y cobros intactos, operaciones automáticas y
 * gastos sin caja que siguen andando, Agenda por HTTP y movimientos manuales de caja.
 *
 * Los tests que prueban comportamiento que ya funciona hoy (dueño/administrador, cobro con Banco
 * compartido, automáticos sin usuario, gasto sin métodos de pago) tienen que estar en VERDE desde
 * el commit de tests: son la red de seguridad de la regla nueva. Los que prueban el defecto
 * (empleado operando cajas que no ve) están en rojo hasta la implementación.
 *
 * @group caja
 */
class Agenda_movimientos_y_automaticos_respetan_tesoreria_Test extends TesoreriaPorSucursalTestCase
{
    /** Mensaje del 403 de los movimientos manuales (el mismo que ya usa el índice de movimientos). */
    const MENSAJE_CAJA_NO_VISIBLE = 'No tenés permiso para ver esta caja en Tesorería. Pedile al dueño que te agregue en la caja, en «Quiénes la ven en Tesorería».';

    /**
     * Crea una tarea de la Agenda con gasto por el endpoint real, como dueño. Deja autenticado al dueño.
     *
     * @return \App\Models\Pending
     */
    protected function tarea_con_gasto()
    {
        $this->actuar_como($this->owner);

        $concepto = ExpenseConcept::where('name', TestingFerreteriaSeeder::CONCEPTO_GASTO_OPERATIVO)->first();

        $response = $this->postJson('api/pending', [
            'detalle'               => 'Pagar alquiler ' . $this->sufijo,
            'fecha_realizacion'     => Carbon::today()->format('Y-m-d'),
            'es_recurrente'         => false,
            'unidad_frecuencia_id'  => null,
            'cantidad_frecuencia'   => null,
            'fecha_fin_recurrencia' => null,
            'expense_concept_id'    => $concepto->id,
            'expense_amount'        => 100,
            'notas'                 => null,
        ]);

        $response->assertStatus(201);

        return Pending::findOrFail($response->json('model.id'));
    }

    /**
     * Correlativo para los gastos que se crean sin pasar por un controlador.
     *
     * @return callable
     */
    protected function resolver_de_numero()
    {
        return function () {
            return (int) Expense::max('num') + 1;
        };
    }

    /**
     * CA8: Carla (sucursal A pero fuera de la lista de Caja A) y Dani (sin sucursal) → 403 en Caja A, 201 en Caja libre.
     *
     * @test
     * @return void
     */
    public function test_misma_sucursal_fuera_de_lista_y_sin_sucursal()
    {
        foreach ([['Carla', $this->carla], ['Dani', $this->dani]] as $actor) {

            list($quien, $usuario) = $actor;

            $this->actuar_como($usuario);

            // Caja A tiene lista de Tesorería ([Brisa]): quien no está, no la ve, aunque sea de su sucursal.
            $antes = $this->foto();

            $this->assert_403_no_operable($this->post_gasto([$this->fila_de_pago($this->caja_a, 100)]), [$this->caja_a], $quien . ' gasto en Caja A');
            $this->assert_403_no_operable($this->post_transferencia($this->caja_a->id, $this->caja_libre->id, 100), [$this->caja_a], $quien . ' transferencia desde Caja A');

            $this->assertSame($antes, $this->foto(), $quien . ': los rechazos no escriben nada.');

            // Caja libre (sin listas): la ve y la opera cualquiera.
            $this->post_gasto([$this->fila_de_pago($this->caja_libre, 10)])->assertStatus(201);
            $this->post_transferencia($this->caja_libre->id, $this->banco_visible->id, 5)->assertStatus(201);
        }
    }

    /**
     * CA9: dueño y administrador siguen operando todas las cajas y viendo los mismos listados completos.
     *
     * @test
     * @return void
     */
    public function test_dueno_y_admin_operan_todas()
    {
        $hoy = Carbon::today()->format('Y-m-d');

        foreach ([['dueño', $this->owner], ['administrador', $this->admin_empleada]] as $actor) {

            list($quien, $usuario) = $actor;

            $this->actuar_como($usuario);

            $this->post_transferencia($this->caja_a->id, $this->caja_b->id, 10)->assertStatus(201);
            $this->post_gasto([$this->fila_de_pago($this->caja_b, 10)])->assertStatus(201);
            $this->post_gasto([$this->fila_de_pago($this->banco_compartido, 10)])->assertStatus(201);
        }

        // Listados completos: el administrador ve exactamente lo mismo que el dueño.
        $this->actuar_como($this->owner);
        $gastos_dueno = $this->ids_de($this->getJson('api/expense/from-date/' . $hoy)->assertStatus(200));
        $transferencias_dueno = $this->ids_de($this->getJson('api/movimiento-entre-caja/from-date/' . $hoy)->assertStatus(200));

        $this->actuar_como($this->admin_empleada);
        $gastos_admin = $this->ids_de($this->getJson('api/expense/from-date/' . $hoy)->assertStatus(200));
        $transferencias_admin = $this->ids_de($this->getJson('api/movimiento-entre-caja/from-date/' . $hoy)->assertStatus(200));

        $this->assertGreaterThanOrEqual(4, count($gastos_dueno), 'El dueño ve los gastos que cargaron él y el administrador.');
        $this->assertGreaterThanOrEqual(2, count($transferencias_dueno));
        $this->assertEquals($gastos_dueno, $gastos_admin, 'El administrador ve el mismo listado de gastos que el dueño.');
        $this->assertEquals($transferencias_dueno, $transferencias_admin, 'El administrador ve el mismo listado de transferencias que el dueño.');
    }

    /**
     * CA10: el cobro de cuenta corriente con Banco compartido (Vender sí, Tesorería no) no cambia.
     *
     * @test
     * @return void
     */
    public function test_cobro_de_cuenta_corriente_con_banco_compartido_no_cambia()
    {
        // El escenario del defecto: Brisa usa el banco en Vender pero no lo ve en Tesorería.
        $this->assertTrue(CajaVisibilidadHelper::opera_en_vender($this->banco_compartido, $this->brisa), 'Brisa opera el banco en Vender.');
        $this->assertFalse(CajaVisibilidadHelper::ve_en_tesoreria($this->banco_compartido, $this->brisa), 'Brisa no ve el banco en Tesorería.');

        $cliente = Client::where('name', TestingFerreteriaSeeder::CLIENTE_CC)->first();
        $this->assertNotNull($cliente, 'El fixture trae el cliente de cuenta corriente.');

        CreditAccountHelper::crear_credit_accounts('client', $cliente->id);
        $cuenta = CreditAccount::where('model_name', 'client')->where('model_id', $cliente->id)->where('moneda_id', 1)->first();

        $metodo = CurrentAcountPaymentMethod::where('name', TestingFerreteriaSeeder::PAGO_EFECTIVO)->first();

        $this->actuar_como($this->brisa);

        $response = $this->postJson('api/current-acount/pago', [
            'description'                    => 'Cobro con banco compartido (test)',
            'credit_account_id'              => $cuenta->id,
            'is_provisorio'                  => 0,
            'model_name'                     => 'client',
            'model_id'                       => $cliente->id,
            'haber'                          => 150,
            'current_date'                   => 1,
            'current_acount_payment_methods' => [
                [
                    'current_acount_payment_method_id' => $metodo->id,
                    'amount'                           => 150,
                    'caja_id'                          => $this->banco_compartido->id,
                ],
            ],
        ]);

        $this->assertContains($response->getStatusCode(), [200, 201], 'El cobro por Vender/cuenta corriente sigue andando: ' . $response->getContent());
        $this->assertEquals(self::SALDO_BANCO_COMPARTIDO + 150, $this->saldo_de($this->banco_compartido), 'El banco compartido recibe el cobro.');
    }

    /**
     * CA11: `ExpenseHelper::crear` sin usuario y `AgendaCompletarHelper::completar` directo (sin HTTP) con Caja B siguen creando el gasto.
     *
     * @test
     * @return void
     */
    public function test_crear_sin_usuario_y_agenda_directa_siguen_andando()
    {
        $pending = $this->tarea_con_gasto();

        // Contexto automatizado: nadie autenticado (asistente, comandos, semillas).
        \Illuminate\Support\Facades\Auth::forgetGuards();

        $gasto = ExpenseHelper::crear([
            'expense_concept_id' => $pending->expense_concept_id,
            'amount'             => 40,
            'moneda_id'          => 1,
            'importe_iva'        => 0,
            'observations'       => 'automatico ' . $this->sufijo,
            'created_at'         => Carbon::now()->format('Y-m-d H:i:s'),
            'payment_methods'    => [$this->fila_de_pago($this->caja_b, 40)],
        ], $this->owner->id, $this->resolver_de_numero());

        $this->assertNotNull(Expense::find($gasto->id), 'El gasto automático se crea.');
        $this->assertNotNull(MovimientoCaja::where('expense_id', $gasto->id)->first(), 'Y genera su egreso de caja.');
        $this->assertEquals(self::SALDO_CAJA_B - 40, $this->saldo_de($this->caja_b));

        // La Agenda llamada directamente, también sin usuario.
        $completada = AgendaCompletarHelper::completar($pending, Carbon::today(), [
            'notas'     => null,
            'sin_gasto' => false,
            'expense'   => [
                'amount'          => 60,
                'moneda_id'       => 1,
                'payment_methods' => [$this->fila_de_pago($this->caja_b, 60)],
            ],
        ], $this->owner->id, $this->resolver_de_numero());

        $this->assertNotNull($completada->expense_id, 'La Agenda directa crea el gasto.');
        $this->assertEquals(self::SALDO_CAJA_B - 100, $this->saldo_de($this->caja_b));
    }

    /**
     * CA11 (bis): un gasto de Brisa SIN métodos de pago (sin caja) sigue creándose.
     *
     * @test
     * @return void
     */
    public function test_gasto_sin_metodos_de_pago_sigue_andando()
    {
        $this->actuar_como($this->brisa);

        $antes = Expense::count();

        $this->post_gasto([])->assertStatus(201);

        $this->assertSame($antes + 1, Expense::count());
    }

    /**
     * CA11 (ter): completar una tarea por HTTP con gasto en Caja B → 403 sin PendingCompleted ni gasto; con Caja A → 201.
     *
     * @test
     * @return void
     */
    public function test_agenda_por_http_con_caja_ajena_da_403()
    {
        $pending = $this->tarea_con_gasto();

        $this->actuar_como($this->brisa);

        $cuerpo = function ($caja) use ($pending) {
            return [
                'pending_id'        => $pending->id,
                'fecha_realizacion' => Carbon::today()->format('Y-m-d'),
                'expense'           => [
                    'amount'          => 100,
                    'moneda_id'       => 1,
                    'importe_iva'     => 0,
                    'observations'    => '',
                    'payment_methods' => [$this->fila_de_pago($caja, 100)],
                ],
            ];
        };

        $antes = $this->foto();

        $response = $this->postJson('api/pending-completed', $cuerpo($this->caja_b));

        $this->assert_403_no_operable($response, [$this->caja_b], 'completar con gasto en Caja B');
        $this->assertSame($antes, $this->foto(), 'Sin PendingCompleted, sin gasto, sin movimiento y saldos intactos.');
        $this->assertSame(0, PendingCompleted::where('pending_id', $pending->id)->count());

        // Con una caja propia, la misma tarea se completa.
        $this->postJson('api/pending-completed', $cuerpo($this->caja_a))->assertStatus(201);
        $this->assertEquals(self::SALDO_CAJA_A - 100, $this->saldo_de($this->caja_a));
    }

    /**
     * CA12: alta, edición y borrado de un movimiento manual en Caja B dan 403 a Brisa y no cambian nada; en Caja A siguen como hoy.
     *
     * @test
     * @return void
     */
    public function test_movimiento_manual_en_caja_ajena_da_403()
    {
        // El dueño carga un movimiento manual en cada caja (siempre permitido).
        $this->actuar_como($this->owner);

        $manual_b = $this->crear_movimiento_manual($this->caja_b, 15);
        $manual_a = $this->crear_movimiento_manual($this->caja_a, 15);

        $this->actuar_como($this->brisa);

        $antes = $this->foto();

        // Alta en Caja B.
        $response = $this->postJson('api/movimiento-caja', [
            'concepto_movimiento_caja_id' => MovimientoCaja::CONCEPTO_VARIOS,
            'ingreso'                     => 10,
            'notas'                       => 'alta de Brisa en Caja B',
            'caja_id'                     => $this->caja_b->id,
        ]);
        $response->assertStatus(403);
        $this->assertSame(self::MENSAJE_CAJA_NO_VISIBLE, $response->json('message'));
        $this->assertSame($antes, $this->foto(), 'El alta rechazada no deja ninguna fila.');

        // Listado de la apertura de Caja B (ya estaba cerrado por la misión cajas-permisos-claros).
        $this->getJson('api/movimiento-caja/' . $this->caja_b->current_apertura_caja_id)
            ->assertStatus(403)
            ->assertJson(['message' => self::MENSAJE_CAJA_NO_VISIBLE]);

        // Edición y borrado del movimiento de Caja B.
        $response = $this->putJson('api/movimiento-caja/' . $manual_b->id, [
            'concepto_movimiento_caja_id' => MovimientoCaja::CONCEPTO_VARIOS,
            'ingreso'                     => 99,
            'notas'                       => 'editado por Brisa',
        ]);
        $response->assertStatus(403);
        $this->assertSame(self::MENSAJE_CAJA_NO_VISIBLE, $response->json('message'));

        $response = $this->deleteJson('api/movimiento-caja/' . $manual_b->id);
        $response->assertStatus(403);
        $this->assertSame(self::MENSAJE_CAJA_NO_VISIBLE, $response->json('message'));

        $this->assertNotNull(MovimientoCaja::find($manual_b->id), 'El movimiento de Caja B sigue.');
        $this->assertEquals(15, (float) MovimientoCaja::find($manual_b->id)->ingreso, 'Y no se modificó.');
        $this->assertSame($antes, $this->foto(), 'Nada cambió en Caja B.');

        // En Caja A (que Brisa sí ve) todo sigue como hoy.
        $this->getJson('api/movimiento-caja/' . $this->caja_a->current_apertura_caja_id)->assertStatus(200);

        $this->putJson('api/movimiento-caja/' . $manual_a->id, [
            'concepto_movimiento_caja_id' => MovimientoCaja::CONCEPTO_VARIOS,
            'ingreso'                     => 20,
            'notas'                       => 'editado por Brisa',
        ])->assertStatus(200);

        $this->postJson('api/movimiento-caja', [
            'concepto_movimiento_caja_id' => MovimientoCaja::CONCEPTO_VARIOS,
            'ingreso'                     => 10,
            'notas'                       => 'alta de Brisa en Caja A',
            'caja_id'                     => $this->caja_a->id,
        ])->assertStatus(201);

        $this->deleteJson('api/movimiento-caja/' . $manual_a->id)->assertStatus(200);
    }

    /**
     * Carga un movimiento manual (ingreso) por el endpoint real; hay que estar autenticado como alguien que pueda.
     *
     * @param \App\Models\Caja $caja Caja abierta.
     * @param float $ingreso Importe.
     * @return \App\Models\MovimientoCaja
     */
    protected function crear_movimiento_manual($caja, $ingreso)
    {
        $response = $this->postJson('api/movimiento-caja', [
            'concepto_movimiento_caja_id' => MovimientoCaja::CONCEPTO_VARIOS,
            'ingreso'                     => $ingreso,
            'notas'                       => 'manual ' . $this->sufijo,
            'caja_id'                     => $caja->id,
        ]);

        $response->assertStatus(201);

        return MovimientoCaja::findOrFail($response->json('model.id'));
    }
}
