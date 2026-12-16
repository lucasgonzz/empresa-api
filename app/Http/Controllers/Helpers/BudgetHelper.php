<?php

namespace App\Http\Controllers\Helpers;

use App\Http\Controllers\Helpers\sale\CotizacionPorArticuloHelper;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Helpers\ArticleHelper;
use App\Http\Controllers\Helpers\Budget\BudgetCobroHelper;
use App\Http\Controllers\Helpers\Budget\ComboEsquemaHelper;
use App\Http\Controllers\Helpers\Budget\VarianteEnPresupuestoEsquemaHelper;
use App\Http\Controllers\Helpers\combo\ComboCostoDeVentaHelper;
use App\Http\Controllers\Helpers\CurrentAcountHelper;
use App\Http\Controllers\Helpers\Numbers;
use App\Http\Controllers\Helpers\PriceTypeHelper;
use App\Http\Controllers\Helpers\SaleHelper;
use App\Http\Controllers\Helpers\UserHelper;
use App\Http\Controllers\Helpers\sale\ArticlePurchaseHelper;
use App\Http\Controllers\Helpers\sale\DescuentosEnPreciosEsquemaHelper;
use App\Http\Controllers\Helpers\sale\ForzarTotalEsquemaHelper;
use App\Http\Controllers\Helpers\sale\IvaEnArticulosSinIvaEsquemaHelper;
use App\Http\Controllers\Helpers\sale\ComboHelper;
use App\Http\Controllers\Helpers\sale\CostoDeLineaDeVentaHelper;
use App\Http\Controllers\Helpers\sale\PromocionVinotecaHelper;
use App\Http\Controllers\Helpers\sale\RecargosEnPreciosEsquemaHelper;
use App\Http\Controllers\Helpers\sale\SaleCajaHelper;
use App\Http\Controllers\Helpers\sale\SaleTotalesHelper;
use App\Http\Controllers\Helpers\puntos\PuntosAcumulacionHelper;
use App\Http\Controllers\SaleController;
use App\Models\Article;
use App\Models\ArticleVariant;
use App\Models\Budget;
use App\Models\CurrentAcount;
use App\Models\OrderProduction;
use App\Models\Sale;
use App\Notifications\BudgetCreated;
use App\Notifications\CreatedSale;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

class BudgetHelper {

	static function sendMail($budget, $send_mail) {
		if ($send_mail == 1 && $budget->client->email != '') {
			$budget->client->notify(new BudgetCreated($budget));
		}
	}

	static function checkStatus($budget, $previus_articles) {
		Self::deleteCurrentAcount($budget);
	    Self::deleteSale($budget);
		if ($budget->budget_status->name == 'Confirmado') {

	        Self::saveSale($budget, $previus_articles);
		} 
	    // CurrentAcountHelper::checkSaldos('client', $budget->client_id);
	}

	static function saveSale($budget, $previus_articles) {
		if (is_null($budget->sale)) {
	        $ct = new Controller();

	        /*
	         * 🔴 PRESUPUESTO "DE CONTADO" (mision presupuesto-contado-o-cuenta-corriente, 1/10/2026).
	         * Si el vendedor eligio al guardar que NO va a la cuenta corriente, el presupuesto trae el
	         * reparto de metodos de pago y la venta que nace aca se cobra en el acto, igual que una
	         * venta de mostrador de Vender. Un presupuesto que no es de contado (la enorme mayoria, y
	         * todo el historico) sigue exactamente por el camino de siempre: la regla esta en
	         * `BudgetCobroHelper::es_de_contado()`.
	         *
	         * Se RE-VALIDA el cobro antes de crear nada: el presupuesto se pudo guardar hace dias y
	         * desde entonces la caja se cerro, el metodo de pago se borro o el presupuesto se edito
	         * por otro camino. Lanza `CobroDePresupuestoInvalidoException` y el controlador hace el
	         * rollback del estado "Confirmado" y contesta 422. Va primero a proposito: todavia no
	         * existe la venta, ni se desconto stock, ni se creo ningun movimiento.
	         */
	        $es_de_contado = BudgetCobroHelper::es_de_contado($budget);

	        BudgetCobroHelper::validar_para_confirmar($budget);

	        /*
	         * Lo que la venta nacida de un presupuesto se lleva IGUAL que una venta de VENDER
	         * (tanda 2 de la mision vender-lista-obligatoria, 18/9/2026, item A3). Hasta hoy este
	         * INSERT dejaba en el default de la columna tres cosas que `SaleController::store()`
	         * si resuelve:
	         *
	         *  - `seller_id`: quedaba null, asi que la venta no tenia vendedor y no habia comision
	         *    por este camino, aunque el cliente tuviera vendedor asignado. Se resuelve con la
	         *    MISMA regla que el alta (`SaleHelper::get_seller_id_desde()`: cliente → empleado
	         *    que confirma → 0), y mas abajo se crea la comision como hace `attachProperies()`.
	         *    Un presupuesto no elige vendedor, por eso el primer argumento va en null.
	         *  - `terminada_at`: quedaba null con `terminada = 1`. Mismo criterio que el alta
	         *    (`SaleHelper::get_terminada()` / `get_terminada_at()`): sin la extension
	         *    `check_sales` la venta nace terminada y fechada ahora; con ella nace `to_check`,
	         *    sin terminar y sin fecha. Un presupuesto no tiene fecha de entrega.
	         *  - `valor_dolar`: no se copiaba del presupuesto; la venta perdia la cotizacion con la
	         *    que se preciaron sus renglones.
	         */
	        $to_check = UserHelper::hasExtencion('check_sales') ? 1 : 0;

	        $employee_id = SaleHelper::getEmployeeId();

	        $sale = Sale::create(DescuentosEnPreciosEsquemaHelper::quitar_flag_si_no_hay_columna(IvaEnArticulosSinIvaEsquemaHelper::quitar_si_no_hay_columna(ForzarTotalEsquemaHelper::agregar_al_payload([
	            'num' 					=> $ct->num('sales'),
	            'user_id' 				=> UserHelper::userId(),
	            'client_id' 			=> $budget->client_id,
	            'budget_id' 			=> $budget->id,
	            'observations' 			=> $budget->observations,
	            'total' 				=> $budget->total,
	            'address_id' 			=> $budget->address_id,
	            // Pesos si el presupuesto no tiene moneda (item A6, 18/9/2026): `sales.moneda_id` es
	            // nullable y con null ninguna cotizacion aplica. Mismo default que SaleController.
	            'moneda_id' 			=> $budget->moneda_id ? $budget->moneda_id : 1,
	            'discounts_in_services'	=> $budget->discounts_in_services,
	            'surchages_in_services'	=> $budget->surchages_in_services,
	            // La venta que nace del presupuesto se lleva la opcion: sus articulos ya vienen con
	            // el recargo adentro del precio, asi que SaleHelper::getTotalSale() tampoco lo tiene
	            // que volver a sumar (pedido explicito de Lucas).
	            'aplicar_recargos_directo_a_items' => $budget->aplicar_recargos_directo_a_items,
	            // Y la hermana para descuentos (mision descuentos-aplicar-al-precio-del-articulo,
	            // 8/10/2026), por el mismo motivo: los renglones pasan con el precio del presupuesto,
	            // que ya trae el descuento adentro, y la venta no lo tiene que volver a restar.
	            // Entra por la guarda de esquema que envuelve el array: en la ventana del deploy la
	            // columna no existe y confirmar un presupuesto es mostrador normal.
	            'aplicar_descuentos_directo_a_items' => $budget->aplicar_descuentos_directo_a_items,
            	'price_type_id'         => Self::get_price_type_id($budget),
            	'sale_status_id'        => $budget->sale_status_id,
            	// Misma semántica que en SaleController: si no viene definido en el presupuesto, descontar stock por defecto.
            	'discount_stock'        => !is_null($budget->discount_stock) ? ($budget->discount_stock ? 1 : 0) : 1,
            	'iva_aplicado'          => !is_null($budget->iva_aplicado) ? ($budget->iva_aplicado ? 1 : 0) : 1,
            	// Los precios de los renglones pasan tal cual del presupuesto a la venta, asi que la venta
            	// hereda el estado del check "Sumar IVA a los articulos sin IVA" (0 si no estaba).
            	'iva_en_articulos_sin_iva' => !empty($budget->iva_en_articulos_sin_iva) ? 1 : 0,
            	'employee_id'           => $employee_id,
            	'seller_id'             => SaleHelper::get_seller_id_desde(null, $budget->client_id, $employee_id),
            	'valor_dolar'           => $budget->valor_dolar,
	            'save_current_acount' 	=> Self::get_guardar_cuenta_corriente($budget),
	            'to_check'				=> $to_check,
	            'terminada'				=> SaleHelper::get_terminada($to_check, null),
	            'terminada_at'			=> SaleHelper::get_terminada_at($to_check, null),
	            /*
	             * 🔴 LA VENTA NACE DE CONTADO SOLO SI EL PRESUPUESTO LO ES (mision
	             * presupuesto-contado-o-cuenta-corriente, 1/10/2026). Esto levanta PARCIALMENTE la
	             * decision de Lucas del 18/9/2026 ("la venta que nace al confirmar va SIEMPRE a la
	             * cuenta del cliente", tanda 3 de la mision vender-lista-obligatoria), que se tomo
	             * porque el presupuesto no guardaba ningun dato de cobro: una venta de contado sin
	             * metodo de pago ni caja es justo el estado que `SaleController::store()` rechaza con
	             * el 422 `sin_metodo_de_pago`. Ahora el presupuesto GUARDA el reparto, y mas abajo se
	             * adjunta a la venta.
	             *
	             * Sigue siendo 0 para todo presupuesto que no sea de contado: un 1 viejo en la fila SIN
	             * reparto no cambia nada, que es lo que fija `Presupuestos/8_Omitir_cuenta_corriente`.
	             *
	             * ⚠️ TIENE QUE SER 1 ANTES de adjuntar los metodos de pago:
	             * `SaleHelper::attachSelectedPaymentMethods()` solo adjunta si `client_id` es null o la
	             * venta esta omitida. Con el 0 de siempre, el reparto se descartaria en silencio.
	             *
	             * Quien lee este campo es `SaleHelper::va_a_volver_a_la_cuenta_corriente()`
	             * (`save_current_acount && !omitir_en_cuenta_corriente`), desde `create_current_acount()`
	             * mas abajo: con 1 la venta NO entra a la cuenta del cliente.
	             */
                'omitir_en_cuenta_corriente'        => $es_de_contado ? 1 : 0,
	        /*
	         * El monto del total forzado viaja del presupuesto a la venta (mision
	         * forzar-total-por-monto, 17/9/2026).
	         *
	         * 🔴 VA JUNTO CON `total`, EN LA MISMA LINEA CONCEPTUAL. El total del presupuesto ya es
	         * el forzado; si la venta se llevara el total pero no el monto, nadie podria volver a
	         * explicar de donde sale ese numero: el comprobante no tendria renglon de ajuste, el
	         * prorrateo de AFIP facturaria el total sin forzar y cualquier recalculo del back
	         * (`getTotalSale()` al confirmar una venta chequeada) pisaria el total con la suma
	         * pelada de los renglones.
	         *
	         * ⚠️ Y ENTRA POR LA GUARDA DE ESQUEMA. Confirmar un presupuesto no es un caso borde: es
	         * mostrador normal, y es el MISMO circuito que `develop` tapo el 16/9 con la guarda de
	         * `budget_combo`. En la ventana en la que el codigo esta y la columna no, este
	         * `$budget->forzar_total_monto` devuelve null sin error —el atributo no existe— y ese
	         * null viaja igual al INSERT, que revienta con `Unknown column`. Ver
	         * `ForzarTotalEsquemaHelper`.
	         */
	        ], $budget->forzar_total_monto, 'sales'), 'sales'), 'sales'));
	        Self::attachSaleArticles($sale, $budget, $previus_articles);

	        Self::attachSaleServices($sale, $budget);

	        Self::attachSalePromocionVinotecas($sale, $budget);

	        /*
	            🔴 Los descuentos y recargos se adjuntan ANTES que los combos (mision
	            combos-calculados, Parte A2, 30/9/2026). `attachSaleCombos()` calcula el costo del
	            combo con `SaleHelper::getCost()`, que en las cuentas con
	            `aplicar_descuentos_de_venta_a_costos` lee `$sale->discounts` y `$sale->surchages`:
	            con ellos todavia sin adjuntar, el costo del combo saldria sin ajustar, distinto al
	            de los articulos de la misma venta (esos traen el costo ya ajustado del presupuesto).
	            `attachSaleDiscountsAndSurchages()` no depende de nada de lo que se adjunta antes.
	        */
	        Self::attachSaleDiscountsAndSurchages($sale, $budget);

	        Self::attachSaleCombos($sale, $budget);

	        /*
	            🔴 EL `sub_total` DE LA VENTA NACIDA DE UN PRESUPUESTO (mision forzar-total-por-monto,
	            17/9/2026).

	            Hasta hoy `saveSale()` NO escribia esta columna: `sales.sub_total` se escribe solo en
	            `SaleController` (alta y actualizacion), desde el request de VENDER. Una venta nacida
	            de un presupuesto quedaba con `sub_total` en null, y nadie se enteraba porque nadie lo
	            leia.

	            Lo leen los comprobantes, y esta mision los hizo leerlo de verdad. Con null adentro,
	            el ticket de 80mm arranca `total_sale` en 0 e imprime "Total $0", despues
	            "Ajuste -$12   $-12" y despues "Total sin descuentos: $-12"; y la factura A/B imprime
	            "Total Original: $0". O sea: tres renglones sin sentido en EL comprobante del caso de
	            uso, justo en el camino que esta misma mision habilito al arrastrar el monto del
	            presupuesto a la venta.

	            Se calcula con `SaleHelper::get_sub_total()`, que suma los renglones ya adjuntados
	            —articulos, combos, promociones y servicios, con el descuento por linea aplicado— y
	            NO aplica ni descuentos ni recargos de venta ni el forzado. Es exactamente la misma
	            definicion que manda VENDER en el alta, que es lo que hace que el desglose del
	            comprobante cierre: sub_total menos los renglones del medio da el total.

	            ⚠️ Va DESPUES de adjuntar los cuatro tipos de item: antes, la venta todavia no tiene
	            renglones y la suma daria 0.
	        */
	        $sale->sub_total = SaleHelper::get_sub_total($sale);
	        $sale->save();

	        /*
	         * El cobro de contado: se adjuntan los metodos de pago de la venta, con el mismo helper y
	         * en el mismo orden que `SaleHelper::attachProperies()` (antes de la cuenta corriente y de
	         * la caja). Los cheques del reparto se crean aca, con el usuario que confirma. Corre
	         * tambien con `check_sales` (venta `to_check`), como en `SaleController::store()`: ver el
	         * comentario de la caja, mas abajo.
	         */
	        if ($es_de_contado) {
	        	BudgetCobroHelper::adjuntar_cobro_a_la_venta($sale, $budget);
	        }

	        \App\Http\Controllers\Helpers\puntos\PuntosReglaDeVentaHelper::capturar($sale);

	        if (!$sale->to_check) {
	        	SaleHelper::create_current_acount($sale);

	        	/*
	        	 * La comision del vendedor, en el mismo orden que `SaleHelper::attachProperies()`
	        	 * para una venta de VENDER: despues del movimiento de cuenta corriente, porque el
	        	 * motor de Fenix pregunta por `$sale->current_acount` y el estado de la comision
	        	 * (`comisiones\Helper::get_status()`) depende de si la venta entro a la cuenta.
	        	 * Hasta hoy (item A3) no se llamaba, y como ademas `seller_id` quedaba null, un
	        	 * presupuesto confirmado nunca generaba comision. Sin vendedor (0) es un no-op.
	        	 */
	        	SaleHelper::crear_comision($sale);

	        	/*
	        	 * 🔴 EL COBRO DE CONTADO IMPACTA EN CAJA ACA, y solo si la venta NO es `to_check`. Es el
	        	 * mismo bloque, el mismo orden y la misma condicion de `SaleHelper::attachProperies()`:
	        	 * `create_current_acount` (un no-op porque la venta nacio omitida) -> `crear_comision`
	        	 * -> `SaleCajaHelper::check_caja()` (un movimiento de caja por cada fila del pivote con
	        	 * `caja_id`) -> `PuntosAcumulacionHelper::reconciliar_venta()` (una venta de mostrador
	        	 * nunca pasa por la cuenta corriente, que es lo que dispara los puntos para las demas).
	        	 *
	        	 * `adjuntar_cobro_a_la_venta()` ya dejo cargada la relacion `current_acount_payment_methods`,
	        	 * que es lo que `check_caja()` recorre: sin ella no ve ninguna fila y no crea ningun
	        	 * movimiento, sin error.
	        	 *
	        	 * ⚠️ COMO QUEDA CON `check_sales` (venta `to_check = 1`, que no entra a este `if`): los
	        	 * metodos de pago se ADJUNTAN pero NO se crea movimiento de caja en el acto. Es lo que
	        	 * hace `SaleController::store()` para una venta `to_check`. Y se verifico el 1/10/2026
	        	 * que Vender NO lo registra despues: `SaleCajaHelper::check_caja()` se llama desde UN
	        	 * solo lugar --`SaleHelper::attachProperies()`, adentro de `$from_store && !to_check &&
	        	 * !checked`--, y `SaleController::update()`, que es por donde pasa la confirmacion de una
	        	 * venta chequeada, entra con `$from_store = false`. O sea que hoy una venta de contado
	        	 * chequeada NO mueve la caja nunca, ni en Vender ni aca. Es un hueco PREEXISTENTE de
	        	 * Vender que este camino hereda a proposito (la misma plata en el mismo lugar que una
	        	 * venta de mostrador); no se arregla aca. Esta en el informe de la mision.
	        	 */
	        	if ($es_de_contado) {
	        		SaleCajaHelper::check_caja($sale);

	        		PuntosAcumulacionHelper::reconciliar_venta($sale);
	        	}
	        }

	        SaleTotalesHelper::set_total_cost($sale);

	        /*
	         * La ganancia de la venta se persiste igual que en el camino normal
	         * (`SaleHelper::updateOrCreate()`: set_total_cost y enseguida set_sale_ganancia). Hasta
	         * el 17/9/2026 acá solo se llamaba a set_total_cost, asi que TODA venta nacida de un
	         * presupuesto se quedaba con `sales.ganancia` en NULL hasta que algo la tocara.
	         */
	        SaleHelper::set_sale_ganancia($sale);


	        $sale->load('articles');
		    $h = new ArticlePurchaseHelper();
		    $h->set_article_purcase($sale);

        	$ct->sendAddModelNotification('Sale', $sale->id, false);
		}
	}

	/**
	 * La lista de precios con la que nace la venta al confirmar: la del presupuesto, o la del
	 * cliente, o ninguna.
	 *
	 * ⚠️ Un presupuesto viejo sin lista —guardado antes de la mision vender-lista-obligatoria
	 * (17/9/2026), o de una cuenta que no trabaja con listas— confirma con null A PROPOSITO, y aca
	 * no se le exige lista: sus renglones ya se preciaron asi cuando se guardo
	 * (`article_budget.price` viaja tal cual a `article_sale.price` en attachSaleArticles()), y
	 * ponerle una lista ahora diria que la venta se cobro con precios que nadie aplico. La
	 * obligatoriedad vive en el alta y en la edicion (`BudgetController` + `PriceTypeHelper`), que
	 * es donde se eligen los precios.
	 *
	 * 🔴 Y el 0 se lee como "ninguna" en las DOS puntas, presupuesto y cliente, con el mismo
	 * resolvedor que usa el alta: `clients.price_type_id` nace en 0 desde el form generico de
	 * clientes (`src/models/client.js`, `ClientController` lo guarda pelado) y un presupuesto viejo
	 * puede traer 0 por el mismo camino. Hasta el 17/9/2026 esto preguntaba `!is_null` y un 0
	 * pasaba como si fuera una lista: la venta nacia con `price_type_id = 0`, que ningun lector
	 * distingue de "sin lista" pero que tampoco cae al cliente.
	 *
	 * @param  \App\Models\Budget  $budget
	 * @return int|null
	 */
	static function get_price_type_id($budget) {

		return PriceTypeHelper::resolver_price_type_id_para_guardar($budget->price_type_id, $budget->client);
	}

	static function get_guardar_cuenta_corriente($budget) {
		if (UserHelper::hasExtencion('guardad_cuenta_corriente_despues_de_facturar')) {
			if (!is_null($budget->client) && !$budget->client->pasar_ventas_a_la_cuenta_corriente_sin_esperar_a_facturar) {
				return false;
			}
		}
		return true;		
	}

	static function attachSaleArticles($sale, $budget, $previus_articles) {
		
		$has_extencion_check_sales = UserHelper::hasExtencion('check_sales');
		
		foreach($budget->articles as $article) {
			Log::info('Adjuntando '.$article->name.' a la nueva venta');
			Log::info('amount: '.$article->pivot->amount);
			Log::info('cost: '.$article->pivot->cost);
			Log::info('price: '.$article->pivot->price);
			
			$cost = $article->pivot->cost;
			$price = $article->pivot->price;
			$amount = $article->pivot->amount;

			/*
			 * 🔴 NO simplificar esto a "copiar el costo del presupuesto tal cual": el costo guardado en
			 * `article_budget.cost` puede ser el del BULTO sin dividir. Pasó con el presupuesto 411 de
			 * ferretotal (2/9/2026, SPA viejo sin la clave `unidades_individuales`): al confirmarlo el
			 * 25/9 este método lo copió tal cual y la venta 54.499 salió con PRECINTOS a costo 4118,66
			 * y precio 61,78, y TORNILLO C/TANQUE a 4174,98 y 31,31: ganancia negativa.
			 *
			 * Se corrige acá, al pasar a la venta, y NO se toca `article_budget`: el presupuesto queda
			 * como se guardó y lo único que cambia es lo que se le copia a la venta.
			 *
			 * El criterio —`CostoDeLineaDeVentaHelper::corregir_costo_de_bulto_sin_dividir`— se mide
			 * contra el PRECIO DE LA PROPIA LÍNEA y no contra `articles.costo_real` de hoy como valor a
			 * copiar, porque la ficha del artículo cambia después de la venta (mangueras
			 * 3073/3074/3075: costo_real hoy 6,17 contra 388,77 con el que se vendió, margen del 50 %):
			 * "corregir si difiere de la ficha" arreglaría mal una línea sana. La ficha entra SOLO como
			 * desempate de orden de magnitud: el costo guardado tiene que estar más cerca del BULTO que
			 * de la UNIDAD, o si no una pérdida real con ui > 1 (cost 100, price 40, ui 10) se
			 * confundiría con un bulto sin dividir y se "arreglaría" a 10. Una línea ya unitaria pasa
			 * intacta, así que no se divide dos veces. Es una defensa y no reemplaza al saneo del
			 * histórico. Va ANTES de calcular la ganancia de la línea para que ésta salga con el costo
			 * ya corregido.
			 *
			 * Unidades y ficha salen del modelo del artículo, el mismo dato que `getCost()` lee.
			 */
			$cost = CotizacionPorArticuloHelper::datos($article) ? $cost : CostoDeLineaDeVentaHelper::corregir_costo_de_bulto_sin_dividir(
				$cost,
				$price,
				$article->unidades_individuales,
				$article->costo_real
			);

			/*
			 * 🔴 `article_sale.cost` es UNITARIO y `article_sale.ganancia` es el TOTAL de la linea:
			 * la convencion la fijan SaleHelper::attachArticle(), SaleTotalesHelper::set_total_cost()
			 * y ContabilidadRepository::costo_mercaderia_vendida(). Hasta el 17/9/2026 acá se
			 * guardaba (price − cost) SIN multiplicar por la cantidad, asi que TODA venta nacida de
			 * un presupuesto tenia la ganancia de linea dividida por la cantidad. Y el presupuesto
			 * es el camino dominante de las ventas en ferretotal.
			 */
        	$ganancia = ((float)$price - (float)$cost) * (float)$amount;

			/*
			 * 🔴 La base (`price_sin_recargos_de_venta`) viaja CON el precio (mision
			 * recargos-en-precios-editable, 28/9/2026). El `price` pasa tal cual del presupuesto a
			 * la venta, y la venta hereda `aplicar_recargos_directo_a_items` (ver `saveSale()`):
			 * si el precio trae el recargo adentro, lo sigue trayendo. Sin la base, la venta que
			 * nace de un presupuesto con la opcion prendida quedaria bloqueada en VENDER desde el
			 * primer segundo, aunque el presupuesto no lo estuviera. Lo mismo en los tres
			 * `attachSale*` de abajo.
			 *
			 * 🔴 Y LO MISMO PARA LA BASE DE DESCUENTOS (`price_sin_descuentos_de_venta`, el precio
			 * original; mision descuentos-aplicar-al-precio-del-articulo, 8/10/2026), que viaja en los
			 * cuatro `attachSale*` por su propia guarda de esquema, anidada con la de recargos.
			 */
			/*
			 * 🔴 La VARIANTE del renglon pasa a la venta (mision presupuestos-con-variantes,
			 * 8/10/2026). Hasta hoy el presupuesto no la guardaba, y la venta nacia con el articulo
			 * padre: perdia "Talle M" y el stock salia del articulo y no de cada variante en la
			 * sucursal. Con la variante, la venta queda igual que una de VENDER (mismas dos columnas
			 * de `article_sale`), y el borrado, las devoluciones y la edicion ya la manejan.
			 *
			 * Un presupuesto viejo (o uno guardado en la ventana del deploy, sin las columnas) trae
			 * null: la venta y el stock quedan exactamente como siempre.
			 */
			$variante = Self::variante_para_la_venta($article);

			$datos_cotizados = DescuentosEnPreciosEsquemaHelper::agregar_al_pivot(RecargosEnPreciosEsquemaHelper::agregar_al_pivot([
				'amount'			=> $amount,
				'checked_amount'	=> Self::get_checked_amount($has_extencion_check_sales, $article),
				'price'	    		=> $price,
				'cost'	    		=> $cost,
				'ganancia'	    	=> $ganancia,
				'price_type_personalizado_id'	    		=> $article->pivot->price_type_personalizado_id,
				'discount'			=> $article->pivot->bonus,
				'name'				=> $article->pivot->name,
				'article_variant_id'	=> $variante['article_variant_id'],
				'variant_description'	=> $variante['variant_description'],
			], RecargosEnPreciosEsquemaHelper::base_del_pivot($article->pivot), 'article_sale'), DescuentosEnPreciosEsquemaHelper::base_del_pivot($article->pivot), 'article_sale');
			$sale->articles()->attach($article->id, CotizacionPorArticuloHelper::agregar($datos_cotizados, $article, 'article_sale'));

			Log::info('sale articles:');
			Log::info($sale->articles);

			// Solo descontar stock de artículos si la venta lleva discount_stock (como en flujo de SaleHelper).
			if (!$has_extencion_check_sales && (bool) $sale->discount_stock) {

            	ArticleHelper::discountStock($article->id, $article->pivot->amount, $sale, [], false, $variante['article_variant_id']);
			}
		}
	}

	/**
	 * La variante con la que un renglon del presupuesto pasa a la venta (mision
	 * presupuestos-con-variantes, 8/10/2026).
	 *
	 * Se lee del pivot con `isset`: sin las columnas (ventana del deploy) no vienen y el renglon va
	 * sin variante, como siempre. Y se revalida contra la base: si la variante se borro desde que
	 * se guardo el presupuesto (no tienen papelera), el stock no se puede descontar de una variante
	 * que no existe y sale del articulo, como un renglon sin variante; la descripcion se conserva
	 * para que la venta diga lo mismo que el presupuesto.
	 *
	 * @param  \App\Models\Article  $article  Renglon del presupuesto, con `pivot`.
	 * @return array  ['article_variant_id' => int|null, 'variant_description' => string|null]
	 */
	static function variante_para_la_venta($article) {

		$article_variant_id = VarianteEnPresupuestoEsquemaHelper::variante_del_pivot($article->pivot);
		$variant_description = VarianteEnPresupuestoEsquemaHelper::descripcion_del_pivot($article->pivot);

		if (
			!is_null($article_variant_id)
			&& !ArticleVariant::where('id', $article_variant_id)->where('article_id', $article->id)->exists()
		) {

			Log::info('attachSaleArticles: la variante '.$article_variant_id.' del presupuesto ya no existe, el renglon '.$article->id.' pasa a la venta sin variante.');

			$article_variant_id = null;
		}

		return [
			'article_variant_id'	=> $article_variant_id,
			'variant_description'	=> $variant_description,
		];
	}

	static function attachSalePromocionVinotecas($sale, $budget) {

		foreach($budget->promocion_vinotecas as $promo) {
			
			$sale->promocion_vinotecas()->attach($promo->id, DescuentosEnPreciosEsquemaHelper::agregar_al_pivot(RecargosEnPreciosEsquemaHelper::agregar_al_pivot([
				'amount'			=> $promo->pivot->amount,
				'price'	    		=> $promo->pivot->price,
			], RecargosEnPreciosEsquemaHelper::base_del_pivot($promo->pivot), 'promocion_vinoteca_sale'), DescuentosEnPreciosEsquemaHelper::base_del_pivot($promo->pivot), 'promocion_vinoteca_sale'));

			$promo_array = [
				'id'		=> $promo->id,
				'amount'	=> $promo->pivot->amount,
			];

			if ((bool) $sale->discount_stock) {
				PromocionVinotecaHelper::discount_stock_promocion_vinoteca($sale, $promo_array);
			}
		}
	}

	/**
	 * Pasa los combos del presupuesto a la venta que nace al confirmarlo
	 * (mision combos-y-rangos-de-precio, 16/9/2026).
	 *
	 * 🔴 ACA ES DONDE EL MOLDE DE `promocion_vinoteca` NO SE COPIA, y no es un detalle de estilo.
	 * `attachSalePromocionVinotecas()` descuenta el stock de la promo MISMA
	 * (`promocion_vinotecas.stock`), porque una promo de vinoteca es un articulo virtual con stock
	 * propio. Un combo no tiene stock: es una receta. Lo que se descuenta es el stock de CADA
	 * articulo componente, multiplicado por la cantidad de combos.
	 *
	 * Ese descuento ya existe y es el mismo que usa VENDER: `sale\ComboHelper::discount_articles_stock()`,
	 * llamado desde `SaleHelper::attachCombos()`. Se reusa tal cual —no se escribe un descuento
	 * nuevo— justamente para que confirmar un presupuesto y guardar una venta muevan el stock de la
	 * misma manera. Dos implementaciones del mismo descuento es la receta para que la auditoria de
	 * stock no cierre por un lado y si por el otro.
	 *
	 * El helper espera el renglon del combo TAL COMO LLEGA DE VENDER, o sea un array con
	 * `articles[].pivot.amount`, no un modelo Eloquent. Por eso se traduce acá: es el unico lugar
	 * donde el combo viene de la base (relacion `combos.articles` del presupuesto) en vez de venir
	 * del payload.
	 *
	 * El gate de `discount_stock` NO se repite acá: `discount_articles_stock()` ya mira
	 * `!$sale->to_check && !$sale->checked && (bool)$sale->discount_stock`. Duplicarlo afuera es
	 * pedir que un dia los dos chequeos se desincronicen.
	 *
	 * `$previus_combos` va en null a proposito: la venta se acaba de crear en `saveSale()`, asi que
	 * no hay cantidad previa contra la cual calcular una diferencia.
	 *
	 * 🔴 Los combos salen por `ComboEsquemaHelper` y no por `$budget->combos`: en un cliente que
	 * todavia no corrio la migracion de `budget_combo`, tocar la relacion aca dejaria sin poder
	 * CONFIRMAR ningun presupuesto, que es lo que le da la venta al comercio.
	 *
	 * @param  \App\Models\Sale    $sale
	 * @param  \App\Models\Budget  $budget
	 * @return void
	 */
	static function attachSaleCombos($sale, $budget) {

		foreach (ComboEsquemaHelper::combos_del_presupuesto($budget) as $combo) {

			/*
				`created_at` a mano, igual que su gemelo `SaleHelper::attachCombos()`
				(SaleHelper.php:1304). `Sale::combos()` NO declara `withTimestamps()`, asi que
				Eloquent no escribe la columna solo: los combos que entraban por confirmacion de
				presupuesto quedaban con `combo_sale.created_at` en NULL y los que entraban por
				VENDER no. Dos filas de la misma tabla, una fechada y la otra no, segun por que
				puerta entro la venta.
			*/
			$sale->combos()->attach($combo->id, DescuentosEnPreciosEsquemaHelper::agregar_al_pivot(RecargosEnPreciosEsquemaHelper::agregar_al_pivot([
				'amount'			=> $combo->pivot->amount,
				'price'	    		=> $combo->pivot->price,
				/*
					🔴 El costo del combo se calcula ACA, al confirmar (mision combos-calculados,
					Parte A2, 30/9/2026): `budget_combo` no guarda costo, asi que no hay nada que
					copiar. Es el costo VIGENTE del combo en este momento —componentes y costos de
					hoy—, el mismo criterio con el que un articulo sin costo guardado se cotiza al
					confirmar, y queda congelado en la venta. Lo decide el servidor
					(`ComboCostoDeVentaHelper`), igual que en `SaleHelper::attachCombos()`.
				*/
				'cost'				=> ComboCostoDeVentaHelper::costo_unitario($sale, $combo->id),
				'created_at'		=> Carbon::now(),
			], RecargosEnPreciosEsquemaHelper::base_del_pivot($combo->pivot), 'combo_sale'), DescuentosEnPreciosEsquemaHelper::base_del_pivot($combo->pivot), 'combo_sale'));

			$articles_array = [];

			foreach ($combo->articles as $article) {

				$articles_array[] = [
					'id'		=> $article->id,
					'pivot'		=> [
						'amount'	=> $article->pivot->amount,
					],
				];
			}

			$combo_array = [
				'id'		=> $combo->id,
				'name'		=> $combo->name,
				'amount'	=> $combo->pivot->amount,
				'articles'	=> $articles_array,
			];

			ComboHelper::discount_articles_stock($sale, $combo_array, null);
		}
	}

	static function attachSaleServices($sale, $budget) {
		
		foreach($budget->services as $service) {
			
			$sale->services()->attach($service->id, DescuentosEnPreciosEsquemaHelper::agregar_al_pivot(RecargosEnPreciosEsquemaHelper::agregar_al_pivot([
				'amount'			=> $service->pivot->amount,
				'price'	    		=> $service->pivot->price,
			], RecargosEnPreciosEsquemaHelper::base_del_pivot($service->pivot), 'sale_service'), DescuentosEnPreciosEsquemaHelper::base_del_pivot($service->pivot), 'sale_service'));

		}
	}

	static function get_checked_amount($has_extencion_check_sales, $article) {
		$checked_amount = null;
		if ($has_extencion_check_sales) {
			$stock_actual = $article->stock;
			if ($article->pivot->amount > $stock_actual) {
				if ($stock_actual < 0) {
					$checked_amount = 0;
				} else {
					$checked_amount = $stock_actual;
				}
			}
		}
		return $checked_amount;
	}

	static function attachSaleDiscountsAndSurchages($sale, $budget) {
		foreach ($budget->discounts as $discount) {
			$sale->discounts()->attach($discount->id, [
				'percentage'	=> $discount->pivot->percentage,
			]);
		}
		foreach ($budget->surchages as $surchage) {
			$sale->surchages()->attach($surchage->id, [
				'percentage'	=> $surchage->pivot->percentage,
			]);
		}
	}

	static function saveCurrentAcount($budget) {
		$debe = Self::getTotal($budget);
        $current_acount = CurrentAcount::create([
            'detalle'     => 'Presupuesto N°'.$budget->num,
            'debe'        => $debe,
            'status'      => 'sin_pagar',
            'client_id'   => $budget->client_id,
            'budget_id'   => $budget->id,
            'description' => null,
            'created_at'  => Carbon::now(),
        ]);
        Log::info('Se actualizo saldo a '.$debe);
        $current_acount->saldo = Numbers::redondear(CurrentAcountHelper::getSaldo('client', $budget->client_id, $current_acount) + $debe);
        $current_acount->save();
	}

	static function deleteCurrentAcount($budget) {
		$current_acount = CurrentAcount::where('budget_id', $budget->id)
										->first();
		if (!is_null($current_acount)) {
			$current_acount->delete();
			return true;
		}
		return false;
	}

	static function deleteSale($budget) {
		// Obtiene la venta asociada al presupuesto si existe
		$sale = Sale::where('budget_id', $budget->id)
										->first();
		if (!is_null($sale)) {
			Log::info(Auth()->user()->name.' va a eliminar la venta N° '.$sale->num.' por actualizar el presupuesto N° '.$budget->num);
			$ct = new SaleController();
			// Se pasa un Request vacío porque la venta se regenera por el update del presupuesto.
			// Desde el 9/12/2026 destroy() compensa la caja por defecto: si la venta movió plata se
			// saca de la caja, y si no movió nada (el caso normal acá) no hace nada.
			$respuesta = $ct->destroy(new Request(), $sale->id);

			/*
				🔴 destroy() puede NEGARSE sin lanzar (una venta facturada o incluida en una
				consolidada facturada responde 422 desde el 5/10/2026, misión
				venta-facturada-no-se-borra). Tirar esa respuesta dejaba al presupuesto siguiendo como
				si la venta se hubiera borrado. Se lanza: los que llegan acá (anular() y checkStatus(),
				desde store(), update() y duplicate()) corren adentro de una transacción y la revierten.
			*/
			$motivo = DeleteModelsHelper::motivo_de_rechazo($respuesta);

			if (!is_null($motivo)) {
				throw new \Exception($motivo);
			}

			// $sale->delete();
			return true;
		}
		return false;
	}

	static function getTotal($budget) {
		$total = 0;
		$budget->load('articles');
		$budget->load('promocion_vinotecas');
		$budget->load('services');

		/*
			🔴 El `load('combos')` va adentro de la guarda y no afuera: `load()` dispara la consulta
			en el acto, asi que en un cliente que todavia no corrio la migracion de `budget_combo`
			esta linea sola tumbaba el alta y el update de CUALQUIER presupuesto, tuviera combos o
			no. Preguntar despues no sirve: la consulta ya salio.
		*/
		if (ComboEsquemaHelper::hay_tabla()) {
			$budget->load('combos');
		}

		/*
			🔴 LA GUARDA QUE NO SE PUEDE SIMPLIFICAR: con `aplicar_recargos_directo_a_items`
			activo, el precio que viaja en el pivot YA TIENE EL RECARGO ADENTRO.

			Es la opcion "aplicar los recargos de esta venta directamente a los precios de los
			articulos" de VENDER: la SPA recarga cada `price` renglon por renglon y manda un
			`total` que NO vuelve a sumar el recargo. Si aca los `foreach ($budget->surchages ...)`
			corren igual, el recargo se aplica DOS VECES, la diferencia contra `$budget->total`
			se pasa del margen de 3 de `BudgetController::store()` y el guardado muere con
			"El total del presupuesto no corresponde con los productos ingresados" (500).

			Los DESCUENTOS se siguen aplicando con ESTA opcion: el precio del pivot no los trae adentro
			por ella. Solo dejan de aplicarse cuando su propia opcion hermana, de descuentos
			(`aplicar_descuentos_directo_a_items`), esta activa: es la guarda `$aplicar_discounts` de
			mas abajo. Cada opcion gobierna SU ajuste.

			Misma guarda, mismo motivo y mismo estilo que `SaleHelper::getTotalSale()`, que es
			donde este comportamiento ya estaba resuelto del lado de las ventas.
		*/
		$aplicar_surchages = !$budget->aplicar_recargos_directo_a_items;

		/*
			🔴 Y LA GUARDA GEMELA PARA LOS DESCUENTOS (mision descuentos-aplicar-al-precio-del-articulo,
			8/10/2026): con `aplicar_descuentos_directo_a_items` el precio que viaja en el pivot YA TIENE
			EL DESCUENTO ADENTRO, y el `total` que manda la SPA no lo vuelve a restar. Si aca los cuatro
			`foreach ($budget->discounts ...)` corren igual, el descuento se resta DOS VECES, la
			diferencia contra `$budget->total` se pasa del margen de 3 de `BudgetController::store()` y
			el guardado muere con "El total del presupuesto no corresponde con los productos
			ingresados" (500) —o, peor, en una edicion, se guarda un presupuesto que al confirmarse
			nace con el descuento restado dos veces—.

			Envuelve a LOS CUATRO buckets (articulos, promociones, combos y servicios), como la de
			recargos. En los servicios, el descuento solo viaja adentro con `discounts_in_services`; sin
			esa opcion no esta adentro NI se resta al pie, que es lo que ya hacia el `if` de servicios.
			No "simplificar" sacando un bucket de esta guarda.
		*/
		$aplicar_discounts = !$budget->aplicar_descuentos_directo_a_items;

		foreach ($budget->articles as $article) {
			$total_article = Self::totalArticle($article);

			if ($aplicar_discounts) {
				foreach ($budget->discounts as $discount) {
					$total_article -= $discount->pivot->percentage * $total_article / 100;
				}
			}
			if ($aplicar_surchages) {
				foreach ($budget->surchages as $surchage) {
					$total_article += $surchage->pivot->percentage * $total_article / 100;
				}
			}

			$total += $total_article;
		}

		foreach ($budget->promocion_vinotecas as $promo) {
			$total_article = Self::totalArticle($promo);

			if ($aplicar_discounts) {
				foreach ($budget->discounts as $discount) {
					$total_article -= $discount->pivot->percentage * $total_article / 100;
				}
			}
			if ($aplicar_surchages) {
				foreach ($budget->surchages as $surchage) {
					$total_article += $surchage->pivot->percentage * $total_article / 100;
				}
			}

			$total += $total_article;
		}

		/*
			Combos (mision combos-y-rangos-de-precio, 16/9/2026).

			🔴 ESTE BUCLE ES EL QUE CIERRA EL 500. Hasta hoy un combo cargado en VENDER con "guardar
			como presupuesto" tildado viajaba adentro del `total` del payload pero se descartaba de
			las claves que el back leia: `getTotal()` no lo encontraba, la diferencia se pasaba del
			margen de 3 de `BudgetController::store()` y el guardado moria con "El total del
			presupuesto no corresponde con los productos ingresados". El vendedor no veia "el combo
			no se guardo": veia un total descuadrado que no explicaba nada.

			La regla que aplica es EXACTAMENTE la de los otros tres buckets, ni mas ni menos: los
			descuentos siempre, los recargos solo si `$aplicar_surchages`. Con
			`aplicar_recargos_directo_a_items` activo el precio del pivot YA TRAE el recargo adentro
			y volver a sumarlo lo aplicaria dos veces —el mismo bug, en el mismo lugar, para otro
			tipo de item—. Ver el comentario largo de arriba de `$aplicar_surchages`.

			El bucket entra por `ComboEsquemaHelper`: sin la tabla `budget_combo` es un bucket
			vacio, que es exactamente lo que vale para un cliente que todavia no puede tener ningun
			combo presupuestado.
		*/
		foreach (ComboEsquemaHelper::combos_del_presupuesto($budget) as $combo) {
			$total_combo = Self::totalArticle($combo);

			if ($aplicar_discounts) {
				foreach ($budget->discounts as $discount) {
					$total_combo -= $discount->pivot->percentage * $total_combo / 100;
				}
			}
			if ($aplicar_surchages) {
				foreach ($budget->surchages as $surchage) {
					$total_combo += $surchage->pivot->percentage * $total_combo / 100;
				}
			}

			$total += $total_combo;
		}

		foreach ($budget->services as $service) {
			$total_service = Self::totalArticle($service);

			if ($budget->discounts_in_services && $aplicar_discounts) {
				foreach ($budget->discounts as $discount) {
					$total_service -= $discount->pivot->percentage * $total_service / 100;
				}
			}

			if ($budget->surchages_in_services && $aplicar_surchages) {
				foreach ($budget->surchages as $surchage) {
					$total_service += $surchage->pivot->percentage * $total_service / 100;
				}
			}

			$total += $total_service;
		}

		/*
			EL AJUSTE POR METODO DE PAGO, DESPUES DE TODO LO DE ARRIBA Y ANTES DEL FORZADO (mision
			presupuesto-contado-o-cuenta-corriente, 1/10/2026).

			Un presupuesto "de contado" guarda el reparto de metodos de pago, y las filas traen el
			descuento (transferencia) o el recargo (cuotas) de cada metodo. El `total` que manda la
			SPA ya es el NETO, con ese ajuste adentro. Sin sumarlo aca, la validacion de
			`BudgetController::store()` --este metodo contra `budgets.total`, margen de 3-- cortaria
			con "El total del presupuesto no corresponde con los productos ingresados" en cuanto el
			ajuste pasara de 3 pesos, y el PDF imprimiria un "Total:" distinto al de la pantalla.

			El orden es el de la pantalla de Vender: descuentos y recargos de venta -> metodos de
			pago (modal) -> forzado. Por eso va aca y no despues de `aplicar_forzar_total_monto()`: el
			monto del forzado esta definido contra el total que el vendedor VIO, que ya trae el ajuste.

			Es cero para un presupuesto que no es de contado --que es casi todos--, incluso para uno
			con filas colgadas en la columna: ver `BudgetCobroHelper::ajuste_por_metodos_de_pago()`.
		*/
		$total += BudgetCobroHelper::ajuste_por_metodos_de_pago($budget);

		/*
			EL TOTAL FORZADO, ULTIMO Y SOBRE EL TOTAL COMPLETO (mision forzar-total-por-monto,
			17/9/2026). Mismo lugar y mismo motivo que en `SaleHelper::getTotalSale()`: el monto es
			la diferencia contra el total que vio el vendedor en pantalla, asi que aplicarlo antes
			de los descuentos y recargos haria que esos porcentajes cayeran tambien sobre el.

			🔴 ESTA LINEA ES LA QUE DEJA GUARDAR UN PRESUPUESTO CON EL TOTAL FORZADO. Los dos
			llamadores de arriba —`BudgetController::store()` y `::duplicate()`— comparan lo que
			devuelve este metodo contra `budgets.total` y cortan con "El total del presupuesto no
			corresponde con los productos ingresados" si difieren en mas de 3. Con un total forzado,
			`budgets.total` ES el forzado; sin sumar el monto aca, la diferencia seria exactamente
			el monto del forzado y el guardado moriria con un 500 que no nombra la causa. Es el
			mismo defecto que ya tuvieron los combos (ver el bucle de combos, mas arriba) y el
			recargo directo a items: un bucket que entra en el `total` del payload pero no en esta
			cuenta.

			Y ademas hace que la cuenta corriente reciba el numero correcto: `saveCurrentAcount()`
			usa este mismo metodo para el `debe` del presupuesto.
		*/
		$total = SaleHelper::aplicar_forzar_total_monto($budget, $total);

		return $total;
	}

	static function totalArticle($article, $con_descuentos = true) {
		$total = $article->pivot->price * $article->pivot->amount;
		if (!is_null($article->pivot->bonus) && $con_descuentos) {
			$total -= $total * (float)$article->pivot->bonus / 100;
		}
		Log::info('sumando '.$total. ' de '.$article->name);
		return $total;
	}

	static function attachArticles($budget, $articles, $from_update = false) {
		/**
		 * Snapshot de los nombres personalizados por linea ANTES del detach.
		 * Se usa para preservarlos cuando el payload entrante no trae la senal
		 * name_vender_personalizado (ej: el form generico del modulo Presupuestos,
		 * que re-adjunta los articulos sin ese dato). Sin esto, guardar o confirmar
		 * desde ese form pisaria el nombre personalizado a null.
		 */
		$existing_names = [];
		foreach ($budget->articles as $existing_article) {
			$existing_names[$existing_article->id] = $existing_article->pivot->name;
		}
		/*
		 * Y el snapshot de las bases (precio sin recargos de venta), con el mismo motivo y en el
		 * mismo momento: ver `base_para_renglon()`.
		 */
		$bases_guardadas = Self::snapshot_de_bases($budget->articles);
		/*
		 * Y el de las variantes (mision presupuestos-con-variantes, 8/10/2026), por el mismo motivo:
		 * ver `variante_del_renglon()`.
		 */
		$variantes_guardadas = Self::snapshot_de_variantes($budget->articles);
		$fotos_cotizacion = $budget->articles->all();
		$budget->articles()->detach();
		foreach ($articles as $article) {
			$article = CotizacionPorArticuloHelper::preservar($article, $fotos_cotizacion);
			$id = (int)$article['id'];

			// $amount = array_key_exists('amount', $article) ? $article['amount'] : $article['pivot']['amount'];
			// $bonus = array_key_exists('bonus', $article) ? $article['bonus'] : $article['pivot']['bonus'];
			// $location = array_key_exists('location', $article) ? $article['location'] : $article['pivot']['location'];
			// $price = array_key_exists('price', $article) ? $article['price'] : $article['pivot']['price'];

			if (
				isset($article['pivot'])
				&& is_array($article['pivot'])
			) {

				$amount = $article['pivot']['amount'];
				$bonus = $article['pivot']['bonus'];
				$location = $article['pivot']['location'];
				$price = $article['pivot']['price'];

				/*
				 * La base se busca primero AL LADO DEL PRECIO (en `pivot`, que es donde la pone
				 * VENDER al actualizar un renglon ya cargado) y despues en la raiz, por tolerancia.
				 */
				$niveles_de_la_base = [$article['pivot'], $article];
			} else {

				$amount = $article['amount'];
				$bonus = $article['bonus'];
				$location = $article['location'];
				$price = $article['price'];

				$niveles_de_la_base = [$article];
			}

			$bases = Self::bases_para_renglon($niveles_de_la_base, $id, $price, $bases_guardadas);
			
			$cost = SaleHelper::getCost($budget, $article);

			/*
			 * La lista por linea (rangos por cantidad), plano primero y despues en `pivot`
			 * (mision vender-lista-obligatoria, 17/9/2026). Hasta hoy se leia SOLO de `pivot`, y el
			 * alta desde VENDER (`vender_presupuestos.js::crear()`) manda el articulo plano, con la
			 * clave en la raiz: la lista por linea se perdia al guardar el presupuesto. En la
			 * actualizacion y en el form generico viaja bajo `pivot`, con el 0 con que nacen los
			 * items de VENDER, y ese 0 se guardaba tal cual: al confirmar llegaba a `article_sale`,
			 * donde `SaleHelper::get_price_type_personalizado()` nunca escribe un 0. Se normaliza
			 * con ESE mismo helper (0 y '' son null) para que las dos tablas digan lo mismo.
			 */
			$price_type_personalizado_id = SaleHelper::get_price_type_personalizado($article);

			if (is_null($price_type_personalizado_id) && isset($article['pivot']) && is_array($article['pivot'])) {
				$price_type_personalizado_id = SaleHelper::get_price_type_personalizado($article['pivot']);
			}
			
			/*
			 * 🔴 `status` con `isset` (mision presupuestos-con-variantes, 8/10/2026): la fila de una
			 * variante elegida POR NOMBRE en el buscador de VENDER (`VenderSearchHelper::build_row`)
			 * no trae `status`, y el `$article['status']` pelado tumbaba el alta con un 500
			 * ("Undefined index: status"). Y las tres claves que se copian, solo si vinieron: la SPA
			 * no las manda en el renglon (solo `name`), y un indice ausente era el mismo 500. Una
			 * clave que no vino no pisa lo que el articulo ya tiene.
			 */
			$variante = Self::variante_del_renglon($article, $id, $amount, $price, $variantes_guardadas);

			if (isset($article['status']) && $article['status'] == 'inactive' && $id > 0) {
				$art = Article::find($article['id']);

				if (!is_null($art)) {

					/*
						El `name` NO se copia si el renglon trae variante: la fila de una variante
						elegida en el buscador (`VenderSearchHelper::build_row`) trae como `name` el de
						la variante ("Remera Talle M"), y eso pisaria el nombre del articulo padre.
					*/
					$campos = Self::renglon_trae_variante($article) ? ['bar_code', 'provider_code'] : ['bar_code', 'provider_code', 'name'];

					foreach ($campos as $campo) {

						if (array_key_exists($campo, $article)) {
							$art->{$campo} = $article[$campo];
						}
					}

					$art->save();
				}
			}

			/**
			 * Si el payload trae la senal name_vender_personalizado (flujo de VENDER y de
			 * duplicar), se respeta la edicion, incluyendo limpiar el nombre. Si NO la trae
			 * (form generico del modulo Presupuestos, que no maneja el nombre por linea),
			 * se preserva el nombre ya guardado para no pisarlo a null.
			 */
			if (array_key_exists('name_vender_personalizado', $article)) {
				$pivot_name = SaleHelper::get_custom_name_for_pivot($article);
			} else {
				$pivot_name = isset($existing_names[$id]) ? $existing_names[$id] : null;
			}
			/*
			 * La variante entra por su guarda de esquema: sin las columnas (ventana del deploy) el
			 * pivot queda exactamente como antes.
			 */
			$datos_cotizados = VarianteEnPresupuestoEsquemaHelper::agregar_al_pivot(DescuentosEnPreciosEsquemaHelper::agregar_al_pivot(RecargosEnPreciosEsquemaHelper::agregar_al_pivot([
									'amount' 	=> $amount,
									'price' 	=> $price,
									'cost' 		=> $cost,
									'bonus' 	=> $bonus,
									'location' 	=> $location,
									'price_type_personalizado_id' 	=> $price_type_personalizado_id,
									'name' 		=> $pivot_name,
								], $bases['recargos'], 'article_budget'), $bases['descuentos'], 'article_budget'), $variante['article_variant_id'], $variante['variant_description']);
			$budget->articles()->attach($article['id'], CotizacionPorArticuloHelper::agregar($datos_cotizados, $article, 'article_budget'));
		}
	}

	/**
	 * Foto de las variantes guardadas de los renglones de articulo del presupuesto, ANTES del
	 * `detach()` (mision presupuestos-con-variantes, 8/10/2026).
	 *
	 * `id => [ ['price' => ..., 'amount' => ..., 'article_variant_id' => ..., 'variant_description' => ..., 'usada' => false], ... ]`:
	 * una LISTA por id, como `snapshot_de_bases()`, porque el mismo articulo esta varias veces (una
	 * por variante, o varias filas de "varios precios"). Sin las columnas (ventana del deploy) el
	 * pivot no las trae y cada fila queda sin variante: preservar no tiene nada que preservar.
	 *
	 * Las filas usadas se MARCAN (`usada`) en vez de sacarse: la decision de si una terna es ambigua
	 * se toma mirando TODAS las filas guardadas, usadas o no (ver `variante_del_renglon()`).
	 *
	 * @param  \Illuminate\Support\Collection|array  $renglones  Articulos con `pivot` cargado.
	 * @return array
	 */
	static function snapshot_de_variantes($renglones) {

		$snapshot = [];

		foreach ($renglones as $renglon) {

			$snapshot[$renglon->id][] = [
				'price'					=> $renglon->pivot->price,
				'amount'				=> $renglon->pivot->amount,
				'article_variant_id'	=> VarianteEnPresupuestoEsquemaHelper::variante_del_pivot($renglon->pivot),
				'variant_description'	=> VarianteEnPresupuestoEsquemaHelper::descripcion_del_pivot($renglon->pivot),
				'usada'					=> false,
			];
		}

		return $snapshot;
	}

	/**
	 * La variante (`article_variant_id` + `variant_description`) con la que se re-adjunta un renglon
	 * de articulo del presupuesto (mision presupuestos-con-variantes, 8/10/2026).
	 *
	 * ─────────────────────────────────────────────────────────────────────────────
	 *  🔴 CLAVE AUSENTE NO ES LO MISMO QUE CLAVE EN 0, IGUAL QUE EN `base_para_renglon()`
	 * ─────────────────────────────────────────────────────────────────────────────
	 *
	 *  - Con la clave `article_variant_id` (en la RAIZ primero, que es donde la pone VENDER en el
	 *    alta y en la edicion; despues en `pivot`, que es donde la trae el form generico del modulo
	 *    Presupuestos cuando re-manda el pivot que leyo): manda lo que vino. null, 0 y '' son "sin
	 *    variante" (`ArticleHelper::misma_variante`).
	 *  - SIN la clave en ningun nivel (la SPA vieja, que la PWA tarda uno o dos releases en
	 *    actualizar, o un form que no re-manda el pivot entero): se PRESERVA la variante guardada de
	 *    ese renglon, emparejando por id + precio + cantidad, PERO SOLO SI NO HAY AMBIGUEDAD (abajo).
	 *    Sin pareja (el renglon cambio), queda sin variante: es el modo de falla de antes de esta
	 *    mision, no uno nuevo.
	 *
	 * La variante que vino se VALIDA: tiene que existir y ser de ESE articulo. Si no, el renglon va
	 * sin id de variante (confirmarlo descontaria el stock de una variante ajena). La descripcion sale
	 * de la variante, no del request. Si la variante que vino YA NO EXISTE pero es la que este renglon
	 * tenia guardada (se borro despues de guardar: las variantes no tienen papelera), se conserva la
	 * descripcion guardada — y si el presupuesto es nuevo (un duplicado), la `variant_description` que
	 * viaja en el mismo nivel del payload. Es lo unico que se toma del payload: con la variante viva,
	 * manda la descripcion de la variante.
	 *
	 * La preservada tambien se revalida: si la variante ya no existe, el renglon queda sin id de
	 * variante pero CONSERVA la descripcion guardada, que es lo que el vendedor presupuesto y lo que
	 * se imprime.
	 *
	 * @param  array   $article   El renglon tal cual llega en el payload.
	 * @param  int     $id        Id del articulo.
	 * @param  mixed   $amount    La cantidad con la que se va a re-adjuntar.
	 * @param  mixed   $price     El precio con el que se va a re-adjuntar.
	 * @param  array   $snapshot  De `snapshot_de_variantes()`, por referencia.
	 * @return array   ['article_variant_id' => int|null, 'variant_description' => string|null]
	 */
	static function variante_del_renglon($article, $id, $amount, $price, &$snapshot) {

		$sin_variante = ['article_variant_id' => null, 'variant_description' => null];

		$niveles = [$article];

		if (isset($article['pivot']) && is_array($article['pivot'])) {
			$niveles[] = $article['pivot'];
		}

		foreach ($niveles as $nivel) {

			if (!array_key_exists('article_variant_id', $nivel)) {
				continue;
			}

			$article_variant_id = $nivel['article_variant_id'];

			/*
				Sin variante. La descripcion del mismo nivel se respeta: es la de un renglon cuya
				variante se borro (el form generico re-manda el pivot que leyo, y el duplicado manda
				la del origen). VENDER no la manda en el renglon, asi que ahi queda null.
			*/
			if (ArticleHelper::misma_variante($article_variant_id, null)) {
				return ['article_variant_id' => null, 'variant_description' => Self::descripcion_del_nivel($nivel)];
			}

			$variante = ArticleVariant::where('id', (int) $article_variant_id)
										->where('article_id', $id)
										->first();

			if (is_null($variante)) {

				Log::info('attachArticles presupuesto: la variante '.$article_variant_id.' no es del articulo '.$id.' (o ya no existe), el renglon va sin variante.');

				return [
					'article_variant_id'	=> null,
					'variant_description'	=> Self::descripcion_de_variante_borrada($id, (int) $article_variant_id, $nivel, $snapshot),
				];
			}

			return [
				'article_variant_id'	=> $variante->id,
				'variant_description'	=> $variante->variant_description,
			];
		}

		if (!isset($snapshot[$id])) {
			return $sin_variante;
		}

		/*
			🔴 LAS CANDIDATAS SE MIRAN TODAS JUNTAS, NO SE AGARRA LA PRIMERA.

			Con talles al mismo precio y la misma cantidad —lo normal: Remera M x1 y Remera L x1 a
			300— hay DOS filas guardadas con la misma terna (id, precio, cantidad), y el renglon que
			llega no dice de cual es. Quedarse con la primera le daba a la L la variante de la M
			(la SPA vieja borra la M y manda solo la L, o le cambia la cantidad a la M y la L queda
			sola en la terna), y al confirmar se descontaba el stock de la variante EQUIVOCADA: peor
			que el "sin variante" de antes de esta mision, que al menos no movia stock ajeno.

			Por eso se preserva SOLO si todas las filas guardadas con esa terna tienen la MISMA
			variante (sin variante cuenta como una variante distinta). Si hay variantes distintas
			entre las candidatas, el renglon va sin variante: el modo de falla seguro.

			Las candidatas se cuentan entre TODAS las filas guardadas, usadas o no: si se contaran
			solo las libres, el primer renglon ambiguo consumiria una y el segundo veria una sola
			candidata "unanime" que puede no ser la suya.

			La fila se consume igual (marcada `usada`): dos renglones iguales no pueden llevarse la
			misma variante guardada.
		*/
		$candidatas = [];

		foreach ($snapshot[$id] as $indice => $guardado) {

			/*
				Igualdad de PLATA y de cantidad, no de texto: el form generico re-manda lo del pivot
				("300.00", "2.00") y VENDER manda numeros. Las dos columnas tienen 2 decimales.
			*/
			if (
				abs((float) $guardado['price'] - (float) $price) < 0.005
				&& abs((float) $guardado['amount'] - (float) $amount) < 0.005
			) {
				$candidatas[] = $indice;
			}
		}

		$libre = null;

		foreach ($candidatas as $indice) {

			if (!$snapshot[$id][$indice]['usada']) {
				$libre = $indice;
				break;
			}
		}

		if (is_null($libre)) {
			return $sin_variante;
		}

		$guardado = $snapshot[$id][$libre];

		$snapshot[$id][$libre]['usada'] = true;

		foreach ($candidatas as $indice) {

			if (!ArticleHelper::misma_variante($snapshot[$id][$indice]['article_variant_id'], $guardado['article_variant_id'])) {

				Log::info('attachArticles presupuesto: renglon '.$id.' sin la clave de variante y con candidatas de variantes distintas, va sin variante.');

				return $sin_variante;
			}
		}

		if (is_null($guardado['article_variant_id'])) {
			return ['article_variant_id' => null, 'variant_description' => $guardado['variant_description']];
		}

		$sigue = ArticleVariant::where('id', $guardado['article_variant_id'])
								->where('article_id', $id)
								->exists();

		return [
			'article_variant_id'	=> $sigue ? $guardado['article_variant_id'] : null,
			'variant_description'	=> $guardado['variant_description'],
		];
	}

	/**
	 * ¿El renglon del payload trae una variante (un `article_variant_id` distinto de null/0/'', en
	 * la raiz o en `pivot`)? Se mira lo que vino, valida o no: alcanza para saber que el `name` del
	 * renglon es el de una variante y no el del articulo.
	 *
	 * @param  array  $article
	 * @return bool
	 */
	static function renglon_trae_variante($article) {

		if (isset($article['article_variant_id']) && !ArticleHelper::misma_variante($article['article_variant_id'], null)) {
			return true;
		}

		return isset($article['pivot'])
			&& is_array($article['pivot'])
			&& isset($article['pivot']['article_variant_id'])
			&& !ArticleHelper::misma_variante($article['pivot']['article_variant_id'], null);
	}

	/**
	 * La descripcion de una variante que vino en el payload y ya no existe (o no es del articulo).
	 *
	 * Primero la guardada de ESE renglon: una fila libre del snapshot del mismo articulo con ese
	 * mismo `article_variant_id` (se consume). Si el presupuesto no la tiene guardada (un duplicado,
	 * que nace vacio), la `variant_description` del mismo nivel del payload. Una variante de OTRO
	 * articulo nunca esta en el snapshot de este, y VENDER no manda la descripcion: ahi queda null.
	 *
	 * @param  int    $id                  Id del articulo.
	 * @param  int    $article_variant_id  La variante que vino.
	 * @param  array  $nivel               El nivel del payload donde vino la clave.
	 * @param  array  $snapshot            De `snapshot_de_variantes()`, por referencia.
	 * @return string|null
	 */
	static function descripcion_de_variante_borrada($id, $article_variant_id, $nivel, &$snapshot) {

		if (isset($snapshot[$id])) {

			foreach ($snapshot[$id] as $indice => $guardado) {

				if (!$guardado['usada'] && $guardado['article_variant_id'] === $article_variant_id) {

					$snapshot[$id][$indice]['usada'] = true;

					return $guardado['variant_description'];
				}
			}
		}

		return Self::descripcion_del_nivel($nivel);
	}

	/**
	 * La `variant_description` de un nivel del payload, o null si no vino o vino vacia.
	 *
	 * @param  array  $nivel
	 * @return string|null
	 */
	static function descripcion_del_nivel($nivel) {

		if (!isset($nivel['variant_description']) || $nivel['variant_description'] === '') {
			return null;
		}

		return (string) $nivel['variant_description'];
	}

	/**
	 * Foto de las bases guardadas de un tipo de renglon del presupuesto, ANTES del `detach()`
	 * (mision recargos-en-precios-editable, 28/9/2026).
	 *
	 * `id => [ ['price' => ..., 'base' => ...], ... ]`: una LISTA por id y no un valor, porque el
	 * mismo articulo puede estar dos veces en el presupuesto con precios distintos, y cada renglon
	 * tiene su propia base. Con un valor por id (como `$existing_names`) el segundo pisaria al
	 * primero y la preservacion le daria a un renglon la base del otro.
	 *
	 * @param  \Illuminate\Support\Collection|array  $renglones  Modelos con `pivot` cargado.
	 * @return array
	 */
	static function snapshot_de_bases($renglones) {

		$snapshot = [];

		foreach ($renglones as $renglon) {

			$snapshot[$renglon->id][] = [
				'price'				=> $renglon->pivot->price,
				'base'				=> RecargosEnPreciosEsquemaHelper::base_del_pivot($renglon->pivot),
				// La base de DESCUENTOS (el precio original) viaja en la misma foto: se preserva con la misma regla.
				'base_descuentos'	=> DescuentosEnPreciosEsquemaHelper::base_del_pivot($renglon->pivot),
			];
		}

		return $snapshot;
	}

	/**
	 * La base (`price_sin_recargos_de_venta`) con la que se re-adjunta un renglon del presupuesto.
	 *
	 * ─────────────────────────────────────────────────────────────────────────────
	 *  🔴 CLAVE AUSENTE NO ES LO MISMO QUE CLAVE EN NULL, Y ACA ES A PROPOSITO
	 * ─────────────────────────────────────────────────────────────────────────────
	 *
	 *  - Con la clave `price_vender_sin_recargos` (VENDER nueva, duplicar): manda lo que vino, null
	 *    incluido. Quien la manda sabe si el precio trae el recargo adentro.
	 *  - SIN la clave: se PRESERVA la base guardada de ese renglon, pero SOLO si el `price` que llega
	 *    es igual al guardado. Si el precio cambio, NULL.
	 *
	 *  El motivo es el form generico del modulo Presupuestos: `BudgetController::update()` lo pegan
	 *  dos frentes, VENDER y ese form, y el form re-adjunta los renglones sin saber nada de recargos.
	 *  Sin preservar, guardar desde ahi —cambiando una observacion— borraria todas las bases y el
	 *  presupuesto quedaria bloqueado en VENDER. Es el mismo criterio que `$existing_names` para el
	 *  nombre por linea: lo que el payload no nombra, no se pisa.
	 *
	 *  Y por que SOLO con el mismo precio: la base describe al `price` de SU fila. Si el form cambio
	 *  el precio, la base vieja ya no lo describe, y dejarla haria que VENDER, al reabrir, recalcule
	 *  el precio desde un numero que no tiene nada que ver con lo que el usuario escribio. NULL deja
	 *  el presupuesto bloqueado (si tenia la opcion prendida), que es el modo de falla seguro.
	 *
	 *  ⚠️ Esto NO aplica a las VENTAS: `SaleController::update()` lo pega solo VENDER, y ahi clave
	 *  ausente es la SPA vieja, que tampoco sabe si su precio trae el recargo. Ahi va NULL.
	 *
	 * El snapshot se recibe por referencia y el renglon usado se saca: dos renglones del mismo id y
	 * el mismo precio no pueden llevarse los dos la misma base guardada.
	 *
	 * @param  array   $niveles   Arrays del renglon donde buscar la clave, en orden de prioridad.
	 * @param  int     $id        Id del articulo / servicio / promo / combo.
	 * @param  mixed   $price     El precio con el que se va a re-adjuntar.
	 * @param  array   $snapshot  De `snapshot_de_bases()`, por referencia.
	 * @return float|null
	 */
	static function base_para_renglon($niveles, $id, $price, &$snapshot) {

		// Solo la base de recargos. Los `attach*` de este archivo usan `bases_para_renglon()`, que resuelve las dos.
		$bases = Self::bases_para_renglon($niveles, $id, $price, $snapshot);

		return $bases['recargos'];
	}

	/**
	 * Las DOS bases con las que se re-adjunta un renglon del presupuesto: la de recargos
	 * (`price_sin_recargos_de_venta`) y la de descuentos (`price_sin_descuentos_de_venta`, el
	 * precio original; mision descuentos-aplicar-al-precio-del-articulo, 8/10/2026).
	 *
	 * Cada base sigue LA REGLA DE `base_para_renglon()` (clave ausente + mismo precio = se preserva
	 * la guardada; precio cambiado = NULL; clave presente manda lo que vino, null incluido) y se
	 * resuelve APARTE de la otra: son dos claves del request (`price_vender_sin_recargos` y
	 * `price_vender_sin_descuentos`) y un emisor puede conocer una y no la otra. Una SPA anterior a
	 * esta mision, por ejemplo, manda la de recargos y NO la de descuentos: la de recargos sale de lo
	 * que mando y la de descuentos se preserva, igual que si el form generico no mandara ninguna.
	 *
	 * 🔴 Y POR ESO LA SPA TIENE QUE MANDAR `price_vender_sin_descuentos` SIEMPRE, en null cuando el
	 * renglon no lleva el descuento adentro (como hace con `price_vender_sin_recargos`). Una clave
	 * omitida se lee como "este emisor no sabe de descuentos" y preserva la base guardada si el precio
	 * no cambio; si el vendedor apago la opcion y el precio justo coincide, quedaria una base colgada
	 * en un renglon que ya no tiene el descuento adentro.
	 *
	 * El renglon del snapshot se consume UNA sola vez aunque se le pidan las dos bases: dos renglones
	 * del mismo id y el mismo precio no pueden llevarse los dos la misma foto. Se consume solo si
	 * alguna de las dos claves falta; si viajaron las dos no hay nada que preservar y la foto queda
	 * para otro renglon.
	 *
	 * @param  array   $niveles   Arrays del renglon donde buscar las claves, en orden de prioridad.
	 * @param  int     $id        Id del articulo / servicio / promo / combo.
	 * @param  mixed   $price     El precio con el que se va a re-adjuntar.
	 * @param  array   $snapshot  De `snapshot_de_bases()`, por referencia.
	 * @return array{recargos: float|null, descuentos: float|null}
	 */
	static function bases_para_renglon($niveles, $id, $price, &$snapshot) {

		$recargos = null;
		$descuentos = null;
		$trae_recargos = false;
		$trae_descuentos = false;

		foreach ($niveles as $nivel) {

			if (!$trae_recargos && RecargosEnPreciosEsquemaHelper::tiene_clave($nivel)) {

				$recargos = RecargosEnPreciosEsquemaHelper::base_del_item($nivel);
				$trae_recargos = true;
			}

			if (!$trae_descuentos && DescuentosEnPreciosEsquemaHelper::tiene_clave($nivel)) {

				$descuentos = DescuentosEnPreciosEsquemaHelper::base_del_item($nivel);
				$trae_descuentos = true;
			}
		}

		if ($trae_recargos && $trae_descuentos) {

			return ['recargos' => $recargos, 'descuentos' => $descuentos];
		}

		$guardado = Self::tomar_del_snapshot($id, $price, $snapshot);

		if (!$trae_recargos) {
			$recargos = is_null($guardado) ? null : $guardado['base'];
		}

		if (!$trae_descuentos) {
			$descuentos = is_null($guardado) ? null : $guardado['base_descuentos'];
		}

		return ['recargos' => $recargos, 'descuentos' => $descuentos];
	}

	/**
	 * Saca del snapshot el renglon guardado con ese id y ese precio, o null si no hay ninguno.
	 *
	 * @param  int    $id
	 * @param  mixed  $price
	 * @param  array  $snapshot  De `snapshot_de_bases()`, por referencia.
	 * @return array|null  `['price' => ..., 'base' => ..., 'base_descuentos' => ...]`
	 */
	static function tomar_del_snapshot($id, $price, &$snapshot) {

		if (!isset($snapshot[$id])) {
			return null;
		}

		foreach ($snapshot[$id] as $indice => $guardado) {

			/*
				Igualdad de PLATA, no de texto ni de float: el form generico re-manda el `price` del
				pivot ("110.00"), VENDER lo manda como numero (110), y la columna tiene 2 decimales.
			*/
			if (abs((float) $guardado['price'] - (float) $price) < 0.005) {

				array_splice($snapshot[$id], $indice, 1);

				return $guardado;
			}
		}

		return null;
	}

    static function getCost($item) {
        if (isset($item['pivot']['presentacion'])) {

            $item_cost = (float)$item['pivot']['cost'];
            if (isset($item['pivot']['costo_real'])) {
                $item_cost = (float)$item['pivot']['costo_real'];
            }
            
            $cost =  $item_cost * (float)$item['pivot']['presentacion'];
            return $cost;
        }
        if (isset($item['pivot']['costo_real'])) {
            return $item['pivot']['costo_real'];
        }
        if (isset($item['pivot']['cost'])) {
            return $item['pivot']['cost'];
        }
        return null;
    }

	/*
		Servicios, promociones y combos guardan la base con la MISMA regla de preservacion que
		los articulos (ver `base_para_renglon()`): la clave viaja en `pivot`, al lado del precio,
		y si no viaja se preserva la guardada mientras el precio no cambie.

		🔴 El snapshot se toma con `->get()` y no con la propiedad (`$budget->services`): la
		propiedad dejaria la relacion CACHEADA con los renglones de antes del detach, y cualquiera
		que la leyera despues en el mismo request veria renglones que ya no existen.
	*/
	static function attachServices($budget, $services) {
		$bases_guardadas = Self::snapshot_de_bases($budget->services()->get());

		$budget->services()->detach();

		foreach ($services as $service) {
			$id = (int)$service['id'];
			$amount = $service['pivot']['amount'];
			$price = $service['pivot']['price'];

			$bases = Self::bases_para_renglon([$service['pivot'], $service], $id, $price, $bases_guardadas);

			$budget->services()->attach($service['id'], DescuentosEnPreciosEsquemaHelper::agregar_al_pivot(RecargosEnPreciosEsquemaHelper::agregar_al_pivot([
									'amount' 	=> $amount,
									'price' 	=> $price,
								], $bases['recargos'], 'budget_service'), $bases['descuentos'], 'budget_service'));
		}
	}

	static function attachPromocionVinotecas($budget, $promocion_vinotecas) {
		$bases_guardadas = Self::snapshot_de_bases($budget->promocion_vinotecas()->get());

		$budget->promocion_vinotecas()->detach();

		foreach ($promocion_vinotecas as $service) {

			$id = (int)$service['id'];
			$amount = $service['pivot']['amount'];
			$price = $service['pivot']['price'];

			$bases = Self::bases_para_renglon([$service['pivot'], $service], $id, $price, $bases_guardadas);

			$budget->promocion_vinotecas()->attach($service['id'], DescuentosEnPreciosEsquemaHelper::agregar_al_pivot(RecargosEnPreciosEsquemaHelper::agregar_al_pivot([
									'amount' 	=> $amount,
									'price' 	=> $price,
								], $bases['recargos'], 'budget_promocion_vinoteca'), $bases['descuentos'], 'budget_promocion_vinoteca'));
		}
	}

	/**
	 * Adjunta los combos del payload al presupuesto
	 * (mision combos-y-rangos-de-precio, 16/9/2026).
	 *
	 * Forma que espera, calcada de `get_promocion_vinotecas()` de la SPA:
	 *
	 *     combos: [ { id: <combo_id>, pivot: { amount: <cantidad>, price: <precio unitario> } } ]
	 *
	 * 🔴 LA CLAVE AUSENTE NO ES LO MISMO QUE LA CLAVE VACIA, y la diferencia es a proposito:
	 *
	 * - `combos: []` (presente y vacia) = el usuario saco todos los combos → se hace el detach.
	 * - clave ausente (null) = el que manda el request NO SABE de combos → no se toca nada.
	 *
	 * Los otros tres helpers de este archivo detachan siempre y despues hacen `foreach` sin
	 * chequear null, asi que con la clave ausente revientan (Laravel convierte el warning de
	 * `foreach (null)` en ErrorException). Acá no se copia esa parte por dos motivos concretos:
	 *
	 * 1. Una empresa-spa vieja contra esta API nueva no manda `combos`. Tiene que poder guardar un
	 *    presupuesto igual, no llevarse un 500.
	 * 2. `BudgetController::update()` lo pegan DOS frentes: VENDER (`vender_presupuestos.js`) y el
	 *    form generico del modulo Presupuestos. Si alguno de los dos no maneja combos, detachar por
	 *    las dudas le borraria al vendedor los combos del presupuesto sin decirle nada. Es
	 *    exactamente el criterio que este mismo archivo ya aplica con `name_vender_personalizado`
	 *    en `attachArticles()`: lo que el payload no nombra, no se pisa.
	 *
	 * 🔴 Y ANTES QUE TODO ESO, la guarda de esquema. Sin la tabla `budget_combo` no hay ni donde
	 * detachar ni donde adjuntar: `$budget->combos()->detach()` es un DELETE contra una tabla que
	 * no existe y se lleva puesta el alta entera del presupuesto. Se corta primero y el presupuesto
	 * se guarda sin combos, que es lo unico que ese cliente puede tener hasta que migre. Si el
	 * payload traia combos, se pierden en silencio: es la unica salida posible —no hay tabla donde
	 * escribirlos— y es preferible a un 500 que le impide guardar.
	 *
	 * @param  \App\Models\Budget  $budget
	 * @param  array|null          $combos
	 * @return void
	 */
	static function attachCombos($budget, $combos) {

		if (!ComboEsquemaHelper::hay_tabla()) {
			return;
		}

		if (!is_array($combos)) {
			return;
		}

		// La tabla ya esta garantizada por la guarda de arriba; `->get()` por lo mismo que en attachServices().
		$bases_guardadas = Self::snapshot_de_bases($budget->combos()->get());

		$budget->combos()->detach();

		foreach ($combos as $combo) {

			$amount = $combo['pivot']['amount'];
			$price = $combo['pivot']['price'];

			$bases = Self::bases_para_renglon([$combo['pivot'], $combo], (int) $combo['id'], $price, $bases_guardadas);

			$budget->combos()->attach($combo['id'], DescuentosEnPreciosEsquemaHelper::agregar_al_pivot(RecargosEnPreciosEsquemaHelper::agregar_al_pivot([
									'amount' 	=> $amount,
									'price' 	=> $price,
								], $bases['recargos'], 'budget_combo'), $bases['descuentos'], 'budget_combo'));
		}
	}

}
