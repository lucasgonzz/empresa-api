<?php

namespace App\Http\Controllers;

use App\Http\Controllers\CommonLaravel\ImageController;
use App\Http\Controllers\Helpers\caja\CajaVisibilidadHelper;
use App\Http\Controllers\Helpers\caja\MovimientoEntreCajaHelper;
use App\Models\MovimientoEntreCaja;
use Illuminate\Http\Request;

class MovimientoEntreCajaController extends Controller
{

    public function index($from_date = null, $until_date = null) {
        $models = MovimientoEntreCaja::where('user_id', $this->userId())
                        ->orderBy('created_at', 'DESC')
                        ->withAll();
        if (!is_null($from_date)) {
            if (!is_null($until_date)) {
                $models = $models->whereDate('created_at', '>=', $from_date)
                                ->whereDate('created_at', '<=', $until_date);
            } else {
                $models = $models->whereDate('created_at', $from_date);
            }
        }

        // Un empleado sólo ve las transferencias cuyas dos cajas ve en Tesorería (dueño y admin ven todas).
        $models = CajaVisibilidadHelper::acotar_transferencias_a_tesoreria($models, $this->userId(), $this->user(false));

        $models = $models->get();
        return response()->json(['models' => $models], 200);
    }

    /**
     * Busca la transferencia en la cuenta del dueño y verifica que el actor vea sus dos cajas.
     * Responde por sí misma los rechazos (404 si no existe en la cuenta, 403 si una caja no es visible).
     *
     * @param int $id Id de la transferencia.
     * @param bool $solo_lectura true sólo en `show`: un empleado puede ver su PROPIO envío a una caja receptora
     *     sin ver el destino. `update` y `destroy` no lo pasan: siguen exigiendo ver las dos cajas.
     * @return \App\Models\MovimientoEntreCaja|\Illuminate\Http\JsonResponse El modelo, o la respuesta de rechazo.
     */
    private function transferencia_de_la_cuenta($id, $solo_lectura = false)
    {
        $model = MovimientoEntreCaja::where('user_id', $this->userId())->where('id', $id)->first();

        if (is_null($model)) {
            return response()->json(['message' => 'El movimiento entre cajas no existe en tu cuenta.'], 404);
        }

        // Comprobante propio de un envío a una caja receptora: se muestra sin pedir ver el destino (sólo lectura).
        if ($solo_lectura && CajaVisibilidadHelper::es_envio_propio_a_receptora($model, $this->userId(), $this->user(false))) {
            return $model;
        }

        // Lanza 403 (OperacionDeCajaInvalidaException) si el empleado no ve alguna de las dos cajas.
        CajaVisibilidadHelper::validar_cajas_de_tesoreria([$model->from_caja_id, $model->to_caja_id], $this->userId(), $this->user(false), true);

        return $model;
    }

    public function store(Request $request) {
        // Permiso de operación del empleado (H1): antes de validar cajas o escribir.
        CajaVisibilidadHelper::exigir_permiso_de_operacion($this->user(false), 'movimiento_entre_caja.store', 'crear movimientos entre cajas');

        // Sin las dos puntas no hay transferencia: antes era un 500 al crear la fila.
        if (empty($request->from_caja_id) || empty($request->to_caja_id)) {
            return response()->json(['message' => 'Elegí la caja de origen y la de destino.'], 422);
        }

        // Prevalidación ANTES de la transacción y de cualquier escritura: cajas de la cuenta y visibles en Tesorería
        // (con la excepción controlada del destino que es caja receptora de transferencias de empleados).
        CajaVisibilidadHelper::validar_cajas_de_transferencia($request->from_caja_id, $request->to_caja_id, $request->amount, $this->userId(), $this->user(false));

        return \Illuminate\Support\Facades\DB::transaction(function () use ($request) {
            \App\Http\Controllers\Helpers\caja\MovimientoCajaHelper::validar_cajas_para_operacion([$request->from_caja_id, $request->to_caja_id]);
            $model = MovimientoEntreCaja::create([
                'num'                   => $this->num('movimiento_entre_cajas'),
                'from_caja_id'          => $request->from_caja_id,
                'to_caja_id'            => $request->to_caja_id,
                'amount'                => $request->amount,
                'employee_id'           => $this->userId(false),
                'user_id'               => $this->userId(),
            ]);

            $helper = new MovimientoEntreCajaHelper();
            $helper->mover($model);

            // $this->sendAddModelNotification('MovimientoEntreCaja', $model->id);
            return response()->json(['model' => $this->fullModel('MovimientoEntreCaja', $model->id)], 201);
        });
    }  

    public function show($id) {
        $model = $this->transferencia_de_la_cuenta($id, true);
        if ($model instanceof \Illuminate\Http\JsonResponse) {
            return $model;
        }
        return response()->json(['model' => $this->fullModel('MovimientoEntreCaja', $id)], 200);
    }

    public function update(Request $request, $id) {
        CajaVisibilidadHelper::exigir_permiso_de_operacion($this->user(false), 'movimiento_entre_caja.update', 'editar movimientos entre cajas');

        $model = $this->transferencia_de_la_cuenta($id);
        if ($model instanceof \Illuminate\Http\JsonResponse) {
            return $model;
        }
        // La tabla no tiene columna editable (el `name` que se escribía antes no existe: siempre daba 500).
        return response()->json(['message' => 'Un movimiento entre cajas no se edita. Si hubo un error, cargá otro en sentido contrario.'], 422);
    }

    public function destroy($id) {
        CajaVisibilidadHelper::exigir_permiso_de_operacion($this->user(false), 'movimiento_entre_caja.delete', 'eliminar movimientos entre cajas');

        $model = $this->transferencia_de_la_cuenta($id);
        if ($model instanceof \Illuminate\Http\JsonResponse) {
            return $model;
        }
        ImageController::deleteModelImages($model);
        $model->delete();
        $this->sendDeleteModelNotification('MovimientoEntreCaja', $model->id);
        return response(null);
    }
}
