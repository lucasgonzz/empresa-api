<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Helpers\contabilidad\asientos\AccountingProcessor;
use App\Http\Controllers\Helpers\contabilidad\asientos\AccountingReportHelper;
use App\Http\Controllers\Helpers\contabilidad\asientos\OpeningBalanceHelper;
use Carbon\Carbon;
use Illuminate\Http\Request;

/**
 * Libros contables de lectura (mision contabilidad-nucleo, b1): diario, mayor, sumas y saldos,
 * pendientes de contabilizar y procesamiento a pedido. Todo bajo `auth:sanctum` +
 * `check_extencion_empresa:contabilidad`. La logica vive en `AccountingReportHelper`.
 */
class AccountingReportController extends Controller
{
    /**
     * Libro diario paginado (50 por pagina).
     *
     * @param \Illuminate\Http\Request $request  desde, hasta, page.
     * @return \Illuminate\Http\JsonResponse
     */
    public function diario(Request $request)
    {
        if (!$this->tiene_permiso('contabilidad.index')) {
            return $this->sin_permiso();
        }

        OpeningBalanceHelper::ensure_activated($this->userId());

        list($from, $to) = $this->rango($request);

        return response()->json(AccountingReportHelper::journal($this->userId(), $from, $to, (int) $request->input('page', 1)), 200);
    }

    /**
     * Mayor de una cuenta imputable.
     *
     * @param \Illuminate\Http\Request $request  cuenta_id, desde, hasta, page.
     * @return \Illuminate\Http\JsonResponse  422 si la cuenta es un padre.
     */
    public function mayor(Request $request)
    {
        if (!$this->tiene_permiso('contabilidad.index')) {
            return $this->sin_permiso();
        }

        OpeningBalanceHelper::ensure_activated($this->userId());

        list($from, $to) = $this->rango($request);

        try {
            $result = AccountingReportHelper::ledger($this->userId(), (int) $request->input('cuenta_id'), $from, $to, (int) $request->input('page', 1), $this->centro($request));
        } catch (\DomainException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json($result, 200);
    }

    /**
     * Sumas y saldos del rango.
     *
     * @param \Illuminate\Http\Request $request  desde, hasta.
     * @return \Illuminate\Http\JsonResponse
     */
    public function sumas_y_saldos(Request $request)
    {
        if (!$this->tiene_permiso('contabilidad.index')) {
            return $this->sin_permiso();
        }

        OpeningBalanceHelper::ensure_activated($this->userId());

        list($from, $to) = $this->rango($request);

        return response()->json(AccountingReportHelper::trial_balance($this->userId(), $from, $to), 200);
    }

    /**
     * Documentos que no se pudieron contabilizar, con el motivo.
     *
     * @return \Illuminate\Http\JsonResponse  ['models' => eventos con error].
     */
    public function pendientes()
    {
        if (!$this->tiene_permiso('contabilidad.index')) {
            return $this->sin_permiso();
        }

        $models = AccountingReportHelper::pending_errors($this->userId());

        return response()->json(['models' => $models], 200);
    }

    /**
     * Procesa los eventos pendientes ahora.
     *
     * @return \Illuminate\Http\JsonResponse
     */
    public function procesar()
    {
        if (!$this->tiene_permiso('contabilidad.editar')) {
            return $this->sin_permiso();
        }

        OpeningBalanceHelper::ensure_activated($this->userId());

        $taken = AccountingProcessor::process_pending($this->userId(), 500);

        return response()->json([
            'processed'     => $taken,
            'pending_count' => AccountingProcessor::pending_count($this->userId()),
        ], 200);
    }

    /**
     * Rango de fechas del pedido (por defecto, el mes en curso).
     *
     * @param \Illuminate\Http\Request $request
     * @return array  [desde, hasta] 'Y-m-d'.
     */
    protected function rango(Request $request)
    {
        try {
            $from = $request->filled('desde') ? Carbon::parse(substr((string) $request->desde, 0, 10))->format('Y-m-d') : Carbon::now()->startOfMonth()->format('Y-m-d');
            $to = $request->filled('hasta') ? Carbon::parse(substr((string) $request->hasta, 0, 10))->format('Y-m-d') : Carbon::now()->format('Y-m-d');
        } catch (\Throwable $e) {
            $from = Carbon::now()->startOfMonth()->format('Y-m-d');
            $to = Carbon::now()->format('Y-m-d');
        }

        return [$from, $to];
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
