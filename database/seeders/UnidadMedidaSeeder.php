<?php

namespace Database\Seeders;

use App\Models\UnidadMedida;
use Illuminate\Database\Seeder;

class UnidadMedidaSeeder extends Seeder
{
    /**
     * Run the database seeds. Cada unidad sembrada trae su magnitud y factor base (mision
     * formulas-produccion-lotes): Rollo y Par no se pueden convertir, quedan sin magnitud.
     *
     * @return void
     */
    public function run()
    {
        $models = [
            [
                'name'  => 'Unidad',
                'magnitude'   => 'unit',
                'base_factor' => 1,
            ],
            [
                'name'  => 'Gramo',
                'magnitude'   => 'mass',
                'base_factor' => 1,
            ],
            [
                'name'  => 'Kilo',
                'magnitude'   => 'mass',
                'base_factor' => 1000,
            ],
            [
                'name'  => 'Litro',
                'magnitude'   => 'volume',
                'base_factor' => 1000,
            ],
            [
                'name'  => 'Centimetro',
                'magnitude'   => 'length',
                'base_factor' => 1,
            ],
            [
                'name'  => 'Metro',
                'magnitude'   => 'length',
                'base_factor' => 100,
            ],
            [
                'name'  => 'Rollo',
            ],
            [
                'name'  => 'Par',
            ],
        ];

        foreach ($models as $model) {
            UnidadMedida::create($model);
        }
    }
}
