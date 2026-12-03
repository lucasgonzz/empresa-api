<?php

namespace Tests\Unit\Contabilidad;

use App\Http\Controllers\Helpers\contabilidad\libros\PurchaseDocumentParser;
use PHPUnit\Framework\TestCase;

/**
 * Contabilidad (b2), CA10 - lector del numero de comprobante de una compra (texto libre que escribe el
 * usuario) para proponer la letra, el punto de venta y el numero del Libro IVA Compras.
 *
 * Contrato de la API que fijan estos tests (el plan solo nombra la clase y el metodo `parse`):
 *  - `PurchaseDocumentParser::parse($code)` es estatico y devuelve un arreglo con `letter` (A, B, C, M o null
 *    si el texto no trae letra), `point_of_sale` (entero) y `number` (entero); null si no hay un par
 *    punto de venta y numero separados por guion.
 *  - La letra puede venir sola ("A") o con el prefijo "F" de factura ("FA"), antes o despues de un guion.
 *
 * IMPORTANTE (PHP 7.4): el codigo tiene que correr en PHP 7.4 (ver RESTRICCIONES.md de la mision).
 */
class PurchaseDocumentParserTest extends TestCase
{
    /**
     * CA10: "FA-A 00003-00001234" es factura A, punto de venta 3, numero 1234.
     *
     * @group contabilidad
     * @test
     */
    public function test_factura_con_prefijo_y_letra()
    {
        $this->assertSame(
            ['letter' => 'A', 'point_of_sale' => 3, 'number' => 1234],
            PurchaseDocumentParser::parse('FA-A 00003-00001234')
        );
    }

    /**
     * CA10: sin letra el parser igual lee el punto de venta y el numero (la letra la propone el sistema segun
     * el proveedor).
     *
     * @group contabilidad
     * @test
     */
    public function test_sin_letra_lee_punto_de_venta_y_numero()
    {
        $this->assertSame(
            ['letter' => null, 'point_of_sale' => 2, 'number' => 77],
            PurchaseDocumentParser::parse('0002-00000077')
        );
    }

    /**
     * CA10: un texto sin numero de comprobante no es un comprobante: null.
     *
     * @group contabilidad
     * @test
     */
    public function test_sin_numero_da_null()
    {
        $this->assertNull(PurchaseDocumentParser::parse('sin numero'));
        $this->assertNull(PurchaseDocumentParser::parse(''));
        $this->assertNull(PurchaseDocumentParser::parse(null));
    }

    /**
     * Las cuatro letras de ARCA y las formas habituales de escribirlas.
     *
     * @group contabilidad
     * @test
     */
    public function test_letras_y_formas_de_escribirlas()
    {
        $casos = [
            'C 0001-00000010'     => ['C', 1, 10],
            'FB 0001-5'           => ['B', 1, 5],
            'M 0002-00000009'     => ['M', 2, 9],
            'FM 0002-00000009'    => ['M', 2, 9],
            'A 0003 - 00001234'   => ['A', 3, 1234],
            'Factura A 0004-0009' => ['A', 4, 9],
        ];

        foreach ($casos as $texto => $esperado) {

            $this->assertSame(
                ['letter' => $esperado[0], 'point_of_sale' => $esperado[1], 'number' => $esperado[2]],
                PurchaseDocumentParser::parse($texto),
                'Texto: '.$texto
            );
        }
    }
}
