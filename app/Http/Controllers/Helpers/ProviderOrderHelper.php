<?php

namespace App\Http\Controllers\Helpers;

use App\Http\Controllers\CommonLaravel\Helpers\GeneralHelper;
use App\Http\Controllers\Controller;
use App\Http\Controllers\Helpers\ArticleHelper;
use App\Http\Controllers\Helpers\Devoluciones\ValidarDevolucionCompraHelper;
use App\Http\Controllers\Helpers\providerOrder\NegativeStockReplacementHelper;
use App\Http\Controllers\Helpers\UserHelper;
use App\Http\Controllers\Stock\StockMovementController;
use App\Models\Article;
use App\Models\CurrentAcount;
use App\Models\ProviderOrder;
use App\Models\ProviderOrderAfipTicket;
use App\Notifications\ProviderOrderCreated;
use App\Notifications\UpdatedArticle;
use Carbon\Carbon;
use Illuminate\Support\Facades\Log;

class ProviderOrderHelper {

	/**
	 * Libera pagos que apuntaban a un débito concreto (to_pay_id) antes de borrar ese débito.
	 * Mismo criterio que SaleHelper::deleteCurrentAcountFromSale.
	 *
	 * @param CurrentAcount $current_acount Débito de cuenta corriente que se va a eliminar
	 * @return void
	 */
	static function liberar_pago_con_to_pay_id($current_acount) {
		// Pagos registrados contra este débito en particular (asignación manual del usuario
		// o, desde el grupo 327, la NC de una devolución) — pueden ser más de uno.
		$pagos_dirigidos = CurrentAcount::where('to_pay_id', $current_acount->id)
							->get();

		foreach ($pagos_dirigidos as $pago_dirigido) {
			$pago_dirigido->to_pay_id = null;
			$pago_dirigido->save();
		}
	}

	/**
	 * Elimina el movimiento de cuenta corriente asociado a un pedido a proveedor.
	 *
	 * @param ProviderOrder $provider_order Pedido cuyo débito se quita de la cuenta
	 * @return void
	 */
	static function deleteCurrentAcount($provider_order) {
		$current_acount = CurrentAcount::where('provider_order_id', $provider_order->id)->first();
		if (!is_null($current_acount)) {
			Log::info('Eliminando current_acount');

			$credit_account_id = $current_acount->credit_account_id;

			Self::liberar_pago_con_to_pay_id($current_acount);

            $current_acount->pagado_por()->detach();
            $current_acount->delete();
			
			CurrentAcountHelper::check_saldos_y_pagos($credit_account_id);
		} else {
			Log::info('No se elimino current_acount');
		}
	}

	static function sendEmail($send_email, $provider_order) {
		if ($send_email && !is_null($provider_order->provider->email)) {
			$provider_order->provider->notify(new ProviderOrderCreated($provider_order));
		}
	}

	static function updateArticleStock($_article, $last_received, $provider_order) {
		if ($_article['pivot']['received'] > 0) {
			$data_changed = false;
			$article = Article::find($_article['id']);

			if (!is_null($article)) {

				if (is_null($article->stock)) {
					$article->stock = 0;
					$article->save();
				}
				if ($_article['pivot']['update_cost']) {
					$cost = null;
					if (isset($_article['pivot']['received_cost']) && $_article['pivot']['received_cost'] != '') {
						$cost = $_article['pivot']['received_cost'];
					} else if (isset($_article['pivot']['cost']) && $_article['pivot']['cost'] != '') {
						$cost = $_article['pivot']['cost'];
					}
					if (!is_null($cost) && $article->cost != $cost) {
						$article->cost = $cost;
						$data_changed = true;
					}
				}
				if ($_article['pivot']['cost_in_dollars']) {
					$article->cost_in_dollars = 1;
					$article->provider_cost_in_dollars = 1;
					$data_changed = true;
				} else {
					$article->cost_in_dollars = 0;
					$article->provider_cost_in_dollars = 0;
					$data_changed = true;
				}

				if (isset($_article['pivot']['price']) && !is_null($_article['pivot']['price'])) {
					$article->price = (float)$_article['pivot']['price'];
					Log::info('actualizando price a '.$_article['pivot']['price']);
					$data_changed = true;
				}

				if (!is_null($_article['pivot']['iva_id']) && $_article['pivot']['iva_id'] != 0 && $article->iva_id != $_article['pivot']['iva_id']) {
					$article->iva_id = $_article['pivot']['iva_id'];
					// Log::info('Nuevo iva');
					$data_changed = true;
				}
				if (!isset($last_received[$article->id]) || $_article['pivot']['received'] != $last_received[$article->id]) {
					// Log::info('Nuevo stock');
					$data_changed = true;
				}

				$data_changed = Self::saveStockMovement($provider_order, $_article, $article, $last_received, $data_changed);

				if ($article->status == 'inactive' && $_article['pivot']['add_to_articles']) {
					$article->status = 'active';
					$article->apply_provider_percentage_gain = 1;
					$article->created_at = Carbon::now();
					$data_changed = true;
				}
				
				if ($data_changed && $article->status == 'active') {
					$article->save();
					ArticleHelper::setFinalPrice($article);

					if (config('app.APP_ENV') == 'production' && isset($_article['add_to_articles']) && $_article['add_to_articles']) {
						$ct = new Controller();
			        	$ct->sendAddModelNotification('article', $article->id, false);
					}
				}
			}
		}
	}

	static function saveStockMovement($provider_order, $_article, $article, $last_received, $data_changed) {
		if ($_article['pivot']['received'] >= 1 
			&& (!isset($last_received[$article->id]) || $_article['pivot']['received'] != $last_received[$article->id])) {
			$ct_stock_movement = new StockMovementController();
			$amount = $_article['pivot']['received'];

			if (isset($last_received[$article->id])) {
				$amount -= $last_received[$article->id];
			}

	        $request = new \Illuminate\Http\Request();
	        $request->model_id = $article->id;
			if (count($article->addresses) >= 1 && $_article['pivot']['address_id']) {
	            $request->to_address_id = $_article['pivot']['address_id'];
			} 

	        if ($_article['pivot']['update_provider'] && ($article->provider_id != $provider_order->provider_id)) {
				$data_changed = true;
			} else {
				$request->not_save_provider = true;
			}

			$request->amount = $amount;
			$request->provider_id = $provider_order->provider_id;
			$request->concepto = 'Pedido Proveedor N° '.$provider_order->num;
	        $ct_stock_movement->store($request);

		}
		return $data_changed;
	}

	static function attachArticles($articles, $provider_order) {
		$last_received = Self::getLastReceived($provider_order);
		$provider_order->articles()->sync([]);
		foreach ($articles as $article) {
			if ($article['status'] == 'inactive') {
				$art = Article::find($article['id']);
				if (!is_null($art)) {
					$art->bar_code = $article['bar_code'];
					$art->provider_code = $article['provider_code'];
					$art->name = $article['name'];
					$art->save();
				}
			} 

			$cost = null;
			if (isset($article['pivot']['cost'])) {
				$cost = $article['pivot']['cost'];
			}

			$price = null;
			if (isset($article['pivot']['price'])) {
				$price = $article['pivot']['price'];
			}

			if ($article['status'] == 'active' && is_null($cost) && !is_null($article['cost'])) {
				$cost = $article['cost'];
			}

			$provider_order->articles()->attach($article['id'], [
											'amount' 			=> GeneralHelper::getPivotValue($article, 'amount'),
											'notes' 			=> GeneralHelper::getPivotValue($article, 'notes'),
											'received' 			=> GeneralHelper::getPivotValue($article, 'received'),
											'cost' 				=> $cost,
											'price' 			=> $price,
											'received_cost' 	=> GeneralHelper::getPivotValue($article, 'received_cost'),
											'update_cost' 		=> GeneralHelper::getPivotValue($article, 'update_cost'),
											'update_provider' 		=> GeneralHelper::getPivotValue($article, 'update_provider'),
											'cost_in_dollars'	=> $article['pivot']['cost_in_dollars'],
											'add_to_articles'	=> GeneralHelper::getPivotValue($article, 'add_to_articles'),
											'address_id'		=> GeneralHelper::getPivotValue($article, 'address_id'),
											'iva_id'    		=> Self::getIvaId($article),
										]);
			// Log::info($article['name'].' cost_in_dollars = '.$article['pivot']['cost_in_dollars']);
			Self::updateArticleStock($article, $last_received, $provider_order);
		}
		Self::saveCurrentAcount($provider_order);
	}

	static function deleteInactiveArticles($provider_order) {
		foreach ($provider_order->articles as $article) {
			if ($article->status == 'inactive') {
				$article->delete();
			}
		}
	}

	static function getIvaId($article) {
		if ($article['status'] == 'active' && $article['pivot']['iva_id'] == 0) {
			return $article['iva_id'];
		}
		return $article['pivot']['iva_id'];
	}

	static function attachAfipTickets($afip_tickets, $model) {
		foreach ($afip_tickets as $afip_ticket) {
			$_afip_ticket = null;
			if (!isset($afip_ticket['id']) && ($afip_ticket['code'] != '' || $afip_ticket['issued_at'] != '' || $afip_ticket['total'] != '')) {
				$_afip_ticket = ProviderOrderAfipTicket::create([
					'provider_order_id' => $model->id,
				]);
			} else if (isset($afip_ticket['id'])) {
				$_afip_ticket = ProviderOrderAfipTicket::find($afip_ticket['id']);
			}
			if (!is_null($_afip_ticket)) {
				$_afip_ticket->issued_at 	= $afip_ticket['issued_at'];
				$_afip_ticket->code 		= $afip_ticket['code'];
				$_afip_ticket->total 		= $afip_ticket['total'];
				$_afip_ticket->save();
			}
		}
	}

	static function saveCurrentAcount($provider_order) {
		$total = Self::getTotal($provider_order->id);
		if ($total > 0) {
			Log::info('Total del pedido '.$provider_order->num.' = '.$total);
			$current_acount = CurrentAcount::where('provider_order_id', $provider_order->id)->first();
			if (is_null($current_acount)) {
				Self::createCurrentAcount($provider_order, $total);
			} else {
				if ($current_acount->provider_id != $provider_order->provider_id) {
					$previus_current_acount = CurrentAcount::where('provider_order_id', $provider_order->id)->first();
					Self::liberar_pago_con_to_pay_id($previus_current_acount);
					$previus_current_acount->pagado_por()->detach();
					$previus_current_acount->delete();
					CurrentAcountHelper::checkSaldos('provider', $current_acount->provider_id);
					Self::createCurrentAcount($provider_order, $total);
				} else {
					$current_acount->provider_id = $provider_order->provider_id;
					$current_acount->debe = $total;
					$current_acount->saldo = CurrentAcountHelper::getSaldo('provider', $provider_order->provider_id, $current_acount) + $total;
					$current_acount->save();
					CurrentAcountHelper::checkSaldos('provider', $provider_order->provider_id);

					// Log::info('Se actualizo current_acount con saldo de: '.$current_acount->saldo.' creado el '.$current_acount->cre);
				}
			}
	        $provider_order->provider->pagos_checkeados = 0;
	        $provider_order->provider->save();
		}
	}

	static function createCurrentAcount($provider_order, $total) {
		$current_acount = CurrentAcount::create([
			'detalle' 			=> $provider_order->detalle_current_acount(),
			'debe'				=> $total,
			'status' 			=> 'sin_pagar',
			'user_id'			=> UserHelper::userId(),
			'provider_id'		=> $provider_order->provider_id,
			'provider_order_id'	=> $provider_order->id,
		]);
		$current_acount->saldo = CurrentAcountHelper::getSaldo('provider', $provider_order->provider_id, $current_acount) + $total;
		$current_acount->save();
		CurrentAcountHelper::checkSaldos('provider', $provider_order->provider_id);
		Log::info('Se creo current_acount con saldo de: '.$current_acount->saldo);
	}

	static function getTotal($id) {
		$provider_order = ProviderOrder::find($id);
		$user = UserHelper::getFullModel();
		$total = 0;
		if (!is_null($provider_order)) {
			
			if ((boolean)$provider_order->total_from_provider_order_afip_tickets) {
				foreach ($provider_order->provider_order_afip_tickets as $afip_ticket) {
					$total += $afip_ticket->total;
				}
			} else {
				foreach ($provider_order->articles as $article) {
					if ($article->pivot->received > 0) {

						$total_article = 0;

						if ($article->pivot->cost != '' || $article->pivot->received_cost != '') {

							$cost = $article->pivot->cost;
							if (!is_null($article->pivot->received_cost)) {
								$cost = $article->pivot->received_cost;
							}
							if ($article->pivot->cost_in_dollars) {
								if (!is_null($provider_order->provider) && !is_null($provider_order->provider->dolar)) {
									$cost *= $provider_order->provider->dolar;
								} else if (!is_null($user->dollar)) {
									// Log::info('cost esta en '.$cost);
									// Log::info('sumando dolar de usuario de '.$user->dollar);
									$cost *= $user->dollar;
									// Log::info('cost quedo en '.$cost);
								}
							}
							$total_article = $cost * $article->pivot->received;
							
							if ($provider_order->total_with_iva && !is_null($article->pivot->iva_id) && $article->pivot->iva_id != 0) {
								$ct = new Controller();
								$iva = $ct->getModelBy('ivas', 'id', $article->pivot->iva_id);
								if ($iva->percentage != 'No Gravado' && $iva->percentage != 'Exento' && $iva->percentage != 0)
								$total_article += $total_article * $iva->percentage / 100;
							}
						} else if (!is_null($article->pivot->price) && (float)$article->pivot->price > 0) {

							$total_article = (float)$article->pivot->price * (float)$article->pivot->received;
						}


						$total += $total_article;
					}
				}
			}
			foreach ($provider_order->provider_order_extra_costs as $extra_cost) {
				$total += $extra_cost->value;
			}
		}
		return $total;
	}

	static function getLastReceived($provider_order) {
		$last_received = [];
		foreach ($provider_order->articles as $article) {
			$last_received[$article->id] = $article->pivot->received;
		}
		return $last_received;
	}

	static function setArticles($provider_orders) {
		foreach ($provider_orders as $provider_order) {
			foreach ($provider_order->articles as $article) {
				$article->amount = $article->pivot->amount;
				$article->notes = $article->pivot->notes;
				$article->received = $article->pivot->received;
			}
		}
		return $provider_orders;
	}

	static function resetArticlesStock($provider_order) {
		if ($provider_order->update_stock) {

			foreach ($provider_order->articles as $article) {

				$ct_stock_movement = new StockMovementController();

				/*
					Al borrar la compra se devuelve la cantidad que REALMENTE entró al stock:
					la recibida si fue completada a mano (incluido 0, "llegaron 0 unidades"),
					y si vino vacía o null, la pedida. Es la misma semántica de
					NewProviderOrderHelper::interpretar_cantidad_real(), que es la que usó la
					compra para SUMAR el stock. Hasta el 24/8/2026 acá se usaba siempre
					pivot->amount (la pedida): pediste 10, entraron 3, y al borrar salían 10
					(regla confirmada por Lucas, informe 20260824 §7).
				*/
				$cantidad_real = $article->pivot->amount;

				if (!is_null($article->pivot->received) && $article->pivot->received !== '') {
					$cantidad_real = $article->pivot->received;
				}

				/*
					🔴 Menos lo que ya se le DEVOLVIÓ al proveedor sobre esta compra (misión
					devoluciones-compras-y-rediseno, 1/10/2026). Esa parte ya salió del stock con
					la nota de crédito a proveedor (concepto "Nota de credito proveedor", atado a
					esta compra): sacarla otra vez al borrar dejaba el stock por DEBAJO de donde
					estaba antes de la compra. Compra 10, devolución 4, borrar: salían 10 y el
					stock quedaba 4 abajo. Lo ya sacado se lee del libro (no de los renglones de las
					NC: lo que importa acá es lo que SALIÓ del stock), en la unidad de la compra
					(bultos), igual que $cantidad_real: la conversión a unidades la sigue haciendo
					check_unidades_individuales() con el concepto de eliminación.

					Hoy ProviderOrderController::destroy() frena el borrado mientras la compra tenga
					NC vivas, y eliminar una NC devuelve su stock (el libro queda neteado en 0). Esta
					resta queda igual como red: es la única cuenta que sigue siendo correcta si alguna
					vez se borra por otro camino.
				*/
				$ya_sacadas = ValidarDevolucionCompraHelper::unidades_ya_sacadas($provider_order, $article);

				$amount = -max(0, (float)$cantidad_real - $ya_sacadas);

				/*
					🔴 Se reinicia en cada vuelta. Antes $data vivía entre artículos y el
					`to_address_id` de uno que reparte por depósitos quedaba pegado en el siguiente,
					que no reparte: CheckToAddress le attacheaba el depósito y lo pasaba a "reparte
					por depósitos" con una sola fila (ver APRENDER_NO_PARCHEAR, "el attach del primer
					pivote").
				*/
				$data = [];

		        $data['model_id'] = $article->id;

				if (count($article->addresses) >= 1 && $provider_order->address_id) {
		            $data['to_address_id'] = $provider_order->address_id;
				} 

				$data['amount'] = $amount;
				$data['provider_id'] = $provider_order->provider_id;
				$data['concepto_stock_movement_name'] = 'Eliminacion Compra a proveedor';
				$data['provider_order_id'] = $provider_order->id;
		        $ct_stock_movement->crear($data);
			}
		}

		/*
			Misión stock-compras-y-reset-filtrados: si la compra reemplazó stocks negativos («Sobrescribir stock de los
			negativos»), se deshacen desde el libro. Va FUERA del if de arriba: si hubo reemplazo se deshace aunque
			después le hayan apagado «Actualizar stock» a la compra. Sin reemplazos es una sola consulta.
		*/
		NegativeStockReplacementHelper::undo($provider_order);
	}

}