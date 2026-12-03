<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

class AddUpdateCostExplicitToArticleProviderOrder extends Migration
{
    /**
     * Misión aviso-precio-compras: marca de que la persona decidió, renglón por renglón, si el costo de
     * la compra actualiza el artículo. La decisión en sí vive en la columna ya existente `update_cost`;
     * esta marca distingue "decidió que no" de las filas viejas, que tienen `update_cost` en 1 o null sin
     * que nadie lo haya decidido. Default false: nada cambia para quien no la usa. Con guarda hasColumn.
     *
     * @return void
     */
    public function up()
    {
        if (!Schema::hasColumn('article_provider_order', 'update_cost_explicit')) {
            Schema::table('article_provider_order', function (Blueprint $table) {
                $table->boolean('update_cost_explicit')->default(false);
            });
        }
    }

    /**
     * Quita la marca.
     *
     * @return void
     */
    public function down()
    {
        if (Schema::hasColumn('article_provider_order', 'update_cost_explicit')) {
            Schema::table('article_provider_order', function (Blueprint $table) {
                $table->dropColumn('update_cost_explicit');
            });
        }
    }
}
