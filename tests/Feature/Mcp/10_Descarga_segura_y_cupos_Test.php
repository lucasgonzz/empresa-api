<?php

namespace Tests\Feature\Mcp;

use App\Models\Article;
use App\Models\ExportHistory;
use App\Models\ImportHistory;
use App\Http\Controllers\Helpers\ExportHistoryHelper;
use App\Services\AsistenteIa\Mcp\DescargadorDeExcelMcp;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\Feature\Mcp\Dobles\AyudasDeExcelPorMcp;
use Tests\Feature\Mcp\Dobles\DescargadorDeExcelConDnsDePrueba;

/**
 * Misión mcp-listas-excel — la descarga por URL y los cupos por clave (CA12 y CA13 del plan).
 *
 * Dos protecciones que cuidan al sistema y a su red:
 *
 *  - CA13: `importar_articulos_excel` acepta una `url` (https) de donde BAJAR el Excel; si la URL pudiera apuntar a
 *    la red interna del servidor (SSRF) un cliente MCP podría usar el sistema para mirar adentro. La guarda de
 *    BusquedaPorCodigoDeBarrasService (sólo https, sin usuario ni puerto raro, IP pública, redirecciones validadas
 *    una por una) tiene que aplicar acá, y rechazar SIN hacer ningún pedido saliente.
 *  - CA12: un tope POR CLAVE (por persona) de pedidos pesados y de consultas de estado por hora, además del presupuesto
 *    común del asistente. El incidente de noviembre de Servian: 31.934 pedidos en 5 horas desde una sola sesión;
 *    acá cada pedido pesado dispara un trabajo de fondo grande, así que el techo es por clave y por hora.
 *
 * 🔴 NADA SALE A INTERNET: el DNS se reemplaza por uno de prueba (DescargadorDeExcelConDnsDePrueba) y todo pedido
 * HTTP lo atiende un Http::fake. Los rechazos se prueban con Http::assertNothingSent().
 *
 * @group mcp
 *
 * IMPORTANTE: sintaxis de PHP 7.4 estricto.
 */
class Descarga_segura_y_cupos_Test extends McpTestCase
{
    use AyudasDeExcelPorMcp;

    /** El Content-Type con el que un bucket o Google Drive sirve un .xlsx. */
    const TIPO_XLSX = 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet';

    /** @var string La clave del dueño con el permiso «Puede importar Excel» prendido. */
    protected $token_con_permiso;

    protected function setUp(): void
    {
        parent::setUp();

        $this->preparar_excel_por_mcp();

        $this->crear_catalogo();

        $this->token_con_permiso = $this->clave_con_permiso();

        // La guarda SSRF de producción, con DNS de prueba (los hosts .com de los tests no resuelven).
        app()->bind(DescargadorDeExcelMcp::class, DescargadorDeExcelConDnsDePrueba::class);
    }

    protected function tearDown(): void
    {
        $this->limpiar_excel_por_mcp();

        parent::tearDown();
    }

    /**
     * Las URLs que NO se pueden bajar: una por cada regla de la guarda.
     *
     * @return array<string, array<int, string>>
     */
    public function urls_no_permitidas()
    {
        return [
            'http plano, sin cifrar'            => ['http://publico.ejemplo.com/x.xlsx'],
            'localhost'                         => ['https://localhost/x.xlsx'],
            'loopback 127.0.0.1'                => ['https://127.0.0.1/x.xlsx'],
            'red privada 10.0.0.5'              => ['https://10.0.0.5/x.xlsx'],
            'metadatos de la nube 169.254.x'    => ['https://169.254.169.254/latest'],
            'loopback IPv6'                     => ['https://[::1]/x.xlsx'],
            'con usuario y clave'               => ['https://u:p@ejemplo.com/x.xlsx'],
            'puerto 8443'                       => ['https://ejemplo.com:8443/x.xlsx'],
            'nombre público que resuelve a IP privada' => ['https://interno.ejemplo.com/x.xlsx'],
        ];
    }

    /**
     * Pide importar desde una URL, con la clave que tiene el permiso, dentro de una sesión nueva.
     *
     * @param  array  $argumentos  Argumentos de la tool (por defecto: la url y el proveedor).
     * @return \Illuminate\Testing\TestResponse
     */
    protected function importar_desde($argumentos)
    {
        $sesion = $this->inicializar($this->token_con_permiso);

        return $this->llamar('importar_articulos_excel', $argumentos, $sesion, $this->token_con_permiso);
    }

    /**
     * Un .xlsx mínimo (encabezados del sistema + una fila de BUL-1) como cuerpo de una respuesta HTTP.
     *
     * @param  int  $costo
     * @return string
     */
    protected function bytes_de_lista($costo)
    {
        return file_get_contents($this->xlsx_en_disco([['Codigo de proveedor', 'Costo'], ['BUL-1', $costo]]));
    }

    /**
     * La importación no dejó nada: ni historial ni archivos, y el costo del artículo sigue en 100.
     *
     * @param  int  $historiales_antes
     * @param  string[]  $archivos_antes
     * @return void
     */
    protected function assertNoSeImporto($historiales_antes, array $archivos_antes)
    {
        $this->assertSame($historiales_antes, ImportHistory::where('user_id', $this->dueno->id)->count(), 'No se creó ninguna importación.');
        $this->assertSame($archivos_antes, $this->archivos_importados(), 'No se guardó ningún archivo.');
        $this->assertEquals(100, (float) Article::find($this->articulos_bulonera[0]->id)->cost);
    }

    /**
     * 🔴 CA13: cada URL prohibida se rechaza sin ningún pedido saliente y sin dejar historial ni archivo.
     *
     * @dataProvider urls_no_permitidas
     * @test
     *
     * @param  string  $url
     */
    public function rechaza_urls_no_permitidas($url)
    {
        Http::fake();

        $historiales = ImportHistory::where('user_id', $this->dueno->id)->count();
        $archivos = $this->archivos_importados();

        $respuesta = $this->importar_desde(['url' => $url, 'proveedor' => 'Bulonera']);

        $this->assertEsError($respuesta);

        Http::assertNothingSent();

        $this->assertNoSeImporto($historiales, $archivos);
    }

    /**
     * 🔴 CA13: un host público que redirige a una IP privada se rechaza en el salto; no se llega a pedir la segunda
     * dirección.
     *
     * @test
     */
    public function rechaza_redirect_a_ip_privada()
    {
        Http::fake([
            'https://publico.ejemplo.com/*' => Http::response('', 302, ['Location' => 'https://127.0.0.1/x.xlsx']),
        ]);

        $historiales = ImportHistory::where('user_id', $this->dueno->id)->count();
        $archivos = $this->archivos_importados();

        $respuesta = $this->importar_desde(['url' => 'https://publico.ejemplo.com/lista.xlsx', 'proveedor' => 'Bulonera']);

        $this->assertEsError($respuesta);

        Http::assertSentCount(1);
        Http::assertNotSent(function (Request $pedido) {
            return strpos($pedido->url(), '127.0.0.1') !== false;
        });

        $this->assertNoSeImporto($historiales, $archivos);
    }

    /**
     * 🔴 CA13: un host público que devuelve un .xlsx válido se descarga y se importa como cualquier otro Excel.
     *
     * @test
     */
    public function descarga_un_xlsx_publico()
    {
        Http::fake([
            'https://publico.ejemplo.com/*' => Http::response($this->bytes_de_lista(140), 200, ['Content-Type' => self::TIPO_XLSX]),
        ]);

        $sesion = $this->inicializar($this->token_con_permiso);

        $respuesta = $this->llamar('importar_articulos_excel', [
            'url'       => 'https://publico.ejemplo.com/lista.xlsx',
            'proveedor' => 'Bulonera',
        ], $sesion, $this->token_con_permiso);

        $resultado = $this->estructurado($respuesta);

        $this->assertTrue($respuesta->json('result.isError') !== true, 'No tenía que ser un error: ' . $respuesta->getContent());
        $this->assertArrayHasKey('import_id', $resultado, json_encode($resultado));

        Http::assertSentCount(1);
        Http::assertSent(function (Request $pedido) {
            return $pedido->url() === 'https://publico.ejemplo.com/lista.xlsx';
        });

        $estado = $this->estructurado($this->llamar('estado_importacion', ['import_id' => $resultado['import_id']], $sesion, $this->token_con_permiso));

        $this->assertSame('terminada', $estado['estado'], json_encode($estado));
        $this->assertEquals(140, (float) Article::find($this->articulos_bulonera[0]->id)->cost);
    }

    /**
     * 🔴 CA13: una respuesta más grande que `mcp_excel.max_bytes_archivo` se rechaza y dice que pesa más.
     *
     * @test
     */
    public function rechaza_archivo_grande()
    {
        config(['proteccion_asistente.mcp_excel.max_bytes_archivo' => 1000]);

        Http::fake([
            'https://publico.ejemplo.com/*' => Http::response("PK\x03\x04" . str_repeat('x', 5000), 200, ['Content-Type' => self::TIPO_XLSX]),
        ]);

        $historiales = ImportHistory::where('user_id', $this->dueno->id)->count();
        $archivos = $this->archivos_importados();

        $respuesta = $this->importar_desde(['url' => 'https://publico.ejemplo.com/grande.xlsx', 'proveedor' => 'Bulonera']);

        $this->assertEsErrorQueDice($respuesta, 'pesa más');

        $this->assertNoSeImporto($historiales, $archivos);
    }

    /**
     * 🔴 CA13: lo que no empieza con la firma de un .xlsx (`PK\x03\x04`) no se importa, venga por URL (una página de
     * Google Drive en HTML, por ejemplo) o por base64.
     *
     * @test
     */
    public function rechaza_lo_que_no_es_xlsx()
    {
        Http::fake([
            'https://publico.ejemplo.com/*' => Http::response('<html>Iniciá sesión para descargar</html>', 200, ['Content-Type' => 'application/octet-stream']),
        ]);

        $historiales = ImportHistory::where('user_id', $this->dueno->id)->count();
        $archivos = $this->archivos_importados();

        $por_url = $this->importar_desde(['url' => 'https://publico.ejemplo.com/pagina', 'proveedor' => 'Bulonera']);

        $this->assertEsErrorQueDice($por_url, 'no es un Excel');

        $por_base64 = $this->importar_desde(['archivo_base64' => base64_encode('esto es texto, no un xlsx'), 'proveedor' => 'Bulonera']);

        $this->assertEsErrorQueDice($por_base64, 'no es un Excel');

        $this->assertNoSeImporto($historiales, $archivos);
    }

    /**
     * 🔴 CA13: un `archivo_base64` que no es base64, los dos argumentos juntos o ninguno de los dos se rechazan con un
     * mensaje claro, sin hacer pedidos salientes ni dejar nada.
     *
     * @test
     */
    public function rechaza_base64_invalido_o_ambiguo()
    {
        Http::fake();

        $historiales = ImportHistory::where('user_id', $this->dueno->id)->count();
        $archivos = $this->archivos_importados();

        $invalido = $this->importar_desde(['archivo_base64' => '%%% esto no es base64 %%%', 'proveedor' => 'Bulonera']);

        $this->assertEsError($invalido);

        $ambos = $this->importar_desde([
            'archivo_base64' => base64_encode($this->bytes_de_lista(150)),
            'url'            => 'https://publico.ejemplo.com/lista.xlsx',
            'proveedor'      => 'Bulonera',
        ]);

        $this->assertEsError($ambos);

        $ninguno = $this->importar_desde(['proveedor' => 'Bulonera']);

        $this->assertEsError($ninguno);

        Http::assertNothingSent();

        $this->assertNoSeImporto($historiales, $archivos);
    }

    /**
     * 🔴 CA12: con `mcp_excel.pesadas_hora = 2`, el tercer pedido pesado —se mezclan exportar formato sistema e
     * importar— se rechaza con el tope y los segundos para volver a intentar, y no crea nada. La cola es sync: cada
     * pedido corre completo, así que lo que frena al tercero no es «ya hay uno en curso» sino el cupo.
     *
     * @test
     */
    public function tope_de_pedidos_pesados_por_hora()
    {
        config(['proteccion_asistente.mcp_excel.pesadas_hora' => 2]);

        $sesion = $this->inicializar($this->token_con_permiso);

        $filtros = [['campo' => 'proveedor', 'operador' => 'igual', 'valor' => 'Bulonera']];

        $exportacion = $this->estructurado($this->llamar('exportar_articulos_excel', ['filtros' => $filtros, 'formato' => 'sistema'], $sesion, $this->token_con_permiso));

        $this->assertArrayHasKey('export_id', $exportacion, 'El primer pedido pesado pasa: ' . json_encode($exportacion));

        $importacion = $this->estructurado($this->importar_con($sesion, 101));

        $this->assertArrayHasKey('import_id', $importacion, 'El segundo pedido pesado pasa: ' . json_encode($importacion));

        $historiales = ImportHistory::where('user_id', $this->dueno->id)->count();

        $tercero = $this->llamar('exportar_articulos_excel', ['filtros' => $filtros, 'formato' => 'sistema'], $sesion, $this->token_con_permiso);

        $this->assertRechazado($tercero, 'Llegaste al tope de 2 pedidos pesados por hora');
        $this->assertGreaterThan(0, (int) $this->buscar_en_estructurado($tercero, 'retry_after'), 'Dice en cuántos segundos volver a intentar.');
        $this->assertSame(1, ExportHistory::where('user_id', $this->dueno->id)->count(), 'No se creó otra exportación.');

        $cuarto = $this->importar_con($sesion, 102);

        $this->assertEsErrorQueDice($cuarto, 'Llegaste al tope de 2 pedidos pesados por hora');
        $this->assertGreaterThan(0, (int) $this->buscar_en_estructurado($cuarto, 'retry_after'));
        $this->assertSame($historiales, ImportHistory::where('user_id', $this->dueno->id)->count(), 'Ni otra importación.');
        $this->assertEquals(101, (float) Article::find($this->articulos_bulonera[0]->id)->cost, 'Y el catálogo quedó como lo dejó el segundo pedido.');
    }

    /**
     * 🔴 CA12: con `mcp_excel.estados_hora = 2`, la tercera consulta de estado —entre `estado_exportacion` y
     * `estado_importacion`, que comparten el cupo— se rechaza con el tope y los segundos para volver a intentar.
     *
     * @test
     */
    public function tope_de_consultas_de_estado_por_hora()
    {
        config(['proteccion_asistente.mcp_excel.estados_hora' => 2]);

        $exportacion = ExportHistoryHelper::create_pending($this->dueno->id, $this->dueno->id, 'article');
        $importacion = ImportHistory::create(['user_id' => $this->dueno->id, 'employee_id' => $this->dueno->id, 'model_name' => 'article', 'status' => 'terminado']);

        $sesion = $this->inicializar($this->token_con_permiso);

        $primera = $this->estructurado($this->llamar('estado_exportacion', ['export_id' => $exportacion->id], $sesion, $this->token_con_permiso));
        $segunda = $this->estructurado($this->llamar('estado_exportacion', ['export_id' => $exportacion->id], $sesion, $this->token_con_permiso));

        $this->assertSame('pendiente', $primera['estado']);
        $this->assertSame('pendiente', $segunda['estado']);

        $tercera = $this->llamar('estado_importacion', ['import_id' => $importacion->id], $sesion, $this->token_con_permiso);

        $this->assertEsErrorQueDice($tercera, 'Llegaste al tope de 2 consultas de estado por hora');
        $this->assertGreaterThan(0, (int) $this->buscar_en_estructurado($tercera, 'retry_after'));
    }

    /**
     * 🔴 CA12: el cupo es por persona (cada persona tiene su clave): cuando el dueño llegó a su tope, otra persona del
     * mismo negocio con su propia clave conserva el suyo.
     *
     * @test
     */
    public function el_cupo_es_por_persona()
    {
        config(['proteccion_asistente.mcp_excel.pesadas_hora' => 2]);

        $sesion_del_dueno = $this->inicializar($this->token_con_permiso);

        $this->assertArrayHasKey('import_id', $this->estructurado($this->importar_con($sesion_del_dueno, 101)));
        $this->assertArrayHasKey('import_id', $this->estructurado($this->importar_con($sesion_del_dueno, 102)));

        $this->assertEsErrorQueDice($this->importar_con($sesion_del_dueno, 103), 'Llegaste al tope');

        // Otra persona del negocio (con acceso de administrador), con su propia clave y el permiso prendido.
        $empleado = $this->empleado(1);
        $token_del_empleado = $this->clave_con_permiso($empleado);

        $this->como_otro_cliente();

        $sesion_del_empleado = $this->inicializar($token_del_empleado);

        $respuesta = $this->llamar('importar_articulos_excel', [
            'archivo_base64' => $this->xlsx_en_base64([['Codigo de proveedor', 'Costo'], ['BUL-2', 250]]),
            'proveedor'      => 'Bulonera',
        ], $sesion_del_empleado, $token_del_empleado);

        $resultado = $this->estructurado($respuesta);

        $this->assertTrue($respuesta->json('result.isError') !== true, 'El empleado conserva su cupo: ' . $respuesta->getContent());
        $this->assertArrayHasKey('import_id', $resultado, json_encode($resultado));
        $this->assertEquals(250, (float) Article::find($this->articulos_bulonera[1]->id)->cost);
    }

    /**
     * Importa (con la clave que tiene el permiso) una lista mínima que le pone `$costo` a BUL-1.
     *
     * @param  string  $sesion
     * @param  int  $costo
     * @return \Illuminate\Testing\TestResponse
     */
    protected function importar_con($sesion, $costo)
    {
        return $this->llamar('importar_articulos_excel', [
            'archivo_base64' => $this->xlsx_en_base64([['Codigo de proveedor', 'Costo'], ['BUL-1', $costo]]),
            'proveedor'      => 'Bulonera',
        ], $sesion, $this->token_con_permiso);
    }
}
