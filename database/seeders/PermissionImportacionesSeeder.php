<?php

namespace Database\Seeders;

use App\Models\PermissionEmpresa;
use Illuminate\Database\Seeder;

/**
 * Registra los permisos de empleado `importaciones.index` e `importaciones.editar` en bases de produccion que ya
 * existen (mision importaciones-despachos, d3). El primero deja ver los despachos y su vista previa; el segundo, cargar,
 * editar, liquidar, deshacer y borrar.
 *
 * Existe ademas de las entradas en `PermisosCatalogoHelper` (que usa `PermissionSeeder` en bases nuevas) porque usa
 * `firstOrCreate` y se corre suelto sin duplicar filas: `php artisan db:seed --class=PermissionImportacionesSeeder`.
 */
class PermissionImportacionesSeeder extends Seeder
{
    /**
     * Crea los permisos si faltan.
     *
     * @return void
     */
    public function run()
    {
        PermissionEmpresa::firstOrCreate(
            ['slug' => 'importaciones.index'],
            ['name' => 'Entrar a Importaciones (despachos y vista previa)', 'model_name' => 'Importaciones']
        );

        PermissionEmpresa::firstOrCreate(
            ['slug' => 'importaciones.editar'],
            ['name' => 'Importaciones: cargar, editar, liquidar y borrar despachos', 'model_name' => 'Importaciones']
        );
    }
}
