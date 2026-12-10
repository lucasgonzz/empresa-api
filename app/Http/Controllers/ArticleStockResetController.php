<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Helpers\article\ResetStockFilteredHelper;
use Illuminate\Http\Request;

/**
 * Misión stock-compras-y-reset-filtrados: «Resetear Stock a 0» sobre todos los artículos filtrados del listado.
 * Controlador fino: la lógica vive en `ResetStockFilteredHelper`. (El reseteo por ids sigue en
 * `ArticleController@resetStock`, que no cambia de contrato.)
 *
 * Nota de arquitectura: `CommonLaravel/__base_controller.php` es una plantilla del generador (su clase se llama
 * `MODEL_NAMEController`), no se puede extender; se extiende `Controller` como el resto de los controladores.
 */
class ArticleStockResetController extends Controller
{
    /**
     * Cuenta cuántos artículos alcanza el filtro (para el texto del modal de confirmación).
     *
     * @param \Illuminate\Http\Request $request Cuerpo `{filters}`.
     * @return \Illuminate\Http\JsonResponse 200 `{total}`; 422 sin filtros.
     */
    public function count_filtered(Request $request)
    {
        /** Filtros del listado (array vacío si no vienen). */
        $filters = $this->filters_from($request);

        if (!count($filters)) {
            return response()->json(['message' => 'No hay filtros activos para poner el stock en cero'], 422);
        }

        return response()->json(['total' => ResetStockFilteredHelper::count($this->userId(), $filters)], 200);
    }

    /**
     * Encola el reseteo a cero de todos los artículos del filtro.
     *
     * @param \Illuminate\Http\Request $request Cuerpo `{filters}`.
     * @return \Illuminate\Http\JsonResponse 200 `{message, total, background_process_id}`; 409 si ya hay uno activo;
     *         422 sin filtros o sin resultados.
     */
    public function reset_filtered(Request $request)
    {
        $result = ResetStockFilteredHelper::enqueue($this->userId(), $this->userId(false), $this->filters_from($request));

        return response()->json($result['body'], $result['status']);
    }

    /**
     * Filtros del pedido, siempre como array.
     *
     * @param \Illuminate\Http\Request $request
     * @return array
     */
    protected function filters_from(Request $request)
    {
        $filters = $request->input('filters');

        return is_array($filters) ? $filters : [];
    }
}
