<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Helpers\formulas\ProductionPlanHelper;
use Illuminate\Http\Request;
use InvalidArgumentException;

/**
 * Endpoints de "Produccion desde pedidos" (mision produccion-desde-pedidos, a2b). Van bajo
 * `auth:sanctum` + `check_extencion_empresa:formulas_produccion`; ademas exigen `remitos_entregas`
 * para analizar (la lista de pedidos explica que activar). La logica vive en
 * `ProductionPlanHelper`; el controlador solo traduce request y respuesta. No usa `fullModel`:
 * devuelve listas y analisis, no un modelo.
 */
class ProductionPlanController extends Controller
{
    /**
     * Pedidos (ventas por remitos) con algo pendiente de entregar.
     *
     * @return \Illuminate\Http\JsonResponse  ['sales' => [...]] o ['requires_extension', 'sales' => []].
     */
    public function pending_orders()
    {
        return response()->json(ProductionPlanHelper::pending_orders($this->userId()), 200);
    }

    /**
     * Analisis de produccion de los pedidos elegidos (no escribe).
     *
     * @param \Illuminate\Http\Request $request  sale_ids.
     * @return \Illuminate\Http\JsonResponse  El analisis; 422 con `message` si no se puede.
     */
    public function analyze(Request $request)
    {
        try {
            $analisis = ProductionPlanHelper::analyze($this->userId(), (array) $request->input('sale_ids', []));
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json($analisis, 200);
    }

    /**
     * Genera las ordenes planificadas: 201 con las ordenes nuevas; 200 con las mismas si el
     * `client_token` ya se habia usado; 422 con `message` si no se puede.
     *
     * @param \Illuminate\Http\Request $request  sale_ids, production_date, client_token, items.
     * @return \Illuminate\Http\JsonResponse  ['models' => ordenes, 'warnings' => textos].
     */
    public function store(Request $request)
    {
        try {
            list($ordenes, $avisos, $creadas) = ProductionPlanHelper::create($this->userId(), $request->all());
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json(['models' => $ordenes, 'warnings' => $avisos], $creadas ? 201 : 200);
    }
}
