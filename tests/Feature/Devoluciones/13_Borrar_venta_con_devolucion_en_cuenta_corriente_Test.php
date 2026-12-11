<?php

namespace Tests\Feature\Devoluciones;

use App\Http\Controllers\Helpers\CreditAccountHelper;
use App\Http\Controllers\Helpers\OrderProductionHelper;
use App\Http\Controllers\Helpers\contabilidad\ContabilidadRepository;
use App\Models\Budget;
use App\Models\BudgetStatus;
use App\Models\Client;
use App\Models\CreditAccount;
use App\Models\CurrentAcount;
use App\Models\CurrentAcountPaymentMethod;
use App\Models\MovimientoCaja;
use App\Models\OrderProduction;
use App\Models\OrderProductionStatus;
use App\Models\Sale;
use App\Models\SaleDeletionRecord;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\PedidosDePrueba;
use Tests\Feature\Stock\AuditoriaStockTestCase;

/**
 * Una venta con una devolución que movió la CUENTA CORRIENTE no se elimina hasta borrar esa
 * devolución (misión venta-eliminada-con-devolucion, CA1, CA2, CA3, CA6 y CA7).
 *
 * El defecto medido en producción: venta a cuenta corriente de $850, devolución con "regresar stock"
 * y "generar movimiento en la cuenta corriente", y al eliminar la venta desaparecía el débito pero
 * la nota de crédito quedaba viva: el cliente con un saldo a favor que nunca existió.
 *
 * Todo con artículos PROPIOS (prefijo "zz") y un cliente PROPIO por test, así los saldos son
 * absolutos. Todo por los endpoints reales.
 *
 * IMPORTANTE (PHP 7.4): sin match, str_contains, nullsafe, argumentos nombrados ni union types.
 *
 * @group devoluciones
 */
class Borrar_venta_con_devolucion_en_cuenta_corriente_Test extends AuditoriaStockTestCase
{
    use PedidosDePrueba;

    /** Precio y total del escenario base. */
    const PRECIO = 850;

    /** Ids de `budget_statuses` (tabla global). */
    const PRESUPUESTO_SIN_CONFIRMAR = 1;
    const PRESUPUESTO_CONFIRMADO = 2;

    /** @var \App\Models\Client|null Cliente propio del test. */
    protected $cliente_propio = null;

    /**
     * Devuelve el reloj a la normalidad (CA3 fecha la venta B en el pasado).
     *
     * @return void
     */
    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    /**
     * Cliente PROPIO con su cuenta corriente: reemplaza al del fixture (en las ventas, los pedidos y
     * los helpers heredados) para que su saldo arranque en cero y los números sean absolutos.
     *
     * @return \App\Models\Client
     */
    protected function cliente_cc()
    {
        if (is_null($this->cliente_propio)) {

            $this->cliente_propio = Client::create([
                'name'    => 'zz Cliente venta con devolucion '.uniqid(),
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
     * Débito de cuenta corriente de una venta (el movimiento sin `haber`).
     *
     * @param \App\Models\Sale $venta
     * @return \App\Models\CurrentAcount|null
     */
    protected function debito($venta)
    {
        return CurrentAcount::where('sale_id', $venta->id)->whereNull('haber')->first();
    }

    /**
     * La nota de crédito de una venta (la última).
     *
     * @param \App\Models\Sale $venta
     * @return \App\Models\CurrentAcount|null
     */
    protected function nota_credito($venta)
    {
        return CurrentAcount::where('sale_id', $venta->id)->where('status', 'nota_credito')->latest('id')->first();
    }

    /**
     * Devuelve una unidad (o las que se pidan) de un artículo por `POST api/devoluciones`, con la
     * forma que manda la pantalla de Devoluciones.
     *
     * @param \App\Models\Sale $venta
     * @param \App\Models\Article $articulo
     * @param float $precio  Precio unitario devuelto.
     * @param array $extra   Claves del payload a pisar.
     * @return void
     */
    protected function devolver($venta, $articulo, $precio = self::PRECIO, $extra = [])
    {
        $this->postJson('api/devoluciones', array_merge([
            'sale_id'                   => $venta->id,
            'client_id'                 => $venta->client_id,
            'address_id'                => $venta->address_id,
            'total_devolucion'          => $precio,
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
                'price_vender'       => $precio,
                'discount'           => null,
                'costo_real'         => $articulo->costo_real,
            ]],
        ], $extra))->assertStatus(201);
    }

    /**
     * Escenario base E: artículo con stock 10, venta a cuenta corriente de 1 u. a $850 y su
     * devolución con stock y cuenta corriente.
     *
     * @param string $nombre_articulo
     * @return array{0: \App\Models\Sale, 1: \App\Models\Article, 2: \App\Models\CurrentAcount}
     */
    protected function escenario_base($nombre_articulo)
    {
        $articulo = $this->crear_articulo($nombre_articulo, ['stock' => 10]);

        $venta = $this->crear_venta([['article' => $articulo, 'amount' => 1, 'price' => self::PRECIO]]);

        $this->assertEquals(9.0, $this->stock($articulo), 'Precondición: la venta descuenta 1.');
        $this->assertEquals(850, $this->saldo(), 'Precondición: el cliente debe la venta.');

        $this->devolver($venta, $articulo);

        $this->assertEquals(10.0, $this->stock($articulo), 'Precondición: la devolución repone 1.');
        $this->assertEquals(0, $this->saldo(), 'Precondición: la devolución salda la venta.');
        $this->assertSame('pagado', $this->debito($venta)->status, 'Precondición: el débito queda pagado.');

        $nota = $this->nota_credito($venta);

        $this->assertNotNull($nota, 'Precondición: la devolución creó la nota de crédito.');
        $this->assertNotNull($nota->credit_account_id, 'Precondición: la nota de crédito está en la cuenta corriente.');

        return [$venta, $articulo, $nota];
    }

    /**
     * El mensaje del 422 tiene que nombrar la nota de crédito y decir dónde se borra.
     *
     * @param \Illuminate\Testing\TestResponse $response
     * @param \App\Models\CurrentAcount $nota
     * @return void
     */
    protected function assert_mensaje_de_devolucion($response, $nota)
    {
        $mensaje = (string) $response->json('message');

        $this->assertStringContainsString('nota de crédito N° '.$nota->num_receipt, $mensaje);
        $this->assertStringContainsString('cuenta corriente del cliente', $mensaje);
    }

    /**
     * CA1: el caso de producción. La venta no se borra y no se toca nada.
     *
     * @test
     */
    public function una_venta_con_devolucion_en_cuenta_corriente_no_se_borra_y_no_toca_nada()
    {
        list($venta, $articulo, $nota) = $this->escenario_base('zz Devolucion CA1');

        $debito = $this->debito($venta);

        $response = $this->deleteJson('api/sale/'.$venta->id, [
            'exigir_motivo'        => 1,
            'deletion_reason_text' => 'Se cargó mal',
        ]);

        $response->assertStatus(422);
        $response->assertJson(['error_venta_con_devoluciones' => true]);
        $this->assertArrayNotHasKey('error_venta_facturada', (array) $response->json());
        $this->assert_mensaje_de_devolucion($response, $nota);

        $this->assertNotNull(Sale::find($venta->id), 'La venta sigue viva.');
        $this->assertEquals(10.0, $this->stock($articulo));
        $this->assertNotNull(CurrentAcount::find($nota->id), 'La nota de crédito sigue.');
        $this->assertNotNull(CurrentAcount::find($debito->id), 'El débito sigue.');
        $this->assertEquals(0, $this->saldo());
        $this->assertSame(0, SaleDeletionRecord::where('sale_id', $venta->id)->count(), 'Una baja rechazada no deja registro.');
        $this->assertSame(0, MovimientoCaja::where('sale_id', $venta->id)->count(), 'Una baja rechazada no mueve caja.');
    }

    /**
     * CA2: borrando primero la devolución, la venta se borra; y al restaurarla vuelve exactamente a
     * como estaba antes del borrado.
     *
     * @test
     */
    public function borrando_primero_la_devolucion_la_venta_se_borra_y_se_restaura_exacta()
    {
        $user_id = $this->usuario()->id;
        $hoy = Carbon::now()->toDateString();
        $devoluciones_antes = (float) ContabilidadRepository::devoluciones($user_id, $hoy, $hoy);

        list($venta, $articulo, $nota) = $this->escenario_base('zz Devolucion CA2');

        $this->deleteJson('api/sale/'.$venta->id)->assertStatus(422);

        // 1. Se borra la devolución desde la cuenta corriente.
        $this->deleteJson('api/current-acount/client/'.$nota->id)->assertStatus(200);

        $this->assertEquals(9.0, $this->stock($articulo));
        $this->assertSame('sin_pagar', $this->debito($venta)->status);
        $this->assertEquals(850, $this->saldo());
        $this->assertEquals(0, (float) DB::table('article_sale')->where('sale_id', $venta->id)->value('returned_amount'));

        // 2. Ahora la venta se borra.
        $this->deleteJson('api/sale/'.$venta->id)->assertStatus(200);

        $this->assertEquals(10.0, $this->stock($articulo));
        $this->assertSame(0, CurrentAcount::where('sale_id', $venta->id)->count());
        $this->assertEquals(0, $this->saldo());
        $this->assertEquals($devoluciones_antes, (float) ContabilidadRepository::devoluciones($user_id, $hoy, $hoy), 'No queda ninguna devolución de esta venta.');

        // 3. Restaurar devuelve el estado inmediatamente anterior al borrado.
        $this->putJson('api/papelera/restaurar/sale/'.$venta->id)->assertStatus(200);

        $this->assertNotNull(Sale::find($venta->id));
        $this->assertEquals(850, (float) $this->debito($venta)->debe);
        $this->assertEquals(850, $this->saldo());
        $this->assertEquals(9.0, $this->stock($articulo));
        $this->assertSame(0, CurrentAcount::where('sale_id', $venta->id)->where('status', 'nota_credito')->count());
    }

    /**
     * CA3: la nota de crédito pagó OTRA venta (la propia ya estaba cobrada). Igual frena; al
     * borrarla, la otra venta vuelve a deber.
     *
     * @test
     */
    public function la_devolucion_que_pago_otra_venta_tambien_frena_y_al_borrarla_la_otra_vuelve_a_deber()
    {
        $articulo_b = $this->crear_articulo('zz Devolucion CA3 B', ['stock' => 10]);
        $articulo_a = $this->crear_articulo('zz Devolucion CA3 A', ['stock' => 10]);

        // La venta B es anterior (un día): es la deuda más vieja.
        Carbon::setTestNow(Carbon::now()->subDay());
        $venta_b = $this->crear_venta([['article' => $articulo_b, 'amount' => 1, 'price' => 500]]);
        Carbon::setTestNow();

        $venta_a = $this->crear_venta([['article' => $articulo_a, 'amount' => 1, 'price' => self::PRECIO]]);

        $cuenta_id = $this->debito($venta_a)->credit_account_id;
        $metodo = CurrentAcountPaymentMethod::where('name', 'Efectivo')->firstOrFail();

        // Cobro de $850 dirigido a la venta A, antes de la devolución.
        $this->postJson('api/current-acount/pago', [
            'credit_account_id'              => $cuenta_id,
            'model_name'                     => 'client',
            'model_id'                       => $this->cliente_cc()->id,
            'haber'                          => self::PRECIO,
            'description'                    => 'zz cobro de la venta A',
            'is_provisorio'                  => 0,
            'current_date'                   => 1,
            'created_at'                     => null,
            'to_pay'                         => ['id' => $this->debito($venta_a)->id],
            'current_acount_payment_methods' => [
                ['current_acount_payment_method_id' => $metodo->id, 'amount' => self::PRECIO, 'caja_id' => null],
            ],
        ])->assertStatus(201);

        $this->assertSame('pagado', $this->debito($venta_a)->status, 'Número previo: A cobrada.');
        $this->assertSame('sin_pagar', $this->debito($venta_b)->status, 'Número previo: B sin pagar.');
        $this->assertEquals(500, $this->saldo(), 'Número previo: debe solo B.');

        $this->devolver($venta_a, $articulo_a);

        $this->assertSame('pagado', $this->debito($venta_b)->status, 'Número previo: la NC cae en B.');
        $this->assertEquals(-350, $this->saldo(), 'Número previo: sobran $350 a favor.');

        $nota = $this->nota_credito($venta_a);

        $response = $this->deleteJson('api/sale/'.$venta_a->id);

        $response->assertStatus(422);
        $response->assertJson(['error_venta_con_devoluciones' => true]);
        $this->assert_mensaje_de_devolucion($response, $nota);
        $this->assertEquals(-350, $this->saldo());

        $this->deleteJson('api/current-acount/client/'.$nota->id)->assertStatus(200);

        $this->assertSame('sin_pagar', $this->debito($venta_b)->status);
        $this->assertEquals(500, $this->saldo());
    }

    /**
     * CA6: cancelar un pedido de la tienda cuya venta tiene una devolución en cuenta corriente se
     * rechaza con el mismo texto, y no cambia nada.
     *
     * @test
     */
    public function cancelar_un_pedido_con_devolucion_en_cuenta_corriente_se_rechaza()
    {
        $this->sembrar_estados_de_pedido();

        $pedido = $this->crear_pedido($this->cliente_cc()->id);

        $this->putJson('api/order/'.$pedido->id, $this->payload_de_estado('Confirmado'))->assertStatus(200);

        $venta = Sale::where('order_id', $pedido->id)->first();

        $this->assertNotNull($venta, 'Precondición: confirmar crea la venta.');
        $this->assertNotNull($this->debito($venta), 'Precondición: la venta va a la cuenta corriente.');

        $renglon = $this->renglones()[0];

        $this->devolver($venta, $renglon['article']->fresh(), $renglon['price']);

        $nota = $this->nota_credito($venta);

        $this->assertNotNull($nota->credit_account_id, 'Precondición: la nota está en la cuenta corriente.');

        $stock_antes = $this->stock_actual();
        $saldo_antes = $this->saldo();
        $estado_antes = $pedido->fresh()->order_status_id;

        $response = $this->putJson('api/order/'.$pedido->id, $this->payload_de_estado('Cancelado'));

        $response->assertStatus(422);
        $this->assert_mensaje_de_devolucion($response, $nota);

        $this->assertEquals($estado_antes, $pedido->fresh()->order_status_id, 'El pedido no cambia de estado.');
        $this->assertNotNull(Sale::find($venta->id), 'La venta sigue viva.');
        $this->assertEquals($stock_antes, $this->stock_actual());
        $this->assertEquals($saldo_antes, $this->saldo());
    }

    /**
     * CA7: anular un presupuesto cuya venta tiene una devolución en cuenta corriente se rechaza.
     *
     * @test
     */
    public function anular_el_presupuesto_se_rechaza()
    {
        // `budget_statuses` es una tabla global que la base puede traer vacía.
        foreach ([self::PRESUPUESTO_SIN_CONFIRMAR => 'Sin confirmar', self::PRESUPUESTO_CONFIRMADO => 'Confirmado'] as $id => $name) {
            if (is_null(BudgetStatus::find($id))) {
                $estado = new BudgetStatus();
                $estado->id = $id;
                $estado->name = $name;
                $estado->save();
            }
        }

        $articulo = $this->crear_articulo('zz Devolucion CA7 presupuesto', ['stock' => 10]);

        $budget = Budget::create([
            'user_id'               => $this->usuario()->id,
            'client_id'             => $this->cliente_cc()->id,
            'budget_status_id'      => self::PRESUPUESTO_SIN_CONFIRMAR,
            'total'                 => self::PRECIO,
            'discount_stock'        => 1,
            'discounts_in_services' => 1,
            'surchages_in_services' => 1,
        ]);

        $budget->articles()->attach($articulo->id, ['amount' => 1, 'price' => self::PRECIO]);

        $this->postJson('api/budget/'.$budget->id.'/confirmar')->assertStatus(200);

        $venta = Sale::where('budget_id', $budget->id)->first();

        $this->assertNotNull($venta, 'Precondición: confirmar crea la venta.');
        $this->assertNotNull($this->debito($venta), 'Precondición: la venta va a la cuenta corriente.');

        $this->devolver($venta, $articulo);

        $nota = $this->nota_credito($venta);

        $this->assertNotNull($nota->credit_account_id, 'Precondición: la nota está en la cuenta corriente.');

        $stock_antes = $this->stock($articulo);
        $saldo_antes = $this->saldo();

        $response = $this->postJson('api/budget/'.$budget->id.'/anular');

        $response->assertStatus(422);
        $this->assert_mensaje_de_devolucion($response, $nota);

        $this->assertEquals(self::PRESUPUESTO_CONFIRMADO, (int) $budget->fresh()->budget_status_id);
        $this->assertNotNull(Sale::find($venta->id), 'La venta sigue viva.');
        $this->assertNotNull(CurrentAcount::find($nota->id));
        $this->assertEquals($stock_antes, $this->stock($articulo));
        $this->assertEquals($saldo_antes, $this->saldo());
    }

    /**
     * CA7: borrar una orden de producción cuya venta tiene una devolución en cuenta corriente se
     * rechaza hablando de la devolución, no de ARCA.
     *
     * @test
     */
    public function borrar_la_orden_de_produccion_se_rechaza_sin_hablar_de_arca()
    {
        $articulo = $this->crear_articulo('zz Devolucion CA7 orden', ['stock' => 20]);

        $estado = OrderProductionStatus::create([
            'name'     => 'zz-op Pendiente',
            'position' => 1,
            'user_id'  => $this->usuario()->id,
        ]);

        $response = $this->postJson('api/order-production', [
            'client_id'                  => $this->cliente_cc()->id,
            'observations'               => null,
            'start_at'                   => null,
            'finish_at'                  => null,
            'order_production_status_id' => $estado->id,
            'finished'                   => 0,
            'articles'                   => [[
                'id'     => $articulo->id,
                'status' => 'active',
                'pivot'  => ['amount' => 2, 'price' => 300, 'bonus' => null, 'location' => null],
            ]],
        ]);

        $response->assertStatus(201);

        $orden = OrderProduction::find($response->json('model.id'));

        // La venta de la orden, con el creador real.
        OrderProductionHelper::saveSale($orden);

        $venta = Sale::where('order_production_id', $orden->id)->first();

        $this->assertNotNull($venta, 'Precondición: saveSale() crea la venta de la orden.');

        // La venta de una orden no descontó stock: la devolución solo acredita en la cuenta.
        $this->devolver($venta, $articulo, 300, ['regresar_stock' => 0, 'update_unidades_devueltas' => 0]);

        $nota = $this->nota_credito($venta);

        $this->assertNotNull($nota->credit_account_id, 'Precondición: la nota está en la cuenta corriente.');

        $saldo_antes = $this->saldo();

        $response = $this->deleteJson('api/order-production/'.$orden->id);

        $response->assertStatus(422);
        $response->assertJson(['error_venta_facturada' => false]);

        $mensaje = (string) $response->json('message');

        $this->assertStringContainsString('tiene devoluciones en la cuenta corriente', $mensaje);
        $this->assertStringNotContainsString('comprobante de ARCA', $mensaje);

        $this->assertNotNull(OrderProduction::find($orden->id), 'La orden sigue viva.');
        $this->assertNotNull(Sale::find($venta->id), 'La venta sigue viva.');
        $this->assertNotNull(CurrentAcount::find($nota->id));
        $this->assertEquals($saldo_antes, $this->saldo());
    }
}
