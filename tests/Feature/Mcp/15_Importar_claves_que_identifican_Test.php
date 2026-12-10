<?php

namespace Tests\Feature\Mcp;

use App\Models\Article;
use Tests\Feature\Mcp\Dobles\AyudasDeExcelPorMcp;

/**
 * Misión mcp-listas-excel, ronda 4 (revisión 3, R3-1): las claves que IDENTIFICAN al artículo (numero, codigo_de_barras, sku,
 * codigo_de_proveedor) nunca van a `blank_flags` por MCP: con el flag, ProcessRow deja en 0 un código numérico (get_modified_fields:
 * is_numeric(old) ? 0 : null) y un código en 0 repetido rompe la identificación de las próximas importaciones. El resto de las
 * claves mapeadas que el motor no vacía avisan la verdad: un texto se conserva y un número queda en 0.
 *
 * @group mcp
 *
 * IMPORTANTE: sintaxis de PHP 7.4 estricto.
 */
class Importar_claves_que_identifican_Test extends McpTestCase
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
     * 🔴 Un artículo con código de proveedor numérico «1020» y contenido «500»: con la opción para `codigo_de_proveedor` y `contenido`
     * y las celdas vacías, el código SIGUE en «1020» (nunca en 0) y la respuesta avisa que identifica al artículo; el contenido queda
     * en 0 (el motor pone 0 a un número) y el aviso lo dice.
     *
     * @test
     */
    public function el_codigo_numerico_no_se_pisa_y_el_aviso_dice_la_verdad()
    {
        $articulo_id = $this->articulos_bulonera[0]->id;

        Article::where('id', $articulo_id)->update(['provider_code' => '1020', 'contenido' => '500']);

        $sesion = $this->inicializar($this->token_con_permiso);

        $respuesta = $this->llamar('importar_articulos_excel', [
            'archivo_base64'             => $this->xlsx_en_base64([
                ['Nombre', 'Codigo de proveedor', 'Contenido', 'Costo'],
                ['Tornillo 1', '', '', 101],
            ]),
            'proveedor'                  => 'Bulonera',
            'permitir_valores_en_blanco' => ['codigo_de_proveedor', 'contenido'],
        ], $sesion, $this->token_con_permiso);

        $resultado = $this->estructurado($respuesta);

        $this->assertArrayHasKey('import_id', $resultado, json_encode($resultado));

        $articulo = Article::find($articulo_id);

        $this->assertEquals(101, (float) $articulo->cost, 'La fila se importó (identificada por el nombre).');
        $this->assertSame('1020', (string) $articulo->provider_code, 'El código que identifica al artículo no se pisa con 0.');
        $this->assertSame('0', (string) $articulo->contenido, 'El contenido numérico queda en 0, como en la pantalla.');

        $avisos = implode(' | ', $resultado['advertencias']);

        $this->assertStringContainsString('La columna «codigo_de_proveedor» identifica al artículo: por MCP una celda vacía no la borra.', $avisos);
        $this->assertStringContainsString('En «contenido» una celda vacía no borra un texto; si el dato actual es un número, queda en 0 (igual que en la pantalla).', $avisos);
    }
}
