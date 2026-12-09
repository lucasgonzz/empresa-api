<?php

namespace App\Http\Controllers\Helpers\sale;

use App\Http\Controllers\Helpers\caja\MovimientoCajaHelper;
use App\Models\AperturaCaja;
use App\Models\Caja;
use App\Models\Expense;
use App\Models\MovimientoCaja;

/**
 * Reversión de la plata que una venta metió en caja, calculada desde el LIBRO DE CAJA de la venta
 * (`movimiento_cajas` con su `sale_id`) y no desde el pivote de métodos de pago.
 *
 * 🔴 Por qué el libro y no el pivote (misión anular-venta-revierte-caja, 9/12/2026):
 *  - Una venta `to_check`, o cobrada después por `update()`, tiene filas en el pivote SIN movimiento
 *    de caja. Compensar por pivote sacaba de la caja plata que nunca entró.
 *  - Con `sale_id` en el compensatorio, el neto de la venta por caja queda en cero después de
 *    compensar, y eso hace la operación idempotente por construcción: una segunda llamada no
 *    encuentra nada que compensar.
 *
 * Mismo criterio que `DeleteSaleHelper::regresar_stock()` con el libro de stock.
 *
 * Todos los métodos son estáticos y NO abren transacción propia: corren dentro de la de la baja
 * (`DeleteSaleHelper::eliminar_venta`) o de la restauración de la papelera.
 */
class SaleCajaReversionHelper {

	/** Tolerancia en pesos para considerar que un neto o un resto es cero (redondeo a centavos). */
	const TOLERANCIA = 0.005;

	/**
	 * Lo que la venta tiene neto en cada caja: suma de ingresos menos suma de egresos de los
	 * movimientos con su `sale_id`. Sólo las cajas con neto positivo (plata que todavía hay que sacar).
	 *
	 * @param  int  $sale_id  Id de la venta.
	 * @return array  [caja_id => neto] con neto > TOLERANCIA, ordenado por caja_id.
	 */
	static function netos_por_caja($sale_id) {

		/** Neto acumulado por caja. */
		$netos = [];

		$filas = MovimientoCaja::where('sale_id', $sale_id)
								->whereNotNull('caja_id')
								->get(['caja_id', 'ingreso', 'egreso']);

		foreach ($filas as $fila) {
			$caja_id = (int) $fila->caja_id;
			if (!isset($netos[$caja_id])) {
				$netos[$caja_id] = 0;
			}
			$netos[$caja_id] += (float) $fila->ingreso - (float) $fila->egreso;
		}

		/** Sólo se devuelve lo que todavía hay que compensar. */
		$pendientes = [];

		foreach ($netos as $caja_id => $neto) {
			$neto = round($neto, 2);
			if ($neto > self::TOLERANCIA) {
				$pendientes[$caja_id] = $neto;
			}
		}

		ksort($pendientes, SORT_NUMERIC);

		return $pendientes;
	}

	/**
	 * Cajas de las que tiene que salir plata que NO pueden recibir el movimiento: cerradas, sin
	 * apertura vigente o dadas de baja. Mismo criterio que
	 * `MovimientoCajaHelper::validar_cajas_para_operacion()`, pero sin lanzar: el endpoint lo usa
	 * para armar su 422 con el detalle completo antes de tocar la venta.
	 *
	 * @param  int  $sale_id  Id de la venta.
	 * @return array  Lista de ['caja' => Caja|null, 'caja_id' => int, 'monto' => float].
	 */
	static function cajas_que_no_pueden_recibir($sale_id) {

		/** Cajas que no admiten el egreso. */
		$cerradas = [];

		foreach (self::netos_por_caja($sale_id) as $caja_id => $monto) {

			$caja = Caja::find($caja_id);

			/** Apertura vigente de la caja, si la tiene. */
			$apertura = $caja ? AperturaCaja::where('id', $caja->current_apertura_caja_id)
											->where('caja_id', $caja_id)
											->first() : null;

			if (!$caja || (int) $caja->abierta !== 1 || !$apertura || !is_null($apertura->cerrada_at)) {
				$cerradas[] = [
					'caja'    => $caja,
					'caja_id' => $caja_id,
					'monto'   => $monto,
				];
			}
		}

		return $cerradas;
	}

	/**
	 * Saca de cada caja lo que la venta había ingresado en ella, con egresos concepto 7
	 * («Eliminación de venta») atados a la venta por `sale_id`.
	 *
	 * Por cada caja con neto pendiente recorre los ingresos originales de la más nueva a la más vieja
	 * y compensa cada uno por `min(ingreso, restante)`. Cuando el egreso cubre el ingreso entero,
	 * el compensatorio hereda la fecha y el neto de liquidación del original (para que el saldo
	 * disponible y el a liquidar también cierren en cero) y se borra el gasto de comisión del original.
	 *
	 * Idempotente: tras compensar, el neto de cada caja es cero y una segunda llamada no crea nada.
	 *
	 * @param  \App\Models\Sale  $sale  Venta que se está dando de baja (puede estar ya en soft delete).
	 * @return int  Cantidad de movimientos compensatorios creados.
	 */
	static function compensar_venta($sale) {

		/** Helper de persistencia de movimientos y saldos de caja. */
		$movimiento_helper = new MovimientoCajaHelper();

		/** Texto del compensatorio: usa el número de la venta, o su id si no tiene. */
		$notas = 'Eliminación de venta N° '.(is_null($sale->num) ? $sale->id : $sale->num);

		/** Cantidad creada, para devolver. */
		$creados = 0;

		foreach (self::netos_por_caja($sale->id) as $caja_id => $neto) {

			/** Plata de esta caja que todavía falta sacar. */
			$restante = $neto;

			$originales = MovimientoCaja::where('sale_id', $sale->id)
										->where('caja_id', $caja_id)
										->where('ingreso', '>', 0)
										->orderBy('id', 'desc')
										->get();

			foreach ($originales as $original) {

				if ($restante <= self::TOLERANCIA) {
					break;
				}

				/** Importe a sacar de este ingreso: no más que lo que entró ni más que lo que falta. */
				$monto = min((float) $original->ingreso, $restante);

				$compensatorio = $movimiento_helper->crear_movimiento([
					'caja_id'                     => $caja_id,
					'concepto_movimiento_caja_id' => MovimientoCaja::CONCEPTO_ELIMINACION_VENTA,
					'ingreso'                     => null,
					'egreso'                      => $monto,
					'sale_id'                     => $sale->id,
					'notas'                       => $notas,
				]);

				$creados++;

				// Sólo si se revierte el ingreso entero el compensatorio aterriza en su mismo balde de liquidez.
				if (abs($monto - (float) $original->ingreso) <= self::TOLERANCIA) {

					$compensatorio->fecha_liquidacion_estimada = $original->fecha_liquidacion_estimada;
					$compensatorio->monto_neto_estimado = $original->monto_neto_estimado;
					$compensatorio->save();

					if (!is_null($original->comision_expense_id)) {
						// La comisión de algo que ya no existe no puede seguir como gasto.
						Expense::where('id', $original->comision_expense_id)->delete();
					}
				}

				$restante = round($restante - $monto, 2);
			}
		}

		return $creados;
	}

	/**
	 * Al restaurar una venta de la papelera, vuelve a ingresar la plata que la baja había sacado.
	 *
	 * Por cada caja de la venta toma la «racha final» de movimientos concepto 7: desde el último
	 * movimiento hacia atrás, mientras sean compensatorios. Si el último movimiento es un ingreso
	 * (la baja se hizo sin compensar, o ya se re-ingresó) no hay racha y no se hace nada, así que es
	 * idempotente. Las cajas se validan antes (lanza 422 si alguna está cerrada, y la transacción de
	 * la papelera revierte la restauración entera).
	 *
	 * El re-ingreso es un movimiento concepto 1 con `sale_id`, y copia la fecha y el neto de
	 * liquidación del compensatorio. No recrea el gasto de comisión (deuda baja documentada en el plan).
	 *
	 * @param  \App\Models\Sale  $sale  Venta ya restaurada.
	 * @return int  Cantidad de ingresos creados.
	 */
	static function reingresar_al_restaurar($sale) {

		/** Compensatorios a re-ingresar, por caja. */
		$rachas = [];

		$caja_ids = MovimientoCaja::where('sale_id', $sale->id)
									->whereNotNull('caja_id')
									->distinct()
									->pluck('caja_id')
									->all();

		foreach ($caja_ids as $caja_id) {

			$movimientos = MovimientoCaja::where('sale_id', $sale->id)
										->where('caja_id', $caja_id)
										->orderBy('id', 'desc')
										->get();

			foreach ($movimientos as $movimiento) {
				if ((int) $movimiento->concepto_movimiento_caja_id !== MovimientoCaja::CONCEPTO_ELIMINACION_VENTA) {
					break;
				}
				$rachas[$caja_id][] = $movimiento;
			}
		}

		if (!count($rachas)) {
			return 0;
		}

		// Si alguna caja no puede recibir el ingreso, se rechaza antes de crear nada.
		MovimientoCajaHelper::validar_cajas_para_operacion(array_keys($rachas));

		/** Helper de persistencia de movimientos y saldos de caja. */
		$movimiento_helper = new MovimientoCajaHelper();

		/** Texto del re-ingreso. */
		$notas = 'Restauración de venta N° '.(is_null($sale->num) ? $sale->id : $sale->num);

		$creados = 0;

		foreach ($rachas as $caja_id => $compensatorios) {

			// Del más viejo al más nuevo, para que los ids del re-ingreso respeten el orden original.
			foreach (array_reverse($compensatorios) as $compensatorio) {

				$ingreso = $movimiento_helper->crear_movimiento([
					'caja_id'                     => (int) $caja_id,
					'concepto_movimiento_caja_id' => MovimientoCaja::CONCEPTO_VENTA,
					'ingreso'                     => $compensatorio->egreso,
					'egreso'                      => null,
					'sale_id'                     => $sale->id,
					'notas'                       => $notas,
				]);

				$ingreso->fecha_liquidacion_estimada = $compensatorio->fecha_liquidacion_estimada;
				$ingreso->monto_neto_estimado = $compensatorio->monto_neto_estimado;
				$ingreso->save();

				$creados++;
			}
		}

		return $creados;
	}
}
