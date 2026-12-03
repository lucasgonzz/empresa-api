<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Produccion desde pedidos (mision produccion-desde-pedidos, a2b).
 *
 * Tabla `production_batch_sales`: que pedidos (ventas por remitos) cubre cada orden planificada y
 * cuanto del pendiente de cada uno. Idempotente, sin foreign keys.
 */
class CreateProductionBatchSalesTable extends Migration
{
    /**
     * Crea la tabla si todavia no existe.
     *
     * @return void
     */
    public function up()
    {
        if (Schema::hasTable('production_batch_sales')) {
            return;
        }

        Schema::create('production_batch_sales', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('user_id')->nullable();
            $table->unsignedBigInteger('production_batch_id')->nullable();
            $table->unsignedBigInteger('sale_id')->nullable();
            $table->unsignedBigInteger('article_id')->nullable();
            // Pendiente de esa venta que la orden cubre al planificar.
            $table->decimal('amount', 12, 2)->default(0);
            $table->timestamps();

            $table->index('production_batch_id', 'pbs_batch_idx');
            $table->index('sale_id', 'pbs_sale_idx');
            $table->index('user_id', 'pbs_user_idx');
        });
    }

    /**
     * Borra la tabla.
     *
     * @return void
     */
    public function down()
    {
        Schema::dropIfExists('production_batch_sales');
    }
}
