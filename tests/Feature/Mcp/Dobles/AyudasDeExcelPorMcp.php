<?php

namespace Tests\Feature\Mcp\Dobles;

use App\Http\Controllers\Helpers\Excel\Article\ArticleExportStreamer;
use App\Http\Controllers\Helpers\ArticleHelper;
use App\Http\Controllers\Helpers\import\article\ArticleIndexCache;
use App\Http\Controllers\Helpers\import\excel\OpenSpoutCompatible as Escritor;
use App\Models\Article;
use App\Models\ImportHistory;
use App\Models\Provider;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use PhpOffice\PhpSpreadsheet\IOFactory;

/**
 * Lo que comparten los tests de la misión mcp-listas-excel (exportar e importar listas en Excel por MCP):
 * el catálogo del plan (§6, "datos comunes"), los armadores de Excel en disco, la lectura de las celdas de un
 * .xlsx, el conteo de consultas de una llamada y las aserciones sobre lo que devuelve el servidor MCP.
 *
 * Los datos comunes del plan: el dueño de McpTestCase, un proveedor "Bulonera" con 3 artículos (costos 100, 200 y
 * 300), un proveedor "Otra" con 2 artículos, y un segundo dueño con 1 artículo de un proveedor que TAMBIÉN se llama
 * "Bulonera" (para probar que una exportación o una importación nunca cruza de negocio).
 *
 * 🔴 Nada de esto sale a internet: la clave de Anthropic va en null (McpTestCase), el cliente HTTP está cerrado
 * (tests/TestCase.php) y los archivos que escribe el sistema van a un disco falso o se borran en tearDown.
 *
 * IMPORTANTE: sintaxis de PHP 7.4 estricto.
 */
trait AyudasDeExcelPorMcp
{
    /** @var \App\Models\Provider Proveedor "Bulonera" del dueño (3 artículos). */
    protected $bulonera;

    /** @var \App\Models\Provider Proveedor "Otra" del dueño (2 artículos). */
    protected $otra;

    /** @var \App\Models\Article[] Los 3 artículos de Bulonera: costos 100, 200 y 300; códigos BUL-1, BUL-2 y BUL-3. */
    protected $articulos_bulonera = [];

    /** @var \App\Models\Article[] Los 2 artículos de "Otra". */
    protected $articulos_otra = [];

    /** @var \App\Models\User El segundo dueño (con otro proveedor también llamado "Bulonera"). */
    protected $segundo_dueno;

    /** @var \App\Models\Article El único artículo del segundo dueño. */
    protected $articulo_del_segundo_dueno;

    /** @var string[] Archivos de storage/app/imported_files que ya existían cuando arrancó el test. */
    protected $importados_antes = [];

    /** @var string[] Excel temporales que armó el test y hay que borrar al terminar. */
    protected $excel_temporales = [];

    /**
     * Prepara el entorno de un test de Excel por MCP: disco local falso (el de las exportaciones), notificaciones
     * falseadas (el job de exportar avisa al dueño), índice de artículos del importador limpio y la foto de los
     * archivos que ya había en imported_files (para borrar sólo lo que deje el test).
     *
     * @return void
     */
    protected function preparar_excel_por_mcp()
    {
        Storage::fake('local');

        Notification::fake();

        ArticleIndexCache::reset_runtime_de_tests();

        $this->importados_antes = $this->archivos_importados();
    }

    /**
     * Borra lo que dejó el test: los archivos nuevos de imported_files y los Excel temporales.
     *
     * @return void
     */
    protected function limpiar_excel_por_mcp()
    {
        foreach ($this->archivos_importados() as $archivo) {
            if (!in_array($archivo, $this->importados_antes, true)) {
                @unlink($archivo);
            }
        }

        foreach ($this->excel_temporales as $archivo) {
            @unlink($archivo);
        }

        $this->excel_temporales = [];

        ArticleIndexCache::reset_runtime_de_tests();
    }

    /**
     * Los archivos que hay en storage/app/imported_files (donde el importador deja los Excel y sus CSV).
     *
     * @return string[]
     */
    protected function archivos_importados()
    {
        $archivos = glob(storage_path('app/imported_files') . '/*');

        return $archivos === false ? [] : array_values($archivos);
    }

    /**
     * Arma el catálogo común del plan (ver el docblock del trait).
     *
     * @return void
     */
    protected function crear_catalogo()
    {
        $this->bulonera = Provider::create(['name' => 'Bulonera', 'user_id' => $this->dueno->id]);
        $this->otra = Provider::create(['name' => 'Otra', 'user_id' => $this->dueno->id]);

        foreach ([100, 200, 300] as $posicion => $costo) {
            $this->articulos_bulonera[] = $this->crear_articulo($this->dueno->id, $this->bulonera->id, [
                'name'          => 'Tornillo ' . ($posicion + 1),
                'provider_code' => 'BUL-' . ($posicion + 1),
                'cost'          => $costo,
                'descripcion'   => 'Descripción original ' . ($posicion + 1),
            ]);
        }

        foreach ([10, 20] as $posicion => $costo) {
            $this->articulos_otra[] = $this->crear_articulo($this->dueno->id, $this->otra->id, [
                'name'          => 'Perno Otra ' . ($posicion + 1),
                'provider_code' => 'OTR-' . ($posicion + 1),
                'cost'          => $costo,
            ]);
        }

        $this->segundo_dueno = $this->otro_dueno();

        $proveedor_ajeno = Provider::create(['name' => 'Bulonera', 'user_id' => $this->segundo_dueno->id]);

        $this->articulo_del_segundo_dueno = $this->crear_articulo($this->segundo_dueno->id, $proveedor_ajeno->id, [
            'name'          => 'Tuerca Ajena 1',
            'provider_code' => 'BUL-1',
            'cost'          => 999,
        ]);
    }

    /**
     * Crea un artículo activo y deriva su precio por la misma vía que usa la importación real (el baseline tiene que
     * ser un estado que el sistema pueda haber producido).
     *
     * @param  int  $dueno_id
     * @param  int|null  $provider_id
     * @param  array  $propiedades
     * @return \App\Models\Article
     */
    protected function crear_articulo($dueno_id, $provider_id, array $propiedades)
    {
        $articulo = new Article();

        $propiedades = array_merge([
            'user_id'         => $dueno_id,
            'provider_id'     => $provider_id,
            'iva_id'          => 2,
            'status'          => 'active',
            'online'          => 1,
            'stock'           => 5,
            'percentage_gain' => 30,
        ], $propiedades);

        foreach ($propiedades as $campo => $valor) {
            $articulo->$campo = $valor;
        }

        $articulo->save();

        $articulo->refresh();

        return ArticleHelper::setFinalPrice($articulo, $dueno_id)->fresh();
    }

    /**
     * Una clave MCP de la persona con el permiso «Puede importar Excel» prendido.
     *
     * @param  \App\Models\User|null  $persona  Default: el dueño de la suite.
     * @return string  El token en texto plano.
     */
    protected function clave_con_permiso(User $persona = null)
    {
        return $this->clave_mcp(is_null($persona) ? $this->dueno : $persona, ['mcp', 'mcp:importar_excel']);
    }

    /**
     * El texto de todo lo que dijo una respuesta del servidor MCP: el mensaje de un error JSON-RPC, el texto del
     * contenido y todas las cadenas del `structuredContent` (con el JSON del texto ya decodificado, para que las
     * tildes no lleguen escapadas). Sirve para buscar un fragmento sin depender de en qué clave lo puso la tool.
     *
     * @param  \Illuminate\Testing\TestResponse  $respuesta
     * @return string
     */
    protected function texto_de(TestResponse $respuesta)
    {
        $partes = [];

        $mensaje = $respuesta->json('error.message');

        if (is_string($mensaje)) {
            $partes[] = $mensaje;
        }

        $estructurado = $respuesta->json('result.structuredContent');

        if (is_array($estructurado)) {
            array_walk_recursive($estructurado, function ($valor) use (&$partes) {
                if (is_string($valor)) {
                    $partes[] = $valor;
                }
            });
        }

        $contenido = $respuesta->json('result.content.0.text');

        if (is_string($contenido)) {
            $decodificado = json_decode($contenido, true);

            if (is_array($decodificado)) {
                array_walk_recursive($decodificado, function ($valor) use (&$partes) {
                    if (is_string($valor)) {
                        $partes[] = $valor;
                    }
                });
            } else {
                $partes[] = $contenido;
            }
        }

        return implode(' | ', $partes);
    }

    /**
     * Busca una clave (a cualquier profundidad) en el `structuredContent` de la respuesta.
     *
     * @param  \Illuminate\Testing\TestResponse  $respuesta
     * @param  string  $clave
     * @return mixed|null  El valor, o null si no está.
     */
    protected function buscar_en_estructurado(TestResponse $respuesta, $clave)
    {
        $estructurado = $respuesta->json('result.structuredContent');

        if (!is_array($estructurado)) {
            return null;
        }

        $encontrado = null;

        array_walk_recursive($estructurado, function ($valor, $llave) use (&$encontrado, $clave) {
            if ($llave === $clave && is_null($encontrado)) {
                $encontrado = $valor;
            }
        });

        return $encontrado;
    }

    /**
     * La respuesta es un error de la tool (`isError` true), sin importar qué diga: para los rechazos cuyo texto el plan
     * no fija (una URL prohibida, un base64 inválido). Lo que importa de esos tests es lo que NO pasó (ningún pedido
     * saliente, ninguna importación, ningún archivo).
     *
     * @param  \Illuminate\Testing\TestResponse  $respuesta
     * @return void
     */
    protected function assertEsError(TestResponse $respuesta)
    {
        $respuesta->assertStatus(200);

        $this->assertTrue($respuesta->json('result.isError') === true, 'La tool tenía que devolver isError true. Respuesta: ' . $respuesta->getContent());

        $this->assertNotSame('', trim($this->texto_de($respuesta)), 'Y explicar el motivo.');
    }

    /**
     * La respuesta es un error de la tool (`isError` true) y su texto contiene el fragmento (sin distinguir
     * mayúsculas).
     *
     * @param  \Illuminate\Testing\TestResponse  $respuesta
     * @param  string  $fragmento
     * @return void
     */
    protected function assertEsErrorQueDice(TestResponse $respuesta, $fragmento)
    {
        $respuesta->assertStatus(200);

        $this->assertTrue($respuesta->json('result.isError') === true, 'La tool tenía que devolver isError true. Respuesta: ' . $respuesta->getContent());

        $this->assertTextoContiene($respuesta, $fragmento);
    }

    /**
     * La respuesta rechaza el pedido —`isError` true o `ok` false en el resultado— y dice el fragmento. Para las
     * tools que ya existen (exportar_articulos_excel contesta `ok:false` + `error`) y las nuevas por igual.
     *
     * @param  \Illuminate\Testing\TestResponse  $respuesta
     * @param  string  $fragmento
     * @return void
     */
    protected function assertRechazado(TestResponse $respuesta, $fragmento)
    {
        $respuesta->assertStatus(200);

        $rechazo = $respuesta->json('result.isError') === true || $respuesta->json('result.structuredContent.ok') === false;

        $this->assertTrue($rechazo, 'El pedido tenía que rechazarse (isError true u ok false). Respuesta: ' . $respuesta->getContent());

        $this->assertTextoContiene($respuesta, $fragmento);
    }

    /**
     * El texto de la respuesta contiene el fragmento (sin distinguir mayúsculas).
     *
     * @param  \Illuminate\Testing\TestResponse  $respuesta
     * @param  string  $fragmento
     * @return void
     */
    protected function assertTextoContiene(TestResponse $respuesta, $fragmento)
    {
        $this->assertTrue(
            mb_stripos($this->texto_de($respuesta), $fragmento) !== false,
            'El texto tenía que contener «' . $fragmento . '». Dijo: ' . $this->texto_de($respuesta)
        );
    }

    /**
     * El valor de una propiedad (protegida) de un job encolado, leída por reflexión.
     *
     * @param  object  $job
     * @param  string  $propiedad
     * @return mixed
     */
    protected function propiedad_del_job($job, $propiedad)
    {
        $reflexion = new \ReflectionProperty($job, $propiedad);

        $reflexion->setAccessible(true);

        return $reflexion->getValue($job);
    }

    /**
     * Cuenta las consultas que hace una llamada sobre las tablas propias de las tools de Excel (historiales,
     * conflictos, procesos de fondo y artículos). Las demás (token, usuario, extensiones, sesión, presupuesto)
     * las hace cualquier tool del MCP y no dicen nada del costo de ESTA.
     *
     * @param  callable  $llamada
     * @return array  {respuesta, de_la_tool: int, sobre_articulos: int}
     */
    protected function consultas_de(callable $llamada)
    {
        DB::flushQueryLog();
        DB::enableQueryLog();

        $respuesta = $llamada();

        $consultas = DB::getQueryLog();

        DB::disableQueryLog();

        $de_la_tool = 0;
        $sobre_articulos = 0;

        foreach ($consultas as $consulta) {
            if (preg_match('/`(export_histories|import_histories|import_conflicts|background_processes)`/', $consulta['query'])) {
                $de_la_tool++;
            }

            if (preg_match('/(from|join)\s+`articles`/i', $consulta['query'])) {
                $sobre_articulos++;
            }
        }

        return ['respuesta' => $respuesta, 'de_la_tool' => $de_la_tool, 'sobre_articulos' => $sobre_articulos];
    }

    /**
     * Escribe un .xlsx en un archivo temporal (se borra en tearDown) con las filas dadas.
     *
     * @param  array  $filas  Lista de filas; cada fila, una lista de celdas.
     * @return string  La ruta absoluta del archivo.
     */
    protected function xlsx_en_disco(array $filas)
    {
        $ruta = sys_get_temp_dir() . '/mcp_excel_' . uniqid() . '.xlsx';

        $this->excel_temporales[] = $ruta;

        $escritor = Escritor::createXLSXWriter();

        $escritor->openToFile($ruta);

        foreach ($filas as $fila) {
            $escritor->addRow(Escritor::createRowFromArray($fila));
        }

        $escritor->close();

        return $ruta;
    }

    /**
     * El contenido de un .xlsx recién armado, listo para mandarlo como `archivo_base64`.
     *
     * @param  array  $filas
     * @return string
     */
    protected function xlsx_en_base64(array $filas)
    {
        return base64_encode(file_get_contents($this->xlsx_en_disco($filas)));
    }

    /**
     * Las celdas de la primera hoja de un .xlsx, tal cual están guardadas (sin formato ni fórmulas calculadas).
     *
     * @param  string  $ruta  Ruta absoluta.
     * @return array  Lista de filas, cada una una lista de celdas.
     */
    protected function leer_hoja($ruta)
    {
        $libro = IOFactory::load($ruta);

        return $libro->getActiveSheet()->toArray(null, true, false, false);
    }

    /**
     * El Excel del sistema (el mismo que sale del botón Exportar del Listado) con los artículos de Bulonera, armado
     * con el streamer que usa el job de la pantalla.
     *
     * @return string  Ruta absoluta del archivo.
     */
    protected function excel_del_sistema_de_bulonera()
    {
        $filtros = [['key' => 'provider_id', 'type' => 'search', 'igual_que' => $this->bulonera->id]];

        (new ArticleExportStreamer($this->dueno->id, null, $filtros))->guardar('mcp-fixture/sistema_bulonera.xlsx');

        return Storage::disk('local')->path('mcp-fixture/sistema_bulonera.xlsx');
    }

    /**
     * El mapeo clave → índice (0-based) que sale de los encabezados de un Excel, con la regla del importador:
     * minúsculas y los espacios, puntos y corchetes pasan a guion bajo (la misma de GeneralHelper::getImportColumns).
     *
     * @param  array  $encabezados
     * @return array<string, int>
     */
    protected function columnas_por_encabezado(array $encabezados)
    {
        $columnas = [];

        foreach ($encabezados as $indice => $encabezado) {
            $clave = strtolower(preg_replace('/[ .\[]/', '_', trim((string) $encabezado)));

            if ($clave !== '') {
                $columnas[$clave] = $indice;
            }
        }

        return $columnas;
    }

    /**
     * Importa un .xlsx por el endpoint de la pantalla (POST api/ai-excel-import/import) con las opciones por defecto
     * de la interfaz, como el dueño con sesión del SPA. Devuelve la ImportHistory que dejó.
     *
     * 🔴 Va DESPUÉS de cualquier llamada con bearer y con forgetGuards() antes del actingAs: el guard de Sanctum
     * cachea al usuario que resolvió (ver McpTestCase::como_otro_cliente).
     *
     * @param  string  $ruta_xlsx  Ruta absoluta del Excel.
     * @param  array  $columnas  Mapeo clave → índice 0-based (como el paso 3 del modal).
     * @param  int  $provider_id
     * @return \App\Models\ImportHistory
     */
    protected function importar_por_la_pantalla($ruta_xlsx, array $columnas, $provider_id)
    {
        $relativa = 'imported_files/pantalla_' . uniqid() . '.xlsx';

        if (!is_dir(storage_path('app/imported_files'))) {
            mkdir(storage_path('app/imported_files'), 0777, true);
        }

        copy($ruta_xlsx, storage_path('app/' . $relativa));

        $this->app['auth']->forgetGuards();

        $this->actingAs($this->dueno, 'web');

        $antes = (int) ImportHistory::where('user_id', $this->dueno->id)->max('id');

        $this->postJson('/api/ai-excel-import/import', [
            'excel_path'      => $relativa,
            'model'           => 'article',
            'columns'         => $columnas,
            'start_row'       => 2,
            'finish_row'      => 1000000,
            'provider_id'     => $provider_id,
            'create_and_edit' => false,
            'registrar_art_cre'                                  => true,
            'registrar_art_act'                                  => true,
            'actualizar_por_provider_code'                       => true,
            'actualizar_proveedor'                               => false,
            'permitir_provider_code_repetido'                    => false,
            'permitir_provider_code_repetido_en_multi_providers' => false,
            'actualizar_articulos_de_otro_proveedor'             => false,
        ])->assertStatus(200);

        $historial = ImportHistory::where('user_id', $this->dueno->id)->where('id', '>', $antes)->orderBy('id', 'DESC')->first();

        $this->assertNotNull($historial, 'La importación por la pantalla no dejó ImportHistory.');

        return $historial;
    }

    /**
     * Llama a una tool con la clave dada, dentro de una sesión ya inicializada, y devuelve la respuesta cruda.
     *
     * @param  string  $nombre
     * @param  array  $argumentos
     * @param  string  $sesion
     * @param  string|null  $token  Default: la clave de la suite (sin permiso de importar).
     * @return \Illuminate\Testing\TestResponse
     */
    protected function llamar($nombre, array $argumentos, $sesion, $token = null)
    {
        return $this->tool($nombre, $argumentos, $sesion, uniqid(), $token);
    }
}
