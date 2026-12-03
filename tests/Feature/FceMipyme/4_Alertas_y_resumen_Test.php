<?php

namespace Tests\Feature\FceMipyme;

use Carbon\Carbon;

/**
 * FCE MiPyME con seguimiento (mision fce-mipyme) - CA10: las cuatro alertas (vencen en 7 dias, vencidas sin
 * cobrar, plazo de aceptacion por cumplirse, rechazadas sin nota de credito), sus filtros y el resumen con
 * conteos e importes exactos.
 *
 * IMPORTANTE (PHP 7.4): el codigo tiene que correr en PHP 7.4 (ver RESTRICCIONES.md de la mision).
 */
class Alertas_y_resumen_Test extends FceMipymeTestCase
{
    /**
     * Ids de comprobante de las filas de una lista, ordenados.
     *
     * @param \Illuminate\Testing\TestResponse $respuesta
     * @return array
     */
    protected function tickets_de($respuesta)
    {
        $respuesta->assertStatus(200);

        $ids = array_map('intval', array_column($respuesta->json('models'), 'afip_ticket_id'));

        sort($ids);

        return $ids;
    }

    /**
     * CA10: hoy 03/12 F1 esta 'overdue' (y solo eso). Con hoy 15/12 F2 esta 'due_soon' (vence 20/12) y
     * 'acceptance_soon' (plazo 20/12), y F1 rechazada sin nota de credito suma 'rejected_without_credit_note'.
     * Cada alerta se puede usar como filtro.
     *
     * @group fce_mipyme
     * @test
     */
    public function test_vencidas_por_vencer_aceptacion_y_rechazadas()
    {
        $esc = $this->escenario_base();

        $f1 = $this->fila_de($esc['f1']);
        $f2 = $this->fila_de($esc['f2']);

        $this->assertSame(['overdue'], $f1['alerts'], 'Hoy F1 solo esta vencida (su plazo de aceptacion ya paso: es tacita).');
        $this->assertSame([], $f2['alerts'], 'Hoy F2 vence en 17 dias: sin alertas.');

        $this->assertSame([(int) $esc['f1']->id], $this->tickets_de($this->listar('?alert=overdue')));
        $this->assertSame([], $this->tickets_de($this->listar('?alert=due_soon')));

        /* Pasan 12 dias. */
        Carbon::setTestNow(Carbon::parse('2026-12-15 10:00:00'));

        $id_f1 = $this->seguimiento_id($esc['f1']);

        $this->accionar($id_f1, 'reject', ['date' => '2026-12-10', 'reason' => 'No es lo que pedimos'])->assertStatus(200);

        $f1 = $this->fila_de($esc['f1']);
        $f2 = $this->fila_de($esc['f2']);

        $alertas_f1 = $f1['alerts'];
        $alertas_f2 = $f2['alerts'];

        sort($alertas_f1);
        sort($alertas_f2);

        $this->assertSame(['overdue', 'rejected_without_credit_note'], $alertas_f1, 'F1: vencida y rechazada sin nota de credito.');
        $this->assertSame(['acceptance_soon', 'due_soon'], $alertas_f2, 'F2: vence el 20/12 y su plazo de aceptacion tambien.');

        $this->assertSame([(int) $esc['f2']->id], $this->tickets_de($this->listar('?alert=due_soon')));
        $this->assertSame([(int) $esc['f2']->id], $this->tickets_de($this->listar('?alert=acceptance_soon')));
        $this->assertSame([(int) $esc['f1']->id], $this->tickets_de($this->listar('?alert=overdue')));
        $this->assertSame([(int) $esc['f1']->id], $this->tickets_de($this->listar('?alert=rejected_without_credit_note')));

        /* Con la nota de credito por el total, la rechazada deja de alertar. */
        $this->sembrar_nc_de_fce($esc['f1'], 1500000, 'A');

        $this->assertSame([], $this->fila_de($esc['f1'])['alerts']);
        $this->assertSame([], $this->tickets_de($this->listar('?alert=rejected_without_credit_note')));
    }

    /**
     * Una factura cobrada del todo no alerta nunca, aunque haya vencido o venza esta semana.
     *
     * @group fce_mipyme
     * @test
     */
    public function test_una_factura_cobrada_no_alerta()
    {
        $esc = $this->escenario_base();

        $this->cobrar_en_efectivo($esc['cliente_f1'], 1500000);

        $f1 = $this->fila_de($esc['f1']);

        $this->assertSame('collected', $f1['collection']);
        $this->assertSame([], $f1['alerts'], 'Cobrada: sin alertas de vencimiento.');
        $this->assertSame([], $this->tickets_de($this->listar('?alert=overdue')));

        Carbon::setTestNow(Carbon::parse('2026-12-15 10:00:00'));

        $this->cobrar_en_efectivo($esc['cliente_f2'], 300000);

        $this->assertSame([], $this->fila_de($esc['f2'])['alerts'], 'F2 cobrada antes de vencer: tampoco avisa que vence.');
    }

    /**
     * CA10: `GET api/fce-trackings/summary` con conteos e importes exactos. Los importes son lo pendiente de cobro.
     *
     * @group fce_mipyme
     * @test
     */
    public function test_summary_con_importes()
    {
        $esc = $this->escenario_base();

        $hoy = $this->getJson('api/fce-trackings/summary');

        $hoy->assertStatus(200);
        $this->assertSame(0, (int) $hoy->json('due_soon.count'));
        $this->assertEqualsWithDelta(0, (float) $hoy->json('due_soon.amount'), self::DELTA);
        $this->assertSame(1, (int) $hoy->json('overdue.count'));
        $this->assertEqualsWithDelta(1500000, (float) $hoy->json('overdue.amount'), self::DELTA);
        $this->assertSame(0, (int) $hoy->json('acceptance_soon.count'));
        $this->assertSame(0, (int) $hoy->json('rejected_without_credit_note.count'));
        $this->assertEqualsWithDelta(1800000, (float) $hoy->json('pending_total_amount'), self::DELTA, 'Pendiente de cobro: F1 1.500.000 + F2 300.000.');

        /* Pasan 12 dias, F1 se rechaza y se cobran 600.000 de F1. */
        Carbon::setTestNow(Carbon::parse('2026-12-15 10:00:00'));

        $this->accionar($this->seguimiento_id($esc['f1']), 'reject', ['date' => '2026-12-10', 'reason' => 'No es lo que pedimos'])->assertStatus(200);
        $this->cobrar_en_efectivo($esc['cliente_f1'], 600000);

        $despues = $this->getJson('api/fce-trackings/summary');

        $despues->assertStatus(200);
        $this->assertSame(1, (int) $despues->json('due_soon.count'));
        $this->assertEqualsWithDelta(300000, (float) $despues->json('due_soon.amount'), self::DELTA);
        $this->assertSame(1, (int) $despues->json('overdue.count'));
        $this->assertEqualsWithDelta(900000, (float) $despues->json('overdue.amount'), self::DELTA, 'La vencida cuenta solo lo que falta cobrar.');
        $this->assertSame(1, (int) $despues->json('acceptance_soon.count'));
        $this->assertSame(1, (int) $despues->json('rejected_without_credit_note.count'));
        $this->assertEqualsWithDelta(1200000, (float) $despues->json('pending_total_amount'), self::DELTA, 'Pendiente de cobro: F1 900.000 + F2 300.000.');

        /* La nota de credito por el total saca a F1 de todo. */
        $this->sembrar_nc_de_fce($esc['f1'], 1500000, 'A');

        $final = $this->getJson('api/fce-trackings/summary');

        $this->assertSame(0, (int) $final->json('overdue.count'));
        $this->assertSame(0, (int) $final->json('rejected_without_credit_note.count'));
        $this->assertEqualsWithDelta(300000, (float) $final->json('pending_total_amount'), self::DELTA, 'Una factura anulada no suma al pendiente.');
    }

    /**
     * El resumen y la lista se filtran por fechas de emision, cliente y paginan con `per_page`.
     *
     * @group fce_mipyme
     * @test
     */
    public function test_filtros_por_cliente_fecha_y_pagina()
    {
        $esc = $this->escenario_base();

        $por_cliente = $this->listar('?client_id='.$esc['cliente_f2']->id);
        $this->assertSame([(int) $esc['f2']->id], $this->tickets_de($por_cliente));

        $desde = $this->listar('?from=2026-11-10');
        $this->assertSame([(int) $esc['f2']->id], $this->tickets_de($desde), 'F1 se emitio el 01/11, F2 el 20/11.');

        $hasta = $this->listar('?until=2026-11-10');
        $this->assertSame([(int) $esc['f1']->id], $this->tickets_de($hasta));

        $pagina = $this->listar('?per_page=1&page=2');
        $pagina->assertStatus(200);
        $this->assertSame([(int) $esc['f2']->id], array_map('intval', array_column($pagina->json('models'), 'afip_ticket_id')), 'La segunda pagina de una por pagina es F2.');
        $this->assertSame(2, (int) $pagina->json('total'));
        $this->assertSame(2, (int) $pagina->json('last_page'));
    }
}
