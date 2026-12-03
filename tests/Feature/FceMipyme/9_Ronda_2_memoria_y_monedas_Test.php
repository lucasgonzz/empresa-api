<?php

namespace Tests\Feature\FceMipyme;

use Illuminate\Support\Facades\DB;

/**
 * FCE MiPyME con seguimiento (mision fce-mipyme), ronda 2 de revision.
 *
 *  - Memoria: el listado y el resumen NO leen `afip_tickets.request` ni `.response` (XML de ARCA). El vencimiento
 *    de pago se lee del pedido UNA vez, en el alta perezosa, y queda guardado en `fce_trackings`.
 *  - Monedas: el resumen no mezcla pesos con dolares. `summary.by_currency` trae, por codigo de moneda del
 *    comprobante (PES, DOL...), `due_soon {count, amount}`, `overdue {count, amount}` y `pending_total_amount`.
 *    Los conteos de primer nivel suman todas las monedas; los IMPORTES de primer nivel son solo de pesos (PES).
 *
 * IMPORTANTE (PHP 7.4): el codigo tiene que correr en PHP 7.4 (ver RESTRICCIONES.md de la mision).
 */
class Ronda_2_memoria_y_monedas_Test extends FceMipymeTestCase
{
    /**
     * Consultas SQL que corre un bloque de codigo.
     *
     * @param callable $bloque
     * @return array
     */
    protected function consultas_de($bloque)
    {
        $consultas = [];

        DB::listen(function ($query) use (&$consultas) {
            $consultas[] = $query->sql;
        });

        $bloque();

        return $consultas;
    }

    /**
     * El listado y el resumen, ya dada el alta, no leen el pedido ni la respuesta de ARCA de `afip_tickets` ni
     * hacen `select *` de esa tabla; las fechas siguen siendo las mismas.
     *
     * @group fce_mipyme
     * @test
     */
    public function test_el_listado_y_el_resumen_no_leen_el_xml_de_arca()
    {
        $esc = $this->escenario_base();

        $primera = $this->fila_de($esc['f1']);
        $primera_f2 = $this->fila_de($esc['f2']);

        $consultas = $this->consultas_de(function () use ($esc, &$despues, &$despues_f2) {
            $despues = $this->fila_de($esc['f1']);
            $despues_f2 = $this->fila_de($esc['f2']);
            $this->getJson('api/fce-trackings/summary')->assertStatus(200);
        });

        $this->assertGreaterThan(5, count($consultas), 'El listener midio de verdad.');

        $sobre_tickets = 0;

        foreach ($consultas as $sql) {

            if (strpos($sql, 'afip_tickets') === false) {
                continue;
            }

            $sobre_tickets++;

            $this->assertStringNotContainsString('`request`', $sql, 'No se lee el pedido a ARCA: '.$sql);
            $this->assertStringNotContainsString('`response`', $sql, 'No se lee la respuesta de ARCA: '.$sql);
            $this->assertDoesNotMatchRegularExpression('/select\s+\*/i', $sql, 'Sin select * de afip_tickets: '.$sql);
        }

        $this->assertGreaterThan(0, $sobre_tickets, 'Precondicion: se consulto afip_tickets.');

        $this->assertSame($primera['payment_due_date'], $despues['payment_due_date']);
        $this->assertSame('2026-12-01', $this->dia($despues['payment_due_date']), 'F1 conserva el vencimiento leido del pedido.');
        $this->assertFalse((bool) $despues['payment_due_date_estimated']);
        $this->assertSame('2026-12-20', $this->dia($despues_f2['payment_due_date']));
        $this->assertSame($primera_f2['acceptance_deadline'], $despues_f2['acceptance_deadline']);
        $this->assertSame('0009-00000015', $despues['number']);
    }

    /**
     * El vencimiento queda guardado en `fce_trackings` desde el alta: borrar el pedido del comprobante despues
     * no lo cambia.
     *
     * @group fce_mipyme
     * @test
     */
    public function test_el_vencimiento_se_guarda_en_el_alta()
    {
        $esc = $this->escenario_base();

        $this->listar()->assertStatus(200);

        DB::table('afip_tickets')->where('id', $esc['f1']->id)->update(['request' => null]);

        $fila = $this->fila_de($esc['f1']);

        $this->assertSame('2026-12-01', $this->dia($fila['payment_due_date']), 'Sale de lo guardado en el alta, no del XML.');
        $this->assertSame('2026-12-01', $this->dia(DB::table('fce_trackings')->where('afip_ticket_id', $esc['f1']->id)->value('payment_due_date')));
    }

    /**
     * El resumen separa los importes por moneda: una FCE en dolares vencida no se suma a los pesos.
     *
     * @group fce_mipyme
     * @test
     */
    public function test_el_resumen_separa_los_importes_por_moneda()
    {
        $esc = $this->escenario_base();

        $dolares = $this->sembrar_fce($this->venta_fce(1000), [
            'tipo' => 201, 'emision' => '2026-11-01', 'vto' => '20261201', 'numero' => 21, 'atributos' => ['moneda_id' => 'DOL'],
        ]);

        $fila = $this->fila_de($dolares);

        $this->assertSame('DOL', $fila['currency']);
        $this->assertSame('PES', $this->fila_de($esc['f1'])['currency']);

        $resumen = $this->getJson('api/fce-trackings/summary');

        $resumen->assertStatus(200);

        $this->assertSame(2, (int) $resumen->json('overdue.count'), 'El conteo de primer nivel suma las dos monedas.');
        $this->assertEqualsWithDelta(1500000, (float) $resumen->json('overdue.amount'), self::DELTA, 'El importe de primer nivel es solo de pesos.');
        $this->assertEqualsWithDelta(1800000, (float) $resumen->json('pending_total_amount'), self::DELTA, 'El pendiente de primer nivel es solo de pesos.');

        $this->assertSame(1, (int) $resumen->json('by_currency.PES.overdue.count'));
        $this->assertEqualsWithDelta(1500000, (float) $resumen->json('by_currency.PES.overdue.amount'), self::DELTA);
        $this->assertEqualsWithDelta(1800000, (float) $resumen->json('by_currency.PES.pending_total_amount'), self::DELTA);
        $this->assertSame(0, (int) $resumen->json('by_currency.PES.due_soon.count'));

        $this->assertSame(1, (int) $resumen->json('by_currency.DOL.overdue.count'));
        $this->assertEqualsWithDelta(1000, (float) $resumen->json('by_currency.DOL.overdue.amount'), self::DELTA);
        $this->assertEqualsWithDelta(1000, (float) $resumen->json('by_currency.DOL.pending_total_amount'), self::DELTA);
        $this->assertSame(0, (int) $resumen->json('by_currency.DOL.due_soon.count'));
        $this->assertEqualsWithDelta(0, (float) $resumen->json('by_currency.DOL.due_soon.amount'), self::DELTA);
    }
}
