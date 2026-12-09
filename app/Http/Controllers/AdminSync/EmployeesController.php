<?php

namespace App\Http\Controllers\AdminSync;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Helpers\asistente_ia\AsistenteCanalHelper;
use App\Models\User;
use Illuminate\Http\JsonResponse;

/**
 * Lista empleados (users con owner_id) para sincronización hacia admin-api.
 */
class EmployeesController extends Controller
{
    /**
     * Devuelve id, name y phone de los empleados del comercio (instancia empresa-api).
     *
     * Misión asistente-empleados (3/12/2026): si la instancia resuelve a su dueño, sólo trae a SUS
     * empleados y lo avisa con `filtrado_por_dueno: true`. Si no se puede resolver (base compartida sin
     * USER_ID y con varios dueños) mantiene lo de siempre (todos) y manda `false`, para que el admin no
     * aplique esa lista en la sincronización automática. El campo es aditivo.
     *
     * @return JsonResponse
     */
    public function index(): JsonResponse
    {
        /** Dueño de la instancia, o null si no se puede decidir sin ambigüedad. */
        $dueno = AsistenteCanalHelper::dueno();

        /** Empleados: usuarios hijos del dueño del comercio (owner_id no nulo). */
        $consulta = User::query()->whereNotNull('owner_id');

        if (!is_null($dueno)) {
            $consulta->where('owner_id', $dueno->id);
        }

        $employees = $consulta
            ->orderBy('name', 'ASC')
            ->get(['id', 'name', 'phone']);

        /** Payload mínimo para admin-api (sin permisos ni contraseñas). */
        $models = [];
        foreach ($employees as $employee) {
            $models[] = [
                'id'    => (int) $employee->id,
                'name'  => trim((string) ($employee->name ?? '')),
                'phone' => trim((string) ($employee->phone ?? '')),
            ];
        }

        return response()->json([
            'models'            => $models,
            'filtrado_por_dueno' => !is_null($dueno),
        ], 200);
    }
}
