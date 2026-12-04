<?php

namespace App\Http\Controllers\Helpers\caja;

use App\Models\Address;
use App\Models\Caja;

/**
 * Alcance de una caja por sucursal (ticket 193, misión soporte-t193-m57).
 *
 * Regla única (la SPA tiene su espejo en `src/utils/sucursales_de_caja.js`): el alcance de una caja
 * es "todas las sucursales" si `cajas.address_id` está vacío; si no, su sucursal propia más las
 * sucursales ADICIONALES de la tabla `address_caja`.
 *
 * - `sirve_en_sucursal`: criterio del selector (permisivo).
 * - `rechaza_por_sucursal`: criterio del guardado (estricto, SÓLO para cajas con sucursales
 *   adicionales). Una caja de una sola sucursal o de todas no se valida en el servidor, igual que
 *   antes: endurecerla rompería ventas existentes cuya caja por defecto apunta a otra sucursal.
 */
class CajaSucursalHelper {

	/**
	 * Ids de las sucursales adicionales de la caja, sin la propia y sin repetidos.
	 *
	 * @param \App\Models\Caja $caja Caja con o sin la relación `addresses` cargada.
	 * @return int[] Ids enteros, ordenados.
	 */
	static function ids_de_sucursales_adicionales(Caja $caja) {

		// Se usa la relación ya cargada (scopeWithAll) o se consulta si no vino.
		$addresses = $caja->relationLoaded('addresses') ? $caja->addresses : $caja->addresses()->get();

		$propia = (int) $caja->address_id;
		$ids = [];

		foreach ($addresses as $address) {
			$id = (int) $address->id;
			if ($id > 0 && $id !== $propia && !in_array($id, $ids, true)) {
				$ids[] = $id;
			}
		}

		sort($ids, SORT_NUMERIC);

		return $ids;
	}

	/**
	 * ¿La caja se puede elegir en la sucursal indicada? (criterio permisivo del selector).
	 *
	 * @param \App\Models\Caja $caja Caja a evaluar.
	 * @param int|string|null $address_id Sucursal de la pantalla; vacío = sin filtro.
	 * @return bool
	 */
	static function sirve_en_sucursal(Caja $caja, $address_id) {

		// Sin sucursal en la pantalla, o caja de todas las sucursales: sirve.
		if (empty($address_id) || empty($caja->address_id)) {
			return true;
		}

		if ((int) $caja->address_id === (int) $address_id) {
			return true;
		}

		return in_array((int) $address_id, self::ids_de_sucursales_adicionales($caja), true);
	}

	/**
	 * ¿Hay que rechazar el cobro en esta caja por la sucursal de la venta? Sólo las cajas que
	 * tienen sucursales adicionales se validan; el resto conserva el comportamiento de siempre.
	 *
	 * @param \App\Models\Caja $caja Caja a evaluar.
	 * @param int|string|null $address_id Sucursal de la venta.
	 * @return bool
	 */
	static function rechaza_por_sucursal(Caja $caja, $address_id) {

		if (empty($address_id)) {
			return false;
		}

		if (!count(self::ids_de_sucursales_adicionales($caja))) {
			return false;
		}

		return !self::sirve_en_sucursal($caja, $address_id);
	}

	/**
	 * Valida las cajas de un cobro contra la sucursal de la venta. Se llama DESPUÉS de
	 * `MovimientoCajaHelper::validar_cajas_para_operacion`, así una caja cerrada se rechaza por
	 * cerrada. Lanza el mismo 422 (`errors.caja_id`) que una caja cerrada.
	 *
	 * @param array $caja_ids Ids de caja del cobro (se descartan vacíos y repetidos).
	 * @param int|string|null $address_id Sucursal de la venta.
	 * @return void
	 */
	static function validar_cajas_para_sucursal($caja_ids, $address_id) {

		if (empty($address_id)) {
			return;
		}

		$ids = array_unique(array_filter(array_map('intval', $caja_ids)));
		sort($ids, SORT_NUMERIC);

		foreach ($ids as $id) {

			$caja = Caja::with('addresses')->find($id);

			if ($caja && self::rechaza_por_sucursal($caja, $address_id)) {

				$address = Address::find($address_id);
				$calle = $address ? $address->street : ('N° '.$address_id);

				MovimientoCajaHelper::rechazar_operacion(
					'La caja '.$caja->name.' no se usa en la sucursal '.$calle.'. Elegí otra caja o sumá esa sucursal en la caja, en «Sucursales adicionales donde se usa».'
				);
			}
		}
	}

	/**
	 * Deja, del pedido de la SPA, sólo las sucursales que pueden quedar como adicionales: del mismo
	 * dueño, distintas de la propia de la caja y sin repetir. Una caja de "todas" (sin sucursal
	 * propia) no tiene adicionales.
	 *
	 * @param mixed $pedido_addresses `[{id}]` o ids sueltos; cualquier otra cosa se toma como vacío.
	 * @param \App\Models\Caja $caja Caja ya guardada (con su `address_id` final).
	 * @param int $owner_id Dueño de la cuenta (`addresses.user_id`).
	 * @return array `[['id' => N], ...]` listo para `GeneralHelper::attachModels`.
	 */
	static function normalizar_sucursales_adicionales($pedido_addresses, Caja $caja, $owner_id) {

		if (empty($caja->address_id) || !is_array($pedido_addresses)) {
			return [];
		}

		// Ids pedidos, sin repetir y sin la sucursal propia.
		$pedidos = [];
		foreach ($pedido_addresses as $item) {
			$id = (int) (is_array($item) ? (isset($item['id']) ? $item['id'] : 0) : $item);
			if ($id > 0 && $id !== (int) $caja->address_id && !in_array($id, $pedidos, true)) {
				$pedidos[] = $id;
			}
		}

		if (!count($pedidos)) {
			return [];
		}

		// Sólo sucursales del dueño de la cuenta.
		$validos = Address::where('user_id', $owner_id)->whereIn('id', $pedidos)->pluck('id')->all();

		$resultado = [];
		foreach ($pedidos as $id) {
			if (in_array($id, array_map('intval', $validos), true)) {
				$resultado[] = ['id' => $id];
			}
		}

		return $resultado;
	}
}
