<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Misión centros-de-costo (d1): bandera por documento que dice si el gasto o la compra tiene distribución.
 * Es la guarda de "cero consultas" para quien no usa la extensión: el generador ya leyó la fila, y sólo con
 * 1 consulta `cost_center_allocations`. Default 0, con guarda hasColumn.
 */
class AddCostCenterAllocatedToExpensesAndProviderOrders extends Migration
{
    /**
     * Agrega la columna a las dos tablas.
     *
     * @return void
     */
    public function up()
    {
        foreach (['expenses', 'provider_orders'] as $tabla) {

            if (!Schema::hasColumn($tabla, 'cost_center_allocated')) {
                Schema::table($tabla, function (Blueprint $table) {
                    $table->tinyInteger('cost_center_allocated')->default(0);
                });
            }
        }
    }

    /**
     * Quita la columna de las dos tablas.
     *
     * @return void
     */
    public function down()
    {
        foreach (['expenses', 'provider_orders'] as $tabla) {

            if (Schema::hasColumn($tabla, 'cost_center_allocated')) {
                Schema::table($tabla, function (Blueprint $table) {
                    $table->dropColumn('cost_center_allocated');
                });
            }
        }
    }
}
