<?php

namespace App\Http\Controllers\Pdf;

use fpdf;
require_once(__DIR__.'/../CommonLaravel/fpdf/fpdf.php');

/**
 * PDF del "Parte de produccion" (mision produccion-desde-pedidos, a2b): una seccion por orden con
 * el producto y el lote a generar, los insumos en unidad de formula y de stock con los lotes a
 * consumir (FEFO), los pedidos que cubre y el pie "Producido por / cantidad obtenida / firma".
 *
 * A diferencia de otros PDF del sistema NO termina el proceso: `render()` devuelve los bytes y el
 * controlador arma la respuesta (asi se puede probar).
 */
class ProductionRunPdf extends fpdf {

	/**
	 * @param array $sheets  Partes (`ProductionRunSheetHelper::sheet`), uno por orden.
	 * @param string $company_name  Nombre del comercio para el encabezado.
	 */
	function __construct($sheets, $company_name)
	{
		parent::__construct();
		$this->SetAutoPageBreak(true, 15);
		$this->sheets = $sheets;
		$this->company_name = $company_name;
	}

	/**
	 * Dibuja todas las ordenes y devuelve el PDF. Sin ordenes vigentes dice que no hay nada para
	 * ese dia en lugar de dejar una hoja en blanco.
	 *
	 * @param bool $compress  false = contenido sin comprimir (los tests buscan texto adentro).
	 * @return string  Bytes del PDF.
	 */
	function render($compress = true)
	{
		$this->SetCompression($compress);

		$this->AddPage();

		if (empty($this->sheets)) {

			$this->SetFont('Arial', 'B', 12);
			$this->Cell(0, 8, $this->t($this->company_name), 0, 1);
			$this->SetFont('Arial', '', 11);
			$this->Cell(0, 8, $this->t('No hay órdenes planificadas para ese día.'), 0, 1);

			return $this->Output('S');
		}

		foreach ($this->sheets as $index => $sheet) {

			if ($index > 0) {
				$this->AddPage();
			}

			$this->order_section($sheet);
		}

		return $this->Output('S');
	}

	/**
	 * Texto para fpdf (fuentes core en ISO-8859-1).
	 *
	 * @param string $text
	 * @return string
	 */
	function t($text)
	{
		return utf8_decode((string) $text);
	}

	/**
	 * Cantidad con coma decimal y sin ceros de mas.
	 *
	 * @param float $number
	 * @return string
	 */
	function n($number)
	{
		return rtrim(rtrim(number_format((float) $number, 4, ',', '.'), '0'), ',');
	}

	/**
	 * Una orden completa.
	 *
	 * @param array $sheet
	 * @return void
	 */
	function order_section($sheet)
	{
		$this->SetFont('Arial', 'B', 10);
		$this->Cell(0, 5, $this->t($this->company_name), 0, 1);
		$this->SetFont('Arial', 'B', 16);
		$this->Cell(0, 9, $this->t('Parte de producción'), 0, 1);
		$this->SetFont('Arial', 'B', 12);
		$this->Cell(0, 7, $this->t('Orden N° '.$sheet['run_number'].' - '.$sheet['status']), 0, 1);

		$this->SetFont('Arial', '', 10);
		$this->Cell(0, 5, $this->t('Fecha: '.$sheet['production_date']), 0, 1);
		$this->Cell(0, 5, $this->t('Producto: '.$sheet['article_name'].' - '.$this->n($sheet['amount']).' '.(isset($sheet['amount_unit']) ? $sheet['amount_unit'] : '')), 0, 1);
		$this->Cell(0, 5, $this->t('Lote: '.$sheet['lot_code'].($sheet['expiration_date'] !== '' ? ' - vence '.$sheet['expiration_date'] : '')), 0, 1);
		$this->Ln(3);

		// Encabezado de la tabla de insumos.
		$widths = [50, 35, 30, 75];

		$this->SetFont('Arial', 'B', 9);
		$this->table_row($widths, ['Insumo', 'Fórmula', 'Stock / compra', 'Lotes (vence)']);

		$this->SetFont('Arial', '', 9);

		foreach ($sheet['inputs'] as $input) {

			$lots = [];

			foreach ($input['lots'] as $lot) {
				$lots[] = $lot['code'].' '.$this->n($lot['amount']).' ('.($lot['expiration_date'] === '' ? '-' : $lot['expiration_date']).')';
			}

			$this->table_row($widths, [
				$input['article_name'],
				$this->n($input['formula_amount']).' '.$input['formula_unit'],
				$this->n($input['stock_amount']).' '.$input['stock_unit'],
				implode(', ', $lots).($input['shortage'] > 0 ? ($lots ? ' - ' : '').'FALTAN '.$this->n($input['shortage']).' '.$input['stock_unit'] : ''),
			]);
		}

		if (!empty($sheet['sales'])) {

			$this->Ln(3);
			$this->SetFont('Arial', 'B', 10);
			$this->Cell(0, 6, 'Pedidos que cubre', 0, 1);
			$this->SetFont('Arial', '', 9);

			foreach ($sheet['sales'] as $sale) {
				$this->Cell(0, 5, $this->t('Venta N° '.$sale['num'].' - '.$sale['client_name'].' - '.$this->n($sale['amount'])), 0, 1);
			}
		}

		$this->Ln(8);
		$this->SetFont('Arial', '', 10);
		$this->Cell(0, 7, 'Producido por: ______________________   Cantidad obtenida: __________   Firma: ______________', 0, 1);
	}

	/**
	 * Fila de tabla con alto variable: cada celda se parte en renglones (MultiCell) para que ningun
	 * nombre ni lista de lotes se corte, y todas toman el alto de la mas alta.
	 *
	 * @param array $widths  Ancho de cada columna (mm).
	 * @param array $texts  Texto de cada celda.
	 * @return void
	 */
	function table_row($widths, $texts)
	{
		$line_height = 5;

		$max_lines = 1;

		foreach ($texts as $i => $text) {
			$max_lines = max($max_lines, $this->count_lines($widths[$i], $this->t($text)));
		}

		$height = $max_lines * $line_height;

		// Salto de pagina antes de la fila si no entra.
		if ($this->GetY() + $height > $this->PageBreakTrigger) {
			$this->AddPage();
		}

		$x = $this->GetX();
		$y = $this->GetY();

		foreach ($texts as $i => $text) {
			$this->Rect($x, $y, $widths[$i], $height);
			$this->SetXY($x, $y);
			$this->MultiCell($widths[$i], $line_height, $this->t($text), 0, 'L');
			$x += $widths[$i];
		}

		$this->SetXY($this->lMargin, $y + $height);
	}

	/**
	 * Cuantos renglones ocupa un texto en una celda de ese ancho (corte por palabras, como MultiCell).
	 *
	 * @param float $width  Ancho de la celda (mm).
	 * @param string $text  Texto ya en ISO-8859-1.
	 * @return int
	 */
	function count_lines($width, $text)
	{
		$lines = 1;

		$line = '';

		foreach (explode(' ', $text) as $word) {

			$candidate = $line === '' ? $word : $line.' '.$word;

			if ($line !== '' && $this->GetStringWidth($candidate) > $width - 2) {
				$lines++;
				$line = $word;
			} else {
				$line = $candidate;
			}

			// Una palabra mas ancha que la celda se parte por caracteres.
			while ($this->GetStringWidth($line) > $width - 2 && strlen($line) > 1) {
				$lines++;
				$line = substr($line, (int) floor(strlen($line) * ($width - 2) / $this->GetStringWidth($line)));
			}
		}

		return $lines;
	}
}
