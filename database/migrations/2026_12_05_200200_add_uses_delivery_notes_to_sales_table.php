<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Remitos y entregas (mision remitos-entregas, sub-bloque a3a).
 *
 * Suma `sales.uses_delivery_notes`: 1 si la venta se entrega por remitos (el stock sale con cada
 * remito, no con la venta). Default 0: ninguna venta existente cambia. Es la guarda barata de todos
 * los caminos de venta: ya viene cargada con la fila de la venta, asi que una venta comun no
 * ejecuta ninguna consulta de remitos. tienda-api comparte la base y no lee esta columna.
 *
 * Idempotente.
 */
class AddUsesDeliveryNotesToSalesTable extends Migration
{
    /**
     * Agrega la columna si todavia no existe.
     *
     * @return void
     */
    public function up()
    {
        if (!Schema::hasColumn('sales', 'uses_delivery_notes')) {
            Schema::table('sales', function (Blueprint $table) {
                // 1 = la venta se entrega por remitos.
                $table->tinyInteger('uses_delivery_notes')->default(0);
            });
        }
    }

    /**
     * Retira la columna.
     *
     * @return void
     */
    public function down()
    {
        if (Schema::hasColumn('sales', 'uses_delivery_notes')) {
            Schema::table('sales', function (Blueprint $table) {
                $table->dropColumn('uses_delivery_notes');
            });
        }
    }
}
