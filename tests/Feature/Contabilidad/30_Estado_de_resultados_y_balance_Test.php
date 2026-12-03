<?php

namespace Tests\Feature\Contabilidad;

use Illuminate\Support\Facades\DB;

/**
 * Contabilidad (b2), CA11 y CA12 - estado de resultados y balance, leidos del mayor (una sola fuente).
 *
 * Escenario (activacion el 01/06/2030): venta a cuenta corriente el 10/07 de 12.100 con factura A de IVA
 * 2.100 y costo 6.000, y un gasto de 1.000 sin IVA el 15/08. Ventas 10.000, costo 6.000, gastos 1.000:
 * resultado 3.000. El balance al 31/12 tiene que cuadrar (Activo = Pasivo + Patrimonio neto) y mostrar el
 * resultado del ejercicio todavia sin cerrar.
 *
 * IMPORTANTE (PHP 7.4): el codigo tiene que correr en PHP 7.4 (ver RESTRICCIONES.md de la mision).
 */
class Estado_de_resultados_y_balance_Test extends LibrosYCierreTestCase
{
    /**
     * CA11: ventas 10.000, costo 6.000, resultado bruto 4.000, gastos 1.000 y resultado 3.000, igual a la
     * suma del mayor de las cuentas de ingresos y egresos del periodo.
     *
     * @group contabilidad
     * @test
     */
    public function test_resultado_3000()
    {
        $this->escenario_de_estados();

        $estado = $this->estado_de_resultados('2030-06-01', '2030-12-31');

        $ventas = $this->nodo($estado['ingresos']['cuentas'], '4.1');
        $costo = $this->nodo($estado['egresos']['cuentas'], '5.1');
        $gastos = $this->nodo($estado['egresos']['cuentas'], '5.2');

        $this->assertNotNull($ventas, 'El estado trae Ventas (4.1).');
        $this->assertNotNull($costo, 'El estado trae el costo de mercaderias vendidas (5.1).');
        $this->assertNotNull($gastos, 'El estado trae el rubro Gastos (5.2) con sus subcuentas.');

        $this->assertEqualsWithDelta(10000, (float) $ventas['balance'], self::DELTA, 'Ventas netas de IVA');
        $this->assertEqualsWithDelta(6000, (float) $costo['balance'], self::DELTA, 'Costo de mercaderias vendidas');
        $this->assertEqualsWithDelta(1000, (float) $gastos['balance'], self::DELTA, 'Gastos (rubro 5.2)');

        $subcuenta = DB::table('accounting_accounts')->where('user_id', $this->usuario()->id)->where('name', 'zz Servicios del ejercicio')->first();

        $this->assertNotNull($subcuenta, 'Precondicion: el concepto de gasto tiene su subcuenta.');
        $this->assertEqualsWithDelta(1000, (float) $this->nodo($estado['egresos']['cuentas'], $subcuenta->code)['balance'], self::DELTA, 'La subcuenta del gasto cuelga del rubro.');

        $this->assertEqualsWithDelta(10000, (float) $estado['ingresos']['total'], self::DELTA, 'Total de ingresos');
        $this->assertEqualsWithDelta(7000, (float) $estado['egresos']['total'], self::DELTA, 'Total de egresos');
        $this->assertEqualsWithDelta(4000, (float) $estado['resultado_bruto'], self::DELTA, 'Resultado bruto: ventas - costo');
        $this->assertEqualsWithDelta(3000, (float) $estado['resultado'], self::DELTA, 'Resultado del periodo');

        /* El mismo numero sale del mayor: suma de haber - debe de ingresos y egresos del rango. */
        $del_mayor = DB::table('journal_entry_lines')
            ->join('journal_entries', 'journal_entries.id', '=', 'journal_entry_lines.journal_entry_id')
            ->join('accounting_accounts', 'accounting_accounts.id', '=', 'journal_entry_lines.accounting_account_id')
            ->where('journal_entries.user_id', $this->usuario()->id)
            ->whereIn('accounting_accounts.type', ['income', 'expense'])
            ->where('journal_entries.date', '>=', '2030-06-01')
            ->where('journal_entries.date', '<=', '2030-12-31')
            ->selectRaw('COALESCE(SUM(journal_entry_lines.credit), 0) - COALESCE(SUM(journal_entry_lines.debit), 0) as resultado')
            ->value('resultado');

        $this->assertEqualsWithDelta((float) $del_mayor, (float) $estado['resultado'], self::DELTA, 'El resultado es la suma del mayor.');

        $this->assertArrayHasKey('comparativo', $estado);
        $this->assertNull($estado['comparativo'], 'Sin `comparar` no hay comparativo.');
    }

    /**
     * CA12: el balance al 31/12 cuadra al centavo, muestra el resultado del ejercicio sin cerrar (3.000) y el
     * IVA debito (2.100) en el pasivo, y su total de Activo es el de las cuentas de activo de sumas y saldos
     * acumuladas a la misma fecha.
     *
     * @group contabilidad
     * @test
     */
    public function test_balance_cuadra_y_coincide_con_sumas_y_saldos()
    {
        $this->escenario_de_estados();

        $balance = $this->balance('2030-12-31');

        $this->assertTrue($balance['cuadra'], 'Activo = Pasivo + Patrimonio neto.');
        $this->assertNotNull($balance['diferencia']);
        $this->assertEqualsWithDelta(0, (float) $balance['diferencia'], self::DELTA);
        $this->assertEqualsWithDelta(
            (float) $balance['activo']['total'],
            (float) $balance['pasivo']['total'] + (float) $balance['patrimonio_neto']['total'],
            self::DELTA,
            'Activo = Pasivo + Patrimonio neto al centavo.'
        );

        $this->assertEqualsWithDelta(3000, (float) $balance['resultado_sin_cerrar'], self::DELTA, 'Resultado del ejercicio (sin cerrar)');

        $iva = $this->nodo($balance['pasivo']['cuentas'], '2.1.03');

        $this->assertNotNull($iva, 'El IVA debito fiscal esta en el pasivo.');
        $this->assertEqualsWithDelta(2100, (float) $iva['balance'], self::DELTA, 'IVA debito fiscal');

        /* Deudores y mercaderias: el saldo de la activacion mas lo del escenario. */
        $deudores = $this->nodo($balance['activo']['cuentas'], '1.1.03');
        $mercaderias = $this->nodo($balance['activo']['cuentas'], '1.1.06.01');

        $this->assertEqualsWithDelta($this->saldos_base[$this->cuenta_id('1.1.03')] + 12100, (float) $deudores['balance'], self::DELTA, 'Deudores: saldo inicial + venta de 12.100');
        $this->assertEqualsWithDelta($this->saldos_base[$this->cuenta_id('1.1.06.01')] - 6000, (float) $mercaderias['balance'], self::DELTA, 'Mercaderias: saldo inicial - costo de 6.000');

        /* El total de Activo es el de sumas y saldos acumuladas (debe - haber del rubro 1). */
        $sumas = $this->getJson('api/contabilidad/sumas-y-saldos?desde=2030-06-01&hasta=2030-12-31')->assertStatus(200)->json('models');

        $activo = null;

        foreach ($sumas as $fila) {

            if ((string) $fila['code'] === '1') {
                $activo = $fila;
            }
        }

        $this->assertNotNull($activo, 'Sumas y saldos trae el rubro 1 (Activo).');
        $this->assertEqualsWithDelta((float) $activo['debit'] - (float) $activo['credit'], (float) $balance['activo']['total'], self::DELTA, 'El Activo del balance es el de sumas y saldos.');

        $this->assertArrayHasKey('comparativo', $balance);
        $this->assertNull($balance['comparativo'], 'Sin `comparar` no hay comparativo.');
    }

    /**
     * Comparativo: el estado de resultados de 2031 trae el del mismo rango del año anterior (3.000) y el
     * balance al 31/12/2031 trae el del 31/12/2030; los dos con las fechas que se compararon.
     *
     * @group contabilidad
     * @test
     */
    public function test_comparativo()
    {
        $this->escenario_de_estados();

        $estado = $this->estado_de_resultados('2031-06-01', '2031-12-31', true);

        $this->assertNotNull($estado['resultado'], 'El resultado de 2031 viene informado aunque sea cero.');
        $this->assertEqualsWithDelta(0, (float) $estado['resultado'], self::DELTA, 'Sin movimientos en 2031.');
        $this->assertNotNull($estado['comparativo'], 'Con `comparar` hay comparativo.');
        $this->assertSame('2030-06-01', substr((string) $estado['comparativo']['desde'], 0, 10));
        $this->assertSame('2030-12-31', substr((string) $estado['comparativo']['hasta'], 0, 10));
        $this->assertEqualsWithDelta(3000, (float) $estado['comparativo']['resultado'], self::DELTA, 'El año anterior dio 3.000.');
        $this->assertEqualsWithDelta(4000, (float) $estado['comparativo']['resultado_bruto'], self::DELTA);

        $anterior = $this->balance('2030-12-31');
        $balance = $this->balance('2031-12-31', true);

        $this->assertNotNull($balance['comparativo'], 'Con `comparar` hay comparativo.');
        $this->assertSame('2030-12-31', substr((string) $balance['comparativo']['fecha'], 0, 10));
        $this->assertEqualsWithDelta((float) $anterior['activo']['total'], (float) $balance['comparativo']['activo']['total'], self::DELTA, 'El comparativo es el balance del 31/12/2030.');
        $this->assertEqualsWithDelta((float) $anterior['pasivo']['total'], (float) $balance['comparativo']['pasivo']['total'], self::DELTA);
        $this->assertEqualsWithDelta((float) $anterior['patrimonio_neto']['total'], (float) $balance['comparativo']['patrimonio_neto']['total'], self::DELTA);
        $this->assertGreaterThan(0, (float) $balance['comparativo']['activo']['total'], 'El año anterior tenia activo.');
    }
}
