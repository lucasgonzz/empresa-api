<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Helpers\contabilidad\asientos\OpeningBalanceHelper;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Configuracion contable del dueño (mision contabilidad-nucleo, b1): fecha de arranque y cierre de
 * periodo (`locked_until`). Subir el cierre lo puede hacer quien tenga `contabilidad.editar`; bajarlo
 * o quitarlo (reabrir un periodo) solo el dueño: un empleado recibe 403. Todo bajo `auth:sanctum` +
 * `check_extencion_empresa:contabilidad`.
 */
class AccountingSettingController extends Controller
{
    /**
     * Configuracion actual (activa la contabilidad si todavia no lo estaba).
     *
     * @return \Illuminate\Http\JsonResponse  ['model' => configuracion].
     */
    public function show()
    {
        if (!$this->tiene_permiso('contabilidad.index')) {
            return $this->sin_permiso();
        }

        $settings = OpeningBalanceHelper::ensure_activated($this->userId());

        return response()->json(['model' => $this->fullModel('AccountingSetting', $settings->id)], 200);
    }

    /**
     * Fija o cambia el cierre de periodo.
     *
     * @param \Illuminate\Http\Request $request  locked_until ('Y-m-d' o vacio para quitarlo).
     * @return \Illuminate\Http\JsonResponse
     */
    public function update(Request $request)
    {
        if (!$this->tiene_permiso('contabilidad.editar')) {
            return $this->sin_permiso();
        }

        $settings = OpeningBalanceHelper::ensure_activated($this->userId());

        $new = null;

        if ($request->filled('locked_until')) {
            try {
                $new = Carbon::parse(substr((string) $request->locked_until, 0, 10))->format('Y-m-d');
            } catch (\Throwable $e) {
                return response()->json(['message' => 'La fecha de cierre no es válida.'], 422);
            }
        }

        $current = empty($settings->locked_until) ? null : substr((string) $settings->locked_until, 0, 10);

        // Reabrir un periodo (bajar o quitar el cierre) es cosa del dueño.
        $reopens = !is_null($current) && (is_null($new) || $new < $current);

        if ($reopens && !$this->is_owner()) {
            return response()->json(['message' => 'Solo el dueño puede reabrir un período cerrado.'], 403);
        }

        DB::table('accounting_settings')->where('id', $settings->id)->update([
            'locked_until'          => $new,
            'locked_by_employee_id' => $this->userId(false),
            'updated_at'            => date('Y-m-d H:i:s'),
        ]);

        return response()->json(['model' => $this->fullModel('AccountingSetting', $settings->id)], 200);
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
