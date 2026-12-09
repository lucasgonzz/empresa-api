<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Helpers\fce\FceTrackingHelper;
use DomainException;
use Illuminate\Http\Request;

/**
 * Endpoints del seguimiento de FCE MiPyME (mision fce-mipyme). Todos van bajo `auth:sanctum` +
 * `check_extencion_empresa:fce_mipyme` y piden el permiso `comprobantes.index` (el dueño y los empleados con
 * acceso de administrador pasan). La logica vive en `FceTrackingHelper`; el controlador solo traduce el pedido.
 * (Extiende `Controller`: `CommonLaravel\__base_controller` es solo la plantilla de copiar y pegar.)
 */
class FceTrackingController extends Controller
{
    /** Permiso que habilita ver y registrar el seguimiento. */
    const PERMISO = 'comprobantes.index';

    /**
     * Listado con filtros y paginacion.
     *
     * @param \Illuminate\Http\Request $request
     * @return \Illuminate\Http\JsonResponse  models, total, per_page, current_page, last_page.
     */
    public function index(Request $request)
    {
        if (!$this->tiene_permiso(self::PERMISO)) {
            return $this->sin_permiso();
        }

        return response()->json(FceTrackingHelper::listar($request->all(), $this->userId()), 200);
    }

    /**
     * Resumen de alertas.
     *
     * @return \Illuminate\Http\JsonResponse
     */
    public function summary()
    {
        if (!$this->tiene_permiso(self::PERMISO)) {
            return $this->sin_permiso();
        }

        return response()->json(FceTrackingHelper::resumen($this->userId()), 200);
    }

    /**
     * Una factura con su historial.
     *
     * @param int $id
     * @return \Illuminate\Http\JsonResponse  model.
     */
    public function show($id)
    {
        if (!$this->tiene_permiso(self::PERMISO)) {
            return $this->sin_permiso();
        }

        $fila = FceTrackingHelper::detalle($id, $this->userId());

        if (is_null($fila)) {
            return response()->json(['message' => 'El seguimiento no existe.'], 404);
        }

        return response()->json(['model' => $fila], 200);
    }

    /**
     * Registra una accion (aceptar, rechazar, transmitir, marcar cobrada, notas...).
     *
     * @param \Illuminate\Http\Request $request  action, date, reason, agent_name, notes.
     * @param int $id
     * @return \Illuminate\Http\JsonResponse  model, o 404 / 422 con message.
     */
    public function update(Request $request, $id)
    {
        if (!$this->tiene_permiso(self::PERMISO)) {
            return $this->sin_permiso();
        }

        $usuario = $this->user(false);

        $employee_id = !is_null($usuario->owner_id) ? $usuario->id : null;

        try {
            $fila = FceTrackingHelper::aplicar_accion($id, $this->userId(), $employee_id, $request->all());
        } catch (DomainException $e) {
            $status = $e->getCode() === 404 ? 404 : 422;
            return response()->json(['message' => $e->getMessage()], $status);
        }

        return response()->json(['model' => $fila], 200);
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
        return response()->json(['message' => 'No tenés permiso para ver las Facturas de Crédito'], 403);
    }
}
