<?php

namespace Tests\Feature\Contabilidad;

use App\Models\Cheque;

/**
 * Contabilidad (b1) - pagos a proveedores (CA7): por transferencia desde un banco, con cheque propio
 * (diferido a pagar, que se cancela al pagarlo) y con un cheque endosado de un cliente.
 *
 * El pago (`POST api/current-acount/pago`) asienta Proveedores contra los medios de pago de SU
 * propio desglose; no se asienta nada desde el movimiento de caja que genera.
 *
 * IMPORTANTE (PHP 7.4): el codigo tiene que correr en PHP 7.4 (ver RESTRICCIONES.md de la mision).
 */
class Pago_a_proveedor_Test extends ContabilidadTestCase
{
    /**
     * Compra con factura de 12.650 (CA5) a un proveedor nuevo y el banco "Banco Nación".
     *
     * @return array  [proveedor, banco]
     */
    protected function compra_y_banco()
    {
        $this->activar_contabilidad();

        $banco = $this->crear_caja_abierta('Banco Nación');

        $proveedor = $this->crear_proveedor_cc('zz Proveedor contable pagos');

        $this->compra_con_factura($proveedor, 10000, 2100, 300, 250, '2030-06-01');

        $this->procesar();

        return [$proveedor, $banco];
    }

    /**
     * CA7: pago de 12.650 por transferencia desde "Banco Nación": Proveedores 0 y el banco en -12.650.
     *
     * @group contabilidad
     * @test
     */
    public function test_pago_por_transferencia()
    {
        list($proveedor, $banco) = $this->compra_y_banco();

        $this->assertEqualsWithDelta(-12650, $this->delta('2.1.01'), self::DELTA, 'Precondicion: se debe la compra.');

        $pago = $this->registrar_pago('provider', $proveedor->id, [$this->fila_de_pago('Transferencia', 12650, $banco->id)]);

        $this->procesar();

        $this->assertEqualsWithDelta(0, $this->delta('2.1.01'), self::DELTA, 'Proveedores queda en 0');
        $this->assertEqualsWithDelta(-12650, $this->delta_por_nombre('Banco Nación'), self::DELTA, 'El banco paga 12.650');

        $asientos = $this->activos_de('current_acounts', $pago->id);

        $this->assertCount(1, $asientos, 'El pago tiene su asiento.');

        $this->assert_balancea($asientos[0]->id);
    }

    /**
     * CA7: pago de 2.000 con cheque propio: Cheques diferidos a pagar 2.000 H; al pagar ese cheque
     * desde "Banco Nación" el diferido vuelve a 0 y el banco baja 2.000.
     *
     * @group contabilidad
     * @test
     */
    public function test_pago_con_cheque_propio_y_debito()
    {
        list($proveedor, $banco) = $this->compra_y_banco();

        $pago = $this->registrar_pago('provider', $proveedor->id, [$this->fila_de_cheque(2000, 'PROP-2000')]);

        $cheque = Cheque::where('current_acount_id', $pago->id)->where('tipo', 'emitido')->first();

        $this->assertNotNull($cheque, 'Precondicion: el pago con cheque deja un cheque emitido.');

        $this->procesar();

        $this->assertEqualsWithDelta(-2000, $this->delta('2.1.02'), self::DELTA, 'Cheques diferidos a pagar 2.000 H');
        $this->assertEqualsWithDelta(-10650, $this->delta('2.1.01'), self::DELTA, 'Proveedores baja 2.000');

        /* Se paga el cheque desde el banco. */
        $this->avanzar_reloj();

        $this->putJson('api/cheque/pagar', ['cheque_id' => $cheque->id, 'caja_id' => $banco->id])->assertStatus(200);

        $this->assertEquals($banco->id, (int) Cheque::find($cheque->id)->caja_id, 'Pagar el cheque guarda de que caja salio.');

        $this->procesar();

        $this->assertEqualsWithDelta(0, $this->delta('2.1.02'), self::DELTA, 'Cheques diferidos a pagar vuelve a 0');
        $this->assertEqualsWithDelta(-2000, $this->delta_por_nombre('Banco Nación'), self::DELTA, 'El banco paga el cheque');
    }

    /**
     * CA7: pago con un cheque endosado de 400 (recibido de un cliente): Valores a depositar baja 400.
     *
     * @group contabilidad
     * @test
     */
    public function test_pago_con_cheque_endosado()
    {
        list($proveedor, $banco) = $this->compra_y_banco();

        $cliente = $this->crear_cliente_cc('zz Cliente del cheque endosado');

        $recibido = $this->cobrar_con_cheque($cliente, 400, 'ENDO-400');

        $this->procesar();

        $this->assertEqualsWithDelta(400, $this->delta('1.1.02'), self::DELTA, 'Precondicion: el cheque esta en cartera.');

        $fila = $this->fila_de_pago('Cheque', 400, null, [
            'cheque_id'       => $recibido->id,
            'numero'          => $recibido->numero,
            'banco'           => $recibido->banco,
            'cheque_banco_id' => is_null($recibido->cheque_banco_id) ? 0 : $recibido->cheque_banco_id,
            'fecha_emision'   => $recibido->fecha_emision->format('Y-m-d'),
            'fecha_pago'      => $recibido->fecha_pago->format('Y-m-d'),
            'es_echeq'        => (int) $recibido->es_echeq,
            'notes'           => (string) $recibido->notes,
        ]);

        $pago = $this->registrar_pago('provider', $proveedor->id, [$fila]);

        $this->procesar();

        $this->assertEqualsWithDelta(0, $this->delta('1.1.02'), self::DELTA, 'Valores a depositar baja 400 al endosarlo');
        $this->assertEqualsWithDelta(-12250, $this->delta('2.1.01'), self::DELTA, 'Proveedores baja 400');

        $asientos = $this->activos_de('current_acounts', $pago->id);

        $this->assertCount(1, $asientos, 'El pago con endoso tiene su asiento.');

        $this->assert_balancea($asientos[0]->id);
    }
}
