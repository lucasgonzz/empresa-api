<?php

namespace Tests\Unit\Contabilidad;

use App\Http\Controllers\Helpers\contabilidad\libros\VatBookTxtWriter;
use PHPUnit\Framework\TestCase;

/**
 * Contabilidad (b2), ronda 2 - codigo de operacion del Libro IVA Digital: '0' solo con alicuotas mayores a cero;
 * 'X' exportacion; 'E' exento (o solo alicuota 0%); 'N' no gravado. Queda para validar en Portal IVA.
 */
class VatBookOperationCodeTest extends TestCase
{
    /**
     * Renglon minimo de un libro.
     *
     * @param array $codigos  Codigos de alicuota ('0005', '0003'...).
     * @param float $exento
     * @param float $no_gravado
     * @param bool $export
     * @return array
     */
    protected function renglon($codigos, $exento, $no_gravado, $export = false)
    {
        $alicuotas = [];

        foreach ($codigos as $codigo) {
            $alicuotas[] = ['codigo' => $codigo, 'neto' => $codigo === '0003' ? 0 : 100, 'iva' => $codigo === '0003' ? 0 : 21];
        }

        return ['alicuotas' => $alicuotas, 'exento' => $exento, 'no_gravado' => $no_gravado, 'export' => $export];
    }

    public function test_codigos_de_operacion()
    {
        $casos = [
            'con alicuota gravada'             => [$this->renglon(['0005'], 0, 0), '0'],
            'gravada y exento'                 => [$this->renglon(['0005'], 300, 0), '0'],
            'gravada y alicuota 0%'            => [$this->renglon(['0005', '0003'], 0, 0), '0'],
            'exportacion'                      => [$this->renglon(['0003'], 100, 0, true), 'X'],
            'solo alicuota 0% con exento'      => [$this->renglon(['0003'], 100, 0), 'E'],
            'solo alicuota 0% sin nada mas'    => [$this->renglon(['0003'], 0, 0), 'E'],
            'solo alicuota 0% y no gravado'    => [$this->renglon(['0003'], 0, 50), 'N'],
            'sin alicuotas y exento'           => [$this->renglon([], 100, 0), 'E'],
            'sin alicuotas y no gravado'       => [$this->renglon([], 0, 100), 'N'],
            'nota de credito (importes negativos)' => [$this->renglon([], -100, 0), 'E'],
        ];

        foreach ($casos as $nombre => $caso) {
            $this->assertSame($caso[1], VatBookTxtWriter::operation_code($caso[0]), $nombre);
        }
    }

    public function test_el_codigo_sale_en_las_posiciones_de_ventas_y_compras()
    {
        $venta = [
            'fecha' => '2030-06-10', 'cbte_tipo' => 19, 'punto_venta' => 1, 'cbte_numero' => 7, 'doc_tipo' => 80, 'doc_numero' => '30712345671',
            'denominacion' => 'Cliente', 'alicuotas' => [['codigo' => '0003', 'neto' => 0, 'iva' => 0]], 'exento' => 1000, 'no_gravado' => 0,
            'total' => 1000, 'export' => true,
        ];

        $this->assertSame('X', substr(VatBookTxtWriter::sales_voucher($venta), 242, 1), 'Ventas: codigo en la posicion 243.');

        $compra = [
            'fecha' => '2030-06-10', 'cbte_tipo' => 1, 'punto_venta' => 1, 'cbte_numero' => 7, 'doc_tipo' => 80, 'doc_numero' => '30712345671',
            'denominacion' => 'Proveedor', 'alicuotas' => [['codigo' => '0003', 'neto' => 100, 'iva' => 0]], 'exento' => 0, 'no_gravado' => 0,
            'percepcion_iva' => 0, 'percepcion_iibb' => 0, 'credito_fiscal' => 0, 'otros_tributos' => 0, 'total' => 100, 'export' => false,
        ];

        $this->assertSame('E', substr(VatBookTxtWriter::purchases_voucher($compra), 238, 1), 'Compras: codigo en la posicion 239.');
    }
}
