<?php

namespace Database\Seeders;

use App\Http\Controllers\Helpers\VehicleCompatibilityHelper;
use App\Models\ExtencionEmpresa;
use Illuminate\Database\Seeder;

/**
 * Standalone e idempotente: deja la extensión de vehículos con el nombre «Autopartes» y desambigua la
 * extensión vieja `autopartes` (campos técnicos). No asigna nada a ningún comercio ni cambia ninguna slug.
 * Producción: `php artisan db:seed --class=ExtencionAutopartesSeeder --force`.
 */
class ExtencionAutopartesSeeder extends Seeder
{
    /** Nombre visible de la extensión (slug `compatibilidad_vehiculos`). */
    const NAME = 'Autopartes';

    /** Nombre nuevo de la extensión vieja de campos técnicos (slug `autopartes`). */
    const TECHNICAL_FIELDS_NAME = 'Autopartes: campos técnicos';

    /** Descripción de la extensión. */
    const DESCRIPTION = 'Pensada para repuestos y autopartes. Permite cargar en cada artículo los vehículos compatibles por marca, modelo, versión o motor (opcional) y rango de años, en la ficha o por Excel. Las equivalencias se arman con números de pieza (códigos de referencia): dos artículos con el mismo número son equivalentes, se ven en la ficha con su marca, precio y stock, y se pueden cargar por Excel (agregar o reemplazar) o vincular a mano. Buscando un número de pieza en el Listado o en Vender aparecen todas las marcas que lo tienen. Un artículo sin vehículos propios toma los de sus equivalentes (se apaga en Configuración, sólo el dueño). En ABM, Autopartes, se unifican marcas, modelos y versiones repetidas y se ve el reporte de los vehículos que cargan los compradores de la tienda. La tienda permite elegir un vehículo y filtrar los repuestos compatibles.';

    /**
     * Registra o actualiza las dos extensiones, sólo en el catálogo.
     *
     * @return void
     */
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

        // La extensión vieja sólo cambia de nombre (si existe en esta instalación).
        ExtencionEmpresa::where('slug', 'autopartes')->update(['name' => self::TECHNICAL_FIELDS_NAME]);
    }
}
