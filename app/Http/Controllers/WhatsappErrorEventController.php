<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Helpers\WhatsappChatHelper;
use App\Http\Controllers\Helpers\WhatsappErrorEventHelper;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Endpoints del grupo «Errores» del Resumen de WhatsApp (misión errores-whatsapp-resumen): listar los errores de un
 * tipo y marcarlos como vistos o resueltos. Toda la lógica vive en `WhatsappErrorEventHelper`; acá sólo se resuelve
 * el dueño y se arma la respuesta.
 *
 * Rutas gateadas por `auth:sanctum` + `check_extencion_empresa:agentes_ia` (ver routes/api.php), el mismo gate que el
 * resumen: sin permiso propio. Un empleado ve y marca lo del dueño (`userId()` sin `false` resuelve al dueño).
 *
 * `seen` y `resolve` son acciones masivas sobre varias filas, así que no devuelven `fullModel()` (no hay un modelo
 * único): devuelven la cantidad afectada y el resumen ya actualizado, para que la pantalla refresque sus números sin
 * un pedido extra.
 */
class WhatsappErrorEventController extends Controller
{
    /**
     * Lista los errores del dueño (máximo 100, el último primero). Filtros opcionales: `type` e
     * `incluir_resueltos=1`.
     *
     * @param  Request  $request
     * @return JsonResponse  `{ models: [...] }`
     */
    public function index(Request $request): JsonResponse
    {
        $models = WhatsappErrorEventHelper::listar(
            $this->userId(),
            $request->input('type'),
            filter_var($request->input('incluir_resueltos', false), FILTER_VALIDATE_BOOLEAN)
        );

        return response()->json(['models' => $models], 200);
    }

    /**
     * Marca como vistos los errores elegidos por `ids` y/o `type`.
     *
     * @param  Request  $request
     * @return JsonResponse  `{ updated, resumen }`, o 422 `sin_seleccion` si no vino ni `ids` ni `type`.
     */
    public function mark_seen(Request $request): JsonResponse
    {
        if (! $this->hay_seleccion($request)) {
            return $this->respuesta_sin_seleccion();
        }

        $updated = WhatsappErrorEventHelper::marcar_vistos($this->userId(), $request->input('ids'), $request->input('type'));

        return $this->respuesta_de_accion($updated);
    }

    /**
     * Resuelve los errores elegidos por `ids` y/o `type`, dejando constancia de quién lo hizo.
     *
     * @param  Request  $request
     * @return JsonResponse  `{ updated, resumen }`, o 422 `sin_seleccion` si no vino ni `ids` ni `type`.
     */
    public function resolve(Request $request): JsonResponse
    {
        if (! $this->hay_seleccion($request)) {
            return $this->respuesta_sin_seleccion();
        }

        $updated = WhatsappErrorEventHelper::resolver(
            $this->userId(),
            $request->input('ids'),
            $request->input('type'),
            $this->userId(false)
        );

        return $this->respuesta_de_accion($updated);
    }

    /**
     * ¿El pedido trae algo que marcar (una lista de ids o un tipo)?
     *
     * @param  Request  $request
     * @return bool
     */
    protected function hay_seleccion(Request $request)
    {
        $ids = $request->input('ids');
        $type = $request->input('type');

        return (is_array($ids) && count($ids) > 0) || (is_string($type) && trim($type) !== '');
    }

    /**
     * Respuesta 422 de «no dijiste qué marcar».
     *
     * @return JsonResponse
     */
    protected function respuesta_sin_seleccion(): JsonResponse
    {
        return response()->json(['code' => 'sin_seleccion', 'message' => 'Elegí qué errores marcar.'], 422);
    }

    /**
     * Respuesta común de `seen` y `resolve`: cuántas filas se tocaron y el resumen del tablero ya actualizado.
     *
     * @param  int  $updated
     * @return JsonResponse
     */
    protected function respuesta_de_accion($updated): JsonResponse
    {
        return response()->json([
            'updated' => (int) $updated,
            'resumen' => WhatsappChatHelper::resumen_pendientes($this->userId()),
        ], 200);
    }
}
