<?php

namespace Tests\Feature\Contabilidad;

use App\Models\Cheque;

/**
 * Contabilidad (b1) - cobro a un cliente con cheque, deposito del cheque y cheque rechazado (CA6).
 *
 * El cobro (`POST api/current-acount/pago`) asienta Valores a depositar contra Deudores; cobrar el
 * cheque (`PUT api/cheque/cobrar`) lo pasa a la subcuenta del banco elegido; rechazarlo lo devuelve
 * a Deudores. Para que el deposito sepa a que banco fue, el cheque guarda `caja_id`.
 *
 * IMPORTANTE (PHP 7.4): el codigo tiene que correr en PHP 7.4 (ver RESTRICCIONES.md de la mision).
 */
class Cobro_con_cheque_y_deposito_Test extends ContabilidadTestCase
{
    /**
     * CA6: el cliente debe 1.210 y paga con un cheque de 1.210: Valores a depositar 1.210 D y Deudores
     * 0. Al cobrar el cheque en la caja "Banco Nación": la subcuenta del banco 1.210 D y Valores a
     * depositar 0; el cheque guarda la caja.
     *
     * @group contabilidad
     * @test
     */
    public function test_cobro_con_cheque_y_deposito()
    {
        $this->activar_contabilidad();

        $banco = $this->crear_caja_abierta('Banco Nación');

        $articulo = $this->articulo_con_costo('zz Articulo cobro cheque', 600);

        $cliente = $this->crear_cliente_cc('zz Cliente cobro con cheque');

        $this->venta_a_cuenta_corriente($articulo, 1, 1210, $cliente);

        $cheque = $this->cobrar_con_cheque($cliente, 1210, 'CC-1210');

        $this->procesar();

        $this->assertEqualsWithDelta(1210, $this->delta('1.1.02'), self::DELTA, 'Valores a depositar despues del cobro');
        $this->assertEqualsWithDelta(0, $this->delta('1.1.03'), self::DELTA, 'Deudores despues del cobro (la venta y el cobro se compensan)');

        /* Deposito del cheque en el banco. */
        $this->avanzar_reloj();

        $this->putJson('api/cheque/cobrar', ['cheque_id' => $cheque->id, 'caja_id' => $banco->id])->assertStatus(200);

        $this->assertEquals($banco->id, (int) Cheque::find($cheque->id)->caja_id, 'Cobrar el cheque guarda a que caja fue.');

        $this->procesar();

        $this->assertEqualsWithDelta(0, $this->delta('1.1.02'), self::DELTA, 'Valores a depositar despues del deposito');
        $this->assertEqualsWithDelta(1210, $this->delta_por_nombre('Banco Nación'), self::DELTA, 'La subcuenta del banco recibe el cheque');
        $this->assertEqualsWithDelta(0, $this->delta('1.1.03'), self::DELTA, 'Deudores sigue en 0');

        $asientos = $this->activos_de('cheques', $cheque->id);

        $this->assertCount(1, $asientos, 'El cheque cobrado tiene su asiento.');

        $this->assert_balancea($asientos[0]->id);
    }

    /**
     * CA6: un cheque de 500 rechazado vuelve la deuda a Deudores y saca el valor de cartera.
     *
     * @group contabilidad
     * @test
     */
    public function test_cheque_rechazado_vuelve_a_deudores()
    {
        $this->activar_contabilidad();

        $articulo = $this->articulo_con_costo('zz Articulo cheque rechazado', 300);

        $cliente = $this->crear_cliente_cc('zz Cliente cheque rechazado');

        $this->venta_a_cuenta_corriente($articulo, 1, 500, $cliente);

        $cheque = $this->cobrar_con_cheque($cliente, 500, 'CC-RECH');

        $this->procesar();

        $this->assertEqualsWithDelta(0, $this->delta('1.1.03'), self::DELTA, 'Deudores despues del cobro');
        $this->assertEqualsWithDelta(500, $this->delta('1.1.02'), self::DELTA, 'Valores a depositar despues del cobro');

        $this->avanzar_reloj();

        $this->putJson('api/cheque/rechazar', ['cheque_id' => $cheque->id, 'notas' => 'Sin fondos'])->assertStatus(200);

        $this->procesar();

        $this->assertEqualsWithDelta(500, $this->delta('1.1.03'), self::DELTA, 'Deudores vuelve a 500 D');
        $this->assertEqualsWithDelta(0, $this->delta('1.1.02'), self::DELTA, 'Valores a depositar vuelve a 0');

        $this->assertCount(1, $this->activos_de('cheques', $cheque->id), 'El cheque rechazado tiene su asiento.');
    }
}
