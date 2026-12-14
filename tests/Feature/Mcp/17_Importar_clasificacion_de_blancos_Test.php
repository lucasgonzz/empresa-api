<?php

namespace Tests\Feature\Mcp;

use App\Http\Controllers\Helpers\asistente_ia\ImportacionPorMcpIaHelper;
use App\Models\Article;
use Tests\Feature\Mcp\Dobles\AyudasDeExcelPorMcp;

/**
 * Misión mcp-listas-excel, ronda 5 (revisión 4, R4-1): cada columna que el importador sabe leer cae en UN conjunto de la
 * clasificación de `permitir_valores_en_blanco` y su aviso dice sólo lo que el motor hace con ella.
 *
 *  (1) identifican  (2) se vacían  (3) quedan en 0  (4) texto o cero  (5) todo lo demás (sin efecto: precio, margen…)
 *
 * El test GUARDIÁN lee las columnas que el motor (ProcessRow) lee y las que consultan `permite_valores_en_blanco`, y falla si una
 * columna nueva no está clasificada: así agregarla al motor obliga a decidir qué pasa con su celda vacía por MCP.
 *
 * @group mcp
 *
 * IMPORTANTE: sintaxis de PHP 7.4 estricto.
 */
class Importar_clasificacion_de_blancos_Test extends McpTestCase
{
    use AyudasDeExcelPorMcp;

    /** @var string */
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
     * 🔴 (a) `precio` y `margen_de_ganancia` con la opción y la celda vacía se CONSERVAN (la Misión 44 descarta el cero) y el aviso
     * no dice «queda en 0» (sería falso): dice que una celda vacía no borra el dato.
     *
     * @test
     */
    public function precio_y_margen_se_conservan_y_el_aviso_no_promete_cero()
    {
        $articulo_id = $this->articulos_bulonera[0]->id;

        Article::where('id', $articulo_id)->update(['price' => 777, 'percentage_gain' => 30]);

        $sesion = $this->inicializar($this->token_con_permiso);

        $resultado = $this->estructurado($this->llamar('importar_articulos_excel', [
            'archivo_base64'             => $this->xlsx_en_base64([
                ['Codigo de proveedor', 'Precio', 'Margen de ganancia', 'Costo'],
                ['BUL-1', '', '', 101],
            ]),
            'proveedor'                  => 'Bulonera',
            'permitir_valores_en_blanco' => ['precio', 'margen_de_ganancia'],
        ], $sesion, $this->token_con_permiso));

        $this->assertArrayHasKey('import_id', $resultado, json_encode($resultado));

        $articulo = Article::find($articulo_id);

        $this->assertEquals(30, (float) $articulo->percentage_gain, 'El margen vacío se conserva.');
        $this->assertEquals(101, (float) $articulo->cost);

        $avisos = implode(' | ', $resultado['advertencias']);

        $this->assertStringContainsString('En «precio» una celda vacía no borra el dato.', $avisos);
        $this->assertStringContainsString('En «margen_de_ganancia» una celda vacía no borra el dato.', $avisos);
        $this->assertStringNotContainsString('queda en 0', $avisos, 'Para precio y margen el cero no existe: el aviso no lo puede prometer.');
    }

    /**
     * 🔴 (b) GUARDIÁN: toda columna que el motor lee o consulta está en exactamente uno de los conjuntos (1) a (4), o listada a
     * propósito en (5). Una columna nueva en ProcessRow rompe este test hasta que se la clasifique.
     *
     * @test
     */
    public function toda_columna_del_motor_esta_clasificada()
    {
        $fuente = file_get_contents(base_path('app/Http/Controllers/Helpers/import/article/ProcessRow.php'));

        // Las columnas de $props_to_add (la estructura real, literal por literal) y las que consultan permite_valores_en_blanco.
        preg_match_all("/'excel_column'\\s*=>\\s*'([a-z_0-9]+)'/", $fuente, $de_props);
        preg_match_all("/permite_valores_en_blanco\\('([a-z_0-9]+)'\\)/", $fuente, $consultadas);

        $del_motor = array_unique(array_merge($de_props[1], $consultadas[1]));

        $this->assertGreaterThan(10, count($del_motor), 'La lectura del motor tiene que encontrar sus columnas.');
        $this->assertContains('stock_minimo', $del_motor);
        $this->assertContains('descuentos', $del_motor);

        $conjuntos = [
            'identifican'  => ImportacionPorMcpIaHelper::CLAVES_QUE_IDENTIFICAN,
            'se vacían'    => ImportacionPorMcpIaHelper::CLAVES_QUE_SE_VACIAN,
            'quedan en 0'  => ImportacionPorMcpIaHelper::CLAVES_QUE_QUEDAN_EN_CERO,
            'texto o cero' => ImportacionPorMcpIaHelper::CLAVES_TEXTO_O_CERO,
        ];

        $sin_efecto = ImportacionPorMcpIaHelper::CLAVES_SIN_EFECTO;

        foreach ($del_motor as $clave) {

            $en = [];

            foreach ($conjuntos as $nombre => $claves) {
                if (in_array($clave, $claves, true)) {
                    $en[] = $nombre;
                }
            }

            if (in_array($clave, $sin_efecto, true)) {
                $en[] = 'sin efecto';
            }

            $this->assertCount(1, $en, 'La columna «' . $clave . '» del motor tiene que estar en exactamente un conjunto de ImportacionPorMcpIaHelper (está en: ' . (count($en) ? implode(', ', $en) : 'ninguno') . ').');
        }
    }
}
