<?php

namespace Tests\Feature\BienesDeUso;

use Illuminate\Support\Facades\DB;

/**
 * Bienes de uso (d2), ronda 2 de la revision contable - tres hallazgos MAYORES:
 *
 *  1. Frecuencia anual: si la corrida no recibe cuotas nuevas despues de su fecha, nadie volvia a pedir su asiento
 *     (el gasto del año no se asentaba y el cierre no frenaba). Ahora lo pide la conciliacion nocturna y el comando,
 *     y el chequeo `amortizaciones` del cierre exige asiento vigente para toda corrida con fecha <= fin del ejercicio.
 *  2. Anual con la contabilidad activada a mitad de año: el asiento anual suma solo las cuotas cuyo mes es >= el mes
 *     de `accounting_settings.start_date` (lo anterior va en los saldos iniciales).
 *  3. Baja con fecha futura: 422 "La fecha de la baja no puede ser posterior a hoy".
 *
 * IMPORTANTE (PHP 7.4): el codigo tiene que correr en PHP 7.4 (ver RESTRICCIONES.md de la mision).
 */
class Ronda_2_asientos_anuales_y_baja_Test extends BienesDeUsoTestCase
{
    /** Texto exacto del chequeo cuando hay corridas sin asiento vigente. */
    const MENSAJE_SIN_ASIENTO = 'Hay 1 corrida(s) de amortización de bienes de uso sin asiento hasta el 31/12/2027. Usá «Amortizar hasta…» en Bienes de uso para generarlos antes de cerrar.';

    /**
     * Escenario del revisor: contabilidad activada el 01/01/2027, frecuencia anual, freezer de 20.000 por mes vendido
     * el 10/08/2027 (siete cuotas, enero a julio) y el reloj en el 05/01/2028. Nada recibe cuotas nuevas despues.
     *
     * @return array  ['bien', 'ejercicio']
     */
    protected function escenario_venta_en_agosto_con_frecuencia_anual()
    {
        $this->escenario_contable('2027-01-01', '2027-01-01');

        $this->putJson('api/fixed-assets/settings', ['frequency' => 'annual'])->assertStatus(200);

        $bien = $this->crear_bien();

        $ejercicio = $this->ejercicio_que_empieza('2027-01-01');

        $this->assertNotNull($ejercicio, 'Precondicion: el primer ejercicio es el 2027.');

        $this->mover_reloj('2027-08-15');

        $this->assertSame(0, $this->amortizar());

        $this->postJson('api/fixed-assets/'.$bien['id'].'/dispose', ['date' => '2027-08-10', 'type' => 'sale', 'price' => 1000000])->assertStatus(200);

        $this->procesar();

        $this->assertCount(7, $this->cuotas_de($bien['id']), 'Precondicion: siete cuotas (enero a julio).');

        $this->mover_reloj('2028-01-05');

        $this->procesar();

        $this->assertSame(0, $this->cantidad_de_asientos_vigentes('fixed_asset_depreciation_runs'), 'Precondicion: la corrida anual todavia no tiene asiento (nadie lo volvio a pedir).');

        return ['bien' => $bien, 'ejercicio' => $ejercicio];
    }

    /**
     * Chequeo `amortizaciones` de la vista previa del cierre.
     *
     * @param int $ejercicio_id
     * @return array
     */
    protected function chequeo_de_amortizaciones($ejercicio_id)
    {
        $vista = $this->getJson('api/contabilidad/ejercicios/'.$ejercicio_id.'/vista-previa')->assertStatus(200)->json();

        foreach ($vista['checks'] as $chequeo) {

            if ($chequeo['key'] === 'amortizaciones') {
                return $chequeo + ['puede_cerrar' => $vista['puede_cerrar']];
            }
        }

        $this->fail('Falta el chequeo `amortizaciones`.');
    }

    /**
     * Hallazgo 1: el cierre del 2027 frena mientras la corrida anual no tenga asiento; el comando la vuelve a pedir y
     * sale el asiento de 140.000; entonces el cierre se libera.
     *
     * @group bienes-de-uso
     * @test
     */
    public function test_el_comando_vuelve_a_pedir_la_corrida_anual_y_el_cierre_frena_hasta_entonces()
    {
        $escenario = $this->escenario_venta_en_agosto_con_frecuencia_anual();

        $frena = $this->chequeo_de_amortizaciones($escenario['ejercicio']['id']);

        $this->assertFalse((bool) $frena['ok'], 'Sin asiento de la corrida el chequeo falla.');
        $this->assertSame(self::MENSAJE_SIN_ASIENTO, $frena['message']);
        $this->assertFalse((bool) $frena['puede_cerrar']);

        $cierre = $this->cerrar_ejercicio($escenario['ejercicio']['id']);

        $cierre->assertStatus(422);
        $this->assertSame(self::MENSAJE_SIN_ASIENTO, $cierre->json('message'));

        $this->assertSame(0, $this->amortizar());
        $this->procesar();

        $corrida = $this->corridas_por_periodo()['2027-12'];
        $asiento = $this->asiento_vigente_de_corrida($corrida);

        $this->assertSame('2027-12-31', $this->dia($asiento->date));

        $this->assert_lineas_por_nombre($asiento->id, [
            self::CUENTA_AMORT_GASTO     => [140000, 0],
            self::CUENTA_AMORT_ACUMULADA => [0, 140000],
        ], 'Asiento anual del bien vendido en agosto');

        $libera = $this->chequeo_de_amortizaciones($escenario['ejercicio']['id']);

        $this->assertTrue((bool) $libera['ok'], 'Con el asiento vigente el chequeo da ok.');
        $this->assertTrue((bool) $libera['puede_cerrar']);

        /* Volver a correr el comando no duplica nada. */
        $this->amortizar();
        $this->procesar();

        $this->assertCount(1, $this->asientos_de('fixed_asset_depreciation_runs', $corrida), 'Sin contraasientos ni versiones nuevas.');
    }

    /**
     * Hallazgo 1: la conciliacion nocturna tambien pide el asiento faltante de la corrida y de la baja.
     *
     * @group bienes-de-uso
     * @test
     */
    public function test_la_conciliacion_pide_los_asientos_faltantes()
    {
        $escenario = $this->escenario_venta_en_agosto_con_frecuencia_anual();

        $this->conciliar('2027-12-01');

        $corrida = $this->corridas_por_periodo()['2027-12'];
        $asiento = $this->asiento_vigente_de_corrida($corrida);

        $this->assert_lineas_por_nombre($asiento->id, [
            self::CUENTA_AMORT_GASTO     => [140000, 0],
            self::CUENTA_AMORT_ACUMULADA => [0, 140000],
        ], 'Asiento anual pedido por la conciliacion');

        /* La baja tambien se concilia: se le borra el asiento (a mano en la base) y la conciliacion lo repone. */
        $this->assertSame(1, $this->cantidad_de_asientos('fixed_assets', $escenario['bien']['id'], 'active'), 'Precondicion: la baja tiene su asiento.');

        $baja = $this->activos_de('fixed_assets', $escenario['bien']['id'])[0];

        DB::table('journal_entries')->where('id', $baja->id)->update(['status' => 'reversed']);

        $this->conciliar('2027-08-01');

        $this->assertSame(1, $this->cantidad_de_asientos('fixed_assets', $escenario['bien']['id'], 'active'), 'La conciliacion repone el asiento de la baja.');
    }

    /**
     * Hallazgo 2: con la contabilidad activada el 15/06/2027 y frecuencia anual, el asiento de la corrida de
     * diciembre suma solo junio a diciembre (7 x 20.000); enero a mayo van en los saldos iniciales. Las cuotas se
     * crean igual (12).
     *
     * @group bienes-de-uso
     * @test
     */
    public function test_el_asiento_anual_suma_solo_desde_el_mes_de_activacion()
    {
        $this->escenario_contable('2027-06-15', '2027-06-20');

        $this->putJson('api/fixed-assets/settings', ['frequency' => 'annual'])->assertStatus(200);

        $bien = $this->crear_bien();

        $this->mover_reloj('2028-01-05');

        $this->assertSame(0, $this->amortizar());
        $this->procesar();

        $this->assertCount(12, $this->cuotas_de($bien['id']), 'Las doce cuotas existen.');

        $asiento = $this->asiento_vigente_de_corrida($this->corridas_por_periodo()['2027-12']);

        $this->assertSame('2027-12-31', $this->dia($asiento->date));

        $this->assert_lineas_por_nombre($asiento->id, [
            self::CUENTA_AMORT_GASTO     => [140000, 0],
            self::CUENTA_AMORT_ACUMULADA => [0, 140000],
        ], 'Asiento anual con activacion a mitad de año (junio a diciembre)');
    }

    /**
     * Hallazgo 3: una baja con fecha posterior a hoy es 422 con el texto exacto y no cambia nada; con la fecha de hoy
     * se acepta. La vista previa tiene la misma regla.
     *
     * @group bienes-de-uso
     * @test
     */
    public function test_la_baja_no_acepta_fecha_futura()
    {
        $this->dar_extension_bienes();
        $this->mover_reloj('2027-07-01');

        $bien = $this->crear_bien();

        $this->amortizar();

        $futura = $this->postJson('api/fixed-assets/'.$bien['id'].'/dispose', ['date' => '2027-07-02', 'type' => 'write_off']);

        $futura->assertStatus(422);
        $this->assertSame('La fecha de la baja no puede ser posterior a hoy', $futura->json('message'));
        $this->assertNull(DB::table('fixed_assets')->where('id', $bien['id'])->value('disposed_at'), 'El 422 no da de baja.');

        $this->getJson('api/fixed-assets/'.$bien['id'].'/disposal-preview?date=2027-07-02&type=write_off')->assertStatus(422);

        $this->postJson('api/fixed-assets/'.$bien['id'].'/dispose', ['date' => '2027-07-01', 'type' => 'write_off'])->assertStatus(200);

        $this->assertSame('2027-07-01', $this->dia(DB::table('fixed_assets')->where('id', $bien['id'])->value('disposed_at')));
    }
}
