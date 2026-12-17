<?php

namespace Tests\Feature\CambioDeListaEnVentaDePedido;

use App\Models\CurrentAcount;
use App\Models\Sale;
use Illuminate\Support\Facades\DB;

/**
 * Misión soporte-t205-m68, CA2 y CA3: pasar la MISMA venta de un pedido web a MAYORISTA y volver a
 * LISTA 1, por el flujo que hace la SPA:
 *
 *   1. `POST api/vender/articulos-para-recalcular-precios` con `price_type_id` (vista previa);
 *   2. la SPA arma los renglones con los precios que devolvió ese endpoint (sin `pivot`);
 *   3. `PUT api/sale/{id}` con `cambio_de_lista_de_precios: true`.
 *
 * Se afirma que se actualiza LA MISMA venta (no nace otra), con UN solo débito de cuenta corriente,
 * el saldo exacto, el stock sin movimientos nuevos, y que el pedido original y la lista del cliente
 * conservan sus valores.
 *
 * ESTADO ESPERADO ANTES DE IMPLEMENTAR: ROJO, pero SÓLO por el paso 1. Con la API de hoy el PUT con
 * la clave nueva la ignora y da 200 (el PLAN §7 lo anticipa), de modo que el único rojo honesto es
 * que el endpoint todavía no devuelve `precio_en_lista` para armar los precios. Los asserts del
 * paso 3 (misma venta, un débito, saldo, stock, pedido) son los que protegen la implementación
 * y hoy no llegan a ejecutarse.
 *
 * @group cambio_de_lista
 */
class Guardar_otra_lista_y_volver_Test extends CambioDeListaTestCase
{
    /**
     * Paso 1 y 2 del flujo: pide los precios de la lista al endpoint y arma de ahí los dos precios
     * del PUT. Falla si el endpoint no confirma que cada renglón tiene precio en la lista.
     *
     * @param  \App\Models\PriceType  $lista
     * @return array  [precio_a, precio_b]
     */
    protected function precios_que_devuelve_el_endpoint($lista)
    {
        $response = $this->pedir_precios_de_lista($lista);

        $this->assertEquals(200, $response->getStatusCode(), 'El endpoint tenía que contestar 200. Cuerpo: '.substr($response->getContent(), 0, 400));

        $filas = $response->json('renglones');

        $this->assertArrayHasKey('precio_en_lista', $filas[0], 'La vista previa necesita precio_en_lista para saber si se puede cambiar de lista.');
        $this->assertArrayHasKey('precio_en_lista', $filas[1], 'La vista previa necesita precio_en_lista para saber si se puede cambiar de lista.');
        $this->assertTrue($filas[0]['precio_en_lista'], 'A tiene precio en la lista elegida.');
        $this->assertTrue($filas[1]['precio_en_lista'], 'B/Negra tiene precio en la lista elegida.');

        return [
            $this->precio_de_la_respuesta($filas[0], $lista->id),
            $this->precio_de_la_respuesta($filas[1], $lista->id),
        ];
    }

    /**
     * Afirma el estado de la venta después de guardar una lista: misma venta, renglones, un solo
     * débito con el total, saldo exacto, stock y pedido intactos.
     *
     * @param  \App\Models\PriceType  $lista
     * @param  float  $precio_a
     * @param  float  $precio_b
     * @param  float  $total
     * @param  string  $contexto
     * @return void
     */
    protected function assert_venta_guardada_en($lista, $precio_a, $precio_b, $total, $contexto)
    {
        // La misma venta: no nace otra para el pedido.
        $this->assertEquals(1, Sale::where('order_id', $this->pedido->id)->count(), $contexto.': tiene que seguir habiendo UNA sola venta del pedido.');
        $this->assertEquals($this->venta->id, Sale::where('order_id', $this->pedido->id)->value('id'), $contexto.': tiene que ser la misma venta.');

        $venta = Sale::find($this->venta->id);

        $this->assertEquals($lista->id, $venta->price_type_id, $contexto.': la venta tiene que quedar en la lista elegida.');
        $this->assertEqualsWithDelta($total, (float) $venta->total, self::DELTA, $contexto.': total de la venta.');

        // Renglones: precio nuevo; cantidad, variante y descuento conservados.
        $renglones = $this->renglones_guardados();

        $this->assertEqualsWithDelta($precio_a, $renglones['a']['price'], self::DELTA, $contexto.': precio de A.');
        $this->assertEqualsWithDelta($precio_b, $renglones['b']['price'], self::DELTA, $contexto.': precio de B.');
        $this->assertEquals(2, $renglones['a']['amount'], $contexto.': cantidad de A.');
        $this->assertEquals(3, $renglones['b']['amount'], $contexto.': cantidad de B.');
        $this->assertEquals($this->negra->id, $renglones['b']['variant'], $contexto.': la variante de B se conserva.');
        $this->assertEquals(10, $renglones['a']['discount'], $contexto.': el descuento de A se conserva.');

        // Cuenta corriente: UN solo débito, con el total nuevo, y el saldo exacto (cálculo independiente).
        $debitos = $this->debitos_de_la_venta($this->venta);

        $this->assertCount(1, $debitos, $contexto.': tiene que haber UN solo débito de la venta (sin duplicar el cargo).');
        $this->assertEqualsWithDelta($total, (float) $debitos->first()->debe, self::DELTA, $contexto.': el débito tiene que valer el total nuevo.');

        $this->assert_saldo_independiente(
            $this->cliente,
            self::PESOS,
            $this->saldo_inicial + ($total - self::TOTAL_EN_L1),
            $contexto
        );

        // Stock: las mismas cantidades, así que no hay movimientos ni cambios.
        $foto = $this->foto_de_referencia();

        $this->assertEquals(48, $foto['stock_a'], $contexto.': stock de A.');
        $this->assertEquals(27, $foto['stock_negra'], $contexto.': stock de la variante Negra.');
        $this->assertEquals($this->foto_inicial['stock_movements'], $foto['stock_movements'], $contexto.': no puede haber movimientos de stock nuevos.');

        // El pedido original y la lista del cliente conservan sus valores.
        $this->assertEquals($this->foto_inicial['order_total'], $foto['order_total'], $contexto.': el total del pedido no cambia.');
        $this->assertEquals($this->foto_inicial['article_order'], $foto['article_order'], $contexto.': los renglones del pedido no cambian.');
        $this->assertEquals($this->lista_1->id, $foto['client_price_type'], $contexto.': la lista asignada al cliente no cambia.');
    }

    /**
     * CA2: pasar la venta a MAYORISTA con los precios que devuelve el endpoint.
     *
     * @test
     */
    public function test_mayorista_actualiza_la_misma_venta_con_un_solo_debito()
    {
        list($precio_a, $precio_b) = $this->precios_que_devuelve_el_endpoint($this->mayorista);

        $this->assertEqualsWithDelta(self::A_EN_MAY, $precio_a, self::DELTA);
        $this->assertEqualsWithDelta(self::B_EN_MAY, $precio_b, self::DELTA);

        $this->editar_ok($this->venta, $this->payload_de_cambio($this->mayorista, $precio_a, $precio_b, self::TOTAL_EN_MAY));

        $this->assert_venta_guardada_en($this->mayorista, self::A_EN_MAY, self::B_EN_MAY, self::TOTAL_EN_MAY, 'CA2 MAYORISTA');

        // El saldo del cliente bajó exactamente 660 (3.300 → 2.640).
        $this->assertEqualsWithDelta($this->saldo_inicial - 660, $this->saldo_crudo(), self::DELTA, 'CA2: el saldo tiene que bajar exactamente 660.');
    }

    /**
     * CA3: de MAYORISTA se vuelve a LISTA 1 (ida y vuelta) y todo queda como al principio.
     *
     * @test
     */
    public function test_volver_a_lista_1()
    {
        // Ida: MAYORISTA con los precios que devuelve el endpoint.
        list($precio_a, $precio_b) = $this->precios_que_devuelve_el_endpoint($this->mayorista);

        $this->editar_ok($this->venta, $this->payload_de_cambio($this->mayorista, $precio_a, $precio_b, self::TOTAL_EN_MAY));

        $this->assert_venta_guardada_en($this->mayorista, self::A_EN_MAY, self::B_EN_MAY, self::TOTAL_EN_MAY, 'CA3 ida');

        // Vuelta: LISTA 1, con los precios que devuelve el endpoint para esa lista.
        list($precio_a, $precio_b) = $this->precios_que_devuelve_el_endpoint($this->lista_1);

        $this->assertEqualsWithDelta(self::A_EN_L1, $precio_a, self::DELTA);
        $this->assertEqualsWithDelta(self::B_EN_L1, $precio_b, self::DELTA);

        $this->editar_ok($this->venta, $this->payload_de_cambio($this->lista_1, $precio_a, $precio_b, self::TOTAL_EN_L1));

        $this->assert_venta_guardada_en($this->lista_1, self::A_EN_L1, self::B_EN_L1, self::TOTAL_EN_L1, 'CA3 vuelta');

        // El saldo vuelve exactamente al de la foto inicial.
        $this->assertEqualsWithDelta($this->saldo_inicial, $this->saldo_crudo(), self::DELTA, 'CA3: el saldo del cliente tiene que volver al inicial.');
    }
}
