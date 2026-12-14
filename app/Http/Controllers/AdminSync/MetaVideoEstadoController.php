<?php

namespace App\Http\Controllers\AdminSync;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Helpers\MetaVideoHelper;
use App\Models\MetaVideo;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * El aviso del admin cuando Lucas termina de editar un video (misión meta-campanas-agente, 14/12/2026, etapa E4, contrato V6).
 *
 *   POST api/admin-sync/meta-videos/{uuid}/estado   body {"estado": "editado"|"rechazado", "nota"?, "bytes"?, "duracion_segundos"?}
 *     → 200 {"ok": true} · 404 {"ok": false} si el uuid no es de este sistema · 422 si el estado no es uno de los dos
 *
 * Va con `admin.api.key:siempre` (exige `X-Admin-Api-Key` aunque la instancia no tenga clave cargada): sin clave, 401, lo contesta el
 * middleware. Es idempotente: el admin reintenta el aviso y repetirlo deja lo mismo. El editado NO viaja: queda en el admin y el ERP
 * pide una URL firmada cuando lo necesita.
 */
class MetaVideoEstadoController extends Controller
{
    /**
     * Guarda el estado que informa el admin.
     *
     * @param  \Illuminate\Http\Request  $request
     * @param  string  $uuid
     * @return \Illuminate\Http\JsonResponse
     */
    public function store(Request $request, $uuid): JsonResponse
    {
        $estado = strtolower(trim((string) $request->input('estado')));

        if (!in_array($estado, MetaVideo::ESTADOS_DE_AVISO, true)) {

            return response()->json(['ok' => false, 'error' => 'estado_invalido'], 422);
        }

        $video = MetaVideo::where('uuid', strtolower((string) $uuid))->first();

        if (!$video) {

            return response()->json(['ok' => false, 'error' => 'video_desconocido'], 404);
        }

        $datos = ['estado' => $estado];

        foreach (['nota', 'bytes', 'duracion_segundos'] as $campo) {

            if ($request->has($campo)) {

                $datos[$campo] = $request->input($campo);
            }
        }

        MetaVideoHelper::aplicar_estado($video, $datos);

        return response()->json(['ok' => true], 200);
    }
}
