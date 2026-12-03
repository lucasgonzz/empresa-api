<?php

namespace Tests\Unit\Remitos;

use App\Http\Controllers\Pdf\DeliveryNotePdf;
use PHPUnit\Framework\TestCase;

/**
 * Remitos y entregas (a3a) - columnas del PDF del remito, con y sin precio (CA6).
 *
 * Contrato que fija este test (el plan nombra el metodo en la seccion 2.4): `DeliveryNotePdf::columns($con_precios,
 * $tipo)` es publico y estatico y devuelve la lista de encabezados, en orden. Sin precios:
 * Cant., Artículo, Lote, Vence. Con precios (y tipo 'delivery'): los mismos mas Precio unit. y
 * Subtotal. Una muestra nunca lleva precios, aunque se pidan.
 *
 * IMPORTANTE (PHP 7.4): el codigo tiene que correr en PHP 7.4 (ver RESTRICCIONES.md de la mision).
 */
class DeliveryNotePdfColumnsTest extends TestCase
{
    /**
     * Sin precios: cuatro columnas.
     *
     * @test
     */
    public function test_columnas_sin_precios()
    {
        $this->assertSame(['Cant.', 'Artículo', 'Lote', 'Vence'], DeliveryNotePdf::columns(false, 'delivery'));
    }

    /**
     * Con precios: se suman Precio unit. y Subtotal.
     *
     * @test
     */
    public function test_columnas_con_precios()
    {
        $this->assertSame(
            ['Cant.', 'Artículo', 'Lote', 'Vence', 'Precio unit.', 'Subtotal'],
            DeliveryNotePdf::columns(true, 'delivery')
        );
    }

    /**
     * La muestra no tiene valor comercial: aunque se pidan precios, no los lleva.
     *
     * @test
     */
    public function test_la_muestra_nunca_lleva_precios()
    {
        $this->assertSame(['Cant.', 'Artículo', 'Lote', 'Vence'], DeliveryNotePdf::columns(true, 'sample'));
        $this->assertSame(['Cant.', 'Artículo', 'Lote', 'Vence'], DeliveryNotePdf::columns(false, 'sample'));
    }
}
