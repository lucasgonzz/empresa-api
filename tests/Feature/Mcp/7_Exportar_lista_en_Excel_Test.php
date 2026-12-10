<?php

namespace Tests\Feature\Mcp;

use App\Http\Controllers\Helpers\ExportHistoryHelper;
use App\Jobs\ProcessArticleExportJob;
use App\Models\AiConversation;
use App\Models\AiMessage;
use App\Models\ExportHistory;
use App\Models\PermissionEmpresa;
use App\Models\User;
use App\Services\AsistenteIa\AsistenteIaService;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Mcp\Dobles\AyudasDeExcelPorMcp;

/**
 * Misión mcp-listas-excel — EXPORTAR la lista de un proveedor desde un cliente MCP (CA1 a CA4 y la parte de
 * exportar del CA10 del plan).
 *
 * El pedido de Servian: su cuenta de Claude le pide al sistema «el Excel de tal proveedor» (el mismo que sale del
 * botón Exportar del Listado, con los criterios que ya se pueden usar desde la pantalla), el sistema lo prepara en
 * segundo plano y, cuando termina, Claude lo baja y lo procesa. Por eso `exportar_articulos_excel` suma el formato
 * «sistema» (devuelve `export_id` y encola el MISMO job que la pantalla) y una tool nueva, `estado_exportacion`,
 * dice cómo va.
 *
 * 🔴 EL MODO DE FALLA QUE TAPA: un "formato sistema" que arme otro Excel (el de informe, que no se puede volver a
 * importar), que no use el job de la pantalla (otro camino = otra memoria y otras columnas), que deje arrancar dos
 * exportaciones a la vez en un catálogo de 800.000 artículos, o que `estado_exportacion` le muestre a un negocio las
 * exportaciones de otro. Y que sin `formato` cambie en silencio lo que ya reciben los clientes MCP de hoy.
 *
 * @group mcp
 *
 * IMPORTANTE: sintaxis de PHP 7.4 estricto.
 */
class Exportar_lista_en_Excel_Test extends McpTestCase
{
    use AyudasDeExcelPorMcp;

    /** @var array Los filtros del pedido de Claude: «los artículos del proveedor Bulonera». */
    protected $filtros_de_bulonera = [['campo' => 'proveedor', 'operador' => 'igual', 'valor' => 'Bulonera']];

    protected function setUp(): void
    {
        parent::setUp();

        $this->preparar_excel_por_mcp();

        $this->crear_catalogo();
    }

    protected function tearDown(): void
    {
        $this->limpiar_excel_por_mcp();

        parent::tearDown();
    }

    /**
     * 🔴 CA1: `exportar_articulos_excel` con `formato: "sistema"` devuelve el `export_id` de una `ExportHistory`
     * nueva y encola UN `ProcessArticleExportJob` con los mismos argumentos que arma la pantalla para el mismo
     * filtro (sin ids y con el filter_form de la columna proveedor).
     *
     * @test
     */
    public function exportar_formato_sistema_devuelve_id_y_encola_el_job_de_la_pantalla()
    {
        Queue::fake();

        $sesion = $this->inicializar();

        $respuesta = $this->tool('exportar_articulos_excel', ['filtros' => $this->filtros_de_bulonera, 'formato' => 'sistema'], $sesion);

        $resultado = $this->estructurado($respuesta);

        $this->assertFalse((bool) $respuesta->json('result.isError'), 'No tenía que ser un error: ' . $respuesta->getContent());
        $this->assertArrayHasKey('export_id', $resultado, 'Con formato sistema la respuesta trae el export_id: ' . json_encode($resultado));
        $this->assertSame(3, (int) $resultado['articulos'], 'Los 3 artículos de Bulonera (ni los de Otra ni los del otro dueño).');

        $historial = ExportHistory::find((int) $resultado['export_id']);

        $this->assertNotNull($historial, 'El export_id es el de una ExportHistory real.');
        $this->assertSame($this->dueno->id, (int) $historial->user_id);
        $this->assertSame($this->dueno->id, (int) $historial->employee_id, 'Quien lo pidió: la persona de la clave.');
        $this->assertSame('article', $historial->model_name);
        $this->assertSame('pending', $historial->status);

        Queue::assertPushed(ProcessArticleExportJob::class, 1);

        $job = Queue::pushed(ProcessArticleExportJob::class)->first();

        $this->assertSame([], $this->propiedad_del_job($job, 'article_ids'), 'Sin ids: el job reaplica el filtro, como la pantalla.');
        $this->assertEquals(
            [['key' => 'provider_id', 'type' => 'search', 'igual_que' => $this->bulonera->id]],
            $this->propiedad_del_job($job, 'filters'),
            'El mismo filter_form que arma la pantalla para el proveedor.'
        );
        $this->assertSame((int) $historial->id, (int) $this->propiedad_del_job($job, 'export_history_id'));
        $this->assertSame($this->dueno->id, (int) $this->propiedad_del_job($job, 'owner_user_id'));
    }

    /**
     * 🔴 CA2: `estado_exportacion` pasa de `pendiente` a `lista` (con `articulos` y el `link` al archivo) cuando corre
     * el job, y las celdas del archivo son idénticas a las del que produce `ProcessArticleExportJob` despachado como
     * lo hace la pantalla con el mismo filtro. Ninguna fila es de otro proveedor ni de otro dueño.
     *
     * @test
     */
    public function estado_exportacion_pasa_a_lista_con_el_mismo_excel_que_la_pantalla()
    {
        Queue::fake();

        $sesion = $this->inicializar();

        $pedido = $this->estructurado($this->tool('exportar_articulos_excel', ['filtros' => $this->filtros_de_bulonera, 'formato' => 'sistema'], $sesion));

        $this->assertArrayHasKey('export_id', $pedido, 'Sin export_id no hay a qué consultarle el estado: ' . json_encode($pedido));

        $export_id = (int) $pedido['export_id'];

        $pendiente = $this->estructurado($this->tool('estado_exportacion', ['export_id' => $export_id], $sesion, 2));

        $this->assertSame('pendiente', $pendiente['estado']);
        $this->assertSame(60, (int) $pendiente['volver_a_consultar_en_segundos'], 'Mientras no termina, dice cuándo volver a preguntar.');

        // Corre el job que dejó encolado el MCP (en producción lo levanta un worker).
        Queue::pushed(ProcessArticleExportJob::class)->first()->handle();

        $lista = $this->estructurado($this->tool('estado_exportacion', ['export_id' => $export_id], $sesion, 3));

        $this->assertSame('lista', $lista['estado']);
        $this->assertSame(3, (int) $lista['articulos']);

        $historial = ExportHistory::find($export_id);

        $this->assertSame('completed', $historial->status);
        $this->assertStringEndsWith('/exported-files/' . $historial->file_name, (string) $lista['link']);

        // El Excel de la pantalla, con el mismo filtro y el mismo job.
        $de_la_pantalla = ExportHistoryHelper::create_pending($this->dueno->id, $this->dueno->id, 'article');

        (new ProcessArticleExportJob(
            $this->dueno->id,
            $this->dueno->id,
            [],
            $de_la_pantalla->id,
            [['key' => 'provider_id', 'type' => 'search', 'igual_que' => $this->bulonera->id]]
        ))->handle();

        $celdas_del_mcp = $this->leer_hoja(Storage::disk('local')->path('exported-files/' . $historial->file_name));
        $celdas_de_la_pantalla = $this->leer_hoja(Storage::disk('local')->path('exported-files/' . ExportHistory::find($de_la_pantalla->id)->file_name));

        $this->assertCount(4, $celdas_del_mcp, 'Encabezado + los 3 artículos de Bulonera.');
        $this->assertSame($celdas_de_la_pantalla, $celdas_del_mcp, 'El Excel del MCP es EL MISMO que el de la pantalla, celda por celda.');

        $texto = json_encode($celdas_del_mcp);

        $this->assertStringContainsString('Tornillo 1', $texto);
        $this->assertStringNotContainsString('Perno Otra', $texto, 'Ningún artículo de otro proveedor.');
        $this->assertStringNotContainsString('Tuerca Ajena', $texto, 'Ningún artículo de otro dueño.');
    }

    /**
     * 🔴 CA3 (a): con una exportación de artículos en curso del dueño, un segundo pedido se rechaza, dice cuál corre
     * (con su id) y no crea otra historia ni encola otro job.
     *
     * @test
     */
    public function rechaza_segunda_exportacion_en_curso()
    {
        $en_curso = ExportHistoryHelper::create_pending($this->dueno->id, $this->dueno->id, 'article');

        $antes = ExportHistory::where('user_id', $this->dueno->id)->count();

        Queue::fake();

        $sesion = $this->inicializar();

        $respuesta = $this->tool('exportar_articulos_excel', ['filtros' => $this->filtros_de_bulonera, 'formato' => 'sistema'], $sesion);

        $this->assertRechazado($respuesta, 'Ya hay una exportación de artículos en curso');
        $this->assertTextoContiene($respuesta, (string) $en_curso->id);

        $this->assertSame($antes, ExportHistory::where('user_id', $this->dueno->id)->count(), 'No se crea otra.');

        Queue::assertNothingPushed();
    }

    /**
     * 🔴 CA3 (b): más artículos que `mcp_excel.max_articulos_exportacion` → rechazo que dice cuántos son; nada creado.
     *
     * @test
     */
    public function rechaza_mas_del_tope()
    {
        config(['proteccion_asistente.mcp_excel.max_articulos_exportacion' => 2]);

        Queue::fake();

        $sesion = $this->inicializar();

        $respuesta = $this->tool('exportar_articulos_excel', ['filtros' => $this->filtros_de_bulonera, 'formato' => 'sistema'], $sesion);

        $this->assertRechazado($respuesta, 'artículos');
        $this->assertSame(1, preg_match('/\b3\b/', $this->texto_de($respuesta)), 'Dice cuántos artículos son (3). Dijo: ' . $this->texto_de($respuesta));

        $this->assertSame(0, ExportHistory::where('user_id', $this->dueno->id)->count());

        Queue::assertNothingPushed();
    }

    /**
     * 🔴 CA3 (c): un filtro sin resultados no arma nada.
     *
     * @test
     */
    public function rechaza_filtro_sin_resultados()
    {
        Queue::fake();

        $sesion = $this->inicializar();

        $respuesta = $this->tool('exportar_articulos_excel', [
            'filtros' => [['campo' => 'nombre', 'operador' => 'contiene', 'valor' => 'zzz-no-existe-ningun-articulo-asi']],
            'formato' => 'sistema',
        ], $sesion);

        $this->assertRechazado($respuesta, 'No hay artículos que coincidan');

        $this->assertSame(0, ExportHistory::where('user_id', $this->dueno->id)->count());

        Queue::assertNothingPushed();
    }

    /**
     * 🔴 CA3 (d): el Excel del sistema tiene las columnas fijas del Listado: `solo`, `deposito`, `columnas`, `titulo` y
     * `nombre_archivo` (opciones del Excel de informe) con `formato: "sistema"` se rechazan, y nada se crea.
     *
     * @test
     */
    public function rechaza_opciones_de_resumen_con_formato_sistema()
    {
        Queue::fake();

        $sesion = $this->inicializar();

        $opciones = [
            'solo'           => ['con_stock'],
            'deposito'       => 'Central',
            'columnas'       => ['nombre', 'precio'],
            'titulo'         => 'Mi lista',
            'nombre_archivo' => 'mi-lista',
        ];

        foreach ($opciones as $opcion => $valor) {
            $this->como_otro_cliente();

            $respuesta = $this->tool('exportar_articulos_excel', [
                'filtros' => $this->filtros_de_bulonera,
                'formato' => 'sistema',
                $opcion   => $valor,
            ], $sesion, 'op-' . $opcion);

            $this->assertRechazado($respuesta, 'sistema');
        }

        $this->assertSame(0, ExportHistory::where('user_id', $this->dueno->id)->count());

        Queue::assertNothingPushed();
    }

    /**
     * 🔴 CA3 (e): el filtro por imagen no es un filtro de columna del Listado: con `formato: "sistema"` se rechaza.
     *
     * @test
     */
    public function rechaza_filtro_imagen()
    {
        Queue::fake();

        $sesion = $this->inicializar();

        $respuesta = $this->tool('exportar_articulos_excel', [
            'filtros' => [['campo' => 'imagen', 'operador' => 'en_blanco']],
            'formato' => 'sistema',
        ], $sesion);

        $this->assertRechazado($respuesta, 'imagen');

        $this->assertSame(0, ExportHistory::where('user_id', $this->dueno->id)->count());

        Queue::assertNothingPushed();
    }

    /**
     * CA3 (f): sin `formato` (o con `resumen`) todo sigue igual que hoy: el Excel de informe sale en el momento, con su
     * link, sin ExportHistory ni job. Cuida lo que ya reciben los clientes MCP de hoy.
     *
     * @test
     */
    public function sin_formato_sigue_igual_que_hoy()
    {
        Queue::fake();

        $sesion = $this->inicializar();

        $sin_formato = $this->estructurado($this->tool('exportar_articulos_excel', ['filtros' => $this->filtros_de_bulonera], $sesion, 1));

        $this->como_otro_cliente();

        $resumen = $this->estructurado($this->tool('exportar_articulos_excel', ['filtros' => $this->filtros_de_bulonera, 'formato' => 'resumen'], $sesion, 2));

        foreach ([$sin_formato, $resumen] as $resultado) {
            $this->assertTrue($resultado['ok'], json_encode($resultado));
            $this->assertNotEmpty($resultado['link'], 'El Excel de informe sale con su link, en el momento.');
            $this->assertArrayNotHasKey('export_id', $resultado);
        }

        $this->assertSame(0, ExportHistory::where('user_id', $this->dueno->id)->count());

        Queue::assertNothingPushed();
    }

    /**
     * 🔴 CA3 (g): el Excel del sistema trae costos. Un empleado SIN el permiso de costos (por un canal interno, como
     * el WhatsApp) no lo puede pedir. El mismo empleado, sin `formato`, sigue recibiendo el Excel de informe sin
     * costos (control: el rechazo es del formato «sistema», no del empleado).
     *
     * @test
     */
    public function empleado_sin_costos_no_exporta_formato_sistema()
    {
        $empleado = User::create([
            'name'     => 'Empleado sin costos',
            'email'    => 'mcp-sin-costos-' . uniqid() . '@test.local',
            'password' => Hash::make('secret'),
            'owner_id' => $this->dueno->id,
        ]);

        // Puede exportar artículos (el gate de lectura exige el permiso de la herramienta) pero NO ver costos.
        $permiso_de_exportar = PermissionEmpresa::where('slug', 'article.excel.export')->first()
            ?: PermissionEmpresa::forceCreate(['slug' => 'article.excel.export', 'name' => 'article.excel.export', 'model_name' => 'Asistente']);

        $empleado->permissions()->sync([$permiso_de_exportar->id]);
        $empleado->load('permissions');

        $conversation = AiConversation::create(['user_id' => $this->dueno->id, 'auth_user_id' => $empleado->id]);

        $exportar = function (array $input) use ($conversation) {
            $assistant = AiMessage::create([
                'ai_conversation_id'   => $conversation->id,
                'rol'                  => 'assistant',
                'estado'               => 'pendiente',
                'acciones_habilitadas' => true,
                'canal'                => AiMessage::CANAL_WHATSAPP,
            ]);

            $resultados = (new AsistenteIaService())->execute_tool_calls([[
                'type'  => 'tool_use',
                'id'    => 'toolu_excel_sistema_' . uniqid(),
                'name'  => 'exportar_articulos_excel',
                'input' => $input,
            ]], $conversation, $assistant);

            return json_decode($resultados[0]['content'], true);
        };

        Queue::fake();

        $control = $exportar(['filtros' => $this->filtros_de_bulonera]);

        $this->assertTrue($control['ok'], 'Control: sin formato el empleado recibe el Excel de informe: ' . json_encode($control));
        $this->assertArrayHasKey('sin_costos', $control);

        $sistema = $exportar(['filtros' => $this->filtros_de_bulonera, 'formato' => 'sistema']);

        $this->assertFalse($sistema['ok'], 'Con formato sistema, sin permiso de costos, se rechaza: ' . json_encode($sistema));
        $this->assertStringContainsString('costos', (string) $sistema['error']);

        $this->assertSame(0, ExportHistory::where('user_id', $this->dueno->id)->count());

        Queue::assertNothingPushed();
    }

    /**
     * 🔴 CA4: `estado_exportacion` no dispara trabajo pesado (nada encolado, nada de artículos, pocas consultas) y no
     * revela las exportaciones de otro negocio: un id ajeno dice lo mismo que uno inexistente.
     *
     * @test
     */
    public function estado_exportacion_no_dispara_trabajo_y_no_revela_ajenas()
    {
        $propia = ExportHistoryHelper::create_pending($this->dueno->id, $this->dueno->id, 'article');
        $ajena = ExportHistoryHelper::create_pending($this->segundo_dueno->id, $this->segundo_dueno->id, 'article');

        $inexistente = (int) ExportHistory::max('id') + 1000;

        Queue::fake();

        $sesion = $this->inicializar();

        $medicion = $this->consultas_de(function () use ($propia, $sesion) {
            return $this->tool('estado_exportacion', ['export_id' => $propia->id], $sesion, 'e1');
        });

        $this->assertSame('pendiente', $this->estructurado($medicion['respuesta'])['estado']);
        $this->assertLessThanOrEqual(4, $medicion['de_la_tool'], 'A lo sumo 4 consultas a las tablas de la tool (clave primaria o índice).');
        $this->assertSame(0, $medicion['sobre_articulos'], 'Preguntar el estado no toca el catálogo.');

        $this->como_otro_cliente();

        $de_otro_negocio = $this->tool('estado_exportacion', ['export_id' => $ajena->id], $sesion, 'e2');

        $this->como_otro_cliente();

        $que_no_existe = $this->tool('estado_exportacion', ['export_id' => $inexistente], $sesion, 'e3');

        foreach ([$de_otro_negocio, $que_no_existe] as $respuesta) {
            $this->assertRechazado($respuesta, 'No encontré esa exportación en este negocio.');
        }

        Queue::assertNothingPushed();
    }

    /**
     * CA4: una exportación fallida se informa como `fallo` con el `motivo` que dejó el job.
     *
     * @test
     */
    public function estado_exportacion_fallida()
    {
        $fallida = ExportHistory::create([
            'user_id'       => $this->dueno->id,
            'employee_id'   => $this->dueno->id,
            'model_name'    => 'article',
            'status'        => 'failed',
            'error_message' => 'No se pudo generar el excel: se cortó la luz',
        ]);

        $sesion = $this->inicializar();

        $respuesta = $this->tool('estado_exportacion', ['export_id' => $fallida->id], $sesion);

        $resultado = $this->estructurado($respuesta);

        $this->assertSame('fallo', $resultado['estado']);
        $this->assertSame('No se pudo generar el excel: se cortó la luz', $resultado['motivo']);
    }

    /**
     * 🔴 CA10 (exportar): `exportar_articulos_excel` conserva su posición en `tools/list`, su `input_schema.properties`
     * suma `formato` como ÚLTIMA clave (enum resumen/sistema) y la descripción manda a `estado_exportacion`.
     *
     * @test
     */
    public function formato_es_la_ultima_propiedad()
    {
        $tools = $this->rpc('tools/list')->assertStatus(200)->json('result.tools');

        $nombres = array_column($tools, 'name');

        $posicion = array_search('exportar_articulos_excel', $nombres, true);

        $this->assertSame(
            array_search('exportar_articulos_excel', (new AsistenteIaService())->nombres_de_lectura(), true),
            $posicion,
            'La tool conserva su posición dentro del listado.'
        );

        $propiedades = array_keys($tools[$posicion]['inputSchema']['properties']);

        $this->assertSame('formato', end($propiedades), '`formato` va al FINAL de las propiedades: no cambia el prefijo de las demás.');
        $this->assertSame(['resumen', 'sistema'], $tools[$posicion]['inputSchema']['properties']['formato']['enum']);
        $this->assertStringContainsString('estado_exportacion', $tools[$posicion]['description']);
    }
}
