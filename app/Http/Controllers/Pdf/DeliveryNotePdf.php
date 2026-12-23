<?php

namespace App\Http\Controllers\Pdf;

use App\Http\Controllers\CommonLaravel\Helpers\PdfHelper;
use App\Http\Controllers\Helpers\Numbers;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use fpdf;
require_once(__DIR__.'/../CommonLaravel/fpdf/fpdf.php');

/**
 * PDF del remito (mision remitos-entregas, a3a): encabezado del comercio, "Remito N° 0001" (o
 * "Remito de muestra N° 0003 - sin valor comercial"), fecha, cliente o destinatario, la venta que se
 * entrega, los renglones (Cant. | Artículo | Lote | Vence, y Precio unit. | Subtotal con precios) y
 * el pie "Recibí conforme". Una muestra nunca lleva precios. Es un remito interno numerado (letra X),
 * no el remito electronico de ARCA.
 */
class DeliveryNotePdf extends fpdf {

	/**
	 * Encabezados de la tabla segun se imprima con o sin precios. Una muestra nunca lleva precios.
	 *
	 * @param bool $with_prices
	 * @param string $type  'delivery' o 'sample'.
	 * @return array
	 */
	public static function columns($with_prices, $type)
	{
		$columns = ['Cant.', 'Artículo', 'Lote', 'Vence'];

		if ($with_prices && $type !== 'sample') {
			$columns[] = 'Precio unit.';
			$columns[] = 'Subtotal';
		}

		return $columns;
	}

	/**
	 * Arma el PDF y lo entrega al navegador.
	 *
	 * @param \App\Models\DeliveryNote $delivery_note  Con `items.article`, `client` y `sale` cargados.
	 * @param bool $with_prices  Si se imprime con precios (una muestra los ignora).
	 */
	function __construct($delivery_note, $with_prices)
	{
		parent::__construct();
		$this->SetAutoPageBreak(false);
		$this->b = 0;
		$this->line_height = 6;

		$this->delivery_note = $delivery_note;
		$this->is_sample = $delivery_note->type === 'sample';
		$this->with_prices = $with_prices && !$this->is_sample;
		$this->user = User::find($delivery_note->user_id);
		// Total acumulado de los renglones: se inicializa acá para que total() nunca lea una
		// propiedad sin asignar (items() la vuelve a poner en 0 antes de sumar).
		$this->total_amount = 0;

		$this->AddPage();
		$this->items();
		$this->total();
		$this->observations();
		$this->signature();

		$this->Output();
		exit;
	}

	/**
	 * Anchos de cada columna (suman 200 mm, el ancho util de la hoja).
	 *
	 * @return array  Encabezado => ancho.
	 */
	function fields()
	{
		$columns = self::columns($this->with_prices, $this->delivery_note->type);

		$widths = $this->with_prices ? [18, 82, 30, 20, 25, 25] : [20, 110, 40, 30];

		return array_combine($columns, $widths);
	}

	/**
	 * Datos del cliente o destinatario que imprime el encabezado.
	 *
	 * @return array  Lista de ['text' => etiqueta, 'key' => propiedad].
	 */
	function model_props()
	{
		return [
			['text' => $this->is_sample ? 'Destinatario' : 'Cliente', 'key' => 'name'],
			['text' => 'Direccion', 'key' => 'address'],
			['text' => 'Cuit', 'key' => 'cuit'],
			['text' => 'Venta N°', 'key' => 'sale_num'],
		];
	}

	/**
	 * Quien recibe: el cliente del remito o, en una muestra sin cliente, el destinatario escrito.
	 *
	 * @return object
	 */
	function recipient()
	{
		$client = $this->delivery_note->client;

		$recipient = (object) [
			'name'     => !is_null($client) ? $client->name : $this->delivery_note->recipient_name,
			'address'  => !is_null($client) ? $client->address : '',
			'cuit'     => !is_null($client) ? $client->cuit : '',
			'sale_num' => !is_null($this->delivery_note->sale) ? $this->delivery_note->sale->num : '',
		];

		return $recipient;
	}

	/**
	 * Encabezado de cada pagina: datos del comercio, numero, fecha, destinatario y titulos de columna.
	 *
	 * @return void
	 */
	function Header()
	{
		$title = $this->is_sample ? 'Remito de muestra' : 'Remito';

		$data = [
			'num'         => str_pad((string) $this->delivery_note->num, 4, '0', STR_PAD_LEFT),
			'date'        => $this->delivery_note->created_at,
			'title'       => 'X',
			'user'        => $this->user,
			'model_info'  => $this->recipient(),
			'model_props' => $this->model_props(),
			'extra_info'  => [$title => $this->is_sample ? 'sin valor comercial' : 'N° '.str_pad((string) $this->delivery_note->num, 4, '0', STR_PAD_LEFT)],
			'fields'      => $this->fields(),
		];

		PdfHelper::header($this, $data);
	}

	/**
	 * Sin pie automatico: el "Recibi conforme" se imprime al final de los renglones.
	 *
	 * @return void
	 */
	function Footer()
	{
	}

	/**
	 * Lotes (codigo y vencimiento) de lo que salio en un renglon, leidos de la firma del movimiento.
	 *
	 * @param \App\Models\DeliveryNoteItem $item
	 * @return array  ['lote' => codigos separados por coma, 'vence' => vencimientos].
	 */
	function lots_of($item)
	{
		if (is_null($item->stock_movement_id)) {
			return ['lote' => '', 'vence' => ''];
		}

		$rows = DB::table('stock_movement_lots as l')
			->join('article_lots as a', 'a.id', '=', 'l.article_lot_id')
			->where('l.stock_movement_id', $item->stock_movement_id)
			->where('l.amount', '<', 0)
			->orderBy('l.id')
			->get(['a.code', 'a.expiration_date']);

		$codes = [];
		$expirations = [];

		foreach ($rows as $row) {
			$codes[] = $row->code;
			$expirations[] = is_null($row->expiration_date) ? '-' : date('d/m/Y', strtotime($row->expiration_date));
		}

		return ['lote' => implode(', ', $codes), 'vence' => implode(', ', $expirations)];
	}

	/**
	 * Nombre con el que sale un renglon en el PDF (mision soporte-t251-m88): el del articulo; si el renglon es de
	 * servicio, el del servicio; si no tiene ninguno de los dos, vacio (como siempre).
	 *
	 * @param \App\Models\DeliveryNoteItem $item  Renglon con sus relaciones `article` y `service` cargadas.
	 * @return string
	 */
	public static function item_name($item)
	{
		if (!is_null($item->article)) {
			return (string) $item->article->name;
		}

		if (!is_null($item->service)) {
			return (string) $item->service->name;
		}

		return '';
	}

	/**
	 * Renglones del remito.
	 *
	 * @return void
	 */
	function items()
	{
		$this->SetFont('Arial', '', 9);
		$this->total_amount = 0;

		foreach ($this->delivery_note->items as $item) {

			if ($this->y > 265) {
				$this->AddPage();
			}

			$lots = $this->lots_of($item);

			$subtotal = (float) $item->amount * (float) $item->price;
			$this->total_amount += $subtotal;

			$this->x = 5;

			$cells = [
				Numbers::price($item->amount),
				self::item_name($item),
				$lots['lote'],
				$lots['vence'],
			];

			if ($this->with_prices) {
				$cells[] = '$'.Numbers::price($item->price);
				$cells[] = '$'.Numbers::price($subtotal);
			}

			$widths = array_values($this->fields());

			foreach ($cells as $index => $text) {
				$this->Cell($widths[$index], $this->line_height, mb_substr((string) $text, 0, 60), 'B', 0, $index === 1 ? 'L' : 'C');
			}

			$this->y += $this->line_height;
		}
	}

	/**
	 * Total del remito (solo con precios).
	 *
	 * @return void
	 */
	function total()
	{
		if (!$this->with_prices) {
			return;
		}

		PdfHelper::total($this, $this->total_amount);
	}

	/**
	 * Observaciones del remito, si las tiene.
	 *
	 * @return void
	 */
	function observations()
	{
		if ($this->delivery_note->observations == '') {
			return;
		}

		$this->x = 5;
		$this->y += 4;
		$this->SetFont('Arial', 'B', 9);
		$this->Cell(30, 5, 'Observaciones:', $this->b, 1, 'L');
		$this->SetFont('Arial', '', 9);
		$this->x = 5;
		$this->MultiCell(200, 5, (string) $this->delivery_note->observations, $this->b, 'L', false);
	}

	/**
	 * Pie "Recibi conforme": firma, aclaracion y DNI de quien recibe.
	 *
	 * @return void
	 */
	function signature()
	{
		if ($this->y > 245) {
			$this->AddPage();
		}

		$this->y += 25;
		$this->SetFont('Arial', '', 9);

		$this->x = 15;
		$this->Cell(55, 5, 'Firma', 'T', 0, 'C');
		$this->x = 80;
		$this->Cell(60, 5, 'Aclaracion', 'T', 0, 'C');
		$this->x = 150;
		$this->Cell(45, 5, 'DNI', 'T', 1, 'C');

		$this->x = 5;
		$this->y += 2;
		$this->SetFont('Arial', 'B', 9);
		$this->Cell(200, 5, 'Recibi conforme', $this->b, 1, 'C');
	}
}
