<?php

namespace Tests\Feature\Mcp;

use App\Http\Controllers\Helpers\ArticleHelper;
use App\Http\Controllers\Helpers\import\article\ArticleIndexCache;
use App\Models\Address;
use App\Models\Article;
use App\Models\StockMovement;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Mcp\Dobles\AyudasDeExcelPorMcp;

/**
 * Misión mcp-listas-excel, ronda 3 (revisión 2, R2-1): `permitir_valores_en_blanco` por MCP se comporta IGUAL que la
 * pantalla con `vaciar_valores_en_blanco`, y un negocio CON depósitos (como Servian) reimporta su Excel del sistema sin
 * deshacer las ventas.
 *
 *  (1) La cantidad por depósito del Excel (foto del momento de exportar) no se reimporta y no crea movimientos; el Min y
 *      el Max del depósito (configuración) sí se aplican.
 *  (2) «Min <depósito>» vacío con la opción de `min_<depósito>` queda en null (la pantalla igual); sin la opción se conserva.
 *  (3) `descuentos` vacío con la opción borra los descuentos (la pantalla igual).
 *  (4) Avisos: una clave no vaciable pero mapeada y una clave ausente avisan; las vaciables no avisan nada.
 *
 * @group mcp
 *
 * IMPORTANTE: sintaxis de PHP 7.4 estricto.
 */
class Importar_con_depositos_y_en_blanco_Test extends McpTestCase
{
    use AyudasDeExcelPorMcp;

    /** @var string */
    protected $token_con_permiso;

    /** @var \App\Models\Address */
    protected $uno;

    /** @var \App\Models\Address */
    protected $dos;

    protected function setUp(): void
    {
        parent::setUp();

        $this->preparar_excel_por_mcp();

        $this->crear_catalogo();

        $this->token_con_permiso = $this->clave_con_permiso();

        $this->uno = Address::create(['street' => 'Deposito Uno', 'user_id' => $this->dueno->id]);
        $this->dos = Address::create(['street' => 'Deposito Dos', 'user_id' => $this->dueno->id]);

        // Cada artículo de la bulonera: 6 en el depósito uno y 4 en el dos (stock 10), con mínimo 2 / 1 y máximo 20 / 10.
        foreach ($this->articulos_bulonera as $articulo) {

            $articulo->addresses()->attach($this->uno->id, ['amount' => 6, 'stock_min' => 2, 'stock_max' => 20]);
            $articulo->addresses()->attach($this->dos->id, ['amount' => 4, 'stock_min' => 1, 'stock_max' => 10]);

            Article::where('id', $articulo->id)->update(['stock' => 10]);
        }
    }

    protected function tearDown(): void
    {
        $this->limpiar_excel_por_mcp();

        parent::tearDown();
    }

    /**
     * El pivote de un artículo con un depósito.
     *
     * @param  int  $articulo_id
     * @param  int  $deposito_id
     * @return object|null
     */
    protected function pivote($articulo_id, $deposito_id)
    {
        return DB::table('address_article')->where('article_id', $articulo_id)->where('address_id', $deposito_id)->first();
    }

    /**
     * Importa por MCP un Excel armado a mano.
     *
     * @param  array  $filas
     * @param  array  $extra
     * @return array  La respuesta estructurada de la tool.
     */
    protected function importar_por_mcp(array $filas, array $extra = [])
    {
        $this->app['auth']->forgetGuards();
        $this->app['auth']->shouldUse('sanctum');

        $sesion = $this->inicializar($this->token_con_permiso);

        return $this->estructurado($this->llamar('importar_articulos_excel', array_merge([
            'archivo_base64' => $this->xlsx_en_base64($filas),
            'proveedor'      => 'Bulonera',
        ], $extra), $sesion, $this->token_con_permiso));
    }

    /**
     * Importa el mismo Excel por la pantalla con la casilla «Las celdas vacías borran el dato cargado» prendida.
     *
     * @param  array  $filas
     * @return void
     */
    protected function importar_por_la_pantalla_con_blancos(array $filas)
    {
        Cache::flush();
        ArticleIndexCache::reset_runtime_de_tests();

        $ruta = $this->xlsx_en_disco($filas);
        $relativa = 'imported_files/pantalla_' . uniqid() . '.xlsx';

        if (!is_dir(storage_path('app/imported_files'))) {
            mkdir(storage_path('app/imported_files'), 0777, true);
        }

        copy($ruta, storage_path('app/' . $relativa));

        $this->app['auth']->forgetGuards();

        $this->actingAs($this->dueno, 'web');

        $this->postJson('/api/ai-excel-import/import', [
            'excel_path'                  => $relativa,
            'model'                       => 'article',
            'columns'                     => $this->columnas_por_encabezado($filas[0]),
            'start_row'                   => 2,
            'finish_row'                  => 1000000,
            'provider_id'                 => $this->bulonera->id,
            'create_and_edit'             => false,
            'vaciar_valores_en_blanco'    => true,
            'registrar_art_cre'           => true,
            'registrar_art_act'           => true,
            'actualizar_por_provider_code' => true,
            'actualizar_proveedor'        => false,
            'permitir_provider_code_repetido'                    => false,
            'permitir_provider_code_repetido_en_multi_providers' => false,
            'actualizar_articulos_de_otro_proveedor'             => false,
        ])->assertStatus(200);
    }

    /**
     * 🔴 (1) Exportar → venta en el depósito uno → reimportar el Excel del sistema tal cual (con otro costo y otro Min/Max): la cantidad
     * por depósito NO cambia, no hay movimientos de stock nuevos y el Min/Max cambiados SÍ se aplican.
     *
     * @test
     */
    public function reimportar_con_depositos_no_toca_las_cantidades_y_aplica_min_y_max()
    {
        $articulo_id = $this->articulos_bulonera[0]->id;

        $hoja = $this->leer_hoja($this->excel_del_sistema_de_bulonera());

        $encabezados = $hoja[0];

        foreach (['Deposito Uno', 'Min Deposito Uno', 'Max Deposito Uno', 'Costo'] as $titulo) {
            $this->assertNotFalse(array_search($titulo, $encabezados, true), 'El Excel del sistema trae «' . $titulo . '».');
        }

        $c_codigo = array_search('Codigo de proveedor', $encabezados, true);

        foreach ($hoja as $posicion => $fila) {
            if ($posicion > 0 && $fila[$c_codigo] === 'BUL-1') {
                $hoja[$posicion][array_search('Costo', $encabezados, true)] = 150;
                $hoja[$posicion][array_search('Min Deposito Uno', $encabezados, true)] = 3;
                $hoja[$posicion][array_search('Max Deposito Uno', $encabezados, true)] = 30;
            }
        }

        // Entre exportar e importar se vende en el depósito uno: queda en 4.
        $this->app['auth']->forgetGuards();
        $this->actingAs($this->dueno, 'web');

        ArticleHelper::discountStock($articulo_id, 2, (object) ['id' => null, 'address_id' => $this->uno->id], null);

        $this->assertEquals(4, (float) $this->pivote($articulo_id, $this->uno->id)->amount, 'La venta bajó el depósito uno a 4.');

        $movimientos = StockMovement::count();

        $resultado = $this->importar_por_mcp($hoja);

        $this->assertArrayHasKey('import_id', $resultado, json_encode($resultado));

        $this->assertEquals(150, (float) Article::find($articulo_id)->cost);
        $this->assertEquals(4, (float) $this->pivote($articulo_id, $this->uno->id)->amount, 'La cantidad por depósito del Excel (6) no se reimporta.');
        $this->assertEquals(4, (float) $this->pivote($articulo_id, $this->dos->id)->amount);
        $this->assertEquals(3, (float) $this->pivote($articulo_id, $this->uno->id)->stock_min, 'El mínimo es configuración: se aplica.');
        $this->assertEquals(30, (float) $this->pivote($articulo_id, $this->uno->id)->stock_max, 'El máximo es configuración: se aplica.');
        $this->assertSame($movimientos, StockMovement::count(), 'La importación no crea movimientos de stock.');

        $this->assertContains('deposito_uno', array_column($resultado['columnas_ignoradas'], 'clave'), json_encode($resultado));
    }

    /**
     * 🔴 (2) «Min Deposito Uno» vacío: sin la opción se conserva; con `min_deposito_uno` queda en null, igual que la pantalla con
     * `vaciar_valores_en_blanco`. Ningún aviso, porque el motor sí lo vacía.
     *
     * @test
     */
    public function el_minimo_por_deposito_se_vacia_como_en_la_pantalla()
    {
        $encabezados = ['Codigo de proveedor', 'Min Deposito Uno', 'Costo'];

        $sin_opcion = $this->importar_por_mcp([$encabezados, ['BUL-1', '', 101]]);

        $this->assertArrayHasKey('import_id', $sin_opcion, json_encode($sin_opcion));
        $this->assertEquals(2, (float) $this->pivote($this->articulos_bulonera[0]->id, $this->uno->id)->stock_min, 'Sin la opción se conserva.');

        $con_opcion = $this->importar_por_mcp([$encabezados, ['BUL-2', '', 102]], ['permitir_valores_en_blanco' => ['min_deposito_uno']]);

        $this->assertArrayHasKey('import_id', $con_opcion, json_encode($con_opcion));
        $this->assertArrayNotHasKey('advertencias', $con_opcion, 'El motor vacía min_<depósito>: nada que avisar.');

        $por_mcp = $this->pivote($this->articulos_bulonera[1]->id, $this->uno->id)->stock_min;

        $this->assertNull($por_mcp, 'Con la opción queda en null.');

        $this->importar_por_la_pantalla_con_blancos([$encabezados, ['BUL-3', '', 103]]);

        $this->assertSame($por_mcp, $this->pivote($this->articulos_bulonera[2]->id, $this->uno->id)->stock_min, 'MCP y pantalla dejan lo mismo.');
    }

    /**
     * 🔴 (3) `descuentos` vacío con la opción borra los descuentos del artículo, igual que la pantalla; sin la opción se conservan.
     *
     * @test
     */
    public function los_descuentos_se_vacian_como_en_la_pantalla()
    {
        foreach ($this->articulos_bulonera as $articulo) {
            // Tagueado al proveedor y gobernado por su ficha: es el descuento que el importador con proveedor fijo administra.
            DB::table('article_discounts')->insert(['article_id' => $articulo->id, 'percentage' => 10, 'amount' => null, 'provider_id' => $this->bulonera->id, 'origen' => 'ficha_proveedor']);
        }

        $encabezados = ['Codigo de proveedor', 'Descuentos', 'Costo'];

        $this->importar_por_mcp([$encabezados, ['BUL-1', '', 101]]);

        Cache::flush();
        ArticleIndexCache::reset_runtime_de_tests();

        $this->assertSame(1, DB::table('article_discounts')->where('article_id', $this->articulos_bulonera[0]->id)->count(), 'Sin la opción se conservan.');

        $con_opcion = $this->importar_por_mcp([$encabezados, ['BUL-2', '', 102]], ['permitir_valores_en_blanco' => ['descuentos']]);

        $this->assertArrayNotHasKey('advertencias', $con_opcion, json_encode($con_opcion));

        $por_mcp = DB::table('article_discounts')->where('article_id', $this->articulos_bulonera[1]->id)->count();

        $this->assertSame(0, $por_mcp, 'Con la opción se borran.');

        $this->importar_por_la_pantalla_con_blancos([$encabezados, ['BUL-3', '', 103]]);

        $this->assertSame($por_mcp, DB::table('article_discounts')->where('article_id', $this->articulos_bulonera[2]->id)->count(), 'MCP y pantalla dejan lo mismo.');
    }

    /**
     * 🔴 (4) Avisos veraces: una clave mapeada que el motor no vacía (descripcion) y una ausente del Excel avisan; las vaciables
     * (stock_minimo, min_<depósito>, descuentos) no.
     *
     * @test
     */
    public function los_avisos_dicen_la_verdad()
    {
        $encabezados = ['Codigo de proveedor', 'Descripcion', 'Stock minimo', 'Min Deposito Uno', 'Descuentos', 'Costo'];

        $resultado = $this->importar_por_mcp([$encabezados, ['BUL-1', '', '', '', '', 101]], [
            'permitir_valores_en_blanco' => ['descripcion', 'marca', 'stock_minimo', 'min_deposito_uno', 'descuentos'],
        ]);

        $this->assertArrayHasKey('advertencias', $resultado, json_encode($resultado));

        $avisos = $resultado['advertencias'];

        $de = function ($clave) use ($avisos) {
            return array_values(array_filter($avisos, function ($aviso) use ($clave) {
                return strpos($aviso, '«' . $clave . '»') !== false;
            }));
        };

        $this->assertCount(1, $de('descripcion'));
        $this->assertStringContainsString('no borra', $de('descripcion')[0]);
        $this->assertCount(1, $de('marca'));
        $this->assertStringContainsString('no está en el Excel', $de('marca')[0]);

        foreach (['stock_minimo', 'min_deposito_uno', 'descuentos'] as $vaciable) {
            $this->assertCount(0, $de($vaciable), 'No se avisa nada falso de «' . $vaciable . '»: ' . json_encode($avisos));
        }
    }
}
