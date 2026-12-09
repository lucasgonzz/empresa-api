<?php

namespace Database\Seeders;

use App\Models\PermissionEmpresa;
use Illuminate\Database\Seeder;

/**
 * Registra el permiso de empleado `centros_de_costo.index` en bases de produccion que ya existen (mision
 * centros-de-costo, d1): administrar los centros y ver los informes. Usa `firstOrCreate`:
 * `php artisan db:seed --class=PermissionCentrosDeCostoSeeder`. No va en `DatabaseSeeder`.
 */
class PermissionCentrosDeCostoSeeder extends Seeder
{
    /**
     * Crea el permiso si falta.
     *
     * @return void
     */
    public function run()
    {
        PermissionEmpresa::firstOrCreate(
            ['slug' => 'centros_de_costo.index'],
            [
                'name'       => 'Centros de costo: administrar los centros y ver los informes',
                'model_name' => 'Contabilidad',
            ]
        );
    }
}
