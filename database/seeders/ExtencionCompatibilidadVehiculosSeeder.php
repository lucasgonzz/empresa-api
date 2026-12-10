<?php

namespace Database\Seeders;

use App\Http\Controllers\Helpers\VehicleCompatibilityHelper;
use App\Models\ExtencionEmpresa;
use Illuminate\Database\Seeder;

/** Actualiza el catálogo de extensiones de una instalación sin asignarlas a usuarios. */
class ExtencionCompatibilidadVehiculosSeeder extends Seeder
{
    /** Toman nombre y descripción de ExtencionAutopartesSeeder: una versión vieja que lo liste deja el nombre nuevo. */
    const NAME = ExtencionAutopartesSeeder::NAME;
    const DESCRIPTION = ExtencionAutopartesSeeder::DESCRIPTION;

    /** Registra o actualiza sólo esta extensión en instalaciones existentes. */
    public function run(): void
    {
        $extension = ExtencionEmpresa::where('slug', VehicleCompatibilityHelper::EXTENSION)->first()
            ?? new ExtencionEmpresa();
        $extension->slug = VehicleCompatibilityHelper::EXTENSION;
        $extension->name = self::NAME;
        $extension->description = self::DESCRIPTION;
        $extension->modulo = 'Artículos y Tienda Online';
        $extension->en_desuso = false;
        $extension->save();
    }
}
