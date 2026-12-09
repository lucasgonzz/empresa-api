<?php

namespace Tests\Feature\Facturacion;

use App\Console\Commands\SembrarDatosDePrueba;
use App\Http\Controllers\Helpers\ArticleHelper;
use App\Http\Controllers\Helpers\BudgetHelper;
use App\Http\Controllers\Helpers\DeleteModelsHelper;
use App\Http\Controllers\Helpers\sale\SaleCajaReversionHelper;
use App\Http\Controllers\Helpers\asistente_ia\CatalogoDeEscrituraIaHelper as Catalogo;
use App\Models\Address;
use App\Models\AfipTicket;
use App\Models\AiConversation;
use App\Models\AiMessage;
use App\Models\Article;
use App\Models\Budget;
use App\Models\BudgetStatus;
use App\Models\Client;
use App\Models\CurrentAcount;
use App\Models\ExtencionEmpresa;
use App\Models\Sale;
use App\Models\User;
use App\Services\AsistenteIa\AsistenteIaService;
use Database\Seeders\testing\TestingFerreteriaSeeder;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\EscenariosDePlata;
use Tests\EmpresaTestCase;

/**
 * Una venta facturada no se borra (misión venta-facturada-no-se-borra, 5/10/2026).
 *
 * Bug real: en la demo `demo` (4.3.6), `DELETE api/sale/375?compensar_caja=1` sobre una venta con
 * la Factura B N° 140 autorizada devolvió 200 y la dejó con `deleted_at`. El Libro IVA y los TXT
 * arman la lista con `AfipTicket::whereHas('sale')`, así que la factura desaparecía del sistema
 * mientras seguía vigente en ARCA. Es la misma clase que masquito
 * (`7_Destroy_Afip_Ticket_Bloquea_Con_Cae_Test`), pero entrando por la venta en vez de por el ticket.
 *
 * La guarda vive en `DeleteSaleHelper::motivo_por_el_que_no_se_puede_eliminar()` y la pregunta
 * `SaleController::destroy()`. Lo que fijan estos tests son las decisiones de Lucas del 5/10/2026:
 *
 *  - CUALQUIER ticket vivo frena, tenga CAE o no (mensaje distinto); uno ya eliminado no cuenta.
 *  - Una factura con CAE que ya tiene su nota de crédito frena igual.
 *  - Una nota de crédito viva frena aunque su factura ya no esté (datos de antes del 11/9/2026).
 *  - Una venta original incluida en una consolidada viva con tickets frena, nombrando la consolidada.
 *    Si la contenedora ya se borró, no frena; si la original tiene ticket propio, manda ese.
 *  - Una venta CERRADA sin factura se sigue borrando: cerrar congela la edición, no el borrado.
 *  - El borrado masivo, la baja genérica del asistente y la anulación de un presupuesto respetan el
 *    freno, y el reseteo de la semilla borra primero los comprobantes.
 *
 * 🔴 Cada rechazo verifica que no se tocó NADA, no solo el 422: la venta sin `deleted_at`, los
 * tickets idénticos, el stock y el libro de movimientos iguales, la cuenta corriente intacta y
 * ningún movimiento de caja nuevo (ver `foto()`). Un 422 que llega después de haber devuelto el
 * stock sería el peor de los dos mundos.
 *
 * Las ventas se arman por el endpoint real (`POST api/sale`), con la misma forma que manda Vender
 * (la de `AuditoriaStockTestCase`), para que el stock y la cuenta corriente sean los de verdad. Los
 * tickets se crean a mano: facturar sale a la red.
 *
 * Verificado en rojo el 5/10/2026: con la llamada a la guarda comentada en `destroy()` dan rojo
 * los rechazos que pasan por `destroy()` (CAE con y sin compensar caja, sin CAE null y '', factura
 * con NC, consolidada con CAE y sin CAE, masiva y asistente) y los de control quedan en verde. El
 * del presupuesto da rojo con la pregunta nueva de `anular()` revertida (500 en vez de 422), el
 * de la NC sin factura con el chequeo de NC revertido, y el de la semilla con el borrado de los
 * comprobantes vuelto a su lugar viejo. El de `BudgetHelper::deleteSale()` da rojo con ese archivo
 * vuelto a `develop` (el de `anular()` pasa igual: lo frena antes de llegar a `deleteSale()`).
 *
 * IMPORTANTE (PHP 7.4): sin match, str_contains, nullsafe (?->), argumentos nombrados,
 * union types, promoción de constructor, readonly, enum ni #[...].
 *
 * @group facturacion
 * @group sales
 */
class Destroy_Venta_Facturada_Bloquea_Test extends EmpresaTestCase
{
    use EscenariosDePlata;

    /** Texto de Lucas, literal. */
    const MENSAJE_CON_CAE = 'La venta tiene factura autorizada: para anularla, hacé una devolución con nota de crédito.';

    const MENSAJE_SIN_CAE = 'La venta tiene una factura sin CAE (rechazada o sin respuesta de ARCA). Consultala o eliminala desde la factura de la venta, y después borrá la venta.';

    const MENSAJE_NC = 'La venta tiene una nota de crédito emitida ante ARCA: no se puede borrar.';

    /** Ids de `budget_statuses` (tabla global, sembrada por `BudgetStatusSeeder`). */
    const PRESUPUESTO_SIN_CONFIRMAR = 1;
    const PRESUPUESTO_CONFIRMADO = 2;

    /** Número fijo y alto de la venta contenedora, para poder leerlo en el mensaje. */
    const NUM_CONSOLIDADA = 990510;

    /** CAE con forma real (14 dígitos). */
    const CAE = '70123456789012';

    /**
     * @return void
     */
    protected function tearDown(): void
    {
        $this->limpiar_escenarios();

        parent::tearDown();
    }

    // -------------------------------------------------------------------------------------------
    // Escenario
    // -------------------------------------------------------------------------------------------

    /**
     * @return \App\Models\User
     */
    protected function usuario()
    {
        return User::where('email', TestingFerreteriaSeeder::USER_EMAIL)->first();
    }

    /**
     * Artículo propio con stock global, con el precio calculado por el camino real del formulario
     * (mismo molde que `AuditoriaStockTestCase::crear_articulo()`).
     *
     * @param string $nombre
     * @param float $stock
     * @return \App\Models\Article
     */
    protected function crear_articulo($nombre, $stock = 20)
    {
        $user = $this->usuario();

        $provider = $this->proveedor(TestingFerreteriaSeeder::PROVIDER_OTRO);

        $article = Article::create([
            'name'            => $nombre,
            'user_id'         => $user->id,
            'provider_id'     => !is_null($provider) ? $provider->id : null,
            'cost'            => 100,
            'percentage_gain' => 50,
            'stock'           => $stock,
        ]);

        $article = Article::find($article->id);

        ArticleHelper::setFinalPrice($article, $user->id);

        return $article->fresh();
    }

    /**
     * Stock del artículo leído de la base, nunca del modelo en memoria.
     *
     * @param \App\Models\Article $articulo
     * @return float
     */
    protected function stock($articulo)
    {
        return (float) DB::table('articles')->where('id', $articulo->id)->value('stock');
    }

    /**
     * @return \App\Models\Client
     */
    protected function cliente_cc()
    {
        $cliente = Client::where('name', TestingFerreteriaSeeder::CLIENTE_CC)
            ->where('user_id', $this->usuario()->id)
            ->first();

        $this->assertNotNull($cliente, 'El fixture no tiene el cliente "'.TestingFerreteriaSeeder::CLIENTE_CC.'".');

        return $cliente;
    }

    /**
     * Venta a la cuenta corriente del cliente del fixture, por `POST api/sale`, con un renglón de
     * un artículo propio (stock 20). Deja stock descontado, libro de movimientos y movimiento de
     * cuenta corriente: las tres cosas que un rechazo no puede tocar.
     *
     * @param string $nombre_articulo
     * @param array $extra  Claves del payload a pisar.
     * @return \App\Models\Sale
     */
    protected function crear_venta_cc($nombre_articulo, $extra = [])
    {
        $articulo = $this->crear_articulo($nombre_articulo);

        $cliente = $this->cliente_cc();

        $address = Address::where('user_id', $this->usuario()->id)->orderBy('id')->first();

        $cantidad = 3;
        $precio = 300;

        // El guard anti-duplicado de SaleController::venta_ya_cread() descarta una venta igual
        // creada en los últimos 5 segundos: el reloj se corre antes de cada POST.
        $this->avanzar_reloj_de_ventas();

        $response = $this->postJson('api/sale', array_merge([
            'client_id'                        => $cliente->id,
            'address_id'                       => !is_null($address) ? $address->id : null,
            'save_current_acount'              => 1,
            'omitir_en_cuenta_corriente'       => 0,
            'to_check'                         => 0,
            'checked'                          => 0,
            'confirmed'                        => 0,
            'current_acount_payment_method_id' => 1,
            'discounts_in_services'            => 1,
            'surchages_in_services'            => 1,
            'employee_id'                      => null,
            'sub_total'                        => $cantidad * $precio,
            'total'                            => $cantidad * $precio,
            'terminada'                        => 1,
            'seller_id'                        => null,
            'cantidad_cuotas'                  => null,
            'cuota_descuento'                  => 0,
            'cuota_recargo'                    => 0,
            'caja_id'                          => null,
            'afip_tipo_comprobante_id'         => null,
            'descuento'                        => null,
            'discounts'                        => [],
            'surchages'                        => [],
            'items'                            => [[
                'is_article'   => true,
                'id'           => $articulo->id,
                'name'         => $articulo->name,
                'price_vender' => $precio,
                'amount'       => $cantidad,
            ]],
        ], $extra));

        $response->assertStatus(201);

        $venta = Sale::find($response->json('model.id'));

        $this->assertNotNull($venta, 'El POST no dejó la venta. Cuerpo: '.$response->getContent());

        // Precondiciones: sin esto, "no se tocó nada" no probaría nada.
        $this->assertEquals(17.0, $this->stock($articulo), 'Precondición: la venta tenía que descontar 3 del stock.');
        $this->assertTrue(CurrentAcount::where('sale_id', $venta->id)->exists(), 'Precondición: la venta tenía que dejar su movimiento de cuenta corriente.');

        return $venta;
    }

    /**
     * Venta de mostrador cobrada en efectivo por la caja del fixture (`crear_venta_cobrada()`), con
     * un renglón de un artículo propio. Es la que hace falta para que `compensar_caja=1` tenga algo
     * que compensar: sin la guarda, el borrado crearía el movimiento de caja que la revierte.
     *
     * @param string $nombre_articulo
     * @return \App\Models\Sale
     */
    protected function crear_venta_de_caja($nombre_articulo)
    {
        $articulo = $this->crear_articulo($nombre_articulo);

        $venta = $this->crear_venta_cobrada(
            TestingFerreteriaSeeder::CAJA_EFECTIVO,
            TestingFerreteriaSeeder::PAGO_EFECTIVO,
            2000,
            ['items' => [[
                'is_article'   => true,
                'id'           => $articulo->id,
                'name'         => $articulo->name,
                'price_vender' => 1000,
                'amount'       => 2,
            ]]]
        );

        $this->assertEquals(18.0, $this->stock($articulo), 'Precondición: la venta tenía que descontar 2 del stock.');
        $this->assertGreaterThanOrEqual(1, $venta->current_acount_payment_methods()->count(), 'Precondición: la venta tenía que quedar cobrada por un método de pago con caja.');

        return $venta;
    }

    /**
     * Le crea a la venta su `AfipTicket` (facturar de verdad sale a ARCA).
     *
     * @param \App\Models\Sale $venta
     * @param string|null $cae
     * @param array $extra
     * @return \App\Models\AfipTicket
     */
    protected function facturar($venta, $cae, $extra = [])
    {
        return AfipTicket::create(array_merge([
            'sale_id'       => $venta->id,
            'resultado'     => (is_null($cae) || $cae === '') ? 'R' : 'A',
            'cbte_tipo'     => 6,
            'cbte_letra'    => 'B',
            'punto_venta'   => TestingFerreteriaSeeder::PUNTO_VENTA,
            'cbte_numero'   => '140',
            'importe_total' => $venta->total,
            'cae'           => $cae,
        ], $extra));
    }

    /**
     * La nota de crédito de una factura: cuelga de la venta por `sale_nota_credito_id`, no por
     * `sale_id` (ver `AfipNotaCreditoHelper::create_afip_ticket()`).
     *
     * @param \App\Models\Sale $venta
     * @param \App\Models\AfipTicket $factura
     * @return \App\Models\AfipTicket
     */
    protected function nota_de_credito($venta, $factura)
    {
        return AfipTicket::create([
            'sale_id'              => null,
            'sale_nota_credito_id' => $venta->id,
            'sale_afip_ticket_id'  => $factura->id,
            'resultado'            => 'A',
            'cbte_tipo'            => 8,
            'cbte_letra'           => 'B',
            'punto_venta'          => TestingFerreteriaSeeder::PUNTO_VENTA,
            'cbte_numero'          => '12',
            'importe_total'        => $venta->total,
            'cae'                  => '70123456789013',
        ]);
    }

    /**
     * Siembra los dos estados de presupuesto si la base no los tiene: `budget_statuses` es una tabla
     * global que la base del slot puede traer vacía (mismo arreglo que
     * `Presupuestos/1_Confirmar_y_anular_presupuesto_Test::setUp()`). Lo revierte la transacción.
     *
     * @return void
     */
    protected function sembrar_estados_de_presupuesto()
    {
        $estados = [
            self::PRESUPUESTO_SIN_CONFIRMAR => 'Sin confirmar',
            self::PRESUPUESTO_CONFIRMADO    => 'Confirmado',
        ];

        foreach ($estados as $id => $name) {

            if (is_null(BudgetStatus::find($id))) {

                $estado = new BudgetStatus();
                $estado->id = $id;
                $estado->name = $name;
                $estado->save();
            }
        }
    }

    /**
     * Venta contenedora de una consolidación, armada con las mismas marcas que le pone
     * `ConsolidarFacturacionHelper::consolidar()` (no descuenta stock, no va a cuenta corriente,
     * `is_consolidacion_facturacion = 1`), y la original apuntándole con
     * `consolidacion_facturacion_id`, igual que el `update()` de ese helper.
     *
     * @param \App\Models\Sale $original
     * @return \App\Models\Sale
     */
    protected function consolidar($original)
    {
        $contenedora = Sale::create([
            'num'                          => self::NUM_CONSOLIDADA,
            'user_id'                      => $original->user_id,
            'client_id'                    => $original->client_id,
            'total'                        => $original->total,
            'sub_total'                    => $original->sub_total,
            'discount_stock'               => 0,
            'omitir_en_cuenta_corriente'   => 1,
            'save_current_acount'          => 0,
            'is_consolidacion_facturacion' => 1,
            'terminada'                    => 1,
        ]);

        Sale::where('id', $original->id)->update(['consolidacion_facturacion_id' => $contenedora->id]);

        return $contenedora;
    }

    /**
     * Presupuesto confirmado (así nace su venta, por el endpoint real) cuya venta es la ORIGINAL de
     * una consolidada con factura autorizada: la regla de edición que pregunta `anular()` no la
     * frena (no mira la consolidación), la de borrado sí.
     *
     * @return array [\App\Models\Budget, \App\Models\Sale]
     */
    protected function presupuesto_con_venta_en_consolidada_facturada()
    {
        $this->sembrar_estados_de_presupuesto();

        $budget = Budget::create([
            'user_id'               => $this->usuario()->id,
            'client_id'             => $this->cliente_cc()->id,
            'budget_status_id'      => self::PRESUPUESTO_SIN_CONFIRMAR,
            'total'                 => 100,
            'discount_stock'        => 0,
            'discounts_in_services' => 1,
            'surchages_in_services' => 1,
        ]);

        $this->post('api/budget/'.$budget->id.'/confirmar')->assertStatus(200);

        $venta = Sale::where('budget_id', $budget->id)->first();

        $this->assertNotNull($venta, 'Precondición: confirmar tenía que crear la venta.');

        $contenedora = $this->consolidar($venta);
        $this->facturar($contenedora, self::CAE);

        return [$budget, $venta];
    }

    /**
     * Todo lo que un borrado de la venta tocaría, leído crudo de la base: `deleted_at`, las filas
     * enteras de sus tickets (factura y NC), el stock de sus artículos, la cantidad de movimientos
     * de stock de la venta, las filas enteras de su cuenta corriente y el último movimiento de caja.
     *
     * @param \App\Models\Sale $venta
     * @return array
     */
    protected function foto($venta)
    {
        $articulos = DB::table('article_sale')->where('sale_id', $venta->id)->pluck('article_id')->all();

        $tickets = DB::table('afip_tickets')
                        ->where(function ($q) use ($venta) {
                            $q->where('sale_id', $venta->id)
                              ->orWhere('sale_nota_credito_id', $venta->id);
                        })
                        ->orderBy('id')
                        ->get();

        $cuenta_corriente = DB::table('current_acounts')->where('sale_id', $venta->id)->orderBy('id')->get();

        return [
            'deleted_at'       => DB::table('sales')->where('id', $venta->id)->value('deleted_at'),
            'tickets'          => $this->filas($tickets),
            'stock'            => DB::table('articles')->whereIn('id', $articulos)->orderBy('id')->pluck('stock', 'id')->all(),
            'stock_movements'  => DB::table('stock_movements')->where('sale_id', $venta->id)->count(),
            'cuenta_corriente' => $this->filas($cuenta_corriente),
            // Último movimiento de caja que NO esté atribuido a otra venta. El borrado masivo compensa
            // la caja de las ventas que sí se borran (la normal cobrada), y ese compensatorio lleva el
            // sale_id de ESA venta: no es un efecto del rechazo de la facturada, así que no se cuenta.
            'movimiento_caja'  => (int) DB::table('movimiento_cajas')
                                        ->where(function ($q) use ($venta) {
                                            $q->whereNull('sale_id')->orWhere('sale_id', $venta->id);
                                        })
                                        ->max('id'),
        ];
    }

    /**
     * @param \Illuminate\Support\Collection $coleccion
     * @return array
     */
    protected function filas($coleccion)
    {
        return $coleccion->map(function ($fila) {
            return (array) $fila;
        })->all();
    }

    /**
     * El rechazo no tocó nada de lo que la foto de antes registró.
     *
     * @param array $antes  foto() tomada antes del intento.
     * @param \App\Models\Sale $venta
     * @param string $caso
     * @return void
     */
    protected function assert_nada_tocado($antes, $venta, $caso)
    {
        $despues = $this->foto($venta);

        $this->assertNull($despues['deleted_at'], $caso.': la venta quedó con deleted_at.');
        $this->assertSame($antes['tickets'], $despues['tickets'], $caso.': los tickets cambiaron.');
        $this->assertEquals($antes['stock'], $despues['stock'], $caso.': un rechazo no puede mover el stock.');
        $this->assertSame($antes['stock_movements'], $despues['stock_movements'], $caso.': un rechazo no puede escribir en el libro de stock.');
        $this->assertSame($antes['cuenta_corriente'], $despues['cuenta_corriente'], $caso.': la cuenta corriente de la venta cambió.');
        $this->assertSame($antes['movimiento_caja'], $despues['movimiento_caja'], $caso.': un rechazo no puede crear movimientos de caja.');
    }

    /**
     * @param \Illuminate\Testing\TestResponse $response
     * @param string $mensaje
     * @return void
     */
    protected function assert_rechazo($response, $mensaje)
    {
        $this->assertSame(
            422,
            $response->getStatusCode(),
            'Una venta facturada no se puede borrar: tiene que ser 422. Cuerpo: '.$response->getContent()
        );

        $this->assertSame($mensaje, $response->json('message'));
        $this->assertSame(true, $response->json('error_venta_facturada'), 'Falta la clave error_venta_facturada (la misma del 422 de OrderController).');
    }

    /**
     * El borrado normal corrió entero: la venta en la papelera, el stock de vuelta en 20 y sin
     * movimiento de cuenta corriente.
     *
     * @param \Illuminate\Testing\TestResponse $response
     * @param \App\Models\Sale $venta
     * @param \App\Models\Article|null $articulo
     * @return void
     */
    protected function assert_borrada($response, $venta, $articulo = null)
    {
        $this->assertSame(200, $response->getStatusCode(), 'La venta se tenía que poder borrar. Cuerpo: '.$response->getContent());

        $this->assertSoftDeleted('sales', ['id' => $venta->id]);

        $this->assertFalse(CurrentAcount::where('sale_id', $venta->id)->exists(), 'Quedó el movimiento de cuenta corriente de una venta borrada.');

        if (!is_null($articulo)) {
            $this->assertEquals(20.0, $this->stock($articulo), 'El borrado tenía que devolver el stock.');
        }
    }

    /**
     * El artículo del único renglón de la venta.
     *
     * @param \App\Models\Sale $venta
     * @return \App\Models\Article
     */
    protected function articulo_de($venta)
    {
        return Article::find(DB::table('article_sale')->where('sale_id', $venta->id)->value('article_id'));
    }

    // -------------------------------------------------------------------------------------------
    // Rechazos por la propia factura
    // -------------------------------------------------------------------------------------------

    /**
     * 🔴 El caso de la demo: factura con CAE y "compensar caja" tildado (lo que manda el modal de la
     * venta por defecto). 422 con el texto de Lucas, y ni stock, ni caja, ni ticket se mueven.
     *
     * @test
     */
    public function una_venta_con_factura_autorizada_no_se_borra_aunque_pida_compensar_caja()
    {
        $venta = $this->crear_venta_de_caja('zz-v10 Facturada de caja');
        $this->facturar($venta, self::CAE);

        $antes = $this->foto($venta);

        $response = $this->deleteJson('api/sale/'.$venta->id, ['compensar_caja' => 1]);

        $this->assert_rechazo($response, self::MENSAJE_CON_CAE);
        $this->assert_nada_tocado($antes, $venta, 'CAE con compensar_caja');
    }

    /**
     * Lo mismo sin compensar caja, sobre una venta a cuenta corriente: el movimiento del cliente
     * queda donde estaba.
     *
     * @test
     */
    public function una_venta_con_factura_autorizada_no_se_borra_sin_compensar_caja()
    {
        $venta = $this->crear_venta_cc('zz-v10 Facturada a cuenta corriente');
        $this->facturar($venta, self::CAE);

        $antes = $this->foto($venta);

        $response = $this->deleteJson('api/sale/'.$venta->id);

        $this->assert_rechazo($response, self::MENSAJE_CON_CAE);
        $this->assert_nada_tocado($antes, $venta, 'CAE sin compensar_caja');
    }

    /**
     * Un ticket SIN CAE (rechazado o sin respuesta) también frena: un intento sin respuesta puede
     * terminar autorizado en ARCA. Mensaje propio, que manda a resolver la factura primero.
     *
     * @test
     */
    public function una_venta_con_factura_sin_cae_null_no_se_borra()
    {
        $venta = $this->crear_venta_cc('zz-v10 Factura sin CAE null');
        $this->facturar($venta, null);

        $antes = $this->foto($venta);

        $response = $this->deleteJson('api/sale/'.$venta->id, ['compensar_caja' => 1]);

        $this->assert_rechazo($response, self::MENSAJE_SIN_CAE);
        $this->assert_nada_tocado($antes, $venta, 'Ticket con cae null');
    }

    /**
     * `cae = ''` es "sin CAE", igual que null (mismo criterio que el resto del código): frena con
     * el mensaje de sin CAE, no con el de factura autorizada.
     *
     * @test
     */
    public function una_venta_con_factura_con_cae_vacio_no_se_borra_y_dice_sin_cae()
    {
        $venta = $this->crear_venta_cc('zz-v10 Factura con CAE vacio');
        $this->facturar($venta, '');

        $antes = $this->foto($venta);

        $response = $this->deleteJson('api/sale/'.$venta->id, ['compensar_caja' => 1]);

        $this->assert_rechazo($response, self::MENSAJE_SIN_CAE);
        $this->assert_nada_tocado($antes, $venta, 'Ticket con cae vacío');
    }

    /**
     * Factura con CAE que ya tiene su nota de crédito: se rechaza igual. Borrar la venta sacaría
     * del Libro IVA la factura y la NC, y las dos siguen vigentes en ARCA.
     *
     * @test
     */
    public function una_venta_con_factura_y_nota_de_credito_tampoco_se_borra()
    {
        $venta = $this->crear_venta_cc('zz-v10 Factura con NC');
        $factura = $this->facturar($venta, self::CAE);

        $this->nota_de_credito($venta, $factura);

        $antes = $this->foto($venta);

        $this->assertCount(2, $antes['tickets'], 'Precondición: la factura y su NC.');

        $response = $this->deleteJson('api/sale/'.$venta->id, ['compensar_caja' => 1]);

        $this->assert_rechazo($response, self::MENSAJE_CON_CAE);
        $this->assert_nada_tocado($antes, $venta, 'Factura con NC');
    }

    /**
     * Datos de antes del 11/9/2026: la factura con CAE se borró (soft delete) y quedó viva su nota
     * de crédito. El Libro IVA lee la NC por la venta (`whereHas('sale_nota_credito')`), así que
     * borrar la venta la sacaría igual: frena con su propio mensaje.
     *
     * @test
     */
    public function una_venta_con_la_factura_borrada_y_la_nota_de_credito_viva_no_se_borra()
    {
        $venta = $this->crear_venta_cc('zz-v10 NC viva sin factura');
        $factura = $this->facturar($venta, self::CAE);

        $this->nota_de_credito($venta, $factura);

        $factura->delete();

        $antes = $this->foto($venta);

        $this->assertNotNull($antes['tickets'][0]['deleted_at'], 'Precondición: la factura tiene que estar borrada.');
        $this->assertNull($antes['tickets'][1]['deleted_at'], 'Precondición: la NC tiene que estar viva.');

        $response = $this->deleteJson('api/sale/'.$venta->id, ['compensar_caja' => 1]);

        $this->assert_rechazo($response, self::MENSAJE_NC);
        $this->assert_nada_tocado($antes, $venta, 'NC viva sin factura');
    }

    // -------------------------------------------------------------------------------------------
    // Controles: lo que se sigue borrando
    // -------------------------------------------------------------------------------------------

    /**
     * Un intento sin CAE que ya se eliminó desde la factura (AfipTicket usa SoftDeletes) no cuenta:
     * la venta se borra entera.
     *
     * @test
     */
    public function una_venta_cuyo_ticket_sin_cae_ya_se_elimino_se_borra()
    {
        $venta = $this->crear_venta_cc('zz-v10 Ticket eliminado');
        $articulo = $this->articulo_de($venta);

        $ticket = $this->facturar($venta, null);
        $ticket->delete();

        $response = $this->deleteJson('api/sale/'.$venta->id, ['compensar_caja' => 1]);

        $this->assert_borrada($response, $venta, $articulo);
    }

    /**
     * Control: la guarda no frena lo normal. Una venta sin tickets se borra con todo lo de siempre.
     *
     * @test
     */
    public function una_venta_sin_factura_se_borra()
    {
        $venta = $this->crear_venta_cc('zz-v10 Sin factura');
        $articulo = $this->articulo_de($venta);

        $response = $this->deleteJson('api/sale/'.$venta->id, ['compensar_caja' => 1]);

        $this->assert_borrada($response, $venta, $articulo);
    }

    /**
     * 🔴 Decisión de Lucas (5/10/2026): una venta CERRADA sin factura se sigue borrando. Cerrar
     * congela la edición, no el borrado: la guarda no mira `is_cerrada`.
     *
     * @test
     */
    public function una_venta_cerrada_sin_factura_se_sigue_borrando()
    {
        $venta = $this->crear_venta_cc('zz-v10 Cerrada sin factura');
        $articulo = $this->articulo_de($venta);

        DB::table('sales')->where('id', $venta->id)->update(['is_cerrada' => 1]);

        $response = $this->deleteJson('api/sale/'.$venta->id, ['compensar_caja' => 1]);

        $this->assert_borrada($response, $venta, $articulo);
    }

    // -------------------------------------------------------------------------------------------
    // Venta incluida en una factura consolidada
    // -------------------------------------------------------------------------------------------

    /**
     * La original de una consolidada no tiene tickets propios: el comprobante lo tiene la
     * contenedora. Si esa factura tiene CAE, borrar la original igual la descuadra, y se frena con
     * un mensaje que nombra la consolidada por su número.
     *
     * @test
     */
    public function una_venta_incluida_en_una_consolidada_con_cae_no_se_borra()
    {
        $original = $this->crear_venta_cc('zz-v10 Original consolidada CAE');
        $contenedora = $this->consolidar($original);
        $this->facturar($contenedora, self::CAE);

        $antes = $this->foto($original);
        $antes_contenedora = $this->foto($contenedora);

        $response = $this->deleteJson('api/sale/'.$original->id, ['compensar_caja' => 1]);

        $this->assert_rechazo(
            $response,
            'La venta está incluida en la factura de la venta consolidada N° '.self::NUM_CONSOLIDADA.': para anularla, hacé una devolución con nota de crédito sobre esa venta.'
        );
        $this->assert_nada_tocado($antes, $original, 'Original de consolidada con CAE');
        $this->assert_nada_tocado($antes_contenedora, $contenedora, 'Contenedora con CAE');
    }

    /**
     * Si la factura de la consolidada no tiene CAE, el mensaje pide resolverla primero.
     *
     * @test
     */
    public function una_venta_incluida_en_una_consolidada_con_factura_sin_cae_no_se_borra()
    {
        $original = $this->crear_venta_cc('zz-v10 Original consolidada sin CAE');
        $contenedora = $this->consolidar($original);
        $this->facturar($contenedora, null);

        $antes = $this->foto($original);

        $response = $this->deleteJson('api/sale/'.$original->id, ['compensar_caja' => 1]);

        $this->assert_rechazo(
            $response,
            'La venta está incluida en la venta consolidada N° '.self::NUM_CONSOLIDADA.', que tiene una factura sin CAE. Resolvé esa factura antes de borrar esta venta.'
        );
        $this->assert_nada_tocado($antes, $original, 'Original de consolidada sin CAE');
    }

    /**
     * Control: una consolidada todavía sin facturar no frena a sus originales.
     *
     * @test
     */
    public function una_venta_incluida_en_una_consolidada_sin_tickets_se_borra()
    {
        $original = $this->crear_venta_cc('zz-v10 Original consolidada sin tickets');
        $articulo = $this->articulo_de($original);

        $this->consolidar($original);

        $response = $this->deleteJson('api/sale/'.$original->id, ['compensar_caja' => 1]);

        $this->assert_borrada($response, $original, $articulo);
    }

    /**
     * La guarda mira solo la contenedora VIVA: si la consolidada ya se borró (aunque tenga su
     * factura con CAE), la original se borra. Fija la decisión del plan.
     *
     * @test
     */
    public function una_venta_incluida_en_una_consolidada_ya_borrada_se_borra()
    {
        $original = $this->crear_venta_cc('zz-v10 Original de consolidada borrada');
        $articulo = $this->articulo_de($original);

        $contenedora = $this->consolidar($original);
        $this->facturar($contenedora, self::CAE);

        $contenedora->delete();

        $this->assertSoftDeleted('sales', ['id' => $contenedora->id]);

        $response = $this->deleteJson('api/sale/'.$original->id, ['compensar_caja' => 1]);

        $this->assert_borrada($response, $original, $articulo);
    }

    /**
     * Si la original tiene un ticket PROPIO, ése manda aunque la contenedora también esté
     * facturada: la factura que hay que resolver primero es la de esta venta.
     *
     * @test
     */
    public function una_venta_con_ticket_propio_incluida_en_una_consolidada_dice_el_de_su_ticket()
    {
        $original = $this->crear_venta_cc('zz-v10 Original con ticket propio');
        $this->facturar($original, null);

        $contenedora = $this->consolidar($original);
        $this->facturar($contenedora, self::CAE);

        $antes = $this->foto($original);

        $response = $this->deleteJson('api/sale/'.$original->id, ['compensar_caja' => 1]);

        $this->assert_rechazo($response, self::MENSAJE_SIN_CAE);
        $this->assert_nada_tocado($antes, $original, 'Original con ticket propio y contenedora con CAE');
    }

    // -------------------------------------------------------------------------------------------
    // Las otras entradas que borran una venta
    // -------------------------------------------------------------------------------------------

    /**
     * Regresión que trajo la guarda (verificador 2, 5/10/2026): anular un presupuesto cuya venta es
     * la original de una consolidada facturada. La regla de edición que pregunta `anular()` no mira
     * la consolidación; la venta llegaba a `BudgetHelper::deleteSale()`, `destroy()` respondía 422,
     * la respuesta se tiraba y el presupuesto quedaba "sin confirmar" con la venta viva. Ahora
     * `anular()` pregunta también la regla de borrado: 422 con su mensaje, y nada se mueve.
     *
     * @test
     */
    public function anular_el_presupuesto_cuya_venta_esta_en_una_consolidada_facturada_se_rechaza()
    {
        list($budget, $venta) = $this->presupuesto_con_venta_en_consolidada_facturada();

        $antes = $this->foto($venta);

        $response = $this->post('api/budget/'.$budget->id.'/anular');

        $this->assertSame(422, $response->getStatusCode(), 'Anular tenía que rechazarse antes de tocar nada. Cuerpo: '.$response->getContent());
        $this->assertSame(
            'La venta está incluida en la factura de la venta consolidada N° '.self::NUM_CONSOLIDADA.': para anularla, hacé una devolución con nota de crédito sobre esa venta.',
            $response->json('message')
        );

        $this->assertEquals(self::PRESUPUESTO_CONFIRMADO, (int) $budget->fresh()->budget_status_id, 'Un 422 no puede dejar el presupuesto sin confirmar.');
        $this->assert_nada_tocado($antes, $venta, 'Anular presupuesto');
    }

    /**
     * `BudgetHelper::deleteSale()` no lo llama solo `anular()`: también `checkStatus()` (desde
     * store, update y duplicate), SIN la pregunta previa que le agregó la misión. Si `destroy()` se
     * niega, `deleteSale()` tiene que lanzar con el motivo: antes tiraba la respuesta y el
     * presupuesto seguía como si la venta se hubiera borrado, con la venta viva (los llamadores
     * corren dentro de una transacción y la revierten).
     *
     * Es el test que muerde el cambio de `BudgetHelper`: el de `anular()` de arriba pasa igual sin
     * él, porque `anular()` frena antes de llegar a `deleteSale()`.
     *
     * @test
     */
    public function borrar_la_venta_de_un_presupuesto_en_una_consolidada_facturada_lanza_y_no_toca_nada()
    {
        list($budget, $venta) = $this->presupuesto_con_venta_en_consolidada_facturada();

        $antes = $this->foto($venta);

        $lanzo = false;
        $mensaje = '';

        try {
            BudgetHelper::deleteSale($budget->fresh());
        } catch (\Exception $e) {
            $lanzo = true;
            $mensaje = $e->getMessage();
        }

        $this->assertTrue($lanzo, 'deleteSale() tenía que lanzar: destroy() se negó y el presupuesto no puede seguir como si la venta se hubiera borrado.');
        $this->assertSame(
            'La venta está incluida en la factura de la venta consolidada N° '.self::NUM_CONSOLIDADA.': para anularla, hacé una devolución con nota de crédito sobre esa venta.',
            $mensaje
        );

        $this->assertEquals(self::PRESUPUESTO_CONFIRMADO, (int) $budget->fresh()->budget_status_id, 'El presupuesto no tenía que moverse.');
        $this->assert_nada_tocado($antes, $venta, 'BudgetHelper::deleteSale');
    }

    /**
     * `semilla:datos --reset` borra las ventas por `destroy()`. Con la guarda, una venta con
     * comprobante sobrevivía al reseteo: los `AfipTicket` (facturas y notas de crédito) ahora se
     * borran ANTES del lazo de ventas. Una de las dos ventas tiene la factura ya borrada y la NC
     * viva: sin el `orWhereHas('sale_nota_credito')` la NC la sostendría.
     *
     * @test
     */
    public function el_reset_de_la_semilla_borra_tambien_las_ventas_facturadas()
    {
        $user_id = (int) $this->usuario()->id;

        $this->assertSame($user_id, (int) config('semilla.user_id'), 'Precondición: la semilla tiene que apuntar al usuario del fixture.');

        $con_factura = $this->crear_venta_cc('zz-v10 Semilla con factura');
        $this->facturar($con_factura, self::CAE);

        $con_nc = $this->crear_venta_cc('zz-v10 Semilla con NC sin factura');
        $factura = $this->facturar($con_nc, self::CAE);
        $this->nota_de_credito($con_nc, $factura);
        $factura->delete();

        $otro = User::forceCreate(['name' => 'Otro dueño de prueba', 'email' => uniqid().'@ejemplo.test', 'password' => 'hash-inutil']);
        $venta_ajena = Sale::create(['user_id' => $otro->id, 'total' => 1]);
        $ticket_ajeno = AfipTicket::create(['sale_id' => $venta_ajena->id, 'cae' => self::CAE]);
        $ticket_ajeno->delete();

        $comando = new SembrarDatosDePrueba();
        $comando->preparar_para_test();
        $comando->limpiar_para_test();

        $this->assertSoftDeleted('sales', ['id' => $con_factura->id]);
        $this->assertSoftDeleted('sales', ['id' => $con_nc->id]);
        $this->assertSame(0, Sale::where('user_id', $user_id)->count(), 'El reseteo tenía que dejar al usuario sin ventas vivas.');
        $this->assertNotNull(Sale::find($venta_ajena->id), 'El reset sólo alcanza al usuario de la semilla.');
        $this->assertNotNull(AfipTicket::withTrashed()->find($ticket_ajeno->id), 'La evidencia fiscal de otro dueño se conserva, incluso borrada lógicamente.');
    }

    /** @test */
    public function el_reset_no_purga_evidencia_fiscal_en_el_entorno_de_un_negocio()
    {
        $venta = $this->crear_venta_cc('zz-v10 Reset prohibido');
        $factura = $this->facturar($venta, self::CAE);
        $factura->delete();
        $antes = $this->foto($venta);
        $comando = new SembrarDatosDePrueba();
        $comando->preparar_para_test();

        config(['app.env' => 'production', 'app.FOR_USER' => 'negocio']);
        $rechazado = false;
        try {
            $comando->limpiar_para_test();
        } catch (\LogicException $e) {
            $rechazado = true;
            $this->assertStringContainsString('base de tests verificada', $e->getMessage());
        }

        $this->assertTrue($rechazado, 'La limpieza directa tampoco puede purgar comprobantes de un negocio.');
        $this->assertNotNull(AfipTicket::withTrashed()->find($factura->id));
        $this->assert_nada_tocado($antes, $venta, 'Reset prohibido en producción');
    }

    /**
     * El borrado MASIVO respeta el freno: la facturada no vuelve como eliminada (el listado no la
     * saca de la pantalla), el motivo viaja en `not_deleted`, y la normal se borra. Mismo molde que
     * `Devoluciones/5_Borrar_compra_con_nota_de_credito_a_proveedor_Test`.
     *
     * ⚠️ La venta normal es de mostrador (sin cliente) a propósito: si fuera del mismo cliente que
     * la facturada, borrarla recalcula la cadena entera de esa cuenta corriente
     * (`check_saldos_y_pagos`) y reescribe `pagandose`/`updated_at` del movimiento de la
     * facturada, que no es algo que el rechazo haya tocado.
     *
     * @test
     */
    public function el_borrado_masivo_no_cuenta_como_eliminada_la_venta_facturada()
    {
        $facturada = $this->crear_venta_cc('zz-v10 Masiva facturada');
        $this->facturar($facturada, self::CAE);

        $normal = $this->crear_venta_de_caja('zz-v10 Masiva normal');
        $articulo_normal = $this->articulo_de($normal);

        $antes = $this->foto($facturada);

        // Un solo registro: va por el camino síncrono de DeleteController.
        $response = $this->putJson('api/delete/sale', [
            'from_filter' => 0,
            'models_id'   => [$facturada->id],
        ]);

        $response->assertStatus(200);
        $this->assertCount(0, $response->json('models'), 'La venta facturada no puede volver como eliminada.');
        $this->assertEquals($facturada->id, $response->json('not_deleted.0.id'));
        $this->assertSame(self::MENSAJE_CON_CAE, $response->json('not_deleted.0.message'));
        $this->assert_nada_tocado($antes, $facturada, 'Masiva síncrona');

        // Varios registros (el camino del job): cuenta solo la que sí se borró.
        $resultado = DeleteModelsHelper::process_delete('sale', [$facturada->id, $normal->id]);

        $this->assertEquals(1, $resultado['deleted_count']);
        $this->assertCount(1, $resultado['not_deleted']);
        $this->assertEquals($facturada->id, $resultado['not_deleted'][0]['id']);
        $this->assertSame(self::MENSAJE_CON_CAE, $resultado['not_deleted'][0]['message']);
        $this->assertCount(1, $resultado['deleted_models']);
        $this->assertEquals($normal->id, $resultado['deleted_models'][0]->id);

        $this->assert_nada_tocado($antes, $facturada, 'Masiva de varios registros');

        $this->assertSoftDeleted('sales', ['id' => $normal->id]);
        $this->assertEquals(20.0, $this->stock($articulo_normal), 'La venta normal se tenía que borrar entera, stock incluido.');

        // La caja de la venta que sí se borró queda compensada: neto 0 en cada caja y un único
        // egreso compensatorio (la venta tenía un único ingreso).
        foreach (SaleCajaReversionHelper::netos_por_caja($normal->id) as $caja_id => $neto) {
            $this->assertEquals(0.0, (float) $neto, 'La venta normal borrada tiene que quedar con neto 0 en la caja '.$caja_id.'.');
        }
        $this->assertEquals(
            1,
            DB::table('movimiento_cajas')->where('sale_id', $normal->id)->where('egreso', '>', 0)->count(),
            'La venta normal borrada tiene que tener exactamente un compensatorio de caja.'
        );
    }

    /**
     * La baja genérica del asistente (`proponer_baja` + confirmar la tarjeta) llega al mismo
     * `destroy()`: la venta queda intacta y la tarjeta se queda con el rechazo (422 con el mensaje
     * de la guarda, tal cual). Mismo camino que `ChatIa/35` (la baja de una venta por su número).
     *
     * 🔴 Hasta el 5/10/2026 `EjecutorGenericoIaHelper::ejecutar()` solo miraba el status en el
     * alta: el 422 de `destroy()` se perdía y la tarjeta decía "Venta N° X anulada" sobre una venta
     * viva. Este test lo fija: si la confirmación vuelve a dar 200, falla.
     *
     * @test
     */
    public function la_baja_del_asistente_sobre_una_venta_facturada_se_rechaza_con_el_mensaje()
    {
        $venta = $this->crear_venta_cc('zz-v10 Asistente facturada');
        $this->facturar($venta, self::CAE);

        $antes = $this->foto($venta);

        // 🔴 Nunca la clave real del .env.testing: este test no sale a la red.
        config(['services.anthropic.api_key' => 'clave-de-prueba']);

        $dueno = $this->usuario();

        $extencion = ExtencionEmpresa::where('slug', 'agentes_ia')->first();

        if (is_null($extencion)) {
            $extencion = ExtencionEmpresa::forceCreate(['slug' => 'agentes_ia', 'name' => 'Asistente IA']);
        }

        $dueno->extencions()->syncWithoutDetaching([$extencion->id]);

        Catalogo::olvidar();

        $conversation = AiConversation::create([
            'user_id'      => $dueno->id,
            'auth_user_id' => $dueno->id,
        ]);

        AiMessage::create([
            'ai_conversation_id' => $conversation->id,
            'rol'                => 'user',
            'contenido'          => 'Anulame la venta',
        ]);

        $assistant = AiMessage::create([
            'ai_conversation_id'   => $conversation->id,
            'rol'                  => 'assistant',
            'estado'               => 'pendiente',
            'acciones_habilitadas' => true,
        ]);

        $resultados = (new AsistenteIaService())->execute_tool_calls([[
            'type'  => 'tool_use',
            'id'    => 'toolu_'.uniqid(),
            'name'  => 'proponer_baja',
            'input' => ['entidad' => 'sale', 'registro' => (int) $venta->num],
        ]], $conversation, $assistant);

        $this->assertArrayNotHasKey('is_error', $resultados[0], 'La herramienta devolvió una falla técnica: '.$resultados[0]['content']);

        $respuesta = json_decode($resultados[0]['content'], true);

        $this->assertTrue($respuesta['ok'], json_encode($respuesta));

        // La SPA recién muestra la tarjeta con el mensaje listo.
        $assistant->contenido = 'Te dejé la tarjeta para confirmar.';
        $assistant->estado = 'listo';
        $assistant->save();

        $confirmacion = $this->postJson('api/ai-conversations/'.$conversation->id.'/acciones/'.$respuesta['tarjeta_id'].'/confirmar');

        $this->assertSame(422, $confirmacion->getStatusCode(), 'La baja del asistente tenía que rechazarse, no salir como "anulada". Cuerpo: '.$confirmacion->getContent());
        $this->assertSame(self::MENSAJE_CON_CAE, $confirmacion->json('model.error_mensaje'), 'El mensaje es el de SaleController::destroy(), tal cual.');
        $this->assertSame(self::MENSAJE_CON_CAE, $confirmacion->json('message'));
        $this->assertSame('propuesta', $confirmacion->json('model.estado'), 'La tarjeta rechazada no puede quedar confirmada.');

        $this->assert_nada_tocado($antes, $venta, 'Baja del asistente');
    }
}
