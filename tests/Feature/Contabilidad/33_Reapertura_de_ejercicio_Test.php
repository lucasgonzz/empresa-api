<?php

namespace Tests\Feature\Contabilidad;

use Illuminate\Support\Facades\DB;

/**
 * Contabilidad (b2), CA18 - reapertura controlada de un ejercicio cerrado: solo el dueño, con motivo
 * obligatorio, en orden (del ultimo cerrado hacia atras), con contraasientos de cada asiento del cierre (con
 * sus fechas originales) y registro en el historial. Volver a cerrar genera la version 2 de los asientos.
 *
 * Escenario de `escenario_de_estados(true)`: resultado de 3.000 y dos saldos en dolares (una deuda de un
 * cliente y una compra a un proveedor, de u$s1.000 cada una) que al dolar de cierre (1.200) se compensan:
 * hay asiento de revaluacion, asi que el cierre genera los CINCO asientos (revaluacion, refundicion,
 * cierre, apertura y asignacion) y el resultado sigue siendo 3.000.
 *
 * IMPORTANTE (PHP 7.4): el codigo tiene que correr en PHP 7.4 (ver RESTRICCIONES.md de la mision).
 */
class Reapertura_de_ejercicio_Test extends LibrosYCierreTestCase
{
    /** Tipos de asiento que genera el cierre, del primero al ultimo. */
    const TIPOS_DEL_CIERRE = ['fx_revaluation', 'fiscal_year_result', 'fiscal_year_closing', 'fiscal_year_opening', 'fiscal_year_result_assignment'];

    /**
     * Arma el escenario con dolares, toma las fotos de antes del cierre y deja el reloj en el 05/01/2031.
     *
     * @return array  ['id' => ejercicio, 'estado' => ER, 'balance' => balance al 31/12/2030]
     */
    protected function escenario_listo_para_reabrir()
    {
        $this->escenario_de_estados(true);

        $this->registrar_cotizacion(1200, '2030-12-31 09:00:00');

        $ejercicio = $this->ejercicio_que_empieza('2030-06-01');

        $this->assertNotNull($ejercicio);

        $estado = $this->estado_de_resultados('2030-06-01', '2030-12-31');
        $balance = $this->balance('2030-12-31');

        $this->assertEqualsWithDelta(3000, (float) $estado['resultado'], self::DELTA, 'Precondicion: resultado de 3.000 antes del cierre.');

        $this->assertNull(
            DB::table('accounting_settings')->where('user_id', $this->usuario()->id)->value('locked_until'),
            'Precondicion: el dueño no tiene periodos cerrados.'
        );

        $this->mover_reloj('2031-01-05');

        return ['id' => (int) $ejercicio['id'], 'estado' => $estado, 'balance' => $balance];
    }

    /**
     * Cuenta los asientos de un tipo del cierre por estado.
     *
     * @param string $tipo
     * @param int $id
     * @param string $estado  'active' | 'reversed' | 'reversal'
     * @return int
     */
    protected function cantidad_del_cierre($tipo, $id, $estado)
    {
        return $this->asientos_del_cierre($tipo, $id)->where('status', $estado)->count();
    }

    /**
     * CA18: el dueño reabre con motivo y cada uno de los cinco asientos del cierre queda anulado por un
     * contraasiento de su misma fecha; el estado de resultados y el balance vuelven a ser los previos al
     * cierre, el cierre de fechas vuelve a su valor anterior y el historial guarda el motivo.
     *
     * @group contabilidad
     * @test
     */
    public function test_dueno_reabre_con_contraasientos()
    {
        $listo = $this->escenario_listo_para_reabrir();
        $id = $listo['id'];

        $this->cerrar_ejercicio($id)->assertStatus(200);

        foreach (self::TIPOS_DEL_CIERRE as $tipo) {
            $this->assertSame(1, $this->cantidad_del_cierre($tipo, $id, 'active'), 'Precondicion: un asiento vigente '.$tipo.'.');
        }

        $respuesta = $this->reabrir_ejercicio($id, 'Se encontro una factura de compra mal cargada');

        $respuesta->assertStatus(200);

        foreach (self::TIPOS_DEL_CIERRE as $tipo) {

            $asientos = $this->asientos_del_cierre($tipo, $id);

            $this->assertCount(2, $asientos, $tipo.': el original y su contraasiento.');

            $original = $asientos->where('status', 'reversed')->first();
            $contra = $asientos->where('status', 'reversal')->first();

            $this->assertNotNull($original, $tipo.': el original queda anulado (reversed).');
            $this->assertNotNull($contra, $tipo.': hay un contraasiento (reversal).');
            $this->assertSame((int) $original->id, (int) $contra->reverses_entry_id, $tipo.': el contraasiento apunta al original.');
            $this->assertSame(substr((string) $original->date, 0, 10), substr((string) $contra->date, 0, 10), $tipo.': el contraasiento conserva la fecha original.');
            $this->assert_balancea($contra->id);
        }

        /* Los numeros vuelven a ser los de antes del cierre. */
        $estado = $this->estado_de_resultados('2030-06-01', '2030-12-31');

        $this->assertEqualsWithDelta((float) $listo['estado']['resultado'], (float) $estado['resultado'], self::DELTA, 'Estado de resultados igual al previo.');
        $this->assertEqualsWithDelta(3000, (float) $estado['resultado'], self::DELTA);

        $balance = $this->balance('2030-12-31');

        $this->assertTrue($balance['cuadra']);
        $this->assertEqualsWithDelta((float) $listo['balance']['activo']['total'], (float) $balance['activo']['total'], self::DELTA, 'Activo igual al previo.');
        $this->assertEqualsWithDelta((float) $listo['balance']['pasivo']['total'], (float) $balance['pasivo']['total'], self::DELTA, 'Pasivo igual al previo.');
        $this->assertEqualsWithDelta((float) $listo['balance']['patrimonio_neto']['total'], (float) $balance['patrimonio_neto']['total'], self::DELTA, 'Patrimonio neto igual al previo.');
        $this->assertEqualsWithDelta(3000, (float) $balance['resultado_sin_cerrar'], self::DELTA, 'El resultado vuelve a estar sin cerrar.');

        /* Fechas y estado del ejercicio. */
        $configuracion = $this->getJson('api/contabilidad/configuracion')->assertStatus(200)->json('model.locked_until');

        $this->assertNull($configuracion, 'El cierre de fechas vuelve a su valor anterior (ninguno).');
        $this->assertSame('open', $this->ejercicio_que_empieza('2030-06-01')['status'], 'El ejercicio vuelve a estar abierto.');

        /* Historial: el cierre y la reapertura con su motivo. */
        $acciones = [];
        $detalle_de_reapertura = '';

        foreach ($this->ejercicios()['logs'] as $log) {

            $acciones[] = $log['action'];

            if ($log['action'] === 'reopen') {
                $detalle_de_reapertura = (string) $log['detail'];
            }
        }

        $this->assertContains('close', $acciones, 'El historial tiene el cierre.');
        $this->assertContains('reopen', $acciones, 'El historial tiene la reapertura.');
        $this->assertStringContainsString('Se encontro una factura de compra mal cargada', $detalle_de_reapertura, 'La reapertura guarda su motivo.');
    }

    /**
     * CA18: un empleado, aun con `contabilidad.editar`, no reabre: 403 y no se anula ningun asiento.
     *
     * @group contabilidad
     * @test
     */
    public function test_empleado_403()
    {
        $listo = $this->escenario_listo_para_reabrir();
        $id = $listo['id'];

        $this->cerrar_ejercicio($id)->assertStatus(200);

        $foto = $this->foto_de_asientos();

        $empleado = $this->crear_empleado(['contabilidad.index', 'contabilidad.editar']);

        $this->actuar_como($empleado);

        $respuesta = $this->reabrir_ejercicio($id, 'Quiero reabrir');

        $respuesta->assertStatus(403);
        $this->assertSame('Solo el dueño puede reabrir un ejercicio cerrado.', $respuesta->json('message'));

        $this->volver_al_duenio();

        $this->assertSame($foto, $this->foto_de_asientos(), 'El 403 no escribio asientos.');
        $this->assertSame('closed', $this->ejercicio_que_empieza('2030-06-01')['status'], 'Sigue cerrado.');
        $this->assertSame(0, $this->cantidad_del_cierre('fiscal_year_closing', $id, 'reversed'), 'Ningun asiento del cierre se anulo.');
    }

    /**
     * CA18: reabrir exige un motivo (vacio o solo espacios tampoco vale) y no escribe nada sin el.
     *
     * @group contabilidad
     * @test
     */
    public function test_motivo_obligatorio()
    {
        $listo = $this->escenario_listo_para_reabrir();
        $id = $listo['id'];

        $this->cerrar_ejercicio($id)->assertStatus(200);

        $foto = $this->foto_de_asientos();

        foreach ([null, '', '   '] as $motivo) {

            $respuesta = $this->reabrir_ejercicio($id, $motivo);

            $respuesta->assertStatus(422);
            $this->assertSame('Contá por qué reabrís el ejercicio.', $respuesta->json('message'));
        }

        $this->assertSame($foto, $this->foto_de_asientos(), 'Los rechazos no escribieron asientos.');
        $this->assertSame('closed', $this->ejercicio_que_empieza('2030-06-01')['status'], 'Sigue cerrado.');
    }

    /**
     * CA18: los ejercicios se reabren del ultimo cerrado hacia atras: con 2031 cerrado, reabrir 2030 se
     * rechaza y manda a reabrir antes el de 2031; despues se pueden reabrir los dos en orden.
     *
     * @group contabilidad
     * @test
     */
    public function test_orden_de_reapertura()
    {
        $listo = $this->escenario_listo_para_reabrir();
        $id_2030 = $listo['id'];

        $this->cerrar_ejercicio($id_2030)->assertStatus(200);

        $this->mover_reloj('2032-01-05');

        $ejercicio_2031 = $this->ejercicio_que_empieza('2031-01-01');

        $this->assertNotNull($ejercicio_2031, 'El cierre de 2030 dejo el ejercicio 2031.');

        $id_2031 = (int) $ejercicio_2031['id'];

        $this->cerrar_ejercicio($id_2031)->assertStatus(200);

        $this->assertSame('2031-12-31', substr((string) $this->getJson('api/contabilidad/configuracion')->json('model.locked_until'), 0, 10), 'Precondicion: cerrado hasta el 31/12/2031.');

        $foto = $this->foto_de_asientos();

        $rechazo = $this->reabrir_ejercicio($id_2030, 'Quiero corregir 2030');

        $rechazo->assertStatus(422);
        $this->assertSame('Primero reabrí el ejercicio del 01/01/2031 al 31/12/2031.', $rechazo->json('message'));
        $this->assertSame($foto, $this->foto_de_asientos(), 'El rechazo no escribio asientos.');

        $this->reabrir_ejercicio($id_2031, 'Primero el ultimo')->assertStatus(200);

        $this->assertSame('2030-12-31', substr((string) $this->getJson('api/contabilidad/configuracion')->json('model.locked_until'), 0, 10), 'Reabrir 2031 devuelve el cierre de fechas a 2030.');

        $this->reabrir_ejercicio($id_2030, 'Ahora 2030')->assertStatus(200);

        $this->assertNull($this->getJson('api/contabilidad/configuracion')->json('model.locked_until'), 'Reabiertos los dos no queda ninguna fecha cerrada.');
    }

    /**
     * CA18: volver a cerrar genera la version 2 de cada asiento del cierre (los de la version 1 siguen
     * anulados) y el resultado es otra vez 3.000.
     *
     * @group contabilidad
     * @test
     */
    public function test_recierre_version_2()
    {
        $listo = $this->escenario_listo_para_reabrir();
        $id = $listo['id'];

        $this->cerrar_ejercicio($id)->assertStatus(200);
        $this->reabrir_ejercicio($id, 'Correccion de una factura')->assertStatus(200);

        $respuesta = $this->cerrar_ejercicio($id);

        $respuesta->assertStatus(200);
        $this->assertEqualsWithDelta(3000, (float) $respuesta->json('model.result_amount'), self::DELTA, 'El resultado vuelve a ser 3.000.');

        foreach (self::TIPOS_DEL_CIERRE as $tipo) {

            $vigentes = $this->asientos_del_cierre($tipo, $id)->where('status', 'active');

            $this->assertCount(1, $vigentes, $tipo.': un solo asiento vigente.');
            $this->assertSame(2, (int) $vigentes->first()->version, $tipo.': version 2.');
            $this->assertSame(1, $this->cantidad_del_cierre($tipo, $id, 'reversed'), $tipo.': la version 1 sigue anulada.');
            $this->assertSame(1, $this->cantidad_del_cierre($tipo, $id, 'reversal'), $tipo.': con su contraasiento.');
        }

        $estado = $this->estado_de_resultados('2030-06-01', '2030-12-31');

        $this->assertEqualsWithDelta(3000, (float) $estado['resultado'], self::DELTA, 'El estado de resultados sigue dando 3.000.');
        $this->assertSame('2030-12-31', substr((string) $this->getJson('api/contabilidad/configuracion')->json('model.locked_until'), 0, 10), 'Vuelve a quedar cerrado hasta el fin del ejercicio.');
        $this->assertSame('closed', $this->ejercicio_que_empieza('2030-06-01')['status']);
    }
}
