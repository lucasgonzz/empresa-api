<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

class AddClientAdjustmentMarkerToCarts extends Migration
{
    /** Registra cuándo hay precios de carrito calculados con ajustes del cliente. */
    public function up()
    {
        Schema::table('carts', function (Blueprint $table) {
            $table->boolean('ajustes_de_cliente_aplicados')->default(false);
        });
    }

    /** Retira la marca del esquema compartido. */
    public function down()
    {
        Schema::table('carts', function (Blueprint $table) {
            $table->dropColumn('ajustes_de_cliente_aplicados');
        });
    }
}
