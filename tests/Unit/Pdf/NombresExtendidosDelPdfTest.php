<?php

namespace Tests\Unit\Pdf;

use App\Http\Controllers\Helpers\sale\SalePdfFileNameHelper;
use App\Models\AfipTicket;
use Tests\TestCase;

/**
 * Misión soporte-t205-m76 (ticket #205, Doblep Herrajes) — CA16 del PLAN, parte pura.
 *
 * Fija cómo `SalePdfFileNameHelper` arma los nombres sugeridos NUEVOS del PDF:
 *  - `build_document_file_name($persona, $etiqueta)`: «Persona - Etiqueta.pdf» o «Etiqueta.pdf»; normaliza a la
 *    persona igual que la misión 70 (caracteres inválidos, control, espacios, 80 caracteres);
 *  - `fiscal_type_label($cbte_tipo)`: la tabla de tipos de ARCA del plan §2.3 (los 20 códigos y «Comprobante»);
 *  - `fiscal_file_name($afip_ticket, $sale)`: tipo + letra + punto de venta a 5 dígitos + número a 8 dígitos, con el
 *    receptor del comprobante; sin número armable devuelve null (= nombre de siempre);
 *  - `default_headers()` y `send_pdf()`: las cuatro cabeceras de `doc.pdf` y la emisión por el seam;
 *  - `build_file_name('X', 5)` no cambia («X - Venta 5.pdf»).
 *
 * Extiende `Tests\TestCase` (arranca la aplicación pero no toca la base: los tickets son modelos en memoria).
 *
 * Antes de implementar, estos tests tienen que fallar por el método inexistente
 * (`Call to undefined method ...SalePdfFileNameHelper::build_document_file_name()` y compañía).
 *
 * IMPORTANTE: PHP 7.4 estricto (nada de sintaxis de PHP 8).
 *
 * @group pdf-nombres-extendidos
 */
class NombresExtendidosDelPdfTest extends TestCase
{
    /**
     * Suelta el seam de emisión (es estático: no puede quedar enganchado a otro test).
     *
     * @return void
     */
    protected function tearDown(): void
    {
        SalePdfFileNameHelper::$emission_capture = null;

        parent::tearDown();
    }

    /**
     * Un ticket de ARCA en memoria (nunca se guarda).
     *
     * @param  array  $atributos
     * @return \App\Models\AfipTicket
     */
    protected function ticket(array $atributos = [])
    {
        return (new AfipTicket())->forceFill(array_merge([
            'punto_venta' => 2,
            'cbte_numero' => 105,
            'cbte_letra'  => 'B',
            'cbte_tipo'   => 6,
        ], $atributos));
    }

    /**
     * Tabla de CA16: persona cruda, etiqueta, nombre UTF-8 esperado y respaldo ASCII (`filename=`).
     *
     * @return array
     */
    public function casos_de_normalizacion()
    {
        return [
            'el ejemplo del plan' => [
                "José / Peña: \"SRL\"\t<x>",
                'Factura B 00002-00000105',
                'José Peña SRL x - Factura B 00002-00000105.pdf',
                'Jose Pena SRL x - Factura B 00002-00000105.pdf',
            ],
            'presupuesto' => [
                'Ferre/Tería "El Ñandú"',
                'Presupuesto 45',
                'Ferre Tería El Ñandú - Presupuesto 45.pdf',
                'Ferre Teria El Nandu - Presupuesto 45.pdf',
            ],
            'ampersand y puntos' => [
                'Peña & Hijos S.R.L.',
                'Factura A 00001-00000027',
                'Peña & Hijos S.R.L. - Factura A 00001-00000027.pdf',
                'Pena & Hijos S.R.L. - Factura A 00001-00000027.pdf',
            ],
            'sin persona' => [
                null,
                'Presupuesto 45',
                'Presupuesto 45.pdf',
                'Presupuesto 45.pdf',
            ],
            'persona sin nada utilizable' => [
                "  ///  \t",
                'Factura A 00001-00000027',
                'Factura A 00001-00000027.pdf',
                'Factura A 00001-00000027.pdf',
            ],
            'largo acotado a 80' => [
                str_repeat('A', 120),
                'Presupuesto 45',
                str_repeat('A', 80).' - Presupuesto 45.pdf',
                str_repeat('A', 80).' - Presupuesto 45.pdf',
            ],
        ];
    }

    /**
     * CA16 — el nombre UTF-8 y el respaldo ASCII de cada caso de la tabla.
     *
     * @test
     * @dataProvider casos_de_normalizacion
     *
     * @param mixed  $persona   Nombre crudo de la persona.
     * @param string $etiqueta  Etiqueta del documento.
     * @param string $utf8      Nombre de archivo esperado.
     * @param string $ascii     Respaldo ASCII esperado.
     */
    public function test_normaliza($persona, $etiqueta, $utf8, $ascii)
    {
        $nombre = SalePdfFileNameHelper::build_document_file_name($persona, $etiqueta);

        $this->assertSame($utf8, $nombre, 'El nombre UTF-8 del archivo.');
        $this->assertSame(
            'inline; filename="'.$ascii.'"; filename*=UTF-8\'\''.rawurlencode($utf8),
            SalePdfFileNameHelper::content_disposition($nombre),
            'La cabecera lleva el respaldo ASCII y el nombre UTF-8 percent-encodeado.'
        );
    }

    /**
     * CA16 — ninguna cabecera de los nombres nuevos contiene CR ni LF (ni siquiera con una persona armada para
     * colar una segunda cabecera).
     *
     * @test
     */
    public function test_sin_cr_ni_lf()
    {
        foreach ([null, "Evil\r\nSet-Cookie: x=1", "\r\n", "Ana\tGómez"] as $persona) {
            $cabeceras = SalePdfFileNameHelper::inline_headers(SalePdfFileNameHelper::build_document_file_name($persona, 'Factura A 00001-00000027'));

            $this->assertCount(4, $cabeceras, 'Son exactamente cuatro cabeceras.');

            foreach ($cabeceras as $cabecera) {
                $this->assertSame(0, preg_match('/[\r\n]/', $cabecera), 'Hay un salto de línea en la cabecera: '.json_encode($cabecera));
            }
        }
    }

    /**
     * CA16 — `build_file_name` (misión 70) sigue dando la misma salida después de delegar en el armador nuevo.
     *
     * @test
     */
    public function test_build_file_name_sin_cambio()
    {
        $this->assertSame('X - Venta 5.pdf', SalePdfFileNameHelper::build_file_name('X', 5));
        $this->assertSame('Venta 5.pdf', SalePdfFileNameHelper::build_file_name('', 5));
        $this->assertSame('Venta 5.pdf', SalePdfFileNameHelper::build_file_name(null, 5));
        $this->assertSame('José Peña - Venta 223.pdf', SalePdfFileNameHelper::build_file_name('José Peña', 223));
    }

    /**
     * Tabla del plan §2.3: código de ARCA -> etiqueta.
     *
     * @return array
     */
    public function tabla_de_tipos()
    {
        $filas = [];

        $tabla = [
            'Factura'                                => [1, 6, 11, 51, 19],
            'Nota de Débito'                         => [2, 7, 12, 52],
            'Nota de Crédito'                        => [3, 8, 13, 53],
            'Factura de Crédito Electrónica'         => [201, 206, 211],
            'Nota de Débito de Crédito Electrónica'  => [202, 207, 212],
            'Nota de Crédito de Crédito Electrónica' => [203, 208, 213],
        ];

        foreach ($tabla as $etiqueta => $codigos) {
            foreach ($codigos as $codigo) {
                $filas['cbte_tipo '.$codigo] = [$codigo, $etiqueta];
            }
        }

        return $filas;
    }

    /**
     * CA16 — cada uno de los 20 códigos de la tabla da su etiqueta (como número y como texto, que es como lo
     * guarda la columna).
     *
     * @test
     * @dataProvider tabla_de_tipos
     *
     * @param int    $codigo
     * @param string $etiqueta
     */
    public function test_tipo_fiscal_segun_la_tabla($codigo, $etiqueta)
    {
        $this->assertSame($etiqueta, SalePdfFileNameHelper::fiscal_type_label($codigo));
        $this->assertSame($etiqueta, SalePdfFileNameHelper::fiscal_type_label((string) $codigo));
    }

    /**
     * CA16 — un código fuera de la tabla, vacío o nulo da «Comprobante».
     *
     * @test
     */
    public function test_tipo_desconocido_es_comprobante()
    {
        foreach ([999, '999', 0, '', null, 'abc'] as $codigo) {
            $this->assertSame('Comprobante', SalePdfFileNameHelper::fiscal_type_label($codigo), 'cbte_tipo '.json_encode($codigo));
        }
    }

    /**
     * CA16 — letra: «b» se pasa a mayúscula; «AB», vacía, un número o un símbolo se omiten. El punto de venta va a
     * 5 dígitos y el número a 8, y sin receptor el nombre arranca en el tipo.
     *
     * @test
     */
    public function test_letra_y_relleno_del_numero()
    {
        $this->assertSame('Factura B 00002-00000105.pdf', SalePdfFileNameHelper::fiscal_file_name($this->ticket(['cbte_letra' => 'b']), null));
        $this->assertSame('Factura A 00002-00000105.pdf', SalePdfFileNameHelper::fiscal_file_name($this->ticket(['cbte_letra' => ' a ', 'cbte_tipo' => 1]), null));
        $this->assertSame('Factura 00002-00000105.pdf', SalePdfFileNameHelper::fiscal_file_name($this->ticket(['cbte_letra' => 'AB']), null));
        $this->assertSame('Factura 00002-00000105.pdf', SalePdfFileNameHelper::fiscal_file_name($this->ticket(['cbte_letra' => '']), null));
        $this->assertSame('Factura 00002-00000105.pdf', SalePdfFileNameHelper::fiscal_file_name($this->ticket(['cbte_letra' => null]), null));
        $this->assertSame('Factura 00002-00000105.pdf', SalePdfFileNameHelper::fiscal_file_name($this->ticket(['cbte_letra' => '7']), null));

        // Strings con ceros a la izquierda, como los guarda la columna.
        $this->assertSame('Factura B 00001-00000027.pdf', SalePdfFileNameHelper::fiscal_file_name($this->ticket(['punto_venta' => '0001', 'cbte_numero' => '00000027']), null));

        // Tipos de la tabla en el nombre.
        $this->assertSame('Nota de Crédito B 00002-00000105.pdf', SalePdfFileNameHelper::fiscal_file_name($this->ticket(['cbte_tipo' => 8]), null));
        $this->assertSame('Factura de Crédito Electrónica A 00002-00000105.pdf', SalePdfFileNameHelper::fiscal_file_name($this->ticket(['cbte_tipo' => 201, 'cbte_letra' => 'A']), null));
        $this->assertSame('Comprobante B 00002-00000105.pdf', SalePdfFileNameHelper::fiscal_file_name($this->ticket(['cbte_tipo' => 999]), null));
    }

    /**
     * CA16 — con un tercero como receptor (foto en el ticket) el nombre lleva al receptor, normalizado.
     *
     * @test
     */
    public function test_receptor_tercero_normalizado()
    {
        $ticket = $this->ticket(['receptor_doc_type' => '80', 'receptor_name' => "José / Peña: \"SRL\"\t<x>"]);

        $this->assertSame('José Peña SRL x - Factura B 00002-00000105.pdf', SalePdfFileNameHelper::fiscal_file_name($ticket, null));
    }

    /**
     * CA13/CA16 — sin punto de venta o número numérico y mayor a cero no hay nombre fiscal: null (= de siempre).
     *
     * @test
     */
    public function test_sin_numero_fiscal_armable_es_null()
    {
        foreach ([
            ['cbte_numero' => 0],
            ['cbte_numero' => '0'],
            ['cbte_numero' => null],
            ['cbte_numero' => ''],
            ['cbte_numero' => 'abc'],
            ['cbte_numero' => -4],
            ['punto_venta' => 0],
            ['punto_venta' => null],
            ['punto_venta' => 'x1'],
        ] as $atributos) {
            $this->assertNull(SalePdfFileNameHelper::fiscal_file_name($this->ticket($atributos), null), json_encode($atributos));
        }
    }

    /**
     * CA19 — `default_headers()` son exactamente las cuatro que manda FPDF hoy con el nombre de siempre.
     *
     * @test
     */
    public function test_default_headers()
    {
        $this->assertSame([
            'Content-Type: application/pdf',
            'Content-Disposition: inline; filename="doc.pdf"',
            'Cache-Control: private, max-age=0, must-revalidate',
            'Pragma: public',
        ], SalePdfFileNameHelper::default_headers());
    }

    /**
     * CA19 — `send_pdf` por el seam: con `null` emite las cabeceras de siempre; con un nombre, las del nombre. Y
     * `send_inline_pdf` (misión 70) sigue emitiendo lo mismo.
     *
     * @test
     */
    public function test_send_pdf_por_el_seam()
    {
        $emitido = null;

        SalePdfFileNameHelper::$emission_capture = function ($headers, $body) use (&$emitido) {
            $emitido = ['headers' => $headers, 'body' => $body];
        };

        SalePdfFileNameHelper::send_pdf('%PDF-uno', null);

        $this->assertSame(SalePdfFileNameHelper::default_headers(), $emitido['headers']);
        $this->assertSame('%PDF-uno', $emitido['body']);

        SalePdfFileNameHelper::send_pdf('%PDF-dos', 'Cliente - Presupuesto 45.pdf');

        $this->assertSame(SalePdfFileNameHelper::inline_headers('Cliente - Presupuesto 45.pdf'), $emitido['headers']);
        $this->assertSame('%PDF-dos', $emitido['body']);

        SalePdfFileNameHelper::send_inline_pdf('%PDF-tres', 'Cliente - Venta 223.pdf');

        $this->assertSame(SalePdfFileNameHelper::inline_headers('Cliente - Venta 223.pdf'), $emitido['headers']);
        $this->assertSame('%PDF-tres', $emitido['body']);
    }
}
