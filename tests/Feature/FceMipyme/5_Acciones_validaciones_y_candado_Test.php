<?php

namespace Tests\Feature\FceMipyme;

use Illuminate\Support\Facades\DB;

/**
 * FCE MiPyME con seguimiento (mision fce-mipyme) - CA11 y CA12: validaciones con mensaje claro (nunca un 500),
 * seguimientos de otro dueño invisibles y acciones repetidas que no duplican nada (la fila se bloquea con
 * `lockForUpdate` dentro de una transaccion).
 *
 * IMPORTANTE (PHP 7.4): el codigo tiene que correr en PHP 7.4 (ver RESTRICCIONES.md de la mision).
 */
class Acciones_validaciones_y_candado_Test extends FceMipymeTestCase
{
    /**
     * CA11: rechazar sin motivo, con una fecha futura, una accion desconocida y la falta de accion dan 422 con
     * mensaje; ninguna respuesta es 500 y ninguna deja evento ni cambia la fila.
     *
     * @group fce_mipyme
     * @test
     */
    public function test_validaciones_con_mensaje_claro()
    {
        $esc = $this->escenario_base();

        $id = $this->seguimiento_id($esc['f2']);

        $sin_motivo = $this->accionar($id, 'reject', ['date' => '2026-12-01']);
        $sin_motivo->assertStatus(422);
        $this->assertSame(self::MSJ_SIN_MOTIVO, $sin_motivo->json('message'));

        $motivo_en_blanco = $this->accionar($id, 'reject', ['date' => '2026-12-01', 'reason' => '   ']);
        $motivo_en_blanco->assertStatus(422);
        $this->assertSame(self::MSJ_SIN_MOTIVO, $motivo_en_blanco->json('message'));

        $fecha_futura = $this->accionar($id, 'accept', ['date' => '2026-12-10']);
        $fecha_futura->assertStatus(422);
        $this->assertSame(self::MSJ_FECHA_FUTURA, $fecha_futura->json('message'));

        $rechazo_futuro = $this->accionar($id, 'reject', ['date' => '2026-12-10', 'reason' => 'Faltantes']);
        $rechazo_futuro->assertStatus(422);
        $this->assertSame(self::MSJ_FECHA_FUTURA, $rechazo_futuro->json('message'));

        $transmision_futura = $this->accionar($id, 'transfer_to_agent', ['date' => '2026-12-04']);
        $transmision_futura->assertStatus(422);
        $this->assertSame(self::MSJ_FECHA_FUTURA, $transmision_futura->json('message'));

        $desconocida = $this->accionar($id, 'borrar_todo');
        $desconocida->assertStatus(422);
        $this->assertNotEmpty($desconocida->json('message'), 'La accion desconocida explica el error.');

        $sin_accion = $this->putJson('api/fce-trackings/'.$id, ['date' => '2026-12-01']);
        $sin_accion->assertStatus(422);
        $this->assertNotEmpty($sin_accion->json('message'));

        /* Hoy mismo es una fecha valida. */
        $this->accionar($id, 'accept', ['date' => '2026-12-03'])->assertStatus(200);

        /* Las rechazadas no dejaron ni evento ni cambios: solo el accept valido de arriba. */
        $this->assertSame(1, DB::table('fce_tracking_events')->where('fce_tracking_id', $id)->count());
        $this->assertSame('accepted', DB::table('fce_trackings')->where('id', $id)->value('acceptance_status'));
        $this->assertNull(DB::table('fce_trackings')->where('id', $id)->value('rejection_reason'));

        /* Las notas se guardan sin fecha ni motivo. */
        $notas = $this->accionar($id, 'notes', ['notes' => 'Llamar al comprador el lunes']);

        $notas->assertStatus(200);
        $this->assertSame('Llamar al comprador el lunes', $notas->json('model.notes'));
        $this->assertSame('Llamar al comprador el lunes', DB::table('fce_trackings')->where('id', $id)->value('notes'));
    }

    /**
     * CA11: el seguimiento de otro dueño no se ve ni se toca: GET y PUT dan 404. Un id que no existe tambien.
     *
     * @group fce_mipyme
     * @test
     */
    public function test_otro_duenio_404()
    {
        $esc = $this->escenario_base();

        /* El otro dueño tiene su propia FCE y su seguimiento nace cuando el abre el modulo. */
        $otro = $this->crear_otro_duenio();

        $venta_ajena = \App\Models\Sale::create([
            'user_id' => $otro->id, 'num' => 91502, 'total' => 90000, 'sub_total' => 90000, 'moneda_id' => 1,
            'descuento' => 0, 'terminada' => 1, 'is_cerrada' => 0, 'save_current_acount' => 0,
        ]);

        $this->sembrar_fce($venta_ajena, ['tipo' => 201, 'numero' => 70]);

        $this->actuar_como($otro);

        $lista_ajena = $this->listar();

        $lista_ajena->assertStatus(200);
        $this->assertCount(1, $lista_ajena->json('models'), 'El otro dueño ve solo su FCE.');

        $id_ajeno = (int) $lista_ajena->json('models.0.id');

        $this->volver_al_duenio();

        $this->getJson('api/fce-trackings/'.$id_ajeno)->assertStatus(404);
        $this->accionar($id_ajeno, 'accept', ['date' => '2026-12-01'])->assertStatus(404);
        $this->getJson('api/fce-trackings/99999999')->assertStatus(404);
        $this->accionar(99999999, 'accept')->assertStatus(404);

        $this->assertSame('pending', DB::table('fce_trackings')->where('id', $id_ajeno)->value('acceptance_status'), 'El PUT ajeno no cambio nada.');
        $this->assertSame(0, DB::table('fce_tracking_events')->where('fce_tracking_id', $id_ajeno)->count());

        /* Y lo propio sigue en su lugar. */
        $this->assertCount(2, $this->listar()->json('models'));
        $this->assertNotNull($this->fila_de($esc['f1']));
    }

    /**
     * CA12 (comportamiento): dos `accept` seguidos (lo que dejan dos clics simultaneos una vez que la fila esta
     * bloqueada) dejan una fila, un solo evento y la primera fecha; el segundo responde 200 sin cambios. Con `reject`
     * pasa lo mismo.
     *
     * @group fce_mipyme
     * @test
     */
    public function test_accion_repetida_no_duplica()
    {
        $esc = $this->escenario_base();

        $id = $this->seguimiento_id($esc['f2']);

        $primero = $this->accionar($id, 'accept', ['date' => '2026-11-25']);
        $segundo = $this->accionar($id, 'accept', ['date' => '2026-11-30']);

        $primero->assertStatus(200);
        $segundo->assertStatus(200);
        $this->assertSame('accepted', $segundo->json('model.acceptance'));
        $this->assertSame('2026-11-25', $this->dia($segundo->json('model.acceptance_status_date')), 'El segundo accept no pisa la fecha del primero.');

        $this->assertSame(1, DB::table('fce_trackings')->where('afip_ticket_id', $esc['f2']->id)->count(), 'Una sola fila por FCE.');
        $this->assertSame(1, DB::table('fce_tracking_events')->where('fce_tracking_id', $id)->count(), 'Un solo evento: la repeticion no lo duplica.');

        $this->accionar($id, 'reject', ['date' => '2026-12-01', 'reason' => 'Faltantes'])->assertStatus(200);
        $this->accionar($id, 'reject', ['date' => '2026-12-02', 'reason' => 'Faltantes'])->assertStatus(200);

        $this->assertSame(2, DB::table('fce_tracking_events')->where('fce_tracking_id', $id)->count(), 'accept y reject: dos eventos, no tres.');
        $this->assertSame('2026-12-01', $this->dia(DB::table('fce_trackings')->where('id', $id)->value('acceptance_status_date')));

        /* Marcar a mano dos veces tampoco duplica. */
        $venta = $this->venta_de_contado_fce(50000);
        $ticket = $this->sembrar_fce($venta, ['tipo' => 201, 'numero' => 80]);
        $id_contado = $this->seguimiento_id($ticket);

        $this->accionar($id_contado, 'mark_collected', ['date' => '2026-12-01'])->assertStatus(200);
        $this->accionar($id_contado, 'mark_collected', ['date' => '2026-12-02'])->assertStatus(200);

        $this->assertSame(1, DB::table('fce_tracking_events')->where('fce_tracking_id', $id_contado)->count());
        $this->assertSame('2026-12-01', $this->dia(DB::table('fce_trackings')->where('id', $id_contado)->value('manual_collected_at')));
    }

    /**
     * CA12 (fuente): el helper escribe dentro de `DB::transaction` y toma la fila con `lockForUpdate`, para que
     * dos pedidos simultaneos se encolen en vez de pisarse (en MySQL real; en el test no hay concurrencia).
     *
     * @group fce_mipyme
     * @test
     */
    public function test_el_helper_bloquea_la_fila()
    {
        $ruta = app_path('Http/Controllers/Helpers/fce/FceTrackingHelper.php');

        $this->assertFileExists($ruta, 'Existe el helper con la logica del seguimiento.');

        $fuente = file_get_contents($ruta);

        $this->assertStringContainsString('lockForUpdate', $fuente, 'El helper bloquea la fila antes de cambiarla.');
        $this->assertStringContainsString('DB::transaction', $fuente, 'Y lo hace dentro de una transaccion.');
        $this->assertGreaterThan(
            strpos($fuente, 'DB::transaction'),
            strpos($fuente, 'lockForUpdate'),
            'El bloqueo va adentro de la transaccion (despues de abrirla).'
        );
    }
}
