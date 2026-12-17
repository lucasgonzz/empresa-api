<?php

namespace App\Http\Controllers\Pdf;

use App\Http\Controllers\CommonLaravel\Helpers\GeneralHelper;
use App\Http\Controllers\CommonLaravel\Helpers\StringHelper;
use App\Http\Controllers\Helpers\Afip\InvoiceRecipientHelper;
use App\Http\Controllers\Helpers\AfipHelper;
use App\Http\Controllers\Helpers\ArticleHelper;
use App\Http\Controllers\Helpers\GeneralHelper as GH;
use App\Http\Controllers\Helpers\Numbers;
use App\Http\Controllers\Helpers\PdfDocument\LineDiscountUnitPriceHelper;
use App\Http\Controllers\Helpers\PdfArticleHelper;
use App\Http\Controllers\Helpers\PdfPrintArticles;
use App\Http\Controllers\Helpers\SaleHelper;
use App\Http\Controllers\Helpers\UserHelper;
use App\Http\Controllers\Pdf\Afip\AfipPdfHelper;
use App\Http\Controllers\Helpers\sale\SalePdfHelper;
use App\Http\Controllers\Pdf\Afip\TicketInfoHelper;
use App\Http\Controllers\Pdf\AfipQrPdf;
use App\Http\Controllers\Pdf\Puntos\PuntosComprobanteHelper;
use App\Models\Article;
use App\Models\Client;
use App\Models\Impression;
use App\Models\Sale;
use App\Services\PdfColumnService;
use fpdf;
/*
 * `require_once` y no `require` pelado: mismo motivo, con el detalle completo, que el de
 * `SaleTicketPdf.php`. Con `require` pelado dos clases de PDF no pueden convivir en un mismo
 * proceso — la segunda corta con "Cannot declare class FPDF, because the name is already in use".
 */
require_once(__DIR__.'/../CommonLaravel/fpdf/fpdf.php');

// Este se usa para las ventas
class SaleAfipTicketPdf extends fpdf {

	/** @var bool Opción del negocio (misión soporte-t205-m77): con perfil de columnas, la columna Precio sale con el descuento del renglón. Se calcula una vez por PDF. */
	private $line_discount_in_unit_price = false;

	/** $emitir = false: arma el PDF sin emitirlo (lo emite quien llama, con nombre sugerido; ticket 205). */
	function __construct($afip_ticket, $pdf_column_profile_id = null, $emitir = true) {
		parent::__construct();
		$this->SetAutoPageBreak(true, 1);
		$this->afip_ticket = $afip_ticket;
		$this->sale = $afip_ticket->sale;
		/* Precarga marca/categoria/subcategoria/proveedor para las columnas de relacion del perfil. */
		PdfColumnService::eager_load_sale_article_relations($this->sale);
		$this->client = $this->sale->client;
		$this->borders = 'B';
        $this->printing_duplicate = false;
        $this->user = $this->sale->user;
        // Opción del negocio: precio unitario con el descuento del renglón (una vez por PDF; sólo la usa la rama con perfil).
        $this->line_discount_in_unit_price = LineDiscountUnitPriceHelper::enabled_for_user($this->sale->user_id);
        /**
         * Helper compartido para lógica fiscal AFIP reutilizable entre PDFs.
         */
        $this->ticket_info_helper = new TicketInfoHelper($this->afip_ticket, $this->sale, $this->user);
        $this->afip_helper = $this->ticket_info_helper->afip_helper();
		$this->pdf_column_profile = PdfColumnService::get_profile_for_print(
			$this->user->id,
			'sale',
			$pdf_column_profile_id,
			true
		);

		$widths = [];
		$widths['codigo'] = 23;
		$widths['producto'] = 66;

		if (UserHelper::hasExtencion('article_variants')) {
			$widths['producto'] = 51;
			$widths['variante'] = 15;
		}

		$widths['cantidad'] = 17;
		$widths['bonif'] = 15;

		if ($this->afip_ticket->cbte_letra != 'E') {
			$widths['iva'] = 14;
			$widths['subtotal_con_iva'] = 25;
			$widths['subtotal_final'] = 45;

			$widths['precio_unitario'] = 20;
			$widths['subtotal'] = 20;
		} else {

			$widths['precio_unitario'] = 40;
			$widths['subtotal'] = 39;

		}


		$this->widths = $widths;

		if ($this->pdf_column_profile && is_array($this->pdf_column_profile->columns)) {
			$total_width = collect($this->pdf_column_profile->columns)
				->filter(function ($column) {
					return !empty($column['visible']);
				})
				->sum(function ($column) {
					return (int) ($column['width'] ?? 0);
				});
			if ($total_width > 0) {
				$this->margins = (210 - $total_width) / 2;
			}
		}

		// Se setean los magenes
		$this->margins = (210 - array_sum($widths)) / 2;

        $this->articulos_por_pagina = 14;

        $this->articulos_en_esta_pagina = 0;
        $this->suma_costos_pagina = 0;
        $this->suma_precios_pagina = 0;
        
        $this->articulos_en_esta_venta = 0;

        $this->cantidad_articulos_de_esta_venta = 0;

		$this->num_page = 0;
		$this->Y = 220;
		// Lo lee printSales() justo antes de emitir (ticket 205).
		$this->emitir_al_terminar = $emitir;
		$this->printSales();
	}

	function printSales() {
		$user = Auth()->user();
    	$this->AddPage();
        $this->__Header();

		$this->cantidad_articulos_de_esta_venta = count($this->sale->articles) + count($this->sale->promocion_vinotecas) + count($this->sale->combos) + count($this->sale->services);

		$this->setTotalPaginas();


        foreach ($this->sale->articles as $article) {
            if (
            	$this->articulos_en_esta_pagina < $this->articulos_por_pagina 
            	&& $this->articulos_en_esta_venta < $this->cantidad_articulos_de_esta_venta) {
            	$this->addArticle($article);
            } else {
                $this->num_page++;
				$this->printPieDePagina();
    			// $this->Y = 220;
                if ($this->articulos_en_esta_venta < $this->cantidad_articulos_de_esta_venta) {
                    $this->resetPage();
                	$this->AddPage();
                	$this->__Header();
            		$this->addArticle($article);
                }
            }	 
        }	


        foreach ($this->sale->services as $service) {
            if (
            	$this->articulos_en_esta_pagina < $this->articulos_por_pagina 
            	&& $this->articulos_en_esta_venta < $this->cantidad_articulos_de_esta_venta) {
            	$this->addArticle($service);
            } else {
                $this->num_page++;
				$this->printPieDePagina();
    			// $this->Y = 220;
                if ($this->articulos_en_esta_venta < $this->cantidad_articulos_de_esta_venta) {
                    $this->resetPage();
                	$this->AddPage();
                	$this->__Header();
            		$this->addArticle($service);
                }
            }	 
        }	


        foreach ($this->sale->combos as $combo) {
            if (
            	$this->articulos_en_esta_pagina < $this->articulos_por_pagina 
            	&& $this->articulos_en_esta_venta < $this->cantidad_articulos_de_esta_venta) {
            	$this->addArticle($combo);
            } else {
                $this->num_page++;
				$this->printPieDePagina();
    			// $this->Y = 220;
                if ($this->articulos_en_esta_venta < $this->cantidad_articulos_de_esta_venta) {
                    $this->resetPage();
                	$this->AddPage();
                	$this->__Header();
            		$this->addArticle($combo);
                }
            }	 
        }	

        foreach ($this->sale->promocion_vinotecas as $promo) {
            if (
            	$this->articulos_en_esta_pagina < $this->articulos_por_pagina 
            	&& $this->articulos_en_esta_venta < $this->cantidad_articulos_de_esta_venta) {
            	$this->addArticle($promo);
            } else {
                $this->num_page++;
				$this->printPieDePagina();
    			// $this->Y = 220;
                if ($this->articulos_en_esta_venta < $this->cantidad_articulos_de_esta_venta) {
                    $this->resetPage();
                	$this->AddPage();
                	$this->__Header();
            		$this->addArticle($promo);
                }
            }	 
        }	

        $this->num_page++;
		$this->printPieDePagina();
        $this->reset();
		
        // if (!$this->printing_duplicate) {
        // 	$this->printing_duplicate = true;
        // 	$this->printSales();
        // } else {
	    //     $this->Output();
	    //     exit;
        // }

        if (! $this->emitir_al_terminar) {
            return;
        }

        $this->Output();
        exit;
	}

	function addArticle($article) {
		$this->sumarCostosYPrecios($article);
		$this->sumarCantidadDeArticulos();
        $this->printArticle($article);
	}

	function printPieDePagina() {
        // $this->printOtrosTibutos();
        $this->print_observations();

        $this->printDiscounts();
        $this->printPaymentMethodDiscounts();
        $this->printCanjeDePuntos();
        $this->printPuntosDelCliente();
        $this->printImportes();
        // $this->printLine();
        // $this->printPhone();
        $this->printQR();
        $this->printAfipData();
	}

	function print_observations() {
		
		if (!is_null($this->sale->observations)) {
			$this->SetFont('Arial', '', 14);
		    $this->y += 5;
		    $this->x = 5;

			$this->Cell(
				200, 
				7, 
				'Observaciones', 
				0, 
				1, 
				'L'
			);

		    $this->y += 2;
			$this->SetFont('Arial', '', 10);
		    $this->x = 5;
		    $this->MultiCell( 
				200, 
				5, 
				$this->sale->observations, 
		    	0, 
		    	'L', 
		    	false
		    );
		    $this->y += 2;
		}
	}

	function printPaymentMethodDiscounts() {
		foreach ($this->sale->current_acount_payment_methods as $payment_method) {
			if (!is_null($payment_method->pivot->discount_amount)) {

				$this->SetFont('Arial', 'I', 9);

				$this->x = 5;
				$text = 'Descuento '.$payment_method->name.' de $'.Numbers::price($payment_method->pivot->discount_amount);
				$this->Cell(100, 5, $text, 0, 1, 'L');

			}
		}
	}

	/**
	 * El renglon que explica el canje de puntos de esta venta.
	 *
	 * 🔴 VA ARRIBA DEL CUADRO DE IMPORTES DE AFIP, NO ADENTRO. El cuadro fiscal
	 * (TicketInfoHelper::print_iva_and_totals) muestra los importes que se le declararon a
	 * AFIP, donde neto gravado + IVA = Importe Total; agregarle un renglon de descuento lo
	 * dejaria sin cerrar y el comprobante dejaria de coincidir con lo que la AFIP tiene.
	 *
	 * En la factura el canje YA esta prorrateado en el precio de cada articulo
	 * (AfipItemCalculator::get_porcentaje_descuento_puntos()), asi que la columna Subtotal ya
	 * suma el neto y las cuentas cierran solas. Lo que faltaba era decir POR QUE los precios
	 * bajaron: sin este renglon el cliente ve una factura mas barata que la lista y no sabe
	 * que la diferencia son sus puntos. Por eso el texto aclara donde se aplico.
	 *
	 * @return void
	 */
	function printCanjeDePuntos() {

		$texto = PuntosComprobanteHelper::renglon_descuento($this->sale);

		if (is_null($texto)) {
			return;
		}

		$this->SetFont('Arial', 'I', 9);

		$this->x = 5;
		$this->Cell(200, 5, $texto.', aplicado en el precio de cada articulo', 0, 1, 'L');
	}

	/**
	 * Los puntos que el cliente sumo con esta compra y los que tiene acumulados.
	 *
	 * @return void
	 */
	function printPuntosDelCliente() {

		$renglones = PuntosComprobanteHelper::renglones_puntos($this->sale, $this->user);

		if (!count($renglones)) {
			return;
		}

		$this->SetFont('Arial', 'I', 9);

		foreach ($renglones as $renglon) {
			$this->x = 5;
			$this->Cell(200, 5, $renglon, 0, 1, 'L');
		}
	}

	function printOtrosTibutos() {
		// if (
		// 	$this->tipo_factura(1)
		// 	|| $this->tipo_factura(6)
		// ) {
			$this->setY(180);
			$this->setX(6);
			$this->SetFont('Arial', '', 9);
			$this->Cell(60, 5, 'Otros Tributos', 0, 0, 'L');
			$this->setX(6);
			// Header
			$this->y += 5;
			$this->Cell(60, 5, 'Descripción', 1, 0, 'L');
			$this->Cell(30, 5, 'Detalle', 1, 0, 'L');
			$this->Cell(15, 5, 'Alíc. %', 1, 0, 'C');
			$this->Cell(20, 5, 'Importe', 1, 0, 'R');
			// Body
			// 1
			$this->y += 5;
			$this->setX(6);
			$this->Cell(60, 5, 'Per./Ret. de Impuesto a las Ganancias', 0, 0, 'L');
			$this->setX(111);
			$this->Cell(20, 5, '0,00', 0, 0, 'R');
			// 2
			$this->y += 5;
			$this->setX(6);
			$this->Cell(60, 5, 'Per./Ret. de Iva', 0, 0, 'L');
			$this->setX(111);
			$this->Cell(20, 5, '0,00', 0, 0, 'R');
			// 3
			$this->y += 5;
			$this->setX(6);
			$this->Cell(60, 5, 'Per./Ret. Ingresos Brutos', 0, 0, 'L');
			$this->setX(111);
			$this->Cell(20, 5, '0,00', 0, 0, 'R');
			// 4
			$this->y += 5;
			$this->setX(6);
			$this->Cell(60, 5, 'Impuestos Internos', 0, 0, 'L');
			$this->setX(111);
			$this->Cell(20, 5, '0,00', 0, 0, 'R');
			// 5
			$this->y += 5;
			$this->setX(6);
			$this->Cell(60, 5, 'Impuestos Municipales', 0, 0, 'L');
			$this->setX(111);
			$this->Cell(20, 5, '0,00', 0, 0, 'R');
			// 6
			$this->y += 5;
			$this->setX(6);
			$this->Cell(60, 5, 'Importe Otros Tributos', 0, 0, 'L');
			$this->setX(111);
			$this->Cell(20, 5, '0,00', 0, 0, 'R');
		// }
	}

	/**
	 * El bloque "Total Original / Descuentos / Total final" de la factura A/B.
	 *
	 * ─────────────────────────────────────────────────────────────────────────────
	 *  🔴 ARREGLO DE `$sale` -> `$this->sale` (mision forzar-total-por-monto, 17/9/2026)
	 * ─────────────────────────────────────────────────────────────────────────────
	 *
	 *  Abajo habia un `Numbers::price($sale->sub_total, ...)` con una variable `$sale` QUE NO
	 *  EXISTE: este metodo no la recibe por parametro y no hay ninguna local. En PHP 7.4 eso no
	 *  corta nada —tira un notice y resuelve a null—, asi que el renglon "Total Original"
	 *  imprimia **$0,00** en TODA factura A/B de una venta con descuentos, desde siempre y sin que
	 *  nadie se enterara.
	 *
	 *  Es preexistente y entra en esta mision porque el total forzado lo pone en primer plano: un
	 *  forzado ES un descuento, asi que toda factura de una venta forzada cae en este `if` y
	 *  mostraria un "Total Original: $0,00" pegado al renglon del ajuste. No se puede entregar el
	 *  desglose que pidio Lucas con la linea de arriba en cero.
	 *
	 * ⚠️ Y LA CONDICION TAMBIEN MIRA EL FORZADO. Si no, en una venta forzada sin ningun otro
	 * descuento —que es el caso de uso: redondear $4.012 a $4.000— el bloque entero no se imprime
	 * y la factura no explica de donde sale el total.
	 *
	 * @return void
	 */
	function printDiscounts() {
		if (
			$this->saleHasDiscounts()
			|| $this->sale->descuento > 0
			|| SaleHelper::get_forzar_total_monto($this->sale) != 0
		) {
			$this->setX(5);
			$this->y += 3;
			$aclaracion = 'En la columna subtotal de cada articulo, se estan aplicando los descuentos de la venta';
			$this->Cell(200, 7, $aclaracion, 1, 1, 'C');
			$this->y += 2;
				
			// `$this->sale`, NO `$sale`: ver el bloque de arriba. La variable suelta no existia y
			// este renglon imprimia $0,00 en toda factura con descuentos.
			$total = Numbers::price($this->sale->sub_total, true, $this->sale->moneda_id);
			$this->x = 5;
			$this->SetFont('Arial', 'B', 12);
			$this->Cell(40, 7, 'Total Original: ', 1, 0, 'L');
			$this->Cell(60, 7, $total, 1, 1, 'L');
			
			$this->x = 5;
			$this->SetFont('Arial', 'B', 9);
			$this->Cell(30, 7, 'Descuentos', 1, 0, 'L');
			/*
				Con `aplicar_descuentos_directo_a_items` la venta tiene descuentos pero NO se listan
				(`saleHasDiscounts()` da false): ya estan adentro del precio de cada renglon.
			*/
			if ($this->saleHasDiscounts()) {
				foreach ($this->sale->discounts as $discount) {
					// $this->x += 20;
					$this->Cell(70, 7, $discount->name.' '.$discount->pivot->percentage.'%', 1, 1, 'L');
				}
			}

			if ($this->sale->descuento > 0) {
				$this->Cell(50, 7, $this->sale->descuento.'%', 1, 1, 'L');
			}

			/*
			 * El renglon del ajuste del total forzado, al lado de los otros descuentos y con el
			 * mismo formato. Sin el, una venta forzada sin ningun otro descuento imprimiria la
			 * etiqueta "Descuentos" sin una sola fila debajo, y un "Total Original: $4.012" y un
			 * "Total final: $4.000" con $12 de diferencia que el cuadro no explica. Ese hueco es
			 * justo lo que Lucas decidio que no pase.
			 */
			$monto_forzado = SaleHelper::get_forzar_total_monto($this->sale);

			if ($monto_forzado != 0) {
				$etiqueta = $monto_forzado < 0 ? 'Ajuste del total -$' : 'Ajuste del total +$';
				$this->Cell(70, 7, $etiqueta.Numbers::price(abs($monto_forzado)), 1, 1, 'L');
			}

			$total_final = Numbers::price($this->sale->total, true, $this->sale->moneda_id);
			$this->x = 5;
			$this->SetFont('Arial', 'B', 12);
			$this->Cell(40, 7, 'Total final: ', 1, 0, 'L');
			$this->Cell(60, 7, $total_final, 1, 1, 'L');

			$this->y += 5;
		}
	}

	function printImportes() {
		$this->y += 5;
		$this->ticket_info_helper->print_iva_and_totals($this, $this->sale);
	}

	function printLine() {
		$this->SetLineWidth(.4);
		// if ($this->afip_ticket->cbte_tipo == 1) {
			// Izquierda
			$this->Line(5,180,5,235);
			// Abajo
			$this->Line(5,235,205,235);
			// Derecha
			$this->Line(205,180,205,235);
			// Arriba
			$this->Line(5,180,205,180);
		// } else {
		// 	// Izquierda
		// 	$this->Line(5,220,5,235);
		// 	// Abajo
		// 	$this->Line(5,235,205,235);
		// 	// Derecha
		// 	$this->Line(205,220,205,235);
		// 	// Arriba
		// 	$this->Line(5,220,205,220);
		// }
	}

	function printPhone() {
		$this->y = 237;
		$this->x = 5;
		$this->Cell(200, 8, 'Telefono: '.Auth()->user()->phone, 1, 0, 'C');
	}

	function printAfipData() {
		$this->ticket_info_helper->print_fiscal_footer($this, $this->num_page);
	}

	function getCaeExpiredAt() {
		$date = $this->afip_ticket->cae_expired_at;
		return substr($date, 0, 11);
		return substr($date, 0, 4).'/'.substr($this->afip_ticket->cae_expired_at, 4, 2).'/'.substr($date, 6, 8);
	}

	function printQR() {
		$this->ticket_info_helper->print_qr_and_arca_footer($this);
	}

	function reset() {
		$this->num_page = 0;
		$this->articulos_en_esta_pagina = 0;
		$this->articulos_en_esta_venta = 0;

        // SaleHelper::getTotalCostSale($this->sale) = 0;
        // $this->suma_precios_venta = 0;
        $this->suma_costos_pagina = 0;
        $this->suma_precios_pagina = 0;
	}

	function resetPage() {
		$this->suma_costos_pagina = 0;
        $this->suma_precios_pagina = 0;
        $this->articulos_en_esta_pagina = 0;
	}

	function setTotalPaginas() {
		$count = 0;
		$this->total_pages = 1;
		for ($i=0; $i < $this->cantidad_articulos_de_esta_venta; $i++) { 
			$count++;
			if ($count > $this->articulos_por_pagina) {
				$this->total_pages++;
				$count = 0;
			}
		}
	}

	function printBorder() {
		$this->SetLineWidth(.6);
		$this->Y += 10;
		// $this->Line(5,190,5,230);
		// $this->Y += 5;
	}

	function printInfoPagina() {
		$this->SetY($this->Y);
        $this->SetX(5);
        $this->SetFont('Arial', '', 10);
		$this->SetLineWidth(.2);
        $this->Cell(100,5,'Página '.$this->num_page.' de '.$this->total_pages,'B',0,'L');
		$this->Y += 5;
		$this->printArticulosInfo();
	}

	function printArticulosInfo() {
        if ($this->articulos_en_esta_pagina == 1) {
        	$oracion = ' arículo en esta página';
        } else {
        	$oracion = ' arículos en esta página';
        }
        $this->Cell(100,5,$this->articulos_en_esta_pagina.$oracion,'B',0,'L');
	}

	function printPreciosCostosPagina() {
		if ($this->total_pages > 1) {
			$this->SetY($this->Y);
			$this->Y += 5;
	        $this->SetX(5);
	        $this->Cell(100,5,'Precios de esta página: $'.Numbers::price($this->suma_precios_pagina),'B',0,'L');
	        if ($this->for_commerce) {
		        // Ver la funcion price para hacerla global
	            $this->Cell(100,5,'Costos de esta página: $'.Numbers::price($this->suma_costos_pagina),'B',0,'L');
	        }
		}
	}

	function printPreciosCostosVenta() {
		$this->SetY($this->Y);
		$this->Y += 5;
        $this->SetX(5);
    	$this->Cell(100,5,'Precios de esta venta: $'.Numbers::price($this->sale->sub_total),'B',0,'L');
        if ($this->for_commerce) {
        	$this->Cell(100,5,'Costos de esta venta: $'.Numbers::price(SaleHelper::getTotalCostSale($this->sale)),'B',0,'L');
        } 
	}

	function printPreciosConDescuento() {
        if ($this->saleHasDiscounts()) {
			$this->SetY($this->Y);
	        $this->SetX(5);
	    	$this->Cell(100,5,'Precios venta con descuento: $'.Numbers::price($this->sale->total),'B',0,'L');

			if ($this->total_pages > 1) {
				$precio_con_descuento = SaleHelper::getTotalMenosDescuentos($this->sale, $this->suma_precios_pagina);
		 		$this->SetY($this->Y);
				// $this->Y += 5;
		    	$this->SetX(105);
		    	$this->Cell(100,5,'Precio página con descuento: $'.Numbers::price($precio_con_descuento),'B',0,'L');
			}
			$this->Y += 5;
        }
	}

	function printSpecialPrice() {
		if ($this->hasSaleSpecialPrice()) {
			// $discount = DiscountHelper::getTotalDiscountsPercentage($this->sale->discounts, true);
			$precio_con_descuento = SaleHelper::getTotalMenosDescuentos($this->sale, $this->suma_precios_pagina);
	 		$this->SetY($this->Y);
			$this->Y += 5;
	    	$this->SetX(5);
	    	$this->Cell(100,5,'Precio para '.$this->sale->special_price->name,'B',0,'L');
		}
	}

	function printSaleTypeSaleDiscounts() {
	 	$this->SetY($this->Y);
    	$this->SetX(5);
    	// if ($this->hasUserSaleTypes()) {
    	if (!is_null($this->sale->sale_type)) {
	    	$this->Cell(100,5,'Tipo venta: '.$this->sale->sale_type->name,'B',0,'L');
			$this->Y += 5;
    	}
    	$this->printSaleDiscounts();
	}

	function printSaleDiscounts() {
    	if ($this->saleHasDiscounts()) {
	 		$this->SetY($this->Y);
			$this->Y += 5;
			$y = 5;
	    	$this->SetX(105);
	    	$this->Cell(100,5,'Descuentos: ','L',0,'L');
	    	foreach ($this->sale->discounts as $discount) {
	 			$this->SetY($this->Y);
		    	$this->SetX(105);
	    		$this->Cell(100,5,$discount->name . ' ' . $discount->percentage . '%','LB',0,'L');
	    		$y += 5;
	    		$this->Y += 5;
	    	}
	    	$this->Y -= $y;
    	}
	}

	function hasUserSaleTypes() {
		return count(Auth()->user()->sale_types) >= 1;
	}

	/*
		¿Hay descuentos de venta para LISTAR en este comprobante? Con `aplicar_descuentos_directo_a_items`
		el descuento YA ESTA adentro del precio de cada renglon (mision
		descuentos-aplicar-al-precio-del-articulo, 8/10/2026) y no se lista: es lo que pide la opcion
		(que no aparezca discriminado). Los que llaman a esta funcion (el bloque "Descuentos", la linea
		de precio con descuento, el espaciado de comisiones) heredan la misma regla sin tocar nada mas.
	*/
	function saleHasDiscounts() {
		if (
			count($this->sale->discounts) >= 1
			&& !$this->sale->aplicar_descuentos_directo_a_items
		) {
			return true;
		}
		return false;
	}

	function printComisiones() {
		if ($this->for_commerce && $this->hasSaleCommissions()) {
			if ($this->saleHasDiscounts()) {
				$this->Y += 5;
			} 
	 		$this->SetY($this->Y);
	    	$this->SetX(5);
	    	$this->Cell(100,5,'Comisiones: ','B',0,'L');
	    	// $commissioners = $this->getCommission();
	    	// dd($commissioners);
	    	$commissions = $this->getCommissions();
	    	foreach ($commissions as $commission) {
				$this->Y += 5;
	 			$this->SetY($this->Y);
		    	$this->SetX(5);
		    	$this->Cell(25,5,$commission->commissioner->name . ' ' . $commission->percentage . '%' , 1,0,'L');
		    	$this->Cell(25,5, '$'.Numbers::price($commission->monto) , 1,0,'L');
	    	}
			$this->Y += 5;
 			$this->SetY($this->Y);
	    	$this->SetX(5);
		    	$this->Cell(50,5, 'Total: ','B',0,'L');
		    $this->Cell(50,5, '$'.$this->getTotalMenosComisiones() ,'B',0,'L');
		}
	}

	function hasSaleCommissions() {
		return count($this->sale->commissions) >= 1;
	}

	function hasSaleSpecialPrice() {
		return !is_null($this->sale->special_price_id);
	}

	function getCommissions() {
		$commissions = [];
		foreach ($this->sale->commissions as $commission) {
			if ($commission->page == $this->num_page) {
				$commissions[] = $commission;
			}
		}
		return $commissions;
	}

	function getTotalMenosComisiones() {
		$total = SaleHelper::getTotalMenosDescuentos($this->sale, $this->suma_precios_pagina);
		$commissions = $this->getCommissions();
		foreach ($commissions as $commission) {
			$total -= $commission->monto;
		}
		return Numbers::price($total);
	}

	function getCommission() {
		$commissioners = [];
		$discount = DiscountHelper::getTotalDiscountsPercentage($this->sale->discounts, true);
		$total = SaleHelper::getTotalMenosDescuentos($this->sale, $this->suma_precios_pagina);
		$seller = $this->getSellerFromCommissioners();
		if (!is_null($seller)) {
			if ($discount < 10) {
				$commission_seller = SaleHelper::getTotalMenosDescuentos($this->sale, $this->suma_precios_pagina) * Numbers::percentage($seller->pivot->percentage);
				$total -= $commission_seller;
				$commissioners[$seller->name] = Numbers::price($commission_seller);
				// $new_total = SaleHelper::getTotalMenosDescuentos($this->sale, $this->suma_precios_pagina) - $commission_seller;
				foreach ($this->sale->commissioners as $commissioner) {
					if ($commissioner->pivot->is_seller == 0) {
						if (!is_null($seller->seller->seller_id)) {
							$total_a_restar = SaleHelper::getTotalMenosDescuentos($this->sale, $this->suma_precios_pagina) - $commission_seller;
						} else {
							$total_a_restar = SaleHelper::getTotalMenosDescuentos($this->sale, $this->suma_precios_pagina);
						}
						$comision = $total_a_restar * Numbers::percentage($commissioner->pivot->percentage);
						$total -= $comision;
						$commissioners[$commissioner->name] = Numbers::price($comision);
					}
				}
			} else if ($discount >= 10) {
				$commission_seller = SaleHelper::getTotalMenosDescuentos($this->sale, $this->suma_precios_pagina) * Numbers::percentage($seller->pivot->percentage);
				$total -= $commission_seller;
				$commissioners[$seller->name] = Numbers::price($commission_seller);
				foreach ($this->sale->commissioners as $commissioner) {
					if ($commissioner->pivot->is_seller == 0) {
						$comision = SaleHelper::getTotalMenosDescuentos($this->sale, $this->suma_precios_pagina) * Numbers::percentage($commissioner->pivot->percentage);
						$total -= $comision;
						$commissioners[$commissioner->name] = Numbers::price($comision);
					}
				}
			}
		} else {
			foreach ($this->sale->commissioners as $commissioner) {
				if ($commissioner->pivot->is_seller == 0) {
					$total_a_restar = SaleHelper::getTotalMenosDescuentos($this->sale, $this->suma_precios_pagina);
					$comision = $total_a_restar * Numbers::percentage($commissioner->pivot->percentage);
					$total -= $comision;
					$commissioners[$commissioner->name] = Numbers::price($comision);
				}
			}
		}
		$commissioners['total'] = Numbers::price($total);
		return $commissioners;
	}

	function getSellerFromCommissioners() {
		foreach ($this->sale->commissioners as $commissioner) {
			if ($commissioner->pivot->is_seller == 1) {
				return $commissioner;
			}
		}
		return null;
	}

	function getCost($article) {
		if (!is_null($article->pivot->cost)) {
			return $article->pivot->cost;
		}
		if (!is_null($article->cost)) {
			return $article->cost;
		}
		return null;
	}

	function sumarCostosYPrecios($article) {
        $this->suma_costos_pagina += $this->getCost($article) * $article->pivot->amount;
        $this->suma_precios_pagina += $article->pivot->price * $article->pivot->amount;
	}

	function sumarCantidadDeArticulos() {
        $this->articulos_en_esta_pagina++;
        $this->articulos_en_esta_venta++;
	}

	function setArticleConf() {
        $this->setFont('Arial', '', 12);
        $this->SetDrawColor(51,51,51);
		$this->SetLineWidth(.4);
        $this->SetX(5);
	}
	
	function printArticle($article) {
		if ($this->pdf_column_profile && is_array($this->pdf_column_profile->columns)) {
			$this->printArticleFromProfile($article);
			return;
		}

	    $this->SetArticleConf();
    	$this->setFont('Arial', '', 8);
    	
    	$codigo = $article->bar_code;

		if (
			UserHelper::hasExtencion('no_usar_codigos_de_barra', $this->user)
			|| UserHelper::hasExtencion('codigo_proveedor_en_vender', $this->user)
		) {
			$codigo = $article->provider_code;
		}

        $this->Cell($this->widths['codigo'], 6, StringHelper::short($codigo, 14), 0, 0, 'L');


        $article_name = GH::article_name($article);
		$y_1 = $this->y;
	    $this->MultiCell( 
			$this->widths['producto'], 
			6, 
			$article_name,
	    	0, 
	    	'L', 
	    	false
	    );
	    $y_2 = $this->y;
	    $this->y = $y_1;

	    $this->x = 5 + $this->widths['codigo'] + $this->widths['producto'];

	    if (
	    	isset($this->widths['variante'])
	    ) {

        	$this->Cell($this->widths['variante'], 6, $article->pivot->variant_description, 0, 0, 'R');
	    }


        $this->Cell($this->widths['cantidad'], 6, Numbers::price($article->pivot->amount), 0, 0, 'R');

        $p = Numbers::price($this->afip_helper->getArticlePrice($this->sale, $article), true);
        if ($this->afip_ticket->cbte_letra == 'E') {
        	$p = Numbers::price($this->afip_helper->getArticlePrice($this->sale, $article), true, $this->sale->moneda_id);
        }

        $this->Cell($this->widths['precio_unitario'], 6, $p, 0, 0, 'R');

        $this->Cell($this->widths['bonif'], 6, $article->pivot->discount, 0, 0, 'R');



        $p = Numbers::price($this->afip_helper->subTotal($article), true);
        if ($this->afip_ticket->cbte_letra == 'E') {
        	dd('asd');
        	$p = Numbers::price($this->afip_helper->subTotal($article), true, $this->sale->moneda_id);
        }

        $this->Cell($this->widths['subtotal'], 6, $p, 0, 0, 'R');

		if ($this->afip_ticket->cbte_letra != 'E') {
        	$this->Cell($this->widths['iva'], 6, $this->getArticleMontoIva($article), 0, 0, 'C');
        	$this->Cell($this->widths['subtotal_con_iva'], 6, $this->subtotalConIva($article), 0, 0, 'R');
		}
		$this->y = $y_2;
        // $this->y += 6;
    }

	function printArticleFromProfile($article) {
		$this->SetArticleConf();
		$this->setFont('Arial', '', 8);

		$columns = collect($this->pdf_column_profile->columns)
			->filter(function ($column) {
				return !empty($column['visible']);
			})
			->sortBy('order')
			->values()
			->all();

		$row_height = 6;
		foreach ($columns as $column) {
			$text = (string) $this->get_profile_column_value($column, $article);
			$width = (int) ($column['width'] ?? 0);
			if (!empty($column['wrap_content']) && $width > 0) {
				$lines = $this->NbLines($width, $text);
				$estimated = max(1, $lines) * 6;
				if ($estimated > $row_height) {
					$row_height = $estimated;
				}
			}
		}

		foreach ($columns as $column) {
			$width = (int) ($column['width'] ?? 0);
			$text = (string) $this->get_profile_column_value($column, $article);
			$current_x = $this->x;
			$current_y = $this->y;
			if (!empty($column['wrap_content'])) {
				$this->MultiCell($width, 6, $text, 0, 'L', false);
				$this->x = $current_x + $width;
				$this->y = $current_y;
			} else {
				$this->Cell($width, $row_height, $text, 0, 0, 'L');
			}
		}
		$this->y += $row_height;
	}

	function get_profile_column_value($column, $article) {
		$resolver = $column['value_resolver'] ?? null;
		return PdfColumnService::resolve_value($resolver, [
			'item' => $article,
			'sale' => $this->sale,
			'afip_helper' => $this->afip_helper,
			'numbers' => Numbers::class,
			'general_helper' => GH::class,
			'user_helper' => UserHelper::class,
			'user' => $this->user,
			'line_discount_in_unit_price' => $this->line_discount_in_unit_price,
		]);
	}

    function tipo_factura() {
    	return $this->afip_ticket->cbte_tipo == $cbte_tipo;
    }

    function getArticleMontoIva($article) {
		$this->afip_helper->article = $article;		
		$monto_iva = $this->afip_helper->montoIvaDelPrecio() * $article->pivot->amount;
		return Numbers::price($monto_iva, true);
    }

	function __Header() {
		$this->SetXY(5, 5);
		$this->printTicketCommerceInfo();
		$this->printClientInfo();

		$this->info_exportacion();

		$this->y += 7;

		$this->printTableHeader();
	}

	function subtotalConIva($article) {
		$this->afip_helper->article = $article;		
		$total = $this->afip_helper->getArticlePriceWithDiscounts() * $article->pivot->amount;
		return '$'.Numbers::price($total);
	}

	function printTicketCommerceInfo() {
		$this->SetFont('Arial', 'B', 14, 'C');
		if (!$this->printing_duplicate) {
			$this->Cell(200,10,'ORIGINAL','T-B',0,'C');
		} else {
			$this->Cell(200,10,'DUPLICADO','T-B',0,'C');
		}
		$this->printCbteTipo();

		$this->afip_information = $this->afip_ticket->afip_information;

		$this->printCommerceInfo();
		$this->printAfipTicketInfo();
		$this->printCommerceLines();
	}

	function info_exportacion() {

		if ($this->afip_ticket->cbte_letra == 'E') {


			$this->y += 7;
			$divisa = "Peso Argentino";

			if ($this->afip_ticket->moneda == 'DOL') {

				$divisa = 'USD - Dólar Estadounidense';
			}
			
			$this->par_de_valores([
				'title'	=> 'Divisa:',
				'value'	=> $divisa,
				'title_w'	=> 15,
			]);


			$this->par_de_valores([
				'title'	=> 'Destino del Comprobante:',
				'value'	=> $this->sale->client->pais_exportacion->name,
			]);


			$this->par_de_valores([
				'title'	=> 'Incoterms:',
				'value'	=> $this->sale->incoterms,
				'title_w'	=> 20,
			]);


			$this->par_de_valores([
				'title'		=> 'Forma de Pago:',
				'value'		=> $this->afip_ticket->forma_de_pago,
				'title_w'	=> 25,
				'x'			=> 100,
				'restar_y'	=> 15,
			]);

			if ($this->afip_ticket->moneda_cotizacion != 1) {
				$this->par_de_valores([
					'title'		=> 'Cotizacion:',
					'value'		=> Numbers::price($this->afip_ticket->moneda_cotizacion, true),
					'title_w'	=> 25,
					'x'			=> 100,
				]);
			}


			$this->y = 85;

			$this->print_lines_exportacion();

			$this->y += 3;

		}
	}

	function par_de_valores($data) {

		$this->x = isset($data['x']) ? $data['x'] : 6;

		if (isset($data['restar_y'])) {

			$this->y -= $data['restar_y'];
		}

		$title_w = isset($data['title_w']) ? $data['title_w'] : 40;
		$value_w = isset($data['value_w']) ? $data['value_w'] : 50;

		$this->SetFont('Arial', 'B', 8);
		$this->Cell($title_w, 5, $data['title'], 0, 0, 'L');
		$this->SetFont('Arial', '', 8);
		$this->Cell($value_w, 5, $data['value'], 0, 1, 'L');
	}

	function print_lines_exportacion() {
		// $this->SetLineWidth(3);
		$this->SetLineWidth(.3);

		$y_inicial = $this->y - 15;
		// Arriba
		$this->Line(5, $y_inicial, 205, $y_inicial);
		// Abajo
		$this->Line(5, $this->y, 205, $this->y);
		// Izquierda
		$this->Line(5, $y_inicial , 5, $this->y);
		// Derecha
		$this->Line(205, $y_inicial, 205, $this->y);
	}

	function printClientInfo() {
		// Receptor del comprobante: el tercero de la foto del ticket (misión facturar-a-terceros) o el cliente.
		$client = InvoiceRecipientHelper::printable_client($this->afip_ticket, $this->sale);

		// Cuit
		$this->SetY(53);
		$this->SetX(6);

		if (
			!is_null($client)
		) {

			$this->SetFont('Arial', 'B', 8);
			$this->Cell(10, 5, 'CUIT:',0,0,'L');
			$this->SetFont('Arial', '', 8);
			
			$this->Cell(20, 5, $client->cuit, 0, 1, 'C');
		}

		if ($this->afip_ticket->cbte_letra != 'E') {
			
			// Iva
			$this->SetX(6);
			$this->SetFont('Arial', 'B', 8);
			$this->Cell(37, 5, 'Condición frente al IVA:', 0, 0, 'L');
			$this->SetFont('Arial', '', 8);
			
			if (
				!is_null($client)
				&& !is_null($client->iva_condition)
			) {
				$this->Cell(50, 5, $client->iva_condition->name, 0, 1, 'L');
			} else {
				$this->Cell(50, 5, 'IVA consumidor final', 0, 1, 'L');
			}

			$this->SetX(6);
			$this->SetFont('Arial', 'B', 8);
			$this->Cell(32, 5, 'Condición de venta:', 0, 0, 'L');
			$this->SetFont('Arial', '', 8);
			$this->Cell(50, 5,  $this->getPaymentMethod(), 0, 1, 'L');
		} else {

			$this->SetX(6);
			$this->SetFont('Arial', 'B', 8);
			$this->Cell(32, 5, 'ID Impositivo:', 0, 0, 'L');
			$this->SetFont('Arial', '', 8);
			$this->Cell(50, 5,  $client->cuit, 0, 1, 'L');

			// CUIT País: 55000000042 (BOLIVIA - Persona Jurídica) 
		}
		
		


		// Razon social
		if (!is_null($client)) {
			$this->SetY(53);
			$this->SetX(80);
			$this->SetFont('Arial', 'B', 8);
			$this->Cell(47, 5, 'Apellido y Nombre / Razón Social:', 0, 0, 'L');
			$this->SetFont('Arial', '', 8);
			$this->Cell(60, 5, $client->name, 0, 1, 'L');

			$this->SetX(97);
			$this->SetX(80);
			$this->SetFont('Arial', 'B', 8);
			$this->Cell(30, 5, 'Domicilio Comercial:', 0, 0, 'L');
			$this->SetFont('Arial', '', 8);
			$this->Cell(60, 5, $client->address, 0, 1, 'L');
		}
		$this->printClientLines();
	}

	function printCbteTipo() {
		$this->SetY(15);
		$this->SetX(97);
		$this->SetFont('Arial', 'B', 20);
		$this->Cell(16,16, $this->afip_ticket->cbte_letra,1,0,'C');
		$this->SetY(26);
		$this->SetX(97);
		$this->SetFont('Arial', 'B', 9);
		$this->Cell(16,5,'COD. '.$this->afip_ticket->cbte_tipo,0,0,'C');
	}

	function printCommerceInfo() {

		// Razon social
		$this->SetY(17);
		$this->SetX(40);
		// $this->SetFont('Arial', 'B', 9);
		// $this->Cell(23,12,'Razón Social:',0,0,'L');
		$this->SetFont('Arial', 'B', 12);

		$start_y = $this->y;
	    $this->MultiCell( 
			55, 
			6, 
			$this->afip_information->razon_social, 
	    	0, 
	    	'L', 
	    	false
	    );

		// Domicilio
		$this->SetX(40);

		$this->SetFont('Arial', '', 9);

		$start_y = $this->y;
	    $this->MultiCell( 
			55, 
			5, 
			$this->afip_information->domicilio_comercial, 
	    	0, 
	    	'L', 
	    	false
	    );

		// Iva
		$this->SetX(40);
		$this->SetFont('Arial', 'B', 9);
		$this->Cell(10,5,'IVA:',0,0,'L');
		$this->SetFont('Arial', '', 9);
		$this->Cell(50,5,'IVA '.$this->afip_information->iva_condition->name,0,1,'L');

		$this->SetX(40);
		$this->SetFont('Arial', 'B', 9);
		$this->Cell(20,4,'Telefono:',0,0,'L');
		$this->SetFont('Arial', '', 9);
		$this->Cell(50,4,$this->user->phone,0,1,'L');
		
		// Inicio actividades
		if ($this->afip_information->inicio_actividades != '') {
			$this->SetX(40);
			$this->SetFont('Arial', 'B', 9);
			$this->Cell(20,4,'Inicio Act:', 0, 0,'L');
			$this->SetFont('Arial', '', 9);
			$this->Cell(25,4,date_format($this->afip_information->inicio_actividades, 'd/m/Y'), 0, 1,'L');
		}

		// Logo de la sucursal de la venta, con caida al del negocio (tarea 17).
		// La guarda file_exists_2 queda igual que siempre, aplicada sobre la URL ya resuelta.
		$logo_url = AfipPdfHelper::resolve_logo_url($this->sale->address, $this->user);

		if (config('app.APP_ENV') == 'local') {
    		$this->Image('https://api.freelogodesign.org/assets/thumb/logo/ad95beb06c4e4958a08bf8ca8a278bad_400.png', 5, 15.2, 35, 35);
    	} else {
    		if (!is_null($logo_url) && GeneralHelper::file_exists_2($logo_url)) {
    			$this->Image($logo_url, 5, 15.2, 35, 35);
    		}
    	}
	}

	function printAfipTicketInfo() {
		// Titulo factura
		$this->SetY(17);
		$this->SetX(118);
		$this->SetFont('Arial', 'B', 18);
		$title = 'FACTURA';
		if ($this->afip_ticket->cbte_tipo > 200) {
			$title .= ' CREDITO';
		}
		$this->Cell(35,10,$title,0,1,'L');
		// Punto de venta y numero de cbte
		$this->SetX(118);
		$this->SetFont('Arial', 'B', 9);
		$this->Cell(27,5,'Punto de Venta:',0,0,'L');
		$this->Cell(15,5,$this->getPuntoVenta(),0,0,'L');
		$this->Cell(21,5,'Comp. Nro:',0,0,'L');
		$this->Cell(27,5,$this->getNumCbte(),0,1,'L');
		// Fecha 
		$this->SetX(118);
		$this->SetFont('Arial', 'B', 9);
		$this->Cell(32,5,'Fecha de Emisión:',0,0,'L');
		$this->Cell(20,5,date_format($this->afip_ticket->created_at, 'd/m/Y'),0,1,'L');
		// Cuit 
		$this->SetX(118);
		$this->SetFont('Arial', 'B', 9);
		$this->Cell(12,5,'CUIT:',0,0,'L');
		$this->Cell(25,5,$this->afip_ticket->cuit_negocio, 0, 1,'L');

		// Ingresos brutos 
		$this->SetX(118);
		$this->SetFont('Arial', 'B', 9);
		$this->Cell(30,5,'Ingresos Brutos:', 0, 0,'L');
		$this->Cell(25,5,$this->afip_information->ingresos_brutos, 0, 1,'L');
	}

	function printCommerceLines() {
		$this->SetLineWidth(.3);
		// Abajo
		$this->Line(5, 50, 205, 50);
		// Izquierda
		$this->Line(5, 5, 5, 50);
		// Derecha
		$this->Line(205, 5, 205, 50);
		// Centro
		$this->Line(105, 31, 105, 50);
	}

	function printClientLines() {
		$this->SetLineWidth(.3);
		// Arriba
		$this->Line(5, 52, 205, 52);
		// Abajo
		$this->Line(5, 68, 205, 68);
		// Izquierda
		$this->Line(5, 52, 5, 68);
		// Derecha
		$this->Line(205, 52, 205, 68);
	}

	function printTableHeader() {
		if ($this->pdf_column_profile && is_array($this->pdf_column_profile->columns)) {
			$this->SetX(5);
			$this->SetFont('Arial', 'B', 9, 'L');
			$columns = collect($this->pdf_column_profile->columns)
				->filter(function ($column) {
					return !empty($column['visible']);
				})
				->sortBy('order')
				->values()
				->all();

			foreach ($columns as $column) {
				$label = $column['label'] ?? $column['key'];
				$width = (int) ($column['width'] ?? 0);
				$this->Cell($width, 5, $label, 1, 0, 'L');
			}
			$this->SetLineWidth(.6);
			$this->y += 5;
			return;
		}

		// $this->SetY(70);
		$this->SetX(5);
		$this->SetFont('Arial', 'B', 9, 'L');
		$this->Cell($this->widths['codigo'], 5, 'Código', 1, 0, 'L');
		$this->Cell($this->widths['producto'], 5, 'Producto / Servicio', 1, 0, 'L');
		
		if (isset($this->widths['variante'])) {
			$this->Cell($this->widths['variante'], 5, 'Variante', 1, 0, 'L');
		}

		$this->Cell($this->widths['cantidad'], 5, 'Cantidad', 1, 0, 'C');
		// $this->Cell($this->widths['unidad_medida'], 5, 'U.medida', 1, 0, 'L');
		$this->Cell($this->widths['precio_unitario'], 5, 'Precio Unit', 1, 0, 'C');
		$this->Cell($this->widths['bonif'], 5, '% Bonif', 1, 0, 'L');
		$this->Cell($this->widths['subtotal'], 5, 'Subtotal', 1, 0, 'C');
		

		if ($this->afip_ticket->cbte_letra != 'E') {
			$this->Cell($this->widths['iva'], 5, 'IVA', 1, 0, 'C');
			$this->Cell($this->widths['subtotal_con_iva'], 5, 'Subtotal c/IVA', 1, 0, 'C');
		}

		// Se dibuja la linea celeste que separa el thead del tbody
		$this->SetLineWidth(.6);
		$this->y += 5;
	}

	function getPuntoVenta() {
		$letras_faltantes = 5 - strlen($this->afip_ticket->punto_venta);
		$punto_venta = '';
		for ($i=0; $i < $letras_faltantes; $i++) { 
			$punto_venta .= '0'; 
		}
		$punto_venta  .= $this->afip_ticket->punto_venta;
		return $punto_venta;
	}

	function getNumCbte() {
		$letras_faltantes = 8 - strlen($this->afip_ticket->cbte_numero);
		$cbte_numero = '';
		for ($i=0; $i < $letras_faltantes; $i++) { 
			$cbte_numero .= '0'; 
		}
		$cbte_numero  .= $this->afip_ticket->cbte_numero;
		return $cbte_numero;
	}

	function getPaymentMethod() {
		if ($this->sale->current_acount) {
			return 'Cuenta corriente';
		}
		// if (count($this->sale->current_acount_payment_methods) >= 1) {
		// 	return 'Contado'
		// }
		return 'Contado';
	}

	function __Footer() {
		$this->SetFont('Arial', '', 11);
		$this->AliasNbPages();
		$this->SetY(-30);
		// $this->Write(5,'Hoja '.$this->num_PageNo().'/{nb}');
	}

	function NbLines($w, $txt) {
		$cw = &$this->CurrentFont['cw'];
		if ($w == 0) {
			$w = $this->w - $this->rMargin - $this->x;
		}
		$wmax = ($w - 2 * $this->cMargin) * 1000 / $this->FontSize;
		$s = str_replace("\r", '', (string) $txt);
		$nb = strlen($s);
		if ($nb > 0 && $s[$nb - 1] == "\n") {
			$nb--;
		}
		$sep = -1;
		$i = 0;
		$j = 0;
		$l = 0;
		$nl = 1;
		while ($i < $nb) {
			$c = $s[$i];
			if ($c == "\n") {
				$i++;
				$sep = -1;
				$j = $i;
				$l = 0;
				$nl++;
				continue;
			}
			if ($c == ' ') {
				$sep = $i;
			}
			$l += $cw[$c] ?? 0;
			if ($l > $wmax) {
				if ($sep == -1) {
					if ($i == $j) {
						$i++;
					}
				} else {
					$i = $sep + 1;
				}
				$sep = -1;
				$j = $i;
				$l = 0;
				$nl++;
			} else {
				$i++;
			}
		}
		return $nl;
	}
}