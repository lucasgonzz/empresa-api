<?php

namespace Database\Seeders;

use App\Http\Controllers\Helpers\client\AjustesDeVentaDelClienteHelper;
use App\Models\ExtencionEmpresa;
use Illuminate\Database\Seeder;

class ExtencionDescuentosRecargosPorClienteSeeder extends Seeder
{
    /** Registra la extensión en bases nuevas y existentes. La habilitación se hace por comercio. */
    public function run(): void
    {
        // El configurador agrupa las extensiones por módulo.
        $extension = ExtencionEmpresa::where('slug', AjustesDeVentaDelClienteHelper::EXTENSION)->first()
            ?? new ExtencionEmpresa();
        $extension->slug = AjustesDeVentaDelClienteHelper::EXTENSION;
        $extension->name = 'Descuentos y recargos por cliente';
        $extension->description = 'Vincula descuentos y recargos de venta a los clientes y los aplica en Vender y en la tienda online.';
        $extension->modulo = 'Ventas';
        $extension->save();
    }
}
