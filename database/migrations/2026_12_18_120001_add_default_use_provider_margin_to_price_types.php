<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

class AddDefaultUseProviderMarginToPriceTypes extends Migration
{
    /** Agrega la preferencia de cada lista, apagada para las listas existentes y nuevas. */
    public function up()
    {
        if (!Schema::hasColumn('price_types', 'default_use_provider_margin')) {
            Schema::table('price_types', function (Blueprint $table) {
                $table->boolean('default_use_provider_margin')->default(false);
            });
        }
    }

    /** Retira solamente la configuración; las elecciones por artículo quedan en su pivote. */
    public function down()
    {
        if (Schema::hasColumn('price_types', 'default_use_provider_margin')) {
            Schema::table('price_types', function (Blueprint $table) {
                $table->dropColumn('default_use_provider_margin');
            });
        }
    }
}
