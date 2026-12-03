<?php

namespace Tests\Feature\Remitos;

use App\Models\Sale;
use App\Models\StockMovement;

/**
 * Remitos y entregas (a3a) - una venta "por remitos" es un pedido: no descuenta stock al venderse.
 *
 * Cubre CA1: `POST api/sale` con `uses_delivery_notes` = 1 deja la venta marcada, con
 * `discount_stock` en 0, sin ningun movimiento de stock y con la deuda del pedido completo en la
 * cuenta corriente del cliente (la deuda nace con la venta, como hoy).
 *
 * IMPORTANTE (PHP 7.4): el codigo tiene que correr en PHP 7.4 (ver RESTRICCIONES.md de la mision).
 */
class Venta_por_remitos_no_descuenta_stock_Test extends RemitosTestCase
{
    /**
     * CA1: venta de A 12, B 10 y C 4 por remitos. Stock 50/30/20 sin cambios, cero movimientos con el
     * `sale_id` y saldo del cliente +3.400.
     *
     * @group remitos
     * @test
     */
    public function test_la_venta_por_remitos_no_mueve_stock_y_genera_la_deuda()
    {
        $e = $this->escenario_remitos();

        $this->assertEquals(0.0, $this->saldo_del_cliente($e['cliente']), 'Precondicion: el cliente arranca sin deuda.');

        $venta = $this->venta_por_remitos([
            [$e['a'], 12, 100],
            [$e['b'], 10, 200],
            [$e['c'], 4, 50],
        ], $e['cliente']);

        $guardada = Sale::find($venta->id);

        $this->assertNotNull($guardada->uses_delivery_notes, 'La venta tiene que guardar la marca uses_delivery_notes.');
        $this->assertEquals(1, (int) $guardada->uses_delivery_notes, 'La venta queda marcada como entrega por remitos.');

        $this->assertNotNull($guardada->discount_stock, 'discount_stock no puede quedar en null.');
        $this->assertEquals(0, (int) $guardada->discount_stock, 'Una venta por remitos nace con discount_stock en 0.');

        $this->assertEquals(50.0, $this->stock_en_deposito($e['a'], $e['d1']->id), 'Stock de A sin cambios.');
        $this->assertEquals(30.0, $this->stock_en_deposito($e['b'], $e['d1']->id), 'Stock de B sin cambios.');
        $this->assertEquals(20.0, $this->stock_en_deposito($e['c'], $e['d1']->id), 'Stock de C sin cambios.');

        $this->assertEquals(0, StockMovement::where('sale_id', $venta->id)->count(), 'La venta por remitos no genera movimientos de stock.');

        $this->assertEquals(3400.0, $this->saldo_del_cliente($e['cliente']), 'La deuda del pedido completo nace con la venta.');
    }
}
