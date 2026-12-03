<?php

namespace Tests\Feature\FceMipyme;

use Illuminate\Support\Facades\DB;

/**
 * FCE MiPyME con seguimiento (mision fce-mipyme) - CA13: con contabilidad activa el seguimiento NO asienta nada
 * por si mismo (aceptar, rechazar y transmitir son estados), el cobro asienta por la cuenta corriente (Caja contra
 * Deudores) y el rechazo seguido de la nota de credito de FCE neutraliza Deudores, Ventas e IVA debito fiscal.
 *
 * IMPORTANTE (PHP 7.4): el codigo tiene que correr en PHP 7.4 (ver RESTRICCIONES.md de la mision).
 */
class Contabilidad_cobro_y_rechazo_Test extends FceMipymeTestCase
{
    /**
     * Venta FCE de 121.000 (IVA 21.000) a cuenta corriente, con su comprobante 201 autorizado de hoy.
     *
     * @return array  Claves: venta, ticket, cliente, articulo.
     */
    protected function fce_de_121000()
    {
        $cliente = $this->cliente_con_cuit('zz Cliente FCE contable');

        $articulo = $this->articulo_con_costo('zz Articulo FCE contable', 60000);

        $venta = $this->venta_a_cuenta_corriente($articulo, 1, 121000, $cliente)->fresh();

        $ticket = $this->sembrar_fce($venta, [
            'tipo' => 201, 'emision' => '2026-12-03', 'vto' => '20270102', 'numero' => 90, 'importe_iva' => 21000,
        ]);

        return ['venta' => $venta, 'ticket' => $ticket, 'cliente' => $cliente, 'articulo' => $articulo];
    }

    /**
     * Cantidad de asientos y de eventos de la bandeja del dueño.
     *
     * @return array
     */
    protected function foto_contable()
    {
        $dueno = $this->usuario()->id;

        return [
            DB::table('journal_entries')->where('user_id', $dueno)->count(),
            DB::table('accounting_events')->where('user_id', $dueno)->count(),
        ];
    }

    /**
     * Todos los asientos del dueño balancean.
     *
     * @return void
     */
    protected function assert_todos_balancean()
    {
        $ids = DB::table('journal_entries')->where('user_id', $this->usuario()->id)->pluck('id');

        $this->assertGreaterThan(0, count($ids));

        foreach ($ids as $id) {
            $this->assert_balancea($id);
        }
    }

    /**
     * CA13 (a): aceptar, rechazar, volver a pendiente, transmitir y deshacer no crean asientos ni eventos contables.
     *
     * @group fce_mipyme
     * @test
     */
    public function test_estados_no_asientan()
    {
        $this->activar_contabilidad();

        $fce = $this->fce_de_121000();

        $this->procesar();

        $id = $this->seguimiento_id($fce['ticket']);

        $antes = $this->foto_contable();

        $this->assertGreaterThan(0, $antes[0], 'Precondicion: la venta y la factura ya tienen sus asientos.');

        $this->accionar($id, 'accept', ['date' => '2026-12-01'])->assertStatus(200);
        $this->accionar($id, 'reject', ['date' => '2026-12-02', 'reason' => 'Faltantes'])->assertStatus(200);
        $this->accionar($id, 'reset_pending')->assertStatus(200);
        $this->accionar($id, 'transfer_to_agent', ['date' => '2026-12-02'])->assertStatus(200);
        $this->accionar($id, 'undo_transfer')->assertStatus(200);
        $this->accionar($id, 'notes', ['notes' => 'Seguimiento con el comprador'])->assertStatus(200);

        $this->procesar();

        $this->assertSame($antes, $this->foto_contable(), 'Marcar estados no genera asientos ni eventos contables.');
        $this->assertSame(6, DB::table('fce_tracking_events')->where('fce_tracking_id', $id)->count(), 'Las seis acciones si dejaron su evento de seguimiento.');
        $this->assert_todos_balancean();
    }

    /**
     * CA13 (b): el cobro de 121.000 por cuenta corriente asienta Caja contra Deudores (asiento del pago, que ya
     * existia) y el seguimiento pasa a 'collected'.
     *
     * @group fce_mipyme
     * @test
     */
    public function test_cobro_asienta()
    {
        $this->activar_contabilidad();

        $fce = $this->fce_de_121000();

        $caja = $this->crear_caja_abierta('Caja FCE contable');

        $this->procesar();

        $this->assertSame('uncollected', $this->fila_de($fce['ticket'])['collection']);

        $this->tomar_foto_de_saldos();

        $pago = $this->cobrar_en_efectivo($fce['cliente'], 121000, $caja);

        $this->procesar();

        $this->assertEqualsWithDelta(-121000, $this->delta('1.1.03'), self::DELTA, 'Deudores baja 121.000 con el cobro.');
        $this->assertEqualsWithDelta(121000, $this->delta_por_nombre('Caja FCE contable'), self::DELTA, 'La caja sube 121.000.');

        $asientos = $this->activos_de('current_acounts', $pago->id);

        $this->assertCount(1, $asientos, 'El cobro tiene su asiento (el de siempre).');
        $this->assert_balancea($asientos[0]->id);

        $fila = $this->fila_de($fce['ticket']);

        $this->assertSame('collected', $fila['collection']);
        $this->assertFalse((bool) $fila['overdue']);
        $this->assertSame([], $fila['alerts']);
        $this->assert_todos_balancean();
    }

    /**
     * CA13 (c): rechazada y anulada con la nota de credito de FCE (203, IVA 21.000) por Devoluciones: Deudores,
     * Ventas e IVA debito fiscal quedan netos en 0, el seguimiento queda `cancelled_by_credit_note` y sin alertas.
     *
     * @group fce_mipyme
     * @test
     */
    public function test_rechazo_con_nc_neutraliza()
    {
        $this->activar_contabilidad();

        $fce = $this->fce_de_121000();

        $this->procesar();

        $id = $this->seguimiento_id($fce['ticket']);

        $this->accionar($id, 'reject', ['date' => '2026-12-03', 'reason' => 'La mercadería no es la pedida'])->assertStatus(200);

        $fila = $this->fila_de($fce['ticket']);

        $this->assertSame('rejected', $fila['acceptance']);
        $this->assertContains('rejected_without_credit_note', $fila['alerts'], 'Antes de la nota de credito avisa que falta emitirla.');

        $nota = $this->devolver_unidades($fce['venta'], $fce['articulo'], 1, 1, 121000);

        $ticket_de_la_nota = $this->facturar_nota_de_credito($nota, $fce['venta'], 21000);

        /* La nota es la de FCE: tipo 203 y vinculada con la factura que anula. */
        $ticket_de_la_nota->update(['cbte_tipo' => '203', 'sale_afip_ticket_id' => $fce['ticket']->id]);

        $this->procesar();

        $this->assertEqualsWithDelta(0, $this->delta('1.1.03'), self::DELTA, 'Deudores neto 0.');
        $this->assertEqualsWithDelta(0, $this->delta('4.1'), self::DELTA, 'Ventas neto 0.');
        $this->assertEqualsWithDelta(0, $this->delta('2.1.03'), self::DELTA, 'IVA debito fiscal neto 0.');

        $fila = $this->fila_de($fce['ticket']);

        $this->assertTrue((bool) $fila['cancelled_by_credit_note']);
        $this->assertSame([], $fila['alerts'], 'Anulada por la nota de credito: ya no hay nada que reclamar.');
        $this->assertSame('rejected', $fila['acceptance'], 'El estado frente al comprador sigue siendo el registrado.');
        $this->assertCount(1, $this->listar()->json('models'), 'La nota de credito no suma una fila.');
        $this->assert_todos_balancean();
    }
}
