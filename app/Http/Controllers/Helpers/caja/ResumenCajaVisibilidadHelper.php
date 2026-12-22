<?php

namespace App\Http\Controllers\Helpers\caja;

use App\Models\ResumenCaja;

/**
 * Regla de visibilidad de los resúmenes de caja (misión cajas-permisos-reintento).
 *
 * Un resumen suma saldos y totales de varias cajas, así que un empleado (no administrador) lo ve
 * sólo si ve TODAS sus cajas en Tesorería (misma idea que las transferencias: las dos puntas
 * visibles). Un resumen sin cajas (sólo ventas a cuenta corriente) queda visible para todos.
 * El dueño, los administradores y las llamadas sin usuario no se acotan.
 *
 * No duplica la regla de Tesorería: se apoya en `CajaVisibilidadHelper::ids_visibles_en_tesoreria`.
 */
class ResumenCajaVisibilidadHelper
{
    /** 404: el resumen no existe en la cuenta del dueño (inexistente o de otro comercio). */
    const MENSAJE_RESUMEN_INEXISTENTE = 'El resumen de caja no existe en tu cuenta. Actualizá la pantalla.';

    /** 403: el empleado no ve alguna de las cajas del resumen. */
    const MENSAJE_RESUMEN_NO_VISIBLE = 'No tenés permiso para ver este resumen de caja: incluye cajas que no ves en Tesorería. Pedile al dueño que te agregue en «Quiénes la ven en Tesorería» de esas cajas.';

    /**
     * Acota una query de `ResumenCaja` a los resúmenes cuyas cajas el actor ve todas.
     *
     * @param \Illuminate\Database\Eloquent\Builder $query Query sobre `ResumenCaja`.
     * @param int $owner_id Id del dueño de la cuenta.
     * @param \App\Models\User|null $auth_user Actor autenticado.
     * @return \Illuminate\Database\Eloquent\Builder La misma query, acotada si hizo falta.
     */
    public static function acotar_resumenes_a_tesoreria($query, $owner_id, $auth_user)
    {
        // null = dueño, administrador o sin usuario: no se acota.
        $visibles = CajaVisibilidadHelper::ids_visibles_en_tesoreria($owner_id, $auth_user);

        if (is_null($visibles)) {
            return $query;
        }

        // Sin ninguna caja visible: sólo los resúmenes que no tienen cajas.
        if (count($visibles) === 0) {
            return $query->whereDoesntHave('cajas');
        }

        // Se oculta todo resumen que tenga alguna caja fuera de la lista visible.
        return $query->whereDoesntHave('cajas', function ($sub) use ($visibles) {
            $sub->whereNotIn('cajas.id', $visibles);
        });
    }

    /**
     * Resuelve un resumen por id respetando cuenta y visibilidad.
     *
     * @param int|string $resumen_id Id del resumen de la ruta.
     * @param int $owner_id Id del dueño de la cuenta.
     * @param \App\Models\User|null $auth_user Actor autenticado.
     * @return array [$resumen, null] si puede seguir, o [null, JsonResponse] con el 404 (no es del dueño)
     *     o el 403 (el empleado no ve alguna de sus cajas).
     */
    public static function rechazo_de_resumen_por_id($resumen_id, $owner_id, $auth_user)
    {
        $resumen = ResumenCaja::where('id', (int) $resumen_id)->where('user_id', $owner_id)->first();

        if (is_null($resumen)) {
            return [null, response()->json(['message' => self::MENSAJE_RESUMEN_INEXISTENTE], 404)];
        }

        $visibles = CajaVisibilidadHelper::ids_visibles_en_tesoreria($owner_id, $auth_user);

        if (!is_null($visibles)) {
            // Cajas del resumen que no están en la lista de las que el actor ve.
            $ocultas = $resumen->cajas()->whereNotIn('cajas.id', $visibles)->count();

            if ($ocultas > 0) {
                return [null, response()->json(['message' => self::MENSAJE_RESUMEN_NO_VISIBLE], 403)];
            }
        }

        return [$resumen, null];
    }
}
