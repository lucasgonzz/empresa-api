<?php

namespace Tests\Feature\BienesDeUso;

use Illuminate\Support\Facades\DB;

/**
 * Bienes de uso (d2), CA7 y CA8 - cuentas propias por rubro (la camioneta de "Rodados" amortiza contra sus cuentas
 * y el freezer contra las generales), validacion de las cuentas, nombre del rubro en "A que cuenta va cada
 * operacion" y frecuencia anual de los asientos.
 *
 * IMPORTANTE (PHP 7.4): el codigo tiene que correr en PHP 7.4 (ver RESTRICCIONES.md de la mision).
 */
class Cuentas_por_rubro_y_frecuencia_anual_Test extends BienesDeUsoTestCase
{
    /** Mensaje del 422 por una cuenta que no sirve. */
    const MENSAJE_CUENTA = 'Elegí una cuenta imputable del plan de cuentas.';

    /**
     * Crea una cuenta del plan del dueño por el endpoint real y devuelve su id.
     *
     * @param string $codigo
     * @param string $nombre
     * @param string $tipo  'asset' | 'expense'...
     * @param string $codigo_del_padre
     * @return int
     */
    protected function crear_cuenta($codigo, $nombre, $tipo, $codigo_del_padre)
    {
        $respuesta = $this->postJson('api/contabilidad/cuentas', [
            'code'        => $codigo,
            'name'        => $nombre,
            'type'        => $tipo,
            'parent_id'   => $this->cuenta_id($codigo_del_padre),
            'is_postable' => 1,
            'is_active'   => 1,
        ]);

        $respuesta->assertStatus(201);

        return (int) $respuesta->json('model.id');
    }

    /**
     * Arma el escenario de CA7: contabilidad (activada el 15/12/2026), tres cuentas propias de "Rodados" asignadas
     * al rubro por el endpoint y un freezer (Maquinarias) y una camioneta (Rodados) de alta 01/01/2027.
     *
     * @return array  ['rubro_id', 'cuentas' => [bien, acumulada, gasto], 'freezer', 'camioneta']
     */
    protected function escenario_de_rodados()
    {
        $this->escenario_contable('2026-12-15', '2027-02-01');

        $rodados = $this->rubro_id('Rodados');

        $cuentas = [
            'bien'      => $this->crear_cuenta('1.2.03', 'Rodados', 'asset', '1.2'),
            'acumulada' => $this->crear_cuenta('1.2.04', 'Amort. acum. rodados', 'asset', '1.2'),
            'gasto'     => $this->crear_cuenta('5.2.90', 'Amort. rodados', 'expense', '5.2'),
        ];

        $this->putJson('api/fixed-assets/categories/'.$rodados, [
            'name'                     => 'Rodados',
            'default_useful_life_months' => 60,
            'asset_account_id'         => $cuentas['bien'],
            'accumulated_account_id'   => $cuentas['acumulada'],
            'expense_account_id'       => $cuentas['gasto'],
        ])->assertStatus(200);

        $freezer = $this->crear_bien();
        $camioneta = $this->crear_bien([
            'name'                    => 'Camioneta de reparto',
            'identification'          => 'AB123CD',
            'fixed_asset_category_id' => $rodados,
            'origin_value'            => 2400000,
        ]);

        return ['rubro_id' => $rodados, 'cuentas' => $cuentas, 'freezer' => $freezer, 'camioneta' => $camioneta];
    }

    /**
     * CA7: el PUT del rubro guarda sus tres cuentas como filas de rol con referencia `('fixed_asset_category',
     * rubro)`; el asiento de enero tiene cuatro renglones: el rubro "Rodados" contra sus cuentas y el freezer contra
     * las generales.
     *
     * @group bienes-de-uso
     * @test
     */
    public function test_cuentas_por_rubro()
    {

        $escenario = $this->escenario_de_rodados();

        $duenio = $this->usuario()->id;

        $esperadas = [
            'fixed_assets'             => $escenario['cuentas']['bien'],
            'accumulated_depreciation' => $escenario['cuentas']['acumulada'],
            'depreciation_expense'     => $escenario['cuentas']['gasto'],
        ];

        foreach ($esperadas as $rol => $cuenta_id) {

            $fila = DB::table('accounting_account_roles')
                ->where('user_id', $duenio)
                ->where('role', $rol)
                ->where('reference_type', 'fixed_asset_category')
                ->where('reference_id', $escenario['rubro_id'])
                ->first();

            $this->assertNotNull($fila, 'El rubro tiene su fila de rol '.$rol.'.');
            $this->assertSame($cuenta_id, (int) $fila->accounting_account_id, 'La cuenta del rol '.$rol.' es la elegida para el rubro.');
        }

        $this->amortizar();
        $this->procesar();

        $asiento = $this->asiento_vigente_de_corrida($this->corridas_por_periodo()['2027-01']);

        $this->assert_lineas_por_nombre($asiento->id, [
            'Amort. rodados'                 => [40000, 0],
            self::CUENTA_AMORT_GASTO         => [20000, 0],
            'Amort. acum. rodados'           => [0, 40000],
            self::CUENTA_AMORT_ACUMULADA     => [0, 20000],
        ], 'Asiento de enero con cuentas por rubro');

        $this->assertCount(4, DB::table('journal_entry_lines')->where('journal_entry_id', $asiento->id)->get(), 'Cuatro renglones: dos por rubro.');
    }

    /**
     * CA7: una cuenta no imputable (un padre del plan) o de otro dueño es 422 con el texto exacto y no guarda ni
     * una fila de rol.
     *
     * @group bienes-de-uso
     * @test
     */
    public function test_cuenta_invalida()
    {
        $this->escenario_contable('2026-12-15', '2027-02-01');

        $rodados = $this->rubro_id('Rodados');

        $duenio = $this->usuario()->id;

        $filas_antes = DB::table('accounting_account_roles')->where('user_id', $duenio)->where('reference_type', 'fixed_asset_category')->count();

        /* Una cuenta padre ("1.2 Activo no corriente") no es imputable. */
        $padre = $this->cuenta_id('1.2');

        $this->assertNotNull($padre, 'Precondicion: existe la cuenta 1.2.');
        $this->assertSame(0, (int) DB::table('accounting_accounts')->where('id', $padre)->value('is_postable'), 'Precondicion: 1.2 no es imputable.');

        $no_imputable = $this->putJson('api/fixed-assets/categories/'.$rodados, [
            'name'                       => 'Rodados',
            'default_useful_life_months' => 60,
            'asset_account_id'           => $padre,
        ]);

        $no_imputable->assertStatus(422);
        $this->assertSame(self::MENSAJE_CUENTA, $no_imputable->json('message'));

        /* Una cuenta de otro dueño. */
        $ajeno = $this->otro_duenio_con_rubro();

        $cuenta_ajena = DB::table('accounting_accounts')->insertGetId([
            'user_id'     => $ajeno['user']->id,
            'code'        => '1.2.77',
            'name'        => 'Cuenta de otro dueño',
            'type'        => 'asset',
            'parent_id'   => null,
            'is_postable' => 1,
            'is_active'   => 1,
            'is_system'   => 0,
            'created_at'  => \Carbon\Carbon::now(),
            'updated_at'  => \Carbon\Carbon::now(),
        ]);

        $de_otro = $this->putJson('api/fixed-assets/categories/'.$rodados, [
            'name'                       => 'Rodados',
            'default_useful_life_months' => 60,
            'accumulated_account_id'     => $cuenta_ajena,
        ]);

        $de_otro->assertStatus(422);
        $this->assertSame(self::MENSAJE_CUENTA, $de_otro->json('message'));

        $filas_despues = DB::table('accounting_account_roles')->where('user_id', $duenio)->where('reference_type', 'fixed_asset_category')->count();

        $this->assertSame($filas_antes, $filas_despues, 'Los 422 no guardan filas de rol.');
    }

    /**
     * CA7: "A que cuenta va cada operacion" (`GET contabilidad/roles`) muestra el nombre del rubro ("Rodados") en las
     * filas de sus tres roles.
     *
     * @group bienes-de-uso
     * @test
     */
    public function test_roles_con_nombre_de_rubro()
    {

        $escenario = $this->escenario_de_rodados();

        $this->amortizar();
        $this->procesar();

        $modelos = $this->getJson('api/contabilidad/roles')->assertStatus(200)->json('models');

        $encontrados = [];

        foreach ($modelos as $fila) {

            if (isset($fila['reference_type']) && $fila['reference_type'] === 'fixed_asset_category' && (int) $fila['reference_id'] === $escenario['rubro_id']) {
                $encontrados[$fila['role']] = $fila['reference_name'];
            }
        }

        ksort($encontrados);

        $this->assertEquals(
            ['accumulated_depreciation' => 'Rodados', 'depreciation_expense' => 'Rodados', 'fixed_assets' => 'Rodados'],
            $encontrados,
            'Las tres filas del rubro llevan reference_name = "Rodados".'
        );
    }

    /**
     * CA8: con frecuencia anual, once meses de comandos (2027-01 a 2027-11) no generan ningun asiento; con hoy
     * 01/01/2028 el comando de 2027-12 + procesar genera UN asiento fechado el 31/12/2027 por 240.000. Volver a
     * `monthly` no mueve las cuotas ya hechas.
     *
     * @group bienes-de-uso
     * @test
     */
    public function test_frecuencia_anual()
    {
        $this->escenario_contable('2026-12-15', '2027-02-01');

        $bien = $this->crear_bien();

        $configuracion = $this->getJson('api/fixed-assets/settings')->assertStatus(200);

        $this->assertSame('monthly', $configuracion->json('model.frequency'), 'Por defecto los asientos son mensuales.');

        $this->putJson('api/fixed-assets/settings', ['frequency' => 'annual'])->assertStatus(200);

        $this->assertSame('annual', $this->getJson('api/fixed-assets/settings')->json('model.frequency'));
        $this->assertSame('annual', DB::table('users')->where('id', $this->usuario()->id)->value('fixed_asset_entry_frequency'));

        /* Enero a noviembre: el comando corre el 1 de cada mes siguiente y no hay asientos. */
        for ($mes = 2; $mes <= 12; $mes++) {

            $this->mover_reloj('2027-'.str_pad((string) $mes, 2, '0', STR_PAD_LEFT).'-01');

            $this->assertSame(0, $this->amortizar());
            $this->procesar();
        }

        $this->assertCount(11, $this->cuotas_de($bien['id']), 'Once cuotas de enero a noviembre.');
        $this->assertSame(0, $this->cantidad_de_asientos_vigentes('fixed_asset_depreciation_runs'), 'Con frecuencia anual no hay asientos hasta el cierre del ejercicio.');

        /* Diciembre: el ejercicio se cierra y sale UN asiento por todo el año. */
        $this->mover_reloj('2028-01-01');

        $this->assertSame(0, $this->amortizar());
        $this->procesar();

        $this->assertCount(12, $this->cuotas_de($bien['id']));

        $activos = DB::table('journal_entries')
            ->where('user_id', $this->usuario()->id)
            ->where('source_type', 'fixed_asset_depreciation_runs')
            ->where('status', 'active')
            ->get();

        $this->assertCount(1, $activos, 'Un unico asiento anual.');
        $this->assertSame('2027-12-31', $this->dia($activos[0]->date));

        $this->assert_lineas_por_nombre($activos[0]->id, [
            self::CUENTA_AMORT_GASTO     => [240000, 0],
            self::CUENTA_AMORT_ACUMULADA => [0, 240000],
        ], 'Asiento anual');

        /* Volver a mensual no reacomoda lo hecho. */
        $antes = DB::table('fixed_asset_depreciations')->where('fixed_asset_id', $bien['id'])->orderBy('period')->pluck('fixed_asset_depreciation_run_id', 'period')->all();

        $this->putJson('api/fixed-assets/settings', ['frequency' => 'monthly'])->assertStatus(200);

        $this->procesar();

        $despues = DB::table('fixed_asset_depreciations')->where('fixed_asset_id', $bien['id'])->orderBy('period')->pluck('fixed_asset_depreciation_run_id', 'period')->all();

        $this->assertEquals($antes, $despues, 'Las cuotas ya hechas siguen en su corrida.');
        $this->assertSame(1, $this->cantidad_de_asientos_vigentes('fixed_asset_depreciation_runs'), 'Y el asiento anual sigue siendo uno.');
    }
}
