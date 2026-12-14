<?php

namespace Tests\Feature\Devoluciones;

use App\Http\Controllers\Helpers\CreditAccountHelper;
use App\Http\Controllers\Helpers\sale\DeleteSaleHelper;
use App\Http\Controllers\SaleController;
use App\Models\Client;
use App\Models\CreditAccount;
use App\Models\CurrentAcount;
use App\Models\Sale;
use Tests\Feature\Stock\AuditoriaStockTestCase;

/**
 * La nota de crédito de una venta YA ELIMINADA (dato viejo de producción) no se borra suelta
 * (misión venta-eliminada-con-devolucion, CA8): borrarla haría un reverso de stock sobre unidades
 * que el borrado de la venta ya había neteado, dejando el stock una unidad abajo. El camino de
 * arreglo es restaurar la venta, borrar la nota y volver a borrar la venta.
 *
 * El dato viejo se fabrica con `DeleteSaleHelper::ejecutar_baja()`, que es el cuerpo de la baja sin
 * la guarda nueva, como corre en producción.
 *
 * IMPORTANTE (PHP 7.4): sin match, str_contains, nullsafe, argumentos nombrados ni union types.
 *
 * @group devoluciones
 */
class Nota_de_credito_de_venta_eliminada_Test extends AuditoriaStockTestCase
{
    /** Precio y total de la venta. */
    const PRECIO = 850;

    /** @var \App\Models\Client|null Cliente propio del test. */
    protected $cliente_propio = null;

    /**
     * Cliente PROPIO con su cuenta corriente (saldo absoluto desde cero).
     *
     * @return \App\Models\Client
     */
    protected function cliente_cc()
    {
        if (is_null($this->cliente_propio)) {

            $this->cliente_propio = Client::create([
                'name'    => 'zz Cliente nc de venta eliminada '.uniqid(),
                'user_id' => $this->usuario()->id,
            ]);

            CreditAccountHelper::crear_credit_accounts('client', $this->cliente_propio->id);
        }

        return $this->cliente_propio;
    }

    /**
     * Saldo de la cuenta en pesos del cliente propio, leído de la base.
     *
     * @return float
     */
    protected function saldo()
    {
        return (float) CreditAccount::where('model_name', 'client')
                                    ->where('model_id', $this->cliente_cc()->id)
                                    ->where('moneda_id', 1)
                                    ->value('saldo');
    }

    /**
     * Fabrica el dato viejo: venta a cuenta corriente, devolución a la cuenta y baja de la venta sin
     * la guarda nueva. Deja stock 10 y saldo -850 (el saldo a favor fantasma).
     *
     * @param string $nombre_articulo
     * @return array{0: \App\Models\Sale, 1: \App\Models\Article, 2: \App\Models\CurrentAcount}
     */
    protected function dato_viejo($nombre_articulo)
    {
        $articulo = $this->crear_articulo($nombre_articulo, ['stock' => 10]);

        $venta = $this->crear_venta([['article' => $articulo, 'amount' => 1, 'price' => self::PRECIO]]);

        $this->postJson('api/devoluciones', [
            'sale_id'                   => $venta->id,
            'client_id'                 => $venta->client_id,
            'address_id'                => $venta->address_id,
            'total_devolucion'          => self::PRECIO,
            'observaciones'             => 'zz devolucion',
            'generar_current_acount'    => 1,
            'update_unidades_devueltas' => 1,
            'regresar_stock'            => 1,
            'facturar_nota_credito'     => null,
            'discounts'                 => [],
            'surchages'                 => [],
            'descriptions'              => [],
            'items'                     => [[
                'is_article'         => true,
                'id'                 => $articulo->id,
                'name'               => $articulo->name,
                'stock'              => $this->stock($articulo),
                'unidades_devueltas' => 1,
                'returned_amount'    => 1,
                'price_vender'       => self::PRECIO,
                'discount'           => null,
                'costo_real'         => $articulo->costo_real,
            ]],
        ])->assertStatus(201);

        $nota = CurrentAcount::where('sale_id', $venta->id)->where('status', 'nota_credito')->firstOrFail();

        DeleteSaleHelper::ejecutar_baja(Sale::find($venta->id), new SaleController(), false);

        $this->assertNull(Sale::find($venta->id), 'Precondición: la venta quedó eliminada.');
        $this->assertNotNull(CurrentAcount::find($nota->id), 'Precondición: la nota quedó viva.');
        $this->assertEquals(10.0, $this->stock($articulo), 'Precondición: stock 10.');
        $this->assertEquals(-850, $this->saldo(), 'Precondición: saldo a favor fantasma.');

        return [$venta, $articulo, $nota];
    }

    /**
     * CA8: la nota de una venta eliminada no se borra, y no se toca nada.
     *
     * @test
     */
    public function no_se_borra_la_nc_de_una_venta_eliminada()
    {
        list($venta, $articulo, $nota) = $this->dato_viejo('zz CA8 no se borra');

        $response = $this->deleteJson('api/current-acount/client/'.$nota->id);

        $response->assertStatus(422);
        $this->assertStringContainsString('restaurá la venta desde la papelera', (string) $response->json('message'));

        $this->assertNotNull(CurrentAcount::find($nota->id), 'La nota sigue.');
        $this->assertEquals(10.0, $this->stock($articulo));
        $this->assertEquals(-850, $this->saldo());
    }

    /**
     * CA8: el camino de arreglo de los datos viejos deja todo en cero.
     *
     * @test
     */
    public function restaurar_borrar_nc_y_borrar_venta_deja_todo_en_cero()
    {
        list($venta, $articulo, $nota) = $this->dato_viejo('zz CA8 arreglo');

        $this->putJson('api/papelera/restaurar/sale/'.$venta->id)->assertStatus(200);

        $this->assertEquals(0, $this->saldo());
        $this->assertEquals(10.0, $this->stock($articulo));

        $this->deleteJson('api/current-acount/client/'.$nota->id)->assertStatus(200);

        $this->assertEquals(9.0, $this->stock($articulo));
        $this->assertEquals(850, $this->saldo());

        $this->deleteJson('api/sale/'.$venta->id)->assertStatus(200);

        $this->assertEquals(10.0, $this->stock($articulo));
        $this->assertEquals(0, $this->saldo());
        $this->assertSame(0, CurrentAcount::where('sale_id', $venta->id)->count());
    }
}
