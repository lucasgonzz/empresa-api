<?php

namespace App\Http\Controllers\Pdf; 

use App\Http\Controllers\CommonLaravel\Helpers\PdfHelper;
use App\Http\Controllers\Helpers\Budget\BudgetCobroHelper;
use App\Http\Controllers\Helpers\Budget\ComboEsquemaHelper;
use App\Http\Controllers\Helpers\BudgetHelper;
use App\Http\Controllers\Helpers\GeneralHelper;
use App\Http\Controllers\Helpers\ImageHelper;
use App\Http\Controllers\Helpers\Numbers;
use App\Http\Controllers\Helpers\PdfDocument\LineDiscountUnitPriceHelper;
use App\Http\Controllers\Helpers\SaleHelper;
use App\Http\Controllers\Pdf\Afip\AfipPdfHelper;
use App\Models\User;
use fpdf;
/*
	| require_once y NO require: los PDF de app/Http/Controllers/ cargan fpdf.php con un require
	| pelado, asi que el SEGUNDO PDF que se instancie en un mismo proceso muere con
	| 'Constant FPDF_VERSION already defined' / 'Cannot declare class FPDF'. En produccion no
	| se nota porque cada request arma un solo PDF, pero una corrida de tests que toca el
	| presupuesto y el ticket de venta juntos lo dispara: paso el 17/9/2026 al correr
	| ForzarTotal junto con Presupuestos, Puntos e Iva en un mismo proceso.
	|
	| Medido el 17/9/2026: 35 archivos cargan fpdf y solo TRES tienen require_once (este,
	| SaleTicketPdf y SaleAfipTicketPdf). Los otros 32 siguen con require pelado, asi que esto
	| arregla la convivencia entre los tres convertidos y no con el resto: un require posterior
	| re-ejecuta el archivo igual. El barrido completo esta declarado como hallazgo fuera de
	| alcance en el informe 20260917-forzar-total-por-monto; se detecta con:
	|     grep -rl "fpdf/fpdf.php" app/Http/Controllers/ | xargs grep -L require_once
*/
require_once(__DIR__.'/../CommonLaravel/fpdf/fpdf.php');

class BudgetPdf extends fpdf {

	/** @var bool Opción del negocio (misión soporte-t205-m77): la columna Precio sale con la bonificación del renglón. Se calcula una vez por PDF. */
	private $line_discount_in_unit_price = false;

	/** $emitir = false: arma el PDF sin emitirlo (lo emite quien llama, con nombre sugerido; ticket 205). */
	function __construct($budget, $with_prices, $with_images, $emitir = true) {
		parent::__construct();
		$this->SetAutoPageBreak(true, 1);
		$this->b = 0;
		$this->line_height = 7;
		
		$this->user = User::where('id', $budget->user_id)
							->withAll()
							->first();
							
		$this->budget = $budget;
		// Opción del negocio: precio unitario con la bonificación del renglón (una vez por PDF, nunca por proceso).
		$this->line_discount_in_unit_price = LineDiscountUnitPriceHelper::enabled_for_user($budget->user_id);
		$this->with_prices = $with_prices;
		$this->with_images = $with_images;

		$this->total_original = 0;

		$this->AddPage();
		$this->items();
        if (! $emitir) {
            return;
        }
        $this->Output();
        exit;
	}

	function getFields() {
		if ($this->with_prices) {
			if ($this->with_images) {
				return [
					'Imagen'	=> 40,
					'Producto' 	=> 70,
					'Precio' 	=> 30,
					'Cant' 		=> 15,
					'Bonif' 	=> 15,
					'Importe' 	=> 30,
				];
			} else {
				return [
					'Producto' 	=> 100,
					'Precio' 	=> 30,
					'Cant' 		=> 15,
					'Bonif' 	=> 15,
					'Importe' 	=> 40,
				];
			}
		} else {
			return [
				'Codigo' 	=> 30,
				'Producto' 	=> 140,
				'Cant' 		=> 30,
			];
		}
	}

	function getModelProps() {
		return [
			[
				'text' 	=> 'Cliente',
				'key'	=> 'name',
			],
			[
				'text' 	=> 'Localidad',
				'key'	=> 'location.name',
			],
			[
				'text' 	=> 'Direccion',
				'key'	=> 'address',
			],
		];
	}

	function Header() {
		$address = $this->user->afip_information ? $this->user->afip_information->domicilio_comercial : null;
		$data = [
			'num' 				=> $this->budget->num,
			'date'				=> $this->budget->created_at,
			'address'			=> $address,
			'title' 			=> 'Presupuesto',
			'title_font_size'	=> 12,
			'model_info'		=> $this->budget->client,
			'model_props' 		=> $this->getModelProps(),
			'fields' 			=> $this->getFields(),
			'titulo'			=> $this->user->company_name,
		];

		if ($this->budget->employee) {

			$data['right_info'] = [
				[
					'text'	=> 'Vendedor',
					'value'	=> $this->budget->employee->name,
				],
			];
		}


		$data['user'] = $this->user;

		/**
		 * Logo de la sucursal del presupuesto, con caida al del negocio (tarea 17).
		 * Va por $data porque el logo del presupuesto lo imprime PdfHelper::cuadrante_izquierdo()
		 * y NO el metodo logo() de esta clase, que no lo llama nadie (ver el comentario ahi).
		 */
		$data['logo_url'] = AfipPdfHelper::resolve_logo_url($this->budget->address, $this->user);

		PdfHelper::header($this, $data);
	}

	function Footer() {
		// $y = 230;
		// $this->SetLineWidth(.4);
		$this->observations();
		$this->discountsSurchages();
		$this->total();
		// PdfHelper::comerciocityInfo($this, $this->y);
	}

	/**
	 * ⚠️ HOY NO LO LLAMA NADIE. El presupuesto imprime su logo por Header() ->
	 * PdfHelper::header() -> PdfHelper::cuadrante_izquierdo(), que recibe la URL ya
	 * resuelta en $data['logo_url']. Se deja porque es el layout historico de esta clase
	 * y sigue la misma regla, no porque se ejecute: medido el 11/8/2026 (tarea 17).
	 */
	function logo() {
        // Logo de la sucursal del presupuesto, con caida al del negocio (tarea 17).
        $logo_url = AfipPdfHelper::resolve_logo_url($this->budget->address, $this->user);

        if (!is_null($logo_url)) {
        	if (config('app.APP_ENV') == 'local') {
        		$this->Image('https://img.freepik.com/vector-gratis/fondo-plantilla-logo_1390-55.jpg', 17, 0, 0, 25);
        	} else {
	        	$this->Image($logo_url, 17, 0, 0, 25);
        	}
        }
		
        // Company name
		$this->SetFont('Arial', 'B', 10);
		$this->x = 5;
		$this->y = 30;
		$this->Cell(100, 5, $this->user->company_name, $this->b, 0, 'C');

		// Info
		$this->SetFont('Arial', '', 10);
		$address = null;
		if (count($this->user->addresses) >= 1) {
			$address = $this->user->addresses[0];
		}
		$info = $this->user->afip_information->razon_social;
		$info .= ' / '. $this->user->afip_information->iva_condition->name;
		if (!is_null($address)) {
			$info .= ' / '. $address->street.' N° '.$address->street_number;
			$info .= ' / '. $address->city.' / '.$address->province;
		}
		$info .= ' / '. $this->user->phone;
		$info .= ' / '. $this->user->email;
		$info .= ' / '. $this->user->online;
		$this->x = 5;
		$this->y += 5;
	    $this->MultiCell(100, 5, $info, $this->b, 'L', false);
	    // $this->lineInfo();
	}

	function budgetDates() {
		if (!is_null($this->budget->start_at) && !is_null($this->budget->finish_at)) {
			$this->SetFont('Arial', '', 10);
			$this->x = 105;
			$this->y = 58;
			$this->Cell(100, 5, 'Fecha de entrega', $this->b, 0, 'L');
			$this->y += 5;
			$this->x = 105;
			$date = 'Entre el '.date_format($this->budget->start_at, 'd/m/Y').' y el '.date_format($this->budget->finish_at, 'd/m/Y');
			$this->Cell(100, 5, $date, $this->b, 0, 'L');
			// $this->lineDates();
		}
	}

	function items() {
		$this->SetFont('Arial', '', 10);
		$this->x = 5;

		// Articulos
		foreach ($this->budget->articles as $article) {
			if ($this->fits($article)) {
				$this->printArticle($article);
			} else {
				$this->AddPage();
				$this->x = 5;
				$this->printArticle($article);
			}
		}

		// Promociones vinotecas
		foreach ($this->budget->promocion_vinotecas as $promo) {
			if ($this->fits($promo)) {
				$this->printArticle($promo);
			} else {
				$this->AddPage();
				$this->x = 5;
				$this->printArticle($promo);
			}
		}

		/*
			Combos (mision combos-y-rangos-de-precio, 16/9/2026).

			Van por el mismo `printArticle()` que los articulos y las promociones, y eso NO es
			casualidad: `$this->total_original` se acumula ahi adentro, renglon por renglon. Un
			bloque aparte que imprimiera el combo sin pasar por ese metodo dejaria el combo en la
			hoja pero afuera del total impreso, que es el peor de los dos errores posibles (el
			cliente firma un presupuesto cuyo total no es la suma de lo que ve).

			`printArticle()` aguanta un Combo tal cual: `pivot->name`, `pivot->variant_description`
			y `pivot->bonus` no existen en `budget_combo` y Eloquent los devuelve null, que es
			justo lo que esas tres lecturas chequean. Y `isset($combo->images)` da false porque
			`Combo` no tiene relacion `images` (a diferencia de `PromocionVinoteca`), asi que la
			rama de imagenes ni se entra.

			🔴 Y salen por `ComboEsquemaHelper`, no por `$this->budget->combos`: aca el presupuesto
			llega con `Budget::find()` pelado (`BudgetController::pdf()`), asi que la relacion se
			carga en el acto. En un cliente que todavia no corrio la migracion de `budget_combo`,
			eso deja sin PDF a todos los presupuestos, tengan combos o no.
		*/
		foreach (ComboEsquemaHelper::combos_del_presupuesto($this->budget) as $combo) {
			if ($this->fits($combo)) {
				$this->printArticle($combo);
			} else {
				$this->AddPage();
				$this->x = 5;
				$this->printArticle($combo);
			}
		}

		// Servicios
		foreach ($this->budget->services as $service) {
			if ($this->fits($service)) {
				$this->printArticle($service);
			} else {
				$this->AddPage();
				$this->x = 5;
				$this->printArticle($service);
			}
		}
	}

	/**
	 * NO pisar $this->y con un numero fijo despues de AddPage(): Header() ya deja
	 * el cursor bien parado abajo de la fila de titulos de la tabla, igual que en
	 * la primera pagina (que nunca tuvo este problema porque nunca se le pisaba el
	 * y). El hardcodeado que habia aca (65) asumia una altura de header que se
	 * desactualiza cada vez que el header crece (ej. el renglon de Vendedor, o el
	 * logo por sucursal): la tabla pasa a arrancar mas abajo, el numero fijo queda
	 * corto, y la primera fila de cada pagina nueva termina superpuesta con los
	 * titulos de columna. Reproducido con el presupuesto N. 564 de 2r (11/9/2026,
	 * cliente en una version vieja donde el numero equivalente era 55 en vez de
	 * 65 -- la misma clase de bug, tuneada a mano dos veces y rota las dos).
	 *
	 * Si el renglon de este item entra en lo que queda de la hoja actual, dejando
	 * lugar para el pie (observaciones, descuentos/recargos y el total). Antes el
	 * corte de pagina era un numero fijo (210) pensado para el peor caso, y dejaba
	 * sin usar buena parte de la hoja en el caso comun (presupuesto sin
	 * observaciones ni descuentos). Reemplazado por un calculo dinamico para que
	 * entren la mayor cantidad de articulos posible sin dejar de reservarle lugar
	 * al pie (pedido de Lucas, 11/9/2026).
	 */
	function fits($item) {
		return ($this->y + $this->articleRowHeight($item) + $this->footerHeight()) <= 296;
	}

	/**
	 * Alto real del renglon del item, contemplando el nombre envuelto a varias
	 * lineas (antes el corte de pagina solo miraba la posicion actual de $this->y,
	 * sin contemplar que el MultiCell del nombre puede ocupar 2 o 3 lineas).
	 */
	function articleRowHeight($item) {
		$ancho = $this->getFields()['Producto'];
		// Misma proporcion caracteres/ancho que getHeight() (41 caracteres en 80mm).
		$caracteres_por_linea = (int) round($ancho / 1.95);
		$lineas = 1;
		$letras = strlen(GeneralHelper::article_name($item));
		while ($letras > $caracteres_por_linea) {
			$lineas++;
			$letras -= $caracteres_por_linea;
		}
		return $this->line_height * $lineas;
	}

	/**
	 * Estimacion del alto que va a ocupar Footer() (observaciones + descuentos y
	 * recargos + total), para reservarle lugar antes de decidir si un item mas
	 * entra en la hoja actual. Los altos de observaciones estan estimados por
	 * cantidad de caracteres (no con GetStringWidth), por eso el margen de
	 * seguridad fijo del principio.
	 */
	function footerHeight() {
		$height = 6;

		if ($this->with_prices) {
			$height += 10;
		}

		if ($this->budget->observations != '') {
			$caracteres_por_linea = 100;
			$lineas = 1;
			$letras = strlen($this->budget->observations);
			while ($letras > $caracteres_por_linea) {
				$lineas++;
				$letras -= $caracteres_por_linea;
			}
			$height += 5 + $this->line_height + ($lineas * $this->line_height);
		}

		if ($this->with_prices) {

			/**
			 * 🔴 ESTE CONTEO TIENE QUE SEGUIR A `discountsSurchages()` FILA POR FILA, Y SI SE
			 * SEPARAN NO FALLA: SE PIERDE EL TOTAL.
			 *
			 * `fits()` decide el corte de pagina con `y + articleRowHeight + footerHeight() <= 296`,
			 * y fpdf NO PAGINA ADENTRO DE `Footer()`: las dos ramas de salto automatico
			 * (`fpdf.php` lineas 581 y 912) piden `&& !$this->InFooter`. O sea que todo lo que el
			 * pie dibuje mas alla de 296 se escribe fuera de la hoja y desaparece, sin error y sin
			 * aviso.
			 *
			 * Y la ULTIMA fila del pie es `total()`. Reservar de menos no recorta un renglon
			 * decorativo: se lleva el "Total: $X" del papel que se le da al cliente.
			 *
			 * Es el mismo acoplamiento que en `NewSalePdf::estimate_totals_box_height()`, donde
			 * esto ya esta dicho para la caja de totales de la venta.
			 */

			/** Monto con signo del total forzado. 0 = no se forzo. */
			$monto_forzado = SaleHelper::get_forzar_total_monto($this->budget);

			/*
				El renglon "Sub Total sin descuentos" (12mm).

				La bonificacion por linea es el proxy historico de su condicion de impresion y se
				deja tal cual. Lo que se suma es la OTRA condicion con la que ese renglon se
				imprime desde la mision forzar-total-por-monto: el total forzado. Sin esto, un
				presupuesto forzado SIN bonificacion imprimia un renglon de 12mm que nadie habia
				reservado.
			*/
			/*
				El ajuste por metodo de pago (mision presupuesto-contado-o-cuenta-corriente,
				1/10/2026) abre la misma diferencia entre el sub total y el total que el forzado: con
				un descuento por transferencia el sub total (la suma de los renglones) es MAYOR que el
				total y el renglon "Sub Total sin descuentos" se imprime; con un recargo por cuotas es
				MENOR y, como en el forzado hacia arriba, se imprime igual: sin el, la fila del recargo
				del pie explicaria una diferencia de la que nunca se dijo el origen.
			*/
			$ajuste_por_metodo_de_pago = BudgetCobroHelper::ajuste_por_metodos_de_pago($this->budget);

			$imprime_sub_total = $monto_forzado != 0 || $ajuste_por_metodo_de_pago != 0;

			if (!$imprime_sub_total) {

				foreach ($this->budget->articles as $article) {
					if (!is_null($article->pivot->bonus) && $article->pivot->bonus > 0) {
						$imprime_sub_total = true;
						break;
					}
				}
			}

			if ($imprime_sub_total) {
				$height += 12;
			}

			/*
				Misma condicion que la fila de cada descuento en `discountsSurchages()`: con
				`aplicar_descuentos_directo_a_items` no se imprimen, asi que tampoco ocupan alto.
			*/
			if (!$this->budget->aplicar_descuentos_directo_a_items) {
				$height += count($this->budget->discounts) * 7;
			}

			if (!$this->budget->aplicar_recargos_directo_a_items) {
				$height += count($this->budget->surchages) * 7;
			}

			/* La fila del ajuste por metodo de pago, con el mismo alto que las de arriba. */
			if ($ajuste_por_metodo_de_pago != 0) {
				$height += 7;
			}

			/* La fila del ajuste del total forzado, con el mismo alto que las de arriba. */
			if ($monto_forzado != 0) {
				$height += 7;
			}
		}

		return $height;
	}

	function printProductDelivered($product) {
		$this->Cell(20, $this->getHeight($product), $product->bar_code, 'T', 0, 'C');
		$this->Cell(20, $this->getHeight($product), $product->amount, 'T', 0, 'C');
		$this->MultiCell(80, $this->line_height, $product->name, 'T', 'C', false);
		$this->x = 125;
		$this->y -= $this->getHeight($product);
		$this->Cell(50, $this->getHeight($product), $this->getTotalDeliveries($product), 'T', 0, 'C');
	}

	function printArticle($article) {
		$this->x = 5;

		$image_height = 0;

		if (
			$this->with_images
		) {

			if (
				isset($article->images) 
				&& count($article->images) >= 1
			) {

	            $url = $article->images[0]['hosting_url'];

	            if (config('app.APP_ENV') == 'local') {

	                $url = 'https://api-colman-prueba.comerciocity.com/public/storage/171699179550596.webp';
	            }


	            $img_url = GeneralHelper::getJpgImage($url);

		        $this->Image($img_url, 5, $this->y+1, 40, 40);

		        $image_height = 35;
			}

	    	
	    	$this->x += 40;
		}
	    

		// $this->Cell($this->getFields()['Codigo'], $this->line_height, $article->bar_code, $this->b, 0, 'L');
		$y_1 = $this->y;
		$this->MultiCell($this->getFields()['Producto'], $this->line_height, GeneralHelper::article_name($article), $this->b, 'L', false);
		
		$this->x = PdfHelper::getWidthUntil('Producto', $this->getFields());
	    $y_2 = $this->y;
		$this->y = $y_1;
		
		if ($this->with_prices) {
			// Precio unitario del renglón; con la opción del negocio prendida sale con la bonificación del propio renglón (el Importe ya la resta).
			$unit_price = $article->pivot->price;
			if ($this->line_discount_in_unit_price && isset($article->pivot->bonus)) {
				$unit_price = LineDiscountUnitPriceHelper::apply($unit_price, $article->pivot->bonus);
			}
			$this->Cell($this->getFields()['Precio'], $this->line_height, '$'.Numbers::price($unit_price), $this->b, 0, 'L');
		}
		$this->Cell($this->getFields()['Cant'], $this->line_height, Numbers::price($article->pivot->amount), $this->b, 0, 'L');
		if ($this->with_prices) {
			$this->Cell($this->getFields()['Bonif'], $this->line_height, $this->getBonus($article), $this->b, 0, 'L');

			$total_article = BudgetHelper::totalArticle($article);
			$this->total_original += $total_article;
			// $this->total_original += BudgetHelper::totalArticle($article, false);

			$this->Cell($this->getFields()['Importe'], $this->line_height, '$'.Numbers::price($total_article), $this->b, 0, 'R');
		}
		$this->y = $y_2;

		$this->y += $image_height;

		$this->Line(5, $this->y, 205, $this->y);
	}

	function getDeliveredArticles() {
		$articles = [];
		foreach ($this->budget->articles as $article) {
			if (count($article->pivot->deliveries) >= 1) {
				$articles[] = $article;
			}
		}
		return $products;
	}

	function getTotalDeliveries($product) {
		$total = 0;
		foreach ($product->deliveries as $delivery) {
			$total += $delivery->amount;
		}
		return $total;
	}

	function observations() {
		// $this->SetLineWidth(.2);
		if ($this->budget->observations != '') {
		    $this->x = 5;
		    $this->y += 5;
	    	$this->SetFont('Arial', 'B', 10);
			$this->Cell(100, $this->line_height, 'Observaciones', 0, 1, 'L');
		    $this->x = 5;
	    	$this->SetFont('Arial', '', 10);
	    	$this->MultiCell(200, $this->line_height, $this->budget->observations, $this->b, 'LTB', false);
	    	$this->x = 5;
		}
	}

	function getBonus($article) {
		if (!is_null($article->pivot->bonus)) {
			return Numbers::price($article->pivot->bonus).'%';
		}
		return '';
	}

	function discountsSurchages() {

		if ($this->with_prices) {

		    /*
		    	El total forzado tambien abre la diferencia entre el sub total y el total, asi que
		    	tambien tiene que hacer aparecer este renglon (mision forzar-total-por-monto,
		    	17/9/2026).

		    	Hace falta nombrarlo aparte y no alcanza con la comparacion de arriba: un forzado
		    	HACIA ARRIBA deja `total_original` MENOR que el total, la condicion da false y el
		    	renglon del ajuste quedaria solo, sin decir nunca de cuanto se partia.
		    */
		    if (
		    	$this->total_original > $this->budget->total
		    	|| SaleHelper::get_forzar_total_monto($this->budget) != 0
		    	|| BudgetCobroHelper::ajuste_por_metodos_de_pago($this->budget) != 0
		    ) {

		    	$this->SetFont('Arial', 'B', 12);
		    	$this->y += 5;
		    	$this->x = 5;

		    	$text = 'Sub Total sin descuentos: $'.Numbers::price($this->total_original);

		    	$diferencia = $this->total_original - $this->budget->total;

		    	// $text .= ' (Ahorro $' . Numbers::price($diferencia) . ')';

				$this->Cell(200, 7, $text, 0, 1, 'R');
		    }

		    $this->SetFont('Arial', '', 10);

		    /*
				Con `aplicar_descuentos_directo_a_items` el descuento YA ESTA adentro del precio de cada
				renglon (mision descuentos-aplicar-al-precio-del-articulo, 8/10/2026), asi que listarlo
				tambien en el pie hace leer que se resta dos veces: el cliente ve "- 10% Descuento"
				abajo de un total que no lo vuelve a restar. Por eso no se imprime. Mismo criterio que
				el de los recargos, justo debajo, y que `NewSalePdf::count_discount_rows()` para el PDF
				de la venta. `footerHeight()` sigue esta misma condicion fila por fila.
		    */
		    if (!$this->budget->aplicar_descuentos_directo_a_items) {

			    foreach ($this->budget->discounts as $discount) {

					$this->x = 5;
					$this->Cell(200, 7, '- '.$discount->pivot->percentage.'% '.$discount->name, 0, 1, 'R');
			    }
		    }
		    /*
		    	Con `aplicar_recargos_directo_a_items` el recargo YA ESTA adentro del precio de cada
		    	renglon, asi que listarlo tambien en el pie hace leer que se suma dos veces: el
		    	cliente ve "+10% Recargo" abajo de un total que no lo vuelve a sumar. Por eso no se
		    	imprime (pedido de Lucas).

				Los descuentos de arriba se siguen listando, salvo que la opcion hermana
				`aplicar_descuentos_directo_a_items` los haya metido adentro del precio (en ese caso
				tampoco se listan: ver el bloque de descuentos de mas arriba). El renglon "Sub Total
				sin descuentos" no se toca: es el sub total de los renglones.

		    	Mismo criterio que `NewSalePdf::count_surchage_rows()` para el PDF de la venta.
		    */
		    if (!$this->budget->aplicar_recargos_directo_a_items) {

			    foreach ($this->budget->surchages as $surchage) {

			    	$this->x = 5;
					$this->Cell(200, 7, '+ '.$surchage->pivot->percentage.'% '.$surchage->name, 0, 1, 'R');
			    }
		    }

		    /*
		    	EL RENGLON DEL AJUSTE POR METODO DE PAGO (mision presupuesto-contado-o-cuenta-
		    	corriente, 1/10/2026).

		    	🔴 Un presupuesto "de contado" guarda un `total` NETO, con el descuento (transferencia)
		    	o el recargo (cuotas) de sus metodos de pago adentro, y el "Total:" del pie sale de
		    	`getTotal()`, que ya lo incluye. Sin esta fila el pie no suma: "Sub Total sin
		    	descuentos: $200" y abajo "Total: $190" sin que nada explique los diez pesos del
		    	medio, que es lo que el cliente lee como un error del presupuesto.

		    	Va ANTES del ajuste del total forzado porque es el orden en que se aplican en
		    	`getTotal()` (metodos de pago -> forzado), y el conteo de `footerHeight()` tiene que
		    	seguir esta misma condicion fila por fila (ver el aviso de arriba).

		    	El texto nombra el efecto, no el metodo: el reparto puede mezclar un descuento y un
		    	recargo y lo que se imprime es el neto de los dos.
		    */
		    $ajuste_por_metodo_de_pago = BudgetCobroHelper::ajuste_por_metodos_de_pago($this->budget);

		    if ($ajuste_por_metodo_de_pago != 0) {

		    	$this->x = 5;
		    	$etiqueta = $ajuste_por_metodo_de_pago < 0 ? 'Descuento por método de pago' : 'Recargo por método de pago';
		    	$signo = $ajuste_por_metodo_de_pago < 0 ? '- ' : '+ ';
		    	$this->Cell(200, 7, $signo.'$'.Numbers::price(abs($ajuste_por_metodo_de_pago)).' '.$etiqueta, 0, 1, 'R');
		    }

		    /*
		    	EL RENGLON DEL AJUSTE DEL TOTAL FORZADO (mision forzar-total-por-monto, 17/9/2026).

		    	🔴 Va ULTIMO, despues de descuentos y recargos, que es el orden en que se aplica en
		    	`BudgetHelper::getTotal()`.

		    	Sin el, el presupuesto forzado imprimia "Sub Total sin descuentos: $4.012" y abajo
		    	"Total: $4.000" —porque `getTotal()` si contempla el forzado— y NINGUNA fila
		    	explicaba los doce pesos del medio. Lucas eligio el desglose, no el silencio, y los
		    	presupuestos estan adentro del alcance que fijo.

		    	El monto va en valor absoluto con el signo adelante, en el mismo formato que los
		    	renglones de descuento y recargo de aca arriba.
		    */
		    $monto_forzado = SaleHelper::get_forzar_total_monto($this->budget);

		    if ($monto_forzado != 0) {

		    	$this->x = 5;
		    	$signo = $monto_forzado < 0 ? '- ' : '+ ';
				$this->Cell(200, 7, $signo.'$'.Numbers::price(abs($monto_forzado)).' Ajuste del total', 0, 1, 'R');
		    }

		}


	}

	function total() {
		if ($this->with_prices) {
		    $this->x = 5;
		    $this->SetFont('Arial', 'B', 14);
			// $this->Cell(200, 10, 'Total: $'. Numbers::price($this->budget->total), 0, 1, 'R');
			$this->Cell(200, 10, 'Total: $'. Numbers::price(BudgetHelper::getTotal($this->budget)), 0, 1, 'R');
		}
	}

	function getHeight($product) {
    	$lines = 1;
    	$letras = strlen($product->name);
    	while ($letras > 41) {
    		$lines++;
    		$letras -= 41;
    	}
    	return $this->line_height * $lines;
	}

}