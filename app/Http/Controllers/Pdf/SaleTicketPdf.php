<?php

namespace App\Http\Controllers\Pdf;

use App\Http\Controllers\CommonLaravel\Helpers\Numbers;
use App\Http\Controllers\Helpers\GeneralHelper;
use App\Http\Controllers\Helpers\Afip\AfipImportesResolver;
use App\Http\Controllers\Helpers\Afip\InvoiceRecipientHelper;
use App\Http\Controllers\Helpers\Afip\LeyendaIsibCabaHelper;
use App\Http\Controllers\Helpers\AfipHelper;
use App\Http\Controllers\Helpers\PdfDocument\LineDiscountUnitPriceHelper;
use App\Http\Controllers\Helpers\SaleHelper;
use App\Http\Controllers\Helpers\UserHelper;
use App\Http\Controllers\Helpers\sale\SalePdfHelper;
use App\Http\Controllers\Helpers\sale\DescuentoAutomaticoDelTicketHelper;
use App\Http\Controllers\Pdf\Afip\AfipPdfHelper;
use App\Http\Controllers\Pdf\AfipQrPdf;
use App\Http\Controllers\Pdf\Puntos\PuntosComprobanteHelper;
use App\Models\AfipInformation;
use fpdf;
/*
 * `require_once` y no `require` pelado como el resto de los PDF (mision forzar-total-por-monto,
 * 17/9/2026).
 *
 * 🔴 CON `require` PELADO, DOS CLASES DE PDF NO PUEDEN CONVIVIR EN UN MISMO PROCESO: la segunda
 * vuelve a ejecutar este archivo y PHP corta con "Cannot declare class FPDF, because the name is
 * already in use". En produccion no se nota porque cada request arma UN solo PDF, pero es un
 * fatal esperando a la primera pantalla que genere dos —y es lo que hace imposible testear dos
 * comprobantes en la misma corrida de PHPUnit.
 *
 * ⚠️ QUEDAN 32 ARCHIVOS CON `require` PELADO (medido el 17/9/2026; 35 cargan fpdf y tres ya tienen
 * `require_once`: este, `SaleAfipTicketPdf` y `BudgetPdf`). Mientras haya uno solo asi, el orden
 * importa: `require_once` marca el archivo como incluido, pero un `require` POSTERIOR lo re-ejecuta
 * igual y vuelve el fatal. O sea que esto arregla la convivencia ENTRE los tres convertidos, no con
 * el resto.
 *
 * Se detectan con:
 *     grep -rl "fpdf/fpdf.php" app/Http/Controllers/ | xargs grep -L require_once
 *
 * El barrido de los 32 esta declarado como hallazgo fuera de alcance en el informe de esta mision.
 */
require_once(__DIR__.'/../CommonLaravel/fpdf/fpdf.php');

class SaleTicketPdf extends fpdf {

	/** @var bool Opción del negocio (misión soporte-t205-m77): el precio unitario de los servicios sale con el descuento del renglón (los artículos ya salen así). Se calcula una vez por PDF. */
	private $line_discount_in_unit_price = false;

	/*
	 * Cache de los renglones de puntos del ticket. Se declara e inicializa en null ACA, y no
	 * se lee con isset(), porque leer una propiedad dinamica de $this antes de su primera
	 * asignacion es la familia de error que rompio produccion el 4/8/2026 con total_bruto en
	 * NewSalePdf. tests/Unit/Pdf/PropiedadesDePdfInicializadasTest la vigila.
	 */
	public $puntos_renglones = null;

	/** $emitir = false: arma el PDF sin emitirlo (lo emite quien llama, con nombre sugerido; ticket 205). */
	function __construct($sale, $afip_ticket = null, $emitir = true) {
		$this->line_height = 5;
		$this->user = UserHelper::getFullModel();
		$this->sale = $sale;
		// Opción del negocio: precio unitario con el descuento del renglón (una vez por PDF, nunca por proceso).
		$this->line_discount_in_unit_price = LineDiscountUnitPriceHelper::enabled_for_user($sale->user_id);
		$this->afip_ticket = $afip_ticket;

		$this->x_incial = 4;

		$this->ancho = $this->user->sale_ticket_width;
		$this->cell_ancho = $this->ancho - 8;

		// Tamaño de fuente configurable del nombre del articulo, con fallback al default historico (12)
		$name_size = $this->user->sale_ticket_name_font_size ? (int) $this->user->sale_ticket_name_font_size : 12;
		// Tamaño de fuente configurable del precio (unitario y total), con fallback al default historico (10)
		$price_size = $this->user->sale_ticket_price_font_size ? (int) $this->user->sale_ticket_price_font_size : 10;
		// Clamp geometrico: evita que tamaños extremos rompan el layout del ticket angosto
		$this->name_font_size = max(8, min(16, $name_size));
		$this->price_font_size = max(8, min(14, $price_size));
		parent::__construct('P', 'mm', [$this->ancho, $this->getPdfHeight()]);
		$this->SetAutoPageBreak(false);
		$this->b = 0;

		$this->AddPage();
		$this->items();
        if (! $emitir) {
            return;
        }
        $this->Output();
        exit;
	}

	function Header() {
		$this->logo();
		$this->afipInformation();
		$this->clientInfo();
		$this->num();
		$this->date();
		$this->address();
	}

	function afipInformation() {

		if (!$this->afip_ticket) return;

		// Configuracion fiscal del emisor: la del ticket o, si es un ticket viejo sin vinculo, la que se
		// encuentra por cuit y punto de venta. Puede ser null.
		$afip_information = $this->afip_ticket->afip_information;

		// 🔴 Un ticket viejo cuya configuracion no se pudo resolver (se borro, o hay dos iguales) igual
		// guardo, en sus propias columnas, lo que este bloque necesita: cuit, punto de venta, condicion
		// de IVA, numero y CAE. Antes el bloque entero se salteaba en silencio y la reimpresion salia
		// SIN CAE, con pinta de comprobante que no es fiscal. Lo unico que vive solo en la configuracion
		// es la razon social: sin ella, esa linea no se imprime.
		$cuit = !is_null($afip_information) ? $afip_information->cuit : trim((string) $this->afip_ticket->cuit_negocio);

		// Ni configuracion ni cuit guardado: no hay datos del emisor que imprimir (comportamiento de siempre).
		if (is_null($afip_information) && $cuit === '') return;

		$punto_venta = !is_null($afip_information) ? $afip_information->punto_venta : $this->afip_ticket->punto_venta;

		// La misma condicion de IVA que usa el calculador para discriminar: el comprobante no se contradice.
		$condicion_iva = $this->afip_ticket->condicion_iva_del_emisor();

		$this->SetFont('Arial', '', 10);

		if (!is_null($condicion_iva)) {
			$this->x = $this->x_incial;
			$this->Cell($this->cell_ancho, 5, 'IVA: '.$condicion_iva, $this->b, 1, 'L');
		}
		$this->x = $this->x_incial;
		$this->Cell($this->cell_ancho, 5, 'Cuit: '.$cuit, $this->b, 1, 'L');

		if (!is_null($afip_information)) {
			$this->x = $this->x_incial;
			$this->Cell($this->cell_ancho, 5, 'Razon social: '.$afip_information->razon_social, $this->b, 1, 'L');
		}

		$this->SetFont('Arial', 'B', 10);
		$this->x = $this->x_incial;
		$this->Cell($this->cell_ancho, 5, 'Punto de venta: '.$punto_venta, $this->b, 1, 'L');
		$this->x = $this->x_incial;
		$this->Cell($this->cell_ancho, 5, 'N° comprobante: '.$this->afip_ticket->cbte_numero, $this->b, 1, 'L');
		$this->x = $this->x_incial;
		$this->Cell($this->cell_ancho, 5, 'CAE: '.$this->afip_ticket->cae, $this->b, 1, 'L');
		$this->x = $this->x_incial;
		$this->Cell($this->cell_ancho, 5, 'Vto cae: '.$this->getCaeExpiredAt(), $this->b, 1, 'L');

		$this->leyenda_isib_caba();

		$this->tipo_de_comprobante();
	}

	/*
	 * Leyenda ISIB CABA (Res. 169/AGIP/2026) debajo del CAE, solo en comprobantes a consumidor
	 * final de un punto de venta con la alicuota cargada (lo decide LeyendaIsibCabaHelper, igual
	 * que en el A4 y el Ticket 2.0). Cada parte va en su propio renglon, cortada al ancho del rollo.
	 *
	 * ⚠️ El alto se reserva aparte, en getPdfHeight() via leyenda_isib_caba_alto(): el ticket es un
	 * rollo continuo y lo que no se reserva se corta.
	 */
	function leyenda_isib_caba() {

		$partes = LeyendaIsibCabaHelper::partes($this->afip_ticket);

		if (count($partes) == 0) return;

		$this->SetFont('Arial', 'B', 8);

		foreach ($partes as $parte) {
			foreach ($this->cortar_al_ancho($parte, $this->cell_ancho) as $renglon) {
				$this->x = $this->x_incial;
				$this->Cell($this->cell_ancho, 4, $renglon, $this->b, 1, 'L');
			}
		}
	}

	/*
	 * Corta un texto en renglones que entren en $ancho con la fuente actual, sin partir palabras.
	 *
	 * No se usa MultiCell a proposito: el Cell() de este fpdf decodifica UTF-8 solo
	 * (fpdf.php:578) pero GetStringWidth() y MultiCell() miden BYTES, asi que con un acento el
	 * corte sale corrido (ver APRENDER_NO_PARCHEAR, 18/9/2026). Se mide el texto decodificado y
	 * se devuelve cada renglon en UTF-8, que es lo que Cell() espera.
	 */
	function cortar_al_ancho($texto, $ancho) {

		$renglones = [];
		$actual = '';

		foreach (explode(' ', $texto) as $palabra) {
			$candidato = $actual === '' ? $palabra : $actual.' '.$palabra;

			if ($actual !== '' && $this->GetStringWidth(utf8_decode($candidato)) > $ancho) {
				$renglones[] = $actual;
				$actual = $palabra;
			} else {
				$actual = $candidato;
			}
		}

		if ($actual !== '') {
			$renglones[] = $actual;
		}

		return $renglones;
	}

	/*
	 * Alto (mm) que hay que reservar para la leyenda ISIB CABA. Se calcula ANTES de construir el
	 * fpdf (no hay fuente para medir), asi que estima por cantidad de caracteres con 2,2mm por
	 * letra: en Arial negrita de 8 una mayuscula promedia ~1,8mm, o sea que reserva de mas. Mas un
	 * renglon de margen. En un rollo, sobrar deja papel en blanco; faltar corta el comprobante.
	 */
	function leyenda_isib_caba_alto() {

		$alto = 0;

		foreach (LeyendaIsibCabaHelper::partes($this->afip_ticket) as $parte) {
			$renglones = (int) ceil(mb_strlen($parte, 'UTF-8') * 2.2 / max(1, $this->cell_ancho));
			$alto += max(1, $renglones) * 4;
		}

		return $alto > 0 ? $alto + 4 : 0;
	}

	function tipo_de_comprobante() {

		$this->SetFillColor(0,0,0);
		$this->SetTextColor(255,255,255);
		$this->SetFont('Arial', '', 10);

		$this->x = $this->x_incial;
		$this->Cell($this->cell_ancho, 6, 'Tipo comprobante: '.$this->afip_ticket->cbte_letra, $this->b, 1, 'C', 1);

		$this->SetTextColor(0,0,0);
	}

	function clientInfo() {

		// Receptor del comprobante: el tercero de la foto del ticket si se facturó a un tercero (misión
		// facturar-a-terceros) o, si no, el cliente de la venta como siempre.
		$client = InvoiceRecipientHelper::printable_client($this->afip_ticket, $this->sale);
		$es_tercero = InvoiceRecipientHelper::has_third_party($this->afip_ticket);

		// Sin cliente y sin factura no hay nada que mostrar en esta seccion (comportamiento historico).
		if (!$client && !$this->afip_ticket) {
			return;
		}

		$this->x = $this->x_incial;
		$this->SetFont('Arial', 'B', 8);
		$this->Cell($this->cell_ancho, 4, 'CLIENTE', $this->b, 1, 'L');

		if ($client) {
			$this->x = $this->x_incial;
			$this->SetFont('Arial', '', 10);
			$this->Cell($this->cell_ancho, 5, $client->name, $this->b, 1, 'L');

			if (!is_null($client->address)) {
				$this->x = $this->x_incial;
				$this->SetFont('Arial', '', 9);
				$this->MultiCell($this->cell_ancho, 5, $client->address, $this->b, 'L', 0);
			}

			// El tercero no tiene teléfono: sólo se imprime el del cliente de la venta.
			if (!$es_tercero && !is_null($client->phone) && $client->phone != '') {
				$this->x = $this->x_incial;
				$this->SetFont('Arial', '', 9);
				$this->Cell($this->cell_ancho, 5, 'Tel: '.$client->phone, $this->b, 1, 'L');
			}

			if (
				$this->afip_ticket
				&& $this->afip_ticket->iva_cliente != ''
			) {
				$this->x = $this->x_incial;
				$this->SetFont('Arial', '', 9);
				$this->Cell($this->cell_ancho, 5, 'IVA '.$this->afip_ticket->iva_cliente, $this->b, 1, 'L');
			}

		} else {
			$this->x = $this->x_incial;
			$this->SetFont('Arial', '', 10);
			$this->Cell($this->cell_ancho, 5, 'Consumidor final', $this->b, 1, 'L');
		}

		$this->y += 1;
		$this->dividerLine();
		$this->y += 2;
	}

	function getCaeExpiredAt() {
		$date = $this->afip_ticket->cae_expired_at;
		return substr($date, 0, 11);
		return substr($date, 0, 4).'/'.substr($this->afip_ticket->cae_expired_at, 4, 2).'/'.substr($date, 6, 8);
	}

	function Footer() {

		$this->observations();

		$this->total_sale = $this->sale->sub_total;

		$this->total_sin_des_rec();

		$this->discounts();

		$this->surchages();

		/*
		 * El canje va DESPUES de los descuentos/recargos porcentuales y ANTES de los descuentos
		 * por medio de pago, que es el orden con el que el front arma el total
		 * (vender_set_total.js: total = bruto - descuentos - descuento_puntos - medio de pago).
		 */
		$this->canje_de_puntos();

		$this->payment_method_discounts();

		/*
		 * El ajuste del total forzado va ULTIMO de todos los renglones de la cuenta, que es el
		 * orden con el que se aplica: `SaleHelper::getTotalSale()` lo suma despues de descuentos,
		 * recargos y comisiones, y el front lo aplica despues del canje y de los descuentos por
		 * medio de pago (vender_set_total.js). Es, literalmente, lo ultimo que le pasa al total.
		 */
		$this->total_forzado();

		$this->total();

		$this->descuento_automatico_informativo();

		$this->puntos_del_cliente();

		$this->ticket_description();
		
		$this->qr();

		// $this->comerciocityInfo();
	}

	function observations() {
		if ($this->sale->observations) {

			$this->y += 2;
			$this->SetFont('Arial', 'B', 10);

			$this->x = $this->x_incial;
			$this->Cell($this->cell_ancho, 5, 'Observaciones:', $this->b, 1, 'L');
	
			$this->SetFont('Arial', '', 10);
			$this->x = $this->x_incial;
			$this->MultiCell($this->cell_ancho, 5, $this->sale->observations, $this->b, 'L', 0);
		}
	}

	/**
	 * Header del ticket: el logo ocupa toda la primera fila, al 60% del ancho util y
	 * centrado horizontalmente. La info del negocio (nombre, domicilio, telefono) va
	 * debajo, centrada, y una linea fina cierra la seccion antes de los datos AFIP/cliente.
	 * @return void
	 */
	function logo() {
		$logo_w = $this->cell_ancho * 0.6;
		$logo_h = $this->getLogoHeight($logo_w);
		$logo_x = $this->x_incial + ($this->cell_ancho - $logo_w) / 2;

		// Logo de la sucursal de la venta, con caida al del negocio (tarea 17).
		$logo_url = AfipPdfHelper::resolve_logo_url($this->sale->address, $this->user);

		if (!is_null($logo_url)) {
			if (config('app.APP_ENV') == 'local') {
				$this->Image('https://img.freepik.com/vector-gratis/fondo-plantilla-logo_1390-55.jpg', $logo_x, $this->x_incial, $logo_w, $logo_h);
			} else {
				$this->Image($logo_url, $logo_x, $this->x_incial, $logo_w, $logo_h);
			}
			$this->y = $this->x_incial + $logo_h + 3;
		} else {
			$this->y = $this->x_incial;
		}

		$this->SetFont('Arial', 'B', 13);
		$this->x = $this->x_incial;
		$this->MultiCell($this->cell_ancho, 6, $this->user->company_name, $this->b, 'C', 0);

		$domicilio = null;
		if (
			$this->afip_ticket
			&& !is_null($this->afip_ticket->afip_information)
		) {
			$domicilio = $this->afip_ticket->afip_information->domicilio_comercial;
		} else {
			$punto_venta = AfipInformation::where('user_id', $this->user->id)
										->first();

			if ($punto_venta) {
				$domicilio = $punto_venta->domicilio_comercial;
			}
		}

		$this->SetFont('Arial', '', 9);
		if ($domicilio) {
			$this->x = $this->x_incial;
			$this->MultiCell($this->cell_ancho, 5, $domicilio, $this->b, 'C', 0);
		}

		$phone = $this->user->phone;
		if (
			$this->sale->address
			&& $this->sale->address->phone
		) {
			$phone = $this->sale->address->phone;
		}

		$this->x = $this->x_incial;
		$this->SetFont('Arial', '', 9);
		$this->Cell($this->cell_ancho, 5, 'Tel: '.$phone, $this->b, 1, 'C');

		$this->y += 2;
		$this->dividerLine();
		$this->y += 2;
	}

	/**
	 * Calcula el alto (en mm) que va a ocupar el logo, manteniendo su proporcion real.
	 * Usa getimagesize() sobre la imagen resuelta; si falla (URL no accesible, formato
	 * invalido, etc.) cae a un fallback cuadrado para no romper ni el render ni el
	 * calculo de altura del PDF (getPdfHeight).
	 * @param float $logo_w ancho en mm que va a ocupar el logo
	 * @return float alto estimado del logo en mm
	 */
	function getLogoHeight($logo_w) {
		// Fallback por default: logo cuadrado, igual que el comportamiento historico
		$logo_h = $logo_w;

		$logo_url = AfipPdfHelper::resolve_logo_url($this->sale->address, $this->user);

		if (!is_null($logo_url) && config('app.APP_ENV') != 'local') {
			// @ para no romper el render si la imagen remota no esta disponible
			$dim = @getimagesize($logo_url);

			if ($dim && !empty($dim[0]) && !empty($dim[1])) {
				$logo_h = $logo_w * $dim[1] / $dim[0];
			}
		}

		return $logo_h;
	}

	/**
	 * Linea fina de separacion entre secciones del ticket (header, cliente, items),
	 * usando el mismo ancho util que el resto del contenido.
	 * @return void
	 */
	function dividerLine() {
		$this->SetLineWidth(.2);
		$this->SetDrawColor(200, 200, 200);
		$this->Line($this->x_incial, $this->y, $this->x_incial + $this->cell_ancho, $this->y);
		$this->SetDrawColor(0, 0, 0);
	}

	function items() {
		$this->x = $this->x_incial;
		$this->y += 2;

		$ancho_description = 50 * $this->cell_ancho / 100; 

		$ancho_price = $this->cell_ancho - $ancho_description; 
		
		if ($this->ancho > 60) {

			$ancho_price = $ancho_price / 2;
		}

		// Fila de encabezado de columnas (Producto / Precio / Total), alineada con los anchos y x reales de los items
		$this->itemsHeader($ancho_description, $ancho_price);

		foreach ($this->sale->combos as $combo) {
			$this->SetFont('Arial', '', 9);

			$y_1 = $this->y;
			$this->MultiCell($ancho_description, $this->line_height, $combo->name.' ('.$combo->pivot->amount.')', 'LTB', 'L', 0);
			$y_2 = $this->y;
			$this->x = $ancho_description + 2;
			$this->y = $y_1;
			
			$this->SetFont('Arial', 'B', 9);
			$this->Cell($ancho_price, $y_2 - $y_1, '$'.Numbers::Price($combo->pivot->price * $combo->pivot->amount), 'RTB', 0, 'R');

			$this->y = $y_2;
			
			$this->comboArticles($combo);
			$this->x = $this->x_incial;
		}

		foreach ($this->sale->articles as $article) {
			$this->SetFont('Arial', '', $this->name_font_size);
			$y_1 = $this->y;
			$this->MultiCell($ancho_description, $this->line_height, GeneralHelper::article_name($article)." ({$article->pivot->amount})", 'BT', 'L', 0);
			$y_2 = $this->y;

			$this->x = $ancho_description + 2;
			$this->y = $y_1;

			$this->SetFont('Arial', 'B', $this->price_font_size);

			if ($this->ancho > 60) {


			$total_item = $article->pivot->price;

			if ($article->pivot->discount) {
				$total_item -= $total_item * (float)$article->pivot->discount / 100; 
			}

				$this->Cell($ancho_price, $y_2 - $y_1, '$'.Numbers::Price($total_item), 'BT', 0, 'R');
			}

			$this->Cell($ancho_price, $y_2 - $y_1, $this->totalItem($article), 'BT', 0, 'R');
			
			$this->x = $this->x_incial;
			$this->y = $y_2;
		}

		foreach ($this->sale->promocion_vinotecas as $promo) {
			$this->SetFont('Arial', '', $this->name_font_size);
			$y_1 = $this->y;
			$this->MultiCell($ancho_description, $this->line_height, $promo->name." ({$promo->pivot->amount})", 'BT', 'L', 0);
			$y_2 = $this->y;

			$this->x = $ancho_description + 2;
			$this->y = $y_1;

			$this->SetFont('Arial', 'B', $this->price_font_size);

			if ($this->ancho > 60) {

				$this->Cell($ancho_price, $y_2 - $y_1, '$'.Numbers::Price($promo->pivot->price), 'BT', 0, 'R');
			}

			$this->Cell($ancho_price, $y_2 - $y_1, $this->totalItem($promo), 'BT', 0, 'R');
			
			$this->x = $this->x_incial;
			$this->y = $y_2;
		}

		foreach ($this->sale->services as $service) {
			$this->SetFont('Arial', '', $this->name_font_size);
			$y_1 = $this->y;
			$this->MultiCell($ancho_description, $this->line_height, $service->name." ({$service->pivot->amount})", 'BT', 'L', 0);
			$y_2 = $this->y;

			$this->x = $ancho_description + 2;
			$this->y = $y_1;

			$this->SetFont('Arial', 'B', $this->price_font_size);

			if ($this->ancho > 60) {

				// Precio unitario del servicio; con la opción prendida sale con el descuento del propio renglón (el Total ya lo resta).
				$service_unit_price = $service->pivot->price;
				if ($this->line_discount_in_unit_price) {
					$service_unit_price = LineDiscountUnitPriceHelper::apply($service_unit_price, $service->pivot->discount ?? null);
				}
				$this->Cell($ancho_price, $y_2 - $y_1, '$'.Numbers::Price($service_unit_price), 'BT', 0, 'R');
			}

			$this->Cell($ancho_price, $y_2 - $y_1, $this->totalItem($service), 'BT', 0, 'R');
			
			$this->x = $this->x_incial;
			$this->y = $y_2;
		}
	}

	/**
	 * Dibuja la fila de encabezado de columnas (Producto / Precio / Total, o Producto / Total en tickets angostos)
	 * usando exactamente los mismos anchos y posiciones x que las filas de items, para que queden alineadas.
	 * @param float $ancho_description ancho de la columna "Producto"
	 * @param float $ancho_price ancho de cada columna de precio ("Precio" y/o "Total")
	 * @return void
	 */
	function itemsHeader($ancho_description, $ancho_price) {
		// Tamaño de fuente del encabezado: el de precio, pero acotado a 9 para que no compita visualmente con los items
		$this->SetFont('Arial', 'B', min($this->price_font_size, 9));
		// Fondo gris claro + borde arriba y abajo, a modo de banda de encabezado
		$this->SetFillColor(235, 235, 235);

		$this->x = $this->x_incial;
		$this->Cell($ancho_description, $this->line_height, 'Producto', 'TB', 0, 'L', 1);

		// Forzar posicionamiento absoluto de x antes de las celdas de precio/total, igual que hacen
		// los 3 loops de items() (articles, promocion_vinotecas, services), para que el encabezado
		// quede alineado con los valores y no dependa del avance natural de celdas de FPDF
		$this->x = $ancho_description + 2;

		if ($this->ancho > 60) {
			$this->Cell($ancho_price, $this->line_height, 'Precio', 'TB', 0, 'R', 1);
		}

		$this->Cell($ancho_price, $this->line_height, 'Total', 'TB', 1, 'R', 1);

		// Restaurar color de relleno y texto normal para que no afecte al resto del render
		$this->SetFillColor(255, 255, 255);
		$this->SetTextColor(0, 0, 0);
		$this->x = $this->x_incial;
	}

	function totalItem($item) {
		$total = $item->pivot->price * $item->pivot->amount;

		if ($item->pivot->discount) {
			$total -= $total * (float)$item->pivot->discount / 100; 
		}

		return '$'.Numbers::Price($total);
	}

	function comboArticles($combo) {
		$this->SetFont('Arial', '', 9);

		foreach ($combo->articles as $article) {
			$this->x = 6;
			$this->MultiCell(50, $this->line_height, GeneralHelper::article_name($article).' ('.$article->pivot->amount.')', 'LR', 'L', 0);
		}
	}

	/*
	 * El canje de puntos entra en esta condicion junto con los descuentos y los recargos: es
	 * otra cosa que separa el sub total del total, y sin este renglon el ticket arrancaria
	 * directo en "Canje 500 pts $116.000" sin decir nunca de cuanto se partia.
	 *
	 * El total forzado entra por lo mismo (mision forzar-total-por-monto, 17/9/2026), y es el caso
	 * en el que MAS hace falta: una venta forzada puede no tener ningun otro descuento —es
	 * justamente el caso de uso, redondear $4.012 a $4.000 para no dar cambio—, asi que sin esta
	 * condicion el ticket empezaria directo en "Ajuste -$12,00 $4.000" sin decir nunca que se
	 * partia de $4.012.
	 */
	function total_sin_des_rec() {
		if (
			(
				count($this->sale->discounts) >= 1
				&& !$this->sale->aplicar_descuentos_directo_a_items
			)
			|| count($this->sale->surchages) >= 1
			|| PuntosComprobanteHelper::tiene_canje($this->sale)
			|| SaleHelper::get_forzar_total_monto($this->sale) != 0
		) {
		    $this->x = $this->x_incial;
		    $this->SetFont('Arial', 'B', 10);
			$this->Cell($this->cell_ancho, 7, 'Total $'.Numbers::price($this->total_sale), 'B', 1, 'R');
		}
	}

	/*
	 * 🔴 Con `aplicar_descuentos_directo_a_items` el descuento YA ESTA adentro del precio de cada
	 * renglon (mision descuentos-aplicar-al-precio-del-articulo, 8/10/2026), y `$this->total_sale`
	 * arranca de `sales.sub_total`, que es la suma de esos precios. Restarlo aca imprimiria una linea
	 * "Desc 10%" con un importe por debajo del total real, y el cierre ("Total sin descuentos" contra
	 * "TOTAL") dejaria de cuadrar. Por eso no se imprime ni se resta.
	 *
	 * ⚠️ Los recargos de este ticket NO tienen la guarda equivalente: es el hallazgo 2 abierto de la
	 * mision del 28/9/2026 (`surchages()` mas abajo no mira `aplicar_recargos_directo_a_items`) y esta
	 * mision no lo arregla.
	 */
	function discounts() {
	    if ($this->sale->aplicar_descuentos_directo_a_items) {
			return;
	    }

	    $this->SetFont('Arial', 'B', 10);
	    foreach ($this->sale->discounts as $discount) {
	    	$this->x = $this->x_incial;
	    	$this->total_sale -= $this->total_sale * (float)$discount->pivot->percentage / 100;
			$this->Cell($this->cell_ancho / 2, 7, 'Desc '. $discount->pivot->percentage.'%', 'B', 0, 'L');
			$this->Cell($this->cell_ancho / 2, 7, '$'.Numbers::price($this->total_sale), 'B', 1, 'R');
	    }
	}

	function payment_method_discounts() {
	    $this->SetFont('Arial', 'B', 10);
	    foreach ($this->sale->current_acount_payment_methods as $payment_method) {
	    	if (!is_null($payment_method->pivot->discount_amount)) {
		    	$this->x = $this->x_incial;
		    	$this->total_sale -= (float)$payment_method->pivot->discount_amount;
				$this->Cell($this->cell_ancho / 2, 7, 'Desc $'. Numbers::price($payment_method->pivot->discount_amount).' '.substr($payment_method->name, 0, 3), 'B', 0, 'L');
				$this->Cell($this->cell_ancho / 2, 7, '$'.Numbers::price($this->total_sale), 'B', 1, 'R');
	    	}
	    }
	}

	/**
	 * El renglon del canje de puntos, con el mismo formato que los descuentos por medio de pago.
	 *
	 * 🔴 Resta de $this->total_sale igual que payment_method_discounts(), y eso es lo que hace
	 * que el ticket CIERRE: total() compara $this->sale->total contra $this->total_sale para
	 * decidir si imprime "Total sin descuentos". Sin esta resta, una venta con canje imprimia
	 * un "Total sin descuentos: $121.000" y abajo un "TOTAL: $116.000" con $5.000 de diferencia
	 * que el papel no explicaba por ningun lado.
	 *
	 * @return void
	 */
	function canje_de_puntos() {

		$texto = PuntosComprobanteHelper::renglon_descuento_corto($this->sale);

		if (is_null($texto)) {
			return;
		}

		$this->total_sale -= PuntosComprobanteHelper::descuento_del_canje($this->sale);

		$this->SetFont('Arial', 'B', 10);
		$this->x = $this->x_incial;
		$this->Cell($this->cell_ancho / 2, 7, $texto, 'B', 0, 'L');
		$this->Cell($this->cell_ancho / 2, 7, '$'.Numbers::price($this->total_sale), 'B', 1, 'R');
	}

	/**
	 * El renglon del ajuste del total forzado (mision forzar-total-por-monto, 17/9/2026), con el
	 * mismo formato que el canje y que los descuentos por medio de pago.
	 *
	 * ─────────────────────────────────────────────────────────────────────────────
	 *  🔴 LA SUMA A $this->total_sale ES LO QUE HACE QUE EL TICKET CIERRE
	 * ─────────────────────────────────────────────────────────────────────────────
	 *
	 *  Es el mismo mecanismo que documenta `canje_de_puntos()` aca arriba, y se rompe igual si se
	 *  saca: `total()` compara `$this->sale->total` contra `$this->total_sale` para decidir si
	 *  imprime "Total sin descuentos". Sin esta linea, una venta forzada imprimia un
	 *  "Total sin descuentos: $4.012" y abajo un "TOTAL: $4.000" con $12 de diferencia que el
	 *  papel no explicaba por ningun lado. Con ella, el ticket muestra el desglose entero
	 *  —"Total $4.012" / "Ajuste -$12,00 $4.000" / "TOTAL $4.000"— que es lo que decidio Lucas:
	 *  el desglose, no el silencio.
	 *
	 *  ⚠️ Y ESTE ES **EL** COMPROBANTE DEL CASO DE USO. Redondear para no dar cambio es una venta
	 *  de mostrador, y de mostrador sale ticket de 80mm, no A4. Que el desglose estuviera en
	 *  `NewSalePdf` y no aca dejaba el arreglo justo afuera del papel que el cliente se lleva.
	 *
	 * ⚠️ Se SUMA y no se resta, a diferencia del canje: `forzar_total_monto` viene CON SIGNO
	 * (negativo = descuento, positivo = recargo), mientras que el canje siempre es un numero
	 * positivo que se descuenta. Restarlo daria un recargo cada vez que el vendedor baja el total.
	 *
	 * @return void
	 */
	function total_forzado() {

		/** Monto con signo. 0 = la venta no se forzo. */
		$monto = SaleHelper::get_forzar_total_monto($this->sale);

		if ($monto == 0) {
			return;
		}

		$this->total_sale += $monto;

		/*
		 * "Ajuste" y el monto con su signo adelante, en vez de Menos/Mas: en 80mm la celda
		 * izquierda es la mitad del ancho del ticket y no entra una palabra mas.
		 */
		$texto = 'Ajuste '.($monto < 0 ? '-' : '+').'$'.Numbers::price(abs($monto));

		$this->SetFont('Arial', 'B', 10);
		$this->x = $this->x_incial;
		$this->Cell($this->cell_ancho / 2, 7, $texto, 'B', 0, 'L');
		$this->Cell($this->cell_ancho / 2, 7, '$'.Numbers::price($this->total_sale), 'B', 1, 'R');
	}

	/**
	 * Línea informativa con el descuento automático por medio de pago ("Incluye descuento por pago en
	 * Efectivo (5%): $5,00"), debajo del TOTAL. Sólo se imprime si el negocio activó la opción. No
	 * resta nada: el descuento ya está adentro del total.
	 *
	 * @return void
	 */
	function descuento_automatico_informativo() {

		$textos = $this->get_descuento_automatico_textos();

		if (!count($textos)) {
			return;
		}

		$this->y += 2;
		$this->SetFont('Arial', '', 9);

		foreach ($textos as $texto) {
			$this->x = $this->x_incial;
			$this->MultiCell($this->cell_ancho, 4, $texto, 0, 'L', 0);
		}
	}

	/**
	 * Los textos del descuento automático informativo ([] si la opción está apagada). Los usan el
	 * pie y getPdfHeight(), que reserva el alto antes de dibujar.
	 *
	 * @return array
	 */
	function get_descuento_automatico_textos() {

		return DescuentoAutomaticoDelTicketHelper::textos($this->sale, $this->user);
	}

	/**
	 * Los puntos que el cliente sumo con esta compra y los que tiene acumulados.
	 *
	 * Va DESPUES de la banda del total: es informacion para el cliente, no un renglon de la
	 * cuenta. El texto lo decide PuntosComprobanteHelper, que es el que sabe que en una venta
	 * de cuenta corriente todavia impaga los puntos no existen y no se pueden prometer.
	 *
	 * @return void
	 */
	function puntos_del_cliente() {

		$renglones = $this->get_puntos_renglones();

		if (!count($renglones)) {
			return;
		}

		$this->y += 2;
		$this->SetFont('Arial', '', 9);

		foreach ($renglones as $renglon) {
			$this->x = $this->x_incial;
			$this->MultiCell($this->cell_ancho, 4, $renglon, 0, 'C', 0);
		}
	}

	/**
	 * Los renglones de puntos, calculados una sola vez: getPdfHeight() los necesita para
	 * reservar el alto del ticket ANTES de dibujar, y detras hay dos consultas.
	 *
	 * @return array
	 */
	function get_puntos_renglones() {

		if (is_null($this->puntos_renglones)) {
			/*
			 * $this->user viene de UserHelper::getFullModel() (el comercio de la sesion). El
			 * helper lo acepta solo si coincide con sales.user_id; si no, resuelve por la venta.
			 */
			$this->puntos_renglones = PuntosComprobanteHelper::renglones_puntos($this->sale, $this->user);
		}

		return $this->puntos_renglones;
	}

	function surchages() {
	    $this->SetFont('Arial', 'B', 10);
	    foreach ($this->sale->surchages as $surchage) {
	    	$this->total_sale += $this->total_sale * (float)$surchage->pivot->percentage / 100;
	    	
	    	$this->x = $this->x_incial;
			$this->Cell($this->cell_ancho / 2, 7, 'Rec '. $surchage->pivot->percentage.'%', 'B', 0, 'L');
			$this->Cell($this->cell_ancho / 2, 7, '$'.Numbers::price($this->total_sale), 'B', 1, 'R');
	    }
	}

	function total() {
		$total_sale = $this->total_sale;

		if (!is_null($this->sale->total)) {

			$total_sale = $this->sale->total;
		}

		if (!is_null($this->sale->total) && (int)$this->sale->total != (int)$this->total_sale) {

			$this->SetFont('Arial', '', 9);
		    $this->x = $this->x_incial;
			$this->Cell($this->cell_ancho, 6, 'Total sin descuentos: $'. Numbers::price($this->total_sale), 0, 1, 'R');
		}

		$this->iva_discriminado();

		$this->y += 2;

		// Banda destacada para el total final, en el mismo lenguaje visual que "Tipo comprobante"
		$this->SetFillColor(0, 0, 0);
		$this->SetTextColor(255, 255, 255);
		$this->SetFont('Arial', 'B', 14);
	    $this->x = $this->x_incial;
		$this->Cell($this->cell_ancho, 10, 'TOTAL: $'. Numbers::price($total_sale), $this->b, 0, 'C', 1);
		$this->SetTextColor(0, 0, 0);
		$this->y += 10;
	}

	function iva_discriminado() {

		if (!is_null($this->afip_ticket)) {

			$this->SetFont('Arial', '', 10);

			$this->y += 5;
        	
        	$afip_helper = new AfipHelper($this->afip_ticket);

			// El `true` es el modo tolerante: esto es una REIMPRESION de un comprobante ya
			// autorizado. Una alicuota vieja que ARCA no reconoce se loguea y no genera renglon,
			// pero el ticket sale. La emision llama sin parametro y sigue cortando.
			$importes = $this->sale->is_consolidacion_facturacion
				? AfipImportesResolver::resolve($this->afip_ticket, $afip_helper)
				: $afip_helper->getImportes(true);

		    $this->x = $this->x_incial;
			$this->Cell(60, 5, 'Imp Neto Gravado: $'.Numbers::price($importes['gravado']), 0, 1, 'L');

			// 🔴 Se imprime la ETIQUETA, no la clave del bucket: la clave '10' vale 10,5 %.
			foreach (AfipImportesResolver::renglones_de_iva($importes) as $renglon) {
	    		$this->x = $this->x_incial;
				$this->Cell(40, 5, 'IVA '.$renglon['etiqueta'].'%: $'.Numbers::price($renglon['importe']), 0, 1, 'L');
			}
			$this->y += 5;
		}
	}

	function qr() {
		if (!is_null($this->afip_ticket)) {
			$pdf = new AfipQrPdf($this, $this->afip_ticket, true);
			$pdf->printQr();
		}
	}

	function ticket_description() {

		if (!is_null($this->user->sale_ticket_description)) {
		    $this->x = $this->x_incial;
		    $this->y += 2;
		    $this->SetFont('Arial', '', 10);

			$this->MultiCell($this->cell_ancho, 5, $this->user->sale_ticket_description, 0, 'L');
		}
	}

	function num() {
		if (is_null($this->afip_ticket)) {
		    $this->x = $this->x_incial;
		    $this->SetFont('Arial', '', 9);
			$this->Cell($this->cell_ancho, 5, 'Venta N° '.$this->sale->num, $this->b, 0, 'L');
			$this->y += 5;
		}
	}

	function date() {
		$date = date_format($this->sale->created_at, 'd/m/Y H:i');

		if ($this->afip_ticket) {
			$date = date_format($this->afip_ticket->created_at, 'd/m/Y H:i');
		}

	    $this->x = $this->x_incial;
	    $this->SetFont('Arial', '', 9);
		$this->Cell($this->cell_ancho, 5, $date, $this->b, 0, 'L');
		$this->y += 5;
	}
	
	function address() {
		if (!is_null($this->sale->address)) {
			$address = $this->sale->address->street.' '.$this->sale->address->street_number;
		    $this->x = $this->x_incial;
		    $this->SetFont('Arial', '', 9);
			$this->Cell($this->cell_ancho, 5, $address, $this->b, 1, 'L');
		}
	}

	function comerciocityInfo() {
	    $this->y = 290;
	    $this->x = 5;
	    $this->SetFont('Arial', '', 10);
		$this->Cell(200, 5, 'Comprobante creado con el sistema de control de stock ComercioCity - comerciocity.com', $this->b, 0, 'C');
	}

	function getHeight($item, $maximo_letas) {
    	$lines = 1;
    	$letras = strlen($item->name);
    	while ($letras > $maximo_letas) {
    		$lines++;
    		$letras -= $maximo_letas;
    	}
    	return $this->line_height * $lines;
	}

	function getPdfHeight() {
		$height = 120;
		if (!is_null($this->afip_ticket)) {
			$height += 120;

			// Leyenda ISIB CABA debajo del CAE (0 si este comprobante no la lleva).
			$height += $this->leyenda_isib_caba_alto();
		}

		// El logo ocupa toda la primera fila (60% del ancho, centrado) y la info del negocio
		// va debajo: hay que reservar el alto del logo + un margen extra para esa info (~20mm)
		$height += $this->getLogoHeight($this->cell_ancho * 0.6) + 20;

		foreach ($this->sale->combos as $combo) {
			$height += $this->getHeight($combo, 20);
			foreach ($combo->articles as $article) {
				$height += $this->getHeight($article, 20);
			}
		}
		foreach ($this->sale->articles as $article) {
			// Se escala el aporte por linea segun la fuente configurada del nombre, para no cortar
			// contenido cuando el usuario sube el tamaño por encima del default historico (12)
			$height += $this->getHeight($article, 8) * ($this->name_font_size / 12);
		}

		if ($this->sale->observations) {
			$renglones = strlen($this->sale->observations) / 20;
			if ($renglones < 1) {
				$renglones = 1;
			}
			$height += $renglones * 5;
		}

		/*
		 * El ticket es un rollo continuo: el alto se calcula ANTES de dibujar y lo que no se
		 * reserve aca queda cortado. El canje suma dos renglones de 7mm (el "Total" del sub
		 * total, que sin canje no se imprimia, mas el renglon del canje).
		 */
		if (PuntosComprobanteHelper::tiene_canje($this->sale)) {
			$height += 14;
		}

		/*
		 * El total forzado suma los mismos dos renglones de 7mm que el canje: el "Total" del sub
		 * total (que sin forzado ni descuentos no se imprimiria) mas el renglon del ajuste.
		 *
		 * ⚠️ Se reserva aunque la venta TAMBIEN tenga descuentos, o sea que en ese caso se reserva
		 * de mas —el renglon del sub total ya estaba contado—. Es a proposito y es el mismo
		 * criterio que el canje de aca arriba: en un rollo continuo, reservar de mas deja un
		 * espacio en blanco al pie y reservar de menos CORTA el comprobante. Entre las dos, la
		 * unica que se puede ver en el papel del cliente es la segunda.
		 */
		if (SaleHelper::get_forzar_total_monto($this->sale) != 0) {
			$height += 14;
		}

		/*
		 * Los informativos de puntos son MultiCell de 4mm, y en un ticket angosto un renglon
		 * puede partirse en dos: se reservan 8mm por renglon para no cortar el ultimo.
		 */
		$height += count($this->get_puntos_renglones()) * 8;

		// La línea informativa del descuento automático: 8mm por renglón (puede partirse en dos).
		$height += count($this->get_descuento_automatico_textos()) * 8;

		return $height;
	}

}
