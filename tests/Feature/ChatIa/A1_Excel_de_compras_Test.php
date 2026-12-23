<?php

namespace Tests\Feature\ChatIa;

use App\Http\Controllers\Helpers\asistente_ia\ArchivosDelAgenteIaHelper;
use App\Models\AiArchivo;
use App\Models\AiConversation;
use App\Models\PermissionEmpresa;
use App\Models\User;
use App\Services\AsistenteIa\AsistenteIaService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Tests\EmpresaTestCase;

/**
 * Misión asistente-diario-20261215 (A1, U1) — el Excel de COMPRAS, una fila por renglón de compra, armado por el servidor.
 *
 * 🔴 EL CASO REAL (Ferre Total, conv 170, msgs 1142–1159): Pablo pidió «tipo excel, y necesito también los artículos uno por uno» de las
 * compras con bonificación de una semana. No había ninguna herramienta que armara un Excel de renglones de compra: el modelo intentó escribir
 * las 208 filas él mismo (`exportar_excel`, tope de salida 1500 tokens), se cortó por largo y respondió nueve veces «escribime seguí» sin
 * mandar nunca el archivo.
 *
 * La herramienta nueva es `exportar_compras_excel`. Lo que fija este archivo (CA1–CA6 del PLAN):
 *  - CA1  `solo_con_bonificacion` trae TODOS los renglones de las compras con bonificación, sin duplicar por tener dos descuentos;
 *  - CA2  las cuentas: cantidad (lo recibido manda), importe con la bonificación del renglón y el costo en dólares convertido;
 *  - CA3  una compra sin bonificación general pero con un renglón bonificado entra, y la respuesta la cuenta aparte;
 *  - CA4  los filtros (período, proveedor, depósito), los datos de otro dueño y el error sin compras;
 *  - CA5  permisos: `provider_order.index`, sin `article.cost` y la sucursal del empleado;
 *  - CA6  el registro: la última de las de lectura, con su texto de progreso y entre las que tienen efectos.
 *
 * PHP 7.4: sin match, str_contains, ?->, argumentos nombrados, union types.
 *
 * @group chat-ia
 */
class A1_Excel_de_compras_Test extends EmpresaTestCase
{
    use EnviosAClientesFixtures;

    /** El nombre de la herramienta nueva. */
    const HERRAMIENTA = 'exportar_compras_excel';

    /** @var array<string, int> Los proveedores del escenario por clave corta. */
    protected $proveedores = [];

    /** @var array<string, int> Los artículos del escenario por clave corta. */
    protected $articulos = [];

    /** @var array<string, int> Las sucursales del escenario por clave corta. */
    protected $depositos = [];

    /** @var int Contador de compras del escenario (el «N°» que ve la persona). */
    protected $num = 0;

    protected function setUp(): void
    {
        parent::setUp();

        $this->armar_negocio();

        Storage::fake(ArchivosDelAgenteIaHelper::DISCO);

        User::where('id', $this->dueno->id)->update(['dollar' => 1000]);

        $this->proveedores['alfa'] = $this->proveedor_a1('Alfa A1');
        $this->proveedores['beta'] = $this->proveedor_a1('Beta A1');

        $this->articulos['tornillo'] = $this->articulo_a1('zz-a1 TORNILLO 8MM', '7792001', 'ALF-1');
        $this->articulos['tuerca']   = $this->articulo_a1('zz-a1 TUERCA 8MM', '7792002', 'ALF-2');
        $this->articulos['arandela'] = $this->articulo_a1('zz-a1 ARANDELA 8MM', '7792003', null);

        $this->depositos['centro'] = $this->deposito_a1('Centro A1');
        $this->depositos['norte']  = $this->deposito_a1('Norte A1');
    }

    // ---------------------------------------------------------------------
    // Fixture y utilidades
    // ---------------------------------------------------------------------

    /**
     * @param  string  $nombre
     * @return int
     */
    protected function proveedor_a1($nombre)
    {
        return (int) DB::table('providers')->insertGetId(['name' => $nombre, 'user_id' => $this->dueno->id, 'created_at' => now(), 'updated_at' => now()]);
    }

    /**
     * @param  string  $nombre
     * @param  string  $codigo_de_barras
     * @param  string|null  $codigo_de_proveedor
     * @return int
     */
    protected function articulo_a1($nombre, $codigo_de_barras, $codigo_de_proveedor)
    {
        return (int) DB::table('articles')->insertGetId([
            'name' => $nombre, 'bar_code' => $codigo_de_barras, 'provider_code' => $codigo_de_proveedor,
            'user_id' => $this->dueno->id, 'status' => 'active', 'stock' => 10, 'cost' => 100, 'final_price' => 150,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    /**
     * @param  string  $nombre
     * @return int
     */
    protected function deposito_a1($nombre)
    {
        return (int) DB::table('addresses')->insertGetId(['street' => $nombre, 'user_id' => $this->dueno->id, 'created_at' => now(), 'updated_at' => now()]);
    }

    /**
     * Una compra del dueño con sus renglones y descuentos generales.
     *
     * @param  string  $fecha  Y-m-d
     * @param  int  $proveedor_id
     * @param  array  $renglones  Cada uno: [clave de artículo|null, amount, received|null, cost, discount|null, cost_in_dollars]
     * @param  array  $descuentos  Cada uno: [percentage|null, monto|null]
     * @param  array  $extra  Columnas de la compra (address_id, moneda_id, user_id…).
     * @return int  El id de la compra.
     */
    protected function compra_a1($fecha, $proveedor_id, array $renglones, array $descuentos = [], array $extra = [])
    {
        $this->num++;

        $id = (int) DB::table('provider_orders')->insertGetId(array_merge([
            'num' => $this->num, 'provider_id' => $proveedor_id, 'user_id' => $this->dueno->id,
            'update_stock' => 1, 'update_prices' => 0, 'generate_current_acount' => 0, 'moneda_id' => 1,
            'precios_incluyen_iva' => 0, 'cost_center_allocated' => 0,
            'created_at' => $fecha . ' 10:00:00', 'updated_at' => $fecha . ' 10:00:00',
        ], $extra));

        foreach ($renglones as $r) {
            DB::table('article_provider_order')->insert([
                'article_id' => is_null($r[0]) ? null : $this->articulos[$r[0]],
                'provider_order_id' => $id, 'amount' => $r[1], 'received' => $r[2], 'cost' => $r[3], 'discount' => $r[4],
                'cost_in_dollars' => isset($r[5]) ? $r[5] : 0,
                'update_provider_explicit' => 0, 'update_cost_explicit' => 0, 'overwrite_negative_stock' => 0,
                'created_at' => $fecha . ' 10:00:00', 'updated_at' => $fecha . ' 10:00:00',
            ]);
        }

        foreach ($descuentos as $d) {
            DB::table('provider_order_discounts')->insert([
                'description' => 'Bonificación', 'percentage' => $d[0], 'monto' => $d[1], 'provider_order_id' => $id,
                'user_id' => $this->dueno->id, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        return $id;
    }

    /**
     * Llama a la herramienta por el despacho real del bucle y devuelve el cuerpo decodificado (o el crudo si no es JSON).
     *
     * @param  array  $input
     * @param  AiConversation|null  $conversation  Para actuar como otra persona.
     * @return array
     */
    protected function exportar(array $input, $conversation = null)
    {
        list($conversation, $assistant) = $this->vuelta('pasame el excel de las compras con bonificación de la semana', $conversation);

        $resultados = (new AsistenteIaService())->execute_tool_calls([[
            'type' => 'tool_use', 'id' => 'toolu_compras_' . uniqid(), 'name' => self::HERRAMIENTA, 'input' => $input,
        ]], $conversation, $assistant);

        $cuerpo = json_decode($resultados[0]['content'], true);

        $this->assertIsArray($cuerpo, (string) $resultados[0]['content']);

        return $cuerpo;
    }

    /**
     * Las filas del .xlsx que dejó el link, como arreglos asociativos por encabezado.
     *
     * @param  string  $link
     * @return array{0: array<int, string>, 1: array<int, array<string, mixed>>}  Los encabezados y las filas.
     */
    protected function filas_del_link($link)
    {
        $uuid = basename((string) parse_url($link, PHP_URL_PATH));

        $archivo = AiArchivo::where('uuid', $uuid)->firstOrFail();

        $hoja = IOFactory::load(Storage::disk(ArchivosDelAgenteIaHelper::DISCO)->path($archivo->path))->getActiveSheet();

        $matriz = $hoja->toArray(null, true, true, false);

        $encabezados = array_map('strval', array_shift($matriz));

        $filas = [];

        foreach ($matriz as $fila) {
            $asociativa = [];

            foreach ($encabezados as $i => $encabezado) {
                $asociativa[$encabezado] = $fila[$i];
            }

            $filas[] = $asociativa;
        }

        return [$encabezados, $filas];
    }

    /**
     * Cuántos archivos del dueño hay guardados.
     *
     * @return int
     */
    protected function archivos()
    {
        return AiArchivo::where('user_id', $this->dueno->id)->count();
    }

    /**
     * Un empleado del dueño con los permisos dados (y, si se pide, atado a una sucursal), y la conversación en la que charla.
     *
     * @param  array<int, string>  $slugs
     * @param  int|null  $address_id
     * @return AiConversation
     */
    protected function conversacion_de_un_empleado(array $slugs, $address_id = null)
    {
        $empleado = User::create([
            'name' => 'Empleado A1', 'email' => 'a1-empleado-' . uniqid() . '@test.local', 'password' => Hash::make('secret'),
            'owner_id' => $this->dueno->id, 'address_id' => $address_id,
        ]);

        $ids = [];

        foreach ($slugs as $slug) {
            $permiso = PermissionEmpresa::where('slug', $slug)->first()
                ?: PermissionEmpresa::forceCreate(['slug' => $slug, 'name' => $slug, 'model_name' => 'Asistente']);

            $ids[] = $permiso->id;
        }

        $empleado->permissions()->sync($ids);
        $empleado->load('permissions');

        return AiConversation::create(['user_id' => $this->dueno->id, 'auth_user_id' => $empleado->id]);
    }

    // ---------------------------------------------------------------------
    // CA1 a CA5: la herramienta
    // ---------------------------------------------------------------------

    /**
     * 🔴 CA1: dos compras en el período, una con 10 % y 5 % de bonificación general (3 renglones) y otra sin (2). Sin filtro salen 5 filas;
     * con `solo_con_bonificacion` salen 3, todas con «10% y 5%»: dos descuentos NO duplican renglones.
     *
     * @test
     */
    public function ca1_la_bonificacion_general_filtra_compras_enteras_y_no_duplica_renglones()
    {
        $this->compra_a1('2026-12-07', $this->proveedores['alfa'], [['tornillo', 10, null, 100, null], ['tuerca', 5, null, 50, null], ['arandela', 2, null, 10, null]], [[10, null], [5, null]]);
        $this->compra_a1('2026-12-08', $this->proveedores['beta'], [['tornillo', 1, null, 100, null], ['tuerca', 1, null, 50, null]]);

        $todas = $this->exportar(['desde' => '2026-12-07', 'hasta' => '2026-12-13']);

        $this->assertTrue($todas['ok'], json_encode($todas, JSON_UNESCAPED_UNICODE));
        $this->assertStringContainsString('/asistente/archivo/', $todas['link']);
        $this->assertSame(2, (int) $todas['compras']);
        $this->assertSame(5, (int) $todas['renglones']);

        list($encabezados, $filas) = $this->filas_del_link($todas['link']);

        $this->assertSame(
            ['Compra N°', 'Fecha', 'Proveedor', 'Artículo', 'Código de barras', 'Código de proveedor', 'Cantidad', 'Moneda del costo', 'Costo unitario', 'Bonificación del renglón %', 'Bonificación de la compra', 'Importe', 'Moneda de la compra'],
            $encabezados
        );
        $this->assertCount(5, $filas, 'Una fila por renglón de compra.');

        $con = $this->exportar(['desde' => '2026-12-07', 'hasta' => '2026-12-13', 'solo_con_bonificacion' => true]);

        $this->assertTrue($con['ok'], json_encode($con, JSON_UNESCAPED_UNICODE));
        $this->assertSame(1, (int) $con['compras']);
        $this->assertSame(3, (int) $con['renglones'], 'Entran TODOS los renglones de la compra bonificada.');

        list(, $filas) = $this->filas_del_link($con['link']);

        $this->assertCount(3, $filas, 'Dos descuentos no duplican renglones.');

        foreach ($filas as $fila) {
            $this->assertSame('10% y 5%', $fila['Bonificación de la compra']);
            $this->assertSame('Alfa A1', $fila['Proveedor']);
        }

        $this->assertSame(['zz-a1 TORNILLO 8MM', 'zz-a1 TUERCA 8MM', 'zz-a1 ARANDELA 8MM'], array_column($filas, 'Artículo'), 'Orden: fecha, N° de compra, id del renglón.');
        $this->assertSame('7792001', (string) $filas[0]['Código de barras']);
        $this->assertSame('ALF-1', (string) $filas[0]['Código de proveedor']);
        $this->assertSame('07/12/2026', $filas[0]['Fecha']);
        $this->assertSame(1, (int) $filas[0]['Compra N°']);
    }

    /**
     * 🔴 CA2: las cuentas del renglón. Cantidad 10, costo 100, bonificación del renglón 10 % → Importe 900. Con `received` 4 y `amount` 10 la
     * cantidad es 4 (lo recibido manda) y el Importe 360. Un costo de US$ 10 con dólar 1.000 en una compra en pesos, cantidad 2 → Moneda del
     * costo US$ e Importe 20.000.
     *
     * @test
     */
    public function ca2_las_cuentas_de_cantidad_importe_y_dolares()
    {
        $this->compra_a1('2026-12-07', $this->proveedores['alfa'], [
            ['tornillo', 10, null, 100, 10],
            ['tuerca', 10, 4, 100, 10],
            ['arandela', 2, null, 10, null, 1],
        ]);

        $r = $this->exportar(['desde' => '2026-12-07', 'hasta' => '2026-12-07']);

        $this->assertTrue($r['ok'], json_encode($r, JSON_UNESCAPED_UNICODE));

        list(, $filas) = $this->filas_del_link($r['link']);

        $this->assertEquals(10, $filas[0]['Cantidad']);
        $this->assertEquals(100, $filas[0]['Costo unitario']);
        $this->assertEquals(10, $filas[0]['Bonificación del renglón %']);
        $this->assertEquals(900, $filas[0]['Importe']);
        $this->assertSame('$', $filas[0]['Moneda del costo']);
        $this->assertSame('$', $filas[0]['Moneda de la compra']);

        $this->assertEquals(4, $filas[1]['Cantidad'], 'Lo recibido manda sobre lo pedido.');
        $this->assertEquals(360, $filas[1]['Importe']);

        $this->assertEquals(2, $filas[2]['Cantidad']);
        $this->assertEquals(10, $filas[2]['Costo unitario']);
        $this->assertSame('US$', $filas[2]['Moneda del costo']);
        $this->assertEquals(20000, $filas[2]['Importe'], 'US$ 10 × dólar 1.000 × 2 unidades, en pesos como la compra.');

        // El importe de la respuesta es el de la suma de los renglones en pesos.
        $this->assertEquals(21260, $r['importe_en_pesos']);
        $this->assertEquals(16, $r['unidades']);
        $this->assertStringContainsString('bonificación general', $r['nota']);
    }

    /**
     * 🔴 CA3: una compra SIN bonificación general y con un renglón al 60 % entra con `solo_con_bonificacion`, y la respuesta la cuenta como
     * «sólo por renglón» (distinta de las que entran por la bonificación de la compra).
     *
     * @test
     */
    public function ca3_la_compra_con_un_renglon_bonificado_entra_y_se_cuenta_aparte()
    {
        $this->compra_a1('2026-12-07', $this->proveedores['alfa'], [['tornillo', 10, null, 100, null], ['tuerca', 5, null, 50, null]], [[10, null]]);
        $this->compra_a1('2026-12-08', $this->proveedores['beta'], [['tornillo', 3, null, 100, 60], ['tuerca', 2, null, 50, null]]);
        $this->compra_a1('2026-12-09', $this->proveedores['beta'], [['tornillo', 1, null, 100, null]]);

        $r = $this->exportar(['desde' => '2026-12-07', 'hasta' => '2026-12-13', 'solo_con_bonificacion' => true]);

        $this->assertTrue($r['ok'], json_encode($r, JSON_UNESCAPED_UNICODE));
        $this->assertSame(2, (int) $r['compras'], 'La de la bonificación general y la del renglón al 60 %; no la tercera.');
        $this->assertSame(4, (int) $r['renglones'], 'Todos los renglones de las dos compras.');
        $this->assertSame(1, (int) $r['con_bonificacion']['por_la_compra']);
        $this->assertSame(1, (int) $r['con_bonificacion']['solo_por_renglon']);
    }

    /**
     * 🔴 CA4: el período, el proveedor y el depósito filtran; las compras de otro dueño o de afuera del rango no aparecen nunca; sin compras hay
     * un error claro y ningún archivo.
     *
     * @test
     */
    public function ca4_los_filtros_los_datos_ajenos_y_el_error_sin_compras()
    {
        $this->compra_a1('2026-12-07', $this->proveedores['alfa'], [['tornillo', 1, null, 100, null]], [], ['address_id' => $this->depositos['centro']]);
        $this->compra_a1('2026-12-08', $this->proveedores['beta'], [['tuerca', 1, null, 50, null]], [], ['address_id' => $this->depositos['norte']]);
        $this->compra_a1('2026-12-20', $this->proveedores['alfa'], [['arandela', 1, null, 10, null]]);
        $this->compra_a1('2026-11-30', $this->proveedores['alfa'], [['arandela', 1, null, 10, null]]);

        // Una compra de OTRO dueño en el mismo período.
        $otro = User::create(['name' => 'Otro A1', 'email' => 'a1-otro-' . uniqid() . '@test.local', 'password' => Hash::make('secret')]);
        $proveedor_ajeno = (int) DB::table('providers')->insertGetId(['name' => 'Ajeno A1', 'user_id' => $otro->id, 'created_at' => now(), 'updated_at' => now()]);
        $compra_ajena = (int) DB::table('provider_orders')->insertGetId([
            'num' => 1, 'provider_id' => $proveedor_ajeno, 'user_id' => $otro->id, 'update_stock' => 1, 'update_prices' => 0, 'generate_current_acount' => 0,
            'moneda_id' => 1, 'precios_incluyen_iva' => 0, 'cost_center_allocated' => 0, 'created_at' => '2026-12-07 10:00:00', 'updated_at' => '2026-12-07 10:00:00',
        ]);
        DB::table('article_provider_order')->insert([
            'article_id' => $this->articulos['tornillo'], 'provider_order_id' => $compra_ajena, 'amount' => 999, 'cost' => 1,
            'update_provider_explicit' => 0, 'update_cost_explicit' => 0, 'overwrite_negative_stock' => 0,
        ]);

        $semana = $this->exportar(['desde' => '2026-12-07', 'hasta' => '2026-12-13']);

        $this->assertTrue($semana['ok'], json_encode($semana, JSON_UNESCAPED_UNICODE));
        $this->assertSame(2, (int) $semana['renglones'], 'Ni la del 20/12 ni la del 30/11 ni la de otro dueño.');

        $de_beta = $this->exportar(['desde' => '2026-12-01', 'hasta' => '2026-12-31', 'proveedor' => 'Beta A1']);

        $this->assertSame(1, (int) $de_beta['renglones']);

        list(, $filas) = $this->filas_del_link($de_beta['link']);

        $this->assertSame(['Beta A1'], array_column($filas, 'Proveedor'));

        $del_centro = $this->exportar(['desde' => '2026-12-01', 'hasta' => '2026-12-31', 'deposito' => 'Centro A1']);

        $this->assertSame(1, (int) $del_centro['renglones']);

        list(, $filas) = $this->filas_del_link($del_centro['link']);

        $this->assertSame(['zz-a1 TORNILLO 8MM'], array_column($filas, 'Artículo'));

        $antes = $this->archivos();

        $nada = $this->exportar(['desde' => '2026-10-01', 'hasta' => '2026-10-31']);

        $this->assertFalse($nada['ok']);
        $this->assertNotEmpty($nada['error']);
        $this->assertSame($antes, $this->archivos(), 'Sin compras no se guarda ningún archivo.');

        $mal = $this->exportar(['desde' => 'ayer', 'hasta' => '2026-12-13']);

        $this->assertFalse($mal['ok'], 'Las fechas van como AAAA-MM-DD.');

        $largo = $this->exportar(['desde' => '2025-01-01', 'hasta' => '2026-12-31']);

        $this->assertFalse($largo['ok'], 'Más de 400 días: se pide acotar.');
        $this->assertSame($antes, $this->archivos());
    }

    /**
     * 🔴 CA5: sin `provider_order.index` hay rechazo; con él y SIN `article.cost` el archivo sale sin costo, bonificaciones ni importe y la
     * respuesta lo avisa; y un empleado atado a su sucursal no ve las compras de otra.
     *
     * @test
     */
    public function ca5_permisos_costos_y_sucursal_del_empleado()
    {
        $this->compra_a1('2026-12-07', $this->proveedores['alfa'], [['tornillo', 10, null, 100, 10]], [[10, null]], ['address_id' => $this->depositos['centro']]);
        $this->compra_a1('2026-12-08', $this->proveedores['beta'], [['tuerca', 4, null, 50, null]], [], ['address_id' => $this->depositos['norte']]);

        $antes = $this->archivos();

        // Sin el permiso de compras: rechazo del permiso y ningún archivo.
        $sin_permiso = $this->conversacion_de_un_empleado(['article.index']);

        $rechazo = $this->exportar(['desde' => '2026-12-07', 'hasta' => '2026-12-13'], $sin_permiso);

        $this->assertTrue(!empty($rechazo['sin_permiso']), 'El rechazo de PermisosDeLecturaIaHelper: ' . json_encode($rechazo, JSON_UNESCAPED_UNICODE));
        $this->assertSame($antes, $this->archivos());

        // Con compras pero sin ver costos.
        $sin_costos = $this->conversacion_de_un_empleado(['provider_order.index']);

        $r = $this->exportar(['desde' => '2026-12-07', 'hasta' => '2026-12-13'], $sin_costos);

        $this->assertTrue($r['ok'], json_encode($r, JSON_UNESCAPED_UNICODE));
        $this->assertNotEmpty($r['sin_costos'], 'La respuesta avisa que el archivo va sin costos.');

        list($encabezados, $filas) = $this->filas_del_link($r['link']);

        foreach (['Moneda del costo', 'Costo unitario', 'Bonificación del renglón %', 'Bonificación de la compra', 'Importe'] as $columna) {
            $this->assertNotContains($columna, $encabezados, 'Sin article.cost no sale «' . $columna . '».');
        }

        $this->assertContains('Artículo', $encabezados);
        $this->assertContains('Cantidad', $encabezados);
        $this->assertCount(2, $filas);
        $this->assertArrayNotHasKey('importe_en_pesos', $r, 'Ni el importe total viaja en la respuesta.');

        // Atado a su sucursal (Centro): sólo ve la suya y no puede pedir la de otra.
        $de_su_sucursal = $this->conversacion_de_un_empleado(['provider_order.index', 'article.cost', 'article.stock_only_sucursal'], $this->depositos['centro']);

        $mia = $this->exportar(['desde' => '2026-12-07', 'hasta' => '2026-12-13'], $de_su_sucursal);

        $this->assertTrue($mia['ok'], json_encode($mia, JSON_UNESCAPED_UNICODE));
        $this->assertSame(1, (int) $mia['renglones'], 'La compra de Norte no la ve.');

        $ajena = $this->exportar(['desde' => '2026-12-07', 'hasta' => '2026-12-13', 'deposito' => 'Norte A1'], $de_su_sucursal);

        $this->assertFalse($ajena['ok'], 'Pedir la sucursal de otro es un error.');
    }

    // ---------------------------------------------------------------------
    // CA6: registro
    // ---------------------------------------------------------------------

    /**
     * 🔴 CA6: es la ÚLTIMA de las de lectura (después de `exportar_pedido_de_reposicion`), no lleva `filas`, tiene su texto de progreso y no es
     * una «lectura sin efectos» (guarda archivos).
     *
     * @test
     */
    public function ca6_esta_al_final_del_registro_con_progreso_y_entre_las_que_tienen_efectos()
    {
        $servicio = new AsistenteIaService();

        $nombres = $servicio->nombres_de_lectura();

        // asistente-diario-20261216 (T3): consultar_equivalentes_y_vehiculos pasó a ser la última; ésta es la anteúltima.
        // (asistente-diario-20261223, AB2: consultar_carritos_abiertos al final del registro: -2 → -3 y -3 → -4)
        $this->assertSame(self::HERRAMIENTA, $nombres[count($nombres) - 3], 'Va al final del registro de lectura (el prefijo del caché no se mueve).');
        $this->assertSame('exportar_pedido_de_reposicion', $nombres[count($nombres) - 4]);

        $definicion = null;

        foreach ($servicio->herramientas_de_lectura() as $herramienta) {
            if ($herramienta['name'] === self::HERRAMIENTA) {
                $definicion = $herramienta;
            }
        }

        $this->assertNotNull($definicion, 'La definición está en las herramientas de lectura.');
        $this->assertArrayNotHasKey('filas', $definicion['input_schema']['properties'], 'Las filas las arma el servidor, no el modelo.');
        $this->assertSame(['desde', 'hasta'], $definicion['input_schema']['required']);

        foreach (['desde', 'hasta', 'proveedor', 'deposito', 'solo_con_bonificacion', 'nombre_archivo'] as $clave) {
            $this->assertArrayHasKey($clave, $definicion['input_schema']['properties'], $clave);
        }

        $this->assertContains(self::HERRAMIENTA, array_column($servicio->build_tools(true, true, $this->dueno), 'name'), 'WhatsApp.');
        $this->assertContains(self::HERRAMIENTA, array_column($servicio->build_tools(true, false, $this->dueno, true), 'name'), 'La app.');

        $this->assertNotSame(\App\Http\Controllers\Helpers\asistente_ia\ProgresoIaHelper::POR_DEFECTO, \App\Http\Controllers\Helpers\asistente_ia\ProgresoIaHelper::etiqueta(self::HERRAMIENTA), 'Tiene su propio texto de progreso (no el genérico).');

        $metodo = new \ReflectionMethod(AsistenteIaService::class, 'es_lectura_sin_efectos');
        $metodo->setAccessible(true);

        $this->assertFalse($metodo->invoke($servicio, self::HERRAMIENTA), 'Guarda archivos: no es una lectura sin efectos.');
    }
}
