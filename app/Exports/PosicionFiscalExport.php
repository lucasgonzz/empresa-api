<?php

namespace App\Exports;

use Maatwebsite\Excel\Concerns\FromArray;
use Maatwebsite\Excel\Concerns\ShouldAutoSize;
use Maatwebsite\Excel\Concerns\WithMultipleSheets;
use Maatwebsite\Excel\Concerns\WithStyles;
use Maatwebsite\Excel\Concerns\WithTitle;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

/**
 * Libro de Excel de la Posición Fiscal (misión iva-posicion-fiscal-pv): una hoja de resumen y una
 * hoja de detalle por renglón de IVA (débito, notas de crédito, crédito, percepciones y retenciones).
 *
 * No consulta nada: recibe las hojas ya armadas por `PosicionFiscalExcelHelper::armar()` y solo las
 * dibuja. Mismo patrón que `SimulacionCosteoExport`: una clase orquestadora con `WithMultipleSheets`
 * y una clase de hoja en el mismo archivo (acá una sola, genérica: todas las hojas son una grilla
 * de filas con negritas, importes y fusiones).
 *
 * Forma de cada hoja (la arma el helper):
 *  - `titulo`    string   Nombre de la pestaña (máximo 31 caracteres).
 *  - `filas`     array    Filas de valores; un valor es string, int, float o null (celda vacía).
 *  - `negrita`   int[]    Números de fila (desde 1) que van en negrita.
 *  - `importes`  string[] Coordenadas (`B9`) que llevan formato de importe `#,##0.00`.
 *  - `fusionar`  int[]    Números de fila cuyo texto se fusiona a lo ancho (títulos y avisos).
 *  - `identificadores` int[] Columnas (desde 0) con números largos que son identificadores (CAE, CUIT):
 *                 PhpSpreadsheet los guarda como número y Excel los mostraría como `7,12790E+13`; se
 *                 les da formato entero `0` para que se vean completos.
 */
class PosicionFiscalExport implements WithMultipleSheets
{
    /**
     * Hojas ya armadas, en el orden en que se muestran.
     *
     * @var array<int, array>
     */
    protected $hojas;

    /**
     * @param array<int, array> $hojas Hojas armadas por `PosicionFiscalExcelHelper::armar()`.
     */
    public function __construct($hojas)
    {
        $this->hojas = $hojas;
    }

    /**
     * Una hoja del libro por cada hoja armada, en el mismo orden.
     *
     * @return array
     */
    public function sheets(): array
    {
        $sheets = [];

        foreach ($this->hojas as $hoja) {
            $sheets[] = new PosicionFiscalHojaSheet($hoja);
        }

        return $sheets;
    }
}

/**
 * Hoja genérica de la Posición Fiscal: dibuja las filas tal como vienen.
 *
 * 🔴 Los textos de PHP quedan como texto en la celda y solo los `int`/`float` como número: el binder
 * por defecto de PhpSpreadsheet ya lo hace así (CAE de 14 dígitos, CUIT y "0007" no pierden dígitos ni
 * ceros). Por eso la hoja NO declara un `WithCustomValueBinder`: Maatwebsite deja ese binder global
 * puesto después de exportar y contaminaría cualquier lectura posterior de un .xlsx en el mismo
 * proceso. Los importes tienen que llegar como número (`float`), nunca como texto, para que el
 * contador los pueda sumar.
 */
class PosicionFiscalHojaSheet implements FromArray, WithTitle, WithStyles, ShouldAutoSize
{
    /**
     * Hoja armada por el helper (ver PHPDoc de `PosicionFiscalExport`).
     *
     * @var array
     */
    protected $hoja;

    /**
     * @param array $hoja
     */
    public function __construct($hoja)
    {
        $this->hoja = $hoja;
    }

    /**
     * Filas de la hoja.
     *
     * @return array
     */
    public function array(): array
    {
        return $this->hoja['filas'];
    }

    /**
     * Nombre de la pestaña.
     *
     * @return string
     */
    public function title(): string
    {
        return $this->hoja['titulo'];
    }

    /**
     * Negritas, formato de importe y filas fusionadas.
     *
     * @param  \PhpOffice\PhpSpreadsheet\Worksheet\Worksheet $sheet
     * @return array
     */
    public function styles(Worksheet $sheet)
    {
        // Última columna con datos de la hoja (las filas pueden tener distinta cantidad de celdas).
        $columnas = 1;

        foreach ($this->hoja['filas'] as $fila) {
            $columnas = max($columnas, count($fila));
        }

        $ultima_columna = Coordinate::stringFromColumnIndex($columnas);

        foreach ($this->hoja['negrita'] as $numero_fila) {
            $sheet->getStyle('A'.$numero_fila.':'.$ultima_columna.$numero_fila)->getFont()->setBold(true);
        }

        foreach ($this->hoja['identificadores'] as $columna) {
            $letra = Coordinate::stringFromColumnIndex($columna + 1);
            $sheet->getStyle($letra.':'.$letra)->getNumberFormat()->setFormatCode('0');
        }

        foreach ($this->hoja['importes'] as $coordenada) {
            $sheet->getStyle($coordenada)->getNumberFormat()->setFormatCode('#,##0.00');
        }

        // Los títulos y avisos se fusionan: un texto largo en la columna A no tiene que ensanchar
        // la columna de todos los demás renglones (el ancho automático ignora las celdas fusionadas).
        if ($columnas > 1) {

            foreach ($this->hoja['fusionar'] as $numero_fila) {
                $sheet->mergeCells('A'.$numero_fila.':'.$ultima_columna.$numero_fila);
            }
        }

        return [];
    }
}
