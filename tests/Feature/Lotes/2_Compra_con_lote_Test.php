<?php

namespace Tests\Feature\Lotes;

use App\Models\ProviderOrder;
use Illuminate\Support\Facades\DB;

/**
 * Lotes y vencimientos (a1) - compras con lote.
 *
 * Cubre CA3 (la compra con `lot_code` crea el lote con su saldo, costo y proveedor, y el renglon
 * devuelve lote y vencimiento) y CA4 (editar el recibido a menos y borrar la compra salen del lote
 * de ESA compra).
 *
 * IMPORTANTE (PHP 7.4): sin match, str_contains, nullsafe (?->), argumentos nombrados, union
 * types, promocion de constructor, readonly, enum ni #[...].
 */
class Compra_con_lote_Test extends LotesTestCase
{
    /**
     * CA3: Azucar con lotes activos y stock 0 en A. Compra de 100 con lote 'L-AZ-01' que vence el
     * 2027-03-31, costo 1350.
     *
     * @group lotes
     * @test
     */
    public function test_compra_crea_lote_con_saldo_y_pivot()
    {
        $a = $this->sucursal();

        $azucar = $this->crear_articulo('zz Azucar lotes compra', ['stock' => 0]);

        $this->activar_lotes($azucar, 1)->assertStatus(200);

        $compra = $this->crear_compra_con($this->payload_compra_de($azucar, $a, 100, 1350, [
            'lot_code'            => 'L-AZ-01',
            'lot_expiration_date' => '2027-03-31',
        ]));

        $lote_id = $this->lote_id($azucar, 'L-AZ-01');

        $this->assertNotNull($lote_id, 'La compra tenia que crear el lote L-AZ-01.');

        $lote = $this->lote($lote_id);

        $this->assertEquals('2027-03-31', substr((string) $lote->expiration_date, 0, 10), 'Vencimiento del lote.');
        $this->assertEquals($compra->id, (int) $lote->provider_order_id, 'El lote guarda la compra que lo creo.');
        $this->assertEquals($compra->provider_id, (int) $lote->provider_id, 'El lote guarda el proveedor.');
        $this->assertEquals(1350.0, (float) $lote->cost, 'El lote guarda el costo neto del renglon.');

        $this->assertEquals(100.0, $this->saldo($lote_id, $a->id), 'Saldo del lote en A.');
        $this->assertEquals(100.0, $this->stock_en_deposito($azucar, $a->id), 'address_article de A.');

        $firma = DB::table('stock_movement_lots')->where('article_lot_id', $lote_id)->get();

        $this->assertCount(1, $firma, 'Una fila de firma del movimiento de compra.');
        $this->assertEquals(100.0, (float) $firma[0]->amount);

        /* El renglon de la compra devuelve lote y vencimiento. */
        $renglon = ProviderOrder::find($compra->id)->articles()->where('articles.id', $azucar->id)->first();

        $this->assertNotNull($renglon, 'La compra tiene que tener el renglon del articulo.');
        $this->assertEquals('L-AZ-01', $renglon->pivot->lot_code);
        $this->assertEquals('2027-03-31', substr((string) $renglon->pivot->lot_expiration_date, 0, 10));
    }

    /**
     * CA4: sobre CA3, editar el recibido a 80 deja el lote en 80 (y el stock de A en 80); borrar
     * la compra lo deja en 0 (y el stock de A en 0).
     *
     * @group lotes
     * @test
     */
    public function test_editar_y_borrar_compra_ajustan_su_lote()
    {
        $a = $this->sucursal();

        $azucar = $this->crear_articulo('zz Azucar lotes compra editar', ['stock' => 0]);

        $this->activar_lotes($azucar, 1)->assertStatus(200);

        $pivot = ['lot_code' => 'L-AZ-01', 'lot_expiration_date' => '2027-03-31'];

        $compra = $this->crear_compra_con($this->payload_compra_de($azucar, $a, 100, 1350, $pivot));

        $lote_id = $this->lote_id($azucar, 'L-AZ-01');

        $this->assertNotNull($lote_id, 'La compra tenia que crear el lote L-AZ-01.');
        $this->assertEquals(100.0, $this->saldo($lote_id, $a->id));

        /* Edicion: el recibido baja a 80. */
        $this->putJson('api/provider-order/'.$compra->id, $this->payload_compra_de($azucar, $a, 80, 1350, $pivot))
            ->assertStatus(200);

        $this->assertEquals(80.0, $this->saldo($lote_id, $a->id), 'Editar a 80 deja el lote en 80.');
        $this->assertEquals(80.0, $this->stock_en_deposito($azucar, $a->id), 'Y el stock de A en 80.');

        /* Borrado de la compra. */
        $this->deleteJson('api/provider-order/'.$compra->id)->assertStatus(200);

        $this->assertEquals(0.0, $this->saldo($lote_id, $a->id), 'Borrar la compra deja el lote en 0.');
        $this->assertEquals(0.0, $this->stock_en_deposito($azucar, $a->id), 'Y el stock de A en 0.');
    }
}
