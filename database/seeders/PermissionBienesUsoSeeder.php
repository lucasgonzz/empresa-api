<?php

namespace Database\Seeders;

use App\Models\PermissionEmpresa;
use Illuminate\Database\Seeder;

/**
 * Registra los permisos de empleado `bienes_uso.index` y `bienes_uso.editar` en bases de produccion que ya
 * existen (mision bienes-de-uso, d2). El primero abre el listado y las amortizaciones; el segundo deja cargar,
 * editar, dar de baja y amortizar.
 *
 * Existe ademas de las entradas en `PermisosCatalogoHelper` (que usa `PermissionSeeder` en bases nuevas)
 * porque usa `firstOrCreate` y se corre suelto sin duplicar filas:
 * `php artisan db:seed --class=PermissionBienesUsoSeeder`.
 */
class PermissionBienesUsoSeeder extends Seeder
{
    /**
     * Crea los permisos si faltan.
     *
     * @return void
     */
    public function run()
    {
        PermissionEmpresa::firstOrCreate(
            ['slug' => 'bienes_uso.index'],
            ['name' => 'Entrar a Bienes de uso (listado y amortizaciones)', 'model_name' => 'Bienes de uso']
        );

        PermissionEmpresa::firstOrCreate(
            ['slug' => 'bienes_uso.editar'],
            ['name' => 'Bienes de uso: cargar, editar, dar de baja y amortizar', 'model_name' => 'Bienes de uso']
        );
    }
}
