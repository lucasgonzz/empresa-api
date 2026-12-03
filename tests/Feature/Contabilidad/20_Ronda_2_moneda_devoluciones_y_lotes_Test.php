<?php

namespace Tests\Feature\Contabilidad;

use App\Models\AfipTicket;
use App\Models\CreditAccount;
use App\Models\CurrentAcount;
use App\Models\ProviderOrder;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Contabilidad (b1), ronda 2 de revision: cuentas corrientes en dolares, cotizacion fijada por
 * documento, devoluciones sin cliente, costo con lotes (firma con signo y devolucion al lote),
 * purga de la bandeja, aislamiento entre dueños, saldos iniciales no editables y las tres
 * mediciones pedidas (IVA de facturas en dolares, medios de pago en dolares, descuento por medio de pago).
 *
 * IMPORTANTE (PHP 7.4): el codigo tiene que correr en PHP 7.4 (ver RESTRICCIONES.md de la mision).
 */
class Ronda_2_moneda_devoluciones_y_lotes_Test extends ContabilidadTestCase
{
    /**
     * Registra una cotizacion del dolar del dueño en una fecha (la que usa la contabilidad cuando el
     * documento no trae la suya).
     *
     * @param float $valor
     * @param string $fecha  'Y-m-d H:i:s'
     * @return void
     */
    protected function registrar_dolar($valor, $fecha)
    {
        DB::table('dolar_cotizacion_registros')->insert([
            'user_id'     => $this->usuario()->id,
            'origen'      => 'manual',
            'disparo'     => 'manual',
            'valor_dolar' => $valor,
            'created_at'  => $fecha,
            'updated_at'  => $fecha,
        ]);
    }

    /**
     * H1: venta u$s100 a 1000 a una cuenta corriente en dolares y cobro de u$s100 pagado con
     * $100.000 en pesos (fila en pesos con cotizado 100 y cotizacion 1000): Deudores cierra en 0 y la
     * caja recibe 100.000.
     *
     * @group contabilidad
     * @test
     */
    public function test_cobro_en_pesos_de_una_cuenta_en_dolares()
    {
        $this->activar_contabilidad();

        $caja = $this->crear_caja_abierta('Mostrador');
        $articulo = $this->articulo_con_costo('zz Articulo cuenta en dolares', 0);
        $cliente = $this->crear_cliente_cc('zz Cliente en dolares');

        $cuenta_usd = CreditAccount::create([
            'model_name' => 'client', 'model_id' => $cliente->id, 'moneda_id' => 2, 'user_id' => $this->usuario()->id, 'saldo' => 0,
        ]);

        $venta = $this->venta_a_cuenta_corriente($articulo, 1, 100, $cliente);

        DB::table('sales')->where('id', $venta->id)->update(['moneda_id' => 2, 'valor_dolar' => 1000]);
        DB::table('current_acounts')->where('sale_id', $venta->id)->update(['credit_account_id' => $cuenta_usd->id, 'moneda_id' => 2]);

        $cobro = CurrentAcount::create([
            'detalle' => 'Cobro', 'haber' => 100, 'status' => 'pago_from_client', 'client_id' => $cliente->id,
            'user_id' => $this->usuario()->id, 'credit_account_id' => $cuenta_usd->id, 'moneda_id' => 2,
        ]);

        DB::table('current_acount_current_acount_payment_method')->insert([
            'current_acount_id'                => $cobro->id,
            'current_acount_payment_method_id' => $this->metodo_de_pago('Efectivo')->id,
            'amount'                           => 100000,
            'amount_cotizado'                  => 100,
            'cotizacion'                       => 1000,
            'moneda_id'                        => 1,
            'caja_id'                          => $caja->id,
        ]);

        $this->procesar();

        $this->assertEqualsWithDelta(0, $this->delta('1.1.03'), self::DELTA, 'Deudores cierra en 0');
        $this->assertEqualsWithDelta(100000, $this->delta_por_nombre('Mostrador'), self::DELTA, 'La caja recibe lo que entro (pesos)');
    }

    /**
     * H2: una compra en dolares se asienta con la cotizacion a la fecha del documento y no cambia
     * cuando cambia `users.dollar`; sin ninguna cotizacion queda en Pendientes.
     *
     * @group contabilidad
     * @test
     */
    public function test_compra_en_dolares_no_depende_del_dolar_actual()
    {
        $this->activar_contabilidad();
        $proveedor = $this->crear_proveedor_cc('zz Proveedor en dolares');

        $this->registrar_dolar(1000, '2030-05-30 09:00:00');
        DB::table('users')->where('id', $this->usuario()->id)->update(['dollar' => 1000]);

        $compra = ProviderOrder::create([
            'user_id' => $this->usuario()->id, 'provider_id' => $proveedor->id, 'total' => 100, 'moneda_id' => 2,
            'generate_current_acount' => 1, 'num' => 99001,
        ]);

        $this->procesar();

        $this->assertEqualsWithDelta(100000, $this->delta('1.1.06.01'), self::DELTA, 'Mercaderias a la cotizacion de la fecha');
        $primero = $this->asientos_de('provider_orders', $compra->id)->pluck('hash')->all();

        // Cambia el dolar vigente: el asiento de la compra no se rehace.
        DB::table('users')->where('id', $this->usuario()->id)->update(['dollar' => 2000]);
        // Un registro de cotizacion se crea en el momento en que el usuario cambia el dolar: nunca con
        // fecha anterior a documentos ya cargados (por eso va despues de la compra, a las 11:00).
        $this->registrar_dolar(2000, '2030-06-01 11:00:00');
        $this->conciliar('2030-06-01');

        $this->assertEquals($primero, $this->asientos_de('provider_orders', $compra->id)->pluck('hash')->all());
        $this->assertCount(1, $this->asientos_de('provider_orders', $compra->id), 'Sin contraasientos por cambiar la cotizacion');
    }

    /**
     * H2: sin ninguna cotizacion registrada (y aunque users.dollar tenga valor) la compra en dolares queda
     * en Pendientes con el motivo.
     *
     * @group contabilidad
     * @test
     */
    public function test_compra_en_dolares_sin_cotizacion_queda_pendiente()
    {
        $this->activar_contabilidad();
        $proveedor = $this->crear_proveedor_cc('zz Proveedor sin cotizacion');

        DB::table('dolar_cotizacion_registros')->where('user_id', $this->usuario()->id)->delete();
        DB::table('users')->where('id', $this->usuario()->id)->update(['dollar' => 1500]);

        $compra = ProviderOrder::create([
            'user_id' => $this->usuario()->id, 'provider_id' => $proveedor->id, 'total' => 100, 'moneda_id' => 2,
            'generate_current_acount' => 1, 'num' => 99002,
        ]);

        $this->procesar();

        $this->assertCount(0, $this->asientos_de('provider_orders', $compra->id));

        $pendientes = $this->getJson('api/contabilidad/pendientes')->assertStatus(200)->json('models');
        $encontrado = false;

        foreach ($pendientes as $pendiente) {
            if ($pendiente['source_type'] === 'provider_orders' && (int) $pendiente['source_id'] === (int) $compra->id) {
                $encontrado = true;
                $this->assertStringContainsString('dólares', $pendiente['error']);
            }
        }

        $this->assertTrue($encontrado, 'La compra en dolares sin cotizacion aparece en Pendientes.');
    }

    /**
     * H3: una nota de credito sin cliente (devolucion de mostrador) genera su asiento y, facturada, el
     * comprobante no sube Ventas: queda neto de IVA como el reporte.
     *
     * @group contabilidad
     * @test
     */
    public function test_nota_de_credito_sin_cliente()
    {
        $this->activar_contabilidad();

        $nota = CurrentAcount::create([
            'detalle' => 'Nota de credito', 'haber' => 605, 'status' => 'nota_credito', 'client_id' => null,
            'user_id' => $this->usuario()->id, 'sale_id' => null,
        ]);

        $ticket = AfipTicket::create([
            'sale_id' => null, 'nota_credito_id' => $nota->id, 'resultado' => 'A', 'importe_iva' => 105, 'importe_total' => 605,
            'afip_fecha_emision' => '2030-06-01', 'cbte_numero' => (string) $nota->id, 'cbte_letra' => 'A', 'cbte_tipo' => 3,
            'cuit_negocio' => '20000000000', 'cae' => '00000000000000',
        ]);

        $this->procesar();

        $asientos = $this->activos_de('current_acounts', $nota->id);
        $this->assertCount(1, $asientos, 'La nota sin cliente tiene asiento.');
        $this->assert_balancea($asientos[0]->id);

        $this->assertCount(1, $this->activos_de('afip_tickets', $ticket->id));
        $this->assertEqualsWithDelta(500, $this->delta('4.1'), self::DELTA, 'Ventas neto de IVA (605 - 105) al debe');
        $this->assertEqualsWithDelta(105, $this->delta('2.1.03'), self::DELTA, 'IVA debito fiscal 105 al debe');
    }

    /**
     * Sembrado de una venta con lotes (a1): articulo con costo 600 y los lotes pedidos.
     *
     * @param string $nombre
     * @return \App\Models\Article
     */
    protected function articulo_con_lotes($nombre)
    {
        $this->activar_contabilidad();

        $extension = \App\Models\ExtencionEmpresa::where('slug', 'lotes_vencimientos')->first();

        if (is_null($extension)) {
            $extension = \App\Models\ExtencionEmpresa::forceCreate(['slug' => 'lotes_vencimientos', 'name' => 'Lotes y vencimientos']);
        }

        $this->usuario()->extencions()->syncWithoutDetaching([$extension->id]);

        $articulo = $this->crear_articulo($nombre, ['cost' => 600, 'stock' => 0]);

        $this->postJson('api/stock-movement', [
            'model_id' => $articulo->id, 'amount' => 10, 'to_address_id' => $this->sucursal()->id, 'concepto_stock_movement_name' => 'Creacion de deposito',
        ])->assertStatus(201);

        DB::table('articles')->where('id', $articulo->id)->update(['usa_lotes' => 1]);

        return $articulo->fresh();
    }

    /**
     * Siembra un lote con costo y saldo en la sucursal.
     *
     * @param \App\Models\Article $articulo
     * @param string $codigo
     * @param float $costo
     * @return int
     */
    protected function lote($articulo, $codigo, $costo)
    {
        $ahora = Carbon::now();

        $lote_id = DB::table('article_lots')->insertGetId([
            'user_id' => $this->usuario()->id, 'article_id' => $articulo->id, 'code' => $codigo, 'cost' => $costo,
            'is_unidentified' => 0, 'created_at' => $ahora, 'updated_at' => $ahora,
        ]);

        DB::table('article_lot_address')->insert([
            'article_lot_id' => $lote_id, 'address_id' => $this->sucursal()->id, 'amount' => 10, 'created_at' => $ahora, 'updated_at' => $ahora,
        ]);

        return $lote_id;
    }

    /**
     * H4(b): vender 2 u de un lote de costo 500 (articulo 600) y devolver 1 por Devoluciones: el
     * costo neto es 500 (la devolucion vuelve al costo del lote, no al del renglon).
     *
     * @group contabilidad
     * @test
     */
    public function test_devolucion_vuelve_al_costo_del_lote()
    {
        $articulo = $this->articulo_con_lotes('zz Articulo devolucion de lote');
        $this->lote($articulo, 'L1', 500);

        $venta = $this->venta_a_cuenta_corriente($articulo, 2, 1000);
        $this->devolver_unidades($venta, $articulo, 2, 1, 1000);

        $this->procesar();

        $this->assertEqualsWithDelta(500, $this->delta('5.1'), self::DELTA, 'Costo de ventas neto: 2 x 500 - 1 x 500');
        $this->assertEqualsWithDelta(-500, $this->delta('1.1.06.01'), self::DELTA, 'Mercaderias neta');
    }

    /**
     * H4(a): la firma de lotes se suma CON SIGNO. Lote 1 (costo 500) y lote 2 (costo 700): salen 1 u de
     * cada uno y la edicion devuelve la del lote 2: queda 1 u consumida del lote 1, costo 500.
     *
     * @group contabilidad
     * @test
     */
    public function test_firma_de_lotes_con_signo()
    {
        $articulo = $this->articulo_con_lotes('zz Articulo firma con signo');
        $lote_1 = $this->lote($articulo, 'L1', 500);
        $lote_2 = $this->lote($articulo, 'L2', 700);

        $venta = $this->venta_a_cuenta_corriente($articulo, 1, 1000);

        // Reemplaza lo que la venta consumio por la firma de la historia descripta.
        $movimientos = DB::table('stock_movements')->where('sale_id', $venta->id)->pluck('id')->all();
        DB::table('stock_movement_lots')->whereIn('stock_movement_id', $movimientos)->delete();

        $movimiento = (int) $movimientos[0];
        $ahora = Carbon::now();

        foreach ([[$lote_1, -1], [$lote_2, -1], [$lote_2, 1]] as $parte) {
            DB::table('stock_movement_lots')->insert([
                'stock_movement_id' => $movimiento, 'article_lot_id' => $parte[0], 'address_id' => $this->sucursal()->id,
                'amount' => $parte[1], 'created_at' => $ahora, 'updated_at' => $ahora,
            ]);
        }

        $this->procesar();

        $this->assertEqualsWithDelta(500, $this->delta('5.1'), self::DELTA, 'Costo de ventas con la firma neta (500, no el promedio)');
    }

    /**
     * H5: la conciliacion purga los eventos procesados sin error de hace mas de la retencion y deja los
     * recientes y los que tienen error.
     *
     * @group contabilidad
     * @test
     */
    public function test_la_conciliacion_purga_eventos_viejos()
    {
        $this->activar_contabilidad();

        $viejo = Carbon::now()->subDays(30)->format('Y-m-d H:i:s');
        $reciente = Carbon::now()->subDay()->format('Y-m-d H:i:s');

        $fila = ['user_id' => $this->usuario()->id, 'source_type' => 'sales', 'reason' => 'reconcile', 'attempts' => 0, 'created_at' => $viejo, 'updated_at' => $viejo];

        $id_viejo = DB::table('accounting_events')->insertGetId(array_merge($fila, ['source_id' => 900001, 'processed_at' => $viejo]));
        $id_reciente = DB::table('accounting_events')->insertGetId(array_merge($fila, ['source_id' => 900002, 'processed_at' => $reciente]));
        $id_error = DB::table('accounting_events')->insertGetId(array_merge($fila, ['source_id' => 900003, 'processed_at' => $viejo, 'error' => 'Un error']));

        $this->conciliar('2030-06-01');

        $this->assertEquals(0, DB::table('accounting_events')->where('id', $id_viejo)->count(), 'El procesado viejo se purga.');
        $this->assertEquals(1, DB::table('accounting_events')->where('id', $id_reciente)->count(), 'El reciente queda.');
        $this->assertEquals(1, DB::table('accounting_events')->where('id', $id_error)->count(), 'El que tiene error queda.');
    }

    /**
     * H6: los controladores de contabilidad no tocan la base ni validan reglas de negocio: eso vive en
     * los helpers.
     *
     * @group contabilidad
     * @test
     */
    public function test_los_controladores_no_tienen_logica_de_negocio()
    {
        foreach (['AccountingAccountController', 'AccountingSettingController', 'AccountingReportController', 'JournalEntryController'] as $nombre) {

            $codigo = file_get_contents(base_path('app/Http/Controllers/'.$nombre.'.php'));

            $this->assertStringNotContainsString('DB::', $codigo, $nombre.' no consulta la base directamente.');
            $this->assertStringNotContainsString('->where(', $codigo, $nombre.' no arma consultas.');
        }
    }

    /**
     * H7: un evento sin dueño o de otro dueño no aparece en los pendientes de este dueño.
     *
     * @group contabilidad
     * @test
     */
    public function test_pendientes_no_mezclan_duenios()
    {
        $this->activar_contabilidad();

        $otro = User::create([
            'name' => 'Otro dueño', 'company_name' => 'Otro', 'email' => 'otro-'.uniqid().'@test.local', 'password' => bcrypt('x'),
        ]);

        $ahora = Carbon::now()->format('Y-m-d H:i:s');
        $base = ['source_type' => 'sales', 'reason' => 'updated', 'attempts' => 1, 'error' => 'Error ajeno', 'created_at' => $ahora, 'updated_at' => $ahora];

        DB::table('accounting_events')->insert(array_merge($base, ['user_id' => $otro->id, 'source_id' => 910001]));
        DB::table('accounting_events')->insert(array_merge($base, ['user_id' => null, 'source_id' => 910002]));
        DB::table('accounting_events')->insert(array_merge($base, ['user_id' => $this->usuario()->id, 'source_id' => 910003]));

        $ids = [];

        foreach ($this->getJson('api/contabilidad/pendientes')->assertStatus(200)->json('models') as $pendiente) {
            $ids[] = (int) $pendiente['source_id'];
        }

        $this->assertContains(910003, $ids, 'Los propios se ven.');
        $this->assertNotContains(910001, $ids, 'Los de otro dueño no.');
        $this->assertNotContains(910002, $ids, 'Los que no tienen dueño tampoco.');
    }

    /**
     * H8: el asiento de saldos iniciales no se edita ni se borra como un manual.
     *
     * @group contabilidad
     * @test
     */
    public function test_saldos_iniciales_no_son_un_manual()
    {
        $this->activar_contabilidad();

        // El fixture tiene saldos que asentar, asi que el asiento de apertura existe.
        $apertura = DB::table('journal_entries')->where('user_id', $this->usuario()->id)->where('description', 'Saldos iniciales')->first();

        $this->assertNotNull($apertura, 'Precondicion: hay asiento de saldos iniciales.');
        $this->assertEquals(0, (int) $apertura->is_manual, 'Los saldos iniciales se marcan como generados.');

        $this->deleteJson('api/contabilidad/asientos/'.$apertura->id)->assertStatus(422);
        $this->assertEquals(1, DB::table('journal_entries')->where('id', $apertura->id)->count());
    }

    /**
     * Medicion (a): el IVA de una factura de una venta en dolares ya esta en PESOS en `afip_tickets` (la
     * emision informa MonId PES con MonCotiz 1 y el calculador convierte antes), asi que se asienta tal
     * cual, sin volver a multiplicar por la cotizacion, y coincide con el IVA debito del reporte.
     *
     * @group contabilidad
     * @test
     */
    public function test_iva_de_factura_en_dolares()
    {
        $this->activar_contabilidad();

        $articulo = $this->articulo_con_costo('zz Articulo factura en dolares', 0);
        $venta = $this->venta_a_cuenta_corriente($articulo, 1, 121);

        DB::table('sales')->where('id', $venta->id)->update(['moneda_id' => 2, 'valor_dolar' => 1000]);

        // u$s21 de IVA = $21.000, como lo guarda la emision real.
        $this->facturar_venta($venta, 21000);

        $this->procesar();

        $this->assertEqualsWithDelta(-21000, $this->delta('2.1.03'), self::DELTA, 'IVA debito fiscal 21.000');
        $this->assertEqualsWithDelta(
            \App\Http\Controllers\Helpers\contabilidad\ContabilidadRepository::iva_debito($this->usuario()->id, self::DESDE, self::HASTA),
            -$this->delta('2.1.03'),
            self::DELTA,
            'El IVA debito asentado coincide con el del reporte'
        );
        $this->assertEqualsWithDelta(-100000, $this->delta('4.1'), self::DELTA, 'Ventas: 121.000 - 21.000');
    }

    /**
     * Medicion (b): venta de contado en dolares con una fila en dolares y otra en pesos: cada una se pasa
     * a pesos una sola vez.
     *
     * @group contabilidad
     * @test
     */
    public function test_medios_de_pago_en_dolares_se_convierten_una_vez()
    {
        $this->activar_contabilidad();

        $caja = $this->crear_caja_abierta('Mostrador');
        $articulo = $this->articulo_con_costo('zz Articulo contado en dolares', 0);
        $venta = $this->venta_de_contado($articulo, 1, 100, $caja);

        DB::table('sales')->where('id', $venta->id)->update(['moneda_id' => 2, 'valor_dolar' => 1000]);
        DB::table('current_acount_payment_method_sale')->where('sale_id', $venta->id)->delete();

        $efectivo = $this->metodo_de_pago('Efectivo')->id;

        // u$s50 en dolares y $50.000 en pesos.
        DB::table('current_acount_payment_method_sale')->insert([
            ['current_acount_payment_method_id' => $efectivo, 'sale_id' => $venta->id, 'amount' => 50, 'moneda_id' => 2, 'cotizacion' => 1000, 'amount_cotizado' => 50000, 'caja_id' => $caja->id],
            ['current_acount_payment_method_id' => $efectivo, 'sale_id' => $venta->id, 'amount' => 50000, 'moneda_id' => 1, 'cotizacion' => 1000, 'amount_cotizado' => 50, 'caja_id' => $caja->id],
        ]);

        // Dispara el evento de la venta con un cambio relevante.
        DB::table('sales')->where('id', $venta->id)->update(['updated_at' => Carbon::now()]);
        $this->conciliar('2030-06-01');

        $this->assertEqualsWithDelta(100000, $this->delta_por_nombre('Mostrador'), self::DELTA, 'La caja suma 100.000 pesos');
        $this->assertEqualsWithDelta(-100000, $this->delta('4.1'), self::DELTA, 'Ventas 100.000');
    }

    /**
     * Medicion (c): venta de contado con un descuento por medio de pago: el pivote guarda total + descuento,
     * pero Ventas tiene que cuadrar con `sales.total` (el excedente va a clasificar).
     *
     * @group contabilidad
     * @test
     */
    public function test_ventas_cuadra_con_el_total_aunque_el_pivote_difiera()
    {
        $this->activar_contabilidad();

        $caja = $this->crear_caja_abierta('Mostrador');
        $articulo = $this->articulo_con_costo('zz Articulo descuento por medio', 0);
        $venta = $this->venta_de_contado($articulo, 1, 1000, $caja);

        DB::table('current_acount_payment_method_sale')->where('sale_id', $venta->id)->update(['amount' => 1100, 'discount_amount' => 100]);
        DB::table('sales')->where('id', $venta->id)->update(['updated_at' => Carbon::now()]);
        $this->conciliar('2030-06-01');

        $this->assertEqualsWithDelta(-1000, $this->delta('4.1'), self::DELTA, 'Ventas = sales.total');

        $asientos = $this->activos_de('sales', $venta->id);
        $this->assertCount(1, $asientos);
        $this->assert_balancea($asientos[0]->id);
    }
}
