<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Helpers\cost_centers\CostCenterAllocationHelper;
use App\Http\Controllers\Helpers\cost_centers\CostCenterHelper;
use App\Http\Controllers\Helpers\cost_centers\CostCenterReportHelper;
use Carbon\Carbon;
use Illuminate\Http\Request;

/**
 * Centros de costo (misión centros-de-costo, d1). Rutas bajo `auth:sanctum` + `check_extencion_empresa:centros_de_costo`.
 * La lista y la distribución de un documento las ve cualquiera con la extensión (quien carga un gasto las
 * necesita); alta, edición, baja e informes piden el permiso `centros_de_costo.index`. La lógica vive en los helpers.
 */
class CostCenterController extends Controller
{
    /**
     * Centros del dueño (activos e inactivos).
     *
     * @return \Illuminate\Http\JsonResponse
     */
    public function index()
    {
        return response()->json(['models' => CostCenterHelper::list($this->userId())], 200);
    }

    /**
     * Alta de un centro.
     *
     * @param \Illuminate\Http\Request $request  code, name.
     * @return \Illuminate\Http\JsonResponse
     */
    public function store(Request $request)
    {
        if (!$this->tiene_permiso('centros_de_costo.index')) {
            return $this->sin_permiso();
        }

        try {
            $center = CostCenterHelper::create($this->userId(), $request->only(['code', 'name']));
        } catch (\DomainException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json(['model' => $this->fullModel('CostCenter', $center->id)], 201);
    }

    /**
     * Edición de un centro (código, nombre, estado).
     *
     * @param \Illuminate\Http\Request $request
     * @param int $id
     * @return \Illuminate\Http\JsonResponse
     */
    public function update(Request $request, $id)
    {
        if (!$this->tiene_permiso('centros_de_costo.index')) {
            return $this->sin_permiso();
        }

        try {
            $center = CostCenterHelper::update($this->userId(), $id, $request->only(['code', 'name', 'is_active']));
        } catch (\DomainException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        if (is_null($center)) {
            return response()->json(['message' => 'No encontramos el centro de costo.'], 404);
        }

        return response()->json(['model' => $this->fullModel('CostCenter', $center->id)], 200);
    }

    /**
     * Baja de un centro sin uso.
     *
     * @param int $id
     * @return \Illuminate\Http\JsonResponse
     */
    public function destroy($id)
    {
        if (!$this->tiene_permiso('centros_de_costo.index')) {
            return $this->sin_permiso();
        }

        try {
            $deleted = CostCenterHelper::delete($this->userId(), $id);
        } catch (\DomainException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        if (!$deleted) {
            return response()->json(['message' => 'No encontramos el centro de costo.'], 404);
        }

        return response()->json(['message' => 'Centro de costo borrado'], 200);
    }

    /**
     * Distribución de un gasto o una compra del dueño, con lo imputado a cada centro.
     *
     * @param string $tipo  expense | provider_order
     * @param int $id
     * @return \Illuminate\Http\JsonResponse
     */
    public function allocations($tipo, $id)
    {
        $models = CostCenterAllocationHelper::for_document($tipo, $id, $this->userId());

        if (is_null($models)) {
            return response()->json(['message' => 'No encontramos el documento.'], 404);
        }

        return response()->json(['models' => $models], 200);
    }

    /**
     * Informe operativo de imputaciones por centro y moneda.
     *
     * @param \Illuminate\Http\Request $request  desde, hasta.
     * @return \Illuminate\Http\JsonResponse
     */
    public function report(Request $request)
    {
        if (!$this->tiene_permiso('centros_de_costo.index')) {
            return $this->sin_permiso();
        }

        $from = $request->filled('desde') ? Carbon::parse(substr((string) $request->input('desde'), 0, 10))->format('Y-m-d') : Carbon::now()->startOfMonth()->format('Y-m-d');
        $to = $request->filled('hasta') ? Carbon::parse(substr((string) $request->input('hasta'), 0, 10))->format('Y-m-d') : Carbon::now()->format('Y-m-d');

        return response()->json(CostCenterReportHelper::report($this->userId(), $from, $to), 200);
    }

    /**
     * ¿El usuario (dueño o empleado) tiene el permiso? El dueño y el administrador siempre.
     *
     * @param string $slug
     * @return bool
     */
    protected function tiene_permiso($slug)
    {
        if ($this->is_admin()) {
            return true;
        }

        return $this->user(false)->permissions->contains('slug', $slug);
    }

    /**
     * Respuesta 403 de falta de permiso.
     *
     * @return \Illuminate\Http\JsonResponse
     */
    protected function sin_permiso()
    {
        return response()->json(['message' => 'No tenés permiso para esta acción de Centros de costo.'], 403);
    }
}
