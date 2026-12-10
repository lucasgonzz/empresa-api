<?php

namespace App\Observers;

use App\Http\Controllers\Helpers\sale\SaleDeletionReasonHelper;
use App\Models\User;

/**
 * Siembra los motivos de eliminación de ventas por defecto al crear un dueño nuevo (UserSetup, DemoSetup,
 * prueba gratuita), venga del camino que venga.
 */
class UserSaleDeletionReasonObserver
{
    /**
     * Tras crear un usuario dueño (owner_id null) le crea los tres motivos por defecto. Los empleados no
     * reciben motivos propios: usan los del dueño.
     *
     * @param \App\Models\User $user
     * @return void
     */
    public function created(User $user)
    {
        if (!is_null($user->owner_id)) {
            return;
        }

        SaleDeletionReasonHelper::sembrar_motivos_por_defecto($user->id);
    }
}
