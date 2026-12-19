<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Helpers\AssignedClientsScopeHelper;
use App\Http\Controllers\Helpers\business_units\BusinessUnitDashboardHelper;
use App\Http\Controllers\Helpers\business_units\BusinessUnitHelper;
use App\Http\Controllers\Helpers\business_units\CuentaPorUnidadHelper;
use Illuminate\Http\Request;

/**
 * Unidades de negocio (mision unidades-de-negocio, c1). Todo va bajo `auth:sanctum` + `check_extencion_empresa:multiempresa`:
 * leer (listado y tablero) pide `unidades_negocio.index`; crear, editar y borrar piden `unidades_negocio.editar`. Sin
 * logica de negocio: vive en `Helpers/business_units`.
 *
 * (Extiende `Controller`, como todos los controladores reales del proyecto; `__base_controller` es solo una plantilla.)
 */
class BusinessUnitController extends Controller
{
    /**
     * Listado de unidades con sus sucursales, cajas y puntos de venta, y lo que quedo sin unidad.
     *
     * @return \Illuminate\Http\JsonResponse  ['models', 'sin_unidad'].
     */
    public function index()
    {
        if (!$this->tiene_permiso('unidades_negocio.index')) {
            return $this->sin_permiso_de_lectura();
        }

        return response()->json(BusinessUnitHelper::listar($this->userId()), 200);
    }

    /**
     * Alta de una unidad.
     *
     * @param \Illuminate\Http\Request $request  name, color, address_ids, caja_ids, afip_information_ids.
     * @return \Illuminate\Http\JsonResponse  ['model'] (201).
     */
    public function store(Request $request)
    {
        if (!$this->tiene_permiso('unidades_negocio.editar')) {
            return $this->sin_permiso_de_escritura();
        }

        try {
            $unidad = BusinessUnitHelper::crear($this->userId(), $request->all());
        } catch (\DomainException $e) {
            return $this->error_de_negocio($e);
        }

        return response()->json(['model' => $this->con_recursos($this->fullModel('BusinessUnit', $unidad->id))], 201);
    }

    /**
     * Edicion de una unidad.
     *
     * @param \Illuminate\Http\Request $request
     * @param int $id
     * @return \Illuminate\Http\JsonResponse  ['model'].
     */
    public function update(Request $request, $id)
    {
        if (!$this->tiene_permiso('unidades_negocio.editar')) {
            return $this->sin_permiso_de_escritura();
        }

        try {
            $unidad = BusinessUnitHelper::actualizar($this->userId(), $id, $request->all());
        } catch (\DomainException $e) {
            return $this->error_de_negocio($e);
        }

        return response()->json(['model' => $this->con_recursos($this->fullModel('BusinessUnit', $unidad->id))], 200);
    }

    /**
     * Borra una unidad (sus recursos quedan sin unidad).
     *
     * @param int $id
     * @return \Illuminate\Http\JsonResponse
     */
    public function destroy($id)
    {
        if (!$this->tiene_permiso('unidades_negocio.editar')) {
            return $this->sin_permiso_de_escritura();
        }

        try {
            BusinessUnitHelper::borrar($this->userId(), $id);
        } catch (\DomainException $e) {
            return $this->error_de_negocio($e);
        }

        return response()->json(['message' => 'Unidad de negocio eliminada'], 200);
    }

    /**
     * Tablero consolidado del periodo.
     *
     * @param \Illuminate\Http\Request $request  desde, hasta ('Y-m-d').
     * @return \Illuminate\Http\JsonResponse  ['unidades', 'sin_unidad', 'consolidado'].
     */
    public function dashboard(Request $request)
    {
        if (!$this->tiene_permiso('unidades_negocio.index')) {
            return $this->sin_permiso_de_lectura();
        }

        try {
            $tablero = BusinessUnitDashboardHelper::tablero($this->userId(), $request->input('desde'), $request->input('hasta'));
        } catch (\DomainException $e) {
            return $this->error_de_negocio($e);
        }

        return response()->json($tablero, 200);
    }

    /**
     * Unidades del dueño para los formularios de cobro (cuentas por unidad, c3). No pide `unidades_negocio.index`: lo usan los
     * formularios de cualquier empleado.
     *
     * @return \Illuminate\Http\JsonResponse  [{id, name, color}].
     */
    public function opciones()
    {
        return response()->json(CuentaPorUnidadHelper::opciones($this->userId()), 200);
    }

    /**
     * Saldo de una cuenta corriente repartido por unidad (cuentas por unidad, c3). Sin permiso extra: el mismo que deja ver la
     * cuenta corriente.
     *
     * @param int $credit_account_id
     * @return \Illuminate\Http\JsonResponse
     */
    public function saldos_de_cuenta($credit_account_id)
    {
        // Misión soporte-t241-m78: la cuenta de un cliente que no es de los asignados al empleado limitado responde
        // igual que una cuenta inexistente (404). Sin efecto para el dueño ni para quien no está limitado.
        if (!AssignedClientsScopeHelper::can_see_credit_account($credit_account_id)) {
            return response()->json(['message' => 'No existe esa cuenta corriente'], 404);
        }

        try {
            $saldos = CuentaPorUnidadHelper::saldos_de_cuenta($this->userId(), $credit_account_id);
        } catch (\DomainException $e) {
            return $this->error_de_negocio($e);
        }

        return response()->json($saldos, 200);
    }

    /**
     * Suma a la unidad devuelta por `fullModel` las listas de ids de sus recursos.
     *
     * @param \App\Models\BusinessUnit $unidad
     * @return \App\Models\BusinessUnit
     */
    protected function con_recursos($unidad)
    {
        return BusinessUnitHelper::con_recursos($unidad);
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
     * 403 de falta de permiso de lectura.
     *
     * @return \Illuminate\Http\JsonResponse
     */
    protected function sin_permiso_de_lectura()
    {
        return response()->json(['message' => 'No tenés permiso para ver las unidades de negocio'], 403);
    }

    /**
     * 403 de falta de permiso de escritura.
     *
     * @return \Illuminate\Http\JsonResponse
     */
    protected function sin_permiso_de_escritura()
    {
        return response()->json(['message' => 'No tenés permiso para cambiar las unidades de negocio'], 403);
    }

    /**
     * Respuesta de un error de negocio: 404 si no existe, 422 con el texto exacto en el resto.
     *
     * @param \DomainException $e
     * @return \Illuminate\Http\JsonResponse
     */
    protected function error_de_negocio(\DomainException $e)
    {
        $status = in_array($e->getCode(), [403, 404], true) ? $e->getCode() : 422;

        return response()->json(['message' => $e->getMessage()], $status);
    }
}
