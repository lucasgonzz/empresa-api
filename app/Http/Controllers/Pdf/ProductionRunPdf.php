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
	 * Dibuja todas las ordenes y devuelve el PDF.
	 *
	 * @return string  Bytes del PDF.
	 */
	function render()
	{
		$this->AddPage();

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
		$this->Cell(0, 5, $this->t('Producto: '.$sheet['article_name'].' - '.$this->n($sheet['amount']).' u.'), 0, 1);
		$this->Cell(0, 5, $this->t('Lote: '.$sheet['lot_code'].($sheet['expiration_date'] !== '' ? ' - vence '.$sheet['expiration_date'] : '')), 0, 1);
		$this->Ln(3);

		// Encabezado de la tabla de insumos.
		$this->SetFont('Arial', 'B', 9);
		$this->Cell(55, 6, 'Insumo', 1);
		$this->Cell(35, 6, $this->t('Fórmula'), 1);
		$this->Cell(30, 6, 'Stock / compra', 1);
		$this->Cell(70, 6, 'Lotes (vence)', 1, 1);

		$this->SetFont('Arial', '', 9);

		foreach ($sheet['inputs'] as $input) {

			$lots = [];

			foreach ($input['lots'] as $lot) {
				$lots[] = $lot['code'].' '.$this->n($lot['amount']).' ('.($lot['expiration_date'] === '' ? '-' : $lot['expiration_date']).')';
			}

			$this->Cell(55, 6, $this->t($input['article_name']), 1);
			$this->Cell(35, 6, $this->t($this->n($input['formula_amount']).' '.$input['formula_unit']), 1);
			$this->Cell(30, 6, $this->t($this->n($input['stock_amount']).' '.$input['stock_unit']), 1);
			$this->Cell(70, 6, $this->t(implode(', ', $lots).($input['shortage'] > 0 ? ' - FALTAN '.$this->n($input['shortage']) : '')), 1, 1);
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
}
