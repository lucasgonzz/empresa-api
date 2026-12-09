<?php

namespace Tests\Feature\FceMipyme;

use App\Models\CurrentAcount;
use App\Models\Sale;
use Illuminate\Support\Facades\DB;

/**
 * FCE MiPyME con seguimiento (mision fce-mipyme) - CA6 a CA9: el cobro se CALCULA desde la cuenta corriente del
 * cliente (nunca se registra plata desde el seguimiento), las FCE sobre ventas sin cuenta corriente se marcan a
 * mano, la venta consolidada junta las deudas de las ventas originales y una nota de credito por el total anula la FCE.
 *
 * IMPORTANTE (PHP 7.4): el codigo tiene que correr en PHP 7.4 (ver RESTRICCIONES.md de la mision).
 */
class Cobro_y_anulacion_Test extends FceMipymeTestCase
{
    /**
     * CA6: F1 debe 1.500.000. Sin cobros 'uncollected'; con un pago de 600.000 por `POST api/current-acount/pago`
     * 'partial' (cobrado 600.000, pendiente 900.000, vencida); con 900.000 mas 'collected' y ya no vencida.
     * El seguimiento no tiene ningun endpoint que registre plata.
     *
     * @group fce_mipyme
     * @test
     */
    public function test_cobro_parcial_y_total_desde_cuenta_corriente()
    {
        $esc = $this->escenario_base();

        $deuda = CurrentAcount::where('sale_id', $esc['venta_f1']->id)->first();

        $this->assertNotNull($deuda, 'Precondicion: la venta dejo su deuda en cuenta corriente.');
        $this->assertEqualsWithDelta(1500000, (float) $deuda->debe, self::DELTA);

        $f1 = $this->fila_de($esc['f1']);

        $this->assertSame('uncollected', $f1['collection']);
        $this->assertEqualsWithDelta(0, (float) $f1['collected_amount'], self::DELTA);
        $this->assertEqualsWithDelta(1500000, (float) $f1['pending_amount'], self::DELTA);
        $this->assertTrue((bool) $f1['overdue'], 'Vencio el 01/12 y hoy es 03/12.');
        $this->assertSame(-2, (int) $f1['days_to_due'], 'Dos dias de atraso.');

        $this->cobrar_en_efectivo($esc['cliente_f1'], 600000);

        $this->assertSame('pagandose', CurrentAcount::find($deuda->id)->status, 'Precondicion: el pago quedo aplicado a la deuda de F1.');

        $f1 = $this->fila_de($esc['f1']);

        $this->assertSame('partial', $f1['collection']);
        $this->assertEqualsWithDelta(600000, (float) $f1['collected_amount'], self::DELTA);
        $this->assertEqualsWithDelta(900000, (float) $f1['pending_amount'], self::DELTA);
        $this->assertTrue((bool) $f1['overdue']);

        $this->cobrar_en_efectivo($esc['cliente_f1'], 900000);

        $f1 = $this->fila_de($esc['f1']);

        $this->assertSame('collected', $f1['collection']);
        $this->assertEqualsWithDelta(0, (float) $f1['pending_amount'], self::DELTA);
        $this->assertFalse((bool) $f1['overdue'], 'Cobrada del todo: no esta vencida.');

        $this->assertSame('uncollected', $this->fila_de($esc['f2'])['collection'], 'El cobro de F1 no toca a F2.');

        /* No hay alta ni cobro desde el seguimiento. */
        $this->assertContains($this->postJson('api/fce-trackings', ['afip_ticket_id' => $esc['f2']->id])->getStatusCode(), [404, 405]);
    }

    /**
     * CA7: una FCE sobre una venta de contado (sin deuda) es 'no_account'; `mark_collected` la pasa a 'collected'
     * con la fecha y `unmark_collected` la devuelve.
     *
     * @group fce_mipyme
     * @test
     */
    public function test_sin_cuenta_corriente_se_marca_a_mano()
    {
        $venta = $this->venta_de_contado_fce(80000);

        $ticket = $this->sembrar_fce($venta, ['tipo' => 201, 'emision' => '2026-11-25', 'vto' => '20261225', 'numero' => 50]);

        $fila = $this->fila_de($ticket);

        $this->assertSame('no_account', $fila['collection']);

        $marcar = $this->accionar($fila['id'], 'mark_collected', ['date' => '2026-12-02']);

        $marcar->assertStatus(200);
        $this->assertSame('collected', $marcar->json('model.collection'));
        $this->assertSame('2026-12-02', $this->dia($marcar->json('model.manual_collected_at')));
        $this->assertSame('2026-12-02', $this->dia(DB::table('fce_trackings')->where('id', $fila['id'])->value('manual_collected_at')));
        $this->assertFalse((bool) $marcar->json('model.overdue'));

        $desmarcar = $this->accionar($fila['id'], 'unmark_collected');

        $desmarcar->assertStatus(200);
        $this->assertSame('no_account', $desmarcar->json('model.collection'));
        $this->assertNull(DB::table('fce_trackings')->where('id', $fila['id'])->value('manual_collected_at'));

        $acciones = DB::table('fce_tracking_events')->where('fce_tracking_id', $fila['id'])->orderBy('id')->pluck('action')->all();

        $this->assertSame(['mark_collected', 'unmark_collected'], $acciones);
    }

    /**
     * CA7: con cuenta corriente el cobro NO se marca a mano: 422 con el texto exacto y la fila sin cambios.
     *
     * @group fce_mipyme
     * @test
     */
    public function test_con_cuenta_corriente_no_se_marca_a_mano_422()
    {
        $esc = $this->escenario_base();

        $id = $this->seguimiento_id($esc['f1']);

        $respuesta = $this->accionar($id, 'mark_collected', ['date' => '2026-12-02']);

        $respuesta->assertStatus(422);
        $this->assertSame(self::MSJ_COBRO_EN_CUENTA_CORRIENTE, $respuesta->json('message'));
        $this->assertNull(DB::table('fce_trackings')->where('id', $id)->value('manual_collected_at'));
        $this->assertSame('uncollected', $this->fila_de($esc['f1'])['collection']);
        $this->assertSame(0, DB::table('fce_tracking_events')->where('fce_tracking_id', $id)->count(), 'Una accion rechazada no deja evento.');
    }

    /**
     * CA8: una FCE sobre una venta consolidada (contenedora sin deuda propia) agrega las deudas de las dos ventas
     * originales de 100.000: cobrar una es 'partial' (100.000 / 100.000) y cobrar la otra es 'collected'.
     *
     * @group fce_mipyme
     * @test
     */
    public function test_venta_consolidada_agrega_las_deudas_originales()
    {
        $cliente = $this->cliente_con_cuit('zz Cliente consolidado FCE');

        $primera = $this->venta_fce(100000, $cliente);
        $segunda = $this->venta_fce(100000, $cliente);

        $contenedora = Sale::create([
            'user_id' => $this->usuario()->id, 'num' => 9150000 + $primera->id, 'client_id' => $cliente->id,
            'total' => 200000, 'sub_total' => 200000, 'moneda_id' => 1, 'descuento' => 0,
            'terminada' => 1, 'is_cerrada' => 0, 'save_current_acount' => 0, 'omitir_en_cuenta_corriente' => 1,
            'is_consolidacion_facturacion' => 1,
        ]);

        Sale::whereIn('id', [$primera->id, $segunda->id])->update(['consolidacion_facturacion_id' => $contenedora->id]);

        $this->assertSame(0, CurrentAcount::where('sale_id', $contenedora->id)->count(), 'Precondicion: la contenedora no tiene deuda propia.');
        $this->assertEqualsWithDelta(200000, (float) CurrentAcount::whereIn('sale_id', [$primera->id, $segunda->id])->sum('debe'), self::DELTA);
        $this->assertCount(2, Sale::find($contenedora->id)->ventas_consolidadas, 'Precondicion: la contenedora agrupa a las dos.');

        $ticket = $this->sembrar_fce($contenedora, ['tipo' => 201, 'emision' => '2026-11-25', 'vto' => '20261225', 'numero' => 60, 'total' => 200000]);

        $fila = $this->fila_de($ticket);

        $this->assertSame('uncollected', $fila['collection']);
        $this->assertEqualsWithDelta(200000, (float) $fila['pending_amount'], self::DELTA);

        $this->cobrar_en_efectivo($cliente, 100000);

        $fila = $this->fila_de($ticket);

        $this->assertSame('partial', $fila['collection']);
        $this->assertEqualsWithDelta(100000, (float) $fila['collected_amount'], self::DELTA);
        $this->assertEqualsWithDelta(100000, (float) $fila['pending_amount'], self::DELTA);

        $this->cobrar_en_efectivo($cliente, 100000);

        $fila = $this->fila_de($ticket);

        $this->assertSame('collected', $fila['collection']);
        $this->assertEqualsWithDelta(0, (float) $fila['pending_amount'], self::DELTA);
    }

    /**
     * CA9: notas de credito autorizadas (203 de una 201) que suman el total de la FCE la anulan; si suman menos
     * (anulacion parcial) la FCE sigue viva con sus alertas. Una nota rechazada por ARCA no cuenta.
     *
     * @group fce_mipyme
     * @test
     */
    public function test_nota_de_credito_total_anula_y_parcial_no()
    {
        $esc = $this->escenario_base();

        $this->assertFalse((bool) $this->fila_de($esc['f1'])['cancelled_by_credit_note'], 'Precondicion: sin notas no esta anulada.');

        /* Parcial: 500.000 autorizada + 1.000.000 rechazada por ARCA (no cuenta). */
        $this->sembrar_nc_de_fce($esc['f1'], 500000, 'A');
        $this->sembrar_nc_de_fce($esc['f1'], 1000000, 'R');

        $f1 = $this->fila_de($esc['f1']);

        $this->assertFalse((bool) $f1['cancelled_by_credit_note'], 'Con 500.000 de 1.500.000 la anulacion es parcial.');
        $this->assertContains('overdue', $f1['alerts'], 'Sigue con alertas: esta vencida y sin cobrar.');

        /* Total: otra nota autorizada por 1.000.000 completa los 1.500.000. */
        $this->sembrar_nc_de_fce($esc['f1'], 1000000, 'A');

        $f1 = $this->fila_de($esc['f1']);

        $this->assertTrue((bool) $f1['cancelled_by_credit_note']);
        $this->assertSame([], $f1['alerts'], 'Anulada: sin alertas.');
        $this->assertFalse((bool) $f1['overdue'], 'Anulada: ya no se la reclama como vencida.');

        /* F2 no se toca. */
        $this->assertFalse((bool) $this->fila_de($esc['f2'])['cancelled_by_credit_note']);

        /* La nota de credito no es una FCE: sigue habiendo solo dos filas. */
        $this->assertCount(2, $this->listar()->json('models'));
    }
}
