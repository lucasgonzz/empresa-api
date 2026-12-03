<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Lotes y vencimientos (mision lotes-formulas-remitos, a1): el renglon de compra puede traer el
 * codigo del lote y su vencimiento. Ambas columnas son opcionales (null): una compra sin lote se
 * guarda igual que hoy.
 */
class AddLotColumnsToArticleProviderOrderTable extends Migration
{
    /**
     * Agrega las columnas si todavia no existen (idempotente).
     *
     * @return void
     */
    public function up()
    {
        if (!Schema::hasColumn('article_provider_order', 'lot_code')) {
            Schema::table('article_provider_order', function (Blueprint $table) {
                $table->string('lot_code', 60)->nullable();
            });
        }

        if (!Schema::hasColumn('article_provider_order', 'lot_expiration_date')) {
            Schema::table('article_provider_order', function (Blueprint $table) {
                $table->date('lot_expiration_date')->nullable();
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
        foreach (['lot_code', 'lot_expiration_date'] as $columna) {
            if (Schema::hasColumn('article_provider_order', $columna)) {
                Schema::table('article_provider_order', function (Blueprint $table) use ($columna) {
                    $table->dropColumn($columna);
                });
            }
        }
    }
}
