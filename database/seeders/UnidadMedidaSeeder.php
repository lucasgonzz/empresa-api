<?php

namespace Database\Seeders;

use App\Http\Controllers\Helpers\UnidadMedidaHelper;
use Illuminate\Database\Seeder;

class UnidadMedidaSeeder extends Seeder
{
    /**
     * Siembra las unidades del sistema que falten, cada una con su magnitude y su factor base. El
     * catalogo vive en UnidadMedidaHelper. Idempotente: en una base vacia respeta los ids 1 a 8 de
     * las historicas y correrlo de nuevo no duplica nada.
     *
     * @return void
     */
    public function run()
    {
        UnidadMedidaHelper::sembrar_faltantes();
    }
}
