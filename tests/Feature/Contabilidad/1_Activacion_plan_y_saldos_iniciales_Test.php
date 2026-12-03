<?php

namespace Tests\Feature\Contabilidad;

use App\Models\Article;
use App\Models\Caja;
use App\Models\Cheque;
use App\Models\Client;
use App\Models\CreditAccount;
use App\Models\Provider;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Contabilidad (b1) - activacion, plan de cuentas por defecto, asiento de saldos iniciales y marca
 * de agua.
 *
 * Cubre CA1 (se siembran las 35 cuentas del plan mas la subcuenta automatica de la caja, sus roles y
 * el asiento "Saldos iniciales" n.º 1; pedirlo dos veces no duplica nada) y CA2 (un documento anterior
 * a la activacion no genera asientos, ni siquiera si se edita despues).
 *
 * El caso de CA1 usa un DUEÑO NUEVO creado dentro del test (sin los datos del fixture), para que los
 * importes sean exactos.
 *
 * IMPORTANTE (PHP 7.4): el codigo tiene que correr en PHP 7.4 (ver RESTRICCIONES.md de la mision).
 */
class Activacion_plan_y_saldos_iniciales_Test extends ContabilidadTestCase
{
    /**
     * Los 35 codigos del plan por defecto (§2.3 del plan) con su nombre y si son imputables.
     *
     * @var array
     */
    protected $plan_por_defecto = [
        '1'         => ['Activo', 0],
        '1.1'       => ['Activo corriente', 0],
        '1.1.01'    => ['Caja y bancos', 0],
        '1.1.01.01' => ['Caja', 1],
        '1.1.02'    => ['Valores a depositar', 1],
        '1.1.03'    => ['Deudores por ventas', 1],
        '1.1.04'    => ['Cobros a acreditar (tarjetas y billeteras)', 1],
        '1.1.05'    => ['Créditos fiscales', 0],
        '1.1.05.01' => ['IVA crédito fiscal', 1],
        '1.1.05.02' => ['Percepciones de IVA sufridas', 1],
        '1.1.05.03' => ['Percepciones de IIBB sufridas', 1],
        '1.1.05.04' => ['Retenciones sufridas', 1],
        '1.1.06'    => ['Bienes de cambio', 0],
        '1.1.06.01' => ['Mercaderías', 1],
        '1.2'       => ['Activo no corriente', 0],
        '1.2.01'    => ['Bienes de uso', 1],
        '2'         => ['Pasivo', 0],
        '2.1'       => ['Pasivo corriente', 0],
        '2.1.01'    => ['Proveedores', 1],
        '2.1.02'    => ['Cheques diferidos a pagar', 1],
        '2.1.03'    => ['IVA débito fiscal', 1],
        '2.1.04'    => ['Movimientos de caja a imputar', 1],
        '3'         => ['Patrimonio neto', 0],
        '3.1'       => ['Capital', 1],
        '3.2'       => ['Resultados no asignados', 1],
        '3.3'       => ['Resultado del ejercicio', 1],
        '4'         => ['Ingresos', 0],
        '4.1'       => ['Ventas', 1],
        '4.2'       => ['Otros ingresos', 1],
        '5'         => ['Egresos', 0],
        '5.1'       => ['Costo de mercaderías vendidas', 1],
        '5.2'       => ['Gastos', 0],
        '5.2.01'    => ['Gastos generales', 1],
        '5.3'       => ['Comisiones de vendedores', 1],
        '5.4'       => ['Diferencias de redondeo', 1],
    ];

    /**
     * Los 20 roles sin referencia y la cuenta (por codigo) a la que apuntan por defecto.
     *
     * @var array
     */
    protected $roles_por_defecto = [
        'cash'                        => '1.1.01.01',
        'checks_to_deposit'           => '1.1.02',
        'receivables'                 => '1.1.03',
        'collections_in_transit'      => '1.1.04',
        'vat_input'                   => '1.1.05.01',
        'vat_perceptions'             => '1.1.05.02',
        'iibb_perceptions'            => '1.1.05.03',
        'withholdings_suffered'       => '1.1.05.04',
        'inventory'                   => '1.1.06.01',
        'payables'                    => '2.1.01',
        'checks_payable'              => '2.1.02',
        'vat_output'                  => '2.1.03',
        'cash_to_classify'            => '2.1.04',
        'capital'                     => '3.1',
        'current_account_adjustments' => '3.2',
        'sales'                       => '4.1',
        'cogs'                        => '5.1',
        'expenses'                    => '5.2.01',
        'sales_commissions'           => '5.3',
        'rounding_difference'         => '5.4',
    ];

    /**
     * Arma un dueño NUEVO con: caja "Mostrador" con saldo 2.000, un cliente con saldo de cuenta
     * corriente 5.000, un proveedor con saldo 3.000, un cheque recibido en cartera de 400 y un
     * articulo con stock 10 y costo 100.
     *
     * @return \App\Models\User
     */
    protected function crear_duenio_con_datos()
    {
        $duenio = User::create([
            'name'         => 'Comercio contable '.uniqid(),
            'company_name' => 'Comercio contable',
            'email'        => 'contabilidad-'.uniqid().'@test.local',
            'password'     => bcrypt('x'),
        ]);

        Caja::create(['name' => 'Mostrador', 'num' => (int) Caja::max('num') + 1, 'user_id' => $duenio->id, 'saldo' => 2000, 'moneda_id' => 1]);

        $cliente = Client::create(['name' => 'Cliente con deuda', 'user_id' => $duenio->id]);
        CreditAccount::create(['model_name' => 'client', 'model_id' => $cliente->id, 'moneda_id' => 1, 'user_id' => $duenio->id, 'saldo' => 5000]);

        $proveedor = Provider::create(['name' => 'Proveedor con deuda', 'user_id' => $duenio->id, 'status' => 'active']);
        CreditAccount::create(['model_name' => 'provider', 'model_id' => $proveedor->id, 'moneda_id' => 1, 'user_id' => $duenio->id, 'saldo' => 3000]);

        Cheque::create([
            'numero'        => 'SALDO-1',
            'banco'         => 'Banco Nación',
            'amount'        => 400,
            'fecha_emision' => '2030-05-20',
            'fecha_pago'    => '2030-06-20',
            'tipo'          => 'recibido',
            'user_id'       => $duenio->id,
            'client_id'     => $cliente->id,
            'estado_manual' => null,
        ]);

        Article::create(['name' => 'zz Articulo con stock inicial', 'user_id' => $duenio->id, 'cost' => 100, 'stock' => 10]);

        return $duenio;
    }

    /**
     * CA1: al activar se siembra el plan (35 cuentas + la subcuenta de la caja = 36), con sus
     * roles, y se graba el asiento "Saldos iniciales" n.º 1 que balancea contra Capital.
     *
     * @group contabilidad
     * @test
     */
    public function test_activar_siembra_plan_y_saldos_iniciales()
    {
        $duenio = $this->crear_duenio_con_datos();

        $this->dar_extension_contabilidad($duenio);

        $this->actuar_como($duenio);

        $this->getJson('api/contabilidad/cuentas')->assertStatus(200);

        /* Plan: 36 cuentas del dueño (35 + la subcuenta de la caja Mostrador). */
        $cuentas = DB::table('accounting_accounts')->where('user_id', $duenio->id)->get()->keyBy('code');

        $this->assertCount(36, $cuentas, 'El plan por defecto son 35 cuentas mas la subcuenta automatica de la caja.');

        foreach ($this->plan_por_defecto as $codigo => $datos) {

            $this->assertTrue(isset($cuentas[$codigo]), 'Falta la cuenta '.$codigo);
            $this->assertEquals($datos[0], $cuentas[$codigo]->name, 'Nombre de la cuenta '.$codigo);
            $this->assertEquals($datos[1], (int) $cuentas[$codigo]->is_postable, 'Imputable de la cuenta '.$codigo);
        }

        /* 12 padres no imputables + 23 imputables + la subcuenta (imputable). */
        $this->assertEquals(12, $cuentas->where('is_postable', 0)->count(), 'Padres no imputables.');
        $this->assertEquals(24, $cuentas->where('is_postable', 1)->count(), 'Cuentas imputables.');

        /* La subcuenta de la caja cuelga de "Caja y bancos" y se llama como la caja. */
        $this->assertTrue(isset($cuentas['1.1.01.02']), 'Falta la subcuenta 1.1.01.02.');
        $this->assertEquals('Mostrador', $cuentas['1.1.01.02']->name);
        $this->assertEquals($cuentas['1.1.01']->id, $cuentas['1.1.01.02']->parent_id, 'La subcuenta cuelga de 1.1.01 Caja y bancos.');

        /* Roles: cada rol apunta a su cuenta por defecto. */
        $roles = DB::table('accounting_account_roles')->where('user_id', $duenio->id)->whereNull('reference_type')->get()->keyBy('role');

        foreach ($this->roles_por_defecto as $rol => $codigo) {

            $this->assertTrue(isset($roles[$rol]), 'Falta el rol '.$rol);
            $this->assertEquals($cuentas[$codigo]->id, $roles[$rol]->accounting_account_id, 'El rol '.$rol.' tiene que apuntar a '.$codigo);
        }

        /* El rol de la caja Mostrador (con referencia) apunta a su subcuenta. */
        $caja = Caja::where('user_id', $duenio->id)->where('name', 'Mostrador')->first();

        $rol_caja = DB::table('accounting_account_roles')
            ->where('user_id', $duenio->id)
            ->where('role', 'cash')
            ->where('reference_type', 'caja')
            ->where('reference_id', $caja->id)
            ->first();

        $this->assertNotNull($rol_caja, 'Falta el rol cash con referencia a la caja Mostrador.');
        $this->assertEquals($cuentas['1.1.01.02']->id, $rol_caja->accounting_account_id);

        /* Asiento "Saldos iniciales": n.º 1, balanceado, con las lineas del plan. */
        $asientos = DB::table('journal_entries')->where('user_id', $duenio->id)->get();

        $this->assertCount(1, $asientos, 'La activacion graba un unico asiento: el de saldos iniciales.');
        $this->assertEquals(1, (int) $asientos[0]->num, 'El asiento de saldos iniciales es el numero 1.');
        $this->assertEquals('Saldos iniciales', $asientos[0]->description);

        $this->assert_lineas($asientos[0]->id, [
            '1.1.01.02' => [2000, 0],
            '1.1.03'    => [5000, 0],
            '1.1.02'    => [400, 0],
            '1.1.06.01' => [1000, 0],
            '2.1.01'    => [0, 3000],
            '3.1'       => [0, 5400],
        ], 'Saldos iniciales');

        $this->assert_balancea($asientos[0]->id);

        /* La configuracion del dueño queda creada con su fecha de arranque. */
        $this->assertEquals(1, DB::table('accounting_settings')->where('user_id', $duenio->id)->count());
    }

    /**
     * CA1: pedir el plan dos veces (o activar de nuevo) no duplica cuentas, roles ni asientos.
     *
     * @group contabilidad
     * @test
     */
    public function test_sembrar_dos_veces_no_duplica()
    {
        $duenio = $this->crear_duenio_con_datos();

        $this->dar_extension_contabilidad($duenio);

        $this->actuar_como($duenio);

        $this->getJson('api/contabilidad/cuentas')->assertStatus(200);

        $cuentas_1 = DB::table('accounting_accounts')->where('user_id', $duenio->id)->count();
        $roles_1 = DB::table('accounting_account_roles')->where('user_id', $duenio->id)->count();
        $asientos_1 = DB::table('journal_entries')->where('user_id', $duenio->id)->count();
        $configuraciones_1 = DB::table('accounting_settings')->where('user_id', $duenio->id)->count();

        $this->getJson('api/contabilidad/cuentas')->assertStatus(200);
        $this->getJson('api/contabilidad/roles')->assertStatus(200);
        $this->getJson('api/contabilidad/configuracion')->assertStatus(200);

        $this->assertEquals(36, $cuentas_1, 'Precondicion: la primera vez se sembraron 36 cuentas.');
        $this->assertEquals($cuentas_1, DB::table('accounting_accounts')->where('user_id', $duenio->id)->count(), 'No se duplican las cuentas.');
        $this->assertEquals($roles_1, DB::table('accounting_account_roles')->where('user_id', $duenio->id)->count(), 'No se duplican los roles.');
        $this->assertEquals($asientos_1, DB::table('journal_entries')->where('user_id', $duenio->id)->count(), 'No se duplica el asiento de saldos iniciales.');
        $this->assertEquals($configuraciones_1, DB::table('accounting_settings')->where('user_id', $duenio->id)->count(), 'No se duplica la configuracion.');
    }

    /**
     * CA2: una venta existente antes de activar (id por debajo de la marca de agua) y editada despues
     * no genera asientos; una venta posterior a la activacion si (es el control para que el cero no sea vacio). Una
     * factura emitida despues para esa venta anterior tampoco.
     *
     * @group contabilidad
     * @test
     */
    public function test_documento_previo_a_la_activacion_no_genera_asiento()
    {
        $articulo = $this->articulo_con_costo('zz Articulo marca de agua', 600);

        /* Venta anterior a la activacion (el dueño todavia no tiene la extension). */
        $this->quitar_extension_contabilidad();

        $previa = $this->venta_a_cuenta_corriente($articulo, 1, 1210);

        $this->activar_contabilidad();

        /* La marca de agua de ventas cubre el id de la venta previa. */
        $marcas = json_decode((string) DB::table('accounting_settings')->where('user_id', $this->usuario()->id)->value('watermarks'), true);

        $this->assertIsArray($marcas, 'La configuracion guarda las marcas de agua como json.');
        $this->assertArrayHasKey('sales', $marcas);
        $this->assertGreaterThanOrEqual($previa->id, (int) $marcas['sales'], 'La marca de agua de ventas tiene que cubrir la venta previa.');

        /* Control: una venta posterior a la activacion SI genera su asiento. */
        $posterior = $this->venta_a_cuenta_corriente($articulo, 1, 1210);

        /* La previa se edita despues de activar y se le emite una factura. */
        $this->editar_venta_de_una_linea($previa, $articulo, 2, 1210)->assertStatus(200);

        $ticket = $this->facturar_venta($previa, 420);

        $this->procesar();

        $this->assertCount(0, $this->asientos_de('sales', $previa->id), 'Una venta anterior a la activacion no se re-asienta aunque se edite.');
        $this->assertCount(0, $this->asientos_de('afip_tickets', $ticket->id), 'La factura de una venta anterior a la activacion no genera asiento.');
        $this->assertCount(1, $this->activos_de('sales', $posterior->id), 'Control: la venta posterior a la activacion si tiene su asiento.');
    }
}
