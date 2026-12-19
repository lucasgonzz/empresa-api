<?php

namespace App\Http\Controllers\CommonLaravel;

use App\Http\Controllers\CommonLaravel\Helpers\GeneralHelper;
use App\Http\Controllers\Controller;
use App\Http\Controllers\Helpers\AssignedClientsScopeHelper;
use App\Http\Controllers\Helpers\UserHelper;
use Carbon\Carbon;
use Illuminate\Http\Request;

class PreviusDayController extends Controller
{
    /*
    |--------------------------------------------------------------------------
    | PreviusNext
    |--------------------------------------------------------------------------
    |
    |   * El parametro index indica el numero de dias a retroceder
    |   * Direction indica si se esta subiendo o bajando, se usa en el caso
    |   de que no haya ventas en tal fecha, si se esta bajando continua bajando
    |   y viceversa
    |   * only_one_date indica si se esta retrocediendo desde una fecha en especifico
    |   Si es nulo es porque se esta retrocediendo desde el principio
    |   Si no es nulo se empieza a retroceder desde la fecha que llega en esa variable
    |   
    */

    static function previusDays($model_name, $index, $date_param = 'created_at') {
        
        $model_name = GeneralHelper::getModelName($model_name);

        if ($model_name == 'App\\Models\\SyncToTnArticle') {
            $model_name = 'App\\Models\\SyncToTNArticle';
        }

        if ($index == 0) {
            $start = Carbon::now()->startOfWeek();
            $end = Carbon::now()->endOfWeek();
        } else {
            $start = Carbon::now()->subWeeks($index)->startOfWeek();
            $end = Carbon::now()->subWeeks($index)->endOfWeek();
        }
        
        $result = [];
        $index = 0;

        while ($start < $end) {
            $start_date = $start->format('Y-m-d H:i:s');
            $end_date = $start->addDay()->format('Y-m-d H:i:s');
            /*
             * Solo los ids. Hasta el 14/9/2026 esto bajaba las filas COMPLETAS de los 7 dias de la
             * semana (para ventas, con todas sus columnas) y el unico consumidor, la tira de dias de
             * `ControlFecha.vue`, leia `day.models.length` y nada mas. `models` se mantiene, con el
             * mismo largo, para que la SPA vieja siga andando; `cantidad` es lo que lee la nueva.
             * Es un endpoint generico para cualquier modelo fechado, asi que no se especializa.
             *
             * Van como arrays `['id' => N]` y NO como modelos con `select('id')`: al serializar un
             * modelo, Eloquent corre sus `$appends` igual (ProviderOrder calcula `iva_breakdown`,
             * ProductionBatch sus montos), o sea una consulta mas por fila para un dato que nadie
             * lee. Un array no tiene accessors. La forma JSON es la misma: `[{"id": N}, ...]`.
             */
            // Misión soporte-t241-m78: el empleado limitado sólo cuenta a sus clientes asignados (los demás, como hoy).
            $ids = AssignedClientsScopeHelper::scope_for_model($model_name::where('user_id', UserHelper::userId()), $model_name)
                            ->whereBetween($date_param, [$start_date, $end_date])
                            ->pluck('id');
            $result[$index]['date'] = $start_date;
            $result[$index]['models'] = $ids->map(function ($id) {
                return ['id' => $id];
            })->values()->all();
            $result[$index]['cantidad'] = count($ids);
            $index++;
        }
        return response()->json(['days' => $result], 200);
    }
}
