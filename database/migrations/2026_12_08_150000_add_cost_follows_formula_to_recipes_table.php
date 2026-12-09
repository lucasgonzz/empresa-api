<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Produccion desde pedidos (mision produccion-desde-pedidos, a2b).
 *
 * Suma a `recipes` dos opciones de la formula:
 *  - `cost_follows_formula`: si vale 1, el costo del producto se actualiza solo cuando cambia el
 *    costo de un insumo (default 0: nadie cambia sin pedirlo).
 *  - `min_margin_percentage`: margen minimo esperado contra el precio de venta (null = sin minimo).
 *
 * Idempotente (cada columna se agrega solo si falta), sin foreign keys.
 */
class AddCostFollowsFormulaToRecipesTable extends Migration
{
    /**
     * Agrega las columnas si todavia no existen.
     *
     * @return void
     */
    public function up()
    {
        if (!Schema::hasColumn('recipes', 'cost_follows_formula')) {
            Schema::table('recipes', function (Blueprint $table) {
                // 1 = el costo del producto sigue al costo de la formula.
                $table->tinyInteger('cost_follows_formula')->default(0);
            });
        }

        if (!Schema::hasColumn('recipes', 'min_margin_percentage')) {
            Schema::table('recipes', function (Blueprint $table) {
                // Margen minimo (%) sobre el precio de venta neto.
                $table->decimal('min_margin_percentage', 8, 4)->nullable();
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
        foreach (['cost_follows_formula', 'min_margin_percentage'] as $columna) {
            if (Schema::hasColumn('recipes', $columna)) {
                Schema::table('recipes', function (Blueprint $table) use ($columna) {
                    $table->dropColumn($columna);
                });
            }
        }
    }
}
