<?php

namespace App\Http\Controllers\AdminSync;

use App\Http\Controllers\Controller;
use App\Services\Meta\MetaConexionService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * La puerta con la que el admin le ordena a este sistema borrar la conexión de Meta de un usuario (misión
 * meta-conexion-clientes, 10/12/2026, contrato C6).
 *
 *   DELETE api/admin-sync/meta/conexion   body {"meta_user_id": "...", "motivo": "borrado_de_datos"|"desautorizacion"}
 *     → 200 {"ok": true, "borrada": bool, "publicaciones_canceladas": int}
 *
 * Es lo que dispara el callback de borrado de datos (y el de desautorización) que Meta le manda al admin: una
 * sola URL por app, por eso vive allá. Va con `admin.api.key:siempre` (exige `X-Admin-Api-Key` aunque la
 * instancia no tenga clave cargada, porque BORRA un secreto): sin clave, 401, lo contesta el middleware.
 * Un `meta_user_id` que no es de este comercio no borra nada (`borrada: false`). Un cliente viejo sin esta ruta
 * responde 404/405 y el admin reintenta cuando se actualice.
 */
class MetaConexionController extends Controller
{
    /**
     * Borra el token y la selección del conector cuyo `platform_user_id` es el `meta_user_id` recibido y cancela
     * las publicaciones pendientes del comercio.
     *
     * @param  Request  $request
     * @return JsonResponse 200 `{ok, borrada, publicaciones_canceladas}` · 422 `falta_meta_user_id`
     */
    public function destroy(Request $request): JsonResponse
    {
        $meta_user_id = trim((string) $request->input('meta_user_id'));

        if ($meta_user_id === '') {

            return response()->json(['ok' => false, 'error' => 'falta_meta_user_id'], 422);
        }

        $service = new MetaConexionService();

        $resultado = $service->borrar_por_meta_user_id($meta_user_id);

        return response()->json([
            'ok'                       => true,
            'borrada'                  => $resultado['borrada'],
            'publicaciones_canceladas' => $resultado['publicaciones_canceladas'],
        ], 200);
    }
}
