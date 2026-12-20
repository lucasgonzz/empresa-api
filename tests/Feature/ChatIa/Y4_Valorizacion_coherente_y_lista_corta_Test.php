<?php

namespace Tests\Feature\ChatIa;

use App\Http\Controllers\Helpers\asistente_ia\ArchivosDelAgenteIaHelper;
use App\Models\AiConversation;
use App\Models\Article;
use App\Services\AsistenteIa\AsistenteIaService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\EmpresaTestCase;

/**
 * Misión asistente-diario-20261220, Y4 — la valorización que no cierra y el Excel cuando pidieron «por acá».
 *
 * 🔴 EL CASO REAL (Pesca Mayorista, conversación 152, mensajes 828–837). «Cuánta plata hay hoy en mercadería»: el
 * asistente dio 1.059 artículos con stock y después «1.056 de los 1.056» con precio igual al costo más «2 sin
 * precio»: no cierra (1.058). Preguntado si de todo el catálogo sólo 1.056 tenían stock, contestó que no había
 * medido el total. Y ante «Pásame por acá esos artículos» (eran 2) mandó otra vez un Excel.
 *
 * La causa: los contadores de `valorizar_stock` son de ejes distintos (con stock, con costo, con precio) y el
 * hallazgo decía «N de M artículos con stock» donde M era «con stock Y con costo»; el total de artículos activos
 * del catálogo no viaja; y no hay ninguna regla de «lista corta en el chat».
 *
 * Lo que fija este archivo (CA13–CA16 del PLAN):
 *
 *  - CA13: la respuesta suma `con_stock_y_precio`, `con_stock_y_costo`, `total_articulos_activos` y `cuadre`
 *    (una oración armada por el servidor), y el hallazgo aclara cuántos con stock no tienen costo;
 *  - CA14: «precio igual al costo» exige precio mayor a 0 (costo $0,50 con precio 0 no es «igual»);
 *  - CA15: con «por acá» y hasta 10 filas no se arma archivo: las filas viajan en `en_el_chat`; con más, sigue el
 *    Excel y avisa por qué; sin «por acá», el Excel de siempre;
 *  - CA16: el prompt trae la regla de la lista corta una sola vez, en los cuatro canales, y el ejemplo del hallazgo
 *    ya no repite la confusión.
 *
 * PHP 7.4: sin match, str_contains, ?->, argumentos nombrados, union types, promoción de constructor,
 * readonly, enum ni #[...].
 *
 * @group chat-ia
 */
class Y4_Valorizacion_coherente_y_lista_corta_Test extends EmpresaTestCase
{
    use EnviosAClientesFixtures;

    /** La regla del prompt, literal (una sola vez en cada canal). */
    const REGLA_DE_LISTA_CORTA = 'Si piden una lista «por acá» y son hasta 10 filas, escribila en el texto; el Excel es para más.';

    protected function setUp(): void
    {
        parent::setUp();

        $this->armar_negocio(['dollar' => 1000]);

        Storage::fake(ArchivosDelAgenteIaHelper::DISCO);
    }

    // ---------------------------------------------------------------------
    // Fixture
    // ---------------------------------------------------------------------

    /**
     * Un artículo con sus valores EXACTOS (se escriben después del alta para que ningún cálculo los mueva).
     *
     * @param  string  $nombre
     * @param  float  $stock
     * @param  float|null  $costo
     * @param  float|null  $precio
     * @param  array  $extras  Columnas de más (status, deleted_at…).
     * @return Article
     */
    protected function articulo_y4($nombre, $stock, $costo, $precio, array $extras = [])
    {
        $articulo = Article::create([
            'name'    => $nombre,
            'user_id' => $this->dueno->id,
            'status'  => 'active',
            'stock'   => $stock,
            'cost'    => $costo,
        ]);

        DB::table('articles')->where('id', $articulo->id)->update(array_merge([
            'final_price' => $precio,
            'cost'        => $costo,
            'stock'       => $stock,
        ], $extras));

        return $articulo->fresh();
    }

    /**
     * El catálogo de CA13: 5 activos con stock (2 con precio = costo, 2 con precio 0 y costo 0, 1 con precio 300 y
     * sin costo) y 4 que no cuentan: stock 0, stock negativo, inactivo y borrado.
     *
     * @return void
     */
    protected function catalogo_que_tiene_que_cerrar()
    {
        $this->articulo_y4('Igual 100 ZZY4', 1, 100, 100);
        $this->articulo_y4('Igual 200 ZZY4', 1, 200, 200);
        $this->articulo_y4('Sin nada A ZZY4', 1, 0, 0);
        $this->articulo_y4('Sin nada B ZZY4', 1, 0, 0);
        $this->articulo_y4('Sin costo ZZY4', 1, null, 300);

        $this->articulo_y4('Stock cero ZZY4', 0, 10, 20);
        $this->articulo_y4('Stock negativo ZZY4', -2, 10, 20);
        $this->articulo_y4('Inactivo ZZY4', 4, 10, 20, ['status' => 'inactive']);
        $this->articulo_y4('Borrado ZZY4', 4, 10, 20, ['deleted_at' => now()]);
    }

    /**
     * Corre una herramienta de lectura por el despacho real del loop.
     *
     * @param  string  $herramienta
     * @param  array  $input
     * @param  string  $pedido  El último mensaje de la persona.
     * @return array
     */
    protected function herramienta_de_lectura($herramienta, array $input, $pedido)
    {
        list($conversation, $assistant) = $this->vuelta($pedido);

        $resultados = (new AsistenteIaService())->execute_tool_calls([[
            'type'  => 'tool_use',
            'id'    => 'toolu_y4_' . uniqid(),
            'name'  => $herramienta,
            'input' => $input,
        ]], $conversation, $assistant);

        $this->assertCount(1, $resultados);
        $this->assertArrayNotHasKey('is_error', $resultados[0], $resultados[0]['content']);

        return json_decode($resultados[0]['content'], true);
    }

    /**
     * @param  string  $pedido
     * @return array
     */
    protected function valorizar($pedido = 'cuánta plata hay hoy en mercadería')
    {
        return $this->herramienta_de_lectura('valorizar_stock', [], $pedido);
    }

    /**
     * @param  array  $input
     * @param  string  $pedido
     * @return array
     */
    protected function exportar(array $input, $pedido)
    {
        return $this->herramienta_de_lectura('exportar_articulos_excel', $input, $pedido);
    }

    // ---------------------------------------------------------------------
    // CA13, CA14 — los contadores
    // ---------------------------------------------------------------------

    /**
     * 🔴 CA13: los contadores cierran entre sí y con el catálogo, y la oración `cuadre` los dice armados por el
     * servidor. El hallazgo dice de cuántos «con stock» habla y cuántos no tienen costo.
     *
     * @test
     */
    public function contadores_que_cierran()
    {
        $this->catalogo_que_tiene_que_cerrar();

        $r = $this->valorizar();

        $this->assertSame(5, $r['articulos_con_stock']);
        $this->assertSame(2, $r['con_stock_sin_precio']);
        $this->assertSame(3, $r['con_stock_sin_costo']);

        $this->assertArrayHasKey('con_stock_y_precio', $r, 'Falta el contador de los que tienen precio: ' . json_encode(array_keys($r)));
        $this->assertSame(3, $r['con_stock_y_precio']);
        $this->assertSame(2, $r['con_stock_y_costo']);
        $this->assertSame(7, $r['total_articulos_activos'], 'Activos y no borrados: los 5 con stock, el de stock cero y el negativo.');

        $this->assertSame(
            'De 5 artículos con stock: 3 con precio y 2 sin precio; 2 con costo y 3 sin costo. En total hay 7 artículos activos.',
            $r['cuadre']
        );

        $this->assertStringContainsString('Para contar los números usá cuadre tal cual; no sumes contadores de ejes distintos.', $r['nota']);

        // El hallazgo: el texto de siempre (U275) más de qué base sale el denominador.
        $this->assertArrayHasKey('hallazgo_margen_cero', $r);
        $this->assertStringContainsString('2 de 2 artículos con stock tienen el precio igual al costo', $r['hallazgo_margen_cero']['texto']);
        $this->assertStringContainsString('de los 5 con stock, 3 no tienen costo', $r['hallazgo_margen_cero']['texto']);
    }

    /**
     * CA13: con un filtro el total es el de ese filtro y la oración lo dice.
     *
     * @test
     */
    public function el_cuadre_de_un_filtro_dice_que_es_de_ese_filtro()
    {
        $this->catalogo_que_tiene_que_cerrar();

        $r = $this->herramienta_de_lectura('valorizar_stock', ['filtros' => [['campo' => 'nombre', 'operador' => 'contiene', 'valor' => 'Igual']]], 'cuánta plata hay en los Igual');

        $this->assertArrayHasKey('cuadre', $r, json_encode($r));
        $this->assertSame(2, $r['total_articulos_activos']);
        $this->assertStringEndsWith('En total hay 2 artículos activos en ese filtro.', $r['cuadre']);
    }

    /**
     * 🔴 CA14: un artículo con costo $0,50 y precio 0 no tiene «el precio igual al costo»: no tiene precio.
     *
     * @test
     */
    public function igual_al_costo_exige_precio()
    {
        $this->articulo_y4('Costo de centavos ZZY4', 3, 0.50, 0);

        $r = $this->valorizar();

        $this->assertSame(1, $r['articulos_con_stock']);
        $this->assertSame(1, $r['con_stock_sin_precio']);
        $this->assertSame(0, $r['con_stock_y_precio_igual_al_costo'], 'Sin precio no hay «precio igual al costo».');
    }

    // ---------------------------------------------------------------------
    // CA15 — la lista corta en el chat
    // ---------------------------------------------------------------------

    /**
     * 🔴 CA15: «Pásame por acá esos artículos» con 2 filas: no se arma archivo, las filas viajan para escribirlas.
     *
     * @test
     */
    public function por_aca_sin_archivo()
    {
        $this->catalogo_que_tiene_que_cerrar();

        $r = $this->exportar(['solo' => ['sin_precio']], 'Pásame por acá esos artículos');

        $this->assertTrue($r['ok'], json_encode($r));
        $this->assertArrayHasKey('en_el_chat', $r, 'La persona pidió «por acá» y son 2: no se arma Excel. ' . json_encode($r));
        $this->assertTrue($r['en_el_chat']);
        $this->assertArrayNotHasKey('link', $r);
        $this->assertCount(2, $r['filas']);
        $this->assertSame(2, $r['total']);

        $nombres = array_column($r['filas'], 'nombre');
        sort($nombres);
        $this->assertSame(['Sin nada A ZZY4', 'Sin nada B ZZY4'], $nombres);

        $this->assertArrayHasKey('precio', $r['filas'][0]);
        $this->assertArrayHasKey('stock', $r['filas'][0]);
        $this->assertSame('La persona lo pidió por acá: escribí estas filas en el texto, una por renglón; no hay archivo ni link.', $r['nota']);

        $this->assertSame([], Storage::disk(ArchivosDelAgenteIaHelper::DISCO)->allFiles(), 'No se escribió ningún archivo.');
    }

    /**
     * CA15: pidiendo el Excel, el Excel de siempre (con su link).
     *
     * @test
     */
    public function excel_como_siempre()
    {
        $this->catalogo_que_tiene_que_cerrar();

        $r = $this->exportar(['solo' => ['sin_precio']], 'pasame el Excel de los sin precio');

        $this->assertTrue($r['ok'], json_encode($r));
        $this->assertArrayHasKey('link', $r);
        $this->assertStringContainsString('/asistente/archivo/', $r['link']);
        $this->assertArrayNotHasKey('en_el_chat', $r);
    }

    /**
     * 🔴 CA15: con «por acá» pero 12 filas no entran en el chat: sigue el Excel y se avisa por qué.
     *
     * @test
     */
    public function por_aca_con_doce_va_excel()
    {
        for ($i = 1; $i <= 12; $i++) {
            $this->articulo_y4(sprintf('Sin precio %02d ZZY4', $i), 2, 10, 0);
        }

        $r = $this->exportar(['solo' => ['sin_precio']], 'pasame esos por acá');

        $this->assertTrue($r['ok'], json_encode($r));
        $this->assertArrayHasKey('link', $r, 'Con 12 filas va el Excel.');
        $this->assertArrayNotHasKey('en_el_chat', $r);
        $this->assertArrayHasKey('nota_lista_larga', $r, json_encode(array_keys($r)));
        $this->assertSame('Son 12: no entran en el chat, por eso va el Excel; decilo.', $r['nota_lista_larga']);
    }

    // ---------------------------------------------------------------------
    // CA16 — el prompt
    // ---------------------------------------------------------------------

    /**
     * 🔴 CA16: la regla de la lista corta va una sola vez en el prompt de los cuatro canales, y el ejemplo del
     * hallazgo ya no repite la confusión de «artículos con stock» contra «con costo».
     *
     * @test
     */
    public function reglas_del_prompt()
    {
        $conversation = AiConversation::create(['user_id' => $this->dueno->id, 'auth_user_id' => $this->dueno->id]);

        $service = new AsistenteIaService();

        // [con_acciones, es_whatsapp, es_app]
        foreach ([[true, false, false], [false, false, false], [true, true, false], [true, false, true]] as $caso) {

            $prompt = $service->build_system_prompt($conversation, $this->dueno, $caso[0], $caso[1], $caso[2]);

            $etiqueta = json_encode($caso);

            $this->assertSame(1, substr_count($prompt, 'Si piden una lista «por acá» y son hasta 10 filas, escribila en el texto'), 'Una sola vez. ' . $etiqueta);
            $this->assertStringContainsString(self::REGLA_DE_LISTA_CORTA, $prompt, $etiqueta);
            $this->assertStringContainsString('artículos con stock y costo cargado', $prompt, $etiqueta);
            $this->assertStringNotContainsString('942 de 1.053 artículos con stock tienen', $prompt, $etiqueta);
        }
    }
}
