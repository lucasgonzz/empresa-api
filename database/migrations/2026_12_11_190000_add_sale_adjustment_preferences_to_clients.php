<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

class AddSaleAdjustmentPreferencesToClients extends Migration
{
    /** Agrega las preferencias de Vender con los valores usados hasta ahora. */
    public function up()
    {
        Schema::table('clients', function (Blueprint $table) {
            $table->boolean('discounts_in_services')->default(false);
            $table->boolean('surchages_in_services')->default(false);
            $table->boolean('discounts_in_article_prices')->default(false);
            $table->boolean('surchages_in_article_prices')->default(false);
        });
    }

    /** Retira las preferencias de Vender. Los vínculos con ajustes siguen guardados. */
    public function down()
    {
        Schema::table('clients', function (Blueprint $table) {
            $table->dropColumn([
                'discounts_in_services',
                'surchages_in_services',
                'discounts_in_article_prices',
                'surchages_in_article_prices',
            ]);
        });
    }
}
