<?php

namespace Tests\Feature\Remitos;

use Illuminate\Support\Facades\DB;

/**
 * Ronda 4 de la mision remitos-entregas (a3a): un articulo que no llevaba stock en el primer remito y
 * despues si. Los renglones de remito vigentes que no generaron movimiento (sin stock_movement_id) tienen
 * que seguir contando como "afuera": neto_afuera = -suma de movimientos de la venta + cantidades de los
 * renglones vigentes sin movimiento.
 *
 * IMPORTANTE (PHP 7.4): el codigo tiene que correr en PHP 7.4 (ver RESTRICCIONES.md de la mision).
 */
class Pendiente_caso_mixto_sin_stock_Test extends RemitosTestCase
{
    /**
     * Articulo propio que no lleva stock (stock null), sin depositos.
     *
     * @param string $nombre
     * @return \App\Models\Article
     */
    protected function articulo_sin_stock($nombre)
    {
        $articulo = $this->crear_articulo($nombre, ['cost' => 60, 'stock' => 0]);

        DB::table('articles')->where('id', $articulo->id)->update(['stock' => null]);

        return $articulo->fresh();
    }

    public function test_remito_sin_stock_y_despues_con_stock()
    {
        $d1 = $this->sucursal();
        $a = $this->articulo_sin_stock('zz Remito ronda4 mixto');
        $cliente = $this->remitos_cliente('Heladería Sur');

        $venta = $this->venta_por_remitos([[$a, 10, 100]], $cliente);

        $this->remito_ok($venta, [[$a, 6]]);

        $this->assertEquals(0, DB::table('stock_movements')->where('article_id', $a->id)->where('sale_id', $venta->id)->count(), 'Precondicion: sin stock no hay movimiento.');

        /* Ahora el articulo pasa a llevar stock. */
        DB::table('articles')->where('id', $a->id)->update(['stock' => 0]);

        $this->postJson('api/stock-movement', [
            'model_id'                     => $a->id,
            'amount'                       => 50,
            'to_address_id'                => $d1->id,
            'concepto_stock_movement_name' => 'Creacion de deposito',
        ])->assertStatus(201);

        $this->assertEquals(4.0, $this->pendiente_de($venta)[$a->id]['pending'], 'Precondicion: pedido 10 - 6 remitidos = 4.');

        $this->remito_ok($venta, [[$a, 2]]);

        $this->assertEquals(2.0, $this->pendiente_de($venta)[$a->id]['pending'], 'Los 6 sin movimiento siguen contando: 10 - 6 - 2 = 2.');

        $de_mas = $this->emitir_remito($venta, [[$a, 3]]);

        $de_mas->assertStatus(422);

        $this->assertEquals(48.0, $this->stock_en_deposito($a, $d1->id), 'El rechazo no mueve stock.');

        $this->remito_ok($venta, [[$a, 2]]);

        $this->assertEquals(0.0, $this->pendiente_de($venta)[$a->id]['pending'], 'Nada mas por remitir.');
        $this->assertEquals(46.0, $this->stock_en_deposito($a, $d1->id), 'Solo los remitos con stock descontaron: 50 - 2 - 2.');
    }

    public function test_articulo_sin_stock_remitido_en_partes_no_se_pasa_del_pedido()
    {
        $a = $this->articulo_sin_stock('zz Remito ronda4 S7');
        $cliente = $this->remitos_cliente('Heladería Sur');

        $venta = $this->venta_por_remitos([[$a, 10, 100]], $cliente);

        $this->remito_ok($venta, [[$a, 4]]);
        $this->remito_ok($venta, [[$a, 3]]);

        $this->assertEquals(3.0, $this->pendiente_de($venta)[$a->id]['pending'], 'Pedido 10 - 4 - 3 = 3.');

        $this->emitir_remito($venta, [[$a, 4]])->assertStatus(422);
    }
}
