<?php

namespace Database\Seeders;

use Carbon\Carbon;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * Agrega los conceptos de movimiento de stock de las transferencias entre unidades a bases de produccion existentes
 * (mision transferencias-entre-unidades, c2): 'Envio a otra unidad', 'Recepcion de otra unidad' y 'Devolucion de envio a
 * otra unidad'. En bases nuevas ya los crea `ConceptoStockMovementSeeder`; este standalone es la otra mitad obligatoria.
 * Idempotente y por NOMBRE (los ids varian entre instalaciones):
 * `php artisan db:seed --class=ConceptoStockMovementTransferenciasSeeder`.
 */
class ConceptoStockMovementTransferenciasSeeder extends Seeder
{
    /**
     * Inserta cada concepto solo si todavia no existe.
     *
     * @return void
     */
    public function run()
    {
        $nombres = ['Envio a otra unidad', 'Recepcion de otra unidad', 'Devolucion de envio a otra unidad'];

        foreach ($nombres as $nombre) {

            if (DB::table('concepto_stock_movements')->where('name', $nombre)->exists()) {
                continue;
            }

            $now = Carbon::now();

            DB::table('concepto_stock_movements')->insert([
                'name'       => $nombre,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }
    }
}
