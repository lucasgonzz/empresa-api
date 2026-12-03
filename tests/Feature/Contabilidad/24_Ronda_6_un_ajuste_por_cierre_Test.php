<?php

namespace Tests\Feature\Contabilidad;

use App\Models\CreditAccount;
use App\Models\CurrentAcount;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Contabilidad (b1), ronda 6: UN ajuste por diferencia de cambio por cada punto en que la cuenta
 * corriente en moneda extranjera llega a cero en moneda. Cada ajuste se fecha en su propio cierre y solo
 * cambia si cambia algo anterior a ese punto: cuando la cuenta vuelve a cero en un mes posterior, lo ya
 * asentado en el mes anterior no se mueve.
 *
 * IMPORTANTE (PHP 7.4): el codigo tiene que correr en PHP 7.4 (ver RESTRICCIONES.md de la mision).
 */
class Ronda_6_un_ajuste_por_cierre_Test extends ContabilidadTestCase
{
    /**
     * Venta de u$s100 a una cotizacion en la cuenta en dolares.
     *
     * @param \App\Models\Article $articulo
     * @param \App\Models\Client $cliente
     * @param \App\Models\CreditAccount $cuenta
     * @param float $cotizacion
     * @return \App\Models\Sale
     */
    protected function venta_en_dolares($articulo, $cliente, $cuenta, $cotizacion)
    {
        $venta = $this->venta_a_cuenta_corriente($articulo, 1, 100, $cliente);

        DB::table('sales')->where('id', $venta->id)->update(['moneda_id' => 2, 'valor_dolar' => $cotizacion]);
        DB::table('current_acounts')->where('sale_id', $venta->id)->update(['credit_account_id' => $cuenta->id, 'moneda_id' => 2]);

        return $venta;
    }

    /**
     * Cobro de u$s100 pagado en pesos a una cotizacion.
     *
     * @param \App\Models\Client $cliente
     * @param \App\Models\CreditAccount $cuenta
     * @param \App\Models\Caja $caja
     * @param float $cotizacion
     * @return \App\Models\CurrentAcount
     */
    protected function cobro($cliente, $cuenta, $caja, $cotizacion)
    {
        $cobro = CurrentAcount::create([
            'detalle' => 'Cobro', 'haber' => 100, 'status' => 'pago_from_client', 'client_id' => $cliente->id,
            'user_id' => $this->usuario()->id, 'credit_account_id' => $cuenta->id, 'moneda_id' => 2,
        ]);

        DB::table('current_acount_current_acount_payment_method')->insert([
            'current_acount_id' => $cobro->id, 'current_acount_payment_method_id' => $this->metodo_de_pago('Efectivo')->id,
            'amount' => 100 * $cotizacion, 'amount_cotizado' => 100, 'cotizacion' => $cotizacion, 'moneda_id' => 1, 'caja_id' => $caja->id,
        ]);

        return $cobro;
    }

    /**
     * Junio: venta 1 a 1.000, cobro a 1.200 y venta editada a 1.100 (ajuste de -10.000); venta 2 a 1.200
     * el 10/6.
     *
     * @return array  [cliente, cuenta, caja, venta 1]
     */
    protected function junio()
    {
        $this->activar_contabilidad();

        $caja = $this->crear_caja_abierta('Mostrador');
        $articulo = $this->articulo_con_costo('zz Articulo un ajuste por cierre', 0);
        $cliente = $this->crear_cliente_cc('zz Cliente un ajuste por cierre');
        $cuenta = CreditAccount::create(['model_name' => 'client', 'model_id' => $cliente->id, 'moneda_id' => 2, 'user_id' => $this->usuario()->id, 'saldo' => 0]);

        $venta_1 = $this->venta_en_dolares($articulo, $cliente, $cuenta, 1000);
        $this->cobro($cliente, $cuenta, $caja, 1200);
        $this->procesar();

        DB::table('sales')->where('id', $venta_1->id)->update(['valor_dolar' => 1100]);
        $this->conciliar('2030-06-01');

        Carbon::setTestNow(Carbon::parse('2030-06-10 10:00:00'));
        $this->venta_en_dolares($articulo, $cliente, $cuenta, 1200);
        $this->procesar();

        return [$cliente, $cuenta, $caja, $venta_1];
    }

    /**
     * La cuenta vuelve a cero el 3/7 con junio abierto: junio conserva su diferencia (-10.000) y Deudores al
     * 30/6 queda en 120.000; julio no genera diferencia propia si el cobro es a 1.200.
     *
     * @group contabilidad
     * @test
     */
    public function test_el_cierre_de_julio_no_mueve_junio()
    {
        list($cliente, $cuenta, $caja) = $this->junio();

        $cambio = $this->cuenta_id_por_nombre('Diferencias de cambio');
        $deudores = $this->cuenta_id('1.1.03');

        Carbon::setTestNow(Carbon::parse('2030-07-03 10:00:00'));
        $this->cobro($cliente, $cuenta, $caja, 1200);
        $this->procesar();

        $this->assertEqualsWithDelta(-10000, $this->saldo_de_cuenta_id($cambio, '2030-06-01', '2030-06-30'), self::DELTA, 'Diferencias de cambio de junio');
        $this->assertEqualsWithDelta(0, $this->saldo_de_cuenta_id($cambio, '2030-07-01', '2030-07-31'), self::DELTA, 'Julio sin diferencia propia');
        $this->assertEqualsWithDelta(120000, $this->saldo_de_cuenta_id($deudores, '2030-06-01', '2030-06-30') - $this->saldos_base[$deudores], self::DELTA, 'Deudores al 30/6');
        $this->assertEqualsWithDelta(0, $this->delta('1.1.03'), self::DELTA, 'Deudores 0 al final');
    }

    /**
     * Si el cobro de julio es a otra cotizacion, la diferencia es de julio (su propio asiento) y junio no se
     * mueve.
     *
     * @group contabilidad
     * @test
     */
    public function test_la_diferencia_de_julio_es_de_julio()
    {
        list($cliente, $cuenta, $caja) = $this->junio();

        $cambio = $this->cuenta_id_por_nombre('Diferencias de cambio');

        Carbon::setTestNow(Carbon::parse('2030-07-03 10:00:00'));
        $this->cobro($cliente, $cuenta, $caja, 1300);
        $this->procesar();

        $this->assertEqualsWithDelta(-10000, $this->saldo_de_cuenta_id($cambio, '2030-06-01', '2030-06-30'), self::DELTA, 'Junio sigue en -10.000');
        $this->assertEqualsWithDelta(-10000, $this->saldo_de_cuenta_id($cambio, '2030-07-01', '2030-07-31'), self::DELTA, 'Julio: ganancia de su propio cobro');
        $this->assertEqualsWithDelta(0, $this->delta('1.1.03'), self::DELTA, 'Deudores 0 al final');
    }

    /**
     * Conciliar dos veces no duplica; editar la venta 1 recalcula solo el ajuste 1 y no toca el cobro 2.
     *
     * @group contabilidad
     * @test
     */
    public function test_editar_la_venta_1_recalcula_solo_su_ajuste()
    {
        list($cliente, $cuenta, $caja, $venta_1) = $this->junio();

        Carbon::setTestNow(Carbon::parse('2030-07-03 10:00:00'));
        $cobro_2 = $this->cobro($cliente, $cuenta, $caja, 1200);
        $this->procesar();

        $duenio = $this->usuario()->id;
        $total = DB::table('journal_entries')->where('user_id', $duenio)->count();

        $this->conciliar('2030-06-01');
        $this->conciliar('2030-06-01');

        $this->assertEquals($total, DB::table('journal_entries')->where('user_id', $duenio)->count(), 'Conciliar dos veces no duplica.');

        $claves_antes = DB::table('journal_entries')->where('user_id', $duenio)->where('source_type', 'credit_account_fx')
            ->where('status', 'active')->pluck('source_key')->all();

        // La venta 1 pasa a 1.150: su ajuste cambia, el resto queda igual.
        DB::table('sales')->where('id', $venta_1->id)->update(['valor_dolar' => 1150]);
        $this->conciliar('2030-06-01');

        $this->assertCount(1, $this->asientos_de('current_acounts', $cobro_2->id), 'El cobro 2 no se rehace.');
        $this->assertEquals(0, $this->delta('1.1.03'), 'Deudores 0');
        // Cobro 1: ganancia de 20.000 contra una venta valuada en 100.000; con la venta a 115.000 el ajuste 1 es
        // una perdida de 15.000 y la diferencia neta de junio queda en -5.000.
        $this->assertEqualsWithDelta(-5000, $this->saldo_de_cuenta_id($this->cuenta_id_por_nombre('Diferencias de cambio'), '2030-06-01', '2030-06-30'), self::DELTA, 'Diferencias de cambio de junio con el ajuste 1 recalculado');

        $claves_despues = DB::table('journal_entries')->where('user_id', $duenio)->where('source_type', 'credit_account_fx')
            ->where('status', 'active')->pluck('source_key')->all();

        sort($claves_antes);
        sort($claves_despues);

        $this->assertEquals($claves_antes, $claves_despues, 'Las mismas claves de ajuste, un asiento vigente por cierre.');
    }
}
