<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Formulas y produccion (mision formulas-produccion-lotes, sub-bloque a2a).
 *
 * Suma a `unidad_medidas` dos columnas invisibles para la interfaz que permiten convertir entre
 * unidades de la misma magnitud (gramos <-> kilos, mililitros <-> litros):
 *  - `magnitude`: 'mass', 'volume', 'length' o 'unit' (null = no se puede convertir).
 *  - `base_factor`: cuantas unidades base (g, ml, cm, unidad) tiene esta unidad (Kilo = 1000).
 *
 * Es un catalogo global sin user_id y la tienda no lo lee. Las llena el seeder
 * `UnidadMedidaMagnitudesSeeder`. No se agregan filas. Idempotente, sin foreign keys.
 */
class AddMagnitudeToUnidadMedidasTable extends Migration
{
    /**
     * Agrega las columnas si todavia no existen.
     *
     * @return void
     */
    public function up()
    {
        if (!Schema::hasColumn('unidad_medidas', 'magnitude')) {
            Schema::table('unidad_medidas', function (Blueprint $table) {
                // Magnitud fisica de la unidad (null = sin conversion posible).
                $table->string('magnitude', 20)->nullable();
            });
        }

        if (!Schema::hasColumn('unidad_medidas', 'base_factor')) {
            Schema::table('unidad_medidas', function (Blueprint $table) {
                // Cuantas unidades base de su magnitud equivale una unidad de esta fila.
                $table->decimal('base_factor', 18, 6)->nullable();
            });
        }
    }

    /**
     * Retira las columnas que agrego up().
     *
     * @return void
     */
    public function down()
    {
        foreach (['magnitude', 'base_factor'] as $columna) {
            if (Schema::hasColumn('unidad_medidas', $columna)) {
                Schema::table('unidad_medidas', function (Blueprint $table) use ($columna) {
                    $table->dropColumn($columna);
                });
            }
        }
    }
}
