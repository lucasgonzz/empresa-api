<?php

namespace Tests\Unit\Contabilidad;

use App\Http\Controllers\Helpers\contabilidad\libros\VatBookTxtWriter;
use PHPUnit\Framework\TestCase;

/**
 * Contabilidad (b2), CA10 - piezas puras del escritor de TXT del Libro IVA Digital (sin base de datos): los
 * campos de ancho fijo del diseno de registro de ARCA. Los registros completos (266, 62, 325 y 84) se
 * verifican contra el endpoint en los tests de Feature 27 y 28.
 *
 * Contrato de la API que fijan estos tests (el plan solo nombra la clase):
 *  - `VatBookTxtWriter::amount($importe)` es estatico y devuelve el importe en pesos con 15 posiciones: 13
 *    enteros y 2 decimales sin separador, ceros a la izquierda y siempre en positivo.
 *  - `VatBookTxtWriter::text($texto, $largo)` devuelve un texto ASCII (la letra con tilde sale como la simple y la
 *    enie como n) de exactamente `$largo` caracteres: truncado o relleno con espacios a la derecha.
 *  - `VatBookTxtWriter::rates_count($cantidad)` devuelve la cantidad de alicuotas en un digito y lanza
 *    `\DomainException` con el mensaje "Más de 9 alícuotas" si es mayor que 9.
 *
 * IMPORTANTE (PHP 7.4): el codigo tiene que correr en PHP 7.4 (ver RESTRICCIONES.md de la mision).
 */
class VatBookTxtWriterTest extends TestCase
{
    /**
     * CA10: 1234,5 pesos son 123450 centavos en 15 posiciones.
     *
     * @group contabilidad
     * @test
     */
    public function test_importe_con_decimales_implicitos()
    {
        $this->assertSame('000000000123450', VatBookTxtWriter::amount(1234.5));
        $this->assertSame('000000000000000', VatBookTxtWriter::amount(0));
        $this->assertSame('000000001431000', VatBookTxtWriter::amount(14310));
        $this->assertSame('000000000001100', VatBookTxtWriter::amount(10.999), 'Redondea a centavos.');
        $this->assertSame('000000000121000', VatBookTxtWriter::amount(-1210), 'Siempre positivo: la nota de credito lo marca su tipo.');
        $this->assertSame(15, strlen(VatBookTxtWriter::amount(9999999999999.99)), 'El mayor importe entra en 15 posiciones.');
    }

    /**
     * CA10: "Lácteos Ñandú" sale sin tildes ni eñes y relleno a 30; un nombre de 40 caracteres se trunca a 30.
     *
     * @group contabilidad
     * @test
     */
    public function test_texto_ascii_relleno_y_truncado()
    {
        $this->assertSame('Lacteos Nandu'.str_repeat(' ', 17), VatBookTxtWriter::text('Lácteos Ñandú', 30));

        $largo = 'Distribuidora de Alimentos del Sur SRL';

        $this->assertSame(substr($largo, 0, 30), VatBookTxtWriter::text(str_pad($largo, 40, 'X'), 30), 'Un nombre de 40 se trunca a 30.');
        $this->assertSame(30, strlen(VatBookTxtWriter::text(str_pad($largo, 40, 'X'), 30)));

        $this->assertSame(str_repeat('n', 30), VatBookTxtWriter::text(str_repeat('ñ', 35), 30), 'La enie cuenta como un caracter, no como dos bytes.');
        $this->assertSame(str_repeat(' ', 5), VatBookTxtWriter::text(null, 5), 'Sin texto, todo espacios.');
        $this->assertSame('Heladeria Sur SRL'.str_repeat(' ', 13), VatBookTxtWriter::text('Heladeria Sur SRL', 30));
    }

    /**
     * CA10: la cantidad de alicuotas es un digito; con mas de 9 el comprobante no entra en el diseno.
     *
     * @group contabilidad
     * @test
     */
    public function test_cantidad_de_alicuotas_un_digito_y_maximo_nueve()
    {
        $this->assertSame('0', VatBookTxtWriter::rates_count(0));
        $this->assertSame('1', VatBookTxtWriter::rates_count(1));
        $this->assertSame('9', VatBookTxtWriter::rates_count(9));

        try {

            VatBookTxtWriter::rates_count(10);

        } catch (\DomainException $excepcion) {

            $this->assertSame('Más de 9 alícuotas', $excepcion->getMessage());

            return;
        }

        $this->fail('Con 10 alicuotas tiene que lanzar DomainException.');
    }
}
