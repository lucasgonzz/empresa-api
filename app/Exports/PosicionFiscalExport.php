<?php

namespace App\Exports;

use Maatwebsite\Excel\Concerns\FromArray;
use Maatwebsite\Excel\Concerns\WithColumnFormatting;
use Maatwebsite\Excel\Concerns\WithColumnWidths;
use Maatwebsite\Excel\Concerns\WithMultipleSheets;
use Maatwebsite\Excel\Concerns\WithStrictNullComparison;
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
 *  - `columnas_importe` string[] Letras de columna (`B`) que llevan formato de importe `#,##0.00`.
 *  - `fusionar`  int[]    Números de fila cuyo texto se fusiona a lo ancho (títulos y avisos).
 *  - `identificadores` int[] Columnas (desde 0) con números largos que son identificadores (CAE, CUIT):
 *                 PhpSpreadsheet los guarda como NÚMERO (el binder por defecto convierte a número todo
 *                 texto que parece uno, salvo los que empiezan con cero, que quedan como texto) y Excel
 *                 los mostraría como `7,12790E+13`; se les da formato entero `0` para que se vean
 *                 completos. No quedan como texto.
 *
 * 🔴 Memoria: el formato numérico y los anchos se declaran POR COLUMNA (`WithColumnFormatting`,
 * `WithColumnWidths`), nunca por celda ni con `ShouldAutoSize`: un `getStyle()` por celda y el cálculo
 * de ancho automático multiplicaban el consumo (6.000 filas → 123 MB). El tope de filas lo controla
 * `PosicionFiscalController::exportar()` antes de generar el archivo.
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
 * 🔴 El binder por defecto de PhpSpreadsheet guarda como número todo valor numérico, también un texto
 * que parece número: el CAE y el CUIT quedan numéricos (con formato `0`, así se ven completos y no en
 * notación científica) y "0007" queda como texto porque empieza con cero. Ningún dígito se pierde. La
 * hoja NO declara un `WithCustomValueBinder`: Maatwebsite deja ese binder global puesto después de
 * exportar y contaminaría cualquier lectura posterior de un .xlsx en el mismo proceso. Los importes
 * tienen que llegar como número (`float`), nunca como texto, para que el contador los pueda sumar.
 *
 * `WithStrictNullComparison`: sin esta interfaz maatwebsite compara con `==` y trata 0 como null, así que
 * los importes en cero quedaban como celda vacía. Con ella solo el null real deja la celda vacía.
 */
class PosicionFiscalHojaSheet implements FromArray, WithTitle, WithStyles, WithColumnFormatting, WithColumnWidths, WithStrictNullComparison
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
     * Formato numérico POR COLUMNA (rango `B:B`, que PhpSpreadsheet guarda como estilo de la columna y
     * no como un estilo por celda): importes `#,##0.00` e identificadores largos `0`.
     *
     * @return array<string, string>
     */
    public function columnFormats(): array
    {
        $formatos = [];

        foreach ($this->hoja['columnas_importe'] as $letra) {
            $formatos[$letra.':'.$letra] = '#,##0.00';
        }

        foreach ($this->hoja['identificadores'] as $columna) {
            $letra = Coordinate::stringFromColumnIndex($columna + 1);
            $formatos[$letra.':'.$letra] = '0';
        }

        return $formatos;
    }

    /**
     * Anchos fijos por columna (sin ancho automático, que recorre todas las celdas). El Resumen tiene
     * anchos propios; en las hojas de detalle el ancho sale del texto del encabezado (fila 3).
     *
     * @return array<string, int>
     */
    public function columnWidths(): array
    {
        if ($this->hoja['titulo'] === 'Resumen') {
            return ['A' => 50, 'B' => 24, 'C' => 62, 'D' => 18, 'E' => 18, 'F' => 18, 'G' => 18];
        }

        $anchos = [];

        // La fila 3 es el encabezado de las hojas de detalle (fila 1 título, fila 2 en blanco).
        $encabezado = isset($this->hoja['filas'][2]) ? $this->hoja['filas'][2] : [];

        foreach ($encabezado as $indice => $texto) {

            $ancho = max(14, mb_strlen((string) $texto) + 4);

            // Nombres de personas y razones sociales, y números de comprobante, necesitan más lugar.
            if (preg_match('/Cliente|Proveedor|Condición/u', (string) $texto)) {
                $ancho = max($ancho, 32);
            }

            if (preg_match('/Comprobante|CAE|CUIT|Certificado/u', (string) $texto)) {
                $ancho = max($ancho, 20);
            }

            $anchos[Coordinate::stringFromColumnIndex($indice + 1)] = min($ancho, 40);
        }

        return $anchos;
    }

    /**
     * Negritas y filas fusionadas (pocas filas: títulos, encabezados y totales).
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
