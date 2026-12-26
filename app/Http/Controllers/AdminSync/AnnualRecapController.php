<?php

namespace App\Http\Controllers\AdminSync;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Helpers\AnnualRecapHelper;
use App\Http\Controllers\Helpers\asistente_ia\AsistenteCanalHelper;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

/**
 * Recibe el link del recap anual del dueño que empuja el admin (misión recap-anual-link, contrato C2):
 *
 *   PUT api/admin-sync/recap-anual
 *   {owner_user_id, year, url|null, viewed_at|null, state_version}   (las cinco claves tienen que venir)
 *
 * La ruta va con `admin.api.key:siempre`: sin clave (o con la instancia sin clave cargada), 401 antes de llegar
 * acá. Sigue el patrón de los demás controladores de AdminSync (extienden Controller, sin modelo base).
 *
 * Una misma base puede tener dos dueños atendidos por dos APIs distintas (cada una con su USER_ID). Por eso
 * el pedido sólo se aplica si `owner_user_id` es EXACTAMENTE el dueño de esta instancia; si no, 409 y no se
 * escribe nada. Nunca se cae a otro dueño. La lógica de guardado vive en AnnualRecapHelper.
 */
class AnnualRecapController extends Controller
{
    /**
     * Guarda el estado del recap del dueño de esta instancia.
     *
     * @param  Request $request Cuerpo del contrato C2.
     * @return JsonResponse 200 `{ok, applied}` · 409 `dueno_no_resoluble` / `dueno_no_coincide` · 422 `validacion`
     */
    public function update(Request $request): JsonResponse
    {
        // Las cinco claves tienen que estar presentes; `url` y `viewed_at` pueden ser null (ausente ≠ null).
        $validator = Validator::make($request->all(), [
            'owner_user_id' => 'present|integer|min:1',
            'year'          => 'present|integer|between:2020,2100',
            'url'           => ['present', 'nullable', 'string', 'max:255', 'regex:/^https?:\/\/[^\s]+$/i'],
            'viewed_at'     => 'present|nullable|date',
            'state_version' => 'present|integer|min:0',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'error'   => 'validacion',
                'message' => (string) $validator->errors()->first(),
            ], 422);
        }

        $dueno = AsistenteCanalHelper::dueno();

        if ($dueno === null) {
            return response()->json([
                'error'   => 'dueno_no_resoluble',
                'message' => 'No se pudo resolver el dueño de esta instancia. '
                    . 'Si la base la comparten varios comercios, falta USER_ID en el .env de este frente.',
            ], 409);
        }

        if ((int) $request->input('owner_user_id') !== (int) $dueno->id) {
            return response()->json([
                'error'   => 'dueno_no_coincide',
                'message' => 'El pedido es para otro dueño: no es el de esta instancia.',
            ], 409);
        }

        $applied = AnnualRecapHelper::apply(
            (int) $dueno->id,
            (int) $request->input('year'),
            $request->input('url'),
            $request->input('viewed_at'),
            (int) $request->input('state_version')
        );

        return response()->json(['ok' => true, 'applied' => $applied], 200);
    }
}
