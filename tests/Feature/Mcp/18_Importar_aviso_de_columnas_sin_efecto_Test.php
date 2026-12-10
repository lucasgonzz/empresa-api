<?php

namespace Tests\Feature\Mcp;

use Tests\Feature\Mcp\Dobles\AyudasDeExcelPorMcp;

/**
 * Misión mcp-listas-excel, ronda 6 (revisión 5, R5C-1): una columna que el flag de «valores en blanco» no toca (iva, moneda, las
 * columnas sí/no…) toma su valor por defecto con celda vacía, con o sin la opción. El aviso no puede decir «no borra el dato»: dice que
 * la opción no cambia nada. Precio y margen (que sí conservan el dato) siguen con su aviso.
 *
 * @group mcp
 *
 * IMPORTANTE: sintaxis de PHP 7.4 estricto.
 */
class Importar_aviso_de_columnas_sin_efecto_Test extends McpTestCase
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
     * 🔴 Con `permitir_valores_en_blanco: ["iva", "precio"]` y celdas vacías: el aviso de `iva` dice que la opción no cambia nada y que la
     * celda vacía toma el valor por defecto (nunca «no borra el dato»); el de `precio` sigue diciendo que no borra el dato.
     *
     * @test
     */
    public function el_aviso_de_una_columna_sin_efecto_no_dice_que_conserva_el_dato()
    {
        $sesion = $this->inicializar($this->token_con_permiso);

        $resultado = $this->estructurado($this->llamar('importar_articulos_excel', [
            'archivo_base64'             => $this->xlsx_en_base64([
                ['Codigo de proveedor', 'Iva', 'Precio', 'Costo'],
                ['BUL-1', '', '', 101],
            ]),
            'proveedor'                  => 'Bulonera',
            'permitir_valores_en_blanco' => ['iva', 'precio'],
        ], $sesion, $this->token_con_permiso));

        $this->assertArrayHasKey('advertencias', $resultado, json_encode($resultado));

        $avisos = $resultado['advertencias'];

        $de = function ($clave) use ($avisos) {
            return implode(' ', array_filter($avisos, function ($aviso) use ($clave) {
                return strpos($aviso, '«' . $clave . '»') !== false;
            }));
        };

        $this->assertStringNotContainsString('no borra el dato', $de('iva'), 'Con iva vacío el importador usa el valor por defecto: no es "conservar".');
        $this->assertStringContainsString('la opción no cambia nada', $de('iva'));
        $this->assertStringContainsString('toma el valor por defecto', $de('iva'));
        $this->assertStringContainsString('En «precio» una celda vacía no borra el dato.', $de('precio'));
    }
}
