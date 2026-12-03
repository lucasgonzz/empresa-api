<?php

namespace Database\Seeders;

use App\Models\PermissionEmpresa;
use Illuminate\Database\Seeder;

/**
 * Registra el permiso de empleado `remitos.muestras` ("Emitir remitos de muestra") en bases de
 * produccion que ya existen (mision remitos-entregas, a3a). Lo chequea `DeliveryNoteController::store`
 * al emitir una muestra: el dueño y el acceso de administrador pueden siempre.
 *
 * Existe ademas de la entrada en `PermisosCatalogoHelper` (que usa `PermissionSeeder` en bases
 * nuevas) porque este usa `firstOrCreate` y se corre suelto sin duplicar filas:
 * `php artisan db:seed --class=PermissionRemitosMuestrasSeeder`. Por eso NO va registrado en
 * `DatabaseSeeder` (mismo criterio que `PermissionLotesIndexSeeder`).
 */
class PermissionRemitosMuestrasSeeder extends Seeder
{
    /**
     * Crea el permiso si falta.
     *
     * @return void
     */
    public function run()
    {
        PermissionEmpresa::firstOrCreate(
            ['slug' => 'remitos.muestras'],
            [
                'name'       => 'Emitir remitos de muestra',
                'model_name' => 'Ventas',
            ]
        );
    }
}
