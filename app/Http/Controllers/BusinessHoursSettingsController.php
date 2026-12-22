<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Helpers\BusinessHoursHelper;
use App\Http\Controllers\Helpers\UserHelper;
use App\Models\User;
use App\Services\BusinessHoursWeekResolver;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * `GET|PUT api/business-hours`: el negocio ve y carga sus horarios desde el sistema (ABM > Horarios).
 *
 * Leer puede cualquier usuario del negocio (no es un dato sensible y la ficha del empleado lo necesita); guardar,
 * sólo el dueño o un `admin_access`, así un empleado no puede estirar el horario que lo limita. No devuelve
 * `fullModel()`: no es un ABM de filas sino una configuración única por dueño.
 */
class BusinessHoursSettingsController extends Controller
{
    /**
     * El horario del comercio de quien pregunta.
     *
     * @return JsonResponse
     */
    public function show(): JsonResponse
    {
        $person = $this->persona();

        return response()->json(BusinessHoursHelper::leer($this->dueno_de($person), $this->puede_editar($person)), 200);
    }

    /**
     * Valida y guarda el horario del comercio de quien pide.
     *
     * @param  Request  $request  `{dias: [{dia, rangos: [{desde, hasta}]}]}`
     * @return JsonResponse  200 con el horario; 403 sin permiso; 422 con `message`.
     */
    public function update(Request $request): JsonResponse
    {
        $person = $this->persona();

        if (!$this->puede_editar($person)) {
            return response()->json(['message' => 'Sólo el dueño o un administrador pueden cambiar los horarios.'], 403);
        }

        try {
            $days = (new BusinessHoursWeekResolver())->validar($request->all());
        } catch (ValidationException $e) {
            return response()->json([
                'message' => $e->validator->errors()->first(),
                'errors'  => $e->errors(),
            ], 422);
        }

        $owner_id = $this->dueno_de($person);

        BusinessHoursHelper::guardar($owner_id, $days);

        return response()->json(BusinessHoursHelper::leer($owner_id, true), 200);
    }

    /**
     * La persona autenticada, releída de la base (la de la sesión puede tener datos viejos).
     *
     * @return \App\Models\User
     */
    private function persona(): User
    {
        return User::findOrFail(UserHelper::userId(false));
    }

    /**
     * Id del dueño del comercio de la persona.
     *
     * @param  \App\Models\User  $person
     * @return int
     */
    private function dueno_de(User $person): int
    {
        return (int) ($person->owner_id ?: $person->id);
    }

    /**
     * ¿Puede guardar horarios?
     *
     * @param  \App\Models\User  $person
     * @return bool
     */
    private function puede_editar(User $person): bool
    {
        return empty($person->owner_id) || (bool) $person->admin_access;
    }
}
