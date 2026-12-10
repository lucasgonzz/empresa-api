<?php

namespace Database\Seeders;

use Carbon\Carbon;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * Agrega el concepto de movimiento de stock "Reemplazo de stock negativo" a bases de produccion
 * existentes (mision stock-compras-y-reset-filtrados). Lo usa `NegativeStockReplacementHelper` para
 * el movimiento que lleva el stock negativo de un articulo a la cantidad recibida cuando la compra
 * tiene tildada la casilla «Sobrescribir stock de los negativos», y para el que lo deshace.
 *
 * En bases nuevas ya lo crea `ConceptoStockMovementSeeder`; este standalone es la otra mitad
 * obligatoria. Idempotente y por NOMBRE (los ids varian entre instalaciones):
 * `php artisan db:seed --class=ConceptoStockMovementReemplazoNegativoSeeder`.
 * Sin el concepto, la casilla no reemplaza: la compra suma normal y deja un warning en el log.
 */
class ConceptoStockMovementReemplazoNegativoSeeder extends Seeder
{
    /**
     * Inserta el concepto solo si todavia no existe.
     *
     * @return void
     */
    public function run()
    {
        /** Nombre exacto que busca NegativeStockReplacementHelper. */
        $nombre = 'Reemplazo de stock negativo';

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
