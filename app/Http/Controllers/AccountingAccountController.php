<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Helpers\contabilidad\asientos\OpeningBalanceHelper;
use App\Http\Controllers\Helpers\contabilidad\asientos\ChartOfAccountsHelper;
use Illuminate\Http\Request;

/**
 * Plan de cuentas y "a que cuenta va cada operacion" (mision contabilidad-nucleo, b1). Todo va bajo
 * `auth:sanctum` + `check_extencion_empresa:contabilidad`. El primer contacto activa la contabilidad
 * del dueño (siembra el plan y graba los saldos iniciales).
 *
 * (Extiende `Controller`, como todos los controladores reales del proyecto.)
 */
class AccountingAccountController extends Controller
{
    /**
     * Campos de una cuenta que acepta el pedido.
     *
     * @var array
     */
    const ACCOUNT_FIELDS = ['code', 'name', 'type', 'parent_id', 'is_postable', 'is_active'];

    /**
     * Plan de cuentas del dueño, ordenado por codigo.
     *
     * @return \Illuminate\Http\JsonResponse  ['models' => cuentas].
     */
    public function index()
    {
        if (!$this->tiene_permiso('contabilidad.index')) {
            return $this->sin_permiso();
        }

        OpeningBalanceHelper::ensure_activated($this->userId());

        return response()->json(['models' => ChartOfAccountsHelper::list_accounts($this->userId())], 200);
    }

    /**
     * Alta de una cuenta.
     *
     * @param \Illuminate\Http\Request $request  code, name, type, parent_id, is_postable, is_active.
     * @return \Illuminate\Http\JsonResponse
     */
    public function store(Request $request)
    {
        if (!$this->tiene_permiso('contabilidad.editar')) {
            return $this->sin_permiso();
        }

        OpeningBalanceHelper::ensure_activated($this->userId());

        try {
            $model = ChartOfAccountsHelper::create_account($this->userId(), $request->only(self::ACCOUNT_FIELDS));
        } catch (\DomainException $e) {
            return $this->error_de_negocio($e);
        }

        return response()->json(['model' => $this->fullModel('AccountingAccount', $model->id)], 201);
    }

    /**
     * Edicion de una cuenta.
     *
     * @param \Illuminate\Http\Request $request
     * @param int $id
     * @return \Illuminate\Http\JsonResponse
     */
    public function update(Request $request, $id)
    {
        if (!$this->tiene_permiso('contabilidad.editar')) {
            return $this->sin_permiso();
        }

        try {
            $model = ChartOfAccountsHelper::update_account($this->userId(), $id, $request->only(self::ACCOUNT_FIELDS));
        } catch (\DomainException $e) {
            return $this->error_de_negocio($e);
        }

        return response()->json(['model' => $this->fullModel('AccountingAccount', $model->id)], 200);
    }

    /**
     * Baja de una cuenta sin movimientos ni subcuentas y que ningun rol necesite.
     *
     * @param int $id
     * @return \Illuminate\Http\JsonResponse
     */
    public function destroy($id)
    {
        if (!$this->tiene_permiso('contabilidad.editar')) {
            return $this->sin_permiso();
        }

        try {
            ChartOfAccountsHelper::delete_account($this->userId(), $id);
        } catch (\DomainException $e) {
            return $this->error_de_negocio($e);
        }

        return response()->json(['message' => 'Cuenta borrada'], 200);
    }

    /**
     * A que cuenta va cada operacion (con el nombre de la caja o del concepto de gasto si la fila
     * tiene referencia).
     *
     * @return \Illuminate\Http\JsonResponse  ['models' => roles].
     */
    public function roles()
    {
        if (!$this->tiene_permiso('contabilidad.index')) {
            return $this->sin_permiso();
        }

        OpeningBalanceHelper::ensure_activated($this->userId());

        return response()->json(['models' => ChartOfAccountsHelper::roles_with_names($this->userId())], 200);
    }

    /**
     * Cambia la cuenta a la que va un rol (afecta solo a los asientos que se generen despues).
     *
     * @param \Illuminate\Http\Request $request  accounting_account_id.
     * @param int $id
     * @return \Illuminate\Http\JsonResponse
     */
    public function update_role(Request $request, $id)
    {
        if (!$this->tiene_permiso('contabilidad.editar')) {
            return $this->sin_permiso();
        }

        try {
            $role = ChartOfAccountsHelper::change_role($this->userId(), $id, $request->accounting_account_id);
        } catch (\DomainException $e) {
            return $this->error_de_negocio($e);
        }

        return response()->json(['model' => $this->fullModel('AccountingAccountRole', $role->id)], 200);
    }

    /**
     * Traduce un error de negocio de los helpers a la respuesta JSON (404, 403 o 422 con `message`).
     *
     * @param \DomainException $e
     * @return \Illuminate\Http\JsonResponse
     */
    protected function error_de_negocio(\DomainException $e)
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
