<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Helpers\contabilidad\cierre\FiscalYearCloser;
use App\Http\Controllers\Helpers\contabilidad\cierre\FiscalYearHelper;
use Illuminate\Http\Request;

/**
 * Ejercicios contables, cierre y reapertura (mision contabilidad-libros-cierre, b2). Todo va bajo `auth:sanctum` +
 * `check_extencion_empresa:contabilidad`: leer pide `contabilidad.index`; cambiar fechas y cerrar piden
 * `contabilidad.editar`; reabrir pide ademas ser el dueño. Sin logica de negocio: vive en los helpers de
 * `Helpers/contabilidad/cierre`.
 *
 * (Extiende `Controller`, como todos los controladores reales del proyecto.)
 */
class AccountingFiscalYearController extends Controller
{
    /**
     * Ejercicios del dueño y los ultimos movimientos del historial de periodos.
     *
     * @return \Illuminate\Http\JsonResponse  ['models' => ejercicios, 'logs' => historial].
     */
    public function index()
    {
        if (!$this->tiene_permiso('contabilidad.index')) {
            return $this->sin_permiso();
        }

        return response()->json(FiscalYearHelper::list($this->userId()), 200);
    }

    /**
     * Cambia las fechas de un ejercicio abierto.
     *
     * @param \Illuminate\Http\Request $request  start_date (solo el primer ejercicio) y end_date.
     * @param int $id
     * @return \Illuminate\Http\JsonResponse  ['model' => ejercicio].
     */
    public function update(Request $request, $id)
    {
        if (!$this->tiene_permiso('contabilidad.editar')) {
            return $this->sin_permiso();
        }

        try {
            $year = FiscalYearHelper::update($this->userId(), $id, $request->input('start_date'), $request->input('end_date'));
        } catch (\DomainException $e) {
            return $this->error($e);
        }

        return response()->json(['model' => $this->fullModel('AccountingFiscalYear', $year->id)], 200);
    }

    /**
     * Vista previa del cierre: chequeos, revaluacion, refundicion y resultado. No escribe nada.
     *
     * @param int $id
     * @return \Illuminate\Http\JsonResponse
     */
    public function preview($id)
    {
        if (!$this->tiene_permiso('contabilidad.index')) {
            return $this->sin_permiso();
        }

        try {
            $preview = FiscalYearHelper::preview($this->userId(), $id);
        } catch (\DomainException $e) {
            return $this->error($e);
        }

        return response()->json($preview, 200);
    }

    /**
     * Cierra el ejercicio.
     *
     * @param int $id
     * @return \Illuminate\Http\JsonResponse  ['model' => ejercicio cerrado].
     */
    public function close($id)
    {
        if (!$this->tiene_permiso('contabilidad.editar')) {
            return $this->sin_permiso();
        }

        try {
            $year = FiscalYearCloser::close($this->userId(), $this->userId(false), $id);
        } catch (\DomainException $e) {
            return $this->error($e);
        }

        return response()->json(['model' => $this->fullModel('AccountingFiscalYear', $year->id)], 200);
    }

    /**
     * Reabre un ejercicio cerrado (solo el dueño, con motivo).
     *
     * @param \Illuminate\Http\Request $request  motivo.
     * @param int $id
     * @return \Illuminate\Http\JsonResponse  ['model' => ejercicio reabierto].
     */
    public function reopen(Request $request, $id)
    {
        if (!$this->tiene_permiso('contabilidad.editar')) {
            return $this->sin_permiso();
        }

        try {
            $year = FiscalYearCloser::reopen($this->userId(), $this->userId(false), $id, $this->is_owner(), $request->input('motivo'));
        } catch (\DomainException $e) {
            return $this->error($e);
        }

        return response()->json(['model' => $this->fullModel('AccountingFiscalYear', $year->id)], 200);
    }

    /**
     * Respuesta de error de un helper: el codigo 403 y 404 se respetan; el resto es 422.
     *
     * @param \DomainException $e
     * @return \Illuminate\Http\JsonResponse
     */
    protected function error(\DomainException $e)
    {
        $status = in_array($e->getCode(), [403, 404], true) ? $e->getCode() : 422;

        return response()->json(['message' => $e->getMessage()], $status);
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
