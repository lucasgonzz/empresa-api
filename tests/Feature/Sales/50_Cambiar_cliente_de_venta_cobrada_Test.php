<?php

namespace Tests\Feature\Sales;

use App\Http\Controllers\Helpers\CreditAccountHelper;
use App\Models\AfipTicket;
use App\Models\ArticlePurchase;
use App\Models\Client;
use App\Models\CreditAccount;
use App\Models\CurrentAcount;
use App\Models\DeliveryNote;
use App\Models\PaymentPlan;
use App\Models\Sale;
use App\Models\User;
use Database\Seeders\testing\TestingFerreteriaSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\Concerns\EscenariosDePlata;
use Tests\EmpresaTestCase;

/**
 * Misión venta-cobrada-cambiar-cliente — tests de aceptación de `PUT api/sale/{sale_id}/client`.
 *
 * EL CASO REAL (Ferre Total, venta N° 66040). El dueño le pidió al asistente «agregarle un cliente que me
 * olvidé» a una venta de contado ya cobrada en una caja. La tarjeta se armó y falló al confirmar con
 * «La venta ya movio una caja y no se puede modificar» (SaleHelper::motivo_por_el_que_no_se_puede_editar,
 * la regla de Lucas del 3/8/2026). Lucas decidió el 10/12/2026: se puede cambiar o agregar SÓLO el cliente
 * de una venta cobrada, siempre que NO tenga factura (ningún ticket de ARCA) NI sea a cuenta corriente.
 *
 * Lo que se fija acá (CA1 a CA8 del PLAN):
 *  - el caso feliz: la venta cobrada en caja sin cliente recibe uno y NADA más se mueve (total, caja,
 *    renglones, pivote de cobro y movimientos de caja idénticos; sin deuda en cuenta corriente);
 *  - la trampa medida: una venta de contado sin cliente puede tener `omitir_en_cuenta_corriente = 0`; al
 *    ponerle cliente tiene que quedar en 1, o pasaría a leerse como venta a cuenta corriente;
 *  - el historial de compras del cliente (`article_purchases`) acompaña a la venta;
 *  - las guardas (factura con o sin CAE, cuenta corriente, cerrada, consolidada, canje de puntos, plan de
 *    pago, remitos, sin cobro) rechazan con 409 y NO tocan nada (foto cruda de `sales` antes/después);
 *  - el cliente inválido (falta, no existe, borrado, de otro dueño, el mismo) rechaza con 422;
 *  - la regla general de «Actualizar venta» (`PUT api/sale/{id}`) NO cambió: sigue dando 409 con caja.
 *
 * Todo se arma por los endpoints reales (EscenariosDePlata) y se lee de la BASE después de pegarle a la
 * ruta, nunca del valor de retorno de un helper. DatabaseTransactions (de EmpresaTestCase), nunca refresh.
 *
 * PHP 7.4: sin match, str_contains, ?->, argumentos nombrados ni union types.
 *
 * @group ventas-cambiar-cliente
 * @group sales
 */
class Cambiar_cliente_de_venta_cobrada_Test extends EmpresaTestCase
{
    use EscenariosDePlata;

    /** Tolerancia de un centavo para comparar saldos. */
    const DELTA = 0.01;

    /** Monto de la venta de la escena. */
    const MONTO = 1000;

    /**
     * Libera lo que el trait EscenariosDePlata creó (ventas, movimientos, aperturas, saldos de caja)
     * antes del rollback de DatabaseTransactions.
     *
     * @return void
     */
    protected function tearDown(): void
    {
        $this->limpiar_escenarios();

        parent::tearDown();
    }

    // ---------------------------------------------------------------------
    // Escena
    // ---------------------------------------------------------------------

    /**
     * El dueño del comercio de testing.
     *
     * @return \App\Models\User
     */
    protected function dueno()
    {
        return User::where('email', TestingFerreteriaSeeder::USER_EMAIL)->first();
    }

    /**
     * El cliente A del escenario («Cliente Contado»): el cliente actual de las ventas de contado.
     *
     * @return \App\Models\Client
     */
    protected function cliente_a()
    {
        return $this->resolver_cliente_por_nombre(TestingFerreteriaSeeder::CLIENTE_CONTADO);
    }

    /**
     * El cliente B del escenario («Cliente Exento»): el cliente al que se quiere pasar la venta.
     *
     * @return \App\Models\Client
     */
    protected function cliente_b()
    {
        return $this->resolver_cliente_por_nombre(TestingFerreteriaSeeder::CLIENTE_EXENTO);
    }

    /**
     * El renglón de la venta: el artículo centinela del fixture a precio MONTO (así el historial de
     * compras `article_purchases` existe y se puede mirar).
     *
     * @return array
     */
    protected function renglon()
    {
        $articulo = \App\Models\Article::where('name', TestingFerreteriaSeeder::ARTICULO_CENTINELA)
                                        ->where('user_id', $this->dueno()->id)
                                        ->first();

        if (is_null($articulo)) {
            $this->fail('No existe el artículo "' . TestingFerreteriaSeeder::ARTICULO_CENTINELA . '" en el fixture.');
        }

        return [
            'is_article'   => true,
            'id'           => $articulo->id,
            'price_vender' => self::MONTO,
            'amount'       => 1,
        ];
    }

    /**
     * Una venta de contado cobrada en la Caja Efectivo, por el endpoint real, con un renglón. Es la
     * venta del caso 66040: movió una caja.
     *
     * @param  int|null  $client_id  El cliente de la venta (null = venta de mostrador sin cliente).
     * @return \App\Models\Sale
     */
    protected function venta_cobrada($client_id = null)
    {
        $venta = $this->crear_venta_cobrada(
            TestingFerreteriaSeeder::CAJA_EFECTIVO,
            TestingFerreteriaSeeder::PAGO_EFECTIVO,
            self::MONTO,
            [
                'client_id' => $client_id,
                'items'     => [$this->renglon()],
                // La venta lleva la caja en la propia fila (`sales.caja_id`), como la manda la pantalla
                // cuando el comercio cobra en una caja: es lo que dispara «La venta ya movio una caja».
                'caja_id'   => $this->resolver_caja_por_nombre(TestingFerreteriaSeeder::CAJA_EFECTIVO)->id,
            ]
        );

        // Guardas del escenario: si la venta no movió una caja o no tiene historial de compras, este
        // test mediría otra cosa y pasaría por casualidad.
        $this->assertGreaterThan(0, (int) $venta->caja_id, 'La venta de la escena tiene que haber movido una caja.');
        $this->assertGreaterThan(0, ArticlePurchase::where('sale_id', $venta->id)->count(), 'La venta de la escena tiene que tener historial de compras.');
        $this->assertGreaterThan(0, DB::table('movimiento_cajas')->where('sale_id', $venta->id)->count(), 'La venta de la escena tiene que tener movimientos de caja.');

        return $venta;
    }

    /**
     * Una venta a cuenta corriente del cliente, por el endpoint real (sin caja y con su débito).
     *
     * @param  \App\Models\Client  $cliente
     * @return \App\Models\Sale
     */
    protected function venta_a_cuenta_corriente($cliente)
    {
        // El fixture no precarga la cuenta corriente de los clientes: sin ella el POST de la venta
        // revienta al crear el débito.
        CreditAccountHelper::crear_credit_accounts('client', $cliente->id, $this->dueno()->id);

        $this->avanzar_reloj_de_ventas();

        $response = $this->postJson('api/sale', [
            'client_id'                  => $cliente->id,
            'address_id'                 => null,
            'save_current_acount'        => 1,
            'omitir_en_cuenta_corriente' => 0,
            'to_check'                   => 0,
            'discounts_in_services'      => 1,
            'surchages_in_services'      => 1,
            'employee_id'                => null,
            'sub_total'                  => self::MONTO,
            'total'                      => self::MONTO,
            'terminada'                  => 1,
            'seller_id'                  => null,
            'cantidad_cuotas'            => null,
            'cuota_descuento'            => 0,
            'cuota_recargo'              => 0,
            'caja_id'                    => null,
            'afip_tipo_comprobante_id'   => null,
            'descuento'                  => 0,
            'moneda_id'                  => 1,
            'discounts'                  => [],
            'surchages'                  => [],
            'items'                      => [$this->renglon()],
        ]);

        $venta_id = $this->extraer_id_de_respuesta($response, 'api/sale');

        $this->ventas_creadas_por_escenarios[] = $venta_id;

        $venta = Sale::find($venta_id);

        $this->assertNotNull(
            CurrentAcount::where('sale_id', $venta->id)->first(),
            'La venta a cuenta corriente de la escena tiene que haber dejado su débito.'
        );

        return $venta;
    }

    /**
     * Otro comercio (otro dueño), para los registros ajenos.
     *
     * @return \App\Models\User
     */
    protected function otro_dueno()
    {
        $otro = User::create([
            'name'     => 'Otro comercio cambiar cliente',
            'email'    => 'otro-cambiar-cliente-' . uniqid() . '@test.local',
            'password' => Hash::make('secret'),
        ]);

        return $otro;
    }

    // ---------------------------------------------------------------------
    // Lecturas crudas de la base
    // ---------------------------------------------------------------------

    /**
     * La fila cruda de `sales` (todas las columnas, tal cual está en la base).
     *
     * @param  int  $sale_id
     * @return array
     */
    protected function foto_de_la_venta($sale_id)
    {
        return (array) DB::table('sales')->where('id', $sale_id)->first();
    }

    /**
     * Todo lo que cuelga de una venta y que el cambio de cliente NO puede tocar: renglones, pivote del
     * cobro, movimientos de caja y filas de cuenta corriente.
     *
     * @param  int  $sale_id
     * @return array
     */
    protected function foto_de_lo_que_cuelga($sale_id)
    {
        return [
            'article_sale'   => DB::table('article_sale')->where('sale_id', $sale_id)->orderBy('id')->get()->map(function ($fila) {
                return (array) $fila;
            })->all(),
            'cobro'          => DB::table('current_acount_payment_method_sale')->where('sale_id', $sale_id)->orderBy('id')->get()->map(function ($fila) {
                return (array) $fila;
            })->all(),
            'movimiento_caja' => DB::table('movimiento_cajas')->where('sale_id', $sale_id)->orderBy('id')->get()->map(function ($fila) {
                return (array) $fila;
            })->all(),
            'current_acounts' => DB::table('current_acounts')->where('sale_id', $sale_id)->orderBy('id')->get()->map(function ($fila) {
                return (array) $fila;
            })->all(),
        ];
    }

    /**
     * El saldo de la cuenta corriente en pesos del cliente (0 si todavía no tiene cuenta).
     *
     * @param  \App\Models\Client  $cliente
     * @return float
     */
    protected function saldo_del_cliente($cliente)
    {
        $cuenta = CreditAccount::where('model_name', 'client')
                                ->where('model_id', $cliente->id)
                                ->where('moneda_id', 1)
                                ->first();

        return is_null($cuenta) ? 0.0 : round((float) $cuenta->saldo, 2);
    }

    /**
     * Los client_id del historial de compras de la venta (sin repetir, ordenados).
     *
     * @param  int  $sale_id
     * @return array
     */
    protected function clientes_del_historial($sale_id)
    {
        $ids = ArticlePurchase::where('sale_id', $sale_id)->pluck('client_id')->all();

        $ids = array_values(array_unique(array_map(function ($id) {
            return is_null($id) ? null : (int) $id;
        }, $ids), SORT_REGULAR));

        sort($ids);

        return $ids;
    }

    /**
     * Pega contra la ruta nueva.
     *
     * @param  int         $sale_id
     * @param  mixed|null  $client_id  null = sin la clave en el cuerpo.
     * @return \Illuminate\Testing\TestResponse
     */
    protected function cambiar_cliente($sale_id, $client_id = null)
    {
        $cuerpo = is_null($client_id) ? [] : ['client_id' => $client_id];

        return $this->putJson('api/sale/' . $sale_id . '/client', $cuerpo);
    }

    /**
     * Afirma un rechazo de la ruta: el status, el código `motivo`, la marca `cambio_de_cliente_rechazado`
     * y un mensaje en castellano; y que NADA cambió (la fila de `sales`, lo que cuelga de la venta y el
     * historial de compras, comparados con las fotos de antes).
     *
     * @param  \Illuminate\Testing\TestResponse  $response
     * @param  int     $status
     * @param  string  $motivo
     * @param  array   $foto_venta   La foto cruda de `sales` de antes.
     * @param  array   $foto_colgado La foto de lo que cuelga de la venta, de antes.
     * @param  array   $historial    Los client_id del historial, de antes.
     * @param  int     $sale_id
     * @return void
     */
    protected function assert_rechazo($response, $status, $motivo, $foto_venta, $foto_colgado, $historial, $sale_id)
    {
        $response->assertStatus($status);
        $response->assertJsonPath('motivo', $motivo);
        $response->assertJsonPath('cambio_de_cliente_rechazado', true);

        $this->assertNotEmpty((string) $response->json('message'), 'El rechazo tiene que traer un mensaje para leer.');

        $this->assertEquals($foto_venta, $this->foto_de_la_venta($sale_id), 'La venta rechazada no puede cambiar ni una columna.');
        $this->assertEquals($foto_colgado, $this->foto_de_lo_que_cuelga($sale_id), 'Lo que cuelga de la venta no puede cambiar.');
        $this->assertSame($historial, $this->clientes_del_historial($sale_id), 'El historial de compras no puede cambiar.');
    }

    /**
     * Saca las fotos de antes de una venta para pasarlas a assert_rechazo().
     *
     * @param  int  $sale_id
     * @return array  [foto_venta, foto_colgado, historial]
     */
    protected function fotos_de($sale_id)
    {
        return [
            $this->foto_de_la_venta($sale_id),
            $this->foto_de_lo_que_cuelga($sale_id),
            $this->clientes_del_historial($sale_id),
        ];
    }

    // ---------------------------------------------------------------------
    // CA1 — el caso 66040
    // ---------------------------------------------------------------------

    /**
     * 🔴 CA1: agregar un cliente a una venta cobrada en caja y sin cliente. Cambia el cliente, deja la
     * venta «de contado con cliente» (omitir = 1, aunque estuviera en 0) y no toca importes, caja,
     * renglones, cobro ni cuenta corriente.
     *
     * @test
     */
    public function agregar_cliente_a_venta_cobrada_en_caja_no_toca_caja_ni_importes()
    {
        $venta = $this->venta_cobrada(null);

        // La trampa medida: una venta de mostrador sin cliente puede estar guardada con omitir = 0
        // (sin cliente «es de contado»). Se fuerza para reproducirla.
        DB::table('sales')->where('id', $venta->id)->update(['omitir_en_cuenta_corriente' => 0]);

        $cliente_b = $this->cliente_b();

        $antes_venta = $this->foto_de_la_venta($venta->id);
        $antes_colgado = $this->foto_de_lo_que_cuelga($venta->id);
        $antes_caja = $this->saldos_de_caja(TestingFerreteriaSeeder::CAJA_EFECTIVO);
        $antes_saldo_b = $this->saldo_del_cliente($cliente_b);

        $this->assertNull($antes_venta['client_id'], 'Precondición: la venta no tiene cliente.');
        $this->assertSame([null], $this->clientes_del_historial($venta->id), 'Precondición: el historial de compras no tiene cliente.');

        $response = $this->cambiar_cliente($venta->id, $cliente_b->id);

        $response->assertStatus(200);
        $this->assertSame($cliente_b->id, (int) $response->json('model.client_id'));
        $this->assertSame($cliente_b->id, (int) $response->json('model.client.id'));

        // En la base: el cliente y la bandera de contado.
        $despues_venta = $this->foto_de_la_venta($venta->id);

        $this->assertSame($cliente_b->id, (int) $despues_venta['client_id']);
        $this->assertSame(1, (int) $despues_venta['omitir_en_cuenta_corriente'], 'Sin omitir = 1 la venta pasaría a leerse como venta a cuenta corriente.');

        // Todo lo demás de la fila queda idéntico (se ignoran las dos columnas que cambian a propósito
        // y la marca de modificación).
        foreach (['client_id', 'omitir_en_cuenta_corriente', 'updated_at'] as $columna) {
            unset($antes_venta[$columna], $despues_venta[$columna]);
        }

        $this->assertEquals($antes_venta, $despues_venta, 'Sólo cambian client_id y omitir_en_cuenta_corriente.');

        // Lo que cuelga de la venta, idéntico: renglones, cobro, movimientos de caja, sin cuenta corriente.
        $this->assertEquals($antes_colgado, $this->foto_de_lo_que_cuelga($venta->id));
        $this->assertSame(0, CurrentAcount::where('sale_id', $venta->id)->count(), 'Una venta de contado no deja deuda en la cuenta corriente.');

        // La caja y el saldo del cliente nuevo, iguales.
        $despues_caja = $this->saldos_de_caja(TestingFerreteriaSeeder::CAJA_EFECTIVO);

        $this->assertEqualsWithDelta($antes_caja['saldo_contable'], $despues_caja['saldo_contable'], self::DELTA);
        $this->assertEqualsWithDelta($antes_saldo_b, $this->saldo_del_cliente($cliente_b), self::DELTA);

        // El historial de compras del cliente acompaña a la venta.
        $this->assertSame([$cliente_b->id], $this->clientes_del_historial($venta->id));
    }

    /**
     * 🔴 CA1 (contraprueba): la regla general NO cambió. «Actualizar venta» sigue rechazando una venta que
     * ya movió una caja; lo único nuevo es el camino acotado del cliente.
     *
     * @test
     */
    public function la_edicion_completa_sigue_rechazando_la_venta_con_caja()
    {
        $venta = $this->venta_cobrada(null);

        $antes = $this->foto_de_la_venta($venta->id);

        $response = $this->putJson('api/sale/' . $venta->id, [
            'id'                               => $venta->id,
            'client_id'                        => $this->cliente_b()->id,
            'address_id'                       => null,
            'save_current_acount'              => 0,
            'omitir_en_cuenta_corriente'       => 1,
            'to_check'                         => 0,
            'checked'                          => 0,
            'confirmed'                        => 0,
            'current_acount_payment_method_id' => null,
            'discounts_in_services'            => 1,
            'surchages_in_services'            => 1,
            'employee_id'                      => null,
            'sub_total'                        => self::MONTO,
            'total'                            => self::MONTO,
            'terminada'                        => 1,
            'seller_id'                        => null,
            'cantidad_cuotas'                  => null,
            'cuota_descuento'                  => 0,
            'cuota_recargo'                    => 0,
            'caja_id'                          => null,
            'afip_tipo_comprobante_id'         => null,
            'descuento'                        => null,
            'items'                            => [],
            'discounts'                        => [],
            'surchages'                        => [],
        ]);

        $response->assertStatus(409);
        $this->assertStringContainsString('La venta ya movio una caja y no se puede modificar', (string) $response->getContent());
        $this->assertEquals($antes, $this->foto_de_la_venta($venta->id), 'El rechazo de la edición completa no toca la venta.');
    }

    // ---------------------------------------------------------------------
    // CA2 — cambiar de A a B
    // ---------------------------------------------------------------------

    /**
     * 🔴 CA2: cambiar de un cliente a otro en una venta de contado con cliente. El historial de compras
     * pasa al nuevo y los saldos de cuenta corriente de los dos y la caja quedan como estaban.
     *
     * @test
     */
    public function cambiar_de_a_a_b_mueve_el_historial_de_compras_y_no_los_saldos()
    {
        $cliente_a = $this->cliente_a();
        $cliente_b = $this->cliente_b();

        $venta = $this->venta_cobrada($cliente_a->id);

        $this->assertSame([$cliente_a->id], $this->clientes_del_historial($venta->id), 'Precondición: el historial es de A.');

        $antes_saldo_a = $this->saldo_del_cliente($cliente_a);
        $antes_saldo_b = $this->saldo_del_cliente($cliente_b);
        $antes_caja = $this->saldos_de_caja(TestingFerreteriaSeeder::CAJA_EFECTIVO);
        $antes_colgado = $this->foto_de_lo_que_cuelga($venta->id);

        $response = $this->cambiar_cliente($venta->id, $cliente_b->id);

        $response->assertStatus(200);
        $this->assertSame($cliente_b->id, (int) $response->json('model.client_id'));

        $despues = $this->foto_de_la_venta($venta->id);

        $this->assertSame($cliente_b->id, (int) $despues['client_id']);
        $this->assertSame(1, (int) $despues['omitir_en_cuenta_corriente']);

        // El historial pasó entero a B: ninguna fila quedó con A.
        $this->assertSame([$cliente_b->id], $this->clientes_del_historial($venta->id));
        $this->assertSame(0, ArticlePurchase::where('sale_id', $venta->id)->where('client_id', $cliente_a->id)->count());

        $this->assertEqualsWithDelta($antes_saldo_a, $this->saldo_del_cliente($cliente_a), self::DELTA);
        $this->assertEqualsWithDelta($antes_saldo_b, $this->saldo_del_cliente($cliente_b), self::DELTA);
        $this->assertEqualsWithDelta($antes_caja['saldo_contable'], $this->saldos_de_caja(TestingFerreteriaSeeder::CAJA_EFECTIVO)['saldo_contable'], self::DELTA);
        $this->assertEquals($antes_colgado, $this->foto_de_lo_que_cuelga($venta->id));
    }

    // ---------------------------------------------------------------------
    // CA3 — factura
    // ---------------------------------------------------------------------

    /**
     * Le cuelga a la venta un ticket de ARCA.
     *
     * @param  \App\Models\Sale  $venta
     * @param  string|null  $cae  El CAE (null = intento sin resolver).
     * @return \App\Models\AfipTicket
     */
    protected function facturar($venta, $cae)
    {
        return AfipTicket::create([
            'sale_id'            => $venta->id,
            'resultado'          => is_null($cae) ? null : 'A',
            'importe_total'      => $venta->total,
            'afip_fecha_emision' => date('Y-m-d'),
            'cbte_numero'        => (string) $venta->id,
            'cbte_letra'         => 'B',
            'cbte_tipo'          => 6,
            'cuit_negocio'       => '20000000000',
            'cae'                => $cae,
        ]);
    }

    /**
     * 🔴 CA3.a: una venta con comprobante emitido (CAE) no cambia de cliente: el comprobante ya salió a
     * nombre del anterior.
     *
     * @test
     */
    public function facturada_con_cae_se_rechaza()
    {
        $venta = $this->venta_cobrada(null);

        $this->facturar($venta, '12345678901234');

        list($foto_venta, $foto_colgado, $historial) = $this->fotos_de($venta->id);

        $response = $this->cambiar_cliente($venta->id, $this->cliente_b()->id);

        $this->assert_rechazo($response, 409, 'facturada', $foto_venta, $foto_colgado, $historial, $venta->id);
        $this->assertStringContainsString('facturada', (string) $response->json('message'));
    }

    /**
     * 🔴 CA3.b: un ticket SIN CAE también bloquea. Puede ser una respuesta de ARCA que todavía no llegó
     * (un timeout no prueba rechazo) y quedaría con el CUIT del cliente viejo. Mensaje propio.
     *
     * @test
     */
    public function ticket_sin_cae_se_rechaza()
    {
        $venta = $this->venta_cobrada(null);

        $this->facturar($venta, null);

        list($foto_venta, $foto_colgado, $historial) = $this->fotos_de($venta->id);

        $response = $this->cambiar_cliente($venta->id, $this->cliente_b()->id);

        $this->assert_rechazo($response, 409, 'factura_sin_resolver', $foto_venta, $foto_colgado, $historial, $venta->id);
    }

    // ---------------------------------------------------------------------
    // CA4 — cuenta corriente
    // ---------------------------------------------------------------------

    /**
     * 🔴 CA4: una venta a cuenta corriente (con su débito) no se cambia por este camino: la deuda es del
     * cliente. Ni el débito ni los saldos de los dos clientes se mueven.
     *
     * @test
     */
    public function a_cuenta_corriente_se_rechaza()
    {
        $cliente_cc = $this->resolver_cliente_por_nombre(TestingFerreteriaSeeder::CLIENTE_CC);
        $cliente_b = $this->cliente_b();

        $venta = $this->venta_a_cuenta_corriente($cliente_cc);

        list($foto_venta, $foto_colgado, $historial) = $this->fotos_de($venta->id);

        $saldo_cc = $this->saldo_del_cliente($cliente_cc);
        $saldo_b = $this->saldo_del_cliente($cliente_b);

        $response = $this->cambiar_cliente($venta->id, $cliente_b->id);

        $this->assert_rechazo($response, 409, 'cuenta_corriente', $foto_venta, $foto_colgado, $historial, $venta->id);

        $this->assertEqualsWithDelta($saldo_cc, $this->saldo_del_cliente($cliente_cc), self::DELTA);
        $this->assertEqualsWithDelta($saldo_b, $this->saldo_del_cliente($cliente_b), self::DELTA);
    }

    /**
     * 🔴 CA4 (variante defensiva): una venta de contado que tiene, aun así, una fila de cuenta corriente
     * con su `sale_id` (un dato raro que no hay que empeorar) también se rechaza.
     *
     * @test
     */
    public function con_movimiento_de_cuenta_corriente_se_rechaza()
    {
        $cliente_a = $this->cliente_a();

        $venta = $this->venta_cobrada($cliente_a->id);

        CurrentAcount::create([
            'detalle'   => 'Fila defensiva de la prueba',
            'debe'      => self::MONTO,
            'status'    => 'sin_pagar',
            'sale_id'   => $venta->id,
            'client_id' => $cliente_a->id,
            'user_id'   => $this->dueno()->id,
            'moneda_id' => 1,
        ]);

        list($foto_venta, $foto_colgado, $historial) = $this->fotos_de($venta->id);

        $response = $this->cambiar_cliente($venta->id, $this->cliente_b()->id);

        $this->assert_rechazo($response, 409, 'cuenta_corriente', $foto_venta, $foto_colgado, $historial, $venta->id);
    }

    // ---------------------------------------------------------------------
    // CA5 y CA6 — cerrada y consolidada
    // ---------------------------------------------------------------------

    /**
     * 🔴 CA5: una venta cerrada no se toca.
     *
     * @test
     */
    public function cerrada_se_rechaza()
    {
        $venta = $this->venta_cobrada(null);

        DB::table('sales')->where('id', $venta->id)->update(['is_cerrada' => 1]);

        list($foto_venta, $foto_colgado, $historial) = $this->fotos_de($venta->id);

        $response = $this->cambiar_cliente($venta->id, $this->cliente_b()->id);

        $this->assert_rechazo($response, 409, 'cerrada', $foto_venta, $foto_colgado, $historial, $venta->id);
    }

    /**
     * 🔴 CA6.a: la venta contenedora de una consolidación de facturación no cambia de cliente.
     *
     * @test
     */
    public function contenedora_consolidada_se_rechaza()
    {
        $venta = $this->venta_cobrada(null);

        DB::table('sales')->where('id', $venta->id)->update(['is_consolidacion_facturacion' => 1]);

        list($foto_venta, $foto_colgado, $historial) = $this->fotos_de($venta->id);

        $response = $this->cambiar_cliente($venta->id, $this->cliente_b()->id);

        $this->assert_rechazo($response, 409, 'consolidada', $foto_venta, $foto_colgado, $historial, $venta->id);
    }

    /**
     * 🔴 CA6.b: una venta incluida en una consolidación viva tampoco.
     *
     * @test
     */
    public function incluida_en_consolidacion_se_rechaza()
    {
        $venta = $this->venta_cobrada(null);

        $contenedora = Sale::create([
            'user_id'                      => $this->dueno()->id,
            'is_consolidacion_facturacion' => 1,
            'total'                        => self::MONTO,
        ]);

        DB::table('sales')->where('id', $venta->id)->update(['consolidacion_facturacion_id' => $contenedora->id]);

        list($foto_venta, $foto_colgado, $historial) = $this->fotos_de($venta->id);

        $response = $this->cambiar_cliente($venta->id, $this->cliente_b()->id);

        $this->assert_rechazo($response, 409, 'consolidada', $foto_venta, $foto_colgado, $historial, $venta->id);
    }

    // ---------------------------------------------------------------------
    // CA7 — cliente inválido y venta ajena
    // ---------------------------------------------------------------------

    /**
     * 🔴 CA7: sin cliente, inexistente, borrado, de otro dueño o el mismo que ya tiene → 422 y la venta
     * queda como estaba.
     *
     * @test
     */
    public function sin_cliente_inexistente_borrado_ajeno_o_mismo_se_rechaza_con_422()
    {
        $cliente_a = $this->cliente_a();

        $venta = $this->venta_cobrada($cliente_a->id);

        list($foto_venta, $foto_colgado, $historial) = $this->fotos_de($venta->id);

        // Sin client_id en el cuerpo.
        $this->assert_rechazo($this->cambiar_cliente($venta->id, null), 422, 'cliente_requerido', $foto_venta, $foto_colgado, $historial, $venta->id);

        // Un id que no existe.
        $maximo = (int) Client::withTrashed()->max('id');
        $this->assert_rechazo($this->cambiar_cliente($venta->id, $maximo + 1000), 422, 'cliente_inexistente', $foto_venta, $foto_colgado, $historial, $venta->id);

        // Un cliente borrado (el buscador no lo trae: no se puede elegir).
        $borrado = Client::create(['name' => 'Cliente borrado cambiar cliente', 'user_id' => $this->dueno()->id]);
        $borrado->delete();
        $this->assert_rechazo($this->cambiar_cliente($venta->id, $borrado->id), 422, 'cliente_inexistente', $foto_venta, $foto_colgado, $historial, $venta->id);

        // Un cliente de otro comercio.
        $ajeno = Client::create(['name' => 'Cliente ajeno cambiar cliente', 'user_id' => $this->otro_dueno()->id]);
        $this->assert_rechazo($this->cambiar_cliente($venta->id, $ajeno->id), 422, 'cliente_ajeno', $foto_venta, $foto_colgado, $historial, $venta->id);

        // El mismo cliente: no hay nada que cambiar.
        $this->assert_rechazo($this->cambiar_cliente($venta->id, $cliente_a->id), 422, 'mismo_cliente', $foto_venta, $foto_colgado, $historial, $venta->id);
    }

    /**
     * 🔴 CA7: una venta de otro comercio se responde 404, sin revelar que existe, y no se toca.
     *
     * @test
     */
    public function venta_de_otro_dueno_da_404()
    {
        $venta_ajena = Sale::create([
            'user_id'   => $this->otro_dueno()->id,
            'client_id' => null,
            'total'     => self::MONTO,
            'terminada' => 1,
        ]);

        $antes = $this->foto_de_la_venta($venta_ajena->id);

        $response = $this->cambiar_cliente($venta_ajena->id, $this->cliente_b()->id);

        $response->assertStatus(404);
        // El 404 es el de la VENTA (contrato: {message}), no el de una ruta que no existe.
        $this->assertSame('La venta no existe o ya fue eliminada.', $response->json('message'));
        $this->assertEquals($antes, $this->foto_de_la_venta($venta_ajena->id));

        // Y una venta que no existe, igual.
        $this->cambiar_cliente((int) Sale::withTrashed()->max('id') + 1000, $this->cliente_b()->id)->assertStatus(404);
    }

    // ---------------------------------------------------------------------
    // CA8 — otras guardas
    // ---------------------------------------------------------------------

    /**
     * 🔴 CA8: lo que guarda el cliente anterior por otro lado también frena el cambio: canje de puntos,
     * plan de pago, remitos emitidos y una venta sin cobro registrado. Cada uno con su motivo y sin
     * tocar nada.
     *
     * @test
     */
    public function canje_plan_remito_o_sin_cobro_se_rechazan()
    {
        $cliente_a = $this->cliente_a();
        $cliente_b = $this->cliente_b();

        // Canje de puntos: la venta gastó puntos del cliente que tiene.
        $con_canje = $this->venta_cobrada($cliente_a->id);
        DB::table('sales')->where('id', $con_canje->id)->update(['puntos_canjeados' => 50]);
        list($foto_venta, $foto_colgado, $historial) = $this->fotos_de($con_canje->id);
        $this->assert_rechazo($this->cambiar_cliente($con_canje->id, $cliente_b->id), 409, 'canje_de_puntos', $foto_venta, $foto_colgado, $historial, $con_canje->id);

        // Plan de pago: las cuotas están a nombre del cliente que tiene.
        $con_plan = $this->venta_cobrada($cliente_a->id);
        PaymentPlan::create([
            'sale_id'         => $con_plan->id,
            'client_id'       => $cliente_a->id,
            'cantidad_cuotas' => 3,
            'total_amount'    => self::MONTO,
            'start_date'      => date('Y-m-d'),
            'user_id'         => $this->dueno()->id,
        ]);
        list($foto_venta, $foto_colgado, $historial) = $this->fotos_de($con_plan->id);
        $this->assert_rechazo($this->cambiar_cliente($con_plan->id, $cliente_b->id), 409, 'plan_de_pago', $foto_venta, $foto_colgado, $historial, $con_plan->id);

        // Remito emitido: el papel ya salió con el cliente viejo.
        $con_remito = $this->venta_cobrada($cliente_a->id);
        DeliveryNote::create([
            'user_id'   => $this->dueno()->id,
            'num'       => (int) DeliveryNote::where('user_id', $this->dueno()->id)->max('num') + 1,
            'type'      => 'delivery',
            'sale_id'   => $con_remito->id,
            'client_id' => $cliente_a->id,
        ]);
        list($foto_venta, $foto_colgado, $historial) = $this->fotos_de($con_remito->id);
        $this->assert_rechazo($this->cambiar_cliente($con_remito->id, $cliente_b->id), 409, 'remitos', $foto_venta, $foto_colgado, $historial, $con_remito->id);

        // Sin cobro registrado: el cliente se cambia desde «Actualizar venta», no por este camino.
        $sin_cobro = $this->venta_cobrada($cliente_a->id);
        DB::table('current_acount_payment_method_sale')->where('sale_id', $sin_cobro->id)->delete();
        list($foto_venta, $foto_colgado, $historial) = $this->fotos_de($sin_cobro->id);
        $this->assert_rechazo($this->cambiar_cliente($sin_cobro->id, $cliente_b->id), 409, 'sin_cobro', $foto_venta, $foto_colgado, $historial, $sin_cobro->id);
    }
}
