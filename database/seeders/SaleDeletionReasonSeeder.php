<?php

namespace Database\Seeders;

use App\Http\Controllers\Helpers\sale\SaleDeletionReasonHelper;
use App\Models\User;
use Illuminate\Database\Seeder;

/**
 * Carga los tres motivos de eliminación de ventas por defecto a los negocios que ya existen (los nuevos los
 * recibe el observer de User). Sólo dueños (owner_id null); los empleados usan los del dueño.
 *
 * Idempotente: se puede correr todas las veces que haga falta y no resucita un motivo que el dueño borró.
 * Uso en una base existente: php artisan db:seed --class=SaleDeletionReasonSeeder --force
 */
class SaleDeletionReasonSeeder extends Seeder
{
    /**
     * Recorre los dueños de a 200 y les siembra los motivos.
     *
     * @return void
     */
    public function run()
    {
        User::query()
            ->whereNull('owner_id')
            ->select('id')
            ->orderBy('id')
            ->chunkById(200, function ($users) {
                foreach ($users as $user) {
                    SaleDeletionReasonHelper::sembrar_motivos_por_defecto($user->id);
                }
            });
    }
}
