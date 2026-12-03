<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Formulas y produccion (mision formulas-produccion-lotes, sub-bloque a2a).
 *
 * Suma al pivot `article_recipe_route` lo que escribio el usuario en la formula:
 *  - `formula_amount`: cantidad del insumo por tanda, en la unidad de la formula.
 *  - `formula_unit`: unidad de la formula ('mg', 'g', 'kg', 'ml', 'cc', 'l', 'cm', 'm', 'same').
 *
 * La columna `amount` (que lee Produccion V2) sigue existiendo y se deriva de estas dos. Ambas
 * columnas son opcionales: una ruta de V2 las deja en null. Idempotente, sin foreign keys.
 */
class AddFormulaColumnsToArticleRecipeRouteTable extends Migration
{
    /**
     * Agrega las columnas si todavia no existen.
     *
     * @return void
     */
    public function up()
    {
        if (!Schema::hasColumn('article_recipe_route', 'formula_amount')) {
            Schema::table('article_recipe_route', function (Blueprint $table) {
                // Cantidad por tanda en la unidad de la formula.
                $table->decimal('formula_amount', 18, 4)->nullable();
            });
        }

        if (!Schema::hasColumn('article_recipe_route', 'formula_unit')) {
            Schema::table('article_recipe_route', function (Blueprint $table) {
                // Unidad en la que se escribio la cantidad.
                $table->string('formula_unit', 10)->nullable();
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
        foreach (['formula_amount', 'formula_unit'] as $columna) {
            if (Schema::hasColumn('article_recipe_route', $columna)) {
                Schema::table('article_recipe_route', function (Blueprint $table) use ($columna) {
                    $table->dropColumn($columna);
                });
            }
        }
    }
}
