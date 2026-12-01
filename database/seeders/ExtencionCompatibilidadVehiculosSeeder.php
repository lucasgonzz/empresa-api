<?php

namespace Database\Seeders;

use App\Http\Controllers\Helpers\VehicleCompatibilityHelper;
use App\Models\ExtencionEmpresa;
use Illuminate\Database\Seeder;

/** Actualiza el catálogo de extensiones de una instalación sin asignarlas a usuarios. */
class ExtencionCompatibilidadVehiculosSeeder extends Seeder
{
    const NAME = 'Compatibilidad de vehículos';
    const DESCRIPTION = 'Permite cargar compatibilidades por marca, modelo y rango de años en la ficha del artículo o por Excel. La tienda permite elegir un vehículo y filtrar los repuestos compatibles.';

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
