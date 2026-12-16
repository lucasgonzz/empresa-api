<?php

namespace Tests\Feature\Puntos;

use App\Models\CurrentAcount;
use App\Models\MovimientoCaja;
use App\Models\MovimientoPunto;
use App\Models\Sale;

/**
 * Archivo 26 — CA4 y CA5: la venta MIXTA con cuenta corriente ("cobrar una parte ahora").
 *
 * Lo que pidió Masquito: una venta de $2.420 con $1.210 cobrados por Transferencia en el momento y
 * $1.210 que quedan a cuenta corriente suma puntos SÓLO por lo cobrado al vender, y lo que queda
 * en la cuenta no suma nunca, ni siquiera cuando el cliente lo paga después con un medio elegido.
 *
 * El contrato (PLAN §2.3 y §2.6): `POST api/sale` acepta la clave opcional `cobro_al_vender`, una
 * lista de `{current_acount_payment_method_id, amount, caja_id}`. El cobro se registra por el
 * carril normal de cobros de cuenta corriente: un haber dirigido al débito de la venta y UN
 * movimiento de caja por fila (la venta mixta no tiene filas en `current_acount_payment_method_sale`,
 * así que `SaleCajaHelper::check_caja()` no crea un segundo ingreso).
 *
 * Con la clave ausente o vacía, el flujo es el de hoy, byte a byte (lo cubre el archivo 27).
 */
class Venta_mixta_con_cuenta_corriente_Test extends PuntosPorMedioDePagoTestCase
{
    /*
     * ---------------------------------------------------------------------------------------
     *  CA4 — el alta de la venta mixta
     * ---------------------------------------------------------------------------------------
     */

    /**
     * Transferencia $1.210 + $1.210 a cuenta corriente: suma sólo por lo transferido. La base
     * elegible es $1.000 y a la tasa del programa son 1 punto.
     *
     * @group puntos
     * @test
     */
    public function test_transferencia_y_saldo_a_cuenta_corriente_suma_solo_lo_transferido()
    {
        $this->dar_extencion();
        $this->programa_de_masquito();

        $cliente = $this->cliente_de_cuenta_corriente();

        $venta = $this->vender_mixta();

        $lote = $this->lote_de_la_venta($venta);

        $this->assertEqualsWithDelta(
            1,
            (float) $lote->puntos,
            self::DELTA,
            'Transferencia $1.210 + cuenta corriente $1.210 suma sólo por la mitad cobrada: base $1.000 = 1 punto.'
        );
        $this->assertEqualsWithDelta(1000, (float) $lote->monto_base, self::DELTA, 'El monto base es la parte cobrada (la mitad de $2.000).');
        $this->assertEqualsWithDelta(1, $this->saldo_de_puntos($cliente), self::DELTA);
        $this->assertNull($lote->anulado_at);
    }

    /**
     * 🔴 R1 del PLAN: el cobro al vender entra UNA sola vez a la caja y queda pendiente sólo el
     * saldo financiado.
     *
     * La venta tiene un único movimiento de caja nuevo (el del cobro, por $1.210, en la caja
     * elegida) y NINGUNO con el concepto "venta" (el que crearía `SaleCajaHelper` si la venta
     * tuviera el medio en su pivot). La caja sube $1.210, no $2.420 ni $3.630. La cuenta corriente
     * queda con el débito de $2.420, un haber de $1.210 y un saldo que sube $1.210: lo que quedó
     * pendiente es sólo lo financiado.
     *
     * @group puntos
     * @test
     */
    public function test_el_cobro_al_vender_entra_una_sola_vez_a_la_caja_y_queda_pendiente_el_saldo()
    {
        $this->dar_extencion();
        $this->programa_de_masquito();

        $cliente = $this->cliente_de_cuenta_corriente();
        $caja    = $this->caja_abierta();

        $saldo_de_caja_antes   = $this->saldos_de_caja($caja->name)['saldo_contable'];
        $saldo_de_cuenta_antes = $this->saldo_de_cuenta_corriente($cliente);
        $ultimo_movimiento     = $this->max_id_movimiento_caja();
        $haberes_antes         = $this->haberes_de_la_cuenta($cliente)->count();

        $venta = $this->vender_a_cuenta_corriente([
            $this->cobro_al_vender(self::TRANSFERENCIA, self::MITAD_VENTA, $caja->id),
        ]);

        // La venta mixta no tiene medios en su pivot: el cobro NO viaja por el carril del contado.
        $this->assertEquals(
            0,
            $venta->current_acount_payment_methods()->count(),
            'La venta mixta no puede tener filas en current_acount_payment_method_sale: duplicaría el ingreso a la caja.'
        );

        // Exactamente UN movimiento de caja nuevo, y es el cobro.
        $nuevos = MovimientoCaja::where('id', '>', $ultimo_movimiento)->get();

        $this->assertCount(1, $nuevos, 'El cobro al vender tiene que entrar UNA sola vez a la caja.');
        $this->assertEquals($caja->id, (int) $nuevos->first()->caja_id);
        $this->assertEqualsWithDelta(self::MITAD_VENTA, (float) $nuevos->first()->ingreso, self::DELTA);
        $this->assertTrue(
            is_null($nuevos->first()->egreso) || (float) $nuevos->first()->egreso == 0.0,
            'El cobro es un ingreso, no un egreso.'
        );
        $this->assertEquals(
            0,
            MovimientoCaja::where('sale_id', $venta->id)->where('concepto_movimiento_caja_id', MovimientoCaja::CONCEPTO_VENTA)->count(),
            'Ningún movimiento de caja con el concepto "venta": el de la venta de contado duplicaría el cobro.'
        );
        $this->assertEqualsWithDelta(
            self::MITAD_VENTA,
            $this->saldos_de_caja($caja->name)['saldo_contable'] - $saldo_de_caja_antes,
            self::DELTA,
            'La caja tiene que subir exactamente lo cobrado al vender.'
        );

        // La cuenta corriente: débito por el total, un haber por lo cobrado, saldo pendiente = lo financiado.
        $debito = $this->debito_de_la_venta($venta);

        $this->assertNotNull($debito, 'La venta mixta tiene que tener su débito en la cuenta corriente.');
        $this->assertEqualsWithDelta(self::TOTAL_VENTA, (float) $debito->debe, self::DELTA, 'El débito es por el total de la venta.');
        $this->assertEquals('pagandose', $debito->fresh()->status, 'El débito queda a medio pagar: el cobro lo imputó.');

        $haberes = $this->haberes_de_la_cuenta($cliente);

        $this->assertCount($haberes_antes + 1, $haberes, 'Tiene que haber un solo haber nuevo: el del cobro al vender.');
        $this->assertEqualsWithDelta(self::MITAD_VENTA, (float) $haberes->last()->haber, self::DELTA);

        $this->assertEqualsWithDelta(
            self::MITAD_VENTA,
            $this->saldo_de_cuenta_corriente($cliente) - $saldo_de_cuenta_antes,
            self::DELTA,
            'El saldo del cliente sube sólo lo financiado ($2.420 - $1.210).'
        );
    }

    /**
     * Una venta toda a cuenta corriente, con el filtro prendido, no suma nunca: ni al emitirla ni
     * (ver CA5) cuando se paga.
     *
     * @group puntos
     * @test
     */
    public function test_toda_a_cuenta_corriente_con_filtro_suma_0()
    {
        $this->dar_extencion();
        $this->programa_de_masquito();

        $cliente = $this->cliente_de_cuenta_corriente();

        $venta = $this->vender_a_cuenta_corriente();

        $this->assertNotNull($this->debito_de_la_venta($venta), 'El escenario no arrancó como una venta a cuenta corriente.');
        $this->assertCount(
            0,
            $this->movimientos_de_la_venta($venta),
            'Con el filtro prendido, una venta toda a cuenta corriente no tiene nada que sumar.'
        );
        $this->assertEqualsWithDelta(0, $this->saldo_de_puntos($cliente), self::DELTA);
    }

    /**
     * Las cuatro formas de mandar un `cobro_al_vender` inválido dan 422 `cobro_al_vender_invalido`
     * sin escribir nada: ni venta, ni débito, ni movimiento de caja, ni puntos.
     *
     * Cada caso es el nombre de lo que se rompe; el payload se arma en el test porque necesita
     * ids reales del catálogo y de la caja.
     *
     * @return array
     */
    public function cobros_al_vender_invalidos()
    {
        return [
            'mayor al total'     => ['mayor_al_total'],
            'venta de contado'   => ['venta_de_contado'],
            'medio inexistente'  => ['medio_inexistente'],
            'importe cero'       => ['importe_cero'],
        ];
    }

    /**
     * @dataProvider cobros_al_vender_invalidos
     * @group puntos
     * @test
     *
     * @param  string  $caso
     * @return void
     */
    public function test_cobro_al_vender_invalido_da_422_sin_escribir_nada($caso)
    {
        $this->dar_extencion();
        $this->programa_de_masquito();

        $caja = $this->caja_abierta();

        $payload = $this->payload_de_cuenta_corriente([
            $this->cobro_al_vender(self::TRANSFERENCIA, self::MITAD_VENTA, $caja->id),
        ]);

        switch ($caso) {

            case 'mayor_al_total':
                // $3.000 cobrados sobre una venta de $2.420.
                $payload['cobro_al_vender'][0]['amount'] = 3000;
                break;

            case 'venta_de_contado':
                // Una venta de contado (con su reparto válido) no admite cobro al vender.
                $payload['omitir_en_cuenta_corriente'] = 1;
                $payload['save_current_acount']        = 0;
                $payload['selected_payment_methods']   = [$this->renglon_de_cobro(self::EFECTIVO, self::TOTAL_VENTA)];
                break;

            case 'medio_inexistente':
                $payload['cobro_al_vender'][0]['current_acount_payment_method_id'] = 999999999;
                break;

            case 'importe_cero':
                $payload['cobro_al_vender'][0]['amount'] = 0;
                break;
        }

        $ventas_antes     = Sale::count();
        $cuentas_antes    = CurrentAcount::count();
        $caja_antes       = $this->max_id_movimiento_caja();
        $saldo_de_caja    = $this->saldos_de_caja($caja->name)['saldo_contable'];
        $puntos_antes     = MovimientoPunto::count();

        $this->avanzar_reloj();

        $respuesta = $this->postJson('api/sale', $payload);

        $respuesta->assertStatus(422);

        $cuerpo = json_decode($respuesta->getContent(), true);

        $this->assertTrue(
            (bool) ($cuerpo['cobro_al_vender_invalido'] ?? false),
            'El 422 tiene que traer cobro_al_vender_invalido:true. Cuerpo: '.$respuesta->getContent()
        );
        $this->assertNotEmpty($cuerpo['message']);

        $this->assertEquals($ventas_antes, Sale::count(), 'El 422 no puede dejar una venta creada.');
        $this->assertEquals($cuentas_antes, CurrentAcount::count(), 'El 422 no puede dejar débitos ni haberes.');
        $this->assertEquals($caja_antes, $this->max_id_movimiento_caja(), 'El 422 no puede mover la caja.');
        $this->assertEqualsWithDelta($saldo_de_caja, $this->saldos_de_caja($caja->name)['saldo_contable'], self::DELTA);
        $this->assertEquals($puntos_antes, MovimientoPunto::count(), 'El 422 no puede dejar puntos.');
    }

    /**
     * Con el dueño en `cuenta_corriente_como_medio_de_pago = 1` (la cuenta corriente es una opción
     * exclusiva del selector), el cobro al vender se acepta, y el reparto clásico combinado con
     * cuenta corriente sigue rechazado con su 422 de siempre.
     *
     * @group puntos
     * @test
     */
    public function test_con_cuenta_corriente_como_medio_el_cobro_al_vender_se_acepta_y_el_reparto_sigue_rechazado()
    {
        $this->dar_extencion();
        $this->programa_de_masquito();

        $this->cuenta_corriente_como_medio_de_pago(1);

        $cliente = $this->cliente_de_cuenta_corriente();
        $caja    = $this->caja_abierta();

        // Cuenta corriente + selected_payment_methods: rechazado, como hoy (el PLAN no toca PaymentMethodHelper).
        $this->avanzar_reloj();

        $rechazada = $this->postJson('api/sale', $this->payload_de_cuenta_corriente(null, [
            'selected_payment_methods' => [$this->renglon_de_cobro(self::EFECTIVO, self::MITAD_VENTA)],
        ]));

        $rechazada->assertStatus(422);
        $this->assertTrue(
            (bool) (json_decode($rechazada->getContent(), true)['medios_incompatibles_con_cuenta_corriente'] ?? false),
            'La combinación cuenta corriente + reparto tiene que seguir dando medios_incompatibles_con_cuenta_corriente.'
        );

        // Cuenta corriente + cobro_al_vender: se acepta y suma por lo cobrado.
        $venta = $this->vender_a_cuenta_corriente([
            $this->cobro_al_vender(self::TRANSFERENCIA, self::MITAD_VENTA, $caja->id),
        ]);

        $this->assertNotNull($this->debito_de_la_venta($venta));
        $this->assertEqualsWithDelta(1, $this->puntos_de_la_venta($venta), self::DELTA);
        $this->assertEqualsWithDelta(1, $this->saldo_de_puntos($cliente), self::DELTA);
    }

    /*
     * ---------------------------------------------------------------------------------------
     *  CA5 — el cobro posterior de cuenta corriente nunca suma
     * ---------------------------------------------------------------------------------------
     */

    /**
     * Tras la venta mixta (1 punto), el cliente paga el saldo de $1.210 con Efectivo, que es un
     * medio ELEGIDO: el débito queda `pagado` y los puntos siguen en 1, sin movimientos nuevos.
     *
     * @group puntos
     * @test
     */
    public function test_el_cobro_posterior_con_un_medio_elegido_no_suma()
    {
        $this->dar_extencion();
        $this->programa_de_masquito();

        $cliente = $this->cliente_de_cuenta_corriente();

        $venta = $this->vender_mixta();

        $lote_antes         = $this->lote_de_la_venta($venta);
        $movimientos_antes  = $this->movimientos_del_cliente($cliente)->count();

        // current_date = 1: el cobro de todos los días, el default de la SPA.
        $this->pagar($cliente, self::MITAD_VENTA, 1)->assertStatus(201);

        $this->assertEquals(
            'pagado',
            $this->debito_de_la_venta($venta)->fresh()->status,
            'El cobro del saldo tiene que haber saldado el débito (si no, el test no mide lo que dice).'
        );

        $this->assertEqualsWithDelta(1, $this->puntos_de_la_venta($venta), self::DELTA, 'El cobro posterior no suma ni resta puntos.');
        $this->assertEquals($lote_antes->id, $this->lote_de_la_venta($venta)->id);
        $this->assertEquals(
            $movimientos_antes,
            $this->movimientos_del_cliente($cliente)->count(),
            'El cobro posterior no puede escribir movimientos de puntos.'
        );
        $this->assertEqualsWithDelta(1, $this->saldo_de_puntos($cliente), self::DELTA);
    }

    /**
     * Una venta toda a cuenta corriente que el cliente paga ENTERA después con un medio elegido
     * sigue en 0: es la regla que cambia respecto de hoy (sin filtro suma al pagarse entera).
     *
     * @group puntos
     * @test
     */
    public function test_venta_toda_a_cuenta_corriente_pagada_despues_sigue_en_0()
    {
        $this->dar_extencion();
        $this->programa_de_masquito();

        $cliente = $this->cliente_de_cuenta_corriente();

        $venta = $this->vender_a_cuenta_corriente();

        $this->pagar($cliente, self::TOTAL_VENTA, 1)->assertStatus(201);

        $this->assertEquals(
            'pagado',
            $this->debito_de_la_venta($venta)->fresh()->status,
            'La venta tiene que haber quedado saldada (si no, el test no mide lo que dice).'
        );
        $this->assertCount(
            0,
            $this->movimientos_de_la_venta($venta),
            'Con el filtro prendido, una venta toda a cuenta corriente pagada después con un medio elegido sigue sin sumar.'
        );
        $this->assertEqualsWithDelta(0, $this->saldo_de_puntos($cliente), self::DELTA);
    }

    /**
     * Recalcular la cuenta ENTERA (`current_date = 0`, que re-imputa todos los pagos y reconcilia
     * todas las ventas) no cambia los puntos: la mixta conserva su lote y la venta toda a cuenta
     * corriente, aunque se salde en ese recálculo, sigue en 0.
     *
     * @group puntos
     * @test
     */
    public function test_recalcular_la_cuenta_entera_no_cambia_los_puntos()
    {
        $this->dar_extencion();
        $this->programa_de_masquito();

        $cliente = $this->cliente_de_cuenta_corriente();

        $mixta  = $this->vender_mixta();
        $entera = $this->vender_a_cuenta_corriente();

        $lote_antes = $this->lote_de_la_venta($mixta);

        // Salda lo que falta de las dos: $1.210 de la mixta y $2.420 de la otra, recalculando todo.
        $this->pagar($cliente, self::MITAD_VENTA + self::TOTAL_VENTA, 0)->assertStatus(201);

        $this->assertEquals('pagado', $this->debito_de_la_venta($mixta)->fresh()->status);
        $this->assertEquals('pagado', $this->debito_de_la_venta($entera)->fresh()->status);

        $lote_despues = $this->lote_de_la_venta($mixta);

        $this->assertEquals($lote_antes->id, $lote_despues->id, 'El recálculo no puede rehacer el lote de la mixta.');
        $this->assertEqualsWithDelta(1, (float) $lote_despues->puntos, self::DELTA);
        $this->assertCount(0, $this->movimientos_de_la_venta($entera), 'La venta toda a cuenta corriente sigue en 0 aunque se salde en el recálculo.');
        $this->assertEqualsWithDelta(1, $this->saldo_de_puntos($cliente), self::DELTA);
    }
}
