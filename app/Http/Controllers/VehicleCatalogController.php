<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Helpers\BuyerVehicleHelper;
use App\Http\Controllers\Helpers\VehicleCatalogHelper;
use App\Http\Controllers\Helpers\VehicleCompatibilityHelper;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * ABM de vehículos de Autopartes (catálogo, sugerencias, renombrar, unificar y borrar) y reporte de los vehículos
 * de los compradores. La lógica vive en los helpers; acá sólo se autoriza (lectura article.index, escritura
 * article.update) y se responde.
 */
class VehicleCatalogController extends Controller
{
    /**
     * Árbol marcas → modelos → versiones con conteos.
     *
     * @return JsonResponse
     */
    public function index(): JsonResponse
    {
        VehicleCompatibilityHelper::authorize('article.index');

        return response()->json(VehicleCatalogHelper::tree($this->userId()));
    }

    /**
     * Sugerencias de nombres para el editor de la ficha.
     *
     * @param Request $request
     * @return JsonResponse
     */
    public function suggestions(Request $request): JsonResponse
    {
        VehicleCompatibilityHelper::authorize('article.index');

        return response()->json(VehicleCatalogHelper::suggestions(
            $this->userId(), $request->query('brand'), $request->query('model')
        ));
    }

    /**
     * Renombra un ítem del catálogo.
     *
     * @param Request $request
     * @param string $level brand | model | version
     * @param int $id
     * @return JsonResponse
     */
    public function update(Request $request, string $level, int $id): JsonResponse
    {
        VehicleCompatibilityHelper::authorize('article.update');

        return response()->json(VehicleCatalogHelper::rename($level, $id, $request->input('name'), $this->userId()));
    }

    /**
     * Unifica un ítem en otro.
     *
     * @param Request $request
     * @param string $level
     * @param int $id
     * @return JsonResponse
     */
    public function merge(Request $request, string $level, int $id): JsonResponse
    {
        VehicleCompatibilityHelper::authorize('article.update');

        return response()->json(VehicleCatalogHelper::merge($level, $id, $request->input('target_id'), $this->userId()));
    }

    /**
     * Borra un ítem que no se usa.
     *
     * @param string $level
     * @param int $id
     * @return JsonResponse
     */
    public function destroy(string $level, int $id): JsonResponse
    {
        VehicleCompatibilityHelper::authorize('article.update');
        VehicleCatalogHelper::delete($level, $id, $this->userId());

        return response()->json(['deleted' => true]);
    }

    /**
     * Reporte de los vehículos de los compradores de la tienda.
     *
     * @return JsonResponse
     */
    public function buyer_report(): JsonResponse
    {
        VehicleCompatibilityHelper::authorize('article.index');

        return response()->json(BuyerVehicleHelper::report($this->userId()));
    }
}
