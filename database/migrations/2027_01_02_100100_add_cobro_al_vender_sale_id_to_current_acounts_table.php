<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Agrega `current_acounts.cobro_al_vender_sale_id` (misión soporte-t211-m85).
 *
 * Marca explícita del pago creado por "Cobrar una parte ahora" al vender: guarda el id de la venta
 * a la que corresponde. Antes esa referencia vivía sólo en `puntos_regla_de_ventas`, que no existe
 * sin un programa de puntos; con la marca, edición, anulación y reintentos encuentran el cobro
 * también en comercios sin puntos. Nullable, sin foreign key, índice corto. No se rellena lo
 * histórico.
 *
 * Guarda `hasColumn` en up y down.
 */
class AddCobroAlVenderSaleIdToCurrentAcountsTable extends Migration
{
    /**
     * Agrega la columna y su índice si todavía no existen.
     *
     * @return void
     */
    public function up()
    {
        if (Schema::hasColumn('current_acounts', 'cobro_al_vender_sale_id')) {
            return;
        }

        Schema::table('current_acounts', function (Blueprint $table) {
            $table->unsignedBigInteger('cobro_al_vender_sale_id')->nullable();
            $table->index('cobro_al_vender_sale_id', 'ca_cav_sale_idx');
        });
    }

    /**
     * Quita el índice y la columna si existen.
     *
     * @return void
     */
    public function down()
    {
        if (!Schema::hasColumn('current_acounts', 'cobro_al_vender_sale_id')) {
            return;
        }

        Schema::table('current_acounts', function (Blueprint $table) {
            $table->dropIndex('ca_cav_sale_idx');
            $table->dropColumn('cobro_al_vender_sale_id');
        });
    }
}
