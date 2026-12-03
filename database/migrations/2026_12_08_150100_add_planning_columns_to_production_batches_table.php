<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Produccion desde pedidos (mision produccion-desde-pedidos, a2b).
 *
 * Suma a `production_batches` las columnas de las ordenes planificadas:
 *  - `batch_count`: tandas de la orden (cantidad / rendimiento efectivo).
 *  - `source`: de donde nacio la orden ('manual' o 'orders' = generada desde pedidos).
 *
 * Idempotente (cada columna se agrega solo si falta), sin foreign keys.
 */
class AddPlanningColumnsToProductionBatchesTable extends Migration
{
    /**
     * Agrega las columnas si todavia no existen.
     *
     * @return void
     */
    public function up()
    {
        if (!Schema::hasColumn('production_batches', 'batch_count')) {
            Schema::table('production_batches', function (Blueprint $table) {
                $table->decimal('batch_count', 18, 6)->nullable();
            });
        }

        if (!Schema::hasColumn('production_batches', 'source')) {
            Schema::table('production_batches', function (Blueprint $table) {
                $table->string('source', 20)->nullable();
            });
        }
    }

    /**
     * Retira las columnas que agrego up().
     *
     * @return void
     */
    public function down()
    {
        foreach (['batch_count', 'source'] as $columna) {
            if (Schema::hasColumn('production_batches', $columna)) {
                Schema::table('production_batches', function (Blueprint $table) use ($columna) {
                    $table->dropColumn($columna);
                });
            }
        }
    }
}
