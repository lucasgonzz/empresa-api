<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Lotes y vencimientos (mision lotes-formulas-remitos, sub-bloque a1).
 *
 * Suma dos columnas opcionales a `articles`:
 *  - `usa_lotes`: 1 si el articulo controla lotes y vencimientos (default 0: ningun articulo
 *    existente cambia). Es la guarda barata del motor de stock: sin esta marca no se ejecuta
 *    ninguna consulta de lotes.
 *  - `vida_util_dias`: dias de vida util del articulo (null = no definido). En a1 solo se guarda.
 *
 * Sin foreign keys; columnas nuevas con default o null (tienda-api comparte la base y no se entera).
 */
class AddLotesColumnsToArticlesTable extends Migration
{
    /**
     * Agrega las columnas si todavia no existen (idempotente).
     *
     * @return void
     */
    public function up()
    {
        if (!Schema::hasColumn('articles', 'usa_lotes')) {
            Schema::table('articles', function (Blueprint $table) {
                // 1 = el articulo lleva lotes y vencimientos.
                $table->tinyInteger('usa_lotes')->default(0);
            });
        }

        if (!Schema::hasColumn('articles', 'vida_util_dias')) {
            Schema::table('articles', function (Blueprint $table) {
                // Dias de vida util (lo usa a2 para calcular vencimientos de lo producido).
                $table->integer('vida_util_dias')->nullable();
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
        foreach (['usa_lotes', 'vida_util_dias'] as $columna) {
            if (Schema::hasColumn('articles', $columna)) {
                Schema::table('articles', function (Blueprint $table) use ($columna) {
                    $table->dropColumn($columna);
                });
            }
        }
    }
}
