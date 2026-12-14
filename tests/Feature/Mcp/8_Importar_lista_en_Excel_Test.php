<?php

namespace Tests\Feature\Mcp;

use App\Http\Controllers\Helpers\ArticleHelper;
use App\Http\Controllers\Helpers\import\article\ArticleIndexCache;
use App\Http\Controllers\Helpers\import\article\ProviderImportMappingHelper;
use App\Models\Article;
use App\Models\ImportHistory;
use App\Models\ProviderImportMapping;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;
use Tests\Feature\Mcp\Dobles\AyudasDeExcelPorMcp;

/**
 * Misión mcp-listas-excel — IMPORTAR una lista en Excel desde un cliente MCP (CA5 a CA10 del plan).
 *
 * La otra mitad del pedido de Servian: después de bajar la lista de su proveedor y procesarla, la automatización de
 * Claude «le envía ese Excel al sistema para importarse a través del MCP». Eso es `importar_articulos_excel` (una
 * tool nueva, que sólo ve y puede usar una clave con el permiso «Puede importar Excel») y `estado_importacion`
 * (de lectura, siempre visible), que cuenta cómo salió: creados, actualizados y las filas con observaciones.
 *
 * 🔴 EL MODO DE FALLA QUE TAPA: una importación por MCP que NO sea la de la pantalla (otras reglas de precio, otro
 * mapeo de columnas, sin historial), que cree artículos cuando la automatización sólo quería actualizar costos, que
 * deje importar a una clave sin el permiso, que pise una importación en curso o que se pueda disparar cien veces por
 * hora (el incidente de noviembre de Servian: 31.934 pedidos en 5 horas).
 *
 * 🔴 SIN IMPORTAR POR LA PANTALLA EN EL MISMO TEST QUE EL BEARER sin `forgetGuards()`: después de un request con
 * token el guard cachea al usuario (McpTestCase::como_otro_cliente).
 *
 * La cola es `sync` (phpunit.xml): la importación completa corre dentro del pedido, como en tests/Import.
 *
 * @group mcp
 *
 * IMPORTANTE: sintaxis de PHP 7.4 estricto.
 */
class Importar_lista_en_Excel_Test extends McpTestCase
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
     * Importa un Excel armado con las filas dadas, con la clave que tiene el permiso, y devuelve el `import_id`
     * (sin probar nada más: lo usan los tests que miden otra cosa).
     *
     * @param  string  $sesion
     * @param  array  $filas
     * @param  array  $extra  Argumentos de más de la tool.
     * @return \Illuminate\Testing\TestResponse
     */
    protected function importar($sesion, array $filas, array $extra = [])
    {
        return $this->llamar('importar_articulos_excel', array_merge([
            'archivo_base64' => $this->xlsx_en_base64($filas),
            'proveedor'      => 'Bulonera',
        ], $extra), $sesion, $this->token_con_permiso);
    }

    /**
     * El estado de una importación, ya decodificado.
     *
     * @param  string  $sesion
     * @param  int  $import_id
     * @return array
     */
    protected function estado_de($sesion, $import_id)
    {
        return $this->estructurado($this->llamar('estado_importacion', ['import_id' => $import_id], $sesion, $this->token_con_permiso));
    }

    /**
     * 🔴 CA5: con el permiso, el Excel DEL SISTEMA (con un costo cambiado) se importa por MCP sin mapear nada
     * —las columnas salen de los encabezados— y el artículo queda igual que si lo hubiera importado la pantalla con
     * las mismas opciones: mismo costo, mismo precio final. La importación queda en el historial con el origen
     * «MCP: clave de <persona>» y la lista del historial lo devuelve.
     *
     * @test
     */
    public function importar_el_excel_del_sistema_actualiza_igual_que_la_pantalla()
    {
        $hoja = $this->leer_hoja($this->excel_del_sistema_de_bulonera());

        $encabezados = $hoja[0];
        $columna_costo = array_search('Costo', $encabezados, true);
        $columna_codigo = array_search('Codigo de proveedor', $encabezados, true);

        $this->assertNotFalse($columna_costo, 'El Excel del sistema trae la columna Costo.');
        $this->assertNotFalse($columna_codigo, 'El Excel del sistema trae la columna Codigo de proveedor.');

        // La automatización cambia el costo del primer artículo (100 → 150) y deja el resto igual.
        foreach ($hoja as $posicion => $fila) {
            if ($posicion > 0 && $fila[$columna_codigo] === 'BUL-1') {
                $hoja[$posicion][$columna_costo] = 150;
            }
        }

        $ajustado = $this->xlsx_en_disco($hoja);

        $articulo_id = $this->articulos_bulonera[0]->id;
        $precio_original = (float) Article::find($articulo_id)->final_price;

        $sesion = $this->inicializar($this->token_con_permiso);

        $respuesta = $this->llamar('importar_articulos_excel', [
            'archivo_base64' => base64_encode(file_get_contents($ajustado)),
            'proveedor'      => 'Bulonera',
        ], $sesion, $this->token_con_permiso);

        $resultado = $this->estructurado($respuesta);

        $this->assertTrue($respuesta->json('result.isError') !== true, 'No tenía que ser un error: ' . $respuesta->getContent());
        $this->assertArrayHasKey('import_id', $resultado, 'Devuelve el id de la importación: ' . json_encode($resultado));

        $import_id = (int) $resultado['import_id'];

        $estado = $this->estado_de($sesion, $import_id);

        $this->assertSame('terminada', $estado['estado'], json_encode($estado));
        $this->assertGreaterThanOrEqual(1, (int) $estado['actualizados']);
        $this->assertSame(0, (int) $estado['creados'], 'Por defecto sólo actualiza.');

        $por_mcp = Article::find($articulo_id);

        $this->assertEquals(150, (float) $por_mcp->cost);
        $this->assertNotEquals($precio_original, (float) $por_mcp->final_price, 'El costo cambió, el precio final se recalculó.');

        $historial = ImportHistory::find($import_id);

        $this->assertSame('MCP: clave de Dueño MCP', $historial->origen);
        $this->assertSame($this->dueno->id, (int) $historial->employee_id, 'Quien la hizo: la persona de la clave.');

        // La pantalla: el mismo artículo vuelve a su costo original y se importa el MISMO archivo con las mismas opciones.
        $precio_por_mcp = (float) $por_mcp->final_price;

        Article::where('id', $articulo_id)->update(['cost' => 100]);

        ArticleHelper::setFinalPrice(Article::find($articulo_id)->refresh(), $this->dueno->id);

        $this->assertEquals($precio_original, (float) Article::find($articulo_id)->final_price, 'El artículo volvió a su estado inicial.');

        Cache::flush();
        ArticleIndexCache::reset_runtime_de_tests();

        $de_la_pantalla = $this->importar_por_la_pantalla($ajustado, $this->columnas_por_encabezado($encabezados), $this->bulonera->id);

        $por_la_pantalla = Article::find($articulo_id);

        $this->assertEquals(150, (float) $por_la_pantalla->cost);
        $this->assertEquals($precio_por_mcp, (float) $por_la_pantalla->final_price, 'MCP y pantalla dejan el mismo precio final.');

        // El historial de la pantalla devuelve el origen: el de MCP lo trae y el de la pantalla va en null.
        $listado = collect($this->getJson('api/import-history/article')->assertStatus(200)->json('models'))->keyBy('id');

        $this->assertSame('MCP: clave de Dueño MCP', $listado[$import_id]['origen'] ?? null, 'El listado devuelve el origen.');
        $this->assertArrayHasKey('origen', $listado[$de_la_pantalla->id], 'La columna viaja siempre.');
        $this->assertNull($listado[$de_la_pantalla->id]['origen']);
    }

    /**
     * 🔴 CA6 (a): por defecto la importación sólo ACTUALIZA: una fila con un código de proveedor nuevo no crea nada;
     * con `crear_nuevos: true` crea el artículo.
     *
     * @test
     */
    public function solo_actualizar_no_crea_y_crear_nuevos_crea()
    {
        $sesion = $this->inicializar($this->token_con_permiso);

        $filas = [
            ['Codigo de proveedor', 'Nombre', 'Costo'],
            ['BUL-1', 'Tornillo 1', 111],
            ['NUEVO-9', 'Artículo nuevo', 50],
        ];

        $antes = Article::where('user_id', $this->dueno->id)->count();

        $primera = $this->estructurado($this->importar($sesion, $filas));

        $this->assertArrayHasKey('import_id', $primera, json_encode($primera));

        $this->assertSame($antes, Article::where('user_id', $this->dueno->id)->count(), 'Sin crear_nuevos no se crea ningún artículo.');
        $this->assertEquals(111, (float) Article::find($this->articulos_bulonera[0]->id)->cost, 'Pero el existente sí se actualiza.');
        $this->assertNull(Article::where('user_id', $this->dueno->id)->where('provider_code', 'NUEVO-9')->first());

        $segunda = $this->estructurado($this->importar($sesion, $filas, ['crear_nuevos' => true]));

        $this->assertArrayHasKey('import_id', $segunda, json_encode($segunda));

        $this->assertSame($antes + 1, Article::where('user_id', $this->dueno->id)->count(), 'Con crear_nuevos se crea 1.');
        $this->assertNotNull(Article::where('user_id', $this->dueno->id)->where('provider_code', 'NUEVO-9')->first());
    }

    /**
     * 🔴 CA6 (b): `columnas` explícitas ({clave del sistema: letra o número 1-based}) sobre un Excel cuyos
     * encabezados no son los del sistema.
     *
     * @test
     */
    public function columnas_explicitas()
    {
        $sesion = $this->inicializar($this->token_con_permiso);

        $con_letras = $this->estructurado($this->importar($sesion, [
            ['Cod', 'Precio lista'],
            ['BUL-2', 222],
        ], ['columnas' => ['codigo_de_proveedor' => 'A', 'costo' => 'B']]));

        $this->assertArrayHasKey('import_id', $con_letras, json_encode($con_letras));
        $this->assertEquals(222, (float) Article::find($this->articulos_bulonera[1]->id)->cost, 'Columnas por letra.');

        $con_numeros = $this->estructurado($this->importar($sesion, [
            ['Cod', 'Precio lista'],
            ['BUL-3', 333],
        ], ['columnas' => ['codigo_de_proveedor' => 1, 'costo' => 2]]));

        $this->assertArrayHasKey('import_id', $con_numeros, json_encode($con_numeros));
        $this->assertEquals(333, (float) Article::find($this->articulos_bulonera[2]->id)->cost, 'Columnas por número (1-based).');
    }

    /**
     * 🔴 CA6 (c): con `usar_configuracion_del_proveedor` y una configuración guardada del proveedor (la «plantilla
     * guardada» del import con IA: `Cod` → código de proveedor, `Costo` → costo), una lista con los encabezados del
     * proveedor se importa sin mandar `columnas`. Sin configuración guardada se rechaza y lo explica.
     *
     * @test
     */
    public function configuracion_guardada_del_proveedor()
    {
        $encabezados = ['Cod', 'Costo'];

        ProviderImportMapping::create([
            'user_id'        => $this->dueno->id,
            'model_name'     => 'article',
            'provider_id'    => $this->bulonera->id,
            'headers_hash'   => ProviderImportMappingHelper::firma_de_encabezados($encabezados),
            'header_row'     => 1,
            'column_mapping' => [
                ['excel_column' => 'Cod', 'excel_column_normalizada' => 'cod', 'excel_column_index' => 0, 'excel_column_letter' => 'A', 'system_property' => 'codigo_de_proveedor', 'corregida' => false],
                ['excel_column' => 'Costo', 'excel_column_normalizada' => 'costo', 'excel_column_index' => 1, 'excel_column_letter' => 'B', 'system_property' => 'costo', 'corregida' => false],
            ],
            'columnas_corregidas' => 0,
            'veces_usado'         => 1,
            'ultimo_uso_at'       => now(),
        ]);

        $sesion = $this->inicializar($this->token_con_permiso);

        $resultado = $this->estructurado($this->importar($sesion, [
            $encabezados,
            ['BUL-1', 177],
        ], ['usar_configuracion_del_proveedor' => true]));

        $this->assertArrayHasKey('import_id', $resultado, json_encode($resultado));
        $this->assertEquals(177, (float) Article::find($this->articulos_bulonera[0]->id)->cost, 'Se usó la configuración guardada de Bulonera.');

        // "Otra" no tiene configuración guardada: rechazo que lo explica, sin dejar historial.
        $antes = ImportHistory::where('user_id', $this->dueno->id)->count();

        $sin_configuracion = $this->importar($sesion, [
            $encabezados,
            ['OTR-1', 15],
        ], ['proveedor' => 'Otra', 'usar_configuracion_del_proveedor' => true]);

        $this->assertEsErrorQueDice($sin_configuracion, 'configuraci');

        $this->assertSame($antes, ImportHistory::where('user_id', $this->dueno->id)->count());
        $this->assertEquals(10, (float) Article::find($this->articulos_otra[0]->id)->cost);
    }

    /**
     * 🔴 CA6 (d) (enmienda del Coordinador, 10/12): el motor compartido sólo vacía el stock mínimo
     * (`ActualizarBBDD::COLUMNAS_QUE_ACEPTAN_NULL`), igual que la pantalla con la casilla prendida.
     * (1) Sin la opción, una celda vacía de «Stock minimo» conserva el mínimo del artículo.
     * (2) Con `permitir_valores_en_blanco: ["stock_minimo"]` lo deja en null.
     * (3) Guarda: con `["descripcion"]` la descripción queda como la deja la pantalla con `vaciar_valores_en_blanco`.
     *
     * @test
     */
    public function valores_en_blanco()
    {
        $sesion = $this->inicializar($this->token_con_permiso);

        // Los dos artículos arrancan con un mínimo general cargado.
        Article::whereIn('id', [$this->articulos_bulonera[0]->id, $this->articulos_bulonera[1]->id])->update(['stock_min' => 5]);

        $encabezados = ['Codigo de proveedor', 'Stock minimo', 'Costo'];

        // (1) Sin la opción: el costo se actualiza y el mínimo se conserva.
        $sin_opcion = $this->estructurado($this->importar($sesion, [$encabezados, ['BUL-1', '', 101]]));

        $this->assertArrayHasKey('import_id', $sin_opcion, json_encode($sin_opcion));

        $conservado = Article::find($this->articulos_bulonera[0]->id);

        $this->assertEquals(101, (float) $conservado->cost, 'El costo sí se actualizó.');
        $this->assertEquals(5, (float) $conservado->stock_min, 'Sin la opción, una celda vacía no borra el stock mínimo.');

        // (2) Con la opción: el costo se actualiza y el mínimo queda en null.
        $con_opcion = $this->estructurado($this->importar($sesion, [$encabezados, ['BUL-2', '', 102]], ['permitir_valores_en_blanco' => ['stock_minimo']]));

        $this->assertArrayHasKey('import_id', $con_opcion, json_encode($con_opcion));

        $vaciado = Article::find($this->articulos_bulonera[1]->id);

        $this->assertEquals(102, (float) $vaciado->cost);
        $this->assertNull($vaciado->stock_min, 'Con la opción, la celda vacía deja el stock mínimo en null.');

        // (3) Guarda con la descripción: lo que deja MCP es lo mismo que deja la pantalla con la casilla prendida.
        $articulo_id = $this->articulos_bulonera[2]->id;
        $original = Article::find($articulo_id)->descripcion;

        $encabezados_descripcion = ['Codigo de proveedor', 'Descripcion', 'Costo'];
        $filas = [$encabezados_descripcion, ['BUL-3', '', 103]];

        $por_mcp = $this->estructurado($this->importar($sesion, $filas, ['permitir_valores_en_blanco' => ['descripcion']]));

        $this->assertArrayHasKey('import_id', $por_mcp, json_encode($por_mcp));

        $descripcion_por_mcp = Article::find($articulo_id)->descripcion;

        // El artículo vuelve a su estado inicial y se importa el MISMO archivo por la pantalla, con la casilla prendida.
        Article::where('id', $articulo_id)->update(['descripcion' => $original, 'cost' => 100]);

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
            'columns'                     => $this->columnas_por_encabezado($encabezados_descripcion),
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

        $this->assertSame(
            Article::find($articulo_id)->descripcion,
            $descripcion_por_mcp,
            'MCP y pantalla dejan la misma descripción.'
        );
    }

    /**
     * 🔴 CA7: `estado_importacion` cuenta las filas con observaciones: dos filas del mismo código de proveedor en el
     * Excel dejan una «fila sobrescrita» (la 2 la pisa la 3), que no cuenta como error.
     *
     * @test
     */
    public function estado_importacion_informa_filas_con_observaciones()
    {
        $sesion = $this->inicializar($this->token_con_permiso);

        $resultado = $this->estructurado($this->importar($sesion, [
            ['Codigo de proveedor', 'Costo'],
            ['BUL-1', 120],
            ['BUL-1', 130],
        ]));

        $this->assertArrayHasKey('import_id', $resultado, json_encode($resultado));

        $estado = $this->estado_de($sesion, (int) $resultado['import_id']);

        $this->assertSame('terminada', $estado['estado'], json_encode($estado));
        $this->assertGreaterThanOrEqual(1, (int) $estado['total_observaciones']);

        $sobrescritas = array_values(array_filter($estado['filas_con_observaciones'], function ($observacion) {
            return $observacion['tipo'] === 'fila_sobrescrita';
        }));

        $this->assertNotEmpty($sobrescritas, 'Una fila sobrescrita: ' . json_encode($estado['filas_con_observaciones']));
        $this->assertSame(2, (int) $sobrescritas[0]['fila']);
        $this->assertSame(3, (int) $sobrescritas[0]['fila_ganadora']);
        $this->assertFalse($sobrescritas[0]['cuenta_como_error'], 'Una fila sobrescrita es informativa, no un error.');

        $this->assertEquals(130, (float) Article::find($this->articulos_bulonera[0]->id)->cost, 'Gana la última fila.');
    }

    /**
     * CA7: una importación que falló se informa como `fallo` con el `motivo` que dejó el sistema.
     *
     * @test
     */
    public function estado_importacion_fallida()
    {
        $fallida = ImportHistory::create([
            'user_id'       => $this->dueno->id,
            'employee_id'   => $this->dueno->id,
            'model_name'    => 'article',
            'status'        => 'fallo',
            'error_message' => 'El archivo no se pudo leer',
        ]);

        $sesion = $this->inicializar($this->token_con_permiso);

        $estado = $this->estado_de($sesion, $fallida->id);

        $this->assertSame('fallo', $estado['estado']);
        $this->assertSame('El archivo no se pudo leer', $estado['motivo']);
    }

    /**
     * 🔴 CA4 (importar): `estado_importacion` traduce los estados del sistema (en_preparacion → pendiente, en_proceso,
     * terminado → terminada), devuelve los contadores, no encola nada, no toca el catálogo, hace pocas consultas y no
     * revela las importaciones de otro negocio (un id ajeno dice lo mismo que uno inexistente).
     *
     * @test
     */
    public function estado_importacion_no_dispara_trabajo_y_no_revela_ajenas()
    {
        $en_preparacion = ImportHistory::create(['user_id' => $this->dueno->id, 'employee_id' => $this->dueno->id, 'model_name' => 'article', 'status' => 'en_preparacion']);
        $en_proceso = ImportHistory::create(['user_id' => $this->dueno->id, 'employee_id' => $this->dueno->id, 'model_name' => 'article', 'status' => 'en_proceso', 'total_chunks' => 4, 'processed_chunks' => 1]);
        $terminada = ImportHistory::create([
            'user_id' => $this->dueno->id, 'employee_id' => $this->dueno->id, 'model_name' => 'article', 'status' => 'terminado',
            'created_models' => 2, 'updated_models' => 5, 'filas_procesadas' => 7, 'articles_match' => 5, 'total_chunks' => 4, 'processed_chunks' => 4,
        ]);
        $ajena = ImportHistory::create(['user_id' => $this->segundo_dueno->id, 'employee_id' => $this->segundo_dueno->id, 'model_name' => 'article', 'status' => 'terminado']);

        $inexistente = (int) ImportHistory::max('id') + 1000;

        Queue::fake();

        $sesion = $this->inicializar($this->token_con_permiso);

        $pendiente = $this->estado_de($sesion, $en_preparacion->id);
        $this->assertSame('pendiente', $pendiente['estado']);
        $this->assertSame(60, (int) $pendiente['volver_a_consultar_en_segundos']);

        $this->como_otro_cliente();

        $corriendo = $this->estado_de($sesion, $en_proceso->id);
        $this->assertSame('en_proceso', $corriendo['estado']);
        $this->assertSame(60, (int) $corriendo['volver_a_consultar_en_segundos']);
        $this->assertEquals(['procesados' => 1, 'total' => 4], $corriendo['lotes']);

        $this->como_otro_cliente();

        $medicion = $this->consultas_de(function () use ($sesion, $terminada) {
            return $this->llamar('estado_importacion', ['import_id' => $terminada->id], $sesion, $this->token_con_permiso);
        });

        $fin = $this->estructurado($medicion['respuesta']);

        $this->assertSame('terminada', $fin['estado']);
        $this->assertSame(2, (int) $fin['creados']);
        $this->assertSame(5, (int) $fin['actualizados']);
        $this->assertSame(7, (int) $fin['filas_procesadas']);
        $this->assertSame(5, (int) $fin['coincidencias']);
        $this->assertEquals(['procesados' => 4, 'total' => 4], $fin['lotes']);
        $this->assertNotSame(60, $fin['volver_a_consultar_en_segundos'] ?? null, 'Terminada: no hace falta volver a preguntar.');
        $this->assertLessThanOrEqual(4, $medicion['de_la_tool'], 'A lo sumo 4 consultas a las tablas de la tool.');
        $this->assertSame(0, $medicion['sobre_articulos'], 'Preguntar el estado no toca el catálogo.');

        $this->como_otro_cliente();

        $de_otro_negocio = $this->llamar('estado_importacion', ['import_id' => $ajena->id], $sesion, $this->token_con_permiso);

        $this->como_otro_cliente();

        $que_no_existe = $this->llamar('estado_importacion', ['import_id' => $inexistente], $sesion, $this->token_con_permiso);

        foreach ([$de_otro_negocio, $que_no_existe] as $respuesta) {
            $this->assertRechazado($respuesta, 'No encontré esa importación en este negocio.');
        }

        Queue::assertNothingPushed();
    }

    /**
     * 🔴 CA8: una clave SIN el permiso no ve `importar_articulos_excel` en `tools/list` (sí ve las dos de estado) y,
     * si la llama igual, recibe el error JSON-RPC -32602 que nombra «Puede importar Excel»; no se crea ninguna
     * importación ni archivo.
     *
     * @test
     */
    public function sin_permiso_no_aparece_y_la_llamada_se_rechaza()
    {
        $nombres = array_column($this->rpc('tools/list')->assertStatus(200)->json('result.tools'), 'name');

        $this->assertNotContains('importar_articulos_excel', $nombres, 'Sin el permiso la tool ni se ofrece.');
        $this->assertContains('estado_exportacion', $nombres);
        $this->assertContains('estado_importacion', $nombres);

        $this->como_otro_cliente();

        $sesion = $this->inicializar();

        $antes_historiales = ImportHistory::where('user_id', $this->dueno->id)->count();
        $antes_archivos = $this->archivos_importados();

        $respuesta = $this->llamar('importar_articulos_excel', [
            'archivo_base64' => $this->xlsx_en_base64([['Codigo de proveedor', 'Costo'], ['BUL-1', 999]]),
            'proveedor'      => 'Bulonera',
        ], $sesion);

        $this->assertSame(-32602, $respuesta->json('error.code'), $respuesta->getContent());
        $this->assertStringContainsString('Puede importar Excel', (string) $respuesta->json('error.message'));

        $this->assertSame($antes_historiales, ImportHistory::where('user_id', $this->dueno->id)->count(), 'No se creó ninguna importación.');
        $this->assertSame($antes_archivos, $this->archivos_importados(), 'Ni se guardó ningún archivo.');
        $this->assertEquals(100, (float) Article::find($this->articulos_bulonera[0]->id)->cost);
    }

    /**
     * 🔴 CA8: la sesión del sistema (cookie, sin clave) que habla con el MCP tampoco ve la tool de importar: el permiso
     * es de la CLAVE, y una cookie no es una clave.
     *
     * @test
     */
    public function una_sesion_por_cookie_no_ve_importar()
    {
        $this->actingAs($this->dueno, 'web');

        $respuesta = $this->postJson('api/mcp', $this->mensaje('tools/list'));

        $respuesta->assertStatus(200);

        $nombres = array_column($respuesta->json('result.tools'), 'name');

        $this->assertContains('estado_exportacion', $nombres, 'La cookie ve el listado normal (con las tools de estado).');
        $this->assertNotContains('importar_articulos_excel', $nombres, 'Pero no la de importar.');
    }

    /**
     * 🔴 CA8 + CA10: con el permiso, `importar_articulos_excel` aparece como ÚLTIMA tool, detrás de las dos de estado,
     * y el listado sin permiso es un prefijo exacto del listado con permiso. Las de estado son de sólo lectura y la de
     * importar está marcada como destructiva.
     *
     * @test
     */
    public function con_permiso_aparece_al_final()
    {
        $sin_permiso = $this->rpc('tools/list')->assertStatus(200)->json('result.tools');

        $this->como_otro_cliente();

        $con_permiso = $this->rpc('tools/list', [], 2, $this->token_con_permiso)->assertStatus(200)->json('result.tools');

        $nombres_sin = array_column($sin_permiso, 'name');
        $nombres_con = array_column($con_permiso, 'name');

        $this->assertSame(['estado_exportacion', 'estado_importacion'], array_slice($nombres_sin, -2), 'Sin permiso terminan las dos de estado.');
        $this->assertSame(array_merge($nombres_sin, ['importar_articulos_excel']), $nombres_con, 'Con permiso: el mismo listado y UNA más, al final.');

        $por_nombre = [];

        foreach ($con_permiso as $tool) {
            $por_nombre[$tool['name']] = $tool;
        }

        $this->assertTrue($por_nombre['estado_exportacion']['annotations']['readOnlyHint']);
        $this->assertTrue($por_nombre['estado_importacion']['annotations']['readOnlyHint']);
        $this->assertTrue($por_nombre['importar_articulos_excel']['annotations']['destructiveHint']);
        $this->assertFalse($por_nombre['importar_articulos_excel']['annotations']['readOnlyHint']);

        $propiedades = array_keys($por_nombre['importar_articulos_excel']['inputSchema']['properties']);

        foreach (['archivo_base64', 'url', 'proveedor', 'crear_nuevos', 'columnas', 'usar_configuracion_del_proveedor', 'permitir_valores_en_blanco', 'fila_inicio', 'hoja', 'precios_incluyen_iva'] as $propiedad) {
            $this->assertContains($propiedad, $propiedades, 'importar_articulos_excel acepta ' . $propiedad);
        }
    }

    /**
     * 🔴 CA9: una sola importación a la vez: con una `en_proceso` del dueño, `importar_articulos_excel` devuelve el
     * mismo error de la pantalla y no crea otra historia.
     *
     * @test
     */
    public function segunda_importacion_en_curso_se_rechaza()
    {
        ImportHistory::create(['user_id' => $this->dueno->id, 'employee_id' => $this->dueno->id, 'model_name' => 'article', 'status' => 'en_proceso']);

        $antes = ImportHistory::where('user_id', $this->dueno->id)->count();

        $sesion = $this->inicializar($this->token_con_permiso);

        $respuesta = $this->importar($sesion, [['Codigo de proveedor', 'Costo'], ['BUL-1', 999]]);

        $this->assertEsErrorQueDice($respuesta, 'Ya hay una importación en curso. Esperá a que termine para iniciar una nueva.');

        $this->assertSame($antes, ImportHistory::where('user_id', $this->dueno->id)->count(), 'No se creó otra.');
        $this->assertEquals(100, (float) Article::find($this->articulos_bulonera[0]->id)->cost, 'Y no se tocó ningún artículo.');
    }
}
