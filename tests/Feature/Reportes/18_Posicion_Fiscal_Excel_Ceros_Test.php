<?php

namespace Tests\Feature\Reportes;

use PhpOffice\PhpSpreadsheet\IOFactory;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Tests\EmpresaTestCase;

/**
 * Misión iva-posicion-fiscal-pv — corrección: los importes en cero del Excel de la posición fiscal
 * tienen que salir como el número 0 y no como celda vacía (maatwebsite/excel sin
 * `WithStrictNullComparison` trata 0 == null y no escribe la celda).
 *
 * Se exporta un período sin ninguna operación y se abre el .xlsx con PhpSpreadsheet: todos los
 * importes del Resumen valen 0 y las filas Total de las hojas de detalle vacías también.
 *
 * @group reportes
 * @group iva-posicion-fiscal-pv
 */
class Posicion_Fiscal_Excel_Ceros_Test extends EmpresaTestCase
{
    /**
     * El importe de "IVA débito" del Resumen es 0 numérico (no null) y la fila Total de las hojas de
     * detalle vacías lleva 0 en sus columnas de importe.
     *
     * @test
     */
    public function test_importes_en_cero_se_escriben_como_cero()
    {
        // Período sin operaciones: todos los importes son cero.
        $respuesta = $this->get('api/reportes/posicion-fiscal/exportar?'.http_build_query([
            'desde'  => '2032-01-01',
            'hasta'  => '2032-01-31',
            'moneda' => 'consolidado',
        ]));

        $this->assertSame(200, $respuesta->getStatusCode(), 'Cuerpo: '.substr((string) $respuesta->getContent(), 0, 300));
        $this->assertInstanceOf(BinaryFileResponse::class, $respuesta->baseResponse);

        $libro = IOFactory::load($respuesta->baseResponse->getFile()->getPathname());

        // --- Resumen: el importe de "IVA débito" es 0, no null ---
        $resumen = $libro->getSheetByName('Resumen')->toArray(null, true, false, false);
        $encontrado = false;

        foreach ($resumen as $fila) {
            if (isset($fila[0]) && trim((string) $fila[0]) === 'IVA débito') {
                $encontrado = true;
                $this->assertNotNull($fila[1], 'El IVA débito en cero tiene que ser 0, no una celda vacía.');
                $this->assertTrue(is_int($fila[1]) || is_float($fila[1]), 'Tiene que ser número. Vino: '.var_export($fila[1], true));
                $this->assertEqualsWithDelta(0, (float) $fila[1], 0.001);
            }
        }

        $this->assertTrue($encontrado, 'El Resumen no tiene el renglón "IVA débito".');

        // --- Hoja de detalle vacía: la fila Total tiene 0 en alguna columna de importe ---
        $debito = $libro->getSheetByName('IVA débito')->toArray(null, true, false, false);
        $fila_total = null;

        foreach ($debito as $fila) {
            if (isset($fila[0]) && trim((string) $fila[0]) === 'Total') {
                $fila_total = $fila;
            }
        }

        $this->assertNotNull($fila_total, 'La hoja IVA débito vacía tiene que tener su fila Total.');

        $ceros = 0;
        foreach ($fila_total as $indice => $valor) {
            if ($indice > 0 && $valor !== null) {
                $this->assertTrue(is_int($valor) || is_float($valor), 'Los importes del Total son números.');
                $this->assertEqualsWithDelta(0, (float) $valor, 0.001);
                $ceros++;
            }
        }

        $this->assertGreaterThan(0, $ceros, 'La fila Total tiene que llevar el 0 en sus columnas de importe, no celdas vacías.');
    }
}
