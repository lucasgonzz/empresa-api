<?php

namespace Tests\Feature\Importaciones;

use App\Models\ProviderDiscount;
use Illuminate\Support\Facades\DB;

/**
 * Importaciones (d3), CA1 - el alta del despacho genera la compra al proveedor del exterior en dolares, con su deuda
 * en la cuenta corriente en dolares, SIN mover stock ni costo (el stock entra recien al liquidar).
 *
 * Rojo esperado ANTES de construir: la ruta `POST api/import-dispatches` no existe (404 en vez de 201).
 *
 * IMPORTANTE (PHP 7.4): el codigo tiene que correr en PHP 7.4 (ver RESTRICCIONES.md de la mision).
 */
class Alta_genera_compra_en_dolares_Test extends ImportacionesTestCase
{
    /**
     * CA1: POST -> 201 `in_transit`; existe la compra marcada con `import_dispatch_id`, en dolares (`moneda_id 2`), de
     * 10.000, sin stock ni precios, con `numero_comprobante` "Despacho <numero>"; la cuenta corriente en dolares del
     * proveedor tiene un debe de 10.000; el stock y el costo de A y B no cambian. El proveedor tiene una bonificacion
     * configurada (la compra generada no la aplica: el total sigue siendo 10.000).
     *
     * @group importaciones
     * @test
     */
    public function test_alta_crea_compra_en_dolares_sin_stock_ni_costo()
    {
        $this->assert_esquema();
        $this->escenario_importacion();

        ProviderDiscount::create(['percentage' => 10, 'provider_id' => $this->proveedor_exterior->id]);

        $stock_a = $this->stock($this->articulo_a);
        $stock_b = $this->stock($this->articulo_b);

        $respuesta = $this->postJson('api/import-dispatches', $this->cuerpo_de_despacho());

        $respuesta->assertStatus(201);

        $modelo = $respuesta->json('model');

        $this->assertSame('in_transit', $modelo['status'], 'El despacho nace en transito.');

        $despacho = $this->despacho($modelo['id']);

        $this->assertNotNull($despacho, 'El alta deja la fila del despacho.');
        $this->assertSame($this->usuario()->id, (int) $despacho->user_id);
        $this->assertSame(self::NUMERO, $despacho->number);
        $this->assertSame(self::FECHA_DESPACHO, $this->dia($despacho->dispatch_date));
        $this->assertSame(2, (int) $despacho->moneda_id);
        $this->assertEqualsWithDelta(1000, (float) $despacho->exchange_rate, 0.0001);
        $this->assertSame('value', $despacho->allocation_method);
        $this->assertSame('in_transit', $despacho->status);

        /* La compra generada. */
        $compra = $this->compra_del_despacho($modelo['id']);

        $this->assertNotNull($compra, 'Existe una compra marcada con el id del despacho.');
        $this->assertSame((int) $compra->id, (int) $despacho->provider_order_id, 'El despacho recuerda su compra.');
        $this->assertSame((int) $compra->id, (int) $modelo['provider_order_id'], 'La respuesta trae el id de la compra.');
        $this->assertSame($this->usuario()->id, (int) $compra->user_id);
        $this->assertSame((int) $this->proveedor_exterior->id, (int) $compra->provider_id);
        $this->assertSame(2, (int) $compra->moneda_id, 'La compra es en dolares.');
        $this->assertEqualsWithDelta(10000, (float) $compra->total, self::DELTA, 'FOB 8.000 + 2.000 u$s, sin bonificaciones.');
        $this->assertSame(0, (int) $compra->update_stock, 'El stock no entra al registrar el despacho.');
        $this->assertSame(0, (int) $compra->update_prices, 'Los precios no se tocan al registrar el despacho.');
        $this->assertSame(1, (int) $compra->generate_current_acount, 'La deuda con el proveedor queda en su cuenta corriente.');
        $this->assertSame('Despacho '.self::NUMERO, $compra->numero_comprobante);
        $this->assertSame((int) $this->sucursal()->id, (int) $compra->address_id);
        $this->assertSame(self::FECHA_DESPACHO, $this->dia($compra->created_at), 'La compra lleva la fecha del despacho.');

        /* Los renglones de la compra: FOB en dolares. */
        $renglones = DB::table('article_provider_order')->where('provider_order_id', $compra->id)->orderBy('article_id')->get();

        $this->assertCount(2, $renglones, 'La compra tiene los dos renglones.');

        $por_articulo = [];

        foreach ($renglones as $renglon) {
            $por_articulo[(int) $renglon->article_id] = $renglon;
        }

        $this->assertEqualsWithDelta(100, (float) $por_articulo[$this->articulo_a->id]->amount, self::DELTA);
        $this->assertEqualsWithDelta(80, (float) $por_articulo[$this->articulo_a->id]->cost, self::DELTA);
        $this->assertEqualsWithDelta(50, (float) $por_articulo[$this->articulo_b->id]->amount, self::DELTA);
        $this->assertEqualsWithDelta(40, (float) $por_articulo[$this->articulo_b->id]->cost, self::DELTA);

        /* Los renglones y gastos del despacho. */
        $this->assertSame(2, DB::table('import_dispatch_items')->where('import_dispatch_id', $modelo['id'])->count());
        $this->assertSame(
            0,
            DB::table('import_dispatch_items')->where('import_dispatch_id', $modelo['id'])->whereNotNull('unit_cost')->count(),
            'El costo puesto se graba recien al liquidar.'
        );

        /* Cuenta corriente en dolares: un debe de 10.000. */
        $cuenta = $this->cuenta_en_dolares_del_exterior();

        $debe = (float) DB::table('current_acounts')->where('provider_order_id', $compra->id)->where('credit_account_id', $cuenta->id)->sum('debe');

        $this->assertEqualsWithDelta(10000, $debe, self::DELTA, 'La deuda en dolares es de 10.000 u$s.');
        $this->assertEqualsWithDelta(10000, $this->saldo_en_dolares_del_exterior(), self::DELTA, 'El saldo en dolares es 10.000 u$s.');

        $en_pesos = DB::table('credit_accounts')->where('model_name', 'provider')->where('model_id', $this->proveedor_exterior->id)->where('moneda_id', 1)->value('saldo');

        $this->assertEqualsWithDelta(0, (float) $en_pesos, self::DELTA, 'La cuenta en pesos no se toca.');

        /* Stock y costo sin cambios. */
        $this->assertEqualsWithDelta($stock_a, $this->stock($this->articulo_a), self::DELTA, 'El stock de A no cambia.');
        $this->assertEqualsWithDelta($stock_b, $this->stock($this->articulo_b), self::DELTA, 'El stock de B no cambia.');
        $this->assertSame(0, $this->cantidad_de_movimientos_a_y_b(), 'No hay movimientos de stock.');
        $this->assertEqualsWithDelta(70000, $this->costo_de($this->articulo_a), self::DELTA, 'El costo de A no cambia.');
        $this->assertEqualsWithDelta(39000, $this->costo_de($this->articulo_b), self::DELTA, 'El costo de B no cambia.');
    }
}
