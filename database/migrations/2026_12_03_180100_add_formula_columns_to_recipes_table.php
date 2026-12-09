<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Formulas y produccion (mision formulas-produccion-lotes, sub-bloque a2a).
 *
 * Suma a `recipes` los datos de rendimiento de una formula:
 *  - `yield_amount`: cuantas unidades del producto rinde una tanda (default 1).
 *  - `waste_percentage`: merma de la tanda, en porcentaje (default 0).
 *  - `fixed_cost_percentage`: costos fijos que se suman a los materiales, en porcentaje (default 0).
 *
 * Produccion V1 y V2 ignoran estas columnas. Idempotente, sin foreign keys.
 */
class AddFormulaColumnsToRecipesTable extends Migration
{
    /**
     * Agrega las columnas si todavia no existen.
     *
     * @return void
     */
    public function up()
    {
        if (!Schema::hasColumn('recipes', 'yield_amount')) {
            Schema::table('recipes', function (Blueprint $table) {
                // Unidades del producto que rinde una tanda.
                $table->decimal('yield_amount', 18, 4)->default(1);
            });
        }

        if (!Schema::hasColumn('recipes', 'waste_percentage')) {
            Schema::table('recipes', function (Blueprint $table) {
                // Merma de la tanda (%).
                $table->decimal('waste_percentage', 8, 4)->default(0);
            });
        }

        if (!Schema::hasColumn('recipes', 'fixed_cost_percentage')) {
            Schema::table('recipes', function (Blueprint $table) {
                // Costos fijos sobre los materiales (%).
                $table->decimal('fixed_cost_percentage', 8, 4)->default(0);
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
        foreach (['yield_amount', 'waste_percentage', 'fixed_cost_percentage'] as $columna) {
            if (Schema::hasColumn('recipes', $columna)) {
                Schema::table('recipes', function (Blueprint $table) use ($columna) {
                    $table->dropColumn($columna);
                });
            }
        }
    }
}
