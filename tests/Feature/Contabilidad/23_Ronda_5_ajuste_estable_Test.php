<?php

namespace Tests\Feature\Contabilidad;

use App\Models\CreditAccount;
use App\Models\CurrentAcount;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Contabilidad (b1), ronda 5: el ajuste por diferencia de cambio de una cuenta corriente en moneda
 * extranjera se fecha en el ULTIMO momento en que la deuda en moneda llego a cero y no cambia por los
 * movimientos posteriores (una venta nueva no lo revierte).
 *
 * IMPORTANTE (PHP 7.4): el codigo tiene que correr en PHP 7.4 (ver RESTRICCIONES.md de la mision).
 */
class Ronda_5_ajuste_estable_Test extends ContabilidadTestCase
{
    /**
     * Cuenta en dolares con la secuencia de la revision: venta u$s100 a 1.000, cobro con $120.000, venta
     * editada a 1.100 (conciliada). Deja Deudores 0 y diferencia de cambio neta -10.000.
     *
     * @return array  [cliente, cuenta, caja, articulo]
     */
    protected function secuencia_inicial()
    {
        $this->activar_contabilidad();

        $caja = $this->crear_caja_abierta('Mostrador');
        $articulo = $this->articulo_con_costo('zz Articulo ajuste estable', 0);
        $cliente = $this->crear_cliente_cc('zz Cliente ajuste estable');
        $cuenta = CreditAccount::create(['model_name' => 'client', 'model_id' => $cliente->id, 'moneda_id' => 2, 'user_id' => $this->usuario()->id, 'saldo' => 0]);

        $venta = $this->venta_en_dolares($articulo, $cliente, $cuenta, 1000);
        $this->cobro($cliente, $cuenta, $caja, 1200);
        $this->procesar();

        DB::table('sales')->where('id', $venta->id)->update(['valor_dolar' => 1100]);
        $this->conciliar('2030-06-01');

        $this->assertEqualsWithDelta(0, $this->delta('1.1.03'), self::DELTA, 'Precondicion: Deudores 0');
        $this->assertEqualsWithDelta(-10000, $this->delta_por_nombre('Diferencias de cambio'), self::DELTA, 'Precondicion: diferencia -10.000');

        return [$cliente, $cuenta, $caja, $articulo];
    }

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
     * @return void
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
    }

    /**
     * Ajustes vigentes de una cuenta.
     *
     * @param int $cuenta_id
     * @return int
     */
    protected function ajustes_vigentes($cuenta_id)
    {
        return DB::table('journal_entries')->where('user_id', $this->usuario()->id)->where('source_type', 'credit_account_fx')
            ->where('source_id', $cuenta_id)->where('status', 'active')->count();
    }

    /**
     * La venta nueva despues del ajuste no lo revierte; el segundo cobro cierra otra vez.
     *
     * @group contabilidad
     * @test
     */
    public function test_una_venta_nueva_no_revierte_el_ajuste()
    {
        list($cliente, $cuenta, $caja, $articulo) = $this->secuencia_inicial();

        // Venta 2 de u$s100 a 1.200.
        Carbon::setTestNow(Carbon::parse('2030-06-10 10:00:00'));
        $this->venta_en_dolares($articulo, $cliente, $cuenta, 1200);
        $this->procesar();

        $this->assertEqualsWithDelta(120000, $this->delta('1.1.03'), self::DELTA, 'Deudores 120.000');
        $this->assertEqualsWithDelta(-10000, $this->delta_por_nombre('Diferencias de cambio'), self::DELTA, 'La diferencia sigue en -10.000');
        $this->assertEquals(1, $this->ajustes_vigentes($cuenta->id), 'El ajuste sigue activo.');

        // Cobro 2 a 1.200.
        $this->avanzar_reloj();
        $this->cobro($cliente, $cuenta, $caja, 1200);
        $this->procesar();

        $this->assertEqualsWithDelta(0, $this->delta('1.1.03'), self::DELTA, 'Deudores 0');
        $this->assertEqualsWithDelta(-10000, $this->delta_por_nombre('Diferencias de cambio'), self::DELTA, 'Diferencia neta -10.000');
    }

    /**
     * Igual, con el periodo cerrado entre la venta 2 y el cobro 2: lo ya cerrado no se mueve.
     *
     * @group contabilidad
     * @test
     */
    public function test_con_periodo_cerrado_no_se_mueve_lo_cerrado()
    {
        list($cliente, $cuenta, $caja, $articulo) = $this->secuencia_inicial();

        Carbon::setTestNow(Carbon::parse('2030-06-10 10:00:00'));
        $this->venta_en_dolares($articulo, $cliente, $cuenta, 1200);
        $this->procesar();

        Carbon::setTestNow(Carbon::parse('2030-07-03 10:00:00'));
        $this->putJson('api/contabilidad/configuracion', ['locked_until' => '2030-06-30'])->assertStatus(200);

        $cambio = $this->cuenta_id_por_nombre('Diferencias de cambio');
        $deudores = $this->cuenta_id('1.1.03');
        $antes_cambio = $this->saldo_de_cuenta_id($cambio, '2030-06-01', '2030-06-30');
        $antes_deudores = $this->saldo_de_cuenta_id($deudores, '2030-06-01', '2030-06-30');

        $this->cobro($cliente, $cuenta, $caja, 1200);
        $this->procesar();

        $this->assertEqualsWithDelta($antes_cambio, $this->saldo_de_cuenta_id($cambio, '2030-06-01', '2030-06-30'), self::DELTA, 'Diferencias de cambio de junio no cambia');
        $this->assertEqualsWithDelta($antes_deudores, $this->saldo_de_cuenta_id($deudores, '2030-06-01', '2030-06-30'), self::DELTA, 'Deudores de junio no cambia');

        $this->assertEqualsWithDelta(0, $this->delta('1.1.03'), self::DELTA, 'Deudores 0 al final');
        $this->assertEqualsWithDelta(-10000, $this->delta_por_nombre('Diferencias de cambio'), self::DELTA, 'Diferencia neta -10.000');
    }
}
