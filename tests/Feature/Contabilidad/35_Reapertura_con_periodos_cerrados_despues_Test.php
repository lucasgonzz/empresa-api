<?php

namespace Tests\Feature\Contabilidad;

use Illuminate\Support\Facades\DB;

/**
 * Contabilidad (b2), ronda 2 - reabrir un ejercicio cuando al cerrarlo el cierre de fechas ya estaba DESPUES de su
 * fin (31/03/2031 al cerrar 2030). El dueño baja el cierre a 31/12/2030 (como pide el 422) y reabre: los cinco
 * contraasientos tienen que salir con la fecha ORIGINAL de cada asiento (no con el primer dia abierto), el cierre de
 * fechas no puede volver a 31/03/2031 y los estados vuelven a ser los previos al cierre.
 *
 * IMPORTANTE (PHP 7.4): el codigo tiene que correr en PHP 7.4 (ver RESTRICCIONES.md de la mision).
 */
class Reapertura_con_periodos_cerrados_despues_Test extends LibrosYCierreTestCase
{
    /** Tipos de asiento que genera el cierre. */
    const TIPOS = ['fx_revaluation', 'fiscal_year_result', 'fiscal_year_closing', 'fiscal_year_opening', 'fiscal_year_result_assignment'];

    /**
     * Cierre de fechas del dueño por el endpoint real.
     *
     * @param string $fecha  'Y-m-d'
     * @return \Illuminate\Testing\TestResponse
     */
    protected function fijar_cierre_de_fechas($fecha)
    {
        return $this->putJson('api/contabilidad/configuracion', ['locked_until' => $fecha]);
    }

    /**
     * @group contabilidad
     * @test
     */
    public function test_reabrir_con_fechas_cerradas_despues_conserva_las_fechas_originales()
    {
        $this->escenario_de_estados(true);
        $this->registrar_cotizacion(1200, '2030-12-31 09:00:00');

        $id = (int) $this->ejercicio_que_empieza('2030-06-01')['id'];

        $estado = $this->estado_de_resultados('2030-06-01', '2030-12-31');
        $balance = $this->balance('2030-12-31');

        $this->mover_reloj('2031-01-05');

        $vista_antes = $this->getJson('api/contabilidad/ejercicios/'.$id.'/vista-previa')->assertStatus(200)->json();

        $this->fijar_cierre_de_fechas('2031-03-31')->assertStatus(200);
        $this->cerrar_ejercicio($id)->assertStatus(200);

        $this->fijar_cierre_de_fechas('2030-12-31')->assertStatus(200);

        $this->reabrir_ejercicio($id, 'Correccion de una factura')->assertStatus(200);

        foreach (self::TIPOS as $tipo) {

            $asientos = $this->asientos_del_cierre($tipo, $id);
            $original = $asientos->where('status', 'reversed')->first();
            $contra = $asientos->where('status', 'reversal')->first();

            $this->assertNotNull($original, $tipo.': original anulado.');
            $this->assertNotNull($contra, $tipo.': contraasiento.');
            $this->assertSame(substr((string) $original->date, 0, 10), substr((string) $contra->date, 0, 10), $tipo.': el contraasiento conserva la fecha original.');
        }

        $this->assertSame('2030-12-31', $this->locked_until_actual(), 'El cierre de fechas no vuelve a 31/03/2031.');
        $this->assertSame('open', $this->ejercicio_que_empieza('2030-06-01')['status']);

        $estado_despues = $this->estado_de_resultados('2030-06-01', '2030-12-31');
        $balance_despues = $this->balance('2030-12-31');

        $this->assertEqualsWithDelta((float) $estado['resultado'], (float) $estado_despues['resultado'], self::DELTA, 'Estado de resultados igual al previo.');
        $this->assertEqualsWithDelta((float) $balance['resultado_sin_cerrar'], (float) $balance_despues['resultado_sin_cerrar'], self::DELTA, 'El resultado vuelve a estar sin cerrar.');
        $this->assertEqualsWithDelta((float) $balance['patrimonio_neto']['total'], (float) $balance_despues['patrimonio_neto']['total'], self::DELTA);
        $this->assertEqualsWithDelta((float) $balance['activo']['total'], (float) $balance_despues['activo']['total'], self::DELTA);

        $vista_despues = $this->getJson('api/contabilidad/ejercicios/'.$id.'/vista-previa')->assertStatus(200)->json();

        $this->assertEqualsWithDelta((float) $vista_antes['resultado'], (float) $vista_despues['resultado'], self::DELTA, 'La vista previa del recierre da el mismo resultado.');

        $recierre = $this->cerrar_ejercicio($id);

        $recierre->assertStatus(200);
        $this->assertEqualsWithDelta((float) $vista_antes['resultado'], (float) $recierre->json('model.result_amount'), self::DELTA, 'El recierre deja el resultado correcto.');
    }

    /**
     * Cierre de fechas vigente del dueño, 'Y-m-d' o null.
     *
     * @return string|null
     */
    protected function locked_until_actual()
    {
        $valor = DB::table('accounting_settings')->where('user_id', $this->usuario()->id)->value('locked_until');

        return is_null($valor) ? null : substr((string) $valor, 0, 10);
    }
}
