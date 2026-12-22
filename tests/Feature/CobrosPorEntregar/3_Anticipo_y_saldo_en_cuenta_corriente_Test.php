<?php

namespace Tests\Feature\CobrosPorEntregar;

use App\Models\Sale;
use Database\Seeders\testing\TestingFerreteriaSeeder;
use Illuminate\Support\Str;

/**
 * Archivo 3 — CA3: con la opción PRENDIDA, una venta a CUENTA CORRIENTE con entrega programada
 * cobra un anticipo desde Vender ("Cobrar una parte ahora") SIN programa de puntos, y cada importe
 * entra el día real en que se recibe.
 *
 * Escenario: venta a CC de $1.000.000 el lunes 14/12/2026 con entrega el miércoles 16/12, anticipo
 * de $400.000 en efectivo al vender y saldo de $600.000 que se cobra al repartir.
 *
 * Todos estos tests fallan HOY: la columna de la opción no existe, `CobroAlVenderHelper::validar()`
 * rechaza el cobro sin programa de puntos y `current_acounts.cobro_al_vender_sale_id` no existe.
 *
 * @group cobros_por_entregar
 */
class Anticipo_y_saldo_en_cuenta_corriente_Test extends CobrosPorEntregarTestCase
{
    /**
     * Antes de cada test de este archivo se prende la opción: es el escenario de CA3.
     *
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->prender_opcion(1);
    }

    /**
     * El anticipo queda en SU día: un pago de cuenta corriente de $400.000 marcado con la venta e
     * imputado al débito, un solo movimiento de caja del lunes, el saldo del cliente en $600.000 y
     * el lunes del Flujo de caja con $400.000 de cobranzas y NADA en mostrador (sin doble conteo).
     *
     * @test
     */
    public function test_anticipo_sin_puntos_queda_en_su_dia_y_saldo_en_cc()
    {
        $marca_de_movimientos = $this->max_id_movimiento_caja();

        $venta = $this->vender_con_anticipo();

        // El pago del anticipo: marcado con la venta, por 400.000, imputado a su débito.
        $pagos = $this->pagos_al_vender_de($venta);

        $this->assertCount(1, $pagos, 'Exactamente un pago marcado como cobro al vender.');

        $pago = $pagos->first();
        $debito = $this->debito_de($venta);

        $this->assertNotNull($debito, 'La venta a cuenta corriente deja su débito.');
        $this->assertEquals('pago_from_client', $pago->status);
        $this->assertEqualsWithDelta(self::ANTICIPO, (float) $pago->haber, self::DELTA);
        $this->assertEquals($venta->id, (int) $pago->cobro_al_vender_sale_id);
        $this->assertEquals($debito->id, (int) $pago->to_pay_id, 'El pago se imputa al débito de la venta.');
        $this->assertEquals(self::LUNES, $pago->created_at->toDateString(), 'El pago lleva la fecha real del cobro: el lunes.');

        // El cliente debe lo que falta.
        $this->assertEqualsWithDelta(self::SALDO, $this->saldo_del_escenario(), self::DELTA, 'Quedan $600.000 en cuenta corriente.');
        $this->assertEquals('pagandose', $this->debito_de($venta)->status);

        // Tesorería: un solo movimiento nuevo, el ingreso del anticipo, fechado el lunes.
        $movimientos = \App\Models\MovimientoCaja::where('id', '>', $marca_de_movimientos)->orderBy('id')->get();

        $this->assertCount(1, $movimientos, 'Un solo movimiento de caja: el del anticipo.');
        $this->assertEqualsWithDelta(self::ANTICIPO, (float) $movimientos->first()->ingreso, self::DELTA);
        $this->assertEquals(self::LUNES, $movimientos->first()->created_at->toDateString());

        // Flujo de caja del lunes: $400.000 por cobranzas de CC y 0 en mostrador (no se cuenta dos veces).
        $this->assertEqualsWithDelta(self::ANTICIPO, $this->cobranzas_cc(self::LUNES), self::DELTA, 'Cobranzas de CC del lunes.');
        $this->assertEqualsWithDelta(0, $this->cobros_mostrador(self::LUNES), self::DELTA, 'La venta a CC no es cobro de mostrador.');
        $this->assertEqualsWithDelta(self::ANTICIPO, $this->total_ingresos(self::LUNES), self::DELTA);

        // Caja vieja del lunes: sólo el anticipo.
        $this->assertEqualsWithDelta(self::ANTICIPO, $this->caja_vieja(self::LUNES), self::DELTA);
    }

    /**
     * El miércoles se cobra el saldo al repartir: entra $600.000 el miércoles, el saldo queda en
     * cero y el débito pagado; marcar la venta entregada no agrega nada, y lunes + miércoles suman
     * exactamente el millón.
     *
     * @test
     */
    public function test_saldo_cobrado_el_miercoles_cierra_en_cero()
    {
        $venta = $this->vender_con_anticipo();

        $this->en_miercoles();

        $pago = $this->cobrar_saldo(self::SALDO);

        $this->assertEquals(self::MIERCOLES, $pago->created_at->toDateString());

        $this->assertEqualsWithDelta(self::SALDO, $this->cobranzas_cc(self::MIERCOLES), self::DELTA, 'El miércoles entra el saldo.');
        $this->assertEqualsWithDelta(0, $this->saldo_del_escenario(), self::DELTA, 'La cuenta queda en cero.');
        $this->assertEquals('pagado', $this->debito_de($venta)->status, 'El débito queda pagado.');

        // Marcar entregada no agrega ni mueve plata.
        $antes = $this->foto_de_plata();

        $this->marcar_entregada($venta);

        $this->assertEquals($antes, $this->foto_de_plata(), 'Entregar no agrega nada.');
        $this->assertEqualsWithDelta(self::ANTICIPO, $this->cobranzas_cc(self::LUNES), self::DELTA, 'El lunes sigue valiendo el anticipo.');
        $this->assertEqualsWithDelta(self::SALDO, $this->cobranzas_cc(self::MIERCOLES), self::DELTA);

        // Lunes + miércoles = el millón, ni más ni menos.
        $rango = $this->flujo(self::LUNES, self::MIERCOLES);

        $this->assertEqualsWithDelta(self::TOTAL, (float) $rango['total_ingresos'], self::DELTA, 'Lunes + miércoles = $1.000.000.');
        $this->assertEqualsWithDelta(0, (float) $rango['cobros_mostrador'], self::DELTA);
    }

    /**
     * Variante: el saldo se cobra el MARTES, antes de entregar. Entra el martes, el miércoles queda
     * en cero aunque la venta se entregue ese día.
     *
     * @test
     */
    public function test_segundo_cobro_antes_de_entregar()
    {
        $venta = $this->vender_con_anticipo();

        $this->en_martes();

        $this->cobrar_saldo(self::SALDO);

        $this->assertEqualsWithDelta(self::SALDO, $this->cobranzas_cc(self::MARTES), self::DELTA, 'El saldo entra el martes.');

        $this->en_miercoles();

        $this->marcar_entregada($venta);

        $this->assertEqualsWithDelta(0, $this->cobranzas_cc(self::MIERCOLES), self::DELTA, 'El miércoles no entra nada: ya se cobró el martes.');
        $this->assertEqualsWithDelta(self::ANTICIPO, $this->cobranzas_cc(self::LUNES), self::DELTA, 'El lunes conserva el anticipo.');
        $this->assertEqualsWithDelta(0, $this->saldo_del_escenario(), self::DELTA);
        $this->assertEquals('pagado', $this->debito_de($venta)->status);
    }

    /**
     * Reintento del alta con el mismo `offline_uuid` (celular con mala señal): una sola venta y un
     * solo pago de $400.000, y la respuesta del reintento devuelve la misma venta.
     *
     * @test
     */
    public function test_reintento_del_alta_no_duplica_el_anticipo()
    {
        $this->en_lunes();

        $payload = $this->payload_cc_pendiente(
            [$this->fila_de_cobro(TestingFerreteriaSeeder::PAGO_EFECTIVO, self::ANTICIPO)],
            ['offline_uuid' => (string) Str::uuid()]
        );

        $this->avanzar_reloj_de_ventas();

        $antes = $this->max_id_movimiento_caja();

        $primera = $this->postJson('api/sale', $payload);

        $this->registrar_movimientos_caja_nuevos($antes);

        $primera->assertStatus(201);

        $venta_id = (int) $primera->json('model.id');

        $reintento = $this->postJson('api/sale', $payload);

        $this->registrar_movimientos_caja_nuevos($antes);

        $reintento->assertStatus(201);

        $this->assertEquals($venta_id, (int) $reintento->json('model.id'), 'El reintento devuelve la misma venta.');
        $this->assertEquals(1, Sale::where('offline_uuid', $payload['offline_uuid'])->count(), 'Una sola venta.');

        $pagos = $this->pagos_al_vender_de($venta_id);

        $this->assertCount(1, $pagos, 'Un solo pago marcado como cobro al vender.');
        $this->assertEqualsWithDelta(self::ANTICIPO, (float) $pagos->first()->haber, self::DELTA);
        $this->assertCount(1, $this->haberes_del_cliente()->where('cobro_al_vender_sale_id', $venta_id), 'Un solo haber del anticipo en la cuenta.');
        $this->assertEqualsWithDelta(self::SALDO, $this->saldo_del_escenario(), self::DELTA);
        $this->assertEqualsWithDelta(self::ANTICIPO, $this->cobranzas_cc(self::LUNES), self::DELTA, 'El lunes cuenta el anticipo una sola vez.');
    }

    /**
     * Editar la venta con el mismo total y una observación conserva UN solo pago y el saldo; bajar
     * el total por debajo de lo cobrado y cambiar de cliente se rechazan con su 422 y no tocan nada.
     *
     * @test
     */
    public function test_editar_conserva_un_solo_pago_y_protege_el_cobro()
    {
        $venta = $this->vender_con_anticipo();

        $pago_id = (int) $this->pagos_al_vender_de($venta)->first()->id;

        // Edición inocente: mismo total, una observación.
        $this->putJson('api/sale/'.$venta->id, $this->payload_de_edicion($venta, self::TOTAL, [
            'observations' => 'Entregar por la tarde',
        ]))->assertStatus(200);

        $pagos = $this->pagos_al_vender_de($venta);

        $this->assertCount(1, $pagos, 'Editar no duplica el cobro al vender.');
        $this->assertEquals($pago_id, (int) $pagos->first()->id, 'Es el mismo pago.');
        $this->assertEqualsWithDelta(self::ANTICIPO, (float) $pagos->first()->haber, self::DELTA);
        $this->assertEqualsWithDelta(self::SALDO, $this->saldo_del_escenario(), self::DELTA);

        $antes = $this->foto_de_plata();

        // Bajar el total por debajo del anticipo: 422 con el mensaje de siempre.
        $baja = $this->putJson('api/sale/'.$venta->id, $this->payload_de_edicion($venta, 300000));

        $baja->assertStatus(422);
        $this->assertSame(
            'El total de la venta no puede quedar por debajo del cobro registrado al vender.',
            $baja->json('message')
        );

        // Cambiar el cliente de una venta con cobro al vender: 422 pidiendo cancelar el cobro primero.
        $otro_cliente = \App\Models\Client::where('name', TestingFerreteriaSeeder::CLIENTE_CONTADO)
                                            ->where('user_id', $this->dueno->id)
                                            ->first();

        $cambio = $this->putJson('api/sale/'.$venta->id, $this->payload_de_edicion($venta, self::TOTAL, [
            'client_id' => $otro_cliente->id,
        ]));

        $cambio->assertStatus(422);
        $this->assertStringContainsString('Cancelá primero el cobro al vender', (string) $cambio->json('message'));

        // Ninguno de los dos rechazos dejó rastro.
        $this->assertEquals($antes, $this->foto_de_plata(), 'Los 422 no tocan la plata.');
        $this->assertEquals($this->cliente_cc->id, (int) $venta->fresh()->client_id);
        $this->assertCount(1, $this->pagos_al_vender_de($venta));
    }

    /**
     * Payload de una edición de la venta pendiente: conserva cliente, cuenta corriente y fecha de
     * entrega, y pisa lo que se pida.
     *
     * @param  \App\Models\Sale  $venta
     * @param  float             $total
     * @param  array             $overrides
     * @return array
     */
    protected function payload_de_edicion($venta, $total, $overrides = [])
    {
        $base = $this->payload_cc_pendiente(null, [
            'client_id'     => $venta->client_id,
            'to_check'      => 0,
            'checked'       => 0,
            'confirmed'     => 0,
            'returned_items' => [],
        ], $total);

        // Una edición no manda el cobro al vender ni el offline_uuid del alta.
        unset($base['cobro_al_vender']);

        return array_merge($base, $overrides);
    }
}
