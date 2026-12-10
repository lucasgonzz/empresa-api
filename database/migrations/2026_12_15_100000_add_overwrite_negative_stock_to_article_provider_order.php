<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

class AddOverwriteNegativeStockToArticleProviderOrder extends Migration
{
    /**
     * Misión stock-compras-y-reset-filtrados: casilla por renglón «Sobrescribir stock de los negativos».
     * Si está en 1 y el artículo tenía stock negativo al recibir la compra, el stock queda en la cantidad
     * recibida (en vez de sumarse al negativo). Default false: una compra sin tildar se comporta igual que
     * siempre. Sin clave foránea y con guarda hasColumn.
     *
     * @return void
     */
    public function up()
    {
        if (!Schema::hasColumn('article_provider_order', 'overwrite_negative_stock')) {
            Schema::table('article_provider_order', function (Blueprint $table) {
                $table->boolean('overwrite_negative_stock')->default(false);
            });
        }
    }

    /**
     * Quita la casilla.
     *
     * @return void
     */
    public function down()
    {
        if (Schema::hasColumn('article_provider_order', 'overwrite_negative_stock')) {
            Schema::table('article_provider_order', function (Blueprint $table) {
                $table->dropColumn('overwrite_negative_stock');
            });
        }
    }
}
