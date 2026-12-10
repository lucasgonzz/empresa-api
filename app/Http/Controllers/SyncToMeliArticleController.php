<?php

namespace App\Http\Controllers;

use App\Http\Controllers\CommonLaravel\ImageController;
use App\Http\Controllers\Helpers\ListadoPorFechaPaginadoHelper;
use App\Http\Controllers\Helpers\SyncToMeliArticleHelper;
use App\Models\SyncToMeliArticle;
use Illuminate\Http\Request;

class SyncToMeliArticleController extends Controller
{


    /**
     * Listado "Por fecha" de las publicaciones salientes. Con `per_page` en la query string responde
     * la página pedida (`models` como paginador de Laravel); sin él, el array entero de siempre.
     *
     * @param  \Illuminate\Http\Request $request
     * @param  string|null $from_date  Fecha desde (Y-m-d); null no filtra por fecha.
     * @param  string|null $until_date Fecha hasta (Y-m-d); null filtra solo el día de `from_date`.
     * @return \Illuminate\Http\JsonResponse
     */
    public function index(Request $request, $from_date = null, $until_date = null) {
        $models = SyncToMeliArticle::where('user_id', $this->userId())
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

        if (ListadoPorFechaPaginadoHelper::pide_paginado($request)) {
            return response()->json(ListadoPorFechaPaginadoHelper::respuesta($models, $request), 200);
        }

        $models = $models->get();
        return response()->json(['models' => $models], 200);
    }

    /**
     * Publicaciones con error sin corregir, de todas las fechas. Siempre paginado.
     *
     * @param  \Illuminate\Http\Request $request
     * @return \Illuminate\Http\JsonResponse
     */
    public function errores_vigentes(Request $request) {
        $query = SyncToMeliArticleHelper::query_errores_vigentes($this->userId());

        return response()->json(ListadoPorFechaPaginadoHelper::respuesta($query, $request), 200);
    }

    /**
     * Números de las tarjetas de arriba de la tabla.
     *
     * @return \Illuminate\Http\JsonResponse
     */
    public function resumen() {
        return response()->json(['resumen' => SyncToMeliArticleHelper::resumen($this->userId())], 200);
    }

    public function destroy($id) {
        $model = SyncToMeliArticle::find($id);
        ImageController::deleteModelImages($model);
        $model->delete();
        $this->sendDeleteModelNotification('SyncToMeliArticle', $model->id);
        return response(null);
    }
}
