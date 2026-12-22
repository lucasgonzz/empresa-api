<?php

namespace App\Http\Controllers;

use App\Http\Controllers\CommonLaravel\ImageController;
use App\Http\Controllers\Helpers\UnidadMedidaHelper;
use App\Models\UnidadMedida;
use Illuminate\Http\Request;

/**
 * ABM de unidades de medida (ABM > Articulos). Las del sistema (`user_id` NULL) las ven todos y no
 * se editan ni se borran; las propias las maneja solo su dueño. La logica vive en UnidadMedidaHelper.
 *
 * Errores para la SPA: `{"message": "..."}` sin clave `errors`.
 */
class UnidadMedidaController extends Controller
{

    /**
     * Las del sistema mas las propias, ordenadas por familia.
     *
     * 🔴 La firma NO puede pedir parámetros: `RecursosInicialesController` lo llama como
     * `$controller->index()` para armar los catálogos del arranque.
     *
     * @return \Illuminate\Http\JsonResponse
     */
    public function index() {
        $models = UnidadMedida::delDuenoConGlobales($this->userId())
                                ->withAll()
                                ->get();
        return response()->json(['models' => UnidadMedidaHelper::ordenar($models)], 200);
    }

    /**
     * Alta de una unidad propia. El `user_id` sale de la sesion.
     *
     * @param  \Illuminate\Http\Request  $request  `name`, `family`, `equivalence`.
     * @return \Illuminate\Http\JsonResponse
     */
    public function store(Request $request) {

        $datos = UnidadMedidaHelper::datos_desde_request($request);

        $error = UnidadMedidaHelper::error_de_validacion($datos, $this->userId());

        if (!is_null($error)) {
            return response()->json(['message' => $error], 422);
        }

        $model = UnidadMedida::create([
            'name'          => $datos['name'],
            'magnitude'     => $datos['magnitude'],
            'base_factor'   => $datos['base_factor'],
            'user_id'       => $this->userId(),
        ]);

        return response()->json(['model' => $this->fullModel('UnidadMedida', $model->id)], 201);
    }  

    /**
     * Una del sistema o propia.
     *
     * @param  int  $id
     * @return \Illuminate\Http\JsonResponse
     */
    public function show($id) {

        if (is_null($this->unidad_visible($id))) {
            return $this->no_encontrada();
        }

        return response()->json(['model' => $this->fullModel('UnidadMedida', $id)], 200);
    }

    /**
     * Edita una unidad PROPIA.
     *
     * @param  \Illuminate\Http\Request  $request  `name`, `family`, `equivalence`.
     * @param  int  $id
     * @return \Illuminate\Http\JsonResponse
     */
    public function update(Request $request, $id) {

        $model = $this->unidad_visible($id);

        if (is_null($model)) {
            return $this->no_encontrada();
        }

        if (is_null($model->user_id)) {
            return response()->json(['message' => 'Esta unidad viene con el sistema y no se puede modificar.'], 403);
        }

        $datos = UnidadMedidaHelper::datos_desde_request($request, $model);

        $error = UnidadMedidaHelper::error_de_validacion($datos, $this->userId(), $model);

        if (!is_null($error)) {
            return response()->json(['message' => $error], 422);
        }

        $model->name                = $datos['name'];
        $model->magnitude           = $datos['magnitude'];
        $model->base_factor         = $datos['base_factor'];
        $model->save();

        return response()->json(['model' => $this->fullModel('UnidadMedida', $model->id)], 200);
    }

    /**
     * Borra una unidad PROPIA que ningun articulo use.
     *
     * @param  int  $id
     * @return \Illuminate\Http\Response|\Illuminate\Http\JsonResponse
     */
    public function destroy($id) {

        $model = $this->unidad_visible($id);

        if (is_null($model)) {
            return $this->no_encontrada();
        }

        if (is_null($model->user_id)) {
            return response()->json(['message' => 'Esta unidad viene con el sistema y no se puede eliminar.'], 403);
        }

        $en_uso = UnidadMedidaHelper::articulos_que_la_usan($model->id, $this->userId());

        if ($en_uso > 0) {
            return response()->json([
                'message' => UnidadMedidaHelper::la_usan($en_uso).'. Cambiales la unidad antes de eliminarla.',
            ], 422);
        }

        ImageController::deleteModelImages($model);
        UnidadMedidaHelper::eliminar($model, $this->userId());

        // El nombre en minusculas es el del store de la SPA (hace commit de `unidad_medida/delete`).
        $this->sendDeleteModelNotification('unidad_medida', $model->id);

        return response(null);
    }

    /**
     * La unidad si es del sistema o del dueño de la sesion; null si no existe o es de otro.
     *
     * @param  int  $id
     * @return \App\Models\UnidadMedida|null
     */
    private function unidad_visible($id) {
        return UnidadMedida::delDuenoConGlobales($this->userId())->where('id', $id)->first();
    }

    /**
     * @return \Illuminate\Http\JsonResponse 404 de unidad inexistente o ajena.
     */
    private function no_encontrada() {
        return response()->json(['message' => 'No se encontró la unidad de medida.'], 404);
    }
}
