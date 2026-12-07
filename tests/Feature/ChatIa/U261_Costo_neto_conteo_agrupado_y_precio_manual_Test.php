<?php

namespace Tests\Feature\ChatIa;

use App\Http\Controllers\Helpers\asistente_ia\ArchivosDelAgenteIaHelper;
use App\Http\Controllers\Helpers\asistente_ia\FiltroDeArticulosIaHelper;
use App\Http\Controllers\Helpers\asistente_ia\ResumenDeDatosIaHelper;
use App\Models\AiArchivo;
use App\Models\AiConversation;
use App\Models\Article;
use App\Models\Brand;
use App\Models\Provider;
use App\Models\User;
use App\Services\AsistenteIa\AsistenteIaService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Tests\EmpresaTestCase;

/**
 * Misión asistente-diario-20261207, unidad U7 (H7 + H8 + H13) — textos que inducían a error y una sola forma de contar el
 * precio manual.
 *
 * 🔴 LOS CASOS REALES (Pesca Mayorista):
 *  - H7 (msj 685-686): «cuántos artículos de cada marca tienen cada proveedor» y el asistente paginó artículos en lugar de usar
 *    `resumir_datos` con dos agrupaciones (que ya existe). Faltaba decirlo en la descripción.
 *  - H8 (msj 724): «los artículos guardan un solo costo, que es con IVA». Falso: `articles.cost` se guarda NETO. Ningún texto del
 *    asistente decía qué es el costo respecto del IVA; el modelo lo inventó.
 *  - H13 (msj 716-726): 570, 569 y 567 artículos con precio manual según qué herramienta contó; `consultar_datos` cuenta `price =
 *    0` como cargado y el Excel no tenía columna de precio manual.
 *
 * Contrato (CA17-CA20): la descripción de `resumir_datos` trae el ejemplo marca × proveedor; el system prompt dice, según la
 * cuenta, que el costo guardado es NETO (o que en un monotributista migrado el IVA no se suma a nada); el Excel de artículos
 * tiene la columna `precio_manual` (articles.price, vacía si null o 0) y el prompt manda contar el precio manual con
 * `contar_articulos_por_filtro`.
 *
 * PHP 7.4: sin match, str_contains, ?->, argumentos nombrados, union types.
 *
 * @group chat-ia
 */
class U261_Costo_neto_conteo_agrupado_y_precio_manual_Test extends EmpresaTestCase
{
    use EnviosAClientesFixtures;

    protected function setUp(): void
    {
        parent::setUp();

        $this->armar_negocio();

        Storage::fake(ArchivosDelAgenteIaHelper::DISCO);
    }

    /**
     * Un artículo del dueño con los valores que se pasen (el precio manual se escribe después del alta, exacto).
     *
     * @param  string  $nombre
     * @param  array  $atributos
     * @param  mixed  $precio_manual
     * @return Article
     */
    protected function articulo_con($nombre, array $atributos = [], $precio_manual = null)
    {
        $articulo = Article::create(array_merge([
            'name'    => $nombre,
            'user_id' => $this->dueno->id,
            'status'  => 'active',
            'cost'    => 100,
        ], $atributos));

        DB::table('articles')->where('id', $articulo->id)->update(['price' => $precio_manual, 'final_price' => is_null($precio_manual) ? 150 : $precio_manual]);

        return $articulo->fresh();
    }

    /**
     * El system prompt para un dueño dado, con acciones habilitadas.
     *
     * @param  User  $dueno
     * @return string
     */
    protected function prompt_de(User $dueno)
    {
        $conversation = AiConversation::create(['user_id' => $dueno->id, 'auth_user_id' => $dueno->id]);

        return (new AsistenteIaService())->build_system_prompt($conversation, $dueno, true);
    }

    /**
     * Un dueño nuevo con la configuración fiscal que se pase.
     *
     * @param  array  $configuracion
     * @return User
     */
    protected function dueno_con(array $configuracion)
    {
        $dueno = User::create([
            'name'     => 'Dueño U261',
            'email'    => 'u261-' . uniqid() . '@test.local',
            'password' => Hash::make('secret'),
        ]);

        $dueno->forceFill($configuracion)->save();

        return $dueno->fresh();
    }

    /**
     * 🔴 CA17 (H7): la descripción de `resumir_datos` trae el ejemplo marca × proveedor («brand_id», «provider_id», «nunca lo
     * armes paginando»); y `ResumenDeDatosIaHelper::resumir` sobre `article` con las dos agrupaciones devuelve el conteo por par
     * con nombres (esto último ya funciona hoy: es lo que el texto tiene que enseñar a usar).
     *
     * @test
     */
    public function test_conteo_marca_por_proveedor_y_descripcion()
    {
        $surfish = Brand::create(['name' => 'Surfish U261', 'user_id' => $this->dueno->id]);
        $bando   = Brand::create(['name' => 'Bando U261', 'user_id' => $this->dueno->id]);

        $prov_surfish  = Provider::create(['name' => 'Surfish U261', 'user_id' => $this->dueno->id]);
        $prov_albatros = Provider::create(['name' => 'Albatros U261', 'user_id' => $this->dueno->id]);

        $this->articulo_con('zz-u261 uno', ['brand_id' => $surfish->id, 'provider_id' => $prov_surfish->id]);
        $this->articulo_con('zz-u261 dos', ['brand_id' => $surfish->id, 'provider_id' => $prov_surfish->id]);
        $this->articulo_con('zz-u261 tres', ['brand_id' => $surfish->id, 'provider_id' => $prov_albatros->id]);
        $this->articulo_con('zz-u261 cuatro', ['brand_id' => $bando->id, 'provider_id' => $prov_albatros->id]);

        $resultado = ResumenDeDatosIaHelper::resumir(
            $this->dueno->id,
            'article',
            [],
            [['campo' => 'brand_id'], ['campo' => 'provider_id']],
            [['funcion' => 'conteo']]
        );

        $this->assertArrayNotHasKey('error', $resultado, json_encode($resultado));

        $pares = [];

        foreach ($resultado['grupos'] as $grupo) {
            $pares[$grupo['grupo_etiqueta']['brand_id'] . ' x ' . $grupo['grupo_etiqueta']['provider_id']] = (int) $grupo['conteo'];
        }

        $this->assertSame(2, $pares['Surfish U261 x Surfish U261']);
        $this->assertSame(1, $pares['Surfish U261 x Albatros U261']);
        $this->assertSame(1, $pares['Bando U261 x Albatros U261']);

        // La descripción de la herramienta enseña a pedirlo.
        $descripcion = '';

        foreach ((new AsistenteIaService())->herramientas_de_lectura() as $herramienta) {
            if ($herramienta['name'] === 'resumir_datos') {
                $descripcion = $herramienta['description'];
            }
        }

        $this->assertNotSame('', $descripcion, 'resumir_datos tiene que estar entre las herramientas de lectura.');
        $this->assertStringContainsString('brand_id', $descripcion);
        $this->assertStringContainsString('provider_id', $descripcion);
        $this->assertStringContainsString('nunca lo armes paginando', $descripcion);
    }

    /**
     * 🔴 CA18 (H8): el system prompt dice qué es el costo respecto del IVA, según la cuenta: legacy sin IVA al costo → NETO, y
     * nunca digas que incluye IVA; con `aplicar_iva_al_costo` → NETO y el sistema le suma el IVA antes del margen; monotributista
     * migrado → el IVA no se suma ni al costo ni al precio. Hoy no hay ninguna de las tres líneas.
     *
     * @test
     */
    public function test_el_prompt_dice_que_el_costo_es_neto_segun_la_cuenta()
    {
        $legacy = $this->dueno_con(['usar_condicion_fiscal_en_costeo' => 0, 'aplicar_iva_al_costo' => 0]);

        $prompt = $this->prompt_de($legacy);

        $this->assertStringContainsString('El costo guardado de un artículo es NETO, sin IVA', $prompt);
        $this->assertStringContainsString('Nunca digas que el costo incluye IVA', $prompt);

        $con_iva_al_costo = $this->dueno_con(['usar_condicion_fiscal_en_costeo' => 0, 'aplicar_iva_al_costo' => 1]);

        $prompt = $this->prompt_de($con_iva_al_costo);

        $this->assertStringContainsString('El costo guardado de un artículo es NETO, sin IVA', $prompt);
        $this->assertStringContainsString('le suma el IVA al costo antes del margen', $prompt);

        $monotributista = $this->dueno_con(['usar_condicion_fiscal_en_costeo' => 1, 'condicion_iva_precios' => User::CONDICION_MT]);

        $prompt = $this->prompt_de($monotributista);

        $this->assertStringContainsString('el IVA no se suma ni al costo ni al precio', $prompt);
        $this->assertStringNotContainsString('El costo guardado de un artículo es NETO, sin IVA', $prompt, 'Para el monotributista no hay un costo «neto» y otro «con IVA».');
    }

    /**
     * Las filas (nombre, precio manual) del Excel del link, sin el encabezado.
     *
     * @param  string  $link
     * @return array
     */
    protected function filas_del_excel($link)
    {
        $uuid = basename((string) parse_url($link, PHP_URL_PATH));

        $archivo = AiArchivo::where('uuid', $uuid)->firstOrFail();

        $hoja = IOFactory::load(Storage::disk(ArchivosDelAgenteIaHelper::DISCO)->path($archivo->path))->getActiveSheet();

        $filas = [['encabezado' => [$hoja->getCell('A1')->getValue(), $hoja->getCell('B1')->getValue()]]];

        for ($fila = 2; $fila <= $hoja->getHighestRow(); $fila++) {
            $filas[] = [$hoja->getCell('A' . $fila)->getValue(), $hoja->getCell('B' . $fila)->getValue()];
        }

        return $filas;
    }

    /**
     * 🔴 CA19 (H13): con artículos de precio manual 500 (stock 0), 600 (stock 3), 0, null y uno de 700 borrado,
     * `contar_articulos_por_filtro` con `precio_manual no_en_blanco` da 2 y `exportar_articulos_excel` con el MISMO filtro y las
     * columnas [nombre, precio_manual] da 2 filas con 500 y 600 en la columna «Precio manual». Hoy la columna no existe.
     *
     * @test
     */
    public function test_conteo_y_excel_de_precio_manual_coinciden()
    {
        $this->articulo_con('zz-u261 manual 500', ['stock' => 0], 500);
        $this->articulo_con('zz-u261 manual 600', ['stock' => 3], 600);
        $this->articulo_con('zz-u261 manual cero', ['stock' => 1], 0);
        $this->articulo_con('zz-u261 sin manual', ['stock' => 1], null);

        $borrado = $this->articulo_con('zz-u261 manual 700 borrado', ['stock' => 1], 700);
        $borrado->delete();

        $filtros = [['campo' => 'precio_manual', 'operador' => 'no_en_blanco']];

        $conteo = FiltroDeArticulosIaHelper::contar_para_la_ia($this->dueno->id, ['filtros' => $filtros]);

        $this->assertTrue($conteo['ok'], json_encode($conteo));
        $this->assertSame(2, $conteo['total'], 'Sin el 0, sin el null y sin el borrado.');

        list($conversation, $assistant) = $this->vuelta('pasame en un Excel los que tienen precio manual');

        $resultados = (new AsistenteIaService())->execute_tool_calls([[
            'type'  => 'tool_use',
            'id'    => 'toolu_excel_art_' . uniqid(),
            'name'  => 'exportar_articulos_excel',
            'input' => ['filtros' => $filtros, 'columnas' => ['nombre', 'precio_manual']],
        ]], $conversation, $assistant);

        $this->assertArrayNotHasKey('is_error', $resultados[0], $resultados[0]['content']);

        $r = json_decode($resultados[0]['content'], true);

        $this->assertTrue($r['ok'], 'La columna precio_manual tiene que existir: ' . json_encode($r));
        $this->assertSame($conteo['total'], $r['filas'], 'El Excel y el conteo dicen lo mismo.');

        $filas = $this->filas_del_excel($r['link']);

        $this->assertSame(['Artículo', 'Precio manual'], $filas[0]['encabezado']);

        $precios = [$filas[1][1], $filas[2][1]];
        sort($precios);

        $this->assertEquals([500, 600], $precios);
    }

    /**
     * 🔴 CA20 (H13): el system prompt manda contar el precio manual con `contar_articulos_por_filtro` (y el Excel con ese mismo
     * filtro), no con `consultar_datos`.
     *
     * @test
     */
    public function test_regla_de_contar_el_precio_manual()
    {
        $prompt = $this->prompt_de($this->dueno);

        $this->assertStringContainsString('Precio manual: contalo con contar_articulos_por_filtro', $prompt);
    }
}
