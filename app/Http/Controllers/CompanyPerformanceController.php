<?php

namespace App\Http\Controllers;

/* 
    * Este lo uso para agrupar los company_performance de distintos meses
        y sumar todos en uno solo
*/
use App\Http\Controllers\Helpers\CompanyPerformanceHelper;
use App\Http\Controllers\Helpers\CompanyPerformanceUsersAddressesPaymentMethodsHelper as PaymentMethodsHelper;
use App\Http\Controllers\Helpers\PerformanceHelper;
use App\Http\Controllers\Helpers\ReportPaymentMethodHelper;
use App\Http\Controllers\Helpers\RangoFechasReporteHelper;
use App\Models\CompanyPerformance;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

class CompanyPerformanceController extends Controller
{

  /**
   * Reporte del día actual (sin parámetros) o de un rango arbitrario de días.
   * Si solo se envía $inicio, se usa como inicio y fin del rango (un único día).
   *
   * @param string|null $inicio Fecha inicio en Y-m-d; null → día actual
   * @param string|null $fin    Fecha fin en Y-m-d; null → mismo día que $inicio
   */
    function index(Request $request, $inicio = null, $fin = null) {

        if (!is_null($inicio)) {

            /* Cuando no hay fin se interpreta como un único día */
            $fecha_fin = !is_null($fin) ? $fin : $inicio;

            /* Soporte t177: fechas inválidas, "Desde" posterior a "Hasta" o más de 366 días → 422 en
               castellano en lugar del 500 "Server Error" (el reporte legado carga todo en memoria y
               un rango enorme lo mata). Los reportes contables nuevos no tienen este tope. */
            $rango_invalido = RangoFechasReporteHelper::validar($inicio, $fecha_fin, RangoFechasReporteHelper::MAX_DIAS_GRAFICOS);

            if (!is_null($rango_invalido)) {

                return $rango_invalido;
            }

            $helper = new CompanyPerformanceHelper();

            $result = $helper->get_company_performances_from_dates($inicio, $fecha_fin);

            return response()->json([
                'model'            => $result['company_performance'],
                'meses_anteriores' => $result['meses_anteriores'],
                'fecha_inicio'     => $inicio,
                'fecha_fin'        => $fecha_fin,
            ], 201);

        }

        /* Sin fechas: reporte del día actual (caché con renovación automática). Con ?forzar=1 (botón
           Actualizar de Reportes) se regenera igual, sin esperar a que venza DURACION_REPORTES. */
        $this->check_tiempo_ultima_creada($request->boolean('forzar'));

        $company_performance = $this->get_company_performance_today(true);

        /* Ítem sintético "Sin método de pago / Otros" para lo cobrado sin método o con un método borrado (ticket 177) */
        ReportPaymentMethodHelper::append_no_method_items($company_performance);

        $helper = new PaymentMethodsHelper($company_performance, $this->userId());

        $helper->set_users_relation();

        $helper->set_addresses_relation();

        /* snapshot_disponible: true porque la deuda del día actual viene calculada en tiempo real
           por PerformanceHelper::set_deuda_clientes() y set_deuda_proveedores(), no desde snapshots */
        return response()->json([
            'model'               => $company_performance,
            'snapshot_disponible' => true,
        ], 201);

    }

    /**
     * Recalcula el snapshot del tablero del día solo si no existe o si tiene más de
     * config('app.duracion_reportes') minutos (DURACION_REPORTES, default 10). Antes era
     * env('DURACION_REPORTES', 1): con config:cache env() devuelve null y el snapshot se
     * recalculaba en CADA entrada, y sin cache lo hacía cada minuto igual — en Fenix son
     * >10 s por entrada al tablero.
     *
     * @param bool $forzar true → regenera sin mirar la antigüedad del snapshot
     * @return void
     */
    function check_tiempo_ultima_creada($forzar = false) {

        $current_company_performance = $this->get_company_performance_today();

        if ($forzar || is_null($current_company_performance) || $current_company_performance->created_at->lt(Carbon::now()->subMinutes(config('app.duracion_reportes')))) {

            if (!is_null($current_company_performance)) {

                $current_company_performance->delete();
            }
            

            $performance_helper = new PerformanceHelper(null, null, $this->userId());

            $performance_helper->create_company_performance();
        } 

    }

    function get_company_performance_from_date($inicio) {

        $year = explode('-', $inicio)[0];
        $month = explode('-', $inicio)[1];
        $day = explode('-', $inicio)[2];

        $company_performance = CompanyPerformance::where('user_id', $this->userId())
                                                    ->where('year', $year)
                                                    ->where('month', $month)
                                                    ->where('day', $day)
                                                    ->withAll()
                                                    ->first();

        return $company_performance;
    }

    function get_company_performance_today($with_all = false) {

        $model = CompanyPerformance::where('user_id', $this->userId())
                                    ->where('from_today', 1);
        if ($with_all) {
            $model = $model->withAll();
        }
        $model = $model->first();
        return $model;
    }
    
    /*
        * Este metodo es llamado por el command "set_company_performances"
        * El metodo create_company_performance de la clase PerformanceHelper 
            es el que hace realmente el trabajo duro
    */
    function create($month, $year, $user_id) {

        $performance_helper = new PerformanceHelper($month, $year, $user_id);

        $performance_helper->create_company_performance();

    }

    function borrar_los_realizados_durante_el_mes($month, $year, $user_id) {

        $company_performances = CompanyPerformance::where('user_id', $user_id)
                            ->where('month', $month)
                            ->where('year', $year)
                            ->get();

        foreach ($company_performances as $company_performance) {
            
            $company_performance->delete();
        }

    }

}
