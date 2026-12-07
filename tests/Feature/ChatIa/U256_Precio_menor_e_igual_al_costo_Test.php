<?php

namespace Tests\Feature\ChatIa;

use App\Http\Controllers\Helpers\asistente_ia\ArchivosDelAgenteIaHelper;
use App\Http\Controllers\Helpers\asistente_ia\ValorizacionDeStockIaHelper;
use App\Models\AiArchivo;
use App\Models\AiConversation;
use App\Models\Article;
use App\Models\PermissionEmpresa;
use App\Models\Provider;
use App\Models\User;
use App\Services\AsistenteIa\AsistenteIaService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Tests\EmpresaTestCase;

/**
 * Misión asistente-diario-20261207, unidad U2 (H2, alta) — «por debajo del costo» y «igual al costo» por separado.
 *
 * 🔴 EL CASO REAL (Pesca Mayorista, msj 745-752): el dueño preguntó por los artículos con el precio POR DEBAJO del costo y el
 * asistente contestó con `con_stock_y_precio_menor_o_igual_al_costo` (que mezcla los menores con los iguales). Cuando el dueño
 * lo notó, el asistente no tenía con qué separarlos.
 *
 * Contrato (CA2-CA4): dos columnas nuevas, `con_stock_y_precio_menor_al_costo` (el precio es al menos $1 menor que el costo) y
 * `con_stock_y_precio_igual_al_costo` (diferencia menor a $1, por redondeo), además de la de siempre (`menor_o_igual`, que
 * se mantiene por compatibilidad). Los dos recortes del Excel (`precio_menor_al_costo`, `precio_igual_al_costo`) y las
 * descripciones de las herramientas los nombran. Todo sólo con el permiso de costo.
 *
 * Datos: cinco artículos con stock 1 y costo 1000; precios A 1000, B 999,50, C 990, D 1000,40, E 1200.
 *
 * PHP 7.4: sin match, str_contains, ?->, argumentos nombrados, union types.
 *
 * @group chat-ia
 */
class U256_Precio_menor_e_igual_al_costo_Test extends EmpresaTestCase
{
    use EnviosAClientesFixtures;

    /** @var Provider */
    protected $proveedor;

    protected function setUp(): void
    {
        parent::setUp();

        // Sin dólar: el costo y el precio son pesos tal cual.
        $this->armar_negocio();

        Storage::fake(ArchivosDelAgenteIaHelper::DISCO);

        $this->proveedor = Provider::create(['name' => 'Albatros U256', 'user_id' => $this->dueno->id]);

        $this->articulo_con_precio('A igual exacto U256', 1000);
        $this->articulo_con_precio('B medio peso menos U256', 999.50);
        $this->articulo_con_precio('C por debajo U256', 990);
        $this->articulo_con_precio('D cuarenta centavos mas U256', 1000.40);
        $this->articulo_con_precio('E por encima U256', 1200);
    }

    /**
     * Un artículo con stock 1, costo 1000 y el precio final EXACTO (se escribe después del alta para que ningún cálculo lo mueva).
     *
     * @param  string  $nombre
     * @param  float  $precio
     * @return void
     */
    protected function articulo_con_precio($nombre, $precio)
    {
        $articulo = Article::create([
            'name'        => $nombre,
            'user_id'     => $this->dueno->id,
            'status'      => 'active',
            'stock'       => 1,
            'cost'        => 1000,
            'provider_id' => $this->proveedor->id,
        ]);

        DB::table('articles')->where('id', $articulo->id)->update(['final_price' => $precio, 'cost' => 1000, 'stock' => 1]);
    }

    /**
     * Corre valorizar_stock por el despacho real del loop.
     *
     * @param  array  $input
     * @param  AiConversation|null  $conversation
     * @return array
     */
    protected function valorizar(array $input, $conversation = null)
    {
        list($conversation, $assistant) = $this->vuelta('qué tengo por debajo del costo', $conversation);

        $resultados = (new AsistenteIaService())->execute_tool_calls([[
            'type'  => 'tool_use',
            'id'    => 'toolu_valorizar_' . uniqid(),
            'name'  => 'valorizar_stock',
            'input' => $input,
        ]], $conversation, $assistant);

        $this->assertCount(1, $resultados);
        $this->assertArrayNotHasKey('is_error', $resultados[0], $resultados[0]['content']);

        return json_decode($resultados[0]['content'], true);
    }

    /**
     * Corre exportar_articulos_excel por el despacho real y devuelve la respuesta decodificada.
     *
     * @param  array  $input
     * @param  AiConversation|null  $conversation
     * @return array
     */
    protected function exportar(array $input, $conversation = null)
    {
        list($conversation, $assistant) = $this->vuelta('pasame en un Excel los que están por debajo del costo', $conversation);

        $resultados = (new AsistenteIaService())->execute_tool_calls([[
            'type'  => 'tool_use',
            'id'    => 'toolu_excel_art_' . uniqid(),
            'name'  => 'exportar_articulos_excel',
            'input' => $input,
        ]], $conversation, $assistant);

        $this->assertArrayNotHasKey('is_error', $resultados[0], $resultados[0]['content']);

        return json_decode($resultados[0]['content'], true);
    }

    /**
     * Los nombres de la primera columna del Excel del link (sin el encabezado).
     *
     * @param  string  $link
     * @return array
     */
    protected function nombres_del_excel($link)
    {
        $uuid = basename((string) parse_url($link, PHP_URL_PATH));

        $archivo = AiArchivo::where('uuid', $uuid)->firstOrFail();

        $hoja = IOFactory::load(Storage::disk(ArchivosDelAgenteIaHelper::DISCO)->path($archivo->path))->getActiveSheet();

        $nombres = [];

        for ($fila = 2; $fila <= $hoja->getHighestRow(); $fila++) {
            $nombres[] = $hoja->getCell('A' . $fila)->getValue();
        }

        sort($nombres);

        return $nombres;
    }

    /**
     * Un empleado del negocio, con los permisos que se le pasen, y su conversación.
     *
     * @param  array  $slugs
     * @return AiConversation
     */
    protected function empleado(array $slugs)
    {
        $empleado = User::create([
            'name'     => 'Empleado U256',
            'email'    => 'u256-empleado-' . uniqid() . '@test.local',
            'password' => Hash::make('secret'),
            'owner_id' => $this->dueno->id,
        ]);

        foreach ($slugs as $slug) {
            $permiso = PermissionEmpresa::where('slug', $slug)->first();

            if (!$permiso) {
                $permiso = PermissionEmpresa::forceCreate(['slug' => $slug, 'name' => $slug, 'model_name' => 'Asistente']);
            }

            $empleado->permissions()->attach($permiso->id);
        }

        return AiConversation::create(['user_id' => $this->dueno->id, 'auth_user_id' => $empleado->id]);
    }

    /**
     * 🔴 CA2: `valorizar_stock` separa los que están por debajo (C, al menos $1 menos) de los que están igual (A, B, D, menos de
     * $1 de diferencia) y mantiene `menor_o_igual` (A, B, C). Con `agrupar_por proveedor` el grupo trae las dos claves.
     * Un empleado sin `article.cost` no ve ninguna de las tres. Hoy las dos claves nuevas no existen.
     *
     * @test
     */
    public function test_valorizar_separa_menor_e_igual_al_costo()
    {
        $r = $this->valorizar([]);

        $this->assertTrue($r['ok'], json_encode($r));
        $this->assertSame(5, $r['articulos_con_stock']);

        $this->assertArrayHasKey('con_stock_y_precio_menor_al_costo', $r, 'Falta el total «por debajo del costo»: ' . json_encode($r));
        $this->assertArrayHasKey('con_stock_y_precio_igual_al_costo', $r, 'Falta el total «igual al costo»: ' . json_encode($r));

        $this->assertSame(1, $r['con_stock_y_precio_menor_al_costo'], 'Sólo C (990) está al menos $1 por debajo.');
        $this->assertSame(3, $r['con_stock_y_precio_igual_al_costo'], 'A, B y D difieren en menos de $1 del costo.');
        $this->assertSame(3, $r['con_stock_y_precio_menor_o_igual_al_costo'], 'La de siempre se mantiene: A, B y C (precio <= costo).');

        $this->assertStringContainsString('por debajo del costo', $r['nota']);
        $this->assertStringContainsString('nunca contestes una con la otra', $r['nota']);

        // Por grupo.
        $g = $this->valorizar(['agrupar_por' => 'proveedor']);

        $this->assertTrue($g['ok'], json_encode($g));
        $this->assertCount(1, $g['grupos']);
        $this->assertArrayHasKey('con_stock_y_precio_menor_al_costo', $g['grupos'][0], json_encode($g['grupos'][0]));
        $this->assertArrayHasKey('con_stock_y_precio_igual_al_costo', $g['grupos'][0], json_encode($g['grupos'][0]));
        $this->assertSame(1, $g['grupos'][0]['con_stock_y_precio_menor_al_costo']);
        $this->assertSame(3, $g['grupos'][0]['con_stock_y_precio_igual_al_costo']);

        // Un empleado sin article.cost no ve ninguna de las tres.
        $sin_costo = $this->empleado([]);

        $e = $this->valorizar([], $sin_costo);

        $this->assertTrue($e['ok'], json_encode($e));
        $this->assertArrayNotHasKey('con_stock_y_precio_menor_al_costo', $e);
        $this->assertArrayNotHasKey('con_stock_y_precio_igual_al_costo', $e);
        $this->assertArrayNotHasKey('con_stock_y_precio_menor_o_igual_al_costo', $e);
    }

    /**
     * 🔴 CA3: el Excel con `solo: ["precio_menor_al_costo"]` trae 1 fila (C); con `["precio_igual_al_costo"]`, 3 (A, B, D). Sin
     * `article.cost`, los dos recortes dan el error del permiso de costo. Hoy el recorte no existe.
     *
     * @test
     */
    public function test_excel_recorta_menor_o_igual_por_separado()
    {
        $menor = $this->exportar(['solo' => ['precio_menor_al_costo'], 'columnas' => ['nombre', 'costo', 'precio']]);

        $this->assertTrue($menor['ok'], json_encode($menor));
        $this->assertSame(1, $menor['filas']);
        $this->assertSame(['C por debajo U256'], $this->nombres_del_excel($menor['link']));

        $igual = $this->exportar(['solo' => ['precio_igual_al_costo'], 'columnas' => ['nombre', 'costo', 'precio']]);

        $this->assertTrue($igual['ok'], json_encode($igual));
        $this->assertSame(3, $igual['filas']);
        $this->assertSame(['A igual exacto U256', 'B medio peso menos U256', 'D cuarenta centavos mas U256'], $this->nombres_del_excel($igual['link']));

        // Sin article.cost (con el permiso de exportar, como en T131): los dos recortes dan el error del permiso de costo.
        $permiso_de_exportar = PermissionEmpresa::where('slug', 'article.excel.export')->first()
            ?: PermissionEmpresa::forceCreate(['slug' => 'article.excel.export', 'name' => 'article.excel.export', 'model_name' => 'Asistente']);

        $sin_costo = $this->empleado(['article.excel.export']);

        foreach (['precio_menor_al_costo', 'precio_igual_al_costo'] as $recorte) {
            $r = $this->exportar(['solo' => [$recorte]], $sin_costo);

            $this->assertFalse($r['ok'], $recorte . ' sin article.cost tiene que dar error: ' . json_encode($r));
            $this->assertStringContainsString('permiso para ver costos', $r['error']);
        }

        $this->assertNotNull($permiso_de_exportar);
    }

    /**
     * 🔴 CA4: las descripciones de `valorizar_stock` y de `exportar_articulos_excel` nombran los dos recortes nuevos.
     *
     * @test
     */
    public function test_descripciones_nombran_los_dos_recortes()
    {
        $descripciones = [];

        foreach ((new AsistenteIaService())->herramientas_de_lectura() as $herramienta) {
            $descripciones[$herramienta['name']] = json_encode($herramienta, JSON_UNESCAPED_UNICODE);
        }

        foreach (['valorizar_stock', 'exportar_articulos_excel'] as $nombre) {
            $this->assertArrayHasKey($nombre, $descripciones);
            $this->assertStringContainsString('precio_menor_al_costo', $descripciones[$nombre], $nombre . ' no nombra precio_menor_al_costo');
            $this->assertStringContainsString('precio_igual_al_costo', $descripciones[$nombre], $nombre . ' no nombra precio_igual_al_costo');
        }
    }
}
