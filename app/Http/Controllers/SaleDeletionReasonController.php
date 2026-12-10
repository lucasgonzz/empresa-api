<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Helpers\sale\SaleDeletionReasonHelper;
use App\Models\SaleDeletionReason;
use Illuminate\Http\Request;

/**
 * ABM de los motivos de eliminación de ventas del negocio (ABM → Ventas, y el «+ Nuevo motivo» del modal de
 * eliminar). La lógica vive en SaleDeletionReasonHelper.
 *
 * Extiende `Controller` (como todos los controladores reales: ahí viven userId() y fullModel());
 * `CommonLaravel/__base_controller` es sólo la plantilla para copiar.
 */
class SaleDeletionReasonController extends Controller
{
    /**
     * Motivos vivos del negocio, en el orden en que se crearon.
     *
     * @return \Illuminate\Http\JsonResponse {models: [...]}
     */
    public function index()
    {
        $models = SaleDeletionReason::where('user_id', $this->userId())
                            ->orderBy('id', 'ASC')
                            ->withAll()
                            ->get();

        return response()->json(['models' => $models], 200);
    }

    /**
     * Crea un motivo (201) o devuelve el que ya existe con ese nombre (200).
     *
     * @param \Illuminate\Http\Request $request Con `name`.
     * @return \Illuminate\Http\JsonResponse {model} o 422 {message}
     */
    public function store(Request $request)
    {
        try {
            list($model, $creado) = SaleDeletionReasonHelper::crear_motivo($this->userId(), $request->input('name'));
        } catch (\DomainException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json(['model' => $this->fullModel('SaleDeletionReason', $model->id)], $creado ? 201 : 200);
    }

    /**
     * Un motivo del negocio.
     *
     * @param int $id
     * @return \Illuminate\Http\JsonResponse {model} o 404
     */
    public function show($id)
    {
        $model = $this->motivo_del_negocio($id);

        if (is_null($model)) {
            return response()->json(['message' => 'El motivo no existe.'], 404);
        }

        return response()->json(['model' => $this->fullModel('SaleDeletionReason', $model->id)], 200);
    }

    /**
     * Cambia el nombre de un motivo. Las ventas ya eliminadas conservan el texto con el que se registraron.
     *
     * @param \Illuminate\Http\Request $request Con `name`.
     * @param int $id
     * @return \Illuminate\Http\JsonResponse {model}, 404 o 422 {message}
     */
    public function update(Request $request, $id)
    {
        $model = $this->motivo_del_negocio($id);

        if (is_null($model)) {
            return response()->json(['message' => 'El motivo no existe.'], 404);
        }

        $nombre = trim((string) $request->input('name'));

        if ($nombre === '') {
            return response()->json(['message' => 'Escribí el nombre del motivo.'], 422);
        }

        $model->name = mb_substr($nombre, 0, SaleDeletionReasonHelper::LARGO_MAXIMO_DEL_NOMBRE);
        $model->save();

        return response()->json(['model' => $this->fullModel('SaleDeletionReason', $model->id)], 200);
    }

    /**
     * Saca el motivo de la lista (soft delete): las ventas eliminadas con él lo siguen mostrando.
     *
     * @param int $id
     * @return \Illuminate\Http\JsonResponse 200 o 404
     */
    public function destroy($id)
    {
        $model = $this->motivo_del_negocio($id);

        if (is_null($model)) {
            return response()->json(['message' => 'El motivo no existe.'], 404);
        }

        $model->delete();

        return response(null, 200);
    }

    /**
     * Motivo vivo del negocio del usuario logueado, o null.
     *
     * @param int $id
     * @return \App\Models\SaleDeletionReason|null
     */
    protected function motivo_del_negocio($id)
    {
        return SaleDeletionReason::where('user_id', $this->userId())->where('id', $id)->first();
    }
}
