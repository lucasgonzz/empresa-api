<?php

namespace Tests\Feature\Contabilidad;

use App\Models\CreditAccount;
use App\Models\CurrentAcount;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Contabilidad (b1), ronda 7: el ajuste de cambio recorre solo asientos VIGENTES. Si se borra el cobro
 * que cerro la cuenta, el cero de la version anterior no sobrevive: su ajuste se revierte y lo
 * asentado en junio queda en cero.
 *
 * IMPORTANTE (PHP 7.4): el codigo tiene que correr en PHP 7.4 (ver RESTRICCIONES.md de la mision).
 */
class Ronda_7_borrar_el_cobro_que_cerro_Test extends ContabilidadTestCase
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
     * @return array  [cliente, cuenta, caja, cobro 1]
     */
    protected function junio()
    {
        $this->activar_contabilidad();

        $caja = $this->crear_caja_abierta('Mostrador');
        $articulo = $this->articulo_con_costo('zz Articulo un ajuste por cierre', 0);
        $cliente = $this->crear_cliente_cc('zz Cliente un ajuste por cierre');
        $cuenta = CreditAccount::create(['model_name' => 'client', 'model_id' => $cliente->id, 'moneda_id' => 2, 'user_id' => $this->usuario()->id, 'saldo' => 0]);

        $venta_1 = $this->venta_en_dolares($articulo, $cliente, $cuenta, 1000);
        $cobro_1 = $this->cobro($cliente, $cuenta, $caja, 1200);
        $this->procesar();

        DB::table('sales')->where('id', $venta_1->id)->update(['valor_dolar' => 1100]);
        $this->conciliar('2030-06-01');

        Carbon::setTestNow(Carbon::parse('2030-06-10 10:00:00'));
        $this->venta_en_dolares($articulo, $cliente, $cuenta, 1200);
        $this->procesar();

        return [$cliente, $cuenta, $caja, $cobro_1];
    }

    /**
     * Junio como en la ronda 6, cobro 2 el 3/7 a 1.200, se borra el cobro 1 y se concilia: la diferencia de
     * junio queda en 0 y Deudores al 30/6 en 230.000 (venta 1 a 1.100 y venta 2 a 1.200). Un cobro 3 a
     * 1.300 deja junio en 0 y julio en -20.000.
     *
     * @group contabilidad
     * @test
     */
    public function test_borrar_el_cobro_que_cerro_la_cuenta()
    {
        list($cliente, $cuenta, $caja, $cobro_1) = $this->junio();

        $cambio = $this->cuenta_id_por_nombre('Diferencias de cambio');
        $deudores = $this->cuenta_id('1.1.03');

        Carbon::setTestNow(Carbon::parse('2030-07-03 10:00:00'));
        $this->cobro($cliente, $cuenta, $caja, 1200);
        $this->procesar();

        // Se borra el cobro 1 (con sus medios de pago) y se concilia.
        DB::table('current_acount_current_acount_payment_method')->where('current_acount_id', $cobro_1->id)->delete();
        CurrentAcount::find($cobro_1->id)->delete();
        $this->procesar();
        $this->conciliar('2030-06-01');

        $this->assertEqualsWithDelta(0, $this->saldo_de_cuenta_id($cambio, '2030-06-01', '2030-06-30'), self::DELTA, 'Junio sin diferencia de cambio');
        $this->assertEqualsWithDelta(230000, $this->saldo_de_cuenta_id($deudores, '2030-06-01', '2030-06-30') - $this->saldos_base[$deudores], self::DELTA, 'Deudores al 30/6');

        // Cobro 3 a 1.300.
        $this->avanzar_reloj();
        $this->cobro($cliente, $cuenta, $caja, 1300);
        $this->procesar();
        $this->conciliar('2030-06-01');

        $this->assertEqualsWithDelta(0, $this->saldo_de_cuenta_id($cambio, '2030-06-01', '2030-06-30'), self::DELTA, 'Junio sigue en 0');
        $this->assertEqualsWithDelta(-20000, $this->saldo_de_cuenta_id($cambio, '2030-07-01', '2030-07-31'), self::DELTA, 'Julio -20.000');
        $this->assertEqualsWithDelta(0, $this->delta('1.1.03'), self::DELTA, 'Deudores 0 al final');
    }
}
