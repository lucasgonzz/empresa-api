<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Helpers\sale\DevolucionesDeLaVentaHelper;
use App\Models\Sale;

/**
 * Devoluciones de una venta (grupo «Devoluciones» de la venta abierta). La lógica vive en
 * DevolucionesDeLaVentaHelper. Controlador aparte: DevolucionesController es la zona de ARCA / facturar a
 * terceros y SaleController ya está muy cargado.
 *
 * Extiende `Controller` (como todos los controladores reales); `CommonLaravel/__base_controller` es sólo la
 * plantilla para copiar.
 */
class DevolucionesDeVentaController extends Controller
{
    /**
     * Devoluciones de la venta con sus artículos, el total y si se facturaron en ARCA.
     *
     * Incluye ventas eliminadas (se pueden abrir desde el reporte). 404 si la venta no es del negocio.
     *
     * @param int $sale_id
     * @return \Illuminate\Http\JsonResponse {devoluciones: [...]} o 404
     */
    public function index($sale_id)
    {
        $sale = Sale::withTrashed()->where('user_id', $this->userId())->find($sale_id);

        if (is_null($sale)) {
            return response()->json(['message' => 'La venta no existe.'], 404);
        }

        return response()->json(['devoluciones' => DevolucionesDeLaVentaHelper::de_la_venta($sale)], 200);
    }
}
