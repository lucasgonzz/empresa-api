<?php

namespace Tests\Unit\Pdf;

use App\Http\Controllers\Helpers\sale\SalePdfFileNameHelper;
use PHPUnit\Framework\TestCase;

/**
 * Misión soporte-t205-m70 (ticket #205, Doblep Herrajes) — CA5 y CA6 del PLAN, parte pura.
 *
 * Fija cómo `SalePdfFileNameHelper` arma el nombre sugerido del PDF de una venta a cuenta corriente
 * («Nombre del cliente - Venta 223.pdf») y la cabecera `Content-Disposition` con su respaldo ASCII
 * (`filename=`) y su versión UTF-8 percent-encodeada (`filename*=UTF-8''...`):
 *  - se quitan los caracteres inválidos para archivos (`/ | \ : * ? " < >`) y los de control/formato
 *    (incluidos CR, LF, TAB: nunca puede colarse un salto de línea en una cabecera);
 *  - se colapsan los espacios, se recortan espacios y puntos de los bordes y el cliente se acota a
 *    80 caracteres;
 *  - sin nombre de cliente utilizable el archivo es «Venta 223.pdf».
 *
 * Extiende `PHPUnit\Framework\TestCase` (no `Tests\TestCase`): son funciones puras, no necesitan la
 * aplicación ni la base de datos.
 *
 * Antes de implementar, estos tests tienen que fallar por la clase inexistente
 * (`Class "App\Http\Controllers\Helpers\sale\SalePdfFileNameHelper" not found`).
 *
 * IMPORTANTE: PHP 7.4 estricto (nada de sintaxis de PHP 8).
 *
 * @group pdf-nombre-cuenta-corriente
 */
class NombreDelPdfDeCuentaCorrienteTest extends TestCase
{
    /** Número de venta de todos los casos de la tabla del plan. */
    const NUM = 223;

    /**
     * Tabla de CA5: nombre del cliente, nombre UTF-8 esperado y respaldo ASCII (`filename=`).
     *
     * @return array
     */
    public function casos_de_normalizacion()
    {
        return [
            'tildes y eñe' => [
                'José Peña',
                'José Peña - Venta 223.pdf',
                'Jose Pena - Venta 223.pdf',
            ],
            'caracteres invalidos para archivos' => [
                'Ferre/Tería "El Ñandú": *SRL*?  <x>\\|',
                'Ferre Tería El Ñandú SRL x - Venta 223.pdf',
                'Ferre Teria El Nandu SRL x - Venta 223.pdf',
            ],
            'con CR LF TAB' => [
                "\"Ana\r\nGómez\t\"",
                'Ana Gómez - Venta 223.pdf',
                'Ana Gomez - Venta 223.pdf',
            ],
            'con emoji' => [
                'Pizzería 🍕 Luigi',
                'Pizzería 🍕 Luigi - Venta 223.pdf',
                'Pizzeria Luigi - Venta 223.pdf',
            ],
            'con porcentaje y ampersand' => [
                'Müller 100% & Hijos',
                'Müller 100% & Hijos - Venta 223.pdf',
                'Muller 100 & Hijos - Venta 223.pdf',
            ],
            'largo acotado a 80' => [
                str_repeat('A', 120),
                str_repeat('A', 80).' - Venta 223.pdf',
                str_repeat('A', 80).' - Venta 223.pdf',
            ],
        ];
    }

    /**
     * Pone `Content-Disposition: inline; filename="<ascii>"; filename*=UTF-8''<percent>` en la forma exacta.
     *
     * @param string $ascii    Respaldo ASCII esperado.
     * @param string $utf8     Nombre UTF-8 esperado (se percent-encodea con rawurlencode).
     * @return string
     */
    protected function disposicion_esperada($ascii, $utf8)
    {
        return 'inline; filename="'.$ascii.'"; filename*=UTF-8\'\''.rawurlencode($utf8);
    }

    /**
     * CA5 — el nombre UTF-8 y el respaldo ASCII de cada caso de la tabla.
     *
     * @test
     * @dataProvider casos_de_normalizacion
     *
     * @param string $cliente   Nombre crudo del cliente.
     * @param string $utf8      Nombre de archivo esperado.
     * @param string $ascii     Respaldo ASCII esperado.
     */
    public function test_normaliza($cliente, $utf8, $ascii)
    {
        $nombre = SalePdfFileNameHelper::build_file_name($cliente, self::NUM);

        $this->assertSame($utf8, $nombre, 'El nombre UTF-8 del archivo.');
        $this->assertSame(
            $this->disposicion_esperada($ascii, $utf8),
            SalePdfFileNameHelper::content_disposition($nombre),
            'La cabecera lleva el respaldo ASCII y el nombre UTF-8 percent-encodeado.'
        );
    }

    /**
     * CA5 — el ejemplo literal del plan para `content_disposition`.
     *
     * @test
     */
    public function test_content_disposition_jose_pena()
    {
        $this->assertSame(
            'inline; filename="Jose Pena - Venta 223.pdf"; filename*=UTF-8\'\'Jos%C3%A9%20Pe%C3%B1a%20-%20Venta%20223.pdf',
            SalePdfFileNameHelper::content_disposition('José Peña - Venta 223.pdf')
        );
    }

    /**
     * CA5 — ninguna cabecera de `inline_headers()` contiene CR ni LF, para ningún caso (ni sin nombre).
     * Además, las cuatro cabeceras salen en el orden y con el texto de las que manda FPDF hoy, salvo la
     * disposición.
     *
     * @test
     */
    public function test_sin_cr_ni_lf()
    {
        $clientes = [];
        foreach ($this->casos_de_normalizacion() as $caso) {
            $clientes[] = $caso[0];
        }
        // Un nombre armado para colar una segunda cabecera.
        $clientes[] = "Evil\r\nSet-Cookie: x=1";
        $clientes[] = "\r\n";

        foreach ($clientes as $cliente) {
            $nombre = SalePdfFileNameHelper::build_file_name($cliente, self::NUM);
            $cabeceras = SalePdfFileNameHelper::inline_headers($nombre);

            $this->assertCount(4, $cabeceras, 'Son exactamente cuatro cabeceras.');

            foreach ($cabeceras as $cabecera) {
                $this->assertSame(0, preg_match('/[\r\n]/', $cabecera), 'Hay un salto de línea en la cabecera: '.json_encode($cabecera));
            }

            $this->assertSame('Content-Type: application/pdf', $cabeceras[0]);
            $this->assertSame('Content-Disposition: '.SalePdfFileNameHelper::content_disposition($nombre), $cabeceras[1]);
            $this->assertSame('Cache-Control: private, max-age=0, must-revalidate', $cabeceras[2]);
            $this->assertSame('Pragma: public', $cabeceras[3]);
        }
    }

    /**
     * CA6 — nombres sin nada utilizable.
     *
     * @return array
     */
    public function casos_sin_nombre_utilizable()
    {
        return [
            'vacio'           => [''],
            'null'            => [null],
            'solo espacios'   => ['   '],
            'solo barras'     => ['///'],
            'solo puntos'     => ['...'],
            'solo TAB y LF'   => ["\t\n"],
        ];
    }

    /**
     * CA6 — sin nombre de cliente utilizable el archivo es «Venta 223.pdf» y la disposición es la simple.
     *
     * @test
     * @dataProvider casos_sin_nombre_utilizable
     *
     * @param mixed $cliente  Nombre crudo del cliente (sin nada utilizable).
     */
    public function test_sin_nombre_utilizable($cliente)
    {
        $nombre = SalePdfFileNameHelper::build_file_name($cliente, self::NUM);

        $this->assertSame('Venta 223.pdf', $nombre);
        $this->assertSame(
            'inline; filename="Venta 223.pdf"; filename*=UTF-8\'\'Venta%20223.pdf',
            SalePdfFileNameHelper::content_disposition($nombre)
        );
    }
}
