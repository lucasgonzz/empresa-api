<?php

namespace Tests\Feature\AvisoPrecioCompras;

use App\Models\Article;
use App\Models\ArticleDiscount;
use App\Models\ArticleSurchage;
use App\Models\CurrentAcount;
use App\Models\ProviderOrder;
use App\Models\ProviderOrderDiscount;
use App\Models\ProviderOrderExtraCost;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Aviso de precio en compras - decision por renglon "Actualizar costo" (al guardar la compra).
 *
 * Cubre CA9 (un renglon excluido no toca el articulo, aunque la compra actualice precios) y CA10 (la
 * decision persiste al re-guardar la compra).
 *
 * Metodo de CA9: la misma compra se arma DOS veces con articulos gemelos, una con la marca en el
 * azucar (A) y otra sin ninguna marca (B, el control). Lo que no tiene que cambiar (stock, cuenta
 * corriente, total, la harina) se compara contra B; lo que tiene que quedar intacto (el azucar) se
 * compara contra su propio estado de antes.
 *
 * 🔴 Rojo esperado ANTES de construir: la columna `article_provider_order.update_cost_explicit` no
 * existe y el costo del azucar se actualiza igual.
 *
 * Sintaxis: PHP 7.4 estricto (nada de PHP 8).
 */
class Actualizar_costo_por_renglon_Test extends AvisoPrecioComprasTestCase
{
    /**
     * Arma la compra del PLAN: azucar (1.350 -> 1.500) y harina (1.000 -> 1.100), 10 unidades de cada
     * una, "actualizar precios" prendido, descuento de la compra del 10 % y flete de 1.000.
     *
     * @param string $sufijo  Distingue los articulos de la compra A y de la B.
     * @param bool $con_marca  true = el azucar lleva `update_cost = 0` explicito.
     * @return array  claves: compra_id, azucar, harina, antes (estado del azucar antes de comprar).
     */
    protected function armar_compra($sufijo, $con_marca)
    {
        $azucar = $this->crear_articulo('Azucar renglon ' . $sufijo, 1350);
        $harina = $this->crear_articulo('Harina renglon ' . $sufijo, 1000);

        $antes = Article::find($azucar->id)->toArray();

        $marca = $con_marca ? ['update_cost' => 0, 'update_cost_explicit' => 1] : [];

        $items = function () use ($azucar, $harina, $marca) {
            return [
                $this->item($azucar->name, 1500, 10, array_merge(['update_provider' => 0], $marca)),
                $this->item($harina->name, 1100, 10, ['update_provider' => 0]),
            ];
        };

        $compra_id = $this->comprar($items());

        /* Descuento de la compra y flete: se cargan y se reconfirma, como en 4_Costos_Extra_Test. */
        ProviderOrderDiscount::create([
            'user_id'           => $this->owner->id,
            'description'       => 'Descuento de la compra',
            'percentage'        => 10,
            'provider_order_id' => $compra_id,
        ]);

        ProviderOrderExtraCost::create([
            'provider_order_id' => $compra_id,
            'description'       => 'Flete',
            'value'             => 1000,
            'tipo'              => ProviderOrderExtraCost::TIPO_TRANSPORTE,
            'facturado'         => false,
            'en_factura_compra' => true,
        ]);

        $this->putJson('api/provider-order/' . $compra_id, $this->payload_compra([
            'provider_id'    => $this->proveedor_p->id,
            'moneda_id'      => 1,
            'update_prices'  => 1,
            'total_with_iva' => 0,
            'articles'       => $items(),
        ]))->assertStatus(200);

        return [
            'compra_id' => $compra_id,
            'azucar'    => Article::find($azucar->id),
            'harina'    => Article::find($harina->id),
            'antes'     => $antes,
        ];
    }

    /**
     * Descuentos de proveedor materializados en un articulo por compras a P.
     *
     * @param int $article_id
     * @return int
     */
    protected function descuentos_de_proveedor($article_id)
    {
        return ArticleDiscount::where('article_id', $article_id)
            ->where('provider_id', $this->proveedor_p->id)
            ->count();
    }

    /**
     * Recargos de transporte materializados en un articulo (monto unitario del primero, o null).
     *
     * @param int $article_id
     * @return float|null
     */
    protected function recargo_de_transporte($article_id)
    {
        $recargo = ArticleSurchage::where('article_id', $article_id)
            ->where('tipo', ProviderOrderExtraCost::TIPO_TRANSPORTE)
            ->first();

        return is_null($recargo) ? null : (float) $recargo->amount;
    }

    /**
     * CA9: el renglon excluido no cambia ni el costo ni nada que forme su precio; el otro renglon, el
     * stock y la cuenta corriente se comportan exactamente como en la misma compra sin la marca.
     *
     * @group aviso-precio-compras
     * @test
     */
    public function test_renglon_excluido_no_toca_el_articulo()
    {
        $this->assertTrue(
            Schema::hasColumn('article_provider_order', 'update_cost_explicit'),
            'Falta la columna article_provider_order.update_cost_explicit (la migracion de la mision no existe todavia).'
        );

        $a = $this->armar_compra('A', true);
        $b = $this->armar_compra('B', false);

        $azucar_a = $a['azucar'];
        $harina_a = $a['harina'];
        $azucar_b = $b['azucar'];
        $harina_b = $b['harina'];

        /* Premisa del control: sin la marca, la misma compra SI actualiza el azucar y le materializa todo. */
        $this->assertEqualsWithDelta(1500, (float) $azucar_b->cost, 0.01, 'Control: sin marca el azucar B pasa a 1.500.');
        $this->assertSame(1, $this->descuentos_de_proveedor($azucar_b->id), 'Control: el azucar B recibe el descuento de la compra.');
        $this->assertNotNull($this->recargo_de_transporte($azucar_b->id), 'Control: el azucar B recibe el flete.');

        /* El azucar marcado queda como estaba en todo lo que forma su precio. */
        $this->assertEqualsWithDelta(1350, (float) $azucar_a->cost, 0.01, 'El costo del azucar no se toca.');
        $this->assertEqualsWithDelta((float) $a['antes']['price'], (float) $azucar_a->price, 0.001, 'No cambia `price`.');
        $this->assertEqualsWithDelta((float) $a['antes']['final_price'], (float) $azucar_a->final_price, 0.001, 'No cambia `final_price`.');
        $this->assertSame((int) $a['antes']['cost_in_dollars'], (int) $azucar_a->cost_in_dollars, 'No cambia `cost_in_dollars`.');
        $this->assertSame(0, $this->descuentos_de_proveedor($azucar_a->id), 'No se le materializa el descuento de la compra.');
        $this->assertNull($this->recargo_de_transporte($azucar_a->id), 'No se le materializa el flete.');

        /* La oferta del proveedor se registra igual, pero sin haber actualizado el articulo. */
        $oferta_azucar = DB::table('provider_price_offers')
            ->where('article_id', $azucar_a->id)->where('provider_id', $this->proveedor_p->id)->where('origen', 'compra')->first();

        $this->assertNotNull($oferta_azucar, 'La oferta del proveedor se registra aunque el renglon no actualice el costo.');
        $this->assertEqualsWithDelta(1500, (float) $oferta_azucar->cost, 0.01);
        $this->assertSame(0, (int) $oferta_azucar->updated_article_cost, 'La oferta queda con updated_article_cost = 0.');

        /* La decision queda en el pivot. */
        $pivot_azucar = $this->pivot($a['compra_id'], $azucar_a->id);

        $this->assertSame(0, (int) $pivot_azucar->update_cost);
        $this->assertSame(1, (int) $pivot_azucar->update_cost_explicit);

        /* La harina (sin marca) se comporta como siempre. */
        $this->assertEqualsWithDelta(1100, (float) $harina_a->cost, 0.01, 'La harina sin marca actualiza su costo.');
        $this->assertSame(1, $this->descuentos_de_proveedor($harina_a->id), 'La harina recibe el descuento de la compra.');
        $this->assertNotNull($this->recargo_de_transporte($harina_a->id), 'La harina recibe su parte del flete.');
        $this->assertEqualsWithDelta(
            $this->recargo_de_transporte($harina_b->id),
            $this->recargo_de_transporte($harina_a->id),
            0.01,
            'El prorrateo sigue siendo sobre el subtotal completo: la harina recibe lo mismo que en la compra sin marca.'
        );
        $this->assertEqualsWithDelta((float) $harina_b->costo_real, (float) $harina_a->costo_real, 0.01, 'Mismo costo real de la harina.');
        $this->assertEqualsWithDelta((float) $harina_b->final_price, (float) $harina_a->final_price, 0.01, 'La harina recalcula su precio igual que en la compra sin marca.');

        $oferta_harina = DB::table('provider_price_offers')
            ->where('article_id', $harina_a->id)->where('provider_id', $this->proveedor_p->id)->where('origen', 'compra')->first();

        $this->assertSame(1, (int) $oferta_harina->updated_article_cost, 'La oferta de la harina si se uso para actualizar el costo.');

        $this->assertSame(0, (int) $this->pivot($a['compra_id'], $harina_a->id)->update_cost_explicit, 'La harina no lleva decision explicita.');

        /* Stock, total y cuenta corriente: los de la misma compra sin la marca. */
        $this->assertEquals((float) $azucar_b->stock, (float) $azucar_a->stock, 'El stock del azucar entra igual.');
        $this->assertEquals((float) $harina_b->stock, (float) $harina_a->stock, 'El stock de la harina entra igual.');

        $compra_a = ProviderOrder::find($a['compra_id']);
        $compra_b = ProviderOrder::find($b['compra_id']);

        $this->assertEqualsWithDelta((float) $compra_b->total, (float) $compra_a->total, 0.01, 'El total de la compra no cambia.');
        $this->assertGreaterThan(0, (float) $compra_a->total, 'Premisa: la compra tiene total.');

        $cuenta_a = CurrentAcount::where('provider_order_id', $a['compra_id'])->first();
        $cuenta_b = CurrentAcount::where('provider_order_id', $b['compra_id'])->first();

        $this->assertNotNull($cuenta_a, 'La compra genera su movimiento de cuenta corriente.');
        $this->assertEqualsWithDelta((float) $cuenta_b->debe, (float) $cuenta_a->debe, 0.01, 'La cuenta corriente es la de la misma compra sin la marca.');
    }

    /**
     * CA9 (contrato con la SPA): la marca vuelve en el pivot de los renglones al abrir la compra.
     *
     * @group aviso-precio-compras
     * @test
     */
    public function test_la_marca_vuelve_en_el_pivot_de_la_compra()
    {
        $azucar = $this->crear_articulo('Azucar pivot aviso', 1350);

        $compra_id = $this->comprar([
            $this->item($azucar->name, 1500, 2, ['update_provider' => 0, 'update_cost' => 0, 'update_cost_explicit' => 1]),
        ]);

        $respuesta = $this->getJson('api/provider-order/' . $compra_id);

        $respuesta->assertStatus(200);

        $renglon = null;

        foreach ($respuesta->json('model.articles') as $articulo) {

            if ((int) $articulo['id'] === (int) $azucar->id) {
                $renglon = $articulo;
            }
        }

        $this->assertNotNull($renglon, 'La compra trae sus articulos.');
        $this->assertArrayHasKey('update_cost_explicit', $renglon['pivot'], 'El pivot expone update_cost_explicit (withPivot).');
        $this->assertSame(1, (int) $renglon['pivot']['update_cost_explicit']);
        $this->assertSame(0, (int) $renglon['pivot']['update_cost']);
    }

    /**
     * CA10: re-guardar la compra mandando el pivot SIN `update_cost_explicit` mantiene la decision; mandarlo
     * con `update_cost = 1` y `explicit = 1` lo actualiza.
     *
     * @group aviso-precio-compras
     * @test
     */
    public function test_decision_persiste_al_reguardar()
    {
        $this->assertTrue(
            Schema::hasColumn('article_provider_order', 'update_cost_explicit'),
            'Falta la columna article_provider_order.update_cost_explicit (la migracion de la mision no existe todavia).'
        );

        $azucar = $this->crear_articulo('Azucar persiste aviso', 1350);

        $compra_id = $this->comprar([
            $this->item($azucar->name, 1500, 10, ['update_provider' => 0, 'update_cost' => 0, 'update_cost_explicit' => 1]),
        ]);

        $this->assertEqualsWithDelta(1350, (float) $azucar->fresh()->cost, 0.01, 'Premisa: la primera vez no se actualizo.');

        /* Re-guardado: el cliente viejo (o el que no toco el renglon) manda el pivot sin la decision. */
        $this->putJson('api/provider-order/' . $compra_id, $this->payload_compra([
            'provider_id'    => $this->proveedor_p->id,
            'moneda_id'      => 1,
            'update_prices'  => 1,
            'total_with_iva' => 0,
            'articles'       => [$this->item($azucar->name, 1500, 10, ['update_provider' => 0])],
        ]))->assertStatus(200);

        $this->assertEqualsWithDelta(1350, (float) $azucar->fresh()->cost, 0.01, 'La decision grabada se conserva al re-guardar sin la marca.');

        $pivot = $this->pivot($compra_id, $azucar->id);

        $this->assertSame(0, (int) $pivot->update_cost);
        $this->assertSame(1, (int) $pivot->update_cost_explicit);

        /* Ahora el usuario tilda "Actualizar costo". */
        $this->putJson('api/provider-order/' . $compra_id, $this->payload_compra([
            'provider_id'    => $this->proveedor_p->id,
            'moneda_id'      => 1,
            'update_prices'  => 1,
            'total_with_iva' => 0,
            'articles'       => [$this->item($azucar->name, 1500, 10, [
                'update_provider'      => 0,
                'update_cost'          => 1,
                'update_cost_explicit' => 1,
            ])],
        ]))->assertStatus(200);

        $this->assertEqualsWithDelta(1500, (float) $azucar->fresh()->cost, 0.01, 'Con update_cost = 1 explicito el costo se actualiza.');

        $pivot = $this->pivot($compra_id, $azucar->id);

        $this->assertSame(1, (int) $pivot->update_cost);
        $this->assertSame(1, (int) $pivot->update_cost_explicit);
    }
}
