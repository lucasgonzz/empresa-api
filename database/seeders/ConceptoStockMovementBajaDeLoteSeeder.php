<?php

namespace Database\Seeders;

use Carbon\Carbon;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * Agrega el concepto de movimiento de stock "Baja de lote" a bases de produccion existentes
 * (mision lotes-formulas-remitos, a1). Lo usa `BajaDeLoteHelper` para el movimiento que saca de
 * un lote vencido o descartado todo su saldo, y la trazabilidad lo muestra como "baja".
 *
 * En bases nuevas ya lo crea `ConceptoStockMovementSeeder`; este standalone es la otra mitad
 * obligatoria. Idempotente y por NOMBRE (los ids varian entre instalaciones):
 * `php artisan db:seed --class=ConceptoStockMovementBajaDeLoteSeeder`.
 */
class ConceptoStockMovementBajaDeLoteSeeder extends Seeder
{
    /**
     * Inserta el concepto solo si todavia no existe.
     *
     * @return void
     */
    public function run()
    {
        /** Nombre exacto que busca BajaDeLoteHelper. */
        $nombre = 'Baja de lote';

        $ya_existe = DB::table('concepto_stock_movements')->where('name', $nombre)->exists();

        if ($ya_existe) {
            return;
        }

        $now = Carbon::now();

        DB::table('concepto_stock_movements')->insert([
            'name'       => $nombre,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }
}
