<?php

namespace Database\Seeders;

use Carbon\Carbon;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * Agrega a bases de produccion existentes los tres conceptos de movimiento de stock de los remitos
 * (mision remitos-entregas, a3a): 'Remito' (la mercaderia que sale con un remito de una venta),
 * 'Remito de muestra' (sale sin venta) y 'Anulacion de remito' (vuelve al anular). Los escribe
 * `DeliveryNoteHelper` y la trazabilidad de lotes los reconoce por nombre.
 *
 * En bases nuevas ya los crea `ConceptoStockMovementSeeder`; este standalone es la otra mitad
 * obligatoria. Idempotente y por NOMBRE (los ids varian entre instalaciones):
 * `php artisan db:seed --class=ConceptoStockMovementRemitosSeeder`.
 */
class ConceptoStockMovementRemitosSeeder extends Seeder
{
    /** Nombres exactos que busca el motor de stock. */
    const NOMBRES = ['Remito', 'Remito de muestra', 'Anulacion de remito'];

    /**
     * Inserta cada concepto solo si todavia no existe.
     *
     * @return void
     */
    public function run()
    {
        $now = Carbon::now();

        foreach (self::NOMBRES as $nombre) {

            if (DB::table('concepto_stock_movements')->where('name', $nombre)->exists()) {
                continue;
            }

            DB::table('concepto_stock_movements')->insert([
                'name'       => $nombre,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }
    }
}
