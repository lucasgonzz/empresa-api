<?php

namespace Database\Seeders;

use App\Http\Controllers\Helpers\UnidadMedidaHelper;
use Illuminate\Database\Seeder;

/**
 * Para bases de produccion existentes (mision unidades-medida-familias): primero completa la familia
 * de las unidades que ya estan cargadas y despues agrega las del sistema que falten. Idempotente.
 *
 * Correr con: `php artisan db:seed --class=UnidadMedidaFamiliasSeeder --force`.
 */
class UnidadMedidaFamiliasSeeder extends Seeder
{
    /**
     * @return void
     */
    public function run()
    {
        $this->call(UnidadMedidaMagnitudesSeeder::class);

        UnidadMedidaHelper::sembrar_faltantes();
    }
}
