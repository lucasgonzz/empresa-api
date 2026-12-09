<?php

namespace App\Http\Controllers\Helpers\sale;

use App\Http\Controllers\Helpers\caja\CajaSucursalHelper;
use App\Http\Controllers\Helpers\caja\MovimientoCajaHelper;
use Illuminate\Support\Facades\Log;


class SaleCajaHelper {

	static function check_caja($sale) {

		Log::info('check_caja para la venta N° '.$sale->num.'. caja_id: '.$sale->caja_id);

		if (
			count($sale->current_acount_payment_methods) >= 1
		) {

			Self::crear_movimiento_caja($sale);
		} else {
			Log::info('No se creo movimiento en caja');
		}
	}

	static function crear_movimiento_caja($sale) {

		$caja_ids = $sale->current_acount_payment_methods->pluck('pivot.caja_id')->all();

		MovimientoCajaHelper::validar_cajas_para_operacion($caja_ids);

		// Una caja con sucursales adicionales sólo cobra en su alcance (la caja cerrada ya se rechazó arriba).
		CajaSucursalHelper::validar_cajas_para_sucursal($caja_ids, $sale->address_id);

        $helper = new MovimientoCajaHelper();

		foreach ($sale->current_acount_payment_methods as $payment_method) {

			if (!is_null($payment_method->pivot->caja_id)
			&& $payment_method->pivot->caja_id != 0) {
				
	 	        $data = [
		            'concepto_movimiento_caja_id'   => 1,
		            'ingreso'                       => $payment_method->pivot->amount,
		            'egreso'                        => null,
		            'notas'                         => '',
		            'sale_id'                       => $sale->id,
		            'caja_id'                       => $payment_method->pivot->caja_id,

		            // Grupo 223 - Prompt 02: una venta cobrada es un cobro real, aplica liquidacion
		            // y comision (si la caja/metodo de pago la tiene configurada).
		            'aplica_liquidacion'                        => true,
		            'current_acount_payment_method_id'          => $payment_method->id,
		        ];

		    	$helper->crear_movimiento($data);
			}

        }
	}

}
