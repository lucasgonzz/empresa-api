<?php

namespace Tests\Feature\BienesDeUso;

use Illuminate\Support\Facades\DB;

/**
 * Bienes de uso (d2), CA11 - editar o borrar un bien: los datos economicos recalculan las cuotas y re-sincronizan
 * los asientos (contraasiento + version nueva); con cuotas en un periodo cerrado solo se pueden cambiar el nombre,
 * la identificacion y las notas, y borrar es 422.
 *
 * Escenario: contabilidad activada el 15/12/2026, "Freezer horizontal" de $1.200.000 / 60 meses desde el 01/01/2027
 * con las cuotas de enero a marzo asentadas (hoy 01/04/2027).
 *
 * IMPORTANTE (PHP 7.4): el codigo tiene que correr en PHP 7.4 (ver RESTRICCIONES.md de la mision).
 */
class Edicion_y_periodo_cerrado_Test extends BienesDeUsoTestCase
{
    /** Mensaje exacto del 422 con cuotas en periodo cerrado (cerrado hasta febrero de 2027). */
    const MENSAJE_CERRADO = 'El bien tiene amortizaciones en períodos cerrados (hasta 02/2027): solo se pueden cambiar el nombre, la identificación y las notas.';

    /**
     * Arma el escenario con las tres cuotas asentadas.
     *
     * @return array  ['bien' => model, 'corridas' => [periodo => id]]
     */
    protected function escenario_con_tres_cuotas()
    {
        $this->escenario_contable('2026-12-15', '2027-04-01');

        $bien = $this->crear_bien();

        $this->amortizar();
        $this->procesar();

        $this->assertCount(3, $this->cuotas_de($bien['id']), 'Precondicion: tres cuotas.');

        return ['bien' => $bien, 'corridas' => $this->corridas_por_periodo()];
    }

    /**
     * Cuerpo completo de un PUT (la SPA manda el formulario entero) con los cambios pedidos.
     *
     * @param array $cambios
     * @return array
     */
    protected function cuerpo_de_edicion($cambios)
    {
        return $this->datos_de_bien($cambios);
    }

    /**
     * CA11: subir el valor de origen a 1.500.000 recalcula las tres cuotas a 25.000 y cada corrida queda con el
     * contraasiento de su original y una version 2 vigente por 25.000.
     *
     * @group bienes-de-uso
     * @test
     */
    public function test_edicion_recalcula()
    {

        $escenario = $this->escenario_con_tres_cuotas();
        $bien = $escenario['bien'];

        $respuesta = $this->putJson('api/fixed-assets/'.$bien['id'], $this->cuerpo_de_edicion(['origin_value' => 1500000]));

        $respuesta->assertStatus(200);
        $this->assertEqualsWithDelta(25000, (float) $respuesta->json('model.monthly_amount'), self::DELTA);

        $this->procesar();

        foreach ($this->cuotas_de($bien['id']) as $cuota) {
            $this->assertEqualsWithDelta(25000, (float) $cuota->amount, self::DELTA, 'Cuota '.$cuota->period.' recalculada.');
        }

        $this->assertSame(['2027-01', '2027-02', '2027-03'], $this->periodos_de($bien['id']), 'Se recalcula hasta el ultimo periodo que tenia, sin sumar ni sacar.');

        foreach (['2027-01', '2027-02', '2027-03'] as $periodo) {

            $corrida = $escenario['corridas'][$periodo];

            $this->assertSame(1, $this->cantidad_de_asientos('fixed_asset_depreciation_runs', $corrida, 'reversed'), 'El original de '.$periodo.' queda anulado.');
            $this->assertSame(1, $this->cantidad_de_asientos('fixed_asset_depreciation_runs', $corrida, 'reversal'), 'Con su contraasiento ('.$periodo.').');

            $vigente = $this->asiento_vigente_de_corrida($corrida);

            $this->assertSame(2, (int) $vigente->version, 'Version 2 vigente de '.$periodo.'.');

            $this->assert_lineas_por_nombre($vigente->id, [
                self::CUENTA_AMORT_GASTO     => [25000, 0],
                self::CUENTA_AMORT_ACUMULADA => [0, 25000],
            ], 'Asiento recalculado de '.$periodo);
        }

        $this->assertEqualsWithDelta(-75000, $this->delta_por_nombre(self::CUENTA_AMORT_ACUMULADA), self::DELTA, 'El mayor refleja solo la version nueva (3 x 25.000).');
    }

    /**
     * CA11: con el periodo cerrado hasta el 28/02/2027, cambiar datos economicos es 422 con el texto exacto y no
     * cambia nada (ni el bien ni las cuotas); cambiar solo el nombre es 200.
     *
     * @group bienes-de-uso
     * @test
     */
    public function test_periodo_cerrado_bloquea()
    {

        $escenario = $this->escenario_con_tres_cuotas();
        $bien = $escenario['bien'];

        $this->putJson('api/contabilidad/configuracion', ['locked_until' => '2027-02-28'])->assertStatus(200);

        $antes_asientos = $this->foto_de_asientos();

        $bloqueado = $this->putJson('api/fixed-assets/'.$bien['id'], $this->cuerpo_de_edicion(['origin_value' => 1500000]));

        $bloqueado->assertStatus(422);
        $this->assertSame(self::MENSAJE_CERRADO, $bloqueado->json('message'));

        $fila = DB::table('fixed_assets')->where('id', $bien['id'])->first();

        $this->assertEqualsWithDelta(1200000, (float) $fila->origin_value, self::DELTA, 'El 422 no cambia el valor de origen.');

        foreach ($this->cuotas_de($bien['id']) as $cuota) {
            $this->assertEqualsWithDelta(20000, (float) $cuota->amount, self::DELTA, 'El 422 no recalcula la cuota '.$cuota->period.'.');
        }

        $this->procesar();

        $this->assertEquals($antes_asientos, $this->foto_de_asientos(), 'Y no genera asientos.');

        /* Cada dato economico por separado tambien esta bloqueado. */
        foreach ([['acquired_at' => '2027-02-01'], ['useful_life_months' => 48], ['residual_value' => 10000]] as $cambio) {

            $otro = $this->putJson('api/fixed-assets/'.$bien['id'], $this->cuerpo_de_edicion($cambio));

            $otro->assertStatus(422);
            $this->assertSame(self::MENSAJE_CERRADO, $otro->json('message'), 'Bloqueado: '.json_encode($cambio));
        }

        /* Nombre, identificacion y notas siguen editables. */
        $permitido = $this->putJson('api/fixed-assets/'.$bien['id'], $this->cuerpo_de_edicion([
            'name'           => 'Freezer horizontal Cámara 1',
            'identification' => 'FZ-0099',
            'notes'          => 'Se movio al deposito',
        ]));

        $permitido->assertStatus(200);

        $fila = DB::table('fixed_assets')->where('id', $bien['id'])->first();

        $this->assertSame('Freezer horizontal Cámara 1', $fila->name);
        $this->assertSame('FZ-0099', $fila->identification);
        $this->assertSame('Se movio al deposito', $fila->notes);
        $this->assertEqualsWithDelta(1200000, (float) $fila->origin_value, self::DELTA, 'Lo economico sigue igual.');

        $this->procesar();

        $this->assertEquals($antes_asientos, $this->foto_de_asientos(), 'Cambiar el nombre no toca los asientos.');
    }

    /**
     * CA11: borrar un bien con cuotas en periodo cerrado es 422 con el mismo texto y no borra nada.
     *
     * @group bienes-de-uso
     * @test
     */
    public function test_borrado_con_periodo_cerrado()
    {

        $escenario = $this->escenario_con_tres_cuotas();
        $bien = $escenario['bien'];

        $this->putJson('api/contabilidad/configuracion', ['locked_until' => '2027-02-28'])->assertStatus(200);

        $respuesta = $this->deleteJson('api/fixed-assets/'.$bien['id']);

        $respuesta->assertStatus(422);
        $this->assertSame(self::MENSAJE_CERRADO, $respuesta->json('message'));

        $this->assertSame(1, DB::table('fixed_assets')->where('id', $bien['id'])->count(), 'El bien sigue.');
        $this->assertCount(3, $this->cuotas_de($bien['id']), 'Y sus cuotas tambien.');
    }

    /**
     * CA11: sin periodo cerrado, borrar el bien es 200: desaparece con sus cuotas y las corridas que tocaba quedan
     * revertidas (contraasiento, sin asiento vigente).
     *
     * @group bienes-de-uso
     * @test
     */
    public function test_borrado()
    {

        $escenario = $this->escenario_con_tres_cuotas();
        $bien = $escenario['bien'];

        $this->deleteJson('api/fixed-assets/'.$bien['id'])->assertStatus(200);

        $this->procesar();

        $this->assertSame(0, DB::table('fixed_assets')->where('id', $bien['id'])->count(), 'El bien desaparece.');
        $this->assertCount(0, $this->cuotas_de($bien['id']), 'Se borran sus cuotas.');

        foreach (['2027-01', '2027-02', '2027-03'] as $periodo) {

            $corrida = $escenario['corridas'][$periodo];

            $this->assertSame(0, $this->cantidad_de_asientos('fixed_asset_depreciation_runs', $corrida, 'active'), 'La corrida '.$periodo.' queda sin asiento vigente.');
            $this->assertSame(1, $this->cantidad_de_asientos('fixed_asset_depreciation_runs', $corrida, 'reversal'), 'Con el contraasiento de '.$periodo.'.');
        }

        $this->assertEqualsWithDelta(0, $this->delta_por_nombre(self::CUENTA_AMORT_ACUMULADA), self::DELTA, 'El mayor vuelve a cero.');
    }

    /**
     * Un bien de otro dueño no se edita ni se borra ni se ve (404 o 422, pero nunca 200) y no cambia.
     *
     * @group bienes-de-uso
     * @test
     */
    public function test_un_bien_ajeno_no_se_toca()
    {
        $this->dar_extension_bienes();
        $this->mover_reloj('2027-02-01');

        /* Control positivo: un bien propio SI se lee (si no, los "no" de abajo pasarian por una ruta inexistente). */
        $propio = $this->crear_bien();

        $this->getJson('api/fixed-assets/'.$propio['id'])->assertStatus(200);

        $ajeno = $this->otro_duenio_con_rubro();

        $ajeno_id = DB::table('fixed_assets')->insertGetId([
            'user_id'                 => $ajeno['user']->id,
            'fixed_asset_category_id' => $ajeno['rubro_id'],
            'name'                    => 'Bien de otro dueño',
            'acquired_at'             => '2027-01-01',
            'origin_value'            => 100000,
            'useful_life_months'      => 12,
            'residual_value'          => 0,
            'method'                  => 'linear',
            'created_at'              => \Carbon\Carbon::now(),
            'updated_at'              => \Carbon\Carbon::now(),
        ]);

        $this->assertNotSame(200, $this->getJson('api/fixed-assets/'.$ajeno_id)->getStatusCode(), 'No se lee un bien ajeno.');
        $this->assertNotSame(200, $this->putJson('api/fixed-assets/'.$ajeno_id, $this->datos_de_bien(['name' => 'Pisado']))->getStatusCode(), 'No se edita un bien ajeno.');
        $this->assertNotSame(200, $this->deleteJson('api/fixed-assets/'.$ajeno_id)->getStatusCode(), 'No se borra un bien ajeno.');

        $fila = DB::table('fixed_assets')->where('id', $ajeno_id)->first();

        $this->assertNotNull($fila);
        $this->assertSame('Bien de otro dueño', $fila->name);
    }
}
