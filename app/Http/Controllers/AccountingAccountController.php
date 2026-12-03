<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Helpers\contabilidad\asientos\OpeningBalanceHelper;
use App\Models\AccountingAccount;
use App\Models\AccountingAccountRole;
use App\Models\Caja;
use App\Models\ExpenseConcept;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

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

        $models = AccountingAccount::where('user_id', $this->userId())->get()->all();

        usort($models, function ($a, $b) {
            return strnatcmp($a->code, $b->code);
        });

        return response()->json(['models' => $models], 200);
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

        $problem = $this->validar_cuenta($request, null);

        if (!is_null($problem)) {
            return response()->json(['message' => $problem], 422);
        }

        $model = AccountingAccount::create([
            'user_id'     => $this->userId(),
            'code'        => trim($request->code),
            'name'        => trim($request->name),
            'type'        => $request->type,
            'parent_id'   => $request->parent_id ? (int) $request->parent_id : null,
            'is_postable' => $request->has('is_postable') ? ($request->is_postable ? 1 : 0) : 1,
            'is_active'   => $request->has('is_active') ? ($request->is_active ? 1 : 0) : 1,
            'is_system'   => 0,
        ]);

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

        $model = AccountingAccount::where('user_id', $this->userId())->where('id', $id)->first();

        if (is_null($model)) {
            return response()->json(['message' => 'No encontramos la cuenta.'], 404);
        }

        $problem = $this->validar_cuenta($request, $model);

        if (!is_null($problem)) {
            return response()->json(['message' => $problem], 422);
        }

        $model->code = trim($request->code);
        $model->name = trim($request->name);
        $model->type = $request->type;
        $model->parent_id = $request->parent_id ? (int) $request->parent_id : null;

        if ($request->has('is_postable')) {
            $model->is_postable = $request->is_postable ? 1 : 0;
        }

        if ($request->has('is_active')) {
            $model->is_active = $request->is_active ? 1 : 0;
        }

        $model->save();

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

        $model = AccountingAccount::where('user_id', $this->userId())->where('id', $id)->first();

        if (is_null($model)) {
            return response()->json(['message' => 'No encontramos la cuenta.'], 404);
        }

        $has_lines = DB::table('journal_entry_lines')->where('accounting_account_id', $model->id)->exists();
        $has_role = AccountingAccountRole::where('accounting_account_id', $model->id)->exists();

        if ((int) $model->is_system || $has_lines || $has_role) {
            return response()->json(['message' => 'La cuenta tiene movimientos: desactivala en lugar de borrarla'], 422);
        }

        if (AccountingAccount::where('parent_id', $model->id)->exists()) {
            return response()->json(['message' => 'La cuenta agrupa otras cuentas: borrá o movés primero sus subcuentas.'], 422);
        }

        $model->delete();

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

        $models = AccountingAccountRole::where('user_id', $this->userId())->orderBy('id')->get();

        $cajas = Caja::where('user_id', $this->userId())->pluck('name', 'id')->all();
        $concepts = ExpenseConcept::where('user_id', $this->userId())->pluck('name', 'id')->all();

        foreach ($models as $model) {

            $name = null;

            if ($model->reference_type === 'caja' && isset($cajas[$model->reference_id])) {
                $name = $cajas[$model->reference_id];
            } elseif ($model->reference_type === 'expense_concept' && isset($concepts[$model->reference_id])) {
                $name = $concepts[$model->reference_id];
            }

            $model->setAttribute('reference_name', $name);
        }

        return response()->json(['models' => $models], 200);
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

        $role = AccountingAccountRole::where('user_id', $this->userId())->where('id', $id)->first();

        if (is_null($role)) {
            return response()->json(['message' => 'No encontramos la fila.'], 404);
        }

        $account = AccountingAccount::where('user_id', $this->userId())->where('id', (int) $request->accounting_account_id)->first();

        if (is_null($account)) {
            return response()->json(['message' => 'Elegí una cuenta del plan de cuentas.'], 422);
        }

        if (!(int) $account->is_postable) {
            return response()->json(['message' => 'La cuenta '.$account->code.' '.$account->name.' agrupa otras cuentas: elegí una subcuenta.'], 422);
        }

        $role->accounting_account_id = $account->id;
        $role->save();

        // La cuenta que un rol usa pasa a ser de sistema (no se borra).
        if (!(int) $account->is_system) {
            $account->is_system = 1;
            $account->save();
        }

        return response()->json(['model' => $this->fullModel('AccountingAccountRole', $role->id)], 200);
    }

    /**
     * Valida los datos de una cuenta.
     *
     * @param \Illuminate\Http\Request $request
     * @param \App\Models\AccountingAccount|null $current  La cuenta que se edita.
     * @return string|null  Mensaje del problema, o null si esta bien.
     */
    protected function validar_cuenta(Request $request, $current)
    {
        if (trim((string) $request->code) === '' || trim((string) $request->name) === '') {
            return 'La cuenta necesita código y nombre.';
        }

        if (!in_array($request->type, ['asset', 'liability', 'equity', 'income', 'expense'], true)) {
            return 'Elegí el tipo de cuenta.';
        }

        $duplicate = AccountingAccount::where('user_id', $this->userId())->where('code', trim($request->code));

        if (!is_null($current)) {
            $duplicate->where('id', '!=', $current->id);
        }

        if ($duplicate->exists()) {
            return 'Ya existe una cuenta con el código '.trim($request->code).'.';
        }

        if ($request->parent_id) {

            $parent = AccountingAccount::where('user_id', $this->userId())->where('id', (int) $request->parent_id)->first();

            if (is_null($parent)) {
                return 'La cuenta padre no existe.';
            }

            if (!is_null($current) && (int) $parent->id === (int) $current->id) {
                return 'Una cuenta no puede ser su propio padre.';
            }
        }

        if (!is_null($current) && $request->has('is_postable') && !$request->is_postable
            && DB::table('journal_entry_lines')->where('accounting_account_id', $current->id)->exists()) {
            return 'La cuenta tiene movimientos: no puede pasar a agrupar otras cuentas.';
        }

        return null;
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
