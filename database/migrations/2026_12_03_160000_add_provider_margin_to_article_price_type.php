<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

class AddProviderMarginToArticlePriceType extends Migration
{
    /** Agrega la preferencia por lista sin reinterpretar las fichas existentes. */
    public function up()
    {
        if (!Schema::hasColumn('article_price_type', 'use_provider_margin')) {
            Schema::table('article_price_type', function (Blueprint $table) {
                $table->boolean('use_provider_margin')->nullable()->default(null);
            });
        }
    }

    /** Quita la preferencia agregada por esta migración. */
    public function down()
    {
        if (Schema::hasColumn('article_price_type', 'use_provider_margin')) {
            Schema::table('article_price_type', function (Blueprint $table) {
                $table->dropColumn('use_provider_margin');
            });
        }
    }
}
