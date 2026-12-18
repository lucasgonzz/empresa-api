<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Helpers\AssignedClientsScopeHelper;
use App\Http\Controllers\Helpers\CurrentAcountHelper;
use App\Models\CurrentAcount;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class PagadoPorController extends Controller
{
    /**
     * Pagos cruzados de un movimiento. El empleado limitado a sus clientes asignados sólo ve los de movimientos
     * que puede ver; sin limitado el comportamiento es el de siempre.
     *
     * @param  string      $model_name
     * @param  int|string  $model_id
     * @param  int|string  $debe_id   Movimiento del debe (0 = no se pide por debe).
     * @param  int|string  $haber_id  Movimiento del haber (0 = no se pide por haber).
     * @return \Illuminate\Http\JsonResponse
     */
    function index($model_name, $model_id, $debe_id, $haber_id) {
        // Limitado: hace falta pedir un movimiento visible; sin id no se devuelve la tabla entera.
        $limitado = AssignedClientsScopeHelper::is_limited();

        if ($limitado) {
            if ($debe_id != 0) {
                $movimiento_pedido = $debe_id;
            } else if ($haber_id != 0) {
                $movimiento_pedido = $haber_id;
            } else {
                return AssignedClientsScopeHelper::not_found_response();
            }

            if (!AssignedClientsScopeHelper::can_see_current_acount($movimiento_pedido)) {
                return AssignedClientsScopeHelper::not_found_response();
            }
        }

        // CurrentAcountHelper::checkPagos($model_name, $model_id);
        $models = DB::table('pagado_por')
                    ->orderBy('created_at', 'ASC');
        if ($debe_id != 0) {
            $models = $models->where('debe_id', $debe_id);
        } else if ($haber_id) {
            $models = $models->where('haber_id', $haber_id);
        }
        $models = $models->get();
        $models = $this->setModels($models);

        // Limitado: se descartan las filas cuyo debe o haber es de un movimiento que no puede ver.
        if ($limitado) {
            $models = $models->filter(function ($model) {
                return AssignedClientsScopeHelper::can_see_current_acount($model->debe_id)
                    && AssignedClientsScopeHelper::can_see_current_acount($model->haber_id);
            })->values();
        }

        return response()->json(['models' => $models], 200);
    }

    /**
     * Completa cada fila con los movimientos de debe y haber.
     *
     * @param  \Illuminate\Support\Collection  $models
     * @return \Illuminate\Support\Collection
     */
    function setModels($models) {
        foreach ($models as $model) {
            $model->debe = CurrentAcount::find($model->debe_id);
            $model->haber = CurrentAcount::find($model->haber_id);
        }
        return $models;
    }
}
