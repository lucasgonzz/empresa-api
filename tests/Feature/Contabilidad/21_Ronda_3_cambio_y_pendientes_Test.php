<?php

namespace Tests\Feature\Contabilidad;

use App\Models\CreditAccount;
use App\Models\CurrentAcount;
use App\Models\ProviderOrder;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Contabilidad (b1), ronda 3 de revision: diferencias de cambio en las cuentas corrientes en moneda
 * extranjera (Deudores y Proveedores se cancelan al valor promedio en pesos de la deuda viva y la
 * diferencia contra lo que entro o salio de caja va a "Diferencias de cambio") y eventos con error
 * (un renglon por documento, sin reencolar lo que no cambio, con purga de duplicados y cotizacion al
 * activar).
 *
 * IMPORTANTE (PHP 7.4): el codigo tiene que correr en PHP 7.4 (ver RESTRICCIONES.md de la mision).
 */
class Ronda_3_cambio_y_pendientes_Test extends ContabilidadTestCase
{
    /**
     * Cliente con cuenta corriente en dolares y una venta de u$s100 a 1.000 ($100.000) ya asentada.
     *
     * @return array  [cliente, cuenta en dolares, caja]
     */
    protected function venta_en_dolares_a_cuenta()
    {
        $this->activar_contabilidad();

        $caja = $this->crear_caja_abierta('Mostrador');
        $articulo = $this->articulo_con_costo('zz Articulo cambio '.uniqid(), 0);
        $cliente = $this->crear_cliente_cc('zz Cliente cambio '.uniqid());

        $cuenta = CreditAccount::create([
            'model_name' => 'client', 'model_id' => $cliente->id, 'moneda_id' => 2, 'user_id' => $this->usuario()->id, 'saldo' => 0,
        ]);

        $venta = $this->venta_a_cuenta_corriente($articulo, 1, 100, $cliente);

        DB::table('sales')->where('id', $venta->id)->update(['moneda_id' => 2, 'valor_dolar' => 1000]);
        DB::table('current_acounts')->where('sale_id', $venta->id)->update(['credit_account_id' => $cuenta->id, 'moneda_id' => 2]);

        $this->procesar();

        return [$cliente, $cuenta, $caja];
    }

    /**
     * Cobro de una cuenta en dolares pagado con pesos a una cotizacion dada.
     *
     * @param \App\Models\Client $cliente
     * @param \App\Models\CreditAccount $cuenta
     * @param \App\Models\Caja $caja
     * @param float $dolares
     * @param float $cotizacion
     * @return void
     */
    protected function cobrar_en_pesos($cliente, $cuenta, $caja, $dolares, $cotizacion)
    {
        $cobro = CurrentAcount::create([
            'detalle' => 'Cobro', 'haber' => $dolares, 'status' => 'pago_from_client', 'client_id' => $cliente->id,
            'user_id' => $this->usuario()->id, 'credit_account_id' => $cuenta->id, 'moneda_id' => 2,
        ]);

        DB::table('current_acount_current_acount_payment_method')->insert([
            'current_acount_id'                => $cobro->id,
            'current_acount_payment_method_id' => $this->metodo_de_pago('Efectivo')->id,
            'amount'                           => $dolares * $cotizacion,
            'amount_cotizado'                  => $dolares,
            'cotizacion'                       => $cotizacion,
            'moneda_id'                        => 1,
            'caja_id'                          => $caja->id,
        ]);

        $this->procesar();
    }

    /**
     * Venta u$s100 a 1.000 y cobro de u$s100 con $120.000: Caja D 120.000, Deudores H 100.000 y
     * Diferencias de cambio H 20.000. Deudores cierra en 0.
     *
     * @group contabilidad
     * @test
     */
    public function test_cobro_con_ganancia_de_cambio()
    {
        list($cliente, $cuenta, $caja) = $this->venta_en_dolares_a_cuenta();

        $this->cobrar_en_pesos($cliente, $cuenta, $caja, 100, 1200);

        $this->assertEqualsWithDelta(0, $this->delta('1.1.03'), self::DELTA, 'Deudores cierra en 0');
        $this->assertEqualsWithDelta(120000, $this->delta_por_nombre('Mostrador'), self::DELTA, 'Caja');
        $this->assertEqualsWithDelta(-20000, $this->delta_por_nombre('Diferencias de cambio'), self::DELTA, 'Ganancia al haber');
    }

    /**
     * Cobro parcial de u$s50 a 1.200: Deudores baja 50.000 (queda la mitad de la deuda a 1.000), la
     * diferencia es 10.000.
     *
     * @group contabilidad
     * @test
     */
    public function test_cobro_parcial_a_valor_promedio()
    {
        list($cliente, $cuenta, $caja) = $this->venta_en_dolares_a_cuenta();

        $this->cobrar_en_pesos($cliente, $cuenta, $caja, 50, 1200);

        $this->assertEqualsWithDelta(50000, $this->delta('1.1.03'), self::DELTA, 'Quedan u$s50 a 1.000');
        $this->assertEqualsWithDelta(60000, $this->delta_por_nombre('Mostrador'), self::DELTA, 'Caja');
        $this->assertEqualsWithDelta(-10000, $this->delta_por_nombre('Diferencias de cambio'), self::DELTA, 'Ganancia al haber');
    }

    /**
     * Cobro a una cotizacion menor que la de la venta: la diferencia es una perdida (al debe).
     *
     * @group contabilidad
     * @test
     */
    public function test_cobro_con_perdida_de_cambio()
    {
        list($cliente, $cuenta, $caja) = $this->venta_en_dolares_a_cuenta();

        $this->cobrar_en_pesos($cliente, $cuenta, $caja, 100, 900);

        $this->assertEqualsWithDelta(0, $this->delta('1.1.03'), self::DELTA, 'Deudores cierra en 0');
        $this->assertEqualsWithDelta(90000, $this->delta_por_nombre('Mostrador'), self::DELTA, 'Caja');
        $this->assertEqualsWithDelta(10000, $this->delta_por_nombre('Diferencias de cambio'), self::DELTA, 'Perdida al debe');
    }

    /**
     * Proveedores: compra de u$s100 a 1.000 y pago de u$s100 con $90.000: Proveedores cierra en 0 y
     * la diferencia (ganancia) va al haber.
     *
     * @group contabilidad
     * @test
     */
    public function test_pago_a_proveedor_con_ganancia_de_cambio()
    {
        $this->activar_contabilidad();

        $caja = $this->crear_caja_abierta('Banco Nación');
        $proveedor = $this->crear_proveedor_cc('zz Proveedor cambio');

        DB::table('dolar_cotizacion_registros')->insert([
            'user_id' => $this->usuario()->id, 'origen' => 'manual', 'disparo' => 'manual', 'valor_dolar' => 1000,
            'created_at' => '2030-05-30 09:00:00', 'updated_at' => '2030-05-30 09:00:00',
        ]);

        $cuenta = CreditAccount::create([
            'model_name' => 'provider', 'model_id' => $proveedor->id, 'moneda_id' => 2, 'user_id' => $this->usuario()->id, 'saldo' => 0,
        ]);

        $compra = ProviderOrder::create([
            'user_id' => $this->usuario()->id, 'provider_id' => $proveedor->id, 'total' => 100, 'moneda_id' => 2,
            'generate_current_acount' => 1, 'num' => 99101,
        ]);

        CurrentAcount::create([
            'detalle' => 'Compra', 'debe' => 100, 'status' => 'sin_pagar', 'provider_id' => $proveedor->id, 'provider_order_id' => $compra->id,
            'user_id' => $this->usuario()->id, 'credit_account_id' => $cuenta->id, 'moneda_id' => 2,
        ]);

        $this->procesar();

        $pago = CurrentAcount::create([
            'detalle' => 'Pago', 'haber' => 100, 'status' => 'pago_from_client', 'provider_id' => $proveedor->id,
            'user_id' => $this->usuario()->id, 'credit_account_id' => $cuenta->id, 'moneda_id' => 2,
        ]);

        DB::table('current_acount_current_acount_payment_method')->insert([
            'current_acount_id' => $pago->id, 'current_acount_payment_method_id' => $this->metodo_de_pago('Transferencia')->id,
            'amount' => 90000, 'amount_cotizado' => 100, 'cotizacion' => 900, 'moneda_id' => 1, 'caja_id' => $caja->id,
        ]);

        $this->procesar();

        $this->assertEqualsWithDelta(0, $this->delta('2.1.01'), self::DELTA, 'Proveedores cierra en 0');
        $this->assertEqualsWithDelta(-90000, $this->delta_por_nombre('Banco Nación'), self::DELTA, 'Caja');
        $this->assertEqualsWithDelta(-10000, $this->delta_por_nombre('Diferencias de cambio'), self::DELTA, 'Ganancia al haber');
    }

    /**
     * Siete noches con un documento en dolares sin cotizacion: un solo renglon en Pendientes y un solo
     * evento vivo (la conciliacion no reencola lo que no cambio).
     *
     * @group contabilidad
     * @test
     */
    public function test_un_documento_sin_cotizar_no_se_repite_cada_noche()
    {
        $this->activar_contabilidad();

        DB::table('dolar_cotizacion_registros')->where('user_id', $this->usuario()->id)->delete();

        $articulo = $this->articulo_con_costo('zz Articulo sin cotizar', 0);
        $venta = $this->venta_a_cuenta_corriente($articulo, 1, 100);

        DB::table('sales')->where('id', $venta->id)->update(['moneda_id' => 2, 'valor_dolar' => null]);

        for ($noche = 0; $noche < 7; $noche++) {
            $this->conciliar('2030-06-01');
        }

        $eventos = DB::table('accounting_events')->where('source_type', 'sales')->where('source_id', $venta->id)->count();

        $this->assertEquals(1, $eventos, 'Un solo evento del documento.');

        $renglones = 0;

        foreach ($this->getJson('api/contabilidad/pendientes')->assertStatus(200)->json('models') as $pendiente) {
            if ($pendiente['source_type'] === 'sales' && (int) $pendiente['source_id'] === (int) $venta->id) {
                $renglones++;
            }
        }

        $this->assertEquals(1, $renglones, 'Un solo renglon en Pendientes.');
    }

    /**
     * Pendientes muestra el ultimo error de cada documento y la purga borra los errores duplicados mas
     * viejos del mismo documento.
     *
     * @group contabilidad
     * @test
     */
    public function test_pendientes_un_renglon_por_documento_y_la_purga_borra_duplicados()
    {
        $this->activar_contabilidad();

        $ahora = Carbon::now()->format('Y-m-d H:i:s');
        $base = ['user_id' => $this->usuario()->id, 'source_type' => 'sales', 'source_id' => 920001, 'reason' => 'reconcile', 'attempts' => 5, 'created_at' => $ahora, 'updated_at' => $ahora];

        $viejo = DB::table('accounting_events')->insertGetId(array_merge($base, ['error' => 'Error viejo']));
        $nuevo = DB::table('accounting_events')->insertGetId(array_merge($base, ['error' => 'Error nuevo']));

        $renglones = [];

        foreach ($this->getJson('api/contabilidad/pendientes')->assertStatus(200)->json('models') as $pendiente) {
            if ((int) $pendiente['source_id'] === 920001) {
                $renglones[] = $pendiente['error'];
            }
        }

        $this->assertEquals(['Error nuevo'], $renglones, 'Un renglon con el ultimo error.');

        $this->conciliar('2030-06-01');

        $this->assertEquals(0, DB::table('accounting_events')->where('id', $viejo)->count(), 'El error duplicado viejo se purga.');
        $this->assertEquals(1, DB::table('accounting_events')->where('id', $nuevo)->count(), 'El ultimo error queda.');
    }

    /**
     * Al activar, si el dueño no tiene ninguna cotizacion registrada y `users.dollar` tiene valor, se
     * crea un registro con ese valor a la fecha de activacion.
     *
     * @group contabilidad
     * @test
     */
    public function test_activar_crea_la_primera_cotizacion()
    {
        $duenio = User::create([
            'name' => 'Comercio con dolar', 'company_name' => 'Comercio con dolar', 'email' => 'dolar-'.uniqid().'@test.local',
            'password' => bcrypt('x'), 'dollar' => 1500,
        ]);

        $this->assertEquals(0, DB::table('dolar_cotizacion_registros')->where('user_id', $duenio->id)->count());

        $this->dar_extension_contabilidad($duenio);
        $this->actuar_como($duenio);

        $this->getJson('api/contabilidad/cuentas')->assertStatus(200);

        $registros = DB::table('dolar_cotizacion_registros')->where('user_id', $duenio->id)->get();

        $this->assertCount(1, $registros, 'Se crea un registro al activar.');
        $this->assertEqualsWithDelta(1500, (float) $registros[0]->valor_dolar, self::DELTA);
        $this->assertEquals('2030-06-01', substr((string) $registros[0]->created_at, 0, 10), 'A la fecha de activacion.');
    }
}
