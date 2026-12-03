<?php

namespace Tests\Feature\Remitos;

use App\Models\Sale;
use App\Models\StockMovement;
use Illuminate\Support\Facades\DB;

/**
 * Remitos y entregas (a3a) - remito de muestra: descuenta stock sin deuda, sin venta y sin factura.
 *
 * Cubre CA7: la muestra comparte la serie de numeros de los remitos, baja el stock con el concepto
 * 'Remito de muestra' (sin `sale_id`), no crea ventas, ni movimientos de cuenta corriente, ni
 * comprobantes; puede ir a un destinatario que no es cliente; exige deposito y cliente o
 * destinatario; y emitirla exige el permiso `remitos.muestras`.
 *
 * IMPORTANTE (PHP 7.4): el codigo tiene que correr en PHP 7.4 (ver RESTRICCIONES.md de la mision).
 */
class Remito_de_muestra_Test extends RemitosTestCase
{
    /**
     * CA7: tras dos remitos (stock de A en 40), una muestra de 3 A a Heladería Sur es el remito 3,
     * deja A en 37 con un movimiento 'Remito de muestra' sin venta y no toca ventas, cuenta
     * corriente ni comprobantes.
     *
     * @group remitos
     * @test
     */
    public function test_muestra_baja_stock_sin_deuda_ni_venta_ni_factura()
    {
        $e = $this->escenario_remitos();

        $venta = $this->venta_por_remitos([
            [$e['a'], 12, 100],
            [$e['b'], 10, 200],
            [$e['c'], 4, 50],
        ], $e['cliente']);

        $this->remito_ok($venta, [[$e['a'], 6], [$e['b'], 5], [$e['c'], 2]]);
        $this->remito_ok($venta, [[$e['a'], 4], [$e['b'], 5]]);

        $this->assertEquals(40.0, $this->stock_en_deposito($e['a'], $e['d1']->id), 'Precondicion: A en 40.');

        $ventas_antes = Sale::count();
        $cuenta_antes = $this->movimientos_de_cuenta_de($e['cliente']);
        $saldo_antes = $this->saldo_del_cliente($e['cliente']);
        $facturas_antes = DB::table('afip_tickets')->count();

        $muestra = $this->muestra_ok([[$e['a'], 3]], ['client_id' => $e['cliente']->id, 'address_id' => $e['d1']->id]);

        $this->assertEquals(3, (int) $muestra['num'], 'La muestra comparte la serie de numeros: es el 3.');
        $this->assertEquals('sample', $muestra['type']);

        $this->assertEquals(37.0, $this->stock_en_deposito($e['a'], $e['d1']->id), 'La muestra baja el stock de A de 40 a 37.');

        $movimientos = $this->movimientos($e['a'], 'Remito de muestra');

        $this->assertCount(1, $movimientos, 'Un movimiento de concepto Remito de muestra.');
        $this->assertNull($movimientos[0]->sale_id, 'El movimiento de una muestra no lleva sale_id.');
        $this->assertEquals(-3.0, (float) $movimientos[0]->amount);
        $this->assertEquals($e['d1']->id, (int) $movimientos[0]->from_address_id);

        $this->assertEquals($ventas_antes, Sale::count(), 'La muestra no crea ventas.');
        $this->assertEquals($cuenta_antes, $this->movimientos_de_cuenta_de($e['cliente']), 'La muestra no crea movimientos de cuenta corriente.');
        $this->assertEquals($saldo_antes, $this->saldo_del_cliente($e['cliente']), 'El saldo del cliente no cambia.');
        $this->assertEquals($facturas_antes, DB::table('afip_tickets')->count(), 'La muestra no genera comprobantes.');
    }

    /**
     * CA7: una muestra a un destinatario que no es cliente ("Feria Expo Helado") sale bien.
     *
     * @group remitos
     * @test
     */
    public function test_muestra_a_destinatario()
    {
        $e = $this->escenario_remitos();

        $muestra = $this->muestra_ok([[$e['a'], 2]], ['recipient_name' => 'Feria Expo Helado', 'address_id' => $e['d1']->id]);

        $this->assertEquals('Feria Expo Helado', $muestra['recipient_name']);
        $this->assertNull($muestra['client_id'], 'Sin cliente.');

        $this->assertEquals(48.0, $this->stock_en_deposito($e['a'], $e['d1']->id), 'La muestra baja el stock.');

        $this->assertEquals('Feria Expo Helado', $this->remito_en_base($muestra['id'])->recipient_name);
    }

    /**
     * CA7: validaciones (422, y no se graba nada): sin cliente ni destinatario, sin deposito
     * teniendo depositos, sin renglones y con cantidad 0.
     *
     * @group remitos
     * @test
     */
    public function test_validaciones()
    {
        $e = $this->escenario_remitos();

        $remitos_antes = $this->cantidad_de_remitos();

        $sin_destino = $this->emitir_muestra([[$e['a'], 1]], ['address_id' => $e['d1']->id]);

        $sin_destino->assertStatus(422);

        $sin_deposito = $this->emitir_muestra([[$e['a'], 1]], ['client_id' => $e['cliente']->id]);

        $sin_deposito->assertStatus(422);

        $this->assertEquals($this->remitos_mensajes()['muestra_sin_deposito'], $sin_deposito->json('message'));

        $this->emitir_muestra([], ['client_id' => $e['cliente']->id, 'address_id' => $e['d1']->id])->assertStatus(422);

        $this->emitir_muestra([[$e['a'], 0]], ['client_id' => $e['cliente']->id, 'address_id' => $e['d1']->id])->assertStatus(422);

        $this->assertEquals($remitos_antes, $this->cantidad_de_remitos(), 'Ninguna de las cuatro dejo un remito.');
        $this->assertEquals(50.0, $this->stock_en_deposito($e['a'], $e['d1']->id), 'El stock no cambia.');
        $this->assertEquals(0, StockMovement::where('article_id', $e['a']->id)->where('concepto_stock_movement_id', $this->concepto_id('Remito de muestra'))->count(), 'Ningun movimiento de muestra.');
    }

    /**
     * CA7: un empleado sin `remitos.muestras` recibe 403 con el mensaje del plan y no pasa nada;
     * con el permiso, 201.
     *
     * @group remitos
     * @test
     */
    public function test_permiso_remitos_muestras()
    {
        $e = $this->escenario_remitos();

        $sin_permiso = $this->remitos_empleado([]);
        $con_permiso = $this->remitos_empleado(['remitos.muestras']);

        $payload = ['client_id' => $e['cliente']->id, 'address_id' => $e['d1']->id];

        $this->remitos_actuar_como($sin_permiso);

        $rechazada = $this->emitir_muestra([[$e['a'], 1]], $payload);

        $rechazada->assertStatus(403);

        $this->assertEquals($this->remitos_mensajes()['sin_permiso_muestra'], $rechazada->json('message'));

        $this->remitos_volver_al_duenio();

        $this->assertEquals(50.0, $this->stock_en_deposito($e['a'], $e['d1']->id), 'El rechazo no movio stock.');
        $this->assertEquals(0, $this->cantidad_de_remitos(), 'El rechazo no dejo remito.');

        $this->remitos_actuar_como($con_permiso);

        $aceptada = $this->emitir_muestra([[$e['a'], 1]], $payload);

        $aceptada->assertStatus(201);

        $this->remitos_volver_al_duenio();

        $this->assertEquals(49.0, $this->stock_en_deposito($e['a'], $e['d1']->id), 'Con el permiso, la muestra baja el stock.');
        $this->assertEquals(1, $this->cantidad_de_remitos(), 'Un remito.');
    }
}
