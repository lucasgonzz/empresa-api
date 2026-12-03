<?php

namespace Tests\Feature\Remitos;

use App\Models\Caja;
use Illuminate\Support\Facades\DB;

/**
 * Factura de remitos (a3b) - ronda 3: la guarda de cambio de cliente y de moneda tambien frena a una
 * venta de CONTADO (que no va a la cuenta corriente). Antes la guarda `remitos_facturados` quedaba
 * despues del corte "el debito no se muda" y solo frenaba a las ventas a cuenta corriente: una venta
 * de contado con remitos facturados cambiaba de cliente y el remito siguiente se facturaba al cliente
 * nuevo.
 *
 * El comercio del test no tiene cajas (con cajas, editar una venta ya cobrada da 409 antes de llegar
 * a esta guarda).
 *
 * IMPORTANTE (PHP 7.4): el codigo tiene que correr en PHP 7.4 (ver RESTRICCIONES.md de la mision).
 */
class Factura_de_remitos_ronda_3_venta_de_contado_Test extends RemitosTestCase
{
    use FacturaDeRemitosEscenarios;

    /**
     * Escenario: comercio sin cajas, venta por remitos de contado (sin cuenta corriente) de A 12 x 100
     * con dos remitos (6 y 6) y el primero facturado.
     *
     * @return array  Escenario base mas 'venta' (contado), 'remito_1', 'remito_2' y 'otro' (cliente).
     */
    protected function escenario_de_contado_facturado()
    {
        $e = $this->escenario_factura_sin_ventas();

        Caja::where('user_id', $this->usuario()->id)->delete();

        $e['otro'] = $this->factura_cliente_nuevo('Almacén Norte');

        $e['venta'] = $this->venta_por_remitos([[$e['a'], 12, 100]], $e['cliente'], ['save_current_acount' => 0]);

        $this->assertEquals(0, DB::table('current_acounts')->where('sale_id', $e['venta']->id)->count(), 'Precondicion: la venta es de contado (no esta en la cuenta corriente).');
        $this->assertEquals(0, Caja::where('user_id', $this->usuario()->id)->count(), 'Precondicion: el comercio no tiene cajas.');

        $e['remito_1'] = $this->remito_ok($e['venta'], [[$e['a'], 6]]);
        $e['remito_2'] = $this->remito_ok($e['venta'], [[$e['a'], 6]]);

        return $e;
    }

    /**
     * Venta de contado con un remito facturado: cambiarle el cliente es 422 `remitos_facturados`, no
     * cambia nada y el remito siguiente se sigue facturando al cliente de la venta. Control: antes de
     * facturar, la misma edicion pasa (la guarda es la de los remitos, no otra).
     *
     * @group remitos
     * @test
     */
    public function test_venta_de_contado_con_remitos_facturados_no_cambia_de_cliente()
    {
        $e = $this->escenario_de_contado_facturado();

        $items = $this->remitos_items([[$e['a'], 12, 100]]);
        $extra = ['uses_delivery_notes' => 1, 'save_current_acount' => 0];

        $this->remitos_avanzar_reloj();

        $control = $this->actualizar_venta($e['venta'], $items, $extra + ['client_id' => $e['otro']->id]);

        $this->assertEquals(200, $control->getStatusCode(), 'Control: antes de facturar la venta de contado cambia de cliente. Cuerpo: '.substr($control->getContent(), 0, 300));

        $this->remitos_avanzar_reloj();

        $this->actualizar_venta($e['venta'], $items, $extra + ['client_id' => $e['cliente']->id])->assertStatus(200);

        $this->factura_ok($e['cliente'], [$e['remito_1']['id']]);

        $this->remitos_avanzar_reloj();

        $respuesta = $this->actualizar_venta($e['venta'], $items, $extra + ['client_id' => $e['otro']->id]);

        $respuesta->assertStatus(422);

        $this->assertTrue((bool) $respuesta->json('cambio_de_cuenta_rechazado'));
        $this->assertEquals('remitos_facturados', $respuesta->json('motivo'));
        $this->assertEquals($e['cliente']->id, (int) DB::table('sales')->where('id', $e['venta']->id)->value('client_id'), 'El cliente no cambio.');

        $this->facturar_remitos($e['cliente'], [$e['remito_2']['id']])->assertStatus(201);
    }

    /**
     * Venta de contado con un remito facturado: cambiarle la moneda es 422 `remitos_facturados` y la
     * venta sigue en pesos.
     *
     * @group remitos
     * @test
     */
    public function test_venta_de_contado_con_remitos_facturados_no_cambia_de_moneda()
    {
        $e = $this->escenario_de_contado_facturado();

        $items = $this->remitos_items([[$e['a'], 12, 100]]);
        $extra = ['uses_delivery_notes' => 1, 'save_current_acount' => 0];

        $this->factura_ok($e['cliente'], [$e['remito_1']['id']]);

        $this->remitos_avanzar_reloj();

        $respuesta = $this->actualizar_venta($e['venta'], $items, $extra + ['moneda_id' => 2, 'valor_dolar' => 1000]);

        $respuesta->assertStatus(422);

        $this->assertEquals('remitos_facturados', $respuesta->json('motivo'));
        $this->assertEquals(1, (int) DB::table('sales')->where('id', $e['venta']->id)->value('moneda_id'), 'La moneda no cambio.');
    }
}
