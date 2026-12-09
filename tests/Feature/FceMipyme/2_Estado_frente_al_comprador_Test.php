<?php

namespace Tests\Feature\FceMipyme;

use Illuminate\Support\Facades\DB;

/**
 * FCE MiPyME con seguimiento (mision fce-mipyme) - CA3, CA4 y CA5: estado de cada FCE frente al comprador.
 * La aceptacion tacita se CALCULA al leer (no se escribe), aceptar / rechazar / volver a pendiente dejan un
 * evento cada uno, y "transmitida al agente de deposito colectivo" se registra y se deshace.
 *
 * IMPORTANTE (PHP 7.4): el codigo tiene que correr en PHP 7.4 (ver RESTRICCIONES.md de la mision).
 */
class Estado_frente_al_comprador_Test extends FceMipymeTestCase
{
    /**
     * CA3: F1 (plazo vencido el 01/12) sin registrar nada es 'tacit'; F2 (plazo 20/12) 'pending'. El filtro
     * `acceptance=tacit` devuelve solo F1 y la fila guardada sigue 'pending' (la tacita no se escribe).
     *
     * @group fce_mipyme
     * @test
     */
    public function test_aceptacion_tacita_calculada_y_filtrable()
    {
        $esc = $this->escenario_base();

        $f1 = $this->fila_de($esc['f1']);
        $f2 = $this->fila_de($esc['f2']);

        $this->assertSame('tacit', $f1['acceptance'], 'F1: paso el plazo de aceptacion sin respuesta.');
        $this->assertSame('pending', $f2['acceptance'], 'F2: todavia esta en plazo.');

        $tacitas = $this->listar('?acceptance=tacit');
        $tacitas->assertStatus(200);
        $this->assertSame([(int) $esc['f1']->id], array_map('intval', array_column($tacitas->json('models'), 'afip_ticket_id')));

        $pendientes = $this->listar('?acceptance=pending');
        $pendientes->assertStatus(200);
        $this->assertSame([(int) $esc['f2']->id], array_map('intval', array_column($pendientes->json('models'), 'afip_ticket_id')));

        $this->assertSame('pending', DB::table('fce_trackings')->where('afip_ticket_id', $esc['f1']->id)->value('acceptance_status'), 'La aceptacion tacita no se escribe en la base.');
    }

    /**
     * Lo que el usuario registro gana sobre la tacita: una FCE vencida que se anota como rechazada queda rechazada.
     *
     * @group fce_mipyme
     * @test
     */
    public function test_lo_registrado_gana_sobre_la_aceptacion_tacita()
    {
        $esc = $this->escenario_base();

        $id = $this->seguimiento_id($esc['f1']);

        $respuesta = $this->accionar($id, 'reject', ['date' => '2026-11-30', 'reason' => 'Mercadería con faltantes']);

        $respuesta->assertStatus(200);
        $this->assertSame('rejected', $respuesta->json('model.acceptance'));
        $this->assertSame('rejected', $this->fila_de($esc['f1'])['acceptance'], 'Aunque haya pasado el plazo, manda lo registrado.');
        $this->assertSame([(int) $esc['f1']->id], array_map('intval', array_column($this->listar('?acceptance=rejected')->json('models'), 'afip_ticket_id')));
        $this->assertSame([], $this->listar('?acceptance=tacit')->json('models'), 'Ya no es tacita.');
    }

    /**
     * CA4: aceptar con fecha, rechazar con motivo y volver a pendiente. Cada accion deja un evento con el estado
     * de origen y de destino; el detalle los muestra en orden.
     *
     * @group fce_mipyme
     * @test
     */
    public function test_aceptar_rechazar_y_volver_a_pendiente_con_historial()
    {
        $esc = $this->escenario_base();

        $id = $this->seguimiento_id($esc['f2']);

        $aceptar = $this->accionar($id, 'accept', ['date' => '2026-11-25']);

        $aceptar->assertStatus(200);
        $this->assertSame('accepted', $aceptar->json('model.acceptance'));
        $this->assertSame('2026-11-25', $this->dia($aceptar->json('model.acceptance_status_date')));
        $this->assertSame('accepted', DB::table('fce_trackings')->where('id', $id)->value('acceptance_status'));
        $this->assertSame('2026-11-25', $this->dia(DB::table('fce_trackings')->where('id', $id)->value('acceptance_status_date')));

        $eventos = DB::table('fce_tracking_events')->where('fce_tracking_id', $id)->orderBy('id')->get();

        $this->assertCount(1, $eventos, 'Aceptar deja un evento.');
        $this->assertSame('pending', $eventos[0]->from_status);
        $this->assertSame('accepted', $eventos[0]->to_status);
        $this->assertSame($this->usuario()->id, (int) $eventos[0]->user_id);

        $rechazar = $this->accionar($id, 'reject', ['date' => '2026-11-26', 'reason' => 'Mercadería con faltantes']);

        $rechazar->assertStatus(200);
        $this->assertSame('rejected', $rechazar->json('model.acceptance'));
        $this->assertSame('Mercadería con faltantes', $rechazar->json('model.rejection_reason'));
        $this->assertSame('Mercadería con faltantes', DB::table('fce_trackings')->where('id', $id)->value('rejection_reason'));

        $volver = $this->accionar($id, 'reset_pending');

        $volver->assertStatus(200);
        $this->assertSame('pending', $volver->json('model.acceptance'));
        $this->assertSame('pending', DB::table('fce_trackings')->where('id', $id)->value('acceptance_status'));

        $detalle = $this->getJson('api/fce-trackings/'.$id);

        $detalle->assertStatus(200);

        $historial = $detalle->json('model.events');

        $this->assertCount(3, $historial, 'El detalle muestra los tres eventos.');
        $this->assertSame(['accept', 'reject', 'reset_pending'], array_column($historial, 'action'), 'En orden cronologico.');
        $this->assertSame(['pending', 'accepted', 'rejected'], array_column($historial, 'from_status'));
        $this->assertSame(['accepted', 'rejected', 'pending'], array_column($historial, 'to_status'));
        $this->assertSame((int) $esc['f2']->id, (int) $detalle->json('model.afip_ticket_id'));
    }

    /**
     * CA5: marcar la FCE como transmitida a un agente de deposito colectivo. Sin nombre usa 'Caja de Valores'; con
     * nombre guarda el nombre; deshacer la vuelve a 0. Cada paso deja su evento.
     *
     * @group fce_mipyme
     * @test
     */
    public function test_transmitida_a_agente_de_deposito_y_deshacer()
    {
        $esc = $this->escenario_base();

        $id = $this->seguimiento_id($esc['f2']);

        $this->assertFalse((bool) $this->fila_de($esc['f2'])['transferred_to_agent'], 'Precondicion: no esta transmitida.');

        $transmitir = $this->accionar($id, 'transfer_to_agent', ['date' => '2026-11-28']);

        $transmitir->assertStatus(200);
        $this->assertTrue((bool) $transmitir->json('model.transferred_to_agent'));
        $this->assertSame('Caja de Valores', $transmitir->json('model.agent_name'), 'Sin nombre usa el agente por defecto.');
        $this->assertSame('2026-11-28', $this->dia($transmitir->json('model.transferred_at')));

        $fila = DB::table('fce_trackings')->where('id', $id)->first();

        $this->assertSame(1, (int) $fila->transferred_to_agent);
        $this->assertSame('Caja de Valores', $fila->agent_name);

        $deshacer = $this->accionar($id, 'undo_transfer');

        $deshacer->assertStatus(200);
        $this->assertFalse((bool) $deshacer->json('model.transferred_to_agent'));
        $this->assertSame(0, (int) DB::table('fce_trackings')->where('id', $id)->value('transferred_to_agent'));

        $con_nombre = $this->accionar($id, 'transfer_to_agent', ['date' => '2026-11-29', 'agent_name' => 'Bolsa de Comercio de Rosario']);

        $con_nombre->assertStatus(200);
        $this->assertSame('Bolsa de Comercio de Rosario', $con_nombre->json('model.agent_name'));

        $acciones = DB::table('fce_tracking_events')->where('fce_tracking_id', $id)->orderBy('id')->pluck('action')->all();

        $this->assertSame(['transfer_to_agent', 'undo_transfer', 'transfer_to_agent'], $acciones, 'Cada paso deja su evento.');
    }
}
