<?php

namespace App\Http\Controllers\Helpers\providerOrder;

use App\Models\User;

/**
 * Preferencia del negocio `users.provider_order_total_from_afip_tickets_default`: con qué valor
 * arranca «Total de las facturas» en una compra nueva (misión total-facturas-por-defecto).
 */
class TotalFromAfipTicketsDefaultHelper
{
    /** La preferencia estaba apagada y quedó prendida. */
    const ENABLED = 'enabled';

    /** Ya estaba prendida: no se escribió nada. */
    const ALREADY_ENABLED = 'already_enabled';

    /** No existe un usuario con ese id. */
    const NOT_FOUND = 'not_found';

    /** El id es de un empleado: la preferencia vive sólo en la fila del dueño. */
    const NOT_OWNER = 'not_owner';

    /**
     * Prende la preferencia a un dueño. Escribe sólo esa fila de `users` y no toca ninguna compra
     * ya guardada.
     *
     * A un empleado no se le escribe ni se resuelve su dueño: quien corre el comando tiene que
     * decir de qué negocio habla.
     *
     * @param  int  $user_id Id del dueño.
     * @return string Una de las constantes de esta clase.
     */
    public static function enable_for_owner($user_id)
    {
        /** @var \App\Models\User|null $user */
        $user = User::find($user_id);

        if (is_null($user)) {
            return self::NOT_FOUND;
        }

        if (!is_null($user->owner_id)) {
            return self::NOT_OWNER;
        }

        if ($user->provider_order_total_from_afip_tickets_default) {
            return self::ALREADY_ENABLED;
        }

        $user->provider_order_total_from_afip_tickets_default = true;
        $user->save();

        return self::ENABLED;
    }
}
