<?php

namespace Tests\Feature\Remitos;

use App\Models\Sale;
use Illuminate\Support\Facades\DB;

/**
 * Ronda 2 de la mision remitos-entregas (a3a): tres agujeros que marco la revision.
 *  1. Anular un remito despues de una nota de credito no puede devolver dos veces la mercaderia.
 *  2. Una venta por remitos borrada no se restaura desde la papelera (duplicaria el descuento).
 *  3. Un remito de muestra no puede mover stock de un articulo, variante o lote de otro comercio.
 *
 * IMPORTANTE (PHP 7.4): el codigo tiene que correr en PHP 7.4 (ver RESTRICCIONES.md de la mision).
 */
class Ronda_2_nc_papelera_y_articulos_ajenos_Test extends RemitosTestCase
{
    public function test_anular_despues_de_una_nc_total_no_repone_de_mas()
    {
        $d1 = $this->sucursal();
        $a = $this->remitos_articulo('zz Remito ronda2 NC total', 60, [$d1->id => 8]);
        $cliente = $this->remitos_cliente('Heladería Sur');

        $venta = $this->venta_por_remitos([[$a, 10, 100]], $cliente);
        $remito = $this->remito_ok($venta, [[$a, 10]]);

        $this->assertEquals(-2.0, $this->stock_en_deposito($a, $d1->id), 'Precondicion: el remito de 10 deja el stock en -2.');

        $this->devolver_de_venta($venta, $a, 10, 10, 100)->assertStatus(201);

        $this->assertEquals(8.0, $this->stock_en_deposito($a, $d1->id), 'Precondicion: la NC de 10 repone todo.');

        $this->anular_remito($remito['id'])->assertStatus(200);

        $this->assertEquals(8.0, $this->stock_en_deposito($a, $d1->id), 'Anular no puede reponer lo que la NC ya repuso.');
        $this->assertNotNull($this->remito_en_base($remito['id'])->annulled_at, 'El remito queda anulado.');
        $this->assertEquals(0.0, $this->pendiente_de($venta)[$a->id]['pending'], 'Lo acreditado por NC no se puede volver a remitir.');
    }

    public function test_anular_despues_de_una_nc_parcial_repone_solo_lo_que_falta()
    {
        $d1 = $this->sucursal();
        $a = $this->remitos_articulo('zz Remito ronda2 NC parcial', 60, [$d1->id => 50]);
        $cliente = $this->remitos_cliente('Heladería Sur');

        $venta = $this->venta_por_remitos([[$a, 12, 100]], $cliente);
        $remito = $this->remito_ok($venta, [[$a, 6]]);

        $this->devolver_de_venta($venta, $a, 12, 2, 100)->assertStatus(201);

        $this->assertEquals(46.0, $this->stock_en_deposito($a, $d1->id), 'Precondicion: 50 - 6 + 2.');

        $this->anular_remito($remito['id'])->assertStatus(200);

        $this->assertEquals(50.0, $this->stock_en_deposito($a, $d1->id), 'Anular repone 4 (6 remitidos menos 2 ya repuestos por la NC).');
        $this->assertEquals(10.0, $this->pendiente_de($venta)[$a->id]['pending'], 'Pendiente: 12 pedidos - 0 entregados - 2 acreditados.');
    }

    public function test_venta_por_remitos_borrada_no_se_restaura_de_la_papelera()
    {
        $e = $this->escenario_remitos();

        $venta = $this->venta_por_remitos([[$e['a'], 12, 100]], $e['cliente']);
        $this->remito_ok($venta, [[$e['a'], 6]]);

        $this->deleteJson('api/sale/'.$venta->id)->assertStatus(200);

        $this->assertEquals(50.0, $this->stock_en_deposito($e['a'], $e['d1']->id), 'Precondicion: el borrado devolvio el stock.');

        $respuesta = $this->putJson('api/papelera/restaurar/sale/'.$venta->id);

        $respuesta->assertStatus(422);

        $this->assertEquals(
            'Esta venta se entregaba por remitos: no se puede restaurar desde la papelera. Cargala de nuevo.',
            $respuesta->json('message')
        );

        $this->assertEquals(50.0, $this->stock_en_deposito($e['a'], $e['d1']->id), 'El rechazo no vuelve a descontar.');
        $this->assertNotNull(Sale::withTrashed()->find($venta->id)->deleted_at, 'La venta sigue en la papelera.');
    }

    public function test_muestra_con_articulo_de_otro_comercio_es_422()
    {
        $e = $this->escenario_remitos();

        $otro = $this->remitos_otro_duenio();

        $ajeno_id = DB::table('articles')->insertGetId([
            'name'       => 'zz Articulo ajeno remitos',
            'user_id'    => $otro,
            'cost'       => 10,
            'stock'      => 20,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $respuesta = $this->postJson('api/delivery-notes', [
            'type'         => 'sample',
            'client_id'    => $e['cliente']->id,
            'address_id'   => $e['d1']->id,
            'client_token' => 'zz-ajeno-'.uniqid(),
            'items'        => [['article_id' => $ajeno_id, 'amount' => 3]],
        ]);

        $respuesta->assertStatus(422);

        $this->assertEquals(20.0, (float) DB::table('articles')->where('id', $ajeno_id)->value('stock'), 'El stock del otro comercio no se toca.');
        $this->assertEquals(0, DB::table('stock_movements')->where('article_id', $ajeno_id)->count(), 'Ningun movimiento sobre el articulo ajeno.');
        $this->assertEquals(0, $this->cantidad_de_remitos(), 'No se creo ningun remito.');

        /* Un id que no existe da lo mismo. */
        $this->postJson('api/delivery-notes', [
            'type'         => 'sample',
            'client_id'    => $e['cliente']->id,
            'address_id'   => $e['d1']->id,
            'client_token' => 'zz-inexistente-'.uniqid(),
            'items'        => [['article_id' => DB::table('articles')->max('id') + 1000, 'amount' => 1]],
        ])->assertStatus(422);
    }

    public function test_muestra_con_lote_de_otro_comercio_es_422()
    {
        $d1 = $this->sucursal();

        list($ajeno, $lotes_ajenos) = $this->articulo_con_lotes('zz Remito lotes ajenos', [
            ['code' => 'X1', 'vence' => '2027-03-01', 'saldos' => [$d1->id => 10]],
        ]);

        list($propio, $lotes_propios) = $this->articulo_con_lotes('zz Remito lotes propios', [
            ['code' => 'P1', 'vence' => '2027-03-01', 'saldos' => [$d1->id => 10]],
        ]);

        /* El primer articulo pasa a ser de otro comercio (con su lote). */
        DB::table('articles')->where('id', $ajeno->id)->update(['user_id' => $this->remitos_otro_duenio()]);

        $cliente = $this->remitos_cliente('Heladería Sur');

        $this->emitir_muestra([[$propio, 2, [[$lotes_ajenos['X1'], 2]]]], ['client_id' => $cliente->id, 'address_id' => $d1->id])->assertStatus(422);

        $this->assertEquals(10.0, $this->saldo($lotes_ajenos['X1'], $d1->id), 'El lote ajeno no se toca.');
        $this->assertEquals(10.0, $this->saldo($lotes_propios['P1'], $d1->id), 'El lote propio tampoco.');
        $this->assertEquals(0, $this->cantidad_de_remitos(), 'No se creo ningun remito.');
    }

    public function test_muestra_con_variante_de_otro_articulo_es_422()
    {
        $e = $this->escenario_remitos();

        $variante_id = DB::table('article_variants')->insertGetId([
            'article_id' => $e['b']->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->postJson('api/delivery-notes', [
            'type'         => 'sample',
            'client_id'    => $e['cliente']->id,
            'address_id'   => $e['d1']->id,
            'client_token' => 'zz-variante-'.uniqid(),
            'items'        => [['article_id' => $e['a']->id, 'article_variant_id' => $variante_id, 'amount' => 1]],
        ])->assertStatus(422);

        $this->assertEquals(50.0, $this->stock_en_deposito($e['a'], $e['d1']->id), 'El stock no cambia.');
        $this->assertEquals(0, $this->cantidad_de_remitos(), 'No se creo ningun remito.');
    }
}
