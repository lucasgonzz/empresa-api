<?php

namespace Tests\Feature\BienesDeUso;

use Illuminate\Support\Facades\DB;

/**
 * Bienes de uso (d2), CA6 - con la contabilidad activa, cada corrida de amortizacion genera UN asiento (amortizacion
 * del ejercicio contra amortizacion acumulada), idempotente, que nunca cae antes de la activacion.
 *
 * Escenario: contabilidad activada el 15/12/2026, antes del alta del bien (01/01/2027). Las cuentas de amortizacion
 * nacen la primera vez que se usan (plan §2.1-8): `1.2.02` (acumulada, activo) y la siguiente libre bajo `5.2`
 * (gasto).
 *
 * IMPORTANTE (PHP 7.4): el codigo tiene que correr en PHP 7.4 (ver RESTRICCIONES.md de la mision).
 */
class Asiento_de_amortizacion_Test extends BienesDeUsoTestCase
{
    /**
     * CA6: el comando de 2027-01 + procesar deja UN asiento vigente de la corrida, fechado el 31/01/2027, con
     * 20.000 al debe de "Amortizaciones de bienes de uso" y 20.000 al haber de "Amortizaciones acumuladas de bienes
     * de uso"; balancea y las cuentas nacieron con los codigos del plan.
     *
     * @group bienes-de-uso
     * @test
     */
    public function test_asiento_mensual()
    {
        $this->escenario_contable('2026-12-15', '2027-02-01');

        $bien = $this->crear_bien();

        $this->assertSame(0, $this->amortizar());
        $this->procesar();

        $corridas = $this->corridas_por_periodo();

        $this->assertArrayHasKey('2027-01', $corridas, 'Hay una corrida para enero.');

        $asiento = $this->asiento_vigente_de_corrida($corridas['2027-01']);

        $this->assertSame('2027-01-31', $this->dia($asiento->date), 'El asiento va al ultimo dia del mes amortizado.');

        $this->assert_lineas_por_nombre($asiento->id, [
            self::CUENTA_AMORT_GASTO     => [20000, 0],
            self::CUENTA_AMORT_ACUMULADA => [0, 20000],
        ], 'Asiento de amortizacion de enero');

        $lineas = $this->lineas_por_nombre($asiento->id);

        $this->assertSame('1.2.02', $lineas[self::CUENTA_AMORT_ACUMULADA]['code'], 'La acumulada nace en 1.2.02 (libre en el plan por defecto).');
        $this->assertStringStartsWith('5.2.', $lineas[self::CUENTA_AMORT_GASTO]['code'], 'El gasto nace bajo 5.2.');

        $acumulada = DB::table('accounting_accounts')->where('user_id', $this->usuario()->id)->where('name', self::CUENTA_AMORT_ACUMULADA)->first();
        $gasto = DB::table('accounting_accounts')->where('user_id', $this->usuario()->id)->where('name', self::CUENTA_AMORT_GASTO)->first();

        $this->assertSame('asset', $acumulada->type, 'La amortizacion acumulada es una cuenta de activo (saldo acreedor, resta del activo).');
        $this->assertSame('expense', $gasto->type);
        $this->assertSame(1, (int) $acumulada->is_postable);
        $this->assertSame(1, (int) $gasto->is_postable);

        $this->assertSame(1, DB::table('accounting_account_roles')->where('user_id', $this->usuario()->id)->where('role', 'accumulated_depreciation')->whereNull('reference_type')->count(), 'La cuenta general tiene su rol.');
        $this->assertSame(1, DB::table('accounting_account_roles')->where('user_id', $this->usuario()->id)->where('role', 'depreciation_expense')->whereNull('reference_type')->count());
    }

    /**
     * CA6: correr el comando y procesar otra vez deja el mismo UN asiento vigente y no genera contraasientos.
     *
     * @group bienes-de-uso
     * @test
     */
    public function test_idempotente()
    {
        $this->escenario_contable('2026-12-15', '2027-02-01');

        $this->crear_bien();

        $this->amortizar();
        $this->procesar();

        $corrida = $this->corridas_por_periodo()['2027-01'];

        $this->amortizar();
        $this->procesar();
        $this->procesar();

        $this->assertSame(1, $this->cantidad_de_asientos_vigentes('fixed_asset_depreciation_runs'), 'Sigue habiendo un asiento vigente.');
        $this->assertCount(1, $this->asientos_de('fixed_asset_depreciation_runs', $corrida), 'Y ningun contraasiento ni version nueva.');
    }

    /**
     * CA6: doce meses de amortizacion: el mayor de "Amortizaciones acumuladas" queda en -240.000 (acreedor) y el del
     * gasto en +240.000, con doce asientos vigentes (uno por mes).
     *
     * @group bienes-de-uso
     * @test
     */
    public function test_doce_meses_mayor()
    {
        $this->escenario_contable('2026-12-15', '2028-01-01');

        $this->crear_bien();

        $this->amortizar();
        $this->procesar();

        $this->assertSame(12, $this->cantidad_de_asientos_vigentes('fixed_asset_depreciation_runs'), 'Un asiento por mes.');

        $this->assertEqualsWithDelta(-240000, $this->delta_por_nombre(self::CUENTA_AMORT_ACUMULADA), self::DELTA, 'Mayor de amortizaciones acumuladas.');
        $this->assertEqualsWithDelta(240000, $this->delta_por_nombre(self::CUENTA_AMORT_GASTO), self::DELTA, 'Mayor del gasto de amortizacion.');

        $this->assertEqualsWithDelta(-240000, $this->delta('1.2.02'), self::DELTA, 'Y por codigo, 1.2.02.');
    }

    /**
     * CA6: una corrida anterior a la activacion de la contabilidad (bien con alta 01/10/2026, corrida de 2026-11)
     * crea sus cuotas pero NO genera asiento: la amortizacion previa va en los saldos iniciales.
     *
     * @group bienes-de-uso
     * @test
     */
    public function test_antes_de_activar_sin_asiento()
    {
        $this->escenario_contable('2026-12-15', '2026-12-20');

        $bien = $this->crear_bien(['name' => 'Torno viejo', 'acquired_at' => '2026-10-01']);

        $this->assertSame(0, $this->amortizar());
        $this->procesar();

        $this->assertSame(['2026-10', '2026-11'], $this->periodos_de($bien['id']), 'Las cuotas se crean igual.');

        $this->assertSame(0, DB::table('journal_entries')->where('user_id', $this->usuario()->id)->where('source_type', 'fixed_asset_depreciation_runs')->count(), 'Ningun asiento: son anteriores a la activacion.');

        $pendientes = $this->getJson('api/contabilidad/pendientes')->assertStatus(200)->json('models');

        foreach ($pendientes as $pendiente) {
            $this->assertNotSame('fixed_asset_depreciation_runs', $pendiente['source_type'], 'Saltear no es un error pendiente.');
        }
    }

    /**
     * CA6/CA13: el asiento figura en el diario con su origen ("fixed_asset_depreciation_runs" + id de la corrida).
     *
     * @group bienes-de-uso
     * @test
     */
    public function test_el_diario_lo_muestra_con_su_origen()
    {
        $this->escenario_contable('2026-12-15', '2027-02-01');

        $this->crear_bien();

        $this->amortizar();
        $this->procesar();

        $corrida = $this->corridas_por_periodo()['2027-01'];

        $diario = $this->getJson('api/contabilidad/diario?desde=2027-01-01&hasta=2027-01-31')->assertStatus(200)->json('models');

        $encontrado = false;

        foreach ($diario as $asiento) {

            if (isset($asiento['source_type']) && $asiento['source_type'] === 'fixed_asset_depreciation_runs' && (int) $asiento['source_id'] === $corrida) {
                $encontrado = true;
            }
        }

        $this->assertTrue($encontrado, 'El libro diario trae el asiento de la corrida con su origen.');
    }
}
