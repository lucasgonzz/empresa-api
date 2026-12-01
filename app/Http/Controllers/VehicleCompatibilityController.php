<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Helpers\VehicleCompatibilityHelper;
use App\Models\VehicleCompatibilityImport;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Rutas de la ficha y de la importación, protegidas por la extensión del comercio. */
class VehicleCompatibilityController extends Controller
{
    /**
     * Devuelve el detalle del artículo para la ficha, acotado al dueño autenticado.
     * @param int $id
     * @return JsonResponse
     */
    public function compatibilities(int $id): JsonResponse
    {
        VehicleCompatibilityHelper::authorize('article.index');

        return response()->json([
            'vehicle_compatibilities' => VehicleCompatibilityHelper::article_rows($id, $this->userId()),
        ]);
    }

    /**
     * Recibe el Excel privado y devuelve el identificador asignado por la API.
     * @param Request $request
     * @return JsonResponse
     */
    public function create_import(Request $request): JsonResponse
    {
        VehicleCompatibilityHelper::authorize('article.update');
        $import = VehicleCompatibilityHelper::queue_import($request, $this->userId(), $this->userId(false));

        return response()->json(['id' => $import->id, 'status' => $import->status], 202);
    }

    /**
     * Expone el progreso de una importación propia sin detalles internos del archivo.
     * @param int $id
     * @return JsonResponse
     */
    public function import_status(int $id): JsonResponse
    {
        VehicleCompatibilityHelper::authorize('article.update');
        $import = VehicleCompatibilityImport::where('user_id', $this->userId())->findOrFail($id);

        return response()->json($import->only(['id', 'status', 'processed', 'imported', 'errors']));
    }
}
