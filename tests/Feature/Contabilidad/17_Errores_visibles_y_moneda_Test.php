<?php

namespace Tests\Feature\Contabilidad;

use Illuminate\Support\Facades\DB;

/**
 * Contabilidad (b1) - moneda extranjera y errores visibles (CA16 y CA22).
 *
 * Una venta en dolares se asienta en pesos con la cotizacion de la venta y deja la moneda en la
 * linea; una venta en dolares sin cotizacion o un gasto que no balancea NO rompen nada: quedan en
 * "Pendientes de contabilizar" con el motivo, se reintentan hasta 5 veces y despues paran; y una
 * diferencia de redondeo menor a 5 centavos se absorbe en una linea propia.
 *
 * Los casos de datos incoherentes se arman con `DB::table` (ningun endpoint los produce) y se
 * recuperan con `contabilidad:conciliar`.
 *
 * IMPORTANTE (PHP 7.4): el codigo tiene que correr en PHP 7.4 (ver RESTRICCIONES.md de la mision).
 */
class Errores_visibles_y_moneda_Test extends ContabilidadTestCase
{
    /**
     * Venta a cuenta corriente de 100 que se deja en dolares con la cotizacion indicada.
     *
     * @param float|null $valor_dolar
     * @return \App\Models\Sale
     */
    protected function venta_en_dolares($valor_dolar)
    {
        $articulo = $this->articulo_con_costo('zz Articulo en dolares '.uniqid(), 0);

        $venta = $this->venta_a_cuenta_corriente($articulo, 1, 100);

        DB::table('sales')->where('id', $venta->id)->update(['moneda_id' => 2, 'valor_dolar' => $valor_dolar]);

        return $venta;
    }

    /**
     * CA16: venta de u$s 100 con `valor_dolar` 1.000 a cuenta corriente: Deudores 100.000 D y Ventas
     * 100.000 H, con la moneda, el importe original y la cotizacion en la linea.
     *
     * @group contabilidad
     * @test
     */
    public function test_venta_en_dolares()
    {
        $this->activar_contabilidad();

        $venta = $this->venta_en_dolares(1000);

        $this->conciliar('2030-06-01');

        $this->assertEqualsWithDelta(100000, $this->delta('1.1.03'), self::DELTA, 'Deudores en pesos');
        $this->assertEqualsWithDelta(-100000, $this->delta('4.1'), self::DELTA, 'Ventas en pesos');

        $asientos = $this->activos_de('sales', $venta->id);

        $this->assertCount(1, $asientos);

        $linea = DB::table('journal_entry_lines')
            ->where('journal_entry_id', $asientos[0]->id)
            ->where('accounting_account_id', $this->cuenta_id('1.1.03'))
            ->first();

        $this->assertNotNull($linea, 'El asiento tiene la linea de Deudores.');
        $this->assertEquals(2, (int) $linea->currency_id, 'La linea guarda la moneda.');
        $this->assertEqualsWithDelta(100, (float) $linea->currency_amount, self::DELTA, 'La linea guarda el importe en dolares.');
        $this->assertEqualsWithDelta(1000, (float) $linea->exchange_rate, self::DELTA, 'La linea guarda la cotizacion.');

        $this->assert_balancea($asientos[0]->id);
    }

    /**
     * CA22: venta en dolares sin cotizacion: sin asiento, listada en pendientes con el motivo; los
     * intentos suben hasta 5 y paran.
     *
     * @group contabilidad
     * @test
     */
    public function test_sin_cotizacion_queda_pendiente()
    {
        $this->activar_contabilidad();

        $venta = $this->venta_en_dolares(null);

        $this->conciliar('2030-06-01');

        $this->assertCount(0, $this->asientos_de('sales', $venta->id), 'Sin cotizacion no hay asiento.');

        $pendientes = $this->getJson('api/contabilidad/pendientes')->assertStatus(200)->json('models');

        $de_la_venta = null;

        foreach ($pendientes as $pendiente) {

            if ($pendiente['source_type'] === 'sales' && (int) $pendiente['source_id'] === (int) $venta->id) {
                $de_la_venta = $pendiente;
            }
        }

        $this->assertNotNull($de_la_venta, 'La venta aparece en "Pendientes de contabilizar".');
        $this->assertMatchesRegularExpression('/La venta N° \d+ está en dólares y no tiene cotización/u', (string) $de_la_venta['error']);

        /* Siete corridas: los intentos suben hasta 5 y dejan de reintentarse. */
        for ($corrida = 0; $corrida < 7; $corrida++) {
            $this->procesar();
        }

        $this->assertEquals(
            5,
            (int) DB::table('accounting_events')->where('source_type', 'sales')->where('source_id', $venta->id)->max('attempts'),
            'El evento se reintenta hasta 5 veces y para.'
        );

        $this->assertCount(0, $this->asientos_de('sales', $venta->id), 'Sigue sin asiento.');

        /* Al arreglar el dato y conciliar, el asiento aparece. */
        DB::table('sales')->where('id', $venta->id)->update(['valor_dolar' => 1000]);

        $this->conciliar('2030-06-01');

        $this->assertCount(1, $this->activos_de('sales', $venta->id), 'Con la cotizacion cargada y la conciliacion, el asiento se genera.');
    }

    /**
     * CA22: gasto con `amount` 1.210 y medios de pago por 1.000: sin asiento y pendiente con
     * "El asiento de Gasto N° X no balancea por 210,00".
     *
     * @group contabilidad
     * @test
     */
    public function test_gasto_que_no_balancea()
    {
        $this->activar_contabilidad();

        $mostrador = $this->crear_caja_abierta('Mostrador');

        $gasto = $this->crear_gasto_en_efectivo($this->crear_concepto_de_gasto('Luz'), 1210, 210, $mostrador);

        DB::table('expense_current_acount_payment_method')->where('expense_id', $gasto->id)->update(['amount' => 1000]);

        $this->conciliar('2030-06-01');

        $this->assertCount(0, $this->asientos_de('expenses', $gasto->id), 'Un asiento que no balancea no se graba.');

        $pendientes = $this->getJson('api/contabilidad/pendientes')->assertStatus(200)->json('models');

        $de_el_gasto = null;

        foreach ($pendientes as $pendiente) {

            if ($pendiente['source_type'] === 'expenses' && (int) $pendiente['source_id'] === (int) $gasto->id) {
                $de_el_gasto = $pendiente;
            }
        }

        $this->assertNotNull($de_el_gasto, 'El gasto aparece en "Pendientes de contabilizar".');
        $this->assertMatchesRegularExpression('/El asiento de Gasto N° \d+ no balancea por 210,00/u', (string) $de_el_gasto['error']);
    }

    /**
     * CA22: una diferencia de 0,03 entre el gasto y sus medios de pago genera el asiento con una linea
     * "Diferencias de redondeo" de 0,03 y balanceado.
     *
     * @group contabilidad
     * @test
     */
    public function test_redondeo_menor_a_5_centavos()
    {
        $this->activar_contabilidad();

        $mostrador = $this->crear_caja_abierta('Mostrador');

        $gasto = $this->crear_gasto_en_efectivo($this->crear_concepto_de_gasto('Luz'), 1210, 210, $mostrador);

        DB::table('expenses')->where('id', $gasto->id)->update(['amount' => 1210.03]);

        $this->conciliar('2030-06-01');

        $asientos = $this->activos_de('expenses', $gasto->id);

        $this->assertCount(1, $asientos, 'Con una diferencia de 0,03 el asiento se genera.');

        $linea = DB::table('journal_entry_lines')
            ->where('journal_entry_id', $asientos[0]->id)
            ->where('accounting_account_id', $this->cuenta_id('5.4'))
            ->first();

        $this->assertNotNull($linea, 'El asiento lleva una linea en Diferencias de redondeo.');
        $this->assertEqualsWithDelta(0.03, abs((float) $linea->debit - (float) $linea->credit), 0.0001, 'Por 0,03.');

        $this->assert_balancea($asientos[0]->id);
    }
}
