<?php

namespace Tests\Unit\Pdf;

use App\Http\Controllers\Pdf\ArticleOfferSheetPdf;
use PHPUnit\Framework\TestCase;

/**
 * Misión unidades-medida-familias (CA11): el "precio por kilo / litro" del cartel de oferta.
 *
 * Antes se decidía por el NOMBRE de la unidad: "Kilometro" contiene "kilo" (imprimía "$X el kilo") y
 * "Miligramo" contiene "gramo" (mil veces mal). Ahora decide por magnitud y factor; el nombre queda
 * sólo para las unidades sin magnitud. No usa base ni el constructor del PDF.
 */
class PrecioPorUnidadDeReferenciaTest extends TestCase
{
    /**
     * Ejecuta el método protegido del PDF sobre un artículo de mentira.
     *
     * @param string      $nombre    Nombre de la unidad.
     * @param string|null $magnitud  magnitude de la unidad.
     * @param float|null  $factor    base_factor de la unidad.
     * @param float       $medida    Medida del artículo.
     * @param float       $precio    Precio final.
     * @return string|null
     */
    private function precio_de_referencia($nombre, $magnitud, $factor, $medida, $precio)
    {
        $pdf = (new \ReflectionClass(ArticleOfferSheetPdf::class))->newInstanceWithoutConstructor();

        $metodo = new \ReflectionMethod(ArticleOfferSheetPdf::class, 'precio_por_unidad_referencia');
        $metodo->setAccessible(true);

        $articulo = (object) [
            'medida'           => $medida,
            'unidad_medida_id' => 1,
            'unidad_medida'    => (object) ['name' => $nombre, 'magnitude' => $magnitud, 'base_factor' => $factor],
        ];

        return $metodo->invoke($pdf, $articulo, $precio);
    }

    /** @dataProvider casos */
    public function test_el_precio_de_referencia_sale_de_la_magnitud($nombre, $magnitud, $factor, $medida, $precio, $esperado): void
    {
        $this->assertSame($esperado, $this->precio_de_referencia($nombre, $magnitud, $factor, $medida, $precio));
    }

    public function casos(): array
    {
        return [
            'kilometro no es kilo'        => ['Kilometro', 'length', '100000.000000', 2, 1000, null],
            'miligramo no tiene'          => ['Miligramo', 'mass', '0.001000', 500, 1000, null],
            'tonelada'                    => ['Tonelada', 'mass', '1000000.000000', 1, 100000, '$100 el kilo'],
            'gramo'                       => ['Gramo', 'mass', '1.000000', 500, 2000, '$4.000 el kilo'],
            'kilo'                        => ['Kilo', 'mass', '1000.000000', 2, 1000, '$500 el kilo'],
            'propia de peso'              => ['Bolsa', 'mass', '25000.000000', 1, 2500, '$100 el kilo'],
            'litro'                       => ['Litro', 'volume', '1000.000000', 2, 1000, '$500 el litro'],
            'mililitro'                   => ['Mililitro', 'volume', '1.000000', 500, 1000, '$2.000 el litro'],
            'metro'                       => ['Metro', 'length', '100.000000', 2, 1000, null],
            'sin magnitud, kilo'          => ['Kilo', null, null, 2, 1000, '$500 el kilo'],
            'sin magnitud, gramos'        => ['Gramos', null, null, 500, 2000, '$4.000 el kilo'],
            'sin magnitud, litro'         => ['Litro', null, null, 2, 1000, '$500 el litro'],
            'sin magnitud, kilometro'     => ['Kilometro', null, null, 2, 1000, null],
            'sin magnitud, miligramo'     => ['Miligramo', null, null, 500, 1000, null],
        ];
    }
}
