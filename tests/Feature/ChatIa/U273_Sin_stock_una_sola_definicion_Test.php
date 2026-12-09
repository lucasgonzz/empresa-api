<?php

namespace Tests\Feature\ChatIa;

use App\Http\Controllers\Helpers\asistente_ia\ArchivosDelAgenteIaHelper;
use App\Http\Controllers\Helpers\asistente_ia\FiltroDeArticulosIaHelper;
use App\Models\AiConversation;
use App\Models\Article;
use App\Services\AsistenteIa\AsistenteIaService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\EmpresaTestCase;

/**
 * Misión asistente-diario-20261209, unidad U273 (J1) — «sin stock» tiene UNA sola definición y el asistente da el desglose.
 *
 * 🔴 EL CASO REAL (San Blas, 08/12): el asistente dijo «463 artículos en cero» (contar_articulos_por_filtro con `stock igual 0`,
 * es decir `stock = 0`) y el Excel de «sin stock» trajo 599 filas (`stock IS NULL OR stock <= 0`). 599 − 463 = 136 negativos y
 * artículos con el stock sin cargar: ninguna de las dos cifras estaba mal, pero la persona vio dos números para lo mismo.
 *
 * Contrato (CA1, CA2 del PLAN):
 *  - `valorizar_stock` devuelve `sin_stock = {en_cero, negativos, sin_stock_cargado, total_sin_stock}` (activos y no borrados);
 *  - `exportar_articulos_excel` con `solo: ['sin_stock']` trae las mismas filas que `total_sin_stock` y lleva el mismo desglose;
 *  - `contar_articulos_por_filtro` con un filtro de stock «en cero» sigue dando `total` = los que están en cero (no se cambia
 *    la semántica del filtro) pero suma `desglose_sin_stock` (los mismos filtros menos el de stock); sin filtro de stock no lo trae;
 *  - el system prompt trae la consigna del desglose y la descripción de `valorizar_stock` nombra `sin_stock`.
 *
 * Nada sale a la red. PHP 7.4: sin match, str_contains, ?->, argumentos nombrados, union types.
 *
 * @group chat-ia
 */
class U273_Sin_stock_una_sola_definicion_Test extends EmpresaTestCase
{
    use EnviosAClientesFixtures;

    protected function setUp(): void
    {
        parent::setUp();

        $this->armar_negocio();

        Storage::fake(ArchivosDelAgenteIaHelper::DISCO);
    }

    /**
     * Un artículo del dueño con el stock EXACTO pedido (null incluido: se escribe después del alta para que nada lo mueva).
     *
     * @param  string  $nombre
     * @param  float|null  $stock
     * @param  string  $status
     * @return Article
     */
    protected function articulo_con_stock($nombre, $stock, $status = 'active')
    {
        $articulo = Article::create([
            'name'    => $nombre,
            'user_id' => $this->dueno->id,
            'status'  => $status,
            'cost'    => 100,
        ]);

        DB::table('articles')->where('id', $articulo->id)->update(['stock' => $stock, 'final_price' => 150]);

        return $articulo->fresh();
    }

    /**
     * El catálogo del CA1: 10 activos (4 con stock, 3 en cero, 2 en −1, 1 con stock null), más un inactivo en cero y un borrado
     * en cero que NO cuentan.
     *
     * @return void
     */
    protected function armar_catalogo_del_caso()
    {
        foreach ([5, 8, 1, 20] as $i => $stock) {
            $this->articulo_con_stock('zz-u273 con stock ' . $i, $stock);
        }

        foreach ([0, 0, 0] as $i => $stock) {
            $this->articulo_con_stock('zz-u273 en cero ' . $i, $stock);
        }

        foreach ([0, 1] as $i) {
            $this->articulo_con_stock('zz-u273 negativo ' . $i, -1);
        }

        $this->articulo_con_stock('zz-u273 sin stock cargado', null);

        $this->articulo_con_stock('zz-u273 inactivo en cero', 0, 'inactive');

        $this->articulo_con_stock('zz-u273 borrado en cero', 0)->delete();
    }

    /** El desglose esperado del catálogo del caso. */
    protected function desglose_esperado()
    {
        return ['en_cero' => 3, 'negativos' => 2, 'sin_stock_cargado' => 1, 'total_sin_stock' => 6];
    }

    /**
     * Ejecuta una herramienta por el despacho real del bucle y devuelve el cuerpo decodificado.
     *
     * @param  string  $herramienta
     * @param  array  $input
     * @return array
     */
    protected function correr($herramienta, array $input)
    {
        list($conversation, $assistant) = $this->vuelta('cuántos artículos están sin stock');

        $resultados = (new AsistenteIaService())->execute_tool_calls([[
            'type'  => 'tool_use',
            'id'    => 'toolu_u273_' . uniqid(),
            'name'  => $herramienta,
            'input' => $input,
        ]], $conversation, $assistant);

        $this->assertArrayNotHasKey('is_error', $resultados[0], $resultados[0]['content']);

        return json_decode($resultados[0]['content'], true);
    }

    /**
     * 🔴 CA1 (a): `valorizar_stock` trae `sin_stock` con las tres partes y el total (la definición del Excel: NULL o ≤ 0).
     * Hoy la clave no existe: sólo da `articulos_con_stock` y `con_stock_negativo`.
     *
     * @test
     */
    public function test_ca1a_valorizar_stock_trae_el_desglose_de_sin_stock()
    {
        $this->armar_catalogo_del_caso();

        $r = $this->correr('valorizar_stock', []);

        $this->assertTrue($r['ok'], json_encode($r));
        $this->assertArrayHasKey('sin_stock', $r, 'valorizar_stock tiene que traer el desglose «sin_stock»: ' . json_encode(array_keys($r)));
        $this->assertEquals($this->desglose_esperado(), $r['sin_stock']);
    }

    /**
     * 🔴 CA1 (b): `exportar_articulos_excel` con `solo: ['sin_stock']` trae 6 filas (las mismas que `total_sin_stock`) y la respuesta
     * lleva el mismo desglose. La clave del desglose en la respuesta del Excel es `sin_stock` (como en valorizar_stock); se acepta
     * también `desglose_sin_stock` (como en el conteo) porque el PLAN dice sólo «el mismo desglose en la respuesta».
     * Hoy las 6 filas ya salen (el recorte existe) pero la respuesta no trae ningún desglose.
     *
     * @test
     */
    public function test_ca1b_el_excel_de_sin_stock_trae_las_seis_filas_y_el_desglose()
    {
        $this->armar_catalogo_del_caso();

        $r = $this->correr('exportar_articulos_excel', ['solo' => ['sin_stock'], 'columnas' => ['nombre', 'stock']]);

        $this->assertTrue($r['ok'], json_encode($r));
        $this->assertSame(6, $r['filas'], 'El Excel de «sin stock» trae los 6 (en cero + negativos + sin cargar).');

        $desglose = isset($r['sin_stock']) ? $r['sin_stock'] : (isset($r['desglose_sin_stock']) ? $r['desglose_sin_stock'] : null);

        $this->assertNotNull($desglose, 'La respuesta del Excel tiene que llevar el desglose de sin stock: ' . json_encode(array_keys($r)));
        $this->assertEquals($this->desglose_esperado(), $desglose);
    }

    /**
     * 🔴 CA1 (c): `contar_articulos_por_filtro` con `stock igual 0` da `total` 3 (el filtro no cambia) y trae `desglose_sin_stock`
     * idéntico al de valorizar; sin filtro de stock NO trae la clave. Hoy no hay desglose (esa es la mitad del malentendido).
     *
     * @test
     */
    public function test_ca1c_el_conteo_de_stock_en_cero_trae_el_desglose()
    {
        $this->armar_catalogo_del_caso();

        $con_filtro = FiltroDeArticulosIaHelper::contar_para_la_ia($this->dueno->id, ['filtros' => [['campo' => 'stock', 'operador' => 'igual', 'valor' => 0]]]);

        $this->assertTrue($con_filtro['ok'], json_encode($con_filtro));
        $this->assertSame(3, $con_filtro['total'], 'El filtro «stock igual 0» sigue contando sólo los que están en cero.');
        $this->assertArrayHasKey('desglose_sin_stock', $con_filtro, 'El conteo de stock en cero tiene que traer el desglose: ' . json_encode(array_keys($con_filtro)));
        $this->assertEquals($this->desglose_esperado(), $con_filtro['desglose_sin_stock']);

        $sin_filtro_de_stock = FiltroDeArticulosIaHelper::contar_para_la_ia($this->dueno->id, ['filtros' => [['campo' => 'nombre', 'operador' => 'contiene', 'valor' => 'zz-u273']]]);

        $this->assertTrue($sin_filtro_de_stock['ok'], json_encode($sin_filtro_de_stock));
        $this->assertSame(10, $sin_filtro_de_stock['total']);
        $this->assertArrayNotHasKey('desglose_sin_stock', $sin_filtro_de_stock, 'Sin filtro de stock no hay desglose.');
    }

    /**
     * 🔴 CA2: el system prompt trae la consigna del desglose (contestá «sin stock» con en cero + negativos + sin stock cargado y
     * decí los tres números) y la descripción de `valorizar_stock` menciona `sin_stock`. Las frases exactas son las que este test
     * fija: `total_sin_stock`, `desglose_sin_stock` y «sin stock cargado» en el prompt; `sin_stock` en la descripción.
     *
     * @test
     */
    public function test_ca2_el_prompt_y_la_descripcion_traen_la_consigna_del_desglose()
    {
        $conversation = AiConversation::create(['user_id' => $this->dueno->id, 'auth_user_id' => $this->dueno->id]);

        $prompt = (new AsistenteIaService())->build_system_prompt($conversation, $this->dueno, true);

        // Con assertNotFalse(strpos) y no assertStringContainsString: si falla, no vuelca el prompt entero (decenas de KB) en la salida.
        $this->assertNotFalse(strpos($prompt, 'total_sin_stock'), 'El prompt tiene que mandar a contestar «sin stock» con `total_sin_stock` del desglose.');
        $this->assertNotFalse(strpos($prompt, 'desglose_sin_stock'), 'El prompt tiene que nombrar `desglose_sin_stock`.');
        $this->assertNotFalse(strpos($prompt, 'sin stock cargado'), 'El prompt tiene que nombrar «sin stock cargado».');

        $descripcion = '';

        foreach ((new AsistenteIaService())->herramientas_de_lectura() as $herramienta) {
            if ($herramienta['name'] === 'valorizar_stock') {
                $descripcion = $herramienta['description'];
            }
        }

        $this->assertNotSame('', $descripcion, 'valorizar_stock tiene que estar entre las herramientas de lectura.');
        $this->assertStringContainsString('sin_stock', $descripcion);
    }
}
