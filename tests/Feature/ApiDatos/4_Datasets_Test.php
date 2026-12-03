<?php

namespace Tests\Feature\ApiDatos;

use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Acceso a datos para tableros externos (mision api-datos-tableros, f2) - CA11: los VALORES de los datasets.
 *
 * Cada test arma un caso chico y exacto y lo mide por el endpoint con una clave real, leyendo el JSON. Lo que
 * protege: que el importe de un renglon sea cantidad x precio x (1 - descuento) y no otra cuenta; que el stock sea
 * una fila por articulo y deposito (y una sola fila para el que no tiene depositos); que los dias para vencer se
 * cuenten contra HOY; que un movimiento provisorio de cuenta corriente NO aparezca; que los saldos digan cliente o
 * proveedor; que la tesoreria diga caja y concepto; que los asientos salgan del GENERADOR REAL de contabilidad (no
 * de filas armadas a mano) y balanceen; que la produccion y las compras traigan lote y costos; y que un registro
 * borrado o de otro dueño no entre.
 *
 * Los numeros salen como numero JSON (no como texto): un tablero que recibe "270.00" como texto no puede sumarlo.
 *
 * IMPORTANTE (PHP 7.4): el codigo tiene que correr en PHP 7.4 (ver RESTRICCIONES.md de la mision).
 */
class Datasets_Test extends ApiDatosTestCase
{
    /**
     * Verifica que un valor del JSON sea un NUMERO (no texto) y que valga lo esperado con la tolerancia dada.
     *
     * @param float|int $esperado
     * @param mixed $real
     * @param string $contexto
     * @param float $delta
     * @return void
     */
    protected function assertNumero($esperado, $real, $contexto, $delta = 0.0051)
    {
        $this->assertTrue(is_int($real) || is_float($real), $contexto . ': tiene que salir como numero JSON y salio ' . gettype($real) . ' (' . json_encode($real) . ').');
        $this->assertEqualsWithDelta((float) $esperado, (float) $real, $delta, $contexto);
    }

    /**
     * Las filas de un dataset indexadas por una columna.
     *
     * @param array $filas
     * @param string $columna
     * @return array
     */
    protected function indexar_por($filas, $columna)
    {
        $indexadas = [];

        foreach ($filas as $fila) {
            $indexadas[(string) $fila[$columna]] = $fila;
        }

        return $indexadas;
    }

    /**
     * CA11: venta con un articulo (3 x 100 con 10 % y costo 60), un servicio (1 x 500), un combo (2 x 150) y una
     * promocion (2 x 80) -> importes 270.00, 500.00, 300.00 y 160.00, tipos, ids, codigo y costo del articulo.
     * Una venta borrada no aparece.
     *
     * @group api_datos
     * @test
     */
    public function test_ventas_renglones_importes()
    {
        $clave = $this->crear_clave($this->dueno_a, ['ventas_renglones'])['clave'];

        $cliente = $this->nuevo_cliente($this->dueno_a, 'Cliente de la venta');
        $articulo = $this->nuevo_articulo($this->dueno_a, 'Articulo A', ['bar_code' => 'ART-A-001', 'cost' => 60]);

        $venta = $this->nueva_venta($this->dueno_a, '2026-11-10 12:00:00', ['client_id' => $cliente]);

        $pivote_articulo = $this->renglon_de_articulo($venta, $articulo, 3, 100, ['discount' => 10, 'cost' => 60, 'returned_amount' => 1, 'name' => 'Articulo A']);

        $servicio = (int) DB::table('services')->insertGetId(['name' => 'Servicio S', 'price' => 500, 'user_id' => $this->dueno_a->id, 'created_at' => $this->ahora(), 'updated_at' => $this->ahora()]);
        $pivote_servicio = (int) DB::table('sale_service')->insertGetId(['sale_id' => $venta, 'service_id' => $servicio, 'price' => 500, 'amount' => 1]);

        $combo = (int) DB::table('combos')->insertGetId(['name' => 'Combo C', 'num' => 1, 'price' => 150, 'user_id' => $this->dueno_a->id, 'created_at' => $this->ahora(), 'updated_at' => $this->ahora()]);
        $pivote_combo = (int) DB::table('combo_sale')->insertGetId(['sale_id' => $venta, 'combo_id' => $combo, 'price' => 150, 'amount' => 2, 'created_at' => $this->ahora(), 'updated_at' => $this->ahora()]);

        $promocion = (int) DB::table('promocion_vinotecas')->insertGetId(['name' => 'Promo P', 'user_id' => $this->dueno_a->id, 'created_at' => $this->ahora(), 'updated_at' => $this->ahora()]);
        $pivote_promocion = (int) DB::table('promocion_vinoteca_sale')->insertGetId(['sale_id' => $venta, 'promocion_vinoteca_id' => $promocion, 'price' => 80, 'amount' => 2, 'created_at' => $this->ahora(), 'updated_at' => $this->ahora()]);

        /* Una venta borrada con un renglon: no aparece. */
        $borrada = $this->nueva_venta($this->dueno_a, '2026-11-11 12:00:00', ['deleted_at' => '2026-11-12 08:00:00']);
        $this->renglon_de_articulo($borrada, $articulo, 99, 99);

        $r = $this->datos('ventas_renglones', [], $clave);

        $r->assertStatus(200);

        $por_tipo = $this->indexar_por($r->json('filas'), 'tipo');

        $this->assertCount(4, $r->json('filas'), 'Un renglon por articulo, servicio, combo y promocion; ninguno de la venta borrada.');
        $this->assertEqualsCanonicalizing(['articulo', 'servicio', 'combo', 'promocion'], array_keys($por_tipo));

        $articulo_fila = $por_tipo['articulo'];

        $this->assertSame('articulo-' . $pivote_articulo, $articulo_fila['renglon_id']);
        $this->assertSame($venta, (int) $articulo_fila['venta_id']);
        $this->assertSame($cliente, (int) $articulo_fila['cliente_id']);
        $this->assertSame($articulo, (int) $articulo_fila['item_id']);
        $this->assertSame('ART-A-001', $articulo_fila['codigo']);
        $this->assertSame('Articulo A', $articulo_fila['nombre']);
        $this->assertSame('2026-11-10 12:00:00', $articulo_fila['fecha']);
        $this->assertNumero(3, $articulo_fila['cantidad'], 'cantidad del articulo');
        $this->assertNumero(1, $articulo_fila['devuelto'], 'devuelto del articulo');
        $this->assertNumero(100, $articulo_fila['precio_unitario'], 'precio del articulo');
        $this->assertNumero(10, $articulo_fila['descuento_porcentaje'], 'descuento del articulo');
        $this->assertNumero(60, $articulo_fila['costo_unitario'], 'costo del articulo');
        $this->assertNumero(270.00, $articulo_fila['importe'], 'importe del articulo = 3 x 100 x 0,90');

        $servicio_fila = $por_tipo['servicio'];

        $this->assertSame('servicio-' . $pivote_servicio, $servicio_fila['renglon_id']);
        $this->assertSame($servicio, (int) $servicio_fila['item_id']);
        $this->assertSame('Servicio S', $servicio_fila['nombre']);
        $this->assertNull($servicio_fila['codigo'], 'Un servicio no tiene codigo.');
        $this->assertNumero(500.00, $servicio_fila['importe'], 'importe del servicio');
        $this->assertNumero(0, $servicio_fila['descuento_porcentaje'], 'sin descuento = 0');
        $this->assertNumero(0, $servicio_fila['devuelto'], 'sin devoluciones = 0');

        $combo_fila = $por_tipo['combo'];

        $this->assertSame('combo-' . $pivote_combo, $combo_fila['renglon_id']);
        $this->assertSame($combo, (int) $combo_fila['item_id']);
        $this->assertSame('Combo C', $combo_fila['nombre']);
        $this->assertNull($combo_fila['codigo']);
        $this->assertNumero(2, $combo_fila['cantidad'], 'cantidad del combo');
        $this->assertNumero(300.00, $combo_fila['importe'], 'importe del combo = 2 x 150');
        $this->assertNumero(0, $combo_fila['devuelto'], 'la tabla de combos no tiene devoluciones: 0');

        $promocion_fila = $por_tipo['promocion'];

        $this->assertSame('promocion-' . $pivote_promocion, $promocion_fila['renglon_id']);
        $this->assertSame($promocion, (int) $promocion_fila['item_id']);
        $this->assertSame('Promo P', $promocion_fila['nombre']);
        $this->assertNumero(160.00, $promocion_fila['importe'], 'importe de la promocion = 2 x 80');

        /* El cliente se repite en los cuatro renglones: pertenecen a la misma venta. */
        $this->assertSame([(string) $cliente], $this->valores_de($r->json('filas'), 'cliente_id'));
        $this->assertSame([(string) $venta], $this->valores_de($r->json('filas'), 'venta_id'));
    }

    /**
     * CA11: la cabecera de la venta (dataset `ventas`): cliente, totales, moneda, cotizacion y el comprobante de
     * ARCA (el ULTIMO no nota de credito). Una venta sin comprobante lo trae en null y una borrada no sale.
     *
     * @group api_datos
     * @test
     */
    public function test_ventas_cabecera_y_comprobante()
    {
        $clave = $this->crear_clave($this->dueno_a, ['ventas'])['clave'];

        $cliente = $this->nuevo_cliente($this->dueno_a, 'Cliente con CUIT', '20-12345678-9');

        $venta = $this->nueva_venta($this->dueno_a, '2026-11-10 12:30:00', [
            'client_id'       => $cliente,
            'num'             => 77,
            'employee_id'     => 7,
            'seller_id'       => 8,
            'moneda_id'       => 2,
            'valor_dolar'     => 1050.5,
            'sub_total'       => 1000,
            'descuento'       => 5,
            'total'           => 1210,
            'total_cost'      => 600,
            'ganancia'        => 400,
            'total_facturado' => 1210,
            'terminada'       => 1,
        ]);

        /* Tres comprobantes de la venta: uno viejo, el ultimo y una nota de credito posterior (se ignora). */
        $ticket_viejo = (int) DB::table('afip_tickets')->insertGetId(['sale_id' => $venta, 'cbte_letra' => 'B', 'punto_venta' => 3, 'cbte_numero' => 10, 'created_at' => $this->ahora(), 'updated_at' => $this->ahora()]);
        $ticket_ultimo = (int) DB::table('afip_tickets')->insertGetId(['sale_id' => $venta, 'cbte_letra' => 'A', 'punto_venta' => 5, 'cbte_numero' => 1234, 'created_at' => $this->ahora(), 'updated_at' => $this->ahora()]);
        DB::table('afip_tickets')->insert(['sale_id' => $venta, 'cbte_letra' => 'C', 'punto_venta' => 5, 'cbte_numero' => 99, 'nota_credito_id' => $ticket_ultimo, 'created_at' => $this->ahora(), 'updated_at' => $this->ahora()]);

        $this->assertGreaterThan($ticket_viejo, $ticket_ultimo);

        /* Una venta sin comprobante y una borrada. */
        $sin_comprobante = $this->nueva_venta($this->dueno_a, '2026-11-11 09:00:00', ['num' => 78]);
        $this->nueva_venta($this->dueno_a, '2026-11-12 09:00:00', ['num' => 79, 'deleted_at' => '2026-11-13 09:00:00']);

        $r = $this->datos('ventas', [], $clave);

        $r->assertStatus(200);

        $filas = $this->indexar_por($r->json('filas'), 'venta_id');

        $this->assertCount(2, $filas, 'La venta borrada no sale.');

        $f = $filas[(string) $venta];

        $this->assertSame(77, (int) $f['numero']);
        $this->assertSame('2026-11-10 12:30:00', $f['fecha']);
        $this->assertSame($cliente, (int) $f['cliente_id']);
        $this->assertSame('Cliente con CUIT', $f['cliente']);
        $this->assertSame('20-12345678-9', $f['cliente_cuit']);
        $this->assertSame(7, (int) $f['empleado_id']);
        $this->assertSame(8, (int) $f['vendedor_id']);
        $this->assertSame(2, (int) $f['moneda_id']);
        $this->assertNumero(1050.5, $f['cotizacion_dolar'], 'cotizacion_dolar');
        $this->assertNumero(1000, $f['subtotal'], 'subtotal');
        $this->assertNumero(5, $f['descuento_porcentaje'], 'descuento_porcentaje');
        $this->assertNumero(1210, $f['total'], 'total');
        $this->assertNumero(600, $f['costo_total'], 'costo_total');
        $this->assertNumero(400, $f['ganancia'], 'ganancia');
        $this->assertNumero(1210, $f['total_facturado'], 'total_facturado');
        $this->assertEquals(1, $f['terminada'], 'terminada es 0/1.');

        $this->assertSame('A', $f['comprobante_letra'], 'El comprobante es el ultimo que no es nota de credito.');
        $this->assertSame(5, (int) $f['punto_venta']);
        $this->assertSame('1234', (string) $f['comprobante_numero']);

        $g = $filas[(string) $sin_comprobante];

        $this->assertNull($g['comprobante_letra']);
        $this->assertNull($g['punto_venta']);
        $this->assertNull($g['comprobante_numero']);
        $this->assertNull($g['cliente_id'], 'Una venta sin cliente (consumidor final) trae cliente_id null.');
        $this->assertNull($g['cliente']);
    }

    /**
     * CA11: articulo de costo 100 con 5 en el deposito 1 y 7 en el 2 -> dos filas con valorizado 500.00 y 700.00;
     * el articulo sin filas de deposito sale en UNA fila con deposito null y cantidad = `articles.stock`; el articulo
     * borrado y el de otro dueño no entran.
     *
     * @group api_datos
     * @test
     */
    public function test_stock_por_deposito()
    {
        $clave = $this->crear_clave($this->dueno_a, ['stock'])['clave'];

        $deposito_1 = $this->nuevo_deposito($this->dueno_a, 'Deposito Central');
        $deposito_2 = $this->nuevo_deposito($this->dueno_a, 'Deposito Norte');

        $articulo = $this->nuevo_articulo($this->dueno_a, 'Articulo en dos depositos', ['bar_code' => 'STK-001', 'cost' => 100, 'final_price' => 180, 'stock' => 12]);

        DB::table('address_article')->insert([
            ['article_id' => $articulo, 'address_id' => $deposito_1, 'amount' => 5, 'stock_min' => 2, 'stock_max' => 20, 'created_at' => $this->ahora(), 'updated_at' => $this->ahora()],
            ['article_id' => $articulo, 'address_id' => $deposito_2, 'amount' => 7, 'stock_min' => null, 'stock_max' => null, 'created_at' => $this->ahora(), 'updated_at' => $this->ahora()],
        ]);

        $sin_depositos = $this->nuevo_articulo($this->dueno_a, 'Articulo sin depositos', ['cost' => 10, 'stock' => 9]);

        $borrado = $this->nuevo_articulo($this->dueno_a, 'Articulo borrado', ['stock' => 50, 'deleted_at' => '2026-11-01 10:00:00']);
        $ajeno = $this->nuevo_articulo($this->dueno_b, 'Articulo de B', ['stock' => 50]);

        $r = $this->datos('stock', [], $clave);

        $r->assertStatus(200);

        $this->assertNull($r->json('filtro_fecha'));

        $filas = $this->indexar_por($r->json('filas'), 'fila_id');

        $this->assertCount(3, $filas, 'Dos filas del articulo con depositos y una del que no tiene.');
        $this->assertEqualsCanonicalizing([
            $articulo . '-' . $deposito_1,
            $articulo . '-' . $deposito_2,
            $sin_depositos . '-0',
        ], array_keys($filas));

        $a = $filas[$articulo . '-' . $deposito_1];

        $this->assertSame($articulo, (int) $a['articulo_id']);
        $this->assertSame('STK-001', $a['codigo']);
        $this->assertSame('Articulo en dos depositos', $a['nombre']);
        $this->assertSame($deposito_1, (int) $a['deposito_id']);
        $this->assertSame('Deposito Central', $a['deposito']);
        $this->assertNumero(5, $a['cantidad'], 'cantidad en el deposito 1');
        $this->assertNumero(2, $a['stock_minimo'], 'stock_minimo');
        $this->assertNumero(20, $a['stock_maximo'], 'stock_maximo');
        $this->assertNumero(100, $a['costo'], 'costo');
        $this->assertNumero(180, $a['precio_final'], 'precio_final');
        $this->assertNumero(500.00, $a['valorizado_costo'], 'valorizado = 5 x 100');

        $b = $filas[$articulo . '-' . $deposito_2];

        $this->assertSame('Deposito Norte', $b['deposito']);
        $this->assertNumero(7, $b['cantidad'], 'cantidad en el deposito 2');
        $this->assertNumero(700.00, $b['valorizado_costo'], 'valorizado = 7 x 100');

        $c = $filas[$sin_depositos . '-0'];

        $this->assertNull($c['deposito_id'], 'Sin depositos: deposito_id null.');
        $this->assertNull($c['deposito']);
        $this->assertNumero(9, $c['cantidad'], 'cantidad = articles.stock');
        $this->assertNumero(90.00, $c['valorizado_costo'], 'valorizado = 9 x 10');

        $this->assertNotContains((string) $borrado, $this->valores_de($r->json('filas'), 'articulo_id'), 'El articulo borrado no sale.');
        $this->assertNotContains((string) $ajeno, $this->valores_de($r->json('filas'), 'articulo_id'), 'El articulo de B no sale.');
    }

    /**
     * CA11: lote que vence dentro de 10 dias con 8 unidades -> dias_para_vencer 10 y cantidad 8; un lote sin
     * vencimiento tiene dias null; uno vencido, negativo; una fila por deposito del lote; el filtro de fechas va por
     * el vencimiento.
     *
     * @group api_datos
     * @test
     */
    public function test_lotes_dias_para_vencer()
    {
        $this->dar_extension($this->dueno_a, self::SLUG_LOTES);

        $clave = $this->crear_clave($this->dueno_a, ['lotes'])['clave'];

        $proveedor = $this->nuevo_proveedor($this->dueno_a, 'Proveedor de lotes');
        $deposito = $this->nuevo_deposito($this->dueno_a, 'Camara fria');
        $otro_deposito = $this->nuevo_deposito($this->dueno_a, 'Deposito seco');
        $articulo = $this->nuevo_articulo($this->dueno_a, 'Yogur', ['bar_code' => 'YOG-01', 'usa_lotes' => 1]);

        $hoy = Carbon::today();

        $lote_1 = (int) DB::table('article_lots')->insertGetId([
            'user_id' => $this->dueno_a->id, 'article_id' => $articulo, 'code' => 'L1',
            'expiration_date' => $hoy->copy()->addDays(10)->format('Y-m-d'), 'production_date' => $hoy->copy()->subDays(5)->format('Y-m-d'),
            'cost' => 42.5, 'provider_id' => $proveedor, 'is_unidentified' => 0,
            'created_at' => $this->ahora(), 'updated_at' => $this->ahora(),
        ]);

        $lote_sin_vencimiento = (int) DB::table('article_lots')->insertGetId([
            'user_id' => $this->dueno_a->id, 'article_id' => $articulo, 'code' => 'L2', 'expiration_date' => null, 'is_unidentified' => 1,
            'created_at' => $this->ahora(), 'updated_at' => $this->ahora(),
        ]);

        $lote_vencido = (int) DB::table('article_lots')->insertGetId([
            'user_id' => $this->dueno_a->id, 'article_id' => $articulo, 'code' => 'L3',
            'expiration_date' => $hoy->copy()->subDays(1)->format('Y-m-d'),
            'created_at' => $this->ahora(), 'updated_at' => $this->ahora(),
        ]);

        DB::table('article_lot_address')->insert([
            ['article_lot_id' => $lote_1, 'address_id' => $deposito, 'amount' => 8, 'created_at' => $this->ahora(), 'updated_at' => $this->ahora()],
            ['article_lot_id' => $lote_1, 'address_id' => $otro_deposito, 'amount' => 3, 'created_at' => $this->ahora(), 'updated_at' => $this->ahora()],
            ['article_lot_id' => $lote_sin_vencimiento, 'address_id' => $deposito, 'amount' => 1, 'created_at' => $this->ahora(), 'updated_at' => $this->ahora()],
            ['article_lot_id' => $lote_vencido, 'address_id' => $deposito, 'amount' => 2, 'created_at' => $this->ahora(), 'updated_at' => $this->ahora()],
        ]);

        $r = $this->datos('lotes', [], $clave);

        $r->assertStatus(200);

        $this->assertSame('vencimiento', $r->json('filtro_fecha'));
        $this->assertCount(4, $r->json('filas'), 'Una fila por lote y deposito.');

        $de_l1 = [];

        foreach ($r->json('filas') as $fila) {
            if ((int) $fila['lote_id'] === $lote_1) {
                $de_l1[(int) $fila['deposito_id']] = $fila;
            }
        }

        $this->assertCount(2, $de_l1, 'El lote L1 esta en dos depositos: dos filas.');

        $f = $de_l1[$deposito];

        $this->assertSame($articulo, (int) $f['articulo_id']);
        $this->assertSame('YOG-01', $f['codigo_articulo']);
        $this->assertSame('Yogur', $f['articulo']);
        $this->assertSame('L1', $f['lote']);
        $this->assertSame($hoy->copy()->addDays(10)->format('Y-m-d'), substr($f['vencimiento'], 0, 10));
        $this->assertSame($hoy->copy()->subDays(5)->format('Y-m-d'), substr($f['fecha_produccion'], 0, 10));
        $this->assertSame(10, (int) $f['dias_para_vencer'], 'Vence dentro de 10 dias.');
        $this->assertTrue(is_int($f['dias_para_vencer']), 'dias_para_vencer es un entero.');
        $this->assertSame('Camara fria', $f['deposito']);
        $this->assertNumero(8, $f['cantidad'], 'cantidad del lote en la camara');
        $this->assertNumero(42.5, $f['costo'], 'costo del lote');
        $this->assertSame($proveedor, (int) $f['proveedor_id']);
        $this->assertEquals(0, $f['sin_identificar']);
        $this->assertNumero(3, $de_l1[$otro_deposito]['cantidad'], 'cantidad del lote en el otro deposito');

        $por_lote = $this->indexar_por($r->json('filas'), 'lote_id');

        $this->assertNull($por_lote[(string) $lote_sin_vencimiento]['dias_para_vencer'], 'Sin vencimiento: dias null.');
        $this->assertNull($por_lote[(string) $lote_sin_vencimiento]['vencimiento']);
        $this->assertEquals(1, $por_lote[(string) $lote_sin_vencimiento]['sin_identificar']);
        $this->assertSame(-1, (int) $por_lote[(string) $lote_vencido]['dias_para_vencer'], 'Vencido ayer: -1.');

        /* El filtro de fechas es por vencimiento: desde hoy deja afuera al vencido de ayer. */
        $r = $this->datos('lotes', ['desde' => $hoy->format('Y-m-d')], $clave);

        $r->assertStatus(200);
        $this->assertNotContains((string) $lote_vencido, $this->valores_de($r->json('filas'), 'lote_id'));
        $this->assertContains((string) $lote_1, $this->valores_de($r->json('filas'), 'lote_id'));
    }

    /**
     * CA11: venta a cuenta corriente de 12.100 -> fila `cliente` con debe 12100.00; el pago provisorio NO aparece;
     * un movimiento de proveedor sale como `proveedor` con su compra; y los saldos dicen cliente/proveedor con
     * su entidad, moneda y saldo.
     *
     * @group api_datos
     * @test
     */
    public function test_cuentas_corrientes_y_saldos()
    {
        $clave = $this->crear_clave($this->dueno_a, ['cuentas_corrientes', 'saldos'])['clave'];

        $cliente = $this->nuevo_cliente($this->dueno_a, 'Cliente deudor');
        $proveedor = $this->nuevo_proveedor($this->dueno_a, 'Proveedor acreedor');

        $venta = $this->nueva_venta($this->dueno_a, '2026-11-10 12:00:00', ['client_id' => $cliente, 'total' => 12100]);
        $compra = $this->nueva_compra($this->dueno_a, $proveedor, '2026-11-09 10:00:00');

        $mov_cliente = (int) DB::table('current_acounts')->insertGetId([
            'user_id' => $this->dueno_a->id, 'client_id' => $cliente, 'sale_id' => $venta, 'detalle' => 'Venta N° 1',
            'debe' => 12100, 'haber' => null, 'saldo' => 12100, 'status' => 'sin_pagar', 'moneda_id' => 1,
            'created_at' => '2026-11-10 12:00:01', 'updated_at' => '2026-11-10 12:00:01',
        ]);

        $provisorio = (int) DB::table('current_acounts')->insertGetId([
            'user_id' => $this->dueno_a->id, 'client_id' => $cliente, 'detalle' => 'Pago provisorio',
            'debe' => null, 'haber' => 5000, 'saldo' => 7100, 'status' => 'pago_from_client', 'is_provisorio' => 1, 'moneda_id' => 1,
            'created_at' => '2026-11-10 13:00:00', 'updated_at' => '2026-11-10 13:00:00',
        ]);

        $pago = (int) DB::table('current_acounts')->insertGetId([
            'user_id' => $this->dueno_a->id, 'client_id' => $cliente, 'detalle' => 'Pago', 'num_receipt' => 321,
            'debe' => null, 'haber' => 2000, 'saldo' => 10100, 'status' => 'pago_from_client', 'is_provisorio' => 0, 'moneda_id' => 1,
            'created_at' => '2026-11-10 14:00:00', 'updated_at' => '2026-11-10 14:00:00',
        ]);

        $mov_proveedor = (int) DB::table('current_acounts')->insertGetId([
            'user_id' => $this->dueno_a->id, 'provider_id' => $proveedor, 'provider_order_id' => $compra, 'detalle' => 'Compra N° 1',
            'debe' => null, 'haber' => 3000, 'saldo' => -3000, 'status' => 'sin_pagar', 'moneda_id' => 2,
            'created_at' => '2026-11-09 10:00:01', 'updated_at' => '2026-11-09 10:00:01',
        ]);

        $r = $this->datos('cuentas_corrientes', [], $clave);

        $r->assertStatus(200);

        $filas = $this->indexar_por($r->json('filas'), 'movimiento_id');

        $this->assertCount(3, $filas, 'Cliente, pago y proveedor: el provisorio no sale.');
        $this->assertArrayNotHasKey((string) $provisorio, $filas, 'Un movimiento provisorio no aparece.');

        $c = $filas[(string) $mov_cliente];

        $this->assertSame('cliente', $c['tipo_cuenta']);
        $this->assertSame($cliente, (int) $c['cliente_id']);
        $this->assertNull($c['proveedor_id']);
        $this->assertSame('Cliente deudor', $c['nombre']);
        $this->assertSame('Venta N° 1', $c['detalle']);
        $this->assertNumero(12100.00, $c['debe'], 'debe de la venta a cuenta corriente');
        $this->assertNumero(0, $c['haber'], 'haber vacio = 0');
        $this->assertNumero(12100.00, $c['saldo'], 'saldo');
        $this->assertSame('sin_pagar', $c['estado']);
        $this->assertSame(1, (int) $c['moneda_id']);
        $this->assertSame($venta, (int) $c['venta_id']);
        $this->assertSame('2026-11-10 12:00:01', $c['fecha']);

        $this->assertSame('321', (string) $filas[(string) $pago]['numero_recibo'], 'numero_recibo viene de num_receipt.');
        $this->assertNumero(2000, $filas[(string) $pago]['haber'], 'haber del pago');

        $p = $filas[(string) $mov_proveedor];

        $this->assertSame('proveedor', $p['tipo_cuenta']);
        $this->assertSame($proveedor, (int) $p['proveedor_id']);
        $this->assertNull($p['cliente_id']);
        $this->assertSame('Proveedor acreedor', $p['nombre']);
        $this->assertSame($compra, (int) $p['compra_id']);
        $this->assertNumero(3000, $p['haber'], 'haber de la compra');
        $this->assertSame(2, (int) $p['moneda_id']);

        /* Saldos. */
        $cuenta_cliente = (int) DB::table('credit_accounts')->insertGetId(['model_name' => 'client', 'model_id' => $cliente, 'moneda_id' => 1, 'saldo' => 12100, 'user_id' => $this->dueno_a->id, 'created_at' => $this->ahora(), 'updated_at' => $this->ahora()]);
        $cuenta_proveedor = (int) DB::table('credit_accounts')->insertGetId(['model_name' => 'provider', 'model_id' => $proveedor, 'moneda_id' => 2, 'saldo' => -3000, 'user_id' => $this->dueno_a->id, 'created_at' => $this->ahora(), 'updated_at' => $this->ahora()]);

        $r = $this->datos('saldos', [], $clave);

        $r->assertStatus(200);

        $this->assertNull($r->json('filtro_fecha'));

        $saldos = $this->indexar_por($r->json('filas'), 'cuenta_id');

        $this->assertCount(2, $saldos);

        $this->assertSame('cliente', $saldos[(string) $cuenta_cliente]['tipo']);
        $this->assertSame($cliente, (int) $saldos[(string) $cuenta_cliente]['entidad_id']);
        $this->assertSame('Cliente deudor', $saldos[(string) $cuenta_cliente]['nombre']);
        $this->assertSame(1, (int) $saldos[(string) $cuenta_cliente]['moneda_id']);
        $this->assertNumero(12100.00, $saldos[(string) $cuenta_cliente]['saldo'], 'saldo del cliente');

        $this->assertSame('proveedor', $saldos[(string) $cuenta_proveedor]['tipo']);
        $this->assertSame($proveedor, (int) $saldos[(string) $cuenta_proveedor]['entidad_id']);
        $this->assertSame('Proveedor acreedor', $saldos[(string) $cuenta_proveedor]['nombre']);
        $this->assertNumero(-3000.00, $saldos[(string) $cuenta_proveedor]['saldo'], 'saldo del proveedor');
    }

    /**
     * CA11: ingreso de 500 en la caja "Caja 1" -> ingreso 500.00 y caja "Caja 1" con su concepto; el movimiento
     * de la caja de otro dueño no entra.
     *
     * @group api_datos
     * @test
     */
    public function test_tesoreria()
    {
        $clave = $this->crear_clave($this->dueno_a, ['tesoreria'])['clave'];

        $caja = $this->nueva_caja($this->dueno_a, 'Caja 1');
        DB::table('cajas')->where('id', $caja)->update(['moneda_id' => 2]);

        $concepto = $this->nuevo_concepto_de_caja($this->dueno_a, 'Venta');
        $concepto_gasto = $this->nuevo_concepto_de_caja($this->dueno_a, 'Gasto');

        $venta = $this->nueva_venta($this->dueno_a, '2026-11-12 09:00:00');

        $ingreso = $this->nuevo_movimiento_de_caja($caja, $concepto, 500, 0, '2026-11-12 10:00:00');
        DB::table('movimiento_cajas')->where('id', $ingreso)->update(['sale_id' => $venta, 'saldo' => 500]);

        $egreso = $this->nuevo_movimiento_de_caja($caja, $concepto_gasto, 0, 120, '2026-11-12 11:00:00');
        DB::table('movimiento_cajas')->where('id', $egreso)->update(['expense_id' => 55, 'current_acount_id' => 66, 'saldo' => 380]);

        $caja_ajena = $this->nueva_caja($this->dueno_b, 'Caja de B');
        $mov_ajeno = $this->nuevo_movimiento_de_caja($caja_ajena, $this->nuevo_concepto_de_caja($this->dueno_b, 'Venta'), 999, 0, '2026-11-12 10:00:00');

        $r = $this->datos('tesoreria', [], $clave);

        $r->assertStatus(200);

        $filas = $this->indexar_por($r->json('filas'), 'movimiento_id');

        $this->assertCount(2, $filas);
        $this->assertArrayNotHasKey((string) $mov_ajeno, $filas, 'El movimiento de la caja de B no sale.');

        $i = $filas[(string) $ingreso];

        $this->assertSame($caja, (int) $i['caja_id']);
        $this->assertSame('Caja 1', $i['caja']);
        $this->assertSame(2, (int) $i['moneda_id'], 'La moneda es la de la caja.');
        $this->assertSame($concepto, (int) $i['concepto_id']);
        $this->assertSame('Venta', $i['concepto']);
        $this->assertNumero(500.00, $i['ingreso'], 'ingreso');
        $this->assertNumero(0, $i['egreso'], 'egreso');
        $this->assertNumero(500, $i['saldo'], 'saldo');
        $this->assertSame($venta, (int) $i['venta_id']);
        $this->assertSame('2026-11-12 10:00:00', $i['fecha']);

        $e = $filas[(string) $egreso];

        $this->assertNumero(120, $e['egreso'], 'egreso');
        $this->assertSame(55, (int) $e['gasto_id']);
        $this->assertSame(66, (int) $e['movimiento_cc_id']);
        $this->assertNull($e['venta_id']);
    }

    /**
     * CA11 (contabilidad): una venta de factura A (neto 10.000 + IVA 2.100) con el GENERADOR REAL de b1 deja las
     * lineas Deudores debe 12100.00, Ventas haber 10000.00 (neto de la factura) e IVA debito haber 2100.00, y
     * Σdebe = Σhaber, por asiento y en total. Cada linea trae su asiento, origen, cuenta y fecha.
     *
     * El dueño es el del fixture de testing (los helpers de contabilidad solo arman ese): se le da `api_datos` y se
     * le crea una clave.
     *
     * @group api_datos
     * @test
     */
    public function test_asientos_balancean()
    {
        Carbon::setTestNow(Carbon::parse(self::HOY));

        $dueno = $this->usuario();

        $this->dar_extension($dueno, self::SLUG_DATOS);

        /* Los helpers de contabilidad hablan con el sistema por la sesion del dueño del fixture. */
        $this->como_persona($dueno);

        $this->activar_contabilidad();

        $articulo = $this->articulo_con_costo('zz Articulo asiento api datos', 600);

        $venta = $this->venta_a_cuenta_corriente($articulo, 1, 12100);

        $ticket = $this->facturar_venta($venta, 2100);

        $this->procesar();

        $asiento_venta = $this->activos_de('sales', $venta->id);
        $asiento_factura = $this->activos_de('afip_tickets', $ticket->id);

        $this->assertCount(1, $asiento_venta, 'Precondicion: el generador real armo el asiento de la venta.');
        $this->assertCount(1, $asiento_factura, 'Precondicion: el generador real armo el asiento de la factura.');

        $ids_del_caso = [(int) $asiento_venta[0]->id, (int) $asiento_factura[0]->id];

        $clave = $this->crear_clave($dueno, ['asientos'])['clave'];

        $filas = $this->todas_las_filas('asientos', $clave, ['desde' => self::DESDE, 'hasta' => self::HASTA, 'limite' => 1000]);

        $this->assertNotEmpty($filas, 'El dataset trae lineas.');

        /* Las lineas de la venta y de su factura, netas por cuenta (debe - haber). */
        $neto = [];
        $por_asiento = [];
        $total_debe = 0.0;
        $total_haber = 0.0;

        foreach ($filas as $fila) {
            $this->assertNumero($fila['debe'], $fila['debe'], 'debe es numero');
            $this->assertNumero($fila['haber'], $fila['haber'], 'haber es numero');

            $total_debe += (float) $fila['debe'];
            $total_haber += (float) $fila['haber'];

            if (!in_array((int) $fila['asiento_id'], $ids_del_caso, true)) {
                continue;
            }

            $codigo = (string) $fila['cuenta_codigo'];

            $neto[$codigo] = (isset($neto[$codigo]) ? $neto[$codigo] : 0.0) + (float) $fila['debe'] - (float) $fila['haber'];

            $id = (int) $fila['asiento_id'];

            if (!isset($por_asiento[$id])) {
                $por_asiento[$id] = ['debe' => 0.0, 'haber' => 0.0];
            }

            $por_asiento[$id]['debe'] += (float) $fila['debe'];
            $por_asiento[$id]['haber'] += (float) $fila['haber'];

            $this->assertSame('active', $fila['estado']);
            $this->assertEquals(0, $fila['manual'], 'Un asiento generado no es manual.');
            $this->assertNotEmpty($fila['cuenta_nombre']);
            $this->assertNotNull($fila['numero']);
            $this->assertSame('2030-06-01', substr((string) $fila['fecha'], 0, 10));
        }

        $this->assertEqualsWithDelta(12100.00, $neto['1.1.03'], 0.005, 'Deudores por ventas: debe 12100.00');
        $this->assertEqualsWithDelta(-10000.00, $neto['4.1'], 0.005, 'Ventas: haber 10000.00 (12100 de la venta menos el IVA de la factura)');
        $this->assertEqualsWithDelta(-2100.00, $neto['2.1.03'], 0.005, 'IVA debito fiscal: haber 2100.00');

        /* Cada asiento balancea y el total tambien. */
        $this->assertCount(2, $por_asiento, 'Los dos asientos del caso estan en el dataset.');

        foreach ($por_asiento as $id => $sumas) {
            $this->assertEqualsWithDelta($sumas['debe'], $sumas['haber'], 0.005, 'El asiento ' . $id . ' balancea.');
        }

        $this->assertEqualsWithDelta($total_debe, $total_haber, 0.005, 'La suma del debe es igual a la del haber en todo el periodo.');

        /* Origen: la venta y la factura. */
        $origenes = [];

        foreach ($filas as $fila) {
            if (in_array((int) $fila['asiento_id'], $ids_del_caso, true)) {
                $origenes[(int) $fila['asiento_id']] = [$fila['origen_tipo'], (int) $fila['origen_id']];
            }
        }

        $this->assertSame(['sales', (int) $venta->id], $origenes[(int) $asiento_venta[0]->id]);
        $this->assertSame(['afip_tickets', (int) $ticket->id], $origenes[(int) $asiento_factura[0]->id]);
    }

    /**
     * CA11: orden de produccion con 40 obtenidas y costo total 1200.00 -> esos valores, con su lote, vencimiento,
     * estado y deposito; una orden cancelada trae `cancelada_at`; la de otro dueño no entra.
     *
     * @group api_datos
     * @test
     */
    public function test_produccion()
    {
        $clave = $this->crear_clave($this->dueno_a, ['produccion'])['clave'];

        $articulo = $this->nuevo_articulo($this->dueno_a, 'Pan de campo');
        $deposito = $this->nuevo_deposito($this->dueno_a, 'Planta');

        $estado = (int) DB::table('production_batch_statuses')->insertGetId([
            'name' => 'En proceso', 'slug' => 'en-proceso-' . uniqid(), 'user_id' => $this->dueno_a->id,
            'created_at' => $this->ahora(), 'updated_at' => $this->ahora(),
        ]);

        $receta = (int) DB::table('recipes')->insertGetId([
            'article_id' => $articulo, 'user_id' => $this->dueno_a->id, 'name' => 'Receta pan',
            'created_at' => $this->ahora(), 'updated_at' => $this->ahora(),
        ]);

        $orden = (int) DB::table('production_batches')->insertGetId([
            'user_id' => $this->dueno_a->id, 'article_id' => $articulo, 'recipe_id' => $receta, 'production_batch_status_id' => $estado,
            'is_production_run' => 1, 'run_number' => 5, 'production_date' => '2026-11-14',
            'planned_amount' => 50, 'obtained_amount' => 40, 'materials_cost' => 800, 'total_cost' => 1200, 'unit_cost' => 30,
            'lot_code' => 'LP-1', 'expiration_date' => '2026-12-31', 'address_id' => $deposito,
            'created_at' => '2026-11-14 08:00:00', 'updated_at' => '2026-11-14 08:00:00',
        ]);

        $cancelada = (int) DB::table('production_batches')->insertGetId([
            'user_id' => $this->dueno_a->id, 'article_id' => $articulo, 'production_batch_status_id' => $estado,
            'is_production_run' => 1, 'run_number' => 6, 'planned_amount' => 10, 'canceled_at' => '2026-11-15 09:00:00',
            'created_at' => '2026-11-15 08:00:00', 'updated_at' => '2026-11-15 09:00:00',
        ]);

        $ajena = (int) DB::table('production_batches')->insertGetId([
            'user_id' => $this->dueno_b->id, 'article_id' => $articulo, 'is_production_run' => 1, 'run_number' => 1, 'total_cost' => 777,
            'created_at' => '2026-11-14 08:00:00', 'updated_at' => '2026-11-14 08:00:00',
        ]);

        $r = $this->datos('produccion', [], $clave);

        $r->assertStatus(200);

        $filas = $this->indexar_por($r->json('filas'), 'orden_id');

        $this->assertCount(2, $filas);
        $this->assertArrayNotHasKey((string) $ajena, $filas, 'La orden de B no sale.');

        $f = $filas[(string) $orden];

        $this->assertSame(5, (int) $f['numero']);
        $this->assertEquals(1, $f['es_orden_de_produccion']);
        $this->assertSame('2026-11-14', substr((string) $f['fecha_produccion'], 0, 10));
        $this->assertSame($articulo, (int) $f['articulo_id']);
        $this->assertSame('Pan de campo', $f['articulo']);
        $this->assertSame($receta, (int) $f['receta_id']);
        $this->assertSame($estado, (int) $f['estado_id']);
        $this->assertSame('En proceso', $f['estado']);
        $this->assertNumero(50, $f['cantidad_planificada'], 'cantidad_planificada');
        $this->assertNumero(40, $f['cantidad_obtenida'], 'cantidad_obtenida');
        $this->assertSame('LP-1', $f['lote']);
        $this->assertSame('2026-12-31', substr((string) $f['vencimiento'], 0, 10));
        $this->assertNumero(800, $f['costo_materiales'], 'costo_materiales');
        $this->assertNumero(1200.00, $f['costo_total'], 'costo_total');
        $this->assertNumero(30, $f['costo_unitario'], 'costo_unitario');
        $this->assertSame($deposito, (int) $f['deposito_id']);
        $this->assertNull($f['cancelada_at'], 'Una orden en curso no esta cancelada.');

        $this->assertNotNull($filas[(string) $cancelada]['cancelada_at'], 'La orden cancelada trae cuando se cancelo.');
    }

    /**
     * CA11: compra de 2,5 kg a costo 1.500 con lote "L-9" -> cantidad 2.5, costo_unitario 1500.00, lote "L-9"; y
     * la cabecera de la compra con su proveedor y comprobante.
     *
     * @group api_datos
     * @test
     */
    public function test_compras_renglones_y_cabecera()
    {
        $clave = $this->crear_clave($this->dueno_a, ['compras', 'compras_renglones'])['clave'];

        $proveedor = $this->nuevo_proveedor($this->dueno_a, 'Proveedor P');
        $articulo = $this->nuevo_articulo($this->dueno_a, 'Harina', ['bar_code' => 'HAR-01']);

        $compra = $this->nueva_compra($this->dueno_a, $proveedor, '2026-11-11 09:00:00', [
            'num'                        => 15,
            'provider_order_status_id'   => 3,
            'moneda_id'                  => 1,
            'sub_total'                  => 3750,
            'total_iva'                  => 787.5,
            'total_descuento'            => 100,
            'total'                      => 4437.5,
            'numero_comprobante'         => '0001-00000123',
            'fecha_emision_comprobante'  => '2026-11-05',
        ]);

        $renglon = (int) DB::table('article_provider_order')->insertGetId([
            'provider_order_id' => $compra, 'article_id' => $articulo, 'amount' => 2.5, 'amount_pedida' => 3, 'received' => 2,
            'cost' => 1500, 'discount' => 5, 'iva_id' => 2, 'lot_code' => 'L-9', 'lot_expiration_date' => '2027-01-31',
            'created_at' => $this->ahora(), 'updated_at' => $this->ahora(),
        ]);

        $ajena = $this->nueva_compra($this->dueno_b, $this->nuevo_proveedor($this->dueno_b, 'Proveedor de B'), '2026-11-11 09:00:00');

        $r = $this->datos('compras_renglones', [], $clave);

        $r->assertStatus(200);
        $this->assertCount(1, $r->json('filas'));

        $f = $r->json('filas')[0];

        $this->assertSame($compra, (int) $f['compra_id']);
        $this->assertSame($proveedor, (int) $f['proveedor_id']);
        $this->assertSame($articulo, (int) $f['articulo_id']);
        $this->assertSame('HAR-01', $f['codigo']);
        $this->assertSame('Harina', $f['nombre']);
        $this->assertSame('2026-11-11 09:00:00', $f['fecha']);
        $this->assertNumero(2.5, $f['cantidad'], 'cantidad de 2,5 kg');
        $this->assertNumero(3, $f['cantidad_pedida'], 'cantidad_pedida');
        $this->assertNumero(2, $f['recibida'], 'recibida');
        $this->assertNumero(1500.00, $f['costo_unitario'], 'costo_unitario');
        $this->assertNumero(5, $f['descuento_porcentaje'], 'descuento_porcentaje');
        $this->assertSame(2, (int) $f['iva_id']);
        $this->assertSame('L-9', $f['lote']);
        $this->assertSame('2027-01-31', substr((string) $f['lote_vencimiento'], 0, 10));

        /* Cabecera. */
        $r = $this->datos('compras', [], $clave);

        $r->assertStatus(200);
        $this->assertCount(1, $r->json('filas'), 'La compra de B no sale.');
        $this->assertNotContains((string) $ajena, $this->valores_de($r->json('filas'), 'compra_id'));

        $c = $r->json('filas')[0];

        $this->assertSame($compra, (int) $c['compra_id']);
        $this->assertSame(15, (int) $c['numero']);
        $this->assertSame($proveedor, (int) $c['proveedor_id']);
        $this->assertSame('Proveedor P', $c['proveedor']);
        $this->assertSame(3, (int) $c['estado_id']);
        $this->assertSame(1, (int) $c['moneda_id']);
        $this->assertNumero(3750, $c['subtotal'], 'subtotal');
        $this->assertNumero(787.5, $c['total_iva'], 'total_iva');
        $this->assertNumero(100, $c['descuento'], 'descuento');
        $this->assertNumero(4437.5, $c['total'], 'total');
        $this->assertSame('0001-00000123', (string) $c['comprobante_numero']);
        $this->assertSame('2026-11-05', substr((string) $c['comprobante_fecha'], 0, 10));
    }
}
