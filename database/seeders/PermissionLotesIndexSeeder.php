<?php

namespace Database\Seeders;

use App\Models\PermissionEmpresa;
use Illuminate\Database\Seeder;

/**
 * Registra el permiso de empleado `lotes.index` ("Ver lotes y vencimientos") en bases de
 * produccion que ya existen (mision lotes-formulas-remitos, a1). Lo gatea el item de menu
 * "Lotes y vencimientos" de empresa-spa.
 *
 * Existe ademas de la entrada en `PermisosCatalogoHelper` (que usa `PermissionSeeder` en bases
 * nuevas) porque este usa `firstOrCreate` y se corre suelto sin duplicar filas:
 * `php artisan db:seed --class=PermissionLotesIndexSeeder`. Por eso NO va registrado en
 * `DatabaseSeeder` (mismo criterio que `PermissionProduccionIndexSeeder`).
 */
class PermissionLotesIndexSeeder extends Seeder
{
    /**
     * Crea el permiso si falta.
     *
     * @return void
     */
    public function run()
    {
        PermissionEmpresa::firstOrCreate(
            ['slug' => 'lotes.index'],
            [
                'name'       => 'Ver lotes y vencimientos',
                'model_name' => 'Stock y depósitos',
            ]
        );
    }
}
