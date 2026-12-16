<?php

namespace Tests\Feature\Puntos;

use App\Http\Controllers\Helpers\puntos\PuntosAcumulacionHelper;
use Database\Seeders\testing\TestingFerreteriaSeeder;

/**
 * Archivo 28 — CA7: el CICLO DE VIDA de una venta con regla por medio de pago.
 *
 * Reproceso, edición, devolución, anulación y restauración con el filtro prendido. Lo que une a
 * todos: el reconciliador es idempotente, escribe el MISMO lote (nunca uno nuevo: el unique
 * `(sale_id, tipo, price_type_id)` no lo permite) y la regla con la que se vendió queda congelada.
 *
 *   - Una tasa nueva rige sólo hacia adelante (PLAN §2.2 y §2.4): las ventas ya hechas guardan la
 *     tasa y los medios con los que se vendieron, aunque se las reconcilie o se las edite.
 *   - Editar cantidades recalcula con esa regla; editar el medio puede revertir el lote y volver
 *     al medio original lo revive (mismo lote, sin fila `ganados` nueva ni reverso colgado).
 *   - Devolver la mitad deja la mitad; anular revierte; restaurar revive, sin duplicados.
 *   - En la venta mixta, editar el total reprorratea lo cobrado al vender (la parte cobrada pesa
 *     menos sobre un total mayor) y borrar el cobro desde la cuenta corriente quita esa porción.
 *
 * Las ediciones de ventas de contado cobradas se hacen con el comercio SIN cajas: con cajas el
 * sistema da 409 a esa edición (`SaleHelper::motivo_por_el_que_no_se_puede_editar`) y no se relaja.
 */
class Ciclo_de_vida_por_medio_de_pago_Test extends PuntosPorMedioDePagoTestCase
{
    /**
     * Prepara el escenario de las ediciones de contado: extensión, comercio sin cajas y el programa
     * de Masquito (Efectivo a 2; Transferencia y Mercado Pago a la tasa del programa).
     *
     * @return \App\Models\SistemaDePuntos
     */
    protected function escenario_de_edicion()
    {
        $this->dar_extencion();
        $this->dejar_al_comercio_sin_cajas();

        return $this->programa_de_masquito();
    }

    /**
     * Una foto de todos los movimientos de puntos del cliente: id, tipo, puntos y anulación. Sirve
     * para afirmar "no se escribió nada" comparando antes y después.
     *
     * @param  \App\Models\Client  $cliente
     * @return array
     */
    protected function foto_de_los_movimientos($cliente)
    {
        $foto = [];

        foreach ($this->movimientos_del_cliente($cliente) as $movimiento) {
            $foto[] = [
                (int) $movimiento->id,
                $movimiento->tipo,
                round((float) $movimiento->puntos, 2),
                (string) $movimiento->anulado_at,
            ];
        }

        return $foto;
    }

    /**
     * Reconciliar la venta otra vez y recalcular editándola sin cambiar nada deja los mismos 4
     * puntos y exactamente las mismas filas en `movimiento_puntos`.
     *
     * @group puntos
     * @test
     */
    public function test_reconciliar_sin_cambios_conserva_los_puntos_y_las_filas()
    {
        $this->escenario_de_edicion();

        $cliente = $this->cliente(TestingFerreteriaSeeder::CLIENTE_CONTADO);

        $venta = $this->vender_de_contado([[self::EFECTIVO, self::TOTAL_VENTA]]);

        $this->assertEqualsWithDelta(4, $this->puntos_de_la_venta($venta), self::DELTA, 'El escenario no arrancó con los 4 puntos de Efectivo.');

        $antes = $this->foto_de_los_movimientos($cliente);

        // Reconciliar la misma venta cinco veces: el camino que corre en cada guardado.
        for ($i = 0; $i < 5; $i++) {
            PuntosAcumulacionHelper::reconciliar_venta($venta->fresh());
        }

        $this->assertEquals($antes, $this->foto_de_los_movimientos($cliente), 'Reconciliar sin cambios no puede escribir filas ni tocar las que hay.');

        // Y recalcular por el endpoint de edición, sin cambiar nada de la venta.
        $this->actualizar_venta($venta, $this->payload_de_edicion_de_contado($venta, self::TOTAL_VENTA, self::EFECTIVO))
             ->assertStatus(200);

        $this->assertEquals($antes, $this->foto_de_los_movimientos($cliente), 'Editar sin cambiar nada no puede mover los puntos ni las filas.');
        $this->assertEqualsWithDelta(4, $this->puntos_de_la_venta($venta), self::DELTA);
    }

    /**
     * Cambiar la tasa de Efectivo rige sólo hacia adelante: la venta ya hecha sigue con sus 4
     * puntos aunque se la reconcilie o se la edite sin cambiar el cobro, y una venta nueva suma con
     * la tasa nueva (10).
     *
     * @group puntos
     * @test
     */
    public function test_cambiar_la_tasa_solo_aplica_a_ventas_nuevas()
    {
        $sistema = $this->escenario_de_edicion();

        $cliente = $this->cliente(TestingFerreteriaSeeder::CLIENTE_CONTADO);

        $vieja = $this->vender_de_contado([[self::EFECTIVO, self::TOTAL_VENTA]]);

        $lote_viejo = $this->lote_de_la_venta($vieja);

        $this->assertEqualsWithDelta(4, (float) $lote_viejo->puntos, self::DELTA);

        // El comercio sube la tasa de Efectivo de 2 a 5 (todo el modelo, como lo manda el ABM).
        $this->editar_programa_por_el_abm($sistema, 1, [
            [self::EFECTIVO, 5],
            [self::TRANSFERENCIA, null],
            [self::MERCADO_PAGO, null],
        ])->assertStatus(200);

        $this->assertEquals(
            5.0,
            $this->medios_guardados($sistema->id)[$this->medio(self::EFECTIVO)->id],
            'El escenario no cambió la tasa de Efectivo a 5.'
        );

        // Reconciliar la venta vieja: sigue con la regla con la que se vendió.
        PuntosAcumulacionHelper::reconciliar_venta($vieja->fresh());

        $this->assertEqualsWithDelta(4, $this->puntos_de_la_venta($vieja), self::DELTA, 'Reconciliar con una tasa nueva no puede reescribir una venta ya hecha.');

        // Editarla sin cambiar el cobro: tampoco.
        $this->actualizar_venta($vieja, $this->payload_de_edicion_de_contado($vieja, self::TOTAL_VENTA, self::EFECTIVO))
             ->assertStatus(200);

        $this->assertEqualsWithDelta(4, $this->puntos_de_la_venta($vieja), self::DELTA, 'Editar sin cambiar el cobro no puede aplicar la tasa nueva a la venta vieja.');
        $this->assertEquals($lote_viejo->id, $this->lote_de_la_venta($vieja)->id);

        // Una venta nueva con Efectivo ya suma con la tasa nueva: 2 tramos x 5 = 10.
        $nueva = $this->vender_de_contado([[self::EFECTIVO, self::TOTAL_VENTA]]);

        $this->assertEqualsWithDelta(10, $this->puntos_de_la_venta($nueva), self::DELTA, 'La venta nueva tiene que sumar con la tasa nueva (2 x 5).');
        $this->assertEqualsWithDelta(14, $this->saldo_de_puntos($cliente), self::DELTA);
    }

    /**
     * Editar la venta a 2 unidades ($4.840, Efectivo) recalcula con la regla guardada: 8 puntos,
     * en el mismo lote.
     *
     * @group puntos
     * @test
     */
    public function test_editar_cantidades_recalcula_con_la_regla_guardada()
    {
        $this->escenario_de_edicion();

        $venta = $this->vender_de_contado([[self::EFECTIVO, self::TOTAL_VENTA]]);

        $lote = $this->lote_de_la_venta($venta);

        $this->assertEqualsWithDelta(4, (float) $lote->puntos, self::DELTA);

        $this->actualizar_venta($venta, $this->payload_de_edicion_de_contado($venta, 2 * self::TOTAL_VENTA, self::EFECTIVO, [
            'items' => [[
                'is_article'   => true,
                'id'           => $this->articulo_de_puntos()->id,
                'price_vender' => self::TOTAL_VENTA,
                'amount'       => 2,
            ]],
        ]))->assertStatus(200);

        $editado = $this->lote_de_la_venta($venta);

        $this->assertEquals($lote->id, $editado->id, 'Editar la venta no puede crear otro lote: se recalcula el mismo.');
        $this->assertEqualsWithDelta(8, (float) $editado->puntos, self::DELTA, 'Dos unidades a Efectivo: base $4.000 = 4 tramos x 2 = 8 puntos.');
        $this->assertEqualsWithDelta(2 * self::BASE_VENTA, (float) $editado->monto_base, self::DELTA);
    }

    /**
     * Editar el medio a uno no elegido (Debito) revierte el lote; volver a Efectivo REVIVE el mismo
     * lote: sin una fila `ganados` nueva y sin el reverso colgado.
     *
     * @group puntos
     * @test
     */
    public function test_editar_el_medio_revierte_y_volver_revive_el_mismo_lote()
    {
        $this->escenario_de_edicion();

        $cliente = $this->cliente(TestingFerreteriaSeeder::CLIENTE_CONTADO);

        $venta = $this->vender_de_contado([[self::EFECTIVO, self::TOTAL_VENTA]]);

        $lote = $this->lote_de_la_venta($venta);

        $this->assertEqualsWithDelta(4, (float) $lote->puntos, self::DELTA);

        // Se cambia el cobro a Debito (no elegido): el lote se anula y aparece su reverso.
        $this->actualizar_venta($venta, $this->payload_de_edicion_de_contado($venta, self::TOTAL_VENTA, self::DEBITO))
             ->assertStatus(200);

        $ganados    = $this->movimientos_de_la_venta($venta, 'ganados');
        $revertidos = $this->movimientos_de_la_venta($venta, 'revertidos');

        $this->assertCount(1, $ganados, 'Revertir no puede borrar ni duplicar el lote.');
        $this->assertEquals($lote->id, $ganados->first()->id);
        $this->assertNotNull($ganados->first()->anulado_at, 'Con un medio no elegido el lote tiene que quedar anulado.');
        $this->assertCount(1, $revertidos, 'El lote anulado deja su reverso.');
        $this->assertEqualsWithDelta(0, $this->saldo_de_puntos($cliente), self::DELTA, 'Con el lote revertido el saldo vuelve a 0.');

        // Se vuelve a Efectivo: el MISMO lote revive.
        $this->actualizar_venta($venta, $this->payload_de_edicion_de_contado($venta, self::TOTAL_VENTA, self::EFECTIVO))
             ->assertStatus(200);

        $ganados    = $this->movimientos_de_la_venta($venta, 'ganados');
        $revertidos = $this->movimientos_de_la_venta($venta, 'revertidos');

        $this->assertCount(1, $ganados, 'Revivir no puede crear una segunda fila ganados (violaría el unique).');
        $this->assertEquals($lote->id, $ganados->first()->id, 'Tiene que revivir el mismo lote, no uno nuevo.');
        $this->assertNull($ganados->first()->anulado_at);
        $this->assertEqualsWithDelta(4, (float) $ganados->first()->puntos, self::DELTA);
        $this->assertCount(0, $revertidos, 'El reverso tiene que desaparecer al revivir el lote: si no, restaría dos veces.');
        $this->assertEqualsWithDelta(4, $this->saldo_de_puntos($cliente), self::DELTA);
    }

    /**
     * Devolver la mitad (una de las dos unidades, por `returned_amount`) deja la mitad de los
     * puntos, en el mismo lote.
     *
     * @group puntos
     * @test
     */
    public function test_devolver_la_mitad_deja_la_mitad_de_los_puntos()
    {
        $this->escenario_de_edicion();

        $dos_unidades = [[
            'is_article'   => true,
            'id'           => $this->articulo_de_puntos()->id,
            'price_vender' => self::MITAD_VENTA,
            'amount'       => 2,
        ]];

        $venta = $this->vender_de_contado([[self::EFECTIVO, self::TOTAL_VENTA]], ['items' => $dos_unidades]);

        $lote = $this->lote_de_la_venta($venta);

        $this->assertEqualsWithDelta(4, (float) $lote->puntos, self::DELTA);

        // Se devuelve una de las dos unidades (mismo molde que el archivo 8).
        $dos_unidades[0]['returned_amount'] = 1;

        $this->actualizar_venta($venta, $this->payload_de_edicion_de_contado($venta, self::TOTAL_VENTA, self::EFECTIVO, [
            'items' => $dos_unidades,
        ]))->assertStatus(200);

        $devuelto = $this->lote_de_la_venta($venta);

        $this->assertEquals($lote->id, $devuelto->id, 'La devolución no puede duplicar el lote.');
        $this->assertEqualsWithDelta(2, (float) $devuelto->puntos, self::DELTA, 'Devolver una de las dos unidades deja la mitad: 2 puntos.');
        $this->assertEqualsWithDelta(self::BASE_VENTA / 2, (float) $devuelto->monto_base, self::DELTA);
        $this->assertCount(0, $this->movimientos_de_la_venta($venta, 'revertidos'), 'El lote bajó pero sigue vivo: no tiene reverso.');
    }

    /**
     * Anular la venta (DELETE) deja el saldo en 0 y restaurarla de la papelera devuelve los 4
     * puntos revividos en el mismo lote, sin filas duplicadas.
     *
     * @group puntos
     * @test
     */
    public function test_anular_y_restaurar_no_duplica()
    {
        $this->dar_extencion();
        $this->programa_de_masquito();

        $cliente = $this->cliente(TestingFerreteriaSeeder::CLIENTE_CONTADO);

        $venta = $this->vender_de_contado([[self::EFECTIVO, self::TOTAL_VENTA]]);

        $lote = $this->lote_de_la_venta($venta);

        $this->assertEqualsWithDelta(4, (float) $lote->puntos, self::DELTA);

        // Anular: el lote queda anulado, con su reverso, y el saldo en 0.
        $this->deleteJson('api/sale/'.$venta->id)->assertStatus(200);

        $ganados = $this->movimientos_de_la_venta($venta, 'ganados');

        $this->assertCount(1, $ganados);
        $this->assertNotNull($ganados->first()->anulado_at, 'La venta anulada tiene que tener su lote anulado.');
        $this->assertCount(1, $this->movimientos_de_la_venta($venta, 'revertidos'));
        $this->assertEqualsWithDelta(0, $this->saldo_de_puntos($cliente), self::DELTA, 'Anular la venta deja el saldo en 0.');

        // Restaurar de la papelera: el mismo lote revive y el reverso desaparece.
        $this->putJson('api/papelera/restaurar/sale/'.$venta->id)->assertStatus(200);

        $ganados = $this->movimientos_de_la_venta($venta, 'ganados');

        $this->assertCount(1, $ganados, 'Restaurar no puede duplicar el lote.');
        $this->assertEquals($lote->id, $ganados->first()->id);
        $this->assertNull($ganados->first()->anulado_at);
        $this->assertEqualsWithDelta(4, (float) $ganados->first()->puntos, self::DELTA, 'La venta restaurada vuelve a sumar sus 4 puntos.');
        $this->assertCount(0, $this->movimientos_de_la_venta($venta, 'revertidos'), 'Al restaurar no puede quedar el reverso colgado.');
        $this->assertCount(1, $this->movimientos_de_la_venta($venta), 'La venta tiene que terminar con UNA sola fila de puntos.');
        $this->assertEqualsWithDelta(4, $this->saldo_de_puntos($cliente), self::DELTA);
    }

    /**
     * La venta mixta editada a $4.840 (dos unidades): lo cobrado al vender ($1.210) pasa a pesar un
     * cuarto del total, así que la base elegible es $4.000 x 1.210 / 4.840 = $1.000 y suma 1 punto,
     * en el mismo lote.
     *
     * @group puntos
     * @test
     */
    public function test_editar_el_total_de_la_venta_mixta_reprorratea_el_cobro_al_vender()
    {
        $this->dar_extencion();
        $this->programa_de_masquito();

        $cliente = $this->cliente_de_cuenta_corriente();

        $venta = $this->vender_mixta();

        $lote = $this->lote_de_la_venta($venta);

        $this->assertEqualsWithDelta(1, (float) $lote->puntos, self::DELTA);

        // La edición ignora `cobro_al_vender`: el cobro ya registrado es el que cuenta.
        $this->actualizar_venta($venta, $this->payload_actualizar($venta, 2 * self::TOTAL_VENTA, [
            'items' => [[
                'is_article'   => true,
                'id'           => $this->articulo_de_puntos()->id,
                'price_vender' => self::TOTAL_VENTA,
                'amount'       => 2,
            ]],
        ]))->assertStatus(200);

        $editado = $this->lote_de_la_venta($venta);

        $this->assertEquals($lote->id, $editado->id, 'Editar la venta mixta no puede crear otro lote.');
        $this->assertEqualsWithDelta(
            1,
            (float) $editado->puntos,
            self::DELTA,
            'Base $4.000 x 1.210 / 4.840 = $1.000 elegibles = 1 punto.'
        );
        $this->assertEqualsWithDelta(1000, (float) $editado->monto_base, self::DELTA);
        $this->assertEqualsWithDelta(1, $this->saldo_de_puntos($cliente), self::DELTA);
    }

    /**
     * Borrar desde la cuenta corriente el cobro al vender quita esa porción: los puntos de la venta
     * vuelven a 0 (el lote se anula con su reverso) aunque la venta siga a cuenta corriente.
     *
     * @group puntos
     * @test
     */
    public function test_borrar_el_cobro_al_vender_quita_esa_porcion()
    {
        $this->dar_extencion();
        $this->programa_de_masquito();

        $cliente = $this->cliente_de_cuenta_corriente();

        $venta = $this->vender_mixta();

        $lote = $this->lote_de_la_venta($venta);

        $this->assertEqualsWithDelta(1, (float) $lote->puntos, self::DELTA);

        // El cobro al vender es el último haber de la cuenta del cliente.
        $cobro = $this->haberes_de_la_cuenta($cliente)->last();

        $this->assertNotNull($cobro, 'La venta mixta tiene que haber dejado su cobro en la cuenta corriente.');
        $this->assertEqualsWithDelta(self::MITAD_VENTA, (float) $cobro->haber, self::DELTA);

        $this->deleteJson('api/current-acount/client/'.$cobro->id)->assertStatus(200);

        $ganados = $this->movimientos_de_la_venta($venta, 'ganados');

        $this->assertCount(1, $ganados);
        $this->assertEquals($lote->id, $ganados->first()->id);
        $this->assertNotNull($ganados->first()->anulado_at, 'Sin el cobro al vender no queda nada elegible: el lote se anula.');
        $this->assertCount(1, $this->movimientos_de_la_venta($venta, 'revertidos'));
        $this->assertEqualsWithDelta(0, $this->puntos_de_la_venta($venta), self::DELTA);
        $this->assertEqualsWithDelta(0, $this->saldo_de_puntos($cliente), self::DELTA);
    }
}
