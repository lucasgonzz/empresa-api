<?php

namespace Tests\Feature\Contabilidad;

use App\Models\Client;
use App\Models\CreditAccount;
use App\Models\CurrentAcount;
use App\Models\ProviderOrder;
use Illuminate\Support\Facades\DB;

/**
 * Contabilidad (b1), ronda 4: ajuste por diferencia de cambio POR CUENTA CORRIENTE en moneda extranjera
 * (cuando la deuda en moneda llega a cero, el saldo en pesos tiene que llegar a cero y la diferencia va a
 * "Diferencias de cambio", sin depender del orden en que se asentaron los documentos) y cuentas en
 * moneda extranjera dentro del asiento de saldos iniciales.
 *
 * IMPORTANTE (PHP 7.4): el codigo tiene que correr en PHP 7.4 (ver RESTRICCIONES.md de la mision).
 */
class Ronda_4_ajuste_de_cambio_Test extends ContabilidadTestCase
{
    /**
     * Cobro en pesos de una cuenta en dolares (la fila trae su cotizacion).
     *
     * @param \App\Models\Client $cliente
     * @param \App\Models\CreditAccount $cuenta
     * @param \App\Models\Caja $caja
     * @param float $dolares
     * @param float $cotizacion
     * @return \App\Models\CurrentAcount
     */
    protected function cobro_en_pesos($cliente, $cuenta, $caja, $dolares, $cotizacion)
    {
        $cobro = CurrentAcount::create([
            'detalle' => 'Cobro', 'haber' => $dolares, 'status' => 'pago_from_client', 'client_id' => $cliente->id,
            'user_id' => $this->usuario()->id, 'credit_account_id' => $cuenta->id, 'moneda_id' => 2,
        ]);

        DB::table('current_acount_current_acount_payment_method')->insert([
            'current_acount_id' => $cobro->id, 'current_acount_payment_method_id' => $this->metodo_de_pago('Efectivo')->id,
            'amount' => $dolares * $cotizacion, 'amount_cotizado' => $dolares, 'cotizacion' => $cotizacion, 'moneda_id' => 1, 'caja_id' => $caja->id,
        ]);

        return $cobro;
    }

    /**
     * Venta u$s100 a 1.000, cobro con $120.000 y despues se edita la venta a 1.100: Deudores cierra en 0 y la
     * diferencia de cambio neta es 10.000 (ganancia). Regenerar no cambia nada.
     *
     * @group contabilidad
     * @test
     */
    public function test_editar_la_venta_despues_del_cobro_cierra_deudores()
    {
        $this->activar_contabilidad();

        $caja = $this->crear_caja_abierta('Mostrador');
        $articulo = $this->articulo_con_costo('zz Articulo ajuste de cambio', 0);
        $cliente = $this->crear_cliente_cc('zz Cliente ajuste de cambio');
        $cuenta = CreditAccount::create(['model_name' => 'client', 'model_id' => $cliente->id, 'moneda_id' => 2, 'user_id' => $this->usuario()->id, 'saldo' => 0]);

        $venta = $this->venta_a_cuenta_corriente($articulo, 1, 100, $cliente);

        DB::table('sales')->where('id', $venta->id)->update(['moneda_id' => 2, 'valor_dolar' => 1000]);
        DB::table('current_acounts')->where('sale_id', $venta->id)->update(['credit_account_id' => $cuenta->id, 'moneda_id' => 2]);

        $this->cobro_en_pesos($cliente, $cuenta, $caja, 100, 1200);
        $this->procesar();

        $this->assertEqualsWithDelta(0, $this->delta('1.1.03'), self::DELTA, 'Precondicion: Deudores cierra antes de editar');

        // La venta se edita a una cotizacion de 1.100.
        DB::table('sales')->where('id', $venta->id)->update(['valor_dolar' => 1100]);
        $this->conciliar('2030-06-01');

        $this->assertEqualsWithDelta(0, $this->delta('1.1.03'), self::DELTA, 'Deudores cierra en 0 despues de editar la venta');
        $this->assertEqualsWithDelta(-10000, $this->delta_por_nombre('Diferencias de cambio'), self::DELTA, 'Diferencia de cambio neta: ganancia de 10.000');

        $ajustes = DB::table('journal_entries')->where('user_id', $this->usuario()->id)->where('source_type', 'credit_account_fx')->where('source_id', $cuenta->id)->count();
        $this->assertGreaterThan(0, $ajustes, 'Hay un asiento de ajuste de la cuenta corriente.');

        // Idempotente: conciliar de nuevo no suma asientos.
        $total = DB::table('journal_entries')->where('user_id', $this->usuario()->id)->count();
        $this->conciliar('2030-06-01');
        $this->conciliar('2030-06-01');
        $this->assertEquals($total, DB::table('journal_entries')->where('user_id', $this->usuario()->id)->count(), 'Regenerar no duplica.');
    }

    /**
     * Pago de u$s100 con $90.000 que se asienta ANTES de la compra a 1.000: al asentar la compra,
     * Proveedores cierra en 0 y la diferencia (ganancia de 10.000) va a "Diferencias de cambio".
     *
     * @group contabilidad
     * @test
     */
    public function test_pago_asentado_antes_que_la_compra()
    {
        $this->activar_contabilidad();

        $caja = $this->crear_caja_abierta('Banco Nación');
        $proveedor = $this->crear_proveedor_cc('zz Proveedor orden invertido');

        DB::table('dolar_cotizacion_registros')->insert([
            'user_id' => $this->usuario()->id, 'origen' => 'manual', 'disparo' => 'manual', 'valor_dolar' => 1000,
            'created_at' => '2030-05-30 09:00:00', 'updated_at' => '2030-05-30 09:00:00',
        ]);

        $cuenta = CreditAccount::create(['model_name' => 'provider', 'model_id' => $proveedor->id, 'moneda_id' => 2, 'user_id' => $this->usuario()->id, 'saldo' => 0]);

        // El pago se carga (y se asienta) primero.
        $pago = CurrentAcount::create([
            'detalle' => 'Pago', 'haber' => 100, 'status' => 'pago_from_client', 'provider_id' => $proveedor->id,
            'user_id' => $this->usuario()->id, 'credit_account_id' => $cuenta->id, 'moneda_id' => 2,
        ]);

        DB::table('current_acount_current_acount_payment_method')->insert([
            'current_acount_id' => $pago->id, 'current_acount_payment_method_id' => $this->metodo_de_pago('Transferencia')->id,
            'amount' => 90000, 'amount_cotizado' => 100, 'cotizacion' => 900, 'moneda_id' => 1, 'caja_id' => $caja->id,
        ]);

        $this->procesar();

        $compra = ProviderOrder::create([
            'user_id' => $this->usuario()->id, 'provider_id' => $proveedor->id, 'total' => 100, 'moneda_id' => 2,
            'generate_current_acount' => 1, 'num' => 99201,
        ]);

        CurrentAcount::create([
            'detalle' => 'Compra', 'debe' => 100, 'status' => 'sin_pagar', 'provider_id' => $proveedor->id, 'provider_order_id' => $compra->id,
            'user_id' => $this->usuario()->id, 'credit_account_id' => $cuenta->id, 'moneda_id' => 2,
        ]);

        $this->procesar();

        $this->assertEqualsWithDelta(0, $this->delta('2.1.01'), self::DELTA, 'Proveedores cierra en 0');
        $this->assertEqualsWithDelta(-10000, $this->delta_por_nombre('Diferencias de cambio'), self::DELTA, 'Ganancia de 10.000');
    }

    /**
     * Una cuenta en dolares con u$s100 antes de activar entra al asiento de saldos iniciales (dolar 1.000)
     * y un cobro de u$s100 a 1.200 la deja en 0 con 20.000 de diferencia de cambio.
     *
     * @group contabilidad
     * @test
     */
    public function test_saldos_iniciales_con_cuenta_en_dolares()
    {
        $cliente = Client::create(['name' => 'zz Cliente con deuda en dolares', 'user_id' => $this->usuario()->id]);
        $cuenta = CreditAccount::create(['model_name' => 'client', 'model_id' => $cliente->id, 'moneda_id' => 2, 'user_id' => $this->usuario()->id, 'saldo' => 100]);

        DB::table('users')->where('id', $this->usuario()->id)->update(['dollar' => 1000]);

        $this->activar_contabilidad();

        $caja = $this->crear_caja_abierta('Mostrador');

        $linea = DB::table('journal_entry_lines as l')
            ->join('journal_entries as e', 'e.id', '=', 'l.journal_entry_id')
            ->where('e.user_id', $this->usuario()->id)
            ->where('e.description', 'Saldos iniciales')
            ->where('l.reference_type', 'credit_account')
            ->where('l.reference_id', $cuenta->id)
            ->first(['l.debit', 'l.currency_id', 'l.currency_amount', 'l.exchange_rate']);

        $this->assertNotNull($linea, 'La cuenta en dolares esta en los saldos iniciales.');
        $this->assertEqualsWithDelta(100000, (float) $linea->debit, self::DELTA, 'u$s100 a 1.000');
        $this->assertEquals(2, (int) $linea->currency_id);
        $this->assertEqualsWithDelta(100, (float) $linea->currency_amount, self::DELTA);
        $this->assertEqualsWithDelta(1000, (float) $linea->exchange_rate, self::DELTA);

        $this->cobro_en_pesos($cliente, $cuenta, $caja, 100, 1200);
        $this->procesar();

        $this->assertEqualsWithDelta(-100000, $this->delta('1.1.03'), self::DELTA, 'El cobro cancela los u$s100 a 1.000');
        $this->assertEqualsWithDelta(120000, $this->delta_por_nombre('Mostrador'), self::DELTA, 'Caja');
        $this->assertEqualsWithDelta(-20000, $this->delta_por_nombre('Diferencias de cambio'), self::DELTA, 'Ganancia de 20.000');
    }

    /**
     * La bandeja tiene un indice por documento (la conciliacion y los pendientes lo consultan).
     *
     * @group contabilidad
     * @test
     */
    public function test_la_bandeja_tiene_indice_por_documento()
    {
        $indices = DB::select("SHOW INDEX FROM accounting_events WHERE Key_name = 'aev_src_idx'");

        $this->assertNotEmpty($indices, 'Falta el indice aev_src_idx (source_type, source_id).');
    }
}
