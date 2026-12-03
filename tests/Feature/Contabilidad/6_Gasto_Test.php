<?php

namespace Tests\Feature\Contabilidad;

use Illuminate\Support\Facades\DB;

/**
 * Contabilidad (b1) - gastos (CA8 y CA11b): asiento con IVA pagado en efectivo, edicion del gasto
 * (contraasiento + version nueva) y borrado (contraasiento).
 *
 * El gasto lleva a una subcuenta de gastos con el nombre del concepto (se crea sola bajo "Gastos") el
 * monto sin IVA, el IVA a IVA credito fiscal y el total contra la caja del medio de pago.
 *
 * IMPORTANTE (PHP 7.4): el codigo tiene que correr en PHP 7.4 (ver RESTRICCIONES.md de la mision).
 */
class Gasto_Test extends ContabilidadTestCase
{
    /**
     * Activa, y arma el concepto "Luz", la caja "Mostrador" y el gasto de 1.210 con IVA 210.
     *
     * @return array  [concepto, caja, gasto]
     */
    protected function gasto_de_luz()
    {
        $this->activar_contabilidad();

        $concepto = $this->crear_concepto_de_gasto('Luz');

        $caja = $this->crear_caja_abierta('Mostrador');

        $gasto = $this->crear_gasto_en_efectivo($concepto, 1210, 210, $caja);

        $this->procesar();

        return [$concepto, $caja, $gasto];
    }

    /**
     * CA8: concepto "Luz", amount 1.210, importe_iva 210, efectivo de "Mostrador": la subcuenta "Luz"
     * 1.000 D, IVA credito fiscal 210 D y Mostrador 1.210 H.
     *
     * @group contabilidad
     * @test
     */
    public function test_gasto_con_iva_en_efectivo()
    {
        list($concepto, $caja, $gasto) = $this->gasto_de_luz();

        $this->assertEqualsWithDelta(1000, $this->delta_por_nombre('Luz'), self::DELTA, 'Subcuenta del concepto');
        $this->assertEqualsWithDelta(210, $this->delta('1.1.05.01'), self::DELTA, 'IVA credito fiscal');
        $this->assertEqualsWithDelta(-1210, $this->delta_por_nombre('Mostrador'), self::DELTA, 'Caja Mostrador');

        /* La subcuenta del concepto cuelga de "Gastos" (5.2). */
        $subcuenta = DB::table('accounting_accounts')->where('user_id', $this->usuario()->id)->where('name', 'Luz')->first();

        $this->assertStringStartsWith('5.2.', $subcuenta->code, 'La subcuenta del concepto va bajo 5.2 Gastos.');
        $this->assertEquals($this->cuenta_id('5.2'), (int) $subcuenta->parent_id);
        $this->assertEquals(1, (int) $subcuenta->is_postable);

        $asientos = $this->activos_de('expenses', $gasto->id);

        $this->assertCount(1, $asientos, 'El gasto tiene un unico asiento activo.');
        $this->assert_balancea($asientos[0]->id);

        /* El movimiento de caja del gasto (concepto Gasto) no genera otro asiento. */
        $movimientos = DB::table('movimiento_cajas')->where('expense_id', $gasto->id)->pluck('id')->all();

        $this->assertNotEmpty($movimientos, 'Precondicion: el gasto dejo su movimiento de caja.');
        $this->assertEquals(
            0,
            DB::table('journal_entries')->where('user_id', $this->usuario()->id)->where('source_type', 'movimiento_cajas')->whereIn('source_id', $movimientos)->count()
        );
    }

    /**
     * CA11b: el gasto de CA8 editado a 2.420 con IVA 420: el original queda `reversed`, aparece su
     * contraasiento y la version 2 `active`; los saldos pasan a Luz 2.000, IVA 420 y Mostrador 2.420 H.
     *
     * @group contabilidad
     * @test
     */
    public function test_editar_gasto_contraasienta()
    {
        list($concepto, $caja, $gasto) = $this->gasto_de_luz();

        $this->avanzar_reloj();

        $this->putJson('api/expense/'.$gasto->id, [
            'expense_concept_id' => $concepto->id,
            'amount'             => 2420,
            'importe_iva'        => 420,
            'observations'       => 'Gasto de la suite contable',
            'created_at'         => $gasto->created_at->format('Y-m-d H:i:s'),
        ])->assertStatus(200);

        $this->procesar();

        $asientos = $this->asientos_de('expenses', $gasto->id);

        $this->assertEquals(['reversed', 'reversal', 'active'], $asientos->pluck('status')->all(), 'Original revertido, contraasiento y version nueva.');
        $this->assertEquals(2, (int) $asientos[2]->version, 'El asiento nuevo es la version 2.');
        $this->assertEquals($asientos[0]->id, (int) $asientos[1]->reverses_entry_id, 'El contraasiento apunta al original.');

        $this->assertEqualsWithDelta(2000, $this->delta_por_nombre('Luz'), self::DELTA, 'Subcuenta del concepto');
        $this->assertEqualsWithDelta(420, $this->delta('1.1.05.01'), self::DELTA, 'IVA credito fiscal');
        $this->assertEqualsWithDelta(-2420, $this->delta_por_nombre('Mostrador'), self::DELTA, 'Caja Mostrador');
    }

    /**
     * CA8: borrar el gasto (con compensacion de caja) contraasienta: los saldos de "Luz", IVA credito
     * fiscal y Mostrador vuelven a 0.
     *
     * @group contabilidad
     * @test
     */
    public function test_borrar_gasto_contraasienta()
    {
        list($concepto, $caja, $gasto) = $this->gasto_de_luz();

        $this->avanzar_reloj();

        $this->deleteJson('api/expense/'.$gasto->id.'?compensar_caja=1')->assertStatus(200);

        $this->assertEquals(0, DB::table('expenses')->where('id', $gasto->id)->count(), 'Precondicion: el gasto se borro.');

        $this->procesar();

        $asientos = $this->asientos_de('expenses', $gasto->id);

        $this->assertEquals(['reversed', 'reversal'], $asientos->pluck('status')->all(), 'Original revertido y su contraasiento, sin asiento nuevo.');
        $this->assertCount(0, $this->activos_de('expenses', $gasto->id), 'No queda ningun asiento activo del gasto borrado.');

        $this->assertEqualsWithDelta(0, $this->delta_por_nombre('Luz'), self::DELTA, 'Subcuenta del concepto');
        $this->assertEqualsWithDelta(0, $this->delta('1.1.05.01'), self::DELTA, 'IVA credito fiscal');
        $this->assertEqualsWithDelta(0, $this->delta_por_nombre('Mostrador'), self::DELTA, 'Caja Mostrador');
    }
}
