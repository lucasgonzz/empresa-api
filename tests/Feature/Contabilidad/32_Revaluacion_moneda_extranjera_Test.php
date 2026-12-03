<?php

namespace Tests\Feature\Contabilidad;

use Illuminate\Support\Facades\DB;

/**
 * Contabilidad (b2), CA16 y CA17 - revaluacion de los saldos en moneda extranjera al cierre del ejercicio
 * (lo que b1 dejo diferido): cuentas corrientes en dolares y cajas en dolares se llevan al dolar del ultimo
 * dia del ejercicio contra "Diferencias de cambio", y el propio cierre no dispara ajustes de cambio falsos.
 *
 * El asiento de revaluacion es `fx_revaluation` (fecha = fin del ejercicio, `source_id` = ejercicio). Sus
 * lineas de cuenta corriente llevan la referencia `credit_account` y `currency_amount` en CERO (la deuda en
 * dolares no cambia, solo su valor en pesos).
 *
 * IMPORTANTE (PHP 7.4): el codigo tiene que correr en PHP 7.4 (ver RESTRICCIONES.md de la mision).
 */
class Revaluacion_moneda_extranjera_Test extends LibrosYCierreTestCase
{
    /**
     * Escenario del proveedor en dolares: compra de u$s1.000 el 01/07/2030 con el dolar a 1.000 (deuda de
     * 1.000.000 en pesos) y el dolar registrado a 1.200 el 31/12/2030. Deja el reloj en el 05/01/2031.
     *
     * @return array  ['proveedor_usd', 'caja', 'ejercicio' => id]
     */
    protected function escenario_del_proveedor_en_dolares()
    {
        $this->assert_sin_comprobantes_en_el_rango('2030-06-01', '2031-12-31');
        $this->activar_contabilidad();

        $caja = $this->crear_caja_abierta('Banco Nación');

        $this->registrar_cotizacion(1000, '2030-06-30 09:00:00');

        $this->mover_reloj('2030-07-01');
        $proveedor_usd = $this->compra_en_dolares_a_proveedor(1000);

        $this->procesar();

        $deuda = DB::table('journal_entry_lines')
            ->where('accounting_account_id', $this->cuenta_id('2.1.01'))
            ->where('reference_type', 'credit_account')
            ->where('reference_id', $proveedor_usd['cuenta']->id)
            ->selectRaw('COALESCE(SUM(credit), 0) - COALESCE(SUM(debit), 0) as saldo')
            ->value('saldo');

        $this->assertEqualsWithDelta(1000000, (float) $deuda, self::DELTA, 'Precondicion: la deuda en pesos es de 1.000.000.');

        $this->registrar_cotizacion(1200, '2030-12-31 09:00:00');
        $this->mover_reloj('2031-01-05');

        $ejercicio = $this->ejercicio_que_empieza('2030-06-01');

        $this->assertNotNull($ejercicio);

        return ['proveedor_usd' => $proveedor_usd, 'caja' => $caja, 'ejercicio' => (int) $ejercicio['id']];
    }

    /**
     * CA16: al cerrar con el dolar a 1.200 la deuda en dolares se revalua: debe "Diferencias de cambio" por
     * 200.000 y haber Proveedores por 200.000 (linea de la cuenta corriente con moneda 2, cotizacion 1.200 y
     * importe en dolares en cero). Despues el pago de u$s1.000 a 1.250 deja la cuenta en cero y la
     * diferencia acumulada en 250.000.
     *
     * @group contabilidad
     * @test
     */
    public function test_proveedor_en_dolares()
    {
        $escenario = $this->escenario_del_proveedor_en_dolares();
        $proveedor_usd = $escenario['proveedor_usd'];

        $this->cerrar_ejercicio($escenario['ejercicio'])->assertStatus(200);

        $diferencias = $this->cuenta_id_por_nombre('Diferencias de cambio');

        $this->assertNotNull($diferencias, 'La revaluacion crea la cuenta Diferencias de cambio.');

        $revaluacion = $this->asientos_del_cierre('fx_revaluation', $escenario['ejercicio']);

        $this->assertCount(1, $revaluacion, 'Un asiento de revaluacion.');
        $this->assertSame('2030-12-31', substr((string) $revaluacion[0]->date, 0, 10), 'Se fecha en el fin del ejercicio.');

        $codigo_diferencias = DB::table('accounting_accounts')->where('id', $diferencias)->value('code');

        $this->assert_lineas($revaluacion[0]->id, [
            $codigo_diferencias => [200000, 0],
            '2.1.01'            => [0, 200000],
        ], 'Revaluacion');
        $this->assert_balancea($revaluacion[0]->id);

        $linea = DB::table('journal_entry_lines')
            ->where('journal_entry_id', $revaluacion[0]->id)
            ->where('accounting_account_id', $this->cuenta_id('2.1.01'))
            ->first();

        $this->assertSame('credit_account', $linea->reference_type, 'La linea referencia la cuenta corriente.');
        $this->assertSame((int) $proveedor_usd['cuenta']->id, (int) $linea->reference_id);
        $this->assertSame(2, (int) $linea->currency_id, 'Moneda dolar.');
        $this->assertEqualsWithDelta(1200, (float) $linea->exchange_rate, self::DELTA, 'Cotizacion de cierre.');
        $this->assertNotNull($linea->currency_amount, 'El importe en moneda viene informado (en cero).');
        $this->assertEqualsWithDelta(0, (float) $linea->currency_amount, self::DELTA, 'La revaluacion no cambia los dolares adeudados.');

        /* El cierre y la apertura no generaron ningun ajuste de cambio de b1. */
        $this->assertSame(0, $this->cantidad_de_asientos_vigentes('credit_account_fx'), 'Cierre y apertura no disparan ajustes falsos.');

        /* El pago de u$s1.000 a 1.250 (1.250.000 pesos) cancela la deuda al valor en libros (1.200.000) y la diferencia de 50.000 va dentro del propio asiento del pago (b1). */
        $this->mover_reloj('2031-02-01');
        $pago = $this->pago_en_dolares_a_proveedor($proveedor_usd, $escenario['caja'], 1000, 1250);
        $this->procesar();

        $this->assertSame(0, $this->cantidad_de_asientos_vigentes('credit_account_fx'), 'El pago no genera un ajuste aparte.');

        $asiento_del_pago = $this->activos_de('current_acounts', $pago->id);

        $this->assertCount(1, $asiento_del_pago, 'Un asiento vigente del pago.');

        $lineas_del_pago = $this->lineas_por_cuenta($asiento_del_pago[0]->id);

        $this->assertEqualsWithDelta(50000, $lineas_del_pago[$codigo_diferencias]['debit'], self::DELTA, 'Diferencias de cambio al debe por 50.000 dentro del pago.');
        $this->assertEqualsWithDelta(1200000, $lineas_del_pago['2.1.01']['debit'], self::DELTA, 'Proveedores al debe por la deuda al valor en libros.');

        $saldo_de_la_cuenta = DB::table('journal_entry_lines')
            ->where('accounting_account_id', $this->cuenta_id('2.1.01'))
            ->where('reference_type', 'credit_account')
            ->where('reference_id', $proveedor_usd['cuenta']->id)
            ->selectRaw('COALESCE(SUM(debit), 0) - COALESCE(SUM(credit), 0) as saldo')
            ->value('saldo');

        $this->assertEqualsWithDelta(0, (float) $saldo_de_la_cuenta, self::DELTA, 'Proveedores de esa cuenta corriente queda en cero.');

        /* Diferencias de cambio acumulada = 1.000 x (1.250 - 1.000): leida del estado de resultados (que no cuenta la refundicion). */
        $estado = $this->estado_de_resultados('2030-06-01', '2031-12-31');

        $nodo = $this->nodo($estado['egresos']['cuentas'], $codigo_diferencias);

        $this->assertNotNull($nodo, 'El estado de resultados trae Diferencias de cambio.');
        $this->assertEqualsWithDelta(250000, (float) $nodo['balance'], self::DELTA, 'Diferencias de cambio acumulada: 200.000 + 50.000');
    }

    /**
     * CA16: el cierre no dispara el ajuste de cambio de b1 aunque el asiento de cierre lleve la cuenta a cero
     * en dolares: ni al cerrar ni al reconciliar de nuevo; la deuda en pesos queda revaluada en 1.200.000.
     *
     * @group contabilidad
     * @test
     */
    public function test_cierre_no_dispara_ajuste_fx()
    {
        $escenario = $this->escenario_del_proveedor_en_dolares();
        $proveedor_usd = $escenario['proveedor_usd'];

        $this->cerrar_ejercicio($escenario['ejercicio'])->assertStatus(200);

        $this->procesar();
        $this->conciliar('2030-06-01');
        $this->conciliar('2030-06-01');

        $this->assertSame(0, $this->cantidad_de_asientos_vigentes('credit_account_fx'), 'Ni el cierre ni la apertura generan ajustes de cambio.');
        $this->assertSame(
            0,
            DB::table('journal_entries')->where('user_id', $this->usuario()->id)->where('source_type', 'credit_account_fx')->count(),
            'Tampoco hay asientos de ajuste anulados.'
        );

        /* Al 01/01/2031 la cuenta abre con la deuda ya revaluada. */
        $balance = $this->balance('2031-01-01');

        $proveedores = $this->nodo($balance['pasivo']['cuentas'], '2.1.01');

        $this->assertNotNull($proveedores);

        $antes = isset($this->saldos_base[$this->cuenta_id('2.1.01')]) ? -$this->saldos_base[$this->cuenta_id('2.1.01')] : 0;

        $this->assertEqualsWithDelta($antes + 1200000, (float) $proveedores['balance'], self::DELTA, 'Proveedores al abrir: saldo inicial + deuda revaluada de 1.200.000.');
    }

    /**
     * Arma una caja en dolares con u$s500 (valuada 500.000 al dolar de 1.000): una venta de contado en
     * dolares cobrada en esa caja, con el saldo operativo de la caja en 500. Deja el reloj en el 05/01/2031.
     *
     * @param float|null $cotizacion_de_cierre  Dolar registrado el 31/12/2030 (null = ninguna cotizacion registrada).
     * @return array  ['caja', 'ejercicio' => id, 'codigo_caja']
     */
    protected function escenario_de_la_caja_en_dolares($cotizacion_de_cierre)
    {
        $this->assert_sin_comprobantes_en_el_rango('2030-06-01', '2031-12-31');
        $this->activar_contabilidad();

        $caja = $this->crear_caja_abierta('Caja USD');
        $articulo = $this->articulo_con_costo('zz Articulo cobrado en dolares', 0);

        $venta = $this->venta_de_contado($articulo, 1, 500, $caja);

        DB::table('sales')->where('id', $venta->id)->update(['moneda_id' => 2, 'valor_dolar' => 1000]);
        DB::table('current_acount_payment_method_sale')->where('sale_id', $venta->id)->delete();
        DB::table('current_acount_payment_method_sale')->insert([
            'current_acount_payment_method_id' => $this->metodo_de_pago('Efectivo')->id, 'sale_id' => $venta->id,
            'amount' => 500, 'moneda_id' => 2, 'cotizacion' => 1000, 'amount_cotizado' => 500000, 'caja_id' => $caja->id,
        ]);

        /* La caja es en dolares y su saldo operativo es de u$s500 (ultimo movimiento). */
        DB::table('cajas')->where('id', $caja->id)->update(['moneda_id' => 2]);

        $this->assertGreaterThan(0, DB::table('movimiento_cajas')->where('caja_id', $caja->id)->count(), 'Precondicion: la venta dejo movimientos en la caja.');

        DB::table('movimiento_cajas')->where('caja_id', $caja->id)->update(['saldo' => 500]);
        DB::table('sales')->where('id', $venta->id)->update(['updated_at' => \Carbon\Carbon::now()]);

        $this->conciliar('2030-06-01');

        $this->assertEqualsWithDelta(500000, $this->delta_por_nombre('Caja USD'), self::DELTA, 'Precondicion: la caja en dolares vale 500.000 en pesos.');

        DB::table('dolar_cotizacion_registros')->where('user_id', $this->usuario()->id)->delete();

        if (!is_null($cotizacion_de_cierre)) {
            $this->registrar_cotizacion($cotizacion_de_cierre, '2030-12-31 09:00:00');
        }

        $this->mover_reloj('2031-01-05');

        $ejercicio = $this->ejercicio_que_empieza('2030-06-01');

        $this->assertNotNull($ejercicio);

        return [
            'caja'        => $caja,
            'ejercicio'   => (int) $ejercicio['id'],
            'codigo_caja' => DB::table('accounting_accounts')->where('id', $this->cuenta_id_por_nombre('Caja USD'))->value('code'),
        ];
    }

    /**
     * CA17: la caja con u$s500 valuada 500.000 se lleva al dolar de cierre (1.200): debe la caja por 100.000
     * y haber Diferencias de cambio por 100.000; el balance al 31/12 muestra la caja en 600.000.
     *
     * @group contabilidad
     * @test
     */
    public function test_caja_en_dolares()
    {
        $escenario = $this->escenario_de_la_caja_en_dolares(1200);

        $this->cerrar_ejercicio($escenario['ejercicio'])->assertStatus(200);

        $revaluacion = $this->asientos_del_cierre('fx_revaluation', $escenario['ejercicio']);

        $this->assertCount(1, $revaluacion, 'Un asiento de revaluacion.');
        $this->assertSame('2030-12-31', substr((string) $revaluacion[0]->date, 0, 10));

        $diferencias = $this->cuenta_id_por_nombre('Diferencias de cambio');

        $this->assertNotNull($diferencias);

        $this->assert_lineas($revaluacion[0]->id, [
            $escenario['codigo_caja'] => [100000, 0],
            DB::table('accounting_accounts')->where('id', $diferencias)->value('code') => [0, 100000],
        ], 'Revaluacion de la caja');
        $this->assert_balancea($revaluacion[0]->id);

        $balance = $this->balance('2030-12-31');
        $caja = $this->nodo($balance['activo']['cuentas'], $escenario['codigo_caja']);

        $this->assertNotNull($caja, 'El balance muestra la caja en dolares.');
        $this->assertEqualsWithDelta(600000, (float) $caja['balance'], self::DELTA, 'La caja vale u$s500 x 1.200.');
        $this->assertTrue($balance['cuadra']);
    }

    /**
     * CA17: con saldos en moneda extranjera y sin ninguna cotizacion registrada no se cierra: 422 con el
     * pedido de cargarla, sin escribir nada.
     *
     * @group contabilidad
     * @test
     */
    public function test_sin_cotizacion_422()
    {
        $escenario = $this->escenario_de_la_caja_en_dolares(null);

        $this->assertSame(
            0,
            DB::table('dolar_cotizacion_registros')->where('user_id', $this->usuario()->id)->count(),
            'Precondicion: el dueño no tiene ninguna cotizacion registrada.'
        );

        $foto = $this->foto_de_asientos();

        $respuesta = $this->cerrar_ejercicio($escenario['ejercicio']);

        $respuesta->assertStatus(422);
        $this->assertSame('No hay cotización del dólar registrada al 31/12/2030. Cargala antes de cerrar.', $respuesta->json('message'));
        $this->assertSame($foto, $this->foto_de_asientos(), 'El rechazo no escribio asientos.');
        $this->assertSame('open', $this->ejercicio_que_empieza('2030-06-01')['status'], 'El ejercicio sigue abierto.');
    }
}
