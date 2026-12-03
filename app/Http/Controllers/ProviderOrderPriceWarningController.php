<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Helpers\ProviderPriceOfferHelper;
use App\Http\Controllers\Helpers\UserHelper;
use App\Http\Controllers\Helpers\providerOrder\PriceWarningHelper;
use Illuminate\Http\Request;

/**
 * Aviso de precio en compras (misión aviso-precio-compras): vista previa, sólo lectura, de cuánto cambia el
 * costo de cada renglón. La lógica vive en PriceWarningHelper. Va detrás de la extensión
 * `aviso_precio_compras` (middleware de la ruta). Extiende `Controller` (como ArticleLotController):
 * `CommonLaravel\__base_controller` es sólo la plantilla de copiar y pegar y no se puede extender.
 */
class ProviderOrderPriceWarningController extends Controller
{
    /**
     * POST provider-order/price-warnings
     *
     * Importes: `costo_nuevo`, `costo_actual` y `ultimo_costo_proveedor` viajan SIEMPRE en PESOS (lo que está en
     * dólares se convierte con la cotización del dueño) y son netos de IVA; sin permiso de costos van en null.
     *
     * @param \Illuminate\Http\Request $request provider_order_id, provider_id, precios_incluyen_iva, moneda_id, rows.
     * @return \Illuminate\Http\JsonResponse {umbral, update_prices, can_see_cost, rows} o 422 si hay demasiados renglones.
     */
    public function index(Request $request)
    {
        $renglones = $request->input('rows', []);

        if (is_array($renglones) && count($renglones) > PriceWarningHelper::MAXIMO_DE_RENGLONES) {
            return response()->json([
                'message' => 'Podés revisar hasta ' . PriceWarningHelper::MAXIMO_DE_RENGLONES . ' artículos por vez.',
            ], 422);
        }

        $owner = UserHelper::user();

        $can_see_cost = ProviderPriceOfferHelper::can_see_cost(UserHelper::user(false));

        return response()->json(PriceWarningHelper::build($owner, $can_see_cost, $request->all()), 200);
    }
}
