<?php

namespace Database\Seeders;

use App\Http\Controllers\Helpers\PermisosCatalogoHelper;
use Illuminate\Database\Seeder;

/**
 * Misión soporte-t241-m78: agrega el permiso «Ver sólo los clientes asignados»
 * (`client.index.only_assigned`) para las bases de datos existentes.
 *
 * Es prohibitivo: sólo crea/completa el catálogo de permisos (tabla global `permission_empresas`, no hay
 * owners que iterar) y no se lo asigna a ningún empleado. Repetirlo conserva todos los ids y pivots.
 * Las bases nuevas reciben la misma definición por PermissionSeeder, llamado desde DatabaseSeeder,
 * UserSetupHelper y DemoSetupHelper.
 *
 * php artisan db:seed --class=PermissionClientIndexOnlyAssignedSeeder
 */
class PermissionClientIndexOnlyAssignedSeeder extends Seeder
{
    /** Slug del permiso nuevo. */
    const SLUG = 'client.index.only_assigned';

    /**
     * Crea el permiso nuevo (y completa el resto del catálogo, de forma idempotente).
     *
     * @return void
     */
    public function run()
    {
        PermisosCatalogoHelper::aplicar();
    }
}
