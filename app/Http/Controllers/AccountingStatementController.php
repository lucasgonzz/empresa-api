<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Helpers\contabilidad\asientos\OpeningBalanceHelper;
use App\Http\Controllers\Helpers\contabilidad\estados\CostCenterResultsHelper;
use App\Http\Controllers\Helpers\contabilidad\estados\FinancialStatementsHelper;
use Carbon\Carbon;
use Illuminate\Http\Request;

/**
 * Estado de resultados y balance general (mision contabilidad-libros-cierre, b2), con comparativo opcional contra
 * el año anterior. Solo lectura, con `contabilidad.index`, bajo `auth:sanctum` +
 * `check_extencion_empresa:contabilidad`. Sin logica de negocio: vive en `FinancialStatementsHelper`.
 *
 * (Extiende `Controller`, como todos los controladores reales del proyecto.)
 */
class AccountingStatementController extends Controller
{
    /**
     * Estado de resultados del rango.
     *
     * @param \Illuminate\Http\Request $request  desde, hasta ('Y-m-d') y comparar (1 = con el año anterior).
     * @return \Illuminate\Http\JsonResponse
     */
    public function income(Request $request)
    {
        if (!$this->tiene_permiso('contabilidad.index')) {
            return $this->sin_permiso();
        }

        OpeningBalanceHelper::ensure_activated($this->userId());

        $from = $this->fecha($request, 'desde', Carbon::now()->startOfYear()->format('Y-m-d'));
        $to = $this->fecha($request, 'hasta', Carbon::now()->format('Y-m-d'));

        return response()->json(FinancialStatementsHelper::income_statement($this->userId(), $from, $to, $request->boolean('comparar'), $this->centro($request), $this->unidad($request)), 200);
    }

    /**
     * Balance general a una fecha.
     *
     * @param \Illuminate\Http\Request $request  fecha ('Y-m-d') y comparar (1 = con el año anterior).
     * @return \Illuminate\Http\JsonResponse
     */
    public function balance(Request $request)
    {
        if (!$this->tiene_permiso('contabilidad.index')) {
            return $this->sin_permiso();
        }

        OpeningBalanceHelper::ensure_activated($this->userId());

        $date = $this->fecha($request, 'fecha', Carbon::now()->format('Y-m-d'));

        return response()->json(FinancialStatementsHelper::balance_sheet($this->userId(), $date, $request->boolean('comparar')), 200);
    }

    /**
     * Fecha 'Y-m-d' de un parametro; si falta o no es valida, el valor por defecto.
     *
     * @param \Illuminate\Http\Request $request
     * @param string $key
     * @param string $default
     * @return string
     */
    protected function fecha(Request $request, $key, $default)
    {
        try {
            return $request->filled($key) ? Carbon::parse(substr((string) $request->input($key), 0, 10))->format('Y-m-d') : $default;
        } catch (\Throwable $e) {
            return $default;
        }
    }

    /**
     * Filtro opcional de centro de costo del request: null si no viene, 0 = sin centro, id = ese centro.
     *
     * @param \Illuminate\Http\Request $request
     * @return int|null
     */
    protected function centro(Request $request)
    {
        $value = $request->input('cost_center_id');

        return ($value === null || $value === '') ? null : (int) $value;
    }

    /**
     * Filtro opcional de unidad de negocio del request (cuentas por unidad, c3): null si no viene o si el dueño no tiene la
     * extension `multiempresa` (el parametro se ignora), 0 = sin unidad, id = esa unidad.
     *
     * @param \Illuminate\Http\Request $request
     * @return int|null
     */
    protected function unidad(Request $request)
    {
        $value = $request->input('business_unit_id');

        if ($value === null || $value === '' || !\App\Http\Controllers\Helpers\business_units\MultiempresaGate::owner_enabled($this->userId())) {
            return null;
        }

        return (int) $value;
    }

    /**
     * Resultados por centro de costo (mision centros-de-costo, d1): ingresos, egresos y resultado de cada
     * centro. Ruta con `check_extencion_empresa:centros_de_costo` ademas del grupo de contabilidad.
     *
     * @param \Illuminate\Http\Request $request  desde, hasta.
     * @return \Illuminate\Http\JsonResponse
     */
    public function results_by_cost_center(Request $request)
    {
        if (!$this->tiene_permiso('contabilidad.index') || !$this->tiene_permiso('centros_de_costo.index')) {
            return $this->sin_permiso();
        }

        OpeningBalanceHelper::ensure_activated($this->userId());

        $from = $this->fecha($request, 'desde', Carbon::now()->startOfYear()->format('Y-m-d'));
        $to = $this->fecha($request, 'hasta', Carbon::now()->format('Y-m-d'));

        return response()->json(CostCenterResultsHelper::results($this->userId(), $from, $to), 200);
    }

    /**
     * ¿El usuario tiene el permiso? El dueño y los empleados con admin_access pueden todo.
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
        return response()->json(['message' => 'No tenés permiso para esta acción de Contabilidad.'], 403);
    }
}
