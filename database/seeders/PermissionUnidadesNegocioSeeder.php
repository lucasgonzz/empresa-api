<?php

namespace Database\Seeders;

use App\Models\PermissionEmpresa;
use Illuminate\Database\Seeder;

/**
 * Registra los permisos de empleado `unidades_negocio.index` y `unidades_negocio.editar` en bases de produccion que ya
 * existen (mision unidades-de-negocio, c1). El primero abre el tablero y el listado de unidades; el segundo deja crear,
 * editar y borrar unidades y asignar sucursales, cajas y puntos de venta.
 *
 * Existe ademas de las entradas en `PermisosCatalogoHelper` (que usa `PermissionSeeder` en bases nuevas) porque usa
 * `firstOrCreate` y se corre suelto sin duplicar filas: `php artisan db:seed --class=PermissionUnidadesNegocioSeeder`.
 */
class PermissionUnidadesNegocioSeeder extends Seeder
{
    /**
     * Crea los permisos si faltan.
     *
     * @return void
     */
    public function run()
    {
        PermissionEmpresa::firstOrCreate(
            ['slug' => 'unidades_negocio.index'],
            ['name' => 'Entrar a Unidades de negocio (tablero y unidades)', 'model_name' => 'Unidades de negocio']
        );

        PermissionEmpresa::firstOrCreate(
            ['slug' => 'unidades_negocio.editar'],
            ['name' => 'Unidades de negocio: crear, editar y borrar unidades y asignar sucursales, cajas y puntos de venta', 'model_name' => 'Unidades de negocio']
        );
    }
}
