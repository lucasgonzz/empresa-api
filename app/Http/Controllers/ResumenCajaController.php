<?php

namespace App\Http\Controllers;

use App\Http\Controllers\CommonLaravel\ImageController;
use App\Http\Controllers\Helpers\caja\CajaVisibilidadHelper;
use App\Http\Controllers\Helpers\caja\ResumenCajaVisibilidadHelper;
use App\Http\Controllers\Pdf\ResumenCajaPdf;
use App\Models\AperturaCaja;
use App\Models\Caja;
use App\Models\MovimientoCaja;
use App\Models\ResumenCaja;
use App\Models\Sale;
use App\Models\TurnoCaja;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

class ResumenCajaController extends Controller
{


    // FROM DATES
    public function index($from_date = null, $until_date = null) {
        $models = ResumenCaja::where('user_id', $this->userId())
                        ->orderBy('created_at', 'DESC')
                        ->withAll();

        // Un empleado ve sólo los resúmenes cuyas cajas ve todas en Tesorería (dueño/admin: todos).
        $models = ResumenCajaVisibilidadHelper::acotar_resumenes_a_tesoreria($models, $this->userId(), $this->user(false));

        if (!is_null($from_date)) {
            if (!is_null($until_date)) {
                $models = $models->whereDate('created_at', '>=', $from_date)
                                ->whereDate('created_at', '<=', $until_date);
            } else {
                $models = $models->whereDate('created_at', $from_date);
            }
        }

        $models = $models->get();
        return response()->json(['models' => $models], 200);
    }

    public function store(Request $request) {

        $turno = TurnoCaja::findOrFail($request->turno_caja_id);

        /**
         * La fecha que eligió el usuario en el formulario. Antes se preguntaba con
         * `property_exists($request, 'fecha')`, que siempre da falso (los datos del request viven
         * en su bag, no como propiedades), así que el resumen salía siempre con la fecha de hoy.
         */
        if ($request->filled('fecha')) {
            $fecha = $request->fecha;

        } else {

            $fecha = Carbon::today()->format('Y/m/d');
        }

        Log::info('fecha:');
        Log::info($fecha);


        $desde = Carbon::parse($fecha .' '.$turno->hora_inicio);
        $hasta = Carbon::parse($fecha .' '.$turno->hora_fin);

        Log::info('desde: '.$desde->format('Y-m-d H:i:s'));
        Log::info('hasta: '.$hasta->format('Y-m-d H:i:s'));

        // Política: NO obligamos cierre de cajas.
        // Tomamos snapshot de saldo actual de cada caja al momento de generar el resumen.
        // Movimientos: sólo los dentro del [desde, hasta])

        // Sólo cajas de la cuenta del dueño (antes se tomaban cajas de otros comercios).
        $cajas = Caja::where('user_id', $this->userId())
                        ->where('address_id', $request->address_id)
                        ->where('employee_id', $request->employee_id)
                        ->get();

        // Un empleado no puede armar un resumen que incluya cajas que no ve en Tesorería: 403 sin crear nada.
        CajaVisibilidadHelper::validar_cajas_de_tesoreria($cajas->pluck('id')->all(), $this->userId(), $this->user(false));

        $sales_cc = Sale::where('user_id', $this->userId())
                        /** Excluye ventas contenedoras de facturación: no son ventas reales. */
                        ->soloVentasReales()
                        ->where('employee_id', $request->employee_id)
                        ->where('created_at', '>=', $desde)
                        ->where('created_at', '<=' ,$hasta)
                        ->whereHas('current_acount')
                        ->where('address_id', $request->address_id)
                        ->get();

        Log::info('cajas: ');
        Log::info($cajas);

        if ($cajas->count() === 0) {
            return response()->json(['message' => 'No hay cajas para la dirección indicada'], 422);
        }

        return DB::transaction(function () use ($request, $turno, $cajas, $desde, $hasta, $sales_cc, $fecha) {

            $resumen = ResumenCaja::create([
                'address_id'     => $request->address_id ,
                'employee_id'    => $request->employee_id ,
                'turno_caja_id'  => $turno->id,
                'fecha'          => $fecha ,
                'total_ingresos' => 0,
                'total_egresos'  => 0,
                'saldo_apertura' => 0,
                'saldo_cierre'   => 0,
                'user_id'        => $this->userId(),
            ]);

            $total_ingresos = 0;
            $total_egresos  = 0;
            $saldo_apertura    = 0;
            $saldo_cierre    = 0;

            foreach ($cajas as $caja) {

                $apertura = AperturaCaja::where('caja_id', $caja->id)
                                    ->where('created_at', '>=', $desde)
                                    ->where('cerrada_at', '<=' ,$hasta)
                                    ->orderBy('id', 'DESC')
                                    ->first();

                Log::info('apertura de '.$caja->name.' caja_id: '.$caja->id.' employee_id: '.$request->employee_id);
                
                if ($apertura) {
                    Log::info($apertura->toArray());
                } else {
                    Log::info('No hay apertura');
                    // return response()->json(['message' => 'No hay apertura para la caja '.$caja->name.' para el turno '.$turno->name], 422);
                }

                if (!$apertura) continue;


                // snapshot de saldo actual al momento de generar el resumen
                // (coincide con tu política de "saldo al momento del resumen")
                $saldo_cierre_turno = (float) ($caja->saldo ?? 0);
                $saldo_inicio_turno = (float) ($caja->saldo ?? 0);

                $resumen->cajas()->attach($caja->id, [
                    'saldo_apertura'   => $apertura->saldo_apertura ?? 0,
                    'saldo_cierre'     => $apertura->saldo_cierre ?? 0,
                    'total_ingresos'   => $apertura->total_ingresos ?? 0,
                    'total_egresos'    => $apertura->total_egresos ?? 0,
                ]);

                $total_ingresos += $apertura->total_ingresos;
                $total_egresos  += $apertura->total_egresos;
                $saldo_apertura  += $apertura->saldo_apertura;
                $saldo_cierre  += $apertura->saldo_cierre;
            }

            $saldo_cuenta_corriente = 0;
            foreach ($sales_cc as $sale) {
                $saldo_cuenta_corriente += $sale->total;
            }
            $total_ingresos += $saldo_cuenta_corriente;

            $resumen->total_ingresos = $total_ingresos;
            $resumen->total_egresos  = $total_egresos;
            $resumen->saldo_apertura  = $saldo_apertura;
            $resumen->saldo_cierre  = $saldo_cierre;
            $resumen->saldo_cuenta_corriente  = $saldo_cuenta_corriente;
            $resumen->save();

            return response()->json(['model' => $this->fullModel('ResumenCaja', $resumen->id)], 201);
        });
    }  

    public function show($id) {
        list($resumen, $rechazo) = ResumenCajaVisibilidadHelper::rechazo_de_resumen_por_id($id, $this->userId(), $this->user(false));

        if (!is_null($rechazo)) {
            return $rechazo;
        }

        return response()->json(['model' => $this->fullModel('ResumenCaja', $id)], 200);
    }

    public function update(Request $request, $id) {
        list($model, $rechazo) = ResumenCajaVisibilidadHelper::rechazo_de_resumen_por_id($id, $this->userId(), $this->user(false));

        if (!is_null($rechazo)) {
            return $rechazo;
        }

        // La tabla `resumen_cajas` no tiene columna `name`: asignarla rompía el UPDATE con un 500.
        // Sólo se escribe si la columna existe; si no, el update no cambia datos y responde el modelo.
        if (Schema::hasColumn('resumen_cajas', 'name')) {
            $model->name = $request->name;
            $model->save();
        }

        $this->sendAddModelNotification('ResumenCaja', $model->id);
        return response()->json(['model' => $this->fullModel('ResumenCaja', $model->id)], 200);
    }

    public function destroy($id) {
        list($model, $rechazo) = ResumenCajaVisibilidadHelper::rechazo_de_resumen_por_id($id, $this->userId(), $this->user(false));

        if (!is_null($rechazo)) {
            return $rechazo;
        }

        ImageController::deleteModelImages($model);
        $model->delete();
        $this->sendDeleteModelNotification('ResumenCaja', $model->id);
        return response(null);
    }

    function pdf($id) {
        $model = ResumenCaja::find($id);

        if (is_null($model)) {
            abort(404);
        }

        // Con sesión de un empleado, el resumen debe tener todas sus cajas visibles. Sin sesión
        // (ventana de transición de links) no se sabe quién descarga: ya decidió el middleware.
        $auth_user = $this->user(false);

        if (!is_null($auth_user)) {
            list($resumen, $rechazo) = ResumenCajaVisibilidadHelper::rechazo_de_resumen_por_id($id, $model->user_id, $auth_user);

            if (!is_null($rechazo)) {
                abort($rechazo->getStatusCode(), $rechazo->getData()->message);
            }
        }

        new ResumenCajaPdf($model);
    }
}
