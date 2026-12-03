<?php

namespace Tests\Feature\Contabilidad;

use Illuminate\Support\Facades\DB;

/**
 * Contabilidad (b1) - nota de credito parcial con factura (CA9) y anulacion de una venta (CA10).
 *
 * La nota de credito asienta Ventas contra Deudores por su monto y devuelve el costo (Mercaderias
 * contra costo de ventas); el comprobante de la nota asienta el IVA al reves que la factura. Una
 * venta borrada se contraasienta entera: el original queda `reversed`, aparece el `reversal` con las
 * lineas invertidas y no queda ningun asiento activo.
 *
 * IMPORTANTE (PHP 7.4): el codigo tiene que correr en PHP 7.4 (ver RESTRICCIONES.md de la mision).
 */
class Nota_de_credito_y_anulacion_Test extends ContabilidadTestCase
{
    /**
     * CA9: venta de 2 u a 605 (1.210) con factura A (IVA 210), costo 300 por unidad; devolucion de 1 u
     * (nota de credito 605, con stock) y comprobante de la nota con IVA 105.
     *
     * @group contabilidad
     * @test
     */
    public function test_nota_de_credito_parcial_con_factura()
    {
        $this->activar_contabilidad();

        $articulo = $this->articulo_con_costo('zz Articulo nota de credito', 300);

        $venta = $this->venta_a_cuenta_corriente($articulo, 2, 605);

        $this->facturar_venta($venta, 210);

        $nota = $this->devolver_unidades($venta, $articulo, 2, 1, 605);

        $ticket_de_la_nota = $this->facturar_nota_de_credito($nota, $venta, 105);

        $this->procesar();

        /* Asiento de la nota de credito: Ventas / Deudores y Mercaderias / costo de ventas. */
        $de_la_nota = $this->activos_de('current_acounts', $nota->id);

        $this->assertCount(1, $de_la_nota, 'La nota de credito tiene su asiento.');

        $this->assert_lineas($de_la_nota[0]->id, [
            '4.1'       => [605, 0],
            '1.1.03'    => [0, 605],
            '1.1.06.01' => [300, 0],
            '5.1'       => [0, 300],
        ], 'Asiento de la nota de credito');

        $this->assert_balancea($de_la_nota[0]->id);

        /* Comprobante de la nota: IVA debito contra Ventas. */
        $del_comprobante = $this->activos_de('afip_tickets', $ticket_de_la_nota->id);

        $this->assertCount(1, $del_comprobante, 'El comprobante de la nota tiene su asiento.');

        $this->assert_lineas($del_comprobante[0]->id, [
            '2.1.03' => [105, 0],
            '4.1'    => [0, 105],
        ], 'Asiento del comprobante de la nota de credito');

        /* Saldos del caso (debe - haber). */
        $this->assertEqualsWithDelta(605, $this->delta('1.1.03'), self::DELTA, 'Deudores 605 D');
        $this->assertEqualsWithDelta(-500, $this->delta('4.1'), self::DELTA, 'Ventas 500 H');
        $this->assertEqualsWithDelta(-105, $this->delta('2.1.03'), self::DELTA, 'IVA debito fiscal 105 H');
        $this->assertEqualsWithDelta(300, $this->delta('5.1'), self::DELTA, 'Costo de mercaderias vendidas 300 D');
    }

    /**
     * CA10: venta sin factura de 1.000 (costo 600) a cuenta corriente, borrada: el asiento original
     * queda `reversed`, existe un `reversal` con `reverses_entry_id` y las lineas invertidas, los saldos
     * de la venta vuelven a 0 y no queda ningun `active` para el origen.
     *
     * @group contabilidad
     * @test
     */
    public function test_borrar_venta_genera_contraasiento()
    {
        $this->activar_contabilidad();

        $articulo = $this->articulo_con_costo('zz Articulo venta anulada', 600);

        $venta = $this->venta_a_cuenta_corriente($articulo, 1, 1000);

        $this->procesar();

        $original = $this->activos_de('sales', $venta->id);

        $this->assertCount(1, $original, 'Precondicion: la venta tiene su asiento.');
        $this->assertEqualsWithDelta(1000, $this->delta('1.1.03'), self::DELTA, 'Precondicion: Deudores 1.000.');

        $this->avanzar_reloj();

        $this->deleteJson('api/sale/'.$venta->id)->assertStatus(200);

        $this->procesar();

        $asientos = $this->asientos_de('sales', $venta->id);

        $this->assertEquals(['reversed', 'reversal'], $asientos->pluck('status')->all(), 'El original queda revertido y aparece su contraasiento.');
        $this->assertCount(0, $this->activos_de('sales', $venta->id), 'No queda ningun asiento activo del origen.');
        $this->assertEquals($asientos[0]->id, (int) $asientos[1]->reverses_entry_id, 'El contraasiento apunta al original.');

        /* Las lineas del contraasiento son las del original con debe y haber invertidos. */
        $lineas_original = DB::table('journal_entry_lines')->where('journal_entry_id', $asientos[0]->id)->orderBy('accounting_account_id')->orderBy('id')->get();
        $lineas_reversal = DB::table('journal_entry_lines')->where('journal_entry_id', $asientos[1]->id)->orderBy('accounting_account_id')->orderBy('id')->get();

        $this->assertCount(count($lineas_original), $lineas_reversal, 'Mismo numero de lineas.');
        $this->assertGreaterThan(0, count($lineas_original));

        foreach ($lineas_original as $indice => $linea) {

            $this->assertEquals($linea->accounting_account_id, $lineas_reversal[$indice]->accounting_account_id, 'Misma cuenta.');
            $this->assertEqualsWithDelta((float) $linea->debit, (float) $lineas_reversal[$indice]->credit, self::DELTA, 'El debe del original es el haber del contraasiento.');
            $this->assertEqualsWithDelta((float) $linea->credit, (float) $lineas_reversal[$indice]->debit, self::DELTA, 'El haber del original es el debe del contraasiento.');
        }

        /* Saldos de la venta anulada: todo en 0. */
        $this->assertEqualsWithDelta(0, $this->delta('1.1.03'), self::DELTA, 'Deudores');
        $this->assertEqualsWithDelta(0, $this->delta('4.1'), self::DELTA, 'Ventas');
        $this->assertEqualsWithDelta(0, $this->delta('5.1'), self::DELTA, 'Costo de mercaderias vendidas');
        $this->assertEqualsWithDelta(0, $this->delta('1.1.06.01'), self::DELTA, 'Mercaderias');
    }
}
