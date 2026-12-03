<?php

namespace Tests\Feature\Contabilidad;

use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Contabilidad (b1) - periodo cerrado (CA12): `locked_until` bloquea los asientos manuales anteriores,
 * ajusta al primer dia abierto los automaticos cuyo comprobante cambia, y solo el dueño puede bajar
 * o quitar el cierre.
 *
 * El cierre se fija el 3/7/2030 hasta el 30/6/2030.
 *
 * IMPORTANTE (PHP 7.4): el codigo tiene que correr en PHP 7.4 (ver RESTRICCIONES.md de la mision).
 */
class Periodo_cerrado_Test extends ContabilidadTestCase
{
    /** Mensaje exacto del 422 de un asiento manual en periodo cerrado. */
    const MENSAJE_CERRADO = 'El período está cerrado hasta el 30/06/2030. Usá una fecha posterior.';

    /**
     * Activa (1/6), carga un asiento manual del 15/6, una venta del 20/6 y cierra hasta el 30/6 el 3/7.
     *
     * @return array  [id del asiento manual, venta, articulo]
     */
    protected function escenario_cerrado()
    {
        $this->activar_contabilidad();

        $respuesta = $this->alta_manual('2030-06-15', 'Manual de junio', [['1.1.01.01', 100, 0], ['3.1', 0, 100]]);

        $respuesta->assertStatus(201);

        $manual_id = (int) $respuesta->json('model.id');

        Carbon::setTestNow(Carbon::parse('2030-06-20 10:00:00'));

        $articulo = $this->articulo_con_costo('zz Articulo periodo cerrado', 600);

        $venta = $this->venta_a_cuenta_corriente($articulo, 1, 1000);

        $this->procesar();

        Carbon::setTestNow(Carbon::parse('2030-07-03 10:00:00'));

        $this->putJson('api/contabilidad/configuracion', ['locked_until' => '2030-06-30'])->assertStatus(200);

        return [$manual_id, $venta, $articulo];
    }

    /**
     * CA12 (a) y (c): un asiento manual con fecha 15/6 devuelve 422 con el mensaje exacto y no escribe
     * nada; editar o borrar el manual del 15/6 tambien; una fecha posterior si se acepta.
     *
     * @group contabilidad
     * @test
     */
    public function test_manual_en_periodo_cerrado_422()
    {
        list($manual_id) = $this->escenario_cerrado();

        $antes = $this->foto_de_asientos();

        /* (a) Alta con fecha cerrada. */
        $respuesta = $this->alta_manual('2030-06-15', 'Manual en periodo cerrado', [['1.1.01.01', 50, 0], ['3.1', 0, 50]]);

        $respuesta->assertStatus(422);
        $this->assertEquals(self::MENSAJE_CERRADO, $respuesta->json('message'));
        $this->assertEquals($antes, $this->foto_de_asientos(), 'El 422 no escribe filas.');

        /* (c) El manual del 15/6 no se edita ni se borra. */
        $edicion = $this->putJson('api/contabilidad/asientos/'.$manual_id, [
            'date'        => '2030-07-02',
            'description' => 'Intento de mover el manual',
            'lines'       => [
                ['accounting_account_id' => $this->cuenta_id('1.1.01.01'), 'debit' => 100, 'credit' => 0],
                ['accounting_account_id' => $this->cuenta_id('3.1'), 'debit' => 0, 'credit' => 100],
            ],
        ]);

        $edicion->assertStatus(422);
        $this->assertEquals(self::MENSAJE_CERRADO, $edicion->json('message'));

        $borrado = $this->deleteJson('api/contabilidad/asientos/'.$manual_id);

        $borrado->assertStatus(422);
        $this->assertEquals(self::MENSAJE_CERRADO, $borrado->json('message'));

        $this->assertEquals($antes, $this->foto_de_asientos(), 'Ni la edicion ni el borrado rechazados escriben filas.');

        /* Control: una fecha abierta se acepta. */
        $this->alta_manual('2030-07-02', 'Manual en periodo abierto', [['1.1.01.01', 50, 0], ['3.1', 0, 50]])->assertStatus(201);
    }

    /**
     * CA12 (b): la venta del 20/6 editada el 3/7 genera un contraasiento y una v2 con fecha 01/07/2030
     * y descripcion "Ajuste de Venta N° X del 20/06/2030"; la v1 conserva su fecha.
     *
     * @group contabilidad
     * @test
     */
    public function test_edicion_en_periodo_cerrado_ajusta_al_primer_dia_abierto()
    {
        list($manual_id, $venta, $articulo) = $this->escenario_cerrado();

        $this->editar_venta_de_una_linea($venta, $articulo, 2, 1000)->assertStatus(200);

        $this->procesar();

        $asientos = $this->asientos_de('sales', $venta->id);

        $this->assertEquals(['reversed', 'reversal', 'active'], $asientos->pluck('status')->all());

        $this->assertEquals('2030-06-20', substr((string) $asientos[0]->date, 0, 10), 'La v1 conserva su fecha.');
        $this->assertEquals('2030-07-01', substr((string) $asientos[1]->date, 0, 10), 'El contraasiento va en el primer dia abierto.');
        $this->assertEquals('2030-07-01', substr((string) $asientos[2]->date, 0, 10), 'La v2 va en el primer dia abierto.');
        $this->assertEquals(2, (int) $asientos[2]->version);
        $this->assertStringStartsWith('Ajuste de Venta N° ', $asientos[2]->description);
        $this->assertStringContainsString(' del 20/06/2030', $asientos[2]->description);

        /* Lo asentado en el periodo cerrado no se movio: el saldo de junio sigue siendo el de la v1. */
        $this->assertEqualsWithDelta(
            -1000,
            $this->saldo_de_cuenta_id($this->cuenta_id('4.1'), '2030-06-01', '2030-06-30'),
            self::DELTA,
            'Ventas de junio (periodo cerrado) no cambia.'
        );
        $this->assertEqualsWithDelta(
            -1000,
            $this->saldo_de_cuenta_id($this->cuenta_id('4.1'), '2030-07-01', '2030-07-31'),
            self::DELTA,
            'La diferencia (la v2 menos el contraasiento) entra en julio.'
        );
    }

    /**
     * CA12 (d): un empleado que intenta bajar `locked_until` recibe 403 y no cambia nada; el dueño puede.
     *
     * @group contabilidad
     * @test
     */
    public function test_empleado_no_reabre()
    {
        $this->escenario_cerrado();

        $empleado = $this->crear_empleado(['contabilidad.index', 'contabilidad.editar']);

        $this->actuar_como($empleado);

        $this->putJson('api/contabilidad/configuracion', ['locked_until' => '2030-05-31'])->assertStatus(403);

        $this->assertEquals(
            '2030-06-30',
            substr((string) DB::table('accounting_settings')->where('user_id', $this->usuario()->id)->value('locked_until'), 0, 10),
            'El empleado no cambio el cierre.'
        );

        $this->volver_al_duenio();

        $this->putJson('api/contabilidad/configuracion', ['locked_until' => '2030-05-31'])->assertStatus(200);

        $this->assertEquals(
            '2030-05-31',
            substr((string) DB::table('accounting_settings')->where('user_id', $this->usuario()->id)->value('locked_until'), 0, 10),
            'El dueño si puede bajar el cierre.'
        );
    }
}
