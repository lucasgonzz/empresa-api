<?php

namespace Database\Seeders;

use App\Models\PermissionEmpresa;
use Illuminate\Database\Seeder;

/**
 * Registra los permisos de empleado `contabilidad.index` y `contabilidad.editar` en bases de
 * produccion que ya existen (mision contabilidad-nucleo, b1). El primero gatea el item de menu
 * "Contabilidad" y la lectura de los libros; el segundo, los asientos manuales, el plan de cuentas
 * y el cierre de periodo.
 *
 * Existe ademas de las entradas en `PermisosCatalogoHelper` (que usa `PermissionSeeder` en bases
 * nuevas) porque este usa `firstOrCreate` y se corre suelto sin duplicar filas:
 * `php artisan db:seed --class=PermissionContabilidadSeeder`. Por eso NO va registrado en
 * `DatabaseSeeder` (mismo criterio que `PermissionLotesIndexSeeder`).
 */
class PermissionContabilidadSeeder extends Seeder
{
    /**
     * Crea los permisos si faltan.
     *
     * @return void
     */
    public function run()
    {
        PermissionEmpresa::firstOrCreate(
            ['slug' => 'contabilidad.index'],
            [
                'name'       => 'Entrar a Contabilidad (libro diario, mayor, sumas y saldos)',
                'model_name' => 'Contabilidad',
            ]
        );

        PermissionEmpresa::firstOrCreate(
            ['slug' => 'contabilidad.editar'],
            [
                'name'       => 'Contabilidad: cargar asientos, editar el plan de cuentas y cerrar períodos',
                'model_name' => 'Contabilidad',
            ]
        );
    }
}
