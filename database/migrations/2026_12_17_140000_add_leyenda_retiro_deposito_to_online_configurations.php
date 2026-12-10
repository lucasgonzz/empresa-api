<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Misión soporte-t190-m66 (ticket de soporte #190): opción por negocio de Configuración Online
 * «Leyenda de retiro por depósito» (la ficha del producto dice «Retirá gratis por nuestro depósito»
 * en vez de «por el local»).
 *
 * Boolean NOT NULL con default 0 (apagada): la ficha de la tienda queda como hoy para todos los
 * negocios hasta que el dueño la prenda. Sin foreign keys ni índices. Con guarda `hasColumn` para
 * poder correrse dos veces sin fallar.
 */
class AddLeyendaRetiroDepositoToOnlineConfigurations extends Migration
{
    /**
     * Agrega la columna `leyenda_retiro_deposito` si todavía no existe.
     *
     * @return void
     */
    public function up()
    {
        if (!Schema::hasColumn('online_configurations', 'leyenda_retiro_deposito')) {
            Schema::table('online_configurations', function (Blueprint $table) {
                $table->boolean('leyenda_retiro_deposito')->default(0);
            });
        }
    }

    /**
     * Quita la columna si existe.
     *
     * @return void
     */
    public function down()
    {
        if (Schema::hasColumn('online_configurations', 'leyenda_retiro_deposito')) {
            Schema::table('online_configurations', function (Blueprint $table) {
                $table->dropColumn('leyenda_retiro_deposito');
            });
        }
    }
}
