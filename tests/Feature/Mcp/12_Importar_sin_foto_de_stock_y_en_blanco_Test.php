<?php

namespace Tests\Feature\Mcp;

use App\Http\Controllers\Helpers\ArticleHelper;
use App\Http\Controllers\Helpers\asistente_ia\ExportacionDelSistemaIaHelper;
use App\Http\Controllers\Helpers\import\article\ArticleIndexCache;
use App\Models\AiConversation;
use App\Models\Article;
use App\Models\StockMovement;
use App\Services\AsistenteIa\Mcp\McpHerramientasDeExcel;
use Illuminate\Support\Facades\Cache;
use Tests\Feature\Mcp\Dobles\AyudasDeExcelPorMcp;

/**
 * Misión mcp-listas-excel, ronda 2 (revisión 1): lo que la importación por MCP NO debe pisar ni prometer.
 *
 *  - H1: reimportar por MCP el Excel que exporta el sistema NO aplica las columnas de stock que son una foto del momento de
 *    exportar («Stock actual» y la cantidad de cada depósito): deshacía las ventas hechas entre exportar e importar. Sólo se
 *    aplican si quien llama las mapea en `columnas`. La respuesta lista las salteadas en `columnas_ignoradas`.
 *  - H2: `permitir_valores_en_blanco` dice la verdad: hoy el motor sólo vacía el stock mínimo; otra clave no se calla, vuelve en
 *    `advertencias`.
 *  - Menor: `siguiente_paso` de la exportación sólo menciona estado_exportacion en el canal MCP.
 *
 * @group mcp
 *
 * IMPORTANTE: sintaxis de PHP 7.4 estricto.
 */
class Importar_sin_foto_de_stock_y_en_blanco_Test extends McpTestCase
{
    use AyudasDeExcelPorMcp;

    /** @var string La clave del dueño con el permiso «Puede importar Excel» prendido. */
    protected $token_con_permiso;

    protected function setUp(): void
    {
        parent::setUp();

        $this->preparar_excel_por_mcp();

        $this->crear_catalogo();

        $this->token_con_permiso = $this->clave_con_permiso();
    }

    protected function tearDown(): void
    {
        $this->limpiar_excel_por_mcp();

        parent::tearDown();
    }

    /**
     * 🔴 H1: exportar con stock 10 → una venta lo baja a 8 (con su movimiento) → reimportar el archivo TAL CUAL cambiando sólo el
     * costo: el costo nuevo se aplica, el stock sigue en 8 y la importación no crea ningún movimiento de stock.
     *
     * @test
     */
    public function reimportar_el_excel_del_sistema_no_deshace_las_ventas()
    {
        $articulo_id = $this->articulos_bulonera[0]->id;

        Article::where('id', $articulo_id)->update(['stock' => 10]);

        $hoja = $this->leer_hoja($this->excel_del_sistema_de_bulonera());

        $encabezados = $hoja[0];
        $columna_costo = array_search('Costo', $encabezados, true);
        $columna_codigo = array_search('Codigo de proveedor', $encabezados, true);
        $columna_stock = array_search('Stock actual', $encabezados, true);

        $this->assertNotFalse($columna_stock, 'El Excel del sistema trae «Stock actual».');

        // La foto del Excel dice 10.
        foreach ($hoja as $posicion => $fila) {
            if ($posicion > 0 && $fila[$columna_codigo] === 'BUL-1') {
                $this->assertEquals(10, (float) $fila[$columna_stock], 'La foto trae el stock de entonces.');
                $hoja[$posicion][$columna_costo] = 150;
            }
        }

        // Entre exportar e importar se vende: el stock baja a 8, con su movimiento, como lo hace una venta real.
        $this->app['auth']->forgetGuards();
        $this->actingAs($this->dueno, 'web');

        ArticleHelper::discountStock($articulo_id, 2, (object) ['id' => null, 'address_id' => null], null);

        $this->assertEquals(8, (float) Article::find($articulo_id)->stock, 'La venta bajó el stock a 8.');

        $movimientos_antes = StockMovement::count();

        // Se vuelve al pedido con bearer: el guard cachea al usuario del actingAs (McpTestCase::como_otro_cliente).
        $this->app['auth']->forgetGuards();
        $this->app['auth']->shouldUse('sanctum');

        $sesion = $this->inicializar($this->token_con_permiso);

        $respuesta = $this->llamar('importar_articulos_excel', [
            'archivo_base64' => $this->xlsx_en_base64($hoja),
            'proveedor'      => 'Bulonera',
        ], $sesion, $this->token_con_permiso);

        $resultado = $this->estructurado($respuesta);

        $this->assertArrayHasKey('import_id', $resultado, json_encode($resultado));

        $articulo = Article::find($articulo_id);

        $this->assertEquals(150, (float) $articulo->cost, 'El costo nuevo sí se aplicó.');
        $this->assertEquals(8, (float) $articulo->stock, 'El stock sigue en 8: la foto del Excel no lo pisa.');
        $this->assertSame($movimientos_antes, StockMovement::count(), 'La importación no crea movimientos de stock.');

        $claves = array_column($resultado['columnas_ignoradas'], 'clave');

        $this->assertContains('stock_actual', $claves, 'La respuesta dice qué columna salteó: ' . json_encode($resultado));
        $this->assertNotEmpty($resultado['columnas_ignoradas'][0]['motivo']);
    }

    /**
     * 🔴 H1: con `columnas` explícitas que incluyen stock_actual, el stock SÍ se aplica (quien llama lo pidió).
     *
     * @test
     */
    public function con_columnas_explicitas_el_stock_se_aplica()
    {
        $articulo_id = $this->articulos_bulonera[0]->id;

        $sesion = $this->inicializar($this->token_con_permiso);

        $respuesta = $this->llamar('importar_articulos_excel', [
            'archivo_base64' => $this->xlsx_en_base64([['Cod', 'Cant'], ['BUL-1', 20]]),
            'proveedor'      => 'Bulonera',
            'columnas'       => ['codigo_de_proveedor' => 'A', 'stock_actual' => 'B'],
        ], $sesion, $this->token_con_permiso);

        $resultado = $this->estructurado($respuesta);

        $this->assertArrayHasKey('import_id', $resultado, json_encode($resultado));
        $this->assertArrayNotHasKey('columnas_ignoradas', $resultado, 'Lo pedido en columnas no se saltea.');
        $this->assertEquals(20, (float) Article::find($articulo_id)->stock, 'El stock pedido explícitamente se aplicó.');
    }

    /**
     * 🔴 H2: una clave que el motor no puede vaciar no se calla: la respuesta trae `advertencias` que la nombran; la que sí se puede
     * (stock_minimo) no genera aviso. La descripción de la herramienta ya no promete vaciar la descripción.
     *
     * @test
     */
    public function permitir_valores_en_blanco_avisa_lo_que_no_se_vacia()
    {
        $sesion = $this->inicializar($this->token_con_permiso);

        $encabezados = ['Codigo de proveedor', 'Descripcion', 'Stock minimo', 'Costo'];

        $respuesta = $this->llamar('importar_articulos_excel', [
            'archivo_base64'             => $this->xlsx_en_base64([$encabezados, ['BUL-1', '', '', 101]]),
            'proveedor'                  => 'Bulonera',
            'permitir_valores_en_blanco' => ['descripcion', 'stock_minimo'],
        ], $sesion, $this->token_con_permiso);

        $resultado = $this->estructurado($respuesta);

        $this->assertArrayHasKey('import_id', $resultado, json_encode($resultado));
        $this->assertArrayHasKey('advertencias', $resultado, json_encode($resultado));

        $texto = implode(' ', $resultado['advertencias']);

        $this->assertStringContainsString('descripcion', $texto);
        $this->assertStringContainsString('no se vacía', $texto);
        $this->assertStringNotContainsString('«stock_minimo» no se vacía', $texto, 'El stock mínimo sí se puede vaciar.');

        $descripcion = '';

        foreach (McpHerramientasDeExcel::definiciones(true) as $definicion) {
            if ($definicion['name'] === 'importar_articulos_excel') {
                $descripcion = $definicion['description'] . json_encode($definicion['input_schema']);
            }
        }

        $this->assertStringContainsString('stock_minimo', $descripcion);
        $this->assertStringNotContainsString('["descripcion"]', $descripcion, 'La descripción de la tool no promete vaciar la descripción.');
    }

    /**
     * 🔴 Menor: `siguiente_paso` de exportar en formato sistema menciona estado_exportacion sólo en el canal MCP; en el chat o en WhatsApp
     * (donde esa tool no existe) apunta a la notificación con el botón Descargar.
     *
     * @test
     */
    public function el_siguiente_paso_de_la_exportacion_depende_del_canal()
    {
        $filtros = ['filtros' => [['campo' => 'proveedor', 'operador' => 'igual', 'valor' => 'Bulonera']]];

        $chat = new AiConversation(['user_id' => $this->dueno->id, 'auth_user_id' => $this->dueno->id, 'origen' => null]);

        $interno = ExportacionDelSistemaIaHelper::pedir($this->dueno->id, $chat, $filtros);

        $this->assertArrayHasKey('export_id', $interno, json_encode($interno));
        $this->assertStringNotContainsString('estado_exportacion', $interno['siguiente_paso'], 'En el chat esa tool no existe.');
        $this->assertStringContainsString('Descargar', $interno['siguiente_paso']);
    }
}
