<?php

namespace Tests\Feature\Remitos;

/**
 * Remitos y entregas (a3a) - doble clic y numeracion.
 *
 * Cubre CA16: dos pedidos con el mismo `client_token` dejan un solo remito (la segunda respuesta es
 * 200 con el mismo id) y el stock se descuenta una vez; los numeros son 1, 2, 3 por dueño y los
 * remitos de otro comercio no se cuentan.
 *
 * IMPORTANTE (PHP 7.4): el codigo tiene que correr en PHP 7.4 (ver RESTRICCIONES.md de la mision).
 */
class Doble_clic_y_numeracion_Test extends RemitosTestCase
{
    /**
     * CA16: el doble clic del SPA (el mismo `client_token` dos veces) crea un solo remito y descuenta
     * una sola vez; con otro token es otro remito.
     *
     * @group remitos
     * @test
     */
    public function test_doble_clic_con_el_mismo_token()
    {
        $e = $this->escenario_remitos();

        $venta = $this->venta_por_remitos([[$e['a'], 12, 100]], $e['cliente']);

        $primero = $this->emitir_remito($venta, [[$e['a'], 6]], ['client_token' => 'zz-doble-clic']);

        $primero->assertStatus(201);

        $segundo = $this->emitir_remito($venta, [[$e['a'], 6]], ['client_token' => 'zz-doble-clic']);

        $segundo->assertStatus(200);

        $this->assertEquals($primero->json('model.id'), $segundo->json('model.id'), 'La segunda respuesta es el mismo remito.');
        $this->assertEquals(1, $this->cantidad_de_remitos(), 'Un solo remito.');
        $this->assertEquals(44.0, $this->stock_en_deposito($e['a'], $e['d1']->id), 'El stock se descuenta una sola vez: 50 - 6.');
        $this->assertCount(1, $this->movimientos($e['a'], 'Remito'), 'Un solo movimiento.');

        /* Control: con otro token es otro remito. */
        $tercero = $this->emitir_remito($venta, [[$e['a'], 2]], ['client_token' => 'zz-otro-clic']);

        $tercero->assertStatus(201);

        $this->assertNotEquals($primero->json('model.id'), $tercero->json('model.id'));
        $this->assertEquals(42.0, $this->stock_en_deposito($e['a'], $e['d1']->id), 'El segundo remito de verdad baja otras 2.');
    }

    /**
     * CA16: numeros 1, 2 y 3 por dueño (entrega, entrega y muestra comparten la serie) y los remitos
     * de otro comercio no empujan la numeracion.
     *
     * @group remitos
     * @test
     */
    public function test_numeracion_por_duenio()
    {
        $e = $this->escenario_remitos();

        /* Otro comercio ya tiene su remito numero 9: el dueño del fixture empieza igual en 1. */
        $otro_user_id = $this->remitos_otro_duenio();

        $this->remitos_sembrar_remito_ajeno($otro_user_id, 9);

        $venta = $this->venta_por_remitos([[$e['a'], 12, 100]], $e['cliente']);

        $uno = $this->remito_ok($venta, [[$e['a'], 2]]);
        $dos = $this->remito_ok($venta, [[$e['a'], 2]]);
        $tres = $this->muestra_ok([[$e['a'], 1]], ['client_id' => $e['cliente']->id, 'address_id' => $e['d1']->id]);

        $this->assertEquals(1, (int) $uno['num'], 'El primer remito del dueño es el 1.');
        $this->assertEquals(2, (int) $dos['num']);
        $this->assertEquals(3, (int) $tres['num'], 'La muestra sigue la misma serie.');
    }
}
